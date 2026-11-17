<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;
use Atankalama\Limpieza\Core\Url;
use Atankalama\Limpieza\Models\Auditoria;
use Atankalama\Limpieza\Models\EjecucionChecklist;
use Atankalama\Limpieza\Models\AlertaActiva;
use Atankalama\Limpieza\Models\Habitacion;

final class AuditoriaService
{
    public function __construct(
        private readonly HabitacionService $habitaciones = new HabitacionService(),
        private readonly ChecklistService $checklist = new ChecklistService(),
        private readonly ?CloudbedsSyncService $cloudbeds = null,
        private readonly AlertasService $alertas = new AlertasService(),
        private readonly PushService $push = new PushService(),
        private readonly NotificacionesService $notificaciones = new NotificacionesService(),
        private readonly ListasOpcionesService $listas = new ListasOpcionesService(),
    ) {
    }

    /**
     * Emite un veredicto sobre la habitación pendiente de auditoría.
     * Inmutable: una habitación/ejecución no puede ser re-auditada (UNIQUE en auditorias.ejecucion_id).
     *
     * Desde la v7.3 (gerencia, 10/10/2026: sin cuadros de texto) la pantalla no manda comentario:
     *   - el rechazo trae $motivoId, una opción activa de la lista «rechazo»; el comentario guardado es
     *     su nombre, así lo siguen mostrando la re-limpieza, el aviso y el historial;
     *   - la observación son las casillas desmarcadas (al menos una) y el comentario se arma con ellas.
     * «No se pudo inspeccionar» (v7.11, 'sin_inspeccion') trae su motivo como el rechazo (lista
     * «sin_inspeccion»), no admite casillas y deja la pieza como el cierre automático (aprobada_automatica).
     * $comentario queda solo para llamadas internas (tests, scripts): si hay $motivoId, manda el motivo.
     *
     * @param list<int> $itemsDesmarcados
     */
    public function emitirVeredicto(
        int $habitacionId,
        int $auditorId,
        string $veredicto,
        ?string $comentario = null,
        array $itemsDesmarcados = [],
        ?int $motivoId = null,
        ?int $toallasRecuperadas = null,
    ): Auditoria {
        if (!in_array($veredicto, Auditoria::VEREDICTOS_VALIDOS, true)) {
            throw new AuditoriaException('VEREDICTO_INVALIDO', "Veredicto inválido: {$veredicto}.", 400);
        }
        if ($toallasRecuperadas !== null) {
            $this->validarToallasRecuperadas($habitacionId, $veredicto, $toallasRecuperadas);
        }

        // Un mismo ítem repetido (p.ej. [3, 3]) no es un error del auditor: se cuenta una vez.
        $itemsDesmarcados = array_values(array_unique($itemsDesmarcados));

        // Chequeo previo sin bloqueo, para validar antes de abrir la transacción. Se repite
        // adentro con bloqueo: otra auditora (o el cierre de día) pudo adelantarse entremedio.
        $this->ejecucionAuditable($habitacionId);

        $comentario = ($comentario !== null && trim($comentario) !== '') ? trim($comentario) : null;
        $motivoGuardado = null;
        // Veredictos que llevan motivo de una lista: el rechazo y «No se pudo inspeccionar» (v7.11).
        $listaMotivo = match ($veredicto) {
            Auditoria::VEREDICTO_RECHAZADO => 'rechazo',
            Auditoria::VEREDICTO_SIN_INSPECCION => ListasOpcionesService::SIN_INSPECCION,
            default => null,
        };
        if ($listaMotivo !== null) {
            if ($motivoId !== null) {
                try {
                    $opcion = $this->listas->opcionActiva($listaMotivo, $motivoId);
                } catch (ListasOpcionesException $e) {
                    throw new AuditoriaException($e->codigo, $e->getMessage(), $e->httpStatus);
                }
                $motivoGuardado = $opcion['id'];
                $comentario = $opcion['nombre'];
            } elseif ($comentario === null) {
                throw new AuditoriaException(
                    'OPCION_REQUERIDA',
                    $veredicto === Auditoria::VEREDICTO_RECHAZADO
                        ? 'Elige el motivo del rechazo.'
                        : 'Elige por qué no se pudo inspeccionar.',
                    400
                );
            }
        }
        if ($veredicto === Auditoria::VEREDICTO_APROBADO_CON_OBSERVACION && $itemsDesmarcados === []) {
            throw new AuditoriaException(
                'OBSERVACION_SIN_ITEMS',
                'Para aprobar con observación desmarca las casillas que encontraste mal.',
                400
            );
        }

        // Ítems desmarcados: los aceptan la observación (obligatorio ≥1 desde la v7.3: son la observación)
        // y el rechazo (obligatorio ≥1, definen qué se re-limpia). El aprobado limpio no admite ninguno.
        // Ver docs/creditos-rework.md.
        $admiteDesmarcados = in_array($veredicto, [
            Auditoria::VEREDICTO_APROBADO_CON_OBSERVACION,
            Auditoria::VEREDICTO_RECHAZADO,
        ], true);

        if (!$admiteDesmarcados && $itemsDesmarcados !== []) {
            throw new AuditoriaException(
                'ITEMS_DESMARCADOS_NO_APLICABLE',
                'Solo la observación y el rechazo aceptan items_desmarcados.',
                400
            );
        }
        if ($veredicto === Auditoria::VEREDICTO_RECHAZADO && $itemsDesmarcados === []) {
            throw new AuditoriaException(
                'ITEMS_FALLIDOS_REQUERIDOS',
                'El rechazo debe marcar al menos un ítem fallido (lo que hay que rehacer).',
                400
            );
        }
        $itemsJson = $itemsDesmarcados === [] ? null : json_encode($itemsDesmarcados);
        if ($veredicto === Auditoria::VEREDICTO_APROBADO_CON_OBSERVACION && $comentario === null) {
            $comentario = $this->textoObservacion($itemsDesmarcados);
        }

        $nuevoEstadoHab = match ($veredicto) {
            Auditoria::VEREDICTO_APROBADO => Habitacion::ESTADO_APROBADA,
            Auditoria::VEREDICTO_APROBADO_CON_OBSERVACION => Habitacion::ESTADO_APROBADA_CON_OBSERVACION,
            Auditoria::VEREDICTO_APROBADO_AUTOMATICO => Habitacion::ESTADO_APROBADA_AUTOMATICA,
            Auditoria::VEREDICTO_RECHAZADO => Habitacion::ESTADO_RECHAZADA,
            // Igual que el cierre automático (decisión de Nicolás, 25/10/2026): Clean en Cloudbeds, sale de la
            // bandeja y cuenta como aprobada para la trabajadora y como no inspeccionada para la sección.
            Auditoria::VEREDICTO_SIN_INSPECCION => Habitacion::ESTADO_APROBADA_AUTOMATICA,
        };
        $origenCambio = $veredicto === Auditoria::VEREDICTO_APROBADO_AUTOMATICO ? 'cron' : 'ui';

        // Todo lo que escribe en la BD va junto: antes, dos veredictos casi simultáneos (dos
        // auditoras, o una auditora y el cierre de día) pasaban ambos el chequeo, el segundo
        // desmarcaba ítems sobre la ejecución que el primero ya había aprobado y recién después
        // chocaba con el UNIQUE. Ahora el INSERT va antes de desmarcar y el choque deshace todo.
        // La escritura a Cloudbeds queda afuera: es una llamada de red y no debe retener el lock.
        [$auditoriaId, $ejecucion] = Database::transactionImmediate(function () use (
            $habitacionId, $auditorId, $veredicto, $comentario, $itemsDesmarcados, $admiteDesmarcados,
            $itemsJson, $nuevoEstadoHab, $origenCambio, $motivoGuardado, $toallasRecuperadas
        ): array {
            $ejecucion = $this->ejecucionAuditable($habitacionId, Database::forUpdate());

            try {
                Database::execute(
                    'INSERT INTO #__auditorias (ejecucion_id, habitacion_id, auditor_id, veredicto, comentario, items_desmarcados_json, motivo_id, toallas_recuperadas) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$ejecucion->id, $habitacionId, $auditorId, $veredicto, $comentario, $itemsJson, $motivoGuardado, $toallasRecuperadas]
                );
            } catch (\PDOException $e) {
                // 23000 = el UNIQUE de auditorias.ejecucion_id: otra auditoría ganó la carrera.
                if ((string) $e->getCode() === '23000') {
                    throw new AuditoriaException('AUDITORIA_YA_EXISTE', 'Esta habitación ya fue auditada.', 409);
                }
                throw $e;
            }
            $auditoriaId = Database::lastInsertId();

            // Desde la v7.3 la observación y el rechazo traen siempre al menos una casilla (validado arriba).
            if ($admiteDesmarcados) {
                // v7.27: los ids negativos son extras de un área (ver ExtrasAreasService).
                $positivos = array_values(array_filter($itemsDesmarcados, static fn(int $i): bool => $i > 0));
                $extras = array_values(array_map('abs', array_filter($itemsDesmarcados, static fn(int $i): bool => $i < 0)));
                $this->checklist->desmarcarPorAuditor($ejecucion->id, $positivos, $ejecucion->templateId);
                (new ExtrasAreasService())->desmarcarPorAuditor($ejecucion->id, $extras);
            }

            Database::execute(
                "UPDATE #__ejecuciones_checklist SET estado = 'auditada' WHERE id = ?",
                [$ejecucion->id]
            );
            // El orden manual de la bandeja es de ESTA vuelta: si no se limpia, la pieza que se
            // arrastró al primer lugar el lunes vuelve arriba el jueves, por sobre nocheros y
            // «se va hoy», y con el tiempo la prioridad automática deja de funcionar.
            Database::execute('UPDATE #__habitaciones SET auditoria_orden = NULL WHERE id = ?', [$habitacionId]);

            $this->habitaciones->cambiarEstado($habitacionId, $nuevoEstadoHab, $auditorId, $origenCambio);

            // v7.28: si esta limpieza hizo un cambio de sábanas manual, la re-limpieza lo vuelve a traer.
            if ($veredicto === Auditoria::VEREDICTO_RECHAZADO) {
                SabanasPiezaService::reabrirManualTrasRechazo($habitacionId, $ejecucion->id);
            }

            return [$auditoriaId, $ejecucion];
        });

        if (in_array($veredicto, [
            Auditoria::VEREDICTO_APROBADO,
            Auditoria::VEREDICTO_APROBADO_CON_OBSERVACION,
            Auditoria::VEREDICTO_APROBADO_AUTOMATICO,
            Auditoria::VEREDICTO_SIN_INSPECCION,
        ], true)) {
            if ($this->cloudbeds !== null) {
                try {
                    $habActualizada = $this->habitaciones->obtener($habitacionId);
                    if ($habActualizada !== null) {
                        $this->cloudbeds->escribirEstadoClean($habActualizada);
                    }
                } catch (\Throwable $e) {
                    Logger::error('auditoria', 'error sincronizando Clean a Cloudbeds', [
                        'habitacion_id' => $habitacionId,
                        'mensaje' => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($veredicto === Auditoria::VEREDICTO_RECHAZADO) {
            $this->crearAlertaRechazo($habitacionId, $ejecucion->usuarioId, $comentario);
        }

        Logger::audit($auditorId, 'auditoria.emitir_veredicto', 'auditoria', $auditoriaId, [
            'habitacion_id' => $habitacionId,
            'veredicto' => $veredicto,
            'items_desmarcados' => $itemsDesmarcados,
            'toallas_recuperadas' => $toallasRecuperadas,
        ]);

        return Auditoria::desdeFila(Database::fetchOne('SELECT * FROM #__auditorias WHERE id = ?', [$auditoriaId]));
    }

    /**
     * v7.28: las toallas recuperadas (opcionales) van de 0 a 50 y solo en una inspección de verdad de una pieza de
     * huésped: aprobado, aprobado con observación o rechazado. En «No se pudo inspeccionar» no se entró a la pieza,
     * el cierre automático no lo hace una persona y un área común no tiene toallas de huésped.
     */
    private function validarToallasRecuperadas(int $habitacionId, string $veredicto, int $toallas): void
    {
        if (!in_array($veredicto, [
            Auditoria::VEREDICTO_APROBADO,
            Auditoria::VEREDICTO_APROBADO_CON_OBSERVACION,
            Auditoria::VEREDICTO_RECHAZADO,
        ], true)) {
            throw new AuditoriaException('TOALLAS_NO_APLICA', 'Las toallas recuperadas se anotan solo al aprobar o rechazar la pieza.', 400);
        }
        if ($toallas < 0 || $toallas > RevisionEntregaService::MAX_TOALLAS) {
            throw new AuditoriaException('TOALLAS_INVALIDAS', 'La cantidad de toallas va de 0 a ' . RevisionEntregaService::MAX_TOALLAS . '.', 400);
        }
        $habitacion = $this->habitaciones->obtener($habitacionId);
        if ($habitacion !== null && $habitacion->esEspacioComun) {
            throw new AuditoriaException('TOALLAS_NO_APLICA', 'Un área común no lleva toallas recuperadas.', 400);
        }
    }

    /**
     * Comentario de una observación (v7.3): las casillas desmarcadas en el orden del checklist,
     * «Observado: Espejo · Basurero». Lo leen el historial de la ficha y el Excel del historial.
     * Un id ajeno al checklist no aparece acá: lo rechaza después desmarcarPorAuditor().
     *
     * @param list<int> $itemsIds
     */
    private function textoObservacion(array $itemsIds): string
    {
        // v7.27: los ids negativos son extras de un área, que van después de los ítems.
        $positivos = array_values(array_filter($itemsIds, static fn(int $i): bool => $i > 0));
        $extras = array_values(array_map('abs', array_filter($itemsIds, static fn(int $i): bool => $i < 0)));
        $nombres = [];
        if ($positivos !== []) {
            $marcas = implode(', ', array_fill(0, count($positivos), '?'));
            $nombres = array_column(Database::fetchAll(
                "SELECT descripcion FROM #__items_checklist WHERE id IN ({$marcas}) ORDER BY orden, id",
                $positivos
            ), 'descripcion');
        }
        if ($extras !== []) {
            $nombres = array_merge($nombres, (new ExtrasAreasService())->nombres($extras));
        }
        return 'Observado: ' . ($nombres === [] ? 'casillas del checklist' : implode(' · ', array_map('strval', $nombres)));
    }

    /**
     * La ejecución que un veredicto cerraría: la última 'completada' de una pieza pendiente de
     * auditoría y sin auditoría previa. $bloqueo = Database::forUpdate() dentro de la transacción.
     */
    private function ejecucionAuditable(int $habitacionId, string $bloqueo = ''): EjecucionChecklist
    {
        $estado = Database::fetchColumn('SELECT estado FROM #__habitaciones WHERE id = ?' . $bloqueo, [$habitacionId]);
        if ($estado === false) {
            throw new AuditoriaException('HABITACION_NO_ENCONTRADA', 'Habitación no encontrada.', 404);
        }
        if ($estado !== Habitacion::ESTADO_COMPLETADA_PENDIENTE_AUDITORIA) {
            throw new AuditoriaException(
                'HABITACION_NO_PENDIENTE',
                'La habitación no está pendiente de auditoría.',
                409
            );
        }

        $ejecFila = Database::fetchOne(
            "SELECT * FROM #__ejecuciones_checklist
              WHERE habitacion_id = ? AND estado = 'completada'
              ORDER BY id DESC LIMIT 1" . $bloqueo,
            [$habitacionId]
        );
        if ($ejecFila === null) {
            throw new AuditoriaException(
                'EJECUCION_NO_COMPLETADA',
                'No hay ejecución completada para auditar.',
                409
            );
        }
        $ejecucion = EjecucionChecklist::desdeFila($ejecFila);

        $existente = Database::fetchOne('SELECT id FROM #__auditorias WHERE ejecucion_id = ?', [$ejecucion->id]);
        if ($existente !== null) {
            throw new AuditoriaException('AUDITORIA_YA_EXISTE', 'Esta habitación ya fue auditada.', 409);
        }

        return $ejecucion;
    }

    public function obtener(int $id): ?Auditoria
    {
        $fila = Database::fetchOne('SELECT * FROM #__auditorias WHERE id = ?', [$id]);
        return $fila === null ? null : Auditoria::desdeFila($fila);
    }

    public function obtenerDeHabitacion(int $habitacionId): ?Auditoria
    {
        $fila = Database::fetchOne(
            'SELECT * FROM #__auditorias WHERE habitacion_id = ? ORDER BY id DESC LIMIT 1',
            [$habitacionId]
        );
        return $fila === null ? null : Auditoria::desdeFila($fila);
    }

    /**
     * Auditoría de una ejecución puntual (UNIQUE ejecucion_id → a lo sumo una).
     * Necesario para no confundir la auditoría de una ejecución vieja con una re-limpieza
     * pendiente: una habitación rechazada y re-limpiada tiene una ejecución nueva sin auditar.
     */
    public function obtenerDeEjecucion(int $ejecucionId): ?Auditoria
    {
        $fila = Database::fetchOne(
            'SELECT * FROM #__auditorias WHERE ejecucion_id = ? LIMIT 1',
            [$ejecucionId]
        );
        return $fila === null ? null : Auditoria::desdeFila($fila);
    }

    /**
     * Registra el instante en que un inspector ABRE una habitación pendiente para revisarla
     * (KPI "tiempo por auditación", docs/kpis-sueldos.md S1.2): duración = auditorias.created_at
     * − este valor. Se SOBREESCRIBE en cada apertura: si la supervisora entra, se distrae y
     * vuelve a entrar, lo que se mide es la sesión real de revisión, no la primera mirada.
     * No-op (false) si la pieza no tiene una ejecución completada esperando veredicto.
     */
    public function registrarInicio(int $habitacionId): bool
    {
        $ejec = Database::fetchOne(
            "SELECT id FROM #__ejecuciones_checklist
              WHERE habitacion_id = ? AND estado = 'completada'
              ORDER BY id DESC LIMIT 1",
            [$habitacionId]
        );
        if ($ejec === null) {
            return false;
        }
        Database::execute(
            'UPDATE #__ejecuciones_checklist SET auditoria_iniciada_at = ? WHERE id = ?',
            [Database::now(), (int) $ejec['id']]
        );
        return true;
    }

    /**
     * Prioridad de la bandeja: nochero primero, luego "se va hoy" (checkout,
     * cb_frontdesk_status ya sincronizado de Cloudbeds — mismo dato que usa el badge
     * "Se va hoy" de habitaciones.php). Si la supervisora arrastró manualmente (ver
     * reordenarBandeja()), auditoria_orden manda por sobre esa regla automática; las
     * piezas nunca tocadas a mano (auditoria_orden NULL) caen después, ordenadas entre
     * sí por la regla automática. Ver docs/auditoria.md.
     *
     * Incluye áreas comunes: desde v6.2 también pasan por inspección (ver
     * docs/areas-comunes.md). Una fila por pieza: se une solo la ejecución completada MÁS
     * RECIENTE (el mismo criterio de emitirVeredicto() y del detalle). Las áreas arrastran
     * ejecuciones 'completada' de cuando se cerraban solas, y unirlas todas duplicaba la
     * pieza en la bandeja, en el home de Recepción y en el cierre de día de las 23:55.
     *
     * @return list<array<string, mixed>>
     */
    public function bandejaPendientes(?string $hotelCodigo = null, bool $incluirPrueba = false): array
    {
        $sql = "SELECT h.id, h.numero, h.piso, h.es_espacio_comun, h.estado, h.es_nochero, h.nochero_modo, h.nochero_hasta, h.auditoria_orden,
                       (h.cb_frontdesk_status = 'check-out') AS se_va_hoy,
                       h.cb_frontdesk_status, h.cloudbeds_room_name, h.cb_huespedes, h.cb_huespedes_llegan,
                       ho.codigo AS hotel_codigo, th.nombre AS tipo_nombre,
                       ec.id AS ejecucion_id, ec.usuario_id AS trabajador_id
                  FROM #__habitaciones h
                  JOIN #__hoteles ho ON ho.id = h.hotel_id
                  JOIN #__tipos_habitacion th ON th.id = h.tipo_habitacion_id
             LEFT JOIN #__ejecuciones_checklist ec
                    ON ec.id = (SELECT MAX(ec2.id) FROM #__ejecuciones_checklist ec2
                                 WHERE ec2.habitacion_id = h.id AND ec2.estado = 'completada')
                 WHERE h.estado = 'completada_pendiente_auditoria'
                   AND h.activa = 1";
        // v7.5: la habitación de prueba solo sale a quien tiene habitaciones.ver_prueba (y al cierre).
        if (!$incluirPrueba) {
            $sql .= ' AND ' . HabitacionesPrueba::sqlSinPrueba();
        }
        $params = [];
        if ($hotelCodigo !== null && $hotelCodigo !== 'ambos') {
            $sql .= ' AND ho.codigo = ?';
            $params[] = $hotelCodigo;
        }
        $sql .= ' ORDER BY (h.auditoria_orden IS NULL) ASC, h.auditoria_orden ASC,
                            h.es_nochero DESC, se_va_hoy DESC, ho.codigo, h.numero';
        $filas = Database::fetchAll($sql, $params);
        // Cast explícito: MariaDB devuelve TINYINT/expresiones booleanas como string
        // ("0"/"1"), truthy en JS. Mismo patrón ya aplicado esta sesión en
        // AsignacionService/HabitacionService para el mismo problema.
        foreach ($filas as &$fila) {
            // v7.23: la chapa vigente hoy («dia», «noche» o «dia_noche»); las áreas comunes no llevan.
            $fila['chapa'] = ((int) ($fila['es_espacio_comun'] ?? 0)) === 1 ? null : HabitacionService::chapaDeFila($fila, date('Y-m-d'));
            $fila['es_nochero'] = ((int) ($fila['es_nochero'] ?? 0)) === 1;
            $fila['es_espacio_comun'] = ((int) ($fila['es_espacio_comun'] ?? 0)) === 1;
            $fila['se_va_hoy'] = ((int) ($fila['se_va_hoy'] ?? 0)) === 1;
            $fila['piso'] = $fila['piso'] !== null ? (int) $fila['piso'] : null;
            $fila['auditoria_orden'] = $fila['auditoria_orden'] !== null ? (int) $fila['auditoria_orden'] : null;
            $fila['cb_huespedes'] = $fila['cb_huespedes'] !== null ? (int) $fila['cb_huespedes'] : null;
            $fila['cb_huespedes_llegan'] = $fila['cb_huespedes_llegan'] !== null ? (int) $fila['cb_huespedes_llegan'] : null;
        }
        unset($fila);
        return $filas;
    }

    /**
     * Reorden manual de la bandeja (arrastrar en /auditoria): recibe el snapshot
     * COMPLETO de ids pendientes en el nuevo orden (mismo patrón que
     * AsignacionService::reordenarCola()) y persiste una posición explícita por
     * habitación. Desde ahí, esa posición manda por sobre nochero/se-va-hoy — ver
     * el ORDER BY de bandejaPendientes().
     *
     * @param list<int> $ordenHabitaciones
     */
    public function reordenarBandeja(array $ordenHabitaciones, ?int $actorId = null): void
    {
        foreach ($ordenHabitaciones as $idx => $habitacionId) {
            Database::execute(
                'UPDATE #__habitaciones SET auditoria_orden = ? WHERE id = ?',
                [$idx + 1, (int) $habitacionId]
            );
        }
        Logger::audit($actorId, 'auditoria.reordenar_bandeja', 'habitacion', null, [
            'orden' => $ordenHabitaciones,
        ]);
    }

    private function crearAlertaRechazo(int $habitacionId, int $trabajadorId, ?string $comentario): void
    {
        $habFila = Database::fetchOne(
            'SELECT h.numero, h.hotel_id, ho.codigo as hotel_codigo FROM #__habitaciones h JOIN #__hoteles ho ON ho.id=h.hotel_id WHERE h.id = ?',
            [$habitacionId]
        );
        $numero      = $habFila['numero'] ?? '?';
        $hotelCodigo = $habFila['hotel_codigo'] ?? '';

        // El trabajador asignado se entera acá — antes solo se avisaba a supervisoras.
        // Reabrir la pieza es tarea suya: iniciarEjecucion() ya acepta ESTADO_RECHAZADA
        // igual que 'sucia' (ver habitacion-detalle.php). El comentario del auditor viaja
        // en el cuerpo para que sepa qué corregir sin depender de habitaciones.ver_historial
        // (permiso que Trabajador no tiene).
        $this->notificaciones->crear(
            $trabajadorId,
            'habitacion_rechazada',
            "Habitación {$numero} rechazada",
            $comentario ?? 'Revisa qué falta y vuelve a cerrarla.',
            Url::a("/habitaciones/{$habitacionId}")
        );

        // v7.5: la habitación de prueba no levanta alerta ni avisa a las supervisoras (a quien la
        // limpió sí: solo se le asigna a quien tiene habitaciones.ver_prueba).
        if (HabitacionesPrueba::esPrueba($habitacionId)) {
            return;
        }

        $this->alertas->levantar(
            AlertaActiva::TIPO_HABITACION_RECHAZADA,
            "Habitación {$numero} rechazada",
            $comentario ?? 'Revisar y reasignar.',
            ['habitacion_id' => $habitacionId, 'trabajador_id' => $trabajadorId],
            isset($habFila['hotel_id']) ? (int) $habFila['hotel_id'] : null,
            "habitacion:{$habitacionId}",
        );

        // Push a todas las supervisoras con permiso alertas.recibir_predictivas
        $supervisoraIds = array_column(
            Database::fetchAll(
                "SELECT DISTINCT u.id FROM #__usuarios u
                 JOIN #__usuarios_roles ur ON ur.usuario_id = u.id
                 JOIN #__roles r ON r.id = ur.rol_id
                 JOIN #__rol_permisos rp ON rp.rol_id = r.id
                 JOIN #__permisos p ON p.codigo = rp.permiso_codigo
                 WHERE p.codigo = 'alertas.recibir_predictivas' AND u.activo = 1"
            ),
            'id'
        );
        if (!empty($supervisoraIds)) {
            $this->push->notificarRechazo(array_map('intval', $supervisoraIds), (string) $numero, $hotelCodigo);
        }
    }
}
