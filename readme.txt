===============================================================================
  MOODLE 5.x (5.0 - 5.3+ LTS) - SUITE DE SCRIPTS CLI DE ADMINISTRACION [v2beta]
  Desarrollado por la Dirección de Entornos Virtuales de la Universidad Nacional de Moreno
===============================================================================

Novedades v2beta (Limpieza Profunda e Instalador/Actualizador Autocontenido):
  - Instalador/actualizador unico: install_moodle_cli_suite_v2beta.sh
    Detecta automaticamente instalaciones previas, respalda la version anterior
    en /tmp/unm_moodle_suite_prev_<fecha>/, actualiza todos los scripts y el
    comando global /usr/local/bin/consola_moodle y valida sintaxis (php -l / bash -n).
  - delete_inactive_users.php (v2beta): limpieza profunda via File API oficial
    (archivos residuales de usuario + TPs/adjuntos en cursos de usuarios eliminados,
    soporte --include-already-deleted-files, --keep-course-submissions, --empty-trash
    y depuracion de sesiones/tokens huerfanos).
  - reset_category_courses.php (v2beta): limpieza profunda post-reinicio via File API
    (residuales de assignfeedback_editpdf / editpdfplus / assignsubmission_file en los
    cursos reiniciados, papelera tool_recyclebin, basura temporal tmp_jpg_to_pdf >24h,
    moodledata/temp/backup >24h y alerta si el cron de editpdfplus sigue activo).
  - upgrade_moodle.php (v2beta): auditoria y remediacion de plugins redundantes u
    obsoletos (ej. assignfeedback_editpdfplus con --remove-obsolete-plugins), purga
    de temporales editpdf (>24h) y temp/backup (>24h), configuracion automatica de
    retencion de logs/historial (--set-log-retention=365) y VACUUM ANALYZE en PostgreSQL.

Compatibilidad verificada:
  - Moodle 5.0, 5.1, 5.2, 5.3+ LTS (incluyendo arquitectura con directorio /public)
  - PHP 8.2 / 8.3 / 8.4+ (CLI, con extensiones openssl y phar para empaquetado firmado)
  - Bases de datos: PostgreSQL (pgsql) y MySQL / MariaDB (mysqli / mariadb)
  - Linux: Debian/Ubuntu (usuario web: www-data) y RHEL/Rocky/AlmaLinux (apache)

-------------------------------------------------------------------------------
1. CONTENIDO DEL PAQUETE
-------------------------------------------------------------------------------

1) moodle_cli_console.php
   Consola interactiva de administracion CLI. Agrupa los scripts propios y los
   31 scripts oficiales de Moodle 5.x (/admin/cli), con busqueda rapida (/),
   asistentes guiados interactivos, comprobacion de sintaxis (php -l), historial
   de auditoria sanitizado (h) y gestor integrado de sesiones tmux (t).
   Autodescubre automaticamente cualquier script nuevo colocado en admin/cli/
   o admin/cli/custom/ que contenga define('CLI_SCRIPT', true).
   Funciona tanto con scripts sueltos como embebida dentro de moodle_unm_tools.phar.

2) reset_category_courses.php
   Reinicia masivamente todos los cursos de una categoria y sus subcategorias
   (disenado para ~900 cursos, ~16.000 usuarios y ~1,5 TB de contenidos).
   - Seleccion de categoria raiz completa o subcategorias especificas.
   - Control de desmatriculacion de usuarios y grupos/agrupamientos
     (vaciar miembros, eliminar grupos/agrupamientos o conservar todo).
   - Sin limites de tiempo (core_php_time_limit::raise(0)), liberacion de RAM
     y buffers de logstore por curso, barra de progreso, lotes (--limit),
     reanudacion (--resume-file) y lanzamiento integrado en tmux (--tmux).

3) delete_inactive_users.php
   Elimina usuarios inactivos mediante la API oficial (\core\user::delete_user()
   en Moodle 5.3+ / delete_user() en 5.0-5.2), protegiendo obligatoriamente a:
   - Todos los Administradores del Sitio ($CFG->siteadmins, cualquier auth).
   - Todos los usuarios con perfil de sistema de Gestor (CONTEXT_SYSTEM).
   - Usuario invitado, cuentas con tokens activos de Web Services y cuentas
     recien creadas que aun no ingresaron.
   Soporta corte por anos (--years), meses (--months), dias (--days) o fecha
   exacta (--cutoff-date), exportacion CSV previa (--export-csv), lotes y tmux.

4) anonymize_users.php
   Uso exclusivo en entornos de DESARROLLO / PRUEBAS / MIGRACION.
   Reemplaza masivamente username y email de todos los usuarios (protegiendo a
   todos los Administradores del Sitio y al invitado) usando por defecto el
   dominio no enrutable RFC 2606 'example.invalid' (mail1@example.invalid,
   mail2@example.invalid...), fijando emailstop=1 y limpiando preferencias
   'newemail' para evitar fugas de correos de notificacion.
   Incluye prevencion de colisiones UNIQUE, exportacion de mapeo CSV y tmux.

5) upgrade_moodle.php
   Orquestador automatizado de actualizacion de Moodle (2.x / 3.x / 4.x / 5.x
   hasta la ultima version estable disponible, ej. Moodle 5.3 LTS):
   - Actualiza previamente plugins propios (manifiesto Git/local o .git local)
     y de terceros (API oficial download.moodle.org/api/1.3 con MD5 y anti Zip-Slip).
   - Preserva config.php (respaldo + ajustes para 5.1+), preserva moodledata
     intacto y realiza backup de BD antes de cada salto + scripts rollback_*.sh.
   - Ejecuta saltos intermedios oficiales de forma desatendida (--php-map).
   - Genera .htaccess endurecido en raiz (-> /public), public/.htaccess (r.php)
     y plantillas Apache/Nginx para migraciones desde versiones < 5.1.

6) build_signed_phar.php
   Compilador que empaqueta los 5 scripts en un unico ejecutable
   'moodle_unm_tools.phar' firmado criptograficamente con OpenSSL RSA-2048
   ('moodle_unm_tools.phar.pubkey'). Si alguien altera aunque sea 1 byte del
   archivo .phar (incluida la marca institucional), PHP rechaza ejecutarlo.

7) readme.txt
   Esta guia de instalacion, firma PHAR y uso.

-------------------------------------------------------------------------------
2. MARCA DE AGUA INSTITUCIONAL, PIE FIJO Y PROTECCION DE INTEGRIDAD
-------------------------------------------------------------------------------

Todos los scripts incorporan de serie:
  - Pie de pantalla fijo en todo momento (ANSI DECSTBM): reserva la ultima fila
    del terminal en barra institucional azul y confina el scroll al area superior
    (filas 1..N-1), redibujando automaticamente ante cambios de tamano (SIGWINCH)
    y restaurando limpiamente la terminal al salir o al lanzar subprocesos.
    En salidas con --json o pipes redirigidos no rompe el formato de datos.
  - Barra nativa de tmux: toda sesion tmux lanzada por los scripts configura
    status-right con la leyenda institucional de forma permanente.
  - Autoverificacion SHA-256 en ejecucion: valida que la constante
    UNM_DEV_WATERMARK coincida con su huella SHA-256 al iniciar y antes de
    ejecutar tareas principales; si fue alterada, aborta con codigo de salida 2.
  - Empaquetado PHAR firmado con OpenSSL RSA-2048 (ver seccion 4) e inmutabilidad
    opcional en disco Linux mediante chattr +i.

-------------------------------------------------------------------------------
3. REQUISITOS DEL SERVIDOR
-------------------------------------------------------------------------------

- PHP CLI 8.2+ (PHP 8.3+ y extension 'sodium' para Moodle 5.2 / 5.3+).
- Extensiones PHP 'openssl' y 'phar' (incluidas por defecto en Debian/Ubuntu/RHEL).
- tmux (muy recomendado para tareas largas):
    Debian/Ubuntu : sudo apt install tmux
    RHEL/Rocky    : sudo dnf install tmux
- Para upgrade_moodle.php:
    git, curl/php-curl, php-zip, pg_dump/pg_restore (PostgreSQL) o mysqldump.

-------------------------------------------------------------------------------
4. INSTALACION (MODALIDAD SCRIPTS SUELTOS O PHAR FIRMADO RSA-2048)
-------------------------------------------------------------------------------

NOTA MOODLE 5.0 y 5.1-5.3+:
  En Moodle 5.1+, el codigo web paso a <moodle_root>/public/, pero config.php
  y admin/cli/ permanecen en la RAIZ (<moodle_root>/admin/cli/).
  Ejemplo: /var/www/html/moodle/admin/cli/

Paso 1 - Subir el archivo ZIP al servidor (desde Windows PowerShell):
  scp moodle_5x_cli_scripts.zip usuario@tu-servidor:/tmp/

--- MODALIDAD A: COMPILAR Y DESPLEGAR PHAR FIRMADO (RECOMENDADO PARA INALTERABILIDAD) ---

1. Descomprimir en un directorio de compilacion seguro (fuera del webroot):
     mkdir -p /tmp/unm_build
     unzip -o /tmp/moodle_5x_cli_scripts.zip -d /tmp/unm_build
     cd /tmp/unm_build

2. Compilar y firmar moodle_unm_tools.phar con OpenSSL RSA-2048:
     php -d phar.readonly=0 build_signed_phar.php

   Esto genera:
     - moodle_unm_tools.phar         (ejecutable unico firmado con RSA-2048)
     - moodle_unm_tools.phar.pubkey  (clave publica para validacion nativa PHP)
     - unm_dev_private.pem           (clave privada 0600 — NO subir a produccion;
                                      resguardarla en una boveda institucional)

3. Instalar UNICAMENTE el .phar y el .phar.pubkey en <moodle_root>/admin/cli/:
     sudo cp moodle_unm_tools.phar moodle_unm_tools.phar.pubkey /var/www/html/moodle/admin/cli/
     sudo chown root:www-data /var/www/html/moodle/admin/cli/moodle_unm_tools.phar*
     sudo chmod 0750 /var/www/html/moodle/admin/cli/moodle_unm_tools.phar
     sudo chmod 0640 /var/www/html/moodle/admin/cli/moodle_unm_tools.phar.pubkey

4. (Opcional) Bloquear modificacion en disco incluso contra root accidental:
     sudo chattr +i /var/www/html/moodle/admin/cli/moodle_unm_tools.phar \
                    /var/www/html/moodle/admin/cli/moodle_unm_tools.phar.pubkey
   (Para actualizar el paquete en el futuro: quitar primero con 'sudo chattr -i ...')

5. Verificar firma y marca institucional:
     cd /var/www/html/moodle
     sudo -u www-data php admin/cli/moodle_unm_tools.phar --verify

6. Ejecutar cualquier herramienta desde el PHAR firmado:
     sudo -u www-data php admin/cli/moodle_unm_tools.phar console
     sudo -u www-data php -d memory_limit=2G admin/cli/moodle_unm_tools.phar reset --interactive
     sudo -u www-data php -d memory_limit=2G admin/cli/moodle_unm_tools.phar delete-users --years=2 --dry-run
     sudo -u www-data php -d memory_limit=2G admin/cli/moodle_unm_tools.phar anonymize --dry-run
     sudo php admin/cli/moodle_unm_tools.phar upgrade --moodle-root=/var/www/html/moodle --dry-run

--- MODALIDAD B: INSTALACION DE SCRIPTS .PHP INDIVIDUALES ---

1. Descomprimir en <moodle_root>/admin/cli/:
     sudo unzip -o /tmp/moodle_5x_cli_scripts.zip \
       moodle_cli_console.php reset_category_courses.php delete_inactive_users.php \
       anonymize_users.php upgrade_moodle.php -d /var/www/html/moodle/admin/cli/
     sudo chown root:www-data /var/www/html/moodle/admin/cli/{moodle_cli_console,reset_category_courses,delete_inactive_users,anonymize_users,upgrade_moodle}.php
     sudo chmod 0750 /var/www/html/moodle/admin/cli/{moodle_cli_console,reset_category_courses,delete_inactive_users,anonymize_users,upgrade_moodle}.php

2. Verificar sintaxis PHP de todos los scripts:
     cd /var/www/html/moodle
     for f in moodle_cli_console reset_category_courses delete_inactive_users anonymize_users upgrade_moodle; do
       sudo -u www-data php -l "admin/cli/${f}.php"
     done

3. (Opcional) Inmutabilidad en disco Linux (ext4/xfs):
     sudo chattr +i /var/www/html/moodle/admin/cli/{moodle_cli_console,reset_category_courses,delete_inactive_users,anonymize_users,upgrade_moodle}.php

-------------------------------------------------------------------------------
5. FORMA DE USO DETALLADA
-------------------------------------------------------------------------------

IMPORTANTE SOBRE USUARIO DE EJECUCION:
  - moodle_cli_console.php, reset_category_courses.php, delete_inactive_users.php
    y anonymize_users.php DEBEN ejecutarse SIEMPRE con el usuario del servidor
    web (sudo -u www-data / sudo -u apache), nunca como root, para no corromper
    permisos en moodledata.
  - upgrade_moodle.php debe ejecutarse con permiso de escritura sobre la carpeta
    padre de Moodle (ej. sudo php admin/cli/upgrade_moodle.php --web-user=www-data);
    el propio script delega automaticamente las operaciones de Moodle a www-data.

--- A) CONSOLA INTERACTIVA (FORMA MAS COMODA) ---
  cd /var/www/html/moodle
  sudo -u www-data php admin/cli/moodle_cli_console.php
  # O con el PHAR firmado:
  sudo -u www-data php admin/cli/moodle_unm_tools.phar console
  # O abrir la consola entera dentro de tmux:
  sudo -u www-data php admin/cli/moodle_cli_console.php --tmux --tmux-session=moodle-admin

  Dentro de la consola:
    - Opcion 1: Scripts Personalizados (todos los asistentes guiados)
    - Opciones 2-6: Todos los scripts oficiales de Moodle 5.x (/admin/cli)
    - '/' : Buscar cualquier script por nombre o descripcion
    - 't' : Gestor de sesiones tmux (ver ultimas 40 lineas, adjuntar, cerrar)
    - 'r' : Recargar catalogo tras agregar nuevos scripts
    - 'h' : Historial de ejecuciones de la sesion

--- B) REINICIO MASIVO DE CURSOS (reset_category_courses.php) ---
  # Modo interactivo (pide ID de categoria, subcategorias, usuarios y grupos):
  sudo -u www-data php -d memory_limit=2G admin/cli/reset_category_courses.php --interactive

  # Ver arbol de subcategorias y conteo de cursos sin modificar nada:
  sudo -u www-data php admin/cli/reset_category_courses.php --categoryid=15 --list-subcategories

  # Simulacion (--dry-run):
  sudo -u www-data php -d memory_limit=2G admin/cli/reset_category_courses.php \
    --categoryid=15 --dry-run

  # Ejecucion real en tmux (todo el arbol o solo --subcategoryids=21,24):
  sudo -u www-data php -d memory_limit=2G admin/cli/reset_category_courses.php \
    --categoryid=15 --execute --resume-file=/var/tmp/reset_cat15.jsonl --tmux

--- C) ELIMINACION DE USUARIOS INACTIVOS (delete_inactive_users.php) ---
  # Simulacion + exportacion CSV de candidatos:
  sudo -u www-data php -d memory_limit=2G admin/cli/delete_inactive_users.php \
    --years=2 --dry-run --export-csv=/var/tmp/candidatos_inactivos.csv

  # Otras unidades de tiempo admitidas: --months=18 | --days=730 | --cutoff-date=2024-01-01
  # Ejecucion real en tmux:
  sudo -u www-data php -d memory_limit=2G admin/cli/delete_inactive_users.php \
    --years=2 --execute --resume-file=/var/tmp/del_users.jsonl --tmux

--- D) ANONIMIZACION DE USUARIOS EN PRUEBAS (anonymize_users.php) ---
  # Recomendado agregar primero en config.php del entorno de pruebas:
  #   $CFG->noemailever = true;

  # Simulacion + vista previa:
  sudo -u www-data php -d memory_limit=2G admin/cli/anonymize_users.php \
    --dry-run --export-map=/var/tmp/preview_mapeo.csv

  # Ejecucion real en tmux (dominio RFC 2606 seguro por defecto: example.invalid):
  sudo -u www-data php -d memory_limit=2G admin/cli/anonymize_users.php \
    --execute --username-prefix=usuario --email-prefix=mail \
    --email-domain=example.invalid --export-map=/var/tmp/mapeo_real.csv --tmux

--- E) ACTUALIZACION AUTOMATICA DE MOODLE (upgrade_moodle.php) ---
  # 1. Simulacion y auditoria completa (versiones, PHP, plugins, espacio):
  sudo php /var/www/html/moodle/admin/cli/upgrade_moodle.php \
    --moodle-root=/var/www/html/moodle --web-user=www-data --dry-run

  # 2. Actualizacion real desatendida en tmux (pausar cron antes):
  sudo systemctl stop cron
  sudo php /var/www/html/moodle/admin/cli/upgrade_moodle.php \
    --moodle-root=/var/www/html/moodle --web-user=www-data \
    --backup-dir=/var/backups/moodle-upgrade --execute --tmux

  # 2b. En --execute ejecutado con sudo/root, la auto-remediacion de pre-flight
  #     (SO, herramientas, PHP/extensiones, max_input_vars=5000 y BD local
  #     PostgreSQL/MariaDB/MySQL) se activa automaticamente ante requisitos
  #     incumplidos (use --no-auto-fix-preflight para desactivarla).
  #     Incluye spinner animado + temporizador en tiempo real durante descargas,
  #     dumps de BD, copias y migraciones largas.
  sudo php /var/www/html/moodle/admin/cli/upgrade_moodle.php \
    --moodle-root=/var/www/html/moodle --web-user=www-data \
    --execute --tmux
  # (Si el SO esta en EOL, ej. Ubuntu 20.04, agregue --allow-os-upgrade si
  #  necesita ejecutar do-release-upgrade LTS; saldra con codigo 10 pidiendo
  #  'sudo reboot' antes de continuar con la actualizacion de Moodle.)
  #
  # NOTA DE REANUDACION AUTOMATICA: Si una corrida previa quedo trunca con el
  # codigo en disco ya en la rama destino (ej. 5.3.1+) pero la BD aun pendiente,
  # volver a ejecutar upgrade_moodle.php lo detecta automaticamente y ofrece
  # continuar in-place sin re-descargar el core ni exigir --force-same-branch.

  # 3. Al terminar (especialmente migrando a 5.1+/5.3+):
  sudo systemctl reload php8.3-fpm apache2
  sudo systemctl start cron

  # Ejemplo de archivo manifiesto para plugins propios (--custom-plugins-file):
  #   local_miplugin|https://git.institucion.edu/moodle/local_miplugin.git|main
  #   theme_institucional|/srv/plugins/theme_institucional|-

-------------------------------------------------------------------------------
6. ATAJOS ESENCIALES DE TMUX
-------------------------------------------------------------------------------

- Despegar de una sesion sin detener el proceso : Ctrl+B, soltar, luego D
- Cerrar un panel finalizado ("Pane is dead")   : Ctrl+B, soltar, X, luego Y
- Listar sesiones activas de www-data           : sudo -u www-data tmux ls
- Reconectarse tras corte de SSH                : sudo -u www-data tmux attach -t NOMBRE
- Listar sesiones creadas por sudo/root         : sudo tmux ls

-------------------------------------------------------------------------------
7. BUENAS PRACTICAS EN PRODUCCION
-------------------------------------------------------------------------------

1. Realice siempre un respaldo completo de la base de datos antes de ejecutar
   cualquier operacion --execute.
2. Ejecute siempre primero --dry-run y revise el resumen antes de mutar datos.
3. Active el modo mantenimiento y pause cron durante operaciones masivas:
     sudo -u www-data php admin/cli/maintenance.php --enable
     sudo systemctl stop cron
4. Al finalizar reinicios o borrados masivos, drene tareas ad-hoc y reactive:
     sudo -u www-data php admin/cli/adhoc_task.php --execute
     sudo systemctl start cron
     sudo -u www-data php admin/cli/maintenance.php --disable
5. Espacio en disco (1,5 TB): al reiniciar cursos o borrar usuarios, Moodle
   mueve archivos huerfanos a moodledata/trashdir; el espacio fisico se libera
   cuando corre \core\task\file_trash_cleanup_task tras $CFG->filescleanupperiod
   (4 dias por defecto).
6. Para agregar nuevos scripts propios a la consola en el futuro, guardelos en
   <moodle_root>/admin/cli/ o <moodle_root>/admin/cli/custom/ con
   define('CLI_SCRIPT', true); y presione 'r' en moodle_cli_console.php.
