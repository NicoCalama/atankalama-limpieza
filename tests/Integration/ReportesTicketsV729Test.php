<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Kernel;
use Atankalama\Limpieza\Core\Logger;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Core\Router;
use Atankalama\Limpieza\Helpers\Fechas;
use Atankalama\Limpieza\Services\AuthService;
use Atankalama\Limpieza\Services\TicketService;
use Atankalama\Limpieza\Services\TicketsReporteService;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * v7.29 bloques D y E: Reportes → Operaciones → Tickets (TicketsReporteService). Rutas y pestañas por permiso, cada
 * reporte con datos sintéticos (días de Chile, agrupación por nombre entre hoteles, filas propias, la PRUEBA fuera,
 * filtros en cascada, 1.ª respuesta, comparativo, últimos 30 días), el Excel sin títulos ni nombres y, solo con
 * reportes.ver_tickets_personas, «Por persona» (quién reporta, quién marcó resuelto, pendientes por responsable).
 */
final class ReportesTicketsV729Test extends TestCase
{
    private const HOY = '2026-11-20';

    private int $hotel1;
    private int $hotel2;
    private int $p101;
    private int $p102;
    private int $p201;
    private int $piscina;
    private int $prueba;
    private int $ana;
    private int $bruno;
    private TicketsReporteService $svc;

    protected function setUp(): void
    {
        TestDatabase::recrear();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('1_sur', 'Hotel Uno')");
        $this->hotel1 = Database::lastInsertId();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('inn', 'Hotel Dos')");
        $this->hotel2 = Database::lastInsertId();
        Database::execute("INSERT INTO tipos_habitacion (nombre) VALUES ('Doble')");
        $habitacion = function (int $hotel, string $numero, int $area = 0, int $prueba = 0): int {
            Database::execute(
                "INSERT INTO habitaciones (hotel_id, numero, tipo_habitacion_id, estado, es_espacio_comun, es_prueba) VALUES (?, ?, 1, 'sucia', ?, ?)",
                [$hotel, $numero, $area, $prueba]
            );
            return Database::lastInsertId();
        };
        $this->p101 = $habitacion($this->hotel1, '101');
        $this->p102 = $habitacion($this->hotel1, '102');
        $this->piscina = $habitacion($this->hotel1, 'Piscina', 1);
        $this->prueba = $habitacion($this->hotel1, 'PRUEBA', 0, 1);
        $this->p201 = $habitacion($this->hotel2, '201');
        TestDatabase::sembrarClasificacion();
        [$this->ana] = TestDatabase::crearUsuario('11111111-1', 'Ana Reportante', 'Aseo');
        [$this->bruno] = TestDatabase::crearUsuario('22222222-2', 'Bruno Resolutor', 'Admin');
        $this->svc = new TicketsReporteService();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_URI']);
    }

    // ── Apoyo ────────────────────────────────────────────────────────────────

    private function utc(string $local): string
    {
        return Fechas::instanteLocalUtc(substr($local, 0, 10), substr($local, 11, 5));
    }

    /** Un ticket con su fecha local («YYYY-MM-DD HH:MM»). El título y la descripción nunca deben salir en un reporte. */
    private function ticket(int $hotel, ?int $hab, ?int $tipo, string $local, string $estado = 'abierto', ?string $resueltoLocal = null): int
    {
        Database::execute(
            "INSERT INTO tickets (habitacion_id, hotel_id, titulo, descripcion, prioridad, estado, levantado_por, tipo_id, created_at, updated_at, resuelto_at)
             VALUES (?, ?, 'Título reservado XYZ', 'Descripción reservada XYZ', 'normal', ?, ?, ?, ?, ?, ?)",
            [$hab, $hotel, $estado, $this->ana, $tipo, $this->utc($local), $this->utc($local), $resueltoLocal === null ? null : $this->utc($resueltoLocal)]
        );
        return Database::lastInsertId();
    }

    private function nodo(int $hotel, string ...$ruta): int
    {
        return TestDatabase::nodoId($hotel, ...$ruta);
    }

    /** «Clasificación anterior» con una opción vieja colgando, como la deja la migración. */
    private function opcionAnterior(string $nombre): int
    {
        Database::execute("INSERT INTO listas_opciones (lista, hotel_id, padre_id, nombre, activo, orden) VALUES ('ticket_tipo', 0, 0, 'Clasificación anterior', 0, 0)");
        $raiz = Database::lastInsertId();
        Database::execute("INSERT INTO listas_opciones (lista, hotel_id, padre_id, nombre, activo, orden) VALUES ('ticket_tipo', 0, ?, ?, 0, 1)", [$raiz, $nombre]);
        return Database::lastInsertId();
    }

    /**
     * @param array<string, string> $clasif
     * @return array<string, mixed>
     */
    private function reporte(string $desde, string $hasta, string $hotel = 'ambos', array $clasif = []): array
    {
        return $this->svc->reporte($desde, $hasta, $hotel, $clasif, self::HOY);
    }

    /**
     * @param list<array<string, mixed>> $filas
     * @return array<string, mixed>
     */
    private function fila(array $filas, string $clave): array
    {
        foreach ($filas as $f) {
            if ($f['clave'] === $clave) {
                return $f;
            }
        }
        $this->fail("No está la fila {$clave}: " . json_encode(array_column($filas, 'clave')));
    }

    /** Una persona sin sesión (solo para que aparezca su nombre). */
    private function persona(string $nombre): int
    {
        Database::execute("INSERT INTO usuarios (rut, nombre, password_hash, activo, hotel_default) VALUES (?, ?, 'x', 1, 'ambos')", [uniqid('rut-'), $nombre]);
        return Database::lastInsertId();
    }

    /** Un cambio de estado en el audit, con el mismo formato de Logger::audit y la hora local que se pida. */
    private function evento(int $ticket, ?int $usuario, string $desde, string $hasta, string $local): void
    {
        Database::execute(
            "INSERT INTO audit_log (usuario_id, accion, entidad, entidad_id, detalles_json, created_at) VALUES (?, 'ticket.cambiar_estado', 'ticket', ?, ?, ?)",
            [$usuario, $ticket, json_encode(['desde' => $desde, 'hasta' => $hasta]), $this->utc($local)]
        );
    }

    /** @return array<string, mixed> */
    private function personas(string $desde, string $hasta, string $hotel = 'ambos', array $clasif = []): array
    {
        $pp = $this->svc->reporte($desde, $hasta, $hotel, $clasif, self::HOY, conPersonas: true)['por_persona'];
        $this->assertIsArray($pp);
        return $pp;
    }

    /**
     * Los nombres de las hojas de un .xlsx. Lee el zip a mano (cabeceras locales) para no depender de la extensión
     * zip, que no siempre está instalada.
     *
     * @return list<string>
     */
    private function hojasDelXlsx(string $contenido): array
    {
        $libro = null;
        for ($pos = strpos($contenido, "PK\x03\x04"); $pos !== false; $pos = strpos($contenido, "PK\x03\x04", $pos + 4)) {
            $cab = unpack('vversion/vflags/vmetodo/vhora/vfecha/Vcrc/Vcomprimido/Voriginal/vlargoNombre/vlargoExtra', substr($contenido, $pos + 4, 26));
            if (substr($contenido, $pos + 30, $cab['largoNombre']) !== 'xl/workbook.xml') {
                continue;
            }
            $datos = substr($contenido, $pos + 30 + $cab['largoNombre'] + $cab['largoExtra'], $cab['comprimido']);
            $libro = $cab['metodo'] === 8 ? gzinflate($datos) : $datos;
            break;
        }
        $this->assertIsString($libro, 'el .xlsx trae xl/workbook.xml');
        preg_match_all('/<sheet [^>]*name="([^"]*)"/', $libro, $m);
        return array_map(static fn (string $n): string => html_entity_decode($n, ENT_QUOTES | ENT_XML1, 'UTF-8'), $m[1]);
    }

    /** Un rol propio con solo estos permisos y un usuario con sesión. */
    private function tokenConPermisos(string $rut, string $rol, string ...$permisos): string
    {
        Database::execute('INSERT INTO roles (nombre, descripcion, es_sistema) VALUES (?, ?, 0)', [$rol, $rol]);
        $rolId = Database::lastInsertId();
        foreach ($permisos as $p) {
            Database::execute('INSERT INTO rol_permisos (rol_id, permiso_codigo) VALUES (?, ?)', [$rolId, $p]);
        }
        [, $pwd] = TestDatabase::crearUsuario($rut, $rol, $rol);
        return (new AuthService())->login($rut, $pwd)['token'];
    }

    /** @param array<string, string> $query */
    private function pedir(Router $router, string $path, ?string $token, array $query = []): Response
    {
        $_SERVER['REQUEST_URI'] = $path;
        return $router->despachar(new Request(
            metodo: 'GET', path: $path, cuerpo: [], ruta: [], query: $query,
            cookies: $token === null ? [] : [AuthService::SESSION_COOKIE => $token], headers: []
        ));
    }

    // ── Rutas, pantalla y menú por permiso ──────────────────────────────────

    public function testRutasYPestanasPorPermiso(): void
    {
        $router = Kernel::construirRouter();
        $admin = (new AuthService())->login('22222222-2', 'Abc12345')['token'];
        $aseo = (new AuthService())->login('11111111-1', 'Abc12345')['token'];
        $soloToallas = $this->tokenConPermisos('33333333-3', 'Solo toallas', 'reportes.ver');
        $soloTickets = $this->tokenConPermisos('44444444-4', 'Solo tickets', 'reportes.ver_tickets');
        $hoy = date('Y-m-d');
        $this->ticket($this->hotel1, $this->p101, $this->nodo($this->hotel1, 'Pieza', 'Inodoro'), $hoy . ' 10:00');

        $this->assertSame(401, $this->pedir($router, '/api/reportes/tickets', null)->status);
        $this->assertSame(403, $this->pedir($router, '/api/reportes/tickets', $aseo)->status);
        $this->assertSame(403, $this->pedir($router, '/api/reportes/tickets', $soloToallas)->status, 'reportes.ver ya no abre Tickets');
        $this->assertSame(403, $this->pedir($router, '/api/reportes/tickets/exportar', $soloToallas)->status);
        $ok = $this->pedir($router, '/api/reportes/tickets', $soloTickets, ['desde' => $hoy, 'hasta' => $hoy]);
        $this->assertSame(200, $ok->status, $ok->cuerpo);
        $this->assertSame(1, json_decode($ok->cuerpo, true)['data']['resumen']['total']);
        $this->assertNull(json_decode($ok->cuerpo, true)['data']['por_persona'], 'sin ver_tickets_personas no hay «Por persona»');
        $xlsxSinPersonas = $this->pedir($router, '/api/reportes/tickets/exportar', $soloTickets, ['desde' => $hoy, 'hasta' => $hoy]);
        $this->assertSame(200, $xlsxSinPersonas->status);
        $this->assertSame(['Resumen', 'Por lugar', 'Hotel x lugar', 'Por día', 'Comparativo', 'Por pieza o área', 'Datos'], $this->hojasDelXlsx($xlsxSinPersonas->cuerpo));
        $this->assertStringNotContainsString('Ana Reportante', $ok->cuerpo);
        $conAdmin = json_decode($this->pedir($router, '/api/reportes/tickets', $admin, ['desde' => $hoy, 'hasta' => $hoy])->cuerpo, true)['data'];
        $this->assertSame('Ana Reportante', $conAdmin['por_persona']['quien_reporta'][0]['nombre']);
        $this->assertSame(403, $this->pedir($router, '/api/reportes/toallas', $soloTickets)->status, 'sin reportes.ver no hay Toallas');

        $xlsx = $this->pedir($router, '/api/reportes/tickets/exportar', $admin, ['desde' => $hoy, 'hasta' => $hoy]);
        $this->assertSame(200, $xlsx->status);
        $this->assertStringStartsWith('PK', $xlsx->cuerpo, 'es un .xlsx');
        $this->assertSame('no-store', $xlsx->headers()['Cache-Control'] ?? null);
        $this->assertContains('Por persona', $this->hojasDelXlsx($xlsx->cuerpo));

        // Solo reportes.ver_tickets: entra a Operaciones con la pestaña Tickets y sin Toallas; el menú no muestra RRHH.
        $pagina = $this->pedir($router, '/reportes/operaciones', $soloTickets);
        $this->assertSame(200, $pagina->status);
        $this->assertStringContainsString('reportesTickets()', $pagina->cuerpo);
        $this->assertStringContainsString("elegirTab('tickets')", $pagina->cuerpo);
        $this->assertStringNotContainsString("elegirTab('toallas')", $pagina->cuerpo);
        $this->assertStringContainsString('reportesOperaciones(false, true)', $pagina->cuerpo);
        $this->assertStringContainsString('/reportes/operaciones"', $pagina->cuerpo);
        $this->assertDoesNotMatchRegularExpression('/>\s*RRHH\s*</', $pagina->cuerpo, 'menú lateral sin RRHH');
        $this->assertStringNotContainsString('Reportes · RRHH</span>', $pagina->cuerpo, 'barra del celular sin RRHH');
        $this->assertStringContainsString('text-gray-500 dark:text-gray-400">Tickets</span>', $pagina->cuerpo, 'el «Más» del celular dice qué hay en Operaciones');
        $this->assertStringNotContainsString('>Toallas y tickets</span>', $pagina->cuerpo);
        $this->assertStringNotContainsString('Quién marcó resuelto', $pagina->cuerpo, 'sin el permiso, la sección ni se dibuja');
        $this->assertSame(302, $this->pedir($router, '/reportes', $soloTickets)->status, 'RRHH sigue con reportes.ver');

        // Solo reportes.ver: Toallas como antes, sin la pestaña Tickets.
        $toallas = $this->pedir($router, '/reportes/operaciones', $soloToallas);
        $this->assertSame(200, $toallas->status);
        $this->assertStringNotContainsString('reportesTickets()', $toallas->cuerpo);
        $this->assertStringContainsString('reportesOperaciones(true, false)', $toallas->cuerpo);

        // Los dos permisos: las dos pestañas.
        $ambos = $this->pedir($router, '/reportes/operaciones', $admin);
        $this->assertStringContainsString("elegirTab('toallas')", $ambos->cuerpo);
        $this->assertStringContainsString("elegirTab('tickets')", $ambos->cuerpo);
        $this->assertStringContainsString('>Toallas y tickets</span>', $ambos->cuerpo);
        $this->assertStringContainsString('Quién marcó resuelto', $ambos->cuerpo);

        $this->assertSame(302, $this->pedir($router, '/reportes/operaciones', $aseo)->status);
    }

    // ── R1, R2 y R7 ──────────────────────────────────────────────────────────

    public function testResumenPorHotelYPorDiaEnDiasDeChile(): void
    {
        $inodoro = $this->nodo($this->hotel1, 'Pieza', 'Inodoro');
        $recepcion2 = $this->nodo($this->hotel2, 'Recepción', 'Puerta o cerradura');
        // Hotel 1: uno resuelto en 4 h, uno cerrado en 2 h, uno abierto, uno cerrado sin hora (de antes del arreglo).
        $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-02 08:00', 'resuelto', '2026-11-02 12:00');
        $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-02 09:00', 'cerrado', '2026-11-02 11:00');
        $this->ticket($this->hotel1, $this->p102, $inodoro, '2026-11-03 10:00');
        $this->ticket($this->hotel1, $this->p102, $inodoro, '2026-11-03 11:00', 'cerrado');
        // Hotel 2: a las 21:30 de Chile ya es el día siguiente en UTC, pero cuenta en su día.
        $this->ticket($this->hotel2, null, $recepcion2, '2026-11-04 21:30', 'en_progreso');
        // Fuera del período.
        $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-05 00:30');

        $r = $this->reporte('2026-11-01', '2026-11-04');
        $this->assertSame(5, $r['resumen']['total']);
        $this->assertSame(['2026-11-02', '2026-11-04'], [$r['resumen']['primera_fecha'], $r['resumen']['ultima_fecha']]);
        $estados = array_column($r['resumen']['por_estado'], 'n', 'estado');
        $this->assertSame(['abierto' => 1, 'en_progreso' => 1, 'resuelto' => 1, 'cerrado' => 2], $estados);
        $this->assertSame(1, $r['resumen']['avisos']['con_cierre_sin_hora']);
        $this->assertSame(1, $r['resumen']['avisos']['sin_pieza']);
        // Foto de hoy: los 3 pendientes (abierto, en progreso y el de fuera del período) no tienen responsable.
        $this->assertSame(3, $r['resumen']['pendientes_sin_responsable_hoy']);

        $h1 = $r['por_hotel']['filas'][0];
        $this->assertSame(['Hotel Uno', 4, 3, 1, 75.0], [$h1['nombre'], $h1['creados'], $h1['con_cierre'], $h1['pendientes'], $h1['pct_con_cierre']]);
        $this->assertSame([3.0, 2], [$h1['horas_cierre'], $h1['n_cierre']], 'promedio de 4 h y 2 h; el de sin hora no entra');
        $this->assertSame(5, $r['por_hotel']['total']['creados']);

        $dias = array_column($r['por_dia']['dias'], null, 'fecha');
        $this->assertSame(['2026-11-01', '2026-11-02', '2026-11-03', '2026-11-04'], array_keys($dias), 'todos los días, con ceros');
        $this->assertSame(0, $dias['2026-11-01']['total']);
        $this->assertSame([2, 0], $dias['2026-11-02']['por_hotel']);
        $this->assertSame([0, 1], $dias['2026-11-04']['por_hotel'], 'las 21:30 cuentan en su día de Chile');
        $this->assertSame(2, $r['por_dia']['max']);
        $this->assertSame(['Hotel Uno', 'Hotel Dos'], array_column($r['hoteles'], 'nombre'));
    }

    // ── R3 y R4: agrupación, filas propias y filtros ────────────────────────

    public function testAgrupaPorNombreEntreLasListasDeLosHoteles(): void
    {
        // El hotel 2 escribe «inodoro» con minúscula: al juntar hoteles es la misma fila (y se muestra como el hotel 1).
        Database::execute('UPDATE listas_opciones SET nombre = ? WHERE id = ?', ['inodoro', $this->nodo($this->hotel2, 'Pieza', 'Inodoro')]);
        $this->ticket($this->hotel1, $this->p101, $this->nodo($this->hotel1, 'Pieza', 'Inodoro', 'Fuga de agua'), '2026-11-02 08:00');
        $this->ticket($this->hotel2, $this->p201, $this->nodo($this->hotel2, 'Pieza', 'inodoro', 'Fuga de agua'), '2026-11-02 09:00');
        $this->ticket($this->hotel2, $this->p201, $this->nodo($this->hotel2, 'Pieza', 'inodoro'), '2026-11-02 10:00');

        $r = $this->reporte('2026-11-01', '2026-11-04');
        $pieza = $this->fila($r['por_lugar'], 'n:pieza');
        $this->assertSame([3, 100.0], [$pieza['creados'], $pieza['pct']]);
        $inodoro = $this->fila($pieza['donde'], 'n:inodoro');
        $this->assertSame(['Inodoro', 3], [$inodoro['nombre'], $inodoro['creados']]);
        $this->assertSame(2, $this->fila($inodoro['que_paso'], 'n:fuga de agua')['creados']);
        $sinDetalle = $this->fila($inodoro['que_paso'], TicketsReporteService::SIN_DETALLE);
        $this->assertSame(['(sin detalle)', 1, true], [$sinDetalle['nombre'], $sinDetalle['creados'], $sinDetalle['especial']]);

        // R4 sin filtro: hotel × lugar.
        $hx = $r['hotel_x_lugar'];
        $this->assertSame('lugar', $hx['nivel']);
        $this->assertSame(['n:pieza'], array_column($hx['columnas'], 'clave'));
        $this->assertSame([1, 2], [$hx['filas'][0]['celdas']['n:pieza']['creados'], $hx['filas'][1]['celdas']['n:pieza']['creados']]);
        $this->assertTrue($hx['filas'][0]['celdas']['n:pieza']['pocos_datos']);
    }

    public function testFilasPropiasYTipoDeNivelLugar(): void
    {
        $vieja = $this->opcionAnterior('Baño o WC');
        $this->ticket($this->hotel1, $this->p101, $vieja, '2026-11-02 08:00', 'cerrado');
        $this->ticket($this->hotel1, null, null, '2026-11-02 09:00');
        // Un tipo de nivel Lugar solo puede venir de la ventana del deploy: sale con «(sin detalle)» y no rompe nada.
        $this->ticket($this->hotel1, null, $this->nodo($this->hotel1, 'Recepción'), '2026-11-02 10:00');
        $this->ticket($this->hotel1, $this->p101, $this->nodo($this->hotel1, 'Pieza', 'Cama', 'Rota o suelta'), '2026-11-02 11:00');

        $r = $this->reporte('2026-11-01', '2026-11-04');
        $this->assertSame(['n:pieza', 'n:recepcion', TicketsReporteService::ANTERIOR, TicketsReporteService::SIN_CLASIFICAR], array_column($r['por_lugar'], 'clave'));
        $anterior = $this->fila($r['por_lugar'], TicketsReporteService::ANTERIOR);
        $this->assertSame(['Clasificación anterior', true], [$anterior['nombre'], $anterior['especial']]);
        $this->assertSame('Baño o WC', $anterior['donde'][0]['nombre'], 'la opción vieja es su dónde');
        $recepcion = $this->fila($r['por_lugar'], 'n:recepcion');
        $this->assertSame([TicketsReporteService::SIN_DETALLE], array_column($recepcion['donde'], 'clave'));
        $this->assertSame('(sin clasificar)', $this->fila($r['por_lugar'], TicketsReporteService::SIN_CLASIFICAR)['nombre']);
        $this->assertSame(['con_cierre_sin_hora' => 1, 'clasificacion_anterior' => 1, 'sin_clasificar' => 1, 'sin_pieza' => 2], $r['resumen']['avisos']);

        // Las opciones de los filtros traen las filas propias usadas, y Recepción con «(sin detalle)» por el de nivel Lugar.
        $lugares = array_column($r['opciones']['lugares'], null, 'clave');
        $this->assertSame(['n:pieza', 'n:areas comunes', 'n:recepcion', 'n:otro lugar', TicketsReporteService::ANTERIOR, TicketsReporteService::SIN_CLASIFICAR], array_keys($lugares));
        $this->assertContains(TicketsReporteService::SIN_DETALLE, array_column($lugares['n:recepcion']['donde'], 'clave'));
        $this->assertSame(['n:bano o wc'], array_column($lugares[TicketsReporteService::ANTERIOR]['donde'], 'clave'));
        $cama = $this->fila($lugares['n:pieza']['donde'], 'n:cama');
        $this->assertSame(['n:rota o suelta', 'n:colchon en mal estado', TicketsReporteService::SIN_DETALLE], array_column($cama['que_paso'], 'clave'));
    }

    public function testLaPruebaQuedaFueraDeTodo(): void
    {
        $inodoro = $this->nodo($this->hotel1, 'Pieza', 'Inodoro');
        $this->ticket($this->hotel1, $this->prueba, $inodoro, '2026-11-02 08:00');
        $this->ticket($this->hotel1, $this->prueba, $inodoro, '2026-11-19 08:00');
        $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-02 09:00');

        $r = $this->reporte('2026-11-01', '2026-11-04');
        $this->assertSame(1, $r['resumen']['total']);
        $this->assertSame(1, $r['resumen']['pendientes_sin_responsable_hoy']);
        $this->assertSame(['101'], array_column($r['por_pieza']['filas'], 'numero'));
        $this->assertSame(1, $r['por_pieza']['filas'][0]['ultimos_30']);
        $this->assertSame(0, $r['comparativo']['total']['anterior']);
    }

    public function testFiltrosEnCascadaYNormalizados(): void
    {
        $this->ticket($this->hotel1, $this->p101, $this->nodo($this->hotel1, 'Pieza', 'Inodoro', 'Tapado'), '2026-11-02 08:00');
        $this->ticket($this->hotel1, $this->p101, $this->nodo($this->hotel1, 'Pieza', 'Inodoro', 'Fuga de agua'), '2026-11-02 09:00');
        $this->ticket($this->hotel1, $this->p102, $this->nodo($this->hotel1, 'Pieza', 'Cama'), '2026-11-02 10:00');
        $this->ticket($this->hotel1, $this->piscina, $this->nodo($this->hotel1, 'Áreas comunes', 'Luz o enchufe'), '2026-11-02 11:00');
        $this->ticket($this->hotel2, null, $this->nodo($this->hotel2, 'Recepción', 'Luz o enchufe'), '2026-11-02 12:00');

        $r = $this->reporte('2026-11-01', '2026-11-04', 'ambos', ['lugar' => 'n:pieza', 'donde' => 'n:inodoro']);
        $this->assertSame(2, $r['resumen']['total']);
        $this->assertSame(['lugar' => 'n:pieza', 'donde' => 'n:inodoro', 'que_paso' => ''], array_intersect_key($r['filtros'], array_flip(['lugar', 'donde', 'que_paso'])));
        $this->assertSame('que_paso', $r['hotel_x_lugar']['nivel'], 'con Dónde, la matriz baja a Qué pasó');

        $r = $this->reporte('2026-11-01', '2026-11-04', 'ambos', ['lugar' => 'n:pieza']);
        $this->assertSame(3, $r['resumen']['total']);
        $this->assertSame('donde', $r['hotel_x_lugar']['nivel']);

        // Dónde sin Lugar, o Qué pasó sin Dónde, se ignoran (no existe la vista «por qué pasó»).
        $r = $this->reporte('2026-11-01', '2026-11-04', 'ambos', ['donde' => 'n:luz o enchufe']);
        $this->assertSame(5, $r['resumen']['total']);
        $this->assertSame('', $r['filtros']['donde']);
        $r = $this->reporte('2026-11-01', '2026-11-04', 'ambos', ['lugar' => 'n:pieza', 'que_paso' => 'n:tapado']);
        $this->assertSame(3, $r['resumen']['total']);
        $this->assertSame('', $r['filtros']['que_paso']);

        // Una clave que no existe se ignora; con un hotel elegido, solo valen las opciones de su lista.
        $r = $this->reporte('2026-11-01', '2026-11-04', 'ambos', ['lugar' => 'n:no existe']);
        $this->assertSame(['', 5], [$r['filtros']['lugar'], $r['resumen']['total']]);
        Database::execute('UPDATE listas_opciones SET nombre = ? WHERE id = ?', ['Habitación', $this->nodo($this->hotel2, 'Pieza')]);
        $r = $this->reporte('2026-11-01', '2026-11-04', 'inn', ['lugar' => 'n:pieza']);
        $this->assertSame(['inn', '', 1], [$r['filtros']['hotel'], $r['filtros']['lugar'], $r['resumen']['total']]);
        $this->assertSame(['Hotel Dos'], array_column($r['hoteles'], 'nombre'));
        $this->assertNotContains('n:pieza', array_column($r['opciones']['lugares'], 'clave'));

        // Las opciones «usadas» no cuentan la PRUEBA ni, con un hotel elegido, los tickets del otro hotel.
        $vieja = $this->opcionAnterior('Baño o WC');
        $this->ticket($this->hotel1, $this->p101, $vieja, '2026-11-02 13:00');
        $lugares = fn (string $hotel): array => array_column($this->reporte('2026-11-01', '2026-11-04', $hotel)['opciones']['lugares'], 'clave');
        $this->assertContains(TicketsReporteService::ANTERIOR, $lugares('ambos'));
        $this->assertNotContains(TicketsReporteService::ANTERIOR, $lugares('inn'));
        Database::execute('UPDATE tickets SET habitacion_id = ? WHERE tipo_id = ?', [$this->prueba, $vieja]);
        $this->assertNotContains(TicketsReporteService::ANTERIOR, $lugares('ambos'));

        // Dónde con «Luz o enchufe» de Áreas comunes no se mezcla con el de Recepción.
        $r = $this->reporte('2026-11-01', '2026-11-04', 'ambos', ['lugar' => 'n:areas comunes', 'donde' => 'n:luz o enchufe']);
        $this->assertSame(1, $r['resumen']['total']);
    }

    // ── 1.ª respuesta ────────────────────────────────────────────────────────

    public function testPrimeraRespuesta(): void
    {
        $tipo = $this->nodo($this->hotel1, 'Pieza', 'Inodoro');
        $comentario = function (int $ticket, int $usuario, string $local): void {
            Database::execute('INSERT INTO tickets_comentarios (ticket_id, usuario_id, comentario, created_at) VALUES (?, ?, ?, ?)', [$ticket, $usuario, 'Comentario', $this->utc($local)]);
        };
        $ultimoAudit = function (string $local): void {
            Database::execute('UPDATE audit_log SET created_at = ? WHERE id = (SELECT MAX(id) FROM audit_log)', [$this->utc($local)]);
        };

        // A: el comentario de quien lo reportó no cuenta; el de otra persona, a las 3 h, sí.
        $a = $this->ticket($this->hotel1, $this->p101, $tipo, '2026-11-02 08:00');
        $comentario($a, $this->ana, '2026-11-02 09:00');
        $comentario($a, $this->bruno, '2026-11-02 11:00');
        // B: gana lo primero: el paso a «en progreso» (2 h) antes que el comentario (5 h). El audit es el real.
        $b = $this->ticket($this->hotel1, $this->p101, $tipo, '2026-11-02 08:00');
        (new TicketService())->cambiarEstado($b, 'en_progreso', $this->bruno);
        $ultimoAudit('2026-11-02 10:00');
        $comentario($b, $this->bruno, '2026-11-02 13:00');
        // C: asignar no cuenta.
        $c = $this->ticket($this->hotel1, $this->p101, $tipo, '2026-11-02 08:00');
        Logger::audit($this->bruno, 'ticket.asignar', 'ticket', $c, ['asignado_a' => $this->bruno]);

        $this->assertStringContainsString(
            '"desde":"abierto"',
            (string) Database::fetchColumn("SELECT detalles_json FROM audit_log WHERE accion = 'ticket.cambiar_estado' AND entidad_id = ?", [$b]),
            'el LIKE del reporte depende de este formato de Logger::audit'
        );
        $r = $this->reporte('2026-11-01', '2026-11-04');
        $h = $r['por_hotel']['filas'][0];
        $this->assertSame([2.5, 2, 1], [$h['horas_respuesta'], $h['n_respuesta'], $h['sin_respuesta']], 'promedio de 3 h y 2 h; C sin respuesta');
    }

    // ── R9 ───────────────────────────────────────────────────────────────────

    public function testUnHastaFuturoSeCortaEnHoy(): void
    {
        $r = $this->reporte('2026-11-01', '2026-11-30');
        $this->assertSame(['2026-11-01', self::HOY], [$r['filtros']['desde'], $r['filtros']['hasta']]);
        $this->assertSame([self::HOY, 20, true], [$r['comparativo']['actual']['hasta'], $r['comparativo']['actual']['dias'], $r['comparativo']['anterior']['es_mes']]);
        $this->assertCount(20, $r['por_dia']['dias']);
    }

    public function testPeriodoAnteriorConLaReglaDeMesCalendario(): void
    {
        $this->assertSame(['desde' => '2026-09-01', 'hasta' => '2026-09-30', 'es_mes' => true], TicketsReporteService::periodoAnterior('2026-10-01', '2026-10-31', self::HOY));
        $this->assertSame(['desde' => '2026-10-01', 'hasta' => '2026-10-31', 'es_mes' => true], TicketsReporteService::periodoAnterior('2026-11-01', '2026-11-20', self::HOY), 'el mes en curso, hasta hoy');
        $this->assertSame(['desde' => '2026-10-26', 'hasta' => '2026-11-01', 'es_mes' => false], TicketsReporteService::periodoAnterior('2026-11-02', '2026-11-08', self::HOY));
        $this->assertSame(['desde' => '2026-10-17', 'hasta' => '2026-10-31', 'es_mes' => false], TicketsReporteService::periodoAnterior('2026-11-01', '2026-11-15', self::HOY), 'del 1 al 15 no es un mes');
        $this->assertSame(['desde' => '2026-02-01', 'hasta' => '2026-02-28', 'es_mes' => true], TicketsReporteService::periodoAnterior('2026-03-01', '2026-03-31', self::HOY));
    }

    public function testComparativoConAlzaSinBaseYSerieSemanal(): void
    {
        $inodoro = $this->nodo($this->hotel1, 'Pieza', 'Inodoro');
        $recepcion = $this->nodo($this->hotel1, 'Recepción', 'Puerta o cerradura');
        // Período 10–16/11 contra 03–09/11 (mismo largo, justo antes).
        foreach (['03', '04', '05', '06', '07'] as $d) {
            $this->ticket($this->hotel1, $this->p101, $inodoro, "2026-11-{$d} 10:00");
        }
        foreach (['10', '10', '11', '12', '13', '14', '15', '16'] as $d) {
            $this->ticket($this->hotel1, $this->p101, $inodoro, "2026-11-{$d} 10:00");
        }
        $this->ticket($this->hotel1, null, $recepcion, '2026-11-04 10:00');
        $this->ticket($this->hotel1, null, $recepcion, '2026-11-11 10:00');
        $this->ticket($this->hotel1, null, $recepcion, '2026-11-12 10:00');
        $this->ticket($this->hotel1, $this->p101, $this->opcionAnterior('Baño o WC'), '2026-11-05 10:00');

        $c = $this->reporte('2026-11-10', '2026-11-16')['comparativo'];
        $this->assertSame(['2026-11-03', '2026-11-09', false], [$c['anterior']['desde'], $c['anterior']['hasta'], $c['anterior']['es_mes']]);
        $this->assertSame(1, $c['aviso_anterior']);
        $filas = [];
        foreach ($c['filas'] as $f) {
            $filas[$f['nivel'] . ':' . $f['clave']] = $f;
        }
        $this->assertSame([8, 5, 60.0, 'alza'], [$filas['lugar:n:pieza']['actual'], $filas['lugar:n:pieza']['anterior'], $filas['lugar:n:pieza']['variacion'], $filas['lugar:n:pieza']['marca']]);
        $this->assertSame([8, 5, 'alza'], [$filas['donde:n:inodoro']['actual'], $filas['donde:n:inodoro']['anterior'], $filas['donde:n:inodoro']['marca']]);
        $this->assertSame([2, 1, null, 'sin_base'], [$filas['lugar:n:recepcion']['actual'], $filas['lugar:n:recepcion']['anterior'], $filas['lugar:n:recepcion']['variacion'], $filas['lugar:n:recepcion']['marca']]);
        $this->assertSame([0, 1], [$filas['lugar:' . TicketsReporteService::ANTERIOR]['actual'], $filas['lugar:' . TicketsReporteService::ANTERIOR]['anterior']]);
        $this->assertSame([10, 7], [$c['total']['actual'], $c['total']['anterior']]);

        // Serie semanal: lunes a domingo, la misma suma que R7.
        $semanas = $c['por_semana']['actual'];
        $this->assertSame([['2026-11-10', '2026-11-15', 6, 9], ['2026-11-16', '2026-11-16', 1, 1]], array_map(static fn (array $s): array => [$s['desde'], $s['hasta'], $s['dias'], $s['tickets']], $semanas));
        $porDia = $this->reporte('2026-11-10', '2026-11-16')['por_dia']['dias'];
        $this->assertSame(array_sum(array_column($porDia, 'total')), array_sum(array_column($semanas, 'tickets')));

        // Con el umbral en 70 % ya no hay alza.
        Database::execute("INSERT INTO alertas_config (clave, valor) VALUES ('reportes_tickets_alza_pct', '70')");
        $c = $this->reporte('2026-11-10', '2026-11-16')['comparativo'];
        $this->assertNull($c['filas'][0]['marca']);
    }

    public function testComparativoPorDiaEntreMesesDeDistintoLargo(): void
    {
        $tipo = $this->nodo($this->hotel1, 'Pieza', 'Inodoro');
        for ($d = 1; $d <= 31; $d++) {
            $this->ticket($this->hotel1, $this->p101, $tipo, sprintf('2026-10-%02d 10:00', $d));
        }
        for ($d = 1; $d <= 20; $d++) {
            $this->ticket($this->hotel1, $this->p101, $tipo, sprintf('2026-11-%02d 10:00', $d));
        }
        // Noviembre en curso (1 al 20, hoy) contra octubre completo: 1 por día en los dos, sin variación.
        $c = $this->reporte('2026-11-01', self::HOY)['comparativo'];
        $this->assertTrue($c['anterior']['es_mes']);
        $this->assertSame([20, 31, 1.0, 1.0, 0.0, null], [
            $c['total']['actual'], $c['total']['anterior'], $c['total']['por_dia_actual'], $c['total']['por_dia_anterior'], $c['total']['variacion'], $c['total']['marca'],
        ]);
    }

    // ── R10 ──────────────────────────────────────────────────────────────────

    public function testPorPiezaYUltimos30Dias(): void
    {
        $inodoro = $this->nodo($this->hotel1, 'Pieza', 'Inodoro');
        $cama = $this->nodo($this->hotel1, 'Pieza', 'Cama');
        $agua = $this->nodo($this->hotel1, 'Áreas comunes', 'Agua o fuga');
        $recepcion = $this->nodo($this->hotel1, 'Recepción', 'Puerta o cerradura');
        // Período 01/10–10/11; los últimos 30 días van del 22/10 al 20/11 (hoy).
        $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-02 10:00');
        $this->ticket($this->hotel1, $this->p101, $cama, '2026-11-05 10:00');
        $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-15 10:00');    // solo en «Últimos 30 días»
        $this->ticket($this->hotel1, $this->p102, $inodoro, '2026-10-05 10:00');    // solo en «tickets»
        $this->ticket($this->hotel2, $this->p201, $this->nodo($this->hotel2, 'Pieza', 'Inodoro'), '2026-11-18 10:00'); // sin fila
        // El borde de hoy−29 en hora de Chile: las 00:30 del 22/10 cuentan; las 23:30 del 21/10, no.
        $this->ticket($this->hotel1, $this->piscina, $agua, '2026-10-22 00:30');
        $this->ticket($this->hotel1, $this->piscina, $agua, '2026-10-21 23:30');
        $this->ticket($this->hotel1, null, $recepcion, '2026-11-03 10:00');
        $this->ticket($this->hotel1, null, $recepcion, '2026-11-19 10:00');
        $this->ticket($this->hotel1, $this->prueba, $inodoro, '2026-11-16 10:00');  // la PRUEBA no suma

        $r = $this->reporte('2026-10-01', '2026-11-10');
        $pp = $r['por_pieza'];
        $this->assertSame(['desde' => '2026-10-22', 'hasta' => self::HOY], $pp['ultimos_30']);
        $this->assertSame(['101', 'Piscina', '102'], array_column($pp['filas'], 'numero'), 'de más a menos tickets en el período; el 201 no tiene fila');
        $filas = array_column($pp['filas'], null, 'numero');
        $this->assertSame([2, 3, 'Cama', 2], [$filas['101']['tickets'], $filas['101']['ultimos_30'], $filas['101']['donde_frecuente'], $filas['101']['donde_distintos']]);
        $this->assertSame(['2026-11-02', '2026-11-05'], [$filas['101']['primero'], $filas['101']['ultimo']]);
        $this->assertSame([1, 0], [$filas['102']['tickets'], $filas['102']['ultimos_30']]);
        $this->assertSame([2, 1, true], [$filas['Piscina']['tickets'], $filas['Piscina']['ultimos_30'], $filas['Piscina']['es_area']]);
        $this->assertFalse($filas['101']['reincidente'], 'la muestra mínima es 5');
        $this->assertSame([['tickets' => '1', 'piezas' => 1], ['tickets' => '2', 'piezas' => 2]], array_slice($pp['distribucion'], 0, 2));
        $this->assertSame([['clave' => 'n:recepcion', 'nombre' => 'Recepción', 'tickets' => 1, 'ultimos_30' => 2]], $pp['sin_pieza']);

        // Con la clasificación, «Últimos 30 días» también se filtra; la muestra mínima viene de Ajustes.
        Database::execute("INSERT INTO alertas_config (clave, valor) VALUES ('reportes_tickets_min_muestra', '1')");
        $r = $this->reporte('2026-10-01', '2026-11-10', 'ambos', ['lugar' => 'n:pieza', 'donde' => 'n:inodoro']);
        $this->assertSame(['101', '102'], array_column($r['por_pieza']['filas'], 'numero'));
        $filas = array_column($r['por_pieza']['filas'], null, 'numero');
        $this->assertSame([1, 2, true], [$filas['101']['tickets'], $filas['101']['ultimos_30'], $filas['101']['reincidente']]);
        $this->assertSame([], $r['por_pieza']['sin_pieza']);

        // Con el hotel 2, sus piezas; el 201 sigue sin fila (su ticket no es del período).
        $this->assertSame([], $this->reporte('2026-10-01', '2026-11-10', 'inn')['por_pieza']['filas']);
    }

    // ── Excel y privacidad ───────────────────────────────────────────────────

    public function testExcelSinTitulosNiNombres(): void
    {
        $id = $this->ticket($this->hotel1, $this->p101, $this->nodo($this->hotel1, 'Pieza', 'Inodoro', 'Tapado'), '2026-11-02 08:00', 'resuelto', '2026-11-02 09:30');
        $id2 = $this->ticket($this->hotel2, null, null, '2026-11-03 08:00');
        // Bruno comenta, cambia el estado y queda de responsable: su nombre igual no debe salir.
        Database::execute('INSERT INTO tickets_comentarios (ticket_id, usuario_id, comentario, created_at) VALUES (?, ?, ?, ?)', [$id, $this->bruno, 'Comentario', $this->utc('2026-11-02 08:30')]);
        (new TicketService())->cambiarEstado($id2, 'en_progreso', $this->bruno);
        Database::execute('INSERT INTO tickets_asignados (ticket_id, usuario_id, asignado_por) VALUES (?, ?, ?)', [$id2, $this->bruno, $this->bruno]);

        $hojas = $this->svc->hojasReporte('2026-11-01', '2026-11-04', 'ambos', [], self::HOY);
        $this->assertSame(['Resumen', 'Por lugar', 'Hotel x lugar', 'Por día', 'Comparativo', 'Por pieza o área', 'Datos'], array_keys($hojas));
        foreach (array_keys($hojas) as $nombre) {
            $this->assertLessThanOrEqual(31, mb_strlen($nombre));
            $this->assertDoesNotMatchRegularExpression('/[\/\\\\?*\[\]:]/', $nombre);
        }
        $this->assertSame(
            ['N°', 'Fecha', 'Hora', 'Hotel', 'Lugar', 'Pieza o área', 'Dónde', 'Qué pasó', 'Estado', 'Prioridad', 'Horas a la 1.ª respuesta', 'Horas de cierre'],
            $hojas['Datos'][0]
        );
        $fila = $hojas['Datos'][1];
        $this->assertSame(['02/11/2026', '08:00', 'Hotel Uno', 'Pieza', '101', 'Inodoro', 'Tapado', 'Resuelto', 'Normal'], array_slice($fila, 1, 9));
        $this->assertIsInt($fila[0]);
        $this->assertSame(1.5, $fila[11], 'las horas van como número');
        $this->assertSame(['(sin clasificar)', '', '(sin detalle)', '(sin detalle)'], [$hojas['Datos'][2][4], $hojas['Datos'][2][5], $hojas['Datos'][2][6], $hojas['Datos'][2][7]]);
        $this->assertStringStartsWith('Últimos 30 días (al 20/11/2026)', (string) $hojas['Por pieza o área'][0][4]);

        $todo = json_encode($hojas, JSON_UNESCAPED_UNICODE) . json_encode($this->reporte('2026-11-01', '2026-11-04'), JSON_UNESCAPED_UNICODE);
        foreach (['Título reservado', 'Descripción reservada', 'Ana Reportante', 'Bruno Resolutor'] as $privado) {
            $this->assertStringNotContainsString($privado, $todo);
        }
        $this->assertNull($this->reporte('2026-11-01', '2026-11-04')['por_persona']);

        // Con el permiso: las dos hojas por persona antes de «Datos», que sigue sin nombres.
        $conPersonas = $this->svc->hojasReporte('2026-11-01', '2026-11-04', 'ambos', [], self::HOY, conPersonas: true);
        $this->assertSame(
            ['Resumen', 'Por lugar', 'Hotel x lugar', 'Por día', 'Comparativo', 'Por pieza o área', 'Quién reporta', 'Por persona', 'Datos'],
            array_keys($conPersonas)
        );
        $this->assertSame(['Ana Reportante', 2, 100.0], $conPersonas['Quién reporta'][1]);
        $this->assertStringContainsString('Bruno Resolutor', json_encode($conPersonas['Por persona'], JSON_UNESCAPED_UNICODE));
        $this->assertSame($hojas['Datos'], $conPersonas['Datos']);
        foreach (['Título reservado', 'Descripción reservada'] as $privado) {
            $this->assertStringNotContainsString($privado, json_encode($conPersonas, JSON_UNESCAPED_UNICODE));
        }
    }

    // ── R5 y R6 · Por persona ───────────────────────────────────────────────

    public function testQuienReportaTraeATodasLasPersonas(): void
    {
        $inodoro = $this->nodo($this->hotel1, 'Pieza', 'Inodoro');
        // 12 personas: la k-ésima reporta k tickets (78 en total).
        $total = 0;
        for ($k = 1; $k <= 12; $k++) {
            $id = $this->persona(sprintf('Persona %02d', $k));
            for ($i = 0; $i < $k; $i++) {
                $tk = $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-02 08:00');
                Database::execute('UPDATE tickets SET levantado_por = ? WHERE id = ?', [$id, $tk]);
                $total++;
            }
        }
        // Uno en la PRUEBA y otro fuera del período no cuentan.
        $this->ticket($this->hotel1, $this->prueba, $inodoro, '2026-11-02 08:00');
        $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-10-20 08:00');

        $q = $this->personas('2026-11-01', '2026-11-04')['quien_reporta'];
        $this->assertCount(12, $q);
        $this->assertSame(['Persona 12', 12], [$q[0]['nombre'], $q[0]['creados']]);
        $this->assertSame(['Persona 01', 1], [$q[11]['nombre'], $q[11]['creados']]);
        $this->assertSame(round(12 / $total * 100, 1), $q[0]['pct']);
        $this->assertSame($total, array_sum(array_column($q, 'creados')));

        $hoja = $this->svc->hojasReporte('2026-11-01', '2026-11-04', 'ambos', [], self::HOY, conPersonas: true)['Quién reporta'];
        $this->assertCount(13, $hoja, 'el Excel trae a las 12, no solo las 10 de la pantalla');
    }

    public function testQuienMarcoResueltoCuentaElUltimoYSoloSiHoyTieneCierre(): void
    {
        $carla = $this->persona('Carla Tercera');
        $inodoro = $this->nodo($this->hotel1, 'Pieza', 'Inodoro');
        $recepcion = $this->nodo($this->hotel1, 'Recepción', 'Puerta o cerradura');

        // A: Bruno lo resuelve, se reabre y Carla lo resuelve de nuevo → cuenta solo Carla (4 h desde la creación).
        $a = $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-02 08:00', 'resuelto', '2026-11-02 12:00');
        $this->evento($a, $this->bruno, 'abierto', 'resuelto', '2026-11-02 09:00');
        $this->evento($a, $this->bruno, 'resuelto', 'abierto', '2026-11-02 10:00');
        $this->evento($a, $carla, 'abierto', 'resuelto', '2026-11-02 12:00');
        // B: Bruno lo resolvió pero se reabrió y sigue pendiente → no suma.
        $b = $this->ticket($this->hotel1, $this->p102, $inodoro, '2026-11-02 08:00', 'en_progreso');
        $this->evento($b, $this->bruno, 'abierto', 'resuelto', '2026-11-02 09:00');
        $this->evento($b, $this->bruno, 'resuelto', 'en_progreso', '2026-11-02 10:00');
        // C: creado antes del período y resuelto dentro, después cerrado → cuenta (por la fecha del evento): 50 h.
        $c = $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-10-31 10:00', 'cerrado', '2026-11-02 12:00');
        $this->evento($c, $this->bruno, 'abierto', 'resuelto', '2026-11-02 12:00');
        $this->evento($c, $this->bruno, 'resuelto', 'cerrado', '2026-11-03 09:00');
        // D: resuelto por el sistema (sin usuario) → «Sistema», 1 h.
        $d = $this->ticket($this->hotel1, $this->p101, $recepcion, '2026-11-03 08:00', 'resuelto', '2026-11-03 09:00');
        $this->evento($d, null, 'abierto', 'resuelto', '2026-11-03 09:00');
        // E: resuelto después del período → no entra.
        $e = $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-03 08:00', 'resuelto', '2026-11-10 08:00');
        $this->evento($e, $carla, 'abierto', 'resuelto', '2026-11-10 08:00');
        // F: cerrado directo dentro del período, sin pasar por resuelto → «cerrados sin marcar resuelto».
        $f = $this->ticket($this->hotel1, $this->p102, $inodoro, '2026-11-03 08:00', 'cerrado', '2026-11-03 10:00');
        $this->evento($f, $this->bruno, 'abierto', 'cerrado', '2026-11-03 10:00');
        // H: Bruno lo resolvió, se reabrió y se cerró directo → no es de Bruno; cuenta como cerrado sin marcar resuelto.
        $h = $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-02 08:00', 'cerrado', '2026-11-03 15:00');
        $this->evento($h, $this->bruno, 'abierto', 'resuelto', '2026-11-02 10:00');
        $this->evento($h, $carla, 'resuelto', 'abierto', '2026-11-03 09:00');
        $this->evento($h, $carla, 'abierto', 'cerrado', '2026-11-03 15:00');
        // I: hotel 2, resuelto por Carla → solo sale sin filtro de hotel.
        $i = $this->ticket($this->hotel2, $this->p201, null, '2026-11-02 08:00', 'resuelto', '2026-11-02 10:00');
        $this->evento($i, $carla, 'abierto', 'resuelto', '2026-11-02 10:00');
        // G: en la PRUEBA → nada.
        $g = $this->ticket($this->hotel1, $this->prueba, $inodoro, '2026-11-02 08:00', 'resuelto', '2026-11-02 09:00');
        $this->evento($g, $this->bruno, 'abierto', 'resuelto', '2026-11-02 09:00');

        $pp = $this->personas('2026-11-01', '2026-11-04');
        $porNombre = array_column($pp['resolvieron'], null, 'nombre');
        $this->assertSame(['Carla Tercera', 'Bruno Resolutor', 'Sistema'], array_keys($porNombre), 'de mayor a menor');
        $this->assertSame([1, 50.0, 50.0, true], [$porNombre['Bruno Resolutor']['resueltos'], $porNombre['Bruno Resolutor']['horas_promedio'], $porNombre['Bruno Resolutor']['horas_maximo'], $porNombre['Bruno Resolutor']['pocos_datos']]);
        $this->assertSame([2, 3.0, 4.0], [$porNombre['Carla Tercera']['resueltos'], $porNombre['Carla Tercera']['horas_promedio'], $porNombre['Carla Tercera']['horas_maximo']]);
        $this->assertSame([null, 1, 1.0], [$porNombre['Sistema']['usuario_id'], $porNombre['Sistema']['resueltos'], $porNombre['Sistema']['horas_promedio']]);
        $this->assertSame(2, $pp['cerrados_sin_resolver'], 'F (cerrado directo) y H (reabierto y cerrado directo)');

        // Con un hotel elegido, lo del otro hotel no cuenta.
        $hotel1 = array_column($this->personas('2026-11-01', '2026-11-04', '1_sur')['resolvieron'], null, 'nombre');
        $this->assertSame(1, $hotel1['Carla Tercera']['resueltos']);

        // La clasificación filtra: con Lugar = Recepción solo queda el del sistema.
        $soloRecepcion = $this->personas('2026-11-01', '2026-11-04', 'ambos', ['lugar' => 'n:recepcion']);
        $this->assertSame(['Sistema'], array_column($soloRecepcion['resolvieron'], 'nombre'));
        $this->assertSame(0, $soloRecepcion['cerrados_sin_resolver']);

        // Un día sin tickets creados: «Por persona» igual trae lo resuelto ese día (va por la fecha del evento).
        $soloEl2 = $this->svc->reporte('2026-11-02', '2026-11-02', 'ambos', [], self::HOY, conPersonas: true);
        $this->assertSame(['Carla Tercera', 'Bruno Resolutor'], array_column($soloEl2['por_persona']['resolvieron'], 'nombre'));
        Database::execute("UPDATE tickets SET created_at = ? WHERE created_at >= ?", [$this->utc('2026-10-01 08:00'), $this->utc('2026-11-02 00:00')]);
        $sinCreados = $this->svc->reporte('2026-11-02', '2026-11-02', 'ambos', [], self::HOY, conPersonas: true);
        $this->assertSame(0, $sinCreados['resumen']['total']);
        $this->assertNotSame([], $sinCreados['por_persona']['resolvieron']);
        // Con la muestra mínima en 1 ya no son «pocos datos».
        Database::execute("INSERT INTO alertas_config (clave, valor) VALUES (?, '1')", [TicketsReporteService::CLAVE_MUESTRA]);
        $this->assertFalse($this->personas('2026-11-01', '2026-11-04')['resolvieron'][0]['pocos_datos']);
    }

    public function testPendientesPorResponsableConCoResponsablesYSinResponsable(): void
    {
        $carla = $this->persona('Carla Tercera');
        $inodoro = $this->nodo($this->hotel1, 'Pieza', 'Inodoro');
        $asignar = static fn (int $ticket, int $usuario) => Database::execute('UPDATE tickets SET asignado_a = ? WHERE id = ?', [$usuario, $ticket]);

        $t1 = $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-10 08:00');           // 10 días
        $asignar($t1, $this->bruno);
        $t2 = $this->ticket($this->hotel1, $this->p102, $inodoro, '2026-11-18 23:30', 'en_progreso'); // 2 días (día de Chile)
        $asignar($t2, $this->bruno);
        Database::execute('INSERT INTO tickets_asignados (ticket_id, usuario_id, asignado_por) VALUES (?, ?, ?)', [$t2, $carla, $this->bruno]);
        $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-14 08:00');                  // sin responsable, 6 días
        $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-20 08:00');                  // sin responsable, 0 días
        $resuelto = $this->ticket($this->hotel1, $this->p101, $inodoro, '2026-11-01 08:00', 'resuelto', '2026-11-02 08:00');
        $asignar($resuelto, $carla);                                                               // con cierre: no cuenta
        $enPrueba = $this->ticket($this->hotel1, $this->prueba, $inodoro, '2026-11-01 08:00');
        $asignar($enPrueba, $carla);                                                               // PRUEBA: no cuenta
        $otroHotel = $this->ticket($this->hotel2, $this->p201, null, '2026-11-15 08:00');
        $asignar($otroHotel, $carla);                                                              // 5 días, hotel 2

        // Foto de hoy: el período no importa.
        $pp = $this->personas('2026-11-19', '2026-11-19');
        $porNombre = array_column($pp['pendientes_por_responsable'], null, 'nombre');
        $this->assertSame(['Bruno Resolutor', 'Carla Tercera'], array_keys($porNombre));
        $this->assertSame([2, 6.0, 10], [$porNombre['Bruno Resolutor']['pendientes'], $porNombre['Bruno Resolutor']['dias_promedio'], $porNombre['Bruno Resolutor']['dias_maximo']]);
        $this->assertSame([2, 3.5, 5], [$porNombre['Carla Tercera']['pendientes'], $porNombre['Carla Tercera']['dias_promedio'], $porNombre['Carla Tercera']['dias_maximo']]);
        $this->assertSame(['pendientes' => 2, 'dias_promedio' => 3.0, 'dias_maximo' => 6], $pp['pendientes_sin_responsable']);
        $this->assertSame(
            $pp['pendientes_sin_responsable']['pendientes'],
            $this->reporte('2026-11-19', '2026-11-19')['resumen']['pendientes_sin_responsable_hoy'],
            '«Sin responsable» es la misma cifra del resumen'
        );

        // Con un hotel elegido, el pendiente del otro hotel no cuenta.
        $hotel1 = array_column($this->personas('2026-11-19', '2026-11-19', '1_sur')['pendientes_por_responsable'], null, 'nombre');
        $this->assertSame(1, $hotel1['Carla Tercera']['pendientes']);
        // Nadie pendiente: la fila «Sin responsable» igual viene, en cero.
        Database::execute("UPDATE tickets SET estado = 'cerrado'");
        $vacio = $this->personas('2026-11-19', '2026-11-19');
        $this->assertSame([], $vacio['pendientes_por_responsable']);
        $this->assertSame(['pendientes' => 0, 'dias_promedio' => null, 'dias_maximo' => null], $vacio['pendientes_sin_responsable']);
    }
}
