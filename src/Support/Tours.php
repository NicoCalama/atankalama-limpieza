<?php

declare(strict_types=1);

namespace Atankalama\Limpieza\Support;

/**
 * Catálogo de la Vista Guiada. Fuente ÚNICA de los textos de ayuda.
 * ---------------------------------------------------------------------------
 * Motor portado del kit "Vista Guiada v3.0" (sucesor de TourGuiado de Rodrigo
 * Jaque). Modelo: RECORRIDOS PLANOS. Una pantalla declara una lista de
 * recorridos POR TAREA; el botón «?» los muestra y el usuario elige. Tres
 * niveles y nada más:  pantalla -> recorrido -> paso.
 *
 * La CLAVE de cada entrada es el nombre lógico de la pantalla; TourResolver la
 * resuelve desde el PATH de la request (ver TourResolver::MAP), porque nuestro
 * router no usa nombres de ruta.
 *
 * REGLAS DURAS (las hace cumplir tests/Unit/VistaGuiada/ToursCatalogTest — no
 * las relajes):
 *   - Máximo 4 recorridos SIN precondición por pantalla (el selector muestra 4).
 *   - `titulo`: <= 28 caracteres, imperativo, y la PRIMERA PALABRA es única
 *     dentro de la pantalla (se elige leyendo una palabra, no cinco frases).
 *   - `pregunta`: la duda literal del usuario, <= 60 caracteres.
 *   - <= 5 pasos por recorrido; <= 2 frases y <= 220 caracteres por paso.
 *   - Español de Chile con TUTEO. Sin voseo. Sin '<'. Sin jerga de código.
 *   - `capacidad` (si se declara) debe ser un permiso real (permisos.php).
 *
 * VERACIDAD (la regla que salva el proyecto): ninguna frase se copia del manual
 * sin verificarla contra el código actual. Un tour que miente una vez se deja de
 * creer para siempre. Ver REDACCION en el kit.
 *
 * PRECONDICIONES: si un recorrido depende del estado, va en `requiere` (tokens
 * de bandera) y las banderas se calculan en PHP (data-vg-context), nunca del
 * DOM. Bandera ausente/desconocida => FALSA (fail-closed). En pantallas que
 * cargan su estado por fetch (como Asignaciones) preferimos recorridos
 * EXPLICATIVOS sin precondición, para no prometer un estado que PHP no conoce.
 *
 * ANCLAS: cada paso apunta con `sel` a un data-tour="..." que agregas a la vista,
 * sobre un contenedor ESTABLE (no dentro de un x-for, no una clase de Tailwind).
 */
final class Tours
{
    public const ESQUEMA = 1;
    public const MAX_DISPONIBLES = 4;

    /**
     * @return array<string, array{
     *     nombre?: string,
     *     capacidad?: string,
     *     banderas?: array<int, string>,
     *     recorridos: array<int, array<string, mixed>>
     * }>
     */
    public static function catalog(): array
    {
        return [

            // ════════════════════════════════════════════════════════════
            //  CAMBIO TAREA (supervisora, v7.16) — vista: views/cambio-tarea.php
            //  Ruta /cambio-tarea. Horas que alguien de Aseo estuvo hoy en otra
            //  área; solo el mismo día. La ficha vive dentro de un x-for: los
            //  pasos apuntan a la lista entera (contenedor estable).
            // ════════════════════════════════════════════════════════════
            'cambio_tarea' => [
                'nombre'    => 'Cambio Tarea',
                'capacidad' => 'cambio_tarea.registrar',
                'recorridos' => [
                    [
                        'id' => 'anotar', 'v' => 1,
                        'titulo' => 'Anotar horas en otra área',
                        'pregunta' => '¿Cómo anoto que alguien apoyó en otra área?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="ct.lista"]', 'titulo' => 'Toca a la persona',
                             'texto' => 'Cada fila es alguien de Aseo de hoy. Tócala para abrir su ficha.'],
                            ['sel' => '[data-tour="ct.lista"]', 'titulo' => 'Elige el área y las horas',
                             'texto' => 'En la ficha eliges el área y cuántas horas estuvo ahí, de media en media hora. «Otra área» suma una más y el basurero la quita.'],
                            ['sel' => '[data-tour="ct.intro"]', 'titulo' => 'Se guarda solo',
                             'texto' => 'Cada cambio se guarda al momento y la ficha dice «Guardado». Solo se puede anotar el mismo día: al día siguiente ya no se puede cambiar.'],
                        ],
                    ],
                    [
                        'id' => 'resumen', 'v' => 1,
                        'titulo' => 'Revisar el día',
                        'pregunta' => '¿Quién estuvo hoy en otras áreas?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="ct.resumen"]', 'titulo' => 'El resumen',
                             'texto' => 'Aquí ves cuántas personas de Aseo hay hoy. En cada fila, a la derecha, sale si esa persona estuvo en otra área y cuántas horas.'],
                            ['sel' => '[data-tour="ct.buscar"]', 'titulo' => 'Buscar a alguien',
                             'texto' => 'Escribe el nombre o parte de él y la lista muestra solo a quien coincide. No importan las tildes: «munoz» encuentra a Muñoz.'],
                            ['sel' => '[data-tour="ct.filtros"]', 'titulo' => 'Por hotel',
                             'texto' => 'Con estos botones ves un hotel o los dos. Quien trabaja en ambos hoteles sale siempre.'],
                        ],
                    ],
                    [
                        'id' => 'sin-turno', 'v' => 1,
                        'capacidad' => 'turnos.asignar_a_usuario',
                        'titulo' => 'Cargar un turno que falta',
                        'pregunta' => '¿Qué hago si alguien sale «Sin turno»?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="ct.lista"]', 'titulo' => 'Sin turno',
                             'texto' => 'Si alguien trabajó hoy sin turno cargado, sale con la etiqueta «Sin turno». Sin turno no se sabe cuántas horas trabajó.'],
                            ['sel' => '[data-tour="ct.lista"]', 'titulo' => 'Elige su turno',
                             'texto' => 'Abre su ficha, elige qué turno hizo y toca «Cargar turno». Queda igual que si lo cargaras en Ajustes, en Turnos.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  ASIGNACIONES (supervisora) — vista: views/asignaciones.php
            //  Ruta /asignaciones. Solo la ve quien puede asignar a mano
            //  (el endpoint que la alimenta exige asignaciones.asignar_manual).
            // ════════════════════════════════════════════════════════════
            'asignaciones' => [
                'nombre'    => 'Asignaciones',
                'capacidad' => 'asignaciones.asignar_manual',
                'recorridos' => [

                    // ── 1. El trabajo diario. Va primero SIEMPRE. ──
                    [
                        'id'       => 'repartir',
                        'v'        => 5,
                        'titulo'   => 'Repartir las piezas',
                        'pregunta' => '¿Cómo asigno las habitaciones de hoy?',
                        'requiere' => [],
                        'pasos' => [
                            // v7.25 (reunión del 08/11/2026): pestañas Día | Noche.
                            [
                                'sel'    => '[data-tour="asig.ventana"]',
                                'titulo' => 'Día y Noche',
                                'texto'  => 'Día trae las piezas de la mañana; Noche, las de la tarde, que hoy se asignan desde la hora de la tarde. Lo que asignas en Noche queda como limpieza de noche y cada persona muestra solo lo de esa ventana.',
                            ],
                            [
                                'sel'    => '[data-tour="asig.sin-asignar"]',
                                'titulo' => 'Las piezas que faltan repartir',
                                'texto'  => 'Acá están las piezas sucias que todavía no tienen quién las limpie. Tócalas para elegir varias y arrástralas hasta un trabajador, o arrastra una sola directo.',
                            ],
                            [
                                'sel'    => '[data-tour="asig.equipo"]',
                                'titulo' => 'Suéltala sobre la persona',
                                'texto'  => 'Al soltarla sobre una persona, la pieza entra en su cola y la verá en su teléfono. Arriba eliges «Aseo» (con turno) u «Otros» (gente de otras áreas que limpia).',
                            ],
                            [
                                'sel'    => '[data-tour="asig.fecha"]',
                                'titulo' => 'Planificar otro día',
                                'texto'  => 'Con la fecha de aquí arriba adelantas el trabajo de otro día y asignas igual. Ese día solo salen las piezas que necesitan limpieza según las reservas de Cloudbeds; lo de hoy no se toca.',
                            ],
                            // v7.15: etiquetas y filtros del pool de un día futuro (views/componentes/filtro-dia-pool.php).
                            // v7.25: un solo paso para pool y cola (eran dos), para dejar lugar al de Día | Noche
                            // sin pasar el máximo de 5 pasos por recorrido.
                            [
                                'sel'    => '[data-tour="asig.sin-asignar"]',
                                'titulo' => 'Qué toca en cada pieza',
                                'texto'  => 'En otro día, cada tarjeta dice «Se va», «Cambio» o «Sábanas»; sin etiqueta, solo sigue. Los botones con su número filtran la lista. Una preasignada que en la cola dice «Sin limpieza» no necesita aseo: puedes quitarla.',
                            ],
                        ],
                    ],

                    // ── 2. Las tres formas de mover una pieza ya asignada. ──
                    [
                        'id'       => 'mover',
                        'v'        => 2,
                        'titulo'   => 'Mover una pieza asignada',
                        'pregunta' => '¿Reasignar, quitar o reordenar una pieza?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="asig.equipo"]',
                                'titulo' => 'Arrastra de una persona a otra',
                                'texto'  => 'Cada tarjeta es un trabajador con su cola. Arrastra una pieza de una persona a otra para reasignarla: al soltarla eliges por qué la cambias, o «Cancelar» la deja donde estaba.',
                            ],
                            [
                                'sel'    => '[data-tour="asig.equipo"]',
                                'titulo' => 'Para quitarla del todo',
                                'texto'  => 'Arrástrala de vuelta al panel de la derecha, o toca la X roja de la pieza: queda sin asignar.',
                            ],
                            [
                                'sel'    => '[data-tour="asig.equipo"]',
                                'titulo' => 'Ordenar dentro de la persona',
                                'texto'  => 'Dentro de un mismo trabajador, arrastra sus piezas hacia arriba o abajo para cambiar el orden en que las limpia.',
                            ],
                        ],
                    ],

                    // ── 3. El atajo para repartir todo. Solo con permiso. ──
                    [
                        'id'        => 'auto',
                        'v'         => 4,
                        'titulo'    => 'Auto-asignar todo',
                        'pregunta'  => '¿Puedo repartir todo de una vez?',
                        'capacidad' => 'asignaciones.auto_asignar',
                        'requiere'  => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="asig.auto"]',
                                'titulo' => 'Reparte parejo, tú ajustas',
                                'texto'  => 'En Día, reparte las piezas sucias en partes parejas entre el personal de Aseo con turno; «Otros» no recibe y las piezas Noche se asignan a mano en Noche. Después arrastra lo que quieras ajustar.',
                            ],
                        ],
                    ],

                    // ── 4. Filtrar la vista. ──
                    [
                        'id'       => 'hotel',
                        'v'        => 1,
                        'titulo'   => 'Cambiar de hotel',
                        'pregunta' => '¿Cómo veo un solo hotel?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="asig.hotel"]',
                                'titulo' => 'Filtra por hotel',
                                'texto'  => 'Acá eliges ver Atankalama, el Inn, o los dos juntos. Lo que elijas se recuerda para la próxima vez que entres.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  HOME SUPERVISORA — vista: views/home-supervisora.php
            //  Ruta /home (home.php incluye este dashboard cuando el usuario
            //  tiene alertas.recibir_predictivas + asignaciones.asignar_manual
            //  y NO es admin). TourResolver::resolveHome() espeja ese branching.
            // ════════════════════════════════════════════════════════════
            'home.supervisora' => [
                'nombre'    => 'Inicio · Supervisora',
                'recorridos' => [

                    // ── 1. Leer el día de un vistazo. Va primero. ──
                    [
                        'id'       => 'tablero',
                        'v'        => 1,
                        'titulo'   => 'Leer el tablero',
                        'pregunta' => '¿Cómo veo cómo va el día?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="home.progreso"]',
                                'titulo' => 'El día, en una barra',
                                'texto'  => 'La barra resume cuántas piezas van completadas, en progreso, rechazadas y pendientes, sobre el total del turno.',
                            ],
                            [
                                'sel'    => '[data-tour="home.equipo"]',
                                'titulo' => 'Cómo va cada trabajador',
                                'texto'  => 'Cada tarjeta muestra su avance y una etiqueta: «En tiempo», «En riesgo» (va lento y podría no alcanzar) o «Disponible» (ya terminó).',
                            ],
                        ],
                    ],

                    // ── 2. Atender lo urgente. Solo con permiso de alertas. ──
                    [
                        'id'        => 'alertas',
                        'v'         => 1,
                        'titulo'    => 'Atender las alertas',
                        'pregunta'  => '¿Qué son las alertas de arriba?',
                        'capacidad' => 'alertas.recibir_predictivas',
                        'requiere'  => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="home.alertas"]',
                                'titulo' => 'Lo que necesita tu atención ahora',
                                'texto'  => 'Acá salen las cosas urgentes: un trabajador en riesgo, una pieza rechazada, un ticket nuevo. Se ordenan por prioridad.',
                            ],
                            [
                                'sel'    => '[data-tour="home.alertas"]',
                                'titulo' => 'No se descartan solas',
                                'texto'  => 'Cada alerta trae hasta dos botones para resolverla en el momento. Se van cuando resuelves lo que las causó, no antes.',
                            ],
                        ],
                    ],

                    // ── 3. Mover carga sin cambiar de pantalla. Solo si asigna. ──
                    [
                        'id'        => 'mover',
                        'v'         => 1,
                        'titulo'    => 'Mover carga sin salir',
                        'pregunta'  => '¿Reasignar sin ir a Asignaciones?',
                        'capacidad' => 'asignaciones.asignar_manual',
                        'requiere'  => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="home.equipo"]',
                                'titulo' => 'Ver carga y reasignar',
                                'texto'  => 'En cada trabajador tienes «Ver carga» para mirar sus piezas y «Reasignar» para pasarle una a alguien con menos trabajo.',
                            ],
                        ],
                    ],

                    // ── 4. Filtrar la vista. ──
                    [
                        'id'       => 'hotel',
                        'v'        => 1,
                        'titulo'   => 'Cambiar de hotel',
                        'pregunta' => '¿Cómo veo un solo hotel?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="home.hotel"]',
                                'titulo' => 'Filtra por hotel',
                                'texto'  => 'Acá eliges Atankalama, el Inn, o los dos juntos. El tablero, el equipo y las alertas se ajustan al hotel que elijas.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  CHECKLIST DEL TRABAJADOR — vista: views/habitacion-detalle.php
            //  Ruta /habitaciones/{id} (TourResolver la matchea por patrón).
            //  La pantalla cambia de estado: sucia → «Comenzar limpieza»;
            //  en_progreso → checklist + «Habitación terminada» + «No puedo
            //  terminar». Los recorridos son EXPLICATIVOS: si el ancla de un
            //  paso no está en el estado actual, el motor ofrece salir (honesto).
            // ════════════════════════════════════════════════════════════
            'habitacion.detalle' => [
                'nombre'    => 'Limpiar una habitación',
                'capacidad' => 'habitaciones.marcar_completada',
                'recorridos' => [

                    // ── 1. Arrancar (estado sucia). ──
                    [
                        'id'       => 'comenzar',
                        'v'        => 1,
                        'titulo'   => 'Comenzar la limpieza',
                        'pregunta' => '¿Cómo empiezo a limpiar?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="hab.comenzar"]',
                                'titulo' => 'Abre la lista de tareas',
                                'texto'  => 'Con «Comenzar limpieza» se abre la lista de tareas de esta pieza. Recién ahí puedes empezar a marcar.',
                            ],
                        ],
                    ],

                    // ── 2. El trabajo diario: marcar y terminar. ──
                    [
                        'id'       => 'marcar',
                        'v'        => 1,
                        'titulo'   => 'Marcar la limpieza',
                        'pregunta' => '¿Cómo voy marcando lo que limpio?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="hab.checklist"]',
                                'titulo' => 'Se guarda sola',
                                'texto'  => 'Marca cada tarea a medida que la haces; la que marcas se tacha. Se guarda sola al toque, aunque se corte el internet.',
                            ],
                            [
                                'sel'    => '[data-tour="hab.terminar"]',
                                'titulo' => 'Cuándo se habilita terminar',
                                'texto'  => '«Habitación terminada» se prende solo cuando marcaste todas las tareas obligatorias. Las que dicen «Opcional» no hacen falta.',
                            ],
                        ],
                    ],

                    // ── 3. La válvula de escape. ──
                    [
                        'id'       => 'saltar',
                        'v'        => 1,
                        'titulo'   => 'No puedo terminar',
                        'pregunta' => '¿Y si no la puedo terminar?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="hab.saltar"]',
                                'titulo' => 'Avisa y sigue con otra',
                                'texto'  => 'Si algo lo impide (el huésped no salió, falta un insumo), toca acá y elige un motivo; se avisa a tu supervisora. Ojo: lo que marcaste se pierde y al retomarla empiezas de cero.',
                            ],
                        ],
                    ],

                    // ── 4. Avisar una avería sin abandonar la limpieza. ──
                    [
                        'id'        => 'reportar',
                        'v'         => 2,
                        'titulo'    => 'Reportar un problema',
                        'pregunta'  => '¿Cómo aviso una avería de la pieza?',
                        'capacidad' => 'tickets.crear',
                        'requiere'  => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="hab.reportar"]',
                                'titulo' => 'Deja constancia de la avería',
                                'texto'  => 'Con «Reportar un problema» el hotel y esta pieza (o esta área) ya vienen puestos: eliges dónde fue y, si quieres, qué pasó. Puedes sumar un comentario y hasta 3 fotos.',
                            ],
                        ],
                    ],

                    // ── 5. Atajo de supervisión: dar por limpia sin checklist. ──
                    //     Gateado por bandera (data-vg-context) para que solo lo
                    //     vean quienes tienen habitaciones.marcar_limpia_manual.
                    [
                        'id'       => 'marcar-limpia',
                        'v'        => 1,
                        'titulo'   => 'Dar por limpia',
                        'pregunta' => '¿Puedo darla por limpia sin checklist?',
                        'requiere' => ['puede_marcar_limpia'],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="hab.marcar-limpia"]',
                                'titulo' => 'Cierre sin checklist',
                                'texto'  => 'Como supervisora puedes darla por limpia sin el checklist del trabajador. Queda pendiente de inspección, igual que una limpieza normal.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AUDITORÍA · BANDEJA — vista: views/auditoria-bandeja.php
            //  Ruta /auditoria (fija). Es un lanzador: lista las piezas «Por
            //  auditar» y entra a cada una a dar el veredicto (eso vive en el
            //  detalle /auditoria/{id}, otra pantalla). Por eso solo 2 tareas.
            // ════════════════════════════════════════════════════════════
            'auditoria.bandeja' => [
                'nombre'    => 'Inspección',
                'capacidad' => 'auditoria.ver_bandeja',
                'recorridos' => [

                    // ── 1. El trabajo: revisar lo terminado. ──
                    [
                        'id'       => 'inspeccionar',
                        'v'        => 1,
                        'titulo'   => 'Inspeccionar una habitación',
                        'pregunta' => '¿Cómo reviso lo que se limpió?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="aud.lista"]',
                                'titulo' => 'Lo que espera tu revisión',
                                'texto'  => 'Cada tarjeta es una pieza que un trabajador dio por terminada y espera tu revisión. Tócala para abrir su checklist y dar tu veredicto.',
                            ],
                        ],
                    ],

                    // ── 2. Filtrar la vista. ──
                    [
                        'id'       => 'hotel',
                        'v'        => 1,
                        'titulo'   => 'Filtrar por hotel',
                        'pregunta' => '¿Cómo veo un solo hotel?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="aud.hotel"]',
                                'titulo' => 'Un hotel o los dos',
                                'texto'  => 'Con estos botones ves solo un hotel o los dos juntos. Lo que elijas se recuerda para la próxima vez que entres.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AUDITORÍA · DETALLE — vista: views/auditoria-detalle.php
            //  Ruta /auditoria/{id} (TourResolver por patrón). Pendiente:
            //  3 veredictos (aprobar / con observación / rechazar). Ya inspeccionada:
            //  read-only (inmutable). Recorridos explicativos; los botones solo
            //  existen en el estado pendiente → fallback honesto si no están.
            // ════════════════════════════════════════════════════════════
            'auditoria.detalle' => [
                'nombre'    => 'Inspeccionar una habitación',
                'capacidad' => 'auditoria.ver_bandeja',
                'recorridos' => [

                    // ── 1. El corazón de la pantalla: los 3 veredictos y, desde la v7.11, «No se pudo inspeccionar». ──
                    // v2 (v7.3): sin comentario escrito; observación = casillas, rechazo = motivo de la lista.
                    [
                        'id'       => 'veredicto',
                        'v'        => 2,
                        'titulo'   => 'Dar el veredicto',
                        'pregunta' => '¿Aprobar, con obs. o rechazar?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="aud2.acciones"]',
                                'titulo' => 'Cuatro caminos',
                                'texto'  => '«Aprobar» (todo bien), «Aprobar con observación» (algo menor, queda anotado), «Rechazar» (a re-limpiar) y «No se pudo inspeccionar». El trabajador no ve la observación como un rechazo.',
                            ],
                            [
                                'sel'    => '[data-tour="aud2.acciones"]',
                                'titulo' => 'Con observación no es rechazar',
                                'texto'  => '«Con observación» deja la pieza limpia igual: la observación son las casillas que desmarcas. «Rechazar» la manda de vuelta a sucia, con un motivo de la lista.',
                            ],
                            [
                                'sel'    => '[data-tour="aud2.acciones"]',
                                'titulo' => 'Si no puedes entrar',
                                'texto'  => '¿Ya hay un huésped? Toca «No se pudo inspeccionar» y elige el motivo: la pieza sale de la lista para que nadie más vaya y queda como las que aprueba el sistema.',
                            ],
                            [
                                'sel'    => '[data-tour="aud2.acciones"]',
                                'titulo' => 'No hay vuelta atrás',
                                'texto'  => 'Cuando das un veredicto, la pieza queda inspeccionada y no se puede volver a inspeccionar. Revísala bien antes de confirmar.',
                            ],
                        ],
                    ],

                    // ── 2. El checklist ejecutado (ver + desmarcar). ──
                    [
                        'id'       => 'checklist',
                        'v'        => 2,
                        'titulo'   => 'Revisar lo hecho',
                        'pregunta' => '¿Cómo marco lo que quedó mal?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="aud2.checklist"]',
                                'titulo' => 'Lo que marcó el trabajador',
                                'texto'  => 'Acá ves lo que el trabajador marcó. En «con observación» o «rechazo», desmarca los ítems que quedaron mal: en la observación, esas casillas son la observación.',
                            ],
                            [
                                'sel'    => '[data-tour="aud2.motivo"]',
                                'titulo' => 'El motivo del rechazo',
                                'modo'   => 'dialogo',
                                'abrir'  => 'Toca «Rechazar» y la ayuda sigue sola.',
                                'texto'  => 'Al rechazar eliges el motivo de la lista, sin escribir. Las opciones se editan en Ajustes → Checklists y listas.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  ÁREAS COMUNES — vista: views/espacios.php
            //  Ruta /espacios (fija). Espacios que no son piezas de huésped
            //  (piscina, pasillos…), servicio on-demand. Desde v6.2 pasan por la
            //  misma inspección que las piezas de huésped. Ver docs/areas-comunes.md
            // ════════════════════════════════════════════════════════════
            'espacios' => [
                'nombre'    => 'Áreas comunes',
                'capacidad' => 'espacios.ver',
                'recorridos' => [

                    // ── 1. El trabajo diario: pedir una limpieza. ──
                    [
                        'id'       => 'pedir',
                        'v'        => 3,
                        'titulo'   => 'Pedir una limpieza',
                        'pregunta' => '¿Cómo mando a limpiar un área?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="esp.lista"]',
                                'titulo' => 'Cada tarjeta es un área',
                                'texto'  => 'Cada tarjeta es un área común (piscina, pasillos…). Con «Pedir limpieza» eliges a la persona, de «Aseo» u «Otros», y se la asignas. Si ya la tiene otra y no la ha terminado, primero eliges por qué la cambias.',
                            ],
                            [
                                'sel'    => '[data-tour="esp.lista"]',
                                'titulo' => 'También se inspeccionan',
                                'texto'  => 'La franja de abajo dice en qué va el área: pendiente, en progreso, por inspeccionar, aprobada o rechazada. Sin franja, nadie la tiene asignada hoy. Como las habitaciones, un supervisor la revisa antes de aprobarla.',
                            ],
                        ],
                    ],

                    // ── 1b. Explorar la lista: buscar, ver como tabla y exportar. ──
                    [
                        'id'       => 'explorar',
                        'v'        => 2,
                        'titulo'   => 'Buscar y exportar',
                        'pregunta' => '¿Cómo busco o bajo la lista?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="esp.buscar"]',
                                'titulo' => 'Busca un área',
                                'texto'  => 'Escribe el nombre de un área para encontrarla al toque, y usa los chips de estado para ver solo las que están listas, sucias o en limpieza.',
                            ],
                            [
                                'sel'    => '[data-tour="esp.tabla"]',
                                'titulo' => 'Vista de tabla',
                                'texto'  => 'En pantallas grandes cambias entre tarjetas y una tabla con columnas que puedes ordenar (nombre, estado, asignada hoy, ítems, créditos). En el teléfono se ven siempre las tarjetas.',
                            ],
                            [
                                'sel'    => '[data-tour="esp.exportar"]',
                                'titulo' => 'Baja la lista a Excel',
                                'texto'  => 'Con «Exportar» descargas la lista en un Excel, respetando el hotel filtrado. Útil para revisar o compartir fuera de la app.',
                            ],
                        ],
                    ],

                    // ── 2. Armar un área y su checklist. Solo con permiso. ──
                    [
                        'id'        => 'crear',
                        'v'         => 2,
                        'titulo'    => 'Crear o editar un área',
                        'pregunta'  => '¿Cómo armo un área nueva?',
                        'capacidad' => 'espacios.crear_editar',
                        'requiere'  => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="esp.nueva"]',
                                'titulo' => 'Un espacio y su checklist',
                                'texto'  => 'Con «Nueva área» creas un espacio y su checklist (qué hacer al limpiarlo). Cada tarjeta también se puede editar o archivar.',
                            ],
                        ],
                    ],

                    // ── 3. Filtrar la vista. ──
                    [
                        'id'       => 'hotel',
                        'v'        => 1,
                        'titulo'   => 'Cambiar de hotel',
                        'pregunta' => '¿Cómo veo un solo hotel?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="esp.hotel"]',
                                'titulo' => 'Un hotel o los dos',
                                'texto'  => 'Acá eliges Atankalama, el Inn, o los dos juntos. Lo que elijas se recuerda para la próxima vez.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  EDIFICIOS Y MAPEO — vista: views/edificios.php
            //  Ruta /edificios (fija). Herramienta de supervisora/admin para
            //  armar edificios y ubicar cada pieza en su piso arrastrando.
            //  Gate por habitaciones.ver_todas (igual que la página y su API).
            // ════════════════════════════════════════════════════════════
            'edificios' => [
                'nombre'    => 'Edificios y Mapeo',
                'capacidad' => 'habitaciones.gestionar_edificios', // v7: antes alcanzaba con ver_todas
                'recorridos' => [

                    // ── 1. Dar de alta un edificio (el paso previo a mapear). ──
                    [
                        'id'       => 'crear',
                        'v'        => 1,
                        'titulo'   => 'Crear un edificio',
                        'pregunta' => '¿Cómo agrego un edificio nuevo?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="edif.nuevo"]',
                                'titulo' => 'El botón «Nuevo Edificio»',
                                'texto'  => 'Con «Nuevo Edificio» eliges el hotel, le pones un nombre y cuántos pisos tiene. Al guardarlo aparece en la lista de la izquierda.',
                            ],
                        ],
                    ],

                    // ── 2. El trabajo central: ubicar cada pieza en su piso. ──
                    [
                        'id'       => 'mapear',
                        'v'        => 1,
                        'titulo'   => 'Mapear las piezas',
                        'pregunta' => '¿Cómo pongo cada pieza en su piso?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="edif.lista"]',
                                'titulo' => 'Primero elige un edificio',
                                'texto'  => 'Toca un edificio de esta lista y a la derecha aparecen sus pisos, listos para recibir piezas.',
                            ],
                            [
                                'sel'    => '[data-tour="edif.pool"]',
                                'titulo' => 'Las piezas sin ubicar',
                                'texto'  => 'Acá están las piezas que todavía no tienen edificio. Arrastra cada una hacia el piso que le corresponde a la derecha.',
                            ],
                            [
                                'sel'    => '[data-tour="edif.mapa"]',
                                'titulo' => 'Suéltala en su piso',
                                'texto'  => 'A la derecha ves los pisos del edificio elegido. Al soltar una pieza sobre un piso, queda mapeada al instante.',
                            ],
                            [
                                'sel'    => '[data-tour="edif.pool"]',
                                'titulo' => 'Para sacarla del mapa',
                                'texto'  => '¿Elegiste mal el piso? Arrastra la pieza de vuelta a «Habitaciones Sin Edificio» y vuelve a quedar sin ubicar.',
                            ],
                        ],
                    ],

                    // ── 3. Editar o eliminar un edificio ya creado. ──
                    [
                        'id'       => 'gestionar',
                        'v'        => 1,
                        'titulo'   => 'Editar o borrar un edificio',
                        'pregunta' => '¿Cómo cambio o elimino un edificio?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="edif.lista"]',
                                'titulo' => 'El lápiz y el tacho',
                                'texto'  => 'En cada edificio, el lápiz lo edita y el tacho lo elimina. Solo puedes borrar un edificio sin piezas: primero sácalas todas.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  TICKETS — vista: views/tickets.php
            //  Ruta /tickets (fija). Tickets de mantención. Gate por
            //  tickets.ver_todos (la vista de gestión de la supervisora); el
            //  trabajador que solo reporta usa el modal desde otras pantallas.
            // ════════════════════════════════════════════════════════════
            'tickets' => [
                'nombre'    => 'Tickets',
                'capacidad' => 'tickets.ver_todos',
                'recorridos' => [

                    // ── 1. Reportar. ──
                    [
                        'id'        => 'reportar',
                        'v'         => 2,
                        'titulo'    => 'Reportar un problema',
                        'pregunta'  => '¿Cómo aviso una avería?',
                        'capacidad' => 'tickets.crear',
                        'requiere'  => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="tk.nuevo"]',
                                'titulo' => 'Deja constancia de la avería',
                                'texto'  => 'Con «Nuevo» eliges el hotel, el lugar (una pieza, un área común u otro), dónde fue y, si quieres, qué pasó. Puedes sumar un comentario y hasta 3 fotos.',
                            ],
                        ],
                    ],

                    // ── 2. Gestionar el ciclo del ticket. ──
                    [
                        'id'       => 'gestionar',
                        'v'        => 1,
                        'titulo'   => 'Gestionar un ticket',
                        'pregunta' => '¿Cómo lo tomo y lo cierro?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="tk.lista"]',
                                'titulo' => 'Tomar o asignar',
                                'texto'  => 'Toca un ticket para ver su detalle y sus acciones. Ahí puedes «Tomar» uno abierto o «Asignar responsable» a otra persona.',
                            ],
                            [
                                'sel'    => '[data-tour="tk.lista"]',
                                'titulo' => 'Resolver y cerrar',
                                'texto'  => 'Para terminarlo: «Marcar resuelto» y luego «Cerrar», donde puedes sumar una foto de cierre. Si hace falta, «Reabrir» lo vuelve a activar.',
                            ],
                        ],
                    ],

                    // ── 2b. Ver los tickets como tabla (pantallas grandes). ──
                    [
                        'id'       => 'tabla',
                        'v'        => 1,
                        'titulo'   => 'Ver como tabla',
                        'pregunta' => '¿Cómo veo los tickets en tabla?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="tk.tabla"]',
                                'titulo' => 'Una fila por ticket',
                                'texto'  => 'En pantallas grandes los tickets se ven como tabla: prioridad, estado, pieza, cuánto llevan esperando y quién los tiene. En el teléfono se ven como tarjetas.',
                            ],
                        ],
                    ],

                    // ── 3. Filtrar la lista. ──
                    [
                        'id'       => 'filtrar',
                        'v'        => 1,
                        'titulo'   => 'Filtrar los tickets',
                        'pregunta' => '¿Cómo veo solo los abiertos?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="tk.filtros"]',
                                'titulo' => 'Por estado y por hotel',
                                'texto'  => 'Filtra por estado (abiertos, en progreso, resueltos, cerrados) y por hotel. Lo que elijas se recuerda para la próxima vez.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  TICKETS · TRABAJADOR — vista: views/tickets.php (mismo path)
            //  /tickets para quien solo ve los suyos (tickets.ver_propios, SIN
            //  ver_todos). Ve el filtro «Asignados a mí / Sin asignar», puede
            //  tomar un ticket sin dueño y reportar. Resuelto por rol en
            //  TourResolver::forCurrentRequest (mismas anclas que 'tickets').
            // ════════════════════════════════════════════════════════════
            'tickets.trabajador' => [
                'nombre'    => 'Tickets',
                'capacidad' => 'tickets.ver_propios',
                'recorridos' => [

                    // ── 1. Reportar una avería. ──
                    [
                        'id'        => 'reportar',
                        'v'         => 2,
                        'titulo'    => 'Reportar un problema',
                        'pregunta'  => '¿Cómo aviso una avería?',
                        'capacidad' => 'tickets.crear',
                        'requiere'  => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="tk.nuevo"]',
                                'titulo' => 'Deja constancia de la avería',
                                'texto'  => 'Con «Nuevo» eliges el hotel, el lugar (una pieza, un área común u otro), dónde fue y, si quieres, qué pasó. Puedes sumar un comentario y hasta 3 fotos.',
                            ],
                        ],
                    ],

                    // ── 2. Ver mis tickets. ──
                    [
                        'id'       => 'mios',
                        'v'        => 1,
                        'titulo'   => 'Ver mis tickets',
                        'pregunta' => '¿Dónde veo los míos?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="tk.filtros"]',
                                'titulo' => 'Asignados a mí o sin dueño',
                                'texto'  => 'Cambia entre «Asignados a mí» (los que son tuyos) y «Sin asignar» (los que todavía no tienen dueño). También filtras por estado.',
                            ],
                        ],
                    ],

                    // ── 2b. Ver mis tickets como tabla (pantallas grandes). ──
                    [
                        'id'       => 'tabla',
                        'v'        => 1,
                        'titulo'   => 'Vista de tabla',
                        'pregunta' => '¿Puedo ver mis tickets en tabla?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="tk.tabla"]',
                                'titulo' => 'Una fila por ticket',
                                'texto'  => 'En pantallas grandes tus tickets se ven como tabla, con prioridad, estado, pieza y cuánto llevan esperando. En el teléfono se ven como tarjetas.',
                            ],
                        ],
                    ],

                    // ── 3. Tomar un ticket sin dueño. ──
                    [
                        'id'       => 'tomar',
                        'v'        => 1,
                        'titulo'   => 'Tomar un ticket',
                        'pregunta' => '¿Cómo me hago cargo de uno?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="tk.lista"]',
                                'titulo' => 'Hazte cargo con «Tomar»',
                                'texto'  => 'Toca un ticket sin dueño para ver su detalle y usa «Tomar» para hacerte cargo. Queda asignado a ti y aparece en «Asignados a mí».',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  HABITACIONES · LISTA — vista: views/habitaciones.php
            //  Ruta /habitaciones (fija). Role-aware: con habitaciones.ver_todas
            //  muestra la grilla completa + filtros (gateados por PHP). Gate de
            //  pantalla por ver_todas (la vista de panorama de la supervisora).
            // ════════════════════════════════════════════════════════════
            'habitaciones' => [
                'nombre'    => 'Habitaciones',
                'capacidad' => 'habitaciones.ver_todas',
                'recorridos' => [

                    // ── 1. Leer el panorama. ──
                    [
                        'id'       => 'panorama',
                        'v'        => 1,
                        'titulo'   => 'Ver el panorama',
                        'pregunta' => '¿Qué me dice cada tarjeta?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="hb.grid"]',
                                'titulo' => 'Una tarjeta por pieza',
                                'texto'  => 'Cada tarjeta es una pieza con su estado (pendiente, en progreso, por inspeccionar, lista…) y su hotel. Tócala para entrar a su detalle.',
                            ],
                            [
                                'sel'    => '[data-tour="hb.grid"]',
                                'titulo' => 'Los avisos de la tarjeta',
                                'texto'  => 'Algunas traen avisos: «Llega hoy», «Se va hoy», «Cambio» o «Sábanas hoy», según la ocupación que llega de Cloudbeds.',
                            ],
                        ],
                    ],

                    // ── 2. Filtrar la lista. ──
                    [
                        'id'       => 'filtrar',
                        'v'        => 1,
                        'titulo'   => 'Filtrar la lista',
                        'pregunta' => '¿Cómo veo solo las sucias?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="hb.filtros"]',
                                'titulo' => 'Por hotel y por estado',
                                'texto'  => 'Filtra por hotel y por estado (sucias, por inspeccionar, rechazadas…). Lo que elijas se recuerda para la próxima vez.',
                            ],
                        ],
                    ],

                    // ── 3. Inspección pre-entrega (v7). Solo quien inspecciona (Recepción): la vista
                    //       emite la bandera inspecciona_entrega en data-vg-context. ──
                    [
                        'id'       => 'inspeccionar',
                        'v'        => 1,
                        'titulo'   => 'Inspeccionar la pieza',
                        'pregunta' => '¿Cómo reviso si la pieza se puede entregar?',
                        'requiere' => ['inspecciona_entrega'],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="hb.inspeccion"]',
                                'titulo' => 'El botón de la tarjeta',
                                'texto'  => 'Al pie de cada tarjeta está «Pre-entrega». Tócalo y responde si la pieza está en condiciones para entregarse a un cliente.',
                            ],
                            [
                                'sel'    => '[data-tour="hb.inspeccion"]',
                                'titulo' => 'Si la respuesta es NO',
                                'texto'  => 'Eliges el motivo de la lista y puedes sumar una foto. Las supervisoras reciben el aviso y el botón muestra el resultado hasta que la pieza cambia de estado.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AJUSTES · TURNOS — vista: views/ajustes-turnos.php
            //  Ruta /ajustes/turnos (fija). Dos pestañas: «Catálogo» (los turnos)
            //  y «Asignación» (calendario semanal). Como las pestañas son x-show
            //  (ambas en el DOM), el recorrido de asignación ancla a las PESTAÑAS
            //  (siempre visibles), no al calendario oculto en la otra pestaña.
            // ════════════════════════════════════════════════════════════
            'ajustes.turnos' => [
                'nombre'    => 'Turnos',
                'capacidad' => 'turnos.ver',
                'recorridos' => [

                    // ── 1. El catálogo de turnos. ──
                    [
                        'id'       => 'catalogo',
                        'v'        => 1,
                        'titulo'   => 'Definir los turnos',
                        'pregunta' => '¿Cómo defino un turno?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="tur.catalogo"]',
                                'titulo' => 'Los turnos y su horario',
                                'texto'  => 'En «Catálogo» ves los turnos con su horario (mañana, tarde…). Con «Nuevo turno» creas uno y el lápiz lo edita.',
                            ],
                        ],
                    ],

                    // ── 2. Asignar la semana. Solo con permiso. ──
                    [
                        'id'        => 'asignar',
                        'v'         => 1,
                        'titulo'    => 'Armar la semana',
                        'pregunta'  => '¿Cómo pongo quién trabaja?',
                        'capacidad' => 'turnos.asignar_a_usuario',
                        'requiere'  => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="tur.tabs"]',
                                'titulo' => 'El calendario de la semana',
                                'texto'  => 'Cambia a la pestaña «Asignación»: es un calendario con cada trabajador y cada día. Tocas una celda para ponerle un turno.',
                            ],
                            [
                                'sel'    => '[data-tour="tur.buscar"]',
                                'titulo' => 'Buscar a una persona',
                                'texto'  => 'Ya en «Asignación», este buscador filtra el calendario por nombre: escribes y quedan solo las personas que coinciden. Ayuda cuando el equipo es grande.',
                            ],
                            [
                                'sel'    => '[data-tour="tur.filtro-rol"]',
                                'titulo' => 'Filtrar por tipo de trabajador',
                                'texto'  => 'Estos botones acotan el calendario por tipo de trabajador. Tocas uno y ves solo a ese grupo mientras armas la semana.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  HOME TRABAJADOR — vista: views/home-trabajador.php
            //  Ruta /home (home.php lo incluye para el encargado de limpieza;
            //  TourResolver::resolveHome() lo mapea a 'home.trabajador' —es el
            //  fallback: sin ajustes/supervisora/recepción). Filosofía «una
            //  habitación a la vez»: ve SOLO su pieza actual, nunca la lista.
            // ════════════════════════════════════════════════════════════
            'home.trabajador' => [
                'nombre'    => 'Inicio',
                'recorridos' => [

                    // ── 1. El trabajo: su pieza actual. Va primero. ──
                    [
                        'id'       => 'empezar',
                        'v'        => 1,
                        'titulo'   => 'Empezar a limpiar',
                        'pregunta' => '¿Por dónde empiezo?',
                        'requiere' => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="htr.actual"]',
                                'titulo' => 'Tu pieza de ahora',
                                'texto'  => 'Acá está la pieza que te toca ahora, de a una. Toca «Comenzar limpieza» (o «Continuar») para abrir su checklist.',
                            ],
                        ],
                    ],

                    // ── 2. Avisar que estás libre (cuando no hay piezas). Solo con el permiso: sin él,
                    //       el botón no aparece y el recorrido apuntaría a nada. ──
                    [
                        'id'        => 'avisar',
                        'v'         => 1,
                        'titulo'    => 'Avisar que estás libre',
                        'pregunta'  => '¿Y si no tengo piezas hoy?',
                        'capacidad' => 'disponibilidad.notificar_supervisora',
                        'requiere'  => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="htr.disponible"]',
                                'titulo' => 'Que sepan que puedes más',
                                'texto'  => 'Si no tienes piezas asignadas, toca «Avisar que estoy disponible» y tu supervisora sabrá que puede darte más.',
                            ],
                        ],
                    ],

                    // ── 3. Reportar un problema. Solo si puede crear tickets. ──
                    [
                        'id'        => 'reportar',
                        'v'         => 2,
                        'titulo'    => 'Reportar un problema',
                        'pregunta'  => '¿Cómo aviso una avería?',
                        'capacidad' => 'tickets.crear',
                        'requiere'  => [],
                        'pasos' => [
                            [
                                'sel'    => '[data-tour="htr.reportar"]',
                                'titulo' => 'Algo roto o que falta',
                                'texto'  => 'Toca «Reportar un problema»: viene puesta tu pieza en curso (o la próxima) y eliges dónde fue y, si quieres, qué pasó. Si fue en otra pieza, la cambias arriba.',
                            ],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  HABITACIONES · TRABAJADOR — vista: views/habitaciones.php (rama
            //  sin ver_todas). /habitaciones lo resuelve por rol. Reusa el ancla
            //  hb.grid (los filtros hb.filtros son solo de la supervisora).
            // ════════════════════════════════════════════════════════════
            'habitaciones.trabajador' => [
                'nombre'    => 'Mis habitaciones',
                'capacidad' => 'habitaciones.ver_asignadas_propias',
                'recorridos' => [
                    [
                        'id' => 'abrir', 'v' => 1,
                        'titulo' => 'Abrir una pieza',
                        'pregunta' => '¿Cómo entro a limpiar una pieza?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="hb.grid"]', 'titulo' => 'Tus piezas de hoy',
                             'texto' => 'Acá aparecen solo las piezas que te toca limpiar hoy: cada tarjeta muestra su número y su tipo. Tócala para abrir la pieza y empezar a limpiarla.'],
                        ],
                    ],
                    [
                        'id' => 'leer', 'v' => 1,
                        'titulo' => 'Leer las etiquetas',
                        'pregunta' => '¿Qué significan los colores y etiquetas?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="hb.grid"]', 'titulo' => 'En qué va cada pieza',
                             'texto' => 'La etiqueta de estado dice cómo va: «Pendiente» si está sucia, «En progreso» si empezaste, «Por inspeccionar» al terminarla, y «Aprobada» o «Rechazada» según la revisión.'],
                            ['sel' => '[data-tour="hb.grid"]', 'titulo' => 'Huésped y sábanas',
                             'texto' => 'Otras etiquetas avisan del huésped: «Llega hoy», «Se va hoy», «Cambio» o «Sigue». Si ves «Sábanas hoy», a esa pieza le toca cambio de sábanas.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  HOME RECEPCIÓN — vista: views/home-recepcion.php. /home por rol
            //  (resolveHome → 'home.recepcion'). Bandeja de inspección pendiente.
            // ════════════════════════════════════════════════════════════
            'home.recepcion' => [
                'nombre' => 'Panel de recepción',
                'recorridos' => [
                    [
                        'id' => 'inspeccionar', 'v' => 1,
                        'titulo' => 'Inspeccionar las piezas',
                        'pregunta' => '¿Cómo inspecciono una habitación?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="hrec.pendientes"]', 'titulo' => 'Piezas por inspeccionar',
                             'texto' => 'Acá aparecen las piezas que esperan tu inspección; toca una y se abre su inspección para revisar el trabajo. Cuando no queda ninguna, ves «No hay habitaciones».'],
                        ],
                    ],
                    [
                        'id' => 'hotel', 'v' => 1,
                        'titulo' => 'Filtrar por hotel',
                        'pregunta' => '¿Cómo veo un solo hotel?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="hrec.hotel"]', 'titulo' => 'Elegir el hotel',
                             'texto' => 'Con este menú eliges «Ambos hoteles», «Atankalama» o «Atan INN». La lista se recarga solo con ese hotel y tu preferencia queda guardada.'],
                        ],
                    ],
                    [
                        'id' => 'novedades', 'v' => 1,
                        'titulo' => 'Revisar novedades',
                        'pregunta' => '¿Cómo me entero de lo nuevo?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="hrec.notif"]', 'titulo' => 'Tus avisos',
                             'texto' => 'La campana muestra un globo azul con la cantidad de avisos sin leer. Al tocarla se abren tus notificaciones para ver qué pasó.'],
                            ['sel' => '[data-tour="hrec.refrescar"]', 'titulo' => 'Traer lo último',
                             'texto' => 'Con este botón vuelves a pedir la lista al momento. Igual la pantalla se actualiza sola cada pocos minutos y al volver a ella.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  HOME ADMIN — vista: views/home-admin.php. /home por rol
            //  (resolveHome → 'home.admin'). Dashboard con pestañas (x-show;
            //  en desktop se ven todas). Recortado a lo esencial.
            // ════════════════════════════════════════════════════════════
            'home.admin' => [
                'nombre' => 'Panel del administrador',
                'recorridos' => [
                    [
                        'id' => 'alertas', 'v' => 1,
                        'titulo' => 'Revisar las alertas',
                        'pregunta' => '¿Qué alertas hay?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="hadm.alertas"]', 'titulo' => 'Las alertas críticas',
                             'texto' => 'Acá se juntan las alertas críticas, como una sincronización de Cloudbeds caída o una pieza rechazada. Cada tarjeta trae hasta dos botones para resolverla.'],
                        ],
                    ],
                    [
                        'id' => 'operativas', 'v' => 1,
                        'titulo' => 'Ver las operativas',
                        'pregunta' => '¿Cómo van las operativas de hoy?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="hadm.contadores"]', 'titulo' => 'Los cuatro contadores',
                             'texto' => 'Estos cuatro contadores resumen el día: habitaciones limpias, inspecciones, trabajadores en turno y tickets abiertos. Se recalculan según el hotel que elijas.'],
                            ['sel' => '[data-tour="hadm.kpis"]', 'titulo' => 'Los dos indicadores',
                             'texto' => 'Estas barras muestran la tasa de rechazo y la eficiencia del equipo. Cada una se pinta verde, ámbar o roja según su meta.'],
                        ],
                    ],
                    [
                        'id' => 'sistema', 'v' => 1,
                        'titulo' => 'Vigilar la salud técnica',
                        'pregunta' => '¿Está todo bien con el sistema?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="hadm.sistema"]', 'titulo' => 'La salud del sistema',
                             'texto' => 'Esta zona reúne el estado de Cloudbeds, los errores del día, el uso de la base de datos, quién está conectado y la versión de la app.'],
                        ],
                    ],
                    [
                        'id' => 'hotel', 'v' => 1,
                        'titulo' => 'Cambiar de hotel',
                        'pregunta' => '¿Cómo filtro por hotel?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="hadm.hotel"]', 'titulo' => 'Filtrar por hotel',
                             'texto' => 'Con este menú eliges «Ambos hoteles», «Atankalama» o «Atan INN». Los contadores y los indicadores se recalculan solo para ese hotel.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  USUARIOS — generada del borrador (workflow), revisada.
            // ════════════════════════════════════════════════════════════
            'usuarios' => [
                'nombre' => 'Usuarios',
                'capacidad' => 'usuarios.ver',
                'recorridos' => [
                    [
                        'id' => 'crear-usuario', 'v' => 1,
                        'titulo' => 'Crear una cuenta',
                        'pregunta' => '¿Cómo agrego a alguien nuevo al equipo?',
                        'capacidad' => 'usuarios.crear',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="usr.nuevo"]', 'titulo' => 'Dar de alta a una persona',
                             'texto' => 'Con «Nuevo usuario» se abre un formulario para cargar RUT, nombre y al menos un rol. Al crear, la app genera una contraseña temporal que anotas y le entregas; la deberá cambiar al entrar.'],
                            ['sel' => '[data-tour="usr.importar"]', 'titulo' => 'Cargar varias de una vez',
                             'texto' => 'Con «Importar Excel» subes una planilla y das de alta a varias personas juntas. Antes de guardar ves una vista previa para revisar y corregir.'],
                        ],
                    ],
                    [
                        'id' => 'buscar-usuario', 'v' => 2,
                        'titulo' => 'Buscar a una persona',
                        'pregunta' => '¿Cómo encuentro a una persona en la lista?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="usr.buscar"]', 'titulo' => 'Buscar por nombre o RUT',
                             'texto' => 'Escribe un nombre o un RUT y la lista se va filtrando sola mientras escribes. Quedan solo las personas que coinciden.'],
                            ['sel' => '[data-tour="usr.filtro-rol"]', 'titulo' => 'Acotar por rol',
                             'texto' => 'Estos botones acotan por rol: «Aseo», «Apoyo», «Supervisoras», «Recepción» o «Admins». Toca uno y la lista muestra solo ese grupo.'],
                            ['sel' => '[data-tour="usr.filtro-estado"]', 'titulo' => 'Activos o inactivos',
                             'texto' => 'Con «Activos» ves a quién puede entrar a la app y con «Inactivos» a quién está deshabilitado. «Todos» los muestra juntos.'],
                        ],
                    ],
                    [
                        'id' => 'editar-usuario', 'v' => 2,
                        'titulo' => 'Editar datos y roles',
                        'pregunta' => '¿Cómo cambio los datos o el rol de alguien?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="usr.lista"]', 'titulo' => 'Abrir la ficha de una persona',
                             'texto' => 'Cada tarjeta es una persona con su nombre, RUT y roles. Al tocarla se abre su ficha, donde cambias RUT, nombre, email, hotel, jornada y roles según tus permisos. Con un RUT nuevo entra con ese; su clave no cambia.'],
                        ],
                    ],
                    [
                        'id' => 'resetear-desactivar', 'v' => 1,
                        'titulo' => 'Resetear clave o desactivar',
                        'pregunta' => '¿Cómo reseteo la clave o desactivo a alguien?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="usr.lista"]', 'titulo' => 'Acciones desde la ficha',
                             'texto' => 'Al abrir la ficha de una persona puedes generar una nueva contraseña temporal si la olvidó, o desactivarla para que no entre a la app. Ambas acciones dependen de tus permisos.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  REPORTES — generada del borrador (workflow), revisada.
            // ════════════════════════════════════════════════════════════
            'reportes' => [
                'nombre' => 'Reportes y KPIs',
                'capacidad' => 'reportes.ver',
                // v7.2: la pantalla se ordena en 4 pestañas (Aseo —«Trabajadores» hasta la v7.14—, Supervisoras, Recepción, Mensual), un
                // recorrido por pestaña. El contenido de cada pestaña existe solo con ella abierta (x-if): sus pasos
                // van en modo 'dialogo' — la ayuda mira, no toca — y esperan a que la persona toque la pestaña.
                'recorridos' => [
                    [
                        'id' => 'trabajadores', 'v' => 4,
                        'titulo' => 'Indicadores de trabajadores',
                        'pregunta' => '¿Cómo veo los KPIs y la ficha de cada trabajadora?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="rep.pestanas"]', 'titulo' => 'Cuatro pestañas',
                             'texto' => 'Reportes se ordena en Aseo, Supervisoras, Recepción y Mensual. Cada pestaña carga solo lo suyo y la elegida se mantiene aunque recargues la página.'],
                            ['sel' => '[data-tour="rep.filtros"]', 'titulo' => 'Elige período y hotel',
                             'texto' => 'Con «Hoy», «Últimos 7 días» o «Últimos 30 días» eliges cuánto mirar; «Personalizado» abre un rango. El hotel vale para todas las pestañas y la trabajadora afina solo esta.'],
                            ['sel' => '[data-tour="rep.kpis"]', 'titulo' => 'Los KPIs del equipo',
                             'modo' => 'dialogo', 'abrir' => 'Toca la pestaña «Aseo» y la ayuda sigue sola.',
                             'texto' => 'Cada tarjeta resume un indicador del período: tasa de rechazo, eficiencia, créditos y más. El puntito de color avisa si va bien (verde), en alerta (amarillo) o crítico (rojo).'],
                            ['sel' => '[data-tour="rep.tabla"]', 'titulo' => 'Detalle por trabajadora',
                             'texto' => 'La tabla desglosa a cada persona: rechazo, eficiencia, créditos, aprobación a la 1ª y productividad. Al tocar una fila, los indicadores de arriba se filtran solo a esa trabajadora.'],
                            ['sel' => '[data-tour="rep.ficha"]', 'titulo' => 'La ficha del trabajador',
                             'texto' => 'Por persona: lo que quedó bien, separando lo inspeccionado (A) de lo que nadie inspeccionó (B, cuenta igual a su favor), lo asignado y sus porcentajes. El color la compara con el grupo (amarillo se aleja, rojo lejos).'],
                        ],
                    ],
                    [
                        'id' => 'supervisoras', 'v' => 1,
                        'titulo' => 'Supervisoras e inspección',
                        'pregunta' => '¿Cómo va la inspección y qué quedó pendiente?',
                        'requiere' => [],
                        'pasos' => [
                            // Solo quien tiene reportes.ver_supervisoras ve esta sección (privacidad jerárquica):
                            // la vista emite la bandera ve_supervisoras en data-vg-context.
                            ['sel' => '[data-tour="rep.supervisora"]', 'titulo' => 'La supervisora y su sección',
                             'requiere' => ['ve_supervisoras'],
                             'modo' => 'dialogo', 'abrir' => 'Toca la pestaña «Supervisoras» y la ayuda sigue sola.',
                             'texto' => 'Arriba, la sección frente a la meta: cobertura, rechazo y aprobación a la primera, con tendencia y por turno. Abajo, cada inspectora: piezas, aporte y lo que dijo Recepción. Lo aprobado solo por el sistema no cuenta.'],
                            // También lleva 'abrir': si el paso anterior se filtra por permiso, este pasa a ser el primero.
                            ['sel' => '[data-tour="rep.auditorias_pendientes"]', 'titulo' => 'Lo que falta inspeccionar hoy',
                             'modo' => 'dialogo', 'abrir' => 'Toca la pestaña «Supervisoras» y la ayuda sigue sola.',
                             'texto' => 'Este panel lista, por turno mañana y tarde, las piezas limpiadas hoy que nadie inspeccionó: sin veredicto o aprobadas solo por el sistema. Cada noche se envía por correo a los administradores.'],
                        ],
                    ],
                    [
                        'id' => 'recepcion', 'v' => 1,
                        'titulo' => 'Recepción y pre-entrega',
                        'pregunta' => '¿Qué revisó Recepción antes de entregar?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="rep.revision_entrega"]', 'titulo' => 'La inspección pre-entrega',
                             'modo' => 'dialogo', 'abrir' => 'Toca la pestaña «Recepción» y la ayuda sigue sola.',
                             'texto' => 'Cuenta los SÍ y los NO que Recepción registró antes de entregar, en el período y hotel elegidos. Abajo van la producción por recepcionista, los NO por motivo y el detalle con foto.'],
                        ],
                    ],
                    [
                        'id' => 'mensuales', 'v' => 5,
                        'titulo' => 'Consultar los resúmenes',
                        'pregunta' => '¿Cómo veo los totales de cada mes?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="rep.mensual"]', 'titulo' => 'Resumen mensual del equipo',
                             'modo' => 'dialogo', 'abrir' => 'Toca la pestaña «Mensual» y la ayuda sigue sola.',
                             'texto' => 'Elige el mes y verás por trabajador lo limpiado, sus días y horas, el bono de RRHH y sus créditos. «Corte hab./hora» es la base del mes, igual para jornada completa y parcial (por día hasta octubre de 2026).'],
                            // v7.17: el botón sale solo con horas_extras.registrar (bandera carga_extras).
                            ['sel' => '[data-tour="rep.horas_extras"]', 'titulo' => 'Horas extras del mes',
                             'requiere' => ['carga_extras'],
                             'texto' => 'Abre la cuadrícula del año con el total de horas extras de cada persona de Aseo, mes a mes. Cada mes se llena hasta el 6 del mes siguiente y después queda en solo lectura.'],
                            ['sel' => '[data-tour="rep.auditorias"]', 'titulo' => 'Inspecciones del mes',
                             'texto' => 'Aquí ves, por inspector, cuántas habitaciones revisó, cómo quedaron (aprobadas, con observación o rechazadas) y cuántas casillas del checklist desmarcó.'],
                            ['sel' => '[data-tour="rep.recepcion_mensual"]', 'titulo' => 'Recepción en el mes',
                             'texto' => 'Arriba el total de inspecciones pre-entrega del mes y abajo cuántas hizo cada recepcionista, una por limpieza. El SÍ y el NO están en la pestaña Recepción.'],
                            ['sel' => '[data-tour="rep.exportar"]', 'titulo' => 'Un solo botón para descargar',
                             'texto' => '«Exportar Excel» abre una ventana para elegir qué bajar: el resumen mensual (con pestañas de trabajadores, supervisores y Recepción), los KPIs del período o las inspecciones pendientes de un día.'],
                        ],
                    ],
                ],
            ],

            // Ajustes → Inspección pre-entrega (v7; en código «revision_entrega»). La inspección en sí se
            // hace desde la tarjeta de la pieza en Habitaciones (recorrido «inspeccionar» de 'habitaciones').
            'ajustes.revision_entrega' => [
                'nombre' => 'Inspección pre-entrega',
                'capacidad' => 'revision_entrega.configurar',
                'recorridos' => [
                    [
                        // v2 (v7.3): los motivos de un NO pasaron a Ajustes → Checklists y listas (recorrido «listas»).
                        'id' => 'configurar', 'v' => 2,
                        'titulo' => 'Configurar el NO',
                        'pregunta' => '¿Qué pasa cuando Recepción marca NO?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="rev.interruptor"]', 'titulo' => 'Elige qué hace un NO',
                             'texto' => 'Con «Solo avisar», la pieza no cambia de estado y la supervisora decide. Con «Devolver a limpieza», si estaba aprobada vuelve a sucia y se avisa a Cloudbeds.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AJUSTES.RBAC — generada del borrador (workflow), revisada.
            // ════════════════════════════════════════════════════════════
            'ajustes.rbac' => [
                'nombre' => 'Roles y permisos',
                'capacidad' => 'permisos.asignar_a_rol',
                'recorridos' => [
                    [
                        'id' => 'editar-matriz', 'v' => 1,
                        'titulo' => 'Cambiar los permisos',
                        'pregunta' => '¿Cómo doy o quito permisos a un rol?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="rbac.matriz"]', 'titulo' => 'La matriz de roles y permisos',
                             'texto' => 'Cada fila es un permiso y cada columna un rol. Toca la casilla del cruce para darle o quitarle ese permiso al rol; la que cambies queda con un borde ámbar hasta que guardes.'],
                            ['sel' => '[data-tour="rbac.guardar"]', 'titulo' => 'Guardar o descartar',
                             'texto' => 'Al cambiar algo aparece esta franja con los cambios sin guardar. «Guardar cambios» los aplica y «Descartar» los deshace; si te quitas «permisos.asignar_a_rol» te avisa que perderás el acceso.'],
                        ],
                    ],
                    [
                        'id' => 'crear-rol', 'v' => 1,
                        'titulo' => 'Crear un rol',
                        'pregunta' => '¿Cómo creo un rol nuevo?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="rbac.nuevo-rol"]', 'titulo' => 'Crear un rol nuevo',
                             'texto' => 'El botón «Nuevo rol» abre un formulario para crear un rol. Cuando lo guardas aparece como una columna más en la matriz, lista para asignarle permisos.'],
                        ],
                    ],
                    [
                        'id' => 'editar-borrar-rol', 'v' => 1,
                        'titulo' => 'Editar o borrar roles',
                        'pregunta' => '¿Cómo edito o elimino un rol?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="rbac.cabecera"]', 'titulo' => 'Editar un rol',
                             'texto' => 'En la cabecera de cada columna, el lápiz abre el rol para cambiar su nombre o descripción. En los roles de sistema (etiqueta «sys») el lápiz solo deja editar la descripción.'],
                            ['sel' => '[data-tour="rbac.cabecera"]', 'titulo' => 'Eliminar un rol',
                             'texto' => 'El tacho rojo borra el rol, previa confirmación. Solo aparece en los roles que no son de sistema, y si el rol tiene usuarios asignados la operación falla.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AJUSTES.CHECKLISTS — generada del borrador (workflow), revisada.
            // ════════════════════════════════════════════════════════════
            'ajustes.checklists' => [
                'nombre' => 'Editor de checklists',
                'capacidad' => 'checklists.editar',
                'recorridos' => [
                    // v2 (v7.3): la página tiene dos pestañas y el contenido de cada una existe solo con ella
                    // abierta (x-if): el primer paso espera en modo 'dialogo' a que se toque «Checklists».
                    [
                        'id' => 'editar', 'v' => 2,
                        'titulo' => 'Editar el checklist',
                        'pregunta' => '¿Cómo cambio los ítems y créditos de un tipo?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="chk.tarjetas"]', 'titulo' => 'Cada tipo, su checklist',
                             'modo' => 'dialogo', 'abrir' => 'Toca la pestaña «Checklists» y la ayuda sigue sola.',
                             'texto' => 'Cada tarjeta es un tipo de habitación con sus ítems y créditos. Al tocar «Editar checklist» se abre el editor para agregar, quitar y reordenar ítems, y ponerles créditos.'],
                            ['sel' => '[data-tour="chk.intro"]', 'titulo' => 'Qué ítems dan créditos',
                             'texto' => 'Solo los ítems marcados «Obligatorio» suman créditos cuando el trabajador los completa. Los opcionales no dan créditos, así que el total premia lo que de verdad importa.'],
                        ],
                    ],
                    [
                        'id' => 'por-hotel', 'v' => 2,
                        'titulo' => 'Separar por hotel',
                        'pregunta' => '¿Cómo le doy su propio checklist a cada hotel?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="chk.por-hotel"]', 'titulo' => 'Un checklist por hotel',
                             'modo' => 'dialogo', 'abrir' => 'Toca la pestaña «Checklists» y la ayuda sigue sola.',
                             'texto' => 'Al activar «Separar checklists por hotel», cada hotel puede tener su propia versión de un tipo; si no la tiene, usa la compartida. Aparece un selector «Compartido» y un botón por hotel para elegir cuál editas.'],
                            ['sel' => '[data-tour="chk.tarjetas"]', 'titulo' => 'Cambios solo de ese hotel',
                             'texto' => 'Con un hotel elegido, la tarjeta dice «Personalizar» cuando ese tipo todavía usa el compartido. Al guardar ahí, se crea o actualiza solo la versión de ese hotel; la compartida y la del otro hotel no cambian.'],
                        ],
                    ],
                    [
                        'id' => 'ver-versiones', 'v' => 2,
                        'titulo' => 'Ver versiones pasadas',
                        'pregunta' => '¿Dónde veo las versiones pasadas de un checklist?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="chk.tarjetas"]', 'titulo' => 'Abrir el historial',
                             'modo' => 'dialogo', 'abrir' => 'Toca la pestaña «Checklists» y la ayuda sigue sola.',
                             'texto' => 'El botón «Historial» de cada tarjeta abre las versiones anteriores del checklist, de solo lectura. No se pueden editar porque los reportes de días ya cerrados se calculan con ellas.'],
                        ],
                    ],
                    [
                        // v7.3 (gerencia, 10/10/2026): listas de selección, sin cuadros de texto.
                        'id' => 'listas', 'v' => 3,
                        'capacidad' => 'listas.editar',
                        'titulo' => 'Listas para elegir',
                        'pregunta' => '¿Cómo cambio las opciones de rechazar o saltar?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="ajc.pestanas"]', 'titulo' => 'Las pestañas',
                             'texto' => '«Checklists» tiene los ítems y créditos de cada tipo. «Listas» tiene las opciones que se eligen en vez de escribir: rechazar, reasignar, saltar, Cambio Tarea, Recepción y los problemas de cada hotel.'],
                            ['sel' => '[data-tour="lst.tarjetas"]', 'titulo' => 'Una tarjeta por acción',
                             'modo' => 'dialogo', 'abrir' => 'Toca la pestaña «Listas» y la ayuda sigue sola.',
                             'texto' => 'Cada tarjeta dice quién usa la lista y cuándo, y cuántas opciones tiene activas. Tócala para editarla.'],
                            ['sel' => '[data-tour="lst.opciones"]', 'titulo' => 'Ordena, renombra o apaga',
                             'modo' => 'dialogo', 'abrir' => 'Abre una lista y la ayuda sigue sola.',
                             'texto' => 'Las flechas cambian el orden, el lápiz el nombre y el interruptor apaga la opción. Una opción apagada sale de la lista pero queda en el historial. En los tickets, «Pieza» y «Áreas comunes» no se apagan.'],
                            ['sel' => '[data-tour="lst.nueva"]', 'titulo' => 'Agrega una opción',
                             'modo' => 'dialogo',
                             'texto' => 'Escribe la opción tal como la verá quien elige y toca «Agregar». Abajo, «Así lo ve» muestra los botones en el orden en que aparecen.'],
                            ['sel' => '[data-tour="lst.hotel"]', 'titulo' => 'Lista de cada hotel',
                             'modo' => 'dialogo', 'abrir' => 'Abre «Clasificación de problemas» y la ayuda sigue sola.',
                             'texto' => 'La clasificación de tickets va por hotel: elige el hotel arriba y edita su lista. «Abrir» baja a Dónde y a Qué pasó, y las migas te devuelven.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AJUSTES.ALERTAS — generada del borrador (workflow), revisada.
            // ════════════════════════════════════════════════════════════
            'ajustes.alertas' => [
                'nombre' => 'Alertas',
                'capacidad' => 'alertas.configurar_umbrales',
                'recorridos' => [
                    [
                        'id' => 'ajustar', 'v' => 1,
                        'titulo' => 'Ajustar los umbrales',
                        'pregunta' => '¿Cómo cambio los umbrales de las alertas?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="alt.explicacion"]', 'titulo' => 'Qué controlan estos valores',
                             'texto' => 'Estos minutos definen cuándo saltan las alertas predictivas, como la de «trabajador en riesgo». Si los subes o bajas, cambias qué tan pronto avisa el sistema.'],
                            ['sel' => '[data-tour="alt.campos"]', 'titulo' => 'Los cuatro valores',
                             'texto' => 'Cada valor es un tiempo en minutos y trae su «default» al lado. Si cambias uno, el campo se resalta en amarillo para que veas qué tocaste antes de guardar.'],
                            ['sel' => '[data-tour="alt.cambios"]', 'titulo' => 'Cambios sin guardar',
                             'texto' => 'Cuando editas algo aparece este aviso con el número de «cambios sin guardar». Es solo un recordatorio: todavía no se aplicó nada.'],
                            ['sel' => '[data-tour="alt.acciones"]', 'titulo' => 'Guardar o descartar',
                             'texto' => 'Con «Guardar» quedan aplicados los nuevos valores y el sistema recalcula las alertas al toque. Con «Descartar» vuelves a los valores que tenías al abrir.'],
                        ],
                    ],
                    [
                        'id' => 'recalcular', 'v' => 1,
                        'titulo' => 'Recalcular las alertas',
                        'pregunta' => '¿Cómo fuerzo el recálculo de las alertas?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="alt.recalcular"]', 'titulo' => 'Recalcular al instante',
                             'texto' => 'El botón «Recalcular ahora» vuelve a evaluar todas las alertas en el momento, sin esperar el intervalo automático. Úsalo para ver el efecto de un cambio recién guardado.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AJUSTES.IMPORTAR_TURNOS — generada del borrador (workflow), revisada.
            // ════════════════════════════════════════════════════════════
            'ajustes.importar_turnos' => [
                'nombre' => 'Importar turnos desde Breik',
                'capacidad' => 'turnos.importar',
                'recorridos' => [
                    [
                        'id' => 'subir', 'v' => 1,
                        'titulo' => 'Subir el CSV de Breik',
                        'pregunta' => '¿Cómo cargo el archivo de turnos?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="imp.instrucciones"]', 'titulo' => 'De dónde sale el archivo',
                             'texto' => 'Acá están los pasos para sacar el CSV desde Breik: entra a «Reportes», elige «Turnos planificados», marca el rango de fechas y usa «Exportar → CSV». Ese archivo es el que subes aquí.'],
                            ['sel' => '[data-tour="imp.dropzone"]', 'titulo' => 'Carga el CSV aquí',
                             'texto' => 'Arrastra el archivo a este recuadro o tócalo para elegirlo desde tu equipo. Acepta el CSV de Breik de hasta 5 MB; cuando queda cargado, ves su nombre en azul.'],
                            ['sel' => '[data-tour="imp.analizar"]', 'titulo' => 'Analiza el archivo',
                             'texto' => 'Con «Analizar archivo» el sistema lee el CSV y arma una vista previa, sin guardar nada todavía. Recién ahí pasas a revisar qué personas y turnos trae.'],
                        ],
                    ],
                    [
                        'id' => 'revisar', 'v' => 1,
                        'titulo' => 'Revisar la previsualización',
                        'pregunta' => '¿Qué se va a importar exactamente?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="imp.resumen"]', 'titulo' => 'El resumen de un vistazo',
                             'texto' => 'Estas tarjetas te muestran cuántos «Turnos nuevos» entrarían, cuántas «Personas» se reconocieron y el rango de fechas «Desde» y «Hasta» que cubre el archivo.'],
                            ['sel' => '[data-tour="imp.no-encontrados"]', 'titulo' => 'Personas que se omiten',
                             'texto' => 'Si alguien del archivo no está registrado en el sistema, aparece en este bloque «Personas no encontradas» y sus turnos no se importan. Créales antes su usuario si quieres incluirlos.'],
                        ],
                    ],
                    [
                        'id' => 'confirmar', 'v' => 1,
                        'titulo' => 'Confirmar la importación',
                        'pregunta' => '¿Cómo confirmo y evito duplicados?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="imp.duplicados"]', 'titulo' => 'Turnos que ya existen',
                             'texto' => 'Cuando algunos turnos ya están cargados para esas fechas, eliges qué hacer: «Saltar» los deja como están o «Reemplazar» los sobrescribe con los del archivo.'],
                            ['sel' => '[data-tour="imp.confirmar"]', 'titulo' => 'Confirma y termina',
                             'texto' => 'Con «Confirmar importación» se guardan los turnos nuevos y llegas a la pantalla de resultado, que te dice cuántos «turnos importados» quedaron y cuántos duplicados se omitieron.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AJUSTES — generada del borrador (workflow), revisada.
            // ════════════════════════════════════════════════════════════
            'ajustes' => [
                'nombre' => 'Ajustes',
                'recorridos' => [
                    [
                        'id' => 'navegar', 'v' => 1,
                        'titulo' => 'Recorrer los ajustes',
                        'pregunta' => '¿Qué puedo configurar acá?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="aj.secciones"]', 'titulo' => 'Las secciones de la app',
                             'texto' => 'Cada tarjeta te lleva a una sección para configurar la app, como «Mi cuenta», «Checklists» o «Turnos». Solo aparecen las que tus permisos permiten, así que puedes ver más o menos opciones que otra persona.'],
                            ['sel' => '[data-tour="aj.contador"]', 'titulo' => 'Cuántas tienes disponibles',
                             'texto' => 'Arriba dice cuántas «secciones disponibles» tienes según tu rol. Si te falta una que necesitas, pídele a un administrador que te dé el permiso.'],
                        ],
                    ],
                    [
                        'id' => 'activar', 'v' => 1,
                        'titulo' => 'Activar los avisos',
                        'pregunta' => '¿Cómo recibo alertas con la app cerrada?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="aj.push"]', 'titulo' => 'Notificaciones en el celular',
                             'texto' => 'Al activar el interruptor, este dispositivo recibe alertas aunque la app esté cerrada y queda como «Activadas en este dispositivo». Si el navegador las bloqueó, verás «Bloqueado» y hay que habilitarlas ahí.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AJUSTES.COLORES — generada del borrador (workflow), revisada.
            // ════════════════════════════════════════════════════════════
            'ajustes.colores' => [
                'nombre' => 'Colores',
                'capacidad' => 'apariencia.editar',
                'recorridos' => [
                    [
                        'id' => 'estados', 'v' => 1,
                        'titulo' => 'Pintar los estados',
                        'pregunta' => '¿Cómo cambio el color de cada estado?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="col.estados"]', 'titulo' => 'Un color por estado',
                             'texto' => 'Cada estado de la pieza tiene su color. Toca el cuadrito de color de la fila y elige uno nuevo; la muestra de al lado te anticipa cómo se verá esa etiqueta en las tarjetas.'],
                            ['sel' => '[data-tour="col.guardar"]', 'titulo' => 'Aplica para todo el equipo',
                             'texto' => 'Al tocar «Guardar colores» el cambio queda aplicado para todo el equipo al instante. La app deriva sola las versiones para modo claro y oscuro, no tienes que hacer nada más.'],
                        ],
                    ],
                    [
                        'id' => 'hoteles', 'v' => 1,
                        'titulo' => 'Marcar cada hotel',
                        'pregunta' => '¿Cómo distingo las piezas de cada hotel?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="col.hoteles"]', 'titulo' => 'El acento de cada hotel',
                             'texto' => 'Cada hotel tiene un color de acento que pinta el borde de sus tarjetas. Elige el color y la mini-tarjeta de muestra te enseña cómo quedan el borde y el tinte resultantes.'],
                            ['sel' => '[data-tour="col.guardar"]', 'titulo' => 'Guarda para que se vea',
                             'texto' => 'El acento nuevo se aplica en toda la app recién cuando tocas «Guardar colores». Antes de eso solo lo ves en la muestra de esta pantalla.'],
                        ],
                    ],
                    [
                        'id' => 'restaurar', 'v' => 1,
                        'titulo' => 'Restaurar la paleta',
                        'pregunta' => '¿Cómo vuelvo a los colores originales?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="col.restaurar"]', 'titulo' => 'Volver a los originales',
                             'texto' => '«Restaurar originales» recarga la paleta inicial de la app en el editor. Ojo: todavía no se aplica, tienes que tocar «Guardar colores» para que el equipo la vea.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AJUSTES.MI_CUENTA — generada del borrador (workflow), revisada.
            // ════════════════════════════════════════════════════════════
            'ajustes.mi_cuenta' => [
                'nombre' => 'Mi cuenta',
                'recorridos' => [
                    [
                        'id' => 'editar', 'v' => 1,
                        'titulo' => 'Editar tus datos',
                        'pregunta' => '¿Cómo cambio mi nombre o email?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="cta.datos"]', 'titulo' => 'Tus datos personales',
                             'texto' => 'Tu «RUT» queda fijo, pero puedes cambiar tu nombre, email y hotel por defecto. Al tocar «Guardar cambios» se guardan y la pantalla se actualiza; si los campos aparecen bloqueados es que no tienes permiso para editarlos.'],
                        ],
                    ],
                    [
                        'id' => 'tema', 'v' => 1,
                        'titulo' => 'Elegir el tema',
                        'pregunta' => '¿Cómo pongo la app en modo oscuro?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="cta.tema"]', 'titulo' => 'Claro, oscuro o automático',
                             'texto' => 'Eliges entre «Automático», «Claro» u «Oscuro». El cambio se aplica al instante y queda recordado en este dispositivo; «Automático» sigue lo que use tu teléfono o computador.'],
                        ],
                    ],
                    [
                        'id' => 'seguridad', 'v' => 1,
                        'titulo' => 'Cerrar sesión o clave',
                        'pregunta' => '¿Cómo cambio mi clave o cierro sesión?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="cta.seguridad"]', 'titulo' => 'Cambiar tu contraseña',
                             'texto' => 'Al tocar «Cambiar contraseña» se abre una ventana para poner una clave nueva. Así mantienes tu cuenta protegida.'],
                            ['sel' => '[data-tour="cta.sesion"]', 'titulo' => 'Cerrar tu sesión',
                             'texto' => 'Al tocar «Cerrar sesión» te pedimos confirmar y luego te lleva de vuelta al inicio de sesión. Úsalo cuando termines, sobre todo en un equipo compartido.'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  AJUSTES.VERSIONES — generada del borrador (workflow), revisada.
            // ════════════════════════════════════════════════════════════
            'ajustes.versiones' => [
                'nombre' => 'Versiones',
                'recorridos' => [
                    [
                        'id' => 'entender-historial', 'v' => 1,
                        'titulo' => 'Leer el historial',
                        'pregunta' => '¿Qué muestra el historial de versiones?',
                        'requiere' => [],
                        'pasos' => [
                            ['sel' => '[data-tour="ver.encabezado"]', 'titulo' => 'En qué versión estás',
                             'texto' => 'Acá arriba te decimos qué versión de la app estás usando ahora mismo. Es solo informativo: esta pantalla no cambia nada, únicamente muestra los cambios que ha tenido la app.'],
                            ['sel' => '[data-tour="ver.lista"]', 'titulo' => 'Cada versión y sus cambios',
                             'texto' => 'Cada fila es una versión: a la izquierda su número y su fecha, a la derecha lo que se cambió en ella. La versión que estás usando aparece en azul con «En uso»; las que todavía no salen dicen «Sin publicar».'],
                        ],
                    ],
                ],
            ],

            // ════════════════════════════════════════════════════════════
            //  PLANTILLA — copia esto para una pantalla nueva (y bórrala si
            //  no la usas; no la publiques con textos de relleno).
            // ════════════════════════════════════════════════════════════
            // 'mi.pantalla' => [
            //     'nombre'    => 'Nombre visible',
            //     'capacidad' => 'mi.permiso',   // o quítalo si la ve cualquiera
            //     'recorridos' => [
            //         [
            //             'id'       => 'hacer-lo-principal',
            //             'v'        => 1,
            //             'titulo'   => 'Hacer lo principal',       // <= 28
            //             'pregunta' => '¿Cómo hago lo principal?',  // <= 60
            //             'requiere' => [],
            //             'pasos' => [
            //                 ['sel' => '[data-tour="mi.bloque"]', 'titulo' => 'Empieza acá',
            //                  'texto' => 'Explica el RESULTADO, no el control. «Al guardar» queda disponible.'],
            //             ],
            //         ],
            //     ],
            // ],
        ];
    }
}
