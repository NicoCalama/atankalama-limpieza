# Ocupación y cambio de sábanas (Gaps A y B)

**Versión:** 1.2 — 2026-11-17 (v7.28, pedido del 16/11/2026: sábanas por pieza y cambio manual — §3.5). Antes: 1.1 — 2026-10-15 (v7.7: la salida y el turnover también avisan, y el checklist se adapta — §3.4)
**Estado:** Implementado y verificado (2026-07-02) — suite 247+/247+, sync real + UI verificados, revisión independiente sin bloqueantes. Pendiente prod: correr `scripts/migrate-add-ocupacion-sabanas.php` (incluye backfill del ítem de sábanas).

Documenta dos features del relevamiento de Rodrigo que salen del **mismo** endpoint de Cloudbeds:

- **A — Ocupación:** saber por pieza si el huésped **llega hoy / sigue / se va hoy** (no solo `clean/dirty`).
- **B — Cambio de sábanas cada N días:** avisar cuándo toca cambiar sábanas a un huésped que **sigue** (stayover), aunque no se vaya. Rodrigo: *"cada 4 días (configurable) avisa que deben cambiarse las sábanas aunque la persona continúe"*.

---

## 1. Hallazgo clave (verificado en la API v1.1 real, 02/07/2026)

**Ambos features salen del endpoint que YA llamamos** (`getHousekeepingStatus`) — hoy tiramos los
campos ricos. Cada fila trae (ver `docs/cloudbeds.md` §3.1):

- **`frontdeskStatus`** ∈ `check-in` / `check-out` / `stayover` / `turnover` / `unused` → **Gap A**.
- **`arrivalDate`** (entrada del huésped actual) → *noches de estadía = hoy − arrivalDate* → **Gap B**.
- `roomOccupied`, `departureDate`, flags.

**No hace falta llamar a `getReservations`.** Las "reglas de cada hotel" (cadencia de sábanas) no se
exponen por la API: Cloudbeds da el estado, la **regla de N días la implementamos nosotros** (configurable).
*(Excepción posterior: la **cantidad de huéspedes** no viene en `getHousekeepingStatus` y sí sale de
`getReservations` — ver §2.5, v6.14.)*

---

## 2. Parte A — Ocupación

### 2.1 Datos
Columnas nuevas en `habitaciones` (nullable, pobladas por el sync; son contexto de Cloudbeds, no
cambian nuestro `estado` de limpieza):

- `cb_frontdesk_status` TEXT — `check-in`/`check-out`/`stayover`/`turnover`/`unused`
- `cb_ocupada` INTEGER (0/1)
- `cb_arrival_date` TEXT (`YYYY-MM-DD`)
- `cb_departure_date` TEXT (`YYYY-MM-DD`)
- `cb_ocupacion_sync_at` TEXT (cuándo se refrescó)

(Prefijo `cb_` = dato de Cloudbeds. Alternativa considerada: tabla 1:1 aparte; se elige columnas por
simplicidad — es 1:1 y evita JOINs en los listados.) + migración portable idempotente.

### 2.2 Sync
`CloudbedsSyncService::sincronizar` ya baja `getHousekeepingStatus`. Se extiende para, por cada pieza
matcheada, **también** guardar los 5 campos de arriba. La lógica actual `clean/dirty → estado` queda
intacta. Los espacios (áreas comunes, sin `cloudbeds_room_id`) no se tocan.

### 2.3 UI
Badge de ocupación por pieza (**"Se va hoy" / "Sigue" / "Llega hoy" / "Día/noche"**) en el listado de
habitaciones, para que el coordinador priorice (checkouts y turnovers primero). `unused` (libre) no
lleva badge para reducir ruido visual. Es una dimensión **separada** de nuestro `estado` de limpieza
(sucia/limpia…): se muestran las dos. Los datos también viajan en la cola del trabajador (badge
"Sábanas"); extender los badges de ocupación a la vista de Asignaciones queda como mejora futura.

### 2.4 Dependencia
La ocupación es tan fresca como el sync: hoy cada **30 min** (auto-regulado, ver `docs/cloudbeds.md`
§4.1), más el botón «Actualizar ahora». *(Cuando se escribió esto era 2×/día; subir la cadencia fue el
**Gap C**.)*

### 2.5 Cantidad de huéspedes (v6.14)
Pedido del equipo de aseo (25/09/2026): Flexkeeping mostraba en la ficha de la pieza «Guests: 4», las
fechas de llegada y salida, y también la llegada del mismo día ([Mobile room overview](https://help.mews.com/s/article/mobile-room-overview?language=en_US)).
Sirve para saber cuántas camas y cuánta ropa hay que cambiar: una triple con un solo huésped es una
cama, no tres. **Solo se muestra; los créditos no cambian** (tema aparte, a conversar con jefatura).

- **Fuente:** `getHousekeepingStatus` no lo trae, así que el sync hace **una consulta más por hotel**:
  `getReservations` con `checkInTo = checkOutFrom = hoy`, `datesQueryMode=rooms`, `includeAllRooms=true`
  (`CloudbedsClient::obtenerReservasDelDia`). Cada reserva trae `rooms[]` con `roomID`, `adults`,
  `children`, `roomStatus`, `roomCheckIn` y `roomCheckOut`. Probado contra Cloudbeds el 25/09: una
  página y 40–90 KB por hotel. *(Con `status=checked_in` eran 300–700 KB y traía reservas de 2022 que
  Cloudbeds sigue dando «en casa» sin pieza asignada; filtrar por fechas las deja fuera.)*
- **Regla** (`CloudbedsSyncService::mapaCantidadHuespedes`), mismo criterio que Flexkeeping —reserva
  actual + llegada del día—, contando adultos + niños y sumando si dos reservas comparten la pieza:
  - `cb_huespedes`: los que están en la pieza (`in_house`). Si ya no queda nadie adentro, **los que
    salieron hoy**: es lo que usó la pieza que se va a limpiar.
  - `cb_huespedes_llegan`: los que llegan hoy y todavía no hacen check-in.
  - Se ignoran las piezas sin `roomID` y lo cancelado. 0 se guarda como «sin dato» (null).
- **Si falla:** el sync de limpieza sigue igual y las dos columnas quedan en null (no se muestra un
  número de otra hora).
- **Dónde se ve:** solo en la tarjeta «Habitación actual» del Inicio del trabajador y en Inspección
  (pedido explícito de Nicolás; en la ficha de la pieza y en Habitaciones no, salvo que lo pidan).
- **Ojo:** es el número de la **reserva** en Cloudbeds; si recepción no lo actualiza, muestra lo reservado.

---

## 3. Parte B — Cambio de sábanas cada N días

### 3.1 Regla (MVP: cadencia desde la llegada; v7.7: + salida y turnover; v7.28: N y cuenta por pieza)
```
N            = opción de la pieza si sigue vigente hoy, si no hoteles.sabanas_cada_n_dias  -- v7.28
desde        = lo más reciente entre cb_arrival_date y sabanas_manual_el                   -- v7.28
noches       = hoy − desde
toca_sabanas = sabanas_manual_pendiente = 1                                   -- cambio manual pendiente (v7.28)
               OR frontdesk IN ('check-out', 'turnover')                       -- se va hoy (v7.7)
               OR (frontdesk = 'stayover' AND noches > 0 AND noches % N == 0) -- sigue: días N, 2N, 3N…
```

**v7.28 (pedido del 16/11/2026, detalle en §3.5):**
- **N efectivo** (`SabanasService::nDias`): la opción «Cada N días» elegida para la pieza vale hasta
  `sabanas_opcion_hasta` inclusive; vencida o sin opción, vale la del hotel. Se calcula al leer, sin cron: al
  día siguiente de esa fecha la pieza vuelve sola a la del hotel.
- **Desde cuándo se cuenta** (`SabanasService::desde`): lo más reciente entre la llegada del huésped y el último
  cambio manual hecho (`sabanas_manual_el`). Un cambio manual de antes de la llegada era de otro huésped y no
  cuenta. Sin llegada no hay cuenta, como siempre. Las «noches de estadía» que se muestran siguen contando desde
  la llegada.
- La opción solo cambia N: la salida, el turnover y la primera limpieza tras mantención o cerrada (v7.8) llevan
  sábanas con cualquier opción.

**v7.7 (Nicolás, 15/10/2026):** el huésped que se va hoy, o el turnover («Cambio»: se va uno y llega otro el
mismo día), también avisa. Antes solo el `stayover`, porque se daba por hecho que la limpieza de salida lleva
sábanas; con el checklist adaptativo (§3.4) eso ya no se puede suponer en silencio. Cloudbeds calcula
`frontdeskStatus` por fecha: la pieza sigue en `check-out`/`turnover` todo el día, también después de que el
huésped salió (la regla del turnover de la v6.20 lo confirmó en producción con la pieza vacía), así que el
aviso sigue ahí cuando la trabajadora llega a limpiarla. «Llega hoy» (`check-in`) y la pieza libre (`unused`)
no avisan: la cama se hizo en la limpieza de salida del huésped anterior.

- **N configurable por hotel** (`hoteles.sabanas_cada_n_dias`, default **4**, por Rodrigo) = «la del hotel».
  Desde la v7.28 una pieza puede tener su propia N hasta una fecha (§3.5).
- Las noches se cuentan en días calendario (en UTC): con la hora de Chile, el día del cambio de horario de septiembre dura 23 h y toda estadía que lo cruzaba contaba una noche menos (corregido el 07/10/2026).
- Es literal a "cada N días avisa". **No rastrea el cambio real** (arrival-based). *(Hasta la v7.7 tampoco
  tocaba la obligatoriedad del checklist; desde la v7.7 sí, ver §3.4. Desde la v7.28 el cambio **manual** sí
  reinicia la cuenta; el que hace la regla, no.)*

**Trade-off aceptado (MVP):** si el aviso de un día se pasa por alto, no reaparece hasta el siguiente
múltiplo de N. Rastrear el último cambio real sigue siendo una **mejora futura**. *(La otra mitad de esa
mejora —que el ítem de sábanas se exija solo cuando toca, con su efecto en créditos— es la v7.7, §3.4. La
v7.28 rastrea solo el cambio manual, §3.5: si se pasó un aviso, se puede pedir a mano.)*

### 3.2 Datos
- Config **`hoteles.sabanas_cada_n_dias`** (default `4`) = «la del hotel». **Sigue sin pantalla** (al
  17/11/2026): se cambia por SQL. *(Este documento decía «editable desde Ajustes»; nunca se construyó. La
  pantalla de la v7.28 es para las opciones por pieza, no para este N.)*
- **`items_checklist.es_cambio_sabanas`** (0/1) — cuál es el ítem de sábanas del checklist (toggle
  «Sábanas» en Ajustes → Checklists). Desde la v7.7 decide qué se oculta (§3.4).
- **`ejecuciones_checklist.con_cambio_sabanas`** (0/1, v7.7) — si esa limpieza llevó cambio de sábanas. Desde
  la v7.28 un cambio manual puede pasarlo de 0 a 1 a mitad de la limpieza (§3.5).
- **Tabla `sabanas_opciones`** (v7.28) — catálogo de opciones «Cada N días» para elegir por pieza:
  `cada_n_dias` (único, de 1 a 30; 1 se llama «Todos los días»), `activo`, `creado_por`. Parte con **5 y 7**
  (`database/seeds/sabanas_opciones.php`). No se borran ni cambian de número: se agregan y se activan o
  desactivan. **Esta sí tiene pantalla:** Ajustes → Checklists y listas → Sábanas.
- **4 columnas en `habitaciones`** (v7.28, sin FK porque se agregaron después):
  - `sabanas_opcion_id` y `sabanas_opcion_hasta` (`YYYY-MM-DD`, último día vigente) — la opción de la pieza;
  - `sabanas_manual_pendiente` (0/1) — hay un cambio manual para la próxima limpieza;
  - `sabanas_manual_el` (`YYYY-MM-DD`) — día del último cambio manual hecho; desde ahí se cuenta (§3.1).
- **Permisos** (v7.28, `database/seeds/permisos.php`):
  - `habitaciones.gestionar_sabanas` (Supervisora, Recepción y Admin) — la ventana «Sábanas» de la tarjeta:
    opción de la pieza y cambio manual.
  - `sabanas.editar_opciones` (Admin y Supervisora) — el catálogo en Ajustes, sin poder editar los checklists.
- Migración: `scripts/migrate-add-sabanas-por-pieza.php` (columnas, tabla con 5 y 7 si está vacía, y los 2
  permisos).

### 3.3 Dónde se ve
- Badge **«Sábanas hoy»** en la tarjeta de Habitaciones (supervisora y trabajadora) y **«Cambio de
  sábanas»** en la tarjeta «Habitación actual» del Inicio de la trabajadora, cuando `toca_sabanas` (desde la
  v7.28 también con un cambio manual pendiente, y con la N de la pieza).
- En el checklist, el ítem de sábanas lleva la etiqueta «Sábanas» (y desde la v7.7 solo aparece cuando la
  limpieza lleva cambio de sábanas).
- **Ventana «Sábanas»** (v7.28) en el menú ⋮ de la tarjeta de Habitaciones, para quien tiene
  `habitaciones.gestionar_sabanas`: elige «La del hotel» o una opción del catálogo con su «Vigente hasta»
  (atajos 7, 14 y 30 días) y agrega o quita el cambio manual; muestra «Último cambio manual: DD/MM/YYYY». En
  el menú, «Sábanas» lleva «Cambio pendiente» si hay uno. La tarjeta no muestra qué opción tiene la pieza:
  se ve en la ventana.
- **Ficha de la pieza** (v7.28): cada cambio sale en los movimientos como aviso, p. ej. «Sábanas: cada 5 días
  hasta el 24/11/2026» o «Agregó un cambio de sábanas para la próxima limpieza».
- **Ajustes → Checklists y listas → Sábanas** (v7.28, `sabanas.editar_opciones`): el catálogo.

### 3.4 Checklist adaptativo (v7.7)
Pedido de Nicolás (15/10/2026): el checklist se adapta al cambio de sábanas. Al empezar la limpieza se
decide si lleva cambio de sábanas con la regla de §3.1 (`SabanasService::llevaCambioSabanas`) y queda
anotado en la ejecución; si no lleva, los ítems «Sábanas» no aparecen, no se exigen para terminar y **no dan
créditos** (la pieza vale lo que se hizo; decisión de Nicolás). **Ante la duda sí lleva**: sin ocupación de
Cloudbeds, o con una lectura que no es de hoy. Detalle completo en [checklist.md](checklist.md) §3.9.
*(v7.28: un cambio manual pendiente siempre lleva, y es lo único que puede sumar las sábanas a una limpieza
ya empezada, §3.5.)*

Ojo: depende de qué ítems estén marcados «Sábanas» en cada checklist de producción. El checklist base
marca solo «Hacer cama con sábanas limpias»; «Retirar ropa de cama usada» no, así que hoy se pide
también en el aseo diario. Marcarlo o no es decisión de la supervisora en Ajustes → Checklists.

### 3.5 Sábanas por pieza y cambio manual (v7.28)

Pedido del 16/11/2026 (decisiones de Nicolás en §4). La regla del hotel (§3.1) sigue igual; ahora se puede
ajustar una pieza en particular desde el menú ⋮ de su tarjeta → «Sábanas» (`SabanasPiezaService`).

**Opción de la pieza.** «La del hotel» o una opción del catálogo, con fecha «Vigente hasta» (de hoy a un año).
Al día siguiente de esa fecha la pieza vuelve sola a la del hotel. Una opción desactivada en Ajustes sale del
selector, pero la pieza que ya la tenía la usa hasta su fecha (y se le puede volver a guardar para correr la
fecha). Las áreas comunes no llevan sábanas (400 `ES_AREA_COMUN`).

**Cambio manual.** «Agregar cambio de sábanas» prende `sabanas_manual_pendiente`: la tarjeta muestra «Sábanas
hoy» y la próxima limpieza trae los ítems «Sábanas», obligatorios y con sus créditos.
- **Se suma a la limpieza en curso.** Si alguien está limpiando la pieza ahora
  (`SabanasPiezaService::limpiezaEnCurso`) y esa limpieza no llevaba sábanas, pasa a llevarlas
  (`con_cambio_sabanas = 1`) y a quien limpia le llega un aviso (push y campanita, «Cambio de sábanas — Hab. N»,
  tipo `sabanas_manual`) que abre su checklist. El checklist se relee solo cada minuto, al volver a la app y cuando
  «Habitación terminada» responde 409; ahí aparece el ítem con un aviso ámbar. No puede terminar sin marcarlo:
  `completar()` lo vuelve a revisar dentro de su transacción ([checklist.md](checklist.md) §3.9). Quien lo
  agregó ve «se sumó a la limpieza de <nombre> y le avisamos».
- **Se apaga** al terminar una limpieza que llevó sábanas, o con «Marcar limpia»
  (`ChecklistService::apagarSabanasManual`), y queda el día en `sabanas_manual_el`: desde ahí se cuenta el
  próximo cambio (§3.1). Una limpieza que no llevó sábanas no lo apaga.
- **Si la pieza no se limpia, sigue pendiente:** no vence. Saltarla, «Cliente no desea aseo» o la limpieza que
  cierra el sistema a la noche no lo apagan; lo trae la siguiente limpieza.
- **Rechazo:** si la supervisora rechaza la limpieza que hizo el cambio manual (ese mismo día), vuelve a quedar
  pendiente y la re-limpieza trae otra vez el ítem con sus créditos (`SabanasPiezaService::reabrirManualTrasRechazo`,
  dentro de la transacción del veredicto). Rechazar una limpieza sin cambio manual no inventa uno.
- **Quitar:** «Quitar cambio» mientras está pendiente; no cuenta como cambio hecho (no toca `sabanas_manual_el`).
  Si la limpieza en curso ya lo lleva, no se puede: `409 SABANAS_EN_LIMPIEZA` (el ítem ya está en el checklist
  de quien limpia).

**Días futuros.** El pool y las colas de un día futuro en Asignaciones ([asignacion.md](asignacion.md) §3.2)
usan la opción vigente **ese día** y cuentan desde el último cambio manual hecho: una opción que vence antes
de ese día ya no vale. El cambio manual pendiente no cambia la etiqueta de un día futuro: es para la próxima
limpieza.

**Registro:** `audit_log` con `habitacion.sabanas_opcion`, `habitacion.sabanas_manual_agregar` y
`habitacion.sabanas_manual_quitar` (salen en la ficha de la pieza, §3.3); el catálogo deja
`sabanas.opcion_crear`, `sabanas.opcion_activar` y `sabanas.opcion_desactivar`.

**Cloudbeds:** nada de esto se le escribe ni cambia el sync; es regla de la app.

Endpoints en [api-endpoints.md](api-endpoints.md) (`PUT /api/habitaciones/{id}/sabanas`,
`POST`/`DELETE /api/habitaciones/{id}/sabanas/manual` y §5b para el catálogo).

**Tests:** `tests/Integration/SabanasPorPiezaV728Test.php` (catálogo y permisos, opción que vence, ciclo
manual, suma a la limpieza en curso, rechazo, «Marcar limpia» y quitar), `tests/Integration/CloudbedsSinCambiosV728Test.php`
(lo nuevo no cambia lo que se le escribe a Cloudbeds ni lo que hace el sync),
`tests/Integration/MigracionSabanasPorPiezaV728Test.php`, `tests/Unit/SabanasServiceTest.php` (`nDias`, `desde`
y pendiente) y `tests/Integration/PoolDiaFuturoTest.php` (opción vigente ese día).

---

## 4. Decisiones de producto (resueltas en el MVP)

- **A — dónde guardar la ocupación:** columnas `cb_*` en `habitaciones` (1:1, sin JOINs). ✅
- **B — alcance de N:** **por hotel** (`hoteles.sabanas_cada_n_dias`, default 4). ✅
- **B — cómo se calcula:** **cadencia desde la llegada** (`noches % N == 0`), arrival-based, sin
  rastrear el cambio real (ver §3.1). ✅
- **B — cómo se avisa:** **badge** en habitaciones + cola/home del trabajador (sin alerta nueva). ✅
- **v7.7 (15/10/2026):** la salida y el turnover también avisan; el checklist oculta los ítems «Sábanas»
  cuando la limpieza no lleva cambio de sábanas, y esa pieza vale solo los créditos de lo que se hizo. ✅
- **v7.28 (16/11/2026):** la opción de sábanas se elige **por pieza y con «hasta cuándo»**; al vencer vuelve
  a la del hotel. El catálogo parte con **5 y 7 días**. El cambio manual **aparece en el checklist** de quien
  limpia y **reinicia la cuenta**; si se agrega con la pieza en limpieza, **se suma a esa limpieza** (con
  aviso). Lo gestionan **Supervisora y Recepción** (además del Admin). ✅
- **v7.28 (17/11/2026):** el catálogo tiene **permiso propio**, `sabanas.editar_opciones` (Admin y
  Supervisora), para que la Supervisora lo edite sin poder editar los checklists (el plan decía
  `checklists.editar`). ✅
- **Fuera de la v7.28 (avisado):** la regla del hotel sigue sin pantalla; el cambio manual es para la próxima
  limpieza, no para una fecha elegida; la tarjeta no muestra qué opción tiene la pieza (se ve en la ventana).
- **Pendiente de decisión futura:** rastrear el último cambio real (la v7.28 rastrea solo el manual); y si
  conviene una alerta P2 a la supervisora.

---

## 5. Fuera de alcance (MVP)

- Leer `getReservations` (no hacía falta: todo salía de `getHousekeepingStatus`). *Desde la v6.14 sí
  se lee, solo para la cantidad de huéspedes — ver §2.5.*
- Escribir el housekeeper/asignación a Cloudbeds.
- Subir la cadencia del sync (**Gap C**, feature aparte — pero recomendado junto con esto).
- Disparar automáticamente la 2ª limpieza en `turnover` (**Gap F automático**, feature aparte).

---

## 6. Plan de fases

- **Fase 1 — Datos:** columnas `cb_*` en `habitaciones`, `es_cambio_sabanas` en `items_checklist`,
  `sabanas_cada_n_dias` en `hoteles`; ambos schemas + migración portable.
- **Fase 2 — Sync (A):** `CloudbedsSyncService` guarda la ocupación por pieza; test con respuesta mockeada.
- **Fase 3 — Regla de sábanas (B):** `SabanasService` calcula `toca_sabanas`/`noches_estadia` (cadencia).
- **Fase 4 — UI:** badges de ocupación + "sábanas hoy" en habitaciones y en la cola/home del trabajador;
  etiqueta "Sábanas" en el ítem del checklist.
- **Fase 5 — Tests + verificación:** unidad de la regla (sin arrival, N exacto, no-stayover) + sync que
  guarda ocupación; verificación por UI con datos reales.

---

## 7. Referencias cruzadas

- [cloudbeds.md](cloudbeds.md) §3.1 — campos de `getHousekeepingStatus` (verificados)
- [limpiezas-multiples-dia.md](limpiezas-multiples-dia.md) — Gap F (turnover como disparador automático)
- [habitaciones.md](habitaciones.md) — estados de limpieza (dimensión separada de la ocupación)
- [checklist.md](checklist.md) §3.9 — checklist adaptativo y cambio manual en una limpieza en curso (v7.28)
- [asignacion.md](asignacion.md) §3.2 — etiqueta «Sábanas» del pool de un día futuro
- [api-endpoints.md](api-endpoints.md) — rutas de sábanas por pieza y §5b, catálogo (v7.28)
- [database-schema.sql](database-schema.sql) / [database-schema.mariadb.sql](database-schema.mariadb.sql)
