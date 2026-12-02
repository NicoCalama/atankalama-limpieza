<?php
/**
 * Listado de habitaciones.
 * Spec: docs/habitaciones.md
 *
 * Role-aware:
 *  - Trabajador (sin habitaciones.ver_todas) → sus asignadas del día (/api/usuarios/{id}/cola)
 *  - Supervisora / Recepción / Admin → lista completa con filtros hotel + estado (/api/habitaciones)
 *
 * Variable requerida: $usuario (Atankalama\Limpieza\Models\Usuario)
 */

require_once __DIR__ . '/componentes/toallas-adicionales.php';

$puedeVerTodas = $usuario->tienePermiso('habitaciones.ver_todas');
$puedeSincronizar = $usuario->tienePermiso('cloudbeds.forzar_sincronizacion');
// Menú contextual (marcar limpia/sucia/sin aseo a mano): mismo permiso que ya
// gatea el atajo "marcar limpia" existente (ver Kernel.php).
$puedeGestionarEstado = $usuario->tienePermiso('habitaciones.marcar_limpia_manual');
// Mensaje de alerta a la mucama (nota_recepcion): mismo permiso que ya gatea la nota
// en el detalle de la habitación. Recepción lo tiene aunque no tenga marcar_limpia_manual.
$puedeAgregarNota = $usuario->tienePermiso('habitaciones.agregar_nota');
// Inspección pre-entrega (v7): botón grande al pie de cada tarjeta (Recepción). Quien ve todas las
// piezas sin poder inspeccionar ve el resultado de hoy como franja, sin botón.
$puedeInspeccionar = $usuario->tienePermiso('revision_entrega.registrar');
// Editar edificio/piso de la pieza (el lápiz de la tarjeta): v7, permiso propio.
$puedeGestionarEdificios = $usuario->tienePermiso('habitaciones.gestionar_edificios');
// «Re-limpiar» una pieza que Recepción no aprobó (v7): es una asignación.
$puedeRelimpiar = $usuario->tienePermiso('asignaciones.asignar_manual');
// v7.23: la chapa Día / Noche / Día-Noche se cambia con el permiso de marcar nocheros (antes el botón «N» salía
// a todo el que veía todas las piezas). La hora de la tarde sale de Ajustes (HoraTardeService).
$puedeMarcarNochero = $usuario->tienePermiso('habitaciones.marcar_nochero');
$horaTarde = (new \Atankalama\Limpieza\Services\HoraTardeService())->hora();
// v7.28: «Pieza desocupada» en el menú de la tarjeta (Recepción). El número rojo lo ve todo el que ve la tarjeta.
$puedeMarcarDesocupada = $usuario->tienePermiso('habitaciones.marcar_desocupada');
// v7.28: «Toallas adicionales» en el mismo menú (Recepción). Ver ToallasService.
$puedeToallasAdicionales = $usuario->tienePermiso('toallas.registrar_adicionales');
// v7.28: «Sábanas» en el mismo menú (Supervisora y Recepción): cada cuánto se cambian y cambio manual.
$puedeGestionarSabanas = $usuario->tienePermiso('habitaciones.gestionar_sabanas');
?>

<div x-data="habitacionesApp(<?= $puedeVerTodas ? 'true' : 'false' ?>, <?= (int) $usuario->id ?>, <?= $puedeGestionarEstado ? 'true' : 'false' ?>, <?= $puedeAgregarNota ? 'true' : 'false' ?>, <?= $puedeInspeccionar ? 'true' : 'false' ?>, <?= $puedeGestionarEdificios ? 'true' : 'false' ?>, <?= $puedeRelimpiar ? 'true' : 'false' ?>, <?= $puedeMarcarNochero ? 'true' : 'false' ?>, '<?= htmlspecialchars($horaTarde, ENT_QUOTES, 'UTF-8') ?>', <?= $puedeMarcarDesocupada ? 'true' : 'false' ?>, <?= $puedeToallasAdicionales ? 'true' : 'false' ?>, <?= $puedeGestionarSabanas ? 'true' : 'false' ?>)"
     x-init="cargar()"
     @inspeccion-pre-entrega-registrada.window="onInspeccionRegistrada($event.detail)"
     @relimpieza-pedida.window="onRelimpiezaPedida($event.detail)">
    <div data-vg-context='{"inspecciona_entrega": <?= $puedeInspeccionar ? 'true' : 'false' ?>}' hidden></div>

    <!-- Header sticky -->
    <header class="sticky top-0 z-40 bg-white dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700 px-4 py-3">
        <div class="flex items-center justify-between max-w-5xl mx-auto">
            <h1 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Habitaciones</h1>
            <div class="flex items-center gap-1 flex-shrink-0">
                <?php if ($puedeSincronizar): ?>
                <button @click="sincronizarAhora()" :disabled="sincronizando"
                        class="min-h-[44px] flex items-center gap-1.5 px-3 rounded-lg text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 disabled:opacity-50">
                    <span :class="sincronizando ? 'animate-spin' : ''" class="inline-flex">
                        <i data-lucide="cloud-download" class="w-4 h-4"></i>
                    </span>
                    <span class="hidden sm:inline" x-text="sincronizando ? 'Sincronizando...' : 'Sincronizar ahora'"></span>
                </button>
                <?php endif; ?>
                <button @click="cargar()" :disabled="cargando"
                        class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-800"
                        aria-label="Refrescar">
                    <span :class="cargando ? 'animate-spin' : ''" class="inline-flex">
                        <i data-lucide="refresh-cw" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
                    </span>
                </button>
                <?php include __DIR__ . '/componentes/boton-tema.php'; ?>
            </div>
        </div>
    </header>

    <!-- Banner sin conexión -->
    <div x-show="sinConexion" x-cloak
         class="bg-yellow-100 dark:bg-yellow-900/30 text-yellow-800 dark:text-yellow-200 px-4 py-2 text-sm text-center">
        Sin conexión a internet.
    </div>

    <main class="pb-24 md:pb-8 px-4 py-4 max-w-5xl mx-auto">

        <?php if ($puedeVerTodas): ?>
        <!-- Filtros (solo roles con habitaciones.ver_todas) -->
        <div class="mb-4 space-y-3" data-tour="hb.filtros">
            <!-- Hotel -->
            <div>
                <p class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1.5">Hotel</p>
                <div class="flex flex-wrap items-center gap-x-1 gap-y-1">
                    <template x-for="(h, idx) in hotelesOpciones" :key="h.codigo">
                        <span class="inline-flex items-center">
                            <span x-show="idx > 0" class="text-gray-300 dark:text-gray-600 mx-1.5" aria-hidden="true">·</span>
                            <button @click="setHotel(h.codigo)"
                                    :class="hotel === h.codigo
                                        ? 'text-blue-600 dark:text-blue-400 font-semibold'
                                        : 'text-gray-500 dark:text-gray-400 hover:text-gray-800 dark:hover:text-gray-200 font-medium'"
                                    class="py-1 text-xs sm:text-sm transition">
                                <span x-text="h.etiqueta"></span>
                            </button>
                        </span>
                    </template>
                </div>
            </div>

            <!-- Estado -->
            <div>
                <p class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1.5">Estado</p>
                <div class="flex flex-wrap items-center gap-x-1 gap-y-1">
                    <template x-for="(e, idx) in estadosOpciones" :key="e.valor || 'todos'">
                        <span class="inline-flex items-center">
                            <span x-show="idx > 0" class="text-gray-300 dark:text-gray-600 mx-1.5" aria-hidden="true">·</span>
                            <button @click="setEstado(e.valor)"
                                    :class="estado === e.valor
                                        ? 'text-blue-600 dark:text-blue-400 font-semibold'
                                        : 'text-gray-500 dark:text-gray-400 hover:text-gray-800 dark:hover:text-gray-200 font-medium'"
                                    class="py-1 text-xs sm:text-sm transition">
                                <span x-text="e.etiqueta"></span>
                            </button>
                        </span>
                    </template>
                </div>
            </div>

            <!-- Edificio (solo si el listado actual tiene más de uno) -->
            <div x-show="edificiosFiltroOpciones.length > 1">
                <p class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1.5">Edificio</p>
                <div class="flex flex-wrap items-center gap-x-1 gap-y-1">
                    <template x-for="(ed, idx) in edificiosFiltroOpciones" :key="ed.id">
                        <span class="inline-flex items-center">
                            <span x-show="idx > 0" class="text-gray-300 dark:text-gray-600 mx-1.5" aria-hidden="true">·</span>
                            <button @click="setEdificio(ed.id)"
                                    :class="edificioFiltro === ed.id
                                        ? 'text-blue-600 dark:text-blue-400 font-semibold'
                                        : 'text-gray-500 dark:text-gray-400 hover:text-gray-800 dark:hover:text-gray-200 font-medium'"
                                    class="py-1 text-xs sm:text-sm transition">
                                <span x-text="ed.nombre"></span>
                            </button>
                        </span>
                    </template>
                </div>
            </div>

            <!-- Piso (solo con un edificio elegido y más de un piso con habitaciones) -->
            <div x-show="edificioFiltro !== '' && pisosFiltroOpciones.length > 1">
                <p class="text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1.5">Piso</p>
                <div class="flex flex-wrap items-center gap-x-1 gap-y-1">
                    <button @click="setPiso('')"
                            :class="pisoFiltro === ''
                                ? 'text-blue-600 dark:text-blue-400 font-semibold'
                                : 'text-gray-500 dark:text-gray-400 hover:text-gray-800 dark:hover:text-gray-200 font-medium'"
                            class="py-1 text-xs sm:text-sm transition">
                        Todos
                    </button>
                    <template x-for="p in pisosFiltroOpciones" :key="p">
                        <span class="inline-flex items-center">
                            <span class="text-gray-300 dark:text-gray-600 mx-1.5" aria-hidden="true">·</span>
                            <button @click="setPiso(p)"
                                    :class="pisoFiltro === p
                                        ? 'text-blue-600 dark:text-blue-400 font-semibold'
                                        : 'text-gray-500 dark:text-gray-400 hover:text-gray-800 dark:hover:text-gray-200 font-medium'"
                                    class="py-1 text-xs sm:text-sm transition">
                                <span x-text="'Piso ' + p"></span>
                            </button>
                        </span>
                    </template>
                </div>
            </div>

            <!-- Buscador por número (filtra en el cliente, igual que edificio/piso) -->
            <div>
                <label class="relative block">
                    <i data-lucide="search" class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                    <input type="text" x-model.trim="busqueda" placeholder="Buscar por número de habitación..."
                           class="w-full min-h-[40px] pl-9 pr-9 py-1.5 rounded-full border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-800 text-gray-900 dark:text-gray-100 text-sm focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
                    <button x-show="busqueda" x-cloak @click="busqueda = ''"
                            class="absolute right-2 top-1/2 -translate-y-1/2 p-1 text-gray-400 hover:text-gray-600 dark:hover:text-gray-300"
                            aria-label="Limpiar búsqueda">
                        <i data-lucide="x" class="w-4 h-4"></i>
                    </button>
                </label>
            </div>

            <!-- Quitar nochero masivo: solo aparece si hay alguna activa con los filtros actuales -->
            <div x-show="puedeMarcarNochero && nocherosActivosFiltrados.length > 0" x-cloak
                 class="flex items-center justify-between gap-3 px-3 py-2 rounded-lg bg-yellow-50 dark:bg-yellow-900/20 border border-yellow-300 dark:border-yellow-800">
                <p class="text-sm text-yellow-900 dark:text-yellow-200">
                    <span x-text="nocherosActivosFiltrados.length"></span>
                    <span x-text="nocherosActivosFiltrados.length === 1 ? 'habitación' : 'habitaciones'"></span> con chapa Noche o Día/Noche (con los filtros actuales).
                </p>
                <button type="button" @click="quitarTodosNocheros()" :disabled="quitandoTodosNocheros"
                        class="shrink-0 min-h-[36px] px-3 py-1.5 rounded-lg border border-yellow-500 text-yellow-800 dark:text-yellow-200 text-sm font-medium hover:bg-yellow-100 dark:hover:bg-yellow-900/40 disabled:opacity-50 transition">
                    <span x-text="quitandoTodosNocheros ? 'Quitando...' : 'Quitar todas'"></span>
                </button>
            </div>

            <!-- Contador de resultados (incluye cuántas de las que se ven son nochero) -->
            <p class="text-sm text-gray-500 dark:text-gray-400"
               x-text="habitacionesFiltradas.length + (habitacionesFiltradas.length === 1 ? ' habitación' : ' habitaciones') + resumenNocheros()"></p>
        </div>
        <?php endif; ?>

        <!-- Estado de carga inicial -->
        <template x-if="cargando && habitaciones.length === 0">
            <div class="min-h-[40vh] flex items-center justify-center">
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
        <template x-if="error && habitaciones.length === 0">
            <div class="min-h-[40vh] flex items-center justify-center px-4">
                <div class="text-center max-w-xs">
                    <i data-lucide="alert-circle" class="w-12 h-12 text-red-500 mx-auto mb-3"></i>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">No pudimos cargar</h2>
                    <p class="text-gray-600 dark:text-gray-400 mb-4" x-text="error"></p>
                    <button @click="cargar()"
                            class="min-h-[44px] px-6 py-2 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg transition">
                        Reintentar
                    </button>
                </div>
            </div>
        </template>

        <!-- Estado vacío -->
        <template x-if="!cargando && !error && habitaciones.length === 0">
            <div class="min-h-[40vh] flex items-center justify-center px-4">
                <div class="text-center max-w-xs">
                    <i data-lucide="inbox" class="w-12 h-12 text-gray-400 dark:text-gray-500 mx-auto mb-3"></i>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">Sin habitaciones</h2>
                    <p class="text-gray-600 dark:text-gray-400">
                        <?= $puedeVerTodas ? 'No hay habitaciones con los filtros seleccionados.' : 'No tienes habitaciones asignadas para hoy.' ?>
                    </p>
                </div>
            </div>
        </template>

        <!-- Sin resultados por el filtro de edificio/piso (hay habitaciones, pero ninguna calza) -->
        <template x-if="!cargando && !error && habitaciones.length > 0 && habitacionesFiltradas.length === 0">
            <div class="min-h-[40vh] flex items-center justify-center px-4">
                <div class="text-center max-w-xs">
                    <i data-lucide="building-2" class="w-12 h-12 text-gray-400 dark:text-gray-500 mx-auto mb-3"></i>
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">Sin habitaciones</h2>
                    <p class="text-gray-600 dark:text-gray-400">Ninguna habitación calza con el edificio/piso/búsqueda elegidos.</p>
                </div>
            </div>
        </template>

        <!-- Grid de tarjetas -->
        <template x-if="habitacionesFiltradas.length > 0">
            <div data-tour="hb.grid" class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 gap-3">
                <template x-for="hab in habitacionesFiltradas" :key="hab.clave || hab.id">
                    <div @click="if (!$event.target.closest('button')) window.location.href = u('/habitaciones/' + hab.id)"
                       class="relative rounded-xl border border-gray-200 dark:border-gray-700 border-l-4 overflow-hidden hover:shadow-md transition shadow-sm flex flex-col cursor-pointer group bg-white dark:bg-gray-800"
                       :class="[colorHotelBorde(hab.hotel_codigo), estadoAuditado(hab.estado) && !puedeInspeccionar && !tieneNoVigente(hab) ? 'opacity-60' : '']">
                        <div class="p-4 flex flex-col gap-2">
                            <div class="flex items-start justify-between" :class="hab.es_prueba ? 'flex-wrap' : ''">
                                <!-- v7.28: «Pieza desocupada» = número en rojo (Recepción avisó que el huésped ya dejó la pieza). -->
                                <span class="font-bold"
                                      :class="[hab.es_prueba ? 'text-lg' : 'text-2xl', hab.desocupada ? 'text-red-600 dark:text-red-400' : 'text-gray-900 dark:text-gray-100']"
                                      :title="hab.desocupada ? 'Recepción avisó que está desocupada · ' + (hab.desocupada_hora || '') : null"
                                      x-text="hab.numero"></span>
                                <div class="flex flex-col items-end gap-1">
                                    <span class="text-xs uppercase tracking-wide font-semibold"
                                          :class="etiquetaHotel(hab.hotel_codigo)"
                                          x-text="hotelCorto(hab.hotel_codigo)"></span>
                                    <div class="flex items-center gap-0.5">
                                        <template x-if="puedeGestionarEdificios">
                                            <button @click.stop="abrirModalEstructura(hab)"
                                                    class="opacity-0 group-hover:opacity-100 p-1 text-gray-400 hover:text-blue-600 transition"
                                                    title="Editar estructura">
                                                <i data-lucide="edit-3" class="w-4 h-4"></i>
                                            </button>
                                        </template>
                                        <template x-if="puedeGestionarEstado || puedeAgregarNota || puedeMarcarDesocupada || puedeToallasAdicionales || puedeGestionarSabanas">
                                            <button @click.stop="abrirMenuEstado(hab)"
                                                    class="p-1 text-gray-400 hover:text-blue-600 transition"
                                                    title="Más opciones">
                                                <i data-lucide="more-vertical" class="w-4 h-4"></i>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </div>
                            <!-- v7.5: habitación de prueba (solo la ve habitaciones.ver_prueba). Ver docs/habitacion-prueba.md -->
                            <template x-if="hab.es_prueba">
                                <span class="self-start inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold whitespace-nowrap bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200" title="Habitación de prueba: no toca Cloudbeds ni cuenta en los reportes">Sin Cloudbeds</span>
                            </template>
                            <div>
                                <p class="text-sm text-gray-600 dark:text-gray-400" x-text="hab.tipo_nombre || hab.tipo"></p>
                                <template x-if="hab.edificio || hab.piso">
                                    <p class="text-xs text-gray-500 dark:text-gray-500 mt-0.5 inline-flex items-center gap-1">
                                        <i data-lucide="building-2" class="w-3 h-3"></i>
                                        <span x-text="(hab.edificio || 'Sin edificio') + (hab.piso ? ' · Piso ' + hab.piso : '')"></span>
                                    </p>
                                </template>
                                <!-- Asignada a: solo supervisor/admin (habitaciones.ver_todas). La cola del
                                     trabajador no trae este campo, pero el guard queda explícito igual. -->
                                <template x-if="puedeVerTodas && hab.asignado_a_nombre">
                                    <p class="text-xs text-gray-500 dark:text-gray-500 mt-0.5 inline-flex items-center gap-1">
                                        <i data-lucide="user" class="w-3 h-3"></i>
                                        <span x-text="hab.asignado_a_nombre"></span>
                                    </p>
                                </template>
                            </div>
                            <!-- v7.30: toallas adicionales (siempre, 0 si no hay) a la izquierda del código de camas. -->
                            <div class="flex items-center justify-between gap-2">
                                <?= toallasAdicionales('hab') ?>
                                <template x-if="hab.cloudbeds_room_name">
                                    <span class="ml-auto" x-html="badgeCodigoRoomName(hab.cloudbeds_room_name)"></span>
                                </template>
                            </div>
                        </div>

                        <!-- Franja de estado: ancho completo, color exacto de Ajustes → Colores.
                             Es la señal principal de la ficha — el resto (edificio, ocupación,
                             sábanas) es contexto secundario. -->
                        <div class="mt-auto px-4 py-2.5 flex items-center gap-2" :class="claseBannerEstado(hab.estado)">
                            <span class="font-oswald text-sm font-semibold uppercase tracking-wide text-white" x-text="textoEstado(hab.estado)"></span>
                        </div>
                        <!-- v7.8: mantención o cerrada en Cloudbeds. Mientras dura no se asigna ni está en ninguna
                             cola; al terminar, la app genera su limpieza completa. Ver docs/cloudbeds.md §4.5 -->
                        <template x-if="hab.cb_bloqueo_tipo">
                            <div class="px-4 py-1.5 bg-slate-600 dark:bg-slate-700 text-white" :title="hab.cb_bloqueo_motivo || ''">
                                <p class="flex items-center gap-1.5">
                                    <span class="inline-flex shrink-0"><i data-lucide="wrench" class="w-3.5 h-3.5"></i></span>
                                    <span class="font-oswald text-xs font-semibold uppercase tracking-wide" x-text="textoBloqueo(hab)"></span>
                                </p>
                                <template x-if="hab.cb_bloqueo_motivo">
                                    <p class="text-[11px] leading-tight text-slate-100 truncate" x-text="hab.cb_bloqueo_motivo"></p>
                                </template>
                            </div>
                        </template>

                        <!-- Franja de badges + "N" (nochero): siempre presente para que el botón
                             "N" tenga un lugar fijo (esquina inferior derecha); los badges de
                             ocupación/sábanas siguen condicionales adentro. Ver docs/nocheros.md -->
                        <div class="px-4 py-1.5 flex flex-wrap gap-1 items-center border-t border-gray-100 dark:border-gray-700">
                            <template x-if="hab.cb_frontdesk_status && hab.cb_frontdesk_status !== 'unused'">
                                <span x-html="badgeOcupacion(hab.cb_frontdesk_status)"></span>
                            </template>
                            <template x-if="hab.toca_sabanas">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200">Sábanas hoy</span>
                            </template>
                            <!-- Solo indicador: la nota se agrega/edita en el detalle de la habitación. -->
                            <template x-if="hab.nota_recepcion">
                                <span :title="hab.nota_recepcion"
                                      class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-200">
                                    <i data-lucide="sticky-note" class="w-3 h-3"></i> Nota
                                </span>
                            </template>
                            <!-- v7.23: chapa Día / Noche / Día-Noche (antes el botón «N»). Se ve siempre, también la
                                 de Día (Nicolás, 10/11/2026); quien no puede marcar nocheros la ve sin poder tocarla. -->
                            <template x-if="puedeVerTodas">
                                <button type="button" @click.stop="puedeMarcarNochero && abrirNochero(hab)" :disabled="!puedeMarcarNochero"
                                        class="ml-auto shrink-0 min-h-[28px] px-2.5 rounded-full text-[11px] font-bold border transition inline-flex items-center disabled:cursor-default"
                                        :class="claseChapa(chapaDe(hab))"
                                        :title="tituloChapa(hab)"
                                        :aria-label="'Chapa de la habitación ' + hab.numero + ': ' + textoChapa(chapaDe(hab))"
                                        x-text="textoChapa(chapaDe(hab))"></button>
                            </template>
                            <!-- v7.30.1: quien limpia ve la misma chapa en su tarjeta, sin poder tocarla (un área común no lleva). -->
                            <template x-if="!puedeVerTodas && hab.chapa">
                                <span class="ml-auto shrink-0 min-h-[28px] px-2.5 rounded-full text-[11px] font-bold border inline-flex items-center"
                                      data-chapa :class="claseChapa(hab.chapa)" x-text="textoChapa(hab.chapa)"></span>
                            </template>
                        </div>

                        <!-- Inspección pre-entrega (v7): botón del mismo tamaño que la franja de estado. Abre la
                             ventana SÍ / NO (componentes/modal-inspeccion-pre-entrega.php) y muestra el resultado
                             vigente (hasta que la pieza cambia de estado). Es un <button>: el clic no abre el
                             detalle de la pieza. Solo se escribe en el
                             HTML para quien inspecciona (su ancla de la vista guiada no aparece a los demás). -->
                        <?php if ($puedeInspeccionar): ?>
                        <template x-if="puedeInspeccionar">
                            <button type="button" @click.stop="abrirInspeccion(hab)" data-tour="hb.inspeccion"
                                    class="w-full min-h-[44px] px-3 py-2 flex items-center justify-center gap-1.5 text-center border-t transition"
                                    :class="claseInspeccion(hab)"
                                    :title="tituloInspeccion(hab)">
                                <!-- Cada ícono va dentro de un <span>: Lucide reemplaza el <i> por un <svg> y,
                                     sin el envoltorio, Alpine no lo saca al cambiar de x-if (quedaban dos íconos). -->
                                <template x-if="!hab.revision_vigente">
                                    <span class="inline-flex shrink-0"><i data-lucide="clipboard-check" class="w-4 h-4"></i></span>
                                </template>
                                <template x-if="hab.revision_vigente && hab.revision_vigente.resultado === 'si'">
                                    <span class="inline-flex shrink-0"><i data-lucide="check-circle-2" class="w-4 h-4"></i></span>
                                </template>
                                <template x-if="hab.revision_vigente && hab.revision_vigente.resultado === 'no'">
                                    <span class="inline-flex shrink-0"><i data-lucide="x-circle" class="w-4 h-4"></i></span>
                                </template>
                                <span class="font-oswald text-xs sm:text-sm font-semibold uppercase tracking-wide leading-tight line-clamp-2 break-words" x-text="textoInspeccion(hab)"></span>
                            </button>
                        </template>
                        <?php endif; ?>
                        <!-- Quien ve todas las piezas sin inspeccionar (Supervisora) ve el resultado como franja. Un NO
                             sobre una pieza aprobada se vuelve el botón «Re-limpiar» para quien puede asignar. -->
                        <template x-if="!puedeInspeccionar && puedeVerTodas && hab.revision_vigente && !puedeRelimpiarPieza(hab)">
                            <div class="w-full min-h-[44px] px-3 py-2 flex items-center justify-center gap-1.5 text-center border-t"
                                 :class="claseInspeccion(hab)" :title="tituloInspeccion(hab)">
                                <span class="font-oswald text-xs sm:text-sm font-semibold uppercase tracking-wide leading-tight line-clamp-2 break-words" x-text="textoInspeccion(hab)"></span>
                            </div>
                        </template>
                        <template x-if="!puedeInspeccionar && puedeRelimpiarPieza(hab)">
                            <button type="button" @click.stop="abrirRelimpiar(hab)"
                                    class="w-full min-h-[44px] px-3 py-2 flex items-center justify-center gap-1.5 text-center border-t transition"
                                    :class="claseInspeccion(hab)" :title="tituloInspeccion(hab)">
                                <span class="inline-flex shrink-0"><i data-lucide="rotate-cw" class="w-4 h-4"></i></span>
                                <span class="font-oswald text-xs sm:text-sm font-semibold uppercase tracking-wide leading-tight line-clamp-2 break-words" x-text="textoRelimpiar(hab)"></span>
                            </button>
                        </template>
                    </div>
                </template>
            </div>
        </template>

    </main>

    <!-- Modal Editar Estructura -->
    <template x-if="modalEstructura.abierta">
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50" @click.self="cerrarModalEstructura()">
            <div class="bg-white dark:bg-gray-800 rounded-xl max-w-sm w-full p-5 shadow-xl relative">
                <button @click="cerrarModalEstructura()" class="absolute top-4 right-4 text-gray-500 hover:text-gray-700 dark:hover:text-gray-300">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
                <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-4">Editar Habitación <span x-text="modalEstructura.hab.numero"></span></h3>
                
                <form @submit.prevent="guardarEstructura()">
                    <div class="space-y-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Edificio</label>
                            <select x-model="modalEstructura.form.edificio_id" @change="alCambiarEdificioModal()"
                                    class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 focus:ring-2 focus:ring-blue-500">
                                <option value="">Sin edificio</option>
                                <template x-for="ed in edificiosDisponibles" :key="ed.id">
                                    <option :value="ed.id" x-text="ed.nombre"></option>
                                </template>
                            </select>
                        </div>
                        <div x-show="modalEstructura.form.edificio_id">
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Piso</label>
                            <select x-model.number="modalEstructura.form.piso"
                                    class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 focus:ring-2 focus:ring-blue-500">
                                <option value="">Selecciona...</option>
                                <template x-for="piso in pisosDisponiblesModal" :key="piso">
                                    <option :value="piso" x-text="'Piso ' + piso"></option>
                                </template>
                            </select>
                        </div>
                    </div>
                    
                    <div class="mt-6 flex justify-end gap-2">
                        <button type="button" @click="cerrarModalEstructura()" class="px-4 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 rounded-lg">
                            Cancelar
                        </button>
                        <button type="submit" :disabled="modalEstructura.guardando" class="px-4 py-2 text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 rounded-lg disabled:opacity-50">
                            <span x-show="!modalEstructura.guardando">Guardar</span>
                            <span x-show="modalEstructura.guardando">Guardando...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- Modal de la chapa (v7.23): Día (sin marca), Noche o Día/Noche, con su vigencia -->
    <template x-if="modalNochero.abierta">
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50" @click.self="cerrarModalNochero()">
            <div class="bg-white dark:bg-gray-800 rounded-xl max-w-sm w-full p-5 shadow-xl relative max-h-[90vh] overflow-y-auto">
                <button @click="cerrarModalNochero()" class="absolute top-4 right-4 min-h-[44px] min-w-[44px] -mt-3 -mr-3 flex items-center justify-center text-gray-500 hover:text-gray-700 dark:hover:text-gray-300" aria-label="Cerrar">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
                <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-1">Habitación <span x-text="modalNochero.hab.numero"></span>: Día o Noche</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                    Para huéspedes de turno. La chapa se ve en Asignaciones e Inspección mientras esté vigente; al vencer vuelve a Día.
                </p>

                <form @submit.prevent="guardarNochero()">
                    <div class="space-y-2 mb-4" role="radiogroup" aria-label="Chapa de la habitación">
                        <template x-for="op in opcionesChapa" :key="op.valor">
                            <button type="button" role="radio" :aria-checked="modalNochero.form.modo === op.valor ? 'true' : 'false'"
                                    @click="elegirModoChapa(op.valor)"
                                    :class="modalNochero.form.modo === op.valor ? 'border-blue-500 bg-blue-50 dark:bg-blue-900/20' : 'border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800'"
                                    class="w-full min-h-[52px] text-left rounded-xl border-2 p-3 flex items-start gap-3 transition">
                                <span :class="modalNochero.form.modo === op.valor ? 'border-blue-600' : 'border-gray-300 dark:border-gray-600'"
                                      class="mt-0.5 w-5 h-5 rounded-full border-2 flex items-center justify-center flex-shrink-0">
                                    <span x-show="modalNochero.form.modo === op.valor" class="w-2.5 h-2.5 rounded-full bg-blue-600"></span>
                                </span>
                                <span>
                                    <span class="block text-sm font-semibold text-gray-900 dark:text-gray-100" x-text="op.titulo"></span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="op.texto"></span>
                                </span>
                            </button>
                        </template>
                    </div>

                    <div x-show="modalNochero.form.modo !== 'dia'">
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">Vigente hasta</label>
                        <input type="date" x-model="modalNochero.form.hasta" :min="fechaMinimaNochero"
                               class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 focus:ring-2 focus:ring-blue-500">
                        <!-- Vigencias típicas: hoy + N días con un clic. Sin mínimo de días: puede
                             ser desde mañana mismo (ver HabitacionService::marcarNochero). -->
                        <div class="flex items-center gap-4 mt-1.5">
                            <button type="button" @click="fijarVigenciaNochero(4)"
                                    class="text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline">4 días</button>
                            <button type="button" @click="fijarVigenciaNochero(7)"
                                    class="text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline">7 días</button>
                            <button type="button" @click="fijarVigenciaNochero(10)"
                                    class="text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline">10 días</button>
                        </div>
                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">Puedes editarla después.</p>
                    </div>

                    <div class="mt-6 flex justify-end gap-2">
                        <button type="button" @click="cerrarModalNochero()" class="min-h-[44px] px-4 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 rounded-lg">
                            Cancelar
                        </button>
                        <button type="submit" :disabled="modalNochero.guardando" class="min-h-[44px] px-4 py-2 text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 rounded-lg disabled:opacity-50">
                            <span x-show="!modalNochero.guardando">Guardar</span>
                            <span x-show="modalNochero.guardando">Guardando...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </template>

    <!-- v7.28: ventana «Sábanas» de la pieza (menú ⋮). Opción «Cada N días» hasta una fecha (vencida vuelve a la del
         hotel) y cambio manual para la próxima limpieza (o la que se está haciendo). Ver SabanasPiezaService. -->
    <template x-if="modalSabanas.abierta">
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50" @click.self="cerrarSabanas()">
            <div class="bg-white dark:bg-gray-800 rounded-xl max-w-sm w-full p-5 shadow-xl relative max-h-[90vh] overflow-y-auto">
                <button @click="cerrarSabanas()" class="absolute top-4 right-4 min-h-[44px] min-w-[44px] -mt-3 -mr-3 flex items-center justify-center text-gray-500 hover:text-gray-700 dark:hover:text-gray-300" aria-label="Cerrar">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
                <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-1">Habitación <span x-text="modalSabanas.hab.numero"></span>: sábanas</h3>
                <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                    Siempre se cambian cuando el huésped se va. Mientras sigue, cada cuántos días:
                </p>

                <form @submit.prevent="guardarOpcionSabanas()">
                    <div class="space-y-2 mb-4" role="radiogroup" aria-label="Cada cuánto se cambian las sábanas">
                        <template x-for="op in opcionesSabanasPieza" :key="op.clave">
                            <button type="button" role="radio" :aria-checked="modalSabanas.form.opcion === op.id ? 'true' : 'false'"
                                    @click="elegirOpcionSabanas(op.id)"
                                    :class="modalSabanas.form.opcion === op.id ? 'border-blue-500 bg-blue-50 dark:bg-blue-900/20' : 'border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800'"
                                    class="w-full min-h-[52px] text-left rounded-xl border-2 p-3 flex items-start gap-3 transition">
                                <span :class="modalSabanas.form.opcion === op.id ? 'border-blue-600' : 'border-gray-300 dark:border-gray-600'"
                                      class="mt-0.5 w-5 h-5 rounded-full border-2 flex items-center justify-center flex-shrink-0">
                                    <span x-show="modalSabanas.form.opcion === op.id" class="w-2.5 h-2.5 rounded-full bg-blue-600"></span>
                                </span>
                                <span>
                                    <span class="block text-sm font-semibold text-gray-900 dark:text-gray-100" x-text="op.titulo"></span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="op.texto"></span>
                                </span>
                            </button>
                        </template>
                        <template x-if="modalSabanas.cargando">
                            <p class="text-sm text-gray-500 dark:text-gray-400">Cargando opciones...</p>
                        </template>
                    </div>

                    <div x-show="modalSabanas.form.opcion !== null">
                        <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1" for="sabanas-hasta">Vigente hasta</label>
                        <input id="sabanas-hasta" type="date" x-model="modalSabanas.form.hasta" :min="fechaMinimaNochero"
                               class="w-full px-3 py-2 min-h-[44px] border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 focus:ring-2 focus:ring-blue-500">
                        <div class="flex items-center gap-4 mt-1.5">
                            <button type="button" @click="fijarVigenciaSabanas(7)" class="min-h-[32px] text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline">7 días</button>
                            <button type="button" @click="fijarVigenciaSabanas(14)" class="min-h-[32px] text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline">14 días</button>
                            <button type="button" @click="fijarVigenciaSabanas(30)" class="min-h-[32px] text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline">30 días</button>
                        </div>
                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">Después de esa fecha vuelve sola a la del hotel.</p>
                    </div>

                    <p x-show="modalSabanas.error" class="mt-3 text-sm text-red-600 dark:text-red-400" x-text="modalSabanas.error"></p>

                    <div class="mt-4 flex justify-end gap-2">
                        <button type="submit" :disabled="modalSabanas.guardando || !cambioOpcionSabanas"
                                class="min-h-[44px] px-4 py-2 text-sm font-medium text-white bg-blue-600 hover:bg-blue-700 rounded-lg disabled:opacity-50">
                            <span x-text="modalSabanas.guardando ? 'Guardando...' : 'Guardar'"></span>
                        </button>
                    </div>
                </form>

                <!-- Cambio manual: la próxima limpieza trae el ítem de sábanas. -->
                <div class="mt-5 pt-4 border-t border-gray-200 dark:border-gray-700">
                    <h4 class="text-sm font-semibold text-gray-900 dark:text-gray-100 mb-1">Cambio de sábanas manual</h4>
                    <template x-if="modalSabanas.hab.sabanas_manual_pendiente">
                        <div class="rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 p-3 space-y-2">
                            <p class="text-sm text-amber-900 dark:text-amber-100">Pendiente: la próxima limpieza trae el cambio de sábanas.</p>
                            <button type="button" @click="quitarSabanasManual()" :disabled="modalSabanas.guardandoManual"
                                    class="min-h-[44px] px-4 text-sm font-medium rounded-lg bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600 text-gray-800 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700 disabled:opacity-50">
                                <span x-text="modalSabanas.guardandoManual ? 'Quitando...' : 'Quitar cambio'"></span>
                            </button>
                        </div>
                    </template>
                    <template x-if="!modalSabanas.hab.sabanas_manual_pendiente">
                        <div class="space-y-2">
                            <p class="text-xs text-gray-500 dark:text-gray-400">Para la próxima limpieza. Si alguien la está limpiando ahora, se le suma a esa limpieza y le llega un aviso.</p>
                            <button type="button" @click="agregarSabanasManual()" :disabled="modalSabanas.guardandoManual"
                                    class="w-full min-h-[44px] px-4 text-sm font-semibold rounded-lg bg-amber-500 hover:bg-amber-600 text-white disabled:opacity-50 inline-flex items-center justify-center gap-2">
                                <i data-lucide="bed-double" class="w-4 h-4"></i>
                                <span x-text="modalSabanas.guardandoManual ? 'Agregando...' : 'Agregar cambio de sábanas'"></span>
                            </button>
                        </div>
                    </template>
                    <p x-show="modalSabanas.hab.sabanas_manual_el" class="text-xs text-gray-500 dark:text-gray-400 mt-2"
                       x-text="'Último cambio manual: ' + formatearFechaCorta(modalSabanas.hab.sabanas_manual_el)"></p>
                    <p x-show="modalSabanas.errorManual" class="mt-2 text-sm text-red-600 dark:text-red-400" x-text="modalSabanas.errorManual"></p>
                </div>

                <button type="button" @click="cerrarSabanas()" class="w-full min-h-[44px] mt-4 text-sm font-medium text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300">
                    Cerrar
                </button>
            </div>
        </div>
    </template>

    <!-- Modal Cambiar Estado (menú contextual: marcar limpia/sucia, cliente no desea aseo).
         Modal centrado en vez de dropdown: la tarjeta tiene overflow-hidden (para la franja
         de estado con esquinas redondeadas) y recorta cualquier dropdown que se salga de
         sus bordes. -->
    <template x-if="modalAccionesEstado.abierta">
        <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50" @click.self="cerrarMenuEstado()">
            <div class="bg-white dark:bg-gray-800 rounded-xl max-w-sm w-full p-5 shadow-xl relative">
                <button @click="cerrarMenuEstado()" class="absolute top-4 right-4 text-gray-500 hover:text-gray-700 dark:hover:text-gray-300">
                    <i data-lucide="x" class="w-5 h-5"></i>
                </button>
                <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-4">
                    Habitación <span x-text="modalAccionesEstado.hab.numero"></span>
                </h3>

                <div class="space-y-2">
                    <!-- v7.28 «Pieza desocupada»: Recepción avisa que el huésped ya dejó la pieza; el número se pone
                         rojo hasta que la pieza se termina de limpiar (o al día siguiente). -->
                    <template x-if="puedeMarcarDesocupada">
                        <button type="button" @click="alternarDesocupada(modalAccionesEstado.hab)" :disabled="desocupadaEnCurso"
                                class="w-full min-h-[44px] text-left px-4 rounded-lg border border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 disabled:opacity-50 inline-flex items-center gap-2">
                            <i data-lucide="door-open" class="w-4 h-4 text-red-600 dark:text-red-400 flex-shrink-0"></i>
                            <span x-text="modalAccionesEstado.hab.desocupada ? 'Quitar «Pieza desocupada»' : 'Pieza desocupada'"></span>
                        </button>
                    </template>
                    <!-- v7.28 «Toallas adicionales»: las que Recepción entrega aparte de la pre-entrega. Se cruzan con
                         las que recupera Aseo en Reportes → Operaciones → Toallas. -->
                    <template x-if="puedeToallasAdicionales && !formToallas.abierto">
                        <button type="button" @click="abrirFormToallas()"
                                class="w-full min-h-[44px] text-left px-4 rounded-lg border border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 inline-flex items-center gap-2">
                            <i data-lucide="layers" class="w-4 h-4 text-emerald-600 dark:text-emerald-400 flex-shrink-0"></i>
                            <span>Toallas adicionales</span>
                        </button>
                    </template>
                    <template x-if="formToallas.abierto">
                        <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-3 space-y-3">
                            <p class="text-sm font-medium text-gray-800 dark:text-gray-200">¿Cuántas toallas adicionales entregaste?</p>
                            <div class="flex items-center justify-center gap-4">
                                <button type="button" @click="cambiarCantidadToallas(-1)" :disabled="formToallas.enviando || formToallas.cantidad <= 1" aria-label="Una menos"
                                        class="min-h-[48px] min-w-[48px] rounded-xl border-2 border-gray-200 dark:border-gray-600 text-2xl font-bold text-gray-800 dark:text-gray-200 disabled:opacity-40">−</button>
                                <span class="text-3xl font-bold text-gray-900 dark:text-gray-100 w-14 text-center" x-text="formToallas.cantidad"></span>
                                <button type="button" @click="cambiarCantidadToallas(1)" :disabled="formToallas.enviando || formToallas.cantidad >= 50" aria-label="Una más"
                                        class="min-h-[48px] min-w-[48px] rounded-xl border-2 border-gray-200 dark:border-gray-600 text-2xl font-bold text-gray-800 dark:text-gray-200 disabled:opacity-40">+</button>
                            </div>
                            <p x-show="formToallas.error" class="text-sm text-red-600 dark:text-red-400" x-text="formToallas.error"></p>
                            <div class="flex gap-2">
                                <button type="button" @click="formToallas.abierto = false" :disabled="formToallas.enviando"
                                        class="flex-1 min-h-[44px] px-3 text-sm font-medium rounded-lg bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-900 dark:text-gray-100 transition disabled:opacity-50">
                                    Cancelar
                                </button>
                                <button type="button" @click="registrarToallasAdicionales()" :disabled="formToallas.enviando"
                                        class="flex-1 min-h-[44px] px-3 text-sm font-semibold rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white transition disabled:opacity-50">
                                    <span x-text="formToallas.enviando ? 'Guardando...' : 'Registrar'"></span>
                                </button>
                            </div>
                        </div>
                    </template>
                    <!-- v7.28 «Sábanas»: cada cuánto se cambian en esta pieza (hasta una fecha) y cambio manual. -->
                    <template x-if="puedeGestionarSabanas && !formToallas.abierto">
                        <button type="button" @click="abrirSabanas(modalAccionesEstado.hab)"
                                class="w-full min-h-[44px] text-left px-4 rounded-lg border border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 inline-flex items-center gap-2">
                            <i data-lucide="bed-double" class="w-4 h-4 text-amber-600 dark:text-amber-400 flex-shrink-0"></i>
                            <span class="flex-1">Sábanas</span>
                            <span x-show="modalAccionesEstado.hab.sabanas_manual_pendiente" class="text-xs font-medium text-amber-700 dark:text-amber-300">Cambio pendiente</span>
                        </button>
                    </template>
                    <template x-if="puedeMarcarLimpia(modalAccionesEstado.hab)">
                        <button type="button" @click="marcarLimpia(modalAccionesEstado.hab)" :disabled="accionEstadoEnCurso"
                                class="w-full min-h-[44px] text-left px-4 rounded-lg border border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 disabled:opacity-50">
                            Marcar limpia
                        </button>
                    </template>
                    <template x-if="puedeMarcarSucia(modalAccionesEstado.hab)">
                        <button type="button" @click="marcarSucia(modalAccionesEstado.hab)" :disabled="accionEstadoEnCurso"
                                class="w-full min-h-[44px] text-left px-4 rounded-lg border border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 disabled:opacity-50">
                            Marcar sucia
                        </button>
                    </template>
                    <template x-if="puedeSinAseoCliente(modalAccionesEstado.hab)">
                        <button type="button" @click="sinAseoCliente(modalAccionesEstado.hab)" :disabled="accionEstadoEnCurso"
                                class="w-full min-h-[44px] text-left px-4 rounded-lg border border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 disabled:opacity-50">
                            Cliente no desea aseo
                        </button>
                    </template>

                    <!-- Mensaje a la mucama: se pega a la ficha (nota_recepcion) y manda push —
                         solo tiene sentido si hay alguien asignado hoy a quien avisarle. -->
                    <template x-if="puedeAgregarNota && !formMensaje.abierto">
                        <button type="button" @click="abrirFormMensaje()" :disabled="!modalAccionesEstado.hab.asignado_a_nombre"
                                class="w-full min-h-[44px] text-left px-4 rounded-lg border border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-700 disabled:opacity-50 disabled:cursor-not-allowed inline-flex items-center gap-2">
                            <i data-lucide="sticky-note" class="w-4 h-4 text-blue-600 flex-shrink-0"></i>
                            <span x-text="modalAccionesEstado.hab.asignado_a_nombre ? 'Enviar mensaje a la mucama' : 'Enviar mensaje (sin asignar hoy)'"></span>
                        </button>
                    </template>

                    <template x-if="formMensaje.abierto">
                        <div class="space-y-2">
                            <!-- v7.4 (gerencia, 10/10/2026: sin cuadros de texto): uno o varios mensajes de la
                                 lista «nota_recepcion» (Ajustes → Checklists y listas). -->
                            <template x-if="cargandoMensajes && mensajesNota.length === 0">
                                <p class="text-sm text-gray-500 dark:text-gray-400">Cargando mensajes...</p>
                            </template>
                            <template x-if="errorMensajes">
                                <p class="text-sm text-red-600 dark:text-red-400" x-text="errorMensajes"></p>
                            </template>
                            <div class="grid grid-cols-2 gap-2">
                                <template x-for="m in mensajesNota" :key="m.id">
                                    <button type="button" @click="alternarMensaje(m.id)" :aria-pressed="formMensaje.elegidas.includes(m.id) ? 'true' : 'false'"
                                            :class="formMensaje.elegidas.includes(m.id)
                                                ? 'border-blue-600 bg-blue-50 dark:bg-blue-900/30 text-blue-800 dark:text-blue-200'
                                                : 'border-gray-200 dark:border-gray-600 text-gray-800 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700'"
                                            class="min-h-[44px] rounded-xl border-2 px-3 text-sm font-medium text-left flex items-center justify-between gap-2">
                                        <span x-text="m.nombre"></span>
                                        <span x-show="formMensaje.elegidas.includes(m.id)" aria-hidden="true">✓</span>
                                    </button>
                                </template>
                            </div>
                            <div class="flex gap-2">
                                <button type="button" @click="formMensaje.abierto = false; formMensaje.elegidas = []"
                                        class="flex-1 min-h-[40px] px-3 text-sm font-medium rounded-lg bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-900 dark:text-gray-100 transition">
                                    Cancelar
                                </button>
                                <button type="button" @click="enviarMensajeMucama()" :disabled="formMensaje.enviando || formMensaje.elegidas.length === 0"
                                        class="flex-1 min-h-[40px] px-3 text-sm font-semibold rounded-lg bg-blue-600 hover:bg-blue-700 text-white transition disabled:opacity-50">
                                    <span x-text="formMensaje.enviando ? 'Enviando...' : 'Enviar'"></span>
                                </button>
                            </div>
                        </div>
                    </template>
                </div>

                <button type="button" @click="cerrarMenuEstado()" class="w-full min-h-[44px] mt-4 text-sm font-medium text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-300">
                    Cancelar
                </button>
            </div>
        </div>
    </template>

    <!-- v7.28: confirmación corta (toallas adicionales). -->
    <div x-show="aviso" x-cloak x-transition
         class="fixed bottom-20 left-1/2 -translate-x-1/2 bg-emerald-600 text-white px-4 py-2 rounded-lg shadow-lg text-sm z-[55] max-w-[90vw] text-center"
         x-text="aviso"></div>
</div>

<script>
function habitacionesApp(puedeVerTodas, usuarioId, puedeGestionarEstado, puedeAgregarNota, puedeInspeccionar, puedeGestionarEdificios, puedeRelimpiar, puedeMarcarNochero, horaTarde, puedeMarcarDesocupada, puedeToallasAdicionales, puedeGestionarSabanas) {
    return {
        // v7.28: ventana «Sábanas» (Supervisora y Recepción). Ver SabanasPiezaService. form.opcion null = la del hotel.
        puedeGestionarSabanas: !!puedeGestionarSabanas,
        modalSabanas: { abierta: false, hab: null, cargando: false, guardando: false, guardandoManual: false, error: '', errorManual: '', form: { opcion: null, hasta: '' } },
        opcionesSabanas: [],
        // v7.28: «Pieza desocupada» (Recepción). Ver HabitacionService::marcarDesocupada().
        puedeMarcarDesocupada: !!puedeMarcarDesocupada,
        desocupadaEnCurso: false,
        // v7.28: «Toallas adicionales» (Recepción), dentro del mismo menú. La clave evita duplicar si la señal falla
        // y se vuelve a tocar «Registrar» con la misma cantidad.
        puedeToallasAdicionales: !!puedeToallasAdicionales,
        formToallas: { abierto: false, cantidad: 1, enviando: false, error: '', clave: null, claveCantidad: null },
        // v7.28.1: envíos de «Toallas adicionales» sin respuesta (señal mala), por pieza: { cantidad, clave, t }. Si en
        // los próximos 10 minutos se vuelve a registrar LA MISMA cantidad, aunque se haya cerrado y reabierto el menú,
        // va con la misma clave y el servidor no la duplica. Mismo criterio que la pre-entrega (inspeccionPendientes).
        toallasPendientes: {},
        aviso: '',
        avisoTimer: null,
        puedeVerTodas: puedeVerTodas,
        // v7.23: la chapa la cambia quien puede marcar nocheros; la hora de la tarde viene de Ajustes.
        puedeMarcarNochero: !!puedeMarcarNochero,
        horaTarde: horaTarde || '16:00',
        usuarioId: usuarioId,
        puedeGestionarEstado: puedeGestionarEstado,
        puedeAgregarNota: puedeAgregarNota,
        puedeInspeccionar: !!puedeInspeccionar,
        puedeGestionarEdificios: !!puedeGestionarEdificios,
        puedeRelimpiar: !!puedeRelimpiar,
        modalAccionesEstado: { abierta: false, hab: null },
        accionEstadoEnCurso: false,
        // Formulario de mensaje a la mucama (dentro del mismo modal de acciones): se pega
        // a nota_recepcion, la mucama lo ve al abrir la habitación y recibe push. Se limpia
        // sola al completar la limpieza (ChecklistService). Ver docs y HabitacionService::agregarNota().
        // v7.4: mensajes de la lista «nota_recepcion» (varios a la vez), sin texto libre.
        formMensaje: { abierto: false, elegidas: [], enviando: false },
        mensajesNota: [],
        cargandoMensajes: false,
        errorMensajes: '',
        habitaciones: [],
        edificios: [], // All buildings from API
        cargando: false,
        sincronizando: false,
        error: null,
        sinConexion: !navigator.onLine,

        hotel: localStorage.getItem('habitaciones_hotel') || 'ambos',
        estado: localStorage.getItem('habitaciones_estado') || '',
        // Edificio/piso: filtran en el cliente sobre lo ya cargado (hotel+estado son
        // los únicos filtros que van al servidor). edificioFiltro guarda el edificio_id
        // (number, '' = todos); pisoFiltro guarda el número de piso ('' = todos).
        edificioFiltro: localStorage.getItem('habitaciones_edificio') ? parseInt(localStorage.getItem('habitaciones_edificio'), 10) : '',
        pisoFiltro: localStorage.getItem('habitaciones_piso') ? parseInt(localStorage.getItem('habitaciones_piso'), 10) : '',
        // Buscador por número: filtra en el cliente sobre lo ya cargado, igual que
        // edificio/piso. No se persiste (búsqueda puntual, no una preferencia).
        busqueda: '',

        modalEstructura: {
            abierta: false,
            guardando: false,
            hab: null,
            form: { edificio_id: '', piso: '' }
        },

        modalNochero: {
            abierta: false,
            guardando: false,
            hab: null,
            form: { modo: 'dia', hasta: '' } // v7.23: modo 'dia' (sin marca), 'noche' o 'dia_noche'
        },
        quitandoTodosNocheros: false,

        // v7.23: las tres chapas de la ventana. Noche y Día/Noche piden «hasta cuándo»; Día quita la marca.
        get opcionesChapa() {
            return [
                { valor: 'dia', titulo: 'Día', texto: 'Como un hotel normal: un aseo en la mañana. Es lo de siempre, sin marca.' },
                { valor: 'noche', titulo: 'Noche', texto: 'Huésped de turno noche: un aseo, en la tarde.' },
                { valor: 'dia_noche', titulo: 'Día/Noche', texto: 'Huéspedes de turno día y noche: dos aseos. Desde las ' + this.horaTarde + ' vuelve a sucia, aunque ya esté aprobada.' },
            ];
        },

        get edificiosDisponibles() {
            if (!this.modalEstructura.hab) return [];
            // Filtrar edificios por el hotel de la habitacion seleccionada
            return this.edificios.filter(ed => ed.hotel_id == this.modalEstructura.hab.hotel_id);
        },

        get pisosDisponiblesModal() {
            if (!this.modalEstructura.form.edificio_id) return [];
            var ed = this.edificios.find(e => e.id == this.modalEstructura.form.edificio_id);
            if (!ed) return [];
            var pisos = [];
            for (var i = 1; i <= ed.pisos; i++) pisos.push(i);
            return pisos;
        },

        // Fecha mínima seleccionable en el modal de nochero: hoy (sin vigencia mínima —
        // ver HabitacionService::marcarNochero, el backend es la autoridad real).
        // hoyServidor() y no new Date(): la fecha del día es la de Chile, no la del navegador.
        get fechaMinimaNochero() {
            return window.hoyServidor();
        },

        // Atajos de vigencia del modal de nochero: hoy + N días. Suma sobre componentes de
        // fecha LOCALES (no toISOString, que convierte a UTC) para no correrse de día según
        // el huso horario del navegador de quien esté usando la app.
        fijarVigenciaNochero(dias) {
            var partes = window.hoyServidor().split('-').map(Number);
            var d = new Date(partes[0], partes[1] - 1, partes[2]);
            d.setDate(d.getDate() + dias);
            var pad = function (n) { return String(n).padStart(2, '0'); };
            this.modalNochero.form.hasta = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        },

        // Edificios presentes en el listado ya cargado (hotel+estado del servidor),
        // como {id, nombre}. Se arma desde las propias habitaciones (no desde el
        // catálogo completo de /api/edificios) para no ofrecer edificios sin
        // habitaciones visibles con los filtros actuales.
        get edificiosFiltroOpciones() {
            var vistos = {};
            var out = [];
            this.habitaciones.forEach(function (h) {
                if (h.edificio_id && !vistos[h.edificio_id]) {
                    vistos[h.edificio_id] = true;
                    out.push({ id: h.edificio_id, nombre: h.edificio || ('Edificio ' + h.edificio_id) });
                }
            });
            out.sort(function (a, b) { return a.nombre.localeCompare(b.nombre); });
            return out;
        },

        // Pisos con habitaciones dentro del edificio elegido.
        get pisosFiltroOpciones() {
            if (this.edificioFiltro === '') return [];
            var vistos = {};
            var out = [];
            this.habitaciones.forEach(function (h) {
                if (h.edificio_id === this.edificioFiltro && h.piso !== null && h.piso !== undefined && !vistos[h.piso]) {
                    vistos[h.piso] = true;
                    out.push(h.piso);
                }
            }, this);
            out.sort(function (a, b) { return a - b; });
            return out;
        },

        // Lista efectivamente renderizada: habitaciones ya cargadas, filtradas en el
        // cliente por edificio/piso (hotel y estado ya vienen filtrados del servidor).
        // Solo aplica a roles con habitaciones.ver_todas (los únicos con los chips
        // visibles): sin este resguardo, un edificioFiltro/pisoFiltro que quedó en
        // localStorage de una sesión anterior en el mismo navegador podría recortar
        // en silencio la cola de un trabajador que no tiene forma de verlo ni limpiarlo.
        get habitacionesFiltradas() {
            var self = this;
            var texto = this.busqueda.trim().toLowerCase();
            return this.habitaciones.filter(function (h) {
                if (self.puedeVerTodas) {
                    if (self.edificioFiltro !== '' && h.edificio_id !== self.edificioFiltro) return false;
                    if (self.pisoFiltro !== '' && h.piso !== self.pisoFiltro) return false;
                }
                if (texto !== '' && String(h.numero).toLowerCase().indexOf(texto) === -1) return false;
                return true;
            });
        },

        // Habitaciones nochero activas dentro de lo que se está viendo ahora (respeta
        // hotel/estado/edificio/piso/búsqueda) — es lo que afecta "Quitar todas".
        get nocherosActivosFiltrados() {
            return this.habitacionesFiltradas.filter(function (h) { return h.es_nochero; });
        },

        // Complemento del contador de resultados: " · N con chapa" (Noche o Día/Noche; vacío si no hay
        // ninguna con los filtros actuales, para no ensuciar el contador siempre).
        resumenNocheros() {
            var n = this.nocherosActivosFiltrados.length;
            if (n === 0) return '';
            return ' · ' + n + ' con chapa Noche o Día/Noche';
        },

        alCambiarEdificioModal() {
            this.modalEstructura.form.piso = ''; // Resetear piso si cambia el edificio
        },

        abrirModalEstructura(hab) {
            this.modalEstructura.hab = hab;
            // Buscar si ya tiene edificio_id o tratar de adivinar por nombre
            var edId = hab.edificio_id || '';
            if (!edId && hab.edificio) {
                var match = this.edificios.find(e => e.hotel_id == hab.hotel_id && e.nombre.toLowerCase() == hab.edificio.toLowerCase());
                if (match) edId = match.id;
            }
            this.modalEstructura.form.edificio_id = edId;
            this.modalEstructura.form.piso = hab.piso || '';
            this.modalEstructura.abierta = true;
            this.$nextTick(function () { lucide.createIcons(); });
        },

        cerrarModalEstructura() {
            this.modalEstructura.abierta = false;
            this.modalEstructura.hab = null;
        },

        async guardarEstructura() {
            if (this.modalEstructura.guardando || !this.modalEstructura.hab) return;
            this.modalEstructura.guardando = true;
            try {
                // Find selected building name
                var edId = this.modalEstructura.form.edificio_id || null;
                var edNombre = null;
                if (edId) {
                    var ed = this.edificios.find(e => e.id == edId);
                    if (ed) edNombre = ed.nombre;
                }

                var payload = {
                    edificio_id: edId,
                    edificio: edNombre,
                    piso: this.modalEstructura.form.piso ? parseInt(this.modalEstructura.form.piso, 10) : null
                };
                var r = await apiPut('/api/habitaciones/' + this.modalEstructura.hab.id + '/estructura', payload);
                if (r.ok) {
                    this.modalEstructura.hab.edificio_id = payload.edificio_id;
                    this.modalEstructura.hab.edificio = payload.edificio || null;
                    this.modalEstructura.hab.piso = payload.piso;
                    this.cerrarModalEstructura();
                } else {
                    alert((r.error && r.error.mensaje) || 'Error al guardar.');
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.modalEstructura.guardando = false;
            }
        },

        // ── Inspección pre-entrega (v7) ──
        // hab.revision_vigente = la última inspección de la pieza mientras no haya cambiado de estado
        // (la calcula el servidor); si la pieza cambia de estado, el botón vuelve a «Pre-entrega».
        abrirInspeccion(hab) {
            window.dispatchEvent(new CustomEvent('abrir-inspeccion-pre-entrega', {
                detail: { habitacion: { id: hab.id, numero: hab.numero, hotel_codigo: hab.hotel_codigo, revision_vigente: hab.revision_vigente || null } }
            }));
        },

        // La ventana guardó un SÍ o un NO: se pinta en la tarjeta sin recargar la lista.
        onInspeccionRegistrada(d) {
            if (!d || !d.revision) return;
            var hab = this.habitaciones.find(function (h) { return h.id === d.habitacion_id; });
            if (!hab) return;
            hab.revision_vigente = d.revision;
            if (d.revision.paso_a_sucia) hab.estado = 'sucia';
            this.$nextTick(function () { lucide.createIcons(); });
        },

        // «14:32» si fue hoy; «04/10 18:10» si es de otro día (sigue vigente porque la pieza no cambió de estado).
        cuandoInspeccion(r) {
            if (r.fecha_local === window.hoyServidor()) return r.hora_local;
            var p = String(r.fecha_local || '').split('-');
            return (p.length === 3 ? p[2] + '/' + p[1] : r.fecha_local) + ' ' + r.hora_local;
        },

        claseInspeccion(hab) {
            var r = hab.revision_vigente;
            if (!r) return 'border-blue-100 dark:border-blue-900 bg-blue-50 hover:bg-blue-100 dark:bg-blue-900/30 dark:hover:bg-blue-900/50 text-blue-700 dark:text-blue-200';
            if (r.resultado === 'si') return 'border-emerald-100 dark:border-emerald-900 bg-emerald-50 hover:bg-emerald-100 dark:bg-emerald-900/30 dark:hover:bg-emerald-900/50 text-emerald-800 dark:text-emerald-200';
            return 'border-red-100 dark:border-red-900 bg-red-50 hover:bg-red-100 dark:bg-red-900/30 dark:hover:bg-red-900/50 text-red-800 dark:text-red-200';
        },

        textoInspeccion(hab) {
            var r = hab.revision_vigente;
            if (!r) return 'Pre-entrega'; // v7.28: nombre corto en la tarjeta (la ventana sigue diciendo «Inspección pre-entrega»)
            if (r.resultado === 'si') return 'Aprobada · ' + this.cuandoInspeccion(r);
            var fecha = r.fecha_local === window.hoyServidor() ? '' : this.cuandoInspeccion(r).split(' ')[0] + ' · ';
            return 'No aprobada · ' + fecha + (r.motivo_nombre || '');
        },

        tituloInspeccion(hab) {
            var r = hab.revision_vigente;
            if (!r) return 'Revisar si la pieza está en condiciones para entregarse a un cliente';
            var quien = String(r.usuario_nombre || '').trim().split(/\s+/)[0] || '';
            var base = (r.resultado === 'si' ? 'Inspección pre-entrega aprobada' : 'Inspección pre-entrega no aprobada: ' + (r.motivo_nombre || ''))
                + ' · ' + this.cuandoInspeccion(r) + (quien ? ' · ' + quien : '');
            return r.comentario ? base + ' — ' + r.comentario : base;
        },

        // ── Re-limpiar (v7): la supervisora manda a re-limpiar una pieza aprobada que Recepción no aprobó ──
        tieneNoVigente(hab) {
            return !!hab.revision_vigente && hab.revision_vigente.resultado === 'no';
        },

        puedeRelimpiarPieza(hab) {
            return this.puedeRelimpiar && !!hab.revision_vigente && !!hab.revision_vigente.relimpiable;
        },

        abrirRelimpiar(hab) {
            window.dispatchEvent(new CustomEvent('abrir-relimpiar-entrega', {
                detail: { revision: hab.revision_vigente, habitacion: { id: hab.id, numero: hab.numero, hotel_codigo: hab.hotel_codigo } }
            }));
        },

        // «No aprobada · Baño sucio · Re-limpiar»; ya asignada con el botón: «Re-limpieza: Ana»; con el
        // interruptor, de vuelta en la cola de quien la limpió: «… · En cola de Ana».
        textoRelimpiar(hab) {
            var r = hab.revision_vigente;
            var primer = function (n) { return String(n || '').trim().split(/\s+/)[0] || ''; };
            if (r.relimpieza_trabajador) return 'Re-limpieza: ' + primer(r.relimpieza_trabajador);
            var base = 'No aprobada · ' + (r.motivo_nombre || '');
            if (hab.estado === 'sucia' && hab.asignado_a_nombre) return base + ' · En cola de ' + primer(hab.asignado_a_nombre);
            return base + ' · Re-limpiar';
        },

        // La ventana asignó la re-limpieza: se recarga la lista (estado, asignada y franja salen del servidor).
        onRelimpiezaPedida(d) {
            if (!d || !d.habitacion_id) return;
            this.cargar();
        },

        // ─── Chapa Día / Noche / Día-Noche (v7.23; antes el botón «N» de nochero). Ver docs/nocheros.md ───

        // La chapa vigente de la tarjeta: 'dia' (sin marca), 'noche' o 'dia_noche'.
        chapaDe(hab) {
            if (!hab || !hab.es_nochero) return 'dia';
            return hab.chapa || hab.nochero_modo || 'dia_noche';
        },

        textoChapa(chapa) {
            return chapa === 'noche' ? 'Noche' : (chapa === 'dia_noche' ? 'Día/Noche' : 'Día');
        },

        claseChapa(chapa) {
            if (chapa === 'noche') return 'bg-indigo-600 border-indigo-700 text-white';
            if (chapa === 'dia_noche') return 'bg-amber-400 border-amber-500 text-amber-950';
            // Día: celeste (se ve siempre, no parece desactivada).
            return 'bg-sky-100 border-sky-300 text-sky-800 dark:bg-sky-900/40 dark:border-sky-700 dark:text-sky-200';
        },

        tituloChapa(hab) {
            var chapa = this.chapaDe(hab);
            if (chapa === 'dia') return this.puedeMarcarNochero ? 'Día: un aseo en la mañana. Toca para marcar Noche o Día/Noche.' : 'Día: un aseo en la mañana';
            var hasta = hab.nochero_hasta ? ' hasta el ' + hab.nochero_hasta.split('-').reverse().join('/') : '';
            return this.textoChapa(chapa) + hasta + (this.puedeMarcarNochero ? '. Toca para cambiarla.' : '');
        },

        // Abre la ventana con la chapa actual. Antes, tocar una «N» puesta la quitaba de un toque; ahora
        // quitarla es elegir «Día» y guardar.
        abrirNochero(hab) {
            var chapa = this.chapaDe(hab);
            this.modalNochero.hab = hab;
            this.modalNochero.form.modo = chapa;
            var hoy = this.fechaMinimaNochero;
            this.modalNochero.form.hasta = (chapa !== 'dia' && hab.nochero_hasta && hab.nochero_hasta >= hoy) ? hab.nochero_hasta : hoy;
            this.modalNochero.abierta = true;
            this.$nextTick(function () { lucide.createIcons(); });
        },

        elegirModoChapa(valor) {
            this.modalNochero.form.modo = valor;
            if (valor !== 'dia' && !this.modalNochero.form.hasta) {
                this.modalNochero.form.hasta = this.fechaMinimaNochero;
            }
        },

        cerrarModalNochero() {
            this.modalNochero.abierta = false;
            this.modalNochero.hab = null;
        },

        async guardarNochero() {
            var hab = this.modalNochero.hab;
            if (this.modalNochero.guardando || !hab) return;
            var modo = this.modalNochero.form.modo;

            // Día: quitar la marca (si no tenía, no hay nada que hacer).
            if (modo === 'dia') {
                if (!hab.es_nochero) {
                    this.cerrarModalNochero();
                    return;
                }
                this.modalNochero.guardando = true;
                try {
                    if (await this.quitarNochero(hab)) this.cerrarModalNochero();
                } finally {
                    this.modalNochero.guardando = false;
                }
                return;
            }

            var hasta = this.modalNochero.form.hasta;
            if (!hasta) {
                alert('Elige hasta qué día vale la chapa.');
                return;
            }
            this.modalNochero.guardando = true;
            try {
                var r = await apiPut('/api/habitaciones/' + hab.id + '/nochero', { hasta: hasta, modo: modo });
                if (r.ok) {
                    hab.es_nochero = true;
                    hab.nochero_hasta = hasta;
                    hab.nochero_modo = modo;
                    hab.chapa = modo;
                    // Día/Noche después de la hora de la tarde: una pieza aprobada pasa a sucia al marcarla (v6.17).
                    if (r.data && r.data.habitacion && r.data.habitacion.estado) {
                        hab.estado = r.data.habitacion.estado;
                    }
                    this.cerrarModalNochero();
                } else {
                    alert((r.error && r.error.mensaje) || 'No pudimos guardar la chapa de la habitación.');
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.modalNochero.guardando = false;
            }
        },

        // Vuelve la pieza a Día. Devuelve true si se pudo.
        async quitarNochero(hab) {
            try {
                var r = await apiFetch('/api/habitaciones/' + hab.id + '/nochero', { method: 'DELETE' });
                if (r && r.ok) {
                    hab.es_nochero = false;
                    hab.nochero_hasta = null;
                    hab.nochero_modo = 'dia_noche';
                    hab.chapa = 'dia';
                    return true;
                }
                alert((r && r.error && r.error.mensaje) || 'No pudimos quitar la chapa.');
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            }
            return false;
        },

        // Quita nochero de todas las que se ven ahora mismo (respeta los filtros).
        // Reusa el mismo endpoint DELETE que "N" ya usa uno por uno (Promise.allSettled: si
        // alguna falla, las demás igual se procesan) — cada quite queda igual auditado
        // individualmente en Logger::audit, no se pierde trazabilidad por hacerlo en lote.
        async quitarTodosNocheros() {
            var lista = this.nocherosActivosFiltrados;
            if (lista.length === 0 || this.quitandoTodosNocheros) return;
            if (!confirm('¿Volver a Día las ' + lista.length + ' habitaciones con chapa Noche o Día/Noche (las que ves con los filtros actuales)?')) return;

            this.quitandoTodosNocheros = true;
            try {
                var resultados = await Promise.allSettled(lista.map(function (h) {
                    return apiFetch('/api/habitaciones/' + h.id + '/nochero', { method: 'DELETE' });
                }));
                var fallidas = resultados.filter(function (r) {
                    return r.status !== 'fulfilled' || !r.value || !r.value.ok;
                }).length;
                await this.cargar();
                if (fallidas > 0) {
                    alert('Se quitó la marca de ' + (lista.length - fallidas) + ' de ' + lista.length + ' habitaciones. ' + fallidas + ' no se pudieron actualizar — intenta de nuevo.');
                }
            } finally {
                this.quitandoTodosNocheros = false;
            }
        },

        // --- Menú contextual: marcar limpia/sucia/sin aseo a mano ---
        // Los conjuntos de estados de abajo espejan EXACTAMENTE los guards del backend
        // (HabitacionesController::marcarLimpiaManual / marcarSuciaManual / marcarSinAseoCliente):
        // es solo para no ofrecer en la UI una acción que el servidor va a rechazar con 409;
        // la autoridad real sigue siendo el backend.
        abrirMenuEstado(hab) {
            this.modalAccionesEstado.hab = hab;
            this.modalAccionesEstado.abierta = true;
            // v7.28: los íconos del menú (x-if) no se dibujaban: lucide solo recorre lo que ya está en la página.
            this.$nextTick(function () { lucide.createIcons(); });
        },

        cerrarMenuEstado() {
            this.modalAccionesEstado.abierta = false;
            this.modalAccionesEstado.hab = null;
            this.formMensaje.abierto = false;
            this.formMensaje.elegidas = [];
            this.formToallas.abierto = false;
        },

        // --- v7.28 «Sábanas» de la pieza ---
        // Opciones de la ventana: la del hotel + las activas del catálogo (+ la que la pieza ya tiene, aunque se haya
        // desactivado, para poder correrle la fecha).
        get opcionesSabanasPieza() {
            var hab = this.modalSabanas.hab;
            if (!hab) return [];
            var n = parseInt(hab.sabanas_cada_n_dias, 10) || 4;
            var lista = [{ clave: 'hotel', id: null, titulo: 'La del hotel', texto: 'Cada ' + n + ' días desde la llegada del huésped.' }];
            var ids = [];
            this.opcionesSabanas.forEach(function (o) {
                ids.push(o.id);
                lista.push({ clave: 'o' + o.id, id: o.id, titulo: o.nombre, texto: 'Desde la llegada o desde el último cambio manual.' });
            });
            var actual = hab.sabanas_opcion;
            if (actual && ids.indexOf(actual.id) === -1) {
                lista.push({ clave: 'o' + actual.id, id: actual.id, titulo: 'Cada ' + actual.cada_n_dias + ' días', texto: 'Opción desactivada en Ajustes: vale hasta su fecha.' });
            }
            return lista;
        },
        get cambioOpcionSabanas() {
            var hab = this.modalSabanas.hab;
            if (!hab) return false;
            var actual = hab.sabanas_opcion;
            var f = this.modalSabanas.form;
            if (f.opcion === null) return actual !== null && actual !== undefined;
            return !actual || actual.id !== f.opcion || actual.hasta !== f.hasta;
        },
        async abrirSabanas(hab) {
            this.cerrarMenuEstado();
            var actual = hab.sabanas_opcion || null;
            this.modalSabanas.hab = hab;
            this.modalSabanas.form.opcion = actual ? actual.id : null;
            this.modalSabanas.form.hasta = actual ? actual.hasta : '';
            this.modalSabanas.error = '';
            this.modalSabanas.errorManual = '';
            this.modalSabanas.abierta = true;
            this.$nextTick(function () { lucide.createIcons(); });
            this.modalSabanas.cargando = true;
            try {
                var r = await apiFetch('/api/sabanas/opciones');
                if (r && r.ok) {
                    this.opcionesSabanas = r.data.opciones;
                } else {
                    this.modalSabanas.error = (r && r.error && r.error.mensaje) || 'No pudimos cargar las opciones.';
                }
            } catch (e) {
                this.modalSabanas.error = 'No pudimos conectar con el servidor.';
            } finally {
                this.modalSabanas.cargando = false;
            }
        },
        cerrarSabanas() {
            this.modalSabanas.abierta = false;
            this.modalSabanas.hab = null;
        },
        elegirOpcionSabanas(id) {
            this.modalSabanas.form.opcion = id;
            this.modalSabanas.error = '';
            if (id !== null && !this.modalSabanas.form.hasta) this.fijarVigenciaSabanas(7);
        },
        // Hoy + N días con la fecha de Chile, igual que fijarVigenciaNochero.
        fijarVigenciaSabanas(dias) {
            var partes = window.hoyServidor().split('-').map(Number);
            var d = new Date(partes[0], partes[1] - 1, partes[2]);
            d.setDate(d.getDate() + dias);
            var pad = function (n) { return String(n).padStart(2, '0'); };
            this.modalSabanas.form.hasta = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
        },
        formatearFechaCorta(iso) {
            if (!iso) return '';
            var p = String(iso).slice(0, 10).split('-');
            return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : iso;
        },
        // Copia en la tarjeta lo que devolvió el servidor (la chapa «Sábanas hoy» incluida).
        aplicarEstadoSabanas(hab, d) {
            hab.toca_sabanas = !!d.toca_sabanas;
            hab.sabanas_manual_pendiente = !!d.sabanas_manual_pendiente;
            hab.sabanas_manual_el = d.sabanas_manual_el;
            hab.sabanas_opcion = d.sabanas_opcion;
            hab.sabanas_cada_n_dias = d.sabanas_cada_n_dias;
        },
        async guardarOpcionSabanas() {
            var m = this.modalSabanas;
            var hab = m.hab;
            if (!hab || m.guardando) return;
            if (m.form.opcion !== null && !m.form.hasta) { m.error = 'Elige hasta qué día vale esta opción.'; return; }
            m.guardando = true;
            m.error = '';
            try {
                var r = await apiPut('/api/habitaciones/' + hab.id + '/sabanas', { opcion_id: m.form.opcion, hasta: m.form.opcion === null ? null : m.form.hasta });
                if (r && r.ok) {
                    this.aplicarEstadoSabanas(hab, r.data);
                    var texto = r.data.sabanas_opcion
                        ? 'cada ' + r.data.sabanas_opcion.cada_n_dias + ' días hasta el ' + this.formatearFechaCorta(r.data.sabanas_opcion.hasta)
                        : 'la del hotel';
                    this.cerrarSabanas();
                    this.mostrarAviso('Habitación ' + hab.numero + ': sábanas ' + texto + ' ✓');
                } else {
                    m.error = (r && r.error && r.error.mensaje) || 'No pudimos guardar, intenta de nuevo en un momento.';
                }
            } catch (e) {
                m.error = 'No pudimos conectar con el servidor.';
            } finally {
                m.guardando = false;
            }
        },
        async agregarSabanasManual() {
            var m = this.modalSabanas;
            var hab = m.hab;
            if (!hab || m.guardandoManual) return;
            m.guardandoManual = true;
            m.errorManual = '';
            try {
                var r = await apiPost('/api/habitaciones/' + hab.id + '/sabanas/manual', {});
                if (r && r.ok) {
                    this.aplicarEstadoSabanas(hab, r.data);
                    this.cerrarSabanas();
                    this.mostrarAviso(r.data.sumado_a_limpieza
                        ? 'Habitación ' + hab.numero + ': se sumó a la limpieza de ' + r.data.avisado_a + ' y le avisamos ✓'
                        : 'Habitación ' + hab.numero + ': cambio de sábanas para la próxima limpieza ✓');
                } else {
                    m.errorManual = (r && r.error && r.error.mensaje) || 'No pudimos guardar, intenta de nuevo en un momento.';
                }
            } catch (e) {
                m.errorManual = 'No pudimos conectar con el servidor.';
            } finally {
                m.guardandoManual = false;
            }
        },
        async quitarSabanasManual() {
            var m = this.modalSabanas;
            var hab = m.hab;
            if (!hab || m.guardandoManual) return;
            m.guardandoManual = true;
            m.errorManual = '';
            try {
                var r = await apiFetch('/api/habitaciones/' + hab.id + '/sabanas/manual', { method: 'DELETE' });
                if (r && r.ok) {
                    this.aplicarEstadoSabanas(hab, r.data);
                    this.cerrarSabanas();
                    this.mostrarAviso('Habitación ' + hab.numero + ': se quitó el cambio de sábanas');
                } else {
                    m.errorManual = (r && r.error && r.error.mensaje) || 'No pudimos quitarlo, intenta de nuevo en un momento.';
                }
            } catch (e) {
                m.errorManual = 'No pudimos conectar con el servidor.';
            } finally {
                m.guardandoManual = false;
            }
        },

        // v7.28 «Toallas adicionales».
        abrirFormToallas() {
            this.formToallas.abierto = true;
            this.formToallas.cantidad = 1;
            this.formToallas.error = '';
            this.formToallas.clave = null;
            this.formToallas.claveCantidad = null;
            this.formMensaje.abierto = false;
        },

        // Aviso corto de confirmación abajo de la pantalla (mismo estilo que el de la inspección pre-entrega).
        mostrarAviso(mensaje, ms) {
            var self = this;
            this.aviso = mensaje;
            clearTimeout(this.avisoTimer);
            this.avisoTimer = setTimeout(function () { self.aviso = ''; }, ms || 2500);
        },

        cambiarCantidadToallas(delta) {
            this.formToallas.cantidad = Math.max(1, Math.min(50, this.formToallas.cantidad + delta));
        },

        async registrarToallasAdicionales() {
            var hab = this.modalAccionesEstado.hab;
            var f = this.formToallas;
            if (!hab || f.enviando) return;
            // Misma cantidad = misma clave (un reintento no duplica); otra cantidad = registro nuevo.
            if (f.clave === null || f.claveCantidad !== f.cantidad) {
                var pendiente = this.toallasPendientes[hab.id];
                f.clave = (pendiente && pendiente.cantidad === f.cantidad && Date.now() - pendiente.t < 10 * 60 * 1000)
                    ? pendiente.clave
                    : ((window.crypto && typeof window.crypto.randomUUID === 'function')
                        ? window.crypto.randomUUID()
                        : Date.now().toString(36) + '-' + Math.random().toString(36).slice(2));
                f.claveCantidad = f.cantidad;
            }
            f.enviando = true;
            f.error = '';
            try {
                var r = await apiPost('/api/habitaciones/' + hab.id + '/toallas-adicionales', {
                    cantidad: f.cantidad,
                    idempotency_key: f.clave
                });
                if (r && r.ok) {
                    delete this.toallasPendientes[hab.id];
                    var n = r.data.registro.cantidad;
                    // v7.30: la toalla de la tarjeta queda al día sin recargar.
                    if (r.data.toallas_adicionales !== null && r.data.toallas_adicionales !== undefined) {
                        hab.toallas_adicionales = r.data.toallas_adicionales;
                    }
                    this.cerrarMenuEstado();
                    // v7.28.1: «repetida» = el envío sin respuesta de antes sí había llegado. Se dice, por si en
                    // realidad eran otras toallas: el próximo «Registrar» va con clave nueva.
                    this.mostrarAviso(r.data.repetida
                        ? 'Habitación ' + hab.numero + ': ' + (n === 1 ? 'esa toalla ya estaba registrada' : 'esas ' + n + ' toallas ya estaban registradas') + ' (no se duplicó). Si entregaste otras, vuelve a registrarlas.'
                        : 'Habitación ' + hab.numero + ': ' + n + (n === 1 ? ' toalla adicional' : ' toallas adicionales') + ' ✓',
                        r.data.repetida ? 6000 : 2500);
                } else {
                    f.error = (r && r.error && r.error.mensaje) || 'No pudimos guardar las toallas, intenta de nuevo en un momento.';
                }
            } catch (e) {
                this.toallasPendientes[hab.id] = { cantidad: f.cantidad, clave: f.clave, t: Date.now() };
                f.error = 'No pudimos confirmar si se guardó. Revisa la señal y vuelve a tocar Registrar: si ya había llegado, no se duplica.';
            } finally {
                f.enviando = false;
            }
        },

        abrirFormMensaje() {
            if (!this.modalAccionesEstado.hab.asignado_a_nombre) return;
            this.formMensaje.abierto = true;
            this.formMensaje.elegidas = [];
            if (this.mensajesNota.length === 0) this.cargarMensajesNota();
        },

        async cargarMensajesNota() {
            this.cargandoMensajes = true;
            this.errorMensajes = '';
            try {
                var r = await apiFetch('/api/listas/nota_recepcion');
                if (r && r.ok) {
                    this.mensajesNota = r.data.opciones || [];
                } else {
                    this.errorMensajes = (r && r.error && r.error.mensaje) || 'No pudimos cargar los mensajes.';
                }
            } catch (e) {
                this.errorMensajes = 'No pudimos cargar los mensajes, revisa tu conexión.';
            } finally {
                this.cargandoMensajes = false;
            }
        },

        alternarMensaje(id) {
            var i = this.formMensaje.elegidas.indexOf(id);
            if (i === -1) this.formMensaje.elegidas.push(id);
            else this.formMensaje.elegidas.splice(i, 1);
        },

        // Reusa el mismo endpoint que la nota de Recepción del detalle de la habitación
        // (HabitacionService::agregarNota): se pega a la ficha hasta que la mucama termine
        // la limpieza, y manda push a quien esté asignado hoy. Desde la v7.4 el mensaje se arma con
        // las opciones elegidas de la lista «nota_recepcion».
        async enviarMensajeMucama() {
            var hab = this.modalAccionesEstado.hab;
            if (this.formMensaje.elegidas.length === 0 || !hab || this.formMensaje.enviando) return;
            this.formMensaje.enviando = true;
            try {
                var r = await apiPost('/api/habitaciones/' + hab.id + '/nota', { opcion_ids: this.formMensaje.elegidas.slice() });
                if (r && r.ok) {
                    hab.nota_recepcion = r.data.habitacion.nota_recepcion;
                    this.cerrarMenuEstado();
                } else {
                    alert((r && r.error && r.error.mensaje) || 'No pudimos enviar el mensaje.');
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.formMensaje.enviando = false;
            }
        },

        // v7.28: además del estado, el permiso: Recepción veía estos tres botones y el servidor le respondía 403.
        puedeMarcarLimpia(hab) {
            return this.puedeGestionarEstado && !!hab && ['sucia', 'en_progreso', 'rechazada'].indexOf(hab.estado) !== -1;
        },

        puedeMarcarSucia(hab) {
            return this.puedeGestionarEstado && !!hab && ['en_progreso', 'aprobada', 'aprobada_con_observacion', 'aprobada_automatica', 'rechazada'].indexOf(hab.estado) !== -1;
        },

        puedeSinAseoCliente(hab) {
            return this.puedeGestionarEstado && !!hab && ['sucia', 'en_progreso', 'rechazada'].indexOf(hab.estado) !== -1;
        },

        // v7.28 «Pieza desocupada»: marca o quita. Solo cambia el color del número; no toca el estado ni Cloudbeds.
        async alternarDesocupada(hab) {
            if (!hab || this.desocupadaEnCurso) return;
            this.desocupadaEnCurso = true;
            try {
                var ruta = '/api/habitaciones/' + hab.id + '/desocupada';
                var r = hab.desocupada ? await apiFetch(ruta, { method: 'DELETE' }) : await apiPost(ruta, {});
                if (r && r.ok) {
                    hab.desocupada = !!r.data.desocupada;
                    hab.desocupada_hora = r.data.desocupada_hora;
                    this.cerrarMenuEstado();
                } else {
                    alert((r && r.error && r.error.mensaje) || 'No pudimos guardar el aviso, intenta de nuevo en un momento.');
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.desocupadaEnCurso = false;
            }
        },

        marcarLimpia(hab) {
            if (!confirm('¿Marcar la habitación ' + hab.numero + ' como limpia? Quedará pendiente de inspección.')) {
                return;
            }
            this.ejecutarAccionEstado(hab, '/marcar-limpia', 'No pudimos marcar la habitación como limpia.');
        },

        marcarSucia(hab) {
            if (!confirm('¿Marcar la habitación ' + hab.numero + ' como sucia?')) {
                return;
            }
            this.ejecutarAccionEstado(hab, '/marcar-sucia', 'No pudimos marcar la habitación como sucia.');
        },

        sinAseoCliente(hab) {
            if (!confirm('¿Registrar que el cliente no desea aseo en la habitación ' + hab.numero + '? Quedará aprobada sin limpiar, y no se le asignan créditos a nadie.')) {
                return;
            }
            this.ejecutarAccionEstado(hab, '/sin-aseo-cliente', 'No pudimos registrar "sin aseo".');
        },

        async ejecutarAccionEstado(hab, ruta, mensajeError) {
            this.cerrarMenuEstado();
            if (this.accionEstadoEnCurso) return;
            this.accionEstadoEnCurso = true;
            try {
                var r = await apiPost('/api/habitaciones/' + hab.id + ruta, {});
                if (r.ok) {
                    hab.estado = r.data.habitacion.estado;
                } else {
                    alert((r.error && r.error.mensaje) || mensajeError);
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.accionEstadoEnCurso = false;
            }
        },

        hotelesOpciones: [
            { codigo: 'ambos', etiqueta: 'Ambos' },
            { codigo: '1_sur', etiqueta: 'Atankalama' },
            { codigo: 'inn', etiqueta: 'Atan INN' }
        ],

        estadosOpciones: [
            { valor: '', etiqueta: 'Todos' },
            { valor: 'sucia', etiqueta: 'Sucias' },
            { valor: 'en_progreso', etiqueta: 'En progreso' },
            { valor: 'completada_pendiente_auditoria', etiqueta: 'Por inspeccionar' },
            { valor: 'aprobada', etiqueta: 'Aprobadas' },
            { valor: 'rechazada', etiqueta: 'Rechazadas' }
        ],

        async cargar() {
            this.cargando = true;
            this.error = null;
            try {
                var url;
                if (this.puedeVerTodas) {
                    var params = [];
                    if (this.hotel && this.hotel !== 'ambos') params.push('hotel=' + encodeURIComponent(this.hotel));
                    if (this.estado) params.push('estado=' + encodeURIComponent(this.estado));
                    url = '/api/habitaciones' + (params.length ? '?' + params.join('&') : '');
                } else {
                    // vista=completa: este listado muestra TODAS mis asignaciones de hoy
                    // (todos los estados), a diferencia de home (solo la actual). El orden
                    // real para iniciar limpieza lo sigue exigiendo el backend en /iniciar.
                    url = '/api/usuarios/' + this.usuarioId + '/cola?vista=completa';
                }

                // Load edificios and habitaciones in parallel
                var [rHab, rEd] = await Promise.all([
                    apiFetch(url),
                    this.puedeVerTodas ? apiFetch('/api/edificios') : Promise.resolve({ ok: true, data: { edificios: [] } })
                ]);

                if (rEd && rEd.ok) {
                    this.edificios = rEd.data.edificios;
                }

                if (rHab && rHab.ok) {
                    if (this.puedeVerTodas) {
                        this.habitaciones = rHab.data.habitaciones;
                    } else {
                        var cola = rHab.data.cola || [];
                        this.habitaciones = cola.map(function (a) {
                            return {
                                // v7.26: una misma persona puede tener las dos tarjetas de una Día/Noche (doble
                                // turno): la clave de la lista es la tarjeta, no la pieza.
                                clave: 'a' + a.id,
                                id: a.habitacion_id,
                                numero: a.numero,
                                edificio_id: a.edificio_id,
                                edificio: a.edificio,
                                piso: a.piso,
                                estado: a.estado,
                                hotel_codigo: a.hotel_codigo,
                                tipo_nombre: a.tipo_nombre,
                                // v7.28: código de camas (círculo rosado), también para quien limpia
                                cloudbeds_room_name: a.cloudbeds_room_name,
                                // v7.28: «Pieza desocupada» (número rojo)
                                desocupada: !!a.desocupada,
                                desocupada_hora: a.desocupada_hora,
                                toallas_adicionales: a.toallas_adicionales, // v7.30
                                chapa: a.chapa, // v7.30.1: Día / Noche / Día-Noche, solo para verla
                                cb_frontdesk_status: a.cb_frontdesk_status,
                                toca_sabanas: a.toca_sabanas,
                                // v7.28: lo que usa la ventana «Sábanas» (un rol podría gestionarlas sin ver todas las piezas).
                                sabanas_opcion: a.sabanas_opcion || null,
                                sabanas_manual_pendiente: !!a.sabanas_manual_pendiente,
                                sabanas_manual_el: a.sabanas_manual_el || null,
                                sabanas_cada_n_dias: a.sabanas_cada_n_dias
                            };
                        });
                    }
                } else {
                    this.error = (rHab && rHab.error && rHab.error.mensaje) || 'Error al cargar.';
                }
            } catch (e) {
                this.error = 'No pudimos conectar con el servidor.';
            } finally {
                this.cargando = false;
                this.$nextTick(function () { lucide.createIcons(); });
            }
        },

        // Trae desde Cloudbeds el estado (sucia/limpia + ocupación) de todas las
        // habitaciones y recarga el listado. Requiere cloudbeds.forzar_sincronizacion
        // (el botón ya viene oculto sin el permiso; el endpoint también lo exige).
        async sincronizarAhora() {
            if (this.sincronizando) return;
            this.sincronizando = true;
            try {
                var r = await apiPost('/api/cloudbeds/sync', {});
                if (r.ok) {
                    var sync = r.data.sync || {};
                    if (sync.resultado === 'error') {
                        alert('La sincronización con Cloudbeds falló. Revisa Ajustes → Cloudbeds.');
                    } else {
                        var n = sync.habitaciones_sincronizadas || 0;
                        alert(n > 0 ? 'Sincronizado: ' + n + ' habitación(es) actualizadas.' : 'Sincronizado. Sin cambios de estado.');
                    }
                    await this.cargar();
                } else {
                    alert((r.error && r.error.mensaje) || 'No se pudo sincronizar con Cloudbeds.');
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.sincronizando = false;
            }
        },

        setHotel(codigo) {
            this.hotel = codigo;
            localStorage.setItem('habitaciones_hotel', codigo);
            // El listado se recarga completo: el edificio/piso elegido puede no
            // existir en el hotel nuevo, así que se limpia el filtro.
            this.setEdificio('');
            this.cargar();
        },

        setEdificio(id) {
            this.edificioFiltro = id;
            localStorage.setItem('habitaciones_edificio', id === '' ? '' : String(id));
            this.setPiso('');
        },

        setPiso(piso) {
            this.pisoFiltro = piso;
            localStorage.setItem('habitaciones_piso', piso === '' ? '' : String(piso));
        },

        setEstado(valor) {
            this.estado = valor;
            localStorage.setItem('habitaciones_estado', valor);
            this.cargar();
        },

        hotelCorto(codigo) {
            if (codigo === '1_sur') return 'Atankalama';
            if (codigo === 'inn') return 'Atan INN';
            return codigo || '';
        },

        // Borde izquierdo por hotel (la ficha va con fondo blanco y la franja de
        // estado al pie, ver claseBannerEstado): clase semántica .hotel-border-*
        // de custom.css. Los colores son editables en Ajustes → Colores.
        colorHotelBorde(codigo) {
            if (codigo === '1_sur' || codigo === 'inn') return 'hotel-border-' + codigo;
            return 'border-l-gray-200 dark:border-l-gray-700';
        },

        // Franja de estado al pie de la ficha: clase semántica .banner-estado-*
        // de custom.css, relleno sólido con el color exacto de Ajustes → Colores.
        claseBannerEstado(estado) {
            // v7.26: la tarjeta de noche que todavía no se empieza.
            if (estado === 'programada') return 'bg-indigo-500 dark:bg-indigo-700';
            var validos = ['sucia', 'en_progreso', 'completada_pendiente_auditoria', 'aprobada', 'aprobada_con_observacion', 'aprobada_automatica', 'rechazada'];
            return validos.indexOf(estado) !== -1 ? 'banner-estado-' + estado : 'bg-gray-400 dark:bg-gray-600';
        },

        // Color del texto de la etiqueta del hotel, a juego con el acento de la tarjeta.
        etiquetaHotel(codigo) {
            if (codigo === '1_sur' || codigo === 'inn') return 'hotel-chip-' + codigo;
            return 'text-gray-500 dark:text-gray-400';
        },

        estadoAuditado(estado) {
            return estado === 'aprobada' || estado === 'aprobada_con_observacion' || estado === 'aprobada_automatica' || estado === 'rechazada';
        },

        // Texto de la franja de estado (y de cualquier otro lugar que necesite el
        // nombre amigable del estado). 'aprobada_con_observacion' se muestra como
        // "Aprobada" a secas al trabajador (sin habitaciones.ver_todas): no debe
        // distinguirla de una aprobada normal. Solo supervisora/auditor ven "c/obs.".
        // Ver CLAUDE.md y docs/auditoria.md.
        textoEstado(estado) {
            var textos = {
                'sucia': 'Pendiente',
                'en_progreso': 'En progreso',
                'completada_pendiente_auditoria': 'Por inspeccionar',
                'aprobada': 'Aprobada',
                'aprobada_con_observacion': this.puedeVerTodas ? 'Aprobada c/obs.' : 'Aprobada',
                'aprobada_automatica': this.puedeVerTodas ? 'Aprobada auto.' : 'Aprobada',
                'rechazada': 'Rechazada',
                // v7.26 (dos tarjetas por pieza Día/Noche): la de noche que todavía no se empieza, y la de la
                // mañana que nadie alcanzó y tomó la noche.
                'programada': 'Noche · más tarde',
                'no_limpiada': 'Pasó a la noche'
            };
            return textos[estado] || estado;
        },

        // Badges de ocupación y código de Cloudbeds: versión compartida en app.js.
        badgeOcupacion(fs) {
            return htmlBadgeOcupacion(fs);
        },

        // v7.8: «En mantención · hasta 18/10», «Cerrada», «Bloqueada en Cloudbeds».
        textoBloqueo(hab) {
            var nombres = { mantencion: 'En mantención', cerrada: 'Cerrada', bloqueada: 'Bloqueada en Cloudbeds' };
            var texto = nombres[hab.cb_bloqueo_tipo] || nombres.bloqueada;
            var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(hab.cb_bloqueo_hasta || '');
            return m ? texto + ' · hasta ' + m[3] + '/' + m[2] : texto;
        },

        badgeCodigoRoomName(nombreCompleto) {
            return htmlBadgeCodigoRoomName(nombreCompleto);
        }
    };
}
</script>
