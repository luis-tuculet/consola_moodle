# Consola de Administración CLI para Moodle 4.x / 5.x (`consola_moodle`)

**Versión actual:** `v4.8`  
**Desarrollado por:** Dirección de Entornos Virtuales — Universidad Nacional de Moreno (UNM)  
**Repositorio oficial:** <https://github.com/luis-tuculet/consola_moodle>

Suite profesional de administración, mantenimiento masivo, limpieza profunda de almacenamiento y actualización automática multi-salto para plataformas **Moodle 4.x y 5.0 – 5.3+ LTS** en servidores Linux (Debian/Ubuntu/RHEL) con PostgreSQL o MariaDB/MySQL.

---

## Tabla de Contenidos

1. [Qué incluye la suite](#1-qué-incluye-la-suite)
2. [Requisitos del servidor](#2-requisitos-del-servidor)
3. [Instalación rápida](#3-instalación-rápida)
4. [Actualización automática desde GitHub](#4-actualización-automática-desde-github)
5. [Uso de `consola_moodle` (Selector interactivo y modos)](#5-uso-de-consola_moodle-selector-interactivo-y-modos)
6. [Guía de los scripts institucionales](#6-guía-de-los-scripts-institucionales)
   - [`upgrade_moodle.php` — Actualización automática multi-salto](#61-upgrade_moodlephp--actualización-automática-multi-salto)
   - [`delete_inactive_users.php` — Eliminación y purga de usuarios](#62-delete_inactive_usersphp--eliminación-y-purga-de-usuarios)
   - [`reset_category_courses.php` — Reinicio masivo de cursos por categoría](#63-reset_category_coursesphp--reinicio-masivo-de-cursos-por-categoría)
   - [`anonymize_users.php` — Anonimización para entornos de prueba](#64-anonymize_usersphp--anonimización-para-entornos-de-prueba)
7. [Seguridad y buenas prácticas](#7-seguridad-y-buenas-prácticas)
8. [Solución de problemas frecuentes](#8-solución-de-problemas-frecuentes)
9. [Cómo publicar una nueva versión en GitHub](#9-cómo-publicar-una-nueva-versión-en-github)

---

## 1. Qué incluye la suite

| Componente | Descripción |
| :--- | :--- |
| **`consola_moodle`** (`/usr/local/bin/consola_moodle`) | Lanzador global ejecutable desde cualquier directorio. Incluye **auto-chequeo de actualizaciones en GitHub** y **selector interactivo** de privilegios (`www-data` vs `root`) y `tmux`. |
| **`moodle_cli_console.php`** | Consola interactiva que integra los **4 scripts institucionales** + **31 scripts core de Moodle 5.x** con asistentes guiados, buscador, historial, validaciones y gestor de sesiones `tmux`. |
| **`upgrade_moodle.php`** | Actualizador desatendido multi-salto (`2.x–5.x → 5.3+ LTS`), con auto-remediación de SO/PHP/PostgreSQL (`pg_upgradecluster --link`), cuarentena de plugins duplicados, parche `FEATURE_GROUPMEMBERSONLY`, migración de `mlbackend_php` en 5.3+, router Apache2 (`FallbackResource` + `mod_rewrite` + `$CFG->routerconfigured`), backups y rollback automático. |
| **`delete_inactive_users.php`** | Eliminación masiva con **4 criterios de selección** (inactivos, inactivos + nunca ingresaron, solo nunca ingresaron antes del corte, o todos los nunca ingresados) y limpieza profunda de `moodledata` vía File API (paginada por clave en lotes de 5.000). |
| **`reset_category_courses.php`** | Reinicio masivo recursivo de categorías/subcategorías a alta escala + purga profunda de residuales `editpdf`/`editpdfplus`, `tool_recyclebin` y `temp/backup`. |
| **`anonymize_users.php`** | Anonimización masiva de `username` y `email` para clones de desarrollo/staging. |

---

## 2. Requisitos del servidor

- **SO:** Linux (Debian 11/12, Ubuntu 20.04/22.04/24.04 LTS o compatibles).
- **Moodle:** 4.x / 5.0 / 5.1 / 5.2 / 5.3+ (compatible con estructura clásica `/admin/cli/` y Moodle 5.1+ con `/public/`).
- **PHP CLI:** 8.1+ (8.3+ requerido para Moodle 5.1–5.3).
- **Herramientas recomendadas:** `curl` (para auto-actualización desde GitHub), `tmux` (para procesos largos resilientes a cortes SSH), `sudo`.

```bash
sudo apt-get update && sudo apt-get install -y curl tmux
```

---

## 3. Instalación rápida

### Opción A: Instalación directa en 1 comando desde GitHub (Recomendado)

```bash
curl -fsSL https://raw.githubusercontent.com/luis-tuculet/consola_moodle/main/install_moodle_cli_suite.sh -o /tmp/install_moodle_cli_suite.sh \
  && sudo bash /tmp/install_moodle_cli_suite.sh \
  && rm -f /tmp/install_moodle_cli_suite.sh
```

### Opción B: Clonando el repositorio con Git

```bash
git clone https://github.com/luis-tuculet/consola_moodle.git /tmp/consola_moodle
sudo bash /tmp/consola_moodle/install_moodle_cli_suite.sh
rm -rf /tmp/consola_moodle
```

### Opción C: Instalador manual (`.sh` ya subido a `/tmp`)

```bash
sudo bash /tmp/install_moodle_cli_suite.sh
# O indicando explícitamente la ruta de Moodle:
sudo bash /tmp/install_moodle_cli_suite.sh --moodle-root=/var/www/html/moodle --web-user=www-data
```

**Qué hace el instalador automáticamente:**
1. Detecta la raíz de Moodle (`config.php` + `admin/cli/`) y el usuario web (`www-data`, `apache`, `nginx`, etc.).
2. Si ya existía una versión previa, respalda los archivos anteriores en `/tmp/unm_moodle_suite_prev_<fecha>/`.
3. Verifica la integridad **SHA-256** del paquete embebido antes de descomprimir.
4. Instala los scripts en `<moodle_root>/admin/cli/` (`0644`, propietario web) y el comando global en `/usr/local/bin/consola_moodle` (`0755`, `root:root`).
5. Valida sintaxis con `php -l` y `bash -n`.

---

## 4. Actualización automática desde GitHub

A partir de **`v4.2-beta`**, cada vez que ejecutás `consola_moodle` en una terminal interactiva:

1. Consulta con un timeout corto (`4 s`) el archivo `VERSION` (y como respaldo el último Release) en `https://github.com/luis-tuculet/consola_moodle`.
2. Si no hay conexión a internet o el servidor está aislado, **continúa normalmente sin bloquearse**.
3. Si detecta una versión superior a la instalada, muestra un aviso y te pide confirmación explícita (`[s/N]`):
   - Si respondés **`s`**, descarga `install_moodle_cli_suite.sh`, valida su formato y **SHA-256**, actualiza la suite automáticamente y relanza `consola_moodle` ya en la nueva versión.
   - Si respondés **`n`** (o Enter), continúa con la versión instalada.

**Comandos útiles de actualización:**
```bash
consola_moodle --check-update      # Verifica y ofrece actualizar desde GitHub y sale
consola_moodle --no-update-check   # Inicia omitiendo el chequeo en GitHub
```

---

## 5. Uso de `consola_moodle` (Selector interactivo y modos)

Desde **cualquier directorio** del servidor, simplemente escribí:

```bash
consola_moodle
```

Al ejecutarse sin banderas, muestra un **selector guiado en 2 pasos**:

### Paso 1: Privilegios de ejecución

| Opción | Qué **PUEDE** hacer | Qué **NO PUEDE** hacer |
| :--- | :--- | :--- |
| **`[1] Usuario web (www-data)`** *(Recomendado — defecto)* | Eliminar usuarios, reiniciar cursos, anonimizar, backups, cron, purgar cachés y todas las tareas CLI de Moodle sin alterar permisos de `moodledata`. | Actualizar paquetes del SO, PHP, PostgreSQL ni VirtualHosts de Apache2 en `upgrade_moodle.php`. |
| **`[2] Administrador (root)`** | Ejecutar `upgrade_moodle.php` con auto-remediación de SO, PHP, PostgreSQL (`pg_upgradecluster --link`) y Apache2 (`core_router`). | Ejecutar scripts que escriben en `moodledata` (eliminar usuarios, reiniciar cursos, etc.) para evitar crear archivos `root:root`. |

### Paso 2: Sesión persistente `tmux`

- **`[1] Sí, usar tmux`** *(Recomendado para procesos largos)*: permite cerrar SSH o perder la conexión sin interrumpir el proceso. Podés despegar con `Ctrl+B` luego `D`, y retomar luego con `tmux attach`.
- **`[2] No, terminal directa`**: ideal para consultas rápidas, simulaciones (`--dry-run`) o ver ayuda.

### Atajos directos (sin pasar por el selector)

```bash
consola_moodle --user --tmux       # Directo como www-data dentro de tmux
consola_moodle --user --no-tmux    # Directo como www-data en terminal actual
consola_moodle --root --tmux       # Directo como root en tmux (para upgrade_moodle.php)
consola_moodle --help-launcher     # Muestra todas las opciones del lanzador
```

---

## 6. Guía de los scripts institucionales

> **Regla de oro:** Todos los scripts destructivos o de actualización soportan **`--dry-run`** (simulación segura sin modificar datos). Ejecutá siempre `--dry-run` primero antes de pasar `--execute`.

### 6.1 `upgrade_moodle.php` — Actualización automática multi-salto
*Ejecutar en modo **root + tmux** (`consola_moodle --root --tmux` → Categoría `1` → `4) upgrade_moodle.php`).*

- Calcula automáticamente la cadena mínima de saltos oficiales (`2.x → 3.x → 4.x → 5.x → 5.3+ LTS`).
- **Auto-remediación inteligente:**
  - Instala PHP requerido y extensiones.
  - Actualiza **PostgreSQL** automáticamente: si el espacio libre en `/var/lib/postgresql` es ajustado (`< 1.6x` el cluster) o el cluster supera `5 GB`, utiliza **`pg_upgradecluster -m upgrade --link`** (hardlinks instantáneos con **~0 GB extra**) y regenera estadísticas con `vacuumdb --all --analyze-in-stages`.
  - Pone en cuarentena subdirectorios de plugins duplicados/inválidos sin `version.php` (ej. `public/enrol/enrol`) en `<backup-dir>/quarantined_invalid_plugin_dirs/`.
  - Limpia declaraciones obsoletas `FEATURE_GROUPMEMBERSONLY` en `mod_*/lib.php` (prohibidas en Moodle 5.x).
  - Migra automáticamente `analytics/predictionsprocessor` de `\mlbackend_php\processor` a `\mlbackend_python\processor` al saltar a Moodle 5.3+.
  - Configura **Apache2** para Moodle 5.1–5.3+ (`DocumentRoot .../public`, `FallbackResource /r.php`, `mod_rewrite` con `RewriteRule ^ /r.php [L]` y `$CFG->routerconfigured = true;` en `config.php`).
  - Limpieza profunda post-upgrade: purga temporales `editpdf` > 24 h, `temp/backup`, configura retención de logs (`--set-log-retention=365`) y ejecuta `VACUUM ANALYZE`.

**Ejemplo CLI (usando un disco con espacio libre para backups):**
```bash
# 1) Simulación
sudo php /var/www/html/moodle/admin/cli/upgrade_moodle.php \
  --moodle-root=/var/www/html/moodle --web-user=www-data --dry-run

# 2) Ejecución real en tmux
sudo php /var/www/html/moodle/admin/cli/upgrade_moodle.php \
  --moodle-root=/var/www/html/moodle --web-user=www-data \
  --backup-dir=/var/www/moodledata/moodle_upgrade_bak \
  --execute --tmux
```

---

### 6.2 `delete_inactive_users.php` — Eliminación y purga de usuarios
*Ejecutar como **usuario web (`www-data`)** (`consola_moodle --user --tmux` → Categoría `1` → `2) delete_inactive_users.php`).*

Protege obligatoriamente a **Site Admins**, **Gestores de sistema**, **invitado**, cuentas con **tokens de Web Services** y realiza re-verificación en vivo antes de llamar a `delete_user()`.

**4 criterios de selección soportados:**

| Criterio | Parámetro CLI | Qué selecciona |
| :--- | :--- | :--- |
| **Inactivos** *(defecto)* | `--years=2` (o `--months`, `--days`, `--cutoff-date`) | Usuarios que ingresaron alguna vez pero su último acceso es anterior a la fecha de corte. |
| **Inactivos + nunca ingresaron** | `--include-never-logged-in` | Los inactivos anteriores al corte **más** los que nunca ingresaron creados antes del corte. |
| **SOLO nunca ingresaron (con corte)** | `--only-never-logged-in` | **Únicamente** usuarios con `lastaccess/lastlogin/currentlogin = 0` creados antes de la fecha de corte. |
| **TODOS los nunca ingresados** | `--all-never-logged-in` | **Todos** los usuarios que nunca ingresaron, sin filtro de fecha de creación (avisa en `--dry-run` si hay cuentas de los últimos 30 días). |

**Ejemplos CLI:**
```bash
# Simulación: TODOS los que nunca ingresaron
sudo -u www-data php -d memory_limit=2G /var/www/html/moodle/admin/cli/delete_inactive_users.php \
  --dry-run --all-never-logged-in --exclude-category-managers --export-csv=/var/tmp/nunca_ingresaron.csv

# Ejecución real + purga profunda de moodledata + vaciado de trashdir (en tmux)
sudo -u www-data php -d memory_limit=2G /var/www/html/moodle/admin/cli/delete_inactive_users.php \
  --execute --only-never-logged-in --cutoff-date=2025-01-01 \
  --exclude-category-managers --resume-file=/var/tmp/del_users.jsonl --empty-trash --tmux
```

---

### 6.3 `reset_category_courses.php` — Reinicio masivo de cursos por categoría
*Ejecutar como **usuario web (`www-data`)**.*

Reinicia todos los cursos de una categoría (y opcionalmente subcategorías), limpiando matrículas, entregas, foros, calificaciones, archivos residuales (`assignsubmission_file`, `assignfeedback_editpdf`, `assignfeedback_editpdfplus`, `assignfeedback_file`) vía File API oficial y papelera `tool_recyclebin`, **sin tocar nunca los materiales del docente**.

```bash
# Simulación
sudo -u www-data php -d memory_limit=2G /var/www/html/moodle/admin/cli/reset_category_courses.php \
  --categoryid=12 --include-subcategories --dry-run

# Ejecución real en tmux con reanudación
sudo -u www-data php -d memory_limit=2G /var/www/html/moodle/admin/cli/reset_category_courses.php \
  --categoryid=12 --include-subcategories --resume-file=/var/tmp/reset_cat12.jsonl --empty-trash --tmux
```

---

### 6.4 `anonymize_users.php` — Anonimización para entornos de prueba
*Ejecutar como **usuario web (`www-data`)** únicamente en entornos de **desarrollo/testing**.*

Reemplaza `username` y `email` por valores anonimizados determinísticos protegiendo Site Admins y gestores del sistema.

```bash
sudo -u www-data php /var/www/html/moodle/admin/cli/anonymize_users.php --dry-run
```

---

### 6.5 `maintain_server_storage.php` — Mantenimiento de VM, `logrotate` de cron y retención de backups (`v4.8`)
*Ejecutar como **`root`** (`consola_moodle --root` → Categoría `1` → `5) maintain_server_storage.php`).*

Módulo seguro, idempotente y **100% no destructivo por defecto (`--dry-run`)**:
- **Logrotate de cron:** auto-detecta el log desde `crontab -u www-data -l` (fallback `/log/campus_cron.txt`), respalda la regla previa y genera `/etc/logrotate.d/campus_cron` con `su www-data www-data`, `daily`, `rotate 7`, `compress`, `delaycompress`, `copytruncate`, validando con `logrotate -d`.
- **Caches y temporales:** ejecuta `purge_caches.php` como usuario web, audita cron (`checks.php --filter=tool_task_cronrunning`) y, solo con `--include-moodledata-temp`, purga archivos antiguos (`> --temp-days`, defecto 7 d) en `moodledata/temp` y `trashdir` (**bloqueo estricto sobre `filedir`**).
- **Retención de backups (`/BACKUP/DB` y `moodle-upgrade-*`):** verifica integridad con `pg_restore -l` antes de rotar excedentes (conserva los últimos `--keep-backups=7` íntegros; si 0 pasan verificación, bloquea cualquier borrado), resguarda siempre `preserved_custom_cli/` en `--archive-dir` (`/root/preserved_custom_cli_<fecha>`) y exige confirmación doble (`--apply --yes-delete-backups`).
- **Auditoría:** compara espacio libre (`df`) antes/después, emite tabla resumen y guarda log en `/var/tmp/moodle_storage_audit_<fecha>.log`.

```bash
# 1) Simulación completa (no modifica ni borra nada)
sudo php /var/www/html/moodle/admin/cli/maintain_server_storage.php --dry-run

# 2) Aplicar logrotate + purgar caches sin borrar backups
sudo php /var/www/html/moodle/admin/cli/maintain_server_storage.php --apply

# 3) Limpieza completa tras validar un upgrade (conservando 7 backups íntegros)
sudo php /var/www/html/moodle/admin/cli/maintain_server_storage.php \
  --apply --yes-delete-backups --include-moodledata-temp --keep-backups=7
```

---

## 7. Seguridad y buenas prácticas

- **Nunca borres archivos manualmente dentro de `moodledata/filedir/`:** Moodle deduplica por `contenthash`. Todos los scripts de esta suite purgan exclusivamente mediante la **File API oficial (`stored_file::delete()`)** con paginación por clave (`id > :lastid`, lotes de `5.000`).
- **Rutas de exportación CSV (`--export-csv`):** Guardá siempre los CSV fuera del directorio web (ej. `/var/tmp/inactivos.csv`) para no exponer PII públicamente.
- **No confundir `admin/cli/upgrade.php` con `upgrade_moodle.php`:**
  - `admin/cli/upgrade.php` (Categoría 6 — Moodle core) **solo** actualiza la base de datos sobre el código que ya está en disco.
  - `upgrade_moodle.php` (Categoría 1 — Institucional) descarga la nueva versión de Moodle, migra plugins, actualiza SO/PHP/BD/Apache2 y ejecuta `upgrade.php`.

---

## 8. Solución de problemas frecuentes

| Síntoma | Causa y solución |
| :--- | :--- |
| *"Ejecutelo con el usuario del servidor web... o pase --allow-root"* | Abriste la consola en modo `root` y lanzaste un script de mantenimiento (`delete_inactive_users.php`, etc.). Salí y ejecutá `consola_moodle` eligiendo **`[1] Usuario web (www-data)`**. |
| `Could not open input file: .../public/admin/cli/...` | En Moodle 5.1+, `public/` solo aloja scripts web; **`admin/cli/` permanece en la raíz `/var/www/html/moodle/admin/cli/`**. |
| `PHP Warning: include(): Failed opening '.../public/enrol/enrol/version.php'` | Quedó una copia anidada de una versión vieja sin `version.php`. `upgrade_moodle.php` (`v4.2-beta`) la detecta y mueve automáticamente a cuarentena fuera del webroot. |
| `Class "\mlbackend_php\processor" not found` al pasar a Moodle 5.3 | Moodle 5.3 eliminó `mlbackend_php`. `upgrade_moodle.php` (`v4.2-beta`) lo migra automáticamente a `\mlbackend_python\processor`. |
| `core_router: ERROR (404 en exampleshimroute2.php)` | Faltaba `mod_rewrite` + `RewriteRule ^ /r.php [L]` o `$CFG->routerconfigured = true;`. `upgrade_moodle.php` (`v4.2-beta`) lo configura automáticamente en Apache2 y `config.php`. |
| `No queda espacio en el dispositivo` durante `pg_upgradecluster` | `pg_upgradecluster` por defecto duplica el cluster en disco. `upgrade_moodle.php` (`v4.2-beta`+) detecta el espacio libre y cambia automáticamente a `pg_upgradecluster -m upgrade --link`. |
| `No se pudo verificar la version del servidor de BD 'mariadb'` (`conexion PHP BD fallo`) | El PHP CLI inicial no tenía `mysqli` y la re-verificación reusaba el PHP viejo. Desde **`v4.3`**, `upgrade_moodle.php` agrega fallbacks `PDO`, `mariadb`/`mysql` CLI (con `--defaults-extra-file` seguro) y `mariadbd --version`, y usa el PHP remediado para la re-verificación. |
| `pg_dump: permission denied` / `LOCK TABLE ... IN ACCESS SHARE MODE` | Existen tablas personalizadas (ej. `unm_*`) cuyo dueño es `postgres` y no `$CFG->dbuser`. Desde **`v4.4`**, `upgrade_moodle.php` reintenta automáticamente el respaldo ejecutando `pg_dump` como usuario `postgres` en PostgreSQL local cuando corre como `root` (sin problemas de permisos de directorio). |
| Al elegir categoría `1` en `consola_moodle` vuelve al prompt (`[exited]`) | El `php` por defecto del sistema apuntaba a PHP 8.5 o a un binario sin extensión `mbstring`, provocando `Call to undefined function mb_strimwidth()`. Desde **`v4.5`**, todos los scripts usan helpers seguros con fallback nativo y `consola_moodle` selecciona automáticamente un binario PHP compatible (`php8.3`/`php8.4`/`php8.2` con `mbstring`). |
| HTTP 500 `Call to undefined method Composer\InstalledVersions::getAllRawData()` o falta Composer en Moodle 5.1–5.3+ | El paquete `apt install composer` instala una versión obsoleta (2.0.9) incompatible con Moodle 5.3, o `vendor/` quedó con permisos `root:root`. Desde **`v4.6`**, `upgrade_moodle.php` instala/verifica **Composer oficial ≥ 2.7** (con firma SHA-384) en `/usr/local/bin/composer`, respalda `vendor/` antes de reconstruir como usuario web (`--no-dev --classmap-authoritative`) y valida `Composer\InstalledVersions::getAllRawData()`. |
| `PHP Parse error: syntax error, unexpected '\|'` en `[4/4] Validando sintaxis PHP` en servidores con PHP 7.x por defecto | Servidores legacy con `/usr/bin/php` apuntando a PHP 7.4 fallaban con sintaxis PHP 8.0+ (`union types` / `match`). Desde **`v4.7`**, toda la suite es compatible sintácticamente con **PHP 7.4+** (incluye polyfills de `str_contains`/`str_starts_with`/`str_ends_with`) y el instalador prioriza `php8.3`/`php8.2`/`php8.4`/`php8.1` al ejecutar `php -l`. |

---

## 9. Cómo publicar una nueva versión en GitHub

Para que todos tus servidores con `consola_moodle` detecten y ofrezcan automáticamente una nueva versión:

1. Actualizá `$suiteVersion` en `build_installer.ps1` (y `SUITE_VERSION` en `consola_moodle`).
2. Compilá los artefactos en Windows:
   ```powershell
   powershell -ExecutionPolicy Bypass -File .\build_installer.ps1
   ```
   Esto regenera `VERSION`, `install_moodle_cli_suite.sh`, `install_moodle_cli_suite_v<ver>.sh` y los `.zip` con su SHA-256 actualizado.
3. Subí los cambios a la rama `main` de <https://github.com/luis-tuculet/consola_moodle>:
   ```bash
   git add VERSION README.md consola_moodle *.php build_installer.ps1 install_moodle_cli_suite.sh
   git commit -m "Release v<version>"
   git push origin main
   ```

A partir de ese momento, cualquier servidor donde corras `consola_moodle` detectará la nueva versión al iniciar y te preguntará si deseás descargarla e instalarla.
