<?php

declare(strict_types=1);

// Solo consola: nunca debe poder ejecutarse abriendo su URL.
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../vendor/autoload.php';

use Atankalama\Limpieza\Core\Config;
use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Services\PasswordService;
use Atankalama\Limpieza\Support\SemillaClasificacion;

Config::load(dirname(__DIR__));

$seedDir = dirname(__DIR__) . '/database/seeds';

echo "Cargando seeders...\n\n";

Database::transaction(function () use ($seedDir) {
    seedPermisos($seedDir);
    seedRoles($seedDir);
    seedCatalogos($seedDir);
    seedMotivosRevisionEntrega($seedDir);
    seedListasOpciones($seedDir);
    seedClasificacionTickets();
    seedSabanasOpciones($seedDir);
    seedChecklistTemplates($seedDir);
    seedAdminInicial();
});

echo "\nSeeders completados.\n";

function seedPermisos(string $seedDir): void
{
    $permisos = require $seedDir . '/permisos.php';
    $sql = 'INSERT OR IGNORE INTO #__permisos (codigo, descripcion, categoria, scope) VALUES (?, ?, ?, ?)';
    foreach ($permisos as [$codigo, $descripcion, $categoria, $scope]) {
        Database::execute($sql, [$codigo, $descripcion, $categoria, $scope]);
    }
    echo "  permisos: " . count($permisos) . " insertados (INSERT OR IGNORE)\n";
}

function seedRoles(string $seedDir): void
{
    $roles = require $seedDir . '/roles.php';
    $todosLosPermisos = Database::fetchAll('SELECT codigo FROM #__permisos');
    $codigosTodos = array_column($todosLosPermisos, 'codigo');

    foreach ($roles as $rol) {
        $existente = Database::fetchOne('SELECT id FROM #__roles WHERE nombre = ?', [$rol['nombre']]);

        if ($existente === null) {
            Database::execute(
                'INSERT INTO #__roles (nombre, descripcion, es_sistema) VALUES (?, ?, ?)',
                [$rol['nombre'], $rol['descripcion'], $rol['es_sistema']]
            );
            $rolId = Database::lastInsertId();
            echo "  rol creado: {$rol['nombre']} (id={$rolId})\n";
        } else {
            $rolId = (int) $existente['id'];
            echo "  rol ya existía: {$rol['nombre']} (id={$rolId})\n";
        }

        // '__ALL__' = todo el catálogo, incluidos los permisos de marca: el Admin no es personal de aseo
        // (fuera de los KPIs y del reparto automático, 04/10/2026).
        $permisos = $rol['permisos'] === '__ALL__' ? $codigosTodos : $rol['permisos'];
        foreach ($permisos as $codigo) {
            Database::execute(
                'INSERT OR IGNORE INTO #__rol_permisos (rol_id, permiso_codigo) VALUES (?, ?)',
                [$rolId, $codigo]
            );
        }
        echo "    permisos asignados: " . count($permisos) . "\n";
    }
}

function seedCatalogos(string $seedDir): void
{
    $c = require $seedDir . '/catalogos.php';

    foreach ($c['hoteles'] as $hotel) {
        Database::execute(
            'INSERT OR IGNORE INTO #__hoteles (codigo, nombre, cloudbeds_property_id) VALUES (?, ?, ?)',
            [$hotel['codigo'], $hotel['nombre'], $hotel['cloudbeds_property_id']]
        );
    }
    echo "  hoteles: " . count($c['hoteles']) . "\n";

    foreach ($c['turnos'] as $turno) {
        Database::execute(
            'INSERT OR IGNORE INTO #__turnos (nombre, hora_inicio, hora_fin) VALUES (?, ?, ?)',
            [$turno['nombre'], $turno['hora_inicio'], $turno['hora_fin']]
        );
    }
    echo "  turnos: " . count($c['turnos']) . "\n";

    foreach ($c['tipos_habitacion'] as $tipo) {
        Database::execute(
            'INSERT OR IGNORE INTO #__tipos_habitacion (nombre, descripcion) VALUES (?, ?)',
            [$tipo['nombre'], $tipo['descripcion']]
        );
    }
    echo "  tipos_habitacion: " . count($c['tipos_habitacion']) . "\n";

    foreach ($c['alertas_config'] as $cfg) {
        Database::execute(
            'INSERT OR IGNORE INTO #__alertas_config (clave, valor, descripcion) VALUES (?, ?, ?)',
            [$cfg['clave'], $cfg['valor'], $cfg['descripcion']]
        );
    }
    echo "  alertas_config: " . count($c['alertas_config']) . "\n";

    foreach ($c['cloudbeds_config'] as $cfg) {
        Database::execute(
            'INSERT OR IGNORE INTO #__cloudbeds_config (clave, valor, descripcion) VALUES (?, ?, ?)',
            [$cfg['clave'], $cfg['valor'], $cfg['descripcion']]
        );
    }
    echo "  cloudbeds_config: " . count($c['cloudbeds_config']) . "\n";
}

/** Motivos iniciales de un NO en la revisión de entrega (nombre UNIQUE: re-correr no duplica). */
function seedMotivosRevisionEntrega(string $seedDir): void
{
    $motivos = require $seedDir . '/motivos_revision_entrega.php';
    foreach ($motivos as $i => $nombre) {
        Database::execute('INSERT OR IGNORE INTO #__motivos_revision_entrega (nombre, orden) VALUES (?, ?)', [$nombre, $i + 1]);
    }
    echo "  motivos_revision_entrega: " . count($motivos) . "\n";
}

/**
 * Opciones iniciales de las listas PLANAS de selección (v7.3). Su UNIQUE (lista, hotel_id, padre_id,
 * nombre) con hotel y padre en 0: re-correr no duplica. La clasificación de tickets va aparte.
 */
function seedListasOpciones(string $seedDir): void
{
    $listas = require $seedDir . '/listas_opciones.php';
    $total = 0;
    foreach ($listas as $lista => $opciones) {
        foreach ($opciones as $i => $nombre) {
            Database::execute(
                'INSERT OR IGNORE INTO #__listas_opciones (lista, nombre, orden) VALUES (?, ?, ?)',
                [$lista, $nombre, $i + 1]
            );
            $total++;
        }
    }
    echo "  listas_opciones: " . $total . "\n";
}

/**
 * v7.29: la clasificación de problemas de cada hotel (Lugar › Dónde › Qué pasó), con la misma semilla que
 * la migración y el SQL de prod. Re-correr no duplica (cada sentencia lleva su NOT EXISTS).
 */
function seedClasificacionTickets(): void
{
    foreach (SemillaClasificacion::sentencias() as $sql) {
        Database::execute($sql);
    }
    foreach (Database::fetchAll(
        "SELECT h.codigo, COUNT(o.id) AS n FROM #__hoteles h
           LEFT JOIN #__listas_opciones o ON o.lista = 'ticket_tipo' AND o.hotel_id = h.id
          GROUP BY h.id, h.codigo ORDER BY h.id"
    ) as $fila) {
        echo "  clasificación de tickets, hotel {$fila['codigo']}: {$fila['n']} opciones\n";
    }
}

/** v7.28: opciones «Cada N días» de sábanas por pieza (5 y 7). */
function seedSabanasOpciones(string $seedDir): void
{
    $dias = require $seedDir . '/sabanas_opciones.php';
    foreach ($dias as $n) {
        Database::execute('INSERT OR IGNORE INTO #__sabanas_opciones (cada_n_dias) VALUES (?)', [$n]);
    }
    echo "  sabanas_opciones: " . count($dias) . "\n";
}

function seedChecklistTemplates(string $seedDir): void
{
    $checklists = require $seedDir . '/checklists.php';
    $items = $checklists['template_default_items'];

    $tipos = Database::fetchAll('SELECT id, nombre FROM #__tipos_habitacion ORDER BY id');
    $creados = 0;
    $reusados = 0;

    foreach ($tipos as $tipo) {
        // El tipo "Área común" no lleva template estándar: cada espacio define su propio checklist
        // desde la pantalla de áreas comunes (habitacion_id != NULL). Ver docs/areas-comunes.md
        if ($tipo['nombre'] === 'Área común') {
            continue;
        }

        $existente = Database::fetchOne(
            'SELECT id FROM #__checklists_template WHERE tipo_habitacion_id = ? AND activo = 1',
            [$tipo['id']]
        );

        if ($existente !== null) {
            $reusados++;
            continue;
        }

        Database::execute(
            'INSERT INTO #__checklists_template (tipo_habitacion_id, nombre) VALUES (?, ?)',
            [$tipo['id'], 'Checklist estándar — ' . $tipo['nombre']]
        );
        $templateId = Database::lastInsertId();
        // El template sembrado es la v1 de su propia raíz (ver plan.md §8.6, copy-on-write).
        Database::execute('UPDATE #__checklists_template SET raiz_id = ?, version = 1 WHERE id = ?', [$templateId, $templateId]);

        foreach ($items as $item) {
            Database::execute(
                'INSERT INTO #__items_checklist (template_id, orden, descripcion, obligatorio, es_cambio_sabanas) VALUES (?, ?, ?, ?, ?)',
                [$templateId, $item['orden'], $item['descripcion'], $item['obligatorio'], $item['es_cambio_sabanas'] ?? 0]
            );
        }
        $creados++;
    }

    echo "  checklists_template: {$creados} creados, {$reusados} ya existían (" . count($items) . " items c/u)\n";
}

function seedAdminInicial(): void
{
    $rutAdmin = '11111111-1';
    $existe = Database::fetchOne('SELECT id FROM #__usuarios WHERE rut = ?', [$rutAdmin]);
    if ($existe !== null) {
        echo "  admin inicial ya existía (rut={$rutAdmin}, id={$existe['id']})\n";
        return;
    }

    // Contraseña temporal al azar (se imprime una sola vez abajo y se exige cambiarla en el
    // primer login). Nunca una fija en el código: el seed vive en git (regla 1 de CLAUDE.md).
    $passwordService  = new PasswordService();
    $passwordTemporal = $passwordService->generarTemporal();
    $hash             = $passwordService->hash($passwordTemporal);

    Database::execute(
        'INSERT INTO #__usuarios (rut, nombre, email, password_hash, requiere_cambio_pwd, activo, hotel_default) VALUES (?, ?, ?, ?, 1, 1, ?)',
        [$rutAdmin, 'Nicolás Campos', 'nicolas@atankalama.cl', $hash, 'ambos']
    );
    $usuarioId = Database::lastInsertId();

    $rolAdmin = Database::fetchOne('SELECT id FROM #__roles WHERE nombre = ?', ['Admin']);
    Database::execute(
        'INSERT INTO #__usuarios_roles (usuario_id, rol_id) VALUES (?, ?)',
        [$usuarioId, (int) $rolAdmin['id']]
    );

    Database::execute(
        'INSERT INTO #__contrasenas_temporales (usuario_id, motivo) VALUES (?, ?)',
        [$usuarioId, 'creacion']
    );

    echo "  admin inicial creado:\n";
    echo "    RUT: {$rutAdmin}\n";
    echo "    Contraseña temporal: {$passwordTemporal}\n";
    echo "    (cámbiala en el primer login)\n";
}
