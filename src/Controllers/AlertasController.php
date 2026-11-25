<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Controllers;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Models\AlertaActiva;
use Atankalama\Limpieza\Models\BitacoraAlerta;
use Atankalama\Limpieza\Services\AlertasException;
use Atankalama\Limpieza\Services\AlertasPredictivasService;
use Atankalama\Limpieza\Services\AlertasService;

final class AlertasController
{
    public function __construct(
        private readonly AlertasService $svc = new AlertasService(),
        private readonly AlertasPredictivasService $predictivas = new AlertasPredictivasService(),
    ) {
    }

    public function activas(Request $request): Response
    {
        $hotel = is_string($request->query['hotel'] ?? null) ? (string) $request->query['hotel'] : null;
        $bandeja = $this->svc->bandejaTop($hotel, 5);
        return Response::ok($bandeja);
    }

    public function listar(Request $request): Response
    {
        $hotel = is_string($request->query['hotel'] ?? null) ? (string) $request->query['hotel'] : null;
        $alertas = $this->svc->listarActivas($hotel);
        return Response::ok([
            'alertas' => array_map(static fn(AlertaActiva $a) => $a->toArray(), $alertas),
            'total' => count($alertas),
        ]);
    }

    /**
     * Acciones que cierran una alerta a mano, por tipo. Lista blanca: las demás alertas se cierran
     * solas cuando la condición desaparece (docs/home-supervisora.md), y sus botones («Ver carga»,
     * «Reasignar», «Ver habitación»…) solo navegan, no llegan acá. Antes bastaba con no mandar
     * «descartar»: cualquier otro nombre de acción borraba cualquier alerta, incluida la P0.
     */
    private const ACCIONES_POR_TIPO = [
        AlertaActiva::TIPO_TICKET_NUEVO => ['marcar_atendido'],
    ];

    public function ejecutarAccion(Request $request): Response
    {
        if ($request->usuario === null) {
            return Response::error('NO_AUTENTICADO', 'Usuario no autenticado.', 401);
        }
        $id = $request->rutaInt('id');
        if ($id === null) {
            return Response::error('ID_INVALIDO', 'alerta_id inválido.', 400);
        }
        $accion = $request->inputString('accion', '');
        if ($accion === '') {
            return Response::error('ACCION_REQUERIDA', 'accion es requerida.', 400);
        }
        // Las alertas no se descartan (docs/home-supervisora.md): se resuelven solas cuando la
        // condición desaparece, o con su acción. «Reintentar» de la P0 de Cloudbeds tampoco pasa
        // por acá: dispara un sync real (POST /api/cloudbeds/sync) y la alerta se cierra si
        // funciona. Antes «descartar» y «reintentar» solo borraban la alerta.
        $alerta = $this->svc->obtener($id);
        if ($alerta === null) {
            // Ya la cerró otra persona o se resolvió sola: idempotente, como resolver().
            return Response::ok(['resuelta' => true]);
        }
        if (!in_array($accion, self::ACCIONES_POR_TIPO[$alerta->tipo] ?? [], true)) {
            return Response::error(
                'ACCION_NO_PERMITIDA',
                'Esta alerta se cierra sola cuando se resuelve el problema.',
                400
            );
        }

        try {
            $this->svc->resolver(
                $id,
                BitacoraAlerta::RESOLUCION_ACCION_USUARIO,
                $request->usuario->id,
                $accion
            );
        } catch (AlertasException $e) {
            return Response::error($e->codigo, $e->getMessage(), $e->httpStatus);
        }
        return Response::ok(['resuelta' => true]);
    }

    public function bitacora(Request $request): Response
    {
        $tipo = is_string($request->query['tipo'] ?? null) ? (string) $request->query['tipo'] : null;
        $limit = (int) ($request->query['limit'] ?? 100);
        if ($limit < 1 || $limit > 500) {
            $limit = 100;
        }
        $registros = $this->svc->listarBitacora($tipo, $limit);
        return Response::ok(['registros' => $registros, 'total' => count($registros)]);
    }

    public function listarConfig(Request $request): Response
    {
        return Response::ok(['config' => $this->svc->listarConfig()]);
    }

    public function actualizarConfig(Request $request): Response
    {
        if ($request->usuario === null) {
            return Response::error('NO_AUTENTICADO', 'Usuario no autenticado.', 401);
        }
        $payload = $request->input('config');
        if (!is_array($payload) || $payload === []) {
            return Response::error('PAYLOAD_INVALIDO', 'config debe ser objeto no vacío.', 400);
        }
        // Lista blanca: solo las claves de Ajustes → Alertas. alertas_config también guarda datos de
        // otros módulos (p. ej. el interruptor de la inspección pre-entrega, que exige su propio permiso).
        foreach ($payload as $clave => $valor) {
            if (!array_key_exists((string) $clave, AlertasService::CONFIG_DEFAULTS)) {
                return Response::error('CLAVE_INVALIDA', "No se puede cambiar «{$clave}» desde Ajustes → Alertas.", 400);
            }
            // Todos los umbrales son enteros no negativos (minutos, σ, %, piezas). Un margen de
            // «-15» o un tiempo de 0 min por pieza rompían el algoritmo predictivo en silencio.
            $texto = trim((string) (is_scalar($valor) ? $valor : ''));
            $minimo = in_array($clave, [
                'tiempo_fallback_nueva_habitacion', 'recalculo_intervalo_minutos',
                'reportes_tickets_alza_pct', 'reportes_tickets_min_muestra',
            ], true) ? 1 : 0;
            if (!ctype_digit($texto) || (int) $texto < $minimo || (int) $texto > 1000) {
                return Response::error('VALOR_INVALIDO', "«{$clave}» debe ser un número entero entre {$minimo} y 1000.", 400);
            }
        }
        Database::transaction(function () use ($payload, $request): void {
            foreach ($payload as $clave => $valor) {
                $this->svc->actualizarConfig((string) $clave, (string) $valor, $request->usuario->id);
            }
        });
        return Response::ok(['config' => $this->svc->listarConfig()]);
    }

    public function recalcular(Request $request): Response
    {
        $stats = $this->predictivas->recalcularTodos();
        return Response::ok($stats);
    }
}
