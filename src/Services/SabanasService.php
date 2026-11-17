<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Services;

/**
 * Regla de cambio de sábanas. Ver docs/ocupacion-y-sabanas.md
 *
 * Cloudbeds no expone su regla: las fechas y la ocupación del día salen del sync
 * (getHousekeepingStatus) y la regla la aplica la app. Toca cambio de sábanas cuando:
 *  - el huésped sigue (stayover) y hoy cumple N, 2N, 3N… noches desde la llegada (la cadencia N
 *    la configura cada hotel en hoteles.sabanas_cada_n_dias), o
 *  - el huésped se va hoy (check-out), o se va uno y llega otro el mismo día (turnover). Desde la
 *    v7.7 (decisión de Nicolás, 15/10/2026); antes la salida no avisaba.
 * «Llega hoy» (check-in) y la pieza libre (unused) no: la cama ya se hizo con sábanas limpias en la
 * limpieza de salida del huésped anterior.
 *
 * No se rastrea el cambio real: si el aviso del día N se pasa por alto, no reaparece hasta 2N.
 *
 * v7.28 (pedido del 16/11/2026), sábanas por pieza:
 *  - N puede ser el de una opción del catálogo («Cada 5 días», «Cada 7 días») elegida para la pieza hasta una fecha;
 *    vencida o sin opción, vale la del hotel (se calcula al leer, sin cron). Ver nDias().
 *  - Cambio manual: con sabanas_manual_pendiente la próxima limpieza lleva sábanas, y una vez hecho la cuenta
 *    parte de lo más reciente entre la llegada y ese día (sabanas_manual_el). Ver desde().
 * Las reglas de salida, turnover y primera limpieza tras un bloqueo valen igual para todas las opciones.
 */
final class SabanasService
{
    /**
     * Columnas de la pieza que la regla necesita además de las de siempre (alias `h` de habitaciones). Las consultas
     * que deciden las sábanas las suman a su SELECT; COLUMNAS_AUX son las que no deben viajar a pantallas que no
     * las usan.
     */
    public const SQL_COLUMNAS_PIEZA = 'h.sabanas_opcion_id, h.sabanas_opcion_hasta, h.sabanas_manual_pendiente, h.sabanas_manual_el,
        (SELECT so.cada_n_dias FROM #__sabanas_opciones so WHERE so.id = h.sabanas_opcion_id) AS sabanas_opcion_n';

    /** @var list<string> */
    public const COLUMNAS_AUX = ['sabanas_opcion_id', 'sabanas_opcion_hasta', 'sabanas_manual_pendiente', 'sabanas_manual_el', 'sabanas_opcion_n'];

    /**
     * Cada cuántas noches toca para esta pieza el día $dia: la opción de la pieza si sigue vigente ese día (hasta
     * inclusive); si no, la del hotel. Una opción desactivada en el catálogo se sigue usando hasta su fecha.
     *
     * @param array<string, mixed> $fila sabanas_opcion_n, sabanas_opcion_hasta y sabanas_cada_n_dias
     */
    public function nDias(array $fila, string $dia): int
    {
        $n = $fila['sabanas_opcion_n'] ?? null;
        $hasta = $this->texto($fila['sabanas_opcion_hasta'] ?? null);
        if ($n !== null && $hasta !== null && $hasta >= $dia) {
            return max(1, (int) $n);
        }
        return max(1, (int) ($fila['sabanas_cada_n_dias'] ?? 4));
    }

    /**
     * Desde qué día se cuentan las noches para el próximo cambio: lo más reciente entre la llegada del huésped y el
     * último cambio manual hecho. Sin llegada no hay cuenta (null), como siempre.
     */
    public function desde(?string $llegada, ?string $manualEl): ?string
    {
        $llegada = $this->texto($llegada);
        $manualEl = $this->texto($manualEl);
        if ($llegada === null) {
            return null;
        }
        return $manualEl !== null && $manualEl > $llegada ? $manualEl : $llegada;
    }

    /**
     * ¿La pieza tiene un cambio de sábanas manual pendiente para su próxima limpieza?
     *
     * @param array<string, mixed> $fila
     */
    public static function manualPendiente(array $fila): bool
    {
        return ((int) ($fila['sabanas_manual_pendiente'] ?? 0)) === 1;
    }

    /**
     * ¿Toca cambio de sábanas hoy? Es la regla del aviso «Sábanas hoy» de las tarjetas.
     *
     * Huésped que sigue: cadencia desde la llegada, toca los días N, 2N, 3N… (noches % N == 0, con
     * noches > 0). Salida o turnover: siempre.
     */
    public function tocaCambioSabanas(
        ?string $frontdeskStatus,
        ?string $arrivalDate,
        int $nDias,
        string $hoy,
    ): bool {
        if ($frontdeskStatus === 'check-out' || $frontdeskStatus === 'turnover') {
            return true;
        }
        if ($frontdeskStatus !== 'stayover' || $arrivalDate === null || $arrivalDate === '') {
            return false;
        }
        $n = max(1, $nDias);
        $noches = $this->diasEntre($arrivalDate, $hoy);
        return $noches > 0 && $noches % $n === 0;
    }

    /**
     * ¿La limpieza que empieza ahora lleva cambio de sábanas? Decide qué ítems del checklist ve la
     * trabajadora (los marcados «Sábanas» se ocultan si no lleva). v7.7, ver docs/checklist.md.
     *
     * Misma regla que el aviso, pero ante la duda SÍ lleva (es lo que pasaba antes de la v7.7): sin
     * ocupación de Cloudbeds, con una lectura que no es de hoy (el sync no anduvo y la ocupación
     * puede ser la de ayer) o con un huésped que sigue sin fecha de llegada.
     *
     * v7.28: el cambio manual pendiente siempre lleva; la cadencia usa nDias() y desde().
     *
     * @param array<string, mixed> $fila cb_frontdesk_status, cb_arrival_date, cb_ocupacion_sync_at
     *                                   y sabanas_cada_n_dias de la habitación y su hotel, más las de
     *                                   SQL_COLUMNAS_PIEZA
     */
    public function llevaCambioSabanas(array $fila, string $hoy): bool
    {
        if (self::manualPendiente($fila)) {
            return true;
        }
        $frontdesk = $this->texto($fila['cb_frontdesk_status'] ?? null);
        $arrival   = $this->texto($fila['cb_arrival_date'] ?? null);
        $leidaEl   = $this->fechaLocal($this->texto($fila['cb_ocupacion_sync_at'] ?? null));
        if ($frontdesk === null || $leidaEl !== $hoy) {
            return true;
        }
        if ($frontdesk === 'stayover' && $arrival === null) {
            return true;
        }
        return $this->tocaCambioSabanas(
            $frontdesk,
            $this->desde($arrival, $this->texto($fila['sabanas_manual_el'] ?? null)),
            $this->nDias($fila, $hoy),
            $hoy
        );
    }

    /**
     * Anota una fila de habitación con `noches_estadia` + `toca_sabanas` a partir de sus columnas
     * `cb_frontdesk_status`, `cb_arrival_date` y `sabanas_cada_n_dias`. Si la fila no trae esas
     * columnas, quedan en null/false.
     *
     * v7.28: también deja `sabanas_manual_pendiente` (bool) y `sabanas_opcion` (la opción de la pieza si sigue
     * vigente: {id, cada_n_dias, hasta}; null = la del hotel), para la ventana «Sábanas» de la tarjeta.
     *
     * @param array<string, mixed> $fila
     * @return array<string, mixed>
     */
    public function anotarFila(array $fila, ?string $hoy = null): array
    {
        $hoy ??= date('Y-m-d');
        $arrival   = $this->texto($fila['cb_arrival_date'] ?? null);
        $frontdesk = $this->texto($fila['cb_frontdesk_status'] ?? null);
        $manual    = self::manualPendiente($fila);
        $hasta     = $this->texto($fila['sabanas_opcion_hasta'] ?? null);
        $opcionN   = $fila['sabanas_opcion_n'] ?? null;

        $fila['noches_estadia'] = $this->nochesEstadia($arrival, $hoy);
        // v7.8: la primera limpieza después de una mantención o de cerrada también lleva sábanas.
        // v7.28: y la que tiene un cambio manual pendiente.
        $fila['toca_sabanas'] = ((int) ($fila['limpieza_completa_pendiente'] ?? 0)) === 1
            || $manual
            || $this->tocaCambioSabanas(
                $frontdesk,
                $this->desde($arrival, $this->texto($fila['sabanas_manual_el'] ?? null)),
                $this->nDias($fila, $hoy),
                $hoy
            );
        $fila['sabanas_manual_pendiente'] = $manual;
        $fila['sabanas_opcion'] = $opcionN !== null && $hasta !== null && $hasta >= $hoy
            ? ['id' => (int) ($fila['sabanas_opcion_id'] ?? 0), 'cada_n_dias' => (int) $opcionN, 'hasta' => $hasta]
            : null;
        unset($fila['sabanas_opcion_n']);
        return $fila;
    }

    /**
     * Saca de una fila las columnas de SQL_COLUMNAS_PIEZA (para pantallas que solo reciben el resultado de la regla).
     *
     * @param array<string, mixed> $fila
     * @return array<string, mixed>
     */
    public static function quitarAux(array $fila): array
    {
        foreach (self::COLUMNAS_AUX as $columna) {
            unset($fila[$columna]);
        }
        return $fila;
    }

    /** Noches de estadía del huésped actual (hoy − arrival), o null si no hay arrival. */
    public function nochesEstadia(?string $arrivalDate, string $hoy): ?int
    {
        if ($arrivalDate === null || $arrivalDate === '') {
            return null;
        }
        return max(0, $this->diasEntre($arrivalDate, $hoy));
    }

    private function diasEntre(string $desde, string $hasta): int
    {
        // En UTC: en America/Santiago el día del cambio de horario de septiembre dura 23 h, y
        // con la hora local toda estadía que lo cruzaba contaba una noche menos (el aviso salía
        // un día tarde durante toda la estadía).
        $d1 = strtotime($desde . ' 00:00:00 UTC');
        $d2 = strtotime($hasta . ' 00:00:00 UTC');
        if ($d1 === false || $d2 === false) {
            return 0;
        }
        return (int) floor(($d2 - $d1) / 86400);
    }

    private function texto(mixed $valor): ?string
    {
        return $valor === null || $valor === '' ? null : (string) $valor;
    }

    /** Día local (zona de la app) de un instante ISO en UTC, como lo guarda la base; null si no se entiende. */
    private function fechaLocal(?string $instanteUtc): ?string
    {
        if ($instanteUtc === null) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($instanteUtc))
                ->setTimezone(new \DateTimeZone(date_default_timezone_get()))
                ->format('Y-m-d');
        } catch (\Exception) {
            return null;
        }
    }
}
