<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Services\EsquemaService;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * scripts/migrate-add-clasificacion-tickets.php (v7.29) sobre una base como la de la v7.28: `listas_opciones`
 * sin hotel_id, padre_id ni pide, con UNIQUE (lista, nombre), y la lista plana `ticket_tipo` de antes (más
 * una opción agregada «como desde Ajustes»). Al terminar, cada hotel tiene su clasificación, las opciones de
 * antes cuelgan apagadas de «Clasificación anterior» con su mismo id, y el esquema queda al día. Correrla de
 * nuevo no cambia nada, y con --hotel siembra solo un hotel nuevo. Datos sintéticos: ningún nombre de prod.
 */
final class MigracionClasificacionTicketsV729Test extends TestCase
{
    /** La lista plana `ticket_tipo` de la semilla pública de la v7.4, en su orden. */
    private const TIPOS_V74 = [
        'Luz o ampolleta', 'Fuga o problema de agua', 'Baño o WC', 'Electricidad o enchufe', 'TV o control',
        'Calefacción o aire', 'Cerradura o puerta', 'Mueble roto', 'Otro',
    ];

    /** Los permisos de la v7.29 que entrega la migración (cada bloque suma el suyo). */
    private const PERMISOS_NUEVOS = ['reportes.ver_tickets', 'reportes.ver_tickets_personas', 'reportes.recibir_tickets_correo'];

    private int $hotelA;
    private int $hotelB;
    private int $ticket;

    protected function setUp(): void
    {
        TestDatabase::recrear();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('hotel_a', 'Hotel A')");
        $this->hotelA = Database::lastInsertId();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('hotel_b', 'Hotel B')");
        $this->hotelB = Database::lastInsertId();

        // `listas_opciones` como en la v7.28 (SQLite no borra columnas ni cambia un UNIQUE: se rehace).
        $pdo = Database::pdo();
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec(
            "CREATE TABLE listas_opciones_v728 (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                lista       TEXT NOT NULL CHECK (lista IN (
                    'rechazo', 'saltar', 'reasignar', 'nota_recepcion', 'ticket_tipo', 'ticket_respuesta', 'sin_inspeccion', 'area_apoyo'
                )),
                nombre      TEXT NOT NULL,
                activo      INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
                orden       INTEGER NOT NULL DEFAULT 0,
                created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
                UNIQUE (lista, nombre)
            )"
        );
        $pdo->exec('INSERT INTO listas_opciones_v728 (id, lista, nombre, activo, orden, created_at)
                    SELECT id, lista, nombre, activo, orden, created_at FROM listas_opciones');
        $pdo->exec('DROP TABLE listas_opciones');
        $pdo->exec('ALTER TABLE listas_opciones_v728 RENAME TO listas_opciones');
        $pdo->exec('CREATE INDEX idx_listas_opciones_lista ON listas_opciones(lista, orden)');
        $pdo->exec('PRAGMA foreign_keys = ON');

        foreach (self::TIPOS_V74 as $i => $nombre) {
            Database::execute(
                "INSERT INTO listas_opciones (lista, nombre, activo, orden) VALUES ('ticket_tipo', ?, ?, ?)",
                [$nombre, $nombre === 'Otro' ? 0 : 1, $i + 1]
            );
        }
        Database::execute("INSERT INTO listas_opciones (lista, nombre, orden) VALUES ('ticket_tipo', 'Opción agregada en Ajustes', 10)");

        [$usuario] = TestDatabase::crearUsuario('11111111-1', 'Ana Prueba', 'Aseo');
        $banio = (int) Database::fetchColumn("SELECT id FROM listas_opciones WHERE lista = 'ticket_tipo' AND nombre = 'Baño o WC'");
        Database::execute(
            "INSERT INTO tickets (hotel_id, titulo, descripcion, prioridad, estado, levantado_por, tipo_id)
             VALUES (?, 'Baño o WC', 'Baño o WC', 'normal', 'abierto', ?, ?)",
            [$this->hotelA, $usuario, $banio]
        );
        $this->ticket = Database::lastInsertId();
        Database::execute("UPDATE permisos SET descripcion = 'Descripción vieja' WHERE codigo = 'listas.editar'");
        // Como en una base de antes de la v7.29: sin los permisos nuevos (la semilla de los tests ya los trae).
        foreach (self::PERMISOS_NUEVOS as $permiso) {
            Database::execute('DELETE FROM rol_permisos WHERE permiso_codigo = ?', [$permiso]);
            Database::execute('DELETE FROM permisos WHERE codigo = ?', [$permiso]);
        }
        EsquemaService::limpiarCache();
    }

    /** @param list<string> $argumentos */
    private function correrMigracion(array $argumentos = []): string
    {
        $argv = array_merge(['migrate-add-clasificacion-tickets.php'], $argumentos);
        ob_start();
        try {
            include dirname(__DIR__, 2) . '/scripts/migrate-add-clasificacion-tickets.php';
        } finally {
            $salida = (string) ob_get_clean();
        }
        EsquemaService::limpiarCache();
        return $salida;
    }

    /** @return list<string> las columnas de un índice UNIQUE de listas_opciones, por índice */
    private function uniques(): array
    {
        $salida = [];
        foreach (Database::fetchAll('PRAGMA index_list(listas_opciones)') as $indice) {
            if ((int) $indice['unique'] !== 1) {
                continue;
            }
            $columnas = array_column(Database::fetchAll('PRAGMA index_info(' . $indice['name'] . ')'), 'name');
            $salida[] = implode(',', $columnas);
        }
        sort($salida);
        return $salida;
    }

    /**
     * El árbol de un hotel como texto comparable: ruta, marca, activo y orden de cada nodo.
     *
     * @return list<string>
     */
    private function arbol(int $hotelId): array
    {
        $porId = [];
        foreach (Database::fetchAll("SELECT * FROM listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id = ? ORDER BY id", [$hotelId]) as $f) {
            $porId[(int) $f['id']] = $f;
        }
        $salida = [];
        foreach ($porId as $f) {
            $ruta = [$f['nombre']];
            $padre = (int) $f['padre_id'];
            while ($padre !== 0) {
                array_unshift($ruta, $porId[$padre]['nombre']);
                $padre = (int) $porId[$padre]['padre_id'];
            }
            $salida[] = implode(' › ', $ruta) . " | pide={$f['pide']} | activo={$f['activo']} | orden={$f['orden']}";
        }
        sort($salida);
        return $salida;
    }

    /** @return list<array<string, mixed>> las listas planas (todo lo que no es ticket_tipo) */
    private function listasPlanas(): array
    {
        return Database::fetchAll("SELECT id, lista, nombre, activo, orden FROM listas_opciones WHERE lista <> 'ticket_tipo' ORDER BY id");
    }

    public function testMigraYQuedaAlDia(): void
    {
        $this->assertFalse((new EsquemaService())->faltantes(true)['ok'], 'antes de migrar faltan las columnas');
        $planas = $this->listasPlanas();
        $viejas = Database::fetchAll("SELECT id, nombre, orden FROM listas_opciones WHERE lista = 'ticket_tipo' ORDER BY id");

        $salida = $this->correrMigracion();
        $this->assertStringContainsString('Migración completa', $salida);
        $esquema = (new EsquemaService())->faltantes(true);
        $this->assertTrue($esquema['ok'], 'faltan: ' . json_encode($esquema));

        $columnas = array_column(Database::fetchAll('PRAGMA table_info(listas_opciones)'), 'name');
        foreach (['hotel_id', 'padre_id', 'pide'] as $columna) {
            $this->assertContains($columna, $columnas);
        }
        $this->assertSame(['lista,hotel_id,padre_id,nombre'], $this->uniques(), 'el UNIQUE de 4 columnas, sin el de 2');
        $this->assertContains(
            'idx_listas_opciones_lista',
            array_column(Database::fetchAll('PRAGMA index_list(listas_opciones)'), 'name'),
            'la reconstrucción vuelve a crear el índice (lista, orden)'
        );
        try {
            Database::execute("INSERT INTO listas_opciones (lista, hotel_id, padre_id, nombre, pide) VALUES ('ticket_tipo', ?, 0, 'Con marca rara', 'cocina')", [$this->hotelA]);
            $this->fail('el CHECK de pide debía rechazar una marca que no es pieza ni area');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('CHECK', $e->getMessage());
        }

        // «Clasificación anterior»: común, apagada, con las 10 de antes debajo (mismo id, nombre y orden).
        $anterior = Database::fetchOne("SELECT * FROM listas_opciones WHERE lista = 'ticket_tipo' AND nombre = 'Clasificación anterior'");
        $this->assertNotNull($anterior);
        $this->assertSame([0, 0, 0], [(int) $anterior['hotel_id'], (int) $anterior['padre_id'], (int) $anterior['activo']]);
        $colgadas = Database::fetchAll('SELECT id, nombre, orden, activo FROM listas_opciones WHERE padre_id = ? ORDER BY id', [(int) $anterior['id']]);
        $this->assertSame(
            array_map(static fn(array $v): array => [$v['id'], $v['nombre'], $v['orden']], $viejas),
            array_map(static fn(array $c): array => [$c['id'], $c['nombre'], $c['orden']], $colgadas)
        );
        $this->assertSame(['0'], array_values(array_unique(array_map('strval', array_column($colgadas, 'activo')))), 'todas apagadas');
        $this->assertSame(
            (int) Database::fetchColumn("SELECT id FROM listas_opciones WHERE nombre = 'Baño o WC'"),
            (int) Database::fetchColumn('SELECT tipo_id FROM tickets WHERE id = ?', [$this->ticket]),
            'el ticket conserva su tipo'
        );

        foreach ([$this->hotelA, $this->hotelB] as $hotel) {
            $this->assertSame(86, (int) Database::fetchColumn(
                "SELECT COUNT(*) FROM listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id = ? AND activo = 1",
                [$hotel]
            ));
            $this->assertSame(['area', 'pieza'], array_column(Database::fetchAll(
                "SELECT pide FROM listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id = ? AND pide IS NOT NULL ORDER BY pide",
                [$hotel]
            ), 'pide'));
        }
        $this->assertSame($planas, $this->listasPlanas(), 'las otras listas quedan intactas');
        $this->assertSame([], Database::fetchAll('PRAGMA foreign_key_check'));
        $descripcion = (string) Database::fetchColumn("SELECT descripcion FROM permisos WHERE codigo = 'listas.editar'");
        $this->assertStringContainsString('la clasificación de los problemas de cada hotel', $descripcion);
    }

    public function testCorrerlaDosVecesNoCambiaNada(): void
    {
        $this->correrMigracion();
        $pieza = TestDatabase::nodoId($this->hotelA, 'Pieza');
        Database::execute("UPDATE listas_opciones SET nombre = 'Habitación' WHERE id = ?", [$pieza]);
        $tapado = TestDatabase::nodoId($this->hotelA, 'Habitación', 'Inodoro', 'Tapado');
        Database::execute('UPDATE listas_opciones SET activo = 0 WHERE id = ?', [$tapado]);
        $antes = Database::fetchAll('SELECT * FROM listas_opciones ORDER BY id');

        $salida = $this->correrMigracion();
        $this->assertStringContainsString('0 opciones nuevas', $salida);
        $this->assertSame($antes, Database::fetchAll('SELECT * FROM listas_opciones ORDER BY id'), 'ni duplica ni pisa');
        $this->assertSame(['lista,hotel_id,padre_id,nombre'], $this->uniques());
        $this->assertSame(1, (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id = ? AND pide = 'pieza'",
            [$this->hotelA]
        ), 'la «Pieza» renombrada no se duplica');
    }

    /**
     * En la ventana del deploy (entre el SQL y el ZIP), el editor viejo puede crear una opción plana con hotel 0:
     * volver a correr la migración la cuelga, apagada, de «Clasificación anterior» (dec. 25).
     */
    public function testVolverACorrerlaCuelgaUnaOpcionViejaCreadaDespues(): void
    {
        $this->correrMigracion();
        Database::execute("INSERT INTO listas_opciones (lista, nombre, activo, orden) VALUES ('ticket_tipo', 'Creada en la ventana', 1, 11)");
        $nueva = Database::lastInsertId();

        $this->correrMigracion();
        $anterior = (int) Database::fetchColumn("SELECT id FROM listas_opciones WHERE nombre = 'Clasificación anterior'");
        $fila = Database::fetchOne('SELECT padre_id, activo FROM listas_opciones WHERE id = ?', [$nueva]);
        $this->assertSame([$anterior, 0], [(int) $fila['padre_id'], (int) $fila['activo']]);
        $this->assertSame(1, (int) Database::fetchColumn("SELECT COUNT(*) FROM listas_opciones WHERE nombre = 'Clasificación anterior'"));
    }

    public function testUnHotelNuevoSeSiembraSinTocarLosOtros(): void
    {
        $this->correrMigracion();
        $inodoro = TestDatabase::nodoId($this->hotelA, 'Pieza', 'Inodoro');
        Database::execute("UPDATE listas_opciones SET nombre = 'WC' WHERE id = ?", [$inodoro]);
        Database::execute("UPDATE listas_opciones SET activo = 0 WHERE id = ?", [TestDatabase::nodoId($this->hotelA, 'Otro lugar')]);
        $listaA = $this->arbol($this->hotelA);
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('hotel_c', 'Hotel C')");
        $hotelC = Database::lastInsertId();

        $salida = $this->correrMigracion(['--hotel=hotel_c']);
        $this->assertStringContainsString('Solo se sembró la lista del hotel hotel_c', $salida);
        $this->assertSame(86, (int) Database::fetchColumn("SELECT COUNT(*) FROM listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id = ?", [$hotelC]));
        $this->assertSame($listaA, $this->arbol($this->hotelA), 'ni recrea «Inodoro» ni enciende «Otro lugar»');
    }

    public function testLaSemillaDeUnaBaseNuevaEsLaMismaQueLaMigracion(): void
    {
        $this->correrMigracion();
        $migrado = [$this->arbol($this->hotelA), $this->arbol($this->hotelB)];

        TestDatabase::recrear();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('hotel_a', 'Hotel A')");
        $a = Database::lastInsertId();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('hotel_b', 'Hotel B')");
        $b = Database::lastInsertId();
        TestDatabase::sembrarClasificacion();
        $this->assertSame($migrado, [$this->arbol($a), $this->arbol($b)]);
        $this->assertSame(0, (int) Database::fetchColumn("SELECT COUNT(*) FROM listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id = 0"), 'una base nueva no tiene «Clasificación anterior»');

        // Sin opciones de antes, la migración tampoco la crea.
        $this->correrMigracion();
        $this->assertSame(0, (int) Database::fetchColumn("SELECT COUNT(*) FROM listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id = 0"));
    }

    /**
     * Los permisos nuevos van a los roles que hoy tienen la capacidad, nunca por el nombre del rol:
     * reportes.ver_tickets y reportes.recibir_tickets_correo a quien tiene permisos.asignar_a_rol (dec. 1 y 9), y
     * reportes.ver_tickets_personas a quien tiene reportes.ver_supervisoras (dec. 2). Repetir no duplica.
     */
    public function testLosPermisosNuevosVanPorCapacidad(): void
    {
        Database::execute("INSERT INTO roles (nombre, descripcion, es_sistema) VALUES ('Gerencia renombrada', 'x', 0)");
        $gerencia = Database::lastInsertId();
        Database::execute("INSERT INTO rol_permisos (rol_id, permiso_codigo) VALUES (?, 'permisos.asignar_a_rol')", [$gerencia]);
        $roles = static fn(string $permiso): array => array_map('intval', array_column(Database::fetchAll(
            'SELECT rol_id FROM rol_permisos WHERE permiso_codigo = ? ORDER BY rol_id',
            [$permiso]
        ), 'rol_id'));

        $this->correrMigracion();
        $this->correrMigracion();
        $this->assertSame($roles('permisos.asignar_a_rol'), $roles('reportes.ver_tickets'));
        $this->assertContains($gerencia, $roles('reportes.ver_tickets'));
        $aseo = (int) Database::fetchColumn("SELECT id FROM roles WHERE nombre = 'Aseo'");
        $this->assertNotContains($aseo, $roles('reportes.ver_tickets'));
        $this->assertSame(1, (int) Database::fetchColumn("SELECT COUNT(*) FROM permisos WHERE codigo = 'reportes.ver_tickets'"));

        $this->assertSame($roles('reportes.ver_supervisoras'), $roles('reportes.ver_tickets_personas'));
        $this->assertNotSame([], $roles('reportes.ver_tickets_personas'));
        $this->assertNotContains($gerencia, $roles('reportes.ver_tickets_personas'), 'asignar permisos no basta para ver personas');
        $this->assertSame($roles('permisos.asignar_a_rol'), $roles('reportes.recibir_tickets_correo'));
    }

    public function testElUniqueDejaRepetirEntreHotelesYPadresPeroNoEntreHermanos(): void
    {
        $this->correrMigracion();
        $insertar = static fn(int $hotel, int $padre, string $nombre) => Database::execute(
            "INSERT INTO listas_opciones (lista, hotel_id, padre_id, nombre) VALUES ('ticket_tipo', ?, ?, ?)",
            [$hotel, $padre, $nombre]
        );
        $insertar($this->hotelA, 0, 'Lugar repetido');
        $insertar($this->hotelB, 0, 'Lugar repetido');
        $insertar($this->hotelA, TestDatabase::nodoId($this->hotelA, 'Recepción'), 'Dónde repetido');
        $insertar($this->hotelA, TestDatabase::nodoId($this->hotelA, 'Otro lugar'), 'Dónde repetido');
        $this->expectException(\PDOException::class);
        $insertar($this->hotelA, 0, 'Lugar repetido');
    }
}
