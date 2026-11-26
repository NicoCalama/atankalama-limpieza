<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Config;
use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Helpers\Fechas;
use Atankalama\Limpieza\Services\EmailService;
use Atankalama\Limpieza\Services\TicketsReporteService;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * v7.29 bloque F: el resumen de tickets por correo (dec. 9). El calendario (marcas en cloudbeds_config: el primer
 * tick solo las crea; lunes desde las 08:00, día 1 desde las 08:00, un lunes 1 salen los dos, un lunes perdido sale
 * el martes, sin repetir), los destinatarios por permiso y el cuerpo (sin nombres de personas ni piezas, R3 completo,
 * todo escapado, enlace a la pestaña). Transporte MAIL_TRANSPORT=log: cada envío queda en logs_eventos.
 */
final class TicketsResumenCorreoV729Test extends TestCase
{
    private int $hotel1;
    private int $admin;
    private TicketsReporteService $svc;

    protected function setUp(): void
    {
        TestDatabase::recrear();
        Config::sobrescribir('MAIL_TRANSPORT', 'log');
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('1_sur', 'Hotel Uno')");
        $this->hotel1 = Database::lastInsertId();
        Database::execute("INSERT INTO tipos_habitacion (nombre) VALUES ('Doble')");
        TestDatabase::sembrarClasificacion();
        [$this->admin] = TestDatabase::crearUsuario('22222222-2', 'Admin Uno', 'Admin');
        Database::execute("UPDATE usuarios SET email = 'admin@ejemplo.cl' WHERE id = ?", [$this->admin]);
        $this->svc = new TicketsReporteService();
    }

    protected function tearDown(): void
    {
        Config::sobrescribir('MAIL_TRANSPORT', 'smtp');
    }

    /** @return list<array{destinatario: string, asunto: string}> los envíos simulados, en orden */
    private function enviados(): array
    {
        return array_map(
            static fn (array $f): array => json_decode((string) $f['contexto_json'], true),
            Database::fetchAll("SELECT contexto_json FROM logs_eventos WHERE modulo = 'email' ORDER BY id")
        );
    }

    private function marca(string $clave): ?string
    {
        $v = Database::fetchColumn('SELECT valor FROM cloudbeds_config WHERE clave = ?', [$clave]);
        return $v === false ? null : (string) $v;
    }

    private function ticket(string $local, ?int $hab = null, ?int $tipo = null, string $estado = 'abierto'): int
    {
        $utc = Fechas::instanteLocalUtc(substr($local, 0, 10), substr($local, 11, 5));
        Database::execute(
            "INSERT INTO tickets (habitacion_id, hotel_id, titulo, descripcion, prioridad, estado, levantado_por, tipo_id, created_at, updated_at)
             VALUES (?, ?, 'Título reservado XYZ', 'Descripción reservada XYZ', 'normal', ?, ?, ?, ?, ?)",
            [$hab, $this->hotel1, $estado, $this->admin, $tipo, $utc, $utc]
        );
        return Database::lastInsertId();
    }

    // ── Calendario ──────────────────────────────────────────────────────────

    public function testElPrimerTickSoloCreaLasMarcasYRepetirloNoFalla(): void
    {
        // Miércoles 18/11: la semana debida es la del 09/11 y el mes, octubre.
        $this->assertSame(['semanal' => null, 'mensual' => null], $this->svc->enviarResumenesSiToca('2026-11-18', '10:00'));
        $this->assertSame(['semanal' => null, 'mensual' => null], $this->svc->enviarResumenesSiToca('2026-11-18', '10:10'));
        $this->assertSame('2026-11-09', $this->marca(TicketsReporteService::MARCA_SEMANA));
        $this->assertSame('2026-10', $this->marca(TicketsReporteService::MARCA_MES));
        $this->assertSame([], $this->enviados(), 'el deploy no dispara correos');
    }

    public function testElLunesSaleDesdeLasOchoYUnaSolaVez(): void
    {
        $this->svc->enviarResumenesSiToca('2026-11-18', '10:00');
        $this->ticket('2026-11-17 09:00');
        $this->ticket('2026-11-22 23:30'); // domingo en la noche, Chile: es de esa semana

        $this->assertSame(['semanal' => null, 'mensual' => null], $this->svc->enviarResumenesSiToca('2026-11-23', '07:59'));
        $this->assertSame(['semanal' => 1, 'mensual' => null], $this->svc->enviarResumenesSiToca('2026-11-23', '08:00'));
        $this->assertSame(['semanal' => null, 'mensual' => null], $this->svc->enviarResumenesSiToca('2026-11-23', '08:10'));
        $this->assertSame(['semanal' => null, 'mensual' => null], $this->svc->enviarResumenesSiToca('2026-11-24', '09:00'));

        $this->assertSame([['destinatario' => 'admin@ejemplo.cl', 'asunto' => 'Tickets de la semana 16/11 al 22/11: 2']], $this->enviados());
        $this->assertSame('2026-11-16', $this->marca(TicketsReporteService::MARCA_SEMANA));
    }

    public function testUnLunesUnoSalenLosDos(): void
    {
        $this->svc->enviarResumenesSiToca('2027-01-31', '10:00'); // domingo: semana del 18/01, mes de diciembre
        $this->ticket('2027-01-10 10:00');
        $this->ticket('2027-01-27 10:00');

        $this->assertSame(['semanal' => 1, 'mensual' => 1], $this->svc->enviarResumenesSiToca('2027-02-01', '08:00'));
        $this->assertSame(
            ['Tickets de la semana 25/01 al 31/01: 1', 'Tickets de enero de 2027: 2'],
            array_column($this->enviados(), 'asunto')
        );
    }

    public function testUnLunesSinTickSaleElMartesYSoloElPeriodoMasReciente(): void
    {
        $this->svc->enviarResumenesSiToca('2026-11-18', '10:00');
        // La marca quedó atrasada varias semanas (el cron estuvo caído): sale solo la última semana, una vez.
        Database::execute('UPDATE cloudbeds_config SET valor = ? WHERE clave = ?', ['2026-10-26', TicketsReporteService::MARCA_SEMANA]);
        $this->assertSame(1, $this->svc->enviarResumenesSiToca('2026-11-24', '07:00')['semanal'], 'el martes ya pasó el lunes a las 08:00');
        $this->assertSame(['Tickets de la semana 16/11 al 22/11: 0'], array_column($this->enviados(), 'asunto'));
        // El día 1 a las 07:59 todavía no toca el mes que terminó; a las 08:00 sí.
        $this->assertNull($this->svc->enviarResumenesSiToca('2026-12-01', '07:59')['mensual']);
        $this->assertSame(1, $this->svc->enviarResumenesSiToca('2026-12-01', '08:00')['mensual']);
        // El martes 01/12 a las 07:59 ya salió también la semana del 23/11 (su lunes 08:00 ya pasó).
        $this->assertSame(
            ['Tickets de la semana 16/11 al 22/11: 0', 'Tickets de la semana 23/11 al 29/11: 0', 'Tickets de noviembre de 2026: 0'],
            array_column($this->enviados(), 'asunto')
        );
    }

    public function testSinCorreoConfiguradoDejaUnSoloErrorYNoRepite(): void
    {
        $this->svc->enviarResumenesSiToca('2026-11-18', '10:00');
        TestDatabase::crearUsuario('10000002-4', 'Otro admin', 'Admin');
        Database::execute("UPDATE usuarios SET email = 'otro@ejemplo.cl' WHERE rut = '10000002-4'");
        $hostAntes = (string) Config::get('SMTP_HOST', '');
        Config::sobrescribir('MAIL_TRANSPORT', 'smtp');
        Config::sobrescribir('SMTP_HOST', '');
        try {
            $this->assertSame(0, $this->svc->enviarResumenesSiToca('2026-11-23', '08:00')['semanal']);
        } finally {
            Config::sobrescribir('SMTP_HOST', $hostAntes);
        }
        $errores = Database::fetchAll("SELECT mensaje FROM logs_eventos WHERE nivel = 'ERROR' AND modulo = 'tickets'");
        $this->assertCount(1, $errores, 'un aviso por envío, no uno por persona');
        $this->assertStringContainsString('no está configurado', $errores[0]['mensaje']);
        $this->assertNull($this->svc->enviarResumenesSiToca('2026-11-23', '08:10')['semanal'], 'no se reintenta');
    }

    // ── Destinatarios ──────────────────────────────────────────────────────

    public function testDestinatariosPorPermisoActivosYConEmail(): void
    {
        // Un rol renombrado con el permiso recibe; sin email, inactivo o sin el permiso, no.
        Database::execute("INSERT INTO roles (nombre, descripcion, es_sistema) VALUES ('Gerencia renombrada', 'x', 0)");
        $gerencia = Database::lastInsertId();
        Database::execute("INSERT INTO rol_permisos (rol_id, permiso_codigo) VALUES (?, 'reportes.recibir_tickets_correo')", [$gerencia]);
        [$gerente] = TestDatabase::crearUsuario('10000002-4', 'Gerente', 'Gerencia renombrada');
        [$inactivo] = TestDatabase::crearUsuario('10000003-2', 'Gerente inactivo', 'Gerencia renombrada', activo: false);
        [$sinEmail] = TestDatabase::crearUsuario('10000004-0', 'Admin sin email', 'Admin');
        [$aseo] = TestDatabase::crearUsuario('11111111-1', 'Aseo con email', 'Aseo');
        foreach ([$gerente => 'gerente@ejemplo.cl', $inactivo => 'inactivo@ejemplo.cl', $aseo => 'aseo@ejemplo.cl'] as $id => $email) {
            Database::execute('UPDATE usuarios SET email = ? WHERE id = ?', [$email, $id]);
        }
        unset($sinEmail);

        $this->svc->enviarResumenesSiToca('2026-11-18', '10:00');
        $this->assertSame(2, $this->svc->enviarResumenesSiToca('2026-11-23', '08:00')['semanal']);
        $destinatarios = array_column($this->enviados(), 'destinatario');
        sort($destinatarios);
        $this->assertSame(['admin@ejemplo.cl', 'gerente@ejemplo.cl'], $destinatarios);
    }

    // ── Cuerpo ──────────────────────────────────────────────────────────────

    public function testElCuerpoNoTraeNombresNiPiezasYEscapaLasListas(): void
    {
        Database::execute(
            "INSERT INTO habitaciones (hotel_id, numero, tipo_habitacion_id, estado, es_espacio_comun, es_prueba) VALUES (?, 'Quincho Reservado', 1, 'sucia', 1, 0)",
            [$this->hotel1]
        );
        $area = Database::lastInsertId();
        $tapado = TestDatabase::nodoId($this->hotel1, 'Pieza', 'Inodoro', 'Tapado');
        $inodoro = TestDatabase::nodoId($this->hotel1, 'Pieza', 'Inodoro');
        $luz = TestDatabase::nodoId($this->hotel1, 'Áreas comunes', 'Luz o enchufe');
        Database::execute("UPDATE listas_opciones SET nombre = 'Luz <b>rota</b>' WHERE id = ?", [$luz]);
        Database::execute("UPDATE usuarios SET nombre = 'Ana Reservada' WHERE id = ?", [$this->admin]);
        $this->ticket('2026-11-17 09:00', null, $tapado);
        $this->ticket('2026-11-18 09:00', null, $inodoro);
        $this->ticket('2026-11-19 09:00', $area, $luz, 'resuelto');

        $rep = $this->svc->reporte('2026-11-16', '2026-11-22', 'ambos', [], '2026-11-23');
        $html = (new \ReflectionMethod(EmailService::class, 'plantillaResumenTickets'))
            ->invoke(new EmailService(), 'Persona <i>Destino</i>', 'Resumen de la semana del 16/11 al 22/11/2026', $rep);

        foreach (['Ana Reservada', 'Quincho Reservado', 'Título reservado', 'Descripción reservada', '<b>rota</b>', '<i>Destino</i>'] as $privado) {
            $this->assertStringNotContainsString($privado, $html);
        }
        $this->assertStringContainsString('Luz &lt;b&gt;rota&lt;/b&gt;', $html);
        $this->assertStringContainsString('Persona &lt;i&gt;Destino&lt;/i&gt;', $html, 'el saludo es el nombre de quien recibe, escapado');
        $this->assertStringContainsString('Tapado', $html, 'R3 llega hasta Qué pasó');
        $this->assertStringContainsString('(sin detalle)', $html);
        $this->assertStringContainsString('/reportes/operaciones#tickets', $html);
        $this->assertStringContainsString('Comparado con el período anterior', $html);
        $this->assertStringContainsString('Hotel Uno', $html);
    }
}
