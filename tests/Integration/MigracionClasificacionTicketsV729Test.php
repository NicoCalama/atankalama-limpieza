<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Services\EsquemaService;
use Atankalama\Limpieza\Support\SemillaClasificacion;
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

    // ── --sql-prod (bloque G): el SQL de producción, generado sin tocar la base ──

    /** Lo que cambiaría si el modo --sql-prod tocara la base de los tests. */
    private function fotoBase(): array
    {
        return [
            Database::fetchAll('PRAGMA table_info(listas_opciones)'),
            Database::fetchAll('SELECT * FROM listas_opciones ORDER BY id'),
            Database::fetchAll('SELECT * FROM permisos ORDER BY codigo'),
            Database::fetchAll('SELECT * FROM rol_permisos ORDER BY rol_id, permiso_codigo'),
            Database::fetchAll('SELECT * FROM tickets ORDER BY id'),
            (int) Database::fetchColumn('SELECT COUNT(*) FROM audit_log'),
        ];
    }

    /** @return array{0: string, 1: string} el SQL generado y la salida del script */
    private function generarSqlProd(string $extra): array
    {
        $dir = sys_get_temp_dir() . '/v729-sqlprod-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $sql = $dir . '/limpieza-v729.sql';
        try {
            if ($extra === '') {
                file_put_contents($dir . '/ids.txt', "# ids sintéticos\n7, 3\n900001\n3\n");
                $extra = '--tickets-prueba=' . $dir . '/ids.txt';
            }
            $salida = $this->correrMigracion(['--sql-prod=' . $sql, $extra]);
            return [(string) file_get_contents($sql), $salida];
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    /** @return list<string> las sentencias de un bloque del SQL generado («A» … «E») */
    private static function bloque(string $sql, string $letra): array
    {
        preg_match('/^-- ' . $letra . '\) [^\n]*\n(.*?)(?:\n\n|\n?\z)/ms', $sql, $b);
        return array_values(array_filter(array_map('trim', explode(";\n", ($b[1] ?? '') . "\n"))));
    }

    public function testSqlProdSaleCompletoEnOrdenYSinTocarLaBase(): void
    {
        $antes = $this->fotoBase();
        [$sql, $salida] = $this->generarSqlProd('');
        $this->assertSame($antes, $this->fotoBase(), 'el modo --sql-prod no toca ninguna base');
        $this->assertStringContainsString('3 tickets de prueba', $salida);

        $this->assertStringStartsNotWith("\xEF\xBB\xBF", $sql);
        $this->assertStringNotContainsString("\r", $sql);
        $this->assertStringNotContainsString('#__', $sql);
        $this->assertDoesNotMatchRegularExpression('/INSERT\s+OR\b/i', $sql);
        $this->assertStringContainsString("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;\n", $sql);
        // Toda tabla lleva la base escrita (sin ella, phpMyAdmin da #1044/#1109).
        preg_match_all('/(\S*)limpieza_[a-z_]+/', $sql, $m);
        $this->assertNotSame([], $m[1]);
        foreach ($m[1] as $delante) {
            $this->assertStringEndsWith('cat6852_australia.', $delante);
        }

        // Los bloques en orden: A, C, B, D, E.
        preg_match_all('/^-- ([A-E])\) /m', $sql, $m);
        $this->assertSame(['A', 'C', 'B', 'D', 'E'], $m[1]);

        $alter = self::bloque($sql, 'A');
        $this->assertCount(1, $alter);
        foreach ([
            'ALTER TABLE cat6852_australia.limpieza_listas_opciones',
            'ADD COLUMN IF NOT EXISTS hotel_id INT NOT NULL DEFAULT 0',
            'ADD COLUMN IF NOT EXISTS padre_id INT NOT NULL DEFAULT 0',
            "ADD COLUMN IF NOT EXISTS pide VARCHAR(10) NULL CHECK (pide IN ('pieza', 'area'))",
            'DROP INDEX IF EXISTS uq_listas_opciones_nombre',
            'ADD UNIQUE KEY IF NOT EXISTS uq_listas_opciones_ruta (lista, hotel_id, padre_id, nombre)',
        ] as $parte) {
            $this->assertStringContainsString($parte, $alter[0]);
        }
        $this->assertStringNotContainsString('MODIFY', $sql);

        // C: la misma semilla que dev y tests (86 nodos); B: las 2 de «Clasificación anterior».
        $c = self::bloque($sql, 'C');
        $this->assertCount(86, $c);
        $this->assertCount(count(SemillaClasificacion::sentencias()), $c);
        foreach ($c as $s) {
            $this->assertStringStartsWith('INSERT INTO cat6852_australia.limpieza_listas_opciones ', $s);
        }
        $b = self::bloque($sql, 'B');
        $this->assertCount(2, $b);
        $this->assertStringStartsWith('INSERT INTO cat6852_australia.limpieza_listas_opciones ', $b[0]);
        $this->assertStringStartsWith('UPDATE cat6852_australia.limpieza_listas_opciones ', $b[1]);

        // D: las descripciones exactas de permisos.php, sin INSERT IGNORE (esconde errores de FK).
        $d = self::bloque($sql, 'D');
        $this->assertCount(7, $d);
        $textoD = implode("\n", $d);
        $catalogo = require dirname(__DIR__, 2) . '/database/seeds/permisos.php';
        foreach ($catalogo as [$codigo, $descripcion]) {
            if (in_array($codigo, [...self::PERMISOS_NUEVOS, 'listas.editar'], true)) {
                $this->assertStringContainsString("'" . str_replace("'", "''", $descripcion) . "'", $textoD, $codigo);
            }
        }
        $this->assertStringNotContainsString('IGNORE', $sql);
        $this->assertStringNotContainsString('limpieza_roles', $sql, 'no nombra roles: van por capacidad');

        // E: los ids del archivo (sin repetir, en orden); primero la fila de audit_log y después el UPDATE.
        $e = self::bloque($sql, 'E');
        $this->assertCount(2, $e);
        $this->assertStringStartsWith('INSERT INTO cat6852_australia.limpieza_audit_log ', $e[0]);
        $this->assertStringContainsString("'ticket.mover_a_prueba'", $e[0]);
        $this->assertStringStartsWith('UPDATE cat6852_australia.limpieza_tickets t', $e[1]);
        $this->assertStringContainsString('p.es_prueba = 1', $e[1]);
        $this->assertStringContainsString('SET t.habitacion_id = p.id', $e[1]);
        $this->assertStringNotContainsString('updated_at', $e[1]);
        foreach ($e as $s) {
            $this->assertStringContainsString('t.id IN (3,7,900001)', $s);
        }
        // Los prechecks 7 y 7b van comentados.
        $this->assertMatchesRegularExpression('/^-- Precheck 7 /m', $sql);
        $this->assertMatchesRegularExpression('/^-- Precheck 7b /m', $sql);
    }

    public function testSqlProdConHotelTraeSoloLaListaDeEseHotel(): void
    {
        $antes = $this->fotoBase();
        [$sql] = $this->generarSqlProd('--hotel=hotel_b');
        $this->assertSame($antes, $this->fotoBase());
        preg_match_all('/^-- ([A-E])\) /m', $sql, $m);
        $this->assertSame(['C'], $m[1]);
        $this->assertSame(86, substr_count($sql, "AND h.codigo = 'hotel_b'"));
        $this->assertStringNotContainsString('ticket.mover_a_prueba', $sql);
        $this->assertStringNotContainsString('Precheck', $sql);
    }

    public function testSqlProdSinElArchivoDeIdsFalla(): void
    {
        $sql = sys_get_temp_dir() . '/v729-sin-ids-' . bin2hex(random_bytes(4)) . '.sql';
        $comando = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/migrate-add-clasificacion-tickets.php')
            . ' ' . escapeshellarg('--sql-prod=' . $sql) . ' 2>&1';
        exec($comando, $salida, $codigo);
        $this->assertSame(1, $codigo);
        $this->assertStringContainsString('--tickets-prueba', implode("\n", $salida));
        $this->assertFileDoesNotExist($sql);
    }
}
