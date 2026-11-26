# Tickets de mantenimiento

**Versión:** v7.29 — 2026-11-26 (1.0: 2026-04-14)

Documenta el módulo de tickets para reportar problemas de mantenimiento (lámparas quemadas, cañerías, muebles rotos, etc.).

**v7.29 (noviembre de 2026, pedido de la jefatura):** el ticket se clasifica por hotel (Lugar › Dónde ›
Qué pasó, §2 y §5.1), el título dice dónde fue, se corrigen las reglas de `resuelto_at` (§3) y Reportes →
Operaciones suma la pestaña Tickets con su Excel y un resumen por correo (§9).

---

## 1. Alcance MVP

Sistema simple de tickets. **No es un workflow complejo** — solo un registro para que:
- Quien tenga `tickets.crear` (Aseo, Apoyo, Supervisora, Recepción, Mantenimiento) reporte problemas.
- Admin reciba notificación (alerta P2 `ticket_nuevo`).
- Alguien marque cuando está resuelto.

La gestión real del mantenimiento (contratistas, pagos, etc.) queda fuera del MVP.

---

## 2. Modelo

Tabla `tickets` (ver [database-schema.sql](database-schema.sql)):

| Campo | Tipo | Descripción |
|---|---|---|
| `id` | PK | — |
| `habitacion_id` | FK opcional | v7.29: el «cuál» del lugar. La pieza si el lugar es «Pieza» o el área común (`habitaciones.es_espacio_comun = 1`) si es «Áreas comunes»; NULL en los demás lugares (Recepción, Otro lugar…). El número de pieza y el nombre del área no son niveles de la clasificación |
| `hotel_id` | FK | Obligatorio |
| `titulo` | TEXT | Desde la v7.29 lo arma el servidor, de lo grande a lo chico y separado por « · »: «Hotel A · Pieza 410 · Inodoro · Fuga de agua» (§5.1). Hasta la v7.28 era el nombre del tipo elegido («Luz o ampolleta»). Los del copilot traen su propio título |
| `descripcion` | TEXT | Detalle. Desde la v7.4, igual al título; desde la v7.9, el comentario opcional si lo escribieron (§5.1) |
| `tipo_id` | FK NULL | Opción de la lista `ticket_tipo` de `listas_opciones`. v7.29: el último nivel elegido de la clasificación del hotel (el «Qué pasó» si se eligió; si no, el «Dónde»). Los tickets de antes apuntan a una opción de «Clasificación anterior» (ver abajo). NULL en los del copilot y en los anteriores a la v7.4 |
| `prioridad` | ENUM | `baja`, `normal`, `alta`, `urgente` |
| `estado` | ENUM | `abierto`, `en_progreso`, `resuelto`, `cerrado` |
| `levantado_por` | FK usuario | Quien creó el ticket |
| `asignado_a` | FK usuario NULL | Responsable **principal** (compatibilidad). La lista completa vive en `tickets_asignados` |
| `resuelto_at` | TEXT NULL | La hora del cierre vigente (resuelto o cerrado); NULL mientras está pendiente. Reglas en §3 |
| `created_at`, `updated_at` | TEXT | — |

**Clasificación del ticket (v7.29).** Cada hotel tiene su propia lista `ticket_tipo` en `listas_opciones`
(`hotel_id` del hotel, `padre_id` para el nivel de arriba), con tres niveles: **Lugar › Dónde › Qué pasó**.
Se edita en Ajustes → Checklists y listas → «Clasificación de problemas» (ver
[ajustes.md](ajustes.md) §2.3.1). La lista inicial es la misma para todos los hoteles
(`database/seeds/ticket_tipo_arbol.php`, sembrada por `src/Support/SemillaClasificacion.php`) y después
cada hotel la edita por su lado.

- **Lugar:** «Pieza» y «Áreas comunes» son fijos en cada hotel (marca `pide`: «Pieza» pide el número de
  pieza y «Áreas comunes» pide cuál área). No se apagan ni se borran; sí se renombran y se ordenan. Los
  otros lugares iniciales son «Recepción» y «Otro lugar».
- **Dónde:** la cosa concreta (cama, ducha, inodoro…). Lleva «Otro» al final.
- **Qué pasó:** opcional. Nunca lleva «Otro». En la lista inicial solo los «dónde» de «Pieza» traen «qué
  pasó».
- **«Clasificación anterior»:** las opciones de la lista plana de antes (v7.4–v7.28) quedaron bajo esta
  raíz común (`hotel_id = 0`), apagadas y sin renombrar, para que los tickets de antes sigan apuntando a su
  opción. No se ve al reportar ni se edita, y en los reportes sale como una fila aparte (§9).

---

## 3. Estados

```
abierto → en_progreso → resuelto → cerrado
```

- **abierto**: recién creado, nadie lo toma.
- **en_progreso**: alguien lo asignó o lo marcó en trabajo.
- **resuelto**: reportado como arreglado (pendiente verificación).
- **cerrado**: confirmado cerrado. Es final.

Pendiente = `abierto` o `en_progreso`; con cierre = `resuelto` o `cerrado` (`Ticket::ESTADOS_PENDIENTES` y
`ESTADOS_CON_CIERRE`).

**Transiciones** (`TicketService::cambiarEstado` y `TicketsController::cambiarEstado`):
- Un ticket **cerrado** no cambia más: cualquier otro estado da 409 `TICKET_CERRADO`. Pedir de nuevo
  `cerrado` responde 200 sin cambios (doble toque o reintento).
- **Reabrir** (volver a `abierto` o `en_progreso`) solo se puede desde `resuelto`, y solo quien gestiona
  (`tickets.ver_todos`).
- **Cerrar** no exige pasar por `resuelto`: quien gestiona puede cerrar directo un ticket pendiente.
- Un responsable sin `tickets.ver_todos` solo pasa a `en_progreso` o `resuelto` un ticket **pendiente**
  (v7.29, dec. 33: antes podía mandar `resuelto → en_progreso` por la API, que es reabrir). Repetir el mismo
  estado responde 200 sin cambios.

**`resuelto_at` (v7.29, decisiones 5 y 26).** Es la hora del cierre vigente, la que usan los reportes:
- **reabrir** lo limpia (NULL): el ticket ya no está cerrado;
- **resolver** toma siempre la hora actual, también al volver a resolver un ticket reabierto;
- **cerrar desde resuelto** conserva la hora de la resolución (o toma la actual si faltaba);
- **cerrar directo**, desde un pendiente, toma la hora actual.

Hasta la v7.28 `resuelto_at` solo se llenaba al primer «resuelto»: reabrir lo dejaba, volver a resolver no
lo cambiaba y cerrar directo lo dejaba en NULL. No hubo SQL de relleno (dec. 5).

**Límite conocido.** Un ticket resuelto, reabierto y vuelto a resolver ANTES del deploy de la v7.29, o
reabierto y cerrado directo antes del deploy, conserva la hora del PRIMER «resuelto». Sus horas de cierre
salen más cortas y no calzan con el R6-A (§9.3), que mira el último «resuelto» del `audit_log`. Un ticket
cerrado directo antes del deploy quedó sin hora: cuenta como «con cierre sin hora» (§9.2).

---

## 4. Permisos

| Permiso | Rol default | Acción |
|---|---|---|
| `tickets.crear` | Aseo, Apoyo, Supervisora, Recepción, Admin | Crear ticket. v7.29: da también la lista de hoteles, piezas y áreas para reportar (`GET /api/tickets/para-reportar`, §7) |
| `tickets.ver_propios` | Aseo, Apoyo | Ver los suyos: los que tiene asignados y los sin responsable (para «Tomar»), y el detalle de los que levantó |
| `tickets.ver_todos` | Supervisora, Recepción, Admin | Ver y gestionar todos |
| `reportes.ver_tickets` | Admin | v7.29: Reportes → Operaciones → Tickets, su API y su Excel (§9) |
| `reportes.ver_tickets_personas` | Admin (los roles con `reportes.ver_supervisoras`) | v7.29: R5 y R6, «por persona», en pantalla y en el Excel (§9.3) |
| `reportes.recibir_tickets_correo` | Admin | v7.29: recibir el resumen de tickets por correo (§9.6) |

**Notas:**
- Admin tiene todos los permisos. El rol «Trabajador» se llama **Aseo** desde la v7.14.
- **Recepción** sí crea tickets y ve todos (`database/seeds/roles.php`).
- **Mantenimiento** no viene en la semilla: es un rol creado en Ajustes → Roles y Permisos. En producción
  tiene `tickets.crear`, `tickets.ver_propios` y `tickets.ver_todos`, más `tickets.aviso_mantencion` (§6.2).
- Los tres permisos de reportes parten solo en Admin (y `ver_tickets_personas` en los roles que ya ven los
  KPIs de las supervisoras); a los demás roles se les asignan a mano desde Ajustes, sin tocar código.
  `reportes.ver_tickets` va aparte de `reportes.ver` (RRHH y Toallas).

---

## 5. Flujo — crear ticket

### 5.1 Desde Home (botón "Reportar problema")

1. FAB o botón en Home (o «Reportar un problema» en la ficha de una pieza o un área, o «Nuevo» en Tickets)
   → modal «Reportar un problema».
2. Al abrir, el modal pide en paralelo `GET /api/tickets/para-reportar` (hoteles activos con sus piezas y
   áreas comunes activas, §7) y `GET /api/listas/ticket_tipo` (la clasificación que se ve al reportar, de
   cada hotel). Si alguno falla: «No pudimos cargar el formulario. Revisa tu señal.», con «Reintentar».
   Hasta la v7.28 usaba `/api/hoteles` y `/api/habitaciones`, que a Aseo, Apoyo y Mantenimiento les daban
   403 sin avisar: no podían elegir la pieza.
3. **Preguntas (v7.29, dec. 20)**, una a la vez:
   «¿En qué hotel?» → «¿En qué lugar?» → «¿Qué pieza?» / «¿Qué área?» (solo si el lugar lo pide) →
   «¿Dónde?» → «¿Qué pasó? (opcional)», junto con el comentario, las fotos y la prioridad.
   - Obligatorios: hotel, lugar (más la pieza o el área cuando el lugar la pide) y dónde. «Qué pasó» se
     marca y se desmarca con otro toque. Hasta la v7.28 era un solo «tipo de problema» de una lista plana
     (v7.4–v7.28), y hasta la v7.3 una descripción escrita.
   - «Pieza» y «Áreas comunes» salen solo si el hotel tiene alguna pieza o área disponible. Un lugar sin
     ningún «dónde» activo no se muestra.
   - Cualquiera que reporta puede elegir cualquier pieza o área activa del hotel. La PRUEBA aparece solo
     para quien tiene `habitaciones.ver_prueba`.
   - **Migas:** arriba va lo elegido, «Hotel › Pieza 410 › Inodoro» (la pieza o el área van en la misma
     miga que el lugar; un área se ve con su nombre). Tocar una miga vuelve a ese paso y borra lo que viene
     después: «Pieza 410» vuelve a «¿Qué pieza?» y, ahí, «Pieza» vuelve a «¿En qué lugar?».
   - **Buscador (dec. 22):** acotado al paso que se está viendo, sin distinguir tildes ni mayúsculas. Cada
     palabra escrita tiene que estar en la opción; primero va lo exacto, después lo que empieza así y al
     final lo que lo contiene. En «¿Qué pieza?» siempre está: se escribe el número y sugiere hasta 8
     («41» → 410, 411…), con teclado numérico si todas las piezas del hotel son números; si no hay, «No hay
     una pieza N en [hotel]. Revisa el número.». En los demás pasos aparece solo con más de 8 opciones
     («pas» → pasillos). No abre el teclado solo, y Enter elige solo si hay una coincidencia exacta y única.
   - **Precarga (dec. 19):** desde la ficha de una pieza vienen el hotel, «Pieza» y el número; desde la
     ficha de un área común, el hotel, «Áreas comunes» y el área; desde el Inicio del trabajador, la pieza en
     curso o, si no hay, la próxima pendiente. En los tres casos se parte en «¿Dónde?». Sin precarga se
     parte en «¿En qué hotel?» (nadie tiene un hotel fijo en su perfil). Si la pieza o el área ya no se
     puede elegir, el modal avisa «Esa pieza o área ya no está disponible para reportar. Elige dónde fue.» y
     parte en «¿En qué lugar?» de su hotel.
   - **Comentario** (opcional, máx. 500 caracteres): v7.9 (gerencia, 16/10/2026), para cualquier tipo,
     para que mantención sepa el detalle y llegue con lo necesario. Si lo escriben, es la `descripcion`
     del ticket (sin espacios en los bordes; más de 500 → 400 `COMENTARIO_MUY_LARGO`); si no, la
     descripción es el título. Se ve bajo el título en la bandeja y como «Comentario»
     en el detalle, y viaja a novedades con la descripción. Cuando la descripción es igual al título
     (tickets sin comentario) no se repite en pantalla. No se edita después de creado.
   - **Fotos** (opcional, máx. 3). Desde la v7.21 (reunión del 08/11/2026), «Tomar fotos» abre una cámara
     propia (`getUserMedia`, `views/componentes/camara-fotos.php`) que queda abierta: se sacan hasta 3
     seguidas y vuelven juntas con «Listo», con la X o al llegar al máximo (la X no descarta: para sacar una
     foto está la × de su miniatura). Antes, la cámara del teléfono (`<input capture>`) entregaba una foto y
     se cerraba. Las fotos salen comprimidas (lado mayor 1600 px, JPEG 0,8). Sin permiso o sin cámara, la
     misma pantalla ofrece la cámara del teléfono, una foto por toque; en un navegador sin `getUserMedia`
     queda el botón de antes. «Galería» sigue igual. Al pasar la app a segundo plano la cámara se suelta y
     se vuelve a abrir al volver.
   - **Prioridad** (solo con `tickets.editar_prioridad`; default normal).
4. POST `/api/tickets` (multipart) con `formulario=v729`, `hotel_id`, `tipo_id` (el «Qué pasó» si se
   eligió; si no, el «Dónde»), `habitacion_id` (si el lugar la pide), `comentario`, `prioridad`,
   `usuario_ids[]` (solo quien gestiona), `fotos[]` e `idempotency_key` → crea fila, estado `abierto`.
5. Se crea alerta P2 `ticket_nuevo` dirigida a usuarios con `tickets.ver_todos`.
6. El modal muestra la confirmación en su lugar: «¡Reporte enviado!», el número de ticket y, si
   alguna foto no se pudo subir, cuántas. Queda a la vista hasta que la persona toca «Listo»
   (antes era un aviso de 2,5 s que solo existía en `/tickets`: desde la pieza o el Inicio el modal
   se cerraba sin decir nada).

**Título (v7.29, dec. 21).** Lo arma el servidor (`TicketService::armarTitulo`) en el mismo orden que los
niveles, de lo grande a lo chico, separado por « · »: hotel · lugar · dónde · qué pasó.
- La pieza va con el nombre del lugar y su número; el área, con su nombre («Áreas comunes» no se escribe);
  los demás lugares, con su nombre.
- Sin «Qué pasó», el título termina en el «dónde».
- Ejemplos: «Hotel A · Pieza 410 · Inodoro · Fuga de agua», «Hotel B · Piscina · Luz o enchufe»,
  «Hotel A · Recepción · Puerta o cerradura».
- Tope de 184 caracteres (el 200 de las alertas y notificaciones menos el prefijo «Ticket urgente: »);
  fuera de eso, 400 `TITULO_INVALIDO`. Con esto el push de asignación, los avisos y Novedades dicen dónde
  fue. Renombrar una opción en Ajustes no cambia los títulos ya guardados.
- La **descripción** es el comentario si lo escribieron; si no, el mismo título.
- En la lista de Tickets, los tickets clasificados por hotel no repiten la línea hotel/pieza (ya va en el
  título); los de antes la conservan. La columna «Habitación» pasó a decir «Pieza» o «Área común».

**Validación del lugar (`TicketService::validarLugar`, la misma para la pantalla y el copilot).**
- El hotel existe y está activo.
- La pieza o el área, si viene, es de ese hotel y está activa (sin la PRUEBA si la persona no tiene
  `habitaciones.ver_prueba`).
- Con clasificación: la opción es de la lista de ESE hotel y se ve al reportar, y calza con el lugar
  («Pieza» pide una pieza, «Áreas comunes» un área, los demás ninguna).

Errores: 400 `OPCION_REQUERIDA` (falta el tipo), 400 `OPCION_INVALIDA` (la opción ya no está), 400
`NIVEL_INCOMPLETO` (se mandó solo el lugar), 400 `PIEZA_REQUERIDA` / `AREA_REQUERIDA`, y 404
`LUGAR_INVALIDO` («Ese lugar ya no está disponible. Elige de nuevo.»), con un solo texto para no revelar
qué existe. Ante cualquiera de ellos el modal recarga la lista solo y vuelve a «¿En qué lugar?» (o a
«¿En qué hotel?» si el hotel ya no está), con el aviso «La lista cambió mientras elegías. Elige de nuevo
dónde fue: tu comentario y tus fotos se mantienen.».

**Pantalla abierta antes del deploy (T14).** Un POST sin `formulario=v729` viene del formulario viejo y
recibe 409 `FORMULARIO_DESACTUALIZADO`, «La app se actualizó. Recarga la página para reportar.»: así no
termina en errores sin salida con la lista nueva.

**Envío con mala señal (v6.14).** Cada reporte lleva una `idempotency_key` que se genera al primer
intento y se reusa en los reintentos: si la respuesta se perdió pero el ticket sí se creó, el
servidor devuelve ese mismo ticket en vez de duplicarlo. El envío tiene un plazo de 60 s (a los
10 s avisa que la señal está lenta); si se cumple, el botón pasa a «Reintentar». Mientras envía el
modal no se cierra, y no deja enviar mientras se procesa una foto.

v7.29: el reintento se reconoce ANTES de validar. Si la lista cambió entre medio, igual recibe el ticket ya
creado, y un error de validación no gasta la clave. Un reintento no vuelve a mandar el ticket a Novedades.
Una clave que es de un ticket de otra persona se ignora: se crea uno nuevo, sin clave. Cambiar lo elegido
después de un envío sin confirmar es otro reporte, con clave nueva.

### 5.2 Desde copilot

Tool `crear_ticket(hotel_id, titulo, descripcion, prioridad, habitacion_id)` — mismo efecto, con su propio
título. v7.29: pasa por la misma validación del lugar (hotel activo; pieza o área del hotel, activa y sin la
PRUEBA sin permiso) y el mismo tope de título, pero no clasifica: queda con `tipo_id` NULL y en los reportes
sale como «(sin clasificar)» (§9.2).

---

## 6. Flujo — gestión

### 6.1 Supervisora / Admin ven bandeja de tickets

GET `/api/tickets?estado=abierto` — lista ordenada por prioridad desc + fecha asc.

Acciones:
- **Tomar** → solo en tickets sin responsable: se autoasigna y pasa a `en_progreso`.
- **Asignar responsables** → uno o varios (o un grupo completo con los atajos). Reemplaza la lista
  completa en `tickets_asignados`; `asignado_a` conserva al principal si sigue en la lista. Cualquiera
  de los responsables puede pasar el ticket a `en_progreso` o `resuelto` (v6.5), solo mientras está
  pendiente (v7.29). Supervisora y Recepción solo pueden **agregar** personas de Aseo
  (`tickets.asignar_a_cualquier_perfil` es de Admin);
  los responsables que ya estaban se conservan, y los que quedaron inactivos se quitan al guardar.
- **Marcar resuelto** → estado `resuelto`, `resuelto_at` = la hora actual (también al volver a resolver un
  ticket reabierto, §3).
- **Cerrar** → estado `cerrado`, desde `resuelto` o directo desde un pendiente (no exige pasar por
  resuelto). Desde resuelto conserva su `resuelto_at`; directo, lo fija con la hora actual (§3). Fotos y comentario opcionales (v7.19, máx. 500 caracteres): el comentario queda en el historial. Volver a cerrar un ticket cerrado no da error y no repite el comentario. Fotos de cierre (máx. 3): desde la v7.21, «Tomar fotos» (la misma cámara propia del §5.1) y «Galería»; sin cámara propia queda «Agregar foto», como antes.
- **Comentar** (v7.19, reunión del 08/11/2026) → una respuesta de la lista `ticket_respuesta`, un texto de hasta 500 caracteres o ambos, guardados como «Respuesta: texto». Tocar de nuevo la respuesta elegida la quita.
- **Reabrir** → estado `abierto`, solo desde `resuelto`, y limpia `resuelto_at`. Un ticket cerrado no se
  reabre: cualquier cambio de estado da 409 `TICKET_CERRADO` (§3).

### 6.2 Notificaciones

- Al crear ticket → alerta P2 a supervisores/admin.
- Al cambiar estado → sin alerta nueva (solo refleja en bandejas).
- Al resolver o cerrar el ticket → resuelve la alerta P2 original (si aún activa).

**v7.29: los avisos dicen dónde fue.** El título ya trae hotel, lugar y problema (§5.1), y el texto dice
dónde: la alerta P2 «[Nombre] levantó un ticket en la pieza 410 (Hotel A).» y el aviso a mantención
«[Nombre] lo levantó en la pieza 410 (Hotel A). Todavía no tiene responsable.». Un área común sale como
«el área Piscina (Hotel B)» y un ticket sin pieza ni área, solo con el hotel.

**v7.22 (reunión del 08/11/2026; decisiones de Nicolás, 10/11/2026).** Push + campanita, salvo para los
tickets de la habitación de prueba. Si un aviso falla, se registra y el ticket sigue igual.

- **Supervisores de cada persona.** En la ficha de cada persona (Usuarios → «Supervisores») se eligen uno
  o varios (tabla `usuarios_supervisores`; editar pide `usuarios.editar`). Solo se puede elegir a alguien
  activo con `usuarios.ser_supervisor`: hoy Admin y Supervisora; si aparece otra jefatura, se le da el
  permiso en Ajustes sin tocar código (Nicolás, 10/11/2026). Para abrir el ticket del aviso, ese rol necesita
  además `tickets.ver_todos`. El permiso se vuelve a mirar al avisar, por si lo perdió. Nadie es su propio
  supervisor. Al subir la v7.22, las supervisoras quedaron como supervisoras de cada persona activa de Aseo
  (pedido de Nicolás).
- **Al asignar** (al crear o después): le llega a cada persona recién asignada (`ticket_asignado`, como
  antes) y a sus supervisores (`ticket_supervisado`: «Ticket asignado a Ana y Berta», uno por supervisor).
  No le llega a quien asignó ni a un supervisor que también quedó como responsable. Tomar un ticket uno
  mismo («Tomar») no avisa a nadie. Volver a guardar la misma lista no repite avisos.
- **Mantención** es quien tiene `tickets.aviso_mantencion` (en producción, el rol Mantenimiento), sin
  mirar nombres de rol:
  - **Ticket nuevo sin responsable** → aviso a toda mantención, salvo a quien lo levantó (`ticket_nuevo`).
    Si se creó con responsables, no: avisa la asignación.
  - **Barra arriba de cada pantalla** con «Tienes N trabajos abiertos · M tickets sin responsable»
    (abiertos y en progreso; los suyos son los que tiene asignados). Lleva a Tickets y desaparece sola
    cuando los dos llegan a 0. Va dentro del contenido, no fija sobre la pantalla: así no tapa el
    encabezado de cada página.
  - **Recordatorio de la mañana** (cron `sync-cloudbeds.php`, de 08:00 a 12:00): una vez por persona y
    día, solo si tiene algo pendiente (`tickets_pendientes`).
  - El atajo **«+ Todo Mantenimiento»** al asignar elige a quienes tienen el permiso (el servidor los marca
    con `aviso_mantencion` en `usuarios-asignables`).

---

## 7. Endpoints

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| POST | `/api/tickets` | `tickets.crear` | Crear. v7.29: multipart con `formulario=v729`, `hotel_id`, `tipo_id`, `habitacion_id`, `comentario`, `prioridad`, `usuario_ids[]`, `fotos[]` e `idempotency_key`; el reintento se reconoce antes de validar. Errores en §5.1 |
| GET | `/api/tickets/para-reportar` | `tickets.crear` | v7.29 (dec. 18): `{ hoteles: [{id, nombre}], piezas: [{id, hotel_id, numero}], areas: [{id, hotel_id, nombre}] }` de los hoteles activos y sus piezas y áreas activas, en orden natural. Solo números y nombres: nada del huésped, ni fechas, ni estado. La PRUEBA, solo con `habitaciones.ver_prueba` |
| GET | `/api/listas/ticket_tipo` | sesión | La clasificación que se ve al reportar, de cada hotel (la usa el modal). Editarla pide `listas.editar` (ver [ajustes.md](ajustes.md) §2.3.1) |
| GET | `/api/tickets` | `tickets.ver_todos` o `tickets.ver_propios` | Con `ver_todos`, todos (query: `estado`, `hotel`, `alcance` = `sin_asignar` o `mios`); con solo `ver_propios`, los asignados a mí o, con `alcance=sin_asignar`, los sin responsable |
| GET | `/api/tickets/{id}` | propietario, responsable o `tickets.ver_todos` | Detalle. v7.29 (dec. 32): con los mismos campos que la fila de la lista (quién lo reportó, hotel, pieza o área, responsable) |
| PUT | `/api/tickets/{id}/asignar` | `tickets.ver_todos` | `{ "usuario_id": N }` |
| PUT | `/api/tickets/{id}/estado` | `tickets.ver_todos` (o responsable, §3) | `{ "estado": "..." }`. Reglas y 409 `TICKET_CERRADO` en §3 |
| GET | `/api/reportes/tickets` | `reportes.ver_tickets` | v7.29: Reportes → Operaciones → Tickets. Query: `desde`, `hasta`, `hotel` y la clasificación en cascada `lugar`, `donde`, `que_paso` (claves). `por_persona` solo con `reportes.ver_tickets_personas` (si no, null). Ver §9 |
| GET | `/api/reportes/tickets/exportar` | `reportes.ver_tickets` | v7.29: el mismo reporte en Excel, `tickets_<desde>_<hasta>.xlsx` (§9.5) |

---

## 8. Referencias cruzadas

- [alertas-predictivas.md](alertas-predictivas.md) §3.6 — P2 `ticket_nuevo`
- [database-schema.sql](database-schema.sql) — tabla `tickets`
- [roles-permisos.md](roles-permisos.md) §2.5 y §2.11
- [home-trabajador.md](home-trabajador.md), [home-supervisora.md](home-supervisora.md) — UI
- [ajustes.md](ajustes.md) §2.3.1 — editor de la clasificación de problemas por hotel
- [api-endpoints.md](api-endpoints.md) §10 y §18 — endpoints de tickets y de Reportes
- [privacidad.md](privacidad.md) — qué datos de personas salen en los reportes y en los correos

---

## 9. Reportes de tickets (v7.29)

Reportes → Operaciones → pestaña **Tickets** (pedido de la jefatura, noviembre de 2026). Pantalla en
`views/componentes/reportes-tickets.php`; cálculo en `src/Services/TicketsReporteService.php`, que es la
única definición para la pantalla, el Excel y el correo.

### 9.1 Permisos

| Permiso | Qué abre |
|---|---|
| `reportes.ver_tickets` | La pestaña Tickets, `GET /api/reportes/tickets` y su Excel. Va aparte de `reportes.ver`: Toallas sigue con `reportes.ver`. Con cualquiera de los dos se ve Reportes en el menú |
| `reportes.ver_tickets_personas` | R5 y R6 («por persona»), en pantalla y en el Excel. Sin él el servidor ni los calcula (`por_persona = null`) y el Excel no lleva esas hojas |
| `reportes.recibir_tickets_correo` | Recibir el resumen por correo (§9.6) |

Los tres parten en Admin (§4); al resto se le asignan a mano en Ajustes → Roles y Permisos.

### 9.2 Definiciones

- **Período:** los tickets **creados** entre «desde» y «hasta», en días de Chile. El período termina hoy:
  un «hasta» futuro se corta a hoy.
- **Con cierre** = `resuelto` o `cerrado`; **pendiente** = `abierto` o `en_progreso`.
- **Horas de cierre** = `resuelto_at − created_at`, solo si el ticket HOY tiene cierre (el `resuelto_at`
  viejo de un reabierto no cuenta). **Con cierre sin hora**: con cierre y sin `resuelto_at` (los cerrados
  directo antes de la v7.29); no entran en el promedio y salen como aviso. Sin SLA.
- **1.ª respuesta** (dec. 8, sin columna nueva): lo primero que ocurra entre un comentario de alguien
  distinto de quien lo reportó y la primera salida de «abierto» (`audit_log`, `ticket.cambiar_estado` con
  `desde = abierto`). Asignar no cuenta. **Sin respuesta** = ninguna de las dos. No va por persona ni lleva
  SLA.
- Cada promedio de horas va con su **n** (cuántos tickets lo forman).
- **La PRUEBA queda fuera** de todo: cifras, opciones de los filtros, «Últimos 30 días», por persona y
  correos.
- El reporte **nunca lee** el título ni la descripción de un ticket: todo sale de `tipo_id`, `hotel_id` y
  `habitacion_id`.
- **Agrupación por nombre (dec. 14):** cada hotel tiene su lista, así que al juntar hoteles las opciones se
  suman por **nombre**, sin tildes, mayúsculas ni espacios de más («Pieza › Inodoro» de todos los hoteles es
  una fila). Si un hotel renombra un lugar común, ese lugar sale como fila aparte. El nombre que se muestra
  es el del primer hotel que lo tiene.
- **Filas especiales**, siempre después de las opciones de las listas y en este orden:
  - «Clasificación anterior»: los tickets de la lista plana de antes (v7.4–v7.28); su opción vieja va como
    «Dónde»;
  - «(sin clasificar)»: `tipo_id` NULL (los del copilot y los anteriores a la v7.4);
  - «(sin detalle)»: los tickets que terminan en el «Dónde», sin «Qué pasó».
- **Filtros:** fechas (con los atajos de Reportes → Operaciones), hotel y la clasificación en cascada,
  Lugar › Dónde › Qué pasó, por clave. El servidor también aplica la cascada: un Dónde sin Lugar, un Qué
  pasó sin Dónde o una clave que no existe se ignoran, y vuelven normalizados en `filtros`. Las opciones
  son las que se ven al reportar más las que tienen tickets aunque estén apagadas. No hay vista «por qué
  pasó» (dec. 12): para los totales cruzados está la hoja Datos del Excel.
- **Hoteles del reporte:** los activos y los que tienen tickets en el período; con un hotel elegido, solo
  ese.

### 9.3 Los reportes (R1–R10)

| | Reporte | Qué muestra |
|---|---|---|
| R1 | Resumen | Tickets creados, primer y último día con tickets, cuántos por estado (con %), y **«Pendientes sin responsable hoy»**: foto de hoy, sin período (sí sigue el hotel y la clasificación). Avisos: con cierre sin hora, en «Clasificación anterior», sin clasificar y sin pieza ni área |
| R2 | Por hotel | Por hotel y total: creados, con cierre, pendientes, % con cierre, horas promedio de cierre (n), horas promedio a la 1.ª respuesta (n), sin respuesta y con cierre sin hora |
| R3 | Por lugar | Lugar › Dónde › Qué pasó con las cifras de R2 y el % del nivel de arriba, de mayor a menor; las filas especiales al final |
| R4 | Hotel × lugar | Matriz de hoteles por el nivel que sigue al filtro (sin filtro, Lugar; con Lugar, Dónde; con Dónde, Qué pasó): tickets y horas de cierre. Una celda con menos cierres que la muestra mínima dice «pocos datos» y no muestra horas |
| R5 | Quién reporta | Personas, de mayor a menor: tickets que levantaron en el período y su %. Solo con `ver_tickets_personas` |
| R6-A | Quién marcó resuelto | Por ticket, el «resuelto» **vigente** del `audit_log`: el último, sin otro «resuelto» ni una reapertura después. Entra por la fecha de ese evento (dentro del período) y solo si el ticket HOY tiene cierre. Horas desde la **creación** del ticket (promedio y máximo) y «pocos datos» bajo la muestra mínima. Sin usuario = «Sistema». Un ticket reabierto y todavía pendiente no suma a nadie; si otra persona lo resuelve después, suma a esa persona (dec. 27). Debajo, la línea **«N cerrados sin marcar resuelto»**: cerrados en el período (por `resuelto_at`) sin un «resuelto» vigente, para que el total cuadre con el Resumen. Solo con `ver_tickets_personas` |
| R6-B | Pendientes por responsable | Foto de hoy, sin período. Responsable = `asignado_a` o una fila de `tickets_asignados` (un ticket con dos responsables cuenta para los dos). Pendientes, días promedio desde la creación y días del más antiguo (días de Chile). **«Sin responsable»** va aparte y es la misma cifra de R1. Solo con `ver_tickets_personas` |
| R7 | Por día | Cada día de Chile del período, con ceros, y el desglose por hotel |
| R8 | Mes calendario | El atajo «Mes calendario» de Reportes → Operaciones: se elige un mes y el período va del día 1 al último día (el mes en curso, hasta hoy). Activa la regla de §9.4 |
| R9 | Comparativo | El período contra el anterior (§9.4), en Lugar y Dónde más el total: tickets de cada uno, tickets por día, variación y marca. Debajo, la serie por semana de lunes a domingo (la primera y la última pueden quedar cortadas). Si el período anterior tiene tickets en «Clasificación anterior», avisa «El período anterior tiene N tickets en «Clasificación anterior»» (dec. 11) |
| R10 | Por pieza o área | Piezas y áreas con tickets en el período, de más a menos: tickets, **«Últimos 30 días»**, el dónde más frecuente, cuántos dónde distintos, primero, último y **«Reincidente»** (al menos la muestra mínima en el período). También cuántas piezas tienen 1, 2, 3, 4 o 5+ tickets. Aparte, **«Sin pieza ni área»**, por lugar |

**«Últimos 30 días» de R10 (dec. 28):** cuenta los tickets de esa pieza o área desde hoy−29 hasta hoy, en
días de Chile (la misma ventana del atajo «Últimos 30 días»). Respeta el hotel y la clasificación e ignora
solo el período. No agrega filas ni cambia el orden, y «Reincidente» sigue usando el período. Va también en
«Sin pieza ni área». En pantalla el encabezado dice «hasta hoy, no sigue el período».

### 9.4 Comparativo: mes calendario, alza y muestra mínima

- **Período anterior** (`TicketsReporteService::periodoAnterior`, la misma regla en pantalla y en el
  correo): si el período es un **mes calendario** (empieza el día 1 y termina el último día de ese mes, o
  termina hoy dentro de ese mes) se compara con el **mes anterior completo**. Si no, con el período del
  mismo largo justo antes.
- La **variación** se calcula sobre **tickets por día**, para comparar meses de distinto largo y el mes en
  curso.
- **«▲ Alza»** cuando la variación llega al umbral (por defecto +50 %) y el período anterior tiene al menos
  la **muestra mínima** (por defecto 5) en esa fila. Con menos, la fila dice **«sin base para comparar»**,
  sin variación ni marca (dec. 10 y 11).
- El umbral y la muestra mínima se editan en Ajustes → Alertas (`reportes_tickets_alza_pct` y
  `reportes_tickets_min_muestra` en `AlertasService::CONFIG_DEFAULTS`, permiso
  `alertas.configurar_umbrales`, sin SQL). La misma muestra mínima rige los «pocos datos» de R4 y R6-A y el
  «Reincidente» de R10.

### 9.5 Excel

`GET /api/reportes/tickets/exportar` con los mismos filtros. Hojas:
- **Resumen:** período, hotel, clasificación, R1 y R2.
- **Por lugar:** R3, con subtotales por Lugar y por Dónde.
- **Hotel x lugar:** R4, una fila por hotel y columna.
- **Por día:** R7.
- **Comparativo:** R9 y su serie por semana.
- **Por pieza o área:** R10 y «Sin pieza ni área». La columna se titula «Últimos 30 días (al DD/MM/AAAA)».
- **Quién reporta** y **Por persona:** R5 y R6, solo con `reportes.ver_tickets_personas`.
- **Datos:** una fila por ticket, con N°, fecha, hora, hotel, Lugar, pieza o área, Dónde, Qué pasó
  (una columna por nivel), estado, prioridad, horas a la 1.ª respuesta y horas de cierre. Sin título, sin
  descripción y sin nombres de personas.

### 9.6 Resumen por correo

- **Semanal:** los lunes desde las 08:00, sobre lunes a domingo de la semana anterior. **Mensual:** el día
  1 desde las 08:00, sobre el mes anterior. Un lunes que es día 1 salen los dos (dec. 9).
- A quienes tienen `reportes.recibir_tickets_correo`, están activos y tienen correo. Asunto: «Tickets de la
  semana DD/MM al DD/MM: N» o «Tickets de [mes]: N».
- **Contenido:** todos los hoteles y sin filtros. Las cifras de R1 (tickets, con cierre, pendientes y sin
  responsable hoy, con sus avisos), R2 por hotel, R3 por lugar (solo lo que tuvo tickets) y el comparativo
  con la marca de alza (los lugares y, debajo, solo los dónde con alza), más el aviso de «Clasificación
  anterior» y el botón «Ver los reportes de tickets», que lleva a la pestaña. **Sin nombres de personas y
  sin adjunto.** Plantilla en `EmailService::enviarResumenTickets`.
- **Cuándo corre:** en cada tick de `scripts/sync-cloudbeds.php` (`enviarResumenesSiToca`). Las marcas van
  en `cloudbeds_config`: `tickets_correo_semana` (el lunes de la última semana enviada) y
  `tickets_correo_mes` (el último mes enviado, AAAA-MM). Solo sale el período más reciente ya «debido», sin
  acumular atrasados: un lunes sin tick sale el martes. La primera pasada crea la marca **sin enviar**, así
  que el deploy no dispara correos. Dos ticks cruzados no duplican: envía solo el que logra mover la marca.
  Una falla de envío, o el correo sin configurar, queda en el log de la app y no se reintenta.

### 9.7 Depende de que el `audit_log` no se purgue

La **1.ª respuesta** (la salida de «abierto») y **R6-A** leen el `audit_log` (`ticket.cambiar_estado`). Si
se purgara (`AUDIT_RETENTION_DAYS` > 0 en `scripts/cleanup-retention.php`), los tickets viejos quedarían
sin esa parte de la 1.ª respuesta y sin quién los resolvió (pasarían a «cerrados sin marcar resuelto»). Hoy
es `AUDIT_RETENTION_DAYS=0` (nunca se borra) y así tiene que seguir. Las búsquedas dependen además del
formato fijo de los detalles de `Logger::audit` (`{"desde":"…","hasta":"…"}`).
