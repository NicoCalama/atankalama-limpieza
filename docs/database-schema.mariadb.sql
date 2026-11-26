-- ============================================================================
-- Atankalama Limpieza — Schema MariaDB (despliegue cPanel, BD compartida)
-- Traducción de docs/database-schema.sql (SQLite) al dialecto MariaDB 10.11.
--
-- Convenciones de la migración:
--   - Token de prefijo `#__` en CADA nombre de tabla (CREATE/REFERENCES/INDEX).
--     Database::applyPrefix() lo reemplaza por DB_PREFIX (= 'limpieza_' en prod),
--     así estas tablas conviven con las `maisterchef_*` en cat6852_australia.
--   - id: INT AUTO_INCREMENT PRIMARY KEY ; columnas FK de id: INT.
--   - Booleans: TINYINT 0/1 (se conservan los CHECK; MariaDB 10.2+ los aplica).
--   - Fechas/horas: VARCHAR(30) en ISO-8601 (igual que SQLite, NO DATETIME) para
--     no cambiar el formato que usa la app. El valor lo provee la app vía
--     Database::now(); el DEFAULT de abajo es respaldo si un INSERT lo omite.
--   - Motor InnoDB + utf8mb4 (FK reales, igual que Maisterchef).
--
-- IMPORTANTE (validar contra un MariaDB real antes del deploy):
--   El DEFAULT de timestamps usa una expresión [DEFAULT (CONCAT(REPLACE(
--   UTC_TIMESTAMP(3),' ','T'),'Z')))] soportada en MariaDB 10.2.1+. Si el hosting
--   la rechazara, reemplazar por `NOT NULL` sin default (la app ya setea now()).
--
-- El schema NO crea CREATE DATABASE: la base cat6852_australia ya existe y es
-- compartida. init-db.php aplica este archivo statement por statement.
-- ============================================================================

-- ============================================================================
-- BLOQUE 1 — RBAC / AUTH
-- ============================================================================

CREATE TABLE #__permisos (
    codigo       VARCHAR(100) PRIMARY KEY,
    descripcion  TEXT NOT NULL,
    categoria    VARCHAR(100) NOT NULL,
    scope        VARCHAR(20) NOT NULL CHECK (scope IN ('global', 'propio')),
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE #__roles (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    nombre       VARCHAR(100) NOT NULL UNIQUE,
    descripcion  TEXT,
    es_sistema   TINYINT NOT NULL DEFAULT 0 CHECK (es_sistema IN (0, 1)),
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE #__rol_permisos (
    rol_id           INT NOT NULL,
    permiso_codigo   VARCHAR(100) NOT NULL,
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    PRIMARY KEY (rol_id, permiso_codigo),
    FOREIGN KEY (rol_id) REFERENCES #__roles(id) ON DELETE CASCADE,
    FOREIGN KEY (permiso_codigo) REFERENCES #__permisos(codigo) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE #__usuarios (
    id                    INT AUTO_INCREMENT PRIMARY KEY,
    rut                   VARCHAR(20) NOT NULL UNIQUE,
    nombre                VARCHAR(150) NOT NULL,
    email                 VARCHAR(190),
    password_hash         VARCHAR(255) NOT NULL,
    requiere_cambio_pwd   TINYINT NOT NULL DEFAULT 1 CHECK (requiere_cambio_pwd IN (0, 1)),
    activo                TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    hotel_default         VARCHAR(10) CHECK (hotel_default IN ('1_sur', 'inn', 'ambos')),
    jornada               VARCHAR(10) CHECK (jornada IN ('completa', 'parcial')),
    tema_preferido        VARCHAR(10) NOT NULL DEFAULT 'auto' CHECK (tema_preferido IN ('auto', 'claro', 'oscuro')),
    created_at            VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at            VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    last_login_at         VARCHAR(30)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_usuarios_rut ON #__usuarios(rut);
CREATE INDEX idx_usuarios_activo ON #__usuarios(activo);

CREATE TABLE #__usuarios_roles (
    usuario_id   INT NOT NULL,
    rol_id       INT NOT NULL,
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    PRIMARY KEY (usuario_id, rol_id),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (rol_id) REFERENCES #__roles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v7.22 (reunión del 08/11/2026): supervisores de cada persona, uno o varios, desde su ficha en
-- Usuarios. Al asignarle un ticket, el aviso llega también a ellos. Ver docs/tickets.md §6.2.
CREATE TABLE #__usuarios_supervisores (
    usuario_id      INT NOT NULL,
    supervisor_id   INT NOT NULL,
    created_at      VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    PRIMARY KEY (usuario_id, supervisor_id),               -- nadie es su propio supervisor: lo valida SupervisoresService
    KEY idx_usuarios_supervisores_supervisor (supervisor_id),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (supervisor_id) REFERENCES #__usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE #__sesiones (
    token               VARCHAR(128) PRIMARY KEY,
    usuario_id          INT NOT NULL,
    ip                  VARCHAR(45),
    user_agent          TEXT,
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    expires_at          VARCHAR(30) NOT NULL,
    -- Modo espía (solo lectura): admin viendo la app como otro usuario. NULL = sesión normal.
    espia_objetivo_id   INT NULL,
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (espia_objetivo_id) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_sesiones_usuario ON #__sesiones(usuario_id);
CREATE INDEX idx_sesiones_expires ON #__sesiones(expires_at);

CREATE TABLE #__contrasenas_temporales (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id       INT NOT NULL,
    generada_por     INT,
    motivo           VARCHAR(20) NOT NULL CHECK (motivo IN ('creacion', 'reset_admin', 'olvido')),
    usada            TINYINT NOT NULL DEFAULT 0 CHECK (usada IN (0, 1)),
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    usada_at         VARCHAR(30),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (generada_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_contrasenas_usuario ON #__contrasenas_temporales(usuario_id);

CREATE TABLE #__intentos_login (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    clave        VARCHAR(80) NOT NULL,
    creado_at    VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_intentos_login_clave_creado ON #__intentos_login(clave, creado_at);

-- ============================================================================
-- BLOQUE 2 — OPERACIÓN
-- ============================================================================

CREATE TABLE #__hoteles (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    codigo       VARCHAR(50) NOT NULL UNIQUE,
    nombre       VARCHAR(150) NOT NULL,
    cloudbeds_property_id  VARCHAR(100),
    activo       TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    sabanas_cada_n_dias  INT NOT NULL DEFAULT 4,  -- cada cuántas noches avisar cambio de sábanas en stayover. Ver docs/ocupacion-y-sabanas.md
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE #__tipos_habitacion (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    nombre       VARCHAR(100) NOT NULL UNIQUE,
    descripcion  TEXT,
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Edificios y mapeo de pisos (Ajustes → Edificios). Faltaba en este schema aunque sí
-- estaba en el de SQLite y en producción: se repuso el 22/09/2026 al agregar el
-- verificador de esquema, que compara la base viva contra ESTE archivo.
CREATE TABLE #__edificios (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    hotel_id       INT NOT NULL,
    nombre         VARCHAR(150) NOT NULL,
    pisos          INT DEFAULT 1,
    estado         VARCHAR(20) NOT NULL DEFAULT 'operativo',
    orden          INT NOT NULL DEFAULT 0,
    created_at     VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (hotel_id) REFERENCES #__hoteles(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE #__habitaciones (
    id                      INT AUTO_INCREMENT PRIMARY KEY,
    hotel_id                INT NOT NULL,
    numero                  VARCHAR(20) NOT NULL,
    tipo_habitacion_id      INT NOT NULL,
    edificio_id             INT,                                  -- ID referencial de edificio (existente en BD)
    edificio                VARCHAR(150),                         -- nombre del edificio (opcional)
    piso                    INT,                                  -- número de piso (opcional)
    cloudbeds_room_id       VARCHAR(100),
    cloudbeds_room_name     VARCHAR(150),                          -- espejo crudo del roomName de Cloudbeds
    estado                  VARCHAR(40) NOT NULL DEFAULT 'sucia' CHECK (estado IN (
        'sucia', 'en_progreso', 'completada_pendiente_auditoria',
        'aprobada', 'aprobada_con_observacion', 'aprobada_automatica', 'rechazada'
    )),
    activa                  TINYINT NOT NULL DEFAULT 1 CHECK (activa IN (0, 1)),
    es_espacio_comun        TINYINT NOT NULL DEFAULT 0 CHECK (es_espacio_comun IN (0, 1)),  -- 1 = área común (piscina, pasillo…); sin Cloudbeds ni auditoría. Ver docs/areas-comunes.md
    area_beta               TINYINT NOT NULL DEFAULT 0 CHECK (area_beta IN (0, 1)),  -- v7.27: 1 = área común armada desde el catálogo de tareas. Ver schema SQLite
    es_prueba               TINYINT NOT NULL DEFAULT 0 CHECK (es_prueba IN (0, 1)),  -- 1 = habitación de prueba (v7.5): sin Cloudbeds, fuera de KPIs y avisos, solo la ve habitaciones.ver_prueba. Ver docs/habitacion-prueba.md
    minimo_terminar_min     INT NULL,                             -- v7.6, solo áreas comunes: minutos mínimos para poder terminar (0 = sin mínimo); NULL = el general de 3 min. Ver docs/areas-comunes.md
    -- Ocupación sincronizada desde Cloudbeds (getHousekeepingStatus). Es contexto: NO cambia 'estado'. Ver docs/ocupacion-y-sabanas.md
    cb_frontdesk_status     VARCHAR(20) CHECK (cb_frontdesk_status IN ('check-in', 'check-out', 'stayover', 'turnover', 'unused')),
    cb_ocupada              TINYINT CHECK (cb_ocupada IN (0, 1)),
    cb_arrival_date         VARCHAR(10),                          -- entrada del huésped actual (YYYY-MM-DD)
    cb_departure_date       VARCHAR(10),                          -- salida prevista (YYYY-MM-DD)
    cb_ocupacion_sync_at    VARCHAR(30),                          -- cuándo se refrescó la ocupación
    cb_huesped              VARCHAR(150),                         -- guestName de getReservationAssignments (texto libre; puede incluir empresa)
    cb_huespedes            INT,                                  -- adultos+niños en la pieza hoy (si ya salieron, los que salieron hoy). getReservations
    cb_huespedes_llegan     INT,                                  -- adultos+niños que llegan hoy y aún no hacen check-in. getReservations
    cb_bloqueo_tipo         VARCHAR(20) NULL CHECK (cb_bloqueo_tipo IN ('mantencion', 'cerrada', 'bloqueada')),  -- v7.8, bloqueo en Cloudbeds (ver schema SQLite)
    cb_bloqueo_motivo       VARCHAR(255) NULL,
    cb_bloqueo_desde        VARCHAR(10) NULL,
    cb_bloqueo_hasta        VARCHAR(10) NULL,
    limpieza_completa_pendiente TINYINT NOT NULL DEFAULT 0 CHECK (limpieza_completa_pendiente IN (0, 1)),  -- v7.8: salió de un bloqueo, próxima limpieza completa
    -- Nochero: pieza con huésped de turno día Y turno noche (hotel minero), necesita aseo dos
    -- veces al día. Mientras es_nochero=1 y nochero_hasta (YYYY-MM-DD) no venció, el cron de
    -- la hora de la tarde (Ajustes, 16:00 por defecto) la vuelve a 'sucia' si ya quedó aprobada.
    es_nochero              TINYINT NOT NULL DEFAULT 0 CHECK (es_nochero IN (0, 1)),
    nochero_hasta           VARCHAR(10),                          -- último día vigente (YYYY-MM-DD)
    nochero_ultima_reversion VARCHAR(10),                         -- último día (YYYY-MM-DD) en que el cron ya la revirtió a sucia; evita revertirla más de una vez por día si el trabajador la vuelve a aprobar
    -- v7.23 (reunión del 08/11/2026): la chapa. Sin marca (es_nochero=0) es «Día». Con marca, 'dia_noche' (dos aseos:
    -- el barrido de la hora de la tarde la vuelve a sucia, como siempre) o 'noche' (un aseo en la tarde: no entra al
    -- barrido). Las marcas de antes de la v7.23 quedan 'dia_noche'. Solo cuenta mientras es_nochero=1.
    nochero_modo            VARCHAR(10) NOT NULL DEFAULT 'dia_noche' CHECK (nochero_modo IN ('noche', 'dia_noche')),
    -- Nota de Recepción para la mucama: instrucción puntual para la próxima limpieza (ej.
    -- "cliente pidió cama extra"). Una nota activa por habitación (no historial); se limpia
    -- sola al completar la ejecución. Ver ChecklistService::completar().
    nota_recepcion          TEXT,
    nota_recepcion_autor_id INT,
    nota_recepcion_at       VARCHAR(30),
    desocupada_at           VARCHAR(30),                          -- v7.28: «Pieza desocupada» (ver schema SQLite)
    desocupada_por          INT,
    sabanas_opcion_id       INT,                                  -- v7.28: sábanas por pieza (ver schema SQLite)
    sabanas_opcion_hasta    VARCHAR(10),
    sabanas_manual_pendiente TINYINT NOT NULL DEFAULT 0 CHECK (sabanas_manual_pendiente IN (0, 1)),
    sabanas_manual_el       VARCHAR(10),
    -- Posición manual de la bandeja de auditoría (drag&drop de la supervisora); NULL = sin orden manual.
    auditoria_orden         INT,
    created_at              VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at              VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE (hotel_id, numero),
    FOREIGN KEY (hotel_id) REFERENCES #__hoteles(id) ON DELETE RESTRICT,
    FOREIGN KEY (tipo_habitacion_id) REFERENCES #__tipos_habitacion(id) ON DELETE RESTRICT,
    FOREIGN KEY (nota_recepcion_autor_id) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_habitaciones_estado ON #__habitaciones(estado);
CREATE INDEX idx_habitaciones_hotel ON #__habitaciones(hotel_id);
CREATE INDEX idx_habitaciones_nochero ON #__habitaciones(es_nochero);
CREATE INDEX idx_habitaciones_auditoria_orden ON #__habitaciones(auditoria_orden);

CREATE TABLE #__turnos (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    nombre       VARCHAR(50) NOT NULL UNIQUE,
    hora_inicio  VARCHAR(5) NOT NULL,
    hora_fin     VARCHAR(5) NOT NULL,
    activo       TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE #__usuarios_turnos (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id   INT NOT NULL,
    turno_id     INT NOT NULL,
    fecha        VARCHAR(10) NOT NULL,
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE (usuario_id, fecha),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (turno_id) REFERENCES #__turnos(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_usuarios_turnos_fecha ON #__usuarios_turnos(fecha);

-- Días festivos: solo informativo, se muestran resaltados en el calendario de turnos.
CREATE TABLE #__festivos (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    fecha        VARCHAR(10) NOT NULL UNIQUE,
    nombre       VARCHAR(100) NOT NULL,
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_festivos_fecha ON #__festivos(fecha);

CREATE TABLE #__asignaciones (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    habitacion_id   INT NOT NULL,
    usuario_id      INT NOT NULL,
    asignado_por    INT,
    orden_cola      INT NOT NULL DEFAULT 0,
    fecha           VARCHAR(10) NOT NULL,
    franja          VARCHAR(10) CHECK (franja IN ('mañana', 'tarde', 'noche')),  -- ventana de la limpieza (día/noche); NULL = sin etiqueta. Ver docs/limpiezas-multiples-dia.md
    activa          TINYINT NOT NULL DEFAULT 1 CHECK (activa IN (0, 1)),
    created_at      VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (habitacion_id) REFERENCES #__habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (asignado_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_asignaciones_usuario_fecha ON #__asignaciones(usuario_id, fecha);
CREATE INDEX idx_asignaciones_habitacion ON #__asignaciones(habitacion_id);
CREATE INDEX idx_asignaciones_activa ON #__asignaciones(activa);

CREATE TABLE #__checklists_template (
    id                    INT AUTO_INCREMENT PRIMARY KEY,
    tipo_habitacion_id    INT NOT NULL,
    habitacion_id         INT,                                 -- si != NULL, template propio de un espacio (área común); las piezas de huésped lo dejan NULL y se resuelven por tipo. Ver docs/areas-comunes.md
    hotel_id              INT,                                 -- NULL = checklist compartido del tipo (ambos hoteles); si != NULL, override del tipo para ESE hotel. Solo se consulta si tipos_checklist_por_hotel está activo. Ver docs/checklist.md
    nombre                VARCHAR(150) NOT NULL,
    version               INT NOT NULL DEFAULT 1,              -- versión dentro de la raíz; editar un checklist crea la v(N+1) (copy-on-write). Ver plan.md §8.6
    raiz_id               INT,                                 -- agrupa todas las versiones de un mismo checklist; en la v1 es igual al propio id
    creado_por            INT,                                 -- quién creó esta versión
    activo                TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),  -- solo UNA versión activa por raíz: la vigente
    created_at            VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at            VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (tipo_habitacion_id) REFERENCES #__tipos_habitacion(id) ON DELETE RESTRICT,
    FOREIGN KEY (habitacion_id) REFERENCES #__habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (hotel_id) REFERENCES #__hoteles(id) ON DELETE CASCADE,
    FOREIGN KEY (creado_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_checklists_template_habitacion ON #__checklists_template(habitacion_id);
CREATE INDEX idx_checklists_template_tipo_hotel ON #__checklists_template(tipo_habitacion_id, hotel_id);
-- UNIQUE, no un índice suelto: garantiza que dos guardados simultáneos del mismo checklist no
-- puedan insertar la misma version (el segundo falla y su transacción se deshace).
CREATE UNIQUE INDEX idx_checklists_template_raiz_version ON #__checklists_template(raiz_id, version);

CREATE TABLE #__items_checklist (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    template_id         INT NOT NULL,
    orden               INT NOT NULL,
    descripcion         TEXT NOT NULL,
    obligatorio         TINYINT NOT NULL DEFAULT 1 CHECK (obligatorio IN (0, 1)),
    creditos            INT NOT NULL DEFAULT 1 CHECK (creditos >= 0),  -- peso de créditos del ítem; solo cuenta para créditos si obligatorio=1. Ver docs/creditos-rework.md
    es_cambio_sabanas   TINYINT NOT NULL DEFAULT 0 CHECK (es_cambio_sabanas IN (0, 1)),  -- 1 = ítem de sábanas: se muestra y se exige solo en las limpiezas que llevan cambio de sábanas (ejecuciones_checklist.con_cambio_sabanas, v7.7). Ver docs/ocupacion-y-sabanas.md
    activo              TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (template_id) REFERENCES #__checklists_template(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_items_checklist_template ON #__items_checklist(template_id);

CREATE TABLE #__ejecuciones_checklist (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    habitacion_id       INT NOT NULL,
    asignacion_id       INT NOT NULL,
    usuario_id          INT NOT NULL,
    template_id         INT NOT NULL,
    estado              VARCHAR(20) NOT NULL DEFAULT 'en_progreso' CHECK (estado IN (
        'en_progreso', 'completada', 'auditada'
    )),
    timestamp_inicio    VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    timestamp_fin       VARCHAR(30),
    auditoria_iniciada_at VARCHAR(30),                   -- apertura de la pieza en inspección; KPI tiempo por auditación (ver schema SQLite)
    cerrada_por_sistema TINYINT NOT NULL DEFAULT 0 CHECK (cerrada_por_sistema IN (0, 1)),  -- la cerró el cierre de la noche sin que nadie apretara «terminar» (v6.19): sin créditos (ver schema SQLite)
    con_cambio_sabanas  TINYINT NOT NULL DEFAULT 1 CHECK (con_cambio_sabanas IN (0, 1)),  -- v7.7: 0 = esta limpieza no lleva cambio de sábanas, sus ítems es_cambio_sabanas no aplican (ver schema SQLite)
    premarcada          TINYINT NOT NULL DEFAULT 0 CHECK (premarcada IN (0, 1)),  -- v7.24: 1 = llegó con el checklist ya marcado (pieza Noche o Día/Noche, empezada desde la hora de la tarde). Ver schema SQLite
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (habitacion_id) REFERENCES #__habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (asignacion_id) REFERENCES #__asignaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (template_id) REFERENCES #__checklists_template(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_ejecuciones_habitacion ON #__ejecuciones_checklist(habitacion_id);
CREATE INDEX idx_ejecuciones_usuario ON #__ejecuciones_checklist(usuario_id);
CREATE INDEX idx_ejecuciones_estado ON #__ejecuciones_checklist(estado);

CREATE TABLE #__ejecuciones_items (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    ejecucion_id        INT NOT NULL,
    item_id             INT NOT NULL,
    marcado             TINYINT NOT NULL DEFAULT 0 CHECK (marcado IN (0, 1)),
    desmarcado_por_auditor  TINYINT NOT NULL DEFAULT 0 CHECK (desmarcado_por_auditor IN (0, 1)),
    marcado_por         INT NULL,   -- quién marcó el ítem: reparte créditos en re-limpieza (ver docs/creditos-rework.md)
    updated_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE (ejecucion_id, item_id),
    FOREIGN KEY (ejecucion_id) REFERENCES #__ejecuciones_checklist(id) ON DELETE CASCADE,
    FOREIGN KEY (item_id) REFERENCES #__items_checklist(id) ON DELETE RESTRICT,
    FOREIGN KEY (marcado_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_ejecuciones_items_ejecucion ON #__ejecuciones_items(ejecucion_id);

-- Áreas comunes beta (v7.27). Ver el schema SQLite y docs/areas-comunes.md §9
CREATE TABLE #__tareas_catalogo (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    nombre              VARCHAR(60) NOT NULL,
    nombre_busqueda     VARCHAR(60) NOT NULL UNIQUE,
    creditos_m2         DECIMAL(7,3) NOT NULL CHECK (creditos_m2 > 0),
    activa              TINYINT NOT NULL DEFAULT 1 CHECK (activa IN (0, 1)),
    creado_por          INT NULL,
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (creado_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE #__espacio_tareas (
    habitacion_id       INT NOT NULL,
    tarea_id            INT NOT NULL,
    m2                  DECIMAL(8,1) NOT NULL CHECK (m2 > 0),
    tipo                VARCHAR(5) NOT NULL DEFAULT 'base' CHECK (tipo IN ('base', 'extra')),
    orden               INT NOT NULL DEFAULT 0,
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    PRIMARY KEY (habitacion_id, tarea_id),
    KEY idx_espacio_tareas_tarea (tarea_id),
    FOREIGN KEY (habitacion_id) REFERENCES #__habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (tarea_id) REFERENCES #__tareas_catalogo(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE #__extras_areas_comunes (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    habitacion_id       INT NOT NULL,
    fecha               VARCHAR(10) NOT NULL,
    ejecucion_id        INT NULL,
    tarea_id            INT NOT NULL,
    m2                  DECIMAL(8,1) NOT NULL CHECK (m2 > 0),
    creditos            INT NOT NULL CHECK (creditos >= 0),
    marcado             TINYINT NOT NULL DEFAULT 0 CHECK (marcado IN (0, 1)),
    marcado_por         INT NULL,
    desmarcado_por_auditor  TINYINT NOT NULL DEFAULT 0 CHECK (desmarcado_por_auditor IN (0, 1)),
    agregado_por        INT NULL,
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    KEY idx_extras_areas_area_fecha (habitacion_id, fecha),
    KEY idx_extras_areas_ejecucion (ejecucion_id),
    FOREIGN KEY (habitacion_id) REFERENCES #__habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (ejecucion_id) REFERENCES #__ejecuciones_checklist(id) ON DELETE SET NULL,
    FOREIGN KEY (tarea_id) REFERENCES #__tareas_catalogo(id) ON DELETE RESTRICT,
    FOREIGN KEY (marcado_por) REFERENCES #__usuarios(id) ON DELETE SET NULL,
    FOREIGN KEY (agregado_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- LISTAS DE SELECCIÓN (v7.3, gerencia 10/10/2026: sin cuadros de texto, solo selección)
-- ============================================================================

-- Opciones de las listas que se eligen en una acción. Nunca se borran: se desactivan. Va antes de
-- auditorias, que la referencia (la FK de MariaDB exige que la tabla exista).
-- v7.29: clasificación de tickets Lugar › Dónde › Qué pasó, por hotel (árbol en la lista 'ticket_tipo').
-- hotel_id = hotel de la opción, en todos los nodos de su árbol (0 = común: las otras listas y «Clasificación
-- anterior»); padre_id = 0 en el nivel Lugar; pide = 'pieza'/'area' solo en los dos lugares fijos. Sin FK (el
-- 0 no existe en ninguna tabla). No se editan a mano en phpMyAdmin.
CREATE TABLE #__listas_opciones (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    lista       VARCHAR(30) NOT NULL CHECK (lista IN (
        'rechazo', 'saltar', 'reasignar', 'nota_recepcion', 'ticket_tipo', 'ticket_respuesta', 'sin_inspeccion', 'area_apoyo'
    )),
    nombre      VARCHAR(60) NOT NULL,
    activo      TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    orden       INT NOT NULL DEFAULT 0,
    created_at  VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    hotel_id    INT NOT NULL DEFAULT 0,
    padre_id    INT NOT NULL DEFAULT 0,
    pide        VARCHAR(10) NULL CHECK (pide IN ('pieza', 'area')),
    UNIQUE KEY uq_listas_opciones_ruta (lista, hotel_id, padre_id, nombre),
    KEY idx_listas_opciones_lista (lista, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v7.16 «Cambio Tarea»: horas de una persona de Aseo en OTRA área ese día, en minutos de 30 en 30.
-- La anota la supervisora solo el mismo día. Ver docs/cambio-tarea.md.
CREATE TABLE #__horas_otras_areas (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id      INT NOT NULL,
    fecha           VARCHAR(10) NOT NULL,
    area_id         INT NOT NULL,
    minutos         INT NOT NULL CHECK (minutos > 0 AND minutos <= 720 AND minutos % 30 = 0),
    registrado_por  INT NULL,
    created_at      VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at      VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE KEY uq_horas_otras_areas (usuario_id, fecha, area_id),
    KEY idx_horas_otras_areas_fecha (fecha),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (area_id) REFERENCES #__listas_opciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (registrado_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v7.17 «Horas extras»: total de horas extras del MES de una persona de Aseo ('YYYY-MM'), en minutos de
-- 30 en 30. Lo carga administración hasta el 6 del mes siguiente. Ver docs/horas-extras.md.
CREATE TABLE #__horas_extras (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id      INT NOT NULL,
    mes             VARCHAR(7) NOT NULL,
    minutos         INT NOT NULL CHECK (minutos > 0 AND minutos <= 6000 AND minutos % 30 = 0),
    registrado_por  INT NULL,
    created_at      VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at      VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE KEY uq_horas_extras (usuario_id, mes),
    KEY idx_horas_extras_mes (mes),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (registrado_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- BLOQUE 3 — AUDITORÍA
-- ============================================================================

CREATE TABLE #__auditorias (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    ejecucion_id        INT NOT NULL UNIQUE,
    habitacion_id       INT NOT NULL,
    auditor_id          INT NOT NULL,
    veredicto           VARCHAR(30) NOT NULL CHECK (veredicto IN (
        'aprobado', 'aprobado_con_observacion', 'aprobado_automatico', 'rechazado', 'sin_inspeccion'
    )),
    comentario          TEXT,
    items_desmarcados_json  TEXT,
    motivo_id           INT NULL,
    toallas_recuperadas INT NULL,                             -- v7.28 (ver schema SQLite)
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (ejecucion_id) REFERENCES #__ejecuciones_checklist(id) ON DELETE RESTRICT,
    FOREIGN KEY (habitacion_id) REFERENCES #__habitaciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (auditor_id) REFERENCES #__usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (motivo_id) REFERENCES #__listas_opciones(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_auditorias_habitacion ON #__auditorias(habitacion_id);
CREATE INDEX idx_auditorias_auditor ON #__auditorias(auditor_id);
CREATE INDEX idx_auditorias_veredicto ON #__auditorias(veredicto);

-- ============================================================================
-- BLOQUE 4 — ALERTAS
-- ============================================================================

CREATE TABLE #__alertas_activas (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    tipo                VARCHAR(40) NOT NULL CHECK (tipo IN (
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
    prioridad           INT NOT NULL CHECK (prioridad IN (0, 1, 2, 3)),
    titulo              VARCHAR(200) NOT NULL,
    descripcion         TEXT NOT NULL,
    contexto_json       TEXT,
    hotel_id            INT,
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (hotel_id) REFERENCES #__hoteles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_alertas_activas_tipo ON #__alertas_activas(tipo);
CREATE INDEX idx_alertas_activas_prioridad ON #__alertas_activas(prioridad);

CREATE TABLE #__bitacora_alertas (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    tipo                VARCHAR(40) NOT NULL,
    prioridad           INT NOT NULL,
    titulo              VARCHAR(200) NOT NULL,
    descripcion         TEXT NOT NULL,
    contexto_json       TEXT,
    hotel_id            INT,
    levantada_at        VARCHAR(30) NOT NULL,
    resuelta_at         VARCHAR(30),
    resolucion          VARCHAR(20) CHECK (resolucion IN ('auto', 'accion_usuario', 'descartada')),
    resuelta_por        INT,
    accion_tomada       TEXT,
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (hotel_id) REFERENCES #__hoteles(id) ON DELETE SET NULL,
    FOREIGN KEY (resuelta_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_bitacora_alertas_tipo ON #__bitacora_alertas(tipo);
CREATE INDEX idx_bitacora_alertas_levantada ON #__bitacora_alertas(levantada_at);

CREATE TABLE #__alertas_config (
    clave        VARCHAR(100) PRIMARY KEY,
    valor        TEXT NOT NULL,
    descripcion  TEXT,
    updated_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_by   INT,
    FOREIGN KEY (updated_by) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Apariencia configurable de la UI (Ajustes → Colores): colores de tarjetas por
-- estado y por hotel. Key-value, mismo patrón que alertas_config. Sin fila = se
-- usa el default de UiConfigService::DEFAULTS.
CREATE TABLE #__ui_config (
    clave        VARCHAR(100) PRIMARY KEY,
    valor        TEXT NOT NULL,
    updated_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_by   INT,
    FOREIGN KEY (updated_by) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- BLOQUE 5 — CLOUDBEDS
-- ============================================================================

CREATE TABLE #__cloudbeds_sync_historial (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    tipo            VARCHAR(30) NOT NULL CHECK (tipo IN ('auto_cron', 'manual', 'escritura_estado')),
    hotel_id        INT,
    iniciada_at     VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    finalizada_at   VARCHAR(30),
    resultado       VARCHAR(20) NOT NULL DEFAULT 'en_progreso' CHECK (resultado IN (
        'en_progreso', 'exito', 'error', 'parcial'
    )),
    habitaciones_sincronizadas  INT NOT NULL DEFAULT 0,
    errores_count   INT NOT NULL DEFAULT 0,
    payload_request TEXT,
    payload_response    TEXT,
    error_mensaje   TEXT,
    disparada_por   INT,
    FOREIGN KEY (hotel_id) REFERENCES #__hoteles(id) ON DELETE SET NULL,
    FOREIGN KEY (disparada_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_cloudbeds_sync_iniciada ON #__cloudbeds_sync_historial(iniciada_at);
CREATE INDEX idx_cloudbeds_sync_resultado ON #__cloudbeds_sync_historial(resultado);

CREATE TABLE #__cloudbeds_config (
    clave        VARCHAR(100) PRIMARY KEY,
    valor        TEXT NOT NULL,
    descripcion  TEXT,
    updated_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_by   INT,
    FOREIGN KEY (updated_by) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- BLOQUE 6 — TICKETS
-- ============================================================================

CREATE TABLE #__tickets (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    habitacion_id    INT,
    hotel_id         INT NOT NULL,
    titulo           VARCHAR(200) NOT NULL,
    descripcion      TEXT NOT NULL,
    prioridad        VARCHAR(20) NOT NULL DEFAULT 'normal' CHECK (prioridad IN ('baja', 'normal', 'alta', 'urgente')),
    estado           VARCHAR(20) NOT NULL DEFAULT 'abierto' CHECK (estado IN (
        'abierto', 'en_progreso', 'resuelto', 'cerrado'
    )),
    levantado_por    INT NOT NULL,
    asignado_a       INT,
    asignado_at      VARCHAR(30),                            -- cuándo se asignó (no cuándo se creó) — para tiempo de resolución en reportes
    idempotency_key  VARCHAR(64),                            -- UUID del cliente: evita duplicar el ticket si un reintento por red repite el POST
    novedad_id       INT,                                    -- id devuelto por novedades al sincronizar la creación (NovedadesSyncService) — se reenvía al cerrar para vincular ambas novedades
    tipo_id          INT NULL,                               -- v7.29: último nivel elegido (Dónde o Qué pasó) de la lista del hotel. Los anteriores a la v7.29 cuelgan de «Clasificación anterior» (hotel_id 0); NULL en los de antes de la v7.4
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    resuelto_at      VARCHAR(30),
    UNIQUE KEY idx_tickets_idempotency_key (idempotency_key),
    FOREIGN KEY (habitacion_id) REFERENCES #__habitaciones(id) ON DELETE SET NULL,
    FOREIGN KEY (hotel_id) REFERENCES #__hoteles(id) ON DELETE RESTRICT,
    FOREIGN KEY (levantado_por) REFERENCES #__usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (asignado_a) REFERENCES #__usuarios(id) ON DELETE SET NULL,
    FOREIGN KEY (tipo_id) REFERENCES #__listas_opciones(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_tickets_estado ON #__tickets(estado);
CREATE INDEX idx_tickets_hotel ON #__tickets(hotel_id);
CREATE INDEX idx_tickets_levantado_por ON #__tickets(levantado_por);

-- Fotos adjuntas a un ticket (al crearlo y/o al cerrarlo). Los archivos físicos
-- viven en public/uploads/tickets/{AAAA}/{MM}/ — ruta guarda solo el relativo
-- a esa carpeta, nunca el nombre original del usuario (ver ImagenAdjuntoService).
CREATE TABLE #__tickets_adjuntos (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    ticket_id        INT NOT NULL,
    ruta             VARCHAR(500) NOT NULL,                  -- ej: "tickets/2026/08/ab12cd34.webp"
    nombre_original  VARCHAR(255),                           -- solo para mostrar, nunca para resolver ruta física
    tamano_bytes     INT NOT NULL,
    contexto         VARCHAR(20) NOT NULL DEFAULT 'creacion' CHECK (contexto IN ('creacion', 'cierre')),
    subido_por       INT NOT NULL,
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (ticket_id) REFERENCES #__tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (subido_por) REFERENCES #__usuarios(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_tickets_adjuntos_ticket ON #__tickets_adjuntos(ticket_id);

-- Historial de comentarios de un ticket (solo-append: sin edición ni borrado).
-- avisado=1 cuando al enviarlo se disparó una notificación a la Supervisora.
CREATE TABLE #__tickets_comentarios (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    ticket_id    INT NOT NULL,
    usuario_id   INT NOT NULL,
    comentario   TEXT NOT NULL,
    avisado      TINYINT NOT NULL DEFAULT 0,
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (ticket_id) REFERENCES #__tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_tickets_comentarios_ticket ON #__tickets_comentarios(ticket_id);

-- Responsables asignados a un ticket (soporta múltiples asignados y asignación por grupo).
-- tickets.asignado_a sigue guardando el primero (compatibilidad); la lista completa vive acá.
CREATE TABLE #__tickets_asignados (
    ticket_id        INT NOT NULL,
    usuario_id       INT NOT NULL,
    asignado_por     INT NOT NULL,
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    PRIMARY KEY (ticket_id, usuario_id),
    FOREIGN KEY (ticket_id) REFERENCES #__tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (asignado_por) REFERENCES #__usuarios(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_tickets_asignados_usuario ON #__tickets_asignados(usuario_id);

-- ============================================================================
-- BLOQUE 7 — LOGS
-- ============================================================================

CREATE TABLE #__logs_eventos (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    nivel        VARCHAR(10) NOT NULL CHECK (nivel IN ('INFO', 'WARNING', 'ERROR')),
    modulo       VARCHAR(50) NOT NULL,
    mensaje      TEXT NOT NULL,
    contexto_json    TEXT,
    usuario_id   INT,
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_logs_eventos_nivel ON #__logs_eventos(nivel);
CREATE INDEX idx_logs_eventos_modulo ON #__logs_eventos(modulo);
CREATE INDEX idx_logs_eventos_created ON #__logs_eventos(created_at);

CREATE TABLE #__audit_log (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id       INT,
    accion           VARCHAR(100) NOT NULL,
    entidad          VARCHAR(50),
    entidad_id       INT,
    detalles_json    TEXT,
    origen           VARCHAR(20) NOT NULL DEFAULT 'ui' CHECK (origen IN ('ui', 'copilot', 'api', 'cron', 'script')),
    ip               VARCHAR(45),
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_audit_log_usuario ON #__audit_log(usuario_id);
CREATE INDEX idx_audit_log_accion ON #__audit_log(accion);
CREATE INDEX idx_audit_log_entidad ON #__audit_log(entidad, entidad_id);
CREATE INDEX idx_audit_log_created ON #__audit_log(created_at);

-- ============================================================================
-- BLOQUE 8 — COPILOT IA
-- ============================================================================

CREATE TABLE #__copilot_conversaciones (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id   INT NOT NULL,
    titulo       VARCHAR(200),
    created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_copilot_conversaciones_usuario ON #__copilot_conversaciones(usuario_id);

CREATE TABLE #__copilot_mensajes (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    conversacion_id     INT NOT NULL,
    rol                 VARCHAR(20) NOT NULL CHECK (rol IN ('user', 'assistant', 'tool')),
    contenido           TEXT NOT NULL,
    tool_name           VARCHAR(100),
    tool_payload_json   TEXT,
    tokens_input        INT,
    tokens_output       INT,
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (conversacion_id) REFERENCES #__copilot_conversaciones(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_copilot_mensajes_conversacion ON #__copilot_mensajes(conversacion_id);

-- ============================================================================
-- BLOQUE 9 — NOTIFICACIONES
-- ============================================================================

CREATE TABLE #__notificaciones_disponibilidad (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    trabajador_id       INT NOT NULL,
    fecha               VARCHAR(10) NOT NULL,
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE (trabajador_id, fecha),
    FOREIGN KEY (trabajador_id) REFERENCES #__usuarios(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE #__push_subscriptions (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id  INT NOT NULL,
    endpoint    TEXT NOT NULL,
    p256dh      VARCHAR(255) NOT NULL,
    auth        VARCHAR(255) NOT NULL,
    created_at  VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    -- prefijo 191: seguro en utf8mb4 aun con ROW_FORMAT antiguo (191*4=764 < 767 bytes)
    UNIQUE (usuario_id, endpoint(191)),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_push_subscriptions_usuario ON #__push_subscriptions(usuario_id);

CREATE TABLE #__notificaciones (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id  INT NOT NULL,
    tipo        VARCHAR(30) NOT NULL DEFAULT 'general',
    titulo      VARCHAR(200) NOT NULL,
    cuerpo      TEXT NOT NULL,
    url         VARCHAR(255) NOT NULL DEFAULT '/home',
    leida       TINYINT NOT NULL DEFAULT 0 CHECK (leida IN (0, 1)),
    oculta      TINYINT NOT NULL DEFAULT 0 CHECK (oculta IN (0, 1)),
    created_at  VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX idx_notificaciones_usuario ON #__notificaciones(usuario_id, leida);
CREATE INDEX idx_notificaciones_created ON #__notificaciones(created_at);

-- ============================================================================
-- BLOQUE 10 — INSPECCIÓN PRE-ENTREGA (Recepción, 04/10/2026; en código «revision_entrega»; ver docs/revision-entrega.md)
-- ============================================================================

-- Catálogo de motivos de un NO. Nunca se borra: se desactiva (FK RESTRICT).
CREATE TABLE #__motivos_revision_entrega (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    nombre      VARCHAR(60) NOT NULL UNIQUE,
    activo      TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    orden       INT NOT NULL DEFAULT 0,
    created_at  VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Inspección pre-entrega: una fila por cada SÍ/NO de Recepción. Solo-append. estado_pieza /
-- ejecucion_id / auditoria_id = foto del momento para el KPI de calidad de las supervisoras.
-- Índices DENTRO del CREATE: si phpMyAdmin corta en un error, no quedan índices sin crear.
CREATE TABLE #__revisiones_entrega (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    habitacion_id    INT NOT NULL,
    usuario_id       INT NOT NULL,
    resultado        VARCHAR(2) NOT NULL CHECK (resultado IN ('si', 'no')),
    motivo_id        INT NULL,
    comentario       VARCHAR(300) NULL,
    foto_ruta        VARCHAR(500) NULL,
    paso_a_sucia     TINYINT NOT NULL DEFAULT 0 CHECK (paso_a_sucia IN (0, 1)),
    estado_pieza     VARCHAR(40) NOT NULL,
    ejecucion_id     INT NULL,
    auditoria_id     INT NULL,
    idempotency_key  VARCHAR(64) NULL,
    toallas          INT NULL,                                 -- v7.28 (ver schema SQLite)
    relimpieza_asignacion_id INT NULL,
    relimpieza_pedida_por    INT NULL,
    relimpieza_pedida_at     VARCHAR(30) NULL,
    relimpieza_ejecucion_id  INT NULL,
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE KEY idx_revisiones_entrega_idem (idempotency_key),
    KEY idx_revisiones_entrega_hab_fecha (habitacion_id, created_at),
    KEY idx_revisiones_entrega_created (created_at),
    KEY idx_revisiones_entrega_auditoria (auditoria_id),
    KEY idx_revisiones_entrega_relimpieza (relimpieza_ejecucion_id),
    KEY idx_revisiones_entrega_relimp_asig (relimpieza_asignacion_id),
    FOREIGN KEY (habitacion_id) REFERENCES #__habitaciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (motivo_id) REFERENCES #__motivos_revision_entrega(id) ON DELETE RESTRICT,
    FOREIGN KEY (ejecucion_id) REFERENCES #__ejecuciones_checklist(id) ON DELETE SET NULL,
    FOREIGN KEY (auditoria_id) REFERENCES #__auditorias(id) ON DELETE SET NULL,
    FOREIGN KEY (relimpieza_asignacion_id) REFERENCES #__asignaciones(id) ON DELETE SET NULL,
    FOREIGN KEY (relimpieza_pedida_por) REFERENCES #__usuarios(id) ON DELETE SET NULL,
    FOREIGN KEY (relimpieza_ejecucion_id) REFERENCES #__ejecuciones_checklist(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v7.28: toallas adicionales de Recepción (ver schema SQLite).
CREATE TABLE #__toallas_adicionales (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    habitacion_id    INT NOT NULL,
    cantidad         INT NOT NULL CHECK (cantidad BETWEEN 1 AND 50),
    usuario_id       INT NULL,
    idempotency_key  VARCHAR(64) NULL,
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE KEY idx_toallas_adicionales_idem (idempotency_key),
    KEY idx_toallas_adicionales_created (created_at),
    KEY idx_toallas_adicionales_hab (habitacion_id, created_at),
    FOREIGN KEY (habitacion_id) REFERENCES #__habitaciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (usuario_id) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- v7.28: opciones «Cada N días» de sábanas por pieza (ver schema SQLite).
CREATE TABLE #__sabanas_opciones (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    cada_n_dias      INT NOT NULL UNIQUE CHECK (cada_n_dias BETWEEN 1 AND 30),
    activo           TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    creado_por       INT NULL,
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (creado_por) REFERENCES #__usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- FIN DEL SCHEMA — 41 tablas (paridad con database-schema.sql)
-- ============================================================================
