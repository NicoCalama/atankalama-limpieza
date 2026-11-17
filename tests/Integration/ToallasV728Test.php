<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Kernel;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Core\Router;
use Atankalama\Limpieza\Services\AuditoriaException;
use Atankalama\Limpieza\Services\AuthService;
use Atankalama\Limpieza\Services\ToallasException;
use Atankalama\Limpieza\Services\ToallasService;
use Atankalama\Limpieza\Tests\Support\EscenarioCicloLimpieza;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * v7.28 conteo de toallas (pedido del 16/11/2026): las adicionales que entrega Recepción desde el menú de la tarjeta
 * (toallas_adicionales) y las que la supervisora recupera al inspeccionar (auditorias.toallas_recuperadas). Las de
 * la pre-entrega están en RevisionEntregaControllerTest.
 */
final class ToallasV728Test extends TestCase
{
    use EscenarioCicloLimpieza;

    private Router $router;
    /** @var array<string, string> */
    private array $tokens = [];
    private int $recepcion;
    private int $paula;
    private ToallasService $toallas;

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
            if ($clave === 'supervisora') {
                $this->paula = $id;
            }
            $this->tokens[$clave] = (new AuthService())->login($rut, $pwd)['token'];
        }
        $this->router = Kernel::construirRouter();
        $this->toallas = new ToallasService();
    }

    /** @param array<string, mixed> $cuerpo */
    private function pedir(string $metodo, string $path, ?string $quien, array $cuerpo = []): Response
    {
        $cookies = $quien === null ? [] : [AuthService::SESSION_COOKIE => $this->tokens[$quien]];
        return $this->router->despachar(new Request(
            metodo: $metodo, path: $path, cuerpo: $cuerpo, ruta: [], query: [], cookies: $cookies, headers: []
        ));
    }

    private function codigo(Response $r): ?string
    {
        return json_decode($r->cuerpo, true)['error']['codigo'] ?? null;
    }

    // ── Toallas adicionales (Recepción) ──────────────────────────────────────────

    public function testRecepcionRegistraAdicionalesPorLaRuta(): void
    {
        $path = "/api/habitaciones/{$this->hab['101']}/toallas-adicionales";
        $this->assertSame(401, $this->pedir('POST', $path, null, ['cantidad' => 2])->status);
        foreach (['aseo', 'supervisora'] as $quien) {
            $r = $this->pedir('POST', $path, $quien, ['cantidad' => 2]);
            $this->assertSame(403, $r->status, $quien);
            $this->assertSame('PERMISO_INSUFICIENTE', $this->codigo($r));
        }

        $this->assertSame('CANTIDAD_REQUERIDA', $this->codigo($this->pedir('POST', $path, 'recepcion', [])));
        $ok = $this->pedir('POST', $path, 'recepcion', ['cantidad' => 2, 'idempotency_key' => 'k-ad-1']);
        $this->assertSame(201, $ok->status, $ok->cuerpo);
        $registro = json_decode($ok->cuerpo, true)['data']['registro'];
        $this->assertSame(2, $registro['cantidad']);
        $this->assertSame('Carla', $registro['usuario_nombre']);

        $otraVez = $this->pedir('POST', $path, 'recepcion', ['cantidad' => 2, 'idempotency_key' => 'k-ad-1']);
        $this->assertSame(200, $otraVez->status, 'reintento: no duplica');
        $this->assertTrue(json_decode($otraVez->cuerpo, true)['data']['repetida']);
        $this->assertSame(1, (int) Database::fetchColumn('SELECT COUNT(*) FROM #__toallas_adicionales'));
        $this->assertSame(1, (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM #__audit_log WHERE accion = 'habitacion.toallas_adicionales' AND entidad_id = ?",
            [$this->hab['101']]
        ));
    }

    public function testAdicionalesValidanCantidadPiezaYClave(): void
    {
        foreach ([0, 51, -3] as $mala) {
            try {
                $this->toallas->registrarAdicionales($this->hab['101'], $mala, $this->recepcion);
                $this->fail("cantidad {$mala} debió rechazarse");
            } catch (ToallasException $e) {
                $this->assertSame('CANTIDAD_INVALIDA', $e->codigo);
            }
        }
        try {
            $this->toallas->registrarAdicionales(99999, 2, $this->recepcion);
            $this->fail('pieza inexistente');
        } catch (ToallasException $e) {
            $this->assertSame(404, $e->httpStatus);
        }
        Database::execute('UPDATE #__habitaciones SET es_espacio_comun = 1 WHERE id = ?', [$this->hab['103']]);
        try {
            $this->toallas->registrarAdicionales($this->hab['103'], 2, $this->recepcion);
            $this->fail('área común');
        } catch (ToallasException $e) {
            $this->assertSame('ES_AREA_COMUN', $e->codigo);
        }

        // La misma clave con otra cantidad u otra pieza no es un reintento: se guarda como registro nuevo.
        $this->toallas->registrarAdicionales($this->hab['101'], 2, $this->recepcion, 'k-x');
        $otra = $this->toallas->registrarAdicionales($this->hab['101'], 3, $this->recepcion, 'k-x');
        $this->assertFalse($otra['repetida']);
        $otraPieza = $this->toallas->registrarAdicionales($this->hab['102'], 2, $this->recepcion, 'k-x');
        $this->assertFalse($otraPieza['repetida']);
        $this->assertSame(3, (int) Database::fetchColumn('SELECT COUNT(*) FROM #__toallas_adicionales'));
    }

    // ── Toallas recuperadas (supervisora) ────────────────────────────────────────

    public function testLaSupervisoraAnotaLasRecuperadasAlInspeccionar(): void
    {
        $this->limpiar('101', $this->ana);
        $r = $this->pedir('POST', "/api/auditoria/{$this->hab['101']}", 'supervisora', ['veredicto' => 'aprobado', 'toallas_recuperadas' => 3]);
        $this->assertSame(201, $r->status, $r->cuerpo);
        $this->assertSame(3, json_decode($r->cuerpo, true)['data']['auditoria']['toallas_recuperadas']);

        // Sin el campo: sin dato.
        $this->limpiar('102', $this->ana);
        $r = $this->pedir('POST', "/api/auditoria/{$this->hab['102']}", 'supervisora', ['veredicto' => 'aprobado']);
        $this->assertSame(201, $r->status, $r->cuerpo);
        $this->assertNull(json_decode($r->cuerpo, true)['data']['auditoria']['toallas_recuperadas']);
    }

    public function testRecepcionInspeccionaPeroNoAnotaRecuperadas(): void
    {
        $this->limpiar('101', $this->ana);
        $r = $this->pedir('POST', "/api/auditoria/{$this->hab['101']}", 'recepcion', ['veredicto' => 'aprobado', 'toallas_recuperadas' => 2]);
        $this->assertSame(403, $r->status);
        $this->assertSame('PERMISO_INSUFICIENTE', $this->codigo($r));
        $this->assertSame('completada_pendiente_auditoria', Database::fetchColumn('SELECT estado FROM #__habitaciones WHERE id = ?', [$this->hab['101']]));

        $r = $this->pedir('POST', "/api/auditoria/{$this->hab['101']}", 'recepcion', ['veredicto' => 'aprobado']);
        $this->assertSame(201, $r->status, 'sin el campo, Recepción inspecciona como siempre');
    }

    public function testRecuperadasEnRechazoYDondeNoAplican(): void
    {
        $this->limpiar('101', $this->ana);
        $ejec = (int) Database::fetchColumn('SELECT id FROM #__ejecuciones_checklist WHERE habitacion_id = ? ORDER BY id DESC LIMIT 1', [$this->hab['101']]);
        $item = (int) Database::fetchColumn('SELECT item_id FROM #__ejecuciones_items WHERE ejecucion_id = ? LIMIT 1', [$ejec]);
        $rechazo = $this->aud->emitirVeredicto($this->hab['101'], $this->paula, 'rechazado', 'Baño', [$item], null, 4);
        $this->assertSame(4, $rechazo->toallasRecuperadas, 'el rechazo también las lleva');

        $this->limpiar('102', $this->ana);
        foreach ([
            ['sin_inspeccion', 2, 'TOALLAS_NO_APLICA'],
            ['aprobado', 51, 'TOALLAS_INVALIDAS'],
            ['aprobado', -1, 'TOALLAS_INVALIDAS'],
        ] as [$veredicto, $n, $codigo]) {
            try {
                $this->aud->emitirVeredicto($this->hab['102'], $this->paula, $veredicto, 'Huésped en la pieza', [], null, $n);
                $this->fail("{$veredicto} con {$n} toallas debió rechazarse");
            } catch (AuditoriaException $e) {
                $this->assertSame($codigo, $e->codigo, "{$veredicto} {$n}");
            }
        }
        $this->assertSame('completada_pendiente_auditoria', Database::fetchColumn('SELECT estado FROM #__habitaciones WHERE id = ?', [$this->hab['102']]), 'nada se guardó');

        Database::execute('UPDATE #__habitaciones SET es_espacio_comun = 1 WHERE id = ?', [$this->hab['102']]);
        try {
            $this->aud->emitirVeredicto($this->hab['102'], $this->paula, 'aprobado', null, [], null, 1);
            $this->fail('un área común no lleva toallas');
        } catch (AuditoriaException $e) {
            $this->assertSame('TOALLAS_NO_APLICA', $e->codigo);
        }
    }

    public function testElCierreDeDiaNoLlevaToallas(): void
    {
        $this->limpiar('101', $this->ana);
        $this->cierreDeDia();
        $this->assertNull(Database::fetchColumn('SELECT toallas_recuperadas FROM #__auditorias WHERE habitacion_id = ?', [$this->hab['101']]));
    }
}
