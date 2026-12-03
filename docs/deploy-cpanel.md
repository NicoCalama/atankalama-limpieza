# Deploy en cPanel — atankalama.com/limpieza

> Runbook del deploy real (Fase 3 de `docs/migracion-mariadb-cpanel.md`), imitando
> el patrón probado de Maisterchef en la misma cuenta. **El hosting NO tiene SSH,
> consola ni composer**: todo va por FileZilla + File Manager + phpMyAdmin + cron.
> Última actualización: 2026-07-07 (deploy real ejecutado).

> **Datos reales de este hosting (verificados en el deploy del 2026-07-07):**
> - La carpeta home es **`/home4/cat6852`** (con `4`, NO `/home/cat6852`). Las rutas
>   `/home/cat6852/...` que aparecen abajo equivalen a `/home4/cat6852/...`.
> - El binario PHP CLI para los crons es **`/opt/alt/php84/usr/bin/php`** (hosting
>   **CloudLinux + LiteSpeed**, PHP 8.4.14; `PHP_BINARY` del web es `/usr/local/bin/lsphp`).
> - Los 4 wrappers de `deployment/cron/*.sh` **ya usan `$HOME`** para sus rutas (APP, logs,
>   backups), así que no dependen de `/home` vs `/home4`, y `PHP_BIN` ya trae la ruta real.

## Arquitectura

| Pieza | Valor |
|---|---|
| URL pública | `https://atankalama.com/limpieza` (subpath, como `/maisterchef`) |
| Docroot | `/home/cat6852/public_html/limpieza/` — stub `index.php` + `.htaccess` + estáticos |
| Código | `/home/cat6852/public_html/limpieza/app_core/` — TODO el código, denegado por web (`Require all denied`) |
| `.env` real | `app_core/.env` (chmod 600) — plantilla en `app_core/.env.production.example` |
| BD | `cat6852_australia` (COMPARTIDA con Maisterchef), tablas con prefijo `limpieza_` |
| Usuario MySQL | el de Maisterchef (ALL PRIVILEGES sobre la BD) |
| PHP | 8.4 → **8.5** (el hosting cambia antes del 30/10/2026; desde la v7.12 el código corre en las dos) |
| Subpath en el código | `BASE_PATH=/limpieza` en `.env` — router, links, API, PWA y cookie lo respetan |
| Crons | wrappers `.sh` en `/home/cat6852/cron/` (fuera del webroot) |
| Backups | `mysqldump` acotado a `limpieza_*` → `/home/cat6852/backups/limpieza/` |

## 0. Prerrequisitos

- Acceso cPanel (`cat6852`), FTP (`ftp.atankalama.com`, FileZilla) y phpMyAdmin.
- Credenciales MySQL de Maisterchef (van al `.env`), API keys Cloudbeds, credenciales SMTP del hosting.
- MultiPHP: el dominio en **ea-php84**. Verificar extensiones con el probe (paso 6):
  `pdo_mysql`, `curl`, `mbstring`, `openssl`, `json` deben decir OK.

## 1. Build del ZIP (local, Windows)

```powershell
php scripts/build-cpanel-zip.php     # o: composer build-cpanel
```

Produce `build/limpieza-cpanel.zip` (~1.5 MB) con la estructura `limpieza/{index.php,
.htaccess, assets, sw.js, offline.html, uploads, app_core/...}` y **vendor de
producción fresco** (`--no-dev --prefer-dist`). El script audita el artefacto:
sin `.env`, sin `*.db`, sin `tests/`, sin `.git`, separadores `/`. Si la auditoría
falla, el build sale con error y NO hay ZIP.

> **El ZIP se genera con .NET `System.IO.Compression` vía PowerShell**
> (`scripts/zip-stage.ps1`, listado de auditoría con `zip-list.ps1`), forzando
> separadores `/`. NO con `tar.exe` ni `Compress-Archive` (lección real
> 18/07/2026): el `bsdtar` de Windows NO escribe formato zip real — con `-a`
> cae a tar/pax disfrazado de `.zip` y el `unzip` de cPanel lo rechaza con
> *"End-of-central-directory signature not found"*; `Compress-Archive` (PS 5.1)
> mete separadores `\` que rompen la extracción en Linux. El build valida la
> firma `PK\x03\x04` del artefacto antes de darlo por bueno.

## 2. Ensayo local (recomendado antes de cada deploy)

Sirve el ZIP extraído igual que el hosting (Apache + PHP 8.4 + subpath) contra
el MariaDB local:

```powershell
$dest = 'build\ensayo-docroot'
Remove-Item -Recurse -Force $dest -ErrorAction SilentlyContinue
New-Item -ItemType Directory -Force $dest | Out-Null
tar.exe -xf build\limpieza-cpanel.zip -C $dest
# crear build\ensayo-docroot\limpieza\app_core\.env  (BASE_PATH=/limpieza,
# DB_HOST=db, DB_USERNAME=limpieza_app, DB_PASSWORD=limpieza_local_test,
# DB_PREFIX=limpieza_, CLOUDBEDS_DRY_RUN=true)
docker compose -f docker-compose.yml -f docker-compose.ensayo.yml up -d --build db ensayo
docker compose exec ensayo php /var/www/html/limpieza/app_core/scripts/init-db.php
docker compose exec ensayo php /var/www/html/limpieza/app_core/scripts/seed.php
# app en http://localhost:8091/limpieza/
```

Smokes mínimos: `/limpieza/login` 200, `/limpieza/manifest` 200 con
`start_url:/limpieza/home`, `/limpieza/api/health` 200,
`/limpieza/app_core/.env` **403**, login admin funciona.

## 3. Carga inicial de la BD (una sola vez)

La BD de prod nace **completa desde un dump generado en local** (sin ejecutar
nada en el server). El schema MariaDB ya incorpora todas las migraciones (no hay
que correr `migrate-add-*.php` en una instalación fresca).

```powershell
# En el ensayo local (paso 2) ya corriste init-db + seed. Suma el inventario real:
docker compose -f docker-compose.yml -f docker-compose.ensayo.yml exec ensayo php /var/www/html/limpieza/app_core/scripts/import-inventario-cloudbeds.php --dry-run
docker compose -f docker-compose.yml -f docker-compose.ensayo.yml exec ensayo php /var/www/html/limpieza/app_core/scripts/import-inventario-cloudbeds.php

# Dump SOLO de las tablas limpieza_* (la BD es compartida). En dos pasos y con
# --result-file DENTRO del contenedor: un redirect `>` de PowerShell 5.1
# escribiría UTF-16 con BOM y corrompería el .sql.
$tablas = docker compose -f docker-compose.yml -f docker-compose.ensayo.yml exec -T db mysql -ulimpieza_app -plimpieza_local_test -N -B -e "SHOW TABLES LIKE 'limpieza\_%'" cat6852_australia
docker compose -f docker-compose.yml -f docker-compose.ensayo.yml exec -T db sh -c "mysqldump -ulimpieza_app -plimpieza_local_test --single-transaction --quick --no-tablespaces --default-character-set=utf8mb4 --result-file=/tmp/limpieza-inicial.sql cat6852_australia $($tablas -join ' ')"
docker compose -f docker-compose.yml -f docker-compose.ensayo.yml cp db:/tmp/limpieza-inicial.sql build/limpieza-inicial.sql
```

Sanity del dump antes de subirlo (los cuatro deben dar lo esperado):

```powershell
$dump = Get-Content build\limpieza-inicial.sql
($dump | Select-String 'CREATE TABLE').Count            # 32
($dump | Select-String '^(CREATE DATABASE|USE )').Count  # 0
($dump | Select-String 'CREATE TABLE `(?!limpieza_)').Count  # 0
($dump | Select-String 'INSERT INTO .limpieza_habitaciones').Count  # 1
```

Importar en prod: phpMyAdmin → seleccionar **cat6852_australia** → Importar →
`limpieza-inicial.sql`. El dump NO trae `CREATE DATABASE`/`USE` y solo toca
tablas `limpieza_*`. **Verificar después que las `maisterchef_*` siguen intactas**
(conteo de tablas antes/después).

> Backup previo obligatorio: antes de importar, exportar las tablas
> `maisterchef_*` (o la BD completa) desde phpMyAdmin, como red de seguridad.

## 4. Subir el código

1. FileZilla → subir `build/limpieza-cpanel.zip` a `/home/cat6852/public_html/`.
2. File Manager → click derecho al zip → **Extract** (crea `public_html/limpieza/`).
3. Borrar el zip del server.
4. Permisos: `app_core/storage/logs/` escribible (755 suele bastar — mismo
   usuario web y cron en este hosting; no existe el problema de ownership del
   viejo deploy Docker).

## 5. Configurar el `.env`

1. File Manager → `public_html/limpieza/app_core/` → copiar
   `.env.production.example` → `.env` y completar:
   - `SESSION_SECRET` (generar local: `openssl rand -hex 32`)
   - `DB_USERNAME` / `DB_PASSWORD` (los de Maisterchef)
   - `CLOUDBEDS_API_KEY_*` / `CLOUDBEDS_PROPERTY_ID_*`
   - `SMTP_*` (cuenta de correo del hosting) y `VAPID_*` (generar local:
     `php scripts/generate-vapid-keys.php`)
   - Primer arranque prudente: `CLOUDBEDS_DRY_RUN=true` (las escrituras a
     Cloudbeds se simulan; pasar a `false` tras validar el paso 8).
2. `chmod 600 .env` (File Manager → Permissions → 600).

> **Gotcha crítico:** si el `.env` falta o quedó en otra ruta, la app NO falla:
> cae en silencio a SQLite y crea `app_core/database/atankalama.db`. El paso 7
> verifica que eso no haya pasado.

## 6. Descubrir el binario PHP CLI (para los crons)

El `php` del cron de cPanel es CGI (se traga los argumentos) y la ruta
`/opt/cpanel/ea-php84/...` no existe en este hosting. Descubrir la real:

1. Renombrar `deployment/cpanel/whichphp.php` con token aleatorio
   (`whichphp-K7X2M9.php`), subirlo a `public_html/limpieza/`.
2. Abrir `https://atankalama.com/limpieza/whichphp-K7X2M9.php` → anotar
   `PHP_BINDIR` y verificar las extensiones OK.
3. **Borrar el archivo** inmediatamente.
4. El binario CLI es `<PHP_BINDIR>/php` (probarlo en un cron de prueba si hay dudas).
   **En este hosting (verificado 2026-07-07):** `PHP_BINDIR=/opt/alt/php84/usr/bin` →
   binario CLI **`/opt/alt/php84/usr/bin/php`** (ya puesto como `PHP_BIN` en los `.sh`).

## 7. Smokes post-deploy (obligatorios)

> Hacerlos INMEDIATAMENTE después del paso 4/5: desde que el código queda
> publicado, el admin existe con la contraseña temporal que imprimió `seed.php`
> (al azar desde v6.5; antes era una fija). El login del smoke fuerza el cambio y
> cierra esa ventana — no dejarla abierta horas.

| Check | Esperado |
|---|---|
| `https://atankalama.com/limpieza/api/health` | 200 `{"ok":true,...}` — **incluye `checks.esquema`: si da 503 con «Faltan migraciones», el SQL del release no se corrió (ver §7.1)** |
| `https://atankalama.com/limpieza/login` | 200, página de login con estilos |
| `https://atankalama.com/limpieza/manifest` | 200, `start_url":"/limpieza/home` |
| `https://atankalama.com/limpieza/app_core/.env` | **403** (si da 200, PARAR: revisar `.htaccess` de app_core) |
| `https://atankalama.com/limpieza/app_core/src/Core/Config.php` | **403** |
| `https://atankalama.com/limpieza/app_core/CHANGELOG.md` | **403** (un archivo estático: si se ve el texto, app_core está expuesto — ver §11.6) |
| `https://atankalama.com/limpieza/app_core/public/assets/js/app.js` | **403** desde la v6.16 (antes daba 200: `app_core/public/` tenía el `.htaccess` de desarrollo, que anulaba el bloqueo — ver §11.9) |
| Login `11111111-1` / contraseña temporal del seed | fuerza cambio de contraseña → home admin |
| Cookie del navegador | `limpieza_session` con path `/limpieza` |
| File Manager: `app_core/database/` | SIN `atankalama.db` (si existe → el `.env` no se está leyendo) |
| DevTools → Application | Service worker activo con scope `/limpieza/`; prompt "Instalar app" disponible |

### 7.1 Verificación de esquema (¿corrió el SQL del release?)

**Por qué existe este paso.** El 22/09/2026 se descubrió que el SQL del §11.5 (v6.4) nunca se
había corrido en producción. El código subió igual dentro del delta de la v6.5 y
`POST /api/auditoria/{id}/iniciar` tiró **500 en cada apertura de inspección durante días**,
sin que nadie lo notara: el frontend llama ese endpoint con un `.catch()` vacío. El KPI «tiempo
por inspección» quedó con un hueco irrecuperable. El runbook pedía correr el SQL antes del
código, pero **nada verificaba que se hubiera hecho**.

Ahora sí. `EsquemaService` compara la base viva contra las dos fuentes de verdad que ya
existen —`docs/database-schema*.sql` y `database/seeds/permisos.php`—, así que **cubre
automáticamente cualquier release futuro**, sin que haya que anotar nada en ninguna lista.

Se ve en tres lados:

1. **`/api/health`** → pasa a **503** si falta algo. Es el smoke de la tabla de arriba, así que
   un SQL olvidado se cae **el día del deploy**. Por ser público solo dice *cuántos* elementos
   faltan, nunca cuáles.
2. **Inicio → Salud del sistema** (permiso `sistema.ver_salud`) → tarjeta «Esquema de base de
   datos» con el detalle: qué tablas, columnas y permisos faltan, y qué valores rechaza algún
   CHECK.
3. **Por consola**, cuando querés el detalle sin entrar a la app:

```bash
/opt/alt/php84/usr/bin/php /home4/cat6852/public_html/limpieza/app_core/scripts/verificar-esquema.php
```

Sale con código 1 si falta algo, así que también sirve como cron. **Solo lee, nunca modifica.**

Si reporta faltantes: corré el SQL del release (§11 de este documento) o el
`scripts/migrate-*.php` que corresponda, y volvé a verificar. **El SQL va ANTES del código**,
salvo que la sección del release diga otra cosa (la v6.16, §11.9, es la excepción).

**Desde la v6.16 también compara los CHECK `columna IN (...)`.** La base de producción se creó
el 07/07/2026 desde un dump con esas restricciones, y cuando el código suma un valor nuevo a
una lista (un tipo de alerta, un estado) la base lo rechaza con `SQLSTATE[23000]` si nadie
amplió el CHECK. Pasó dos veces sin que nada avisara: el aviso de inventario de la v2.4 y la
alerta `aprobacion_deshecha` de la v6.10 no se pudieron guardar nunca (ver
`docs/incidente-2026-09-23.md`). Ahora la tarjeta lo muestra como «Valor que la base rechaza:
alertas_activas.tipo: 'aprobacion_deshecha'», y el health cuenta cada columna como un elemento.
Una columna sin CHECK en la base, o con una lista más ancha que el schema, no se reporta.

> No verifica *qué roles* tienen cada permiso: esa asignación se edita desde Ajustes → Roles y
> Permisos y no tiene fuente de verdad en el código. Solo comprueba que el permiso exista en el
> catálogo — que es justo lo que faltaba en el incidente.

## 8. Crons (4 wrappers)

1. Editar los 4 `.sh` de `deployment/cron/`: reemplazar `PHP_BIN` por el binario
   del paso 6 (la ruta `APP` ya apunta a `/home/cat6852/public_html/limpieza/app_core`).
2. Subirlos por FTP a `/home/cat6852/cron/` (crear la carpeta si no existe;
   queda FUERA del webroot). **Saltos de línea LF** (FileZilla en modo binario
   o verificar con File Manager → Edit).
3. `chmod 755` a los 4.
4. cPanel → Cron Jobs → 4 entradas (el campo Command SOLO la ruta al `.sh` —
   la UI rechaza con 401 cualquier metacarácter) y **Cron Email vacío**:

```
*/10 * * * * /home4/cat6852/cron/limpieza-sync-cloudbeds.sh
*/15 * * * * /home4/cat6852/cron/limpieza-recalcular-alertas.sh
0 3 * * * /home4/cat6852/cron/limpieza-cleanup-retention.sh
30 3 * * * /home4/cat6852/cron/limpieza-backup-db.sh
```

> El sync tickea cada 10 min pero se **auto-regula** por
> `cloudbeds_config.sync_intervalo_minutos` (default 30, editable vía
> `PUT /api/cloudbeds/config`). Cambiar la cadencia NO requiere tocar el crontab.

5. Backup: crear `/home/cat6852/.my.cnf` (chmod 600) con:
   ```
   [client]
   user=USUARIO_MYSQL
   password=LA_PASSWORD
   ```
6. Verificar tras la primera hora: `/home/cat6852/logs/limpieza-sync.log` con
   ticks, una fila nueva en `limpieza_cloudbeds_sync_historial`, y (tras las
   03:30) un `.sql.gz` en `/home/cat6852/backups/limpieza/` **de tamaño normal
   (>50 KB)** con `OK` en `backup.log`. Si `mysqldump` no existe o exige SSL,
   el wrapper loguea ERROR y NO deja dumps basura — ajustar `DUMP_BIN`/`DUMP_ARGS`
   (`mariadb-dump`, `--skip-ssl`) y esperar el próximo ciclo.

## 9. Post-deploy funcional

1. Cambiar la contraseña del admin (el login la fuerza) y guardarla en 1Password.
2. Crear los usuarios reales (supervisoras, trabajadoras, recepción) — cada una
   recibe contraseña temporal (por email si SMTP quedó configurado).
3. Importar los turnos de la semana (`/limpieza/ajustes/importar-turnos`, CSV de Breik).
4. Validar una escritura a Cloudbeds con `CLOUDBEDS_DRY_RUN=true` (aprobar una
   auditoría de prueba → log "DRY-RUN: escritura simulada") y recién ahí poner
   `CLOUDBEDS_DRY_RUN=false` en el `.env`.
5. Instalar la PWA en los teléfonos del personal (banner "Instalar app").

## 10. Actualizaciones futuras (deploy delta por FTP — método por defecto)

0. **Cerrar la versión en `CHANGELOG.md` ANTES de buildear.** Cada deploy es una
   versión: los chicos suben el segundo número (v1 → v1.1), un cambio grande sube
   el primero (v1.x → v2); un cambio que no sube código (editar el `.env`, por
   ejemplo) **no** es una versión. Poner la fecha real del deploy en DD/MM/YYYY
   en lugar de `sin publicar` — el badge del home del Admin y
   `/ajustes/versiones` muestran **la última versión con fecha**, así que si te
   olvidás, prod dice que sigue en la versión anterior. Editar el `CHANGELOG.md`
   antes vale para los dos métodos: en el delta se sube ese archivo, y en el ZIP
   se copia adentro.
1. **Subir el delta por FTP (método por defecto, decidido el 21/07/2026).** En
   vez de re-extraer el ZIP completo, subir por FileZilla **solo los archivos que
   cambiaron**, sobreescribiéndolos en su lugar. FileZilla pisa archivo por
   archivo, así que **esquiva el gotcha del Extract que mezcla carpetas** (ver §11)
   y no hace falta el baile de `limpieza_old`. Cómo armar la lista del delta sin
   olvidarse ninguno:
   - `git diff --name-only <commit-del-último-deploy> HEAD` — el commit de
     referencia es el que quedó anotado en la última fila de §11.
   - **Descartar** de esa lista `docs/**`, `tests/**` y `.claude/**`: no se despliegan (el build
     tampoco los copia, salvo los 2 `database-schema*.sql`).
   - **Mapeo repo → servidor:** la raíz del repo (`src/`, `views/`, `scripts/`,
     `public/`, `CHANGELOG.md`, `composer.*`) va bajo
     `public_html/limpieza/app_core/…` con la misma ruta relativa. Los archivos del
     docroot (`deployment/cpanel/docroot/index.php` y `.htaccess`) van a
     `public_html/limpieza/…` — rara vez cambian.
   - **⚠️ EXCEPCIÓN — los estáticos de `public/` van al DOCROOT, no a `app_core/`.**
     `public/assets/**`, `public/sw.js` y `public/offline.html`
     se sirven desde `public_html/limpieza/…` (así los copia
     `build-cpanel-zip.php`), y el `.htaccess` del docroot tira **403 a todo
     `app_core/`**: un `assets/js/app.js` subido a `app_core/public/assets/` **no
     lo sirve nadie**. Subí las **dos** copias — la del docroot, que es la que ve
     el navegador, y la de `app_core/public/…`, de la que `layout.php` saca el
     `?v=filemtime(…)` que rompe la caché. Con una sola: o el código no llega, o
     el `?v=` miente. (Pasó en el deploy de la v6.12, 24/09/2026: los badges
     nuevos no aparecían porque `app.js` había ido solo a `app_core/`.)
   - **`app_core/public/uploads/` es contenido de los usuarios, no código:** ahí guarda la
     app las fotos de los tickets y, desde la v7, las de la inspección pre-entrega
     (`uploads/{tickets,revision-entrega}/`), y PHP las sirve por la ruta `/uploads/…`. El
     `uploads/` del docroot queda vacío. Nunca va en un delta, y hay que preservarlo en un
     deploy con ZIP completo (ver el gotcha de §11).
   - **`public/.htaccess` NUNCA va a `app_core/public/`.** Ese es el `.htaccess` de
     desarrollo: prende el rewrite y, en mod_rewrite, las reglas de un `.htaccess`
     hijo reemplazan a las de los padres, así que anula el bloqueo y deja
     `app_core/public/` servido por web (así estuvo hasta la v6.16, ver §11.9). En
     `app_core/public/.htaccess` va una copia de `deployment/cpanel/app_core/.htaccess`
     (bloqueo), que es lo que deja `build-cpanel-zip.php`.
   - **`vendor/` solo si cambió `composer.lock`** (agregar/actualizar dependencias).
     Si cambió, correr `composer install --no-dev` en local y subir `vendor/`
     entero — o, más simple, hacer ESE deploy con el ZIP completo. Un cambio de
     solo-código nunca toca `vendor/`.
   - El `.env` del server **NO se toca nunca** (nunca está en el delta).
   - **ZIP del delta (la forma preferida de subirlo, decidido el 25/09/2026).** Se
     arma copiando los archivos a `build/stage/limpieza/…` —la misma estructura
     del servidor— y empaquetando con `scripts/zip-stage.ps1` en
     `build/limpieza-v<versión>-delta.zip` (ej. `limpieza-v613-delta.zip`). La
     carpeta de stage es **una sola**: se vacía antes de armar y **se borra apenas
     se verifica el ZIP** (firma `PK`, `unzip -t` y archivos idénticos a los del
     repo), así que en `build/` queda solo el ZIP. Antes cada deploy dejaba su
     propia carpeta (`cpanel-v67`, `stage-v612`…) y se acumulaban. Si el ZIP se
     sube por FileZilla, que sea en modo **Binario**: en ASCII llega corrupto
     (pasó en la v6.12).
   - Cuando el cambio toca *muchos* archivos, mueve archivos de lugar, o cambia
     `vendor/`, hacé el **ZIP completo** en su lugar (`php
     scripts/build-cpanel-zip.php` + método de §11 con `limpieza_old`): más simple
     y seguro que un delta grande a mano.
2. Si el release trae migración de esquema: generar el SQL con prefijo
   `limpieza_` en local y correrlo por phpMyAdmin (no hay consola). **Orden:**
   si la columna es **aditiva** (con `DEFAULT`), correr el `ALTER` **ANTES** de
   subir el código — el código viejo ignora la columna nueva y el código nuevo
   la necesita, así el deploy queda sin downtime. Si la migración fuera
   destructiva o cambiara tipos, coordinar una ventana (no es el caso hasta hoy).
3. Bump de `CACHE_VERSION` en `sw.js` si cambió un asset y no se propaga
   (el SW ya hace stale-while-revalidate, normalmente no hace falta).
4. Smokes del paso 7.

## Troubleshooting

- **Todo da 404 bajo /limpieza/** → falta `BASE_PATH=/limpieza` en el `.env` o
  el `.htaccess` del docroot no se subió (mod_rewrite apagado da 500/listado).
- **Login ok pero vuelve a /login** → cookie: revisar que la URL sea HTTPS
  (`APP_ENV != local` fuerza cookie `secure`) y `BASE_PATH` correcto.
- **La API devuelve HTML del dominio raíz** → el navegador está pegándole a
  `atankalama.com/api/...` (sin subpath): caché vieja del SW → DevTools →
  Application → Unregister SW + hard reload (el SW nuevo es v4).
- **Cron manda emails cada 10 min** → falta redirección en el wrapper o el Cron
  Email no quedó vacío.
- **"attempt to write a readonly database" o aparece atankalama.db** → el `.env`
  no se leyó (ruta o permisos): la app cayó a SQLite. Corregir y borrar el `.db`.
- **`app_core/.env` descargable (200)** → el hosting no está aplicando
  `.htaccess` de app_core: verificar que el archivo llegó (los dotfiles a veces
  no se ven en File Manager → Settings → Show Hidden Files).

## 11. Historial de deploys

Registro de lo que se desplegó y cómo, para reconstruir el estado de prod sin
adivinar. Desde el 21/07/2026 los deploys de solo-código se hacen por **delta
FTP** (§10); el ZIP completo queda para cambios grandes o de `vendor/`.

| Fecha | Release | Notas |
|---|---|---|
| 2026-07-07 | **Deploy inicial** | App publicada en `atankalama.com/limpieza`. Código (`main` `08410de`) + `.env` (600) + dump limpio (156 hab reales, sin test rooms) + 4 cron. Fix VAPID en `generate-vapid-keys.php`. RUT admin → real por phpMyAdmin. |
| 2026-07-07 | **Editor de checklist + créditos por peso** (`822bc2b`) | Deploy delta, ZIP completo. **Migración:** `ALTER TABLE limpieza_items_checklist ADD COLUMN creditos INT NOT NULL DEFAULT 1;` por phpMyAdmin, corrida **antes** de extraer el ZIP (aditiva, backfill a 1 → reportes históricos idénticos). Sin cambios de dependencias (vendor sin tocar). Permiso `checklists.editar` **ya estaba** en prod (venía en el dump inicial + rol Admin `__ALL__`, que init-db/seed expanden a todos los códigos) → no se sembró nada. Smokes verdes: `/api/health` ok, `app_core/.env` 403, Ajustes → Checklists carga/edita/guarda, Reportes calcula bien. |
| 2026-07-18 | **Solicitudes de la empresa julio + versiones + zona horaria** → **v2** | Deploy delta, ZIP completo (`main` `bca9a8d`). SQL previo de §11.1 corrido en phpMyAdmin (tabla `limpieza_ui_config` + `apariencia.editar` a Supervisora y Admin). `.env` editado: `MAIL_TRANSPORT=mail` + `SMTP_FROM=sistema@atankalama.com` + `SMTP_FROM_NAME` (correo verificado: la recuperación de clave llega). Smokes verdes contra rutas NUEVAS (`/api/auth/recuperar` 200, `/ajustes/versiones` 302, `sw.js` v6, `custom.css` 200). **Aviso a supervisora:** el fix de zona horaria re-atribuye el trabajo de 20:00–22:00 al día correcto → los reportes históricos cambian. |
| 2026-07-18 | **Fix de asignación de hotel en usuarios** → **v2.1** | Deploy delta, ZIP completo. Solo código (3 vistas), sin SQL ni `.env`. Además: `UPDATE limpieza_usuarios SET hotel_default='ambos' WHERE hotel_default IS NULL OR hotel_default=''` en phpMyAdmin para los usuarios ya creados con "Ninguno". |
| 2026-07-20 | **Versionado de checklists (copy-on-write)** → **v2.2** (`dce4da9`) | Deploy delta, ZIP completo. **El SQL de §11.2 se corrió DESPUÉS del código** (orden invertido, ver gotcha abajo): el editor y el historial quedaron rotos hasta que se aplicó. Sin permisos nuevos. Smoke de código nuevo por **contraste de rutas**: `/api/checklists/templates/1/historial` → 401 (existe) vs. ruta inventada → 404. La fecha de la v2.2 se puso editando `app_core/CHANGELOG.md` a mano (el ZIP se había armado con "sin publicar"). |
| 2026-07-21 | **Arreglos del editor de checklists** → **v2.3** (`bf32d6a`) | **Primer deploy por delta FTP** (nuevo método por defecto, §10). Cierra la brecha main↔prod que dejó v2.2: sube el fix del 409 (carrera de dos guardados + bucle del editor) y el guard de misma raíz en la herencia de la re-limpieza (commit `6950766`). 4 archivos por FileZilla a `app_core/`: `src/Services/ChecklistService.php`, `views/ajustes-checklists.php`, `CHANGELOG.md`, `scripts/migrate-add-version-checklists.php`. Sin SQL, sin permisos, sin `.env`, sin `vendor/`. Smokes verdes (funcionales): badge del home = v2.3, editar+guardar un checklist crea versión, `app_core/.env` → 403. |
| 2026-07-22 | **Alerta de inventario Cloudbeds** → **v2.4** (`72ac75e`) | Deploy delta, **ZIP** (12 archivos, ver §11.3). **SQL previo** en phpMyAdmin: solo el permiso `habitaciones.importar_inventario` (INSERT IGNORE) a Supervisora + Admin — **el ALTER del CHECK NO hizo falta**: `information_schema.CHECK_CONSTRAINTS` de `limpieza_alertas_activas` vino **vacío** en prod (el dump inicial no dejó CHECKs enforced sobre `tipo`), así que el `INSERT` de la alerta nueva no se bloquea. **→ Falso, descubierto el 27/09/2026:** el CHECK sí existe. Esa consulta usa `DATABASE()`, que da NULL si se corre sin la base elegida, y entonces devuelve vacío. La alerta de inventario nunca se pudo guardar. Ver §11.9 e incidente del 23/09, §5. Sin `.env`, sin `vendor/`. Smokes verdes: badge home = v2.4 (verificado en **incógnito**, ver gotcha abajo), y `POST /api/inventario/rechazar` **sin body → 400** `ALERTA_REQUERIDA` (no 403 → el permiso llegó; no 404 → la ruta nueva vive), corrido desde la consola con sesión Admin. **Gotcha nuevo (extracción en el nivel equivocado):** el ZIP se extrajo primero en la **raíz** `public_html/` en vez de `public_html/limpieza/app_core/` → el código nuevo no se activó (health seguía verde, badge seguía v2.3). El badge v2.3 lo delató: `CHANGELOG.md` se lee **en vivo por request** (no OPcache, `Changelog::ruta()` = `basePath()/CHANGELOG.md`), así que un badge viejo = el archivo del server está viejo. Fix: mover el ZIP a `app_core/` y re-extraer ahí; después limpiar los `CHANGELOG.md`/`src`/`scripts`/`database`/`views` colgados en la raíz. **Lección: extraé SIEMPRE parado dentro de `app_core/`, y verificá el badge en incógnito (evita el SW cache).** |
| 2026-07-22 | **Checklist por tipo real + override por hotel** → **v2.5** (`221a4b3`, feature `4e61f20`) | Deploy delta por **FTP** (método por defecto): 9 archivos de código + 2 schemas a `app_core/`, extraídos LOCAL de `build/limpieza-v2.5-delta.zip` y arrastrados por FileZilla (pisa archivo por archivo). **SQL previo (§11.4) en phpMyAdmin, ANTES de subir código** (el código nuevo lee `checklists_template.hotel_id`): `ALTER TABLE limpieza_checklists_template ADD COLUMN hotel_id INT NULL` + índice `(tipo_habitacion_id, hotel_id)` + `INSERT IGNORE` del flag `tipos_checklist_por_hotel='0'`. Sin permisos nuevos, sin `.env`, sin `vendor/`. **Re-import obligatorio** corrido DESPUÉS del código, por **cron de una sola vez** (no hay SSH): wrappers `limpieza-reimport-{dryrun,apply}.sh` en `$HOME/cron/`, cron `* * * * *` apuntando primero al dry-run, revisado el log, luego al apply, y **borrado el cron + los `.sh`** al terminar. Resultado: **146 piezas re-tipadas** (89 `1_sur` + 57 `inn`) de los baldes viejos a su `roomTypeName` real, **0 creadas / 0 desactivadas / 0 colisiones**; idempotente confirmado (2ª corrida = `sin cambio: 146`). El import solo LEE de Cloudbeds y escribe la BD local (no depende de `CLOUDBEDS_DRY_RUN`). Smokes verdes: contraste de rutas `GET /api/checklists/config` → **401** (código nuevo activo) vs. inventada → 404; badge home = **v2.5** en incógnito; Ajustes → Checklists muestra ~13 tipos reales (no los 3 baldes); toggle "separar por hotel" crea override no-destructivo; iniciar una pieza no da 500 `TEMPLATE_NO_ENCONTRADO`. |
| 2026-07-25 | **Fix del service worker (clone de Response)** → **v2.6** (`1b18cea`) | Deploy delta por **FTP**, 2 archivos. **GOTCHA CLAVE:** `sw.js` se sirve desde el **DOCROOT** (`public_html/limpieza/sw.js`), NO desde `app_core`; el mapeo normal del delta (`public/` → `app_core/public/`) apuntaría a la copia deny-all (letra muerta) y el fix no se activaría. Archivos subidos: `public/sw.js` → `limpieza/sw.js` (docroot); `CHANGELOG.md` → `app_core/CHANGELOG.md`. Sin SQL, sin `.env`, sin `vendor/`. **El bug:** en `cacheFirst` el `response.clone()` corría dentro del `then` async de `caches.open` mientras el original se devolvía en paralelo → en cache miss el `respondWith` consumía el body antes de clonar → `Failed to execute 'clone' on 'Response': body already used` (sw.js:98). Fix: clonar sincrónico con el body intacto y cachear la copia. Bump `CACHE_VERSION` v6→v7. **Smoke verde:** `GET https://atankalama.com/limpieza/sw.js` → 200, `CACHE_VERSION = 'v7'`, y el fix `var copia = response.clone()` presente en el archivo servido (confirma que se pisó el archivo del docroot, no la copia muerta de app_core). |
| 2026-08-10 | **Vista guiada (ayuda por tarea en pantalla)** → **v3** (`dd81753`) | Deploy delta por **FTP**, 29 archivos (`build/limpieza-vg-v3-delta.zip`): docroot `sw.js` + `assets/vista-guiada/*.{js,css}`; `app_core/` `src/Support/{Tours,TourResolver}.php` + las 23 vistas con anclas `data-tour` + `CHANGELOG.md`. Motor portado del kit "vista-guiada" (botón «?» flotante por pantalla → recorridos por tarea con spotlight; catálogo en `Tours.php`, resolución por path en `TourResolver.php`, inyección en `layout.php` tras el flag `VISTA_GUIADA_HABILITADA`). Bump `CACHE_VERSION` v7→**v8**. Sin SQL, sin `vendor/`. **`.env`:** se agregó `VISTA_GUIADA_HABILITADA=true` al `app_core/.env` de prod (paso aparte, NO es una versión) para encender el «?»; Nicolás confirmó que funciona. Smokes verdes: `/api/health` ok, `sw.js` sirve v8, los 2 assets de `assets/vista-guiada/` → 200, badge home = v3. Red de seguridad: `ToursAnchorTest` renderiza cada vista real y verifica anclas ↔ pasos (sin huérfanos). |
| 2026-08-10 | **Tablero drag&drop de asignaciones** → **v4** (`dc9a751`, feature `35544ab`) | Deploy delta por **FTP**, 6 archivos (`build/limpieza-dnd-v4-delta.zip`, armado con `scripts/zip-stage.ps1`): docroot `sw.js` + `assets/js/drag-asignaciones.js` (**nuevo**) + `assets/css/custom.css`; `app_core/` `views/asignaciones.php` + `src/Support/Tours.php` + `CHANGELOG.md`. `/asignaciones` rediseñada como tablero de 2 columnas con **arrastrar-y-soltar** (motor pointer events, mouse + dedo, sin librerías) + **modo clásico** conservado tras un interruptor recordado por dispositivo (respaldo, sobre todo en teléfono). Reutiliza los endpoints existentes (`POST /asignaciones`, `/reasignar`, `/desasignar`, `PUT /orden`) → **sin SQL, sin permisos nuevos, sin `.env`, sin `vendor/`** (el reordenar usa `asignaciones.reordenar_cola_trabajador`, que ya existía). Bump `CACHE_VERSION` v8→**v9**. Vista Guiada: 4 recorridos de `asignaciones` reescritos (chips → arrastre), mismas 4 anclas (viven en el tablero; en modo clásico el «?» degrada con el fallback honesto, a propósito). Smokes verdes (curl): `/api/health` ok/db ok, `sw.js` sirve v9, `assets/js/drag-asignaciones.js` y `assets/css/custom.css` → 200 con tamaños **idénticos al local** (13515 / 5397 bytes = subida completa), `app_core/.env` → 403, badge home = v4. |
| 2026-08-20…22 | **v5 / v5.1 / v5.2** (jefe, FTP sin git) | Desplegados por el jefe **directo por FTP, sin registrar acá** (antes de pasar a git el 29/08). Contenido resumido en el CHANGELOG: **v5** (asignar responsable a un ticket, tomar un ticket sin dueño, «Reportar un problema» también dentro de la habitación y en el menú inferior, fotos en tickets con compresión), **v5.1** (colores por estado en Asignaciones, confiar en el estado real de Cloudbeds, fix de cambio de estado), **v5.2** (contador + buscador en Habitaciones). Además el jefe sumó módulos nuevos (Edificios/Mapeo, importar usuarios XLSX). Todo se importó al repo el 29/08 (`b506af1` + fix `b4d1db6`). **Este hueco queda a propósito: no se reconstruyen los detalles de FTP que no se anotaron en su momento.** |
| 2026-08-31 | **Vista guiada de Edificios y Tickets** → **v5.3** (`760215a`) | **Primer deploy por git de la nueva etapa de colaboración.** Delta por **FTP**, 5 archivos (`build/limpieza-vg-v53-delta.zip`, armado con `zip-stage.ps1`), **todos a `app_core/`**: `src/Support/{Tours,TourResolver}.php` + `views/{edificios,habitacion-detalle}.php` + `CHANGELOG.md`. Completa la ayuda guiada «?» para las features v5 del jefe: pantalla `edificios` (3 recorridos: crear/mapear/editar-borrar), tour de tickets enriquecido (**«Asignar responsable»** + fotos + foto de cierre), recorrido **«Reportar un problema»** en `habitacion.detalle` (ancla `hab.reportar`), y pantalla NUEVA `tickets.trabajador` resuelta por rol en `TourResolver` (`/tickets` sale del MAP; gate `tickets.ver_propios`). Incluye también el fix `b4d1db6` del 29/08 (anclas de turnos/usuarios) que se había pusheado sin desplegar. **Sin SQL, sin `sw.js`/assets (ningún asset cambió → sin bump de `CACHE_VERSION`), sin `.env` (`VISTA_GUIADA_HABILITADA` ya estaba en `true` desde v3), sin `vendor/`.** Suite 399/399. Smokes verdes: badge home = **v5.3** (incógnito), `/api/health` 200, y funcional: «?» en Ajustes→Edificios (3 recorridos), en Tickets (Reportar/Gestionar-con-asignar/Filtrar) y en el detalle de habitación («Reportar un problema»). **Gate de divergencia verificado antes de subir: prod estaba en v5.2 (el jefe no tocó nada por FTP desde el 22/08).** |
| 2026-09-13 | **Ayuda guiada de las features del v6 + fixes de seguridad** → **v6.1** (`05f75bf`) | Delta por **FTP**, 10 archivos (`build/limpieza-v61-delta.zip`, armado con `zip-stage.ps1`), **todos a `app_core/`**: `src/Support/Tours.php` + `views/habitacion-detalle.php` (bandera `data-vg-context` que gatea el recorrido «Dar por limpia») + 3 **fixes de seguridad** (`src/Controllers/TicketsController.php` bypass del guard al asignar responsable al crear un ticket; `src/Helpers/ExcelExport.php` y `src/Services/EspacioService.php::exportarCsv` neutralización de fórmulas CSV/Excel) + 4 **neutros** (`src/Services/ChecklistService.php` delay antifraude configurable vía `CHECKLIST_DELAY_MINIMO_SEGUNDOS` —default 180s = mismo comportamiento en prod— y 3 nits de PHPStan en `Auditoria/Habitacion/TurnoService`) + `CHANGELOG.md`. Completa la ayuda «?» para las features v6 del jefe: `asig.fecha` (planificar otro día), `hab.marcar-limpia` (dar por limpia sin checklist, gate `habitaciones.marcar_limpia_manual`), Espacios `esp.{buscar,tabla,exportar}`, Tickets `tk.tabla` (+ tabla en «mis tickets»), Reportes `rep.auditorias_pendientes`. **Las anclas `data-tour` ya estaban en prod** (markup del jefe, verificado ancla por ancla) → basta subir `Tours.php` server-rendered. **Sin SQL, sin permisos nuevos, sin `sw.js`/assets (los diffs de `vista-guiada.{js,css}` docroot eran puro CRLF vs LF → contenido idéntico → sin bump de `CACHE_VERSION`), sin `.env`, sin `vendor/`.** Suite 400/400, PHPStan verde. Smokes: badge home = **v6.1** (confirmado por Nicolás), `/api/health` 200 (db+env ok), login renderiza sin 500. **Contexto:** cierra el limbo del v6 del jefe (desplegado por FTP con el `CHANGELOG` en «sin publicar» → el parser ignoraba la fila y el badge mostraba v5.3); este deploy datea v6 y agrega v6.1. **Deuda anotada (NO tocada acá):** el repo quedó atrás en `public/assets/js/drag-asignaciones.js` — prod tiene el fix «click vs arrastre» del v6 (329 líneas) y el repo el de v4 (305); backportear aparte para no pisar el fix del jefe. |
| 2026-09-15 | **Cierre de día 23:55 + rename a Inspección + teclado** → **v6.2** (jefe, FTP directo) | Subido por el jefe **sin git** (cierre de día automático, estado `aprobada_automatica`, `cloudbeds_room_name`, rename Auditoría→Inspección, accesibilidad de teclado, fixes). Sus migraciones las corrió él (prod ya las tenía). Reintegrado al repo el mismo día (`7736999`, `c8def5d`, `85e44cc`). |
| 2026-09-16 | **Anti-bloqueo de admins** → **v6.3** (`594fdf2`) | Delta por **FTP**, 11 archivos (`build/limpieza-v63-delta.zip`, incluía también la reintegración v6.2). Sin SQL. Badge v6.3 confirmado. |
| 2026-09-16…21 | **Subida del jefe desde su copia local** (sin git, sin registrar) | ⚠️ **Revirtió** la v6.3 (`Database`, `RbacService`, `UsuarioService` y `modal-usuario-detalle` quedaron como copias viejas exactas), `Tours.php` (base v5.3), el `CHANGELOG` (el badge volvió a v5.3) y la bandera `data-vg-context` de `habitacion-detalle`. **Agregó:** tickets con varios responsables (tabla `tickets_asignados` + `scripts/migrate-add-tickets-asignados.php`), JS/CSS en `views/recursos/` servidos por la ruta `/views/recursos/{ruta*}`, áreas comunes por inspección, «Forzar actualización» y una cola offline a medio desplegar. Detectado en la revisión del 21/09 (descarga completa de prod); reintegrado en **v6.5**. |
| 2026-09-17 | v6.4 (ficha de KPIs) — **NO desplegada** | El delta armado (`build/cpanel-v64`) quedó obsoleto: su `Kernel.php` borraba `/views/recursos` (rompía Tickets) y su `AuditoriaService` dejaba las áreas atrapadas en «Por inspeccionar». Su contenido sale en **v6.5** (§11.6). |
| 2026-09-22 | **Mitigación: `app_core/` expuesto por web** (manual en cPanel) | `app_core/CHANGELOG.md` respondía 200: LiteSpeed no aplicaba el `Require all denied` de `app_core/.htaccess`, así que los scripts de `app_core/scripts/` se podían ejecutar por URL. Reglas `RewriteRule … [F]` en ambos `.htaccess` + borrado de archivos sobrantes (ver §11.6). **Confirmado:** `app_core/CHANGELOG.md` → 403 tras el deploy de v6.5. |
| 2026-09-22 | **Reintegración del jefe + ficha de KPIs + seguridad** → **v6.5** (incluye la v6.4; `ccf125b`, CHANGELOG `03a6472`) | Delta por **FTP**, 89 archivos (`build/limpieza-v65-delta.zip`, calculado comparando HEAD contra la descarga de prod del 21/09 — no con `git diff`, porque prod tenía cambios fuera de git). **SQL previo** en phpMyAdmin: `tickets_asignados` (idempotente, con backfill) + v6.4 (§11.5). Repone la v6.3 (anti-bloqueo) y los recorridos de ayuda perdidos; scripts con guarda «solo consola»; `.htaccess` con `RewriteRule [F]`. Verificado: badge v6.5 y todo funcionando (Nicolás); `app_core/CHANGELOG.md` → 403, `/api/health` 200, `/api/reportes/ficha` 401, `/views/recursos/tickets/tickets.js` 200. |
| 2026-09-22 | **RUT en los buscadores** → **v6.6** (`5117eea`, CHANGELOG `f9919aa`) | El modal global «Cambiar contraseña» dejaba 3 campos de contraseña ocultos y fuera de un `<form>` en todas las páginas: Chrome tomaba cada pantalla por un login y escribía el RUT guardado en el buscador (y la lista quedaba filtrada por ese RUT). Fix: `<template x-if>` + `<form>`. 1 archivo (`views/componentes/modal-cambiar-password.php`) + `CHANGELOG.md`; su archivo viajó también en el delta de la v6.7, que se calculó contra la v6.5 porque la subida de la v6.6 no estaba confirmada. Sin SQL ni assets. |
| 2026-09-22 | **Pieza en curso primero + piezas en progreso solo para Admin** → **v6.7** (`325753d`, CHANGELOG `76f03db`) | Delta por **FTP**, 13 archivos (`build/limpieza-v67-delta.zip`, contra el deploy de la v6.5; incluye el de la v6.6). Antes de armarlo se comprobó que las copias de prod de los 11 archivos que ya existían eran idénticas a la base del repo (sin cambios del jefe). **SQL** del permiso `asignaciones.mover_en_progreso` (§11.7) corrido en phpMyAdmin (confirmado por Nicolás). Sin assets → sin bump de `CACHE_VERSION`; sin `.env` ni `vendor/`. Verificado: badge v6.7 (Nicolás); `/api/health` 200, `/login` 200, `app_core/CHANGELOG.md` y `app_core/views/componentes/candado-en-progreso.php` → 403, `POST /api/asignaciones/reasignar` sin sesión → 401. |
| 2026-09-22 | **Pantalla «Todas las alertas»** → **v6.8** (`6a8a756`, CHANGELOG `540e6f6`) | El enlace «Ver todas las alertas (N)» de los dos Inicios apuntaba a `/alertas`, una ruta que **nunca se registró**: el router caía en su 404 genérico y el navegador mostraba el JSON `NO_ENCONTRADO` en vez de una pantalla. La pantalla estaba especificada en `docs/home-admin.md` y `docs/home-supervisora.md` desde el principio. Delta por **FTP**, 4 archivos (`build/limpieza-v68-delta.zip`): `src/Core/Kernel.php`, `src/Controllers/PaginasController.php`, `views/alertas.php` (nuevo) y `CHANGELOG.md`. Los dos Inicios **no se tocaron** (el enlace ya apuntaba bien). Sin SQL, sin assets → sin bump de `CACHE_VERSION`; sin `.env` ni `vendor/`. Verificado: badge v6.8 (Nicolás); `/api/health` 200, `/login` 200, `/alertas` sin sesión → **302 a `/login`** (antes 404), y los archivos nuevos cerrados por web: `app_core/views/alertas.php` y `app_core/CHANGELOG.md` → 403. |
| 2026-09-22 | **Verificador de esquema** → **v6.9** (`789ff41`, CHANGELOG `67cd436`) | Cierra la causa de fondo del incidente del mismo día: el SQL de la v6.4 nunca se había corrido en prod y **nada lo verificaba**. Ahora `EsquemaService` compara la base viva contra `docs/database-schema*.sql` y `database/seeds/permisos.php` (las dos fuentes de verdad que ya existían → cubre cualquier release futuro sin listas que mantener). Se ve en `/api/health` (**503** si falta algo, sin nombrar nada por ser público), en Inicio → Salud del sistema (detalle, tras `sistema.ver_salud`) y en `scripts/verificar-esquema.php`. Ver **§7.1**. Incluye el arreglo del schema de MariaDB, al que le faltaban `edificios` y `habitaciones.edificio_id/edificio/piso` (deuda vieja: estaban solo en el de SQLite, y sin ellas el verificador tendría un punto ciego en prod). Delta por **FTP**, 8 archivos (`build/limpieza-v69-delta.zip`), **sin SQL** (el release no necesita migración), sin assets → sin bump de `CACHE_VERSION`. **OJO: `database-schema.mariadb.sql` va a `app_core/docs/`, que es de donde lo lee el verificador.** **Chequeo previo antes de subir** (`build/precheck-esquema-prod.sql`, generado desde el parser): las 289 columnas y los 69 permisos esperados ya estaban en prod → deploy sin sorpresas. Verificado: badge v6.9 (Nicolás); `/api/health` **200 con `checks.esquema.ok: true`**, `/login` 200, y `app_core/scripts/verificar-esquema.php`, `app_core/src/Services/EsquemaService.php` y `app_core/docs/database-schema.mariadb.sql` → 403. |
| 2026-09-23 | **La pieza aprobada no vuelve a la cola con el check-in** → **v6.10** (`395f96b`, CHANGELOG `a0740b8`) | Cloudbeds marca `dirty` apenas hace check-in un huésped (marca del servicio del día siguiente, no limpieza pendiente); el sync lo tomaba al pie de la letra y deshacía la aprobación del día. Caso testigo: la **706** aprobada 11:15 del 22/09, escritura a Cloudbeds `success:true`, y a las 11:41 de vuelta a sucia → la limpiaron dos veces; ese día le pasó a ~8 piezas. Regla nueva en `CloudbedsSyncService::conservarAprobacionDelDia()` (conserva solo si la aprobación es del día Y la pieza está ocupada; el check-out sigue revirtiendo, y los nocheros van por su barrido de las 16:00). Además deshacer una aprobación deja WARNING + **alerta P1 `aprobacion_deshecha`** para la supervisora — antes era mudo. Delta por **FTP**, 9 archivos (`build/limpieza-v610-delta.zip`), **sin SQL**: el tipo de alerta nuevo entra al `CHECK` de los schemas, pero en prod esa tabla no tiene CHECKs activos (verificado en el deploy de la v2.4). **→ Falso (27/09/2026):** el CHECK existe, y por eso la alerta nueva nunca se pudo guardar (`SQLSTATE[23000]`). Se corrigió en la v6.16, §11.9. Sin assets → sin bump de `CACHE_VERSION`. Verificado tras el deploy: badge **v6.10** (Nicolás); `/api/health` **200 con `checks.esquema.ok: true`** (el tipo nuevo no rompió el verificador), `/login` 200 y `app_core/` → 403 en los 4 archivos del delta. **Gotcha operativo:** durante la verificación el firewall del hosting (CSF) baneó la IP desde la que se sondeaba —DNS resolvía pero el TCP no conectaba, con un sitio de control respondiendo normal—; es temporal y no afecta a los usuarios. **Espaciar los curl de verificación.** |
| 2026-09-23 | **El cierre de día conserva su marca + piezas ocupadas que sí vuelven a la cola** → **v6.11** (`8a27cf4`, CHANGELOG `8ffe38a`) | Segundo deploy del día, a las pocas horas de la v6.10. Incidente del 23/09 (`docs/incidente-2026-09-23.md`): la supervisora tuvo que cargar **30 piezas a mano** porque no volvían solas a la lista. Tres arreglos: el sync no excluía `aprobada_automatica` y la re-aprobaba a `aprobada` ~10 min después de cada cierre de día (**49 veces ese día**), lo que borraba la marca de «nadie la inspeccionó» —**los KPIs de cobertura de la v6.4 venían inflados**— y le movía el `updated_at`, del que depende `conservarAprobacionDelDia()` desde la v6.10; esa misma regla conservaba un `turnover` (se va un huésped y entra otro el mismo día, justo cuando hay que limpiar) y alcanzaba a las `rechazada`, porque el guard de afuera pregunta por estado terminal; y un trabajador sin ninguna pieza empezable recibía `NO_ES_TU_HABITACION_ACTUAL` —una habitación que no existe— con la ficha sin recargarse, o sea un loop (caso real: 19 asignadas, 0 limpiadas). Delta por **FTP**, 4 archivos (`build/limpieza-v611-delta.zip`), **sin SQL**, sin assets → sin bump de `CACHE_VERSION`, sin `.env` ni `vendor/`. Suite 489/489 con 4 tests de regresión nuevos, verificados contra el código viejo (fallan los 4). Verificado: badge **v6.11** (Nicolás); `/api/health` 200 con `checks.esquema.ok: true`, `/login` 200, y `app_core/CHANGELOG.md` + `app_core/src/Services/CloudbedsSyncService.php` → 403. **NO incluye el hallazgo más grave, que no es código:** en cPanel hay **dos** entradas de `aprobar-pendientes-cierre-dia.php`, `55 23` (correcta) y **`50 15`**, así que el cierre de día corre también en plena jornada y aprueba solas las piezas que esperan inspección (**83 el 23/09**). Se recomendó a jefatura eliminar la de las 15:50, por resumen ejecutivo; la decisión es de ellos. Ojo: el runbook documenta 4 cron (§8) y ni el cierre de día ni el reporte de las 23:50 están ahí — los agregó jefatura por fuera, y nada compara esa lista. |
| 2026-09-24 | **Ocupación y código de camas en la bandeja de Inspección** → **v6.12** (`5cf6df7`, CHANGELOG `e4a5660`) | Lo escribió **otra sesión de Claude trabajando directo en GitHub** (rama `claude/session-start-10rgm1`, sin PR); acá revisado, suite **490/490** + PHPStan verde, fast-forward a `main`. La bandeja muestra por fila la ocupación de Cloudbeds (Sigue / Se va hoy / Llega hoy / Cambio) y el código de camas (`2S`), lo mismo que ya veía el trabajador en su ficha; reemplaza el badge propio «Se va hoy», que quedaba duplicado. Los dos helpers pasan a `public/assets/js/app.js` compartidos (`htmlBadgeOcupacion` / `htmlBadgeCodigoRoomName`), así que **Habitaciones y la ficha del trabajador pasaron a depender de ellos**. Delta por **FTP**, **7 archivos** (`build/limpieza-v612-delta.zip`), **sin SQL** (`cb_frontdesk_status` y `cloudbeds_room_name` existen desde la v6.2) y **sin bump de `CACHE_VERSION`** (`layout.php` sirve el script con `?v=filemtime` y el SW hace stale-while-revalidate). Verificado: badge **v6.12** (Nicolás), `/api/health` **200 con `checks.esquema.ok: true`**, `/login` 200, `app_core/` → 403 en CHANGELOG, service y vista, y el `app.js` servido **idéntico byte a byte** al del repo (14.073 B, con los dos helpers). **Dos gotchas de este deploy:** (1) el ZIP subido por FTP llegó **corrupto** (`End-of-central-directory signature not found`) porque FileZilla lo mandó en modo **ASCII** — los binarios van en modo **Binario**, o se suben los archivos sueltos, que es el método por defecto; (2) `app.js` fue primero a `app_core/public/assets/` y **ahí no lo sirve nadie**: los estáticos de `public/` van al **DOCROOT** (excepción agregada al §10 en `9735983`). Los badges no aparecían porque la plantilla nueva llamaba a un `htmlBadgeOcupacion()` que el `app.js` servido no tenía. **Hallazgo abierto (seguridad):** `app_core/public/` **no** queda cubierto por el bloqueo de `app_core/` — su propio `.htaccess`, copiado desde `public/` por `build-cpanel-zip.php`, reactiva el rewrite y anula la regla del padre → `app_core/public/index.php` **ejecuta** (devuelve el 404 JSON de la app) y `app_core/public/assets/**` se sirve con 200. |
| 2026-09-25 | **Hotel de la habitación actual en el Inicio del trabajador** → **v6.13** (`4a1ee85` + `cf48c0d`, CHANGELOG `94b446b`) | Lo escribió **otra sesión de Claude en la nube** (24–25/09), que lo empujó **directo a `main`** (merge `bbc3f56`) sin PR y sin pasar por gitleaks; acá revisado a mano (18 líneas en 2 archivos, sin secretos), suite **490/490**, PHPStan limpio, los dos lints y `node --check` del JS de la vista OK. La tarjeta «Habitación actual» muestra el hotel (Atankalama / Atankalama INN) sobre el número, con la misma etiqueta de color que Habitaciones: las clases `.hotel-chip-*` de `custom.css` existen desde el 13/07 —ya estaban en prod— y la API ya mandaba `hotel_codigo`. Delta por **FTP** con ZIP, **2 archivos** a `app_core/` (`build/limpieza-v613-delta.zip`: `views/home-trabajador.php` + `CHANGELOG.md`), **sin SQL** y **sin estáticos** → nada al docroot, sin bump de `CACHE_VERSION`. Primer deploy con la regla del stage único (§10): en `build/` queda solo el ZIP. Verificado: badge **v6.13** (Nicolás), `/api/health` **200 con `checks.esquema.ok: true`**, `/login` 200, y `app_core/CHANGELOG.md` + `app_core/views/home-trabajador.php` → 403. |
| 2026-09-26 | **Tickets que confirman el envío + huéspedes en la pieza** → **v6.14** (`21f49d7` + `388bebe`, CHANGELOG `338f3cb`) | Pedido de jefatura tras una reunión con el personal de aseo. **Tickets:** desde la pieza y el Inicio el modal quedaba sin hotel (el Trabajador no tiene `habitaciones.ver_todas` → 403 en `/api/habitaciones`) y «Crear ticket» nunca se habilitaba; ahora confirma el envío con el número de ticket, reintenta sin duplicar (`idempotency_key`, que el servidor ya soportaba) y tiene plazo de 60 s. **Huéspedes:** el sync hace un GET más por hotel (`getReservations` de las reservas del día, 40–90 KB) y guarda `cb_huespedes` / `cb_huespedes_llegan`; se ve solo en el Inicio del trabajador (recuadro al estilo Flexkeeping) y en la lista de Inspección («N personas» junto al código de camas). **SQL previo (§11.8)** corrido por Nicolás antes del código. Delta por **FTP** con ZIP, **18 archivos** (`build/limpieza-v614-delta.zip`): 17 a `app_core/` —incluidos los dos `docs/database-schema*.sql`, que lee el verificador de esquema— + `app.js` también al docroot. Sin `sw.js` → sin bump de `CACHE_VERSION`. Verificado: badge **v6.14** (Nicolás), `/api/health` **200 con `checks.esquema.ok: true`** (el SQL quedó aplicado), `/login` 200, `app_core/` → 403 en CHANGELOG y `CloudbedsSyncService.php`, y el `app.js` del docroot idéntico byte a byte al repo (16.043 B). La subida se confirmó el 26/09; el CHANGELOG decía 25/09 (la fecha en que se armó el ZIP) y se corrigió en la v6.15. Tras la siguiente sincronización, **Nicolás confirmó en la app el número de huéspedes** en el Inicio del trabajador y en la lista de Inspección (26/09): el sync escribe bien las columnas nuevas (el health no muestra el estado del sync, por eso se miró en pantalla). La propuesta de datos móviles quedó aparte, en la rama `propuesta/datos-moviles`, esperando el OK de jefatura. Se armó como «v6.15», pero ese número lo tomó primero el release del CHECK de alertas y, el 30/09, el de los KPIs (que pasó adelante: el del CHECK quedó como v6.16, §11.9): al integrarla pasa a v6.15.1 o a la que toque. |
| 2026-09-30 | **Reportes coherente** → **v6.15** (`1220c07`, docs `b3dcf32`) | Pedido urgente de Nicolás tras auditar si los KPIs se guardan y se ven bien. **Los filtros de Reportes nunca se habían aplicado** (desde el 25/04: `ReportesController` leía la URL con `Request::input()`, que solo mira el cuerpo) → la pantalla y los 4 CSV daban siempre hoy / mes en curso / ambos hoteles. Además, **una sola definición en toda la pestaña**: tarjetas, detalle, resumen mensual y su CSV (el «CRÉDITOS TOTAL» de sueldos) salen de la ficha (escalera 100/50/0, una pieza por limpieza, rechazo del equipo sin el cierre automático, nochero/turnover = otra pieza asignada, «Marcar limpia» no es trabajo, pendientes al corte sin la automática). Pasó adelante de la versión del CHECK de alertas, que se renumeró a **v6.16** (§11.9, sigue sin subir). Delta por **FTP** con ZIP, **6 archivos** a `app_core/` (`build/limpieza-v615-delta.zip`, §11.10), **sin SQL**, sin estáticos ni `sw.js`. Suite 518/518, PHPStan limpio, dos revisiones adversariales. Verificado: badge **v6.15** (Nicolás), `/api/health` **200 con `checks.esquema.ok: true`**, `/login` 200, `app_core/src/Services/ReportesService.php` → 403. **Avisar a sueldos:** el CSV del resumen mensual cambió de columnas (limpiadas, rechazadas, créditos obtenidos, créditos asignados, eficiencia; ya no «créditos máximos»). |
| 2026-10-01 | **Jornada + días trabajados + bono de aseo de RRHH** → **v6.15.1** (hotfix sobre la v6.15; merge `9db3bb4` = `2a67724` + `60ae7d4` + `42d5838`, CHANGELOG `99b00a2`) | Pedido de Nicolás: jornada (completa/parcial) en Usuarios, «Días trab.» en las tablas de trabajadores de Reportes y el bono de aseo de RRHH (planilla «KPI ASEO») en el resumen mensual, con el «Corte hab./día» editable por mes (permiso nuevo `reportes.editar_corte`). Delta `build/limpieza-v6151-delta.zip` (17 archivos, todos a `app_core/`; sin estáticos, `vendor/` ni `.env`); no toca nada de la v6.16, que sigue sin publicar. **Incidente:** el código subió **sin** la migración de `usuarios.jornada` → Usuarios (y Reportes) cayeron con 500 «Unknown column jornada»; el login siguió funcionando (`UsuarioService::hidratar` tolera la columna ausente). Se resolvió corriendo el SQL de §11.11 en phpMyAdmin (columna + permiso), sin rollback. **Lección:** el SQL va **antes** de extraer el ZIP; que el ZIP traiga los scripts de migración no significa que se corran solos. Smokes verdes tras el SQL: Usuarios carga, Reportes y el corte editable con Admin. |
| 2026-10-04 | **Deploy combinado** → **v6.16** (rol Apoyo `5c70315` + CHECK de alertas `3041b45`/`eba650d`/`b2f8593` + Reportes con pestañas `38b76db`; ZIP y CHANGELOG `158a7aa`) | Decisión de Nicolás: un solo ZIP con todo lo terminado (la v6.15.2 y la ex-v6.18 quedan dentro de la v6.16; la v6.17 fuera). Runbook §11.13. **SQL de Apoyo antes del ZIP:** los 2 permisos nuevos se crearon, pero el rol «Apoyo» **ya existía** en producción (lo creó Nicolás a mano, id 6, con 10 permisos de Trabajador): quedó con 15 = los 13 de Trabajador + los 2 de marca (en prod Trabajador no tiene `kpis.ver_propios`). ZIP de 26 archivos a `app_core/` (incluido `public/.htaccess` de bloqueo) y **CHECK de alertas inmediatamente después**. Smoke externo: `/api/health` 200 con `esquema.ok`, `/login` 200, `app_core/public/…` 403. **Después, a mano en Ajustes → Roles y Permisos:** `kpis.excluido` y `asignaciones.excluir_auto` a **todos los roles menos Trabajador**; el repo se alineó en el commit siguiente (seeds y `docs/roles-permisos.md`). |
| 2026-10-04 | **Tarjeta «Habitaciones limpiadas» + «Desglose hab.»** → **v6.16.1** (`dd7ad72` + `b3fe009`, merge `f43fd51`) | Pedido de Nicolás tras la v6.16: tarjeta entre los KPIs de arriba de Reportes con las limpiezas del período (mismo número que «limpiadas» de la sección Supervisora; respeta fechas, hotel y trabajadora) y, en el resumen mensual, «Hab. hechas» → «Desglose hab.» (el Excel conserva «Hab. hechas»). Runbook §11.14: **sin SQL**, ZIP de 9 archivos a `app_core/` (los 3 de la versión + los seeds, scripts y `RbacService.php` de la alineación de permisos de marca `727a99e`). Smoke de Nicolás: todo verde (badge, tarjeta = sección Supervisora, «Desglose hab.»); `/api/health` 200. |
| 2026-10-05 | **Ciclo de limpieza con Cloudbeds** → **v6.17** (red `557591b`, R4/R5/R6 `3a37a53`, nocheros `dd374eb`, guarda `15a34aa`; CHANGELOG y runbook `060dcb6` + `8f1fe72`) | Arreglos del documento «Ciclo de limpieza y Cloudbeds» que no dependen de consultas en prod (R4 rechazos, R5 «Volver a limpiar» con las aprobadas por el cierre automático, R6 historial de reseteos y guarda del sync) + nochero marcado después de las 16:00 barre al tiro + aviso de marcas que vencen. Runbook §11.16: **sin SQL**, ZIP de 10 archivos a `app_core/`. Decisión de Nicolás: sale **sola**; la inspección pre-entrega (ex v6.18, ya en `main`) pasa a llamarse **v7** y espera el visto bueno de gerencia. **Precheck nuevo:** antes de subir se bajaron de prod los 9 archivos que el ZIP pisa y se compararon con `138fbfb`: contenido idéntico (5 tienen CRLF en el servidor; FileZilla en ASCII los baja con `\r\r\n` → comparar normalizando `\r`), y se armó `build/limpieza-v6161-vuelta-atras.zip`. Línea base: sync `exito`, 0 errores en 24 h. Subido ~19:10, fuera de 15:45–16:05. Smoke: badge **v6.17** (Nicolás), aviso nuevo «2 marcas de nochero vencen hoy» (INN 307 y 407) en la campanita, `/api/health` 200 (19:12). La primera sincronización tras el deploy (id 11213, 19:10:03) salió `exito` en la misma pasada del cron que el aviso de nocheros (19:10:01), o sea, ya con el código nuevo. **Verificado el 06/10** con la consulta de §11.16 (Nicolás): el cierre de las 15:50 pasó **44** piezas de `completada_pendiente_auditoria` a `aprobada_automatica` y el barrido de las 16:00 mandó **53** nocheros a sucia (23 `aprobada` + 30 `aprobada_automatica`). Salió una fila más, a las 18:10: la **802 del 1 Sur** (no es nochero), limpiada 10:42–11:19 y aprobada 12:36, volvió a sucia por el sync con ocupación `turnover`. Es un caso **R1**, que la v6.17 no trae (no es regresión; por diseño levanta la alerta «Habitación 802 volvió a sucia»), y el tercer día seguido con uno (04 y 05/10 también). Con eso se borró el ZIP de vuelta atrás. |
| 2026-10-07 | **Preasignaciones + rescate de la auditoría del 07/10** → **v6.17.1 + v6.17.2** (v6.17.1 `14335e8` + `17a268a`; v6.17.2 `733b1af` + `59786d3` + `f3f6e66`; CHANGELOG fechado y runbook `8dc4df6`) | Deploy combinado (decisión de Nicolás). **v6.17.1** (§11.17): las áreas comunes preasignadas pasan a sucia al llegar el día (preasignar un área es un pedido firme de limpieza; de 31 entre el 07/09 y el 06/10 solo una se había limpiado), las habitaciones preasignadas que amanecen «aprobada automática» salen de la cola con aviso, y «Marcar sucia» acepta las aprobadas por el sistema. **v6.17.2** (§11.18): lo útil de la auditoría de código de una sesión en la nube (rama `ccr-d58d9709-6vgn0f`, sin la v7 y sin sus cambios de KPIs, la limpieza «interrumpida», el reparto por hotel ni la cola offline), con las correcciones de la revisión. Sin SQL. **Antes de subir:** consultas de permisos de §11.18 (todo en orden: `notificaciones.ver` en todos los roles, `disponibilidad.notificar_supervisora` en Trabajador, Apoyo y Admin, `usuarios.asignar_rol` ya en Supervisora, el correo de las 23:50 le llega a las mismas personas) y precheck: los 231 archivos de `src/`, `views/` y `scripts/` y el `CHANGELOG.md` bajados de prod, idénticos a `eb3f7d2`. ZIP de 47 archivos a `app_core/` y `build/limpieza-v617-vuelta-atras.zip` de respaldo. Subido el 07/10 antes de las 08:00. Smoke: badge **v6.17.2** (Nicolás), `/api/health` 200 con `checks.esquema.ok: true` y `/login` 200 (07:59). Alertas activas al subir: 48 `trabajador_en_riesgo` (las de días anteriores las cierra el primer recálculo), 47 `ticket_nuevo` desde el 29/09, 12 `aprobacion_deshecha` desde el 06/10 18:10 y 1 de inventario. |
| 2026-10-07 | **Tarjeta y cierre del día de las áreas comunes** → **v6.18** (feat `fa01cc6`, docs `12a051b`, número y CHANGELOG fechado `35d5ed3`; rama `v6.18-areas-comunes`, desde `v6.17.2-rescate`) | Pedido de jefatura del mismo día. La tarjeta de Áreas comunes pasa a ser la ficha de Habitaciones (franja de estado con los textos y colores de las habitaciones; sin asignación hoy, sin franja, salvo en progreso, por inspeccionar o rechazada) y la pasada de la noche del cierre de día cierra también el día de las áreas (la que queda en progreso sigue mañana primera en la cola de la misma persona; campanita a quienes tienen `espacios.pedir_limpieza` por esas y por las rechazadas sin resolver). Se armó como v6.17.3; **Nicolás decidió publicarla como v6.18** (en `main` la fila «v6.18 · sin publicar» de la inspección pre-entrega pasa a v7 al integrar). Runbook §11.19: **sin SQL**, sin cambios en los cron, ZIP de 7 archivos a `app_core/` (`build/limpieza-v618-delta.zip`, idénticos a `35d5ed3`; el primer armado salió con CRLF por `core.autocrlf` y se rehízo con `git -c core.autocrlf=false archive`) y `build/limpieza-v6172-vuelta-atras.zip`. Subido el 07/10 en la tarde. Smoke (Nicolás): badge **v6.18** y franjas funcionando en producción (PENDIENTE sale roja: es el color de `sucia` configurado en Ajustes → Colores, el mismo de las habitaciones). Consulta B antes del primer cierre: 3 áreas en progreso del 07/10 (Pasillo 300 Atan, Pasillo 700 Atan y Piscina Atan Inn), las 3 personas con turno el 08/10; COSTURA en progreso desde el 06/10 (no se arrastra: hay que ver si se terminó); ninguna rechazada. **Primer cierre verificado el 08/10:** solo se arrastró la Piscina Atan Inn (Rafael, que la terminó el 08/10 a las 06:17) y la campanita les llegó a 8 personas; el Pasillo 700 lo terminó Limberg el 07/10, y el Pasillo 300 no se arrastró porque su limpieza (Elvira) quedó sin asignación vigente cuando un Admin se lo pasó a Judith. El arrastre lo reemplazó la v6.19 ese mismo día. |
| 2026-10-08 | **Limpiezas sin terminar y menú ⋮ de áreas** → **v6.19** (feat `dd22c1a`, docs `f1740d4`, CHANGELOG fechado `8774c47`, armado del ZIP `97f967f`; rama `v6.19-cierre-sin-terminar`, desde `1e612b4`) | Audio de la supervisora (área «en progreso» desde el día anterior, sin botones) y diagnóstico en prod: 17 de 626 limpiezas de áreas a medias desde el 14/09, 16 con todo marcado en menos de 20 s (los 3 minutos mínimos). **Decisión de Nicolás:** en la pasada de la noche toda limpieza sin terminar (habitaciones y áreas, de cualquier día) se termina y la pieza queda aprobada, pero quien no apretó «terminar» no recibe créditos (sí le cuenta como asignada); campanita a las supervisoras; menú ⋮ («Marcar limpia» / «Marcar sucia») en Áreas comunes. Runbook §11.21. **SQL corrido antes del ZIP** (columna `limpieza_ejecuciones_checklist.cerrada_por_sistema`). **Dos errores del armado:** el primer ZIP salió con la fila «sin publicar» y con las rutas `limpieza/…` sin `app_core/`; extraído en `public_html/`, quedó en el docroot y prod siguió en la v6.18 (sin ⋮ y con el badge viejo). Se rearmó con la fecha y con `limpieza/app_core/…` (10 archivos, idénticos a `8774c47`) y `build/limpieza-v619-vuelta-atras.zip`. Subido el 08/10 ~17:15. Smoke: botón ⋮ en Áreas comunes (Nicolás) y `/api/health` 200 con `checks.esquema.ok: true` (17:19). **Primer cierre verificado el 09/10** (§11.21): a las 23:55 del 08/10 cerró 42 limpiezas sin terminar (41 solo se cerraron porque la pieza ya había seguido su ciclo y 1 pieza quedó aprobada), la campanita `cerradas_sin_terminar` llegó a 8 personas (esa primera noche dice «el 08/10» también para las colgadas viejas, como COSTURA) y a la mañana no quedaba ninguna limpieza en progreso de días anteriores. **Docroot limpio** (captura de Nicolás del 09/10): ya no están los archivos sueltos de las dos primeras subidas (`CHANGELOG.md`, `docs/`, `scripts/`, `src/`, `views/`); en `public_html/limpieza/` quedan solo `app_core/`, `assets/`, `cgi-bin/`, `.htaccess`, `index.php`, `offline.html` y `sw.js`. |
| 2026-10-08 | **Turnover y llegadas sobre piezas aprobadas** → **v6.20** (feat `5d24c95`, docs y CHANGELOG fechado `6b825bf`; rama `v6.20-turnover`, desde `fdd661c`) | La supervisora contó que las habitaciones aprobadas vuelven solas a la cola de la trabajadora cuando llega el huésped: causa **R1** del documento «Ciclo de limpieza y Cloudbeds». Al terminar cada limpieza queda anotada en el historial la ocupación que veía Cloudbeds; un turnover limpiado con la pieza vacía ya no vuelve a la cola cuando llega el huésped nuevo, y **por decisión de Nicolás** una pieza aprobada un día anterior que recibe un huésped hoy queda aprobada hasta el aseo de mañana (si Recepción la marca sucia antes de que llegue, se respeta). Nunca se conserva una rechazada ni una cerrada por el cierre de la noche sin terminar. Runbook §11.22: **sin SQL**, ZIP de 3 archivos con las rutas bajo `limpieza/app_core/` (`build/limpieza-v620-delta.zip`, idénticos a `6b825bf`) y `build/limpieza-v620-vuelta-atras.zip`. La Q2 (¿Cloudbeds marca vacía la pieza entre huéspedes?) no se alcanzó a correr antes: se sube igual porque sin ese dato todo sigue como antes. Subido el 08/10 ~18:05. Smoke: badge **v6.20** (Nicolás) y `/api/health` 200 con `checks.esquema.ok: true` (18:07). **Verificación parcial el 09/10** (§11.22): las limpiezas terminadas después del deploy guardan la ocupación que veía Cloudbeds (en habitaciones; las áreas comunes no tienen ese dato); hasta las 10 h el sync conservó 10 aprobaciones con el motivo de antes (`aprobada_hoy_ocupada`) y ninguna con los nuevos, y las 3 que volvieron a la cola (706 y 104 en turnover, 401 en check-out) se habían limpiado el 08/10 antes del deploy, sin anotación, así que vuelven por diseño. **Verificada el 10/10** (§11.22): la regla del turnover conservó 2 aprobaciones el 09/10 y 13 el 10/10 (con eso la Q2 queda respondida: Cloudbeds sí marca vacía la pieza entre huéspedes, el plan B de R1 no hace falta); el 10/10 solo volvió a la cola la 409, por un check-in que Recepción hizo y deshizo en Cloudbeds (07:44 → 07:48), no por un error de la app. La regla de la llegada sobre una aprobación anterior todavía no se dio. |
| 2026-10-09 | **Motivo del rechazo en la re-limpieza + borde por hotel** → **v6.21** (borde `f33900c`, feat `f48ffeb`, CHANGELOG fechado `fea3544`; rama `v6.21-motivo-rechazo`, desde `62d4952`) | Pedido de Nicolás: al volver a limpiar una pieza rechazada, arriba del checklist el motivo que escribió la supervisora (con su nombre) y en rojo los ítems que ella desmarcó; antes el motivo solo iba en el texto de la campanita y quien recibía la pieza reasignada nunca lo veía. **Decisiones de Nicolás:** solo en la re-limpieza del mismo día y franja (un rechazo de ayer no se muestra), y una sola versión con el arreglo del borde por hotel (que se había armado como v6.18.1 y v6.20.1, §11.20). Runbook §11.23: **sin SQL**, ZIP de 5 archivos (`custom.css` al docroot y a `app_core/public/assets/css/`, `ChecklistService.php`, `habitacion-detalle.php`, `CHANGELOG.md`; `build/limpieza-v621-delta.zip`, idénticos a `fea3544`) y `build/limpieza-v621-vuelta-atras.zip` (los mismos en `62d4952`). Subido el 09/10 ~08:20 (de noche en Australia). **El precheck no se comparó:** los archivos bajados de prod se borraron antes; el riesgo es bajo porque prod quedó en `62d4952` el día anterior. Smoke: `/api/health` 200, el `custom.css` del docroot ya trae el `!important` y la captura de Áreas comunes en prod muestra el borde de color por hotel. **Versión confirmada el 09/10:** Ajustes → Versiones muestra la v6.21 del 09/10/2026 «En uso» (captura de Nicolás). **Pendiente:** ver la primera re-limpieza real con el motivo arriba. |
| 2026-10-10 | **Lo aprobado hoy queda limpio** → **v6.22** (feat `b362eeb`, CHANGELOG fechado `ee2913d`; rama `v6.22-limpiada-hoy`, desde `4ce3c5c`) | Origen: la 409 de Atankalama volvió a la cola ya limpia porque Recepción hizo y deshizo un check-in en Cloudbeds (07:44 → 07:48), diagnóstico en §11.22. **Decisión de Nicolás:** si una pieza se aprobó hoy, queda limpia hasta mañana aunque Cloudbeds la marque sucia (también la marca manual), en silencio y sin escribirle a Cloudbeds; **única excepción:** el aseo diario hecho con un huésped alojado cuyo huésped se va ese mismo día vuelve a la cola para la limpieza de salida. El sync deja de levantar la alerta `aprobacion_deshecha`. Runbook §11.24: **sin SQL**, ZIP de 3 archivos con las rutas bajo `limpieza/app_core/` (`CloudbedsSyncService.php`, `HabitacionService.php`, `CHANGELOG.md`; `build/limpieza-v622-delta.zip`, idénticos a `ee2913d`) y `build/limpieza-v622-vuelta-atras.zip` (los mismos en `4ce3c5c`). Suite 689 OK. Subido el 10/10 ~17:50. Smoke: badge **v6.22** (Nicolás) y `/api/health` 200 con `checks.esquema.ok: true` (17:52). **Verificada el 11/10** (§11.24, Nicolás, ~18:50): desde las 21:00 del 10/10 el sync conservó **7** piezas con el motivo `aprobada_hoy` y no hubo ninguna «aprobación deshecha» (prod no corre el código de antes). |
| 2026-10-10 | **Inspección pre-entrega + Re-limpiar + calidad de la supervisora** → **v7** (feat `57ec634` y `811fb5a` del 05/10, texto de Ajustes `130618f`, calidad `9db8a84`, CHANGELOG fechado y runbook `cf03ce9`; en `main`) | Pedido de gerencia del 04/10; **visto bueno de jefatura y gerencia el 10/10, tal cual** (flujo, «solo avisar» al partir, 8 motivos). Fórmula de gerencia para la calidad de la supervisora: (aprobadas − rechazadas) ÷ las que Recepción revisó, mínimo 0 % (columna «Calidad»). Runbook §11.15. **Precheck:** la consulta de quién se queda sin «Inicio» dio 10 personas, todas de Recepción (8 también Trabajador: hoy ya las mandaba a Habitaciones). **SQL antes del ZIP** (§11.15): 2 tablas, `registrar` → Admin y Recepción, `configurar` → Admin y Supervisora, `gestionar_edificios` → Admin y Supervisora (ningún otro rol tenía `ver_todas`), 8 motivos. ZIP de 40 archivos (11 nuevos) a `app_core/` (`build/limpieza-v7-delta.zip`, idénticos a `cf03ce9`) y `build/limpieza-v7-vuelta-atras.zip` (los 29 que pisa, en `5b70ff8`). Subido el 10/10 ~18:58. Smoke: `/api/health` 200 con `checks.esquema.ok: true` (18:59), badge **v7** y Recepción entra directo a Habitaciones sin «Inicio» (Nicolás). **Pendiente:** el NO con foto en producción (lo hace alguien del hotel con el video de capacitación) y borrar después esos registros de prueba. |
| 2026-10-10 | **Calidad solo con la pieza aprobada y producción de Recepción** → **v7.1** (feat `aa917ab`, CHANGELOG fechado `4d5a48d`; rama `v7.1-calidad-produccion`, desde `cf03ce9`) | Pedido de Nicolás del mismo día: a la supervisora solo le cuentan los SÍ/NO hechos con la pieza Aprobada o Aprobada c/obs. (corrige también lo ya registrado) y nueva producción por recepcionista, una por limpieza (tabla «Por recepcionista» en Reportes y pestaña «Recepción» del Excel). Runbook §11.25: **sin SQL**, ZIP de 5 archivos (`build/limpieza-v71-delta.zip`, idénticos a `4d5a48d`) y `build/limpieza-v71-vuelta-atras.zip` (los 5 en `cf03ce9`). Subido el 10/10 ~20:00. Smoke: tabla «Por recepcionista» en Reportes y pestaña «Recepción» en el Excel (capturas de Nicolás, 20:02), `/api/health` 200 con `checks.esquema.ok: true` (20:03). |
| 2026-10-10 | **Reportes en pestañas + listas de selección + mensaje a la mucama y tickets por selección** → **v7.2 + v7.3 + v7.4** en un deploy combinado (v7.2 `a595696` y `54d3b74`, v7.3 `90caa4f`, v7.4 `c5020aa`, CHANGELOG fechado y runbook `20f1273`; merge en `main` `fed2641`) | Pedidos del 10/10: Reportes en 4 pestañas (Nicolás) y, de gerencia, «sin cuadros de texto, solo selección», con las listas editables en Ajustes → Checklists y listas (permiso `listas.editar`, solo Admin). **Decisión de Nicolás:** las tres juntas, runbook §11.29. **Precheck** (~23:05): 1) vacío, 2) Supervisora y Admin, 3) 0. **SQL antes del ZIP** (§11.27 + §11.28, `build/limpieza-v74.sql`; probado antes en MariaDB 10.6 con Docker); comprobación: 6 listas (rechazo 8, reasignar 4, saltar 4, nota_recepcion 6, ticket_tipo 9, ticket_respuesta 5) y `listas.editar` solo en Admin. ZIP de 46 archivos (45 a `app_core/` y `vista-guiada.js` al docroot; `build/limpieza-v74-delta.zip`, idénticos a `main`) y `build/limpieza-v74-vuelta-atras.zip` (los 39 que pisa, en `4d5a48d`). Subido el 10/10 ~23:10. Smoke: `/api/health` 200 con `checks.esquema.ok: true` (23:12), `vista-guiada.js` del docroot ya es el nuevo, y el smoke de §11.29 OK (Nicolás). **Gotcha:** phpMyAdmin abrió la pestaña SQL parada en `information_schema` (error #1109 «Tabla desconocida»): el precheck se corrió con las tablas calificadas (`cat6852_australia.limpieza_…`) y el SQL con la base elegida en el panel izquierdo. |
| 2026-10-11 | **Motivo al cambiar de persona un área + ayuda al día + habitación de prueba** → **v7.4.1 + v7.5** en un deploy combinado (v7.4.1 `c52e0d5`, v7.5 `03c505b`, CHANGELOG fechado y runbook `d08e519`; en `main`) | v7.4.1: en Áreas comunes, «Pedir limpieza» a otra persona de un área que alguien tiene sin terminar pide el motivo de la lista «reasignar» (punto 3 aprobado por Nicolás) y tres textos de la ayuda guiada al día. v7.5 (pedido de Nicolás del 10/10): una «PRUEBA» por hotel (`habitaciones.es_prueba`, sin `cloudbeds_room_id`) que solo ve y se asigna quien tiene `habitaciones.ver_prueba` (Admin), fuera de KPIs, reparto y avisos, sin Novedades, con «Asignármela para probar». **Decisión de Nicolás:** las dos juntas, runbook §11.32. **Precheck** (~05:30): 1) 0, 2) vacío, 3) Atankalama → «Premium triple» (28), INN → «Atan Inn2 Hab Doble / Matrimonial» (24). **SQL antes del ZIP** (§11.31, `build/limpieza-v75.sql`; probado antes en MariaDB 10.6 con Docker): comprobación con dos «PRUEBA» (`aprobada`, sin roomID) y el permiso solo en Admin. ZIP de 32 archivos a `app_core/` (`build/limpieza-v75-delta.zip`, idénticos a `d08e519`) y `build/limpieza-v75-vuelta-atras.zip` (los 30 que pisa, en `fed2641`; volver atrás exige desactivar las «PRUEBA»). Subido el 11/10 ~05:38. Smoke: `/api/health` 200 con `checks.esquema.ok: true` (05:39) y el smoke de §11.32 OK (Nicolás): badge v7.5, la «PRUEBA» con su ciclo completo como Admin, ausente para una supervisora, y el motivo en «Pedir limpieza» de Áreas comunes. Los registros de esa prueba quedan (fuera de Reportes por diseño). |
| 2026-10-11 | **Preasignaciones de madrugada y asignadas justas** → **v7.5.1** (fix `cf1f1b7`, CHANGELOG fechado en el mismo commit; rama `v7.5.1-preasignaciones`, desde `c65214e`) | Origen: una supervisora avisó que lo preasignado el 10/10 para el 11/10 no estaba en la mañana. Diagnóstico (`build/diagnostico-preasignaciones-2026-10-11.sql`): `reconciliarPreasignaciones` retiró 132 de 155 preasignaciones a las 00:00 en punto (pantalla de Inicio o tablero abierta, se recargan cada minuto) con las piezas aún aprobadas de ayer; el sync las pasó a sucia 00:30–01:30. También el 28/09, 04/10 y 10/10. **Decisiones de Nicolás:** retiro de habitaciones recién desde las 06:00 (áreas a cualquier hora) y, desde los turnos del 01/10, la pieza pasada a otra persona sin empezarla no cuenta en Asignadas (rechazo igual, septiembre intacto). Runbook §11.33. Suite 789/789, PHPStan y linters OK; reproducido antes del deploy en un banco con reloj simulado (código de prod: se retiran; con el arreglo: no). Sin SQL. ZIP de 4 archivos a `app_core/` (`build/limpieza-v751-delta.zip`, idénticos a `cf1f1b7`) y `build/limpieza-v751-vuelta-atras.zip` (los mismos en `d08e519`). Subido el 11/10 ~09:45. Smoke OK (Nicolás): badge v7.5.1, `/api/health` 200 y la ayuda de «Asignadas» en Reportes. **Verificada el 12/10** (§11.33, Nicolás, ~06:05): ninguna preasignación retirada antes de las 06:00; 1 retirada a las 06:00 en punto, de 112 preasignadas para el 12/10 (las noches del 10/10 y el 11/10 fueron 127 y 132). |
| 2026-10-12 | **Tiempo mínimo por área común** → **v7.6** (feat `684e278`, CHANGELOG fechado `076433c`; rama `v7.6-minimo-areas`, desde `7b4147f`) | Pedido de Nicolás (11/10) al revisar pendientes: el mínimo de 3 min para terminar hacía esperar en las áreas chicas (08/10: 212 de 609 áreas cerraron entre 3 y 4 min, 16 quedaron marcadas sin terminar). Cada área común tiene su propio mínimo **en minutos** (`habitaciones.minimo_terminar_min`), elegido de una lista (sin mínimo, 1, 2, 3, 5, 10) al crearla o con «Editar» en su tarjeta; las existentes siguen con 3 min (`NULL`) hasta que alguien las edite; las habitaciones no cambian; lo marcado al cambiar de persona sigue partiendo de cero. Runbook §11.34. Suite 797 (1 omitido), PHPStan y linters OK; verificado en un banco como supervisora y trabajadora, escritorio y 375 px. **SQL** (`build/limpieza-v76.sql`): el primer intento del `ALTER` sin la base escrita dio #1044 (phpMyAdmin parado en `information_schema`) y no se aplicó; con `cat6852_australia.` sí (comprobación = 1). ZIP de 9 archivos a `app_core/` (`build/limpieza-v76-delta.zip`, idénticos a `076433c`) y `build/limpieza-v76-vuelta-atras.zip` (8 en `cf1f1b7`). Subido el 12/10 ~05:05. Smoke OK (Nicolás): badge v7.6, `/api/health` 200 con `esquema: ok` (05:06), tarjetas con «Mínimo 3 min para terminar» y «Editar» en 3 min. |
| 2026-10-16 | **Sábanas al irse + checklist adaptativo + mantención y cerradas desde Cloudbeds** → **v7.7 + v7.8** en un deploy combinado (v7.7 `2955c38`, v7.8 `84ca60c`, verificación con Cloudbeds real `51d5ed1`, CHANGELOG fechado `5bdb1bd`, registro `2aa0eaa`; ramas `v7.7-sabanas-adaptativo` → `v7.8-bloqueos-cloudbeds`, desde `afed222`; merge en main `d76d791`) | v7.7: «Sábanas hoy» también cuando el huésped se va hoy o hay «Cambio», y el checklist oculta el ítem de sábanas (sin créditos) cuando la limpieza no las lleva. v7.8: `getRoomBlocks` en cada sync (mantención y cerradas), franja en la tarjeta, sin asignar mientras dura y limpieza completa al terminar, con interruptores en Ajustes → Cloudbeds (solo Admin). Runbooks §11.35 + §11.36. **El ZIP se subió ANTES del SQL** (como en la v6.15.1): ~5 min con `/api/health` 503 y el sync manual 14459 fallido; con el SQL corrido (~04:25) todo volvió y ninguna pieza quedó huérfana; verificado a las 04:30 (sync 14460 `exito`, 107 del INN en mantención hasta el 18/10). **El badge siguió en v7.6:** las filas de la v7.7 y la v7.8 del `CHANGELOG.md` no terminaban en « \|» y el parser las saltaba; arreglado en `d62c23d` (el `ChangelogTest` ahora exige que toda fila «\| **v» se lea) y re-subido el `CHANGELOG.md`: badge v7.8. Smoke visual ~04:55 OK. |
| 2026-10-16 | **Comentario opcional al crear un ticket** → **v7.9** (feat `15e92d9`, CHANGELOG fechado `4a01c3c`; rama `v7.9-ticket-comentario`, desde `d62c23d`) | Pedido de gerencia del mismo día: desde la v7.4 (sin cuadros de texto) el ticket nuevo solo tenía el tipo de problema y fotos, y mantención llegaba sin saber el detalle ni qué llevar. «Reportar problema» suma «Comentario (opcional)», máx. 500, para cualquier tipo (decisiones de Nicolás: solo **al crear**, tope 500); se guarda en `tickets.descripcion` (sin comentario sigue siendo el nombre del tipo; más de 500 → 400 `COMENTARIO_MUY_LARGO`) y llega a Novedades con la descripción. En Tickets se ve bajo el título y como «Comentario» en el detalle; la descripción igual al título ya no se repite (el tipo salía dos veces desde la v7.4). Runbook §11.37. Suite 827 (1 omitido; falla solo el health de entorno porque no hay `.env` de dev), PHPStan OK; verificado en un banco como trabajadora (375 px, desde la pieza) y supervisora (tabla en escritorio y modal en claro). **Sin SQL.** ZIP de 7 archivos a `app_core/` (`build/limpieza-v79-delta.zip`, idénticos a `4a01c3c`) y `build/limpieza-v79-vuelta-atras.zip` (los 7 en `d62c23d`). Subido el 16/10 ~19:00. Smoke OK (Nicolás). |
| 2026-10-18 | **Sin tiempo mínimo para terminar ni KPIs de tiempo** → **v7.10** (feat `b7f3e53`, CHANGELOG fechado `dd8fb6c`; rama `v7.10-sin-tiempos`, desde `20332d4`) | Pedido de Nicolás del mismo día: empezó por sacar el bloqueo de tiempo a las piezas nochero y lo amplió a todas las limpiezas y a los KPIs de tiempo. Sin los 3 min para terminar (habitaciones y áreas comunes; sale el mínimo por área de la v7.6, cuya columna queda en la BD sin uso), y fuera tiempo promedio, ritmo y tiempo por auditación de Reportes y el tiempo promedio del Inicio del Admin. Decisiones de Nicolás: se mantienen las alertas predictivas, sale el tiempo por auditación. Runbook §11.38. Suite 823 (1 omitido; falla solo el health de entorno porque no hay `.env` de dev). ZIP de 12 archivos, **sin SQL**; subido ~18:45 y smoke OK (Nicolás). |
| 2026-10-18 | **Terminar la habitación sin ventana de confirmación** → **v7.10.1** (feat `468dcb1`, CHANGELOG fechado `fa5a7b6`; rama `v7.10.1-sin-confirmar`, desde `8e7c364`) | Pedido de Nicolás en el smoke de la v7.10: «Habitación terminada» ya no abre la ventana «¿Habitación terminada? … Pasará a inspección y no podrás editarla.»; termina al tiro (el botón sigue prendiéndose solo con todo lo obligatorio marcado). Runbook §11.39. ZIP de 2 archivos (`CHANGELOG.md`, `views/habitacion-detalle.php`), **sin SQL**; subido ~19:05 y smoke OK (Nicolás). |
| 2026-10-25 | **«No se pudo inspeccionar» en la inspección, «Sin inspección» en reportes** → **v7.11** (feat `e2d6bac`, CHANGELOG fechado `e925a4f`; rama `v7.11-sin-inspeccion`, desde `bb56662`) | Pedido de Nicolás del mismo día: la supervisora llega y ya hay un huésped; la pieza seguía en la bandeja y otra volvía a tocar la puerta. 4.º botón con motivo de la lista nueva «sin_inspeccion»; veredicto `sin_inspeccion`, la pieza queda `aprobada_automatica` (Clean) y cuenta como el cierre automático en los KPIs; en reportes, «Sin inspección» (pendientes al corte y columna propia en el resumen mensual). Permiso nuevo `auditoria.sin_inspeccion` (quien aprueba). Runbook §11.40. Suite 832 (1 omitido; falla solo el health de entorno). **Con SQL** (2 `MODIFY COLUMN`, lista y permiso): precheck OK, SQL ~07:05 y comprobado (2 CHECK con el valor, 2 opciones, 3 roles); ZIP de 20 archivos después; smoke OK con la PRUEBA (Nicolás). |
| 2026-10-27 | **Código listo para PHP 8.5 sin dejar de correr en 8.4** → **v7.12** (chore `dbf4c74`, revisión de seguridad `1a7f1e1`, CHANGELOG fechado `3ade90f`; directo en `main`, desde `bc7131d`) | PHP2Shell (CVE-2026-109618 / CVE-2026-109619): prod en `PHP/8.4.26`, vulnerable, y el hosting pasa a 8.5 antes del 30/10. Se sacan `curl_close()`, `imagedestroy()` y `setAccessible()` (obsoletas en 8.5, sin efecto desde 8.0); wrappers de cron con la 8.5 si existe y, si no, la 8.4 (**no subidos todavía**). Runbook §11.41; revisión de seguridad en `docs/seguridad-php2shell-2026-10.md`. Suite 832 y PHPStan iguales en 8.5.12 y 8.4 (falla solo el health de entorno). ZIP de 5 archivos, **sin SQL**; subido el 27/10 ~02:00: badge v7.12 y health 200 (Nicolás), confirmado 01:59 con `checks.esquema.ok: true` y todavía `X-Powered-By: PHP/8.4.26`. Ticket con foto en la PRUEBA OK (#287, 02:08); sync de Cloudbeds OK (`auto_cron` 18131, 02:00:02, `exito`, 0 errores). Copia a Novedades: pendiente del primer ticket real (los de la PRUEBA no van). |

> **⚠️ Gotcha crítico de la extracción (lección real 18/07/2026):** el **Extract del
> File Manager de cPanel MEZCLA carpetas: crea los archivos nuevos pero NO pisa los
> que ya existen**. Si extraés el ZIP sobre un `public_html/limpieza/` existente, los
> archivos MODIFICADOS (router, `sw.js`, vistas viejas) quedan sin actualizar y las
> features nuevas dan 404 aunque el health check dé verde (la app vieja corre bien).
> **Método correcto:** renombrar `limpieza` → `limpieza_old` (queda de rollback),
> extraer el ZIP sobre `/public_html` (carpeta `limpieza/` inexistente → todo se
> escribe fresco), copiar `.env` de `limpieza_old/app_core/` al nuevo, smokes contra
> rutas NUEVAS (no solo `/api/health`), y recién ahí borrar `limpieza_old`.
>
> **⚠️ Y las fotos de los tickets (desde v5, anotado el 27/09/2026) y de la inspección pre-entrega
> (desde la v7, en `uploads/revision-entrega/`):** viven en
> `app_core/public/uploads/`, que el ZIP trae vacío (solo `.gitkeep`), y el backup del cron
> respalda la base, no los archivos. Antes de borrar `limpieza_old`, copiar también
> `limpieza_old/app_core/public/uploads/` al nuevo `app_core/public/` y abrir un ticket viejo
> con foto para confirmar que se ve. Si se borra sin copiarlas, **las fotos se pierden para
> siempre**. (`storage/sessions/` también conviene copiarlo, para no cerrarle la sesión a todos.)

### 11.1 SQL del release "solicitudes de la empresa julio" (phpMyAdmin)

Equivalente con prefijo `limpieza_` de `scripts/migrate-add-ui-config.php` (que en
prod no se puede correr por CLI). Idempotente:

```sql
CREATE TABLE IF NOT EXISTS limpieza_ui_config (
    clave        VARCHAR(100) PRIMARY KEY,
    valor        TEXT NOT NULL,
    updated_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_by   INT,
    FOREIGN KEY (updated_by) REFERENCES limpieza_usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO limpieza_permisos (codigo, descripcion, categoria, scope)
SELECT 'apariencia.editar', 'Editar los colores de las tarjetas de la aplicación', 'Apariencia', 'global'
 WHERE NOT EXISTS (SELECT 1 FROM limpieza_permisos WHERE codigo = 'apariencia.editar');

-- OJO: el '__ALL__' de Admin se expande al sembrar — un permiso nuevo hay que
-- concedérselo explícito también a Admin, no solo a Supervisora.
INSERT INTO limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT r.id, 'apariencia.editar'
  FROM limpieza_roles r
 WHERE r.nombre IN ('Supervisora', 'Admin')
   AND NOT EXISTS (SELECT 1 FROM limpieza_rol_permisos rp
                    WHERE rp.rol_id = r.id AND rp.permiso_codigo = 'apariencia.editar');
```

No se insertan colores: sin filas en `limpieza_ui_config` la app usa los defaults
(paleta idéntica a la actual) — el deploy no cambia nada visual por sí solo.

### 11.2 SQL del release "versionado de checklists" (phpMyAdmin)

Equivalente con prefijo `limpieza_` de `scripts/migrate-add-version-checklists.php`.
Correr **antes** de extraer el ZIP. Es puramente aditiva: no toca ítems ni
ejecuciones, así que los reportes dan exactamente lo mismo antes y después.

⚠️ **No es re-corrible a ciegas.** MariaDB no acepta `ADD COLUMN IF NOT EXISTS` en
todas las versiones, y phpMyAdmin **corta la ejecución en el primer error**: si una
columna ya existiera, el `ALTER` da error 1060 y todo lo que viene después (el
backfill y el índice) **no se corre**. Si tenés que reintentar, borrá del bloque las
sentencias que ya pasaron.

```sql
ALTER TABLE limpieza_checklists_template ADD COLUMN version    INT NOT NULL DEFAULT 1;
ALTER TABLE limpieza_checklists_template ADD COLUMN raiz_id    INT NULL;
ALTER TABLE limpieza_checklists_template ADD COLUMN creado_por INT NULL;

ALTER TABLE limpieza_checklists_template
  ADD CONSTRAINT fk_checklists_template_creado_por
  FOREIGN KEY (creado_por) REFERENCES limpieza_usuarios(id) ON DELETE SET NULL;

-- Cada checklist existente es la v1 de su propia raíz.
UPDATE limpieza_checklists_template SET raiz_id = id, version = 1 WHERE raiz_id IS NULL;

-- UNIQUE (no un índice suelto): impide que dos guardados simultáneos dejen dos
-- versiones vigentes del mismo checklist. Va DESPUÉS del backfill: antes fallaría
-- por los raiz_id nulos repetidos.
CREATE UNIQUE INDEX idx_checklists_template_raiz_version
  ON limpieza_checklists_template(raiz_id, version);
```

La FK de `creado_por` no la crea el script de migración (SQLite no agrega FK por
`ALTER`), pero sí la trae el schema fresco de MariaDB: se agrega acá para que prod y
una instalación nueva no queden con esquemas distintos.

Verificación después de correrlo (debe dar una fila por checklist, todas con
`version = 1` y `raiz_id = id`):

```sql
SELECT id, raiz_id, version, activo, nombre FROM limpieza_checklists_template ORDER BY id;
```

Sin permisos nuevos: el historial reusa `checklists.ver` y el editor sigue con
`checklists.editar`.

**Smoke específico:** en Ajustes → Checklists, guardar un checklist debe mostrar el
toast «guardado como v2» y la tarjeta pasar de `v1` a `v2`; el botón **Historial**
debe listar las dos versiones (la v1 como no vigente). **No hacerlo con un checklist
real en horario de trabajo:** una limpieza en curso termina con su versión, pero las
que empiecen después usan la nueva.

> **⚠️ Que la pantalla de Checklists cargue NO prueba que este SQL haya corrido**
> (falso positivo real del 20/07/2026). La lista se arma con un `SELECT ct.*`, que
> funciona igual sin las columnas nuevas, y el badge del front dice `t.version || 1`
> → **muestra "v1" aunque el dato no exista**. Mismo error de razonamiento que dar por
> bueno un `/api/health` verde. **El chequeo que sí sirve es el botón "Historial"**:
> su consulta pide `version`, `raiz_id` y `creado_por` por nombre, así que sin la
> migración devuelve lista vacía + toast rojo. Es de solo lectura: se puede tocar en
> cualquier momento, incluso con gente limpiando.
>
> Si el código sube antes que el SQL (lo que pasó), **nada se rompe para la
> operación**: limpiar, marcar ítems, auditar, asignar y los reportes no tocan esas
> columnas. Solo quedan caídos el editor de checklists, su historial y el alta/edición
> de áreas comunes, hasta que se aplique la migración.

### 11.3 SQL del release "alerta de inventario Cloudbeds" (phpMyAdmin)

Detección automática de altas/bajas de piezas en Cloudbeds → alerta a la supervisora
con Aceptar/Rechazar (ver `docs/cloudbeds-import-inventario.md`). Dos cambios en prod:
un **tipo de alerta nuevo** (CHECK) y un **permiso nuevo**.

> **⚠️ Corregido el 27/09/2026 (v6.16).** El CHECK nunca se amplió en producción: se dio por
> inexistente por un falso negativo (ver la fila v2.4 del historial). Y ninguna de las dos vías de
> abajo servía en MariaDB: `DROP CONSTRAINT` sobre un CHECK de columna da `ERROR 1091`. El script
> ahora usa `MODIFY COLUMN` con la lista completa de `AlertaActiva::TIPOS_VALIDOS`. El fallback de
> phpMyAdmin de más abajo queda como registro histórico: **no correrlo**, usar el SQL del §11.9.

**Vía recomendada (prod tiene PHP CLI):** correr los dos, son idempotentes y no borran
nada:

```bash
/opt/alt/php84/usr/bin/php scripts/migrate-add-inventario-alerta.php   # amplía el CHECK
/opt/alt/php84/usr/bin/php scripts/init-db.php                         # sync RBAC: agrega el permiso + rol_permisos
```

`init-db.php` detecta que el schema ya está y **solo** corre el sync idempotente de
permisos (INSERT OR IGNORE); no toca datos. `migrate-add-inventario-alerta.php` es
re-corrible (si el tipo ya está, no hace nada).

**Fallback phpMyAdmin** (si no se quiere tocar la CLI). Correr **antes** de extraer el ZIP:

```sql
-- 1) Tipo de alerta nuevo: ampliar el CHECK de `tipo`. El CHECK tiene nombre
--    autogenerado; ubicalo primero (suele ser 'CONSTRAINT_1' o similar):
SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS
 WHERE CONSTRAINT_SCHEMA = DATABASE()
   AND TABLE_NAME = 'limpieza_alertas_activas'
   AND CHECK_CLAUSE LIKE '%cloudbeds_sync_failed%';

-- ...y con ese nombre (reemplazá <NOMBRE>):
ALTER TABLE limpieza_alertas_activas
  DROP CONSTRAINT `<NOMBRE>`,
  ADD  CONSTRAINT `<NOMBRE>` CHECK (tipo IN (
    'cloudbeds_sync_failed','trabajador_en_riesgo','habitacion_rechazada',
    'fin_turno_pendientes','trabajador_disponible','ticket_nuevo',
    'habitacion_saltada','inventario_cambios_pendientes'));

-- 2) Permiso nuevo + otorgarlo a Supervisora y Admin (Admin materializa __ALL__ en filas).
INSERT IGNORE INTO limpieza_permisos (codigo, descripcion, categoria, scope)
VALUES ('habitaciones.importar_inventario',
        'Aplicar altas/bajas de habitaciones detectadas en Cloudbeds', 'Cloudbeds', 'global');

INSERT IGNORE INTO limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'habitaciones.importar_inventario' FROM limpieza_roles WHERE nombre IN ('Supervisora','Admin');
```

Si el código sube antes que el SQL: la operación normal no se entera; solo que la
alerta de inventario no se puede levantar (el `INSERT` de la alerta viola el CHECK) ni
aplicar (falta el permiso → 403) hasta correr la migración.

**Smoke específico** (toca lo que cambió, no un health verde): con un usuario Supervisora,
`POST /api/inventario/rechazar` sin body debe dar **400** (`ALERTA_REQUERIDA`), no 403 —
eso prueba que el permiso llegó. Y forzar un chequeo con
`php scripts/check-inventario-cloudbeds.php --force` debe imprimir "sin cambios" o
"alerta levantada" sin error de CHECK.

### 11.4 SQL del release "checklist por tipo real + override por hotel" (phpMyAdmin)

El tipo de cada pieza pasa a ser el `roomTypeName` real de Cloudbeds (no `maxGuests`), y
se agrega el toggle "separar checklists por hotel" con override por propiedad. Ver
[checklist.md](checklist.md) §2.6 y [cloudbeds-import-inventario.md](cloudbeds-import-inventario.md).

**Un cambio de esquema** (columna `hotel_id` en `checklists_template`) + **un re-import obligatorio**.

**Vía recomendada (PHP CLI), idempotente, no borra nada:**

```bash
/opt/alt/php84/usr/bin/php scripts/migrate-add-checklist-por-hotel.php   # columna hotel_id + flag
# ⚠️ PASO CRÍTICO — re-tipar el inventario ANTES de que el cron de inventario levante alerta:
/opt/alt/php84/usr/bin/php scripts/import-inventario-cloudbeds.php --dry-run   # revisar el plan
/opt/alt/php84/usr/bin/php scripts/import-inventario-cloudbeds.php             # aplicar: re-tipa + crea tipos+checklists
```

> **Por qué el re-import es obligatorio y va primero.** El import re-tipa las piezas de los
> baldes viejos (`Singular`/`Doble/Matrimonial`/`Suite/Familiar`) a sus `roomTypeName` reales y
> crea un checklist default por cada tipo nuevo. El histórico queda intacto (cada ejecución guarda
> su `template_id` en snapshot; los reportes no agrupan por tipo). **Pero** el chequeo diario de
> inventario (`check-inventario-cloudbeds.php`) compara el tipo actual contra el de Cloudbeds: si
> el re-import no corrió, la primera corrida vería las ~150 piezas como "Cambio" y le levantaría a
> la supervisora una alerta enorme. Correr el import (aplicar) en el deploy lo evita.

**Fallback phpMyAdmin** (correr **antes** de extraer el ZIP; el re-import igual hay que correrlo por CLI o botón):

```sql
-- 1) Columna hotel_id (NULL = checklist compartido; != NULL = override de ese hotel) + índice.
ALTER TABLE limpieza_checklists_template ADD COLUMN hotel_id INT NULL;
CREATE INDEX idx_checklists_template_tipo_hotel
  ON limpieza_checklists_template (tipo_habitacion_id, hotel_id);

-- 2) Flag del toggle (default apagado = checklists compartidos).
INSERT IGNORE INTO limpieza_cloudbeds_config (clave, valor, descripcion)
VALUES ('tipos_checklist_por_hotel', '0',
        'Separar los checklists de tipo por hotel (override por propiedad)');
```

Si el código sube antes que el SQL: la app falla al leer `checklists_template` (la columna
`hotel_id` no existe todavía) — por eso el ALTER va **antes** de extraer el ZIP.

**Smoke específico** (toca lo que cambió): en incógnito, con Admin/Supervisora, entrar a
**Ajustes → Checklists**; las tarjetas deben mostrar los `roomTypeName` reales (no los 3 baldes
viejos). Activar el toggle "Separar por hotel", elegir un hotel, "Personalizar" un tipo y guardar:
la tarjeta pasa de "Usa el compartido" a mostrar el override; la vista Compartido y el otro hotel
quedan intactos. `POST /api/habitaciones/{id}/iniciar` de una pieza cualquiera no debe dar 500
`TEMPLATE_NO_ENCONTRADO`.

### 11.5 SQL del release "ficha de KPIs en Reportes" → v6.4 (phpMyAdmin)

Reportes trae la ficha completa de KPIs (`docs/kpis-sueldos.md`). **Dos cambios de datos**, ambos
**ANTES de subir el código** (`ReportesService` lee la columna nueva y el controller consulta el permiso):

1. Columna `auditoria_iniciada_at` en `ejecuciones_checklist` (inicio de la inspección → KPI «tiempo por auditación»).
2. Permiso `reportes.ver_supervisoras` (privacidad jerárquica de tiempos), concedido a los roles que
   administran la matriz (los que tienen `permisos.asignar_a_rol`), NO a las supervisoras.

**Vía recomendada (PHP CLI o cron de una sola vez, ver v2.5), idempotente:**

```bash
/opt/alt/php84/usr/bin/php scripts/migrate-add-auditoria-iniciada-at.php
/opt/alt/php84/usr/bin/php scripts/migrate-add-permiso-reportes-supervisoras.php
```

**Fallback phpMyAdmin** (equivalente, con prefijo `limpieza_`):

```sql
-- 1) Inicio de la inspección (se sobreescribe en cada apertura del detalle).
ALTER TABLE limpieza_ejecuciones_checklist ADD COLUMN IF NOT EXISTS auditoria_iniciada_at VARCHAR(30) NULL;

-- 2) Permiso nuevo + concesión a los roles administradores.
INSERT INTO limpieza_permisos (codigo, descripcion, categoria, scope)
SELECT 'reportes.ver_supervisoras',
       'Ver los KPIs y tiempos de las supervisoras en Reportes (sección Supervisora · Inspección)',
       'Reportes', 'global'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM limpieza_permisos WHERE codigo = 'reportes.ver_supervisoras');

INSERT INTO limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT DISTINCT rp.rol_id, 'reportes.ver_supervisoras'
  FROM limpieza_rol_permisos rp
 WHERE rp.permiso_codigo = 'permisos.asignar_a_rol'
   AND NOT EXISTS (SELECT 1 FROM limpieza_rol_permisos x
                    WHERE x.rol_id = rp.rol_id AND x.permiso_codigo = 'reportes.ver_supervisoras');
```

Si el código sube antes que el SQL: `GET /api/reportes/ficha` cae con 500 (columna inexistente) y
la sección de supervisoras no aparece para nadie (permiso inexistente) — por eso el SQL va **antes**.
**Sin `.env`, sin `vendor/`, sin `sw.js`/assets (no cambió ningún asset → sin bump de `CACHE_VERSION`).**

**Smoke específico:** badge home = **v6.4** (incógnito); en Reportes, con Admin, aparecen «Ficha de
KPIs · Trabajador» (columna «Asignadas») y «Supervisora · Inspección» con la tabla «Por turno»; con una
supervisora (si tuviera `reportes.ver`) NO aparece la segunda. Contraste de rutas: `GET /api/reportes/ficha`
→ 401 sin sesión (existe) vs ruta inventada → 404; `POST /api/auditoria/1/iniciar` → 401. Abrir una pieza
pendiente en Inspección y aprobarla: en Reportes, «T. por insp.» de esa inspectora deja de ser «—».

### 11.6 Release "reintegración del jefe + seguridad" → v6.5 (incluye la v6.4)

Junta en un solo deploy: la **v6.4** (ficha de KPIs, nunca desplegada), la **reintegración** de lo que el jefe
subió directo a prod entre el 16 y el 21/09, la **reposición de la v6.3** (anti-bloqueo) que esa subida revirtió,
y **arreglos de seguridad**. Detalle en el CHANGELOG (filas v6.4 y v6.5).

**0. Antes que nada — mitigación de `app_core/` (22/09, a mano en cPanel).** Si todavía no se hizo:

- en `public_html/limpieza/.htaccess`, justo debajo de `RewriteBase /limpieza/`, las reglas
  `RewriteRule (^|/)app_core(/|$) - [F,L]`, `RewriteRule (^|/)\. - [F,L]` y `RewriteRule (^|/)error_log$ - [F,L]`;
- `public_html/limpieza/app_core/.htaccess` con `RewriteEngine On` + `RewriteRule ^ - [F]` además del
  `Require all denied`;
- borrar del servidor lo que sobra: `scratch.php`, `docs/` y `.DS_Store` del docroot, y en `app_core/`:
  `.env_local` (**no** `.env`), `database/atankalama.db*` (**no** `database/seeds/`), `scripts/dryrun.log`,
  `storage/logs/fallback.log`, `error_log`.

Los dos `.htaccess` del repo (`deployment/cpanel/`) ya traen esas reglas y viajan en el delta. **Prueba:**
`https://atankalama.com/limpieza/app_core/CHANGELOG.md` debe dar **403**. **Nunca** probar abriendo la URL de un
script: eso lo ejecuta. Desde v6.5 cada script de `app_core/scripts/` además se niega a correr si lo pide la web
(guarda «solo consola»), así que la protección ya no depende solo del `.htaccess`.

**1. SQL, ANTES de subir el código** (idempotente):

1. **`tickets_asignados`** (la usa Tickets). Lo más probable es que ya exista, porque la feature del jefe está
   viva (chequeo: `SHOW TABLES LIKE 'limpieza_tickets_asignados';`). Igual correr el bloque completo: es
   idempotente, y el `INSERT IGNORE` del final completa los tickets asignados antes de la tabla (si faltan,
   se ven con «Responsable» en vez del nombre y no aparecen en «Asignados a mí»):

   ```sql
   CREATE TABLE IF NOT EXISTS limpieza_tickets_asignados (
       ticket_id    INT NOT NULL,
       usuario_id   INT NOT NULL,
       asignado_por INT NOT NULL,
       created_at   VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
       PRIMARY KEY (ticket_id, usuario_id),
       FOREIGN KEY (ticket_id) REFERENCES limpieza_tickets(id) ON DELETE CASCADE,
       FOREIGN KEY (usuario_id) REFERENCES limpieza_usuarios(id) ON DELETE CASCADE,
       FOREIGN KEY (asignado_por) REFERENCES limpieza_usuarios(id) ON DELETE RESTRICT
   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
   CREATE INDEX IF NOT EXISTS idx_tickets_asignados_usuario ON limpieza_tickets_asignados(usuario_id);
   -- Backfill: el responsable único que ya tenían los tickets.
   INSERT IGNORE INTO limpieza_tickets_asignados (ticket_id, usuario_id, asignado_por, created_at)
   SELECT id, asignado_a, levantado_por, COALESCE(asignado_at, created_at)
     FROM limpieza_tickets WHERE asignado_a IS NOT NULL;
   ```

   (Equivale a `php scripts/migrate-add-tickets-asignados.php`.)
2. **La v6.4**: la columna `auditoria_iniciada_at` y el permiso `reportes.ver_supervisoras` — el SQL de §11.5, tal
   cual.

Los scripts de migración ahora son **solo consola**: correrlos por la Terminal de cPanel o como cron de una sola
vez (ver v2.5), o usar el SQL de arriba en phpMyAdmin.

**2. Archivos.** Delta por FTP (`build/limpieza-v65-delta.zip`, armado con `scripts/zip-stage.ps1`; la lista
exacta va en el ZIP). Dos cuidados:

- `app.js` y `custom.css` van a **las dos copias**: la del docroot (`assets/…`, la que se sirve) **y**
  `app_core/public/assets/…`. El `?v=` de cache-busting sale de la fecha de la copia de `app_core`: si solo se sube
  la del docroot, el `?v=` no cambia y los celulares siguen con la versión vieja cacheada. Con eso **no** hace falta
  subir `CACHE_VERSION` del `sw.js`.
- Limpieza opcional en `app_core/public/`: `assets/js/cola-offline.js` (la cola offline a medio desplegar del jefe;
  ya nadie la carga).

Sin `.env`, sin `vendor/`.

**3. Smoke específico:**

- badge home = **v6.5** (incógnito) y `app_core/CHANGELOG.md` → 403;
- Tickets: asignar un ticket a dos trabajadores y que **el segundo** pueda marcarlo resuelto; «Tomar» un ticket
  sin dueño lo deja «En progreso»;
- Inspección: un área común terminada aparece **una sola vez** y sigue ahí después de 5 minutos (refresco
  automático);
- Reportes: aparece la ficha de KPIs (§11.5);
- Ajustes → Usuarios: el último administrador tiene deshabilitados Desactivar y quitar el rol (anti-bloqueo de
  vuelta).

### 11.7 Release "habitación actual + piezas en progreso" → v6.7 (desplegado el 22/09/2026)

Dos cambios (detalle en la fila v6.7 del CHANGELOG):

- **Arreglo de la «habitación actual» del trabajador:** siempre es la que tiene en curso. Antes quedaba
  trabado si le rechazaban una pieza mientras limpiaba otra. No lleva SQL.
- **Permiso nuevo `asignaciones.mover_en_progreso`:** reasignar o quitar una pieza en progreso queda
  solo para Admin. La supervisora la ve con candado.

**Delta:** se calcula contra el **último deploy confirmado** en la tabla de arriba. Si la v6.6 (RUT en
los buscadores) no alcanzó a subirse, su archivo (`views/componentes/modal-cambiar-password.php`)
va en este mismo delta.

**1. Permiso, ANTES de subir el código** (idempotente). Por la Terminal de cPanel o como cron de una
sola vez (ver v2.5):

```bash
/opt/alt/php84/usr/bin/php scripts/migrate-add-permiso-mover-en-progreso.php
```

O el equivalente en phpMyAdmin, con el mismo patrón de §11.5:

```sql
INSERT INTO limpieza_permisos (codigo, descripcion, categoria, scope)
SELECT 'asignaciones.mover_en_progreso',
       'Reasignar o quitar habitaciones que están en progreso (el trabajador pierde lo avanzado)',
       'Asignaciones', 'global'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM limpieza_permisos WHERE codigo = 'asignaciones.mover_en_progreso');

INSERT INTO limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT DISTINCT rp.rol_id, 'asignaciones.mover_en_progreso'
  FROM limpieza_rol_permisos rp
 WHERE rp.permiso_codigo = 'permisos.asignar_a_rol'
   AND NOT EXISTS (SELECT 1 FROM limpieza_rol_permisos x
                    WHERE x.rol_id = rp.rol_id AND x.permiso_codigo = 'asignaciones.mover_en_progreso');
```

Se concede a los roles que administran la matriz (`permisos.asignar_a_rol`), igual que el de la v6.4.
Si el código sube antes que el SQL, nadie tiene el permiso: tampoco el Admin puede mover una pieza en
progreso hasta correrlo. Falla hacia el lado seguro.

**2. Archivos**, todos a `app_core/`:

- `src/Services/AsignacionService.php`, `src/Services/EspacioService.php` y
  `src/Services/Copilot/CopilotToolExecutor.php`;
- `src/Controllers/AsignacionesController.php`, `src/Controllers/EspaciosController.php` y
  `src/Controllers/HomeController.php`;
- `views/asignaciones.php`, `views/home-supervisora.php` y `views/componentes/candado-en-progreso.php`
  (nuevo);
- `database/seeds/permisos.php` y `scripts/migrate-add-permiso-mover-en-progreso.php` (nuevo);
- `CHANGELOG.md`.

No cambia ningún asset (`sw.js`, `app.js`, `custom.css`), así que no hay que subir `CACHE_VERSION`. Sin
`.env` y sin `vendor/`.

**3. Smoke específico** (con las piezas de test, nunca con una real):

- badge home = **v6.7** (incógnito);
- **como Supervisora:** en Asignaciones, una pieza en progreso muestra el candado y el aviso, sin
  botones, y en el Tablero no se arrastra. En «Reasignar carga» del Inicio sale deshabilitada;
- **como Admin:** la misma pieza tiene Reasignar/Quitar y pide confirmación. Cancelar para no moverla;
- **como Trabajador:** con una pieza en curso, rechazar en Inspección otra que ya había terminado. El
  Inicio debe seguir mostrando la que está limpiando.

### 11.8 Release "tickets que confirman + huéspedes en la pieza" → v6.14

Dos cambios (detalle en la fila v6.14 del CHANGELOG): el formulario «Reportar problema» funciona desde
la pieza y el Inicio y confirma el envío, y el sync lee cuántos huéspedes hay en cada pieza
(`getReservations`) para mostrarlo en el Inicio del trabajador y en Inspección.

**1. SQL, ANTES de subir el código.** El sync escribe las dos columnas nuevas en cada corrida: si el
código llega primero, el UPDATE falla y **se corta el sync de limpieza entero** (alerta P0), no solo el
número de huéspedes. Idempotente, en phpMyAdmin:

```sql
ALTER TABLE limpieza_habitaciones
  ADD COLUMN IF NOT EXISTS cb_huespedes INT NULL,
  ADD COLUMN IF NOT EXISTS cb_huespedes_llegan INT NULL;
```

(o `scripts/migrate-add-cantidad-huespedes.php` por la Terminal o un cron de una sola vez). Las
columnas quedan en null hasta la siguiente sincronización (≤ 30 min, o «Actualizar ahora»).

**2. Archivos** (`build/limpieza-v614-delta.zip`, estructura `limpieza/…`):

- a `app_core/`: `src/Services/{CloudbedsClient,CloudbedsSyncService,HabitacionService,AsignacionService,AuditoriaService}.php`,
  `src/Controllers/HomeController.php`, `views/{home-trabajador,habitacion-detalle,auditoria-bandeja}.php`,
  `views/componentes/modal-ticket-nuevo.php`, `views/recursos/componentes/modal-ticket-nuevo.js`,
  `views/recursos/tickets/tickets.js`, `scripts/migrate-add-cantidad-huespedes.php` (nuevo),
  `docs/database-schema.sql` y `docs/database-schema.mariadb.sql` (los lee el verificador de esquema)
  y `CHANGELOG.md`;
- `public/assets/js/app.js` a **las dos copias**: `limpieza/assets/js/app.js` (docroot, la que ve el
  navegador) y `limpieza/app_core/public/assets/js/app.js` (de donde sale el `?v=`).

Sin `sw.js`, así que sin bump de `CACHE_VERSION`. Sin `.env` ni `vendor/`.

**3. Smoke específico:**

- badge **v6.14** (incógnito) y `/api/health` **200 con `checks.esquema.ok: true`** (503 = faltó el SQL);
- **como Trabajador:** «Reportar un problema» desde una pieza abre con el hotel y la pieza cargados, y
  el botón se habilita al escribir (no hace falta enviarlo; si se envía uno de prueba, cerrarlo después);
- tras la siguiente sincronización: el Inicio del trabajador muestra el recuadro de huéspedes y la lista
  de Inspección muestra «N personas» al lado del código de camas en las piezas ocupadas.

### 11.9 Release "aprobación deshecha + CHECK de alertas + app_core/public cerrado" → v6.16

> **04/10/2026: no se sube sola.** Va dentro del deploy combinado **v6.16** (§11.13), que manda en el
> orden y en la lista de archivos. Esta sección queda como detalle de su parte.
>
> **Renumerada el 30/09/2026:** se armó como v6.15, pero el delta de KPIs (§11.10) pasó adelante
> por urgencia y tomó ese número. Se sube **después** de la v6.15; no comparten archivos.

Cierra dos pendientes del incidente del 23/09 (`docs/incidente-2026-09-23.md`, §5) y uno de la v6.12:

- **La alerta `aprobacion_deshecha` nunca se pudo guardar.** La base se creó el 07/07 con un CHECK en
  `limpieza_alertas_activas.tipo` de 7 tipos; `aprobacion_deshecha` (v6.10) e `inventario_cambios_pendientes`
  (v2.4) no están. Cada intento falla con `SQLSTATE[23000]` (≈140 por día del 24 al 27/09). Y como la
  alerta se levantaba por **cualquier** pieza que volvía a sucia —incluido el ciclo normal de cada mañana—,
  arreglar solo el CHECK le habría llenado el Inicio a la supervisora. El código nuevo alerta solo cuando
  se deshace una aprobación **de hoy**, y la resuelve solo cuando la pieza vuelve a quedar aprobada.
- **El verificador de esquema (§7.1) ahora compara también las listas de los CHECK**: este desfase lo
  habría marcado el día del deploy de la v6.10.
- **`app_core/public/` deja de servirse por web**: lleva el `.htaccess` de bloqueo en vez del de
  desarrollo (ver §10).

**0. Pre-chequeo, antes de subir nada (solo lee).** Correr `build/precheck-checks-prod.sql` en
phpMyAdmin con la base `cat6852_australia` seleccionada. **Esperado: 2 filas**, las dos de
`limpieza_alertas_activas.tipo` (`aprobacion_deshecha` e `inventario_cambios_pendientes`). Si sale otra
fila, avisar antes de seguir: el health quedaría en 503 hasta ampliar también esa lista. El archivo lo
genera el parser del verificador (está en `build/`, que no se versiona).

**1. Código PRIMERO — al revés que siempre.** El SQL es lo que deja guardar la alerta: con el código
viejo arriba, la prendería ~140 veces por día. Archivos (`build/limpieza-v616-delta.zip`, estructura
`limpieza/…`), todos a `app_core/`:

- `src/Models/Habitacion.php`, `src/Services/{CloudbedsSyncService,HabitacionService,EsquemaService,HomeService}.php`;
- `views/home-admin.php` (la tarjeta de Salud del sistema muestra los CHECK);
- `scripts/verificar-esquema.php`, `scripts/migrate-add-inventario-alerta.php` (ahora con `MODIFY
  COLUMN`, ver §11.3) y `scripts/build-cpanel-zip.php` (este último solo corre en local; va para que
  `app_core/scripts/` no quede distinto del repo);
- **`public/.htaccess` de bloqueo** → `limpieza/app_core/public/.htaccess` (es una copia de
  `deployment/cpanel/app_core/.htaccess`, **no** el `public/.htaccess` del repo);
- `CHANGELOG.md` (con la v6.16 fechada; la fecha de la v6.14 corregida a 26/09 ya subió con la v6.15).

Sin estáticos (nada al docroot), sin `sw.js`, sin `.env` ni `vendor/`.

Apenas sube el código, `/api/health` pasa a **503** con «Faltan migraciones: 1 elemento(s)». **Es lo
esperado**: es el verificador nuevo viendo el CHECK. Inicio → Salud del sistema lo detalla: «Valor que la
base rechaza: alertas_activas.tipo: 'inventario_cambios_pendientes', 'aprobacion_deshecha'».

**2. SQL, inmediatamente después** (phpMyAdmin, base `cat6852_australia` seleccionada):

```sql
ALTER TABLE limpieza_alertas_activas
  MODIFY COLUMN tipo VARCHAR(40) NOT NULL CHECK (tipo IN (
    'cloudbeds_sync_failed', 'trabajador_en_riesgo', 'habitacion_rechazada',
    'fin_turno_pendientes', 'trabajador_disponible', 'ticket_nuevo', 'habitacion_saltada',
    'inventario_cambios_pendientes', 'aprobacion_deshecha'));
```

Probado el 27/09/2026 en MariaDB 10.6 y 10.11 con el dump que creó la base de producción: reproduce el
`ERROR 4025 (23000)` antes, lo corrige después, conserva las filas, la FK a `limpieza_hoteles` y los 4
índices, y se puede correr dos veces. **No usar `DROP CONSTRAINT tipo`**: MariaDB no deja borrar por
nombre un CHECK declarado en la columna (`ERROR 1091`), así que ninguna de las dos vías del §11.3
habría funcionado. Alternativa por consola (cron de una sola vez, como en la v2.5):
`scripts/migrate-add-inventario-alerta.php`, que hace el mismo `MODIFY COLUMN`, avisa si queda algún
tipo rechazado y no hace nada si ya están todos.

**3. Smoke específico:**

- `/api/health` **200 con `checks.esquema.ok: true`** (si sigue en 503, mirar Salud del sistema);
- badge **v6.16** (incógnito), `/login` 200;
- `app_core/public/assets/js/app.js` → **403** (antes 200) y `app_core/public/index.php` → **403**;
- una foto de ticket se sigue viendo (las sirve PHP por `/uploads/…`, no ese directorio);
- **al día siguiente**, en phpMyAdmin: pocas alertas por día, y resueltas solas.

```sql
SELECT LEFT(levantada_at, 10) AS dia_utc, COUNT(*) AS levantadas, SUM(resuelta_at IS NOT NULL) AS resueltas
  FROM limpieza_bitacora_alertas
 WHERE tipo = 'aprobacion_deshecha'
 GROUP BY dia_utc
 ORDER BY dia_utc;
```

Efecto colateral bueno: el aviso de altas y bajas de piezas en Cloudbeds (v2.4) también empieza a
funcionar. Si hoy hay diferencias entre Cloudbeds y la app, en el siguiente chequeo diario le aparece a la
supervisora con Aceptar/Rechazar.

### 11.10 Release "Reportes coherente" → v6.15 (solo KPIs, sube ANTES que la v6.16)

Pedido urgente de Nicolás (30/09/2026) tras revisar si los KPIs se guardan y se ven bien:

- **Los filtros de Reportes nunca se aplicaron** (desde que existe el módulo, 25/04): el controlador los
  leía con `Request::input()`, que solo mira el cuerpo, y en un GET van en la URL. La pantalla mostraba el
  rango elegido pero los números —y los 4 CSV— eran siempre de hoy / del mes en curso / de ambos hoteles.
- **Una sola definición en toda la pestaña**: las tarjetas, el detalle por trabajadora, el resumen mensual
  y su CSV (el «CRÉDITOS TOTAL» de sueldos) salen de la ficha. Antes el resumen mensual no aplicaba la
  escalera 100/50/0 y contaba piezas distintas en vez de limpiezas; el rechazo del equipo metía el cierre
  automático en el total; la «Eficiencia» de arriba era otra fórmula.
- La 2ª limpieza del día sobre la misma asignación (nochero, turnover) cuenta como otra pieza asignada; el
  atajo «Marcar limpia» no cuenta como trabajo de la supervisora; «pendientes al corte» ya no da por
  inspeccionado lo que aprobó el cierre automático (R5); los errores se ven como errores.

**Sin SQL, sin estáticos, sin `sw.js`, sin `.env` ni `vendor/`.** No toca ningún archivo de la v6.16
(verificado con `git diff` contra lo que corre en prod), así que se puede subir sola. Archivos
(`build/limpieza-v615-delta.zip`, estructura `limpieza/…`), todos a `app_core/`:

- `src/Controllers/ReportesController.php`, `src/Services/ReportesService.php`;
- `src/Services/EmailService.php` (el correo diario de pendientes usa los mismos textos);
- `src/Support/Tours.php` (textos de ayuda del resumen mensual y de pendientes);
- `views/reportes.php`;
- `CHANGELOG.md` (v6.15 fechada; la v6.16 figura «sin publicar» y el badge la ignora).

**Smoke específico:**

- badge **v6.15** (incógnito), `/api/health` 200, `/login` 200, `app_core/src/Services/ReportesService.php` → 403;
- en Reportes, «Últimos 30 días»: el subtítulo y los números cambian (antes quedaban en los de hoy);
  «Tasa de rechazo» de arriba = «Rechazo de la sección»; créditos de arriba = suma de la ficha = resumen
  mensual del mes;
- «Exportar» del resumen mensual con el mes anterior: el archivo trae ese mes (antes, el mes en curso).

### 11.11 Release "jornada + días trabajados + bono de aseo" → v6.15.1

> **Hotfix sobre la v6.15** (decisión de Nicolás, 01/10/2026): sube **antes** que la v6.16 (§11.9), que sigue
> «sin publicar» en el CHANGELOG y el badge ignora. No comparten archivos de código.
>
> **Desplegado el 01/10/2026** (ver la fila del historial). El SQL se corrió **después** del código y
> Usuarios/Reportes estuvieron caídos hasta correrlo: respetar el orden de abajo.

Pedido de Nicolás (30/09/2026): en Usuarios se asigna la **jornada** (tiempo completo / parcial) y las
tres tablas de trabajadores de Reportes (detalle por trabajadora, ficha de KPIs, resumen mensual) y sus
CSV suman **Días trabajados** (días con al menos una pieza asignada) y la jornada junto al nombre.
Definición en `docs/kpis-sueldos.md` (KPI 1.4 y «Jornada»).

Además (01/10/2026) el resumen mensual calcula el **bono de aseo de RRHH** (planilla «KPI ASEO»,
`docs/kpis-sueldos.md`); su único dato manual es el **corte hab./día**, editable junto al título y
guardado por mes en `alertas_config` (sin tabla nueva).

**Dos cambios de datos, ANTES de subir el código:**

1. Columna nullable `jornada` en `usuarios`. Sin backfill (NULL = «sin definir»). Si el código sube antes:
   Usuarios y Reportes caen con 500 (columna inexistente); el login no se cae (`UsuarioService::hidratar`
   tolera la columna ausente).
2. Permiso `reportes.editar_corte`, concedido a los roles que administran la matriz (`permisos.asignar_a_rol`).
   Si falta: nadie puede cambiar el corte (se usa 18) y Salud del sistema marca el permiso faltante.

**Vía recomendada (PHP CLI o cron de una sola vez, ver v2.5), idempotente:**

```bash
/opt/alt/php84/usr/bin/php scripts/migrate-add-jornada.php
/opt/alt/php84/usr/bin/php scripts/migrate-add-permiso-reportes-editar-corte.php
```

**Fallback phpMyAdmin** (equivalente, con prefijo `limpieza_`):

```sql
-- 1) Jornada del usuario.
ALTER TABLE limpieza_usuarios ADD COLUMN IF NOT EXISTS jornada VARCHAR(10) NULL;

-- 2) Permiso nuevo + concesión a los roles administradores.
INSERT INTO limpieza_permisos (codigo, descripcion, categoria, scope)
SELECT 'reportes.editar_corte',
       'Editar el corte de habitaciones diarias del bono de aseo (Reportes → Resumen mensual)',
       'Reportes', 'global'
  FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM limpieza_permisos WHERE codigo = 'reportes.editar_corte');

INSERT INTO limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT DISTINCT rp.rol_id, 'reportes.editar_corte'
  FROM limpieza_rol_permisos rp
 WHERE rp.permiso_codigo = 'permisos.asignar_a_rol'
   AND NOT EXISTS (SELECT 1 FROM limpieza_rol_permisos x
                    WHERE x.rol_id = rp.rol_id AND x.permiso_codigo = 'reportes.editar_corte');
```

**Sin `.env`, sin `vendor/`, sin `sw.js`/assets.** No comparte archivos de código con la v6.16 (§11.9), así
que puede subir antes o después; solo `CHANGELOG.md` es común (subir el del commit más nuevo). Archivos, todos
a `app_core/`:

- `src/Controllers/UsuariosController.php`, `src/Controllers/ReportesController.php`, `src/Models/Usuario.php`;
- `src/Services/UsuarioService.php`, `src/Services/ReportesService.php`, `src/Services/BonoAseoService.php` (nuevo);
- `src/Core/Kernel.php` (ruta `PUT /api/reportes/corte-hab-dia`), `src/Support/Tours.php`;
- `database/seeds/permisos.php` (el verificador de esquema lo lee);
- `views/reportes.php`, `views/componentes/modal-usuario-nuevo.php`, `views/componentes/modal-usuario-detalle.php`;
- `scripts/migrate-add-jornada.php`, `scripts/migrate-add-permiso-reportes-editar-corte.php`;
- `docs/database-schema.sql` y `docs/database-schema.mariadb.sql` (los lee el verificador de esquema: con
  ellos arriba, si faltara la columna, Salud del sistema lo marca);
- `CHANGELOG.md`.

**Smoke específico:**

- badge **v6.15.1** (incógnito), `/api/health` 200, Salud del sistema → «Esquema de base de datos» al día;
- Usuarios: abrir una trabajadora, elegir «Tiempo parcial», «Guardar cambios», cerrar y volver a abrir → queda marcado;
- Reportes: aparece «Días trab.» en las tres tablas y la etiqueta «Parcial» junto a su nombre; «Exportar» del
  resumen mensual trae RUT, «Jornada», «Días trabajados» y las columnas del bono;
- Resumen mensual: con Admin, cambiar «Corte hab./día» (por ejemplo a 16) recalcula Eficacia/Extras y al
  recargar sigue en 16; el mes siguiente muestra «igual que MM/AAAA». Con un rol sin el permiso, el cuadro
  aparece deshabilitado.


### 11.12 Release "rol Apoyo" → v6.15.2 (absorbida por la v6.16)

> **04/10/2026: no se sube sola.** Va dentro del deploy combinado **v6.16** (§11.13), que manda en el
> orden y en la lista de archivos. Esta sección queda como detalle de su parte.
>
> **Sobre la v6.15.1**, sube **antes** que la v6.16 (§11.9), igual que la v6.15.1. Comparte con la v6.16
> solo `CHANGELOG.md` (subir el del commit más nuevo) y `src/Services/HomeService.php`: el de este release
> trae el cambio de la v6.16 en `sistemaEsquema()`, blindado con `?? []` para funcionar con la
> `EsquemaService` vieja de producción (sin la lista de CHECK). Nada más de la v6.16 viaja.

Pedido de Nicolás (01/10/2026): rol **Apoyo** para el personal de otras áreas que limpia de vez en cuando
y cuyo sueldo no depende del aseo. Trabaja igual que un Trabajador, pero **no suma créditos ni entra en
KPIs ni en el bono**, y **no recibe piezas del reparto automático** (solo asignación manual). Va por dos
**permisos de marca** (`kpis.excluido`, `asignaciones.excluir_auto`), nunca por el nombre del rol. Detalle
en `docs/roles-permisos.md` §3.5 y §5.2.

**Cambio de datos, ANTES de extraer el ZIP** (lección de la v6.15.1): dos permisos + el rol. Si el código
sube antes no se cae nada (sin el permiso nadie queda excluido), pero el health da **503** y Salud del
sistema marca los dos permisos faltantes hasta correr el SQL.

**Vía recomendada (PHP CLI o cron de una sola vez, ver v2.5), idempotente:**

```bash
/opt/alt/php84/usr/bin/php scripts/migrate-add-rol-apoyo.php
```

Crea los dos permisos y el rol «Apoyo» (no de sistema) con los permisos que **Trabajador tiene hoy** en
producción, menos `kpis.ver_propios`, más los dos de marca. Si el rol ya existe, solo asegura los dos nuevos.

**Fallback phpMyAdmin** (equivalente, con prefijo `limpieza_`; correrlo una vez):

```sql
-- 1) Los dos permisos de marca.
INSERT IGNORE INTO limpieza_permisos (codigo, descripcion, categoria, scope) VALUES
  ('kpis.excluido', 'No suma créditos ni entra en los KPIs, Reportes ni el bono de aseo (personal de apoyo de otras áreas)', 'KPIs', 'propio'),
  ('asignaciones.excluir_auto', 'No recibe piezas del reparto automático; solo asignación manual (personal de apoyo)', 'Asignaciones', 'propio');

-- 2) El rol (no de sistema: Admin lo puede editar o borrar desde Ajustes).
INSERT IGNORE INTO limpieza_roles (nombre, descripcion, es_sistema)
VALUES ('Apoyo', 'Personal de otras áreas que apoya en limpieza (sin créditos ni KPIs)', 0);

-- 3) Los permisos de HOY del rol Trabajador, menos kpis.ver_propios.
INSERT IGNORE INTO limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT ra.id, rp.permiso_codigo
  FROM limpieza_roles ra
  JOIN limpieza_roles rt ON rt.nombre = 'Trabajador'
  JOIN limpieza_rol_permisos rp ON rp.rol_id = rt.id
 WHERE ra.nombre = 'Apoyo' AND rp.permiso_codigo <> 'kpis.ver_propios';

-- 4) Los dos permisos de marca, SOLO para Apoyo.
INSERT IGNORE INTO limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT r.id, p.codigo
  FROM limpieza_roles r
  JOIN limpieza_permisos p ON p.codigo IN ('kpis.excluido', 'asignaciones.excluir_auto')
 WHERE r.nombre = 'Apoyo';

-- Verificación: Apoyo con los permisos de Trabajador (sin kpis.ver_propios) + los 2 de marca;
-- ningún otro rol con los de marca.
SELECT r.nombre, rp.permiso_codigo
  FROM limpieza_rol_permisos rp JOIN limpieza_roles r ON r.id = rp.rol_id
 WHERE r.nombre = 'Apoyo' OR rp.permiso_codigo IN ('kpis.excluido', 'asignaciones.excluir_auto')
 ORDER BY r.nombre, rp.permiso_codigo;
```

**Sin `.env`, sin `vendor/`, sin `sw.js`/assets, sin columnas nuevas.** Archivos, todos a `app_core/`:

- `src/Services/RbacService.php`, `src/Services/ReportesService.php`, `src/Services/HomeService.php`,
  `src/Services/AsignacionService.php`;
- `database/seeds/permisos.php` (lo lee el verificador de esquema) y `database/seeds/roles.php`;
- `scripts/migrate-add-rol-apoyo.php` (nuevo), `scripts/init-db.php`, `scripts/seed.php`;
- `views/usuarios.php`, `views/ajustes-turnos.php` (filtro «Apoyo»);
- `CHANGELOG.md`.

**Smoke específico:**

- badge **v6.15.2** (incógnito), `/api/health` 200, Salud del sistema → «Esquema de base de datos» al día;
- Ajustes → Roles: aparece «Apoyo» con sus permisos; Admin **no** tiene `kpis.excluido` ni `asignaciones.excluir_auto`;
- Usuarios: la pastilla «Apoyo» filtra; a una persona de prueba darle el rol Apoyo (y quitarle Trabajador);
- Turnos: darle turno hoy → aparece en el tablero de Asignaciones y se le puede asignar a mano; «Auto-asignar» no le da piezas;
- Reportes: esa persona no aparece en el selector, el detalle, la ficha ni el resumen mensual.

### 11.13 Deploy combinado → v6.16 (rol Apoyo + CHECK de alertas + Reportes con pestañas)

> **Decisión de Nicolás (04/10/2026):** un solo ZIP con todo lo terminado que no estaba en producción, y
> se llama **v6.16**. Junta tres cosas que se habían armado por separado: la v6.16 del CHECK de alertas
> (§11.9), la v6.15.2 del rol Apoyo (§11.12) y los cambios de Reportes del 04/10 (que se rotularon v6.18).
> En el CHANGELOG quedan en una sola fila v6.16. **La v6.17 (ciclo con Cloudbeds, rama
> `v6.17-ciclo-cloudbeds`) queda fuera:** le falta R1.

Por qué juntas: el `ReportesService.php` de Reportes ya trae el código del rol Apoyo, así que Reportes no
podía subir sin la v6.15.2; y la v6.16 se commiteó antes que la v6.15.1 pero nunca subió, así que sus
archivos tampoco están arriba.

**Lista de archivos** = todo lo que tocaron los commits no desplegados (`3041b45`, `eba650d`, `b2f8593`
de la v6.16; `5c70315` del rol Apoyo; `38b76db` de Reportes), menos `docs/` y `tests/`. Contra el último
deploy (v6.15.1, merge `9db3bb4`) no alcanza: no ve los de la v6.16.

**0. Pre-chequeo, antes de subir nada (solo lee).** `build/precheck-checks-prod.sql` en phpMyAdmin con la
base `cat6852_australia` seleccionada. **Esperado: 2 filas**, las dos de `limpieza_alertas_activas.tipo`
(`aprobacion_deshecha` e `inventario_cambios_pendientes`). Si sale otra fila, avisar antes de seguir.

**1. SQL del rol Apoyo — ANTES del ZIP.** `scripts/migrate-add-rol-apoyo.php` por consola/cron, o el
fallback phpMyAdmin de §11.12 (correrlo entero, una vez; es idempotente). Verificación: la última consulta
de ese bloque muestra a Apoyo con los permisos de Trabajador (sin `kpis.ver_propios`) más los 2 de marca.

**2. Subir el ZIP** `build/limpieza-v616-delta.zip` (estructura `limpieza/…`). Todo va a
`public_html/limpieza/app_core/`, con la misma ruta relativa:

- `src/Models/Habitacion.php`;
- `src/Services/{AsignacionService,CloudbedsSyncService,EsquemaService,HabitacionService,HomeService,RbacService,ReportesService}.php`;
- `src/Controllers/ReportesController.php`, `src/Core/Kernel.php`, `src/Helpers/ExcelExport.php`, `src/Support/Tours.php`;
- `views/{ajustes-turnos,home-admin,reportes,usuarios}.php`;
- `database/seeds/{permisos,roles}.php`;
- `scripts/{build-cpanel-zip,init-db,migrate-add-inventario-alerta,migrate-add-rol-apoyo,seed,verificar-esquema}.php`;
- **`public/.htaccess` de bloqueo** → `limpieza/app_core/public/.htaccess`. Es una copia de
  `deployment/cpanel/app_core/.htaccess`, **no** el `public/.htaccess` del repo (ver §11.9);
- `CHANGELOG.md` (v6.16 fechada).

Sin estáticos al docroot, sin `sw.js`, sin `.env` ni `vendor/`. Apenas sube, `/api/health` pasa a **503**
con «Faltan migraciones: 1 elemento(s)» (el CHECK de alertas). **Es lo esperado:** seguir al paso 3.

**3. SQL del CHECK de alertas — inmediatamente después del ZIP.** El `ALTER TABLE … MODIFY COLUMN` del
paso 2 de §11.9 (o `scripts/migrate-add-inventario-alerta.php`). Al revés que el rol Apoyo: con el código
viejo arriba, este SQL prendería la alerta ~140 veces por día.

**4. Smoke:**

- `/api/health` **200** con `checks.esquema.ok: true`; Inicio → Salud del sistema al día;
- badge **v6.16** (incógnito), `/login` 200;
- `app_core/public/assets/js/app.js` → **403** y `app_core/public/index.php` → **403**; una foto de ticket se sigue viendo;
- Ajustes → Roles: aparece «Apoyo»; Admin **no** tiene `kpis.excluido` ni `asignaciones.excluir_auto` (eso era al subir:
  justo después, Nicolás se los dio a mano a todos los roles menos Trabajador — ver el historial del 04/10. Los seeds y
  scripts del repo que lo reflejan (`database/seeds/*`, `scripts/{init-db,seed,migrate-add-rol-apoyo}.php`) viajan en el
  próximo deploy: en producción solo se usan para instalar de cero);
- Reportes: arriba un solo «Exportar Excel» que abre la ventana; ninguna sección tiene su propio
  «Exportar». El resumen por trabajador muestra «Hab. limpiadas» y «KPIs Calidad»; el de inspecciones,
  «Observaciones»;
- Exportar → Resumen mensual (septiembre): baja `reporte_mensual_2026-09.xlsx` con las pestañas
  «Trabajadores» y «Supervisores»; Supervisores tiene los bloques Atankalama, Atankalama INN y Total;
- **al día siguiente**, en phpMyAdmin: pocas alertas `aprobacion_deshecha` por día, y resueltas solas (consulta de §11.9).

### 11.14 Release "tarjeta de habitaciones limpiadas" → v6.16.1

Pedido de Nicolás (04/10/2026, tras subir la v6.16): en Reportes, una tarjeta **«Habitaciones limpiadas»** junto a
los KPIs de arriba (el mismo número que «limpiadas» de la sección Supervisora, con el período, hotel y trabajadora
elegidos) y, en el resumen mensual, «Hab. hechas» pasa a llamarse **«Desglose hab.»** (en el Excel sigue «Hab. hechas»).

**Sin SQL, sin `.env`, sin `vendor/`, sin estáticos.** ZIP `build/limpieza-v6161-delta.zip` (estructura `limpieza/…`),
todo a `app_core/`:

- `src/Services/ReportesService.php`;
- `views/reportes.php`;
- `CHANGELOG.md` (v6.16.1 fechada);
- y lo que quedó pendiente de la alineación de permisos de marca (`727a99e`, ver §11.13): `src/Services/RbacService.php`
  (solo se quitó una constante sin uso), `database/seeds/{permisos,roles}.php` y
  `scripts/{init-db,seed,migrate-add-rol-apoyo}.php`. En producción solo se usan para instalar de cero; viajan para que
  `app_core/` no quede distinto del repo.

Lista = `git diff --name-only 158a7aa HEAD` (el commit del ZIP de la v6.16) menos `docs/` y `tests/`: 9 archivos.

**Smoke:** badge **v6.16.1** (incógnito); Reportes → con septiembre en «Personalizado», la tarjeta «Habitaciones
limpiadas» da lo mismo que «… inspeccionadas de N limpiadas» de la sección Supervisora; el resumen mensual muestra
«Desglose hab.».

### 11.15 Release "inspección pre-entrega" → v7 (ex v6.18)

> **Número:** se armó como v6.18, pero el 07/10/2026 la v6.18 salió con la tarjeta y el cierre del día de las áreas
> comunes (§11.19) y después vino la v6.19 (§11.21). Esta release, que espera el visto bueno de gerencia, es la **v7**.

Pedido de gerencia (04/10/2026; diseño final de Nicolás 05/10): Recepción revisa la pieza antes de entregarla al huésped
(«inspección visión cliente») desde un botón al pie de la tarjeta en **Habitaciones**, que pasa a ser su pantalla principal
(sin «Inicio» en el menú; tampoco ve Edificios y Mapeo). SÍ / NO; el NO lleva motivo del catálogo + observaciones y foto
opcionales y avisa a las supervisoras (notificación + push, no `alertas_activas`). En **Ajustes → Inspección pre-entrega**
se elige si un NO además devuelve la pieza aprobada a sucia (con `dirty` a Cloudbeds); **arranca apagado** (solo avisa).
Nunca escribe `auditorias`. Cada revisión guarda estado de la pieza, última limpieza e inspección para el futuro KPI de
calidad de las supervisoras. La supervisora puede mandar a **«Re-limpiar»** una pieza aprobada que recibió un NO (la asigna
con prioridad); esa re-limpieza no cuenta en los KPIs, y Reportes suma la columna **«Recepción»** por supervisora. En
código se llama `revision_entrega`. Spec: [revision-entrega.md](revision-entrega.md).
Rama `v6.18-revision-entrega` (PR #8, en `main` desde el 05/10). **Visto bueno de gerencia el 10/10/2026, tal cual**
(flujo, «solo avisar» al partir y los 8 motivos), con la fórmula de calidad de las supervisoras: columna **«Calidad»** =
(aprobadas − no aprobadas) ÷ las que Recepción revisó, mínimo 0 % (KPI S2.4 de [kpis-sueldos.md](kpis-sueldos.md)).
Sale desde `main` encima de la v6.22 (`5b70ff8`): entre los dos no hay otro código que el de la v7.

**Precheck (antes del SQL):**

1. Bajar de prod por FileZilla los **29 archivos que el ZIP pisa** (los de la lista de abajo que no dicen «nuevo») a
   `build/prod-antes-v7/` y compararlos con `5b70ff8` normalizando `\r` (§10). Si alguno difiere, parar: alguien tocó
   prod a mano. Los 11 «nuevo» no deberían existir en el servidor.
2. Quién se queda sin «Inicio» con la v7 (`Support\PantallaInicio`): debe salir **solo gente de Recepción**. Si sale una
   supervisora u otro rol, revisar sus permisos en Ajustes → Roles antes de subir.

```sql
-- Usuarios activos cuyo Inicio pasa a ser Habitaciones: tienen auditoria.ver_bandeja pero no ajustes.acceder
-- ni (alertas.recibir_predictivas + asignaciones.asignar_manual). Esperado: solo Recepción.
SELECT u.nombre, GROUP_CONCAT(DISTINCT r.nombre ORDER BY r.nombre) AS roles
  FROM limpieza_usuarios u
  JOIN limpieza_usuarios_roles ur ON ur.usuario_id = u.id
  JOIN limpieza_roles r ON r.id = ur.rol_id
  JOIN limpieza_rol_permisos rp ON rp.rol_id = r.id
 WHERE u.activo = 1
 GROUP BY u.id, u.nombre
HAVING SUM(rp.permiso_codigo = 'auditoria.ver_bandeja') > 0
   AND SUM(rp.permiso_codigo = 'ajustes.acceder') = 0
   AND NOT (SUM(rp.permiso_codigo = 'alertas.recibir_predictivas') > 0
            AND SUM(rp.permiso_codigo = 'asignaciones.asignar_manual') > 0);
```

**Orden: SQL en phpMyAdmin ANTES del ZIP** (§10 paso 2). Es aditivo: el código viejo ignora las tablas; el nuevo las exige
y `/api/health` da 503 si faltan. Ojo: sin el SQL, **nadie puede entrar a Edificios y Mapeo** (el código nuevo pide
`habitaciones.gestionar_edificios`) y **Reportes falla** (los KPIs leen `revisiones_entrega` para dejar fuera las
re-limpiezas). Equivale a `scripts/migrate-add-revision-entrega.php`. Índices como `KEY` dentro del
`CREATE` para que un corte de phpMyAdmin en el primer error no deje índices sin crear. No escribe sobre ningún hotel.

```sql
CREATE TABLE IF NOT EXISTS limpieza_motivos_revision_entrega (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    nombre      VARCHAR(60) NOT NULL UNIQUE,
    activo      TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    created_at  VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS limpieza_revisiones_entrega (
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
    FOREIGN KEY (habitacion_id) REFERENCES limpieza_habitaciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (usuario_id) REFERENCES limpieza_usuarios(id) ON DELETE RESTRICT,
    FOREIGN KEY (motivo_id) REFERENCES limpieza_motivos_revision_entrega(id) ON DELETE RESTRICT,
    FOREIGN KEY (ejecucion_id) REFERENCES limpieza_ejecuciones_checklist(id) ON DELETE SET NULL,
    FOREIGN KEY (auditoria_id) REFERENCES limpieza_auditorias(id) ON DELETE SET NULL,
    FOREIGN KEY (relimpieza_asignacion_id) REFERENCES limpieza_asignaciones(id) ON DELETE SET NULL,
    FOREIGN KEY (relimpieza_pedida_por) REFERENCES limpieza_usuarios(id) ON DELETE SET NULL,
    FOREIGN KEY (relimpieza_ejecucion_id) REFERENCES limpieza_ejecuciones_checklist(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO limpieza_permisos (codigo, descripcion, categoria, scope)
SELECT 'revision_entrega.registrar', 'Registrar la inspección pre-entrega de una habitación (SÍ / NO con motivo, observaciones y foto) desde su tarjeta en Habitaciones', 'Inspección pre-entrega', 'global'
 WHERE NOT EXISTS (SELECT 1 FROM limpieza_permisos WHERE codigo = 'revision_entrega.registrar');
INSERT INTO limpieza_permisos (codigo, descripcion, categoria, scope)
SELECT 'revision_entrega.configurar', 'Configurar la inspección pre-entrega: motivos de un NO y si un NO devuelve la pieza a sucia (Ajustes → Inspección pre-entrega)', 'Inspección pre-entrega', 'global'
 WHERE NOT EXISTS (SELECT 1 FROM limpieza_permisos WHERE codigo = 'revision_entrega.configurar');
INSERT INTO limpieza_permisos (codigo, descripcion, categoria, scope)
SELECT 'habitaciones.gestionar_edificios', 'Crear, editar y borrar edificios y asignar las habitaciones a edificio y piso (Ajustes → Edificios y Mapeo)', 'Habitaciones', 'global'
 WHERE NOT EXISTS (SELECT 1 FROM limpieza_permisos WHERE codigo = 'habitaciones.gestionar_edificios');

-- El '__ALL__' de Admin se expande solo al sembrar: se concede explícito por nombre Y a todo rol
-- que administra la matriz (permisos.asignar_a_rol), igual que el script de migración.
INSERT IGNORE INTO limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT r.id, 'revision_entrega.registrar' FROM limpieza_roles r
 WHERE r.nombre IN ('Recepción', 'Admin')
    OR EXISTS (SELECT 1 FROM limpieza_rol_permisos rp WHERE rp.rol_id = r.id AND rp.permiso_codigo = 'permisos.asignar_a_rol');
INSERT IGNORE INTO limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT r.id, 'revision_entrega.configurar' FROM limpieza_roles r
 WHERE r.nombre IN ('Supervisora', 'Admin')
    OR EXISTS (SELECT 1 FROM limpieza_rol_permisos rp WHERE rp.rol_id = r.id AND rp.permiso_codigo = 'permisos.asignar_a_rol');
-- Edificios y Mapeo se abría con habitaciones.ver_todas: lo conserva todo rol que lo tenía, MENOS Recepción.
INSERT IGNORE INTO limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT r.id, 'habitaciones.gestionar_edificios' FROM limpieza_roles r
 WHERE (r.nombre <> 'Recepción'
        AND EXISTS (SELECT 1 FROM limpieza_rol_permisos rp WHERE rp.rol_id = r.id AND rp.permiso_codigo = 'habitaciones.ver_todas'))
    OR r.nombre = 'Admin'
    OR EXISTS (SELECT 1 FROM limpieza_rol_permisos rp WHERE rp.rol_id = r.id AND rp.permiso_codigo = 'permisos.asignar_a_rol');

-- Motivos iniciales (aprobados por Nicolás el 04/10/2026). INSERT IGNORE: nombre es UNIQUE.
INSERT IGNORE INTO limpieza_motivos_revision_entrega (nombre) VALUES
('Baño sucio'), ('Cama mal hecha o sábanas sucias'), ('Piso o superficies sucias'), ('Basura sin retirar'),
('Faltan amenities o toallas'), ('Mal olor'), ('Algo roto o no funciona'), ('Otro');

-- Verificación (esperado: 2 tablas; registrar → Admin,Recepción; configurar → Admin,Supervisora;
-- gestionar_edificios → Admin,Supervisora (+ otro rol que tuviera ver_todas, nunca Recepción); 8 motivos).
SHOW TABLES LIKE 'limpieza_%revision%';
SELECT p.codigo, GROUP_CONCAT(r.nombre ORDER BY r.nombre) AS roles FROM limpieza_permisos p
  LEFT JOIN limpieza_rol_permisos rp ON rp.permiso_codigo = p.codigo LEFT JOIN limpieza_roles r ON r.id = rp.rol_id
 WHERE p.codigo IN ('revision_entrega.registrar', 'revision_entrega.configurar', 'habitaciones.gestionar_edificios')
 GROUP BY p.codigo;
SELECT COUNT(*) AS motivos FROM limpieza_motivos_revision_entrega;
```

El interruptor no se siembra: sin la fila `revision_entrega_no_ensucia` en `limpieza_alertas_config`, un NO solo avisa.
(`PUT /api/alertas/config` ya no puede escribirla: acepta solo las claves de Ajustes → Alertas.)

**ZIP delta** `build/limpieza-v7-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` y **la
fila de la v7 del `CHANGELOG.md` fechada antes de armarlo** (§10 paso 0): se descomprime en el PC y se arrastra
`limpieza/` sobre `public_html/` en FileZilla (en **Binario**). Todo va a `app_core/`, **sin estáticos al docroot** (el JS
nuevo va en `views/recursos/` y lo sirve PHP; no se toca `public/` ni `sw.js`, sin bump de `CACHE_VERSION`); sin
`.env`, sin `vendor/`, sin cambios en los cron. Lista = `git diff --name-only 5b70ff8 HEAD` menos `docs/` (salvo los dos
`database-schema*.sql`), `tests/` y `.claude/`: **40 archivos, 11 nuevos**:

- `src/Core/Kernel.php`; `src/Controllers/{PaginasController,ReportesController,HabitacionesController,UploadsController,AlertasController}.php`
  y `src/Controllers/RevisionEntregaController.php` (nuevo);
- `src/Services/{ImagenAdjuntoService,ReportesService,AsignacionService,ChecklistService,HabitacionService}.php` y
  `src/Services/{RevisionEntregaService,RevisionEntregaException}.php` (nuevos);
  `src/Support/{Tours,TourResolver}.php` y `src/Support/PantallaInicio.php` (nuevo);
- `views/{home,habitaciones,ajustes,habitacion-detalle,reportes,layout}.php` y `views/ajustes-revision-entrega.php` (nuevo);
  `views/componentes/{bottom-nav,sidebar,notificaciones-popup}.php` y
  `views/componentes/{modal-inspeccion-pre-entrega,modal-relimpiar-entrega}.php` (nuevos);
  `views/recursos/componentes/{modal-inspeccion-pre-entrega,modal-relimpiar-entrega}.js` (nuevos);
- `database/seeds/{permisos,roles}.php` y `database/seeds/motivos_revision_entrega.php` (nuevo);
  `scripts/{seed,lint-prefix-tokens}.php` y `scripts/migrate-add-revision-entrega.php` (nuevo);
- `docs/database-schema.sql`, `docs/database-schema.mariadb.sql` (los lee el verificador de esquema);
- `CHANGELOG.md` (v7 · 10/10/2026).

**Vuelta atrás:** `build/limpieza-v7-vuelta-atras.zip` = los 29 archivos que el ZIP pisa, tal como están en la v6.22
(`5b70ff8`), con la misma estructura. Los 11 nuevos pueden quedar en el servidor (el código viejo no los llama) y las
tablas y permisos del SQL también (el código viejo los ignora). Con la vuelta atrás, Edificios y Mapeo vuelve a abrirse
con `habitaciones.ver_todas`.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke** (con una **test room**, nunca una pieza real; avisar antes a las supervisoras de turno que les llegará un aviso de prueba):

1. `/api/health` 200; Inicio del Admin → «Esquema de base de datos» sin faltantes; badge **v7** en incógnito.
2. Ajustes → Roles y permisos: categoría «Inspección pre-entrega»; Recepción ✓ `registrar`, Supervisora ✓ `configurar` y
   ✓ `gestionar_edificios`, Admin los tres; Recepción **sin** `gestionar_edificios`.
3. Como Recepción real: al entrar cae en **Habitaciones**; el menú es Habitaciones · Inspección · Tickets · Ajustes (sin
   «Inicio»); Ajustes sin «Edificios»; cada tarjeta tiene la «N» y el botón «Inspección pre-entrega».
4. Test room: botón → **SÍ** → el botón queda verde con la hora; recargar y sigue. Botón → **NO** → checklist: motivo +
   observaciones + **foto desde la cámara del celular** → «Avisar NO»; el botón queda rojo con el motivo; la foto abre
   `https://atankalama.com/limpieza/uploads/revision-entrega/AAAA/MM/….webp` desde el detalle de la pieza (200,
   `image/webp`) y el archivo está en `app_core/public/uploads/revision-entrega/`. Si llega «la foto no se pudo subir» o el
   aviso de foto muy pesada, revisar `post_max_size` / `upload_max_filesize` en MultiPHP INI antes de culpar al código
   (en dev no se puede probar la foto real: el PHP local no tiene `gd`).
5. Supervisora: campanita y push (si está de turno) «Hab. … (…): pre-entrega no aprobada»; el link abre el detalle con la
   tarjeta roja y el botón «Re-limpiar»; en Habitaciones la test room (aprobada) se ve a color completo con la franja
   «No aprobada · motivo · Re-limpiar»; conserva «Inicio» y Edificios y Mapeo.
6. phpMyAdmin: el `estado` de la test room NO cambió; `limpieza_audit_log` tiene `revision_entrega.registrar`;
   `limpieza_revisiones_entrega` tiene `estado_pieza` y, si la pieza se limpió e inspeccionó en la app, `ejecucion_id` y
   `auditoria_id`.
7. Ajustes → Inspección pre-entrega: prender «Avisar y devolver la pieza a limpieza», NO sobre la test room aprobada → pasa
   a `sucia`, `limpieza_cloudbeds_sync_historial` tiene una `escritura_estado` dirty y el aviso dice que volvió a sucia (y
   a qué cola, si alguien la tenía asignada hoy: a esa persona le llega «Hab. … de vuelta en tu cola»).
   **Volver a apagarlo** (el default acordado es «Solo avisar») salvo que gerencia diga otra cosa.
8. Motivos: crear, duplicado («Ya existe un motivo con ese nombre.»), renombrar, desactivar; el checklist del NO lo refleja.
9. Reportes (Admin) con «Hoy»: la sección «Inspección pre-entrega (Recepción)» muestra las pruebas; los KPIs de arriba no cambian.
10. Trabajador: no ve el botón ni la tarjeta en el detalle de su pieza.
11. **Re-limpiar** (Supervisora, test room aprobada con un NO, interruptor apagado): franja → ventana con las trabajadoras de
    turno → elegir una de prueba (o avisarle antes) con «Que sea la siguiente de su cola» → la test room pasa a `sucia`,
    queda primera en su cola (Asignaciones), le llega «Nueva habitación asignada … Es una re-limpieza: …», la franja dice
    «Re-limpieza: nombre» y `limpieza_revisiones_entrega.relimpieza_asignacion_id` / `relimpieza_pedida_at` quedan
    llenos. Al empezar la limpieza, `relimpieza_ejecucion_id` se llena y la franja desaparece.
12. Reportes (Admin) con «Hoy»: la re-limpieza **no** suma en la fila de esa trabajadora ni en «Habitaciones limpiadas»;
    la columna **«Recepción»** de «Supervisora · Inspección» y del «Resumen mensual de inspecciones» muestra el NO (rojo)
    para la supervisora que había aprobado la test room, y su **«Calidad»** en 0 % (un solo NO: (0 − 1) ÷ 1 queda en el
    mínimo, 0 %); el Excel mensual trae las tres columnas nuevas en «Supervisores» («Recepción: aprobadas»,
    «Recepción: rechazadas», «Recepción: calidad %»).

### 11.16 Release "ciclo de limpieza con Cloudbeds" → v6.17

Arreglos del documento «Ciclo de limpieza y Cloudbeds» (28/09/2026) que no dependen de consultas en producción —R4
(rechazos), R5 («Volver a limpiar» con las aprobadas por el cierre automático) y R6 (historial de reseteos y guarda
del sync)— más dos mejoras de nocheros tras el incidente del 02/10: marcar nochero después de las 16:00 barre al tiro,
y aviso el día que vence una marca. Antes de tocar el código se armó una red de 15 escenarios de punta a punta contra
un Cloudbeds simulado. **R1 (turnover) no va:** espera la consulta Q2 del documento. La inspección pre-entrega (ex
v6.18, §11.15) **tampoco**: sale aparte como v7, cuando gerencia la apruebe.

**Sin SQL, sin `.env`, sin `vendor/`, sin estáticos** (no toca `public/` → sin bump de `CACHE_VERSION`). El aviso de
nocheros usa el tipo de notificación `nochero_por_vencer`: `notificaciones.tipo` es texto libre, sin CHECK. ZIP
`build/limpieza-v617-delta.zip` (estructura `limpieza/…`), todo a `app_core/`:

- `src/Services/{HabitacionService,CloudbedsSyncService,AsignacionService,ChecklistService}.php`;
- `src/Services/CierreDiaService.php` (**nuevo**: el cierre de día que antes vivía dentro del script del cron);
- `src/Controllers/HabitacionesController.php` y `views/habitaciones.php`;
- `scripts/{sync-cloudbeds,aprobar-pendientes-cierre-dia}.php` (los dos crons ahora solo llaman a los servicios);
- `CHANGELOG.md` (v6.17 fechada).

Lista = `git diff --name-only 138fbfb HEAD` (`138fbfb` = `main` con la v6.16.1, lo último desplegado) menos `docs/` y
`tests/`: 10 archivos.

**Cuándo y cómo subir:** los 10 de una vez (arrastrar `limpieza/` sobre `public_html/` en FileZilla), **fuera de
15:45–16:05**: los crons usan `CierreDiaService` y `HabitacionService::barrerNocheros()`, y una pasada con el script
nuevo y el servicio viejo falla (la siguiente corre bien, pero justo a esa hora es el cierre de las 15:50 o el barrido
de las 16:00).

**Smoke:**
- badge **v6.17** (incógnito); `/api/health` 200 con `checks.esquema.ok: true`;
- Inicio → Salud del sistema: una sincronización con Cloudbeds posterior al deploy, sin error;
- **el mismo día, después de las 16:05 y antes de las 21:00** (la consulta toma el día UTC): el cierre de las 15:50
  pasó a «aprobada automática» las piezas en espera de inspección, y el barrido de las 16:00 mandó a sucia los
  nocheros vigentes:

  ```sql
  SELECT DATE_FORMAT(DATE_SUB(REPLACE(LEFT(created_at, 19), 'T', ' '), INTERVAL 3 HOUR), '%H:%i') AS hora_chile,
         JSON_VALUE(detalles_json, '$.desde') AS desde, JSON_VALUE(detalles_json, '$.hasta') AS hasta,
         COUNT(*) AS piezas
    FROM limpieza_audit_log
   WHERE accion = 'habitacion.cambiar_estado' AND origen = 'cron'
     AND created_at >= CONCAT(UTC_DATE(), 'T18:40:00')  -- 15:40 de Chile (UTC-3)
   GROUP BY hora_chile, desde, hasta
   ORDER BY hora_chile;
  ```

  Esperado: filas de las 15:50 `completada_pendiente_auditoria → aprobada_automatica` y de las 16:00 `aprobada… →
  sucia` (los nocheros). Si a las 16:00 no hay nada, revisar que haya nocheros vigentes antes de alarmarse.
- **el día que vence una marca**, desde las 08:00: llega «N marcas de nochero vencen hoy» (campanita y push) a quienes
  tienen `habitaciones.marcar_nochero`. Las del INN vencen el **10/10**.

**Vuelta atrás:** volver a subir esos archivos tal como están en `138fbfb` (`CierreDiaService.php` puede quedar: sin
los scripts nuevos nadie lo llama).

### 11.17 Release "preasignaciones y «Marcar sucia»" → v6.17.1

Hotfix sobre la v6.17, armado desde lo que está en producción (`eb3f7d2`) y **no desde `main`**: `main` tiene la
inspección pre-entrega (futura v7) en estos mismos archivos, y un ZIP armado desde ahí la subiría sin aprobación.
Diagnóstico con datos de producción del 06/10/2026:

- **Áreas comunes preasignadas** para otro día: al llegar el día pasan a sucia y quedan pendientes en la cola de quien
  las tiene. Antes se cancelaban como si no hicieran falta, o quedaban en la cola sin poder empezarse: de 31
  preasignaciones de áreas entre el 07/09 y el 06/10, solo una se limpió.
- **Habitaciones preasignadas que amanecen «aprobada automática»**: salen de la cola con el aviso de siempre (la INN 101
  el 25/09). Desde la v6.11 el sync ya no convierte la automática en «aprobada», y el chequeo no la reconocía.
- **«Marcar sucia»** en Habitaciones acepta las piezas que aprobó el cierre automático (antes respondía 409).

**Sin SQL, sin `.env`, sin `vendor/`, sin estáticos.** La acción nueva de auditoría `asignacion.preasignacion_activada`
va a `audit_log.accion`, que es texto libre. ZIP `build/limpieza-v6171-delta.zip` (estructura `limpieza/…`), todo a
`app_core/`:

- `src/Services/AsignacionService.php`;
- `src/Controllers/HabitacionesController.php`;
- `views/habitaciones.php`;
- `CHANGELOG.md` (v6.17.1 fechada).

Lista = `git diff --name-only eb3f7d2 HEAD` menos `docs/` y `tests/`: 4 archivos.

**Cuándo y cómo subir:** a cualquier hora (no cambia nada de lo que usan los crons). Precheck como en la v6.17: bajar
de prod los 3 archivos de código y compararlos con `eb3f7d2`, normalizando `\r`.

**Smoke:**
- badge **v6.17.1** (incógnito); `/api/health` 200 con `checks.esquema.ok: true`;
- Habitaciones → menú de una pieza «Aprob. auto.»: aparece «Marcar sucia» (no hace falta usarlo; si se usa, la pieza
  pasa a sucia y se le avisa `dirty` a Cloudbeds);
- al día siguiente de preasignar un área común: aparece «Pendiente» en la cola de esa persona, con «Comenzar limpieza».

**Vuelta atrás:** volver a subir esos 3 archivos tal como están en `eb3f7d2`.

### 11.18 Release "rescate de la auditoría del 07/10" → v6.17.2

Arreglos de la auditoría de código del 07/10/2026 (rama `ccr-d58d9709-6vgn0f`, sesión en la nube), traídos a la línea
de producción **sin la v7** y **solo lo útil** (decisión de Nicolás): atomicidad de completar/veredicto/cierre de día,
anti-escalada de privilegios, cookie y logout en modo espía, RBAC por permiso, ciclo de vida de las alertas (sin
«Descartar»), sábanas con cambio de horario, importación de turnos, inventario protegido, orden de la bandeja, push y
hallazgos menores (login, copilot, fotos, CSV). **Fuera:** cambios de KPIs de Reportes (días trabajados con áreas,
productividad del equipo, desmarcados, «solo hasta hoy»), la limpieza «interrumpida» y su migración, el reparto
automático por hotel, su versión de las preasignaciones (queda la de la v6.17.1) y la cola offline del checklist.
Con correcciones de la revisión: anti-escalada con lista explícita (`RbacService::PERMISOS_GESTION`), hash fijo en el
login, P0 propia por escritura fallida, lista blanca de acciones de alertas, push que de verdad no tumba la request,
filas corridas y horas `HH:MM` en la importación de turnos.

**Orden:** va encima de la v6.17.1 (§11.17). **Decisión de Nicolás (07/10/2026): suben juntas, en un solo ZIP** (las dos
filas del CHANGELOG fechadas ese día; el badge muestra v6.17.2).

**Sin SQL de esquema, sin `.env`, sin `vendor/`, sin estáticos** (nada al docroot, sin bump de `CACHE_VERSION`).

**ANTES de subir: revisar permisos en producción** (consultas de solo lectura en phpMyAdmin, con `cat6852_australia`
elegida). El código ahora exige permisos que antes no miraba, y en producción los permisos se cargaron a mano.

A) Qué roles tienen cada permiso que importa (si falta una fila, ese permiso no existe en producción):

```sql
SELECT p.codigo,
       COALESCE(GROUP_CONCAT(r.nombre ORDER BY r.id SEPARATOR ', '), '-- NADIE --') AS roles
  FROM limpieza_permisos p
  LEFT JOIN limpieza_rol_permisos rp ON rp.permiso_codigo = p.codigo
  LEFT JOIN limpieza_roles r ON r.id = rp.rol_id
 WHERE p.codigo IN ('notificaciones.ver', 'disponibilidad.notificar_supervisora', 'usuarios.asignar_rol',
                    'usuarios.editar', 'alertas.recibir_predictivas', 'permisos.asignar_a_rol',
                    'cloudbeds.forzar_sincronizacion', 'auditoria.editar_checklist_durante_auditoria',
                    'usuarios.exportar_datos_propios', 'roles.ver')
 GROUP BY p.codigo
 ORDER BY p.codigo;
```

Esperado: `notificaciones.ver` en **todos** los roles que usan la app (sin él no hay campanita);
`disponibilidad.notificar_supervisora` en Trabajador y Apoyo (sin él no aparece «Estoy disponible»).

B) Personas a las que algo les cambia (vacío = a nadie):

```sql
SELECT u.nombre, (COALESCE(u.email, '') <> '') AS con_email,
       GROUP_CONCAT(DISTINCT r.nombre ORDER BY r.nombre SEPARATOR ', ') AS roles,
       COALESCE(MAX(r.nombre = 'Admin'), 0) AS correo_antes,
       COALESCE(MAX(rp.permiso_codigo = 'permisos.asignar_a_rol'), 0) AS correo_despues,
       COALESCE(MAX(rp.permiso_codigo = 'notificaciones.ver'), 0) AS campanita,
       COALESCE(MAX(rp.permiso_codigo = 'usuarios.editar'), 0) AS edita_usuarios,
       COALESCE(MAX(rp.permiso_codigo = 'usuarios.asignar_rol'), 0) AS asigna_roles
  FROM limpieza_usuarios u
  JOIN limpieza_usuarios_roles ur ON ur.usuario_id = u.id
  JOIN limpieza_roles r ON r.id = ur.rol_id
  LEFT JOIN limpieza_rol_permisos rp ON rp.rol_id = r.id
   AND rp.permiso_codigo IN ('permisos.asignar_a_rol', 'notificaciones.ver', 'usuarios.editar', 'usuarios.asignar_rol')
 WHERE u.activo = 1
 GROUP BY u.id, u.nombre, u.email
HAVING correo_antes <> correo_despues OR campanita = 0 OR edita_usuarios > asigna_roles
 ORDER BY u.nombre;
```

Cada fila: `correo_antes ≠ correo_despues` → cambia quién recibe el correo de las 23:50; `campanita = 0` → darle
`notificaciones.ver` a su rol; `edita_usuarios > asigna_roles` → antes podía asignar roles y ahora no (darle
`usuarios.asignar_rol` si corresponde). Lo que falte se da **antes de subir** desde Ajustes → Roles y Permisos.

C) Alertas viejas (sin «Descartar», las que no se cierran solas quedan a la vista):

```sql
SELECT tipo, COUNT(*) AS activas, MIN(created_at) AS la_mas_vieja
  FROM limpieza_alertas_activas
 GROUP BY tipo
 ORDER BY tipo;
```

**ZIP** `build/limpieza-v6172-delta.zip` (estructura `limpieza/…`), todo a `app_core/`, con la v6.17.1 y la v6.17.2:
lista = `git diff --name-only eb3f7d2 HEAD` menos `docs/` y `tests/` (**47 archivos**, todos modificados, ninguno
nuevo: `CHANGELOG.md`, un script, 10 controladores, `Core/Kernel.php`, 2 helpers, 2 middleware, 21 servicios,
`Support/Tours.php` y 8 vistas).

**Precheck** (como en la v6.17): bajar de prod por FileZilla, con su estructura, `app_core/src/`, `app_core/views/`,
`app_core/scripts/` y `app_core/CHANGELOG.md` a `build/prod-antes-v6172/`, y comparar contra `eb3f7d2` normalizando
`\r` (detecta cualquier cambio hecho en prod por fuera de git, no solo en los 47). ZIP de vuelta atrás:
`build/limpieza-v617-vuelta-atras.zip` (los 47 archivos tal como están en `eb3f7d2`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00. Toca servicios que usan el cierre de día y el sync; una
pasada del cron con archivos a medio subir puede fallar (la siguiente corre bien).

**Smoke:**
- badge **v6.17.2** (incógnito); `/api/health` 200 con `checks.esquema.ok: true`; login con una cuenta real;
- Inicio de supervisora: las alertas sin «Descartar»; Ajustes → Alertas guarda un cambio;
- con una trabajadora: campanita visible y, con la cola vacía, «Estoy disponible»;
- si una supervisora gestiona usuarios: editar a una trabajadora funciona (no 403).

**Vuelta atrás:** subir `build/limpieza-v617-vuelta-atras.zip` (los 47 archivos tal como están en `eb3f7d2`, la
v6.17 desplegada).

### 11.19 Release "tarjeta y cierre del día de las áreas comunes" → v6.18

Pedido de jefatura (07/10/2026) y decisiones de Nicolás: la tarjeta de Áreas comunes pasa a ser la ficha de
Habitaciones (franja de estado al pie con los textos y colores de las habitaciones, a quién está asignada hoy; sin
asignación hoy, sin franja, salvo en progreso, por inspeccionar o rechazada), y la pasada de la noche del cierre de
día (23:55) cierra también el día de las áreas: la que quedó en progreso sigue mañana primera en la cola de la misma
persona, y de esa y de las rechazadas que nadie volvió a pedir se avisa por campanita a quienes tienen
`espacios.pedir_limpieza`. Detalle en `docs/areas-comunes.md` («Tarjeta y cierre del día»).

**Orden:** va encima de la v6.17.2 (rama `v6.18-areas-comunes`, desde `v6.17.2-rescate`; no lleva la v7).

**Número:** v6.18, por decisión de Nicolás (07/10/2026; se armó como v6.17.3). El número ya se había usado como rótulo
provisorio de los cambios de Reportes del 04/10 (salieron dentro de la v6.16) y de la inspección pre-entrega (§11.15,
hoy v7). En `main` el CHANGELOG todavía tiene la fila «v6.18 · sin publicar» de la inspección: **al integrar esta rama
a `main`, esa fila pasa a ser la de la v7**.

**Sin SQL de esquema, sin `.env`, sin `vendor/`, sin estáticos** (nada al docroot, sin bump de `CACHE_VERSION`).
**Sin cambios en los cron:** el cierre de las áreas va dentro de `aprobar-pendientes-cierre-dia.php`, que ya corre a
las 23:55 (y a las 15:50, pasada que no toca las áreas: el script mira la hora).

**ANTES de subir** (consultas de solo lectura en phpMyAdmin, con `cat6852_australia` elegida):

A) Quiénes van a recibir los avisos (vacío = nadie; darle `espacios.pedir_limpieza` a su rol si falta alguien):

```sql
SELECT u.nombre, GROUP_CONCAT(DISTINCT r.nombre ORDER BY r.nombre SEPARATOR ', ') AS roles
  FROM limpieza_usuarios u
  JOIN limpieza_usuarios_roles ur ON ur.usuario_id = u.id
  JOIN limpieza_roles r ON r.id = ur.rol_id
  JOIN limpieza_rol_permisos rp ON rp.rol_id = r.id AND rp.permiso_codigo = 'espacios.pedir_limpieza'
 WHERE u.activo = 1 AND u.rut <> 'SISTEMA-CRON'
 GROUP BY u.id, u.nombre
 ORDER BY u.nombre;
```

B) Áreas que hoy están en progreso o rechazadas, con su última asignación:

```sql
SELECT h.numero, ho.nombre AS hotel, h.estado, a.fecha, u.nombre AS asignada_a, a.activa
  FROM limpieza_habitaciones h
  JOIN limpieza_hoteles ho ON ho.id = h.hotel_id
  LEFT JOIN limpieza_asignaciones a
         ON a.id = (SELECT MAX(a2.id) FROM limpieza_asignaciones a2 WHERE a2.habitacion_id = h.id)
  LEFT JOIN limpieza_usuarios u ON u.id = a.usuario_id
 WHERE h.es_espacio_comun = 1 AND h.activa = 1 AND h.estado IN ('en_progreso', 'rechazada')
 ORDER BY h.estado, ho.nombre, h.numero;
```

Las `rechazada` salen en el aviso de la primera noche. Una `en_progreso` con `fecha` de hoy pasa a la cola de mañana
esa noche; con una `fecha` anterior **no** se arrastra (quedó colgada de antes): va a mostrar EN PROGRESO sin nadie
asignado hasta que alguien pida su limpieza, así que conviene decidir cada una antes (pedirla de nuevo o dejarla).

**ZIP** `build/limpieza-v618-delta.zip` (estructura `limpieza/…`), todo a `app_core/`: lista =
`git diff --name-only 5c67afc HEAD` menos `docs/` y `tests/` (**7 archivos**, todos modificados, ninguno nuevo:
`CHANGELOG.md`, `scripts/aprobar-pendientes-cierre-dia.php`, `src/Services/AsignacionService.php`,
`src/Services/CierreDiaService.php`, `src/Services/EspacioService.php`, `src/Support/Tours.php` y
`views/espacios.php`).

**Precheck** (como en la v6.17.2): bajar de prod esos 7 archivos a `build/prod-antes-v618/` y compararlos contra
`5c67afc` normalizando `\r`; con eso, armar `build/limpieza-v6172-vuelta-atras.zip` (los 7 tal como están en
`5c67afc`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00 (el script del cierre de día está en el ZIP).

**Smoke:**
- badge **v6.18** (incógnito); `/api/health` 200 con `checks.esquema.ok: true`;
- Áreas comunes: un área sin pedir no tiene franja; al pedirla para hoy aparece PENDIENTE y el nombre de la persona;
  el encabezado sigue diciendo el hotel elegido; la vista de tabla muestra «Asignada hoy».

**Verificación a la mañana siguiente** (la primera noche con la versión):

```sql
SELECT n.created_at, u.nombre, n.titulo, n.cuerpo
  FROM limpieza_notificaciones n
  JOIN limpieza_usuarios u ON u.id = n.usuario_id
 WHERE n.tipo IN ('areas_en_progreso_cierre', 'areas_rechazadas_sin_resolver')
 ORDER BY n.id DESC
 LIMIT 20;

SELECT created_at, entidad_id AS asignacion_id, detalles_json
  FROM limpieza_audit_log
 WHERE accion = 'asignacion.arrastrada_cierre_dia'
 ORDER BY id DESC
 LIMIT 20;
```

Vacías está bien si esa noche no quedó ningún área en progreso ni rechazada (comparar con la consulta B del día
anterior). Las horas de `created_at` están en UTC.

**Vuelta atrás:** subir `build/limpieza-v6172-vuelta-atras.zip`. Las asignaciones que el cierre ya pasó al día
siguiente quedan así (son de una limpieza en curso que sigue en la cola de la misma persona).

### 11.20 Release "borde por hotel" → dentro de la v6.21 (ex v6.18.1, ex v6.20.1)

Arreglo visual (08/10/2026): en las tarjetas de Habitaciones y de Áreas comunes, el borde izquierdo con el color del
hotel (`.hotel-border-*`, el color de Ajustes → Colores) salía gris. La tarjeta lleva además `border border-gray-200
dark:border-gray-700`: el `<style>` del Tailwind CDN se inyecta al final del `<head>`, así que en claro gana el empate
de especificidad, y en oscuro su selector (`.dark\:border-gray-700:is(.dark *)`) pesa más que `.hotel-border-*`.
Arreglo: `!important` en las dos reglas de `custom.css` (no se subió la especificidad porque el CDN no tiene versión
fija y su selector puede cambiar).

**Número:** se armó como v6.18.1 sobre la v6.18 (de ahí la referencia de §11.21) y no subió antes de la v6.19 ni de la
v6.20. Se rehízo como v6.20.1 (commit `f33900c`, desde `62d4952`) y, por decisión de Nicolás (08/10/2026), **sale
dentro de la v6.21** (una sola fila en el CHANGELOG). El ZIP, el precheck, el smoke y la vuelta atrás están en §11.23.

**Sin bump de `CACHE_VERSION`:** `layout.php` pide `custom.css?v=<filemtime>` y el service worker busca en su caché
por la URL completa (con el `?v=`), así que el archivo nuevo se baja solo, siempre que suba también la copia de
`app_core/` (de esa sale el `filemtime`). Por eso `custom.css` va **dos veces** en el ZIP.

**Sin tocar:** `.hotel-accent-*` (borde y tinte) tiene el mismo problema, pero hoy no la usa ninguna vista.

### 11.21 Release "limpiezas sin terminar y menú ⋮ de áreas" → v6.19

Origen: audio de la supervisora del 08/10/2026 (un área «en progreso» desde el día anterior, sin ningún botón para
marcarla limpia o sucia) y el diagnóstico de esa mañana en producción (`build/areas-en-progreso-diagnostico*.sql`):
entre el 14/09 y el 08/10, **17 de 626 limpiezas de áreas** quedaron a medias (9 las rehízo otra persona desde
cero y lo marcado por la primera nunca contó), y en 16 la persona había marcado todo en menos de 20 segundos: no
apretó «terminar» porque todavía no se cumplían los 3 minutos mínimos. Además hubo **un cobro doble** (Casilleros
trabajado, 25/09: un reintento de «terminar» cerró también una limpieza vieja de la misma persona); esa vía ya la
había cerrado la v6.17.2.

**Decisiones de Nicolás (08/10/2026):**

- En la pasada de la noche (23:55), **toda limpieza sin terminar**, de habitaciones y de áreas, se termina y la
  pieza queda **aprobada** (también una habitación a medias, con su `clean` a Cloudbeds): hay que liberarla para
  el día siguiente.
- **Quien no la cerró no recibe créditos de ella**, ni le cuenta como habitación hecha («no siguieron las
  instrucciones»). Sí le sigue contando como asignada (Asignadas, días trabajados).
- Áreas comunes: menú ⋮ con «Marcar limpia» y «Marcar sucia», como en Habitaciones.
- Reemplaza el arrastre de las áreas en progreso de la v6.18 (§11.19). El mínimo de 3 minutos no cambia.

Detalle en `docs/checklist.md` §3.7, `docs/areas-comunes.md` («Tarjeta y cierre del día») y el registro de
decisiones de `docs/kpis-sueldos.md`.

**Orden:** va encima de la v6.18.1 (§11.20, borde por hotel) si esa sube antes; si no, encima de la v6.18. No
comparte código con la v6.18.1; solo `CHANGELOG.md` (subir el del commit más nuevo).

**SQL de esquema, ANTES de extraer el ZIP** (phpMyAdmin, base `cat6852_australia`). El código nuevo lee la columna:
sin ella fallan Reportes, el Inicio y el cierre de la noche.

```sql
ALTER TABLE limpieza_ejecuciones_checklist
  ADD COLUMN cerrada_por_sistema TINYINT NOT NULL DEFAULT 0 CHECK (cerrada_por_sistema IN (0, 1))
  AFTER auditoria_iniciada_at;

-- Comprobación: la columna existe y está en 0 en todas las filas.
SELECT COUNT(*) AS limpiezas, SUM(cerrada_por_sistema) AS cerradas_por_sistema
  FROM limpieza_ejecuciones_checklist;
```

(Equivale a `scripts/migrate-add-cerrada-por-sistema.php`, idempotente, si se corre por consola.)

**Antes de subir, qué va a cerrar la primera noche** (solo lee). La primera pasada cierra también las limpiezas
colgadas de días anteriores: las de piezas que ya siguieron su ciclo solo se cierran (sin créditos, la pieza no se
toca); las de piezas que siguen en progreso se aprueban y salen en la campanita.

```sql
SELECT IF(h.es_espacio_comun = 1, 'Área común', 'Habitación') AS tipo,
       IF(h.estado = 'en_progreso', 'se aprueba', CONCAT('solo se cierra (pieza ', h.estado, ')')) AS que_pasa,
       COUNT(*) AS limpiezas_sin_terminar
  FROM limpieza_ejecuciones_checklist ec
  JOIN limpieza_habitaciones h ON h.id = ec.habitacion_id
 WHERE ec.estado = 'en_progreso'
 GROUP BY tipo, que_pasa
 ORDER BY tipo, que_pasa;
```

**Sin `.env`, sin `vendor/`, sin estáticos** (nada al docroot, sin bump de `CACHE_VERSION`). **Sin cambios en los
cron:** el cierre sigue en `aprobar-pendientes-cierre-dia.php` (23:55 y 15:50; la de las 15:50 solo aprueba). El
flag manual `--areas` pasa a llamarse `--noche` (el viejo sigue sirviendo).

**ZIP** `build/limpieza-v619-delta.zip`, armado con
`git -c core.autocrlf=false archive --prefix=limpieza/app_core/`: **adentro todo va bajo `limpieza/app_core/…`**
(la estructura del servidor, §10), y se extrae en `public_html/` como siempre. **La fila de la v6.19 del
`CHANGELOG.md` va fechada** («v6.19 · 08/10/2026», §10 paso 0): el badge muestra la última versión **publicada**.

> **Lo que pasó el 08/10:** el primer ZIP salió con la fila «sin publicar» y con las rutas como `limpieza/src/…`
> (sin `app_core/`). Extraído en `public_html/`, los 10 archivos quedaron en el docroot `public_html/limpieza/`
> en vez de `app_core/`: la app siguió en la v6.18 (sin el botón ⋮) y el badge también. Se rearmó con la fecha y
> con `limpieza/app_core/…`; los archivos que quedaron sueltos en el docroot (`CHANGELOG.md`, `docs/`, `scripts/`,
> `src/`, `views/`) se borran. El `.htaccess` del docroot ya los bloqueaba (`/limpieza/docs/…` daba 403).

- `src/Services/CierreDiaService.php`, `src/Services/ReportesService.php`, `src/Services/HomeService.php`,
  `src/Services/AlertasPredictivasService.php`;
- `scripts/aprobar-pendientes-cierre-dia.php`, `scripts/migrate-add-cerrada-por-sistema.php` (nuevo);
- `views/espacios.php`;
- `docs/database-schema.sql` y `docs/database-schema.mariadb.sql` (los lee el verificador de esquema);
- `CHANGELOG.md`.

**Precheck** (como en la v6.18): bajar de prod esos archivos (menos el script nuevo) y compararlos contra la base
de la rama normalizando `\r`; con eso, armar `build/limpieza-v619-vuelta-atras.zip`.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00 (el script del cierre está en el ZIP).

**Smoke:**

- badge **v6.19** (incógnito); `/api/health` 200 con `checks.esquema.ok: true`;
- Áreas comunes: un área en progreso o aprobada muestra el botón ⋮ con «Marcar limpia» / «Marcar sucia» (en la
  tarjeta y en la tabla); una sin limpieza ni aprobación (pendiente sin empezar) solo «Marcar limpia»;
- Reportes abre y la ficha muestra créditos (la columna nueva está en 0 en todo lo anterior: nada cambia hacia atrás).

**Verificación a la mañana siguiente** (la primera noche con la versión):

```sql
-- Debe dar 0 (o solo las que alguien empezó esa mañana).
SELECT COUNT(*) AS sin_terminar FROM limpieza_ejecuciones_checklist WHERE estado = 'en_progreso';

-- Lo que cerró el sistema esa noche (horas en UTC).
SELECT al.created_at, u.nombre AS de, h.numero, al.detalles_json
  FROM limpieza_audit_log al
  JOIN limpieza_ejecuciones_checklist ec ON ec.id = al.entidad_id
  JOIN limpieza_usuarios u ON u.id = ec.usuario_id
  JOIN limpieza_habitaciones h ON h.id = ec.habitacion_id
 WHERE al.accion = 'checklist.cerrar_sin_terminar'
 ORDER BY al.id DESC
 LIMIT 60;

-- La campanita a las supervisoras.
SELECT n.created_at, u.nombre, n.titulo, n.cuerpo
  FROM limpieza_notificaciones n
  JOIN limpieza_usuarios u ON u.id = n.usuario_id
 WHERE n.tipo = 'cerradas_sin_terminar'
 ORDER BY n.id DESC
 LIMIT 10;
```

**Vuelta atrás:** subir `build/limpieza-v619-vuelta-atras.zip`. La columna puede quedar (default 0, el código viejo
no la lee). Ojo: las limpiezas que el sistema ya cerró quedan cerradas y, con el código viejo, **sí** sumarían
créditos (no conoce la marca).

### 11.22 Release "turnover y llegadas sobre piezas aprobadas" → v6.20

Origen: la supervisora contó el 08/10/2026 que las habitaciones aprobadas vuelven solas a la cola de la trabajadora
cuando llega el huésped. Es la causa **R1** del documento «Ciclo de limpieza y Cloudbeds»: Cloudbeds marca `dirty` al
llegar un huésped (aviso del aseo de **mañana**) y la regla de la v6.10 nunca conservaba un `turnover`, porque no sabía si
la limpieza se había hecho antes o después de que saliera el huésped anterior.

**Qué cambia** (`CloudbedsSyncService::motivoParaConservarAprobacion()`, detalle en `docs/cloudbeds.md` §4.x):

- Al terminar cada limpieza, `HabitacionService::cambiarEstado()` anota en el historial la ocupación que veía Cloudbeds
  (`cb_ocupada`, `cb_frontdesk`, `cb_leida_at` en el `detalles_json` del paso a `completada_pendiente_auditoria`).
- **Turnover del mismo día:** si la limpieza se terminó con la pieza **vacía** y el `dirty` llega con el huésped nuevo
  adentro, se conserva la aprobación. Con el anterior adentro, o sin dato, vuelve a la cola como antes.
- **Decisión de Nicolás (08/10/2026):** una pieza aprobada un día anterior que recibe un huésped hoy (`check-in`, ya
  ocupada) queda aprobada hasta el aseo de mañana. Si Recepción la marca sucia antes de que llegue (todavía vacía),
  se respeta.
- Nunca se conserva una rechazada ni una pieza cuya última limpieza la cerró el cierre de la noche sin terminar (v6.19).
- El aseo diario de los que siguen (`stayover`, cada madrugada) y el check-out vuelven a la cola como siempre.

**Antes de subir — consulta Q2** (`build/r1-turnover-diagnostico.sql`, consulta 3), **entre las 13 y las 15 h**: si
alguna fila `turnover` con `todavia_falta_que_llegue = 1` sale con `ocupada = 0`, la parte del turnover funciona desde
el primer día. Si todas salen con `ocupada = 1`, Cloudbeds no marca la pieza vacía entre huéspedes: esa parte queda
inerte (todo sigue como hoy) y hace falta el plan B (dato de las reservas, con SQL). La parte de la llegada sobre una
pieza aprobada antes funciona igual.

**Sin SQL, sin `.env`, sin `vendor/`, sin estáticos, sin cambios en los cron.**

**ZIP** `build/limpieza-v620-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y **la fila de la v6.20 del `CHANGELOG.md` fechada antes de armarlo** (§10 paso 0). 3
archivos: `src/Services/CloudbedsSyncService.php`, `src/Services/HabitacionService.php` y `CHANGELOG.md`. Vuelta atrás:
`build/limpieza-v620-vuelta-atras.zip` (los mismos tres en la v6.19, `fdd661c`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:** badge **v6.20** (incógnito) y `/api/health` 200.

**Verificación al día siguiente** (horas en UTC):

```sql
-- Aprobaciones que el sync conservó, por motivo (desde el deploy).
SELECT JSON_UNQUOTE(JSON_EXTRACT(contexto_json, '$.motivo')) AS motivo, COUNT(*) AS veces
  FROM limpieza_logs_eventos
 WHERE mensaje LIKE 'aprobaci%n conservada:%'
   AND created_at >= '2026-10-09T00:00'
 GROUP BY motivo;

-- Las que todavía volvieron a la cola, por frontdesk (comparar con la consulta 1 del diagnóstico).
SELECT JSON_UNQUOTE(JSON_EXTRACT(contexto_json, '$.frontdesk')) AS frontdesk, COUNT(*) AS veces
  FROM limpieza_logs_eventos
 WHERE mensaje LIKE 'aprobaci%n deshecha:%'
   AND created_at >= '2026-10-09T00:00'
 GROUP BY frontdesk;

-- Las limpiezas terminadas después del deploy traen la anotación de ocupación.
SELECT created_at, entidad_id AS habitacion_id, detalles_json
  FROM limpieza_audit_log
 WHERE accion = 'habitacion.cambiar_estado'
   AND detalles_json LIKE '%"hasta":"completada_pendiente_auditoria"%'
 ORDER BY id DESC
 LIMIT 10;
```

**Verificada el 10/10/2026** (`build/r1-aprobaciones-deshechas-v620.sql`, desde el deploy). Piezas aprobadas que
Cloudbeds marcó `dirty`, por día:

| Día | Conservadas | Volvieron a la cola |
|---|---|---|
| 08/10 (noche) | 2 `aprobada_hoy_ocupada` | 3: 706 y 104 (turnover), 401 INN (check-out) |
| 09/10 | 1 `aprobada_hoy_ocupada` + 2 `turnover_limpiado_vacio` | 0 |
| 10/10 (hasta ~13 h) | 13 `turnover_limpiado_vacio` | 1: 409 |

- **La regla del turnover funciona** (15 piezas conservadas en dos días) y con eso **la Q2 queda respondida en la
  práctica**: Cloudbeds sí marca la pieza vacía entre un huésped y otro. El plan B de R1 no hace falta.
- Las tres del 08/10 se limpiaron **antes** del deploy, sin la anotación de ocupación: volvieron por diseño (la 706 y
  la 104 se limpiaron de nuevo el 09/10).
- **La 409 del 10/10 no es un error de la app.** Según el registro de actividad de Cloudbeds: 06:49 check-out del
  grupo anterior; 07:04–07:11 limpieza (anotada vacía); 07:34 aprobada (la app avisó `clean`); **07:44 Recepción hizo
  el check-in de la reserva nueva en la 409 y a las 07:48 lo deshizo** (Hospedado → Confirmado). El check-in dejó la
  pieza `dirty` y deshacerlo no la devuelve a `clean`, así que a las 07:50 el sync vio una pieza sucia y sin nadie
  hospedado y la devolvió a la cola. Por la API eso es igual a una marca a mano de Recepción. Proceso: al deshacer un
  check-in sobre una pieza limpia, volver a marcarla limpia en Cloudbeds (o «Marcar limpia» en la app).
- `llegada_sobre_aprobacion_anterior` (aprobada un día anterior y llega un huésped) todavía no se dio.
- En el registro de actividad de Cloudbeds la app figura con el usuario de la API key («Rodrigo Jaque Escobar»).

**Vuelta atrás:** subir `build/limpieza-v620-vuelta-atras.zip`. La anotación que ya quedó en el historial no molesta: el
código viejo no la lee.

### 11.23 Release "motivo del rechazo en la re-limpieza + borde por hotel" → v6.21

Pedido de Nicolás (08/10/2026): cuando la trabajadora vuelve a limpiar una pieza rechazada, arriba del checklist tiene
que ver el motivo que escribió la supervisora, y abajo el checklist con los ítems que ella desmarcó en rojo. Antes el
motivo solo llegaba en el texto de la campanita y la ficha no lo mostraba. Lo ve también quien recibe la pieza
reasignada, y solo en la re-limpieza del mismo día y franja (decisión de Nicolás: un rechazo de ayer que nadie rehízo no
se muestra; esa limpieza parte de cero, R4 de la v6.17). Detalle en `docs/checklist.md` §3.8.

Va junto con el borde por hotel (§11.20), en una sola versión (decisión de Nicolás). Rama `v6.21-motivo-rechazo`, desde
`62d4952` (lo que está en prod; no lleva la v7 de `main`). Al integrarla a `main`, su fila del CHANGELOG va debajo de la
de la v7.

**Sin SQL de esquema** (sale de `auditorias` y de `ejecuciones_items.desmarcado_por_auditor`, que ya existen), **sin
`.env`, sin `vendor/`, sin permisos nuevos, sin cambios en los cron, sin bump de `CACHE_VERSION`** (ver §11.20).

**Precheck** (como en la v6.19): bajar de prod los archivos que el ZIP va a pisar y compararlos contra `62d4952`
normalizando `\r`; con eso, armar `build/limpieza-v621-vuelta-atras.zip`.

**ZIP** `build/limpieza-v621-delta.zip`, armado en `build/stage/` con `scripts/zip-stage.ps1` (mezcla docroot y
`app_core/`, así que no sale de un solo `git archive`; se extrae en `public_html/`), con **la fila de la v6.21 del
`CHANGELOG.md` fechada antes de armarlo** (§10 paso 0). 5 archivos:

- `limpieza/assets/css/custom.css` (docroot: la que ve el navegador);
- `limpieza/app_core/public/assets/css/custom.css` (el mismo archivo; de este sale el `?v=`);
- `limpieza/app_core/src/Services/ChecklistService.php`;
- `limpieza/app_core/views/habitacion-detalle.php`;
- `limpieza/app_core/CHANGELOG.md`.

Si antes del deploy se suma algo más a la v6.21, actualizar esta lista con `git diff --name-only 62d4952`.

**Cuándo subir:** a cualquier hora (no toca el cierre de la noche ni el sync).

**Smoke:**

- badge **v6.21** (incógnito); `/api/health` 200;
- en Habitaciones y en Áreas comunes, el borde izquierdo de cada tarjeta en verde agua (Atankalama) o violeta (INN), o
  en el color que tenga cada hotel en Ajustes → Colores, en claro y en oscuro;
- una trabajadora con una pieza en progreso la sigue viendo igual (sin recuadro rojo si no viene de un rechazo).

**Verificación con la primera re-limpieza real** (o con una test room: limpiar, rechazar desmarcando un ítem, «Volver a
limpiar»): arriba del checklist el recuadro «Motivo del rechazo» con el texto y el nombre de la supervisora, y los ítems
desmarcados en rojo con «La supervisora lo desmarcó».

**Vuelta atrás:** subir `build/limpieza-v621-vuelta-atras.zip` (los mismos cinco archivos en la v6.20, `62d4952`).

### 11.24 Release "lo aprobado hoy queda limpio" → v6.22

Origen: el 10/10/2026 la **409** de Atankalama volvió a la cola de Yessica después de aprobada: Recepción hizo el
check-in de la reserva nueva a las 07:44 y lo deshizo a las 07:48; Cloudbeds la dejó `dirty` y sin nadie hospedado, y la
regla de la v6.20 la devolvió a la cola (diagnóstico completo en §11.22). **Decisión de Nicolás:** si una pieza se aprobó
hoy, queda limpia hasta mañana aunque Cloudbeds diga sucia, también si la marca la puso Recepción a mano; en silencio
(sin aviso a las supervisoras) y sin escribirle nada a Cloudbeds. **Única excepción:** el aseo diario hecho con un
huésped alojado cuyo huésped se va ese mismo día (salida anticipada, cambio de pieza) vuelve a la cola para la limpieza
de salida.

**Qué cambia** (`CloudbedsSyncService::motivoParaConservarAprobacion()`, detalle en `docs/cloudbeds.md` §4.x):

- Aprobada hoy + Cloudbeds `dirty` → se conserva (motivo `aprobada_hoy` en el log), salvo que la última limpieza se
  haya terminado con `cb_ocupada = 1` (la anotación de la v6.20) y ahora Cloudbeds la dé vacía.
- Se dejan de usar los motivos `aprobada_hoy_ocupada` y `turnover_limpiado_vacio`; `llegada_sobre_aprobacion_anterior`
  (aprobada un día anterior y llega un huésped) sigue igual.
- El sync ya no levanta la alerta `aprobacion_deshecha` ni escribe el WARNING «aprobación deshecha». Las alertas de ese
  tipo que estén activas se siguen resolviendo solas al volver a aprobarse la pieza.
- Siguen igual: el aseo diario de lo aprobado otro día, las rechazadas, las limpiezas que cerró el sistema a las 23:55
  (v6.19) y el barrido de nocheros de las 16:00.

**Sin SQL, sin `.env`, sin `vendor/`, sin estáticos, sin cambios en los cron.**

**ZIP** `build/limpieza-v622-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y **la fila de la v6.22 del `CHANGELOG.md` fechada antes de armarlo** (§10 paso 0). 3
archivos: `src/Services/CloudbedsSyncService.php`, `src/Services/HabitacionService.php` y `CHANGELOG.md`. Vuelta atrás:
`build/limpieza-v622-vuelta-atras.zip` (los mismos tres en la v6.21, `4ce3c5c`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:** badge **v6.22** (incógnito) y `/api/health` 200.

**Verificación al día siguiente:**

```sql
-- Aprobaciones conservadas por motivo desde el deploy (horas en UTC; poner la del deploy).
SELECT JSON_UNQUOTE(JSON_EXTRACT(contexto_json, '$.motivo')) AS motivo,
       COUNT(DISTINCT JSON_UNQUOTE(JSON_EXTRACT(contexto_json, '$.habitacion_id'))) AS piezas
  FROM limpieza_logs_eventos
 WHERE mensaje LIKE 'aprobaci%n conservada:%'
   AND created_at >= '2026-10-11T00:00'
 GROUP BY motivo;

-- No tiene que aparecer ninguna «aprobación deshecha» nueva.
SELECT COUNT(*) AS deshechas
  FROM limpieza_logs_eventos
 WHERE mensaje LIKE 'aprobaci%n deshecha:%'
   AND created_at >= '2026-10-11T00:00';
```

**Verificada el 11/10/2026** (~18:50 Chile, consultas de Nicolás con la base `cat6852_australia.` antepuesta; sin ella
phpMyAdmin da #1109). Desde las 21:00 del 10/10:

- **7** piezas conservadas con el motivo `aprobada_hoy`: aprobadas el mismo día que Cloudbeds las marcó sucias, que
  antes de la v6.22 habrían vuelto a la cola (como la 409 del 10/10). La regla de la v6.20
  (`llegada_sobre_aprobacion_anterior`) no se dio en esa ventana.
- **0** «aprobación deshecha». La v6.22 sacó ese aviso del código, así que esta consulta no prueba la regla: solo
  confirma que en prod no corre el código de antes.

**Vuelta atrás:** subir `build/limpieza-v622-vuelta-atras.zip`. No hay datos que deshacer.

### 11.25 Release "calidad solo con la pieza aprobada y producción de Recepción" → v7.1

Pedido de Nicolás (10/10/2026, el mismo día de la v7): «calidad de la supervisora y producción para los
recepcionistas». **Decisiones:**

- **Calidad de la supervisora:** solo cuentan los SÍ/NO de Recepción hechos con la pieza **Aprobada o Aprobada c/obs.**
  (`revisiones_entrega.estado_pieza`). Un NO a una pieza que ya se ensució no le baja la calidad a quien aprobó su
  última limpieza. Se calcula al leer: corrige también lo registrado desde la v7.
- **Producción de Recepción:** por recepcionista, **una por limpieza** (revisar otra vez la misma pieza sin re-limpieza
  no suma; dentro de una limpieza el NO manda). Tabla «Por recepcionista» en la sección «Inspección pre-entrega» de
  Reportes y pestaña «Recepción» del Excel mensual (un bloque por hotel y el total).

Detalle en [revision-entrega.md](revision-entrega.md) §3b y [kpis-sueldos.md](kpis-sueldos.md) (KPI S2.4 y Rol C).

**Sin SQL** (usa columnas que ya trajo la v7), sin `.env`, sin `vendor/`, sin estáticos, sin cambios en los cron.

**ZIP** `build/limpieza-v71-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` y **la fila
de la v7.1 del `CHANGELOG.md` fechada antes de armarlo** (§10 paso 0). 5 archivos:
`src/Services/{ReportesService,RevisionEntregaService}.php`, `src/Controllers/ReportesController.php` (solo un
comentario), `views/reportes.php` y `CHANGELOG.md`. Vuelta atrás: `build/limpieza-v71-vuelta-atras.zip` (los mismos cinco
en la v7, `cf03ce9`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:** badge **v7.1** (incógnito), `/api/health` 200, y en Reportes (Admin, «Hoy») la sección «Inspección
pre-entrega» con la tabla «Por recepcionista»; el Excel mensual trae la pestaña «Recepción».

**Vuelta atrás:** subir `build/limpieza-v71-vuelta-atras.zip`. No hay datos que deshacer.

### 11.26 Release "Reportes en pestañas" → v7.2

> Sale en el deploy combinado de §11.29 (un solo SQL y un solo ZIP); el ZIP suelto de esta sección no se arma.

Pedido de Nicolás (10/10/2026): «la sección Reportes creció mucho; la vamos a dividir en pestañas dedicadas:
trabajadores, supervisoras, recepción y reportes mensuales». **Decisiones (plan aprobado el 10/10):**

- **Cuatro pestañas** con los mismos bloques de antes, sin cambiar su contenido: **Trabajadores** (8 tarjetas de KPI,
  detalle por trabajadora, ficha) · **Supervisoras** («Supervisora · Inspección», que sigue exigiendo
  `reportes.ver_supervisoras`, e «Inspecciones pendientes al corte») · **Recepción** (inspección pre-entrega) ·
  **Mensual** (resumen por trabajador y resumen de inspecciones).
- **Carga perezosa:** cada pestaña pide sus datos al abrirse; un cambio de filtro recarga solo la abierta. Antes la
  pantalla lanzaba 6 consultas pesadas al entrar.
- **La pestaña va en la URL** (`/reportes#mensual`), Trabajadores por defecto. **Un solo mes** en Mensual para los dos
  resúmenes (antes cada uno tenía el suyo); es el que propone el Excel.
- **Vista guiada:** un recorrido por pestaña. Los pasos de una pestaña cerrada usan el modo «diálogo» del motor (la
  franja pide tocar la pestaña y la ayuda sigue sola); el motor ahora también lleva a la vista el ancla de un
  diálogo (`vista-guiada.js`, función `llevarAVista`).

- **Cuadro nuevo en Mensual** (pedido de Nicolás, 10/10): «Inspección pre-entrega del mes», solo el total y cuántas hizo
  cada recepcionista (una por limpieza, el mismo conteo que la hoja «Recepción» del Excel). Endpoint nuevo
  `GET /api/reportes/recepcion-mensual` (`reportes.ver`), lee solo `revisiones_entrega`.

**Sin SQL**, sin `.env`, sin `vendor/`, sin cambios en los cron. Sin permisos nuevos.

**ZIP** `build/limpieza-v72-delta.zip`, con la fila de la v7.2 del `CHANGELOG.md` fechada antes de armarlo (§10 paso 0):
- `limpieza/app_core/`: `views/reportes.php`, `src/Support/Tours.php`, `src/Controllers/ReportesController.php`,
  `src/Services/RevisionEntregaService.php`, `src/Core/Kernel.php`, `CHANGELOG.md` y
  `public/assets/vista-guiada/vista-guiada.js` (la copia de `app_core`, §10).
- **Docroot** `limpieza/assets/vista-guiada/vista-guiada.js` (la que sirve el navegador; `layout.php` le pone
  `?v=filemtime`, así que no hace falta tocar `sw.js`).

Vuelta atrás: `build/limpieza-v72-vuelta-atras.zip` (los mismos archivos en la v7.1, `4d5a48d`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:** badge **v7.2** (incógnito), `/api/health` 200, y en Reportes (Admin): se ven las 4 pestañas; cada una
muestra sus bloques (Mensual con el cuadro «Inspección pre-entrega del mes»); recargar con `#mensual` abre Mensual; el «?» de Reportes ofrece los 4 recorridos.

**Vuelta atrás:** subir `build/limpieza-v72-vuelta-atras.zip`. No hay datos que deshacer.

### 11.27 Release "listas de selección, sin cuadros de texto" → v7.3

> Sale en el deploy combinado de §11.29 (un solo SQL y un solo ZIP); el ZIP suelto de esta sección no se arma.

Pedido de gerencia (10/10/2026): «todos los check list y tablas tipo selección de alguna opción, como cuando se rechaza
una habitación o cuando hay que dar la razón de por qué se cambió la habitación, se puedan editar desde Ajustes y no
tengan cuadro de texto, solo selección». **Decisiones de Nicolás (plan aprobado el 10/10):**

- **Rechazo:** motivo obligatorio de la lista «rechazo» + los ítems fallidos de siempre. Se guarda en
  `auditorias.motivo_id` y el nombre en `comentario` (lo siguen mostrando la re-limpieza, el aviso y el historial).
- **Aprobar con observación:** sin lista ni texto; **la observación son las casillas desmarcadas** (al menos una). El
  comentario lo arma el sistema («Observado: …»). Quien tenga `aprobar_con_observacion` pero no
  `editar_checklist_durante_auditoria` deja de ver ese botón (ver precheck).
- **Saltar** («No puedo limpiarla ahora»): lista «saltar», sin «Otro» con texto.
- **Reasignar:** motivo **obligatorio** de la lista «reasignar», también al **arrastrar** en el tablero (ventana «¿Por
  qué la cambias?»; «Cancelar» deja la pieza donde estaba).
- **NO de Recepción:** sin «Observaciones» escritas (motivo + foto). Sus motivos pasan a editarse con las demás listas.
- **Dónde se editan:** Ajustes → **Checklists y listas**, pestaña «Listas». Permiso nuevo **`listas.editar`, solo
  Admin** (la Supervisora deja de editar los motivos del NO; aceptado por Nicolás). Las opciones no se borran: se
  desactivan; cada lista conserva al menos una activa.
- Los endpoints viejos `/api/revision-entrega/motivos*` se eliminan (los reemplaza `/api/listas/*`).

Detalle en [ajustes.md](ajustes.md) §2.3, [auditoria.md](auditoria.md) y [api-endpoints.md](api-endpoints.md) §18b.

**Va DESPUÉS de la v7.2** (la rama `v7.3-listas-opciones` sale de ella): si la v7.2 todavía no se subió, se suben juntas
en este orden.

#### Precheck (phpMyAdmin, antes de todo)

```sql
-- 1) Roles que hoy aprueban con observación pero NO pueden desmarcar casillas: con la v7.3 dejarían de poder
--    aprobar con observación. Esperado: vacío (en el seed, Supervisora y Recepción tienen los dos).
SELECT r.nombre FROM limpieza_roles r
  JOIN limpieza_rol_permisos rp ON rp.rol_id = r.id AND rp.permiso_codigo = 'auditoria.aprobar_con_observacion'
 WHERE NOT EXISTS (SELECT 1 FROM limpieza_rol_permisos x
                    WHERE x.rol_id = r.id AND x.permiso_codigo = 'auditoria.editar_checklist_durante_auditoria');

-- 2) Quiénes editan hoy los motivos del NO (revision_entrega.configurar): los que no son Admin dejan de editarlos.
SELECT r.nombre FROM limpieza_roles r
  JOIN limpieza_rol_permisos rp ON rp.rol_id = r.id AND rp.permiso_codigo = 'revision_entrega.configurar';

-- 3) La migración no debe estar corrida. Esperado: 0.
SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'limpieza_listas_opciones';
```

#### SQL (phpMyAdmin, ANTES de subir el código)

```sql
CREATE TABLE IF NOT EXISTS limpieza_listas_opciones (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    lista       VARCHAR(30) NOT NULL CHECK (lista IN (
        'rechazo', 'saltar', 'reasignar', 'nota_recepcion', 'ticket_tipo', 'ticket_respuesta'
    )),
    nombre      VARCHAR(60) NOT NULL,
    activo      TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    orden       INT NOT NULL DEFAULT 0,
    created_at  VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE KEY uq_listas_opciones_nombre (lista, nombre),
    KEY idx_listas_opciones_lista (lista, orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE limpieza_motivos_revision_entrega ADD COLUMN orden INT NOT NULL DEFAULT 0;

-- Orden inicial de los motivos del NO: alfabético con «Otro» al final.
UPDATE limpieza_motivos_revision_entrega m
  JOIN (SELECT id, ROW_NUMBER() OVER (ORDER BY (LOWER(nombre) = 'otro'), nombre COLLATE utf8mb4_spanish_ci) AS rn
          FROM limpieza_motivos_revision_entrega) x ON x.id = m.id
   SET m.orden = x.rn;

ALTER TABLE limpieza_auditorias
  ADD COLUMN motivo_id INT NULL,
  ADD CONSTRAINT fk_limpieza_auditorias_motivo FOREIGN KEY (motivo_id) REFERENCES limpieza_listas_opciones(id) ON DELETE RESTRICT;

INSERT INTO limpieza_permisos (codigo, descripcion, categoria, scope) VALUES
  ('listas.editar', 'Editar las listas de selección: motivos de rechazo, de saltar y de reasignar una habitación, y los del NO de Recepción (Ajustes → Checklists y listas)', 'Checklists', 'global');
-- Solo el rol que administra la matriz de permisos (Admin).
INSERT INTO limpieza_rol_permisos (rol_id, permiso_codigo)
  SELECT DISTINCT rol_id, 'listas.editar' FROM limpieza_rol_permisos WHERE permiso_codigo = 'permisos.asignar_a_rol';
UPDATE limpieza_permisos
   SET descripcion = 'Configurar la inspección pre-entrega: si un NO devuelve la pieza a sucia (Ajustes → Inspección pre-entrega). Los motivos de un NO se editan con listas.editar'
 WHERE codigo = 'revision_entrega.configurar';

INSERT INTO limpieza_listas_opciones (lista, nombre, orden) VALUES
  ('rechazo', 'Baño sucio', 1), ('rechazo', 'Cama mal hecha o sábanas sucias', 2), ('rechazo', 'Piso o superficies sucias', 3),
  ('rechazo', 'Basura sin retirar', 4), ('rechazo', 'Faltan amenities o toallas', 5), ('rechazo', 'Mal olor', 6),
  ('rechazo', 'Algo roto o no funciona', 7), ('rechazo', 'Otro', 8),
  ('saltar', 'Huésped no ha salido', 1), ('saltar', 'Falta un insumo', 2), ('saltar', 'Requiere mantención', 3), ('saltar', 'Otro', 4),
  ('reasignar', 'Sobrecarga de trabajo', 1), ('reasignar', 'Ausencia o atraso', 2), ('reasignar', 'Cambio de prioridad', 3), ('reasignar', 'Otro', 4);
```

Es lo mismo que hace `scripts/migrate-add-listas-opciones.php` (probado dos veces seguidas sobre una copia del banco y
en `MigracionListasOpcionesTest`). Comprobación: `/api/health` → `checks.esquema.ok: true`.

#### ZIP

`build/limpieza-v73-delta.zip`, con la fila de la v7.3 del `CHANGELOG.md` fechada antes de armarlo (§10 paso 0). Todo va a
`limpieza/app_core/` (no hay estáticos de `public/`: el JS nuevo vive en `views/recursos/`, que sirve PHP):
- `CHANGELOG.md`; `database/seeds/{permisos,listas_opciones}.php` (el verificador de esquema lee los permisos);
  `docs/database-schema{,.mariadb}.sql` (los lee el verificador).
- `scripts/{migrate-add-listas-opciones,migrate-add-revision-entrega,seed}.php`.
- `src/Controllers/{AsignacionesController,AuditoriaController,ChecklistsController,ListasOpcionesController,PaginasController,RevisionEntregaController}.php`,
  `src/Core/Kernel.php`, `src/Services/{AsignacionService,AuditoriaService,ChecklistService,ListasOpcionesException,ListasOpcionesService,RevisionEntregaService}.php`,
  `src/Support/Tours.php`.
- `views/{ajustes,ajustes-checklists,ajustes-revision-entrega,asignaciones,auditoria-detalle,habitacion-detalle,home-supervisora,home-trabajador}.php`,
  `views/ajustes/listas-opciones.php`, `views/componentes/modal-inspeccion-pre-entrega.php`,
  `views/recursos/ajustes/listas-opciones.js` y `views/recursos/componentes/modal-inspeccion-pre-entrega.js`.

Las clases nuevas cargan por PSR-4 (el autoload de Composer no es «authoritative»): no hace falta `vendor/`.

Vuelta atrás: `build/limpieza-v73-vuelta-atras.zip` (los mismos archivos en la v7.2; los nuevos se borran a mano). El SQL
puede quedar: es aditivo y la v7.2 no lo lee.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00, y **avisar antes** a supervisoras y Recepción: una pantalla
que quedó abierta desde antes puede responder «Elige una opción de la lista. Si no la ves, recarga la página»; basta
con recargar.

**Smoke:** badge **v7.3** (incógnito), `/api/health` 200 con esquema ok, y como Admin: Ajustes → «Checklists y listas»
→ pestaña «Listas» con 4 tarjetas (rechazo 8, reasignar 4, saltar 4, NO de pre-entrega con los motivos de hoy);
abrir una pieza por inspeccionar y ver que «Rechazar» muestra los motivos y «Aprobar con observación» no pide texto;
en Asignaciones, la ventana de reasignar pide el motivo primero. **No** emitir veredictos de prueba en piezas reales.

### 11.28 Release "mensaje a la mucama y tickets por selección" → v7.4

> Sale en el deploy combinado de §11.29 (un solo SQL y un solo ZIP); el ZIP suelto de esta sección no se arma.

Segunda parte del pedido de gerencia (10/10/2026): Nicolás sumó tres cuadros de texto más a «solo selección».
**Decisiones (plan aprobado el 10/10):**

- **Mensaje de Recepción a la mucama** (detalle de la pieza y menú de Habitaciones): lista «nota_recepcion», **se pueden
  elegir varias** (se guardan unidas con « · » en `habitaciones.nota_recepcion`; el push y los movimientos no cambian).
- **Nuevo ticket:** «Tipo de problema» de la lista «ticket_tipo» en vez de la descripción escrita (y sin dictado). El
  nombre del tipo es el título y la descripción; se guarda `tickets.tipo_id`. La foto sigue opcional y es lo que
  explica un «Otro». Novedades recibe el ticket igual que antes (título/descripción = el tipo).
- **Comentarios de un ticket:** respuesta de la lista «ticket_respuesta» (se guarda el nombre).
- Las tres listas se editan en Ajustes → Checklists y listas (grupos «Recepción» y «Tickets»), con `listas.editar`.
- El copilot (apagado) puede seguir creando tickets con texto: solo la pantalla exige el tipo.

**Va DESPUÉS de la v7.3** (usa `listas_opciones`). Si se suben juntas, primero el SQL de §11.27 y después este.

#### SQL (phpMyAdmin, ANTES de subir el código)

```sql
ALTER TABLE limpieza_tickets
  ADD COLUMN tipo_id INT NULL,
  ADD CONSTRAINT fk_limpieza_tickets_tipo FOREIGN KEY (tipo_id) REFERENCES limpieza_listas_opciones(id) ON DELETE RESTRICT;

INSERT INTO limpieza_listas_opciones (lista, nombre, orden) VALUES
  ('nota_recepcion', 'Cama extra', 1), ('nota_recepcion', 'Cuna', 2), ('nota_recepcion', 'Cambio en la cantidad de camas', 3),
  ('nota_recepcion', 'Salida tardía', 4), ('nota_recepcion', 'Revisar antes de entrar', 5), ('nota_recepcion', 'Llega pronto un huésped', 6),
  ('ticket_tipo', 'Luz o ampolleta', 1), ('ticket_tipo', 'Fuga o problema de agua', 2), ('ticket_tipo', 'Baño o WC', 3),
  ('ticket_tipo', 'Electricidad o enchufe', 4), ('ticket_tipo', 'TV o control', 5), ('ticket_tipo', 'Calefacción o aire', 6),
  ('ticket_tipo', 'Cerradura o puerta', 7), ('ticket_tipo', 'Mueble roto', 8), ('ticket_tipo', 'Otro', 9),
  ('ticket_respuesta', 'Recibido, lo reviso', 1), ('ticket_respuesta', 'En reparación', 2), ('ticket_respuesta', 'Falta un repuesto', 3),
  ('ticket_respuesta', 'Necesito acceso a la habitación', 4), ('ticket_respuesta', 'Listo, revisar', 5);

UPDATE limpieza_permisos
   SET descripcion = 'Editar las listas de selección: motivos de rechazo, de saltar y de reasignar una habitación, del NO de Recepción, mensajes a la mucama y tipos y respuestas de tickets (Ajustes → Checklists y listas)'
 WHERE codigo = 'listas.editar';
```

`scripts/migrate-add-listas-opciones.php` hace lo mismo (y lo de §11.27) si se corre en una base sin estas listas.
Comprobación: `/api/health` → `checks.esquema.ok: true`.

#### ZIP

`build/limpieza-v74-delta.zip` (CHANGELOG con la fila de la v7.4 fechada antes, §10 paso 0). Todo a `limpieza/app_core/`:
- `CHANGELOG.md`, `database/seeds/{permisos,listas_opciones}.php`, `docs/database-schema{,.mariadb}.sql`,
  `scripts/migrate-add-listas-opciones.php`.
- `src/Controllers/{HabitacionesController,TicketsController}.php`, `src/Services/{ListasOpcionesService,TicketService}.php`,
  `src/Support/Tours.php`.
- `views/{ajustes,ajustes-checklists,habitacion-detalle,habitaciones,tickets}.php`,
  `views/componentes/modal-ticket-nuevo.php`, `views/recursos/ajustes/listas-opciones.js`,
  `views/recursos/componentes/modal-ticket-nuevo.js`, `views/recursos/tickets/tickets.js`.

Vuelta atrás: `build/limpieza-v74-vuelta-atras.zip` (los mismos archivos en la v7.3). El SQL puede quedar.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00, avisando a Recepción y a quienes reportan tickets que
recarguen la app (una pantalla abierta de antes responde «Elige … de la lista. Si no la ves, recarga la página»).

**Smoke:** badge **v7.4** (incógnito), `/api/health` 200 con esquema ok; Ajustes → «Checklists y listas» → «Listas»
con los grupos Recepción (2 tarjetas) y Tickets (2); abrir el «Nuevo ticket» y ver «Tipo de problema» sin cuadro de
texto (sin enviarlo); en el detalle de una pieza, «Agregar nota para la mucama» muestra los mensajes para elegir.

### 11.29 Deploy combinado → v7.4 (v7.2 + v7.3 + v7.4)

> **Decisión de Nicolás (10/10/2026):** las tres versiones suben juntas, con un solo SQL y un solo ZIP. Qué trae cada
> una y por qué: §11.26 (Reportes en pestañas), §11.27 (listas de selección) y §11.28 (mensaje a la mucama y tickets).
> Los ZIP sueltos de esas secciones no se arman. En el CHANGELOG quedan las tres filas con la misma fecha y el badge
> muestra **v7.4**.

**Lista de archivos** = `git diff --name-only 4d5a48d HEAD` (4d5a48d = v7.1, lo que está arriba), menos `docs/` y
`tests/`, más los dos `docs/database-schema*.sql` (los lee el verificador de esquema). Sin `.env`, sin `vendor/` (las
clases nuevas cargan por PSR-4) y sin cambios en los cron.

**Probado el 10/10** en MariaDB 10.6 (Docker) sobre una base creada con el código de producción (`4d5a48d`, `init-db`
+ `seed`): el precheck dio 1) vacío, 2) Admin y Supervisora, 3) 0; el SQL corrió sin errores; el verificador de la v7.4
dio «al día»; y el servicio de listas funcionó contra MariaDB (crear, duplicado sin distinguir mayúsculas ni tildes,
renombrar, desactivar, ordenar el NO, varios mensajes, ticket con tipo, FK). `scripts/migrate-add-listas-opciones.php`
dejó lo mismo sobre otra base v7.1 y corrió dos veces seguidas sin error.

#### Pasos

1. **Cuándo:** fuera de 15:45–16:05 y de 23:45–00:00. **Avisar antes** a supervisoras, Recepción y quienes reportan
   tickets que recarguen la app cuando termine: una pantalla abierta desde antes responde «Elige … de la lista. Si no la
   ves, recarga la página».
2. **Precheck** (phpMyAdmin, solo lee): `build/limpieza-v74-precheck.sql` (= el de §11.27). Esperado: 1) vacío;
   2) los roles que hoy editan los motivos del NO (los que no son Admin dejan de editarlos: aceptado); 3) `0`. Si 1) no
   sale vacío, parar y avisar: ese rol dejaría de poder aprobar con observación.
3. **SQL** (phpMyAdmin, **antes del ZIP**, una sola vez): `build/limpieza-v74.sql` = §11.27 y después §11.28.
4. **ZIP** `build/limpieza-v74-delta.zip`: descomprimir en el PC y arrastrar `limpieza/` sobre `public_html/` en
   FileZilla (binario). 45 archivos van a `limpieza/app_core/` y 1 al docroot
   (`limpieza/assets/vista-guiada/vista-guiada.js`; `layout.php` le pone `?v=filemtime`, no hace falta tocar `sw.js`):
   - `CHANGELOG.md`; `database/seeds/{listas_opciones,permisos}.php`; `docs/database-schema{,.mariadb}.sql`;
     `public/assets/vista-guiada/vista-guiada.js` (la copia de `app_core`, §10).
   - `scripts/{migrate-add-listas-opciones,migrate-add-revision-entrega,seed}.php`.
   - `src/Controllers/{Asignaciones,Auditoria,Checklists,Habitaciones,ListasOpciones,Paginas,Reportes,RevisionEntrega,Tickets}Controller.php`,
     `src/Core/Kernel.php`,
     `src/Services/{AsignacionService,AuditoriaService,ChecklistService,ListasOpcionesException,ListasOpcionesService,RevisionEntregaService,TicketService}.php`,
     `src/Support/Tours.php`.
   - `views/{ajustes,ajustes-checklists,ajustes-revision-entrega,asignaciones,auditoria-detalle,habitacion-detalle,habitaciones,home-supervisora,home-trabajador,reportes,tickets}.php`,
     `views/ajustes/listas-opciones.php`, `views/componentes/{modal-inspeccion-pre-entrega,modal-ticket-nuevo}.php`,
     `views/recursos/ajustes/listas-opciones.js`,
     `views/recursos/componentes/{modal-inspeccion-pre-entrega,modal-ticket-nuevo}.js`, `views/recursos/tickets/tickets.js`.
5. **Esquema:** `/api/health` 200 con `checks.esquema.ok: true`.

**Smoke** (Admin, incógnito; **sin** emitir veredictos, reasignar, crear tickets ni dejar mensajes en piezas reales):
- Badge **v7.4**.
- Reportes: las 4 pestañas; Mensual con el cuadro «Inspección pre-entrega del mes»; recargar con `#mensual` abre
  Mensual.
- Ajustes → «Checklists y listas» → pestaña «Listas»: grupos Supervisora (Rechazar 8, Cambiar de persona 4),
  Trabajadora (No puedo limpiarla ahora 4), Recepción (NO de la inspección pre-entrega con los motivos de hoy, Mensaje a
  la mucama 6) y Tickets (Tipo de problema 9, Respuestas 5).
- Una pieza por inspeccionar: «Rechazar» muestra los motivos y «Aprobar con observación» no pide texto (cerrar sin
  confirmar). Asignaciones: la ventana de reasignar pide el motivo primero (cancelar).
- «Nuevo ticket» muestra «Tipo de problema» sin cuadro de texto, y «Agregar nota para la mucama» muestra los mensajes
  para elegir (cerrar sin enviar).

**Vuelta atrás:** subir `build/limpieza-v74-vuelta-atras.zip`: los 39 archivos que ya existían, tal como están en la
v7.1 (`4d5a48d`), incluida la copia del docroot. Los 7 nuevos (`ListasOpciones*`, `listas_opciones.php`,
`migrate-add-listas-opciones.php`, `views/ajustes/listas-opciones.php` y su `.js`) pueden quedar: la v7.1 no los
carga. El SQL también puede quedar: es aditivo y el verificador solo reclama lo que falta. Lo registrado mientras
estuvo la v7.4 sigue legible en la v7.1 (motivos y tipos quedan como texto en `comentario`, `titulo` y
`nota_recepcion`).

### 11.30 Release "motivo al cambiar de persona un área + ayuda al día" → v7.4.1

> Sale en el deploy combinado de §11.32 (con la otra de esta pareja, un solo ZIP); el ZIP suelto de esta sección no se arma.

Pedido de Nicolás (10/10/2026, después del deploy de la v7.4): revisar si las áreas comunes funcionan igual y si la
ayuda guiada quedó bien. **Decisiones:**

- **Áreas comunes:** las áreas no están en Asignaciones; se mandan con «Pedir limpieza». Si ese día el área ya la tiene
  otra persona y esa limpieza no está hecha (pendiente, en progreso o rechazada; en otra fecha, cualquier
  preasignación), pedírsela a otra es cambiarla de persona y ahora pide el motivo de la lista «reasignar», igual que en
  Asignaciones (punto 3 aprobado por Nicolás). Queda como `asignacion.reasignar` con el motivo. A la misma persona, o
  una nueva limpieza de un área ya limpia, sigue sin motivo. Detalle en [areas-comunes.md](areas-comunes.md).
- **Ayuda guiada:** el paso «Si la respuesta es NO» de Habitaciones ya no habla de observaciones escritas (desde la v7.3
  el NO es motivo y foto); el de arrastrar en Asignaciones avisa que al soltar se elige el motivo; el de Áreas comunes
  explica el motivo al cambiar de persona. Recorridos probados en el banco con cada rol (Supervisora, Admin, Recepción).

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/`, sin cambios en los cron.

**ZIP** `build/limpieza-v741-delta.zip`, con la fila de la v7.4.1 del `CHANGELOG.md` fechada antes de armarlo (§10 paso 0).
6 archivos a `limpieza/app_core/`: `CHANGELOG.md`, `src/Controllers/EspaciosController.php`,
`src/Services/EspacioService.php`, `src/Support/Tours.php`, `views/espacios.php` y `views/home-trabajador.php` (solo un
comentario). Vuelta atrás: `build/limpieza-v741-vuelta-atras.zip` (los mismos seis en la v7.4, `fed2641`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:** badge **v7.4.1** (incógnito), `/api/health` 200, y en Áreas comunes, en un área que hoy tiene alguien sin
terminar, «Pedir limpieza» muestra «¿Por qué la cambias de persona?» y «La tiene hoy» junto a esa persona (cerrar sin
elegir). El «?» de Habitaciones → «Inspeccionar la pieza» → paso 2 dice «Eliges el motivo de la lista y puedes sumar una
foto».

**Vuelta atrás:** subir `build/limpieza-v741-vuelta-atras.zip`. No hay datos que deshacer.

### 11.31 Release "habitación de prueba" → v7.5

> Sale en el deploy combinado de §11.32 (con la otra de esta pareja, un solo ZIP); el ZIP suelto de esta sección no se arma.

Pedido de Nicolás (10/10/2026): «crear una habitación de prueba que no afecte a Cloudbeds, para poder hacer los
smoke test sin afectar al proceso». **Decisiones (plan aprobado el 11/10):**

- **Una «PRUEBA» por hotel** (`habitaciones.es_prueba = 1`), sin `cloudbeds_room_id`, del tipo con más piezas de
  ese hotel (usa su checklist). Nace «Aprobada»; al asignarla pasa a sucia.
- **Solo la ve quien tiene `habitaciones.ver_prueba`** (permiso nuevo, solo Admin; se puede dar a otro rol desde
  Roles y permisos) y **solo se le asigna a esa gente** (403 `HABITACION_DE_PRUEBA`).
- **Nunca le escribe a Cloudbeds** (sin roomID + freno explícito) y el import de inventario nunca la vincula.
- **Fuera de todo lo que mide o reparte:** auto-asignar, KPIs/Reportes/Excel/bono/inspectoras/«Calidad», correo de
  las 23:50, producción de Recepción, Inicio y alertas predictivas.
- **Avisos silenciados:** sin alertas ni push a supervisoras; sus tickets no avisan ni van a **Novedades**. A quien
  prueba sí le llegan los suyos (asignación, nota, rechazo).
- **«Asignármela para probar»** en el detalle de la PRUEBA (decisión de Nicolás, 11/10): quien tiene el permiso y puede
  asignar se la asigna para hoy sin tener turno (darle turno al Admin dispararía alertas predictivas).

Detalle en [habitacion-prueba.md](habitacion-prueba.md).

#### Precheck (phpMyAdmin, solo lee)

```sql
-- 1) La columna no debe existir. Esperado: 0.
SELECT COUNT(*) FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_habitaciones' AND column_name = 'es_prueba';

-- 2) No debe haber una pieza «PRUEBA». Esperado: vacío.
SELECT h.id, ho.codigo, h.numero FROM cat6852_australia.limpieza_habitaciones h
  JOIN cat6852_australia.limpieza_hoteles ho ON ho.id = h.hotel_id
 WHERE h.numero = 'PRUEBA';

-- 3) El tipo que va a tomar la «PRUEBA» de cada hotel (el primero de cada uno: el de más piezas).
SELECT ho.codigo, th.nombre, COUNT(*) AS piezas
  FROM cat6852_australia.limpieza_habitaciones h
  JOIN cat6852_australia.limpieza_hoteles ho ON ho.id = h.hotel_id
  JOIN cat6852_australia.limpieza_tipos_habitacion th ON th.id = h.tipo_habitacion_id
 WHERE h.activa = 1 AND h.es_espacio_comun = 0
 GROUP BY ho.codigo, th.nombre
 ORDER BY ho.codigo, piezas DESC;
```

#### SQL (phpMyAdmin con `cat6852_australia` elegida en el panel izquierdo, ANTES del ZIP)

```sql
ALTER TABLE limpieza_habitaciones ADD COLUMN es_prueba TINYINT NOT NULL DEFAULT 0 CHECK (es_prueba IN (0, 1));

INSERT INTO limpieza_permisos (codigo, descripcion, categoria, scope) VALUES
  ('habitaciones.ver_prueba', 'Ver y usar la habitación de prueba «PRUEBA» de cada hotel (sin Cloudbeds, fuera de KPIs y avisos); solo se le asigna a quien tiene este permiso', 'Habitaciones', 'global');
-- Solo el rol que administra la matriz de permisos (Admin).
INSERT INTO limpieza_rol_permisos (rol_id, permiso_codigo)
  SELECT DISTINCT rol_id, 'habitaciones.ver_prueba' FROM limpieza_rol_permisos WHERE permiso_codigo = 'permisos.asignar_a_rol';

-- Una «PRUEBA» por hotel con piezas, del tipo con más piezas de ese hotel (mismo criterio que la migración PHP).
INSERT INTO limpieza_habitaciones (hotel_id, numero, tipo_habitacion_id, estado, activa, es_espacio_comun, es_prueba)
SELECT ho.id, 'PRUEBA',
       (SELECT h.tipo_habitacion_id FROM limpieza_habitaciones h
         WHERE h.hotel_id = ho.id AND h.activa = 1 AND h.es_espacio_comun = 0
         GROUP BY h.tipo_habitacion_id ORDER BY COUNT(*) DESC, h.tipo_habitacion_id LIMIT 1),
       'aprobada', 1, 0, 1
  FROM limpieza_hoteles ho
 WHERE EXISTS (SELECT 1 FROM limpieza_habitaciones h WHERE h.hotel_id = ho.id AND h.activa = 1 AND h.es_espacio_comun = 0);
```

Comprobación: `SELECT ho.codigo, h.numero, h.estado, h.cloudbeds_room_id FROM cat6852_australia.limpieza_habitaciones h
JOIN cat6852_australia.limpieza_hoteles ho ON ho.id = h.hotel_id WHERE h.es_prueba = 1;` → una fila por hotel, «PRUEBA»,
`aprobada`, roomID vacío. Es lo mismo que hace `scripts/migrate-add-habitacion-prueba.php`.

**El SQL va antes del ZIP y el ZIP no se sube sin el SQL:** el código nuevo lee `es_prueba` en Habitaciones,
Asignaciones, Inspección, Reportes e Inicio.

#### ZIP

`build/limpieza-v75-delta.zip`, con la fila de la v7.5 del `CHANGELOG.md` fechada antes de armarlo (§10 paso 0). Todo a
`limpieza/app_core/` (sin estáticos de `public/`):
- `CHANGELOG.md`, `database/seeds/permisos.php`, `docs/database-schema{,.mariadb}.sql` (los lee el verificador),
  `scripts/migrate-add-habitacion-prueba.php`.
- `src/Controllers/{Asignaciones,Auditoria,Habitaciones,Home,Tickets}Controller.php`, `src/Models/Habitacion.php`.
- `src/Services/{AlertasPredictivasService,AsignacionService,AuditoriaService,ChecklistService,CierreDiaService,CloudbedsSyncService,HabitacionService,HabitacionesPrueba,HomeService,InventarioImportService,ReportesService,RevisionEntregaService,TicketService}.php`.
- `views/{auditoria-detalle,habitacion-detalle,habitaciones}.php`.

27 archivos (2 nuevos: `HabitacionesPrueba.php` y la migración; cargan por PSR-4, sin `vendor/`).

Vuelta atrás: `build/limpieza-v75-vuelta-atras.zip` (los mismos archivos en la v7.4.1, `23fcc67`; los nuevos pueden
quedar, nadie los carga). El SQL puede quedar: la v7.4.1 no lee `es_prueba` y el verificador solo reclama lo que falta.
Ojo: con la vuelta atrás la «PRUEBA» aparecería como una pieza más (sin Cloudbeds); si se vuelve atrás, desactivarla con
`UPDATE cat6852_australia.limpieza_habitaciones SET activa = 0 WHERE es_prueba = 1;`.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:** badge **v7.5** (incógnito) y `/api/health` 200 con esquema ok. Como Admin: Habitaciones muestra «PRUEBA»
en cada hotel con la etiqueta «Sin Cloudbeds», y al abrirla, «De prueba · sin Cloudbeds». Con un usuario sin el
permiso (p. ej. una supervisora, en otra ventana de incógnito): no aparece en Habitaciones, Asignaciones ni
Inspección. Primera prueba completa: abrir «PRUEBA» → «Asignármela para probar» → «Comenzar limpieza» (mínimo 3
minutos) → inspeccionarla y aprobarla; en Reportes no suma. Detalle en [habitacion-prueba.md](habitacion-prueba.md).

### 11.32 Deploy combinado → v7.5 (v7.4.1 + v7.5)

> **Decisión de Nicolás (11/10/2026):** la v7.4.1 (§11.30) y la v7.5 (§11.31) suben juntas: un solo SQL (el de la
> v7.5; la v7.4.1 no lleva) y un solo ZIP contra la v7.4 que está arriba (`fed2641`). Los ZIP sueltos de esas secciones
> no se arman. En el CHANGELOG quedan las dos filas con la misma fecha y el badge muestra **v7.5**.

**Lista de archivos** = `git diff --name-only fed2641 HEAD`, menos `docs/` y `tests/`, más los dos
`docs/database-schema*.sql` (los lee el verificador). Sin `.env`, sin `vendor/`, sin estáticos de `public/`, sin
cambios en los cron.

#### Pasos

1. **Cuándo:** fuera de 15:45–16:05 y de 23:45–00:00. Avisar a las supervisoras que en Áreas comunes «Pedir limpieza»
   ahora pide el motivo si el área la tiene otra persona sin terminar.
2. **Precheck** (phpMyAdmin, solo lee): `build/limpieza-v75-precheck.sql` (= §11.31). Esperado: 1) `0`; 2) vacío;
   3) el tipo con más piezas de cada hotel (el primero de cada uno es el que tomará su «PRUEBA»).
3. **SQL** (phpMyAdmin con `cat6852_australia` elegida en el panel izquierdo, **antes del ZIP**, una sola vez):
   `build/limpieza-v75.sql` (= §11.31). Comprobación: la consulta de §11.31 da una «PRUEBA» por hotel.
4. **ZIP** `build/limpieza-v75-delta.zip`: descomprimir en el PC y arrastrar `limpieza/` sobre `public_html/` en
   FileZilla (binario). 32 archivos, todos a `limpieza/app_core/`:
   - `CHANGELOG.md`, `database/seeds/permisos.php`, `docs/database-schema{,.mariadb}.sql`,
     `scripts/migrate-add-habitacion-prueba.php`.
   - `src/Controllers/{Asignaciones,Auditoria,Espacios,Habitaciones,Home,Tickets}Controller.php`,
     `src/Models/Habitacion.php`, `src/Support/Tours.php`.
   - `src/Services/{AlertasPredictivasService,AsignacionService,AuditoriaService,ChecklistService,CierreDiaService,CloudbedsSyncService,EspacioService,HabitacionService,HabitacionesPrueba,HomeService,InventarioImportService,ReportesService,RevisionEntregaService,TicketService}.php`.
   - `views/{auditoria-detalle,espacios,habitacion-detalle,habitaciones,home-trabajador}.php`.
5. **Esquema:** `/api/health` 200 con `checks.esquema.ok: true`.

**Smoke:** badge **v7.5** (incógnito). Lo de §11.31 (la «PRUEBA» como Admin y su ausencia para una supervisora; la
primera prueba completa con «Asignármela para probar») y lo de §11.30 (Áreas comunes: «Pedir limpieza» en un área que
hoy tiene alguien sin terminar muestra «¿Por qué la cambias de persona?» y «La tiene hoy»; cerrar sin elegir).

**Vuelta atrás:** subir `build/limpieza-v75-vuelta-atras.zip`: los 30 archivos que ya existían, tal como están en la
v7.4 (`fed2641`). Los 2 nuevos (`HabitacionesPrueba.php`, la migración) pueden quedar. El SQL puede quedar, pero
**desactivar las «PRUEBA»** (`UPDATE cat6852_australia.limpieza_habitaciones SET activa = 0 WHERE es_prueba = 1;`):
con la v7.4 aparecerían como una pieza más.

### 11.33 Release "preasignaciones de madrugada y asignadas justas" → v7.5.1

Origen: el 11/10/2026 una supervisora avisó que las habitaciones que preasignó el 10/10 para el día siguiente ya no
estaban cuando llegó la gente («segunda vez que pasa»). Diagnóstico (`build/diagnostico-preasignaciones-2026-10-11.sql`,
consultas de Nicolás): `reconciliarPreasignaciones` retiró **132 de 155** preasignaciones a las **00:00** en punto,
porque las piezas seguían aprobadas del día anterior; el sync las pasó a sucia entre las 00:30 y la 01:30 y las
supervisoras las reasignaron a mano entre las 06:30 y las 08:24. Lo disparó una pantalla abierta a medianoche: el Inicio
de supervisora y el tablero se recargan solos cada minuto y cargan las colas. Pasó también el 28/09 (24), el 04/10 (109)
y el 10/10 (127); los demás días, 0–2.

**Qué cambia** (decisiones de Nicolás, 11/10/2026):

- **Preasignaciones** (`AsignacionService::HORA_RETIRO_PREASIGNACIONES = 6`): una habitación preasignada que sigue
  aprobada se retira recién desde las 06:00; de madrugada queda en la cola tal cual. Las áreas comunes preasignadas
  siguen pasando a sucia a cualquier hora (v6.17.1).
- **Reportes → Asignadas** (`ReportesService::PASADA_A_OTRA_NO_CUENTA_DESDE = '2026-10-01'`): desde los turnos del
  01/10/2026, una asignación sin trabajo que pasó a otra persona no le cuenta a quien la tenía (le bajaba la eficiencia
  por piezas que no tocó). El rechazo sigue igual y septiembre no cambia. Detalle en `docs/kpis-sueldos.md`.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/`, sin cambios en los cron.

**ZIP** `build/limpieza-v751-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y **la fila de la v7.5.1 del `CHANGELOG.md` fechada antes de armarlo** (§10 paso 0). 4
archivos: `CHANGELOG.md`, `src/Services/AsignacionService.php`, `src/Services/ReportesService.php` y
`views/reportes.php`. Vuelta atrás: `build/limpieza-v751-vuelta-atras.zip` (los mismos cuatro en la v7.5, `d08e519`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00, y **antes de la medianoche** para que las preasignaciones de
esa noche ya no se pierdan.

**Smoke:** badge **v7.5.1** (incógnito), `/api/health` 200, y en un PC, en Reportes → Trabajadores → «Ficha de KPIs ·
Trabajador», la ayuda al pasar el mouse sobre el título de la columna «Asignadas» termina en «desde el 01/10/2026
tampoco la que pasó a otra persona sin que la empezaras» (es un `title`: en el teléfono no se ve).

**Verificación al día siguiente:**

```sql
-- Retiros automáticos desde el deploy, con la hora de Chile: ninguno antes de las 06:00.
SELECT JSON_UNQUOTE(JSON_EXTRACT(detalles_json, '$.fecha')) AS dia, COUNT(*) AS retiradas,
       MIN(DATE_FORMAT(DATE_SUB(STR_TO_DATE(LEFT(created_at, 19), '%Y-%m-%dT%H:%i:%s'), INTERVAL 3 HOUR), '%H:%i')) AS primera_cl
  FROM cat6852_australia.limpieza_audit_log
 WHERE accion = 'asignacion.autocancelada'
   AND created_at >= '2026-10-12T03:00'
 GROUP BY dia;
```

Y la consulta 2 del diagnóstico para el día siguiente: las preasignadas tienen que aparecer limpiadas con esa
asignación, no retiradas.

**Verificada el 12/10/2026** (~06:05 Chile, consultas de Nicolás con la base escrita):

- Retiros automáticos desde la medianoche: **1**, a las **06:00** en punto (una pieza que a esa hora seguía aprobada:
  Cloudbeds no la marcó sucia, no necesitaba limpieza). Ninguno antes de las 06:00. Nicolás la ubicó: la habían
  **cerrado por mantención el 11/10**, nadie durmió ahí, así que el retiro fue correcto. En el tablero se veía verde
  (aprobada) y a las 06:00 salió de la cola de su trabajadora. Consultas en
  `build/diagnostico-retiro-0600-2026-10-12.sql`.
- Consulta 2 del diagnóstico, fila del 12/10: **112** preasignadas, **1** retirada por la app, 0 limpiadas todavía (el
  día recién empezaba). Para comparar, las noches con el problema: 04/10 = 109, 10/10 = 127 y 11/10 = 132 retiradas;
  los días normales, 0–2.

**Vuelta atrás:** subir `build/limpieza-v751-vuelta-atras.zip`. No hay datos que deshacer.

### 11.34 Release "tiempo mínimo por área común" → v7.6

Pedido de Nicolás (11/10/2026), al revisar los pendientes: el mínimo de 3 minutos para poder terminar una limpieza hacía
esperar en las áreas chicas (diagnóstico del 08/10: 212 de 609 áreas cerraron justo entre 3 y 4 min, y 16 quedaron con
todo marcado sin terminar). **Decisiones (plan aprobado el 11/10):**

- **Cada área común tiene su propio mínimo, en minutos** (`habitaciones.minimo_terminar_min`), editable desde su tarjeta
  («Editar») con el mismo permiso de editar áreas (`espacios.crear_editar`). Se elige de una lista: sin mínimo, 1, 2, 3,
  5 o 10 min.
- **Las áreas que ya existen siguen con 3 min** (`NULL` = el general) hasta que alguien las edite. **Las habitaciones no
  cambian.**
- La tarjeta y la tabla muestran el mínimo de cada área; el aviso al apretar «terminar» antes de tiempo dice los minutos.
- Lo marcado al pasar un área en progreso a otra persona **sigue partiendo de cero**.

Detalle en [areas-comunes.md](areas-comunes.md) §3.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- La columna no debe existir. Esperado: 0.
SELECT COUNT(*) FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_habitaciones' AND column_name = 'minimo_terminar_min';
```

#### SQL (phpMyAdmin, ANTES del ZIP)

```sql
ALTER TABLE cat6852_australia.limpieza_habitaciones ADD COLUMN minimo_terminar_min INT NULL;
```

Con la base escrita en la tabla: el 12/10/2026 la versión sin ella dio `#1044 - Acceso denegado … a la base de datos
'information_schema'` (phpMyAdmin había quedado parado ahí) y no se aplicó. Es lo mismo que hace
`scripts/migrate-add-minimo-terminar.php`. Comprobación: repetir el precheck → 1, y `/api/health`
→ `checks.esquema.ok: true` después del ZIP. **El ZIP no se sube sin el SQL:** el código nuevo lee la columna al listar
las áreas y al abrir cualquier checklist (habitaciones incluidas).

#### ZIP

`build/limpieza-v76-delta.zip`, con la fila de la v7.6 del `CHANGELOG.md` fechada antes de armarlo (§10 paso 0), con
`git -c core.autocrlf=false archive --prefix=limpieza/app_core/`. Todo a `limpieza/app_core/` (sin estáticos de
`public/`):
- `CHANGELOG.md`, `docs/database-schema{,.mariadb}.sql` (los lee el verificador),
  `scripts/migrate-add-minimo-terminar.php`.
- `src/Controllers/EspaciosController.php`, `src/Services/{ChecklistService,EspacioService}.php`,
  `src/Support/Tours.php`.
- `views/espacios.php`.

9 archivos (1 nuevo, la migración). Vuelta atrás: `build/limpieza-v76-vuelta-atras.zip` (los mismos en la v7.5.1,
`cf1f1b7`; la migración puede quedar). El SQL puede quedar: la v7.5.1 no lee la columna y el verificador solo reclama
lo que falta.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00. Una pantalla de Áreas comunes abierta desde antes edita sin
mandar el mínimo y no lo toca, así que no hace falta avisar.

**Smoke:** badge **v7.6** (incógnito), `/api/health` 200 con esquema ok, y en Áreas comunes: cada tarjeta dice
«Mínimo 3 min para terminar» y la tabla tiene la columna «Mín. para terminar»; «Editar» en un área muestra «Tiempo
mínimo para terminar» en **3 min** (cerrar con «Cancelar», sin guardar). Cambiar el mínimo de las áreas reales lo
deciden las supervisoras.

**Vuelta atrás:** subir `build/limpieza-v76-vuelta-atras.zip`. Las áreas que alguien haya editado vuelven a los 3 min
(la columna queda, pero la v7.5.1 no la lee).

**Desplegada el 12/10/2026 ~05:05** (SQL antes, con la base escrita; smoke OK). No lleva verificación al día siguiente:
el cambio se ve en pantalla y no depende de procesos nocturnos. Cuando las supervisoras empiecen a cambiar mínimos, se
puede ver cuáles eligieron con:

```sql
SELECT numero, minimo_terminar_min FROM cat6852_australia.limpieza_habitaciones
 WHERE es_espacio_comun = 1 AND activa = 1 ORDER BY numero;
```

### 11.35 Release "sábanas al irse el huésped y checklist adaptativo" → v7.7

Pedido de Nicolás (15/10/2026), al ver cómo se ven las tarjetas con y sin cambio de sábanas. **Decisiones (plan
aprobado el 15/10):**

- **Toca cambio de sábanas:** huésped que sigue, cada N noches (como antes); **huésped que se va hoy** y **«Cambio»**
  (turnover: se va uno y llega otro el mismo día). «Llega hoy» y la pieza libre, no.
- **Checklist adaptativo:** si la limpieza no lleva cambio de sábanas, los ítems marcados «Sábanas» en Ajustes →
  Checklists **se ocultan** (no se exigen para terminar).
- **Créditos:** esa limpieza vale **solo lo que se hizo** (sin los créditos del ítem oculto); el valor esperado de la
  pieza en Reportes también baja, así que los porcentajes no castigan. **Conviene avisar a RRHH:** el aseo diario sin
  sábanas da menos créditos que antes.
- Se decide al empezar la limpieza y queda fijo. Ante la duda (sin ocupación de Cloudbeds, o una lectura que no es de
  hoy), el ítem aparece como siempre.

Detalle en [checklist.md](checklist.md) §3.9 y [ocupacion-y-sabanas.md](ocupacion-y-sabanas.md) §3.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- 1) La columna no debe existir. Esperado: 0.
SELECT COUNT(*) FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_ejecuciones_checklist'
   AND column_name = 'con_cambio_sabanas';

-- 2) Qué ítems son «Sábanas» en los checklists vigentes de habitaciones: son los que se van a ocultar.
SELECT th.nombre AS tipo, ct.hotel_id, ic.descripcion, ic.obligatorio, ic.creditos
  FROM cat6852_australia.limpieza_items_checklist ic
  JOIN cat6852_australia.limpieza_checklists_template ct ON ct.id = ic.template_id
  JOIN cat6852_australia.limpieza_tipos_habitacion th ON th.id = ct.tipo_habitacion_id
 WHERE ct.activo = 1 AND ct.habitacion_id IS NULL AND ic.activo = 1 AND ic.es_cambio_sabanas = 1
 ORDER BY th.nombre, ct.hotel_id;

-- 3) Checklists vigentes de habitaciones SIN ningún ítem «Sábanas»: para esos tipos no cambia nada.
SELECT th.nombre AS tipo, ct.hotel_id
  FROM cat6852_australia.limpieza_checklists_template ct
  JOIN cat6852_australia.limpieza_tipos_habitacion th ON th.id = ct.tipo_habitacion_id
 WHERE ct.activo = 1 AND ct.habitacion_id IS NULL
   AND NOT EXISTS (SELECT 1 FROM cat6852_australia.limpieza_items_checklist ic
                    WHERE ic.template_id = ct.id AND ic.activo = 1 AND ic.es_cambio_sabanas = 1)
 ORDER BY th.nombre;
```

Si (2) o (3) no calzan con lo que quieren las supervisoras (por ejemplo, que «Retirar ropa de cama usada» también sea
«Sábanas»), se corrige en Ajustes → Checklists, antes o después del deploy; no hace falta tocar código.

#### SQL (phpMyAdmin, ANTES del ZIP)

```sql
ALTER TABLE cat6852_australia.limpieza_ejecuciones_checklist
  ADD COLUMN con_cambio_sabanas TINYINT NOT NULL DEFAULT 1 CHECK (con_cambio_sabanas IN (0, 1));
```

Con la base escrita en la tabla (ver §11.34). Es lo mismo que hace `scripts/migrate-add-con-cambio-sabanas.php`
(probado dos veces sobre una base SQLite anterior a la v7.7: agrega y después omite). Las limpiezas que ya existen
quedan en 1 (con todos sus ítems), así que el historial y los KPIs pasados no cambian. Comprobación: repetir el
precheck (1) → 1, y `/api/health` → `checks.esquema.ok: true` después del ZIP. **El ZIP no se sube sin el SQL:** el
código nuevo escribe la columna al empezar cualquier limpieza y Reportes la lee.

#### ZIP

**Sale junto con la v7.8, en el ZIP combinado de §11.36** (`build/limpieza-v77-v78-delta.zip`); lo de abajo era el plan
para subirla sola. `build/limpieza-v77-delta.zip`, con la fila de la v7.7 del `CHANGELOG.md` fechada antes de armarlo (§10 paso 0), con
`git -c core.autocrlf=false archive --prefix=limpieza/app_core/`. Todo a `limpieza/app_core/` (sin estáticos de
`public/`, sin vistas):
- `CHANGELOG.md`, `docs/database-schema{,.mariadb}.sql` (los lee el verificador),
  `scripts/migrate-add-con-cambio-sabanas.php`.
- `src/Models/EjecucionChecklist.php`, `src/Services/{ChecklistService,ReportesService,SabanasService}.php`.

8 archivos (1 nuevo, la migración). Vuelta atrás: `build/limpieza-v77-vuelta-atras.zip` (los mismos en la v7.6; la
migración puede quedar). La columna puede quedar: la v7.6 no la lee.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00. Una limpieza que ya estaba en curso al subir queda con todos
sus ítems (la columna nace en 1), así que no hace falta avisar a las trabajadoras.

**Smoke:** badge **v7.7** (incógnito), `/api/health` 200 con esquema ok, y en Habitaciones las piezas **«Se va hoy»** y
**«Cambio»** muestran «Sábanas hoy». El checklist sin sábanas no se puede probar con la habitación PRUEBA (no tiene
ocupación de Cloudbeds, así que siempre lleva sábanas): se verifica al día siguiente.

**Verificación al día siguiente** (solo lee): cuántas limpiezas llevaron y cuántas no, y que las que no llevaron sean
de huéspedes que siguen:

```sql
SELECT ec.con_cambio_sabanas, h.cb_frontdesk_status, COUNT(*) AS limpiezas
  FROM cat6852_australia.limpieza_ejecuciones_checklist ec
  JOIN cat6852_australia.limpieza_habitaciones h ON h.id = ec.habitacion_id
 WHERE ec.timestamp_inicio >= 'AAAA-MM-DDT03:00' AND h.es_espacio_comun = 0
 GROUP BY ec.con_cambio_sabanas, h.cb_frontdesk_status
 ORDER BY ec.con_cambio_sabanas, h.cb_frontdesk_status;
```

(`timestamp_inicio` está en UTC: las 03:00 UTC son las 00:00 de Chile en horario de verano.) Ojo, `cb_frontdesk_status`
es el de la última lectura, no el del momento en que empezó la limpieza: una pieza de ayer puede salir hoy con otro
estado.

**Vuelta atrás:** subir `build/limpieza-v77-vuelta-atras.zip`. Vuelve a mostrarse siempre el ítem de sábanas y la salida
deja de avisar.

### 11.36 Release "habitaciones en mantención o cerradas" → v7.8

Pedido de Nicolás (15/10/2026): que una pieza en mantención o cerrada en Cloudbeds se vea sola en la app y que al
terminar se genere su limpieza, con cambio de sábanas. **Decisiones (plan aprobado el 16/10):**

- En cada sync se leen los bloqueos del día (`getRoomBlocks`): `out_of_service` = **mantención**, `blocked_dates` =
  **cerrada**; las reservas provisorias no cuentan. Si la lectura falla, la pieza queda «bloqueada» sin tipo (con
  `roomBlocked`).
- Mientras dura: franja en la tarjeta, no se asigna para hoy, sale de la cola de quien la tenía sin empezar (con aviso);
  si ya la estaba limpiando, la termina.
- Al terminar: sucia + `dirty` a Cloudbeds, **sin asignar** con alerta P2 a la supervisora, y limpieza completa con
  sábanas.
- Mantención y cerrada tienen **cada una su interruptor** en Ajustes → Cloudbeds (prendidos por defecto; permiso
  `cloudbeds.configurar_credenciales`, hoy solo Admin).
- La revisión diaria de inventario ya no desactiva piezas bloqueadas.

Se apoya en la v7.7 (checklist adaptativo): **se despliegan juntas** (§11.35 + esta). Detalle en
[cloudbeds.md](cloudbeds.md) §4.5.

#### Verificación con Cloudbeds ANTES de subir (obligatoria)

En el PC, con el `.env` que tiene las claves (solo lee, no escribe nada):

```
php -d curl.cainfo="C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt" scripts/diagnostico-bloqueos-cloudbeds.php
```

Tiene que mostrar los bloqueos de hoy de cada hotel. Comprobar con una pieza que esté en mantención y otra cerrada:
1. que **no** diga `success=false` (si lo dice, la API key no tiene `read:roomblock`: pedir el permiso en Cloudbeds;
   sin él la app funciona, pero solo sabe «bloqueada», sin tipo ni motivo, y usa el interruptor de mantención);
2. que la de mantención salga como `out_of_service → app: mantencion` y la cerrada como `blocked_dates → app: cerrada`.
   Si salen al revés u otro tipo, **no subir**: se ajusta `BloqueosService::tipoDesdeCloudbeds`.

**Hecho el 16/10/2026 ~04:20:** permiso OK en los dos hoteles; 1 Sur sin bloqueos; INN: 107-JUK2 2S `out_of_service →
app: mantencion`, «MANTECION CAMBIO DE CERAMICA», 10/10–18/10. No había ninguna cerrada para comprobar
`blocked_dates`: repetir si aparece una antes del deploy. Al subir, la 107 mostrará la franja de mantención en el
primer sync (hoy Cloudbeds la tiene `clean`, o sea aprobada en la app).

#### Precheck (phpMyAdmin, solo lee)

```sql
-- 1) Las columnas no deben existir. Esperado: 0.
SELECT COUNT(*) FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_habitaciones'
   AND column_name IN ('cb_bloqueo_tipo', 'cb_bloqueo_motivo', 'cb_bloqueo_desde', 'cb_bloqueo_hasta', 'limpieza_completa_pendiente');

-- 2) Piezas desactivadas hoy: las que un import anterior desactivó por un bloqueo vuelven a activa con el próximo
--    chequeo diario de inventario (la supervisora acepta la alerta «cambios de inventario»).
SELECT ho.codigo, h.numero, h.cloudbeds_room_name
  FROM cat6852_australia.limpieza_habitaciones h
  JOIN cat6852_australia.limpieza_hoteles ho ON ho.id = h.hotel_id
 WHERE h.activa = 0 AND h.es_espacio_comun = 0
 ORDER BY ho.codigo, h.numero;
```

#### SQL (phpMyAdmin, ANTES del ZIP, después del SQL de §11.35)

```sql
ALTER TABLE cat6852_australia.limpieza_habitaciones
  ADD COLUMN cb_bloqueo_tipo VARCHAR(20) NULL CHECK (cb_bloqueo_tipo IN ('mantencion', 'cerrada', 'bloqueada')),
  ADD COLUMN cb_bloqueo_motivo VARCHAR(255) NULL,
  ADD COLUMN cb_bloqueo_desde VARCHAR(10) NULL,
  ADD COLUMN cb_bloqueo_hasta VARCHAR(10) NULL,
  ADD COLUMN limpieza_completa_pendiente TINYINT NOT NULL DEFAULT 0 CHECK (limpieza_completa_pendiente IN (0, 1));

ALTER TABLE cat6852_australia.limpieza_alertas_activas
  MODIFY COLUMN tipo VARCHAR(40) NOT NULL CHECK (tipo IN (
    'cloudbeds_sync_failed', 'trabajador_en_riesgo', 'habitacion_rechazada', 'fin_turno_pendientes',
    'trabajador_disponible', 'ticket_nuevo', 'habitacion_saltada', 'inventario_cambios_pendientes',
    'aprobacion_deshecha', 'habitacion_salio_bloqueo'));
```

Con la base escrita en cada tabla (§11.34). Es lo mismo que hacen `scripts/migrate-add-bloqueos-cloudbeds.php` y
`scripts/migrate-add-inventario-alerta.php` (los dos probados sobre la base SQLite del banco local, anterior a la v7.8:
agregan y después no hacen nada). El `MODIFY` reemplaza el CHECK de la columna con la lista completa
(ver incidente-2026-09-23.md §5: nada de `DROP CONSTRAINT`). Comprobación: precheck (1) → 5 y `/api/health` →
`checks.esquema.ok: true` después del ZIP. **El ZIP no se sube sin el SQL:** el sync escribe las columnas en cada
lectura y la pantalla de Habitaciones las lee.

#### ZIP

`build/limpieza-v77-v78-delta.zip`, con las filas de la v7.7 y la v7.8 del `CHANGELOG.md` fechadas antes de armarlo
(§10 paso 0), con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/`. Todo a `limpieza/app_core/` (sin
estáticos de `public/`):
- `CHANGELOG.md`, `docs/database-schema{,.mariadb}.sql` (los lee el verificador).
- `scripts/{migrate-add-con-cambio-sabanas,migrate-add-bloqueos-cloudbeds,diagnostico-bloqueos-cloudbeds}.php`.
- `src/Controllers/{CloudbedsController,HomeController,PaginasController}.php`, `src/Core/Kernel.php`,
  `src/Models/{AlertaActiva,EjecucionChecklist}.php`.
- `src/Services/{AsignacionService,BloqueosService,ChecklistService,CloudbedsClient,CloudbedsSyncService,HabitacionService,HomeService,InventarioImportService,ReportesService,SabanasService}.php`.
- `views/{ajustes,ajustes-cloudbeds,alertas,habitacion-detalle,habitaciones,home-admin,home-supervisora}.php`.

Vuelta atrás: `build/limpieza-v77-v78-vuelta-atras.zip` (los mismos en la v7.6; los nuevos pueden quedar). Las
columnas y el tipo de alerta pueden quedar: la v7.6 no los lee.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00. **El primer sync después del deploy** anota todas las piezas
que estén bloqueadas en ese momento y las saca de las colas de hoy con aviso a quien las tenía: subir antes de que
empiece el turno (o avisar a las supervisoras).

**Smoke:** badge **v7.8** (incógnito), `/api/health` 200 con esquema ok, y después del primer sync: en Habitaciones, las
piezas que están en mantención o cerradas en Cloudbeds muestran la franja con su motivo; como Admin, Ajustes →
Cloudbeds muestra los dos interruptores prendidos.

**Verificación al día siguiente** (solo lee):

```sql
-- Piezas bloqueadas ahora y las que esperan su limpieza completa.
SELECT ho.codigo, h.numero, h.estado, h.cb_bloqueo_tipo, h.cb_bloqueo_motivo, h.cb_bloqueo_hasta, h.limpieza_completa_pendiente
  FROM cat6852_australia.limpieza_habitaciones h
  JOIN cat6852_australia.limpieza_hoteles ho ON ho.id = h.hotel_id
 WHERE h.cb_bloqueo_tipo IS NOT NULL OR h.limpieza_completa_pendiente = 1
 ORDER BY ho.codigo, h.numero;

-- Avisos de salida de bloqueo y retiros de cola.
SELECT levantada_at, resuelta_at, resolucion, titulo FROM cat6852_australia.limpieza_bitacora_alertas
 WHERE tipo = 'habitacion_salio_bloqueo' ORDER BY levantada_at DESC LIMIT 20;
SELECT created_at, accion, entidad_id, detalles_json FROM cat6852_australia.limpieza_audit_log
 WHERE accion IN ('habitacion.bloqueo_inicio', 'habitacion.bloqueo_fin', 'asignacion.retirar_por_bloqueo')
 ORDER BY id DESC LIMIT 30;
```

**Vuelta atrás:** subir `build/limpieza-v77-v78-vuelta-atras.zip`. Las piezas bloqueadas vuelven a comportarse como
antes (siguen la condición clean/dirty de Cloudbeds) y desaparece Ajustes → Cloudbeds.

**Desplegada el 16/10/2026 ~04:20** junto con la v7.7 (ZIP desde `5bdb1bd`). **El ZIP se subió ANTES del SQL** (error de
orden, el mismo de la v6.15.1): durante ~5 min `/api/health` dio 503 con «Faltan migraciones: 7 elemento(s)» y el sync
manual de las 04:22 (07:22 UTC, id 14459) falló en los dos hoteles al leer `cb_bloqueo_tipo`. Con el SQL corrido a las
~04:25, health 200 y esquema ok; ninguna pieza quedó «en progreso» sin su ejecución (consulta de §11.36 vacía). Precheck:
los 16 tipos tienen «Hacer cama con sábanas limpias» como único ítem «Sábanas»; la única pieza desactivada es la 118 del 1
Sur, sin `cloudbeds_room_name` (no es un bloqueo). **Verificado a las 04:30:** sync manual 14460 `exito` y la 107 del INN
con `mantencion` / «MANTECION CAMBIO DE CERAMICA» / hasta 2026-10-18 (estado `aprobada_automatica`). Queda por ver: la
primera salida de un bloqueo real (la 107, después del 18/10) con su limpieza completa y el aviso P2.

**El badge siguió en v7.6 después del deploy:** las filas de la v7.7 y la v7.8 del `CHANGELOG.md` no terminaban en « |»
(`Changelog::PATRON_FILA` lo exige) y el parser las saltaba sin avisar. Arreglado en `d62c23d`: las dos filas con su « |»
y el `ChangelogTest` ahora falla si alguna fila que empieza con «| **v» no se lee. Re-subido el `CHANGELOG.md`: badge
**v7.8**. Smoke visual completo ~04:55: la 107 del INN con la franja «EN MANTENCIÓN · HASTA 18/10» bajo «APROBADA
AUTO.» y Ajustes → Cloudbeds con los dos interruptores prendidos.

### 11.37 Release "comentario opcional en los tickets" → v7.9

Origen: pedido de gerencia del 16/10/2026. Desde la v7.4 (sin cuadros de texto) el ticket nuevo solo tenía el tipo de
problema y fotos; mantención llegaba sin saber el detalle ni qué llevar.

**Qué cambia** (plan aprobado por Nicolás el 16/10/2026: el comentario va **al crear**, tope **500**):

- **«Reportar problema»** (`views/componentes/modal-ticket-nuevo.php` + su JS): campo «Comentario (opcional)» bajo el
  tipo de problema, para cualquier tipo, con contador «N / 500». Es el mismo modal en Tickets, en «Reportar un
  problema» de la pieza y en la inspección pre-entrega.
- **Backend** (`TicketsController::crear`, `MAX_COMENTARIO = 500`): `comentario` opcional; sin espacios en los bordes y
  con los saltos de línea como «\n» antes de medir. Si viene, es la `descripcion` del ticket; si no, sigue siendo el
  nombre del tipo (v7.4). Más de 500 → 400 `COMENTARIO_MUY_LARGO`, sin crear el ticket. La copia a Novedades ya mandaba
  la descripción: el comentario llega solo.
- **Tickets** (`views/tickets.php` + `tickets.js`, `comentarioDe()`): el comentario se ve bajo el título en la tarjeta y
  en la tabla, y como «Comentario» en el detalle. Si la descripción es igual al título (los tickets de la v7.4 sin
  comentario) no se muestra: antes el tipo salía dos veces. Los tickets anteriores a la v7.4 siguen mostrando su
  descripción.
- **Ayuda «?»**: los tres recorridos «Reportar un problema» mencionan el comentario (sin subir su versión).

**Sin SQL** (usa la columna `tickets.descripcion`, que ya existe), sin `.env`, sin `vendor/`, sin estáticos de `public/`,
sin cambios en los cron.

**ZIP** `build/limpieza-v79-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae
en `public_html/`) y **la fila de la v7.9 del `CHANGELOG.md` fechada antes de armarlo** (§10 paso 0; la fila tiene que
terminar en « |» o el badge no cambia, como pasó con la v7.7/v7.8). 7 archivos: `CHANGELOG.md`,
`src/Controllers/TicketsController.php`, `src/Support/Tours.php`, `views/componentes/modal-ticket-nuevo.php`,
`views/recursos/componentes/modal-ticket-nuevo.js`, `views/recursos/tickets/tickets.js` y `views/tickets.php`. Vuelta
atrás: `build/limpieza-v79-vuelta-atras.zip` (los mismos siete en la v7.8, `d62c23d`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00. Avisar que recarguen la página quienes tengan Tickets abierto
(los JS van con `?v=` por fecha de archivo, así que basta con recargar).

**Smoke:** badge **v7.9** (incógnito), `/api/health` 200, y con la habitación PRUEBA (no avisa a supervisoras ni llega a
Novedades, v7.5): «Reportar un problema» muestra «Comentario (opcional)»; crear un ticket con un comentario corto, ver
en Tickets que sale bajo el título y en el detalle como «Comentario»; después cerrarlo.

**Verificación al día siguiente** (uso real del comentario):

```sql
-- Tickets desde el deploy (16/10 ~19:00 Chile = 22:00 UTC): cuántos traen comentario (descripción distinta del
-- título). Día en UTC (created_at es ISO 8601 en UTC); incluye el ticket del smoke en la PRUEBA.
SELECT LEFT(created_at, 10) AS dia_utc, COUNT(*) AS tickets,
       SUM(descripcion <> titulo) AS con_comentario
  FROM cat6852_australia.limpieza_tickets
 WHERE created_at >= '2026-10-16T22:00'
 GROUP BY LEFT(created_at, 10)
 ORDER BY dia_utc;
```

**Desplegada el 16/10/2026 ~19:00** (ZIP desde `4a01c3c`, sin SQL). Smoke OK (Nicolás). Queda por ver: el uso real del
comentario (consulta de arriba).

### 11.38 Release "sin tiempos mínimos ni KPIs de tiempo" → v7.10

Origen: Nicolás, 18/10/2026. Primero pidió que las piezas marcadas como nochero no tuvieran el bloqueo de tiempo para
terminarlas, y en seguida amplió el pedido: sin bloqueo de tiempo para ninguna limpieza y fuera los KPIs de tiempo.

**Qué cambia** (plan aprobado por Nicolás el 18/10/2026: **se mantienen** las alertas predictivas, **sale** el tiempo por
auditación, versión **v7.10**):

- **Sin tiempo mínimo para terminar** (`ChecklistService::completar()` y `estadoEjecucion()`): se fueron los 3 min
  (`CHECKLIST_DELAY_MINIMO_SEGUNDOS`, el 409 `DELAY_MINIMO` y `delay_restante_segundos`). En
  `views/habitacion-detalle.php` el botón «Habitación terminada» se habilita apenas está todo marcado, sin «Puedes
  terminar en m:ss». Vale para habitaciones (también nocheras) y áreas comunes.
- **Áreas comunes** (`EspacioService`, `EspaciosController`, `views/espacios.php`): sale el mínimo propio de la v7.6 —
  el selector de crear/editar, «Mínimo N min para terminar» de la tarjeta y la columna de la tabla. La API ya no lo
  devuelve y crear/editar ignoran `minimo_terminar_min` si una pantalla vieja lo manda. La columna
  `habitaciones.minimo_terminar_min` **queda en la BD sin uso** (no se borra: así no hay SQL).
- **Reportes** (`ReportesService`, `views/reportes.php`): salen la tarjeta «Tiempo prom. limpieza», la columna «T. Prom.»
  del detalle por trabajadora y del Excel «KPIs del período», «T. prom.» y «Ritmo» de la ficha (y de su comparación con
  el equipo) y «T. por insp.» de las inspectoras. Los demás números no cambian (verificado contra `main` en el banco).
- **Inicio del Admin** (`HomeService`, `views/home-admin.php`): dos indicadores (rechazo y eficiencia); sale «Tiempo
  promedio por habitación» y el «Tiempo prom.» de la tarjeta de tickets.
- **Ayuda «?»** (`src/Support/Tours.php`): los textos de Áreas comunes, Reportes e Inicio del Admin ya no hablan de
  tiempos (sin subir versiones).
- **No cambia:** los timestamps de inicio y fin se siguen grabando (alertas predictivas «trabajador en riesgo», días
  trabajados, historial) y `auditoria_iniciada_at` también; el bono de RRHH no usaba tiempos.

**Sin SQL**, sin `.env` (si el `.env` de producción tuviera `CHECKLIST_DELAY_MINIMO_SEGUNDOS`, ya no se lee), sin
`vendor/`, sin estáticos de `public/`, sin cambios en los cron.

**ZIP** `build/limpieza-v710-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y **la fila de la v7.10 del `CHANGELOG.md` fechada antes de armarlo** (§10 paso 0; la fila
tiene que terminar en « |»). 12 archivos: `CHANGELOG.md`, `src/Controllers/EspaciosController.php`,
`src/Controllers/ReportesController.php`, `src/Services/ChecklistService.php`, `src/Services/EspacioService.php`,
`src/Services/HomeService.php`, `src/Services/ReportesService.php`, `src/Support/Tours.php`, `views/espacios.php`,
`views/habitacion-detalle.php`, `views/home-admin.php` y `views/reportes.php`. Vuelta atrás:
`build/limpieza-v710-vuelta-atras.zip` (los mismos doce en la v7.9, `20332d4`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00. Quien tenga abierta una pieza a medio limpiar puede seguir: la
pantalla vieja todavía muestra la cuenta regresiva, pero al recargar desaparece y el servidor ya no bloquea.

**Smoke:** badge **v7.10** (incógnito), `/api/health` 200, y con la habitación PRUEBA: «Asignármela para probar»,
empezar, marcar todo → «Habitación terminada» habilitado al tiro (sin «Puedes terminar en…»), terminar y que pase a
inspección. Reportes sin «T. prom.» ni «Ritmo»; Inicio del Admin con dos indicadores; Áreas comunes sin «Mínimo».

**Verificación al día siguiente** (opcional: cuántas limpiezas terminan muy rápido ahora que no hay mínimo):

```sql
-- Limpiezas terminadas por la persona desde el deploy, por día UTC: total y cuántas en menos de 3 min.
SELECT LEFT(ec.timestamp_fin, 10) AS dia_utc, COUNT(*) AS terminadas,
       SUM(TIMESTAMPDIFF(SECOND,
             STR_TO_DATE(LEFT(ec.timestamp_inicio, 19), '%Y-%m-%dT%H:%i:%s'),
             STR_TO_DATE(LEFT(ec.timestamp_fin, 19), '%Y-%m-%dT%H:%i:%s')) < 180) AS menos_de_3_min
  FROM cat6852_australia.limpieza_ejecuciones_checklist ec
 WHERE ec.timestamp_fin >= '2026-10-18T21:36'   -- desde que se armó el ZIP (deploy ~21:45 UTC)
   AND ec.cerrada_por_sistema = 0
 GROUP BY LEFT(ec.timestamp_fin, 10)
 ORDER BY dia_utc;
```

**Desplegada el 18/10/2026 ~18:45** (ZIP desde `dd8fb6c`, sin SQL). Smoke OK (Nicolás). Lo único que pidió cambiar: la ventana «¿Habitación terminada?» que pide confirmar al terminar (sale en la v7.10.1, §11.39).

### 11.39 Release "terminar sin ventana de confirmación" → v7.10.1

Origen: Nicolás, 18/10/2026, en el smoke de la v7.10: al apretar «Habitación terminada» salía la ventana «¿Habitación
terminada? Confirma que terminaste esta habitación. Pasará a inspección y no podrás editarla.» y pidió sacarla.

**Qué cambia:** `views/habitacion-detalle.php` — «Habitación terminada» llama directo al `POST /completar` (método
`terminar()`); se fue el modal con Cancelar / Confirmar. El botón sigue prendiéndose solo con todo lo obligatorio
marcado, y si se corta la red el terminar se encola y se reintenta como antes («Confirmando...»). Vale para habitaciones
y áreas comunes (es la misma pantalla).

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/`, sin cambios en los cron.

**ZIP** `build/limpieza-v7101-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y la fila de la v7.10.1 del `CHANGELOG.md` fechada antes de armarlo. 2 archivos:
`CHANGELOG.md` y `views/habitacion-detalle.php`. Vuelta atrás: `build/limpieza-v7101-vuelta-atras.zip` (los mismos dos
en la v7.10, `8e7c364`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00. Quien tenga una pieza abierta verá la ventana hasta que
recargue.

**Smoke:** badge **v7.10.1** (incógnito), `/api/health` 200, y con la habitación PRUEBA: empezar, marcar todo y apretar
«Habitación terminada» → vuelve al Inicio sin preguntar, y la PRUEBA queda por inspeccionar.

**Desplegada el 18/10/2026 ~19:05** (ZIP desde `fa5a7b6`, sin SQL). Smoke OK (Nicolás).

### 11.40 Release "no se pudo inspeccionar" → v7.11

Origen: Nicolás, 25/10/2026. A veces la supervisora va a inspeccionar una pieza y ya hay un huésped adentro: no la
puede inspeccionar, la pieza sigue en la lista de Inspección y después otra supervisora vuelve a tocar la puerta.

**Qué cambia** (plan aprobado por Nicolás el 25/10/2026). Detalle en [auditoria.md](auditoria.md) §2.4.

- **4.º botón «No se pudo inspeccionar»** en la pantalla de inspección (`views/auditoria-detalle.php`). Pide un motivo
  de la lista nueva «sin_inspeccion», que se edita en Ajustes → Checklists y listas: «Huésped en la pieza» y «Cartel
  No molestar». No se toca el checklist.
- **Veredicto nuevo `sin_inspeccion`** en `auditorias`, firmado por quien lo marcó. **La pieza queda igual que con el
  cierre de día automático** (`aprobada_automatica`): `Clean` en Cloudbeds, sale de la bandeja y no se puede volver a
  inspeccionar. Todo el ciclo posterior (sync, nocheros, alertas) la trata como a la del sistema.
- **KPIs igual que `aprobado_automatico`.** A la trabajadora le cuenta como aprobada sin inspeccionar. A la sección le
  baja la cobertura, y no suma en las inspecciones ni en las Aprobadas de la supervisora.
- **En los reportes se llama «Sin inspección»** (en las pantallas de uso, «No se pudo inspeccionar»):
  - «Inspecciones pendientes al corte» (pantalla, CSV y correo de las 23:50) la muestra como «Sin inspección (motivo)»,
    en rojo como la del sistema.
  - El «Resumen mensual de inspecciones» (pantalla y Excel, pestaña «Supervisores») le da una columna propia «Sin
    inspección», fuera del Total. En el Excel, las columnas de Recepción corren un lugar.
- **Permiso nuevo `auditoria.sin_inspeccion`**: lo recibe todo rol que hoy tiene `auditoria.aprobar` (Supervisora,
  Recepción y Admin).

**Lleva SQL** (dos CHECK, la lista y el permiso). Sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en
los cron.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- 1) CHECK vivos de las dos columnas. Esperado: UNA fila por tabla (el CHECK de la columna, llamado `veredicto` y
--    `lista`), sin 'sin_inspeccion'. Si alguna tabla trae una SEGUNDA fila que también enumera esos valores, es un
--    CHECK de tabla que el MODIFY no reemplaza: avisar antes de seguir (se borra ese por su nombre).
SELECT TABLE_NAME, CONSTRAINT_NAME, CHECK_CLAUSE
  FROM information_schema.CHECK_CONSTRAINTS
 WHERE CONSTRAINT_SCHEMA = 'cat6852_australia'
   AND TABLE_NAME IN ('limpieza_auditorias', 'limpieza_listas_opciones');

-- 2) Las dos columnas son VARCHAR(30) NOT NULL (el MODIFY las deja igual). Esperado: 2 filas varchar(30) / NO.
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
  FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia'
   AND ((table_name = 'limpieza_auditorias' AND column_name = 'veredicto')
     OR (table_name = 'limpieza_listas_opciones' AND column_name = 'lista'));

-- 3) Ni la lista ni el permiso existen. Esperado: 0 y 0.
SELECT COUNT(*) FROM cat6852_australia.limpieza_listas_opciones WHERE lista = 'sin_inspeccion';
SELECT COUNT(*) FROM cat6852_australia.limpieza_permisos WHERE codigo = 'auditoria.sin_inspeccion';

-- 4) Roles que hoy aprueban: son los que recibirán el permiso. Esperado: Admin, Recepción, Supervisora.
SELECT r.nombre
  FROM cat6852_australia.limpieza_rol_permisos rp
  JOIN cat6852_australia.limpieza_roles r ON r.id = rp.rol_id
 WHERE rp.permiso_codigo = 'auditoria.aprobar'
 ORDER BY r.nombre;
```

#### SQL (phpMyAdmin, ANTES del ZIP)

```sql
ALTER TABLE cat6852_australia.limpieza_auditorias
  MODIFY COLUMN veredicto VARCHAR(30) NOT NULL CHECK (veredicto IN (
    'aprobado', 'aprobado_con_observacion', 'aprobado_automatico', 'rechazado', 'sin_inspeccion'));

ALTER TABLE cat6852_australia.limpieza_listas_opciones
  MODIFY COLUMN lista VARCHAR(30) NOT NULL CHECK (lista IN (
    'rechazo', 'sin_inspeccion', 'reasignar', 'saltar', 'nota_recepcion', 'ticket_tipo', 'ticket_respuesta'));

INSERT INTO cat6852_australia.limpieza_listas_opciones (lista, nombre, orden) VALUES
  ('sin_inspeccion', 'Huésped en la pieza', 1), ('sin_inspeccion', 'Cartel No molestar', 2);

INSERT INTO cat6852_australia.limpieza_permisos (codigo, descripcion, categoria, scope) VALUES
  ('auditoria.sin_inspeccion', 'Marcar «No se pudo inspeccionar» (por ejemplo, ya hay un huésped): la pieza sale de la bandeja y queda como las que aprueba el sistema', 'Auditoría', 'global');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT rp.rol_id, 'auditoria.sin_inspeccion'
  FROM cat6852_australia.limpieza_rol_permisos rp
 WHERE rp.permiso_codigo = 'auditoria.aprobar';

UPDATE cat6852_australia.limpieza_permisos
   SET descripcion = 'Editar las listas de selección: motivos de rechazo, de «No se pudo inspeccionar», de saltar y de reasignar una habitación, del NO de Recepción, mensajes a la mucama y tipos y respuestas de tickets (Ajustes → Checklists y listas)'
 WHERE codigo = 'listas.editar';
```

La base va escrita en cada tabla (§11.34). El `MODIFY` reemplaza el CHECK de la columna con la lista completa: nada de
`DROP CONSTRAINT` (ver incidente-2026-09-23.md §5). `scripts/migrate-add-sin-inspeccion.php` hace lo mismo. Se probó
sobre la base SQLite del banco local, anterior a la v7.11: amplía, siembra y da el permiso, y la segunda corrida no hace
nada.

**Comprobación:** el precheck (1) muestra `'sin_inspeccion'` en las dos tablas y el (3) da 2 y 1. Después del ZIP,
`/api/health` → `checks.esquema.ok: true`.

**El ZIP no se sube sin el SQL.** El verificador vería los dos CHECK atrasados (health 503) y el botón nuevo daría error
al guardar.

#### ZIP

`build/limpieza-v711-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en
`public_html/`). La fila de la v7.11 del `CHANGELOG.md` se fecha antes de armarlo (§10 paso 0) y tiene que terminar en
« |». Todo va a `limpieza/app_core/`:
- `CHANGELOG.md`, `docs/database-schema{,.mariadb}.sql` (los lee el verificador).
- `database/seeds/{listas_opciones,permisos,roles}.php`.
- `scripts/{migrate-add-sin-inspeccion,migrate-add-listas-opciones}.php`.
- `src/Controllers/AuditoriaController.php`, `src/Models/Auditoria.php`, `src/Support/Tours.php`.
- `src/Services/{AuditoriaService,EmailService,HomeService,ListasOpcionesService,ReportesService}.php`.
- `views/{auditoria-detalle,habitacion-detalle,reportes}.php`, `views/recursos/ajustes/listas-opciones.js`.

Vuelta atrás: `build/limpieza-v711-vuelta-atras.zip`, con los mismos archivos en la v7.10.1 (`bb56662`); el script nuevo
puede quedar. El SQL también puede quedar: la v7.10.1 no lee la lista ni el permiso, y los CHECK más anchos no le
molestan. Si ya hay piezas marcadas «No se pudo inspeccionar», la v7.10.1 las muestra como «Aprobada auto.» y en sus
reportes no aparecen como «Sin inspección».

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00 (cierre de día y correo de las 23:50).

**Smoke:**
1. Badge **v7.11** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. Ajustes → Checklists y listas → «Listas»: la tarjeta «No se pudo inspeccionar» con 2 opciones.
3. Con la habitación PRUEBA: «Asignármela para probar», empezar, marcar todo, terminar. En Inspección, abrirla →
   «No se pudo inspeccionar» → «Huésped en la pieza» → Confirmar. Tiene que volver a la lista sin la PRUEBA.
4. Al abrirla de nuevo, se ve en solo lectura «No se pudo inspeccionar · Motivo: Huésped en la pieza».

**Consulta de uso** (cuántas marcan y por qué):

```sql
SELECT LEFT(a.created_at, 10) AS dia_utc, u.nombre, a.comentario AS motivo, COUNT(*) AS piezas
  FROM cat6852_australia.limpieza_auditorias a
  JOIN cat6852_australia.limpieza_usuarios u ON u.id = a.auditor_id
 WHERE a.veredicto = 'sin_inspeccion'
 GROUP BY LEFT(a.created_at, 10), u.nombre, a.comentario
 ORDER BY dia_utc, u.nombre;
```

**Desplegada el 25/10/2026 ~07:10** (SQL primero, ZIP desde `e925a4f`). Precheck como se esperaba: un solo CHECK por
columna (más el de `activo`, que es de otra columna), `varchar(30)`/`NO`, 0 y 0, y aprueban Admin, Recepción y
Supervisora. Después del SQL: `CHECK_CLAUSE LIKE '%sin_inspeccion%'` = 1 en las dos, 2 opciones y 3 roles con el
permiso. Smoke OK con la PRUEBA del 1 Sur (Nicolás). Observación del smoke: la tarjeta de la PRUEBA queda «APROBADA
AUTO.», tal como estaba previsto (es el estado de la pieza).

### 11.41 Release "lista para PHP 8.5" → v7.12

Origen: Nicolás, 27/10/2026. PHP2Shell (CVE-2026-109618 / CVE-2026-109619, corregidas el 21/10 en 8.4.27 y 8.5.12):
producción responde `PHP/8.4.26` y el hosting avisó que pasa a **PHP 8.5 antes del viernes 30/10**. La falla está en
el PHP del servidor, no en el código; esta versión solo deja la app lista para 8.5 **sin dejar de correr en 8.4**, así
que se puede subir antes del cambio del hosting. Revisión de seguridad aparte: `docs/seguridad-php2shell-2026-10.md`.

**Qué cambia:** se sacan las llamadas que PHP 8.5 marca como obsoletas y que desde PHP 8.0 no hacen nada:
`curl_close()` (`src/Services/Http/CurlTransport.php`, `src/Services/NovedadesSyncService.php`), `imagedestroy()`
(`src/Services/ImagenAdjuntoService.php`, `scripts/generate-icons.php`) y `setAccessible()` (un test). Fuera de eso,
la revisión contra la lista oficial de 8.5 (obsoletos y cambios incompatibles) no encontró nada en el código; las
dependencias ya vienen preparadas (Guzzle solo llama a `curl_close()` en PHP 7). `composer.json` sigue pidiendo `^8.4`.
Suite y PHPStan corridos con PHP 8.5.12 y con 8.4.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/`.

**ZIP** `build/limpieza-v712-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y la fila de la v7.12 del `CHANGELOG.md` fechada antes de armarlo. 5 archivos:
`CHANGELOG.md`, `scripts/generate-icons.php`, `src/Services/{Http/CurlTransport,ImagenAdjuntoService,NovedadesSyncService}.php`.
Vuelta atrás: `build/limpieza-v712-vuelta-atras.zip` (los mismos en la v7.11, `bc7131d`).

**Cron:** los 3 wrappers de `deployment/cron/` que llaman a PHP (`limpieza-sync-cloudbeds.sh`,
`limpieza-recalcular-alertas.sh`, `limpieza-cleanup-retention.sh`) ahora usan `/opt/alt/php85/usr/bin/php` si
existe y, si no, `/opt/alt/php84/usr/bin/php`. Así no se cortan si el hosting saca la 8.4. Antes de subirlos a
`$HOME/cron/` (FileZilla en **binario**, LF, `chmod 755`), confirmar que la 8.5 del servidor tiene las extensiones
(`/opt/alt/php85/usr/bin/php -m`: curl, exif, gd, json, mbstring, openssl, PDO, pdo_mysql; las secciones 1 y 2 de
`deployment/cpanel/revisar-php2shell.sh` lo muestran). Si está instalada pero le falta alguna, **no** subir los
wrappers nuevos hasta que el hosting la habilite. Los cron que agregó jefatura por fuera (cierre de día, correo de
las 23:50) no pasan por estos wrappers: mirar en cPanel → Cron Jobs qué PHP llaman y pasarlos a la 8.5 cuando
el hosting cambie.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke (con PHP 8.4, al subir):**
1. Badge **v7.12** (incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. Con la habitación PRUEBA: crear un ticket con foto → la foto se ve en el detalle (pasa por `ImagenAdjuntoService`).
3. La siguiente sincronización con Cloudbeds sale `exito` (pasa por `CurlTransport`). La tarjeta «Salud del
   sistema» del Inicio del Admin solo muestra la última y dice «OK» también con `parcial`; para verlas todas desde
   el deploy (las horas de la BD van en UTC, Chile = UTC−3):
   ```sql
   SELECT id, tipo, iniciada_at, resultado, habitaciones_sincronizadas, errores_count, error_mensaje
     FROM cat6852_australia.limpieza_cloudbeds_sync_historial
    WHERE iniciada_at >= '2026-10-27T05:00'
    ORDER BY id;
   ```

**Después del cambio del hosting a 8.5:** la cabecera `X-Powered-By` dice `PHP/8.5.12` o más; repetir el smoke; en
`$HOME/logs/limpieza-sync.log` y en el `error_log` no aparecen `Deprecated` ni errores nuevos; y pasar a la 8.5
los cron de jefatura. Si algo falla con 8.5, la vuelta atrás es pedir al hosting la 8.4 **parchada** (8.4.27 o
más), no subir el ZIP viejo: el código de la v7.12 corre igual en 8.4.

**Deploy (27/10/2026 ~02:00, con PHP 8.4.26):** ZIP desde `3ade90f`. Smoke OK (Nicolás):
1. Badge v7.12 y `/api/health` 200 con `checks.esquema.ok: true`.
2. Ticket #287 con foto en la PRUEBA (02:08): la foto se ve en el detalle y sale bien orientada. Lo marcó resuelto.
3. Sync `auto_cron` 18131 (02:00:02, ya con la v7.12): `exito`, 0 errores, 0 piezas cambiadas (de madrugada es lo
   normal). El sync se regula solo a 30 min, así que una fila cada media hora es lo esperado.

Falta: la copia a Novedades (`NovedadesSyncService`) no se probó, porque los tickets de la PRUEBA no van a Novedades
(v7.5). Con el primer ticket real (id 288 o más), `novedad_id` tiene que traer un número, como los tickets 280 a
286 (2140 a 2146). También quedan los wrappers de cron y todo lo de «después del cambio del hosting a 8.5».

### 11.42 Release "editar el RUT de un usuario" → v7.13

Origen: Nicolás, 30/10/2026: las trabajadoras cambian de RUT (por ejemplo, de uno provisorio al definitivo) y la app
no dejaba corregirlo (el RUT era inmutable, `docs/usuarios.md` §3.4). Decisiones de Nicolás: solo el RUT (ningún dato
que la app no use, como dirección o teléfono) y con el permiso que ya existe, `usuarios.editar` (hoy solo Admin).

**Qué cambia:**
- `PUT /api/usuarios/{id}` acepta `rut`: se normaliza y valida (400 `RUT_INVALIDO`), no puede ser el de otra persona
  (409 `RUT_DUPLICADO`) ni tocar a un usuario eliminado (409 `USUARIO_ELIMINADO`), y respeta la regla de no gestionar
  a alguien con más permisos (403).
- `audit_log` guarda `rut` y `rut_anterior`.
- La ficha de Usuarios tiene el campo RUT con el formato y la validación de «Nuevo usuario», y al guardar un RUT
  distinto pide confirmación.
- Todo el historial va por `usuario_id`, así que no se pierde nada. La persona entra desde ese momento con el RUT
  nuevo, la clave no cambia y su sesión abierta sigue.
- La ayuda «?» de Usuarios lo menciona (recorrido `editar-usuario` v2).

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/`, sin cambios en los cron.

**ZIP** `build/limpieza-v713-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y la fila de la v7.13 del `CHANGELOG.md` fechada antes de armarlo. 5 archivos:
`CHANGELOG.md`, `src/Controllers/UsuariosController.php`, `src/Services/UsuarioService.php`, `src/Support/Tours.php`
y `views/componentes/modal-usuario-detalle.php`. Vuelta atrás: `build/limpieza-v713-vuelta-atras.zip` (los mismos
cinco en la v7.12, `aeb7848`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke (sin cambiar el RUT de nadie):**
1. Badge **v7.13** (incógnito) y `/api/health` 200.
2. Usuarios → tocar a cualquier persona → el campo RUT aparece arriba con puntos (12.345.678-9).
3. Cambiar el último dígito por uno incorrecto y apretar «Guardar cambios» → sale «Dígito verificador inválido.» bajo
   el campo, sin preguntar ni guardar. Cerrar la ficha sin guardar.

El primer cambio real se revisa así: la persona entra con el RUT nuevo, y en phpMyAdmin
`SELECT created_at, detalles_json FROM cat6852_australia.limpieza_audit_log WHERE accion = 'usuario.actualizar' AND detalles_json LIKE '%rut_anterior%';`
muestra el RUT anterior y el nuevo.

### 11.43 Release "preasignaciones a futuro, pestañas Aseo/Otros, rol Aseo y Áreas comunes en el celular" → v7.14 (sale junto con la v7.13)

Origen: Nicolás, 06/11/2026, con tres detalles y un cambio de nombre:
1. La supervisora no podía mover ni quitar una preasignación de un día futuro si la pieza ya se había limpiado o
   se estaba limpiando hoy (el bloqueo operativo de «ya limpia / en progreso» miraba el estado de hoy).
2. Al asignar solo veía al personal de aseo: la lista salía de quienes tienen turno cargado, y Mantención,
   Recepción y Apoyo no tienen turno.
3. Áreas comunes no servía en el celular.
4. El rol «Trabajador» pasa a llamarse «Aseo».

**Qué cambia:**
- **Preasignaciones a futuro.**
  - En un día futuro, el tablero deja mover y quitar cualquier preasignación (`esFuturo` en `views/asignaciones.php`).
  - `AsignacionService::desasignar` con fecha futura no exige estado y no reinicia la limpieza de hoy. Antes, quitar
    la de mañana de una pieza en progreso hoy la reiniciaba y avisaba «sucia» a Cloudbeds.
  - Los contadores de un día futuro cuentan todo como pendiente.
  - Hoy y los días pasados quedan igual (`docs/asignacion.md` §4.4).
- **Pestañas «Aseo» y «Otros»**, en Asignaciones y en «Pedir limpieza» de Áreas comunes. La lista sale de
  `PersonalAsignableService`, la misma para las dos pantallas (`docs/asignacion.md` §3.1):
  - «Aseo»: personal de aseo con turno.
  - «Otros»: quien no es de aseo y puede limpiar (`habitaciones.ver_asignadas_propias`), tenga o no turno. No sale
    quien reparte.
  - Si alguien de Recepción o Mantención tiene que aparecer, el Admin le agrega el rol Apoyo en Usuarios.
- **Rol «Aseo».** Seed, filtros de Usuarios y Turnos, atajo «+ Todo Aseo» de tickets, `TicketService` y orden de
  perfiles en `app.js`. Un filtro guardado con el nombre viejo vuelve a «Todos».
- **Áreas comunes en el celular:**
  - Tarjetas siempre; la tabla solo desde md.
  - Botones de 44 px y barra de acciones a lo ancho.
  - Modal de crear/editar con «Guardar» fijo.
  - Pestaña de abajo «Áreas».

**SQL (una línea, justo DESPUÉS de extraer el ZIP).** Antes, comprobar que existe «Trabajador» y que no hay otro rol
«Aseo» (el nombre es único):
```sql
SELECT id, nombre FROM cat6852_australia.limpieza_roles WHERE nombre IN ('Trabajador', 'Aseo');
UPDATE cat6852_australia.limpieza_roles SET nombre = 'Aseo', descripcion = 'Personal de aseo en terreno' WHERE nombre = 'Trabajador';
```
Entre el ZIP y el UPDATE (segundos) solo fallan los filtros de rol y el atajo de tickets. La app no se cae y el
health no cambia (es un dato, no el esquema).

**Sin** `.env`, sin `vendor/`, sin cambios en los cron.

**ZIP** `build/limpieza-v714-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y las filas de la v7.13 y la v7.14 del `CHANGELOG.md` fechadas antes de armarlo.
21 archivos, los de la v7.13 (§11.42) y los de la v7.14:
- `CHANGELOG.md`
- `database/seeds/roles.php`
- `public/assets/js/app.js`: va a **las dos copias**, `limpieza/assets/js/app.js` (docroot) y
  `limpieza/app_core/public/assets/js/app.js` (de donde sale el `?v=`).
- `src/Controllers/{Espacios,Tickets,Usuarios}Controller.php`
- `src/Services/{Asignacion,Espacio,PersonalAsignable,Rbac,Ticket,Usuario}Service.php`
- `src/Support/Tours.php`
- `views/{ajustes-turnos,asignaciones,espacios,tickets,usuarios}.php`
- `views/componentes/{bottom-nav,modal-ticket-nuevo,modal-usuario-detalle}.php`

**Vuelta atrás:** `build/limpieza-v714-vuelta-atras.zip` (los mismos archivos en `aeb7848`; `PersonalAsignableService.php`
puede quedar, nadie lo usa) y el UPDATE inverso:
```sql
UPDATE cat6852_australia.limpieza_roles SET nombre = 'Trabajador', descripcion = 'Personal de limpieza en terreno' WHERE nombre = 'Aseo';
```

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.14** (incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. Usuarios: el filtro «Aseo» lista al personal de aseo; la ficha de cualquiera muestra el campo RUT (v7.13, sin
   cambiar el RUT de nadie: §11.42).
3. Asignaciones, como Supervisora, en mañana: una pieza que hoy está aprobada o en progreso se arrastra y tiene X,
   sin candado. Moverla y devolverla. En hoy, las reglas de siempre (la en progreso con candado).
4. Pestañas «Aseo / Otros» en Asignaciones y en «Pedir limpieza». Si «Otros» está vacía, es porque nadie de otras
   áreas tiene el rol Apoyo o el permiso de ver sus piezas.
5. Áreas comunes en el celular: tarjetas (aunque antes se haya elegido tabla), botones a lo ancho, «Guardar» visible
   con varios ítems, pestaña «Áreas».
6. Tickets: «Asignar responsable» muestra el atajo «+ Todo Aseo».

**Desplegada el 06/11/2026 por la mañana** (ZIP `build/limpieza-v714-delta.zip` desde `31ffcaa`, que incluye la v7.13,
más `build/limpieza-v714.sql` para el rol). Nicolás informó el smoke completo OK a las 07:52: badge v7.14, filtro
«Aseo», preasignación de mañana de una pieza ya limpia movida por la Supervisora, pestañas «Aseo / Otros» en
Asignaciones y en «Pedir limpieza», Áreas comunes en el celular, atajo «+ Todo Aseo» y el campo RUT de la v7.13. A
las 07:52 `/api/health` respondía 200 con `checks.esquema.ok: true`.

### 11.44 Release "pestaña Aseo en Reportes" → v7.14.1

Origen: Nicolás, 06/11/2026, después del deploy de la v7.14: la pestaña «Trabajadores» de Reportes también pasa a
llamarse «Aseo», como el rol.

**Qué cambia:**
- `views/reportes.php`: etiqueta de la pestaña. El `id` sigue siendo `trabajadores`, porque va en la URL (`#…`) y en
  la pestaña recordada.
- `ReportesService::hojasMensual`: la hoja del Excel mensual pasa de «Trabajadores» a «Aseo».
- Ayuda «?» de Reportes (recorrido `trabajadores` v4).
- **No cambian:** las columnas «Trabajadora/Trabajador» (nombran a la persona), el título «Ficha de KPIs ·
  Trabajador» ni los números.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/`, sin cambios en los cron.

**ZIP** `build/limpieza-v7141-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y la fila de la v7.14.1 del `CHANGELOG.md` fechada antes de armarlo. 5 archivos:
`CHANGELOG.md`, `src/Controllers/ReportesController.php` (solo un comentario), `src/Services/ReportesService.php`,
`src/Support/Tours.php` y `views/reportes.php`. Vuelta atrás: `build/limpieza-v7141-vuelta-atras.zip` (los mismos
cinco en la v7.14, `31ffcaa`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.14.1** (incógnito) y `/api/health` 200.
2. Reportes: la primera pestaña dice «Aseo» y muestra lo mismo que antes.
3. «Exportar Excel» → resumen mensual: la primera hoja se llama «Aseo».

**Desplegada el 06/11/2026 ~08:00** (ZIP `build/limpieza-v7141-delta.zip` desde `11a023a`, sin SQL). Smoke OK
(Nicolás): badge v7.14.1, la primera pestaña de Reportes dice «Aseo» con los mismos datos, y la primera hoja del
Excel del resumen mensual se llama «Aseo». A las 08:01 `/api/health` respondía 200 con `checks.esquema.ok: true`.

### 11.45 Release "pool del día futuro según las reservas de Cloudbeds" → v7.15

Origen: Nicolás, 06/11/2026. Al planificar otro día en Asignaciones, el pool «Sin asignar» ofrecía todo el
inventario sin preasignar (un domingo sin planificar: 148 piezas), también las que ese día no iban a tener a nadie
(p. ej. la 600, cuyo huésped se iba el viernes, salía el sábado). Detalle y decisiones en `docs/asignacion.md` §3.2.

**Qué cambia:**
- `src/Services/OcupacionFuturaService.php` (nuevo): pide a Cloudbeds las reservas de ese día
  (`getReservations`, la misma consulta que usa el sync para contar huéspedes; la API key ya tiene el permiso) y
  clasifica cada pieza en se va / cambio / sigue / llega. Cache de 10 min por hotel y fecha en
  `storage/cache/ocupacion/` (se crea sola). Sin reintentos y 10 s de timeout: la pantalla está esperando.
- `AsignacionService::vistaConsolidada`: en un día **futuro** el pool deja solo se va, cambio y sigue, cada pieza
  con una etiqueta (`tipo_dia`: «Se va», «Cambio», «Sábanas» si sigue y le toca, o nada); fuera las que solo
  reciben huésped y las sin reserva. Si Cloudbeds no contesta, ese hotel muestra todo con un aviso ámbar.
- `views/asignaciones.php` + `views/componentes/filtro-dia-pool.php` (nuevo): etiqueta en cada tarjeta, fila de
  filtros con conteo (Todas · Se va · Cambio · Sábanas · Sigue, botones de 44 px), tarjetas del día futuro en
  blanco (sin el color del estado de hoy) y una línea en el aviso azul.
- Colas de cada persona ese día: la misma etiqueta en vez del estado de hoy; una preasignada que ese día no
  necesita aseo dice «Sin limpieza» (`AsignacionService::anotarColaFutura`).
- `CloudbedsClient::desdeConfig()` acepta los reintentos (el sync sigue con los de siempre).
- **No cambian:** hoy, los días pasados ni las preasignaciones ya hechas.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/`, sin cambios en los cron.

**ZIP** `build/limpieza-v715-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y la fila de la v7.15 del `CHANGELOG.md` fechada antes (`ef0af8e`). Archivos: `CHANGELOG.md`,
`src/Services/AsignacionService.php`, `src/Services/CloudbedsClient.php`, `src/Services/OcupacionFuturaService.php`
(nuevo), `views/asignaciones.php` y `views/componentes/filtro-dia-pool.php` (nuevo). Vuelta atrás: los cuatro que
existían, en la v7.14.1 (`c1cc4f8`): `build/limpieza-v715-vuelta-atras.zip`; los dos nuevos pueden quedar (la v7.14.1 no
los usa).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.15** (incógnito) y `/api/health` 200.
2. Asignaciones → **mañana**: el aviso azul suma «Se muestran las piezas que ese día necesitan limpieza, según las
   reservas de Cloudbeds», **sin** aviso ámbar; «Sin asignar» trae bastante menos que el inventario completo, y
   arriba están los botones con su conteo.
3. Comparar con el calendario de Cloudbeds de ese día: una que se va → «Se va»; una que sale y entra →
   «Cambio»; una pieza libre o que solo recibe huésped → **no** aparece.
4. En el celular: tocar «Se va» deja solo esas; «Todas» vuelve a la lista completa. En la cola de quien ya
   tenga piezas preasignadas ese día, cada una con su etiqueta (o «Sin limpieza»).
5. Hoy, sin cambios (pool de sucias con sus colores y puntos).
6. Si sale el aviso ámbar: buscar `getReservations de un día futuro` / `no se pudieron leer las reservas de un día
   futuro` en `storage/logs/` (canal `cloudbeds`).

**Desplegada el 06/11/2026 ~17:20** (ZIP `build/limpieza-v715-delta.zip` desde `ef0af8e`, sin SQL). Smoke OK
(Nicolás): el pool de un día futuro trae los filtros con su conteo (Todas 116 · Se va 1 · Cambio 3 · Sábanas 5 · Sigue
105) y las etiquetas en las tarjetas, y las piezas revisadas coinciden con el calendario de Cloudbeds. A las 17:25
`/api/health` respondía 200 con `checks.esquema.ok: true`. Las 2 piezas de «Todas» que no caen en ningún tipo son las
que no están enlazadas a Cloudbeds (salen sin etiqueta, como estaba previsto; se ven con el SELECT de
`cloudbeds_room_id` vacío).

### 11.46 Release "supervisora con Apoyo en «Otros»" → v7.15.1

Origen: Nicolás, 06/11/2026. Desde la v7.14 (pestañas «Aseo / Otros») una Supervisora no aparecía para asignarle
piezas, ni siquiera con el rol Apoyo. «Otros» dejaba fuera a quien reparte (`asignaciones.asignar_manual`) y los
permisos se suman entre roles: con Supervisora + Apoyo seguía teniendo `asignar_manual`. Hasta la v7.13 sí salía,
porque la lista era «todos los que tienen turno ese día». Detalle en `docs/asignacion.md` §3.1.

**Qué cambia:**
- `src/Services/PersonalAsignableService.php`: «Otros» deja fuera solo al Admin (permiso llave
  `permisos.asignar_a_rol`) y ya no a quien tiene `asignaciones.asignar_manual`. Supervisora con Apoyo → «Otros»,
  con o sin turno. Supervisora sola → sigue sin salir (no tiene `habitaciones.ver_asignadas_propias`), igual que
  Recepción y Mantención sin Apoyo (decisión de Nicolás).
- Vale para Asignaciones (tablero y clásico) y para «Pedir limpieza» de Áreas comunes, que usan la misma lista.
- **No cambian:** la pestaña «Aseo», el auto-asignar (solo aseo con turno) ni lo que ve la supervisora en su Inicio.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/`, sin cambios en los cron.

**ZIP** `build/limpieza-v7151-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y la fila de la v7.15.1 del `CHANGELOG.md` fechada antes. Archivos: `CHANGELOG.md` y
`src/Services/PersonalAsignableService.php`. Vuelta atrás: los dos en la v7.15 (`a72a179`):
`build/limpieza-v7151-vuelta-atras.zip`.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.15.1** (incógnito) y `/api/health` 200.
2. Usuarios: confirmar que la supervisora de la prueba tiene los roles Supervisora **y** Apoyo.
3. Asignaciones → hoy: la supervisora aparece en la pestaña «Otros» (con o sin turno cargado). Una supervisora
   sin Apoyo y el Admin (sin piezas ese día) **no** aparecen.
4. Áreas comunes → «Pedir limpieza»: la misma persona en «Otros».
5. Opcional: asignarle una pieza, y con su usuario abrirla desde Habitaciones y ver «Comenzar limpieza»;
   después quitarle la asignación.

**Desplegada el 06/11/2026 ~18:00** (ZIP `build/limpieza-v7151-delta.zip` desde `9f17a19`, sin SQL). Smoke OK
(Nicolás).

### 11.47 Release "ayuda «?» de Asignaciones al día" → v7.15.2

Origen: Nicolás, 06/11/2026 («actualizar el tour guiado con los últimos cambios»). Se revisó la Vista Guiada
contra la v7.13–v7.15.1: la v7.13 (RUT), la v7.14 (pestañas Aseo/Otros, Áreas en el celular) y la v7.14.1
(pestaña Aseo de Reportes) ya estaban; faltaba la v7.15.

**Qué cambia (solo `src/Support/Tours.php`):**
- Asignaciones → «Repartir las piezas» (v3 → **v4**): el paso «Planificar otro día» dice que ese día solo salen
  las piezas que necesitan limpieza según Cloudbeds; dos pasos nuevos: «Qué toca en cada pieza» (etiquetas «Se va»,
  «Cambio», «Sábanas», sin etiqueta = sigue, y los botones con conteo que filtran) y «La cola de ese día» (la
  misma etiqueta en la cola; «Sin limpieza» = ese día no necesita aseo, se puede quitar).
- Asignaciones → «Auto-asignar todo» (v2 → **v3**): reparte solo entre el personal de Aseo con turno (la pestaña
  «Otros» no recibe; ya era así desde que existe `asignaciones.excluir_auto`).
- Al subir la versión del recorrido, quien ya lo vio lo ve marcado como nuevo.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/`, sin cambios en los cron.

**ZIP** `build/limpieza-v7152-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se
extrae en `public_html/`) y la fila de la v7.15.2 del `CHANGELOG.md` fechada antes. Archivos: `CHANGELOG.md` y
`src/Support/Tours.php`. Vuelta atrás: los dos en la v7.15.1 (`5d3da93`): `build/limpieza-v7152-vuelta-atras.zip`.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.15.2** (incógnito) y `/api/health` 200.
2. Asignaciones (Tablero) → «?»: «Repartir las piezas» y «Auto-asignar todo» salen como nuevos; «Repartir» tiene
   5 pasos y el 4º y 5º apuntan a «Sin asignar» y al equipo.

**Desplegada el 07/11/2026 ~18:10** (ZIP `build/limpieza-v7152-delta.zip` desde `da79f6e`, sin SQL; la fila del
CHANGELOG se re-fechó al 07/11 porque el deploy pasó del 06/11). Smoke OK (Nicolás).

### 11.48 Release "Cambio Tarea" → v7.16

Origen: pedido de gerencia del 06/11/2026; plan aprobado por Nicolás el 07/11/2026. En noviembre mucha gente de Aseo
fue a apoyar a otras áreas: hizo menos piezas, le bajaron las piezas por día y con eso el bono. Es la primera de dos
entregas. Esta solo **guarda el dato**; el bono por hora llega en la v7.17. Detalle en [cambio-tarea.md](cambio-tarea.md).

**Qué cambia:**
- **Pantalla nueva «Cambio Tarea»** (`/cambio-tarea`):
  - la supervisora anota cuántas horas estuvo **hoy** cada persona de Aseo en otra área, de media en media hora y con
    varias áreas si hace falta;
  - se guarda solo a cada cambio, **solo el mismo día** (el servidor lo exige con un 409);
  - quien trabajó sin turno cargado sale «Sin turno», y ahí mismo se le carga.
- **Dónde se entra:** el menú lateral, una tarjeta en el Inicio de la supervisora (el celular entra por ahí) y un botón
  en el encabezado de Asignaciones.
- **Lista nueva «Áreas de Cambio Tarea»** (`area_apoyo`) en Ajustes → Checklists y listas, con Recepción, Lavandería,
  Mantención, Cocina y Bodega.
- **Permiso nuevo `cambio_tarea.registrar`** para todo rol que hoy reparte piezas (`asignaciones.asignar_manual`:
  Supervisora y Admin).
- **El bono todavía no cambia.**

**Lleva SQL:** la tabla nueva, el CHECK de la lista, sus opciones y el permiso. Sin `.env` (el interruptor
`CAMBIO_TAREA_NAVEGAR_DIAS` es opcional y queda apagado si falta), sin `vendor/`, sin estáticos de `public/` y sin
cambios en los cron.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- 1) CHECK vivo de listas_opciones.lista. Esperado: UNA fila (`lista`) sin 'area_apoyo' (más la de `activo`, que es
--    de otra columna). Si sale una SEGUNDA fila que también enumera las listas, avisar antes de seguir.
SELECT CONSTRAINT_NAME, CHECK_CLAUSE
  FROM information_schema.CHECK_CONSTRAINTS
 WHERE CONSTRAINT_SCHEMA = 'cat6852_australia' AND TABLE_NAME = 'limpieza_listas_opciones';

-- 2) La tabla nueva no existe todavía y los id a los que apunta son INT. Esperado: 0, y dos filas int(11).
SELECT COUNT(*) FROM information_schema.tables
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_horas_otras_areas';
SELECT TABLE_NAME, COLUMN_TYPE FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND column_name = 'id'
   AND table_name IN ('limpieza_usuarios', 'limpieza_listas_opciones');

-- 3) Ni la lista ni el permiso existen. Esperado: 0 y 0.
SELECT COUNT(*) FROM cat6852_australia.limpieza_listas_opciones WHERE lista = 'area_apoyo';
SELECT COUNT(*) FROM cat6852_australia.limpieza_permisos WHERE codigo = 'cambio_tarea.registrar';

-- 4) Roles que hoy reparten piezas: son los que recibirán el permiso. Esperado: Admin y Supervisora.
SELECT r.nombre
  FROM cat6852_australia.limpieza_rol_permisos rp
  JOIN cat6852_australia.limpieza_roles r ON r.id = rp.rol_id
 WHERE rp.permiso_codigo = 'asignaciones.asignar_manual'
 ORDER BY r.nombre;
```

#### SQL (phpMyAdmin, ANTES del ZIP)

```sql
ALTER TABLE cat6852_australia.limpieza_listas_opciones
  MODIFY COLUMN lista VARCHAR(30) NOT NULL CHECK (lista IN (
    'rechazo', 'sin_inspeccion', 'reasignar', 'area_apoyo', 'saltar', 'nota_recepcion', 'ticket_tipo', 'ticket_respuesta'));

CREATE TABLE cat6852_australia.limpieza_horas_otras_areas (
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
    FOREIGN KEY (usuario_id) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (area_id) REFERENCES cat6852_australia.limpieza_listas_opciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (registrado_por) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO cat6852_australia.limpieza_listas_opciones (lista, nombre, orden) VALUES
  ('area_apoyo', 'Recepción', 1), ('area_apoyo', 'Lavandería', 2), ('area_apoyo', 'Mantención', 3),
  ('area_apoyo', 'Cocina', 4), ('area_apoyo', 'Bodega', 5);

INSERT INTO cat6852_australia.limpieza_permisos (codigo, descripcion, categoria, scope) VALUES
  ('cambio_tarea.registrar', 'Anotar en «Cambio Tarea» las horas que alguien de Aseo estuvo hoy en otra área (solo el mismo día)', 'Turnos', 'global');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT rp.rol_id, 'cambio_tarea.registrar'
  FROM cat6852_australia.limpieza_rol_permisos rp
 WHERE rp.permiso_codigo = 'asignaciones.asignar_manual';

UPDATE cat6852_australia.limpieza_permisos
   SET descripcion = 'Editar las listas de selección: motivos de rechazo, de «No se pudo inspeccionar», de saltar y de reasignar una habitación, del NO de Recepción, mensajes a la mucama, tipos y respuestas de tickets y áreas de «Cambio Tarea» (Ajustes → Checklists y listas)'
 WHERE codigo = 'listas.editar';
```

La base va escrita en cada tabla, también en las FK (§11.34). El `MODIFY` reemplaza el CHECK de la columna con la lista
completa: nada de `DROP CONSTRAINT` (ver incidente-2026-09-23.md §5). `scripts/migrate-add-cambio-tarea.php` hace lo
mismo. Se probó en los tests sobre una base SQLite como la de antes de la v7.16: amplía, crea, siembra y da el permiso,
y la segunda corrida no hace nada.

**Comprobación:**
- el precheck (1) muestra `'area_apoyo'`;
- el (2) da 1;
- el (3) da 5 y 1;
- el permiso queda en 2 roles: `SELECT COUNT(*) FROM cat6852_australia.limpieza_rol_permisos WHERE permiso_codigo = 'cambio_tarea.registrar'`;
- después del ZIP, `/api/health` → `checks.esquema.ok: true`.

**El ZIP no se sube sin el SQL.** El verificador vería la tabla y el permiso faltantes (health 503) y la pantalla nueva
daría error.

#### ZIP

`build/limpieza-v716-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en
`public_html/`). La fila de la v7.16 del `CHANGELOG.md` se fecha antes de armarlo (§10 paso 0) y tiene que terminar en
« |». Todo va a `limpieza/app_core/`:
- `CHANGELOG.md` y `.env.example`;
- `docs/database-schema{,.mariadb}.sql`, porque los lee el verificador;
- `database/seeds/{listas_opciones,permisos,roles}.php`;
- `scripts/migrate-add-cambio-tarea.php`;
- en `src/`:
  - `src/Controllers/{CambioTareaController,PaginasController}.php`;
  - `src/Core/Kernel.php`;
  - `src/Helpers/HorasTurno.php`;
  - `src/Services/{CambioTareaService,CambioTareaException,ListasOpcionesService}.php`;
  - `src/Support/{Tours,TourResolver}.php`;
- en `views/`:
  - `views/{cambio-tarea,asignaciones,home-supervisora}.php`;
  - `views/componentes/sidebar.php`;
  - `views/recursos/ajustes/listas-opciones.js`.

**Vuelta atrás:** `build/limpieza-v716-vuelta-atras.zip`, con los archivos que ya existían en la v7.15.2 (`edca6d0`).
- Los archivos nuevos pueden quedar, porque nada los llama.
- El SQL también puede quedar: la v7.15.2 no lee la tabla, la lista ni el permiso, y el CHECK más ancho no le molesta.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.16** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. **Como Supervisora:**
   - en el Inicio aparece la tarjeta «Cambio Tarea»;
   - al abrirla sale el personal de Aseo de hoy (solo nombres, «Sin novedades» a la derecha) y el buscador encuentra a
     alguien escribiendo parte de su nombre.
3. **Probar el guardado** con alguien que de verdad estuvo hoy en otra área: tocarla, «+ Otra área», elegir el área y
   las horas, y ver «✓ Guardado». Al recargar, la fila dice el área y las horas.
   - Si nadie apoyó hoy, se prueba con cualquiera y después se quita con el basurero (dice «Sin novedades»). Queda en
     el registro de auditoría.
4. Ajustes → Checklists y listas → «Listas»: la tarjeta «Áreas de Cambio Tarea» con 5 opciones.
5. Asignaciones: el botón de las flechas cruzadas lleva a Cambio Tarea.

**Consulta de uso** (cuántas horas en otras áreas se anotaron, por día y área):

```sql
SELECT h.fecha, lo.nombre AS area, COUNT(*) AS personas, SUM(h.minutos) / 60 AS horas
  FROM cat6852_australia.limpieza_horas_otras_areas h
  JOIN cat6852_australia.limpieza_listas_opciones lo ON lo.id = h.area_id
 GROUP BY h.fecha, lo.nombre
 ORDER BY h.fecha DESC, lo.nombre;
```

**Desplegada el 08/11/2026 ~01:10.** Primero el SQL de arriba en phpMyAdmin (precheck como se esperaba; comprobación:
tabla 1, 5 opciones `area_apoyo`, permiso en 2 roles) y después el ZIP `build/limpieza-v716-delta.zip` desde
`251b3d9`. `/api/health` 200 con `esquema.ok: true` (01:09:57). Smoke OK (Nicolás).

### 11.49 Release "Horas extras" → v7.17

Origen: pedido de gerencia del 06/11/2026; decisiones de Nicolás del 07/11/2026 (las extras las carga el Admin como
total del mes) y del 08/11/2026 (cuadrícula del año, plazo hasta el 6 del mes siguiente, y la ventana sale antes que
los KPIs por hora, que pasan a ser la v7.18). Esta entrega solo **guarda el dato**. Detalle en
[horas-extras.md](horas-extras.md).

**Qué cambia:**
- **Botón nuevo «Horas extras»** en Reportes → Mensual, al lado de «Corte hab./día». Abre una cuadrícula del año:
  - filas = personas de Aseo y columnas = meses, con el total de horas extras de cada mes;
  - de media en media hora, hasta 100 h; se guarda solo al salir de la casilla;
  - cada mes se escribe desde su día 1 hasta el **6 del mes siguiente** (el servidor lo exige con un 409); el resto,
    solo lectura. Empieza en noviembre de 2026.
- **Permiso nuevo `horas_extras.registrar`** para todo rol que hoy edita el corte del bono (`reportes.editar_corte`:
  el Admin). La supervisora no lo ve.
- La ayuda «?» de Reportes («Consultar los resúmenes») suma un paso sobre el botón, solo para quien lo tiene.
- **El bono todavía no cambia.**

**Lleva SQL:** la tabla nueva y el permiso. Sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los
cron.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- 1) La tabla nueva no existe todavía y el id al que apunta es INT. Esperado: 0, y una fila int(11).
SELECT COUNT(*) FROM information_schema.tables
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_horas_extras';
SELECT TABLE_NAME, COLUMN_TYPE FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND column_name = 'id' AND table_name = 'limpieza_usuarios';

-- 2) El permiso no existe. Esperado: 0.
SELECT COUNT(*) FROM cat6852_australia.limpieza_permisos WHERE codigo = 'horas_extras.registrar';

-- 3) Roles que hoy editan el corte: son los que recibirán el permiso. Esperado: Admin.
SELECT r.nombre
  FROM cat6852_australia.limpieza_rol_permisos rp
  JOIN cat6852_australia.limpieza_roles r ON r.id = rp.rol_id
 WHERE rp.permiso_codigo = 'reportes.editar_corte'
 ORDER BY r.nombre;
```

#### SQL (phpMyAdmin, ANTES del ZIP)

```sql
CREATE TABLE cat6852_australia.limpieza_horas_extras (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id      INT NOT NULL,
    mes             VARCHAR(7) NOT NULL,
    minutos         INT NOT NULL CHECK (minutos > 0 AND minutos <= 6000 AND minutos % 30 = 0),
    registrado_por  INT NULL,
    created_at      VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at      VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE KEY uq_horas_extras (usuario_id, mes),
    KEY idx_horas_extras_mes (mes),
    FOREIGN KEY (usuario_id) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (registrado_por) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO cat6852_australia.limpieza_permisos (codigo, descripcion, categoria, scope) VALUES
  ('horas_extras.registrar', 'Cargar las horas extras del mes del personal de Aseo (Reportes → Mensual → Horas extras)', 'Reportes', 'global');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT rp.rol_id, 'horas_extras.registrar'
  FROM cat6852_australia.limpieza_rol_permisos rp
 WHERE rp.permiso_codigo = 'reportes.editar_corte';
```

La base va escrita en cada tabla, también en las FK (§11.34). `scripts/migrate-add-horas-extras.php` hace lo mismo. Se
probó en los tests sobre una base SQLite como la de antes de la v7.17: crea la tabla y da el permiso, y la segunda
corrida no hace nada.

**Comprobación:**
- el precheck (1) da 1;
- el (2) da 1;
- el permiso queda en tantos roles como salieron en el (3):
  `SELECT COUNT(*) FROM cat6852_australia.limpieza_rol_permisos WHERE permiso_codigo = 'horas_extras.registrar'`;
- después del ZIP, `/api/health` → `checks.esquema.ok: true`.

**El ZIP no se sube sin el SQL.** El verificador vería la tabla y el permiso faltantes (health 503) y la ventana nueva
daría error.

#### ZIP

`build/limpieza-v717-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en
`public_html/`). La fila de la v7.17 del `CHANGELOG.md` se fecha antes de armarlo (§10 paso 0) y tiene que terminar en
« |». Todo va a `limpieza/app_core/`:
- `CHANGELOG.md`;
- `docs/database-schema{,.mariadb}.sql`, porque los lee el verificador;
- `database/seeds/permisos.php`;
- `scripts/migrate-add-horas-extras.php`;
- en `src/`:
  - `src/Controllers/HorasExtrasController.php`;
  - `src/Core/Kernel.php`;
  - `src/Helpers/HorasTurno.php` (solo un comentario);
  - `src/Services/{HorasExtrasService,HorasExtrasException,CambioTareaService}.php` (en CambioTareaService, solo
    comentarios);
  - `src/Support/Tours.php`;
- en `views/`: `views/{reportes,cambio-tarea}.php` (en cambio-tarea, solo un comentario).

**Vuelta atrás:** `build/limpieza-v717-vuelta-atras.zip`, con los archivos que ya existían en la v7.16 (`83d6fdf`).
- Los archivos nuevos pueden quedar, porque nada los llama.
- El SQL también puede quedar: la v7.16 no lee la tabla ni el permiso.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.17** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. **Como Admin**, en Reportes → Mensual:
   - al lado de «Corte hab./día» aparece el botón «Horas extras»;
   - abre la cuadrícula de 2026 con el personal de Aseo (sin supervisoras ni Recepción); la columna de noviembre va en
     azul con «hasta 06/12» y de enero a octubre sale «—»;
   - el buscador encuentra a alguien escribiendo parte de su nombre.
3. **Probar el guardado:** escribir las horas extras de noviembre de alguien que de verdad las tenga y salir de la
   casilla: borde verde. Al cerrar y abrir de nuevo, sigue ahí.
   - Si nadie tiene extras todavía, se prueba con cualquiera y después se vacía la casilla (queda sin extras). Queda en
     el registro de auditoría.
4. **Como Supervisora:** en Reportes → Mensual no aparece el botón.

**Consulta de uso** (lo cargado por mes y persona):

```sql
SELECT he.mes, u.nombre, he.minutos / 60 AS horas, he.updated_at
  FROM cat6852_australia.limpieza_horas_extras he
  JOIN cat6852_australia.limpieza_usuarios u ON u.id = he.usuario_id
 ORDER BY he.mes DESC, u.nombre;
```

**Desplegada el 08/11/2026 ~04:47.** Primero el SQL de arriba en phpMyAdmin (precheck como se esperaba: tabla 0,
`limpieza_usuarios.id` int(11), permiso 0, corte solo en Admin; comprobación 1, 1 y 1) y después el ZIP
`build/limpieza-v717-delta.zip` desde `0ff6858`. `/api/health` 200 con `esquema.ok: true` (04:48:06). Smoke OK
(Nicolás).

**Cambio de roles en producción, el mismo día (Nicolás, desde Ajustes → Roles y Permisos):** el rol Supervisora
recibió `reportes.ver`, así que ahora entra a Reportes (KPIs de Aseo, Recepción y Mensual; el corte en solo lectura). No
tiene `reportes.ver_supervisoras` ni `horas_extras.registrar`. Hasta ahora la Supervisora nunca había tenido Reportes; la
semilla `database/seeds/roles.php` sigue sin dárselo (solo vale para una base nueva).

### 11.50 Release "KPIs por hora" → v7.18

Origen: pedido de gerencia del 06/11/2026; decisiones de Nicolás del 07 y 08/11/2026. Detalle en
[kpis-sueldos.md](kpis-sueldos.md), «KPIs por hora».

**Qué cambia, solo desde noviembre de 2026 (octubre y antes quedan igual):**
- El bono de Aseo y la Productividad se miden por hora: horas en Aseo = turnos de los días trabajados + extras del mes −
  horas en otras áreas.
- El corte se escribe por hora, el mismo para jornada completa y parcial.
- Un día cuenta como trabajado si la persona empezó alguna limpieza (pieza o área común) o tiene horas anotadas en
  Cambio Tarea. Sin turno cargado, ese día vale 7,5 h en completa y 3,75 h en parcial.
- El Excel mensual suma 4 columnas de horas entre «Hab. hechas» y «Observaciones», y «Act. por hora» reemplaza a «Act.
  por día». **Avisar a RRHH** si pegan la planilla por posición.

**No lleva SQL:** el corte por hora se guarda en `alertas_config`, con la clave nueva `bono_corte_hab_hora_YYYY-MM`. Sin
`.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

#### ZIP

`build/limpieza-v718-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` desde `7c4b80f` y la
fila de la v7.18 del `CHANGELOG.md` fechada (se extrae en `public_html/`). Todo va a `limpieza/app_core/`:
- `CHANGELOG.md`;
- `src/Controllers/ReportesController.php`;
- `src/Services/{BonoAseoService,HorasAseoService,HorasExtrasService,ReportesService}.php` (`HorasAseoService` es nuevo;
  en `HorasExtrasService`, solo un comentario);
- `src/Support/Tours.php`;
- `views/reportes.php`.

**Vuelta atrás:** `build/limpieza-v718-vuelta-atras.zip`, con los archivos que ya existían en la v7.17 (`0ff6858`).
`HorasAseoService.php` puede quedar, porque nada lo llama, y la clave del corte por hora también.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Después de subir:** el Admin guarda el corte de noviembre en Reportes → Mensual. Mientras no se guarde, se usa el corte
por día del mes ÷ 7,5 (18 → 2,40).

**Smoke:**
1. Badge **v7.18** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. **Como Admin**, en Reportes → Mensual, con noviembre:
   - el cuadro dice «Corte hab./hora» y las columnas «Horas» y «Act./hora» traen datos;
   - al pasar el mouse por las horas de alguien aparece el detalle (turnos + extras − otras áreas);
   - escribir 18 como corte da error; guardar el corte real queda sin error.
3. **Con octubre:** vuelve «Corte hab./día», sin columna «Horas», y los números son los de siempre.
4. **Reportes → Aseo** con «Últimos 7 días» (si el período empieza en noviembre): Productividad en hab/hora con «sin extras
   del mes».
5. **Exportar Excel → Resumen mensual** de noviembre: trae las columnas de horas y el total no se corre.
6. **Como Supervisora:** el corte en solo lectura y sin el botón «Horas extras».

**Desplegada el 08/11/2026.** ZIP `build/limpieza-v718-delta.zip` desde `7c4b80f` con la fila del `CHANGELOG.md` fechada, sin
SQL. `/api/health` 200 con `esquema.ok: true` (07:03:33). Smoke OK (Nicolás).

### 11.51 Release "comentarios en tickets y orden en Inspección" → v7.19 (junto con la v7.18.1)

Origen: reunión del 08/11/2026 (v7.19) y Nicolás, 09/11/2026 (v7.18.1, el turno parcial es de 4 h). Plan del lote: v7.19 a v7.26.

**Qué cambia:**
- **v7.18.1:** un día trabajado sin turno cargado en jornada parcial vale 4 h, ya no 3,75 h. Solo desde noviembre de 2026.
- **v7.19, Tickets:** comentario escrito opcional en el detalle y al cerrar. Alcanza con la respuesta de la lista, con el texto o con ambos.
- **v7.19, Inspección:** botón «Ordenar» con Prioridad, Número ascendente y Por piso. Solo reordena la pantalla y no toca `auditoria_orden`.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

**ZIP:** `build/limpieza-v719-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` desde `ef0ec82` y las filas del
`CHANGELOG.md` fechadas (se extrae en `public_html/`). 8 archivos: `CHANGELOG.md`, `src/Controllers/TicketsController.php`,
`src/Services/{AuditoriaService,HorasAseoService}.php`, `views/{auditoria-bandeja,reportes,tickets}.php` y `views/recursos/tickets/tickets.js`.
**Vuelta atrás:** `build/limpieza-v719-vuelta-atras.zip`, con los mismos archivos en la v7.18.1 (`7ad3d67`).

**Desplegada el 09/11/2026** (Nicolás). `/api/health` 200 con `esquema.ok: true` (21:12:35). Smoke: sin confirmar al registrar.

### 11.52 Release "registro de días pasados en Asignaciones" → v7.20

Origen: reunión del 08/11/2026 (Rafael Rodas: lo que limpió en la mañana desaparecía si la pieza se reasignaba en la tarde).

**Qué cambia:** un día pasado en Asignaciones pasa a modo Registro, solo para ver: por persona, cada limpieza con pieza,
Mañana/Tarde (corte fijo a las 16:00 por la hora de inicio), hora de término y estado de esa limpieza, y aparte lo que le quedó
sin limpiar. Asignar, desasignar, reasignar, reordenar y el automático en una fecha pasada responden 409 `DIA_CERRADO`.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

**ZIP:** `build/limpieza-v720-delta.zip`, desde `5d3b44b` (se extrae en `public_html/`). 4 archivos: `CHANGELOG.md`,
`src/Controllers/AsignacionesController.php`, `src/Services/ReportesService.php` y `views/asignaciones.php`.
**Vuelta atrás:** `build/limpieza-v720-vuelta-atras.zip`, con los mismos archivos en `3bc0c5f` (v7.19.1).

**Desplegada** (Nicolás, avisó el 10/11/2026). `/api/health` 200 con `esquema.ok: true` (00:17:50 del 10/11). Smoke: sin confirmar
al registrar. Por comprobar con datos reales: las piezas de Rafael Rodas en un día de octubre contra «Limpiadas» de Reportes.

### 11.53 Release "nombre completo y tablas fijas en Reportes" → v7.20.1

Origen: Nicolás, 10/11/2026.

**Qué cambia:** en Reportes, las tablas muestran el nombre completo, no solo el primer nombre (Detalle por trabajadora, Ficha de
KPIs y Por inspectora). En las tablas de personas (Aseo ×2, Por inspectora, Mensual ×2 y Por recepcionista), el encabezado y la
columna del nombre quedan fijos: cada tabla se desplaza dentro de su caja, con un alto máximo del 70 % de la pantalla.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

**ZIP:** `build/limpieza-v7201-delta.zip` (se extrae en `public_html/`). 2 archivos: `CHANGELOG.md` y `views/reportes.php`.
**Vuelta atrás:** `build/limpieza-v7201-vuelta-atras.zip`, con los mismos archivos en la v7.20 (`5d3b44b`).

**Desplegada el 10/11/2026** (Nicolás). `/api/health` 200 con `esquema.ok: true` (00:22:00). Smoke: sin confirmar al registrar.

### 11.54 Release "cámara para 3 fotos seguidas en tickets" → v7.21

Origen: reunión del 08/11/2026 (con `<input capture>` el teléfono entregaba una foto y cerraba la cámara).

**Qué cambia:** al crear y al cerrar un ticket, «Tomar fotos» abre una cámara propia (`getUserMedia`) que queda abierta y
saca hasta 3 fotos seguidas; vuelven juntas con «Listo», la X o al llegar al máximo. Sin permiso o sin cámara, la misma
pantalla ofrece la cámara del teléfono (una foto por toque). «Galería» sigue igual. Detalle en `docs/tickets.md` §5.1.

**Sin SQL**, sin `.env`, sin `vendor/` y sin cambios en los cron. **Sin estáticos de `public/` ni cambio de `sw.js`:** el JS
nuevo va en `views/recursos/`, que la app sirve y el service worker pide siempre a la red (solo `/assets/` va con caché).

**ZIP:** `build/limpieza-v721-delta.zip` (se extrae en `public_html/`). 7 archivos: `CHANGELOG.md`,
`views/componentes/{camara-fotos,modal-ticket-nuevo}.php`, `views/recursos/componentes/{camara-fotos,modal-ticket-nuevo}.js`,
`views/recursos/tickets/tickets.js` y `views/tickets.php`.
**Vuelta atrás:** `build/limpieza-v721-vuelta-atras.zip`, con los 5 archivos que ya existían en la v7.20.1 (`fdba731`). Los dos
archivos nuevos (`camara-fotos.*`) pueden quedar en el servidor: la versión anterior no los usa.

**Smoke:** badge v7.21 en incógnito y `/api/health` 200. En un Android y en un iPhone reales (también con la app instalada en
la pantalla de inicio): crear un ticket de prueba con «Tomar fotos», aceptar el permiso, sacar 3 seguidas, enviarlo y ver las 3
en el detalle; después cerrarlo con fotos (la app no borra tickets: queda cerrado, con «prueba» en el comentario).

**Desplegada el 10/11/2026** (Nicolás). Smoke OK en celulares reales (Nicolás). Para borrar el ticket de prueba (#396)
quedó `build/consultas/borrar-ticket-prueba-396.sql` (sin confirmar si se corrió).

### 11.55 Release "supervisores y aviso a mantención" → v7.22

Origen: reunión del 08/11/2026; decisiones de Nicolás del 10/11/2026. La idea de los supervisores en la ficha de cada
persona es de Nicolás, y reemplaza a las «áreas» del plan. Detalle en [tickets.md](tickets.md) §6.2.

**Qué cambia:**
- **Supervisores en la ficha de cada persona** (Usuarios): uno o varios. Solo se elige a quien está activo y tiene el
  permiso nuevo `usuarios.ser_supervisor` (Admin y Supervisora; otra jefatura se agrega dándole el permiso en Ajustes,
  Nicolás 10/11/2026). Editar pide `usuarios.editar`.
- **Al asignar un ticket**, el aviso le llega también a los supervisores de cada persona asignada.
- **Mantención** (permiso nuevo `tickets.aviso_mantencion`, para el rol Mantenimiento):
  - barra arriba de cada pantalla con sus trabajos abiertos y los tickets sin responsable;
  - aviso de cada ticket nuevo sin responsable;
  - recordatorio de la mañana (de 08:00 a 12:00, una vez por persona y día);
  - «+ Todo Mantenimiento» elige por el permiso.
- **Permisos para asignar:** sin cambios (decisión de Nicolás).

**Lleva SQL:** la tabla nueva, los dos permisos (`tickets.aviso_mantencion` al rol Mantenimiento y
`usuarios.ser_supervisor` a Admin y Supervisora) y las supervisoras de Aseo precargadas. Sin
`.env`, sin `vendor/` y sin estáticos de `public/`. **La línea del cron no cambia**, pero `scripts/sync-cloudbeds.php`
(el script que corre) suma el recordatorio.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- 1) La tabla nueva no existe todavía y el id al que apunta es INT. Esperado: 0, y una fila int(11).
SELECT COUNT(*) FROM information_schema.tables
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_usuarios_supervisores';
SELECT COLUMN_TYPE FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_usuarios' AND column_name = 'id';

-- 2) Los permisos no existen. Esperado: 0.
SELECT COUNT(*) FROM cat6852_australia.limpieza_permisos
 WHERE codigo IN ('tickets.aviso_mantencion', 'usuarios.ser_supervisor');

-- 3) Los roles que los reciben existen. Esperado: tres filas (el 10/11: Admin 4, Mantenimiento 5, Supervisora 2).
SELECT id, nombre FROM cat6852_australia.limpieza_roles
 WHERE nombre IN ('Mantenimiento', 'Admin', 'Supervisora')
 ORDER BY nombre;

-- 4) Cuántos pares de supervisión se van a precargar: personas activas de Aseo × supervisoras activas.
--    El 10/11 eran 16 × 2 = 32.
SELECT COUNT(*) AS pares, COUNT(DISTINCT a.id) AS personas_aseo, COUNT(DISTINCT s.id) AS supervisoras
  FROM cat6852_australia.limpieza_usuarios a
  JOIN cat6852_australia.limpieza_usuarios_roles ura ON ura.usuario_id = a.id
  JOIN cat6852_australia.limpieza_roles ra ON ra.id = ura.rol_id AND ra.nombre = 'Aseo'
  JOIN cat6852_australia.limpieza_usuarios s ON s.activo = 1 AND s.id <> a.id
  JOIN cat6852_australia.limpieza_usuarios_roles urs ON urs.usuario_id = s.id
  JOIN cat6852_australia.limpieza_roles rs ON rs.id = urs.rol_id AND rs.nombre = 'Supervisora'
 WHERE a.activo = 1;
```

#### SQL (phpMyAdmin, ANTES del ZIP)

```sql
CREATE TABLE cat6852_australia.limpieza_usuarios_supervisores (
    usuario_id      INT NOT NULL,
    supervisor_id   INT NOT NULL,
    created_at      VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    PRIMARY KEY (usuario_id, supervisor_id),
    KEY idx_usuarios_supervisores_supervisor (supervisor_id),
    FOREIGN KEY (usuario_id) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE CASCADE,
    FOREIGN KEY (supervisor_id) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO cat6852_australia.limpieza_permisos (codigo, descripcion, categoria, scope) VALUES
  ('tickets.aviso_mantencion', 'Atender tickets: ver arriba de cada pantalla los trabajos abiertos, recibir el aviso de cada ticket nuevo sin responsable y el recordatorio diario', 'Tickets', 'global'),
  ('usuarios.ser_supervisor', 'Poder ser elegido como supervisor de otras personas (recibe el aviso cuando les asignan un ticket)', 'Usuarios', 'global');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'tickets.aviso_mantencion'
  FROM cat6852_australia.limpieza_roles
 WHERE nombre = 'Mantenimiento';

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'usuarios.ser_supervisor'
  FROM cat6852_australia.limpieza_roles
 WHERE nombre IN ('Admin', 'Supervisora');

INSERT INTO cat6852_australia.limpieza_usuarios_supervisores (usuario_id, supervisor_id)
SELECT DISTINCT a.id, s.id
  FROM cat6852_australia.limpieza_usuarios a
  JOIN cat6852_australia.limpieza_usuarios_roles ura ON ura.usuario_id = a.id
  JOIN cat6852_australia.limpieza_roles ra ON ra.id = ura.rol_id AND ra.nombre = 'Aseo'
  JOIN cat6852_australia.limpieza_usuarios s ON s.activo = 1 AND s.id <> a.id
  JOIN cat6852_australia.limpieza_usuarios_roles urs ON urs.usuario_id = s.id
  JOIN cat6852_australia.limpieza_roles rs ON rs.id = urs.rol_id AND rs.nombre = 'Supervisora'
 WHERE a.activo = 1;
```

La base va escrita en cada tabla, también en las FK (§11.34). Sin `CHECK` que impida ser su propio supervisor: MySQL no
deja un `CHECK` sobre columnas con `ON DELETE CASCADE`, así que lo valida `SupervisoresService`. Nombrar roles en el SQL es
solo para estos datos iniciales: el código no mira nombres de rol. `scripts/migrate-add-supervisores-aviso-mantencion.php`
hace lo mismo (y precarga solo si la tabla está vacía). Se probó en los tests sobre una base SQLite como la de antes de la
v7.22.

**Comprobación:**
- el precheck (1) da 1 y el (2) da 2;
- `SELECT permiso_codigo, COUNT(*) FROM cat6852_australia.limpieza_rol_permisos WHERE permiso_codigo IN
  ('tickets.aviso_mantencion', 'usuarios.ser_supervisor') GROUP BY permiso_codigo` da 1 y 2;
- `SELECT COUNT(*) FROM cat6852_australia.limpieza_usuarios_supervisores` da los `pares` del precheck (4);
- después del ZIP, `/api/health` → `checks.esquema.ok: true`.

**El ZIP no se sube sin el SQL.** El verificador vería la tabla y el permiso faltantes (health 503) y la ficha de Usuarios
daría error al cargar los supervisores.

#### ZIP

`build/limpieza-v722-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en
`public_html/`). La fila de la v7.22 del `CHANGELOG.md` se fecha antes de armarlo. Todo va a `limpieza/app_core/`:
- `CHANGELOG.md`;
- `docs/database-schema{,.mariadb}.sql`, porque los lee el verificador;
- `database/seeds/{permisos,roles}.php` (roles: solo para una base nueva);
- `scripts/{migrate-add-supervisores-aviso-mantencion,sync-cloudbeds}.php`;
- en `src/`: `src/Controllers/UsuariosController.php`, `src/Core/Kernel.php` y
  `src/Services/{AvisoMantencionService,SupervisoresService,TicketService}.php`;
- en `views/`: `views/layout.php`, `views/componentes/{banner-mantencion,modal-usuario-detalle}.php`,
  `views/recursos/componentes/modal-ticket-nuevo.js` y `views/recursos/tickets/tickets.js`.

**Vuelta atrás:** `build/limpieza-v722-vuelta-atras.zip`, con los archivos que ya existían en la v7.21 (`2d5d2c7`).
- Los archivos nuevos pueden quedar, porque nada los llama.
- El SQL también puede quedar: la v7.21 no lee la tabla ni el permiso.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00 (va `sync-cloudbeds.php`).

**Smoke:**
1. Badge **v7.22** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. **Como Admin**, en Usuarios:
   - la ficha de alguien de Aseo muestra «Supervisores» con las dos supervisoras;
   - en la ficha de cada persona de mantención, agregar a quien la supervisa.
3. **Barra de mantención:** con «Ver como este usuario» sobre alguien de mantención, arriba de Inicio sale «Tienes N
   trabajos abiertos · M tickets sin responsable» (si tiene algo) y lleva a Tickets. El Admin no la ve.
4. **Avisos:** no se prueba con un ticket inventado, porque uno sin responsable les avisa a las 7 personas de mantención (los
   de la habitación PRUEBA no avisan). Se mira con los tickets reales y con la consulta de abajo; mañana después de las
   08:00 tiene que aparecer el recordatorio (`tickets_pendientes`).

**Consulta de avisos** (los de la v7.22, más nuevos primero):

```sql
SELECT n.created_at, n.tipo, u.nombre AS para, n.titulo, n.cuerpo
  FROM cat6852_australia.limpieza_notificaciones n
  JOIN cat6852_australia.limpieza_usuarios u ON u.id = n.usuario_id
 WHERE n.tipo IN ('ticket_nuevo', 'ticket_supervisado', 'tickets_pendientes')
 ORDER BY n.id DESC
 LIMIT 40;
```

### 11.56 Release "chapa Día / Noche / Día-Noche y hora de la tarde" → v7.23

Origen: reunión del 08/11/2026; plan aprobado el 09/11; solo Admin cambia la hora (Nicolás, 10/11/2026). Detalle en
[nocheros.md](nocheros.md).

**Qué cambia:**
- **Habitaciones:** la chapa de cada pieza (Día, Noche o Día/Noche) reemplaza al botón «N». Al tocarla, ventana con las
  tres opciones; Noche y Día/Noche piden «hasta cuándo», Día quita la marca. Se cambia con `habitaciones.marcar_nochero`
  (antes el botón salía a todo el que veía todas las piezas).
- **Las marcas que ya había quedan Día/Noche**, que es exactamente lo que hacían.
- **Noche no entra al barrido de la tarde** (un aseo, en la tarde; queda sucia por el «sucio» diario de Cloudbeds).
- **La chapa se ve siempre, también la de Día** (Nicolás, 10/11/2026): **Asignaciones** muestra «D», «N» o «D/N» en el
  pool y en las colas (antes, un punto amarillo solo en el pool); **Inspección**, «Día», «Noche» o «Día/Noche» (antes
  solo «Nochero»). Las áreas comunes no llevan.
- **Ajustes → Hora de la tarde** (permiso nuevo `habitaciones.configurar_hora_tarde`, solo Admin): reemplaza el 16:00
  fijo del barrido. Sin tocarla sigue siendo 16:00. El Registro de días pasados, Reportes y el cierre de las 15:50 no
  cambian.
- **Una marca vencida vuelve a Día en la primera pasada del cron del día** (antes, recién a las 16:00).

**Lleva SQL:** una columna y un permiso. Sin `.env`, sin `vendor/` y sin estáticos de `public/`. La línea del cron no
cambia, pero `scripts/sync-cloudbeds.php` sí.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- 1) La columna no existe todavía. Esperado: 0.
SELECT COUNT(*) FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_habitaciones' AND column_name = 'nochero_modo';

-- 2) El permiso no existe. Esperado: 0.
SELECT COUNT(*) FROM cat6852_australia.limpieza_permisos WHERE codigo = 'habitaciones.configurar_hora_tarde';

-- 3) Quién administra la matriz: recibirá el permiso. Esperado: Admin.
SELECT r.nombre
  FROM cat6852_australia.limpieza_rol_permisos rp
  JOIN cat6852_australia.limpieza_roles r ON r.id = rp.rol_id
 WHERE rp.permiso_codigo = 'permisos.asignar_a_rol';

-- 4) Para saber cuántas piezas quedarán Día/Noche (las marcadas hoy). Solo informativo.
SELECT COUNT(*) AS marcadas FROM cat6852_australia.limpieza_habitaciones WHERE es_nochero = 1;
```

#### SQL (phpMyAdmin, ANTES del ZIP)

```sql
ALTER TABLE cat6852_australia.limpieza_habitaciones
  ADD COLUMN nochero_modo VARCHAR(10) NOT NULL DEFAULT 'dia_noche' CHECK (nochero_modo IN ('noche', 'dia_noche'));

INSERT INTO cat6852_australia.limpieza_permisos (codigo, descripcion, categoria, scope) VALUES
  ('habitaciones.configurar_hora_tarde', 'Cambiar la hora de la tarde (Ajustes): desde ahí las piezas Día/Noche vuelven a sucias para su segundo aseo', 'Habitaciones', 'global');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT rp.rol_id, 'habitaciones.configurar_hora_tarde'
  FROM cat6852_australia.limpieza_rol_permisos rp
 WHERE rp.permiso_codigo = 'permisos.asignar_a_rol';
```

La hora no se siembra: sin fila en `limpieza_alertas_config` es 16:00. `scripts/migrate-add-chapa-hora-tarde.php` hace lo
mismo. Se probó en los tests sobre una base SQLite como la de antes de la v7.23 (y que el `CHECK` rechaza un modo
inventado).

**Comprobación:**
- el precheck (1) da 1 y el (2) da 1;
- `SELECT COUNT(*) FROM cat6852_australia.limpieza_rol_permisos WHERE permiso_codigo = 'habitaciones.configurar_hora_tarde'`
  da tantos como el (3);
- `SELECT nochero_modo, COUNT(*) FROM cat6852_australia.limpieza_habitaciones WHERE es_nochero = 1 GROUP BY nochero_modo`
  da solo `dia_noche`, con el número del (4);
- después del ZIP, `/api/health` → `checks.esquema.ok: true`.

**El ZIP no se sube sin el SQL** (health 503 y Habitaciones daría error al marcar).

#### ZIP

`build/limpieza-v723-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en
`public_html/`). La fila de la v7.23 del `CHANGELOG.md` se fecha antes de armarlo. Todo va a `limpieza/app_core/`:
- `CHANGELOG.md`;
- `docs/database-schema{,.mariadb}.sql`, porque los lee el verificador;
- `database/seeds/permisos.php`;
- `scripts/{migrate-add-chapa-hora-tarde,sync-cloudbeds}.php`;
- en `src/`: `src/Controllers/{HabitacionesController,PaginasController}.php`, `src/Core/Kernel.php`,
  `src/Models/Habitacion.php` y `src/Services/{AsignacionService,AuditoriaService,HabitacionService,HoraTardeService}.php`;
- en `views/`: `views/{ajustes,ajustes-hora-tarde,asignaciones,auditoria-bandeja,habitaciones}.php`.

**Vuelta atrás:** `build/limpieza-v723-vuelta-atras.zip`, con los archivos que ya existían en la v7.22.
- **Antes de subirlo**, en phpMyAdmin, apagar las chapas Noche (la v7.22 las trataría como nocheros y las barrería):
  `UPDATE cat6852_australia.limpieza_habitaciones SET es_nochero = 0, nochero_hasta = NULL WHERE es_nochero = 1 AND nochero_modo = 'noche';`
- La columna y el permiso pueden quedar: la v7.22 no los lee. Si se había cambiado la hora, la v7.22 vuelve a las 16:00.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00 (va el barrido de nocheros).

**Smoke:**
1. Badge **v7.23** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. **Habitaciones:** todas las piezas llevan chapa; las marcadas, la ámbar «Día/Noche», y las demás, la celeste «Día».
   Al tocar una marcada, la ventana la trae elegida con su fecha (Cancelar). En la habitación PRUEBA: marcarla «Noche»
   (chapa índigo), después «Día/Noche» y volver a «Día».
3. **Asignaciones:** cada pieza lleva «D», o «D/N» si está marcada, junto al número (pool y colas).
4. **Inspección:** las pendientes dicen «Día» o «Día/Noche».
5. **Como Admin, Ajustes → Hora de la tarde:** muestra 16:00. Dejarla así salvo que se quiera cambiar.
6. **En la tarde:** después de la hora, las Día/Noche aprobadas vuelven a sucia como siempre.

**Desplegada** (Nicolás lo confirmó el 10/11/2026, ~11:20). Smoke: sin confirmar al registrar.

### 11.57 Release "checklist premarcado" → v7.24

Origen: reunión del 08/11/2026; plan aprobado el 09/11 (premarcado solo en piezas con chapa, desde la hora de la tarde,
a nombre de quien limpia). Detalle en [nocheros.md](nocheros.md) §3.1. **Requiere la v7.23 arriba** (chapa y hora de la
tarde).

**Qué cambia:**
- Pieza con chapa **Noche** o **Día/Noche** vigente cuya limpieza **empieza** desde la hora de la tarde: el checklist nace
  con todos los ítems marcados a nombre de quien limpia (créditos normales) y se termina de un toque.
- No se premarca: piezas Día, áreas comunes, limpiezas empezadas antes de la hora, marcas vencidas, la re-limpieza de un
  rechazo ni la de un NO de Recepción. Sin cambio de sábanas, los ítems «Sábanas» no se marcan.
- La ejecución queda `premarcada = 1`: sirve para revisarlas (consulta de abajo) y queda fuera del tiempo promedio de las
  alertas predictivas.
- Riesgo aceptado: una premarcada que nadie inspecciona se aprueba sola a las 23:55.
- **Inicio de la trabajadora, un solo toque** (Nicolás, 10/11/2026): «Comenzar limpieza» empieza la pieza y abre su checklist.
  Antes eran dos: «Acceder» y, en la ficha, «Comenzar limpieza». El aviso «Cloudbeds indica huésped en la pieza», que antes
  se veía en la ficha antes de empezar, ahora sale en la tarjeta de Inicio.

**Lleva SQL:** una columna. Sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- La columna no existe todavía. Esperado: 0.
SELECT COUNT(*) FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_ejecuciones_checklist' AND column_name = 'premarcada';

-- La v7.23 está arriba: la columna de la chapa existe. Esperado: 1.
SELECT COUNT(*) FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_habitaciones' AND column_name = 'nochero_modo';
```

#### SQL (phpMyAdmin, ANTES del ZIP)

```sql
ALTER TABLE cat6852_australia.limpieza_ejecuciones_checklist
  ADD COLUMN premarcada TINYINT NOT NULL DEFAULT 0 CHECK (premarcada IN (0, 1));
```

`scripts/migrate-add-premarcada.php` hace lo mismo. Se probó en los tests (correrla dos veces no falla).

**Comprobación:** el precheck da 1 y, después del ZIP, `/api/health` → `checks.esquema.ok: true`.

**El ZIP no se sube sin el SQL:** health daría 503 y fallarían el cálculo de las alertas predictivas (lee la columna) y
el premarcado de la tarde.

#### ZIP

`build/limpieza-v724-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en
`public_html/`). La fila de la v7.24 del `CHANGELOG.md` se fecha antes de armarlo. Todo va a `limpieza/app_core/`:
- `CHANGELOG.md`;
- `docs/database-schema{,.mariadb}.sql`, porque los lee el verificador;
- `scripts/migrate-add-premarcada.php`;
- `src/Controllers/HomeController.php` y `src/Models/EjecucionChecklist.php`;
- `src/Services/{AlertasPredictivasService,AsignacionService,ChecklistService}.php`;
- `views/home-trabajador.php`.

**Vuelta atrás:** `build/limpieza-v724-vuelta-atras.zip`, con los archivos que ya existían en la v7.23. La columna puede
quedar: la v7.23 no la lee (y las limpiezas que ya se premarcaron quedan como están).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.24** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. **Antes de la hora de la tarde**, nada cambia: una pieza Noche o Día/Noche se limpia como siempre (checklist vacío).
3. **Después de la hora**, en la habitación PRUEBA (Admin): chapa «Noche», asignártela, empezarla: el checklist llega todo
   marcado y «Habitación terminada» se puede tocar al tiro. Después inspeccionarla o dejarla para el cierre.
4. **Inicio de una trabajadora real** («Ver como este usuario» es solo lectura): con una pieza pendiente, el botón dice «Comenzar limpieza»
   y un toque abre el checklist con la pieza «En progreso».
5. Con la consulta de abajo, mañana: las premarcadas del día y quién las inspeccionó.

**Consulta de premarcadas** (para revisarlas):

```sql
SELECT ec.id, ho.nombre AS hotel, h.numero, u.nombre AS limpio, ec.timestamp_inicio, ec.timestamp_fin,
       ec.estado, a.veredicto, au.nombre AS inspecciono
  FROM cat6852_australia.limpieza_ejecuciones_checklist ec
  JOIN cat6852_australia.limpieza_habitaciones h ON h.id = ec.habitacion_id
  JOIN cat6852_australia.limpieza_hoteles ho ON ho.id = h.hotel_id
  JOIN cat6852_australia.limpieza_usuarios u ON u.id = ec.usuario_id
  LEFT JOIN cat6852_australia.limpieza_auditorias a ON a.ejecucion_id = ec.id
  LEFT JOIN cat6852_australia.limpieza_usuarios au ON au.id = a.auditor_id
 WHERE ec.premarcada = 1
 ORDER BY ec.id DESC
 LIMIT 50;
```

**Desplegada el 10/11/2026** (Nicolás: SQL y después ZIP). `/api/health` 200 con `esquema.ok: true` (11:20:42). Smoke: el
premarcado se ve recién desde la hora de la tarde; sin confirmar al registrar.

### 11.58 Release "pestañas Día | Noche en Asignaciones" → v7.25

Origen: reunión del 08/11/2026; plan aprobado el 09/11; detalles con Nicolás el 10/11 (pool y colas por pestaña, las Día/Noche
barridas en el pool de Noche, día futuro con solo las Noche). Detalle en [asignacion.md](asignacion.md) §3.4. **Requiere la
v7.23 arriba** (chapa y hora de la tarde).

**Qué cambia:**
- Asignaciones con pestañas **Día | Noche** (Tablero y Clásico). Cada una trae sus piezas sin asignar según la chapa y, de cada
  persona, solo sus tarjetas de esa ventana. Lo que se asigna en Noche queda como tarjeta de noche (`franja = 'noche'`).
- Hoy, **antes de la hora de la tarde**, Noche dice «Disponibles desde las HH:MM» y las piezas Noche no se asignan (409
  `NOCHE_ANTES_DE_HORA`, también por API). Las que ya están en una cola se quedan.
- Desde la hora, las **Día/Noche barridas** salen en Noche («Día/Noche de la mañana», con quién las tiene): al asignarlas pasan
  de la cola de la mañana a la de noche. La limpieza de la mañana sigue en el Registro y en Reportes.
- **«Auto»** solo en Día; nunca reparte piezas Noche. Una tarjeta de noche no se retira en la mañana.
- Para un día futuro, Noche trae solo las piezas Noche (las Día/Noche, en la v7.26).

**Sin SQL.** Sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

#### ZIP

`build/limpieza-v725-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en
`public_html/`). La fila de la v7.25 del `CHANGELOG.md` se fecha antes de armarlo. Todo va a `limpieza/app_core/`:
- `CHANGELOG.md`;
- `src/Models/Asignacion.php`, `src/Services/AsignacionService.php` y `src/Support/Tours.php`;
- `views/asignaciones.php` y `views/componentes/noche-en-espera.php` (nuevo).

**Vuelta atrás:** `build/limpieza-v725-vuelta-atras.zip`, con los archivos que ya existían en la v7.24. El componente nuevo puede
quedar (nadie lo incluye). Las tarjetas de noche que se hayan creado quedan como están: la v7.24 las muestra como cualquier otra.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.25** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. **Asignaciones, pestaña Día:** el pool no trae piezas «N»; «Auto» está solo acá.
3. **Antes de la hora, pestaña Noche:** «Disponibles desde las 16:00» y cuántas piezas Noche esperan.
4. **Después de la hora, pestaña Noche:** las «N» y las «D/N»; si hay Día/Noche barridas, salen en «Día/Noche de la mañana».
   Asignar una a alguien de la tarde: sale de la cola de la mañana y aparece en la pestaña Noche de esa persona.
5. Al día siguiente, en el Registro de ese día: quien la limpió en la mañana sigue con su limpieza.

**Consulta de tarjetas de noche** (para revisarlas):

```sql
SELECT a.id, a.fecha, ho.nombre AS hotel, h.numero, h.nochero_modo, u.nombre AS asignada_a, a.activa, h.estado
  FROM cat6852_australia.limpieza_asignaciones a
  JOIN cat6852_australia.limpieza_habitaciones h ON h.id = a.habitacion_id
  JOIN cat6852_australia.limpieza_hoteles ho ON ho.id = h.hotel_id
  JOIN cat6852_australia.limpieza_usuarios u ON u.id = a.usuario_id
 WHERE a.franja = 'noche'
 ORDER BY a.id DESC
 LIMIT 50;
```

**Desplegada el 10/11/2026** (Nicolás, ZIP sin SQL). `/api/health` 200 con `esquema.ok: true` (11:55:34). Smoke: sin
confirmar al registrar.

### 11.59 Release "dos tarjetas por pieza Día/Noche" → v7.26

Origen: reunión del 08/11/2026; plan aprobado el 09/11; decisiones de Nicolás del 10/11 (la de noche se asigna desde la mañana;
si nadie limpió en la mañana la toma la noche; una persona puede tener las dos; se sube apagado). Detalle en
[asignacion.md](asignacion.md) §3.5. **Requiere la v7.25 arriba.**

**Qué cambia:** con el interruptor **apagado** (como sube), nada para el usuario salvo dos detalles: el aviso de una asignación
de noche dice «(limpieza de noche, desde las HH:MM)», y la lista de Habitaciones de la trabajadora identifica cada tarjeta.
Con `TARJETA_NOCHE_DOBLE=true`:
- Una pieza **Día/Noche** puede tener a la vez una tarjeta de día y una de noche (una persona en cada ventana, o la misma).
- La de noche se puede asignar desde la mañana: queda «Desde las 16:00» y espera también a que termine la limpieza de la
  mañana (en curso, por inspeccionar o rechazada). Al empezarla, si el cron todavía no barrió la pieza, se barre en ese momento.
- Si nadie limpió en la mañana, la limpia la de noche; la tarjeta de día queda «No limpiada» (cuenta como asignada sin hacer).
- En Noche salen las Día/Noche sin tarjeta de noche, también al planificar un día futuro.

**Sin SQL.** Sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- Tarjetas de noche de hoy en adelante (con el interruptor apagado deberían ser solo de piezas Noche o Día/Noche barridas).
SELECT a.fecha, h.numero, h.nochero_modo, u.nombre AS asignada_a, a.activa
  FROM cat6852_australia.limpieza_asignaciones a
  JOIN cat6852_australia.limpieza_habitaciones h ON h.id = a.habitacion_id
  JOIN cat6852_australia.limpieza_usuarios u ON u.id = a.usuario_id
 WHERE a.franja = 'noche' AND a.fecha >= CURDATE() AND a.activa = 1
 ORDER BY a.fecha, h.numero;

-- Piezas con más de una tarjeta activa el mismo día. Esperado: 0 filas (antes de prender el interruptor).
SELECT habitacion_id, fecha, COUNT(*) AS tarjetas
  FROM cat6852_australia.limpieza_asignaciones
 WHERE activa = 1 AND fecha >= CURDATE()
 GROUP BY habitacion_id, fecha
HAVING COUNT(*) > 1;
```

#### ZIP

`build/limpieza-v726-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en
`public_html/`). La fila de la v7.26 del `CHANGELOG.md` se fecha antes de armarlo. Todo va a `limpieza/app_core/`:
- `CHANGELOG.md`;
- `src/Controllers/{AsignacionesController,HomeController}.php`;
- `src/Services/{AlertasPredictivasService,AsignacionService,ChecklistService,HabitacionService,HomeService}.php`;
- `views/{asignaciones,habitaciones,home-trabajador}.php` y `views/componentes/noche-en-espera.php`.

**Vuelta atrás:** primero el interruptor (abajo). Para volver además el código: `build/limpieza-v726-vuelta-atras.zip` (los
mismos archivos de la v7.25) y, **antes**, apagar las tarjetas de noche de hoy de piezas Día/Noche que todavía no se empezaron
(con dos tarjetas activas, la v7.25 tomaría solo una):

```sql
UPDATE cat6852_australia.limpieza_asignaciones a
  JOIN cat6852_australia.limpieza_habitaciones h ON h.id = a.habitacion_id
   SET a.activa = 0
 WHERE a.fecha = CURDATE() AND a.activa = 1 AND a.franja = 'noche' AND h.nochero_modo = 'dia_noche' AND h.es_nochero = 1
   AND NOT EXISTS (SELECT 1 FROM cat6852_australia.limpieza_ejecuciones_checklist ec WHERE ec.asignacion_id = a.id)
   AND a.habitacion_id IN (SELECT d.habitacion_id FROM (
         SELECT habitacion_id FROM cat6852_australia.limpieza_asignaciones
          WHERE fecha = CURDATE() AND activa = 1 GROUP BY habitacion_id HAVING COUNT(*) > 1) d);
```

(La tabla derivada `d` evita el error #1093 de MariaDB al leer la misma tabla que se actualiza.)

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke (interruptor apagado):**
1. Badge **v7.26** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. Asignaciones funciona como en la v7.25 (pestañas Día | Noche; en Noche, «Día/Noche de la mañana» desde la hora).

#### Prender el interruptor (cuando Nicolás quiera probarlo)

En `app_core/.env` agregar `TARJETA_NOCHE_DOBLE=true` (tarda 1–2 minutos en tomarse). Para apagarlo, `false` o borrar la línea.

**Prueba con la habitación PRUEBA (Admin):**
1. Chapa «Día/Noche» con «hasta» mañana o después.
2. En la mañana: asignártela en la pestaña Día y también en Noche (a ti mismo sirve). En tu cola: la de día «Pendiente» y la de
   noche «Desde las 16:00». La de noche no se puede empezar.
3. Limpiar la de día e inspeccionarla. Después de la hora: la de día queda «Aprobada» y la de noche «Pendiente»; empezarla (la
   pieza queda barrida) y terminarla.
4. Al día siguiente, en el Registro de ese día: dos limpiezas de la PRUEBA, una «Mañana» y una «Noche».

### 11.60 Release "áreas comunes beta" → v7.27

Origen: propuesta de Nicolás, decisiones del 11/11/2026. Detalle en [areas-comunes.md](areas-comunes.md) §9. **Un solo delta**
con catálogo, «Pasar a beta», extras y Reportes → Áreas. Eliminar las áreas alfa va en una entrega aparte, cuando no quede ninguna.

**Qué cambia:** nada para las áreas existentes ni para las habitaciones hasta que alguien pase un área a beta. Supervisora y Admin ven
«Crear beta» y «Pasar a beta»; el Admin ve la pestaña **Tareas** en Ajustes → Checklists y listas; Reportes suma la pestaña **Áreas**.

**Antes de pasar la primera área:** el catálogo parte vacío, y todo valor por m² mueve créditos que van camino a definir pagos. Conviene
probar los valores con dos o tres áreas reales y avisarle a RRHH que los créditos de áreas cambian de escala a medida que cada una pasa.

**Lleva SQL.** Sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- 1) Las tablas y la columna no existen. Esperado: 0 y 0.
SELECT COUNT(*) FROM information_schema.tables
 WHERE table_schema = 'cat6852_australia'
   AND table_name IN ('limpieza_tareas_catalogo', 'limpieza_espacio_tareas', 'limpieza_extras_areas_comunes');
SELECT COUNT(*) FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia' AND table_name = 'limpieza_habitaciones' AND column_name = 'area_beta';

-- 2) Los permisos no existen. Esperado: 0.
SELECT COUNT(*) FROM cat6852_australia.limpieza_permisos
 WHERE codigo IN ('espacios.agregar_extra', 'espacios.editar_m2', 'tareas.crear', 'tareas.editar', 'tareas.ver');

-- 3) Los roles que los reciben existen. Esperado: dos filas.
SELECT id, nombre FROM cat6852_australia.limpieza_roles WHERE nombre IN ('Admin', 'Supervisora') ORDER BY nombre;

-- 4) Cuántas áreas hay para pasar a beta (informativo).
SELECT COUNT(*) AS areas FROM cat6852_australia.limpieza_habitaciones WHERE es_espacio_comun = 1 AND activa = 1;
```

#### SQL (phpMyAdmin, ANTES del ZIP)

```sql
ALTER TABLE cat6852_australia.limpieza_habitaciones
  ADD COLUMN area_beta TINYINT NOT NULL DEFAULT 0 CHECK (area_beta IN (0, 1));

CREATE TABLE cat6852_australia.limpieza_tareas_catalogo (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    nombre              VARCHAR(60) NOT NULL,
    nombre_busqueda     VARCHAR(60) NOT NULL UNIQUE,
    creditos_m2         DECIMAL(7,3) NOT NULL CHECK (creditos_m2 > 0),
    activa              TINYINT NOT NULL DEFAULT 1 CHECK (activa IN (0, 1)),
    creado_por          INT NULL,
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (creado_por) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cat6852_australia.limpieza_espacio_tareas (
    habitacion_id       INT NOT NULL,
    tarea_id            INT NOT NULL,
    m2                  DECIMAL(8,1) NOT NULL CHECK (m2 > 0),
    tipo                VARCHAR(5) NOT NULL DEFAULT 'base' CHECK (tipo IN ('base', 'extra')),
    orden               INT NOT NULL DEFAULT 0,
    created_at          VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    PRIMARY KEY (habitacion_id, tarea_id),
    KEY idx_espacio_tareas_tarea (tarea_id),
    FOREIGN KEY (habitacion_id) REFERENCES cat6852_australia.limpieza_habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (tarea_id) REFERENCES cat6852_australia.limpieza_tareas_catalogo(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cat6852_australia.limpieza_extras_areas_comunes (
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
    FOREIGN KEY (habitacion_id) REFERENCES cat6852_australia.limpieza_habitaciones(id) ON DELETE CASCADE,
    FOREIGN KEY (ejecucion_id) REFERENCES cat6852_australia.limpieza_ejecuciones_checklist(id) ON DELETE SET NULL,
    FOREIGN KEY (tarea_id) REFERENCES cat6852_australia.limpieza_tareas_catalogo(id) ON DELETE RESTRICT,
    FOREIGN KEY (marcado_por) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE SET NULL,
    FOREIGN KEY (agregado_por) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO cat6852_australia.limpieza_permisos (codigo, descripcion, categoria, scope) VALUES
  ('espacios.agregar_extra', 'Agregar extras a la limpieza de un área común beta', 'Espacios', 'global'),
  ('espacios.editar_m2', 'Cambiar los m² o quitar las tareas ya guardadas de un área común beta', 'Espacios', 'global'),
  ('tareas.crear', 'Crear tareas nuevas en el catálogo de áreas comunes', 'Espacios', 'global'),
  ('tareas.ver', 'Ver el catálogo de tareas en Ajustes, sin poder cambiarlo', 'Espacios', 'global'),
  ('tareas.editar', 'Editar una tarea ya creada del catálogo: nombre y valor por m²', 'Espacios', 'global');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'espacios.agregar_extra' FROM cat6852_australia.limpieza_roles WHERE nombre IN ('Admin', 'Supervisora');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'tareas.crear' FROM cat6852_australia.limpieza_roles WHERE nombre IN ('Admin', 'Supervisora');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'tareas.ver' FROM cat6852_australia.limpieza_roles WHERE nombre IN ('Admin', 'Supervisora');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'tareas.editar' FROM cat6852_australia.limpieza_roles WHERE nombre = 'Admin';

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'espacios.editar_m2' FROM cat6852_australia.limpieza_roles WHERE nombre = 'Admin';
```

La base va escrita en cada tabla, también en las FK (§11.34). Nombrar roles en el SQL es solo para estos datos iniciales: el código no
mira nombres de rol. `scripts/migrate-add-areas-beta.php` hace lo mismo; se probó en los tests sobre una base SQLite como la de antes de la
v7.27, no contra MariaDB.

**Comprobación:**
- el precheck (1) da 3 y 1, y el (2) da 5;
- `SELECT permiso_codigo, COUNT(*) FROM cat6852_australia.limpieza_rol_permisos WHERE permiso_codigo IN ('espacios.agregar_extra',
  'espacios.editar_m2', 'tareas.crear', 'tareas.editar', 'tareas.ver') GROUP BY permiso_codigo` da 2 en `agregar_extra`, `crear` y `ver`, y 1 en
  `editar_m2` y `tareas.editar`;
- después del ZIP, `/api/health` → `checks.esquema.ok: true`.

**El ZIP no se sube sin el SQL.** El verificador vería lo que falta (health 503), y Áreas comunes y Reportes darían error. El
checklist de las habitaciones no depende de estas tablas.

#### ZIP

`build/limpieza-v727-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en `public_html/`). La
fila de la v7.27 del `CHANGELOG.md` se fecha antes de armarlo. Todo va a `limpieza/app_core/`:
- `CHANGELOG.md`;
- `docs/database-schema{,.mariadb}.sql`, porque los lee el verificador;
- `database/seeds/{permisos,roles}.php` (roles: solo para una base nueva);
- `scripts/migrate-add-areas-beta.php`;
- `src/Controllers/{EspaciosController,PaginasController,ReportesController,TareasController}.php`, `src/Core/Kernel.php`, `src/Support/Tours.php`;
- `src/Services/{AuditoriaService,ChecklistService,EspacioService,ExtrasAreasService,ReportesService,TareasCatalogoService}.php`;
- `views/{ajustes,ajustes-checklists,auditoria-detalle,espacios,habitacion-detalle,reportes}.php`, `views/componentes/{buscador-tareas,extras-area-editor}.php`.

**Vuelta atrás:** `build/limpieza-v727-vuelta-atras.zip`, con los archivos que ya existían en la v7.26 (`8fbcd5d`). Los archivos nuevos y
el SQL pueden quedar, porque nada los llama. Las áreas ya pasadas a beta siguen limpiándose con su checklist; sus extras dejan de verse.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.27** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. **Como Supervisora**, en Áreas comunes: ve «Crear beta» y «Pasar a beta», y en Ajustes → Checklists y listas ve la pestaña Tareas sin campos para editar. Las áreas siguen con sus créditos. Al
   editar un área beta, las tareas ya guardadas salen sin campo de m² y sin botón para quitarlas.
3. **Como Admin:** Ajustes → Checklists y listas muestra la pestaña Tareas (vacía) y Reportes → Áreas carga.
4. **Una habitación cualquiera:** su checklist se ve y se tiquea igual que antes.
5. **Primera área real, de poco uso:** pasarla a beta revisando «Antes · Ahora», pedir su limpieza con un extra, limpiarla e inspeccionarla.
   El extra sale con borde ámbar y etiqueta, y Reportes → Áreas muestra sus créditos.

**Desplegada el 11/11/2026** (Nicolás: SQL de arriba y después el ZIP `build/limpieza-v727-delta.zip`, desde `1c7a216`).
Smoke OK (Nicolás). Lo siguiente es de terreno: probar los valores con dos o tres áreas reales antes de pasar el resto y avisarle
a RRHH que los créditos de áreas cambian de escala a medida que cada una pasa a beta.

### 11.61 Release "mejoras del 16/11" → v7.28

Origen: lista de 7 mejoras que trajo Nicolás el 16/11/2026, plan aprobado el 17/11 y revisado en dev bloque por bloque. **Un solo
delta** con los 5 bloques: A (tipo de pieza para Aseo, «Atan INN», «Pre-entrega»), B («Pieza desocupada»), C (toallas), D (Reportes RRHH
y Operaciones) y E (sábanas por pieza y cambio manual, barra del celular con «Más»).

**Qué cambia para cada uno:**
- **Recepción:** en el menú ⋮ de la tarjeta tiene «Pieza desocupada», «Toallas adicionales» y «Sábanas», y ya no ve «Marcar limpia», «Marcar
  sucia» ni «Cliente no desea aseo», que igual le respondían 403. Al aprobar la pre-entrega con SÍ tiene que anotar cuántas toallas dejó.
- **Supervisora:** «Sábanas» en el menú ⋮, campo opcional «Toallas recuperadas» al inspeccionar, pestaña «Sábanas» en Ajustes → Checklists y
  listas, Reportes en el menú lateral (RRHH y Operaciones) y, en el celular, el botón «Más».
- **Aseo:** ve el círculo rosado del tipo de pieza, el número en rojo si la pieza está desocupada y, si le suman un cambio de sábanas
  mientras limpia, un aviso y el ítem nuevo en su checklist.
- **Todos:** el hotel INN se llama «Atan INN» en la app (Novedades no cambia).

**Lleva SQL** (2 tablas nuevas, columnas en 3 tablas, 6 permisos). Sin `.env`, sin `vendor/`, **sin estáticos de `public/`** y sin cambios
en los cron.

#### Precheck (phpMyAdmin, solo lee)

```sql
-- 1) Nada de lo nuevo existe. Esperado: 0, 0 y 0.
SELECT COUNT(*) FROM information_schema.tables
 WHERE table_schema = 'cat6852_australia'
   AND table_name IN ('limpieza_toallas_adicionales', 'limpieza_sabanas_opciones');
SELECT COUNT(*) FROM information_schema.columns
 WHERE table_schema = 'cat6852_australia'
   AND ((table_name = 'limpieza_habitaciones' AND column_name IN ('desocupada_at', 'desocupada_por', 'sabanas_opcion_id',
         'sabanas_opcion_hasta', 'sabanas_manual_pendiente', 'sabanas_manual_el'))
     OR (table_name = 'limpieza_revisiones_entrega' AND column_name = 'toallas')
     OR (table_name = 'limpieza_auditorias' AND column_name = 'toallas_recuperadas'));
SELECT COUNT(*) FROM cat6852_australia.limpieza_permisos
 WHERE codigo IN ('habitaciones.marcar_desocupada', 'habitaciones.ver_desocupada', 'habitaciones.gestionar_sabanas',
                  'sabanas.editar_opciones', 'toallas.registrar_adicionales', 'toallas.registrar_recuperadas');

-- 2) Los roles que reciben permisos existen. Esperado: cinco filas (Admin, Apoyo, Aseo, Recepción, Supervisora).
SELECT id, nombre FROM cat6852_australia.limpieza_roles
 WHERE nombre IN ('Admin', 'Supervisora', 'Recepción', 'Aseo', 'Apoyo') ORDER BY nombre;

-- 3) Nombre actual del hotel INN (informativo; se espera «Atankalama INN»).
SELECT codigo, nombre FROM cat6852_australia.limpieza_hoteles WHERE codigo = 'inn';
```

#### SQL (phpMyAdmin, ANTES del ZIP)

```sql
-- A) Hotel INN → «Atan INN».
UPDATE cat6852_australia.limpieza_hoteles SET nombre = 'Atan INN' WHERE codigo = 'inn';

-- B) «Pieza desocupada» + E) sábanas por pieza: columnas de habitaciones (sin FK ni índice).
ALTER TABLE cat6852_australia.limpieza_habitaciones
  ADD COLUMN desocupada_at VARCHAR(30) NULL,
  ADD COLUMN desocupada_por INT NULL,
  ADD COLUMN sabanas_opcion_id INT NULL,
  ADD COLUMN sabanas_opcion_hasta VARCHAR(10) NULL,
  ADD COLUMN sabanas_manual_pendiente TINYINT NOT NULL DEFAULT 0 CHECK (sabanas_manual_pendiente IN (0, 1)),
  ADD COLUMN sabanas_manual_el VARCHAR(10) NULL;

-- C) Toallas.
ALTER TABLE cat6852_australia.limpieza_revisiones_entrega ADD COLUMN toallas INT NULL;
ALTER TABLE cat6852_australia.limpieza_auditorias ADD COLUMN toallas_recuperadas INT NULL;

CREATE TABLE cat6852_australia.limpieza_toallas_adicionales (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    habitacion_id    INT NOT NULL,
    cantidad         INT NOT NULL CHECK (cantidad BETWEEN 1 AND 50),
    usuario_id       INT NULL,
    idempotency_key  VARCHAR(64) NULL,
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    UNIQUE KEY idx_toallas_adicionales_idem (idempotency_key),
    KEY idx_toallas_adicionales_created (created_at),
    KEY idx_toallas_adicionales_hab (habitacion_id, created_at),
    FOREIGN KEY (habitacion_id) REFERENCES cat6852_australia.limpieza_habitaciones(id) ON DELETE RESTRICT,
    FOREIGN KEY (usuario_id) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- E) Catálogo «Cada N días», sembrado con 5 y 7.
CREATE TABLE cat6852_australia.limpieza_sabanas_opciones (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    cada_n_dias      INT NOT NULL UNIQUE CHECK (cada_n_dias BETWEEN 1 AND 30),
    activo           TINYINT NOT NULL DEFAULT 1 CHECK (activo IN (0, 1)),
    creado_por       INT NULL,
    created_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    updated_at       VARCHAR(30) NOT NULL DEFAULT (CONCAT(REPLACE(UTC_TIMESTAMP(3), ' ', 'T'), 'Z')),
    FOREIGN KEY (creado_por) REFERENCES cat6852_australia.limpieza_usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO cat6852_australia.limpieza_sabanas_opciones (cada_n_dias) VALUES (5), (7);

-- Permisos (descripciones tal cual database/seeds/permisos.php).
INSERT INTO cat6852_australia.limpieza_permisos (codigo, descripcion, categoria, scope) VALUES
  ('habitaciones.marcar_desocupada', 'Marcar/quitar «Pieza desocupada» (el huésped ya dejó la pieza; el número de la tarjeta se pone rojo)', 'Habitaciones', 'global'),
  ('habitaciones.ver_desocupada', 'Ver «Pieza desocupada»: el número de la pieza en rojo en las tarjetas que ya ve (Habitaciones e Inicio)', 'Habitaciones', 'global'),
  ('habitaciones.gestionar_sabanas', 'Elegir cada cuánto se cambian las sábanas de una pieza y agregar/quitar un cambio manual (menú ⋮ de la tarjeta → «Sábanas»)', 'Habitaciones', 'global'),
  ('sabanas.editar_opciones', 'Agregar y activar/desactivar las opciones «Cada N días» de sábanas por pieza (Ajustes → Checklists y listas → Sábanas)', 'Habitaciones', 'global'),
  ('toallas.registrar_adicionales', 'Registrar toallas adicionales entregadas para una pieza (menú ⋮ de la tarjeta)', 'Toallas', 'global'),
  ('toallas.registrar_recuperadas', 'Anotar las toallas recuperadas de la pieza al inspeccionarla', 'Toallas', 'global');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'habitaciones.marcar_desocupada' FROM cat6852_australia.limpieza_roles WHERE nombre IN ('Admin', 'Recepción');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'habitaciones.ver_desocupada' FROM cat6852_australia.limpieza_roles
 WHERE nombre IN ('Admin', 'Supervisora', 'Recepción', 'Aseo', 'Apoyo');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'habitaciones.gestionar_sabanas' FROM cat6852_australia.limpieza_roles WHERE nombre IN ('Admin', 'Supervisora', 'Recepción');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'sabanas.editar_opciones' FROM cat6852_australia.limpieza_roles WHERE nombre IN ('Admin', 'Supervisora');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'toallas.registrar_adicionales' FROM cat6852_australia.limpieza_roles WHERE nombre IN ('Admin', 'Recepción');

INSERT INTO cat6852_australia.limpieza_rol_permisos (rol_id, permiso_codigo)
SELECT id, 'toallas.registrar_recuperadas' FROM cat6852_australia.limpieza_roles WHERE nombre IN ('Admin', 'Supervisora');
```

La base va escrita en cada tabla, también en las FK (§11.34). Nombrar roles en el SQL es solo para estos datos iniciales: el código no
mira nombres de rol. Los scripts `scripts/migrate-renombrar-hotel-inn.php`, `migrate-add-pieza-desocupada.php`, `migrate-add-toallas.php`
y `migrate-add-sabanas-por-pieza.php` hacen lo mismo y son idempotentes; se probaron en los tests sobre una base SQLite como la de antes de
la v7.28, no contra MariaDB.

**Comprobación:**
- los tres conteos del precheck (1) dan 2, 8 y 6, y el (3) dice «Atan INN»;
- `SELECT permiso_codigo, COUNT(*) FROM cat6852_australia.limpieza_rol_permisos WHERE permiso_codigo IN ('habitaciones.marcar_desocupada',
  'habitaciones.ver_desocupada', 'habitaciones.gestionar_sabanas', 'sabanas.editar_opciones', 'toallas.registrar_adicionales',
  'toallas.registrar_recuperadas') GROUP BY permiso_codigo` da `gestionar_sabanas` 3, `marcar_desocupada` 2, `ver_desocupada` 5,
  `sabanas.editar_opciones` 2, `toallas.registrar_adicionales` 2 y `toallas.registrar_recuperadas` 2;
- `SELECT cada_n_dias FROM cat6852_australia.limpieza_sabanas_opciones` da 5 y 7;
- después del ZIP, `/api/health` → `checks.esquema.ok: true`.

**El ZIP no se sube sin el SQL.** Sin las columnas nuevas, Habitaciones, Inicio, Asignaciones, la inspección y la pre-entrega darían
error (las consultas ya las piden) y el verificador dejaría el health en 503.

#### ZIP

`build/limpieza-v728-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en `public_html/`). La
fila de la v7.28 del `CHANGELOG.md` va fechada el día del deploy (si no se sube el 17/11, se corrige la fecha y se rearma). Todo va a
`limpieza/app_core/`; la lista sale de `git diff --name-only --diff-filter=AM c40ce3a <commit del ZIP> -- CHANGELOG.md database
docs/database-schema.sql docs/database-schema.mariadb.sql scripts src views`:
- `CHANGELOG.md`;
- `docs/database-schema{,.mariadb}.sql`, porque los lee el verificador;
- `database/seeds/{catalogos,permisos,roles,sabanas_opciones}.php` (para una base nueva) y `scripts/seed.php`;
- `scripts/migrate-{renombrar-hotel-inn,add-pieza-desocupada,add-toallas,add-sabanas-por-pieza}.php`;
- `src/`: los Controllers, `Core/Kernel.php`, `Models/Auditoria.php`, los Services y `Support/Tours.php` que cambiaron, más los nuevos
  `SabanasController`, `SabanasException`, `SabanasOpcionesService`, `SabanasPiezaService`, `ToallasException` y `ToallasService`;
- `views/` que cambiaron, más el nuevo `views/reportes-operaciones.php` (incluye `views/recursos/…/*.js`, que se sirven desde `app_core`).

**Vuelta atrás:** `build/limpieza-v728-vuelta-atras.zip`, con los archivos modificados tal como estaban en la v7.27 (`c40ce3a`). Los
archivos nuevos, las columnas, las tablas y los permisos pueden quedar: nada de la v7.27 los llama. El nombre del hotel se devuelve con
`UPDATE cat6852_australia.limpieza_hoteles SET nombre = 'Atankalama INN' WHERE codigo = 'inn';` si hace falta.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.28** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. **Como Recepción**, en Habitaciones (solo mirar, sin tocar piezas reales): el filtro y las tarjetas dicen «Atan INN»; el botón de la
   tarjeta dice «Pre-entrega»; el menú ⋮ trae «Pieza desocupada», «Toallas adicionales» y «Sábanas», sin «Marcar limpia/sucia».
3. **Como Supervisora:** Reportes en el menú lateral abre RRHH y Operaciones, y Operaciones → Toallas carga. En Ajustes → Checklists y
   listas ve la pestaña Sábanas con 5 y 7 días. En el celular, la barra dice Piezas / Inspec. / Asignar y «Más» abre Reportes y Ajustes.
4. **Como Admin, en la habitación de prueba «PRUEBA»** (solo la ve quien tiene `habitaciones.ver_prueba`; Recepción no): menú ⋮ → «Pieza
   desocupada» (número rojo) y quitarla; menú ⋮ → Sábanas → «Agregar cambio de sábanas» (la tarjeta muestra «Sábanas hoy») y después
   «Quitar cambio»; una pre-entrega SÍ pide las toallas; al inspeccionarla sale el campo «Toallas recuperadas». La PRUEBA no cuenta en
   Reportes ni avisa a Cloudbeds.
5. **Como Aseo** (o en el Inicio de una trabajadora): la «Habitación actual» muestra el círculo rosado del tipo de pieza.
6. **Cloudbeds, primera hora:** las pasadas automáticas del sync siguen saliendo sin errores (historial de sincronizaciones) y no aparece la
   alerta P0 de sync. La v7.28 no cambia lo que se le escribe a Cloudbeds (lo prueba `CloudbedsSinCambiosV728Test`), pero es la primera vez
   que estas consultas corren contra MariaDB.

**Desplegada el 17/11/2026** (Nicolás: SQL de arriba y después el ZIP `build/limpieza-v728-delta.zip`, desde `0ef04ed`).
Smoke OK (Nicolás). Lo siguiente es de terreno: confirmar el paso 6 (el sync con Cloudbeds sin errores en las primeras horas) y que
Recepción empiece a anotar las toallas en la pre-entrega, para que el reporte de Operaciones tenga datos.

### 11.62 Release "arreglos de la revisión de la v7.28" → v7.28.1

Origen: revisión independiente de la v7.28 (`/review`, 18/11/2026, con verificación de cada hallazgo). Nicolás eligió arreglar
M1, B2 y B3. B1 queda fuera: el detalle de una pieza y su historial muestran la marca «Pieza desocupada» aunque el rol no tenga
`habitaciones.ver_desocupada`; hoy no afecta a nadie porque todos los roles lo tienen.

**Qué cambia:**
- **M1** (`views/habitacion-detalle.php`): si «Habitación terminada» quedó esperando señal y mientras tanto Recepción o la
  Supervisora sumaron un cambio de sábanas, al volver la señal el servidor rechaza el «terminar» (falta el ítem). Antes ese rechazo
  se tomaba como falla de red y la pantalla quedaba en «Confirmando...» hasta recargar tres veces. Ahora el «terminar» sale de la
  cola, aparecen el ítem de sábanas y el aviso ámbar, y se muestra el motivo. Los demás rechazos siguen igual. Las marcas que
  esperaban en la cola se mandan antes que el «terminar», y este solo sale si ya no queda ninguna (si una marca falla al volver la
  señal, el «terminar» espera la vuelta siguiente: así el «faltan ítems» de esa marca no se confunde con el de las sábanas).
- **B2** (`views/habitaciones.php`): «Toallas adicionales» guarda por pieza, durante 10 minutos, la clave de un envío sin respuesta.
  Si la recepcionista cierra el menú y vuelve a registrar la misma cantidad, va con la misma clave y el servidor no la duplica
  (mismo criterio que la pre-entrega). Una cantidad distinta es un registro nuevo. Si el servidor reconoce el reintento, el aviso lo
  dice («esas 3 toallas ya estaban registradas (no se duplicó). Si entregaste otras, vuelve a registrarlas.»).
- **B3** (`src/Services/ChecklistService.php`): el segundo chequeo de sábanas dentro de la transacción de `completar()` pasa a un
  método propio, `exigirSabanasSumadas()`, sin cambiar lo que hace, y tiene su test
  (`SabanasPorPiezaV728Test::testElCambioSumadoJustoAntesDeCerrarSeExigeDentroDeLaTransaccion`).

Probado en el banco con Playwright simulando el corte de señal (M1) y la respuesta perdida (B2), y con el código de la v7.28 como
control: ahí M1 queda en «Confirmando...» y B2 guarda dos filas.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

**ZIP:** `build/limpieza-v7281-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/` (se extrae en
`public_html/`). 4 archivos: `CHANGELOG.md`, `src/Services/ChecklistService.php`, `views/habitacion-detalle.php` y
`views/habitaciones.php`. La fila de la v7.28.1 del `CHANGELOG.md` va fechada el día del deploy (si no se sube el 18/11, se corrige
la fecha y se rearma).
**Vuelta atrás:** `build/limpieza-v7281-vuelta-atras.zip`, con los mismos archivos en la v7.28 (`c981b13`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.28.1** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. Habitaciones carga y el menú ⋮ de una tarjeta abre (como Recepción, «Toallas adicionales» abre su formulario; no hace falta
   registrar).
3. La ficha de una pieza en limpieza abre con su checklist (como Aseo o con la habitación PRUEBA).

**Desplegada el 18/11/2026** (Nicolás: ZIP `build/limpieza-v7281-delta.zip`, sin SQL, desde `9ddc0ff`). Smoke OK (Nicolás).

### 11.63 Release "clasificación de tickets por hotel y reportes de tickets" → v7.29

Origen: la especificación de reportes de tickets de gerencia (23/11/2026), con las decisiones de Nicolás del 23 y 24/11. Se
construyó en 6 bloques, cada uno con su demo y su OK: A (`f255c56`), B (`7a074bf`), C (`efed602`), D (`89bc536`), E (`3fd6a6b`) y
F (`6490d5a`), más el SQL generado y esta documentación.

**Qué cambia:**
- **Reportar un problema** pregunta el hotel, el lugar (Pieza, Áreas comunes, Recepción u Otro lugar), cuál pieza o área, dónde y,
  si se quiere, qué pasó. El título se arma solo («Hotel · Pieza N · Dónde · Qué pasó») y es el que ven los avisos y Novedades.
  Desde la ficha de una pieza, de un área o desde el Inicio llega con el lugar puesto. Ver `docs/tickets.md` §5.1.
- **Cada hotel tiene su clasificación** (Lugar › Dónde › Qué pasó) en `listas_opciones` (`hotel_id`, `padre_id`, `pide`), que se
  edita en Ajustes → Checklists y listas. Las opciones de antes quedan colgadas y apagadas de «Clasificación anterior», con su id, así
  que los tickets viejos siguen diciendo lo mismo. Ver `docs/ajustes.md` §2.3.
- **Reportes → Operaciones → Tickets** (`reportes.ver_tickets`), con Excel; la parte por persona solo con
  `reportes.ver_tickets_personas`. **Resumen por correo** los lunes y el día 1 a quien tenga `reportes.recibir_tickets_correo`. Ver
  `docs/tickets.md` §9.
- `resuelto_at` se limpia al reabrir y se fija al cerrar directo (bloque A).
- **Los tickets de prueba de la marcha blanca** pasan a la PRUEBA de su hotel (decisión 7), con una fila `ticket.mover_a_prueba` en
  `audit_log` por ticket. Desde ahí quedan fuera de bandejas, reportes, Novedades y avisos.

#### 11.63.1 El SQL se genera, no se escribe a mano

```powershell
php scripts/migrate-add-clasificacion-tickets.php --sql-prod=build/limpieza-v729.sql --tickets-prueba=build/v729-tickets-prueba.txt
```

- No toca ninguna base. Escribe UTF-8 sin BOM con fin de línea LF (no usar la redirección `>` de PowerShell).
- `build/v729-tickets-prueba.txt` (fuera del repo, `build/` está en `.gitignore`) tiene los ids de la decisión 7. Sin el archivo,
  el script falla.
- Encabezado: `SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;` y los prechecks 7 y 7b, comentados.
- Cinco bloques, cada uno con su comentario `-- A) …`, **en este orden**:
  - **A) ALTER** (1 sentencia), atómico y repetible:
    ```sql
    ALTER TABLE cat6852_australia.limpieza_listas_opciones
      ADD COLUMN IF NOT EXISTS hotel_id INT NOT NULL DEFAULT 0,
      ADD COLUMN IF NOT EXISTS padre_id INT NOT NULL DEFAULT 0,
      ADD COLUMN IF NOT EXISTS pide VARCHAR(10) NULL CHECK (pide IN ('pieza', 'area')),
      DROP INDEX IF EXISTS uq_listas_opciones_nombre,
      ADD UNIQUE KEY IF NOT EXISTS uq_listas_opciones_ruta (lista, hotel_id, padre_id, nombre);
    ```
  - **C) La semilla** (86 sentencias, 86 opciones por hotel): las mismas de `SemillaClasificacion`, que usan dev y los tests. Cada
    una es un `INSERT … SELECT … WHERE NOT EXISTS` que busca su padre adentro, por ejemplo:
    ```sql
    INSERT INTO cat6852_australia.limpieza_listas_opciones (lista, hotel_id, padre_id, nombre, pide, activo, orden)
    SELECT 'ticket_tipo', h.id, 0, 'Pieza', 'pieza', 1, 1 FROM cat6852_australia.limpieza_hoteles h
     WHERE NOT EXISTS (SELECT 1 FROM cat6852_australia.limpieza_listas_opciones o WHERE o.lista = 'ticket_tipo'
       AND o.hotel_id = h.id AND o.padre_id = 0 AND o.pide = 'pieza');
    ```
  - **B) «Clasificación anterior»** (2 sentencias): crea la raíz común y apagada solo si hay opciones de antes, y las cuelga de ella
    apagadas. Va después de C: si C falla a medias, las opciones viejas siguen encendidas y el formulario viejo sigue funcionando.
  - **D) Permisos** (7 sentencias): los 3 nuevos con `INSERT … SELECT … FROM DUAL WHERE NOT EXISTS` y la descripción de
    `permisos.php` (como en la §11.5); cada uno va a los roles que tienen su capacidad (`reportes.ver_tickets` y
    `reportes.recibir_tickets_correo` → `permisos.asignar_a_rol`; `reportes.ver_tickets_personas` → `reportes.ver_supervisoras`), y
    el `UPDATE` de la descripción de `listas.editar`. Sin `INSERT IGNORE` (esconde errores de FK) y sin nombrar roles.
  - **E) Los tickets de prueba a la PRUEBA de su hotel** (2 sentencias): primero su fila en `audit_log`
    (`JSON_OBJECT('habitacion_id_antes', …, 'habitacion_id_despues', …, 'version', 'v7.29')`, origen `script`) y después el `UPDATE`
    con `JOIN` a la PRUEBA del hotel del ticket. No toca `updated_at`.
- Con `--hotel=<codigo>` (en vez de `--tickets-prueba`) genera solo el bloque C de ese hotel: es la forma de sembrar un hotel nuevo.

**Reglas:** base escrita en cada tabla (§11.34); se puede correr dos veces sin duplicar; **no se vuelve a correr entero después de
que alguien edite la lista en Ajustes**, porque el bloque C recrearía con su nombre de la semilla lo renombrado («Pieza» y «Áreas
comunes» se salvan porque se buscan por su marca); `padre_id`, `hotel_id` y `pide` no se editan a mano.

**Ensayado el 26/11/2026** en MariaDB **10.6.28** y **10.11.19** (Docker), sobre una base creada con el código de `3b20eef`
(`init-db` + `seed`) más datos sintéticos: una opción «agregada desde Ajustes», «Otro» apagada, una PRUEBA por hotel y los tickets
del archivo (uno en el INN) más uno que no está en la lista. El archivo se corrió **dos veces** con el cliente `mariadb`, sin
`--force`, sin errores, y las dos veces dio: las 3 columnas, 4 filas de `uq_listas_opciones_ruta` con `Non_unique = 0`, el CHECK
de `pide`; por hotel 86 opciones (4 lugares, 39 dónde, 43 qué pasó), 86 activas, una `pieza` y una `area`; una sola «Clasificación
anterior», apagada, con las 10 de antes debajo y 0 activas; las otras listas iguales; cada permiso nuevo en 1 rol; 47 filas en
`audit_log` y 47 tickets en la PRUEBA de su hotel (1 en el INN), ninguno con `updated_at` tocado, y el ticket de fuera de la lista
sin cambios. `verificar-esquema.php` del código nuevo: «al día». Con el código nuevo sobre esa base funcionaron crear un ticket,
la clasificación, el reporte con personas, el Excel (9 hojas) y las marcas del correo.

#### 11.63.2 Antes del deploy (en tu PC)

1. Fechar la fila de la v7.29 en `CHANGELOG.md` y hacer commit.
2. Generar el SQL desde ese commit (§11.63.1).
3. **Leer la versión de MariaDB de prod** en la portada de phpMyAdmin. Si no es 10.6 ni 10.11, ensayar antes en esa versión.
4. **Comparar prod con `3b20eef`:** bajar de prod los archivos que el ZIP pisa y compararlos con `3b20eef`, normalizando el fin de
   línea, como en la v6.17. Si alguno difiere, se para y se revisa antes de seguir (la vuelta atrás supone que prod es `3b20eef`).
5. **Avisar** a supervisoras, Recepción, Aseo, Apoyo, Mantenimiento y nocheros que, cuando termine el deploy, **recarguen la app**
   (cerrar y abrir la pestaña o la app del celular), como en la v7.4.
6. **Renombrar o archivar las 2 áreas comunes con nombre de persona** (decisión 29) en la pantalla de áreas comunes, con un nombre
   que diga qué es o qué se hace ahí. Si no, saldrían en el modal de todos, en los títulos (que se guardan), en Novedades, en Reportes
   y en el Excel. **Se confirma antes de seguir.**

#### 11.63.3 Precheck (phpMyAdmin y File Manager, solo lee)

```sql
-- 0) Versión: 10.3 o más, y la misma con que se ensayó.
SELECT VERSION();

-- 1) Nada de lo nuevo existe: se espera 0, 0, 0 y 0.
SELECT (SELECT COUNT(*) FROM information_schema.columns WHERE TABLE_SCHEMA = 'cat6852_australia'
          AND TABLE_NAME = 'limpieza_listas_opciones' AND COLUMN_NAME IN ('hotel_id', 'padre_id', 'pide')) AS columnas,
       (SELECT COUNT(*) FROM cat6852_australia.limpieza_permisos
         WHERE codigo IN ('reportes.ver_tickets', 'reportes.ver_tickets_personas', 'reportes.recibir_tickets_correo')) AS permisos,
       (SELECT COUNT(*) FROM cat6852_australia.limpieza_listas_opciones WHERE lista = 'ticket_tipo'
           AND nombre IN ('Clasificación anterior', 'Pieza', 'Áreas comunes', 'Recepción', 'Otro lugar')) AS opciones,
       (SELECT COUNT(*) FROM cat6852_australia.limpieza_audit_log WHERE accion = 'ticket.mover_a_prueba') AS movidos;

-- 2) Índices: PRIMARY, uq_listas_opciones_nombre (2 filas) e idx_listas_opciones_lista.
SHOW INDEX FROM cat6852_australia.limpieza_listas_opciones;

-- 3) Los CHECK de la tabla (informativo).
SELECT CONSTRAINT_NAME, CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
 WHERE CONSTRAINT_SCHEMA = 'cat6852_australia' AND TABLE_NAME = 'limpieza_listas_opciones';

-- 4) La lista de antes: se esperan 10 filas con «Otro» apagada. GUARDAR EL RESULTADO FUERA DEL REPO (vuelta atrás).
SELECT id, nombre, activo, orden FROM cat6852_australia.limpieza_listas_opciones WHERE lista = 'ticket_tipo' ORDER BY orden, id;

-- 5) Las otras listas (se comparan después).
SELECT lista, COUNT(*) AS opciones, SUM(activo) AS activas FROM cat6852_australia.limpieza_listas_opciones
 WHERE lista <> 'ticket_tipo' GROUP BY lista ORDER BY lista;

-- 6) Una PRUEBA por hotel.
SELECT h.codigo, COUNT(p.id) AS pruebas FROM cat6852_australia.limpieza_hoteles h
  LEFT JOIN cat6852_australia.limpieza_habitaciones p ON p.hotel_id = h.id AND p.es_prueba = 1
 GROUP BY h.codigo;

-- 8) Roles con las capacidades: se espera solo Admin en las dos.
SELECT rp.permiso_codigo, r.nombre FROM cat6852_australia.limpieza_rol_permisos rp
  JOIN cat6852_australia.limpieza_roles r ON r.id = rp.rol_id
 WHERE rp.permiso_codigo IN ('permisos.asignar_a_rol', 'reportes.ver_supervisoras') ORDER BY 1, 2;

-- 9) Tickets cuyo tipo es de otra lista: se espera 0.
SELECT COUNT(*) FROM cat6852_australia.limpieza_tickets t
  JOIN cat6852_australia.limpieza_listas_opciones o ON o.id = t.tipo_id WHERE o.lista <> 'ticket_tipo';
```

- **7 y 7b** van comentados al principio de `build/limpieza-v729.sql`. 7: los tickets de prueba por hotel; se espera el total del
  archivo, uno en el INN y 0 ya en la PRUEBA. 7b: cuántos siguen abiertos o en progreso y cuántas alertas «ticket nuevo» tienen
  abiertas; se espera 0 y 0 (el 24/11 dio 0, decisión 31). Mover un ticket a la PRUEBA no resuelve su alerta: si diera más de 0,
  esos tickets se cierran **desde la app después del deploy** (en la PRUEBA, cerrar no manda nada a Novedades).
- **10)** En File Manager, `app_core/.env`: `AUDIT_RETENTION_DAYS=0` (o ausente, que vale 0). La 1.ª respuesta y quién marcó
  resuelto se leen de `audit_log`.

#### 11.63.4 Respaldo, SQL y ZIP

**Cuándo:** fuera del horario laboral de Chile. **Nunca** entre 15:45 y 16:05, entre 23:45 y 00:00, ni entre 02:55 y 03:45 (cron
de limpieza a las 03:00 y respaldo con `mysqldump` a las 03:30: un ALTER durante el dump puede hacerlo fallar). Respaldo, SQL y ZIP,
seguidos.

**Paso 0, respaldo:** justo antes del SQL, en phpMyAdmin, exportar `limpieza_tickets`, `limpieza_listas_opciones`,
`limpieza_permisos` y `limpieza_rol_permisos` y guardarlas **fuera del repo**. Mirar en `backup.log` que el respaldo de la noche
anterior dice «OK» y tiene tamaño normal.

**SQL, ANTES del ZIP:** pegar `build/limpieza-v729.sql` **entero** en una sola ejecución, con la base `cat6852_australia` elegida
en el panel izquierdo (si es muy largo, Importar). Anotar la hora.

**Comprobación:**

```sql
-- a) 3 columnas, 4 filas de uq_listas_opciones_ruta con Non_unique = 0 y el CHECK de pide (el health no lo vería).
SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.columns WHERE TABLE_SCHEMA = 'cat6852_australia'
   AND TABLE_NAME = 'limpieza_listas_opciones' AND COLUMN_NAME IN ('hotel_id', 'padre_id', 'pide');
SHOW INDEX FROM cat6852_australia.limpieza_listas_opciones WHERE Key_name LIKE 'uq_listas_opciones%';
SELECT CONSTRAINT_NAME, CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
 WHERE CONSTRAINT_SCHEMA = 'cat6852_australia' AND TABLE_NAME = 'limpieza_listas_opciones' AND CHECK_CLAUSE LIKE '%pide%';

-- b) Por hotel: 86, 4, 39, 43, 86 activas, 1 pieza y 1 area.
SELECT h.codigo, COUNT(o.id) AS total, SUM(o.padre_id = 0) AS lugares,
       SUM(o.padre_id <> 0 AND p.padre_id = 0) AS donde, SUM(o.padre_id <> 0 AND p.padre_id <> 0) AS que_paso,
       SUM(o.activo) AS activas, SUM(o.pide = 'pieza') AS pieza, SUM(o.pide = 'area') AS area
  FROM cat6852_australia.limpieza_hoteles h
  JOIN cat6852_australia.limpieza_listas_opciones o ON o.lista = 'ticket_tipo' AND o.hotel_id = h.id
  LEFT JOIN cat6852_australia.limpieza_listas_opciones p ON p.id = o.padre_id
 GROUP BY h.codigo;

-- c) «Clasificación anterior»: 1 raíz, apagada, con 10 debajo y 0 activas.
SELECT r.id, r.activo, COUNT(c.id) AS debajo, COALESCE(SUM(c.activo), 0) AS activas
  FROM cat6852_australia.limpieza_listas_opciones r
  LEFT JOIN cat6852_australia.limpieza_listas_opciones c ON c.padre_id = r.id
 WHERE r.lista = 'ticket_tipo' AND r.hotel_id = 0 AND r.padre_id = 0 GROUP BY r.id, r.activo;

-- d) Las otras listas: igual que el precheck 5 (se repite esa consulta).

-- e) Cada permiso nuevo en 1 rol.
SELECT p.codigo, COUNT(rp.rol_id) AS roles FROM cat6852_australia.limpieza_permisos p
  LEFT JOIN cat6852_australia.limpieza_rol_permisos rp ON rp.permiso_codigo = p.codigo
 WHERE p.codigo IN ('reportes.ver_tickets', 'reportes.ver_tickets_personas', 'reportes.recibir_tickets_correo') GROUP BY p.codigo;

-- f) Filas de audit_log y tickets en la PRUEBA de su hotel: los dos iguales al total del archivo.
SELECT (SELECT COUNT(*) FROM cat6852_australia.limpieza_audit_log WHERE accion = 'ticket.mover_a_prueba') AS filas,
       (SELECT COUNT(*) FROM cat6852_australia.limpieza_tickets t
          JOIN cat6852_australia.limpieza_audit_log a ON a.accion = 'ticket.mover_a_prueba' AND a.entidad = 'ticket' AND a.entidad_id = t.id
          JOIN cat6852_australia.limpieza_habitaciones p ON p.id = t.habitacion_id AND p.es_prueba = 1 AND p.hotel_id = t.hotel_id) AS en_prueba;
```

**ZIP enseguida:** sin el SQL el código nuevo da 503 (faltan columnas y permisos), y entre el SQL y el ZIP el formulario viejo
muestra la lista nueva plana (172 botones de los dos hoteles).
- `build/limpieza-v729-delta.zip`, con `git -c core.autocrlf=false archive --prefix=limpieza/app_core/ <commit>` (se extrae en
  `public_html/`). La lista sale de
  `git diff --name-only --diff-filter=AM 3b20eef <commit> -- CHANGELOG.md database docs/database-schema.sql docs/database-schema.mariadb.sql scripts src views`
  (43 archivos al cierre del bloque G). `3b20eef` tiene el mismo código que lo desplegado en `9ddc0ff`.
- `git diff --name-only 3b20eef <commit> -- public deployment` sale **vacío**: sin estáticos y sin cambio de `CACHE_VERSION` (el
  JS del modal se sirve desde `views/recursos/` con `?v=filemtime`). `--diff-filter=D` también sale vacío.
- Sin `.env`, sin `vendor/` y **sin cambios en los cron**: el resumen de tickets se cuelga del tick de `sync-cloudbeds.php`. El primer
  tick después del deploy crea las marcas del correo **sin enviar**.

#### 11.63.5 Smoke

1. Badge **v7.29** en incógnito y `/api/health` 200 con `checks.esquema.ok: true`.
2. Admin, en la ficha de la PRUEBA: «Reportar un problema» abre en «¿Dónde?». Crear un ticket Inodoro › Fuga de agua: el título
   trae el hotel, «Pieza N», el dónde y el qué pasó, y la lista dice «Pieza».
3. Admin, en /tickets → «Nuevo»: pide el hotel. En Áreas comunes, unas letras sugieren áreas; en Pieza, unos números sugieren
   piezas. Cancelar.
4. Admin, desde la ficha de un área común: abre en «¿Dónde?» con el área puesta. Cancelar.
5. Como Aseo, o como una Supervisora sin `habitaciones.ver_prueba`, desde el Inicio: llega sin error, con su pieza puesta y sin la
   PRUEBA. El GET `/api/tickets/para-reportar` no da 403 a Aseo, Apoyo ni Mantenimiento. Cancelar.
6. Ajustes → Checklists y listas: el hotel elegido se ve en grande y aparecen 4 lugares; Pieza y Áreas comunes llevan su distintivo
   y no se apagan; «Abrir» baja a Dónde y a Qué pasó. **No editar.**
7. Reportes → Operaciones → Tickets carga con «Por persona». El Excel baja y no trae ninguno de los tickets de prueba. La Supervisora
   ve Toallas y no ve Tickets.
8. Ajustes → Alertas muestra el alza en 50 y la muestra mínima en 5.
9. Después del primer tick:
   `SELECT clave, valor FROM cat6852_australia.limpieza_cloudbeds_config WHERE clave LIKE 'tickets_correo_%'` muestra las dos
   marcas y no salió ningún correo. El lunes, o el día 1, desde las 08:00, llega el resumen sin nombres ni adjunto.
10. El ticket del paso 2 **no se borra**: se **cierra desde la app**. Queda en la PRUEBA, fuera de bandejas (salvo para quien ve la
    PRUEBA), reportes, Novedades y avisos.

#### 11.63.6 Tickets de la ventana

Después del smoke. Lista los tickets creados desde que se sembró la lista (no hay que anotar la hora del ZIP) y marca el formulario
que creó cada uno, el nivel del tipo y si el lugar calza con la pieza o el área:

```sql
SELECT x.id, x.creado_utc, x.hotel, x.pieza_o_area, x.titulo, x.opcion, x.ojo_hotel, x.nivel, x.formulario,
       CASE
         WHEN x.nivel = 'sin tipo' THEN ''
         WHEN x.lugar_pide = 'pieza' AND (x.hab_id IS NULL OR x.es_area = 1) THEN 'falta la pieza'
         WHEN x.lugar_pide = 'area'  AND (x.hab_id IS NULL OR x.es_area = 0) THEN 'falta el área'
         WHEN x.lugar_pide IS NULL AND x.hab_id IS NOT NULL THEN 'sobra la pieza o el área'
         ELSE '' END AS ojo_lugar
  FROM (
    SELECT t.id, t.created_at AS creado_utc, h.nombre AS hotel, hab.id AS hab_id, hab.numero AS pieza_o_area,
           hab.es_espacio_comun AS es_area, t.titulo, o.nombre AS opcion,
           CASE WHEN o.id IS NOT NULL AND o.hotel_id <> t.hotel_id THEN 'otro hotel' ELSE '' END AS ojo_hotel,
           CASE WHEN o.id IS NULL THEN 'sin tipo' WHEN o.padre_id = 0 THEN 'Lugar'
                WHEN p.padre_id = 0 THEN 'Dónde' ELSE 'Qué pasó' END AS nivel,
           CASE WHEN o.padre_id = 0 THEN o.pide WHEN p.padre_id = 0 THEN p.pide ELSE g.pide END AS lugar_pide,
           CASE WHEN t.titulo LIKE CONCAT(h.nombre, ' · %') THEN 'nuevo' ELSE 'viejo' END AS formulario
      FROM cat6852_australia.limpieza_tickets t
      JOIN cat6852_australia.limpieza_hoteles h ON h.id = t.hotel_id
      LEFT JOIN cat6852_australia.limpieza_habitaciones hab ON hab.id = t.habitacion_id
      LEFT JOIN cat6852_australia.limpieza_listas_opciones o ON o.id = t.tipo_id
      LEFT JOIN cat6852_australia.limpieza_listas_opciones p ON p.id = o.padre_id
      LEFT JOIN cat6852_australia.limpieza_listas_opciones g ON g.id = p.padre_id
     WHERE t.created_at >= (SELECT MIN(m.created_at) FROM cat6852_australia.limpieza_listas_opciones m
                             WHERE m.lista = 'ticket_tipo' AND m.hotel_id <> 0)
  ) x
 ORDER BY x.id;
```

- Si no trae tickets «viejos», no se hace nada.
- **Se corrige TODO ticket «viejo»**, no solo los que quedaron en un Lugar o en el otro hotel: su título no dice dónde fue y, como
  su tipo ya es un nodo de hotel, la lista nueva le escondería la línea hotel/pieza. Ticket por ticket (mirando la foto o el
  comentario), con esta plantilla:
  ```sql
  INSERT INTO cat6852_australia.limpieza_audit_log (usuario_id, accion, entidad, entidad_id, detalles_json, origen)
  SELECT NULL, 'ticket.corregir_clasificacion', 'ticket', t.id,
         JSON_OBJECT('tipo_id_antes', t.tipo_id, 'tipo_id_despues', <nodo>,
                     'habitacion_id_antes', t.habitacion_id, 'habitacion_id_despues', <pieza_o_area_o_NULL>,
                     'titulo_antes', t.titulo, 'version', 'v7.29'), 'script'
    FROM cat6852_australia.limpieza_tickets t WHERE t.id = <id>;
  UPDATE cat6852_australia.limpieza_tickets
     SET descripcion = CASE WHEN descripcion = titulo THEN '<título nuevo>' ELSE descripcion END, -- PRIMERO: MariaDB asigna de izquierda a derecha
         titulo = '<título nuevo>', tipo_id = <nodo>, habitacion_id = <pieza_o_area_o_NULL>
   WHERE id = <id>;
  ```
  - `<nodo>` es un nodo del árbol **del hotel del ticket**, de nivel Dónde o Qué pasó.
  - `<título nuevo>` sigue el formato de `TicketService::armarTitulo` («Hotel · Pieza N · Dónde · Qué pasó»).
  - Novedades ya recibió el título viejo: no se reenvía.

#### 11.63.7 Vuelta atrás

- **Código:** `build/limpieza-v729-vuelta-atras.zip`, con los archivos **modificados** por la v7.29 tal como estaban en `3b20eef`
  (`git diff --name-only --diff-filter=M 3b20eef <commit> -- …` con las mismas carpetas del ZIP; la v7.29 no borra archivos). Los
  archivos nuevos quedan sin uso. Supone que prod era `3b20eef` (§11.63.2 paso 4).
- **El SQL puede quedarse**, pero el formulario viejo mostraría la lista nueva plana (172 botones).
- **Si se quiere el formulario de antes:**
  0. Guardar, fuera del repo, los ids de los nodos de hotel **activos**:
     `SELECT id FROM cat6852_australia.limpieza_listas_opciones WHERE lista = 'ticket_tipo' AND hotel_id <> 0 AND activo = 1;`
  1. `UPDATE cat6852_australia.limpieza_listas_opciones SET activo = 0 WHERE lista = 'ticket_tipo' AND hotel_id <> 0;`
  2. `UPDATE cat6852_australia.limpieza_listas_opciones SET padre_id = 0 WHERE lista = 'ticket_tipo' AND hotel_id = 0 AND padre_id <> 0;`
  3. `UPDATE cat6852_australia.limpieza_listas_opciones SET activo = 1 WHERE id IN (<las activas del precheck 4>);`
- **Para volver a desplegar:** correr los bloques A, B, D y E del archivo (B vuelve a colgar y apagar las viejas; E no hace nada la
  segunda vez), **nunca C** si la lista ya existe, y después
  `UPDATE cat6852_australia.limpieza_listas_opciones SET activo = 1 WHERE id IN (<ids guardados en el paso 0>);`. Así no se
  reactivan las opciones que el Admin había apagado a propósito.

**Al final se escribe** «Desplegada el …».

**Desplegada el 26/11/2026** (~06:50 Chile, MariaDB 10.11.14): los 38 archivos que pisa el ZIP eran iguales a `3b20eef`;
precheck 0–10 como se esperaba; SQL en una ejecución, sin errores; comprobación a–f como en el ensayo; health 200 con
`esquema` ok. Smoke 2, 3, 4, 6, 7, 8, 9 y 10 bien como Admin (los dos tickets de prueba del smoke, en la PRUEBA de cada
hotel, se cerraron desde la app); las marcas del correo se crearon a las 07:00 sin enviar. Los pasos 5 y 7 (Aseo y
Supervisora) quedan para la verificación en terreno. Sin tickets con el formulario viejo en la primera hora.

### 11.64 Release "jornada parcial de 4 h en el bono por hora" → v7.29.1

Origen: análisis del bono de noviembre de 2026, el primer mes por hora (02/12/2026, consulta
`build/consultas/analisis-bono-noviembre-2026.sql`). Las 12 «Ayudante Aseo» (jornada parcial) tienen en el calendario turnos de
8 h (08–16 o 14–22) y la app les contaba 8 h por día. Con el mismo corte por hora para las dos jornadas, su meta pasaba de
9 hab/día a 19,2 y la eficacia les quedaba en la mitad. Nicolás: «los parciales trabajan 4 horas al día».

**Qué cambia:**
- `src/Helpers/HorasTurno.php`: en jornada parcial, las horas de trabajo de un día son las del turno con un **tope de 4 h**
  (`MAX_PARCIAL_MIN`). Lo usan el bono, la Productividad por hora y la API de Cambio Tarea (`minutos_netos`, que la pantalla no
  muestra).
- `src/Services/HorasAseoService.php`: la jornada estándar de la parcial (día sin turno) sale de la misma constante; anotar el
  turno completo (8 h) en otras áreas descuenta esas 4 h.
- Completas, sin cambios. Noviembre se recalcula solo al abrir Reportes.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

**ZIP:** `build/limpieza-v7291-delta.zip` (se extrae en `public_html/`), 3 archivos: `CHANGELOG.md`,
`src/Helpers/HorasTurno.php` y `src/Services/HorasAseoService.php`. La fila del `CHANGELOG.md` va fechada el 02/12/2026; si se sube
otro día, se corrige la fecha y se rearma.
**Vuelta atrás:** `build/limpieza-v7291-vuelta-atras.zip`, con los mismos archivos en la v7.29 (`12b9e01`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00. Antes del 07/12, para que RRHH cierre noviembre con el número bueno.

**Smoke:**
1. Badge **v7.29.1** (en incógnito) y `/api/health` 200 con `checks.esquema.ok: true`.
2. Reportes → RRHH → Mensual de noviembre: las parciales con 25 días muestran unas **100 h en Aseo** (no 200). Las completas no cambian.
   Los valores esperados por persona quedan fuera del repo, que es público.
3. La consulta 2 de `analisis-bono-noviembre-2026.sql` da las mismas horas en Aseo que el Excel mensual («Ambos hoteles»).

**Al final se escribe** «Desplegada el …».

**Desplegada el 02/12/2026** (ZIP subido por Nicolás, sin SQL; aviso ~16:50 Chile): `/api/health` 200 a las 16:51 con `db`,
`env` y `esquema` ok. Smoke OK (confirmado por Nicolás).

### 11.65 Release "toallas a la vista y reasignación masiva" → v7.30

Origen: video de gerencia y pedido de Nicolás del 02/12/2026. Reglas en [habitaciones.md](habitaciones.md) §8.5 y
[asignacion.md](asignacion.md) §5.1.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron. Sin permisos nuevos.

**ZIP:** `build/limpieza-v730-delta.zip` (se extrae en `public_html/`), 12 archivos: `CHANGELOG.md`, 4 de `src/Controllers`
y `src/Core` (`AsignacionesController`, `HabitacionesController`, `HomeController`, `Kernel`), `AsignacionService` y
`ToallasService`, y 5 de `views/` (`asignaciones`, `auditoria-detalle`, `habitaciones`, `home-trabajador` y el nuevo
`componentes/toallas-adicionales.php`). La fila del `CHANGELOG.md` va fechada el 02/12/2026; si se sube
otro día, se corrige la fecha y se rearma.
**Vuelta atrás:** `build/limpieza-v730-vuelta-atras.zip`, los 11 archivos modificados como estaban en la v7.29.1
(`17110e9`). El componente nuevo queda sin uso.

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00.

**Smoke:**
1. Badge **v7.30** (en incógnito) y `/api/health` 200.
2. Habitaciones: toda tarjeta muestra la toalla. Las piezas con adicionales de la estadía muestran su número; el resto, 0.
3. En la PRUEBA: ⋮ → «Toallas adicionales» → 2 → «Registrar»: la tarjeta sube en 2 sin recargar.
4. Asignaciones: «Reasignación masiva» en una persona, «Seleccionar todas» y **Cancelar** (no mueve nada).
5. La lista de Habitaciones no tarda más que antes (suma una consulta por pieza con toallas en 90 días).

**Al final se escribe** «Desplegada el …».

**Desplegada el 02/12/2026** (ZIP subido por Nicolás, sin SQL): `/api/health` 200 a las 17:42 Chile con `db`, `env` y
`esquema` ok. Smoke OK (confirmado por Nicolás). Código = `80d7f02`.

### 11.66 Release "Aseo ve la chapa Día / Noche / Día-Noche" → v7.30.1

Pedido del 02/12/2026: quien limpia ve la chapa de la pieza en sus tarjetas de Habitaciones y en «Habitación actual» del
Inicio. Solo visual: es un texto, no se toca ni se edita ([nocheros.md](nocheros.md) §2).

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

**ZIP:** `build/limpieza-v7301-delta.zip` (se extrae en `public_html/`), 4 archivos: `CHANGELOG.md`,
`src/Controllers/HomeController.php`, `views/habitaciones.php` y `views/home-trabajador.php`.
**Vuelta atrás:** `build/limpieza-v7301-vuelta-atras.zip`, los mismos archivos en la v7.30 (`80d7f02`).

**Smoke:** badge **v7.30.1** (en incógnito), `/api/health` 200 y, con una cuenta de Aseo, la chapa en el Inicio y en
Habitaciones. Para Recepción y Supervisora la chapa sigue igual (se toca y se cambia).

**Al final se escribe** «Desplegada el …».

**Desplegada el 02/12/2026** (ZIP subido por Nicolás, sin SQL): `/api/health` revisado a las 17:54 Chile, 200 con `db`, `env` y
`esquema` ok. Smoke OK (confirmado por Nicolás). Código = `bde4ce6`.

### 11.67 Release "jornada completa de 7,5 h fijas en el bono por hora" → v7.30.2

Origen: el 02/12/2026 se acortaron turnos en el calendario y el Excel de noviembre pasó a contar 7 h por día (o menos) a las
completas. Decisión de Nicolás (03/12/2026): en jornada completa el día vale 7,5 h para el sistema, sin mirar el turno. Reglas en
[kpis-sueldos.md](kpis-sueldos.md), «Horas de un día». La parcial no cambia.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

**ZIP:** `build/limpieza-v7302-delta.zip` (se extrae en `public_html/`), 4 archivos: `CHANGELOG.md`,
`src/Helpers/HorasTurno.php`, `src/Services/HorasAseoService.php` y `views/reportes.php` (solo el texto de «días sin turno»). La
fila del `CHANGELOG.md` va fechada el 03/12/2026; si se sube otro día, se corrige la fecha y se rearma.
**Vuelta atrás:** `build/limpieza-v7302-vuelta-atras.zip`, los mismos archivos en la v7.30.1 (`bde4ce6`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00. Antes del 07/12, para cerrar noviembre con el número bueno.

**Smoke:**
1. Badge **v7.30.2** (en incógnito) y `/api/health` 200.
2. Excel mensual de noviembre («Ambos hoteles»): en cada persona de tiempo completo, «Horas de turno» = días trabajados × 7,5.
   Las parciales no cambian.

Las consultas de `build/consultas/analisis-bono-noviembre-2026.sql` todavía restan la colación al turno cargado: en completas
solo calzan con el Excel si sus turnos son de 8 h.

**Al final se escribe** «Desplegada el …».

**Desplegada el 03/12/2026** (ZIP subido por Nicolás, sin SQL): `/api/health` 200 a las 00:43 Chile con `db`, `env` y `esquema`
ok. El Excel de noviembre («Ambos hoteles») da las horas esperadas en todas las completas. Código = `9a80974`.

### 11.68 Release "actividades extras solo con horas ordinarias" → v7.30.3

Decisión de Nicolás (03/12/2026): actividades extras = (act. por hora − corte) × (horas en Aseo − horas extras). Reglas en
[kpis-sueldos.md](kpis-sueldos.md). Solo cambia esa columna, desde noviembre de 2026.

**Sin SQL**, sin `.env`, sin `vendor/`, sin estáticos de `public/` y sin cambios en los cron.

**ZIP:** `build/limpieza-v7303-delta.zip` (se extrae en `public_html/`), 5 archivos: `CHANGELOG.md`, `BonoAseoService`,
`HorasAseoService` y `ReportesService` de `src/Services`, y `views/reportes.php` (la ayuda del título «Extras»). La fila del
`CHANGELOG.md` va fechada el 03/12/2026; si se sube otro día, se corrige la fecha y se rearma.
**Vuelta atrás:** `build/limpieza-v7303-vuelta-atras.zip`, los mismos archivos en la v7.30.2 (`9a80974`).

**Cuándo subir:** fuera de 15:45–16:05 y de 23:45–00:00. Antes del 07/12, para cerrar noviembre con el número bueno.

**Smoke:**
1. Badge **v7.30.3** (en incógnito) y `/api/health` 200.
2. Excel mensual de noviembre («Ambos hoteles»): solo cambia «Actividades extras», y solo en quien tiene horas extras y pasa
   el corte. Los valores por persona quedan fuera del repo, que es público.

La columna `act_extras` de `build/consultas/analisis-bono-noviembre-2026.sql` todavía usa la fórmula anterior.

**Al final se escribe** «Desplegada el …».

**Desplegada el 03/12/2026** (ZIP subido por Nicolás, sin SQL): `/api/health` 200 a las 01:56 Chile con `db`, `env` y `esquema`
ok. En el Excel de noviembre («Ambos hoteles») solo cambió «Actividades extras», con los valores esperados. Código = `3c5c68c`.
