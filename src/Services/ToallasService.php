<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;
use Atankalama\Limpieza\Helpers\Fechas;

/**
 * v7.28 (pedido del 16/11/2026): conteo de toallas para cruzar lo que entrega Recepción con lo que recupera Aseo.
 *
 * Tres registros:
 *   - las que Recepción deja al aprobar la pre-entrega: revisiones_entrega.toallas (RevisionEntregaService);
 *   - las adicionales que Recepción entrega aparte, desde el menú de la tarjeta: tabla toallas_adicionales (acá);
 *   - las que la supervisora recupera al inspeccionar: auditorias.toallas_recuperadas (AuditoriaService).
 */
final class ToallasService
{
    private const MAX_IDEMPOTENCY_KEY = 64;

    /**
     * Toallas adicionales entregadas para una pieza (1 a 50). Idempotente por clave: un reintento (misma clave, misma
     * pieza y misma cantidad) devuelve el registro que ya quedó, sin duplicarlo. Una clave ya usada para otra cosa se
     * ignora y el registro se guarda como nuevo.
     *
     * @return array{registro: array<string, mixed>, repetida: bool}
     */
    public function registrarAdicionales(int $habitacionId, int $cantidad, int $usuarioId, ?string $idempotencyKey = null): array
    {
        if ($cantidad < 1 || $cantidad > RevisionEntregaService::MAX_TOALLAS) {
            throw new ToallasException('CANTIDAD_INVALIDA', 'La cantidad de toallas va de 1 a ' . RevisionEntregaService::MAX_TOALLAS . '.', 400);
        }
        $hab = Database::fetchOne(
            'SELECT id, numero, es_espacio_comun FROM #__habitaciones WHERE id = ? AND activa = 1',
            [$habitacionId]
        );
        if ($hab === null) {
            throw new ToallasException('HABITACION_NO_ENCONTRADA', 'No encontramos esa habitación.', 404);
        }
        if ((int) $hab['es_espacio_comun'] === 1) {
            throw new ToallasException('ES_AREA_COMUN', 'Un área común no lleva toallas de huésped.', 400);
        }

        $key = $idempotencyKey === null ? null : $this->normalizarClave($idempotencyKey);
        if ($key !== null) {
            $existente = $this->buscarPorClave($key);
            if ($existente !== null) {
                if ($existente['habitacion_id'] === $habitacionId && $existente['cantidad'] === $cantidad) {
                    return ['registro' => $existente, 'repetida' => true];
                }
                Logger::warning('toallas', 'clave de idempotencia reusada para otro registro: se ignora', [
                    'habitacion_id' => $habitacionId,
                ], $usuarioId);
                $key = null;
            }
        }

        try {
            Database::execute(
                'INSERT INTO #__toallas_adicionales (habitacion_id, cantidad, usuario_id, idempotency_key) VALUES (?, ?, ?, ?)',
                [$habitacionId, $cantidad, $usuarioId, $key]
            );
        } catch (\PDOException $e) {
            // Carrera del doble toque: el UNIQUE de la clave frena al segundo; se devuelve el que sí quedó.
            $existente = $key !== null ? $this->buscarPorClave($key) : null;
            if ($existente !== null && $existente['habitacion_id'] === $habitacionId && $existente['cantidad'] === $cantidad) {
                return ['registro' => $existente, 'repetida' => true];
            }
            throw $e;
        }
        $id = Database::lastInsertId();

        Logger::audit($usuarioId, 'habitacion.toallas_adicionales', 'habitacion', $habitacionId, [
            'registro_id' => $id,
            'numero' => $hab['numero'],
            'cantidad' => $cantidad,
        ], 'ui');

        $registro = $this->obtenerAdicional($id);
        if ($registro === null) {
            throw new ToallasException('ERROR_INTERNO', 'No pudimos guardar las toallas, intenta de nuevo.', 500);
        }
        return ['registro' => $registro, 'repetida' => false];
    }

    /** @return array<string, mixed>|null */
    public function obtenerAdicional(int $id): ?array
    {
        $f = Database::fetchOne(
            'SELECT t.*, u.nombre AS usuario_nombre
               FROM #__toallas_adicionales t
          LEFT JOIN #__usuarios u ON u.id = t.usuario_id
              WHERE t.id = ?',
            [$id]
        );
        if ($f === null) {
            return null;
        }
        $creado = (string) $f['created_at'];
        return [
            'id' => (int) $f['id'],
            'habitacion_id' => (int) $f['habitacion_id'],
            'cantidad' => (int) $f['cantidad'],
            'usuario_nombre' => $f['usuario_nombre'] !== null ? (string) $f['usuario_nombre'] : null,
            'created_at' => $creado,
            'fecha_local' => Fechas::fechaLocalDeUtc($creado),
            'hora_local' => Fechas::horaMinutoLocalDeUtc($creado),
        ];
    }

    /** @return array<string, mixed>|null */
    private function buscarPorClave(string $key): ?array
    {
        $id = Database::fetchColumn('SELECT id FROM #__toallas_adicionales WHERE idempotency_key = ?', [$key]);
        return $id === false || $id === null ? null : $this->obtenerAdicional((int) $id);
    }

    private function normalizarClave(string $key): ?string
    {
        $key = trim($key);
        return $key === '' || strlen($key) > self::MAX_IDEMPOTENCY_KEY ? null : $key;
    }
}
