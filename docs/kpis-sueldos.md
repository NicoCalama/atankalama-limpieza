# Ficha viva de KPIs — Sueldos / Aseo

> **Qué es esto.** El documento de referencia donde queda escrita la definición
> **cerrada** de cada KPI del equipo de Aseo que usaremos para alimentar al área
> de sueldos. Es la "hoja de planos" del reloj: se afina de a poco y, cuando esté
> firme, de acá salen el **reporte de KPIs** (pieza 2) y el **reporte de sueldos**
> (pieza 3). Si acá no está confirmado, no se construye.
>
> **Estado del documento:** Rol A (Trabajador de aseo) · N1, N2, N3 **cerrados** ✅. Rol B
> (Supervisora) · N1, N2, N3 **cerrados** ✅ — **definición de ambos roles COMPLETA**.
> **Pieza 2 (reporte de KPIs): IMPLEMENTADA en la página de Reportes (v6.4, 16–17/09/2026)** —
> `ReportesService::fichaKpis()` + `GET /api/reportes/ficha` + secciones «Ficha de KPIs ·
> Trabajador» y «Supervisora · Inspección» (con desglose **por turno** según el calendario de
> Turnos) en `views/reportes.php`; umbrales del N3 y las tres metas de la sección en
> Ajustes → Alertas; tiempo por auditación con `ejecuciones_checklist.auditoria_iniciada_at`
> (migración `migrate-add-auditoria-iniciada-at.php`). Incorpora el feedback de jefatura del
> 16/09 (Asignadas, gradualidad 100/50/0, cobertura del equipo). Próximo: pieza 3 (reporte de
> sueldos por RUT, export xlsx).
> **Última actualización:** 17/09/2026.
>
> **v7.10 (18/10/2026, decisión de Nicolás): la app ya no mide tiempos.** Se retiraron el tiempo
> promedio por habitación (KPI 1.2), el ritmo (créditos/hora, N2), el tiempo por auditación (S1.2) y el
> tiempo mínimo para terminar una limpieza. Las secciones de esos KPIs quedan abajo como historia,
> marcadas «RETIRADO». Los timestamps se siguen grabando (alertas predictivas, días trabajados).

## Alcance y decisiones base (confirmadas)

- **Solo Aseo (limpieza)** en esta etapa. Recepción y Alimentación quedan fuera.
- **Cruce por RUT**, sin tocar el esquema (RUT ya es la llave con la planilla de
  sueldos). No se agrega campo cargo/posición por ahora.
- **Asistencia fuera de alcance**: días laborados / ausencias vendrán de una futura
  app de administración de horarios (también cruzará por RUT). *Desde el 30/09/2026 la app sí
  muestra **Días trabajados** (KPI 1.4), pero sale de las **asignaciones**, no de un registro de
  asistencia: no ve ausencias ni reemplazos que no pasaron por la app.*
- **El dinero ($/crédito, montos de bono) queda en sueldos**, no en la app. La app
  entrega KPIs; sueldos aplica sus tarifas y fórmulas.
- **Población del reporte:** los trabajadores con ejecuciones de limpieza en el
  rango (es el equipo de aseo; recepción/cocina no limpian piezas → quedan fuera solos).

## Convenciones transversales (las "tuercas" que hacen encajar las piezas)

Para que los KPIs sean comparables entre sí y reproducibles, **todos** respetan:

| Tuerca | Regla | Estado |
|---|---|---|
| **Ventana de fecha** | Rango **configurable** (día / semana / mes / personalizado). Todos los KPIs usan **la misma ventana** = **fecha de limpieza** (`ejecuciones_checklist.timestamp_inicio`), en zona `America/Santiago`. | ✅ confirmado |
| **Motivo del rango libre** | Permite comparar **días de alta presión vs. holgura** para ajustar el equipo a futuro. | ✅ |
| **Alcance de ítems (créditos)** | Solo ítems **obligatorios** dan crédito. Desde la v7.7, en una limpieza sin cambio de sábanas los ítems «Sábanas» no aparecen ni dan crédito: la pieza vale lo que se hizo, y su valor esperado también baja (decisión de Nicolás, 15/10/2026; ver docs/checklist.md §3.9). | ✅ confirmado |
| **No auditadas = aprobadas** | Una pieza que queda **sin auditar al cierre del día** se considera **aprobada** para el cálculo de KPIs del **trabajador** (la falta de auditoría no lo penaliza). La cobertura baja es señal de la **Supervisora**, no del trabajador. | ✅ confirmado |
| **Veredicto `aprobado_automatico`** | El cierre de día automático (23:55) aprueba solas las piezas sin auditar con veredicto **`aprobado_automatico`** (auditor = usuario "Sistema"). **NO es auditoría humana:** para la **supervisora** cuenta como **no auditada** (baja la cobertura, fuera de sus % de calidad y de sus conteos); para el **trabajador** cuenta como **aprobada** (no lo perjudica, lado "no auditadas / B"). **"Auditoría real" = veredicto humano** (`aprobado` / `aprobado_con_observacion` / `rechazado`). **Desde la v7.11, «No se pudo inspeccionar» (`sin_inspeccion`) cuenta exactamente igual** (ver la decisión del 25/10/2026). | ✅ confirmado (15/09) |
| **Privacidad de tiempos** | El **tiempo NUNCA se muestra al trabajador** (regla del proyecto). Solo gestión/sueldos. | ✅ confirmado |
| **Atribución** | A quién se le cuenta cada métrica (por quien marcó el ítem vs. dueño de la ejecución). | 🔶 se define por KPI (ver cada uno) |
| **Reproducibilidad** | Los créditos se recalculan en vivo desde el template; editar un ítem re-valúa meses cerrados. Posible **snapshot/cierre de período** en fase posterior. | ⚠️ pendiente (no Nivel 1) |

---

## Orden de trabajo (roadmap)

Definido con Nicolás (13/09): **un rol a la vez, recorriendo sus niveles**, para no
mezclar información ni perder detalle entre roles.

1. **Rol A — Trabajador de aseo:** Nivel 1 → Nivel 2 → Nivel 3.
2. **Rol B — Supervisora:** Nivel 1 → Nivel 2 → Nivel 3.

**Motivo (además del orden):** los KPIs de la **supervisora se construyen sobre los del
trabajador**. En el propio Excel `BONO ASEO`, el bono de supervisión es la
productividad/calidad **de la sección** (agregado del equipo) + la cobertura de auditoría.
Definir bien al trabajador primero es también la dependencia correcta.

Las piezas (reporte de KPIs → reporte de sueldos) se **arman una vez** que los niveles del
rol están definidos.

---

# Rol A — Trabajador de aseo

## Nivel 1 — Base: cantidad · tiempo · créditos  `[CERRADO ✅]`

### KPI 1.1 — Créditos aprobados (en dos etapas)

- **Qué mide:** el trabajo de limpieza **válido** de cada trabajador en el rango,
  pesado por créditos, separado en *auditado* vs *no auditado*.
- **Dos etapas:**
  - **(A) Créditos aprobados (auditados):** de piezas con auditoría de veredicto
    `aprobado` o `aprobado_con_observacion`.
  - **(B) Créditos no auditados:** de piezas **limpiadas pero que no se alcanzaron
    a auditar** (estado `completada`, sin registro de auditoría) → **cuentan como aprobadas**.
  - **Total válido = A + B.**
- **Excluidos:** piezas **rechazadas**; ítems **desmarcados por el auditor** (a nivel
  de ítem); ítems **no obligatorios**.
- **Fórmula (créditos):** `SUM(items_checklist.creditos)` de ítems con
  `obligatorio = 1`, `ei.marcado = 1`, `ei.desmarcado_por_auditor = 0`, de
  ejecuciones en estado `completada`/`auditada` y `(veredicto IS NULL OR veredicto <> 'rechazado')`.
  La partición A/B sale del estado/veredicto de la ejecución.
- **Fuente:** `ejecuciones_items` (marcado, marcado_por, desmarcado_por_auditor) +
  `items_checklist` (creditos, obligatorio) + `auditorias` (veredicto) +
  `ejecuciones_checklist` (estado, timestamp_inicio).
- **Atribución:** por **`ei.marcado_por`** (quien marcó cada ítem) → reparte bien en
  re-limpiezas.
- **Derivado gratis — Cobertura de auditoría:** `B ÷ (A + B)` = cuánto quedó sin
  auditar. Es la señal directa de "las supervisoras no alcanzan a auditar todo"
  (equivale al *inspection coverage* de la industria).
- **Casos borde:** re-limpieza (ítems heredados no se doble-cuentan); áreas comunes
  (suman crédito pero no cuentan como "habitación", ver 1.3); pieza rechazada (fuera).
- **Estado:** ✅ definición **confirmada**. La app hoy ya suma A+B junto
  (`ReportesService::resumenMensual`); falta **separar A de B** y generalizar a rango libre.

### KPI 1.2 — Tiempo promedio por habitación (RETIRADO en la v7.10)

- **Retirado el 18/10/2026 (v7.10, decisión de Nicolás):** no se calcula ni se muestra en Reportes,
  la ficha, el Excel ni el Inicio del Admin. Lo que sigue es la definición que tuvo.

- **Qué mide:** minutos promedio que tarda el trabajador en dejar una pieza terminada.
- **Fórmula:** `AVG(timestamp_fin − timestamp_inicio)` en minutos, de ejecuciones
  `completada`/`auditada` con `timestamp_fin` no nulo.
- **Fuente:** `ejecuciones_checklist.timestamp_inicio` / `timestamp_fin`.
- **Atribución:** `ec.usuario_id` (dueño de la ejecución).
- **Meta / benchmark:** 30 min (industria: 25–30 min por pieza estándar).
- **Regla:** **oculto al trabajador**; solo gestión/sueldos.
- **Casos borde:** ejecuciones sin `timestamp_fin` se descartan; existe antifraude de
  mínimo 3 min (desde v6). Outliers pueden distorsionar el promedio → evaluar
  **mediana** en Nivel 3.
- **Estado:** ✅ existe (`ReportesService::kpiTiempoPromedio`); generalizar a rango.

### KPI 1.3 — Habitaciones limpiadas (cantidad)

- **Qué mide:** cantidad de **piezas de huésped** que el trabajador dejó limpias en el rango.
- **Fórmula:** `COUNT(DISTINCT habitacion)` de piezas de huésped
  (`es_espacio_comun = 0`) donde obtuvo ≥1 crédito válido (marcado, no desmarcado,
  ejecución no rechazada).
- **Fuente:** `ReportesService::resumenMensual` (columna `habitaciones`), generalizar a rango.
- **Atribución:** `ei.marcado_por` (coherente con créditos).
- **Meta / benchmark:** 12–18 habitaciones por turno de 8h (mid-range).
- **Notas:**
  - Las **áreas comunes NO cuentan** como "habitación" (sí suman crédito en 1.1). Si
    en algún momento se quiere contar espacios, se hace como métrica aparte.
  - **Métrica derivada disponible:** *Actividades/día* = créditos ÷ días con actividad
    (equivalente a la columna `ACTVDES × DÍA` del Excel `BONO ASEO`).
- **Dos etapas:** el conteo se separa en **aprobadas** (auditadas y aprobadas) y
  **no auditadas** (limpiadas sin auditar, cuentan como aprobadas), igual que los
  créditos en 1.1. Rechazadas fuera. *(Confirmado 13/09/2026.)*
- **Estado:** ✅ definición **confirmada**. El conteo existe; falta implementar el split
  A/B y generalizar a rango libre.

### KPI 1.4 — Días trabajados  *(pedido de Nicolás, 30/09/2026)*

- **Qué mide:** cuántos días del rango trabajó la persona, entendido como **días en que tuvo
  al menos una asignación**, aunque sea de una sola pieza (o área común).
- **Fórmula:** `COUNT(DISTINCT asignaciones.fecha)` (fecha local del turno) de las asignaciones
  de la persona que **cuentan**:
  - la trabajó (tiene una limpieza suya, terminada o en curso), **o**
  - sigue siendo suya (`activa = 1`), aunque no la haya empezado.
- **No cuenta** la asignación retirada sin trabajo: desasignada, autocancelada o **pasada a
  otra persona sin que la tocara** (p. ej. faltó y se la dieron a otra; decisión de Nicolás), ni
  la que solo tuvo el atajo «Marcar limpia» de otra persona. Por eso un día sin nada que cuente
  no suma. En los turnos de septiembre la persona podía seguir figurando en «Asignadas» por la
  pieza pasada a otra (pegajoso); desde el 01/10/2026 ya no (ver «Cómo quedó construido»).
- **Hotel:** respeta el filtro (con «Atankalama» solo cuentan asignaciones de ese hotel).
- **No es asistencia:** sale de lo que se asignó en la app (ver «Alcance»). Sin semáforo ni
  promedio del equipo (es un conteo de contexto, no un KPI de desempeño).
- **Desde el 01/11/2026 (v7.18, decisión de Nicolás del 08/11):** un día cuenta si la persona **empezó al menos una
  limpieza**, de una pieza o de un área común (hasta octubre las áreas no contaban: era un bug, H-28), o tiene horas
  anotadas en Cambio Tarea. **Una pieza que sigue a su nombre sin empezar ya no hace día trabajado:** si faltó y nadie
  la movió, le sumaría un turno sin piezas. Le sigue contando como asignada. Hasta octubre queda la regla de arriba.
  Ver «KPIs por hora».
- **Dónde se ve:** columna «Días trab.» en las tres tablas de trabajadores de Reportes (Detalle
  por trabajadora, Ficha de KPIs · Trabajador, Resumen mensual por trabajador) y «Días
  trabajados» en sus CSV. Implementado en `ReportesService::fichaTrabajadores` (`dias_trabajados`).

### Jornada (tiempo completo / tiempo parcial)  *(pedido de Nicolás, 30/09/2026)*

- Campo `usuarios.jornada` (`completa` | `parcial` | `NULL` = sin definir), editable en Usuarios.
  Los usuarios existentes quedan **sin definir** hasta que alguien la asigne.
- Se muestra como etiqueta junto al nombre en las tres tablas de trabajadores de Reportes y como
  columna «Jornada» en sus CSV, para leer los KPIs (y los días trabajados) con ese contexto. No
  cambia ningún cálculo.

---

## Nivel 2 — Calidad y eficiencia  `[CERRADO ✅]`

Aplica al **Trabajador de aseo**, sobre **habitaciones (piezas de huésped)**. Los
**espacios comunes** llevan esta misma batería de KPIs **por separado** (decisión 13/09).

### La base: triángulo Asignado · Aprobado · Rechazado
- **Asignado (As):** lo que se le **asignó** (hasta el 16/09 se llamaba «Esperado»; jefatura
  pidió el cambio porque "esperado" suena a estándar de rendimiento, que es otra cosa. En el
  código y el JSON sigue `esperado_hab` / `esperado_creditos`, igual que Auditoría →
  Inspección conservó `auditoria.*`). Por unidad = habitación asignada; en créditos = Σ
  créditos del checklist obligatorio de esa habitación, en la **versión vigente a la fecha**.
- **Aprobado (A):** lo que quedó bien (del Nivel 1: auditado aprobado + no auditado).
- **Rechazado (R):** ejecuciones rechazadas por auditoría.
- Se mide en **dos unidades**: habitaciones y créditos.

### Resultado de la auditoría sobre TU ejecución (créditos)
1. **Aprobada** → ganás **todos** los créditos de la habitación.
2. **Aprobada con observación** → ganás **solo los créditos de los ítems que quedaron
   marcados** (se descuentan los ítems que observó/desmarcó el auditor).
3. **Rechazada** → la habitación queda como **rechazada** en tu historial **y perdés
   TODOS sus créditos** (aunque hayas hecho cosas bien). Motivo: otra persona tendrá que
   usar su tiempo en rehacerla, y esos créditos son de quien la deje bien.

### Regla de atribución y re-limpieza (confirmada 13/09)
- Una habitación **suma a tus Asignadas** cuando te la **asignan** (incluye asignártela
  para **rehacerla**). Lo asignado es **pegajoso: no se te quita** aunque la rechacen o
  la termine otra persona. Cuenta **una vez por habitación por persona**.
  - **Excepción desde el 01/10/2026** (decisión de Nicolás, 11/10/2026): si la pieza pasa a otra
    persona **sin que la hayas empezado**, no te cuenta. El rechazo sigue igual (la limpiaste y
    quedó mal). Los turnos de septiembre conservan la regla anterior.
- **Re-limpieza de una pieza rechazada:**
  - Si la rehacés **vos mismo** → la pieza sigue contando como **rechazada** (calidad,
    rechazo, cumplimiento), pero los créditos se recuperan **en forma gradual según el
    intento** (regla de jefatura, 16/09/2026): aprobada a la **primera = 100 %**, aprobada
    al **segundo intento = 50 %**, aprobada al **tercero o más = 0 %**. Hasta el 16/09 la
    regla era 0 % en cualquier re-limpieza propia.
    Los porcentajes se aplican sobre **lo que entrega el veredicto**, no sobre la pieza
    completa: una **aprobada con observación** ya viene con menos (solo los ítems que el
    auditor no observó), y sobre eso va el 100 % / 50 % / 0 %. Son dos ejes distintos —
    la observación mide calidad *dentro* de una limpieza aprobada; la escalera mide
    *repeticiones* por rechazo — y se componen. Ejemplo con una pieza de 10 créditos:
    aprobada **10** · con observación (2 ítems) **8** · rechazada y rehecha, aprobada **5** ·
    rechazada y rehecha, con observación (2 ítems) **4** · aprobada al tercer intento **0**.
  - Si la rehace **otra persona** → a esa persona se le **suma +1 habitación asignada** y
    **gana todos los créditos** de la pieza (si queda aprobada tras auditoría).
- **Consecuencias a recordar:**
  - Si te rechazan y lo rehacés **vos**, la mitad (o todo, desde el tercer intento) de esos
    créditos **no los cobra nadie** — se pierden. Es intencional: el rechazo tiene costo real,
    y la gradualidad deja espacio al aprendizaje sin premiar la reincidencia.
  - Una pieza re-limpiada por otro entra en las asignadas de **dos** personas (quien la hizo
    mal + quien la rehízo). A nivel individual es correcto; al **agregar por sección**
    (etapa Supervisora) se contará dos veces — tenerlo presente.

### Familia de porcentajes (en habitaciones y en créditos)
| KPI | Fórmula | Qué dice |
|---|---|---|
| **% Realización** | (A + R) ÷ As | cuánto de lo asignado ejecutó |
| **% Cumplimiento** | A ÷ As | cuánto de lo asignado quedó **bien** |
| **% Calidad** | A ÷ (A + R) | de lo que hizo, cuánto pasó |
| **% Rechazo** | R ÷ (A + R) | lo que hubo que rehacer |

### Eficiencia (número único)
**Eficiencia = Créditos Aprobados ÷ Créditos Asignados.** Con un solo número castiga no
hacer lo asignado **y** hacerlo mal. Como lo asignado es pegajoso, un rechazo **sí** baja
la eficiencia (no desaparece del denominador). Y pesa: si rehacés vos mismo la pieza
recuperás como mucho la **mitad** de esos créditos (segundo intento) y **nada** desde el tercero.

### Créditos promedio por habitación
**Créditos ÷ habitaciones.** Indica la dificultad/mezcla del trabajo de cada persona.

### Tiempos (RETIRADOS en la v7.10)
- **Tiempo promedio por habitación** (definido en Nivel 1).
- **Ritmo = créditos/hora** (o hab/hora): productividad temporal real.
- Ambos salieron de la ficha el 18/10/2026 (v7.10, decisión de Nicolás).

### Nota técnica (escrita al definir; resuelta al construir — ver «Cómo quedó construido»)
- Implementar "asignado pegajoso + acumulativo" depende de cómo la app registra las
  re-limpiezas (¿nueva ejecución/asignación por rehacer?). *Resuelto: nueva asignación del
  mismo día (misma franja) → mismo ciclo.*
- **Ojo:** hoy la app **sí** contaría los créditos de una re-limpieza aprobada aunque
  antes hubiera un rechazo. Para cumplir la regla 3 (rechazo = créditos perdidos, **sin**
  recuperación en auto-relimpieza), habrá que marcar la pieza como "rechazada para esa
  persona en el período" y excluir sus créditos aunque después la rehaga ella misma.
  *Superado el 16/09 por la gradualidad de jefatura: 50 % al 2º intento, 0 % desde el 3º.*

### Cómo quedó construido (v6.4, 16/09/2026 — `ReportesService::fichaTrabajadores`)
- **Unidad = ciclo (pieza · fecha del turno · franja).** "Una vez por habitación por
  persona" se aplica a cada turno: en un rango de un mes la misma pieza limpiada 22 días
  cuenta 22 asignadas y 22 hechas, así As, A y R quedan en la misma unidad que los créditos
  (que suman por limpieza). Rehacer = misma asignación reabierta o nueva asignación del
  mismo día → mismo ciclo. Toda ejecución cuelga de una asignación, de ahí sale la fecha.
- **Auto-relimpieza (regla 3 + gradualidad de jefatura):** si la persona rehace ella misma
  su pieza rechazada en el mismo ciclo, esa re-limpieza no suma pieza (sigue como rechazada)
  y sus créditos se recuperan según los rechazos previos suyos en esa pieza: 0 → 100 %,
  1 → 50 %, 2 o más → 0 % (`RECUPERACION_TRAS_RECHAZO`, redondeo por pieza). El rechazo y
  los créditos perdidos se cuentan una sola vez por ciclo. Si la rehace **otra**, los ítems
  se atribuyen a **quien los marcó** (regla de rework vigente de la app,
  `docs/creditos-rework.md`): los ítems heredados que ya estaban bien siguen siendo de la
  primera persona. ⚠️ Diverge de "gana todos los créditos" de esta ficha — **pendiente de
  decisión** (cambiarlo separaría la ficha del CRÉDITOS TOTAL del resumen mensual).
- **Asignadas:** una asignación cuenta si siguió activa o si tuvo trabajo (ejecución; p. ej. la
  rechazaron y la rehizo otra: pegajoso). **No** cuenta si se retiró sin trabajo
  (autocancelada porque la pieza ya estaba limpia al llegar el día, o sacada del plan): no
  había nada que hacer. Si la pieza **pasó después a otra persona sin que la empezara**, desde
  los turnos del 01/10/2026 tampoco cuenta (`ReportesService::PASADA_A_OTRA_NO_CUENTA_DESDE`);
  en los anteriores sí (pegajoso), para no mover los números de septiembre.
- **Espacios comunes:** sus créditos suman al total del N1 (pedido de la empresa, 2026-07),
  pero Eficiencia, Créditos/pieza y Ritmo se calculan con `creditos_hab` (solo piezas de
  huésped), el mismo universo que Asignadas, piezas y horas.
- **Ventana** del trabajador = `timestamp_inicio` de la limpieza (UTC → días locales);
  Asignadas por `asignaciones.fecha` (fecha local del turno).
- **Rechazada y rehecha por OTRA persona:** para la rechazada la pieza sigue siendo R (no
  cuenta como hecha), aunque los ítems que quedaron a su nombre sigan valiendo (rework). ⚠️
  Con eso, ser reemplazada puede pagar más créditos que corregir uno mismo (ítems heredados
  al 100 % vs 50 %): **decisión pendiente** (opciones: dejarlo; aplicar la misma escalera a
  los heredados; o "todo a quien rehace", que es la letra de jefatura).
- **`reasignar()` hereda la franja** de la asignación que reemplaza, para que rehacer caiga
  en el mismo ciclo. **Limitación conocida:** una *segunda limpieza* del mismo día pedida
  **sin etiquetar la franja** cae en el mismo ciclo que la primera (si la primera se aprueba
  y la segunda se rechaza, esa persona suma A y R con una sola asignada). Al pedir una 2ª
  limpieza, etiquetar la franja (el modal lo permite).
- **Semáforo contra meta (sección):** verde cumple; **alerta** hasta 10 puntos por debajo
  de la meta (cobertura, aprobación) o 2 puntos por encima (rechazo); más allá, **crítico**.
  Documentado también en las descripciones de Ajustes → Alertas.
- Una asignación sin checklist resoluble (tipo recién importado, nunca iniciada) no entra a
  Asignadas: sin créditos no habría unidad común entre piezas y créditos.

**Estado:** ✅ **cerrado** (13/09).

## Nivel 3 — Comparación con el grupo  `[CERRADO ✅]`

Aplica a **todos los KPIs** (Nivel 1 + 2) del trabajador de aseo. Cada KPI, por persona,
muestra 4 datos: **tu valor · promedio del equipo · Δ (tu valor − promedio) · semáforo**.

### Promedio y dispersión
- **Promedio del equipo** = media de los valores por trabajador (equipo de aseo, mismo
  período y filtro).
- **Dispersión** = **desviación estándar (σ)** del equipo en ese KPI → es la vara del semáforo.
- **Δ mostrado** = tu valor − promedio (el "+5 pts" del ejemplo).

### Semáforo (umbrales configurables, mismo patrón que el umbral de alertas predictivas)
- dentro de ~1σ → 🟢 en línea con el grupo
- 1–2σ del lado de alerta → 🟡 atención
- más de 2σ del lado de alerta → 🔴 fuera de rango

### Dirección de alerta por KPI
| KPI | Dirección | Se marca si… |
|---|---|---|
| Créditos, Habitaciones, % Realización, % Cumplimiento, % Calidad, Eficiencia | más = mejor | muy **por debajo** del promedio |
| % Rechazo | menos = mejor | muy **por encima** |
| ~~**Tiempo por habitación** · **Ritmo (créditos/hora)**~~ (retirados en la v7.10) | **dos lados** | muy lejos **hacia cualquier lado** (lento *o* sospechosamente rápido) |
| Créditos promedio/habitación | contextual | desviación **informativa** (carga más pesada/liviana), sin rojo |

**Por qué el tiempo es de dos lados:** un valor muy por **debajo** del promedio no es
"mejor" — puede ser que la persona esté **usando el sistema a su favor** (marcar sin hacer)
o que **no sepa usarlo**. Si el equipo tarda ~30 min y alguien 5, la diferencia es
demasiado grande para ser normal: hay que revisarlo (engancha con el antifraude de 3 min).

### Reglas para que sea justo (casos borde)
- **Mínimo de datos:** un trabajador con muy pocas piezas en el período **no recibe
  semáforo** ("datos insuficientes") y **no entra** en el promedio/σ del grupo, para no
  distorsionar. Default **configurable** (p.ej. 10 habitaciones). Engancha con los casos
  borde ya resueltos en alertas predictivas (trabajador nuevo / sin histórico).
- **Población de comparación:** el "equipo" respeta el filtro activo — si mirás un hotel,
  comparás contra ese hotel. Configurable.
- La **cobertura de auditoría** NO entra en el semáforo del trabajador (es KPI de la
  Supervisora).

**Umbrales (σ 1/2 y mínimo de datos):** defaults propuestos, **ajustables** desde Ajustes.

**Estado:** ✅ cerrado (14/09). Con esto queda **completa la definición de KPIs del
Trabajador de aseo** (Niveles 1, 2 y 3).

---

# Rol B — Supervisora

> **Leveling (mismo criterio que el trabajador, confirmado 15/09):** Nivel 1 = **números
> planos**; Nivel 2 = **porcentajes**; Nivel 3 = **comparativa con el grupo/realidad**.

La supervisora se mide, en su base, por **su propia producción de auditoría** — auditar es su
trabajo, el espejo de lo que la limpieza es para el trabajador. **Los créditos NO aplican a la
supervisora** (no miden su trabajo — decisión 15/09): quedan fuera de sus KPIs.

## Nivel 1 — Base: números planos de su auditoría  `[CERRADO ✅]`

Aplica sobre **piezas de huésped** (la bandeja de auditoría excluye espacios comunes:
`AuditoriaService::bandejaPendientes` filtra `es_espacio_comun = 0`). Atribución por
**`auditorias.auditor_id`** (quien emite el veredicto). Se cuenta **por ejecución auditada**
(cada fila de `auditorias` es única por `ejecucion_id` → sin doble conteo; una re-limpieza es
una ejecución nueva con su propia auditoría).

**Ventana de fecha (propuesta):** para la supervisora la ventana es la **fecha de auditoría**
(cuándo auditó ella), **no** la fecha de limpieza. Su trabajo es auditar, así que sus KPIs se
cuentan por el evento de auditoría. Es una divergencia consciente respecto de la ventana única
del trabajador (= fecha de limpieza), porque miden trabajos y personas distintas.

**Fechas variables (requisito, confirmado 15/09):** todos los KPIs de la supervisora deben
poder **observarse en fechas variables** — día / semana / mes / **rango personalizado** — misma
tuerca transversal que el resto del proyecto. El reporte de la supervisora lo respeta como
requisito, no como opción. En la práctica hay un turno por día.

### KPI S1.1 — Piezas auditadas (por veredicto)
- **Qué mide:** cuántas piezas auditó la supervisora en el rango, desglosadas por resultado.
- **Números planos:** **total auditadas** · **aprobadas** (plenas) · **aprobadas con
  observación** · **rechazadas**.
- **Fórmula:** `COUNT(*)` sobre `auditorias` donde `auditor_id = <supervisora>` y la fecha de
  auditoría cae en el rango, agrupado por `veredicto`.
- **Fuente:** tabla `auditorias` (`auditor_id`, `veredicto`, fecha). Ya existe
  `ReportesService::resumenMensualAuditores` (hoy mensual) → **generalizar a rango libre**.
- **Casos borde:** Recepción también puede auditar (tiene permiso) → el KPI es por persona
  (`auditor_id`); para "la supervisora" se filtra por su id. Las piezas que **Cloudbeds
  auto-aprueba** NO generan fila en `auditorias` → correctamente **no** cuentan como auditadas
  por ella.
- **Estado:** ✅ confirmado. Falta generalizar de mes a rango libre.

### KPI S1.2 — Tiempo por auditación (RETIRADO en la v7.10)

- **Retirado el 18/10/2026 (v7.10, decisión de Nicolás):** salió de «Supervisora · Inspección».
  `ejecuciones_checklist.auditoria_iniciada_at` se sigue grabando, sin uso visible.
- **Qué mide:** minutos promedio que le toma auditar una pieza — qué tan eficiente es auditando.
- **Fórmula:** `AVG(fin − inicio)` en minutos por pieza auditada.
- **Fuente:** ⚠️ **requiere cambio (decisión 15/09, opción C).** Hoy `auditorias` solo guarda
  `created_at` (instante del veredicto), no el inicio. Para este KPI hay que:
  1. Agregar al schema un **`auditorias.timestamp_inicio`** (o columna análoga).
  2. Grabar ese instante cuando la supervisora **abre la habitación** en `/auditoria` (nuevo
     evento "iniciar auditoría"; hoy `emitirVeredicto` es un único POST sin apertura previa).
  3. `fin` = `created_at` (instante del veredicto). **Duración = fin − inicio.**
- **Atribución:** por `auditor_id`.
- **Antifraude / outliers (a afinar al construir):** evaluar un mínimo razonable de duración
  (paralelo al `DELAY_MINIMO_COMPLETAR` del trabajador) para descartar aperturas accidentales,
  y mediana/descarte de outliers por pausas.
- **Pendiente menor (no bloquea la definición):** decidir si la propia supervisora ve su tiempo
  (para el trabajador el tiempo es oculto; acá el tiempo es de ella y mide su eficiencia). Se
  resuelve al construir.
- **Estado:** ✅ definición confirmada; ⚠️ **no computable hasta implementar el cambio (C)**
  (columna de inicio + evento de apertura en `/auditoria`). Al depender de un dato nuevo, este
  KPI **solo tendrá histórico desde que se implemente** — las auditorías previas no tienen inicio
  grabado, así que en fechas anteriores aparecerá vacío.

**Estado del Nivel 1:** ✅ cerrado (15/09). *Nota: S1.2 tiene una dependencia de build
(schema + flujo de `/auditoria`) que se ejecuta cuando toque construir, no ahora.*

## Nivel 2 — Porcentajes  `[CERRADO ✅]`

Los porcentajes que salen del N1. Set **acotado** (la tarea de la supervisora es más puntual,
decisión 15/09): tres KPIs.

**Ámbito / "sección" (confirmado 15/09):** hoy **no hay sección** — las supervisoras están a
cargo de **ambos hoteles** (quedan cerca), así que la sección es el **universo total**. El N2 se
calcula sobre todo el universo, sin filtrar por hotel. Queda **parametrizable**: si a futuro se
divide (una supervisora por hotel o por zona), el mismo cálculo se filtra por hotel — el código
ya está preparado (`ReportesService::kpis(..., usuarioId=null)` acepta el filtro de hotel). Sin
cambios de schema.

### KPI S2.1 — Cobertura de auditoría  *(su KPI estrella)*
- **Qué mide:** de todas las piezas que el equipo dejó limpias en el rango, **qué % se alcanzó a
  auditar**. Es el termómetro de la **gestión de supervisión** (¿dio abasto para revisar?), no de
  la calidad del trabajo.
- **Fórmula:** `piezas auditadas ÷ piezas limpiadas × 100`, sobre el universo total, contando por
  ejecución (sin doble conteo).
- **Ventana:** por **fecha de limpieza** (`ejecuciones_checklist.timestamp_inicio`). Es forzoso:
  las piezas sin auditar no tienen fecha de auditoría, así que la única fecha común es la de
  limpieza. (Distinto de los conteos del N1, que van por fecha de auditoría — miden cosas
  distintas.)
- **Aprobaciones automáticas (no humanas) = NO auditadas:** tanto las piezas que **Cloudbeds
  auto-aprueba** al sincronizar como las del **cierre de día 23:55** (veredicto
  `aprobado_automatico`, auditor "Sistema") cuentan como **NO auditadas** → **bajan la cobertura**
  (nadie humano las revisó). El **numerador cuenta solo veredictos humanos** (`aprobado` /
  `aprobado_con_observacion` / `rechazado`), nunca `aprobado_automatico`. **Contraparte para el
  trabajador:** esas mismas piezas quedan **aprobadas** y **NO lo perjudican** (lado "no
  auditadas / B"). Mismo dato, dos lecturas: baja la cobertura de la supervisora, no la calidad
  del trabajador. Ver la tuerca transversal «Veredicto `aprobado_automatico`».
- **Fuente:** derivable del `LEFT JOIN ejecuciones_checklist → auditorias`; la señal base ya
  existe en `ReportesService::auditoriasPendientes` (hoy por día/turno) → **generalizar a rango**.
- **Enganche con el trabajador:** es el `A ÷ (A+B)` del trabajador (créditos auditados vs no
  auditados), pero contando **piezas de toda la sección**.
- **Estado:** ✅ confirmado. Falta el método por rango sobre el universo.

### KPI S2.2 — % de rechazo de la sección
- **Qué mide:** de lo que se auditó, cuánto **hubo que rehacer** (re-clean rate de la industria).
- **Fórmula:** `rechazadas ÷ total auditadas × 100`. *(«total auditadas» = solo veredictos
  humanos; **excluye `aprobado_automatico`** — no es auditoría real.)*
- **Fuente:** ✅ ya existe agregado — `ReportesService::kpiTasaRechazo(..., usuarioId=null)`.
  Meta actual 5 % (benchmark industria <5 %).

### KPI S2.3 — % de aprobación a la primera de la sección
- **Qué mide:** cuánto **pasó bien de una** (inspection pass rate de la industria).
- **Fórmula:** `(aprobadas + aprobadas con observación) ÷ total auditadas × 100`. *(excluye
  `aprobado_automatico` del numerador y del total — `kpiAprobacionPrimera(..., usuarioId=null)` lo
  filtra a nivel de sección. Por trabajador, en cambio, cuenta como aprobada: ver decisión del
  22/09/2026.)*
- **Fuente:** ✅ ya existe agregado — `ReportesService::kpiAprobacionPrimera(..., usuarioId=null)`.
  Meta actual 95 % (benchmark ~98 %).
- **Nota:** S2.2 y S2.3 son **complementarios** (suman ~100 %: lo que no se rechaza, se aprueba
  de una). Se mantienen los dos por ser intuitivos desde ángulos opuestos; se puede dejar uno
  solo si más adelante se prefiere.

### KPI S2.4 — Calidad según Recepción  *(v7, fórmula de gerencia del 10/10/2026)*
- **Qué mide:** de las piezas que **la supervisora aprobó** y Recepción revisó antes de entregarlas al
  huésped (inspección pre-entrega, [revision-entrega.md](revision-entrega.md)), cuánto le aprobó
  Recepción. Es la calidad de su aprobación vista «con ojos de cliente».
- **Fórmula:** `(aprobadas − rechazadas) ÷ (aprobadas + rechazadas) × 100`, con **mínimo 0 %**
  (decisión de Nicolás, 10/10: un período con más NO que SÍ queda en 0 %, no en negativo). Cada NO
  pesa el doble: 18 SÍ y 2 NO = 80 %; 1 SÍ y 3 NO = 0 %.
- **Aprobadas / rechazadas = la columna «Recepción»** (regla del 05/10): una pieza por cada
  inspección **aprobada por ella** (no el cierre automático) que Recepción revisó; si recibió al
  menos un NO, es rechazada. **Los totales son solo lo que revisó Recepción** (decisión de Nicolás,
  10/10): lo que ella aprobó y Recepción no revisó no entra. **v7.1 (10/10):** solo cuentan las
  revisiones hechas con la pieza **Aprobada o Aprobada c/obs.**: un NO a una pieza que ya se ensució
  (el huésped la usó) no le baja la calidad a quien la aprobó antes.
- **Ventana:** fecha de la revisión de Recepción (un mes cerrado no cambia). Sin revisiones de
  Recepción en el período → «—». La re-limpieza de un NO no cuenta como inspección.
- **Por supervisora.** Se ve en la columna **«Calidad»** de «Supervisora · Inspección» y del «Resumen
  mensual de inspecciones», y en **«Recepción: calidad %»** de la pestaña «Supervisores» del Excel
  mensual (el TOTAL de cada hotel sale de los SÍ y NO sumados, no del promedio de las calidades).
  Código: `ReportesService::calidadRecepcionPct()`.
- **Bono:** la app entrega el %; el monto del bono no se calcula en la app.

**Fechas variables:** los tres KPIs del N2 respetan el requisito transversal — día / semana / mes
/ rango personalizado.

**Nota técnica (al construir):** al agregar la sección, cuidar el **doble conteo** de
re-limpiezas (una pieza rehecha por otra persona entra en las "asignadas" de dos personas) y de
nocheros (2 ejecuciones/día) → contar por ejecución + la regla de "asignado" ya definida en el N2
del trabajador.

**Estado del Nivel 2:** ✅ cerrado (15/09).

## Nivel 3 — Comparativa  `[CERRADO ✅]`

La comparativa de la supervisora es **distinta a la del trabajador** por dos motivos ya
establecidos: hay **una sola sección** (el universo, compartida por todas las supervisoras) y son
**pocas** (cubren ambos hoteles). Por eso es **deliberadamente más simple**: no busca el rigor
estadístico del trabajador, sino una **vista rápida de qué está pasando en el hotel** — quién
audita y quién se queda atrás. Tiene **dos lentes** + metas configurables.

### Lente 1 (principal) — La sección contra metas + tendencia
Aplica a los 3 porcentajes del N2 (cobertura, rechazo, aprobación a la primera) sobre el universo.
- **Semáforo contra META** (no contra σ): 🟢 cumple · 🟡 cerca · 🔴 lejos de la meta.
- **Tendencia:** valor del período vs. el período anterior → flecha ▲▼ (¿la sección mejora o
  empeora en el tiempo?).
- **Dirección por KPI:** cobertura y aprobación a la primera → *más = mejor* (alerta si **bajo**
  la meta); % rechazo → *menos = mejor* (alerta si **sobre** la meta).

### Lente 2 (secundaria) — Entre supervisoras, en lo personal
Aplica a las métricas personales de auditoría del N1, para ver **quién audita y quién se queda
atrás**:
- **Piezas auditadas** por cada una · ~~**tiempo por auditación**~~ (retirado en la v7.10) · **aporte a la cobertura**
  (piezas que auditó ella ÷ total limpiadas de la sección).
- **Versión simple (NO σ):** por cada supervisora → su valor · **promedio simple** del grupo · Δ
  (su valor − promedio). Nada más. Motivo: con 2-3 personas el σ sería ruidoso; el promedio simple
  basta para la vista rápida. Es a propósito menos sofisticada que la del trabajador.
- **Tiempo por auditación = dos lados** (muy lento = no da abasto; muy rápido = revisión
  superficial), igual que el trabajador.
- **Fuente:** `ReportesService::resumenMensualAuditores` (por `auditor_id`) → generalizar a rango;
  el aporte a la cobertura cruza lo auditado por ella con el total limpiado del universo.

### Metas y configuración
- **Metas configurables desde Ajustes** (mismo patrón que los umbrales de alertas predictivas /
  del trabajador), por rol con el permiso correspondiente.
- **Defaults:** % rechazo ≤ **5 %**, % aprobación a la primera ≥ **95 %** (ya existen en el
  código como metas), y **cobertura ≥ (meta a confirmar, propuesta inicial ~90 %)**. La meta de
  cobertura es la única sin número histórico → se fija contigo; al ser configurable, no bloquea.

**Estado del Nivel 3:** ✅ cerrado (15/09).

---

> **✅ Definición de KPIs de la SUPERVISORA COMPLETA (N1 + N2 + N3).** Con el Trabajador ya
> cerrado, ambos roles del equipo de Aseo quedan definidos. Próximo: armar las **piezas** —
> reporte de KPIs y reporte de sueldos (cruce por RUT, reusar `ExcelExport`).

---

# Rol C — Recepción (inspección pre-entrega)

Recepción no limpia ni inspecciona aseo: revisa cada pieza antes de entregarla al huésped (SÍ / NO,
[revision-entrega.md](revision-entrega.md)). Sus SÍ/NO alimentan la calidad de la supervisora (KPI
S2.4) y, desde la v7.1, su propia producción.

### KPI R1 — Producción de la inspección pre-entrega  *(v7.1, decisión de Nicolás del 10/10/2026)*
- **Qué mide:** cuántas piezas revisó cada recepcionista antes de entregarlas.
- **Fórmula:** **una por limpieza**: las revisiones de la misma persona sobre la misma pieza y la misma
  limpieza (`ejecucion_id`) cuentan una vez. Revisar de nuevo sin que se haya vuelto a limpiar no
  suma; después de una re-limpieza, sí. Ejemplo: SÍ a la 205, otro SÍ 10 min después y, tras una
  re-limpieza, otra revisión = **2**. Si dos personas revisan la misma limpieza, le suma a las dos.
- **Resultado:** dentro de una limpieza el NO manda (SÍ y después NO = una no aprobada), igual que
  la columna «Recepción» de las supervisoras. Se muestran inspecciones, SÍ, NO y % NO.
- **Ventana:** fecha de la revisión. **Quiénes:** todos los que registraron revisiones en el período;
  no se filtra por `kpis.excluido` (en prod lo tienen todos los roles menos Trabajador).
- **Dónde:** tabla «Por recepcionista» en la sección «Inspección pre-entrega (Recepción)» de Reportes y
  pestaña «Recepción» del Excel mensual (un bloque por hotel y el total; el % NO del TOTAL sale de los
  sumados). Código: `RevisionEntregaService::produccionPorRecepcionista()`.
- **Bono:** la app entrega los conteos; el monto no se calcula en la app.

---

## Planilla «KPI ASEO» de RRHH (bonos) — análisis del 01/10/2026

> Planilla `KPI-JUL_26.xlsx`, pestaña **KPI ASEO**, que RRHH usa para calcular parte de los bonos.
> Las columnas A–I las arma **otra macro de RRHH** y se pegan en esta hoja (la pestaña PERSONAL
> está desactualizada; la nómina vigente vive en la hoja de la macro). Objetivo: que la app entregue
> esos datos y, a futuro, los calcule. **Estado: IMPLEMENTADO en v6.15.1 (01/10/2026)** — columnas en
> Reportes → «Resumen mensual por trabajador» y su CSV (`BonoAseoService`); ver «Cómo quedó construido».

### Cálculo por trabajador (con las correcciones confirmadas por RRHH)

| Col. | Qué es | Regla | En la app |
|---|---|---|---|
| C | Hab. hechas | dato (macro) | `habitaciones` del resumen mensual: **las que quedaron bien** (aprobadas + sin inspeccionar), una por limpieza, sin áreas comunes ✅ |
| D | Días trabajados | dato (macro) | `dias_trabajados` (KPI 1.4) ✅ |
| E | Tipo de jornada | Parcial / Ordinaria | `usuarios.jornada` (`parcial` / `completa`) ✅ |
| F | Actividades por día | C ÷ D | derivable |
| K | Observaciones de aseo | dato | **casillas del checklist que el auditor le desmarcó** («tareas que no completó satisfactoriamente»), en aprobadas con observación y en rechazadas; solo piezas de huésped ✅ |
| — | **Base** (hab/día) | **variable según ocupación**; jornada parcial = la mitad | **corte manual por mes** en Reportes (ver abajo) |
| L | Eficacia | `min(F ÷ base, 1)` con la base **de su jornada** | derivable |
| M | % act. observadas | K ÷ C, **tope 100 %** | derivable |
| N | % logro | (1 − M) × L | derivable |
| O | Factor de peso | N ≤ 0,7 → 0,427·N; si no → 2,333·N − 1,333 | derivable |
| J | Resultado («% calidad»; en la app **«KPIs Calidad»** desde el 04/10/2026) | N × O | derivable |
| I | Actividades extras | `max(F − base, 0) × D` | derivable |

**Correcciones confirmadas por RRHH (01/10/2026)** sobre la planilla de julio:
1. **Extras (I):** se multiplicaba el exceso diario por F (hab/día); lo correcto es **× D (días
   trabajados)**. En julio, el total de extras pasa de 173 a 273.
2. **Eficacia (L):** dividía por 18 para todos; desde que existe la jornada parcial debe usar **la misma
   base que I** (la mitad para parcial).

**Confirmado sin cambios (intencional):** el texto «59 %» de la etiqueta quedó pegado (la fórmula, 90 %,
es la correcta); cada supervisora tiene un denominador distinto según su cargo y dedicación; las
observaciones pesan distinto según su origen (recepción, particulares, empresas) por su impacto en la
imagen del hotel.

### Base variable (el «18»)

La base **no es fija: depende de la ocupación**. Decisión de Nicolás (01/10/2026): **por ahora es
manual** — el «Corte hab./día» que se edita en Reportes junto al título del resumen mensual (ver «Cómo
quedó construido») —; **en una próxima sesión se busca la fórmula para automatizarla**. Opciones ya
conversadas para esa sesión:

- **A — Base por mes en Ajustes:** RRHH la carga y la app la aplica (parcial = la mitad). Simple; el mismo
  número para todo el mes.
- **B — Tabla ocupación → base:** tramos que define RRHH y que la app aplica día a día. Requiere empezar a
  **guardar la ocupación diaria** de Cloudbeds (hoy la app solo guarda la foto actual por pieza, sin
  historial); solo sirve desde que se active.
- **C — Base = carga real del día:** piezas por limpiar ese día ÷ personas trabajando (parcial cuenta como
  media). Sale de datos que la app ya tiene, también hacia atrás, pero cambia el concepto de base.

Si la base cambia según la ocupación, lo natural es calcular las extras **día por día** contra la base
de ese día, no con el promedio del mes. La planilla no puede hacerlo; la app sí.

### Cómo quedó construido (v6.15.1, 01/10/2026)

- **Dónde:** Reportes → «Resumen mensual por trabajador». Entre «Hab. hechas» y «Créditos» van Act./día,
  Observ., % observ., Eficacia, % logro, Factor, Resultado y Extras; cada título explica su fórmula.
  El CSV del mes trae lo mismo con el **RUT** como llave, en el orden de la planilla de RRHH, y una fila
  con el corte usado.
- **Cambios del 04/10/2026 (pedido de Nicolás):**
  - «Resultado» se llama **«KPIs Calidad»** en la pantalla y en el Excel (misma fórmula, N × O).
  - Columna nueva **«Hab. limpiadas»** antes de «Hab. hechas» = hab. hechas + rechazadas: todo lo que
    limpió, haya quedado bien o no. Informativa: el bono sigue usando hab. hechas (C).
  - El resumen de inspecciones suma **«Observaciones»** por inspector = casillas que ese inspector
    desmarcó en el mes (la misma K de los trabajadores, contada desde quien inspecciona; la suma de las
    dos columnas coincide salvo limpiezas que crucen el cambio de mes).
  - Un solo botón **«Exportar Excel»** arriba abre una ventana para elegir: resumen mensual, KPIs del
    período o inspecciones pendientes de un día. El resumen mensual baja **un .xlsx con dos pestañas**:
    «Trabajadores» (hotel elegido, lo que antes era el CSV del mes) y «Supervisores» (un bloque por hotel
    y uno con el total, siempre los dos hoteles). Se quitó el CSV mensual de inspecciones.
  - Más tarde el mismo día (v6.16.1): en pantalla «Hab. hechas» pasa a llamarse **«Desglose hab.»** (muestra
    las que quedaron bien + las rechazadas en rojo); en el Excel sigue «Hab. hechas», el nombre de la planilla
    de RRHH. Y arriba, entre los KPIs, la tarjeta **«Habitaciones limpiadas»** del período elegido = el
    «limpiadas» de la sección Supervisora (`ReportesService::kpiLimpiadas`, mismas condiciones que
    `seccionSupervisora`).
- **Corte hab./día:** cuadro junto al título. Se guarda **por mes** (`alertas_config`, clave
  `bono_corte_hab_dia_YYYY-MM`); un mes sin valor propio hereda el del último mes que lo tenga y, si no
  hay ninguno, **18**. Entre 1 y 100, un decimal. Editarlo exige `reportes.editar_corte` (solo
  administración); verlo, `reportes.ver`. Queda en el log de auditoría.
- **Fórmulas** en `BonoAseoService::calcular` (puras, con tests sobre casos de la planilla de julio: la
  jornada completa calza exacto con la planilla; la parcial cambia por las dos correcciones de RRHH).
- **Sin jornada definida** no hay base: eficacia, logro, factor, resultado y extras quedan «—» y la fila
  muestra «Sin jornada» (se asigna en Usuarios). Sin habitaciones hechas, % observ. y lo que depende de
  él quedan vacíos, igual que en la planilla.
- **Observaciones = casillas desmarcadas** por el auditor (`ejecuciones_items.desmarcado_por_auditor`),
  atribuidas a quien marcó la casilla (si nadie la había marcado, a la dueña de la limpieza), por fecha
  de limpieza y solo en piezas de huésped (el universo de «hab. hechas»). Cada casilla cuenta una vez.
- **% observadas con tope 100 %:** se dividen casillas por habitaciones, como en la planilla, y las
  rechazadas no están en «hab. hechas»; sin tope el logro podría salir negativo.
- **Promedio del mes, no día por día:** igual que la planilla de RRHH (extras = hab. hechas − base × días).

### KPIs por hora (v7.18, desde noviembre de 2026)

Pedido de gerencia del 06/11/2026: quien apoya a otras áreas hace menos piezas y le bajaba el bono; quien hace muchas
horas extras tenía el hab./día «al cielo». Desde **noviembre de 2026** el bono y la Productividad se miden por hora.
**Octubre y los meses anteriores no cambian** (`BonoAseoService::POR_HORA_DESDE`).

**Fórmulas** (`BonoAseoService::calcularPorHora`; las horas salen de `HorasAseoService`):

| Col. | Qué es | Regla |
|---|---|---|
| — | **Horas en Aseo** | horas de turno de los días trabajados + horas extras del mes − horas en otras áreas |
| F | Act. por hora | hab. hechas ÷ horas en Aseo, con dos decimales |
| — | **Base** | el corte por hora del mes, **el mismo para jornada completa y parcial** |
| L | Eficacia | `min(F ÷ base, 1)` |
| M, N, O, J | % observadas, logro, factor, KPIs Calidad | igual que antes |
| I | Actividades extras | `max(F − base, 0) × horas ordinarias`, con **horas ordinarias = horas en Aseo − horas extras** (v7.30.3). Ejemplo: 420 hab. en 140 h (30 extras), corte 2,40 → (3 − 2,4) × 110 = 66 |

**Horas de un día:** la jornada completa vale **7,5 h fijas**, sin mirar el turno cargado (v7.30.2); la parcial
cuenta el turno con un **tope de 4 h** (v7.29.1): las «Ayudante Aseo» trabajan 4 h al día, y su turno de 8 h en el
calendario es la ventana en que lo hacen. **Un día trabajado sin turno cargado vale siempre la jornada estándar**: 7,5 h en jornada
completa y 4 h en parcial (decisiones de Nicolás, 08 y 09/11/2026: si limpió, vino, y el personal se divide entre completa y
parcial). La fila lo avisa con la etiqueta «N días sin turno». Si después le cargan el turno, la etiqueta se quita sola.

**Horas extras** ([horas-extras.md](horas-extras.md)): son un total por persona y mes, así que solo suman en un período
que **cubre el mes completo** (desde ≤ día 1 y hasta ≥ último día). En uno parcial no suman y el indicador dice «sin
extras del mes». El resumen mensual y el Excel siempre son del mes completo. Se pueden editar hasta el día 6 del mes
siguiente: **el bono de un mes queda definitivo recién después de esa fecha**.

**Horas en otras áreas** ([cambio-tarea.md](cambio-tarea.md)): se descuentan sobre el total y no por día, para que las
que pasan del turno de ese día se compensen con las extras. Solo las de los días que entran en la fila. En
completa, anotar 8 h significa «todo el día» y descuenta 7,5 h, sea cual sea su turno (v7.30.2); en parcial, anotar
exactamente el largo de su turno descuenta 4 h.

**No se inventan horas.** Si falta el dato, el bono queda «—» y la fila dice por qué:
- **Sin jornada:** la colación depende de ella. La jornada no tiene historial: si cambia a mitad de mes, aplica a todo
  el mes.
- **Sin horas:** sus horas en otras áreas igualan o superan sus turnos más sus extras.

**Corte por hora:** cuadro «Corte hab./hora» de Reportes → Mensual. Se guarda por mes (`alertas_config`, clave
`bono_corte_hab_hora_YYYY-MM`), con dos decimales, entre 0,50 y 6,00; el rango angosto hace que escribir 18 por costumbre
dé error en vez de dejar a todas con una eficacia cercana a 13 %. Un mes sin valor propio hereda el del último mes que lo
tenga. Si no hay ninguno, se calcula del corte por día vigente de ese mes ÷ 7,5 (18 → 2,40).

**Productividad por hora** (`ReportesService::kpiProductividadPorHora`): hab. hechas ÷ horas en Aseo de las filas de la
ficha, el mismo cálculo que el bono. Las rechazadas ya no suman (por día, el numerador eran todas las limpiezas
terminadas). Quien no tiene horas queda fuera de la cuenta del equipo y el indicador dice cuántas son. Un período que
empieza antes del 01/11/2026 sigue por día.

**Filtro de hotel:** los días trabajados se cuentan por hotel, como siempre. Las horas en otras áreas se descuentan de
los días de esa fila, y un día con solo horas anotadas se atribuye por `hotel_default`, igual que Cambio Tarea. Las
extras van enteras, porque son de la persona. Solo afecta a quien trabaja en los dos hoteles y se mira uno: **con «Ambos
hoteles» el número es exacto**.

**Excel mensual:** suma «Horas de turno», «Horas extras», «Horas en otras áreas» y «Horas en Aseo», y «Act. por hora» en
vez de «Act. por día». Si faltan las horas, la columna «Horas en Aseo» dice el motivo.

### Pendientes con RRHH

1. La respuesta sobre la **supervisora** llegó cortada.
2. Calidad de la sección: **J37 y J43** son dos fórmulas para lo mismo con pesos distintos para
   «empresas» (×2 y ×3). ¿Cuál vale?
3. Días laborales (B2): `NETWORKDAYS.INTL(…,"0000010")` da libre el **sábado**, no el domingo (en julio
   coincide; en otros meses no).
4. **Hoja de la macro:** sus columnas de entrada y de dónde saca hoy «hab. hechas» y «observaciones»,
   para que el exportable de la app calce exacto.
5. ~~Definir «hab. hechas» y «observaciones»~~ → definidos por Nicolás el 01/10/2026 (ver la tabla).
6. Para conversar: las personas de jornada completa («especialista aseo») hacen 4–7 hab/día contra una base
   de 18, así que su resultado queda cerca de 0. Si hacen otras tareas (áreas comunes, apoyo), contar solo
   habitaciones las castiga. La app ya tiene créditos de áreas comunes que podrían sumar como actividades.
   Medido con noviembre de 2026: ver «Análisis del bono de noviembre de 2026» (abajo).

### Análisis del bono de noviembre de 2026 (02/12/2026)

Primer mes por hora, revisado con Nicolás con las consultas de `build/consultas/analisis-bono-noviembre-2026.sql`
(SOLO LECTURA, fuera del repo). Corte usado: **2,40 hab/hora** (derivado de 18 ÷ 7,5; nunca se guardó uno propio).

**Hallazgos:**
1. **La parcial se contaba a 8 h por día** → corregido en la v7.29.1 (tope de 4 h). Los horarios de la app lo
   respaldan: las parciales de la mañana trabajan en la app entre 2,4 y 4,3 h al día. Hay una excepción,
   por sus horas extras.
2. **Las piezas pesan lo mismo** para las dos jornadas: 8,3 créditos de promedio y 30–39 % con cambio de sábanas.
   Las parciales de la tarde hacen entre 40 % y 100 % de piezas Noche premarcadas (v7.24), que suman como una pieza
   completa.
3. **Las completas ocupan el día:** piezas en la mañana, áreas comunes de 10–11 h a 13:30–14:30 y después lo anotado
   en Cambio Tarea. No hay horas perdidas; lo que las baja es que **las áreas comunes no suman al bono** pero sí
   ocupan horas en Aseo. Un área vale ~2 créditos contra 8,3 de una pieza, así que sumarlas por créditos casi no
   cambia nada.
4. **Las áreas comunes se usan para tareas de blancos** (Costura, Plancha, Desmanche, Área Blanco, Bodega de
   sábanas, Cambio de faldón): 98 de 805 en noviembre. Son de otras áreas y deberían ir por **Cambio Tarea**, donde
   sus horas se descuentan. Nicolás lo conversa con la supervisora.
5. **Simulación** (cálculo a mano, no programado): cada área común de limpieza = 1 pieza, sin las de blancos. El
   equipo pasa de 2,85 a 3,27 hab/hora. Con el corte en 2,40 nadie baja y suben quienes hacen áreas.
   Con un corte de 2,78 (85 % del equipo) baja parte del equipo; en un caso, porque le cuentan las horas de sus
   tareas de blancos sin que esas tareas sumen. El detalle por persona queda fuera del repo, que es público.

**Para decidir con RRHH y la supervisora (nada construido):**
- Cuánto vale un área común en el bono: un valor fijo (p. ej. 1 pieza) o medir el bono en **créditos por hora**,
  recalibrando los créditos de las áreas según su tiempo (áreas beta por m², v7.27).
- Si una pieza Noche premarcada debe valer lo mismo que una limpieza completa.
- La fórmula del corte: fijo (hoy), **relativo al equipo** (exigencia × hab. hechas del equipo ÷ horas en Aseo del
  equipo, se ajusta sola a la ocupación; con 0,85 da 2,42 en noviembre) o fijo revisado cada trimestre. Subirlo
  recién cuando las áreas cuenten y las tareas de blancos vayan por Cambio Tarea.
- **Noviembre se cierra con el corte en 2,40.**

## Banco de KPIs de la industria (referencia, NO comprometidos)

De la búsqueda del 13/09/2026 (detalle en la memoria del proyecto). Guardados por si
suben de nivel más adelante; **ninguno es Nivel 1**:

- **Room turnaround time** (checkout → habitación lista): no se puede hoy (falta hora
  de checkout de Cloudbeds). *Ops.*
- **% habitaciones listas a tiempo** (antes del check-in): falta concepto de deadline. *Ops.*
- **Tiempo de respuesta a incidencias** (pieza prioritaria/cambio de estado). *Ops.*
- **CPOR** (coste por habitación ocupada): necesita $. *Pieza sueldos.*
- **Score de limpieza del huésped** (Booking/encuestas): la app no ingiere reseñas. *Recepción/futuro.*

Benchmarks útiles como metas: hab/turno **12–18**, min/hab **25–30**, pass rate **~98%**,
re-clean **<5%**.

---

## Registro de decisiones

| Fecha | Decisión |
|---|---|
| 13/09/2026 | Alcance solo Aseo; cruce por RUT; asistencia fuera (futura app de horarios). |
| 13/09/2026 | Nivel 1 = **cantidad, tiempo, créditos**. |
| 13/09/2026 | Créditos en **dos etapas** (aprobados auditados + no auditados); no auditadas cuentan como aprobadas; rechazadas fuera. |
| 13/09/2026 | Ventana de fecha **variable** y **única** para todos los KPIs = fecha de limpieza. |
| 13/09/2026 | KPIs validados contra el estándar de housekeeping; no falta ninguno básico. |
| 13/09/2026 | KPI 1.3 (habitaciones limpiadas) también en dos etapas (aprobadas / no auditadas), coherente con 1.1. **Nivel 1 cerrado.** |
| 13/09/2026 | Orden de trabajo: **un rol a la vez por niveles** — primero Trabajador (N1→N2→N3), después Supervisora. |
| 13/09/2026 | Nivel 2 (trabajador): "esperado" = créditos del checklist **vigente a la fecha**; una re-limpieza cuenta **1 vez**. |
| 13/09/2026 | **Espacios comunes = KPIs propios y separados** de habitaciones (mismos índices, partición por `es_espacio_comun`). Mergeables a futuro si la administración lo decide; la base queda hecha igual. |
| 13/09/2026 | Atribución Nivel 2: Esperado **pegajoso** (no se quita al rechazar) y **acumulativo** (quien rehace también suma esperado); resultado (aprob/rech + créditos) a quien hizo cada ejecución. |
| 13/09/2026 | Nuevo KPI Nivel 2: **créditos promedio por habitación** (créditos ÷ habitaciones). |
| 13/09/2026 | Resultado de auditoría: aprobada = todos los créditos; con observación = solo ítems marcados; **rechazada = pierde TODOS los créditos + queda rechazada**. Auto-relimpieza **no recupera**; si la rehace otro, ese gana la habitación completa (+esperado, +créditos). **Nivel 2 del trabajador cerrado.** |
| 14/09/2026 | Explícito: piezas **sin auditar al cierre del día = aprobadas** para los KPIs del trabajador (no lo penaliza la falta de auditoría; cobertura baja = señal de la Supervisora). Realización se mantiene (mide ejecución de lo asignado; Cumplimiento = Realización × Calidad). |
| 14/09/2026 | Nivel 3 (trabajador): comparación con el grupo sobre **todos** los KPIs — valor · promedio · Δ · **semáforo por σ (1σ/2σ, configurable)**. Mínimo de datos configurable; nuevos/pocos datos fuera del promedio. Comparación respeta el filtro (hotel). |
| 14/09/2026 | **Tiempo y ritmo = semáforo de DOS lados**: alejarse mucho del promedio hacia cualquier lado alerta (muy lento = ayuda; muy rápido = posible mal uso/gaming). **Nivel 3 cerrado → definición de KPIs del Trabajador COMPLETA.** |
| 15/09/2026 | **Leveling de la Supervisora = mismo criterio que el trabajador**: N1 números planos, N2 porcentajes, N3 comparativa. La cobertura de auditoría (que es un %) baja al **Nivel 2**, no al 1. |
| 15/09/2026 | **Créditos NO aplican a la supervisora** — no miden su trabajo. Fuera de sus KPIs. |
| 15/09/2026 | **Nivel 1 supervisora = su producción de auditoría en crudo, lo más básico:** (S1.1) piezas auditadas por veredicto (aprobadas / con observación / rechazadas / total) y (S1.2) tiempo por auditación. Atribución por `auditor_id`; ventana propuesta = **fecha de auditoría** (no fecha de limpieza). |
| 15/09/2026 | **Tiempo por auditación → opción (C):** grabar el `timestamp_inicio` de la auditoría (agrega columna al schema + evento "abrir habitación" en `/auditoria`; fin = instante del veredicto). Hoy `auditorias` solo tiene `created_at`. **Nivel 1 de la Supervisora cerrado.** |
| 15/09/2026 | **Fechas variables (requisito):** todos los KPIs de la supervisora deben poder observarse en día / semana / mes / **rango personalizado** — misma tuerca transversal del proyecto. |
| 15/09/2026 | **Ámbito de la Supervisora = universo total (ambos hoteles):** hoy no hay "sección" — las supervisoras cubren ambos hoteles (quedan cerca). Parametrizable por hotel a futuro; sin tocar schema. |
| 15/09/2026 | **Nivel 2 supervisora = set acotado, 3 porcentajes:** (S2.1) cobertura de auditoría, (S2.2) % de rechazo de la sección, (S2.3) % de aprobación a la primera. Su tarea es más acotada. |
| 15/09/2026 | **Cobertura — Cloudbeds:** las piezas auto-aprobadas por Cloudbeds cuentan como **NO auditadas** (bajan la cobertura de la supervisora); contraparte: para el **trabajador** quedan **aprobadas** al cierre (no lo perjudican). Ventana de cobertura = fecha de limpieza. **Nivel 2 de la Supervisora cerrado.** |
| 15/09/2026 | **4° veredicto `aprobado_automatico`** (cierre de día 23:55 del jefe, auditor "Sistema"): para la supervisora = **no auditada** (fuera del numerador de cobertura y de los % de calidad); para el trabajador = **aprobada** (no lo perjudica). **"Auditoría real" = veredicto humano.** El código del jefe ya lo aplica (`kpiAprobacionPrimera` excluye `aprobado_automatico`). |
| 15/09/2026 | **Nivel 3 supervisora = comparativa con dos lentes + metas** (más simple que la del trabajador, a propósito): **(1) sección vs metas + tendencia** (semáforo contra meta, no σ; flecha ▲▼ vs período anterior) sobre los 3 % del N2; **(2) entre supervisoras en lo personal** (piezas auditadas, tiempo por auditación, aporte a la cobertura) con **promedio simple + Δ** (no σ, son pocas) → "quién audita y quién se queda atrás". Metas configurables desde Ajustes (rechazo ≤5 %, aprobación ≥95 %, cobertura ~90 % a confirmar). Tiempo = dos lados. **Nivel 3 cerrado → definición de la Supervisora COMPLETA (N1+N2+N3).** |
| 16/09/2026 | **Feedback de jefatura (5 puntos sobre el Word) — decisiones:** (1) **Asistencia queda FUERA de la app** (la controla otra aplicación y puede estar desactualizada: alguien falla, traen reemplazo y no se registra) → ningún KPI de fallas; las fallas se aplican en remuneración como descuento/factor. A futuro: la app de asistencia la construyen ellos y expondrá un **API** (jefatura/supervisores se comprometen a mantenerla) que esta app podría consumir — hilo aparte. (2) **Privacidad de tiempos = jerárquica:** nadie ve sus propios tiempos, solo el nivel de arriba (trabajador no ve su tiempo por pieza; supervisora ve los de los trabajadores; admin/jefatura ve el tiempo por auditación de las supervisoras) — para que nadie aprenda a "pasar por debajo" de la app. Hoy se cumple (solo Admin tiene `reportes.ver`); al abrir Reportes a supervisoras, separar la sección Supervisora tras un permiso propio. (3) **Nomenclatura: «Esperado» → «Asignadas»** en todos los textos de usuario (vista, CHANGELOG, docs); el código y el JSON conservan `esperado_*`, igual que Auditoría → Inspección conservó `auditoria.*`. |
| 16/09/2026 | **Pendientes de jefatura:** (4) recuperación **gradual** en auto-relimpieza (50 % la primera vez, 0 % en reincidencia) — falta definir "reincidencia" (propuesta: segundo rechazo de la misma persona en el período) y jefatura reafirma "si la rehace otra persona gana la pieza completa" (hoy la app atribuye por ítem marcado; ver «Cómo quedó construido»). (5) El "12–18 por turno de 8 h" del Word era la **referencia de industria para limpieza**, mal rotulada como meta; jefatura mide inspección: ~3.200 hab/mes entre 2 supervisoras ≈ 60/día ≈ 8 min por inspección → **estándar propio y configurable** (limpieza e inspección), sin citar referencias externas como metas. |
| 16/09/2026 | **Punto 4 RESUELTO — recuperación gradual en auto-relimpieza (regla de jefatura):** la misma persona que rehace su pieza rechazada recupera créditos según el intento en que queda aprobada: **1° = 100 %, 2° = 50 %, 3° o más = 0 %**. La pieza sigue contando como rechazada (R) para calidad/rechazo/cumplimiento; solo cambian los créditos (y por tanto Eficiencia, Créd./pieza y Ritmo). Implementado en `ReportesService::fichaTrabajadores` (`RECUPERACION_TRAS_RECHAZO`), con redondeo por pieza. |
| 17/09/2026 | **Punto 5 RESUELTO — sin estándar de inspección por persona; el KPI de eficiencia del equipo de inspección es la COBERTURA A NIVEL DE EQUIPO:** piezas inspeccionadas (veredicto humano) ÷ piezas limpiadas (= lo que había que inspeccionar), con meta configurable y tendencia — es la S2.1 de la sección, ya construida en v6.4. Sirve para ver si el equipo está holgado o estresado con la inspección y si hace falta más gente. Se asume que no es justo para quien más trabaja; es transitorio hasta separar por áreas (supervisora por área → ahí sí KPI individual). El tiempo por auditación queda como KPI informativo (dos lados vs el grupo), no contra un estándar. El "12–18 por turno" del Word se elimina (era referencia de industria para limpieza, mal rotulada como meta). |
| 22/09/2026 | **«Aprobación a la primera» con el 4° veredicto (reintegración del jefe, v6.5):** el jefe había cambiado `kpiAprobacionPrimera` para contar `aprobado_automatico` como aprobada en TODOS los niveles («decisión de Gerencia 16/09»), y eso chocaba con la ficha: la tarjeta de la sección y «Aprobación a la 1ª (sección)» daban números distintos. Queda la regla del 15/09 aplicada por nivel: **por trabajador** cuenta como aprobada (Gerencia: el trabajador no pierde puntos); **a nivel de sección** queda fuera (S2.3, mide inspecciones reales). |
| 17/09/2026 | **Cobertura del equipo POR TURNO (opción A):** además del total, la sección se desglosa en turno mañana / tarde (la carga no es pareja) para ver dónde el equipo de inspección va holgado o apretado. **Cada limpieza se clasifica por el turno que tenía su trabajador ese día en el calendario de Turnos** (`usuarios_turnos` por fecha del turno de la asignación), no por hora del reloj; sin calendario ese día → fila «Sin turno» (sirve también para ver si el calendario se mantiene). Por turno: limpiadas, inspeccionadas, cobertura (misma meta), rechazo y aprobación a la primera; la tendencia queda solo en el total. Descartada la opción B (corte por hora de término, 18:00 como el reporte de pendientes). Implementado en v6.4 (`seccionSupervisora` → `por_turno`). |
| 17/09/2026 | **Segunda revisión adversarial del incremento → correcciones:** (a) rechazada y rehecha por OTRA persona ya no le cuenta a la rechazada como pieza hecha (seguía sumando A por los ítems heredados a su nombre); (b) `reasignar()` hereda la franja (antes la re-limpieza caía en otro ciclo y esquivaba la gradualidad); (c) `pasada_a_otro` respeta la franja; (d) asignación sin checklist resoluble no entra a Asignadas; (e) la banda «alerta» del semáforo vs meta (−10 / +2 puntos) queda documentada en la ficha y en Ajustes; (f) la ficha en Reportes muestra error + «Reintentar» si el cálculo falla; (g) el tour describía mal la etapa B. **Pendiente de decisión:** créditos heredados de la persona rechazada cuando otra rehace (ver «Cómo quedó construido»). |
| 17/09/2026 | **Privacidad jerárquica IMPLEMENTADA (permiso `reportes.ver_supervisoras`):** la sección «Supervisora · Inspección» (con el tiempo por auditación) se calcula, se envía (`GET /api/reportes/ficha` → `supervisoras`) y se renderiza solo para quien tiene el permiso; el paso del tour se oculta con la bandera `ve_supervisoras`. Semilla: solo los roles que administran la matriz (`permisos.asignar_a_rol`) lo reciben — migración `scripts/migrate-add-permiso-reportes-supervisoras.php`. Una supervisora con `reportes.ver` ve a sus trabajadoras y nada de sí misma. |
| 30/09/2026 | **Reportes coherente (v6.15), tras auditar si los KPIs se guardan y se ven bien:** (a) **los filtros de Reportes nunca se aplicaban** (el controlador leía la URL con `Request::input()`, que solo mira el cuerpo): todo caía en hoy / mes en curso / ambos hoteles, CSV incluidos — corregido con test que pasa por el controlador. (b) **Una sola definición en toda la pestaña:** tarjetas, detalle por trabajadora, resumen mensual y su CSV salen de la ficha (`fichaTrabajadores`); rechazo y aprobación a la 1ª del EQUIPO, de la sección de inspección (solo veredictos humanos, por fecha de limpieza); los de UNA trabajadora, de su fila (la automática cuenta como aprobada, regla del 16/09). «Créditos obtenidos» pasa a ser un número (el de la ficha), ya no un %. El resumen mensual cuenta **ciclos** (no piezas distintas), aplica la escalera 100/50/0 y muestra rechazadas y eficiencia en vez de «créditos máximos». (c) **Decisión de Nicolás: la 2ª limpieza del día sobre la misma asignación (nochero de las 16:00, turnover) es OTRA pieza asignada** — el ciclo pasa a ser pieza · fecha · franja · **vuelta**; una limpieza que empieza después de otra no rechazada abre vuelta nueva, la re-limpieza tras un rechazo sigue en la misma (escalera). Antes la eficiencia podía pasar del 100 % o tapar una pieza no hecha. (d) El atajo «Marcar limpia» (ejecución sin ítems) no cuenta como trabajo: fuera de tiempos, productividad, rechazos, Asignadas y del listado de trabajadoras; la asignación que se resolvió así no le cuenta a quien la tenía. (e) El mínimo de datos del semáforo σ se mide sobre piezas **trabajadas** (A + R). (f) «Pendientes al corte»: lo que aprobó el cierre automático (15:50 o 23:55) sale como «Sin inspeccionar (la aprobó el sistema)» (cierra R5). (g) **Decisión de Nicolás: «Sistema» se queda en el Resumen mensual de inspecciones** — deja a la vista cuántas no se alcanzaron a inspeccionar. |
| 30/09/2026 | **Días trabajados + jornada (pedido de Nicolás):** (a) nuevo **KPI 1.4 «Días trabajados»** = días con al menos una asignación, aunque sea de una sola pieza; no cuentan las asignaciones retiradas sin trabajo (desasignadas, autocanceladas o pasadas a otra persona sin que la tocara) ni el atajo «Marcar limpia». Sale de las asignaciones, **no es asistencia** (sigue fuera de la app, decisión del 16/09). (b) **Jornada** (tiempo completo / parcial) en el usuario, sin definir por defecto; se muestra junto al nombre en las tablas de trabajadores y en los CSV. Ambos en las tres tablas de trabajadores de Reportes y sus CSV. Migración `scripts/migrate-add-jornada.php`. |
| 01/10/2026 | **Planilla «KPI ASEO» de RRHH (bonos) analizada** (ver sección propia). RRHH confirma dos errores: las **extras** se multiplican por **días trabajados** (no por hab/día) y la **eficacia** usa la base **de la jornada** (la mitad para parcial). La **base (18 hab/día) es variable según la ocupación**: por ahora la fija RRHH a mano; la fórmula para automatizarla queda para una próxima sesión (opciones A/B/C). Nada construido todavía. |
| 01/10/2026 | **Bono de aseo de RRHH en Reportes (v6.15.1):** el resumen mensual por trabajador calcula las columnas de la planilla «KPI ASEO» (act./día, observaciones, % observadas, eficacia, % logro, factor de peso, resultado y extras) con las correcciones de RRHH. Definiciones de Nicolás: **hab. hechas = las que quedaron bien**; **observaciones = cada casilla del checklist que el auditor le desmarcó** (corregido el mismo día; primero se había definido como piezas rechazadas + aprobadas con observación); el **corte hab./día** es el único dato manual, se edita en Reportes junto al título, se guarda por mes y solo lo cambia administración (permiso `reportes.editar_corte`). % observadas con tope 100 %. |
| 01/10/2026 | **Rol «Apoyo» (v6.15.2, pedido de Nicolás):** personal de otras áreas que limpia de vez en cuando y cuyo sueldo depende de otras cosas. Quien tiene el permiso `kpis.excluido` (lo trae el rol Apoyo) **no aparece** en la ficha, las tarjetas, el detalle, el selector, el resumen mensual ni el bono, y sus limpiezas **no mueven** los KPIs del equipo (rechazo y aprobación a la 1ª, productividad, ítems desmarcados, cobertura de inspección) ni el tiempo promedio y la tasa de rechazo del Inicio del Admin. Cada número de la ficha es de una sola persona: si una trabajadora rehace una pieza rechazada de Apoyo, la pieza y lo que ella marcó le cuentan a ella (lo heredado no le cuenta a nadie); si Apoyo rehace una de una trabajadora, el rechazo sigue siendo de ella. Las inspecciones que una supervisora hace sobre piezas de Apoyo sí le cuentan como trabajo suyo (resumen de inspecciones). **Límite:** se decide con el rol que la persona tiene HOY; si alguien pasa de Apoyo a Trabajador, su trabajo anterior aparece en los meses pasados. Detalle en `docs/roles-permisos.md` §3.5. |
| 05/10/2026 | **Inspección pre-entrega («visión cliente», v7, pedido de gerencia):** Recepción marca SÍ / NO antes de entregar cada pieza (desde su tarjeta en Habitaciones). Gerencia la quiere para un **KPI de calidad de las supervisoras** (¿lo que aprobó la inspección pasa la mirada del cliente?). **Por ahora solo se guarda**: cada revisión registra el estado de la pieza, la última limpieza (`ejecucion_id`) y la inspección de esa limpieza (`auditoria_id` → quién aprobó). **Pendiente con gerencia la fórmula:** qué revisiones cuentan (¿solo piezas aprobadas por una persona, excluyendo `aprobado_automatico`?), ventana de tiempo entre la aprobación y la revisión, si un NO pesa igual por cualquier motivo, y en qué nivel entra (N2 % de la sección o por supervisora). Ver `docs/revision-entrega.md`. |
| 05/10/2026 | **Re-limpieza por un NO de Recepción y columna «Recepción» (v7, decisiones de Nicolás):** la supervisora puede mandar a re-limpiar una pieza aprobada que Recepción no aprobó (botón «Re-limpiar», con prioridad en la cola) y, con el interruptor prendido, la pieza vuelve sola a la cola de quien la limpió. **Esa re-limpieza no suma para la trabajadora** (ni piezas, ni créditos, ni tiempos, ni Asignadas, ni bono; tampoco le resta a quien la limpió primero) **ni cuenta en los indicadores de inspección**: el NO es de la supervisora, que aprobó la pieza. Los días trabajados sí cuentan. Reportes suma la columna **«Recepción»** por supervisora (aprobadas en verde / no aprobadas en rojo; regla aprobada por Nicolás: una pieza por aprobación, el NO manda, por fecha de la revisión de Recepción) en la sección de supervisoras, el resumen mensual de inspecciones y el Excel. **Pendiente con gerencia:** cómo pesa en el bono de calidad. Ver `docs/revision-entrega.md` §3b. |
| 08/10/2026 | **Limpiezas sin terminar (v6.19, decisión de Nicolás):** el cierre de la noche termina y aprueba toda limpieza que siga en progreso (habitaciones y áreas) para liberar la pieza al día siguiente, pero **quien no apretó «terminar» no recibe créditos de ella** — «no siguieron las instrucciones que se dieron». Queda con `cerrada_por_sistema = 1`: fuera de créditos, piezas hechas (bono), tiempos, productividad, «Habitaciones limpiadas», «Pendientes al corte», cobertura y tasas de la sección; **sí cuenta como asignada y no hecha** (Asignadas y días trabajados). Si la supervisora la da por limpia con «Marcar limpia» antes del cierre, la persona conserva lo que marcó (regla del atajo, sin cambios). Ver [checklist.md](checklist.md) §3.7. |
| 10/10/2026 | **Calidad según Recepción (v7, fórmula de gerencia; KPI S2.4):** gerencia aprobó la inspección pre-entrega tal cual y dio la fórmula de calidad de las supervisoras: `(aprobadas − rechazadas) ÷ totales`. **Decisiones de Nicolás:** los totales son **solo lo que revisó Recepción** (aprobadas + rechazadas de la columna «Recepción»; lo aprobado sin revisar no entra) y el resultado tiene **mínimo 0 %** (nunca negativo). Columna «Calidad» en «Supervisora · Inspección» y en el «Resumen mensual de inspecciones», y «Recepción: calidad %» en el Excel mensual (TOTAL con los SÍ y NO sumados). La app entrega el %; el monto del bono no se calcula en la app. |
| 10/10/2026 | **v7.1 — calidad solo con la pieza aprobada y producción de Recepción (decisiones de Nicolás):** (a) a la supervisora solo le cuentan los SÍ/NO de Recepción hechos con la pieza Aprobada o Aprobada c/obs. (un NO a una pieza que ya se ensució no le baja la calidad; se calcula al leer, así que corrige lo ya registrado); (b) nuevo **KPI R1 «Producción de la inspección pre-entrega»** por recepcionista, **una por limpieza** (revisar de nuevo sin re-limpieza no suma; dentro de una limpieza el NO manda), en Reportes («Por recepcionista») y en la pestaña «Recepción» del Excel mensual. Límite conocido: una pieza que Cloudbeds aprueba por fuera queda ligada a la última aprobación de la app. |
| 11/10/2026 | **Asignadas: la pieza pasada a otra persona sin empezarla ya no cuenta (v7.5.1, decisión de Nicolás):** «los créditos son para quien limpió, y no es justo que a alguien le baje la eficiencia por piezas que no tocó». Origen: la app retiraba a medianoche las preasignaciones (132 el 11/10) y, al dárselas la supervisora a otra persona, a quien las tenía le quedaban como asignadas y no hechas. Desde los turnos del **01/10/2026** una asignación sin trabajo que pasó a otra persona no cuenta en Asignadas (por cualquier motivo: retiro de la app, reparto de carga, ausencia). **El rechazo sigue igual** (la limpió, quedó mal y la rehizo otra: le sigue contando). Septiembre conserva la regla anterior para no mover sus números. |
| 18/10/2026 | **v7.10 — sin tiempos (decisión de Nicolás):** primero pidió quitar el tiempo mínimo para terminar a las piezas marcadas como nochero y en seguida amplió el pedido: sin tiempo mínimo para ninguna limpieza (habitaciones y áreas comunes, incluido el mínimo propio de cada área de la v7.6) y fuera los KPIs de tiempo: tiempo promedio por habitación (tarjeta de Reportes, columna del detalle y del Excel, ficha), ritmo (créditos/hora), tiempo por auditación de las supervisoras y el KPI «Tiempo promedio por habitación» del Inicio del Admin. Se **mantienen** las alertas predictivas «trabajador en riesgo», que usan el tiempo promedio personal (no son un KPI sino un aviso a la supervisora); sin el mínimo, quien termina muy rápido baja su promedio y la alerta avisa más tarde. El bono de RRHH no usaba tiempos: sin cambios. |
| 25/10/2026 | **v7.11 — «No se pudo inspeccionar» (decisiones de Nicolás):** la supervisora llega y ya hay un huésped; la marca así (con un motivo de la lista «sin_inspeccion») para que salga de la bandeja y otra no vuelva a molestar. Veredicto **`sin_inspeccion`**, firmado por ella; la pieza queda **igual que con el cierre automático** (`aprobada_automatica`, Clean). **KPIs igual que `aprobado_automatico`:** para la trabajadora, aprobada sin inspeccionar (lado B, cuenta en piezas, créditos y bono); para la sección, **no auditada** (baja la cobertura, fuera de los % de rechazo y aprobación a la 1ª); para la supervisora no es una inspección (fuera de «Supervisora · Inspección», de su Total y de sus Aprobadas, y de la calidad según Recepción). **Nombre distinto en reportes:** «Sin inspección» — columna propia en el «Resumen mensual de inspecciones» (pantalla y Excel) y «Sin inspección (motivo)» en «Pendientes al corte» (pantalla, CSV, correo de las 23:50). En el Inicio del Admin cuenta como el automático (aprobadas del día y total de la tasa de rechazo). |
| 07/11/2026 | **v7.16 «Cambio Tarea» y v7.17 «KPIs por hora» (pedido de gerencia del 06/11; decisiones de Nicolás):** en noviembre mucha gente de Aseo apoyó en otras áreas y le bajaron las piezas por día y el bono; otra persona hizo muchas extras y sus piezas por día se fueron «al cielo», porque el corte está pensado para un día de **7,5 h** (turno de 8 h con 30 min de colación no pagada en jornada completa). **v7.16** (construida): la supervisora anota, **solo el mismo día**, las horas que cada persona de Aseo estuvo en otra área ([cambio-tarea.md](cambio-tarea.md)); el bono todavía no cambia. **v7.17** (aprobada, sin construir): horas en Aseo = turnos de los días trabajados (piezas, áreas comunes u horas anotadas; colación descontada en completa; sin turno = promedio de sus turnos del mes) + **extras del mes que carga el Admin** − horas en otras áreas; **bono y Productividad pasan a hab./hora**, corte escrito directo por hora y la misma base para completa y parcial; las extras valen como horas normales, con fecha, sin prorrateo; las áreas comunes cuentan como Aseo (no se descuentan), así que los días de solo áreas pasan a contar. Aplica desde noviembre 2026 (los días 1–7 sin horas anotadas); los meses anteriores quedan como se calcularon. |
| 08/11/2026 | **v7.17 «Horas extras» (decisiones de Nicolás):** se adelanta la ventana de extras del Admin como entrega propia y los «KPIs por hora» pasan a ser la **v7.18**. Las extras se cargan como **total del mes por persona** (no con fecha), en una **cuadrícula del año** (personas × meses) en Reportes → Mensual; cada mes se escribe desde su día 1 hasta el **6 del mes siguiente** y después queda en solo lectura. Permiso nuevo `horas_extras.registrar` (Admin). Solo guarda el dato: el bono todavía no cambia. Queda por decidir en la v7.18 cómo cuentan las extras en un período que no es el mes completo. Ver [horas-extras.md](horas-extras.md). |
| 08/11/2026 | **v7.18 «KPIs por hora» (decisiones de Nicolás):** las extras solo suman si el período cubre el mes completo; en uno parcial, el indicador dice «sin extras del mes». Plan aprobado con estas reglas: un período que empieza antes del 01/11 sigue por día; un día solo cuenta si la persona empezó alguna limpieza (pieza o área común) o tiene horas anotadas, así que tener piezas a su nombre sin empezar no suma (reemplaza, desde noviembre, la definición del 30/09); anotar el largo exacto del turno descuenta sus horas de trabajo; un día trabajado sin turno cargado vale siempre la jornada estándar, 7,5 h en completa y 3,75 h en parcial (reemplaza al «promedio de sus turnos del mes» del 07/11); sin jornada o sin horas, el bono queda «—» con el motivo; corte por hora entre 0,50 y 6,00, derivado del corte por día ÷ 7,5 si no hay uno guardado; con un hotel filtrado, las extras van enteras; la Productividad por hora usa las hab. hechas, igual que el bono. Ver «KPIs por hora». |
| 02/12/2026 | **v7.29.1 — la jornada parcial vale 4 h por día (decisión de Nicolás, «los parciales trabajan 4 horas al día»):** al revisar el bono de noviembre (primer mes por hora) las 12 «Ayudante Aseo» tenían en el calendario turnos de 8 h (08–16 o 14–22), y la app les contaba 8 h por día: con el mismo corte por hora, su meta pasaba de 9 hab/día (octubre) a 19,2, y su eficacia caía a la mitad (p. ej. 69,8 % en vez de 100 %). El turno de 8 h es la ventana en que trabajan, no sus horas: en parcial cada día vale el turno con un **tope de 4 h** (`HorasTurno::MAX_PARCIAL_MIN`), igual que un día sin turno. Anotar el turno completo en otras áreas descuenta esas 4 h; otras cantidades se descuentan tal cual. Sin SQL: noviembre se recalcula al leer. A las completas no les cambia nada. Análisis en `build/consultas/analisis-bono-noviembre-2026.sql`. |
| 03/12/2026 | **v7.30.2 — la jornada completa vale 7,5 h fijas por día (decisión de Nicolás):** el 02/12 se acortaron turnos en el calendario y, como la app restaba la colación al turno cargado, las completas bajaron a 7 h por día o menos y su bono de noviembre subió solo. Ahora el calendario no mueve sus horas (`HorasTurno::COMPLETA_MIN`): lo que trabajen de más va en Horas extras y el apoyo en otras áreas, en Cambio Tarea, donde 8 h siempre son «todo el día». Consecuencia aceptada: un día trabajado a medias también vale 7,5 h. La parcial sigue igual (tope de 4 h). Las alertas predictivas siguen leyendo el turno. Sin SQL. |
| 03/12/2026 | **v7.30.3 — las actividades extras usan solo las horas ordinarias (decisión de Nicolás):** horas en Aseo = programadas + extras − otras áreas; hab. ÷ horas en Aseo = act. por hora; (act. por hora − corte) × (horas en Aseo − horas extras) = actividades extras. Antes se multiplicaba por todas las horas en Aseo, así que lo hecho en horas extras, que se pagan aparte, también sumaba. F, L, M, N, O y J no cambian. Desde noviembre de 2026, sin SQL. |
| 09/11/2026 | **v7.18.1 (decisión de Nicolás):** el turno parcial es de 4 h, así que un día trabajado sin turno cargado en jornada parcial vale 4 h y no 3,75 h. La jornada completa sigue en 7,5 h. |
