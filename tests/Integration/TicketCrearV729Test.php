<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Controllers\TicketsController;
use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Kernel;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Models\Ticket;
use Atankalama\Limpieza\Models\Usuario;
use Atankalama\Limpieza\Services\AuthService;
use Atankalama\Limpieza\Services\ListasOpcionesService;
use Atankalama\Limpieza\Services\NovedadesSyncService;
use Atankalama\Limpieza\Services\TicketException;
use Atankalama\Limpieza\Services\TicketService;
use Atankalama\Limpieza\Support\SemillaClasificacion;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * v7.29 bloque C: reportar un problema por pasos. El GET de piezas y áreas para reportar, la validación del
 * lugar en una sola puerta (pantalla y copilot), el título de lo grande a lo chico, la idempotencia antes de
 * validar, el arreglo del reintento que duplicaba la novedad, la fila completa del detalle (dec. 32) y que un
 * responsable no reabra por la API (dec. 33). Datos sintéticos.
 */
final class TicketCrearV729Test extends TestCase
{
    private int $hotelA;
    private int $hotelB;
    private int $pieza101;
    private int $pieza9;
    private int $pieza10;
    private int $piscina;
    private int $prueba;
    private int $piezaInactiva;
    private int $areaArchivada;
    private int $piezaB;
    private int $ana;
    private int $admin;

    protected function setUp(): void
    {
        TestDatabase::recrear();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('hotel_a', 'Hotel A')");
        $this->hotelA = Database::lastInsertId();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('hotel_b', 'Hotel B')");
        $this->hotelB = Database::lastInsertId();
        Database::execute("INSERT INTO tipos_habitacion (nombre) VALUES ('Doble')");
        $habitacion = function (int $hotel, string $numero, int $area = 0, int $prueba = 0, int $activa = 1): int {
            Database::execute(
                "INSERT INTO habitaciones (hotel_id, numero, tipo_habitacion_id, estado, es_espacio_comun, es_prueba, activa) VALUES (?, ?, 1, 'sucia', ?, ?, ?)",
                [$hotel, $numero, $area, $prueba, $activa]
            );
            return Database::lastInsertId();
        };
        $this->pieza101 = $habitacion($this->hotelA, '101');
        $this->pieza10 = $habitacion($this->hotelA, '10');
        $this->pieza9 = $habitacion($this->hotelA, '9');
        $this->piscina = $habitacion($this->hotelA, 'Piscina', 1);
        $this->prueba = $habitacion($this->hotelA, 'PRUEBA', 0, 1);
        $this->piezaInactiva = $habitacion($this->hotelA, '102', 0, 0, 0);
        $this->areaArchivada = $habitacion($this->hotelA, 'Bodega vieja', 1, 0, 0);
        $this->piezaB = $habitacion($this->hotelB, '201');
        TestDatabase::sembrarClasificacion();
        [$this->ana] = TestDatabase::crearUsuario('11111111-1', 'Ana Aseo', 'Aseo');
        [$this->admin] = TestDatabase::crearUsuario('22222222-2', 'Admin Prueba', 'Admin');
    }

    protected function tearDown(): void
    {
        unset($_FILES['fotos']);
    }

    // ── Apoyo ────────────────────────────────────────────────────────────────

    /** @param list<string> $permisos */
    private function usuario(int $id, array $permisos): Usuario
    {
        return new Usuario(
            id: $id, rut: '11111111-1', nombre: 'Prueba', email: null, activo: true, requiereCambioPwd: false,
            hotelDefault: null, temaPreferido: 'claro', permisos: $permisos, roles: [],
        );
    }

    /**
     * @param array<string, mixed> $cuerpo
     * @param list<string> $permisos
     */
    private function req(array $cuerpo, ?int $usuarioId = null, array $permisos = ['tickets.crear', 'tickets.ver_propios'], array $ruta = []): Request
    {
        $r = new Request(metodo: 'POST', path: '/api/tickets', cuerpo: $cuerpo, ruta: $ruta, query: [], cookies: [], headers: []);
        $r->usuario = $this->usuario($usuarioId ?? $this->ana, $permisos);
        return $r;
    }

    /** @param array<string, mixed> $cuerpo */
    private function crear(array $cuerpo, ?int $usuarioId = null, ?TicketsController $ctrl = null): Response
    {
        return ($ctrl ?? new TicketsController(deferir: static function (callable $fn): void {
        }))->crear($this->req($cuerpo + ['formulario' => 'v729'], $usuarioId));
    }

    /** @return array<string, mixed> */
    private function json(Response $r): array
    {
        return json_decode($r->cuerpo, true);
    }

    private function codigo(Response $r): ?string
    {
        return $this->json($r)['error']['codigo'] ?? null;
    }

    private function ticketsCreados(): int
    {
        return (int) Database::fetchColumn('SELECT COUNT(*) FROM tickets');
    }

    private function nodo(int $hotel, string ...$ruta): int
    {
        return TestDatabase::nodoId($hotel, ...$ruta);
    }

    // ── GET /api/tickets/para-reportar ───────────────────────────────────────

    public function testElGetVaAntesQueIdYPideTicketsCrear(): void
    {
        $router = Kernel::construirRouter();
        Database::execute("INSERT INTO roles (nombre, descripcion, es_sistema) VALUES ('Sin tickets', 'x', 0)");
        [, $pwd] = TestDatabase::crearUsuario('33333333-3', 'Sin Permiso', 'Sin tickets');
        $sinPermiso = (new AuthService())->login('33333333-3', $pwd)['token'];
        $conPermiso = (new AuthService())->login('11111111-1', 'Abc12345')['token'];
        $pedir = fn(string $token): Response => $router->despachar(new Request(
            metodo: 'GET', path: '/api/tickets/para-reportar', cuerpo: [], ruta: [], query: [],
            cookies: [AuthService::SESSION_COOKIE => $token], headers: []
        ));
        $ok = $pedir($conPermiso);
        $this->assertSame(200, $ok->status, 'no la captura /api/tickets/{id}');
        $datos = $this->json($ok)['data'];
        $this->assertSame(['hoteles', 'piezas', 'areas'], array_keys($datos));
        $this->assertNotContains($this->prueba, array_column($datos['piezas'], 'id'), 'Aseo no tiene habitaciones.ver_prueba');
        $this->assertSame(403, $pedir($sinPermiso)->status);

        $admin = (new AuthService())->login('22222222-2', 'Abc12345')['token'];
        $this->assertContains($this->prueba, array_column($this->json($pedir($admin))['data']['piezas'], 'id'), 'con el permiso, sí');
    }

    public function testParaReportarTraeSoloLoDisponibleYNadaDelHuesped(): void
    {
        Database::execute("INSERT INTO hoteles (codigo, nombre, activo) VALUES ('hotel_c', 'Hotel C', 0)");
        $hotelC = Database::lastInsertId();
        Database::execute("INSERT INTO habitaciones (hotel_id, numero, tipo_habitacion_id, estado) VALUES (?, '301', 1, 'sucia')", [$hotelC]);

        $datos = (new TicketService())->paraReportar(false);
        $this->assertSame(['hoteles', 'piezas', 'areas'], array_keys($datos));
        $this->assertSame([['id' => $this->hotelA, 'nombre' => 'Hotel A'], ['id' => $this->hotelB, 'nombre' => 'Hotel B']], $datos['hoteles']);
        $this->assertSame([
            ['id' => $this->pieza9, 'hotel_id' => $this->hotelA, 'numero' => '9'],
            ['id' => $this->pieza10, 'hotel_id' => $this->hotelA, 'numero' => '10'],
            ['id' => $this->pieza101, 'hotel_id' => $this->hotelA, 'numero' => '101'],
            ['id' => $this->piezaB, 'hotel_id' => $this->hotelB, 'numero' => '201'],
        ], $datos['piezas'], 'orden natural, sin la inactiva, sin la PRUEBA y sin el hotel inactivo');
        $this->assertSame([['id' => $this->piscina, 'hotel_id' => $this->hotelA, 'nombre' => 'Piscina']], $datos['areas'], 'sin el área archivada');

        $conPrueba = (new TicketService())->paraReportar(true);
        $this->assertContains($this->prueba, array_column($conPrueba['piezas'], 'id'), 'la PRUEBA solo con habitaciones.ver_prueba');
    }

    // ── Crear: lo que funciona ───────────────────────────────────────────────

    public function testElTituloDiceDondeFueDeLoGrandeALoChico(): void
    {
        $fuga = $this->nodo($this->hotelA, 'Pieza', 'Inodoro', 'Fuga de agua');
        $r = $this->crear(['hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $fuga]);
        $this->assertSame(201, $r->status, $r->cuerpo);
        $ticket = $this->json($r)['data']['ticket'];
        $this->assertSame('Hotel A · Pieza 101 · Inodoro · Fuga de agua', $ticket['titulo']);
        $this->assertSame($ticket['titulo'], $ticket['descripcion'], 'sin comentario, la descripción es el título');
        $this->assertSame($fuga, (int) Database::fetchColumn('SELECT tipo_id FROM tickets WHERE id = ?', [$ticket['id']]), 'el último nivel elegido');

        $conComentario = $this->json($this->crear([
            'hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $fuga, 'comentario' => 'Gotea toda la noche',
        ]))['data']['ticket'];
        $this->assertSame('Gotea toda la noche', $conComentario['descripcion']);

        $soloDonde = $this->json($this->crear([
            'hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $this->nodo($this->hotelA, 'Pieza', 'Otro'),
        ]))['data']['ticket'];
        $this->assertSame('Hotel A · Pieza 101 · Otro', $soloDonde['titulo'], 'sin qué pasó, termina en el dónde');

        $area = $this->json($this->crear([
            'hotel_id' => $this->hotelA, 'habitacion_id' => $this->piscina, 'tipo_id' => $this->nodo($this->hotelA, 'Áreas comunes', 'Luz o enchufe'),
        ]))['data']['ticket'];
        $this->assertSame('Hotel A · Piscina · Luz o enchufe', $area['titulo'], '«Áreas comunes» no se escribe');

        $recepcion = $this->json($this->crear([
            'hotel_id' => $this->hotelB, 'tipo_id' => $this->nodo($this->hotelB, 'Recepción', 'Puerta o cerradura'),
        ]))['data']['ticket'];
        $this->assertSame('Hotel B · Recepción · Puerta o cerradura', $recepcion['titulo']);
        $this->assertNull($recepcion['habitacion_id']);

        // Renombrar «Pieza» en Ajustes cambia los títulos que vienen (no los guardados).
        (new ListasOpcionesService())->actualizar('ticket_tipo', $this->nodo($this->hotelA, 'Pieza'), ['nombre' => 'Habitación'], $this->admin);
        $renombrada = $this->json($this->crear(['hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza9, 'tipo_id' => $fuga]))['data']['ticket'];
        $this->assertSame('Hotel A · Habitación 9 · Inodoro · Fuga de agua', $renombrada['titulo']);
    }

    // ── Crear: errores sin INSERT ────────────────────────────────────────────

    public function testLosErroresNoCreanNada(): void
    {
        $fuga = $this->nodo($this->hotelA, 'Pieza', 'Inodoro', 'Fuga de agua');
        $luzArea = $this->nodo($this->hotelA, 'Áreas comunes', 'Luz o enchufe');
        $puertaRecepcion = $this->nodo($this->hotelA, 'Recepción', 'Puerta o cerradura');
        $antes = $this->ticketsCreados();

        $sinMarca = (new TicketsController(deferir: static function (callable $fn): void {
        }))->crear($this->req(['hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $fuga]));
        $this->assertSame([409, 'FORMULARIO_DESACTUALIZADO'], [$sinMarca->status, $this->codigo($sinMarca)]);
        $this->assertStringContainsString('Recarga la página', $this->json($sinMarca)['error']['mensaje']);

        $casos = [
            'sin tipo' => [['hotel_id' => $this->hotelA], 400, 'OPCION_REQUERIDA'],
            'nodo de otro hotel' => [['hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $this->nodo($this->hotelB, 'Pieza', 'Inodoro', 'Fuga de agua')], 400, 'OPCION_INVALIDA'],
            'solo el lugar' => [['hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $this->nodo($this->hotelA, 'Pieza')], 400, 'NIVEL_INCOMPLETO'],
            'pieza sin número' => [['hotel_id' => $this->hotelA, 'tipo_id' => $fuga], 400, 'PIEZA_REQUERIDA'],
            'área sin área' => [['hotel_id' => $this->hotelA, 'tipo_id' => $luzArea], 400, 'AREA_REQUERIDA'],
            'Pieza con un área' => [['hotel_id' => $this->hotelA, 'habitacion_id' => $this->piscina, 'tipo_id' => $fuga], 404, 'LUGAR_INVALIDO'],
            'Áreas comunes con una pieza' => [['hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $luzArea], 404, 'LUGAR_INVALIDO'],
            'Recepción con habitación' => [['hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $puertaRecepcion], 404, 'LUGAR_INVALIDO'],
            'pieza de otro hotel' => [['hotel_id' => $this->hotelA, 'habitacion_id' => $this->piezaB, 'tipo_id' => $fuga], 404, 'LUGAR_INVALIDO'],
            'pieza inactiva' => [['hotel_id' => $this->hotelA, 'habitacion_id' => $this->piezaInactiva, 'tipo_id' => $fuga], 404, 'LUGAR_INVALIDO'],
            'área archivada' => [['hotel_id' => $this->hotelA, 'habitacion_id' => $this->areaArchivada, 'tipo_id' => $luzArea], 404, 'LUGAR_INVALIDO'],
            'PRUEBA sin permiso' => [['hotel_id' => $this->hotelA, 'habitacion_id' => $this->prueba, 'tipo_id' => $fuga], 404, 'LUGAR_INVALIDO'],
            'hotel inexistente' => [['hotel_id' => 999, 'tipo_id' => $puertaRecepcion], 404, 'LUGAR_INVALIDO'],
            'habitación inexistente' => [['hotel_id' => $this->hotelA, 'habitacion_id' => 99999, 'tipo_id' => $fuga], 404, 'LUGAR_INVALIDO'],
        ];
        foreach ($casos as $caso => [$cuerpo, $http, $codigo]) {
            $r = $this->crear($cuerpo);
            $this->assertSame([$http, $codigo], [$r->status, $this->codigo($r)], $caso);
        }

        // Apagados: el nodo, un ancestro y «Clasificación anterior».
        $listas = new ListasOpcionesService();
        $tapado = $this->nodo($this->hotelA, 'Pieza', 'Inodoro', 'Tapado');
        $listas->actualizar('ticket_tipo', $tapado, ['activo' => false], $this->admin);
        $this->assertSame('OPCION_INVALIDA', $this->codigo($this->crear(['hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $tapado])));
        $listas->actualizar('ticket_tipo', $this->nodo($this->hotelA, 'Pieza', 'Cama'), ['activo' => false], $this->admin);
        $this->assertSame('OPCION_INVALIDA', $this->codigo($this->crear([
            'hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $this->nodo($this->hotelA, 'Pieza', 'Cama', 'Rota o suelta'),
        ])), 'un ancestro apagado');
        Database::execute("INSERT INTO listas_opciones (lista, nombre, orden) VALUES ('ticket_tipo', 'Opción vieja', 1)");
        $vieja = Database::lastInsertId();
        foreach (SemillaClasificacion::sentenciasAnterior() as $sql) {
            Database::execute($sql);
        }
        $this->assertSame('OPCION_INVALIDA', $this->codigo($this->crear(['hotel_id' => $this->hotelA, 'tipo_id' => $vieja])));
        Database::execute('UPDATE hoteles SET activo = 0 WHERE id = ?', [$this->hotelB]);
        $this->assertSame('LUGAR_INVALIDO', $this->codigo($this->crear([
            'hotel_id' => $this->hotelB, 'tipo_id' => $this->nodo($this->hotelB, 'Recepción', 'Puerta o cerradura'),
        ])), 'hotel inactivo');

        $this->assertSame($antes, $this->ticketsCreados(), 'ningún error inserta');

        // Con habitaciones.ver_prueba (el Admin), la PRUEBA sí sirve.
        $conPermiso = $this->crear(['hotel_id' => $this->hotelA, 'habitacion_id' => $this->prueba, 'tipo_id' => $fuga], $this->admin);
        $this->assertSame(201, $conPermiso->status, $conPermiso->cuerpo);
    }

    public function testElCopilotPasaPorLaMismaPuertaYElMismoTope(): void
    {
        $svc = new TicketService();
        try {
            $svc->crear($this->hotelA, str_repeat('a', 185), 'd', Ticket::PRIORIDAD_NORMAL, $this->admin);
            $this->fail('se esperaba TITULO_INVALIDO');
        } catch (TicketException $e) {
            $this->assertSame('TITULO_INVALIDO', $e->codigo);
        }
        try {
            $svc->crear($this->hotelA, 'Algo', 'd', Ticket::PRIORIDAD_NORMAL, $this->ana, $this->prueba);
            $this->fail('se esperaba LUGAR_INVALIDO');
        } catch (TicketException $e) {
            $this->assertSame('LUGAR_INVALIDO', $e->codigo, 'el copilot tampoco reporta en la PRUEBA sin permiso');
        }
        $ok = $svc->crear($this->hotelA, str_repeat('ñ', 184), 'Detalle del copilot', Ticket::PRIORIDAD_NORMAL, $this->admin, $this->pieza101);
        $this->assertSame(184, mb_strlen($ok->titulo));
    }

    // ── Idempotencia y Novedades ─────────────────────────────────────────────

    public function testUnReintentoRecibeElMismoTicketAunqueLaListaHayaCambiado(): void
    {
        $fuga = $this->nodo($this->hotelA, 'Pieza', 'Inodoro', 'Fuga de agua');
        $tareas = [];
        $ctrl = new TicketsController(deferir: function (callable $fn) use (&$tareas): void {
            $tareas[] = $fn;
        });
        $cuerpo = ['hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $fuga, 'idempotency_key' => 'clave-1'];

        // Un error de validación no gasta la clave.
        $malo = $this->crear(['hotel_id' => $this->hotelA, 'tipo_id' => $fuga, 'idempotency_key' => 'clave-1'], null, $ctrl);
        $this->assertSame('PIEZA_REQUERIDA', $this->codigo($malo));

        $primero = $this->crear($cuerpo, null, $ctrl);
        $this->assertSame(201, $primero->status);
        $this->assertCount(1, $tareas, 'la novedad se difiere una vez');

        (new ListasOpcionesService())->actualizar('ticket_tipo', $fuga, ['activo' => false], $this->admin);
        $reintento = $this->crear($cuerpo, null, $ctrl);
        $this->assertSame(201, $reintento->status, 'el nodo apagado no importa: ya se había creado');
        $this->assertSame($this->json($primero)['data']['ticket']['id'], $this->json($reintento)['data']['ticket']['id']);
        $this->assertCount(1, $tareas, 'el reintento no vuelve a mandar la novedad (antes la duplicaba)');

        // Un reintento sin la marca del formulario (de la misma pantalla) también devuelve el ticket.
        $sinMarca = $ctrl->crear($this->req(['idempotency_key' => 'clave-1']));
        $this->assertSame(201, $sinMarca->status);

        // Las fotos de más se rechazan también en un reintento.
        $_FILES['fotos'] = [
            'name' => ['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg'], 'type' => array_fill(0, 4, 'image/jpeg'),
            'tmp_name' => array_fill(0, 4, ''), 'error' => array_fill(0, 4, UPLOAD_ERR_NO_FILE), 'size' => array_fill(0, 4, 0),
        ];
        $conFotos = $this->crear($cuerpo, null, $ctrl);
        $this->assertSame([400, 'DEMASIADAS_FOTOS'], [$conFotos->status, $this->codigo($conFotos)]);
        $this->assertSame(1, $this->ticketsCreados());
        unset($_FILES['fotos']);

        // La clave de otra persona no es un reintento: no le devuelve el ticket ajeno, crea uno nuevo.
        (new ListasOpcionesService())->actualizar('ticket_tipo', $fuga, ['activo' => true], $this->admin);
        $ajena = $this->crear($cuerpo, $this->admin, $ctrl);
        $this->assertSame(201, $ajena->status, $ajena->cuerpo);
        $this->assertNotSame($this->json($primero)['data']['ticket']['id'], $this->json($ajena)['data']['ticket']['id']);
        $this->assertSame(2, $this->ticketsCreados());
        $this->assertCount(2, $tareas, 'y su novedad sí se manda');
        foreach ((new TicketService())->listar(['incluir_prueba' => true]) as $fila) {
            $this->assertArrayNotHasKey('idempotency_key', $fila, 'la clave no viaja en la lista');
        }
    }

    // ── Títulos largos y textos de lugar ─────────────────────────────────────

    public function testUnTituloLargoCabeYLaAlertaSeCrea(): void
    {
        $listas = new ListasOpcionesService();
        Database::execute('UPDATE hoteles SET nombre = ? WHERE id = ?', [str_repeat('Ñ', 60), $this->hotelA]);
        $inodoro = $this->nodo($this->hotelA, 'Pieza', 'Inodoro');
        $fuga = $this->nodo($this->hotelA, 'Pieza', 'Inodoro', 'Fuga de agua');
        $listas->actualizar('ticket_tipo', $this->nodo($this->hotelA, 'Pieza'), ['nombre' => str_repeat('p', 40)], $this->admin);
        $listas->actualizar('ticket_tipo', $inodoro, ['nombre' => str_repeat('d', 40)], $this->admin);
        $listas->actualizar('ticket_tipo', $fuga, ['nombre' => str_repeat('q', 40)], $this->admin);

        // «urgente» es el prefijo más largo de la alerta («Ticket urgente: »).
        $ticket = (new TicketService())->crear($this->hotelA, null, '', Ticket::PRIORIDAD_URGENTE, $this->admin, $this->pieza101, null, null, $fuga);
        $this->assertSame(184, mb_strlen($ticket->titulo), 'recortado al tope');
        $alerta = (string) Database::fetchColumn("SELECT titulo FROM alertas_activas WHERE tipo = 'ticket_nuevo'");
        $this->assertStringStartsWith('Ticket urgente: ', $alerta);
        $this->assertLessThanOrEqual(200, mb_strlen($alerta));
    }

    public function testLaAlertaYElAvisoDicenDondeFue(): void
    {
        $svc = new TicketService();
        $this->crear(['hotel_id' => $this->hotelA, 'habitacion_id' => $this->pieza101, 'tipo_id' => $this->nodo($this->hotelA, 'Pieza', 'Inodoro')]);
        $this->crear(['hotel_id' => $this->hotelA, 'habitacion_id' => $this->piscina, 'tipo_id' => $this->nodo($this->hotelA, 'Áreas comunes', 'Agua o fuga')]);
        $this->crear(['hotel_id' => $this->hotelA, 'tipo_id' => $this->nodo($this->hotelA, 'Otro lugar', 'Otro')]);
        $textos = array_column(Database::fetchAll("SELECT descripcion FROM alertas_activas WHERE tipo = 'ticket_nuevo' ORDER BY id"), 'descripcion');
        $this->assertSame([
            'Ana Aseo levantó un ticket en la pieza 101 (Hotel A).',
            'Ana Aseo levantó un ticket en el área Piscina (Hotel A).',
            'Ana Aseo levantó un ticket en Hotel A.',
        ], $textos);

        $ticket = $svc->obtenerOFallar((int) Database::fetchColumn('SELECT MIN(id) FROM tickets'));
        $detalle = NovedadesSyncService::detalle($ticket);
        $this->assertSame("[Ticket Limpieza #{$ticket->id}] Hotel A · Pieza 101 · Inodoro\n\nHotel A · Pieza 101 · Inodoro", $detalle);
        $this->assertStringNotContainsString('Habitación:', $detalle);
    }

    // ── Lista y detalle ──────────────────────────────────────────────────────

    public function testLaListaYElDetalleTraenLaMismaFila(): void
    {
        $svc = new TicketService();
        $nuevo = $this->json($this->crear([
            'hotel_id' => $this->hotelA, 'habitacion_id' => $this->piscina, 'tipo_id' => $this->nodo($this->hotelA, 'Áreas comunes', 'Luz o enchufe'),
        ]))['data']['ticket'];
        $copilot = $svc->crear($this->hotelA, 'Desde el copilot', 'd', Ticket::PRIORIDAD_NORMAL, $this->admin, $this->pieza101);
        Database::execute("INSERT INTO listas_opciones (lista, nombre, orden) VALUES ('ticket_tipo', 'Opción vieja', 1)");
        $vieja = Database::lastInsertId();
        foreach (SemillaClasificacion::sentenciasAnterior() as $sql) {
            Database::execute($sql);
        }
        Database::execute(
            "INSERT INTO tickets (hotel_id, habitacion_id, titulo, descripcion, prioridad, estado, levantado_por, tipo_id)
             VALUES (?, ?, 'Opción vieja', 'Opción vieja', 'normal', 'abierto', ?, ?)",
            [$this->hotelA, $this->pieza101, $this->ana, $vieja]
        );
        $viejo = Database::lastInsertId();

        $filas = array_column($svc->listar(['incluir_prueba' => true]), null, 'id');
        $this->assertTrue($filas[$nuevo['id']]['titulo_con_lugar']);
        $this->assertTrue($filas[$nuevo['id']]['habitacion_es_area']);
        $this->assertFalse($filas[$copilot->id]['titulo_con_lugar'], 'sin tipo: ticket del copilot');
        $this->assertFalse($filas[$copilot->id]['habitacion_es_area']);
        $this->assertFalse($filas[$viejo]['titulo_con_lugar'], 'bajo «Clasificación anterior»');
        $this->assertSame('Hotel A', $filas[$nuevo['id']]['hotel_nombre']);

        // Dec. 32: el detalle que se abre desde un enlace trae los mismos campos de pantalla.
        $ctrl = new TicketsController();
        $req = new Request(metodo: 'GET', path: '/api/tickets/' . $nuevo['id'], cuerpo: [], ruta: ['id' => (string) $nuevo['id']], query: [], cookies: [], headers: []);
        $req->usuario = $this->usuario($this->admin, ['tickets.ver_todos']);
        $detalle = $this->json($ctrl->obtener($req))['data']['ticket'];
        foreach (['hotel_codigo', 'hotel_nombre', 'habitacion_numero', 'habitacion_es_area', 'titulo_con_lugar', 'levantado_por_nombre', 'asignado_a_nombre'] as $campo) {
            $this->assertSame($filas[$nuevo['id']][$campo], $detalle[$campo], $campo);
        }
        $this->assertSame('Ana Aseo', $detalle['levantado_por_nombre']);
        $this->assertSame('Piscina', $detalle['habitacion_numero']);
    }

    // ── Dec. 33: un responsable no reabre por la API ─────────────────────────

    public function testUnResponsableSoloCambiaElEstadoDeUnTicketPendiente(): void
    {
        $svc = new TicketService();
        [$berta] = TestDatabase::crearUsuario('44444444-4', 'Berta Aseo', 'Aseo');
        $t = $svc->crear($this->hotelA, null, '', Ticket::PRIORIDAD_NORMAL, $this->admin, $this->pieza101, null, [$this->ana, $berta], $this->nodo($this->hotelA, 'Pieza', 'Cama'));
        $ctrl = new TicketsController();
        $estado = function (int $quien, string $nuevo, array $permisos = ['tickets.ver_propios']) use ($ctrl, $t): Response {
            $r = new Request(metodo: 'PUT', path: '/api/tickets/' . $t->id . '/estado', cuerpo: ['estado' => $nuevo], ruta: ['id' => (string) $t->id], query: [], cookies: [], headers: []);
            $r->usuario = $this->usuario($quien, $permisos);
            return $ctrl->cambiarEstado($r);
        };

        $this->assertSame(200, $estado($this->ana, Ticket::ESTADO_EN_PROGRESO)->status, 'lo toma');
        $this->assertSame(200, $estado($this->ana, Ticket::ESTADO_RESUELTO)->status, 'lo resuelve');
        $this->assertSame(200, $estado($this->ana, Ticket::ESTADO_RESUELTO)->status, 'un doble toque no da error');
        $this->assertSame(403, $estado($this->ana, Ticket::ESTADO_EN_PROGRESO)->status, 'quien lo resolvió no lo reabre');
        $this->assertSame(403, $estado($berta, Ticket::ESTADO_EN_PROGRESO)->status, 'otra responsable tampoco');
        $this->assertSame(Ticket::ESTADO_RESUELTO, $svc->obtenerOFallar($t->id)->estado);
        $this->assertSame(200, $estado($this->admin, Ticket::ESTADO_EN_PROGRESO, ['tickets.ver_todos'])->status, 'quien gestiona sí');
    }
}
