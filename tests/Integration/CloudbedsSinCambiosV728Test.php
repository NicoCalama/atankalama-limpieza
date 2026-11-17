<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Tests\Integration;

use Atankalama\Limpieza\Core\Database;
use Atankalama\Limpieza\Models\Auditoria;
use Atankalama\Limpieza\Services\RevisionEntregaService;
use Atankalama\Limpieza\Services\SabanasOpcionesService;
use Atankalama\Limpieza\Services\SabanasPiezaService;
use Atankalama\Limpieza\Services\ToallasService;
use Atankalama\Limpieza\Tests\Support\EscenarioCicloLimpieza;
use Atankalama\Limpieza\Tests\Support\TestDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Red de seguridad de la v7.28 con Cloudbeds (pedido de Nicolás, 17/11/2026): nada de lo nuevo («Pieza
 * desocupada», toallas, sábanas por pieza y cambio manual) debe cambiar lo que la app le escribe a Cloudbeds
 * ni lo que hace el sync. La v7.28 no toca la integración, pero sí código que termina escribiendo (terminar la
 * limpieza, el veredicto de la inspección, «Marcar limpia»), así que se compara con un Cloudbeds simulado que
 * anota cada escritura.
 */
final class CloudbedsSinCambiosV728Test extends TestCase
{
    use EscenarioCicloLimpieza;

    private int $recepcion;

    private function preparar(): void
    {
        $this->prepararEscenario();
        [$this->recepcion] = TestDatabase::crearUsuario('44444444-4', 'Carla', 'Recepción');
    }

    private function sabanas(): SabanasPiezaService
    {
        return new SabanasPiezaService();
    }

    /** Marca los obligatorios que muestra el checklist (con o sin el ítem de sábanas, según la limpieza). */
    private function marcarVisibles(int $ejecucionId, int $usuario): void
    {
        foreach ($this->chk->estadoEjecucion($ejecucionId)['items'] as $it) {
            if ((int) $it['obligatorio'] === 1 && (int) $it['marcado'] === 0) {
                $this->chk->marcarItem($ejecucionId, (int) $it['id'], true, $usuario);
            }
        }
    }

    private function primerObligatorio(int $ejecucionId): int
    {
        foreach ($this->chk->estadoEjecucion($ejecucionId)['items'] as $it) {
            if ((int) $it['obligatorio'] === 1) {
                return (int) $it['id'];
            }
        }
        $this->fail('sin ítems obligatorios');
    }

    private function limpiarYTerminar(string $numero, int $usuario, bool $conManualALaMitad = false): int
    {
        $e = $this->chk->iniciarEjecucion($this->hab[$numero], $usuario, $this->hoy);
        if ($conManualALaMitad) {
            $this->sabanas()->agregarManual($this->hab[$numero], $this->recepcion);
        }
        $this->marcarVisibles($e->id, $usuario);
        $this->chk->completar($e->id, $usuario);
        return $e->id;
    }

    /**
     * Un día de trabajo: limpiar y aprobar, rechazar y re-limpiar, «Marcar limpia», pre-entrega, sync de la mañana
     * y de la tarde, cierre de día. Con $v728 se usa además todo lo nuevo de la v7.28 en las mismas piezas.
     *
     * @return array{escrituras: list<array{roomID: string, condicion: string}>, estados: array<string, string>}
     */
    private function jornada(bool $v728): array
    {
        $this->preparar();
        $revisiones = new RevisionEntregaService(cloudbeds: $this->sync);
        $this->cb->estadia('CB_102'); // 101 y 103 se van hoy; 102 sigue
        $this->sincronizar();

        if ($v728) {
            $this->habs->marcarDesocupada($this->hab['101'], $this->recepcion);
            $cinco = (int) Database::fetchColumn('SELECT id FROM #__sabanas_opciones WHERE cada_n_dias = 5');
            $this->sabanas()->elegirOpcion($this->hab['102'], $cinco, $this->hoy, $this->sofia);
            $this->sabanas()->agregarManual($this->hab['103'], $this->sofia);
        }

        // 101: Ana la limpia (con v7.28, Recepción le suma un cambio de sábanas a la mitad) y se aprueba.
        $this->asig->asignarManual($this->hab['101'], $this->ana, $this->hoy);
        $this->limpiarYTerminar('101', $this->ana, $v728);
        $revisiones->registrar($this->hab['101'], 'si', null, null, null, $this->recepcion, null, $v728 ? 3 : null);
        $this->aud->emitirVeredicto($this->hab['101'], $this->sofia, Auditoria::VEREDICTO_APROBADO, null, [], null, $v728 ? 2 : null);
        if ($v728) {
            (new ToallasService())->registrarAdicionales($this->hab['101'], 2, $this->recepcion);
        }

        // 102: Berta la limpia, se rechaza, Ana la re-limpia y se aprueba.
        $this->asig->asignarManual($this->hab['102'], $this->berta, $this->hoy);
        $e = $this->limpiarYTerminar('102', $this->berta);
        $this->aud->emitirVeredicto($this->hab['102'], $this->sofia, Auditoria::VEREDICTO_RECHAZADO, 'Rehacer.', [$this->primerObligatorio($e)], null, $v728 ? 1 : null);
        $this->asig->reasignar($this->hab['102'], $this->ana, $this->hoy, 're-limpieza');
        $this->limpiarYTerminar('102', $this->ana);
        $this->aprobar('102');

        // 103: la supervisora la marca limpia a mano y queda para el cierre del día.
        $this->chk->marcarLimpiaManual($this->hab['103'], $this->sofia);

        // Tarde: el huésped de la 102 se va y llega otro a la 101; sync y cierre.
        $this->cb->seVa('CB_102');
        $this->cb->llega('CB_101');
        $this->sincronizar();
        $this->cierreDeDia();

        $estados = [];
        foreach (['101', '102', '103'] as $numero) {
            $estados[$numero] = (string) Database::fetchColumn('SELECT estado FROM #__habitaciones WHERE id = ?', [$this->hab[$numero]]);
        }
        return ['escrituras' => $this->cb->escrituras, 'estados' => $estados];
    }

    public function testLaV728LeEscribeACloudbedsExactamenteLoMismo(): void
    {
        $antes = $this->jornada(false);
        $despues = $this->jornada(true);

        $this->assertNotEmpty($antes['escrituras'], 'la jornada sí escribe a Cloudbeds (si no, el test no prueba nada)');
        $this->assertSame($antes['escrituras'], $despues['escrituras'], 'mismas escrituras, mismas piezas, mismo orden');
        $this->assertSame($antes['estados'], $despues['estados'], 'las piezas terminan el día igual');
    }

    public function testLasAccionesNuevasNoEscribenNadaEnCloudbeds(): void
    {
        $this->preparar();
        $this->cb->estadia('CB_102');
        $this->sincronizar();
        $this->cb->escrituras = [];
        $sabanas = $this->sabanas();
        $opciones = new SabanasOpcionesService();

        $this->habs->marcarDesocupada($this->hab['101'], $this->recepcion);
        $this->habs->quitarDesocupada($this->hab['101'], $this->recepcion);
        (new ToallasService())->registrarAdicionales($this->hab['101'], 3, $this->recepcion);
        $opciones->crear(3, $this->sistema);
        $tres = (int) Database::fetchColumn('SELECT id FROM #__sabanas_opciones WHERE cada_n_dias = 3');
        $sabanas->elegirOpcion($this->hab['102'], $tres, $this->hoy, $this->sofia);
        $sabanas->elegirOpcion($this->hab['102'], null, null, $this->sofia);
        $sabanas->agregarManual($this->hab['102'], $this->sofia);
        $sabanas->quitarManual($this->hab['102'], $this->sofia);
        $opciones->cambiarActivo($tres, false, $this->sistema);
        $this->assertSame([], $this->cb->escrituras, 'ninguna acción nueva escribe a Cloudbeds');

        // Sumar el cambio a una limpieza en curso tampoco (empezar la limpieza es de antes: lo que escriba, se descuenta).
        $this->asig->asignarManual($this->hab['102'], $this->ana, $this->hoy);
        $this->chk->iniciarEjecucion($this->hab['102'], $this->ana, $this->hoy);
        $antesDeSumar = $this->cb->escrituras;
        $sabanas->agregarManual($this->hab['102'], $this->recepcion);
        $this->assertSame($antesDeSumar, $this->cb->escrituras);
    }

    public function testElSyncNoBorraLasMarcasNuevasYAutoApruebaIgual(): void
    {
        $this->preparar();
        $this->cb->estadia('CB_102');
        $this->sincronizar();
        $this->habs->marcarDesocupada($this->hab['101'], $this->recepcion);
        $siete = (int) Database::fetchColumn('SELECT id FROM #__sabanas_opciones WHERE cada_n_dias = 7');
        $this->sabanas()->elegirOpcion($this->hab['102'], $siete, $this->hoy, $this->sofia);
        $this->sabanas()->agregarManual($this->hab['103'], $this->sofia);

        // Cloudbeds da la 103 por limpia (alguien la marcó allá): la app la aprueba sola, como siempre.
        $this->cb->pieza('CB_103', 'clean', 'unused', false);
        $this->cb->madrugada();
        $this->sincronizar();
        $this->sincronizar();

        $fila = static fn(int $id): array => Database::fetchOne(
            'SELECT estado, desocupada_at, sabanas_opcion_id, sabanas_manual_pendiente FROM #__habitaciones WHERE id = ?',
            [$id]
        ) ?? [];
        $this->assertNotNull($fila($this->hab['101'])['desocupada_at'], 'el sync no borra «Pieza desocupada»');
        $this->assertSame($siete, (int) $fila($this->hab['102'])['sabanas_opcion_id'], 'ni la opción de sábanas');
        $f103 = $fila($this->hab['103']);
        $this->assertSame('aprobada', $f103['estado'], 'Cloudbeds limpia → aprobada, igual que antes');
        $this->assertSame(1, (int) $f103['sabanas_manual_pendiente'], 'el cambio manual sigue pendiente para la próxima limpieza');
    }

    public function testConCloudbedsCaidoLoNuevoSeGuardaIgualYNoSeCae(): void
    {
        $this->preparar();
        $this->cb->estadia('CB_102');
        $this->sincronizar();
        $this->cb->fallarEscrituras = true;

        // Aprobar con toallas recuperadas: Cloudbeds rechaza el «Clean», la inspección queda guardada igual.
        $this->sabanas()->agregarManual($this->hab['101'], $this->sofia);
        $this->asig->asignarManual($this->hab['101'], $this->ana, $this->hoy);
        $this->limpiarYTerminar('101', $this->ana);
        $this->aud->emitirVeredicto($this->hab['101'], $this->sofia, Auditoria::VEREDICTO_APROBADO, null, [], null, 4);
        $this->assertSame(4, (int) Database::fetchColumn('SELECT toallas_recuperadas FROM #__auditorias WHERE habitacion_id = ?', [$this->hab['101']]));
        $this->assertSame('aprobada', (string) Database::fetchColumn('SELECT estado FROM #__habitaciones WHERE id = ?', [$this->hab['101']]));
        $this->assertSame(0, (int) Database::fetchColumn('SELECT sabanas_manual_pendiente FROM #__habitaciones WHERE id = ?', [$this->hab['101']]));

        // Rechazar una limpieza con cambio manual: vuelve a quedar pendiente aunque Cloudbeds no responda.
        $this->sabanas()->agregarManual($this->hab['102'], $this->sofia);
        $this->asig->asignarManual($this->hab['102'], $this->berta, $this->hoy);
        $e = $this->limpiarYTerminar('102', $this->berta);
        $this->aud->emitirVeredicto($this->hab['102'], $this->sofia, Auditoria::VEREDICTO_RECHAZADO, 'Rehacer.', [$this->primerObligatorio($e)]);
        $this->assertSame(1, (int) Database::fetchColumn('SELECT sabanas_manual_pendiente FROM #__habitaciones WHERE id = ?', [$this->hab['102']]));
    }
}
