<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Kernel;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Models\Auditoria;
use Atankalama\Limpieza\Services\AuthService;
use Atankalama\Limpieza\Services\ToallasService;
use Atankalama\Limpieza\Tests\Support\EscenarioCicloLimpieza;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * v7.30: el número de toallas adicionales de la tarjeta dura toda la estadía y vuelve a 0 con la limpieza de salida
 * aprobada, o por la llegada del huésped nuevo (ToallasService::adicionalesVigentes).
 */
final class ToallasTarjetaV730Test extends TestCase
{
    use EscenarioCicloLimpieza;

    private ToallasService $toallas;

    protected function setUp(): void
    {
        $this->prepararEscenario();
        $this->toallas = new ToallasService();
    }

    private function vigentes(string $numero = '101'): int
    {
        return $this->toallas->adicionalesVigentes()[$this->hab[$numero]] ?? 0;
    }

    private function entregar(int $cantidad, string $numero = '101'): void
    {
        $this->toallas->registrarAdicionales($this->hab[$numero], $cantidad, $this->sofia);
        usleep(20_000); // el reloj de Windows avanza a saltos: que la entrega y el cambio de estado no empaten
    }

    private function ocupacion(?int $ocupada, ?string $llegada, string $numero = '101'): void
    {
        Database::execute(
            "UPDATE #__habitaciones SET cb_ocupada = ?, cb_arrival_date = ?, cb_frontdesk_status = 'stayover',
                    cb_ocupacion_sync_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
            [$ocupada, $llegada, $this->hab[$numero]]
        );
    }

    private function dia(int $delta): string
    {
        return date('Y-m-d', (int) strtotime("{$this->hoy} {$delta} day"));
    }

    public function testSumaLasEntregasDeCadaPieza(): void
    {
        $this->assertSame([], $this->toallas->adicionalesVigentes());
        $this->entregar(2);
        $this->entregar(1);
        $this->entregar(5, '102');
        $this->assertSame(3, $this->vigentes());
        $this->assertSame([$this->hab['101'] => 3], $this->toallas->adicionalesVigentes($this->hab['101']));
        $this->assertSame(5, $this->vigentes('102'));
        $this->assertSame(0, $this->vigentes('103'));
    }

    public function testElAseoDiarioNoLasBorra(): void
    {
        $this->ocupacion(1, $this->dia(-2));
        $this->entregar(2);
        $this->chk->marcarLimpiaManual($this->hab['101'], $this->sofia);
        $this->aprobar('101');
        $this->assertSame(2, $this->vigentes());
    }

    public function testLaLimpiezaDeSalidaAprobadaVuelveACero(): void
    {
        $this->ocupacion(0, null);
        $this->entregar(3);
        $this->limpiar('101', $this->ana);
        $this->assertSame(3, $this->vigentes(), 'terminada y sin inspeccionar: quien inspecciona todavía ve el número');
        $this->aprobar('101');
        $this->assertSame(0, $this->vigentes());

        usleep(20_000);
        $this->entregar(1);
        $this->assertSame(1, $this->vigentes(), 'lo entregado después es del huésped nuevo');
    }

    public function testUnRechazoNoLasBorra(): void
    {
        $this->ocupacion(0, null);
        $this->entregar(3);
        $this->limpiar('101', $this->ana);
        $this->aud->emitirVeredicto($this->hab['101'], $this->sofia, Auditoria::VEREDICTO_RECHAZADO, 'Falta limpiar', [
            $this->obligatorios($this->templateDe((int) Database::fetchColumn('SELECT MAX(id) FROM #__ejecuciones_checklist')))[0],
        ]);
        $this->assertSame(3, $this->vigentes());
    }

    public function testElCierreAutomaticoTambienVuelveACero(): void
    {
        $this->ocupacion(0, null);
        $this->entregar(2);
        $this->limpiar('101', $this->ana);
        $this->cierreDeDia();
        $this->assertEstado('101', 'aprobada_automatica');
        $this->assertSame(0, $this->vigentes());
    }

    public function testHuespedNuevoQueEntraAntesDeLaLimpieza(): void
    {
        $this->entregar(2);
        Database::execute("UPDATE #__toallas_adicionales SET created_at = ?", [$this->dia(-3) . 'T18:00:00.000Z']);

        $this->ocupacion(1, $this->hoy);
        $this->assertSame(2, $this->vigentes(), 'el día de la llegada, con la pieza sucia, Aseo todavía las tiene que retirar');

        $this->chk->marcarLimpiaManual($this->hab['101'], $this->sofia);
        $this->aprobar('101');
        $this->assertSame(0, $this->vigentes(), 'aprobada con el huésped nuevo');

        Database::execute("UPDATE #__habitaciones SET estado = 'sucia' WHERE id = ?", [$this->hab['101']]);
        $this->ocupacion(1, $this->dia(-1));
        $this->assertSame(0, $this->vigentes(), 'al día siguiente, aunque vuelva a sucia por el aseo diario');
    }

    public function testViajaEnLasRutasDeLaTarjeta(): void
    {
        $tokens = [];
        foreach (['recepcion' => ['44444444-4', 'Recepción'], 'aseo' => ['77777777-7', 'Aseo'], 'supervisora' => ['66666666-6', 'Supervisora']] as $k => [$rut, $rol]) {
            [$ids[$k], $pwd] = TestDatabase::crearUsuario($rut, $k, $rol);
            $tokens[$k] = (new AuthService())->login($rut, $pwd)['token'];
        }
        $router = Kernel::construirRouter();
        $pedir = static function (string $metodo, string $path, string $quien, array $cuerpo = [], array $query = []) use ($router, $tokens): array {
            $r = $router->despachar(new Request(
                metodo: $metodo, path: $path, cuerpo: $cuerpo, ruta: [], query: $query,
                cookies: [AuthService::SESSION_COOKIE => $tokens[$quien]], headers: []
            ));
            $json = json_decode($r->cuerpo, true);
            self::assertTrue($json['ok'] ?? false, $r->cuerpo);
            return $json['data'];
        };
        $id = $this->hab['101'];
        $this->asig->asignarManual($id, $ids['aseo'], $this->hoy);

        $path = "/api/habitaciones/{$id}/toallas-adicionales";
        $this->assertSame(2, $pedir('POST', $path, 'recepcion', ['cantidad' => 2, 'idempotency_key' => 'k1'])['toallas_adicionales']);
        $this->assertSame(2, $pedir('POST', $path, 'recepcion', ['cantidad' => 2, 'idempotency_key' => 'k1'])['toallas_adicionales'], 'un reintento no suma');

        $lista = array_column($pedir('GET', '/api/habitaciones', 'supervisora')['habitaciones'], 'toallas_adicionales', 'numero');
        $this->assertSame(2, $lista['101']);
        $this->assertSame(0, $lista['102'], 'sin adicionales: 0, no null');

        $this->assertSame(2, $pedir('GET', "/api/usuarios/{$ids['aseo']}/cola", 'aseo', [], ['vista' => 'completa'])['cola'][0]['toallas_adicionales']);
        $this->assertSame(2, $pedir('GET', '/api/home/trabajador', 'aseo')['habitacion_actual']['toallas_adicionales']);

        // v7.30.1: la chapa también viaja al Inicio de quien limpia.
        $this->assertSame('dia', $pedir('GET', '/api/home/trabajador', 'aseo')['habitacion_actual']['chapa']);
        Database::execute("UPDATE #__habitaciones SET es_nochero = 1, nochero_modo = 'dia_noche', nochero_hasta = ? WHERE id = ?", [$this->hoy, $id]);
        $this->assertSame('dia_noche', $pedir('GET', '/api/home/trabajador', 'aseo')['habitacion_actual']['chapa']);
        $this->assertSame(2, $pedir('GET', "/api/habitaciones/{$id}/auditoria", 'supervisora')['habitacion']['toallas_adicionales']);
    }
}
