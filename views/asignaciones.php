<?php
/**
 * Vista de Asignaciones.
 * Spec: docs/home-supervisora.md (flujo de asignación y reasignación)
 *
 * DOS MODOS de asignación, elegibles con un interruptor (recordado por dispositivo
 * en localStorage['asignaciones_modo'], default 'tablero'):
 *
 *  · TABLERO (default) — arrastrar-y-soltar. Dos columnas: izquierda = Equipo
 *    (trabajadores, drop zones), derecha = Sin asignar (pool). Se arrastran las
 *    piezas (una o varias) al trabajador para asignar, de un trabajador a otro para
 *    reasignar, de vuelta al pool o con la X para quitar, y dentro del cuadro para
 *    reordenar. Motor con pointer events (mouse + dedo): public/assets/js/drag-asignaciones.js.
 *
 *  · CLÁSICO — el flujo de siempre (chips + modal). Es el respaldo (sobre todo en
 *    teléfono) y queda intacto. No lleva anclas data-tour (las lleva el tablero).
 *
 * Endpoints (ninguno escribe a Cloudbeds):
 *  - GET  /api/asignaciones/vista?hotel=&fecha=
 *  - POST /api/asignaciones            { habitacion_ids, usuario_id, fecha }
 *  - POST /api/asignaciones/auto       { hotel, fecha }
 *  - POST /api/asignaciones/reasignar  { habitacion_id, usuario_id, fecha, opcion_id }  (v7.3: motivo de la lista «reasignar»)
 *  - POST /api/asignaciones/desasignar { habitacion_id, fecha }
 *  - PUT  /api/asignaciones/orden      { usuario_id, fecha, orden: [habitacion_id...] }
 *
 * Piezas EN PROGRESO: reasignarlas o quitarlas le borra lo avanzado al trabajador, así que
 * solo se puede con asignaciones.mover_en_progreso (Admin por defecto). Sin ese permiso se
 * ven con candado, sin arrastre ni botones (el backend lo exige igual, 403).
 *
 * Variable requerida: $usuario (Atankalama\Limpieza\Models\Usuario)
 */

require_once __DIR__ . '/componentes/avatar.php';
require_once __DIR__ . '/componentes/candado-en-progreso.php';
?>

<div x-data="asignacionesApp()"
     x-init="cargar(); iniciarRefresco(); vigilarAnchoMobil();"
     @visibilitychange.window="alVolverVisible()">

    <!-- Header sticky -->
    <header class="sticky top-0 z-40 bg-white dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700 px-4 py-3">
        <div class="flex items-center justify-between max-w-7xl mx-auto gap-3">
            <div class="flex items-center gap-2 min-w-0">
                <a href="<?= u('/home') ?>" aria-label="Volver"
                   class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700">
                    <i data-lucide="arrow-left" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
                </a>
                <div class="min-w-0">
                    <p class="text-lg font-semibold text-gray-900 dark:text-gray-100">Asignaciones</p>
                    <div class="relative" data-tour="asig.hotel" x-data="{ abierto: false }" @click.outside="abierto = false">
                        <button @click="abierto = !abierto"
                                class="text-xs text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-100 inline-flex items-center gap-1">
                            <span x-text="etiquetaHotel()"></span>
                            <i data-lucide="chevron-down" class="w-3 h-3"></i>
                        </button>
                        <div x-show="abierto" x-cloak
                             class="absolute left-0 top-full mt-1 z-50 bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-lg shadow-lg overflow-hidden min-w-[180px]">
                            <template x-for="op in hotelOpciones" :key="op.valor">
                                <button @click="setHotel(op.valor); abierto = false"
                                        :class="hotel === op.valor ? 'bg-blue-50 dark:bg-blue-900/30 text-blue-700 dark:text-blue-300' : 'text-gray-700 dark:text-gray-200'"
                                        class="block w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 dark:hover:bg-gray-700 min-h-[44px]">
                                    <span x-text="op.etiqueta"></span>
                                </button>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
            <div class="flex items-center gap-1 flex-shrink-0">
                <?php if ($usuario->tienePermiso('cambio_tarea.registrar')): ?>
                <!-- v7.16: acceso a «Cambio Tarea» (horas de Aseo en otra área), también en el celular. -->
                <a href="<?= u('/cambio-tarea') ?>" title="Cambio Tarea: horas en otra área" aria-label="Cambio Tarea"
                   class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-800">
                    <i data-lucide="shuffle" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
                </a>
                <?php endif; ?>
                <button @click="cargar()" :disabled="cargando"
                        class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-800"
                        aria-label="Refrescar">
                    <span :class="cargando ? 'animate-spin' : ''" class="inline-flex">
                        <i data-lucide="rotate-cw" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
                    </span>
                </button>
                <?php include __DIR__ . '/componentes/boton-tema.php'; ?>
            </div>
        </div>

        <!-- Navegador de fecha: por defecto hoy; permite planificar días futuros
             (turnos de 4/7/10 días, habitaciones que se repiten en la semana). -->
        <div class="flex items-center justify-center gap-2 max-w-7xl mx-auto mt-2" data-tour="asig.fecha">
            <button @click="irADia(-1)" aria-label="Día anterior"
                    class="min-h-[40px] min-w-[40px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700">
                <i data-lucide="chevron-left" class="w-4 h-4 text-gray-600 dark:text-gray-400"></i>
            </button>
            <span class="text-sm font-medium min-w-[9rem] text-center"
                  :class="esHoy ? 'text-gray-900 dark:text-gray-100' : 'text-blue-600 dark:text-blue-400'"
                  x-text="etiquetaFecha"></span>
            <button @click="irADia(1)" aria-label="Día siguiente"
                    class="min-h-[40px] min-w-[40px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700">
                <i data-lucide="chevron-right" class="w-4 h-4 text-gray-600 dark:text-gray-400"></i>
            </button>
            <button x-show="!esHoy" x-cloak @click="irAHoy()"
                    class="min-h-[40px] px-3 text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline">
                Hoy
            </button>
        </div>
    </header>

    <!-- Aviso: planificando un día futuro, que trae solo lo que ese día necesita limpieza según las
         reservas de Cloudbeds (v7.15). -->
    <div x-show="esFuturo" x-cloak
         class="bg-blue-50 dark:bg-blue-900/20 text-blue-800 dark:text-blue-200 px-4 py-2 text-sm text-center">
        Planificando <span x-text="etiquetaFecha.toLowerCase()"></span> — el refresco automático está pausado.
        <span x-show="reservasOk()" class="block text-xs mt-0.5">
            Se muestran las piezas que ese día necesitan limpieza, según las reservas de Cloudbeds.
        </span>
    </div>
    <!-- v7.20: un día pasado es un registro: lo que limpió cada persona, solo para ver. -->
    <div x-show="esPasado" x-cloak
         class="bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-200 px-4 py-2 text-sm text-center">
        Registro del <span x-text="etiquetaFecha.toLowerCase()"></span>: queda solo para ver.
    </div>
    <!-- v7.15: si Cloudbeds no contestó para un hotel, ese hotel muestra todo, sin etiquetas. -->
    <div x-show="esFuturo && hotelesSinReservas().length > 0" x-cloak
         class="bg-amber-50 dark:bg-amber-900/20 text-amber-800 dark:text-amber-200 px-4 py-2 text-sm text-center">
        No pudimos consultar las reservas de Cloudbeds de <span x-text="hotelesSinReservas().join(' y ')"></span>:
        ahí se muestran todas las habitaciones. Prueba de nuevo con el botón de refrescar.
    </div>

    <!-- Banner sin conexión -->
    <div x-show="sinConexion" x-cloak
         class="bg-yellow-100 dark:bg-yellow-900/30 text-yellow-800 dark:text-yellow-200 px-4 py-2 text-sm text-center">
        Sin conexión a internet.
    </div>

    <!-- Toast -->
    <div x-show="toast.visible" x-cloak
         x-transition:enter="transition ease-out duration-200"
         x-transition:enter-start="opacity-0 -translate-y-2"
         x-transition:enter-end="opacity-100 translate-y-0"
         class="fixed top-20 left-1/2 -translate-x-1/2 z-50 px-4 py-3 rounded-lg shadow-lg text-white text-sm font-medium max-w-sm w-[90%] text-center"
         :class="toast.tipo === 'exito' ? 'bg-green-600' : 'bg-red-600'"
         x-text="toast.mensaje"></div>

    <!-- Carga inicial -->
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

    <!-- Error -->
    <template x-if="error && !data">
        <div class="min-h-[60vh] flex items-center justify-center px-4">
            <div class="text-center max-w-xs">
                <i data-lucide="alert-circle" class="w-12 h-12 text-red-500 mx-auto mb-3"></i>
                <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">Error al cargar</h2>
                <p class="text-gray-600 dark:text-gray-400 mb-4" x-text="error"></p>
                <button @click="cargar()"
                        class="min-h-[44px] px-6 py-2 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg transition">
                    Reintentar
                </button>
            </div>
        </div>
    </template>

    <!-- v7.20 (reunión del 08/11/2026): Registro de un día pasado, por persona, con el estado de cada limpieza. -->
    <template x-if="data && data.registro">
        <main class="px-3 md:px-4 py-4 max-w-3xl mx-auto pb-24 md:pb-8">
            <template x-if="data.registro.length > 0">
                <div class="relative max-w-sm mb-3">
                    <label class="sr-only" for="registro-buscar-persona">Buscar persona</label>
                    <i data-lucide="search" class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none"></i>
                    <input id="registro-buscar-persona" x-model="busquedaEquipo" type="text"
                           placeholder="Buscar persona por nombre..."
                           class="w-full pl-9 pr-3 py-2 min-h-[44px] border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 rounded-lg text-sm">
                </div>
            </template>
            <template x-if="data.registro.length === 0">
                <div class="min-h-[40vh] flex items-center justify-center px-4">
                    <div class="text-center max-w-xs">
                        <i data-lucide="calendar-x" class="w-12 h-12 text-gray-400 mx-auto mb-3"></i>
                        <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">Sin limpiezas registradas</h2>
                        <p class="text-gray-600 dark:text-gray-400">Ese día nadie terminó limpiezas ni quedaron tarjetas asignadas.</p>
                    </div>
                </div>
            </template>
            <template x-if="data.registro.length > 0 && registroVisible().length === 0">
                <p class="text-center py-6 text-sm text-gray-600 dark:text-gray-400">Sin coincidencias para "<span x-text="busquedaEquipo"></span>".</p>
            </template>

            <div class="space-y-2">
                <template x-for="p in registroVisible()" :key="p.usuario_id">
                    <section class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
                        <button type="button" @click="alternarRegistro(p.usuario_id)"
                                :aria-expanded="registroAbierto(p.usuario_id) ? 'true' : 'false'"
                                class="w-full min-h-[56px] px-4 py-2 flex items-center gap-3 text-left hover:bg-gray-50 dark:hover:bg-gray-700 transition">
                            <span class="inline-flex flex-shrink-0 transition-transform" :class="registroAbierto(p.usuario_id) ? 'rotate-90' : ''">
                                <i data-lucide="chevron-right" class="w-4 h-4 text-gray-500 dark:text-gray-400"></i>
                            </span>
                            <span class="flex-1 min-w-0">
                                <span class="block truncate text-sm font-semibold text-gray-900 dark:text-gray-100" x-text="p.nombre"></span>
                                <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="resumenRegistro(p)"></span>
                            </span>
                        </button>
                        <div x-show="registroAbierto(p.usuario_id)" class="border-t border-gray-200 dark:border-gray-700">
                            <ul class="divide-y divide-gray-100 dark:divide-gray-700">
                                <template x-for="l in p.limpiezas" :key="l.ejecucion_id">
                                    <li class="px-4 py-2.5 flex items-center gap-3">
                                        <span class="w-16 flex-shrink-0 truncate text-sm font-bold text-gray-900 dark:text-gray-100" x-text="l.numero"></span>
                                        <span class="flex-1 min-w-0">
                                            <span class="block text-xs text-gray-700 dark:text-gray-300" x-text="l.pasada + ' · ' + l.hora_fin"></span>
                                            <span class="block truncate text-xs text-gray-500 dark:text-gray-400"
                                                  x-text="l.es_relimpieza_entrega ? 'Re-limpieza de Recepción · ' + l.hotel_nombre : l.hotel_nombre"></span>
                                        </span>
                                        <span class="flex-shrink-0 inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium"
                                              :class="chipRegistro(l.estado)" x-text="etiquetaEstadoHab(l.estado)"></span>
                                    </li>
                                </template>
                            </ul>
                            <template x-if="p.sin_limpiar.length > 0">
                                <div class="border-t border-gray-200 dark:border-gray-700">
                                    <p class="px-4 pt-2.5 text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">Le quedaron sin limpiar</p>
                                    <ul>
                                        <template x-for="s in p.sin_limpiar" :key="s.habitacion_id">
                                            <li class="px-4 py-2 flex items-center gap-3">
                                                <span class="w-16 flex-shrink-0 truncate text-sm font-bold text-gray-900 dark:text-gray-100" x-text="s.numero"></span>
                                                <span class="flex-1 min-w-0 truncate text-xs text-gray-500 dark:text-gray-400" x-text="s.hotel_nombre"></span>
                                                <span class="flex-shrink-0 inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium chip-estado-sucia">Sin limpiar</span>
                                            </li>
                                        </template>
                                    </ul>
                                </div>
                            </template>
                        </div>
                    </section>
                </template>
            </div>
        </main>
    </template>

    <template x-if="data && !data.registro">
        <div>

            <!-- v7.25 (reunión del 08/11/2026): pestañas Día | Noche, compartidas por Tablero y Clásico. Cada
                 una trae sus piezas sin asignar (según la chapa) y, de cada persona, solo sus tarjetas de esa
                 ventana. Lo que se asigna en Noche queda como tarjeta de noche (franja 'noche'). Ver
                 docs/asignacion.md §3.4. -->
            <div class="px-3 md:px-4 pt-3 max-w-7xl mx-auto">
                <div class="inline-flex items-center rounded-lg border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800 p-0.5"
                     role="tablist" aria-label="Ventana" data-tour="asig.ventana">
                    <template x-for="v in ventanas" :key="v.valor">
                        <button type="button" role="tab" @click="setVentana(v.valor)"
                                :aria-selected="ventana === v.valor ? 'true' : 'false'"
                                :class="ventana === v.valor ? 'bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100 shadow-sm' : 'text-gray-500 dark:text-gray-400'"
                                class="min-h-[44px] px-4 text-sm font-medium rounded-md inline-flex items-center gap-2 transition">
                            <span x-html="v.svg" class="inline-flex"></span>
                            <span x-text="v.label"></span>
                            <span class="text-xs bg-rose-100 dark:bg-rose-900/40 text-rose-800 dark:text-rose-200 px-2 py-0.5 rounded-full"
                                  :title="'Sin asignar en ' + v.label" x-text="contarVentana(v.valor)"></span>
                        </button>
                    </template>
                </div>
            </div>

            <!-- Buscador de "Equipo del día" (compartido por Tablero y Clásico) -->
            <div class="px-3 md:px-4 pt-3 max-w-7xl mx-auto">
                <label class="sr-only" for="asig-buscar-trabajador">Buscar persona</label>
                <div class="relative max-w-sm">
                    <i data-lucide="search" class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none"></i>
                    <input id="asig-buscar-trabajador" x-model="busquedaEquipo" type="text"
                           placeholder="Buscar persona por nombre..."
                           class="w-full pl-9 pr-3 py-2 min-h-[44px] border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 rounded-lg text-sm">
                </div>
                <button x-show="busquedaEquipo" x-cloak @click="busquedaEquipo = ''"
                        class="text-xs text-gray-500 dark:text-gray-400 hover:underline mt-1">
                    Limpiar búsqueda
                </button>

                <!-- Pestañas del equipo (v7.14), compartidas por Tablero y Clásico: «Aseo» es el
                     personal de aseo con turno; «Otros», la gente de otras áreas que limpia (Apoyo,
                     Recepción, Mantención), tenga o no turno. Ver PersonalAsignableService. -->
                <div class="mt-3 inline-flex items-center rounded-lg border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800 p-0.5"
                     role="tablist" aria-label="Equipo">
                    <template x-for="g in gruposEquipo" :key="g.valor">
                        <button type="button" role="tab" @click="setGrupoEquipo(g.valor)"
                                :aria-selected="grupoEquipo === g.valor ? 'true' : 'false'"
                                :class="grupoEquipo === g.valor ? 'bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100 shadow-sm' : 'text-gray-500 dark:text-gray-400'"
                                class="min-h-[44px] px-4 text-sm font-medium rounded-md inline-flex items-center gap-2 transition">
                            <span x-text="g.label"></span>
                            <span class="text-xs bg-blue-100 dark:bg-blue-900/40 text-blue-800 dark:text-blue-200 px-2 py-0.5 rounded-full"
                                  x-text="contarGrupo(g.valor)"></span>
                        </button>
                    </template>
                </div>
            </div>

            <!-- Barra de modo (compartida por ambos modos) -->
            <div class="px-3 md:px-4 pt-3 max-w-7xl mx-auto flex items-center justify-between gap-2">
                <div class="inline-flex items-center rounded-lg border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800 p-0.5">
                    <!-- En celular no hay Tablero (arrastrar y soltar no funciona bien con
                         el dedo en listas largas) — solo Clásico. En PC se mantienen ambos. -->
                    <button @click="setModo('tablero')"
                            :class="modo === 'tablero' ? 'bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100 shadow-sm' : 'text-gray-500 dark:text-gray-400'"
                            class="hidden sm:inline-flex min-h-[36px] px-3 text-sm font-medium rounded-md items-center gap-1.5 transition">
                        <i data-lucide="layout-grid" class="w-4 h-4"></i> Tablero
                    </button>
                    <button @click="setModo('clasico')"
                            :class="modo === 'clasico' ? 'bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100 shadow-sm' : 'text-gray-500 dark:text-gray-400'"
                            class="min-h-[36px] px-3 text-sm font-medium rounded-md inline-flex items-center gap-1.5 transition">
                        <i data-lucide="list" class="w-4 h-4"></i> Clásico
                    </button>
                </div>
                <p x-show="esTactil && modo === 'tablero'" class="text-[11px] text-gray-500 dark:text-gray-400 text-right">
                    ¿Te cuesta arrastrar? Usa «Clásico».
                </p>
            </div>

            <!-- ═══════════════════════════ MODO TABLERO ═══════════════════════════ -->
            <template x-if="modo === 'tablero'">
                <main class="px-3 md:px-4 py-4 max-w-7xl mx-auto pb-24 md:pb-8">
                    <div class="grid grid-cols-1 md:grid-cols-[1fr_20rem] lg:grid-cols-[1fr_24rem] gap-4 items-start">

                        <!-- IZQUIERDA: Equipo (drop zones). En móvil va debajo del pool. -->
                        <section data-tour="asig.equipo" class="order-2 md:order-1">
                            <div class="flex items-center justify-between mb-2">
                                <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100 inline-flex items-center gap-2">
                                    <i data-lucide="users" class="w-4 h-4 text-blue-600 dark:text-blue-400"></i>
                                    Equipo del día
                                    <span class="text-xs bg-blue-100 dark:bg-blue-900/40 text-blue-800 dark:text-blue-200 px-2 py-0.5 rounded-full"
                                          x-text="equipoDelGrupo().length"></span>
                                </h2>
                            </div>

                            <template x-if="equipoDelGrupo().length === 0">
                                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-5 text-center">
                                    <i data-lucide="user-x" class="w-8 h-8 text-gray-400 mx-auto mb-2"></i>
                                    <p class="text-sm text-gray-600 dark:text-gray-400" x-text="textoEquipoVacio()"></p>
                                </div>
                            </template>

                            <template x-if="equipoDelGrupo().length > 0 && trabajadoresEquipoFiltrados().length === 0">
                                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-5 text-center">
                                    <i data-lucide="search-x" class="w-8 h-8 text-gray-400 mx-auto mb-2"></i>
                                    <p class="text-sm text-gray-600 dark:text-gray-400">Sin coincidencias para "<span x-text="busquedaEquipo"></span>".</p>
                                </div>
                            </template>

                            <template x-if="trabajadoresEquipoFiltrados().length > 0">
                                <div class="space-y-2">
                                    <template x-for="tr in trabajadoresEquipoFiltrados()" :key="tr.usuario.id">
                                        <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4 transition"
                                             data-drop="worker" :data-worker-id="tr.usuario.id">
                                            <div class="flex items-start gap-3 mb-3">
                                                <span x-html="avatarUsuario(tr.usuario)"></span>
                                                <div class="flex-1 min-w-0">
                                                    <p class="font-semibold text-gray-900 dark:text-gray-100 truncate" x-text="tr.usuario.nombre"></p>
                                                    <p class="text-xs text-gray-600 dark:text-gray-400 mt-0.5">
                                                        <span x-text="progresoDe(tr).completadas"></span>/<span x-text="progresoDe(tr).total"></span> completadas ·
                                                        <span x-text="progresoDe(tr).en_progreso + progresoDe(tr).pendientes"></span> pendientes
                                                        <template x-if="progresoDe(tr).rechazadas > 0">
                                                            <span class="text-red-600 dark:text-red-400"> · <span x-text="progresoDe(tr).rechazadas"></span> rechazadas</span>
                                                        </template>
                                                    </p>
                                                </div>
                                                <!-- v7.30: reasignación masiva de esta persona -->
                                                <button type="button" x-show="moviblesMasiva(tr).length > 0" @click="alternarMasiva(tr)" :aria-pressed="enMasiva(tr) ? 'true' : 'false'"
                                                        :class="enMasiva(tr) ? 'bg-blue-600 border-blue-600 text-white' : 'border-blue-300 dark:border-blue-700 text-blue-700 dark:text-blue-300 hover:bg-blue-50 dark:hover:bg-blue-900/30'"
                                                        class="flex-shrink-0 min-h-[44px] px-2.5 rounded-lg border text-xs font-semibold leading-tight text-center transition">
                                                    Reasignación<br class="sm:hidden"> masiva
                                                </button>
                                            </div>
                                            <label x-show="enMasiva(tr) && paraTodasMasiva(tr).length > 0"
                                                   class="flex items-center gap-3 min-h-[44px] px-2.5 mb-1.5 rounded-lg bg-blue-50 dark:bg-blue-900/30 text-sm font-medium text-blue-900 dark:text-blue-100 cursor-pointer">
                                                <input type="checkbox" class="w-5 h-5 flex-shrink-0 accent-blue-600" :checked="todasMasiva(tr)" @change="marcarTodasMasiva(tr)">
                                                <span x-text="(todasMasiva(tr) ? 'Deseleccionar todas (' : 'Seleccionar todas (') + paraTodasMasiva(tr).length + ')'"></span>
                                            </label>

                                            <template x-if="colaVentana(tr).length === 0">
                                                <p class="text-xs text-gray-500 dark:text-gray-400 italic border border-dashed border-gray-300 dark:border-gray-600 rounded-lg py-3 text-center">
                                                    Arrastra piezas acá.
                                                </p>
                                            </template>

                                            <ul data-cola class="space-y-1.5" x-show="colaVentana(tr).length > 0">
                                                <template x-for="hab in colaVentana(tr)" :key="hab.habitacion_id">
                                                    <li data-room-slot class="flex items-center gap-1.5">
                                                        <div class="flex-1 flex items-center gap-2 min-w-0 px-2.5 py-2 bg-gray-50 dark:bg-gray-700/50 rounded-lg select-none"
                                                             :class="esReasignable(hab.estado) || esBloqueadaEnProgreso(hab.estado) ? '' : 'opacity-60'"
                                                             x-bind:data-drag-room="esReasignable(hab.estado) && !enMasiva(tr) ? '' : null"
                                                             :data-room-id="hab.habitacion_id"
                                                             :data-room-estado="hab.estado"
                                                             data-room-origin="worker"
                                                             :data-worker-id="tr.usuario.id"
                                                             @click="marcarMasiva(tr, hab)"
                                                             @pointerdown="iniciarDrag($event)">
                                                            <template x-if="enMasiva(tr) && hab.id && esReasignable(hab.estado)">
                                                                <input type="checkbox" class="w-5 h-5 flex-shrink-0 accent-blue-600" :checked="masiva.sel.includes(hab.id)"
                                                                       @click.stop @change="marcarMasiva(tr, hab)" :aria-label="'Seleccionar habitación ' + hab.numero">
                                                            </template>
                                                            <span class="font-semibold text-sm text-gray-900 dark:text-gray-100 truncate" x-text="hab.numero"></span>
                                                            <template x-if="chapaCorta(hab.chapa)">
                                                                <span class="px-1 py-0.5 rounded text-[10px] font-bold leading-none flex-shrink-0" :class="chapaCorta(hab.chapa).c" :title="chapaCorta(hab.chapa).title" x-text="chapaCorta(hab.chapa).t"></span>
                                                            </template>
                                                            <span class="hidden sm:inline text-[10px] text-gray-500 dark:text-gray-400 flex-shrink-0" x-text="hab.tipo_nombre"></span>
                                                            <template x-if="!colaConTipoDia(hab)">
                                                                <span class="text-[10px] px-1.5 py-0.5 rounded flex-shrink-0"
                                                                      :class="claseBadgeHab(hab.estado)">
                                                                    <span class="sm:hidden" x-text="etiquetaEstadoHabCorta(hab.estado)"></span>
                                                                    <span class="hidden sm:inline" x-text="etiquetaEstadoHab(hab.estado)"></span>
                                                                </span>
                                                            </template>
                                                            <template x-if="colaConTipoDia(hab) && etiquetaDia(hab.tipo_dia)">
                                                                <span class="text-[10px] font-semibold px-1.5 py-0.5 rounded flex-shrink-0"
                                                                      :class="etiquetaDia(hab.tipo_dia).c" x-text="etiquetaDia(hab.tipo_dia).t"></span>
                                                            </template>
                                                            <template x-if="hab.franja">
                                                                <span class="hidden sm:inline text-[10px] px-1.5 py-0.5 rounded bg-teal-100 dark:bg-teal-900/40 text-teal-800 dark:text-teal-200 capitalize flex-shrink-0"
                                                                      x-text="hab.franja"></span>
                                                            </template>
                                                        </div>
                                                        <template x-if="esReasignable(hab.estado) && !enMasiva(tr)">
                                                            <button @click="_dropEnPool([hab.habitacion_id], 'worker')"
                                                                    title="Quitar (dejar sin asignar)" aria-label="Quitar asignación"
                                                                    class="min-h-[36px] min-w-[36px] flex items-center justify-center rounded-lg
                                                                           border border-red-200 dark:border-red-800 text-red-600 dark:text-red-400
                                                                           hover:bg-red-50 dark:hover:bg-red-900/20 transition flex-shrink-0">
                                                                <i data-lucide="x" class="w-4 h-4"></i>
                                                            </button>
                                                        </template>
                                                        <template x-if="esBloqueadaEnProgreso(hab.estado)">
                                                            <span role="img" title="<?= avisoEnProgreso() ?>" aria-label="<?= avisoEnProgreso() ?>"
                                                                  class="min-h-[36px] min-w-[36px] flex items-center justify-center text-amber-600 dark:text-amber-400 flex-shrink-0">
                                                                <?= svgCandado() ?>
                                                            </span>
                                                        </template>
                                                    </li>
                                                </template>
                                            </ul>
                                            <template x-if="tieneBloqueadaEnProgreso(tr)">
                                                <p class="mt-1.5 flex items-center gap-1.5 text-xs text-amber-700 dark:text-amber-300">
                                                    <?= svgCandado() ?>
                                                    <span><?= avisoEnProgreso() ?>.</span>
                                                </p>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </section>

                        <!-- DERECHA: Sin asignar (pool). Sticky en desktop, arriba en móvil. -->
                        <section data-tour="asig.sin-asignar" class="order-1 md:order-2 md:sticky md:top-[76px]">
                            <div class="flex items-center justify-between mb-2 gap-2">
                                <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100 inline-flex items-center gap-2">
                                    <i data-lucide="clipboard-list" class="w-4 h-4 text-rose-600 dark:text-rose-400"></i>
                                    Sin asignar
                                    <span class="text-xs bg-rose-100 dark:bg-rose-900/40 text-rose-800 dark:text-rose-200 px-2 py-0.5 rounded-full"
                                          x-text="contarPool()"></span>
                                </h2>
                                <!-- v7.25: «Auto» solo en Día (nunca reparte piezas Noche: se asignan a mano en Noche). -->
                                <template x-if="puedeAutoAsignar && ventana === 'dia' && poolVentana().length > 0 && data.trabajadores.length > 0">
                                    <button @click="autoAsignar()" :disabled="autoEjecutando" data-tour="asig.auto"
                                            class="min-h-[36px] px-3 py-1.5 text-sm font-medium rounded-lg bg-violet-600 hover:bg-violet-700 text-white transition inline-flex items-center gap-1.5 disabled:opacity-50 flex-shrink-0">
                                        <i data-lucide="shuffle" class="w-4 h-4"></i>
                                        <span x-text="autoEjecutando ? 'Asignando...' : 'Auto'"></span>
                                    </button>
                                </template>
                            </div>

                            <div data-drop="pool"
                                 class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-3 space-y-3 min-h-[80px] md:max-h-[calc(100vh-8rem)] md:overflow-y-auto scrollbar-thin">

                                <?php include __DIR__ . '/componentes/filtro-dia-pool.php'; ?>
                                <?php include __DIR__ . '/componentes/noche-en-espera.php'; ?>

                                <template x-if="!nocheEnEspera && contarPool() === 0">
                                    <div class="text-center py-4">
                                        <i data-lucide="check-circle-2" class="w-8 h-8 text-green-500 mx-auto mb-2"></i>
                                        <p class="text-sm text-gray-600 dark:text-gray-400">Todo asignado. Arrastra acá para quitar.</p>
                                    </div>
                                </template>
                                <template x-if="filtroDiaSinPiezas()">
                                    <p class="text-center py-4 text-sm text-gray-600 dark:text-gray-400" x-text="textoFiltroDiaVacio()"></p>
                                </template>

                                <!-- Sin asignar, agrupadas por hotel -> edificio -> piso -->
                                <template x-for="grupo in sinAsignarAgrupado()" :key="grupo.key">
                                    <div>
                                        <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-2"
                                           x-text="grupo.titulo + ' · ' + grupo.habitaciones.length"></p>
                                        <div class="flex flex-wrap gap-2">
                                            <template x-for="hab in grupo.habitaciones" :key="hab.id">
                                                <div class="min-h-[40px] px-3 py-1.5 text-sm font-semibold rounded-lg border inline-flex items-center gap-1.5 select-none transition"
                                                     :class="seleccionadas.includes(hab.id) ? 'bg-green-600 text-white border-green-600 ring-2 ring-green-300 dark:ring-green-500 ring-offset-1 dark:ring-offset-gray-800 shadow-md' : colorEstadoPool(hab.estado)"
                                                     data-drag-room :data-room-id="hab.id" :data-room-estado="hab.estado" data-room-origin="pool"
                                                     @pointerdown="iniciarDrag($event)">
                                                    <template x-if="dotOcupacion(hab.cb_frontdesk_status)">
                                                        <span class="w-2 h-2 rounded-full flex-shrink-0" :class="dotOcupacion(hab.cb_frontdesk_status).c" :title="dotOcupacion(hab.cb_frontdesk_status).t"></span>
                                                    </template>
                                                    <span x-text="hab.numero"></span>
                                                    <template x-if="chapaCorta(hab.chapa)">
                                                        <span class="px-1 py-0.5 rounded text-[10px] font-bold leading-none flex-shrink-0" :class="chapaCorta(hab.chapa).c" :title="chapaCorta(hab.chapa).title" x-text="chapaCorta(hab.chapa).t"></span>
                                                    </template>
                                                    <template x-if="esFuturo && etiquetaDia(hab.tipo_dia)">
                                                        <span class="px-1.5 py-0.5 rounded text-[11px] font-semibold leading-none" :class="etiquetaDia(hab.tipo_dia).c" x-text="etiquetaDia(hab.tipo_dia).t"></span>
                                                    </template>
                                                    <span class="text-[10px] font-normal opacity-75" x-text="hab.tipo_nombre"></span>
                                                </div>
                                            </template>
                                        </div>
                                    </div>
                                </template>

                                <!-- v7.25: Día/Noche barridas que siguen con la tarjeta de la mañana (solo en Noche, hoy). -->
                                <template x-if="barridasVentana().length > 0">
                                    <div class="pt-3 border-t border-gray-200 dark:border-gray-700">
                                        <p class="text-xs font-semibold text-amber-800 dark:text-amber-300 inline-flex items-center gap-1 mb-1">
                                            <i data-lucide="sunset" class="w-3.5 h-3.5"></i> <span x-text="tituloBarridas()"></span>
                                        </p>
                                        <p class="text-[11px] text-gray-500 dark:text-gray-400 mb-2" x-text="textoBarridas()"></p>
                                        <template x-for="grupo in agruparPorUbicacion(barridasVentana())" :key="grupo.key">
                                            <div class="mb-2">
                                                <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-2"
                                                   x-text="grupo.titulo + ' · ' + grupo.habitaciones.length"></p>
                                                <div class="flex flex-wrap gap-2">
                                                    <template x-for="hab in grupo.habitaciones" :key="hab.id">
                                                        <div class="min-h-[40px] px-3 py-1.5 text-sm font-semibold rounded-lg border inline-flex items-center gap-1.5 select-none transition"
                                                             :class="seleccionadas.includes(hab.id) ? 'bg-green-600 text-white border-green-600 ring-2 ring-green-300 dark:ring-green-500 ring-offset-1 dark:ring-offset-gray-800 shadow-md' : colorEstadoPool(hab.estado)"
                                                             :title="'En la cola de ' + hab.asignada_a"
                                                             data-drag-room :data-room-id="hab.id" data-room-estado="sucia" data-room-origin="pool"
                                                             @pointerdown="iniciarDrag($event)">
                                                            <span x-text="hab.numero"></span>
                                                            <template x-if="chapaCorta(hab.chapa)">
                                                                <span class="px-1 py-0.5 rounded text-[10px] font-bold leading-none flex-shrink-0" :class="chapaCorta(hab.chapa).c" :title="chapaCorta(hab.chapa).title" x-text="chapaCorta(hab.chapa).t"></span>
                                                            </template>
                                                            <span class="text-[10px] font-normal opacity-75 max-w-[9rem] truncate" x-text="'de ' + hab.asignada_a"></span>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <!-- Volver a limpiar (2ª limpieza del día) -->
                                <template x-if="reLimpiarVentana().length > 0">
                                    <div class="pt-3 border-t border-gray-200 dark:border-gray-700">
                                        <p class="text-xs font-semibold text-teal-700 dark:text-teal-300 inline-flex items-center gap-1 mb-1">
                                            <i data-lucide="rotate-cw" class="w-3.5 h-3.5"></i> Volver a limpiar
                                        </p>
                                        <p class="text-[11px] text-gray-500 dark:text-gray-400 mb-2">Al asignarlas se re-abren y la limpieza arranca de cero.</p>
                                        <template x-for="grupo in reLimpiarAgrupado()" :key="grupo.key">
                                            <div class="mb-2">
                                                <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-2"
                                                   x-text="grupo.titulo + ' · ' + grupo.habitaciones.length"></p>
                                                <div class="flex flex-wrap gap-2">
                                                    <template x-for="hab in grupo.habitaciones" :key="hab.id">
                                                        <div class="min-h-[40px] px-3 py-1.5 text-sm font-semibold rounded-lg border border-teal-300 dark:border-teal-700 inline-flex items-center gap-1.5 select-none transition"
                                                             :class="seleccionadas.includes(hab.id) ? 'bg-green-600 text-white border-green-600 ring-2 ring-green-300 dark:ring-green-500 ring-offset-1 dark:ring-offset-gray-800 shadow-md' : 'bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100 hover:bg-blue-50 dark:hover:bg-gray-600 hover:border-blue-300 dark:hover:border-blue-500'"
                                                             data-drag-room :data-room-id="hab.id" data-room-estado="sucia" data-room-origin="pool"
                                                             @pointerdown="iniciarDrag($event)">
                                                            <span x-text="hab.numero"></span>
                                                            <span class="text-[10px] font-normal opacity-75" x-text="hab.tipo_nombre"></span>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>

                            <p class="text-[11px] text-gray-400 dark:text-gray-500 mt-2 px-1">
                                Toca para elegir varias; arrastra al trabajador para asignar. Arrastra de vuelta acá (o la X) para quitar.
                            </p>
                        </section>

                    </div>
                </main>
            </template>

            <!-- ═══════════════════════════ MODO CLÁSICO (respaldo) ═══════════════════════════ -->
            <!-- Flujo de siempre (chips + modal). Sin anclas data-tour (las lleva el tablero). -->
            <template x-if="modo === 'clasico'">
                <div>
                    <main class="pb-32 md:pb-8 px-4 py-4 max-w-5xl mx-auto space-y-6">

                        <!-- Sección: Sin asignar. Acordeón solo en celular (mismo patrón que
                             "Volver a limpiar" y las fichas de "Equipo"). -->
                        <section x-data="{ abierta: false }">
                            <div class="flex items-center justify-between mb-2 gap-2">
                                <button type="button" @click="abierta = !abierta" :aria-expanded="abierta"
                                        class="flex items-center gap-2 text-left cursor-pointer sm:cursor-default">
                                    <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100 inline-flex items-center gap-2">
                                        <i data-lucide="clipboard-list" class="w-4 h-4 text-rose-600 dark:text-rose-400"></i>
                                        Sin asignar
                                        <span class="text-xs bg-rose-100 dark:bg-rose-900/40 text-rose-800 dark:text-rose-200 px-2 py-0.5 rounded-full"
                                              x-text="poolVentana().length"></span>
                                    </h2>
                                    <i data-lucide="chevron-down" class="sm:hidden w-4 h-4 text-gray-400 flex-shrink-0 transition-transform"
                                       :class="abierta ? 'rotate-180' : ''"></i>
                                </button>
                                <!-- v7.25: «Auto» solo en Día (nunca reparte piezas Noche: se asignan a mano en Noche). -->
                                <template x-if="puedeAutoAsignar && ventana === 'dia' && poolVentana().length > 0 && data.trabajadores.length > 0">
                                    <button @click="autoAsignar()" :disabled="autoEjecutando"
                                            class="min-h-[40px] px-3 py-1.5 text-sm font-medium rounded-lg bg-violet-600 hover:bg-violet-700 text-white transition inline-flex items-center gap-1.5 disabled:opacity-50 flex-shrink-0">
                                        <i data-lucide="shuffle" class="w-4 h-4"></i>
                                        <span x-text="autoEjecutando ? 'Asignando...' : 'Auto-asignar'"></span>
                                    </button>
                                </template>
                            </div>

                            <div :class="abierta ? '' : 'hidden sm:block'">
                            <template x-if="nocheEnEspera || nocheSoloEsperan">
                                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4 mb-3">
                                    <?php include __DIR__ . '/componentes/noche-en-espera.php'; ?>
                                </div>
                            </template>
                            <template x-if="!nocheEnEspera && poolVentana().length === 0">
                                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-5 text-center">
                                    <i data-lucide="check-circle-2" class="w-8 h-8 text-green-500 mx-auto mb-2"></i>
                                    <p class="text-sm text-gray-600 dark:text-gray-400" x-text="textoPoolVacio()"></p>
                                </div>
                            </template>

                            <template x-if="poolVentana().length > 0">
                                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4 space-y-3">
                                    <?php include __DIR__ . '/componentes/filtro-dia-pool.php'; ?>
                                    <template x-if="filtroDiaSinPiezas()">
                                        <p class="text-center py-2 text-sm text-gray-600 dark:text-gray-400" x-text="textoFiltroDiaVacio()"></p>
                                    </template>
                                    <template x-for="grupo in sinAsignarAgrupado()" :key="grupo.key">
                                        <div>
                                            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-2"
                                               x-text="grupo.titulo + ' · ' + grupo.habitaciones.length"></p>
                                            <div class="flex flex-wrap gap-2">
                                                <template x-for="hab in grupo.habitaciones" :key="hab.id">
                                                    <button @click="toggleSeleccion(hab.id)"
                                                            :class="seleccionadas.includes(hab.id) ? 'bg-blue-600 text-white border-blue-600' : colorEstadoPool(hab.estado)"
                                                            class="min-h-[40px] px-3 py-1.5 text-sm font-semibold rounded-lg border transition inline-flex items-center gap-1.5">
                                                        <template x-if="dotOcupacion(hab.cb_frontdesk_status)">
                                                            <span class="w-2 h-2 rounded-full flex-shrink-0" :class="dotOcupacion(hab.cb_frontdesk_status).c" :title="dotOcupacion(hab.cb_frontdesk_status).t"></span>
                                                        </template>
                                                        <span x-text="hab.numero"></span>
                                                        <template x-if="chapaCorta(hab.chapa)">
                                                            <span class="px-1 py-0.5 rounded text-[10px] font-bold leading-none flex-shrink-0" :class="seleccionadas.includes(hab.id) ? 'bg-white/90 text-blue-700' : chapaCorta(hab.chapa).c" :title="chapaCorta(hab.chapa).title" x-text="chapaCorta(hab.chapa).t"></span>
                                                        </template>
                                                        <template x-if="esFuturo && etiquetaDia(hab.tipo_dia)">
                                                            <span class="px-1.5 py-0.5 rounded text-[11px] font-semibold leading-none" :class="etiquetaDia(hab.tipo_dia).c" x-text="etiquetaDia(hab.tipo_dia).t"></span>
                                                        </template>
                                                        <span class="text-[10px] font-normal opacity-75" x-text="hab.tipo_nombre"></span>
                                                    </button>
                                                </template>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </template>
                            </div>
                        </section>

                        <!-- v7.25: Día/Noche barridas que siguen con la tarjeta de la mañana (solo en Noche, hoy).
                             Abierta también en celular: son pocas y es lo que se viene a repartir en la tarde. -->
                        <template x-if="barridasVentana().length > 0">
                            <section>
                                <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100 inline-flex items-center gap-2 mb-1">
                                    <i data-lucide="sunset" class="w-4 h-4 text-amber-700 dark:text-amber-400"></i>
                                    <span x-text="tituloBarridas()"></span>
                                    <span class="text-xs bg-amber-100 dark:bg-amber-900/40 text-amber-800 dark:text-amber-200 px-2 py-0.5 rounded-full"
                                          x-text="barridasVentana().length"></span>
                                </h2>
                                <p class="text-xs text-gray-500 dark:text-gray-400 mb-2" x-text="textoBarridas()"></p>
                                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4 space-y-3">
                                    <template x-for="grupo in agruparPorUbicacion(barridasVentana())" :key="grupo.key">
                                        <div>
                                            <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-2"
                                               x-text="grupo.titulo + ' · ' + grupo.habitaciones.length"></p>
                                            <div class="flex flex-wrap gap-2">
                                                <template x-for="hab in grupo.habitaciones" :key="hab.id">
                                                    <button @click="toggleSeleccion(hab.id)" :title="'En la cola de ' + hab.asignada_a"
                                                            :class="seleccionadas.includes(hab.id) ? 'bg-blue-600 text-white border-blue-600' : colorEstadoPool(hab.estado)"
                                                            class="min-h-[40px] px-3 py-1.5 text-sm font-semibold rounded-lg border transition inline-flex items-center gap-1.5">
                                                        <span x-text="hab.numero"></span>
                                                        <template x-if="chapaCorta(hab.chapa)">
                                                            <span class="px-1 py-0.5 rounded text-[10px] font-bold leading-none flex-shrink-0" :class="seleccionadas.includes(hab.id) ? 'bg-white/90 text-blue-700' : chapaCorta(hab.chapa).c" :title="chapaCorta(hab.chapa).title" x-text="chapaCorta(hab.chapa).t"></span>
                                                        </template>
                                                        <span class="text-[10px] font-normal opacity-75 max-w-[9rem] truncate" x-text="'de ' + hab.asignada_a"></span>
                                                    </button>
                                                </template>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </section>
                        </template>

                        <!-- Sección: Volver a limpiar (2ª limpieza del día — ocupación día/noche).
                             Acordeón solo en celular (mismo patrón que las fichas de "Equipo"): puede
                             traer decenas de piezas y empujar todo el resto de la pantalla. -->
                        <template x-if="reLimpiarVentana().length > 0">
                            <section x-data="{ abierta: false }">
                                <button type="button" @click="abierta = !abierta" :aria-expanded="abierta"
                                        class="w-full flex items-center justify-between gap-2 mb-1 text-left cursor-pointer sm:cursor-default">
                                    <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100 inline-flex items-center gap-2">
                                        <i data-lucide="rotate-cw" class="w-4 h-4 text-teal-600 dark:text-teal-400"></i>
                                        Volver a limpiar
                                        <span class="text-xs bg-teal-100 dark:bg-teal-900/40 text-teal-800 dark:text-teal-200 px-2 py-0.5 rounded-full"
                                              x-text="reLimpiarVentana().length"></span>
                                    </h2>
                                    <i data-lucide="chevron-down" class="sm:hidden w-4 h-4 text-gray-400 flex-shrink-0 transition-transform"
                                       :class="abierta ? 'rotate-180' : ''"></i>
                                </button>
                                <div :class="abierta ? '' : 'hidden sm:block'">
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mb-2">Piezas ya limpias hoy que necesitan otra pasada (ocupación de día/noche). Al asignarlas se re-abren y la limpieza arranca de cero.</p>
                                    <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4 space-y-3">
                                        <template x-for="grupo in reLimpiarAgrupado()" :key="grupo.key">
                                            <div>
                                                <p class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-2"
                                                   x-text="grupo.titulo + ' · ' + grupo.habitaciones.length"></p>
                                                <div class="flex flex-wrap gap-2">
                                                    <template x-for="hab in grupo.habitaciones" :key="hab.id">
                                                        <button @click="toggleSeleccion(hab.id)"
                                                                :class="seleccionadas.includes(hab.id) ? 'bg-blue-600 text-white border-blue-600' : 'bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100 border-gray-300 dark:border-gray-600'"
                                                                class="min-h-[40px] px-3 py-1.5 text-sm font-semibold rounded-lg border transition inline-flex items-center gap-1.5">
                                                            <span x-text="hab.numero"></span>
                                                            <span class="text-[10px] font-normal opacity-75" x-text="hab.tipo_nombre"></span>
                                                        </button>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </section>
                        </template>

                        <!-- Sección: Equipo -->
                        <section>
                            <div class="flex items-center justify-between mb-2">
                                <h2 class="text-base font-semibold text-gray-900 dark:text-gray-100 inline-flex items-center gap-2">
                                    <i data-lucide="users" class="w-4 h-4 text-blue-600 dark:text-blue-400"></i>
                                    Equipo del día
                                    <span class="text-xs bg-blue-100 dark:bg-blue-900/40 text-blue-800 dark:text-blue-200 px-2 py-0.5 rounded-full"
                                          x-text="equipoDelGrupo().length"></span>
                                </h2>
                            </div>

                            <template x-if="equipoDelGrupo().length === 0">
                                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-5 text-center">
                                    <i data-lucide="user-x" class="w-8 h-8 text-gray-400 mx-auto mb-2"></i>
                                    <p class="text-sm text-gray-600 dark:text-gray-400" x-text="textoEquipoVacio()"></p>
                                </div>
                            </template>

                            <template x-if="equipoDelGrupo().length > 0 && trabajadoresEquipoFiltrados().length === 0">
                                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-5 text-center">
                                    <i data-lucide="search-x" class="w-8 h-8 text-gray-400 mx-auto mb-2"></i>
                                    <p class="text-sm text-gray-600 dark:text-gray-400">Sin coincidencias para "<span x-text="busquedaEquipo"></span>".</p>
                                </div>
                            </template>

                            <template x-if="trabajadoresEquipoFiltrados().length > 0">
                                <div class="space-y-2">
                                    <template x-for="tr in trabajadoresEquipoFiltrados()" :key="tr.usuario.id">
                                        <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4" x-data="{ abierta: false }">
                                            <div class="flex items-start gap-2 mb-3">
                                            <button type="button" @click="abierta = !abierta" :aria-expanded="abierta"
                                                    class="flex-1 min-w-0 flex items-start gap-3 text-left cursor-pointer sm:cursor-default">
                                                <span x-html="avatarUsuario(tr.usuario)"></span>
                                                <div class="flex-1 min-w-0">
                                                    <p class="font-semibold text-gray-900 dark:text-gray-100 truncate" x-text="tr.usuario.nombre"></p>
                                                    <p class="text-xs text-gray-600 dark:text-gray-400 mt-0.5">
                                                        <span x-text="progresoDe(tr).completadas"></span>/<span x-text="progresoDe(tr).total"></span> completadas ·
                                                        <span x-text="progresoDe(tr).en_progreso + progresoDe(tr).pendientes"></span> pendientes
                                                        <template x-if="progresoDe(tr).rechazadas > 0">
                                                            <span class="text-red-600 dark:text-red-400"> · <span x-text="progresoDe(tr).rechazadas"></span> rechazadas</span>
                                                        </template>
                                                    </p>
                                                </div>
                                                <!-- Acordeón: solo celular (< sm). En PC la ficha siempre queda abierta,
                                                     como antes — ver ":class" del contenedor de abajo. -->
                                                <i data-lucide="chevron-down" class="sm:hidden w-4 h-4 text-gray-400 flex-shrink-0 mt-1 transition-transform"
                                                   :class="abierta ? 'rotate-180' : ''"></i>
                                            </button>
                                            <!-- v7.30: reasignación masiva de esta persona -->
                                            <button type="button" x-show="moviblesMasiva(tr).length > 0" @click="abierta = true; alternarMasiva(tr)" :aria-pressed="enMasiva(tr) ? 'true' : 'false'"
                                                    :class="enMasiva(tr) ? 'bg-blue-600 border-blue-600 text-white' : 'border-blue-300 dark:border-blue-700 text-blue-700 dark:text-blue-300 hover:bg-blue-50 dark:hover:bg-blue-900/30'"
                                                    class="flex-shrink-0 min-h-[44px] px-2.5 rounded-lg border text-xs font-semibold leading-tight text-center transition">
                                                Reasignación<br class="sm:hidden"> masiva
                                            </button>
                                            </div>

                                            <div :class="abierta ? '' : 'hidden sm:block'">
                                            <label x-show="enMasiva(tr) && paraTodasMasiva(tr).length > 0"
                                                   class="flex items-center gap-3 min-h-[44px] px-2.5 mb-1.5 rounded-lg bg-blue-50 dark:bg-blue-900/30 text-sm font-medium text-blue-900 dark:text-blue-100 cursor-pointer">
                                                <input type="checkbox" class="w-5 h-5 flex-shrink-0 accent-blue-600" :checked="todasMasiva(tr)" @change="marcarTodasMasiva(tr)">
                                                <span x-text="(todasMasiva(tr) ? 'Deseleccionar todas (' : 'Seleccionar todas (') + paraTodasMasiva(tr).length + ')'"></span>
                                            </label>
                                            <template x-if="colaVentana(tr).length === 0">
                                                <p class="text-xs text-gray-500 dark:text-gray-400 italic"
                                                   x-text="ventana === 'noche' ? 'Sin piezas de noche asignadas.' : 'Sin habitaciones asignadas.'"></p>
                                            </template>

                                            <template x-if="colaVentana(tr).length > 0">
                                                <ul class="space-y-1.5">
                                                    <template x-for="(hab, idx) in colaVentana(tr)" :key="hab.habitacion_id">
                                                        <li class="flex items-center justify-between gap-2 px-2.5 py-1.5 bg-gray-50 dark:bg-gray-700/50 rounded-lg">
                                                            <div class="flex items-center gap-2 min-w-0 flex-1" :class="enMasiva(tr) ? 'min-h-[40px] cursor-pointer' : ''" @click="marcarMasiva(tr, hab)">
                                                                <template x-if="enMasiva(tr) && hab.id && esReasignable(hab.estado)">
                                                                    <input type="checkbox" class="w-5 h-5 flex-shrink-0 accent-blue-600" :checked="masiva.sel.includes(hab.id)"
                                                                           @click.stop @change="marcarMasiva(tr, hab)" :aria-label="'Seleccionar habitación ' + hab.numero">
                                                                </template>
                                                                <span class="font-semibold text-sm text-gray-900 dark:text-gray-100 truncate" x-text="hab.numero"></span>
                                                                <template x-if="chapaCorta(hab.chapa)">
                                                                    <span class="px-1 py-0.5 rounded text-[10px] font-bold leading-none flex-shrink-0" :class="chapaCorta(hab.chapa).c" :title="chapaCorta(hab.chapa).title" x-text="chapaCorta(hab.chapa).t"></span>
                                                                </template>
                                                                <span class="hidden sm:inline text-[10px] text-gray-500 dark:text-gray-400 flex-shrink-0" x-text="hab.tipo_nombre"></span>
                                                                <template x-if="!colaConTipoDia(hab)">
                                                                    <span class="text-[10px] px-1.5 py-0.5 rounded flex-shrink-0"
                                                                          :class="claseBadgeHab(hab.estado)">
                                                                        <span class="sm:hidden" x-text="etiquetaEstadoHabCorta(hab.estado)"></span>
                                                                        <span class="hidden sm:inline" x-text="etiquetaEstadoHab(hab.estado)"></span>
                                                                    </span>
                                                                </template>
                                                                <template x-if="colaConTipoDia(hab) && etiquetaDia(hab.tipo_dia)">
                                                                    <span class="text-[10px] font-semibold px-1.5 py-0.5 rounded flex-shrink-0"
                                                                          :class="etiquetaDia(hab.tipo_dia).c" x-text="etiquetaDia(hab.tipo_dia).t"></span>
                                                                </template>
                                                                <template x-if="hab.franja">
                                                                    <span class="hidden sm:inline text-[10px] px-1.5 py-0.5 rounded bg-teal-100 dark:bg-teal-900/40 text-teal-800 dark:text-teal-200 capitalize flex-shrink-0"
                                                                          x-text="hab.franja"></span>
                                                                </template>
                                                            </div>
                                                            <template x-if="esReasignable(hab.estado) && !enMasiva(tr)">
                                                                <div class="flex items-center gap-1.5 flex-shrink-0">
                                                                    <!-- Modo Clásico nunca tuvo reorden de cola (a diferencia del
                                                                         Tablero, que lo hace arrastrando) — subir/bajar cubre el
                                                                         mismo endpoint sin necesitar drag-and-drop acá. En celular
                                                                         se apilan en un solo control angosto (ocupa la mitad del
                                                                         ancho de los dos botones sueltos de PC); en PC se mantienen
                                                                         los botones originales sin cambios. -->
                                                                    <div class="flex sm:hidden flex-col w-[22px] h-9 rounded-lg overflow-hidden border border-gray-300 dark:border-gray-600 flex-shrink-0">
                                                                        <button @click="moverEnCola(tr, hab, -1)" :disabled="idx === 0"
                                                                                title="Subir" aria-label="Subir en la cola"
                                                                                class="flex-1 flex items-center justify-center text-gray-600 dark:text-gray-300
                                                                                       hover:bg-gray-100 dark:hover:bg-gray-600 disabled:opacity-30 disabled:cursor-not-allowed transition">
                                                                            <i data-lucide="chevron-up" class="w-3 h-3"></i>
                                                                        </button>
                                                                        <div class="border-t border-gray-300 dark:border-gray-600"></div>
                                                                        <button @click="moverEnCola(tr, hab, 1)" :disabled="idx === colaVentana(tr).length - 1"
                                                                                title="Bajar" aria-label="Bajar en la cola"
                                                                                class="flex-1 flex items-center justify-center text-gray-600 dark:text-gray-300
                                                                                       hover:bg-gray-100 dark:hover:bg-gray-600 disabled:opacity-30 disabled:cursor-not-allowed transition">
                                                                            <i data-lucide="chevron-down" class="w-3 h-3"></i>
                                                                        </button>
                                                                    </div>
                                                                    <button @click="moverEnCola(tr, hab, -1)" :disabled="idx === 0"
                                                                            title="Subir" aria-label="Subir en la cola"
                                                                            class="hidden sm:flex min-h-[36px] min-w-[36px] items-center justify-center rounded-lg
                                                                                   border border-gray-300 dark:border-gray-600 text-gray-600 dark:text-gray-300
                                                                                   hover:bg-gray-100 dark:hover:bg-gray-600 disabled:opacity-30 disabled:cursor-not-allowed transition">
                                                                        <i data-lucide="chevron-up" class="w-4 h-4"></i>
                                                                    </button>
                                                                    <button @click="moverEnCola(tr, hab, 1)" :disabled="idx === colaVentana(tr).length - 1"
                                                                            title="Bajar" aria-label="Bajar en la cola"
                                                                            class="hidden sm:flex min-h-[36px] min-w-[36px] items-center justify-center rounded-lg
                                                                                   border border-gray-300 dark:border-gray-600 text-gray-600 dark:text-gray-300
                                                                                   hover:bg-gray-100 dark:hover:bg-gray-600 disabled:opacity-30 disabled:cursor-not-allowed transition">
                                                                        <i data-lucide="chevron-down" class="w-4 h-4"></i>
                                                                    </button>
                                                                    <button @click="abrirReasignar(tr, hab)"
                                                                            title="Reasignar" aria-label="Reasignar"
                                                                            class="min-h-[36px] min-w-[36px] px-0 sm:px-2.5 sm:min-w-0 py-1 text-xs font-medium rounded-lg bg-blue-600 hover:bg-blue-700 text-white transition flex items-center justify-center">
                                                                        <i data-lucide="repeat" class="w-4 h-4 sm:hidden"></i>
                                                                        <span class="hidden sm:inline">Reasignar</span>
                                                                    </button>
                                                                    <button @click="desasignar(tr, hab)"
                                                                            title="Desasignar"
                                                                            aria-label="Desasignar"
                                                                            class="min-h-[36px] min-w-[36px] flex items-center justify-center rounded-lg
                                                                                   border border-red-200 dark:border-red-800 text-red-600 dark:text-red-400
                                                                                   hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                                                        <i data-lucide="user-minus" class="w-4 h-4"></i>
                                                                    </button>
                                                                </div>
                                                            </template>
                                                            <template x-if="esBloqueadaEnProgreso(hab.estado)">
                                                                <span role="img" title="<?= avisoEnProgreso() ?>" aria-label="<?= avisoEnProgreso() ?>"
                                                                      class="min-h-[36px] min-w-[36px] flex items-center justify-center text-amber-600 dark:text-amber-400 flex-shrink-0">
                                                                    <?= svgCandado() ?>
                                                                </span>
                                                            </template>
                                                        </li>
                                                    </template>
                                                </ul>
                                            </template>
                                            <template x-if="tieneBloqueadaEnProgreso(tr)">
                                                <p class="mt-2 flex items-center gap-1.5 text-xs text-amber-700 dark:text-amber-300">
                                                    <?= svgCandado() ?>
                                                    <span><?= avisoEnProgreso() ?>.</span>
                                                </p>
                                            </template>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </template>

                        </section>
                    </main>

                    <!-- Barra flotante inferior: asignar seleccionadas -->
                    <div x-show="seleccionadas.length > 0" x-cloak
                         x-transition:enter="transition ease-out duration-200"
                         x-transition:enter-start="opacity-0 translate-y-4"
                         x-transition:enter-end="opacity-100 translate-y-0"
                         class="fixed bottom-0 left-0 right-0 z-40 bg-white dark:bg-gray-800 border-t border-gray-200 dark:border-gray-700 px-4 py-3 shadow-lg">
                        <div class="max-w-5xl mx-auto flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-900 dark:text-gray-100">
                                    <span x-text="seleccionadas.length"></span> <span x-text="seleccionadas.length === 1 ? 'habitación' : 'habitaciones'"></span> seleccionada<span x-show="seleccionadas.length !== 1">s</span>
                                </p>
                                <button @click="limpiarSeleccion()" class="text-xs text-gray-500 dark:text-gray-400 hover:underline">Limpiar</button>
                            </div>
                            <button @click="abrirAsignar()"
                                    class="min-h-[44px] px-4 py-2 text-sm font-semibold rounded-lg bg-blue-600 hover:bg-blue-700 text-white transition inline-flex items-center gap-2">
                                <i data-lucide="user-plus" class="w-4 h-4"></i>
                                Asignar a...
                            </button>
                        </div>
                    </div>

                    <!-- Modal: elegir trabajador para asignar seleccionadas -->
                    <div x-show="modalAsignar.abierto" x-cloak
                         class="fixed inset-0 z-50 flex items-end md:items-center justify-center p-4 bg-black/50"
                         @click.self="cerrarAsignar()">
                        <div class="bg-white dark:bg-gray-800 rounded-xl max-w-md w-full p-5 shadow-xl max-h-[85vh] overflow-y-auto">
                            <div class="flex items-start justify-between mb-3">
                                <div>
                                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Asignar <span x-text="seleccionadas.length"></span> <span x-text="seleccionadas.length === 1 ? 'habitación' : 'habitaciones'"></span></h3>
                                    <p class="text-xs text-gray-500 dark:text-gray-400">Ordenado por menor carga.</p>
                                </div>
                                <button @click="cerrarAsignar()" class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="Cerrar">
                                    <i data-lucide="x" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
                                </button>
                            </div>
                            <template x-if="data && data.trabajadores.length === 0">
                                <p class="text-sm text-gray-500 dark:text-gray-400 text-center py-4">No hay a quién asignarle ese día en este hotel.</p>
                            </template>
                            <template x-if="data && data.trabajadores.length > 0">
                                <div>
                                    <!-- v7.25: en Noche la franja es siempre «noche»; en Día se elige mañana o tarde. -->
                                    <p x-show="ventana === 'noche'" class="mb-3 text-xs text-indigo-700 dark:text-indigo-300 inline-flex items-center gap-1.5">
                                        <i data-lucide="moon" class="w-3.5 h-3.5"></i> Quedan como limpieza de noche.
                                    </p>
                                    <div class="mb-3" x-show="ventana === 'dia'">
                                        <p class="text-xs uppercase text-gray-500 dark:text-gray-400 tracking-wide mb-1.5">Franja (opcional)</p>
                                        <div class="flex gap-2">
                                            <template x-for="f in ['mañana','tarde']" :key="f">
                                                <button @click="modalAsignar.franja = (modalAsignar.franja === f ? null : f)"
                                                        :class="modalAsignar.franja === f ? 'bg-teal-600 text-white border-teal-600' : 'bg-white dark:bg-gray-700 text-gray-700 dark:text-gray-200 border-gray-300 dark:border-gray-600'"
                                                        class="flex-1 min-h-[40px] px-2 py-1.5 text-sm font-medium rounded-lg border capitalize transition"
                                                        x-text="f"></button>
                                            </template>
                                        </div>
                                    </div>
                                    <input x-model="modalAsignar.busqueda" type="text"
                                           placeholder="Buscar trabajador por nombre..."
                                           class="w-full mb-3 px-3 py-2 border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 rounded-lg text-sm min-h-[44px]">
                                    <template x-if="trabajadoresFiltrados().length === 0">
                                        <p class="text-sm text-gray-500 dark:text-gray-400 text-center py-4">Sin coincidencias.</p>
                                    </template>
                                    <ul class="space-y-1.5 max-h-[55vh] overflow-y-auto" x-show="trabajadoresFiltrados().length > 0">
                                        <template x-for="tr in trabajadoresFiltrados()" :key="tr.usuario.id">
                                            <li>
                                                <button @click="confirmarAsignar(tr)"
                                                        :disabled="modalAsignar.enviando"
                                                        class="w-full flex items-center justify-between gap-3 px-3 py-2 bg-gray-50 dark:bg-gray-700/50 hover:bg-blue-50 dark:hover:bg-blue-900/30 rounded-lg transition disabled:opacity-50">
                                                    <span class="flex items-center gap-2 min-w-0">
                                                        <span x-html="avatarUsuario(tr.usuario)"></span>
                                                        <span class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate" x-text="tr.usuario.nombre"></span>
                                                        <template x-if="tr.usuario.grupo === 'otros'">
                                                            <span class="text-[10px] px-1.5 py-0.5 rounded bg-gray-200 dark:bg-gray-600 text-gray-700 dark:text-gray-200 flex-shrink-0">Otros</span>
                                                        </template>
                                                    </span>
                                                    <span class="text-xs text-gray-500 dark:text-gray-400 flex-shrink-0">
                                                        <span x-text="progresoDe(tr).pendientes + progresoDe(tr).en_progreso"></span> pendientes
                                                    </span>
                                                </button>
                                            </li>
                                        </template>
                                    </ul>
                                </div>
                            </template>
                        </div>
                    </div>

                    <!-- Modal: reasignar individual -->
                    <div x-show="modalReasignar.abierto" x-cloak
                         class="fixed inset-0 z-50 flex items-end md:items-center justify-center p-4 bg-black/50"
                         @click.self="cerrarReasignar()">
                        <div class="bg-white dark:bg-gray-800 rounded-xl max-w-md w-full p-5 shadow-xl max-h-[85vh] overflow-y-auto">
                            <div class="flex items-start justify-between mb-3">
                                <div>
                                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">
                                        Reasignar hab. <span x-text="modalReasignar.habitacion?.numero"></span>
                                    </h3>
                                    <p class="text-xs text-gray-500 dark:text-gray-400">
                                        Actualmente: <span x-text="modalReasignar.origen?.usuario?.nombre"></span>
                                    </p>
                                </div>
                                <button @click="cerrarReasignar()" class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="Cerrar">
                                    <i data-lucide="x" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
                                </button>
                            </div>
                            <div class="space-y-4">
                                <!-- 1. Motivo (v7.3, gerencia 10/10/2026): obligatorio y de la lista «reasignar»,
                                     antes de elegir a quién. Opciones en Ajustes → Checklists y listas. -->
                                <div>
                                    <p class="text-xs uppercase text-gray-500 dark:text-gray-400 tracking-wide mb-2">1. ¿Por qué la cambias?</p>
                                    <template x-if="motivosReasignarCargando && motivosReasignar.length === 0">
                                        <p class="text-sm text-gray-500 dark:text-gray-400">Cargando motivos...</p>
                                    </template>
                                    <template x-if="motivosReasignarError">
                                        <p class="text-sm text-red-600 dark:text-red-400" x-text="motivosReasignarError"></p>
                                    </template>
                                    <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Motivo de la reasignación">
                                        <template x-for="m in motivosReasignar" :key="m.id">
                                            <button type="button" role="radio" :aria-checked="modalReasignar.opcionId === m.id ? 'true' : 'false'"
                                                    @click="modalReasignar.opcionId = m.id" :disabled="modalReasignar.enviando"
                                                    :class="modalReasignar.opcionId === m.id
                                                        ? 'border-blue-600 bg-blue-50 dark:bg-blue-900/30 text-blue-800 dark:text-blue-200'
                                                        : 'border-gray-200 dark:border-gray-600 text-gray-800 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700'"
                                                    class="min-h-[48px] rounded-xl border-2 px-3 text-sm font-medium text-left">
                                                <span x-text="m.nombre"></span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                                <!-- 2. Destino: se habilita con el motivo elegido -->
                                <div>
                                    <p class="text-xs uppercase text-gray-500 dark:text-gray-400 tracking-wide mb-2">2. Enviar a (ordenado por menor carga)</p>
                                    <p x-show="modalReasignar.opcionId === null" class="text-xs text-gray-500 dark:text-gray-400 mb-2">Primero elige el motivo.</p>
                                    <ul class="space-y-1.5 max-h-60 overflow-y-auto">
                                        <template x-for="dest in destinosReasignar()" :key="dest.usuario.id">
                                            <li>
                                                <button @click="confirmarReasignar(dest)"
                                                        :disabled="modalReasignar.enviando || modalReasignar.opcionId === null"
                                                        class="w-full min-h-[44px] flex items-center justify-between gap-3 px-3 py-2 bg-gray-50 dark:bg-gray-700/50 hover:bg-blue-50 dark:hover:bg-blue-900/30 rounded-lg transition disabled:opacity-50 disabled:cursor-not-allowed">
                                                    <span class="flex items-center gap-2 min-w-0">
                                                        <span x-html="avatarUsuario(dest.usuario)"></span>
                                                        <span class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate" x-text="dest.usuario.nombre"></span>
                                                        <template x-if="dest.usuario.grupo === 'otros'">
                                                            <span class="text-[10px] px-1.5 py-0.5 rounded bg-gray-200 dark:bg-gray-600 text-gray-700 dark:text-gray-200 flex-shrink-0">Otros</span>
                                                        </template>
                                                    </span>
                                                    <span class="text-xs text-gray-500 dark:text-gray-400 flex-shrink-0">
                                                        <span x-text="progresoDe(dest).pendientes + progresoDe(dest).en_progreso"></span> pendientes
                                                    </span>
                                                </button>
                                            </li>
                                        </template>
                                    </ul>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </template>

            <!-- v7.30 «Reasignación masiva»: barra y ventana, comunes a Tablero y Clásico. El espacio es para que la
                 barra no tape la última pieza. -->
            <div x-show="masiva.trId !== null" x-cloak class="h-20" aria-hidden="true"></div>
            <div x-show="masiva.trId !== null" x-cloak
                 class="fixed bottom-0 left-0 right-0 z-40 bg-white dark:bg-gray-800 border-t border-gray-200 dark:border-gray-700 px-4 py-3 shadow-lg">
                <div class="max-w-5xl mx-auto flex items-center justify-between gap-3">
                    <p class="min-w-0 text-sm font-medium text-gray-900 dark:text-gray-100">
                        <span x-text="masiva.sel.length === 1 ? '1 seleccionada' : masiva.sel.length + ' seleccionadas'"></span>
                        <span class="block text-xs font-normal text-gray-500 dark:text-gray-400 truncate" x-text="origenMasiva() ? 'de ' + origenMasiva().usuario.nombre : ''"></span>
                    </p>
                    <div class="flex items-center gap-2 flex-shrink-0">
                        <button type="button" @click="cerrarMasiva()"
                                class="min-h-[44px] px-3 text-sm font-medium rounded-lg border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200">Cancelar</button>
                        <button type="button" @click="abrirModalMasiva()" :disabled="masiva.sel.length === 0"
                                class="min-h-[44px] px-4 text-sm font-semibold rounded-lg bg-blue-600 hover:bg-blue-700 text-white disabled:opacity-50 disabled:cursor-not-allowed">Mover a…</button>
                    </div>
                </div>
            </div>
            <div x-show="masiva.modal" x-cloak
                 @keydown.escape.window="masiva.modal && cerrarModalMasiva()"
                 class="fixed inset-0 z-50 flex items-end md:items-center justify-center p-4 bg-black/50"
                 @click.self="cerrarModalMasiva()">
                <div class="bg-white dark:bg-gray-800 rounded-xl max-w-md w-full p-5 shadow-xl max-h-[85vh] overflow-y-auto"
                     role="dialog" aria-modal="true" aria-labelledby="masiva-titulo">
                    <div class="flex items-start justify-between gap-2 mb-3">
                        <div class="min-w-0">
                            <h3 id="masiva-titulo" class="text-lg font-semibold text-gray-900 dark:text-gray-100"
                                x-text="masiva.sel.length === 1 ? 'Mover 1 habitación' : 'Mover ' + masiva.sel.length + ' habitaciones'"></h3>
                            <p class="text-xs text-gray-500 dark:text-gray-400" x-text="(origenMasiva() ? 'De ' + origenMasiva().usuario.nombre + ': ' : '') + numerosMasiva()"></p>
                        </div>
                        <button type="button" @click="cerrarModalMasiva()" class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg text-2xl text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="Cerrar">&times;</button>
                    </div>
                    <p x-show="enProgresoMasiva().length > 0"
                       class="text-sm text-amber-800 dark:text-amber-200 bg-amber-50 dark:bg-amber-900/30 border border-amber-200 dark:border-amber-800 rounded-lg px-3 py-2 mb-3"
                       x-text="'En progreso: ' + enProgresoMasiva().join(', ') + '. Si las mueves, se reinician y la persona pierde lo avanzado.'"></p>
                    <p class="text-xs uppercase text-gray-500 dark:text-gray-400 tracking-wide mb-2">1. ¿Por qué las cambias?</p>
                    <p x-show="motivosReasignarCargando && motivosReasignar.length === 0" class="text-sm text-gray-500 dark:text-gray-400">Cargando motivos...</p>
                    <p x-show="motivosReasignarError" class="text-sm text-red-600 dark:text-red-400" x-text="motivosReasignarError"></p>
                    <div class="grid grid-cols-2 gap-2 mb-4" role="radiogroup" aria-label="Motivo de la reasignación">
                        <template x-for="m in motivosReasignar" :key="m.id">
                            <button type="button" role="radio" :aria-checked="masiva.opcionId === m.id ? 'true' : 'false'"
                                    @click="masiva.opcionId = m.id" :disabled="masiva.enviando"
                                    :class="masiva.opcionId === m.id
                                        ? 'border-blue-600 bg-blue-50 dark:bg-blue-900/30 text-blue-800 dark:text-blue-200'
                                        : 'border-gray-200 dark:border-gray-600 text-gray-800 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700'"
                                    class="min-h-[48px] rounded-xl border-2 px-3 text-sm font-medium text-left"><span x-text="m.nombre"></span></button>
                        </template>
                    </div>
                    <p class="text-xs uppercase text-gray-500 dark:text-gray-400 tracking-wide mb-2">2. Enviar a (ordenado por menor carga)</p>
                    <p x-show="masiva.opcionId === null" class="text-xs text-gray-500 dark:text-gray-400 mb-2">Primero elige el motivo.</p>
                    <p x-show="masiva.error" class="text-sm text-red-600 dark:text-red-400 mb-2" role="alert" x-text="masiva.error"></p>
                    <ul class="space-y-1.5 max-h-60 overflow-y-auto">
                        <template x-for="dest in destinosMasiva()" :key="dest.usuario.id">
                            <li>
                                <button type="button" @click="confirmarMasiva(dest)" :disabled="masiva.enviando || masiva.opcionId === null"
                                        class="w-full min-h-[44px] flex items-center justify-between gap-3 px-3 py-2 bg-gray-50 dark:bg-gray-700/50 hover:bg-blue-50 dark:hover:bg-blue-900/30 rounded-lg transition disabled:opacity-50 disabled:cursor-not-allowed">
                                    <span class="flex items-center gap-2 min-w-0">
                                        <span x-html="avatarUsuario(dest.usuario)"></span>
                                        <span class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate" x-text="dest.usuario.nombre"></span>
                                        <span x-show="dest.usuario.grupo === 'otros'" class="text-[10px] px-1.5 py-0.5 rounded bg-gray-200 dark:bg-gray-600 text-gray-700 dark:text-gray-200 flex-shrink-0">Otros</span>
                                    </span>
                                    <span class="text-xs text-gray-500 dark:text-gray-400 flex-shrink-0" x-text="(progresoDe(dest).pendientes + progresoDe(dest).en_progreso) + ' pendientes'"></span>
                                </button>
                            </li>
                        </template>
                    </ul>
                </div>
            </div>

            <!-- Va afuera de los modos: se abre desde el tablero. -->
            <!-- Modal: motivo al ARRASTRAR una pieza de una persona a otra en el tablero (v7.3). La
                 tarjeta no se mueve hasta confirmar: «Cancelar» la deja donde estaba. -->
            <div x-show="modalArrastre.abierto" x-cloak
                 @keydown.escape.window="modalArrastre.abierto && cancelarArrastre()"
                 class="fixed inset-0 z-50 flex items-end md:items-center justify-center p-4 bg-black/50"
                 @click.self="cancelarArrastre()">
                <div class="bg-white dark:bg-gray-800 rounded-xl max-w-md w-full p-5 shadow-xl max-h-[85vh] overflow-y-auto"
                     role="dialog" aria-modal="true" aria-labelledby="arrastre-titulo">
                    <h3 id="arrastre-titulo" class="text-lg font-semibold text-gray-900 dark:text-gray-100">¿Por qué la cambias?</h3>
                    <p class="text-sm text-gray-600 dark:text-gray-400 mb-3"
                       x-text="modalArrastre.hab ? ('Hab. ' + modalArrastre.hab.numero + ': de ' + (modalArrastre.origenTr ? modalArrastre.origenTr.usuario.nombre : '') + ' a ' + (modalArrastre.destino ? modalArrastre.destino.usuario.nombre : '')) : ''"></p>
                    <p x-show="!esFuturo && modalArrastre.hab && modalArrastre.hab.estado === 'en_progreso'"
                       class="text-sm text-amber-800 dark:text-amber-200 bg-amber-50 dark:bg-amber-900/30 border border-amber-200 dark:border-amber-800 rounded-lg px-3 py-2 mb-3">
                        Está en progreso: si la mueves, se reinicia y la persona pierde lo avanzado.
                    </p>
                    <template x-if="motivosReasignarCargando && motivosReasignar.length === 0">
                        <p class="text-sm text-gray-500 dark:text-gray-400 mb-3">Cargando motivos...</p>
                    </template>
                    <template x-if="motivosReasignarError">
                        <p class="text-sm text-red-600 dark:text-red-400 mb-3" x-text="motivosReasignarError"></p>
                    </template>
                    <div class="grid grid-cols-2 gap-2 mb-4" role="radiogroup" aria-label="Motivo de la reasignación">
                        <template x-for="m in motivosReasignar" :key="m.id">
                            <button type="button" role="radio" :aria-checked="modalArrastre.opcionId === m.id ? 'true' : 'false'"
                                    @click="modalArrastre.opcionId = m.id" :disabled="modalArrastre.enviando"
                                    :class="modalArrastre.opcionId === m.id
                                        ? 'border-blue-600 bg-blue-50 dark:bg-blue-900/30 text-blue-800 dark:text-blue-200'
                                        : 'border-gray-200 dark:border-gray-600 text-gray-800 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700'"
                                    class="min-h-[48px] rounded-xl border-2 px-3 text-sm font-medium text-left">
                                <span x-text="m.nombre"></span>
                            </button>
                        </template>
                    </div>
                    <div class="flex gap-3">
                        <button type="button" @click="cancelarArrastre()" :disabled="modalArrastre.enviando"
                                class="flex-1 min-h-[44px] px-4 py-2 bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-900 dark:text-gray-100 font-medium rounded-lg transition disabled:opacity-50">
                            Cancelar
                        </button>
                        <button type="button" @click="confirmarArrastre()" :disabled="modalArrastre.enviando || modalArrastre.opcionId === null"
                                class="flex-1 min-h-[44px] px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded-lg transition disabled:opacity-50 disabled:cursor-not-allowed">
                            <span x-text="modalArrastre.enviando ? 'Moviendo...' : 'Mover'"></span>
                        </button>
                    </div>
                </div>
            </div>

        </div>
    </template>
</div>

<!-- Motor de arrastre del tablero (pointer events). Solo se carga en esta pantalla. -->
<script src="<?= u('/assets/js/drag-asignaciones.js') ?>?v=<?= @filemtime(__DIR__ . '/../../assets/js/drag-asignaciones.js') ?: '1' ?>"></script>
<script>
function asignacionesApp() {
    return {
        // Mixin del motor de arrastre (aporta iniciarDrag; usa this._dropEnWorker/…).
        ...(window.dragAsignaciones || {}),

        data: null,
        cargando: false,
        error: null,
        sinConexion: !navigator.onLine,
        hotel: localStorage.getItem('asignaciones_hotel') || 'ambos',
        fecha: window.hoyServidor(),
        modo: localStorage.getItem('asignaciones_modo') || 'tablero',
        esTactil: !!(window.matchMedia && window.matchMedia('(pointer: coarse)').matches),
        esMobil: false,
        // Buscador de "Equipo del día" — un solo campo, compartido por Tablero y
        // Clásico (misma instancia de componente). No filtra "Sin asignar".
        busquedaEquipo: '',
        registroAbiertos: [], // v7.20: personas con su ficha abierta en el Registro de un día pasado
        // Pestaña del equipo (v7.14): 'aseo' u 'otros' (grupo que manda el backend en cada persona).
        grupoEquipo: localStorage.getItem('asignaciones_grupo') === 'otros' ? 'otros' : 'aseo',
        gruposEquipo: [
            { valor: 'aseo', label: 'Aseo' },
            { valor: 'otros', label: 'Otros' },
        ],
        // v7.25: pestaña de la ventana, 'dia' o 'noche' (se recuerda, como «Aseo / Otros»). Íconos en línea
        // (sol y luna de Lucide): dentro de x-for, data-lucide no siempre alcanza a dibujarse.
        ventana: localStorage.getItem('asignaciones_ventana') === 'noche' ? 'noche' : 'dia',
        ventanas: [
            { valor: 'dia', label: 'Día', svg: '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>' },
            { valor: 'noche', label: 'Noche', svg: '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>' },
        ],
        seleccionadas: [],
        // v7.15: filtro del pool de un día futuro ('todas' o un valor de tiposDia). No se recuerda:
        // vuelve a «Todas» al cambiar de día o de hotel.
        filtroDia: 'todas',
        // Lo que pasa ese día en cada pieza (tipo_dia del backend, según las reservas de Cloudbeds).
        // Una sola etiqueta por tarjeta: «Se va» y «Cambio» siempre llevan sábanas y no se repite
        // (decisión de Nicolás, 06/11/2026). «Sigue» (aseo liviano) no lleva etiqueta, pero sí filtro.
        // Mismos colores que los badges de ocupación y «Sábanas hoy» de Habitaciones.
        tiposDia: [
            { valor: 'se_va', label: 'Se va', etiqueta: true, c: 'bg-orange-100 text-orange-800 dark:bg-orange-900/40 dark:text-orange-200', borde: 'border-orange-200 dark:border-orange-800' },
            { valor: 'cambio', label: 'Cambio', etiqueta: true, c: 'bg-purple-100 text-purple-800 dark:bg-purple-900/40 dark:text-purple-200', borde: 'border-purple-200 dark:border-purple-800' },
            { valor: 'sabanas', label: 'Sábanas', etiqueta: true, c: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200', borde: 'border-amber-200 dark:border-amber-800' },
            { valor: 'sigue', label: 'Sigue', etiqueta: false, c: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200', borde: 'border-gray-200 dark:border-gray-600' },
        ],
        autoEjecutando: false,
        _intervalId: null,

        toast: { visible: false, tipo: 'exito', mensaje: '' },

        modalAsignar: { abierto: false, enviando: false, busqueda: '', franja: null },
        modalReasignar: { abierto: false, origen: null, habitacion: null, opcionId: null, enviando: false },
        // Arrastre de una persona a otra en el tablero (v7.3): antes de mover se elige el motivo.
        modalArrastre: { abierto: false, origenTr: null, destino: null, hab: null, rid: null, opcionId: null, enviando: false },
        // v7.30 «Reasignación masiva»: trId = persona con las casillas a la vista (null = ninguna).
        masiva: { trId: null, sel: [], modal: false, opcionId: null, enviando: false, error: '' },
        // Opciones de la lista «reasignar» (Ajustes → Checklists y listas), se piden una vez.
        motivosReasignar: [],
        motivosReasignarCargando: false,
        motivosReasignarError: '',

        hotelOpciones: [
            { valor: 'ambos', etiqueta: 'Ambos hoteles' },
            { valor: '1_sur', etiqueta: 'Atankalama' },
            { valor: 'inn', etiqueta: 'Atan INN' }
        ],

        get puedeAutoAsignar() {
            var a = Alpine.store('auth');
            // Auto-asignar (round-robin) es solo-hoy: repartir habitaciones sucias no tiene
            // sentido en un día futuro donde no se conoce el estado real de las piezas.
            if (!this.esHoy) return false;
            return !!(a && typeof a.tienePermiso === 'function' && a.tienePermiso('asignaciones.auto_asignar'));
        },

        // Reasignar o quitar una pieza EN PROGRESO le borra lo avanzado al trabajador: solo con
        // asignaciones.mover_en_progreso (Admin por defecto). El backend lo exige igual.
        get puedeMoverEnProgreso() {
            var a = Alpine.store('auth');
            return !!(a && typeof a.tienePermiso === 'function' && a.tienePermiso('asignaciones.mover_en_progreso'));
        },

        get esHoy() {
            return this.fecha === window.hoyServidor();
        },

        // Planificando un día que todavía no llega: lo que la pieza tenga HOY (aprobada, por
        // inspeccionar, en progreso) no bloquea su preasignación (v7.14). No es «!esHoy»: los
        // días pasados siguen cerrados.
        get esFuturo() {
            return this.fecha > window.hoyServidor();
        },

        get esPasado() {
            return this.fecha < window.hoyServidor();
        },

        // --- Registro de un día pasado (v7.20) ---

        registroVisible() {
            var q = (this.busquedaEquipo || '').trim().toLowerCase();
            var filas = (this.data && this.data.registro) || [];
            return q === '' ? filas : filas.filter(function (p) { return p.nombre.toLowerCase().includes(q); });
        },

        registroAbierto(usuarioId) {
            return this.registroAbiertos.includes(usuarioId);
        },

        alternarRegistro(usuarioId) {
            var i = this.registroAbiertos.indexOf(usuarioId);
            if (i === -1) {
                this.registroAbiertos.push(usuarioId);
            } else {
                this.registroAbiertos.splice(i, 1);
            }
        },

        resumenRegistro(p) {
            var partes = [];
            var conteo = function (n, uno, varios) { return n + ' ' + (n === 1 ? uno : varios); };
            partes.push(conteo(p.totales.piezas, 'pieza', 'piezas'));
            if (p.totales.areas > 0) partes.push(conteo(p.totales.areas, 'área', 'áreas'));
            if (p.sin_limpiar.length > 0) partes.push(p.sin_limpiar.length + ' sin limpiar');
            return partes.join(' · ');
        },

        // «Sin inspección» y «Sin inspeccionar» no tienen color propio: usan el del cierre automático
        // y el de «Por inspeccionar».
        chipRegistro(estado) {
            var equivalente = { sin_inspeccion: 'aprobada_automatica', sin_inspeccionar: 'completada_pendiente_auditoria' };
            return 'chip-estado-' + (equivalente[estado] || estado);
        },

        // Etiqueta legible del día que se está viendo, para el navegador de fecha del header.
        get etiquetaFecha() {
            if (this.esHoy) return 'Hoy';
            var partes = this.fecha.split('-');
            var dias = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
            var d = new Date(this.fecha + 'T12:00:00');
            return dias[d.getDay()] + ' ' + partes[2] + '-' + partes[1] + '-' + partes[0];
        },

        irADia(delta) {
            var d = new Date(this.fecha + 'T12:00:00');
            d.setDate(d.getDate() + delta);
            this.fecha = d.toISOString().slice(0, 10);
            this.seleccionadas = [];
            this.cerrarMasiva();
            this.filtroDia = 'todas';
            this.cargar();
        },

        irAHoy() {
            this.fecha = window.hoyServidor();
            this.seleccionadas = [];
            this.cerrarMasiva();
            this.filtroDia = 'todas';
            this.cargar();
        },

        async cargar() {
            this.cargando = true;
            this.error = null;
            try {
                var url = '/api/asignaciones/vista?fecha=' + encodeURIComponent(this.fecha);
                if (this.hotel && this.hotel !== 'ambos') url += '&hotel=' + encodeURIComponent(this.hotel);
                var r = await apiFetch(url);
                if (!r || !r.ok) {
                    this.error = (r && r.error && r.error.mensaje) || 'Error al cargar.';
                    return;
                }
                this.data = r.data;
                // Limpiar seleccionadas que ya no estén a la vista: en sin_asignar de la pestaña (o que el
                // filtro del día futuro oculta, v7.15), en volver-a-limpiar o en las Día/Noche barridas (v7.25).
                this.soltarSeleccionOculta();
                this.podarMasiva();
            } catch (e) {
                this.error = 'No pudimos conectar con el servidor.';
            } finally {
                this.cargando = false;
                this.$nextTick(function () { lucide.createIcons(); });
            }
        },

        // El refresco automático (intervalo, reconexión, volver a la pestaña) es solo-hoy:
        // en un día futuro no hay nada cambiando en vivo, y recargar de golpe podría
        // perder una selección del pool en curso.
        iniciarRefresco() {
            var self = this;
            this._intervalId = setInterval(function () { if (self.esHoy) self.cargar(); }, 60000);
            window.addEventListener('online', function () {
                self.sinConexion = false;
                if (self.esHoy) self.cargar();
            });
            window.addEventListener('offline', function () { self.sinConexion = true; });
        },

        alVolverVisible() {
            if (!document.hidden && this.esHoy) this.cargar();
        },

        setModo(m) {
            this.modo = m;
            localStorage.setItem('asignaciones_modo', m);
            this.cerrarMasiva();
            this.seleccionadas = [];
            this.$nextTick(function () { lucide.createIcons(); });
        },

        // En celular el Tablero (arrastrar y soltar) no está disponible — solo Clásico.
        // Si el modo guardado en localStorage es 'tablero' (típico: se eligió en PC) y
        // la pantalla es de celular, se muestra Clásico igual, SIN pisar la preferencia
        // guardada — al volver a PC, el usuario recupera su Tablero tal como lo dejó.
        vigilarAnchoMobil() {
            if (!window.matchMedia) return;
            var mq = window.matchMedia('(max-width: 639px)');
            var self = this;
            var aplicar = function () {
                self.esMobil = mq.matches;
                if (self.esMobil && self.modo === 'tablero') self.modo = 'clasico';
            };
            aplicar();
            if (mq.addEventListener) mq.addEventListener('change', aplicar);
            else mq.addListener(aplicar);
        },

        setHotel(valor) {
            this.hotel = valor;
            localStorage.setItem('asignaciones_hotel', valor);
            this.cerrarMasiva();
            this.seleccionadas = [];
            this.filtroDia = 'todas';
            this.cargar();
        },

        etiquetaHotel() {
            var op = this.hotelOpciones.find(o => o.valor === this.hotel);
            return op ? op.etiqueta : 'Ambos hoteles';
        },

        // --- Pestañas Día | Noche (v7.25, docs/asignacion.md §3.4) ---

        setVentana(v) {
            this.ventana = v;
            localStorage.setItem('asignaciones_ventana', v);
            this.cerrarMasiva();
            this.seleccionadas = [];
            this.filtroDia = 'todas';
            this.$nextTick(function () { lucide.createIcons(); });
        },

        // v7.26: dos tarjetas por pieza Día/Noche (interruptor TARJETA_NOCHE_DOBLE del .env).
        get dosTarjetas() {
            return !!(this.data && this.data.tarjeta_noche_doble);
        },

        // Hoy, antes de la hora de la tarde, ¿las piezas Noche todavía no se asignan? (el backend también las frena)
        get nocheAntesDeHora() {
            return this.esHoy && !!this.data && !!this.data.ventana_noche && !this.data.ventana_noche.disponible;
        },

        // Hoy, antes de la hora, la pestaña Noche muestra «Disponibles desde las HH:MM» en vez del pool. v7.26: con
        // dos tarjetas el pool se ve igual (la de noche de una Día/Noche se puede dejar asignada desde la mañana,
        // decisión de Nicolás del 10/11/2026) y el aviso queda solo para las piezas Noche (nocheSoloEsperan).
        get nocheEnEspera() {
            return this.ventana === 'noche' && this.nocheAntesDeHora && !this.dosTarjetas;
        },

        get nocheSoloEsperan() {
            return this.ventana === 'noche' && this.nocheAntesDeHora && this.dosTarjetas;
        },

        // ¿La pieza del pool va en la pestaña v? Día: Día y Día/Noche. Noche: Noche y, hoy, Día/Noche. Para un
        // día futuro, Noche trae solo las Noche: con una tarjeta por pieza y día, preasignar la de noche de una
        // Día/Noche dejaría sin nadie su limpieza de la mañana. v7.26 (dos tarjetas): Noche trae también las
        // Día/Noche que todavía no tienen tarjeta de noche, hoy y al planificar.
        chapaEnVentana(h, v) {
            var chapa = h.chapa;
            if (v === 'dia') return chapa !== 'noche';
            if (this.dosTarjetas) {
                if (chapa === 'noche') return !this.nocheAntesDeHora;
                return chapa === 'dia_noche' && !h.tiene_tarjeta_noche;
            }
            return chapa === 'noche' || (chapa === 'dia_noche' && this.esHoy);
        },

        // Las piezas sin asignar de la pestaña elegida (antes del filtro «Se va / Cambio / …» de un día futuro).
        poolVentana() {
            if (!this.data || this.nocheEnEspera) return [];
            var self = this;
            var v = this.ventana;
            return this.data.sin_asignar.filter(function (h) { return self.chapaEnVentana(h, v); });
        },

        // Solo en Noche. v7.25: Día/Noche barridas hoy que siguen con la tarjeta de la mañana (el backend las manda
        // solo hoy, desde la hora). v7.26: Día/Noche con tarjeta de día y sin la de noche (hoy y al planificar).
        barridasVentana() {
            if (!this.data || this.ventana !== 'noche' || this.nocheEnEspera) return [];
            return this.data.dia_noche_barridas || [];
        },

        textoBarridas() {
            return this.dosTarjetas
                ? 'Ya tienen tarjeta de día. Al asignarlas se suma la de noche, que se empieza cuando termine la de la mañana.'
                : 'Volvieron a sucia en la tarde. Al asignarlas pasan de la cola de la mañana a la de noche; la limpieza de la mañana sigue contando.';
        },

        tituloBarridas() {
            return this.dosTarjetas ? 'Día/Noche con tarjeta de día' : 'Día/Noche de la mañana';
        },

        // v7.26: hoy, antes de la hora, cuántas piezas Noche esperan (el pool de Noche muestra el resto).
        textoNocheSoloEsperan() {
            var n = this.data ? this.data.sin_asignar.filter(function (h) { return h.chapa === 'noche'; }).length : 0;
            var hora = this.data && this.data.ventana_noche ? this.data.ventana_noche.hora : '';
            if (n === 0) return 'Las piezas Noche se asignan desde las ' + hora + '.';
            return (n === 1 ? '1 pieza Noche espera' : n + ' piezas Noche esperan') + ': se asignan desde las ' + hora + '.';
        },

        // «Volver a limpiar» sale en las dos pestañas; lo que se asigna desde Noche queda como tarjeta de noche.
        reLimpiarVentana() {
            if (!this.data || this.nocheEnEspera) return [];
            return this.data.re_limpiar || [];
        },

        // Total de «Sin asignar» de la pestaña (pool + barridas + volver a limpiar).
        contarPool() {
            return this.poolVentana().length + this.barridasVentana().length + this.reLimpiarVentana().length;
        },

        // Número de cada pestaña: lo que queda por repartir en esa ventana. Antes de la hora, Noche cuenta las
        // piezas Noche que esperan.
        contarVentana(v) {
            if (!this.data) return 0;
            var self = this;
            var n = this.data.sin_asignar.filter(function (h) {
                if (v === 'noche' && self.dosTarjetas && h.chapa === 'noche') return true; // también las que esperan
                return v === 'noche' && self.nocheAntesDeHora && !self.dosTarjetas
                    ? h.chapa === 'noche'
                    : self.chapaEnVentana(h, v);
            }).length;
            return n + (v === 'noche' ? (this.data.dia_noche_barridas || []).length : 0);
        },

        textoNocheEnEspera() {
            var n = this.contarVentana('noche');
            var antes = n === 0 ? 'Hoy no hay piezas Noche esperando.'
                : (n === 1 ? 'Hay 1 pieza Noche esperando.' : 'Hay ' + n + ' piezas Noche esperando.');
            return antes + ' Lo que ya está en una cola se queda.';
        },

        textoPoolVacio() {
            if (this.ventana === 'noche') return 'No quedan piezas de noche sin asignar.';
            return this.esFuturo ? 'Todo lo que necesita limpieza ese día ya está asignado.' : 'Todas las habitaciones sucias están asignadas.';
        },

        // ¿La tarjeta de la cola es de la pestaña elegida? franja 'noche' = Noche; el resto (sin franja,
        // mañana, tarde) = Día.
        enVentana(h) {
            return (h.franja === 'noche') === (this.ventana === 'noche');
        },

        colaVentana(tr) {
            var self = this;
            return tr.cola.filter(function (h) { return self.enVentana(h); });
        },

        progresoDe(tr) {
            return (tr.progreso_ventana && tr.progreso_ventana[this.ventana]) || tr.progreso;
        },

        // La cola completa con las tarjetas de la pestaña en su orden nuevo: las de la otra ventana no se
        // mueven de su lugar. Así reordenar en una pestaña no desordena la otra.
        mezclarOrdenVisible(tr, nuevaVisible) {
            var self = this;
            var i = 0;
            return tr.cola.map(function (h) { return self.enVentana(h) ? nuevaVisible[i++] : h; });
        },

        // Suelta de la selección lo que ya no se ve (otra pestaña, otro filtro o ya asignado).
        soltarSeleccionOculta() {
            var ids = this.sinAsignarVisibles().concat(this.barridasVentana(), this.reLimpiarVentana())
                .map(function (h) { return h.id; });
            this.seleccionadas = this.seleccionadas.filter(function (id) { return ids.includes(id); });
        },

        setGrupoEquipo(g) {
            this.grupoEquipo = g;
            localStorage.setItem('asignaciones_grupo', g);
            this.cerrarMasiva();
            this.$nextTick(function () { lucide.createIcons(); });
        },

        contarGrupo(g) {
            if (!this.data) return 0;
            return this.data.trabajadores.filter(function (tr) { return tr.usuario.grupo === g; }).length;
        },

        // Las personas de la pestaña elegida («Aseo» u «Otros»).
        equipoDelGrupo() {
            if (!this.data) return [];
            var g = this.grupoEquipo;
            return this.data.trabajadores.filter(function (tr) { return tr.usuario.grupo === g; });
        },

        textoEquipoVacio() {
            return this.grupoEquipo === 'otros'
                ? 'No hay personas de otras áreas que puedan limpiar en este hotel. Para que alguien aparezca acá, el Admin le da el rol Apoyo en Usuarios.'
                : 'No hay personal de aseo con turno ese día en este hotel.';
        },

        // Filtra la pestaña elegida por nombre (busquedaEquipo). Usado por el Tablero
        // ("Equipo del día") y el Clásico ("Equipo") — misma lista, mismo orden.
        trabajadoresEquipoFiltrados() {
            var equipo = this.equipoDelGrupo();
            var q = (this.busquedaEquipo || '').trim().toLowerCase();
            if (!q) return equipo;
            return equipo.filter(function (tr) {
                return (tr.usuario.nombre || '').toLowerCase().includes(q);
            });
        },

        // --- Pool de un día futuro (v7.15): etiquetas y filtro por lo que pasa ese día ---

        // ¿Llegaron las reservas de Cloudbeds de todos los hoteles? (null en hoy y días pasados)
        reservasOk() {
            return !!(this.data && this.data.reservas && this.data.reservas.hoteles_sin_dato.length === 0);
        },

        hotelesSinReservas() {
            return (this.data && this.data.reservas) ? this.data.reservas.hoteles_sin_dato : [];
        },

        // Hay algo que filtrar solo si alguna pieza trae su etiqueta del día.
        hayTiposDia() {
            return this.poolVentana().some(function (h) { return !!h.tipo_dia; });
        },

        contarTipoDia(valor) {
            return this.poolVentana().filter(function (h) { return h.tipo_dia === valor; }).length;
        },

        opcionesFiltroDia() {
            var self = this;
            var lista = [{
                valor: 'todas', label: 'Todas', n: this.poolVentana().length,
                c: 'bg-white text-gray-800 border-gray-300 dark:bg-gray-700 dark:text-gray-100 dark:border-gray-600'
            }];
            this.tiposDia.forEach(function (t) {
                lista.push({ valor: t.valor, label: t.label, n: self.contarTipoDia(t.valor), c: t.c + ' ' + t.borde });
            });
            return lista;
        },

        // v7.23: chapa de la pieza ese día ({t, c, title}). Se ve siempre, también la de Día (pedido de Nicolás,
        // 10/11/2026). null solo si la fila no la trae (áreas comunes, o datos que no la calculan). Reemplaza al
        // punto amarillo de «nochero» (que ahora es Día/Noche).
        chapaCorta(chapa) {
            if (chapa === 'dia') return { t: 'D', c: 'bg-sky-600 text-white', title: 'Día: un aseo en la mañana' };
            if (chapa === 'noche') return { t: 'N', c: 'bg-indigo-600 text-white', title: 'Noche: un aseo, en la tarde' };
            // Ámbar oscuro: se tiene que leer también sobre la tarjeta amarilla de una pieza sucia.
            if (chapa === 'dia_noche') return { t: 'D/N', c: 'bg-amber-800 text-white', title: 'Día/Noche: dos aseos; vuelve a sucia en la tarde' };
            return null;
        },

        // Etiqueta de la tarjeta ({t, c}) o null («Sigue» y las piezas sin dato no llevan).
        // «Sin limpieza» solo aparece en las colas: una preasignada que ese día no necesita aseo (sin
        // reserva o solo llega). En el pool esas no salen, por eso no tiene filtro.
        etiquetaDia(tipo) {
            if (tipo === 'sin_limpieza') {
                return { t: 'Sin limpieza', c: 'bg-gray-200 text-gray-700 dark:bg-gray-600 dark:text-gray-100' };
            }
            var t = this.tiposDia.find(function (x) { return x.valor === tipo; });
            return (t && t.etiqueta) ? { t: t.label, c: t.c } : null;
        },

        // Cola de un día futuro (v7.15): si se sabe qué pasa ese día en la pieza, va su etiqueta (o nada,
        // si sigue) en vez del estado de hoy, que no dice nada de ese día. Una sola burbuja por pieza.
        // Sin dato de Cloudbeds queda el estado de hoy, como antes.
        colaConTipoDia(hab) {
            return this.esFuturo && !!hab.tipo_dia;
        },

        // Al filtrar se sueltan las elegidas que quedan ocultas: no se asigna nada que no se ve.
        setFiltroDia(valor) {
            this.filtroDia = valor;
            this.soltarSeleccionOculta();
        },

        // Sin etiquetas no hay fila de filtros (hayTiposDia): un filtro que quedó puesto no puede
        // esconder lo que queda sin ofrecer cómo volver a «Todas». Parte del pool de la pestaña (v7.25).
        sinAsignarVisibles() {
            var pool = this.poolVentana();
            if (!this.esFuturo || this.filtroDia === 'todas' || !this.hayTiposDia()) return pool;
            var f = this.filtroDia;
            return pool.filter(function (h) { return h.tipo_dia === f; });
        },

        filtroDiaSinPiezas() {
            return !!(this.data && this.esFuturo && this.filtroDia !== 'todas'
                && this.poolVentana().length > 0 && this.sinAsignarVisibles().length === 0);
        },

        textoFiltroDiaVacio() {
            var f = this.filtroDia;
            var t = this.tiposDia.find(function (x) { return x.valor === f; });
            return 'No quedan piezas «' + (t ? t.label : f) + '» sin asignar ese día.';
        },

        sinAsignarAgrupado() {
            return this.agruparPorUbicacion(this.sinAsignarVisibles());
        },

        reLimpiarAgrupado() {
            return this.agruparPorUbicacion(this.reLimpiarVentana());
        },

        // Agrupa piezas por hotel → edificio → piso (pool, volver a limpiar y Día/Noche barridas).
        agruparPorUbicacion(lista) {
            var grupos = {};
            (lista || []).forEach(function (h) {
                var edificioStr = h.edificio ? h.edificio.toUpperCase() : 'SIN EDIFICIO';
                var pisoStr = h.piso ? ('PISO ' + h.piso) : '';
                var key = h.hotel_codigo + '_' + (h.edificio || '') + '_' + (h.piso || '');
                if (!grupos[key]) {
                    var titulo = (h.hotel_nombre + ' · ' + edificioStr + (pisoStr ? ' · ' + pisoStr : '')).toUpperCase();
                    grupos[key] = { key: key, titulo: titulo, habitaciones: [] };
                }
                grupos[key].habitaciones.push(h);
            });
            return Object.values(grupos);
        },

        // --- Selección (chips clásicos y toque de tarjeta en el tablero) ---

        toggleSeleccion(id) {
            this.cerrarMasiva();
            var idx = this.seleccionadas.indexOf(id);
            if (idx === -1) this.seleccionadas.push(id);
            else this.seleccionadas.splice(idx, 1);
        },

        limpiarSeleccion() {
            this.seleccionadas = [];
        },

        // ═══════════════ TABLERO: gestos → endpoints (optimista + reconcilia) ═══════════════

        // Soltar en un trabajador: desde el pool = asignar en lote; desde otro
        // trabajador = reasignar la pieza arrastrada.
        async _dropEnWorker(ids, workerId, origen) {
            var self = this;
            var destino = this.data.trabajadores.find(function (t) { return t.usuario.id === workerId; });
            if (!destino) return;

            if (origen === 'worker') {
                var rid = ids[0];
                // v7.26: se busca entre las tarjetas de la pestaña (una Día/Noche puede estar en dos colas).
                var origenTr = this.data.trabajadores.find(function (t) {
                    return self.colaVentana(t).some(function (h) { return h.habitacion_id === rid; });
                });
                if (!origenTr || origenTr.usuario.id === workerId) return;
                var hab = self.colaVentana(origenTr).find(function (h) { return h.habitacion_id === rid; });
                // v7.3 (gerencia, 10/10/2026): el motivo es obligatorio también al arrastrar. La ventana
                // avisa si está en progreso (antes era un confirm aparte) y la pieza se mueve al confirmar.
                this.modalArrastre = { abierto: true, origenTr: origenTr, destino: destino, hab: hab || null, rid: rid, opcionId: null, enviando: false };
                this.asegurarMotivosReasignar();
                return;
            }

            // origen === 'pool' : asignar en lote. Desde Noche, la tarjeta es de noche (v7.25).
            var franja = this.ventana === 'noche' ? 'noche' : null;
            var movidas = [];
            ids.forEach(function (id) {
                ['sin_asignar', 're_limpiar', 'dia_noche_barridas'].some(function (lista) {
                    var l = self.data[lista] || [];
                    var idx = l.findIndex(function (h) { return h.id === id; });
                    if (idx === -1) return false;
                    movidas.push(l[idx]);
                    l.splice(idx, 1);
                    return true;
                });
            });
            // v7.25: una Día/Noche barrida sale de la cola de la mañana (asignarManual apaga esa tarjeta). v7.26: con
            // dos tarjetas la de día se queda; solo se reemplaza una tarjeta de la MISMA ventana.
            this.data.trabajadores.forEach(function (t) {
                t.cola = t.cola.filter(function (h) {
                    return !ids.includes(h.habitacion_id) || (self.dosTarjetas && (h.franja === 'noche') !== (franja === 'noche'));
                });
            });
            movidas.forEach(function (h) {
                destino.cola.push({ habitacion_id: h.id, numero: h.numero, tipo_nombre: h.tipo_nombre, estado: 'sucia', franja: franja, chapa: h.chapa });
            });
            this.seleccionadas = [];
            this.$nextTick(function () { lucide.createIcons(); });
            try {
                var r2 = await apiPost('/api/asignaciones', {
                    habitacion_ids: ids, usuario_id: workerId, fecha: this.fecha, franja: franja
                });
                if (r2 && r2.ok) this.mostrarToast('exito', 'Asignadas ' + ((r2.data && r2.data.total) || ids.length) + ' a ' + destino.usuario.nombre + '.');
                else this.mostrarToast('error', (r2 && r2.error && r2.error.mensaje) || 'No pudimos asignar.');
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            }
            this.cargar();
        },

        // Soltar en el pool, o click en la X de una tarjeta: quitar la asignación.
        async _dropEnPool(ids, origen) {
            if (origen !== 'worker') return;
            var self = this;
            var rid = ids[0];
            // v7.26: entre las tarjetas de la pestaña, y se quita ESA tarjeta (asignacion_id).
            var origenTr = this.data.trabajadores.find(function (t) {
                return self.colaVentana(t).some(function (h) { return h.habitacion_id === rid; });
            });
            if (!origenTr) return;
            var hab = this.colaVentana(origenTr).find(function (h) { return h.habitacion_id === rid; });
            if (!this.esFuturo && hab && hab.estado === 'en_progreso') {
                if (!confirm('La habitación ' + hab.numero + ' está en progreso. Si la quitas, se reinicia y el trabajador pierde lo avanzado. ¿Continuar?')) return;
            }
            // Optimista: sacar de la cola del trabajador (cargar() la re-ubica en el pool).
            origenTr.cola = origenTr.cola.filter(function (h) { return h !== hab; });
            this.$nextTick(function () { lucide.createIcons(); });
            try {
                var r = await apiPost('/api/asignaciones/desasignar', { habitacion_id: rid, fecha: this.fecha, asignacion_id: hab && hab.id ? hab.id : null });
                if (r && r.ok) {
                    this.mostrarToast('exito', 'Habitación ' + (hab ? hab.numero : '') + ' sin asignar.');
                } else if (r && r.error && r.error.codigo === 'ESTADO_NO_DESASIGNABLE') {
                    this.mostrarToast('error', 'La habitación ' + (hab ? hab.numero : '') + ' ya fue completada; no se puede quitar.');
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos quitar la habitación.');
                }
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            }
            this.cargar();
        },

        // Reordenar la cola de un trabajador (arrastre dentro de su cuadro, modo Tablero). El índice del
        // motor de arrastre es el de lo que se ve: las tarjetas de la pestaña (v7.25).
        async _reordenarEnWorker(workerId, roomId, indice) {
            var tr = this.data.trabajadores.find(function (t) { return t.usuario.id === workerId; });
            if (!tr) return;
            var visible = this.colaVentana(tr);
            var from = visible.findIndex(function (h) { return h.habitacion_id === roomId; });
            if (from === -1) return;
            var to = indice > from ? indice - 1 : indice;
            if (to === from) return; // sin cambio
            var item = visible.splice(from, 1)[0];
            visible.splice(to, 0, item);
            tr.cola = this.mezclarOrdenVisible(tr, visible);
            await this._persistirOrdenCola(workerId, tr.cola);
        },

        // Subir/bajar una posición en la cola (botones ▲▼, modo Clásico — acá no hay
        // arrastre, mismo endpoint que ya usa el Tablero). Entre las tarjetas de la pestaña (v7.25).
        async moverEnCola(tr, hab, delta) {
            var visible = this.colaVentana(tr);
            var from = visible.indexOf(hab);
            if (from === -1) return;
            var to = from + delta;
            if (to < 0 || to >= visible.length) return;
            var item = visible.splice(from, 1)[0];
            visible.splice(to, 0, item);
            tr.cola = this.mezclarOrdenVisible(tr, visible);
            await this._persistirOrdenCola(tr.usuario.id, tr.cola);
        },

        // Persiste el nuevo orden completo de la cola de un trabajador — compartido
        // entre el arrastre del Tablero y los botones ▲▼ del Clásico.
        async _persistirOrdenCola(workerId, cola) {
            this.$nextTick(function () { lucide.createIcons(); });
            var orden = cola.map(function (h) { return h.habitacion_id; });
            try {
                var r = await apiPut('/api/asignaciones/orden', { usuario_id: workerId, fecha: this.fecha, orden: orden });
                if (!r || !r.ok) {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos reordenar.');
                    this.cargar();
                }
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
                this.cargar();
            }
        },

        // ═══════════════ CLÁSICO: asignar múltiples (chips + modal) ═══════════════

        abrirAsignar() {
            this.modalAsignar = { abierto: true, enviando: false, busqueda: '', franja: null };
            this.$nextTick(function () { lucide.createIcons(); });
        },

        cerrarAsignar() {
            this.modalAsignar = { abierto: false, enviando: false, busqueda: '', franja: null };
        },

        // Por menor carga en la pestaña (v7.25: en Noche cuenta lo de noche).
        trabajadoresOrdenados() {
            if (!this.data) return [];
            var self = this;
            return this.data.trabajadores.slice().sort(function (a, b) {
                var pA = self.progresoDe(a);
                var pB = self.progresoDe(b);
                return (pA.pendientes + pA.en_progreso) - (pB.pendientes + pB.en_progreso);
            });
        },

        trabajadoresFiltrados() {
            var lista = this.trabajadoresOrdenados();
            var q = (this.modalAsignar.busqueda || '').trim().toLowerCase();
            if (!q) return lista;
            return lista.filter(function (tr) {
                return (tr.usuario.nombre || '').toLowerCase().includes(q);
            });
        },

        async confirmarAsignar(tr) {
            if (this.modalAsignar.enviando) return;
            if (this.seleccionadas.length === 0) return;
            this.modalAsignar.enviando = true;
            try {
                var r = await apiPost('/api/asignaciones', {
                    habitacion_ids: this.seleccionadas,
                    usuario_id: tr.usuario.id,
                    fecha: this.fecha,
                    // v7.25: desde Noche, siempre tarjeta de noche; en Día, la franja opcional (mañana/tarde).
                    franja: this.ventana === 'noche' ? 'noche' : this.modalAsignar.franja
                });
                if (r && r.ok) {
                    this.mostrarToast('exito', 'Asignadas ' + r.data.total + ' habitaciones a ' + tr.usuario.nombre + '.');
                    this.seleccionadas = [];
                    this.cerrarAsignar();
                    this.cargar();
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos asignar.');
                }
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                this.modalAsignar.enviando = false;
            }
        },

        // --- Auto-asignar ---

        async autoAsignar() {
            if (this.autoEjecutando) return;
            if (!confirm('Se repartirán las habitaciones sucias entre los trabajadores con turno, usando round-robin. ¿Continuar?')) return;
            this.autoEjecutando = true;
            try {
                var r = await apiPost('/api/asignaciones/auto', {
                    hotel: this.hotel,
                    fecha: this.fecha
                });
                if (r && r.ok) {
                    var n = (r.data.asignaciones || []).length;
                    this.mostrarToast('exito', 'Round-robin: ' + n + ' habitaciones asignadas.');
                    this.seleccionadas = [];
                    this.cargar();
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos auto-asignar.');
                }
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                this.autoEjecutando = false;
            }
        },

        // --- Reasignar (modal clásico) ---

        // El estado es el de HOY: en un día futuro solo es referencia, la preasignación se mueve
        // igual (el backend tampoco la bloquea).
        esReasignable(estado) {
            if (this.esFuturo) return true;
            if (estado === 'en_progreso') return this.puedeMoverEnProgreso;
            // v7.26: una tarjeta de noche «programada» todavía no empieza: se puede mover o quitar.
            return estado === 'sucia' || estado === 'rechazada' || estado === 'programada';
        },

        // En progreso y sin permiso para moverla: candado, sin arrastre ni botones.
        esBloqueadaEnProgreso(estado) {
            return !this.esFuturo && estado === 'en_progreso' && !this.puedeMoverEnProgreso;
        },

        tieneBloqueadaEnProgreso(tr) {
            var self = this;
            return this.colaVentana(tr).some(function (h) { return self.esBloqueadaEnProgreso(h.estado); });
        },

        abrirReasignar(tr, hab) {
            this.modalReasignar = {
                abierto: true,
                origen: tr,
                habitacion: hab,
                opcionId: null,
                enviando: false
            };
            this.asegurarMotivosReasignar();
            this.$nextTick(function () { lucide.createIcons(); });
        },

        cerrarReasignar() {
            this.modalReasignar = { abierto: false, origen: null, habitacion: null, opcionId: null, enviando: false };
        },

        async asegurarMotivosReasignar() {
            if (this.motivosReasignar.length > 0 || this.motivosReasignarCargando) return;
            this.motivosReasignarCargando = true;
            this.motivosReasignarError = '';
            try {
                var r = await apiFetch('/api/listas/reasignar');
                if (r && r.ok) {
                    this.motivosReasignar = r.data.opciones || [];
                } else {
                    this.motivosReasignarError = (r && r.error && r.error.mensaje) || 'No pudimos cargar los motivos.';
                }
            } catch (e) {
                this.motivosReasignarError = 'No pudimos cargar los motivos, revisa tu conexión.';
            } finally {
                this.motivosReasignarCargando = false;
            }
        },

        cancelarArrastre() {
            if (this.modalArrastre.enviando) return;
            this.modalArrastre = { abierto: false, origenTr: null, destino: null, hab: null, rid: null, opcionId: null, enviando: false };
        },

        async confirmarArrastre() {
            var m = this.modalArrastre;
            if (m.enviando || m.opcionId === null) return;
            m.enviando = true;
            // Optimista: mover de una cola a la otra.
            m.origenTr.cola = m.origenTr.cola.filter(function (h) { return h !== m.hab; });
            if (m.hab) m.destino.cola.push(m.hab);
            this.$nextTick(function () { lucide.createIcons(); });
            try {
                var r = await apiPost('/api/asignaciones/reasignar', {
                    habitacion_id: m.rid, usuario_id: m.destino.usuario.id, fecha: this.fecha, opcion_id: m.opcionId,
                    asignacion_id: m.hab && m.hab.id ? m.hab.id : null // v7.26: la tarjeta exacta
                });
                if (r && r.ok) this.mostrarToast('exito', 'Habitación ' + (m.hab ? m.hab.numero : '') + ' movida a ' + m.destino.usuario.nombre + '.');
                else this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos mover la habitación.');
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            }
            this.modalArrastre = { abierto: false, origenTr: null, destino: null, hab: null, rid: null, opcionId: null, enviando: false };
            this.cargar();
        },

        destinosReasignar() {
            if (!this.data) return [];
            var self = this;
            var origenId = this.modalReasignar.origen ? this.modalReasignar.origen.usuario.id : null;
            return this.data.trabajadores
                .filter(function (t) { return t.usuario.id !== origenId; })
                .slice()
                .sort(function (a, b) {
                    var pA = self.progresoDe(a);
                    var pB = self.progresoDe(b);
                    return (pA.pendientes + pA.en_progreso) - (pB.pendientes + pB.en_progreso);
                });
        },

        async confirmarReasignar(dest) {
            if (this.modalReasignar.enviando || this.modalReasignar.opcionId === null) return;
            var hab = this.modalReasignar.habitacion;
            if (!hab) return;
            // Mismo aviso que al arrastrarla en el Tablero (solo llega acá quien puede moverla).
            if (!this.esFuturo && hab.estado === 'en_progreso' &&
                !confirm('La habitación ' + hab.numero + ' está en progreso. Si la mueves, se reinicia y el trabajador pierde lo avanzado. ¿Continuar?')) return;
            this.modalReasignar.enviando = true;
            try {
                var r = await apiPost('/api/asignaciones/reasignar', {
                    habitacion_id: this.modalReasignar.habitacion.habitacion_id,
                    usuario_id: dest.usuario.id,
                    fecha: this.fecha,
                    opcion_id: this.modalReasignar.opcionId,
                    asignacion_id: hab.id || null // v7.26: la tarjeta exacta (una Día/Noche puede tener dos)
                });
                if (r && r.ok) {
                    this.mostrarToast('exito', 'Habitación reasignada a ' + dest.usuario.nombre + '.');
                    this.cerrarReasignar();
                    this.cargar();
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos reasignar.');
                }
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                this.modalReasignar.enviando = false;
            }
        },

        // --- Reasignación masiva (v7.30) ---
        // Botón en la esquina de cada persona: aparecen las casillas en su lista, se eligen las piezas y van todas a
        // otra persona con un solo motivo. Una persona a la vez. masiva.sel guarda el id de la TARJETA (asignación).

        enMasiva(tr) {
            return this.masiva.trId === tr.usuario.id;
        },

        origenMasiva() {
            var id = this.masiva.trId;
            if (id === null || !this.data) return null;
            return this.data.trabajadores.find(function (t) { return t.usuario.id === id; }) || null;
        },

        // Lo que se puede mover de la pestaña (Día o Noche): mismas reglas que el botón «Reasignar».
        moviblesMasiva(tr) {
            var self = this;
            return this.colaVentana(tr).filter(function (h) { return h.id && self.esReasignable(h.estado); });
        },

        // «Seleccionar todas» deja fuera las que están en progreso: esas se marcan a mano.
        paraTodasMasiva(tr) {
            var self = this;
            return this.moviblesMasiva(tr).filter(function (h) { return self.esFuturo || h.estado !== 'en_progreso'; });
        },

        todasMasiva(tr) {
            var sel = this.masiva.sel;
            var lista = this.paraTodasMasiva(tr);
            return lista.length > 0 && lista.every(function (h) { return sel.includes(h.id); });
        },

        alternarMasiva(tr) {
            if (this.enMasiva(tr)) { this.cerrarMasiva(); return; }
            this.seleccionadas = [];
            this.masiva = { trId: tr.usuario.id, sel: [], modal: false, opcionId: null, enviando: false, error: '' };
        },

        cerrarMasiva() {
            if (this.masiva.enviando) return;
            this.masiva = { trId: null, sel: [], modal: false, opcionId: null, enviando: false, error: '' };
            // Vuelven los botones de cada pieza: hay que dibujar sus íconos.
            this.$nextTick(function () { lucide.createIcons(); });
        },

        marcarMasiva(tr, hab) {
            if (!this.enMasiva(tr) || !hab.id || !this.esReasignable(hab.estado)) return;
            var i = this.masiva.sel.indexOf(hab.id);
            if (i === -1) this.masiva.sel.push(hab.id);
            else this.masiva.sel.splice(i, 1);
        },

        marcarTodasMasiva(tr) {
            this.masiva.sel = this.todasMasiva(tr) ? [] : this.paraTodasMasiva(tr).map(function (h) { return h.id; });
        },

        elegidasMasiva() {
            var tr = this.origenMasiva();
            var sel = this.masiva.sel;
            return tr ? this.moviblesMasiva(tr).filter(function (h) { return sel.includes(h.id); }) : [];
        },

        numerosMasiva() {
            return this.elegidasMasiva().map(function (h) { return h.numero; }).join(', ');
        },

        enProgresoMasiva() {
            if (this.esFuturo) return [];
            return this.elegidasMasiva().filter(function (h) { return h.estado === 'en_progreso'; }).map(function (h) { return h.numero; });
        },

        // Tras recargar: se suelta lo que ya no se puede mover y, si no queda nada, se cierra.
        podarMasiva() {
            if (this.masiva.trId === null) return;
            var tr = this.origenMasiva();
            if (!tr || this.moviblesMasiva(tr).length === 0) { this.cerrarMasiva(); return; }
            this.masiva.sel = this.elegidasMasiva().map(function (h) { return h.id; });
            if (this.masiva.sel.length === 0) this.masiva.modal = false;
        },

        abrirModalMasiva() {
            if (this.masiva.sel.length === 0) return;
            this.masiva.modal = true;
            this.masiva.error = '';
            this.asegurarMotivosReasignar();
        },

        cerrarModalMasiva() {
            if (!this.masiva.enviando) this.masiva.modal = false;
        },

        destinosMasiva() {
            if (!this.masiva.modal || !this.data) return [];
            var self = this;
            var carga = function (t) { var p = self.progresoDe(t); return p.pendientes + p.en_progreso; };
            return this.data.trabajadores
                .filter(function (t) { return t.usuario.id !== self.masiva.trId; })
                .sort(function (a, b) { return carga(a) - carga(b); });
        },

        async confirmarMasiva(dest) {
            var m = this.masiva;
            if (m.enviando || m.opcionId === null || m.sel.length === 0) return;
            m.enviando = true;
            m.error = '';
            var listo = false;
            try {
                var r = await apiPost('/api/asignaciones/reasignar-lote', {
                    asignacion_ids: m.sel.slice(), usuario_id: dest.usuario.id, fecha: this.fecha, opcion_id: m.opcionId,
                    // Las que la ventana avisó que pierden lo avanzado. Otra que se empiece entremedio frena el lote.
                    en_progreso_ids: this.esFuturo ? [] : this.elegidasMasiva().filter(function (h) { return h.estado === 'en_progreso'; }).map(function (h) { return h.id; })
                });
                if (r && r.ok) {
                    listo = true;
                    this.mostrarToast('exito', (r.data.total === 1 ? '1 habitación movida a ' : r.data.total + ' habitaciones movidas a ') + dest.usuario.nombre + '.');
                } else {
                    m.error = (r && r.error && r.error.mensaje) || 'No pudimos mover las habitaciones.';
                }
            } catch (e) {
                m.error = 'No pudimos conectar con el servidor. Revisa la lista antes de volver a intentar.';
            }
            m.enviando = false;
            // Las casillas siguen a la vista para repartir el resto; el motivo queda elegido.
            if (listo) { m.sel = []; m.modal = false; }
            var error = m.error;
            await this.cargar();
            // Si al recargar se cerró la ventana, el motivo del rechazo no se pierde.
            if (error && !this.masiva.modal) this.mostrarToast('error', error);
        },

        // --- Desasignar (botón clásico) ---

        async desasignar(tr, hab) {
            // DEFAULT APLICADO (aprobado por el usuario): confirm() nativo, mismo
            // patrón que autoAsignar() en esta misma página.
            var pregunta = !this.esFuturo && hab.estado === 'en_progreso'
                ?'La habitación ' + hab.numero + ' está en progreso. Si la quitas, se reinicia y el trabajador pierde lo avanzado. ¿Continuar?'
                : '¿Quitar la habitación ' + hab.numero + ' de la cola de ' + tr.usuario.nombre + '? Quedará sin asignar.';
            if (!confirm(pregunta)) return;
            try {
                var r = await apiPost('/api/asignaciones/desasignar', {
                    habitacion_id: hab.habitacion_id,
                    fecha: this.fecha,
                    asignacion_id: hab.id || null // v7.26: la tarjeta exacta (una Día/Noche puede tener dos)
                });
                if (r && r.ok) {
                    this.mostrarToast('exito', 'Habitación ' + hab.numero + ' desasignada.');
                    this.cargar();
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos desasignar.');
                }
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            }
        },

        // --- Helpers de UI ---

        // v7.26: la tarjeta de noche que todavía no se puede empezar. Antes de la hora, desde cuándo; después,
        // espera que termine la limpieza de la mañana de esa pieza.
        etiquetaProgramada(corta) {
            if (this.nocheAntesDeHora) {
                var hora = this.data.ventana_noche.hora;
                return corta ? hora : 'Desde las ' + hora;
            }
            return corta ? 'Espera' : 'Espera la mañana';
        },

        etiquetaEstadoHab(estado) {
            var map = {
                'sucia': 'Pendiente',
                'en_progreso': 'En progreso',
                'completada_pendiente_auditoria': 'Por inspeccionar',
                'aprobada': 'Aprobada',
                'aprobada_con_observacion': 'Aprobada c/obs.',
                'aprobada_automatica': 'Aprobada auto.',
                'rechazada': 'Rechazada',
                'sin_inspeccion': 'Sin inspección',
                'sin_inspeccionar': 'Sin inspeccionar',
                'programada': this.etiquetaProgramada(false), // v7.26: tarjeta de noche que todavía no se empieza
                'no_limpiada': 'No limpiada' // v7.26: la mañana no la limpió; la tomó la noche
            };
            return map[estado] || estado;
        },

        // Versión corta de etiquetaEstadoHab() para la fila de la cola en celular:
        // el texto completo ("Por inspeccionar", "Aprobada c/obs.") no cabe en una
        // sola línea junto al nombre y los botones — ver rediseño mobile de Asignaciones.
        etiquetaEstadoHabCorta(estado) {
            var map = {
                'sucia': 'Pend.',
                'en_progreso': 'En prog.',
                'completada_pendiente_auditoria': 'Por insp.',
                'aprobada': 'Aprob.',
                'aprobada_con_observacion': 'Aprob. c/obs.',
                'aprobada_automatica': 'Aprob. auto.',
                'rechazada': 'Rech.',
                'programada': this.etiquetaProgramada(true),
                'no_limpiada': 'No limp.'
            };
            return map[estado] || estado;
        },

        // Color sólido por estado en las tarjetas del pool "Sin asignar": sucia (ámbar)
        // vs rechazada (rojo) — para que la jefa de turno distinga de un vistazo cuál
        // necesita qué, según el estado real (sincronizado desde Cloudbeds). Reusa las
        // clases .chip-estado-*-activo (editables en Ajustes → Colores), no inventa color.
        colorEstadoPool(estado) {
            // v7.15: en un día futuro la tarjeta va en blanco. El color sería el estado de HOY, que no
            // dice nada de ese día (todo lo que sale ahí necesita limpieza según las reservas); lo de
            // ese día va en la etiqueta «Se va / Cambio / Sábanas». Decisión de Nicolás, 06/11/2026.
            if (this.esFuturo) {
                return 'bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100 border-gray-300 dark:border-gray-600';
            }
            // Hoy el pool solo trae 'sucia'/'rechazada' (las demás no aparecen ahí). Un día pasado
            // trae TODO el inventario sin filtrar por estado, así que hace falta pintar los seis.
            var validos = ['sucia', 'rechazada', 'en_progreso', 'completada_pendiente_auditoria', 'aprobada', 'aprobada_con_observacion', 'aprobada_automatica'];
            return validos.indexOf(estado) !== -1
                ? 'chip-estado-' + estado + '-activo border-transparent hover:opacity-85'
                : 'bg-white dark:bg-gray-700 text-gray-900 dark:text-gray-100 border-gray-300 dark:border-gray-600';
        },

        // Punto de ocupación (cb_frontdesk_status de Cloudbeds) en las fichas del pool "Sin
        // asignar" — mismo patrón visual que el punto amarillo de Nochero (color + title,
        // sin texto, para no engordar la ficha). Mismos colores que badgeOcupacion() en
        // habitaciones.php, para no inventar un lenguaje visual nuevo. "Stayover" no lleva
        // punto: se limpia igual todos los días, no aporta nada marcarlo acá.
        dotOcupacion(fs) {
            var map = {
                'check-in': { c: 'bg-sky-400', t: 'Llega hoy' },
                'check-out': { c: 'bg-orange-400', t: 'Se va hoy' },
                'turnover': { c: 'bg-purple-400', t: 'Cambio' },
            };
            return map[fs] || null;
        },

        claseBadgeHab(estado) {
            // Colores por estado: clases semánticas .chip-estado-* (editables en
            // Ajustes → Colores). Unifica esta vista con el resto de la app.
            var map = {
                'sucia': 'chip-estado-sucia',
                'en_progreso': 'chip-estado-en_progreso',
                'completada_pendiente_auditoria': 'chip-estado-completada_pendiente_auditoria',
                'aprobada': 'chip-estado-aprobada',
                'aprobada_con_observacion': 'chip-estado-aprobada_con_observacion',
                'aprobada_automatica': 'chip-estado-aprobada_automatica',
                'rechazada': 'chip-estado-rechazada',
                'programada': 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/40 dark:text-indigo-200',
                'no_limpiada': 'bg-gray-200 text-gray-700 dark:bg-gray-600 dark:text-gray-100'
            };
            return map[estado] || 'bg-gray-200 text-gray-800';
        },

        avatarUsuario(u) {
            if (!u) return '';
            var nombre = u.nombre || '';
            var inicial = nombre.trim().charAt(0).toUpperCase() || '?';
            var seed = (u.rut || nombre).toString();
            var hash = 0;
            for (var i = 0; i < seed.length; i++) {
                hash = ((hash << 5) - hash) + seed.charCodeAt(i);
                hash |= 0;
            }
            var colores = ['bg-blue-500', 'bg-emerald-500', 'bg-amber-500', 'bg-rose-500', 'bg-violet-500', 'bg-cyan-500', 'bg-orange-500', 'bg-pink-500'];
            var color = colores[Math.abs(hash) % colores.length];
            return '<span class="w-9 h-9 rounded-full ' + color + ' text-white font-bold flex items-center justify-center flex-shrink-0 text-sm">' + escapeHtml(inicial) + '</span>';
        },

        mostrarToast(tipo, mensaje) {
            this.toast = { visible: true, tipo: tipo, mensaje: mensaje };
            var self = this;
            setTimeout(function () { self.toast.visible = false; }, 2500);
        }
    };
}
</script>
