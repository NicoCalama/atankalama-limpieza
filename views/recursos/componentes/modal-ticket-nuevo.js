/**
 * modal-ticket-nuevo.js — Lógica del modal reutilizable "Reportar un problema".
 * Ver modal-ticket-nuevo.php para el markup y cómo se abre/consume.
 *
 * v7.29: pregunta una cosa a la vez (dec. 20): ¿En qué hotel? → ¿En qué lugar? → ¿Qué pieza? / ¿Qué área?
 * (solo si el lugar lo pide) → ¿Dónde? → el detalle (¿Qué pasó? opcional, comentario, fotos). Los datos
 * salen de GET /api/tickets/para-reportar (hoteles, piezas y áreas; basta tickets.crear) y de
 * GET /api/listas/ticket_tipo (la clasificación visible de cada hotel). El título lo arma el servidor.
 */

// Plazo para enviar un reporte. Con mala señal (pisos 800/900, datos prepago) el
// "Enviando..." podía girar minutos sin decir nada; pasado este plazo se corta y se
// ofrece reintentar. Holgado a propósito: 3 fotos comprimidas por 3G tardan ~20 s.
var TICKET_PLAZO_ENVIO_MS = 60000;
// Desde cuándo avisar que la señal está lenta (sin cortar todavía).
var TICKET_AVISO_LENTO_MS = 10000;
// v7.29: cuántas opciones se muestran sin buscador (y cuántas piezas sugiere al escribir).
var TICKET_OPCIONES_SIN_BUSCADOR = 8;
// Errores del POST que significan «la lista cambió»: se recargan los datos y se vuelve a elegir el lugar.
var TICKET_ERRORES_DE_LUGAR = ['OPCION_INVALIDA', 'NIVEL_INCOMPLETO', 'LUGAR_INVALIDO', 'PIEZA_REQUERIDA', 'AREA_REQUERIDA'];

// Clave de idempotencia de un reporte: se genera al primer envío y se reusa en sus
// reintentos. Si la respuesta se perdió pero el ticket sí se creó, el servidor devuelve
// ese mismo ticket en vez de duplicarlo (TicketService::crear). El servidor acepta
// hasta 64 caracteres.
function nuevaClaveIdempotencia() {
    try {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        var bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        return Array.from(bytes, function (b) { return b.toString(16).padStart(2, '0'); }).join('');
    } catch (e) {
        return Date.now().toString(36) + '-' + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
    }
}

// POST multipart con plazo. apiPostForm() no corta nunca, por eso el modal usa esta.
// Devuelve el JSON de la respuesta; lanza AbortError si se cumple el plazo, TypeError si
// no hubo conexión y SyntaxError si el servidor no respondió JSON. Con la sesión vencida
// (401) manda al login, igual que apiFetch().
async function enviarReporteConPlazo(url, formData, plazoMs) {
    var ctrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var temporizador = ctrl ? setTimeout(function () { ctrl.abort(); }, plazoMs) : null;
    try {
        var resp = await fetch((window.BASE_PATH || '') + url, {
            method: 'POST',
            body: formData,
            signal: ctrl ? ctrl.signal : undefined,
        });
        if (resp.status === 401) {
            window.location.href = (window.BASE_PATH || '') + '/login';
            return { ok: false, error: { mensaje: 'Tu sesión se venció. Vuelve a entrar para enviar el reporte.' } };
        }
        return await resp.json();
    } finally {
        if (temporizador) clearTimeout(temporizador);
    }
}

// v7.29: sin tildes ni mayúsculas (el molde es el buscador de cambio-tarea.php).
function normalizarTextoTicket(texto) {
    return String(texto || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
}

// v7.29 (dec. 18 y 22): el ÚNICO filtro del modal, para niveles, piezas y áreas. Cada palabra escrita
// tiene que estar en el texto; primero lo exacto, después lo que empieza así y al final lo que lo
// contiene, sin cambiar el orden de la lista dentro de cada grupo.
function filtrarOpciones(lista, texto, campo) {
    var buscado = normalizarTextoTicket(texto);
    var palabras = buscado.split(/\s+/).filter(Boolean);
    if (palabras.length === 0) return lista.slice();
    var grupos = [[], [], []];
    lista.forEach(function (o) {
        var valor = normalizarTextoTicket(o[campo]);
        if (!palabras.every(function (w) { return valor.indexOf(w) !== -1; })) return;
        grupos[valor === buscado ? 0 : (valor.indexOf(buscado) === 0 ? 1 : 2)].push(o);
    });
    return grupos[0].concat(grupos[1], grupos[2]);
}

function modalTicketNuevo(puedeAsignar, puedeEditarPrioridad) {
    return {
        abierto: false,
        enviando: false,
        error: null,
        // Aviso suave (no es error): la pieza o el área precargada ya no se puede elegir.
        aviso: '',
        // Ticket recién creado ({ id, titulo, fotosFallidas }). Mientras exista, el modal muestra la
        // confirmación en vez del formulario: antes, al reportar desde la pieza o el Inicio,
        // el modal se cerraba sin decir nada y el trabajador no sabía si había llegado.
        resultado: null,
        idempotencyKey: null,
        senalLenta: false,
        // Fotos que se están comprimiendo: mientras haya alguna no se puede enviar, o esa
        // foto quedaría fuera del reporte sin que nadie lo note.
        procesandoFotos: 0,
        _generacion: 0, // cambia en cada reset(): una compresión vieja no se mete en otro reporte
        puedeAsignar: puedeAsignar,
        puedeEditarPrioridad: puedeEditarPrioridad,
        usuariosAsignables: [], // cargados on-demand, solo si puedeAsignar
        fotos: [], // [{ file, url }] — máx. 3, el server vuelve a validar igual
        // v7.21: cámara propia (camara-fotos.js) si el navegador la permite; si no, la del teléfono.
        camaraPropia: typeof camaraFotosDisponible === 'function' && camaraFotosDisponible(),

        // v7.29: lo que se elige. Se pide una vez por página (y de nuevo si el servidor dice que cambió).
        datos: { hoteles: [], piezas: [], areas: [], nodos: [] },
        _datosCargados: false,
        cargandoDatos: false,
        errorDatos: '',
        paso: 'hotel', // 'hotel' | 'lugar' | 'cual' | 'donde' | 'detalle'
        buscar: '',
        _precargaId: null, // la pieza o el área con que se abrió, hasta que se aplica
        form: {
            hotel_id: null,
            lugar_id: null,
            habitacion_id: null,
            donde_id: null,
            que_paso_id: null,
            comentario: '', // v7.9: opcional, máx. 500 — mantención ve el detalle
            asignadoIds: [],
            prioridad: 'normal',
        },

        // detail: { habitacionId } opcional — desde la ficha de una pieza o un área, o desde el Inicio.
        async abrir(detail) {
            this.reset();
            this.abierto = true;
            detail = detail || {};
            this._precargaId = detail.habitacionId ? Number(detail.habitacionId) : null;
            var generacion = this._generacion;
            await this.cargarDatos(false);
            if (generacion !== this._generacion) return; // se abrió otro reporte mientras cargaba
            this.aplicarPrecargaPendiente();
            this.cargarAsignables();
        },

        // La pieza o el área con que se abrió el modal se aplica cuando los datos están: al abrir o, si la
        // primera carga falló, al tocar «Reintentar».
        aplicarPrecargaPendiente() {
            if (!this._datosCargados || this._precargaId === null) return;
            var id = this._precargaId;
            this._precargaId = null;
            this.aplicarPrecarga(id);
        },

        cerrar() {
            // Mientras envía no se cierra (ni con la X ni tocando afuera): el resultado
            // quedaría oculto y el trabajador no sabría si el reporte llegó.
            if (this.enviando) return;
            this.abierto = false;
            this.limpiarFotos();
        },

        reset() {
            this.form = { hotel_id: null, lugar_id: null, habitacion_id: null, donde_id: null, que_paso_id: null, comentario: '', asignadoIds: [], prioridad: 'normal' };
            this.paso = 'hotel';
            this.buscar = '';
            this._precargaId = null;
            this.error = null;
            this.aviso = '';
            this.enviando = false;
            this.resultado = null;
            this.idempotencyKey = null; // reporte nuevo: clave nueva
            this.senalLenta = false;
            this.procesandoFotos = 0;
            this._generacion++;
            this.limpiarFotos();
        },

        // ── Datos ───────────────────────────────────────────────────────────

        // Los dos pedidos van en paralelo y el formulario queda listo solo si llegan los dos.
        async cargarDatos(forzar) {
            if (this._datosCargados && !forzar) return;
            this.cargandoDatos = true;
            this.errorDatos = '';
            try {
                var respuestas = await Promise.all([
                    apiFetch('/api/tickets/para-reportar'),
                    apiFetch('/api/listas/ticket_tipo'),
                ]);
                var rLugares = respuestas[0];
                var rNodos = respuestas[1];
                if (rLugares && rLugares.ok && rNodos && rNodos.ok) {
                    this.datos = {
                        hoteles: rLugares.data.hoteles || [],
                        piezas: rLugares.data.piezas || [],
                        areas: rLugares.data.areas || [],
                        nodos: rNodos.data.opciones || [],
                    };
                    this._datosCargados = true;
                } else {
                    this._datosCargados = false;
                    this.errorDatos = 'No pudimos cargar el formulario. Revisa tu señal.';
                }
            } catch (e) {
                this._datosCargados = false;
                this.errorDatos = 'No pudimos cargar el formulario. Revisa tu señal.';
            } finally {
                this.cargandoDatos = false;
            }
        },

        async reintentarDatos() {
            var generacion = this._generacion;
            await this.cargarDatos(true);
            if (generacion === this._generacion) this.aplicarPrecargaPendiente();
        },

        // Quien puede asignar ve la lista de personas; va aparte y no bloquea el formulario.
        async cargarAsignables() {
            if (!this.puedeAsignar || this.usuariosAsignables.length > 0) return;
            try {
                var ru = await apiFetch('/api/tickets/usuarios-asignables');
                if (ru && ru.ok) this.usuariosAsignables = ru.data.usuarios || [];
            } catch (e) {
                // Sin la lista se puede reportar igual; asignar queda para después.
            }
        },

        // ── Lo que hay para elegir ─────────────────────────────────────────

        hotel() {
            var id = this.form.hotel_id;
            return this.datos.hoteles.find(function (h) { return h.id === id; }) || null;
        },

        nodo(id) {
            return this.datos.nodos.find(function (n) { return n.id === id; }) || null;
        },

        lugar() {
            return this.form.lugar_id !== null ? this.nodo(this.form.lugar_id) : null;
        },

        piezasDe(hotelId) {
            return this.datos.piezas.filter(function (p) { return p.hotel_id === hotelId; });
        },

        areasDe(hotelId) {
            return this.datos.areas.filter(function (a) { return a.hotel_id === hotelId; });
        },

        // Los lugares del hotel. Los que piden pieza o área salen solo si el hotel tiene alguna disponible.
        lugaresDe(hotelId) {
            var self = this;
            return this.datos.nodos.filter(function (n) {
                if (n.hotel_id !== hotelId || n.padre_id !== 0) return false;
                if (n.pide === 'pieza') return self.piezasDe(hotelId).length > 0;
                if (n.pide === 'area') return self.areasDe(hotelId).length > 0;
                return true;
            });
        },

        hijosDe(id) {
            return this.datos.nodos.filter(function (n) { return n.padre_id === id; });
        },

        habitacion() {
            var id = this.form.habitacion_id;
            if (id === null) return null;
            var lista = this.lugar() && this.lugar().pide === 'area' ? this.datos.areas : this.datos.piezas;
            return lista.find(function (x) { return x.id === id; }) || null;
        },

        // Las opciones del paso abierto, como { id, texto } para la grilla y el buscador.
        opcionesPaso() {
            var hotelId = this.form.hotel_id;
            if (this.paso === 'hotel') {
                return this.datos.hoteles.map(function (h) { return { id: h.id, texto: h.nombre }; });
            }
            if (this.paso === 'lugar') {
                return this.lugaresDe(hotelId).map(function (n) { return { id: n.id, texto: n.nombre }; });
            }
            if (this.paso === 'cual') {
                return this.lugar() && this.lugar().pide === 'area'
                    ? this.areasDe(hotelId).map(function (a) { return { id: a.id, texto: a.nombre }; })
                    : this.piezasDe(hotelId).map(function (p) { return { id: p.id, texto: p.numero }; });
            }
            if (this.paso === 'donde') {
                return this.hijosDe(this.form.lugar_id).map(function (n) { return { id: n.id, texto: n.nombre }; });
            }
            return this.hijosDe(this.form.donde_id).map(function (n) { return { id: n.id, texto: n.nombre }; });
        },

        esPasoPieza() {
            return this.paso === 'cual' && !!this.lugar() && this.lugar().pide === 'pieza';
        },

        // En «¿Qué pieza?» siempre (se escribe el número); en los demás pasos, con más de 8 opciones.
        conBuscador() {
            return this.esPasoPieza() || this.opcionesPaso().length > TICKET_OPCIONES_SIN_BUSCADOR;
        },

        // Teclado numérico si todas las piezas del hotel son números (dec. D).
        tecladoBuscar() {
            if (!this.esPasoPieza()) return 'text';
            var soloNumeros = this.piezasDe(this.form.hotel_id).every(function (p) { return /^[0-9]+$/.test(p.numero); });
            return soloNumeros ? 'numeric' : 'text';
        },

        // Lo que se muestra en la grilla: en «¿Qué pieza?» aparece al escribir, con hasta 8 sugerencias.
        opcionesVisibles() {
            var opciones = this.opcionesPaso();
            if (this.esPasoPieza()) {
                if (this.buscar.trim() === '') return [];
                return filtrarOpciones(opciones, this.buscar, 'texto').slice(0, TICKET_OPCIONES_SIN_BUSCADOR);
            }
            return this.conBuscador() ? filtrarOpciones(opciones, this.buscar, 'texto') : opciones;
        },

        sinCoincidencias() {
            if (!this.conBuscador() || this.buscar.trim() === '' || this.opcionesVisibles().length > 0) return '';
            if (this.esPasoPieza()) {
                return 'No hay una pieza ' + this.buscar.trim() + ' en ' + (this.hotel() ? this.hotel().nombre : 'este hotel') + '. Revisa el número.';
            }
            return 'No hay opciones que coincidan con lo que escribiste.';
        },

        pregunta() {
            if (this.paso === 'hotel') return '¿En qué hotel?';
            if (this.paso === 'lugar') return '¿En qué lugar?';
            if (this.paso === 'cual') return this.lugar() && this.lugar().pide === 'area' ? '¿Qué área?' : '¿Qué pieza?';
            if (this.paso === 'donde') return '¿Dónde?';
            return '¿Qué pasó? (opcional)';
        },

        placeholderBuscar() {
            if (this.esPasoPieza()) return 'Escribe el número de la pieza';
            return 'Buscar en esta lista';
        },

        // Enter solo elige si hay una coincidencia exacta y única (el formulario no se envía con Enter).
        elegirConEnter() {
            var buscado = normalizarTextoTicket(this.buscar);
            if (buscado === '') return;
            var exactas = this.opcionesVisibles().filter(function (o) { return normalizarTextoTicket(o.texto) === buscado; });
            if (exactas.length === 1) this.elegir(exactas[0].id);
        },

        // ── Elegir y volver ────────────────────────────────────────────────

        elegir(id) {
            if (this.enviando) return;
            this.error = null;
            this.aviso = '';
            this.buscar = '';
            // Cambiar lo elegido después de un envío sin confirmar es otro reporte: con la misma clave, el
            // servidor devolvería el ticket del primer intento (con el lugar de antes).
            this.idempotencyKey = null;
            if (this.paso === 'hotel') {
                this.form.hotel_id = id;
                this.paso = 'lugar';
            } else if (this.paso === 'lugar') {
                this.form.lugar_id = id;
                this.paso = this.lugar() && this.lugar().pide ? 'cual' : 'donde';
            } else if (this.paso === 'cual') {
                this.form.habitacion_id = id;
                this.paso = 'donde';
            } else if (this.paso === 'donde') {
                this.form.donde_id = id;
                this.form.que_paso_id = null;
                this.paso = 'detalle';
            } else {
                // ¿Qué pasó? se marca y se desmarca: otro toque lo quita.
                this.form.que_paso_id = this.form.que_paso_id === id ? null : id;
            }
        },

        estaElegida(id) {
            return this.paso === 'detalle' && this.form.que_paso_id === id;
        },

        // Migas (dec. 17): hotel › lugar (con la pieza o el área en la misma miga) › dónde.
        migas() {
            var m = [];
            var hotel = this.hotel();
            if (!hotel) return m;
            m.push({ clave: 'hotel', texto: hotel.nombre });
            var lugar = this.lugar();
            if (!lugar) return m;
            var hab = this.habitacion();
            var texto = lugar.nombre;
            if (lugar.pide === 'pieza' && hab) texto = lugar.nombre + ' ' + hab.numero;
            if (lugar.pide === 'area' && hab) texto = hab.nombre;
            m.push({ clave: 'lugar', texto: texto });
            if (this.form.donde_id !== null && this.nodo(this.form.donde_id)) {
                m.push({ clave: 'donde', texto: this.nodo(this.form.donde_id).nombre });
            }
            return m;
        },

        // Tocar una miga vuelve a ese paso y borra lo que viene después.
        volverA(clave) {
            if (this.enviando) return;
            this.error = null;
            this.aviso = '';
            this.buscar = '';
            this.idempotencyKey = null; // otro reporte (ver elegir())
            if (clave === 'hotel') {
                this.form.hotel_id = null;
                this.form.lugar_id = null;
                this.form.habitacion_id = null;
                this.paso = 'hotel';
            } else if (clave === 'lugar') {
                var lugar = this.lugar();
                if (lugar && lugar.pide && this.form.habitacion_id !== null) {
                    this.paso = 'cual';     // «Pieza 410» vuelve a «¿Qué pieza?»
                } else {
                    this.form.lugar_id = null;
                    this.paso = 'lugar';    // en «¿Qué pieza?», la miga «Pieza» vuelve a «¿En qué lugar?»
                }
                this.form.habitacion_id = null;
            } else {
                this.paso = 'donde';
            }
            this.form.donde_id = null;
            this.form.que_paso_id = null;
        },

        // Desde la ficha de una pieza o un área, o desde el Inicio: hotel, lugar y cuál ya puestos.
        aplicarPrecarga(habitacionId) {
            var pieza = this.datos.piezas.find(function (p) { return p.id === habitacionId; });
            var area = pieza ? null : this.datos.areas.find(function (a) { return a.id === habitacionId; });
            var hab = pieza || area;
            var marca = pieza ? 'pieza' : 'area';
            var lugar = hab ? this.lugaresDe(hab.hotel_id).find(function (n) { return n.pide === marca; }) : null;
            if (!hab || !lugar) {
                this.aviso = 'Esa pieza o área ya no está disponible para reportar. Elige dónde fue.';
                if (hab && this.hotelDisponible(hab.hotel_id)) {
                    this.form.hotel_id = hab.hotel_id;
                    this.paso = 'lugar';
                }
                return;
            }
            this.form.hotel_id = hab.hotel_id;
            this.form.lugar_id = lugar.id;
            this.form.habitacion_id = hab.id;
            this.paso = 'donde';
        },

        hotelDisponible(id) {
            return this.datos.hoteles.some(function (h) { return h.id === id; });
        },

        // ── Fotos ──────────────────────────────────────────────────────────

        async onFotosSeleccionadas(event) {
            var espacio = 3 - this.fotos.length - this.procesandoFotos;
            var archivos = Array.from(event.target.files || []).slice(0, Math.max(0, espacio));
            event.target.value = ''; // permite volver a elegir el mismo archivo si se saca y se agrega de nuevo
            var generacion = this._generacion;
            this.procesandoFotos += archivos.length;
            // Comprimir antes de mostrar/subir — ver comprimirFotoParaSubir() en app.js.
            for (var i = 0; i < archivos.length; i++) {
                var comprimido = await comprimirFotoParaSubir(archivos[i], 1600, 0.8);
                if (generacion !== this._generacion) return; // se abrió otro reporte mientras tanto
                this.fotos.push({ file: comprimido, url: URL.createObjectURL(comprimido) });
                this.procesandoFotos = Math.max(0, this.procesandoFotos - 1);
            }
        },

        // v7.21: hasta 3 fotos seguidas con la cámara propia. Llegan ya comprimidas.
        async tomarFotos() {
            var espacio = 3 - this.fotos.length - this.procesandoFotos;
            if (espacio <= 0 || this.enviando) return;
            var generacion = this._generacion;
            var archivos = await abrirCamaraFotos({ max: espacio });
            if (generacion !== this._generacion) return; // se abrió otro reporte mientras tanto
            var self = this;
            archivos.slice(0, Math.max(0, 3 - this.fotos.length - this.procesandoFotos)).forEach(function (archivo) {
                self.fotos.push({ file: archivo, url: URL.createObjectURL(archivo) });
            });
        },

        quitarFoto(idx) {
            URL.revokeObjectURL(this.fotos[idx].url);
            this.fotos.splice(idx, 1);
        },

        limpiarFotos() {
            this.fotos.forEach(function (f) { URL.revokeObjectURL(f.url); });
            this.fotos = [];
        },

        // ── Asignar al crear ───────────────────────────────────────────────

        // Grupos/selección: mismo criterio (agrupar por perfil, alfabético) y mismo patrón
        // de atajos de grupo completo que tickets.js usa para asignar un ticket ya creado —
        // funciones compartidas en app.js para no tener el algoritmo duplicado en dos archivos.
        gruposAsignables() {
            return agruparUsuariosPorPerfil(this.usuariosAsignables);
        },

        toggleResponsable(id) {
            id = Number(id);
            var idx = this.form.asignadoIds.indexOf(id);
            if (idx >= 0) {
                this.form.asignadoIds.splice(idx, 1);
            } else {
                this.form.asignadoIds.push(id);
            }
        },

        estaResponsableSeleccionado(id) {
            return this.form.asignadoIds.indexOf(Number(id)) >= 0;
        },

        // v7.22: «Mantenimiento» son quienes atienden tickets (permiso tickets.aviso_mantencion, que marca
        // el servidor en usuarios-asignables), no un nombre de rol. Los otros atajos siguen por perfil.
        idsDelGrupo(nombreRol) {
            if (nombreRol === 'Mantenimiento') {
                return this.usuariosAsignables
                    .filter(function (u) { return u.aviso_mantencion; })
                    .map(function (u) { return Number(u.id); });
            }
            return filtrarIdsPorRol(this.usuariosAsignables, nombreRol);
        },

        asignarGrupo(nombreRol) {
            var ids = this.idsDelGrupo(nombreRol);
            if (ids.length === 0) {
                this.mostrarErrorGrupo(nombreRol);
                return;
            }

            var self = this;
            var todosEstan = ids.every(function (id) {
                return self.form.asignadoIds.indexOf(id) >= 0;
            });

            if (todosEstan) {
                this.form.asignadoIds = this.form.asignadoIds.filter(function (id) {
                    return ids.indexOf(id) === -1;
                });
            } else {
                var nuevoSet = new Set(this.form.asignadoIds.concat(ids));
                this.form.asignadoIds = Array.from(nuevoSet);
            }
        },

        estaGrupoSeleccionado(nombreRol) {
            var ids = this.idsDelGrupo(nombreRol);
            if (ids.length === 0) return false;
            var self = this;
            return ids.every(function (id) {
                return self.form.asignadoIds.indexOf(id) >= 0;
            });
        },

        limpiarResponsables() {
            this.form.asignadoIds = [];
        },

        mostrarErrorGrupo(nombreRol) {
            this.error = 'No hay usuarios activos para el grupo ' + nombreRol + '.';
        },

        // ── Enviar ─────────────────────────────────────────────────────────

        // Hotel, lugar, la pieza o el área si el lugar la pide, y dónde (dec. 13).
        formValido() {
            var lugar = this.lugar();
            return this.form.hotel_id !== null && lugar !== null
                && (!lugar.pide || this.form.habitacion_id !== null)
                && this.form.donde_id !== null;
        },

        textoBotonEnviar() {
            if (this.enviando) return 'Enviando...';
            if (this.procesandoFotos > 0) return 'Procesando foto...';
            // Ya hubo un intento que no se confirmó: el mismo reporte, con la misma clave.
            return this.idempotencyKey ? 'Reintentar' : 'Crear ticket';
        },

        async crear() {
            if (!this.formValido() || this.enviando || this.procesandoFotos > 0) return;
            this.enviando = true;
            this.error = null;
            this.senalLenta = false;
            if (!this.idempotencyKey) this.idempotencyKey = nuevaClaveIdempotencia();
            var self = this;
            var avisoLento = setTimeout(function () { self.senalLenta = true; }, TICKET_AVISO_LENTO_MS);
            try {
                // El servidor arma el título con lo elegido («Atan INN · Pieza 410 · Inodoro · Fuga de agua»);
                // la descripción es el comentario si lo escribieron (v7.9) o, si no, el mismo título.
                var datos = new FormData();
                datos.append('formulario', 'v729');
                datos.append('hotel_id', this.form.hotel_id);
                datos.append('tipo_id', this.form.que_paso_id !== null ? this.form.que_paso_id : this.form.donde_id);
                if (this.form.habitacion_id !== null) datos.append('habitacion_id', this.form.habitacion_id);
                if (this.form.comentario.trim() !== '') datos.append('comentario', this.form.comentario.trim());
                datos.append('prioridad', this.puedeEditarPrioridad ? this.form.prioridad : 'normal');
                if (this.puedeAsignar) {
                    this.form.asignadoIds.forEach(function (id) { datos.append('usuario_ids[]', id); });
                }
                this.fotos.forEach(function (f) { datos.append('fotos[]', f.file); });
                datos.append('idempotency_key', this.idempotencyKey);

                var r = await enviarReporteConPlazo('/api/tickets', datos, TICKET_PLAZO_ENVIO_MS);
                if (r && r.ok) {
                    // adjuntos_fallidos no aborta la creación (ver TicketsController::crear):
                    // la confirmación avisa cuántas fotos no subieron.
                    var fallidas = r.data.adjuntos_fallidos || [];
                    this.$dispatch('ticket-creado', Object.assign({}, r.data.ticket, {
                        _adjuntos_fallidos: fallidas,
                    }));
                    this.resultado = { id: r.data.ticket.id, titulo: r.data.ticket.titulo, fotosFallidas: fallidas.length };
                    this.idempotencyKey = null;
                    this.limpiarFotos();
                } else {
                    var codigo = r && r.error && r.error.codigo;
                    this.error = (r && r.error && r.error.mensaje) || 'No pudimos crear el ticket.';
                    if (TICKET_ERRORES_DE_LUGAR.indexOf(codigo) >= 0) {
                        // El modal recarga la lista solo: no hace falta recargar la página (y se perderían
                        // el comentario y las fotos).
                        this.error = 'La lista cambió mientras elegías. Elige de nuevo dónde fue: tu comentario y tus fotos se mantienen.';
                        await this.rehacerLugar();
                    }
                }
            } catch (e) {
                // Plazo cumplido, sin conexión o respuesta que no es JSON: no sabemos si llegó.
                // Reintentar es seguro porque va con la misma clave de idempotencia.
                this.error = e && e.name === 'AbortError'
                    ? 'La señal está muy lenta y no alcanzamos a confirmar el envío. Toca «Reintentar»: si el reporte ya había llegado, no se va a duplicar.'
                    : 'No pudimos confirmar el envío. Revisa tu señal y toca «Reintentar»: si el reporte ya había llegado, no se va a duplicar.';
            } finally {
                clearTimeout(avisoLento);
                this.enviando = false;
                this.senalLenta = false;
            }
        },

        // La lista cambió mientras la persona elegía: se recarga y se vuelve a elegir el lugar (conservando
        // el hotel si sigue disponible). El comentario y las fotos se quedan.
        async rehacerLugar() {
            var hotelId = this.form.hotel_id;
            await this.cargarDatos(true);
            this.form.lugar_id = null;
            this.form.habitacion_id = null;
            this.form.donde_id = null;
            this.form.que_paso_id = null;
            this.buscar = '';
            this.idempotencyKey = null; // es otro reporte: el anterior no se creó
            if (this._datosCargados && this.hotelDisponible(hotelId)) {
                this.paso = 'lugar';
            } else {
                this.form.hotel_id = null;
                this.paso = 'hotel';
            }
        },
    };
}
