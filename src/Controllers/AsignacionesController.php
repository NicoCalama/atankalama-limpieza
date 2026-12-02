<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Controllers;

use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Services\AsignacionException;
use Atankalama\Limpieza\Services\AsignacionService;
use Atankalama\Limpieza\Services\HabitacionService;
use Atankalama\Limpieza\Services\HabitacionesPrueba;
use Atankalama\Limpieza\Services\ListasOpcionesException;
use Atankalama\Limpieza\Services\ListasOpcionesService;
use Atankalama\Limpieza\Services\ReportesService;
use Atankalama\Limpieza\Services\ToallasService;

final class AsignacionesController
{
    public function __construct(
        private readonly AsignacionService $svc = new AsignacionService(),
    ) {
    }

    public function crear(Request $request): Response
    {
        $habitacionIds = $request->input('habitacion_ids');
        $usuarioId = $request->inputInt('usuario_id');
        $fecha = $request->inputString('fecha');
        // Franja opcional (mañana/tarde/noche): distingue la limpieza de día vs noche cuando una
        // pieza se limpia varias veces el mismo día. Ver docs/limpiezas-multiples-dia.md
        $franja = $request->inputString('franja', '');
        $franja = $franja !== '' ? $franja : null;

        if (!is_array($habitacionIds) || $habitacionIds === [] || $usuarioId === null || $fecha === '') {
            return Response::error('PARAMETROS_INVALIDOS', 'habitacion_ids, usuario_id y fecha son requeridos.', 400);
        }
        if ($this->esDiaPasado($fecha)) {
            return $this->diaCerrado();
        }
        $ids = array_values(array_map('intval', $habitacionIds));

        try {
            $creadas = $this->svc->asignarMultiple(
                $ids, $usuarioId, $fecha, $request->usuario?->id, $franja,
                puedeMoverEnProgreso: $this->puedeMoverEnProgreso($request),
            );
        } catch (AsignacionException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }

        return Response::ok([
            'asignaciones' => array_map(fn($a) => $a->toArray(), $creadas),
            'total' => count($creadas),
        ], 201);
    }

    public function auto(Request $request): Response
    {
        $hotel = $request->inputString('hotel', 'ambos');
        $fecha = $request->inputString('fecha');
        if ($fecha === '') {
            return Response::error('PARAMETROS_INVALIDOS', 'fecha es requerida (YYYY-MM-DD).', 400);
        }
        if ($this->esDiaPasado($fecha)) {
            return $this->diaCerrado();
        }

        try {
            $resultado = $this->svc->autoAsignar($hotel, $fecha);
        } catch (AsignacionException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }

        return Response::ok([
            'asignaciones' => array_map(fn($a) => $a->toArray(), $resultado['asignaciones']),
            'habitaciones' => $resultado['habitaciones'],
            'trabajadores' => $resultado['trabajadores'],
        ], 201);
    }

    public function reasignar(Request $request): Response
    {
        $habitacionId = $request->inputInt('habitacion_id');
        $usuarioId = $request->inputInt('usuario_id');
        $fecha = $request->inputString('fecha');
        // v7.3 (gerencia, 10/10/2026): el motivo es obligatorio y se elige de la lista «reasignar»
        // (Ajustes → Checklists y listas), también al arrastrar en el tablero. Ya no hay texto libre.
        $opcionId = $request->inputInt('opcion_id');

        if ($habitacionId === null || $usuarioId === null || $fecha === '') {
            return Response::error('PARAMETROS_INVALIDOS', 'habitacion_id, usuario_id y fecha son requeridos.', 400);
        }
        if ($this->esDiaPasado($fecha)) {
            return $this->diaCerrado();
        }
        if ($opcionId === null) {
            return Response::error('OPCION_REQUERIDA', 'Elige por qué la cambias de persona. Si no ves la lista, recarga la página.', 400);
        }
        try {
            $motivo = (new ListasOpcionesService())->opcionActiva('reasignar', $opcionId)['nombre'];
        } catch (ListasOpcionesException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }

        try {
            $a = $this->svc->reasignar(
                $habitacionId, $usuarioId, $fecha, $motivo, $request->usuario?->id,
                puedeMoverEnProgreso: $this->puedeMoverEnProgreso($request),
                opcionId: $opcionId,
                // v7.26: la tarjeta que se mueve, en una pieza con dos (día y noche). Opcional.
                asignacionId: $request->inputInt('asignacion_id'),
            );
        } catch (AsignacionException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok(['asignacion' => $a->toArray()], 201);
    }

    /**
     * POST /api/asignaciones/reasignar-lote {asignacion_ids, usuario_id, fecha, opcion_id, en_progreso_ids?}
     * v7.30 «Reasignación masiva»: mueve varias tarjetas a otra persona con un solo motivo. Se valida todo antes de
     * mover: si una no se puede, no se mueve ninguna. Ver AsignacionService::reasignarLote().
     */
    public function reasignarLote(Request $request): Response
    {
        $asignacionIds = $request->input('asignacion_ids');
        $enProgreso = $request->input('en_progreso_ids');
        $usuarioId = $request->inputInt('usuario_id');
        $fecha = $request->inputString('fecha');
        $opcionId = $request->inputInt('opcion_id');

        if (!is_array($asignacionIds) || $asignacionIds === [] || $usuarioId === null || $fecha === '') {
            return Response::error('PARAMETROS_INVALIDOS', 'asignacion_ids, usuario_id y fecha son requeridos.', 400);
        }
        if ($this->esDiaPasado($fecha)) {
            return $this->diaCerrado();
        }
        if ($opcionId === null) {
            return Response::error('OPCION_REQUERIDA', 'Elige por qué las cambias de persona.', 400);
        }
        try {
            $motivo = (new ListasOpcionesService())->opcionActiva('reasignar', $opcionId)['nombre'];
            $movidas = $this->svc->reasignarLote(
                array_values(array_map('intval', $asignacionIds)), $usuarioId, $fecha, $motivo, $opcionId,
                $request->usuario?->id,
                puedeMoverEnProgreso: $this->puedeMoverEnProgreso($request),
                enProgresoIds: array_map('intval', is_array($enProgreso) ? array_values($enProgreso) : []),
            );
        } catch (ListasOpcionesException | AsignacionException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok([
            'asignaciones' => array_map(static fn($a) => $a->toArray(), $movidas),
            'total' => count($movidas),
        ], 201);
    }

    public function desasignar(Request $request): Response
    {
        $habitacionId = $request->inputInt('habitacion_id');
        $fecha = $request->inputString('fecha');

        if ($habitacionId === null || $fecha === '') {
            return Response::error('PARAMETROS_INVALIDOS', 'habitacion_id y fecha son requeridos.', 400);
        }
        if ($this->esDiaPasado($fecha)) {
            return $this->diaCerrado();
        }

        try {
            $this->svc->desasignar(
                $habitacionId, $fecha, $request->usuario?->id,
                puedeMoverEnProgreso: $this->puedeMoverEnProgreso($request),
                // v7.26: la tarjeta que se quita, en una pieza con dos (día y noche). Opcional.
                asignacionId: $request->inputInt('asignacion_id'),
            );
        } catch (AsignacionException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok(['mensaje' => 'Habitación desasignada.']);
    }

    public function reordenar(Request $request): Response
    {
        $usuarioId = $request->inputInt('usuario_id');
        $fecha = $request->inputString('fecha');
        $orden = $request->input('orden');

        if ($usuarioId === null || $fecha === '' || !is_array($orden)) {
            return Response::error('PARAMETROS_INVALIDOS', 'usuario_id, fecha y orden son requeridos.', 400);
        }
        if ($this->esDiaPasado($fecha)) {
            return $this->diaCerrado();
        }

        try {
            $this->svc->reordenarCola($usuarioId, $fecha, array_values(array_map('intval', $orden)), $request->usuario?->id);
        } catch (AsignacionException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok(['ok' => true]);
    }

    public function colaTrabajador(Request $request): Response
    {
        $usuarioId = $request->rutaInt('id');
        $fecha = $request->query['fecha'] ?? date('Y-m-d');
        if ($usuarioId === null) {
            return Response::error('ID_INVALIDO', 'usuario_id inválido.', 400);
        }
        $solicitante = $request->usuario;
        if ($solicitante === null) {
            return Response::error('NO_AUTENTICADO', 'Sesión requerida.', 401);
        }

        $esPropia = $usuarioId === $solicitante->id;
        $puedeVerTodas = $solicitante->tienePermiso('asignaciones.asignar_manual');
        if (!$esPropia && !$puedeVerTodas) {
            return Response::error('SIN_PERMISO', 'No puedes ver la cola de otro trabajador.', 403);
        }

        $fechaStr = is_string($fecha) ? $fecha : date('Y-m-d');

        // Flujo "una habitación a la vez": quien NO puede ver todas (el trabajador)
        // recibe SOLO su habitación actual, no la cola completa. Así no puede espiar
        // ni elegir a mano cuál hacer primero (cherry-picking). Las supervisoras
        // (con habitaciones.ver_todas) siguen recibiendo la cola completa para
        // gestionar el orden. Ver docs/backlog-futuro.md ("gap e").
        //
        // Excepción explícita: la página /limpieza/habitaciones pide su PROPIA cola
        // completa (todos los estados del día) con ?vista=completa, para que el
        // trabajador vea todo lo que tiene asignado. Esto NO reabre el cherry-picking:
        // el candado de orden real sigue en ChecklistService::iniciarEjecucion()
        // (exigirOrden), que rechaza iniciar una pieza que no sea la actual aunque
        // aparezca en este listado.
        $vistaCompleta = $esPropia && (($request->query['vista'] ?? null) === 'completa');

        // v7.28: el número rojo de «Pieza desocupada» solo viaja con habitaciones.ver_desocupada.
        $verDesocupada = $solicitante->tienePermiso(HabitacionService::PERMISO_VER_DESOCUPADA);
        if ($solicitante->tienePermiso('habitaciones.ver_todas') || $vistaCompleta) {
            // v7.5: la habitación de prueba solo la ve quien tiene el permiso (la dueña de la cola lo tiene:
            // solo a esa gente se le asigna).
            $cola = HabitacionesPrueba::filtrar(
                $this->svc->colaDelTrabajador($usuarioId, $fechaStr, $verDesocupada),
                $solicitante->tienePermiso(HabitacionesPrueba::PERMISO_VER),
            );
        } else {
            $actual = $this->svc->habitacionActualDeCola($usuarioId, $fechaStr, $verDesocupada);
            $cola = $actual === null ? [] : [$actual];
        }
        // v7.30: toallas adicionales de cada pieza, como en la lista de Habitaciones. Un área común no lleva.
        $toallas = (new ToallasService())->adicionalesVigentesSeguro();
        foreach ($cola as &$item) {
            $item['toallas_adicionales'] = $toallas === null || (int) ($item['es_espacio_comun'] ?? 0) === 1
                ? null
                : ($toallas[(int) $item['habitacion_id']] ?? 0);
        }
        unset($item);
        return Response::ok(['cola' => $cola, 'total' => count($cola)]);
    }

    /**
     * Vista consolidada para la página de Asignaciones:
     *   - habitaciones "sucia" sin asignar hoy (agrupadas por hotel)
     *   - trabajadores con turno hoy, con su cola (habitaciones + estados)
     * Un día pasado trae el Registro (v7.20), con las listas del tablero vacías.
     */
    public function vista(Request $request): Response
    {
        $hotel = $request->query['hotel'] ?? 'ambos';
        $fecha = $request->query['fecha'] ?? date('Y-m-d');
        $hotel = is_string($hotel) ? $hotel : 'ambos';
        $fecha = is_string($fecha) ? $fecha : date('Y-m-d');
        $incluirPrueba = $request->usuario?->tienePermiso(HabitacionesPrueba::PERMISO_VER) ?? false;

        if ($this->esDiaPasado($fecha)) {
            return Response::ok([
                'fecha' => $fecha,
                'hotel' => $hotel,
                'registro' => (new ReportesService())->registroDelDia($fecha, $hotel, $incluirPrueba),
                'sin_asignar' => [],
                're_limpiar' => [],
                'trabajadores' => [],
                'reservas' => null,
            ]);
        }

        return Response::ok($this->svc->vistaConsolidada($hotel, $fecha, $incluirPrueba));
    }

    /** v7.20: un día pasado queda solo para ver, para que el Registro sea confiable. */
    private function esDiaPasado(string $fecha): bool
    {
        return $fecha < date('Y-m-d');
    }

    private function diaCerrado(): Response
    {
        return Response::error('DIA_CERRADO', 'Ese día ya pasó y queda solo para ver. Cambia la fecha a hoy o a un día futuro.', 409);
    }

    /** Reasignar o quitar una pieza en progreso (ver AsignacionService::exigirPuedeMoverEnProgreso). */
    private function puedeMoverEnProgreso(Request $request): bool
    {
        return $request->usuario?->tienePermiso('asignaciones.mover_en_progreso') ?? false;
    }
}
