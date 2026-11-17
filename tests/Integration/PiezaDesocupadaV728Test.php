<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Kernel;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Core\Router;
use Atankalama\Limpieza\Services\AuthService;
use Atankalama\Limpieza\Services\HabitacionService;
use Atankalama\Limpieza\Tests\Support\EscenarioCicloLimpieza;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * v7.28 «Pieza desocupada» (pedido del 16/11/2026): Recepción avisa desde el menú de la tarjeta que el huésped ya
 * dejó la pieza y el número se pone rojo. Vale solo hoy, se apaga al terminar la limpieza o con «Marcar limpia»,
 * no cambia el estado de la pieza y lo ven la lista de Habitaciones, la cola y el Inicio de quien limpia.
 */
final class PiezaDesocupadaV728Test extends TestCase
{
    use EscenarioCicloLimpieza;

    private Router $router;
    /** @var array<string, string> */
    private array $tokens = [];
    private int $recepcion;

    protected function setUp(): void
    {
        $this->prepararEscenario();
        foreach ([
            'recepcion' => ['44444444-4', 'Carla', 'Recepción'],
            'supervisora' => ['66666666-6', 'Paula', 'Supervisora'],
            'aseo' => ['77777777-7', 'Dora', 'Aseo'],
        ] as $clave => [$rut, $nombre, $rol]) {
            [$id, $pwd] = TestDatabase::crearUsuario($rut, $nombre, $rol);
            if ($clave === 'recepcion') {
                $this->recepcion = $id;
            }
            $this->tokens[$clave] = (new AuthService())->login($rut, $pwd)['token'];
        }
        $this->router = Kernel::construirRouter();
    }

    private function pedir(string $metodo, string $path, ?string $quien): Response
    {
        $cookies = $quien === null ? [] : [AuthService::SESSION_COOKIE => $this->tokens[$quien]];
        return $this->router->despachar(new Request(
            metodo: $metodo, path: $path, cuerpo: [], ruta: [], query: [], cookies: $cookies, headers: []
        ));
    }

    /** @return array<string, mixed> la fila de la pieza en /api/habitaciones (HabitacionService::listar) */
    private function enLista(string $numero): array
    {
        foreach ($this->habs->listar('ambos', null, false, true) as $fila) {
            if ($fila['numero'] === $numero) {
                return $fila;
            }
        }
        $this->fail("La pieza {$numero} no salió en la lista");
    }

    public function testRecepcionMarcaYQuitaSinTocarElEstado(): void
    {
        $id = $this->hab['101'];
        $r = $this->pedir('POST', "/api/habitaciones/{$id}/desocupada", 'recepcion');
        $this->assertSame(200, $r->status, $r->cuerpo);
        $datos = json_decode($r->cuerpo, true)['data'];
        $this->assertTrue($datos['desocupada']);
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}$/', (string) $datos['desocupada_hora']);

        $fila = $this->enLista('101');
        $this->assertTrue($fila['desocupada']);
        $this->assertSame('sucia', $fila['estado'], 'no cambia el estado de la pieza');
        $this->assertArrayNotHasKey('desocupada_at', $fila, 'la tarjeta recibe el dato ya resuelto');
        $this->assertFalse($this->enLista('102')['desocupada']);

        $this->assertSame(1, (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM #__audit_log WHERE accion = 'habitacion.marcar_desocupada' AND entidad_id = ? AND usuario_id = ?",
            [$id, $this->recepcion]
        ));
        $movs = $this->habs->obtenerMovimientos($id);
        $this->assertSame('nota', $movs[0]['tipo']);
        $this->assertSame('Avisó «Pieza desocupada»', $movs[0]['mensaje']);

        $r = $this->pedir('DELETE', "/api/habitaciones/{$id}/desocupada", 'recepcion');
        $this->assertSame(200, $r->status, $r->cuerpo);
        $this->assertFalse(json_decode($r->cuerpo, true)['data']['desocupada']);
        $this->assertFalse($this->enLista('101')['desocupada']);
        $this->assertSame('Quitó «Pieza desocupada»', $this->habs->obtenerMovimientos($id)[0]['mensaje']);
    }

    public function testPidenSesionYElPermiso(): void
    {
        $id = $this->hab['101'];
        foreach (['POST', 'DELETE'] as $metodo) {
            $this->assertSame(401, $this->pedir($metodo, "/api/habitaciones/{$id}/desocupada", null)->status);
            foreach (['aseo', 'supervisora'] as $quien) {
                $r = $this->pedir($metodo, "/api/habitaciones/{$id}/desocupada", $quien);
                $this->assertSame(403, $r->status, "{$metodo} con {$quien}");
                $this->assertSame('PERMISO_INSUFICIENTE', json_decode($r->cuerpo, true)['error']['codigo'] ?? null);
            }
        }
    }

    public function testPiezaInexistenteOAreaComun(): void
    {
        $this->assertSame(404, $this->pedir('POST', '/api/habitaciones/9999/desocupada', 'recepcion')->status);
        Database::execute('UPDATE #__habitaciones SET es_espacio_comun = 1 WHERE id = ?', [$this->hab['103']]);
        $r = $this->pedir('POST', "/api/habitaciones/{$this->hab['103']}/desocupada", 'recepcion');
        $this->assertSame(400, $r->status);
        $this->assertSame('ES_AREA_COMUN', json_decode($r->cuerpo, true)['error']['codigo'] ?? null);
    }

    public function testSoloValeElDiaEnQueSeMarco(): void
    {
        Database::execute(
            "UPDATE #__habitaciones SET desocupada_at = '2020-01-01T15:00:00.000Z', desocupada_por = ? WHERE id = ?",
            [$this->recepcion, $this->hab['101']]
        );
        $this->assertFalse($this->enLista('101')['desocupada'], 'una marca de otro día ya no cuenta');
        $this->assertNull($this->enLista('101')['desocupada_hora']);
    }

    public function testSeApagaAlTerminarLaLimpiezaYLaVeQuienLimpia(): void
    {
        $id = $this->hab['101'];
        $this->asig->asignarManual($id, $this->ana, $this->hoy);
        $this->habs->marcarDesocupada($id, $this->recepcion);

        $cola = $this->asig->colaDelTrabajador($this->ana, $this->hoy, true);
        $this->assertTrue($cola[0]['desocupada'], 'quien limpia también ve el número rojo');
        $this->assertArrayNotHasKey('desocupada_at', $cola[0]);

        $e = $this->chk->iniciarEjecucion($id, $this->ana, $this->hoy);
        $this->assertTrue($this->enLista('101')['desocupada'], 'empezar la limpieza no la apaga');
        $this->terminar($e->id, $this->ana);

        $this->assertFalse($this->enLista('101')['desocupada']);
        $this->assertNull(Database::fetchColumn('SELECT desocupada_at FROM #__habitaciones WHERE id = ?', [$id]));
    }

    public function testMarcarLimpiaTambienLaApaga(): void
    {
        $id = $this->hab['102'];
        $this->habs->marcarDesocupada($id, $this->recepcion);
        $this->chk->marcarLimpiaManual($id, $this->sofia);
        $this->assertFalse($this->enLista('102')['desocupada']);
    }

    public function testSinPermisoDeVerElDatoNoSale(): void
    {
        $id = $this->hab['101'];
        $this->asig->asignarManual($id, $this->ana, $this->hoy);
        $this->habs->marcarDesocupada($id, $this->recepcion);

        foreach ($this->habs->listar() as $fila) {
            $this->assertArrayNotHasKey('desocupada', $fila);
            $this->assertArrayNotHasKey('desocupada_at', $fila);
            $this->assertArrayNotHasKey('desocupada_por', $fila);
        }
        $cola = $this->asig->colaDelTrabajador($this->ana, $this->hoy);
        $this->assertArrayNotHasKey('desocupada', $cola[0]);
        $this->assertArrayNotHasKey('desocupada_at', $cola[0]);
    }

    /** Por las rutas: lo ven quienes tienen habitaciones.ver_desocupada, y quitarle el permiso a un rol se lo esconde. */
    public function testLasRutasRespetanElPermisoDeVer(): void
    {
        $id = $this->hab['101'];
        $dora = (int) Database::fetchColumn("SELECT id FROM #__usuarios WHERE rut = '77777777-7'");
        $this->asig->asignarManual($id, $dora, $this->hoy);
        $this->habs->marcarDesocupada($id, $this->recepcion);

        $inicio = fn (): array => json_decode($this->pedir('GET', '/api/home/trabajador', 'aseo')->cuerpo, true)['data'];
        $cola = fn (): array => json_decode($this->pedir('GET', "/api/usuarios/{$dora}/cola", 'aseo')->cuerpo, true)['data']['cola'];
        $lista = fn (string $quien): array => json_decode($this->pedir('GET', '/api/habitaciones', $quien)->cuerpo, true)['data']['habitaciones'];

        $this->assertTrue($inicio()['habitacion_actual']['desocupada'], 'Aseo la ve en su Inicio');
        $this->assertTrue($lista('supervisora')[0]['desocupada'], 'la Supervisora la ve en Habitaciones');

        Database::execute(
            "DELETE FROM #__rol_permisos WHERE permiso_codigo = 'habitaciones.ver_desocupada'
                AND rol_id IN (SELECT id FROM #__roles WHERE nombre IN ('Aseo', 'Supervisora'))"
        );
        $this->assertFalse($inicio()['habitacion_actual']['desocupada'], 'sin el permiso, el Inicio no la marca');
        $this->assertNull($inicio()['habitacion_actual']['desocupada_hora']);
        $this->assertArrayNotHasKey('desocupada', $cola()[0], 'ni la cola trae el dato');
        $this->assertArrayNotHasKey('desocupada', $lista('supervisora')[0]);
        $this->assertTrue($lista('recepcion')[0]['desocupada'], 'Recepción la sigue viendo');
    }

    public function testAnotarDesocupadaSinMarca(): void
    {
        $fila = HabitacionService::anotarDesocupada(['desocupada_at' => null, 'desocupada_por' => null]);
        $this->assertFalse($fila['desocupada']);
        $this->assertNull($fila['desocupada_hora']);
        $this->assertArrayNotHasKey('desocupada_por', $fila);
    }
}
