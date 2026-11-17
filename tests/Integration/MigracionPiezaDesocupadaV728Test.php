<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * scripts/migrate-add-pieza-desocupada.php (v7.28): sobre una base de antes (sin las columnas ni los permisos) agrega
 * habitaciones.desocupada_at / desocupada_por, da habitaciones.marcar_desocupada a Recepción y Admin, y
 * habitaciones.ver_desocupada a todos los roles que ven tarjetas de piezas. Correrla de nuevo no cambia nada.
 */
final class MigracionPiezaDesocupadaV728Test extends TestCase
{
    private const MARCAR = 'habitaciones.marcar_desocupada';
    private const VER = 'habitaciones.ver_desocupada';

    protected function setUp(): void
    {
        TestDatabase::recrear();
        // Base «de antes»: sin las columnas ni los permisos.
        Database::pdo()->exec('ALTER TABLE habitaciones DROP COLUMN desocupada_at');
        Database::pdo()->exec('ALTER TABLE habitaciones DROP COLUMN desocupada_por');
        foreach ([self::MARCAR, self::VER] as $permiso) {
            Database::execute('DELETE FROM rol_permisos WHERE permiso_codigo = ?', [$permiso]);
            Database::execute('DELETE FROM permisos WHERE codigo = ?', [$permiso]);
        }
    }

    private function correrMigracion(): string
    {
        ob_start();
        try {
            include dirname(__DIR__, 2) . '/scripts/migrate-add-pieza-desocupada.php';
        } finally {
            $salida = (string) ob_get_clean();
        }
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

    public function testAgregaColumnasYPermisosYEsIdempotente(): void
    {
        $this->correrMigracion();
        $columnas = array_column(Database::fetchAll('PRAGMA table_info(habitaciones)'), 'name');
        $this->assertContains('desocupada_at', $columnas);
        $this->assertContains('desocupada_por', $columnas);
        foreach ([self::MARCAR, self::VER] as $permiso) {
            $this->assertSame(1, (int) Database::fetchColumn('SELECT COUNT(*) FROM permisos WHERE codigo = ?', [$permiso]));
        }
        $verEsperados = ['Admin', 'Apoyo', 'Aseo', 'Recepción', 'Supervisora'];
        $this->assertSame(['Admin', 'Recepción'], $this->rolesCon(self::MARCAR));
        $this->assertSame($verEsperados, $this->rolesCon(self::VER));

        $salida = $this->correrMigracion();
        $this->assertStringContainsString('ya existía', $salida);
        $this->assertSame(['Admin', 'Recepción'], $this->rolesCon(self::MARCAR));
        $this->assertSame($verEsperados, $this->rolesCon(self::VER));
    }

    /** Los seeds de una base nueva dan lo mismo que la migración. */
    public function testLosSeedsCoincidenConLaMigracion(): void
    {
        TestDatabase::recrear();
        $this->assertSame(['Admin', 'Recepción'], $this->rolesCon(self::MARCAR));
        $this->assertSame(['Admin', 'Apoyo', 'Aseo', 'Recepción', 'Supervisora'], $this->rolesCon(self::VER));
    }
}
