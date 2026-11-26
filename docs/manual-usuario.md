# Manual de Usuario — Atankalama Aplicación Limpieza

**Versión 1.0** | Aplicación web para gestión de limpieza hotelera

---

## Tabla de Contenidos

1. [Introducción](#introducción)
2. [Cómo acceder](#cómo-acceder)
3. [Home del Trabajador](#home-del-trabajador)
4. [Home de la Supervisora](#home-de-la-supervisora)
5. [Home de Recepción](#home-de-recepción)
6. [Home del Admin](#home-del-admin)
7. [Preguntas Frecuentes](#preguntas-frecuentes)

---

## Introducción

**Atankalama Limpieza** es una aplicación diseñada para gestionar la limpieza de habitaciones en los hoteles Atankalama (1 Sur e Inn) de forma eficiente y colaborativa.

Cada miembro del equipo tiene un perfil diferente con funciones específicas:

- **Trabajador**: realiza la limpieza de habitaciones
- **Supervisora**: asigna habitaciones, audita calidad, ve alertas de desempeño
- **Recepción**: ve estado de habitaciones, puede levantar tickets de mantenimiento
- **Admin**: configura la app, gestiona usuarios, permisos y reportes

---

## Cómo acceder

### Primer acceso

1. Abre el navegador en tu teléfono o computadora
2. Ve a la URL que tu admin te proporcionó
3. Verás la **pantalla de Login** con dos campos:
   - **RUT**: tu número de identificación (ej. 12345678-K)
   - **Contraseña**: contraseña temporal que te envió el admin
4. Haz clic en **"Iniciar sesión"**

### Cambio de contraseña (primer login)

La primera vez que entres, la app te obligará a cambiar tu contraseña temporal:

1. Verás una pantalla de **"Cambiar contraseña"**
2. Ingresa tu contraseña actual (la temporal)
3. Ingresa tu nueva contraseña (mínimo 8 caracteres)
4. Confirma la nueva contraseña
5. Haz clic en **"Cambiar"**

A partir de ahora, usarás esa nueva contraseña para entrar.

### Cerrar sesión

En cualquier pantalla, en la esquina superior derecha verás tu nombre. Haz clic → **"Cerrar sesión"**.

---

## Home del Trabajador

El Home del Trabajador es tu panel principal para hacer limpieza diaria.

### Pantalla Principal

Al entrar, ves:

- **Encabezado**: tu nombre, hora y estado (Ej. "En turno" o "Fuera de turno")
- **Barra de progreso**: muestra cuántas habitaciones completaste hoy vs cuántas hay en tu cola
- **Tu cola de habitaciones**: lista de habitaciones que te asignaron hoy, ordenadas por orden de limpieza

Cada habitación en la cola muestra:
- **Número de habitación** (Ej. "Hab 201")
- **Tipo** (individual, doble, suite)
- **Estado actual**: 
  - 🔴 Rojo = Sucia (pendiente de limpiar)
  - 🟡 Amarillo = En progreso (ya empezaste)
  - 🟢 Verde = Completada (terminada, esperando auditoría)

### Iniciar Limpieza

1. Toca la habitación que vas a limpiar
2. Se abre la pantalla de **checklist**
3. Verás la lista de cosas que debes revisar/hacer:
   - Limpiar baño
   - Cambiar sábanas
   - Barrer piso
   - Pasar trapo
   - Verificar toallas limpias
   - etc.

   La tarea de sábanas (con la etiqueta «Sábanas») aparece **solo cuando a esa habitación le toca cambio
   de sábanas**: cuando el huésped se va hoy, cuando se va uno y llega otro, o cada 4 noches si el huésped
   sigue. Esas habitaciones muestran «Sábanas hoy» en su tarjeta y «Cambio de sábanas» en tu Inicio. Si no
   aparece, ese día no se cambian.

4. **A medida que terminas cada tarea**, toca el checkbox para marcar como hecho
5. **La app guarda cada marca automáticamente** (aunque se cierre la app, los cambios se guardan)

### Completar Habitación

Una vez que hayas marcado **todas las tareas** del checklist:

1. El botón **"Habitación terminada"** se desbloquea (se pone verde)
2. Haz clic en él
3. La app registra automáticamente la **hora de termino**
4. La habitación se envía a **auditoría** (la supervisora o recepcionista la verá para inspeccionar)

### Ver Detalles de una Habitación

Si toques una habitación que ya completaste, verás:
- El checklist completo (ya marcado)
- Hora en que terminaste
- Estado actual (ej. "Aprobada" o "En auditoría")

### Panel Lateral (Móvil)

En móviles, hay un **menú hamburguesa** (≡) en la esquina superior izquierda. Desde ahí puedes:
- Ver tus notificaciones
- Acceder a Copilot IA (preguntas)
- Cambiar tema día/noche
- Cambiar contraseña
- Cerrar sesión

---

## Home de la Supervisora

La Supervisora es responsable de asignar habitaciones, auditar calidad y ver alertas de desempeño del equipo.

### Pantalla Principal

Al entrar, ves:

- **Resumen del día**: 
  - Habitaciones limpias ✓
  - Habitaciones en progreso 🟡
  - Habitaciones sin asignar 🔴
  - Habitaciones rechazadas por auditoría ⛔

- **Alertas** (en la esquina superior derecha, icono 🔔):
  - Trabajador en riesgo de no terminar su turno
  - Habitación rechazada (necesita reasignación)
  - Sincronización con Cloudbeds fallida
  - etc.

- **Trabajadores del turno**: lista de trabajadores activos hoy con su progreso

### Asignar Habitaciones

**Opción 1: Manual (una por una)**

1. Ve a la sección **"Asignaciones"** (tab en el fondo o menú lateral)
2. Verás habitaciones sin asignar de color rojo
3. Toca una habitación → se abre un formulario
4. Selecciona el **trabajador** de la lista
5. Haz clic en **"Asignar"**
6. La habitación desaparece de la lista sin asignar y aparece en la cola del trabajador

**Opción 2: Automática (round-robin)**

1. En la pantalla de **Asignaciones**, hay un botón **"Auto-asignar"**
2. Selecciona el hotel (1 Sur, Inn, o Ambos)
3. Haz clic → la app reparte automáticamente todas las habitaciones pendientes entre los trabajadores activos

### Reasignar Habitaciones Rechazadas

Si una habitación fue **rechazada por auditoría** (ej. limpieza incompleta):

1. Aparecerá con icono ⛔ rojo en la lista
2. Toca la habitación → verás un botón **"Reasignar"**
3. Selecciona un trabajador diferente (puede ser el mismo, pero se recomienda otro)
4. La habitación vuelve a estado "Sucia" y se añade a la cola del trabajador

### Auditar Habitaciones

Una vez que un trabajador marca una habitación como "Terminada", tú la ve en la sección **"Auditoría"**:

1. Ve a **Auditoría** (tab en el fondo)
2. Verás habitaciones esperando tu inspección
3. Toca una habitación → se abre en modo inspección (puedes ver el checklist, fotos si las hay, etc.)
4. Inspecciona físicamente la habitación en el hotel
5. En la app, elige:
   - ✅ **Aprobada**: todo está bien, la habitación se marca como limpia en Cloudbeds
   - ✅ **Aprobada con observación**: todo está bien pero dejas una nota (ej. "cortinas ajustes menores"). La habitación se aprueba pero queda constancia de la observación.
   - ❌ **Rechazada**: hay que relimpiar. Aparecerá en tu lista de reasignaciones.
   - 🚪 **No se pudo inspeccionar**: no puedes entrar (por ejemplo, ya hay un huésped). Eliges el motivo de la lista y la habitación **sale de la lista de Inspección**, para que nadie más vaya a tocar la puerta. Queda igual que las que aprueba el sistema al cierre del día (limpia en Cloudbeds). En Reportes aparece como **«Sin inspección»**.

6. Opcionalmente agrega un comentario (ej. "Espejo con manchas")
7. Haz clic en tu opción

**Importante**: Una vez auditada, **NO se puede cambiar el veredicto**. El sistema lo protege para mantener un historial limpio.

### Ver Alertas

En la esquina superior derecha, el icono 🔔 muestra:

- **Alertas rojas (P1)**: trabajador en riesgo de no terminar, habitación rechazada, sincronización fallida
- **Alertas naranjas (P2)**: trabajador disponible, ticket nuevo de mantenimiento
- Toca para ver detalles y acciones recomendadas

### Reportes Mensuales

En **"Reportes"**, pestaña **"Mensual"** (desde la v7.2 Reportes se ordena en cuatro pestañas):

1. Elige el **mes** y el **hotel** arriba: valen para los dos resúmenes.
2. **Resumen mensual por trabajador**: cuántas habitaciones limpió cada trabajador en el mes, sus días, sus horas, el bono de aseo de RRHH y sus créditos. Desde noviembre de 2026 el bono se mide por hora.
3. **Resumen mensual de inspecciones**: cuántas inspecciones hizo cada supervisora, desglosadas por veredicto (aprobadas, con observación, rechazadas), y su calidad según Recepción. La columna **«Sin inspección»** muestra cuántas marcó como «No se pudo inspeccionar» (no suman en el total).
4. **Inspección pre-entrega del mes**: el total de inspecciones que hizo Recepción en el mes y, debajo, cuántas hizo cada recepcionista.
5. Para bajarlo, usa **"Exportar Excel"** arriba a la derecha → «Resumen mensual» (un Excel con las hojas Trabajadores, Supervisores y Recepción).

---

## Home de Recepción

Recepción ve el estado de las habitaciones y puede levantar tickets de mantenimiento.

### Pantalla Principal

Al entrar, ves:

- **Estado de los hoteles**:
  - Habitaciones limpias ✅
  - Habitaciones en limpieza 🟡
  - Habitaciones sucias 🔴
  - Habitaciones con problemas ⛔

- **Listado completo de habitaciones** con filtros (por estado, hotel, tipo)

### Ver Detalles de una Habitación

Toca cualquier habitación para ver:
- Estado actual (sucia, en progreso, completada, aprobada, etc.)
- Quién la está limpiando (si aplica)
- Último checklist realizado
- Historial de auditoría (quién la auditó, cuándo, veredicto)

### Levantar un Ticket de Mantenimiento

Si detectas un problema en una pieza, un área común u otro lugar del hotel (ej. lámpara rota, fuga de agua). Esto vale para **todos los perfiles**, no solo para Recepción (desde la v7.29):

1. Abre **"Reportar un problema"** desde:
   - la ficha de una pieza o de un área común: el hotel y la pieza (o el área) **ya vienen puestos** y partes directo en «¿Dónde?»;
   - el Inicio del trabajador: viene puesta tu pieza en curso o, si no tienes ninguna, la próxima pendiente;
   - **Tickets → "Reportar problema"** (o el botón del menú de abajo en el celular): partes desde el hotel.
2. Responde las preguntas, una a la vez (v7.29):
   - **¿En qué hotel?**
   - **¿En qué lugar?**: «Pieza», «Áreas comunes», «Recepción», «Otro lugar», etc. (cada hotel tiene su propia lista).
   - **¿Qué pieza?** o **¿Qué área?** (solo si el lugar lo pide): escribe el número o parte del nombre y elige entre las sugerencias (ej. «41» → 410, «pas» → pasillos).
   - **¿Dónde?**: la cosa concreta (ej. «Inodoro», «Ducha», «Luz o enchufe»). Si la lista tiene más de 8 opciones, arriba aparece un buscador.
   - **¿Qué pasó? (opcional)**: tócalo para marcarlo y otra vez para quitarlo.
   - Arriba van las **migas** (ej. «Atan INN › Pieza 410 › Inodoro»): toca una para volver a ese paso y cambiar lo elegido.
3. En el último paso puedes sumar:
   - **Comentario** (opcional, hasta 500 caracteres): el detalle para que mantención llegue con lo necesario (ej. «gotea la llave del lavamanos»)
   - **Fotos** (opcional, hasta 3)
   - **Prioridad**: solo si tu perfil puede elegirla (Baja, Normal, Alta, Urgente)
   - **Asignar a** (opcional): solo si tu perfil gestiona tickets
4. Toca **"Crear ticket"**. Verás «¡Reporte enviado!» con el título del ticket, que la app arma sola en el mismo orden: hotel · lugar · dónde · qué pasó (ej. «Atan INN · Pieza 410 · Inodoro · Fuga de agua»).
5. Las supervisoras ven la alerta de ticket nuevo y, si nadie quedó a cargo, mantención recibe un aviso; quien gestiona tickets lo asigna.

Si la señal se corta, toca **"Reintentar"**: el reporte no se duplica. Si la lista cambió mientras elegías, la app te pide elegir de nuevo dónde fue y conserva tu comentario y tus fotos. Si ves «La app se actualizó. Recarga la página para reportar.», recarga la página y vuelve a reportar.

### Auditar Habitaciones

**Si tienes permisos de auditoría** (igual que la Supervisora):

- Ve a **Auditoría**
- Inspecciona y aprueba/rechaza habitaciones completadas
- (Ver sección de Supervisora → "Auditar Habitaciones" para más detalles)

### Inspección pre-entrega (antes de entregar la pieza al huésped)

Desde la v7, la pantalla principal de Recepción es **Habitaciones** (ya no hay «Inicio»). Lo ideal es revisar cada pieza antes de entregarla, pero no es obligatorio.

1. En **Habitaciones**, busca la pieza (buscador por número o filtros de hotel y estado).
2. Toca el botón **«Inspección pre-entrega»** al pie de su tarjeta.
3. Responde: ¿la habitación está en condiciones para entregarse a un cliente?
   - **SÍ**: el botón queda verde, «Aprobada» con la hora.
   - **NO**: se abre el checklist. Elige el motivo, agrega observaciones si quieres y toca **Tomar foto** si sirve como prueba. Toca **Avisar NO**. El botón queda rojo, «No aprobada» con el motivo.
4. Las supervisoras reciben el aviso al toque. Según cómo lo configuró supervisión, la pieza queda igual (solo aviso) o vuelve a limpieza si estaba aprobada.

El botón muestra el resultado hasta que **la pieza cambia de estado** (se ensucia, empiezan a limpiarla o la vuelven a aprobar): ahí vuelve a decir «Inspección pre-entrega» para revisarla de nuevo. Si el resultado es de otro día, el botón muestra la fecha.

Si la señal está mala y no sabes si llegó, vuelve a tocar el mismo botón: nunca se duplica. La chapa de la tarjeta (Día, Noche o Día/Noche; antes el botón «N») sigue sirviendo para marcar nocheros: ver [nocheros.md](nocheros.md).

**Supervisora / Admin:** en **Ajustes → Inspección pre-entrega** se elige qué hace un NO (solo avisar, o además devolver la pieza a limpieza) y se editan los motivos (crear, renombrar, activar o desactivar). En Habitaciones ven el resultado en cada tarjeta (hasta que la pieza cambia de estado); la última revisión de cada pieza aparece en su detalle, y **Reportes → Inspección pre-entrega (Recepción)** muestra los SÍ y NO del período, los NO por motivo y el historial con fotos.

**Re-limpiar una pieza que Recepción no aprobó (Supervisora):**

1. En **Habitaciones**, la tarjeta de una pieza aprobada que recibió un NO se ve a color completo, con la franja roja **«No aprobada · motivo · Re-limpiar»**. También está el botón en la tarjeta roja del detalle de la pieza, que es donde lleva el aviso.
2. Toca la franja: se abre la ventana con el motivo y las trabajadoras con turno hoy en ese hotel, con cuántas piezas les quedan.
3. Elige a quién. **«Que sea la siguiente de su cola»** viene marcado: la pieza queda primera (si está limpiando otra, termina esa primero).
4. Toca **Re-limpiar**. La pieza pasa a sucia (y se le avisa a Cloudbeds), a la trabajadora le llega el aviso con el motivo y la franja dice **«Re-limpieza: nombre»** hasta que empiezan a limpiarla.

Si el interruptor está en «Avisar y devolver la pieza a limpieza», la pieza vuelve sola a la cola de quien la limpió hoy (y a ella le llega el aviso); con **Re-limpiar** puedes dársela a otra persona.

La re-limpieza **no suma en los KPIs** de quien la haga y no le resta a quien la limpió primero. El NO cuenta para la supervisora que había aprobado la pieza: en **Reportes**, la columna **«Recepción»** de «Supervisora · Inspección» y del «Resumen mensual de inspecciones» (y del Excel) muestra, de las piezas que aprobó cada una, cuántas aprobó Recepción (en verde) y cuántas no (en rojo). Al lado, la columna **«Calidad»** lo resume en un porcentaje: (aprobadas − no aprobadas) ÷ las que Recepción revisó. Cada NO pesa el doble (18 SÍ y 2 NO = 80 %) y nunca baja de 0 %. Solo cuentan las revisiones hechas mientras la pieza seguía aprobada: un NO a una pieza que ya se ensució no le baja la calidad a nadie.

En la misma sección de Reportes, la tabla **«Por recepcionista»** muestra cuántas inspecciones hizo cada una, con sus SÍ y NO (también en la pestaña «Recepción» del Excel mensual). Cuenta **una por limpieza**: revisar otra vez la misma habitación sin que se haya vuelto a limpiar no suma; después de una re-limpieza, sí.

---

## Home del Admin

El Admin es el gerente de la aplicación. Configura todo, crea usuarios y ve reportes.

### Pantalla Principal

Dashboard con:
- Total de usuarios activos
- Total de habitaciones en los hoteles
- Habitaciones completadas hoy
- Alertas técnicas (ej. sincronización con Cloudbeds)

### Gestión de Usuarios

En **Ajustes** → **Usuarios**:

1. **Ver lista**: todos los usuarios, filtrado por rol (Trabajador, Supervisora, Recepción, Admin)

2. **Crear usuario**:
   - Llena el formulario: nombre, RUT, email (opcional), rol
   - La app genera una **contraseña temporal** automáticamente
   - El usuario debe cambiarla en su primer login
   - Haz clic en **"Crear"**

3. **Editar usuario**:
   - Toca un usuario
   - Cambia su nombre, rol, estado (activo/inactivo)
   - Haz clic en **"Guardar"**

4. **Resetear contraseña**:
   - Toca un usuario
   - Botón **"Resetear contraseña"**
   - La app genera una nueva contraseña temporal
   - El usuario la cambiará en su próximo login

5. **Desactivar usuario**:
   - Toca un usuario
   - Marca como **"Inactivo"**
   - El usuario no puede entrar a la app

### Matriz RBAC (Roles y Permisos)

En **Ajustes** → **Roles y Permisos**:

Verás una tabla con todos los roles (filas) y permisos (columnas). Puedes:

- ✅ Marcar un permiso para asignarlo a un rol
- ❌ Desmarcar para quitarlo

Ejemplos de permisos:
- `auditoria.aprobar`: puede auditar habitaciones
- `habitaciones.asignar_manual`: puede asignar habitaciones
- `reportes.ver`: puede ver reportes
- `alertas.recibir_predictivas`: recibe alertas de riesgo
- `usuarios.crear`: puede crear nuevos usuarios

**Por defecto** cada rol tiene permisos base. Puedes ajustarlos según necesites.

### Configuración de Turnos

En **Ajustes** → **Turnos**:

1. Define los horarios de turno (ej. "Mañana: 08:00-16:00", "Tarde: 14:00-22:00")
2. Asigna trabajadores a turnos (ej. "Juan: Mañana los lunes a viernes")
3. Guarda cambios

### Configuración de Checklists

En **Ajustes** → **Checklists templates**:

1. Define qué items debe verificar cada tipo de habitación
2. Puedes tener templates diferentes para habitaciones simples, dobles, suites
3. Los trabajadores verán estos items en su pantalla de limpieza

### Configuración Cloudbeds

En **Ajustes** → **Cloudbeds**:

1. **Credenciales**: guarda las API keys de ambos hoteles (1 Sur e Inn)
2. **Schedule de sincronización**: a qué hora se sincroniza automáticamente (ej. 09:00 y 21:00)
3. **Sincronizar ahora**: botón para forzar una sincronización manual

**¿Qué hace?** La app sincroniza el estado de habitaciones (sucia/limpia) con Cloudbeds, tu sistema de gestión hotelera.

### Configuración de Alertas

En **Ajustes** → **Alertas**:

1. **Margen de seguridad**: cuántos minutos de anticipación el sistema debe avisar si un trabajador va a no terminar (default 15 min)
2. **Umbrales de historiales**: cuántas limpiezas previas necesita un trabajador para calcular su promedio

### Logs y Auditoría

En **Ajustes** → **Logs**:

1. Ver todos los eventos del sistema (INFOs, WARNINGs, ERRORs)
2. Filtrar por:
   - Nivel (Info, Advertencia, Error)
   - Módulo (auth, habitaciones, auditoría, etc.)
   - Fecha
3. Útil para debugging o investigar incidentes

### Reportes

En **Reportes** hay cuatro pestañas (v7.2). La elegida se mantiene si recargas la página:

1. **Trabajadores**: KPIs del equipo (rechazo, eficiencia, créditos…), detalle por trabajadora y ficha de KPIs. Filtra por período, hotel y trabajadora.
2. **Supervisoras**: «Supervisora · Inspección» (cobertura, rechazo, por turno y por inspectora, con su calidad según Recepción) e «Inspecciones pendientes al corte» de un día.
3. **Recepción**: la inspección pre-entrega (SÍ / NO, por recepcionista, NO por motivo e historial).
4. **Mensual**: resumen mensual por trabajador (con el corte del bono: «Corte hab./hora» desde noviembre de 2026, «Corte hab./día» en los meses anteriores), resumen mensual de inspecciones e inspección pre-entrega del mes (total y por recepcionista), con un solo selector de mes. Desde la v7.17, el Admin tiene ahí el botón **«Horas extras»**: una cuadrícula del año donde carga el total de horas extras de cada persona de Aseo, mes a mes, hasta el 6 del mes siguiente ([horas-extras.md](horas-extras.md)).

Para descargar, el botón **"Exportar Excel"** de arriba abre una ventana con las tres descargas: resumen mensual (Excel), KPIs del período (CSV) e inspecciones pendientes de un día (CSV).

Desde la v7.28, **Reportes** se abre en el menú en dos: **RRHH** (las cuatro pestañas de arriba) y **Operaciones**. En **Reportes → Operaciones** el período («Hoy», «Últimos 7 días», «Últimos 30 días», «Mes calendario» o «Personalizado») y el hotel de arriba valen para todas sus pestañas, y cada pestaña se ve solo con su permiso:

- **Toallas** (`reportes.ver`): lo que entrega Recepción contra lo que recupera Aseo.
- **Tickets** (v7.29, `reportes.ver_tickets`): los problemas reportados en el período. Arriba se filtra por **Lugar › Dónde › Qué pasó** (en cascada). Muestra:
  - el **resumen**: tickets creados, con cierre (resueltos o cerrados), pendientes y pendientes sin responsable hoy;
  - **Por hotel**, con las horas promedio de cierre y a la 1.ª respuesta;
  - **Por lugar**: toca un lugar para ver dónde fue y qué pasó;
  - **Hotel × lugar**, **Por día** y el **Comparativo** con el período anterior, que marca «▲ Alza» cuando un lugar sube harto (el porcentaje y la muestra mínima se ajustan en Ajustes → Alertas);
  - **Por pieza o área**, con la columna «Últimos 30 días» y la marca «Reincidente»;
  - **Por persona** (solo con `reportes.ver_tickets_personas`): quién reporta, quién marcó resuelto y los pendientes por responsable.

  **"Exportar Excel"** baja la pestaña abierta con los mismos filtros; la hoja «Datos» trae una fila por ticket, sin nombres de personas. La habitación de prueba (PRUEBA) nunca cuenta en estos reportes. Quien tiene `reportes.recibir_tickets_correo` recibe además un **resumen por correo**: el semanal los lunes y el mensual el día 1, desde las 08:00.

---

## Preguntas Frecuentes

### **P: ¿Qué pasa si se va la internet mientras limpio?**

**R:** No hay problema. La app guarda tus cambios en el teléfono (cache local). Cuando vuelve la internet, se sincroniza automáticamente. Incluso si cierras la app, cuando la abras de nuevo verás tu progreso.

### **P: ¿Puedo cambiar el orden de mis habitaciones?**

**R:** Sí. En tu cola, puedes **arrastrar y soltar** cada habitación para reordenarla. El sistema guarda tu orden.

### **P: ¿Qué significa "Aprobada con observación"?**

**R:** La habitación está limpia, pero el auditor dejó una nota (ej. "espejo con manchita menor"). Aparece como aprobada en Cloudbeds, pero tú ves la observación para mejorar próximas veces.

### **P: ¿Si rechazan mi habitación, pierdo dinero?**

**R:** Depende de tu contrato. El sistema solo registra el rechazo. Tu supervisor o jefe dirá cómo se maneja (si hay descuento, bonificación por re-limpieza, etc.).

### **P: ¿Puedo ver mis históricos de limpiezas pasadas?**

**R:** (Según rol)
- **Trabajador**: solo ves el día actual
- **Supervisora/Recepción**: ves los reportes de meses anteriores en Reportes
- **Admin**: acceso total a todo historial

### **P: ¿Qué hago si olvido mi contraseña?**

**R:** En la pantalla de inicio de sesión toca **"¿Olvidaste tu contraseña? Recupérala aquí"**, escribe tu RUT y, si tienes un correo registrado, te llegará una contraseña temporal nueva en unos minutos. (Si no tienes correo registrado, pídele a tu Admin que te la resetee desde la app.)

### **P: ¿La app me da tips de limpieza?**

**R:** Sí. Hay un icono de **Copilot** (✨ chispa) en la pantalla. Puedes hacer preguntas:
- "¿Cómo limpiar manchas de café?"
- "¿Qué hacer si no tengo producto de limpieza?"
- "¿Cuánto tiempo debe tomar una habitación doble?"

El Copilot te dará respuestas personalizadas.

### **P: ¿Puedo usar la app en computadora?**

**R:** Sí, es **mobile-first** (optimizada para teléfono), pero también funciona en desktop/tablet. Solo abre la URL en tu navegador.

### **P: ¿Cómo cambio mi contraseña?**

**R:** En cualquier pantalla, toca tu nombre (esquina superior derecha) → **Cambiar contraseña** → ingresa la vieja y la nueva → Guardar.

### **P: ¿Qué es la "Sincronización con Cloudbeds"?**

**R:** Cloudbeds es el sistema que usan los hoteles para reservaciones y estado de habitaciones. Cuando completamos una habitación, la app le avisa a Cloudbeds "esta habitación está limpia" para que los recepcionistas sepan que ya puede alojarse un nuevo huésped.

### **P: ¿Por qué el botón "Habitación terminada" está gris?**

**R:** Porque aún hay items del checklist sin marcar. Marca todos los items antes de terminar la habitación.

### **P: ¿Recibo notificaciones?**

**R:** Sí, si habilitas notificaciones en tu teléfono:
- **Trabajador**: cuando te asignan una nueva habitación
- **Supervisora**: cuando hay una alerta (trabajador en riesgo, rechazo, etc.)
- **Recepción**: cuando hay un ticket nuevo
- **Admin**: notificaciones técnicas

### **P: ¿Cómo activo el tema oscuro?**

**R:** Toca tu nombre (esquina superior derecha) → **Tema** → elige "Oscuro" o "Automático" (sigue tu teléfono).

---

## Contacto y Soporte

Si tienes problemas o preguntas no cubiertas aquí:

1. **Admin del sistema**: habla con tu administrador local
2. **Tickets de soporte**: usa el botón "Reportar un problema" en la app (todos los perfiles pueden reportar)

---

**Última actualización**: Abril 2026  
**Versión de la app**: 1.0  
**Desarrollador**: Claude Code + Atankalama Corp
