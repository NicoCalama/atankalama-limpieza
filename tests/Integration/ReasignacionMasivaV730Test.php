<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Kernel;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Services\AsignacionException;
use Atankalama\Limpieza\Services\AuthService;
use Atankalama\Limpieza\Tests\Support\EscenarioCicloLimpieza;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/** v7.30 «Reasignación masiva»: varias tarjetas a otra persona con un solo motivo (todas o ninguna). */
final class ReasignacionMasivaV730Test extends TestCase
{
    use EscenarioCicloLimpieza;

    protected function setUp(): void
    {
        $this->prepararEscenario();
    }

    /** Asigna a Ana las piezas y devuelve los ids de sus tarjetas. @return list<int> */
    private function asignarAAna(array $numeros = ['101', '102', '103'], ?string $fecha = null, ?string $franja = null): array
    {
        return array_map(
            fn(string $n): int => $this->asig->asignarManual($this->hab[$n], $this->ana, $fecha ?? $this->hoy, $this->sofia, $franja)->id,
            $numeros
        );
    }

    /** @return list<string> */
    private function colaDe(int $usuario, ?string $fecha = null): array
    {
        return array_map(static fn(array $f): string => (string) $f['numero'], Database::fetchAll(
            'SELECT h.numero FROM #__asignaciones a JOIN #__habitaciones h ON h.id = a.habitacion_id
              WHERE a.usuario_id = ? AND a.fecha = ? AND a.activa = 1 ORDER BY a.orden_cola, a.id',
            [$usuario, $fecha ?? $this->hoy]
        ));
    }

    private function fallaSinMover(string $codigo, callable $accion): void
    {
        $antes = [$this->colaDe($this->ana), $this->colaDe($this->berta)];
        try {
            $accion();
            $this->fail("debió fallar con {$codigo}");
        } catch (AsignacionException $e) {
            $this->assertSame($codigo, $e->codigo, $e->getMessage());
        }
        $this->assertSame($antes, [$this->colaDe($this->ana), $this->colaDe($this->berta)], 'no se movió ninguna');
    }

    public function testMueveLasElegidasConUnSoloAviso(): void
    {
        $ids = $this->asignarAAna(['101', '102', '103'], null, 'mañana');
        $movidas = $this->asig->reasignarLote([$ids[0], $ids[2]], $this->berta, $this->hoy, 'Ausencia o atraso', 7, $this->sofia);

        $this->assertCount(2, $movidas);
        $this->assertSame(['102'], $this->colaDe($this->ana));
        $this->assertSame(['101', '103'], $this->colaDe($this->berta));
        $this->assertSame('mañana', $movidas[0]->franja, 'hereda la franja');

        $avisos = Database::fetchAll('SELECT titulo, cuerpo FROM #__notificaciones WHERE usuario_id = ?', [$this->berta]);
        $this->assertCount(1, $avisos);
        $this->assertSame('2 habitaciones asignadas', $avisos[0]['titulo']);
        $this->assertStringContainsString('101, 103', $avisos[0]['cuerpo']);
        $this->assertSame(2, (int) Database::fetchColumn("SELECT COUNT(*) FROM #__audit_log WHERE accion = 'asignacion.reasignar'"));
    }

    public function testUnaHechaFrenaTodoElLote(): void
    {
        $ids = $this->asignarAAna(['101', '102']);
        $e = $this->chk->iniciarEjecucion($this->hab['101'], $this->ana, $this->hoy);
        $this->terminar($e->id, $this->ana);
        $this->fallaSinMover('ESTADO_NO_REASIGNABLE', fn() => $this->asig->reasignarLote([$ids[1], $ids[0]], $this->berta, $this->hoy, 'm'));
    }

    public function testEnProgreso(): void
    {
        $ids = $this->asignarAAna(['101', '102']);
        $this->chk->iniciarEjecucion($this->hab['101'], $this->ana, $this->hoy);

        $this->fallaSinMover('HABITACION_EN_PROGRESO', fn() => $this->asig->reasignarLote([$ids[1], $ids[0]], $this->berta, $this->hoy, 'm', enProgresoIds: [$ids[0]]));
        $this->fallaSinMover('HABITACION_EMPEZADA', fn() => $this->asig->reasignarLote([$ids[1], $ids[0]], $this->berta, $this->hoy, 'm', puedeMoverEnProgreso: true));

        $this->asig->reasignarLote([$ids[1], $ids[0]], $this->berta, $this->hoy, 'm', puedeMoverEnProgreso: true, enProgresoIds: [$ids[0]]);
        $this->assertSame([], $this->colaDe($this->ana));
        $this->assertSame(['102', '101'], $this->colaDe($this->berta));
    }

    public function testTarjetaViejaMismaPersonaBloqueadaYPersonaInactiva(): void
    {
        $ids = $this->asignarAAna();
        $this->fallaSinMover('MISMA_PERSONA', fn() => $this->asig->reasignarLote($ids, $this->ana, $this->hoy, 'm'));
        $this->fallaSinMover('PARAMETROS_INVALIDOS', fn() => $this->asig->reasignarLote([], $this->berta, $this->hoy, 'm'));
        $this->fallaSinMover('USUARIO_NO_ENCONTRADO', fn() => $this->asig->reasignarLote($ids, 99999, $this->hoy, 'm'));

        Database::execute("UPDATE #__habitaciones SET cb_bloqueo_tipo = 'mantencion' WHERE id = ?", [$this->hab['103']]);
        $this->fallaSinMover('HABITACION_BLOQUEADA', fn() => $this->asig->reasignarLote($ids, $this->berta, $this->hoy, 'm'));

        Database::execute('UPDATE #__asignaciones SET activa = 0 WHERE id = ?', [$ids[1]]);
        $this->fallaSinMover('ASIGNACION_NO_ENCONTRADA', fn() => $this->asig->reasignarLote([$ids[0], $ids[1]], $this->berta, $this->hoy, 'm'));
    }

    public function testDiaFuturoNoMiraElEstadoDeHoy(): void
    {
        $manana = date('Y-m-d', (int) strtotime("{$this->hoy} +1 day"));
        $ids = $this->asignarAAna(['101', '102'], $manana);
        Database::execute("UPDATE #__habitaciones SET estado = 'aprobada' WHERE id = ?", [$this->hab['101']]);
        $this->asig->reasignarLote($ids, $this->berta, $manana, 'm');
        $this->assertSame(['101', '102'], $this->colaDe($this->berta, $manana));
        $this->assertEstado('101', 'aprobada');
    }

    public function testRuta(): void
    {
        $ids = $this->asignarAAna();
        $tokens = [];
        foreach (['aseo' => ['77777777-7', 'Aseo'], 'supervisora' => ['66666666-6', 'Supervisora']] as $k => [$rut, $rol]) {
            [, $pwd] = TestDatabase::crearUsuario($rut, $k, $rol);
            $tokens[$k] = (new AuthService())->login($rut, $pwd)['token'];
        }
        $opcion = (int) Database::fetchColumn("SELECT id FROM #__listas_opciones WHERE lista = 'reasignar' AND activo = 1");
        if ($opcion === 0) {
            Database::execute("INSERT INTO #__listas_opciones (lista, nombre) VALUES ('reasignar', 'Ausencia o atraso')");
            $opcion = Database::lastInsertId();
        }
        $router = Kernel::construirRouter();
        $pedir = static fn(?string $quien, array $cuerpo): Response => $router->despachar(new Request(
            metodo: 'POST', path: '/api/asignaciones/reasignar-lote', cuerpo: $cuerpo, ruta: [], query: [],
            cookies: $quien === null ? [] : [AuthService::SESSION_COOKIE => $tokens[$quien]], headers: []
        ));
        $bueno = ['asignacion_ids' => $ids, 'usuario_id' => $this->berta, 'fecha' => $this->hoy, 'opcion_id' => $opcion];

        $this->assertSame(401, $pedir(null, $bueno)->status);
        $this->assertSame(403, $pedir('aseo', $bueno)->status);
        $this->assertSame(400, $pedir('supervisora', ['opcion_id' => null] + $bueno)->status, 'motivo obligatorio');
        $this->assertSame(400, $pedir('supervisora', ['asignacion_ids' => []] + $bueno)->status);
        $this->assertSame(409, $pedir('supervisora', ['fecha' => '2020-01-01'] + $bueno)->status, 'día pasado');

        $r = $pedir('supervisora', $bueno);
        $this->assertSame(201, $r->status, $r->cuerpo);
        $this->assertSame(3, json_decode($r->cuerpo, true)['data']['total']);
        $this->assertSame(['101', '102', '103'], $this->colaDe($this->berta));
    }
}
