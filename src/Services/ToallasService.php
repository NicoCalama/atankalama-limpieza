<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;
use Atankalama\Limpieza\Helpers\Fechas;
use Atankalama\Limpieza\Models\Habitacion;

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

    // ───────────────────────────── Tarjeta de la pieza (v7.30) ───────────────────────────────

    /** Cuánto hacia atrás se buscan toallas adicionales para la tarjeta. */
    private const DIAS_VIGENCIA_TARJETA = 90;

    /**
     * v7.30 (pedido del 02/12/2026): toallas adicionales que tiene hoy cada pieza, para la tarjeta. Solo trae las
     * piezas con alguna; el resto es 0.
     *
     * Las toallas se retiran cuando el huésped se va o cambia, así que la cuenta dura toda la estadía (el aseo diario
     * no la toca) y parte de nuevo:
     *   - con la limpieza de salida ya aprobada: la última terminada con la pieza sin huésped según Cloudbeds
     *     (cb_ocupada = 0 en la anotación de cambiarEstado). Lo entregado después de terminarla es del huésped que sigue;
     *   - si el huésped nuevo entró antes de esa limpieza, por su fecha de llegada: lo entregado en días anteriores era
     *     del que se fue. El mismo día de la llegada se espera a que la pieza esté aprobada, porque Aseo todavía
     *     necesita el número para retirarlas.
     * Solo lee: el reporte sigue contando todo.
     *
     * @return array<int, int> habitacion_id → cantidad
     */
    public function adicionalesVigentes(?int $habitacionId = null): array
    {
        $params = [gmdate('Y-m-d\TH:i:s.000\Z', time() - self::DIAS_VIGENCIA_TARJETA * 86400)];
        if ($habitacionId !== null) {
            $params[] = $habitacionId;
        }
        $filas = Database::fetchAll(
            'SELECT t.habitacion_id, t.cantidad, t.created_at, h.estado, h.cb_ocupada, h.cb_arrival_date
               FROM #__toallas_adicionales t
               JOIN #__habitaciones h ON h.id = t.habitacion_id
              WHERE h.es_espacio_comun = 0 AND t.created_at >= ?' . ($habitacionId !== null ? ' AND t.habitacion_id = ?' : ''),
            $params
        );

        $hoy = date('Y-m-d');
        $porPieza = [];
        foreach ($filas as $f) {
            $llegada = (string) ($f['cb_arrival_date'] ?? '');
            $huespedNuevo = (int) ($f['cb_ocupada'] ?? 0) === 1 && $llegada !== ''
                && ($llegada < $hoy || in_array($f['estado'], Habitacion::ESTADOS_APROBADOS, true));
            if ($huespedNuevo && Fechas::fechaLocalDeUtc((string) $f['created_at']) < $llegada) {
                continue;
            }
            $porPieza[(int) $f['habitacion_id']][] = $f;
        }

        $vigentes = [];
        foreach ($porPieza as $id => $entregas) {
            $salida = $this->ultimaLimpiezaDeSalidaAprobada($id);
            $total = 0;
            foreach ($entregas as $e) {
                if ($salida === null || (string) $e['created_at'] > $salida) {
                    $total += (int) $e['cantidad'];
                }
            }
            if ($total > 0) {
                $vigentes[$id] = $total;
            }
        }
        return $vigentes;
    }

    /**
     * adicionalesVigentes() para las pantallas: una falla acá no tumba la lista de piezas. null = no se pudo leer (la
     * tarjeta no muestra la toalla, en vez de un 0 falso).
     *
     * @return array<int, int>|null
     */
    public function adicionalesVigentesSeguro(?int $habitacionId = null): ?array
    {
        try {
            return $this->adicionalesVigentes($habitacionId);
        } catch (\Throwable $e) {
            Logger::warning('toallas', 'no se pudieron leer las toallas adicionales vigentes', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /** Cuándo se terminó la última limpieza de salida (pieza sin huésped) que después quedó aprobada (ISO UTC). */
    private function ultimaLimpiezaDeSalidaAprobada(int $habitacionId): ?string
    {
        $cambio = "entidad = 'habitacion' AND entidad_id = ? AND accion = 'habitacion.cambiar_estado'";
        $at = Database::fetchColumn(
            "SELECT created_at FROM #__audit_log
              WHERE {$cambio}
                AND detalles_json LIKE ? AND detalles_json LIKE ?
                AND id < (SELECT MAX(id) FROM #__audit_log WHERE {$cambio} AND detalles_json LIKE ?)
              ORDER BY id DESC LIMIT 1",
            [
                $habitacionId,
                '%"hasta":"' . Habitacion::ESTADO_COMPLETADA_PENDIENTE_AUDITORIA . '"%',
                '%"cb_ocupada":0%',
                $habitacionId,
                '%"hasta":"aprobada%',
            ]
        );
        return $at === false || $at === null ? null : (string) $at;
    }

    // ───────────────────────────── Reporte (Reportes → Operaciones → Toallas) ─────────────────────────────

    /**
     * Cruce de lo que entrega Recepción con lo que recupera Aseo en un período (días de Santiago, ambos inclusive).
     *
     * Reglas (plan v7.28):
     *   - Entregadas = las de la pre-entrega + las adicionales. Si una pieza recibe más de un SÍ el mismo día, vale el
     *     último (así se corrige un número mal puesto); los anteriores salen en el detalle como «reemplazada».
     *   - Recuperadas = las de todas las inspecciones (también la de un rechazo y la de su re-limpieza).
     *   - «Inspecciones sin dato»: aprobadas, con observación o rechazadas sin el número (el campo es opcional).
     *   - No cuentan las habitaciones de prueba ni las áreas comunes.
     *
     * @return array{
     *   totales: array<string, int>,
     *   por_dia: list<array<string, mixed>>,
     *   por_pieza: list<array<string, mixed>>
     * }
     */
    public function reporte(string $desde, string $hasta, string $hotel = 'ambos'): array
    {
        [$ini, $fin] = Fechas::rangoUtc($desde, $hasta);
        $filtroHotel = $hotel === 'ambos' ? '' : ' AND ho.codigo = ?';
        $params = $hotel === 'ambos' ? [$ini, $fin] : [$ini, $fin, $hotel];
        $piezas = 'h.es_espacio_comun = 0 AND ' . HabitacionesPrueba::sqlSinPrueba('h');

        $registros = [];

        // Pre-entrega: el SÍ con número. Se ordenan por id para quedarse con el último del día por pieza.
        $ultimoSi = [];
        $filasSi = Database::fetchAll(
            "SELECT r.id, r.habitacion_id, r.toallas, r.created_at, h.numero, ho.codigo AS hotel_codigo, u.nombre AS persona
               FROM #__revisiones_entrega r
               JOIN #__habitaciones h ON h.id = r.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
               JOIN #__usuarios u ON u.id = r.usuario_id
              WHERE r.resultado = 'si' AND r.toallas IS NOT NULL
                AND r.created_at >= ? AND r.created_at < ?{$filtroHotel} AND {$piezas}
              ORDER BY r.id",
            $params
        );
        foreach ($filasSi as $f) {
            $ultimoSi[(int) $f['habitacion_id'] . '|' . Fechas::fechaLocalDeUtc((string) $f['created_at'])] = (int) $f['id'];
        }
        foreach ($filasSi as $f) {
            $clave = (int) $f['habitacion_id'] . '|' . Fechas::fechaLocalDeUtc((string) $f['created_at']);
            $registros[] = $this->registro($f, 'pre_entrega', (int) $f['toallas'], $ultimoSi[$clave] === (int) $f['id']);
        }

        foreach (Database::fetchAll(
            "SELECT t.id, t.habitacion_id, t.cantidad, t.created_at, h.numero, ho.codigo AS hotel_codigo, u.nombre AS persona
               FROM #__toallas_adicionales t
               JOIN #__habitaciones h ON h.id = t.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
          LEFT JOIN #__usuarios u ON u.id = t.usuario_id
              WHERE t.created_at >= ? AND t.created_at < ?{$filtroHotel} AND {$piezas}
              ORDER BY t.id",
            $params
        ) as $f) {
            $registros[] = $this->registro($f, 'adicionales', (int) $f['cantidad'], true);
        }

        $sinDato = [];
        foreach (Database::fetchAll(
            "SELECT a.id, a.habitacion_id, a.toallas_recuperadas, a.created_at, h.numero, ho.codigo AS hotel_codigo, u.nombre AS persona
               FROM #__auditorias a
               JOIN #__habitaciones h ON h.id = a.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
               JOIN #__usuarios u ON u.id = a.auditor_id
              WHERE a.veredicto IN ('aprobado', 'aprobado_con_observacion', 'rechazado')
                AND a.created_at >= ? AND a.created_at < ?{$filtroHotel} AND {$piezas}
              ORDER BY a.id",
            $params
        ) as $f) {
            if ($f['toallas_recuperadas'] === null) {
                $sinDato[] = ['habitacion_id' => (int) $f['habitacion_id'], 'fecha' => Fechas::fechaLocalDeUtc((string) $f['created_at']), 'numero' => (string) $f['numero'], 'hotel_codigo' => (string) $f['hotel_codigo']];
                continue;
            }
            $registros[] = $this->registro($f, 'recuperadas', (int) $f['toallas_recuperadas'], true);
        }

        $vacio = ['entregadas_pre_entrega' => 0, 'adicionales' => 0, 'entregadas' => 0, 'recuperadas' => 0, 'diferencia' => 0, 'inspecciones_sin_dato' => 0];
        $totales = $vacio;
        $porDia = [];
        $porPieza = [];
        $sumar = static function (array &$acc, array $r): void {
            if (!$r['cuenta']) {
                return;
            }
            $campo = match ($r['tipo']) {
                'pre_entrega' => 'entregadas_pre_entrega',
                'adicionales' => 'adicionales',
                default => 'recuperadas',
            };
            $acc[$campo] += $r['cantidad'];
            if ($r['tipo'] !== 'recuperadas') {
                $acc['entregadas'] += $r['cantidad'];
            }
            $acc['diferencia'] = $acc['entregadas'] - $acc['recuperadas'];
        };

        usort($registros, static fn (array $a, array $b): int => strcmp($a['created_at'], $b['created_at']));
        foreach ($registros as $r) {
            $sumar($totales, $r);
            $porDia[$r['fecha']] ??= ['fecha' => $r['fecha']] + $vacio;
            $sumar($porDia[$r['fecha']], $r);
            $porPieza[$r['habitacion_id']] ??= ['habitacion_id' => $r['habitacion_id'], 'numero' => $r['numero'], 'hotel_codigo' => $r['hotel_codigo']] + $vacio + ['detalle' => []];
            $sumar($porPieza[$r['habitacion_id']], $r);
            $porPieza[$r['habitacion_id']]['detalle'][] = $r;
        }
        foreach ($sinDato as $s) {
            $totales['inspecciones_sin_dato']++;
            $porDia[$s['fecha']] ??= ['fecha' => $s['fecha']] + $vacio;
            $porDia[$s['fecha']]['inspecciones_sin_dato']++;
            $porPieza[$s['habitacion_id']] ??= ['habitacion_id' => $s['habitacion_id'], 'numero' => $s['numero'], 'hotel_codigo' => $s['hotel_codigo']] + $vacio + ['detalle' => []];
            $porPieza[$s['habitacion_id']]['inspecciones_sin_dato']++;
        }

        ksort($porDia);
        $porPieza = array_values($porPieza);
        usort($porPieza, static fn (array $a, array $b): int => [$a['hotel_codigo'], $a['numero']] <=> [$b['hotel_codigo'], $b['numero']]);

        return ['totales' => $totales, 'por_dia' => array_values($porDia), 'por_pieza' => $porPieza];
    }

    /**
     * Las tres hojas del Excel del reporte: por día, por pieza y el detalle de cada registro.
     *
     * @return array<string, list<list<string|int|float|null>>>
     */
    public function hojasReporte(string $desde, string $hasta, string $hotel = 'ambos'): array
    {
        $rep = $this->reporte($desde, $hasta, $hotel);
        $encabezado = ['Entregadas en pre-entrega', 'Adicionales', 'Entregadas (total)', 'Recuperadas por Aseo', 'Diferencia', 'Inspecciones sin dato'];
        $cifras = static fn (array $f): array => [
            $f['entregadas_pre_entrega'], $f['adicionales'], $f['entregadas'], $f['recuperadas'], $f['diferencia'], $f['inspecciones_sin_dato'],
        ];
        $fecha = static fn (string $iso): string => implode('/', array_reverse(explode('-', $iso)));
        $hotelNombre = static fn (string $c): string => $c === 'inn' ? 'Atan INN' : 'Atankalama';

        $dias = [array_merge(['Fecha'], $encabezado)];
        foreach ($rep['por_dia'] as $d) {
            $dias[] = array_merge([$fecha($d['fecha'])], $cifras($d));
        }
        $dias[] = array_merge(['TOTAL'], $cifras($rep['totales']));

        $piezas = [array_merge(['Hotel', 'Habitación'], $encabezado)];
        $detalle = [['Fecha', 'Hora', 'Hotel', 'Habitación', 'Registro', 'Toallas', 'Persona', '¿Cuenta?']];
        foreach ($rep['por_pieza'] as $p) {
            $piezas[] = array_merge([$hotelNombre($p['hotel_codigo']), $p['numero']], $cifras($p));
            foreach ($p['detalle'] as $r) {
                $detalle[] = [
                    $fecha($r['fecha']), $r['hora'], $hotelNombre($p['hotel_codigo']), $p['numero'],
                    self::nombreTipo($r['tipo']), $r['cantidad'], $r['persona'], $r['cuenta'] ? 'Sí' : 'No (la reemplazó otra del mismo día)',
                ];
            }
        }

        return ['Por día' => $dias, 'Por pieza' => $piezas, 'Detalle' => $detalle];
    }

    public static function nombreTipo(string $tipo): string
    {
        return match ($tipo) {
            'pre_entrega' => 'Pre-entrega (Recepción)',
            'adicionales' => 'Adicionales (Recepción)',
            default => 'Recuperadas (inspección)',
        };
    }

    /**
     * @param array<string, mixed> $f
     * @return array<string, mixed>
     */
    private function registro(array $f, string $tipo, int $cantidad, bool $cuenta): array
    {
        $creado = (string) $f['created_at'];
        return [
            'tipo' => $tipo,
            'habitacion_id' => (int) $f['habitacion_id'],
            'numero' => (string) $f['numero'],
            'hotel_codigo' => (string) $f['hotel_codigo'],
            'cantidad' => $cantidad,
            'persona' => $f['persona'] !== null ? (string) $f['persona'] : null,
            'created_at' => $creado,
            'fecha' => Fechas::fechaLocalDeUtc($creado),
            'hora' => Fechas::horaMinutoLocalDeUtc($creado),
            'cuenta' => $cuenta,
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
