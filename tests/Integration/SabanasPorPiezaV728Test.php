<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Kernel;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Core\Router;
use Atankalama\Limpieza\Services\AuthService;
use Atankalama\Limpieza\Services\ChecklistException;
use Atankalama\Limpieza\Services\ChecklistService;
use Atankalama\Limpieza\Services\SabanasException;
use Atankalama\Limpieza\Services\SabanasOpcionesService;
use Atankalama\Limpieza\Tests\Support\EscenarioCicloLimpieza;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * v7.28 (pedido del 16/11/2026): sábanas por pieza.
 *  - Catálogo «Cada N días» (parte con 5 y 7) en Ajustes → Checklists y listas → Sábanas, con checklists.editar.
 *  - Opción por pieza hasta una fecha (vencida vuelve a la del hotel) y cambio manual para la próxima limpieza,
 *    con habitaciones.gestionar_sabanas (Supervisora, Recepción, Admin).
 *  - El cambio manual se suma a la limpieza en curso (con aviso), se apaga al terminar o con «Marcar limpia», la
 *    cuenta parte de ese día y, si la supervisora rechaza esa limpieza, la re-limpieza lo vuelve a traer.
 */
final class SabanasPorPiezaV728Test extends TestCase
{
    use EscenarioCicloLimpieza;

    private Router $router;
    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->prepararEscenario();
        foreach ([
            'recepcion' => ['44444444-4', 'Carla', 'Recepción'],
            'supervisora' => ['66666666-6', 'Paula', 'Supervisora'],
            'aseo' => ['77777777-7', 'Dora', 'Aseo'],
            'admin' => ['88888888-8', 'Admina', 'Admin'],
        ] as $clave => [$rut, $nombre, $rol]) {
            [, $pwd] = TestDatabase::crearUsuario($rut, $nombre, $rol);
            $this->tokens[$clave] = (new AuthService())->login($rut, $pwd)['token'];
        }
        $this->router = Kernel::construirRouter();
        // Todas siguen (huésped que se queda), llegaron ayer: con la regla del hotel (4) hoy no toca.
        foreach (['101', '102', '103'] as $numero) {
            $this->sigue($numero, 1);
        }
    }

    /**
     * @param array<string, mixed> $cuerpo
     * @param array<string, string> $query
     */
    private function pedir(string $metodo, string $path, ?string $quien, array $cuerpo = [], array $query = []): Response
    {
        $cookies = $quien === null ? [] : [AuthService::SESSION_COOKIE => $this->tokens[$quien]];
        $_SERVER['REQUEST_URI'] = $path;
        return $this->router->despachar(new Request(
            metodo: $metodo, path: $path, cuerpo: $cuerpo, ruta: [], query: $query, cookies: $cookies, headers: []
        ));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REQUEST_URI']);
    }

    /** @return array<string, mixed> */
    private function datos(Response $r): array
    {
        return json_decode($r->cuerpo, true)['data'];
    }

    /** Huésped que sigue, llegado hace $noches días, con la ocupación leída hoy. */
    private function sigue(string $numero, int $noches): void
    {
        Database::execute(
            "UPDATE #__habitaciones SET cb_frontdesk_status = 'stayover', cb_arrival_date = ?,
                    cb_ocupacion_sync_at = strftime('%Y-%m-%dT%H:%M:%fZ', 'now') WHERE id = ?",
            [$this->hace($noches), $this->hab[$numero]]
        );
    }

    private function hace(int $dias): string
    {
        return date('Y-m-d', strtotime("{$this->hoy} -{$dias} days"));
    }

    /** @return array<string, mixed> la fila de la pieza en /api/habitaciones */
    private function enLista(string $numero): array
    {
        foreach ($this->habs->listar('ambos', null, false, true) as $fila) {
            if ($fila['numero'] === $numero) {
                return $fila;
            }
        }
        $this->fail("La pieza {$numero} no salió en la lista");
    }

    /** @return array<string, mixed> */
    private function filaHab(string $numero): array
    {
        return Database::fetchOne(
            'SELECT sabanas_opcion_id, sabanas_opcion_hasta, sabanas_manual_pendiente, sabanas_manual_el FROM #__habitaciones WHERE id = ?',
            [$this->hab[$numero]]
        ) ?? [];
    }

    private function opcionId(int $dias): int
    {
        return (int) Database::fetchColumn('SELECT id FROM #__sabanas_opciones WHERE cada_n_dias = ?', [$dias]);
    }

    private function itemSabanas(int $templateId): int
    {
        foreach ($this->chk->itemsDelTemplate($templateId) as $it) {
            if ((int) $it['es_cambio_sabanas'] === 1) {
                return (int) $it['id'];
            }
        }
        $this->fail('El checklist no tiene ítem de sábanas');
    }

    /** Marca los obligatorios que muestra hoy el checklist (sin los de sábanas si la limpieza no los lleva). */
    private function marcarVisibles(int $ejecucionId, int $usuario): void
    {
        foreach ($this->chk->estadoEjecucion($ejecucionId)['items'] as $it) {
            if ((int) $it['obligatorio'] === 1 && (int) $it['marcado'] === 0) {
                $this->chk->marcarItem($ejecucionId, (int) $it['id'], true, $usuario);
            }
        }
    }

    public function testElCatalogoParteConCincoYSieteYSeAgregaYDesactiva(): void
    {
        $svc = new SabanasOpcionesService();
        $this->assertSame([5, 7], array_column($svc->listar(), 'cada_n_dias'));
        $this->assertSame('Cada 5 días', $svc->listar()[0]['nombre']);

        $svc->crear(3, $this->sofia);
        $this->assertSame([3, 5, 7], array_column($svc->listar(), 'cada_n_dias'), 'ordenadas por días');

        foreach ([[5, 'OPCION_DUPLICADA'], [0, 'DIAS_INVALIDOS'], [31, 'DIAS_INVALIDOS']] as [$dias, $codigo]) {
            try {
                $svc->crear($dias, $this->sofia);
                $this->fail("{$dias} días debía fallar");
            } catch (SabanasException $e) {
                $this->assertSame($codigo, $e->codigo);
            }
        }

        $svc->cambiarActivo($this->opcionId(5), false, $this->sofia);
        $this->assertSame([3, 7], array_column($svc->listar(), 'cada_n_dias'), 'la desactivada sale del selector');
        $this->assertSame([3, 5, 7], array_column($svc->listar(false), 'cada_n_dias'), 'en Ajustes se sigue viendo');
    }

    public function testLasRutasDelCatalogoPidenSuPermiso(): void
    {
        $this->assertSame(401, $this->pedir('GET', '/api/sabanas/opciones', null)->status);
        $activas = $this->pedir('GET', '/api/sabanas/opciones', 'recepcion');
        $this->assertSame(200, $activas->status, 'las activas las pide la ventana de la tarjeta');
        $this->assertCount(2, $this->datos($activas)['opciones']);

        // sabanas.editar_opciones: Admin y Supervisora (Nicolás, 17/11/2026); Recepción no.
        $this->assertSame(403, $this->pedir('GET', '/api/sabanas/opciones', 'recepcion', [], ['todas' => '1'])->status);
        $this->assertSame(403, $this->pedir('POST', '/api/sabanas/opciones', 'recepcion', ['cada_n_dias' => 3])->status);
        $this->assertSame(200, $this->pedir('GET', '/api/sabanas/opciones', 'supervisora', [], ['todas' => '1'])->status);
        $this->assertSame(201, $this->pedir('POST', '/api/sabanas/opciones', 'supervisora', ['cada_n_dias' => 3])->status);
        $id = $this->opcionId(3);
        $this->assertSame(403, $this->pedir('PUT', "/api/sabanas/opciones/{$id}", 'recepcion', ['activo' => false])->status);
        $this->assertSame(400, $this->pedir('PUT', "/api/sabanas/opciones/{$id}", 'admin', ['activo' => 'no'])->status);
        $this->assertSame(200, $this->pedir('PUT', "/api/sabanas/opciones/{$id}", 'admin', ['activo' => false])->status);
        $todas = $this->datos($this->pedir('GET', '/api/sabanas/opciones', 'admin', [], ['todas' => '1']))['opciones'];
        $this->assertSame([false, true, true], array_column($todas, 'activo'));
    }

    public function testLaOpcionDeLaPiezaCambiaLaCuentaYVenceSola(): void
    {
        $this->sigue('101', 5);
        $id = $this->hab['101'];
        $this->assertFalse($this->enLista('101')['toca_sabanas'], 'con la del hotel (4), a las 5 noches no toca');

        $r = $this->pedir('PUT', "/api/habitaciones/{$id}/sabanas", 'recepcion', ['opcion_id' => $this->opcionId(5), 'hasta' => $this->hoy]);
        $this->assertSame(200, $r->status, $r->cuerpo);
        $d = $this->datos($r);
        $this->assertTrue($d['toca_sabanas'], 'cada 5 días: a las 5 noches toca');
        $this->assertSame(['id' => $this->opcionId(5), 'cada_n_dias' => 5, 'hasta' => $this->hoy], $d['sabanas_opcion']);
        $this->assertTrue($this->enLista('101')['toca_sabanas']);
        $this->assertTrue((new \Atankalama\Limpieza\Services\SabanasService())->llevaCambioSabanas(
            Database::fetchOne('SELECT h.*, ho.sabanas_cada_n_dias, (SELECT cada_n_dias FROM sabanas_opciones WHERE id = h.sabanas_opcion_id) AS sabanas_opcion_n FROM habitaciones h JOIN hoteles ho ON ho.id = h.hotel_id WHERE h.id = ?', [$id]) ?? [],
            $this->hoy
        ), 'la limpieza de hoy también lleva');

        // Al vencer vuelve sola a la del hotel.
        Database::execute('UPDATE #__habitaciones SET sabanas_opcion_hasta = ? WHERE id = ?', [$this->hace(1), $id]);
        $fila = $this->enLista('101');
        $this->assertFalse($fila['toca_sabanas']);
        $this->assertNull($fila['sabanas_opcion']);

        // Volver a la del hotel a mano.
        $this->pedir('PUT', "/api/habitaciones/{$id}/sabanas", 'supervisora', ['opcion_id' => $this->opcionId(7), 'hasta' => $this->hoy]);
        $r = $this->pedir('PUT', "/api/habitaciones/{$id}/sabanas", 'supervisora', ['opcion_id' => null]);
        $this->assertSame(200, $r->status);
        $this->assertSame(['sabanas_opcion_id' => null, 'sabanas_opcion_hasta' => null], array_intersect_key($this->filaHab('101'), ['sabanas_opcion_id' => 1, 'sabanas_opcion_hasta' => 1]));
    }

    public function testLaOpcionValidaFechaOpcionYPermiso(): void
    {
        $id = $this->hab['101'];
        $ruta = "/api/habitaciones/{$id}/sabanas";
        $cinco = $this->opcionId(5);
        $this->assertSame(403, $this->pedir('PUT', $ruta, 'aseo', ['opcion_id' => $cinco, 'hasta' => $this->hoy])->status);
        foreach ([null, '', $this->hace(1), '2026-02-30', date('Y-m-d', strtotime("{$this->hoy} +400 days"))] as $hasta) {
            $r = $this->pedir('PUT', $ruta, 'recepcion', ['opcion_id' => $cinco, 'hasta' => $hasta]);
            $this->assertSame(400, $r->status, 'hasta: ' . var_export($hasta, true));
            $this->assertSame('HASTA_INVALIDO', json_decode($r->cuerpo, true)['error']['codigo']);
        }
        $this->assertSame(400, $this->pedir('PUT', $ruta, 'recepcion', [])->status, 'sin opcion_id');

        // Una opción desactivada no se puede elegir de nuevo… salvo para la pieza que ya la tiene (correr la fecha).
        $this->pedir('PUT', $ruta, 'recepcion', ['opcion_id' => $cinco, 'hasta' => $this->hoy]);
        (new SabanasOpcionesService())->cambiarActivo($cinco, false, $this->sofia);
        $manana = date('Y-m-d', strtotime("{$this->hoy} +1 day"));
        $this->assertSame(200, $this->pedir('PUT', $ruta, 'recepcion', ['opcion_id' => $cinco, 'hasta' => $manana])->status);
        $otra = $this->pedir('PUT', '/api/habitaciones/' . $this->hab['102'] . '/sabanas', 'recepcion', ['opcion_id' => $cinco, 'hasta' => $manana]);
        $this->assertSame('OPCION_INVALIDA', json_decode($otra->cuerpo, true)['error']['codigo']);

        // Un área común no lleva sábanas.
        $area = $this->crearAreaComun();
        $r = $this->pedir('POST', "/api/habitaciones/{$area}/sabanas/manual", 'supervisora');
        $this->assertSame('ES_AREA_COMUN', json_decode($r->cuerpo, true)['error']['codigo']);
        $this->assertSame(404, $this->pedir('POST', '/api/habitaciones/999999/sabanas/manual', 'supervisora')->status);
    }

    public function testCambioManualDeInicioAFin(): void
    {
        $id = $this->hab['101'];
        $r = $this->pedir('POST', "/api/habitaciones/{$id}/sabanas/manual", 'supervisora');
        $this->assertSame(200, $r->status, $r->cuerpo);
        $d = $this->datos($r);
        $this->assertTrue($d['toca_sabanas'], 'la tarjeta muestra «Sábanas hoy»');
        $this->assertTrue($d['sabanas_manual_pendiente']);
        $this->assertFalse($d['sumado_a_limpieza']);
        $this->assertTrue($this->enLista('101')['sabanas_manual_pendiente']);

        // La cola de quien limpia también lo ve.
        $this->asig->asignarManual($id, $this->ana, $this->hoy);
        $cola = $this->asig->colaDelTrabajador($this->ana, $this->hoy);
        $this->assertTrue($cola[0]['toca_sabanas']);

        $e = $this->chk->iniciarEjecucion($id, $this->ana, $this->hoy);
        $this->assertTrue($e->conCambioSabanas, 'la limpieza trae el ítem de sábanas');
        $this->terminar($e->id, $this->ana);
        $fila = $this->filaHab('101');
        $this->assertSame(0, (int) $fila['sabanas_manual_pendiente'], 'se apaga al terminar');
        $this->assertSame($this->hoy, $fila['sabanas_manual_el']);

        // Ficha de la pieza: queda en los movimientos.
        $textos = array_column($this->habs->obtenerMovimientos($id), 'mensaje');
        $this->assertContains('Agregó un cambio de sábanas para la próxima limpieza', $textos);
    }

    public function testLaCuentaParteDelUltimoCambioManual(): void
    {
        // Llegó hace 6 noches (con 4, no toca); el cambio manual fue hace 4: desde ahí, toca.
        $this->sigue('101', 6);
        $this->assertFalse($this->enLista('101')['toca_sabanas']);
        Database::execute('UPDATE #__habitaciones SET sabanas_manual_el = ? WHERE id = ?', [$this->hace(4), $this->hab['101']]);
        $fila = $this->enLista('101');
        $this->assertTrue($fila['toca_sabanas']);
        $this->assertSame(6, $fila['noches_estadia'], 'las noches de estadía siguen contando desde la llegada');

        // Un cambio manual de antes de la llegada (otro huésped) no cuenta.
        Database::execute('UPDATE #__habitaciones SET sabanas_manual_el = ? WHERE id = ?', [$this->hace(10), $this->hab['101']]);
        $this->assertFalse($this->enLista('101')['toca_sabanas']);
    }

    public function testSeSumaALaLimpiezaEnCursoYAvisaAQuienLimpia(): void
    {
        $id = $this->hab['101'];
        $this->asig->asignarManual($id, $this->ana, $this->hoy);
        $e = $this->chk->iniciarEjecucion($id, $this->ana, $this->hoy);
        $this->assertFalse($e->conCambioSabanas, 'sigue sin tocar: la limpieza parte sin sábanas');
        $this->marcarVisibles($e->id, $this->ana);

        $r = $this->pedir('POST', "/api/habitaciones/{$id}/sabanas/manual", 'recepcion');
        $d = $this->datos($r);
        $this->assertTrue($d['sumado_a_limpieza']);
        $this->assertSame('Ana', $d['avisado_a']);
        $this->assertSame(1, (int) Database::fetchColumn('SELECT con_cambio_sabanas FROM #__ejecuciones_checklist WHERE id = ?', [$e->id]));
        $aviso = Database::fetchOne("SELECT titulo, url FROM #__notificaciones WHERE usuario_id = ? AND tipo = 'sabanas_manual'", [$this->ana]);
        $this->assertNotNull($aviso, 'a quien limpia le llega el aviso');
        $this->assertStringContainsString('101', (string) $aviso['titulo']);

        // No se puede quitar: el ítem ya está en el checklist de quien limpia.
        $q = $this->pedir('DELETE', "/api/habitaciones/{$id}/sabanas/manual", 'recepcion');
        $this->assertSame(409, $q->status);
        $this->assertSame('SABANAS_EN_LIMPIEZA', json_decode($q->cuerpo, true)['error']['codigo']);

        // Sin marcar las sábanas no puede terminar.
        try {
            $this->chk->completar($e->id, $this->ana);
            $this->fail('debía exigir el ítem de sábanas');
        } catch (ChecklistException $ex) {
            $this->assertSame('CHECKLIST_INCOMPLETO', $ex->codigo);
        }
        $this->chk->marcarItem($e->id, $this->itemSabanas($e->templateId), true, $this->ana);
        $this->chk->completar($e->id, $this->ana);
        $this->assertSame(0, (int) $this->filaHab('101')['sabanas_manual_pendiente']);
    }

    /**
     * v7.28.1 (revisión del 18/11): la carrera que solo frena el chequeo de DENTRO de la transacción de completar().
     * En el test de arriba el cambio se suma antes de llamar a completar(), así que lo frena el primer chequeo. Aquí
     * la limpieza se lee sin sábanas (como al empezar completar()) y el cambio llega después.
     */
    public function testElCambioSumadoJustoAntesDeCerrarSeExigeDentroDeLaTransaccion(): void
    {
        $id = $this->hab['101'];
        $this->asig->asignarManual($id, $this->ana, $this->hoy);
        $e = $this->chk->iniciarEjecucion($id, $this->ana, $this->hoy);
        $this->marcarVisibles($e->id, $this->ana);
        $antes = $this->chk->obtenerEjecucion($e->id);
        $this->assertNotNull($antes);
        $this->assertFalse($antes->conCambioSabanas, 'la limpieza parte sin sábanas');
        $this->assertTrue($this->datos($this->pedir('POST', "/api/habitaciones/{$id}/sabanas/manual", 'recepcion'))['sumado_a_limpieza']);

        $exigir = new \ReflectionMethod(ChecklistService::class, 'exigirSabanasSumadas');
        try {
            $exigir->invoke($this->chk, $e->id, $antes);
            $this->fail('debía exigir el ítem de sábanas que se sumó');
        } catch (ChecklistException $ex) {
            $this->assertSame('CHECKLIST_INCOMPLETO', $ex->codigo);
            $this->assertStringContainsString('Se agregó un cambio de sábanas', $ex->getMessage());
        }

        // Con el ítem marcado deja pasar, y la limpieza se cierra dando el cambio por hecho.
        $this->chk->marcarItem($e->id, $this->itemSabanas($e->templateId), true, $this->ana);
        $exigir->invoke($this->chk, $e->id, $antes);
        $this->chk->completar($e->id, $this->ana);
        $this->assertSame(0, (int) $this->filaHab('101')['sabanas_manual_pendiente']);
    }

    public function testElRechazoVuelveATraerLasSabanasEnLaRelimpieza(): void
    {
        $id = $this->hab['101'];
        $this->pedir('POST', "/api/habitaciones/{$id}/sabanas/manual", 'supervisora');
        $e1 = $this->limpiar('101', $this->ana);
        $this->assertSame(0, (int) $this->filaHab('101')['sabanas_manual_pendiente']);

        $items = array_slice($this->obligatorios($this->templateDe($e1)), 0, 2);
        $this->aud->emitirVeredicto($id, $this->sofia, 'rechazado', 'Rehacer.', $items);
        $this->assertSame(1, (int) $this->filaHab('101')['sabanas_manual_pendiente'], 'vuelve a quedar pendiente');

        $this->asig->reasignar($id, $this->berta, $this->hoy, 're-limpieza');
        $e2 = $this->chk->iniciarEjecucion($id, $this->berta, $this->hoy);
        $this->assertTrue($e2->conCambioSabanas, 'la re-limpieza trae las sábanas (y sus créditos)');

        // Un rechazo de una limpieza sin cambio manual no inventa uno.
        $this->asig->asignarManual($this->hab['102'], $this->ana, $this->hoy);
        $e3 = $this->chk->iniciarEjecucion($this->hab['102'], $this->ana, $this->hoy)->id;
        $this->marcarVisibles($e3, $this->ana);
        $this->chk->completar($e3, $this->ana);
        $this->aud->emitirVeredicto($this->hab['102'], $this->sofia, 'rechazado', 'Rehacer.', array_slice($this->obligatoriosVisibles($e3), 0, 1));
        $this->assertSame(0, (int) $this->filaHab('102')['sabanas_manual_pendiente']);
    }

    public function testMarcarLimpiaLoDaPorHechoYQuitarLoBorra(): void
    {
        $id = $this->hab['101'];
        $this->pedir('POST', "/api/habitaciones/{$id}/sabanas/manual", 'supervisora');
        $this->chk->marcarLimpiaManual($id, $this->sofia);
        $fila = $this->filaHab('101');
        $this->assertSame(0, (int) $fila['sabanas_manual_pendiente']);
        $this->assertSame($this->hoy, $fila['sabanas_manual_el']);

        $id2 = $this->hab['102'];
        $this->pedir('POST', "/api/habitaciones/{$id2}/sabanas/manual", 'recepcion');
        $r = $this->pedir('DELETE', "/api/habitaciones/{$id2}/sabanas/manual", 'recepcion');
        $this->assertSame(200, $r->status);
        $this->assertFalse($this->datos($r)['sabanas_manual_pendiente']);
        $this->assertNull($this->filaHab('102')['sabanas_manual_el'], 'quitar no cuenta como cambio hecho');
        $this->assertSame(403, $this->pedir('POST', "/api/habitaciones/{$id2}/sabanas/manual", 'aseo')->status);
    }

    public function testPantallas(): void
    {
        $hab = $this->pedir('GET', '/habitaciones', 'recepcion');
        $this->assertSame(200, $hab->status);
        $this->assertStringContainsString('abrirSabanas(modalAccionesEstado.hab)', $hab->cuerpo);
        $this->assertMatchesRegularExpression('/habitacionesApp\([^)]*, true\)"/', $hab->cuerpo, 'Recepción gestiona las sábanas');

        $ajustes = $this->pedir('GET', '/ajustes/checklists', 'admin');
        $this->assertSame(200, $ajustes->status);
        $this->assertStringContainsString("x-if=\"pestana === 'sabanas'\"", $ajustes->cuerpo);
        $this->assertStringContainsString('sabanasOpcionesApp()', $ajustes->cuerpo);
        // La Supervisora entra solo a Tareas (ver) y Sábanas, sin el editor de checklists.
        $sup = $this->pedir('GET', '/ajustes/checklists', 'supervisora');
        $this->assertSame(200, $sup->status);
        $this->assertStringContainsString('ajustesChecklistsPestanas(false, false, true, true)', $sup->cuerpo);
        $this->assertSame(302, $this->pedir('GET', '/ajustes/checklists', 'recepcion')->status);
    }

    /** @return list<int> */
    private function obligatoriosVisibles(int $ejecucionId): array
    {
        $ids = [];
        foreach ($this->chk->estadoEjecucion($ejecucionId)['items'] as $it) {
            if ((int) $it['obligatorio'] === 1) {
                $ids[] = (int) $it['id'];
            }
        }
        return $ids;
    }

    private function crearAreaComun(): int
    {
        $hab = Database::fetchOne('SELECT hotel_id, tipo_habitacion_id FROM #__habitaciones WHERE id = ?', [$this->hab['101']]) ?? [];
        Database::execute(
            "INSERT INTO #__habitaciones (hotel_id, numero, tipo_habitacion_id, estado, es_espacio_comun) VALUES (?, 'Lobby', ?, 'sucia', 1)",
            [(int) $hab['hotel_id'], (int) $hab['tipo_habitacion_id']]
        );
        return Database::lastInsertId();
    }
}
