<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Helpers;

/**
 * Horas de trabajo de un turno (v7.16, pedido de gerencia del 06/11/2026). El bono de Aseo pasa a medirse
 * por hora (v7.18), y las horas de cada día salen del turno de la persona.
 *
 * Jornada completa: 7,5 h fijas por día (COMPLETA_MIN), diga lo que diga el calendario (v7.30.2, decisión de
 * Nicolás del 03/12/2026). Son las de un turno 08:00–16:00 menos 30 min de colación NO pagada (07/11/2026), que
 * es para lo que está pensado el corte del bono. Antes se restaba la colación al turno cargado, y al acortarse
 * los turnos en el calendario el día bajaba a 7 h o menos y el bono subía solo. La jornada parcial
 * no tiene colación: cuenta el turno, con un tope de 4 h (MAX_PARCIAL_MIN). Sin jornada definida no se
 * descuenta nada (no se inventa).
 *
 * Tope de la parcial (v7.29.1, decisión de Nicolás del 02/12/2026): las «Ayudante Aseo» trabajan 4 h al día,
 * pero en el calendario de Turnos tienen turnos de 8 h (08–16 o 14–22), que son la ventana en que trabajan.
 * Sin el tope, noviembre de 2026 les contaba 8 h por día y su eficacia del bono quedaba en la mitad.
 *
 * Los turnos nunca cruzan la medianoche (docs/turnos.md §5.3): un fin anterior o igual al inicio da 0.
 */
final class HorasTurno
{
    public const COLACION_COMPLETA_MIN = 30;
    /** Minutos de trabajo de un día de jornada completa, sin mirar el turno cargado (Nicolás, 03/12/2026). */
    public const COMPLETA_MIN = 450;
    /** Minutos de trabajo de un día de jornada parcial, aunque su turno sea más largo (Nicolás, 02/12/2026). */
    public const MAX_PARCIAL_MIN = 240;

    /** Minutos entre dos horas «HH:MM» del mismo día (0 si no se entiende o el fin no es posterior). */
    public static function minutosEntre(string $inicio, string $fin): int
    {
        $a = self::aMinutos($inicio);
        $b = self::aMinutos($fin);
        if ($a === null || $b === null || $b <= $a) {
            return 0;
        }
        return $b - $a;
    }

    /**
     * Minutos de trabajo del día: en jornada completa, siempre 7,5 h; en parcial, el turno con tope de 4 h;
     * sin jornada, el turno entero.
     */
    public static function minutosNetos(string $inicio, string $fin, ?string $jornada): int
    {
        $turno = self::minutosEntre($inicio, $fin);
        return match ($jornada) {
            'completa' => self::COMPLETA_MIN,
            'parcial'  => min($turno, self::MAX_PARCIAL_MIN),
            default    => $turno,
        };
    }

    private static function aMinutos(string $hora): ?int
    {
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::\d{2})?$/', trim($hora), $m)) {
            return null;
        }
        return ((int) $m[1]) * 60 + (int) $m[2];
    }
}
