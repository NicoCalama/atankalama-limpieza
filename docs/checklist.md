# Checklist — templates, ejecución y persistencia tap-a-tap

**Versión:** 1.0 — 2026-04-14

Documenta los templates de checklist por tipo de habitación, la ejecución por el trabajador con persistencia inmediata de cada marca, y el manejo de offline.

---

## 1. Modelo conceptual

- **Template**: conjunto ordenado de items por tipo de habitación. Editable por Admin.
- **Ejecución**: instancia concreta de un template para una habitación asignada, en un momento dado. Una ejecución = una limpieza.
- **Items de la ejecución**: estado marcado/desmarcado de cada item del template al momento de la ejecución.

Una habitación puede tener múltiples ejecuciones a lo largo del tiempo (una por ciclo de limpieza).

---

## 2. Templates

### 2.1 Estructura

- Un template = N items ordenados.
- Cada item: `orden`, `descripcion`, `obligatorio` (default true), `creditos` (peso, default 1), `es_cambio_sabanas` (ítem de sábanas: solo aparece en las limpiezas que llevan cambio de sábanas, §3.9).
- Items `obligatorio=0` son opcionales (no bloquean el botón "habitación terminada", pero siguen siendo marcables) y **no otorgan créditos** (el peso `creditos` solo cuenta si el item es obligatorio; ver [creditos-rework.md](creditos-rework.md)).

### 2.2 Ejemplos (MVP seed)

**Template "Habitación doble estándar":**
1. Retirar ropa de cama usada
2. Limpiar y desinfectar baño completo
3. Reponer toallas
4. Hacer cama con sábanas limpias
5. Aspirar alfombra y pisos
6. Limpiar superficies (mesa de noche, escritorio)
7. Reponer amenities (shampoo, jabón, etc.)
8. Vaciar basureros
9. Revisar iluminación y aire
10. Inspección final

### 2.3 Edición (requiere `checklists.editar`) — IMPLEMENTADO

Admin edita desde **Ajustes → Checklists** (`/ajustes/checklists`, `ChecklistService::editarTemplate`):
- Reordenar items (botones subir/bajar).
- Editar descripción.
- Toggle `obligatorio`.
- Fijar el **peso de créditos** por item (input visible solo en items obligatorios; ver [creditos-rework.md](creditos-rework.md)).
- Toggle `es_cambio_sabanas` («Sábanas»): el ítem solo aparece en las limpiezas que llevan cambio de sábanas (§3.9).
- Agregar items nuevos.
- Quitar un item → simplemente no viaja en la versión nueva; el item viejo queda intacto en su versión.

Solo se editan acá los templates de **tipo** (piezas de huésped); los de **espacio** (áreas comunes, `habitacion_id != NULL`) se editan desde `/espacios`.

### 2.4 Versionado — copy-on-write (plan.md §8.6) — IMPLEMENTADO

**Guardar nunca modifica lo que ya existe.** Cada edición inserta una fila nueva en `checklists_template` —la `v(N+1)` de la misma raíz— con **todos** los items como filas nuevas, y deja la versión anterior en `activo=0`. Una raíz = un checklist a lo largo del tiempo; la agrupa `raiz_id` (en la v1 es igual al propio `id`) y `version` la numera.

Por qué, y no in-place: `ReportesService` suma `items_checklist.creditos` con un JOIN **en vivo** contra la tabla. Mientras los items se editaban in-place, cambiarle el peso o el `obligatorio` a un item **reescribía los KPIs de meses ya cerrados** — el puntaje que un trabajador sacó en junio se movía solo. Con copy-on-write cada ejecución sigue apuntando a los items tal como eran cuando se limpió.

Consecuencias:
- **Una limpieza en curso termina con la versión con la que empezó.** La ejecución queda clavada a su `template_id`: no le desaparecen items a mitad de camino ni le aparecen nuevos sin marcar. Las limpiezas que empiecen después usan la versión nueva.
- **El `template_id` cambia en cada guardado**, y los `id` de los items también. El `PUT` devuelve `{template_id, version}` y la UI recarga la lista; ningún cliente debe reusar los ids viejos.
- **Historial navegable:** el botón *Historial* de cada tarjeta lista las versiones (vigente + anteriores) con fecha, autor, cantidad de items y créditos, y permite ver los items de una versión vieja **en solo lectura** (`GET /api/checklists/templates/{id}/historial`, permiso `checklists.ver`). Restaurar una versión anterior no está implementado: si hace falta, se re-edita a mano y sale una versión nueva.
- Nada se borra nunca (FK RESTRICT desde `ejecuciones_items`).
- **Guardar sobre una versión que ya no es la vigente** (dos pestañas, dos admins) responde **409 `VERSION_DESACTUALIZADA`** y no pisa nada. Pasa en dos casos: la versión abierta ya está inactiva, o dos guardados simultáneos chocan contra el `UNIQUE (raiz_id, version)` — el segundo no escribe nada y recibe el mismo error. La UI cierra el editor y recarga la lista; reintentar sobre el id viejo daría 409 para siempre.

### 2.5 Efecto sobre la herencia de la re-limpieza

Cuando una pieza vuelve a limpiarse tras un **rechazo**, la ejecución nueva hereda los ítems que el auditor NO objetó, con su `marcado_por` original (ver [creditos-rework.md](creditos-rework.md)). Con el versionado, el intento viejo apunta a los ítems de **su** versión y la re-limpieza corre con los de la vigente: ids distintos. Por eso el emparejamiento es **por descripción**, con dos reglas:

- **Solo entre versiones de la misma raíz.** Si a la habitación le cambiaron el tipo en el medio, no se hereda nada: dos checklists distintos pueden compartir el texto "Limpiar baño" sin ser el mismo trabajo.
- **Un ítem renombrado no se hereda** y hay que remarcarlo. Si le cambiaste el texto, es otro ítem.

Sin esto, la herencia daba **cero ítems en silencio**: el segundo trabajador remarcaba todo y se quedaba con los créditos del primero.

Las **áreas comunes** quedan fuera de este esquema por ahora: `EspacioService::editar` da de baja sus items e inserta filas nuevas, así que sus históricos tampoco se pisan, pero sus versiones no son navegables. Unificar es pendiente.

### 2.6 Tipo real, override por hotel y red anti-500 — IMPLEMENTADO

**El tipo de una pieza es su `roomTypeName` real de Cloudbeds, no `maxGuests`.** El import de inventario (`InventarioImportService`) crea un `tipos_habitacion` por cada `roomTypeName` (get-or-create por nombre) y, apenas nace un tipo, le crea su **checklist default compartido** (los items canónicos de `database/seeds/checklists.php`). Así dos piezas de igual capacidad pero limpieza distinta tienen checklists distintos. `roomTypeName` es `UNIQUE` global: si ambos hoteles tienen "Premium triple", comparten un tipo.

**Cadena de resolución** (`ChecklistService::templateParaHabitacion` → `templateParaTipo`):

1. Template propio del **espacio** (área común, `habitacion_id != NULL`).
2. **Override del hotel** — solo si el toggle `tipos_checklist_por_hotel` está activo: `checklists_template` con ese `tipo_habitacion_id` + `hotel_id` de la pieza.
3. **Checklist compartido del tipo** (`hotel_id IS NULL`).
4. **Red anti-500**: si el tipo aún no tiene ningún checklist (p.ej. detectado en Cloudbeds pero todavía sin importar), `iniciarEjecucion` crea el default compartido al vuelo y sigue. Nunca lanza `TEMPLATE_NO_ENCONTRADO` para una pieza de huésped.

**Override por hotel (toggle en Ajustes → Checklists).** Por defecto **apagado**: todos los hoteles comparten el checklist del tipo. Al activarlo aparece un selector de hotel; editar un tipo bajo el ámbito de un hotel **crea/actualiza el override de ESE hotel** (`checklists_template.hotel_id = ese hotel`), sin tocar el compartido. Un hotel sin override **hereda** el compartido (la tarjeta sale marcada "Usa el compartido"). El toggle es **no-destructivo**: apagarlo hace que la resolución ignore los overrides y todos vuelvan al compartido; los overrides quedan guardados y reviven si se reactiva. Cada override es su propia raíz de versionado copy-on-write (§2.4).

Guardar bajo un hotel viaja con `hotel_codigo` en el `PUT`; el flag vive en `cloudbeds_config` (`tipos_checklist_por_hotel`), se lee con `ChecklistService::tiposPorHotelActivo()` y se cambia con `PUT /api/checklists/config`.

> **Nota de migración.** Re-tipar de los baldes viejos (`maxGuests`) a los `roomTypeName` reales no rompe el histórico: cada `ejecuciones_checklist` guarda su `template_id` en snapshot y los reportes no agrupan por tipo. Pero la **primera** corrida del import re-tipa todas las piezas; hay que correr el import (aplicar) en el deploy **antes** de que el chequeo diario de inventario levante una alerta con 150 "Cambio". Ver deploy runbook.

---

## 3. Ejecución — flujo del trabajador

### 3.1 Inicio

Cuando el trabajador abre una habitación desde su Home:

1. Si `habitacion.estado == 'sucia'` + no hay ejecución previa → POST `/api/habitaciones/{id}/iniciar` crea `ejecuciones_checklist` con `estado='en_progreso'`, `timestamp_inicio=now`. Habitación pasa a `en_progreso`.
2. Si ya existe ejecución `en_progreso` para esa habitación/asignación → la reanuda (muestra checks ya marcados).
3. Si esa ejecución existe pero la habitación **ya no está** `en_progreso` (la sacaron por «Marcar sucia», «Sin aseo» o el sync de Cloudbeds), la ejecución está **vencida**: se borra (queda `checklist.descartar_vencida` en `audit_log`) y se sigue como en el caso 1. Una ejecución vencida no cuenta para el candado, no es la "habitación actual" y no se puede saltar.

**Candado "una habitación a la vez":** el trabajador no puede iniciar una habitación
nueva mientras tenga **otra** en progreso. En ese caso `iniciar` responde `409`
con código `YA_TIENE_HABITACION_EN_PROGRESO`. Reanudar la misma habitación siempre
se permite (es el caso 2). Esto obliga a cerrar cada habitación antes de pasar a la
siguiente y evita que el trabajador acepte todo en lote. La única forma de soltar la
habitación actual sin terminarla es la válvula de escape (§3.6).

### 3.6 Válvula de escape — "No puedo terminar ahora"

Si el trabajador no puede terminar la habitación actual (huésped no salió, falta un
insumo, requiere mantención), toca **"No puedo terminar esta ahora"** en el detalle,
elige un motivo y confirma → `POST /api/habitaciones/{id}/saltar` con `{ opcion_id }`.

Desde la v7.3 (gerencia, 10/10/2026: sin cuadros de texto) los motivos son la lista
«saltar» de Ajustes → Checklists y listas (opciones iniciales: «Huésped no ha salido»,
«Falta un insumo», «Requiere mantención», «Otro»); ya no hay texto libre con «Otro».
Sin `opcion_id`: 400 `OPCION_REQUERIDA`; opción desactivada: 400 `OPCION_INVALIDA`.
Ningún motivo cambia lo que hace el salto: todos siguen el mismo camino.

El backend:
- Descarta la ejecución en progreso (el progreso parcial se pierde; al retomar se
  empieza de cero) y libera el candado de §3.1.
- Devuelve la habitación a estado `sucia`.
- La manda **al final de la cola** del trabajador (reaparece más tarde en el turno).
- Levanta una alerta **P2 `habitacion_saltada`** a la supervisora, con el motivo. El
  trabajador nunca ve esta alerta.
- Registra el salto en `audit_log` (`accion='checklist.saltar'`, con el motivo).

### 3.2 Persistencia tap-a-tap

Cada tap en un item dispara inmediatamente:

`PUT /api/ejecuciones/{ejecucion_id}/items/{item_id}`
```json
{ "marcado": true }
```

Respuesta:
```json
{ "ok": true, "data": { "progreso": { "marcados": 7, "total": 10, "porcentaje": 70 } } }
```

- Se hace `INSERT OR REPLACE` en `ejecuciones_items` (UNIQUE por `(ejecucion_id, item_id)`).
- NO se espera respuesta para animar el check en UI (optimistic update). Si falla, se revierte.
- Logging: cada tap va a `audit_log` con `accion='checklist.marcar_item'` (o `desmarcar`). Útil para detectar patrones anómalos.

### 3.3 Offline

Si `navigator.onLine === false` o el PUT falla por red:

1. El check se guarda en **cola local** (`localStorage` key `checklist_queue_{ejecucion_id}`).
2. Cuando vuelve conexión (evento `online` del browser), la cola se procesa en orden.
3. Mientras haya items en cola: badge visual "Sincronizando X items..." en el top de la pantalla.
4. Si un item falla definitivamente (ej. 500 repetido) tras 3 reintentos → mostrar banner rojo "Algunos cambios no se guardaron. Intenta más tarde o contacta soporte.".

Estructura de item en cola:
```json
{ "ejecucion_id": 42, "item_id": 3, "marcado": true, "timestamp_local": "2026-04-14T09:23:15.123Z" }
```

Cuando el PUT se procesa con éxito, se elimina de la cola.

### 3.4 Reanudar tras cerrar app

Si el trabajador cierra la app y vuelve a entrar:
- Su Home muestra la habitación como "Continuar" (no "Iniciar").
- Al abrirla, GET `/api/ejecuciones/{id}` trae el estado actual de cada item.
- Los items en la cola local tienen prioridad (optimismo local) hasta que el sync los confirme.

### 3.5 Botón "Habitación terminada"

- **Deshabilitado** mientras haya items obligatorios sin marcar.
- **Habilitado** cuando el porcentaje de items obligatorios marcados == 100%.
- Items opcionales no cuentan para este gate (pero sí se muestran en UI).
- **Sin tiempo mínimo** desde que se empezó (v7.10, decisión de Nicolás del 18/10/2026). Hasta la v7.9
  había que esperar 3 min (antifraude, con cuenta regresiva «Puedes terminar en m:ss» en el botón y
  `409 DELAY_MINIMO` en el backend), y desde la v7.6 cada área común podía tener su propio mínimo.

Al tocarlo:
- **Sin ventana de confirmación** (v7.10.1, pedido de Nicolás del 18/10/2026): termina al tiro. Hasta la v7.10
  salía «¿Habitación terminada? … Pasará a inspección y no podrás editarla.» con Cancelar / Confirmar.
- POST `/api/habitaciones/{id}/completar`:
  - Valida 100% obligatorios marcados (backend también, no solo frontend).
  - Setea `ejecuciones_checklist.estado='completada'`, `timestamp_fin=now`.
  - Setea `habitaciones.estado='completada_pendiente_auditoria'`.
  - Las dos escrituras van en una sola transacción: si la habitación ya no está `en_progreso` responde `409 HABITACION_NO_EN_PROGRESO` y no cierra la ejecución.
  - Respuesta incluye redirect al Home con toast "Habitación lista para auditoría".

### 3.7 Limpieza sin terminar al cierre de la noche (v6.19)

Decisión de Nicolás (08/10/2026). Si nadie apretó «Habitación terminada», el cierre de la noche
(`scripts/aprobar-pendientes-cierre-dia.php`, 23:55; la pasada de las 15:50 no lo hace) termina **toda**
limpieza que siga `en_progreso`, de habitaciones y de áreas comunes, de cualquier día
(`CierreDiaService::cerrarSinTerminar`):

- La ejecución pasa a `completada` con `timestamp_fin` = la hora del cierre y **`cerrada_por_sistema = 1`**.
- Si la pieza seguía `en_progreso`, pasa a `completada_pendiente_auditoria` y la misma corrida la aprueba
  (`aprobado_automatico`, comentario «Sin terminar…»; a una habitación se le avisa `clean` a Cloudbeds como
  a toda aprobación). Así la pieza queda libre para el día siguiente, también si se dejó a medias.
- Si la pieza ya siguió su ciclo (la limpió otra persona, la marcaron sucia, Cloudbeds la dio por limpia),
  la ejecución colgada solo se cierra: la pieza no se toca.
- **Quien no la cerró no recibe créditos de ella** (decisión de Nicolás: «no siguieron las instrucciones»):
  la marca la saca de los créditos, de las piezas hechas (bono), de los tiempos, de «Habitaciones
  limpiadas» y de «Inspecciones pendientes al corte» (`ReportesService::NO_CERRADA_POR_SISTEMA`) y del
  tiempo promedio de las alertas predictivas. Sí le sigue contando como **asignada y no hecha** (Asignadas,
  días trabajados).
- Las supervisoras (`espacios.pedir_limpieza`) reciben una campanita con las piezas y de quién eran
  (tipo `cerradas_sin_terminar`).

A esa hora no hay nadie trabajando: los turnos van de 08:00 a 22:00 y ninguno cruza la medianoche
([turnos.md](turnos.md)). Reemplaza el arrastre de las áreas en progreso de la v6.18.

### 3.8 Re-limpieza de un rechazo: motivo e ítems en rojo (v6.21)

Pedido de Nicolás (08/10/2026). Cuando la trabajadora aprieta «Volver a limpiar» (o «Comenzar limpieza», si
la supervisora le pasó la pieza rechazada), el checklist muestra:

- **Arriba, el motivo del rechazo:** el comentario que escribió la supervisora al rechazar (obligatorio, mínimo
  10 caracteres) y su nombre, en un recuadro rojo.
- **Abajo, el checklist**, con los ítems que la supervisora desmarcó **en rojo** (fondo, texto y la etiqueta
  «La supervisora lo desmarcó»). Al volver a marcarlo queda tachado como los demás y conserva la etiqueta.

Lo arma `ChecklistService::rechazoQueSeRehace()` y viaja en `GET /api/ejecuciones/{id}` (`rechazo` y
`items[].rechazado_por_supervisora`). La regla es la misma de la herencia (§2.5): el último intento
inspeccionado de la pieza antes de esta ejecución fue rechazado y es del **mismo ciclo** (misma fecha de turno
y franja). Por eso:

- Lo ve también quien recibe la pieza reasignada (los ítems que pasaron le salen como «Ya limpiado»).
- Un rechazo de ayer que nadie rehízo **no se muestra** hoy (decisión de Nicolás): es otro aseo y el
  checklist parte de cero (R4, v6.17).
- Tras aprobarse la re-limpieza, la limpieza siguiente de la pieza ya no lo trae.
- Los ítems se emparejan por descripción; si a la pieza le cambiaron el checklist, queda el motivo sin
  ítems en rojo.

Sin columnas nuevas: sale de `auditorias` (comentario, auditor) y de `ejecuciones_items.desmarcado_por_auditor`
del intento rechazado. El aviso de la campanita que recibe la trabajadora al rechazarse la pieza
(`AuditoriaService::crearAlertaRechazo`, con el comentario en el texto) no cambia.

### 3.9 Checklist adaptativo al cambio de sábanas (v7.7)

Pedido de Nicolás (15/10/2026). El checklist muestra el ítem de sábanas **solo en las limpiezas que llevan
cambio de sábanas**. Qué ítem es el de sábanas lo dice el toggle `es_cambio_sabanas` («Sábanas») de cada
ítem en Ajustes → Checklists (§2.3); un checklist puede tener más de uno, o ninguno (entonces nada cambia).

**Cuándo lleva** (`SabanasService::llevaCambioSabanas`, la misma regla del aviso «Sábanas hoy», ver
[ocupacion-y-sabanas.md](ocupacion-y-sabanas.md) §3.1):
- el huésped **sigue** y hoy cumple N, 2N, 3N… noches desde la llegada (N por hotel, default 4; desde la
  v7.28, la opción de la pieza si sigue vigente, y la cuenta parte del último cambio manual si es posterior a
  la llegada);
- el huésped **se va hoy** (`check-out`) o se va uno y llega otro el mismo día (`turnover`, «Cambio»);
- hay un **cambio de sábanas manual** pendiente (v7.28).

«Llega hoy» y la pieza libre no llevan. **Ante la duda sí lleva** (todos los ítems, como antes de la v7.7):
sin ocupación de Cloudbeds, con una lectura que no es de hoy (el sync no anduvo) o con un huésped que sigue
sin fecha de llegada. Las áreas comunes siempre muestran todos sus ítems.

**Se decide al empezar** (`ChecklistService::iniciarEjecucion`, también el atajo «Marcar limpia») y queda
en `ejecuciones_checklist.con_cambio_sabanas`. Si Cloudbeds cambia la ocupación a mitad de la limpieza, el
checklist no cambia; reanudar devuelve la misma decisión. Una re-limpieza es una ejecución nueva: decide de
nuevo.

**Única excepción (v7.28, pedido del 16/11/2026):** un cambio de sábanas manual que agregan Supervisora o
Recepción (menú ⋮ de la tarjeta → «Sábanas») se suma a la limpieza en curso: `con_cambio_sabanas` pasa de 0 a
1 (nunca al revés) y a quien limpia le llega un aviso. El checklist se relee solo cada minuto, al volver a la
app y cuando «Habitación terminada» responde 409 (solo con la cola local vacía, para no pisar marcas que no
han llegado); trae el ítem «Sábanas» con un aviso ámbar. Para que no se cuele sin marcar, `completar()` vuelve
a leer la ejecución dentro de su transacción, después del candado de la pieza: si mientras tanto pasó a llevar
sábanas y falta su ítem, responde `409 CHECKLIST_INCOMPLETO` («Se agregó un cambio de sábanas a esta limpieza:
márcalo para poder terminar.»). Si ese «terminar» había quedado en la cola local por falta de señal (v7.28.1), ese 409 no se reintenta: sale de la cola, se relee el checklist y se muestra el motivo. Detalle en [ocupacion-y-sabanas.md](ocupacion-y-sabanas.md) §3.5.

**Sin cambio de sábanas** (`con_cambio_sabanas = 0`), los ítems «Sábanas»:
- no viajan en `GET /api/ejecuciones/{id}` (ni a la trabajadora ni a la inspección, que lee la misma lista)
  y no cuentan en el progreso: «Habitación terminada» se desbloquea sin ellos;
- no se pueden marcar por la API (`409 ITEM_NO_APLICA`) ni desmarcar en la inspección
  (`ITEMS_DESMARCADOS_INVALIDO`), y no se heredan en una re-limpieza;
- **no dan créditos** (decisión de Nicolás: la pieza vale lo que se hizo). En Reportes, el valor esperado de
  la pieza y los créditos que pierde un rechazo se calculan sin ellos para esa limpieza, así que una limpieza
  perfecta sin sábanas no queda como incompleta. Una asignación que nadie empezó vale el checklist completo.

Las limpiezas anteriores a la v7.7 quedan en `con_cambio_sabanas = 1`: el historial y los KPIs ya cerrados no
cambian. Tests: `tests/Integration/ChecklistSabanasAdaptativoTest.php`, `tests/Unit/SabanasServiceTest.php` y,
para el cambio manual (v7.28), `tests/Integration/SabanasPorPiezaV728Test.php`.

---

## 4. Tracking de tiempo (oculto)

`timestamp_inicio` y `timestamp_fin` se guardan pero **NUNCA** se muestran al trabajador.

Usos:
- **Tiempo promedio personal**: se calcula como `AVG(timestamp_fin - timestamp_inicio)` para las últimas N ejecuciones del trabajador. Input de alertas predictivas (ver [alertas-predictivas.md](alertas-predictivas.md)).
- ~~**KPIs internos** en Home Admin (tiempo promedio general, outliers).~~ Desde la v7.10 (18/10/2026)
  ni el Inicio ni Reportes muestran KPIs de tiempo; los timestamps quedan para las alertas predictivas,
  los días trabajados y el historial.

El trabajador solo ve un reloj de "habitaciones hoy" y su `kpis.ver_propios` — nunca el timestamp exacto.

---

## 5. Items desmarcados por auditor

Cuando un auditor hace "aprobado con observación", puede desmarcar items específicos del checklist (con permiso `auditoria.editar_checklist_durante_auditoria`).

Flujo:
1. Auditor en la UI desmarca items que considera mal ejecutados.
2. Al confirmar veredicto, esos items se actualizan: `ejecuciones_items.marcado=0`, `desmarcado_por_auditor=1`.
3. El array de `item_ids` desmarcados se guarda en `auditorias.items_desmarcados_json`.

Efectos:
- NO se cuenta como "rechazo" de la habitación (sigue siendo aprobada).
- Afecta KPIs a nivel de ítem (qué items son desmarcados con frecuencia → candidato a capacitación).
- NO se muestra al trabajador en su historial como rechazo.

Detalle en [auditoria.md](auditoria.md) §4.

---

## 6. Endpoints REST — resumen

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/checklists/templates` | `checklists.ver` | Lista templates de tipo vigentes (con `version`, `items_count`, `creditos_total`, `heredado`). Query opcional `?hotel=<codigo>` (con el toggle activo): devuelve el override del hotel o el compartido marcado `heredado=1`. Incluye `tipos_por_hotel` y `hoteles` |
| GET | `/api/checklists/templates/{id}/items` | `checklists.ver` | Ítems de un template (también de una versión vieja) |
| GET | `/api/checklists/templates/{id}/historial` | `checklists.ver` | Versiones del checklist, de la más nueva a la más vieja |
| GET | `/api/checklists/config` | `checklists.ver` | Estado del toggle `tipos_por_hotel` + hoteles |
| PUT | `/api/checklists/config` | `checklists.editar` | Activa/desactiva separar checklists por hotel (`{tipos_por_hotel}`) |
| POST | `/api/checklists/templates` | `checklists.crear_nuevos` | Crear template *(no implementado en MVP)* |
| PUT | `/api/checklists/templates/{id}` | `checklists.editar` | Editar ítems (descripción, orden, obligatorio, peso de créditos, sábanas). Body opcional `hotel_codigo`: crea/actualiza el override de ese hotel. Copy-on-write: devuelve el `template_id` **nuevo** |
| GET | `/api/ejecuciones/{id}` | asignada a mí OR `habitaciones.ver_todas` | Estado actual de ejecución |
| PUT | `/api/ejecuciones/{id}/items/{item_id}` | asignada a mí | Marcar/desmarcar item |
| POST | `/api/habitaciones/{id}/iniciar` | asignada a mí | Crear ejecución (409 `YA_TIENE_HABITACION_EN_PROGRESO` si ya hay otra en curso) |
| POST | `/api/habitaciones/{id}/completar` | `habitaciones.marcar_completada` | Terminar ejecución |
| POST | `/api/habitaciones/{id}/saltar` | asignada a mí | "No puedo terminar ahora": descarta la ejecución, devuelve la habitación a `sucia`, la manda al final de la cola y alerta a la supervisora |

Detalle en [api-endpoints.md](api-endpoints.md).

---

## 7. Referencias cruzadas

- [habitaciones.md](habitaciones.md) — estados y transiciones
- [auditoria.md](auditoria.md) — flujo de auditoría
- [alertas-predictivas.md](alertas-predictivas.md) — uso del tiempo promedio
- [database-schema.sql](database-schema.sql) — `checklists_template`, `items_checklist`, `ejecuciones_checklist`, `ejecuciones_items`
- [home-trabajador.md](home-trabajador.md) — UI del checklist
