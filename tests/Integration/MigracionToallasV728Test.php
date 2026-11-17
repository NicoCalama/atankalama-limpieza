<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * scripts/migrate-add-toallas.php (v7.28): sobre una base de antes agrega revisiones_entrega.toallas,
 * auditorias.toallas_recuperadas, la tabla toallas_adicionales y los permisos toallas.registrar_adicionales
 * (Recepción, Admin) y toallas.registrar_recuperadas (Supervisora, Admin). Correrla de nuevo no cambia nada.
 */
final class MigracionToallasV728Test extends TestCase
{
    private const PERMISOS = ['toallas.registrar_adicionales', 'toallas.registrar_recuperadas'];

    protected function setUp(): void
    {
        TestDatabase::recrear();
        // Base «de antes».
        Database::pdo()->exec('DROP TABLE toallas_adicionales');
        Database::pdo()->exec('ALTER TABLE revisiones_entrega DROP COLUMN toallas');
        Database::pdo()->exec('ALTER TABLE auditorias DROP COLUMN toallas_recuperadas');
        foreach (self::PERMISOS as $permiso) {
            Database::execute('DELETE FROM rol_permisos WHERE permiso_codigo = ?', [$permiso]);
            Database::execute('DELETE FROM permisos WHERE codigo = ?', [$permiso]);
        }
    }

    private function correrMigracion(): string
    {
        ob_start();
        try {
            include dirname(__DIR__, 2) . '/scripts/migrate-add-toallas.php';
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

    /** @return list<string> */
    private function columnas(string $tabla): array
    {
        return array_column(Database::fetchAll("PRAGMA table_info({$tabla})"), 'name');
    }

    public function testAgregaColumnasTablaYPermisosYEsIdempotente(): void
    {
        $this->correrMigracion();
        $this->assertContains('toallas', $this->columnas('revisiones_entrega'));
        $this->assertContains('toallas_recuperadas', $this->columnas('auditorias'));
        $this->assertSame(
            ['id', 'habitacion_id', 'cantidad', 'usuario_id', 'idempotency_key', 'created_at'],
            $this->columnas('toallas_adicionales')
        );
        $this->assertSame(['Admin', 'Recepción'], $this->rolesCon('toallas.registrar_adicionales'));
        $this->assertSame(['Admin', 'Supervisora'], $this->rolesCon('toallas.registrar_recuperadas'));

        $salida = $this->correrMigracion();
        $this->assertStringContainsString('ya existía', $salida);
        $this->assertSame(['Admin', 'Recepción'], $this->rolesCon('toallas.registrar_adicionales'));
        $this->assertSame(['Admin', 'Supervisora'], $this->rolesCon('toallas.registrar_recuperadas'));
    }

    public function testLosSeedsCoincidenConLaMigracion(): void
    {
        TestDatabase::recrear();
        $this->assertSame(['Admin', 'Recepción'], $this->rolesCon('toallas.registrar_adicionales'));
        $this->assertSame(['Admin', 'Supervisora'], $this->rolesCon('toallas.registrar_recuperadas'));
    }
}
