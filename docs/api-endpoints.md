# API Endpoints — referencia maestra

**Versión:** 1.0 — 2026-04-14

Índice completo de todos los endpoints REST del backend. Cada fila remite al doc de detalle.

---

## 1. Convenciones

### 1.1 Autenticación

Todas las rutas bajo `/api/*` (salvo `POST /api/auth/login`) requieren sesión válida (cookie `session` vía middleware `AuthCheck`).

### 1.2 Respuestas estandarizadas

Éxito:
```json
{ "ok": true, "data": { ... } }
```

Error:
```json
{ "ok": false, "error": { "codigo": "CODIGO_ERROR", "mensaje": "Descripción amigable" } }
```

### 1.3 HTTP Status Codes

- `200` — OK (GET, PUT, DELETE)
- `201` — Created (POST que crea recurso)
- `400` — Request inválido (validación)
- `401` — No autenticado
- `403` — Autenticado pero sin permiso
- `404` — Recurso no encontrado
- `409` — Conflicto (inmutabilidad auditoría, último admin, etc.)
- `500` — Error interno

### 1.4 Paginación

Endpoints que devuelven listas aceptan:
- `?pagina=1` (default 1)
- `?por_pagina=20` (default 20, max 100)

Respuesta incluye `data.total`, `data.pagina`, `data.por_pagina`.

### 1.5 Permiso "propio"

Cuando un permiso es scope `propio`, el endpoint filtra por el `usuario_id` de la sesión. Ejemplo: `GET /api/habitaciones/asignadas` trae solo las del usuario actual.

---

## 2. Auth

Ver [auth.md](auth.md).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| POST | `/api/auth/login` | (ninguno) | Login RUT + pwd |
| POST | `/api/auth/recuperar` | (ninguno) | Recuperación de clave: envía temporal al email del RUT. Respuesta siempre genérica (anti-enumeración); throttle 3/ventana por rut+ip |
| POST | `/api/auth/logout` | sesión | Logout |
| POST | `/api/auth/cambiar-contrasena` | `usuarios.cambiar_propia_contrasena` | Cambio propio |
| POST | `/api/auth/reset-temporal` | `usuarios.resetear_password` | Admin resetea a otro |
| GET | `/api/auth/me` | sesión | Usuario actual + permisos |

---

## 3. Usuarios

Ver [usuarios.md](usuarios.md).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/usuarios` | `usuarios.ver` | Lista paginada |
| GET | `/api/usuarios/{id}` | `usuarios.ver` o propio | Detalle |
| POST | `/api/usuarios` | `usuarios.crear` | Crear |
| PUT | `/api/usuarios/{id}` | `usuarios.editar` | Editar datos base (RUT, nombre, email, hotel, jornada; ver [usuarios.md](usuarios.md) §3.4) |
| PUT | `/api/usuarios/{id}/activo` | `usuarios.activar_desactivar` | Toggle activo |
| PUT | `/api/usuarios/{id}/roles` | `usuarios.asignar_rol` | Asignar roles |
| GET | `/api/usuarios/{id}/supervisores` | `usuarios.ver` | v7.22: `{ supervisores: [{id, nombre, activo}], candidatos: [{id, nombre}] }`. Candidatos = activos con `usuarios.ser_supervisor`, sin la persona. Ver `docs/tickets.md` §6.2 |
| POST | `/api/usuarios/{id}/supervisores` | `usuarios.editar` | v7.22: `{ supervisor_id }` agrega un supervisor (repetirlo no duplica). 400 `SUPERVISOR_INVALIDO` si es la misma persona o no está activo con `usuarios.ser_supervisor`. Devuelve `supervisores` |
| DELETE | `/api/usuarios/{id}/supervisores/{supervisorId}` | `usuarios.editar` | v7.22: quita un supervisor (si no lo era, no pasa nada). Devuelve `supervisores` |
| PUT | `/api/usuarios/me` | sesión | Editar mis datos |

---

## 4. Roles y permisos

Ver [roles-permisos.md](roles-permisos.md), [ajustes.md](ajustes.md) §3.

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/roles` | `roles.ver` **o** `permisos.asignar_a_rol` **o** `usuarios.asignar_rol` **o** `usuarios.crear` | Lista con sus permisos (los dos últimos la necesitan para elegir el rol de un usuario) |
| POST | `/api/roles` | `roles.crear` | Crear rol |
| PUT | `/api/roles/{id}` | `roles.editar` | Renombrar / descripción |
| DELETE | `/api/roles/{id}` | `roles.eliminar` | Eliminar (si sin usuarios) |
| PUT | `/api/roles/{id}/permisos/{codigo}` | `permisos.asignar_a_rol` | Asignar/desasignar |
| GET | `/api/permisos` | `roles.ver` **o** `permisos.asignar_a_rol` | Catálogo completo |

---

## 5. Habitaciones

Ver [habitaciones.md](habitaciones.md).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/habitaciones` | `habitaciones.ver_todas` | Lista (filtros hotel/estado/fecha). Desde v7 cada fila trae `revision_vigente` (última inspección pre-entrega de la pieza mientras no haya cambiado de estado, o `null`) para el botón de la tarjeta — ver §19. v7.28: `desocupada` (bool: Recepción marcó «Pieza desocupada» hoy, día de Santiago) y `desocupada_hora` (`'H:i'` local o `null`), solo con `habitaciones.ver_desocupada` (sin él la fila no trae ninguno de los dos); sábanas por pieza: `sabanas_opcion` (`{id, cada_n_dias, hasta}` si la pieza tiene una opción vigente, si no `null` = la del hotel), `sabanas_manual_pendiente` (bool) y `sabanas_manual_el` (día del último cambio manual hecho, o `null`); `toca_sabanas` ahora también cuenta el cambio manual pendiente y la opción de la pieza. Ver [ocupacion-y-sabanas.md](ocupacion-y-sabanas.md) |
| PUT | `/api/habitaciones/{id}/estructura` | `habitaciones.gestionar_edificios` | Edificio y piso de la pieza (Edificios y Mapeo). Antes de la v7 alcanzaba con `habitaciones.ver_todas` |
| PUT | `/api/habitaciones/{id}/nochero` | `habitaciones.marcar_nochero` | v7.23: chapa Noche o Día/Noche con vigencia. `{hasta: 'YYYY-MM-DD', modo?: 'noche'\|'dia_noche'}` (sin modo, Día/Noche). 400 `MODO_INVALIDO`, `FECHA_INVALIDA`, `NOCHERO_FECHA_PASADA`. Ver `docs/nocheros.md` |
| DELETE | `/api/habitaciones/{id}/nochero` | `habitaciones.marcar_nochero` | Quita la chapa: vuelve a Día |
| GET | `/api/nocheros/hora-tarde` | `habitaciones.configurar_hora_tarde` | v7.23: `{hora, por_defecto, minima, maxima}` («HH:MM») |
| PUT | `/api/nocheros/hora-tarde` | `habitaciones.configurar_hora_tarde` | v7.23: `{hora: 'HH:MM'}`, de 12:00 a 20:00 en cuartos de hora; 400 `HORA_INVALIDA` |
| GET | `/api/habitaciones/asignadas` | `habitaciones.ver_asignadas_propias` | Mis asignaciones hoy |
| GET | `/api/habitaciones/{id}` | `habitaciones.ver_todas` o asignada | Detalle. Desde v7 incluye `revision_entrega` (última inspección pre-entrega de Recepción con `vigente`, `relimpiable`, `relimpieza_trabajador`, `relimpieza_iniciada`, o `null`) solo si el usuario tiene `habitaciones.ver_todas` — ver §19 — y `asignado_a_nombre` (a quién está asignada hoy) |
| GET | `/api/habitaciones/{id}/historial` | `habitaciones.ver_historial` | Historial completo. v7.28: también salen como aviso (`tipo: 'nota'`) «Pieza desocupada» (puesta o quitada) y los cambios de sábanas de la pieza (opción y cambio manual) |
| POST | `/api/habitaciones/{id}/iniciar` | asignada | Crear ejecución → `en_progreso`. 409 `YA_TIENE_HABITACION_EN_PROGRESO` si ya hay otra en curso. 409 `NO_ES_TU_HABITACION_ACTUAL` si el trabajador (sin `habitaciones.ver_todas`) intenta iniciar una que no es su habitación actual (orden de cola). v7.26 (dos tarjetas por pieza Día/Noche): 409 `TARJETA_PROGRAMADA` si su tarjeta es la de noche y todavía no le toca; 409 `TARJETA_PASO_A_LA_NOCHE` si es la de día y la tomó la noche |
| POST | `/api/habitaciones/{id}/completar` | `habitaciones.marcar_completada` + asignada | → `completada_pendiente_auditoria`. Borra «Pieza desocupada» y, si la limpieza llevó sábanas, el cambio manual pendiente (v7.28). 409 `CHECKLIST_INCOMPLETO` si justo se sumó un cambio de sábanas manual a esta limpieza y falta marcar su ítem (v7.28) |
| POST | `/api/habitaciones/{id}/saltar` | asignada | "No puedo terminar ahora": descarta la ejecución, `→ sucia`, al final de la cola + alerta `habitacion_saltada`. Body: `{ opcion_id }` (v7.3: opción de la lista «saltar», §18b; sin ella 400 `OPCION_REQUERIDA`, desactivada 400 `OPCION_INVALIDA`) |
| POST | `/api/habitaciones/{id}/nota` | `habitaciones.agregar_nota` | Mensaje de Recepción a la mucama (reemplaza el anterior; se borra solo al terminar la limpieza; push a quien la tiene hoy). Desde la v7.4 `{opcion_ids: [...]}`: una o varias opciones de la lista «nota_recepcion» (§18b), unidas con « · »; sin ellas 400 `OPCION_REQUERIDA` |
| DELETE | `/api/habitaciones/{id}/nota` | `habitaciones.agregar_nota` | Quita el mensaje |
| POST | `/api/habitaciones/{id}/desocupada` | `habitaciones.marcar_desocupada` | v7.28 «Pieza desocupada»: Recepción avisa que el huésped ya dejó la pieza (el número de la tarjeta se pone rojo para quien tiene `habitaciones.ver_desocupada`). Sin cuerpo. Solo anota la marca: no cambia el estado, no toca la pre-entrega, no avisa a Cloudbeds ni manda notificaciones. Vale el día en que se marcó (Santiago) y se borra al terminar la limpieza o con «Marcar limpia»; marcarla de nuevo actualiza la hora. 200 `{desocupada, desocupada_hora}`. 400 `ID_INVALIDO`/`ES_AREA_COMUN`, 404 `HABITACION_NO_ENCONTRADA`. Ver [habitaciones.md](habitaciones.md) |
| DELETE | `/api/habitaciones/{id}/desocupada` | `habitaciones.marcar_desocupada` | v7.28: quita la marca (se puso por error). Misma respuesta y errores |
| POST | `/api/habitaciones/{id}/toallas-adicionales` | `toallas.registrar_adicionales` | v7.28: toallas adicionales que entrega Recepción (menú ⋮ de la tarjeta). `{cantidad, idempotency_key?}` (1 a 50; clave ≤64). 201 `{registro: {id, habitacion_id, cantidad, usuario_nombre, created_at, fecha_local, hora_local}, repetida: false}`; misma clave, misma pieza y misma cantidad → 200 `{repetida: true}` sin duplicar (una clave ya usada para otra cosa se ignora y se guarda como registro nuevo). 400 `ID_INVALIDO`/`CANTIDAD_REQUERIDA`/`CANTIDAD_INVALIDA`/`ES_AREA_COMUN`, 404 `HABITACION_NO_ENCONTRADA`. Suma en el reporte de toallas (§18). v7.30: la respuesta trae `toallas_adicionales` (el total vigente de la pieza); el mismo campo va en `GET /api/habitaciones`, `GET /api/usuarios/{id}/cola`, `GET /api/home/trabajador` (`habitacion_actual`) y `GET /api/habitaciones/{id}/auditoria` (`habitacion`): 0 si no hay, `null` en un área común o si no se pudo leer. Ver [habitaciones.md](habitaciones.md) §8.5 |
| PUT | `/api/habitaciones/{id}/sabanas` | `habitaciones.gestionar_sabanas` | v7.28: cada cuánto se cambian las sábanas de la pieza (menú ⋮ → «Sábanas»). `{opcion_id, hasta}`: una opción activa del catálogo (§5b) hasta una fecha `YYYY-MM-DD` (de hoy a un año; la que la pieza ya tiene se puede volver a guardar aunque esté desactivada). `{opcion_id: null}` vuelve a la del hotel (`hasta` se ignora); vencida la fecha, vuelve sola. 200 con el estado: `{toca_sabanas, sabanas_manual_pendiente, sabanas_manual_el, sabanas_opcion: {id, cada_n_dias, hasta} \| null, sabanas_cada_n_dias}` (este último, el del hotel). 400 `PARAMETROS_INVALIDOS` (falta `opcion_id`)/`OPCION_INVALIDA`/`HASTA_INVALIDO`/`ES_AREA_COMUN`, 404 `HABITACION_NO_ENCONTRADA` |
| POST | `/api/habitaciones/{id}/sabanas/manual` | `habitaciones.gestionar_sabanas` | v7.28: cambio de sábanas manual: la próxima limpieza trae los ítems «Sábanas». Sin cuerpo. Si la pieza se está limpiando y esa limpieza no llevaba sábanas, se le suma (el ítem pasa a ser obligatorio para terminar y quien limpia recibe un push). Se apaga al terminar una limpieza con sábanas o con «Marcar limpia» (y desde ese día se cuenta el próximo cambio); si la supervisora rechaza esa limpieza, vuelve a quedar pendiente para la re-limpieza. 200 estado (como el `PUT`) + `sumado_a_limpieza` (bool) y `avisado_a` (nombre de quien limpia, o `null`). 400 `ES_AREA_COMUN`, 404 `HABITACION_NO_ENCONTRADA` |
| DELETE | `/api/habitaciones/{id}/sabanas/manual` | `habitaciones.gestionar_sabanas` | v7.28: quita el cambio manual pendiente. 200 con el estado. 409 `SABANAS_EN_LIMPIEZA` si la limpieza en curso ya lo lleva |

### 5b. Sábanas por pieza: catálogo de opciones (v7.28)

Ver [ocupacion-y-sabanas.md](ocupacion-y-sabanas.md). Opciones «Cada N días» que se eligen por pieza con el `PUT /api/habitaciones/{id}/sabanas` de arriba. El catálogo parte con 5 y 7 días. Las opciones no se borran ni cambian de número: se desactivan (salen del selector, y las piezas que ya la tienen la usan hasta su fecha).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/sabanas/opciones` | sesión | `{opciones: [{id, cada_n_dias, nombre, activo}]}` activas, ordenadas por días (`nombre`: «Cada 5 días»; con 1, «Todos los días»). Con `?todas=1` (exige `sabanas.editar_opciones`, si no 403 `SIN_PERMISO`) también las desactivadas |
| POST | `/api/sabanas/opciones` | `sabanas.editar_opciones` | `{cada_n_dias}` (1 a 30). 201 `{id}`. 400 `PARAMETROS_INVALIDOS`/`DIAS_INVALIDOS`, 409 `OPCION_DUPLICADA` (también si ya existe desactivada: se activa en vez de crearla) |
| PUT | `/api/sabanas/opciones/{id}` | `sabanas.editar_opciones` | `{activo: bool}`. 200 `{ok: true}`. 400 `ID_INVALIDO`/`PARAMETROS_INVALIDOS`, 404 `OPCION_NO_ENCONTRADA` |

Página: `GET /ajustes/checklists`, pestaña «Sábanas» (`#sabanas`), visible solo con `sabanas.editar_opciones`.

---

## 6. Asignaciones

Ver [habitaciones.md](habitaciones.md) §6.

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| POST | `/api/asignaciones` | `asignaciones.asignar_manual` | Asignar manual (lote). Si alguna pieza está en progreso y asignada hoy, exige además `asignaciones.mover_en_progreso` (403 `HABITACION_EN_PROGRESO`) y no asigna ninguna del lote. v7.8: una pieza en mantención o cerrada en Cloudbeds no se asigna para hoy → 409 `HABITACION_BLOQUEADA` (sí para otro día). v7.25: una pieza con chapa Noche sin tarjeta no se asigna hoy antes de la hora de la tarde → 409 `NOCHE_ANTES_DE_HORA` (tampoco el resto del lote). `franja` opcional: `mañana`, `tarde` o `noche` (la pestaña Noche manda `noche`) |
| POST | `/api/asignaciones/auto` | `asignaciones.auto_asignar` | Round-robin. v7.25: no reparte las piezas con chapa Noche |
| POST | `/api/asignaciones/reasignar` | `asignaciones.asignar_manual` | Reasignar: `{ habitacion_id, usuario_id, fecha, opcion_id, asignacion_id? }` (v7.26: `asignacion_id` = la tarjeta que se mueve, en una Día/Noche con dos; 404 `ASIGNACION_NO_ENCONTRADA` si ya no está activa). Desde la v7.3 `opcion_id` (lista «reasignar», §18b) es obligatorio: 400 `OPCION_REQUERIDA` / `OPCION_INVALIDA`. Una pieza en progreso (hoy) exige además `asignaciones.mover_en_progreso` → si no, 403 `HABITACION_EN_PROGRESO` |
| POST | `/api/asignaciones/reasignar-lote` | `asignaciones.asignar_manual` | v7.30 «Reasignación masiva»: `{ asignacion_ids: [], usuario_id, fecha, opcion_id, en_progreso_ids?: [] }` (1 a 100 tarjetas, un solo motivo de la lista «reasignar»). Se valida todo antes de mover: si una falla no se mueve ninguna. `en_progreso_ids` = las tarjetas en progreso que la pantalla avisó que pierden lo avanzado. 201 `{asignaciones, total}`. 400 `PARAMETROS_INVALIDOS`/`OPCION_REQUERIDA`/`MISMA_PERSONA`, 403 `HABITACION_EN_PROGRESO` (sin `asignaciones.mover_en_progreso`), 404 `USUARIO_NO_ENCONTRADO`, 409 `DIA_CERRADO`/`ASIGNACION_NO_ENCONTRADA`/`ESTADO_NO_REASIGNABLE`/`HABITACION_EMPEZADA`/`HABITACION_BLOQUEADA`. Ver [asignacion.md](asignacion.md) §5.1 |
| POST | `/api/asignaciones/desasignar` | `asignaciones.asignar_manual` | Desasignar `{ habitacion_id, fecha, asignacion_id? }` (v7.26: con dos tarjetas se quita solo esa; una de noche «programada» se puede quitar) (activa=0, sin nuevo dueño); solo sucia/en_progreso/rechazada, en_progreso vuelve a sucia. Quitar una en progreso (hoy) exige además `asignaciones.mover_en_progreso` → si no, 403 `HABITACION_EN_PROGRESO` |
| PUT | `/api/asignaciones/orden` | `asignaciones.reordenar_cola_trabajador` | Reordenar cola |
| GET | `/api/asignaciones/vista` | `asignaciones.asignar_manual` | Tablero de hoy o de un día futuro. Un día pasado trae `registro[]` (v7.20, [asignacion.md](asignacion.md) §3.3). v7.25 (pestañas Día \| Noche, §3.4): `ventana_noche: {hora, disponible}`, `dia_noche_barridas[]` (hoy, desde la hora: Día/Noche barridas con la tarjeta de la mañana, con `asignada_a`) y en cada persona `progreso_ventana: {dia, noche}`; cada pieza del pool trae su `chapa`. v7.26: `tarjeta_noche_doble` (el interruptor), `tiene_tarjeta_noche` en cada pieza del pool y, con el interruptor, `dia_noche_barridas` = Día/Noche con tarjeta de día y sin la de noche (hoy y días futuros); en las colas, `estado` es el de cada tarjeta (`programada`, `no_limpiada`…) y `estado_pieza` el de la pieza ([asignacion.md](asignacion.md) §3.5) |

Desde la v7.20, los `POST` y el `PUT` de arriba responden 409 `DIA_CERRADO` si la fecha ya pasó.
| GET | `/api/usuarios/{id}/cola` | propia, o `asignaciones.asignar_manual` | Cola del trabajador. Sin `habitaciones.ver_todas` devuelve solo la **habitación actual** (la que tiene en curso; si no, la primera pendiente); con `?vista=completa` sobre la propia cola, todas las del día (pestaña Habitaciones del trabajador). v7.28: cada pieza trae `cloudbeds_room_name` (su última palabra es el código de camas del círculo rosado), las de sábanas por pieza (`sabanas_opcion`, `sabanas_manual_pendiente`, `sabanas_manual_el`; `toca_sabanas` ya las cuenta) y, solo si quien pide tiene `habitaciones.ver_desocupada`, `desocupada` y `desocupada_hora` (ver §5) |

---

## 7. Checklist

Ver [checklist.md](checklist.md).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/checklists/templates` | `checklists.ver` | Lista templates de tipo **vigentes** (con `version`, `items_count`, `creditos_total`, `heredado`). Query opcional `?hotel=<codigo>` (solo surte efecto con el toggle activo): devuelve, por tipo, el override del hotel o el compartido con `heredado=1`. La respuesta incluye `tipos_por_hotel` (bool) y `hoteles` (`[{codigo, nombre}]`) |
| GET | `/api/checklists/templates/{id}/items` | `checklists.ver` | Ítems de un template (sirve también para ver una versión vieja) |
| GET | `/api/checklists/templates/{id}/historial` | `checklists.ver` | Versiones del checklist, de la más nueva a la más vieja: `{ versiones: [{id, version, nombre, activo, created_at, creado_por, creado_por_nombre, items_count, creditos_total}] }`. Acepta el id de cualquier versión |
| GET | `/api/checklists/config` | `checklists.ver` | `{ tipos_por_hotel: bool, hoteles: [{codigo, nombre}] }` — estado del toggle "separar checklists por hotel" |
| PUT | `/api/checklists/config` | `checklists.editar` | Activa/desactiva el toggle. Body `{ tipos_por_hotel: bool }` → `{ tipos_por_hotel }` |
| POST | `/api/checklists/templates` | `checklists.crear_nuevos` | Crear template *(no implementado en MVP)* |
| PUT | `/api/checklists/templates/{id}` | `checklists.editar` | Editar ítems: descripción, orden, `obligatorio`, peso de `creditos`, `es_cambio_sabanas`. Body `{ nombre?, items: [{id?, descripcion, obligatorio, creditos, es_cambio_sabanas?}], hotel_codigo? }`. Con `hotel_codigo` (y el toggle activo) el guardado crea/actualiza el **override de ese hotel** sin tocar el compartido. **Copy-on-write:** no muta el template enviado — crea la versión siguiente y responde `{ template_id, version, items }` con el id **nuevo** (el cliente debe descartar el viejo) |
| GET | `/api/ejecuciones/{id}` | asignada o `habitaciones.ver_todas` | Estado ejecución: `{ ejecucion, items, progreso, rechazo }` (`delay_restante_segundos` salió en la v7.10: ya no hay tiempo mínimo para terminar). `ejecucion.con_cambio_sabanas` (v7.7): si es `false`, `items` y `progreso` vienen sin los ítems «Sábanas» (ver docs/checklist.md §3.9). En la re-limpieza de un rechazo del mismo ciclo, `rechazo` = `{ comentario, auditor_nombre, items: [item_id] }` (si no, `null`) y cada ítem trae `rechazado_por_supervisora` 0/1 (v6.21, ver [checklist.md](checklist.md) §3.8) |
| PUT | `/api/ejecuciones/{id}/items/{item_id}` | asignada | Tap-a-tap. `409 ITEM_NO_APLICA` si es un ítem «Sábanas» y la limpieza no lleva cambio de sábanas (v7.7) |

---

## 8. Auditoría

Ver [auditoria.md](auditoria.md).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/auditoria/bandeja` | `auditoria.ver_bandeja` | Lista pendientes. Por pieza: `id`, `numero`, `piso`, `es_espacio_comun` (v7.19, para ordenar en pantalla), `estado`, `es_nochero`, `chapa` (v7.23: `dia`, `noche` o `dia_noche`), `auditoria_orden`, `se_va_hoy`, `cb_frontdesk_status`, `cloudbeds_room_name`, `hotel_codigo`, `tipo_nombre`, `ejecucion_id`, `trabajador_id` |
| POST | `/api/auditoria/{habitacion_id}` | `auditoria.aprobar` / `.aprobar_con_observacion` / `.rechazar` / `.sin_inspeccion` | Veredicto: `{ veredicto, motivo_id?, items_desmarcados? }`. Desde la v7.3 no hay comentario escrito: el rechazo exige `motivo_id` (lista «rechazo», §18b; 400 `OPCION_REQUERIDA`/`OPCION_INVALIDA`) y al menos un ítem; la observación exige al menos un ítem desmarcado (400 `OBSERVACION_SIN_ITEMS`) y su comentario lo arma el sistema («Observado: …»). v7.11: `veredicto: "sin_inspeccion"` («No se pudo inspeccionar») exige `motivo_id` de la lista «sin_inspeccion» y no admite ítems (400 `ITEMS_DESMARCADOS_NO_APLICABLE`); la pieza queda `aprobada_automatica` como con el cierre de día. Ver [auditoria.md](auditoria.md) §2.4. v7.28: `toallas_recuperadas?` (0 a 50, opcional; vacío = sin dato) exige `toallas.registrar_recuperadas` (403 `PERMISO_INSUFICIENTE`; Recepción también inspecciona y no las anota), vale solo con `aprobado`, `aprobado_con_observacion` o `rechazado` y en piezas de huésped (400 `TOALLAS_NO_APLICA`) y fuera de rango da 400 `TOALLAS_INVALIDAS`. 201 `{auditoria}`, que trae `toallas_recuperadas` (también en `GET /api/auditoria/{id}/historial`). Un rechazo vuelve a dejar pendiente el cambio de sábanas manual que llevó esa limpieza (§5) |
| GET | `/api/auditoria/{id}/historial` | `habitaciones.ver_historial` | Detalle histórico |
| POST | `/api/auditoria/{habitacion_id}/iniciar` | `auditoria.ver_bandeja` | Marca el inicio de la inspección (`ejecuciones_checklist.auditoria_iniciada_at`) de la última ejecución completada; lo dispara el detalle al abrirse. Alimentaba el KPI «tiempo por auditación» (v6.4), retirado en la v7.10; la marca se sigue grabando. Devuelve `{ registrado: bool }` |

---

## 9. Alertas

Ver [alertas-predictivas.md](alertas-predictivas.md).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/alertas/activas` | `alertas.recibir_predictivas` | Top + total |
| GET | `/api/alertas` | `alertas.recibir_predictivas` | Paginado |
| POST | `/api/alertas/{id}/accion` | según acción | Ejecuta botón |
| GET | `/api/alertas/bitacora` | `alertas.recibir_predictivas` | Histórico |
| PUT | `/api/alertas/config` | `alertas.configurar_umbrales` | Editar umbrales |

### Apariencia (Ajustes → Colores)

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/ui-config/colores` | `apariencia.editar` | Colores efectivos + defaults + etiquetas (para el editor) |
| PUT | `/api/ui-config/colores` | `apariencia.editar` | Guardar colores `{ colores: { clave: '#rrggbb' } }`. Claves: `color_estado_*` y `color_hotel_*` (ver `UiConfigService::DEFAULTS`) |

---

## 10. Tickets

Ver [tickets.md](tickets.md). Los tickets incluyen `responsables` (lista de `{id, nombre}`; sin email) además de `asignado_a` (responsable principal, por compatibilidad).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/tickets/para-reportar` | `tickets.crear` | (v7.29) Lo que necesita el modal «Reportar un problema» para preguntar dónde fue: `{hoteles: [{id, nombre}], piezas: [{id, hotel_id, numero}], areas: [{id, hotel_id, nombre}]}`. Solo hoteles activos y piezas o áreas comunes activas, en orden natural (la 9 antes que la 10). Nada del huésped, ni fechas, ni estado, ni el código del hotel. La pieza PRUEBA sale solo con `habitaciones.ver_prueba`. Reemplaza en el modal a `/api/hoteles` y `/api/habitaciones`, que a Aseo, Apoyo y Mantenimiento les daban 403. La clasificación de cada hotel se pide aparte: `GET /api/listas/ticket_tipo` (§18b) |
| POST | `/api/tickets` | `tickets.crear` | Crear (v7.29). Multipart: `formulario=v729` (marca del modal por pasos), `hotel_id`, `tipo_id` (el último nivel elegido de la clasificación del hotel, §18b: un Dónde o un Qué pasó), `habitacion_id` (la pieza o el área común, obligatoria si el lugar la pide; si el lugar no la pide, no va), `comentario?` (v7.9: máx. 500 caracteres; si viene, es la descripción), `prioridad?` (solo con `tickets.editar_prioridad`; si no, `normal`), `usuario_ids[]?` (solo con `tickets.ver_todos`), `fotos[]?` (máx. 3), `idempotency_key` (≤ 64). El **título lo arma el servidor**, de lo grande a lo chico y separado por « · »: «Hotel · Pieza 410 · Inodoro · Fuga de agua», «Hotel · Piscina · Luz o enchufe» (el área con su nombre, sin «Áreas comunes»; sin Qué pasó termina en el Dónde); sin comentario, la descripción es el título. **Orden:** fotos de más (400 `DEMASIADAS_FOTOS`) → reintento: si la `idempotency_key` ya creó un ticket de la misma persona, devuelve ese ticket **sin validar otra vez** (aunque la lista haya cambiado entre medio; un error de validación no gasta la clave, y una clave de otra persona no cuenta como reintento) → formulario → validación → creación. Errores: 409 `FORMULARIO_DESACTUALIZADO` («La app se actualizó. Recarga la página para reportar.», sin `formulario=v729`: una pantalla abierta antes del deploy); 400 `OPCION_REQUERIDA` (sin `tipo_id`), `NIVEL_INCOMPLETO` (eligió solo el Lugar), `OPCION_INVALIDA` (opción inexistente, de otro hotel, de «Clasificación anterior» o apagada ella o algo de arriba), `PIEZA_REQUERIDA` / `AREA_REQUERIDA` (el lugar la pide y no vino), `COMENTARIO_MUY_LARGO`, `PRIORIDAD_INVALIDA`, `TITULO_INVALIDO`, `PARAMETROS_INVALIDOS` (sin `hotel_id`); 404 `LUGAR_INVALIDO` (hotel inactivo, pieza o área de otro hotel o no disponible, PRUEBA sin el permiso, o pieza/área que no calza con el lugar; un solo texto para no revelar qué existe); 403 `PERFIL_NO_ASIGNABLE`. 201 `{ticket, adjuntos, adjuntos_fallidos}`. Un reintento no repite la sincronización con Novedades ni las fotos ya subidas. El copilot crea por el servicio con su propio título, pasa la misma validación del lugar y queda sin clasificar |
| GET | `/api/tickets` | `tickets.ver_todos` | Todos |
| GET | `/api/tickets/mios` | `tickets.ver_propios` | Propios |
| GET | `/api/tickets/{id}` | propietario o `tickets.ver_todos` | Detalle. Desde la v7.29 trae los mismos campos que la fila de la lista (quién lo reportó, responsable, pieza o área y hotel), para que el detalle abierto desde un enlace o un push se vea completo |
| PUT | `/api/tickets/{id}/asignar` | `tickets.ver_todos`; con solo `tickets.ver_propios`, autoasignarse un ticket sin dueño («Tomar») | Asigna uno o varios responsables: `usuario_ids` (array), `usuario_id` o `grupo_rol`. Reemplaza la lista completa (tabla `tickets_asignados`); `asignado_a` conserva al responsable principal si sigue en la lista. Designar a alguien que no es Trabajador exige `tickets.asignar_a_cualquier_perfil` (403 `PERFIL_NO_ASIGNABLE`) |
| PUT | `/api/tickets/{id}/estado` | `tickets.ver_todos` (cualquier transición) o ser **cualquiera de los responsables** (solo `en_progreso` / `resuelto`, y desde la v7.29 solo si el ticket sigue pendiente: un responsable ya no reabre un resuelto; repetir el mismo estado responde 200 sin cambios) | Cambiar estado. Un ticket cerrado da 409 `TICKET_CERRADO` |
| GET | `/api/tickets/{id}/comentarios` | quien puede ver el ticket | Historial de comentarios |
| POST | `/api/tickets/{id}/comentarios` | quien puede ver el ticket | `{opcion_id?, comentario?, avisar_supervisora?}`: una respuesta de la lista «ticket_respuesta» (§18b), un texto de hasta 500 caracteres (v7.19) o ambos, guardados como «Respuesta: texto». Sin ninguno, 400 `OPCION_REQUERIDA`; con más de 500, 400 `COMENTARIO_MUY_LARGO` |

---

## 11. Turnos

Ver [turnos.md](turnos.md).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/turnos` | `turnos.ver` | Catálogo |
| POST | `/api/turnos` | `turnos.crear_editar` | Crear |
| PUT | `/api/turnos/{id}` | `turnos.crear_editar` | Editar |
| GET | `/api/usuarios-turnos` | `turnos.ver` | Asignaciones por rango |
| POST | `/api/usuarios-turnos` | `turnos.asignar_a_usuario` | Asignar turno |
| DELETE | `/api/usuarios-turnos/{id}` | `turnos.asignar_a_usuario` | Quitar |
| POST | `/api/usuarios-turnos/copiar-semana` | `turnos.asignar_a_usuario` | Copiar semana |

### 11b. Cambio Tarea (v7.16)

Ver [cambio-tarea.md](cambio-tarea.md). Horas que alguien de Aseo estuvo hoy en otra área; solo el mismo día.

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/cambio-tarea?hotel=&fecha=` | `cambio_tarea.registrar` | Personal de Aseo del día (turno, piezas, horas en otras áreas), áreas activas y turnos para cargar. Solo hoy salvo `CAMBIO_TAREA_NAVEGAR_DIAS=true` (días pasados, solo lectura) |
| PUT | `/api/cambio-tarea/{usuario_id}` | `cambio_tarea.registrar` | `{fecha, areas: [{area_id, minutos}]}`, juego completo del día. 409 `SOLO_MISMO_DIA` si la fecha no es hoy |

---

## 12. Cloudbeds

Ver [cloudbeds.md](cloudbeds.md).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/cloudbeds/estado` | `cloudbeds.ver_estado_sincronizacion` | Health |
| POST | `/api/cloudbeds/sync` | `cloudbeds.forzar_sincronizacion` | Sync manual |
| GET | `/api/cloudbeds/historial` | `cloudbeds.ver_estado_sincronizacion` | Histórico |
| PUT | `/api/cloudbeds/config` | `cloudbeds.configurar_credenciales` | Editar `cloudbeds_config` |
| GET | `/api/cloudbeds/bloqueos-config` | `cloudbeds.configurar_credenciales` | v7.8: `{mantencion: bool, cerrada: bool}` = ¿al terminar ese bloqueo se genera la limpieza completa? (default `true`, en `alertas_config`). Ver docs/cloudbeds.md §4.5 |
| PUT | `/api/cloudbeds/bloqueos-config` | `cloudbeds.configurar_credenciales` | v7.8: `{mantencion?: bool, cerrada?: bool}`; responde la config completa |

---

## 13. Copilot

Ver [copilot-ia.md](copilot-ia.md).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| POST | `/api/copilot/mensaje` | `copilot.usar_nivel_1_consultas` | Enviar mensaje |
| GET | `/api/copilot/conversaciones` | `copilot.ver_historial_propio` | Propias |
| GET | `/api/copilot/conversaciones/{id}` | propia | Detalle |
| GET | `/api/copilot/conversaciones/todas` | `copilot.ver_historial_todos` | Todas (admin) |
| DELETE | `/api/copilot/conversaciones/{id}` | propia | Borrar |

---

## 14. Homes (agregados)

Endpoints optimizados para cada Home (agrupan datos para evitar N queries).

| Método | Endpoint | Permiso | Descripción | Doc |
|---|---|---|---|---|
| GET | `/api/home/trabajador` | `habitaciones.ver_asignadas_propias` | Datos Home Trabajador. v7.26: `proxima_noche` {numero, hotel_codigo, cuando} si tiene una limpieza de noche que todavía no empieza. v7.28: cada pieza trae `cloudbeds_room_name` (el círculo rosado con el código de camas), `desocupada` y `desocupada_hora` (con `habitaciones.ver_desocupada`; sin él, `false` y `null`) | [home-trabajador.md](home-trabajador.md) |
| GET | `/api/home/supervisora` | `habitaciones.ver_todas` OR `alertas.recibir_predictivas` OR `auditoria.ver_bandeja` | Datos Home Supervisora | [home-supervisora.md](home-supervisora.md) |
| GET | `/api/home/recepcion` | `auditoria.ver_bandeja` | Datos Home Recepción | [home-recepcion.md](home-recepcion.md) |
| GET | `/api/home/admin` | `alertas.recibir_predictivas` OR `kpis.ver_operativas` OR `sistema.ver_salud` OR `ajustes.acceder` | Datos Home Admin | [home-admin.md](home-admin.md) |

---

## 15. Sistema

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/sistema/salud` | `sistema.ver_salud` | Health check (BD, Cloudbeds, usuarios activos, versión) |

---

## 16. Logs

Ver [logs.md](logs.md).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/logs/eventos` | `logs.ver` | `logs_eventos` con filtros |
| GET | `/api/logs/audit` | `logs.ver` | `audit_log` con filtros |

---

## 17. Disponibilidad / Notificaciones

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| POST | `/api/disponibilidad/notificar` | `disponibilidad.notificar_supervisora` | Me marco disponible → alerta P2 |
| GET | `/api/notificaciones` | `notificaciones.ver` | Centro de notificaciones |

---

## 18. Reportes y KPIs

Ver [kpis-sueldos.md](kpis-sueldos.md) (ficha viva de KPIs para el bono de Aseo). Todos requieren `reportes.ver`, salvo los de tickets (v7.29, `reportes.ver_tickets`) y los de corte y horas extras. Filtros de período: `desde`, `hasta` (fecha local `YYYY-MM-DD`) y `hotel` (`ambos`, `1_sur` o `inn`).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/reportes/kpis` | `reportes.ver` | KPIs del equipo y detalle por trabajador para el período |
| GET | `/api/reportes/ficha` | `reportes.ver` | **Ficha de KPIs (v6.4)**: `config` (umbrales σ, min datos, meta cobertura), `trabajadores` (dos etapas A/B, asignadas, cobertura/realización/cumplimiento/calidad, créditos por hab; tiempo promedio y ritmo salieron en la v7.10), `comparativa` (Δ, z y semáforo vs el grupo) y `supervisoras` (sección vs meta + tendencia, con `por_turno` según el calendario de Turnos del trabajador; inspectoras con aporte a cobertura (el tiempo por auditación salió en la v7.10) y, desde v7, `recepcion_aprobadas` / `recepcion_rechazadas` de la inspección pre-entrega y su `recepcion_calidad_pct`). Desde v7 las re-limpiezas por un NO de Recepción no cuentan en ningún KPI de aseo ni de inspección. **`supervisoras` viaja `null` si el usuario no tiene `reportes.ver_supervisoras`** (privacidad jerárquica: solo el nivel de arriba ve la sección de las supervisoras) |
| GET | `/api/reportes/exportar` | `reportes.ver` | Excel con los KPIs del período (desde v6.16.1 incluye «Habitaciones limpiadas») |
| GET | `/api/reportes/resumen-mensual` | `reportes.ver` | Resumen del mes por trabajador = la ficha del mes: `habitaciones`, `rechazadas`, `creditos`, `creditos_asignados`, `eficiencia_pct` (desde v6.15; antes `creditos_maximos`), `limpiadas` (= `habitaciones` + `rechazadas`). Desde v6.15.1 también `rut`, `jornada`, `dias_trabajados`, `observaciones` (casillas del checklist desmarcadas por el auditor) y `bono` (columnas de la planilla «KPI ASEO» de RRHH: `base`, `act_dia`, `observadas_pct`, `eficacia_pct`, `logro_pct`, `factor_peso`, `resultado_pct`, `extras`), más `corte` del mes (`{valor, mes_origen, propio}`). Desde noviembre de 2026 (v7.18), `por_hora: true`: `bono` trae `act_hora` en vez de `act_dia`, cada fila trae `horas_aseo` (`turno`, `extras`, `otras_areas`, `aseo`, `minutos_aseo`, `dias_estimados`, `estado`: `ok`, `sin_jornada`, `sin_horas`) y `corte` agrega `unidad` y `derivado` |
| PUT | `/api/reportes/corte-hab-dia` | `reportes.editar_corte` | Fija el corte del bono de aseo para un mes: `{anio, mes, valor}`. Hasta octubre de 2026 va por día de jornada completa (1–100, un decimal); desde noviembre, por hora (0,50–6,00, dos decimales), la misma base para jornada completa y parcial. Los meses siguientes sin valor propio lo heredan. 400 `CORTE_INVALIDO` |
| GET | `/api/reportes/horas-extras?anio=` | `horas_extras.registrar` | (v7.17) Cuadrícula del año (por defecto el año en curso, desde 2026): `personas` de Aseo con sus `meses` (`'YYYY-MM' → horas`), `meses_editables`, `mes_inicio`, `dia_plazo` y `hoy`. 400 `ANIO_INVALIDO`. Ver [horas-extras.md](horas-extras.md) |
| PUT | `/api/reportes/horas-extras/{usuario_id}` | `horas_extras.registrar` | (v7.17) Total de horas extras de la persona en un mes: `{mes: 'YYYY-MM', horas}` (de media en media hora, hasta 100; `null`, vacío o 0 lo borra). Solo hasta el 6 del mes siguiente: 409 `FUERA_DE_PLAZO` / `ANTES_DE_INICIO`; 400 `HORAS_INVALIDAS`, `MES_INVALIDO`, `NO_ES_DE_ASEO` |
| GET | `/api/reportes/exportar-mensual` | `reportes.ver` | `.xlsx` del mes con tres pestañas: «Aseo» («Trabajadores» hasta la v7.14; resumen por trabajador del hotel elegido, con RUT, «Hab. limpiadas» y las columnas del bono de aseo de RRHH), «Supervisores» (inspecciones por inspector, un bloque por hotel y uno con el total, siempre los dos hoteles) y, desde v7.1, «Recepción» (producción de la inspección pre-entrega por recepcionista, igual por bloques). Hasta el 04/10/2026 era un CSV solo de trabajadores |
| GET | `/api/reportes/resumen-mensual-auditores` | `reportes.ver` | Resumen del mes de inspecciones por inspector: `total`, `aprobadas`, `aprobadas_observacion`, `rechazadas`, `observaciones` (casillas que desmarcó) y, desde v7, `recepcion_aprobadas` / `recepcion_rechazadas` (de las piezas que aprobó, lo que Recepción aprobó y no aprobó para entregar en el mes; desde v7.1, solo las revisadas mientras la pieza seguía aprobada) y `recepcion_calidad_pct` ((aprobadas − rechazadas) ÷ (aprobadas + rechazadas) × 100, mínimo 0, `null` sin revisiones) |
| GET | `/api/reportes/recepcion-mensual` | `reportes.ver` | (v7.2, pestaña Mensual) `?anio&mes&hotel` → `{total, por_recepcionista: [{usuario_id, nombre, inspecciones}]}`: cuántas inspecciones pre-entrega hizo cada recepcionista en el mes, una por limpieza, sin SÍ/NO; `total` = la suma (igual que la hoja «Recepción» del Excel mensual) |
| GET | `/api/reportes/auditorias-pendientes` | `reportes.ver` | Piezas limpiadas hoy sin veredicto, por turno |
| GET | `/api/reportes/exportar-auditorias-pendientes` | `reportes.ver` | Excel de las inspecciones pendientes de hoy |
| GET | `/api/reportes/revision-entrega` | `reportes.ver` | Sección «Inspección pre-entrega (Recepción)» (v7): `resumen {total, si, no, pct_no, a_sucia}`, `por_motivo` (solo NO), desde v7.1 `por_recepcionista` (`[{usuario_id, nombre, inspecciones, si, no, pct_no}]`: una por limpieza —revisar de nuevo la misma pieza sin re-limpieza no suma— y, dentro de una limpieza, el NO manda), `historial` (máx. 500, `truncado`) y `filtros`. Lee solo `revisiones_entrega`: ningún KPI cambia. Ignora `usuario_id` |
| GET | `/api/reportes/toallas` | `reportes.ver` | (v7.28, Reportes → Operaciones → Toallas) `?desde&hasta&hotel` → `{totales, por_dia, por_pieza, filtros}`: lo que entrega Recepción contra lo que recupera Aseo. Cada nivel trae `entregadas_pre_entrega` (las del SÍ de la pre-entrega), `adicionales`, `entregadas` (las dos), `recuperadas` (de las inspecciones), `diferencia` (entregadas − recuperadas) e `inspecciones_sin_dato` (aprobadas, con observación o rechazadas sin el número). `por_dia` suma `fecha`; `por_pieza`, `habitacion_id`, `numero`, `hotel_codigo` y `detalle` (`[{tipo: pre_entrega\|adicionales\|recuperadas, cantidad, persona, fecha, hora, cuenta, …}]`). Si una pieza recibe más de un SÍ el mismo día vale el último (los anteriores van con `cuenta: false`); las recuperadas son de todas las inspecciones, también la de un rechazo y la de su re-limpieza. No cuentan las habitaciones de prueba ni las áreas comunes |
| GET | `/api/reportes/toallas/exportar` | `reportes.ver` | (v7.28) El mismo reporte en `.xlsx` (`toallas_{desde}_{hasta}.xlsx`) con tres hojas: «Por día» (con fila TOTAL), «Por pieza» y «Detalle» |
| GET | `/api/reportes/tickets` | `reportes.ver_tickets` | (v7.29, Reportes → Operaciones → Tickets) `?desde&hasta&hotel&lugar&donde&que_paso` → `{filtros, hoy, config, opciones, hoteles, resumen, por_hotel, por_lugar, hotel_x_lugar, por_dia, comparativo, por_pieza, por_persona}`. `config` = `{alza_pct, min_muestra}` (Ajustes → Alertas, [ajustes.md](ajustes.md) §4). `opciones.lugares` trae los filtros en cascada (`[{clave, nombre, donde: [{clave, nombre, que_paso: [...]}]}]`): lo que quien reporta ve hoy más lo que tiene tickets, del hotel elegido o de todos. **Filtros de clasificación por clave y en cascada:** las claves son el nombre sin tildes ni mayúsculas (`n:…`), así que con los dos hoteles se agrupa por nombre; hay claves propias para «Clasificación anterior» (`e:anterior`), «(sin clasificar)» (`e:sin_clasificar`) y «(sin detalle)» (`e:sin_detalle`). `donde` sin `lugar`, o `que_paso` sin `donde`, se ignoran, igual que una clave que no existe; `filtros` devuelve lo que de verdad se aplicó. `hasta` se corta en hoy. **Comparativo (R9):** si el período empieza el día 1 y termina el último día de ese mes, o termina hoy dentro de ese mes (el mes en curso), es **mes calendario** y se compara con el mes anterior completo; si no, con el período del mismo largo justo antes. La variación es en tickets por día; «sin base para comparar» si el anterior tiene menos de `min_muestra`. `por_persona` (R5 y R6) viaja `null` sin `reportes.ver_tickets_personas`. La PRUEBA queda fuera. La 1.ª respuesta se deriva de `audit_log` y comentarios. Ver [tickets.md](tickets.md) §9 |
| GET | `/api/reportes/tickets/exportar` | `reportes.ver_tickets` | (v7.29) El mismo reporte, con los mismos filtros, en `.xlsx` (`tickets_{desde}_{hasta}.xlsx`): «Resumen», «Por lugar», «Hotel x lugar», «Por día», «Comparativo», «Por pieza o área», «Quién reporta» y «Por persona» (estas dos solo con `reportes.ver_tickets_personas`) y «Datos» (una fila por ticket con una columna por nivel de la clasificación; sin título, descripción ni nombres de personas) |

Páginas (v7.28): Reportes se divide en `GET /reportes` = «Reportes · RRHH» (KPIs, mensual, bono, horas extras), con `reportes.ver`, y `GET /reportes/operaciones` = «Reportes · Operaciones», con `reportes.ver` (pestaña Toallas) **o**, desde la v7.29, `reportes.ver_tickets` (pestaña Tickets); con ninguno de los dos, `/reportes/operaciones` redirige a `/home`. En el celular se llega por el botón «Más» de la barra.

---

## 18b. Listas de selección (v7.3)

Gerencia (10/10/2026): las acciones no llevan cuadro de texto, se elige de una lista. Ver [ajustes.md](ajustes.md) §2.3. Excepción: los tickets tienen un comentario escrito opcional al crear (v7.9), en el detalle y al cerrar (v7.19). Listas: `rechazo`, `sin_inspeccion` (v7.11, motivo de «No se pudo inspeccionar»), `reasignar`, `area_apoyo` (v7.16, «Cambio Tarea»), `saltar`, `no_recepcion` (motivos del NO de la inspección pre-entrega, tabla propia), `nota_recepcion`, `ticket_tipo` (v7.29: árbol por hotel, ver abajo) y `ticket_respuesta`. Las opciones no se borran: se desactivan.

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/listas` | `listas.editar` | `{listas: [{lista, activas, total}]}` para las tarjetas de Ajustes. En `ticket_tipo` (v7.29) cuenta solo las listas de los hoteles (no «Clasificación anterior») y suma `hoteles: [{id, nombre, lugares}]` (los hoteles activos y cuántos lugares activos tiene cada uno), de donde el editor saca el selector de hotel |
| GET | `/api/listas/{lista}` | sesión | `{opciones: [{id, nombre, activo, orden}], max_nombre}` activas y en orden, para elegir en la acción; `max_nombre` es el largo máximo de un nombre en esa lista. Con `?todos=1` (exige `listas.editar`) también las desactivadas. 404 `LISTA_INVALIDA`. **`ticket_tipo` (v7.29)** acepta `?hotel_id=N` (opcional; si no es un número, 400 `PARAMETROS_INVALIDOS`) y devuelve los nodos del árbol en su orden (cada lugar seguido de sus dónde y cada dónde de sus qué pasó): sin `todos=1`, solo los que se ven al reportar, `{id, nombre, hotel_id, padre_id, pide, orden, nivel}`; con `todos=1`, todos, más `activo`, `hijos_activos`, `activo_rama` y `visible` para los avisos del editor. `nivel`: 1 = Lugar, 2 = Dónde, 3 = Qué pasó; `pide`: `pieza`, `area` o `null` |
| POST | `/api/listas/{lista}` | `listas.editar` | `{nombre, padre_id?, hotel_id?}` (2–60; 2–40 en `ticket_tipo`). 201 `{id}`; queda al final de sus hermanos. 409 `OPCION_DUPLICADA` (sin distinguir mayúsculas ni tildes; en `ticket_tipo`, solo entre hermanos). En `ticket_tipo`: `padre_id` 0 (o sin él) crea un Lugar del `hotel_id`; con `padre_id`, el hijo hereda el hotel del padre. Errores nuevos (v7.29): 400 `HOTEL_INVALIDO` (hotel inexistente o inactivo), `PADRE_INVALIDO` (padre inexistente, de «Clasificación anterior» o de otro hotel, o `padre_id`/`hotel_id` en una lista plana), `PARAMETROS_INVALIDOS` (`padre_id` u `hotel_id` que no es un número), `NIVEL_MAXIMO` (debajo de un Qué pasó), `OTRO_EN_QUE_PASO` («Otro» en Qué pasó). La marca `pide` no se pone desde la API |
| PUT | `/api/listas/{lista}/{id}` | `listas.editar` | `{nombre?, activo?}` (`activo` booleano). 404 `OPCION_NO_ENCONTRADA` (también una opción de «Clasificación anterior», que no se edita), 409 `OPCION_DUPLICADA` / `ULTIMA_OPCION_ACTIVA` (solo listas planas). En `ticket_tipo` (v7.29): 409 `LUGAR_FIJO` al desactivar «Pieza» o «Áreas comunes» (sí se renombran), 400 `OTRO_EN_QUE_PASO` al renombrar un Qué pasó a «Otro» |
| PUT | `/api/listas/{lista}/orden` | `listas.editar` | `{ids: [...]}` con TODAS las opciones de la lista en el orden nuevo; en `ticket_tipo`, todos los hermanos del nivel abierto (los del primer id). 409 `ORDEN_DESACTUALIZADO` si no coinciden |

**`ticket_tipo` desde la v7.29** es la «Clasificación de problemas»: un árbol **por hotel**, Lugar › Dónde › Qué pasó (columnas `hotel_id`, `padre_id` y `pide` de `listas_opciones`, UNIQUE por lista, hotel, padre y nombre). Las opciones de antes cuelgan, apagadas, de la raíz común «Clasificación anterior» (`hotel_id` 0), de solo lectura. Reglas completas en [ajustes.md](ajustes.md) §2.3.1.

Página: `GET /ajustes/checklists` (`checklists.editar` o `listas.editar`; v7.28: también entra quien tiene solo `sabanas.editar_opciones`, a la pestaña «Sábanas», §5b), pestaña «Listas» (`#listas`). Hasta la v7.2 los motivos del NO se editaban con `GET/POST/PUT /api/revision-entrega/motivos*` (`revision_entrega.configurar`): esos endpoints ya no existen.

---

## 19. Inspección pre-entrega (v7; en código «revision_entrega»)

Ver [revision-entrega.md](revision-entrega.md). Recepción revisa una pieza antes de entregarla al huésped. Nunca escribe `auditorias`. La re-limpieza que pide la supervisora por un NO no cuenta en los KPIs de aseo ni de inspección; el NO se ve por supervisora en la columna «Recepción» de Reportes (§18).

| Método | Endpoint | Permiso | Descripción |
|---|---|---|---|
| GET | `/api/revision-entrega/formulario` | `revision_entrega.registrar` | Lo que necesita la ventana del NO: `motivos` activos y `no_ensucia` (interruptor). La inspección vigente de cada pieza viaja en `GET /api/habitaciones` (`revision_vigente`) |
| POST | `/api/revision-entrega` | `revision_entrega.registrar` | Multipart (o JSON sin foto): `habitacion_id`, `resultado` (`si`/`no`), `motivo_id` (obligatorio si `no`), `foto` (opcional, solo con `no`), `idempotency_key` (≤64). 201 `{revision, repetida: false, foto_fallida}`; misma clave → 200 `{repetida: true}` sin re-avisar. La foto nunca hace fallar el NO: si no se guardó, `foto_fallida` dice por qué. v7.28: el SÍ exige `toallas` (las que Recepción dejó en la pieza, 0 a 50; en el NO se ignoran) y la revisión las trae (`null` en el NO y en los SÍ de antes); con la misma clave pero otro número no es un reintento: se guarda como revisión nueva (corrección; en el reporte de toallas vale el último SÍ del día, §18). Con el interruptor prendido, un NO sobre una pieza aprobada la pasa a `sucia` y avisa `dirty` a Cloudbeds (`revision.paso_a_sucia`). Errores: 400 `PARAMETROS_INVALIDOS`/`RESULTADO_INVALIDO`/`MOTIVO_REQUERIDO`/`COMENTARIO_LARGO`/`TOALLAS_REQUERIDAS`/`TOALLAS_INVALIDAS` (v7.28), 404 `HABITACION_NO_ENCONTRADA`/`MOTIVO_NO_ENCONTRADO`, 413 `CUERPO_MUY_GRANDE` (superó `post_max_size`) |
| GET | `/api/revision-entrega/config` | `revision_entrega.configurar` | `{no_ensucia: bool}` (default `false`) |
| PUT | `/api/revision-entrega/config` | `revision_entrega.configurar` | `{no_ensucia: bool}`: si un NO devuelve la pieza aprobada a sucia (guardado en `alertas_config` `revision_entrega_no_ensucia`) |
| POST | `/api/revision-entrega/{id}/relimpiar` | `asignaciones.asignar_manual` | «Re-limpiar» de la supervisora: `{trabajador_id, prioridad}` (`prioridad: true` exige además `asignaciones.reordenar_cola_trabajador`, si no 403 `SIN_PERMISO`). Asigna hoy la pieza de un NO vigente sobre una pieza aprobada (como reasignar: pasa a sucia + `dirty` a Cloudbeds, aviso a la trabajadora con el motivo) y, con prioridad, la deja primera en su cola. 200 `{revision}` (con `relimpieza_trabajador`). Errores: 400 `PARAMETROS_INVALIDOS`, 404 `REVISION_NO_ENCONTRADA`/`TRABAJADOR_NO_ENCONTRADO`, 409 `RELIMPIEZA_NO_APLICA` (no es un NO sobre una pieza aprobada)/`REVISION_NO_VIGENTE` (la pieza cambió de estado). La limpieza que la rehace no cuenta en los KPIs |

No hay pantalla aparte: se inspecciona desde la tarjeta de cada pieza en `GET /habitaciones`. Página de configuración: `GET /ajustes/revision-entrega` (`revision_entrega.configurar`, si no → `/ajustes`). Las fotos se sirven por `GET /uploads/revision-entrega/AAAA/MM/{hex16}.webp`. Una clave de idempotencia vale como reintento solo si es la misma pieza, la misma respuesta y sigue siendo la última revisión de esa pieza; si no, la revisión se guarda como nueva.

Edificios (v7): `GET /api/edificios` sigue con `habitaciones.ver_todas` (filtros de Habitaciones); `POST`/`PUT`/`DELETE /api/edificios*` y la página `GET /edificios` exigen `habitaciones.gestionar_edificios` (sin permiso, la página redirige a `/ajustes`). `PUT /api/alertas/config` acepta solo las claves de Ajustes → Alertas (400 `CLAVE_INVALIDA`).

---

## 20. Rate limiting

**Fuera del MVP.** Post-MVP: rate limit por IP:
- 5 intentos de login / 15 min.
- 100 requests / min en endpoints autenticados.

---

## 21. Referencias cruzadas

Cada sección enlaza al doc de detalle correspondiente. Este índice es la fuente maestra — si un endpoint no aparece aquí, no existe en el backend.
