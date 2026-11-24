<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Unit;

use Atankalama\Limpieza\Support\SemillaClasificacion;
use PHPUnit\Framework\TestCase;

/**
 * v7.29: la lista inicial de la clasificación de problemas (database/seeds/ticket_tipo_arbol.php, aprobada
 * por Nicolás el 24/11/2026) y las sentencias que la siembran. Una sola fuente para seed, tests, migración
 * y el SQL de producción.
 */
final class SemillaClasificacionTest extends TestCase
{
    public function testLosLugaresFijosSonUnaPiezaYUnAreaSoloEnElNivelLugar(): void
    {
        $marcas = array_column(SemillaClasificacion::arbol(), 'pide');
        $this->assertSame(1, count(array_keys($marcas, 'pieza', true)));
        $this->assertSame(1, count(array_keys($marcas, 'area', true)));
        $this->assertSame(['Pieza', 'Áreas comunes', 'Recepción', 'Otro lugar'], array_column(SemillaClasificacion::arbol(), 'nombre'));
    }

    public function testCuatroLugares39DondeY43QuePaso(): void
    {
        $arbol = SemillaClasificacion::arbol();
        $donde = 0;
        $quePaso = 0;
        foreach ($arbol as $lugar) {
            $donde += count($lugar['donde']);
            foreach ($lugar['donde'] as $hijos) {
                $quePaso += count($hijos);
            }
        }
        $this->assertSame(4, count($arbol));
        $this->assertSame(39, $donde);
        $this->assertSame(43, $quePaso);
    }

    public function testNombresValidosYSinHermanosQueChoquenComoEnMariaDb(): void
    {
        foreach ($this->gruposDeHermanos() as $ruta => $nombres) {
            $normalizados = [];
            foreach ($nombres as $nombre) {
                $largo = mb_strlen($nombre);
                $this->assertTrue($largo >= 2 && $largo <= 40, "«{$nombre}» debe tener de 2 a 40 caracteres");
                $this->assertSame(trim($nombre), $nombre, "«{$nombre}» sin espacios en los bordes");
                $this->assertStringNotContainsString('"', $nombre);
                $this->assertStringNotContainsString('\\', $nombre);
                $normalizados[] = self::comoMariaDb($nombre);
            }
            $this->assertSame(count($normalizados), count(array_unique($normalizados)), "hermanos que chocan en {$ruta}");
        }
    }

    public function testOtroSoloEnDondeYOtroLugarSoloEnLugar(): void
    {
        foreach (SemillaClasificacion::arbol() as $lugar) {
            $this->assertNotSame('otro', self::comoMariaDb($lugar['nombre']), 'en Lugar va «Otro lugar», no «Otro»');
            $this->assertArrayHasKey('Otro', $lugar['donde'], "{$lugar['nombre']} lleva «Otro» en Dónde");
            $this->assertArrayNotHasKey('Otro lugar', $lugar['donde']);
            foreach ($lugar['donde'] as $donde => $quePaso) {
                foreach ($quePaso as $nombre) {
                    $this->assertNotSame('otro', self::comoMariaDb($nombre), "«Otro» en Qué pasó de {$donde} (dec. 16)");
                }
            }
        }
        $this->assertContains('Otro lugar', array_column(SemillaClasificacion::arbol(), 'nombre'));
    }

    public function testLasSentenciasSonPortablesYUnaPorOpcion(): void
    {
        $sentencias = SemillaClasificacion::sentencias();
        $this->assertCount(86, $sentencias);
        foreach ($sentencias as $sql) {
            $this->assertStringStartsWith('INSERT INTO #__listas_opciones ', $sql);
            $this->assertStringContainsString('NOT EXISTS', $sql);
            $this->assertStringNotContainsString('?', $sql, 'sin parámetros: van tal cual al SQL de prod');
            $this->assertStringNotContainsString('@', $sql, 'sin variables de sesión');
        }
        $this->assertStringContainsString("o.pide = 'pieza'", $sentencias[0], 'el lugar fijo se reconoce por su marca');
    }

    public function testConUnHotelFiltraEnLas86(): void
    {
        $sentencias = SemillaClasificacion::sentencias('hotel_nuevo');
        $this->assertCount(86, $sentencias);
        foreach ($sentencias as $sql) {
            $this->assertStringContainsString("h.codigo = 'hotel_nuevo'", $sql);
        }
        $this->expectException(\InvalidArgumentException::class);
        SemillaClasificacion::sentencias("x' OR '1'='1");
    }

    public function testClasificacionAnteriorSonDosSentenciasQueSoloTocanElHotelCero(): void
    {
        [$insert, $update] = SemillaClasificacion::sentenciasAnterior();
        $this->assertStringContainsString("'Clasificación anterior', NULL, 0, 0", $insert, 'nace apagada');
        $this->assertStringContainsString("WHERE v.lista = 'ticket_tipo' AND v.hotel_id = 0 AND v.padre_id = 0", $insert, 'solo si hay opciones viejas en el hotel 0');
        // El WHERE de afuera del UPDATE (no el de la subconsulta) es el que protege a la semilla de los hoteles.
        $this->assertMatchesRegularExpression(
            "/\\) x\\), activo = 0 WHERE lista = 'ticket_tipo' AND hotel_id = 0 AND padre_id = 0 AND nombre <> 'Clasificación anterior'$/",
            $update
        );
    }

    /** @return array<string, list<string>> grupos de hermanos por ruta del padre */
    private function gruposDeHermanos(): array
    {
        $arbol = SemillaClasificacion::arbol();
        $grupos = ['(lugares)' => array_column($arbol, 'nombre')];
        foreach ($arbol as $lugar) {
            $grupos[$lugar['nombre']] = array_keys($lugar['donde']);
            foreach ($lugar['donde'] as $donde => $quePaso) {
                if ($quePaso !== []) {
                    $grupos[$lugar['nombre'] . ' › ' . $donde] = $quePaso;
                }
            }
        }
        return $grupos;
    }

    /** Como compara utf8mb4_unicode_ci: sin mayúsculas, sin tildes y la ñ igual a la n. */
    private static function comoMariaDb(string $nombre): string
    {
        return strtr(mb_strtolower($nombre), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    }
}
