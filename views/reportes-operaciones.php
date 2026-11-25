<?php
/**
 * Reportes · Operaciones (v7.28, pedido del 16/11/2026). Reportes de la operación del hotel, aparte de los de
 * RRHH (/reportes), en pestañas según el permiso:
 *   - «Toallas» (reportes.ver): lo que entrega Recepción (pre-entrega + adicionales) contra lo que recupera Aseo al
 *     inspeccionar. Datos: GET /api/reportes/toallas (ToallasService::reporte).
 *   - «Tickets» (v7.29, reportes.ver_tickets): el parcial componentes/reportes-tickets.php, con sus propios filtros
 *     de clasificación. Datos: GET /api/reportes/tickets (TicketsReporteService::reporte).
 * El período y el hotel son de la página: cargar() pide solo lo de la pestaña abierta (nunca Toallas sin su
 * permiso) y, en Tickets, avisa al parcial con el evento «filtros-operaciones».
 *
 * Variables requeridas: $usuario (Atankalama\Limpieza\Models\Usuario), $puedeToallas, $puedeTickets y
 * $puedePersonas (bool; la sección «Por persona» de Tickets)
 */
$puedeToallas = (bool) ($puedeToallas ?? false);
$puedeTickets = (bool) ($puedeTickets ?? false);
$puedePersonas = (bool) ($puedePersonas ?? false);
?>

<div x-data="reportesOperaciones(<?= $puedeToallas ? 'true' : 'false' ?>, <?= $puedeTickets ? 'true' : 'false' ?>)" x-init="iniciar()"
     @clasificacion-tickets.window="clasifTickets = $event.detail">

    <header class="sticky top-0 z-40 bg-white dark:bg-gray-800 border-b border-gray-200 dark:border-gray-700 px-4 pt-3">
        <div class="flex items-center justify-between max-w-5xl mx-auto gap-3">
            <div class="flex items-center gap-3 min-w-0">
                <a href="<?= u('/home') ?>" class="md:hidden min-h-[44px] min-w-[44px] flex items-center justify-center -ml-2" aria-label="Volver">
                    <i data-lucide="arrow-left" class="w-5 h-5 text-gray-700 dark:text-gray-300"></i>
                </a>
                <i data-lucide="clipboard-list" class="w-6 h-6 text-gray-700 dark:text-gray-300 hidden md:block flex-shrink-0"></i>
                <div class="min-w-0">
                    <h1 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Reportes · Operaciones</h1>
                    <p class="text-xs text-gray-500 dark:text-gray-400 truncate" x-text="subtitulo()"></p>
                </div>
            </div>
            <div class="flex items-center gap-2 flex-shrink-0">
                <button @click="exportar()" :disabled="exportando || (tab === 'toallas' && cargando)"
                        class="min-h-[44px] flex items-center gap-2 px-3 py-2 bg-emerald-600 hover:bg-emerald-700 active:bg-emerald-800
                               text-white text-sm font-semibold rounded-lg transition disabled:opacity-50 disabled:cursor-not-allowed">
                    <i data-lucide="download" class="w-4 h-4 flex-shrink-0"></i>
                    <span class="hidden sm:inline" x-text="exportando ? 'Exportando...' : 'Exportar Excel'"></span>
                </button>
                <?php include __DIR__ . '/componentes/boton-tema.php'; ?>
            </div>
        </div>

        <!-- Reportes del grupo: una pestaña por reporte, según el permiso. Cada uno nuevo se suma acá. -->
        <nav class="max-w-5xl mx-auto mt-2 -mb-px flex gap-1" role="tablist" aria-label="Reportes de Operaciones">
            <?php if ($puedeToallas): ?>
            <button type="button" role="tab" @click="elegirTab('toallas')" :aria-selected="tab === 'toallas' ? 'true' : 'false'"
                    :class="tab === 'toallas' ? 'border-blue-600 text-blue-700 dark:text-blue-300' : 'border-transparent text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200'"
                    class="min-h-[44px] flex items-center gap-1.5 px-3 py-1 border-b-2 text-sm font-medium">
                <i data-lucide="layers" class="w-4 h-4"></i>
                <span>Toallas</span>
            </button>
            <?php endif; ?>
            <?php if ($puedeTickets): ?>
            <button type="button" role="tab" @click="elegirTab('tickets')" :aria-selected="tab === 'tickets' ? 'true' : 'false'"
                    :class="tab === 'tickets' ? 'border-blue-600 text-blue-700 dark:text-blue-300' : 'border-transparent text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200'"
                    class="min-h-[44px] flex items-center gap-1.5 px-3 py-1 border-b-2 text-sm font-medium">
                <i data-lucide="wrench" class="w-4 h-4"></i>
                <span>Tickets</span>
            </button>
            <?php endif; ?>
        </nav>
    </header>

    <main class="max-w-5xl mx-auto p-4 pb-24 md:pb-6 space-y-4">

        <!-- Filtros de la página (las dos pestañas): período + hotel -->
        <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
            <div class="flex flex-wrap gap-2 mb-3">
                <template x-for="p in presets" :key="p.valor">
                    <button @click="setPreset(p.valor)"
                            :class="preset === p.valor
                                ? 'bg-blue-600 text-white'
                                : 'bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-200 dark:hover:bg-gray-600'"
                            class="min-h-[44px] px-3 py-1.5 text-sm font-medium rounded-lg transition">
                        <span x-text="p.label"></span>
                    </button>
                </template>
            </div>
            <div x-show="preset === 'personalizado'" x-cloak class="flex gap-2 mb-3">
                <div class="flex-1">
                    <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Desde</label>
                    <input type="date" x-model="desde" :max="window.hoyServidor()" @change="cargar()"
                           class="w-full min-h-[44px] px-3 py-2 text-sm bg-gray-50 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-900 dark:text-gray-100">
                </div>
                <div class="flex-1">
                    <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Hasta</label>
                    <input type="date" x-model="hasta" :max="window.hoyServidor()" @change="cargar()"
                           class="w-full min-h-[44px] px-3 py-2 text-sm bg-gray-50 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-900 dark:text-gray-100">
                </div>
            </div>
            <!-- R8: un mes calendario, del día 1 al último (o hasta hoy si es el mes en curso) -->
            <div x-show="preset === 'mes_calendario'" x-cloak class="mb-3 max-w-xs">
                <label for="ops-mes" class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Mes</label>
                <input id="ops-mes" type="month" x-model="mes" :max="mesActual()" @change="aplicarMes()"
                       class="w-full min-h-[44px] px-3 py-2 text-sm bg-gray-50 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-900 dark:text-gray-100">
            </div>
            <div class="flex flex-wrap gap-2">
                <select x-model="hotel" @change="cargar()" aria-label="Hotel"
                        class="min-h-[44px] px-3 py-2 text-sm bg-gray-50 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-700 dark:text-gray-200">
                    <option value="ambos">Ambos hoteles</option>
                    <option value="1_sur">Atankalama</option>
                    <option value="inn">Atan INN</option>
                </select>
                <button @click="cargar(true)" :disabled="tab === 'toallas' && cargando" aria-label="Refrescar"
                        class="min-h-[44px] min-w-[44px] flex items-center justify-center rounded-lg bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 transition">
                    <span :class="tab === 'toallas' && cargando ? 'animate-spin' : ''" class="inline-flex">
                        <i data-lucide="rotate-cw" class="w-4 h-4 text-gray-600 dark:text-gray-400"></i>
                    </span>
                </button>
            </div>
        </div>

        <!-- Aviso de descarga fallida -->
        <template x-if="avisoExport">
            <div role="alert" class="flex flex-wrap items-center gap-3 bg-amber-50 dark:bg-amber-900/40 border border-amber-200 dark:border-amber-700 rounded-xl px-4 py-3">
                <p class="text-sm text-amber-800 dark:text-amber-200 flex-1 min-w-[200px]" x-text="avisoExport"></p>
                <button @click="avisoExport = ''" class="min-h-[44px] px-4 py-2 bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200 rounded-lg text-sm font-medium">Cerrar</button>
            </div>
        </template>

        <?php if ($puedeToallas): ?>
        <div x-show="tab === 'toallas'" class="space-y-4">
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
                <button @click="cargar(true)" class="mt-2 min-h-[44px] px-3 rounded-lg bg-white dark:bg-gray-800 border border-red-300 dark:border-red-700 font-medium">Reintentar</button>
            </div>
        </template>

        <template x-if="datos">
            <div class="space-y-4" :class="cargando ? 'opacity-60' : ''">

                <!-- Totales -->
                <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                    <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
                        <p class="text-xs text-gray-500 dark:text-gray-400">Entregadas por Recepción</p>
                        <p class="text-3xl font-bold text-gray-900 dark:text-gray-100" x-text="datos.totales.entregadas"></p>
                        <p class="text-xs text-gray-500 dark:text-gray-400" x-text="datos.totales.entregadas_pre_entrega + ' en pre-entrega · ' + datos.totales.adicionales + ' adicionales'"></p>
                    </div>
                    <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
                        <p class="text-xs text-gray-500 dark:text-gray-400">Recuperadas por Aseo</p>
                        <p class="text-3xl font-bold text-gray-900 dark:text-gray-100" x-text="datos.totales.recuperadas"></p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">anotadas al inspeccionar</p>
                    </div>
                    <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
                        <p class="text-xs text-gray-500 dark:text-gray-400">Diferencia</p>
                        <p class="text-3xl font-bold" :class="claseDiferencia(datos.totales.diferencia)" x-text="conSigno(datos.totales.diferencia)"></p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">entregadas − recuperadas</p>
                    </div>
                    <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
                        <p class="text-xs text-gray-500 dark:text-gray-400">Inspecciones sin dato</p>
                        <p class="text-3xl font-bold text-gray-900 dark:text-gray-100" x-text="datos.totales.inspecciones_sin_dato"></p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">sin el número de recuperadas</p>
                    </div>
                </div>
                <p class="text-xs text-gray-500 dark:text-gray-400">
                    Si una pieza tuvo más de un SÍ en la pre-entrega el mismo día, cuenta el último. No se incluyen las áreas comunes ni las habitaciones de prueba.
                </p>

                <!-- Vacío -->
                <template x-if="datos.por_dia.length === 0">
                    <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-8 text-center">
                        <i data-lucide="layers" class="w-10 h-10 mx-auto text-gray-300 dark:text-gray-600"></i>
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">No hay toallas registradas en este período.</p>
                    </div>
                </template>

                <!-- Por día -->
                <template x-if="datos.por_dia.length > 0">
                    <section class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl overflow-hidden">
                        <h2 class="px-4 py-3 text-sm font-semibold text-gray-900 dark:text-gray-100 border-b border-gray-200 dark:border-gray-700">Por día</h2>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 dark:bg-gray-700/50 text-xs text-gray-500 dark:text-gray-400">
                                    <tr>
                                        <th class="px-3 py-2 text-left font-medium">Fecha</th>
                                        <th class="px-3 py-2 text-right font-medium">Pre-entrega</th>
                                        <th class="px-3 py-2 text-right font-medium">Adicionales</th>
                                        <th class="px-3 py-2 text-right font-medium">Entregadas</th>
                                        <th class="px-3 py-2 text-right font-medium">Recuperadas</th>
                                        <th class="px-3 py-2 text-right font-medium">Diferencia</th>
                                        <th class="px-3 py-2 text-right font-medium">Sin dato</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="d in datos.por_dia" :key="d.fecha">
                                        <tr class="border-t border-gray-100 dark:border-gray-700 text-gray-800 dark:text-gray-200">
                                            <td class="px-3 py-2 whitespace-nowrap" x-text="fmtFecha(d.fecha)"></td>
                                            <td class="px-3 py-2 text-right" x-text="d.entregadas_pre_entrega"></td>
                                            <td class="px-3 py-2 text-right" x-text="d.adicionales"></td>
                                            <td class="px-3 py-2 text-right font-semibold" x-text="d.entregadas"></td>
                                            <td class="px-3 py-2 text-right font-semibold" x-text="d.recuperadas"></td>
                                            <td class="px-3 py-2 text-right font-semibold" :class="claseDiferencia(d.diferencia)" x-text="conSigno(d.diferencia)"></td>
                                            <td class="px-3 py-2 text-right" x-text="d.inspecciones_sin_dato"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </section>
                </template>

                <!-- Por pieza, con el detalle de cada registro al tocarla -->
                <template x-if="datos.por_pieza.length > 0">
                    <section class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl overflow-hidden">
                        <h2 class="px-4 py-3 text-sm font-semibold text-gray-900 dark:text-gray-100 border-b border-gray-200 dark:border-gray-700">
                            Por habitación <span class="font-normal text-gray-500 dark:text-gray-400">· toca una para ver cada registro</span>
                        </h2>
                        <ul>
                            <template x-for="p in datos.por_pieza" :key="p.habitacion_id">
                                <li class="border-t border-gray-100 dark:border-gray-700 first:border-t-0">
                                    <button type="button" @click="alternarPieza(p.habitacion_id)" :aria-expanded="abierta === p.habitacion_id ? 'true' : 'false'"
                                            class="w-full min-h-[52px] px-4 py-2 flex items-center gap-3 text-left hover:bg-gray-50 dark:hover:bg-gray-700/50">
                                        <span class="w-14 font-bold text-gray-900 dark:text-gray-100" x-text="p.numero"></span>
                                        <span class="text-xs uppercase tracking-wide font-semibold w-24 hidden sm:block" :class="etiquetaHotel(p.hotel_codigo)" x-text="hotelCorto(p.hotel_codigo)"></span>
                                        <span class="flex-1 text-sm text-gray-700 dark:text-gray-300">
                                            <span x-text="p.entregadas + ' entregadas · ' + p.recuperadas + ' recuperadas'"></span>
                                            <span x-show="p.inspecciones_sin_dato > 0" class="text-gray-500 dark:text-gray-400" x-text="' · ' + p.inspecciones_sin_dato + ' sin dato'"></span>
                                        </span>
                                        <span class="text-sm font-semibold" :class="claseDiferencia(p.diferencia)" x-text="conSigno(p.diferencia)"></span>
                                        <i :data-lucide="abierta === p.habitacion_id ? 'chevron-up' : 'chevron-down'" class="w-4 h-4 text-gray-400"></i>
                                    </button>
                                    <template x-if="abierta === p.habitacion_id">
                                        <div class="px-4 pb-3">
                                            <template x-if="p.detalle.length === 0">
                                                <p class="text-xs text-gray-500 dark:text-gray-400">Solo inspecciones sin el número de recuperadas.</p>
                                            </template>
                                            <ul class="space-y-1">
                                                <template x-for="(r, i) in p.detalle" :key="i">
                                                    <li class="flex items-center gap-2 text-xs text-gray-700 dark:text-gray-300" :class="r.cuenta ? '' : 'line-through opacity-60'">
                                                        <span class="w-24 whitespace-nowrap" x-text="fmtFecha(r.fecha) + ' ' + r.hora"></span>
                                                        <span class="flex-1" x-text="nombreTipo(r.tipo) + (r.cuenta ? '' : ' (la reemplazó otra del mismo día)')"></span>
                                                        <span class="font-semibold w-8 text-right" x-text="r.cantidad"></span>
                                                        <span class="w-24 truncate text-gray-500 dark:text-gray-400" x-text="r.persona || ''"></span>
                                                    </li>
                                                </template>
                                            </ul>
                                        </div>
                                    </template>
                                </li>
                            </template>
                        </ul>
                    </section>
                </template>
            </div>
        </template>
        </div>
        <?php endif; ?>

        <?php if ($puedeTickets): ?>
        <div x-show="tab === 'tickets'" x-cloak>
            <?php include __DIR__ . '/componentes/reportes-tickets.php'; ?>
        </div>
        <?php endif; ?>
    </main>
</div>

<script>
function reportesOperaciones(puedeToallas, puedeTickets) {
    return {
        puedeToallas: puedeToallas,
        puedeTickets: puedeTickets,
        tab: puedeToallas ? 'toallas' : 'tickets',
        preset: 'semana',
        desde: window.hoyServidor(),
        hasta: window.hoyServidor(),
        mes: window.hoyServidor().slice(0, 7),
        hotel: 'ambos',
        clasifTickets: { lugar: '', donde: '', que_paso: '' },
        datos: null,
        cargando: false,
        error: '',
        exportando: false,
        avisoExport: '',
        abierta: null,
        seq: 0,
        cargadoToallas: '',

        presets: [
            { valor: 'hoy', label: 'Hoy' },
            { valor: 'semana', label: 'Últimos 7 días' },
            { valor: 'mes', label: 'Últimos 30 días' },
            { valor: 'mes_calendario', label: 'Mes calendario' },
            { valor: 'personalizado', label: 'Personalizado' }
        ],

        // La pestaña sale del hash (#toallas o #tickets) si el permiso la deja; si no, la primera permitida. La
        // primera carga espera un tick: así el parcial de Tickets ya está escuchando el evento de los filtros.
        iniciar() {
            var pedida = window.location.hash.replace('#', '');
            if ((pedida === 'toallas' && this.puedeToallas) || (pedida === 'tickets' && this.puedeTickets)) {
                this.tab = pedida;
            }
            this.$nextTick(() => this.setPreset('semana'));
        },

        elegirTab(tab) {
            if (this.tab === tab) return;
            this.tab = tab;
            history.replaceState(null, '', '#' + tab);
            this.cargar();
        },

        // Misma aritmética que Reportes · RRHH: «hoy» es el día de Santiago y los días se restan en UTC-mediodía.
        setPreset(valor) {
            this.preset = valor;
            if (valor === 'mes_calendario') {
                this.aplicarMes();
                return;
            }
            var p = window.hoyServidor().split('-');
            var hoy = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2], 12));
            var dias = { hoy: 0, semana: 6, mes: 29 }[valor];
            if (dias !== undefined) {
                var d = new Date(hoy);
                d.setUTCDate(d.getUTCDate() - dias);
                this.desde = this.fmtIso(d);
                this.hasta = this.fmtIso(hoy);
                this.cargar();
            }
        },

        mesActual() {
            return window.hoyServidor().slice(0, 7);
        },

        // R8: del día 1 al último día del mes; el mes en curso, hasta hoy. Un mes futuro no existe en el reporte.
        aplicarMes() {
            if (!/^\d{4}-\d{2}$/.test(this.mes) || this.mes > this.mesActual()) {
                this.mes = this.mesActual();
            }
            var p = this.mes.split('-');
            var ultimo = new Date(Date.UTC(+p[0], +p[1], 0, 12));
            this.desde = this.mes + '-01';
            this.hasta = this.mes === this.mesActual() ? window.hoyServidor() : this.fmtIso(ultimo);
            this.cargar();
        },

        fmtIso(d) {
            return d.getUTCFullYear() + '-' + String(d.getUTCMonth() + 1).padStart(2, '0') + '-' + String(d.getUTCDate()).padStart(2, '0');
        },

        params() {
            return new URLSearchParams({ desde: this.desde, hasta: this.hasta, hotel: this.hotel });
        },

        // Pide solo lo de la pestaña abierta. Tickets carga en su parcial: acá solo se le avisan los filtros
        // (forzar = el botón Refrescar o Reintentar, que recargan aunque los filtros no hayan cambiado).
        async cargar(forzar) {
            if (this.tab === 'tickets') {
                window.dispatchEvent(new CustomEvent('filtros-operaciones', {
                    detail: { desde: this.desde, hasta: this.hasta, hotel: this.hotel, forzar: forzar === true }
                }));
                return;
            }
            if (!this.puedeToallas) return;
            // Volver a la pestaña sin cambiar los filtros no la vuelve a pedir.
            if (forzar !== true && this.datos && this.cargadoToallas === this.params().toString()) return;
            var seq = ++this.seq;
            this.cargando = true;
            this.error = '';
            try {
                var r = await apiFetch('/api/reportes/toallas?' + this.params().toString());
                if (seq !== this.seq) return; // llegó una respuesta vieja: hay otra pedida más nueva
                if (r && r.ok) {
                    this.datos = r.data;
                    this.cargadoToallas = this.params().toString();
                    this.abierta = null;
                } else {
                    this.error = (r && r.error && r.error.mensaje) || 'No pudimos cargar el reporte, intenta de nuevo en un momento.';
                }
            } catch (e) {
                if (seq === this.seq) this.error = 'No pudimos conectar con el servidor.';
            } finally {
                if (seq === this.seq) this.cargando = false;
                this.$nextTick(function () { lucide.createIcons(); });
            }
        },

        async exportar() {
            if (this.exportando) return;
            this.exportando = true;
            this.avisoExport = '';
            var esTickets = this.tab === 'tickets';
            var params = this.params();
            if (esTickets) {
                ['lugar', 'donde', 'que_paso'].forEach((c) => { if (this.clasifTickets[c]) params.set(c, this.clasifTickets[c]); });
            }
            var nombre = (esTickets ? 'tickets_' : 'toallas_') + this.desde + '_' + this.hasta + '.xlsx';
            var ruta = esTickets ? '/api/reportes/tickets/exportar?' : '/api/reportes/toallas/exportar?';
            try {
                var resp = await fetch(u(ruta + params.toString()));
                if (!resp.ok) {
                    this.avisoExport = 'No se pudo descargar «' + nombre + '». Intenta de nuevo en un momento.';
                    return;
                }
                var blob = await resp.blob();
                var url = URL.createObjectURL(blob);
                var a = document.createElement('a');
                a.href = url;
                a.download = nombre;
                a.click();
                URL.revokeObjectURL(url);
            } catch (e) {
                this.avisoExport = 'No se pudo descargar «' + nombre + '». Revisa tu conexión.';
            } finally {
                this.exportando = false;
            }
        },

        alternarPieza(id) {
            this.abierta = this.abierta === id ? null : id;
            this.$nextTick(function () { lucide.createIcons(); });
        },

        subtitulo() {
            var h = { ambos: 'Ambos hoteles', '1_sur': 'Atankalama', inn: 'Atan INN' }[this.hotel] || '';
            var rango = this.desde === this.hasta ? this.fmtFecha(this.desde) : this.fmtFecha(this.desde) + ' al ' + this.fmtFecha(this.hasta);
            return (this.tab === 'tickets' ? 'Tickets' : 'Toallas') + ' · ' + rango + ' · ' + h;
        },

        // Mismas etiquetas y colores por hotel que la tarjeta de Habitaciones (custom.css, Ajustes → Colores).
        hotelCorto(codigo) {
            return codigo === 'inn' ? 'Atan INN' : (codigo === '1_sur' ? 'Atankalama' : (codigo || ''));
        },

        etiquetaHotel(codigo) {
            return (codigo === '1_sur' || codigo === 'inn') ? 'hotel-chip-' + codigo : 'text-gray-500 dark:text-gray-400';
        },

        nombreTipo(tipo) {
            return { pre_entrega: 'Pre-entrega (Recepción)', adicionales: 'Adicionales (Recepción)', recuperadas: 'Recuperadas (inspección)' }[tipo] || tipo;
        },

        conSigno(n) {
            return n > 0 ? '+' + n : String(n);
        },

        // Más entregadas que recuperadas (faltan toallas) en ámbar; más recuperadas que entregadas en azul.
        claseDiferencia(n) {
            if (n > 0) return 'text-amber-600 dark:text-amber-400';
            if (n < 0) return 'text-blue-600 dark:text-blue-400';
            return 'text-gray-900 dark:text-gray-100';
        },

        fmtFecha(iso) {
            if (!iso) return '';
            var p = iso.split('-');
            return p[2] + '/' + p[1] + '/' + p[0];
        }
    };
}
</script>
