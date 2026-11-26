<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;

/**
 * Listas de selección (v7.3, pedido de gerencia del 10/10/2026): las acciones ya no llevan cuadro de
 * texto, se elige de una lista que se edita en Ajustes → Checklists y listas (permiso listas.editar).
 *
 * Las listas viven en `listas_opciones` (columna `lista`), salvo el NO de la inspección pre-entrega, que
 * conserva su tabla `motivos_revision_entrega` (FK RESTRICT desde revisiones_entrega): acá se trata como
 * una lista más, `no_recepcion`. Las opciones nunca se borran, se desactivan: el historial las conserva.
 *
 * v7.29: la lista `ticket_tipo` es un ÁRBOL por hotel, la clasificación de problemas Lugar › Dónde ›
 * Qué pasó (columnas hotel_id, padre_id y pide). Cada hotel tiene su lista entera; los lugares fijos
 * («Pieza» y «Áreas comunes», marcados con `pide`) no se apagan; «Otro» no va en Qué pasó; los nodos con
 * hotel 0 son «Clasificación anterior» (las opciones de antes, apagadas) y son de solo lectura. Las demás
 * listas son planas (hotel y padre en 0) y se editan igual que antes. La siembra del árbol es
 * Support\SemillaClasificacion. Ver docs/ajustes.md §2.3.
 */
final class ListasOpcionesService
{
    /** Largo máximo del nombre de una opción de una lista plana. */
    private const MAX_NOMBRE = 60;

    /**
     * v7.29: en el árbol, 40 por nivel: así el título del ticket (hotel · lugar · dónde · qué pasó) más el
     * prefijo «Ticket urgente: » de la alerta caben en VARCHAR(200) (dec. 21).
     */
    private const MAX_NOMBRE_ARBOL = 40;

    /** Lista que vive en su propia tabla (inspección pre-entrega). */
    public const NO_RECEPCION = 'no_recepcion';

    /**
     * Listas que se editan desde Ajustes, en el orden en que se muestran. La v7.4 suma el mensaje de
     * Recepción a la mucama y el tipo de problema y las respuestas de un ticket; la v7.11, el motivo de
     * «No se pudo inspeccionar»; la v7.16, las áreas de «Cambio Tarea».
     */
    public const LISTAS = ['rechazo', 'sin_inspeccion', 'reasignar', 'area_apoyo', 'saltar', self::NO_RECEPCION, 'nota_recepcion', 'ticket_tipo', 'ticket_respuesta'];

    /** Lista del motivo de «No se pudo inspeccionar» (v7.11). */
    public const SIN_INSPECCION = 'sin_inspeccion';

    /** Lista de las otras áreas a las que va a apoyar alguien de Aseo («Cambio Tarea», v7.16). */
    public const AREA_APOYO = 'area_apoyo';

    /** Lista del mensaje de Recepción a la mucama: la única en que se pueden elegir varias opciones a la vez. */
    public const NOTA_RECEPCION = 'nota_recepcion';

    /** v7.29: la clasificación de problemas por hotel, la única lista que es un árbol. */
    public const ARBOL = 'ticket_tipo';

    /** v7.29: Lugar (1) › Dónde (2) › Qué pasó (3). */
    public const NIVEL_MAXIMO = 3;

    /** v7.29: marcas de los lugares fijos: piden el número de pieza o el área común (dec. 17). */
    public const PIDE_PIEZA = 'pieza';
    public const PIDE_AREA = 'area';

    /**
     * Nombres de varias opciones activas de una lista, en el orden de la lista (sin repetir). La usa el
     * mensaje a la mucama, que admite varias. Si alguna no está activa, OPCION_INVALIDA como opcionActiva().
     *
     * @param list<int> $ids
     * @return list<string>
     */
    public function nombresActivos(string $lista, array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            throw new ListasOpcionesException('OPCION_REQUERIDA', 'Elige al menos una opción.', 400);
        }
        $activas = $this->listar($lista, true);
        $porId = array_column($activas, 'nombre', 'id');
        foreach ($ids as $id) {
            if (!isset($porId[$id])) {
                throw new ListasOpcionesException(
                    'OPCION_INVALIDA',
                    'Esa opción ya no está disponible. Recarga la página y elige otra.',
                    400
                );
            }
        }
        $elegidas = array_filter($activas, static fn(array $o): bool => in_array($o['id'], $ids, true));
        return array_values(array_map(static fn(array $o): string => $o['nombre'], $elegidas));
    }

    public function existe(string $lista): bool
    {
        return in_array($lista, self::LISTAS, true);
    }

    /** Largo máximo del nombre de una opción de esa lista (el editor lo usa como maxlength). */
    public function maxNombre(string $lista): int
    {
        return $this->esArbol($lista) ? self::MAX_NOMBRE_ARBOL : self::MAX_NOMBRE;
    }

    /**
     * Opciones de una lista PLANA en su orden. Con $soloActivas = false también las desactivadas (Ajustes).
     * El árbol de tickets se lee con nodos().
     *
     * @return list<array{id: int, nombre: string, activo: bool, orden: int}>
     */
    public function listar(string $lista, bool $soloActivas = true): array
    {
        if ($this->esArbol($lista)) {
            throw new \LogicException('La clasificación de tickets es un árbol por hotel: se lee con nodos().');
        }
        return $this->hermanos($lista, 0, 0, $soloActivas);
    }

    /**
     * v7.29: los nodos de la clasificación de problemas de un hotel (o de todos, incluido el hotel 0 de
     * «Clasificación anterior», con null), en el orden del árbol: cada lugar seguido de sus dónde y cada
     * dónde de sus qué pasó. Es la ÚNICA definición de qué ve quien reporta: un nodo es visible si él y sus
     * ancestros están activos y, en el nivel Lugar, si tiene al menos un dónde activo (dec. 17). La usan el
     * GET de la lista, el editor, la validación al crear un ticket y los reportes.
     *
     * @return list<array{id: int, hotel_id: int, padre_id: int, nombre: string, pide: ?string, activo: bool,
     *     orden: int, nivel: int, ruta: list<string>, lugar_pide: ?string, hijos_activos: int,
     *     activo_rama: bool, visible: bool}>
     */
    public function nodos(?int $hotelId): array
    {
        $sql = 'SELECT id, hotel_id, padre_id, nombre, pide, activo, orden FROM #__listas_opciones WHERE lista = ?';
        $params = [self::ARBOL];
        if ($hotelId !== null) {
            $sql .= ' AND hotel_id = ?';
            $params[] = $hotelId;
        }
        $hijos = [];
        foreach (Database::fetchAll($sql . ' ORDER BY orden, id', $params) as $f) {
            $hijos[(int) $f['padre_id']][] = [
                'id' => (int) $f['id'],
                'hotel_id' => (int) $f['hotel_id'],
                'padre_id' => (int) $f['padre_id'],
                'nombre' => (string) $f['nombre'],
                'pide' => $f['pide'] === null ? null : (string) $f['pide'],
                'activo' => ((int) $f['activo']) === 1,
                'orden' => (int) $f['orden'],
            ];
        }
        $raices = $hijos[0] ?? [];
        usort($raices, static fn(array $a, array $b): int => [$a['hotel_id'], $a['orden'], $a['id']] <=> [$b['hotel_id'], $b['orden'], $b['id']]);

        $salida = [];
        $recorrer = static function (array $nodo, int $nivel, array $ruta, ?string $lugarPide, bool $ramaActiva) use (&$recorrer, &$salida, $hijos): void {
            $propios = $hijos[$nodo['id']] ?? [];
            $activoRama = $ramaActiva && $nodo['activo'];
            $hijosActivos = count(array_filter($propios, static fn(array $h): bool => $h['activo']));
            $ruta[] = $nodo['nombre'];
            $salida[] = $nodo + [
                'nivel' => $nivel,
                'ruta' => $ruta,
                'lugar_pide' => $lugarPide,
                'hijos_activos' => $nivel < self::NIVEL_MAXIMO ? $hijosActivos : 0,
                'activo_rama' => $activoRama,
                'visible' => $activoRama && ($nivel > 1 || $hijosActivos > 0),
            ];
            if ($nivel >= self::NIVEL_MAXIMO) {
                return; // un nivel más abajo no existe: el servicio no lo deja crear
            }
            foreach ($propios as $hijo) {
                $recorrer($hijo, $nivel + 1, $ruta, $lugarPide, $activoRama);
            }
        };
        foreach ($raices as $raiz) {
            $recorrer($raiz, 1, [], $raiz['pide'], true);
        }
        return $salida;
    }

    /**
     * v7.29: la clasificación elegida al reportar, validada contra la lista del hotel. Sirven el nivel 2
     * (Dónde) y el 3 (Qué pasó), porque Qué pasó es opcional (dec. 13). Lo que no se ve al reportar
     * (inexistente, de otro hotel, de «Clasificación anterior», apagado o con algo apagado arriba) da
     * OPCION_INVALIDA; solo el Lugar, NIVEL_INCOMPLETO.
     *
     * @return array{pide: ?string, lugar: array{id: int, nombre: string}, donde: array{id: int, nombre: string},
     *     que_paso: array{id: int, nombre: string}|null}
     */
    public function clasificacion(int $hotelId, ?int $id): array
    {
        if ($id === null || $id <= 0) {
            throw new ListasOpcionesException('OPCION_REQUERIDA', 'Elige dónde fue el problema. Si no ves las opciones, recarga la página.', 400);
        }
        $porId = array_column($this->nodos($hotelId), null, 'id');
        $nodo = $porId[$id] ?? null;
        if ($nodo === null || !$nodo['activo_rama'] || $hotelId <= 0) {
            throw new ListasOpcionesException(
                'OPCION_INVALIDA',
                'Esa opción ya no está disponible. Recarga la página y elige otra.',
                400
            );
        }
        if ($nodo['nivel'] === 1) {
            throw new ListasOpcionesException('NIVEL_INCOMPLETO', 'Falta elegir dónde fue. Recarga y elige de nuevo.', 400);
        }
        $donde = $nodo['nivel'] === 2 ? $nodo : $porId[$nodo['padre_id']];
        $lugar = $porId[$donde['padre_id']];
        return [
            'pide' => $lugar['pide'],
            'lugar' => ['id' => $lugar['id'], 'nombre' => $lugar['nombre']],
            'donde' => ['id' => $donde['id'], 'nombre' => $donde['nombre']],
            'que_paso' => $nodo['nivel'] === 3 ? ['id' => $nodo['id'], 'nombre' => $nodo['nombre']] : null,
        ];
    }

    /**
     * Cuántas opciones activas y en total tiene cada lista (tarjetas de Ajustes). La clasificación de
     * tickets cuenta solo las listas de los hoteles (no «Clasificación anterior») y suma cuántos lugares
     * activos tiene cada hotel activo: el editor saca de acá los hoteles para elegir.
     *
     * @return list<array{lista: string, activas: int, total: int, hoteles?: list<array{id: int, nombre: string, lugares: int}>}>
     */
    public function resumen(): array
    {
        $resumen = [];
        foreach (self::LISTAS as $lista) {
            if ($this->esArbol($lista)) {
                $nodos = array_values(array_filter($this->nodos(null), static fn(array $n): bool => $n['hotel_id'] > 0));
                $hoteles = [];
                foreach ((new HotelService())->listar(true) as $hotel) {
                    $hoteles[] = [
                        'id' => $hotel->id,
                        'nombre' => $hotel->nombre,
                        'lugares' => count(array_filter(
                            $nodos,
                            static fn(array $n): bool => $n['hotel_id'] === $hotel->id && $n['nivel'] === 1 && $n['activo']
                        )),
                    ];
                }
                $resumen[] = [
                    'lista' => $lista,
                    'activas' => count(array_filter($nodos, static fn(array $n): bool => $n['activo'])),
                    'total' => count($nodos),
                    'hoteles' => $hoteles,
                ];
                continue;
            }
            $opciones = $this->listar($lista, false);
            $resumen[] = [
                'lista' => $lista,
                'activas' => count(array_filter($opciones, static fn(array $o): bool => $o['activo'])),
                'total' => count($opciones),
            ];
        }
        return $resumen;
    }

    /**
     * Agrega una opción al final de su grupo de hermanos. Devuelve su id. En el árbol, $padreId = 0 crea un
     * Lugar del hotel $hotelId; si no, el hijo hereda el hotel de su padre. La marca `pide` nunca se pone
     * desde acá: los lugares fijos solo los crea la semilla (dec. 17).
     */
    public function crear(string $lista, string $nombre, int $usuarioId, int $padreId = 0, int $hotelId = 0): int
    {
        $this->exigirLista($lista);
        $nombre = $this->validarNombre($lista, $nombre);
        if (!$this->esArbol($lista)) {
            if ($padreId !== 0 || $hotelId !== 0) {
                throw new ListasOpcionesException('PADRE_INVALIDO', 'Esta lista no tiene niveles.', 400);
            }
        } elseif ($padreId === 0) {
            $hotel = (new HotelService())->buscarPorId($hotelId);
            if ($hotel === null || !$hotel->activo) {
                throw new ListasOpcionesException('HOTEL_INVALIDO', 'Ese hotel no existe o no está activo. Recarga la página.', 400);
            }
        } else {
            $padre = $this->buscar($lista, $padreId);
            if ($padre === null || $padre['hotel_id'] === 0 || ($hotelId !== 0 && $hotelId !== $padre['hotel_id'])) {
                throw new ListasOpcionesException('PADRE_INVALIDO', 'No encontramos dónde agregar esa opción. Recarga la página.', 400);
            }
            $nivelPadre = $this->nivelDe($padre);
            if ($nivelPadre >= self::NIVEL_MAXIMO) {
                throw new ListasOpcionesException('NIVEL_MAXIMO', '«Qué pasó» es el último nivel: no lleva opciones debajo.', 400);
            }
            $hotelId = $padre['hotel_id'];
            if ($nivelPadre === self::NIVEL_MAXIMO - 1) {
                $this->exigirNoEsOtro($nombre);
            }
        }
        $this->exigirNombreLibre($lista, $hotelId, $padreId, $nombre, null);
        $orden = max(array_merge([0], array_column($this->hermanos($lista, $hotelId, $padreId, false), 'orden'))) + 1;
        try {
            $id = $this->insertar($lista, $nombre, $orden, $hotelId, $padreId);
        } catch (\PDOException $e) {
            $this->relanzarSiDuplicado($e);
            throw $e;
        }
        $detalle = ['lista' => $lista, 'nombre' => $nombre];
        if ($this->esArbol($lista)) {
            $detalle += ['hotel_id' => $hotelId, 'padre_id' => $padreId];
        }
        Logger::audit($usuarioId, 'listas.opcion_crear', $this->entidad($lista), $id, $detalle);
        return $id;
    }

    /**
     * Renombra y/o activa-desactiva. Una lista plana nunca queda sin opciones activas: la acción que la usa
     * (rechazar, saltar…) se quedaría sin de dónde elegir. En el árbol se puede apagar el último dónde (el
     * editor avisa que ese lugar deja de aparecer), pero no un lugar fijo; y «Clasificación anterior» no se
     * edita.
     *
     * @param array{nombre?: string, activo?: bool} $datos
     */
    public function actualizar(string $lista, int $id, array $datos, int $usuarioId): void
    {
        $this->exigirLista($lista);
        $actual = $this->buscar($lista, $id);
        if ($actual === null || ($this->esArbol($lista) && $actual['hotel_id'] === 0)) {
            throw new ListasOpcionesException('OPCION_NO_ENCONTRADA', 'No encontramos esa opción.', 404);
        }
        $sets = [];
        $params = [];
        if (array_key_exists('nombre', $datos)) {
            $nombre = $this->validarNombre($lista, (string) $datos['nombre']);
            if ($this->esArbol($lista) && $this->nivelDe($actual) === self::NIVEL_MAXIMO) {
                $this->exigirNoEsOtro($nombre);
            }
            $this->exigirNombreLibre($lista, $actual['hotel_id'], $actual['padre_id'], $nombre, $id);
            $sets[] = 'nombre = ?';
            $params[] = $nombre;
        }
        if (array_key_exists('activo', $datos)) {
            $activar = (bool) $datos['activo'];
            if (!$activar && $actual['pide'] !== null) {
                throw new ListasOpcionesException(
                    'LUGAR_FIJO',
                    '«' . $actual['nombre'] . '» es un lugar fijo y no se puede desactivar. Sí puedes cambiarle el nombre.',
                    409
                );
            }
            if (!$activar && $actual['activo'] && !$this->esArbol($lista) && $this->contarActivas($lista) <= 1) {
                throw new ListasOpcionesException(
                    'ULTIMA_OPCION_ACTIVA',
                    'La lista necesita al menos una opción activa: activa otra antes de desactivar esta.',
                    409
                );
            }
            $sets[] = 'activo = ?';
            $params[] = $activar ? 1 : 0;
        }
        if ($sets === []) {
            return;
        }
        [$tabla] = $this->origen($lista);
        $params[] = $id;
        try {
            Database::execute("UPDATE {$tabla} SET " . implode(', ', $sets) . ' WHERE id = ?', $params);
        } catch (\PDOException $e) {
            $this->relanzarSiDuplicado($e);
            throw $e;
        }
        Logger::audit($usuarioId, 'listas.opcion_actualizar', $this->entidad($lista), $id, ['lista' => $lista] + $datos);
    }

    /**
     * Deja un grupo de hermanos en el orden de $ids, que tiene que traer exactamente todas sus opciones
     * (también las desactivadas): así un orden armado con una lista vieja no pisa una opción agregada entre
     * medio. En una lista plana el grupo es la lista entera; en el árbol, los hermanos del primer id (la
     * API no cambia).
     *
     * @param list<int> $ids
     */
    public function reordenar(string $lista, array $ids, int $usuarioId): void
    {
        $this->exigirLista($lista);
        $pedidos = array_map('intval', $ids);
        $hotelId = 0;
        $padreId = 0;
        if ($this->esArbol($lista)) {
            $primero = $pedidos === [] ? null : $this->buscar($lista, $pedidos[0]);
            if ($primero === null || $primero['hotel_id'] === 0) {
                $this->ordenDesactualizado();
            }
            $hotelId = $primero['hotel_id'];
            $padreId = $primero['padre_id'];
        }
        $actuales = array_column($this->hermanos($lista, $hotelId, $padreId, false), 'id');
        $ordenadosA = $actuales;
        $ordenadosB = $pedidos;
        sort($ordenadosA);
        sort($ordenadosB);
        if ($ordenadosA !== $ordenadosB) {
            $this->ordenDesactualizado();
        }
        [$tabla] = $this->origen($lista);
        Database::transaction(static function () use ($tabla, $pedidos): void {
            foreach ($pedidos as $i => $id) {
                Database::execute("UPDATE {$tabla} SET orden = ? WHERE id = ?", [$i + 1, $id]);
            }
        });
        $detalle = ['lista' => $lista, 'ids' => $pedidos];
        if ($this->esArbol($lista)) {
            $detalle += ['hotel_id' => $hotelId, 'padre_id' => $padreId];
        }
        Logger::audit($usuarioId, 'listas.reordenar', null, null, $detalle);
    }

    /**
     * La opción elegida en una acción, si sigue activa en esa lista. La usan los flujos (rechazar, saltar,
     * reasignar) para validar y para guardar el nombre tal como se vio.
     *
     * @return array{id: int, nombre: string}
     */
    public function opcionActiva(string $lista, ?int $id): array
    {
        if ($this->esArbol($lista)) {
            throw new \LogicException('La clasificación de tickets se valida con clasificacion(), por hotel.');
        }
        $fila = ($id === null || $id <= 0) ? null : $this->buscar($lista, $id);
        if ($fila === null || !$fila['activo']) {
            throw new ListasOpcionesException(
                'OPCION_INVALIDA',
                'Esa opción ya no está disponible. Recarga la página y elige otra.',
                400
            );
        }
        return ['id' => $fila['id'], 'nombre' => $fila['nombre']];
    }

    // ───────────────────────────── Internos ─────────────────────────────

    private function esArbol(string $lista): bool
    {
        return $lista === self::ARBOL;
    }

    /**
     * Tabla, filtro de la lista con sus parámetros y filtro de hermanos de una lista. El filtro de hermanos
     * (hotel y padre, dos parámetros más) solo existe en `listas_opciones`: la tabla del NO de Recepción
     * no tiene esas columnas.
     *
     * @return array{0: string, 1: string, 2: list<string>, 3: string}
     */
    private function origen(string $lista): array
    {
        if ($lista === self::NO_RECEPCION) {
            return [Database::tabla('motivos_revision_entrega'), '', [], ''];
        }
        return [Database::tabla('listas_opciones'), ' WHERE lista = ?', [$lista], ' AND hotel_id = ? AND padre_id = ?'];
    }

    /**
     * Un grupo de hermanos en su orden: la lista entera si es plana (hotel y padre en 0), o los hijos de
     * $padreId en el hotel $hotelId si es el árbol.
     *
     * @return list<array{id: int, nombre: string, activo: bool, orden: int}>
     */
    private function hermanos(string $lista, int $hotelId, int $padreId, bool $soloActivas): array
    {
        [$tabla, $where, $params, $filtroHermanos] = $this->origen($lista);
        if ($filtroHermanos !== '') {
            $where .= $filtroHermanos;
            $params[] = (string) $hotelId;
            $params[] = (string) $padreId;
        }
        if ($soloActivas) {
            $where .= ($where === '' ? ' WHERE' : ' AND') . ' activo = 1';
        }
        $filas = Database::fetchAll("SELECT id, nombre, activo, orden FROM {$tabla}{$where} ORDER BY orden, id", $params);
        return array_map(static fn(array $f): array => [
            'id' => (int) $f['id'],
            'nombre' => (string) $f['nombre'],
            'activo' => ((int) $f['activo']) === 1,
            'orden' => (int) $f['orden'],
        ], $filas);
    }

    /** @return array{id: int, nombre: string, activo: bool, hotel_id: int, padre_id: int, pide: ?string}|null */
    private function buscar(string $lista, int $id): ?array
    {
        [$tabla, $where, $params] = $this->origen($lista);
        $where .= ($where === '' ? ' WHERE' : ' AND') . ' id = ?';
        $params[] = (string) $id;
        $columnas = $lista === self::NO_RECEPCION
            ? 'id, nombre, activo, 0 AS hotel_id, 0 AS padre_id, NULL AS pide'
            : 'id, nombre, activo, hotel_id, padre_id, pide';
        $fila = Database::fetchOne("SELECT {$columnas} FROM {$tabla}{$where}", $params);
        if ($fila === null) {
            return null;
        }
        return [
            'id' => (int) $fila['id'],
            'nombre' => (string) $fila['nombre'],
            'activo' => ((int) $fila['activo']) === 1,
            'hotel_id' => (int) $fila['hotel_id'],
            'padre_id' => (int) $fila['padre_id'],
            'pide' => $fila['pide'] === null ? null : (string) $fila['pide'],
        ];
    }

    /**
     * Nivel de un nodo del árbol (1 = Lugar), subiendo por sus padres. El tope de vueltas protege de un
     * dato roto a mano: el servicio nunca arma un ciclo.
     *
     * @param array{padre_id: int} $nodo
     */
    private function nivelDe(array $nodo): int
    {
        $nivel = 1;
        $padreId = $nodo['padre_id'];
        while ($padreId !== 0 && $nivel <= self::NIVEL_MAXIMO) {
            $padre = $this->buscar(self::ARBOL, $padreId);
            if ($padre === null) {
                break;
            }
            $nivel++;
            $padreId = $padre['padre_id'];
        }
        return $nivel;
    }

    /** Inserta una opción y devuelve su id. `pide` queda en NULL: la marca no se edita desde la app. */
    private function insertar(string $lista, string $nombre, int $orden, int $hotelId, int $padreId): int
    {
        [$tabla] = $this->origen($lista);
        if ($lista === self::NO_RECEPCION) {
            Database::execute("INSERT INTO {$tabla} (nombre, orden) VALUES (?, ?)", [$nombre, $orden]);
        } else {
            Database::execute(
                "INSERT INTO {$tabla} (lista, hotel_id, padre_id, nombre, orden) VALUES (?, ?, ?, ?, ?)",
                [$lista, $hotelId, $padreId, $nombre, $orden]
            );
        }
        return Database::lastInsertId();
    }

    private function contarActivas(string $lista): int
    {
        return count($this->listar($lista, true));
    }

    private function exigirLista(string $lista): void
    {
        if (!$this->existe($lista)) {
            throw new ListasOpcionesException('LISTA_INVALIDA', 'Esa lista no existe.', 404);
        }
    }

    private function validarNombre(string $lista, string $nombre): string
    {
        $nombre = trim(preg_replace('/\s+/u', ' ', $nombre) ?? $nombre);
        $largo = mb_strlen($nombre);
        $maximo = $this->maxNombre($lista);
        if ($largo < 2 || $largo > $maximo) {
            throw new ListasOpcionesException(
                'NOMBRE_INVALIDO',
                'La opción debe tener entre 2 y ' . $maximo . ' caracteres.',
                400
            );
        }
        return $nombre;
    }

    /**
     * «Otro» nunca va en Qué pasó (dec. 16): ese nivel es opcional, así que quien no encuentra el detalle
     * lo deja vacío. Se compara sin tildes ni mayúsculas, y solo con las letras: así tampoco entra un «Otro»
     * pegado con la tilde aparte (NFD) o con caracteres invisibles, que en pantalla se ve igual.
     */
    private function exigirNoEsOtro(string $nombre): void
    {
        $letras = (string) preg_replace('/[^\p{L}]+/u', '', mb_strtolower($nombre));
        $plano = strtr($letras, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        ]);
        if ($plano === 'otro') {
            throw new ListasOpcionesException(
                'OTRO_EN_QUE_PASO',
                '«Otro» no va en «Qué pasó»: ese nivel es opcional y quien reporta puede dejarlo vacío.',
                400
            );
        }
    }

    /**
     * Sin nombres repetidos entre hermanos (la misma lista plana, o el mismo padre en el mismo hotel). El
     * UNIQUE distingue mayúsculas en SQLite y no en MariaDB, y LOWER() de SQLite no baja la «Ñ» ni las
     * tildes: se compara en PHP con mb_strtolower (cada grupo son unas pocas filas).
     */
    private function exigirNombreLibre(string $lista, int $hotelId, int $padreId, string $nombre, ?int $excepto): void
    {
        $buscado = mb_strtolower($nombre);
        foreach ($this->hermanos($lista, $hotelId, $padreId, false) as $opcion) {
            if ($opcion['id'] !== $excepto && mb_strtolower($opcion['nombre']) === $buscado) {
                throw new ListasOpcionesException(
                    'OPCION_DUPLICADA',
                    $this->esArbol($lista)
                        ? 'Ya existe una opción con ese nombre en este nivel.'
                        : 'Ya existe una opción con ese nombre en esta lista.',
                    409
                );
            }
        }
    }

    private function relanzarSiDuplicado(\PDOException $e): void
    {
        if (stripos($e->getMessage(), 'UNIQUE') !== false || stripos($e->getMessage(), 'Duplicate') !== false) {
            throw new ListasOpcionesException('OPCION_DUPLICADA', 'Ya existe una opción con ese nombre.', 409);
        }
    }

    private function ordenDesactualizado(): never
    {
        throw new ListasOpcionesException(
            'ORDEN_DESACTUALIZADO',
            'La lista cambió mientras la ordenabas. Recarga y vuelve a intentarlo.',
            409
        );
    }

    private function entidad(string $lista): string
    {
        return $lista === self::NO_RECEPCION ? 'motivo_revision_entrega' : 'lista_opcion';
    }
}
