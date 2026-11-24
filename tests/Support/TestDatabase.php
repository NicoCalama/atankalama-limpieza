<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Support;

use Atankalama\Limpieza\Core\Config;
use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Services\EsquemaService;
use Atankalama\Limpieza\Services\PasswordService;
use Atankalama\Limpieza\Support\SemillaClasificacion;

final class TestDatabase
{
    /**
     * Recrea la BD de tests desde cero: borra archivo, aplica schema, siembra mínimos.
     */
    public static function recrear(): void
    {
        Database::reset();

        $dbPath = Config::basePath() . DIRECTORY_SEPARATOR . Config::get('DB_PATH', 'database/test.db');
        foreach ([$dbPath, $dbPath . '-journal', $dbPath . '-wal', $dbPath . '-shm'] as $f) {
            if (file_exists($f)) {
                @unlink($f);
            }
        }

        $schema = file_get_contents(Config::basePath() . '/docs/database-schema.sql');
        if ($schema === false) {
            throw new \RuntimeException('No se pudo leer docs/database-schema.sql');
        }
        Database::pdo()->exec($schema);

        // El verificador de esquema cachea su resultado por proceso: al recrear la base
        // ese cache queda viejo y arrastra el estado de un test al siguiente.
        EsquemaService::limpiarCache();

        self::sembrarMinimos();
    }

    /**
     * Siembra: permisos, 4 roles con sus permisos, y un admin de prueba.
     */
    private static function sembrarMinimos(): void
    {
        $seedDir = Config::basePath() . '/database/seeds';
        $permisos = require $seedDir . '/permisos.php';
        $roles = require $seedDir . '/roles.php';

        foreach ($permisos as [$codigo, $descripcion, $categoria, $scope]) {
            Database::execute(
                'INSERT OR IGNORE INTO #__permisos (codigo, descripcion, categoria, scope) VALUES (?, ?, ?, ?)',
                [$codigo, $descripcion, $categoria, $scope]
            );
        }

        $todos = array_column(Database::fetchAll('SELECT codigo FROM #__permisos'), 'codigo');

        foreach ($roles as $rol) {
            Database::execute(
                'INSERT INTO #__roles (nombre, descripcion, es_sistema) VALUES (?, ?, ?)',
                [$rol['nombre'], $rol['descripcion'], $rol['es_sistema']]
            );
            $rolId = Database::lastInsertId();
            // Igual que scripts/seed.php: '__ALL__' = todo el catálogo, incluidos los permisos de marca
            // (el Admin no es personal de aseo: fuera de los KPIs y del reparto, 04/10/2026).
            $permisosRol = $rol['permisos'] === '__ALL__' ? $todos : $rol['permisos'];
            foreach ($permisosRol as $codigo) {
                Database::execute(
                    'INSERT INTO #__rol_permisos (rol_id, permiso_codigo) VALUES (?, ?)',
                    [$rolId, $codigo]
                );
            }
        }

        // Listas de selección (v7.3): igual que scripts/seed.php. Rechazar, saltar y reasignar exigen
        // una opción activa, así que toda base de prueba nace con las iniciales. La clasificación de
        // tickets (v7.29) es por hotel: cada test la siembra después de crear sus hoteles
        // (sembrarClasificacion()).
        foreach (require $seedDir . '/listas_opciones.php' as $lista => $opciones) {
            foreach ($opciones as $i => $nombre) {
                Database::execute(
                    'INSERT INTO #__listas_opciones (lista, nombre, orden) VALUES (?, ?, ?)',
                    [$lista, $nombre, $i + 1]
                );
            }
        }

        // Opciones de sábanas por pieza (v7.28): igual que scripts/seed.php.
        foreach (require $seedDir . '/sabanas_opciones.php' as $n) {
            Database::execute('INSERT INTO #__sabanas_opciones (cada_n_dias) VALUES (?)', [$n]);
        }
    }

    /** Id de una opción de lista sembrada (v7.3), para los tests que rechazan, saltan o reasignan. */
    public static function opcionId(string $lista, string $nombre): int
    {
        $id = Database::fetchColumn(
            'SELECT id FROM #__listas_opciones WHERE lista = ? AND nombre = ? AND hotel_id = 0 AND padre_id = 0',
            [$lista, $nombre]
        );
        if ($id === false || $id === null) {
            throw new \RuntimeException("No existe la opción «{$nombre}» en la lista {$lista}");
        }
        return (int) $id;
    }

    /**
     * v7.29: siembra la clasificación de problemas (Lugar › Dónde › Qué pasó) de los hoteles que ya están
     * en la base, o solo del de $codigoHotel. recrear() no crea hoteles: se llama después de insertarlos.
     */
    public static function sembrarClasificacion(?string $codigoHotel = null): void
    {
        foreach (SemillaClasificacion::sentencias($codigoHotel) as $sql) {
            Database::execute($sql);
        }
    }

    /** v7.29: id de un nodo de la clasificación de un hotel, bajando por su ruta: nodoId($h, 'Pieza', 'Inodoro'). */
    public static function nodoId(int $hotelId, string ...$ruta): int
    {
        $padre = 0;
        foreach ($ruta as $nombre) {
            $id = Database::fetchColumn(
                "SELECT id FROM #__listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id = ? AND padre_id = ? AND nombre = ?",
                [$hotelId, $padre, $nombre]
            );
            if ($id === false || $id === null) {
                throw new \RuntimeException('No existe el nodo «' . implode(' › ', $ruta) . "» en el hotel {$hotelId}");
            }
            $padre = (int) $id;
        }
        return $padre;
    }

    /**
     * Siembra un template de checklist por cada tipo de habitación existente,
     * usando los items canónicos de database/seeds/checklists.php.
     * Se llama desde los tests que necesitan ejecuciones de checklist.
     */
    public static function sembrarChecklistTemplates(): void
    {
        $seedDir = Config::basePath() . '/database/seeds';
        $data = require $seedDir . '/checklists.php';
        $items = $data['template_default_items'];

        $tipos = Database::fetchAll('SELECT id, nombre FROM #__tipos_habitacion');
        foreach ($tipos as $tipo) {
            Database::execute(
                'INSERT INTO #__checklists_template (tipo_habitacion_id, nombre, activo) VALUES (?, ?, 1)',
                [(int) $tipo['id'], 'Checklist ' . (string) $tipo['nombre']]
            );
            $templateId = Database::lastInsertId();
            // Igual que scripts/seed.php: todo template nace como v1 de su propia raíz. Sin esto
            // los tests correrían sobre filas con raiz_id NULL, que es el caso legacy y no el que
            // tiene una instalación real.
            Database::execute('UPDATE #__checklists_template SET raiz_id = ?, version = 1 WHERE id = ?', [$templateId, $templateId]);
            foreach ($items as $item) {
                Database::execute(
                    'INSERT INTO #__items_checklist (template_id, orden, descripcion, obligatorio, es_cambio_sabanas, activo) VALUES (?, ?, ?, ?, ?, 1)',
                    [$templateId, (int) $item['orden'], (string) $item['descripcion'], (int) $item['obligatorio'], (int) ($item['es_cambio_sabanas'] ?? 0)]
                );
            }
        }
    }

    /**
     * Crea un usuario de prueba con un rol específico y pwd conocida.
     * Retorna [usuario_id, password].
     *
     * @return array{0:int, 1:string}
     */
    public static function crearUsuario(
        string $rut,
        string $nombre,
        string $rolNombre,
        string $password = 'Abc12345',
        bool $requiereCambio = false,
        bool $activo = true,
    ): array {
        $pwdService = new PasswordService();
        $hash = $pwdService->hash($password);
        Database::execute(
            'INSERT INTO #__usuarios (rut, nombre, password_hash, requiere_cambio_pwd, activo, hotel_default) VALUES (?, ?, ?, ?, ?, ?)',
            [$rut, $nombre, $hash, $requiereCambio ? 1 : 0, $activo ? 1 : 0, 'ambos']
        );
        $usuarioId = Database::lastInsertId();

        $rol = Database::fetchOne('SELECT id FROM #__roles WHERE nombre = ?', [$rolNombre]);
        if ($rol === null) {
            throw new \RuntimeException("Rol de prueba no existe: {$rolNombre}");
        }
        Database::execute(
            'INSERT INTO #__usuarios_roles (usuario_id, rol_id) VALUES (?, ?)',
            [$usuarioId, (int) $rol['id']]
        );

        return [$usuarioId, $password];
    }
}
