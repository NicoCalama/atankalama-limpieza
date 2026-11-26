# Habitación de prueba (v7.5)

Pedido de Nicolás (10/10/2026): una habitación para hacer los smoke tests en producción sin afectar a
Cloudbeds ni al proceso del hotel. Antes se probaba con piezas reales (aprobar una escribía `clean` en
Cloudbeds) o con piezas «test» de Cloudbeds que ya no existen.

## Qué es

- Una habitación **«PRUEBA» por hotel** (`habitaciones.es_prueba = 1`), de huésped (`es_espacio_comun = 0`),
  **sin `cloudbeds_room_id`**, con el tipo de una pieza real y por lo tanto con su checklist.
- La crea la migración (`scripts/migrate-add-habitacion-prueba.php`) o el SQL del runbook (§11.31). No hay
  pantalla para crearla ni borrarla: es una por hotel y queda fija.
- Nace «Aprobada». Al asignarla pasa a sucia como cualquier pieza (`AsignacionService::asignarManual`).

## Decisiones de Nicolás (10/10/2026)

1. **La ve solo quien tiene `habitaciones.ver_prueba`** (Admin por defecto; se le puede dar a otro rol desde
   Roles y permisos, p. ej. para una capacitación). Para el resto no existe.
2. **Avisos silenciados:** no avisa a nadie más que a quien hace la prueba. Sus tickets nunca llegan a
   Novedades.
3. **Una por hotel**, para probar los filtros de cada uno.

## Comportamiento

**Cloudbeds.** Nunca se le escribe: no tiene `cloudbeds_room_id`, y además
`CloudbedsSyncService::escribirEstadoRoomCondition` corta por `es_prueba` (con un INFO, sin la advertencia de
«escritura omitida»). El sync la ignora (busca por roomID). El import de inventario nunca la vincula a una
pieza de Cloudbeds: si apareciera una con el mismo número, se reporta como `colision_saltada`.

**Quién la ve** (sin el permiso no aparece):

| Dónde | Código |
|---|---|
| Habitaciones (y Edificios) | `HabitacionService::listar(..., incluirPrueba)` |
| «Reportar un problema» (v7.29): la PRUEBA sale como pieza más en «¿Qué pieza?» de su hotel | `TicketService::paraReportar(conPrueba)` (`GET /api/tickets/para-reportar`) |
| Asignaciones: pool, «Volver a limpiar» y colas | `AsignacionService::vistaConsolidada(..., incluirPrueba)` |
| Cola de una trabajadora vista por la supervisora; equipo del Inicio de la supervisora | `HabitacionesPrueba::filtrar` |
| Bandeja de Inspección e Inicio de Recepción | `AuditoriaService::bandejaPendientes(..., incluirPrueba)` |
| Tickets de esa pieza | `TicketService::listar(['incluir_prueba' => …])` |

**La PRUEBA en «Reportar un problema» (v7.29).** El modal ya no usa `/api/habitaciones` (que exige permisos de
ver piezas): sus piezas y áreas salen de `GET /api/tickets/para-reportar`, con `tickets.crear`. Ese GET y la
validación al crear usan la misma condición (`TicketService::sqlLugarDisponible`), así que la PRUEBA:

- aparece en «¿Qué pieza?» **solo** para quien tiene `habitaciones.ver_prueba`; para el resto no existe;
- si alguien sin el permiso manda su id igual (a mano, por la API), el servidor responde 404
  `LUGAR_INVALIDO` con el mismo texto que para un lugar que no existe, para no revelar que está;
- como su «número» tiene letras, a quien la ve el buscador de «¿Qué pieza?» le abre el teclado de letras en
  vez del numérico;
- precargada desde su ficha, llega igual que cualquier pieza: hotel, «Pieza PRUEBA» y se parte en «¿Dónde?».

**A quién se le asigna:** solo a quien tiene el permiso (`AsignacionService::asignarManual` → 403
`HABITACION_DE_PRUEBA`). Así su aviso de asignación, la nota para la mucama o el «vuelve a tu cola» del NO de
Recepción solo le llegan a quien prueba.

**Fuera de lo que mide o reparte:** auto-asignar; todos los KPIs de Reportes, la ficha, el bono, el Excel, las
inspectoras, la «Calidad» de supervisoras y el correo de las 23:50 (`ReportesService::hotelCond` y
`hotelCondCreditos`); la producción de Recepción y la sección «Inspección pre-entrega»
(`RevisionEntregaService::filtroPeriodo`); los contadores, tiempos y eficiencia del Inicio (`HomeService`); las
alertas predictivas (piezas restantes y tiempo promedio personal); y (v7.29) **todos los reportes de tickets**
de Reportes → Operaciones → Tickets: el resumen, las tablas, el comparativo, «Por pieza o área», «Por persona»,
las opciones que cuentan como «usadas» en los filtros, el Excel y el resumen por correo
(`TicketsReporteService`, con `HabitacionesPrueba::sqlSinPrueba`).

**Sin avisos a nadie más:** el rechazo no levanta la alerta P1 ni el push a supervisoras (sí le avisa a quien la
limpió); «No puedo limpiarla» no levanta la P2; un NO de Recepción no avisa a las supervisoras; un ticket no
levanta la P2, no avisa a sus responsables ni a supervisión al comentar, y **no va a Novedades** ni al crearlo
ni al cerrarlo; el aviso nocturno de «limpieza sin terminar» la deja fuera.

**Lo que sigue igual:** el cierre de las 15:50 y de las 23:55 la aprueba sola si quedó por inspeccionar (sin
efecto afuera); la historia de la pieza, la auditoría y los registros se guardan como en cualquier pieza.

## Los tickets de prueba de la marcha blanca (v7.29)

Durante la marcha blanca, varios tickets de prueba se levantaron sobre piezas reales o sin pieza, y habrían
ensuciado los conteos de los reportes de tickets nuevos. En el deploy de la v7.29, el mismo SQL del runbook
(§11.63, bloque E, generado por `scripts/migrate-add-clasificacion-tickets.php --sql-prod`) **mueve los tickets
de prueba de la marcha blanca a la PRUEBA de su hotel** (decisión 7 de la v7.29):

- La lista de tickets se eligió a mano, uno por uno, y el script la lee de un archivo **fuera del repo** (sin
  él, falla); los tests usan ids sintéticos.
- Antes de mover, el SQL deja **una fila por ticket en `audit_log`**: acción `ticket.mover_a_prueba`, entidad
  `ticket`, origen `script`, sin usuario, y en `detalles_json` la pieza de antes (`habitacion_id_antes`, que
  puede ser NULL), la de después (`habitacion_id_despues`) y `"version": "v7.29"`. Así se puede ver o deshacer
  qué cambió.
- Solo cambia `tickets.habitacion_id` (no toca `updated_at`, el estado, el título ni los comentarios).
- Se puede correr dos veces: un ticket que ya está en la PRUEBA no se vuelve a mover ni repite su fila.
- Todos estaban resueltos o cerrados y sin alertas pendientes (precheck del runbook), así que moverlos no
  manda nada a Novedades ni avisa a nadie. Desde ahí siguen las reglas de esta página: fuera de las bandejas,
  de los reportes, de Novedades y de los avisos, y visibles solo con `habitaciones.ver_prueba`.

## Para hacer una prueba

1. Abrir «PRUEBA» desde Habitaciones y tocar **«Asignármela para probar»** (quien tiene el permiso y puede asignar;
   no hace falta turno: así no se le da turno al Admin, que dispararía alertas predictivas). Queda sucia y en la
   cola de hoy. También se puede asignar desde Asignaciones a otra persona con el permiso y turno ese día.
2. Limpiarla con el checklist (sin tiempo mínimo desde la v7.10), inspeccionarla, hacer el NO de
   Recepción, dejarle la nota, levantar un ticket, saltarla o reasignarla, según lo que se quiera probar.
3. Para repetir, «Asignármela para probar» de nuevo: si quedó aprobada o rechazada, pasa a sucia.

Ver `src/Services/HabitacionesPrueba.php` y `tests/Integration/HabitacionPruebaTest.php`.
