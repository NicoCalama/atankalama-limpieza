<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Config;
use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;
use Atankalama\Limpieza\Models\AlertaActiva;
use Atankalama\Limpieza\Models\EjecucionChecklist;
use Atankalama\Limpieza\Models\Habitacion;

final class ChecklistService
{
    /** Tope del historial exportado a Excel — anti-catástrofe, no un límite de negocio real. */
    private const HISTORIAL_EXPORT_MAX = 5000;

    public function __construct(
        private readonly HabitacionService $habitaciones = new HabitacionService(),
        private readonly AsignacionService $asignaciones = new AsignacionService(),
        private readonly ?AlertasPredictivasService $predictivas = null,
        private readonly ?AlertasService $alertas = null,
        // Opcional, mismo motivo que en AsignacionService::$cloudbeds: sin default propio posible,
        // y obligatorio rompería los `new ChecklistService()` existentes.
        private readonly ?CloudbedsSyncService $cloudbeds = null,
        private readonly SabanasService $sabanas = new SabanasService(),
        // v7.24: la hora local («HH:MM») con que se decide el premarcado. Sin él, la del reloj; los tests
        // fijan una para no depender de a qué hora corre la suite.
        private readonly ?\Closure $reloj = null,
        // v7.27: extras de las áreas comunes beta, en su tabla propia. Solo se consulta en limpiezas de áreas.
        private readonly ExtrasAreasService $extras = new ExtrasAreasService(),
    ) {
    }

    /** @var array<int, bool> habitación → ¿es área común? (cada tap del checklist calcula el progreso) */
    private array $esAreaCache = [];

    private function esDeArea(int $habitacionId): bool
    {
        return $this->esAreaCache[$habitacionId] ??= (int) Database::fetchColumn(
            'SELECT es_espacio_comun FROM #__habitaciones WHERE id = ?',
            [$habitacionId]
        ) === 1;
    }

    private function horaActual(): string
    {
        return $this->reloj !== null ? (string) ($this->reloj)() : date('H:i');
    }

    // ----- Templates -----

    /**
     * Templates de tipo (piezas de huésped) para el editor. Los de espacio (habitacion_id != NULL)
     * se editan desde áreas comunes, no acá. Ver docs/areas-comunes.md
     *
     * Ámbito por hotel (docs/checklist.md):
     *  - $hotelCodigo === null → los checklists COMPARTIDOS del tipo (hotel_id IS NULL). Vista normal.
     *  - $hotelCodigo dado → para cada tipo, el override de ESE hotel si existe; si no, el compartido
     *    marcado `heredado=1` (la pieza de ese hotel usa el compartido hasta que se cree su override).
     *
     * items_count / creditos_total (solo obligatorios activos) alimentan las tarjetas del editor.
     *
     * @return list<array<string, mixed>>
     */
    public function listarTemplates(?string $hotelCodigo = null): array
    {
        $compartidos = $this->queryTemplatesTipo('ct.hotel_id IS NULL');
        foreach ($compartidos as &$c) {
            $c['heredado'] = 0;
            $c['hotel_codigo'] = null;
        }
        unset($c);

        if ($hotelCodigo === null || $hotelCodigo === '' || $hotelCodigo === 'ambos') {
            return $compartidos;
        }

        $hotelId = $this->hotelIdPorCodigo($hotelCodigo);
        $overridesPorTipo = [];
        foreach ($this->queryTemplatesTipo('ct.hotel_id = ?', [$hotelId]) as $o) {
            $overridesPorTipo[(int) $o['tipo_habitacion_id']] = $o;
        }

        $out = [];
        foreach ($compartidos as $c) {
            $tipoId = (int) $c['tipo_habitacion_id'];
            if (isset($overridesPorTipo[$tipoId])) {
                $row = $overridesPorTipo[$tipoId];
                $row['heredado'] = 0;
                $row['hotel_codigo'] = $hotelCodigo;
                $out[] = $row;
            } else {
                // No hay override para este hotel: se muestra el compartido, editable como punto de
                // partida. Guardar bajo este hotel creará el override (ver editarTemplate).
                $c['heredado'] = 1;
                $c['hotel_codigo'] = $hotelCodigo;
                $out[] = $c;
            }
        }
        return $out;
    }

    /**
     * Lista de templates de tipo (habitacion_id IS NULL, activos) con su tipo y contadores, filtrada
     * por una condición sobre el ámbito de hotel (hotel_id).
     *
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function queryTemplatesTipo(string $condicionHotel, array $params = []): array
    {
        return Database::fetchAll(
            'SELECT ct.*, th.nombre AS tipo_nombre,
                    (SELECT COUNT(*) FROM #__items_checklist ic
                      WHERE ic.template_id = ct.id AND ic.activo = 1) AS items_count,
                    (SELECT COALESCE(SUM(ic.creditos), 0) FROM #__items_checklist ic
                      WHERE ic.template_id = ct.id AND ic.activo = 1 AND ic.obligatorio = 1) AS creditos_total
               FROM #__checklists_template ct
               JOIN #__tipos_habitacion th ON th.id = ct.tipo_habitacion_id
              WHERE ct.activo = 1 AND ct.habitacion_id IS NULL AND ' . $condicionHotel . '
              ORDER BY th.nombre',
            $params
        );
    }

    /** @return list<array<string, mixed>> */
    public function itemsDelTemplate(int $templateId, bool $soloActivos = true): array
    {
        $where = 'template_id = ?';
        if ($soloActivos) {
            $where .= ' AND activo = 1';
        }
        return Database::fetchAll(
            "SELECT * FROM #__items_checklist WHERE $where ORDER BY orden, id",
            [$templateId]
        );
    }

    /**
     * Edita los ítems de un template de TIPO (pieza de huésped): descripción, orden, obligatorio,
     * peso de créditos y la etiqueta de sábanas.
     *
     * COPY-ON-WRITE (plan.md §8.6): editar NUNCA muta la versión vigente. Se inserta una versión
     * nueva —v(N+1) de la misma raíz— con TODOS los ítems como filas nuevas, y la anterior queda
     * en activo=0. Es la única forma de no reescribir el pasado: ReportesService suma
     * items_checklist.creditos con un JOIN en vivo, así que mutar un ítem in-place le cambiaba los
     * créditos a meses ya cerrados. Con esto, cada ejecución sigue apuntando a los ítems tal como
     * eran cuando se limpió, y una limpieza en curso TERMINA con la versión con la que empezó.
     *
     * Los ítems de las versiones viejas quedan intactos (nunca DELETE: FK RESTRICT desde
     * ejecuciones históricas). Los templates de espacio (habitacion_id != NULL) se editan desde
     * áreas comunes, no acá. Requiere permiso checklists.editar (gateado en el Kernel).
     *
     * ÁMBITO POR HOTEL (docs/checklist.md): si $hotelCodigo apunta a un hotel y el toggle
     * tipos_checklist_por_hotel está activo, el guardado afecta SOLO el override de ese hotel:
     *  - Si el template cargado es el compartido (se estaba editando el heredado) y el hotel aún no
     *    tiene override, se crea el override como su propio root sin tocar el compartido.
     *  - Si el hotel ya tiene override, se versiona ese (no el compartido).
     * Sin hotel (o con el toggle apagado) se versiona el template tal cual (compartido u override propio).
     *
     * @param list<mixed> $items cada uno debería ser {id?, descripcion, obligatorio, creditos, es_cambio_sabanas?},
     *   pero llega crudo del JSON del cliente — se valida elemento por elemento abajo
     * @return array{template_id:int, version:int} la versión recién creada (la que ya está vigente)
     */
    public function editarTemplate(int $templateId, ?string $nombre, array $items, ?int $actorId = null, ?string $hotelCodigo = null): array
    {
        $template = Database::fetchOne(
            'SELECT id, tipo_habitacion_id, hotel_id, nombre, raiz_id, activo FROM #__checklists_template
              WHERE id = ? AND habitacion_id IS NULL',
            [$templateId]
        );
        if ($template === null) {
            throw new ChecklistException('TEMPLATE_NO_ENCONTRADO', 'El checklist no existe o no se edita desde acá.', 404);
        }
        // Editar sobre una versión que ya no es la vigente sería pisar el trabajo de quien guardó
        // antes (dos pestañas abiertas, dos admins a la vez). Se rechaza con un código propio para
        // que la UI pueda decir "recargá" en vez de "no existe".
        if ((int) $template['activo'] !== 1) {
            throw new ChecklistException(
                'VERSION_DESACTUALIZADA',
                'Alguien guardó una versión más nueva de este checklist. Recargá la página para editar sobre la última.',
                409
            );
        }

        $normalizados = $this->normalizarItemsTemplate($items);
        if ($normalizados === []) {
            throw new ChecklistException('CHECKLIST_VACIO', 'El checklist debe tener al menos un ítem.', 400);
        }

        $tipoId = (int) $template['tipo_habitacion_id'];

        // ¿Se está editando bajo el ámbito de un hotel específico? Solo aplica con el toggle activo.
        $hotelId = null;
        if ($hotelCodigo !== null && $hotelCodigo !== '' && $hotelCodigo !== 'ambos' && $this->tiposPorHotelActivo()) {
            $hotelId = $this->hotelIdPorCodigo($hotelCodigo);
        }

        // Editar el compartido (heredado) bajo el ámbito de un hotel ⇒ apunta al OVERRIDE de ese
        // hotel, no al compartido (que sigue sirviendo a las demás propiedades).
        if ($hotelId !== null && $template['hotel_id'] === null) {
            $override = Database::fetchOne(
                'SELECT id, tipo_habitacion_id, hotel_id, nombre, raiz_id, activo FROM #__checklists_template
                  WHERE tipo_habitacion_id = ? AND hotel_id = ? AND habitacion_id IS NULL AND activo = 1
                  ORDER BY id LIMIT 1',
                [$tipoId, $hotelId]
            );
            if ($override === null) {
                // Primer override del hotel para este tipo: nace como su propio root, seedeado con lo
                // enviado. No se validan ids (venían del compartido; acá son ítems nuevos).
                $nombreFinal = ($nombre !== null && trim($nombre) !== '') ? trim($nombre) : (string) $template['nombre'];
                $creada = $this->crearOverride($tipoId, $hotelId, $nombreFinal, $normalizados, $actorId);
                Logger::audit($actorId, 'checklist.crear_override_hotel', 'checklists_template', $creada['template_id'], [
                    'tipo_id' => $tipoId, 'hotel_id' => $hotelId, 'items' => count($normalizados),
                ]);
                return $creada;
            }
            // Ya hay override activo (cliente con vista vieja): se versiona ese. Sin validar ids.
            return $this->finalizarVersion($override, $nombre, $normalizados, $actorId);
        }

        // Camino normal: versionar el template cargado (compartido u override propio del hotel).
        // Ids que el cliente conserva: deben pertenecer a este template (activos o no) para no
        // pisar ítems de otro checklist por un id inyectado.
        $idsEnviados = [];
        foreach ($normalizados as $it) {
            if (isset($it['id'])) {
                $idsEnviados[] = $it['id'];
            }
        }
        if ($idsEnviados !== []) {
            $ph = implode(',', array_fill(0, count($idsEnviados), '?'));
            $delTemplate = Database::fetchAll(
                "SELECT id FROM #__items_checklist WHERE template_id = ? AND id IN ($ph)",
                array_merge([$templateId], $idsEnviados)
            );
            $validos = array_map(static fn(array $f) => (int) $f['id'], $delTemplate);
            foreach ($idsEnviados as $idEnv) {
                if (!in_array($idEnv, $validos, true)) {
                    throw new ChecklistException('ITEM_AJENO', 'Un ítem no pertenece a este checklist.', 400);
                }
            }
        }

        return $this->finalizarVersion($template, $nombre, $normalizados, $actorId);
    }

    /**
     * Computa raíz/tipo/hotel/nombre a partir de la fila del template y crea la versión siguiente.
     *
     * @param array<string, mixed> $template fila con id, tipo_habitacion_id, hotel_id, nombre, raiz_id
     * @param list<array<string, mixed>> $normalizados
     * @return array{template_id:int, version:int}
     */
    private function finalizarVersion(array $template, ?string $nombre, array $normalizados, ?int $actorId): array
    {
        $templateId = (int) $template['id'];
        // Raíz que agrupa las versiones. Si la fila es anterior a la migración del versionado y
        // quedó sin raiz_id, ella misma es su raíz (y se la fija de paso en insertarVersion).
        $raizId = ($template['raiz_id'] ?? null) !== null ? (int) $template['raiz_id'] : $templateId;
        $tipoId = (int) $template['tipo_habitacion_id'];
        $hotelId = ($template['hotel_id'] ?? null) !== null ? (int) $template['hotel_id'] : null;
        $nombreFinal = ($nombre !== null && trim($nombre) !== '') ? trim($nombre) : (string) $template['nombre'];

        $creada = $this->insertarVersion($templateId, $raizId, $tipoId, $hotelId, $nombreFinal, $normalizados, $actorId);

        Logger::audit($actorId, 'checklist.editar_template', 'checklists_template', $creada['template_id'], [
            'items' => count($normalizados),
            'version' => $creada['version'],
            'version_anterior_id' => $templateId,
        ]);

        return $creada;
    }

    /**
     * Crea el PRIMER override de un tipo para un hotel: un root nuevo (version 1, raiz = él mismo)
     * con hotel_id seteado y los ítems enviados. No toca el compartido.
     *
     * @param list<array<string, mixed>> $normalizados
     * @return array{template_id:int, version:int}
     */
    private function crearOverride(int $tipoId, int $hotelId, string $nombre, array $normalizados, ?int $actorId): array
    {
        return Database::transaction(function () use ($tipoId, $hotelId, $nombre, $normalizados, $actorId): array {
            Database::execute(
                'INSERT INTO #__checklists_template (tipo_habitacion_id, habitacion_id, hotel_id, nombre, version, creado_por, activo)
                 VALUES (?, NULL, ?, ?, 1, ?, 1)',
                [$tipoId, $hotelId, $nombre, $actorId]
            );
            $nuevoId = Database::lastInsertId();
            Database::execute('UPDATE #__checklists_template SET raiz_id = ? WHERE id = ?', [$nuevoId, $nuevoId]);

            $orden = 1;
            foreach ($normalizados as $it) {
                Database::execute(
                    'INSERT INTO #__items_checklist (template_id, orden, descripcion, obligatorio, creditos, es_cambio_sabanas, activo)
                     VALUES (?, ?, ?, ?, ?, ?, 1)',
                    [$nuevoId, $orden, $it['descripcion'], $it['obligatorio'], $it['creditos'], $it['es_cambio_sabanas']]
                );
                $orden++;
            }
            return ['template_id' => $nuevoId, 'version' => 1];
        });
    }

    /**
     * Inserta la versión nueva en una transacción. El UNIQUE (raiz_id, version) es lo que hace
     * segura la carrera de dos guardados simultáneos: el segundo choca contra el índice y su
     * transacción se deshace entera. Esa violación se traduce a VERSION_DESACTUALIZADA para que el
     * usuario vea el mismo mensaje amable que cuando guarda desde una pestaña vieja, y no un 500.
     *
     * @param list<array<string, mixed>> $normalizados
     * @return array{template_id:int, version:int}
     */
    private function insertarVersion(int $templateId, int $raizId, int $tipoId, ?int $hotelId, string $nombreFinal, array $normalizados, ?int $actorId): array
    {
        try {
            return Database::transaction(function () use ($templateId, $raizId, $tipoId, $hotelId, $nombreFinal, $normalizados, $actorId): array {
                Database::execute(
                    'UPDATE #__checklists_template SET raiz_id = ? WHERE id = ? AND raiz_id IS NULL',
                    [$raizId, $templateId]
                );

                $version = 1 + (int) Database::fetchColumn(
                    'SELECT COALESCE(MAX(version), 0) FROM #__checklists_template WHERE raiz_id = ?',
                    [$raizId]
                );

                // Solo una versión activa por raíz: la vigente. Se apaga la anterior ANTES de
                // insertar la nueva para no dejar dos activas ni un instante (templateParaTipo
                // toma la activa).
                Database::execute(
                    'UPDATE #__checklists_template SET activo = 0 WHERE raiz_id = ? AND activo = 1',
                    [$raizId]
                );

                // La versión nueva conserva el hotel_id de su raíz (compartido = NULL, u override).
                Database::execute(
                    'INSERT INTO #__checklists_template (tipo_habitacion_id, habitacion_id, hotel_id, nombre, version, raiz_id, creado_por, activo)
                     VALUES (?, NULL, ?, ?, ?, ?, ?, 1)',
                    [$tipoId, $hotelId, $nombreFinal, $version, $raizId, $actorId]
                );
                $nuevoId = Database::lastInsertId();

                // TODOS los ítems se insertan como filas nuevas, también los "conservados": son
                // ítems de la versión nueva. Los de la versión anterior no se tocan — las
                // ejecuciones viejas (y las en curso) los siguen leyendo tal cual. El orden lo
                // fija la posición en el arreglo.
                $orden = 1;
                foreach ($normalizados as $it) {
                    Database::execute(
                        'INSERT INTO #__items_checklist (template_id, orden, descripcion, obligatorio, creditos, es_cambio_sabanas, activo)
                         VALUES (?, ?, ?, ?, ?, ?, 1)',
                        [$nuevoId, $orden, $it['descripcion'], $it['obligatorio'], $it['creditos'], $it['es_cambio_sabanas']]
                    );
                    $orden++;
                }

                return ['template_id' => $nuevoId, 'version' => $version];
            });
        } catch (\PDOException $e) {
            // 23000 = violación de restricción de integridad (el UNIQUE de raiz_id+version), tanto
            // en SQLite como en MariaDB. Es la carrera de dos guardados a la vez: el que perdió no
            // escribió nada, y le decimos lo mismo que a la pestaña vieja.
            if ((string) $e->getCode() === '23000') {
                throw new ChecklistException(
                    'VERSION_DESACTUALIZADA',
                    'Alguien guardó una versión más nueva de este checklist. Recargá la página para editar sobre la última.',
                    409
                );
            }
            throw $e;
        }
    }

    /**
     * Raíz que agrupa las versiones de un template. Las filas anteriores a la migración del
     * versionado (y las que nunca se editaron) pueden tener raiz_id NULL: ahí la raíz es ella misma.
     */
    private function raizDeTemplate(int $templateId): int
    {
        $fila = Database::fetchOne('SELECT raiz_id FROM #__checklists_template WHERE id = ?', [$templateId]);
        if ($fila === null || $fila['raiz_id'] === null) {
            return $templateId;
        }
        return (int) $fila['raiz_id'];
    }

    /**
     * Historial de versiones de un checklist de tipo: la vigente y todas las anteriores, de la más
     * nueva a la más vieja. Se puede pedir por el id de cualquier versión de la raíz.
     *
     * @return list<array<string, mixed>>
     */
    public function historialDeTemplate(int $templateId): array
    {
        $template = Database::fetchOne(
            'SELECT id, raiz_id FROM #__checklists_template WHERE id = ? AND habitacion_id IS NULL',
            [$templateId]
        );
        if ($template === null) {
            throw new ChecklistException('TEMPLATE_NO_ENCONTRADO', 'El checklist no existe o no se edita desde acá.', 404);
        }
        $raizId = isset($template['raiz_id'])
            ? (int) $template['raiz_id']
            : $templateId;

        return Database::fetchAll(
            'SELECT ct.id, ct.version, ct.nombre, ct.activo, ct.created_at, ct.creado_por,
                    u.nombre AS creado_por_nombre,
                    (SELECT COUNT(*) FROM #__items_checklist ic
                      WHERE ic.template_id = ct.id AND ic.activo = 1) AS items_count,
                    (SELECT COALESCE(SUM(ic.creditos), 0) FROM #__items_checklist ic
                      WHERE ic.template_id = ct.id AND ic.activo = 1 AND ic.obligatorio = 1) AS creditos_total
               FROM #__checklists_template ct
          LEFT JOIN #__usuarios u ON u.id = ct.creado_por
              WHERE ct.raiz_id = ? OR ct.id = ?
              ORDER BY ct.version DESC, ct.id DESC',
            [$raizId, $raizId]
        );
    }

    /**
     * Valida y normaliza los ítems del editor. Descarta filas sin descripción; cada ítem queda con
     * descripción (≤255), obligatorio (0/1), creditos (0..100; solo cuenta para créditos si es
     * obligatorio) y es_cambio_sabanas (0/1). El orden lo fija la posición en el arreglo.
     *
     * @param list<mixed> $items  llega crudo del JSON del cliente, se valida elemento por elemento abajo
     * @return list<array{id?:int, descripcion:string, obligatorio:int, creditos:int, es_cambio_sabanas:int}>
     */
    private function normalizarItemsTemplate(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $descripcion = trim((string) ($item['descripcion'] ?? ''));
            if ($descripcion === '') {
                continue; // fila vacía: se ignora
            }
            if (mb_strlen($descripcion) > 255) {
                $descripcion = mb_substr($descripcion, 0, 255);
            }

            $obligatorio = $this->esVerdadero($item['obligatorio'] ?? true) ? 1 : 0;
            // Los opcionales no dan crédito: se normaliza a 0 en el servidor (no solo en la UI),
            // para no dejar peso "sucio" en la BD si un cliente no-UI manda creditos > 0 sin obligatorio.
            $creditos = $obligatorio === 1 ? max(0, min(100, (int) ($item['creditos'] ?? 1))) : 0;

            $norm = [
                'descripcion' => $descripcion,
                'obligatorio' => $obligatorio,
                'creditos' => $creditos,
                'es_cambio_sabanas' => $this->esVerdadero($item['es_cambio_sabanas'] ?? false) ? 1 : 0,
            ];
            $id = $item['id'] ?? null;
            if ($id !== null && (int) $id > 0) {
                $norm['id'] = (int) $id;
            }
            $out[] = $norm;
        }
        return $out;
    }

    /** Interpreta booleanos que pueden llegar como bool, int o string (JSON o form). */
    private function esVerdadero(mixed $valor): bool
    {
        if (is_bool($valor)) {
            return $valor;
        }
        if (is_int($valor)) {
            return $valor !== 0;
        }
        return in_array(strtolower((string) $valor), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Template vigente del checklist de un TIPO. Cadena de resolución (docs/checklist.md):
     *   override del hotel (solo si el toggle tipos_checklist_por_hotel está activo y se pasa $hotelId)
     *   → checklist compartido del tipo (hotel_id IS NULL).
     * Devuelve null si el tipo aún no tiene ningún checklist (el llamador decide el fallback).
     */
    public function templateParaTipo(int $tipoHabitacionId, ?int $hotelId = null): ?int
    {
        // habitacion_id IS NULL: solo templates "de tipo" (piezas), no los propios de un espacio.
        if ($hotelId !== null && $this->tiposPorHotelActivo()) {
            $override = Database::fetchOne(
                'SELECT id FROM #__checklists_template
                  WHERE tipo_habitacion_id = ? AND hotel_id = ? AND habitacion_id IS NULL AND activo = 1
                  ORDER BY id LIMIT 1',
                [$tipoHabitacionId, $hotelId]
            );
            if ($override !== null) {
                return (int) $override['id'];
            }
        }
        $fila = Database::fetchOne(
            'SELECT id FROM #__checklists_template
              WHERE tipo_habitacion_id = ? AND hotel_id IS NULL AND habitacion_id IS NULL AND activo = 1
              ORDER BY id LIMIT 1',
            [$tipoHabitacionId]
        );
        return $fila === null ? null : (int) $fila['id'];
    }

    /**
     * Resuelve el template de una habitación: primero el propio del espacio (área común), y si no
     * tiene, cae al template de su tipo (pieza de huésped), respetando el override por hotel si está
     * activo. Ver docs/areas-comunes.md y docs/checklist.md
     */
    public function templateParaHabitacion(Habitacion $habitacion): ?int
    {
        $fila = Database::fetchOne(
            'SELECT id FROM #__checklists_template WHERE habitacion_id = ? AND activo = 1 ORDER BY id LIMIT 1',
            [$habitacion->id]
        );
        if ($fila !== null) {
            return (int) $fila['id'];
        }
        return $this->templateParaTipo($habitacion->tipoHabitacionId, $habitacion->hotelId);
    }

    // ----- Tipos, defaults y toggle por hotel -----

    /** Clave del toggle "separar checklists por hotel" en la bolsa de config operativa. */
    private const FLAG_POR_HOTEL = 'tipos_checklist_por_hotel';

    /**
     * ¿El toggle "separar por hotel" está activo? Cuando lo está, la resolución consulta primero el
     * override del hotel; cuando no, todos los hoteles comparten el checklist del tipo. Resiliente:
     * si la tabla/clave no existe (deploy sin migración) devuelve false (comportamiento compartido).
     */
    public function tiposPorHotelActivo(): bool
    {
        try {
            $fila = Database::fetchOne(
                'SELECT valor FROM #__cloudbeds_config WHERE clave = ?',
                [self::FLAG_POR_HOTEL]
            );
        } catch (\Throwable $e) {
            return false;
        }
        return $fila !== null && in_array(strtolower((string) $fila['valor']), ['1', 'true', 'yes', 'on'], true);
    }

    /** Activa o desactiva el toggle. Idempotente (upsert). Requiere checklists.editar (gateado en el Kernel). */
    public function setTiposPorHotel(bool $activo, ?int $actorId = null): void
    {
        $valor = $activo ? '1' : '0';
        $existe = Database::fetchOne('SELECT clave FROM #__cloudbeds_config WHERE clave = ?', [self::FLAG_POR_HOTEL]);
        if ($existe === null) {
            Database::execute(
                'INSERT INTO #__cloudbeds_config (clave, valor, descripcion) VALUES (?, ?, ?)',
                [self::FLAG_POR_HOTEL, $valor, 'Separar los checklists de tipo por hotel (override por propiedad)']
            );
        } else {
            Database::execute(
                "UPDATE #__cloudbeds_config SET valor = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now'), updated_by = ? WHERE clave = ?",
                [$valor, $actorId, self::FLAG_POR_HOTEL]
            );
        }
        Logger::audit($actorId, 'checklist.toggle_por_hotel', 'cloudbeds_config', null, ['activo' => $activo]);
    }

    /**
     * Crea el checklist default de un tipo (los ítems canónicos de database/seeds/checklists.php) y
     * devuelve su template_id. Lo usan el import (proactivo, por cada roomTypeName nuevo) y el
     * lazy-ensure de iniciarEjecucion (red anti-500). $hotelId NULL = checklist compartido del tipo;
     * != NULL = override para ese hotel. No abre transacción propia (participa de la ambiente).
     */
    public function crearTemplateDefaultParaTipo(int $tipoId, string $nombreTipo, ?int $hotelId = null, ?int $actorId = null): int
    {
        Database::execute(
            'INSERT INTO #__checklists_template (tipo_habitacion_id, habitacion_id, hotel_id, nombre, creado_por) VALUES (?, NULL, ?, ?, ?)',
            [$tipoId, $hotelId, 'Checklist estándar — ' . $nombreTipo, $actorId]
        );
        $templateId = Database::lastInsertId();
        // Todo template nace como v1 de su propia raíz (versionado copy-on-write, plan.md §8.6).
        Database::execute('UPDATE #__checklists_template SET raiz_id = ?, version = 1 WHERE id = ?', [$templateId, $templateId]);

        $orden = 1;
        foreach (self::itemsDefault() as $item) {
            Database::execute(
                'INSERT INTO #__items_checklist (template_id, orden, descripcion, obligatorio, es_cambio_sabanas) VALUES (?, ?, ?, ?, ?)',
                [$templateId, $orden++, $item['descripcion'], $item['obligatorio'], $item['es_cambio_sabanas'] ?? 0]
            );
        }
        return $templateId;
    }

    /**
     * Ítems canónicos del checklist default. Fuente única: database/seeds/checklists.php (los mismos
     * que siembra scripts/seed.php). Se leen del archivo para no duplicar la lista.
     *
     * @return list<array{orden:int, descripcion:string, obligatorio:int, es_cambio_sabanas?:int}>
     */
    public static function itemsDefault(): array
    {
        /** @var array{template_default_items: list<array<string, mixed>>} $data */
        $data = require Config::basePath() . '/database/seeds/checklists.php';
        return $data['template_default_items'];
    }

    private function nombreDeTipo(int $tipoId): string
    {
        $fila = Database::fetchOne('SELECT nombre FROM #__tipos_habitacion WHERE id = ?', [$tipoId]);
        return $fila !== null ? (string) $fila['nombre'] : 'Tipo ' . $tipoId;
    }

    private function hotelIdPorCodigo(string $codigo): int
    {
        $fila = Database::fetchOne('SELECT id FROM #__hoteles WHERE codigo = ?', [$codigo]);
        if ($fila === null) {
            throw new ChecklistException('HOTEL_INVALIDO', 'Hotel no encontrado.', 400);
        }
        return (int) $fila['id'];
    }

    /**
     * Hoteles activos para el selector de ámbito del editor (cuando el toggle por hotel está activo).
     *
     * @return list<array{codigo: string, nombre: string}>
     */
    public function hotelesDisponibles(): array
    {
        return array_map(
            static fn(array $f): array => ['codigo' => (string) $f['codigo'], 'nombre' => (string) $f['nombre']],
            Database::fetchAll('SELECT codigo, nombre FROM #__hoteles WHERE activo = 1 ORDER BY id')
        );
    }

    // ----- Ejecución -----

    /**
     * Inicia ejecución del checklist para una habitación asignada al trabajador.
     * Idempotente: si ya existe una ejecución 'en_progreso' la retorna (reanuda).
     */
    public function iniciarEjecucion(int $habitacionId, int $usuarioId, string $fecha, bool $exigirOrden = false): EjecucionChecklist
    {
        $habitacion = $this->habitaciones->obtener($habitacionId);
        if ($habitacion === null) {
            throw new ChecklistException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }
        if (!$this->asignaciones->esHabitacionAsignadaA($habitacionId, $usuarioId, $fecha)) {
            throw new ChecklistException('HABITACION_NO_ASIGNADA', 'Esta habitación no está asignada a ti.', 403);
        }

        // $fecha explícito (no el default "hoy" de obtenerActivaDeHabitacion): con planificación a
        // futuro puede haber una asignación activa de otra fecha con id mayor: sin esto, el
        // "ORDER BY id DESC" interno la elegiría a ella en vez de la de $fecha.
        // v7.26: con dos tarjetas (Día/Noche), la de ESTA persona que se puede trabajar ahora; la de noche antes de
        // su hora, o la de día que ya pasó a la noche, responden con un error claro.
        try {
            $asignacion = $this->asignaciones->tarjetaParaEmpezar($habitacionId, $usuarioId, $fecha);
        } catch (AsignacionException $e) {
            throw new ChecklistException($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        if ($asignacion === null) {
            throw new ChecklistException('ASIGNACION_NO_ACTIVA', 'No hay asignación activa.', 409);
        }
        if (AsignacionService::ventanaDe($asignacion->franja) === 'noche' && AsignacionService::tarjetaNocheDoble()
            && !$habitacion->esEspacioComun && $habitacion->chapa() === Habitacion::NOCHERO_DIA_NOCHE
            && ($habitacion->nocheroHasta === null || $habitacion->nocheroHasta >= $fecha)) {
            // La limpieza de noche de una Día/Noche: si el barrido de hoy no pasó, se hace ahora (ver
            // HabitacionService::prepararLimpiezaDeNoche) y se relee la pieza, que pudo quedar sucia.
            $this->habitaciones->prepararLimpiezaDeNoche($habitacionId, $fecha, $this->cloudbeds, $usuarioId);
            $habitacion = $this->habitaciones->obtener($habitacionId) ?? $habitacion;
        }

        $existente = Database::fetchOne(
            "SELECT * FROM #__ejecuciones_checklist
              WHERE habitacion_id = ? AND asignacion_id = ? AND estado = 'en_progreso'
              ORDER BY id DESC LIMIT 1",
            [$habitacionId, $asignacion->id]
        );
        if ($existente !== null) {
            if ($habitacion->estado === Habitacion::ESTADO_EN_PROGRESO) {
                return EjecucionChecklist::desdeFila($existente);
            }
            // La pieza salió de 'en_progreso' por otro camino («Marcar sucia», «sin aseo», el
            // sync de Cloudbeds) y la ejecución quedó colgando de una asignación que sigue activa.
            // Reanudarla dejaba a la trabajadora en un bucle; se descarta y se sigue como si no
            // existiera.
            $this->descartarEjecucionVencida((int) $existente['id'], $habitacionId, $habitacion->estado, $usuarioId);
        }

        // Candado "una habitación a la vez": el trabajador no puede iniciar una
        // habitación nueva si ya tiene otra en progreso. Reanudar la misma sí se
        // permite (se resuelve arriba). Ver docs/checklist.md y docs/home-trabajador.md.
        //
        // Se acota a las ejecuciones que cuelgan de una asignación ACTIVA de la MISMA
        // fecha (join a asignaciones), en simetría con obtenerEjecucionEnProgresoDeCola:
        //  - Otra fecha: una ejecución huérfana de un turno anterior no aparece hoy en
        //    la cola y no es alcanzable para terminarla ni saltarla.
        //  - Asignación inactiva (a.activa=0): si la habitación fue reasignada a otra
        //    persona, la ejecución del trabajador queda huérfana y tampoco es saltable
        //    ni completable; contarla en el candado lo dejaría trabado sin salida.
        //  - Pieza que ya no está 'en_progreso': la ejecución quedó vencida (ver arriba) y
        //    tampoco se puede terminar; contarla trababa a la trabajadora todo el turno.
        $otraEnProgreso = Database::fetchOne(
            "SELECT ec.habitacion_id
               FROM #__ejecuciones_checklist ec
               JOIN #__asignaciones a ON a.id = ec.asignacion_id
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
              WHERE ec.usuario_id = ? AND ec.estado = 'en_progreso'
                AND ec.habitacion_id != ? AND a.fecha = ? AND a.activa = 1
                AND h.estado = 'en_progreso'
              ORDER BY ec.id DESC LIMIT 1",
            [$usuarioId, $habitacionId, $fecha]
        );
        if ($otraEnProgreso !== null) {
            throw new ChecklistException(
                'YA_TIENE_HABITACION_EN_PROGRESO',
                'Ya tienes una habitación en curso. Termínala o salta antes de empezar otra.',
                409
            );
        }

        // Orden obligatorio (flujo "una habitación a la vez"): el trabajador solo
        // puede iniciar la habitación que le toca ahora (la primera pendiente de su
        // cola), no adelantarse a otra por URL/API directa. No aplica a roles con
        // habitaciones.ver_todas (el controller pasa $exigirOrden=false para ellos).
        // Reanudar la misma habitación en progreso ya se resolvió arriba ($existente).
        if ($exigirOrden) {
            $actual = $this->asignaciones->habitacionActualDeCola($usuarioId, $fecha);
            if ($actual === null) {
                // No le queda NINGUNA pieza empezable: las que tiene asignadas y activas ya
                // están aprobadas (p.ej. el sync las cerró porque Cloudbeds las daba por
                // limpias). Antes caía en "empezá por tu habitación actual" —una habitación
                // que no existe—, así que el trabajador apretaba el botón sin entender por
                // qué no pasaba nada. Caso real del 23/09/2026. Ver docs/home-trabajador.md
                throw new ChecklistException(
                    'SIN_HABITACION_PARA_EMPEZAR',
                    'No tienes ninguna habitación para empezar ahora. Avísale a tu supervisora.',
                    409
                );
            }
            if ((int) $actual['habitacion_id'] !== $habitacionId) {
                throw new ChecklistException(
                    'NO_ES_TU_HABITACION_ACTUAL',
                    'Debes empezar por tu habitación actual.',
                    409
                );
            }
        }

        if ($habitacion->estado !== Habitacion::ESTADO_SUCIA && $habitacion->estado !== Habitacion::ESTADO_RECHAZADA && $habitacion->estado !== Habitacion::ESTADO_EN_PROGRESO) {
            throw new ChecklistException('ESTADO_INVALIDO_PARA_INICIAR', 'La habitación no está en un estado que permita iniciar.', 409);
        }

        $templateId = $this->templateParaHabitacion($habitacion);
        if ($templateId === null && !$habitacion->esEspacioComun) {
            // Red anti-500: un tipo real sin checklist (p.ej. recién detectado en Cloudbeds y aún no
            // importado) no debe bloquear al trabajador. Se crea el checklist default COMPARTIDO del
            // tipo al vuelo y se sigue; el import lo hace de forma proactiva. Ver docs/checklist.md
            $templateId = $this->crearTemplateDefaultParaTipo(
                $habitacion->tipoHabitacionId,
                $this->nombreDeTipo($habitacion->tipoHabitacionId),
                null,
                $usuarioId
            );
        }
        if ($templateId === null) {
            throw new ChecklistException('TEMPLATE_NO_ENCONTRADO', 'No hay checklist template para esta habitación.', 500);
        }

        if ($habitacion->estado === Habitacion::ESTADO_SUCIA || $habitacion->estado === Habitacion::ESTADO_RECHAZADA) {
            $this->habitaciones->cambiarEstado($habitacionId, Habitacion::ESTADO_EN_PROGRESO, $usuarioId, 'ui');
        }

        // Si esta limpieza lleva cambio de sábanas se decide al empezar y queda fijo (v7.7): si
        // Cloudbeds cambia la ocupación a mitad de la limpieza, el checklist no cambia bajo los pies.
        $conSabanas = $this->llevaCambioSabanas($habitacion);
        Database::execute(
            'INSERT INTO #__ejecuciones_checklist (habitacion_id, asignacion_id, usuario_id, template_id, estado, con_cambio_sabanas) VALUES (?, ?, ?, ?, ?, ?)',
            [$habitacionId, $asignacion->id, $usuarioId, $templateId, EjecucionChecklist::ESTADO_EN_PROGRESO, $conSabanas ? 1 : 0]
        );
        $id = Database::lastInsertId();

        // Re-limpieza: hereda los ítems que quedaron bien del intento anterior si esta pieza
        // venía de un rechazo. Así el nuevo trabajador solo completa lo desmarcado y cada ítem
        // conserva a nombre de quién lo hizo (reparto de créditos). Ver docs/creditos-rework.md.
        $heredados = $this->heredarItemsSiEsRelimpieza($habitacionId, $id, $templateId, $asignacion->fecha, $asignacion->franja, $conSabanas);

        // v7.27: los extras de ese día pasan a esta limpieza y su valor queda fijo; en una re-limpieza, viajan.
        if ($habitacion->esEspacioComun) {
            $this->extras->vincularAEjecucion($habitacionId, $asignacion->fecha, $id);
            $this->extras->heredarDeRechazo($habitacionId, $id, $asignacion->fecha, $asignacion->franja);
        }

        // Re-limpieza por un NO de la inspección pre-entrega (v7): si es esa, queda vinculada y no cuenta
        // en los KPIs. Nunca puede impedir que la trabajadora empiece: si falla, solo queda en el log.
        $revisionVinculada = null;
        try {
            $revisionVinculada = RevisionEntregaService::vincularRelimpieza($habitacionId, $id, $fecha);
        } catch (\Throwable $e) {
            Logger::warning('checklist', 'no se pudo revisar si la limpieza es una re-limpieza de la inspección pre-entrega', [
                'habitacion_id' => $habitacionId,
                'ejecucion_id' => $id,
                'error' => $e->getMessage(),
            ], $usuarioId);
        }

        // v7.24: pieza Noche o Día/Noche empezada desde la hora de la tarde → checklist ya marcado. Nunca en
        // una re-limpieza (de un rechazo o de un NO de Recepción): ahí hay algo que corregir de verdad.
        $premarcados = 0;
        if ($heredados === 0 && $revisionVinculada === null) {
            $premarcados = $this->premarcarSiCorresponde($habitacion, $id, $templateId, $fecha, $conSabanas, $usuarioId);
        }

        Logger::audit($usuarioId, 'checklist.iniciar', 'ejecucion_checklist', $id, [
            'habitacion_id' => $habitacionId, 'template_id' => $templateId, 'items_heredados' => $heredados,
            'con_cambio_sabanas' => $conSabanas, 'items_premarcados' => $premarcados,
        ]);

        $fila = Database::fetchOne('SELECT * FROM #__ejecuciones_checklist WHERE id = ?', [$id]);
        return EjecucionChecklist::desdeFila($fila);
    }

    public function obtenerEjecucion(int $id): ?EjecucionChecklist
    {
        $fila = Database::fetchOne('SELECT * FROM #__ejecuciones_checklist WHERE id = ?', [$id]);
        return $fila === null ? null : EjecucionChecklist::desdeFila($fila);
    }

    /**
     * v7.28: Supervisora o Recepción pudieron sumar un cambio de sábanas justo antes de cerrar la limpieza (entre el
     * cálculo de completar() y su candado): se vuelve a mirar dentro de la transacción, para no darlo por hecho sin
     * que se marque el ítem. Es un método aparte para poder probar esa carrera (v7.28.1): con la limpieza leída antes
     * del cambio, completar() ya no lo ve en su primer chequeo. El test lo llama directo; que completar() lo llame no
     * tiene test (no hay costura entre los dos chequeos: HabitacionService es final).
     */
    private function exigirSabanasSumadas(int $ejecucionId, EjecucionChecklist $antes): void
    {
        $actual = $this->obtenerEjecucion($ejecucionId);
        if ($actual !== null && $actual->conCambioSabanas && !$antes->conCambioSabanas
            && $this->calcularProgreso($actual)['obligatorios_pendientes'] > 0) {
            throw new ChecklistException(
                'CHECKLIST_INCOMPLETO',
                'Se agregó un cambio de sábanas a esta limpieza: márcalo para poder terminar.',
                409
            );
        }
    }

    /**
     * Rechaza operar sobre una ejecución HUÉRFANA: si su asignación fue desactivada
     * (activa=0), la habitación fue reasignada a otra persona o desasignada por la
     * supervisora, y quien tenía la ejecución en curso ya no debe poder marcar ni
     * completar (pisaría el estado que dejó el reasignar/desasignar). Ver
     * AsignacionService::desasignar y el comentario del candado en iniciarEjecucion.
     */
    private function exigirAsignacionActiva(EjecucionChecklist $ejec): void
    {
        $activa = Database::fetchOne(
            'SELECT 1 FROM #__asignaciones WHERE id = ? AND activa = 1',
            [$ejec->asignacionId]
        );
        if ($activa === null) {
            throw new ChecklistException(
                'ASIGNACION_INACTIVA',
                'Esta habitación ya no está asignada a ti.',
                409
            );
        }
    }

    /**
     * Borra una ejecución 'en_progreso' cuya pieza ya no está 'en_progreso' (la sacaron por
     * «Marcar sucia», «sin aseo» o el sync de Cloudbeds). Mismo criterio que saltar: el
     * progreso parcial se descarta y el registro queda en audit_log.
     */
    private function descartarEjecucionVencida(int $ejecucionId, int $habitacionId, string $estadoHabitacion, int $usuarioId): void
    {
        Database::transaction(function () use ($ejecucionId): void {
            Database::execute('DELETE FROM #__ejecuciones_items WHERE ejecucion_id = ?', [$ejecucionId]);
            Database::execute(
                "DELETE FROM #__ejecuciones_checklist WHERE id = ? AND estado = 'en_progreso'",
                [$ejecucionId]
            );
        });
        Logger::audit($usuarioId, 'checklist.descartar_vencida', 'ejecucion_checklist', $ejecucionId, [
            'habitacion_id' => $habitacionId,
            'estado_habitacion' => $estadoHabitacion,
        ]);
    }

    /**
     * Devuelve el id de la ejecución 'en_progreso' más reciente para una habitación
     * y trabajador específicos, o null si no existe.
     */
    public function obtenerEjecucionEnProgreso(int $habitacionId, int $usuarioId): ?int
    {
        $fila = Database::fetchOne(
            "SELECT id FROM #__ejecuciones_checklist
              WHERE habitacion_id = ? AND usuario_id = ? AND estado = 'en_progreso'
              ORDER BY id DESC LIMIT 1",
            [$habitacionId, $usuarioId]
        );
        return $fila === null ? null : (int) $fila['id'];
    }

    /**
     * Idempotencia de completar(): si no hay ejecución 'en_progreso', puede ser
     * porque el POST anterior sí llegó al servidor pero la respuesta se perdió
     * por una conexión inestable (ver conversación de soporte, habitación 20).
     * Si la última ejecución de este usuario para la habitación ya quedó
     * 'completada', el reintento debe tratarse como éxito, no como 404.
     */
    public function ultimaEjecucionCompletadaPorUsuario(int $habitacionId, int $usuarioId): bool
    {
        $fila = Database::fetchOne(
            "SELECT estado FROM #__ejecuciones_checklist
              WHERE habitacion_id = ? AND usuario_id = ?
              ORDER BY id DESC LIMIT 1",
            [$habitacionId, $usuarioId]
        );
        return $fila !== null && $fila['estado'] === EjecucionChecklist::ESTADO_COMPLETADA;
    }

    /**
     * Como obtenerEjecucionEnProgreso, pero exige que la ejecución cuelgue de una
     * asignación ACTIVA de la fecha dada (la que el trabajador tiene hoy en su cola).
     * Descarta ejecuciones huérfanas —de turnos anteriores o de asignaciones ya
     * reasignadas— que no deben ser saltables, para no revertir a 'sucia' una
     * habitación que ya limpió y auditó otra persona.
     */
    private function obtenerEjecucionEnProgresoDeCola(int $habitacionId, int $usuarioId, string $fecha): ?int
    {
        // h.estado = 'en_progreso': una ejecución vencida (la pieza salió de en_progreso por
        // otro camino) no se salta; saltarla devolvía a 'sucia' una pieza ya aprobada.
        $fila = Database::fetchOne(
            "SELECT ec.id
               FROM #__ejecuciones_checklist ec
               JOIN #__asignaciones a ON a.id = ec.asignacion_id
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
              WHERE ec.habitacion_id = ? AND ec.usuario_id = ? AND ec.estado = 'en_progreso'
                AND a.fecha = ? AND a.activa = 1 AND h.estado = 'en_progreso'
              ORDER BY ec.id DESC LIMIT 1",
            [$habitacionId, $usuarioId, $fecha]
        );
        return $fila === null ? null : (int) $fila['id'];
    }

    /**
     * Devuelve la última ejecución (cualquier estado) para una habitación, o null.
     * Útil para la pantalla de auditoría que muestra el último checklist completado.
     */
    public function obtenerUltimaEjecucionDeHabitacion(int $habitacionId): ?EjecucionChecklist
    {
        $fila = Database::fetchOne(
            'SELECT * FROM #__ejecuciones_checklist
              WHERE habitacion_id = ?
              ORDER BY id DESC LIMIT 1',
            [$habitacionId]
        );
        return $fila === null ? null : EjecucionChecklist::desdeFila($fila);
    }

    /**
     * Historial de limpiezas de una habitación: ejecuciones (quién, cuándo, en qué
     * quedó) con su veredicto de auditoría si existe. Más recientes primero.
     *
     * Para la vista de detalle con permiso `habitaciones.ver_historial` (Supervisora
     * y Admin; Recepción NO lo tiene). OJO: incluye timestamps de inicio/fin — el
     * trabajador NUNCA debe recibir esta respuesta (su rol no tiene el permiso; el
     * endpoint lo exige).
     *
     * @return list<array<string, mixed>>
     */
    public function historialDeHabitacion(int $habitacionId, int $limite = 20): array
    {
        $limite = max(1, min(100, $limite));
        return $this->consultarHistorialDeHabitacion($habitacionId, $limite);
    }

    /**
     * Historial completo de la habitación, sin el tope de pantalla — para exportar a Excel
     * (botón "Descargar todo" en la ficha, ver habitacion-detalle.php). Mismo permiso y misma
     * consulta que historialDeHabitacion(), solo sin el LIMIT de 20/100.
     *
     * @return list<array<string, mixed>>
     */
    public function historialCompletoDeHabitacion(int $habitacionId): array
    {
        return $this->consultarHistorialDeHabitacion($habitacionId, self::HISTORIAL_EXPORT_MAX);
    }

    /** @return list<array<string, mixed>> */
    private function consultarHistorialDeHabitacion(int $habitacionId, int $limite): array
    {
        return Database::fetchAll(
            "SELECT ec.id, ec.estado, ec.timestamp_inicio, ec.timestamp_fin,
                    u.nombre AS trabajador_nombre,
                    a.veredicto, a.comentario AS auditoria_comentario,
                    a.created_at AS auditoria_at,
                    au.nombre AS auditor_nombre
               FROM #__ejecuciones_checklist ec
               JOIN #__usuarios u ON u.id = ec.usuario_id
          LEFT JOIN #__auditorias a ON a.ejecucion_id = ec.id
          LEFT JOIN #__usuarios au ON au.id = a.auditor_id
              WHERE ec.habitacion_id = ?
              ORDER BY ec.id DESC
              LIMIT {$limite}",
            [$habitacionId]
        );
    }

    /**
     * Estado detallado de una ejecución con sus items y progreso.
     *
     * @return array<string, mixed>
     */
    public function estadoEjecucion(int $ejecucionId): array
    {
        $ejec = $this->obtenerEjecucion($ejecucionId);
        if ($ejec === null) {
            throw new ChecklistException('EJECUCION_NO_ENCONTRADA', 'Ejecución no encontrada.', 404);
        }

        // Sin cambio de sábanas, los ítems «Sábanas» no se muestran (v7.7): ni a la trabajadora ni
        // en la inspección, que lee esta misma lista.
        $items = Database::fetchAll(
            "SELECT ic.id, ic.orden, ic.descripcion, ic.obligatorio, ic.es_cambio_sabanas,
                    COALESCE(ei.marcado, 0) AS marcado,
                    COALESCE(ei.desmarcado_por_auditor, 0) AS desmarcado_por_auditor,
                    ei.marcado_por
               FROM #__items_checklist ic
          LEFT JOIN #__ejecuciones_items ei
                 ON ei.item_id = ic.id AND ei.ejecucion_id = ?
              WHERE ic.template_id = ? AND ic.activo = 1" . self::filtroSabanas($ejec->conCambioSabanas) . "
              ORDER BY ic.orden, ic.id",
            [$ejecucionId, $ejec->templateId]
        );

        // v7.27: en un área, los extras van al final de la misma lista, con el id en negativo.
        if ($this->esDeArea($ejec->habitacionId)) {
            $items = array_merge($items, $this->extras->deEjecucion($ejecucionId));
        }

        // Re-limpieza de un rechazo: la vista muestra el motivo arriba del checklist y en rojo
        // los ítems que la supervisora desmarcó (v6.21).
        $rechazo = $this->rechazoQueSeRehace($ejec);
        $rechazados = $rechazo === null ? [] : array_flip($rechazo['items']);
        foreach ($items as &$item) {
            $item['rechazado_por_supervisora'] = isset($rechazados[(int) $item['id']]) ? 1 : 0;
        }
        unset($item);

        $progreso = $this->calcularProgreso($ejec);

        return [
            'ejecucion' => $ejec->toArrayPublico(),
            'items' => $items,
            'progreso' => $progreso,
            'rechazo' => $rechazo,
        ];
    }

    /**
     * Si la ejecución es la re-limpieza de un rechazo: el motivo que escribió la supervisora, su
     * nombre y los ítems de ESTA ejecución que ella desmarcó. Es la misma regla con que
     * heredarItemsSiEsRelimpieza() pasa los ítems que quedaron bien: el último intento
     * inspeccionado de la pieza antes de este fue rechazado y es del mismo ciclo (misma fecha de
     * turno y misma franja). Un rechazo de ayer que nadie rehízo no se muestra: hoy es otro aseo y
     * el checklist parte de cero (R4, v6.17). Vale también para quien recibe la pieza reasignada.
     *
     * Los ítems se emparejan por descripción, como en la herencia: si alguien editó el checklist
     * entre el rechazo y la re-limpieza, los ids cambian. Si a la pieza le cambiaron el checklist
     * (otra raíz), queda el motivo sin ítems en rojo.
     *
     * @return array{comentario: ?string, auditor_nombre: ?string, items: list<int>}|null
     */
    private function rechazoQueSeRehace(EjecucionChecklist $ejec): ?array
    {
        $anterior = Database::fetchOne(
            "SELECT ec.id, ec.template_id, a.veredicto, a.comentario, u.nombre AS auditor_nombre,
                    asg.fecha, asg.franja
               FROM #__ejecuciones_checklist ec
               JOIN #__auditorias a ON a.ejecucion_id = ec.id
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
          LEFT JOIN #__usuarios u ON u.id = a.auditor_id
              WHERE ec.habitacion_id = ? AND ec.estado = 'auditada' AND ec.id < ?
              ORDER BY ec.id DESC LIMIT 1",
            [$ejec->habitacionId, $ejec->id]
        );
        if ($anterior === null || $anterior['veredicto'] !== 'rechazado') {
            return null;
        }

        $actual = Database::fetchOne('SELECT fecha, franja FROM #__asignaciones WHERE id = ?', [$ejec->asignacionId]);
        if ($actual === null
            || (string) $anterior['fecha'] !== (string) $actual['fecha']
            || ($anterior['franja'] ?? null) !== ($actual['franja'] ?? null)) {
            return null;
        }

        $items = [];
        if ($this->raizDeTemplate((int) $anterior['template_id']) === $this->raizDeTemplate($ejec->templateId)) {
            $porDescripcion = [];
            foreach ($this->itemsDelTemplate($ejec->templateId) as $item) {
                $porDescripcion[$item['descripcion']] ??= (int) $item['id'];
            }
            $desmarcados = Database::fetchAll(
                'SELECT ic.descripcion
                   FROM #__ejecuciones_items ei
                   JOIN #__items_checklist ic ON ic.id = ei.item_id
                  WHERE ei.ejecucion_id = ? AND ei.desmarcado_por_auditor = 1',
                [(int) $anterior['id']]
            );
            foreach ($desmarcados as $d) {
                $destino = $porDescripcion[$d['descripcion']] ?? null;
                if ($destino !== null) {
                    $items[$destino] = $destino;
                }
            }
        }
        if ($this->esDeArea($ejec->habitacionId)) {
            foreach ($this->extras->rechazados((int) $anterior['id'], $ejec->id) as $extra) {
                $items[$extra] = $extra;
            }
        }

        $comentario = $anterior['comentario'] === null ? null : trim((string) $anterior['comentario']);

        return [
            'comentario' => $comentario === '' ? null : $comentario,
            'auditor_nombre' => $anterior['auditor_nombre'] === null ? null : (string) $anterior['auditor_nombre'],
            'items' => array_values($items),
        ];
    }

    /**
     * Marca/desmarca un item. Persistencia tap-a-tap.
     *
     * @return array<string, mixed> progreso actual
     */
    public function marcarItem(int $ejecucionId, int $itemId, bool $marcado, int $usuarioId): array
    {
        $ejec = $this->obtenerEjecucion($ejecucionId);
        if ($ejec === null) {
            throw new ChecklistException('EJECUCION_NO_ENCONTRADA', 'Ejecución no encontrada.', 404);
        }
        if ($ejec->usuarioId !== $usuarioId) {
            throw new ChecklistException('EJECUCION_AJENA', 'Esta ejecución no es tuya.', 403);
        }
        if ($ejec->estado !== EjecucionChecklist::ESTADO_EN_PROGRESO) {
            throw new ChecklistException('EJECUCION_NO_EDITABLE', 'No se puede modificar una ejecución ya completada.', 409);
        }
        $this->exigirAsignacionActiva($ejec);

        // v7.27: un id negativo es un extra del área (ver ExtrasAreasService).
        if ($itemId < 0) {
            $this->extras->marcar($ejecucionId, -$itemId, $marcado, $usuarioId);
            return $this->calcularProgreso($ejec);
        }

        $item = Database::fetchOne(
            'SELECT id, es_cambio_sabanas FROM #__items_checklist WHERE id = ? AND template_id = ? AND activo = 1',
            [$itemId, $ejec->templateId]
        );
        if ($item === null) {
            throw new ChecklistException('ITEM_INVALIDO', 'El item no pertenece al template de esta ejecución.', 400);
        }
        // Ítem oculto (v7.7): la pantalla no lo muestra, pero tampoco se acepta por la API, porque
        // marcarlo daría créditos de un trabajo que esta limpieza no lleva.
        if (!$ejec->conCambioSabanas && (int) $item['es_cambio_sabanas'] === 1) {
            throw new ChecklistException('ITEM_NO_APLICA', 'Esta limpieza no lleva cambio de sábanas.', 409);
        }

        $existente = Database::fetchOne(
            'SELECT id, marcado, marcado_por FROM #__ejecuciones_items WHERE ejecucion_id = ? AND item_id = ?',
            [$ejecucionId, $itemId]
        );
        // Ítem heredado de una re-limpieza (lo marcó otra persona en el intento anterior): solo
        // lectura, también en el backend. Si no, con un PUT directo se desmarcaba y volvía a marcar
        // y pasaba a nombre de quien lo tocó, llevándose los créditos de quien lo hizo.
        // Volver a marcarlo no cambia nada (no se reescribe marcado_por): se responde el progreso.
        if ($existente !== null && (int) $existente['marcado'] === 1
            && $existente['marcado_por'] !== null && (int) $existente['marcado_por'] !== $usuarioId) {
            if ($marcado) {
                return $this->calcularProgreso($ejec);
            }
            throw new ChecklistException('ITEM_HEREDADO', 'Este ítem ya lo dejó listo otra persona.', 403);
        }
        // marcado_por = quién dejó el ítem marcado (null al desmarcar). Clave para repartir
        // créditos en re-limpieza: cada ítem queda a nombre de quien lo completó.
        $marcadoPor = $marcado ? $usuarioId : null;
        if ($existente === null) {
            Database::execute(
                'INSERT INTO #__ejecuciones_items (ejecucion_id, item_id, marcado, marcado_por) VALUES (?, ?, ?, ?)',
                [$ejecucionId, $itemId, $marcado ? 1 : 0, $marcadoPor]
            );
        } else {
            Database::execute(
                "UPDATE #__ejecuciones_items SET marcado = ?, marcado_por = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
                [$marcado ? 1 : 0, $marcadoPor, (int) $existente['id']]
            );
        }

        Logger::audit(
            $usuarioId,
            $marcado ? 'checklist.marcar_item' : 'checklist.desmarcar_item',
            'ejecucion_checklist',
            $ejecucionId,
            ['item_id' => $itemId]
        );

        return $this->calcularProgreso($ejec);
    }

    /**
     * Marca la habitación como terminada. Valida 100% obligatorios. Sin tiempo mínimo desde que
     * se empezó (v7.10, decisión de Nicolás 18/10/2026: antes eran 3 min, y un mínimo propio por
     * área común desde la v7.6).
     */
    public function completar(int $ejecucionId, int $usuarioId): void
    {
        $ejec = $this->obtenerEjecucion($ejecucionId);
        if ($ejec === null) {
            throw new ChecklistException('EJECUCION_NO_ENCONTRADA', 'Ejecución no encontrada.', 404);
        }
        if ($ejec->usuarioId !== $usuarioId) {
            throw new ChecklistException('EJECUCION_AJENA', 'Esta ejecución no es tuya.', 403);
        }
        if ($ejec->estado !== EjecucionChecklist::ESTADO_EN_PROGRESO) {
            throw new ChecklistException('EJECUCION_NO_EDITABLE', 'Ejecución ya completada.', 409);
        }
        $this->exigirAsignacionActiva($ejec);

        $progreso = $this->calcularProgreso($ejec);
        if ($progreso['obligatorios_pendientes'] > 0) {
            throw new ChecklistException('CHECKLIST_INCOMPLETO', 'Faltan items obligatorios por marcar.', 409);
        }

        $habitacion = $this->habitaciones->obtener($ejec->habitacionId);

        // Cerrar la ejecución y pasar la pieza a inspección van juntos: si el cambio de estado
        // fallaba, la ejecución quedaba 'completada' con la pieza sin tocar, y el reintento del
        // trabajador se daba por bueno sin que la pieza llegara nunca a la auditoría.
        Database::transactionImmediate(function () use ($ejecucionId, $ejec, $usuarioId): void {
            $estadoHab = Database::fetchColumn(
                'SELECT estado FROM #__habitaciones WHERE id = ?' . Database::forUpdate(),
                [$ejec->habitacionId]
            );
            if ($estadoHab !== Habitacion::ESTADO_EN_PROGRESO) {
                throw new ChecklistException(
                    'HABITACION_NO_EN_PROGRESO',
                    'Esta habitación cambió de estado mientras la limpiabas. Vuelve al inicio para ver tu habitación actual.',
                    409
                );
            }
            $this->exigirSabanasSumadas($ejecucionId, $ejec);
            $cerradas = Database::execute(
                "UPDATE #__ejecuciones_checklist
                    SET estado = 'completada',
                        timestamp_fin = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
                  WHERE id = ? AND estado = 'en_progreso'",
                [$ejecucionId]
            );
            if ($cerradas !== 1) {
                throw new ChecklistException('EJECUCION_NO_EDITABLE', 'Ejecución ya completada.', 409);
            }
            $this->habitaciones->cambiarEstado($ejec->habitacionId, Habitacion::ESTADO_COMPLETADA_PENDIENTE_AUDITORIA, $usuarioId, 'ui');
            // La limpieza completa que pedía la salida de un bloqueo (v7.8) ya se hizo.
            self::apagarLimpiezaCompletaPendiente($ejec->habitacionId);
            // v7.28: y el cambio de sábanas manual, si esta limpieza llevó sábanas.
            self::apagarSabanasManual($ejec->habitacionId, $ejecucionId);
        });

        // Áreas comunes pasan por la misma auditoría que las piezas de huésped —
        // ver docs/areas-comunes.md (antes se auto-cerraban directo a aprobada).
        $esEspacio = $habitacion !== null && $habitacion->esEspacioComun;

        // La nota de Recepción es para "la próxima limpieza": una vez completada, ya cumplió
        // su propósito. Se limpia acá (no en el veredicto de auditoría) porque el trabajador
        // ya hizo lo que pedía, sin importar si después se aprueba/rechaza.
        if ($habitacion !== null && $habitacion->notaRecepcion !== null) {
            $this->habitaciones->quitarNota($ejec->habitacionId);
        }
        // v7.28: el aviso «Pieza desocupada» era para que se limpiara; ya se limpió.
        HabitacionService::apagarDesocupada($ejec->habitacionId);

        Logger::audit($usuarioId, 'checklist.completar', 'ejecucion_checklist', $ejecucionId, [
            'habitacion_id' => $ejec->habitacionId, 'es_espacio_comun' => $esEspacio,
        ]);

        // Si esta habitación/espacio había sido saltado hoy, terminarlo hace que la
        // condición desaparezca: se resuelve la alerta P2 para que no quede colgada en la
        // bandeja de la supervisora. Ver docs/home-supervisora.md (ciclo de vida de alertas).
        $alertas = $this->alertas ?? new AlertasService();
        $alertas->resolverPorDedupe(
            AlertaActiva::TIPO_HABITACION_SALTADA,
            "saltada:{$ejec->habitacionId}"
        );

        try {
            $svc = $this->predictivas ?? new AlertasPredictivasService();
            $turno = Database::fetchOne(
                'SELECT t.hora_fin
                   FROM #__usuarios_turnos ut
                   JOIN #__turnos t ON t.id = ut.turno_id
                  WHERE ut.usuario_id = ? AND ut.fecha = ?
                  ORDER BY ut.id DESC LIMIT 1',
                // Fecha local, no date('now') de la BD (UTC): desde las 20-21 h ya era «mañana».
                [$usuarioId, date('Y-m-d')]
            );
            if ($turno !== null) {
                $svc->evaluarTrabajador($usuarioId, date('Y-m-d'), (string) $turno['hora_fin'], date('H:i'));
            }
        } catch (\Throwable $e) {
            Logger::error('alertas_predictivas', 'fallo recálculo post-completar', [
                'mensaje' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Atajo administrativo (Admin/Supervisora): marca la habitación como limpia sin pasar
     * por el checklist de un trabajador. Salta la LIMPIEZA, no la auditoría: la habitación
     * queda 'completada_pendiente_auditoria' y sigue el flujo normal de veredicto
     * (AuditoriaService::emitirVeredicto), sin tocarlo.
     *
     * No suma créditos a nadie (ReportesService los calcula desde ejecuciones_items.marcado_por):
     * si crea una ejecución nueva, va sin ítems marcados. Si ya había una ejecución 'en_progreso'
     * de un trabajador real, la cierra conservando lo que ese trabajador sí marcó.
     */
    public function marcarLimpiaManual(int $habitacionId, int $actorId): void
    {
        $habitacion = $this->habitaciones->obtener($habitacionId);
        if ($habitacion === null) {
            throw new ChecklistException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }

        $estadosValidos = [Habitacion::ESTADO_SUCIA, Habitacion::ESTADO_EN_PROGRESO, Habitacion::ESTADO_RECHAZADA];
        if (!in_array($habitacion->estado, $estadosValidos, true)) {
            throw new ChecklistException(
                'ESTADO_INVALIDO_PARA_MARCAR_LIMPIA',
                'La habitación no está en un estado que permita marcarla como limpia.',
                409
            );
        }

        Database::transaction(function () use ($habitacion, $actorId) {
            $habitacionId = $habitacion->id;
            $estado = $habitacion->estado;

            if ($estado === Habitacion::ESTADO_RECHAZADA) {
                $this->habitaciones->cambiarEstado($habitacionId, Habitacion::ESTADO_SUCIA, $actorId, 'ui');
                $estado = Habitacion::ESTADO_SUCIA;
            }

            if ($estado === Habitacion::ESTADO_EN_PROGRESO) {
                $ejecFila = Database::fetchOne(
                    "SELECT id FROM #__ejecuciones_checklist WHERE habitacion_id = ? AND estado = 'en_progreso' ORDER BY id DESC LIMIT 1",
                    [$habitacionId]
                );
                if ($ejecFila !== null) {
                    // Fuerza el cierre sin exigir 100% de obligatorios: conserva lo que el
                    // trabajador real ya marcó (sus créditos no se tocan).
                    Database::execute(
                        "UPDATE #__ejecuciones_checklist SET estado = 'completada', timestamp_fin = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
                        [(int) $ejecFila['id']]
                    );
                } else {
                    // Inconsistencia: la habitación dice 'en_progreso' pero no hay ejecución viva.
                    // Se trata igual que 'sucia' (crea una ejecución vacía a nombre del actor).
                    $estado = Habitacion::ESTADO_SUCIA;
                }
            }

            if ($estado === Habitacion::ESTADO_SUCIA) {
                $asignacion = $this->asignaciones->obtenerActivaDeHabitacion($habitacionId);
                if ($asignacion !== null) {
                    $asignacionId = $asignacion->id;
                } else {
                    // Fila técnica: no hay trabajador real asignado. Se inserta directo (sin pasar
                    // por AsignacionService) para no disparar candados/reglas pensadas para colas
                    // de trabajadores reales. Solo satisface la FK NOT NULL de ejecuciones_checklist.
                    Database::execute(
                        'INSERT INTO #__asignaciones (habitacion_id, usuario_id, asignado_por, orden_cola, fecha, activa) VALUES (?, ?, ?, 0, ?, 1)',
                        [$habitacionId, $actorId, $actorId, date('Y-m-d')]
                    );
                    $asignacionId = Database::lastInsertId();
                }

                $templateId = $this->templateParaHabitacion($habitacion);
                if ($templateId === null && !$habitacion->esEspacioComun) {
                    $templateId = $this->crearTemplateDefaultParaTipo(
                        $habitacion->tipoHabitacionId,
                        $this->nombreDeTipo($habitacion->tipoHabitacionId),
                        null,
                        $actorId
                    );
                }
                if ($templateId === null) {
                    throw new ChecklistException('TEMPLATE_NO_ENCONTRADO', 'No hay checklist template para esta habitación.', 500);
                }

                $this->habitaciones->cambiarEstado($habitacionId, Habitacion::ESTADO_EN_PROGRESO, $actorId, 'ui');

                // con_cambio_sabanas con la misma regla que una limpieza normal: en la inspección se
                // ve el mismo checklist que habría tenido la trabajadora.
                Database::execute(
                    "INSERT INTO #__ejecuciones_checklist (habitacion_id, asignacion_id, usuario_id, template_id, estado, timestamp_fin, con_cambio_sabanas) VALUES (?, ?, ?, ?, 'completada', strftime('%Y-%m-%dT%H:%M:%fZ', 'now'), ?)",
                    [$habitacionId, $asignacionId, $actorId, $templateId, $this->llevaCambioSabanas($habitacion) ? 1 : 0]
                );
            }

            $this->habitaciones->cambiarEstado($habitacionId, Habitacion::ESTADO_COMPLETADA_PENDIENTE_AUDITORIA, $actorId, 'ui');
            self::apagarLimpiezaCompletaPendiente($habitacionId);
            self::apagarSabanasManual($habitacionId);

            // Mismo criterio que completar(): la nota era para esta limpieza, y aunque haya
            // sido un atajo administrativo, ya cumplió su propósito.
            if ($habitacion->notaRecepcion !== null) {
                $this->habitaciones->quitarNota($habitacionId);
            }
            // v7.28: igual que al terminar la limpieza, se apaga «Pieza desocupada».
            HabitacionService::apagarDesocupada($habitacionId);
        });

        Logger::audit($actorId, 'habitacion.marcar_limpia_manual', 'habitacion', $habitacionId, [
            'estado_original' => $habitacion->estado,
        ]);
    }

    /**
     * Válvula de escape: el trabajador no puede terminar la habitación actual
     * (huésped no salió, falta insumo, etc.). Cierra la ejecución en progreso,
     * devuelve la habitación a 'sucia' y la manda al final de su cola para poder
     * reintentarla más tarde en el turno. La alerta a la supervisora la levanta
     * el controller.
     *
     * Desde la v7.3 (gerencia, 10/10/2026: sin cuadros de texto) la pantalla manda $opcionId, una opción
     * activa de la lista «saltar» (Ajustes → Checklists y listas), y el motivo es su nombre. $motivo como
     * texto queda para llamadas internas.
     *
     * @return array{habitacion_id:int, motivo:string}
     */
    public function saltarEjecucion(int $habitacionId, int $usuarioId, string $motivo, string $fecha, ?int $opcionId = null): array
    {
        // Solo se puede saltar la ejecución en curso que cuelga de una asignación
        // ACTIVA de hoy (la que el trabajador ve en su cola). Acotarlo evita saltar
        // una ejecución huérfana que revertiría a 'sucia' una habitación ya auditada
        // por otra persona (inmutabilidad post-auditoría). Ver docs/home-trabajador.md §7.
        $ejecId = $this->obtenerEjecucionEnProgresoDeCola($habitacionId, $usuarioId, $fecha);
        if ($ejecId === null) {
            throw new ChecklistException(
                'EJECUCION_NO_ENCONTRADA',
                'No tienes esta habitación en curso.',
                404
            );
        }

        if ($opcionId !== null) {
            try {
                $motivo = (new ListasOpcionesService())->opcionActiva('saltar', $opcionId)['nombre'];
            } catch (ListasOpcionesException $e) {
                throw new ChecklistException($e->codigo, $e->getMessage(), $e->httpStatus);
            }
        }
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw new ChecklistException('MOTIVO_REQUERIDO', 'Indica un motivo para saltar la habitación.', 400);
        }
        // Cap de largo server-side: un texto enorme se persistiría tres veces (audit_log, alertas_activas,
        // bitacora_alertas) y ensuciaría la bandeja de alertas. Las opciones de la lista llegan a 60.
        if (mb_strlen($motivo) > 200) {
            $motivo = mb_substr($motivo, 0, 200);
        }

        $alertas = $this->alertas ?? new AlertasService();

        // Todas las escrituras del salto son atómicas: si algo falla a mitad,
        // se revierte y la habitación no queda en un estado inconsistente
        // (ejecución borrada pero habitación aún 'en_progreso', o sin alerta).
        Database::transaction(function () use ($habitacionId, $usuarioId, $motivo, $fecha, $ejecId, $alertas, $opcionId): void {
            // Se descarta el progreso parcial: la ejecución abandonada se elimina
            // (sus items caen por cascade). Cuando el trabajador la retome, empieza
            // desde cero. El registro del salto queda en audit_log y en la alerta.
            Logger::audit($usuarioId, 'checklist.saltar', 'ejecucion_checklist', $ejecId, [
                'habitacion_id' => $habitacionId,
                'motivo' => $motivo,
                'opcion_id' => $opcionId,
            ]);

            Database::execute('DELETE FROM #__ejecuciones_items WHERE ejecucion_id = ?', [$ejecId]);
            Database::execute('DELETE FROM #__ejecuciones_checklist WHERE id = ?', [$ejecId]);

            // La habitación vuelve a estar disponible para limpiar.
            $this->habitaciones->cambiarEstado($habitacionId, Habitacion::ESTADO_SUCIA, $usuarioId, 'ui');

            // Al final de la cola del trabajador, para que reaparezca después.
            $this->asignaciones->enviarAlFinalDeCola($habitacionId, $usuarioId, $fecha, $usuarioId);

            // Alerta a la supervisora (P2). El trabajador nunca la ve.
            $trabajador = Database::fetchOne('SELECT nombre FROM #__usuarios WHERE id = ?', [$usuarioId]);
            $hab = Database::fetchOne('SELECT numero, hotel_id, es_espacio_comun, es_prueba FROM #__habitaciones WHERE id = ?', [$habitacionId]);
            $nombreTrab = $trabajador['nombre'] ?? 'Un trabajador';
            $numero = $hab['numero'] ?? (string) $habitacionId;
            $hotelId = isset($hab['hotel_id']) ? (int) $hab['hotel_id'] : null;
            // Los espacios comunes van por la misma cola que las piezas (funcionan como
            // habitaciones), pero el texto se adapta para que no diga "Habitación Piscina".
            $esEspacio = (bool) ($hab['es_espacio_comun'] ?? false);
            $tituloAlerta = $esEspacio ? "Espacio {$numero} saltado" : "Habitación {$numero} saltada";
            $lugar = $esEspacio ? "el espacio {$numero}" : "la habitación {$numero}";

            // v7.5: la habitación de prueba no levanta la alerta a las supervisoras.
            if (((int) ($hab['es_prueba'] ?? 0)) === 1) {
                return;
            }
            $alertas->levantar(
                AlertaActiva::TIPO_HABITACION_SALTADA,
                $tituloAlerta,
                "{$nombreTrab} no pudo terminar {$lugar}: {$motivo}.",
                ['habitacion_id' => $habitacionId, 'usuario_id' => $usuarioId, 'motivo' => $motivo, 'opcion_id' => $opcionId],
                $hotelId,
                // Dedupe por habitación (sin fecha): una habitación saltada es una
                // condición por pieza, y así completar() puede resolverla sin adivinar
                // la fecha exacta del salto. Consistente con habitacion_rechazada.
                "saltada:{$habitacionId}",
            );
        });

        // Fuera de la transacción (llamada de red a Cloudbeds, no debe retener el lock de BD).
        // Redundante casi siempre (la pieza venía de 'en_progreso', que ya era 'dirty' en Cloudbeds
        // desde que se inició), pero barato y consistente con el resto de los avisos salientes.
        $this->avisarCloudbedsSucia($habitacionId);

        return ['habitacion_id' => $habitacionId, 'motivo' => $motivo];
    }

    // Ver el mismo método y su porqué en AsignacionService::avisarCloudbedsSucia().
    private function avisarCloudbedsSucia(int $habitacionId): void
    {
        try {
            $habitacion = $this->habitaciones->obtener($habitacionId);
            if ($habitacion === null || $habitacion->cloudbedsRoomId === null) {
                return;
            }
            $sync = $this->cloudbeds ?? new CloudbedsSyncService(CloudbedsClient::desdeConfig());
            $sync->escribirEstadoDirty($habitacion);
        } catch (\Throwable $e) {
            Logger::warning('cloudbeds', 'avisarCloudbedsSucia falló (no crítico)', [
                'habitacion_id' => $habitacionId, 'mensaje' => $e->getMessage(),
            ]);
        }
    }

    /** @return array{marcados:int,total:int,porcentaje:int,obligatorios_total:int,obligatorios_marcados:int,obligatorios_pendientes:int} */
    private function calcularProgreso(EjecucionChecklist $ejec): array
    {
        // Los ítems «Sábanas» ocultos (v7.7) no cuentan: sin ellos se puede terminar.
        $fila = Database::fetchOne(
            "SELECT
                SUM(CASE WHEN ic.activo = 1 THEN 1 ELSE 0 END) AS total,
                SUM(CASE WHEN ic.activo = 1 AND COALESCE(ei.marcado, 0) = 1 THEN 1 ELSE 0 END) AS marcados,
                SUM(CASE WHEN ic.activo = 1 AND ic.obligatorio = 1 THEN 1 ELSE 0 END) AS obligatorios_total,
                SUM(CASE WHEN ic.activo = 1 AND ic.obligatorio = 1 AND COALESCE(ei.marcado, 0) = 1 THEN 1 ELSE 0 END) AS obligatorios_marcados
               FROM #__items_checklist ic
          LEFT JOIN #__ejecuciones_items ei
                 ON ei.item_id = ic.id AND ei.ejecucion_id = ?
              WHERE ic.template_id = ?" . self::filtroSabanas($ejec->conCambioSabanas),
            [$ejec->id, $ejec->templateId]
        );
        $total = (int) ($fila['total'] ?? 0);
        $marcados = (int) ($fila['marcados'] ?? 0);
        $oblTotal = (int) ($fila['obligatorios_total'] ?? 0);
        $oblMarcados = (int) ($fila['obligatorios_marcados'] ?? 0);
        // v7.27: los extras de un área son obligatorios: sin ellos no se puede terminar.
        if ($this->esDeArea($ejec->habitacionId)) {
            $extras = $this->extras->progreso($ejec->id);
            $total += $extras['total'];
            $marcados += $extras['marcados'];
            $oblTotal += $extras['total'];
            $oblMarcados += $extras['marcados'];
        }
        return [
            'marcados' => $marcados,
            'total' => $total,
            'porcentaje' => $total === 0 ? 0 : (int) round($marcados * 100 / $total),
            'obligatorios_total' => $oblTotal,
            'obligatorios_marcados' => $oblMarcados,
            'obligatorios_pendientes' => $oblTotal - $oblMarcados,
        ];
    }

    /**
     * Marca items como desmarcados por auditor. Usado por AuditoriaService.
     *
     * @param list<int> $itemIds
     */
    public function desmarcarPorAuditor(int $ejecucionId, array $itemIds, int $templateId): void
    {
        if ($itemIds === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
        // Un ítem «Sábanas» que esta limpieza no llevaba (v7.7) no se vio en la inspección: no se acepta.
        $ejec = $this->obtenerEjecucion($ejecucionId);
        $validos = Database::fetchAll(
            "SELECT ic.id FROM #__items_checklist ic WHERE ic.template_id = ? AND ic.id IN ($placeholders)"
                . self::filtroSabanas($ejec === null || $ejec->conCambioSabanas),
            array_merge([$templateId], $itemIds)
        );
        $validosIds = array_map(static fn(array $f) => (int) $f['id'], $validos);
        if (count($validosIds) !== count($itemIds)) {
            throw new ChecklistException('ITEMS_DESMARCADOS_INVALIDO', 'Algunos items no pertenecen al template.', 400);
        }

        foreach ($itemIds as $itemId) {
            $ex = Database::fetchOne(
                'SELECT id FROM #__ejecuciones_items WHERE ejecucion_id = ? AND item_id = ?',
                [$ejecucionId, $itemId]
            );
            if ($ex === null) {
                Database::execute(
                    'INSERT INTO #__ejecuciones_items (ejecucion_id, item_id, marcado, desmarcado_por_auditor) VALUES (?, ?, 0, 1)',
                    [$ejecucionId, $itemId]
                );
            } else {
                // Se conserva marcado_por: el ítem fallido sigue atribuido a quien lo marcó mal,
                // para que cuente como intento fallido en SU denominador de créditos (castiga el %).
                // No se hereda a la re-limpieza (marcado=0); quien lo rehaga crea su propia fila.
                Database::execute(
                    "UPDATE #__ejecuciones_items SET marcado = 0, desmarcado_por_auditor = 1, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
                    [(int) $ex['id']]
                );
            }
        }
    }

    /**
     * Si el último veredicto de la habitación fue un rechazo, copia a la nueva ejecución los
     * ítems que quedaron marcados (los que el auditor NO desmarcó) del intento anterior, con su
     * marcado_por original. Así el nuevo trabajador solo completa lo desmarcado y cada ítem
     * conserva a nombre de quién lo hizo (reparto de créditos). Devuelve cuántos ítems heredó.
     *
     * Se detecta por el último veredicto (no por el estado): al reasignar, la pieza ya pasó de
     * 'rechazada' a 'sucia'. Tras una aprobación (ciclo nuevo) no hereda.
     *
     * Solo dentro del MISMO ciclo: misma fecha de turno y misma franja que la asignación nueva
     * (R4, v6.17). Un rechazo de ayer que nadie rehízo no le regala sus ítems a la limpieza de
     * hoy: la pieza se volvió a ensuciar, es otro aseo, y los créditos iban a parar a quien la
     * limpió ayer (y a contar en el día de hoy).
     *
     * Si la ejecución nueva no lleva cambio de sábanas (v7.7), los ítems «Sábanas» no se heredan:
     * quedarían marcados y ocultos, dando créditos de un trabajo que esta limpieza no lleva.
     */
    private function heredarItemsSiEsRelimpieza(int $habitacionId, int $nuevaEjecucionId, int $templateId, string $fecha, ?string $franja, bool $conSabanas = true): int
    {
        $anterior = Database::fetchOne(
            "SELECT ec.id, ec.template_id, a.veredicto, asg.fecha, asg.franja
               FROM #__ejecuciones_checklist ec
               JOIN #__auditorias a ON a.ejecucion_id = ec.id
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
              WHERE ec.habitacion_id = ? AND ec.estado = 'auditada'
              ORDER BY ec.id DESC LIMIT 1",
            [$habitacionId]
        );
        if ($anterior === null || $anterior['veredicto'] !== 'rechazado') {
            return 0;
        }
        if ((string) $anterior['fecha'] !== $fecha || ($anterior['franja'] ?? null) !== $franja) {
            return 0;
        }

        // Solo se hereda entre versiones del MISMO checklist. Si a la habitación le cambiaron el
        // tipo entre el rechazo y la re-limpieza, el intento viejo corrió con otro checklist y
        // emparejar por descripción cruzaría marcas entre listas distintas (dos checklists pueden
        // compartir el texto "Limpiar baño" sin ser el mismo trabajo).
        if ($this->raizDeTemplate((int) $anterior['template_id']) !== $this->raizDeTemplate($templateId)) {
            return 0;
        }

        // Ítems que quedaron marcados en el intento rechazado, con su descripción. La descripción
        // es la que hace de puente: si entre el rechazo y la re-limpieza alguien editó el checklist,
        // el intento viejo apunta a los ítems de SU versión y esta ejecución corre con los de la
        // versión nueva (ids distintos). Emparejar por id daría cero herencias en silencio y le
        // haría remarcar todo al segundo trabajador, robándole los créditos al primero.
        $marcados = Database::fetchAll(
            'SELECT ei.item_id, ei.marcado_por, ic.descripcion
               FROM #__ejecuciones_items ei
               JOIN #__items_checklist ic ON ic.id = ei.item_id
              WHERE ei.ejecucion_id = ? AND ei.marcado = 1',
            [(int) $anterior['id']]
        );
        if ($marcados === []) {
            return 0;
        }

        // Ítems vigentes de la ejecución nueva, indexados por descripción (si hubiera dos ítems con
        // el mismo texto, gana el primero: alcanza uno solo para no violar el UNIQUE de la tabla).
        $porDescripcion = [];
        foreach ($this->itemsDelTemplate($templateId) as $item) {
            if (!$conSabanas && (int) $item['es_cambio_sabanas'] === 1) {
                continue;
            }
            $porDescripcion[$item['descripcion']] ??= (int) $item['id'];
        }

        $heredados = 0;
        $usados = [];
        foreach ($marcados as $m) {
            $destino = $porDescripcion[$m['descripcion']] ?? null;
            // Un ítem que ya no existe en la versión vigente (lo quitaron o lo renombraron) no se
            // hereda: en el checklist de hoy ese trabajo ya no está.
            if ($destino === null || isset($usados[$destino])) {
                continue;
            }
            $usados[$destino] = true;
            $heredados += Database::execute(
                'INSERT INTO #__ejecuciones_items (ejecucion_id, item_id, marcado, marcado_por) VALUES (?, ?, 1, ?)',
                [$nuevaEjecucionId, $destino, $m['marcado_por']]
            );
        }

        return $heredados;
    }

    /**
     * v7.24 (reunión del 08/11/2026; plan aprobado el 09/11): si la pieza tiene chapa Noche o Día/Noche vigente
     * ese día y la limpieza empieza desde la hora de la tarde (Ajustes → Hora de la tarde), todos los ítems
     * nacen marcados a nombre de quien limpia: créditos normales y se termina de un toque. La ejecución queda
     * `premarcada = 1` (para revisarlas después y fuera del tiempo promedio de las alertas predictivas).
     *
     * No premarca: áreas comunes, piezas Día, otro día que no sea hoy, antes de la hora, ni la re-limpieza de
     * un rechazo (ahí hay ítems que corregir; además, los heredados chocarían con UNIQUE(ejecucion_id, item_id)).
     * Sin cambio de sábanas, los ítems «Sábanas» no se marcan: quedarían ocultos dando créditos.
     * Cambia la regla «la limpieza arranca de cero» de docs/limpiezas-multiples-dia.md §2 para estas piezas.
     *
     * @return int cuántos ítems quedaron marcados
     */
    private function premarcarSiCorresponde(Habitacion $habitacion, int $ejecucionId, int $templateId, string $fecha, bool $conSabanas, int $usuarioId): int
    {
        if ($habitacion->esEspacioComun || $habitacion->chapa() === 'dia') {
            return 0;
        }
        if ($habitacion->nocheroHasta !== null && $habitacion->nocheroHasta < $fecha) {
            return 0; // la marca ya no está vigente ese día
        }
        if ($fecha !== date('Y-m-d') || $this->horaActual() < (new HoraTardeService())->hora()) {
            return 0;
        }
        $fila = Database::fetchOne('SELECT * FROM #__ejecuciones_checklist WHERE id = ?', [$ejecucionId]);
        if ($fila === null || $this->rechazoQueSeRehace(EjecucionChecklist::desdeFila($fila)) !== null) {
            return 0;
        }

        $marcados = 0;
        foreach ($this->itemsDelTemplate($templateId) as $item) {
            if (!$conSabanas && (int) $item['es_cambio_sabanas'] === 1) {
                continue;
            }
            $marcados += Database::execute(
                'INSERT INTO #__ejecuciones_items (ejecucion_id, item_id, marcado, marcado_por) VALUES (?, ?, 1, ?)',
                [$ejecucionId, (int) $item['id'], $usuarioId]
            );
        }
        Database::execute('UPDATE #__ejecuciones_checklist SET premarcada = 1 WHERE id = ?', [$ejecucionId]);
        Logger::info('checklist', 'checklist premarcado (pieza con chapa, desde la hora de la tarde)', [
            'habitacion_id' => $habitacion->id, 'ejecucion_id' => $ejecucionId, 'chapa' => $habitacion->chapa(), 'items' => $marcados,
        ], $usuarioId);
        return $marcados;
    }

    /**
     * ¿La limpieza que empieza ahora en esta pieza lleva cambio de sábanas? Regla en
     * SabanasService::llevaCambioSabanas() con la última ocupación que trajo el sync de Cloudbeds.
     * Las áreas comunes no tienen ocupación ni ítems de sábanas: siempre «sí» (nada se oculta).
     */
    private function llevaCambioSabanas(Habitacion $habitacion): bool
    {
        if ($habitacion->esEspacioComun) {
            return true;
        }
        $fila = Database::fetchOne(
            'SELECT h.cb_frontdesk_status, h.cb_arrival_date, h.cb_ocupacion_sync_at, h.limpieza_completa_pendiente,
                    ho.sabanas_cada_n_dias, ' . SabanasService::SQL_COLUMNAS_PIEZA . '
               FROM #__habitaciones h
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE h.id = ?',
            [$habitacion->id]
        );
        // La primera limpieza después de una mantención o de cerrada es completa, con sábanas (v7.8).
        return $fila === null
            || (int) $fila['limpieza_completa_pendiente'] === 1
            || $this->sabanas->llevaCambioSabanas($fila, date('Y-m-d'));
    }

    /** v7.8: la pieza ya tuvo la limpieza completa que pedía la salida de un bloqueo en Cloudbeds. */
    private static function apagarLimpiezaCompletaPendiente(int $habitacionId): void
    {
        Database::execute(
            'UPDATE #__habitaciones SET limpieza_completa_pendiente = 0 WHERE id = ? AND limpieza_completa_pendiente = 1',
            [$habitacionId]
        );
    }

    /**
     * v7.28: el cambio de sábanas manual pendiente se hizo: se apaga y se guarda el día, desde el que se cuenta el
     * próximo cambio. Con $ejecucionId solo si esa limpieza llevó sábanas (al terminarla); sin él, siempre («Marcar
     * limpia» lo da por hecho, igual que la limpieza completa tras un bloqueo).
     */
    private static function apagarSabanasManual(int $habitacionId, ?int $ejecucionId = null): void
    {
        $sql = 'UPDATE #__habitaciones SET sabanas_manual_pendiente = 0, sabanas_manual_el = ?
                 WHERE id = ? AND sabanas_manual_pendiente = 1';
        $params = [date('Y-m-d'), $habitacionId];
        if ($ejecucionId !== null) {
            $sql .= ' AND EXISTS (SELECT 1 FROM #__ejecuciones_checklist ec WHERE ec.id = ? AND ec.con_cambio_sabanas = 1)';
            $params[] = $ejecucionId;
        }
        Database::execute($sql, $params);
    }

    /**
     * Condición SQL que deja fuera los ítems «Sábanas» de una limpieza que no lleva cambio de
     * sábanas (v7.7). Espera el alias `ic` de items_checklist. Sin parámetros: es una constante.
     */
    private static function filtroSabanas(bool $conCambioSabanas): string
    {
        return $conCambioSabanas ? '' : ' AND ic.es_cambio_sabanas = 0';
    }
}
