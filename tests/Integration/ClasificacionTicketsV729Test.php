<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Controllers\ListasOpcionesController;
use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Core\Request;
use Atankalama\Limpieza\Core\Response;
use Atankalama\Limpieza\Models\Usuario;
use Atankalama\Limpieza\Services\ListasOpcionesException;
use Atankalama\Limpieza\Services\ListasOpcionesService;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * v7.29: la clasificación de problemas por hotel (Lugar › Dónde › Qué pasó) en ListasOpcionesService y su
 * controlador: qué es visible, las reglas del árbol al crear, renombrar, apagar y ordenar, «Clasificación
 * anterior» de solo lectura, y que las listas planas siguen igual. Datos sintéticos.
 */
final class ClasificacionTicketsV729Test extends TestCase
{
    private ListasOpcionesService $svc;
    private int $admin;
    private int $hotelA;
    private int $hotelB;

    protected function setUp(): void
    {
        TestDatabase::recrear();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('hotel_a', 'Hotel A')");
        $this->hotelA = Database::lastInsertId();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('hotel_b', 'Hotel B')");
        $this->hotelB = Database::lastInsertId();
        TestDatabase::sembrarClasificacion();
        [$this->admin] = TestDatabase::crearUsuario('11111111-1', 'Admin Prueba', 'Admin');
        $this->svc = new ListasOpcionesService();
    }

    /** El HTTP de cada código del árbol (plan §3.4). */
    private const HTTP = [
        'PADRE_INVALIDO' => 400, 'HOTEL_INVALIDO' => 400, 'NIVEL_MAXIMO' => 400, 'OTRO_EN_QUE_PASO' => 400,
        'NOMBRE_INVALIDO' => 400, 'OPCION_DUPLICADA' => 409, 'LUGAR_FIJO' => 409, 'ORDEN_DESACTUALIZADO' => 409,
        'OPCION_NO_ENCONTRADA' => 404, 'ULTIMA_OPCION_ACTIVA' => 409,
        'OPCION_REQUERIDA' => 400, 'OPCION_INVALIDA' => 400, 'NIVEL_INCOMPLETO' => 400,
    ];

    private function esperarError(string $codigo, callable $fn): void
    {
        try {
            $fn();
            $this->fail("se esperaba {$codigo}");
        } catch (ListasOpcionesException $e) {
            $this->assertSame($codigo, $e->codigo, $e->getMessage());
            $this->assertSame(self::HTTP[$codigo], $e->httpStatus, "HTTP de {$codigo}");
        }
    }

    /** @return array<string, mixed> el nodo por su id */
    private function nodo(int $id): array
    {
        foreach ($this->svc->nodos(null) as $n) {
            if ($n['id'] === $id) {
                return $n;
            }
        }
        $this->fail("no está el nodo {$id}");
    }

    // ── nodos() ───────────────────────────────────────────────────────────────

    public function testCadaHotelTieneSuListaConNivelRutaYMarca(): void
    {
        $nodosA = $this->svc->nodos($this->hotelA);
        $this->assertCount(86, $nodosA);
        $this->assertSame([4, 39, 43], [
            count(array_filter($nodosA, static fn(array $n): bool => $n['nivel'] === 1)),
            count(array_filter($nodosA, static fn(array $n): bool => $n['nivel'] === 2)),
            count(array_filter($nodosA, static fn(array $n): bool => $n['nivel'] === 3)),
        ]);
        $this->assertSame('Pieza', $nodosA[0]['nombre'], 'en el orden del árbol: el primer lugar primero');
        $this->assertSame('Jabonero', $nodosA[1]['nombre'], '…seguido de su primer dónde…');
        $this->assertSame('Suelto o roto', $nodosA[2]['nombre'], '…y de su primer qué pasó');

        $fuga = $this->nodo(TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro', 'Fuga de agua'));
        $this->assertSame(3, $fuga['nivel']);
        $this->assertSame(['Pieza', 'Inodoro', 'Fuga de agua'], $fuga['ruta']);
        $this->assertSame('pieza', $fuga['lugar_pide']);
        $this->assertTrue($fuga['visible']);
        $this->assertSame('area', $this->nodo(TestDatabase::nodoId($this->hotelA, 'Áreas comunes'))['pide']);

        // Los dos hoteles tienen su propia lista: mismos nombres, ids distintos.
        $this->assertNotSame(
            TestDatabase::nodoId($this->hotelA, 'Recepción'),
            TestDatabase::nodoId($this->hotelB, 'Recepción')
        );
        $this->assertCount(172, $this->svc->nodos(null));
    }

    public function testUnLugarSinDondeActivosNoEsVisibleYUnAncestroApagadoOcultaASusHijos(): void
    {
        $recepcion = TestDatabase::nodoId($this->hotelA, 'Recepción');
        foreach ($this->svc->nodos($this->hotelA) as $n) {
            if ($n['padre_id'] === $recepcion) {
                $this->svc->actualizar('ticket_tipo', $n['id'], ['activo' => false], $this->admin);
            }
        }
        $lugar = $this->nodo($recepcion);
        $this->assertSame(0, $lugar['hijos_activos']);
        $this->assertFalse($lugar['visible'], 'un lugar sin dónde activos no aparece al reportar (dec. 17)');
        $this->assertTrue($lugar['activo_rama']);

        $inodoro = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro');
        $this->svc->actualizar('ticket_tipo', $inodoro, ['activo' => false], $this->admin);
        $tapado = $this->nodo(TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro', 'Tapado'));
        $this->assertTrue($tapado['activo'], 'el hijo sigue activo…');
        $this->assertFalse($tapado['activo_rama']);
        $this->assertFalse($tapado['visible'], '…pero no se ve: su dónde está apagado');
        $this->assertTrue($this->nodo(TestDatabase::nodoId($this->hotelB, 'Pieza', 'Inodoro', 'Tapado'))['visible'], 'el otro hotel no cambia');
    }

    public function testConNullTraeTambienElHotelCero(): void
    {
        Database::execute("INSERT INTO listas_opciones (lista, nombre, activo, orden) VALUES ('ticket_tipo', 'Opción vieja', 1, 1)");
        foreach (\Atankalama\Limpieza\Support\SemillaClasificacion::sentenciasAnterior() as $sql) {
            Database::execute($sql);
        }
        $cero = array_values(array_filter($this->svc->nodos(null), static fn(array $n): bool => $n['hotel_id'] === 0));
        $this->assertSame(['Clasificación anterior', 'Opción vieja'], array_column($cero, 'nombre'));
        $this->assertFalse($cero[1]['visible']);
        $this->assertSame([], array_filter($this->svc->nodos($this->hotelA), static fn(array $n): bool => $n['hotel_id'] === 0));
    }

    // ── crear() ───────────────────────────────────────────────────────────────

    public function testCrearRespetaLosNivelesYElHotel(): void
    {
        $pieza = TestDatabase::nodoId($this->hotelA, 'Pieza');
        $inodoro = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro');
        $fuga = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro', 'Fuga de agua');

        $lugar = $this->svc->crear('ticket_tipo', 'Estacionamiento', $this->admin, 0, $this->hotelA);
        $this->assertSame(['hotel_id' => $this->hotelA, 'padre_id' => 0, 'pide' => null, 'nivel' => 1], array_intersect_key(
            $this->nodo($lugar),
            ['hotel_id' => 1, 'padre_id' => 1, 'nivel' => 1, 'pide' => 1]
        ));
        $this->assertSame(5, $this->nodo($lugar)['orden'], 'al final de sus hermanos');

        $hijo = $this->svc->crear('ticket_tipo', 'Portón', $this->admin, $lugar, $this->hotelA);
        $this->assertSame($this->hotelA, $this->nodo($hijo)['hotel_id'], 'hereda el hotel del padre');
        $nieto = $this->svc->crear('ticket_tipo', 'No abre', $this->admin, $hijo);
        $this->assertSame(3, $this->nodo($nieto)['nivel']);
        $this->assertNull(Database::fetchColumn('SELECT pide FROM listas_opciones WHERE id = ?', [$lugar]), 'pide siempre NULL');

        $this->esperarError('NIVEL_MAXIMO', fn() => $this->svc->crear('ticket_tipo', 'Más abajo', $this->admin, $fuga));
        $this->esperarError('HOTEL_INVALIDO', fn() => $this->svc->crear('ticket_tipo', 'Lugar', $this->admin, 0, 999));
        $this->esperarError('HOTEL_INVALIDO', fn() => $this->svc->crear('ticket_tipo', 'Lugar', $this->admin, 0, 0));
        Database::execute('UPDATE hoteles SET activo = 0 WHERE id = ?', [$this->hotelB]);
        $this->esperarError('HOTEL_INVALIDO', fn() => $this->svc->crear('ticket_tipo', 'Lugar', $this->admin, 0, $this->hotelB));
        $this->esperarError('PADRE_INVALIDO', fn() => $this->svc->crear('ticket_tipo', 'Algo', $this->admin, TestDatabase::opcionId('saltar', 'Otro')));
        $this->esperarError('PADRE_INVALIDO', fn() => $this->svc->crear('ticket_tipo', 'Algo', $this->admin, $pieza, $this->hotelB));
        $this->esperarError('PADRE_INVALIDO', fn() => $this->svc->crear('saltar', 'Algo', $this->admin, $pieza));
        $this->esperarError('PADRE_INVALIDO', fn() => $this->svc->crear('saltar', 'Algo', $this->admin, 0, $this->hotelA));
    }

    public function testDuplicadosSoloEntreHermanosYOtroNoVaEnQuePaso(): void
    {
        $pieza = TestDatabase::nodoId($this->hotelA, 'Pieza');
        $inodoro = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro');

        $this->esperarError('OPCION_DUPLICADA', fn() => $this->svc->crear('ticket_tipo', 'INODORO', $this->admin, $pieza));
        // «Otro» en Qué pasó, también con variantes que en pantalla se ven igual: tildes (precompuestas o
        // aparte, como pega un teléfono), mayúsculas, espacios y caracteres invisibles.
        foreach (['Otro', ' ótro ', 'OTRÓ', 'Otrò', "O\u{0301}tro", "Otro\u{200B}", "Otro\u{00A0}"] as $variante) {
            $this->esperarError('OTRO_EN_QUE_PASO', fn() => $this->svc->crear('ticket_tipo', $variante, $this->admin, $inodoro));
        }
        $this->svc->crear('ticket_tipo', 'Otro tipo de falla', $this->admin, $inodoro); // no es «Otro»

        // El mismo nombre sirve bajo otro padre y en otro hotel.
        $this->svc->crear('ticket_tipo', 'Fuga de agua', $this->admin, TestDatabase::nodoId($this->hotelA, 'Pieza', 'Extractor'));
        $this->svc->crear('ticket_tipo', 'Garaje', $this->admin, 0, $this->hotelA);
        $this->svc->crear('ticket_tipo', 'Garaje', $this->admin, 0, $this->hotelB);
        // «Otro» sí va en Dónde (ya existe uno bajo Pieza: el duplicado choca, no la regla).
        $this->esperarError('OPCION_DUPLICADA', fn() => $this->svc->crear('ticket_tipo', 'otro', $this->admin, $pieza));
    }

    public function testLargosDe40EnElArbolY60EnLasListasPlanas(): void
    {
        $pieza = TestDatabase::nodoId($this->hotelA, 'Pieza');
        $this->esperarError('NOMBRE_INVALIDO', fn() => $this->svc->crear('ticket_tipo', str_repeat('a', 41), $this->admin, $pieza));
        $this->svc->crear('ticket_tipo', str_repeat('ñ', 40), $this->admin, $pieza);
        $this->svc->crear('saltar', str_repeat('b', 60), $this->admin);
        $this->assertSame(40, $this->svc->maxNombre('ticket_tipo'));
        $this->assertSame(60, $this->svc->maxNombre('saltar'));
    }

    // ── actualizar() ──────────────────────────────────────────────────────────

    public function testUnLugarFijoNoSeApagaPeroSeRenombra(): void
    {
        $pieza = TestDatabase::nodoId($this->hotelA, 'Pieza');
        $this->esperarError('LUGAR_FIJO', fn() => $this->svc->actualizar('ticket_tipo', $pieza, ['activo' => false], $this->admin));
        $this->svc->actualizar('ticket_tipo', $pieza, ['nombre' => 'Habitación'], $this->admin);
        $this->assertSame('Habitación', $this->nodo($pieza)['nombre']);
        $this->assertSame('pieza', $this->nodo($pieza)['pide'], 'la marca no cambia');
        $this->esperarError(
            'LUGAR_FIJO',
            fn() => $this->svc->actualizar('ticket_tipo', TestDatabase::nodoId($this->hotelA, 'Áreas comunes'), ['activo' => false], $this->admin)
        );
    }

    public function testRenombrarAOtroEnQuePasoYDuplicadoEntreHermanos(): void
    {
        $tapado = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro', 'Tapado');
        $this->esperarError('OTRO_EN_QUE_PASO', fn() => $this->svc->actualizar('ticket_tipo', $tapado, ['nombre' => 'OTRO'], $this->admin));
        $this->esperarError('OPCION_DUPLICADA', fn() => $this->svc->actualizar('ticket_tipo', $tapado, ['nombre' => 'no descarga'], $this->admin));
        $this->svc->actualizar('ticket_tipo', $tapado, ['nombre' => 'Tapado del todo'], $this->admin);
        $this->assertSame('Tapado del todo', $this->nodo($tapado)['nombre']);
    }

    public function testSePuedeApagarElUltimoDonde(): void
    {
        $recepcion = TestDatabase::nodoId($this->hotelA, 'Recepción');
        foreach ($this->svc->nodos($this->hotelA) as $n) {
            if ($n['padre_id'] === $recepcion) {
                $this->svc->actualizar('ticket_tipo', $n['id'], ['activo' => false], $this->admin);
            }
        }
        $this->assertSame(0, $this->nodo($recepcion)['hijos_activos'], 'sin ULTIMA_OPCION_ACTIVA en el árbol');
    }

    public function testClasificacionAnteriorEsDeSoloLectura(): void
    {
        Database::execute("INSERT INTO listas_opciones (lista, nombre, activo, orden) VALUES ('ticket_tipo', 'Opción vieja', 1, 1)");
        $vieja = Database::lastInsertId();
        foreach (\Atankalama\Limpieza\Support\SemillaClasificacion::sentenciasAnterior() as $sql) {
            Database::execute($sql);
        }
        $anterior = (int) Database::fetchColumn("SELECT id FROM listas_opciones WHERE nombre = 'Clasificación anterior'");

        foreach ([$vieja, $anterior] as $id) {
            $this->esperarError('OPCION_NO_ENCONTRADA', fn() => $this->svc->actualizar('ticket_tipo', $id, ['activo' => true], $this->admin));
            $this->esperarError('OPCION_NO_ENCONTRADA', fn() => $this->svc->actualizar('ticket_tipo', $id, ['nombre' => 'Nuevo nombre'], $this->admin));
            $this->esperarError('PADRE_INVALIDO', fn() => $this->svc->crear('ticket_tipo', 'Debajo', $this->admin, $id));
            $this->esperarError('ORDEN_DESACTUALIZADO', fn() => $this->svc->reordenar('ticket_tipo', [$id], $this->admin));
        }
    }

    public function testUnPutConPadreHotelOPideNoLosCambia(): void
    {
        $tapado = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro', 'Tapado');
        $antes = $this->nodo($tapado);
        $respuesta = (new ListasOpcionesController())->actualizar($this->req(
            'PUT',
            ['nombre' => 'Tapado total', 'padre_id' => 0, 'hotel_id' => $this->hotelB, 'pide' => 'pieza'],
            ruta: ['lista' => 'ticket_tipo', 'id' => (string) $tapado]
        ));
        $this->assertSame(200, $respuesta->status);
        $despues = $this->nodo($tapado);
        $this->assertSame('Tapado total', $despues['nombre']);
        $this->assertSame([$antes['hotel_id'], $antes['padre_id'], null], [$despues['hotel_id'], $despues['padre_id'], $despues['pide']]);
    }

    // ── reordenar() ───────────────────────────────────────────────────────────

    public function testReordenarDentroDelNivel(): void
    {
        $inodoro = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro');
        $hijos = array_values(array_filter($this->svc->nodos($this->hotelA), static fn(array $n): bool => $n['padre_id'] === $inodoro));
        $ids = array_reverse(array_column($hijos, 'id'));
        $this->svc->reordenar('ticket_tipo', $ids, $this->admin);
        $despues = array_values(array_filter($this->svc->nodos($this->hotelA), static fn(array $n): bool => $n['padre_id'] === $inodoro));
        $this->assertSame($ids, array_column($despues, 'id'));

        // Incompletos, mezclados con otro nivel o con el otro hotel: ORDEN_DESACTUALIZADO.
        $this->esperarError('ORDEN_DESACTUALIZADO', fn() => $this->svc->reordenar('ticket_tipo', array_slice($ids, 1), $this->admin));
        $this->esperarError('ORDEN_DESACTUALIZADO', fn() => $this->svc->reordenar('ticket_tipo', array_merge($ids, [$inodoro]), $this->admin));
        $this->esperarError('ORDEN_DESACTUALIZADO', fn() => $this->svc->reordenar(
            'ticket_tipo',
            array_merge($ids, [TestDatabase::nodoId($this->hotelB, 'Pieza', 'Inodoro', 'Tapado')]),
            $this->admin
        ));
        $this->esperarError('ORDEN_DESACTUALIZADO', fn() => $this->svc->reordenar('ticket_tipo', [999999], $this->admin));
    }

    public function testLosLugaresIncluidosLosFijosSeOrdenan(): void
    {
        $lugares = array_values(array_filter($this->svc->nodos($this->hotelB), static fn(array $n): bool => $n['nivel'] === 1));
        $ids = array_reverse(array_column($lugares, 'id'));
        $this->svc->reordenar('ticket_tipo', $ids, $this->admin);
        $despues = array_values(array_filter($this->svc->nodos($this->hotelB), static fn(array $n): bool => $n['nivel'] === 1));
        $this->assertSame(['Otro lugar', 'Recepción', 'Áreas comunes', 'Pieza'], array_column($despues, 'nombre'));
        $this->assertSame(['Pieza', 'Áreas comunes', 'Recepción', 'Otro lugar'], array_column(
            array_values(array_filter($this->svc->nodos($this->hotelA), static fn(array $n): bool => $n['nivel'] === 1)),
            'nombre'
        ), 'el otro hotel no cambia');
    }

    // ── Las listas planas siguen iguales ─────────────────────────────────────

    public function testLasListasPlanasSeEditanComoAntes(): void
    {
        $ids = array_column($this->svc->listar('rechazo', false), 'id');
        $this->svc->actualizar('rechazo', $ids[0], ['nombre' => 'Baño muy sucio'], $this->admin);
        $this->svc->reordenar('rechazo', array_reverse($ids), $this->admin);
        $this->assertSame('Baño muy sucio', $this->svc->listar('rechazo')[7]['nombre']);
        foreach (array_slice($ids, 1) as $id) {
            $this->svc->actualizar('rechazo', $id, ['activo' => false], $this->admin);
        }
        $this->esperarError('ULTIMA_OPCION_ACTIVA', fn() => $this->svc->actualizar('rechazo', $ids[0], ['activo' => false], $this->admin));

        Database::execute("INSERT INTO motivos_revision_entrega (nombre, orden) VALUES ('Mal olor', 1)");
        $motivo = $this->svc->crear('no_recepcion', 'Toallas manchadas', $this->admin);
        $this->svc->actualizar('no_recepcion', $motivo, ['nombre' => 'Toallas con manchas'], $this->admin);
        $orden = array_reverse(array_column($this->svc->listar('no_recepcion', false), 'id'));
        $this->svc->reordenar('no_recepcion', $orden, $this->admin);
        $this->assertSame(['Toallas con manchas', 'Mal olor'], array_column($this->svc->listar('no_recepcion'), 'nombre'));
    }

    public function testListarDelArbolLanzaLogicException(): void
    {
        $this->expectException(\LogicException::class);
        $this->svc->listar('ticket_tipo');
    }

    public function testOpcionActivaDelArbolLanzaLogicException(): void
    {
        $this->expectException(\LogicException::class);
        $this->svc->opcionActiva('ticket_tipo', TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro'));
    }

    // ── clasificacion() (bloque C) ────────────────────────────────────────────

    public function testClasificacionAceptaDondeYQuePasoDelHotel(): void
    {
        $inodoro = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro');
        $fuga = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro', 'Fuga de agua');
        $pieza = TestDatabase::nodoId($this->hotelA, 'Pieza');
        $this->assertSame([
            'pide' => 'pieza',
            'lugar' => ['id' => $pieza, 'nombre' => 'Pieza'],
            'donde' => ['id' => $inodoro, 'nombre' => 'Inodoro'],
            'que_paso' => ['id' => $fuga, 'nombre' => 'Fuga de agua'],
        ], $this->svc->clasificacion($this->hotelA, $fuga));
        $this->assertNull($this->svc->clasificacion($this->hotelA, $inodoro)['que_paso'], 'Qué pasó es opcional');
        $this->assertNull($this->svc->clasificacion($this->hotelA, TestDatabase::nodoId($this->hotelA, 'Recepción', 'Otro'))['pide']);
    }

    public function testClasificacionRechazaLoQueNoSeVeAlReportar(): void
    {
        $this->esperarError('OPCION_REQUERIDA', fn() => $this->svc->clasificacion($this->hotelA, null));
        $this->esperarError('NIVEL_INCOMPLETO', fn() => $this->svc->clasificacion($this->hotelA, TestDatabase::nodoId($this->hotelA, 'Pieza')));
        $this->esperarError('OPCION_INVALIDA', fn() => $this->svc->clasificacion($this->hotelA, TestDatabase::nodoId($this->hotelB, 'Pieza', 'Inodoro')));
        $cama = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Cama');
        $this->svc->actualizar('ticket_tipo', $cama, ['activo' => false], $this->admin);
        $this->esperarError('OPCION_INVALIDA', fn() => $this->svc->clasificacion($this->hotelA, $cama));
        $this->esperarError('OPCION_INVALIDA', fn() => $this->svc->clasificacion($this->hotelA, TestDatabase::nodoId($this->hotelA, 'Pieza', 'Cama', 'Rota o suelta')));
        Database::execute("INSERT INTO listas_opciones (lista, nombre, orden) VALUES ('ticket_tipo', 'Opción vieja', 1)");
        $vieja = Database::lastInsertId();
        foreach (\Atankalama\Limpieza\Support\SemillaClasificacion::sentenciasAnterior() as $sql) {
            Database::execute($sql);
        }
        $this->esperarError('OPCION_INVALIDA', fn() => $this->svc->clasificacion($this->hotelA, $vieja));
        $this->esperarError('OPCION_INVALIDA', fn() => $this->svc->clasificacion(0, $vieja));
        $this->esperarError('OPCION_INVALIDA', fn() => $this->svc->clasificacion($this->hotelA, TestDatabase::opcionId('saltar', 'Otro')));
    }

    // ── Controlador ──────────────────────────────────────────────────────────

    public function testElGetTraeSoloLosVisiblesYElLargoMaximo(): void
    {
        $recepcion = TestDatabase::nodoId($this->hotelA, 'Recepción');
        foreach ($this->svc->nodos($this->hotelA) as $n) {
            if ($n['padre_id'] === $recepcion) {
                $this->svc->actualizar('ticket_tipo', $n['id'], ['activo' => false], $this->admin);
            }
        }
        $ctrl = new ListasOpcionesController();
        $sinPermiso = $this->json($ctrl->listar($this->req('GET', query: ['hotel_id' => (string) $this->hotelA], ruta: ['lista' => 'ticket_tipo'], permisos: [])));
        $this->assertSame(40, $sinPermiso['max_nombre']);
        $this->assertSame(86 - 8, count($sinPermiso['opciones']), 'sin «Recepción» ni sus 7 dónde');
        $this->assertSame(['id', 'nombre', 'hotel_id', 'padre_id', 'pide', 'orden', 'nivel'], array_keys($sinPermiso['opciones'][0]));

        $this->assertSame(403, $ctrl->listar($this->req('GET', query: ['todos' => '1'], ruta: ['lista' => 'ticket_tipo'], permisos: []))->status);
        $this->assertSame(400, $ctrl->listar($this->req('GET', query: ['hotel_id' => 'uno'], ruta: ['lista' => 'ticket_tipo']))->status);

        $todos = $this->json($ctrl->listar($this->req('GET', query: ['todos' => '1', 'hotel_id' => (string) $this->hotelA], ruta: ['lista' => 'ticket_tipo'])));
        $this->assertCount(86, $todos['opciones']);
        $fila = array_values(array_filter($todos['opciones'], static fn(array $o): bool => $o['id'] === $recepcion))[0];
        $this->assertSame([false, true, 0], [$fila['visible'], $fila['activo'], $fila['hijos_activos']]);

        $plana = $this->json($ctrl->listar($this->req('GET', ruta: ['lista' => 'saltar'], permisos: [])));
        $this->assertSame(60, $plana['max_nombre']);
    }

    public function testElResumenTraeLosHotelesConSusLugares(): void
    {
        $resumen = array_column($this->svc->resumen(), null, 'lista');
        $this->assertSame(['lista' => 'ticket_tipo', 'activas' => 172, 'total' => 172, 'hoteles' => [
            ['id' => $this->hotelA, 'nombre' => 'Hotel A', 'lugares' => 4],
            ['id' => $this->hotelB, 'nombre' => 'Hotel B', 'lugares' => 4],
        ]], $resumen['ticket_tipo']);
        $this->assertArrayNotHasKey('hoteles', $resumen['rechazo']);
    }

    public function testElResumenDejaFueraClasificacionAnteriorYLosHotelesInactivos(): void
    {
        Database::execute("INSERT INTO listas_opciones (lista, nombre, activo, orden) VALUES ('ticket_tipo', 'Opción vieja', 1, 1)");
        foreach (\Atankalama\Limpieza\Support\SemillaClasificacion::sentenciasAnterior() as $sql) {
            Database::execute($sql);
        }
        Database::execute('UPDATE hoteles SET activo = 0 WHERE id = ?', [$this->hotelB]);
        $this->svc->actualizar('ticket_tipo', TestDatabase::nodoId($this->hotelA, 'Otro lugar'), ['activo' => false], $this->admin);

        $resumen = array_column($this->svc->resumen(), null, 'lista')['ticket_tipo'];
        $this->assertSame(172, $resumen['total'], 'sin los 2 nodos de «Clasificación anterior»');
        $this->assertSame(171, $resumen['activas']);
        $this->assertSame([['id' => $this->hotelA, 'nombre' => 'Hotel A', 'lugares' => 3]], $resumen['hoteles'], 'solo hoteles activos y lugares activos');
    }

    public function testUnPadreOHotelQueNoEsNumeroSeRechaza(): void
    {
        $ctrl = new ListasOpcionesController();
        foreach ([['padre_id' => 'abc'], ['padre_id' => [1]], ['padre_id' => true], ['hotel_id' => 'uno']] as $malo) {
            $r = $ctrl->crear($this->req('POST', $malo + ['nombre' => 'Pasillo X', 'hotel_id' => $this->hotelA], ruta: ['lista' => 'ticket_tipo']));
            $this->assertSame(400, $r->status, json_encode($malo));
        }
        $this->assertSame(0, (int) Database::fetchColumn("SELECT COUNT(*) FROM listas_opciones WHERE nombre = 'Pasillo X'"));
    }

    public function testElControladorCreaUnLugarYUnHijo(): void
    {
        $ctrl = new ListasOpcionesController();
        $lugar = $this->json($ctrl->crear($this->req('POST', ['nombre' => 'Lavandería', 'hotel_id' => $this->hotelB], ruta: ['lista' => 'ticket_tipo'])))['id'];
        $hijo = $ctrl->crear($this->req('POST', ['nombre' => 'Secadora', 'padre_id' => $lugar, 'hotel_id' => $this->hotelB], ruta: ['lista' => 'ticket_tipo']));
        $this->assertSame(201, $hijo->status);
        $this->assertSame($this->hotelB, $this->nodo($lugar)['hotel_id']);
        $sinHotel = $ctrl->crear($this->req('POST', ['nombre' => 'Bodega'], ruta: ['lista' => 'ticket_tipo']));
        $this->assertSame('HOTEL_INVALIDO', $this->json($sinHotel, false)['error']['codigo']);
    }

    // ── Apoyo ────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function json(Response $r, bool $exigirOk = true): array
    {
        $cuerpo = json_decode($r->cuerpo, true);
        if ($exigirOk) {
            $this->assertTrue($cuerpo['ok'], $r->cuerpo);
            return $cuerpo['data'];
        }
        return $cuerpo;
    }

    /**
     * @param array<string, mixed> $cuerpo
     * @param array<string, string> $query
     * @param array<string, string> $ruta
     * @param list<string> $permisos
     */
    private function req(string $metodo, array $cuerpo = [], array $query = [], array $ruta = [], array $permisos = ['listas.editar']): Request
    {
        $r = new Request(metodo: $metodo, path: '/api/listas', cuerpo: $cuerpo, ruta: $ruta, query: $query, cookies: [], headers: []);
        $r->usuario = new Usuario(
            id: $this->admin,
            rut: '11111111-1',
            nombre: 'Admin',
            email: null,
            activo: true,
            requiereCambioPwd: false,
            hotelDefault: null,
            temaPreferido: 'claro',
            permisos: $permisos,
            roles: ['Admin'],
        );
        return $r;
    }
}
