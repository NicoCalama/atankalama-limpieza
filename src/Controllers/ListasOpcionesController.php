<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Controllers;

use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Services\ListasOpcionesException;
use Atankalama\Limpieza\Services\ListasOpcionesService;

/**
 * Listas de selección (v7.3). Leer las opciones activas de una lista lo puede cualquiera con sesión (las
 * ventanas de rechazar, saltar y reasignar las piden); editarlas exige listas.editar. Las rutas llevan
 * PermissionCheck en Kernel; acá se re-chequea como cinturón. Ver docs/ajustes.md §2.3.
 */
final class ListasOpcionesController
{
    private const PERMISO_EDITAR = 'listas.editar';

    public function __construct(
        private readonly ListasOpcionesService $svc = new ListasOpcionesService(),
    ) {
    }

    /** GET /api/listas — cuántas opciones tiene cada lista (tarjetas de Ajustes). */
    public function resumen(Request $request): Response
    {
        if (($error = $this->exigir($request, true)) !== null) {
            return $error;
        }
        return Response::ok(['listas' => $this->svc->resumen()]);
    }

    /**
     * GET /api/listas/{lista}[?todos=1] — activas para elegir; con todos=1 (Ajustes) también las
     * desactivadas. Trae `max_nombre`, el largo máximo de un nombre en esa lista.
     *
     * v7.29, la clasificación de tickets (`ticket_tipo`, un árbol por hotel), con `hotel_id` opcional:
     *  - sin todos=1, solo los nodos visibles para quien reporta (id, nombre, hotel_id, padre_id, pide,
     *    orden, nivel);
     *  - con todos=1 (listas.editar), todos los nodos con activo, hijos_activos, activo_rama y visible,
     *    para los avisos del editor.
     */
    public function listar(Request $request): Response
    {
        $todos = ($request->query['todos'] ?? '') === '1';
        if (($error = $this->exigir($request, $todos)) !== null) {
            return $error;
        }
        $lista = (string) ($request->ruta['lista'] ?? '');
        if (!$this->svc->existe($lista)) {
            return Response::error('LISTA_INVALIDA', 'Esa lista no existe.', 404);
        }
        $maxNombre = $this->svc->maxNombre($lista);
        if ($lista !== ListasOpcionesService::ARBOL) {
            return Response::ok(['opciones' => $this->svc->listar($lista, !$todos), 'max_nombre' => $maxNombre]);
        }

        $hotelParam = $request->query['hotel_id'] ?? null;
        $hotelId = null;
        if ($hotelParam !== null && $hotelParam !== '') {
            if (!is_string($hotelParam) || !ctype_digit($hotelParam)) {
                return Response::error('PARAMETROS_INVALIDOS', 'Hotel inválido.', 400);
            }
            $hotelId = (int) $hotelParam;
        }
        $nodos = $this->svc->nodos($hotelId);
        if ($todos) {
            $opciones = array_map(static fn(array $n): array => [
                'id' => $n['id'],
                'nombre' => $n['nombre'],
                'hotel_id' => $n['hotel_id'],
                'padre_id' => $n['padre_id'],
                'pide' => $n['pide'],
                'activo' => $n['activo'],
                'orden' => $n['orden'],
                'nivel' => $n['nivel'],
                'hijos_activos' => $n['hijos_activos'],
                'activo_rama' => $n['activo_rama'],
                'visible' => $n['visible'],
            ], $nodos);
        } else {
            $opciones = [];
            foreach ($nodos as $n) {
                if ($n['visible']) {
                    $opciones[] = [
                        'id' => $n['id'],
                        'nombre' => $n['nombre'],
                        'hotel_id' => $n['hotel_id'],
                        'padre_id' => $n['padre_id'],
                        'pide' => $n['pide'],
                        'orden' => $n['orden'],
                        'nivel' => $n['nivel'],
                    ];
                }
            }
        }
        return Response::ok(['opciones' => $opciones, 'max_nombre' => $maxNombre]);
    }

    /** POST /api/listas/{lista} {nombre, padre_id?, hotel_id?} — padre y hotel solo en la clasificación de tickets. */
    public function crear(Request $request): Response
    {
        if (($error = $this->exigir($request, true)) !== null) {
            return $error;
        }
        $nombre = trim($request->inputString('nombre'));
        if ($nombre === '') {
            return Response::error('PARAMETROS_INVALIDOS', 'Escribe el nombre de la opción.', 400);
        }
        // Un padre u hotel que no es un número se rechaza: leerlo como 0 crearía un Lugar sin avisar.
        foreach (['padre_id', 'hotel_id'] as $campo) {
            $valor = $request->cuerpo[$campo] ?? null;
            if ($valor !== null && !is_int($valor) && !(is_string($valor) && ctype_digit($valor))) {
                return Response::error('PARAMETROS_INVALIDOS', 'No encontramos dónde agregar esa opción. Recarga la página.', 400);
            }
        }
        try {
            $id = $this->svc->crear(
                (string) ($request->ruta['lista'] ?? ''),
                $nombre,
                $request->usuario->id,
                $request->inputInt('padre_id', 0) ?? 0,
                $request->inputInt('hotel_id', 0) ?? 0,
            );
        } catch (ListasOpcionesException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok(['id' => $id], 201);
    }

    /** PUT /api/listas/{lista}/{id} {nombre?, activo?} */
    public function actualizar(Request $request): Response
    {
        if (($error = $this->exigir($request, true)) !== null) {
            return $error;
        }
        $id = $request->rutaInt('id');
        if ($id === null) {
            return Response::error('ID_INVALIDO', 'Opción inválida.', 400);
        }
        $datos = [];
        if (array_key_exists('nombre', $request->cuerpo)) {
            $datos['nombre'] = $request->inputString('nombre');
        }
        if (array_key_exists('activo', $request->cuerpo)) {
            $activo = $request->input('activo');
            if (!is_bool($activo)) {
                return Response::error('PARAMETROS_INVALIDOS', 'Indica si la opción queda activa o no.', 400);
            }
            $datos['activo'] = $activo;
        }
        try {
            $this->svc->actualizar((string) ($request->ruta['lista'] ?? ''), $id, $datos, $request->usuario->id);
        } catch (ListasOpcionesException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok(['ok' => true]);
    }

    /**
     * PUT /api/listas/{lista}/orden {ids: [int, ...]} — todas las opciones de la lista en el orden nuevo; en la
     * clasificación de tickets, todos los hermanos del nivel abierto (los del primer id).
     */
    public function reordenar(Request $request): Response
    {
        if (($error = $this->exigir($request, true)) !== null) {
            return $error;
        }
        $ids = $request->input('ids');
        if (!is_array($ids) || $ids === [] || array_filter($ids, static fn($v): bool => !is_int($v)) !== []) {
            return Response::error('PARAMETROS_INVALIDOS', 'Falta el orden de las opciones.', 400);
        }
        try {
            $this->svc->reordenar((string) ($request->ruta['lista'] ?? ''), array_values($ids), $request->usuario->id);
        } catch (ListasOpcionesException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok(['ok' => true]);
    }

    /** Sesión y, si $editar, el permiso de edición. null si puede seguir. */
    private function exigir(Request $request, bool $editar): ?Response
    {
        if ($request->usuario === null) {
            return Response::error('NO_AUTENTICADO', 'Sesión requerida.', 401);
        }
        if ($editar && !$request->usuario->tienePermiso(self::PERMISO_EDITAR)) {
            return Response::error('SIN_PERMISO', 'No tienes permisos para esta acción.', 403);
        }
        return null;
    }
}
