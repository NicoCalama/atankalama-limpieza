<?php

declare(strict_types=1);

/**
 * Migración v7.29: clasificación de problemas por hotel (Lugar › Dónde › Qué pasó), plan aprobado por
 * Nicolás el 24/11/2026. Ver docs/ajustes.md §2.3 y docs/deploy-cpanel.md §11.63.
 *
 * 1. `listas_opciones` suma `hotel_id`, `padre_id` y `pide` (al final, sin FK) y cambia su UNIQUE de
 *    (lista, nombre) a `uq_listas_opciones_ruta` (lista, hotel_id, padre_id, nombre): el mismo nombre
 *    puede repetirse en otro hotel o bajo otro padre.
 * 2. Siembra la lista de cada hotel (SemillaClasificacion::sentencias, la misma fuente que seed.php) y
 *    cuelga las opciones de antes de la v7.29 de «Clasificación anterior», común y apagada.
 * 3. Permisos nuevos por capacidad (cada bloque de la v7.29 suma el suyo) y la descripción nueva de
 *    `listas.editar`.
 *
 * Uso:
 *   php scripts/migrate-add-clasificacion-tickets.php                 # todo
 *   php scripts/migrate-add-clasificacion-tickets.php --hotel=<codigo>  # solo la lista de un hotel NUEVO
 *
 * Portable (SQLite dev + MariaDB prod) e idempotente: re-correrla enseguida no cambia nada. OJO: después de
 * editar las listas en Ajustes, re-correrla SIN --hotel vuelve a crear con su nombre de la semilla lo que se
 * haya renombrado (salvo los lugares fijos, que se reconocen por su marca). Para un hotel nuevo, siempre
 * --hotel=<codigo>. Sin `const` ni funciones de nivel superior: un test la incluye dos veces en el mismo proceso.
 * - MariaDB: un solo ALTER con IF EXISTS / IF NOT EXISTS (el mismo del SQL de prod).
 * - SQLite: ADD COLUMN de lo que falte y reconstrucción de la tabla desde su propio CREATE con el UNIQUE
 *   nuevo (SQLite no cambia un UNIQUE con ALTER), como migrate-add-sin-inspeccion.php.
 * En producción va el SQL que genera el modo --sql-prod (bloque G), no este script.
 */

// Solo consola: nunca debe poder ejecutarse abriendo su URL.
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../vendor/autoload.php';

use Atankalama\Limpieza\Core\Config;
use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Services\EsquemaService;
use Atankalama\Limpieza\Support\SemillaClasificacion;

Config::load(dirname(__DIR__));

$argumentos = array_slice($argv ?? [], 1);
$codigoHotel = null;
foreach ($argumentos as $argumento) {
    if (str_starts_with((string) $argumento, '--hotel=')) {
        $codigoHotel = substr((string) $argumento, strlen('--hotel='));
        continue;
    }
    // Un argumento mal escrito («--hotel inn», con espacio) no puede caer en el modo completo sin avisar.
    fwrite(STDERR, "Argumento desconocido: {$argumento}. Uso: php scripts/migrate-add-clasificacion-tickets.php [--hotel=<codigo>]\n");
    exit(1);
}
if ($codigoHotel !== null && Database::fetchOne('SELECT 1 FROM #__hoteles WHERE codigo = ?', [$codigoHotel]) === null) {
    fwrite(STDERR, "No existe el hotel «{$codigoHotel}». Créalo antes de sembrar su lista.\n");
    exit(1);
}

$driver  = Database::driver();
$esMaria = $driver === 'mysql' || $driver === 'mariadb';
$pdo     = Database::pdo();
$tabla   = Database::tabla('listas_opciones');

// ── 1. Columnas y UNIQUE ──────────────────────────────────────────────────────
if ($esMaria) {
    // $tabla es un nombre interno, no input de usuario: interpolar es seguro.
    $pdo->exec(
        "ALTER TABLE `{$tabla}`
            ADD COLUMN IF NOT EXISTS hotel_id INT NOT NULL DEFAULT 0,
            ADD COLUMN IF NOT EXISTS padre_id INT NOT NULL DEFAULT 0,
            ADD COLUMN IF NOT EXISTS pide VARCHAR(10) NULL CHECK (pide IN ('pieza', 'area')),
            DROP INDEX IF EXISTS uq_listas_opciones_nombre,
            ADD UNIQUE KEY IF NOT EXISTS uq_listas_opciones_ruta (lista, hotel_id, padre_id, nombre)"
    );
    echo "{$tabla}: columnas hotel_id, padre_id y pide, y UNIQUE uq_listas_opciones_ruta al día.\n";
} else {
    $columnas = array_column($pdo->query("PRAGMA table_info({$tabla})")->fetchAll(\PDO::FETCH_ASSOC), 'name');
    if ($columnas === []) {
        fwrite(STDERR, "No existe la tabla {$tabla}. ¿La BD está inicializada? Corre scripts/init-db.php primero.\n");
        exit(1);
    }
    $nuevas = [
        'hotel_id' => 'INTEGER NOT NULL DEFAULT 0',
        'padre_id' => 'INTEGER NOT NULL DEFAULT 0',
        'pide' => "TEXT CHECK (pide IN ('pieza', 'area'))",
    ];
    foreach ($nuevas as $columna => $definicion) {
        if (in_array($columna, $columnas, true)) {
            echo "{$tabla}.{$columna} ya existe — omito.\n";
            continue;
        }
        $pdo->exec("ALTER TABLE {$tabla} ADD COLUMN {$columna} {$definicion}");
        echo "{$tabla}.{$columna} agregada.\n";
    }

    // fetchAll sobre un statement temporal: no deja un cursor abierto sobre sqlite_master, que bloquearía
    // el DROP TABLE de la reconstrucción.
    $filas = $pdo->query(
        "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . $pdo->quote($tabla)
    )->fetchAll(\PDO::FETCH_COLUMN);
    $definicion = (string) ($filas[0] ?? '');
    $uniqueViejo = '/UNIQUE\s*\(\s*lista\s*,\s*nombre\s*\)/i';
    if (preg_match('/UNIQUE\s*\(\s*lista\s*,\s*hotel_id\s*,\s*padre_id\s*,\s*nombre\s*\)/i', $definicion) === 1) {
        echo "{$tabla} ya tiene el UNIQUE (lista, hotel_id, padre_id, nombre) — omito la reconstrucción.\n";
    } elseif (preg_match($uniqueViejo, $definicion) !== 1) {
        fwrite(STDERR, "No encontré el UNIQUE (lista, nombre) en el CREATE de {$tabla}. Recrea la base con scripts/init-db.php --fresh.\n");
        exit(1);
    } else {
        $nueva = $tabla . '_nueva';
        $nuevaDef = (string) preg_replace($uniqueViejo, 'UNIQUE (lista, hotel_id, padre_id, nombre)', $definicion, 1);
        $nuevaDef = (string) preg_replace('/^CREATE\s+TABLE\s+"?' . preg_quote($tabla, '/') . '"?/i', "CREATE TABLE {$nueva}", $nuevaDef, 1);
        $indices = $pdo->query(
            "SELECT sql FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL AND tbl_name = " . $pdo->quote($tabla)
        )->fetchAll(\PDO::FETCH_COLUMN);

        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        $pdo->exec($nuevaDef);
        $pdo->exec("INSERT INTO {$nueva} SELECT * FROM {$tabla}");
        $pdo->exec("DROP TABLE {$tabla}");
        $pdo->exec("ALTER TABLE {$nueva} RENAME TO {$tabla}");
        foreach ($indices as $sqlIndice) {
            $pdo->exec((string) $sqlIndice);
        }
        $pdo->commit();
        $pdo->exec('PRAGMA foreign_keys = ON');
        echo "Tabla {$tabla} reconstruida con el UNIQUE (lista, hotel_id, padre_id, nombre).\n";
    }
}

// ── 2 y 3. Semilla, «Clasificación anterior» y permisos ─────────────────────
// Database::transaction no anida: por eso las sentencias no abren transacción propia.
// Mapa permiso → capacidad: cada rol que hoy tiene la capacidad recibe el permiso (cada bloque de la
// v7.29 suma el suyo; los roles se eligen por permiso, nunca por nombre).
$permisosNuevos = [
    'reportes.ver_tickets' => 'permisos.asignar_a_rol', // dec. 1: parte en Admin; al resto se le asigna a mano
    'reportes.ver_tickets_personas' => 'reportes.ver_supervisoras', // dec. 2: quien ya ve KPIs por persona
    'reportes.recibir_tickets_correo' => 'permisos.asignar_a_rol', // dec. 9: parte en Admin
];
$catalogo = require __DIR__ . '/../database/seeds/permisos.php';

Database::transaction(static function () use ($codigoHotel, $permisosNuevos, $catalogo): void {
    $antes = (int) Database::fetchColumn("SELECT COUNT(*) FROM #__listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id <> 0");
    foreach (SemillaClasificacion::sentencias($codigoHotel) as $sql) {
        Database::execute($sql);
    }
    $despues = (int) Database::fetchColumn("SELECT COUNT(*) FROM #__listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id <> 0");
    echo 'Clasificación de problemas: ' . ($despues - $antes) . " opciones nuevas.\n";

    if ($codigoHotel !== null) {
        echo "Solo se sembró la lista del hotel {$codigoHotel}.\n";
        return;
    }

    foreach (SemillaClasificacion::sentenciasAnterior() as $sql) {
        Database::execute($sql);
    }
    $anterior = Database::fetchOne(
        "SELECT id FROM #__listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id = 0 AND padre_id = 0 AND nombre = ?",
        [SemillaClasificacion::ANTERIOR]
    );
    if ($anterior === null) {
        echo "No había opciones de antes de la v7.29: no se crea «" . SemillaClasificacion::ANTERIOR . "».\n";
    } else {
        $colgadas = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM #__listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id = 0 AND padre_id = ?",
            [(int) $anterior['id']]
        );
        echo "«" . SemillaClasificacion::ANTERIOR . "»: {$colgadas} opciones de antes, apagadas.\n";
    }

    foreach ($catalogo as [$codigo, $descripcion, $categoria, $scope]) {
        if (isset($permisosNuevos[$codigo])) {
            Database::execute(
                'INSERT OR IGNORE INTO #__permisos (codigo, descripcion, categoria, scope) VALUES (?, ?, ?, ?)',
                [$codigo, $descripcion, $categoria, $scope]
            );
        }
        if ($codigo === 'listas.editar') {
            Database::execute('UPDATE #__permisos SET descripcion = ? WHERE codigo = ?', [$descripcion, $codigo]);
        }
    }
    foreach ($permisosNuevos as $permiso => $capacidad) {
        $roles = Database::fetchAll(
            'SELECT DISTINCT r.id, r.nombre FROM #__roles r
               JOIN #__rol_permisos rp ON rp.rol_id = r.id
              WHERE rp.permiso_codigo = ?
              ORDER BY r.id',
            [$capacidad]
        );
        foreach ($roles as $rol) {
            $rolId = (int) $rol['id'];
            if (Database::fetchOne('SELECT 1 FROM #__rol_permisos WHERE rol_id = ? AND permiso_codigo = ?', [$rolId, $permiso]) === null) {
                Database::execute('INSERT INTO #__rol_permisos (rol_id, permiso_codigo) VALUES (?, ?)', [$rolId, $permiso]);
                echo "{$permiso} concedido al rol {$rol['nombre']}.\n";
            } else {
                echo "El rol {$rol['nombre']} ya tenía {$permiso}.\n";
            }
        }
    }
});

foreach (Database::fetchAll(
    "SELECT h.codigo, COUNT(o.id) AS n FROM #__hoteles h
       LEFT JOIN #__listas_opciones o ON o.lista = 'ticket_tipo' AND o.hotel_id = h.id
      GROUP BY h.id, h.codigo ORDER BY h.id"
) as $fila) {
    echo "  hotel {$fila['codigo']}: {$fila['n']} opciones en su clasificación.\n";
}

EsquemaService::limpiarCache();
$esquema = (new EsquemaService())->faltantes(true);
echo $esquema['ok'] ? "Esquema al día.\n" : "OJO: el verificador de esquema todavía encuentra faltantes.\n";
echo "Migración completa. Verifica con: php scripts/verificar-esquema.php\n";
echo "En producción no se corre este script: va el SQL generado con --sql-prod (docs/deploy-cpanel.md §11.63).\n";
