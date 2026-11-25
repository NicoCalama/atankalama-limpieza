<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Kernel;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Core\Router;
use Atankalama\Limpieza\Services\AuthService;
use Atankalama\Limpieza\Services\RevisionEntregaService;
use Atankalama\Limpieza\Services\ToallasService;
use Atankalama\Limpieza\Tests\Support\EscenarioCicloLimpieza;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * v7.28: Reportes se divide en RRHH (/reportes) y Operaciones (/reportes/operaciones), que parte con el reporte
 * de toallas: lo que entrega Recepción (pre-entrega + adicionales) contra lo que recupera Aseo al inspeccionar.
 */
final class ReportesOperacionesToallasV728Test extends TestCase
{
    use EscenarioCicloLimpieza;

    private Router $router;
    /** @var array<string, string> */
    private array $tokens = [];
    private int $recepcion;
    private ToallasService $toallas;
    private RevisionEntregaService $revisiones;

    protected function setUp(): void
    {
        $this->prepararEscenario();
        foreach ([
            'recepcion' => ['44444444-4', 'Carla', 'Recepción'],
            'supervisora' => ['66666666-6', 'Paula', 'Supervisora'],
            'aseo' => ['77777777-7', 'Dora', 'Aseo'],
            'admin' => ['88888888-8', 'Admina', 'Admin'],
        ] as $clave => [$rut, $nombre, $rol]) {
            [$id, $pwd] = TestDatabase::crearUsuario($rut, $nombre, $rol);
            if ($clave === 'recepcion') {
                $this->recepcion = $id;
            }
            $this->tokens[$clave] = (new AuthService())->login($rut, $pwd)['token'];
        }
        $this->router = Kernel::construirRouter();
        $this->toallas = new ToallasService();
        $this->revisiones = new RevisionEntregaService();
    }

    /** @param array<string, string> $query */
    private function pedir(string $path, ?string $quien, array $query = []): Response
    {
        $cookies = $quien === null ? [] : [AuthService::SESSION_COOKIE => $this->tokens[$quien]];
        $_SERVER['REQUEST_URI'] = $path; // el menú marca el ítem activo con Url::rutaActual()
        return $this->router->despachar(new Request(
            metodo: 'GET', path: $path, cuerpo: [], ruta: [], query: $query, cookies: $cookies, headers: []
        ));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_URI']);
    }

    private function siConToallas(string $numero, int $toallas): void
    {
        $this->revisiones->registrar($this->hab[$numero], 'si', null, null, null, $this->recepcion, null, $toallas);
    }

    public function testCruzaEntregadasYRecuperadas(): void
    {
        // 101: dos SÍ el mismo día (vale el último: 4), 2 adicionales, la supervisora recupera 5.
        $this->siConToallas('101', 3);
        $this->siConToallas('101', 4);
        $this->toallas->registrarAdicionales($this->hab['101'], 2, $this->recepcion);
        $this->limpiar('101', $this->ana);
        $this->aud->emitirVeredicto($this->hab['101'], $this->sofia, 'aprobado', null, [], null, 5);

        // 102: SÍ con 2, inspección sin el número (sin dato).
        $this->siConToallas('102', 2);
        $this->limpiar('102', $this->ana);
        $this->aud->emitirVeredicto($this->hab['102'], $this->sofia, 'aprobado');

        // 103 de prueba: no cuenta.
        Database::execute('UPDATE #__habitaciones SET es_prueba = 1 WHERE id = ?', [$this->hab['103']]);
        $this->siConToallas('103', 9);

        $rep = $this->toallas->reporte($this->hoy, $this->hoy);
        $this->assertSame([
            'entregadas_pre_entrega' => 6, 'adicionales' => 2, 'entregadas' => 8, 'recuperadas' => 5,
            'diferencia' => 3, 'inspecciones_sin_dato' => 1,
        ], $rep['totales']);
        $this->assertCount(1, $rep['por_dia']);
        $this->assertSame($this->hoy, $rep['por_dia'][0]['fecha']);
        $this->assertSame(8, $rep['por_dia'][0]['entregadas']);

        $porNumero = array_column($rep['por_pieza'], null, 'numero');
        $this->assertSame(['101', '102'], array_column($rep['por_pieza'], 'numero'), 'sin la de prueba');
        $p101 = $porNumero['101'];
        $this->assertSame(4, $p101['entregadas_pre_entrega'], 'vale el último SÍ del día');
        $this->assertSame(6, $p101['entregadas']);
        $this->assertSame(5, $p101['recuperadas']);
        $this->assertSame(1, $p101['diferencia']);
        $this->assertSame(
            [['pre_entrega', 3, false], ['pre_entrega', 4, true], ['adicionales', 2, true], ['recuperadas', 5, true]],
            array_map(static fn (array $r): array => [$r['tipo'], $r['cantidad'], $r['cuenta']], $p101['detalle'])
        );
        $this->assertSame('Sofia', $p101['detalle'][3]['persona']);
        $this->assertSame(1, $porNumero['102']['inspecciones_sin_dato']);

        // Filtro de hotel: el 1 Sur no tiene nada del INN.
        $this->assertSame(0, $this->toallas->reporte($this->hoy, $this->hoy, 'inn')['totales']['entregadas']);
        $this->assertSame(8, $this->toallas->reporte($this->hoy, $this->hoy, '1_sur')['totales']['entregadas']);

        // Fuera del período no cuenta.
        $ayer = date('Y-m-d', strtotime($this->hoy . ' -1 day'));
        $this->assertSame(0, $this->toallas->reporte($ayer, $ayer)['totales']['entregadas']);
    }

    public function testElExcelTraeLasTresHojas(): void
    {
        $this->siConToallas('101', 3);
        $hojas = $this->toallas->hojasReporte($this->hoy, $this->hoy);
        $this->assertSame(['Por día', 'Por pieza', 'Detalle'], array_keys($hojas));
        $this->assertSame('TOTAL', end($hojas['Por día'])[0]);
        $this->assertSame('Pre-entrega (Recepción)', $hojas['Detalle'][1][4]);
        $this->assertSame(3, $hojas['Detalle'][1][5]);
    }

    public function testLasRutasPidenReportesVer(): void
    {
        foreach (['/api/reportes/toallas', '/api/reportes/toallas/exportar'] as $path) {
            $this->assertSame(401, $this->pedir($path, null)->status, $path);
            $this->assertSame(403, $this->pedir($path, 'aseo')->status, $path);
        }
        $this->siConToallas('101', 3);
        $r = $this->pedir('/api/reportes/toallas', 'admin', ['desde' => $this->hoy, 'hasta' => $this->hoy]);
        $this->assertSame(200, $r->status, $r->cuerpo);
        $this->assertSame(3, json_decode($r->cuerpo, true)['data']['totales']['entregadas']);

        $xlsx = $this->pedir('/api/reportes/toallas/exportar', 'admin', ['desde' => $this->hoy, 'hasta' => $this->hoy]);
        $this->assertSame(200, $xlsx->status);
        $this->assertStringStartsWith('PK', $xlsx->cuerpo, 'es un .xlsx');
    }

    public function testMenuYPantallas(): void
    {
        $oper = $this->pedir('/reportes/operaciones', 'admin');
        $this->assertSame(200, $oper->status);
        $this->assertStringContainsString('Reportes · Operaciones', $oper->cuerpo);
        $this->assertStringContainsString('reportesOperaciones(true, true)', $oper->cuerpo, 'v7.29: pestañas según el permiso');
        // Menú lateral y barra de abajo: Reportes abre RRHH y Operaciones.
        $this->assertStringContainsString('/reportes/operaciones"', $oper->cuerpo);
        $this->assertMatchesRegularExpression('/>\s*RRHH\s*</', $oper->cuerpo, 'menú lateral');
        $this->assertStringContainsString('Operaciones', $oper->cuerpo);

        $rrhh = $this->pedir('/reportes', 'admin');
        $this->assertStringContainsString('Reportes · RRHH', $rrhh->cuerpo);

        // Ajustes ya no tiene la tarjeta de Reportes.
        $ajustes = $this->pedir('/ajustes', 'admin');
        $this->assertStringNotContainsString('Indicadores y reportes operativos', $ajustes->cuerpo);

        // Barra del celular (Nicolás, 17/11/2026): nombres cortos y un «Más» con Reportes RRHH, Operaciones y Ajustes.
        $this->assertStringContainsString('>Más</span>', $oper->cuerpo);
        $this->assertStringContainsString('Reportes · Operaciones</span>', $oper->cuerpo);
        // v7.29: el Admin tiene las dos pestañas, y el «Más» lo dice.
        $this->assertStringContainsString('>Toallas y tickets</span>', $oper->cuerpo);
        $this->assertStringContainsString('>Piezas</span>', $oper->cuerpo);
        $this->assertStringContainsString('>Asignar</span>', $oper->cuerpo);

        // Sin reportes.ver: ni la pantalla ni el ítem; Ajustes queda como botón directo, sin «Más».
        $this->assertSame(302, $this->pedir('/reportes/operaciones', 'aseo')->status);
        $aseo = $this->pedir('/habitaciones', 'aseo')->cuerpo;
        $this->assertStringNotContainsString('/reportes/operaciones"', $aseo);
        $this->assertStringNotContainsString('>Más</span>', $aseo);
        $this->assertStringContainsString('>Ajustes</span>', $aseo);
    }
}
