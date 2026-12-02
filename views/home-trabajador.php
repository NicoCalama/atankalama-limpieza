<?php
/**
 * Home del Trabajador de Limpieza.
 * Spec: docs/home-trabajador.md
 *
 * Filosofía: "¿Qué tengo que hacer ahora?"
 * NO mostrar tiempos (docs/home-trabajador.md — regla no negociable). El contador
 * de habitaciones del header ("N limpias / faltan M") fue pedido por la empresa
 * (julio 2026) y revierte a propósito la regla original de "sin números"; los
 * tiempos siguen 100% ocultos para el trabajador.
 *
 * Variable requerida: $usuario (Atankalama\Limpieza\Models\Usuario)
 */

require_once __DIR__ . '/componentes/avatar.php';
require_once __DIR__ . '/componentes/toallas-adicionales.php';

$primerNombre = explode(' ', $usuario->nombre)[0];

// Saludo contextual por hora
$hora = (int) date('H');
if ($hora < 12) {
    $saludo = 'Buenos días';
} elseif ($hora < 19) {
    $saludo = 'Buenas tardes';
} else {
    $saludo = 'Buenas noches';
}
?>

<div x-data="homeTrabajador()"
     x-init="cargar(); iniciarRefresco();"
     @visibilitychange.window="alVolverVisible()">

    <!-- Header sticky -->
    <header class="sticky top-0 z-40 bg-white dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700 px-4 py-3">
        <div class="flex items-center justify-between max-w-2xl mx-auto">
            <div class="flex items-center gap-3 min-w-0 flex-1">
                <a href="<?= u('/ajustes') ?>" aria-label="Mi perfil" class="flex-shrink-0">
                    <?= avatarHtml($usuario->nombre, $usuario->rut) ?>
                </a>
                <div class="min-w-0">
                    <!-- En pantallas muy angostas el saludo se oculta para que el nombre
                         conviva con el contador sin truncarse -->
                    <p class="text-base sm:text-lg font-semibold text-gray-900 dark:text-gray-100 truncate"><span class="hidden min-[420px]:inline"><?= htmlspecialchars($saludo) ?>, </span><?= htmlspecialchars($primerNombre) ?></p>
                    <p class="text-sm text-gray-500 dark:text-gray-400 truncate" x-text="data?.hotel_actual?.nombre || '<?= htmlspecialchars($usuario->hotelDefault === 'inn' ? 'Atan INN' : 'Atankalama') ?>'"></p>
                </div>
            </div>
            <!-- Contador de habitaciones + campana + tema -->
            <div class="flex items-center gap-1 flex-shrink-0">
                <!-- Contador "limpias / faltan" (pedido empresa jul-2026; solo conteos, nunca tiempos) -->
                <template x-if="data && data.tiene_asignaciones_hoy">
                    <div class="text-right mr-1" aria-label="Progreso de hoy">
                        <p class="text-sm font-bold text-green-600 dark:text-green-400 leading-tight"
                           x-text="data.progreso.completadas + (data.progreso.completadas === 1 ? ' limpia' : ' limpias')"></p>
                        <p class="text-xs text-gray-500 dark:text-gray-400 leading-tight"
                           x-text="(data.progreso.total - data.progreso.completadas) === 0
                                       ? 'todo listo'
                                       : ((data.progreso.total - data.progreso.completadas) === 1
                                           ? 'falta 1'
                                           : 'faltan ' + (data.progreso.total - data.progreso.completadas))"></p>
                    </div>
                </template>
                <button @click="$dispatch('toggle-notif')"
                        class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-800 relative"
                        aria-label="Notificaciones">
                    <i data-lucide="bell" class="w-6 h-6 text-gray-600 dark:text-gray-400"></i>
                    <template x-if="$store.notif && $store.notif.sinLeer > 0">
                        <span class="absolute top-1 right-1 min-w-[16px] h-4 bg-blue-600 text-white text-[10px] font-bold rounded-full flex items-center justify-center px-0.5 leading-none"
                              x-text="$store.notif.sinLeer > 9 ? '9+' : $store.notif.sinLeer"></span>
                    </template>
                </button>
                <!-- Refrescar manual: en la app instalada en el celular no hay botón
                     de refrescar del navegador disponible. -->
                <button @click="cargar()" :disabled="cargando"
                        class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-800 disabled:opacity-50"
                        aria-label="Refrescar">
                    <span :class="cargando ? 'animate-spin' : ''" class="inline-flex">
                        <i data-lucide="refresh-cw" class="w-6 h-6 text-gray-600 dark:text-gray-400"></i>
                    </span>
                </button>
                <?php include __DIR__ . '/componentes/boton-tema.php'; ?>
            </div>
        </div>
    </header>

    <!-- Banner sin conexión -->
    <div x-show="sinConexion" x-cloak
         class="bg-yellow-100 dark:bg-yellow-900/30 text-yellow-800 dark:text-yellow-200 px-4 py-2 text-sm text-center">
        Sin conexión a internet. Tus cambios se sincronizarán cuando vuelva.
    </div>

    <!-- Estado de carga -->
    <template x-if="cargando && !data">
        <div class="min-h-[60vh] flex items-center justify-center">
            <div class="flex flex-col items-center gap-3">
                <svg class="animate-spin h-8 w-8 text-blue-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                </svg>
                <p class="text-gray-600 dark:text-gray-400">Cargando...</p>
            </div>
        </div>
    </template>

    <!-- Error al cargar -->
    <template x-if="error && !data">
        <div class="min-h-[60vh] flex items-center justify-center px-4">
            <div class="text-center max-w-xs">
                <i data-lucide="alert-circle" class="w-12 h-12 text-red-500 mx-auto mb-3"></i>
                <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">No pudimos cargar tu día</h2>
                <p class="text-gray-600 dark:text-gray-400 mb-4">Verifica tu conexión a internet e intenta de nuevo.</p>
                <button @click="cargar()"
                        class="min-h-[44px] px-6 py-2 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg transition">
                    Reintentar
                </button>
            </div>
        </div>
    </template>

    <!-- Contenido principal -->
    <template x-if="data">
        <main class="pb-24 md:pb-8 max-w-2xl mx-auto">

            <!-- Sin asignaciones -->
            <template x-if="!data.tiene_asignaciones_hoy">
                <div class="px-4 py-12 text-center">
                    <i data-lucide="coffee" class="w-16 h-16 mx-auto mb-4 text-gray-400 dark:text-gray-500"></i>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">No tienes habitaciones asignadas todavía</h2>
                    <p class="text-base text-gray-600 dark:text-gray-400 max-w-xs mx-auto mb-6">Espera a que tu supervisora te asigne, o avísale que estás disponible.</p>
                    <button x-show="data.puede_avisar_disponibilidad" @click="avisarDisponibilidad()" data-tour="htr.disponible"
                            :disabled="data.aviso_disponibilidad_enviado_hoy || enviandoAviso"
                            class="min-h-[44px] px-6 py-2 bg-gray-100 dark:bg-gray-700 text-gray-900 dark:text-gray-100
                                   border border-gray-300 dark:border-gray-600 rounded-lg font-medium transition
                                   hover:bg-gray-200 dark:hover:bg-gray-600
                                   disabled:opacity-50 disabled:cursor-not-allowed">
                        <span x-text="data.aviso_disponibilidad_enviado_hoy ? '✓ Aviso enviado' : (enviandoAviso ? 'Enviando...' : 'Avisar que estoy disponible')"></span>
                    </button>
                </div>
            </template>

            <!-- Con asignaciones -->
            <template x-if="data.tiene_asignaciones_hoy">
                <div>
                    <!-- Sección 2: Tarjeta de progreso -->
                    <div class="px-4 mt-4">
                        <!-- Día completado -->
                        <template x-if="data.progreso.todas_completadas">
                            <div class="bg-green-50 dark:bg-green-900/20 rounded-xl border border-green-200 dark:border-green-800 p-6 text-center">
                                <i data-lucide="party-popper" class="w-12 h-12 text-green-500 mx-auto mb-3"></i>
                                <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">¡Día completado!</h2>
                                <p class="text-sm text-gray-600 dark:text-gray-400 mt-1">Excelente trabajo</p>
                            </div>
                        </template>

                        <!-- Progreso en curso -->
                        <template x-if="!data.progreso.todas_completadas">
                            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-5">
                                <p class="text-base font-semibold text-gray-900 dark:text-gray-100 mb-3">Tu día de hoy</p>
                                <div class="w-full h-4 bg-gray-200 dark:bg-gray-700 rounded-full overflow-hidden flex">
                                    <div class="bg-green-500 h-full transition-all duration-500"
                                         :style="'width:' + porcentaje(data.progreso.completadas) + '%'"></div>
                                    <div class="bg-blue-500 h-full transition-all duration-500"
                                         :style="'width:' + porcentaje(data.progreso.en_progreso) + '%'"></div>
                                </div>
                            </div>
                        </template>
                    </div>

                    <!--
                        Flujo "una habitación a la vez": el trabajador ve SOLO su
                        habitación actual, nunca la lista completa. Al terminarla (o
                        saltarla), el backend promueve la siguiente. Ver
                        docs/home-trabajador.md §7.
                    -->
                    <!-- v7.26 (dos tarjetas por pieza Día/Noche): nada que hacer ahora, pero tiene una limpieza de noche
                         que viene. Dice cuál y desde cuándo (o que espera la limpieza de la mañana de esa pieza). -->
                    <template x-if="!data.habitacion_actual && data.proxima_noche">
                        <div class="px-4 mt-4">
                            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-indigo-200 dark:border-indigo-800 p-5">
                                <p class="text-base font-semibold text-gray-900 dark:text-gray-100 mb-1 inline-flex items-center gap-2">
                                    <i data-lucide="moon" class="w-4 h-4 text-indigo-500"></i> Tu limpieza de noche
                                </p>
                                <p class="text-4xl font-bold text-gray-900 dark:text-gray-100" x-text="data.proxima_noche.numero"></p>
                                <p class="text-sm text-indigo-700 dark:text-indigo-300 mt-1" x-text="data.proxima_noche.cuando"></p>
                            </div>
                        </div>
                    </template>

                    <!-- Sección 3: Habitación actual (única que ve el trabajador) -->
                    <template x-if="data.habitacion_actual">
                        <div class="px-4 mt-4">
                            <div class="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-5" data-tour="htr.actual">
                                <p class="text-base font-semibold text-gray-900 dark:text-gray-100 mb-3">Habitación actual</p>
                                <div class="mb-4">
                                    <!-- Hotel de la pieza: misma etiqueta y colores que la tarjeta de Habitaciones -->
                                    <p class="text-xs uppercase tracking-wide font-semibold"
                                       :class="etiquetaHotel(data.habitacion_actual.hotel_codigo)"
                                       x-text="hotelCorto(data.habitacion_actual.hotel_codigo)"></p>
                                    <!-- v7.28: «Pieza desocupada» = número en rojo (Recepción avisó que el huésped ya se fue). -->
                                    <p class="text-4xl font-bold"
                                       :class="data.habitacion_actual.desocupada ? 'text-red-600 dark:text-red-400' : 'text-gray-900 dark:text-gray-100'"
                                       :title="data.habitacion_actual.desocupada ? 'Recepción avisó que está desocupada · ' + (data.habitacion_actual.desocupada_hora || '') : null"
                                       x-text="data.habitacion_actual.numero"></p>
                                    <!-- v7.28: tipo + código de camas de Cloudbeds (el mismo círculo rosado de la tarjeta de Habitaciones) -->
                                    <div class="mt-1 flex items-center gap-2 flex-wrap">
                                        <p class="text-base text-gray-600 dark:text-gray-400" x-text="data.habitacion_actual.tipo"></p>
                                        <template x-if="data.habitacion_actual.cloudbeds_room_name">
                                            <span x-html="htmlBadgeCodigoRoomName(data.habitacion_actual.cloudbeds_room_name)"></span>
                                        </template>
                                        <!-- v7.30: toallas adicionales que entregó Recepción -->
                                        <?= toallasAdicionales('data.habitacion_actual') ?>
                                    </div>
                                    <div class="mt-2 flex items-center gap-2 flex-wrap">
                                        <span x-html="badgeEstado(data.habitacion_actual.estado)"></span>
                                        <!-- v7.30.1: chapa Día / Noche / Día-Noche, solo para verla. Mismos colores que Habitaciones. -->
                                        <template x-if="data.habitacion_actual.chapa">
                                            <span class="min-h-[28px] px-2.5 rounded-full text-[11px] font-bold border inline-flex items-center" data-chapa
                                                  :class="{ dia: 'bg-sky-100 border-sky-300 text-sky-800 dark:bg-sky-900/40 dark:border-sky-700 dark:text-sky-200', noche: 'bg-indigo-600 border-indigo-700 text-white', dia_noche: 'bg-amber-400 border-amber-500 text-amber-950' }[data.habitacion_actual.chapa]"
                                                  x-text="{ dia: 'Día', noche: 'Noche', dia_noche: 'Día/Noche' }[data.habitacion_actual.chapa]"></span>
                                        </template>
                                        <template x-if="data.habitacion_actual.franja">
                                            <span class="text-xs px-2 py-0.5 rounded-full bg-teal-100 dark:bg-teal-900/40 text-teal-800 dark:text-teal-200 capitalize"
                                                  x-text="data.habitacion_actual.franja"></span>
                                        </template>
                                        <template x-if="data.habitacion_actual.toca_sabanas">
                                            <span class="text-xs px-2 py-0.5 rounded-full bg-amber-100 dark:bg-amber-900/40 text-amber-800 dark:text-amber-200 inline-flex items-center gap-1">
                                                <i data-lucide="bed-double" class="w-3.5 h-3.5"></i> Cambio de sábanas
                                            </span>
                                        </template>
                                    </div>
                                    <!-- Huéspedes, como lo mostraba Flexkeeping en la ficha de la pieza: la
                                         ocupación de Cloudbeds, cuántas personas hay (o salieron hoy), las
                                         fechas de la reserva y cuántas llegan hoy. Ver docs/ocupacion-y-sabanas.md §2.5 -->
                                    <template x-if="tieneRecuadroHuespedes(data.habitacion_actual)">
                                        <div class="mt-3 rounded-lg border border-gray-200 dark:border-gray-700 overflow-hidden">
                                            <p class="px-3 py-1.5 bg-gray-100 dark:bg-gray-700/60 text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-200"
                                               x-text="textoOcupacionRecuadro(data.habitacion_actual.ocupacion)"></p>
                                            <div class="px-3 py-2 space-y-0.5 text-sm">
                                                <p class="text-lg font-semibold text-gray-900 dark:text-gray-100"
                                                   x-show="data.habitacion_actual.huespedes"
                                                   x-text="textoPersonas(data.habitacion_actual.huespedes)"></p>
                                                <p class="text-gray-600 dark:text-gray-400"
                                                   x-show="data.habitacion_actual.fecha_llegada || data.habitacion_actual.fecha_salida"
                                                   x-text="textoFechasReserva(data.habitacion_actual)"></p>
                                                <p class="font-medium text-sky-700 dark:text-sky-300"
                                                   x-show="data.habitacion_actual.huespedes_llegan"
                                                   x-text="textoLlegan(data.habitacion_actual.huespedes_llegan)"></p>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                                <!-- v7.24: el mismo aviso que la ficha daba antes de empezar. Con el toque único ya no se
                                     pasa por ella: si Cloudbeds dice que hay alguien, se avisa acá, junto a «No puedo limpiarla ahora». -->
                                <template x-if="data.habitacion_actual.huesped_en_pieza && data.habitacion_actual.estado !== 'en_progreso'">
                                    <div class="mb-3 rounded-lg p-3 border bg-amber-50 dark:bg-amber-900/20 border-amber-300 dark:border-amber-700 flex items-start gap-2" role="alert">
                                        <i data-lucide="alert-triangle" class="w-4 h-4 text-amber-600 dark:text-amber-400 flex-shrink-0 mt-0.5"></i>
                                        <p class="text-sm font-medium text-amber-900 dark:text-amber-200">Cloudbeds indica huésped en la pieza — verifica antes de entrar.</p>
                                    </div>
                                </template>
                                <!-- v7.24 (Nicolás, 10/11/2026): un solo toque. Antes «Acceder» abría la ficha y ahí
                                     había que tocar «Comenzar limpieza»; ahora la empieza acá y entra directo al checklist. -->
                                <button type="button" @click="comenzarLimpieza()" :disabled="entrando"
                                        class="block w-full min-h-[56px] bg-blue-600 hover:bg-blue-700 active:bg-blue-800 disabled:opacity-60 text-white text-lg font-semibold rounded-xl transition shadow-sm flex items-center justify-center">
                                    <span x-text="textoBotonPrincipal()"></span>
                                </button>
                                <p x-show="errorEntrar" x-cloak class="mt-2 text-sm text-red-600 dark:text-red-400 text-center" role="alert" x-text="errorEntrar"></p>
                                <?php if ($usuario->tienePermiso('habitaciones.saltar')): ?>
                                <button type="button" @click="abrirSaltar()" data-tour="htr.saltar"
                                        class="block w-full min-h-[44px] mt-2 text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200 text-sm font-medium rounded-xl transition">
                                    No puedo limpiarla ahora
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </template>
                </div>
            </template>

            <?php if ($usuario->tienePermiso('tickets.crear')): ?>
            <!-- Reportar problema -->
            <div class="px-4 mt-6">
                <button type="button"
                        @click="reportarProblema()" data-tour="htr.reportar"
                        class="w-full min-h-[52px] inline-flex items-center justify-center gap-2 px-4 py-2
                               bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600
                               text-gray-700 dark:text-gray-200 rounded-xl font-medium
                               hover:bg-gray-50 dark:hover:bg-gray-700 transition">
                    <i data-lucide="alert-triangle" class="w-5 h-5 text-amber-500"></i>
                    Reportar un problema
                </button>
            </div>
            <?php endif; ?>

            <!-- Cerrar turno -->
            <div class="px-4 mt-6 pb-2">
                <button type="button"
                        @click="cerrarSesion()"
                        :disabled="cerrando"
                        class="w-full min-h-[56px] inline-flex items-center justify-center gap-2.5 px-4 py-3
                               bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800
                               text-red-700 dark:text-red-300 rounded-xl font-semibold text-base
                               hover:bg-red-100 dark:hover:bg-red-900/40 active:bg-red-200 transition
                               disabled:opacity-60 disabled:cursor-not-allowed">
                    <i data-lucide="log-out" class="w-5 h-5 flex-shrink-0"></i>
                    <span x-text="cerrando ? 'Cerrando sesión...' : 'Terminar turno y cerrar sesión'"></span>
                </button>
            </div>

        </main>
    </template>

    <!-- Modal "No puedo limpiarla ahora" — mismo motivo/flujo que habitacion-detalle.php,
         pero accesible directo desde la ficha del Home (sin entrar a la habitación). -->
    <div x-show="mostrarSaltar" x-cloak
         x-ref="modalSaltar"
         x-effect="mostrarSaltar && $nextTick(() => { var b = $refs.modalSaltar.querySelector('button'); if (b) b.focus(); })"
         @keydown.escape.window="mostrarSaltar && !saltando && cerrarSaltar()"
         @keydown.tab.window="atraparTabGenerico($event, $refs.modalSaltar, mostrarSaltar)"
         @keydown.window="manejarAltSaltar($event)"
         @keyup.window="altSaltar = false"
         class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50"
         @click.self="cerrarSaltar()">
        <div class="bg-white dark:bg-gray-800 rounded-xl max-w-sm w-full p-6 shadow-xl">
            <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">No puedo limpiarla ahora</h3>
            <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                Elige un motivo. Se avisará a tu supervisora y esta habitación volverá más adelante a tu lista.
            </p>
            <!-- v7.3 (gerencia, 10/10/2026): los motivos salen de la lista «saltar» (Ajustes → Checklists y listas), sin texto libre. -->
            <template x-if="cargandoMotivosSaltar && motivosSaltar.length === 0">
                <p class="text-sm text-gray-500 dark:text-gray-400 mb-4">Cargando motivos...</p>
            </template>
            <div class="space-y-2 mb-4" role="radiogroup" aria-label="Motivo">
                <template x-for="m in motivosSaltar" :key="m.id">
                    <button type="button" role="radio" :aria-checked="motivoSaltar === m.id ? 'true' : 'false'"
                            @click="motivoSaltar = m.id"
                            :class="motivoSaltar === m.id
                                ? 'border-blue-600 bg-blue-50 dark:bg-blue-900/30 text-blue-800 dark:text-blue-200'
                                : 'border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700'"
                            class="w-full min-h-[44px] text-left px-4 py-2 border rounded-lg text-sm font-medium transition">
                        <span x-text="m.nombre"></span>
                    </button>
                </template>
            </div>
            <template x-if="errorSaltar">
                <p class="text-sm text-red-600 dark:text-red-400 mb-4" x-text="errorSaltar"></p>
            </template>
            <div class="flex gap-3">
                <button @click="cerrarSaltar()" :disabled="saltando"
                        class="flex-1 min-h-[44px] px-4 py-2 bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-900 dark:text-gray-100 font-medium rounded-lg transition disabled:opacity-50">
                    <span :class="altSaltar ? 'underline' : ''">C</span>ancelar
                </button>
                <button @click="confirmarSaltar()" :disabled="saltando || !motivoSaltarValido"
                        class="flex-1 min-h-[44px] px-4 py-2 bg-amber-600 hover:bg-amber-700 disabled:opacity-50 disabled:cursor-not-allowed text-white font-medium rounded-lg transition">
                    <template x-if="saltando"><span>Enviando...</span></template>
                    <template x-if="!saltando"><span>C<span :class="altSaltar ? 'underline' : ''">o</span>nfirmar</span></template>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
function homeTrabajador() {
    return {
        data: null,
        cargando: false,
        error: null,
        sinConexion: !navigator.onLine,
        enviandoAviso: false,
        cerrando: false,
        _intervalId: null,
        mostrarSaltar: false,
        altSaltar: false, // Alt/Option presionado: subraya C/O del modal "No puedo limpiarla ahora"
        saltando: false,
        motivoSaltar: null, // id de la opción elegida (lista «saltar», v7.3)
        motivosSaltar: [],  // [{id, nombre}] desde /api/listas/saltar, al abrir la ventana
        cargandoMotivosSaltar: false,
        errorSaltar: null,
        entrando: false,     // v7.24: «Comenzar limpieza» de un toque en curso
        errorEntrar: null,

        get motivoSaltarValido() {
            return this.motivoSaltar !== null;
        },

        async cargar() {
            this.cargando = true;
            this.error = null;
            try {
                var resp = await fetch(u('/api/home/trabajador'));
                var json = await resp.json();
                if (json.ok) {
                    this.data = json.data;
                } else {
                    this.error = json.error?.mensaje || 'Error al cargar.';
                }
            } catch (e) {
                this.error = 'No pudimos conectar con el servidor.';
            } finally {
                this.cargando = false;
                this.$nextTick(function() { lucide.createIcons(); });
            }
        },

        iniciarRefresco() {
            // Refresco automático cada 5 minutos
            this._intervalId = setInterval(() => this.cargar(), 300000);

            // Detectar conexión
            window.addEventListener('online', () => { this.sinConexion = false; this.cargar(); });
            window.addEventListener('offline', () => { this.sinConexion = true; });
        },

        alVolverVisible() {
            if (!document.hidden) {
                this.cargar();
            }
        },

        // Etiqueta del hotel de la pieza: mismo texto y color que hotelCorto()/etiquetaHotel()
        // de habitaciones.php (clases .hotel-chip-* de custom.css, editables en Ajustes → Colores).
        hotelCorto(codigo) {
            if (codigo === '1_sur') return 'Atankalama';
            if (codigo === 'inn') return 'Atan INN';
            return codigo || '';
        },

        etiquetaHotel(codigo) {
            if (codigo === '1_sur' || codigo === 'inn') return 'hotel-chip-' + codigo;
            return 'text-gray-500 dark:text-gray-400';
        },

        // Recuadro de huéspedes: solo si Cloudbeds dice algo de la pieza (libre y sin datos → nada).
        tieneRecuadroHuespedes(hab) {
            if (!hab) return false;
            return !!(hab.huespedes || hab.huespedes_llegan || (hab.ocupacion && hab.ocupacion !== 'unused'));
        },

        // Encabezado del recuadro: mismo texto que el badge de ocupación (htmlBadgeOcupacion en app.js).
        textoOcupacionRecuadro(ocupacion) {
            var textos = { 'stayover': 'Sigue', 'check-out': 'Se va hoy', 'check-in': 'Llega hoy', 'turnover': 'Cambio' };
            return textos[ocupacion] || 'Huéspedes';
        },

        textoFechasReserva(hab) {
            var partes = [];
            if (hab.fecha_llegada) partes.push('Entrada ' + this.fechaCorta(hab.fecha_llegada));
            if (hab.fecha_salida) partes.push('Salida ' + this.fechaCorta(hab.fecha_salida));
            return partes.join(' · ');
        },

        textoLlegan(n) {
            return (Number(n) === 1 ? 'Llega hoy: ' : 'Llegan hoy: ') + textoPersonas(n);
        },

        // 'YYYY-MM-DD' → 'DD/MM' (formato chileno, sin año: son fechas de la estadía actual).
        fechaCorta(iso) {
            var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || '');
            return m ? m[3] + '/' + m[2] : (iso || '');
        },

        porcentaje(valor) {
            if (!this.data || this.data.progreso.total === 0) return 0;
            return Math.round((valor / this.data.progreso.total) * 100);
        },

        badgeEstado(estado) {
            // Colores por estado: clases semánticas .chip-estado-* (editables en Ajustes → Colores).
            var configs = {
                'pendiente': { texto: 'Pendiente', clase: 'chip-estado-sucia' },
                'en_progreso': { texto: 'En progreso', clase: 'chip-estado-en_progreso' },
                'completada': { texto: 'Completada', clase: 'chip-estado-completada_pendiente_auditoria' },
                'aprobada': { texto: 'Aprobada', clase: 'chip-estado-aprobada' },
                // El trabajador NO distingue "con observación" de "aprobada". Siempre "Aprobada".
                'aprobada_con_observacion': { texto: 'Aprobada', clase: 'chip-estado-aprobada_con_observacion' },
                'rechazada': { texto: 'Rechazada', clase: 'chip-estado-rechazada' },
            };
            var c = configs[estado] || { texto: estado, clase: 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200' };
            return '<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ' + c.clase + '">' + escapeHtml(c.texto) + '</span>';
        },

        reportarProblema() {
            // v7.29 (dec. 19): la pieza en curso o, si no hay, la próxima pendiente (habitacion_actual); el
            // modal parte en «¿Dónde?». Sin ninguna, pregunta desde el hotel.
            var detail = {};
            if (this.data && this.data.habitacion_actual) {
                detail.habitacionId = this.data.habitacion_actual.id;
            }
            window.dispatchEvent(new CustomEvent('abrir-modal-ticket', { detail: detail }));
        },

        abrirSaltar() {
            this.mostrarSaltar = true;
            this.motivoSaltar = null;
            this.errorSaltar = null;
            if (this.motivosSaltar.length === 0) this.cargarMotivosSaltar();
        },

        async cargarMotivosSaltar() {
            this.cargandoMotivosSaltar = true;
            try {
                var r = await apiFetch('/api/listas/saltar');
                if (r && r.ok) {
                    this.motivosSaltar = r.data.opciones || [];
                } else {
                    this.errorSaltar = (r && r.error && r.error.mensaje) || 'No pudimos cargar los motivos.';
                }
            } catch (e) {
                this.errorSaltar = 'No pudimos cargar los motivos, revisa tu conexión.';
            } finally {
                this.cargandoMotivosSaltar = false;
            }
        },

        cerrarSaltar() {
            if (this.saltando) return;
            this.mostrarSaltar = false;
        },

        // Accesibilidad de teclado del modal "No puedo limpiarla ahora" (accesibilidad-teclado.md).
        // Sin letra para los motivos (lista dinámica); "O" en vez de "C" para Confirmar porque
        // "Cancelar" ya usa la C (cOnfirmar).
        manejarAltSaltar(e) {
            if (!this.mostrarSaltar) return;
            if (e.key === 'Alt') { this.altSaltar = true; return; }
            if (!e.altKey || this.saltando) return;
            if (e.code === 'KeyC') { e.preventDefault(); this.cerrarSaltar(); }
            else if (e.code === 'KeyO' && this.motivoSaltarValido) { e.preventDefault(); this.confirmarSaltar(); }
        },

        // Focus trap genérico (accesibilidad-teclado.md): el modal tiene contenido variable
        // (lista de motivos), no un par fijo de botones.
        atraparTabGenerico(e, elModal, activo) {
            if (!activo || !elModal) return;
            var focables = Array.prototype.slice.call(
                elModal.querySelectorAll('button:not([disabled]), [href], input:not([disabled]), textarea:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])')
            );
            if (focables.length === 0) return;
            var primero = focables[0], ultimo = focables[focables.length - 1];
            if (e.shiftKey) {
                if (document.activeElement === primero || !elModal.contains(document.activeElement)) {
                    e.preventDefault(); ultimo.focus();
                }
            } else {
                if (document.activeElement === ultimo || !elModal.contains(document.activeElement)) {
                    e.preventDefault(); primero.focus();
                }
            }
        },

        textoBotonPrincipal() {
            var h = this.data && this.data.habitacion_actual;
            if (this.entrando) return 'Entrando...';
            if (!h) return '';
            // Inicio muestra sucia y rechazada como «pendiente» (HomeController::formatearHabitacion).
            return h.estado === 'en_progreso' ? 'Continuar' : 'Comenzar limpieza';
        },

        // v7.24: un toque. Empieza la limpieza acá (POST /iniciar, el mismo que el botón de la ficha; si ya
        // está en curso solo la retoma) y abre la ficha con el checklist. Antes eran dos toques: «Acceder» y,
        // en la ficha, «Comenzar limpieza».
        async comenzarLimpieza() {
            var h = this.data && this.data.habitacion_actual;
            if (!h || this.entrando) return;
            var destino = u('/habitaciones/' + h.id);
            if (h.estado === 'en_progreso') {
                window.location.href = destino; // ya empezada: solo se retoma
                return;
            }
            this.entrando = true;
            this.errorEntrar = null;
            try {
                var r = await apiPost('/api/habitaciones/' + h.id + '/iniciar', {});
                if (r && r.ok) {
                    // «Entrando...» queda hasta que abra la ficha: así no se puede volver a tocar mientras carga.
                    window.location.href = destino;
                    return;
                }
                this.errorEntrar = (r && r.error && r.error.mensaje) || 'No pudimos empezar la habitación. Intenta de nuevo.';
                this.entrando = false;
                // La pantalla puede estar vieja (p. ej. el sync la aprobó): se recarga para mostrar lo que toca.
                await this.cargar();
            } catch (e) {
                this.errorEntrar = 'No pudimos conectar con el servidor. Revisa tu señal e intenta de nuevo.';
                this.entrando = false;
            }
        },

        // Salta la habitación actual sin pasar por su ficha de detalle. La habitación
        // recién asignada todavía no tiene ejecución en progreso (el trabajador no llegó
        // a tocar "Comenzar limpieza"), así que primero la abrimos con /iniciar —es
        // idempotente, igual que hace habitacion-detalle.php al cargar— y recién ahí
        // /saltar tiene algo que saltar. Mismo backend y mismas reglas de negocio que
        // el flujo "No puedo terminar esta ahora" del detalle; no se duplica lógica.
        async confirmarSaltar() {
            if (this.saltando || !this.motivoSaltarValido || !this.data || !this.data.habitacion_actual) return;
            this.saltando = true;
            this.errorSaltar = null;
            var habitacionId = this.data.habitacion_actual.id;
            try {
                var rIniciar = await apiPost('/api/habitaciones/' + habitacionId + '/iniciar', {});
                if (!rIniciar || !rIniciar.ok) {
                    this.errorSaltar = (rIniciar && rIniciar.error && rIniciar.error.mensaje) || 'No pudimos abrir la habitación.';
                    return;
                }
                var rSaltar = await apiPost('/api/habitaciones/' + habitacionId + '/saltar', { opcion_id: this.motivoSaltar });
                if (!rSaltar || !rSaltar.ok) {
                    this.errorSaltar = (rSaltar && rSaltar.error && rSaltar.error.mensaje) || 'No pudimos registrar el salto.';
                    return;
                }
                this.mostrarSaltar = false;
                await this.cargar();
            } catch (e) {
                this.errorSaltar = 'No pudimos conectar con el servidor.';
            } finally {
                this.saltando = false;
            }
        },

        async cerrarSesion() {
            if (this.cerrando) return;
            this.cerrando = true;
            try {
                await fetch(u('/api/auth/logout'), { method: 'POST' });
            } catch (e) { /* continuar igual */ }
            window.location.href = u('/login');
        },

        async avisarDisponibilidad() {
            if (this.enviandoAviso || this.data.aviso_disponibilidad_enviado_hoy) return;
            this.enviandoAviso = true;
            try {
                var resp = await fetch(u('/api/disponibilidad/avisar'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' }
                });
                var json = await resp.json();
                if (json.ok) {
                    this.data.aviso_disponibilidad_enviado_hoy = true;
                }
            } catch (e) {
                // Silencioso — el usuario puede reintentar
            } finally {
                this.enviandoAviso = false;
            }
        }
    };
}
</script>
