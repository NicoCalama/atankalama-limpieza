<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Helpers\ExcelExport;
use Atankalama\Limpieza\Helpers\Fechas;
use Atankalama\Limpieza\Models\Habitacion;

final class ReportesService
{
    // Una sola definición en toda la pestaña (v6.15, 30/09/2026): los KPIs de arriba, el detalle por
    // trabajadora, el resumen mensual y sus CSV salen de la FICHA (fichaTrabajadores) y de la sección
    // de inspección (seccionSupervisora). Antes cada bloque contaba a su manera y la misma pantalla
    // mostraba cifras distintas para lo mismo (créditos sin la escalera 100/50/0, piezas distintas en
    // vez de limpiezas, rechazo con el cierre automático en el total). Ver docs/kpis-sueldos.md.

    /**
     * Texto de cada estado de «Inspecciones pendientes al corte» (pantalla, CSV y correo diario).
     * 'sin_inspeccion' = la supervisora marcó «No se pudo inspeccionar» (v7.11); en los reportes se llama
     * «Sin inspección» y lleva el motivo entre paréntesis (textoEstadoPendiente()).
     */
    public const ESTADOS_PENDIENTE = [
        'sin_auditar'         => 'Sin inspeccionar',
        'aprobada_automatica' => 'Sin inspeccionar (la aprobó el sistema)',
        'sin_inspeccion'      => 'Sin inspección',
        'auditada_tarde'      => 'Inspeccionada fuera de plazo',
    ];

    /**
     * Texto de una fila de «Inspecciones pendientes al corte»: el de ESTADOS_PENDIENTE y, si trae motivo
     * («Sin inspección», v7.11), el motivo entre paréntesis: «Sin inspección (Huésped en la pieza)».
     *
     * @param array{estado_auditoria: string, motivo?: ?string} $pendiente
     */
    public static function textoEstadoPendiente(array $pendiente): string
    {
        $texto = self::ESTADOS_PENDIENTE[$pendiente['estado_auditoria']] ?? $pendiente['estado_auditoria'];
        $motivo = $pendiente['motivo'] ?? null;
        return ($motivo !== null && $motivo !== '') ? "{$texto} ({$motivo})" : $texto;
    }

    /** @return array<string, mixed> */
    public function kpis(string $desde, string $hasta, string $hotel, ?int $usuarioId = null): array
    {
        return $this->reporteKpis($desde, $hasta, $hotel, $usuarioId, false)['kpis'];
    }

    /**
     * Lo que pinta el bloque de arriba de Reportes en UN cálculo de la ficha: los 7 KPIs (del equipo o
     * de la trabajadora filtrada), el detalle por trabajadora y la lista del selector.
     *
     * @return array{kpis: array<string, mixed>, por_trabajadora: list<array<string, mixed>>, trabajadoras: list<array{usuario_id:int, nombre:string}>, por_hora: bool}
     */
    public function reporteKpis(string $desde, string $hasta, string $hotel, ?int $usuarioId = null, bool $conDetalle = true): array
    {
        $ficha   = $this->fichaTrabajadores($desde, $hasta, $hotel);
        $config  = $this->configReportes();
        $seccion = $usuarioId === null ? $this->seccionSupervisora($desde, $hasta, $hotel) : null;

        $porTrabajadora = [];
        if ($conDetalle) {
            foreach ($ficha as $t) {
                $porTrabajadora[] = [
                    'usuario_id'      => (int) $t['usuario_id'],
                    'nombre'          => $t['nombre'],
                    'jornada'         => $t['jornada'],
                    'dias_trabajados' => (int) $t['dias_trabajados'],
                    'horas_aseo'      => $t['horas_aseo'],
                    'kpis'            => $this->armarKpis($ficha, null, $desde, $hasta, $hotel, (int) $t['usuario_id'], $config),
                ];
            }
        }

        return [
            'kpis'            => $this->armarKpis($ficha, $seccion, $desde, $hasta, $hotel, $usuarioId, $config),
            'por_trabajadora' => $porTrabajadora,
            'trabajadoras'    => $this->listaTrabajadoras($ficha),
            'por_hora'        => BonoAseoService::periodoPorHora($desde),
        ];
    }

    /**
     * Quienes tuvieron algo en el período según la ficha: limpiezas, créditos (también de áreas
     * comunes), rechazos o piezas asignadas. Las limpiezas del atajo «Marcar limpia» (sin ítems
     * marcados) no cuentan como trabajo: la supervisora que lo usa no aparece como trabajadora.
     *
     * @return list<array{usuario_id:int, nombre:string}>
     */
    public function trabajadoras(string $desde, string $hasta, string $hotel): array
    {
        return $this->listaTrabajadoras($this->fichaTrabajadores($desde, $hasta, $hotel));
    }

    /**
     * Resumen mensual por trabajador = la ficha del mes (mismo cálculo, mismos números):
     *   habitaciones  = piezas de huésped que quedaron bien, una por limpieza (pieza · día · franja · vuelta);
     *   rechazadas    = piezas que le rechazaron (siguen rechazadas para ella la rehaga quien la rehaga);
     *   creditos      = créditos aprobados con la escalera 100/50/0 de jefatura, incluidas áreas comunes;
     *   creditos_asignados / eficiencia_pct = lo asignado del checklist vigente y créditos de piezas ÷ asignados;
     *   dias_trabajados = días con al menos una asignación (ver fichaTrabajadores); jornada = completa/parcial/null.
     * Es el «CRÉDITOS TOTAL» que usa sueldos.
     *   limpiadas     = habitaciones + rechazadas: todo lo que limpió, haya quedado bien o no (pedido de
     *                   Nicolás, 04/10/2026). Informativo: el bono sigue calculándose con hab. hechas.
     * Más las columnas de la planilla «KPI ASEO» de RRHH con el corte del mes (BonoAseoService::calcular, y
     * desde noviembre de 2026 calcularPorHora sobre las horas en Aseo de la ficha):
     *   hab. hechas = habitaciones (las que quedaron bien); observaciones = casillas del checklist que el
     *   auditor le desmarcó (decisión de Nicolás, 01/10/2026). Ver docs/kpis-sueldos.md.
     *
     * @return list<array<string, mixed>>
     */
    public function resumenMensual(int $anio, int $mes, string $hotel, ?float $corte = null): array
    {
        $desde = sprintf('%04d-%02d-01', $anio, $mes);
        $hasta = date('Y-m-t', strtotime($desde));
        $corte ??= (new BonoAseoService())->corteDelMes($anio, $mes)['valor'];
        $porHora = BonoAseoService::esPorHora($anio, $mes);

        return array_map(static function (array $t) use ($corte, $porHora): array {
            $observaciones = (int) $t['items_observados'];
            return [
                'usuario_id'         => (int) $t['usuario_id'],
                'rut'                => $t['rut'],
                'nombre'             => (string) $t['nombre'],
                'jornada'            => $t['jornada'],
                'dias_trabajados'    => (int) $t['dias_trabajados'],
                'horas_aseo'         => $t['horas_aseo'],
                'habitaciones'       => (int) $t['habitaciones'],
                'rechazadas'         => (int) $t['rechazadas_hab'],
                'limpiadas'          => (int) $t['habitaciones'] + (int) $t['rechazadas_hab'],
                'observaciones'      => $observaciones,
                'creditos'           => (int) $t['creditos'],
                'creditos_asignados' => (int) $t['esperado_creditos'],
                'eficiencia_pct'     => $t['eficiencia_pct'],
                'bono'               => $porHora
                    ? BonoAseoService::calcularPorHora(
                        (int) $t['habitaciones'],
                        $t['horas_aseo']['minutos_aseo'] ?? null,
                        $t['horas_aseo']['minutos_extras'] ?? 0,
                        $observaciones,
                        $corte
                    )
                    : BonoAseoService::calcular((int) $t['habitaciones'], (int) $t['dias_trabajados'], $t['jornada'], $observaciones, $corte),
            ];
        }, $this->fichaTrabajadores($desde, $hasta, $hotel));
    }

    /** @return list<array<string, mixed>> */
    public function kpisPorTrabajadora(string $desde, string $hasta, string $hotel): array
    {
        return $this->reporteKpis($desde, $hasta, $hotel)['por_trabajadora'];
    }

    public function exportarCsv(string $desde, string $hasta, string $hotel, ?int $usuarioId = null): string
    {
        $reporte        = $this->reporteKpis($desde, $hasta, $hotel, $usuarioId, $usuarioId === null);
        $kpis           = $reporte['kpis'];
        $porTrabajadora = $reporte['por_trabajadora'];
        $porHora        = $reporte['por_hora'];

        $hotelLabel = match ($hotel) {
            '1_sur' => 'Atankalama',
            'inn'   => 'Atan INN',
            default => 'Ambos hoteles',
        };

        $rows = [];

        $rows[] = ['Reporte KPIs Limpieza Hotelera', 'Atankalama Corp'];
        $rows[] = ['Hotel', $hotelLabel, 'Período', "{$desde} al {$hasta}"];
        $rows[] = ['Generado', date('d/m/Y H:i:s')];
        $rows[] = [];
        $rows[] = ['RESUMEN DE KPIs'];
        $rows[] = ['KPI', 'Valor', 'Unidad', 'Meta', 'Estado', 'Contexto'];

        foreach ($this->kpiMetadata() as $clave => $titulo) {
            $k = $kpis[$clave];
            $rows[] = [
                $titulo,
                $k['valor'] ?? '',
                $k['unidad'] ?? '',
                $k['meta'] ?? '',
                $this->estadoLabel($k['estado'] ?? 'sin_datos'),
                $k['contexto'] ?? '',
            ];
        }

        if (!empty($porTrabajadora)) {
            $rows[] = [];
            $rows[] = ['DETALLE POR TRABAJADORA'];
            $rows[] = array_merge(
                ['Trabajadora', 'Jornada', 'Días trabajados', 'Rechazo (%)', 'Eficiencia (%)', 'Créditos', 'Aprob. 1ª (%)'],
                $porHora ? ['Productiv. (hab/hora)', 'Horas en Aseo'] : ['Productiv. (hab/día)'],
                ['Desmarcados (%)']
            );
            foreach ($porTrabajadora as $t) {
                $k = $t['kpis'];
                $rows[] = array_merge(
                    [
                        $t['nombre'],
                        self::jornadaLabel($t['jornada']),
                        $t['dias_trabajados'],
                        $k['tasa_rechazo']['valor'] ?? '',
                        $k['eficiencia']['valor'] ?? '',
                        $k['creditos']['valor'] ?? '',
                        $k['aprobacion_primera']['valor'] ?? '',
                        $k['productividad']['valor'] ?? '',
                    ],
                    $porHora ? [$t['horas_aseo']['aseo'] ?? self::etiquetaHoras($t['horas_aseo']['estado'] ?? null)] : [],
                    [$k['tasa_desmarcados']['valor'] ?? '']
                );
            }
        }

        // BOM UTF-8 para que Excel abra correctamente con tildes
        $output = "\xEF\xBB\xBF";
        foreach ($rows as $row) {
            $cols = array_map(
                // Mismo saneo que el Excel: un nombre o número que empieza con = + - @ no se ejecuta como fórmula.
                fn ($cell) => '"' . str_replace('"', '""', (string) ExcelExport::neutralizarFormula($cell)) . '"',
                $row
            );
            $output .= implode(';', $cols) . "\r\n";
        }
        return $output;
    }

    /**
     * Resumen mensual de auditorías por auditor (supervisora / recepción).
     *
     * observaciones = casillas del checklist que ese auditor desmarcó en sus inspecciones del mes
     * (en aprobadas con observación y en rechazadas): lo mismo que «Observ.» de los trabajadores,
     * contado desde quien inspecciona (pedido de Nicolás, 04/10/2026). Una ejecución tiene una sola
     * auditoría (inmutable), así que cada casilla desmarcada se le cuenta a un solo auditor.
     *
     * recepcion_aprobadas / recepcion_rechazadas = inspección pre-entrega (v7): de las piezas que aprobó,
     * las que Recepción aprobó y no aprobó para entregar en el mes (recepcionPorSupervisora()), y
     * recepcion_calidad_pct su calidad (calidadRecepcionPct()). Las re-limpiezas de un NO no cuentan como
     * inspecciones (sinRelimpieza()).
     *
     * sin_inspeccion = piezas que marcó «No se pudo inspeccionar» (v7.11; en los reportes, «Sin
     * inspección»). No son inspecciones: no entran a total ni a aprobadas, van solo en su columna.
     *
     * @return list<array{usuario_id:int, nombre:string, total:int, aprobadas:int, aprobadas_observacion:int, rechazadas:int, sin_inspeccion:int, observaciones:int, recepcion_aprobadas:int, recepcion_rechazadas:int, recepcion_calidad_pct:?float}>
     */
    public function resumenMensualAuditores(int $anio, int $mes, string $hotel): array
    {
        $desde = sprintf('%04d-%02d-01', $anio, $mes);
        $hasta = date('Y-m-t', strtotime($desde));
        $params = Fechas::rangoUtc($desde, $hasta);
        $hotelCond = $this->hotelCond($hotel, $params);

        $filas = Database::fetchAll(
            "SELECT u.id AS usuario_id,
                    u.nombre,
                    SUM(CASE WHEN a.veredicto <> 'sin_inspeccion' THEN 1 ELSE 0 END) AS total,
                    SUM(CASE WHEN a.veredicto IN ('aprobado', 'aprobado_automatico') THEN 1 ELSE 0 END) AS aprobadas,
                    SUM(CASE WHEN a.veredicto='aprobado_con_observacion' THEN 1 ELSE 0 END) AS aprobadas_observacion,
                    SUM(CASE WHEN a.veredicto='rechazado' THEN 1 ELSE 0 END) AS rechazadas,
                    SUM(CASE WHEN a.veredicto='sin_inspeccion' THEN 1 ELSE 0 END) AS sin_inspeccion,
                    SUM(COALESCE(d.n, 0)) AS observaciones
               FROM #__auditorias a
               JOIN #__usuarios u ON u.id = a.auditor_id
               JOIN #__habitaciones h ON h.id = a.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
          LEFT JOIN (SELECT ejecucion_id, COUNT(*) AS n
                       FROM #__ejecuciones_items
                      WHERE desmarcado_por_auditor = 1
                      GROUP BY ejecucion_id) d ON d.ejecucion_id = a.ejecucion_id
              WHERE a.created_at >= ? AND a.created_at < ?
                AND " . self::sinRelimpieza('a.ejecucion_id') . "
                    {$hotelCond}
              GROUP BY u.id, u.nombre
              ORDER BY u.nombre",
            $params
        );

        $filas = array_map(static fn (array $f): array => [
            'usuario_id'            => (int) $f['usuario_id'],
            'nombre'                => (string) $f['nombre'],
            'total'                 => (int) $f['total'],
            'aprobadas'             => (int) $f['aprobadas'],
            'aprobadas_observacion' => (int) $f['aprobadas_observacion'],
            'rechazadas'            => (int) $f['rechazadas'],
            'sin_inspeccion'        => (int) $f['sin_inspeccion'],
            'observaciones'         => (int) $f['observaciones'],
        ], $filas);

        // Columna «Recepción» (inspección pre-entrega, v7): de las piezas que aprobó, cuántas aprobó y
        // cuántas rechazó Recepción en el mes. Quien solo tiene eso en el mes entra igual (ordenado por nombre).
        $filas = $this->conRecepcion($filas, $this->recepcionPorSupervisora($desde, $hasta, $hotel), [
            'total' => 0, 'aprobadas' => 0, 'aprobadas_observacion' => 0, 'rechazadas' => 0, 'sin_inspeccion' => 0,
            'observaciones' => 0,
        ]);
        usort($filas, static fn (array $a, array $b): int => strcmp((string) $a['nombre'], (string) $b['nombre']));
        return $filas;
    }

    /**
     * Excel del resumen mensual (un solo archivo — pedido de Nicolás, 04/10/2026):
     *   «Aseo»         = el resumen por trabajador con el hotel elegido (mismos números que la pantalla;
     *                    se llamaba «Trabajadores» hasta la v7.14);
     *   «Supervisores» = las inspecciones del mes SIEMPRE con los dos hoteles: un bloque por hotel y
     *                    uno con el total, sin importar el filtro de hotel;
     *   «Recepción»    = la producción de la inspección pre-entrega por recepcionista (v7.1), igual que
     *                    «Supervisores»: un bloque por hotel y el total.
     *
     * @return array<string, list<list<string|int|float|null>>> nombre de la pestaña → filas
     */
    public function hojasMensual(int $anio, int $mes, string $hotel): array
    {
        return [
            'Aseo'         => $this->filasMensualTrabajadores($anio, $mes, $hotel),
            'Supervisores' => $this->filasMensualSupervisores($anio, $mes),
            'Recepción'    => $this->filasMensualRecepcion($anio, $mes),
        ];
    }

    /**
     * Pestaña «Recepción» (v7.1): la producción de la inspección pre-entrega por recepcionista
     * (RevisionEntregaService::produccionPorRecepcionista, una por limpieza), como «Supervisores»: un
     * bloque por hotel y uno con el total, sin importar el filtro de hotel.
     *
     * @return list<list<string|int|float|null>>
     */
    private function filasMensualRecepcion(int $anio, int $mes): array
    {
        $desde = sprintf('%04d-%02d-01', $anio, $mes);
        $hasta = date('Y-m-t', strtotime($desde));
        $revisiones = new RevisionEntregaService();

        $rows = [];
        $rows[] = ['Inspección pre-entrega por recepcionista (una por limpieza)', 'Atankalama Corp'];
        $rows[] = ['Mes', self::nombreMes($anio, $mes)];
        $rows[] = ['Generado', date('d/m/Y H:i:s')];

        foreach (['1_sur' => 'ATANKALAMA', 'inn' => 'ATAN INN', 'ambos' => 'TOTAL AMBOS HOTELES'] as $hotel => $titulo) {
            $rows[] = [];
            $rows[] = [$titulo];
            $rows[] = ['Recepcionista', 'Inspecciones', 'Aprobadas (SÍ)', 'No aprobadas (NO)', '% NO'];

            $filas = $revisiones->produccionPorRecepcionista($desde, $hasta, $hotel);
            if ($filas === []) {
                $rows[] = ['Sin inspecciones pre-entrega en el mes'];
                continue;
            }
            $tot = [0, 0, 0];
            foreach ($filas as $f) {
                $rows[] = [$f['nombre'], $f['inspecciones'], $f['si'], $f['no'], $f['pct_no'] ?? ''];
                $tot[0] += $f['inspecciones'];
                $tot[1] += $f['si'];
                $tot[2] += $f['no'];
            }
            $rows[] = ['TOTAL', ...$tot, $this->pct($tot[2], $tot[0]) ?? ''];
        }

        return $rows;
    }

    /** @return list<list<string|int|float|null>> */
    private function filasMensualSupervisores(int $anio, int $mes): array
    {
        $rows = [];
        $rows[] = ['Resumen mensual de inspecciones por inspector', 'Atankalama Corp'];
        $rows[] = ['Mes', self::nombreMes($anio, $mes)];
        $rows[] = ['Generado', date('d/m/Y H:i:s')];

        foreach (['1_sur' => 'ATANKALAMA', 'inn' => 'ATAN INN', 'ambos' => 'TOTAL AMBOS HOTELES'] as $hotel => $titulo) {
            $rows[] = [];
            $rows[] = [$titulo];
            $rows[] = [
                'Inspector', 'Total inspeccionadas', 'Aprobadas', 'Aprobadas con observación', 'Rechazadas',
                // v7.11: «No se pudo inspeccionar» (no cuenta en el total, que son las inspeccionadas).
                'Sin inspección', 'Observaciones',
                // Inspección pre-entrega (v7): de las piezas que aprobó, lo que aprobó y rechazó Recepción, y su calidad.
                'Recepción: aprobadas', 'Recepción: rechazadas', 'Recepción: calidad %',
            ];

            $filas = $this->resumenMensualAuditores($anio, $mes, $hotel);
            if ($filas === []) {
                $rows[] = ['Sin inspecciones en el mes'];
                continue;
            }
            $tot = [0, 0, 0, 0, 0, 0, 0, 0];
            foreach ($filas as $f) {
                $valores = [
                    $f['total'], $f['aprobadas'], $f['aprobadas_observacion'], $f['rechazadas'], $f['sin_inspeccion'],
                    $f['observaciones'], $f['recepcion_aprobadas'], $f['recepcion_rechazadas'],
                ];
                $rows[] = [$f['nombre'], ...$valores, $f['recepcion_calidad_pct'] ?? ''];
                foreach ($valores as $i => $v) {
                    $tot[$i] += $v;
                }
            }
            // La calidad del total sale de los SÍ y NO sumados (no es el promedio de las calidades).
            $rows[] = ['TOTAL', ...$tot, self::calidadRecepcionPct($tot[6], $tot[7]) ?? ''];
        }

        return $rows;
    }

    /**
     * Pestaña «Aseo» del resumen mensual (mismos números que la pantalla y que la ficha del mes).
     *
     * @return list<list<string|int|float|null>>
     */
    private function filasMensualTrabajadores(int $anio, int $mes, string $hotel): array
    {
        $corte = (new BonoAseoService())->corteDelMes($anio, $mes)['valor'];
        $porHora = BonoAseoService::esPorHora($anio, $mes);
        $filas = $this->resumenMensual($anio, $mes, $hotel, $corte);

        $hotelLabel = match ($hotel) {
            '1_sur' => 'Atankalama',
            'inn'   => 'Atan INN',
            default => 'Ambos hoteles',
        };

        $rows = [];
        $rows[] = ['Resumen mensual de limpieza por trabajador', 'Atankalama Corp'];
        $rows[] = ['Hotel', $hotelLabel, 'Mes', self::nombreMes($anio, $mes)];
        // Las filas previas al encabezado son siempre 5: el encabezado va en la fila 5 en los dos cálculos.
        $rows[] = $porHora ? ['Corte hab./hora', $corte] : ['Corte hab./día', $corte, 'Jornada parcial', $corte / 2];
        $rows[] = ['Generado', date('d/m/Y H:i:s')];
        $rows[] = [];
        // Mismo orden que la planilla «KPI ASEO» de RRHH (hab. hechas → extras), con el RUT como llave.
        // «Hab. limpiadas» (hechas + rechazadas) va antes, como dato informativo: no entra al bono.
        $rows[] = array_merge(
            ['RUT', 'Trabajador', 'Jornada', 'Días trabajados', 'Hab. limpiadas', 'Hab. hechas'],
            // Desde noviembre, las horas de donde sale el número, para que RRHH pueda revisarlo.
            $porHora ? ['Horas de turno', 'Horas extras', 'Horas en otras áreas', 'Horas en Aseo', 'Act. por hora'] : ['Act. por día'],
            [
                'Observaciones', '% act. observadas', 'Eficacia (%)', '% logro', 'Factor de peso', 'KPIs Calidad (%)', 'Actividades extras',
                'Habitaciones rechazadas', 'Créditos obtenidos', 'Créditos asignados', 'Eficiencia (%)',
            ]
        );

        $totalDias = $totalLimp = $totalHab = $totalObs = $totalRec = $totalCre = $totalAsig = 0;
        $totalExtras = $totalHorasTurno = $totalHorasExtras = $totalHorasOtras = $totalHorasAseo = 0.0;
        foreach ($filas as $f) {
            $b = $f['bono'];
            $h = $f['horas_aseo'];
            $rows[] = array_merge(
                [$f['rut'], $f['nombre'], self::jornadaLabel($f['jornada']), $f['dias_trabajados'], $f['limpiadas'], $f['habitaciones']],
                $porHora
                    ? [$h['turno'] ?? '', $h['extras'] ?? '', $h['otras_areas'] ?? '', $h['aseo'] ?? self::etiquetaHoras($h['estado'] ?? null), $b['act_hora'] ?? '']
                    : [$b['act_dia'] ?? ''],
                [
                    $f['observaciones'],
                    $b['observadas_pct'] ?? '',
                    $b['eficacia_pct'] ?? '',
                    $b['logro_pct'] ?? '',
                    $b['factor_peso'] ?? '',
                    $b['resultado_pct'] ?? '',
                    $b['extras'] ?? '',
                    $f['rechazadas'],
                    $f['creditos'],
                    $f['creditos_asignados'],
                    $f['eficiencia_pct'] ?? '',
                ]
            );
            $totalHorasTurno  += (float) ($h['turno'] ?? 0);
            $totalHorasExtras += (float) ($h['extras'] ?? 0);
            $totalHorasOtras  += (float) ($h['otras_areas'] ?? 0);
            $totalHorasAseo   += (float) ($h['aseo'] ?? 0);
            $totalDias   += $f['dias_trabajados'];
            $totalLimp   += $f['limpiadas'];
            $totalHab    += $f['habitaciones'];
            $totalObs    += $f['observaciones'];
            $totalExtras += (float) ($b['extras'] ?? 0);
            $totalRec    += $f['rechazadas'];
            $totalCre    += $f['creditos'];
            $totalAsig   += $f['creditos_asignados'];
        }

        if (!empty($filas)) {
            // Los porcentajes y la eficiencia del total no se derivan de estas columnas (cada persona
            // tiene su base y su jornada; los créditos incluyen áreas comunes, lo asignado no): se dejan
            // vacíos antes que mostrar un cociente engañoso.
            $rows[] = [];
            $rows[] = array_merge(
                ['', 'TOTAL', '', $totalDias, $totalLimp, $totalHab],
                $porHora ? [round($totalHorasTurno, 2), round($totalHorasExtras, 2), round($totalHorasOtras, 2), round($totalHorasAseo, 2), ''] : [''],
                [$totalObs, '', '', '', '', '', round($totalExtras, 1), $totalRec, $totalCre, $totalAsig, '']
            );
        }

        return $rows;
    }

    /** Por qué una persona no tiene horas en Aseo, para la planilla (HorasAseoService). */
    private static function etiquetaHoras(?string $estado): string
    {
        return match ($estado) {
            HorasAseoService::ESTADO_SIN_JORNADA => 'Sin jornada',
            HorasAseoService::ESTADO_SIN_HORAS   => 'Sin horas',
            default                              => '',
        };
    }

    private static function nombreMes(int $anio, int $mes): string
    {
        $meses = [
            1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
            5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
            9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
        ];
        return "{$meses[$mes]} {$anio}";
    }

    /**
     * Reporte de auditorías pendientes al corte de las 23:50 de $fecha, separado por
     * turno (mañana/tarde, según la hora local de término de la limpieza — el corte
     * es 18:00). Sirve tanto para "hoy en curso" como para reconstruir un día pasado:
     * una ejecución cuenta como "no auditada a tiempo" si no tiene auditoría, o si la
     * tiene pero con created_at posterior al corte de ESE día (auditada tarde). Así un
     * día pasado no "se limpia" solo porque alguien la auditó al día siguiente. Ver
     * docs/decisiones.md y CLAUDE.md del hotel (reporte pedido por gerencia).
     *
     * Excluye áreas comunes (es_espacio_comun), igual que el resto de reportes.
     *
     * IMPORTANTE — piezas resueltas por Cloudbeds sin auditoría (CloudbedsSyncService,
     * decisión de negocio 2026-08-21: "Cloudbeds es la fuente madre del estado real"):
     * ese cron fuerza la habitación a aprobada/sucia SIN crear fila en `auditorias` ni
     * marcar la ejecución como 'auditada'. Sin este filtro, esas ejecuciones quedarían
     * "sin auditar" para siempre en el reporte aunque la pieza ya esté resuelta y
     * Recepción no la vea en la bandeja (bug detectado y confirmado con datos reales
     * el 2026-09-10). Por eso una ejecución sin auditoría real solo cuenta como
     * pendiente si la habitación SIGUE, ahora mismo, en completada_pendiente_auditoria
     * — igual que bandejaPendientes(). Si ya se resolvió por otra vía, se excluye del
     * todo (decisión confirmada con el usuario: no se cuenta ni se lista aparte).
     * Limitación conocida: para una fecha PASADA esto mira el estado ACTUAL de la
     * habitación, no el estado que tenía al corte de ese día — si Cloudbeds resuelve
     * una pieza recién días después, el reporte histórico de ese día ya no la mostrará.
     *
     * El cierre automático (aprobado_automatico, cron de las 15:50 y de las 23:55) NO es una
     * inspección: esas piezas salen como 'aprobada_automatica' (nadie la inspeccionó), no como
     * inspeccionadas a tiempo ni fuera de plazo (corregido el 30/09/2026, R5). Lo mismo «No se pudo
     * inspeccionar» (sin_inspeccion, v7.11): sale como 'sin_inspeccion', con su motivo en 'motivo'.
     *
     * @return array{fecha:string, hotel:string, corte:string, turnos:array<string, array{total:int, pendientes:list<array<string,mixed>>}>}
     */
    public function auditoriasPendientes(string $fecha, string $hotel): array
    {
        $rango = Fechas::rangoUtcDelDia($fecha);
        $corte = Fechas::instanteLocalUtc($fecha, '23:50');

        $params = [$rango[0], $rango[1]];
        $h = $this->hotelCond($hotel, $params);

        $filas = Database::fetchAll(
            "SELECT ec.id AS ejecucion_id, ec.habitacion_id, ec.timestamp_fin,
                    h.numero, h.es_nochero, h.estado AS habitacion_estado_actual,
                    ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre,
                    a.id AS auditoria_id, a.created_at AS auditoria_created_at, a.veredicto AS auditoria_veredicto,
                    a.comentario AS auditoria_comentario
               FROM #__ejecuciones_checklist ec
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
          LEFT JOIN #__auditorias a ON a.ejecucion_id = ec.id
              WHERE ec.estado IN ('completada', 'auditada')
                AND " . self::NO_CERRADA_POR_SISTEMA . "
                AND ec.timestamp_fin IS NOT NULL
                AND " . self::sinRelimpieza() . "
                AND ec.timestamp_fin >= ? AND ec.timestamp_fin < ?
                    {$h}
           ORDER BY ho.codigo, h.numero, ec.timestamp_fin",
            $params
        );

        $turnos = [
            'mañana' => ['total' => 0, 'pendientes' => []],
            'tarde'  => ['total' => 0, 'pendientes' => []],
        ];

        foreach ($filas as $f) {
            $timestampFin = (string) $f['timestamp_fin'];
            $turno = Fechas::horaLocalDeUtc($timestampFin) < 18 ? 'mañana' : 'tarde';
            $turnos[$turno]['total']++;

            $estadoAuditoria = null;
            $motivo = null;
            if ($f['auditoria_id'] !== null) {
                if ($f['auditoria_veredicto'] === 'aprobado_automatico') {
                    $estadoAuditoria = 'aprobada_automatica';
                } elseif ($f['auditoria_veredicto'] === 'sin_inspeccion') {
                    // v7.11: la supervisora marcó «No se pudo inspeccionar»; nadie la inspeccionó, como la del sistema.
                    $estadoAuditoria = 'sin_inspeccion';
                    $motivo = $f['auditoria_comentario'] !== null ? (string) $f['auditoria_comentario'] : null;
                } elseif ((string) $f['auditoria_created_at'] >= $corte) {
                    $estadoAuditoria = 'auditada_tarde';
                }
            } elseif ($f['habitacion_estado_actual'] === Habitacion::ESTADO_COMPLETADA_PENDIENTE_AUDITORIA) {
                // Sin auditoría real Y la pieza sigue esperando auditar ahora mismo:
                // coincide con la bandeja. Si no está en este estado, Cloudbeds (u otro
                // mecanismo) ya la resolvió sin auditoría — se excluye, ver docblock.
                $estadoAuditoria = 'sin_auditar';
            }

            if ($estadoAuditoria === null) {
                continue;
            }

            $turnos[$turno]['pendientes'][] = [
                'habitacion_id'    => (int) $f['habitacion_id'],
                'numero'           => $f['numero'],
                'hotel_codigo'     => $f['hotel_codigo'],
                'hotel_nombre'     => $f['hotel_nombre'],
                'es_nochero'       => ((int) ($f['es_nochero'] ?? 0)) === 1,
                'hora_termino'     => Fechas::horaMinutoLocalDeUtc($timestampFin),
                'estado_auditoria' => $estadoAuditoria,
                'motivo'           => $motivo,
            ];
        }

        return [
            'fecha'  => $fecha,
            'hotel'  => $hotel,
            'corte'  => '23:50',
            'turnos' => $turnos,
        ];
    }

    /**
     * CSV del reporte de auditorías pendientes (ver auditoriasPendientes()).
     */
    public function exportarCsvAuditoriasPendientes(string $fecha, string $hotel): string
    {
        $reporte = $this->auditoriasPendientes($fecha, $hotel);

        $hotelLabel = match ($hotel) {
            '1_sur' => 'Atankalama',
            'inn'   => 'Atan INN',
            default => 'Ambos hoteles',
        };

        $rows = [];
        $rows[] = ['Reporte de inspecciones pendientes al corte de las 23:50', 'Atankalama Corp'];
        $rows[] = ['Hotel', $hotelLabel, 'Fecha', date('d/m/Y', strtotime($fecha))];
        $rows[] = ['Generado', date('d/m/Y H:i:s')];
        $rows[] = ['Criterio', 'Sin inspeccionar a tiempo = sin inspección registrada antes de las 23:50 de la fecha del reporte.'];

        $tituloTurno = [
            'mañana' => 'TURNO MAÑANA (antes de las 18:00)',
            'tarde'  => 'TURNO TARDE (18:00 en adelante)',
        ];
        foreach (['mañana', 'tarde'] as $turno) {
            $datos = $reporte['turnos'][$turno];
            $rows[] = [];
            $rows[] = [
                $tituloTurno[$turno],
                "Total limpiadas: {$datos['total']}",
                'Sin inspeccionar a tiempo: ' . count($datos['pendientes']),
            ];
            if ($datos['pendientes'] !== []) {
                $rows[] = ['Hotel', 'Habitación', 'Nochero', 'Hora término', 'Estado inspección'];
                foreach ($datos['pendientes'] as $p) {
                    $rows[] = [
                        match ($p['hotel_codigo']) {
                            '1_sur' => 'Atankalama',
                            'inn'   => 'Atan INN',
                            default => $p['hotel_codigo'],
                        },
                        $p['numero'],
                        $p['es_nochero'] ? 'Sí' : 'No',
                        $p['hora_termino'],
                        self::textoEstadoPendiente($p),
                    ];
                }
            }
        }

        $output = "\xEF\xBB\xBF";
        foreach ($rows as $row) {
            $cols = array_map(
                // Mismo saneo que el Excel: un nombre o número que empieza con = + - @ no se ejecuta como fórmula.
                fn ($cell) => '"' . str_replace('"', '""', (string) ExcelExport::neutralizarFormula($cell)) . '"',
                $row
            );
            $output .= implode(';', $cols) . "\r\n";
        }
        return $output;
    }

    /**
     * Usuarios activos y con email cuyo rol tiene el permiso: destinatarios de los correos automáticos. El de las
     * 23:50 pide RbacService::PERMISO_ADMIN; el resumen de tickets (v7.29), reportes.recibir_tickets_correo.
     *
     * @return list<array{id:int, nombre:string, email:string}>
     */
    public function destinatariosConEmail(string $permiso): array
    {
        return Database::fetchAll(
            "SELECT DISTINCT u.id, u.nombre, u.email
               FROM #__usuarios u
               JOIN #__usuarios_roles ur ON ur.usuario_id = u.id
               JOIN #__rol_permisos rp ON rp.rol_id = ur.rol_id
              WHERE rp.permiso_codigo = ?
                AND u.activo = 1
                AND u.email IS NOT NULL AND u.email <> ''
              ORDER BY u.nombre",
            // Por permiso, nunca por nombre de rol (RBAC dinámico).
            [$permiso]
        );
    }

    // ─── KPIs de arriba, armados desde la ficha ───────────────────────────────

    /**
     * Las tarjetas (y cada fila del detalle). Eficiencia y créditos salen de la ficha; el tiempo
     * promedio salió en la v7.10.
     * Rechazo y aprobación a la 1ª del EQUIPO salen de la sección de inspección: solo veredictos
     * humanos y por fecha de limpieza, porque el cierre automático no es una inspección. Los de UNA
     * trabajadora salen de su fila de la ficha, donde lo que aprobó el cierre automático cuenta como
     * aprobado (decisión de Gerencia del 16/09: nadie pierde puntos porque no alcanzaron a inspeccionar).
     *
     * @param list<array<string, mixed>> $ficha
     * @param array<string, mixed>|null  $seccion seccionSupervisora() del mismo período (solo para el equipo)
     * @param array{sigma_amarillo:int, sigma_rojo:int, min_datos:int, meta_cobertura:int, meta_rechazo:int, meta_aprobacion:int} $config
     * @return array<string, mixed>
     */
    private function armarKpis(array $ficha, ?array $seccion, string $desde, string $hasta, string $hotel, ?int $usuarioId, array $config): array
    {
        $filas = $usuarioId === null
            ? $ficha
            : array_values(array_filter($ficha, static fn (array $t): bool => (int) $t['usuario_id'] === $usuarioId));
        $suma = static fn (string $campo): int|float => array_sum(array_column($filas, $campo));
        $metaRec = (float) $config['meta_rechazo'];
        $metaApr = (float) $config['meta_aprobacion'];

        if ($seccion !== null) {
            $rechazo      = $seccion['rechazo_pct'];
            $aprobacion   = $seccion['aprobacion_pct'];
            $ctxRechazo   = "{$seccion['rechazadas']} de {$seccion['auditadas_humanas']} inspeccionadas";
            $ctxAprob     = "{$seccion['aprobadas']} de {$seccion['auditadas_humanas']} inspeccionadas";
        } else {
            $a = (int) $suma('habitaciones');
            $r = (int) $suma('rechazadas_hab');
            $rechazo    = $this->pct($r, $a + $r);
            $aprobacion = $this->pct($a, $a + $r);
            $ctxRechazo = "{$r} de " . ($a + $r) . ' piezas';
            $ctxAprob   = "{$a} de " . ($a + $r) . ' piezas (cuenta las aprobadas por el cierre automático)';
        }

        $asignados   = (int) $suma('esperado_creditos');
        $creditosHab = (int) $suma('creditos_hab');
        $eficiencia  = $this->pct($creditosHab, $asignados);
        $metaEfic    = 85.0;

        return [
            'tasa_rechazo' => [
                'valor'    => $rechazo,
                'unidad'   => '%',
                'meta'     => $metaRec,
                'contexto' => $rechazo === null ? '0 inspecciones' : $ctxRechazo,
                'estado'   => $this->kpiVsMeta($rechazo, null, $metaRec, 'menos_mejor', $metaRec + 2)['estado'],
            ],
            'eficiencia' => [
                'valor'    => $eficiencia,
                'unidad'   => '%',
                'meta'     => $metaEfic,
                'contexto' => $eficiencia === null ? '0 créditos asignados' : "{$creditosHab} de {$asignados} créditos asignados",
                'estado'   => $eficiencia === null ? 'sin_datos' : ($eficiencia >= $metaEfic ? 'ok' : ($eficiencia >= 75.0 ? 'alerta' : 'critico')),
            ],
            // Créditos = el mismo número que la ficha y el resumen mensual (escalera 100/50/0, áreas comunes incluidas).
            'creditos' => $filas === []
                ? ['valor' => null, 'unidad' => 'cr', 'meta' => null, 'contexto' => '0 créditos', 'estado' => 'sin_datos']
                : [
                    'valor'    => (int) $suma('creditos'),
                    'unidad'   => 'cr',
                    'meta'     => null,
                    'contexto' => (int) $suma('creditos_auditados') . ' inspeccionados · ' . (int) $suma('creditos_no_auditados') . ' sin inspección',
                    'estado'   => 'informativo',
                ],
            'aprobacion_primera' => [
                'valor'    => $aprobacion,
                'unidad'   => '%',
                'meta'     => $metaApr,
                'contexto' => $aprobacion === null ? '0 inspecciones' : $ctxAprob,
                'estado'   => $this->kpiVsMeta($aprobacion, null, $metaApr, 'mas_mejor', $metaApr - 10)['estado'],
            ],
            'productividad'    => BonoAseoService::periodoPorHora($desde)
                ? $this->kpiProductividadPorHora($filas, $desde, $hasta)
                : $this->kpiProductividad($desde, $hasta, $hotel, $usuarioId),
            'tasa_desmarcados' => $this->kpiTasaDesmarcados($desde, $hasta, $hotel, $usuarioId),
            'limpiadas'        => $this->kpiLimpiadas($desde, $hasta, $hotel, $usuarioId),
        ];
    }

    /**
     * Habitaciones limpiadas del período (pedido de Nicolás, 04/10/2026): el mismo número que «limpiadas»
     * de la sección Supervisora (seccionSupervisora: mismas condiciones), para verlo arriba sin bajar.
     * Toda limpieza terminada de una pieza de huésped, haya quedado aprobada, con observación, rechazada,
     * sin inspeccionar o cerrada por el cierre automático. Con una trabajadora filtrada, las suyas.
     *
     * @return array<string, mixed>
     */
    private function kpiLimpiadas(string $desde, string $hasta, string $hotel, ?int $usuarioId): array
    {
        $p = Fechas::rangoUtc($desde, $hasta);
        $h = $this->hotelCond($hotel, $p);
        $u = $this->userCond($usuarioId, $p, 'ec');
        $x = ' AND ' . RbacService::sqlSinPermiso('ec.usuario_id', RbacService::PERMISO_EXCLUIDO_KPIS, $p);
        $f = Database::fetchOne(
            "SELECT COUNT(*) AS limpiadas,
                    SUM(CASE WHEN a.veredicto IN " . self::VEREDICTOS_HUMANOS . " THEN 1 ELSE 0 END) AS inspeccionadas
               FROM #__ejecuciones_checklist ec
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
          LEFT JOIN #__auditorias a ON a.ejecucion_id = ec.id
              WHERE ec.estado IN ('completada', 'auditada')
                AND " . self::NO_CERRADA_POR_SISTEMA . "
                AND " . self::sinRelimpieza() . "
                AND ec.timestamp_inicio >= ? AND ec.timestamp_inicio < ?
                    {$h}{$u}{$x}",
            $p
        );
        $limpiadas      = (int) ($f['limpiadas'] ?? 0);
        $inspeccionadas = (int) ($f['inspeccionadas'] ?? 0);

        return [
            'valor'    => $limpiadas === 0 ? null : $limpiadas,
            'unidad'   => 'hab',
            'meta'     => null,
            'contexto' => $limpiadas === 0 ? '0 limpiezas' : "{$inspeccionadas} inspeccionadas por una persona",
            'estado'   => $limpiadas === 0 ? 'sin_datos' : 'informativo',
        ];
    }

    /**
     * @param list<array<string, mixed>> $ficha
     * @return list<array{usuario_id:int, nombre:string}>
     */
    private function listaTrabajadoras(array $ficha): array
    {
        return array_map(
            static fn (array $t): array => ['usuario_id' => (int) $t['usuario_id'], 'nombre' => (string) $t['nombre']],
            $ficha
        );
    }

    /**
     * Umbrales y metas de Reportes (Ajustes → Alertas), saneados.
     *
     * @return array{sigma_amarillo:int, sigma_rojo:int, min_datos:int, meta_cobertura:int, meta_rechazo:int, meta_aprobacion:int}
     */
    private function configReportes(): array
    {
        $alertas = new AlertasService();
        $config = [
            'sigma_amarillo'  => max(1, $alertas->obtenerConfigInt('reportes_sigma_amarillo')),
            'sigma_rojo'      => max(1, $alertas->obtenerConfigInt('reportes_sigma_rojo')),
            'min_datos'       => max(1, $alertas->obtenerConfigInt('reportes_min_datos')),
            'meta_cobertura'  => min(100, max(1, $alertas->obtenerConfigInt('reportes_meta_cobertura'))),
            'meta_rechazo'    => min(100, max(1, $alertas->obtenerConfigInt('reportes_meta_rechazo'))),
            'meta_aprobacion' => min(100, max(1, $alertas->obtenerConfigInt('reportes_meta_aprobacion'))),
        ];
        if ($config['sigma_rojo'] <= $config['sigma_amarillo']) {
            $config['sigma_rojo'] = $config['sigma_amarillo'] + 1;
        }
        return $config;
    }

    /** @return array<string, mixed> */
    private function kpiProductividad(string $desde, string $hasta, string $hotel, ?int $usuarioId): array
    {
        $params = Fechas::rangoUtc($desde, $hasta);
        $h = $this->hotelCond($hotel, $params);
        $u = $this->userCond($usuarioId, $params, 'ec');
        $x = ' AND ' . RbacService::sqlSinPermiso('ec.usuario_id', RbacService::PERMISO_EXCLUIDO_KPIS, $params);

        // Los días con actividad se cuentan en PHP, no con COUNT(DISTINCT DATE(...)):
        // DATE() sobre la columna da el día UTC, así que una limpieza a las 18:00 y otra
        // a las 21:00 del MISMO día local caían en dos días UTC distintos y le partían la
        // productividad a la mitad. Agrupar por día local necesita conocer la zona horaria
        // (y su horario de verano), cosa que SQLite y MariaDB no comparten de forma portable.
        $filas = Database::fetchAll(
            "SELECT ec.usuario_id, ec.timestamp_inicio
               FROM #__ejecuciones_checklist ec
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE ec.estado IN ('completada', 'auditada')
                AND " . self::CON_TRABAJO . "
                AND " . self::sinRelimpieza() . "
                AND ec.timestamp_inicio >= ? AND ec.timestamp_inicio < ?
                    {$h}{$u}{$x}",
            $params
        );

        $diasLocales   = [];
        $trabajadorIds = [];
        foreach ($filas as $f) {
            $diasLocales[Fechas::fechaLocalDeUtc((string) $f['timestamp_inicio'])] = true;
            $trabajadorIds[(int) $f['usuario_id']] = true;
        }

        $trabajadoras = count($trabajadorIds);
        $dias         = count($diasLocales);
        $completadas  = count($filas);

        if ($trabajadoras === 0 || $dias === 0) {
            return ['valor' => null, 'unidad' => 'hab/día', 'meta' => null, 'contexto' => '0 completadas', 'estado' => 'sin_datos'];
        }

        $valor = round($completadas / ($trabajadoras * $dias), 1);

        return [
            'valor'    => $valor,
            'unidad'   => 'hab/día',
            'meta'     => null,
            'contexto' => "{$completadas} hab · {$trabajadoras} trabaj. · {$dias} día(s)",
            'estado'   => 'informativo',
        ];
    }

    /**
     * Productividad por hora, desde noviembre de 2026 (v7.18): hab. hechas ÷ horas en Aseo de las filas de
     * la ficha, el mismo cálculo que el bono. Quien no tiene horas (sin jornada o sin horas) queda
     * fuera del numerador y del denominador, porque sus piezas sin horas inflarían el número: se dice cuántas
     * son. No hace consultas por persona: las filas ya vienen sin excluidos y, si corresponde, de una persona.
     *
     * @param list<array<string, mixed>> $filas
     * @return array<string, mixed>
     */
    private function kpiProductividadPorHora(array $filas, string $desde, string $hasta): array
    {
        $hab = $minutos = $personas = $sinHoras = 0;
        foreach ($filas as $t) {
            $m = $t['horas_aseo']['minutos_aseo'] ?? null;
            if ($m === null) {
                if ((int) $t['habitaciones'] > 0) {
                    $sinHoras++;
                }
                continue;
            }
            $hab += (int) $t['habitaciones'];
            $minutos += (int) $m;
            $personas++;
        }

        $notaSinHoras = $sinHoras > 0 ? " · {$sinHoras} sin horas" : '';
        if ($minutos === 0) {
            return [
                'valor' => null, 'unidad' => 'hab/hora', 'meta' => null,
                'contexto' => '0 horas' . $notaSinHoras, 'estado' => 'sin_datos',
            ];
        }

        $horas = $minutos / 60;
        $aviso = HorasAseoService::avisoExtras($desde, $hasta);
        return [
            'valor'    => round($hab / $horas, 2),
            'unidad'   => 'hab/hora',
            'meta'     => null,
            'contexto' => "{$hab} hab · " . str_replace('.', ',', (string) round($horas, 1)) . " h · {$personas} trabaj."
                . $notaSinHoras . ($aviso !== null ? " · {$aviso}" : ''),
            'estado'   => 'informativo',
        ];
    }

    /** @return array<string, mixed> */
    private function kpiTasaDesmarcados(string $desde, string $hasta, string $hotel, ?int $usuarioId): array
    {
        $params = Fechas::rangoUtc($desde, $hasta);
        $h = $this->hotelCond($hotel, $params);
        $u = $this->userCond($usuarioId, $params, 'ec');
        $x = ' AND ' . RbacService::sqlSinPermiso('ec.usuario_id', RbacService::PERMISO_EXCLUIDO_KPIS, $params);

        $fila = Database::fetchOne(
            "SELECT SUM(CASE WHEN ei.marcado = 1 THEN 1 ELSE 0 END)                AS marcados,
                    SUM(CASE WHEN ei.desmarcado_por_auditor = 1 THEN 1 ELSE 0 END) AS desmarcados
               FROM #__ejecuciones_items ei
               JOIN #__ejecuciones_checklist ec ON ec.id = ei.ejecucion_id
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE ec.estado = 'auditada'
                AND " . self::NO_CERRADA_POR_SISTEMA . "
                AND " . self::sinRelimpieza() . "
                AND ec.timestamp_inicio >= ? AND ec.timestamp_inicio < ?
                    {$h}{$u}{$x}",
            $params
        );

        $marcados = (int) ($fila['marcados'] ?? 0);
        if ($marcados === 0) {
            return ['valor' => null, 'unidad' => '%', 'meta' => 3.0, 'contexto' => '0 ítems inspeccionados', 'estado' => 'sin_datos'];
        }

        $desmarcados = (int) ($fila['desmarcados'] ?? 0);
        $valor       = round($desmarcados / $marcados * 100, 1);
        $meta        = 3.0;

        return [
            'valor'    => $valor,
            'unidad'   => '%',
            'meta'     => $meta,
            'contexto' => "{$desmarcados} desmarcados de {$marcados}",
            'estado'   => $valor <= $meta ? 'ok' : ($valor <= $meta * 2 ? 'alerta' : 'critico'),
        ];
    }

    // ─── Ficha de KPIs (docs/kpis-sueldos.md) ─────────────────────────────────
    //
    // Implementa la ficha completa: Trabajador N1 (créditos y habitaciones en DOS ETAPAS
    // auditadas/no auditadas + cobertura derivada), N2 (triángulo Esperado·Aprobado·
    // Rechazado → % realización/cumplimiento/calidad/rechazo, eficiencia, créditos por hab)
    // y N3 (comparación con el grupo: promedio, Δ y semáforo por σ); y Supervisora
    // N1 (piezas auditadas por veredicto), N2 (cobertura, % rechazo, % aprobación de la
    // sección) y N3 (sección vs metas + tendencia; entre inspectoras). Sin KPIs de tiempo
    // desde la v7.10 (tiempo promedio, ritmo y tiempo por auditación; decisión de Nicolás 18/10/2026).
    //
    // Ventanas: los KPIs del trabajador y la cobertura van por FECHA DE LIMPIEZA
    // (ec.timestamp_inicio); los conteos personales de la inspectora por FECHA DE AUDITORÍA
    // (a.created_at). "Auditoría real" = veredicto humano; 'aprobado_automatico' (cierre de
    // día 23:55) cuenta como aprobada para el trabajador y como NO auditada para la sección.

    /** Veredictos humanos = auditoría real (excluye el cierre automático). */
    private const VEREDICTOS_HUMANOS = "('aprobado', 'aprobado_con_observacion', 'rechazado')";
    /** RUT del usuario técnico que firma el cierre de día automático (no es inspectora). */
    private const RUT_SISTEMA = 'SISTEMA-CRON';
    /**
     * Ejecución con trabajo real: su DUEÑA marcó al menos un ítem. El atajo «Marcar limpia»
     * (ChecklistService::marcarLimpiaManual) crea una ejecución SIN ítems a nombre de quien lo usó,
     * con inicio = fin: no es una limpieza de esa persona y no entra a productividad,
     * rechazos ni Asignadas. Tampoco cuenta una re-limpieza que solo trae ítems HEREDADOS de otra
     * persona y se cerró con el atajo sin que la dueña marcara nada. marcado_por sobrevive al
     * desmarcado del auditor, así que un rechazo con todos los ítems desmarcados sigue contando.
     * Tampoco cuenta la que terminó el cierre de la noche porque nadie apretó «terminar» (v6.19,
     * NO_CERRADA_POR_SISTEMA). Requiere el alias `ec`.
     */
    private const CON_TRABAJO = '(ec.cerrada_por_sistema = 0 AND EXISTS (SELECT 1 FROM #__ejecuciones_items eit WHERE eit.ejecucion_id = ec.id AND eit.marcado_por = ec.usuario_id))';
    /**
     * La terminó la persona: no la cerró el cierre de la noche (v6.19, decisión de Nicolás del
     * 08/10/2026). La pieza quedó aprobada para liberarla al día siguiente, pero quien no apretó
     * «terminar» no recibe créditos de ella ni cuenta como limpieza hecha; sí
     * sigue contando como asignada (Asignadas y días trabajados). Requiere el alias `ec`.
     */
    private const NO_CERRADA_POR_SISTEMA = 'ec.cerrada_por_sistema = 0';

    /**
     * La limpieza NO es la re-limpieza de un NO de la inspección pre-entrega (v7, decisión de Nicolás
     * 05/10/2026): esa re-limpieza no suma ni resta en los KPIs de aseo (piezas, créditos,
     * productividad, rechazos, Asignadas, bono) ni en los de inspección (cobertura, rechazo, aprobación a la
     * primera, inspecciones por inspectora). El NO le cuenta a la supervisora que había aprobado la pieza
     * (columna «Recepción»). Ver RevisionEntregaService::vincularRelimpieza().
     *
     * @param string $colEjecucion columna con el id de la ejecución (literal del código, nunca input)
     */
    private static function sinRelimpieza(string $colEjecucion = 'ec.id'): string
    {
        return "NOT EXISTS (SELECT 1 FROM #__revisiones_entrega rle WHERE rle.relimpieza_ejecucion_id = {$colEjecucion})";
    }
    /**
     * Recuperación gradual de créditos cuando la MISMA persona rehace su pieza rechazada en el mismo
     * ciclo, según cuántos rechazos previos suyos tuvo esa pieza (regla de jefatura, 16/09/2026):
     * aprobada a la primera = 100 %, a la segunda = 50 %, a la tercera o más = 0 %.
     */
    private const RECUPERACION_TRAS_RECHAZO = [0 => 1.0, 1 => 0.5, 2 => 0.0];
    /**
     * Desde este día (fecha del turno), una pieza que pasó a otra persona sin que quien la tenía la
     * empezara ya no le cuenta a esa persona en Asignadas (decisión de Nicolás, 11/10/2026). Antes
     * contaba (pegajoso) y le bajaba la eficiencia por piezas que nunca tocó: la app le retiraba la
     * preasignación a medianoche y la supervisora se la daba a otra, o se repartía de nuevo la carga.
     * Los turnos anteriores siguen con la regla vieja para no mover los números de septiembre.
     */
    private const PASADA_A_OTRA_NO_CUENTA_DESDE = '2026-10-01';

    /**
     * Dataset completo de la ficha para el rango/hotel. Shape:
     *   config        → umbrales (σ amarillo/rojo, mínimo de datos, meta de cobertura)
     *   trabajadores  → lista por persona con N1/N2 + 'cmp' (N3 por KPI: delta, z, estado)
     *   comparativa   → por KPI: promedio, sigma, n (población con datos suficientes)
     *   supervisoras  → seccion (N2 vs metas + tendencia), inspectoras (N1 + aporte), comparativa
     *
     * @return array<string, mixed>
     */
    public function fichaKpis(string $desde, string $hasta, string $hotel, bool $incluirSupervisoras = true): array
    {
        $config = $this->configReportes();

        $trabajadores = $this->fichaTrabajadores($desde, $hasta, $hotel);
        $comparativa  = $this->fichaComparativa($trabajadores, $config);

        return [
            'config'       => $config,
            'trabajadores' => $trabajadores,
            'comparativa'  => $comparativa,
            // Privacidad jerárquica: la sección de las supervisoras solo viaja a quien tiene
            // reportes.ver_supervisoras; el controller decide, el servicio obedece.
            'supervisoras' => $incluirSupervisoras ? $this->fichaSupervisoras($desde, $hasta, $hotel, $config) : null,
        ];
    }

    /**
     * Trabajador N1 + N2, una fila por persona (unión de quienes marcaron ítems, tienen
     * ejecuciones, asignaciones o rechazos en el rango).
     *
     * @return list<array<string, mixed>>
     */
    private function fichaTrabajadores(string $desde, string $hasta, string $hotel): array
    {
        $filas = [];
        $asegurar = static function (array &$filas, int $uid, string $nombre): void {
            if (!isset($filas[$uid])) {
                $filas[$uid] = [
                    'usuario_id' => $uid, 'nombre' => $nombre,
                    'creditos_auditados' => 0, 'creditos_no_auditados' => 0, 'creditos' => 0, 'creditos_hab' => 0,
                    'hab_auditadas' => 0, 'hab_no_auditadas' => 0, 'habitaciones' => 0,
                    'esperado_hab' => 0, 'esperado_creditos' => 0,
                    'rechazadas_hab' => 0, 'rechazadas_creditos' => 0,
                    'dias_trabajados' => 0, 'jornada' => null, 'rut' => null, 'items_observados' => 0, 'horas_aseo' => null,
                ];
            }
        };

        // Ciclo = (pieza, fecha del turno, franja, vuelta): la unidad en que se cuentan E, A y R — "una
        // vez por habitación por persona" de la ficha, aplicada a cada limpieza pedida; en un rango
        // largo cada turno vuelve a contar y E·A·R quedan en la misma unidad que los créditos. Toda
        // ejecución cuelga de una asignación (asignacion_id NOT NULL): la fecha local sale de ahí.
        // La VUELTA separa las limpiezas nuevas del mismo día sobre la misma asignación (nochero de
        // las 16:00, turnover): sin ella la 2ª limpieza sumaba créditos contra una sola Asignada y la
        // eficiencia pasaba del 100 % (decisión de Nicolás, 30/09/2026). Ver vueltasPorEjecucion().
        $vueltas = $this->vueltasPorEjecucion($desde, $hasta);
        $ciclo = static fn (array $f): string => $f['habitacion_id'] . ':' . $f['fecha'] . ':' . ($f['franja'] ?? '')
            . ':' . ($vueltas[(int) $f['ejecucion_id']] ?? 0);
        $creditosPorTemplate = []; // cache "template_id:con_sabanas" → créditos obligatorios vigentes

        // ── N2: rechazadas (R) por dueño de la ejecución, una vez por ciclo; pierde TODOS los créditos
        // obligatorios del checklist de esa pieza (versión exacta: ec.template_id). Solo piezas de
        // huésped. Va primero: el instante del rechazo alimenta la regla de auto-relimpieza de abajo.
        $p = Fechas::rangoUtc($desde, $hasta);
        $h = $this->hotelCond($hotel, $p);
        $rechazos = []; // uid → ciclo → lista cronológica de timestamp_inicio de sus intentos rechazados
        foreach (Database::fetchAll(
            "SELECT ec.id AS ejecucion_id, ec.usuario_id, u.nombre, ec.habitacion_id, ec.timestamp_inicio, ec.template_id,
                    ec.con_cambio_sabanas, asg.fecha, asg.franja
               FROM #__ejecuciones_checklist ec
               JOIN #__auditorias a ON a.ejecucion_id = ec.id AND a.veredicto = 'rechazado'
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
               JOIN #__usuarios u ON u.id = ec.usuario_id
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE ec.timestamp_inicio >= ? AND ec.timestamp_inicio < ?
                AND " . self::CON_TRABAJO . "
                AND " . self::sinRelimpieza() . "
                    {$h}
              ORDER BY ec.timestamp_inicio",
            $p
        ) as $f) {
            $uid = (int) $f['usuario_id'];
            $c   = $ciclo($f);
            $rechazos[$uid][$c][] = (string) $f['timestamp_inicio'];
            if (count($rechazos[$uid][$c]) > 1) {
                continue; // R y los créditos perdidos se cuentan una vez por ciclo; los rechazos siguientes solo bajan la recuperación
            }
            $asegurar($filas, $uid, (string) $f['nombre']);
            $filas[$uid]['rechazadas_hab']++;
            $filas[$uid]['rechazadas_creditos'] += $this->creditosObligatorios((int) $f['template_id'], $creditosPorTemplate, (int) $f['con_cambio_sabanas'] === 1);
        }

        // ── N1: créditos y habitaciones en dos etapas, por quien marcó el ítem (marcado_por), sobre
        // ejecuciones NO rechazadas. Válido = obligatorio marcado y no desmarcado por el auditor
        // (mismo criterio que resumenMensual). A = veredicto humano aprobado; B = sin auditoría real
        // (NULL o cierre automático). Créditos por ejecución (cada limpieza suma); piezas una vez por
        // ciclo. Los créditos totales incluyen áreas comunes (N1); `creditos_hab` y el conteo de piezas
        // no (solo huésped): son la base de los ratios del N2, cuyo Esperado tampoco las incluye.
        // Regla 3 de la ficha + gradualidad de jefatura (16/09): si la persona rehace ELLA MISMA su
        // pieza rechazada en el mismo ciclo, esa re-limpieza no suma pieza (sigue rechazada) y sus
        // créditos se recuperan según el intento: 2° = 50 %, 3° o más = 0 % (RECUPERACION_TRAS_RECHAZO,
        // redondeo por pieza). Si la rehace otra persona, los ítems se atribuyen a quien los marcó
        // (regla de rework vigente, docs/creditos-rework.md).
        $p = Fechas::rangoUtc($desde, $hasta);
        $hc = $this->hotelCondCreditos($hotel, $p);
        $valido = "ei.marcado = 1 AND ei.desmarcado_por_auditor = 0";
        $ciclosA = []; // uid → ciclo → true si alguna ejecución tuvo veredicto humano (A), false si solo B
        foreach ($this->sumarExtrasDeAreas($p, $hc, Database::fetchAll(
            "SELECT ei.marcado_por AS usuario_id, u.nombre, ec.id AS ejecucion_id, ec.usuario_id AS dueno_id,
                    ec.habitacion_id, ec.timestamp_inicio, asg.fecha, asg.franja, h.es_espacio_comun, a.veredicto,
                    SUM(CASE WHEN {$valido} THEN ic.creditos ELSE 0 END) AS creditos,
                    SUM(CASE WHEN {$valido} THEN 1 ELSE 0 END) AS items_validos
               FROM #__ejecuciones_items ei
               JOIN #__usuarios u ON u.id = ei.marcado_por
               JOIN #__ejecuciones_checklist ec ON ec.id = ei.ejecucion_id
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
               JOIN #__items_checklist ic ON ic.id = ei.item_id AND ic.obligatorio = 1
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
          LEFT JOIN #__auditorias a ON a.ejecucion_id = ec.id
              WHERE ec.estado IN ('completada', 'auditada')
                AND " . self::NO_CERRADA_POR_SISTEMA . "
                AND ei.marcado_por IS NOT NULL
                AND (a.veredicto IS NULL OR a.veredicto <> 'rechazado')
                AND " . self::sinRelimpieza() . "
                AND ec.timestamp_inicio >= ? AND ec.timestamp_inicio < ?
                    {$hc}
              GROUP BY ei.marcado_por, u.nombre, ec.id, ec.usuario_id, ec.habitacion_id, ec.timestamp_inicio,
                       asg.fecha, asg.franja, h.es_espacio_comun, a.veredicto
              ORDER BY ec.timestamp_inicio",
            $p
        )) as $f) {
            if ((int) $f['items_validos'] === 0) {
                continue;
            }
            $uid = (int) $f['usuario_id'];
            $c   = $ciclo($f);
            // Rechazos previos de ESTA persona sobre esta pieza en este ciclo (anteriores a esta ejecución).
            $rechazosPrevios = 0;
            foreach ($rechazos[$uid][$c] ?? [] as $inicioRechazo) {
                if (strcmp((string) $f['timestamp_inicio'], $inicioRechazo) > 0) {
                    $rechazosPrevios++;
                }
            }
            // La gradualidad aplica cuando la re-limpieza es SUYA (auto-relimpieza). Si la rehizo OTRA
            // persona, los ítems que heredó a su nombre siguen valiendo lo marcado (rework vigente;
            // decisión pendiente en la ficha), pero la pieza NO le cuenta como hecha (sigue rechazada).
            $factor = (int) $f['dueno_id'] === $uid ? self::RECUPERACION_TRAS_RECHAZO[min($rechazosPrevios, 2)] : 1.0;
            if ($factor <= 0.0) {
                continue;
            }
            $asegurar($filas, $uid, (string) $f['nombre']);
            $humana   = in_array($f['veredicto'], ['aprobado', 'aprobado_con_observacion'], true);
            $creditos = (int) round((int) $f['creditos'] * $factor);
            $filas[$uid][$humana ? 'creditos_auditados' : 'creditos_no_auditados'] += $creditos;
            if ((int) $f['es_espacio_comun'] === 0) {
                $filas[$uid]['creditos_hab'] += $creditos;
                // La pieza cuenta como hecha solo para la DUEÑA de la limpieza: los ítems heredados de otra
                // persona (marcado_por ≠ dueña) le dan créditos a quien los marcó, pero no una pieza aprobada —
                // tras un rechazo la pieza sigue siendo rechazada para ella, la rehaga quien la rehaga y el día que sea.
                if ($rechazosPrevios === 0 && (int) $f['dueno_id'] === $uid) {
                    $ciclosA[$uid][$c] = ($ciclosA[$uid][$c] ?? false) || $humana;
                }
            }
        }
        foreach ($ciclosA as $uid => $ciclos) {
            foreach ($ciclos as $humana) {
                $filas[$uid][$humana ? 'hab_auditadas' : 'hab_no_auditadas']++;
            }
        }

        // ── Bono RRHH: observaciones = casillas del checklist que el auditor le DESMARCÓ (decisión de
        // Nicolás, 01/10/2026: «las tareas que no completó satisfactoriamente»). Cada casilla cuenta una
        // vez, venga de una aprobada con observación o de una rechazada; el cierre automático no desmarca
        // nada. Se atribuyen a quien marcó la casilla (desmarcarPorAuditor conserva marcado_por, misma
        // atribución que los créditos); si nadie la había marcado, a la dueña de la limpieza. Solo piezas
        // de huésped: el mismo universo que «hab. hechas», contra el que se divide (% act. observadas).
        $p = Fechas::rangoUtc($desde, $hasta);
        $h = $this->hotelCond($hotel, $p);
        foreach (Database::fetchAll(
            "SELECT COALESCE(ei.marcado_por, ec.usuario_id) AS usuario_id, u.nombre, COUNT(*) AS n
               FROM #__ejecuciones_items ei
               JOIN #__ejecuciones_checklist ec ON ec.id = ei.ejecucion_id
               JOIN #__usuarios u ON u.id = COALESCE(ei.marcado_por, ec.usuario_id)
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE ei.desmarcado_por_auditor = 1
                AND h.es_espacio_comun = 0
                AND " . self::sinRelimpieza() . "
                AND ec.timestamp_inicio >= ? AND ec.timestamp_inicio < ?
                    {$h}
              GROUP BY COALESCE(ei.marcado_por, ec.usuario_id), u.nombre",
            $p
        ) as $f) {
            $uid = (int) $f['usuario_id'];
            $asegurar($filas, $uid, (string) $f['nombre']);
            $filas[$uid]['items_observados'] = (int) $f['n'];
        }

        // (Tiempo promedio y minutos trabajados salieron de la ficha en la v7.10, decisión de Nicolás
        // del 18/10/2026: la app ya no mide tiempos en sus KPIs. Ver docs/kpis-sueldos.md.)

        // ── N2: Asignadas (E). Una vez por pieza por persona POR CICLO, PEGAJOSO: cuenta aunque la
        // rechacen y la rehaga otra persona (regla de la ficha). Por asignación:
        //  · con limpiezas suyas → un ciclo por cada vuelta que trabajó: el nochero de la tarde y el
        //    turnover suman otra pieza asignada, con los créditos del checklist de esa limpieza;
        //  · solo con el atajo «Marcar limpia» (otra persona la dio por limpia) → no cuenta, no le
        //    quedó nada que hacer;
        //  · sin ejecuciones → cuenta si siguió activa; NO cuenta si se retiró sin trabajo
        //    (autocancelada porque la pieza ya estaba limpia al llegar el día, o sacada del plan):
        //    ahí no había nada que hacer. Si la pieza pasó después a otra persona, tampoco cuenta
        //    desde los turnos del 01/10/2026 (PASADA_A_OTRA_NO_CUENTA_DESDE); antes sí (pegajoso).
        //    Con ejecución suya (p. ej. la limpió mal, la rechazaron y la rehizo otra) sigue contando.
        // Créditos = checklist obligatorio vigente: el de la ejecución si la hubo (exacto, y sin los
        // ítems «Sábanas» si esa limpieza no los llevaba, v7.7), si no el que la app elegiría hoy
        // (templateParaHabitacion), completo.
        // asignaciones.fecha es DATE local: se compara contra desde/hasta sin pasar por UTC.
        $pX = [$desde, $hasta];
        $hX = $this->hotelCond($hotel, $pX);
        $ejecucionesDe = []; // asignacion_id → sus ejecuciones
        foreach (Database::fetchAll(
            "SELECT ec.id, ec.asignacion_id, ec.template_id, ec.estado, ec.cerrada_por_sistema, ec.con_cambio_sabanas,
                    CASE WHEN " . self::CON_TRABAJO . " THEN 1 ELSE 0 END AS con_trabajo,
                    CASE WHEN " . self::sinRelimpieza() . " THEN 0 ELSE 1 END AS es_relimpieza
               FROM #__ejecuciones_checklist ec
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
               JOIN #__habitaciones h ON h.id = asg.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE asg.fecha BETWEEN ? AND ?
                    {$hX}
              ORDER BY ec.id",
            $pX
        ) as $x) {
            $ejecucionesDe[(int) $x['asignacion_id']][] = $x;
        }
        $pE = [$desde, $hasta];
        $hE = $this->hotelCond($hotel, $pE);
        $esperado = Database::fetchAll(
            "SELECT asg.id, asg.usuario_id, u.nombre, asg.habitacion_id, asg.fecha, asg.franja, asg.activa,
                    CASE WHEN EXISTS (SELECT 1 FROM #__revisiones_entrega rla WHERE rla.relimpieza_asignacion_id = asg.id)
                         THEN 1 ELSE 0 END AS es_relimpieza,
                    (SELECT COUNT(*) FROM #__asignaciones o
                      WHERE o.habitacion_id = asg.habitacion_id AND o.fecha = asg.fecha
                        AND COALESCE(o.franja, '') = COALESCE(asg.franja, '')
                        AND o.id > asg.id AND o.usuario_id <> asg.usuario_id) AS pasada_a_otro
               FROM #__asignaciones asg
               JOIN #__usuarios u ON u.id = asg.usuario_id
               JOIN #__habitaciones h ON h.id = asg.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE asg.fecha BETWEEN ? AND ?
                    {$hE}
              ORDER BY asg.usuario_id, asg.habitacion_id, asg.fecha, asg.id DESC",
            $pE
        );
        $ciclosE = []; // uid → ciclo → nombre, habitacion_id, cuenta, template_id
        // Días trabajados (pedido de Nicolás, 30/09/2026): un día cuenta si ese día la persona tuvo al
        // menos una asignación, aunque sea de una sola pieza (o área común). No cuenta la asignación
        // retirada sin trabajo (autocancelada, sacada del plan o pasada a otra persona sin que la
        // trabajara, p. ej. porque faltó), ni la que solo tuvo el atajo «Marcar limpia» de otra persona.
        $diasTrabajados = []; // uid → fecha local del turno → nombre
        foreach ($esperado as $f) {
            $uid  = (int) $f['usuario_id'];
            $base = $f['habitacion_id'] . ':' . $f['fecha'] . ':' . ($f['franja'] ?? '') . ':';
            $trabajadas = []; // vuelta → [template de su limpieza, ¿llevaba cambio de sábanas?]
            $soloAtajo  = false;
            $relimpio   = false; // trabajó la re-limpieza de un NO de la inspección pre-entrega
            foreach ($ejecucionesDe[(int) $f['id']] ?? [] as $x) {
                // La re-limpieza de un NO de la inspección pre-entrega no es otra pieza asignada ni abre
                // vuelta: no suma para nadie (decisión de Nicolás, 05/10/2026). Sí es un día trabajado.
                if ((int) $x['es_relimpieza'] === 1) {
                    $relimpio = true;
                    continue;
                }
                // Una limpieza recién empezada (en curso, aún sin ítems) también es trabajo suyo, y la
                // que nadie terminó y cerró el sistema de noche (v6.19) le sigue contando como asignada:
                // no suma créditos ni pieza hecha, así que le queda como asignada y no hecha.
                if ((int) $x['con_trabajo'] === 1 || $x['estado'] === 'en_progreso' || (int) $x['cerrada_por_sistema'] === 1) {
                    $trabajadas[$vueltas[(int) $x['id']] ?? 0] ??= [(int) $x['template_id'], (int) $x['con_cambio_sabanas'] === 1];
                } else {
                    $soloAtajo = true;
                }
            }
            // Desde noviembre de 2026 (v7.18, decisión de Nicolás del 08/11): vino si empezó alguna limpieza.
            // Una pieza que sigue a su nombre sin empezar ya no hace día trabajado: si faltó y nadie la movió,
            // le sumaría un turno sin piezas. Hasta octubre sí contaba, y esos meses quedan como estaban.
            $sinEmpezarCuenta = (string) $f['fecha'] < BonoAseoService::POR_HORA_DESDE . '-01'
                && !$soloAtajo && (int) $f['activa'] === 1;
            if ($trabajadas !== [] || $relimpio || $sinEmpezarCuenta) {
                $diasTrabajados[$uid][(string) $f['fecha']] = (string) $f['nombre'];
            }
            if ($trabajadas === []) {
                // La asignación que creó «Re-limpiar» (o una que solo tuvo esa re-limpieza) tampoco es
                // una pieza asignada, haya empezado o no.
                if ($soloAtajo || $relimpio || (int) $f['es_relimpieza'] === 1) {
                    continue;
                }
                $trabajadas = [0 => null];
                $cuenta = (int) $f['activa'] === 1
                    || ((int) $f['pasada_a_otro'] > 0 && (string) $f['fecha'] < self::PASADA_A_OTRA_NO_CUENTA_DESDE);
            } else {
                $cuenta = true;
            }
            foreach ($trabajadas as $vuelta => $limpieza) {
                $c = $base . $vuelta;
                $ciclosE[$uid][$c] ??= [
                    'nombre' => (string) $f['nombre'], 'habitacion_id' => (int) $f['habitacion_id'],
                    'cuenta' => false, 'template_id' => null, 'con_sabanas' => true,
                ];
                $ciclosE[$uid][$c]['cuenta'] = $ciclosE[$uid][$c]['cuenta'] || $cuenta;
                if ($ciclosE[$uid][$c]['template_id'] === null && $limpieza !== null) {
                    [$ciclosE[$uid][$c]['template_id'], $ciclosE[$uid][$c]['con_sabanas']] = $limpieza;
                }
            }
        }
        $templatePorHab = []; // cache habitación → template vigente (sin ejecución)
        $checklist = null;
        $habitaciones = null;
        foreach ($ciclosE as $uid => $ciclos) {
            foreach ($ciclos as $e) {
                if (!$e['cuenta']) {
                    continue;
                }
                $asegurar($filas, $uid, (string) $e['nombre']);
                $templateId = $e['template_id'];
                if ($templateId === null) {
                    $habId = (int) $e['habitacion_id'];
                    if (!array_key_exists($habId, $templatePorHab)) {
                        $checklist    ??= new ChecklistService();
                        $habitaciones ??= new HabitacionService();
                        $hab = $habitaciones->obtener($habId);
                        $templatePorHab[$habId] = $hab === null ? null : $checklist->templateParaHabitacion($hab);
                    }
                    $templateId = $templatePorHab[$habId];
                }
                if ($templateId === null) {
                    // Tipo recién importado sin checklist todavía: sin créditos no hay unidad común
                    // entre piezas y créditos, así que la asignación no entra a Asignadas (caso raro).
                    continue;
                }
                $filas[$uid]['esperado_hab']++;
                $filas[$uid]['esperado_creditos'] += $this->creditosObligatorios($templateId, $creditosPorTemplate, $e['con_sabanas']);
            }
        }

        $this->completarDiasTrabajados($diasTrabajados, $desde, $hasta, $hotel);
        foreach ($diasTrabajados as $uid => $fechas) {
            $asegurar($filas, $uid, (string) reset($fechas));
            $filas[$uid]['dias_trabajados'] = count($fechas);
        }

        // ── Personal de apoyo (permiso kpis.excluido, 01/10/2026): fuera de la ficha y, con ella, de las
        // tarjetas, el detalle, el selector, la comparación con el grupo, el resumen mensual y el bono.
        // Se saca al final porque cada número de la ficha es de una sola persona: lo que una trabajadora
        // hace sobre una pieza de apoyo (o al revés) se le sigue contando a ella con las reglas de siempre.
        $filas = array_diff_key($filas, RbacService::usuariosConPermiso(RbacService::PERMISO_EXCLUIDO_KPIS));

        // ── Jornada (tiempo completo / parcial) y RUT de cada persona: contexto de sus KPIs y llave con RRHH ──
        if ($filas !== []) {
            $ids = array_keys($filas);
            $marcas = implode(', ', array_fill(0, count($ids), '?'));
            foreach (Database::fetchAll("SELECT id, rut, jornada FROM #__usuarios WHERE id IN ({$marcas})", $ids) as $u) {
                $filas[(int) $u['id']]['jornada'] = $u['jornada'] !== null ? (string) $u['jornada'] : null;
                $filas[(int) $u['id']]['rut']     = (string) $u['rut'];
            }
        }

        // ── Horas en Aseo (v7.18): solo en los períodos que se miden por hora. Van después de la jornada,
        // porque la colación depende de ella, y ya sin el personal excluido.
        if ($filas !== [] && BonoAseoService::periodoPorHora($desde)) {
            $fechasPorUsuario = [];
            foreach (array_keys($filas) as $uid) {
                $fechasPorUsuario[$uid] = array_map('strval', array_keys($diasTrabajados[$uid] ?? []));
            }
            $horas = (new HorasAseoService())->calcular($fechasPorUsuario, array_column($filas, 'jornada', 'usuario_id'), $desde, $hasta);
            foreach ($horas as $uid => $h) {
                $filas[$uid]['horas_aseo'] = $h;
            }
        }

        // ── Derivados ──
        foreach ($filas as &$t) {
            $t['creditos']     = $t['creditos_auditados'] + $t['creditos_no_auditados'];
            $t['habitaciones'] = $t['hab_auditadas'] + $t['hab_no_auditadas'];
            $aHab = $t['habitaciones'];
            $rHab = $t['rechazadas_hab'];
            $eHab = $t['esperado_hab'];

            $t['cobertura_pct']    = $this->pct($t['hab_auditadas'], $t['hab_auditadas'] + $t['hab_no_auditadas']);
            $t['realizacion_pct']  = $this->pct($aHab + $rHab, $eHab);
            $t['cumplimiento_pct'] = $this->pct($aHab, $eHab);
            $t['calidad_pct']      = $this->pct($aHab, $aHab + $rHab);
            $t['rechazo_pct']      = $this->pct($rHab, $aHab + $rHab);
            // Ratios del N2 sobre piezas de huésped (creditos_hab): mismo universo que E y piezas.
            $t['eficiencia_pct']   = $this->pct($t['creditos_hab'], $t['esperado_creditos']);
            $t['creditos_por_hab'] = $aHab > 0 ? round($t['creditos_hab'] / $aHab, 1) : null;
        }
        unset($t);

        usort($filas, static fn (array $a, array $b): int => strcmp((string) $a['nombre'], (string) $b['nombre']));
        return $filas; // usort ya reindexa: es una lista
    }

    /**
     * Lo que se suma a los días trabajados de la ficha desde noviembre de 2026 (v7.18; arregla H-28). Va
     * aparte para no tocar Asignadas ni créditos, y por fecha del día: un día vale lo mismo en cualquier
     * reporte, también en uno que empieza antes de noviembre.
     *  - Días con un área común que la persona empezó a limpiar; un área sin empezar no cuenta.
     *  - Días con horas anotadas en Cambio Tarea. No tienen hotel: con un hotel filtrado se atribuyen por
     *    hotel_default, igual que la pantalla Cambio Tarea.
     *
     * @param array<int, array<string, string>> $dias uid → fecha local del turno → nombre
     */
    private function completarDiasTrabajados(array &$dias, string $desde, string $hasta, string $hotel): void
    {
        $inicio = max($desde, BonoAseoService::POR_HORA_DESDE . '-01');
        if ($inicio <= $hasta) {
            $p = [$inicio, $hasta];
            $h = $this->hotelCondCreditos($hotel, $p);
            $filas = Database::fetchAll(
                "SELECT DISTINCT asg.usuario_id, u.nombre, asg.fecha
                   FROM #__asignaciones asg
                   JOIN #__usuarios u ON u.id = asg.usuario_id
                   JOIN #__habitaciones h ON h.id = asg.habitacion_id
                   JOIN #__hoteles ho ON ho.id = h.hotel_id
                  WHERE asg.fecha BETWEEN ? AND ?
                    AND h.es_espacio_comun = 1
                        {$h}
                    AND EXISTS (SELECT 1 FROM #__ejecuciones_checklist ec
                                 WHERE ec.asignacion_id = asg.id
                                   AND (" . self::CON_TRABAJO . " OR ec.estado = 'en_progreso' OR ec.cerrada_por_sistema = 1))",
                $p
            );

            $p = [$inicio, $hasta];
            $sql = 'SELECT DISTINCT hoa.usuario_id, u.nombre, hoa.fecha
                      FROM #__horas_otras_areas hoa
                      JOIN #__usuarios u ON u.id = hoa.usuario_id
                     WHERE hoa.fecha BETWEEN ? AND ?';
            if ($hotel !== 'ambos') {
                $sql .= " AND (u.hotel_default = ? OR u.hotel_default = 'ambos')";
                $p[] = $hotel;
            }
            foreach (array_merge($filas, Database::fetchAll($sql, $p)) as $f) {
                $dias[(int) $f['usuario_id']][(string) $f['fecha']] = (string) $f['nombre'];
            }
        }
    }

    /**
     * Vuelta de cada limpieza terminada dentro de su (pieza, fecha del turno, franja). La primera es
     * la vuelta 0. Una limpieza que empieza DESPUÉS de otra que no fue rechazada (aprobada, aprobada
     * por el cierre automático o todavía sin inspeccionar) es trabajo nuevo —el nochero de las 16:00,
     * un turnover— y abre la vuelta siguiente: cuenta como otra pieza asignada. Una re-limpieza tras
     * un RECHAZO sigue en la misma vuelta: es el mismo ciclo, con la escalera 100/50/0.
     * Se calcula con un día de margen a cada lado del rango para que un ciclo reciba la misma vuelta
     * en todas las consultas de la ficha, las que filtran por fecha del turno (Asignadas) y las que
     * filtran por hora de inicio en UTC (créditos, piezas, rechazos).
     *
     * @return array<int, int> ejecucion_id → vuelta
     */
    private function vueltasPorEjecucion(string $desde, string $hasta): array
    {
        $filas = Database::fetchAll(
            "SELECT ec.id, ec.habitacion_id, asg.fecha, asg.franja, a.veredicto
               FROM #__ejecuciones_checklist ec
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
          LEFT JOIN #__auditorias a ON a.ejecucion_id = ec.id
              WHERE ec.estado IN ('completada', 'auditada')
                AND " . self::NO_CERRADA_POR_SISTEMA . "
                AND " . self::sinRelimpieza() . "
                AND asg.fecha BETWEEN ? AND ?
              ORDER BY ec.timestamp_inicio, ec.id",
            [date('Y-m-d', strtotime($desde . ' -1 day')), date('Y-m-d', strtotime($hasta . ' +1 day'))]
        );
        $vueltas = [];
        $ciclos  = []; // pieza:fecha:franja → [vuelta en curso, ¿la última limpieza quedó sin rechazo?]
        foreach ($filas as $f) {
            $base = $f['habitacion_id'] . ':' . $f['fecha'] . ':' . ($f['franja'] ?? '');
            if (!isset($ciclos[$base])) {
                $ciclos[$base] = [0, false];
            } elseif ($ciclos[$base][1]) {
                $ciclos[$base][0]++;
            }
            $vueltas[(int) $f['id']] = $ciclos[$base][0];
            $ciclos[$base][1] = $f['veredicto'] !== 'rechazado';
        }
        return $vueltas;
    }

    /**
     * Registro de un día pasado (v7.20, reunión del 08/11/2026): lo que limpió cada persona, con el
     * estado de ESA limpieza. Lee las limpiezas y no las tarjetas, porque reasignar en la tarde apaga
     * la tarjeta de la mañana (`asignaciones.activa = 0`) y antes esa limpieza desaparecía de la
     * pantalla (caso de Rafael Rodas, 08/11/2026). Si dos personas limpiaron la misma pieza, cada una
     * ve la suya.
     *
     * `totales.piezas` cuenta como «Limpiadas» de la ficha (una por pieza · franja · vuelta, solo de
     * huésped y sin las re-limpiezas de la inspección pre-entrega, que se listan pero no suman).
     * `sin_limpiar` son las tarjetas que le quedaron activas sin una limpieza terminada por esa persona.
     *
     * @return list<array<string, mixed>> una fila por persona, por nombre
     */
    public function registroDelDia(string $fecha, string $hotel, bool $incluirPrueba = false): array
    {
        $filtro = $incluirPrueba ? '' : ' AND ' . HabitacionesPrueba::sqlSinPrueba();
        $params = [$fecha];
        if ($hotel !== 'ambos') {
            $filtro .= ' AND ho.codigo = ?';
            $params[] = $hotel;
        }

        $personas = [];
        $persona = static function (array &$personas, int $uid, string $nombre): void {
            $personas[$uid] ??= [
                'usuario_id' => $uid, 'nombre' => $nombre, 'limpiezas' => [], 'sin_limpiar' => [],
                'totales' => ['piezas' => 0, 'areas' => 0],
            ];
        };
        $lugar = static fn (array $f): array => [
            'habitacion_id' => (int) $f['habitacion_id'],
            'numero'        => (string) $f['numero'],
            'hotel_codigo'  => (string) $f['hotel_codigo'],
            'hotel_nombre'  => (string) $f['hotel_nombre'],
            'es_area'       => (int) $f['es_espacio_comun'] === 1,
        ];

        $vueltas = $this->vueltasPorEjecucion($fecha, $fecha);
        $ciclos = []; // uid → ciclo → true: una pieza limpiada y rechazada y vuelta a limpiar es una sola
        foreach (Database::fetchAll(
            "SELECT ec.id AS ejecucion_id, ec.usuario_id, u.nombre, ec.habitacion_id, ec.timestamp_inicio, ec.timestamp_fin,
                    asg.franja, h.numero, h.es_espacio_comun, ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre, a.veredicto,
                    CASE WHEN " . self::sinRelimpieza() . " THEN 0 ELSE 1 END AS es_relimpieza_entrega
               FROM #__ejecuciones_checklist ec
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
               JOIN #__usuarios u ON u.id = ec.usuario_id
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
          LEFT JOIN #__auditorias a ON a.ejecucion_id = ec.id
              WHERE asg.fecha = ?
                AND ec.estado IN ('completada', 'auditada')
                AND " . self::CON_TRABAJO . "
                    {$filtro}
           ORDER BY ec.timestamp_fin, ec.id",
            $params
        ) as $f) {
            $uid = (int) $f['usuario_id'];
            $persona($personas, $uid, (string) $f['nombre']);
            $esRelimpiezaEntrega = (int) $f['es_relimpieza_entrega'] === 1;
            $personas[$uid]['limpiezas'][] = $lugar($f) + [
                'ejecucion_id'          => (int) $f['ejecucion_id'],
                'pasada'                => self::pasadaDeLimpieza($f['franja'] ?? null, (string) $f['timestamp_inicio']),
                'hora_fin'              => Fechas::horaMinutoLocalDeUtc((string) $f['timestamp_fin']),
                'estado'                => self::ESTADO_REGISTRO[$f['veredicto'] ?? ''] ?? 'sin_inspeccionar',
                'es_relimpieza_entrega' => $esRelimpiezaEntrega,
            ];
            if ($esRelimpiezaEntrega) {
                continue;
            }
            if ((int) $f['es_espacio_comun'] === 1) {
                $personas[$uid]['totales']['areas']++;
                continue;
            }
            $ciclos[$uid][$f['habitacion_id'] . ':' . ($f['franja'] ?? '') . ':' . ($vueltas[(int) $f['ejecucion_id']] ?? 0)] = true;
        }
        foreach ($ciclos as $uid => $deLaPersona) {
            $personas[$uid]['totales']['piezas'] = count($deLaPersona);
        }

        foreach (Database::fetchAll(
            "SELECT asg.usuario_id, u.nombre, asg.habitacion_id, h.numero, h.es_espacio_comun,
                    ho.codigo AS hotel_codigo, ho.nombre AS hotel_nombre
               FROM #__asignaciones asg
               JOIN #__usuarios u ON u.id = asg.usuario_id
               JOIN #__habitaciones h ON h.id = asg.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE asg.fecha = ?
                AND asg.activa = 1
                AND NOT EXISTS (SELECT 1 FROM #__ejecuciones_checklist ec
                                 WHERE ec.asignacion_id = asg.id AND ec.usuario_id = asg.usuario_id
                                   AND ec.estado IN ('completada', 'auditada')
                                   AND " . self::CON_TRABAJO . ")
                    {$filtro}
           ORDER BY ho.codigo, h.numero",
            $params
        ) as $f) {
            $uid = (int) $f['usuario_id'];
            $persona($personas, $uid, (string) $f['nombre']);
            $personas[$uid]['sin_limpiar'][] = $lugar($f);
        }

        $filas = array_values($personas);
        usort($filas, static fn (array $a, array $b): int => strcmp(mb_strtolower($a['nombre']), mb_strtolower($b['nombre'])));
        return $filas;
    }

    /** Estado de una limpieza en el Registro, según el veredicto de su inspección. */
    private const ESTADO_REGISTRO = [
        'aprobado'                 => 'aprobada',
        'aprobado_con_observacion' => 'aprobada_con_observacion',
        'rechazado'                => 'rechazada',
        'aprobado_automatico'      => 'aprobada_automatica',
        'sin_inspeccion'           => 'sin_inspeccion',
    ];

    /**
     * Mañana o tarde de una limpieza en el Registro: la franja si la eligieron y, si no, la hora local
     * en que empezó. El corte queda fijo en las 16:00, la hora del paso de nocheros, para que los días
     * ya pasados no cambien de rótulo si después se mueve esa hora en Ajustes.
     */
    private static function pasadaDeLimpieza(?string $franja, string $timestampInicio): string
    {
        if ($franja !== null && $franja !== '') {
            return mb_convert_case($franja, MB_CASE_TITLE);
        }
        return Fechas::horaLocalDeUtc($timestampInicio) < 16 ? 'Mañana' : 'Tarde';
    }

    /**
     * Trabajador N3: promedio y desviación estándar (σ) del equipo por KPI, y por persona
     * Δ + semáforo. Solo entran al promedio (y reciben semáforo) quienes tienen al menos
     * `min_datos` piezas trabajadas (aprobadas + rechazadas) en el período. Dirección por KPI según la ficha: más=mejor,
     * menos=mejor o informativo (créditos por hab: sin rojo). Tiempo y ritmo (que alertaban hacia los dos
     * lados) salieron en la v7.10. Muta $trabajadores agregando 'cmp' y 'datos_suficientes'.
     *
     * @param list<array<string, mixed>> $trabajadores
     * @param array{sigma_amarillo:int, sigma_rojo:int, min_datos:int, meta_cobertura:int, meta_rechazo:int, meta_aprobacion:int} $config
     * @return array<string, array{promedio:?float, sigma:?float, n:int, direccion:string}>
     */
    private function fichaComparativa(array &$trabajadores, array $config): array
    {
        $direccion = [
            'creditos' => 'mas_mejor', 'habitaciones' => 'mas_mejor',
            'realizacion_pct' => 'mas_mejor', 'cumplimiento_pct' => 'mas_mejor',
            'calidad_pct' => 'mas_mejor', 'eficiencia_pct' => 'mas_mejor',
            'rechazo_pct' => 'menos_mejor',
            'creditos_por_hab' => 'informativo',
        ];

        // El mínimo se mide sobre las piezas TRABAJADAS (aprobadas + rechazadas): si contara solo las
        // aprobadas, quien más rechazos tiene quedaría en «pocos datos», sin semáforo y fuera del promedio.
        foreach ($trabajadores as &$t) {
            $t['datos_suficientes'] = ($t['habitaciones'] + $t['rechazadas_hab']) >= $config['min_datos'];
        }
        unset($t);

        $stats = [];
        foreach ($direccion as $kpi => $dir) {
            $valores = [];
            foreach ($trabajadores as $t) {
                if ($t['datos_suficientes'] && $t[$kpi] !== null) {
                    $valores[] = (float) $t[$kpi];
                }
            }
            $n = count($valores);
            $promedio = $n > 0 ? array_sum($valores) / $n : null;
            $sigma = null;
            if ($promedio !== null && $n > 1) {
                $acum = 0.0;
                foreach ($valores as $v) {
                    $acum += ($v - $promedio) ** 2;
                }
                $sigma = sqrt($acum / $n);
            }
            $stats[$kpi] = [
                'promedio'  => $promedio === null ? null : round($promedio, 1),
                'sigma'     => $sigma === null ? null : round($sigma, 2),
                'n'         => $n,
                'direccion' => $dir,
            ];
        }

        foreach ($trabajadores as &$t) {
            $cmp = [];
            foreach ($direccion as $kpi => $dir) {
                $s = $stats[$kpi];
                if (!$t['datos_suficientes'] || $t[$kpi] === null || $s['promedio'] === null) {
                    $cmp[$kpi] = ['delta' => null, 'z' => null, 'estado' => 'sin_datos'];
                    continue;
                }
                $delta = (float) $t[$kpi] - (float) $s['promedio'];
                $z = ($s['sigma'] !== null && $s['sigma'] > 0) ? abs($delta) / (float) $s['sigma'] : 0.0;
                $ladoAlerta = match ($dir) {
                    'mas_mejor'   => $delta < 0,
                    'menos_mejor' => $delta > 0,
                    default       => false,
                };
                if ($dir === 'informativo') {
                    $estado = 'informativo';
                } elseif (!$ladoAlerta) {
                    $estado = 'ok';
                } elseif ($z >= $config['sigma_rojo']) {
                    $estado = 'critico';
                } elseif ($z >= $config['sigma_amarillo']) {
                    $estado = 'alerta';
                } else {
                    $estado = 'ok';
                }
                $cmp[$kpi] = ['delta' => round($delta, 1), 'z' => round($z, 2), 'estado' => $estado];
            }
            $t['cmp'] = $cmp;
        }
        unset($t);

        return $stats;
    }

    /**
     * Supervisora N1-N3 sobre el universo del filtro (hoy la "sección" = ambos hoteles).
     *
     * @param array{sigma_amarillo:int, sigma_rojo:int, min_datos:int, meta_cobertura:int, meta_rechazo:int, meta_aprobacion:int} $config
     * @return array<string, mixed>
     */
    private function fichaSupervisoras(string $desde, string $hasta, string $hotel, array $config): array
    {
        $actual = $this->seccionSupervisora($desde, $hasta, $hotel);

        // Tendencia: mismo largo de período, inmediatamente anterior.
        $dias = (int) round((strtotime($hasta) - strtotime($desde)) / 86400) + 1;
        $prevHasta = date('Y-m-d', strtotime($desde . ' -1 day'));
        $prevDesde = date('Y-m-d', strtotime($prevHasta . ' -' . ($dias - 1) . ' days'));
        $anterior = $this->seccionSupervisora($prevDesde, $prevHasta, $hotel);

        // Metas configurables en Ajustes → Alertas (defaults de la ficha: cobertura 90 %, rechazo ≤ 5 %,
        // aprobación a la primera ≥ 95 %). Umbral de "alerta" derivado de la meta: 10 puntos por
        // debajo cuando más es mejor, 2 puntos por encima para el rechazo; más allá es "crítico".
        $metaCob = (float) $config['meta_cobertura'];
        $metaRec = (float) $config['meta_rechazo'];
        $metaApr = (float) $config['meta_aprobacion'];
        $seccion = [
            'completadas'       => $actual['completadas'],
            'auditadas_humanas' => $actual['auditadas_humanas'],
            'periodo_anterior'  => ['desde' => $prevDesde, 'hasta' => $prevHasta],
            'cobertura' => $this->kpiVsMeta($actual['cobertura_pct'], $anterior['cobertura_pct'], $metaCob, 'mas_mejor', $metaCob - 10),
            'rechazo'   => $this->kpiVsMeta($actual['rechazo_pct'], $anterior['rechazo_pct'], $metaRec, 'menos_mejor', $metaRec + 2),
            'aprobacion_primera' => $this->kpiVsMeta($actual['aprobacion_pct'], $anterior['aprobacion_pct'], $metaApr, 'mas_mejor', $metaApr - 10),
            // Desglose por turno del trabajador (calendario de Turnos): misma meta de cobertura; sin tendencia.
            'por_turno' => array_map(
                fn (array $t): array => $t + [
                    'cobertura_estado' => $this->kpiVsMeta($t['cobertura_pct'], null, $metaCob, 'mas_mejor', $metaCob - 10)['estado'],
                ],
                $actual['por_turno']
            ),
        ];

        // ── N1 por inspectora (fecha de AUDITORÍA), veredictos humanos, sin el usuario Sistema ──
        $p = Fechas::rangoUtc($desde, $hasta);
        $h = $this->hotelCond($hotel, $p);
        // Sin tiempo por auditación desde la v7.10 (decisión de Nicolás, 18/10/2026).
        $inspectoras = [];
        foreach (Database::fetchAll(
            "SELECT u.id AS usuario_id, u.nombre, COUNT(*) AS total,
                    SUM(CASE WHEN a.veredicto = 'aprobado' THEN 1 ELSE 0 END) AS aprobadas,
                    SUM(CASE WHEN a.veredicto = 'aprobado_con_observacion' THEN 1 ELSE 0 END) AS con_observacion,
                    SUM(CASE WHEN a.veredicto = 'rechazado' THEN 1 ELSE 0 END) AS rechazadas
               FROM #__auditorias a
               JOIN #__usuarios u ON u.id = a.auditor_id
               JOIN #__ejecuciones_checklist ec ON ec.id = a.ejecucion_id
               JOIN #__habitaciones h ON h.id = a.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
              WHERE a.veredicto IN " . self::VEREDICTOS_HUMANOS . "
                AND u.rut <> '" . self::RUT_SISTEMA . "'
                AND " . self::sinRelimpieza() . "
                AND a.created_at >= ? AND a.created_at < ?
                    {$h}
              GROUP BY u.id, u.nombre
              ORDER BY u.nombre",
            $p
        ) as $f) {
            $inspectoras[] = [
                'usuario_id'        => (int) $f['usuario_id'],
                'nombre'            => (string) $f['nombre'],
                'total'             => (int) $f['total'],
                'aprobadas'         => (int) $f['aprobadas'],
                'con_observacion'   => (int) $f['con_observacion'],
                'rechazadas'        => (int) $f['rechazadas'],
                // Aporte a la cobertura: lo que ELLA auditó sobre todo lo limpiado en la sección.
                'aporte_cobertura_pct' => $this->pct((int) $f['total'], $actual['completadas']),
            ];
        }

        // ── N3 entre inspectoras: promedio simple + Δ (son pocas: sin σ, a propósito) ──
        $comparativa = [];
        foreach (['total', 'aporte_cobertura_pct'] as $kpi) {
            $valores = array_filter(array_column($inspectoras, $kpi), static fn ($v) => $v !== null);
            $comparativa[$kpi] = [
                'promedio' => $valores === [] ? null : round(array_sum($valores) / count($valores), 1),
                'n'        => count($valores),
            ];
        }
        foreach ($inspectoras as &$i) {
            $i['cmp'] = [];
            foreach ($comparativa as $kpi => $c) {
                $i['cmp'][$kpi] = ($c['promedio'] === null || $i[$kpi] === null)
                    ? null
                    : round((float) $i[$kpi] - (float) $c['promedio'], 1);
            }
        }
        unset($i);

        // ── Inspección pre-entrega (v7): de las piezas que ELLA aprobó, cuántas aprobó y cuántas rechazó
        // Recepción en el período (columna «Recepción»). Quien solo tiene resultados de Recepción (aprobó en
        // el período anterior y en este no inspeccionó) va al final, fuera del promedio.
        $inspectoras = $this->conRecepcion($inspectoras, $this->recepcionPorSupervisora($desde, $hasta, $hotel), [
            'total' => 0, 'aprobadas' => 0, 'con_observacion' => 0, 'rechazadas' => 0,
            'aporte_cobertura_pct' => null,
            'cmp' => array_fill_keys(array_keys($comparativa), null),
        ]);

        return [
            'seccion'     => $seccion,
            'inspectoras' => $inspectoras,
            'comparativa' => $comparativa,
        ];
    }

    /**
     * Inspección pre-entrega por supervisora (v7, pedido de Nicolás 05/10/2026: su bono de calidad se
     * ve afectado por las piezas que aprobó y Recepción aprobó o rechazó para entregar). Cuenta cada
     * inspección APROBADA por una persona (no el cierre automático) que Recepción revisó en el período:
     * rechazada si Recepción le dio al menos un NO, aprobada si solo SÍ. Ventana = fecha de la revisión de
     * Recepción: un mes cerrado no cambia después.
     *
     * DEFAULT APLICADO (aprobado por el usuario, 05/10/2026): una pieza = una inspección aprobada; el NO
     * manda sobre el SÍ; ventana por fecha de la revisión de Recepción.
     *
     * v7.1 (decisión de Nicolás, 10/10/2026): solo cuentan las revisiones hechas con la pieza Aprobada o
     * Aprobada c/obs. (estado_pieza, la foto que guardó la revisión). Un SÍ/NO a una pieza que ya se ensució
     * o empezó a limpiarse no le cuenta a quien aprobó su última limpieza. Límite conocido: si Cloudbeds
     * fuerza «aprobada» sin limpieza en la app, la revisión queda ligada a la aprobación anterior.
     *
     * @return array<int, array{nombre:string, aprobadas:int, rechazadas:int}> auditor_id → conteo
     */
    private function recepcionPorSupervisora(string $desde, string $hasta, string $hotel): array
    {
        $p = Fechas::rangoUtc($desde, $hasta);
        $h = $this->hotelCond($hotel, $p);
        $filas = Database::fetchAll(
            "SELECT u.id AS usuario_id, u.nombre,
                    SUM(CASE WHEN x.nos > 0 THEN 0 ELSE 1 END) AS aprobadas,
                    SUM(CASE WHEN x.nos > 0 THEN 1 ELSE 0 END) AS rechazadas
               FROM (SELECT r.auditoria_id, SUM(CASE WHEN r.resultado = 'no' THEN 1 ELSE 0 END) AS nos
                       FROM #__revisiones_entrega r
                       JOIN #__habitaciones h ON h.id = r.habitacion_id
                       JOIN #__hoteles ho ON ho.id = h.hotel_id
                      WHERE r.auditoria_id IS NOT NULL
                        AND r.estado_pieza IN ('aprobada', 'aprobada_con_observacion')
                        AND r.created_at >= ? AND r.created_at < ?
                            {$h}
                      GROUP BY r.auditoria_id) x
               JOIN #__auditorias a ON a.id = x.auditoria_id
               JOIN #__usuarios u ON u.id = a.auditor_id
              WHERE a.veredicto IN ('aprobado', 'aprobado_con_observacion')
                AND u.rut <> '" . self::RUT_SISTEMA . "'
              GROUP BY u.id, u.nombre",
            $p
        );
        $porSupervisora = [];
        foreach ($filas as $f) {
            $porSupervisora[(int) $f['usuario_id']] = [
                'nombre'     => (string) $f['nombre'],
                'aprobadas'  => (int) $f['aprobadas'],
                'rechazadas' => (int) $f['rechazadas'],
            ];
        }
        return $porSupervisora;
    }

    /**
     * Suma a cada fila (por usuario_id) la columna «Recepción» (recepcion_aprobadas / recepcion_rechazadas y su
     * recepcion_calidad_pct) y agrega al final, con $vacia en lo demás, a quien solo tiene resultados de
     * Recepción en el período.
     *
     * @param list<array<string, mixed>>                                   $filas
     * @param array<int, array{nombre:string, aprobadas:int, rechazadas:int}> $recepcion
     * @param array<string, mixed>                                          $vacia
     * @return list<array<string, mixed>>
     */
    private function conRecepcion(array $filas, array $recepcion, array $vacia): array
    {
        foreach ($filas as &$fila) {
            $uid = (int) $fila['usuario_id'];
            $fila['recepcion_aprobadas']   = $recepcion[$uid]['aprobadas'] ?? 0;
            $fila['recepcion_rechazadas']  = $recepcion[$uid]['rechazadas'] ?? 0;
            $fila['recepcion_calidad_pct'] = self::calidadRecepcionPct($fila['recepcion_aprobadas'], $fila['recepcion_rechazadas']);
            unset($recepcion[$uid]);
        }
        unset($fila);
        foreach ($recepcion as $uid => $r) {
            $filas[] = ['usuario_id' => $uid, 'nombre' => $r['nombre']] + $vacia + [
                'recepcion_aprobadas'   => $r['aprobadas'],
                'recepcion_rechazadas'  => $r['rechazadas'],
                'recepcion_calidad_pct' => self::calidadRecepcionPct($r['aprobadas'], $r['rechazadas']),
            ];
        }
        return $filas;
    }

    /**
     * Calidad de supervisión según Recepción (fórmula de gerencia, 10/10/2026):
     * (aprobadas − rechazadas) ÷ (aprobadas + rechazadas) × 100, sobre las piezas que la supervisora aprobó y
     * Recepción revisó (las de la columna «Recepción»), con mínimo 0 % (decisión de Nicolás: un período con más
     * NO que SÍ queda en 0 %, no en negativo). Cada NO pesa el doble: 18 SÍ y 2 NO = 80 %. Sin revisiones de
     * Recepción en el período → null («—»): no hay con qué medirla.
     */
    public static function calidadRecepcionPct(int $aprobadas, int $rechazadas): ?float
    {
        $total = $aprobadas + $rechazadas;
        if ($total === 0) {
            return null;
        }
        return max(0.0, round(($aprobadas - $rechazadas) / $total * 100, 1));
    }

    /**
     * Agregados de la sección por FECHA DE LIMPIEZA: cobertura (auditadas humanas ÷ limpiadas),
     * % rechazo y % aprobación a la primera sobre las auditadas humanas. Solo piezas de huésped.
     *
     * Además, el desglose POR TURNO (decisión 17/09: opción A): cada limpieza se clasifica por el
     * turno que tenía SU TRABAJADOR ese día en el calendario de Turnos (usuarios_turnos por fecha
     * del turno de la asignación). Sin calendario ese día → «Sin turno», así se ve también si el
     * calendario se mantiene. El total de la sección es la suma de los turnos (mismas filas).
     *
     * @return array{completadas:int, auditadas_humanas:int, rechazadas:int, aprobadas:int, cobertura_pct:?float, rechazo_pct:?float, aprobacion_pct:?float, por_turno:list<array<string, mixed>>}
     */
    private function seccionSupervisora(string $desde, string $hasta, string $hotel): array
    {
        $p = Fechas::rangoUtc($desde, $hasta);
        $h = $this->hotelCond($hotel, $p);
        // Las limpiezas del personal de apoyo no mueven el rechazo ni la cobertura del equipo.
        $x = ' AND ' . RbacService::sqlSinPermiso('ec.usuario_id', RbacService::PERMISO_EXCLUIDO_KPIS, $p);
        $filas = Database::fetchAll(
            "SELECT t.nombre AS turno, t.hora_inicio,
                    COUNT(*) AS completadas,
                    SUM(CASE WHEN a.veredicto IN " . self::VEREDICTOS_HUMANOS . " THEN 1 ELSE 0 END) AS auditadas_humanas,
                    SUM(CASE WHEN a.veredicto = 'rechazado' THEN 1 ELSE 0 END) AS rechazadas,
                    SUM(CASE WHEN a.veredicto IN ('aprobado', 'aprobado_con_observacion') THEN 1 ELSE 0 END) AS aprobadas
               FROM #__ejecuciones_checklist ec
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
          LEFT JOIN #__auditorias a ON a.ejecucion_id = ec.id
          LEFT JOIN #__usuarios_turnos ut ON ut.usuario_id = ec.usuario_id AND ut.fecha = asg.fecha
          LEFT JOIN #__turnos t ON t.id = ut.turno_id
              WHERE ec.estado IN ('completada', 'auditada')
                AND " . self::NO_CERRADA_POR_SISTEMA . "
                AND " . self::sinRelimpieza() . "
                AND ec.timestamp_inicio >= ? AND ec.timestamp_inicio < ?
                    {$h}{$x}
              GROUP BY t.nombre, t.hora_inicio",
            $p
        );
        // Orden estable en ambos motores: turnos por hora de inicio, «Sin turno» al final.
        usort($filas, static function (array $x, array $y): int {
            if (($x['turno'] === null) !== ($y['turno'] === null)) {
                return $x['turno'] === null ? 1 : -1;
            }
            return strcmp((string) $x['hora_inicio'], (string) $y['hora_inicio'])
                ?: strcmp((string) $x['turno'], (string) $y['turno']);
        });

        $total = ['completadas' => 0, 'auditadas_humanas' => 0, 'rechazadas' => 0, 'aprobadas' => 0];
        $porTurno = [];
        foreach ($filas as $f) {
            $b = [
                'completadas'       => (int) $f['completadas'],
                'auditadas_humanas' => (int) $f['auditadas_humanas'],
                'rechazadas'        => (int) $f['rechazadas'],
                'aprobadas'         => (int) $f['aprobadas'],
            ];
            foreach ($b as $k => $v) {
                $total[$k] += $v;
            }
            $nombre = $f['turno'] === null ? null : (string) $f['turno'];
            $porTurno[] = [
                'turno'  => $nombre ?? '__sin_turno', // centinela fuera del espacio de nombres de turnos.nombre
                'nombre' => $nombre === null ? 'Sin turno' : mb_strtoupper(mb_substr($nombre, 0, 1)) . mb_substr($nombre, 1),
                ...$b,
                'cobertura_pct'  => $this->pct($b['auditadas_humanas'], $b['completadas']),
                'rechazo_pct'    => $this->pct($b['rechazadas'], $b['auditadas_humanas']),
                'aprobacion_pct' => $this->pct($b['aprobadas'], $b['auditadas_humanas']),
            ];
        }

        return [
            'completadas'       => $total['completadas'],
            'auditadas_humanas' => $total['auditadas_humanas'],
            'rechazadas'        => $total['rechazadas'],
            'aprobadas'         => $total['aprobadas'],
            'cobertura_pct'     => $this->pct($total['auditadas_humanas'], $total['completadas']),
            'rechazo_pct'       => $this->pct($total['rechazadas'], $total['auditadas_humanas']),
            'aprobacion_pct'    => $this->pct($total['aprobadas'], $total['auditadas_humanas']),
            'por_turno'         => $porTurno,
        ];
    }

    /**
     * KPI de la sección contra una META (semáforo) y contra el período anterior (tendencia).
     *
     * @return array{valor:?float, meta:float, estado:string, anterior:?float, delta:?float, tendencia:string}
     */
    private function kpiVsMeta(?float $valor, ?float $anterior, float $meta, string $direccion, float $umbralAlerta): array
    {
        if ($valor === null) {
            $estado = 'sin_datos';
        } elseif ($direccion === 'mas_mejor') {
            $estado = $valor >= $meta ? 'ok' : ($valor >= $umbralAlerta ? 'alerta' : 'critico');
        } else {
            $estado = $valor <= $meta ? 'ok' : ($valor <= $umbralAlerta ? 'alerta' : 'critico');
        }
        $delta = ($valor !== null && $anterior !== null) ? round($valor - $anterior, 1) : null;
        $tendencia = 'sin_datos';
        if ($delta !== null) {
            $mejora = $direccion === 'mas_mejor' ? $delta > 0 : $delta < 0;
            $tendencia = abs($delta) < 0.05 ? 'igual' : ($mejora ? 'mejora' : 'empeora');
        }
        return [
            'valor' => $valor, 'meta' => $meta, 'estado' => $estado,
            'anterior' => $anterior, 'delta' => $delta, 'tendencia' => $tendencia,
        ];
    }

    /** Porcentaje a 1 decimal; null si el denominador es 0 (no inventa un 0 %). También lo usa TicketsReporteService. */
    public static function pct(int|float $numerador, int|float $denominador): ?float
    {
        return $denominador > 0 ? round($numerador / $denominador * 100, 1) : null;
    }

    /**
     * Créditos obligatorios vigentes de un template (los que vale una pieza entera para E y R).
     * Una limpieza sin cambio de sábanas no tuvo los ítems «Sábanas» (v7.7): vale sin ellos.
     *
     * @param array<string, int> $cache "template_id:con_sabanas" → créditos, lo mantiene el llamador
     */
    private function creditosObligatorios(int $templateId, array &$cache, bool $conSabanas = true): int
    {
        return $cache[$templateId . ':' . (int) $conSabanas] ??= (int) Database::fetchColumn(
            'SELECT COALESCE(SUM(creditos), 0) FROM #__items_checklist
              WHERE template_id = ? AND obligatorio = 1 AND activo = 1'
                . ($conSabanas ? '' : ' AND es_cambio_sabanas = 0'),
            [$templateId]
        );
    }

    /**
     * Suma los extras de las áreas beta (v7.27, tabla propia) a las filas de créditos ganados, por limpieza y persona.
     * Mismo criterio que los ítems: marcado y no desmarcado por la inspección, y fuera las rechazadas. Solo se agrega
     * una fila nueva si esa persona hizo únicamente extras en esa limpieza (re-limpieza parcial).
     *
     * @param list<mixed> $params los de la consulta de créditos: desde, hasta y, si filtra, el hotel
     * @param list<array<string, mixed>> $filas
     * @return list<array<string, mixed>>
     */
    private function sumarExtrasDeAreas(array $params, string $condHotel, array $filas): array
    {
        $extras = Database::fetchAll(
            "SELECT ex.marcado_por AS usuario_id, u.nombre, ec.id AS ejecucion_id, ec.usuario_id AS dueno_id,
                    ec.habitacion_id, ec.timestamp_inicio, asg.fecha, asg.franja, h.es_espacio_comun, a.veredicto,
                    SUM(CASE WHEN ex.marcado = 1 AND ex.desmarcado_por_auditor = 0 THEN ex.creditos ELSE 0 END) AS creditos,
                    SUM(CASE WHEN ex.marcado = 1 AND ex.desmarcado_por_auditor = 0 THEN 1 ELSE 0 END) AS items_validos
               FROM #__extras_areas_comunes ex
               JOIN #__usuarios u ON u.id = ex.marcado_por
               JOIN #__ejecuciones_checklist ec ON ec.id = ex.ejecucion_id
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
               JOIN #__habitaciones h ON h.id = ec.habitacion_id
               JOIN #__hoteles ho ON ho.id = h.hotel_id
          LEFT JOIN #__auditorias a ON a.ejecucion_id = ec.id
              WHERE ec.estado IN ('completada', 'auditada')
                AND " . self::NO_CERRADA_POR_SISTEMA . "
                AND ex.marcado_por IS NOT NULL
                AND (a.veredicto IS NULL OR a.veredicto <> 'rechazado')
                AND " . self::sinRelimpieza() . "
                AND ec.timestamp_inicio >= ? AND ec.timestamp_inicio < ?
                    {$condHotel}
              GROUP BY ex.marcado_por, u.nombre, ec.id, ec.usuario_id, ec.habitacion_id, ec.timestamp_inicio,
                       asg.fecha, asg.franja, h.es_espacio_comun, a.veredicto",
            $params
        );
        if ($extras === []) {
            return $filas;
        }

        $indice = [];
        foreach ($filas as $i => $f) {
            $indice[$f['ejecucion_id'] . ':' . $f['usuario_id']] = $i;
        }
        foreach ($extras as $e) {
            $clave = $e['ejecucion_id'] . ':' . $e['usuario_id'];
            if (isset($indice[$clave])) {
                $filas[$indice[$clave]]['creditos'] = (int) $filas[$indice[$clave]]['creditos'] + (int) $e['creditos'];
                $filas[$indice[$clave]]['items_validos'] = (int) $filas[$indice[$clave]]['items_validos'] + (int) $e['items_validos'];
            } else {
                $filas[] = $e;
            }
        }
        usort($filas, static fn(array $a, array $b): int => strcmp((string) $a['timestamp_inicio'], (string) $b['timestamp_inicio']));
        return $filas;
    }

    /**
     * Reporte por área común (v7.27): limpiezas válidas del período, con sus créditos de tareas fijas y de extras.
     * Mismo universo que los créditos de la ficha: terminadas por la persona y no rechazadas.
     *
     * @return array{areas: list<array<string, mixed>>, totales: array{limpiezas: int, creditos_base: int, creditos_extras: int, creditos: int}}
     */
    public function resumenAreas(string $desde, string $hasta, string $hotel = 'ambos'): array
    {
        $p = Fechas::rangoUtc($desde, $hasta);
        $hc = $this->hotelCondCreditos($hotel, $p);
        $universo = "FROM #__ejecuciones_checklist ec
               JOIN #__asignaciones asg ON asg.id = ec.asignacion_id
               JOIN #__habitaciones h ON h.id = ec.habitacion_id AND h.es_espacio_comun = 1
               JOIN #__hoteles ho ON ho.id = h.hotel_id
               JOIN #__usuarios u ON u.id = ec.usuario_id
          LEFT JOIN #__auditorias a ON a.ejecucion_id = ec.id
              WHERE ec.estado IN ('completada', 'auditada')
                AND " . self::NO_CERRADA_POR_SISTEMA . "
                AND (a.veredicto IS NULL OR a.veredicto <> 'rechazado')
                AND " . self::sinRelimpieza() . "
                AND ec.timestamp_inicio >= ? AND ec.timestamp_inicio < ?
                    {$hc}";

        $limpiezas = Database::fetchAll(
            "SELECT ec.id, ec.habitacion_id, ec.timestamp_inicio, h.numero, h.area_beta, ho.codigo AS hotel_codigo,
                    asg.fecha, u.nombre AS persona, a.veredicto
             {$universo}
              ORDER BY ho.codigo, h.numero, ec.timestamp_inicio DESC",
            $p
        );
        $base = [];
        foreach (Database::fetchAll(
            "SELECT ec.id, SUM(ic.creditos) AS creditos
               FROM #__ejecuciones_items ei
               JOIN #__items_checklist ic ON ic.id = ei.item_id AND ic.obligatorio = 1
               JOIN #__ejecuciones_checklist ecx ON ecx.id = ei.ejecucion_id
               JOIN (SELECT ec.id {$universo}) ec ON ec.id = ecx.id
              WHERE ei.marcado = 1 AND ei.desmarcado_por_auditor = 0 AND ei.marcado_por IS NOT NULL
              GROUP BY ec.id",
            $p
        ) as $f) {
            $base[(int) $f['id']] = (int) $f['creditos'];
        }
        $extras = [];
        foreach (Database::fetchAll(
            "SELECT ex.ejecucion_id, ex.creditos, t.nombre
               FROM #__extras_areas_comunes ex
               JOIN #__tareas_catalogo t ON t.id = ex.tarea_id
               JOIN (SELECT ec.id {$universo}) ec ON ec.id = ex.ejecucion_id
              WHERE ex.marcado = 1 AND ex.desmarcado_por_auditor = 0 AND ex.marcado_por IS NOT NULL
              ORDER BY ex.id",
            $p
        ) as $f) {
            $extras[(int) $f['ejecucion_id']][] = ['nombre' => (string) $f['nombre'], 'creditos' => (int) $f['creditos']];
        }

        $areas = [];
        $totales = ['limpiezas' => 0, 'creditos_base' => 0, 'creditos_extras' => 0, 'creditos' => 0];
        foreach ($limpiezas as $l) {
            $id = (int) $l['id'];
            $areaId = (int) $l['habitacion_id'];
            $creditosBase = $base[$id] ?? 0;
            $susExtras = $extras[$id] ?? [];
            $creditosExtras = array_sum(array_column($susExtras, 'creditos'));

            $areas[$areaId] ??= [
                'habitacion_id' => $areaId, 'nombre' => (string) $l['numero'], 'hotel_codigo' => (string) $l['hotel_codigo'],
                'beta' => (int) $l['area_beta'] === 1, 'limpiezas' => 0, 'creditos_base' => 0, 'creditos_extras' => 0, 'creditos' => 0, 'detalle' => [],
            ];
            $areas[$areaId]['limpiezas']++;
            $areas[$areaId]['creditos_base'] += $creditosBase;
            $areas[$areaId]['creditos_extras'] += $creditosExtras;
            $areas[$areaId]['creditos'] += $creditosBase + $creditosExtras;
            $areas[$areaId]['detalle'][] = [
                'ejecucion_id' => $id, 'fecha' => (string) $l['fecha'], 'persona' => (string) $l['persona'], 'veredicto' => $l['veredicto'],
                'creditos_base' => $creditosBase, 'creditos_extras' => $creditosExtras, 'extras' => array_column($susExtras, 'nombre'),
            ];
            $totales['limpiezas']++;
            $totales['creditos_base'] += $creditosBase;
            $totales['creditos_extras'] += $creditosExtras;
            $totales['creditos'] += $creditosBase + $creditosExtras;
        }

        return ['areas' => array_values($areas), 'totales' => $totales];
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function hotelCond(string $hotel, array &$params): string
    {
        // Excluye áreas comunes de los KPIs de piezas (tasas de auditoría, productividad):
        // cada query que usa este helper joinea #__habitaciones con alias 'h'. Un solo punto para no
        // contaminar tasas. Ver docs/areas-comunes.md. Los CRÉDITOS usan hotelCondCreditos (abajo).
        // v7.5: tampoco la habitación de prueba (docs/habitacion-prueba.md).
        $cond = ' AND h.es_espacio_comun = 0 AND ' . HabitacionesPrueba::sqlSinPrueba();
        if ($hotel !== 'ambos') {
            $params[] = $hotel;
            $cond .= ' AND ho.codigo = ?';
        }
        return $cond;
    }

    private function hotelCondCreditos(string $hotel, array &$params): string
    {
        // Variante para CRÉDITOS: NO excluye áreas comunes — desde julio 2026 los créditos de los
        // ítems de espacios SUMAN al total del trabajador (pedido de la empresa: hay gente dedicada
        // solo a espacios y su trabajo debe pesar en el KPI). Los demás KPIs siguen solo-piezas.
        // v7.5: la habitación de prueba no suma créditos.
        $cond = ' AND ' . HabitacionesPrueba::sqlSinPrueba();
        if ($hotel !== 'ambos') {
            $params[] = $hotel;
            $cond .= ' AND ho.codigo = ?';
        }
        return $cond;
    }

    private function userCond(?int $usuarioId, array &$params, string $alias = 'ec'): string
    {
        if ($usuarioId !== null) {
            $params[] = $usuarioId;
            return " AND {$alias}.usuario_id = ?";
        }
        return '';
    }

    /** Texto de la jornada del usuario en planillas; vacío si nadie la ha definido. */
    private static function jornadaLabel(?string $jornada): string
    {
        return match ($jornada) {
            'completa' => 'Tiempo completo',
            'parcial'  => 'Tiempo parcial',
            default    => '',
        };
    }

    private function estadoLabel(string $estado): string
    {
        return match ($estado) {
            'ok'          => 'OK',
            'alerta'      => 'Alerta',
            'critico'     => 'Crítico',
            'informativo' => 'Informativo',
            default       => 'Sin datos',
        };
    }

    /** @return array<string, string> */
    private function kpiMetadata(): array
    {
        return [
            'tasa_rechazo'       => 'Tasa de rechazo',
            'eficiencia'         => 'Eficiencia del equipo',
            'creditos'           => 'Créditos obtenidos',
            'aprobacion_primera' => 'Aprobación a la primera',
            'productividad'      => 'Productividad promedio',
            'tasa_desmarcados'   => 'Tasa de ítems desmarcados',
            'limpiadas'          => 'Habitaciones limpiadas',
        ];
    }
}
