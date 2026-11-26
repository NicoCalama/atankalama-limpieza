<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Logger;
use Atankalama\Limpieza\Helpers\Fechas;
use Atankalama\Limpieza\Models\Ticket;

/**
 * v7.29: Reportes → Operaciones → Tickets (pedido de la jefatura, noviembre de 2026). Ver docs/tickets.md §9.
 *
 * Una sola definición para todo el reporte (y para el resumen por correo):
 *   - Con cierre = resuelto o cerrado; pendiente = abierto o en progreso (Ticket::ESTADOS_*).
 *   - Horas de cierre = resuelto_at − created_at, solo si HOY tiene cierre: el resuelto_at viejo de un ticket
 *     reabierto no cuenta. Sin SLA.
 *   - 1.ª respuesta = lo primero entre un comentario de alguien distinto de quien lo reportó y la primera salida
 *     de «abierto» (audit ticket.cambiar_estado). Asignar no cuenta. Depende de que audit_log no se purgue
 *     (AUDIT_RETENTION_DAYS = 0).
 *   - Días de Chile (Fechas). La PRUEBA queda fuera. Nunca se lee el título ni la descripción de un ticket.
 *   - La clasificación se agrupa por NOMBRE entre las listas de los hoteles: la clave de una opción es 'n:' + su
 *     nombre sin tildes ni mayúsculas. Filas propias: «Clasificación anterior» (e:anterior), «(sin clasificar)»
 *     (e:sin_clasificar) y «(sin detalle)» (e:sin_detalle: un ticket que termina en el Dónde, o el tipo de
 *     nivel Lugar que solo puede venir de la ventana del deploy).
 *   - Los filtros de clasificación van en cascada también en el servidor: Dónde sin Lugar, o Qué pasó sin Dónde,
 *     se ignoran (no existe la vista «por qué pasó»). Un filtro que no existe se ignora y vuelve normalizado.
 */
final class TicketsReporteService
{
    public const CLAVE_ALZA = 'reportes_tickets_alza_pct';
    public const CLAVE_MUESTRA = 'reportes_tickets_min_muestra';

    /** Correos (dec. 9): marcas en cloudbeds_config del último período enviado, la hora y el permiso. */
    public const MARCA_SEMANA = 'tickets_correo_semana';
    public const MARCA_MES = 'tickets_correo_mes';
    public const HORA_CORREO = '08:00';
    public const PERMISO_CORREO = 'reportes.recibir_tickets_correo';

    public const ANTERIOR = 'e:anterior';
    public const SIN_CLASIFICAR = 'e:sin_clasificar';
    public const SIN_DETALLE = 'e:sin_detalle';

    private const NOMBRE_SIN_CLASIFICAR = '(sin clasificar)';
    private const NOMBRE_SIN_DETALLE = '(sin detalle)';
    /** Orden fijo de las filas propias, después de las opciones de las listas. */
    private const ORDEN_ESPECIALES = [self::ANTERIOR => 1, self::SIN_CLASIFICAR => 2, self::SIN_DETALLE => 3];
    private const NIVELES = ['lugar', 'donde', 'que_paso'];
    private const NOMBRE_ESTADO = [
        Ticket::ESTADO_ABIERTO => 'Abierto',
        Ticket::ESTADO_EN_PROGRESO => 'En progreso',
        Ticket::ESTADO_RESUELTO => 'Resuelto',
        Ticket::ESTADO_CERRADO => 'Cerrado',
    ];
    private const NOMBRE_PRIORIDAD = [
        Ticket::PRIORIDAD_BAJA => 'Baja',
        Ticket::PRIORIDAD_NORMAL => 'Normal',
        Ticket::PRIORIDAD_ALTA => 'Alta',
        Ticket::PRIORIDAD_URGENTE => 'Urgente',
    ];
    /** Formato fijo de Logger::audit (json_encode sin espacios): lo fija ReportesTicketsV729Test. */
    private const LIKE_SALIDA_DE_ABIERTO = '%"desde":"abierto"%';
    private const LIKE_HASTA_RESUELTO = '%"hasta":"resuelto"%';

    /** @var array<int, array{0: string, 1: string, 2: string}> tipo_id → claves [lugar, dónde, qué pasó] */
    private array $caminos = [];
    /** @var array<string, string> ruta de claves ('n:pieza', 'n:pieza|n:inodoro', …) → nombre a mostrar */
    private array $nombres = [];
    /** @var list<array<string, mixed>> */
    private array $nodos = [];

    public function __construct(
        private readonly ListasOpcionesService $listas = new ListasOpcionesService(),
        private readonly AlertasService $alertas = new AlertasService(),
    ) {
    }

    /**
     * El reporte completo de la pestaña (R1–R4, R7, R9 y R10; R8 es el preset «Mes calendario»). «Por persona»
     * (R5 y R6) solo se calcula con $conPersonas, que el controller saca de reportes.ver_tickets_personas; sin él
     * `por_persona` es null y ningún nombre sale de aquí.
     *
     * @param array{lugar?: string, donde?: string, que_paso?: string} $clasif claves de la clasificación
     * @return array<string, mixed>
     */
    public function reporte(string $desde, string $hasta, string $hotel = 'ambos', array $clasif = [], ?string $hoy = null, bool $conPersonas = false): array
    {
        return $this->armar($desde, $hasta, $hotel, $clasif, $hoy, $conPersonas)[0];
    }

    /**
     * El reporte y los tickets del período que lo forman (ya filtrados), para que el Excel no los lea dos veces.
     *
     * @param array{lugar?: string, donde?: string, que_paso?: string} $clasif
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function armar(string $desde, string $hasta, string $hotel, array $clasif, ?string $hoy, bool $conPersonas = false): array
    {
        $hoy ??= date('Y-m-d');
        // El período termina hoy: días que no pasan bajarían los tickets por día (R9) y dibujarían ceros (R7).
        if ($hasta > $hoy) {
            $hasta = $hoy;
        }
        if ($desde > $hasta) {
            $desde = $hasta;
        }
        $todos = $this->hoteles();
        $hotelId = null;
        foreach ($todos as $h) {
            if ($h['codigo'] === $hotel) {
                $hotelId = $h['id'];
            }
        }
        $this->cargarCaminos();
        $opciones = $this->opciones($hotelId);
        $filtro = $this->normalizarClasificacion($clasif, $opciones);
        $config = $this->config();

        [$ini, $fin] = Fechas::rangoUtc($desde, $hasta);
        $tickets = array_values(array_filter(
            $this->leerTickets($ini, $fin, $hotelId),
            fn (array $t): bool => $this->coincide($t['camino'], $filtro)
        ));

        // Hoteles del reporte: los activos y los que tienen tickets en el período; con un hotel elegido, solo ese.
        $conTickets = array_flip(array_column($tickets, 'hotel_id'));
        $hoteles = array_values(array_filter(
            $todos,
            static fn (array $h): bool => $hotelId !== null ? $h['id'] === $hotelId : ($h['activo'] || isset($conTickets[$h['id']]))
        ));

        return [[
            'filtros' => [
                'desde' => $desde, 'hasta' => $hasta, 'hotel' => $hotelId === null ? 'ambos' : $hotel,
                'lugar' => $filtro['lugar'] ?? '', 'donde' => $filtro['donde'] ?? '', 'que_paso' => $filtro['que_paso'] ?? '',
            ],
            'hoy' => $hoy,
            'config' => $config,
            'opciones' => ['lugares' => $opciones],
            'hoteles' => array_map(static fn (array $h): array => ['id' => $h['id'], 'codigo' => $h['codigo'], 'nombre' => $h['nombre']], $hoteles),
            'resumen' => $this->resumen($tickets, $hotelId, $filtro),
            'por_hotel' => $this->porHotel($tickets, $hoteles),
            'por_lugar' => $this->porLugar($tickets),
            'hotel_x_lugar' => $this->hotelPorLugar($tickets, $hoteles, $filtro, $config['min_muestra']),
            'por_dia' => $this->porDia($tickets, $hoteles, $desde, $hasta),
            'comparativo' => $this->comparativo($tickets, $desde, $hasta, $hoy, $hotelId, $filtro, $config),
            'por_pieza' => $this->porPieza($tickets, $hoy, $hotelId, $filtro, $config['min_muestra']),
            'por_persona' => $conPersonas ? $this->porPersona($tickets, $ini, $fin, $hotelId, $filtro, $hoy, $config['min_muestra']) : null,
        ], $tickets];
    }

    /**
     * Las hojas del Excel. «Quién reporta» y «Por persona» van solo con $conPersonas (reportes.ver_tickets_personas).
     * «Datos» tiene una fila por ticket, sin título, descripción ni nombres de personas, y una columna por nivel de
     * la clasificación.
     *
     * @param array{lugar?: string, donde?: string, que_paso?: string} $clasif
     * @return array<string, list<list<string|int|float|null>>>
     */
    public function hojasReporte(string $desde, string $hasta, string $hotel = 'ambos', array $clasif = [], ?string $hoy = null, bool $conPersonas = false): array
    {
        [$rep, $tickets] = $this->armar($desde, $hasta, $hotel, $clasif, $hoy, $conPersonas);
        $fecha = static fn (?string $iso): string => $iso === null ? '' : implode('/', array_reverse(explode('-', $iso)));
        $hotelNombre = [];
        foreach ($this->hoteles() as $h) {
            $hotelNombre[$h['id']] = $h['nombre'];
        }
        $encCifras = ['Tickets', 'Con cierre', 'Pendientes', '% con cierre', 'Horas prom. de cierre', 'n (cierre)',
            'Horas prom. a la 1.ª respuesta', 'n (respuesta)', 'Sin respuesta', 'Con cierre sin hora'];
        $cifras = static fn (array $c): array => [
            $c['creados'], $c['con_cierre'], $c['pendientes'], $c['pct_con_cierre'], $c['horas_cierre'], $c['n_cierre'],
            $c['horas_respuesta'], $c['n_respuesta'], $c['sin_respuesta'], $c['con_cierre_sin_hora'],
        ];

        // Resumen (R1 + R2)
        $f = $rep['filtros'];
        $r = $rep['resumen'];
        $resumen = [
            ['Período', $fecha($f['desde']) . ' al ' . $fecha($f['hasta'])],
            ['Hotel', $f['hotel'] === 'ambos' ? 'Todos' : ($rep['hoteles'][0]['nombre'] ?? '')],
            ['Clasificación', $this->textoFiltro($f)],
            [],
            ['Tickets creados', $r['total']],
            ['Primer ticket', $fecha($r['primera_fecha'])],
            ['Último ticket', $fecha($r['ultima_fecha'])],
        ];
        foreach ($r['por_estado'] as $e) {
            $resumen[] = [$e['nombre'], $e['n'], $e['pct']];
        }
        $resumen[] = ['Pendientes sin responsable hoy (sin período)', $r['pendientes_sin_responsable_hoy']];
        $resumen[] = ['Con cierre sin hora', $r['avisos']['con_cierre_sin_hora']];
        $resumen[] = ['En «Clasificación anterior»', $r['avisos']['clasificacion_anterior']];
        $resumen[] = ['Sin clasificar', $r['avisos']['sin_clasificar']];
        $resumen[] = ['Sin pieza ni área', $r['avisos']['sin_pieza']];
        $resumen[] = [];
        $resumen[] = array_merge(['Hotel'], $encCifras);
        foreach ($rep['por_hotel']['filas'] as $h) {
            $resumen[] = array_merge([$h['nombre']], $cifras($h));
        }
        $resumen[] = array_merge(['TOTAL'], $cifras($rep['por_hotel']['total']));

        // Por lugar (R3), con subtotales por Lugar y por Dónde
        $lugares = [array_merge(['Lugar', 'Dónde', 'Qué pasó', '% del nivel de arriba'], $encCifras)];
        foreach ($rep['por_lugar'] as $l) {
            $lugares[] = array_merge([$l['nombre'], '', '', $l['pct']], $cifras($l));
            foreach ($l['donde'] as $d) {
                $lugares[] = array_merge([$l['nombre'], $d['nombre'], '', $d['pct']], $cifras($d));
                foreach ($d['que_paso'] as $q) {
                    $lugares[] = array_merge([$l['nombre'], $d['nombre'], $q['nombre'], $q['pct']], $cifras($q));
                }
            }
        }

        // Hotel × lugar (R4), en formato largo: una fila por hotel y columna del nivel
        $hx = $rep['hotel_x_lugar'];
        $matriz = [['Hotel', self::nombreNivel($hx['nivel']), 'Tickets', 'Horas prom. de cierre', 'n (cierre)', 'Pocos datos']];
        foreach ($hx['filas'] as $fila) {
            foreach ($hx['columnas'] as $col) {
                $c = $fila['celdas'][$col['clave']];
                $matriz[] = [$fila['nombre'], $col['nombre'], $c['creados'], $c['pocos_datos'] ? null : $c['horas_cierre'], $c['n_cierre'], $c['pocos_datos'] ? 'Sí' : 'No'];
            }
        }

        // Por día (R7)
        $dias = [array_merge(['Fecha', 'Total'], array_column($rep['hoteles'], 'nombre'))];
        foreach ($rep['por_dia']['dias'] as $d) {
            $dias[] = array_merge([$fecha($d['fecha']), $d['total']], $d['por_hotel']);
        }

        // Comparativo (R9) y su serie semanal
        $cmp = $rep['comparativo'];
        $comparativo = [
            ['Período actual', $fecha($cmp['actual']['desde']) . ' al ' . $fecha($cmp['actual']['hasta']), $cmp['actual']['dias'] . ' días'],
            ['Período anterior', $fecha($cmp['anterior']['desde']) . ' al ' . $fecha($cmp['anterior']['hasta']), $cmp['anterior']['dias'] . ' días'],
            ['Alza desde', $rep['config']['alza_pct'] . ' %', 'con al menos ' . $rep['config']['min_muestra'] . ' tickets en el anterior'],
        ];
        if ($cmp['aviso_anterior'] > 0) {
            $comparativo[] = ['Aviso', 'El período anterior tiene ' . $cmp['aviso_anterior'] . ' tickets en «Clasificación anterior».'];
        }
        $comparativo[] = [];
        $comparativo[] = ['Lugar', 'Dónde', 'Actual', 'Anterior', 'Por día (actual)', 'Por día (anterior)', 'Variación %', 'Marca'];
        $marca = static fn (?string $m): string => match ($m) {
            'alza' => '▲ Alza',
            'sin_base' => 'Sin base para comparar',
            default => '',
        };
        $t = $cmp['total'];
        $comparativo[] = ['TOTAL', '', $t['actual'], $t['anterior'], $t['por_dia_actual'], $t['por_dia_anterior'], $t['variacion'], $marca($t['marca'])];
        foreach ($cmp['filas'] as $fila) {
            $comparativo[] = [
                $fila['lugar'], $fila['nivel'] === 'donde' ? $fila['nombre'] : '', $fila['actual'], $fila['anterior'],
                $fila['por_dia_actual'], $fila['por_dia_anterior'], $fila['variacion'], $marca($fila['marca']),
            ];
        }
        $comparativo[] = [];
        $comparativo[] = ['Por semana (lunes a domingo)'];
        $comparativo[] = ['Semana actual', 'Días', 'Tickets', 'Semana anterior', 'Días', 'Tickets'];
        $semA = $cmp['por_semana']['actual'];
        $semB = $cmp['por_semana']['anterior'];
        for ($i = 0, $n = max(count($semA), count($semB)); $i < $n; $i++) {
            $a = $semA[$i] ?? null;
            $b = $semB[$i] ?? null;
            $comparativo[] = [
                $a === null ? '' : $fecha($a['desde']) . ' al ' . $fecha($a['hasta']), $a['dias'] ?? null, $a['tickets'] ?? null,
                $b === null ? '' : $fecha($b['desde']) . ' al ' . $fecha($b['hasta']), $b['dias'] ?? null, $b['tickets'] ?? null,
            ];
        }

        // Por pieza o área (R10) y «Sin pieza»
        $pp = $rep['por_pieza'];
        $col30 = 'Últimos 30 días (al ' . $fecha($pp['ultimos_30']['hasta']) . ')';
        $piezas = [['Hotel', 'Pieza o área', 'Tipo', 'Tickets', $col30, 'Dónde más frecuente', 'Dónde distintos', 'Primero', 'Último', 'Reincidente']];
        foreach ($pp['filas'] as $p) {
            $piezas[] = [
                $hotelNombre[$p['hotel_id']] ?? '', $p['numero'], $p['es_area'] ? 'Área común' : 'Pieza', $p['tickets'], $p['ultimos_30'],
                $p['donde_frecuente'], $p['donde_distintos'], $fecha($p['primero']), $fecha($p['ultimo']), $p['reincidente'] ? 'Sí' : 'No',
            ];
        }
        $piezas[] = [];
        $piezas[] = ['Sin pieza ni área, por lugar', '', '', 'Tickets', $col30];
        foreach ($pp['sin_pieza'] as $s) {
            $piezas[] = [$s['nombre'], '', '', $s['tickets'], $s['ultimos_30']];
        }

        // Datos: una fila por ticket
        $datos = [['N°', 'Fecha', 'Hora', 'Hotel', 'Lugar', 'Pieza o área', 'Dónde', 'Qué pasó', 'Estado', 'Prioridad', 'Horas a la 1.ª respuesta', 'Horas de cierre']];
        foreach ($tickets as $tk) {
            [$k1, $k2, $k3] = $tk['camino'];
            $datos[] = [
                $tk['id'], $fecha($tk['fecha']), $tk['hora'], $hotelNombre[$tk['hotel_id']] ?? '',
                $this->nombre($k1), $tk['habitacion_numero'] ?? '', $this->nombre("{$k1}|{$k2}"), $this->nombre("{$k1}|{$k2}|{$k3}"),
                self::NOMBRE_ESTADO[$tk['estado']] ?? $tk['estado'], self::NOMBRE_PRIORIDAD[$tk['prioridad']] ?? $tk['prioridad'],
                $tk['horas_respuesta'] === null ? null : round($tk['horas_respuesta'], 1),
                $tk['horas_cierre'] === null ? null : round($tk['horas_cierre'], 1),
            ];
        }

        $hojas = [
            'Resumen' => $resumen,
            'Por lugar' => $lugares,
            'Hotel x lugar' => $matriz,
            'Por día' => $dias,
            'Comparativo' => $comparativo,
            'Por pieza o área' => $piezas,
        ];

        // Por persona (R5 y R6): solo con el permiso; «Datos» sigue sin nombres.
        $pp = $rep['por_persona'];
        if ($pp !== null) {
            $quien = [['Persona', 'Tickets reportados', '% del total']];
            foreach ($pp['quien_reporta'] as $q) {
                $quien[] = [$q['nombre'], $q['creados'], $q['pct']];
            }
            $persona = [
                ['Quién marcó resuelto (por la fecha en que lo marcó; solo tickets que hoy tienen cierre)'],
                ['Persona', 'Resueltos', 'Horas prom. desde la creación', 'Horas máx. desde la creación', 'Pocos datos'],
            ];
            foreach ($pp['resolvieron'] as $r) {
                $persona[] = [$r['nombre'], $r['resueltos'], $r['horas_promedio'], $r['horas_maximo'], $r['pocos_datos'] ? 'Sí' : 'No'];
            }
            $persona[] = ['Cerrados sin marcar resuelto', $pp['cerrados_sin_resolver']];
            $persona[] = [];
            $persona[] = ['Pendientes por responsable (hoy, sin período; un ticket con dos responsables cuenta para los dos)'];
            $persona[] = ['Persona', 'Pendientes', 'Días prom. desde la creación', 'Días del más antiguo'];
            foreach ($pp['pendientes_por_responsable'] as $r) {
                $persona[] = [$r['nombre'], $r['pendientes'], $r['dias_promedio'], $r['dias_maximo']];
            }
            $sr = $pp['pendientes_sin_responsable'];
            $persona[] = ['Sin responsable', $sr['pendientes'], $sr['dias_promedio'], $sr['dias_maximo']];
            $hojas['Quién reporta'] = $quien;
            $hojas['Por persona'] = $persona;
        }
        $hojas['Datos'] = $datos;
        return $hojas;
    }

    // ───────────────────────────── Correos ─────────────────────────────

    /**
     * Los resúmenes por correo (dec. 9), desde el tick de sync-cloudbeds.php. El semanal sale el lunes desde las
     * 08:00 sobre lunes a domingo de la semana anterior; el mensual, el día 1 desde las 08:00 sobre el mes anterior
     * (un lunes 1 salen los dos). Solo el período más reciente ya «debido», sin acumular atrasados: un lunes sin
     * tick sale el martes. La primera vez la marca se crea con ese período SIN enviar (el deploy no dispara correos).
     * Una falla de envío queda en el log y no se reintenta.
     *
     * @return array{semanal: ?int, mensual: ?int} null = no tocaba; un número = correos enviados
     */
    public function enviarResumenesSiToca(string $hoy, string $hora, ?EmailService $email = null): array
    {
        $email ??= new EmailService();
        $dia = new \DateTimeImmutable($hoy . ' 12:00:00');
        $antesDeLaHora = $hora < self::HORA_CORREO;
        $lunes = $dia->modify('-' . ((int) $dia->format('N') - 1) . ' days');
        $semana = $lunes->modify($antesDeLaHora && $dia == $lunes ? '-14 days' : '-7 days');
        $mes = $dia->modify('first day of this month')->modify($antesDeLaHora && $dia->format('j') === '1' ? '-2 months' : '-1 month');

        $salida = ['semanal' => null, 'mensual' => null];
        if ($this->reclamarEnvio(self::MARCA_SEMANA, $semana->format('Y-m-d'))) {
            $salida['semanal'] = $this->enviarResumen($email, $semana->format('Y-m-d'), $semana->modify('+6 days')->format('Y-m-d'), $hoy, false);
        }
        if ($this->reclamarEnvio(self::MARCA_MES, $mes->format('Y-m'))) {
            $salida['mensual'] = $this->enviarResumen($email, $mes->format('Y-m-d'), $mes->format('Y-m-t'), $hoy, true);
        }
        return $salida;
    }

    /**
     * true si este tick se queda con el envío del período. La primera vez crea la marca con el período ya debido
     * (INSERT OR IGNORE: dos ticks cruzados no chocan) y no envía; después, solo el UPDATE que logra mover la marca
     * hacia adelante envía, así dos ticks no duplican.
     */
    private function reclamarEnvio(string $clave, string $debido): bool
    {
        Database::execute(
            'INSERT OR IGNORE INTO #__cloudbeds_config (clave, valor, descripcion) VALUES (?, ?, ?)',
            [$clave, $debido, 'Último período enviado del resumen de tickets por correo (v7.29)']
        );
        return Database::execute(
            "UPDATE #__cloudbeds_config SET valor = ?, updated_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE clave = ? AND valor < ?",
            [$debido, $clave, $debido]
        ) === 1;
    }

    /**
     * Un correo por destinatario con el reporte del período (todos los hoteles, sin filtros ni personas). La marca
     * ya se movió: lo que falle aquí queda en el log de la app (no se reintenta, como un fallo de SMTP).
     */
    private function enviarResumen(EmailService $email, string $desde, string $hasta, string $hoy, bool $esMes): int
    {
        if (!$email->habilitado()) {
            Logger::error('tickets', 'Resumen de tickets por correo sin enviar: el correo no está configurado', ['desde' => $desde, 'hasta' => $hasta]);
            return 0;
        }
        try {
            $rep = $this->reporte($desde, $hasta, 'ambos', [], $hoy);
            $destinatarios = (new ReportesService())->destinatariosConEmail(self::PERMISO_CORREO);
        } catch (\Throwable $ex) {
            Logger::error('tickets', 'Resumen de tickets por correo sin enviar: falló el reporte', ['desde' => $desde, 'hasta' => $hasta, 'error' => $ex->getMessage()]);
            throw $ex;
        }
        $n = $rep['resumen']['total'];
        $corta = static fn (string $f): string => substr($f, 8, 2) . '/' . substr($f, 5, 2);
        if ($esMes) {
            $mes = HorasExtrasService::nombreMes(substr($desde, 0, 7));
            $asunto = 'Tickets de ' . $mes . ': ' . $n;
            $subtitulo = 'Resumen de ' . $mes;
        } else {
            $asunto = 'Tickets de la semana ' . $corta($desde) . ' al ' . $corta($hasta) . ': ' . $n;
            $subtitulo = 'Resumen de la semana del ' . $corta($desde) . ' al ' . $corta($hasta) . '/' . substr($hasta, 0, 4);
        }
        $enviados = 0;
        foreach ($destinatarios as $d) {
            if ($email->enviarResumenTickets((string) $d['email'], (string) $d['nombre'], $asunto, $subtitulo, $rep)) {
                $enviados++;
                continue;
            }
            Logger::error('tickets', 'No se pudo enviar el resumen de tickets por correo', ['usuario_id' => (int) $d['id'], 'asunto' => $asunto]);
        }
        Logger::info('tickets', 'Resumen de tickets por correo', ['asunto' => $asunto, 'enviados' => $enviados]);
        return $enviados;
    }

    /**
     * Período con el que se compara (R9, regla igual para la pantalla y el correo). Es mes calendario si empieza
     * el día 1 y termina el último día de ese mes, o termina hoy dentro de ese mes (el mes en curso): entonces se
     * compara con el mes anterior completo. Si no, con el período del mismo largo justo antes.
     *
     * @return array{desde: string, hasta: string, es_mes: bool}
     */
    public static function periodoAnterior(string $desde, string $hasta, string $hoy): array
    {
        // Mediodía: en Chile el cambio de hora salta la medianoche y un 00:00 inexistente correría el día.
        $d = new \DateTimeImmutable($desde . ' 12:00:00');
        $h = new \DateTimeImmutable($hasta . ' 12:00:00');
        $esMes = $d->format('d') === '01'
            && ($hasta === $d->format('Y-m-t') || ($hasta === $hoy && substr($hoy, 0, 7) === $d->format('Y-m')));
        if ($esMes) {
            $ini = $d->modify('first day of previous month');
            return ['desde' => $ini->format('Y-m-d'), 'hasta' => $ini->format('Y-m-t'), 'es_mes' => true];
        }
        $dias = (int) $d->diff($h)->days + 1;
        $finAnt = $d->modify('-1 day');
        return ['desde' => $finAnt->modify('-' . ($dias - 1) . ' days')->format('Y-m-d'), 'hasta' => $finAnt->format('Y-m-d'), 'es_mes' => false];
    }

    /** Clave de agrupación de una opción de la lista: el nombre sin tildes, sin mayúsculas y con la «ñ» como «n». */
    public static function clave(string $nombre): string
    {
        $texto = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $nombre)));
        return 'n:' . strtr($texto, [
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);
    }

    // ───────────────────────────── Lectura ─────────────────────────────

    /** @return list<array{id: int, codigo: string, nombre: string, activo: bool}> */
    private function hoteles(): array
    {
        return array_map(static fn (array $f): array => [
            'id' => (int) $f['id'],
            'codigo' => (string) $f['codigo'],
            'nombre' => (string) $f['nombre'],
            'activo' => (int) $f['activo'] === 1,
        ], Database::fetchAll('SELECT id, codigo, nombre, activo FROM #__hoteles ORDER BY id'));
    }

    /** @return array{alza_pct: int, min_muestra: int} */
    private function config(): array
    {
        return [
            'alza_pct' => max(1, $this->alertas->obtenerConfigInt(self::CLAVE_ALZA)),
            'min_muestra' => max(1, $this->alertas->obtenerConfigInt(self::CLAVE_MUESTRA)),
        ];
    }

    /**
     * Los tickets creados en el rango UTC, con su camino en la clasificación y sus horas. Una consulta portable:
     * por dentro, el primer comentario de otra persona y la primera salida de «abierto»; en el medio, la 1.ª
     * respuesta (sin LEAST, que SQLite no tiene); por fuera, las duraciones con diffMinutosSql.
     *
     * @return list<array<string, mixed>>
     */
    private function leerTickets(string $ini, string $fin, ?int $hotelId): array
    {
        $conCierre = "'" . implode("', '", Ticket::ESTADOS_CON_CIERRE) . "'";
        $sql = 'SELECT b.*, ' . Database::diffMinutosSql('b.created_at', 'b.cierre_at') . ' AS min_cierre, '
            . Database::diffMinutosSql('b.created_at', 'b.respuesta_at') . " AS min_respuesta
              FROM (
                SELECT a.*,
                       CASE WHEN a.primer_comentario IS NULL THEN a.primera_salida
                            WHEN a.primera_salida IS NULL OR a.primer_comentario < a.primera_salida THEN a.primer_comentario
                            ELSE a.primera_salida END AS respuesta_at
                  FROM (
                    SELECT t.id, t.hotel_id, t.habitacion_id, t.tipo_id, t.estado, t.prioridad, t.created_at, t.levantado_por,
                           hab.numero AS habitacion_numero, hab.es_espacio_comun,
                           CASE WHEN t.estado IN ({$conCierre}) THEN t.resuelto_at ELSE NULL END AS cierre_at,
                           (SELECT MIN(c.created_at) FROM #__tickets_comentarios c
                             WHERE c.ticket_id = t.id AND c.usuario_id <> t.levantado_por) AS primer_comentario,
                           (SELECT MIN(al.created_at) FROM #__audit_log al
                             WHERE al.entidad = 'ticket' AND al.entidad_id = t.id
                               AND al.accion = 'ticket.cambiar_estado' AND al.detalles_json LIKE ?) AS primera_salida
                      FROM #__tickets t
                 LEFT JOIN #__habitaciones hab ON hab.id = t.habitacion_id
                     WHERE t.created_at >= ? AND t.created_at < ?
                       AND (hab.id IS NULL OR " . HabitacionesPrueba::sqlSinPrueba('hab') . ')'
            . ($hotelId !== null ? ' AND t.hotel_id = ?' : '') . '
                  ) a
              ) b
          ORDER BY b.created_at, b.id';
        $params = [self::LIKE_SALIDA_DE_ABIERTO, $ini, $fin];
        if ($hotelId !== null) {
            $params[] = $hotelId;
        }

        $salida = [];
        foreach (Database::fetchAll($sql, $params) as $f) {
            $creado = (string) $f['created_at'];
            $estado = (string) $f['estado'];
            $salida[] = [
                'id' => (int) $f['id'],
                'hotel_id' => (int) $f['hotel_id'],
                'habitacion_id' => $f['habitacion_id'] === null ? null : (int) $f['habitacion_id'],
                'habitacion_numero' => $f['habitacion_numero'] === null ? null : (string) $f['habitacion_numero'],
                'es_area' => (int) ($f['es_espacio_comun'] ?? 0) === 1,
                'estado' => $estado,
                'prioridad' => (string) $f['prioridad'],
                'levantado_por' => (int) $f['levantado_por'],
                'created_at' => $creado,
                'fecha' => Fechas::fechaLocalDeUtc($creado),
                'hora' => Fechas::horaMinutoLocalDeUtc($creado),
                'camino' => $this->camino($f['tipo_id'] === null ? null : (int) $f['tipo_id']),
                'con_cierre' => in_array($estado, Ticket::ESTADOS_CON_CIERRE, true),
                'horas_cierre' => $f['min_cierre'] === null ? null : max(0.0, (float) $f['min_cierre'] / 60),
                'horas_respuesta' => $f['min_respuesta'] === null ? null : max(0.0, (float) $f['min_respuesta'] / 60),
            ];
        }
        return $salida;
    }

    /**
     * Cuántos tickets por (habitación, tipo) en un rango, sin las columnas que no hacen falta: para el período
     * anterior (R9), los últimos 30 días (R10) y los pendientes sin responsable de hoy (R1).
     *
     * @return list<array{habitacion_id: ?int, camino: array{0: string, 1: string, 2: string}, fecha: string}>
     */
    private function leerLiviano(?string $ini, ?string $fin, ?int $hotelId, bool $soloPendientesSinResponsable = false): array
    {
        $where = ['(hab.id IS NULL OR ' . HabitacionesPrueba::sqlSinPrueba('hab') . ')'];
        $params = [];
        if ($ini !== null && $fin !== null) {
            $where[] = 't.created_at >= ? AND t.created_at < ?';
            array_push($params, $ini, $fin);
        }
        if ($hotelId !== null) {
            $where[] = 't.hotel_id = ?';
            $params[] = $hotelId;
        }
        if ($soloPendientesSinResponsable) {
            $where[] = "t.estado IN ('" . implode("', '", Ticket::ESTADOS_PENDIENTES) . "')";
            $where[] = TicketService::sqlSinResponsable('t');
        }
        $salida = [];
        foreach (Database::fetchAll(
            'SELECT t.habitacion_id, t.tipo_id, t.created_at FROM #__tickets t
          LEFT JOIN #__habitaciones hab ON hab.id = t.habitacion_id
              WHERE ' . implode(' AND ', $where),
            $params
        ) as $f) {
            $salida[] = [
                'habitacion_id' => $f['habitacion_id'] === null ? null : (int) $f['habitacion_id'],
                'camino' => $this->camino($f['tipo_id'] === null ? null : (int) $f['tipo_id']),
                'fecha' => Fechas::fechaLocalDeUtc((string) $f['created_at']),
            ];
        }
        return $salida;
    }

    // ───────────────────────────── Clasificación ─────────────────────────────

    /**
     * El camino [lugar, dónde, qué pasó] de cada opción, de UNA lectura de nodos(null) por reporte (así un reporte
     * nunca usa una lista vieja). «Clasificación anterior» (hotel 0) es el lugar y la opción vieja su dónde. Un tipo
     * que no llega hasta el Dónde se completa con «(sin detalle)».
     */
    private function cargarCaminos(): void
    {
        $this->caminos = [];
        $this->nombres = [self::SIN_CLASIFICAR => self::NOMBRE_SIN_CLASIFICAR];
        $this->nodos = $this->listas->nodos(null);
        foreach ($this->nodos as $n) {
            $ruta = $n['ruta'];
            $claves = [$n['hotel_id'] === 0 ? self::ANTERIOR : self::clave($ruta[0])];
            $nombres = [$ruta[0]];
            for ($i = 1; $i < 3; $i++) {
                $hay = isset($ruta[$i]) && !($n['hotel_id'] === 0 && $i === 2);
                $claves[] = $hay ? self::clave($ruta[$i]) : self::SIN_DETALLE;
                $nombres[] = $hay ? $ruta[$i] : self::NOMBRE_SIN_DETALLE;
            }
            $this->caminos[$n['id']] = [$claves[0], $claves[1], $claves[2]];
            // Al juntar hoteles, el nombre que se muestra es el del primero que lo tiene (por hotel y orden).
            $this->nombres[$claves[0]] ??= $nombres[0];
            $this->nombres["{$claves[0]}|{$claves[1]}"] ??= $nombres[1];
            $this->nombres["{$claves[0]}|{$claves[1]}|{$claves[2]}"] ??= $nombres[2];
        }
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function camino(?int $tipoId): array
    {
        if ($tipoId === null || !isset($this->caminos[$tipoId])) {
            return [self::SIN_CLASIFICAR, self::SIN_DETALLE, self::SIN_DETALLE];
        }
        return $this->caminos[$tipoId];
    }

    private function nombre(string $ruta): string
    {
        if (isset($this->nombres[$ruta])) {
            return $this->nombres[$ruta];
        }
        return str_ends_with($ruta, self::SIN_DETALLE) ? self::NOMBRE_SIN_DETALLE : $ruta;
    }

    /**
     * Las opciones de los filtros en cascada, agrupadas por nombre: las opciones que quien reporta ve hoy y las
     * que tienen tickets (aunque estén apagadas), de la lista del hotel elegido o de todas. Bajo cada Dónde con
     * algún Qué pasó va «(sin detalle)», para los tickets que terminan en el Dónde.
     *
     * @return list<array{clave: string, nombre: string, donde: list<array{clave: string, nombre: string, que_paso: list<array{clave: string, nombre: string}>}>}>
     */
    private function opciones(?int $hotelId): array
    {
        // «Usada» = con tickets fuera de la PRUEBA y, con un hotel elegido, de ese hotel (como el resto del reporte).
        $usados = [];
        $haySinClasificar = false;
        foreach (Database::fetchAll(
            'SELECT t.tipo_id, t.hotel_id FROM #__tickets t
          LEFT JOIN #__habitaciones hab ON hab.id = t.habitacion_id
              WHERE (hab.id IS NULL OR ' . HabitacionesPrueba::sqlSinPrueba('hab') . ')
           GROUP BY t.tipo_id, t.hotel_id'
        ) as $f) {
            if ($hotelId !== null && (int) $f['hotel_id'] !== $hotelId) {
                continue;
            }
            if ($f['tipo_id'] === null) {
                $haySinClasificar = true;
            } else {
                $usados[(int) $f['tipo_id']] = true;
            }
        }

        $arbol = [];
        foreach ($this->nodos as $n) {
            $usado = isset($usados[$n['id']]);
            if (($hotelId !== null && $n['hotel_id'] !== 0 && $n['hotel_id'] !== $hotelId) || (!$n['visible'] && !$usado)) {
                continue;
            }
            [$k1, $k2, $k3] = $this->caminos[$n['id']];
            $arbol[$k1] ??= [];
            if ($n['nivel'] >= 2 || $usado) {
                $arbol[$k1][$k2] ??= [];
            }
            if ($n['nivel'] >= 3) {
                $arbol[$k1][$k2][$k3] = true;
            }
        }
        if ($haySinClasificar) {
            $arbol[self::SIN_CLASIFICAR] ??= [];
        }

        $salida = [];
        foreach ($this->ordenarClaves(array_keys($arbol)) as $k1) {
            $donde = [];
            foreach ($this->ordenarClaves(array_keys($arbol[$k1]), $k1) as $k2) {
                $quePaso = [];
                foreach ($this->ordenarClaves(array_keys($arbol[$k1][$k2]), "{$k1}|{$k2}") as $k3) {
                    $quePaso[] = ['clave' => $k3, 'nombre' => $this->nombre("{$k1}|{$k2}|{$k3}")];
                }
                if ($quePaso !== []) {
                    $quePaso[] = ['clave' => self::SIN_DETALLE, 'nombre' => self::NOMBRE_SIN_DETALLE];
                }
                $donde[] = ['clave' => $k2, 'nombre' => $this->nombre("{$k1}|{$k2}"), 'que_paso' => $quePaso];
            }
            $salida[] = ['clave' => $k1, 'nombre' => $this->nombre($k1), 'donde' => $donde];
        }
        return $salida;
    }

    /**
     * Las claves de un nivel en orden: primero las opciones de las listas (por cómo las ordenó el primer hotel que
     * las tiene), después las filas propias en su orden fijo.
     *
     * @param list<string> $claves
     * @return list<string>
     */
    private function ordenarClaves(array $claves, string $prefijo = ''): array
    {
        $posicion = [];
        foreach (array_keys($this->nombres) as $i => $ruta) {
            $posicion[$ruta] ??= $i;
        }
        usort($claves, function (string $a, string $b) use ($posicion, $prefijo): int {
            $ea = self::ORDEN_ESPECIALES[$a] ?? 0;
            $eb = self::ORDEN_ESPECIALES[$b] ?? 0;
            if ($ea !== $eb) {
                return $ea <=> $eb;
            }
            $ra = $prefijo === '' ? $a : "{$prefijo}|{$a}";
            $rb = $prefijo === '' ? $b : "{$prefijo}|{$b}";
            return ($posicion[$ra] ?? PHP_INT_MAX) <=> ($posicion[$rb] ?? PHP_INT_MAX) ?: strcmp($a, $b);
        });
        return $claves;
    }

    /**
     * Valida la cascada contra las opciones: Lugar tiene que existir; Dónde, existir bajo ese Lugar; Qué pasó,
     * bajo ese Dónde. Lo que no calza se ignora, y con él los niveles de abajo.
     *
     * @param array{lugar?: string, donde?: string, que_paso?: string} $clasif
     * @param list<array<string, mixed>> $opciones
     * @return array{lugar: ?string, donde: ?string, que_paso: ?string}
     */
    private function normalizarClasificacion(array $clasif, array $opciones): array
    {
        $filtro = ['lugar' => null, 'donde' => null, 'que_paso' => null];
        $nivel = $opciones;
        foreach (self::NIVELES as $i => $campo) {
            $pedido = $clasif[$campo] ?? '';
            $elegida = null;
            foreach ($nivel as $op) {
                if ($pedido !== '' && $op['clave'] === $pedido) {
                    $elegida = $op;
                }
            }
            if ($elegida === null) {
                break;
            }
            $filtro[$campo] = $elegida['clave'];
            $nivel = $i === 0 ? $elegida['donde'] : ($elegida['que_paso'] ?? []);
        }
        return $filtro;
    }

    /**
     * @param array{0: string, 1: string, 2: string} $camino
     * @param array{lugar: ?string, donde: ?string, que_paso: ?string} $filtro
     */
    private function coincide(array $camino, array $filtro): bool
    {
        foreach (self::NIVELES as $i => $campo) {
            if ($filtro[$campo] !== null && $camino[$i] !== $filtro[$campo]) {
                return false;
            }
        }
        return true;
    }

    /** @param array{desde: string, hasta: string, hotel: string, lugar: string, donde: string, que_paso: string} $f */
    private function textoFiltro(array $f): string
    {
        if ($f['lugar'] === '') {
            return 'Todas';
        }
        $partes = [$this->nombre($f['lugar'])];
        if ($f['donde'] !== '') {
            $partes[] = $this->nombre("{$f['lugar']}|{$f['donde']}");
            if ($f['que_paso'] !== '') {
                $partes[] = $this->nombre("{$f['lugar']}|{$f['donde']}|{$f['que_paso']}");
            }
        }
        return implode(' › ', $partes);
    }

    private static function nombreNivel(string $nivel): string
    {
        return match ($nivel) {
            'donde' => 'Dónde',
            'que_paso' => 'Qué pasó',
            default => 'Lugar',
        };
    }

    // ───────────────────────────── Reportes ─────────────────────────────

    /**
     * Las cifras de un grupo de tickets (R2, R3 y el correo).
     *
     * @param list<array<string, mixed>> $tickets
     * @return array{creados: int, con_cierre: int, pendientes: int, pct_con_cierre: ?float, horas_cierre: ?float,
     *     n_cierre: int, horas_respuesta: ?float, n_respuesta: int, sin_respuesta: int, con_cierre_sin_hora: int}
     */
    private static function cifras(array $tickets): array
    {
        $conCierre = 0;
        $sinHora = 0;
        $sumaCierre = 0.0;
        $nCierre = 0;
        $sumaRespuesta = 0.0;
        $nRespuesta = 0;
        foreach ($tickets as $t) {
            if ($t['con_cierre']) {
                $conCierre++;
                if ($t['horas_cierre'] === null) {
                    $sinHora++;
                } else {
                    $sumaCierre += $t['horas_cierre'];
                    $nCierre++;
                }
            }
            if ($t['horas_respuesta'] !== null) {
                $sumaRespuesta += $t['horas_respuesta'];
                $nRespuesta++;
            }
        }
        $n = count($tickets);
        return [
            'creados' => $n,
            'con_cierre' => $conCierre,
            'pendientes' => $n - $conCierre,
            'pct_con_cierre' => ReportesService::pct($conCierre, $n),
            'horas_cierre' => $nCierre > 0 ? round($sumaCierre / $nCierre, 1) : null,
            'n_cierre' => $nCierre,
            'horas_respuesta' => $nRespuesta > 0 ? round($sumaRespuesta / $nRespuesta, 1) : null,
            'n_respuesta' => $nRespuesta,
            'sin_respuesta' => $n - $nRespuesta,
            'con_cierre_sin_hora' => $sinHora,
        ];
    }

    /**
     * R1. «Pendientes sin responsable» es la foto de hoy: no sigue el período, sí el hotel y la clasificación.
     *
     * @param list<array<string, mixed>> $tickets
     * @param array{lugar: ?string, donde: ?string, que_paso: ?string} $filtro
     * @return array<string, mixed>
     */
    private function resumen(array $tickets, ?int $hotelId, array $filtro): array
    {
        $n = count($tickets);
        $porEstado = array_fill_keys(Ticket::ESTADOS_VALIDOS, 0);
        $avisos = ['con_cierre_sin_hora' => 0, 'clasificacion_anterior' => 0, 'sin_clasificar' => 0, 'sin_pieza' => 0];
        foreach ($tickets as $t) {
            $porEstado[$t['estado']] = ($porEstado[$t['estado']] ?? 0) + 1;
            $avisos['con_cierre_sin_hora'] += $t['con_cierre'] && $t['horas_cierre'] === null ? 1 : 0;
            $avisos['clasificacion_anterior'] += $t['camino'][0] === self::ANTERIOR ? 1 : 0;
            $avisos['sin_clasificar'] += $t['camino'][0] === self::SIN_CLASIFICAR ? 1 : 0;
            $avisos['sin_pieza'] += $t['habitacion_id'] === null ? 1 : 0;
        }
        $sinResponsable = 0;
        foreach ($this->leerLiviano(null, null, $hotelId, true) as $t) {
            $sinResponsable += $this->coincide($t['camino'], $filtro) ? 1 : 0;
        }
        $estados = [];
        foreach (Ticket::ESTADOS_VALIDOS as $e) {
            $estados[] = ['estado' => $e, 'nombre' => self::NOMBRE_ESTADO[$e], 'n' => $porEstado[$e], 'pct' => ReportesService::pct($porEstado[$e], $n)];
        }
        return [
            'total' => $n,
            'primera_fecha' => $n > 0 ? $tickets[0]['fecha'] : null,
            'ultima_fecha' => $n > 0 ? $tickets[$n - 1]['fecha'] : null,
            'por_estado' => $estados,
            'pendientes_sin_responsable_hoy' => $sinResponsable,
            'avisos' => $avisos,
        ];
    }

    /**
     * R2: una fila por hotel y el total.
     *
     * @param list<array<string, mixed>> $tickets
     * @param list<array{id: int, codigo: string, nombre: string, activo: bool}> $hoteles
     * @return array{filas: list<array<string, mixed>>, total: array<string, mixed>}
     */
    private function porHotel(array $tickets, array $hoteles): array
    {
        $filas = [];
        foreach ($hoteles as $h) {
            $filas[] = ['hotel_id' => $h['id'], 'codigo' => $h['codigo'], 'nombre' => $h['nombre']]
                + self::cifras(array_values(array_filter($tickets, static fn (array $t): bool => $t['hotel_id'] === $h['id'])));
        }
        return ['filas' => $filas, 'total' => self::cifras($tickets)];
    }

    /**
     * R3: Lugar › Dónde › Qué pasó con las cifras de R2 y el % del nivel de arriba. Las opciones van de mayor a
     * menor; las filas propias, al final.
     *
     * @param list<array<string, mixed>> $tickets
     * @return list<array<string, mixed>>
     */
    private function porLugar(array $tickets): array
    {
        $grupos = [];
        foreach ($tickets as $t) {
            [$k1, $k2, $k3] = $t['camino'];
            $grupos[$k1]['t'][] = $t;
            $grupos[$k1]['h'][$k2]['t'][] = $t;
            $grupos[$k1]['h'][$k2]['h'][$k3]['t'][] = $t;
        }
        $armar = function (array $grupos, string $prefijo, int $total, int $nivel) use (&$armar): array {
            $filas = [];
            foreach ($grupos as $clave => $g) {
                $ruta = $prefijo === '' ? (string) $clave : "{$prefijo}|{$clave}";
                $fila = [
                    'clave' => (string) $clave,
                    'nombre' => $this->nombre($ruta),
                    'especial' => isset(self::ORDEN_ESPECIALES[$clave]),
                    'pct' => ReportesService::pct(count($g['t']), $total),
                ] + self::cifras($g['t']);
                if ($nivel < 3) {
                    $fila[self::NIVELES[$nivel]] = $armar($g['h'], $ruta, count($g['t']), $nivel + 1);
                }
                $filas[] = $fila;
            }
            usort($filas, static fn (array $a, array $b): int => (self::ORDEN_ESPECIALES[$a['clave']] ?? 0) <=> (self::ORDEN_ESPECIALES[$b['clave']] ?? 0)
                ?: $b['creados'] <=> $a['creados']
                ?: strcmp($a['nombre'], $b['nombre']));
            return $filas;
        };
        return $armar($grupos, '', count($tickets), 1);
    }

    /**
     * R4: matriz hotel × el nivel de abajo del filtro (sin filtro, Lugar; con Lugar, Dónde; con Dónde, Qué pasó).
     * Las horas de una celda con menos tickets cerrados que la muestra mínima no se muestran («pocos datos»).
     *
     * @param list<array<string, mixed>> $tickets
     * @param list<array{id: int, codigo: string, nombre: string, activo: bool}> $hoteles
     * @param array{lugar: ?string, donde: ?string, que_paso: ?string} $filtro
     * @return array<string, mixed>
     */
    private function hotelPorLugar(array $tickets, array $hoteles, array $filtro, int $minMuestra): array
    {
        $nivel = $filtro['donde'] !== null ? 2 : ($filtro['lugar'] !== null ? 1 : 0);
        $ruta = static fn (array $t): string => implode('|', array_slice($t['camino'], 0, $nivel + 1));
        $porColumna = [];
        foreach ($tickets as $t) {
            $porColumna[$ruta($t)][] = $t;
        }
        // Columnas de mayor a menor, las filas propias al final.
        $rutas = array_keys($porColumna);
        usort($rutas, static function (string $a, string $b) use ($porColumna, $nivel): int {
            $ea = self::ORDEN_ESPECIALES[explode('|', $a)[$nivel]] ?? 0;
            $eb = self::ORDEN_ESPECIALES[explode('|', $b)[$nivel]] ?? 0;
            return $ea <=> $eb ?: count($porColumna[$b]) <=> count($porColumna[$a]) ?: strcmp($a, $b);
        });
        $columnas = array_map(fn (string $r): array => ['clave' => explode('|', $r)[$nivel], 'nombre' => $this->nombre($r)], $rutas);

        $filas = [];
        foreach ($hoteles as $h) {
            $celdas = [];
            foreach ($rutas as $r) {
                $c = self::cifras(array_values(array_filter($porColumna[$r], static fn (array $t): bool => $t['hotel_id'] === $h['id'])));
                $celdas[explode('|', $r)[$nivel]] = [
                    'creados' => $c['creados'],
                    'horas_cierre' => $c['horas_cierre'],
                    'n_cierre' => $c['n_cierre'],
                    'pocos_datos' => $c['n_cierre'] < $minMuestra,
                ];
            }
            $filas[] = ['hotel_id' => $h['id'], 'codigo' => $h['codigo'], 'nombre' => $h['nombre'], 'celdas' => $celdas];
        }
        return ['nivel' => self::NIVELES[$nivel], 'columnas' => $columnas, 'filas' => $filas];
    }

    /**
     * R7: cada día de Chile del período, con ceros, y el desglose por hotel (en el orden de «hoteles»).
     *
     * @param list<array<string, mixed>> $tickets
     * @param list<array{id: int, codigo: string, nombre: string, activo: bool}> $hoteles
     * @return array{dias: list<array{fecha: string, total: int, por_hotel: list<int>}>, max: int}
     */
    private function porDia(array $tickets, array $hoteles, string $desde, string $hasta): array
    {
        $indice = array_flip(array_column($hoteles, 'id'));
        $dias = [];
        foreach (self::fechas($desde, $hasta) as $fecha) {
            $dias[$fecha] = ['fecha' => $fecha, 'total' => 0, 'por_hotel' => array_fill(0, count($hoteles), 0)];
        }
        foreach ($tickets as $t) {
            if (isset($dias[$t['fecha']])) {
                $dias[$t['fecha']]['total']++;
                if (isset($indice[$t['hotel_id']])) {
                    $dias[$t['fecha']]['por_hotel'][$indice[$t['hotel_id']]]++;
                }
            }
        }
        $dias = array_values($dias);
        return ['dias' => $dias, 'max' => $dias === [] ? 0 : max(array_column($dias, 'total'))];
    }

    /**
     * R9: el período contra el anterior (periodoAnterior), en los niveles Lugar y Dónde. La variación es sobre
     * tickets por día, para comparar meses de distinto largo y el mes en curso. «▲ Alza» si sube al menos el % de
     * Ajustes y el anterior tiene al menos la muestra mínima; con menos, «sin base para comparar».
     *
     * @param list<array<string, mixed>> $tickets
     * @param array{lugar: ?string, donde: ?string, que_paso: ?string} $filtro
     * @param array{alza_pct: int, min_muestra: int} $config
     * @return array<string, mixed>
     */
    private function comparativo(array $tickets, string $desde, string $hasta, string $hoy, ?int $hotelId, array $filtro, array $config): array
    {
        $ant = self::periodoAnterior($desde, $hasta, $hoy);
        [$ini, $fin] = Fechas::rangoUtc($ant['desde'], $ant['hasta']);
        $anteriores = array_values(array_filter(
            $this->leerLiviano($ini, $fin, $hotelId),
            fn (array $t): bool => $this->coincide($t['camino'], $filtro)
        ));
        $diasA = count(self::fechas($desde, $hasta));
        $diasB = count(self::fechas($ant['desde'], $ant['hasta']));

        $fila = function (int $actual, int $anterior) use ($diasA, $diasB, $config): array {
            $porDiaA = round($actual / $diasA, 2);
            $porDiaB = round($anterior / $diasB, 2);
            if ($anterior < $config['min_muestra']) {
                return ['actual' => $actual, 'anterior' => $anterior, 'por_dia_actual' => $porDiaA, 'por_dia_anterior' => $porDiaB, 'variacion' => null, 'marca' => 'sin_base'];
            }
            $variacion = round(($actual / $diasA - $anterior / $diasB) / ($anterior / $diasB) * 100, 1);
            return [
                'actual' => $actual, 'anterior' => $anterior, 'por_dia_actual' => $porDiaA, 'por_dia_anterior' => $porDiaB,
                'variacion' => $variacion, 'marca' => $variacion >= $config['alza_pct'] ? 'alza' : null,
            ];
        };

        $cuenta = ['a' => [], 'b' => []];
        foreach (['a' => $tickets, 'b' => $anteriores] as $lado => $lista) {
            foreach ($lista as $t) {
                [$k1, $k2] = $t['camino'];
                $cuenta[$lado][$k1][''] = ($cuenta[$lado][$k1][''] ?? 0) + 1;
                $cuenta[$lado][$k1][$k2] = ($cuenta[$lado][$k1][$k2] ?? 0) + 1;
            }
        }
        $filas = [];
        foreach ($this->ordenarClaves(array_keys($cuenta['a'] + $cuenta['b'])) as $k1) {
            $nombreLugar = $this->nombre($k1);
            $filas[] = ['nivel' => 'lugar', 'clave' => $k1, 'lugar_clave' => $k1, 'lugar' => $nombreLugar, 'nombre' => $nombreLugar]
                + $fila($cuenta['a'][$k1][''] ?? 0, $cuenta['b'][$k1][''] ?? 0);
            $dondes = array_keys(($cuenta['a'][$k1] ?? []) + ($cuenta['b'][$k1] ?? []));
            foreach ($this->ordenarClaves(array_values(array_filter($dondes, static fn ($k): bool => $k !== '')), $k1) as $k2) {
                $filas[] = ['nivel' => 'donde', 'clave' => $k2, 'lugar_clave' => $k1, 'lugar' => $nombreLugar, 'nombre' => $this->nombre("{$k1}|{$k2}")]
                    + $fila($cuenta['a'][$k1][$k2] ?? 0, $cuenta['b'][$k1][$k2] ?? 0);
            }
        }

        $diasActual = $this->conteoPorDia($tickets, $desde, $hasta);
        $diasAnterior = $this->conteoPorDia($anteriores, $ant['desde'], $ant['hasta']);
        return [
            'actual' => ['desde' => $desde, 'hasta' => $hasta, 'dias' => $diasA, 'tickets' => count($tickets)],
            'anterior' => ['desde' => $ant['desde'], 'hasta' => $ant['hasta'], 'dias' => $diasB, 'tickets' => count($anteriores), 'es_mes' => $ant['es_mes']],
            'total' => $fila(count($tickets), count($anteriores)),
            'filas' => $filas,
            'aviso_anterior' => count(array_filter($anteriores, static fn (array $t): bool => $t['camino'][0] === self::ANTERIOR)),
            'por_semana' => ['actual' => self::porSemana($diasActual), 'anterior' => self::porSemana($diasAnterior)],
        ];
    }

    /**
     * @param list<array<string, mixed>> $tickets
     * @return array<string, int> fecha → tickets, con todos los días del rango
     */
    private function conteoPorDia(array $tickets, string $desde, string $hasta): array
    {
        $dias = array_fill_keys(self::fechas($desde, $hasta), 0);
        foreach ($tickets as $t) {
            if (isset($dias[$t['fecha']])) {
                $dias[$t['fecha']]++;
            }
        }
        return $dias;
    }

    /**
     * Semanas de lunes a domingo; la primera y la última pueden quedar cortadas por el período («dias» < 7).
     *
     * @param array<string, int> $porDia
     * @return list<array{desde: string, hasta: string, dias: int, tickets: int}>
     */
    private static function porSemana(array $porDia): array
    {
        $semanas = [];
        foreach ($porDia as $fecha => $n) {
            $lunes = (new \DateTimeImmutable($fecha . ' 12:00:00'))->modify('monday this week')->format('Y-m-d');
            $semanas[$lunes] ??= ['desde' => (string) $fecha, 'hasta' => (string) $fecha, 'dias' => 0, 'tickets' => 0];
            $semanas[$lunes]['hasta'] = (string) $fecha;
            $semanas[$lunes]['dias']++;
            $semanas[$lunes]['tickets'] += $n;
        }
        return array_values($semanas);
    }

    /**
     * R10: piezas y áreas con tickets en el período, de más a menos. «Reincidente» con al menos la muestra
     * mínima. «Últimos 30 días» cuenta de hoy−29 a hoy con el hotel y la clasificación, sin el período: no suma
     * filas ni cambia el orden (dec. 28). «Sin pieza» va aparte, por lugar.
     *
     * @param list<array<string, mixed>> $tickets
     * @param array{lugar: ?string, donde: ?string, que_paso: ?string} $filtro
     * @return array<string, mixed>
     */
    private function porPieza(array $tickets, string $hoy, ?int $hotelId, array $filtro, int $minMuestra): array
    {
        $desde30 = (new \DateTimeImmutable($hoy . ' 12:00:00'))->modify('-29 days')->format('Y-m-d');
        [$ini30, $fin30] = Fechas::rangoUtc($desde30, $hoy);
        $por30 = [];
        $sinPieza30 = [];
        foreach ($this->leerLiviano($ini30, $fin30, $hotelId) as $t) {
            if (!$this->coincide($t['camino'], $filtro)) {
                continue;
            }
            if ($t['habitacion_id'] === null) {
                $sinPieza30[$t['camino'][0]] = ($sinPieza30[$t['camino'][0]] ?? 0) + 1;
            } else {
                $por30[$t['habitacion_id']] = ($por30[$t['habitacion_id']] ?? 0) + 1;
            }
        }

        $piezas = [];
        $sinPieza = [];
        foreach ($tickets as $t) {
            if ($t['habitacion_id'] === null) {
                $sinPieza[$t['camino'][0]] = ($sinPieza[$t['camino'][0]] ?? 0) + 1;
                continue;
            }
            $id = $t['habitacion_id'];
            $piezas[$id] ??= [
                'habitacion_id' => $id, 'numero' => (string) $t['habitacion_numero'], 'es_area' => $t['es_area'],
                'hotel_id' => $t['hotel_id'], 'tickets' => 0, 'dondes' => [], 'primero' => $t['fecha'], 'ultimo' => $t['fecha'],
            ];
            $piezas[$id]['tickets']++;
            $ruta = $t['camino'][0] . '|' . $t['camino'][1];
            $piezas[$id]['dondes'][$ruta] = ($piezas[$id]['dondes'][$ruta] ?? 0) + 1;
            $piezas[$id]['ultimo'] = $t['fecha'];
        }

        $filas = [];
        $distribucion = ['1' => 0, '2' => 0, '3' => 0, '4' => 0, '5+' => 0];
        foreach ($piezas as $p) {
            $dondes = $p['dondes'];
            uksort($dondes, fn (string $a, string $b): int => $dondes[$b] <=> $dondes[$a] ?: strcmp($this->nombre($a), $this->nombre($b)));
            $filas[] = [
                'habitacion_id' => $p['habitacion_id'], 'numero' => $p['numero'], 'es_area' => $p['es_area'], 'hotel_id' => $p['hotel_id'],
                'tickets' => $p['tickets'], 'ultimos_30' => $por30[$p['habitacion_id']] ?? 0,
                'donde_frecuente' => $this->nombre((string) array_key_first($dondes)), 'donde_distintos' => count($dondes),
                'primero' => $p['primero'], 'ultimo' => $p['ultimo'], 'reincidente' => $p['tickets'] >= $minMuestra,
            ];
            $distribucion[$p['tickets'] >= 5 ? '5+' : (string) $p['tickets']]++;
        }
        usort($filas, static fn (array $a, array $b): int => $b['tickets'] <=> $a['tickets']
            ?: $a['hotel_id'] <=> $b['hotel_id']
            ?: strnatcmp($a['numero'], $b['numero']));

        $sinPiezaFilas = [];
        foreach ($this->ordenarClaves(array_keys($sinPieza)) as $k1) {
            $sinPiezaFilas[] = ['clave' => $k1, 'nombre' => $this->nombre($k1), 'tickets' => $sinPieza[$k1], 'ultimos_30' => $sinPieza30[$k1] ?? 0];
        }
        $dist = [];
        foreach ($distribucion as $etiqueta => $n) {
            $dist[] = ['tickets' => (string) $etiqueta, 'piezas' => $n];
        }

        return [
            'filas' => $filas,
            'distribucion' => $dist,
            'sin_pieza' => $sinPiezaFilas,
            'ultimos_30' => ['desde' => $desde30, 'hasta' => $hoy],
        ];
    }

    // ───────────────────────────── Por persona ─────────────────────────────

    /**
     * R5 y R6 (dec. 2–4 y P2). Solo se llama con reportes.ver_tickets_personas.
     *   - R5 «Quién reporta»: los tickets del período por quien los levantó, de mayor a menor.
     *   - R6-A «Quién marcó resuelto»: por ticket, el «resuelto» VIGENTE del audit: el último, y sin una reapertura
     *     después (quien lo resuelve de nuevo tras reabrirlo se lleva el crédito; si tras reabrirlo se cerró directo,
     *     no es de nadie). Entra por la fecha de ese evento y solo si HOY tiene cierre. Horas desde la creación.
     *     Sin usuario = «Sistema». Aparte, los cerrados en el período (por resuelto_at) sin un «resuelto» vigente.
     *   - R6-B «Pendientes por responsable»: foto de hoy, sin período. Responsable = asignado_a o una fila de
     *     tickets_asignados (un co-responsable también cuenta). «Sin responsable» va aparte y es la misma cifra
     *     de R1. Días = días de Chile desde la creación hasta hoy.
     * El hotel, la clasificación y la exclusión de la PRUEBA rigen en las tres.
     *
     * @param list<array<string, mixed>> $tickets
     * @param array{lugar: ?string, donde: ?string, que_paso: ?string} $filtro
     * @return array<string, mixed>
     */
    private function porPersona(array $tickets, string $ini, string $fin, ?int $hotelId, array $filtro, string $hoy, int $minMuestra): array
    {
        $base = ' LEFT JOIN #__habitaciones hab ON hab.id = t.habitacion_id
                  WHERE (hab.id IS NULL OR ' . HabitacionesPrueba::sqlSinPrueba('hab') . ')'
            . ($hotelId !== null ? ' AND t.hotel_id = ?' : '');
        $paramHotel = $hotelId !== null ? [$hotelId] : [];
        $conCierre = "'" . implode("', '", Ticket::ESTADOS_CON_CIERRE) . "'";
        $pendientes = "'" . implode("', '", Ticket::ESTADOS_PENDIENTES) . "'";
        // Un «resuelto» es vigente si después no hubo otro «resuelto» ni una vuelta a pendiente (reapertura).
        $despues = array_map(static fn (string $e): string => '%"hasta":"' . $e . '"%', array_merge([Ticket::ESTADO_RESUELTO], Ticket::ESTADOS_PENDIENTES));
        $resueltoVigente = static fn (string $al, string $al2): string => "{$al}.entidad = 'ticket' AND {$al}.accion = 'ticket.cambiar_estado' AND {$al}.detalles_json LIKE ?
                AND NOT EXISTS (SELECT 1 FROM #__audit_log {$al2}
                                 WHERE {$al2}.entidad = 'ticket' AND {$al2}.entidad_id = {$al}.entidad_id AND {$al2}.id > {$al}.id
                                   AND {$al2}.accion = 'ticket.cambiar_estado'
                                   AND (" . implode(' OR ', array_fill(0, count($despues), "{$al2}.detalles_json LIKE ?")) . '))';
        $paramVigente = array_merge([self::LIKE_HASTA_RESUELTO], $despues);
        $coincide = fn (mixed $tipoId): bool => $this->coincide($this->camino($tipoId === null ? null : (int) $tipoId), $filtro);

        // R5
        $creados = [];
        foreach ($tickets as $t) {
            $creados[$t['levantado_por']] = ($creados[$t['levantado_por']] ?? 0) + 1;
        }

        // R6-A
        $resueltos = [];
        foreach (Database::fetchAll(
            'SELECT al.usuario_id, t.tipo_id, ' . Database::diffMinutosSql('t.created_at', 'al.created_at') . ' AS minutos
               FROM #__audit_log al
               JOIN #__tickets t ON t.id = al.entidad_id'
            . $base . ' AND ' . $resueltoVigente('al', 'al2') . " AND al.created_at >= ? AND al.created_at < ?
                AND t.estado IN ({$conCierre})",
            array_merge($paramHotel, $paramVigente, [$ini, $fin])
        ) as $f) {
            if ($coincide($f['tipo_id'])) {
                $resueltos[$f['usuario_id'] === null ? 0 : (int) $f['usuario_id']][] = max(0.0, (float) $f['minutos'] / 60);
            }
        }
        $cerradosSinResolver = 0;
        foreach (Database::fetchAll(
            'SELECT t.tipo_id FROM #__tickets t' . $base . ' AND t.estado = ? AND t.resuelto_at >= ? AND t.resuelto_at < ?
                AND NOT EXISTS (SELECT 1 FROM #__audit_log al WHERE al.entidad_id = t.id AND ' . $resueltoVigente('al', 'al2') . ')',
            array_merge($paramHotel, [Ticket::ESTADO_CERRADO, $ini, $fin], $paramVigente)
        ) as $f) {
            $cerradosSinResolver += $coincide($f['tipo_id']) ? 1 : 0;
        }

        // R6-B
        $hoyMedioDia = new \DateTimeImmutable($hoy . ' 12:00:00');
        $abiertos = [];
        foreach (Database::fetchAll(
            'SELECT t.id, t.tipo_id, t.created_at, t.asignado_a FROM #__tickets t' . $base . " AND t.estado IN ({$pendientes})",
            $paramHotel
        ) as $f) {
            if ($coincide($f['tipo_id'])) {
                $creado = new \DateTimeImmutable(Fechas::fechaLocalDeUtc((string) $f['created_at']) . ' 12:00:00');
                $abiertos[(int) $f['id']] = [
                    'dias' => max(0, (int) $creado->diff($hoyMedioDia)->format('%r%a')),
                    'responsables' => $f['asignado_a'] === null ? [] : [(int) $f['asignado_a'] => true],
                ];
            }
        }
        foreach (Database::fetchAll(
            "SELECT ta.ticket_id, ta.usuario_id FROM #__tickets_asignados ta
               JOIN #__tickets t ON t.id = ta.ticket_id
              WHERE t.estado IN ({$pendientes})"
        ) as $f) {
            if (isset($abiertos[(int) $f['ticket_id']])) {
                $abiertos[(int) $f['ticket_id']]['responsables'][(int) $f['usuario_id']] = true;
            }
        }
        $porResponsable = [];
        $sinResponsable = [];
        foreach ($abiertos as $a) {
            if ($a['responsables'] === []) {
                $sinResponsable[] = $a['dias'];
            }
            foreach (array_keys($a['responsables']) as $u) {
                $porResponsable[$u][] = $a['dias'];
            }
        }

        $nombres = $this->nombresUsuarios(array_merge(array_keys($creados), array_keys($resueltos), array_keys($porResponsable)));
        $nombre = static fn (int $id): string => $id === 0 ? 'Sistema' : ($nombres[$id] ?? '(usuario borrado)');
        // De mayor a menor; a igual cifra, por nombre.
        $ordenar = static function (array $filas, string $campo): array {
            usort($filas, static fn (array $a, array $b): int => [$b[$campo], self::clave($a['nombre'])] <=> [$a[$campo], self::clave($b['nombre'])]);
            return $filas;
        };
        $resumenDias = static fn (array $lista): array => [
            'pendientes' => count($lista),
            'dias_promedio' => $lista === [] ? null : round(array_sum($lista) / count($lista), 1),
            'dias_maximo' => $lista === [] ? null : max($lista),
        ];

        $quien = [];
        foreach ($creados as $id => $n) {
            $quien[] = ['usuario_id' => $id, 'nombre' => $nombre($id), 'creados' => $n, 'pct' => ReportesService::pct($n, count($tickets))];
        }
        $resolvieron = [];
        foreach ($resueltos as $id => $horas) {
            $resolvieron[] = [
                'usuario_id' => $id === 0 ? null : $id, 'nombre' => $nombre($id), 'resueltos' => count($horas),
                'horas_promedio' => round(array_sum($horas) / count($horas), 1), 'horas_maximo' => round(max($horas), 1),
                'pocos_datos' => count($horas) < $minMuestra,
            ];
        }
        $responsables = [];
        foreach ($porResponsable as $id => $lista) {
            $responsables[] = ['usuario_id' => $id, 'nombre' => $nombre($id)] + $resumenDias($lista);
        }

        return [
            'quien_reporta' => $ordenar($quien, 'creados'),
            'resolvieron' => $ordenar($resolvieron, 'resueltos'),
            'cerrados_sin_resolver' => $cerradosSinResolver,
            'pendientes_por_responsable' => $ordenar($responsables, 'pendientes'),
            'pendientes_sin_responsable' => $resumenDias($sinResponsable),
        ];
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function nombresUsuarios(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $nombres = [];
        foreach (Database::fetchAll(
            'SELECT id, nombre FROM #__usuarios WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            $ids
        ) as $f) {
            $nombres[(int) $f['id']] = (string) $f['nombre'];
        }
        return $nombres;
    }

    /** @return list<string> los días de Chile del rango, ambos inclusive */
    private static function fechas(string $desde, string $hasta): array
    {
        $fechas = [];
        $dia = new \DateTimeImmutable($desde . ' 12:00:00');
        $fin = new \DateTimeImmutable($hasta . ' 12:00:00');
        while ($dia <= $fin) {
            $fechas[] = $dia->format('Y-m-d');
            $dia = $dia->modify('+1 day');
        }
        return $fechas;
    }
}
