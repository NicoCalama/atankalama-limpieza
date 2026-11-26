<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Models\Ticket;
use Atankalama\Limpieza\Services\HomeService;
use Atankalama\Limpieza\Services\TicketException;
use Atankalama\Limpieza\Services\TicketService;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

final class TicketServiceTest extends TestCase
{
    private TicketService $svc;
    private int $hotelId;
    private int $tipoId;
    private int $habitacionId;
    private int $usuarioId;

    protected function setUp(): void
    {
        TestDatabase::recrear();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('1_sur', '1 Sur')");
        Database::execute("INSERT INTO tipos_habitacion (nombre) VALUES ('Doble')");
        $this->hotelId = (int) Database::fetchOne("SELECT id FROM hoteles")['id'];
        $this->tipoId = (int) Database::fetchOne('SELECT id FROM tipos_habitacion')['id'];
        Database::execute(
            "INSERT INTO habitaciones (hotel_id, numero, tipo_habitacion_id, estado) VALUES (?, '101', ?, 'sucia')",
            [$this->hotelId, $this->tipoId]
        );
        $this->habitacionId = Database::lastInsertId();
        [$this->usuarioId] = TestDatabase::crearUsuario('11111111-1', 'Ana', 'Aseo');
        $this->svc = new TicketService();
    }

    public function testCrearTicketGeneraAlertaP2(): void
    {
        $t = $this->svc->crear(
            $this->hotelId,
            'Ducha rota',
            'La ducha de la habitación 101 no funciona.',
            Ticket::PRIORIDAD_ALTA,
            $this->usuarioId,
            $this->habitacionId
        );
        $this->assertSame('abierto', $t->estado);

        $alerta = Database::fetchOne("SELECT * FROM alertas_activas WHERE tipo='ticket_nuevo'");
        $this->assertNotNull($alerta);
        $this->assertSame(2, (int) $alerta['prioridad']);
    }

    public function testPrioridadInvalidaLanza(): void
    {
        try {
            $this->svc->crear($this->hotelId, 't', 'd', 'inexistente', $this->usuarioId);
            $this->fail('Debía lanzar');
        } catch (TicketException $e) {
            $this->assertSame('PRIORIDAD_INVALIDA', $e->codigo);
        }
    }

    public function testTituloVacioLanza(): void
    {
        try {
            $this->svc->crear($this->hotelId, '   ', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
            $this->fail('Debía lanzar');
        } catch (TicketException $e) {
            $this->assertSame('TITULO_INVALIDO', $e->codigo);
        }
    }

    public function testCambiarAResueltoSeteaTimestampYResuelveAlerta(): void
    {
        $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $r = $this->svc->cambiarEstado($t->id, Ticket::ESTADO_RESUELTO, $this->usuarioId);
        $this->assertSame('resuelto', $r->estado);
        $this->assertNotNull($r->resueltoAt);

        $count = (int) Database::fetchOne("SELECT COUNT(*) AS n FROM alertas_activas WHERE tipo='ticket_nuevo'")['n'];
        $this->assertSame(0, $count);
    }

    // --- v7.29 (dec. 5 y 26): resuelto_at es la hora del cierre vigente ---------------------

    /** Fija a mano estado y resuelto_at, como podían quedar los tickets antes del arreglo. */
    private function forzarResueltoAt(int $ticketId, string $estado, ?string $resueltoAt): void
    {
        Database::execute('UPDATE tickets SET estado = ?, resuelto_at = ? WHERE id = ?', [$estado, $resueltoAt, $ticketId]);
    }

    private function resueltoAtDe(int $ticketId): ?string
    {
        $v = Database::fetchOne('SELECT resuelto_at FROM tickets WHERE id = ?', [$ticketId])['resuelto_at'];
        return $v === null ? null : (string) $v;
    }

    public function testReabrirUnResueltoDejaResueltoAtVacio(): void
    {
        foreach ([Ticket::ESTADO_EN_PROGRESO, Ticket::ESTADO_ABIERTO] as $pendiente) {
            $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
            $this->svc->cambiarEstado($t->id, Ticket::ESTADO_RESUELTO, $this->usuarioId);
            $this->assertNotNull($this->resueltoAtDe($t->id));

            $r = $this->svc->cambiarEstado($t->id, $pendiente, $this->usuarioId);
            $this->assertSame($pendiente, $r->estado);
            $this->assertNull($r->resueltoAt, "reabrir a {$pendiente} debe limpiar resuelto_at");
        }
    }

    public function testPasarEntrePendientesLimpiaUnResueltoAtViejo(): void
    {
        $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $this->forzarResueltoAt($t->id, Ticket::ESTADO_ABIERTO, '2026-01-01T10:00:00.000Z');

        $r = $this->svc->cambiarEstado($t->id, Ticket::ESTADO_EN_PROGRESO, $this->usuarioId);
        $this->assertNull($r->resueltoAt);
    }

    public function testCerrarDirectoFijaResueltoAt(): void
    {
        foreach ([Ticket::ESTADO_ABIERTO, Ticket::ESTADO_EN_PROGRESO] as $desde) {
            $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
            if ($desde !== Ticket::ESTADO_ABIERTO) {
                $this->svc->cambiarEstado($t->id, $desde, $this->usuarioId);
            }
            $r = $this->svc->cambiarEstado($t->id, Ticket::ESTADO_CERRADO, $this->usuarioId);
            $this->assertSame('cerrado', $r->estado);
            $this->assertNotNull($r->resueltoAt, "cerrar directo desde {$desde} debe fijar resuelto_at");
            $this->assertGreaterThanOrEqual($t->createdAt, $r->resueltoAt);
        }
    }

    public function testCerrarDirectoReemplazaUnResueltoAtViejo(): void
    {
        $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $this->forzarResueltoAt($t->id, Ticket::ESTADO_EN_PROGRESO, '2026-01-01T10:00:00.000Z');

        $r = $this->svc->cambiarEstado($t->id, Ticket::ESTADO_CERRADO, $this->usuarioId);
        $this->assertNotSame('2026-01-01T10:00:00.000Z', $r->resueltoAt);
        $this->assertGreaterThanOrEqual($t->createdAt, $r->resueltoAt);
    }

    public function testVolverAResolverTomaLaHoraNueva(): void
    {
        $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        // Reabierto antes del arreglo: quedó en progreso con la hora del primer «resuelto».
        $this->forzarResueltoAt($t->id, Ticket::ESTADO_EN_PROGRESO, '2026-01-01T10:00:00.000Z');

        $r = $this->svc->cambiarEstado($t->id, Ticket::ESTADO_RESUELTO, $this->usuarioId);
        $this->assertNotSame('2026-01-01T10:00:00.000Z', $r->resueltoAt);
        $this->assertGreaterThanOrEqual($t->createdAt, $r->resueltoAt);
    }

    public function testDeResueltoACerradoConservaLaHoraDeLaResolucion(): void
    {
        $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $this->forzarResueltoAt($t->id, Ticket::ESTADO_RESUELTO, '2026-01-01T10:00:00.000Z');

        $r = $this->svc->cambiarEstado($t->id, Ticket::ESTADO_CERRADO, $this->usuarioId);
        $this->assertSame('2026-01-01T10:00:00.000Z', $r->resueltoAt);
    }

    public function testDeResueltoSinHoraACerradoPoneLaHoraActual(): void
    {
        $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $this->forzarResueltoAt($t->id, Ticket::ESTADO_RESUELTO, null);

        $r = $this->svc->cambiarEstado($t->id, Ticket::ESTADO_CERRADO, $this->usuarioId);
        $this->assertNotNull($r->resueltoAt);
    }

    public function testMismoEstadoNoTocaResueltoAt(): void
    {
        $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $this->forzarResueltoAt($t->id, Ticket::ESTADO_RESUELTO, '2026-01-01T10:00:00.000Z');

        $r = $this->svc->cambiarEstado($t->id, Ticket::ESTADO_RESUELTO, $this->usuarioId);
        $this->assertSame('2026-01-01T10:00:00.000Z', $r->resueltoAt);
    }

    // --- v7.29: una sola definición de pendiente, con cierre y sin responsable ----------------

    public function testEstadosPendientesYConCierreCubrenTodosLosEstadosSinRepetir(): void
    {
        $this->assertSame([Ticket::ESTADO_ABIERTO, Ticket::ESTADO_EN_PROGRESO], Ticket::ESTADOS_PENDIENTES);
        $this->assertSame([Ticket::ESTADO_RESUELTO, Ticket::ESTADO_CERRADO], Ticket::ESTADOS_CON_CIERRE);
        $todos = array_merge(Ticket::ESTADOS_PENDIENTES, Ticket::ESTADOS_CON_CIERRE);
        sort($todos);
        $validos = Ticket::ESTADOS_VALIDOS;
        sort($validos);
        $this->assertSame($validos, $todos);
    }

    public function testSqlSinResponsableRechazaUnAliasRaro(): void
    {
        $this->assertStringContainsString('x.asignado_a IS NULL', TicketService::sqlSinResponsable('x'));
        $this->expectException(\InvalidArgumentException::class);
        TicketService::sqlSinResponsable('t; DROP TABLE tickets');
    }

    /** Las dos mitades de la definición: un ticket con responsable por cualquiera de los dos caminos no cuenta. */
    public function testSinResponsableMiraAsignadoAYTicketsAsignados(): void
    {
        [$bea] = TestDatabase::crearUsuario('22222222-2', 'Bea', 'Aseo');
        $this->svc->crear($this->hotelId, 'sin nadie', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        // Ticket antiguo: asignado_a puesto y sin fila en tickets_asignados.
        $antiguo = $this->svc->crear($this->hotelId, 'solo asignado_a', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        Database::execute('UPDATE tickets SET asignado_a = ? WHERE id = ?', [$bea, $antiguo->id]);
        // Solo la fila en tickets_asignados, con asignado_a vacío.
        $soloFila = $this->svc->crear($this->hotelId, 'solo la fila', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        Database::execute(
            'INSERT INTO tickets_asignados (ticket_id, usuario_id, asignado_por) VALUES (?, ?, ?)',
            [$soloFila->id, $bea, $this->usuarioId]
        );

        $titulos = array_column($this->svc->listar(['sin_asignar' => true]), 'titulo');
        $this->assertSame(['sin nadie'], $titulos);
    }

    public function testElChipCerradosTraeLosConCierre(): void
    {
        $this->svc->crear($this->hotelId, 'A', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $b = $this->svc->crear($this->hotelId, 'B', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $c = $this->svc->crear($this->hotelId, 'C', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $this->svc->cambiarEstado($b->id, Ticket::ESTADO_RESUELTO, $this->usuarioId);
        $this->svc->cambiarEstado($c->id, Ticket::ESTADO_CERRADO, $this->usuarioId);

        $titulos = array_column($this->svc->listar(['estado' => Ticket::ESTADO_CERRADO]), 'titulo');
        sort($titulos);
        $this->assertSame(['B', 'C'], $titulos);
    }

    public function testElInicioCuentaLosPendientesSinLaPrueba(): void
    {
        Database::execute(
            "INSERT INTO habitaciones (hotel_id, numero, tipo_habitacion_id, estado, es_prueba) VALUES (?, 'PRUEBA', ?, 'sucia', 1)",
            [$this->hotelId, $this->tipoId]
        );
        $prueba = Database::lastInsertId();
        // 2 pendientes y 3 con cierre: si el Inicio contara los con cierre, daría 3 y no 2.
        $this->svc->crear($this->hotelId, 'abierto', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId, $this->habitacionId);
        $enProgreso = $this->svc->crear($this->hotelId, 'en progreso', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $this->svc->cambiarEstado($enProgreso->id, Ticket::ESTADO_EN_PROGRESO, $this->usuarioId);
        foreach ([Ticket::ESTADO_RESUELTO, Ticket::ESTADO_CERRADO, Ticket::ESTADO_CERRADO] as $estado) {
            $t = $this->svc->crear($this->hotelId, $estado, 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
            $this->svc->cambiarEstado($t->id, $estado, $this->usuarioId);
        }
        // Pendiente en la PRUEBA, insertado a mano: no cuenta.
        Database::execute(
            "INSERT INTO tickets (habitacion_id, hotel_id, titulo, descripcion, prioridad, estado, levantado_por)
             VALUES (?, ?, 'de prueba', 'd', 'normal', 'abierto', ?)",
            [$prueba, $this->hotelId, $this->usuarioId]
        );

        $m = (new HomeService())->metricasOperativasHotel($this->hotelId, '2026-11-24');
        $this->assertSame(2, $m['tickets_abiertos']);
    }

    public function testTicketCerradoNoSePuedeCambiar(): void
    {
        $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $this->svc->cambiarEstado($t->id, Ticket::ESTADO_RESUELTO, $this->usuarioId);
        $this->svc->cambiarEstado($t->id, Ticket::ESTADO_CERRADO, $this->usuarioId);

        try {
            $this->svc->cambiarEstado($t->id, Ticket::ESTADO_EN_PROGRESO, $this->usuarioId);
            $this->fail('Debía lanzar');
        } catch (TicketException $e) {
            $this->assertSame('TICKET_CERRADO', $e->codigo);
        }
    }

    public function testAsignarTicket(): void
    {
        [$otro] = TestDatabase::crearUsuario('22222222-2', 'Bea', 'Aseo');
        $t = $this->svc->crear($this->hotelId, 't', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $r = $this->svc->asignar($t->id, $otro, $this->usuarioId);
        $this->assertSame($otro, $r->asignadoA);
    }

    public function testListarFiltraPorEstado(): void
    {
        $this->svc->crear($this->hotelId, 'A', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $b = $this->svc->crear($this->hotelId, 'B', 'd', Ticket::PRIORIDAD_NORMAL, $this->usuarioId);
        $this->svc->cambiarEstado($b->id, Ticket::ESTADO_RESUELTO, $this->usuarioId);

        $abiertos = $this->svc->listar(['estado' => 'abierto']);
        $this->assertCount(1, $abiertos);
        $this->assertSame('A', $abiertos[0]['titulo']);
    }
}
