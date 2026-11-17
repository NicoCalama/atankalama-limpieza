<?php

declare(strict_types=1);

/**
 * Migración v7.28: el hotel INN pasa a llamarse «Atan INN» (antes «Atankalama INN»).
 *
 * Solo cambia hoteles.nombre del hotel con código 'inn' si todavía tiene uno de los nombres viejos; el código, el
 * id y Cloudbeds no cambian. Los textos fijos de las pantallas cambian en el código de la v7.28.
 * El nombre que se manda al sistema de Novedades NO depende de esta fila (NovedadesSyncService::HOTEL_A_NOMBRE).
 *
 * Portable (SQLite dev + MariaDB prod) e idempotente: seguro de correr varias veces.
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

$cambiadas = Database::execute(
    "UPDATE #__hoteles SET nombre = 'Atan INN' WHERE codigo = 'inn' AND nombre IN ('Atankalama INN', 'Atankalama Inn')"
);
$actual = Database::fetchColumn("SELECT nombre FROM #__hoteles WHERE codigo = 'inn'");

if ($actual === null || $actual === false) {
    echo "No hay hotel con código 'inn': nada que cambiar.\n";
} elseif ($cambiadas > 0) {
    echo "Hotel INN renombrado a «Atan INN».\n";
} else {
    echo "El hotel INN ya se llama «{$actual}»: sin cambios.\n";
}

echo "Migración completa.\n";
