<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;
use Atankalama\Limpieza\Helpers\Fechas;
use Atankalama\Limpieza\Models\AlertaActiva;
use Atankalama\Limpieza\Models\Habitacion;

final class HabitacionService
{
    // La hora del barrido ya no es 16:00 fijo: es la «hora de la tarde» de Ajustes (HoraTardeService, v7.23).

    /**
     * v7.23: «dia», «noche» o «dia_noche» desde una fila con es_nochero y nochero_modo (las listas que viajan
     * crudas a la pantalla: Habitaciones, Asignaciones, Inspección). Sin marca, «dia». Con $fecha (y la fila con
     * nochero_hasta), una marca que ya no está vigente ese día también es «dia»: sirve para planificar un día futuro.
     *
     * @param array<string, mixed> $fila
     */
    public static function chapaDeFila(array $fila, ?string $fecha = null): string
    {
        if (((int) ($fila['es_nochero'] ?? 0)) !== 1) {
            return 'dia';
        }
        if ($fecha !== null && isset($fila['nochero_hasta']) && (string) $fila['nochero_hasta'] < $fecha) {
            return 'dia';
        }
        return ($fila['nochero_modo'] ?? null) === Habitacion::NOCHERO_NOCHE ? Habitacion::NOCHERO_NOCHE : Habitacion::NOCHERO_DIA_NOCHE;
    }

    /** Desde esta hora (Chile) se avisa qué marcas de nochero vencen hoy (una vez por día). */
    public const HORA_AVISO_NOCHEROS = '08:00';

    /** Tipo de la notificación «nocheros que vencen hoy» (bandeja + push). */
    public const NOTIF_NOCHEROS_POR_VENCER = 'nochero_por_vencer';

    /** nota_recepcion es TEXT, pero un texto sin límite en la UI es poco práctico para leer rápido. */
    private const NOTA_MAX = 500;

    /** Tope del historial de movimientos exportado a Excel — anti-catástrofe, no un límite de negocio real. */
    private const MOVIMIENTOS_EXPORT_MAX = 5000;

    public function __construct(
        private readonly EstadoHabitacionService $estados = new EstadoHabitacionService(),
        private readonly SabanasService $sabanas = new SabanasService(),
        private readonly AsignacionService $asignaciones = new AsignacionService(),
        private readonly PushService $push = new PushService(),
        private readonly AlertasService $alertas = new AlertasService(),
    ) {
    }

    /**
     * Lista habitaciones con filtros opcionales.
     *
     * @param 'ambos'|'1_sur'|'inn'|null $hotel    código del hotel ('ambos' = sin filtro)
     * @param string|null                $estado  estado específico
     * @return array<int, array<string, mixed>>   filas con hotel_codigo y tipo_nombre incluidos
     */
    public function listar(?string $hotel = 'ambos', ?string $estado = null, bool $incluirPrueba = false, bool $verDesocupada = false): array
    {
        // es_espacio_comun = 0: el listado de habitaciones es solo piezas de huésped; las áreas
        // comunes tienen su propia pantalla (EspacioService). Ver docs/areas-comunes.md
        $where = ['h.activa = 1', 'h.es_espacio_comun = 0'];
        // v7.5: la habitación de prueba solo la lista quien tiene habitaciones.ver_prueba.
        if (!$incluirPrueba) {
            $where[] = HabitacionesPrueba::sqlSinPrueba();
        }
        // Asignación activa de HOY, para mostrar a quién le corresponde cada pieza (mismo
        // patrón que AsignacionService::vistaConsolidada). Puede haber varias asignaciones
        // activas de una habitación en fechas distintas (planificación a futuro), pero como
        // este JOIN fija fecha = hoy, sigue habiendo como máximo una por habitación y el
        // LEFT JOIN no duplica filas. v7.26: una Día/Noche puede tener dos hoy (día y noche): el
        // JOIN toma una sola, la operativa (sqlTarjetaOperativa).
        $params = self::paramsTarjetaOperativa();

        if ($hotel !== null && $hotel !== 'ambos') {
            $where[] = 'ho.codigo = ?';
            $params[] = $hotel;
        }

        if ($estado !== null) {
            if (!in_array($estado, Habitacion::ESTADOS_VALIDOS, true)) {
                throw new HabitacionException('ESTADO_INVALIDO', "Estado inválido: {$estado}.", 400);
            }
            $where[] = 'h.estado = ?';
            $params[] = $estado;
        }

        $sql = 'SELECT h.*, ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre, th.nombre AS tipo_nombre,
                       ho.sabanas_cada_n_dias, ua.nombre AS asignado_a_nombre, ' . SabanasService::SQL_COLUMNAS_PIEZA . '
                  FROM #__habitaciones h
                  JOIN #__hoteles ho ON ho.id = h.hotel_id
                  JOIN #__tipos_habitacion th ON th.id = h.tipo_habitacion_id
             LEFT JOIN #__asignaciones asig ON asig.id = ' . self::sqlTarjetaOperativa() . '
             LEFT JOIN #__usuarios ua ON ua.id = asig.usuario_id
                 WHERE ' . implode(' AND ', $where) . '
              ORDER BY ho.codigo, h.numero';

        $filas = Database::fetchAll($sql, $params);
        return array_map(function (array $f) use ($verDesocupada) {
            // Cast explícito: a diferencia de Edificio::desdeFila() (que sí castea su id),
            // esta fila viaja cruda desde PDO. edificios.php compara edificio_id/piso con
            // === contra el id tipado de /api/edificios — sin este cast, un driver que
            // devuelva estas columnas como string rompe esa comparación en silencio.
            $f['id'] = (int) $f['id'];
            $f['hotel_id'] = (int) $f['hotel_id'];
            $f['edificio_id'] = $f['edificio_id'] !== null ? (int) $f['edificio_id'] : null;
            $f['piso'] = $f['piso'] !== null ? (int) $f['piso'] : null;
            // Mismo problema que arriba pero con booleanos: MariaDB devuelve TINYINT como
            // string ("0"/"1"), y "0" es truthy en JS — el botón "N" del listado se pintaría
            // activo en TODAS las habitaciones sin este cast. Ver docs/nocheros.md
            $f['es_nochero'] = ((int) ($f['es_nochero'] ?? 0)) === 1;
            $f['es_prueba'] = ((int) ($f['es_prueba'] ?? 0)) === 1;
            // v7.23: la chapa vigente hoy, ya resuelta («dia», «noche» o «dia_noche»).
            $f['chapa'] = self::chapaDeFila($f, date('Y-m-d'));
            // v7.28: «Pieza desocupada» vigente hoy (número rojo en la tarjeta), solo para quien tiene permiso de verla.
            $f = self::anotarDesocupada($f, $verDesocupada);
            return $this->sabanas->anotarFila($f);
        }, $filas);
    }

    /**
     * v7.26: subconsulta con la tarjeta de HOY que se muestra de una pieza (alias `h`): con dos (Día/Noche), la de
     * la ventana que corresponde a esta hora (la de noche desde la hora de la tarde); si no, la más nueva.
     * Parámetros: paramsTarjetaOperativa().
     */
    private static function sqlTarjetaOperativa(): string
    {
        return "(SELECT a2.id FROM #__asignaciones a2
                  WHERE a2.habitacion_id = h.id AND a2.fecha = ? AND a2.activa = 1
                  ORDER BY (CASE WHEN a2.franja = 'noche' THEN ? ELSE ? END), a2.id DESC LIMIT 1)";
    }

    /** @return list<string|int> */
    private static function paramsTarjetaOperativa(): array
    {
        $deNoche = date('H:i') >= (new HoraTardeService())->hora();
        return [date('Y-m-d'), $deNoche ? 0 : 1, $deNoche ? 1 : 0];
    }

    public function obtener(int $id): ?Habitacion
    {
        $fila = Database::fetchOne('SELECT * FROM #__habitaciones WHERE id = ?', [$id]);
        return $fila === null ? null : Habitacion::desdeFila($fila);
    }

    /**
     * Detalle enriquecido (hotel, tipo). null si no existe.
     *
     * @return array<string, mixed>|null
     */
    public function obtenerDetalle(int $id): ?array
    {
        // asignado_a_nombre: a quién está asignada HOY (como en listar()); el detalle lo muestra a quien no la
        // tiene en su cola, en vez de decir «pendiente de asignación».
        $fila = Database::fetchOne(
            'SELECT h.*, ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre, th.nombre AS tipo_nombre,
                    ua.nombre AS asignado_a_nombre
               FROM #__habitaciones h
               JOIN #__hoteles ho ON ho.id = h.hotel_id
               JOIN #__tipos_habitacion th ON th.id = h.tipo_habitacion_id
          LEFT JOIN #__asignaciones asig ON asig.id = ' . self::sqlTarjetaOperativa() . '
          LEFT JOIN #__usuarios ua ON ua.id = asig.usuario_id
              WHERE h.id = ?',
            [...self::paramsTarjetaOperativa(), $id]
        );
        if ($fila === null) {
            return null;
        }
        // Mismo cast que listar()/es_nochero: MariaDB devuelve TINYINT como string ("0"/"1"),
        // truthy en JS. null se preserva (pieza nunca sincronizada con Cloudbeds).
        $fila['cb_ocupada'] = isset($fila['cb_ocupada'])
            ? ((int) $fila['cb_ocupada']) === 1
            : null;
        $fila['es_prueba'] = ((int) ($fila['es_prueba'] ?? 0)) === 1;
        return $fila;
    }

    /**
     * Guarda la ocupación sincronizada desde Cloudbeds (getHousekeepingStatus + getReservationAssignments).
     * Es contexto para priorizar y para la regla de sábanas; NO cambia el 'estado' de limpieza. Ver docs/ocupacion-y-sabanas.md
     *
     * @param string|null $frontdeskStatus check-in|check-out|stayover|turnover|unused (o null si desconocido)
     * @param string|null $huesped         guestName de getReservationAssignments (texto libre, puede incluir
     *                                     empresa); null si no hay reserva activa asignada a la pieza.
     * @param int|null    $huespedes       adultos + niños en la pieza hoy (o los que salieron hoy si ya no
     *                                     queda nadie), de getReservations; null si no se sabe.
     * @param int|null    $huespedesLlegan adultos + niños que llegan hoy y aún no hacen check-in.
     */
    public function actualizarOcupacionCloudbeds(
        int $id,
        ?string $frontdeskStatus,
        ?bool $ocupada,
        ?string $arrivalDate,
        ?string $departureDate,
        ?string $huesped = null,
        ?string $cloudbedsRoomName = null,
        ?int $huespedes = null,
        ?int $huespedesLlegan = null,
    ): void {
        Database::execute(
            "UPDATE #__habitaciones
                SET cb_frontdesk_status = ?, cb_ocupada = ?, cb_arrival_date = ?, cb_departure_date = ?,
                    cb_huesped = ?, cloudbeds_room_name = ?, cb_huespedes = ?, cb_huespedes_llegan = ?,
                    cb_ocupacion_sync_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
              WHERE id = ?",
            [
                $frontdeskStatus,
                $ocupada === null ? null : ($ocupada ? 1 : 0),
                $arrivalDate,
                $departureDate,
                $huesped,
                $cloudbedsRoomName,
                $huespedes,
                $huespedesLlegan,
                $id,
            ]
        );
    }

    public function actualizarEstructura(int $id, ?int $edificioId, ?string $edificio, ?int $piso, ?int $usuarioId = null): void
    {
        $habitacion = $this->obtener($id);
        if ($habitacion === null) {
            throw new HabitacionException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }

        Database::execute(
            "UPDATE #__habitaciones
                SET edificio_id = ?, edificio = ?, piso = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
              WHERE id = ?",
            [
                $edificioId,
                $edificio,
                $piso,
                $id,
            ]
        );

        Logger::info('habitaciones', 'estructura_actualizada', [
            'habitacion_id' => $id,
            'edificio_id' => $edificioId,
            'edificio' => $edificio,
            'piso' => $piso,
        ], $usuarioId);
    }

    /**
     * Pone (o cambia) la chapa de una habitación, con su vigencia (v7.23: Noche o Día/Noche; sin marca es Día).
     *  - Día/Noche: huésped de turno día Y turno noche (hotel minero), aseo dos veces al día. Mientras esté
     *    vigente, desde la hora de la tarde el barrido la vuelve a 'sucia' si ya quedó aprobada
     *    (ver listarNocherosVigentesEnEstadoTerminal). Es lo que era «nochero» hasta la v7.22.
     *  - Noche: un aseo, en la tarde. No entra al barrido: queda sucia por el «sucio» diario de Cloudbeds.
     * Ver docs/nocheros.md.
     *
     * @param string $hasta último día vigente ('YYYY-MM-DD'), desde hoy en adelante (sin
     *                       vigencia mínima: puede ser 1 día, 4, 7, 15... según lo pida el huésped).
     * @param string $modo  Habitacion::NOCHERO_DIA_NOCHE (por defecto) o Habitacion::NOCHERO_NOCHE.
     */
    public function marcarNochero(
        int $id,
        string $hasta,
        ?int $usuarioId = null,
        ?CloudbedsSyncService $sync = null,
        ?string $horaActual = null,
        string $modo = Habitacion::NOCHERO_DIA_NOCHE,
    ): Habitacion {
        $habitacion = $this->obtener($id);
        if ($habitacion === null) {
            throw new HabitacionException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }
        if (!in_array($modo, Habitacion::NOCHERO_MODOS, true)) {
            throw new HabitacionException('MODO_INVALIDO', 'Elige Noche o Día/Noche.', 400);
        }

        $fechaHasta = \DateTime::createFromFormat('Y-m-d', $hasta);
        if ($fechaHasta === false || $fechaHasta->format('Y-m-d') !== $hasta) {
            throw new HabitacionException('FECHA_INVALIDA', 'Fecha inválida, usa el formato YYYY-MM-DD.', 400);
        }
        $hoy = date('Y-m-d');
        if ($hasta < $hoy) {
            throw new HabitacionException(
                'NOCHERO_FECHA_PASADA',
                'La fecha de vigencia no puede ser anterior a hoy.',
                400
            );
        }

        Database::execute(
            "UPDATE #__habitaciones SET es_nochero = 1, nochero_hasta = ?, nochero_modo = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
            [$hasta, $modo, $id]
        );

        Logger::info('habitaciones', 'nochero_marcado', ['habitacion_id' => $id, 'hasta' => $hasta, 'modo' => $modo], $usuarioId);
        Logger::audit($usuarioId, 'habitacion.marcar_nochero', 'habitacion', $id, ['hasta' => $hasta, 'modo' => $modo], 'ui');

        // Día/Noche marcada después de la hora de la tarde y ya aprobada: el barrido la tomaría recién en
        // la próxima pasada del cron (hasta 10 min). Se barre al tiro, con el mismo efecto (v6.17, pedido
        // de Nicolás tras los nocheros del INN del 02/10/2026). Una Noche no se barre nunca.
        $horaActual ??= date('H:i');
        if ($modo === Habitacion::NOCHERO_DIA_NOCHE && $horaActual >= (new HoraTardeService())->hora()) {
            $hoy = date('Y-m-d');
            $candidata = Database::fetchOne(
                'SELECT * FROM #__habitaciones
                  WHERE id = ? AND activa = 1 AND es_nochero = 1 AND nochero_modo = ? AND nochero_hasta >= ?
                    AND (nochero_ultima_reversion IS NULL OR nochero_ultima_reversion < ?)
                    AND estado IN (?, ?, ?)',
                [$id, Habitacion::NOCHERO_DIA_NOCHE, $hoy, $hoy, ...Habitacion::ESTADOS_APROBADOS]
            );
            if ($candidata !== null) {
                $this->barrerNochero(Habitacion::desdeFila($candidata), $hoy, $sync, $usuarioId, 'ui');
            }
        }

        return $this->obtener($id);
    }

    /** Quita la marca de nochero de una habitación. No requiere motivo (decisión de UX: un solo paso). */
    public function desmarcarNochero(int $id, ?int $usuarioId = null): Habitacion
    {
        $habitacion = $this->obtener($id);
        if ($habitacion === null) {
            throw new HabitacionException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }

        Database::execute(
            "UPDATE #__habitaciones SET es_nochero = 0, nochero_hasta = NULL, nochero_modo = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
            [Habitacion::NOCHERO_DIA_NOCHE, $id]
        );

        Logger::audit($usuarioId, 'habitacion.desmarcar_nochero', 'habitacion', $id, [], 'ui');

        return $this->obtener($id);
    }

    /**
     * Deja (o reemplaza) la nota de Recepción para la mucama: instrucción puntual para la
     * próxima limpieza de esta habitación (ej. "cliente pidió cama extra"). Una nota activa
     * por habitación, no historial — se autolimpia al completar la ejecución
     * (ver ChecklistService::completar()). Avisa al trabajador con la asignación activa de
     * hoy, si ya tiene una (mismo patrón que AuditoriaService::crearAlertaRechazo).
     */
    public function agregarNota(int $id, string $nota, int $actorId): Habitacion
    {
        $habitacion = $this->obtener($id);
        if ($habitacion === null) {
            throw new HabitacionException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }

        $nota = trim($nota);
        if ($nota === '') {
            throw new HabitacionException('NOTA_VACIA', 'La nota no puede estar vacía.', 400);
        }
        if (mb_strlen($nota) > self::NOTA_MAX) {
            throw new HabitacionException(
                'NOTA_MUY_LARGA',
                'La nota no puede superar los ' . self::NOTA_MAX . ' caracteres.',
                400
            );
        }

        Database::execute(
            "UPDATE #__habitaciones
                SET nota_recepcion = ?, nota_recepcion_autor_id = ?,
                    nota_recepcion_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now'),
                    updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
              WHERE id = ?",
            [$nota, $actorId, $id]
        );

        // El texto viaja en el audit_log (no solo el largo) para que el historial de
        // movimientos de la ficha pueda mostrar el mensaje después de que la nota se borre
        // sola al completar la limpieza. Ver obtenerMovimientos().
        Logger::audit($actorId, 'habitacion.agregar_nota', 'habitacion', $id, ['nota' => $nota], 'ui');

        // Si nadie la tiene asignada todavía, la nota queda igual guardada y la verá quien la
        // abra (o al asignarse) sin notificación push — no es un error, solo no hay a quién avisar aún.
        $asignacion = $this->asignaciones->obtenerActivaDeHabitacion($id);
        if ($asignacion !== null) {
            // PushService::notificar() persiste en la campanita Y manda push real al
            // dispositivo (si está suscrito y en turno) — antes solo quedaba en la campanita.
            $this->push->notificar(
                [$asignacion->usuarioId],
                "Mensaje de Recepción — Hab. {$habitacion->numero}",
                $nota,
                "/habitaciones/{$id}",
                [],
                true,
                'nota_recepcion',
            );
        }

        return $this->obtener($id);
    }

    /** Quita la nota de Recepción sin esperar a que se complete la limpieza (ej. se dejó por error). */
    public function quitarNota(int $id, ?int $actorId = null): Habitacion
    {
        $habitacion = $this->obtener($id);
        if ($habitacion === null) {
            throw new HabitacionException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }

        Database::execute(
            "UPDATE #__habitaciones
                SET nota_recepcion = NULL, nota_recepcion_autor_id = NULL, nota_recepcion_at = NULL,
                    updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
              WHERE id = ?",
            [$id]
        );

        Logger::audit($actorId, 'habitacion.quitar_nota', 'habitacion', $id, [], 'ui');

        return $this->obtener($id);
    }

    /** v7.28: quién ve «Pieza desocupada» (el número rojo). Marcarla es habitaciones.marcar_desocupada (Kernel). */
    public const PERMISO_VER_DESOCUPADA = 'habitaciones.ver_desocupada';

    /**
     * v7.28 «Pieza desocupada» (pedido del 16/11/2026): Recepción avisa que el huésped ya dejó la pieza y el número
     * de la tarjeta se pone rojo. Solo anota la marca: no cambia el estado de la pieza, no reinicia la pre-entrega,
     * no avisa a Cloudbeds ni manda notificaciones. Vale el día en que se marcó (ver anotarDesocupada()) y se borra
     * al terminar la limpieza o con «Marcar limpia» (ChecklistService). Marcarla de nuevo actualiza la hora.
     *
     * @return array{desocupada: bool, desocupada_hora: ?string}
     */
    public function marcarDesocupada(int $id, int $actorId): array
    {
        $this->exigirPiezaDeHuesped($id);
        Database::execute(
            "UPDATE #__habitaciones
                SET desocupada_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now'), desocupada_por = ?,
                    updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
              WHERE id = ?",
            [$actorId, $id]
        );
        Logger::audit($actorId, 'habitacion.marcar_desocupada', 'habitacion', $id, [], 'ui');
        return $this->estadoDesocupada($id);
    }

    /**
     * Quita la marca «Pieza desocupada» a mano (se puso por error).
     *
     * @return array{desocupada: bool, desocupada_hora: ?string}
     */
    public function quitarDesocupada(int $id, int $actorId): array
    {
        $this->exigirPiezaDeHuesped($id);
        Database::execute(
            "UPDATE #__habitaciones
                SET desocupada_at = NULL, desocupada_por = NULL,
                    updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
              WHERE id = ?",
            [$id]
        );
        Logger::audit($actorId, 'habitacion.quitar_desocupada', 'habitacion', $id, [], 'ui');
        return $this->estadoDesocupada($id);
    }

    /**
     * Borra la marca porque la pieza ya se limpió (terminar la limpieza o «Marcar limpia»). Sin audit_log propio: lo
     * que quedó registrado es la limpieza.
     */
    public static function apagarDesocupada(int $id): void
    {
        Database::execute(
            'UPDATE #__habitaciones SET desocupada_at = NULL, desocupada_por = NULL WHERE id = ? AND desocupada_at IS NOT NULL',
            [$id]
        );
    }

    /**
     * Agrega a una fila con `desocupada_at` (cruda de la BD) los datos que usa la tarjeta: `desocupada` (la marca es
     * de hoy, día de Santiago) y `desocupada_hora` ('H:i' local). Una marca de un día anterior que nadie limpió ya no
     * cuenta: se apaga sola al leer, sin cron.
     *
     * Sin el permiso habitaciones.ver_desocupada ($puedeVer = false) la fila sale sin ninguno de estos datos: la
     * marca no viaja al navegador de quien no la puede ver.
     *
     * @param array<string, mixed> $fila
     * @return array<string, mixed>
     */
    public static function anotarDesocupada(array $fila, bool $puedeVer = true): array
    {
        if (!$puedeVer) {
            unset($fila['desocupada_at'], $fila['desocupada_por']);
            return $fila;
        }
        $at = isset($fila['desocupada_at']) && $fila['desocupada_at'] !== '' ? (string) $fila['desocupada_at'] : null;
        $vigente = $at !== null && Fechas::fechaLocalDeUtc($at) === date('Y-m-d');
        $fila['desocupada'] = $vigente;
        $fila['desocupada_hora'] = $vigente ? Fechas::horaMinutoLocalDeUtc($at) : null;
        unset($fila['desocupada_at'], $fila['desocupada_por']);
        return $fila;
    }

    /** @return array{desocupada: bool, desocupada_hora: ?string} */
    private function estadoDesocupada(int $id): array
    {
        $fila = self::anotarDesocupada(
            Database::fetchOne('SELECT desocupada_at FROM #__habitaciones WHERE id = ?', [$id]) ?? []
        );
        return ['desocupada' => (bool) $fila['desocupada'], 'desocupada_hora' => $fila['desocupada_hora']];
    }

    /** La marca «Pieza desocupada» es de piezas de huésped: un área común no tiene huésped que se vaya. */
    private function exigirPiezaDeHuesped(int $id): void
    {
        $habitacion = $this->obtener($id);
        if ($habitacion === null || !$habitacion->activa) {
            throw new HabitacionException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }
        if ($habitacion->esEspacioComun) {
            throw new HabitacionException('ES_AREA_COMUN', 'Un área común no tiene huésped: no se puede marcar como desocupada.', 400);
        }
    }

    /**
     * Apaga la marca de las habitaciones cuya vigencia ya venció (nochero_hasta < $hoy): vuelven a Día. No
     * toca 'estado' — solo limpia la marca para que la chapa no siga viéndose puesta sola.
     * Desde la v7.23 el cron la llama en cada pasada, a cualquier hora (antes, solo desde las 16:00: una marca
     * vencida seguía puesta toda la mañana). Ver scripts/sync-cloudbeds.php y docs/nocheros.md.
     *
     * @return int cantidad de habitaciones desactivadas
     */
    public function desactivarNocherosVencidos(string $hoy): int
    {
        return Database::execute(
            "UPDATE #__habitaciones SET es_nochero = 0, nochero_hasta = NULL, nochero_modo = ?,
                    updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
              WHERE es_nochero = 1 AND nochero_hasta < ?",
            [Habitacion::NOCHERO_DIA_NOCHE, $hoy]
        );
    }

    /**
     * Habitaciones "nochero" vigentes hoy que ya quedaron APROBADAS (aprobada,
     * aprobada_con_observacion, aprobada_automatica) — candidatas a revertir a 'sucia' desde las
     * la hora de la tarde. Una RECHAZADA no entra (R4, v6.17): la limpieza de la mañana todavía no está hecha;
     * el barrido espera a que se rehaga y apruebe, y recién ahí pide la de la tarde (sigue sin
     * barrer hoy, así que el tick siguiente a la aprobación la toma). Antes la mandaba a 'sucia',
     * se perdía la marca de rechazo y la re-limpieza de la mañana pasaba por la de la tarde. No
     * incluye 'en_progreso' ni 'completada_pendiente_auditoria': no se interrumpe un aseo en
     * curso ni se salta una auditoría pendiente por el cron. Ver Habitacion::estaEnEstadoTerminal().
     *
     * Excluye las que YA se revirtieron hoy (nochero_ultima_reversion = hoy): el cron tickea cada
     * 10 min, y si el trabajador termina la segunda limpieza y la aprueban de nuevo antes de que
     * termine el día, no debe volver a mandarla a 'sucia' — el nochero dispara UNA reversión por
     * día, no una por cada vez que la pieza vuelve a quedar aprobada.
     *
     * @return list<Habitacion>
     */
    public function listarNocherosVigentesEnEstadoTerminal(string $hoy): array
    {
        // v7.23: solo Día/Noche (dos aseos). Una Noche tiene un aseo, en la tarde: nada que barrer.
        $filas = Database::fetchAll(
            'SELECT * FROM #__habitaciones
              WHERE activa = 1 AND es_nochero = 1 AND nochero_modo = ? AND nochero_hasta >= ?
                AND (nochero_ultima_reversion IS NULL OR nochero_ultima_reversion < ?)
                AND estado IN (?, ?, ?)',
            [
                Habitacion::NOCHERO_DIA_NOCHE,
                $hoy,
                $hoy,
                Habitacion::ESTADO_APROBADA,
                Habitacion::ESTADO_APROBADA_CON_OBSERVACION,
                Habitacion::ESTADO_APROBADA_AUTOMATICA,
            ]
        );
        return array_map(fn(array $f) => Habitacion::desdeFila($f), $filas);
    }

    /**
     * Barrido de nocheros (cron, desde la hora de la tarde): apaga los vencidos y revierte a 'sucia' los
     * vigentes que ya quedaron en un estado terminal, UNA vez por día, avisando 'dirty' a
     * Cloudbeds para que su propio sync no los cierre de vuelta (best-effort: si la escritura
     * falla ya queda una alerta P0). Lo llama scripts/sync-cloudbeds.php; vive acá para que los
     * tests ejerciten el mismo código que corre en producción. Ver docs/nocheros.md.
     *
     * @return array{vencidos: int, revertidas: int}
     */
    public function barrerNocheros(string $hoy, ?CloudbedsSyncService $sync = null): array
    {
        $vencidos = $this->desactivarNocherosVencidos($hoy);
        $revertidas = 0;
        foreach ($this->listarNocherosVigentesEnEstadoTerminal($hoy) as $hab) {
            $this->barrerNochero($hab, $hoy, $sync, null, 'cron');
            $revertidas++;
        }
        return ['vencidos' => $vencidos, 'revertidas' => $revertidas];
    }

    /**
     * Una pieza del barrido: a 'sucia' para la limpieza de la tarde, anotada como barrida hoy
     * (una reversión por día, no una por cada aprobación) y avisada 'dirty' a Cloudbeds para que
     * su sync no la cierre de vuelta. La usan el cron y marcarNochero() después de la hora de la tarde.
     */
    private function barrerNochero(Habitacion $hab, string $hoy, ?CloudbedsSyncService $sync, ?int $usuarioId, string $origen): void
    {
        $this->cambiarEstado($hab->id, Habitacion::ESTADO_SUCIA, $usuarioId, $origen);
        $this->marcarBarridoNocheroHoy($hab->id, $hoy);
        if ($sync !== null && $hab->cloudbedsRoomId !== null) {
            $sync->escribirEstadoDirty($hab);
        }
    }

    /**
     * Avisa a quienes pueden marcar nocheros (permiso habitaciones.marcar_nochero) qué marcas
     * vencen HOY: es el último día en que el barrido de la hora de la tarde las devuelve a sucia
     * (las Día/Noche); mañana el cron las apaga sin decir nada. Así pasó el 02/10/2026 con 11 piezas del INN: nadie
     * renovó las marcas del turno 10x10 y no se limpiaron en la tarde (v6.17).
     *
     * Una notificación por persona y por día (bandeja + push): el cron la llama en cada pasada
     * desde las 08:00 y las siguientes no repiten. Una marca que se deje venciendo hoy DESPUÉS
     * del aviso de la mañana no genera otro. Notificación y no alerta: los tipos de alerta tienen
     * una lista cerrada en la base de producción (agregar uno exige SQL; ver la v6.16).
     *
     * @return int a cuántas personas se avisó
     */
    public function avisarNocherosPorVencer(string $hoy): int
    {
        $piezas = Database::fetchAll(
            'SELECT h.numero, ho.nombre AS hotel
               FROM #__habitaciones h
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE h.activa = 1 AND h.es_nochero = 1 AND h.nochero_hasta = ?',
            [$hoy]
        );
        if ($piezas === []) {
            return 0;
        }

        [$desde, $hasta] = Fechas::rangoUtcDelDia($hoy);
        $destinatarios = array_map('intval', array_column(Database::fetchAll(
            "SELECT DISTINCT u.id
               FROM #__usuarios u
               JOIN #__usuarios_roles ur ON ur.usuario_id = u.id
               JOIN #__rol_permisos rp ON rp.rol_id = ur.rol_id
              WHERE rp.permiso_codigo = 'habitaciones.marcar_nochero'
                AND u.activo = 1 AND u.rut <> 'SISTEMA-CRON'
                AND NOT EXISTS (SELECT 1 FROM #__notificaciones n
                                 WHERE n.usuario_id = u.id AND n.tipo = ?
                                   AND n.created_at >= ? AND n.created_at < ?)",
            [self::NOTIF_NOCHEROS_POR_VENCER, $desde, $hasta]
        ), 'id'));
        if ($destinatarios === []) {
            return 0;
        }

        $porHotel = [];
        foreach ($piezas as $p) {
            $porHotel[(string) $p['hotel']][] = (string) $p['numero'];
        }
        ksort($porHotel);
        $partes = [];
        foreach ($porHotel as $hotel => $numeros) {
            usort($numeros, 'strnatcmp');
            $partes[] = $hotel . ': ' . implode(', ', $numeros);
        }
        $n = count($piezas);
        $titulo = $n === 1 ? '1 marca de nochero vence hoy' : "{$n} marcas de nochero vencen hoy";
        // v7.23: la marca puede ser Noche o Día/Noche; al vencer, las dos vuelven a Día.
        $cuerpo = implode(' · ', $partes) . '. Desde mañana vuelven a Día (sin marca). '
            . 'Si el huésped sigue en el turno, renueva la marca en Habitaciones.';

        $this->push->notificar($destinatarios, $titulo, $cuerpo, '/habitaciones', [], false, self::NOTIF_NOCHEROS_POR_VENCER);
        Logger::info('habitaciones', 'aviso de nocheros que vencen hoy', ['piezas' => $n, 'personas' => count($destinatarios)]);

        return count($destinatarios);
    }

    /**
     * Registra que HOY ya se disparó el barrido de nochero para esta habitación (revertida a
     * 'sucia' por el barrido de la hora de la tarde). Ver listarNocherosVigentesEnEstadoTerminal().
     */
    /**
     * v7.26 (dos tarjetas por pieza): la limpieza de noche de una Día/Noche empieza. Si el barrido de hoy todavía
     * no pasó (el cron corre cada 10 minutos desde la hora de la tarde), se hace ahora: aprobada → sucia, anotada
     * como barrida y avisada `dirty` a Cloudbeds. Si la pieza estaba sucia (nadie la limpió en la mañana), solo se
     * anota como barrida. Sin la marca, al aprobarse la limpieza de noche el cron la volvería a barrer.
     */
    public function prepararLimpiezaDeNoche(int $id, string $hoy, ?CloudbedsSyncService $sync, ?int $usuarioId): void
    {
        $fila = Database::fetchOne('SELECT * FROM #__habitaciones WHERE id = ?', [$id]);
        if ($fila === null || ($fila['nochero_ultima_reversion'] ?? null) === $hoy) {
            return;
        }
        $hab = Habitacion::desdeFila($fila);
        if (in_array($hab->estado, Habitacion::ESTADOS_APROBADOS, true)) {
            $this->barrerNochero($hab, $hoy, $sync, $usuarioId, 'ui');
            return;
        }
        $this->marcarBarridoNocheroHoy($id, $hoy);
    }

    public function marcarBarridoNocheroHoy(int $id, string $hoy): void
    {
        Database::execute(
            "UPDATE #__habitaciones SET nochero_ultima_reversion = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
            [$hoy, $id]
        );
    }

    /**
     * ¿La pieza pasó a su estado actual HOY (día de Chile)?
     *
     * Para una pieza en estado terminal equivale a «se aprobó hoy». Lo usa la sincronización
     * para no deshacer el trabajo del día y para decidir si avisa que se deshizo (ver
     * CloudbedsSyncService::aprobadaHoy).
     *
     * Se lee del audit_log —la fila 'habitacion.cambiar_estado' que escribe cambiarEstado() en
     * cada transición— y NO de `habitaciones.updated_at`, como se hacía desde la v6.10:
     * updated_at también lo mueven ediciones que no cambian el estado (nota de Recepción,
     * marcar/desmarcar nochero, estructura, el vencimiento de nocheros de cada día…), y con
     * eso una aprobación de ayer pasaba por «de hoy». Encontrado en la revisión de la v6.16.
     * Sin ninguna fila (pieza sin historial, o purgado por la retención) → no es de hoy.
     */
    public function cambioDeEstadoHoy(int $id, ?string $hoyLocal = null): bool
    {
        $hoyLocal ??= date('Y-m-d');
        $fila = Database::fetchOne(
            "SELECT MAX(created_at) AS ultimo FROM #__audit_log
              WHERE entidad = 'habitacion' AND entidad_id = ? AND accion = 'habitacion.cambiar_estado'",
            [$id]
        );
        $ultimo = $fila['ultimo'] ?? null;
        if (!is_string($ultimo) || $ultimo === '') {
            return false;
        }
        return Fechas::fechaLocalDeUtc($ultimo) === $hoyLocal;
    }

    /**
     * ¿La pieza cambió de estado DESPUÉS de $instanteUtc (ISO UTC, mismo formato que audit_log)?
     * Lo usa la sincronización: lo que Cloudbeds respondió antes de ese cambio ya no sirve para
     * decidir sobre la pieza (ver CloudbedsSyncService::sincronizar).
     *
     * `>=` y no `>`: un cambio en el MISMO milisegundo que la lectura cuenta como posterior. Con
     * `>` ese empate se colaba y el sync deshacía el cambio (pasó en la suite). Contar de más
     * solo atrasa la pieza un sync; contar de menos deshace el trabajo de la supervisora.
     */
    public function cambioDeEstadoDespuesDe(int $id, string $instanteUtc): bool
    {
        return Database::fetchOne(
            "SELECT 1 FROM #__audit_log
              WHERE entidad = 'habitacion' AND entidad_id = ? AND accion = 'habitacion.cambiar_estado'
                AND created_at >= ?
              LIMIT 1",
            [$id, $instanteUtc]
        ) !== null;
    }

    /**
     * ¿Cuando se terminó la última limpieza de la pieza había un huésped alojado, según Cloudbeds?
     *
     * Sale de la anotación que deja cambiarEstado() al pasar a completada_pendiente_auditoria
     * (cb_ocupada de la última lectura de Cloudbeds, v6.20). Sin dato (limpieza anterior a la
     * v6.20, área común, pieza que el sync todavía no leía) responde que no. Lo usa la
     * sincronización para la única excepción de la v6.22: la pieza que recibió el aseo diario con
     * el huésped alojado, y cuyo huésped se va ese mismo día, vuelve a la cola para la limpieza de
     * salida.
     */
    public function ultimaLimpiezaConHuespedAlojado(int $id): bool
    {
        $filas = Database::fetchAll(
            "SELECT detalles_json FROM #__audit_log
              WHERE entidad = 'habitacion' AND entidad_id = ? AND accion = 'habitacion.cambiar_estado'
              ORDER BY id DESC LIMIT 20",
            [$id]
        );
        foreach ($filas as $f) {
            $detalles = json_decode((string) $f['detalles_json'], true);
            if (!is_array($detalles) || ($detalles['hasta'] ?? null) !== Habitacion::ESTADO_COMPLETADA_PENDIENTE_AUDITORIA) {
                continue;
            }
            // La última vez que se terminó una limpieza de esta pieza decide.
            return ($detalles['cb_ocupada'] ?? null) === 1;
        }
        return false;
    }

    /**
     * ¿La última limpieza de la pieza la terminó el cierre de la noche porque nadie apretó
     * «terminar» (v6.19)? Esa pieza quedó aprobada para liberarla, pero no se puede dar por limpia.
     */
    public function ultimaLimpiezaLaCerroElSistema(int $id): bool
    {
        $marca = Database::fetchColumn(
            'SELECT cerrada_por_sistema FROM #__ejecuciones_checklist WHERE habitacion_id = ? ORDER BY id DESC LIMIT 1',
            [$id]
        );
        return (int) $marca === 1;
    }

    /**
     * Ocupación según la última lectura de Cloudbeds, para anotarla en el historial. Vacío si la
     * pieza no tiene lectura (un área común, o una pieza que el sync todavía no leyó).
     *
     * @return array{cb_ocupada?: ?int, cb_frontdesk?: ?string, cb_leida_at?: string}
     */
    private function ocupacionCloudbedsActual(int $id): array
    {
        $fila = Database::fetchOne(
            'SELECT cb_ocupada, cb_frontdesk_status, cb_ocupacion_sync_at FROM #__habitaciones WHERE id = ?',
            [$id]
        );
        if ($fila === null || $fila['cb_ocupacion_sync_at'] === null) {
            return [];
        }
        return [
            'cb_ocupada'   => $fila['cb_ocupada'] === null ? null : (int) $fila['cb_ocupada'],
            'cb_frontdesk' => $fila['cb_frontdesk_status'] === null ? null : (string) $fila['cb_frontdesk_status'],
            'cb_leida_at'  => (string) $fila['cb_ocupacion_sync_at'],
        ];
    }

    public function buscarPorCloudbedsRoomId(int $hotelId, string $cloudbedsRoomId): ?Habitacion
    {
        $fila = Database::fetchOne(
            'SELECT * FROM #__habitaciones WHERE hotel_id = ? AND cloudbeds_room_id = ?',
            [$hotelId, $cloudbedsRoomId]
        );
        return $fila === null ? null : Habitacion::desdeFila($fila);
    }

    /**
     * Cambia el estado de una habitación validando la transición.
     * Lanza HabitacionException si la transición no es válida.
     *
     * @param bool $forzar Salta la matriz de transiciones (EstadoHabitacionService) y solo
     *                      valida que $nuevoEstado exista. USO EXCLUSIVO de correcciones desde
     *                      un sistema externo (ver CloudbedsSyncService::sincronizar() — Cloudbeds
     *                      como fuente madre del estado real). Nunca desde la UI/controladores.
     */
    public function cambiarEstado(int $id, string $nuevoEstado, ?int $usuarioId = null, string $origen = 'ui', bool $forzar = false): Habitacion
    {
        $habitacion = $this->obtener($id);
        if ($habitacion === null) {
            throw new HabitacionException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }
        if ($forzar) {
            if (!in_array($nuevoEstado, Habitacion::ESTADOS_VALIDOS, true)) {
                throw new HabitacionException('ESTADO_INVALIDO', "Estado inválido: {$nuevoEstado}.", 400);
            }
        } else {
            $this->estados->aserciarTransicion($habitacion->estado, $nuevoEstado);
        }

        $contexto = [
            'habitacion_id' => $id,
            'desde' => $habitacion->estado,
            'hasta' => $nuevoEstado,
        ];

        try {
            Database::execute(
                "UPDATE #__habitaciones SET estado = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
                [$nuevoEstado, $id]
            );
        } catch (\PDOException $e) {
            Logger::error(
                'habitaciones',
                'cambio de estado fallido',
                array_merge($contexto, ['error' => $e->getMessage()]),
                $usuarioId
            );
            throw $e;
        }

        Logger::info('habitaciones', 'cambio de estado', $contexto, $usuarioId);

        $detalles = ['desde' => $habitacion->estado, 'hasta' => $nuevoEstado];
        // Al terminarse una limpieza queda anotado cómo veía Cloudbeds la pieza en ese momento
        // (v6.20). Con eso la sincronización sabe si fue el aseo diario con el huésped alojado
        // (la única excepción de la v6.22) y sirve para diagnosticar (caso de la 409, 10/10/2026).
        if ($nuevoEstado === Habitacion::ESTADO_COMPLETADA_PENDIENTE_AUDITORIA) {
            $detalles += $this->ocupacionCloudbedsActual($id);
        }
        Logger::audit($usuarioId, 'habitacion.cambiar_estado', 'habitacion', $id, $detalles, $origen);

        if (in_array($nuevoEstado, Habitacion::ESTADOS_APROBADOS, true)) {
            $this->resolverAlertasAlAprobar($id);
        }

        return new Habitacion(
            id: $habitacion->id,
            hotelId: $habitacion->hotelId,
            numero: $habitacion->numero,
            edificio: $habitacion->edificio,
            piso: $habitacion->piso,
            tipoHabitacionId: $habitacion->tipoHabitacionId,
            cloudbedsRoomId: $habitacion->cloudbedsRoomId,
            cloudbedsRoomName: $habitacion->cloudbedsRoomName,
            estado: $nuevoEstado,
            activa: $habitacion->activa,
            esEspacioComun: $habitacion->esEspacioComun,
            esNochero: $habitacion->esNochero,
            nocheroHasta: $habitacion->nocheroHasta,
            nocheroModo: $habitacion->nocheroModo,
        );
    }

    /**
     * La pieza volvió a quedar aprobada: las alertas «aprobación deshecha» y «habitación
     * rechazada» ya cumplieron su propósito (avisar que alguien la iba a limpiar de nuevo, o que
     * había que rehacerla) y la condición desapareció. La de rechazo se resolvía solo al
     * reasignar la pieza; si la rehacía la misma trabajadora sin reasignar, quedaba colgada para
     * siempre (R4 del documento «Ciclo de limpieza y Cloudbeds», v6.17).
     *
     * Vive acá y no en cada servicio porque TODOS los caminos que aprueban pasan por
     * cambiarEstado(): inspección, «cliente no desea aseo», Cloudbeds y el cierre de día.
     * («Dar por limpia» no aprueba: deja la pieza en inspección, y la alerta se resuelve
     * cuando la inspeccionan o con el cierre de día.)
     * El estado ya cambió cuando se llega acá, así que un fallo al resolver no puede
     * propagarse: el llamador creería que la aprobación no se guardó.
     */
    private function resolverAlertasAlAprobar(int $id): void
    {
        // habitacion_saltada también: si la pieza saltada se aprueba por otro camino (Cloudbeds,
        // «sin aseo»), nadie la va a terminar y la alerta quedaba colgada para siempre.
        foreach ([
            AlertaActiva::TIPO_APROBACION_DESHECHA => "habitacion:{$id}",
            AlertaActiva::TIPO_HABITACION_RECHAZADA => "habitacion:{$id}",
            AlertaActiva::TIPO_HABITACION_SALTADA => "saltada:{$id}",
            // v7.8: salió de mantención/cerrada; si se aprueba por otro camino, ya no hace falta.
            AlertaActiva::TIPO_HABITACION_SALIO_BLOQUEO => BloqueosService::dedupe($id),
        ] as $tipo => $dedupe) {
            try {
                $this->alertas->resolverPorDedupe($tipo, $dedupe);
            } catch (\Throwable $e) {
                Logger::warning('habitaciones', 'no se pudo resolver una alerta al aprobar la habitación', [
                    'habitacion_id' => $id,
                    'tipo' => $tipo,
                    'mensaje' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Historial de movimientos de una habitación (audit_log): cambios de estado
     * ('habitacion.cambiar_estado') y mensajes de Recepción ('habitacion.agregar_nota').
     * Ambos ya se escriben en audit_log en cada evento, así que no hace falta una tabla
     * nueva: esto solo lee y formatea lo que ya existe. Ver formatearMovimientos().
     *
     * @return array<int, array<string, mixed>>
     */
    public function obtenerMovimientos(int $id, int $limite = 20): array
    {
        $limite = max(1, min(100, $limite));
        return $this->formatearMovimientos($this->consultarMovimientos($id, $limite));
    }

    /**
     * Historial completo de movimientos, sin el tope de pantalla — para exportar a Excel
     * (botón "Descargar todo" en la ficha, ver habitacion-detalle.php). Mismo permiso y misma
     * consulta que obtenerMovimientos(), solo sin el LIMIT de 20/100.
     *
     * @return array<int, array<string, mixed>>
     */
    public function obtenerMovimientosCompleto(int $id): array
    {
        return $this->formatearMovimientos($this->consultarMovimientos($id, self::MOVIMIENTOS_EXPORT_MAX));
    }

    /** @return array<int, array<string, mixed>> */
    private function consultarMovimientos(int $id, int $limite): array
    {
        return Database::fetchAll(
            "SELECT al.id, al.accion, al.detalles_json, al.origen, al.created_at, u.nombre AS usuario_nombre
               FROM #__audit_log al
          LEFT JOIN #__usuarios u ON u.id = al.usuario_id
              WHERE al.entidad = 'habitacion' AND al.entidad_id = ?
                AND al.accion IN ('habitacion.cambiar_estado', 'habitacion.agregar_nota',
                                  'habitacion.marcar_desocupada', 'habitacion.quitar_desocupada',
                                  'habitacion.sabanas_opcion', 'habitacion.sabanas_manual_agregar',
                                  'habitacion.sabanas_manual_quitar')
              ORDER BY al.id DESC
              LIMIT {$limite}",
            [$id]
        );
    }

    /**
     * @param array<int, array<string, mixed>> $filas
     * @return array<int, array<string, mixed>>
     */
    private function formatearMovimientos(array $filas): array
    {
        $movimientos = [];
        foreach ($filas as $fila) {
            $detalles = null;
            if (!empty($fila['detalles_json'])) {
                $decoded = json_decode((string) $fila['detalles_json'], true);
                if (is_array($decoded)) {
                    $detalles = $decoded;
                }
            }
            // v7.28: «Pieza desocupada» sale como un aviso de Recepción más (mismo renglón que el mensaje a la mucama).
            // v7.28: lo de sábanas (opción de la pieza y cambio manual) también, con el texto que dejó el servicio.
            $avisoDesocupada = match ($fila['accion']) {
                'habitacion.marcar_desocupada' => 'Avisó «Pieza desocupada»',
                'habitacion.quitar_desocupada' => 'Quitó «Pieza desocupada»',
                'habitacion.sabanas_opcion', 'habitacion.sabanas_manual_agregar', 'habitacion.sabanas_manual_quitar'
                    => (string) ($detalles['texto'] ?? 'Cambió las sábanas'),
                default => null,
            };
            if ($avisoDesocupada !== null) {
                $detalles = ['nota' => $avisoDesocupada];
            }
            $esNota = $fila['accion'] === 'habitacion.agregar_nota' || $avisoDesocupada !== null;
            $movimientos[] = [
                'id' => (int) $fila['id'],
                'tipo' => $esNota ? 'nota' : 'estado',
                'desde' => $esNota ? null : ($detalles['desde'] ?? null),
                'hasta' => $esNota ? null : ($detalles['hasta'] ?? null),
                'mensaje' => $esNota ? ($detalles['nota'] ?? null) : null,
                'usuario_nombre' => $fila['usuario_nombre'] ?? null,
                'origen' => (string) $fila['origen'],
                'created_at' => (string) $fila['created_at'],
            ];
        }

        return $movimientos;
    }

    /**
     * Crea o actualiza una habitación proveniente del catálogo de Cloudbeds.
     * Usado por la sincronización entrante.
     */
    public function upsertDesdeCloudbeds(int $hotelId, string $cloudbedsRoomId, string $numero, int $tipoHabitacionId): Habitacion
    {
        $existente = $this->buscarPorCloudbedsRoomId($hotelId, $cloudbedsRoomId);
        if ($existente !== null) {
            return $existente;
        }
        $porNumero = Database::fetchOne(
            'SELECT * FROM #__habitaciones WHERE hotel_id = ? AND numero = ?',
            [$hotelId, $numero]
        );
        if ($porNumero !== null) {
            Database::execute(
                "UPDATE #__habitaciones SET cloudbeds_room_id = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
                [$cloudbedsRoomId, (int) $porNumero['id']]
            );
            return $this->obtener((int) $porNumero['id']);
        }
        Database::execute(
            'INSERT INTO #__habitaciones (hotel_id, numero, tipo_habitacion_id, cloudbeds_room_id, estado) VALUES (?, ?, ?, ?, ?)',
            [$hotelId, $numero, $tipoHabitacionId, $cloudbedsRoomId, Habitacion::ESTADO_SUCIA]
        );
        return $this->obtener(Database::lastInsertId());
    }
}
