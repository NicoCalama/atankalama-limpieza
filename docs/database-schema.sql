-- ============================================================================
-- Atankalama Limpieza — Schema SQLite
-- Versión: 1.0 — 2026-04-14
-- Motor: SQLite 3.35+ (requiere soporte de CHECK y FK)
-- Encoding: UTF-8
--
-- Este archivo es la FUENTE DE VERDAD del esquema de datos.
-- Cualquier cambio debe reflejarse aquí antes de crear migraciones.
--
-- Orden de creación: respeta dependencias de FK (padres antes que hijos).
-- Todas las fechas/horas en ISO 8601 (TEXT). Zona horaria: America/Santiago.
-- Booleans como INTEGER 0/1.
--
-- Convenciones:
--   - snake_case para tablas y columnas
--   - PK = id INTEGER PRIMARY KEY AUTOINCREMENT (salvo catálogos con código)
--   - created_at / updated_at en TEXT (ISO 8601)
--   - FK siempre con ON DELETE explícito
-- ============================================================================

PRAGMA foreign_keys = ON;
PRAGMA journal_mode = WAL;

-- ============================================================================
-- BLOQUE 1 — RBAC / AUTH
-- ============================================================================

-- Catálogo de permisos (ver docs/roles-permisos.md)
-- Se puebla vía seeder database/seeds/permisos.php con INSERT OR IGNORE.
CREATE TABLE permisos (
    codigo       TEXT PRIMARY KEY,           -- ej: 'habitaciones.ver_todas'
    descripcion  TEXT NOT NULL,
    categoria    TEXT NOT NULL,              -- ej: 'Habitaciones', 'Auditoría'
    scope        TEXT NOT NULL CHECK (scope IN ('global', 'propio')),
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);

-- Roles del sistema (4 por defecto: Trabajador, Supervisora, Recepción, Admin)
-- Editables desde Ajustes (crear/renombrar/eliminar).
CREATE TABLE roles (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    nombre       TEXT NOT NULL UNIQUE,
    descripcion  TEXT,
    es_sistema   INTEGER NOT NULL DEFAULT 0 CHECK (es_sistema IN (0, 1)),  -- 1 = no eliminable
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);

-- Matriz rol × permiso (editable desde Ajustes → Roles y Permisos)
CREATE TABLE rol_permisos (
    rol_id           INTEGER NOT NULL,
    permiso_codigo   TEXT NOT NULL,
    created_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    PRIMARY KEY (rol_id, permiso_codigo),
    FOREIGN KEY (rol_id) REFERENCES roles(id) ON DELETE CASCADE,
    FOREIGN KEY (permiso_codigo) REFERENCES permisos(codigo) ON DELETE CASCADE
);

-- Usuarios del sistema
CREATE TABLE usuarios (
    id                    INTEGER PRIMARY KEY AUTOINCREMENT,
    rut                   TEXT NOT NULL UNIQUE,        -- formato 12345678-9 sin puntos, con guión
    nombre                TEXT NOT NULL,
    email                 TEXT,                        -- opcional
    password_hash         TEXT NOT NULL,
    requiere_cambio_pwd   INTEGER NOT NULL DEFAULT 1 CHECK (requiere_cambio_pwd IN (0, 1)),
    activo                INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    hotel_default         TEXT CHECK (hotel_default IN ('1_sur', 'inn', 'ambos')),
    jornada               TEXT CHECK (jornada IN ('completa', 'parcial')),  -- NULL = sin definir (contexto de KPIs)
    tema_preferido        TEXT NOT NULL DEFAULT 'auto' CHECK (tema_preferido IN ('auto', 'claro', 'oscuro')),
    created_at            TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at            TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    last_login_at         TEXT
);

CREATE INDEX idx_usuarios_rut ON usuarios(rut);
CREATE INDEX idx_usuarios_activo ON usuarios(activo);

-- Un usuario puede tener múltiples roles; permisos efectivos = unión
CREATE TABLE usuarios_roles (
    usuario_id   INTEGER NOT NULL,
    rol_id       INTEGER NOT NULL,
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    PRIMARY KEY (usuario_id, rol_id),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (rol_id) REFERENCES roles(id) ON DELETE CASCADE
);

-- v7.22 (reunión del 08/11/2026): supervisores de cada persona, uno o varios, desde su ficha en
-- Usuarios. Al asignarle un ticket, el aviso llega también a ellos. Ver docs/tickets.md §6.2.
CREATE TABLE usuarios_supervisores (
    usuario_id      INTEGER NOT NULL,
    supervisor_id   INTEGER NOT NULL,
    created_at      TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    PRIMARY KEY (usuario_id, supervisor_id),               -- nadie es su propio supervisor: lo valida SupervisoresService
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (supervisor_id) REFERENCES usuarios(id) ON DELETE CASCADE
);

CREATE INDEX idx_usuarios_supervisores_supervisor ON usuarios_supervisores(supervisor_id);

-- Sesiones activas (cookie HTTPOnly)
CREATE TABLE sesiones (
    token               TEXT PRIMARY KEY,                  -- token opaco generado con random_bytes
    usuario_id          INTEGER NOT NULL,
    ip                  TEXT,
    user_agent          TEXT,
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    expires_at          TEXT NOT NULL,
    -- Modo espía (solo lectura): admin viendo la app como otro usuario. NULL = sesión normal.
    -- Mientras está seteado, AuthCheck sustituye el usuario de la request por este objetivo
    -- y bloquea toda mutación (ver Middleware/AuthCheck.php).
    espia_objetivo_id   INTEGER,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (espia_objetivo_id) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_sesiones_usuario ON sesiones(usuario_id);
CREATE INDEX idx_sesiones_expires ON sesiones(expires_at);

-- Contraseñas temporales generadas al crear usuario o al reset
-- NO se guarda la pwd en claro; esta tabla solo deja traza del evento
CREATE TABLE contrasenas_temporales (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id       INTEGER NOT NULL,
    generada_por     INTEGER,                           -- NULL = sistema (auto), else = admin que la generó
    motivo           TEXT NOT NULL CHECK (motivo IN ('creacion', 'reset_admin', 'olvido')),
    usada            INTEGER NOT NULL DEFAULT 0 CHECK (usada IN (0, 1)),
    created_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    usada_at         TEXT,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (generada_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_contrasenas_usuario ON contrasenas_temporales(usuario_id);

-- Intentos de login fallidos (rate limiting / throttle de POST /api/auth/login)
-- Cada fila representa UN intento fallido. La clave combina rut|ip para penalizar
-- al RUT desde una IP específica sin afectar a otros usuarios o IPs distintas.
-- Política: si en los últimos LOGIN_THROTTLE_VENTANA_MINUTOS minutos hay >=
-- LOGIN_THROTTLE_MAX_INTENTOS filas para esa clave, el siguiente intento se
-- rechaza con HTTP 429 (THROTTLED). Al login exitoso se borran las filas de la clave.
CREATE TABLE intentos_login (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    clave        TEXT NOT NULL,                            -- "<rut>|<ip>" o "<rut>|sin_ip"
    creado_at    TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);

CREATE INDEX idx_intentos_login_clave_creado ON intentos_login(clave, creado_at);

-- ============================================================================
-- BLOQUE 2 — OPERACIÓN (hoteles, habitaciones, turnos, asignaciones, checklist)
-- ============================================================================

-- Hoteles (2 por ahora: Atankalama 1 Sur, Atankalama Inn)
CREATE TABLE hoteles (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo       TEXT NOT NULL UNIQUE,              -- '1_sur', 'inn'
    nombre       TEXT NOT NULL,
    cloudbeds_property_id  TEXT,                    -- ID del hotel en Cloudbeds
    activo       INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    sabanas_cada_n_dias  INTEGER NOT NULL DEFAULT 4,  -- cada cuántas noches avisar cambio de sábanas en stayover. Ver docs/ocupacion-y-sabanas.md
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);

-- Tipos de habitación (doble, matrimonial, suite, etc.)
CREATE TABLE tipos_habitacion (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    nombre       TEXT NOT NULL UNIQUE,
    descripcion  TEXT,
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);

-- Edificios
-- Representa las estructuras físicas que contienen habitaciones
CREATE TABLE edificios (
    id             INTEGER PRIMARY KEY AUTOINCREMENT,
    hotel_id       INTEGER NOT NULL,
    nombre         TEXT NOT NULL,
    pisos          INTEGER DEFAULT 1,
    estado         TEXT NOT NULL DEFAULT 'operativo',
    orden          INTEGER NOT NULL DEFAULT 0,
    created_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (hotel_id) REFERENCES hoteles(id) ON DELETE RESTRICT
);

-- Habitaciones
-- Estado refleja el ciclo de vida: sucia → en_progreso → completada_pendiente_auditoria → aprobada/aprobada_con_observacion/rechazada
CREATE TABLE habitaciones (
    id                      INTEGER PRIMARY KEY AUTOINCREMENT,
    hotel_id                INTEGER NOT NULL,
    numero                  TEXT NOT NULL,                    -- '101', '203A', etc.
    edificio_id             INTEGER,                          -- ID referencial de edificio (existente en BD)
    edificio                TEXT,                             -- nombre del edificio (opcional)
    piso                    INTEGER,                          -- número de piso (opcional)
    tipo_habitacion_id      INTEGER NOT NULL,
    cloudbeds_room_id       TEXT,                             -- mapeo con Cloudbeds
    cloudbeds_room_name     TEXT,                             -- espejo crudo del roomName de Cloudbeds (ej. «511-EXE3 2S»)
    estado                  TEXT NOT NULL DEFAULT 'sucia' CHECK (estado IN (
        'sucia', 'en_progreso', 'completada_pendiente_auditoria',
        'aprobada', 'aprobada_con_observacion', 'aprobada_automatica', 'rechazada'
    )),
    activa                  INTEGER NOT NULL DEFAULT 1 CHECK (activa IN (0, 1)),
    es_espacio_comun        INTEGER NOT NULL DEFAULT 0 CHECK (es_espacio_comun IN (0, 1)),  -- 1 = área común (piscina, pasillo…); sin Cloudbeds ni auditoría. Ver docs/areas-comunes.md
    area_beta               INTEGER NOT NULL DEFAULT 0 CHECK (area_beta IN (0, 1)),  -- v7.27: 1 = área común armada desde el catálogo de tareas, con créditos por m². Ver docs/areas-comunes.md §9
    es_prueba               INTEGER NOT NULL DEFAULT 0 CHECK (es_prueba IN (0, 1)),  -- 1 = habitación de prueba (v7.5): sin Cloudbeds, fuera de KPIs y avisos, solo la ve habitaciones.ver_prueba. Ver docs/habitacion-prueba.md
    minimo_terminar_min     INTEGER,                              -- v7.6, solo áreas comunes: minutos mínimos desde que se empieza para poder terminar (0 = sin mínimo); NULL = el general de 3 min. Valores en EspacioService::MINIMOS_TERMINAR_MIN. Ver docs/areas-comunes.md
    -- Ocupación sincronizada desde Cloudbeds (getHousekeepingStatus). Es contexto: NO cambia 'estado'. Ver docs/ocupacion-y-sabanas.md
    cb_frontdesk_status     TEXT CHECK (cb_frontdesk_status IN ('check-in', 'check-out', 'stayover', 'turnover', 'unused')),
    cb_ocupada              INTEGER CHECK (cb_ocupada IN (0, 1)),
    cb_arrival_date         TEXT,                             -- entrada del huésped actual (YYYY-MM-DD)
    cb_departure_date       TEXT,                             -- salida prevista (YYYY-MM-DD)
    cb_ocupacion_sync_at    TEXT,                             -- cuándo se refrescó la ocupación
    cb_huesped              TEXT,                             -- guestName de getReservationAssignments (texto libre; puede incluir empresa)
    cb_huespedes            INTEGER,                          -- adultos+niños en la pieza hoy (si ya salieron, los que salieron hoy). getReservations
    cb_huespedes_llegan     INTEGER,                          -- adultos+niños que llegan hoy y aún no hacen check-in. getReservations
    -- Bloqueo en Cloudbeds (v7.8): mantención (out_of_service) o cerrada (blocked_dates), leído en cada sync con
    -- getRoomBlocks; «bloqueada» = Cloudbeds la da bloqueada (roomBlocked) sin poder saber el tipo. NULL = no está bloqueada.
    -- Mientras dura no se asigna ni está en ninguna cola. Ver docs/cloudbeds.md §4.5
    cb_bloqueo_tipo         TEXT CHECK (cb_bloqueo_tipo IN ('mantencion', 'cerrada', 'bloqueada')),
    cb_bloqueo_motivo       TEXT,                             -- roomBlockReason de Cloudbeds (texto libre que escribe el hotel)
    cb_bloqueo_desde        TEXT,                             -- YYYY-MM-DD
    cb_bloqueo_hasta        TEXT,                             -- YYYY-MM-DD (endDate de Cloudbeds)
    -- 1 = salió de un bloqueo y su próxima limpieza es completa, con cambio de sábanas (v7.8). Se apaga al terminarla.
    limpieza_completa_pendiente INTEGER NOT NULL DEFAULT 0 CHECK (limpieza_completa_pendiente IN (0, 1)),
    -- Nochero: pieza con huésped de turno día Y turno noche (hotel minero), necesita aseo dos
    -- veces al día. Mientras es_nochero=1 y nochero_hasta (YYYY-MM-DD) no venció, el cron de
    -- la hora de la tarde (Ajustes, 16:00 por defecto) la vuelve a 'sucia' si ya quedó aprobada.
    es_nochero              INTEGER NOT NULL DEFAULT 0 CHECK (es_nochero IN (0, 1)),
    nochero_hasta           TEXT,                             -- último día vigente (YYYY-MM-DD)
    nochero_ultima_reversion TEXT,                            -- último día (YYYY-MM-DD) en que el cron ya la revirtió a sucia; evita revertirla más de una vez por día si el trabajador la vuelve a aprobar
    -- v7.23 (reunión del 08/11/2026): la chapa. Sin marca (es_nochero=0) es «Día». Con marca, 'dia_noche' (dos aseos:
    -- el barrido de la hora de la tarde la vuelve a sucia, como siempre) o 'noche' (un aseo en la tarde: no entra al
    -- barrido). Las marcas de antes de la v7.23 quedan 'dia_noche'. Solo cuenta mientras es_nochero=1.
    nochero_modo            TEXT NOT NULL DEFAULT 'dia_noche' CHECK (nochero_modo IN ('noche', 'dia_noche')),
    -- Nota de Recepción para la mucama: instrucción puntual para la próxima limpieza (ej.
    -- "cliente pidió cama extra"). Una nota activa por habitación (no historial); se limpia
    -- sola al completar la ejecución. Ver ChecklistService::completar().
    nota_recepcion          TEXT,
    nota_recepcion_autor_id INTEGER,
    nota_recepcion_at       TEXT,
    -- v7.28: «Pieza desocupada». Recepción avisa desde el menú de la tarjeta que el huésped ya dejó la pieza y el
    -- número se pone rojo. Vale solo el día en que se marcó (se calcula al leer, sin cron) y se borra al terminar la
    -- limpieza o con «Marcar limpia». No cambia el estado ni se avisa a Cloudbeds. Ver HabitacionService::marcarDesocupada().
    desocupada_at           TEXT,                             -- cuándo se marcó (ISO UTC); NULL = sin marca
    desocupada_por          INTEGER,                          -- quién la marcó (sin FK: columna agregada después)
    -- v7.28: sábanas por pieza (menú ⋮ de la tarjeta → «Sábanas»). Sin FK: columnas agregadas después.
    --  · opción del catálogo sabanas_opciones («Cada N días») vigente hasta sabanas_opcion_hasta inclusive; vencida
    --    (o sin opción) vale la regla del hotel (hoteles.sabanas_cada_n_dias). Se calcula al leer, sin cron.
    --  · cambio manual: sabanas_manual_pendiente = 1 → la próxima limpieza trae el ítem de sábanas; al terminarla se
    --    apaga y sabanas_manual_el guarda el día, desde el que se cuenta el próximo cambio. Ver SabanasPiezaService.
    sabanas_opcion_id       INTEGER,
    sabanas_opcion_hasta    TEXT,                             -- último día vigente (YYYY-MM-DD)
    sabanas_manual_pendiente INTEGER NOT NULL DEFAULT 0 CHECK (sabanas_manual_pendiente IN (0, 1)),
    sabanas_manual_el       TEXT,                             -- día (YYYY-MM-DD) del último cambio manual hecho
    -- Posición manual de la bandeja de auditoría (drag&drop de la supervisora); NULL = sin orden manual.
    auditoria_orden         INTEGER,
    created_at              TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at              TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    UNIQUE (hotel_id, numero),
    FOREIGN KEY (hotel_id) REFERENCES hoteles(id) ON DELETE RESTRICT,
    FOREIGN KEY (tipo_habitacion_id) REFERENCES tipos_habitacion(id) ON DELETE RESTRICT,
    FOREIGN KEY (nota_recepcion_autor_id) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_habitaciones_estado ON habitaciones(estado);
CREATE INDEX idx_habitaciones_hotel ON habitaciones(hotel_id);
CREATE INDEX idx_habitaciones_nochero ON habitaciones(es_nochero);
CREATE INDEX idx_habitaciones_auditoria_orden ON habitaciones(auditoria_orden);

-- Turnos (mañana 08:00-16:00, tarde 14:00-22:00 — configurables)
CREATE TABLE turnos (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    nombre       TEXT NOT NULL UNIQUE,                  -- 'mañana', 'tarde'
    hora_inicio  TEXT NOT NULL,                         -- 'HH:MM'
    hora_fin     TEXT NOT NULL,                         -- 'HH:MM'
    activo       INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);

-- Asignación de turno a un trabajador para un día específico
CREATE TABLE usuarios_turnos (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id   INTEGER NOT NULL,
    turno_id     INTEGER NOT NULL,
    fecha        TEXT NOT NULL,                         -- 'YYYY-MM-DD'
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    UNIQUE (usuario_id, fecha),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (turno_id) REFERENCES turnos(id) ON DELETE RESTRICT
);

CREATE INDEX idx_usuarios_turnos_fecha ON usuarios_turnos(fecha);

-- Días festivos: solo informativo, se muestran resaltados en el calendario de turnos.
CREATE TABLE festivos (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    fecha        TEXT NOT NULL UNIQUE,                  -- 'YYYY-MM-DD'
    nombre       TEXT NOT NULL,                         -- ej. 'Fiestas Patrias'
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);

CREATE INDEX idx_festivos_fecha ON festivos(fecha);

-- Asignaciones de habitación a trabajador
CREATE TABLE asignaciones (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    habitacion_id   INTEGER NOT NULL,
    usuario_id      INTEGER NOT NULL,                   -- trabajador asignado
    asignado_por    INTEGER,                            -- NULL = auto (round-robin), else = supervisora
    orden_cola      INTEGER NOT NULL DEFAULT 0,         -- posición en la cola del trabajador
    fecha           TEXT NOT NULL,                      -- 'YYYY-MM-DD' del turno
    franja          TEXT CHECK (franja IN ('mañana', 'tarde', 'noche')),  -- ventana de la limpieza (día/noche); NULL = sin etiqueta. Ver docs/limpiezas-multiples-dia.md
    activa          INTEGER NOT NULL DEFAULT 1 CHECK (activa IN (0, 1)),  -- 0 si se reasignó
    created_at      TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (habitacion_id) REFERENCES habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (asignado_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_asignaciones_usuario_fecha ON asignaciones(usuario_id, fecha);
CREATE INDEX idx_asignaciones_habitacion ON asignaciones(habitacion_id);
CREATE INDEX idx_asignaciones_activa ON asignaciones(activa);

-- Templates de checklist por tipo de habitación
CREATE TABLE checklists_template (
    id                    INTEGER PRIMARY KEY AUTOINCREMENT,
    tipo_habitacion_id    INTEGER NOT NULL,
    habitacion_id         INTEGER,                             -- si != NULL, template propio de un espacio (área común); las piezas de huésped lo dejan NULL y se resuelven por tipo. Ver docs/areas-comunes.md
    hotel_id              INTEGER,                             -- NULL = checklist compartido del tipo (ambos hoteles); si != NULL, override del tipo para ESE hotel. Solo se consulta si tipos_checklist_por_hotel está activo. Ver docs/checklist.md
    nombre                TEXT NOT NULL,
    version               INTEGER NOT NULL DEFAULT 1,          -- versión dentro de la raíz; editar un checklist crea la v(N+1) (copy-on-write). Ver plan.md §8.6
    raiz_id               INTEGER,                             -- agrupa todas las versiones de un mismo checklist; en la v1 es igual al propio id
    creado_por            INTEGER,                             -- quién creó esta versión
    activo                INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),  -- solo UNA versión activa por raíz: la vigente
    created_at            TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at            TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (tipo_habitacion_id) REFERENCES tipos_habitacion(id) ON DELETE RESTRICT,
    FOREIGN KEY (habitacion_id) REFERENCES habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (hotel_id) REFERENCES hoteles(id) ON DELETE CASCADE,
    FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_checklists_template_habitacion ON checklists_template(habitacion_id);
CREATE INDEX idx_checklists_template_tipo_hotel ON checklists_template(tipo_habitacion_id, hotel_id);
-- UNIQUE, no un índice suelto: garantiza que dos guardados simultáneos del mismo checklist no
-- puedan insertar la misma version (el segundo falla y su transacción se deshace).
CREATE UNIQUE INDEX idx_checklists_template_raiz_version ON checklists_template(raiz_id, version);

-- Items del template (orden, descripción, obligatoriedad)
CREATE TABLE items_checklist (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    template_id         INTEGER NOT NULL,
    orden               INTEGER NOT NULL,
    descripcion         TEXT NOT NULL,
    obligatorio         INTEGER NOT NULL DEFAULT 1 CHECK (obligatorio IN (0, 1)),
    creditos            INTEGER NOT NULL DEFAULT 1 CHECK (creditos >= 0),  -- peso de créditos del ítem; solo cuenta para créditos si obligatorio=1. Ver docs/creditos-rework.md
    es_cambio_sabanas   INTEGER NOT NULL DEFAULT 0 CHECK (es_cambio_sabanas IN (0, 1)),  -- 1 = ítem de sábanas: se muestra y se exige solo en las limpiezas que llevan cambio de sábanas (ejecuciones_checklist.con_cambio_sabanas, v7.7). Ver docs/ocupacion-y-sabanas.md
    activo              INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (template_id) REFERENCES checklists_template(id) ON DELETE CASCADE
);

CREATE INDEX idx_items_checklist_template ON items_checklist(template_id);

-- Ejecución concreta de un checklist (una por habitación × asignación)
-- timestamp_inicio / timestamp_fin son OCULTOS al trabajador (tracking interno)
CREATE TABLE ejecuciones_checklist (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    habitacion_id       INTEGER NOT NULL,
    asignacion_id       INTEGER NOT NULL,
    usuario_id          INTEGER NOT NULL,                -- trabajador que la ejecuta
    template_id         INTEGER NOT NULL,
    estado              TEXT NOT NULL DEFAULT 'en_progreso' CHECK (estado IN (
        'en_progreso', 'completada', 'auditada'
    )),
    timestamp_inicio    TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    timestamp_fin       TEXT,                            -- se setea al marcar "habitación terminada"
    auditoria_iniciada_at TEXT,                          -- instante en que la supervisora ABRIÓ la pieza para inspeccionarla (se sobreescribe en cada apertura); KPI "tiempo por auditación" = auditorias.created_at − este valor. Ver docs/kpis-sueldos.md (Supervisora S1.2)
    cerrada_por_sistema INTEGER NOT NULL DEFAULT 0 CHECK (cerrada_por_sistema IN (0, 1)),  -- 1 = nadie apretó «terminar»: la cerró el cierre de la noche (v6.19). No da créditos ni cuenta como limpieza hecha. Ver docs/checklist.md
    con_cambio_sabanas  INTEGER NOT NULL DEFAULT 1 CHECK (con_cambio_sabanas IN (0, 1)),  -- v7.7: ¿esta limpieza lleva cambio de sábanas? Se decide al empezar (SabanasService::llevaCambioSabanas). 0 = los ítems es_cambio_sabanas no se muestran, no se exigen ni dan créditos. Las limpiezas anteriores a la v7.7 quedan en 1 (todos los ítems). Ver docs/checklist.md
    premarcada          INTEGER NOT NULL DEFAULT 0 CHECK (premarcada IN (0, 1)),  -- v7.24: 1 = llegó con el checklist ya marcado a nombre de quien limpia (pieza Noche o Día/Noche, empezada desde la hora de la tarde). Créditos normales; queda fuera del tiempo promedio de las alertas predictivas. Ver docs/nocheros.md
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (habitacion_id) REFERENCES habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (asignacion_id) REFERENCES asignaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (template_id) REFERENCES checklists_template(id) ON DELETE RESTRICT
);

CREATE INDEX idx_ejecuciones_habitacion ON ejecuciones_checklist(habitacion_id);
CREATE INDEX idx_ejecuciones_usuario ON ejecuciones_checklist(usuario_id);
CREATE INDEX idx_ejecuciones_estado ON ejecuciones_checklist(estado);

-- Estado tap-a-tap de cada item dentro de una ejecución
-- Se inserta/actualiza al instante con cada marca/desmarca del trabajador
CREATE TABLE ejecuciones_items (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    ejecucion_id        INTEGER NOT NULL,
    item_id             INTEGER NOT NULL,
    marcado             INTEGER NOT NULL DEFAULT 0 CHECK (marcado IN (0, 1)),
    desmarcado_por_auditor  INTEGER NOT NULL DEFAULT 0 CHECK (desmarcado_por_auditor IN (0, 1)),
    marcado_por         INTEGER,   -- quién marcó el ítem: reparte créditos en re-limpieza (ver docs/creditos-rework.md)
    updated_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    UNIQUE (ejecucion_id, item_id),
    FOREIGN KEY (ejecucion_id) REFERENCES ejecuciones_checklist(id) ON DELETE CASCADE,
    FOREIGN KEY (item_id) REFERENCES items_checklist(id) ON DELETE RESTRICT,
    FOREIGN KEY (marcado_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_ejecuciones_items_ejecucion ON ejecuciones_items(ejecucion_id);

-- ============================================================================
-- ÁREAS COMUNES BETA (v7.27, propuesta de Nicolás del 11/11/2026). Ver docs/areas-comunes.md §9
-- ============================================================================

-- Catálogo de tareas, único para los dos hoteles. El valor por m² es el mismo en todas las áreas.
CREATE TABLE tareas_catalogo (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    nombre              TEXT NOT NULL,
    nombre_busqueda     TEXT NOT NULL UNIQUE,                 -- minúsculas y sin acentos: la búsqueda y que no se repitan
    creditos_m2         REAL NOT NULL CHECK (creditos_m2 > 0),
    activa              INTEGER NOT NULL DEFAULT 1 CHECK (activa IN (0, 1)),
    creado_por          INTEGER,
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

-- Composición de cada área beta: sus tareas fijas (base) y los m² recordados de sus extras.
CREATE TABLE espacio_tareas (
    habitacion_id       INTEGER NOT NULL,
    tarea_id            INTEGER NOT NULL,
    m2                  REAL NOT NULL CHECK (m2 > 0),
    tipo                TEXT NOT NULL DEFAULT 'base' CHECK (tipo IN ('base', 'extra')),
    orden               INTEGER NOT NULL DEFAULT 0,
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    PRIMARY KEY (habitacion_id, tarea_id),
    FOREIGN KEY (habitacion_id) REFERENCES habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (tarea_id) REFERENCES tareas_catalogo(id) ON DELETE RESTRICT
);

CREATE INDEX idx_espacio_tareas_tarea ON espacio_tareas(tarea_id);

-- Extras de una limpieza puntual. Solo áreas comunes: las habitaciones no leen esta tabla.
-- ejecucion_id NULL = todavía nadie empieza esa limpieza (el extra espera en el área y la fecha).
CREATE TABLE extras_areas_comunes (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    habitacion_id       INTEGER NOT NULL,
    fecha               TEXT NOT NULL,
    ejecucion_id        INTEGER,
    tarea_id            INTEGER NOT NULL,
    m2                  REAL NOT NULL CHECK (m2 > 0),
    creditos            INTEGER NOT NULL CHECK (creditos >= 0),  -- queda fijo al empezar la limpieza
    marcado             INTEGER NOT NULL DEFAULT 0 CHECK (marcado IN (0, 1)),
    marcado_por         INTEGER,
    desmarcado_por_auditor  INTEGER NOT NULL DEFAULT 0 CHECK (desmarcado_por_auditor IN (0, 1)),
    agregado_por        INTEGER,
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (habitacion_id) REFERENCES habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (ejecucion_id) REFERENCES ejecuciones_checklist(id) ON DELETE SET NULL,
    FOREIGN KEY (tarea_id) REFERENCES tareas_catalogo(id) ON DELETE RESTRICT,
    FOREIGN KEY (marcado_por) REFERENCES usuarios(id) ON DELETE SET NULL,
    FOREIGN KEY (agregado_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_extras_areas_area_fecha ON extras_areas_comunes(habitacion_id, fecha);
CREATE INDEX idx_extras_areas_ejecucion ON extras_areas_comunes(ejecucion_id);

-- ============================================================================
-- LISTAS DE SELECCIÓN (v7.3, pedido de gerencia 10/10/2026: sin cuadros de texto, solo selección)
-- Ver docs/ajustes.md §2.3
-- ============================================================================

-- Opciones de las listas que se eligen en una acción (motivo de un rechazo, de saltar una pieza, de
-- reasignarla…). Se editan en Ajustes → Checklists y listas (permiso listas.editar). Nunca se borran: se
-- desactivan, para que el historial conserve la opción. El NO de Recepción usa su propia tabla
-- (motivos_revision_entrega, FK desde revisiones_entrega) y la pantalla la muestra como una lista más.
-- Va antes de auditorias: auditorias.motivo_id la referencia (en MariaDB la FK exige el orden).
-- v7.29: clasificación de tickets Lugar › Dónde › Qué pasó, por hotel. Vive en la lista 'ticket_tipo' como
-- un árbol: hotel_id = hotel de la opción (en TODOS los nodos del árbol de ese hotel; 0 = común: las otras
-- listas y «Clasificación anterior», que agrupa apagadas las opciones de antes de la v7.29); padre_id = 0 en
-- el nivel Lugar; pide = 'pieza' o 'area' solo en los dos lugares fijos («Pieza» y «Áreas comunes»), NULL
-- en el resto. Sin FK en hotel_id ni padre_id (el 0 no existe en ninguna tabla): la integridad la asegura
-- ListasOpcionesService, que no borra ni cambia de rama. No se editan a mano en phpMyAdmin.
CREATE TABLE listas_opciones (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    lista       TEXT NOT NULL CHECK (lista IN (
        'rechazo', 'saltar', 'reasignar', 'nota_recepcion', 'ticket_tipo', 'ticket_respuesta', 'sin_inspeccion', 'area_apoyo'
    )),
    nombre      TEXT NOT NULL,                                 -- 'Baño sucio' (2 a 60, lo valida el servicio; 40 en el árbol)
    activo      INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    orden       INTEGER NOT NULL DEFAULT 0,
    created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    hotel_id    INTEGER NOT NULL DEFAULT 0,                    -- v7.29: hotel de la opción (0 = común)
    padre_id    INTEGER NOT NULL DEFAULT 0,                    -- v7.29: 0 = nivel Lugar (o lista plana)
    pide        TEXT CHECK (pide IN ('pieza', 'area')),        -- v7.29: solo en los lugares fijos
    UNIQUE (lista, hotel_id, padre_id, nombre)                 -- v7.29: el nombre se repite en otro hotel o bajo otro padre
);
CREATE INDEX idx_listas_opciones_lista ON listas_opciones(lista, orden);

-- v7.16 «Cambio Tarea» (pedido de gerencia, 06/11/2026): horas que una persona de Aseo pasó en OTRA
-- área ese día (Recepción, Lavandería…), para descontarlas de sus horas en Aseo en el bono (v7.18).
-- La anota la supervisora SOLO el mismo día (lo exige CambioTareaService). Una fila por persona, día
-- y área. Las horas van en minutos enteros, de 30 en 30 (exacto en SQLite y MariaDB). Ver
-- docs/cambio-tarea.md.
CREATE TABLE horas_otras_areas (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id      INTEGER NOT NULL,                  -- persona de Aseo
    fecha           TEXT NOT NULL,                     -- 'YYYY-MM-DD' local (America/Santiago)
    area_id         INTEGER NOT NULL,                  -- opción de la lista 'area_apoyo' de listas_opciones
    minutos         INTEGER NOT NULL CHECK (minutos > 0 AND minutos <= 720 AND minutos % 30 = 0),
    registrado_por  INTEGER,                           -- quien la anotó o cambió por última vez
    created_at      TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at      TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    UNIQUE (usuario_id, fecha, area_id),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (area_id) REFERENCES listas_opciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (registrado_por) REFERENCES usuarios(id) ON DELETE SET NULL
);
CREATE INDEX idx_horas_otras_areas_fecha ON horas_otras_areas(fecha);

-- v7.17 «Horas extras» (pedido de gerencia, 06/11/2026; decisiones de Nicolás, 08/11/2026): el TOTAL de
-- horas extras del mes de una persona de Aseo. Lo carga administración en Reportes → Mensual, en una
-- cuadrícula del año; cada mes se puede escribir desde su día 1 hasta el 6 del mes siguiente (lo exige
-- HorasExtrasService). Sin fila = sin extras. Minutos enteros de 30 en 30, hasta 100 h. Ver
-- docs/horas-extras.md.
CREATE TABLE horas_extras (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id      INTEGER NOT NULL,                  -- persona de Aseo
    mes             TEXT NOT NULL,                     -- 'YYYY-MM'
    minutos         INTEGER NOT NULL CHECK (minutos > 0 AND minutos <= 6000 AND minutos % 30 = 0),
    registrado_por  INTEGER,                           -- quien la cargó o cambió por última vez
    created_at      TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at      TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    UNIQUE (usuario_id, mes),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (registrado_por) REFERENCES usuarios(id) ON DELETE SET NULL
);
CREATE INDEX idx_horas_extras_mes ON horas_extras(mes);

-- ============================================================================
-- BLOQUE 3 — AUDITORÍA
-- ============================================================================

-- Una auditoría por ejecución. INMUTABLE post-veredicto (no se permite re-auditar).
-- El endpoint POST /api/auditoria/{habitacion_id} responde 409 si ya existe.
CREATE TABLE auditorias (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    ejecucion_id        INTEGER NOT NULL UNIQUE,         -- inmutabilidad vía UNIQUE
    habitacion_id       INTEGER NOT NULL,
    auditor_id          INTEGER NOT NULL,
    veredicto           TEXT NOT NULL CHECK (veredicto IN (
        'aprobado', 'aprobado_con_observacion', 'aprobado_automatico', 'rechazado', 'sin_inspeccion'
    )),                                                   -- v7.11 'sin_inspeccion' = «No se pudo inspeccionar» (huésped en la pieza): la pieza queda como con 'aprobado_automatico'
    comentario          TEXT,                             -- desde v7.3 lo arma el sistema: nombre del motivo (rechazo, sin inspección) o «Observado: …» (observación)
    items_desmarcados_json  TEXT,                         -- JSON array de item_ids (para observación)
    motivo_id           INTEGER,                          -- v7.3: opción de la lista 'rechazo' (rechazados); v7.11: de 'sin_inspeccion'
    -- v7.28: toallas que la supervisora recuperó de la pieza al inspeccionarla (0 a 50). Opcional: NULL = sin dato.
    -- Solo en aprobado, aprobado con observación y rechazado de piezas de huésped (no en áreas, sin inspección ni
    -- el cierre automático). Se cruza con las que dejó Recepción en Reportes → Operaciones → Toallas.
    toallas_recuperadas INTEGER,
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (ejecucion_id) REFERENCES ejecuciones_checklist(id) ON DELETE RESTRICT,
    FOREIGN KEY (habitacion_id) REFERENCES habitaciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (auditor_id) REFERENCES usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (motivo_id) REFERENCES listas_opciones(id) ON DELETE RESTRICT
);

CREATE INDEX idx_auditorias_habitacion ON auditorias(habitacion_id);
CREATE INDEX idx_auditorias_auditor ON auditorias(auditor_id);
CREATE INDEX idx_auditorias_veredicto ON auditorias(veredicto);

-- ============================================================================
-- BLOQUE 4 — ALERTAS (predictivas operativas + técnicas)
-- ============================================================================

-- Alertas activas en el momento (una fila = una alerta viva)
-- Al resolverse (manual o automático) se borra la fila; queda registro en bitacora_alertas.
CREATE TABLE alertas_activas (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    tipo                TEXT NOT NULL CHECK (tipo IN (
        'cloudbeds_sync_failed',
        'trabajador_en_riesgo',
        'habitacion_rechazada',
        'fin_turno_pendientes',
        'trabajador_disponible',
        'ticket_nuevo',
        'habitacion_saltada',
        'inventario_cambios_pendientes',
        'aprobacion_deshecha',
        'habitacion_salio_bloqueo'
    )),
    prioridad           INTEGER NOT NULL CHECK (prioridad IN (0, 1, 2, 3)),
    titulo              TEXT NOT NULL,
    descripcion         TEXT NOT NULL,
    contexto_json       TEXT,                             -- datos específicos (habitacion_id, usuario_id, etc.)
    hotel_id            INTEGER,                          -- NULL = ambos / técnica
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (hotel_id) REFERENCES hoteles(id) ON DELETE CASCADE
);

CREATE INDEX idx_alertas_activas_tipo ON alertas_activas(tipo);
CREATE INDEX idx_alertas_activas_prioridad ON alertas_activas(prioridad);

-- Bitácora histórica: toda alerta que existió + las acciones tomadas sobre ella
CREATE TABLE bitacora_alertas (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    tipo                TEXT NOT NULL,
    prioridad           INTEGER NOT NULL,
    titulo              TEXT NOT NULL,
    descripcion         TEXT NOT NULL,
    contexto_json       TEXT,
    hotel_id            INTEGER,
    levantada_at        TEXT NOT NULL,
    resuelta_at         TEXT,
    resolucion          TEXT CHECK (resolucion IN ('auto', 'accion_usuario', 'descartada')),
    resuelta_por        INTEGER,
    accion_tomada       TEXT,                             -- descripción libre
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (hotel_id) REFERENCES hoteles(id) ON DELETE SET NULL,
    FOREIGN KEY (resuelta_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_bitacora_alertas_tipo ON bitacora_alertas(tipo);
CREATE INDEX idx_bitacora_alertas_levantada ON bitacora_alertas(levantada_at);

-- Configuración de umbrales (editable desde Ajustes por roles con alertas.configurar_umbrales)
CREATE TABLE alertas_config (
    clave        TEXT PRIMARY KEY,                         -- ej: 'margen_seguridad_minutos'
    valor        TEXT NOT NULL,                            -- siempre TEXT, parsear según contexto
    descripcion  TEXT,
    updated_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_by   INTEGER,
    FOREIGN KEY (updated_by) REFERENCES usuarios(id) ON DELETE SET NULL
);

-- Apariencia configurable de la UI (Ajustes → Colores): colores de tarjetas por
-- estado y por hotel. Key-value, mismo patrón que alertas_config. Sin fila = se
-- usa el default de UiConfigService::DEFAULTS.
CREATE TABLE ui_config (
    clave        TEXT PRIMARY KEY,                         -- ej: 'color_estado_sucia'
    valor        TEXT NOT NULL,                            -- hex '#rrggbb'
    updated_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_by   INTEGER,
    FOREIGN KEY (updated_by) REFERENCES usuarios(id) ON DELETE SET NULL
);

-- ============================================================================
-- BLOQUE 5 — CLOUDBEDS
-- ============================================================================

-- Histórico de sincronizaciones con Cloudbeds (cron 2x/día + manual)
CREATE TABLE cloudbeds_sync_historial (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    tipo            TEXT NOT NULL CHECK (tipo IN ('auto_cron', 'manual', 'escritura_estado')),
    hotel_id        INTEGER,                               -- NULL = sync global
    iniciada_at     TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    finalizada_at   TEXT,
    resultado       TEXT NOT NULL DEFAULT 'en_progreso' CHECK (resultado IN (
        'en_progreso', 'exito', 'error', 'parcial'
    )),
    habitaciones_sincronizadas  INTEGER NOT NULL DEFAULT 0,
    errores_count   INTEGER NOT NULL DEFAULT 0,
    payload_request TEXT,                                  -- JSON sanitizado (sin tokens)
    payload_response    TEXT,                              -- JSON sanitizado
    error_mensaje   TEXT,
    disparada_por   INTEGER,                               -- NULL = cron
    FOREIGN KEY (hotel_id) REFERENCES hoteles(id) ON DELETE SET NULL,
    FOREIGN KEY (disparada_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_cloudbeds_sync_iniciada ON cloudbeds_sync_historial(iniciada_at);
CREATE INDEX idx_cloudbeds_sync_resultado ON cloudbeds_sync_historial(resultado);

-- Configuración de Cloudbeds (credenciales NO van acá — van en .env)
-- Acá solo van settings editables desde Ajustes
CREATE TABLE cloudbeds_config (
    clave        TEXT PRIMARY KEY,                         -- ej: 'sync_cron_schedule', 'reintentos_max'
    valor        TEXT NOT NULL,
    descripcion  TEXT,
    updated_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_by   INTEGER,
    FOREIGN KEY (updated_by) REFERENCES usuarios(id) ON DELETE SET NULL
);

-- ============================================================================
-- BLOQUE 6 — TICKETS (mantenimiento)
-- ============================================================================

CREATE TABLE tickets (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    habitacion_id    INTEGER,                              -- opcional: ticket puede ser general
    hotel_id         INTEGER NOT NULL,
    titulo           TEXT NOT NULL,
    descripcion      TEXT NOT NULL,
    prioridad        TEXT NOT NULL DEFAULT 'normal' CHECK (prioridad IN ('baja', 'normal', 'alta', 'urgente')),
    estado           TEXT NOT NULL DEFAULT 'abierto' CHECK (estado IN (
        'abierto', 'en_progreso', 'resuelto', 'cerrado'
    )),
    levantado_por    INTEGER NOT NULL,
    asignado_a       INTEGER,
    asignado_at      TEXT,                                  -- cuándo se asignó (no cuándo se creó) — para tiempo de resolución en reportes
    idempotency_key  TEXT,                                  -- UUID del cliente: evita duplicar el ticket si un reintento por red repite el POST
    novedad_id       INTEGER,                                -- id devuelto por novedades al sincronizar la creación (NovedadesSyncService) — se reenvía al cerrar para vincular ambas novedades
    tipo_id          INTEGER,                                -- v7.29: último nivel elegido (Dónde o Qué pasó) de la lista del hotel. Los anteriores a la v7.29 cuelgan de «Clasificación anterior» (hotel_id 0); NULL en los de antes de la v7.4
    created_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    resuelto_at      TEXT,
    FOREIGN KEY (habitacion_id) REFERENCES habitaciones(id) ON DELETE SET NULL,
    FOREIGN KEY (hotel_id) REFERENCES hoteles(id) ON DELETE RESTRICT,
    FOREIGN KEY (levantado_por) REFERENCES usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (asignado_a) REFERENCES usuarios(id) ON DELETE SET NULL,
    FOREIGN KEY (tipo_id) REFERENCES listas_opciones(id) ON DELETE RESTRICT
);

CREATE INDEX idx_tickets_estado ON tickets(estado);
CREATE INDEX idx_tickets_hotel ON tickets(hotel_id);
CREATE INDEX idx_tickets_levantado_por ON tickets(levantado_por);
CREATE UNIQUE INDEX idx_tickets_idempotency_key ON tickets(idempotency_key);

-- Fotos adjuntas a un ticket (al crearlo y/o al cerrarlo). Los archivos físicos
-- viven en public/uploads/tickets/{AAAA}/{MM}/ — ruta guarda solo el relativo
-- a esa carpeta, nunca el nombre original del usuario (ver ImagenAdjuntoService).
CREATE TABLE tickets_adjuntos (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_id        INTEGER NOT NULL,
    ruta             TEXT NOT NULL,                          -- ej: "tickets/2026/08/ab12cd34.webp"
    nombre_original  TEXT,                                   -- solo para mostrar, nunca para resolver ruta física
    tamano_bytes     INTEGER NOT NULL,
    contexto         TEXT NOT NULL DEFAULT 'creacion' CHECK (contexto IN ('creacion', 'cierre')),
    subido_por       INTEGER NOT NULL,
    created_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (subido_por) REFERENCES usuarios(id) ON DELETE RESTRICT
);

CREATE INDEX idx_tickets_adjuntos_ticket ON tickets_adjuntos(ticket_id);

-- Historial de comentarios de un ticket (solo-append: sin edición ni borrado).
-- avisado=1 cuando al enviarlo se disparó una notificación a la Supervisora.
CREATE TABLE tickets_comentarios (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_id    INTEGER NOT NULL,
    usuario_id   INTEGER NOT NULL,
    comentario   TEXT NOT NULL,
    avisado      INTEGER NOT NULL DEFAULT 0,
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE RESTRICT
);

CREATE INDEX idx_tickets_comentarios_ticket ON tickets_comentarios(ticket_id);

-- Responsables asignados a un ticket (soporta múltiples asignados y asignación por grupo).
-- tickets.asignado_a sigue guardando el primero (compatibilidad); la lista completa vive acá.
CREATE TABLE tickets_asignados (
    ticket_id        INTEGER NOT NULL,
    usuario_id       INTEGER NOT NULL,
    asignado_por     INTEGER NOT NULL,
    created_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    PRIMARY KEY (ticket_id, usuario_id),
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (asignado_por) REFERENCES usuarios(id) ON DELETE RESTRICT
);

CREATE INDEX idx_tickets_asignados_usuario ON tickets_asignados(usuario_id);

-- ============================================================================
-- BLOQUE 7 — LOGS
-- ============================================================================

-- Eventos técnicos del sistema (INFO, WARNING, ERROR)
-- NO loguear tokens, API keys, passwords, headers Authorization
CREATE TABLE logs_eventos (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    nivel        TEXT NOT NULL CHECK (nivel IN ('INFO', 'WARNING', 'ERROR')),
    modulo       TEXT NOT NULL,                            -- 'cloudbeds', 'auth', 'copilot', etc.
    mensaje      TEXT NOT NULL,
    contexto_json    TEXT,
    usuario_id   INTEGER,                                  -- NULL si sistema
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_logs_eventos_nivel ON logs_eventos(nivel);
CREATE INDEX idx_logs_eventos_modulo ON logs_eventos(modulo);
CREATE INDEX idx_logs_eventos_created ON logs_eventos(created_at);

-- Auditoría de acciones de usuarios (quién hizo qué, cuándo)
-- Distinto de logs_eventos: acá solo acciones de negocio deliberadas
CREATE TABLE audit_log (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id       INTEGER,                              -- NULL solo si sistema / cron
    accion           TEXT NOT NULL,                        -- ej: 'auditoria.aprobar', 'usuario.crear'
    entidad          TEXT,                                 -- ej: 'habitacion', 'usuario'
    entidad_id       INTEGER,
    detalles_json    TEXT,
    origen           TEXT NOT NULL DEFAULT 'ui' CHECK (origen IN ('ui', 'copilot', 'api', 'cron', 'script')),
    ip               TEXT,
    created_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
);

CREATE INDEX idx_audit_log_usuario ON audit_log(usuario_id);
CREATE INDEX idx_audit_log_accion ON audit_log(accion);
CREATE INDEX idx_audit_log_entidad ON audit_log(entidad, entidad_id);
CREATE INDEX idx_audit_log_created ON audit_log(created_at);

-- ============================================================================
-- BLOQUE 8 — COPILOT IA
-- ============================================================================

-- Una conversación = una sesión de chat con el copilot
CREATE TABLE copilot_conversaciones (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id   INTEGER NOT NULL,
    titulo       TEXT,                                     -- generado automáticamente del primer mensaje
    created_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at   TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
);

CREATE INDEX idx_copilot_conversaciones_usuario ON copilot_conversaciones(usuario_id);

-- Mensajes de una conversación (user + assistant + tool_use + tool_result)
CREATE TABLE copilot_mensajes (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    conversacion_id     INTEGER NOT NULL,
    rol                 TEXT NOT NULL CHECK (rol IN ('user', 'assistant', 'tool')),
    contenido           TEXT NOT NULL,
    tool_name           TEXT,                              -- si rol='tool' o assistant con tool_use
    tool_payload_json   TEXT,
    tokens_input        INTEGER,
    tokens_output       INTEGER,
    created_at          TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (conversacion_id) REFERENCES copilot_conversaciones(id) ON DELETE CASCADE
);

CREATE INDEX idx_copilot_mensajes_conversacion ON copilot_mensajes(conversacion_id);

-- ============================================================================
-- Bloque 9: Notificaciones internas
-- ============================================================================

-- Aviso de disponibilidad del trabajador (1 por día máximo)
CREATE TABLE notificaciones_disponibilidad (
    id                  INTEGER PRIMARY KEY AUTOINCREMENT,
    trabajador_id       INTEGER NOT NULL,
    fecha               TEXT    NOT NULL, -- YYYY-MM-DD
    created_at          TEXT    NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (trabajador_id) REFERENCES usuarios(id),
    UNIQUE (trabajador_id, fecha)
);

-- Suscripciones push (Web Push API — una por usuario por dispositivo)
CREATE TABLE push_subscriptions (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id  INTEGER NOT NULL,
    endpoint    TEXT    NOT NULL,
    p256dh      TEXT    NOT NULL, -- clave pública del cliente
    auth        TEXT    NOT NULL, -- secret de autenticación
    created_at  TEXT    NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE,
    UNIQUE (usuario_id, endpoint)
);
CREATE INDEX idx_push_subscriptions_usuario ON push_subscriptions(usuario_id);

-- Bandeja de notificaciones por usuario (inbox persistente)
CREATE TABLE IF NOT EXISTS notificaciones (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    usuario_id  INTEGER NOT NULL,
    tipo        TEXT    NOT NULL DEFAULT 'general', -- asignacion|rechazo|riesgo|disponible|auditoria|general
    titulo      TEXT    NOT NULL,
    cuerpo      TEXT    NOT NULL,
    url         TEXT    NOT NULL DEFAULT '/home',
    leida       INTEGER NOT NULL DEFAULT 0,         -- 0 = no leída, 1 = leída
    oculta      INTEGER NOT NULL DEFAULT 0,         -- 0 = visible, 1 = eliminada por el usuario (soft-delete)
    created_at  TEXT    NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%SZ', 'now')),
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_notificaciones_usuario ON notificaciones(usuario_id, leida);
CREATE INDEX IF NOT EXISTS idx_notificaciones_created ON notificaciones(created_at);

-- ============================================================================
-- Bloque 10: Inspección pre-entrega (Recepción, pedido de gerencia 04/10/2026; en código «revision_entrega»)
-- Ver docs/revision-entrega.md
-- ============================================================================

-- Catálogo de motivos de un NO (Ajustes → Inspección pre-entrega). Nunca se borra: se desactiva
-- (FK RESTRICT desde revisiones_entrega, para que el historial conserve el motivo).
CREATE TABLE motivos_revision_entrega (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    nombre      TEXT NOT NULL UNIQUE,                          -- 'Baño sucio' (máx. 60, lo valida el servicio)
    activo      INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    orden       INTEGER NOT NULL DEFAULT 0,                    -- v7.3: se ordena en Ajustes → Checklists y listas
    created_at  TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))
);

-- Inspección pre-entrega («visión cliente»): una fila por cada SÍ/NO que registra Recepción antes de
-- entregar la pieza. Solo-append. Nunca escribe auditorias. Un NO devuelve la pieza a 'sucia' solo si el
-- interruptor de Ajustes está prendido (alertas_config 'revision_entrega_no_ensucia') y la pieza estaba
-- aprobada: eso queda en paso_a_sucia. estado_pieza / ejecucion_id / auditoria_id son una FOTO del
-- momento para el KPI de calidad de las supervisoras (qué limpieza y qué inspección se estaba evaluando):
-- después ese vínculo no se puede reconstruir con certeza.
CREATE TABLE revisiones_entrega (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    habitacion_id    INTEGER NOT NULL,
    usuario_id       INTEGER NOT NULL,                         -- recepcionista que revisó
    resultado        TEXT NOT NULL CHECK (resultado IN ('si', 'no')),
    motivo_id        INTEGER,                                  -- obligatorio si resultado = 'no' (lo exige el servicio)
    comentario       TEXT,                                     -- observaciones, opcional, máx. 300 (servicio)
    foto_ruta        TEXT,                                     -- 'revision-entrega/2026/10/ab12cd34ef567890.webp' o NULL
    paso_a_sucia     INTEGER NOT NULL DEFAULT 0 CHECK (paso_a_sucia IN (0, 1)),
    estado_pieza     TEXT NOT NULL,                            -- habitaciones.estado al momento de revisar
    ejecucion_id     INTEGER,                                  -- última limpieza de la pieza a ese momento
    auditoria_id     INTEGER,                                  -- inspección de esa limpieza (quién la aprobó), si hubo
    idempotency_key  TEXT,                                     -- UUID del cliente: un reintento por red no duplica fila ni aviso
    toallas          INTEGER,                                  -- v7.28: toallas que Recepción dejó en la pieza (0 a 50). Obligatorio en el SÍ (lo exige el controlador), NULL en el NO y en los SÍ de antes
    -- Re-limpieza por este NO (botón «Re-limpiar» de la supervisora o el interruptor prendido). La limpieza
    -- que la rehace queda fuera de los KPIs de aseo y de inspección (decisión de Nicolás, 05/10/2026).
    relimpieza_asignacion_id INTEGER,                          -- asignación que creó «Re-limpiar» (NULL con el interruptor solo)
    relimpieza_pedida_por    INTEGER,                          -- supervisora que tocó «Re-limpiar»
    relimpieza_pedida_at     TEXT,                             -- cuándo la pidió (ISO UTC)
    relimpieza_ejecucion_id  INTEGER,                          -- la limpieza que la rehizo (se vincula al empezarla)
    created_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (habitacion_id) REFERENCES habitaciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (motivo_id) REFERENCES motivos_revision_entrega(id) ON DELETE RESTRICT,
    FOREIGN KEY (ejecucion_id) REFERENCES ejecuciones_checklist(id) ON DELETE SET NULL,
    FOREIGN KEY (auditoria_id) REFERENCES auditorias(id) ON DELETE SET NULL,
    FOREIGN KEY (relimpieza_asignacion_id) REFERENCES asignaciones(id) ON DELETE SET NULL,
    FOREIGN KEY (relimpieza_pedida_por) REFERENCES usuarios(id) ON DELETE SET NULL,
    FOREIGN KEY (relimpieza_ejecucion_id) REFERENCES ejecuciones_checklist(id) ON DELETE SET NULL
);
CREATE INDEX idx_revisiones_entrega_hab_fecha ON revisiones_entrega(habitacion_id, created_at);
CREATE INDEX idx_revisiones_entrega_created ON revisiones_entrega(created_at);
CREATE INDEX idx_revisiones_entrega_auditoria ON revisiones_entrega(auditoria_id);
CREATE INDEX idx_revisiones_entrega_relimpieza ON revisiones_entrega(relimpieza_ejecucion_id);
CREATE INDEX idx_revisiones_entrega_relimp_asig ON revisiones_entrega(relimpieza_asignacion_id);
CREATE UNIQUE INDEX idx_revisiones_entrega_idem ON revisiones_entrega(idempotency_key);

-- v7.28: toallas adicionales que Recepción entrega para una pieza (menú ⋮ de la tarjeta, «Toallas adicionales»).
-- Se suman a las de la pre-entrega en Reportes → Operaciones → Toallas. Ver ToallasService.
CREATE TABLE toallas_adicionales (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    habitacion_id    INTEGER NOT NULL,
    cantidad         INTEGER NOT NULL CHECK (cantidad BETWEEN 1 AND 50),
    usuario_id       INTEGER,                                  -- recepcionista que las entregó
    idempotency_key  TEXT,                                     -- UUID del cliente: un reintento por red no duplica la fila
    created_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (habitacion_id) REFERENCES habitaciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE SET NULL
);
CREATE INDEX idx_toallas_adicionales_created ON toallas_adicionales(created_at);
CREATE INDEX idx_toallas_adicionales_hab ON toallas_adicionales(habitacion_id, created_at);
CREATE UNIQUE INDEX idx_toallas_adicionales_idem ON toallas_adicionales(idempotency_key);

-- v7.28: opciones «Cada N días» para elegir por pieza (Ajustes → Checklists y listas → Sábanas). Parte con 5 y 7.
-- No se borran: desactivar solo la saca del selector y las piezas que ya la tienen la usan hasta su fecha.
CREATE TABLE sabanas_opciones (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    cada_n_dias      INTEGER NOT NULL UNIQUE CHECK (cada_n_dias BETWEEN 1 AND 30),
    activo           INTEGER NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    creado_por       INTEGER,
    created_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    updated_at       TEXT NOT NULL DEFAULT (strftime('%Y-%m-%dT%H:%M:%fZ', 'now')),
    FOREIGN KEY (creado_por) REFERENCES usuarios(id) ON DELETE SET NULL
);

-- ============================================================================
-- FIN DEL SCHEMA
-- Total de tablas: 41
--   Bloque 1 (RBAC/Auth):  8  (permisos, roles, rol_permisos, usuarios, usuarios_roles, sesiones, contrasenas_temporales, intentos_login)
--   Bloque 2 (Operación):  10 (hoteles, tipos_habitacion, habitaciones, turnos, usuarios_turnos,
--                              asignaciones, checklists_template, items_checklist,
--                              ejecuciones_checklist, ejecuciones_items)
--   Bloque 3 (Auditoría):  1  (auditorias)
--   Bloque 4 (Alertas):    3  (alertas_activas, bitacora_alertas, alertas_config)
--   Bloque 5 (Cloudbeds):  2  (cloudbeds_sync_historial, cloudbeds_config)
--   Bloque 6 (Tickets):    1  (tickets)
--   Bloque 7 (Logs):       2  (logs_eventos, audit_log)
--   Bloque 8 (Copilot):    2  (copilot_conversaciones, copilot_mensajes)
--   Bloque 9 (Notif.):     3  (notificaciones_disponibilidad, push_subscriptions, notificaciones)
--   Bloque 10 (Rev. entrega): 2 (motivos_revision_entrega, revisiones_entrega)
--   TOTAL: 32 tablas (el conteo por bloque venía desfasado de las tablas reales; se suman solo las nuevas)
-- ============================================================================
