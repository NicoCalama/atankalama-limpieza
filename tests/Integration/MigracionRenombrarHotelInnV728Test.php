<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * scripts/migrate-renombrar-hotel-inn.php (v7.28): el hotel INN pasa de «Atankalama INN» a «Atan INN». Solo toca esa
 * fila; correrla de nuevo no cambia nada.
 */
final class MigracionRenombrarHotelInnV728Test extends TestCase
{
    protected function setUp(): void
    {
        TestDatabase::recrear();
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('1_sur', 'Atankalama')");
        Database::execute("INSERT INTO hoteles (codigo, nombre) VALUES ('inn', 'Atankalama INN')");
    }

    private function correrMigracion(): string
    {
        ob_start();
        try {
            include dirname(__DIR__, 2) . '/scripts/migrate-renombrar-hotel-inn.php';
        } finally {
            $salida = (string) ob_get_clean();
        }
        return $salida;
    }

    public function testRenombraSoloElInnYEsIdempotente(): void
    {
        $this->assertStringContainsString('renombrado', $this->correrMigracion());
        $this->assertSame('Atan INN', Database::fetchColumn("SELECT nombre FROM hoteles WHERE codigo = 'inn'"));
        $this->assertSame('Atankalama', Database::fetchColumn("SELECT nombre FROM hoteles WHERE codigo = '1_sur'"));

        $this->assertStringContainsString('sin cambios', $this->correrMigracion());
        $this->assertSame('Atan INN', Database::fetchColumn("SELECT nombre FROM hoteles WHERE codigo = 'inn'"));
    }

    public function testTambienRenombraLaVarianteConMinusculas(): void
    {
        Database::execute("UPDATE hoteles SET nombre = 'Atankalama Inn' WHERE codigo = 'inn'");
        $this->correrMigracion();
        $this->assertSame('Atan INN', Database::fetchColumn("SELECT nombre FROM hoteles WHERE codigo = 'inn'"));
    }
}
