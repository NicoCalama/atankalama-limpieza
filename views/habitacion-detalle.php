<?php
/**
 * Detalle de habitación + checklist persistente tap-a-tap.
 * Spec: docs/habitaciones.md, docs/checklist.md
 *
 * Flujos:
 *  - sucia + asignada a mí → botón "Comenzar limpieza" (POST iniciar → recarga)
 *  - en_progreso + asignada → checklist editable con cola offline
 *  - completada_pendiente_auditoria → checklist read-only, aviso "En auditoría"
 *  - aprobada / aprobada_con_observacion / rechazada → vista histórica (opacidad, badge "Auditada")
 *
 * Variables requeridas: $usuario, $habitacionId (int)
 */

require_once __DIR__ . '/componentes/badge-estado.php';
?>

<div x-data="habitacionDetalleApp(<?= (int) $habitacionId ?>, <?= (int) $usuario->id ?>)"
     x-init="cargar(); iniciarListeners();"
     @relimpieza-pedida.window="if ($event.detail && $event.detail.habitacion_id === habitacionId) cargar()">

    <?php /* Bandera para la Vista Guiada: gatea el recorrido «Dar por limpia» (solo supervisión). */ ?>
    <div data-vg-context='{"puede_marcar_limpia": <?= $usuario->tienePermiso('habitaciones.marcar_limpia_manual') ? 'true' : 'false' ?>}' hidden></div>

    <!-- Header sticky -->
    <header class="sticky top-0 z-40 bg-white dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700 px-4 py-3">
        <div class="flex items-center justify-between max-w-3xl mx-auto gap-3">
            <?php
            // El listado /habitaciones exige habitaciones.ver_todas (su API lo pide);
            // un Trabajador no lo tiene y esa página le queda en "Error al cargar" sin
            // salida — sobre todo grave como PWA instalada en el celular, sin chrome de
            // navegador con botón atrás. Vuelve a /home, que sí es válido para cualquiera.
            $volverA = $usuario->tienePermiso('habitaciones.ver_todas') ? '/habitaciones' : '/home';
            ?>
            <a href="<?= u($volverA) ?>"
               class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg hover:bg-gray-100 dark:hover:bg-gray-800"
               aria-label="Volver">
                <i data-lucide="arrow-left" class="w-5 h-5 text-gray-600 dark:text-gray-400"></i>
            </a>
            <h1 class="flex-1 text-lg font-semibold text-gray-900 dark:text-gray-100 text-center truncate">
                <template x-if="habitacion">
                    <span>Habitación <span x-text="habitacion.numero"></span></span>
                </template>
                <template x-if="!habitacion">
                    <span>Habitación</span>
                </template>
            </h1>
            <?php include __DIR__ . '/componentes/boton-tema.php'; ?>
        </div>
    </header>

    <!-- Banner sin conexión -->
    <div x-show="sinConexion" x-cloak
         class="bg-yellow-100 dark:bg-yellow-900/30 text-yellow-800 dark:text-yellow-200 px-4 py-2 text-sm text-center">
        Sin conexión a internet. Tus cambios se sincronizarán cuando vuelva.
    </div>

    <!-- Banner sincronizando -->
    <div x-show="cola.length > 0 && !sinConexion" x-cloak
         class="bg-blue-50 dark:bg-blue-900/20 text-blue-700 dark:text-blue-300 px-4 py-2 text-sm text-center flex items-center justify-center gap-2">
        <svg class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
        </svg>
        <span x-text="colaTextoBanner"></span>
    </div>

    <!-- Banner fallos permanentes -->
    <div x-show="errorPermanente" x-cloak
         class="bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-300 px-4 py-2 text-sm text-center">
        Algunos cambios no se guardaron. Intenta más tarde o contacta soporte.
    </div>

    <!-- Estado de carga -->
    <template x-if="cargando && !habitacion">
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
    <template x-if="error && !habitacion">
        <div class="min-h-[60vh] flex items-center justify-center px-4">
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

    <!-- Contenido -->
    <template x-if="habitacion">
        <main class="pb-24 md:pb-8 px-4 py-4 max-w-3xl mx-auto space-y-4"
              :class="esAuditada ? 'opacity-75' : ''">

            <!-- Tarjeta info habitación -->
            <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 p-5">
                <div class="flex items-start justify-between mb-3">
                    <div>
                        <p class="text-4xl font-bold text-gray-900 dark:text-gray-100" x-text="habitacion.numero"></p>
                        <p class="text-base text-gray-600 dark:text-gray-400 mt-1" x-text="habitacion.tipo_nombre"></p>
                        <p class="text-sm text-gray-500 dark:text-gray-500 mt-0.5" x-text="habitacion.hotel_nombre"></p>
                        <!-- v7.5: habitación de prueba. Ver docs/habitacion-prueba.md -->
                        <template x-if="habitacion.es_prueba">
                            <p class="mt-2"><span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-semibold bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200">De prueba · sin Cloudbeds</span></p>
                        </template>
                    </div>
                    <div class="flex flex-col items-end gap-2">
                        <span x-html="badgeEstado(habitacion.estado)"></span>
                        <template x-if="habitacion.cb_frontdesk_status && habitacion.cb_frontdesk_status !== 'unused'">
                            <span x-html="badgeOcupacion(habitacion.cb_frontdesk_status)"></span>
                        </template>
                        <template x-if="habitacion.cloudbeds_room_name">
                            <span x-html="badgeCodigoRoomName(habitacion.cloudbeds_room_name)"></span>
                        </template>
                        <template x-if="esAuditada">
                            <span class="inline-flex items-center gap-1 px-2 py-0.5 bg-gray-200 dark:bg-gray-700 text-gray-700 dark:text-gray-300 text-xs font-medium rounded-full">
                                <i data-lucide="lock" class="w-3 h-3"></i> Inspeccionada
                            </span>
                        </template>
                    </div>
                </div>

                <!-- Nota de Recepción para la mucama: instrucción puntual para esta limpieza
                     (ej. "cliente pidió cama extra"). Se limpia sola al completar la limpieza. -->
                <template x-if="habitacion.nota_recepcion">
                    <div class="mt-3 rounded-lg p-3 border bg-blue-50 dark:bg-blue-900/20 border-blue-300 dark:border-blue-700">
                        <div class="flex items-start gap-2">
                            <i data-lucide="sticky-note" class="w-4 h-4 text-blue-600 dark:text-blue-400 flex-shrink-0 mt-0.5"></i>
                            <div class="flex-1 min-w-0">
                                <p class="text-xs font-semibold text-blue-900 dark:text-blue-200 uppercase tracking-wide">Nota de Recepción</p>
                                <p class="text-sm text-blue-900 dark:text-blue-100 mt-0.5 whitespace-pre-wrap" x-text="habitacion.nota_recepcion"></p>
                            </div>
                            <template x-if="puedeAgregarNota">
                                <button @click="quitarNota()" :disabled="notaEnviando" aria-label="Quitar nota"
                                        class="flex-shrink-0 text-blue-400 hover:text-red-600 dark:hover:text-red-400 transition">
                                    <i data-lucide="x" class="w-4 h-4"></i>
                                </button>
                            </template>
                        </div>
                    </div>
                </template>

                <!-- Agregar/editar nota — solo Recepción/Supervisora/Admin (habitaciones.agregar_nota) -->
                <template x-if="puedeAgregarNota && !editandoNota">
                    <button @click="abrirNota()"
                            class="mt-3 text-sm text-blue-600 dark:text-blue-400 hover:underline inline-flex items-center gap-1">
                        <i data-lucide="pencil" class="w-4 h-4"></i>
                        <span x-text="habitacion.nota_recepcion ? 'Editar nota' : 'Agregar nota para la mucama'"></span>
                    </button>
                </template>
                <template x-if="puedeAgregarNota && editandoNota">
                    <div class="mt-3 space-y-2">
                        <!-- v7.4 (gerencia, 10/10/2026: sin cuadros de texto): uno o varios mensajes de la lista
                             «nota_recepcion» (Ajustes → Checklists y listas). Reemplaza la nota que hubiera. -->
                        <p class="text-xs text-gray-500 dark:text-gray-400">Elige uno o varios mensajes:</p>
                        <template x-if="cargandoMensajes && mensajesNota.length === 0">
                            <p class="text-sm text-gray-500 dark:text-gray-400">Cargando mensajes...</p>
                        </template>
                        <template x-if="errorMensajes">
                            <p class="text-sm text-red-600 dark:text-red-400" x-text="errorMensajes"></p>
                        </template>
                        <div class="grid grid-cols-2 gap-2">
                            <template x-for="m in mensajesNota" :key="m.id">
                                <button type="button" @click="alternarMensaje(m.id)" :aria-pressed="notaElegidas.includes(m.id) ? 'true' : 'false'"
                                        :class="notaElegidas.includes(m.id)
                                            ? 'border-blue-600 bg-blue-50 dark:bg-blue-900/30 text-blue-800 dark:text-blue-200'
                                            : 'border-gray-200 dark:border-gray-600 text-gray-800 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700'"
                                        class="min-h-[44px] rounded-xl border-2 px-3 text-sm font-medium text-left flex items-center justify-between gap-2">
                                    <span x-text="m.nombre"></span>
                                    <span x-show="notaElegidas.includes(m.id)" aria-hidden="true">✓</span>
                                </button>
                            </template>
                        </div>
                        <div class="flex gap-2">
                            <button @click="editandoNota = false"
                                    class="flex-1 min-h-[40px] px-3 text-sm font-medium rounded-lg bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-900 dark:text-gray-100 transition">
                                Cancelar
                            </button>
                            <button @click="guardarNota()" :disabled="notaEnviando || notaElegidas.length === 0"
                                    class="flex-1 min-h-[40px] px-3 text-sm font-semibold rounded-lg bg-blue-600 hover:bg-blue-700 text-white transition disabled:opacity-50">
                                <span x-text="notaEnviando ? 'Guardando...' : 'Guardar nota'"></span>
                            </button>
                        </div>
                    </div>
                </template>

                <!-- Última inspección pre-entrega de Recepción (v7, docs/revision-entrega.md).
                     La clave solo viene con habitaciones.ver_todas: la trabajadora nunca la ve. -->
                <template x-if="habitacion.revision_entrega">
                    <div class="mt-3 rounded-lg p-3 border"
                         :class="habitacion.revision_entrega.resultado === 'si'
                             ? 'bg-emerald-50 dark:bg-emerald-900/20 border-emerald-300 dark:border-emerald-700'
                             : 'bg-red-50 dark:bg-red-900/20 border-red-300 dark:border-red-700'">
                        <div class="flex items-start gap-2">
                            <i :data-lucide="habitacion.revision_entrega.resultado === 'si' ? 'check-circle-2' : 'x-circle'"
                               :class="habitacion.revision_entrega.resultado === 'si' ? 'text-emerald-600 dark:text-emerald-400' : 'text-red-600 dark:text-red-400'"
                               class="w-4 h-4 flex-shrink-0 mt-0.5"></i>
                            <div class="flex-1 min-w-0"
                                 :class="habitacion.revision_entrega.resultado === 'si' ? 'text-emerald-900 dark:text-emerald-100' : 'text-red-900 dark:text-red-100'">
                                <p class="text-xs font-semibold uppercase tracking-wide"
                                   x-text="habitacion.revision_entrega.resultado === 'si' ? 'Inspección pre-entrega: aprobada' : 'Inspección pre-entrega: no aprobada'"></p>
                                <template x-if="habitacion.revision_entrega.resultado === 'no'">
                                    <div class="mt-0.5">
                                        <p class="text-sm font-semibold" x-text="habitacion.revision_entrega.motivo_nombre"></p>
                                        <p x-show="habitacion.revision_entrega.comentario" class="text-sm whitespace-pre-wrap" x-text="habitacion.revision_entrega.comentario"></p>
                                        <p x-show="habitacion.revision_entrega.paso_a_sucia" class="text-xs font-medium mt-0.5">La pieza volvió a sucia.</p>
                                        <p x-show="habitacion.revision_entrega.relimpieza_trabajador" class="text-xs font-medium mt-0.5"
                                           x-text="'Re-limpieza asignada a ' + (habitacion.revision_entrega.relimpieza_trabajador || '') + (habitacion.revision_entrega.relimpieza_iniciada ? ' (ya empezó).' : '.')"></p>
                                    </div>
                                </template>
                                <p class="text-xs opacity-80 mt-0.5" x-text="textoRevisionEntrega(habitacion.revision_entrega)"></p>
                                <!-- «Re-limpiar» (v7): un NO vigente sobre una pieza aprobada, para quien puede asignar. -->
                                <template x-if="puedeAsignar && habitacion.revision_entrega.relimpiable && habitacion.revision_entrega.vigente">
                                    <button type="button" @click="abrirRelimpiar()"
                                            class="mt-2 min-h-[44px] px-4 inline-flex items-center gap-2 rounded-lg bg-red-600 hover:bg-red-700 text-white text-sm font-semibold">
                                        <span class="inline-flex"><i data-lucide="rotate-cw" class="w-4 h-4"></i></span>
                                        <span x-text="habitacion.revision_entrega.relimpieza_trabajador ? 'Cambiar quién la re-limpia' : 'Re-limpiar'"></span>
                                    </button>
                                </template>
                            </div>
                            <template x-if="habitacion.revision_entrega.foto_url">
                                <a :href="habitacion.revision_entrega.foto_url" target="_blank" rel="noopener" class="flex-shrink-0" aria-label="Ver foto">
                                    <img :src="habitacion.revision_entrega.foto_url" alt="" class="w-24 h-24 object-cover rounded-lg">
                                </a>
                            </template>
                        </div>
                    </div>
                </template>

                <!-- v7.8: mantención o cerrada en Cloudbeds. Ver docs/cloudbeds.md §4.5 -->
                <template x-if="habitacion.cb_bloqueo_tipo">
                    <div class="mt-3 rounded-lg p-3 border bg-slate-100 dark:bg-slate-800 border-slate-300 dark:border-slate-600">
                        <div class="flex items-start gap-2">
                            <span class="inline-flex shrink-0 mt-0.5"><i data-lucide="wrench" class="w-4 h-4 text-slate-700 dark:text-slate-300"></i></span>
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-slate-900 dark:text-slate-100">
                                    <span x-text="{ mantencion: 'En mantención', cerrada: 'Cerrada' }[habitacion.cb_bloqueo_tipo] || 'Bloqueada en Cloudbeds'"></span><template x-if="habitacion.cb_bloqueo_hasta"><span> hasta el <span x-text="fechaCorta(habitacion.cb_bloqueo_hasta)"></span></span></template>
                                </p>
                                <template x-if="habitacion.cb_bloqueo_motivo">
                                    <p class="text-sm text-slate-700 dark:text-slate-300" x-text="habitacion.cb_bloqueo_motivo"></p>
                                </template>
                                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">Mientras dure no se asigna ni está en ninguna cola.</p>
                            </div>
                        </div>
                    </div>
                </template>

                <!-- Ocupación Cloudbeds: aviso visual (no bloquea) + actualizar antes de entrar -->
                <template x-if="habitacion.cb_ocupada === true || puedeSincronizar">
                    <div class="mt-3 rounded-lg p-3 border"
                         :class="habitacion.cb_ocupada === true
                             ? 'bg-amber-50 dark:bg-amber-900/20 border-amber-300 dark:border-amber-700'
                             : 'bg-gray-50 dark:bg-gray-700/40 border-gray-200 dark:border-gray-600'">
                        <template x-if="habitacion.cb_ocupada === true">
                            <div class="flex items-start gap-2 mb-2">
                                <i data-lucide="alert-triangle" class="w-4 h-4 text-amber-600 dark:text-amber-400 flex-shrink-0 mt-0.5"></i>
                                <p class="text-sm font-medium text-amber-900 dark:text-amber-200">Cloudbeds indica huésped en la pieza — verifica antes de entrar.</p>
                            </div>
                        </template>

                        <!-- Huésped/empresa (cb_huesped, texto libre de Cloudbeds) + fechas de
                             ingreso/salida (cb_arrival_date/cb_departure_date). Solo si hay algún
                             dato — pieza sin reserva activa no muestra nada acá. -->
                        <template x-if="habitacion.cb_huesped || habitacion.cb_arrival_date || habitacion.cb_departure_date">
                            <div class="mb-2 space-y-1">
                                <template x-if="habitacion.cb_huesped">
                                    <p class="text-sm text-gray-700 dark:text-gray-300 inline-flex items-start gap-1.5">
                                        <i data-lucide="user" class="w-3.5 h-3.5 mt-0.5 flex-shrink-0"></i>
                                        <span x-text="habitacion.cb_huesped"></span>
                                    </p>
                                </template>
                                <template x-if="habitacion.cb_arrival_date || habitacion.cb_departure_date">
                                    <p class="text-sm text-gray-700 dark:text-gray-300 inline-flex items-center gap-1.5">
                                        <i data-lucide="calendar" class="w-3.5 h-3.5 flex-shrink-0"></i>
                                        <span>
                                            Ingreso <span x-text="fechaCorta(habitacion.cb_arrival_date) || '—'"></span>
                                            · Salida <span x-text="fechaCorta(habitacion.cb_departure_date) || '—'"></span>
                                        </span>
                                    </p>
                                </template>
                            </div>
                        </template>

                        <div class="flex items-center justify-between gap-2">
                            <p class="text-[11px] text-gray-500 dark:text-gray-400" x-text="textoUltimaSync || 'Sin dato de ocupación de Cloudbeds.'"></p>
                            <template x-if="puedeSincronizar">
                                <button @click="sincronizarAhora()" :disabled="sincronizando"
                                        class="shrink-0 min-h-[32px] px-2.5 text-xs font-medium rounded-lg border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-600 disabled:opacity-50 inline-flex items-center gap-1">
                                    <span :class="sincronizando ? 'animate-spin' : ''" class="inline-flex">
                                        <i data-lucide="cloud-download" class="w-3.5 h-3.5"></i>
                                    </span>
                                    <span x-text="sincronizando ? 'Actualizando...' : 'Actualizar ahora'"></span>
                                </button>
                            </template>
                        </div>
                    </div>
                </template>

                <!-- CTA: Comenzar limpieza (sucia o rechazada + asignada). 'rechazada'
                     reabre: iniciarEjecucion() la acepta igual que 'sucia' y crea una
                     ejecución nueva (empieza de cero). -->
                <template x-if="(habitacion.estado === 'sucia' || habitacion.estado === 'rechazada') && estaAsignada && !esAuditada">
                    <button @click="iniciar()" :disabled="iniciando" data-tour="hab.comenzar"
                            class="w-full min-h-[56px] mt-2 bg-blue-600 hover:bg-blue-700 active:bg-blue-800 disabled:opacity-50 text-white text-lg font-semibold rounded-xl transition shadow-sm">
                        <span x-text="iniciando ? 'Iniciando...' : (habitacion.estado === 'rechazada' ? 'Volver a limpiar' : 'Comenzar limpieza')"></span>
                    </button>
                </template>

                <!-- Válvula de escape desde 'sucia'/'rechazada': no pasa por el checklist,
                     abre el mismo modal de "No puedo terminar esta ahora" (ver saltar()).
                     Pensada para el aviso de ocupación de arriba: si el huésped no ha
                     salido, postergar sin tener que tocar "Comenzar limpieza" primero. -->
                <template x-if="(habitacion.estado === 'sucia' || habitacion.estado === 'rechazada') && estaAsignada && !esAuditada">
                    <button @click="abrirSaltar()"
                            class="w-full min-h-[44px] text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200 text-sm font-medium rounded-xl transition">
                        No puedo entrar ahora
                    </button>
                </template>

                <!-- Sucia y no está en MI cola: o la tiene otra persona hoy, o falta asignarla. (Antes decía
                     «pendiente de asignación» aunque estuviera asignada a otra; arreglado en la v7.) -->
                <template x-if="habitacion.estado === 'sucia' && !estaAsignada && puedeVerTodas">
                    <p class="text-sm text-gray-500 dark:text-gray-400 mt-2"
                       x-text="habitacion.asignado_a_nombre
                           ? 'Asignada hoy a ' + habitacion.asignado_a_nombre + '.'
                           : 'Esta habitación está pendiente de asignación.'"></p>
                </template>

                <!-- v7.5: la habitación de prueba se la asigna uno mismo, sin turno (así no hay que darle turno al
                     Admin, que dispararía alertas predictivas). Solo la ve quien tiene habitaciones.ver_prueba, y el
                     backend igual exige el permiso. Ver docs/habitacion-prueba.md -->
                <template x-if="habitacion.es_prueba && puedeAsignar && !estaAsignada && ['sucia', 'rechazada', 'aprobada', 'aprobada_con_observacion', 'aprobada_automatica'].indexOf(habitacion.estado) !== -1">
                    <button @click="asignarmePrueba()" :disabled="asignandome"
                            class="w-full min-h-[48px] mt-2 bg-amber-500 hover:bg-amber-600 active:bg-amber-700 disabled:opacity-50 text-white font-semibold rounded-xl transition shadow-sm">
                        <span x-text="asignandome ? 'Asignando...' : 'Asignármela para probar'"></span>
                    </button>
                </template>

                <!-- Asignada a mí pero no es mi turno todavía (flujo "una a la vez": si llegué
                     acá desde /habitaciones viendo TODO mi día, esta pieza no es la actual).
                     Si estuviera aquí sin estarme asignada, el backend ya habría devuelto 403
                     al cargar la ficha (ver HabitacionesController::obtener) — así que si soy
                     trabajador y veo esto, es mía, solo que más adelante en la cola. -->
                <template x-if="(habitacion.estado === 'sucia' || habitacion.estado === 'rechazada') && !estaAsignada && !puedeVerTodas">
                    <div class="mt-3 bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800 rounded-lg p-3 flex items-start gap-3">
                        <i data-lucide="list-ordered" class="w-5 h-5 text-amber-600 dark:text-amber-400 flex-shrink-0 mt-0.5"></i>
                        <p class="text-sm text-amber-900 dark:text-amber-200">
                            Esta habitación es tuya, pero todavía no te toca — primero debes terminar tu
                            habitación actual. Entra desde <a href="<?= u('/home') ?>" class="underline font-medium">Inicio</a>.
                        </p>
                    </div>
                </template>

                <!-- Auditoría pendiente (solo aviso, read-only) -->
                <template x-if="habitacion.estado === 'completada_pendiente_auditoria'">
                    <div class="mt-3 bg-indigo-50 dark:bg-indigo-900/20 border border-indigo-200 dark:border-indigo-800 rounded-lg p-3 flex items-start gap-3">
                        <i data-lucide="clock" class="w-5 h-5 text-indigo-600 dark:text-indigo-400 flex-shrink-0 mt-0.5"></i>
                        <p class="text-sm text-indigo-900 dark:text-indigo-200">Esta habitación está esperando inspección.</p>
                    </div>
                </template>

                <!-- Rechazada: reasignar (Supervisora/Admin) -->
                <template x-if="habitacion.estado === 'rechazada' && puedeAsignar">
                    <div class="mt-3 space-y-2">
                        <div class="bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-lg p-3 flex items-start gap-3">
                            <i data-lucide="alert-circle" class="w-5 h-5 text-red-600 dark:text-red-400 flex-shrink-0 mt-0.5"></i>
                            <p class="text-sm text-red-900 dark:text-red-200">Esta habitación fue rechazada en la inspección y necesita re-limpieza.</p>
                        </div>
                        <a href="<?= u('/asignaciones') ?>"
                           class="w-full min-h-[48px] inline-flex items-center justify-center gap-2 bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold rounded-xl transition shadow-sm">
                            <i data-lucide="user-check" class="w-5 h-5"></i>
                            Reasignar a un trabajador
                        </a>
                    </div>
                </template>

                <!-- Atajo administrativo: marcar limpia sin checklist (Admin/Supervisora) -->
                <template x-if="puedeMarcarLimpia && ['sucia', 'en_progreso', 'rechazada'].includes(habitacion.estado)">
                    <button type="button" @click="mostrarMarcarLimpia = true" data-tour="hab.marcar-limpia"
                            class="w-full min-h-[48px] mt-3 inline-flex items-center justify-center gap-2
                                   bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600
                                   text-gray-700 dark:text-gray-200 rounded-xl font-medium text-sm
                                   hover:bg-gray-50 dark:hover:bg-gray-700 transition">
                        <i data-lucide="sparkles" class="w-5 h-5 text-emerald-600"></i>
                        Marcar como limpia
                    </button>
                </template>
            </div>

            <!-- Checklist (en_progreso o completada_pendiente_auditoria o auditada con ejecución) -->
            <template x-if="ejecucion && items.length > 0">
                <div class="space-y-3">
                    <!-- Motivo del rechazo (v6.21): en la re-limpieza del mismo día, lo que escribió
                         la supervisora va arriba del checklist, y abajo, en rojo, los ítems que
                         desmarcó (ChecklistService::rechazoQueSeRehace). -->
                    <template x-if="rechazo">
                        <div class="rounded-xl p-4 border bg-red-50 dark:bg-red-900/20 border-red-300 dark:border-red-700">
                            <div class="flex items-start gap-3">
                                <i data-lucide="alert-circle" class="w-5 h-5 text-red-600 dark:text-red-400 flex-shrink-0 mt-0.5"></i>
                                <div class="flex-1 min-w-0">
                                    <p class="text-sm font-semibold text-red-900 dark:text-red-200 uppercase tracking-wide">Motivo del rechazo</p>
                                    <p class="text-base text-red-900 dark:text-red-100 mt-1 whitespace-pre-wrap break-words"
                                       x-text="rechazo.comentario || 'La supervisora no dejó un comentario.'"></p>
                                    <template x-if="rechazo.auditor_nombre">
                                        <p class="text-sm text-red-700 dark:text-red-300 mt-1" x-text="'— ' + rechazo.auditor_nombre"></p>
                                    </template>
                                    <template x-if="rechazo.items.length > 0">
                                        <p class="text-sm text-red-700 dark:text-red-300 mt-2">Abajo, en rojo, lo que hay que volver a hacer.</p>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </template>

                    <!-- v7.28: Supervisora o Recepción sumaron un cambio de sábanas a esta limpieza. -->
                    <template x-if="avisoSabanasAgregadas">
                        <div class="rounded-xl p-4 border bg-amber-50 dark:bg-amber-900/20 border-amber-300 dark:border-amber-700 flex items-start gap-3" role="status">
                            <i data-lucide="bed-double" class="w-5 h-5 text-amber-600 dark:text-amber-400 flex-shrink-0 mt-0.5"></i>
                            <p class="flex-1 text-sm text-amber-900 dark:text-amber-100">Se agregó un cambio de sábanas a esta limpieza. Márcalo en la lista para poder terminar.</p>
                            <button type="button" @click="avisoSabanasAgregadas = false" aria-label="Cerrar aviso"
                                    class="min-h-[44px] min-w-[44px] -m-2 flex items-center justify-center text-amber-700 dark:text-amber-300">
                                <i data-lucide="x" class="w-4 h-4"></i>
                            </button>
                        </div>
                    </template>

                    <?php include __DIR__ . '/componentes/progreso-checklist.php'; ?>

                    <!-- Lista de items -->
                    <div data-tour="hab.checklist" class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
                        <template x-for="item in items" :key="item.id">
                            <label class="flex items-start gap-3 px-4 py-4 border-b border-gray-200 dark:border-gray-700 last:border-b-0"
                                   :class="claseFilaItem(item)">
                                <input type="checkbox"
                                       :checked="item.marcado == 1"
                                       :disabled="!puedeEditar || item._guardando || esHeredado(item)"
                                       @change="toggleItem(item, $event.target.checked)"
                                       class="mt-1 w-6 h-6 rounded border-2 border-gray-300 dark:border-gray-600 text-blue-600 focus:ring-2 focus:ring-blue-500 disabled:opacity-60 flex-shrink-0">
                                <div class="flex-1 min-w-0">
                                    <!-- El rojo va con ! porque compite con el gris fijo de class. -->
                                    <p class="text-base text-gray-900 dark:text-gray-100"
                                       :class="item.marcado == 1 ? 'line-through text-gray-400 dark:text-gray-500' : (item.rechazado_por_supervisora == 1 ? 'font-medium !text-red-700 dark:!text-red-300' : '')"
                                       x-text="item.descripcion"></p>
                                    <div class="flex flex-wrap items-center gap-2 mt-1">
                                        <!-- v7.27: tarea extra de esta limpieza, para notarla de un vistazo. -->
                                        <template x-if="item.es_extra == 1">
                                            <span class="inline-flex items-center gap-1 text-xs font-semibold px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200">Extra</span>
                                        </template>
                                        <template x-if="item.rechazado_por_supervisora == 1">
                                            <span class="inline-flex items-center gap-1 text-xs font-semibold text-red-700 dark:text-red-300">
                                                <i data-lucide="x-circle" class="w-3 h-3"></i> La supervisora lo desmarcó
                                            </span>
                                        </template>
                                        <template x-if="item.obligatorio == 0">
                                            <span class="text-xs text-gray-500 dark:text-gray-400">Opcional</span>
                                        </template>
                                        <template x-if="item.es_cambio_sabanas == 1">
                                            <span class="inline-flex items-center gap-1 text-xs px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200">
                                                <i data-lucide="bed-double" class="w-3 h-3"></i> Sábanas
                                            </span>
                                        </template>
                                        <template x-if="item.desmarcado_por_auditor == 1">
                                            <span class="inline-flex items-center gap-1 text-xs text-amber-700 dark:text-amber-400">
                                                <i data-lucide="alert-triangle" class="w-3 h-3"></i> Inspector desmarcó
                                            </span>
                                        </template>
                                        <template x-if="esHeredado(item)">
                                            <span class="inline-flex items-center gap-1 text-xs text-teal-700 dark:text-teal-400">
                                                <i data-lucide="check" class="w-3 h-3"></i> Ya limpiado
                                            </span>
                                        </template>
                                        <template x-if="item._error">
                                            <span class="text-xs text-red-600 dark:text-red-400" x-text="item._error"></span>
                                        </template>
                                    </div>
                                </div>
                            </label>
                        </template>
                    </div>

                    <!-- Botón "Habitación terminada" -->
                    <template x-if="puedeEditar">
                        <button @click="terminar()" data-tour="hab.terminar"
                                :disabled="progreso.obligatorios_pendientes > 0 || completando || completarPendiente"
                                class="w-full min-h-[56px] bg-green-600 hover:bg-green-700 active:bg-green-800 disabled:bg-gray-300 dark:disabled:bg-gray-700 disabled:text-gray-500 disabled:cursor-not-allowed text-white text-lg font-semibold rounded-xl transition shadow-sm">
                            <span x-text="completarPendiente ? 'Confirmando...' : (completando ? 'Enviando...' : (progreso.obligatorios_pendientes > 0 ? 'Faltan items obligatorios' : 'Habitación terminada'))"></span>
                        </button>
                    </template>

                    <!-- Válvula de escape: no puedo terminar esta habitación ahora -->
                    <template x-if="puedeEditar">
                        <button @click="abrirSaltar()" data-tour="hab.saltar"
                                class="w-full min-h-[48px] text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200 text-sm font-medium rounded-xl transition">
                            No puedo terminar esta ahora
                        </button>
                    </template>
                </div>
            </template>

            <!-- Historial de limpiezas (permiso habitaciones.ver_historial; el
                 trabajador nunca lo ve — incluye horas, que le son invisibles) -->
            <template x-if="puedeVerHistorial">
                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
                    <div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700 flex items-center gap-2">
                        <i data-lucide="history" class="w-4 h-4 text-gray-500 dark:text-gray-400"></i>
                        <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Historial de limpiezas</h2>
                        <span class="text-xs text-gray-400" x-text="historial.length ? 'últimas ' + historial.length : ''"></span>
                        <!-- En pantalla solo se ven las últimas 20 (tope del backend); acá se
                             baja el historial completo. -->
                        <template x-if="historial.length > 0">
                            <a :href="u('/api/habitaciones/' + habitacionId + '/historial/exportar')"
                               class="ml-auto shrink-0 text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline inline-flex items-center gap-1">
                                <i data-lucide="download" class="w-3.5 h-3.5"></i> Excel
                            </a>
                        </template>
                    </div>
                    <template x-if="historial.length === 0">
                        <p class="px-4 py-4 text-sm text-gray-500 dark:text-gray-400">Esta habitación aún no registra limpiezas.</p>
                    </template>
                    <template x-if="historial.length > 0">
                        <ul>
                            <template x-for="h in historial" :key="h.id">
                                <li class="px-4 py-3 border-b border-gray-100 dark:border-gray-700/60 last:border-b-0">
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="min-w-0">
                                            <p class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate" x-text="h.trabajador_nombre"></p>
                                            <p class="text-xs text-gray-500 dark:text-gray-400" x-text="fechaHistorial(h.timestamp_inicio)"></p>
                                        </div>
                                        <span class="text-[11px] px-2 py-0.5 rounded-full flex-shrink-0"
                                              :class="claseHistorial(h)" x-text="etiquetaHistorial(h)"></span>
                                    </div>
                                    <template x-if="h.veredicto && h.auditor_nombre">
                                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">
                                            <span x-text="(h.veredicto === 'sin_inspeccion' ? 'Lo marcó ' : 'Inspeccionada por ') + h.auditor_nombre"></span><template x-if="h.auditoria_comentario"><span> — «<span x-text="h.auditoria_comentario"></span>»</span></template>
                                        </p>
                                    </template>
                                </li>
                            </template>
                        </ul>
                    </template>
                </div>
            </template>

            <!-- Historial de movimientos: cambios de estado manuales (menú contextual de
                 /habitaciones: marcar limpia/sucia, "cliente no desea aseo") y automáticos
                 (sync Cloudbeds, cron nochero). Viene de audit_log — HabitacionService::
                 cambiarEstado() ya escribe ahí en CADA cambio. Mismo permiso que el
                 historial de limpiezas: habitaciones.ver_historial. -->
            <template x-if="puedeVerHistorial">
                <div class="bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
                    <div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700 flex items-center gap-2">
                        <i data-lucide="git-commit-horizontal" class="w-4 h-4 text-gray-500 dark:text-gray-400"></i>
                        <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Historial de movimientos</h2>
                        <span class="text-xs text-gray-400" x-text="movimientos.length ? 'últimos ' + movimientos.length : ''"></span>
                        <!-- En pantalla solo se ven los últimos 20 (tope del backend); acá se
                             baja el historial completo. -->
                        <template x-if="movimientos.length > 0">
                            <a :href="u('/api/habitaciones/' + habitacionId + '/movimientos/exportar')"
                               class="ml-auto shrink-0 text-xs font-medium text-blue-600 dark:text-blue-400 hover:underline inline-flex items-center gap-1">
                                <i data-lucide="download" class="w-3.5 h-3.5"></i> Excel
                            </a>
                        </template>
                    </div>
                    <template x-if="movimientos.length === 0">
                        <p class="px-4 py-4 text-sm text-gray-500 dark:text-gray-400">Esta habitación aún no registra movimientos.</p>
                    </template>
                    <template x-if="movimientos.length > 0">
                        <ul>
                            <template x-for="m in movimientos" :key="m.id">
                                <li class="px-4 py-3 border-b border-gray-100 dark:border-gray-700/60 last:border-b-0">
                                    <div class="flex items-center justify-between gap-2">
                                        <!-- Mensaje de Recepción (tipo 'nota'): el texto quedó en audit_log aunque
                                             la nota ya se haya borrado sola de la ficha al completar. -->
                                        <template x-if="m.tipo === 'nota'">
                                            <p class="text-sm text-gray-900 dark:text-gray-100 flex items-center gap-1.5 min-w-0">
                                                <i data-lucide="sticky-note" class="w-3.5 h-3.5 text-blue-600 dark:text-blue-400 flex-shrink-0"></i>
                                                <span class="truncate" x-text="m.mensaje"></span>
                                            </p>
                                        </template>
                                        <template x-if="m.tipo !== 'nota'">
                                            <p class="text-sm flex items-center gap-1.5 flex-wrap">
                                                <span x-html="badgeEstado(m.desde)"></span>
                                                <i data-lucide="arrow-right" class="w-3 h-3 text-gray-400"></i>
                                                <span x-html="badgeEstado(m.hasta)"></span>
                                            </p>
                                        </template>
                                        <span class="text-xs text-gray-500 dark:text-gray-400 flex-shrink-0" x-text="fechaHistorial(m.created_at)"></span>
                                    </div>
                                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1"
                                       x-text="m.usuario_nombre || 'Automático (sync Cloudbeds / cron)'"></p>
                                </li>
                            </template>
                        </ul>
                    </template>
                </div>
            </template>

            <!-- Reportar un problema: visible en cualquier estado de la habitación
                 (no solo mientras se limpia — un problema puede notarse en una ya terminada). -->
            <template x-if="puedeReportar">
                <button type="button" @click="reportarProblema()" data-tour="hab.reportar"
                        class="w-full min-h-[52px] inline-flex items-center justify-center gap-2 px-4 py-2
                               bg-white dark:bg-gray-800 border border-gray-300 dark:border-gray-600
                               text-gray-700 dark:text-gray-200 rounded-xl font-medium text-sm
                               hover:bg-gray-50 dark:hover:bg-gray-700 transition">
                    <i data-lucide="alert-triangle" class="w-5 h-5 text-amber-500"></i>
                    Reportar un problema
                </button>
            </template>

            <!-- Modal "No puedo terminar ahora" -->
            <div x-show="mostrarSaltar" x-cloak
                 class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50"
                 @click.self="cerrarSaltar()">
                <div class="bg-white dark:bg-gray-800 rounded-xl max-w-sm w-full p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">No puedo terminar ahora</h3>
                    <p class="text-sm text-gray-600 dark:text-gray-400 mb-4">
                        Elige un motivo. Se avisará a tu supervisora y esta habitación volverá más adelante a tu lista.
                        <span class="block mt-1 text-amber-700 dark:text-amber-400">Se perderá lo que ya marcaste aquí: al retomarla, empiezas de cero.</span>
                    </p>
                    <!-- v7.3 (gerencia, 10/10/2026): los motivos salen de la lista «saltar» (Ajustes → Checklists y listas), sin texto libre. -->
                    <template x-if="cargandoMotivosSaltar && motivosSaltar.length === 0">
                        <p class="text-sm text-gray-500 dark:text-gray-400 mb-4">Cargando motivos...</p>
                    </template>
                    <template x-if="errorMotivosSaltar">
                        <p class="text-sm text-red-600 dark:text-red-400 mb-4" x-text="errorMotivosSaltar"></p>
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
                    <div class="flex gap-3">
                        <button @click="cerrarSaltar()"
                                class="flex-1 min-h-[44px] px-4 py-2 bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-900 dark:text-gray-100 font-medium rounded-lg transition">
                            Cancelar
                        </button>
                        <button @click="saltar()" :disabled="saltando || !motivoSaltarValido"
                                class="flex-1 min-h-[44px] px-4 py-2 bg-amber-600 hover:bg-amber-700 disabled:opacity-50 disabled:cursor-not-allowed text-white font-medium rounded-lg transition">
                            <span x-text="saltando ? 'Enviando...' : 'Confirmar'"></span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Modal confirmación marcar limpia manual (Admin/Supervisora) -->
            <div x-show="mostrarMarcarLimpia" x-cloak
                 class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50"
                 @click.self="mostrarMarcarLimpia = false">
                <div class="bg-white dark:bg-gray-800 rounded-xl max-w-sm w-full p-6 shadow-xl">
                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100 mb-2">¿Marcar como limpia?</h3>
                    <p class="text-sm text-gray-600 dark:text-gray-400 mb-5">
                        Se registrará sin pasar por el checklist y quedará <strong>pendiente de inspección</strong>, igual que una limpieza normal.
                    </p>
                    <div class="flex gap-3">
                        <button @click="mostrarMarcarLimpia = false"
                                class="flex-1 min-h-[44px] px-4 py-2 bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-900 dark:text-gray-100 font-medium rounded-lg transition">
                            Cancelar
                        </button>
                        <button @click="marcarLimpiaManual()" :disabled="marcandoLimpia"
                                class="flex-1 min-h-[44px] px-4 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white font-medium rounded-lg transition">
                            <span x-text="marcandoLimpia ? 'Guardando...' : 'Confirmar'"></span>
                        </button>
                    </div>
                </div>
            </div>

        </main>
    </template>
</div>

<script>
function habitacionDetalleApp(habitacionId, usuarioId) {
    return {
        habitacionId: habitacionId,
        usuarioId: usuarioId,

        habitacion: null,
        ejecucion: null,
        items: [],
        // Re-limpieza de un rechazo: { comentario, auditor_nombre, items } o null (v6.21).
        rechazo: null,
        progreso: { marcados: 0, total: 0, porcentaje: 0, obligatorios_total: 0, obligatorios_marcados: 0, obligatorios_pendientes: 0 },
        estaAsignada: false,
        asignandome: false,
        puedeVerTodas: false,
        puedeAsignar: false,
        puedeVerHistorial: false,
        puedeReportar: false,
        puedeMarcarLimpia: false,
        puedeSincronizar: false,
        puedeAgregarNota: false,
        editandoNota: false,
        notaElegidas: [],     // ids elegidos de la lista «nota_recepcion» (v7.4)
        mensajesNota: [],     // [{id, nombre}] desde /api/listas/nota_recepcion
        cargandoMensajes: false,
        errorMensajes: '',
        notaEnviando: false,
        historial: [],
        movimientos: [],

        cargando: false,
        error: null,
        iniciando: false,
        sincronizando: false,
        completando: false,
        mostrarSaltar: false,
        saltando: false,
        mostrarMarcarLimpia: false,
        marcandoLimpia: false,
        motivoSaltar: null, // id de la opción elegida (lista «saltar», v7.3)
        motivosSaltar: [],  // [{id, nombre}] desde /api/listas/saltar, al abrir la ventana
        cargandoMotivosSaltar: false,
        errorMotivosSaltar: '',
        sinConexion: !navigator.onLine,
        cola: [],
        avisoSabanasAgregadas: false, // v7.28: se sumó un cambio de sábanas a la limpieza en curso
        errorPermanente: false,
        _procesandoCola: false,

        // 'rechazada' NO es un estado cerrado: el mismo trabajador puede reabrirla y
        // volver a cerrarla (iniciarEjecucion() la acepta igual que 'sucia'). Solo
        // aprobada/aprobada_con_observacion son historia inmutable.
        get esAuditada() {
            if (!this.habitacion) return false;
            var e = this.habitacion.estado;
            return e === 'aprobada' || e === 'aprobada_con_observacion';
        },

        get puedeEditar() {
            if (!this.habitacion || !this.ejecucion) return false;
            return this.habitacion.estado === 'en_progreso'
                && this.estaAsignada
                && this.ejecucion.estado === 'en_progreso';
        },

        get colaKey() {
            return this.ejecucion ? ('checklist_queue_' + this.ejecucion.id) : null;
        },

        // true si el "completar" está encolado esperando reintento (ver completar()
        // y encolarCompletar()) — evita que el trabajador dispare otro POST mientras
        // el pendiente se reintenta solo.
        get completarPendiente() {
            return this.cola.some(function (c) { return c.tipo === 'completar'; });
        },

        get colaTextoBanner() {
            if (this.completarPendiente) return 'Confirmando que terminaste la habitación...';
            return 'Sincronizando ' + this.cola.length + ' ' + (this.cola.length === 1 ? 'cambio' : 'cambios') + '...';
        },

        get motivoSaltarValido() {
            return this.motivoSaltar !== null;
        },

        // Badges de ocupación y código de Cloudbeds: versión compartida en app.js
        // (la misma que usan Habitaciones y la bandeja de Inspección).
        badgeOcupacion(fs) {
            return htmlBadgeOcupacion(fs);
        },

        badgeCodigoRoomName(nombreCompleto) {
            return htmlBadgeCodigoRoomName(nombreCompleto);
        },

        // YYYY-MM-DD (cb_arrival_date/cb_departure_date) → DD/MM/YYYY, sin pasar por Date():
        // son fechas sin hora, y Date() las interpreta en UTC — con la noche de Chile en UTC-3/-4
        // eso corre el día mostrado. Se parsea el string tal cual.
        fechaCorta(iso) {
            if (!iso) return '';
            var p = String(iso).split('-');
            if (p.length !== 3) return iso;
            return p[2] + '/' + p[1] + '/' + p[0];
        },

        // «Re-limpiar» (v7): abre la ventana compartida (componentes/modal-relimpiar-entrega.php).
        abrirRelimpiar() {
            var h = this.habitacion;
            if (!h || !h.revision_entrega) return;
            window.dispatchEvent(new CustomEvent('abrir-relimpiar-entrega', {
                detail: { revision: h.revision_entrega, habitacion: { id: h.id, numero: h.numero, hotel_codigo: h.hotel_codigo } }
            }));
        },

        // Pie de la tarjeta de la inspección pre-entrega: «Hoy 14:32 · Carla P.» si fue hoy, o
        // «Última revisión: 02/10 18:10 · Carla P.» si es de otro día (fecha chilena DD/MM).
        // «Hoy» = la fecha de Santiago (hoyServidor), no la del dispositivo.
        textoRevisionEntrega(rev) {
            if (!rev) return '';
            var hoy = window.hoyServidor();
            var p = String(rev.fecha_local || '').split('-');
            var cuando = rev.fecha_local === hoy
                ? 'Hoy ' + rev.hora_local
                : 'Última revisión: ' + (p.length === 3 ? p[2] + '/' + p[1] : rev.fecha_local) + ' ' + rev.hora_local;
            return cuando + ' · ' + (rev.usuario_nombre || '');
        },

        // Antigüedad del dato de ocupación de Cloudbeds (cb_ocupacion_sync_at), para que
        // la trabajadora sepa si vale la pena tocar "Actualizar ahora" antes de entrar.
        get textoUltimaSync() {
            if (!this.habitacion || !this.habitacion.cb_ocupacion_sync_at) return null;
            var ms = Date.now() - new Date(this.habitacion.cb_ocupacion_sync_at).getTime();
            if (isNaN(ms) || ms < 0) return null;
            var min = Math.floor(ms / 60000);
            if (min < 1) return 'Cloudbeds actualizado hace instantes.';
            if (min < 60) return 'Cloudbeds actualizado hace ' + min + ' min.';
            var horas = Math.floor(min / 60);
            return 'Cloudbeds actualizado hace ' + horas + (horas === 1 ? ' hora.' : ' horas.');
        },

        async cargar() {
            this.cargando = true;
            this.error = null;

            // Verificar permiso ver_todas y asignación
            try {
                var yo = Alpine.store('auth');
                // El store carga los permisos con un fetch async apenas arranca la página —
                // sin este await, esto corre casi siempre ANTES de que termine, y los 7
                // permisos de abajo quedan pegados en false para toda la vista (afectaba a
                // cualquier cuenta, no solo trabajador). Mismo patrón que auditoria-detalle.php
                // y tickets.php.
                if (yo && !yo.cargado) {
                    await yo.cargar();
                }
                if (yo && yo.cargado) {
                    this.puedeVerTodas = yo.tienePermiso('habitaciones.ver_todas');
                    this.puedeAsignar = yo.tienePermiso('asignaciones.asignar_manual');
                    this.puedeVerHistorial = yo.tienePermiso('habitaciones.ver_historial');
                    this.puedeReportar = yo.tienePermiso('tickets.crear');
                    this.puedeMarcarLimpia = yo.tienePermiso('habitaciones.marcar_limpia_manual');
                    this.puedeSincronizar = yo.tienePermiso('cloudbeds.forzar_sincronizacion');
                    this.puedeAgregarNota = yo.tienePermiso('habitaciones.agregar_nota');
                }

                var r1 = await apiFetch('/api/habitaciones/' + this.habitacionId);
                if (!r1 || !r1.ok) {
                    this.error = (r1 && r1.error && r1.error.mensaje) || 'No encontrada.';
                    return;
                }
                this.habitacion = r1.data.habitacion;

                // Consultar cola del trabajador para saber si está asignada
                var r2 = await apiFetch('/api/usuarios/' + this.usuarioId + '/cola');
                if (r2 && r2.ok) {
                    var ids = (r2.data.cola || []).map(function (a) { return a.habitacion_id; });
                    this.estaAsignada = ids.indexOf(this.habitacion.id) !== -1;
                }

                // Sólo el trabajador asignado carga el checklist editable
                // (el backend de iniciar es idempotente y retorna la ejecución existente si ya hay una).
                if (this.habitacion.estado === 'en_progreso' && this.estaAsignada) {
                    await this.cargarEjecucion();
                }

                // Historial de limpiezas: la autoridad es el backend (403 si el rol
                // no tiene habitaciones.ver_historial). No podemos depender solo del
                // store de auth: puede no haber terminado de cargar en este punto.
                // Si el store YA cargó y dice que no hay permiso, ni intentamos.
                var stAuth = Alpine.store('auth');
                var intentarHistorial = !(stAuth && stAuth.cargado)
                    || stAuth.tienePermiso('habitaciones.ver_historial');
                if (intentarHistorial) {
                    try {
                        var rHist = await apiFetch('/api/habitaciones/' + this.habitacionId + '/historial');
                        if (rHist && rHist.ok) {
                            this.historial = rHist.data.historial || [];
                            this.puedeVerHistorial = true;
                        }
                    } catch (e) { /* sección opcional: sin historial no se rompe la página */ }

                    // Historial de movimientos (cambios de estado manuales/automáticos):
                    // mismo permiso que el historial de limpiezas, mismo criterio de "opcional".
                    try {
                        var rMov = await apiFetch('/api/habitaciones/' + this.habitacionId + '/movimientos');
                        if (rMov && rMov.ok) {
                            this.movimientos = rMov.data.movimientos || [];
                        }
                    } catch (e) { /* sección opcional: sin movimientos no se rompe la página */ }
                }

                // Cargar cola offline
                this.cargarColaLocal();
                if (this.cola.length > 0 && !this.sinConexion) {
                    this.procesarCola();
                }
            } catch (e) {
                this.error = 'No pudimos conectar con el servidor.';
            } finally {
                this.cargando = false;
                this.$nextTick(function () { lucide.createIcons(); });
            }
        },

        async cargarEjecucion() {
            // El backend de /iniciar es idempotente: si ya hay una ejecución 'en_progreso' para la habitación
            // + asignación del trabajador, la retorna sin efectos colaterales.
            try {
                var rPost = await apiPost('/api/habitaciones/' + this.habitacionId + '/iniciar', {});
                if (rPost && rPost.ok && rPost.data && rPost.data.ejecucion) {
                    var ejecId = rPost.data.ejecucion.id;
                    var rEjec = await apiFetch('/api/ejecuciones/' + ejecId);
                    if (rEjec && rEjec.ok) {
                        this.ejecucion = rEjec.data.ejecucion;
                        this.rechazo = rEjec.data.rechazo || null;
                        this.items = (rEjec.data.items || []).map(function (it) {
                            it._guardando = false;
                            it._error = null;
                            return it;
                        });
                        this.progreso = rEjec.data.progreso;
                    }
                }
            } catch (e) {
                // Silencioso — checklist no disponible para este rol/estado.
            }
        },

        // v7.5: asignarse la habitación de prueba para hoy (la deja sucia si estaba aprobada o rechazada).
        async asignarmePrueba() {
            if (this.asignandome) return;
            this.asignandome = true;
            try {
                var json = await apiPost('/api/asignaciones', {
                    habitacion_ids: [this.habitacionId],
                    usuario_id: this.usuarioId,
                    fecha: window.hoyServidor()
                });
                if (!json || !json.ok) {
                    alert((json && json.error && json.error.mensaje) || 'No pudimos asignártela.');
                }
                await this.cargar();
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.asignandome = false;
            }
        },

        async iniciar() {
            if (this.iniciando) return;
            this.iniciando = true;
            try {
                var json = await apiPost('/api/habitaciones/' + this.habitacionId + '/iniciar', {});
                if (json && json.ok) {
                    await this.cargar();
                } else {
                    alert((json && json.error && json.error.mensaje) || 'No pudimos iniciar.');
                    // La pantalla puede estar mostrando datos viejos —el sync pudo aprobar la
                    // pieza mientras estaba abierta—, así que se recarga: si ya no se puede
                    // empezar, el botón desaparece en vez de quedar ahí invitando a apretarlo
                    // de nuevo. Caso real del 23/09/2026.
                    await this.cargar();
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.iniciando = false;
            }
        },

        reportarProblema() {
            // Mismo contrato que home-trabajador.php: modal-ticket-nuevo.php (incluido
            // globalmente en layout.php) escucha este evento y precarga la habitación. Van
            // también el hotel y el número: sin ellos el modal de un trabajador quedaba sin
            // hotel (no puede leer /api/habitaciones) y no dejaba enviar.
            var h = this.habitacion || {};
            window.dispatchEvent(new CustomEvent('abrir-modal-ticket', { detail: {
                habitacionId: this.habitacionId,
                habitacionNumero: h.numero || null,
                hotelId: h.hotel_id != null ? Number(h.hotel_id) : null,
                hotelCodigo: h.hotel_codigo || null,
            } }));
        },

        // Trae desde Cloudbeds el estado (ocupación incluida) de todas las habitaciones
        // del hotel y recarga esta pieza. Mismo endpoint que "Sincronizar ahora" en
        // /habitaciones; el servidor limita a 1 llamada cada 3 min por usuario (429 con
        // mensaje de espera si se excede). Requiere cloudbeds.forzar_sincronizacion
        // (el botón ya viene oculto sin el permiso; el endpoint también lo exige).
        async sincronizarAhora() {
            if (this.sincronizando) return;
            this.sincronizando = true;
            try {
                var r = await apiPost('/api/cloudbeds/sync', {});
                if (r.ok) {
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

        abrirNota() {
            this.editandoNota = true;
            this.notaElegidas = [];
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
            var i = this.notaElegidas.indexOf(id);
            if (i === -1) this.notaElegidas.push(id);
            else this.notaElegidas.splice(i, 1);
        },

        async guardarNota() {
            if (this.notaElegidas.length === 0 || this.notaEnviando) return;
            this.notaEnviando = true;
            try {
                var r = await apiPost('/api/habitaciones/' + this.habitacionId + '/nota', { opcion_ids: this.notaElegidas.slice() });
                if (r && r.ok) {
                    this.habitacion.nota_recepcion = r.data.habitacion.nota_recepcion;
                    this.editandoNota = false;
                } else {
                    alert((r && r.error && r.error.mensaje) || 'No pudimos guardar la nota.');
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.notaEnviando = false;
            }
        },

        async quitarNota() {
            if (this.notaEnviando) return;
            if (!confirm('¿Quitar la nota de esta habitación?')) return;
            this.notaEnviando = true;
            try {
                var r = await apiFetch('/api/habitaciones/' + this.habitacionId + '/nota', { method: 'DELETE' });
                if (r && r.ok) {
                    this.habitacion.nota_recepcion = null;
                } else {
                    alert((r && r.error && r.error.mensaje) || 'No pudimos quitar la nota.');
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.notaEnviando = false;
            }
        },

        async marcarLimpiaManual() {
            if (this.marcandoLimpia) return;
            this.marcandoLimpia = true;
            try {
                var json = await apiPost('/api/habitaciones/' + this.habitacionId + '/marcar-limpia', {});
                if (json && json.ok) {
                    this.mostrarMarcarLimpia = false;
                    await this.cargar();
                } else {
                    alert((json && json.error && json.error.mensaje) || 'No pudimos marcarla como limpia.');
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.marcandoLimpia = false;
            }
        },

        esHeredado(item) {
            // Ítem ya limpiado por otro trabajador en un intento previo (re-limpieza): solo lectura.
            return item.marcado == 1 && item.marcado_por && Number(item.marcado_por) !== Number(this.usuarioId);
        },

        // Fila del checklist: la que desmarcó la supervisora va en rojo mientras falte volver a
        // hacerla (v6.21); al marcarla queda como las demás, con la etiqueta roja.
        claseFilaItem(item) {
            var borde = item.es_extra == 1 ? 'border-l-4 !border-l-amber-500 ' : ''; // v7.27: los extras se notan al mirar rápido
            var pendienteRechazado = item.rechazado_por_supervisora == 1 && item.marcado != 1;
            if (pendienteRechazado) {
                return borde + 'bg-red-50 dark:bg-red-900/20 '
                    + (this.puedeEditar ? 'cursor-pointer hover:bg-red-100 dark:hover:bg-red-900/30' : 'cursor-default');
            }
            return borde + (this.puedeEditar ? 'cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700/50' : 'cursor-default');
        },

        toggleItem(item, nuevoValor) {
            if (!this.puedeEditar || this.esHeredado(item)) return;
            // Optimistic update
            var previo = item.marcado == 1;
            item.marcado = nuevoValor ? 1 : 0;
            item._error = null;

            // Recalcular progreso local (estimación)
            this.recalcularProgresoLocal();

            // Enviar o encolar
            if (this.sinConexion) {
                this.encolarMarca(item.id, nuevoValor);
                return;
            }

            item._guardando = true;
            this.enviarMarca(item.id, nuevoValor).then((exito) => {
                item._guardando = false;
                if (!exito) {
                    // Rollback
                    item.marcado = previo ? 1 : 0;
                    item._error = 'No se guardó';
                    this.recalcularProgresoLocal();
                    this.encolarMarca(item.id, nuevoValor);
                }
            });
        },

        async enviarMarca(itemId, marcado) {
            try {
                var json = await apiPut(
                    '/api/ejecuciones/' + this.ejecucion.id + '/items/' + itemId,
                    { marcado: !!marcado }
                );
                if (json && json.ok) {
                    this.progreso = json.data.progreso;
                    return true;
                }
                return false;
            } catch (e) {
                return false;
            }
        },

        recalcularProgresoLocal() {
            var marcados = 0, obligMarcados = 0, obligTotal = 0, total = 0;
            this.items.forEach(function (it) {
                total++;
                if (it.obligatorio == 1) obligTotal++;
                if (it.marcado == 1) {
                    marcados++;
                    if (it.obligatorio == 1) obligMarcados++;
                }
            });
            this.progreso = {
                marcados: marcados,
                total: total,
                porcentaje: total === 0 ? 0 : Math.round(marcados * 100 / total),
                obligatorios_total: obligTotal,
                obligatorios_marcados: obligMarcados,
                obligatorios_pendientes: obligTotal - obligMarcados
            };
        },

        // --- Cola offline ---

        cargarColaLocal() {
            if (!this.colaKey) return;
            var raw = localStorage.getItem(this.colaKey);
            this.cola = raw ? (JSON.parse(raw) || []) : [];
        },

        guardarColaLocal() {
            if (!this.colaKey) return;
            if (this.cola.length === 0) {
                localStorage.removeItem(this.colaKey);
            } else {
                localStorage.setItem(this.colaKey, JSON.stringify(this.cola));
            }
        },

        encolarMarca(itemId, marcado) {
            // Dedupe: remover entradas previas para el mismo item
            this.cola = this.cola.filter(function (c) { return c.item_id !== itemId; });
            this.cola.push({
                tipo: 'item',
                item_id: itemId,
                marcado: !!marcado,
                timestamp_local: new Date().toISOString(),
                intentos: 0
            });
            this.guardarColaLocal();
        },

        encolarCompletar() {
            // Dedupe: solo puede haber un "completar" pendiente por ejecución.
            this.cola = this.cola.filter(function (c) { return c.tipo !== 'completar'; });
            this.cola.push({
                tipo: 'completar',
                timestamp_local: new Date().toISOString(),
                intentos: 0
            });
            this.guardarColaLocal();
        },

        // v7.28.1: distingue «el servidor dijo que no» de «no hubo respuesta». Si al reintentar el «terminar» de la
        // cola el servidor responde CHECKLIST_INCOMPLETO (p. ej. le sumaron un cambio de sábanas mientras no había
        // señal), reintentarlo no sirve: hay que marcar el ítem que falta.
        async enviarCompletar() {
            try {
                var json = await apiPost('/api/habitaciones/' + this.habitacionId + '/completar', {});
                if (json && json.ok) return { estado: 'ok' };
                if (json && json.error && json.error.codigo === 'CHECKLIST_INCOMPLETO') {
                    return { estado: 'rechazado', mensaje: json.error.mensaje };
                }
                return { estado: 'sin_respuesta' };
            } catch (e) {
                return { estado: 'sin_respuesta' };
            }
        },

        async procesarCola() {
            if (this._procesandoCola || this.cola.length === 0 || this.sinConexion || !this.ejecucion) return;
            this._procesandoCola = true;
            this.errorPermanente = false;

            // v7.28.1: primero las marcas y al final el «terminar», y este solo si ya no queda ninguna marca en la cola.
            // Si una marca falló en esta vuelta, el servidor diría «faltan ítems» por esa marca (no por un cambio de
            // sábanas) y el «terminar» se sacaría de la cola por error: se queda esperando la próxima vuelta.
            var pendientes = this.cola.slice().sort(function (a, b) {
                return (a.tipo === 'completar' ? 1 : 0) - (b.tipo === 'completar' ? 1 : 0);
            });
            for (var i = 0; i < pendientes.length; i++) {
                var entrada = pendientes[i];
                var tipo = entrada.tipo || 'item';
                if (tipo === 'completar' && this.cola.some(function (c) { return c.tipo !== 'completar'; })) {
                    continue;
                }
                var resultado = tipo === 'completar' ? await this.enviarCompletar() : null;
                var exito = tipo === 'completar'
                    ? resultado.estado === 'ok'
                    : await this.enviarMarca(entrada.item_id, entrada.marcado);

                if (resultado && resultado.estado === 'rechazado') {
                    // v7.28.1: el «terminar» sale de la cola (deja de decir «Confirmando...»), se relee el
                    // checklist (trae el ítem de sábanas y su aviso) y se muestra el motivo.
                    this.cola = this.cola.filter(function (c) { return c.timestamp_local !== entrada.timestamp_local; });
                    this.guardarColaLocal();
                    await this.refrescarChecklist();
                    await this.$nextTick();
                    alert(resultado.mensaje || 'No pudimos completar.');
                    continue;
                }

                if (exito) {
                    // Quitar de la cola real
                    this.cola = this.cola.filter(function (c) { return c.timestamp_local !== entrada.timestamp_local; });
                    this.guardarColaLocal();
                    if (tipo === 'completar') {
                        // Recién confirmada por el servidor: ahora sí se navega.
                        window.location.href = u('/home');
                        return;
                    }
                } else {
                    // Incrementar intentos
                    var idx = this.cola.findIndex(function (c) { return c.timestamp_local === entrada.timestamp_local; });
                    if (idx !== -1) {
                        this.cola[idx].intentos = (this.cola[idx].intentos || 0) + 1;
                        if (this.cola[idx].intentos >= 3) {
                            this.errorPermanente = true;
                            this.cola.splice(idx, 1);
                        }
                    }
                    this.guardarColaLocal();
                    // Backoff simple antes de seguir
                    await new Promise(function (r) { setTimeout(r, 1000); });
                }
            }
            this._procesandoCola = false;
        },

        iniciarListeners() {
            var self = this;
            window.addEventListener('online', function () {
                self.sinConexion = false;
                self.procesarCola();
            });
            window.addEventListener('offline', function () {
                self.sinConexion = true;
            });
            // v7.28: Supervisora o Recepción pueden sumar un cambio de sábanas a la limpieza en curso. Se revisa al
            // volver a la app y cada minuto; el aviso push lleva a esta misma pantalla.
            document.addEventListener('visibilitychange', function () {
                if (document.visibilityState === 'visible') self.refrescarChecklist();
            });
            setInterval(function () {
                if (document.visibilityState === 'visible') self.refrescarChecklist();
            }, 60000);
        },

        // v7.28: relee la limpieza en curso; si ahora lleva cambio de sábanas, trae el ítem nuevo y avisa. Solo con la
        // cola local vacía y nada guardándose, para no pisar marcas que todavía no llegan al servidor.
        async refrescarChecklist() {
            if (!this.ejecucion || !this.puedeEditar || this.sinConexion || this.completando || this.cola.length > 0) return;
            if (this.items.some(function (it) { return it._guardando; })) return;
            try {
                var r = await apiFetch('/api/ejecuciones/' + this.ejecucion.id);
                if (!r || !r.ok || !r.data || !r.data.ejecucion) return;
                var antes = !!this.ejecucion.con_cambio_sabanas;
                var ahora = !!r.data.ejecucion.con_cambio_sabanas;
                // Mientras esperaba pudo tocarse un ítem: si algo se está guardando, se reintenta en el próximo minuto.
                if (antes === ahora || this.cola.length > 0 || this.completando
                    || this.items.some(function (it) { return it._guardando; })) return;
                this.ejecucion = r.data.ejecucion;
                this.items = (r.data.items || []).map(function (it) { it._guardando = false; it._error = null; return it; });
                this.progreso = r.data.progreso;
                this.avisoSabanasAgregadas = ahora;
                this.$nextTick(function () { lucide.createIcons(); });
            } catch (e) {
                // Sin señal: se vuelve a intentar en el próximo minuto.
            }
        },

        // «Habitación terminada» termina al tiro, sin ventana de confirmación (v7.10.1, pedido de
        // Nicolás del 18/10/2026): el botón solo se prende con todo lo obligatorio marcado.
        terminar() {
            if (this.progreso.obligatorios_pendientes > 0) return;
            this.completar();
        },

        async completar() {
            if (this.completando) return;
            this.completando = true;
            try {
                var json = await apiPost('/api/habitaciones/' + this.habitacionId + '/completar', {});
                if (json && json.ok) {
                    window.location.href = u('/home');
                    return;
                }
                // Rechazo real del servidor (ej. checklist incompleto): sí hay que avisar.
                // v7.28: si faltan ítems puede ser que se haya sumado el cambio de sábanas: se relee el checklist.
                if (json && json.error && json.error.codigo === 'CHECKLIST_INCOMPLETO') {
                    this.completando = false;
                    await this.refrescarChecklist();
                }
                alert((json && json.error && json.error.mensaje) || 'No pudimos completar.');
            } catch (e) {
                // Falla de red/timeout, no un rechazo del servidor — el POST puede haber
                // llegado igual (completar() es idempotente en el backend, ver
                // ChecklistService::ultimaEjecucionCompletadaPorUsuario). En vez de un
                // alert() que bloquea y desanima al trabajador, se encola y se reintenta
                // solo; el aviso queda en el banner de "Confirmando..." en vez de un error.
                this.encolarCompletar();
                this.procesarCola();
            } finally {
                this.completando = false;
            }
        },

        abrirSaltar() {
            this.mostrarSaltar = true;
            this.motivoSaltar = null;
            if (this.motivosSaltar.length === 0) this.cargarMotivosSaltar();
        },

        async cargarMotivosSaltar() {
            this.cargandoMotivosSaltar = true;
            this.errorMotivosSaltar = '';
            try {
                var r = await apiFetch('/api/listas/saltar');
                if (r && r.ok) {
                    this.motivosSaltar = r.data.opciones || [];
                } else {
                    this.errorMotivosSaltar = (r && r.error && r.error.mensaje) || 'No pudimos cargar los motivos.';
                }
            } catch (e) {
                this.errorMotivosSaltar = 'No pudimos cargar los motivos, revisa tu conexión.';
            } finally {
                this.cargandoMotivosSaltar = false;
            }
        },

        cerrarSaltar() {
            this.mostrarSaltar = false;
            this.motivoSaltar = null;
        },

        async saltar() {
            if (this.saltando || !this.motivoSaltarValido) return;
            this.saltando = true;
            try {
                // Si todavía está 'sucia' (el botón "No puedo entrar ahora" se abrió sin
                // pasar por "Comenzar limpieza"), /saltar no tiene ejecución que saltar —
                // primero hay que abrirla con /iniciar (idempotente). Mismo patrón que
                // home-trabajador.php::confirmarSaltar(): mismo backend, misma regla de
                // negocio, sin duplicar lógica.
                if (this.habitacion.estado !== 'en_progreso') {
                    var rIniciar = await apiPost('/api/habitaciones/' + this.habitacionId + '/iniciar', {});
                    if (!rIniciar || !rIniciar.ok) {
                        alert((rIniciar && rIniciar.error && rIniciar.error.mensaje) || 'No pudimos abrir la habitación.');
                        return;
                    }
                }
                var json = await apiPost('/api/habitaciones/' + this.habitacionId + '/saltar', { opcion_id: this.motivoSaltar });
                if (json && json.ok) {
                    this.mostrarSaltar = false;
                    window.location.href = u('/home');
                } else {
                    alert((json && json.error && json.error.mensaje) || 'No pudimos registrar el salto.');
                }
            } catch (e) {
                alert('No pudimos conectar con el servidor.');
            } finally {
                this.saltando = false;
            }
        },

        badgeEstado(estado) {
            // 'aprobada_con_observacion' se muestra como "Aprobada" a secas para el
            // trabajador (no debe distinguirla de una aprobada normal — filosofía sin
            // ansiedad). Solo quien tiene 'habitaciones.ver_todas' (supervisora/auditor)
            // ve la distinción "c/obs.". Ver CLAUDE.md y docs/auditoria.md.
            var textoConObs = this.puedeVerTodas ? 'Aprobada c/obs.' : 'Aprobada';
            var textoAuto = this.puedeVerTodas ? 'Aprobada auto.' : 'Aprobada';
            // Colores por estado: clases semánticas .chip-estado-* (editables en Ajustes → Colores).
            var configs = {
                'sucia': { texto: 'Pendiente', clase: 'chip-estado-sucia' },
                'en_progreso': { texto: 'En progreso', clase: 'chip-estado-en_progreso' },
                'completada_pendiente_auditoria': { texto: 'Por inspeccionar', clase: 'chip-estado-completada_pendiente_auditoria' },
                'aprobada': { texto: 'Aprobada', clase: 'chip-estado-aprobada' },
                'aprobada_con_observacion': { texto: textoConObs, clase: 'chip-estado-aprobada_con_observacion' },
                'aprobada_automatica': { texto: textoAuto, clase: 'chip-estado-aprobada_automatica' },
                'rechazada': { texto: 'Rechazada', clase: 'chip-estado-rechazada' }
            };
            var c = configs[estado] || { texto: estado, clase: 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200' };
            return '<span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ' + c.clase + '">' + escapeHtml(c.texto) + '</span>';
        },

        // --- Historial de limpiezas ---

        fechaHistorial(ts) {
            // Timestamps ISO-UTC de la BD → fecha/hora local de Chile (DD/MM/YYYY HH:mm)
            if (!ts) return '';
            try {
                var d = new Date(ts);
                return d.toLocaleString('es-CL', {
                    timeZone: 'America/Santiago',
                    day: '2-digit', month: '2-digit', year: 'numeric',
                    hour: '2-digit', minute: '2-digit'
                });
            } catch (e) { return ts; }
        },

        etiquetaHistorial(h) {
            if (h.veredicto === 'aprobado') return 'Aprobada';
            if (h.veredicto === 'aprobado_con_observacion') return 'Aprobada c/obs.';
            if (h.veredicto === 'aprobado_automatico') return 'Aprobada auto.';
            if (h.veredicto === 'sin_inspeccion') return 'No se pudo inspeccionar';
            if (h.veredicto === 'rechazado') return 'Rechazada';
            if (h.estado === 'en_progreso') return 'En progreso';
            if (h.estado === 'completada') return 'Completada';
            return 'Inspeccionada';
        },

        claseHistorial(h) {
            if (h.veredicto === 'rechazado') return 'chip-estado-rechazada';
            // «No se pudo inspeccionar» (v7.11) deja la pieza como el cierre automático: mismo color.
            if (h.veredicto === 'aprobado_automatico' || h.veredicto === 'sin_inspeccion') return 'chip-estado-aprobada_automatica';
            if (h.veredicto) return 'chip-estado-aprobada';
            if (h.estado === 'en_progreso') return 'chip-estado-en_progreso';
            return 'chip-estado-completada_pendiente_auditoria';
        }
    };
}
</script>
