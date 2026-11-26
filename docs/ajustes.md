# Ajustes — módulo de configuración

**Versión:** 1.0 — 2026-04-14

Documenta el módulo `/ajustes`: secciones, permisos y UI.

---

## 1. Alcance

`/ajustes` es un módulo separado de las Homes. Todas las Homes tienen un link de acceso (tab, sidebar o menú) cuando el usuario tiene `ajustes.acceder`.

Las **secciones internas** se filtran por permisos específicos. Un usuario con `ajustes.acceder` pero sin permisos de gestión solo verá "Mi cuenta".

**Cómo se llega (v7.28, pedido del 16/11/2026 y Nicolás, 17/11/2026):** Reportes salió de Ajustes (§2.2) y tiene su
propio acceso.
- **Menú lateral (escritorio):** ítem «Reportes» (con `reportes.ver` **o**, desde la v7.29, `reportes.ver_tickets`)
  que se despliega en **RRHH** (`/reportes`, la pantalla de siempre, solo con `reportes.ver`) y **Operaciones**
  (`/reportes/operaciones`: pestaña Toallas con `reportes.ver` y pestaña Tickets con `reportes.ver_tickets`); queda
  abierto si estás en una de las dos. Con solo `reportes.ver_tickets`, «Reportes» lleva directo a Operaciones.
  «Ajustes» sigue como ítem propio, al final.
- **Barra de abajo (celular):** nombres cortos **«Piezas»**, **«Inspec.»** y **«Asignar»** (el menú lateral y el
  título de cada pantalla siguen con el nombre completo). Con cualquiera de los dos permisos de reportes, el último
  botón es **«Más»** (ícono +), que abre la lista **Reportes · RRHH** (solo con `reportes.ver`), **Reportes ·
  Operaciones** (su detalle dice «Toallas», «Tickets» o «Toallas y tickets», según lo que se ve) y **Ajustes** (así
  Supervisora y Admin quedan con 7 botones + Salir). Sin ninguno de los dos, «Ajustes» sigue como botón directo.

---

## 2. Estructura

### 2.1 Layout

- **Desktop:** sidebar izquierda con lista de secciones + área de contenido a la derecha.
- **Móvil:** lista vertical de secciones (drill-down al tocar una).

Header común: breadcrumb "Ajustes > {sección}", botón volver (móvil).

### 2.2 Secciones

| Sección | Permiso requerido | Detalle |
|---|---|---|
| Mi cuenta | (todos) | §6 |
| Roles y Permisos | `permisos.asignar_a_rol` | §3 |
| Usuarios | `usuarios.ver` | delega a [usuarios.md](usuarios.md) |
| Turnos | `turnos.ver` | delega a [turnos.md](turnos.md) |
| Checklists y listas | `checklists.editar`, `listas.editar`, `tareas.editar`, `tareas.ver` o `sabanas.editar_opciones` | Una pestaña por permiso: «Checklists» (`checklists.editar`) delega a [checklist.md](checklist.md) §2; «Listas» (v7.3, `listas.editar`) = §2.3; «Tareas» (v7.27, `tareas.ver` / `tareas.editar`) delega a [areas-comunes.md](areas-comunes.md) §9; «Sábanas» (v7.28, `sabanas.editar_opciones`) = §2.4 |
| Hora de la tarde | `habitaciones.configurar_hora_tarde` | v7.23: desde qué hora (16:00 por defecto, de 12:00 a 20:00) las piezas Día/Noche vuelven a sucias para su segundo aseo. Solo Admin. Ver [nocheros.md](nocheros.md) |
| Inspección pre-entrega | `revision_entrega.configurar` | Qué hace un NO de Recepción (solo avisar / además devolver la pieza aprobada a sucia). Desde la v7.3 los motivos se editan en «Checklists y listas». Delega a [revision-entrega.md](revision-entrega.md) (v7) |
| Edificios y Mapeo | `habitaciones.gestionar_edificios` | Edificios y edificio/piso de cada pieza. Antes de la v7 se veía con `habitaciones.ver_todas` (Recepción incluida) |
| Colores | `apariencia.editar` | Colores de tarjetas por estado y hotel: la supervisora elige un color base por concepto (key-value en `ui_config`); el backend deriva variantes claro/oscuro (`Helpers\Colores`) y el layout las inyecta como CSS vars para las clases `.chip-estado-*` / `.hotel-accent-*` de custom.css. Endpoints en [api-endpoints.md](api-endpoints.md) |
| Alertas | `alertas.configurar_umbrales` | §4 |
| Cloudbeds | `cloudbeds.configurar_credenciales` | §5 |
| Logs | `logs.ver` | delega a [logs.md](logs.md) |
| Versiones | (todos) | §8 |

**Reportes ya no está en Ajustes (v7.28, pedido del 16/11/2026):** hasta la v7.27 la lista de Ajustes tenía una
tarjeta «Reportes» (con `reportes.ver`). Salió a su propio ítem del menú y se divide en RRHH y Operaciones (ver §1).
El permiso no cambia: `reportes.ver` sigue abriendo las dos pantallas. Desde la v7.29, `reportes.ver_tickets` abre
además Operaciones con su pestaña Tickets; sin ninguno de los dos, `/reportes/operaciones` redirige a `/home`.

### 2.3 Listas de selección (v7.3)

Pedido de gerencia (10/10/2026): **las acciones no llevan cuadro de texto, se elige de una lista** que se edita
acá. Pestaña «Listas» de **Ajustes → Checklists y listas** (`views/ajustes/listas-opciones.php`, componente en
`views/recursos/ajustes/listas-opciones.js`). Permiso **`listas.editar`**, solo Admin por defecto (se puede dar a
otro rol desde Roles y permisos).

| Lista | Lo ve | Cuándo | Se guarda |
|---|---|---|---|
| `rechazo` | Supervisora | Al rechazar en la inspección, además de los ítems fallidos | `auditorias.motivo_id` + el nombre en `comentario` |
| `sin_inspeccion` (v7.11) | Supervisora | «No se pudo inspeccionar» (ya hay un huésped…); la pieza sale de la bandeja ([auditoria.md](auditoria.md) §2.4) | `auditorias.motivo_id` + el nombre en `comentario` |
| `reasignar` | Supervisora | Al reasignar una pieza (ventana o arrastre en el tablero) | `audit_log` (`asignacion.reasignar`: `motivo` + `opcion_id`) |
| `area_apoyo` (v7.16) | Supervisora | «Cambio Tarea»: a qué otra área fue a apoyar alguien de Aseo ese día ([cambio-tarea.md](cambio-tarea.md)) | `horas_otras_areas.area_id` |
| `saltar` | Trabajadora | «No puedo limpiarla / terminarla ahora» | `audit_log` y la alerta P2 (`motivo` + `opcion_id`) |
| `no_recepcion` | Recepción | NO de la inspección pre-entrega | `revisiones_entrega.motivo_id` (tabla propia `motivos_revision_entrega`) |
| `nota_recepcion` (v7.4) | Recepción | Mensaje a la mucama (detalle de la pieza y menú de Habitaciones); **se pueden elegir varias** | `habitaciones.nota_recepcion` (los nombres unidos con « · ») |
| `ticket_tipo` (v7.4; v7.29 «Clasificación de problemas», un árbol por hotel, ver abajo) | Quien reporta | Al reportar un problema: el lugar, dónde fue y qué pasó (opcional) | `tickets.tipo_id` (el último nivel elegido) + el título armado «Hotel · Lugar · Dónde · Qué pasó»; sin comentario, el título es también la descripción |
| `ticket_respuesta` (v7.4) | Quien atiende | Respuesta al comentar un ticket; desde la v7.19 se le puede sumar texto | `tickets_comentarios.comentario` (el nombre, o «nombre: texto») |

**Aprobar con observación no tiene lista:** la observación son las casillas que la supervisora desmarca (decisión
de Nicolás, 10/10/2026).

**Pantalla:** una tarjeta por lista, agrupadas por quién la usa (Supervisora / Trabajadora / Recepción / Tickets), con «Lo ve:
… al …» y cuántas opciones activas tiene. Al tocarla se abre el editor (hoja desde abajo en el teléfono): ↑↓ para
ordenar, lápiz para renombrar, interruptor para activar/desactivar, «+ Agregar» y **«Así lo ve …»**, los botones tal
como los verá quien elige. Todo se guarda al instante.

**Reglas** (`Services\ListasOpcionesService`):
- Nombre de 2 a 60 caracteres (40 en la clasificación de problemas); sin duplicados en la misma lista (sin
  distinguir mayúsculas ni tildes, en PHP; en la clasificación, solo entre hermanos).
- **No se borran**: se desactivan y el historial las conserva. Cada lista plana conserva **al menos una activa**
  (409 `ULTIMA_OPCION_ACTIVA`); la clasificación de problemas no tiene esa regla (ver abajo).
- Ordenar exige mandar todas las opciones de la lista (409 `ORDEN_DESACTUALIZADO` si cambió entre medio); en la
  clasificación, todos los hermanos del nivel abierto.
- Las acciones validan que la opción siga activa (400 `OPCION_INVALIDA`) y sin opción responden 400
  `OPCION_REQUERIDA`. En el rechazo, saltar y reasignar se guarda el **nombre** tal como se vio: renombrar después
  no cambia el historial (en el NO de Recepción sí, porque guarda el id, como desde la v7).
- Ninguna opción tiene comportamiento especial («Huésped no ha salido» hace lo mismo que las demás): todas se
  pueden renombrar o desactivar.

Endpoints en [api-endpoints.md](api-endpoints.md) §18b.

#### 2.3.1 Clasificación de problemas por hotel (v7.29)

La lista `ticket_tipo` dejó de ser plana: es la **«Clasificación de problemas»**, un árbol aparte **por hotel**
(decisiones de la v7.29 en `build/decisiones-v729.md`, 13 a 24). Cómo se usa al reportar, el título y los reportes:
[tickets.md](tickets.md) §5.1 y §9.

- **Niveles:** **Lugar › Dónde › Qué pasó.** «Qué pasó» es el último y es opcional al reportar: agregar algo debajo
  de un Qué pasó da 400 `NIVEL_MAXIMO`. «Dónde» es la cosa concreta (cama, ducha, inodoro…); baño y habitación no
  son un nivel. El número de pieza y el nombre del área común tampoco son niveles: los pide el lugar.
- **Un hotel, una lista.** Arriba del editor se elige el hotel, que se ve en grande; se edita su lista entera. Lo
  común queda repetido en cada hotel. Quien tiene `listas.editar` edita las listas de **todos** los hoteles. La
  lista inicial es la misma para los dos (`database/seeds/ticket_tipo_arbol.php`: «Pieza», «Áreas comunes»,
  «Recepción» y «Otro lugar», con sus dónde y qué pasó). No hay «copiar de otro hotel»: un hotel nuevo se siembra en
  su deploy (`scripts/migrate-add-clasificacion-tickets.php --hotel=<codigo>`); mientras tanto el editor dice «Este
  hotel todavía no tiene su lista» y no ofrece «Agregar».
- **Navegación:** «Abrir» baja un nivel (Lugar → Dónde → Qué pasó); las migas y «Volver» (44 px) suben. «Así lo ve»
  muestra los botones de ese nivel tal como aparecen al reportar, con la pregunta del nivel («¿En qué lugar?»,
  «¿Dónde?», «¿Qué pasó? (opcional)») y solo lo que de verdad se ve.
- **Lugares fijos «Pieza» y «Áreas comunes»** en cada hotel. «Pieza» pide el número de pieza y «Áreas comunes»
  pide cuál área común del hotel. Llevan el distintivo **«Pide el número de pieza»** o **«Pide el área»**. Se pueden
  renombrar y ordenar, pero no desactivar (409 `LUGAR_FIJO`; el interruptor sale gris y avisa). La marca (`pide`) no
  se edita desde la app: solo la pone la siembra, así que un lugar agregado a mano nunca pide pieza ni área.
- **Nombres:** de 2 a **40 caracteres**, únicos **entre hermanos** (el mismo padre en el mismo hotel), sin
  distinguir mayúsculas ni tildes (409 `OPCION_DUPLICADA`, «en este nivel»). El mismo nombre puede repetirse en
  otro lugar o en otro hotel.
- **«Otro»** va solo en Lugar («Otro lugar») y en Dónde («Otro»). En Qué pasó no se puede crear ni **renombrar** una
  opción a «Otro» (400 `OTRO_EN_QUE_PASO`; se compara sin tildes, mayúsculas ni signos): ese nivel es opcional y
  quien no encuentra el detalle lo deja vacío.
- **Sin «al menos una activa».** Se puede apagar el último dónde de un lugar. El editor avisa: un lugar sin dónde
  activos lleva «Sin «dónde» activos: no aparece al reportar», y al abrir algo que está bajo una opción apagada sale
  «Está dentro de algo apagado: lo de este nivel no aparece al reportar». Lo que se ve al reportar lo define una sola
  función (`ListasOpcionesService::nodos()`): activo él y todo lo de arriba y, si es un lugar, con algún dónde
  activo.
- **No se borra ni se mueve de rama**: solo renombrar, agregar, activar/desactivar y ordenar. Sin buscador.
- **«Clasificación anterior»:** las opciones de la lista plana de antes (v7.4 a v7.28) cuelgan, apagadas y con su
  mismo id, de esta raíz común (sin hotel). Es de **solo lectura**: no aparece en el editor ni al reportar, y la API
  no la deja tocar (renombrar o apagar da 404 `OPCION_NO_ENCONTRADA`, agregar debajo 400 `PADRE_INVALIDO`, ordenarla
  409 `ORDEN_DESACTUALIZADO`). Los tickets viejos la conservan y en Reportes salen en la fila «Clasificación
  anterior». Una base nueva no la tiene.
- **Renombrar no cambia los títulos ya guardados:** el título del ticket se arma al crearlo y queda escrito. Los
  reportes, en cambio, leen el nombre actual de la opción.
- **Reportes con los dos hoteles juntos agrupan por nombre** (sin tildes ni mayúsculas). Si un hotel renombra un
  lugar que el otro tiene igual (por ejemplo «Recepción» → «Mesón»), al juntar hoteles sale como **fila aparte**.

### 2.4 Sábanas por pieza: opciones «Cada N días» (v7.28)

Pedido del 16/11/2026. Pestaña «Sábanas» de **Ajustes → Checklists y listas** (`views/ajustes-checklists.php`,
`#sabanas`). Permiso propio **`sabanas.editar_opciones`**: Admin y Supervisora por defecto (decisión de Nicolás,
17/11/2026: la Supervisora maneja estas opciones sin poder editar los checklists). Con solo este permiso, la tarjeta
«Checklists y listas» aparece igual y abre en esta pestaña.

Son las opciones que Supervisora y Recepción eligen para una pieza desde su tarjeta (menú ⋮ → «Sábanas», con la
fecha hasta la que vale; ver [habitaciones.md](habitaciones.md) §8.3). Sin opción, o vencida, la pieza sigue la
regla del hotel; la salida del huésped siempre lleva sábanas. La regla completa está en
[ocupacion-y-sabanas.md](ocupacion-y-sabanas.md).

**Pantalla:** un campo «Nueva opción: cada cuántos días» con «Agregar» y la lista de opciones, cada una con su
interruptor Activa / Desactivada. En el celular las pestañas de la página van sin ícono y, si no caben (el Admin ve
las 4), se deslizan dentro de su barra (nunca la página).

**Reglas** (`Services\SabanasOpcionesService`, tabla `sabanas_opciones`):
- Parte con **5 y 7 días** (`database/seeds/sabanas_opciones.php`).
- Días de 1 a 30 (400 `DIAS_INVALIDOS`). El nombre sale solo: «Cada N días» («Todos los días» si es 1).
- Sin duplicados (409 `OPCION_DUPLICADA`; si la que existe está desactivada, el mensaje pide activarla).
- **No se borran:** se desactivan. Desactivar solo la saca de la lista para elegir: las piezas que ya la tienen la
  usan hasta su fecha.

**Endpoints:** `GET /api/sabanas/opciones` (las activas; basta la sesión, lo pide la ventana de la tarjeta) y con
`?todas=1` también las desactivadas; `POST /api/sabanas/opciones` `{cada_n_dias}`; `PUT /api/sabanas/opciones/{id}`
`{activo: bool}` (404 `OPCION_NO_ENCONTRADA`). `?todas=1`, crear y cambiar exigen `sabanas.editar_opciones`.

---

## 3. Roles y Permisos — matriz editable

Permiso: `permisos.asignar_a_rol`.

### 3.1 UI

Tabla:
- Filas = permisos (agrupados por categoría con headers: Habitaciones, Auditoría, etc.).
- Columnas = roles (4 por default + los creados).
- Celdas = checkbox.

Al tocar un checkbox:
- Optimistic update.
- PUT `/api/roles/{rol_id}/permisos/{permiso_codigo}` `{ "asignado": true | false }`.
- Si el backend rechaza (safeguard último admin), revierte.

### 3.2 Acciones

- **Crear rol nuevo** (botón "+" top): modal con nombre + descripción.
- **Editar rol**: lápiz junto al nombre.
- **Eliminar rol**: icono trash — solo si `es_sistema=0` y no tiene usuarios asignados.

### 3.3 Safeguards

Toda edición de permisos pasa por el backend que valida:
- Siempre debe haber ≥1 usuario activo con `permisos.asignar_a_rol`.
- Si la operación deja al sistema sin ello → 409 `ULTIMO_ADMIN`.

---

## 4. Alertas (config de umbrales)

Permiso: `alertas.configurar_umbrales`.

UI (`views/ajustes-alertas.php`): formulario con los campos de `alertas_config`. Cada campo muestra su default al
lado y se resalta en amarillo si se cambió y no se ha guardado. Los defaults viven en
`AlertasService::CONFIG_DEFAULTS` (sin SQL: una clave sin fila en la tabla usa su default).

Alertas predictivas:
- `margen_seguridad_minutos` (input número, default 15).
- `fin_turno_anticipo_minutos` (default 30).
- `recalculo_intervalo_minutos` (default 15).
- `tiempo_fallback_nueva_habitacion` (default 30).

Reportes · comparación con el grupo (ficha de KPIs, ver [kpis-sueldos.md](kpis-sueldos.md)):
- `reportes_sigma_amarillo` (default 1 σ): hasta esto de desviación = en línea; entre esto y el rojo = atención.
- `reportes_sigma_rojo` (default 2 σ): más que esto, del lado malo = fuera de rango.
- `reportes_min_datos` (default 10 piezas): con menos piezas en el período no hay semáforo ni se entra al promedio.
- `reportes_meta_cobertura` (default 90 %, máx. 100): cobertura de inspección objetivo de la sección Supervisora.
- `reportes_meta_rechazo` (default 5 %, máx. 100): rechazo máximo aceptable de la sección.
- `reportes_meta_aprobacion` (default 95 %, máx. 100): aprobación a la primera objetivo de la sección.

Reportes · tickets (v7.29, Reportes → Operaciones → Tickets, ver [tickets.md](tickets.md) §9):
- `reportes_tickets_alza_pct` (default 50 %, mínimo 1): «▲ Alza» en el comparativo cuando los tickets por día suben
  al menos este % contra el período anterior. También marca el alza en el correo de resumen.
- `reportes_tickets_min_muestra` (default 5 tickets, mínimo 1): con menos tickets en el período anterior no se
  compara («sin base para comparar»). Es la misma muestra mínima de «pocos datos» (hotel × lugar y por persona) y de
  «Reincidente» (por pieza o área).

Botón "Guardar" → PUT `/api/alertas/config` `{config: {clave: valor}}`. Solo acepta las claves de esta pantalla
(400 `CLAVE_INVALIDA`) y enteros de 0 a 1000 (de 1 a 1000 en `recalculo_intervalo_minutos`,
`tiempo_fallback_nueva_habitacion` y las dos de tickets; si no, 400 `VALOR_INVALIDO`).

Al guardar, se dispara recálculo inmediato de alertas predictivas.

---

## 5. Cloudbeds (credenciales + sync)

Permiso: `cloudbeds.configurar_credenciales`.

**Estado (16/10/2026):** la pantalla `/ajustes/cloudbeds` existe desde la v7.8 y **solo tiene los interruptores de §5.0**.
Lo de §5.1–5.4 es la especificación original y sigue sin pantalla (el sync se ve en el Inicio del Admin).

### 5.0 Habitaciones en mantención o cerradas (v7.8)

Dos interruptores: «Limpieza al salir de mantención» y «Limpieza al dejar de estar cerrada». Prendido = al
terminar ese bloqueo en Cloudbeds, la pieza pasa a sucia, queda sin asignar con aviso P2 a la supervisora y su
limpieza es completa, con cambio de sábanas. Apagado = solo se quita la etiqueta. Prendidos si nadie los tocó.
API: `GET/PUT /api/cloudbeds/bloqueos-config` `{mantencion?: bool, cerrada?: bool}`. Ver [cloudbeds.md](cloudbeds.md) §4.5.

### 5.1 Credenciales

**Importante:** las credenciales viven en `.env`, no en BD. La UI aquí solo muestra:
- Estado actual: "Configurado" / "Falta configurar" (chequea si `CLOUDBEDS_API_KEY` está seteado).
- Instrucciones para configurar (editar `.env` + reiniciar).
- Botón "Probar conexión" → intenta un GET a Cloudbeds y muestra resultado.

### 5.2 Sync schedule

Formulario para editar `cloudbeds_config`:
- Hora sync matutino (default 07:00).
- Hora sync tarde (default 15:00).
- Reintentos max (default 3).
- Timeout segundos (default 10).

### 5.3 Historial

Link a GET `/api/cloudbeds/historial` — tabla paginada de syncs con estado, duración, errores.

### 5.4 Acción manual

Botón "Sincronizar ahora" → POST `/api/cloudbeds/sync`.

---

## 6. Mi cuenta (todos los usuarios)

### 6.1 Datos personales

- Nombre (editable).
- Email (editable).
- RUT (solo lectura).
- Hotel default (selector: 1 Sur / Inn / Ambos).
- Tema (radio: Auto / Claro / Oscuro).

### 6.2 Seguridad

- Botón "Cambiar contraseña" → abre modal con form (ver [auth.md](auth.md) §3).

### 6.3 Historial del copilot

Si tiene `copilot.ver_historial_propio`:
- Lista de conversaciones con fecha + título.
- Tap → detalle con mensajes.
- Botón "Borrar" por conversación.

### 6.4 Sesión

- Botón "Cerrar sesión" (logout).
- Badge con última fecha de login.

---

## 7. Logs viewer (si permiso)

Permiso: `logs.ver`. Ver [logs.md](logs.md) §4 para UI del viewer.

---

## 8. Versiones (todos los usuarios)

Historial de versiones de la app: qué cambió en cada una. Sin permiso — no expone
nada sensible y la gracia es que el equipo y la empresa vean qué trajo cada deploy.

**Fuente única:** `CHANGELOG.md` en la raíz del repo. No hay tabla ni endpoint: la
página se renderiza en servidor y `Helpers\Changelog` parsea el archivo. De la
misma fuente sale el badge de versión del home del Admin (`version_app.actual` en
[home-admin.md](home-admin.md) §14.2), que **linkea acá**, para que la app no pueda
contradecir al historial.

**Formato** (una fila por versión, la más nueva arriba; el propio `CHANGELOG.md` lo
documenta):

```
| **v1.1** · 07/07/2026 | Cambio uno · Cambio dos |
```

- Izquierda: versión y fecha en DD/MM/YYYY, o `sin publicar` si ya está en `main`
  pero no salió a producción. Derecha: los cambios enumerados, separados por ` · `.
- **La versión "en uso" es la última publicada** — una `sin publicar` se muestra
  marcada pero no cuenta como la que corre.
- Numeración: deploy chico sube el segundo número (v1 → v1.1), cambio grande sube
  el primero (v1.x → v2). Un cambio que no sube código no es una versión. El paso
  de release está en [deploy-cpanel.md](deploy-cpanel.md) §10 paso 0.
- Si el archivo falta o el formato se rompe, la página muestra su estado vacío y el
  badge se esconde (no se inventa un número). `ChangelogTest` parsea el archivo
  real del repo para que eso no pase en silencio.

---

## 9. Endpoints

Los endpoints de Ajustes delegan a los módulos de dominio. Este doc no define endpoints propios — solo orquesta.

Referencia rápida:
- Roles/permisos → [api-endpoints.md](api-endpoints.md) §roles
- Usuarios → [api-endpoints.md](api-endpoints.md) §usuarios
- Turnos → [api-endpoints.md](api-endpoints.md) §turnos
- Checklists → [api-endpoints.md](api-endpoints.md) §checklists
- Opciones de sábanas por pieza (v7.28) → §2.4
- Alertas config → [api-endpoints.md](api-endpoints.md) §alertas
- Cloudbeds → [api-endpoints.md](api-endpoints.md) §cloudbeds
- Logs → [api-endpoints.md](api-endpoints.md) §logs
- Mi cuenta → PUT `/api/usuarios/me`

---

## 10. Referencias cruzadas

- [roles-permisos.md](roles-permisos.md) — catálogo
- [auth.md](auth.md) — cambio de pwd
- [home-admin.md](home-admin.md) §3 — tab "Ajustes" navega a este módulo
- Todas las Homes — link de acceso si `ajustes.acceder`
