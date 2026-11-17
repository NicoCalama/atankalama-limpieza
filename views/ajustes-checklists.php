<?php
/**
 * Ajustes → Checklists. Editor de los templates de checklist por TIPO de habitación,
 * con peso de créditos por ítem. Ver docs/checklist.md §2.3 y docs/creditos-rework.md.
 *
 * Endpoints:
 *  - GET /api/checklists/templates                  { templates: [{id, version, tipo_nombre, nombre, items_count, creditos_total}] }
 *  - GET /api/checklists/templates/{id}/items       { items: [{id, orden, descripcion, obligatorio, creditos, es_cambio_sabanas}] }
 *  - GET /api/checklists/templates/{id}/historial   { versiones: [{id, version, activo, created_at, creado_por_nombre, items_count, creditos_total}] }
 *  - PUT /api/checklists/templates/{id}             { nombre?, items: [{id?, descripcion, obligatorio, creditos, es_cambio_sabanas?}] }
 *
 * Versionado copy-on-write (plan.md §8.6): guardar NO edita la versión abierta, crea la siguiente.
 * Por eso el PUT devuelve un template_id NUEVO y la lista se recarga después de guardar. Las
 * versiones anteriores quedan de solo lectura en el historial: son las que leen los reportes de
 * meses ya cerrados, y tocarlas reescribiría el pasado.
 *
 * Los templates de espacio (áreas comunes) NO aparecen acá: se editan desde /espacios.
 * El editor de checklists requiere checklists.editar (lo exige el endpoint PUT).
 *
 * Desde la v7.3 la página se llama «Checklists y listas» y tiene dos pestañas: «Checklists» (este editor) y
 * «Listas» (views/ajustes/listas-opciones.php: las listas de selección de rechazar, saltar, reasignar y el NO
 * de Recepción; pedido de gerencia del 10/10/2026, sin cuadros de texto). Cada pestaña se ve con su permiso
 * (checklists.editar / listas.editar); con uno solo no hay barra de pestañas. La pestaña va en la URL
 * (#listas), así el enlace de Ajustes → Inspección pre-entrega abre directo en Listas.
 *
 * v7.27: pestaña «Tareas» con el catálogo de áreas beta (docs/areas-comunes.md §9). tareas.ver la muestra de solo
 * lectura; tareas.editar permite cambiar nombre y valor por m². GET /api/tareas/catalogo · PUT /api/tareas/{id}
 *
 * v7.28: pestaña «Sábanas» con las opciones «Cada N días» que se eligen por pieza (menú ⋮ de la tarjeta → Sábanas).
 * Permiso propio sabanas.editar_opciones (Admin y Supervisora). GET /api/sabanas/opciones?todas=1 · POST · PUT /{id} {activo}
 *
 * Variable requerida: $usuario (Atankalama\Limpieza\Models\Usuario)
 */
$puedeChecklists = $usuario->tienePermiso('checklists.editar');
$puedeListas = $usuario->tienePermiso('listas.editar');
$puedeEditarTareas = $usuario->tienePermiso('tareas.editar');
$puedeTareas = $puedeEditarTareas || $usuario->tienePermiso('tareas.ver');
// v7.28: pestaña «Sábanas», con su propio permiso (la Supervisora la tiene sin poder editar checklists).
$puedeSabanas = $usuario->tienePermiso('sabanas.editar_opciones');
// El componente de la pestaña Listas se carga afuera del <template x-if>: un <script> insertado por x-if no corre.
$listasJsV = @filemtime(__DIR__ . '/recursos/ajustes/listas-opciones.js') ?: '1';
?>
<script src="<?= u('/views/recursos/ajustes/listas-opciones.js') ?>?v=<?= $listasJsV ?>"></script>

<div x-data="ajustesChecklistsPestanas(<?= $puedeChecklists ? 'true' : 'false' ?>, <?= $puedeListas ? 'true' : 'false' ?>, <?= $puedeTareas ? 'true' : 'false' ?>, <?= $puedeSabanas ? 'true' : 'false' ?>)"
     x-init="iniciar()" @hashchange.window="leerUrl()">

    <!-- Header -->
    <header class="sticky top-0 z-40 bg-white dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700 px-4 pt-3"
            :class="ambas ? '' : 'pb-3'">
        <div class="flex items-center gap-3 max-w-5xl mx-auto">
            <a href="<?= u('/ajustes') ?>" aria-label="Volver"
               class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700">
                <i data-lucide="arrow-left" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
            </a>
            <div class="min-w-0 flex-1">
                <h1 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Checklists y listas</h1>
                <p class="text-xs text-gray-500 dark:text-gray-400"
                   x-text="pestana === 'listas' ? 'Opciones para elegir en vez de escribir' : (pestana === 'tareas' ? 'Nombre y valor de las tareas de áreas comunes' : (pestana === 'sabanas' ? 'Cada cuánto se cambian las sábanas, por pieza' : 'Ítems y créditos por tipo de habitación'))"></p>
            </div>
            <?php include __DIR__ . '/componentes/boton-tema.php'; ?>
        </div>
        <!-- Pestañas (subrayado, como Ajustes → Turnos) -->
        <!-- v7.28: con 4 pestañas (Sábanas) no cabían en 375 px: en el celular van sin ícono, más juntas y, si igual
             no caben, se deslizan dentro de la barra (nunca la página). -->
        <nav x-show="ambas" x-cloak class="max-w-5xl mx-auto mt-2 -mb-px flex gap-1 overflow-x-auto" role="tablist" aria-label="Checklists y listas" data-tour="ajc.pestanas">
            <template x-for="p in pestanas" :key="p.id">
                <button type="button" role="tab" @click="cambiar(p.id)" :aria-selected="pestana === p.id ? 'true' : 'false'"
                        :class="pestana === p.id ? 'border-blue-600 text-blue-700 dark:text-blue-300' : 'border-transparent text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200'"
                        class="min-h-[44px] flex-shrink-0 whitespace-nowrap flex items-center gap-1.5 px-2.5 sm:px-4 border-b-2 text-sm font-medium transition">
                    <i :data-lucide="p.icono" class="w-4 h-4 hidden sm:block"></i>
                    <span x-text="p.label"></span>
                </button>
            </template>
        </nav>
    </header>

    <!-- ═══════════════ Pestaña CHECKLISTS ═══════════════ -->
    <template x-if="pestana === 'checklists'">
<div x-data="checklistsApp()" x-init="cargar()">

    <!-- Toast -->
    <div x-show="toast.visible" x-cloak
         x-transition:enter="transition ease-out duration-200"
         x-transition:enter-start="opacity-0 -translate-y-2"
         x-transition:enter-end="opacity-100 translate-y-0"
         class="fixed top-20 left-1/2 -translate-x-1/2 z-50 px-4 py-3 rounded-lg shadow-lg text-white text-sm font-medium max-w-sm w-[90%] text-center"
         :class="toast.tipo === 'exito' ? 'bg-green-600' : 'bg-red-600'"
         x-text="toast.mensaje"></div>

    <!-- Carga inicial -->
    <template x-if="cargando && !templates">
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
    <template x-if="error && !templates">
        <div class="min-h-[60vh] flex items-center justify-center px-4">
            <div class="text-center max-w-xs">
                <i data-lucide="alert-circle" class="w-12 h-12 text-red-500 mx-auto mb-3"></i>
                <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">Error al cargar</h2>
                <p class="text-gray-600 dark:text-gray-400 mb-4" x-text="error"></p>
                <button @click="cargar()" class="min-h-[44px] px-6 py-2 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg transition">
                    Reintentar
                </button>
            </div>
        </div>
    </template>

    <!-- Lista de templates -->
    <template x-if="templates">
        <main class="pb-32 md:pb-8 px-4 py-4 max-w-5xl mx-auto space-y-4">
            <p class="text-xs text-gray-500 dark:text-gray-400 bg-blue-50 dark:bg-blue-900/20 border border-blue-100 dark:border-blue-900/40 rounded-lg px-3 py-2" data-tour="chk.intro">
                Cada ítem obligatorio otorga sus créditos cuando el trabajador lo completa. Los ítems opcionales no dan créditos.
            </p>

            <!-- Ámbito por hotel: toggle + selector -->
            <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4 space-y-3" data-tour="chk.por-hotel">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-sm font-semibold text-gray-900 dark:text-gray-100">Separar checklists por hotel</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            Cada hotel puede tener su propia versión del checklist de un tipo. Si un hotel no tiene la suya, usa la compartida.
                        </p>
                    </div>
                    <button type="button" role="switch" :aria-checked="config.tipos_por_hotel ? 'true' : 'false'"
                            aria-label="Separar checklists por hotel"
                            @click="togglePorHotel()" :disabled="config.guardando"
                            class="relative inline-flex h-6 w-11 flex-shrink-0 rounded-full transition disabled:opacity-50"
                            :class="config.tipos_por_hotel ? 'bg-blue-600' : 'bg-gray-300 dark:bg-gray-600'">
                        <span class="inline-block h-5 w-5 transform rounded-full bg-white shadow transition mt-0.5"
                              :class="config.tipos_por_hotel ? 'translate-x-[22px]' : 'translate-x-0.5'"></span>
                    </button>
                </div>

                <div x-show="config.tipos_por_hotel" x-cloak class="flex flex-wrap gap-2 pt-1">
                    <button @click="cambiarHotelScope(null)"
                            class="min-h-[36px] px-3 py-1.5 text-sm rounded-lg border transition"
                            :class="hotelScope === null ? 'bg-blue-600 text-white border-blue-600' : 'bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 border-gray-300 dark:border-gray-600'">
                        Compartido
                    </button>
                    <template x-for="h in config.hoteles" :key="h.codigo">
                        <button @click="cambiarHotelScope(h.codigo)"
                                class="min-h-[36px] px-3 py-1.5 text-sm rounded-lg border transition"
                                :class="hotelScope === h.codigo ? 'bg-blue-600 text-white border-blue-600' : 'bg-white dark:bg-gray-900 text-gray-700 dark:text-gray-200 border-gray-300 dark:border-gray-600'"
                                x-text="h.nombre"></button>
                    </template>
                </div>

                <p x-show="config.tipos_por_hotel && hotelScope" x-cloak
                   class="text-xs text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/20 border border-amber-100 dark:border-amber-900/40 rounded-lg px-3 py-2">
                    Estás editando el checklist de <span class="font-medium" x-text="nombreHotelScope()"></span>.
                    Guardar acá crea o actualiza solo la versión de este hotel; la compartida y la del otro hotel no cambian.
                </p>
            </div>

            <template x-if="templates.length === 0">
                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-6 text-center">
                    <i data-lucide="list-checks" class="w-10 h-10 text-gray-400 mx-auto mb-2"></i>
                    <p class="text-sm text-gray-600 dark:text-gray-400">Aún no hay checklists de tipo.</p>
                </div>
            </template>

            <div class="grid gap-3 sm:grid-cols-2" data-tour="chk.tarjetas">
                <template x-for="t in templates" :key="t.id">
                    <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4 flex flex-col gap-3">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <p class="font-semibold text-gray-900 dark:text-gray-100 truncate" x-text="t.tipo_nombre"></p>
                                <span class="flex-shrink-0 px-1.5 py-0.5 rounded text-[11px] font-medium bg-blue-100 dark:bg-blue-900/40 text-blue-700 dark:text-blue-300"
                                      x-text="'v' + (t.version || 1)"></span>
                                <span x-show="Number(t.heredado) === 1" x-cloak
                                      class="flex-shrink-0 px-1.5 py-0.5 rounded text-[11px] font-medium bg-gray-100 dark:bg-gray-700 text-gray-500 dark:text-gray-400">
                                    Usa el compartido
                                </span>
                            </div>
                            <p class="text-xs text-gray-500 dark:text-gray-400 truncate" x-text="t.nombre"></p>
                        </div>
                        <div class="flex items-center gap-2 text-xs">
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200">
                                <i data-lucide="list" class="w-3 h-3"></i>
                                <span x-text="t.items_count + ' ítem' + (Number(t.items_count) === 1 ? '' : 's')"></span>
                            </span>
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full bg-amber-100 dark:bg-amber-900/40 text-amber-800 dark:text-amber-200">
                                <i data-lucide="coins" class="w-3 h-3"></i>
                                <span x-text="t.creditos_total + ' crédito' + (Number(t.creditos_total) === 1 ? '' : 's')"></span>
                            </span>
                        </div>
                        <div class="flex gap-2">
                            <button @click="abrirEditor(t)"
                                    class="flex-1 min-h-[44px] px-3 py-1.5 text-sm font-medium rounded-lg bg-blue-600 hover:bg-blue-700 text-white transition inline-flex items-center justify-center gap-1.5">
                                <i data-lucide="pencil" class="w-4 h-4"></i>
                                <span x-text="Number(t.heredado) === 1 ? 'Personalizar' : 'Editar checklist'"></span>
                            </button>
                            <button @click="abrirHistorial(t)" :aria-label="'Historial de ' + t.tipo_nombre"
                                    class="min-h-[44px] px-3 py-1.5 text-sm font-medium rounded-lg bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-700 dark:text-gray-200 transition inline-flex items-center justify-center gap-1.5">
                                <i data-lucide="history" class="w-4 h-4"></i> Historial
                            </button>
                        </div>
                    </div>
                </template>
            </div>
        </main>
    </template>

    <!-- Modal editor -->
    <div x-show="editor.abierto" x-cloak
         class="fixed inset-0 z-50 flex items-end md:items-center justify-center p-0 md:p-4 bg-black/50"
         @click.self="cerrarEditor()">
        <div class="bg-white dark:bg-gray-800 rounded-t-2xl md:rounded-xl max-w-lg w-full shadow-xl max-h-[92vh] md:max-h-[88vh] flex flex-col">
            <!-- Cabecera del modal -->
            <div class="flex items-start justify-between gap-2 p-5 border-b border-gray-200 dark:border-gray-700">
                <div class="min-w-0">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100 truncate" x-text="editor.tipoNombre"></h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        <span x-text="itemsActivos().length"></span> ítem(s) ·
                        <span class="font-medium text-amber-600 dark:text-amber-400" x-text="totalCreditos() + ' créditos'"></span>
                    </p>
                </div>
                <button @click="cerrarEditor()" class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="Cerrar">
                    <i data-lucide="x" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
                </button>
            </div>

            <!-- Cuerpo scrolleable -->
            <div class="flex-1 overflow-y-auto p-5 space-y-3">
                <template x-if="editor.cargandoItems">
                    <p class="text-sm text-gray-500 dark:text-gray-400 text-center py-6">Cargando ítems...</p>
                </template>

                <template x-if="!editor.cargandoItems">
                    <div class="space-y-3">
                        <template x-for="(item, idx) in editor.items" :key="item._key">
                            <div class="border border-gray-200 dark:border-gray-700 rounded-lg p-3 space-y-2"
                                 :class="item.obligatorio ? '' : 'opacity-90'">
                                <!-- Fila 1: reordenar + descripción + quitar -->
                                <div class="flex items-start gap-2">
                                    <div class="flex flex-col flex-shrink-0">
                                        <button @click="moverItem(idx, -1)" :disabled="idx === 0" aria-label="Subir"
                                                class="min-h-[22px] min-w-[32px] flex items-center justify-center rounded text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 disabled:opacity-30">
                                            <i data-lucide="chevron-up" class="w-4 h-4"></i>
                                        </button>
                                        <button @click="moverItem(idx, 1)" :disabled="idx === editor.items.length - 1" aria-label="Bajar"
                                                class="min-h-[22px] min-w-[32px] flex items-center justify-center rounded text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 disabled:opacity-30">
                                            <i data-lucide="chevron-down" class="w-4 h-4"></i>
                                        </button>
                                    </div>
                                    <input x-model="item.descripcion" type="text" maxlength="255"
                                           :placeholder="'Ítem ' + (idx + 1) + ' — ej: limpiar y desinfectar baño'"
                                           class="flex-1 px-3 py-2 border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 rounded-lg text-sm min-h-[44px]">
                                    <button @click="quitarItem(idx)" aria-label="Quitar ítem"
                                            class="min-h-[44px] min-w-[40px] flex items-center justify-center rounded-lg text-gray-400 hover:text-red-600 hover:bg-red-50 dark:hover:bg-red-900/30 transition flex-shrink-0">
                                        <i data-lucide="trash-2" class="w-4 h-4"></i>
                                    </button>
                                </div>
                                <!-- Fila 2: obligatorio + créditos + sábanas -->
                                <div class="flex items-center gap-3 flex-wrap pl-9">
                                    <label class="inline-flex items-center gap-1.5 text-sm text-gray-700 dark:text-gray-200 cursor-pointer select-none">
                                        <input type="checkbox" x-model="item.obligatorio" @change="alCambiarObligatorio(item)"
                                               class="w-4 h-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500">
                                        Obligatorio
                                    </label>
                                    <div x-show="item.obligatorio" class="inline-flex items-center gap-1.5">
                                        <label class="text-xs text-gray-500 dark:text-gray-400">Créditos</label>
                                        <input type="number" x-model.number="item.creditos" min="0" max="100"
                                               class="w-16 px-2 py-1 border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 rounded-lg text-sm text-center min-h-[36px]">
                                    </div>
                                    <label class="inline-flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400 cursor-pointer select-none ml-auto">
                                        <input type="checkbox" x-model="item.es_cambio_sabanas"
                                               class="w-4 h-4 rounded border-gray-300 text-teal-600 focus:ring-teal-500">
                                        Sábanas
                                    </label>
                                </div>
                            </div>
                        </template>

                        <button @click="agregarItem()"
                                class="w-full min-h-[44px] border-2 border-dashed border-gray-300 dark:border-gray-600 rounded-lg text-sm text-gray-600 dark:text-gray-300 hover:border-blue-400 hover:text-blue-600 dark:hover:text-blue-400 transition inline-flex items-center justify-center gap-1.5">
                            <i data-lucide="plus" class="w-4 h-4"></i> Agregar ítem
                        </button>
                    </div>
                </template>
            </div>

            <!-- Pie con acciones -->
            <div class="flex gap-2 p-5 border-t border-gray-200 dark:border-gray-700">
                <button @click="cerrarEditor()"
                        class="flex-1 min-h-[44px] px-4 py-2 text-sm font-medium rounded-lg bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-900 dark:text-gray-100 transition">
                    Cancelar
                </button>
                <button @click="guardar()" :disabled="editor.enviando || editor.cargandoItems"
                        class="flex-1 min-h-[44px] px-4 py-2 text-sm font-semibold rounded-lg bg-blue-600 hover:bg-blue-700 text-white transition disabled:opacity-50">
                    <span x-text="editor.enviando ? 'Guardando...' : 'Guardar cambios'"></span>
                </button>
            </div>
        </div>
    </div>

    <!-- Modal historial de versiones (solo lectura) -->
    <div x-show="historial.abierto" x-cloak
         class="fixed inset-0 z-50 flex items-end md:items-center justify-center p-0 md:p-4 bg-black/50"
         @click.self="cerrarHistorial()">
        <div class="bg-white dark:bg-gray-800 rounded-t-2xl md:rounded-xl max-w-lg w-full shadow-xl max-h-[92vh] md:max-h-[88vh] flex flex-col">
            <div class="flex items-start justify-between gap-2 p-5 border-b border-gray-200 dark:border-gray-700">
                <div class="min-w-0">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100 truncate">
                        <span x-show="!historial.detalle">Historial de versiones</span>
                        <span x-show="historial.detalle" x-text="'Versión ' + (historial.detalle ? historial.detalle.version : '')"></span>
                    </h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400 truncate" x-text="historial.tipoNombre"></p>
                </div>
                <button @click="cerrarHistorial()" class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700" aria-label="Cerrar">
                    <i data-lucide="x" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
                </button>
            </div>

            <div class="flex-1 overflow-y-auto p-5 space-y-3">
                <template x-if="historial.cargando">
                    <p class="text-sm text-gray-500 dark:text-gray-400 text-center py-6">Cargando...</p>
                </template>

                <!-- Listado de versiones -->
                <template x-if="!historial.cargando && !historial.detalle">
                    <div class="space-y-2">
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            Las versiones anteriores son de solo lectura: los reportes de días ya cerrados se calculan con ellas.
                        </p>
                        <template x-if="historial.versiones.length === 0">
                            <div class="text-center py-6">
                                <i data-lucide="history" class="w-10 h-10 text-gray-400 mx-auto mb-2"></i>
                                <p class="text-sm text-gray-600 dark:text-gray-400">No pudimos leer las versiones de este checklist.</p>
                            </div>
                        </template>
                        <template x-for="v in historial.versiones" :key="v.id">
                            <button @click="verVersion(v)"
                                    class="w-full text-left border border-gray-200 dark:border-gray-700 rounded-lg p-3 hover:bg-gray-50 dark:hover:bg-gray-700/50 transition">
                                <div class="flex items-center gap-2">
                                    <span class="px-1.5 py-0.5 rounded text-[11px] font-medium"
                                          :class="Number(v.activo) === 1 ? 'bg-green-100 dark:bg-green-900/40 text-green-700 dark:text-green-300' : 'bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300'"
                                          x-text="'v' + v.version"></span>
                                    <span x-show="Number(v.activo) === 1" class="text-xs font-medium text-green-700 dark:text-green-400">Vigente</span>
                                    <span class="ml-auto text-xs text-gray-500 dark:text-gray-400" x-text="fechaCorta(v.created_at)"></span>
                                </div>
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    <span x-text="v.items_count + ' ítem' + (Number(v.items_count) === 1 ? '' : 's')"></span> ·
                                    <span x-text="v.creditos_total + ' crédito' + (Number(v.creditos_total) === 1 ? '' : 's')"></span>
                                    <span x-show="v.creado_por_nombre"> · <span x-text="v.creado_por_nombre"></span></span>
                                </p>
                            </button>
                        </template>
                    </div>
                </template>

                <!-- Ítems de una versión -->
                <template x-if="!historial.cargando && historial.detalle">
                    <div class="space-y-2">
                        <template x-for="item in historial.detalle.items" :key="item.id">
                            <div class="border border-gray-200 dark:border-gray-700 rounded-lg px-3 py-2">
                                <p class="text-sm text-gray-900 dark:text-gray-100" x-text="item.descripcion"></p>
                                <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                                    <span x-text="Number(item.obligatorio) === 1 ? 'Obligatorio' : 'Opcional'"></span>
                                    <span x-show="Number(item.obligatorio) === 1"> · <span x-text="item.creditos + ' crédito' + (Number(item.creditos) === 1 ? '' : 's')"></span></span>
                                    <span x-show="Number(item.es_cambio_sabanas) === 1"> · Sábanas</span>
                                </p>
                            </div>
                        </template>
                    </div>
                </template>
            </div>

            <div class="flex gap-2 p-5 border-t border-gray-200 dark:border-gray-700">
                <button @click="historial.detalle ? (historial.detalle = null) : cerrarHistorial()"
                        class="flex-1 min-h-[44px] px-4 py-2 text-sm font-medium rounded-lg bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-900 dark:text-gray-100 transition">
                    <span x-text="historial.detalle ? 'Volver' : 'Cerrar'"></span>
                </button>
            </div>
        </div>
    </div>
</div>
    </template>

    <!-- ═══════════════ Pestaña LISTAS ═══════════════ -->
    <template x-if="pestana === 'listas'">
        <?php include __DIR__ . '/ajustes/listas-opciones.php'; ?>
    </template>

    <!-- ═══════════════ Pestaña TAREAS (v7.27): catálogo de las áreas comunes beta ═══════════════ -->
    <template x-if="pestana === 'tareas'">
        <main x-data="tareasCatalogoApp(<?= $puedeEditarTareas ? 'true' : 'false' ?>)" x-init="cargar()" class="max-w-3xl mx-auto px-4 py-4 pb-24 md:pb-6 space-y-3">
            <div x-show="toast.visible" x-cloak
                 class="fixed top-20 left-1/2 -translate-x-1/2 z-50 px-4 py-3 rounded-lg shadow-lg text-white text-sm font-medium max-w-sm w-[90%] text-center"
                 :class="toast.tipo === 'exito' ? 'bg-green-600' : 'bg-red-600'" x-text="toast.mensaje"></div>

            <p class="text-xs text-gray-500 dark:text-gray-400 bg-blue-50 dark:bg-blue-900/20 border border-blue-100 dark:border-blue-900/40 rounded-lg px-3 py-2">
                <span x-show="puedeEditar">Los cambios rigen desde la próxima limpieza que se empiece, en todas las áreas que usan la tarea. Lo ya registrado no cambia.</span>
                <span x-show="!puedeEditar">Puedes ver las tareas y su valor. Para cambiarlas, habla con un administrador.</span>
            </p>

            <template x-if="cargando">
                <div class="min-h-[40vh] flex flex-col items-center justify-center gap-3">
                    <svg class="animate-spin h-8 w-8 text-blue-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                    </svg>
                    <p class="text-gray-600 dark:text-gray-400">Cargando...</p>
                </div>
            </template>

            <template x-if="error">
                <div class="text-center py-8">
                    <p class="text-sm text-gray-700 dark:text-gray-300 mb-3" x-text="error"></p>
                    <button type="button" @click="cargar()" class="min-h-[44px] px-6 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg">Reintentar</button>
                </div>
            </template>

            <template x-if="!cargando && !error && tareas.length === 0">
                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-6 text-center">
                    <i data-lucide="list-checks" class="w-10 h-10 text-gray-400 mx-auto mb-2"></i>
                    <p class="text-sm text-gray-600 dark:text-gray-400">Todavía no hay tareas. Se crean al armar un área beta en Áreas comunes.</p>
                </div>
            </template>

            <template x-if="!cargando && !error && tareas.length > 0">
                <div class="space-y-3">
                    <div class="relative">
                        <i data-lucide="search" class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none"></i>
                        <input type="search" x-model="filtro" placeholder="Buscar tarea..." aria-label="Buscar tarea"
                               class="w-full pl-9 pr-3 py-2 min-h-[44px] border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 rounded-lg text-sm">
                    </div>
                    <template x-for="t in filtradas" :key="t.id">
                        <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-3">
                            <template x-if="puedeEditar">
                                <div class="flex flex-wrap items-end gap-2">
                                    <label class="w-full sm:w-auto sm:flex-1 min-w-0">
                                        <span class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Nombre</span>
                                        <input x-model="t.nombre" type="text" maxlength="60" :aria-label="'Nombre de ' + t.original.nombre"
                                               class="w-full px-3 py-2 min-h-[44px] border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 rounded-lg text-sm">
                                    </label>
                                    <label class="flex-1 sm:flex-none">
                                        <span class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Créditos por m²</span>
                                        <input x-model="t.creditos_m2" type="number" inputmode="decimal" min="0" step="0.001" :aria-label="'Créditos por metro cuadrado de ' + t.original.nombre"
                                               class="w-full sm:w-28 px-3 py-2 min-h-[44px] border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 rounded-lg text-sm text-center">
                                    </label>
                                    <button type="button" @click="guardar(t)" :disabled="t.enviando || !cambio(t)"
                                            class="min-h-[44px] px-4 text-sm font-semibold rounded-lg bg-blue-600 hover:bg-blue-700 text-white disabled:opacity-40">Guardar</button>
                                </div>
                            </template>
                            <template x-if="!puedeEditar">
                                <div class="flex items-center justify-between gap-3">
                                    <span class="min-w-0 break-words text-sm font-medium text-gray-900 dark:text-gray-100" x-text="t.original.nombre"></span>
                                    <span class="text-sm text-gray-600 dark:text-gray-400 flex-shrink-0" x-text="String(t.original.creditos_m2).replace('.', ',') + ' por m²'"></span>
                                </div>
                            </template>
                        </div>
                    </template>
                    <template x-if="filtradas.length === 0">
                        <p class="text-sm text-gray-500 dark:text-gray-400 text-center py-4">Ninguna tarea con ese nombre.</p>
                    </template>
                </div>
            </template>
        </main>
    </template>

    <!-- ═══════════════ Pestaña SÁBANAS (v7.28): opciones «Cada N días» para elegir por pieza ═══════════════ -->
    <template x-if="pestana === 'sabanas'">
        <main x-data="sabanasOpcionesApp()" x-init="cargar()" class="max-w-3xl mx-auto px-4 py-4 pb-24 md:pb-6 space-y-3">
            <div x-show="toast.visible" x-cloak
                 class="fixed top-20 left-1/2 -translate-x-1/2 z-50 px-4 py-3 rounded-lg shadow-lg text-white text-sm font-medium max-w-sm w-[90%] text-center"
                 :class="toast.tipo === 'exito' ? 'bg-green-600' : 'bg-red-600'" x-text="toast.mensaje"></div>

            <p class="text-xs text-gray-500 dark:text-gray-400 bg-blue-50 dark:bg-blue-900/20 border border-blue-100 dark:border-blue-900/40 rounded-lg px-3 py-2">
                Son las opciones que Supervisora y Recepción eligen para una pieza en su tarjeta (menú ⋮ → Sábanas), con la fecha
                hasta la que vale. Sin opción, o vencida, la pieza sigue la regla del hotel. Siempre se cambian cuando el
                huésped se va. Desactivar una opción solo la saca de la lista: las piezas que ya la tienen la usan hasta su fecha.
            </p>

            <form @submit.prevent="agregar()" class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-3 flex flex-wrap items-end gap-2">
                <label class="flex-1 min-w-[10rem]">
                    <span class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Nueva opción: cada cuántos días</span>
                    <input x-model="nuevo" type="number" inputmode="numeric" min="1" max="30" step="1" placeholder="Ej.: 3"
                           aria-label="Cada cuántos días se cambian las sábanas"
                           class="w-full px-3 py-2 min-h-[44px] border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 rounded-lg text-sm">
                </label>
                <button type="submit" :disabled="agregando || nuevo === ''"
                        class="min-h-[44px] px-4 text-sm font-semibold rounded-lg bg-blue-600 hover:bg-blue-700 text-white disabled:opacity-40 inline-flex items-center gap-1.5">
                    <i data-lucide="plus" class="w-4 h-4"></i> Agregar
                </button>
            </form>

            <template x-if="cargando">
                <div class="min-h-[30vh] flex flex-col items-center justify-center gap-3">
                    <svg class="animate-spin h-8 w-8 text-blue-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                    </svg>
                    <p class="text-gray-600 dark:text-gray-400">Cargando...</p>
                </div>
            </template>

            <template x-if="error">
                <div class="text-center py-8">
                    <p class="text-sm text-gray-700 dark:text-gray-300 mb-3" x-text="error"></p>
                    <button type="button" @click="cargar()" class="min-h-[44px] px-6 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg">Reintentar</button>
                </div>
            </template>

            <template x-if="!cargando && !error && opciones.length === 0">
                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-6 text-center">
                    <i data-lucide="bed-double" class="w-10 h-10 text-gray-400 mx-auto mb-2"></i>
                    <p class="text-sm text-gray-600 dark:text-gray-400">Todavía no hay opciones. Agrega la primera arriba.</p>
                </div>
            </template>

            <template x-if="!cargando && !error && opciones.length > 0">
                <ul class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl divide-y divide-gray-100 dark:divide-gray-700">
                    <template x-for="o in opciones" :key="o.id">
                        <li class="flex items-center gap-3 px-3 min-h-[52px]">
                            <i data-lucide="bed-double" class="w-4 h-4 flex-shrink-0" :class="o.activo ? 'text-amber-600 dark:text-amber-400' : 'text-gray-400'"></i>
                            <span class="flex-1 min-w-0 text-sm font-medium" :class="o.activo ? 'text-gray-900 dark:text-gray-100' : 'text-gray-400 dark:text-gray-500 line-through'" x-text="o.nombre"></span>
                            <span class="text-xs text-gray-500 dark:text-gray-400" x-text="o.activo ? 'Activa' : 'Desactivada'"></span>
                            <button type="button" role="switch" :aria-checked="o.activo ? 'true' : 'false'" :aria-label="(o.activo ? 'Desactivar ' : 'Activar ') + o.nombre"
                                    @click="alternar(o)" :disabled="o.enviando"
                                    class="min-h-[44px] min-w-[44px] flex items-center justify-center disabled:opacity-50">
                                <span class="relative inline-flex h-6 w-11 rounded-full transition" :class="o.activo ? 'bg-blue-600' : 'bg-gray-300 dark:bg-gray-600'">
                                    <span class="absolute top-0.5 h-5 w-5 rounded-full bg-white shadow transition" :class="o.activo ? 'left-[22px]' : 'left-0.5'"></span>
                                </span>
                            </button>
                        </li>
                    </template>
                </ul>
            </template>
        </main>
    </template>
</div>

<script>
// v7.28: catálogo de opciones de sábanas por pieza. GET /api/sabanas/opciones?todas=1 · POST · PUT /{id} {activo}
function sabanasOpcionesApp() {
    return {
        opciones: [],
        cargando: true,
        error: '',
        nuevo: '',
        agregando: false,
        toast: { visible: false, tipo: 'exito', mensaje: '' },

        async cargar() {
            this.cargando = true;
            this.error = '';
            try {
                var r = await apiFetch('/api/sabanas/opciones?todas=1');
                if (r && r.ok) {
                    this.opciones = r.data.opciones.map(function (o) { o.enviando = false; return o; });
                } else {
                    this.error = (r && r.error && r.error.mensaje) || 'No pudimos cargar las opciones.';
                }
            } catch (e) {
                this.error = 'No pudimos conectar con el servidor.';
            } finally {
                this.cargando = false;
                this.$nextTick(function () { lucide.createIcons(); });
            }
        },
        async agregar() {
            var n = parseInt(this.nuevo, 10);
            if (!(n >= 1 && n <= 30)) { this.mostrarToast('error', 'Los días van de 1 a 30.'); return; }
            this.agregando = true;
            try {
                var r = await apiPost('/api/sabanas/opciones', { cada_n_dias: n });
                if (r && r.ok) {
                    this.nuevo = '';
                    this.mostrarToast('exito', 'Opción agregada.');
                    await this.cargar();
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos agregar la opción.');
                }
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                this.agregando = false;
            }
        },
        async alternar(o) {
            if (o.enviando) return;
            var activo = !o.activo;
            o.enviando = true;
            o.activo = activo; // optimista; se revierte si falla
            try {
                var r = await apiPut('/api/sabanas/opciones/' + o.id, { activo: activo });
                if (r && r.ok) {
                    this.mostrarToast('exito', activo ? 'Opción activada.' : 'Opción desactivada.');
                } else {
                    o.activo = !activo;
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos guardar el cambio.');
                }
            } catch (e) {
                o.activo = !activo;
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                o.enviando = false;
            }
        },
        mostrarToast(tipo, mensaje) {
            this.toast = { visible: true, tipo: tipo, mensaje: mensaje };
            var self = this;
            setTimeout(function () { self.toast.visible = false; }, 2500);
        },
    };
}

function tareasCatalogoApp(puedeEditar) {
    return {
        puedeEditar: puedeEditar,
        tareas: [],
        cargando: true,
        error: '',
        filtro: '',
        toast: { visible: false, tipo: 'exito', mensaje: '' },

        get filtradas() {
            var q = this.normalizar(this.filtro);
            var self = this;
            return this.tareas.filter(function (t) { return self.normalizar(t.original.nombre).indexOf(q) !== -1; });
        },
        normalizar(texto) {
            return (texto || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
        },
        cambio(t) {
            return t.nombre.trim() !== t.original.nombre || parseFloat(t.creditos_m2) !== t.original.creditos_m2;
        },
        async cargar() {
            this.cargando = true;
            this.error = '';
            try {
                var r = await apiFetch('/api/tareas/catalogo');
                if (r && r.ok) {
                    this.tareas = r.data.tareas.map(function (t) {
                        return { id: t.id, nombre: t.nombre, creditos_m2: t.creditos_m2, enviando: false, original: { nombre: t.nombre, creditos_m2: t.creditos_m2 } };
                    });
                } else {
                    this.error = (r && r.error && r.error.mensaje) || 'No pudimos cargar las tareas.';
                }
            } catch (e) {
                this.error = 'No pudimos conectar con el servidor.';
            } finally {
                this.cargando = false;
                this.$nextTick(function () { lucide.createIcons(); });
            }
        },
        async guardar(t) {
            if (t.enviando || !this.cambio(t)) return;
            var nombre = t.nombre.trim();
            var valor = parseFloat(t.creditos_m2);
            if (nombre === '') { this.mostrarToast('error', 'Escribe el nombre de la tarea.'); return; }
            if (!(valor > 0)) { this.mostrarToast('error', 'El valor debe ser mayor que cero.'); return; }
            // El valor mueve créditos: se confirma. Corregir solo el nombre no lo necesita.
            if (valor !== t.original.creditos_m2
                && !confirm('¿Cambiar «' + t.original.nombre + '» a ' + String(valor).replace('.', ',') + ' créditos por m²? Rige desde la próxima limpieza en todas las áreas que la usan.')) return;
            t.enviando = true;
            try {
                var r = await apiPut('/api/tareas/' + t.id, { nombre: nombre, creditos_m2: valor });
                if (r && r.ok) {
                    t.nombre = nombre;
                    t.original = { nombre: nombre, creditos_m2: valor };
                    this.mostrarToast('exito', 'Tarea actualizada.');
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos guardar la tarea.');
                }
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                t.enviando = false;
            }
        },
        mostrarToast(tipo, mensaje) {
            this.toast = { visible: true, tipo: tipo, mensaje: mensaje };
            var self = this;
            setTimeout(function () { self.toast.visible = false; }, 2500);
        },
    };
}

function ajustesChecklistsPestanas(puedeChecklists, puedeListas, puedeTareas, puedeSabanas) {
    var pestanas = [];
    if (puedeChecklists) pestanas.push({ id: 'checklists', label: 'Checklists', icono: 'list-checks' });
    if (puedeListas) pestanas.push({ id: 'listas', label: 'Listas', icono: 'list' });
    if (puedeTareas) pestanas.push({ id: 'tareas', label: 'Tareas', icono: 'sparkles' });
    // v7.28: con su propio permiso (sabanas.editar_opciones).
    if (puedeSabanas) pestanas.push({ id: 'sabanas', label: 'Sábanas', icono: 'bed-double' });
    var validas = pestanas.map(function (p) { return p.id; });
    return {
        pestanas: pestanas,
        ambas: validas.length > 1,
        pestana: validas[0] || 'checklists',

        iniciar() {
            this.leerUrl();
            this.$nextTick(() => lucide.createIcons());
        },

        leerUrl() {
            var id = (window.location.hash || '').replace('#', '');
            if (validas.indexOf(id) !== -1 && id !== this.pestana) {
                this.pestana = id;
                this.$nextTick(() => lucide.createIcons());
            }
        },

        // replaceState: cambiar de pestaña no llena el historial (atrás vuelve a Ajustes).
        cambiar(id) {
            if (validas.indexOf(id) === -1) return;
            this.pestana = id;
            try { history.replaceState(null, '', '#' + id); } catch (e) { /* sin historial: igual cambia */ }
            this.$nextTick(() => lucide.createIcons());
        },
    };
}

function checklistsApp() {
    return {
        templates: null,
        cargando: false,
        error: null,
        toast: { visible: false, tipo: 'exito', mensaje: '' },
        _seq: 0,
        _loadToken: 0,
        _histToken: 0,
        config: { tipos_por_hotel: false, hoteles: [], guardando: false },
        hotelScope: null, // null = compartido; código de hotel = editando el override de ese hotel
        editor: { abierto: false, cargandoItems: false, enviando: false, templateId: null, tipoNombre: '', items: [] },
        historial: { abierto: false, cargando: false, templateId: null, tipoNombre: '', versiones: [], detalle: null },

        async cargar() {
            this.cargando = true;
            this.error = null;
            try {
                var url = '/api/checklists/templates';
                if (this.hotelScope) url += '?hotel=' + encodeURIComponent(this.hotelScope);
                var r = await apiFetch(url);
                if (!r || !r.ok) {
                    this.error = (r && r.error && r.error.mensaje) || 'Error al cargar.';
                    return;
                }
                this.templates = r.data.templates || [];
                this.config.tipos_por_hotel = !!r.data.tipos_por_hotel;
                this.config.hoteles = r.data.hoteles || [];
                // Si el toggle está apagado, el backend ignora el scope: sincronizamos a "compartido".
                if (!this.config.tipos_por_hotel) this.hotelScope = null;
            } catch (e) {
                this.error = 'No pudimos conectar con el servidor.';
            } finally {
                this.cargando = false;
                this.$nextTick(function () { lucide.createIcons(); });
            }
        },

        async togglePorHotel() {
            if (this.config.guardando) return;
            var nuevo = !this.config.tipos_por_hotel;
            this.config.guardando = true;
            try {
                var r = await apiPut('/api/checklists/config', { tipos_por_hotel: nuevo });
                if (r && r.ok) {
                    this.config.tipos_por_hotel = !!r.data.tipos_por_hotel;
                    if (!this.config.tipos_por_hotel) this.hotelScope = null;
                    this.mostrarToast('exito', this.config.tipos_por_hotel
                        ? 'Ahora cada hotel puede tener su propio checklist.'
                        : 'Los checklists vuelven a ser compartidos entre hoteles.');
                    await this.cargar();
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos guardar el ajuste.');
                }
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                this.config.guardando = false;
            }
        },

        cambiarHotelScope(codigo) {
            if (this.hotelScope === codigo) return;
            this.hotelScope = codigo;
            this.cargar();
        },

        nombreHotelScope() {
            var scope = this.hotelScope;
            var h = (this.config.hoteles || []).filter(function (x) { return x.codigo === scope; })[0];
            return h ? h.nombre : '';
        },

        async abrirEditor(t) {
            // Token de carga: si se abre otro template mientras este fetch está en vuelo, la
            // respuesta vieja no debe pisar el editor recién abierto.
            var token = ++this._loadToken;
            this.editor = { abierto: true, cargandoItems: true, enviando: false, templateId: t.id, tipoNombre: t.tipo_nombre, items: [] };
            this.$nextTick(function () { lucide.createIcons(); });
            try {
                var r = await apiFetch('/api/checklists/templates/' + t.id + '/items');
                if (token !== this._loadToken) return; // se abrió otro template: descartar esta respuesta
                if (r && r.ok) {
                    var self = this;
                    this.editor.items = (r.data.items || []).map(function (i) {
                        return {
                            _key: 'i' + (self._seq++),
                            id: Number(i.id),
                            descripcion: i.descripcion || '',
                            obligatorio: Number(i.obligatorio) === 1,
                            creditos: Number(i.creditos),
                            es_cambio_sabanas: Number(i.es_cambio_sabanas) === 1
                        };
                    });
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos cargar los ítems.');
                }
            } catch (e) {
                if (token !== this._loadToken) return;
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                if (token === this._loadToken) {
                    this.editor.cargandoItems = false;
                    this.$nextTick(function () { lucide.createIcons(); });
                }
            }
        },
        cerrarEditor() {
            this.editor.abierto = false;
        },

        // ----- Historial de versiones (solo lectura) -----

        async abrirHistorial(t) {
            var token = ++this._histToken;
            this.historial = { abierto: true, cargando: true, templateId: t.id, tipoNombre: t.tipo_nombre, versiones: [], detalle: null };
            this.$nextTick(function () { lucide.createIcons(); });
            try {
                var r = await apiFetch('/api/checklists/templates/' + t.id + '/historial');
                if (token !== this._histToken) return; // se abrió otro historial: descartar
                if (r && r.ok) {
                    this.historial.versiones = r.data.versiones || [];
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos cargar el historial.');
                }
            } catch (e) {
                if (token !== this._histToken) return;
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                if (token === this._histToken) {
                    this.historial.cargando = false;
                    this.$nextTick(function () { lucide.createIcons(); });
                }
            }
        },
        cerrarHistorial() {
            this.historial.abierto = false;
            this.historial.detalle = null;
        },
        async verVersion(v) {
            var token = ++this._histToken;
            this.historial.cargando = true;
            try {
                var r = await apiFetch('/api/checklists/templates/' + v.id + '/items');
                if (token !== this._histToken) return;
                if (r && r.ok) {
                    // Recién acá se entra al detalle: si se seteara antes, el pie diría "Volver"
                    // mientras todavía dice "Cargando...".
                    this.historial.detalle = { version: v.version, items: r.data.items || [] };
                } else {
                    this.historial.detalle = null;
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos cargar los ítems.');
                }
            } catch (e) {
                if (token !== this._histToken) return;
                this.historial.detalle = null;
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                if (token === this._histToken) {
                    this.historial.cargando = false;
                    this.$nextTick(function () { lucide.createIcons(); });
                }
            }
        },
        // created_at viene en ISO UTC; se muestra en hora de Santiago, formato chileno.
        fechaCorta(iso) {
            if (!iso) return '';
            var d = new Date(iso);
            if (isNaN(d.getTime())) return '';
            return new Intl.DateTimeFormat('es-CL', {
                timeZone: 'America/Santiago',
                day: '2-digit', month: '2-digit', year: 'numeric',
                hour: '2-digit', minute: '2-digit'
            }).format(d);
        },

        itemsActivos() {
            return this.editor.items.filter(function (i) { return (i.descripcion || '').trim() !== ''; });
        },
        totalCreditos() {
            return this.editor.items.reduce(function (acc, i) {
                if (i.obligatorio && (i.descripcion || '').trim() !== '') {
                    acc += Number(i.creditos) || 0;
                }
                return acc;
            }, 0);
        },

        agregarItem() {
            this.editor.items.push({ _key: 'i' + (this._seq++), descripcion: '', obligatorio: true, creditos: 1, es_cambio_sabanas: false });
            this.$nextTick(function () { lucide.createIcons(); });
        },
        quitarItem(idx) {
            this.editor.items.splice(idx, 1);
            this.$nextTick(function () { lucide.createIcons(); });
        },
        moverItem(idx, dir) {
            var nueva = idx + dir;
            if (nueva < 0 || nueva >= this.editor.items.length) return;
            var item = this.editor.items.splice(idx, 1)[0];
            this.editor.items.splice(nueva, 0, item);
            this.$nextTick(function () { lucide.createIcons(); });
        },
        alCambiarObligatorio(item) {
            // Al volver obligatorio un ítem sin créditos, arranca en 1 (los opcionales no dan créditos).
            if (item.obligatorio && (!item.creditos || item.creditos < 1)) {
                item.creditos = 1;
            }
        },

        async guardar() {
            if (this.editor.enviando) return;
            var items = [];
            for (var i = 0; i < this.editor.items.length; i++) {
                var it = this.editor.items[i];
                var desc = (it.descripcion || '').trim();
                if (desc === '') continue; // fila vacía: se ignora
                var creditos = it.obligatorio ? Math.max(0, Math.min(100, Number(it.creditos) || 0)) : 0;
                var payload = {
                    descripcion: desc,
                    obligatorio: !!it.obligatorio,
                    creditos: creditos,
                    es_cambio_sabanas: !!it.es_cambio_sabanas
                };
                if (it.id) payload.id = it.id;
                items.push(payload);
            }
            if (items.length === 0) {
                this.mostrarToast('error', 'El checklist debe tener al menos un ítem.');
                return;
            }

            this.editor.enviando = true;
            try {
                var body = { items: items };
                // Bajo el ámbito de un hotel, el guardado crea/actualiza el override de ESE hotel.
                if (this.hotelScope) body.hotel_codigo = this.hotelScope;
                var r = await apiPut('/api/checklists/templates/' + this.editor.templateId, body);
                if (r && r.ok) {
                    // El PUT crea una versión nueva (copy-on-write): el template_id y los ids de los
                    // ítems cambian, por eso se recarga la lista en vez de reusar el estado local.
                    var version = r.data && r.data.version;
                    this.mostrarToast('exito', version ? ('Checklist guardado como v' + version + '.') : 'Checklist actualizado.');
                    this.cerrarEditor();
                    this.cargar();
                } else {
                    this.mostrarToast('error', (r && r.error && r.error.mensaje) || 'No pudimos guardar.');
                    // Otro admin guardó una versión más nueva: el editor quedó apuntando a un id
                    // viejo y reintentar daría 409 para siempre. Se CIERRA el modal y se recarga la
                    // lista; volver a entrar abre la versión vigente.
                    if (r && r.error && r.error.codigo === 'VERSION_DESACTUALIZADA') {
                        this.cerrarEditor();
                        this.cargar();
                    }
                }
            } catch (e) {
                this.mostrarToast('error', 'No pudimos conectar con el servidor.');
            } finally {
                this.editor.enviando = false;
            }
        },

        mostrarToast(tipo, mensaje) {
            this.toast = { visible: true, tipo: tipo, mensaje: mensaje };
            var self = this;
            setTimeout(function () { self.toast.visible = false; }, 2500);
        }
    };
}
</script>
