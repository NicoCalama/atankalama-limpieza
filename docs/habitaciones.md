# Habitaciones — estados, transiciones y asignación

**Versión:** 1.0 — 2026-04-14

Documenta el ciclo de vida de una habitación, las transiciones de estado permitidas, la sincronización con Cloudbeds y el flujo de asignación (manual + round-robin).

---

## 1. Modelo conceptual

Una **habitación** existe en el sistema como catálogo estático (número, hotel, tipo). Su **estado** cambia con el uso: sucia → en progreso → completada (pendiente auditoría) → aprobada / aprobada con observación / rechazada → (sucia de nuevo en el próximo check-out).

Una habitación pertenece a UN solo hotel (1 Sur o Inn). El filtrado "Ambos" es una vista combinada para usuarios con acceso multi-hotel.

---

## 2. Estados (6)

| Estado | Descripción | Visible al Trabajador | Cloudbeds |
|---|---|---|---|
| `sucia` | Cliente hizo check-out, requiere limpieza | Sí (si está asignada a él) | Dirty |
| `en_progreso` | Trabajador inició checklist | Sí | Dirty |
| `completada_pendiente_auditoria` | Trabajador marcó terminada, espera auditoría | Sí (solo ver) | Dirty |
| `aprobada` | Auditor aprobó | Solo histórico | **Clean** |
| `aprobada_con_observacion` | Auditor aprobó con observación menor | Solo histórico | **Clean** |
| `rechazada` | Auditor rechazó, requiere re-limpieza | Sí (reasignación) | Dirty |

---

## 3. Transiciones permitidas

```
sucia
  └─ (trabajador inicia checklist) → en_progreso
       └─ (trabajador marca terminada, 100% checklist) → completada_pendiente_auditoria
            ├─ (auditor: aprobado)                   → aprobada       [Cloudbeds: Clean]
            ├─ (auditor: aprobado_con_observacion)   → aprobada_con_observacion  [Cloudbeds: Clean]
            └─ (auditor: rechazado)                  → rechazada      [Cloudbeds: Dirty]

aprobada / aprobada_con_observacion / rechazada
  └─ (nuevo ciclo, check-out en Cloudbeds) → sucia
```

### 3.1 Transiciones prohibidas

- **Volver a `sucia` desde cualquier estado terminal** salvo por sync con Cloudbeds (nuevo check-out).
- **Re-auditar** una habitación ya auditada: ver inmutabilidad en [auditoria.md](auditoria.md).
- **Saltar el estado `completada_pendiente_auditoria`**: no se puede aprobar directamente desde `en_progreso`.
- **Reasignar una habitación `en_progreso`** sin pasar por supervisora con permiso `asignaciones.asignar_manual`.

Validación centralizada en `src/Services/EstadoHabitacionService.php` — método `puedeTransicionar(string $actual, string $destino): bool`.

---

## 4. Sincronización con Cloudbeds

Detalle completo en [cloudbeds.md](cloudbeds.md). Resumen:

- **Entrada** (Cloudbeds → app): sync 2x/día + manual. Cambia habitaciones a `sucia` cuando hay check-out.
- **Salida** (app → Cloudbeds): al cambiar estado a `aprobada` o `aprobada_con_observacion`, se dispara un PUT a Cloudbeds marcando "Clean". Si falla, se encola con reintentos (1s/2s/4s). Tras 3 fallos → alerta P0 `cloudbeds_sync_failed`.
- **Rechazadas** vuelven a Dirty en Cloudbeds (idempotente — ya estaba Dirty).

---

## 5. Filtrado por hotel

La UI filtra habitaciones según el contexto del usuario:

- **Trabajador**: ve solo sus asignaciones (filtrado implícito por `asignaciones.usuario_id`).
- **Supervisora / Recepción / Admin**: tab bar o selector con "1 Sur", "Inn", "Ambos". Default: último usado (persistido en localStorage). Si es primera vez, `usuarios.hotel_default`.

Backend: endpoints aceptan query param `?hotel=1_sur|inn|ambos`. Default: `ambos`.

**Codificación por color:** en el listado, cada tarjeta lleva un acento por hotel (borde
izquierdo + tinte de fondo + etiqueta) para distinguirlas de un vistazo en la vista "Ambos":
**teal = Atankalama (1_sur)**, **violeta = Atan INN**. Elegidos para no chocar con los
colores de estado; con variantes `dark:`.

**Nombre del INN (v7.28, pedido del 16/11/2026):** el hotel `inn` se llama **«Atan INN»** (antes «Atankalama
INN») en pantallas, selectores, correos, avisos push, Excel y vista guiada. En la base solo cambia
`hoteles.nombre` (script idempotente `scripts/migrate-renombrar-hotel-inn.php`); el código `inn`, el id y Cloudbeds
siguen iguales, y el nombre que se manda a Novedades (`NovedadesSyncService::HOTEL_A_NOMBRE`) no cambia.

---

## 6. Asignación de habitaciones a trabajadores

### 6.1 Manual (requiere `asignaciones.asignar_manual`)

Supervisora abre selector → elige habitación(es) → elige trabajador → confirma.

Endpoint: `POST /api/asignaciones`
```json
{ "habitacion_ids": [12, 15, 18], "usuario_id": 7, "fecha": "2026-04-14" }
```

- Crea filas en `asignaciones` con `asignado_por = supervisora.id`, `orden_cola = (max + 1)`.
- Si la habitación ya tenía una asignación activa, la marca `activa=0` (reasignación).
- Registra en `audit_log`.

### 6.2 Round-robin automático (requiere `asignaciones.auto_asignar`)

Endpoint: `POST /api/asignaciones/auto`
```json
{ "hotel": "1_sur", "fecha": "2026-04-14" }
```

Algoritmo:
1. Lista habitaciones en estado `sucia` del hotel/fecha sin asignación activa.
2. Lista trabajadores con turno asignado para esa fecha en ese hotel.
3. Reparte round-robin: habitación[0] → trabajador[0], habitación[1] → trabajador[1], etc.
4. Al completar la vuelta, retoma desde el trabajador[0] con siguiente `orden_cola`.
5. Crea filas con `asignado_por = NULL` (sistema).

### 6.3 Reasignación (requiere `asignaciones.asignar_manual`)

Cuando una habitación es **rechazada**, la supervisora decide:
- Reasignar al mismo trabajador (para que corrija).
- Reasignar a otro trabajador.

Endpoint: `POST /api/asignaciones/reasignar`
```json
{ "habitacion_id": 12, "usuario_id": 9, "motivo": "rechazada_reasignacion" }
```

Marca asignación anterior `activa=0`, crea nueva. Registra en `audit_log` y `bitacora_alertas` si venía de una alerta P1 `habitacion_rechazada`.

### 6.4 Reordenar cola del trabajador (requiere `asignaciones.reordenar_cola_trabajador`)

Supervisora puede cambiar el orden en que un trabajador verá sus habitaciones pendientes.

Endpoint: `PUT /api/asignaciones/orden`
```json
{ "usuario_id": 7, "fecha": "2026-04-14", "orden": [15, 12, 18] }
```

Actualiza `orden_cola` según el array (índice 0 → orden_cola 1, etc.).

---

## 7. Endpoints REST — resumen

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/habitaciones` | `habitaciones.ver_todas` | Lista todas (query: hotel, estado, fecha) |
| GET | `/api/habitaciones/asignadas` | `habitaciones.ver_asignadas_propias` | Mis asignaciones del día |
| GET | `/api/habitaciones/{id}` | `habitaciones.ver_todas` OR asignada a mí | Detalle |
| GET | `/api/habitaciones/{id}/historial` | `habitaciones.ver_historial` | Historial de ejecuciones y auditorías |
| POST | `/api/habitaciones/{id}/iniciar` | asignada a mí | Cambia estado a `en_progreso` |
| POST | `/api/habitaciones/{id}/completar` | `habitaciones.marcar_completada` + asignada | Cambia a `completada_pendiente_auditoria` (requiere 100% checklist) |
| POST | `/api/asignaciones` | `asignaciones.asignar_manual` | Asignación manual |
| POST | `/api/asignaciones/auto` | `asignaciones.auto_asignar` | Round-robin |
| POST | `/api/asignaciones/reasignar` | `asignaciones.asignar_manual` | Reasignar habitación rechazada |
| PUT | `/api/asignaciones/orden` | `asignaciones.reordenar_cola_trabajador` | Reordenar cola |
| POST / DELETE | `/api/habitaciones/{id}/desocupada` | `habitaciones.marcar_desocupada` | (v7.28) Pone o quita «Pieza desocupada» (§8.2) |
| POST | `/api/habitaciones/{id}/toallas-adicionales` | `toallas.registrar_adicionales` | (v7.28) Toallas adicionales `{cantidad: 1..50, idempotency_key?}` (§8.3) |
| PUT | `/api/habitaciones/{id}/sabanas` | `habitaciones.gestionar_sabanas` | (v7.28) Opción de sábanas de la pieza `{opcion_id \| null, hasta?}` (§8.3) |
| POST / DELETE | `/api/habitaciones/{id}/sabanas/manual` | `habitaciones.gestionar_sabanas` | (v7.28) Agrega o quita el cambio de sábanas manual (§8.3) |

Detalle completo en [api-endpoints.md](api-endpoints.md).

---

## 8. La tarjeta de Habitaciones (v7.28, pedido del 16/11/2026)

### 8.1 Tipo de pieza (círculo rosado) también para Aseo

El círculo rosado con el código de camas de Cloudbeds (la última palabra de `cloudbeds_room_name`, p. ej. `2S`) lo
veían solo Supervisora y Recepción. Desde la v7.28 también lo ve quien limpia: en su cola de Habitaciones
(`GET /api/usuarios/{id}/cola` trae `cloudbeds_room_name`) y en «Habitación actual» del Inicio
([home-trabajador.md](home-trabajador.md) §6.4.2).

### 8.2 «Pieza desocupada»

Recepción avisa que el huésped ya dejó la pieza: **el número de la tarjeta se pone rojo** (con la hora del aviso en
el texto de ayuda del número). Se marca y se quita desde el menú ⋮ (§8.3).

- **Solo avisa:** no cambia el estado de la pieza, no reinicia la pre-entrega, no escribe en Cloudbeds ni manda
  notificaciones. Queda en `audit_log` (`habitacion.marcar_desocupada` / `habitacion.quitar_desocupada`) y en el
  historial de movimientos de la pieza («Avisó / Quitó «Pieza desocupada»»).
- **Vale solo hoy:** la marca cuenta el día (de Santiago) en que se puso; la de un día anterior se ignora al leer,
  sin cron. Marcarla de nuevo actualiza la hora.
- **Se apaga sola** al terminar la limpieza o con «Marcar limpia».
- **Permisos:** marcar/quitar = `habitaciones.marcar_desocupada` (Recepción y Admin); ver el número rojo =
  `habitaciones.ver_desocupada` (Admin, Supervisora, Recepción, Aseo y Apoyo). Sin el de ver, el dato no sale del
  servidor (listado, cola e Inicio de quien limpia).
- Solo piezas de huésped: en un área común responde 400 `ES_AREA_COMUN`; pieza inexistente o inactiva, 404
  `HABITACION_NO_ENCONTRADA`.
- Columnas `habitaciones.desocupada_at` / `desocupada_por` (sin FK). Migración `scripts/migrate-add-pieza-desocupada.php`.

### 8.3 Menú ⋮ de la tarjeta

El botón ⋮ aparece si la persona puede usar al menos una de sus opciones. Cada opción tiene su permiso:

| Opción | Permiso | Quién por defecto |
|---|---|---|
| «Pieza desocupada» / «Quitar «Pieza desocupada»» (v7.28, §8.2) | `habitaciones.marcar_desocupada` | Recepción, Admin |
| «Toallas adicionales» (v7.28): las que Recepción entrega aparte de la pre-entrega, de 1 a 50 con − / +. No se duplica si se reintenta con la misma cantidad (`idempotency_key`). Se cruzan con las recuperadas en Reportes → Operaciones → Toallas | `toallas.registrar_adicionales` | Recepción, Admin |
| «Sábanas» (v7.28): cada cuánto se cambian en esta pieza y cambio manual (abajo) | `habitaciones.gestionar_sabanas` | Supervisora, Recepción, Admin |
| «Marcar limpia», «Marcar sucia», «Cliente no desea aseo» | `habitaciones.marcar_limpia_manual` | Supervisora, Admin |
| «Enviar mensaje a la mucama» | `habitaciones.agregar_nota` | Supervisora, Recepción, Admin |

**Arreglo de la v7.28:** Recepción veía «Marcar limpia», «Marcar sucia» y «Cliente no desea aseo» aunque el
servidor le respondía 403; ahora esos botones también miran el permiso y Recepción ya no los ve. De paso se
arreglaron los íconos del menú, que no se dibujaban.

**Ventana «Sábanas»:**
- Arriba, cada cuánto se cambian mientras el huésped sigue: «La del hotel» (cada N días desde la llegada) o una
  opción del catálogo («Cada 5 días», «Cada 7 días»…, se editan en Ajustes → Checklists y listas → Sábanas,
  [ajustes.md](ajustes.md) §2.4) **hasta una fecha** (de hoy a un año; atajos 7, 14 y 30 días). Al vencer vuelve
  sola a la del hotel. La salida del huésped siempre lleva sábanas.
- Abajo, **«Cambio de sábanas manual»**: la próxima limpieza trae el ítem de sábanas (la tarjeta muestra «Sábanas
  hoy» y el menú «Cambio pendiente»). Si alguien la está limpiando, se suma a esa limpieza y le llega un aviso
  ([home-trabajador.md](home-trabajador.md) §6.4.5). Se apaga al terminar una limpieza que llevó sábanas o con
  «Marcar limpia»; si la supervisora rechaza esa limpieza, vuelve a quedar pendiente. Se puede quitar mientras esté
  pendiente, salvo que la limpieza en curso ya lo lleve (409 `SABANAS_EN_LIMPIEZA`).
- La regla completa de sábanas está en [ocupacion-y-sabanas.md](ocupacion-y-sabanas.md).

### 8.4 Botón «Pre-entrega»

El botón al pie de la tarjeta (quien tiene `revision_entrega.registrar`) dice **«Pre-entrega»** mientras la pieza no
tiene inspección vigente; la ventana que abre sigue llamándose «Inspección pre-entrega». Con inspección vigente
muestra el resultado («Aprobada · …» / «No aprobada · …»), como antes. Desde la v7.28 el SÍ pregunta cuántas
toallas se dejaron en la pieza: ver [revision-entrega.md](revision-entrega.md).

---

### 8.5 Toallas adicionales a la vista (v7.30, pedido del 02/12/2026)

La tarjeta muestra una toalla con la cantidad de toallas adicionales que tiene la pieza, a la izquierda del círculo
rosado. **Siempre está**: 0 si no hay. La ve todo el que ve la tarjeta, incluido Aseo; también sale en «Habitación
actual» (Inicio del trabajador) y en la inspección, donde se repite junto a «Toallas recuperadas». Las áreas comunes no
la llevan. Componente `views/componentes/toallas-adicionales.php` (dibujo SVG en línea).

**Cuánto muestra** (`ToallasService::adicionalesVigentes`, solo lee, sin columna nueva). Las toallas se retiran cuando el
cliente se va o cambia, así que la cuenta suma lo que Recepción entregó en la estadía:

- El aseo diario y la medianoche **no** la tocan, y un rechazo tampoco.
- Vuelve a 0 al **aprobarse la limpieza de salida**: la que se terminó con la pieza sin huésped según Cloudbeds
  (`cb_ocupada = 0` en la fila `habitacion.cambiar_estado` del `audit_log`). Vale cualquier aprobación, también el cierre
  automático. Lo entregado después de terminarla ya es del huésped nuevo.
- Si el **huésped nuevo entró antes** de esa limpieza, lo entregado en días anteriores a su llegada
  (`cb_arrival_date`) deja de contar al aprobarse la pieza o, a más tardar, al día siguiente.
- Mira 90 días hacia atrás.

Decisiones de Nicolás (02/12/2026): las retiradas las anota la supervisora en «Toallas recuperadas», que **sigue
opcional**; si se retiran menos, la tarjeta igual vuelve a 0 y la diferencia queda en Reportes → Operaciones → Toallas.

**Límites:** depende de Cloudbeds. Sin check-out, el número se mantiene. Si el check-out se lee después de terminada la
limpieza de salida, el número sigue hasta que llegue el huésped siguiente. Si el mismo huésped sigue con una reserva
nueva, puede tomarse como cambio de cliente.

## 9. Referencias cruzadas

- [checklist.md](checklist.md) — ejecución del checklist dentro de `en_progreso`
- [auditoria.md](auditoria.md) — flujo post-`completada_pendiente_auditoria`
- [revision-entrega.md](revision-entrega.md) — inspección pre-entrega (v7): botón al pie de cada tarjeta de Habitaciones para quien tiene `revision_entrega.registrar` (Recepción, cuya pantalla principal es esta); la lista trae la revisión vigente (hasta que la pieza cambia de estado) y el detalle la última revisión, a quien tiene `habitaciones.ver_todas`. El lápiz de la tarjeta (edificio/piso) exige `habitaciones.gestionar_edificios`. Para quien asigna (Supervisora), un NO sobre una pieza aprobada vuelve la franja de la tarjeta el botón «Re-limpiar» (asigna con prioridad; no suma en los KPIs)
- [cloudbeds.md](cloudbeds.md) — sincronización bidireccional
- [database-schema.sql](database-schema.sql) — tablas `habitaciones`, `asignaciones`, `hoteles`, `tipos_habitacion`
- [roles-permisos.md](roles-permisos.md) §2.1, §2.1.1 (toallas, v7.28), §2.3 — permisos relacionados
- [ocupacion-y-sabanas.md](ocupacion-y-sabanas.md) — regla de sábanas (incluye la opción por pieza y el cambio manual de la v7.28)
- [home-trabajador.md](home-trabajador.md), [home-supervisora.md](home-supervisora.md) — UI
