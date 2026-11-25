<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;
use Atankalama\Limpieza\Models\AlertaActiva;
use Atankalama\Limpieza\Models\BitacoraAlerta;

final class AlertasService
{
    public const CONFIG_DEFAULTS = [
        'margen_seguridad_minutos' => '15',
        'fin_turno_anticipo_minutos' => '30',
        'recalculo_intervalo_minutos' => '15',
        'tiempo_fallback_nueva_habitacion' => '30',
        // Reportes — comparación con el grupo (docs/kpis-sueldos.md, Nivel 3). Misma bolsa de
        // config que los umbrales predictivos para reutilizar Ajustes → Alertas y su endpoint.
        'reportes_sigma_amarillo'  => '1',   // hasta 1σ de desviación = en línea; 1–2σ = atención
        'reportes_sigma_rojo'      => '2',   // más de 2σ del lado de alerta = fuera de rango
        'reportes_min_datos'       => '10',  // piezas mínimas en el período para recibir semáforo y entrar al promedio
        'reportes_meta_cobertura'  => '90',  // % de cobertura de auditoría objetivo de la sección (Supervisora)
        'reportes_meta_rechazo'    => '5',   // % de rechazo máximo aceptable de la sección
        'reportes_meta_aprobacion' => '95',  // % de aprobación a la primera objetivo de la sección
        // v7.29, Reportes → Operaciones → Tickets (TicketsReporteService): el alza del comparativo y la muestra
        // mínima, que usan también «pocos datos» (hotel × lugar), «Reincidente» (por pieza o área) y el correo.
        'reportes_tickets_alza_pct'    => '50', // % de alza en tickets por día contra el período anterior
        'reportes_tickets_min_muestra' => '5',  // tickets mínimos para comparar o para sacar un promedio
    ];

    /**
     * Levanta una alerta. Si ya existe una activa del mismo tipo + dedupe key, no la duplica:
     * le actualiza título, descripción y contexto con los datos de ahora (si no, la supervisora
     * seguía viendo «le quedan 6 habitaciones» cuando quedaban 2).
     *
     * @param array<string, mixed> $contexto
     */
    public function levantar(
        string $tipo,
        string $titulo,
        string $descripcion,
        array $contexto = [],
        ?int $hotelId = null,
        ?string $dedupeKey = null,
    ): AlertaActiva {
        if (!in_array($tipo, AlertaActiva::TIPOS_VALIDOS, true)) {
            throw new AlertasException('TIPO_INVALIDO', "Tipo de alerta inválido: {$tipo}.", 400);
        }
        $prioridad = AlertaActiva::PRIORIDAD_POR_TIPO[$tipo];

        if ($dedupeKey !== null) {
            $existente = $this->buscarActivaPorDedupe($tipo, $dedupeKey);
            if ($existente !== null) {
                $json = json_encode($contexto + ['_dedupe' => $dedupeKey], JSON_UNESCAPED_UNICODE);
                Database::execute(
                    'UPDATE #__alertas_activas SET titulo = ?, descripcion = ?, contexto_json = ? WHERE id = ?',
                    [$titulo, $descripcion, $json, $existente->id]
                );
                $fila = Database::fetchOne('SELECT * FROM #__alertas_activas WHERE id = ?', [$existente->id]);
                if ($fila !== null) {
                    return AlertaActiva::desdeFila($fila);
                }
                // Otra petición la resolvió entre la búsqueda y la relectura (el cron frente al
                // recálculo al completar): se levanta de nuevo abajo. Antes desdeFila(null) lanzaba
                // un TypeError y cortaba el recálculo del resto del equipo.
            }
        }

        $contextoConKey = $contexto;
        if ($dedupeKey !== null) {
            $contextoConKey['_dedupe'] = $dedupeKey;
        }
        $json = $contextoConKey === [] ? null : json_encode($contextoConKey, JSON_UNESCAPED_UNICODE);

        Database::execute(
            'INSERT INTO #__alertas_activas (tipo, prioridad, titulo, descripcion, contexto_json, hotel_id) VALUES (?, ?, ?, ?, ?, ?)',
            [$tipo, $prioridad, $titulo, $descripcion, $json, $hotelId]
        );
        $id = Database::lastInsertId();

        Database::execute(
            'INSERT INTO #__bitacora_alertas (tipo, prioridad, titulo, descripcion, contexto_json, hotel_id, levantada_at) VALUES (?, ?, ?, ?, ?, ?, strftime(\'%Y-%m-%dT%H:%M:%fZ\', \'now\'))',
            [$tipo, $prioridad, $titulo, $descripcion, $json, $hotelId]
        );

        Logger::info('alertas', 'alerta levantada', [
            'id' => $id, 'tipo' => $tipo, 'prioridad' => $prioridad, 'hotel_id' => $hotelId,
        ]);

        $fila = Database::fetchOne('SELECT * FROM #__alertas_activas WHERE id = ?', [$id]);
        return AlertaActiva::desdeFila($fila);
    }

    public function resolver(int $alertaId, string $resolucion, ?int $usuarioId = null, ?string $accion = null): void
    {
        if (!in_array($resolucion, [
            BitacoraAlerta::RESOLUCION_AUTO,
            BitacoraAlerta::RESOLUCION_ACCION_USUARIO,
            BitacoraAlerta::RESOLUCION_DESCARTADA,
        ], true)) {
            throw new AlertasException('RESOLUCION_INVALIDA', "Resolución inválida: {$resolucion}.", 400);
        }
        $alerta = Database::fetchOne('SELECT * FROM #__alertas_activas WHERE id = ?', [$alertaId]);
        if ($alerta === null) {
            return;
        }
        Database::execute('DELETE FROM #__alertas_activas WHERE id = ?', [$alertaId]);

        // Cerrar la fila de bitácora que corresponde a ESTA alerta. Si la alerta tiene
        // dedupe key (p.ej. "saltada:5"), se acota por ella —misma semántica que
        // buscarActivaPorDedupe— para no cerrar por error la bitácora de otra alerta del
        // mismo tipo que siga activa (dos habitaciones saltadas/rechazadas a la vez, cada
        // una con su dedupe). Sin dedupe se mantiene el comportamiento histórico (la más
        // reciente sin resolver del tipo). Se resuelve por id (SELECT + UPDATE) en vez de
        // un subselect sobre la misma tabla, lo que además esquiva la restricción 1093 de
        // MariaDB (UPDATE con subquery a la tabla que se actualiza).
        $sql = "SELECT id FROM #__bitacora_alertas WHERE tipo = ? AND resuelta_at IS NULL";
        $params = [$alerta['tipo']];
        $dedupeKey = $this->extraerDedupe($alerta['contexto_json'] ?? null);
        if ($dedupeKey !== null) {
            $sql .= ' AND contexto_json LIKE ?';
            $params[] = '%"_dedupe":"' . $dedupeKey . '"%';
        }
        $sql .= ' ORDER BY levantada_at DESC, id DESC LIMIT 1';
        $bitacora = Database::fetchOne($sql, $params);
        if ($bitacora !== null) {
            Database::execute(
                "UPDATE #__bitacora_alertas
                    SET resuelta_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now'),
                        resolucion = ?,
                        resuelta_por = ?,
                        accion_tomada = ?
                  WHERE id = ?",
                [$resolucion, $usuarioId, $accion, (int) $bitacora['id']]
            );
        }

        Logger::info('alertas', 'alerta resuelta', [
            'id' => $alertaId, 'tipo' => $alerta['tipo'], 'resolucion' => $resolucion,
        ]);
    }

    /**
     * Resuelve cualquier alerta activa que matchee tipo + dedupeKey.
     */
    public function resolverPorDedupe(string $tipo, string $dedupeKey, string $resolucion = BitacoraAlerta::RESOLUCION_AUTO): void
    {
        $existente = $this->buscarActivaPorDedupe($tipo, $dedupeKey);
        if ($existente !== null) {
            $this->resolver($existente->id, $resolucion);
        }
    }

    /** @return list<AlertaActiva> */
    public function listarActivas(?string $hotelCodigo = null, ?int $limit = null): array
    {
        $sql = 'SELECT a.* FROM #__alertas_activas a';
        $params = [];
        if ($hotelCodigo !== null && $hotelCodigo !== 'ambos') {
            $sql .= ' LEFT JOIN #__hoteles h ON h.id = a.hotel_id WHERE (h.codigo = ? OR a.hotel_id IS NULL)';
            $params[] = $hotelCodigo;
        }
        $sql .= ' ORDER BY a.prioridad ASC, a.created_at DESC';
        if ($limit !== null && $limit > 0) {
            $sql .= ' LIMIT ' . (int) $limit;
        }
        $filas = Database::fetchAll($sql, $params);
        return array_map(static fn(array $f) => AlertaActiva::desdeFila($f), $filas);
    }

    /** @return array{top: list<array<string,mixed>>, total: int} */
    public function bandejaTop(?string $hotelCodigo = null, int $top = 5): array
    {
        $activas = $this->listarActivas($hotelCodigo);
        $total = count($activas);
        $topItems = array_slice($activas, 0, $top);
        return [
            'top' => array_map(static fn(AlertaActiva $a) => $a->toArray(), $topItems),
            'total' => $total,
        ];
    }

    public function obtener(int $id): ?AlertaActiva
    {
        $fila = Database::fetchOne('SELECT * FROM #__alertas_activas WHERE id = ?', [$id]);
        return $fila === null ? null : AlertaActiva::desdeFila($fila);
    }

    /** @return list<array<string, mixed>> */
    public function listarBitacora(?string $tipo = null, int $limit = 100): array
    {
        $sql = 'SELECT * FROM #__bitacora_alertas';
        $params = [];
        if ($tipo !== null) {
            $sql .= ' WHERE tipo = ?';
            $params[] = $tipo;
        }
        // LIMIT inline (entero validado): los prepares nativos de MySQL rechazan 'LIMIT ?'.
        $sql .= ' ORDER BY levantada_at DESC LIMIT ' . (int) $limit;
        return Database::fetchAll($sql, $params);
    }

    // ----- Configuración -----

    public function obtenerConfig(string $clave): string
    {
        $fila = Database::fetchOne('SELECT valor FROM #__alertas_config WHERE clave = ?', [$clave]);
        if ($fila !== null) {
            return (string) $fila['valor'];
        }
        return self::CONFIG_DEFAULTS[$clave] ?? '';
    }

    public function obtenerConfigInt(string $clave): int
    {
        return (int) $this->obtenerConfig($clave);
    }

    /** @return array<string, string> */
    public function listarConfig(): array
    {
        $filas = Database::fetchAll('SELECT clave, valor FROM #__alertas_config');
        $persistidas = [];
        foreach ($filas as $f) {
            $persistidas[(string) $f['clave']] = (string) $f['valor'];
        }
        return array_merge(self::CONFIG_DEFAULTS, $persistidas);
    }

    public function actualizarConfig(string $clave, string $valor, int $usuarioId): void
    {
        $existente = Database::fetchOne('SELECT clave FROM #__alertas_config WHERE clave = ?', [$clave]);
        if ($existente === null) {
            Database::execute(
                'INSERT INTO #__alertas_config (clave, valor, updated_by) VALUES (?, ?, ?)',
                [$clave, $valor, $usuarioId]
            );
        } else {
            Database::execute(
                "UPDATE #__alertas_config SET valor = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now'), updated_by = ? WHERE clave = ?",
                [$valor, $usuarioId, $clave]
            );
        }
        Logger::audit($usuarioId, 'alertas.config_actualizar', 'alertas_config', null, [
            'clave' => $clave, 'valor' => $valor,
        ]);
    }

    private function buscarActivaPorDedupe(string $tipo, string $dedupeKey): ?AlertaActiva
    {
        $needle = '"_dedupe":"' . $dedupeKey . '"';
        $fila = Database::fetchOne(
            'SELECT * FROM #__alertas_activas WHERE tipo = ? AND contexto_json LIKE ? LIMIT 1',
            [$tipo, '%' . $needle . '%']
        );
        return $fila === null ? null : AlertaActiva::desdeFila($fila);
    }

    /**
     * Extrae la dedupe key ('_dedupe') del contexto_json de una alerta, o null si la
     * alerta no la tiene (se levantó sin dedupeKey).
     */
    private function extraerDedupe(?string $contextoJson): ?string
    {
        if ($contextoJson === null || $contextoJson === '') {
            return null;
        }
        $datos = json_decode($contextoJson, true);
        if (is_array($datos) && isset($datos['_dedupe']) && is_string($datos['_dedupe'])) {
            return $datos['_dedupe'];
        }
        return null;
    }
}
