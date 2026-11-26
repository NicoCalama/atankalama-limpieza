<?php
/**
 * Reportes → Operaciones → Tickets (v7.29). Parcial de reportes-operaciones.php con su propio x-data, anidado.
 *
 * - El período y el hotel son de la página: llegan con el evento «filtros-operaciones» (window).
 * - La clasificación (Lugar › Dónde › Qué pasó, en cascada) es de acá: después de cada carga se la devuelve a la
 *   página con «clasificacion-tickets», para el Excel. El servidor la valida y la devuelve normalizada.
 * - Datos: GET /api/reportes/tickets (TicketsReporteService::reporte). Permiso: reportes.ver_tickets.
 * - «Por persona» (R5 y R6) solo se dibuja con $puedePersonas (reportes.ver_tickets_personas); el servidor manda
 *   `por_persona` = null a quien no lo tiene, así que el permiso manda en los dos lados.
 * - Los nombres de hoteles, opciones, piezas y áreas se editan en la app: van siempre con x-text, nunca como HTML
 *   (lo vigila SinHtmlCrudoV729Test). Los íconos dentro de x-if/x-for son SVG en línea (Lucide no llega ahí).
 */
?>
<div x-data="reportesTickets()" @filtros-operaciones.window="recibirFiltros($event.detail)" class="space-y-4">

    <!-- Clasificación, en cascada -->
    <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
            <div>
                <label for="tk-rep-lugar" class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Lugar</label>
                <select id="tk-rep-lugar" x-model="lugar" @change="elegirLugar()" :disabled="!datos"
                        class="w-full min-h-[44px] px-3 py-2 text-sm bg-gray-50 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-700 dark:text-gray-200 disabled:opacity-50">
                    <option value="">Todos</option>
                    <template x-for="o in opcionesLugar()" :key="o.clave">
                        <option :value="o.clave" :selected="o.clave === lugar" x-text="o.nombre"></option>
                    </template>
                </select>
            </div>
            <div>
                <label for="tk-rep-donde" class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Dónde</label>
                <select id="tk-rep-donde" x-model="donde" @change="elegirDonde()" :disabled="!lugar || opcionesDonde().length === 0"
                        class="w-full min-h-[44px] px-3 py-2 text-sm bg-gray-50 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-700 dark:text-gray-200 disabled:opacity-50">
                    <option value="">Todos</option>
                    <template x-for="o in opcionesDonde()" :key="o.clave">
                        <option :value="o.clave" :selected="o.clave === donde" x-text="o.nombre"></option>
                    </template>
                </select>
            </div>
            <div>
                <label for="tk-rep-que-paso" class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Qué pasó</label>
                <select id="tk-rep-que-paso" x-model="quePaso" @change="cargar()" :disabled="!donde || opcionesQuePaso().length === 0"
                        class="w-full min-h-[44px] px-3 py-2 text-sm bg-gray-50 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-700 dark:text-gray-200 disabled:opacity-50">
                    <option value="">Todos</option>
                    <template x-for="o in opcionesQuePaso()" :key="o.clave">
                        <option :value="o.clave" :selected="o.clave === quePaso" x-text="o.nombre"></option>
                    </template>
                </select>
            </div>
        </div>
        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
            Las listas de los dos hoteles se juntan por nombre. No incluye la habitación de prueba.
        </p>
    </div>

    <!-- Cargando / error -->
    <template x-if="cargando && !datos">
        <div class="flex flex-col items-center justify-center py-16">
            <span class="w-8 h-8 border-4 border-blue-200 border-t-blue-600 rounded-full animate-spin"></span>
            <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">Cargando...</p>
        </div>
    </template>
    <template x-if="error">
        <div class="p-4 rounded-xl bg-red-50 dark:bg-red-900/30 text-sm text-red-700 dark:text-red-300">
            <p x-text="error"></p>
            <button type="button" @click="cargar()" class="mt-2 min-h-[44px] px-3 rounded-lg bg-white dark:bg-gray-800 border border-red-300 dark:border-red-700 font-medium">Reintentar</button>
        </div>
    </template>

    <template x-if="datos">
        <div class="space-y-4" :class="cargando ? 'opacity-60' : ''">

            <!-- R1 · Resumen -->
            <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Tickets creados</p>
                    <p class="text-3xl font-bold text-gray-900 dark:text-gray-100" x-text="fmtNum(datos.resumen.total)"></p>
                    <p class="text-xs text-gray-500 dark:text-gray-400" x-text="datos.resumen.total > 0 ? 'del ' + fmtCorta(datos.resumen.primera_fecha) + ' al ' + fmtCorta(datos.resumen.ultima_fecha) : 'ninguno en el período'"></p>
                </div>
                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Con cierre</p>
                    <p class="text-3xl font-bold text-gray-900 dark:text-gray-100" x-text="fmtNum(datos.por_hotel.total.con_cierre)"></p>
                    <p class="text-xs text-gray-500 dark:text-gray-400" x-text="fmtPct(datos.por_hotel.total.pct_con_cierre) + ' · resueltos o cerrados'"></p>
                </div>
                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Pendientes</p>
                    <p class="text-3xl font-bold text-gray-900 dark:text-gray-100" x-text="fmtNum(datos.por_hotel.total.pendientes)"></p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">abiertos o en progreso</p>
                </div>
                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
                    <p class="text-xs text-gray-500 dark:text-gray-400">Sin responsable hoy</p>
                    <p class="text-3xl font-bold" :class="datos.resumen.pendientes_sin_responsable_hoy > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-900 dark:text-gray-100'"
                       x-text="fmtNum(datos.resumen.pendientes_sin_responsable_hoy)"></p>
                    <p class="text-xs text-gray-500 dark:text-gray-400">pendientes, foto de hoy (no sigue el período)</p>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <template x-for="e in datos.resumen.por_estado" :key="e.estado">
                    <span class="inline-flex items-center gap-1 px-3 py-1 rounded-full bg-gray-100 dark:bg-gray-700 text-xs text-gray-700 dark:text-gray-200">
                        <span class="font-medium" x-text="e.nombre"></span>
                        <span x-text="fmtNum(e.n) + (e.pct === null ? '' : ' (' + fmtPct(e.pct) + ')')"></span>
                    </span>
                </template>
            </div>
            <ul class="text-xs text-gray-500 dark:text-gray-400 space-y-0.5" x-show="hayAvisos()">
                <li x-show="datos.resumen.avisos.con_cierre_sin_hora > 0"
                    x-text="fmtNum(datos.resumen.avisos.con_cierre_sin_hora) + ' con cierre pero sin hora de cierre (de antes del arreglo): no entran en las horas.'"></li>
                <li x-show="datos.resumen.avisos.clasificacion_anterior > 0"
                    x-text="fmtNum(datos.resumen.avisos.clasificacion_anterior) + ' en «Clasificación anterior» (la lista de antes de la v7.29).'"></li>
                <li x-show="datos.resumen.avisos.sin_clasificar > 0"
                    x-text="fmtNum(datos.resumen.avisos.sin_clasificar) + ' sin clasificar.'"></li>
                <li x-show="datos.resumen.avisos.sin_pieza > 0"
                    x-text="fmtNum(datos.resumen.avisos.sin_pieza) + ' sin pieza ni área (Recepción, otro lugar o de antes).'"></li>
            </ul>

            <!-- Vacío -->
            <template x-if="datos.resumen.total === 0">
                <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-8 text-center">
                    <svg class="w-10 h-10 mx-auto text-gray-300 dark:text-gray-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">No hay tickets en este período con estos filtros.</p>
                </div>
            </template>

            <template x-if="datos.resumen.total > 0">
                <div class="space-y-4">

                    <!-- R2 · Por hotel -->
                    <section class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl overflow-hidden">
                        <h2 class="px-4 py-3 text-sm font-semibold text-gray-900 dark:text-gray-100 border-b border-gray-200 dark:border-gray-700">Por hotel</h2>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 dark:bg-gray-700/50 text-xs text-gray-500 dark:text-gray-400">
                                    <tr>
                                        <th class="px-3 py-2 text-left font-medium">Hotel</th>
                                        <th class="px-3 py-2 text-right font-medium">Creados</th>
                                        <th class="px-3 py-2 text-right font-medium">Con cierre</th>
                                        <th class="px-3 py-2 text-right font-medium">Pendientes</th>
                                        <th class="px-3 py-2 text-right font-medium">% con cierre</th>
                                        <th class="px-3 py-2 text-right font-medium">Horas de cierre</th>
                                        <th class="px-3 py-2 text-right font-medium">Horas a la 1.ª respuesta</th>
                                        <th class="px-3 py-2 text-right font-medium">Sin respuesta</th>
                                        <th class="px-3 py-2 text-right font-medium">Con cierre sin hora</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="h in filasPorHotel()" :key="h.clave">
                                        <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200" :class="h.esTotal ? 'font-semibold bg-gray-50 dark:bg-gray-700/30' : ''">
                                            <td class="px-3 py-2 whitespace-nowrap" x-text="h.nombre"></td>
                                            <td class="px-3 py-2 text-right" x-text="fmtNum(h.creados)"></td>
                                            <td class="px-3 py-2 text-right" x-text="fmtNum(h.con_cierre)"></td>
                                            <td class="px-3 py-2 text-right" x-text="fmtNum(h.pendientes)"></td>
                                            <td class="px-3 py-2 text-right" x-text="fmtPct(h.pct_con_cierre)"></td>
                                            <td class="px-3 py-2 text-right whitespace-nowrap" x-text="conN(h.horas_cierre, h.n_cierre)"></td>
                                            <td class="px-3 py-2 text-right whitespace-nowrap" x-text="conN(h.horas_respuesta, h.n_respuesta)"></td>
                                            <td class="px-3 py-2 text-right" x-text="fmtNum(h.sin_respuesta)"></td>
                                            <td class="px-3 py-2 text-right" x-text="fmtNum(h.con_cierre_sin_hora)"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                        <p class="px-4 py-2 text-xs text-gray-500 dark:text-gray-400 border-t border-gray-100 dark:border-gray-700">
                            Horas promedio desde que se creó, con la cantidad de tickets que entran (n). 1.ª respuesta: un comentario de otra persona o el primer cambio de «abierto»; asignar no cuenta.
                        </p>
                    </section>

                    <!-- R3 · Por lugar (Lugar › Dónde › Qué pasó) -->
                    <section class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl overflow-hidden">
                        <h2 class="px-4 py-3 text-sm font-semibold text-gray-900 dark:text-gray-100 border-b border-gray-200 dark:border-gray-700">
                            Por lugar <span class="font-normal text-gray-500 dark:text-gray-400">· toca un lugar para ver dónde fue</span>
                        </h2>
                        <ul>
                            <template x-for="l in datos.por_lugar" :key="l.clave">
                                <li class="border-t border-gray-100 dark:border-gray-700 first:border-t-0">
                                    <button type="button" @click="alternar('l:' + l.clave)" :disabled="!tieneHijos(l.donde)"
                                            :aria-expanded="abierto('l:' + l.clave) ? 'true' : 'false'"
                                            class="w-full min-h-[52px] px-4 py-2 flex items-center gap-3 text-left hover:bg-gray-50 dark:hover:bg-gray-700/50 disabled:cursor-default">
                                        <span class="flex-1 min-w-0">
                                            <span class="block font-semibold text-gray-900 dark:text-gray-100 break-words" :class="l.especial ? 'italic text-gray-600 dark:text-gray-300' : ''" x-text="l.nombre"></span>
                                            <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="detalleFila(l)"></span>
                                        </span>
                                        <span class="text-right">
                                            <span class="block font-bold text-gray-900 dark:text-gray-100" x-text="fmtNum(l.creados)"></span>
                                            <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="fmtPct(l.pct)"></span>
                                        </span>
                                        <svg x-show="tieneHijos(l.donde)" :class="abierto('l:' + l.clave) ? 'rotate-180' : ''" class="w-4 h-4 text-gray-400 flex-shrink-0 transition-transform" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                                    </button>
                                    <template x-if="abierto('l:' + l.clave)">
                                        <ul class="pb-2">
                                            <template x-for="d in l.donde" :key="d.clave">
                                                <li>
                                                    <button type="button" @click="alternar('d:' + l.clave + '|' + d.clave)" :disabled="!tieneHijos(d.que_paso)"
                                                            :aria-expanded="abierto('d:' + l.clave + '|' + d.clave) ? 'true' : 'false'"
                                                            class="w-full min-h-[44px] pl-8 pr-4 py-1.5 flex items-center gap-3 text-left hover:bg-gray-50 dark:hover:bg-gray-700/50 disabled:cursor-default">
                                                        <span class="flex-1 min-w-0">
                                                            <span class="block text-sm text-gray-800 dark:text-gray-200 break-words" :class="d.especial ? 'italic' : ''" x-text="d.nombre"></span>
                                                            <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="detalleFila(d)"></span>
                                                        </span>
                                                        <span class="text-right text-sm">
                                                            <span class="block font-semibold text-gray-900 dark:text-gray-100" x-text="fmtNum(d.creados)"></span>
                                                            <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="fmtPct(d.pct)"></span>
                                                        </span>
                                                        <svg x-show="tieneHijos(d.que_paso)" :class="abierto('d:' + l.clave + '|' + d.clave) ? 'rotate-180' : ''" class="w-4 h-4 text-gray-400 flex-shrink-0 transition-transform" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                                                        <span x-show="!tieneHijos(d.que_paso)" class="w-4 flex-shrink-0"></span>
                                                    </button>
                                                    <template x-if="abierto('d:' + l.clave + '|' + d.clave)">
                                                        <ul>
                                                            <template x-for="q in d.que_paso" :key="q.clave">
                                                                <li class="min-h-[40px] pl-14 pr-12 py-1 flex items-center gap-3">
                                                                    <span class="flex-1 min-w-0 text-sm text-gray-700 dark:text-gray-300 break-words" :class="q.especial ? 'italic' : ''" x-text="q.nombre"></span>
                                                                    <span class="text-right text-sm">
                                                                        <span class="font-medium text-gray-900 dark:text-gray-100" x-text="fmtNum(q.creados)"></span>
                                                                        <span class="text-xs text-gray-500 dark:text-gray-400" x-text="' · ' + fmtPct(q.pct)"></span>
                                                                    </span>
                                                                </li>
                                                            </template>
                                                        </ul>
                                                    </template>
                                                </li>
                                            </template>
                                        </ul>
                                    </template>
                                </li>
                            </template>
                        </ul>
                        <p class="px-4 py-2 text-xs text-gray-500 dark:text-gray-400 border-t border-gray-100 dark:border-gray-700">
                            El % es sobre el nivel de arriba. «(sin detalle)»: el ticket se reportó sin elegir qué pasó.
                        </p>
                    </section>

                    <!-- R4 · Hotel × lugar (el nivel de abajo del filtro) -->
                    <section class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl overflow-hidden">
                        <h2 class="px-4 py-3 text-sm font-semibold text-gray-900 dark:text-gray-100 border-b border-gray-200 dark:border-gray-700"
                            x-text="'Hotel × ' + nombreNivel(datos.hotel_x_lugar.nivel)"></h2>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 dark:bg-gray-700/50 text-xs text-gray-500 dark:text-gray-400">
                                    <tr>
                                        <th class="px-3 py-2 text-left font-medium sticky left-0 bg-gray-50 dark:bg-gray-800">Hotel</th>
                                        <template x-for="c in datos.hotel_x_lugar.columnas" :key="c.clave">
                                            <th class="px-3 py-2 text-right font-medium min-w-[96px]" x-text="c.nombre"></th>
                                        </template>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="f in datos.hotel_x_lugar.filas" :key="f.hotel_id">
                                        <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200">
                                            <td class="px-3 py-2 whitespace-nowrap font-medium sticky left-0 bg-white dark:bg-gray-800" x-text="f.nombre"></td>
                                            <template x-for="c in datos.hotel_x_lugar.columnas" :key="c.clave">
                                                <td class="px-3 py-2 text-right align-top">
                                                    <span class="block font-semibold" x-text="fmtNum(celda(f, c).creados)"></span>
                                                    <span class="block text-xs text-gray-500 dark:text-gray-400" x-show="celda(f, c).creados > 0"
                                                          x-text="celda(f, c).pocos_datos ? 'pocos datos' : fmtHoras(celda(f, c).horas_cierre)"></span>
                                                </td>
                                            </template>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                        <p class="px-4 py-2 text-xs text-gray-500 dark:text-gray-400 border-t border-gray-100 dark:border-gray-700"
                           x-text="'Tickets y horas promedio de cierre. «Pocos datos»: menos de ' + datos.config.min_muestra + ' tickets con hora de cierre.'"></p>
                    </section>

                    <!-- R7 · Por día -->
                    <section class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl overflow-hidden">
                        <div class="px-4 py-3 flex items-center justify-between gap-2 border-b border-gray-200 dark:border-gray-700">
                            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Por día</h2>
                            <button type="button" @click="verTablaDias = !verTablaDias" class="min-h-[44px] px-3 text-sm font-medium text-blue-700 dark:text-blue-300"
                                    x-text="verTablaDias ? 'Ver gráfico' : 'Ver tabla'"></button>
                        </div>
                        <div x-show="!verTablaDias" class="p-4">
                            <div class="h-40 flex items-end" :class="datos.por_dia.dias.length > 120 ? '' : 'gap-px'" role="img" :aria-label="fmtNum(datos.resumen.total) + ' tickets en ' + datos.por_dia.dias.length + ' días'">
                                <template x-for="d in datos.por_dia.dias" :key="d.fecha">
                                    <div class="flex-1 min-w-0 h-full flex flex-col justify-end" :title="tituloDia(d)">
                                        <div class="w-full flex flex-col-reverse rounded-t-sm overflow-hidden" :style="'height:' + alturaDia(d) + '%'">
                                            <template x-for="(n, i) in d.por_hotel" :key="i">
                                                <div class="w-full" :style="'height:' + (d.total > 0 ? n / d.total * 100 : 0) + '%;background-color:' + colorHotel(datos.hoteles[i].codigo)"></div>
                                            </template>
                                        </div>
                                    </div>
                                </template>
                            </div>
                            <div class="mt-1 flex justify-between text-xs text-gray-500 dark:text-gray-400">
                                <span x-text="fmtCorta(datos.filtros.desde)"></span>
                                <span x-text="'máx. ' + fmtNum(datos.por_dia.max) + ' por día'"></span>
                                <span x-text="fmtCorta(datos.filtros.hasta)"></span>
                            </div>
                            <div class="mt-2 flex flex-wrap gap-3 text-xs text-gray-600 dark:text-gray-300">
                                <template x-for="h in datos.hoteles" :key="h.id">
                                    <span class="inline-flex items-center gap-1">
                                        <span class="w-3 h-3 rounded-sm" :style="'background-color:' + colorHotel(h.codigo)"></span>
                                        <span x-text="h.nombre"></span>
                                    </span>
                                </template>
                            </div>
                        </div>
                        <div x-show="verTablaDias" x-cloak class="overflow-x-auto max-h-96">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 dark:bg-gray-700/50 text-xs text-gray-500 dark:text-gray-400 sticky top-0">
                                    <tr>
                                        <th class="px-3 py-2 text-left font-medium">Fecha</th>
                                        <th class="px-3 py-2 text-right font-medium">Total</th>
                                        <template x-for="h in datos.hoteles" :key="h.id">
                                            <th class="px-3 py-2 text-right font-medium" x-text="h.nombre"></th>
                                        </template>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="d in datos.por_dia.dias" :key="d.fecha">
                                        <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200">
                                            <td class="px-3 py-1.5 whitespace-nowrap" x-text="fmtFecha(d.fecha)"></td>
                                            <td class="px-3 py-1.5 text-right font-semibold" x-text="fmtNum(d.total)"></td>
                                            <template x-for="(n, i) in d.por_hotel" :key="i">
                                                <td class="px-3 py-1.5 text-right" x-text="fmtNum(n)"></td>
                                            </template>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <!-- R9 · Comparativo -->
                    <section class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl overflow-hidden">
                        <div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700">
                            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Comparativo</h2>
                            <p class="text-xs text-gray-500 dark:text-gray-400" x-text="textoAnterior()"></p>
                        </div>
                        <div class="px-4 py-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-gray-800 dark:text-gray-200">
                            <span x-text="'Ahora ' + fmtNum(datos.comparativo.total.actual) + ' (' + fmtDec(datos.comparativo.total.por_dia_actual) + ' por día)'"></span>
                            <span x-text="'Antes ' + fmtNum(datos.comparativo.total.anterior) + ' (' + fmtDec(datos.comparativo.total.por_dia_anterior) + ' por día)'"></span>
                            <span class="font-semibold" :class="claseVariacion(datos.comparativo.total)" x-text="textoVariacion(datos.comparativo.total)"></span>
                            <span x-show="datos.comparativo.total.marca === 'alza'" class="px-2 py-0.5 rounded-full bg-red-100 dark:bg-red-900/40 text-red-700 dark:text-red-300 text-xs font-semibold">▲ Alza</span>
                        </div>
                        <p x-show="datos.comparativo.aviso_anterior > 0" class="px-4 pb-2 text-xs text-amber-700 dark:text-amber-300"
                           x-text="'El período anterior tiene ' + fmtNum(datos.comparativo.aviso_anterior) + ' tickets en «Clasificación anterior»: se comparan en su propia fila.'"></p>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 dark:bg-gray-700/50 text-xs text-gray-500 dark:text-gray-400">
                                    <tr>
                                        <th class="px-3 py-2 text-left font-medium">Lugar · dónde</th>
                                        <th class="px-3 py-2 text-right font-medium">Ahora</th>
                                        <th class="px-3 py-2 text-right font-medium">Antes</th>
                                        <th class="px-3 py-2 text-right font-medium">Variación por día</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="f in filasComparativo()" :key="f.nivel + ':' + f.lugar_clave + ':' + f.clave">
                                        <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200"
                                            :class="f.nivel === 'lugar' ? 'font-medium' : 'text-gray-700 dark:text-gray-300'">
                                            <td class="py-1.5 pr-3" :class="f.nivel === 'lugar' ? 'pl-3' : 'pl-8'">
                                                <template x-if="f.nivel === 'lugar' && f.dondes > 0">
                                                    <button type="button" @click="alternarCmp(f.clave)" :aria-expanded="abiertosCmp[f.clave] ? 'true' : 'false'"
                                                            class="min-h-[44px] flex items-center gap-1 text-left">
                                                        <svg :class="abiertosCmp[f.clave] ? 'rotate-180' : ''" class="w-4 h-4 text-gray-400 flex-shrink-0 transition-transform" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                                                        <span class="break-words" x-text="f.nombre"></span>
                                                    </button>
                                                </template>
                                                <template x-if="!(f.nivel === 'lugar' && f.dondes > 0)">
                                                    <span class="break-words" x-text="f.nombre"></span>
                                                </template>
                                            </td>
                                            <td class="px-3 py-1.5 text-right">
                                                <span class="block" x-text="fmtNum(f.actual)"></span>
                                                <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="fmtDec(f.por_dia_actual) + ' por día'"></span>
                                            </td>
                                            <td class="px-3 py-1.5 text-right">
                                                <span class="block" x-text="fmtNum(f.anterior)"></span>
                                                <span class="block text-xs text-gray-500 dark:text-gray-400" x-text="fmtDec(f.por_dia_anterior) + ' por día'"></span>
                                            </td>
                                            <td class="px-3 py-1.5 text-right whitespace-nowrap">
                                                <span :class="claseVariacion(f)" x-text="textoVariacion(f)"></span>
                                                <span x-show="f.marca === 'alza'" class="ml-1 px-2 py-0.5 rounded-full bg-red-100 dark:bg-red-900/40 text-red-700 dark:text-red-300 text-xs font-semibold">▲ Alza</span>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                        <p class="px-4 py-2 text-xs text-gray-500 dark:text-gray-400 border-t border-gray-100 dark:border-gray-700"
                           x-text="'Se compara en tickets por día. «▲ Alza»: sube ' + datos.config.alza_pct + ' % o más y antes hubo al menos ' + datos.config.min_muestra + '. Con menos, no hay base para comparar (Ajustes → Alertas).'"></p>

                        <!-- Serie semanal (lunes a domingo) -->
                        <div class="border-t border-gray-200 dark:border-gray-700 overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 dark:bg-gray-700/50 text-xs text-gray-500 dark:text-gray-400">
                                    <tr>
                                        <th class="px-3 py-2 text-left font-medium">Semana (ahora)</th>
                                        <th class="px-3 py-2 text-right font-medium">Tickets</th>
                                        <th class="px-3 py-2 text-left font-medium">Semana (antes)</th>
                                        <th class="px-3 py-2 text-right font-medium">Tickets</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="(s, i) in filasSemanas()" :key="i">
                                        <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200">
                                            <td class="px-3 py-1.5 whitespace-nowrap" x-text="textoSemana(s.a)"></td>
                                            <td class="px-3 py-1.5 text-right font-semibold" x-text="s.a ? fmtNum(s.a.tickets) : ''"></td>
                                            <td class="px-3 py-1.5 whitespace-nowrap text-gray-600 dark:text-gray-400" x-text="textoSemana(s.b)"></td>
                                            <td class="px-3 py-1.5 text-right" x-text="s.b ? fmtNum(s.b.tickets) : ''"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <!-- R10 · Por pieza o área -->
                    <section class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl overflow-hidden">
                        <div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700">
                            <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Por pieza o área</h2>
                            <div class="mt-2 flex flex-wrap gap-2">
                                <template x-for="d in datos.por_pieza.distribucion" :key="d.tickets">
                                    <span class="px-2 py-1 rounded-lg bg-gray-100 dark:bg-gray-700 text-xs text-gray-700 dark:text-gray-200"
                                          x-text="fmtNum(d.piezas) + ' con ' + d.tickets + (d.tickets === '1' ? ' ticket' : ' tickets')"></span>
                                </template>
                            </div>
                        </div>
                        <template x-if="datos.por_pieza.filas.length > 0">
                            <div class="overflow-x-auto">
                                <table class="w-full text-sm">
                                    <thead class="bg-gray-50 dark:bg-gray-700/50 text-xs text-gray-500 dark:text-gray-400">
                                        <tr>
                                            <th class="px-3 py-2 text-left font-medium">Pieza o área</th>
                                            <th class="px-3 py-2 text-right font-medium">Tickets</th>
                                            <th class="px-3 py-2 text-right font-medium">Últimos 30 días <span class="block font-normal">hasta hoy, no sigue el período</span></th>
                                            <th class="px-3 py-2 text-left font-medium">Dónde más</th>
                                            <th class="px-3 py-2 text-right font-medium">Dónde distintos</th>
                                            <th class="px-3 py-2 text-left font-medium">Primero · último</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="p in piezasVisibles()" :key="p.habitacion_id">
                                            <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200">
                                                <td class="px-3 py-2">
                                                    <span class="font-semibold break-words" x-text="p.es_area ? p.numero : 'Pieza ' + p.numero"></span>
                                                    <span class="block text-xs" :style="estiloHotel(p.hotel_id)" x-text="hotelDe(p.hotel_id).nombre + (p.es_area ? ' · área común' : '')"></span>
                                                    <span x-show="p.reincidente" class="inline-block mt-0.5 px-2 py-0.5 rounded-full bg-amber-100 dark:bg-amber-900/40 text-amber-800 dark:text-amber-200 text-xs font-semibold">Reincidente</span>
                                                </td>
                                                <td class="px-3 py-2 text-right font-semibold" x-text="fmtNum(p.tickets)"></td>
                                                <td class="px-3 py-2 text-right" x-text="fmtNum(p.ultimos_30)"></td>
                                                <td class="px-3 py-2 break-words" x-text="p.donde_frecuente"></td>
                                                <td class="px-3 py-2 text-right" x-text="fmtNum(p.donde_distintos)"></td>
                                                <td class="px-3 py-2 whitespace-nowrap text-xs" x-text="fmtCorta(p.primero) + (p.ultimo !== p.primero ? ' · ' + fmtCorta(p.ultimo) : '')"></td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>
                        </template>
                        <template x-if="datos.por_pieza.filas.length > PIEZAS_EN_PANTALLA">
                            <div class="px-4 py-2 border-t border-gray-100 dark:border-gray-700">
                                <button type="button" @click="verTodasPiezas = !verTodasPiezas" class="min-h-[44px] text-sm font-medium text-blue-700 dark:text-blue-300"
                                        x-text="verTodasPiezas ? 'Ver menos' : 'Ver todas (' + datos.por_pieza.filas.length + ')'"></button>
                            </div>
                        </template>
                        <p class="px-4 py-2 text-xs text-gray-500 dark:text-gray-400 border-t border-gray-100 dark:border-gray-700"
                           x-text="'«Reincidente»: ' + datos.config.min_muestra + ' tickets o más en el período. «Últimos 30 días»: del ' + fmtCorta(datos.por_pieza.ultimos_30.desde) + ' al ' + fmtCorta(datos.por_pieza.ultimos_30.hasta) + ', con los filtros de hotel y clasificación.'"></p>

                        <template x-if="datos.por_pieza.sin_pieza.length > 0">
                            <div class="border-t border-gray-200 dark:border-gray-700 overflow-x-auto">
                                <table class="w-full text-sm">
                                    <thead class="bg-gray-50 dark:bg-gray-700/50 text-xs text-gray-500 dark:text-gray-400">
                                        <tr>
                                            <th class="px-3 py-2 text-left font-medium">Sin pieza ni área, por lugar</th>
                                            <th class="px-3 py-2 text-right font-medium">Tickets</th>
                                            <th class="px-3 py-2 text-right font-medium">Últimos 30 días</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="s in datos.por_pieza.sin_pieza" :key="s.clave">
                                            <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200">
                                                <td class="px-3 py-2 break-words" x-text="s.nombre"></td>
                                                <td class="px-3 py-2 text-right font-semibold" x-text="fmtNum(s.tickets)"></td>
                                                <td class="px-3 py-2 text-right" x-text="fmtNum(s.ultimos_30)"></td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>
                        </template>
                    </section>
                </div>
            </template>
<?php if ($puedePersonas ?? false): ?>

                    <!-- R5 y R6 · Por persona (reportes.ver_tickets_personas). Fuera de «total > 0»: R6-A va por la
                         fecha en que se marcó resuelto y R6-B es la foto de hoy, así que pueden tener datos aunque
                         no se haya creado ningún ticket en el período. -->
                    <template x-if="datos.por_persona">
                        <section class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl overflow-hidden">
                            <div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700">
                                <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Por persona</h2>
                            </div>

                            <!-- R5 · Quién reporta -->
                            <h3 class="px-4 pt-3 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Quién reporta</h3>
                            <template x-if="datos.por_persona.quien_reporta.length === 0">
                                <p class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">Nadie reportó en el período.</p>
                            </template>
                            <template x-if="datos.por_persona.quien_reporta.length > 0">
                                <div class="overflow-x-auto">
                                    <table class="w-full text-sm">
                                        <thead class="text-xs text-gray-500 dark:text-gray-400">
                                            <tr>
                                                <th class="px-3 py-2 text-left font-medium">Persona</th>
                                                <th class="px-3 py-2 text-right font-medium">Tickets</th>
                                                <th class="px-3 py-2 text-right font-medium">% del total</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template x-for="q in quienVisibles()" :key="q.usuario_id">
                                                <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200">
                                                    <td class="px-3 py-2 break-words" x-text="q.nombre"></td>
                                                    <td class="px-3 py-2 text-right font-semibold" x-text="fmtNum(q.creados)"></td>
                                                    <td class="px-3 py-2 text-right" x-text="fmtPct(q.pct)"></td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </template>
                            <template x-if="datos.por_persona.quien_reporta.length > PERSONAS_EN_PANTALLA">
                                <div class="px-4 py-2 border-t border-gray-100 dark:border-gray-700">
                                    <button type="button" @click="verTodasPersonas = !verTodasPersonas" class="min-h-[44px] text-sm font-medium text-blue-700 dark:text-blue-300"
                                            x-text="verTodasPersonas ? 'Ver menos' : 'Ver todas (' + datos.por_persona.quien_reporta.length + ')'"></button>
                                </div>
                            </template>

                            <!-- R6-A · Quién marcó resuelto -->
                            <h3 class="px-4 pt-4 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400 border-t border-gray-200 dark:border-gray-700">Quién marcó resuelto</h3>
                            <p class="px-4 pt-1 text-xs text-gray-500 dark:text-gray-400">Por la fecha en que lo marcó y solo si hoy tiene cierre. Horas desde que se reportó.</p>
                            <template x-if="datos.por_persona.resolvieron.length === 0">
                                <p class="px-4 py-2 text-sm text-gray-500 dark:text-gray-400">Nadie marcó resuelto en el período.</p>
                            </template>
                            <template x-if="datos.por_persona.resolvieron.length > 0">
                                <div class="overflow-x-auto">
                                    <table class="w-full text-sm">
                                        <thead class="text-xs text-gray-500 dark:text-gray-400">
                                            <tr>
                                                <th class="px-3 py-2 text-left font-medium">Persona</th>
                                                <th class="px-3 py-2 text-right font-medium">Resueltos</th>
                                                <th class="px-3 py-2 text-right font-medium">Horas prom.</th>
                                                <th class="px-3 py-2 text-right font-medium">Máximo</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template x-for="r in datos.por_persona.resolvieron" :key="r.usuario_id === null ? 'sistema' : r.usuario_id">
                                                <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200">
                                                    <td class="px-3 py-2 break-words">
                                                        <span x-text="r.nombre"></span>
                                                        <span x-show="r.pocos_datos" class="ml-1 inline-block px-2 py-0.5 rounded-full bg-gray-100 dark:bg-gray-700 text-xs text-gray-600 dark:text-gray-300">pocos datos</span>
                                                    </td>
                                                    <td class="px-3 py-2 text-right font-semibold" x-text="fmtNum(r.resueltos)"></td>
                                                    <td class="px-3 py-2 text-right" x-text="fmtHoras(r.horas_promedio)"></td>
                                                    <td class="px-3 py-2 text-right" x-text="fmtHoras(r.horas_maximo)"></td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </template>
                            <p x-show="datos.por_persona.cerrados_sin_resolver > 0" class="px-4 py-2 text-xs text-gray-500 dark:text-gray-400"
                               x-text="fmtNum(datos.por_persona.cerrados_sin_resolver) + (datos.por_persona.cerrados_sin_resolver === 1 ? ' cerrado' : ' cerrados') + ' en el período sin marcar resuelto.'"></p>

                            <!-- R6-B · Pendientes por responsable -->
                            <h3 class="px-4 pt-4 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400 border-t border-gray-200 dark:border-gray-700">Pendientes por responsable</h3>
                            <p class="px-4 pt-1 text-xs text-gray-500 dark:text-gray-400">Hoy, sin el período. Un ticket con dos responsables cuenta para los dos.</p>
                            <div class="overflow-x-auto">
                                <table class="w-full text-sm">
                                    <thead class="text-xs text-gray-500 dark:text-gray-400">
                                        <tr>
                                            <th class="px-3 py-2 text-left font-medium">Responsable</th>
                                            <th class="px-3 py-2 text-right font-medium">Pendientes</th>
                                            <th class="px-3 py-2 text-right font-medium">Días prom.</th>
                                            <th class="px-3 py-2 text-right font-medium">Más antiguo</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="r in datos.por_persona.pendientes_por_responsable" :key="r.usuario_id">
                                            <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200">
                                                <td class="px-3 py-2 break-words" x-text="r.nombre"></td>
                                                <td class="px-3 py-2 text-right font-semibold" x-text="fmtNum(r.pendientes)"></td>
                                                <td class="px-3 py-2 text-right whitespace-nowrap" x-text="fmtDias(r.dias_promedio)"></td>
                                                <td class="px-3 py-2 text-right whitespace-nowrap" x-text="fmtDias(r.dias_maximo)"></td>
                                            </tr>
                                        </template>
                                        <tr class="border-t-2 border-gray-200 dark:border-gray-600 text-gray-800 dark:text-gray-200">
                                            <td class="px-3 py-2 font-medium">Sin responsable</td>
                                            <td class="px-3 py-2 text-right font-semibold" x-text="fmtNum(datos.por_persona.pendientes_sin_responsable.pendientes)"></td>
                                            <td class="px-3 py-2 text-right whitespace-nowrap" x-text="fmtDias(datos.por_persona.pendientes_sin_responsable.dias_promedio)"></td>
                                            <td class="px-3 py-2 text-right whitespace-nowrap" x-text="fmtDias(datos.por_persona.pendientes_sin_responsable.dias_maximo)"></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </section>
                    </template>
<?php endif; ?>
        </div>
    </template>
</div>

<script>
function reportesTickets() {
    return {
        PIEZAS_EN_PANTALLA: 20,
        PERSONAS_EN_PANTALLA: 10,
        desde: '',
        hasta: '',
        hotel: 'ambos',
        lugar: '',
        donde: '',
        quePaso: '',
        datos: null,
        cargando: false,
        error: '',
        seq: 0,
        cargado: '',
        abiertos: {},
        abiertosCmp: {},
        verTodasPiezas: false,
        verTodasPersonas: false,
        verTablaDias: false,

        // La página manda el período y el hotel. Sin cambios (y sin «forzar»), no se vuelve a pedir.
        recibirFiltros(f) {
            this.desde = f.desde;
            this.hasta = f.hasta;
            this.hotel = f.hotel;
            if (!f.forzar && this.datos && this.cargado === this.params().toString()) return;
            this.cargar();
        },

        params() {
            var p = new URLSearchParams({ desde: this.desde, hasta: this.hasta, hotel: this.hotel });
            if (this.lugar) p.set('lugar', this.lugar);
            if (this.donde) p.set('donde', this.donde);
            if (this.quePaso) p.set('que_paso', this.quePaso);
            return p;
        },

        async cargar() {
            if (!this.desde) return;
            var seq = ++this.seq;
            this.cargando = true;
            this.error = '';
            try {
                var r = await apiFetch('/api/reportes/tickets?' + this.params().toString());
                if (seq !== this.seq) return; // llegó una respuesta vieja: hay otra pedida más nueva
                if (r && r.ok) {
                    // El servidor devuelve la clasificación normalizada (lo que no calza con el hotel se ignora).
                    this.lugar = r.data.filtros.lugar;
                    this.donde = r.data.filtros.donde;
                    this.quePaso = r.data.filtros.que_paso;
                    this.datos = r.data;
                    this.cargado = this.params().toString();
                    this.verTodasPiezas = false;
                    this.verTodasPersonas = false;
                    this.abiertosCmp = {};
                    // El lugar más grande viene abierto (si tiene algo que abrir).
                    this.abiertos = {};
                    var mayor = r.data.por_lugar.find(function (l) { return !l.especial; });
                    if (mayor && this.tieneHijos(mayor.donde)) this.abiertos['l:' + mayor.clave] = true;
                    window.dispatchEvent(new CustomEvent('clasificacion-tickets', {
                        detail: { lugar: this.lugar, donde: this.donde, que_paso: this.quePaso }
                    }));
                } else {
                    this.error = (r && r.error && r.error.mensaje) || 'No pudimos cargar el reporte, intenta de nuevo en un momento.';
                }
            } catch (e) {
                if (seq === this.seq) this.error = 'No pudimos conectar con el servidor.';
            } finally {
                if (seq === this.seq) this.cargando = false;
            }
        },

        // Cascada: cambiar un nivel borra los de abajo.
        elegirLugar() {
            this.donde = '';
            this.quePaso = '';
            this.cargar();
        },

        elegirDonde() {
            this.quePaso = '';
            this.cargar();
        },

        opcionesLugar() {
            return this.datos ? this.datos.opciones.lugares : [];
        },

        opcionesDonde() {
            var l = this.opcionesLugar().find((o) => o.clave === this.lugar);
            return l ? l.donde : [];
        },

        opcionesQuePaso() {
            var d = this.opcionesDonde().find((o) => o.clave === this.donde);
            return d ? d.que_paso : [];
        },

        hayAvisos() {
            var a = this.datos.resumen.avisos;
            return a.con_cierre_sin_hora + a.clasificacion_anterior + a.sin_clasificar + a.sin_pieza > 0;
        },

        filasPorHotel() {
            var filas = this.datos.por_hotel.filas.map(function (h) { return Object.assign({ clave: 'h' + h.hotel_id }, h); });
            if (filas.length > 1) filas.push(Object.assign({ clave: 'total', nombre: 'Total', esTotal: true }, this.datos.por_hotel.total));
            return filas;
        },

        // R3: un nivel se abre solo si tiene algo más que «(sin detalle)».
        tieneHijos(lista) {
            return (lista || []).some(function (x) { return x.clave !== 'e:sin_detalle'; });
        },

        abierto(clave) {
            return this.abiertos[clave] === true;
        },

        alternar(clave) {
            this.abiertos[clave] = !this.abiertos[clave];
        },

        detalleFila(f) {
            var partes = [this.fmtNum(f.pendientes) + (f.pendientes === 1 ? ' pendiente' : ' pendientes')];
            if (f.pct_con_cierre !== null) partes.push(this.fmtPct(f.pct_con_cierre) + ' con cierre');
            if (f.horas_cierre !== null) partes.push('cierre ' + this.conN(f.horas_cierre, f.n_cierre));
            if (f.horas_respuesta !== null) partes.push('1.ª respuesta ' + this.conN(f.horas_respuesta, f.n_respuesta));
            if (f.sin_respuesta > 0) partes.push(this.fmtNum(f.sin_respuesta) + ' sin respuesta');
            return partes.join(' · ');
        },

        nombreNivel(nivel) {
            return { lugar: 'lugar', donde: 'dónde', que_paso: 'qué pasó' }[nivel] || nivel;
        },

        celda(fila, col) {
            return fila.celdas[col.clave] || { creados: 0, horas_cierre: null, n_cierre: 0, pocos_datos: true };
        },

        alturaDia(d) {
            var max = this.datos.por_dia.max;
            return max > 0 ? d.total / max * 100 : 0;
        },

        tituloDia(d) {
            var hoteles = this.datos.hoteles;
            var detalle = d.por_hotel.map(function (n, i) { return hoteles[i].nombre + ' ' + n; }).join(', ');
            return this.fmtFecha(d.fecha) + ': ' + d.total + (hoteles.length > 1 ? ' (' + detalle + ')' : '');
        },

        // Colores del hotel de Ajustes → Colores (variables --ch-<código>-*, también en modo noche). Un código que no
        // sea un slug no entra al CSS; un hotel sin color propio queda en gris.
        colorHotel(codigo) {
            return 'var(--ch-' + String(codigo || '').replace(/[^a-z0-9_-]/gi, '') + '-borde, #9ca3af)';
        },

        hotelDe(id) {
            return this.datos.hoteles.find(function (x) { return x.id === id; }) || { nombre: '', codigo: '' };
        },

        estiloHotel(id) {
            return 'color: var(--ch-' + String(this.hotelDe(id).codigo).replace(/[^a-z0-9_-]/gi, '') + '-texto, #6b7280)';
        },

        textoAnterior() {
            var a = this.datos.comparativo.anterior;
            return 'Contra el ' + this.fmtFecha(a.desde) + ' al ' + this.fmtFecha(a.hasta) + ' (' + a.dias + ' días' + (a.es_mes ? ', el mes anterior completo' : ', el mismo largo justo antes') + ').';
        },

        // R9: los lugares, y bajo cada uno sus dónde si está abierto.
        filasComparativo() {
            var filas = this.datos.comparativo.filas;
            var abiertos = this.abiertosCmp;
            var salida = [];
            filas.forEach(function (f, i) {
                if (f.nivel === 'lugar') {
                    var dondes = 0;
                    for (var j = i + 1; j < filas.length && filas[j].nivel === 'donde'; j++) dondes++;
                    salida.push(Object.assign({ dondes: dondes }, f));
                } else if (abiertos[f.lugar_clave] === true) {
                    salida.push(f);
                }
            });
            return salida;
        },

        alternarCmp(clave) {
            this.abiertosCmp[clave] = !this.abiertosCmp[clave];
        },

        textoVariacion(f) {
            if (f.marca === 'sin_base') return 'sin base para comparar';
            if (f.variacion === null) return '—';
            return (f.variacion > 0 ? '+' : '') + this.fmtDec(f.variacion) + ' %';
        },

        claseVariacion(f) {
            if (f.marca === 'sin_base' || f.variacion === null) return 'text-xs text-gray-500 dark:text-gray-400';
            if (f.marca === 'alza') return 'text-red-700 dark:text-red-300';
            return f.variacion > 0 ? 'text-amber-700 dark:text-amber-300' : 'text-emerald-700 dark:text-emerald-300';
        },

        filasSemanas() {
            var a = this.datos.comparativo.por_semana.actual;
            var b = this.datos.comparativo.por_semana.anterior;
            var filas = [];
            for (var i = 0; i < Math.max(a.length, b.length); i++) filas.push({ a: a[i] || null, b: b[i] || null });
            return filas;
        },

        textoSemana(s) {
            if (!s) return '';
            var texto = this.fmtCorta(s.desde) + (s.hasta !== s.desde ? ' al ' + this.fmtCorta(s.hasta) : '');
            return s.dias < 7 ? texto + ' (' + s.dias + (s.dias === 1 ? ' día)' : ' días)') : texto;
        },

        piezasVisibles() {
            var filas = this.datos.por_pieza.filas;
            return this.verTodasPiezas ? filas : filas.slice(0, this.PIEZAS_EN_PANTALLA);
        },

        quienVisibles() {
            var filas = this.datos.por_persona.quien_reporta;
            return this.verTodasPersonas ? filas : filas.slice(0, this.PERSONAS_EN_PANTALLA);
        },

        fmtDias(d) {
            return d === null || d === undefined ? '—' : Number(d).toLocaleString('es-CL', { maximumFractionDigits: 1 }) + (Number(d) === 1 ? ' día' : ' días');
        },

        conN(horas, n) {
            return horas === null ? '—' : this.fmtHoras(horas) + ' (n ' + n + ')';
        },

        fmtNum(n) {
            return n === null || n === undefined ? '—' : Number(n).toLocaleString('es-CL');
        },

        fmtDec(n) {
            return n === null || n === undefined ? '—' : Number(n).toLocaleString('es-CL', { maximumFractionDigits: 2 });
        },

        fmtHoras(h) {
            return h === null || h === undefined ? '—' : Number(h).toLocaleString('es-CL', { maximumFractionDigits: 1 }) + ' h';
        },

        fmtPct(p) {
            return p === null || p === undefined ? '—' : Number(p).toLocaleString('es-CL', { maximumFractionDigits: 1 }) + ' %';
        },

        fmtFecha(iso) {
            if (!iso) return '';
            var p = iso.split('-');
            return p[2] + '/' + p[1] + '/' + p[0];
        },

        fmtCorta(iso) {
            if (!iso) return '';
            var p = iso.split('-');
            return p[2] + '/' + p[1];
        }
    };
}
</script>
