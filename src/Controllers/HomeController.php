<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Controllers;

use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Services\AsignacionService;
use Atankalama\Limpieza\Services\AuditoriaService;
use Atankalama\Limpieza\Services\HabitacionService;
use Atankalama\Limpieza\Services\HabitacionesPrueba;
use Atankalama\Limpieza\Services\HomeService;
use Atankalama\Limpieza\Services\HoraTardeService;
use Atankalama\Limpieza\Services\ToallasService;

final class HomeController
{
    public function __construct(
        private readonly HomeService $home = new HomeService(),
        private readonly AuditoriaService $auditorias = new AuditoriaService(),
    ) {
    }

    /**
     * GET /api/home/trabajador
     * Retorna la data necesaria para renderizar la home del trabajador.
     */
    public function trabajador(Request $request): Response
    {
        $usuario = $request->usuario;
        if ($usuario === null) {
            return Response::error('NO_AUTENTICADO', 'No autenticado.', 401);
        }

        $hoy = date('Y-m-d');
        // v7.28: el número rojo de «Pieza desocupada» solo viaja con habitaciones.ver_desocupada.
        $cola = $this->home->colaTrabajador($usuario->id, $hoy, $usuario->tienePermiso(HabitacionService::PERMISO_VER_DESOCUPADA));

        // Clasificar habitaciones por estado.
        //
        // Flujo "una habitación a la vez": el Inicio muestra solo la "actual"; la cola completa
        // se usa acá para el conteo del progreso. (La pestaña Habitaciones sí lista todo el día
        // desde la v6, pero el orden lo sigue imponiendo el candado de iniciarEjecucion.) Ver
        // docs/home-trabajador.md §6.2 y §7.
        $completadas = 0;
        $enProgreso = 0;
        $pendientes = 0;

        // v7.26 (dos tarjetas por pieza Día/Noche): una tarjeta de noche «programada» es trabajo que viene (cuenta
        // como pendiente, y si no hay otra, Inicio dice cuál y desde cuándo); una de día «No limpiada» ya no es suya.
        $proximaNoche = null;
        foreach ($cola as $item) {
            $estado = $item['estado'];

            if ($estado === AsignacionService::ESTADO_TARJETA_NO_LIMPIADA) {
                continue;
            }
            if ($estado === AsignacionService::ESTADO_TARJETA_PROGRAMADA) {
                $pendientes++;
                $proximaNoche ??= $item;
            } elseif ($estado === 'en_progreso') {
                $enProgreso++;
            } elseif ($estado === 'sucia' || $estado === 'rechazada') {
                $pendientes++;
            } else {
                // aprobada*, completada_pendiente_auditoria o cualquier otro estado
                $completadas++;
            }
        }

        // Misma regla que el candado de orden: primero la que tiene en curso.
        $actual = AsignacionService::elegirHabitacionActual($cola);
        $habitacionActual = $actual === null ? null : $this->formatearHabitacion($actual);
        // v7.30: toallas adicionales de la pieza (0 si no hay). Un área común no lleva.
        if ($habitacionActual !== null) {
            $toallas = (int) ($actual['es_espacio_comun'] ?? 0) === 1
                ? null
                : (new ToallasService())->adicionalesVigentesSeguro($habitacionActual['id']);
            $habitacionActual['toallas_adicionales'] = $toallas === null ? null : ($toallas[$habitacionActual['id']] ?? 0);
        }
        $nocheDisponible = (new AsignacionService())->nocheDisponible($hoy);

        $total = $completadas + $enProgreso + $pendientes;

        // Hotel actual (del primer item de la cola, o del perfil del usuario)
        if (!empty($cola)) {
            $hotelActual = [
                'codigo' => $cola[0]['hotel_codigo'],
                'nombre' => $this->nombreHotel($cola[0]['hotel_codigo']),
            ];
        } else {
            $hotelActual = [
                'codigo' => $usuario->hotelDefault,
                'nombre' => $this->nombreHotel($usuario->hotelDefault),
            ];
        }

        $avisoEnviado = $this->home->avisoDisponibilidadEnviado($usuario->id, $hoy);

        $primerNombre = explode(' ', $usuario->nombre)[0];

        return Response::ok([
            'usuario' => [
                'id' => $usuario->id,
                'nombre' => $usuario->nombre,
                'primer_nombre' => $primerNombre,
                'rut' => $usuario->rut,
            ],
            'hotel_actual' => $hotelActual,
            'progreso' => [
                'completadas' => $completadas,
                'en_progreso' => $enProgreso,
                'pendientes' => $pendientes,
                'total' => $total,
                'todas_completadas' => $total > 0 && $pendientes === 0 && $enProgreso === 0,
            ],
            'habitacion_actual' => $habitacionActual,
            // v7.26: la próxima limpieza de noche, si no hay nada que hacer ahora («Desde las HH:MM» o «cuando
            // termine la limpieza de la mañana»).
            'proxima_noche' => $proximaNoche === null ? null : [
                'numero' => $proximaNoche['numero'],
                'hotel_codigo' => $proximaNoche['hotel_codigo'],
                'cuando' => $nocheDisponible
                    ? 'Cuando termine la limpieza de la mañana'
                    : 'Desde las ' . (new HoraTardeService())->hora(),
            ],
            'tiene_asignaciones_hoy' => $total > 0,
            'aviso_disponibilidad_enviado_hoy' => $avisoEnviado,
            'puede_avisar_disponibilidad' => $usuario->tienePermiso('disponibilidad.notificar_supervisora'),
        ]);
    }

    /**
     * POST /api/disponibilidad/avisar
     * El trabajador avisa que está disponible.
     */
    public function avisarDisponibilidad(Request $request): Response
    {
        $usuario = $request->usuario;
        if ($usuario === null) {
            return Response::error('NO_AUTENTICADO', 'No autenticado.', 401);
        }

        $hoy = date('Y-m-d');

        $registrado = $this->home->registrarAvisoDisponibilidad($usuario->id, $hoy);
        if (!$registrado) {
            return Response::error('YA_AVISADO', 'Ya enviaste un aviso de disponibilidad hoy.', 409);
        }

        return Response::ok(['mensaje' => 'Aviso enviado a tu supervisora.']);
    }

    /**
     * GET /api/home/supervisora
     * Retorna progreso global y estado del equipo para la Home de Supervisora.
     */
    public function supervisora(Request $request): Response
    {
        $usuario = $request->usuario;
        if ($usuario === null) {
            return Response::error('NO_AUTENTICADO', 'No autenticado.', 401);
        }

        $hotelQuery = $request->query['hotel'] ?? 'ambos';
        $hotel = is_string($hotelQuery) && $hotelQuery !== '' ? $hotelQuery : 'ambos';

        $hoy = date('Y-m-d');
        $horaActual = date('H:i');

        $trabajadores = $this->home->trabajadoresEnTurno($hoy);
        // El estado predictivo «en riesgo» es solo para quien recibe esas alertas: la ruta se abre
        // con habitaciones.ver_todas, que también tiene Recepción. Ver docs/alertas-predictivas.md.
        $veRiesgo = $usuario->tienePermiso('alertas.recibir_predictivas');

        $equipo = [];
        $globalCompletadas = 0;
        $globalEnProgreso = 0;
        $globalPendientes = 0;
        $globalRechazadas = 0;
        $globalTotal = 0;

        // v7.5: la habitación de prueba no cuenta en el equipo de quien no la puede ver.
        $vePrueba = $usuario->tienePermiso(HabitacionesPrueba::PERMISO_VER);
        foreach ($trabajadores as $t) {
            $usuarioId = (int) $t['id'];
            $cola = HabitacionesPrueba::filtrar($this->home->colaTrabajador($usuarioId, $hoy), $vePrueba);

            $completadas = 0;
            $enProgreso = 0;
            $pendientes = 0;
            $rechazadas = 0;
            foreach ($cola as $item) {
                $estado = $item['estado'];
                if (in_array($estado, ['aprobada', 'aprobada_con_observacion', 'aprobada_automatica', 'completada_pendiente_auditoria'], true)) {
                    $completadas++;
                    continue;
                }
                if ($estado === 'rechazada') {
                    $rechazadas++;
                    $pendientes++;
                    continue;
                }
                if ($estado === 'en_progreso') {
                    $enProgreso++;
                    continue;
                }
                if ($estado === 'sucia') {
                    $pendientes++;
                }
            }
            // La misma "actual" que ve el trabajador en su Inicio.
            $habActual = AsignacionService::elegirHabitacionActual($cola);
            $total = count($cola);

            $hotelCodigo = $t['hotel_default'] ?? null;
            if (!empty($cola)) {
                $hotelCodigo = $cola[0]['hotel_codigo'];
            }

            if ($hotel !== 'ambos' && $hotelCodigo !== $hotel) {
                continue;
            }

            $estadoTrab = 'en_tiempo';
            $sinTrabajo = ($pendientes === 0 && $enProgreso === 0);
            if ($sinTrabajo) {
                $estadoTrab = 'disponible';
            }
            if ($veRiesgo && $this->home->trabajadorEnRiesgo($usuarioId, $hoy)) {
                $estadoTrab = 'en_riesgo';
            }

            $horaFin = (string) $t['hora_fin'];
            $tiempoRestante = max(0, $this->minutosEntre($horaActual, $horaFin));

            $equipo[] = [
                'usuario' => [
                    'id' => $usuarioId,
                    'nombre' => $t['nombre'],
                    'rut' => $t['rut'],
                ],
                'hotel_codigo' => $hotelCodigo,
                'estado' => $estadoTrab,
                'tiempo_restante_min' => $tiempoRestante,
                'hora_fin_turno' => $horaFin,
                'progreso' => [
                    'completadas' => $completadas,
                    'en_progreso' => $enProgreso,
                    'pendientes' => $pendientes,
                    'rechazadas' => $rechazadas,
                    'total' => $total,
                    'porcentaje' => $total === 0 ? 0 : (int) round($completadas * 100 / $total),
                ],
                'habitacion_actual' => $habActual === null ? null : [
                    'id' => (int) $habActual['habitacion_id'],
                    'numero' => $habActual['numero'],
                    'estado' => $habActual['estado'],
                    'tipo' => $habActual['tipo_nombre'],
                    'hotel_codigo' => $habActual['hotel_codigo'],
                ],
            ];

            $globalCompletadas += $completadas;
            $globalEnProgreso += $enProgreso;
            $globalPendientes += $pendientes;
            $globalRechazadas += $rechazadas;
            $globalTotal += $total;
        }

        $ordenEstado = ['en_riesgo' => 0, 'en_tiempo' => 1, 'disponible' => 2];
        usort($equipo, static function (array $a, array $b) use ($ordenEstado): int {
            $ea = $ordenEstado[$a['estado']];
            $eb = $ordenEstado[$b['estado']];
            if ($ea !== $eb) {
                return $ea - $eb;
            }
            if ($a['estado'] === 'disponible') {
                return strcmp((string) $a['usuario']['nombre'], (string) $b['usuario']['nombre']);
            }
            return $a['tiempo_restante_min'] - $b['tiempo_restante_min'];
        });

        $primerNombre = explode(' ', $usuario->nombre)[0];

        return Response::ok([
            'usuario' => [
                'id' => $usuario->id,
                'nombre' => $usuario->nombre,
                'primer_nombre' => $primerNombre,
                'rut' => $usuario->rut,
            ],
            'hotel_seleccionado' => $hotel,
            'progreso_global' => [
                'completadas' => $globalCompletadas,
                'en_progreso' => $globalEnProgreso,
                'pendientes' => $globalPendientes,
                'rechazadas' => $globalRechazadas,
                'total' => $globalTotal,
                'porcentaje' => $globalTotal === 0 ? 0 : (int) round($globalCompletadas * 100 / $globalTotal),
            ],
            'equipo' => $equipo,
            'total_trabajadores' => count($equipo),
            'permisos' => [
                'asignaciones_asignar_manual' => $usuario->tienePermiso('asignaciones.asignar_manual'),
                'asignaciones_mover_en_progreso' => $usuario->tienePermiso('asignaciones.mover_en_progreso'),
                'asignaciones_auto' => $usuario->tienePermiso('asignaciones.auto_asignar'),
                'alertas_recibir_predictivas' => $usuario->tienePermiso('alertas.recibir_predictivas'),
                'auditoria_ver_bandeja' => $usuario->tienePermiso('auditoria.ver_bandeja'),
                'tickets_ver_todos' => $usuario->tienePermiso('tickets.ver_todos'),
                'habitaciones_importar_inventario' => $usuario->tienePermiso('habitaciones.importar_inventario'),
                'cloudbeds_forzar_sincronizacion' => $usuario->tienePermiso('cloudbeds.forzar_sincronizacion'),
            ],
        ]);
    }

    /**
     * GET /api/home/recepcion
     * Retorna la bandeja de auditoría para Recepción (o cualquiera con auditoria.ver_bandeja).
     */
    public function recepcion(Request $request): Response
    {
        $usuario = $request->usuario;
        if ($usuario === null) {
            return Response::error('NO_AUTENTICADO', 'No autenticado.', 401);
        }

        $hotelQuery = $request->query['hotel'] ?? 'ambos';
        $hotel = is_string($hotelQuery) && $hotelQuery !== '' ? $hotelQuery : 'ambos';

        $pendientes = $this->auditorias->bandejaPendientes($hotel, $usuario->tienePermiso(HabitacionesPrueba::PERMISO_VER));

        $primerNombre = explode(' ', $usuario->nombre)[0];

        return Response::ok([
            'usuario' => [
                'id' => $usuario->id,
                'nombre' => $usuario->nombre,
                'primer_nombre' => $primerNombre,
                'rut' => $usuario->rut,
            ],
            'hotel_seleccionado' => $hotel,
            'habitaciones_pendientes' => $pendientes,
            'total_pendientes' => count($pendientes),
            'permisos' => [
                'auditoria_ver_bandeja' => $usuario->tienePermiso('auditoria.ver_bandeja'),
                'auditoria_aprobar' => $usuario->tienePermiso('auditoria.aprobar'),
                'auditoria_aprobar_con_observacion' => $usuario->tienePermiso('auditoria.aprobar_con_observacion'),
                'auditoria_rechazar' => $usuario->tienePermiso('auditoria.rechazar'),
                'auditoria_editar_checklist' => $usuario->tienePermiso('auditoria.editar_checklist_durante_auditoria'),
            ],
        ]);
    }

    /**
     * GET /api/home/admin
     * Dashboard ejecutivo del Administrador (item 47).
     * Spec: docs/home-admin.md
     */
    public function admin(Request $request): Response
    {
        $usuario = $request->usuario;
        if ($usuario === null) {
            return Response::error('NO_AUTENTICADO', 'No autenticado.', 401);
        }

        $hotelQuery = $request->query['hotel'] ?? 'ambos';
        $hotel = is_string($hotelQuery) && $hotelQuery !== '' ? $hotelQuery : 'ambos';

        $hoy = date('Y-m-d');

        $puedeAlertas = $usuario->tienePermiso('alertas.recibir_predictivas');
        $puedeKpis = $usuario->tienePermiso('kpis.ver_operativas');
        $puedeSistema = $usuario->tienePermiso('sistema.ver_salud');
        $puedeAjustes = $usuario->tienePermiso('ajustes.acceder');

        // Hoteles disponibles (para claves ambos / por hotel)
        $hotelesPorCodigo = $this->home->hotelesPorCodigo();

        // Alertas (mezcla técnicas + operativas P0-P1)
        $alertas = [];
        $alertasTotal = 0;
        if ($puedeAlertas) {
            [$alertas, $alertasTotal] = $this->home->alertasOperativasAdmin($hotel);
        }

        // Métricas operativas y KPIs por hotel
        $metricasPorHotel = [];
        $kpisPorHotel = [];
        foreach ($hotelesPorCodigo as $codigo => $info) {
            $metricasPorHotel[$codigo] = $this->home->metricasOperativasHotel((int) $info['id'], $hoy);
            $kpisPorHotel[$codigo] = $this->home->kpisHotel((int) $info['id'], $hoy, $metricasPorHotel[$codigo]);
        }
        $metricasConsolidado = $this->home->consolidarMetricas($metricasPorHotel);
        $kpisConsolidado = $this->home->consolidarKpis($kpisPorHotel, $metricasPorHotel);

        // Sistema (salud técnica)
        $sistema = null;
        if ($puedeSistema) {
            $sistema = [
                'cloudbeds' => $this->home->sistemaCloudbeds(),
                'errores_logs' => $this->home->sistemaErroresLogs($hoy),
                'esquema' => $this->home->sistemaEsquema(),
                'base_datos' => $this->home->sistemaBaseDatos(),
                'usuarios_activos' => $this->home->sistemaUsuariosActivos($usuario->id),
                'version_app' => $this->home->sistemaVersionApp(),
            ];
        }

        // Indicador global de estado del sistema (header)
        $indicadorEstado = $this->calcularIndicadorGlobal($sistema);

        $primerNombre = explode(' ', $usuario->nombre)[0];

        return Response::ok([
            'usuario' => [
                'id' => $usuario->id,
                'nombre' => $usuario->nombre,
                'primer_nombre' => $primerNombre,
                'rut' => $usuario->rut,
            ],
            'hotel_seleccionado' => $hotel,
            'hoteles' => array_values($hotelesPorCodigo),
            'indicador_estado_sistema' => $indicadorEstado,
            'alertas' => $alertas,
            'alertas_total' => $alertasTotal,
            'metricas_operativas' => [
                'por_hotel' => $metricasPorHotel,
                'consolidado' => $metricasConsolidado,
            ],
            'kpis' => [
                'por_hotel' => $kpisPorHotel,
                'consolidado' => $kpisConsolidado,
            ],
            'sistema' => $sistema,
            'permisos' => [
                'alertas_recibir_predictivas' => $puedeAlertas,
                'kpis_ver_operativas' => $puedeKpis,
                'sistema_ver_salud' => $puedeSistema,
                'ajustes_acceder' => $puedeAjustes,
                'asignaciones_asignar_manual' => $usuario->tienePermiso('asignaciones.asignar_manual'),
                'cloudbeds_forzar_sincronizacion' => $usuario->tienePermiso('cloudbeds.forzar_sincronizacion'),
            ],
            'timestamp_request' => date('c'),
        ]);
    }

    // -----------------------------------------------------------------------
    // Helpers de presentación (sin BD)
    // -----------------------------------------------------------------------

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function formatearHabitacion(array $item): array
    {
        $estado = $item['estado'];
        // Para el trabajador: sucia → pendiente, rechazada → pendiente (la ve como "hay que hacerla")
        $estadoDisplay = match ($estado) {
            'sucia', 'rechazada' => 'pendiente',
            'en_progreso' => 'en_progreso',
            'completada_pendiente_auditoria' => 'completada',
            'aprobada', 'aprobada_con_observacion', 'aprobada_automatica' => 'aprobada',
            default => $estado,
        };

        return [
            'id' => (int) $item['habitacion_id'],
            'numero' => $item['numero'],
            'tipo' => $item['tipo_nombre'],
            // v7.28: el nombre de la pieza en Cloudbeds; su última palabra es el código de camas (círculo rosado),
            // que antes solo veían Supervisora y Recepción.
            'cloudbeds_room_name' => $item['cloudbeds_room_name'] ?? null,
            // v7.28: Recepción avisó que el huésped ya dejó la pieza (número en rojo). Ver HabitacionService::anotarDesocupada().
            'desocupada' => (bool) ($item['desocupada'] ?? false),
            'desocupada_hora' => $item['desocupada_hora'] ?? null,
            'estado' => $estadoDisplay,
            // v7.30.1: la chapa del día («dia», «noche», «dia_noche»), solo para verla. null en un área común.
            'chapa' => $item['chapa'] ?? null,
            'hotel_codigo' => $item['hotel_codigo'],
            'franja' => $item['franja'] ?? null,  // ventana de la limpieza (día/noche), si aplica
            'toca_sabanas' => (bool) ($item['toca_sabanas'] ?? false),  // hoy toca cambio de sábanas: sigue (cada N noches), se va hoy o turnover (v7.7)
            // Recuadro de huéspedes de la tarjeta «Habitación actual», como lo mostraba
            // Flexkeeping: ocupación, cuántos hay (o salieron hoy), fechas y cuántos llegan hoy.
            // MariaDB devuelve los enteros como string: se castean acá.
            'ocupacion' => $item['cb_frontdesk_status'] ?? null,
            'fecha_llegada' => $item['cb_arrival_date'] ?? null,
            'fecha_salida' => $item['cb_departure_date'] ?? null,
            'huespedes' => isset($item['cb_huespedes']) ? (int) $item['cb_huespedes'] : null,
            'huespedes_llegan' => isset($item['cb_huespedes_llegan']) ? (int) $item['cb_huespedes_llegan'] : null,
            // v7.24: el aviso «huésped en la pieza» que la ficha mostraba antes de «Comenzar limpieza». Con el
            // toque único de Inicio la trabajadora ya no pasa por esa pantalla antes de empezar.
            'huesped_en_pieza' => isset($item['cb_ocupada']) && (int) $item['cb_ocupada'] === 1,
        ];
    }

    private function nombreHotel(?string $codigo): string
    {
        return match ($codigo) {
            'inn' => 'Atan INN',
            '1_sur' => 'Atankalama',
            default => 'Atankalama',
        };
    }

    private function minutosEntre(string $horaActual, string $horaObjetivo): int
    {
        $ahora = \DateTime::createFromFormat('H:i', substr($horaActual, 0, 5));
        $obj = \DateTime::createFromFormat('H:i', substr($horaObjetivo, 0, 5));
        if ($ahora === false || $obj === false) {
            return 0;
        }
        return (int) floor(($obj->getTimestamp() - $ahora->getTimestamp()) / 60);
    }

    /**
     * @param array<string, mixed>|null $sistema
     */
    private function calcularIndicadorGlobal(?array $sistema): string
    {
        if ($sistema === null) {
            return 'OK';
        }
        $estados = [
            $sistema['cloudbeds']['estado'] ?? 'OK',
            $sistema['base_datos']['estado'] ?? 'OK',
            // Un release cuyo SQL no se corrió deja la app fallando en silencio: pesa
            // igual que una caída de Cloudbeds en el indicador de la cabecera.
            $sistema['esquema']['estado'] ?? 'OK',
        ];
        $severidad = $sistema['errores_logs']['severidad'] ?? 'baja';
        if ($severidad === 'alta') {
            $estados[] = 'ERROR';
        } elseif ($severidad === 'media') {
            $estados[] = 'ALERTA';
        }
        if (in_array('ERROR', $estados, true) || in_array('CRITICO', $estados, true)) {
            return 'ERROR';
        }
        if (in_array('ALERTA', $estados, true)) {
            return 'ALERTA';
        }
        return 'OK';
    }
}
