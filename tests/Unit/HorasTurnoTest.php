<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Unit;

use Atankalama\Limpieza\Helpers\HorasTurno;
use PHPUnit\Framework\TestCase;

/**
 * Horas de trabajo de un día (v7.16). Jornada completa = 7,5 h fijas, sin mirar el turno cargado (v7.30.2,
 * Nicolás, 03/12/2026): es para lo que está pensado el corte del bono.
 */
final class HorasTurnoTest extends TestCase
{
    public function testJornadaCompletaValeSieteHorasYMediaSinMirarElTurno(): void
    {
        $this->assertSame(450, HorasTurno::minutosNetos('08:00', '16:00', 'completa'));
        $this->assertSame(450, HorasTurno::minutosNetos('14:00', '22:00', 'completa'));
        $this->assertSame(450, HorasTurno::minutosNetos('08:00', '15:30', 'completa'), 'turno cargado ya sin la colación');
        $this->assertSame(450, HorasTurno::minutosNetos('08:00', '12:00', 'completa'));
        $this->assertSame(450, HorasTurno::minutosNetos('08:00', '18:00', 'completa'), 'lo de más va en Horas extras');
    }

    public function testSinJornadaCuentaElTurnoEntero(): void
    {
        $this->assertSame(480, HorasTurno::minutosNetos('08:00', '16:00', null));
    }

    /** v7.29.1 (Nicolás, 02/12/2026): la parcial trabaja 4 h al día; su turno de 8 h es la ventana. */
    public function testParcialCuentaElTurnoConTopeDeCuatroHoras(): void
    {
        $this->assertSame(240, HorasTurno::minutosNetos('08:00', '12:00', 'parcial'));
        $this->assertSame(240, HorasTurno::minutosNetos('08:00', '16:00', 'parcial'));
        $this->assertSame(240, HorasTurno::minutosNetos('14:00', '22:00', 'parcial'));
        $this->assertSame(180, HorasTurno::minutosNetos('09:00', '12:00', 'parcial'), 'un turno más corto vale lo que dura');
    }

    public function testMinutosEntreAceptaSegundosYNoCruzaMedianoche(): void
    {
        $this->assertSame(510, HorasTurno::minutosEntre('08:00:00', '16:30'));
        $this->assertSame(0, HorasTurno::minutosEntre('22:00', '06:00'));
        $this->assertSame(0, HorasTurno::minutosEntre('08:00', '08:00'));
        $this->assertSame(0, HorasTurno::minutosEntre('8 am', '16:00'));
    }
}
