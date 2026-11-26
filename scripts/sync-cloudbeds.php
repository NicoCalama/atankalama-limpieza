<?php

declare(strict_types=1);

/**
 * Script de sincronización con Cloudbeds (auto-regulado).
 *
 * Uso:
 *   php scripts/sync-cloudbeds.php              # respeta el intervalo configurado (throttle)
 *   php scripts/sync-cloudbeds.php --force      # ignora el throttle y sincroniza ya
 *   php scripts/sync-cloudbeds.php --hotel=1_sur
 *   php scripts/sync-cloudbeds.php --fecha=2026-09-08 --hora=18:05   # simula fecha/hora (nocheros, correos)
 *
 * Pensado para un crontab de tick corto (p. ej. cada 10 min):
 *   *\/10 * * * * php /ruta/scripts/sync-cloudbeds.php
 * El script decide si le toca según cloudbeds_config.sync_intervalo_minutos (default 30,
 * editable vía PUT /api/cloudbeds/config) — así la cadencia se cambia desde la app sin
 * tocar el crontab. Ver docs/cloudbeds.md §4.1.
 *
 * En cada tick, antes del throttle, también corren los trabajos que no dependen de Cloudbeds: el barrido y el
 * aviso de nocheros, el recordatorio de tickets a mantención y (v7.29) el resumen de tickets por correo, el
 * semanal los lunes y el mensual el día 1, desde las 08:00 (TicketsReporteService::enviarResumenesSiToca).
 */

// Solo consola: nunca debe poder ejecutarse abriendo su URL.
if (PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../vendor/autoload.php';

use Atankalama\Limpieza\Core\Config;
use Atankalama\Limpieza\Services\AvisoMantencionService;
use Atankalama\Limpieza\Services\CloudbedsClient;
use Atankalama\Limpieza\Services\CloudbedsSyncService;
use Atankalama\Limpieza\Services\HabitacionService;
use Atankalama\Limpieza\Services\HoraTardeService;
use Atankalama\Limpieza\Services\HotelService;
use Atankalama\Limpieza\Services\InventarioCheckService;
use Atankalama\Limpieza\Services\InventarioImportService;
use Atankalama\Limpieza\Services\TicketsReporteService;

Config::load(dirname(__DIR__));

$opts = getopt('', ['hotel::', 'force', 'fecha::', 'hora::']);
$hotelCodigo = $opts['hotel'] ?? null;
$force = array_key_exists('force', $opts);
// --fecha/--hora: solo para probar el barrido de nocheros sin esperar a la hora de la tarde real
// (mismo patrón que AlertasPredictivasService / recalcular-alertas.php).
$hoy = is_string($opts['fecha'] ?? null) && $opts['fecha'] !== '' ? $opts['fecha'] : date('Y-m-d');
$horaActual = is_string($opts['hora'] ?? null) && $opts['hora'] !== '' ? $opts['hora'] : date('H:i');

$hotelId = null;
if (is_string($hotelCodigo) && $hotelCodigo !== '') {
    $hotel = (new HotelService())->buscarPorCodigo($hotelCodigo);
    if ($hotel === null) {
        fwrite(STDERR, "Hotel no encontrado: {$hotelCodigo}\n");
        exit(2);
    }
    $hotelId = $hotel->id;
}

$sync = new CloudbedsSyncService(CloudbedsClient::desdeConfig());

// Nocheros (hotel minero, aseo doble por turno): desde la hora de la tarde revierte a 'sucia' las piezas
// Día/Noche que ya quedaron en un estado terminal, y avisa a Cloudbeds ('dirty') para que su propio
// sync entrante no las cierre de vuelta. Va ANTES del throttle del sync de Cloudbeds (más abajo)
// porque debe evaluarse en CADA tick del cron, no solo cuando toca sincronizar. No crítico: si
// falla, el próximo tick reintenta. Ver docs/nocheros.md
try {
    // v7.23: las marcas vencidas vuelven a Día en cualquier pasada (antes, recién a las 16:00), y el barrido
    // corre desde la «hora de la tarde» de Ajustes (16:00 por defecto) y solo toma las piezas Día/Noche.
    $habitacionesCron = new HabitacionService();
    $vencidas = $habitacionesCron->desactivarNocherosVencidos($hoy);
    if ($vencidas > 0) {
        echo "Nocheros: {$vencidas} marca(s) vencida(s) vuelven a Día.\n";
    }
    $horaTarde = (new HoraTardeService())->hora();
    if ($horaActual >= $horaTarde) {
        $barrido = $habitacionesCron->barrerNocheros($hoy, $sync);
        echo "Nocheros (desde las {$horaTarde}): {$barrido['vencidos']} vencidos desactivados, {$barrido['revertidas']} revertidas a sucia.\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "Barrido de nocheros falló (no crítico): {$e->getMessage()}\n");
}

// Aviso de las marcas de nochero que vencen hoy (último día en que el barrido las toma): desde
// las 08:00, una notificación por persona y por día; las pasadas siguientes no repiten (v6.17).
try {
    if ($horaActual >= HabitacionService::HORA_AVISO_NOCHEROS) {
        $avisadas = (new HabitacionService())->avisarNocherosPorVencer($hoy);
        if ($avisadas > 0) {
            echo "Nocheros que vencen hoy: aviso a {$avisadas} persona(s).\n";
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "Aviso de nocheros por vencer falló (no crítico): {$e->getMessage()}\n");
}

// Recordatorio de tickets pendientes a mantención (v7.22): en la mañana, una notificación por persona
// y por día a quien tiene algo abierto o hay tickets sin responsable; las pasadas siguientes no repiten.
try {
    if ($horaActual >= AvisoMantencionService::HORA_RECORDATORIO_DESDE
        && $horaActual < AvisoMantencionService::HORA_RECORDATORIO_HASTA) {
        $avisadas = (new AvisoMantencionService())->enviarRecordatorioDiario($hoy);
        if ($avisadas > 0) {
            echo "Tickets pendientes: recordatorio a {$avisadas} persona(s).\n";
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "Recordatorio de tickets pendientes falló (no crítico): {$e->getMessage()}\n");
}

// Resumen de tickets por correo (v7.29): el semanal los lunes y el mensual el día 1, desde las 08:00. Las marcas
// de cloudbeds_config evitan repetir; la primera pasada solo las crea. No crítico.
try {
    $correos = (new TicketsReporteService())->enviarResumenesSiToca($hoy, $horaActual);
    foreach ($correos as $tipo => $enviados) {
        if ($enviados !== null) {
            echo "Resumen de tickets {$tipo}: enviado a {$enviados} persona(s).\n";
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "Resumen de tickets por correo falló (no crítico): {$e->getMessage()}\n");
}

// Throttle: el cron tickea seguido; solo se sincroniza si pasó el intervalo configurado.
$intervalo = $sync->intervaloSyncMinutos();
if (!$force && !$sync->debeCorrerSyncAutomatica($intervalo)) {
    echo "Sync omitida: la última corrió hace menos de {$intervalo} min (usa --force para saltar el throttle).\n";
    exit(0);
}

echo $hotelId !== null
    ? "Sincronizando hotel '{$hotelCodigo}' (id={$hotelId})...\n"
    : "Sincronizando todos los hoteles activos...\n";

$syncId = $sync->sincronizar($hotelId, 'auto_cron', null);

echo "Sync completada. sync_historial.id = {$syncId}\n";

// Chequeo de inventario (altas/bajas de piezas en Cloudbeds). Se throttlea a 1 vez por día
// dentro del propio servicio, así viaja en este mismo cron sin agregar otra entrada de crontab.
// No es crítico: si falla, el sync ya está registrado; el próximo tick reintenta.
try {
    $check = new InventarioCheckService(new InventarioImportService(CloudbedsClient::desdeConfig()));
    $rev = $check->revisar($force);
    if ($rev['omitido'] ?? false) {
        echo "Chequeo de inventario omitido (throttle diario).\n";
    } else {
        echo "Chequeo de inventario: {$rev['accion']} ({$rev['cambios']} cambios detectados).\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, "Chequeo de inventario falló (no crítico): {$e->getMessage()}\n");
}
