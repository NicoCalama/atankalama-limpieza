<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;

/**
 * v7.28 (pedido del 16/11/2026): sábanas por pieza, desde el menú ⋮ de la tarjeta → «Sábanas» (permiso
 * habitaciones.gestionar_sabanas: Supervisora, Recepción y Admin). La regla en sí está en SabanasService.
 *
 *  - Opción de la pieza: una del catálogo («Cada 5 días»…) hasta una fecha; al vencer vuelve sola a la del hotel.
 *  - Cambio manual: la próxima limpieza trae el ítem de sábanas. Si la pieza se está limpiando ahora mismo, se suma
 *    a esa limpieza: a quien limpia le aparece el ítem (obligatorio para terminar) y le llega un aviso. Se apaga al
 *    terminar una limpieza que llevó sábanas o con «Marcar limpia» (ChecklistService); si la supervisora rechaza
 *    esa limpieza, vuelve a quedar pendiente para la re-limpieza (reabrirManualTrasRechazo).
 */
final class SabanasPiezaService
{
    /** Hasta cuánto se puede fijar una opción por pieza. */
    public const MAX_DIAS_VIGENCIA = 365;

    public function __construct(
        private readonly SabanasService $sabanas = new SabanasService(),
        private readonly SabanasOpcionesService $opciones = new SabanasOpcionesService(),
        private readonly ?PushService $push = null,
    ) {
    }

    /**
     * Elige la opción de la pieza ($opcionId null = la del hotel, y $hasta se ignora).
     *
     * @return array<string, mixed> estado (ver estado())
     */
    public function elegirOpcion(int $habitacionId, ?int $opcionId, ?string $hasta, int $actorId): array
    {
        $hab = $this->piezaDeHuesped($habitacionId);
        $hoy = date('Y-m-d');
        if ($opcionId === null) {
            Database::execute(
                "UPDATE #__habitaciones SET sabanas_opcion_id = NULL, sabanas_opcion_hasta = NULL,
                        updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
                  WHERE id = ?",
                [$habitacionId]
            );
            Logger::audit($actorId, 'habitacion.sabanas_opcion', 'habitacion', $habitacionId, [
                'opcion_id' => null,
                'texto' => 'Sábanas: la del hotel',
            ], 'ui');
            return $this->estado($habitacionId);
        }

        $actual = $hab['sabanas_opcion_id'] !== null ? (int) $hab['sabanas_opcion_id'] : null;
        $opcion = $this->opciones->elegible($opcionId, $actual);
        $hasta = $hasta === null ? '' : trim($hasta);
        $fecha = \DateTimeImmutable::createFromFormat('!Y-m-d', $hasta);
        if ($hasta === '' || $fecha === false || $fecha->format('Y-m-d') !== $hasta) {
            throw new SabanasException('HASTA_INVALIDO', 'Elige hasta qué día vale esta opción.', 400);
        }
        $maximo = date('Y-m-d', strtotime($hoy . ' +' . self::MAX_DIAS_VIGENCIA . ' days'));
        if ($hasta < $hoy || $hasta > $maximo) {
            throw new SabanasException('HASTA_INVALIDO', 'La fecha tiene que ser de hoy en adelante y dentro de un año.', 400);
        }

        Database::execute(
            "UPDATE #__habitaciones SET sabanas_opcion_id = ?, sabanas_opcion_hasta = ?,
                    updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
              WHERE id = ?",
            [$opcion['id'], $hasta, $habitacionId]
        );
        Logger::audit($actorId, 'habitacion.sabanas_opcion', 'habitacion', $habitacionId, [
            'opcion_id' => $opcion['id'],
            'cada_n_dias' => $opcion['cada_n_dias'],
            'hasta' => $hasta,
            'texto' => 'Sábanas: ' . mb_strtolower($opcion['nombre']) . ' hasta el ' . date('d/m/Y', (int) strtotime($hasta)),
        ], 'ui');
        return $this->estado($habitacionId);
    }

    /**
     * Agrega un cambio de sábanas manual. Si la pieza se está limpiando y esa limpieza no llevaba sábanas, se le suma.
     *
     * @return array<string, mixed> estado + sumado_a_limpieza (bool) y avisado_a (nombre de quien limpia, o null)
     */
    public function agregarManual(int $habitacionId, int $actorId): array
    {
        $hab = $this->piezaDeHuesped($habitacionId);
        $sumada = null;
        Database::transaction(function () use ($habitacionId, &$sumada): void {
            Database::execute(
                "UPDATE #__habitaciones SET sabanas_manual_pendiente = 1, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
                  WHERE id = ? AND sabanas_manual_pendiente = 0",
                [$habitacionId]
            );
            $enCurso = self::limpiezaEnCurso($habitacionId);
            if ($enCurso !== null && (int) $enCurso['con_cambio_sabanas'] === 0) {
                Database::execute(
                    "UPDATE #__ejecuciones_checklist SET con_cambio_sabanas = 1 WHERE id = ? AND estado = 'en_progreso'",
                    [(int) $enCurso['id']]
                );
                $sumada = $enCurso;
            }
        });

        $avisadoA = null;
        if ($sumada !== null) {
            $avisadoA = (string) $sumada['usuario_nombre'];
            ($this->push ?? new PushService())->notificar(
                [(int) $sumada['usuario_id']],
                "Cambio de sábanas — Hab. {$hab['numero']}",
                'Se agregó un cambio de sábanas a la limpieza que estás haciendo. Revisa el checklist.',
                "/habitaciones/{$habitacionId}",
                [],
                true,
                'sabanas_manual',
            );
        }
        Logger::audit($actorId, 'habitacion.sabanas_manual_agregar', 'habitacion', $habitacionId, [
            'texto' => $sumada !== null
                ? 'Agregó un cambio de sábanas (se sumó a la limpieza en curso)'
                : 'Agregó un cambio de sábanas para la próxima limpieza',
            'ejecucion_id' => $sumada !== null ? (int) $sumada['id'] : null,
        ], 'ui');

        return $this->estado($habitacionId) + ['sumado_a_limpieza' => $sumada !== null, 'avisado_a' => $avisadoA];
    }

    /**
     * Quita el cambio manual mientras esté pendiente. Si la limpieza en curso ya lleva sábanas, no se quita: el ítem ya
     * está en el checklist de quien limpia.
     *
     * @return array<string, mixed> estado (ver estado())
     */
    public function quitarManual(int $habitacionId, int $actorId): array
    {
        $this->piezaDeHuesped($habitacionId);
        $enCurso = self::limpiezaEnCurso($habitacionId);
        if ($enCurso !== null && (int) $enCurso['con_cambio_sabanas'] === 1) {
            throw new SabanasException(
                'SABANAS_EN_LIMPIEZA',
                'La limpieza que se está haciendo ya lleva el cambio de sábanas: no se puede quitar.',
                409
            );
        }
        $quitadas = Database::execute(
            "UPDATE #__habitaciones SET sabanas_manual_pendiente = 0, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now')
              WHERE id = ? AND sabanas_manual_pendiente = 1",
            [$habitacionId]
        );
        if ($quitadas > 0) {
            Logger::audit($actorId, 'habitacion.sabanas_manual_quitar', 'habitacion', $habitacionId, [
                'texto' => 'Quitó el cambio de sábanas',
            ], 'ui');
        }
        return $this->estado($habitacionId);
    }

    /**
     * Lo que muestra la ventana «Sábanas» y la tarjeta.
     *
     * @return array{toca_sabanas: bool, sabanas_manual_pendiente: bool, sabanas_manual_el: ?string,
     *               sabanas_opcion: ?array{id: int, cada_n_dias: int, hasta: string}, sabanas_cada_n_dias: int}
     */
    public function estado(int $habitacionId): array
    {
        $fila = Database::fetchOne(
            'SELECT h.cb_frontdesk_status, h.cb_arrival_date, h.limpieza_completa_pendiente, ho.sabanas_cada_n_dias,
                    ' . SabanasService::SQL_COLUMNAS_PIEZA . '
               FROM #__habitaciones h
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE h.id = ?',
            [$habitacionId]
        ) ?? [];
        $anotada = $this->sabanas->anotarFila($fila);
        return [
            'toca_sabanas' => (bool) ($anotada['toca_sabanas'] ?? false),
            'sabanas_manual_pendiente' => (bool) ($anotada['sabanas_manual_pendiente'] ?? false),
            'sabanas_manual_el' => isset($fila['sabanas_manual_el']) ? (string) $fila['sabanas_manual_el'] : null,
            'sabanas_opcion' => $anotada['sabanas_opcion'] ?? null,
            'sabanas_cada_n_dias' => (int) ($fila['sabanas_cada_n_dias'] ?? 4),
        ];
    }

    /**
     * La supervisora rechazó la limpieza que hizo el cambio manual: vuelve a quedar pendiente, y la re-limpieza trae
     * otra vez el ítem de sábanas (con sus créditos). Solo si ese cambio se dio por hecho hoy y esa limpieza llevó
     * sábanas.
     */
    public static function reabrirManualTrasRechazo(int $habitacionId, int $ejecucionId): void
    {
        Database::execute(
            'UPDATE #__habitaciones SET sabanas_manual_pendiente = 1
              WHERE id = ? AND sabanas_manual_pendiente = 0 AND sabanas_manual_el = ?
                AND EXISTS (SELECT 1 FROM #__ejecuciones_checklist ec WHERE ec.id = ? AND ec.con_cambio_sabanas = 1)',
            [$habitacionId, date('Y-m-d'), $ejecucionId]
        );
    }

    /**
     * La limpieza que se está haciendo ahora en la pieza (ejecución en curso de una asignación activa, con la pieza
     * en progreso), con quién la hace; null si no hay.
     *
     * @return array<string, mixed>|null id, usuario_id, usuario_nombre, con_cambio_sabanas
     */
    public static function limpiezaEnCurso(int $habitacionId): ?array
    {
        return Database::fetchOne(
            "SELECT ec.id, ec.usuario_id, ec.con_cambio_sabanas, u.nombre AS usuario_nombre
               FROM #__ejecuciones_checklist ec
               JOIN #__asignaciones a ON a.id = ec.asignacion_id
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__usuarios u ON u.id = ec.usuario_id
              WHERE ec.habitacion_id = ? AND ec.estado = 'en_progreso' AND a.activa = 1 AND h.estado = 'en_progreso'
              ORDER BY ec.id DESC LIMIT 1",
            [$habitacionId]
        );
    }

    /** @return array<string, mixed> */
    private function piezaDeHuesped(int $habitacionId): array
    {
        $hab = Database::fetchOne(
            'SELECT id, numero, es_espacio_comun, sabanas_opcion_id FROM #__habitaciones WHERE id = ? AND activa = 1',
            [$habitacionId]
        );
        if ($hab === null) {
            throw new SabanasException('HABITACION_NO_ENCONTRADA', 'No encontramos esa habitación.', 404);
        }
        if ((int) $hab['es_espacio_comun'] === 1) {
            throw new SabanasException('ES_AREA_COMUN', 'Un área común no lleva sábanas.', 400);
        }
        return $hab;
    }
}
