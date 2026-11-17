<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Controllers;

use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Models\Auditoria;
use Atankalama\Limpieza\Services\AuditoriaException;
use Atankalama\Limpieza\Services\AuditoriaService;
use Atankalama\Limpieza\Services\ChecklistException;
use Atankalama\Limpieza\Services\CloudbedsClient;
use Atankalama\Limpieza\Services\CloudbedsSyncService;
use Atankalama\Limpieza\Services\HabitacionesPrueba;

final class AuditoriaController
{
    public function __construct(
        private ?AuditoriaService $svc = null,
    ) {
    }

    /**
     * Service con el cliente Cloudbeds real inyectado, para que al aprobar
     * (aprobado / aprobado_con_observacion) se empuje el estado Clean a Cloudbeds.
     * Sin esta inyección el push saliente nunca se dispara por HTTP. El flag
     * CLOUDBEDS_DRY_RUN hace segura esa escritura. Lazy, como CloudbedsController::servicio().
     */
    private function servicio(): AuditoriaService
    {
        return $this->svc ??= new AuditoriaService(
            cloudbeds: new CloudbedsSyncService(CloudbedsClient::desdeConfig()),
        );
    }

    public function bandeja(Request $request): Response
    {
        $hotel = $request->query['hotel'] ?? 'ambos';
        $hotel = is_string($hotel) ? $hotel : 'ambos';
        $pendientes = $this->servicio()->bandejaPendientes(
            $hotel,
            $request->usuario?->tienePermiso(HabitacionesPrueba::PERMISO_VER) ?? false,
        );
        return Response::ok(['pendientes' => $pendientes, 'total' => count($pendientes)]);
    }

    /**
     * PUT /api/auditoria/orden — reorden manual de la bandeja (arrastrar).
     * Gateado por auditoria.reordenar_bandeja en Kernel.php (PermissionCheck).
     */
    public function reordenarBandeja(Request $request): Response
    {
        if ($request->usuario === null) {
            return Response::error('NO_AUTENTICADO', 'No autenticado.', 401);
        }
        $orden = $request->input('orden', []);
        if (!is_array($orden) || $orden === []) {
            return Response::error('PARAMETROS_INVALIDOS', 'orden es requerido (array de ids).', 400);
        }
        $ordenIds = array_values(array_map('intval', $orden));
        $this->servicio()->reordenarBandeja($ordenIds, $request->usuario->id);
        return Response::ok(['ok' => true]);
    }

    public function emitirVeredicto(Request $request): Response
    {
        $habitacionId = $request->rutaInt('id');
        $veredicto = $request->inputString('veredicto');
        // v7.3 (gerencia, 10/10/2026): sin texto libre. El rechazo trae motivo_id (lista «rechazo») y la
        // observación son las casillas desmarcadas; un «comentario» de una pantalla vieja no se usa.
        $motivoId = $request->inputInt('motivo_id');
        $items = $request->input('items_desmarcados', []);

        if ($habitacionId === null || $veredicto === '' || $request->usuario === null) {
            return Response::error('PARAMETROS_INVALIDOS', 'habitacion_id, veredicto y usuario son requeridos.', 400);
        }

        $permisoRequerido = match ($veredicto) {
            Auditoria::VEREDICTO_APROBADO => 'auditoria.aprobar',
            Auditoria::VEREDICTO_APROBADO_CON_OBSERVACION => 'auditoria.aprobar_con_observacion',
            Auditoria::VEREDICTO_RECHAZADO => 'auditoria.rechazar',
            Auditoria::VEREDICTO_SIN_INSPECCION => 'auditoria.sin_inspeccion',
            default => null,
        };
        if ($permisoRequerido === null) {
            return Response::error('VEREDICTO_INVALIDO', "Veredicto inválido: {$veredicto}.", 400);
        }
        if (!$request->usuario->tienePermiso($permisoRequerido)) {
            return Response::error('PERMISO_INSUFICIENTE', "Falta permiso {$permisoRequerido}.", 403);
        }

        $itemsIds = is_array($items) ? array_values(array_map('intval', $items)) : [];
        // Desmarcar ítems en una observación exige su propio permiso, igual que en la pantalla
        // (en el rechazo los ítems fallidos son parte del veredicto). Antes solo lo revisaba el frontend.
        if ($veredicto === Auditoria::VEREDICTO_APROBADO_CON_OBSERVACION && $itemsIds !== []
            && !$request->usuario->tienePermiso('auditoria.editar_checklist_durante_auditoria')) {
            return Response::error('PERMISO_INSUFICIENTE', 'Falta permiso auditoria.editar_checklist_durante_auditoria.', 403);
        }

        if ($veredicto === Auditoria::VEREDICTO_RECHAZADO && $motivoId === null) {
            return Response::error('OPCION_REQUERIDA', 'Elige el motivo del rechazo. Si no ves la lista, recarga la página.', 400);
        }
        if ($veredicto === Auditoria::VEREDICTO_SIN_INSPECCION && $motivoId === null) {
            return Response::error('OPCION_REQUERIDA', 'Elige por qué no se pudo inspeccionar. Si no ves la lista, recarga la página.', 400);
        }
        $conMotivo = in_array($veredicto, [Auditoria::VEREDICTO_RECHAZADO, Auditoria::VEREDICTO_SIN_INSPECCION], true);

        // v7.28: toallas recuperadas (opcional). Recepción también inspecciona y no las anota: tiene su propio
        // permiso. Vacío = sin dato.
        $toallas = $request->inputInt('toallas_recuperadas');
        if ($toallas !== null && !$request->usuario->tienePermiso('toallas.registrar_recuperadas')) {
            return Response::error('PERMISO_INSUFICIENTE', 'Falta permiso toallas.registrar_recuperadas.', 403);
        }

        try {
            $auditoria = $this->servicio()->emitirVeredicto(
                $habitacionId,
                $request->usuario->id,
                $veredicto,
                null,
                $itemsIds,
                $conMotivo ? $motivoId : null,
                $toallas,
            );
        } catch (AuditoriaException | ChecklistException $e) {
            // ChecklistException: ítems desmarcados que no son del checklist (400 ITEMS_DESMARCADOS_INVALIDO).
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }

        return Response::ok(['auditoria' => $auditoria->toArray()], 201);
    }

    public function historial(Request $request): Response
    {
        $id = $request->rutaInt('id');
        if ($id === null) {
            return Response::error('ID_INVALIDO', 'auditoria_id inválido.', 400);
        }
        $auditoria = $this->servicio()->obtener($id);
        if ($auditoria === null) {
            return Response::error('AUDITORIA_NO_ENCONTRADA', 'Auditoría no encontrada.', 404);
        }
        return Response::ok(['auditoria' => $auditoria->toArray()]);
    }

    /**
     * POST /api/auditoria/{id}/iniciar — la pantalla de inspección avisa que el inspector
     * abrió la pieza. Marca el inicio para el KPI "tiempo por auditación". Idempotente y
     * silencioso: si la pieza no está pendiente no hace nada (responde 200 igual, para que
     * la pantalla nunca se rompa por esto).
     */
    public function iniciar(Request $request): Response
    {
        $habitacionId = $request->rutaInt('id');
        if ($habitacionId === null || $request->usuario === null) {
            return Response::error('PARAMETROS_INVALIDOS', 'habitacion_id y usuario son requeridos.', 400);
        }
        $registrado = $this->servicio()->registrarInicio($habitacionId);
        return Response::ok(['registrado' => $registrado]);
    }
}
