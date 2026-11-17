<?php

declare(strict_types=1);

/**
 * Migración v7.28: conteo de toallas (pedido del 16/11/2026).
 *
 * 1. Agrega `revisiones_entrega.toallas` (las que Recepción deja al aprobar la pre-entrega) y
 *    `auditorias.toallas_recuperadas` (las que la supervisora recupera al inspeccionar). Sin FK ni índice.
 * 2. Crea `toallas_adicionales` (las que Recepción entrega aparte, desde el menú de la tarjeta).
 * 3. Agrega los permisos `toallas.registrar_adicionales` (Recepción y Admin) y `toallas.registrar_recuperadas`
 *    (Supervisora y Admin).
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
$tUsuarios = Database::tabla('usuarios');
$tToallas = Database::tabla('toallas_adicionales');

// ── 1. Columnas ──────────────────────────────────────────────────────────────
$columnas = [
    ['revisiones_entrega', 'toallas'],
    ['auditorias', 'toallas_recuperadas'],
];
foreach ($columnas as [$tablaBase, $columna]) {
    $tabla = Database::tabla($tablaBase);
    $existe = $esMaria
        ? Database::fetchOne(
            'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$tabla, $columna]
        ) !== null
        : in_array($columna, array_column(Database::fetchAll("PRAGMA table_info({$tabla})"), 'name'), true);
    if ($existe) {
        echo "{$tablaBase}.{$columna} ya existía.\n";
    } else {
        $pdo->exec("ALTER TABLE {$tabla} ADD COLUMN {$columna} " . ($esMaria ? 'INT NULL' : 'INTEGER NULL'));
        echo "{$tablaBase}.{$columna} agregada.\n";
    }
}

// ── 2. Tabla toallas_adicionales ─────────────────────────────────────────────
if ($esMaria) {
    $ahora = "(CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))";
    $pdo->exec("CREATE TABLE IF NOT EXISTS `{$tToallas}` (
        id INT AUTO_INCREMENT PRIMARY KEY,
        habitacion_id INT NOT NULL,
        cantidad INT NOT NULL CHECK (cantidad BETWEEN 1 AND 50),
        usuario_id INT NULL,
        idempotency_key VARCHAR(64) NULL,
        created_at VARCHAR(30) NOT NULL DEFAULT {$ahora},
        UNIQUE KEY idx_toallas_adicionales_idem (idempotency_key),
        KEY idx_toallas_adicionales_created (created_at),
        KEY idx_toallas_adicionales_hab (habitacion_id, created_at),
        FOREIGN KEY (habitacion_id) REFERENCES `{$tHab}`(id) ON DELETE RESTRICT,
        FOREIGN KEY (usuario_id) REFERENCES `{$tUsuarios}`(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} else {
    $ahora = "(strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))";
    $pdo->exec("CREATE TABLE IF NOT EXISTS {$tToallas} (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        habitacion_id INTEGER NOT NULL,
        cantidad INTEGER NOT NULL CHECK (cantidad BETWEEN 1 AND 50),
        usuario_id INTEGER,
        idempotency_key TEXT,
        created_at TEXT NOT NULL DEFAULT {$ahora},
        FOREIGN KEY (habitacion_id) REFERENCES {$tHab}(id) ON DELETE RESTRICT,
        FOREIGN KEY (usuario_id) REFERENCES {$tUsuarios}(id) ON DELETE SET NULL
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_toallas_adicionales_created ON {$tToallas}(created_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_toallas_adicionales_hab ON {$tToallas}(habitacion_id, created_at)");
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_toallas_adicionales_idem ON {$tToallas}(idempotency_key)");
}
echo "Tabla {$tToallas} lista.\n";

// ── 3. Permisos ──────────────────────────────────────────────────────────────
$permisosNuevos = [
    'toallas.registrar_adicionales' => ['Admin', 'Recepción'],
    'toallas.registrar_recuperadas' => ['Admin', 'Supervisora'],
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
