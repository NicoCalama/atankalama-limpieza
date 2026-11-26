/**
 * Ajustes → Checklists y listas → pestaña «Listas» (v7.3). La vista es views/ajustes/listas-opciones.php,
 * que vive dentro de un <template x-if>: por eso el componente se define acá y se carga afuera (un <script>
 * insertado por x-if no se ejecuta).
 *
 * v7.29: «Clasificación de problemas» (lista ticket_tipo) es un árbol por hotel, Lugar › Dónde › Qué pasó:
 * se elige el hotel arriba, «Abrir» baja un nivel y las migas o «Volver» suben. Se edita igual que las
 * demás (renombrar, agregar, activar/desactivar, ordenar, «Así lo ve»). Los lugares fijos («Pieza» y
 * «Áreas comunes») no se apagan. No hay borrar, mover de rama ni copiar de otro hotel (decisiones 14 y 15).
 * Todo nombre va con x-text, nunca como HTML.
 */
function listasOpcionesApp() {
    // Qué es cada lista y quién la ve (el orden de las tarjetas). La v7.4 suma el mensaje a la mucama y
    // las dos listas de tickets.
    var LISTAS = {
        rechazo:      { id: 'rechazo',      icono: 'x-circle',         titulo: 'Rechazar una habitación',         quien: 'la supervisora', quienCorto: 'la supervisora', cuando: 'al rechazar en la inspección, además de marcar los ítems fallidos', ejemplo: 'Baño sucio' },
        // v7.11: la pieza sale de la bandeja y queda como las que aprueba el sistema.
        sin_inspeccion: { id: 'sin_inspeccion', icono: 'door-closed',   titulo: 'No se pudo inspeccionar',         quien: 'la supervisora', quienCorto: 'la supervisora', cuando: 'cuando no puede inspeccionar una pieza, por ejemplo porque ya hay un huésped', ejemplo: 'Huésped en la pieza' },
        reasignar:    { id: 'reasignar',    icono: 'arrow-left-right', titulo: 'Cambiar de persona',              quien: 'la supervisora', quienCorto: 'la supervisora', cuando: 'al reasignar una habitación, también al arrastrarla en el tablero', ejemplo: 'Sobrecarga de trabajo' },
        // v7.16: en «Cambio Tarea», a qué otra área fue a apoyar alguien de Aseo (sus horas ahí se descuentan del bono).
        area_apoyo:   { id: 'area_apoyo',   icono: 'shuffle',          titulo: 'Áreas de Cambio Tarea',           quien: 'la supervisora', quienCorto: 'la supervisora', cuando: 'al anotar en «Cambio Tarea» las horas que alguien de Aseo estuvo en otra área', ejemplo: 'Recepción' },
        saltar:       { id: 'saltar',       icono: 'skip-forward',     titulo: 'No puedo limpiarla ahora',        quien: 'la trabajadora', quienCorto: 'la trabajadora', cuando: 'cuando no puede entrar o terminar una habitación de su cola', ejemplo: 'Falta un insumo' },
        no_recepcion: { id: 'no_recepcion', icono: 'concierge-bell',   titulo: 'NO de la inspección pre-entrega', quien: 'Recepción',      quienCorto: 'Recepción',      cuando: 'al marcar NO antes de entregar la pieza', ejemplo: 'Mal olor' },
        nota_recepcion:   { id: 'nota_recepcion',   icono: 'sticky-note',     titulo: 'Mensaje a la mucama',  quien: 'Recepción',    quienCorto: 'Recepción',    cuando: 'al dejarle un mensaje en la habitación (puede elegir varios)', ejemplo: 'Cama extra' },
        // v7.29: un árbol por hotel. Un ejemplo por nivel: Lugar, Dónde y Qué pasó.
        ticket_tipo:      { id: 'ticket_tipo',      icono: 'wrench',          titulo: 'Clasificación de problemas', quien: 'quien reporta', quienCorto: 'quien reporta', cuando: 'al reportar un problema: el lugar, dónde fue y qué pasó, con una lista por hotel', arbol: true, ejemplos: ['Lavandería', 'Inodoro', 'Fuga de agua'] },
        ticket_respuesta: { id: 'ticket_respuesta', icono: 'message-square',  titulo: 'Respuestas de un ticket', quien: 'quien atiende el ticket', quienCorto: 'quien comenta', cuando: 'al comentar un ticket', ejemplo: 'En reparación' },
    };

    // v7.29: los niveles de la clasificación, como se llaman en Ajustes y como pregunta quien reporta (dec. 20).
    var NIVELES = ['Lugar', 'Dónde', 'Qué pasó'];
    var PREGUNTAS = ['¿En qué lugar?', '¿Dónde?', '¿Qué pasó? (opcional)'];
    var MARCAS = { pieza: 'Pide el número de pieza', area: 'Pide el área' };

    return {
        resumen: null,      // { lista: {activas, total, hoteles?} }
        cargando: false,
        error: '',
        grupos: [
            { titulo: 'Supervisora', listas: [LISTAS.rechazo, LISTAS.sin_inspeccion, LISTAS.reasignar, LISTAS.area_apoyo] },
            { titulo: 'Trabajadora', listas: [LISTAS.saltar] },
            { titulo: 'Recepción',   listas: [LISTAS.no_recepcion, LISTAS.nota_recepcion] },
            { titulo: 'Tickets',     listas: [LISTAS.ticket_tipo, LISTAS.ticket_respuesta] },
        ],
        editor: {
            abierto: false, lista: null, opciones: [], cargando: false, error: '', guardando: false,
            editandoId: null, editandoNombre: '', nuevoNombre: '', seq: 0, maxNombre: 60,
            // v7.29, solo en el árbol: el hotel que se edita, todos sus nodos y el camino abierto ([{id, nombre}]).
            hotelId: null, nodos: [], ruta: [],
        },
        toast: { visible: false, mensaje: '', tipo: 'ok' },
        toastTimer: null,

        async cargar() {
            this.cargando = true;
            this.error = '';
            try {
                var r = await apiFetch('/api/listas');
                if (!r || !r.ok) {
                    this.error = (r && r.error && r.error.mensaje) || 'No pudimos cargar las listas, intenta de nuevo en un momento.';
                    return;
                }
                var resumen = {};
                (r.data.listas || []).forEach(function (l) { resumen[l.lista] = l; });
                this.resumen = resumen;
            } catch (e) {
                this.error = 'No pudimos cargar las listas, intenta de nuevo en un momento.';
            } finally {
                this.cargando = false;
                this.$nextTick(function () { lucide.createIcons(); });
            }
        },

        conteo(id) {
            var l = this.resumen && this.resumen[id];
            if (!l) return '';
            if (l.hoteles) {
                if (l.hoteles.length === 0) return 'Sin hoteles activos';
                return l.hoteles.map(function (h) {
                    return h.nombre + ': ' + h.lugares + (h.lugares === 1 ? ' lugar' : ' lugares');
                }).join(' · ');
            }
            var activas = l.activas + (l.activas === 1 ? ' opción activa' : ' opciones activas');
            var inactivas = l.total - l.activas;
            return inactivas > 0 ? activas + ' · ' + inactivas + ' desactivada' + (inactivas === 1 ? '' : 's') : activas;
        },

        // ── Árbol (v7.29) ──────────────────────────────────────────────────

        esArbol() {
            return !!(this.editor.lista && this.editor.lista.arbol);
        },

        hoteles() {
            var l = this.resumen && this.resumen.ticket_tipo;
            return (l && l.hoteles) || [];
        },

        hotelNombre() {
            var id = this.editor.hotelId;
            var h = this.hoteles().find(function (x) { return x.id === id; });
            return h ? h.nombre : '';
        },

        nivel() {
            return this.editor.ruta.length + 1;
        },

        tituloNivel() {
            return NIVELES[this.nivel() - 1];
        },

        pregunta() {
            return PREGUNTAS[this.nivel() - 1];
        },

        marca(o) {
            return o.pide ? MARCAS[o.pide] || '' : '';
        },

        padreActual() {
            var ruta = this.editor.ruta;
            return ruta.length ? ruta[ruta.length - 1].id : 0;
        },

        // Los nodos del nivel abierto, en su orden (son los mismos objetos de editor.nodos).
        opcionesNivel() {
            var padre = this.padreActual();
            return this.editor.nodos
                .filter(function (n) { return n.padre_id === padre; })
                .sort(function (a, b) { return a.orden - b.orden || a.id - b.id; });
        },

        visiblesNivel() {
            return this.editor.opciones.filter(function (o) { return o.visible; });
        },

        // El hotel elegido todavía no tiene su lista (se siembra al habilitar el hotel: no se arma a mano).
        sinListaDelHotel() {
            return this.esArbol() && this.editor.hotelId !== null && !this.editor.cargando
                && !this.editor.error && this.editor.nodos.length === 0;
        },

        // ¿Lo de este nivel queda escondido porque algo de más arriba está apagado?
        nivelApagado() {
            var ids = this.editor.ruta.map(function (r) { return r.id; });
            return this.editor.nodos.some(function (n) { return ids.indexOf(n.id) >= 0 && !n.activo; });
        },

        refrescarNivel() {
            this.editor.opciones = this.opcionesNivel();
            this.editor.editandoId = null;
            this.$nextTick(function () { lucide.createIcons(); });
        },

        elegirHotel(id) {
            if (this.editor.guardando) return;
            this.editor.hotelId = Number(id);
            this.editor.ruta = [];
            this.editor.nodos = [];
            this.editor.opciones = [];
            this.editor.nuevoNombre = '';  // lo escrito era para el otro hotel
            this.editor.editandoId = null;
            this.cargarOpciones();
        },

        abrirNodo(o) {
            if (this.nivel() >= NIVELES.length || this.editor.guardando) return;
            this.editor.ruta = this.editor.ruta.concat([{ id: o.id, nombre: o.nombre }]);
            this.editor.nuevoNombre = '';
            this.refrescarNivel();
        },

        volver() {
            this.irA(this.editor.ruta.length - 1);
        },

        // Deja abiertos los primeros `cuantos` niveles del camino (0 = los lugares).
        irA(cuantos) {
            if (this.editor.guardando) return;
            this.editor.ruta = this.editor.ruta.slice(0, Math.max(0, cuantos));
            this.editor.nuevoNombre = '';
            this.refrescarNivel();
        },

        placeholderNueva() {
            var l = this.editor.lista;
            if (!l) return 'Nueva opción';
            if (l.arbol) {
                return 'Nuevo ' + (this.nivel() === 1 ? 'lugar' : this.nivel() === 2 ? 'dónde' : 'qué pasó') + ', ej: ' + l.ejemplos[this.nivel() - 1];
            }
            return 'Nueva opción, ej: ' + l.ejemplo;
        },

        // ── Editor ──────────────────────────────────────────────────────────

        abrir(lista) {
            this.editor.abierto = true;
            this.editor.lista = lista;
            this.editor.opciones = [];
            this.editor.nodos = [];
            this.editor.ruta = [];
            this.editor.editandoId = null;
            this.editor.nuevoNombre = '';
            if (lista.arbol) {
                var hoteles = this.hoteles();
                var actual = this.editor.hotelId;
                var sigue = hoteles.some(function (h) { return h.id === actual; });
                this.editor.hotelId = sigue ? actual : (hoteles.length ? hoteles[0].id : null);
                if (this.editor.hotelId === null) {
                    this.editor.seq++; // una carga que venía en camino ya no aplica
                    this.editor.cargando = false;
                    return; // sin hoteles activos: la vista lo avisa
                }
            }
            this.cargarOpciones();
        },

        cerrar() {
            if (this.editor.guardando) return;
            this.editor.abierto = false;
            this.editor.editandoId = null;
            this.cargar(); // los conteos de las tarjetas
        },

        async cargarOpciones() {
            if (!this.editor.lista) return;
            var seq = ++this.editor.seq;
            var arbol = this.esArbol();
            this.editor.cargando = true;
            this.editor.error = '';
            try {
                var url = '/api/listas/' + this.editor.lista.id + '?todos=1' + (arbol ? '&hotel_id=' + this.editor.hotelId : '');
                var r = await apiFetch(url);
                if (seq !== this.editor.seq) return;
                if (r && r.ok) {
                    this.editor.maxNombre = r.data.max_nombre || 60;
                    if (arbol) {
                        this.editor.nodos = r.data.opciones || [];
                        // Si un nodo del camino ya no está (otra pestaña, otro hotel), se vuelve hasta donde siga.
                        var ids = this.editor.nodos.map(function (n) { return n.id; });
                        var hasta = 0;
                        while (hasta < this.editor.ruta.length && ids.indexOf(this.editor.ruta[hasta].id) >= 0) hasta++;
                        this.editor.ruta = this.editor.ruta.slice(0, hasta);
                        this.editor.opciones = this.opcionesNivel();
                    } else {
                        this.editor.opciones = r.data.opciones || [];
                    }
                } else {
                    this.editor.error = (r && r.error && r.error.mensaje) || 'No pudimos cargar las opciones.';
                }
            } catch (e) {
                if (seq === this.editor.seq) this.editor.error = 'No pudimos cargar las opciones, intenta de nuevo en un momento.';
            } finally {
                if (seq === this.editor.seq) {
                    this.editor.cargando = false;
                    this.$nextTick(function () { lucide.createIcons(); });
                }
            }
        },

        mostrarToast(mensaje, tipo) {
            var self = this;
            this.toast = { visible: true, mensaje: mensaje, tipo: tipo || 'ok' };
            clearTimeout(this.toastTimer);
            this.toastTimer = setTimeout(function () { self.toast.visible = false; }, 2500);
        },

        errorDe(r, porDefecto) {
            return (r && r.error && r.error.mensaje) || porDefecto;
        },

        async agregar() {
            var nombre = this.editor.nuevoNombre.trim();
            if (nombre === '' || this.editor.guardando) return;
            this.editor.guardando = true;
            try {
                var cuerpo = { nombre: nombre };
                if (this.esArbol()) {
                    cuerpo.padre_id = this.padreActual();
                    cuerpo.hotel_id = this.editor.hotelId;
                }
                var r = await apiPost('/api/listas/' + this.editor.lista.id, cuerpo);
                if (r && r.ok) {
                    this.editor.nuevoNombre = '';
                    await this.cargarOpciones();
                    this.mostrarToast('Opción agregada');
                } else {
                    this.mostrarToast(this.errorDe(r, 'No pudimos agregar la opción.'), 'error');
                }
            } catch (e) {
                this.mostrarToast('No pudimos agregar la opción, intenta de nuevo en un momento.', 'error');
            } finally {
                this.editor.guardando = false;
            }
        },

        editar(o) {
            this.editor.editandoId = o.id;
            this.editor.editandoNombre = o.nombre;
            this.$nextTick(function () { lucide.createIcons(); });
        },

        async guardarNombre(o) {
            var nombre = this.editor.editandoNombre.trim();
            if (nombre === '' || nombre === o.nombre) {
                this.editor.editandoId = null;
                return;
            }
            try {
                var r = await apiPut('/api/listas/' + this.editor.lista.id + '/' + o.id, { nombre: nombre });
                if (r && r.ok) {
                    o.nombre = nombre;
                    this.editor.editandoId = null;
                    this.mostrarToast('Guardado');
                } else {
                    this.mostrarToast(this.errorDe(r, 'No pudimos guardar tu cambio.'), 'error');
                }
            } catch (e) {
                this.mostrarToast('No pudimos guardar tu cambio, intenta de nuevo en un momento.', 'error');
            }
        },

        // Optimista: el interruptor cambia al toque y vuelve atrás si el servidor no acepta
        // (por ejemplo, la última opción activa de una lista plana). En el árbol se recarga después,
        // porque los avisos («no aparece al reportar») dependen de los hijos y de lo de arriba; mientras
        // tanto queda todo quieto (guardando), para que un orden o un cambio de nivel no se crucen.
        async alternarActivo(o) {
            if (this.editor.guardando) return;
            if (o.pide && o.activo) {
                this.mostrarToast('«' + o.nombre + '» es un lugar fijo: no se puede desactivar.', 'error');
                return;
            }
            var nuevo = !o.activo;
            o.activo = nuevo;
            this.editor.guardando = true;
            try {
                var r = await apiPut('/api/listas/' + this.editor.lista.id + '/' + o.id, { activo: nuevo });
                if (!r || !r.ok) throw new Error(this.errorDe(r, ''));
                this.mostrarToast(nuevo ? 'Opción activada' : 'Opción desactivada');
                if (this.esArbol()) await this.cargarOpciones();
            } catch (e) {
                o.activo = !nuevo;
                this.mostrarToast(e.message || 'No pudimos guardar tu cambio, intenta de nuevo en un momento.', 'error');
            } finally {
                this.editor.guardando = false;
            }
        },

        // Ordena el nivel abierto (en una lista plana, la lista entera).
        async mover(i, delta) {
            var j = i + delta;
            var ops = this.editor.opciones;
            if (j < 0 || j >= ops.length || this.editor.guardando) return;
            var nuevo = ops.slice();
            var tmp = nuevo[i]; nuevo[i] = nuevo[j]; nuevo[j] = tmp;
            var anterior = ops;
            var seq = this.editor.seq;
            this.editor.opciones = nuevo;
            this.editor.guardando = true;
            try {
                var r = await apiPut('/api/listas/' + this.editor.lista.id + '/orden', { ids: nuevo.map(function (o) { return o.id; }) });
                if (!r || !r.ok) throw new Error(this.errorDe(r, ''));
                nuevo.forEach(function (o, k) { o.orden = k + 1; });
                // Si entre medio llegó una recarga, trae objetos nuevos con el orden de antes: se relee.
                if (seq !== this.editor.seq) await this.cargarOpciones();
            } catch (e) {
                this.editor.opciones = this.esArbol() ? this.opcionesNivel() : anterior;
                this.mostrarToast(e.message || 'No pudimos guardar el orden, intenta de nuevo en un momento.', 'error');
                await this.cargarOpciones();
            } finally {
                this.editor.guardando = false;
                this.$nextTick(function () { lucide.createIcons(); });
            }
        },
    };
}
