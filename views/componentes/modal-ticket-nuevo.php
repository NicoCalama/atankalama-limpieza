<?php
/**
 * Modal reutilizable «Reportar un problema».
 * Incluir en layout.php (si el usuario tiene permiso tickets.crear).
 *
 * Para abrirlo desde cualquier parte, dispatch del evento:
 *   window.dispatchEvent(new CustomEvent('abrir-modal-ticket', { detail: { habitacionId: 42 } }))
 * habitacionId es opcional: la pieza o el área común desde la que se reporta (su ficha, o la pieza en curso
 * del Inicio). El modal deduce el hotel y si es pieza o área con los datos de GET /api/tickets/para-reportar,
 * que con tickets.crear basta (v7.29: antes Aseo, Apoyo y Mantenimiento no podían buscar la pieza).
 *
 * v7.29 (decisiones 13 a 22): pregunta una cosa a la vez: ¿En qué hotel? → ¿En qué lugar? → ¿Qué pieza? /
 * ¿Qué área? (si el lugar la pide) → ¿Dónde? → ¿Qué pasó? (opcional), más el comentario (v7.9, máx. 500) y
 * hasta 3 fotos. La clasificación es la de cada hotel (Ajustes → Checklists y listas → «Clasificación de
 * problemas»). El título lo arma el servidor de lo grande a lo chico: «Atan INN · Pieza 410 · Inodoro ·
 * Fuga de agua». Todo nombre va con x-text.
 *
 * Al crearse, el propio modal muestra la confirmación (número y título del ticket, y las fotos que no
 * subieron) hasta que la persona toca «Listo», y emite 'ticket-creado' con el ticket como detail para que
 * la página consumidora refresque sus listas.
 */
// Asignar de inmediato al crear: mismo permiso que ya gatea /asignar (panel "Asignar
// responsable" de tickets.php) y el mismo componente se usa en toda la app (aquí y en
// "Reportar un problema" de habitacion-detalle.php), así que la regla aplica parejo
// donde sea que se abra.
$ticketPuedeAsignar = $usuario->tienePermiso('tickets.ver_todos');
// Elegir la prioridad al crear (en vez de nacer siempre en 'normal') exige el mismo
// permiso que después permite cambiarla — ver TicketsController::crear() y ::cambiarPrioridad().
$ticketPuedeEditarPrioridad = $usuario->tienePermiso('tickets.editar_prioridad');

$modalTicketNuevoJsFile = __DIR__ . '/../recursos/componentes/modal-ticket-nuevo.js';
$modalTicketNuevoJsV = @filemtime($modalTicketNuevoJsFile) ?: '1';
// v7.21: cámara propia para sacar hasta 3 fotos seguidas (include_once: una sola por página).
include_once __DIR__ . '/camara-fotos.php';
?>
<script src="<?= u('/views/recursos/componentes/modal-ticket-nuevo.js') ?>?v=<?= $modalTicketNuevoJsV ?>"></script>

<div x-data="modalTicketNuevo(<?= $ticketPuedeAsignar ? 'true' : 'false' ?>, <?= $ticketPuedeEditarPrioridad ? 'true' : 'false' ?>)"
     @abrir-modal-ticket.window="abrir($event.detail || {})">

    <div x-show="abierto" x-cloak
         class="fixed inset-0 z-[60] flex items-end md:items-center justify-center p-4 bg-black/50"
         @click.self="cerrar()">
        <div class="bg-white dark:bg-gray-800 rounded-xl max-w-md w-full p-5 shadow-xl max-h-[90vh] overflow-y-auto"
             role="dialog" aria-modal="true" aria-labelledby="ticket-nuevo-titulo">
            <div class="flex items-start justify-between mb-3">
                <div>
                    <h3 id="ticket-nuevo-titulo" class="text-lg font-semibold text-gray-900 dark:text-gray-100">Reportar un problema</h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400">Cuéntanos dónde fue y lo revisaremos.</p>
                </div>
                <button @click="cerrar()" :disabled="enviando" class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-700 disabled:opacity-40 disabled:cursor-not-allowed" aria-label="Cerrar">
                    <i data-lucide="x" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
                </button>
            </div>

            <!-- Confirmación: queda a la vista hasta que la persona toca «Listo». Muestra el título, para notar a
                 tiempo una pieza o un hotel equivocado. -->
            <div x-show="resultado" x-cloak class="text-center py-2" role="status" aria-live="polite">
                <div class="mx-auto w-14 h-14 rounded-full bg-green-100 dark:bg-green-900/40 flex items-center justify-center mb-3">
                    <svg xmlns="http://www.w3.org/2000/svg" class="w-8 h-8 text-green-600 dark:text-green-400" viewBox="0 0 24 24"
                         fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M20 6 9 17l-5-5"></path>
                    </svg>
                </div>
                <p class="text-lg font-semibold text-gray-900 dark:text-gray-100">¡Reporte enviado!</p>
                <p class="text-sm text-gray-600 dark:text-gray-400 mt-1">
                    Quedó como el ticket <span class="font-semibold text-gray-900 dark:text-gray-100" x-text="resultado ? '#' + resultado.id : ''"></span>. Lo vamos a revisar.
                </p>
                <p class="mt-2 text-sm font-medium text-gray-900 dark:text-gray-100 break-words" x-text="resultado ? resultado.titulo : ''"></p>
                <template x-if="resultado && resultado.fotosFallidas > 0">
                    <p class="mt-3 p-3 rounded-lg bg-amber-50 dark:bg-amber-900/30 text-amber-800 dark:text-amber-300 text-sm text-left"
                       x-text="resultado.fotosFallidas === 1 ? 'El reporte llegó, pero 1 foto no se pudo subir.' : 'El reporte llegó, pero ' + resultado.fotosFallidas + ' fotos no se pudieron subir.'"></p>
                </template>
                <button type="button" @click="cerrar()"
                        class="mt-5 w-full min-h-[44px] px-4 py-2 text-sm font-medium rounded-lg bg-blue-600 hover:bg-blue-700 text-white transition">
                    Listo
                </button>
            </div>

            <form x-show="!resultado" @submit.prevent="crear()" class="space-y-3">
                <!-- Cargando los datos del formulario -->
                <template x-if="cargandoDatos && !_datosCargados">
                    <div class="flex flex-col items-center justify-center py-10 gap-3">
                        <svg class="animate-spin h-8 w-8 text-blue-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                        </svg>
                        <p class="text-sm text-gray-500 dark:text-gray-400">Cargando...</p>
                    </div>
                </template>
                <template x-if="!cargandoDatos && !_datosCargados && errorDatos">
                    <div class="p-3 rounded-lg bg-red-50 dark:bg-red-900/30 text-sm text-red-700 dark:text-red-300">
                        <p x-text="errorDatos"></p>
                        <button type="button" @click="reintentarDatos()"
                                class="mt-2 min-h-[44px] px-4 rounded-lg bg-white dark:bg-gray-800 border border-red-300 dark:border-red-700 font-medium">Reintentar</button>
                    </div>
                </template>

                <template x-if="_datosCargados">
                    <div class="space-y-3">
                        <!-- Migas: dónde va el reporte. Cada una vuelve a su paso y borra lo que sigue. -->
                        <nav x-show="migas().length > 0" aria-label="Lo que elegiste"
                             class="flex flex-wrap items-center gap-1 p-1 rounded-xl bg-blue-50 dark:bg-blue-900/30">
                            <template x-for="(m, i) in migas()" :key="m.clave">
                                <span class="flex items-center gap-1 min-w-0">
                                    <span x-show="i > 0" aria-hidden="true" class="text-gray-400 dark:text-gray-500">›</span>
                                    <button type="button" @click="volverA(m.clave)" :disabled="enviando"
                                            class="min-h-[44px] px-2 rounded-lg text-sm font-semibold text-blue-800 dark:text-blue-200 hover:bg-blue-100 dark:hover:bg-blue-900/50 break-words text-left disabled:opacity-50"
                                            x-text="m.texto"></button>
                                </span>
                            </template>
                        </nav>

                        <p x-show="aviso" class="p-3 rounded-lg bg-amber-50 dark:bg-amber-900/30 text-sm text-amber-800 dark:text-amber-200" x-text="aviso"></p>

                        <!-- La pregunta del paso. Un dónde sin «qué pasó» (como «Otro») no lo pregunta. -->
                        <p x-show="paso !== 'detalle' || opcionesPaso().length > 0"
                           class="text-base font-semibold text-gray-900 dark:text-gray-100" x-text="pregunta()"></p>

                        <!-- Buscador acotado al paso (dec. 22): en «¿Qué pieza?» siempre; si no, con más de 8 opciones -->
                        <template x-if="conBuscador()">
                            <input type="search" name="ticket-nuevo-buscar" autocomplete="off" enterkeyhint="done"
                                   x-model="buscar" @keydown.enter.prevent="elegirConEnter()"
                                   :inputmode="tecladoBuscar()" :placeholder="placeholderBuscar()" :aria-label="placeholderBuscar()"
                                   class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 rounded-lg text-base min-h-[44px]">
                        </template>

                        <p x-show="paso === 'lugar' && opcionesPaso().length === 0" class="text-sm text-gray-600 dark:text-gray-300">
                            Este hotel todavía no tiene lugares para reportar.
                        </p>
                        <p x-show="sinCoincidencias()" class="text-sm text-gray-600 dark:text-gray-300" x-text="sinCoincidencias()"></p>

                        <!-- Las opciones del paso. En «¿Qué pasó?» se marca y se desmarca. -->
                        <div class="grid grid-cols-2 gap-2" role="radiogroup" :aria-label="pregunta()">
                            <template x-for="o in opcionesVisibles()" :key="paso + '-' + o.id">
                                <button type="button" role="radio" :aria-checked="estaElegida(o.id) ? 'true' : 'false'"
                                        @click="elegir(o.id)" :disabled="enviando"
                                        :class="estaElegida(o.id)
                                            ? 'border-blue-600 bg-blue-50 dark:bg-blue-900/30 text-blue-800 dark:text-blue-200'
                                            : 'border-gray-200 dark:border-gray-600 text-gray-800 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700'"
                                        class="min-h-[48px] rounded-xl border-2 px-3 text-sm font-medium text-left break-words">
                                    <span x-text="o.texto"></span>
                                </button>
                            </template>
                        </div>
                    </div>
                </template>

                <!-- El detalle: aparece al elegir «¿Dónde?» -->
                <template x-if="_datosCargados && paso === 'detalle'">
                    <div class="space-y-3">
                        <!-- Comentario (v7.9, gerencia 16/10/2026): opcional en todo ticket, para que mantención sepa el
                             detalle y llegue con lo necesario. Se guarda como la descripción del ticket. -->
                        <div>
                            <label for="ticket-nuevo-comentario" class="block text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-1">Comentario (opcional)</label>
                            <textarea id="ticket-nuevo-comentario" x-model="form.comentario" rows="3" maxlength="500" :disabled="enviando"
                                      placeholder="Ej.: la llave del lavamanos gotea; falta una ampolleta"
                                      class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 rounded-lg text-sm disabled:opacity-60"></textarea>
                            <p class="mt-1 text-xs text-right text-gray-500 dark:text-gray-400" x-text="form.comentario.length + ' / 500'"></p>
                        </div>

                        <!-- Prioridad (opcional, solo quien tiene tickets.editar_prioridad) -->
                        <template x-if="puedeEditarPrioridad">
                            <div>
                                <label class="block text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-1">Prioridad</label>
                                <select x-model="form.prioridad"
                                        class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900 text-gray-900 dark:text-gray-100 rounded-lg text-sm min-h-[44px]">
                                    <option value="baja">Baja</option>
                                    <option value="normal">Normal</option>
                                    <option value="alta">Alta</option>
                                    <option value="urgente">Urgente</option>
                                </select>
                            </div>
                        </template>

                        <!-- Asignar a (opcional, solo Admin/Supervisor — tickets.ver_todos). Mismo patrón
                             (agrupado por perfil, alfabético, atajos de grupo completo) que el panel de
                             "Asignar responsable" de un ticket ya creado, ver tickets.php. -->
                        <template x-if="puedeAsignar">
                            <div>
                                <div class="flex items-center justify-between mb-1">
                                    <label class="block text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                        Asignar a (opcional, <span x-text="form.asignadoIds.length"></span> seleccionados)
                                    </label>
                                    <button type="button" @click="limpiarResponsables()"
                                            x-show="form.asignadoIds.length > 0"
                                            class="text-xs text-rose-600 hover:text-rose-700 dark:text-rose-400 font-medium">
                                        Limpiar selección
                                    </button>
                                </div>

                                <div class="flex flex-wrap items-center gap-1.5 mb-1.5">
                                    <button type="button" @click="asignarGrupo('Supervisora')"
                                            :class="estaGrupoSeleccionado('Supervisora') ? 'btn-grupo-pill btn-grupo-pill-activo' : 'btn-grupo-pill btn-grupo-pill-inactivo'">
                                        <span>+ Todas las Supervisoras</span>
                                    </button>
                                    <button type="button" @click="asignarGrupo('Aseo')"
                                            :class="estaGrupoSeleccionado('Aseo') ? 'btn-grupo-pill btn-grupo-pill-activo' : 'btn-grupo-pill btn-grupo-pill-inactivo'">
                                        <span>+ Todo Aseo</span>
                                    </button>
                                    <button type="button" @click="asignarGrupo('Mantenimiento')"
                                            :class="estaGrupoSeleccionado('Mantenimiento') ? 'btn-grupo-pill btn-grupo-pill-activo' : 'btn-grupo-pill btn-grupo-pill-inactivo'">
                                        <span>+ Todo Mantenimiento</span>
                                    </button>
                                </div>

                                <div class="asignar-responsables-scroll border border-gray-200 dark:border-gray-700 rounded-lg divide-y divide-gray-100 dark:divide-gray-800 bg-white dark:bg-gray-900">
                                    <template x-for="g in gruposAsignables()" :key="g.perfil">
                                        <div class="p-2">
                                            <p class="text-[11px] font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500 px-2 py-1" x-text="g.perfil"></p>
                                            <div class="space-y-0.5">
                                                <template x-for="u in g.usuarios" :key="u.id">
                                                    <div @click="toggleResponsable(u.id)"
                                                         class="responsable-item"
                                                         :class="estaResponsableSeleccionado(u.id) ? 'seleccionado' : ''">
                                                        <div class="flex items-center gap-2 min-w-0">
                                                            <input type="checkbox"
                                                                   :checked="estaResponsableSeleccionado(u.id)"
                                                                   class="rounded text-blue-600 focus:ring-blue-500 pointer-events-none">
                                                            <span class="text-sm text-gray-900 dark:text-gray-100 truncate" x-text="u.nombre"></span>
                                                        </div>
                                                    </div>
                                                </template>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </template>

                        <!-- Fotos (opcional). Íconos como SVG en línea: este bloque vive en un x-if y lucide no
                             dibuja lo que Alpine clona después de cargar la página. -->
                        <div>
                            <label class="block text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-1">Fotos (opcional, máx. 3)</label>
                            <div class="flex flex-wrap gap-2 mb-2" x-show="fotos.length > 0">
                                <template x-for="(foto, idx) in fotos" :key="foto.url">
                                    <div class="relative w-16 h-16">
                                        <img :src="foto.url" class="w-16 h-16 object-cover rounded-lg border border-gray-300 dark:border-gray-600">
                                        <button type="button" @click="quitarFoto(idx)"
                                                class="absolute -top-1.5 -right-1.5 w-5 h-5 flex items-center justify-center rounded-full bg-red-600 text-white text-xs leading-none"
                                                aria-label="Quitar foto">×</button>
                                    </div>
                                </template>
                            </div>
                            <p x-show="procesandoFotos > 0" x-cloak class="text-xs text-gray-500 dark:text-gray-400 mb-2">Procesando foto...</p>
                            <div x-show="fotos.length + procesandoFotos < 3" class="flex gap-2">
                                <!-- v7.21: la cámara propia queda abierta y saca hasta 3 seguidas (camara-fotos.php) -->
                                <button type="button" x-show="camaraPropia" @click="tomarFotos()" :disabled="enviando"
                                        class="inline-flex items-center gap-2 px-3 py-2 border border-dashed border-gray-300 dark:border-gray-600 rounded-lg text-sm text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700 min-h-[44px] disabled:opacity-50">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"></path><circle cx="12" cy="13" r="3"></circle></svg>
                                    <span>Tomar fotos</span>
                                </button>
                                <!-- Sin cámara propia (navegador sin getUserMedia): la del teléfono, una foto por toque -->
                                <label x-show="!camaraPropia" class="inline-flex items-center gap-2 px-3 py-2 border border-dashed border-gray-300 dark:border-gray-600 rounded-lg text-sm text-gray-600 dark:text-gray-400 cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700 min-h-[44px]">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"></path><circle cx="12" cy="13" r="3"></circle></svg>
                                    <span>Tomar foto</span>
                                    <!-- Sin "multiple": la cámara solo entrega 1 archivo por captura -->
                                    <input type="file" accept="image/*" capture="environment" class="hidden" @change="onFotosSeleccionadas($event)">
                                </label>
                                <label class="inline-flex items-center gap-2 px-3 py-2 border border-dashed border-gray-300 dark:border-gray-600 rounded-lg text-sm text-gray-600 dark:text-gray-400 cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700 min-h-[44px]">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="18" height="18" x="3" y="3" rx="2" ry="2"></rect><circle cx="9" cy="9" r="2"></circle><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"></path></svg>
                                    <span>Galería</span>
                                    <!-- Sin "capture": deja elegir varias fotos de la librería en Android e iOS -->
                                    <input type="file" accept="image/*" multiple class="hidden" @change="onFotosSeleccionadas($event)">
                                </label>
                            </div>
                        </div>
                    </div>
                </template>

                <!-- Error inline -->
                <template x-if="error">
                    <div class="p-3 bg-red-50 dark:bg-red-900/30 text-red-700 dark:text-red-300 text-sm rounded-lg" x-text="error"></div>
                </template>

                <!-- Aviso de señal lenta: sigue enviando, todavía no se cortó -->
                <p x-show="enviando && senalLenta" x-cloak class="text-xs text-amber-700 dark:text-amber-400">
                    La señal está lenta. Seguimos enviando: no cierres esta ventana.
                </p>

                <!-- Acciones: «Enviar reporte» solo en el último paso -->
                <div class="flex gap-2 pt-2">
                    <button type="button" @click="cerrar()" :disabled="enviando"
                            class="flex-1 min-h-[44px] px-4 py-2 text-sm font-medium rounded-lg bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 disabled:opacity-50 disabled:cursor-not-allowed text-gray-900 dark:text-gray-100 transition">
                        Cancelar
                    </button>
                    <button type="submit" x-show="paso === 'detalle'" :disabled="enviando || procesandoFotos > 0 || !formValido()"
                            class="flex-1 min-h-[44px] px-4 py-2 text-sm font-medium rounded-lg bg-blue-600 hover:bg-blue-700 disabled:opacity-50 disabled:cursor-not-allowed text-white transition inline-flex items-center justify-center gap-2">
                        <template x-if="enviando">
                            <svg class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                            </svg>
                        </template>
                        <span x-text="textoBotonEnviar()"></span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
