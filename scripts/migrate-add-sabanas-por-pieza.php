<?php

declare(strict_types=1);

/**
 * Migración v7.28: sábanas por pieza y cambio manual (pedido del 16/11/2026).
 *
 * 1. Agrega a `habitaciones` las columnas `sabanas_opcion_id`, `sabanas_opcion_hasta`, `sabanas_manual_pendiente`
 *    (NOT NULL DEFAULT 0) y `sabanas_manual_el` (sin FK ni índice, como toda columna agregada a una tabla existente).
 * 2. Crea la tabla `sabanas_opciones` («Cada N días») y, si está vacía, la siembra con 5 y 7 días.
 * 3. Agrega los permisos `habitaciones.gestionar_sabanas` (Supervisora, Recepción y Admin) y `sabanas.editar_opciones`
 *    (catálogo de opciones en Ajustes: Supervisora y Admin; Nicolás, 17/11/2026).
 *
 * Asignar por nombre de rol es solo para estos datos iniciales: el código nunca mira nombres de rol.
 * Portable (SQLite dev + MariaDB prod) e idempotente. En producción el mismo SQL va para phpMyAdmin en
 * docs/deploy-cpanel.md §11.61.
 */

// Solo consola: nunca debe poder ejecutarse abriendo su URL.
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../vendor/autoload.php';

use Atankalama\Limpieza\Core\Config;
use Atankalama\Limpieza\Core\Database;

Config::load(dirname(__DIR__));

$esMaria = in_array(Database::driver(), ['mysql', 'mariadb'], true);
$pdo = Database::pdo();
$tHab = Database::tabla('habitaciones');
$tOpciones = Database::tabla('sabanas_opciones');
$tUsuarios = Database::tabla('usuarios');

// ── 1. Columnas de habitaciones ──────────────────────────────────────────────
$columnas = $esMaria
    ? [
        'sabanas_opcion_id'        => 'INT NULL',
        'sabanas_opcion_hasta'     => 'VARCHAR(10) NULL',
        'sabanas_manual_pendiente' => 'TINYINT NOT NULL DEFAULT 0 CHECK (sabanas_manual_pendiente IN (0, 1))',
        'sabanas_manual_el'        => 'VARCHAR(10) NULL',
    ]
    : [
        'sabanas_opcion_id'        => 'INTEGER NULL',
        'sabanas_opcion_hasta'     => 'TEXT NULL',
        'sabanas_manual_pendiente' => 'INTEGER NOT NULL DEFAULT 0 CHECK (sabanas_manual_pendiente IN (0, 1))',
        'sabanas_manual_el'        => 'TEXT NULL',
    ];
foreach ($columnas as $columna => $tipo) {
    $existe = $esMaria
        ? Database::fetchOne(
            'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$tHab, $columna]
        ) !== null
        : in_array($columna, array_column(Database::fetchAll("PRAGMA table_info({$tHab})"), 'name'), true);
    if ($existe) {
        echo "habitaciones.{$columna} ya existía.\n";
    } else {
        $pdo->exec("ALTER TABLE {$tHab} ADD COLUMN {$columna} {$tipo}");
        echo "habitaciones.{$columna} agregada.\n";
    }
}

// ── 2. Catálogo de opciones ──────────────────────────────────────────────────
if ($esMaria) {
    $ahora = "(CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))";
    $pdo->exec("CREATE TABLE IF NOT EXISTS `{$tOpciones}` (
        id               INT AUTO_INCREMENT PRIMARY KEY,
        cada_n_dias      INT NOT NULL UNIQUE CHECK (cada_n_dias BETWEEN 1 AND 30),
        activo           TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
        creado_por       INT NULL,
        created_at       VARCHAR(30) NOT NULL DEFAULT {$ahora},
        updated_at       VARCHAR(30) NOT NULL DEFAULT {$ahora},
        FOREIGN KEY (creado_por) REFERENCES `{$tUsuarios}`(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} else {
    $ahora = "(strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))";
    $pdo->exec("CREATE TABLE IF NOT EXISTS {$tOpciones} (
        id               INTEGER PRIMARY KEY AUTOINCREMENT,
        cada_n_dias      INTEGER NOT NULL UNIQUE CHECK (cada_n_dias BETWEEN 1 AND 30),
        activo           INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
        creado_por       INTEGER,
        created_at       TEXT NOT NULL DEFAULT {$ahora},
        updated_at       TEXT NOT NULL DEFAULT {$ahora},
        FOREIGN KEY (creado_por) REFERENCES {$tUsuarios}(id) ON DELETE SET NULL
    )");
}
echo "Tabla {$tOpciones} lista.\n";

if ((int) Database::fetchColumn('SELECT COUNT(*) FROM #__sabanas_opciones') === 0) {
    foreach (require __DIR__ . '/../database/seeds/sabanas_opciones.php' as $n) {
        Database::execute('INSERT INTO #__sabanas_opciones (cada_n_dias) VALUES (?)', [$n]);
    }
    echo "Opciones de sábanas sembradas (5 y 7 días).\n";
} else {
    echo "Las opciones de sábanas ya tenían datos.\n";
}

// ── 3. Permiso ───────────────────────────────────────────────────────────────
$permisosNuevos = [
    'habitaciones.gestionar_sabanas' => ['Admin', 'Supervisora', 'Recepción'],
    'sabanas.editar_opciones'        => ['Admin', 'Supervisora'],
];
foreach (require __DIR__ . '/../database/seeds/permisos.php' as [$codigo, $descripcion, $categoria, $scope]) {
    if (isset($permisosNuevos[$codigo])) {
        Database::execute(
            'INSERT OR IGNORE INTO #__permisos (codigo, descripcion, categoria, scope) VALUES (?, ?, ?, ?)',
            [$codigo, $descripcion, $categoria, $scope]
        );
    }
}
foreach ($permisosNuevos as $permiso => $nombresRol) {
    foreach ($nombresRol as $nombreRol) {
        $rol = Database::fetchOne('SELECT id FROM #__roles WHERE nombre = ?', [$nombreRol]);
        if ($rol === null) {
            echo "No existe el rol {$nombreRol}: da {$permiso} desde Ajustes → Roles y Permisos a quien corresponda.\n";
        } elseif (Database::fetchOne('SELECT 1 FROM #__rol_permisos WHERE rol_id = ? AND permiso_codigo = ?', [(int) $rol['id'], $permiso]) === null) {
            Database::execute('INSERT INTO #__rol_permisos (rol_id, permiso_codigo) VALUES (?, ?)', [(int) $rol['id'], $permiso]);
            echo "{$permiso} concedido al rol {$nombreRol}.\n";
        } else {
            echo "El rol {$nombreRol} ya tenía {$permiso}.\n";
        }
    }
}

echo "Migración completa. Verifica con: php scripts/verificar-esquema.php\n";
