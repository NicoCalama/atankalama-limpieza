<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Controllers;

use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Services\SabanasException;
use Atankalama\Limpieza\Services\SabanasOpcionesService;
use Atankalama\Limpieza\Services\SabanasPiezaService;

/**
 * v7.28 (pedido del 16/11/2026): sábanas por pieza y su catálogo de opciones.
 *
 *  - Por pieza (menú ⋮ de la tarjeta → «Sábanas»): habitaciones.gestionar_sabanas, en Kernel.
 *  - Catálogo: leer las activas lo puede cualquiera con sesión (lo pide la ventana de la tarjeta); con ?todas=1 y
 *    para editar, sabanas.editar_opciones (Ajustes → Checklists y listas → Sábanas). Se re-chequea acá como cinturón.
 */
final class SabanasController
{
    private const PERMISO_CATALOGO = 'sabanas.editar_opciones';

    public function __construct(
        private readonly SabanasPiezaService $pieza = new SabanasPiezaService(),
        private readonly SabanasOpcionesService $opciones = new SabanasOpcionesService(),
    ) {
    }

    /** PUT /api/habitaciones/{id}/sabanas {opcion_id: int|null, hasta?: 'YYYY-MM-DD'} — null = la del hotel. */
    public function elegirOpcion(Request $request): Response
    {
        $id = $request->rutaInt('id');
        if ($id === null || $request->usuario === null) {
            return Response::error('ID_INVALIDO', 'ID de habitación inválido.', 400);
        }
        if (!array_key_exists('opcion_id', $request->cuerpo)) {
            return Response::error('PARAMETROS_INVALIDOS', 'Elige cada cuánto se cambian las sábanas.', 400);
        }
        $opcion = $request->input('opcion_id');
        if ($opcion !== null && !(is_int($opcion) || (is_string($opcion) && ctype_digit($opcion)))) {
            return Response::error('PARAMETROS_INVALIDOS', 'Elige cada cuánto se cambian las sábanas.', 400);
        }
        $hasta = $request->input('hasta');
        try {
            $datos = $this->pieza->elegirOpcion(
                $id,
                $opcion === null ? null : (int) $opcion,
                is_string($hasta) ? $hasta : null,
                $request->usuario->id
            );
        } catch (SabanasException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok($datos);
    }

    /** POST /api/habitaciones/{id}/sabanas/manual — agrega un cambio de sábanas para la próxima limpieza (o la en curso). */
    public function agregarManual(Request $request): Response
    {
        $id = $request->rutaInt('id');
        if ($id === null || $request->usuario === null) {
            return Response::error('ID_INVALIDO', 'ID de habitación inválido.', 400);
        }
        try {
            return Response::ok($this->pieza->agregarManual($id, $request->usuario->id));
        } catch (SabanasException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
    }

    /** DELETE /api/habitaciones/{id}/sabanas/manual — quita el cambio de sábanas pendiente. */
    public function quitarManual(Request $request): Response
    {
        $id = $request->rutaInt('id');
        if ($id === null || $request->usuario === null) {
            return Response::error('ID_INVALIDO', 'ID de habitación inválido.', 400);
        }
        try {
            return Response::ok($this->pieza->quitarManual($id, $request->usuario->id));
        } catch (SabanasException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
    }

    /** GET /api/sabanas/opciones[?todas=1] — activas para elegir; con todas=1 (Ajustes) también las desactivadas. */
    public function listarOpciones(Request $request): Response
    {
        $todas = ($request->query['todas'] ?? '') === '1';
        if (($error = $this->exigir($request, $todas)) !== null) {
            return $error;
        }
        return Response::ok(['opciones' => $this->opciones->listar(!$todas)]);
    }

    /** POST /api/sabanas/opciones {cada_n_dias} */
    public function crearOpcion(Request $request): Response
    {
        if (($error = $this->exigir($request, true)) !== null) {
            return $error;
        }
        $dias = $request->inputInt('cada_n_dias');
        if ($dias === null) {
            return Response::error('PARAMETROS_INVALIDOS', 'Escribe cada cuántos días.', 400);
        }
        try {
            $id = $this->opciones->crear($dias, $request->usuario->id);
        } catch (SabanasException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok(['id' => $id], 201);
    }

    /** PUT /api/sabanas/opciones/{id} {activo: bool} */
    public function actualizarOpcion(Request $request): Response
    {
        if (($error = $this->exigir($request, true)) !== null) {
            return $error;
        }
        $id = $request->rutaInt('id');
        if ($id === null) {
            return Response::error('ID_INVALIDO', 'Opción inválida.', 400);
        }
        $activo = $request->input('activo');
        if (!is_bool($activo)) {
            return Response::error('PARAMETROS_INVALIDOS', 'Indica si la opción queda activa o no.', 400);
        }
        try {
            $this->opciones->cambiarActivo($id, $activo, $request->usuario->id);
        } catch (SabanasException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok(['ok' => true]);
    }

    /** Sesión y, si $editar, el permiso del catálogo. null si puede seguir. */
    private function exigir(Request $request, bool $editar): ?Response
    {
        if ($request->usuario === null) {
            return Response::error('NO_AUTENTICADO', 'Sesión requerida.', 401);
        }
        if ($editar && !$request->usuario->tienePermiso(self::PERMISO_CATALOGO)) {
            return Response::error('SIN_PERMISO', 'No tienes permisos para esta acción.', 403);
        }
        return null;
    }
}
