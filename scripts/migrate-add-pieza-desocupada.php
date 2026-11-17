<?php

declare(strict_types=1);

/**
 * Migración v7.28: «Pieza desocupada» (pedido del 16/11/2026).
 *
 * 1. Agrega `habitaciones.desocupada_at` y `habitaciones.desocupada_por` (sin FK ni índice, como toda columna
 *    agregada a una tabla existente).
 * 2. Agrega los permisos `habitaciones.marcar_desocupada` (Recepción y Admin) y `habitaciones.ver_desocupada`
 *    (Admin, Supervisora, Recepción, Aseo y Apoyo: todos los que hoy ven tarjetas de piezas).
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
$tHab = Database::tabla('habitaciones');

// ── 1. Columnas ──────────────────────────────────────────────────────────────
$columnas = $esMaria
    ? ['desocupada_at' => 'VARCHAR(30) NULL', 'desocupada_por' => 'INT NULL']
    : ['desocupada_at' => 'TEXT NULL', 'desocupada_por' => 'INTEGER NULL'];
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
        Database::pdo()->exec("ALTER TABLE {$tHab} ADD COLUMN {$columna} {$tipo}");
        echo "habitaciones.{$columna} agregada.\n";
    }
}

// ── 2. Permiso ───────────────────────────────────────────────────────────────
// Marcar: Recepción. Ver (el número rojo): por defecto, todos los roles que ven tarjetas de piezas; se ajusta en
// Ajustes → Roles y Permisos (Nicolás pidió los dos permisos el 17/11/2026).
$permisosNuevos = [
    'habitaciones.marcar_desocupada' => ['Admin', 'Recepción'],
    'habitaciones.ver_desocupada'    => ['Admin', 'Supervisora', 'Recepción', 'Aseo', 'Apoyo'],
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
