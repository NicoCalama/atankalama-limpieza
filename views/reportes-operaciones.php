<?php
/**
 * Reportes · Operaciones (v7.28, pedido del 16/11/2026). Reportes de la operación del hotel, aparte de los de
 * RRHH (/reportes). Parte con «Toallas»: lo que entrega Recepción (pre-entrega + adicionales) contra lo que
 * recupera Aseo al inspeccionar. Armada para sumar más reportes como pestañas.
 * Permiso requerido: reportes.ver. Datos: GET /api/reportes/toallas (ToallasService::reporte).
 *
 * Variable requerida: $usuario (Atankalama\Limpieza\Models\Usuario)
 */
?>

<div x-data="reportesOperaciones()" x-init="iniciar()">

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
                <button @click="exportar()" :disabled="exportando || cargando"
                        class="min-h-[44px] flex items-center gap-2 px-3 py-2 bg-emerald-600 hover:bg-emerald-700 active:bg-emerald-800
                               text-white text-sm font-semibold rounded-lg transition disabled:opacity-50 disabled:cursor-not-allowed">
                    <i data-lucide="download" class="w-4 h-4 flex-shrink-0"></i>
                    <span class="hidden sm:inline" x-text="exportando ? 'Exportando...' : 'Exportar Excel'"></span>
                </button>
                <?php include __DIR__ . '/componentes/boton-tema.php'; ?>
            </div>
        </div>

        <!-- Reportes del grupo (por ahora uno). Cada uno nuevo se suma acá. -->
        <nav class="max-w-5xl mx-auto mt-2 -mb-px flex gap-1" role="tablist" aria-label="Reportes de Operaciones">
            <button type="button" role="tab" aria-selected="true"
                    class="min-h-[44px] flex items-center gap-1.5 px-3 py-1 border-b-2 border-blue-600 text-blue-700 dark:text-blue-300 text-sm font-medium">
                <i data-lucide="layers" class="w-4 h-4"></i>
                <span>Toallas</span>
            </button>
        </nav>
    </header>

    <main class="max-w-5xl mx-auto p-4 pb-24 md:pb-6 space-y-4">

        <!-- Filtros: período + hotel -->
        <div class="bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 rounded-xl p-4">
            <div class="flex flex-wrap gap-2 mb-3">
                <template x-for="p in presets" :key="p.valor">
                    <button @click="setPreset(p.valor)"
                            :class="preset === p.valor
                                ? 'bg-blue-600 text-white'
                                : 'bg-gray-100 dark:bg-gray-700 text-gray-700 dark:text-gray-200 hover:bg-gray-200 dark:hover:bg-gray-600'"
                            class="min-h-[36px] px-3 py-1.5 text-sm font-medium rounded-lg transition">
                        <span x-text="p.label"></span>
                    </button>
                </template>
            </div>
            <div x-show="preset === 'personalizado'" x-cloak class="flex gap-2 mb-3">
                <div class="flex-1">
                    <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Desde</label>
                    <input type="date" x-model="desde" @change="cargar()"
                           class="w-full px-3 py-2 text-sm bg-gray-50 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-900 dark:text-gray-100">
                </div>
                <div class="flex-1">
                    <label class="block text-xs text-gray-500 dark:text-gray-400 mb-1">Hasta</label>
                    <input type="date" x-model="hasta" @change="cargar()"
                           class="w-full px-3 py-2 text-sm bg-gray-50 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-900 dark:text-gray-100">
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <select x-model="hotel" @change="cargar()" aria-label="Hotel"
                        class="min-h-[40px] px-3 py-2 text-sm bg-gray-50 dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg text-gray-700 dark:text-gray-200">
                    <option value="ambos">Ambos hoteles</option>
                    <option value="1_sur">Atankalama</option>
                    <option value="inn">Atan INN</option>
                </select>
                <button @click="cargar()" :disabled="cargando" aria-label="Refrescar"
                        class="min-h-[40px] min-w-[40px] flex items-center justify-center rounded-lg bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 transition">
                    <span :class="cargando ? 'animate-spin' : ''" class="inline-flex">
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
                <button @click="cargar()" class="mt-2 min-h-[40px] px-3 rounded-lg bg-white dark:bg-gray-800 border border-red-300 dark:border-red-700 font-medium">Reintentar</button>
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
    </main>
</div>

<script>
function reportesOperaciones() {
    return {
        preset: 'semana',
        desde: window.hoyServidor(),
        hasta: window.hoyServidor(),
        hotel: 'ambos',
        datos: null,
        cargando: false,
        error: '',
        exportando: false,
        avisoExport: '',
        abierta: null,
        seq: 0,

        presets: [
            { valor: 'hoy', label: 'Hoy' },
            { valor: 'semana', label: 'Últimos 7 días' },
            { valor: 'mes', label: 'Últimos 30 días' },
            { valor: 'personalizado', label: 'Personalizado' }
        ],

        iniciar() {
            this.setPreset('semana');
        },

        // Misma aritmética que Reportes · RRHH: «hoy» es el día de Santiago y los días se restan en UTC-mediodía.
        setPreset(valor) {
            this.preset = valor;
            var p = window.hoyServidor().split('-');
            var hoy = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2], 12));
            var fmt = function (d) {
                return d.getUTCFullYear() + '-' + String(d.getUTCMonth() + 1).padStart(2, '0') + '-' + String(d.getUTCDate()).padStart(2, '0');
            };
            var dias = { hoy: 0, semana: 6, mes: 29 }[valor];
            if (dias !== undefined) {
                var d = new Date(hoy);
                d.setUTCDate(d.getUTCDate() - dias);
                this.desde = fmt(d);
                this.hasta = fmt(hoy);
                this.cargar();
            }
        },

        params() {
            return new URLSearchParams({ desde: this.desde, hasta: this.hasta, hotel: this.hotel });
        },

        async cargar() {
            var seq = ++this.seq;
            this.cargando = true;
            this.error = '';
            try {
                var r = await apiFetch('/api/reportes/toallas?' + this.params().toString());
                if (seq !== this.seq) return; // llegó una respuesta vieja: hay otra pedida más nueva
                if (r && r.ok) {
                    this.datos = r.data;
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
            var nombre = 'toallas_' + this.desde + '_' + this.hasta + '.xlsx';
            try {
                var resp = await fetch(u('/api/reportes/toallas/exportar?' + this.params().toString()));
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
            return 'Toallas · ' + rango + ' · ' + h;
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
