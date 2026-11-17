<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Services\EsquemaService;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * scripts/migrate-add-sabanas-por-pieza.php (v7.28): sobre una base de antes agrega las 4 columnas de sábanas por
 * pieza a habitaciones, la tabla sabanas_opciones sembrada con 5 y 7, y el permiso habitaciones.gestionar_sabanas
 * (Supervisora, Recepción, Admin). Correrla de nuevo no cambia nada.
 */
final class MigracionSabanasPorPiezaV728Test extends TestCase
{
    private const COLUMNAS = ['sabanas_opcion_id', 'sabanas_opcion_hasta', 'sabanas_manual_pendiente', 'sabanas_manual_el'];
    private const PERMISO = 'habitaciones.gestionar_sabanas';
    private const PERMISO_OPCIONES = 'sabanas.editar_opciones';

    protected function setUp(): void
    {
        TestDatabase::recrear();
        // Base «de antes».
        Database::pdo()->exec('DROP TABLE sabanas_opciones');
        foreach (self::COLUMNAS as $columna) {
            Database::pdo()->exec("ALTER TABLE habitaciones DROP COLUMN {$columna}");
        }
        foreach ([self::PERMISO, self::PERMISO_OPCIONES] as $permiso) {
            Database::execute('DELETE FROM rol_permisos WHERE permiso_codigo = ?', [$permiso]);
            Database::execute('DELETE FROM permisos WHERE codigo = ?', [$permiso]);
        }
        EsquemaService::limpiarCache();
    }

    private function correrMigracion(): string
    {
        ob_start();
        try {
            include dirname(__DIR__, 2) . '/scripts/migrate-add-sabanas-por-pieza.php';
        } finally {
            $salida = (string) ob_get_clean();
        }
        EsquemaService::limpiarCache();
        return $salida;
    }

    /** @return list<string> */
    private function rolesCon(string $permiso): array
    {
        return array_column(Database::fetchAll(
            'SELECT r.nombre FROM rol_permisos rp JOIN roles r ON r.id = rp.rol_id WHERE rp.permiso_codigo = ? ORDER BY r.nombre',
            [$permiso]
        ), 'nombre');
    }

    public function testMigraYQuedaAlDiaYEsIdempotente(): void
    {
        $antes = (new EsquemaService())->faltantes(true);
        $this->assertContains('sabanas_opciones', $antes['tablas']);
        $this->assertContains(self::PERMISO, $antes['permisos']);

        $this->correrMigracion();
        $columnas = array_column(Database::fetchAll('PRAGMA table_info(habitaciones)'), 'name');
        foreach (self::COLUMNAS as $columna) {
            $this->assertContains($columna, $columnas);
        }
        $this->assertSame(['5', '7'], array_map('strval', array_column(Database::fetchAll('SELECT cada_n_dias FROM sabanas_opciones ORDER BY cada_n_dias'), 'cada_n_dias')));
        $this->assertSame(['Admin', 'Recepción', 'Supervisora'], $this->rolesCon(self::PERMISO));
        $this->assertSame(['Admin', 'Supervisora'], $this->rolesCon(self::PERMISO_OPCIONES));
        $esquema = (new EsquemaService())->faltantes(true);
        $this->assertTrue($esquema['ok'], 'faltan: ' . json_encode($esquema));

        // Las piezas que ya existían parten sin opción ni cambio pendiente.
        $this->assertSame(0, (int) Database::fetchColumn('SELECT COUNT(*) FROM habitaciones WHERE sabanas_manual_pendiente <> 0'));

        $salida = $this->correrMigracion();
        $this->assertStringContainsString('ya existía', $salida);
        $this->assertStringContainsString('ya tenían datos', $salida);
        $this->assertSame(2, (int) Database::fetchColumn('SELECT COUNT(*) FROM sabanas_opciones'), 'no se duplican');
        $this->assertSame(['Admin', 'Recepción', 'Supervisora'], $this->rolesCon(self::PERMISO));
        $this->assertSame(['Admin', 'Supervisora'], $this->rolesCon(self::PERMISO_OPCIONES));
    }

    public function testLosSeedsCoincidenConLaMigracion(): void
    {
        TestDatabase::recrear();
        $this->assertSame(['Admin', 'Recepción', 'Supervisora'], $this->rolesCon(self::PERMISO));
        $this->assertSame(['Admin', 'Supervisora'], $this->rolesCon(self::PERMISO_OPCIONES));
        $this->assertSame(2, (int) Database::fetchColumn('SELECT COUNT(*) FROM sabanas_opciones'));
    }
}
