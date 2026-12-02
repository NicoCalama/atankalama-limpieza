<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Config;
use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;
use Atankalama\Limpieza\Core\Url;
use Atankalama\Limpieza\Models\AlertaActiva;
use Atankalama\Limpieza\Models\Asignacion;
use Atankalama\Limpieza\Models\Auditoria;
use Atankalama\Limpieza\Models\EjecucionChecklist;
use Atankalama\Limpieza\Models\Habitacion;

final class AsignacionService
{
    public function __construct(
        private readonly NotificacionesService $notificaciones = new NotificacionesService(),
        private readonly AlertasService $alertas = new AlertasService(),
        private readonly SabanasService $sabanas = new SabanasService(),
        // Opcional: CloudbedsSyncService no puede ir con default propio (CloudbedsClient::desdeConfig()
        // no es una expresión constante), y darle uno obligatorio rompería todos los `new
        // AsignacionService()` existentes. Se construye perezoso en avisarCloudbedsSucia().
        private readonly ?CloudbedsSyncService $cloudbeds = null,
        // Hora local (0–23) con que reconciliarPreasignaciones decide si ya puede retirar
        // habitaciones; null = la del reloj. Los tests la fijan para no depender de cuándo corren.
        private readonly ?int $horaActual = null,
        // Reservas de un día futuro (v7.15), para el pool de la planificación. null = el de siempre,
        // que lee el .env; los tests le pasan un Cloudbeds simulado.
        private readonly ?OcupacionFuturaService $ocupacionFutura = null,
        // v7.25: la hora local («HH:MM») con que se decide si ya se pueden asignar las piezas Noche. null =
        // la de $horaActual en punto, si la fijaron; si no, la del reloj.
        private readonly ?\Closure $reloj = null,
    ) {
    }

    // ── v7.26: dos tarjetas por pieza y día (interruptor TARJETA_NOCHE_DOBLE) ──────────────────────────
    //
    // Una pieza Día/Noche vigente puede tener a la vez una tarjeta de día y una de noche (una persona en cada
    // ventana; puede ser la misma). `habitaciones.estado` sigue siendo uno por pieza, así que cada tarjeta deriva
    // el suyo (estadoDeTarjeta). Nunca hay dos limpiezas vivas a la vez: la de noche espera a que termine el ciclo
    // de la mañana. Con el interruptor apagado, todo es como la v7.25 (una tarjeta: la de noche reemplaza a la
    // de día). Ver docs/asignacion.md §3.5.

    /** La tarjeta de noche, antes de su hora o mientras siga viva la limpieza de la mañana: no se puede empezar. */
    public const ESTADO_TARJETA_PROGRAMADA = 'programada';

    /** La tarjeta de día de una pieza que nadie limpió en la mañana y tomó la de noche (decisión de Nicolás, 10/11/2026). */
    public const ESTADO_TARJETA_NO_LIMPIADA = 'no_limpiada';

    /** Estado de la limpieza (vivo o su veredicto) en el vocabulario de habitaciones.estado. */
    private const ESTADO_POR_VEREDICTO = [
        Auditoria::VEREDICTO_APROBADO => Habitacion::ESTADO_APROBADA,
        Auditoria::VEREDICTO_APROBADO_CON_OBSERVACION => Habitacion::ESTADO_APROBADA_CON_OBSERVACION,
        Auditoria::VEREDICTO_APROBADO_AUTOMATICO => Habitacion::ESTADO_APROBADA_AUTOMATICA,
        Auditoria::VEREDICTO_SIN_INSPECCION => Habitacion::ESTADO_APROBADA_AUTOMATICA,
        Auditoria::VEREDICTO_RECHAZADO => Habitacion::ESTADO_RECHAZADA,
    ];

    /** ¿Está prendida la v7.26? (`TARJETA_NOCHE_DOBLE` en el .env; apagada por defecto). */
    public static function tarjetaNocheDoble(): bool
    {
        return Config::getBool('TARJETA_NOCHE_DOBLE', false);
    }

    /** La ventana de una tarjeta: 'noche' si su franja es noche; el resto (sin franja, mañana, tarde) es 'dia'. */
    public static function ventanaDe(?string $franja): string
    {
        return $franja === Asignacion::FRANJA_NOCHE ? 'noche' : 'dia';
    }

    /**
     * ¿Esta pieza lleva dos tarjetas ese día? Interruptor prendido y chapa Día/Noche vigente ese día.
     *
     * @param array<string, mixed> $fila es_nochero, nochero_modo, nochero_hasta y es_espacio_comun de la pieza
     */
    public static function llevaDosTarjetas(array $fila, string $fecha): bool
    {
        return self::tarjetaNocheDoble()
            && (int) ($fila['es_espacio_comun'] ?? 0) === 0
            && HabitacionService::chapaDeFila($fila, $fecha) === Habitacion::NOCHERO_DIA_NOCHE;
    }

    /**
     * Condición extra para un JOIN a asignaciones que busca «la tarjeta de día» (pool de Día, «Auto»): con el
     * interruptor prendido, la tarjeta de noche de una Día/Noche vigente no cubre su limpieza de la mañana.
     * Vacía si está apagado. Los parámetros van justo después de los del ON del JOIN.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function sqlSinTarjetaNocheDeDiaNoche(string $a, string $h, string $fecha): array
    {
        if (!self::tarjetaNocheDoble()) {
            return ['', []];
        }
        if (preg_match('/^[a-z_]+$/', $a . $h) !== 1) {
            throw new \InvalidArgumentException('Alias no válido.');
        }
        // COALESCE: una tarjeta sin franja (NULL) haría NULL toda la condición y el JOIN no la tomaría.
        return [
            " AND NOT (COALESCE({$a}.franja, '') = ? AND {$h}.es_nochero = 1 AND {$h}.nochero_modo = ?"
                . " AND ({$h}.nochero_hasta IS NULL OR {$h}.nochero_hasta >= ?))",
            [Asignacion::FRANJA_NOCHE, Habitacion::NOCHERO_DIA_NOCHE, $fecha],
        ];
    }

    private function llevaDosTarjetasId(int $habitacionId, string $fecha): bool
    {
        if (!self::tarjetaNocheDoble()) {
            return false;
        }
        $fila = Database::fetchOne(
            'SELECT es_nochero, nochero_modo, nochero_hasta, es_espacio_comun FROM #__habitaciones WHERE id = ?',
            [$habitacionId]
        );
        return $fila !== null && self::llevaDosTarjetas($fila, $fecha);
    }

    /**
     * El estado de UNA tarjeta de una pieza con dos tarjetas (función pura; la prueban los tests de la v7.26).
     *
     * Noche:
     *  - antes de la hora de la tarde → programada;
     *  - pieza ya barrida hoy (o empezada de noche) → el estado de la pieza, que es el de la noche;
     *  - sin barrer: si la limpieza de la mañana sigue viva (en curso, por inspeccionar o rechazada por rehacer)
     *    → programada; si no (aprobada que el cron todavía no barre, o sucia que nadie limpió) → sucia: se puede
     *    empezar, y al empezarla se barre (ChecklistService::iniciarEjecucion).
     * Día:
     *  - antes de la hora, o sin tarjeta de noche → el estado de la pieza, como siempre (una Día/Noche barrida sin
     *    tarjeta de noche sigue con la persona de la mañana, v6.17);
     *  - desde la hora, con tarjeta de noche: barrida → el resultado de su limpieza o «No limpiada»; sin barrer,
     *    con su limpieza viva o aprobada → el estado de la pieza; sucia sin limpiar → «No limpiada» (la toma la noche).
     *
     * @param string|null $propia estado de la última limpieza de ESTA tarjeta (vivo o por su veredicto), null si no tiene
     * @param bool $rehacerDia la última limpieza de día de la pieza hoy quedó rechazada (se rehace antes que la noche)
     */
    public static function estadoDeTarjeta(
        string $ventana,
        string $estadoPieza,
        bool $desdeHora,
        bool $barridaHoy,
        bool $otraActiva,
        ?string $propia,
        bool $rehacerDia,
    ): string {
        $viva = in_array($estadoPieza, [
            Habitacion::ESTADO_EN_PROGRESO, Habitacion::ESTADO_COMPLETADA_PENDIENTE_AUDITORIA, Habitacion::ESTADO_RECHAZADA,
        ], true);
        $aprobada = in_array($estadoPieza, Habitacion::ESTADOS_APROBADOS, true);

        if ($ventana === 'noche') {
            if (!$desdeHora) {
                return self::ESTADO_TARJETA_PROGRAMADA;
            }
            if ($barridaHoy) {
                return $estadoPieza;
            }
            return ($viva || $rehacerDia) ? self::ESTADO_TARJETA_PROGRAMADA : Habitacion::ESTADO_SUCIA;
        }

        if (!$desdeHora || !$otraActiva) {
            return $estadoPieza;
        }
        if ($barridaHoy) {
            return $propia ?? self::ESTADO_TARJETA_NO_LIMPIADA;
        }
        if ($viva || $rehacerDia || $aprobada) {
            return $estadoPieza;
        }
        return self::ESTADO_TARJETA_NO_LIMPIADA;
    }

    /**
     * El estado de una tarjeta activa (fila de asignaciones con h.estado y h.nochero_ultima_reversion), con lo que
     * hace falta leer de la base. Si la pieza no lleva dos tarjetas ese día, es el estado de la pieza.
     *
     * @param array<string, mixed> $fila a.id, a.habitacion_id, a.fecha, a.franja, estado, es_nochero, nochero_modo,
     *                                   nochero_hasta, es_espacio_comun, nochero_ultima_reversion
     */
    public function estadoDeFilaTarjeta(array $fila): string
    {
        $estadoPieza = (string) $fila['estado'];
        $fecha = (string) $fila['fecha'];
        if ($fecha !== date('Y-m-d') || !self::llevaDosTarjetas($fila, $fecha)) {
            return $estadoPieza;
        }
        $id = (int) $fila['id'];
        $ventana = self::ventanaDe(isset($fila['franja']) ? (string) $fila['franja'] : null);
        $habitacionId = (int) $fila['habitacion_id'];

        $otra = Database::fetchOne(
            "SELECT 1 FROM #__asignaciones
              WHERE habitacion_id = ? AND fecha = ? AND activa = 1 AND id <> ?
                AND (CASE WHEN franja = 'noche' THEN 'noche' ELSE 'dia' END) <> ?",
            [$habitacionId, $fecha, $id, $ventana]
        ) !== null;
        $ultima = Database::fetchOne(
            'SELECT ec.estado, au.veredicto FROM #__ejecuciones_checklist ec
          LEFT JOIN #__auditorias au ON au.ejecucion_id = ec.id
              WHERE ec.asignacion_id = ? ORDER BY ec.id DESC LIMIT 1',
            [$id]
        );
        $ultimaDia = Database::fetchOne(
            "SELECT au.veredicto FROM #__ejecuciones_checklist ec
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
          LEFT JOIN #__auditorias au ON au.ejecucion_id = ec.id
              WHERE ec.habitacion_id = ? AND asg.fecha = ? AND (asg.franja IS NULL OR asg.franja <> 'noche')
              ORDER BY ec.id DESC LIMIT 1",
            [$habitacionId, $fecha]
        );

        return self::estadoDeTarjeta(
            $ventana,
            $estadoPieza,
            $this->nocheDisponible($fecha),
            ($fila['nochero_ultima_reversion'] ?? null) === $fecha,
            $otra,
            self::estadoDeLimpieza($ultima),
            ($ultimaDia['veredicto'] ?? null) === Auditoria::VEREDICTO_RECHAZADO,
        );
    }

    /** @param array<string, mixed>|null $ejecucion estado y veredicto de una limpieza */
    private static function estadoDeLimpieza(?array $ejecucion): ?string
    {
        if ($ejecucion === null) {
            return null;
        }
        return match ((string) $ejecucion['estado']) {
            EjecucionChecklist::ESTADO_EN_PROGRESO => Habitacion::ESTADO_EN_PROGRESO,
            EjecucionChecklist::ESTADO_COMPLETADA => Habitacion::ESTADO_COMPLETADA_PENDIENTE_AUDITORIA,
            default => self::ESTADO_POR_VEREDICTO[(string) ($ejecucion['veredicto'] ?? '')] ?? null,
        };
    }

    /**
     * La tarjeta activa de una pieza en una ventana, si tiene. Con dos tarjetas, «la activa» a secas no alcanza.
     */
    public function activaDeVentana(int $habitacionId, string $fecha, string $ventana): ?Asignacion
    {
        $fila = Database::fetchOne(
            "SELECT * FROM #__asignaciones
              WHERE habitacion_id = ? AND fecha = ? AND activa = 1
                AND (CASE WHEN franja = 'noche' THEN 'noche' ELSE 'dia' END) = ?
              ORDER BY id DESC LIMIT 1",
            [$habitacionId, $fecha, $ventana]
        );
        return $fila === null ? null : Asignacion::desdeFila($fila);
    }

    /**
     * Una tarjeta activa por su id, que tiene que ser de esa pieza y esa fecha (la mandan la pantalla de
     * Asignaciones al quitar o mover una tarjeta de una pieza con dos).
     */
    private function activaPorId(int $asignacionId, int $habitacionId, string $fecha): Asignacion
    {
        $fila = Database::fetchOne(
            'SELECT * FROM #__asignaciones WHERE id = ? AND habitacion_id = ? AND fecha = ? AND activa = 1',
            [$asignacionId, $habitacionId, $fecha]
        );
        if ($fila === null) {
            throw new AsignacionException('ASIGNACION_NO_ENCONTRADA', 'Esa tarjeta ya no está activa. Recarga la pantalla.', 404);
        }
        return Asignacion::desdeFila($fila);
    }

    private function horaMinuto(): string
    {
        if ($this->reloj !== null) {
            return (string) ($this->reloj)();
        }
        return $this->horaActual !== null ? sprintf('%02d:00', $this->horaActual) : date('H:i');
    }

    /**
     * v7.25 (reunión del 08/11/2026): ¿ya se pueden asignar las piezas Noche de $fecha? Hoy, desde la hora
     * de la tarde (Ajustes → Hora de la tarde); un día futuro, siempre (se está planificando). Un día pasado
     * no se asigna.
     */
    public function nocheDisponible(string $fecha): bool
    {
        $hoy = date('Y-m-d');
        if ($fecha !== $hoy) {
            return $fecha > $hoy;
        }
        return $this->horaMinuto() >= (new HoraTardeService())->hora();
    }

    /**
     * v7.25: una pieza Noche se asigna hoy recién desde la hora de la tarde (antes, su huésped duerme). Solo
     * frena la asignación NUEVA: una que ya está en una cola se queda y se puede mover entre personas.
     */
    private function exigirNocheDisponible(int $habitacionId, string $fecha): void
    {
        if ($fecha !== date('Y-m-d') || $this->nocheDisponible($fecha)) {
            return;
        }
        $fila = Database::fetchOne(
            'SELECT numero, es_nochero, nochero_modo, nochero_hasta, es_espacio_comun FROM #__habitaciones WHERE id = ?',
            [$habitacionId]
        );
        if ($fila === null || (int) $fila['es_espacio_comun'] === 1
            || HabitacionService::chapaDeFila($fila, $fecha) !== Habitacion::NOCHERO_NOCHE
            || $this->obtenerActivaDeHabitacion($habitacionId, $fecha) !== null) {
            return;
        }
        $hora = (new HoraTardeService())->hora();
        throw new AsignacionException(
            'NOCHE_ANTES_DE_HORA',
            "La habitación {$fila['numero']} es de noche: se puede asignar desde las {$hora}.",
            409
        );
    }

    /**
     * Desde esta hora (Santiago) se retiran las preasignaciones de habitaciones que siguen
     * aprobadas. Antes, de madrugada, Cloudbeds todavía no marcó sucias las piezas del día (la
     * sincronización las pasa entre las 00:30 y la 01:30): ver reconciliarPreasignaciones().
     */
    public const HORA_RETIRO_PREASIGNACIONES = 6;

    /** `tipo_dia` de una pieza que ese día no necesita limpieza: sin reserva, o solo llega (v7.15). */
    public const TIPO_DIA_SIN_LIMPIEZA = 'sin_limpieza';

    /** `tipo_dia` de una pieza que sigue y ese día le toca cambio de sábanas (v7.15). */
    public const TIPO_DIA_SABANAS = 'sabanas';

    /** El de siempre (lee el .env), creado la primera vez que hace falta si no se inyectó uno. */
    private ?OcupacionFuturaService $ocupacionFuturaCreada = null;

    /**
     * @param bool $puedeMoverEnProgreso Si quien actúa tiene asignaciones.mover_en_progreso (ver
     *                                   exigirPuedeMoverEnProgreso). Default false: seguro por omisión.
     * @param string|null $notaAviso Frase que se suma al aviso «Nueva habitación asignada» (p. ej. que es
     *                               una re-limpieza de la inspección pre-entrega y su motivo).
     * @param bool $avisar false = sin el aviso por pieza (reasignarLote() manda uno solo por el lote).
     */
    public function asignarManual(
        int $habitacionId,
        int $usuarioId,
        string $fecha,
        ?int $asignadoPor = null,
        ?string $franja = null,
        bool $puedeMoverEnProgreso = false,
        ?string $notaAviso = null,
        bool $avisar = true,
    ): Asignacion {
        $this->validarFecha($fecha);
        $franja = $this->validarFranja($franja);
        $this->exigirAsignable($habitacionId, $usuarioId, $fecha);
        // v7.26: con dos tarjetas, asignar en una ventana solo reemplaza la tarjeta de esa ventana.
        $ventana = self::ventanaDe($franja);
        $soloVentana = $this->llevaDosTarjetasId($habitacionId, $fecha) ? $ventana : null;
        $this->exigirPuedeMoverEnProgreso($habitacionId, $fecha, $puedeMoverEnProgreso, $soloVentana);
        $this->desactivarAsignacionesActivas($habitacionId, $fecha, $soloVentana);
        $orden = $this->siguienteOrdenCola($usuarioId, $fecha);

        // Si la habitación estaba en un estado terminal (rechazada / aprobada*), al (re)asignarla
        // vuelve a 'sucia' para que el nuevo trabajador pueda iniciar limpieza. Esta es la primitiva
        // de "re-abrir on-demand": la usa la reasignación tras rechazo, el re-pedir limpieza de un
        // espacio (área común) y —a futuro— la 2ª limpieza del día (feature F). La auditoría
        // histórica permanece inmutable (queda ligada a su ejecución_checklist).
        //
        // Solo aplica si la asignación es para HOY: preasignar a una fecha futura (planificación
        // semanal) no debe ensuciar la pieza ahora — el estado real se decide cuando llegue el día.
        //
        // v7.26: la tarjeta de noche de una pieza con dos tarjetas no la reabre: la limpieza de la mañana (aprobada)
        // es de la tarjeta de día, y la noche la barre recién desde la hora de la tarde (estadoDeTarjeta).
        $estadoActual = Database::fetchOne('SELECT estado FROM #__habitaciones WHERE id = ?', [$habitacionId]);
        $estadoTerminal = $fecha === date('Y-m-d') && $estadoActual !== null && $soloVentana !== 'noche' && in_array($estadoActual['estado'], [
            Habitacion::ESTADO_RECHAZADA,
            Habitacion::ESTADO_APROBADA,
            Habitacion::ESTADO_APROBADA_CON_OBSERVACION,
            Habitacion::ESTADO_APROBADA_AUTOMATICA,
        ], true);
        if ($estadoTerminal) {
            // Por cambiarEstado() como todo cambio de estado (R6, v6.17): queda en el historial de la
            // pieza con quién la reasignó, y la sincronización sabe que cambió después de leer
            // Cloudbeds (antes era un UPDATE directo, invisible para los dos).
            $this->resetearASucia($habitacionId, $asignadoPor);
            Logger::info('habitaciones', 'terminal→sucia por (re)asignación', [
                'habitacion_id' => $habitacionId, 'desde' => $estadoActual['estado'], 'asignado_por' => $asignadoPor,
            ]);
            // Si venía de un rechazo, la alerta P1 ya cumplió su propósito (la supervisora reasignó):
            // se resuelve para que no quede colgada tras re-limpiar y re-aprobar.
            if ($estadoActual['estado'] === Habitacion::ESTADO_RECHAZADA) {
                $this->alertas->resolverPorDedupe(
                    AlertaActiva::TIPO_HABITACION_RECHAZADA,
                    "habitacion:{$habitacionId}"
                );
            }
            // Si Cloudbeds todavía la ve 'clean' (huésped sin checkout real, ej. stayover/nochero),
            // el próximo sync entrante la fuerza de vuelta a 'aprobada' y deshace este reseteo — ver
            // el mismo aviso en CloudbedsSyncService::sincronizar(). Avisarle 'dirty' ahora evita eso.
            $this->avisarCloudbedsSucia($habitacionId);
        }

        Database::execute(
            'INSERT INTO #__asignaciones (habitacion_id, usuario_id, asignado_por, orden_cola, fecha, franja, activa) VALUES (?, ?, ?, ?, ?, ?, 1)',
            [$habitacionId, $usuarioId, $asignadoPor, $orden, $fecha, $franja]
        );
        $id = Database::lastInsertId();

        Logger::audit($asignadoPor, 'asignacion.crear_manual', 'asignacion', $id, [
            'habitacion_id' => $habitacionId, 'usuario_id' => $usuarioId, 'fecha' => $fecha,
        ]);

        // Su aviso «estoy disponible» ya tuvo respuesta (docs/alertas-predictivas.md §3.5).
        $this->alertas->resolverPorDedupe(
            AlertaActiva::TIPO_TRABAJADOR_DISPONIBLE,
            HomeService::dedupeDisponible($usuarioId, $fecha)
        );
        // v7.8: la pieza que salió de mantención o de cerrada ya tiene quién la limpie hoy.
        if ($fecha === date('Y-m-d')) {
            $this->alertas->resolverPorDedupe(AlertaActiva::TIPO_HABITACION_SALIO_BLOQUEO, BloqueosService::dedupe($habitacionId));
        }

        $asignacion = $this->obtener($id)
            ?? throw new AsignacionException('ASIGNACION_NO_CREADA', 'Error al crear asignación.', 500);

        $hab = Database::fetchOne('SELECT numero FROM #__habitaciones WHERE id = ?', [$habitacionId]);
        if ($avisar && $hab !== null) {
            $cuandoTexto = $fecha === date('Y-m-d') ? 'para hoy' : 'para el ' . date('d-m-Y', strtotime($fecha));
            if ($franja === Asignacion::FRANJA_NOCHE) {
                $cuandoTexto .= ' (limpieza de noche, desde las ' . (new HoraTardeService())->hora() . ')';
            }
            $this->notificaciones->crear(
                $usuarioId,
                'asignacion',
                'Nueva habitación asignada',
                "Se te asignó la habitación #{$hab['numero']} {$cuandoTexto}." . ($notaAviso !== null ? ' ' . $notaAviso : ''),
                // La URL viaja al navegador tal cual (el popup no re-prefija):
                // se antepone BASE_PATH acá, igual que hace PushService::notificar.
                Url::a("/habitaciones/{$habitacionId}")
            );
        }

        return $asignacion;
    }

    /** Lo que impide asignarle una pieza a alguien, sin mirar quién la tiene hoy. */
    private function exigirAsignable(int $habitacionId, int $usuarioId, string $fecha): void
    {
        // v7.5: la habitación de prueba solo se le asigna a quien la puede ver: así nunca le llega a
        // una persona del hotel ni su aviso de asignación.
        if (HabitacionesPrueba::esPrueba($habitacionId) && !HabitacionesPrueba::usuarioPuedeVer($usuarioId)) {
            throw new AsignacionException(
                'HABITACION_DE_PRUEBA',
                'La habitación de prueba solo se le puede asignar a quien tiene permiso para verla.',
                403
            );
        }
        // v7.8: una pieza en mantención o cerrada en Cloudbeds no se asigna para hoy. Sí se puede
        // preasignar para otro día: si ese día sigue bloqueada, el sync la saca de la cola.
        if ($fecha === date('Y-m-d') && ($bloqueo = BloqueosService::bloqueoActual($habitacionId)) !== null) {
            $hasta = $bloqueo['hasta'] !== null ? ' hasta el ' . date('d/m/Y', (int) strtotime($bloqueo['hasta'])) : '';
            throw new AsignacionException(
                'HABITACION_BLOQUEADA',
                'La habitación está ' . BloqueosService::comoEsta($bloqueo['tipo']) . "{$hasta}. No se puede asignar hoy.",
                409
            );
        }
        $this->exigirNocheDisponible($habitacionId, $fecha);
    }

    /**
     * Asignación múltiple manual (supervisora selecciona varias habitaciones para un trabajador).
     *
     * @param list<int> $habitacionIds
     * @return list<Asignacion>
     */
    public function asignarMultiple(
        array $habitacionIds,
        int $usuarioId,
        string $fecha,
        ?int $asignadoPor = null,
        ?string $franja = null,
        bool $puedeMoverEnProgreso = false,
    ): array {
        // Todo el lote se valida antes de asignar nada: una pieza en progreso a mitad del lote
        // no debe dejar asignadas las anteriores y el resto no.
        foreach ($habitacionIds as $habitacionId) {
            $this->exigirNocheDisponible($habitacionId, $fecha);
            $soloVentana = $this->llevaDosTarjetasId($habitacionId, $fecha) ? self::ventanaDe($this->validarFranja($franja)) : null;
            $this->exigirPuedeMoverEnProgreso($habitacionId, $fecha, $puedeMoverEnProgreso, $soloVentana);
        }
        $creadas = [];
        foreach ($habitacionIds as $habitacionId) {
            $creadas[] = $this->asignarManual($habitacionId, $usuarioId, $fecha, $asignadoPor, $franja, $puedeMoverEnProgreso);
        }
        return $creadas;
    }

    /**
     * Round-robin: reparte habitaciones sucias entre trabajadores con turno para esa fecha.
     *
     * @return array{asignaciones: list<Asignacion>, habitaciones: int, trabajadores: int}
     */
    public function autoAsignar(string $hotelCodigo, string $fecha): array
    {
        $this->validarFecha($fecha);

        $filtroHotel = ($hotelCodigo === 'ambos') ? null : $hotelCodigo;

        // v7.26: una Día/Noche con solo tarjeta de noche igual necesita la de la mañana.
        [$sinNoche, $paramsSinNoche] = self::sqlSinTarjetaNocheDeDiaNoche('a', 'h', $fecha);
        $sqlHab = 'SELECT h.id
                     FROM #__habitaciones h
                     JOIN #__hoteles ho ON ho.id = h.hotel_id
                LEFT JOIN #__asignaciones a
                       ON a.habitacion_id = h.id AND a.fecha = ? AND a.activa = 1' . $sinNoche . '
                    WHERE h.estado = ?
                      AND h.activa = 1
                      AND h.es_espacio_comun = 0
                      AND ' . HabitacionesPrueba::sqlSinPrueba() . '
                      AND ' . BloqueosService::sqlSinBloqueo() . '
                      AND a.id IS NULL
                      AND NOT (h.es_nochero = 1 AND h.nochero_modo = ? AND (h.nochero_hasta IS NULL OR h.nochero_hasta >= ?))';
        // v7.25: las piezas Noche no entran al reparto (ni antes ni después de la hora de la tarde): se
        // asignan a mano desde la pestaña Noche. «Auto» vive en la pestaña Día, que no las muestra.
        $paramsHab = [$fecha, ...$paramsSinNoche, Habitacion::ESTADO_SUCIA, Habitacion::NOCHERO_NOCHE, $fecha];
        if ($filtroHotel !== null) {
            $sqlHab .= ' AND ho.codigo = ?';
            $paramsHab[] = $filtroHotel;
        }
        $sqlHab .= ' ORDER BY ho.codigo, h.numero';
        $habitaciones = array_map(static fn(array $f) => (int) $f['id'], Database::fetchAll($sqlHab, $paramsHab));

        // Trabajadores con turno ese día. Filtrar por hotel_default compatible. El personal de apoyo
        // (asignaciones.excluir_auto, 01/10/2026) no entra al reparto: la supervisora le asigna a mano.
        $paramsUsr = [$fecha];
        $sqlUsr = 'SELECT u.id
                     FROM #__usuarios u
                     JOIN #__usuarios_turnos ut ON ut.usuario_id = u.id
                    WHERE ut.fecha = ?
                      AND u.activo = 1
                      AND ' . RbacService::sqlSinPermiso('u.id', RbacService::PERMISO_EXCLUIDO_AUTO_ASIGNAR, $paramsUsr);
        if ($filtroHotel !== null) {
            $sqlUsr .= " AND (u.hotel_default = ? OR u.hotel_default = 'ambos')";
            $paramsUsr[] = $filtroHotel;
        }
        $sqlUsr .= ' ORDER BY u.id';
        $trabajadores = array_map(static fn(array $f) => (int) $f['id'], Database::fetchAll($sqlUsr, $paramsUsr));

        if ($trabajadores === []) {
            throw new AsignacionException('SIN_TRABAJADORES', 'No hay trabajadores con turno asignado para la fecha.', 409);
        }
        if ($habitaciones === []) {
            return ['asignaciones' => [], 'habitaciones' => 0, 'trabajadores' => count($trabajadores)];
        }

        $creadas = [];
        $n = count($trabajadores);
        foreach ($habitaciones as $i => $habitacionId) {
            $usuarioId = $trabajadores[$i % $n];
            $creadas[] = $this->asignarManual($habitacionId, $usuarioId, $fecha, null);
        }

        Logger::info('asignaciones', 'round-robin ejecutado', [
            'fecha' => $fecha, 'hotel' => $hotelCodigo,
            'habitaciones' => count($habitaciones), 'trabajadores' => $n,
        ]);

        return ['asignaciones' => $creadas, 'habitaciones' => count($habitaciones), 'trabajadores' => $n];
    }

    /**
     * Reasignar habitación (típicamente rechazada) a otro trabajador.
     */
    public function reasignar(
        int $habitacionId,
        int $usuarioId,
        string $fecha,
        string $motivo,
        ?int $asignadoPor = null,
        bool $puedeMoverEnProgreso = false,
        ?string $notaAviso = null,
        ?int $opcionId = null,
        ?int $asignacionId = null,
    ): Asignacion {
        // Hereda la franja de la asignación que reemplaza: rehacer una pieza es el MISMO ciclo
        // (pieza · fecha · franja) para los KPIs de la ficha (docs/kpis-sueldos.md), no una limpieza nueva.
        // v7.26: en una pieza con dos tarjetas, la pantalla dice cuál se mueve ($asignacionId); sin él, la operativa.
        $franja = $asignacionId !== null
            ? $this->activaPorId($asignacionId, $habitacionId, $fecha)->franja
            : $this->obtenerActivaDeHabitacion($habitacionId, $fecha)?->franja;
        $asignacion = $this->asignarManual($habitacionId, $usuarioId, $fecha, $asignadoPor, $franja, $puedeMoverEnProgreso, $notaAviso);
        // $opcionId (v7.3): la opción de la lista «reasignar» que eligió la supervisora; null cuando
        // reasigna el propio sistema (p. ej. «Re-limpiar» de la inspección pre-entrega).
        Logger::audit($asignadoPor, 'asignacion.reasignar', 'asignacion', $asignacion->id, [
            'habitacion_id' => $habitacionId, 'usuario_id' => $usuarioId, 'motivo' => $motivo, 'opcion_id' => $opcionId,
        ]);
        return $asignacion;
    }

    /** Tope de «Reasignación masiva»: más que la cola de una persona en un día. */
    private const MAX_LOTE = 100;

    /**
     * v7.30 «Reasignación masiva» (pedido del 02/12/2026): mueve varias tarjetas a otra persona con un solo motivo,
     * p. ej. cuando alguien no llega. Todo el lote se valida antes de mover: si una pieza ya no se puede, no se mueve
     * ninguna y el mensaje dice cuál. No va en una transacción porque una pieza rechazada avisa a Cloudbeds por red.
     *
     * Misma regla que desasignar(): hoy solo se mueve lo que no está hecho. Quien las recibe ve un solo aviso; el
     * audit_log queda pieza por pieza, como reasignar().
     *
     * @param list<int> $asignacionIds
     * @param list<int> $enProgresoIds las tarjetas en progreso que la pantalla avisó que pierden lo avanzado. Una que
     *                                 se empezó mientras se elegía no está acá y frena el lote (también para Admin).
     * @return list<Asignacion>
     */
    public function reasignarLote(
        array $asignacionIds,
        int $usuarioId,
        string $fecha,
        string $motivo,
        ?int $opcionId = null,
        ?int $asignadoPor = null,
        bool $puedeMoverEnProgreso = false,
        array $enProgresoIds = [],
    ): array {
        $this->validarFecha($fecha);
        $asignacionIds = array_values(array_unique($asignacionIds));
        if ($asignacionIds === [] || count($asignacionIds) > self::MAX_LOTE) {
            throw new AsignacionException('PARAMETROS_INVALIDOS', 'Elige entre 1 y ' . self::MAX_LOTE . ' habitaciones.', 400);
        }
        if (Database::fetchOne('SELECT 1 FROM #__usuarios WHERE id = ? AND activo = 1', [$usuarioId]) === null) {
            throw new AsignacionException('USUARIO_NO_ENCONTRADO', 'Esa persona ya no está activa. Recarga la pantalla.', 404);
        }

        $esFutura = $fecha > date('Y-m-d');
        $movibles = [Habitacion::ESTADO_SUCIA, Habitacion::ESTADO_EN_PROGRESO, Habitacion::ESTADO_RECHAZADA, self::ESTADO_TARJETA_PROGRAMADA];
        $lote = [];
        foreach ($asignacionIds as $id) {
            $f = Database::fetchOne(
                'SELECT a.*, h.numero, h.estado, h.es_nochero, h.nochero_modo, h.nochero_hasta, h.es_espacio_comun, h.nochero_ultima_reversion
                   FROM #__asignaciones a JOIN #__habitaciones h ON h.id = a.habitacion_id
                  WHERE a.id = ? AND a.fecha = ? AND a.activa = 1',
                [$id, $fecha]
            );
            if ($f === null) {
                throw new AsignacionException('ASIGNACION_NO_ENCONTRADA', 'Una de las habitaciones ya cambió de persona. No se movió ninguna: revisa la lista y vuelve a elegir.', 409);
            }
            $habitacionId = (int) $f['habitacion_id'];
            $numero = (string) $f['numero'];
            if ((int) $f['usuario_id'] === $usuarioId) {
                throw new AsignacionException('MISMA_PERSONA', "La {$numero} ya es de esa persona. No se movió ninguna.", 400);
            }
            $franja = isset($f['franja']) ? (string) $f['franja'] : null;
            if (!$esFutura) {
                $dos = self::llevaDosTarjetas($f, $fecha);
                $estado = $dos ? $this->estadoDeFilaTarjeta($f) : (string) $f['estado'];
                if (!in_array($estado, $movibles, true)) {
                    throw new AsignacionException('ESTADO_NO_REASIGNABLE', "La {$numero} ya está hecha. No se movió ninguna: revisa la lista y vuelve a elegir.", 409);
                }
                $this->exigirPuedeMoverEnProgreso($habitacionId, $fecha, $puedeMoverEnProgreso, $dos ? self::ventanaDe($franja) : null);
                if ($estado === Habitacion::ESTADO_EN_PROGRESO && !in_array($id, $enProgresoIds, true)) {
                    throw new AsignacionException('HABITACION_EMPEZADA', "La {$numero} se empezó a limpiar mientras elegías. No se movió ninguna: revisa la lista y vuelve a elegir.", 409);
                }
            }
            try {
                $this->exigirAsignable($habitacionId, $usuarioId, $fecha);
            } catch (AsignacionException $e) {
                throw new AsignacionException($e->codigo, "{$numero}: {$e->getMessage()} No se movió ninguna.", $e->httpStatus);
            }
            $lote[] = ['habitacion_id' => $habitacionId, 'numero' => $numero, 'franja' => $franja];
        }

        $n = count($lote);
        $movidas = [];
        foreach ($lote as $l) {
            $a = $this->asignarManual($l['habitacion_id'], $usuarioId, $fecha, $asignadoPor, $l['franja'], $puedeMoverEnProgreso, avisar: false);
            Logger::audit($asignadoPor, 'asignacion.reasignar', 'asignacion', $a->id, [
                'habitacion_id' => $l['habitacion_id'], 'usuario_id' => $usuarioId, 'motivo' => $motivo, 'opcion_id' => $opcionId,
                'lote' => $n,
            ]);
            $movidas[] = $a;
        }

        $cuando = $esFutura ? 'para el ' . date('d-m-Y', (int) strtotime($fecha)) : 'para hoy';
        $numeros = implode(', ', array_column($lote, 'numero'));
        $this->notificaciones->crear(
            $usuarioId,
            'asignacion',
            $n === 1 ? 'Nueva habitación asignada' : "{$n} habitaciones asignadas",
            ($n === 1 ? "Se te asignó la habitación {$numeros}" : "Se te asignaron {$n} habitaciones: {$numeros}") . " {$cuando}.",
            Url::a('/habitaciones')
        );
        return $movidas;
    }

    /**
     * Desasigna la habitación: la saca de la cola del trabajador sin asignársela
     * a nadie (activa = 0), y vuelve al pool "Sin asignar" de la vista.
     *
     * Solo estados no terminales (sucia / en_progreso / rechazada): una pieza ya
     * completada o aprobada no se desasigna (409) — su asignación es el registro
     * de quién la limpió hoy.
     *
     * Si estaba en_progreso vuelve a 'sucia' (nadie la está limpiando ya); la
     * ejecución en curso queda huérfana, igual que al reasignar (ver comentario
     * en ChecklistService::iniciarEjecucion), y la próxima asignación arranca
     * una ejecución nueva desde cero. Por eso quitar una en_progreso exige el
     * permiso asignaciones.mover_en_progreso (ver exigirPuedeMoverEnProgreso).
     *
     * Nada de lo anterior aplica a un día futuro (preasignación): se quita siempre y no se
     * reinicia nada, porque el estado de la pieza es el de hoy (v7.14).
     */
    public function desasignar(int $habitacionId, string $fecha, ?int $actorId = null, bool $puedeMoverEnProgreso = false, ?int $asignacionId = null): void
    {
        $this->validarFecha($fecha);

        // v7.26: en una pieza con dos tarjetas se quita solo la que dice la pantalla ($asignacionId).
        $dos = $this->llevaDosTarjetasId($habitacionId, $fecha);
        $asignacion = $asignacionId !== null
            ? Database::fetchOne(
                'SELECT a.*, h.estado, h.es_nochero, h.nochero_modo, h.nochero_hasta, h.es_espacio_comun, h.nochero_ultima_reversion
                   FROM #__asignaciones a JOIN #__habitaciones h ON h.id = a.habitacion_id
                  WHERE a.id = ? AND a.habitacion_id = ? AND a.fecha = ? AND a.activa = 1',
                [$asignacionId, $habitacionId, $fecha]
            )
            : Database::fetchOne(
                'SELECT a.*, h.estado, h.es_nochero, h.nochero_modo, h.nochero_hasta, h.es_espacio_comun, h.nochero_ultima_reversion
                   FROM #__asignaciones a JOIN #__habitaciones h ON h.id = a.habitacion_id
                  WHERE a.habitacion_id = ? AND a.fecha = ? AND a.activa = 1 ORDER BY a.id DESC LIMIT 1',
                [$habitacionId, $fecha]
            );
        if ($asignacion === null) {
            throw new AsignacionException(
                'ASIGNACION_NO_ENCONTRADA',
                'La habitación no tiene una asignación activa para esa fecha.',
                404
            );
        }

        $hab = Database::fetchOne('SELECT numero, estado FROM #__habitaciones WHERE id = ?', [$habitacionId]);
        if ($hab === null) {
            throw new AsignacionException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }
        // El estado de la pieza es el de HOY. Una preasignación de un día que todavía no llega no se
        // ejecutó: se quita sin mirarlo y sin tocar la limpieza de hoy (v7.14; antes, quitar la de
        // mañana de una pieza en progreso hoy le reiniciaba la limpieza y avisaba «sucia» a Cloudbeds).
        // v7.26: con dos tarjetas manda el estado de ESA tarjeta (una de noche «programada» se puede quitar
        // aunque la pieza ya esté aprobada por la mañana), y solo se reinicia si la limpieza en curso es suya.
        $esFutura = $fecha > date('Y-m-d');
        $estado = $dos ? $this->estadoDeFilaTarjeta($asignacion) : (string) $hab['estado'];
        $desasignables = [Habitacion::ESTADO_SUCIA, Habitacion::ESTADO_EN_PROGRESO, Habitacion::ESTADO_RECHAZADA, self::ESTADO_TARJETA_PROGRAMADA];
        if (!$esFutura && !in_array($estado, $desasignables, true)) {
            throw new AsignacionException(
                'ESTADO_NO_DESASIGNABLE',
                'La habitación ya fue completada: no se puede desasignar.',
                409
            );
        }
        $soloVentana = $dos ? self::ventanaDe(isset($asignacion['franja']) ? (string) $asignacion['franja'] : null) : null;
        $this->exigirPuedeMoverEnProgreso($habitacionId, $fecha, $puedeMoverEnProgreso, $soloVentana);
        $reiniciar = !$esFutura && $estado === Habitacion::ESTADO_EN_PROGRESO;
        $idTarjeta = (int) $asignacion['id'];

        Database::transaction(function () use ($habitacionId, $fecha, $reiniciar, $actorId, $dos, $idTarjeta): void {
            if ($dos) {
                Database::execute('UPDATE #__asignaciones SET activa = 0 WHERE id = ? AND activa = 1', [$idTarjeta]);
            } else {
                Database::execute(
                    'UPDATE #__asignaciones SET activa = 0 WHERE habitacion_id = ? AND fecha = ? AND activa = 1',
                    [$habitacionId, $fecha]
                );
            }
            if ($reiniciar) {
                $this->resetearASucia($habitacionId, $actorId); // R6: con historial, ver asignarManual()
            }
        });

        // Fuera de la transacción: es una llamada de red (Cloudbeds), no debe tener el lock de BD
        // abierto mientras espera. Mismo motivo que en asignarManual().
        if ($reiniciar) {
            $this->avisarCloudbedsSucia($habitacionId);
        }

        Logger::audit($actorId, 'asignacion.desasignar', 'asignacion', (int) $asignacion['id'], [
            'habitacion_id' => $habitacionId,
            'usuario_id' => (int) $asignacion['usuario_id'],
            'fecha' => $fecha,
            'estado_previo' => $hab['estado'],
        ]);

        // Simetría con asignarManual: el trabajador se entera de que la pieza salió de su cola.
        $this->notificaciones->crear(
            (int) $asignacion['usuario_id'],
            'asignacion',
            'Habitación retirada de tu cola',
            "La habitación #{$hab['numero']} ya no está asignada a ti.",
            Url::a('/home')
        );
    }

    /**
     * v7.8: la pieza quedó en mantención o cerrada en Cloudbeds. Sale de la cola de hoy de quien la
     * tenga, con aviso, salvo que ya la esté limpiando (o la haya limpiado): esa limpieza se termina.
     * Lo llama el sync en cada lectura mientras dure el bloqueo, así que también saca una
     * preasignación que recién llega a su día. Devuelve cuántas asignaciones retiró.
     *
     * $comoEsta: «en mantención», «cerrada»… (BloqueosService::comoEsta), para el aviso.
     */
    public function retirarPorBloqueo(int $habitacionId, string $fecha, string $comoEsta): int
    {
        $filas = Database::fetchAll(
            'SELECT a.id, a.usuario_id, h.numero
               FROM #__asignaciones a
               JOIN #__habitaciones h ON h.id = a.habitacion_id
              WHERE a.habitacion_id = ? AND a.fecha = ? AND a.activa = 1
                AND NOT EXISTS (SELECT 1 FROM #__ejecuciones_checklist ec WHERE ec.asignacion_id = a.id)',
            [$habitacionId, $fecha]
        );
        foreach ($filas as $f) {
            Database::execute('UPDATE #__asignaciones SET activa = 0 WHERE id = ? AND activa = 1', [(int) $f['id']]);
            Logger::audit(null, 'asignacion.retirar_por_bloqueo', 'asignacion', (int) $f['id'], [
                'habitacion_id' => $habitacionId,
                'usuario_id' => (int) $f['usuario_id'],
                'fecha' => $fecha,
            ]);
            $this->notificaciones->crear(
                (int) $f['usuario_id'],
                'asignacion',
                'Habitación retirada de tu cola',
                "La habitación #{$f['numero']} quedó {$comoEsta} y ya no está en tu cola.",
                Url::a('/home')
            );
        }
        return count($filas);
    }

    /**
     * v7.8: la pieza salió de mantención o de cerrada y necesita una limpieza nueva, que la supervisora
     * asigna. Se desactivan sus asignaciones de hoy (ya terminadas, o sin empezar): si no, la pieza
     * volvería sola a la cola de quien la limpió antes del bloqueo. Sin aviso: la pieza no estaba
     * pendiente en la cola de nadie. El llamador no la llama si alguien la está limpiando.
     */
    public function soltarParaLimpiezaNueva(int $habitacionId, string $fecha): int
    {
        $ids = array_map(
            static fn(array $f): int => (int) $f['id'],
            Database::fetchAll(
                'SELECT id FROM #__asignaciones WHERE habitacion_id = ? AND fecha = ? AND activa = 1',
                [$habitacionId, $fecha]
            )
        );
        foreach ($ids as $id) {
            Database::execute('UPDATE #__asignaciones SET activa = 0 WHERE id = ?', [$id]);
            Logger::audit(null, 'asignacion.soltar_tras_bloqueo', 'asignacion', $id, [
                'habitacion_id' => $habitacionId,
                'fecha' => $fecha,
            ]);
        }
        return count($ids);
    }

    /**
     * Reordena la cola de un trabajador (array de habitacion_ids en orden deseado).
     *
     * @param list<int> $ordenHabitaciones
     */
    public function reordenarCola(int $usuarioId, string $fecha, array $ordenHabitaciones, ?int $actorId = null): void
    {
        foreach ($ordenHabitaciones as $idx => $habitacionId) {
            Database::execute(
                'UPDATE #__asignaciones SET orden_cola = ? WHERE usuario_id = ? AND fecha = ? AND habitacion_id = ? AND activa = 1',
                [$idx + 1, $usuarioId, $fecha, $habitacionId]
            );
        }
        Logger::audit($actorId, 'asignacion.reordenar_cola', 'usuario', $usuarioId, [
            'fecha' => $fecha, 'orden' => $ordenHabitaciones,
        ]);
    }

    /**
     * Pone la habitación PRIMERA en la cola del trabajador (el resto corre un lugar). Si está a mitad de
     * otra pieza, termina esa primero: la pieza en curso manda (elegirHabitacionActual). Lo usa la
     * re-limpieza con prioridad de la inspección pre-entrega (RevisionEntregaService::pedirRelimpieza).
     */
    public function subirAlInicioDeCola(int $habitacionId, int $usuarioId, string $fecha, ?int $actorId = null): void
    {
        Database::transaction(function () use ($habitacionId, $usuarioId, $fecha): void {
            Database::execute(
                'UPDATE #__asignaciones SET orden_cola = orden_cola + 1 WHERE usuario_id = ? AND fecha = ? AND activa = 1 AND habitacion_id <> ?',
                [$usuarioId, $fecha, $habitacionId]
            );
            Database::execute(
                'UPDATE #__asignaciones SET orden_cola = 1 WHERE habitacion_id = ? AND usuario_id = ? AND fecha = ? AND activa = 1',
                [$habitacionId, $usuarioId, $fecha]
            );
        });
        Logger::audit($actorId, 'asignacion.subir_al_inicio', 'asignacion', $habitacionId, [
            'usuario_id' => $usuarioId, 'fecha' => $fecha,
        ]);
    }

    /**
     * Manda la habitación al final de la cola del trabajador (mayor orden_cola).
     * Usado por la válvula de escape "No puedo terminar ahora".
     */
    public function enviarAlFinalDeCola(int $habitacionId, int $usuarioId, string $fecha, ?int $actorId = null): void
    {
        $siguiente = $this->siguienteOrdenCola($usuarioId, $fecha);
        Database::execute(
            'UPDATE #__asignaciones SET orden_cola = ? WHERE habitacion_id = ? AND usuario_id = ? AND fecha = ? AND activa = 1',
            [$siguiente, $habitacionId, $usuarioId, $fecha]
        );
        Logger::audit($actorId, 'asignacion.enviar_al_final', 'asignacion', $habitacionId, [
            'usuario_id' => $usuarioId, 'fecha' => $fecha, 'nuevo_orden' => $siguiente,
        ]);
    }

    public function obtener(int $id): ?Asignacion
    {
        $fila = Database::fetchOne('SELECT * FROM #__asignaciones WHERE id = ?', [$id]);
        return $fila === null ? null : Asignacion::desdeFila($fila);
    }

    // $fecha=null cae a hoy: con varias activas posibles (una por fecha), sin fecha
    // explícita habría que asumir cuál, y "hoy" es lo que todos los llamadores actuales
    // (ChecklistService en flujos de HOY) necesitan.
    public function obtenerActivaDeHabitacion(int $habitacionId, ?string $fecha = null): ?Asignacion
    {
        $fecha ??= date('Y-m-d');
        $filas = Database::fetchAll(
            'SELECT * FROM #__asignaciones WHERE habitacion_id = ? AND fecha = ? AND activa = 1 ORDER BY id DESC',
            [$habitacionId, $fecha]
        );
        if ($filas === []) {
            return null;
        }
        if (count($filas) === 1) {
            return Asignacion::desdeFila($filas[0]);
        }
        // v7.26: dos tarjetas (día y noche). Manda la que tiene la limpieza viva; si ninguna, la de la ventana
        // que corresponde a esta hora (la de noche desde la hora de la tarde).
        foreach ($filas as $f) {
            if (Database::fetchOne(
                'SELECT 1 FROM #__ejecuciones_checklist WHERE asignacion_id = ? AND estado IN (?, ?)',
                [(int) $f['id'], EjecucionChecklist::ESTADO_EN_PROGRESO, EjecucionChecklist::ESTADO_COMPLETADA]
            ) !== null) {
                return Asignacion::desdeFila($f);
            }
        }
        $ventana = ($fecha === date('Y-m-d') && $this->nocheDisponible($fecha)) ? 'noche' : 'dia';
        foreach ($filas as $f) {
            if (self::ventanaDe(isset($f['franja']) ? (string) $f['franja'] : null) === $ventana) {
                return Asignacion::desdeFila($f);
            }
        }
        return Asignacion::desdeFila($filas[0]);
    }

    /**
     * La tarjeta con que una persona empieza (o retoma) la limpieza de una pieza (ChecklistService::iniciarEjecucion).
     * Con una sola tarjeta es la activa de siempre. Con dos (v7.26), la de ESTA persona que se puede trabajar ahora:
     * primero la que tiene su limpieza en curso, después una sucia o rechazada. Si la suya es la de noche y todavía
     * no le toca, o la de la mañana ya pasó a la noche, lo dice con un error claro.
     */
    public function tarjetaParaEmpezar(int $habitacionId, int $usuarioId, string $fecha): ?Asignacion
    {
        if (!$this->llevaDosTarjetasId($habitacionId, $fecha)) {
            return $this->obtenerActivaDeHabitacion($habitacionId, $fecha);
        }
        $filas = Database::fetchAll(
            'SELECT a.*, h.estado, h.es_nochero, h.nochero_modo, h.nochero_hasta, h.es_espacio_comun, h.nochero_ultima_reversion
               FROM #__asignaciones a JOIN #__habitaciones h ON h.id = a.habitacion_id
              WHERE a.habitacion_id = ? AND a.usuario_id = ? AND a.fecha = ? AND a.activa = 1
              ORDER BY a.id',
            [$habitacionId, $usuarioId, $fecha]
        );
        $estados = [];
        foreach ($filas as $f) {
            $estado = $this->estadoDeFilaTarjeta($f);
            if ($estado === Habitacion::ESTADO_EN_PROGRESO && Database::fetchOne(
                "SELECT 1 FROM #__ejecuciones_checklist WHERE asignacion_id = ? AND estado = 'en_progreso'",
                [(int) $f['id']]
            ) !== null) {
                return Asignacion::desdeFila($f);
            }
            $estados[] = [$estado, $f];
        }
        foreach ($estados as [$estado, $f]) {
            if (in_array($estado, [Habitacion::ESTADO_SUCIA, Habitacion::ESTADO_RECHAZADA], true)) {
                return Asignacion::desdeFila($f);
            }
        }
        foreach ($estados as [$estado]) {
            if ($estado === self::ESTADO_TARJETA_PROGRAMADA) {
                $hora = (new HoraTardeService())->hora();
                throw new AsignacionException(
                    'TARJETA_PROGRAMADA',
                    $this->nocheDisponible($fecha)
                        ? 'Todavía está la limpieza de la mañana de esta pieza: la tuya se empieza cuando termine.'
                        : "Esta es tu limpieza de noche: se empieza desde las {$hora}.",
                    409
                );
            }
            if ($estado === self::ESTADO_TARJETA_NO_LIMPIADA) {
                throw new AsignacionException(
                    'TARJETA_PASO_A_LA_NOCHE',
                    'La limpieza de la mañana de esta pieza pasó a la noche: ya no te toca.',
                    409
                );
            }
        }
        return null;
    }

    /**
     * Vista consolidada para la página de Asignaciones:
     *   - si $fecha es HOY: habitaciones "sucia"/"rechazada" sin asignar (agrupadas por hotel)
     *     + candidatas a 2ª limpieza ("re_limpiar")
     *   - si $fecha es FUTURA (planificación semanal): las piezas sin asignación activa esa fecha
     *     que ese día necesitan limpieza según las reservas de Cloudbeds, cada una con su
     *     `tipo_dia` (v7.15, ver filtrarPorReservas); "re_limpiar" queda vacío
     *   - si $fecha ya pasó: todo el inventario activo sin asignación activa esa fecha
     *   - trabajadores con turno esa fecha, con su cola (habitaciones + estados)
     *   - v7.25 (pestañas Día | Noche): `ventana_noche` {hora, disponible}; `dia_noche_barridas` (hoy, desde
     *     la hora de la tarde: Día/Noche barridas que siguen con la tarjeta de la mañana, para darles la de
     *     noche); y `progreso_ventana` {dia, noche} de cada persona. El pool viaja entero, cada pieza con su
     *     `chapa`: la pantalla lo reparte en las pestañas. Ver docs/asignacion.md §3.4.
     *
     * @param string $hotel código del hotel ('ambos', '1_sur', 'inn', etc.)
     * @param string $fecha YYYY-MM-DD
     * @return array{
     *     fecha: string,
     *     hotel: string,
     *     sin_asignar: array<int, array<string, mixed>>,
     *     re_limpiar: array<int, array<string, mixed>>,
     *     dia_noche_barridas: list<array<string, mixed>>,
     *     ventana_noche: array{hora: string, disponible: bool},
     *     trabajadores: list<array<string, mixed>>,
     *     reservas: array{hoteles_sin_dato: list<string>}|null
     * }
     */
    public function vistaConsolidada(string $hotel, string $fecha, bool $incluirPrueba = false): array
    {
        // v7.5: sin habitaciones.ver_prueba, la habitación de prueba no sale en el pool, en «Volver a
        // limpiar» ni en las colas.
        $sinPrueba = $incluirPrueba ? '' : ' AND ' . HabitacionesPrueba::sqlSinPrueba();
        $filtroHotel = ($hotel === 'ambos') ? null : $hotel;
        $esHoy = $fecha === date('Y-m-d');
        $esFutura = $fecha > date('Y-m-d');

        if ($esHoy) {
            $this->reconciliarPreasignaciones($fecha);
        }

        // v7.26: la tarjeta de noche de una Día/Noche no la saca del pool de la mañana (sigue necesitando la de día).
        $dosTarjetas = self::tarjetaNocheDoble();
        [$sinNoche, $paramsSinNoche] = self::sqlSinTarjetaNocheDeDiaNoche('a', 'h', $fecha);

        if ($esHoy) {
            // Habitaciones sucias o rechazadas SIN asignación activa hoy
            // (las rechazadas necesitan reasignarse — al hacerlo, asignarManual las pasa a 'sucia')
            // cb_frontdesk_status viaja para que la supervisora vea, al elegir a quién asignar,
            // cuáles son "cambio" (check-out/turnover, urgentes) vs "sigue" (stayover) — solo
            // informativo, no filtra el pool. Ver AsignacionService::vistaConsolidada().
            // Las bloqueadas en Cloudbeds (mantención/cerrada, v7.8) no salen: hoy no se pueden asignar.
            $sqlSin ='SELECT h.id, h.numero, h.edificio, h.piso, h.estado, h.es_nochero, h.nochero_modo, h.nochero_hasta, h.cb_frontdesk_status,
                              ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre, th.nombre AS tipo_nombre
                         FROM #__habitaciones h
                         JOIN #__hoteles ho ON ho.id = h.hotel_id
                         JOIN #__tipos_habitacion th ON th.id = h.tipo_habitacion_id
                    LEFT JOIN #__asignaciones a ON a.habitacion_id = h.id AND a.fecha = ? AND a.activa = 1' . $sinNoche . '
                        WHERE h.activa = 1
                          AND h.es_espacio_comun = 0
                          AND h.estado IN (\'sucia\', \'rechazada\')
                          AND ' . BloqueosService::sqlSinBloqueo() . '
                          AND a.id IS NULL';
        } else {
            // Otro día: no hay "estado real" que consultar (nadie sabe si la pieza estará sucia ese
            // día), así que se trae todo el inventario activo sin asignación esa fecha. Para un día
            // futuro, después filtrarPorReservas() deja solo lo que ese día necesita limpieza según
            // Cloudbeds (v7.15). Ver plan "asignaciones a días futuros".
            $sqlSin = 'SELECT h.id, h.numero, h.edificio, h.piso, h.estado, h.es_nochero, h.nochero_modo, h.nochero_hasta, h.cloudbeds_room_id,
                              ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre, ho.cloudbeds_property_id,
                              ho.sabanas_cada_n_dias, th.nombre AS tipo_nombre, ' . SabanasService::SQL_COLUMNAS_PIEZA . '
                         FROM #__habitaciones h
                         JOIN #__hoteles ho ON ho.id = h.hotel_id
                         JOIN #__tipos_habitacion th ON th.id = h.tipo_habitacion_id
                    LEFT JOIN #__asignaciones a ON a.habitacion_id = h.id AND a.fecha = ? AND a.activa = 1' . $sinNoche . '
                        WHERE h.activa = 1
                          AND h.es_espacio_comun = 0
                          AND a.id IS NULL';
        }
        $sqlSin .= $sinPrueba;
        $paramsSin = [$fecha, ...$paramsSinNoche];
        if ($filtroHotel !== null) {
            $sqlSin .= ' AND ho.codigo = ?';
            $paramsSin[] = $filtroHotel;
        }
        $sqlSin .= ' ORDER BY ho.codigo, h.numero';
        $sinAsignar = Database::fetchAll($sqlSin, $paramsSin);
        // Cast explícito: MariaDB devuelve TINYINT como string ("0"/"1"), y "0" es truthy en JS
        // (mismo problema documentado en HabitacionService::listar). Sin esto el círculo de
        // nochero se pintaría en todas las tarjetas del pool.
        // v7.26: qué piezas ya tienen tarjeta de noche ese día (una Día/Noche con la de noche no sale en Noche).
        $conTarjetaNoche = [];
        if ($dosTarjetas) {
            foreach (Database::fetchAll(
                'SELECT DISTINCT habitacion_id FROM #__asignaciones WHERE fecha = ? AND activa = 1 AND franja = ?',
                [$fecha, Asignacion::FRANJA_NOCHE]
            ) as $f) {
                $conTarjetaNoche[(int) $f['habitacion_id']] = true;
            }
        }
        $nocheDisponible = $this->nocheDisponible($fecha);
        foreach ($sinAsignar as $i => &$fila) {
            // v7.23: la chapa de ese día (una marca que vence antes no cuenta al planificar un día futuro).
            $fila['chapa'] = HabitacionService::chapaDeFila($fila, $fecha);
            $fila['es_nochero'] = ((int) ($fila['es_nochero'] ?? 0)) === 1;
            $fila['tiene_tarjeta_noche'] = isset($conTarjetaNoche[(int) $fila['id']]);
            // v7.26: desde la hora de la tarde, una Día/Noche que ya tiene tarjeta de noche es de la noche (si nadie
            // la limpió en la mañana, la limpia la de noche): ya no se reparte en Día.
            if ($esHoy && $nocheDisponible && $fila['tiene_tarjeta_noche'] && $fila['chapa'] === Habitacion::NOCHERO_DIA_NOCHE) {
                unset($sinAsignar[$i]);
            }
        }
        unset($fila);
        $sinAsignar = array_values($sinAsignar);

        // Reservas de Cloudbeds de un día futuro, una consulta por hotel para toda la vista (pool y
        // colas). Ver tipoDelDia().
        $reservasPorHotel = [];
        if ($esFutura) {
            $sinAsignar = $this->filtrarPorReservas($sinAsignar, $fecha, $reservasPorHotel);
        } elseif (!$esHoy) {
            // Un día pasado no se filtra: esas columnas solo las usa filtrarPorReservas().
            foreach ($sinAsignar as &$fila) {
                unset($fila['cloudbeds_room_id'], $fila['cloudbeds_property_id'], $fila['sabanas_cada_n_dias']);
                $fila = SabanasService::quitarAux($fila);
            }
            unset($fila);
        }

        // "Volver a limpiar" solo tiene sentido con estado real (hoy): para fechas futuras no hay
        // forma de saber si la pieza quedará limpia antes de que llegue el día.
        if ($esHoy) {
            // Piezas ya limpias HOY (aprobadas) sin asignación activa: candidatas a una 2ª limpieza en
            // otra ventana (día/noche). Al pedirles limpieza, asignarManual las resetea a 'sucia' y la
            // nueva limpieza arranca de cero. Ver docs/limpiezas-multiples-dia.md
            // Piezas ASIGNADAS hoy que ya quedaron limpias: se scoping por la asignación activa de la
            // fecha (su fecha es local, a diferencia de created_at que va en UTC). Una pieza recién
            // limpiada conserva su asignación (completada) activa; al pedir otra limpieza, asignarManual
            // la desactiva y crea la nueva. Excluye aprobadas de días anteriores (sin asignación de hoy).
            // Incluye las que aprobó el cierre automático (R5, v6.17): con el cierre de las 15:50,
            // casi todo lo de la mañana queda así, y sin esto no se les podía pedir otra limpieza.
            $sqlRe = 'SELECT h.id, h.numero, h.estado, h.es_nochero, h.nochero_modo, h.nochero_hasta,
                             ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre, th.nombre AS tipo_nombre
                         FROM #__habitaciones h
                         JOIN #__hoteles ho ON ho.id = h.hotel_id
                         JOIN #__tipos_habitacion th ON th.id = h.tipo_habitacion_id
                        WHERE h.activa = 1
                          AND h.es_espacio_comun = 0
                          AND h.estado IN (\'aprobada\', \'aprobada_con_observacion\', \'aprobada_automatica\')
                          AND EXISTS (SELECT 1 FROM #__asignaciones a WHERE a.habitacion_id = h.id AND a.fecha = ? AND a.activa = 1)';
            $sqlRe .= $sinPrueba;
            $paramsRe = [$fecha];
            if ($filtroHotel !== null) {
                $sqlRe .= ' AND ho.codigo = ?';
                $paramsRe[] = $filtroHotel;
            }
            $sqlRe .= ' ORDER BY ho.codigo, h.numero';
            $reLimpiar = [];
            foreach (Database::fetchAll($sqlRe, $paramsRe) as $fila) {
                // v7.26: la segunda limpieza de una Día/Noche es su tarjeta de noche (pool de Noche), no esta.
                if ($dosTarjetas && HabitacionService::chapaDeFila($fila, $fecha) === Habitacion::NOCHERO_DIA_NOCHE) {
                    continue;
                }
                unset($fila['es_nochero'], $fila['nochero_modo'], $fila['nochero_hasta']);
                $reLimpiar[] = $fila;
            }
        } else {
            $reLimpiar = [];
        }

        // v7.25: Día/Noche que el barrido de hoy devolvió a sucia y siguen con la tarjeta de la mañana (la de
        // quien la limpió temprano). Salen en el pool de Noche: al asignarlas, asignarManual apaga esa tarjeta
        // y crea la de noche. La limpieza de la mañana no se pierde: el Registro y Reportes leen las limpiezas,
        // no las tarjetas. Una rechazada, en curso o por inspeccionar no está acá (estado 'sucia').
        // v7.26 (interruptor prendido): en su lugar, las Día/Noche con tarjeta de día y SIN tarjeta de noche, hoy a
        // cualquier hora y al planificar un día futuro: al asignarlas se SUMA la de noche (la de día se queda).
        $horaTarde = (new HoraTardeService())->hora();
        $diaNocheBarridas = [];
        if ($dosTarjetas && ($esHoy || $esFutura)) {
            $diaNocheBarridas = $this->diaNocheSinTarjetaNoche($fecha, $esHoy, $sinPrueba, $filtroHotel, $reservasPorHotel);
        } elseif ($esHoy && $nocheDisponible) {
            $sqlBarr = 'SELECT h.id, h.numero, h.edificio, h.piso, h.estado, h.es_nochero, h.nochero_modo, h.nochero_hasta,
                               h.cb_frontdesk_status, ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre,
                               th.nombre AS tipo_nombre, u.nombre AS asignada_a
                          FROM #__habitaciones h
                          JOIN #__hoteles ho ON ho.id = h.hotel_id
                          JOIN #__tipos_habitacion th ON th.id = h.tipo_habitacion_id
                          JOIN #__asignaciones a ON a.habitacion_id = h.id AND a.fecha = ? AND a.activa = 1
                          JOIN #__usuarios u ON u.id = a.usuario_id
                         WHERE h.activa = 1
                           AND h.es_espacio_comun = 0
                           AND h.estado = ?
                           AND h.es_nochero = 1 AND h.nochero_modo = ?
                           AND (h.nochero_hasta IS NULL OR h.nochero_hasta >= ?)
                           AND h.nochero_ultima_reversion = ?
                           AND (a.franja IS NULL OR a.franja <> ?)
                           AND ' . BloqueosService::sqlSinBloqueo() . $sinPrueba;
            $paramsBarr = [$fecha, Habitacion::ESTADO_SUCIA, Habitacion::NOCHERO_DIA_NOCHE, $fecha, $fecha, Asignacion::FRANJA_NOCHE];
            if ($filtroHotel !== null) {
                $sqlBarr .= ' AND ho.codigo = ?';
                $paramsBarr[] = $filtroHotel;
            }
            $sqlBarr .= ' ORDER BY ho.codigo, h.numero';
            foreach (Database::fetchAll($sqlBarr, $paramsBarr) as $fila) {
                $fila['chapa'] = HabitacionService::chapaDeFila($fila, $fecha);
                $fila['es_nochero'] = true;
                $diaNocheBarridas[] = $fila;
            }
        }

        // A quién se le puede asignar ese día (v7.14): aseo con turno + «otros» que limpian, con o sin
        // turno. Cada uno trae su grupo para las pestañas «Aseo / Otros». Ver PersonalAsignableService.
        $trabajadores = (new PersonalAsignableService())->listar($fecha, $filtroHotel);

        $trabajadoresVista = [];
        foreach ($trabajadores as $tr) {
            $cola = HabitacionesPrueba::filtrar($this->colaDelTrabajador($tr['id'], $fecha), $incluirPrueba);
            if ($filtroHotel !== null) {
                $cola = array_values(array_filter(
                    $cola,
                    static fn(array $h) => ($h['hotel_codigo'] ?? null) === $filtroHotel
                ));
            }
            if ($esFutura) {
                $cola = $this->anotarColaFutura($cola, $fecha, $reservasPorHotel);
            }
            // v7.25: la ventana de cada tarjeta (franja 'noche' = Noche; sin franja, mañana o tarde = Día),
            // para que cada pestaña cuente solo lo suyo.
            $deNoche = static fn(array $h): bool => ($h['franja'] ?? null) === Asignacion::FRANJA_NOCHE;
            $trabajadoresVista[] = [
                'usuario' => [
                    'id' => $tr['id'],
                    'nombre' => $tr['nombre'],
                    'rut' => $tr['rut'],
                    'hotel_default' => $tr['hotel_default'],
                    'grupo' => $tr['grupo'],
                    'con_turno' => $tr['con_turno'],
                ],
                'cola' => $cola,
                'progreso' => self::progresoDeCola($cola, $esFutura),
                'progreso_ventana' => [
                    'dia' => self::progresoDeCola(array_filter($cola, static fn(array $h): bool => !$deNoche($h)), $esFutura),
                    'noche' => self::progresoDeCola(array_filter($cola, $deNoche), $esFutura),
                ],
            ];
        }

        return [
            'fecha' => $fecha,
            'hotel' => $hotel,
            'sin_asignar' => $sinAsignar,
            're_limpiar' => $reLimpiar,
            'dia_noche_barridas' => $diaNocheBarridas,
            'tarjeta_noche_doble' => $dosTarjetas,
            'ventana_noche' => ['hora' => $horaTarde, 'disponible' => $nocheDisponible],
            'trabajadores' => $trabajadoresVista,
            'reservas' => $esFutura ? ['hoteles_sin_dato' => array_values(array_map(
                static fn(array $h): string => $h['nombre'],
                array_filter($reservasPorHotel, static fn(array $h): bool => $h['piezas'] === null)
            ))] : null,
        ];
    }

    /**
     * Cuántas tarjetas de una cola van en cada estado (la línea «N/M completadas · P pendientes» de cada
     * persona en Asignaciones). Un día futuro todavía no se limpió nada: el estado de hoy es solo referencia
     * y todo cuenta como pendiente (v7.14).
     *
     * @param array<array-key, array<string, mixed>> $cola
     * @return array{pendientes: int, en_progreso: int, completadas: int, rechazadas: int, total: int}
     */
    private static function progresoDeCola(array $cola, bool $esFutura): array
    {
        $p = ['pendientes' => 0, 'en_progreso' => 0, 'completadas' => 0, 'rechazadas' => 0, 'total' => count($cola)];
        foreach ($cola as $h) {
            $estado = $h['estado'] ?? '';
            // v7.26: una tarjeta de noche «programada» es trabajo que viene; una de día «No limpiada» ya no es de nadie
            // (no suma ni como pendiente ni como completada, pero sí en el total: estaba asignada).
            if ($esFutura || $estado === 'sucia' || $estado === self::ESTADO_TARJETA_PROGRAMADA) {
                $p['pendientes']++;
            } elseif ($estado === 'en_progreso') {
                $p['en_progreso']++;
            } elseif (in_array($estado, ['completada_pendiente_auditoria', 'aprobada', 'aprobada_con_observacion', 'aprobada_automatica'], true)) {
                $p['completadas']++;
            } elseif ($estado === 'rechazada') {
                $p['rechazadas']++;
            }
        }
        return $p;
    }

    /**
     * v7.26: Día/Noche vigentes ese día que tienen tarjeta de día y todavía no la de noche (pool de Noche con el
     * interruptor prendido), con quién tiene la de día (`asignada_a`). Hoy, sin las bloqueadas; un día futuro,
     * filtradas por las reservas de Cloudbeds como el resto del pool (filtrarPorReservas).
     *
     * @param array<string, array{nombre: string, piezas: array<string, array{tipo: string, llegada: ?string}>|null}> $reservasPorHotel
     * @return list<array<string, mixed>>
     */
    private function diaNocheSinTarjetaNoche(string $fecha, bool $esHoy, string $sinPrueba, ?string $filtroHotel, array &$reservasPorHotel): array
    {
        $sql = 'SELECT h.id, h.numero, h.edificio, h.piso, h.estado, h.es_nochero, h.nochero_modo, h.nochero_hasta,
                       h.cb_frontdesk_status, h.cloudbeds_room_id, ho.cloudbeds_property_id, ho.sabanas_cada_n_dias,
                       ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre, th.nombre AS tipo_nombre, u.nombre AS asignada_a,
                       ' . SabanasService::SQL_COLUMNAS_PIEZA . '
                  FROM #__habitaciones h
                  JOIN #__hoteles ho ON ho.id = h.hotel_id
                  JOIN #__tipos_habitacion th ON th.id = h.tipo_habitacion_id
                  JOIN #__asignaciones a ON a.habitacion_id = h.id AND a.fecha = ? AND a.activa = 1
                                        AND (a.franja IS NULL OR a.franja <> ?)
                  JOIN #__usuarios u ON u.id = a.usuario_id
                 WHERE h.activa = 1
                   AND h.es_espacio_comun = 0
                   AND h.es_nochero = 1 AND h.nochero_modo = ?
                   AND (h.nochero_hasta IS NULL OR h.nochero_hasta >= ?)
                   AND NOT EXISTS (SELECT 1 FROM #__asignaciones an
                                    WHERE an.habitacion_id = h.id AND an.fecha = ? AND an.activa = 1 AND an.franja = ?)'
            . ($esHoy ? ' AND ' . BloqueosService::sqlSinBloqueo() : '') . $sinPrueba;
        $params = [$fecha, Asignacion::FRANJA_NOCHE, Habitacion::NOCHERO_DIA_NOCHE, $fecha, $fecha, Asignacion::FRANJA_NOCHE];
        if ($filtroHotel !== null) {
            $sql .= ' AND ho.codigo = ?';
            $params[] = $filtroHotel;
        }
        $sql .= ' ORDER BY ho.codigo, h.numero';
        $filas = [];
        foreach (Database::fetchAll($sql, $params) as $fila) {
            $fila['chapa'] = Habitacion::NOCHERO_DIA_NOCHE;
            $fila['es_nochero'] = true;
            $filas[] = $fila;
        }
        if (!$esHoy) {
            return $this->filtrarPorReservas($filas, $fecha, $reservasPorHotel);
        }
        foreach ($filas as &$fila) {
            unset($fila['cloudbeds_room_id'], $fila['cloudbeds_property_id'], $fila['sabanas_cada_n_dias']);
            $fila = SabanasService::quitarAux($fila);
        }
        unset($fila);
        return $filas;
    }

    /**
     * Lo que pasa en una pieza un día futuro, según las reservas de Cloudbeds (v7.15). Una sola
     * etiqueta por pieza (decisiones de Nicolás del 06/11/2026):
     *  - `se_va` / `cambio`: salida, o salida y llegada el mismo día (siempre llevan sábanas)
     *  - `sabanas`: sigue, y ese día le toca cambio de sábanas (misma regla que «Sábanas hoy»)
     *  - `sigue`: sigue, sin sábanas (aseo liviano, sin etiqueta)
     *  - `sin_limpieza`: sin reserva, o solo llega (ya se limpió cuando salió el anterior)
     *  - null: no se sabe (Cloudbeds no contestó para ese hotel, o la pieza no está enlazada, como
     *    la PRUEBA)
     *
     * @param array<string, mixed> $fila hotel_codigo, hotel_nombre, cloudbeds_property_id,
     *                                   cloudbeds_room_id y sabanas_cada_n_dias de la pieza, más las de
     *                                   SabanasService::SQL_COLUMNAS_PIEZA (v7.28: opción de la pieza
     *                                   vigente ese día y último cambio manual)
     * @param array<string, array{nombre: string, piezas: array<string, array{tipo: string, llegada: ?string}>|null}> $porHotel
     *        lo ya consultado en esta vista, por código de hotel (se completa acá)
     */
    private function tipoDelDia(array $fila, string $fecha, array &$porHotel): ?string
    {
        $hotel = (string) $fila['hotel_codigo'];
        if (!array_key_exists($hotel, $porHotel)) {
            $porHotel[$hotel] = [
                'nombre' => (string) $fila['hotel_nombre'],
                'piezas' => $this->ocupacionFutura()->piezasDelDia((string) ($fila['cloudbeds_property_id'] ?? ''), $fecha),
            ];
        }
        $piezas = $porHotel[$hotel]['piezas'];
        $roomId = (string) ($fila['cloudbeds_room_id'] ?? '');
        if ($piezas === null || $roomId === '') {
            return null;
        }
        $pieza = $piezas[$roomId] ?? null;
        if ($pieza === null || $pieza['tipo'] === OcupacionFuturaService::TIPO_LLEGA) {
            return self::TIPO_DIA_SIN_LIMPIEZA;
        }
        if ($pieza['tipo'] === OcupacionFuturaService::TIPO_SIGUE && $this->sabanas->tocaCambioSabanas(
            'stayover',
            $this->sabanas->desde($pieza['llegada'], isset($fila['sabanas_manual_el']) ? (string) $fila['sabanas_manual_el'] : null),
            $this->sabanas->nDias($fila, $fecha),
            $fecha
        )) {
            return self::TIPO_DIA_SABANAS;
        }
        return $pieza['tipo'];
    }

    private function ocupacionFutura(): OcupacionFuturaService
    {
        return $this->ocupacionFutura ?? ($this->ocupacionFuturaCreada ??= new OcupacionFuturaService());
    }

    /**
     * Pool de un día futuro (v7.15): deja solo las piezas que ese día necesitan limpieza según las
     * reservas de Cloudbeds, cada una con su `tipo_dia` (ver tipoDelDia). Fuera las `sin_limpieza`.
     * Si no se pudo consultar un hotel, ese hotel muestra todo, como antes de la v7.15, sin etiqueta;
     * la vista lo avisa con `reservas.hoteles_sin_dato`.
     *
     * @param list<array<string, mixed>> $filas
     * @param array<string, array{nombre: string, piezas: array<string, array{tipo: string, llegada: ?string}>|null}> $porHotel
     * @return list<array<string, mixed>>
     */
    private function filtrarPorReservas(array $filas, string $fecha, array &$porHotel): array
    {
        $resultado = [];
        foreach ($filas as $fila) {
            $tipoDia = $this->tipoDelDia($fila, $fecha, $porHotel);
            if ($tipoDia === self::TIPO_DIA_SIN_LIMPIEZA) {
                continue;
            }
            unset($fila['cloudbeds_room_id'], $fila['cloudbeds_property_id'], $fila['sabanas_cada_n_dias']);
            $fila = SabanasService::quitarAux($fila);
            $fila['tipo_dia'] = $tipoDia;
            $resultado[] = $fila;
        }
        return $resultado;
    }

    /**
     * Cola de una persona un día futuro (v7.15, pedido de Nicolás del 06/11/2026): cada pieza lleva su
     * `tipo_dia`, para ver qué le tocó a cada una y repartir parejo. Las preasignadas que ese día no
     * necesitan limpieza quedan como `sin_limpieza` (si no, se confundirían con «sigue»).
     *
     * @param list<array<string, mixed>> $cola filas de colaDelTrabajador()
     * @param array<string, array{nombre: string, piezas: array<string, array{tipo: string, llegada: ?string}>|null}> $porHotel
     * @return list<array<string, mixed>>
     */
    private function anotarColaFutura(array $cola, string $fecha, array &$porHotel): array
    {
        if ($cola === []) {
            return $cola;
        }
        $ids = array_map(static fn(array $h): int => (int) $h['habitacion_id'], $cola);
        $marcas = implode(', ', array_fill(0, count($ids), '?'));
        $datos = [];
        foreach (Database::fetchAll(
            "SELECT h.id, h.cloudbeds_room_id, ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre,
                    ho.cloudbeds_property_id, ho.sabanas_cada_n_dias, " . SabanasService::SQL_COLUMNAS_PIEZA . "
               FROM #__habitaciones h
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE h.id IN ({$marcas})",
            $ids
        ) as $fila) {
            $datos[(int) $fila['id']] = $fila;
        }
        foreach ($cola as &$h) {
            $fila = $datos[(int) $h['habitacion_id']] ?? null;
            $h['tipo_dia'] = $fila === null ? null : $this->tipoDelDia($fila, $fecha, $porHotel);
        }
        unset($h);
        return $cola;
    }

    /**
     * Cola del trabajador para una fecha, ordenada por orden_cola.
     *
     * $verDesocupada (v7.28): trae «Pieza desocupada» (desocupada / desocupada_hora) solo si quien pide la cola tiene
     * habitaciones.ver_desocupada; si no, las filas salen sin esos datos.
     *
     * @return list<array<string, mixed>>
     */
    public function colaDelTrabajador(int $usuarioId, string $fecha, bool $verDesocupada = false): array
    {
        if ($fecha === date('Y-m-d')) {
            $this->reconciliarPreasignaciones($fecha);
        }
        // en_curso_propia: la pieza tiene una ejecución en progreso del mismo trabajador, colgando
        // de esta asignación activa. Es la misma condición del candado "una a la vez" de
        // ChecklistService::iniciarEjecucion, y la usa elegirHabitacionActual(). Exige además que
        // la pieza siga 'en_progreso': si la sacaron por otro camino («Marcar sucia», «sin aseo»,
        // Cloudbeds), esa ejecución está vencida y no debe ganarle a las pendientes.
        $filas = Database::fetchAll(
            "SELECT a.*, h.numero, h.edificio, h.piso, h.estado, h.es_prueba, h.cb_frontdesk_status, h.cb_arrival_date,
                    h.cb_departure_date, h.cb_huespedes, h.cb_huespedes_llegan, h.limpieza_completa_pendiente,
                    h.es_nochero, h.nochero_modo, h.nochero_hasta, h.es_espacio_comun, h.cb_ocupada, h.nochero_ultima_reversion,
                    h.cloudbeds_room_name, h.desocupada_at,
                    ho.codigo AS hotel_codigo, ho.sabanas_cada_n_dias, th.nombre AS tipo_nombre,
                    " . SabanasService::SQL_COLUMNAS_PIEZA . ",
                    (h.estado = 'en_progreso' AND EXISTS (SELECT 1 FROM #__ejecuciones_checklist ec
                             WHERE ec.asignacion_id = a.id AND ec.usuario_id = a.usuario_id
                               AND ec.estado = 'en_progreso')) AS en_curso_propia
               FROM #__asignaciones a
               JOIN #__habitaciones h ON h.id = a.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
               JOIN #__tipos_habitacion th ON th.id = h.tipo_habitacion_id
              WHERE a.usuario_id = ? AND a.fecha = ? AND a.activa = 1
              ORDER BY a.orden_cola, a.id",
            [$usuarioId, $fecha]
        );
        return array_map(function (array $f) use ($fecha, $verDesocupada): array {
            $f['es_prueba'] = ((int) ($f['es_prueba'] ?? 0)) === 1;
            // v7.23: la chapa de ese día (Día, Noche o Día/Noche), para la tarjeta de la cola. Las áreas comunes
            // no llevan.
            $f['chapa'] = ((int) ($f['es_espacio_comun'] ?? 0)) === 1 ? null : HabitacionService::chapaDeFila($f, $fecha);
            // v7.26: en una pieza con dos tarjetas, `estado` es el de ESTA tarjeta (programada, no_limpiada, el
            // resultado de su limpieza…) y `estado_pieza` el de la pieza. Así lo usan solos el Inicio, el tablero,
            // el progreso y la habitación actual.
            $f['estado_pieza'] = $f['estado'];
            if ($fecha === date('Y-m-d') && self::llevaDosTarjetas($f, $fecha)) {
                $f['estado'] = $this->estadoDeFilaTarjeta($f);
            }
            $f['es_nochero'] = ((int) ($f['es_nochero'] ?? 0)) === 1;
            unset($f['nochero_ultima_reversion']);
            // v7.28: «Pieza desocupada» (número rojo), también en la tarjeta de quien limpia, si tiene el permiso.
            $f = HabitacionService::anotarDesocupada($f, $verDesocupada);
            return $this->sabanas->anotarFila($f);
        }, $filas);
    }

    /**
     * Habitación "actual" del trabajador en el flujo una-a-la-vez (docs/home-trabajador.md §6.2).
     * Devuelve null si no queda ninguna pendiente (cola vacía o todo completado).
     *
     * Una sola fuente de verdad: la usan este endpoint de cola, el candado de orden de
     * ChecklistService::iniciarEjecucion y HomeController (Inicio del trabajador y equipo de la
     * supervisora), vía elegirHabitacionActual().
     *
     * @return array<string, mixed>|null Fila de la cola (forma de colaDelTrabajador).
     */
    public function habitacionActualDeCola(int $usuarioId, string $fecha, bool $verDesocupada = false): ?array
    {
        return self::elegirHabitacionActual($this->colaDelTrabajador($usuarioId, $fecha, $verDesocupada));
    }

    /**
     * Elige la habitación actual de una cola ya cargada (filas de colaDelTrabajador, en orden):
     *   1. la que el trabajador tiene EN CURSO (en_curso_propia), aunque haya pendientes antes;
     *   2. si no tiene ninguna en curso, la primera pendiente de la cola (sucia, rechazada, o
     *      en_progreso sin ejecución suya: una pieza que le movieron a medio limpiar).
     *
     * El punto 1 evita que el trabajador quede trabado cuando una pendiente queda antes que la
     * que está limpiando: una pieza que ya había terminado y la rechazan (conserva su lugar), una
     * pendiente que la supervisora sube en la cola o un nochero que vuelve a pendiente a las
     * 16:00. Con "la primera sin terminar", el Inicio le mostraba esa pendiente (que el candado no
     * le deja empezar) y la ficha no le cargaba el checklist de la que tiene en curso.
     *
     * @param list<array<string, mixed>> $cola
     * @return array<string, mixed>|null
     */
    public static function elegirHabitacionActual(array $cola): ?array
    {
        foreach ($cola as $item) {
            if ((bool) ($item['en_curso_propia'] ?? false)) {
                return $item;
            }
        }
        foreach ($cola as $item) {
            if (in_array($item['estado'], ['en_progreso', 'sucia', 'rechazada'], true)) {
                return $item;
            }
        }
        return null;
    }

    public function esHabitacionAsignadaA(int $habitacionId, int $usuarioId, string $fecha): bool
    {
        $fila = Database::fetchOne(
            'SELECT 1 FROM #__asignaciones WHERE habitacion_id = ? AND usuario_id = ? AND fecha = ? AND activa = 1',
            [$habitacionId, $usuarioId, $fecha]
        );
        return $fila !== null;
    }

    /**
     * Pone al día las preasignaciones de $fecha si es hoy (ver reconciliarPreasignaciones). Lo
     * llama la pantalla de Áreas comunes, que muestra quién tiene cada área hoy sin pasar por una
     * cola ni por el tablero.
     */
    public function ponerAlDiaPreasignaciones(string $fecha): void
    {
        if ($fecha === date('Y-m-d')) {
            $this->reconciliarPreasignaciones($fecha);
        }
    }

    /**
     * Pone al día las preasignaciones de HOY que llegaron al día con la pieza ya aprobada
     * (aprobada, con observación o automática) sin que nadie la haya trabajado mediante esa
     * asignación (sin fila en #__ejecuciones_checklist ligada a su id):
     *
     *  - Habitación de huésped: se autocancela. La pieza no necesitó la limpieza que se había
     *    planificado con anticipación (p. ej. nadie se alojó esa noche).
     *  - Área común: pasa a 'sucia' y la asignación sigue. Un área queda «Lista» (aprobada) entre
     *    un servicio y otro, así que preasignarla es un pedido firme de limpieza para ese día
     *    (decisión de Nicolás, 07/10/2026); asignarManual no la ensucia al preasignar porque la
     *    fecha todavía no llega. Antes se cancelaba como si no hiciera falta o, si la había
     *    aprobado el sistema, quedaba en la cola sin poder empezarse: de 31 preasignaciones de
     *    áreas entre el 07/09 y el 06/10/2026, solo una se limpió.
     *
     * La aprobación automática del cierre de día cuenta como cualquier otra (v6.17.1): hasta la
     * v6.11 el sync la convertía en 'aprobada' y este chequeo la tomaba de rebote; desde entonces
     * queda como está y la habitación seguía en la cola.
     *
     * Las habitaciones se retiran recién desde las HORA_RETIRO_PREASIGNACIONES (v7.5.1): antes de
     * esa hora todavía no se sabe si la pieza amaneció limpia. Toda pieza limpiada el día anterior
     * sigue aprobada hasta que Cloudbeds la marca sucia de madrugada, y el Inicio de supervisora y
     * el tablero se recargan solos cada minuto: una pantalla abierta a medianoche retiraba todo lo
     * planificado. El 11/10/2026 se retiraron así 132 de 155 preasignaciones a las 00:00 (y 109 el
     * 04/10, 127 el 10/10); el sync las pasó a sucia entre las 00:30 y la 01:30 y las supervisoras
     * tuvieron que reasignarlas a mano. Las áreas comunes no esperan: pasarlas a sucia a medianoche
     * no le quita nada a nadie.
     *
     * No toca asignaciones de hoy que SÍ se ejecutaron (tienen ejecución ligada, incluso la del
     * atajo «Marcar limpia»), así que un área ya limpiada hoy no se vuelve a ensuciar; tampoco las
     * de fechas futuras (ahí no se conoce el estado real todavía). Solo opera sobre $fecha = hoy;
     * los llamadores ya filtran por eso.
     */
    private function reconciliarPreasignaciones(string $fecha): void
    {
        $estados = Habitacion::ESTADOS_APROBADOS;
        $marcas = implode(', ', array_fill(0, count($estados), '?'));
        $soloAreas = ($this->horaActual ?? (int) date('G')) < self::HORA_RETIRO_PREASIGNACIONES
            ? ' AND h.es_espacio_comun = 1'
            : '';
        // v7.25: una tarjeta de noche no se retira en la mañana: su pieza se limpia en la tarde y recién
        // desde la hora de la tarde se sabe si de verdad no la necesitó (sigue aprobada, nadie la ocupó).
        if ($this->horaMinuto() < (new HoraTardeService())->hora()) {
            $soloAreas .= " AND (h.es_espacio_comun = 1 OR a.franja IS NULL OR a.franja <> 'noche')";
        }
        // v7.26: en una Día/Noche con dos tarjetas, la de noche no se retira nunca (su limpieza viene en la tarde,
        // y en la mañana la pieza puede estar aprobada por la limpieza de día), y desde que la pieza se barrió
        // tampoco la de día: si nadie la limpió en la mañana queda «No limpiada» y cuenta como asignada sin hacer.
        $paramsDos = [];
        if (self::tarjetaNocheDoble()) {
            // COALESCE: con franja o reversión NULL la condición quedaría NULL y sacaría filas que sí van.
            $soloAreas .= " AND NOT (h.es_nochero = 1 AND h.nochero_modo = ? AND (h.nochero_hasta IS NULL OR h.nochero_hasta >= ?)
                                 AND (COALESCE(a.franja, '') = ? OR COALESCE(h.nochero_ultima_reversion, '') = ?))";
            $paramsDos = [Habitacion::NOCHERO_DIA_NOCHE, $fecha, Asignacion::FRANJA_NOCHE, $fecha];
        }
        $huerfanas = Database::fetchAll(
            "SELECT a.id, a.usuario_id, a.habitacion_id, h.numero, h.es_espacio_comun
               FROM #__asignaciones a
               JOIN #__habitaciones h ON h.id = a.habitacion_id
              WHERE a.fecha = ?
                AND a.activa = 1
                AND h.estado IN ({$marcas})
                AND NOT EXISTS (SELECT 1 FROM #__ejecuciones_checklist ec WHERE ec.asignacion_id = a.id){$soloAreas}",
            [$fecha, ...$estados, ...$paramsDos]
        );
        foreach ($huerfanas as $fila) {
            $id = (int) $fila['id'];
            if ((int) $fila['es_espacio_comun'] === 1) {
                // Sin autor: lo hace la app al llegar el día. Las áreas no existen en Cloudbeds.
                try {
                    (new HabitacionService())->cambiarEstado((int) $fila['habitacion_id'], Habitacion::ESTADO_SUCIA, null, 'script');
                } catch (HabitacionException) {
                    // Otra carga de una cola o del tablero la activó en el mismo instante (sucia →
                    // sucia no es una transición válida): ya está hecho, y la página no debe caerse.
                    continue;
                }
                Logger::audit(null, 'asignacion.preasignacion_activada', 'asignacion', $id, [
                    'usuario_id' => (int) $fila['usuario_id'], 'fecha' => $fecha,
                    'motivo' => 'área común preasignada: pasa a sucia al llegar el día para que se pueda limpiar',
                ], 'script');
                continue;
            }
            Database::execute('UPDATE #__asignaciones SET activa = 0 WHERE id = ?', [$id]);
            Logger::audit(null, 'asignacion.autocancelada', 'asignacion', $id, [
                'usuario_id' => (int) $fila['usuario_id'], 'fecha' => $fecha,
                'motivo' => 'habitacion ya estaba limpia al llegar el día, sin trabajo real sobre esta asignación',
            ], 'script');
            $this->notificaciones->crear(
                (int) $fila['usuario_id'],
                'asignacion',
                'Habitación retirada de tu cola',
                "La habitación #{$fila['numero']} ya no está asignada a ti: no necesitó limpieza.",
                Url::a('/home')
            );
        }
    }

    // Avisa a Cloudbeds que la pieza quedó 'dirty' cuando la app la pasa a 'sucia' por su cuenta
    // (reasignación, desasignación a mitad de aseo). Sin esto, si Cloudbeds todavía la ve 'clean'
    // (huésped sin checkout real: stayover, nochero), el próximo sync entrante la fuerza de vuelta
    // a 'aprobada' y deshace el cambio — ver el mismo problema documentado en
    // CloudbedsSyncService::sincronizar(). Best-effort: nunca debe tumbar el flujo de asignación
    // por un fallo de Cloudbeds (igual que el resto de los avisos salientes de esta integración).
    /**
     * Devuelve la pieza a 'sucia' por el camino de todo cambio de estado (historial con autor,
     * transición validada). HabitacionService se crea acá y no en el constructor porque él ya
     * construye un AsignacionService por defecto: inyectarlo armaría un ciclo infinito.
     */
    private function resetearASucia(int $habitacionId, ?int $actorId): void
    {
        (new HabitacionService())->cambiarEstado($habitacionId, Habitacion::ESTADO_SUCIA, $actorId, 'ui');
    }

    private function avisarCloudbedsSucia(int $habitacionId): void
    {
        try {
            $fila = Database::fetchOne('SELECT * FROM #__habitaciones WHERE id = ?', [$habitacionId]);
            if ($fila === null) {
                return;
            }
            $habitacion = Habitacion::desdeFila($fila);
            if ($habitacion->cloudbedsRoomId === null) {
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

    // Scopeado por fecha: puede haber varias asignaciones activas de la misma habitación
    // en fechas distintas (planificación a futuro). Solo se apaga la de ESA fecha.
    /**
     * Reasignar o quitar una habitación EN PROGRESO le borra al trabajador lo que llevaba (su
     * ejecución queda huérfana y quien la reciba parte de cero). Por decisión de jefatura
     * (22/09/2026) queda reservado al permiso asignaciones.mover_en_progreso, que por defecto
     * solo tiene Admin; la supervisora ve la pieza bloqueada. El llamador pasa si quien actúa
     * tiene el permiso (los controllers lo leen del usuario de la sesión).
     *
     * Solo aplica a la asignación de HOY de una pieza que alguien tiene asignada: planificarla
     * para otra fecha no toca el aseo en curso, y una en_progreso sin asignación activa no es
     * trabajo de nadie que se pierda.
     */
    private function exigirPuedeMoverEnProgreso(int $habitacionId, string $fecha, bool $puedeMoverEnProgreso, ?string $soloVentana = null): void
    {
        if ($puedeMoverEnProgreso || $fecha !== date('Y-m-d')) {
            return;
        }
        $hab = Database::fetchOne('SELECT numero, estado, es_espacio_comun FROM #__habitaciones WHERE id = ?', [$habitacionId]);
        if ($hab === null || $hab['estado'] !== Habitacion::ESTADO_EN_PROGRESO) {
            return;
        }
        if ($soloVentana !== null) {
            // v7.26: con dos tarjetas, solo frena si la limpieza en curso es de la tarjeta de esa ventana (asignar
            // la de noche mientras la mañana limpia no le borra nada a nadie).
            $tarjeta = $this->activaDeVentana($habitacionId, $fecha, $soloVentana);
            if ($tarjeta === null || Database::fetchOne(
                "SELECT 1 FROM #__ejecuciones_checklist WHERE asignacion_id = ? AND estado = 'en_progreso'",
                [$tarjeta->id]
            ) === null) {
                return;
            }
        } elseif ($this->obtenerActivaDeHabitacion($habitacionId, $fecha) === null) {
            return;
        }
        $pieza = (bool) $hab['es_espacio_comun'] ? "El área {$hab['numero']}" : "La habitación {$hab['numero']}";
        throw new AsignacionException(
            'HABITACION_EN_PROGRESO',
            "{$pieza} está en progreso: solo un administrador puede reasignarla o quitarla.",
            403
        );
    }

    /** v7.26: con $soloVentana, solo la tarjeta de esa ventana (la otra de una pieza con dos tarjetas se queda). */
    private function desactivarAsignacionesActivas(int $habitacionId, string $fecha, ?string $soloVentana = null): void
    {
        if ($soloVentana !== null) {
            Database::execute(
                "UPDATE #__asignaciones SET activa = 0 WHERE habitacion_id = ? AND fecha = ? AND activa = 1
                    AND (CASE WHEN franja = 'noche' THEN 'noche' ELSE 'dia' END) = ?",
                [$habitacionId, $fecha, $soloVentana]
            );
            return;
        }
        Database::execute(
            'UPDATE #__asignaciones SET activa = 0 WHERE habitacion_id = ? AND fecha = ? AND activa = 1',
            [$habitacionId, $fecha]
        );
    }

    private function siguienteOrdenCola(int $usuarioId, string $fecha): int
    {
        $fila = Database::fetchOne(
            'SELECT COALESCE(MAX(orden_cola), 0) + 1 AS siguiente FROM #__asignaciones WHERE usuario_id = ? AND fecha = ? AND activa = 1',
            [$usuarioId, $fecha]
        );
        return (int) ($fila['siguiente'] ?? 1);
    }

    private function validarFecha(string $fecha): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
            throw new AsignacionException('FECHA_INVALIDA', 'La fecha debe tener formato YYYY-MM-DD.', 400);
        }
    }

    /** Normaliza y valida la franja (ventana de limpieza). NULL/'' = sin etiqueta. */
    private function validarFranja(?string $franja): ?string
    {
        if ($franja === null || $franja === '') {
            return null;
        }
        if (!in_array($franja, Asignacion::FRANJAS, true)) {
            throw new AsignacionException('FRANJA_INVALIDA', 'La franja debe ser mañana, tarde o noche.', 400);
        }
        return $franja;
    }
}
