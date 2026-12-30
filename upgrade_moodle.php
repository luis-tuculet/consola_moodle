#!/usr/bin/env php
<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Orquestador CLI de actualizacion automatizada de Moodle (2.x / 3.x / 4.x / 5.x -> ultima estable 5.3+ LTS).
 *
 * Ubicacion recomendada:
 *  - <moodle_root>/admin/cli/upgrade_moodle.php  (o fuera del webroot usando --moodle-root=RUTA)
 *
 * Capacidades principales:
 *  1. Actualiza todos los plugins propios (manifiesto Git/local o repos .git locales) y de terceros
 *     (API oficial download.moodle.org/api/1.3/updates.php con verificacion MD5 y proteccion Zip-Slip)
 *     ANTES de iniciar la actualizacion de core y en cada salto de version.
 *  2. Preserva config.php (respaldandolo y ajustandolo automaticamente para Moodle 5.1+ si hace falta),
 *     preserva integramente moodledata (~1,5 TB sin borrar/mover filedir), respalda la BD antes de cada
 *     salto (pg_dump -Fc / mysqldump sin exponer claves en ps) y genera scripts de rollback automaticos.
 *  3. Calcula y ejecuta de forma desatendida todos los saltos oficiales necesarios (2.2 -> 2.7 -> 3.1 ->
 *     3.5 -> 3.9 -> 4.1 -> 4.5 -> 5.3 LTS) con soporte --php-map para entornos multi-PHP y --tmux.
 *  4. Al actualizar desde versiones previas (< 5.1) hacia 5.1+, genera .htaccess endurecido en la raiz
 *     (bloqueando config.php, vendor/, .git/, admin/cli/ y reescribiendo transparentemente hacia public/)
 *     mas public/.htaccess (router r.php) y plantillas Apache/Nginx listas para DocumentRoot /public.
 *
 * @package    core
 * @subpackage cli
 * @copyright  Universidad Nacional de Moreno - Direccion de Entornos Virtuales
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
    }
    exit("Acceso denegado: este script solo puede ejecutarse desde CLI.\n");
}

// =============================================================================
// Marca de agua institucional inalterable, pie fijo ANSI (DECSTBM) y soporte PHAR.
// =============================================================================
if (!defined('UNM_DEV_WATERMARK')) {
    define('UNM_DEV_WATERMARK', 'Desarrollado por la Dirección de Entornos Virtuales de la Universidad Nacional de Moreno');
}
if (!defined('UNM_DEV_WATERMARK_SHA256')) {
    define('UNM_DEV_WATERMARK_SHA256', '8ae2508807b0d0f925c3dd5172fe7911ccb90df6996f2d54ec08542c6ab8cbf8');
}
// Compatibilidad PHP 7.4+ (servidores legacy previos a migracion hacia Moodle 5.x).
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool {
        return $needle === '' || substr($haystack, -strlen($needle)) === $needle;
    }
}
if (!function_exists('unm_verify_watermark_integrity')) {
    function unm_verify_watermark_integrity(): void {
        if (
            !defined('UNM_DEV_WATERMARK') ||
            !defined('UNM_DEV_WATERMARK_SHA256') ||
            !hash_equals(UNM_DEV_WATERMARK_SHA256, hash('sha256', (string)UNM_DEV_WATERMARK))
        ) {
            fwrite(STDERR, "Error de integridad: la marca institucional de la Direccion de Entornos Virtuales (UNM) fue alterada." . PHP_EOL);
            exit(2);
        }
    }
}
if (!function_exists('unm_script_base_dir')) {
    function unm_script_base_dir(string $fallbackdir): string {
        if (class_exists('Phar')) {
            $pharpath = Phar::running(false);
            if ($pharpath !== '') {
                return dirname($pharpath);
            }
        }
        return $fallbackdir;
    }
}
if (!function_exists('unm_is_interactive_tty')) {
    function unm_is_interactive_tty(): bool {
        $term = getenv('TERM');
        if ($term !== false && strtolower(trim($term)) === 'dumb') {
            return false;
        }
        if (function_exists('stream_isatty')) {
            return @stream_isatty(STDOUT);
        }
        if (function_exists('posix_isatty')) {
            return @posix_isatty(STDOUT);
        }
        return false;
    }
}
if (!function_exists('unm_get_terminal_size')) {
    function unm_get_terminal_size(): array {
        $rows = 0;
        $cols = 0;
        if (DIRECTORY_SEPARATOR === '/' && function_exists('proc_open')) {
            $pipes = [];
            $proc = @proc_open(['stty', 'size'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (is_resource($proc)) {
                $out = is_resource($pipes[1]) ? (string)stream_get_contents($pipes[1]) : '';
                foreach ($pipes as $p) {
                    if (is_resource($p)) {
                        fclose($p);
                    }
                }
                if (proc_close($proc) === 0 && preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $out, $m)) {
                    $rows = (int)$m[1];
                    $cols = (int)$m[2];
                }
            }
        }
        if ($rows <= 0) {
            $envlines = getenv('LINES');
            $rows = ($envlines !== false && ctype_digit($envlines)) ? (int)$envlines : 24;
        }
        if ($cols <= 0) {
            $envcols = getenv('COLUMNS');
            $cols = ($envcols !== false && ctype_digit($envcols)) ? (int)$envcols : 80;
        }
        return [max(5, $rows), max(20, $cols)];
    }
}
if (!function_exists('unm_utf8_len')) {
    function unm_utf8_len(string $text): int {
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }
        return strlen((string)preg_replace('/[\x80-\xBF]/', '', $text));
    }
}
if (!function_exists('unm_utf8_truncate')) {
    function unm_utf8_truncate(string $text, int $maxcols): string {
        if ($maxcols <= 0) {
            return '';
        }
        if (unm_utf8_len($text) <= $maxcols) {
            return $text;
        }
        $cut = max(1, $maxcols - 3);
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $cut, 'UTF-8') . ($maxcols >= 4 ? '...' : '');
        }
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return substr($text, 0, $cut);
        }
        return implode('', array_slice($chars, 0, $cut)) . ($maxcols >= 4 ? '...' : '');
    }
}
if (!function_exists('unm_sticky_footer_state')) {
    function unm_sticky_footer_state(?array $update = null): array {
        static $state = ['active' => false, 'rows' => 24, 'cols' => 80, 'shutdown_registered' => false];
        if ($update !== null) {
            $state = array_merge($state, $update);
        }
        return $state;
    }
}
if (!function_exists('unm_draw_sticky_footer')) {
    function unm_draw_sticky_footer(bool $resetregion = false): void {
        $st = unm_sticky_footer_state();
        if (empty($st['active'])) {
            return;
        }
        [$rows, $cols] = unm_get_terminal_size();
        if ($rows < 6 || $cols < 40) {
            return;
        }
        $scrollbottom = $rows - 1;
        $label = unm_utf8_truncate(' ' . UNM_DEV_WATERMARK . ' ', $cols);
        $len = unm_utf8_len($label);
        $padleft = (int)floor(max(0, $cols - $len) / 2);
        $padright = max(0, $cols - $len - $padleft);
        $bar = str_repeat(' ', $padleft) . $label . str_repeat(' ', $padright);
        unm_sticky_footer_state(['rows' => $rows, 'cols' => $cols]);
        $seq = "\0337";
        if ($resetregion) {
            $seq .= "\033[1;{$scrollbottom}r";
        }
        $seq .= "\033[{$rows};1H\033[?7l\033[44;97;1m{$bar}\033[0m\033[?7h\0338";
        @fwrite(STDOUT, $seq);
        if (function_exists('fflush')) {
            @fflush(STDOUT);
        }
    }
}
if (!function_exists('unm_restore_sticky_footer')) {
    function unm_restore_sticky_footer(bool $clearline = false): void {
        $st = unm_sticky_footer_state();
        if (empty($st['active'])) {
            return;
        }
        $rows = (int)($st['rows'] ?? 24);
        unm_sticky_footer_state(['active' => false]);
        if ($clearline) {
            @fwrite(STDOUT, "\033[r\033[{$rows};1H\033[2K\033[" . max(1, $rows - 1) . ";1H");
        } else {
            @fwrite(STDOUT, "\033[r\033[{$rows};1H\n");
        }
        if (function_exists('fflush')) {
            @fflush(STDOUT);
        }
    }
}
if (!function_exists('unm_init_sticky_footer')) {
    function unm_init_sticky_footer(bool $enabled = true, bool $allowplain = true): void {
        unm_verify_watermark_integrity();
        if (!$enabled) {
            return;
        }
        if (getenv('TMUX') !== false && getenv('TMUX') !== '' && getenv('UNM_TMUX_BRANDED') === '1') {
            return;
        }
        if (!unm_is_interactive_tty()) {
            if ($allowplain) {
                @fwrite(STDOUT, '[' . UNM_DEV_WATERMARK . ']' . PHP_EOL);
            }
            return;
        }
        [$rows, $cols] = unm_get_terminal_size();
        if ($rows < 6 || $cols < 40) {
            if ($allowplain) {
                @fwrite(STDOUT, '[' . UNM_DEV_WATERMARK . ']' . PHP_EOL);
            }
            return;
        }
        $scrollbottom = $rows - 1;
        $st = unm_sticky_footer_state(['active' => true, 'rows' => $rows, 'cols' => $cols]);
        @fwrite(STDOUT, "\n\033[1;{$scrollbottom}r\033[{$scrollbottom};1H");
        unm_draw_sticky_footer(false);
        if (function_exists('pcntl_signal') && defined('SIGWINCH')) {
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
            }
            @pcntl_signal(SIGWINCH, static function (): void {
                unm_draw_sticky_footer(true);
            });
        }
        if (empty($st['shutdown_registered'])) {
            unm_sticky_footer_state(['shutdown_registered' => true]);
            register_shutdown_function(static function (): void {
                unm_restore_sticky_footer(false);
            });
        }
    }
}
if (!function_exists('unm_tmux_branding_args')) {
    function unm_tmux_branding_args(string $sessionname): array {
        unm_verify_watermark_integrity();
        return [
            ';', 'set-environment', '-t', $sessionname, 'UNM_TMUX_BRANDED', '1',
            ';', 'set-option', '-t', $sessionname, 'status', 'on',
            ';', 'set-option', '-t', $sessionname, 'status-style', 'bg=colour24,fg=white,bold',
            ';', 'set-option', '-t', $sessionname, 'status-right-length', '100',
            ';', 'set-option', '-t', $sessionname, 'status-right', ' ' . UNM_DEV_WATERMARK . ' ',
        ];
    }
}
unm_verify_watermark_integrity();

// -----------------------------------------------------------------------------
// 1. Parseo y validacion de opciones CLI (autonomo, sin cargar lib/setup.php).
// -----------------------------------------------------------------------------
$opts = parse_upgrader_cli_options($argv);

if ($opts['help']) {
    print_upgrader_help();
    exit(0);
}

$isdryrun = $opts['dry_run'];
$isexecute = $opts['execute'];
if ($isdryrun && $isexecute) {
    fwrite(STDERR, "Error: No puede combinar --dry-run y --execute simultaneamente.\n");
    exit(2);
}
if (!$isdryrun && !$isexecute) {
    // Por seguridad, si no se indica --execute se ejecuta en modo simulacion (--dry-run).
    $isdryrun = true;
}

// Relanzar dentro de tmux si se solicito --tmux (antes de iniciar descargas/backups).
if ($opts['tmux'] || $opts['tmux_session'] !== null || $opts['tmux_detach']) {
    $sname = $opts['tmux_session'] ?? ('moodle-upgrade-' . date('Ymd-His'));
    relaunch_in_tmux($sname, $opts['tmux_detach'], $argv);
}

// Configuracion de salida en consola sin buffering.
while (ob_get_level() > 0) {
    ob_end_flush();
}
if (function_exists('ob_implicit_flush')) {
    ob_implicit_flush(true);
}
if (function_exists('set_time_limit')) {
    @set_time_limit(0);
}

// Activar pie de pantalla fijo institucional.
unm_init_sticky_footer(true, true);

$useinlinebar = !$opts['plain_progress'] && function_exists('stream_isatty') && stream_isatty(STDOUT);
$runts = date('Ymd_His');

// Si corremos dentro de tmux (remain-on-exit=on), mostrar aviso explicito al terminar para distinguir fin vs espera.
if (getenv('TMUX') !== false && getenv('TMUX') !== '') {
    register_shutdown_function(static function () use ($useinlinebar): void {
        finish_progress_bar($useinlinebar);
        fwrite(STDOUT, PHP_EOL . "[PROCESO FINALIZADO] Ya no hay tareas en ejecucion (tmux: Ctrl+B luego D para despegar, o Ctrl+B luego X y Y para cerrar)." . PHP_EOL);
        fflush(STDOUT);
    });
}

// -----------------------------------------------------------------------------
// 2. Localizar <moodle_root>, leer version.php y extraer $CFG de config.php.
// -----------------------------------------------------------------------------
$moodleroot = resolve_moodle_root($opts['moodle_root']);
if ($moodleroot === null) {
    fwrite(
        STDERR,
        "Error: No se pudo localizar la raiz de Moodle (config.php + version.php o public/version.php).\n" .
        "Indiquela explicitamente con --moodle-root=/var/www/html/moodle\n"
    );
    exit(2);
}

$parentdir = dirname($moodleroot);
$configpath = $moodleroot . DIRECTORY_SEPARATOR . 'config.php';
if (!is_readable($configpath)) {
    fwrite(STDERR, "Error: No se puede leer '{$configpath}'.\n");
    exit(2);
}

$currentver = read_moodle_version_static($moodleroot);
if ($currentver === null) {
    fwrite(STDERR, "Error: No se pudo leer version.php (ni public/version.php) en '{$moodleroot}'.\n");
    exit(2);
}

$phpmap = parse_php_map($opts['php_map']);
$currentphp = resolve_php_for_branch($currentver['major_minor'], $phpmap);

// Extraer $CFG de forma segura (sin ejecutar lib/setup.php).
[$cfg, $cfgerr] = extract_moodle_config_safe($configpath, $currentphp);
if ($cfgerr !== null || $cfg === null) {
    fwrite(STDERR, "Error al leer config.php de forma segura: {$cfgerr}\n");
    exit(2);
}

// Validar usuario OS vs usuario web para operaciones de FS y CLI de Moodle.
$euid = get_current_os_uid();
$webuser = $opts['web_user'];
$runsasroot = ($euid === 0);

// -----------------------------------------------------------------------------
// 3. Descubrir ultima version estable y calcular ruta de saltos obligatorios.
// -----------------------------------------------------------------------------
out_heading("Actualizador Automatico de Moodle v4.8 [" . ($isdryrun ? 'SIMULACION --dry-run' : 'EJECUCION REAL --execute') . "]");
out_line("Directorio Moodle      : {$moodleroot}");
out_line("Version instalada      : {$currentver['release']} (branch {$currentver['branch']} / version {$currentver['version']})");
out_line("Sitio (\$CFG->wwwroot)  : " . ($cfg['wwwroot'] ?? '(no definido)'));
out_line("Base de datos          : " . ($cfg['dbtype'] ?? '?') . " @ " . ($cfg['dbhost'] ?? 'localhost') . " / " . ($cfg['dbname'] ?? '?'));
out_line("Moodledata (\$dataroot) : " . ($cfg['dataroot'] ?? '(no definido)'));
out_line("Usuario OS / Web       : " . get_current_os_username() . " / {$webuser}");

start_phase_spinner("Consultando ultima version estable en download.moodle.org", $useinlinebar);
$latestcore = resolve_target_core_release($opts['target_branch']);
stop_phase_spinner();
if ($latestcore === null) {
    fwrite(STDERR, "Error: No se pudo resolver la rama destino '{$opts['target_branch']}'.\n");
    exit(2);
}

out_line("Destino objetivo       : {$latestcore['release']} (rama {$latestcore['branch_git']})");

[$hops, $patherr] = compute_upgrade_hops($currentver, $latestcore);
if ($patherr !== null) {
    fwrite(STDERR, "Error en ruta de actualizacion: {$patherr}\n");
    exit(2);
}

$resumeinplace = false;
$dbmoodlever = null;
if (empty($hops)) {
    start_phase_spinner("Verificando version de Moodle registrada en la base de datos", $useinlinebar);
    $dbmoodlever = detect_moodle_db_version($cfg, $currentphp);
    stop_phase_spinner();

    $ispendingdbupgrade = ($dbmoodlever !== null && version_compare((string)$currentver['version'], (string)$dbmoodlever, '>'));
    $isttyin = function_exists('stream_isatty') && @stream_isatty(STDIN) && @stream_isatty(STDOUT);

    if ($opts['force_same_branch']) {
        $hops = [$latestcore];
        out_line("Su instalacion ya se encuentra en la rama destino ({$latestcore['branch_git']}).");
        out_line("Flag --force-same-branch activo: se actualizara al ultimo build semanal de {$latestcore['branch_git']}.");
    } else if ($ispendingdbupgrade) {
        out_separator();
        out_line("[ACTUALIZACION PREVIA INCONCLUSA DETECTADA]");
        out_line("  Codigo en disco : {$currentver['release']} (version {$currentver['version']}, rama {$latestcore['branch_git']})");
        out_line("  Base de datos   : version {$dbmoodlever} (migracion de BD aun pendiente)");
        if ($isttyin) {
            out_line("Seleccione como desea proceder:");
            out_line("  [1] Continuar y completar la actualizacion pendiente en {$latestcore['branch_git']} sin re-descargar el core (Recomendado)");
            out_line("  [2] Re-descargar el ultimo build completo de {$latestcore['branch_git']} (--force-same-branch)");
            out_line("  [0] Salir sin realizar cambios");
            fwrite(STDOUT, "Opcion [1]: ");
            fflush(STDOUT);
            $choice = fgets(STDIN);
            $choice = $choice === false ? '0' : trim($choice);
            if ($choice === '' || $choice === '1') {
                $hops = [$latestcore];
                $resumeinplace = true;
                out_line("Continuando actualizacion pendiente in-place en {$latestcore['branch_git']}...");
            } else if ($choice === '2') {
                $hops = [$latestcore];
                $resumeinplace = false;
                out_line("Se re-descargara el ultimo build completo de {$latestcore['branch_git']}.");
            } else {
                out_line("Cancelado por el usuario.");
                exit(0);
            }
        } else {
            $hops = [$latestcore];
            $resumeinplace = true;
            out_line("Modo no interactivo: continuando automaticamente la actualizacion pendiente in-place en {$latestcore['branch_git']}.");
        }
    } else {
        out_line("Su instalacion ya se encuentra en la rama destino ({$latestcore['branch_git']})" . ($dbmoodlever !== null ? " (BD v{$dbmoodlever})" : '') . ".");
        if ($isttyin) {
            fwrite(
                STDOUT,
                "Desea continuar de todos modos para verificar pre-flight, actualizar plugins y refrescar al ultimo build de {$latestcore['branch_git']}? [S/n]: "
            );
            fflush(STDOUT);
            $choice = fgets(STDIN);
            $norm = $choice === false ? 'n' : strtolower(trim($choice));
            if ($norm === '' || in_array($norm, ['s', 'si', 'y', 'yes'], true)) {
                $hops = [$latestcore];
                out_line("Continuando actualizacion en la rama {$latestcore['branch_git']}...");
            } else {
                out_line("Sin cambios solicitados. Finalizando.");
                exit(0);
            }
        } else {
            out_line("Use --force-same-branch si desea actualizar al ultimo build menor dentro de la misma rama.");
            exit(0);
        }
    }
}

out_separator();
out_line("Plan de saltos calculado (" . count($hops) . " salto(s) sin intervencion):");
foreach ($hops as $idx => $hop) {
    $hopphp = resolve_php_for_branch($hop['major_minor'], $phpmap);
    $pubflag = version_compare($hop['major_minor'], '5.1', '>=') ? 'estructura /public' : 'estructura clasica';
    out_line(sprintf("  Salto %d: -> Moodle %s (%s) | PHP: %s | %s", $idx + 1, $hop['major_minor'], $hop['branch_git'], $hopphp, $pubflag));
}
out_separator();

// -----------------------------------------------------------------------------
// 4. Pre-flight exhaustivo (SO, permisos, moodledata, PHP, BD, disco, herramientas, plugins).
// -----------------------------------------------------------------------------
$preflighterrors = [];
$preflightwarnings = [];
$osinfo = detect_linux_os_info();
$remediationplan = [
    'os_update' => true,
    'os_eol' => !empty($osinfo['is_eol']),
    'missing_tools' => [],
    'php_targets' => [],
    'php_max_input_vars' => [],
    'db_upgrade' => null,
];

out_line(
    "Sistema operativo      : {$osinfo['pretty_name']} (gestor: {$osinfo['pkg_mgr']}" .
    (!empty($osinfo['is_eol']) ? ' | AVISO: rama EOL' : '') . ")"
);
if (!empty($osinfo['is_eol'])) {
    $preflightwarnings[] = "El sistema operativo '{$osinfo['pretty_name']}' alcanzo fin de soporte estandar (EOL). " .
        "Los repositorios oficiales de PHP/PostgreSQL/MariaDB pueden no ofrecer las versiones mas nuevas hasta actualizar la version mayor del SO.";
}

// 4.1 Verificar moodledata intacto y accesible.
$dataroot = $cfg['dataroot'] ?? '';
if ($dataroot === '' || !is_dir($dataroot)) {
    $preflighterrors[] = "El directorio moodledata ('{$dataroot}') no existe o no es accesible.";
} else {
    $filedir = rtrim($dataroot, '/\\') . DIRECTORY_SEPARATOR . 'filedir';
    if (!is_dir($filedir)) {
        $preflightwarnings[] = "No se encontro '{$filedir}'; verifique que moodledata corresponde a esta instancia.";
    }
}

// 4.2 Verificar permisos de escritura sobre $parentdir para intercambio de codigo y staging.
if (!is_writable($parentdir)) {
    $preflighterrors[] = "Sin permiso de escritura en '{$parentdir}' (necesario para intercambio de carpeta). " .
        "Ejecute este orquestador como usuario deploy o 'sudo php upgrade_moodle.php --web-user={$webuser} ...' " .
        "(los scripts internos de Moodle se ejecutaran igualmente como '{$webuser}').";
}

// 4.3 Verificar herramientas del sistema (git/tar/unzip, pg_dump/mysqldump, sudo si root).
$source = $opts['source'];
if ($source === 'git' && find_binary('git') === null) {
    $preflighterrors[] = "No se encontro 'git' en PATH. Instalelo o use --source=tarball.";
    $remediationplan['missing_tools']['git'] = 'git';
}
if ($source === 'tarball' && !class_exists('ZipArchive') && find_binary('tar') === null) {
    $preflighterrors[] = "Se requiere extension PHP zip o comando 'tar' para --source=tarball.";
    $remediationplan['missing_tools']['tar'] = 'tar';
}
if ($runsasroot && find_binary('sudo') === null && find_binary('runuser') === null) {
    $preflighterrors[] = "Ejecutando como root pero no se encontro 'sudo' ni 'runuser' para delegar CLI a '{$webuser}'.";
    $remediationplan['missing_tools']['sudo'] = 'sudo';
}

$dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
if (!$opts['skip_db_backup']) {
    if (in_array($dbtype, ['pgsql', 'postgres7'], true)) {
        if (find_binary('pg_dump') === null || find_binary('pg_restore') === null) {
            $preflighterrors[] = "Base de datos PostgreSQL detectada, pero faltan 'pg_dump'/'pg_restore' (instale postgresql-client).";
            $remediationplan['missing_tools']['pg_client'] = 'postgresql-client';
        }
    } else if (in_array($dbtype, ['mysqli', 'mariadb', 'mysql'], true)) {
        if (find_binary('mysqldump') === null && find_binary('mariadb-dump') === null) {
            $preflighterrors[] = "Base de datos MySQL/MariaDB detectada, pero falta 'mysqldump'/'mariadb-dump'.";
            $remediationplan['missing_tools']['mysql_client'] = ($dbtype === 'mariadb') ? 'mariadb-client' : 'mysql-client';
        }
    } else {
        $preflightwarnings[] = "Motor de BD '{$dbtype}' no soportado para dump automatico; realice backup manual antes de --execute.";
    }
}

// 4.4 Verificar binarios PHP, extensiones obligatorias y max_input_vars para la version actual y CADA salto.
$checkedphps = [];
$phpchecks = array_merge(
    [['label' => "actual ({$currentver['major_minor']})", 'branch' => $currentver['major_minor'], 'min_php' => '5.4.0', 'max_php' => '8.5.99']],
    array_map(static fn(array $h): array => [
        'label' => "salto {$h['major_minor']}",
        'branch' => $h['major_minor'],
        'min_php' => $h['min_php'],
        'max_php' => $h['max_php'],
    ], $hops)
);

foreach ($phpchecks as $chk) {
    $bin = resolve_php_for_branch($chk['branch'], $phpmap);
    $recphpminor = recommended_php_minor_for_branch($chk['branch']);
    if (!is_executable($bin)) {
        $preflighterrors[] = "Binario PHP no ejecutable para {$chk['label']}: '{$bin}'. Configure --php-map=...";
        $remediationplan['php_targets'][$chk['branch']] = ['minor' => $recphpminor, 'extensions' => ['core']];
        continue;
    }
    $pver = get_php_binary_version($bin);
    if ($pver === null) {
        $preflighterrors[] = "No se pudo consultar la version de PHP para '{$bin}'.";
        $remediationplan['php_targets'][$chk['branch']] = ['minor' => $recphpminor, 'extensions' => ['core']];
        continue;
    }
    if (version_compare($pver, $chk['min_php'], '<') || version_compare($pver, $chk['max_php'], '>')) {
        $preflighterrors[] = "PHP {$pver} ({$bin}) incompatible con {$chk['label']} (requiere {$chk['min_php']} - {$chk['max_php']}). " .
            "Indique el binario correcto con --php-map=\"{$chk['branch']}:/usr/bin/phpX.Y\".";
        $remediationplan['php_targets'][$chk['branch']] = ['minor' => $recphpminor, 'extensions' => ['core']];
    }
    if (version_compare($chk['branch'], '5.2', '>=') && !isset($checkedphps[$bin . '|exts'])) {
        $checkedphps[$bin . '|exts'] = true;
        $reqexts = ['curl', 'zip', 'gd', 'intl', 'mbstring', 'xml', 'sodium'];
        if (in_array($dbtype, ['pgsql', 'postgres7'], true)) {
            $reqexts[] = 'pgsql';
        } else if (in_array($dbtype, ['mysqli', 'mariadb', 'mysql'], true)) {
            $reqexts[] = 'mysqli';
        }
        $missingexts = [];
        foreach ($reqexts as $ext) {
            if (!php_binary_has_extension($bin, $ext)) {
                $missingexts[] = $ext;
            }
        }
        if (!empty($missingexts)) {
            $preflighterrors[] = "PHP ({$bin}) no tiene habilitadas extensiones obligatorias para Moodle {$chk['branch']}: " . implode(', ', $missingexts) . ".";
            $curminor = preg_match('/^(\d+\.\d+)/', $pver, $pm) ? $pm[1] : $recphpminor;
            $remediationplan['php_targets'][$chk['branch']] = ['minor' => $curminor, 'extensions' => $missingexts];
        }
    }
    if (version_compare($chk['branch'], '4.4', '>=') && !isset($checkedphps[$bin . '|miv'])) {
        $checkedphps[$bin . '|miv'] = true;
        $miv = get_php_binary_ini_int($bin, 'max_input_vars');
        if ($miv !== null && $miv < 5000) {
            $preflightwarnings[] = "PHP CLI ({$bin}) tiene max_input_vars={$miv} (< 5000): el actualizador inyectara " .
                "'-d max_input_vars=5000' automaticamente en los subprocesos CLI; verifique que php.ini web (Apache/PHP-FPM) tambien tenga max_input_vars >= 5000.";
            $remediationplan['php_max_input_vars'][$bin] = preg_match('/^(\d+\.\d+)/', $pver, $pm) ? $pm[1] : $recphpminor;
        }
    }
}

// 4.4b Verificar version real del motor de base de datos contra los requisitos de cada salto (PostgreSQL/MySQL/MariaDB).
$dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
start_phase_spinner("Verificando version del servidor de base de datos ({$dbtype})", $useinlinebar);
[$liveDbVer, $liveDbRaw, $liveDbErr] = detect_database_server_version($cfg, $currentphp);
stop_phase_spinner();
if ($liveDbVer !== null) {
    out_line("Version servidor BD    : {$dbtype} {$liveDbVer}" . ($liveDbRaw !== null && $liveDbRaw !== $liveDbVer ? " ({$liveDbRaw})" : ''));
    foreach ($hops as $h) {
        $mindb = get_min_db_version_for_moodle($dbtype, $h['major_minor']);
        if ($mindb !== null && version_compare($liveDbVer, $mindb, '<')) {
            $maxcompat = suggest_max_compatible_moodle_branch($dbtype, $liveDbVer);
            $islocaldb = is_local_db_host((string)($cfg['dbhost'] ?? 'localhost'));
            $hint = $maxcompat !== null
                ? " Opciones: 1) Actualice {$dbtype} a >= {$mindb}" . ($islocaldb ? " (o ejecute con --auto-fix-preflight)" : " en el servidor remoto '{$cfg['dbhost']}'") .
                  "; o 2) Actualice hasta la rama maxima compatible con su BD actual usando --target-branch={$maxcompat}."
                : " Actualice {$dbtype} a >= {$mindb} antes de continuar.";
            $preflighterrors[] = "Motor de BD '{$dbtype}' version {$liveDbVer} incompatible con Moodle {$h['major_minor']} (requiere >= {$mindb}).{$hint}";
            $remediationplan['db_upgrade'] = [
                'dbtype' => $dbtype,
                'current' => $liveDbVer,
                'required' => $mindb,
                'branch' => $h['major_minor'],
                'is_local' => $islocaldb,
                'max_compat' => $maxcompat,
            ];
            break;
        }
    }
} else if ($liveDbErr !== null) {
    $dbtoolhint = in_array($dbtype, ['pgsql', 'postgres7'], true)
        ? 'psql/pg_lsclusters'
        : 'mariadb/mysql o extension PHP mysqli/pdo_mysql';
    $preflighterrors[] = "No se pudo verificar la version del servidor de BD '{$dbtype}' en pre-flight ({$liveDbErr}). " .
        "Verifique conexion/credenciales de BD en config.php o permisos de {$dbtoolhint} antes de continuar.";
}

// 4.5 Verificar directorio de backups fuera del webroot, permisos de escritura reales y espacio en disco.
$osusernow = get_current_os_username();
if ($opts['backup_dir'] !== null) {
    $backupdir = rtrim($opts['backup_dir'], '/\\');
} else {
    [$backupdir, $backupfallbacknote] = resolve_default_backup_dir($runts, $dataroot, $moodleroot, $osusernow);
    if ($backupfallbacknote !== null) {
        $preflightwarnings[] = $backupfallbacknote;
    }
}

out_line("Directorio de backups  : {$backupdir}");

$realparentweb = realpath($moodleroot);
if ($realparentweb !== false && str_starts_with(rtrim($backupdir, '/') . '/', rtrim($realparentweb, '/') . '/')) {
    $preflighterrors[] = "Seguridad: --backup-dir ('{$backupdir}') NO puede estar dentro del directorio web de Moodle.";
} else {
    $backupancestor = find_existing_ancestor_dir($backupdir);
    if ($backupancestor === null) {
        $preflighterrors[] = "No existe ningun directorio ancestro valido para el directorio de backups '{$backupdir}'.";
    } else if (is_dir($backupdir) && !is_writable($backupdir)) {
        $preflighterrors[] = "El usuario '{$osusernow}' NO tiene permisos de escritura en '{$backupdir}'. " .
            "Indique otra ruta escribible con --backup-dir=RUTA (ej. --backup-dir=/var/tmp/moodle-upgrade-{$runts}) o ejecute con un usuario con permisos.";
    } else if (!is_dir($backupdir) && !is_writable($backupancestor)) {
        $preflighterrors[] = "El usuario '{$osusernow}' NO tiene permisos de escritura en '{$backupancestor}' para crear '{$backupdir}'. " .
            "Solucion: use --backup-dir=/ruta/escribible (fuera del webroot) o ejecute con sudo/root. No necesita modificar /var/backups manualmente.";
    } else {
        $freebytesbak = @disk_free_space($backupancestor);
        if ($freebytesbak !== false && $freebytesbak < (2 * 1073741824)) {
            $preflightwarnings[] = sprintf(
                "Espacio libre bajo en particion de backups '%s': %.1f GB (se recomiendan al menos 2 GB para dumps de BD y rollback).",
                $backupancestor,
                $freebytesbak / 1073741824
            );
        }
    }
}

$freebytesparent = @disk_free_space($parentdir);
if ($freebytesparent !== false && $freebytesparent < (2 * 1073741824)) {
    $preflightwarnings[] = sprintf(
        "Espacio libre bajo en '%s': %.1f GB (se recomiendan al menos 2 GB para staging y codigo).",
        $parentdir,
        $freebytesparent / 1073741824
    );
}

// 4.6 Detectar servidor web (Nginx vs Apache) si cruzamos hacia 5.1+ (/public).
$crossingtopublic = version_compare($currentver['major_minor'], '5.1', '<')
    && version_compare($latestcore['major_minor'], '5.1', '>=');
if ($crossingtopublic) {
    $hasnginx = find_binary('nginx') !== null || is_dir('/etc/nginx/sites-enabled');
    if ($hasnginx) {
        $preflightwarnings[] = "Se detecto Nginx en el servidor: recuerde que Nginx IGNORA .htaccess. " .
            "Al finalizar la migracion a 5.1+, aplique la plantilla nginx_public.conf generada en {$backupdir} para apuntar root a '{$moodleroot}/public'.";
    }
}

// 4.7 Descubrir plugins propios y de terceros instalados + cargar manifiesto custom.
start_phase_spinner("Analizando plugins propios y de terceros instalados", $useinlinebar);
$custommanifest = [];
if ($opts['custom_plugins_file'] !== null) {
    [$custommanifest, $manerr] = parse_custom_plugins_manifest($opts['custom_plugins_file']);
    if ($manerr !== null) {
        $preflighterrors[] = $manerr;
    }
}

[$installedplugins, $plugerr] = discover_noncore_plugins($moodleroot, $currentphp, $currentver['major_minor'], $runsasroot, $webuser);
stop_phase_spinner();
if ($plugerr !== null) {
    $preflightwarnings[] = "Descubrimiento avanzado via core_plugin_manager aviso: {$plugerr} (se uso escaneo por sistema de archivos).";
}

out_line("Plugins no-core detectados: " . count($installedplugins));
if (!empty($installedplugins)) {
    // Auditar disponibilidad de actualizaciones en Moodle.org para la rama actual y la rama destino final.
    start_phase_spinner("Consultando actualizaciones de " . count($installedplugins) . " plugin(s) en download.moodle.org", $useinlinebar);
    $currentupdates = query_moodle_plugin_updates($currentver['major_minor'], $currentver['version'], $installedplugins, $opts['allow_beta_plugins']);
    $targetupdates = query_moodle_plugin_updates($latestcore['major_minor'], $latestcore['version'], $installedplugins, $opts['allow_beta_plugins']);
    stop_phase_spinner();

    $countmanifest = 0;
    $countgit = 0;
    $countmoodleorg = 0;
    $countcarryover = 0;

    foreach ($installedplugins as $p) {
        $comp = $p['component'];
        if (isset($custommanifest[$comp])) {
            $countmanifest++;
            $src = "Manifiesto propio ({$custommanifest[$comp]['source']})";
        } else if (is_dir($p['abspath'] . DIRECTORY_SEPARATOR . '.git')) {
            $countgit++;
            $src = "Git local detectado (.git)";
        } else if (isset($targetupdates[$comp])) {
            $countmoodleorg++;
            $src = "Moodle.org -> v{$targetupdates[$comp]['version']} (destino {$latestcore['major_minor']})";
        } else if (isset($currentupdates[$comp])) {
            $countcarryover++;
            $src = "Moodle.org (actual v{$currentupdates[$comp]['version']}; sin release {$latestcore['major_minor']} -> {$opts['on_missing_plugin']})";
        } else {
            $countcarryover++;
            $src = "Plugin propio/interno sin repo (accion: {$opts['on_missing_plugin']})";
        }
        out_line(sprintf("  - %-32s | v%-12s | %s", $comp, $p['versiondisk'], $src));
    }

    out_line(
        "Resumen plugins: manifiesto={$countmanifest}, git_local={$countgit}, moodle.org={$countmoodleorg}, preservar/revisar={$countcarryover}"
    );
    if ($countcarryover > 0 && $opts['on_missing_plugin'] === 'abort') {
        $preflighterrors[] = "Hay {$countcarryover} plugin(s) sin version oficial para {$latestcore['major_minor']} y --on-missing-plugin=abort esta activo.";
    }
}

// 4.7b Auditoria v4.8 de plugins redundantes/obsoletos, directorios de plugins invalidos (sin version.php), basura editpdf y retencion de logs/BD.
$invalidplugindirs = scan_invalid_plugin_directories($moodleroot);
$storageaudit = audit_obsolete_plugins_and_storage($moodleroot, $dataroot, $currentphp, $runsasroot, $webuser);
if (!empty($invalidplugindirs)) {
    foreach ($invalidplugindirs as $ipd) {
        $storageaudit['alerts'][] = "Subdirectorio de plugin invalido sin version.php: {$ipd['relpath']} ({$ipd['reason']}). En --execute se movera a cuarentena en <backup-dir>/quarantined_invalid_plugin_dirs/ para evitar PHP Warning en component.php.";
    }
}
if (!empty($storageaudit['alerts'])) {
    out_separator();
    out_line("Auditoria de limpieza profunda y plugins redundantes/invalidos (v4.8):");
    foreach ($storageaudit['alerts'] as $al) {
        out_line("  - {$al}");
        $preflightwarnings[] = $al;
    }
}

out_separator();

foreach ($preflightwarnings as $w) {
    out_problem("[AVISO PRE-FLIGHT] {$w}");
}

$hasremediableitems = !empty($remediationplan['missing_tools'])
    || !empty($remediationplan['php_targets'])
    || !empty($remediationplan['php_max_input_vars'])
    || $remediationplan['db_upgrade'] !== null
    || !empty($remediationplan['os_eol']);

// 4.8 Auto-remediacion transparente de infraestructura pre-flight.
// Por defecto en --execute (como root/sudo) se activa automaticamente ante requisitos incumplidos
// (salvo que el usuario pase --no-auto-fix-preflight).
$autoenabled = !$opts['no_auto_fix_preflight'] && (
    $opts['auto_fix_preflight'] ||
    ($hasremediableitems && (!empty($preflighterrors) || !empty($remediationplan['php_max_input_vars'])))
);

if ($autoenabled) {
    if ($isdryrun) {
        if ($hasremediableitems) {
            print_preflight_remediation_plan($remediationplan, $osinfo, $opts['allow_os_upgrade']);
        }
        if (!empty($preflighterrors)) {
            foreach ($preflighterrors as $e) {
                out_problem("[ERROR PRE-FLIGHT - SE REMEDIARA EN --execute] {$e}");
            }
            out_line(PHP_EOL . "Simulacion finalizada: ejecute con 'sudo php " . basename(__FILE__) . " --moodle-root={$moodleroot} --web-user={$webuser} --execute --tmux' para remediar los requisitos y actualizar Moodle en forma transparente.");
            exit(0);
        }
    } else if (!empty($preflighterrors) || $opts['auto_fix_preflight']) {
        if (!$runsasroot) {
            out_problem("Error: Se detectaron requisitos de sistema/PHP/BD que requieren remediacion con permisos de administrador (root/sudo).");
            out_problem("Ejecute: sudo php " . basename(__FILE__) . " --moodle-root={$moodleroot} --web-user={$webuser} --execute --tmux");
            exit(2);
        }
        out_heading("Ejecutando auto-remediacion transparente de requisitos pre-flight");
        if (!is_dir($backupdir) && !mkdir($backupdir, 0700, true)) {
            out_problem("Error: No se pudo crear el directorio de backups '{$backupdir}' antes de remediar infraestructura.");
            exit(3);
        }
        @chmod($backupdir, 0700);
        @copy($configpath, $backupdir . '/config.php.pre_remediation.bak');
        @chmod($backupdir . '/config.php.pre_remediation.bak', 0600);

        [$remok, $remneedsreboot, $remlog] = execute_preflight_remediation(
            $remediationplan,
            $osinfo,
            $cfg,
            $backupdir,
            $phpmap,
            $opts['allow_os_upgrade'],
            $useinlinebar,
            $opts['skip_db_backup']
        );
        foreach ($remlog as $line) {
            out_line("  [Remediacion] {$line}");
        }
        if ($remneedsreboot) {
            out_separator();
            out_heading("REINICIO DEL SERVIDOR REQUERIDO (exit 10)");
            out_line("Se completo una actualizacion mayor del Sistema Operativo.");
            out_line("Pasos siguientes obligatorios:");
            out_line("  1) Reinicie el servidor: sudo reboot");
            out_line("  2) Tras reiniciar, vuelva a ejecutar este mismo comando para continuar con BD/PHP y Moodle.");
            exit(10);
        }

        // Re-evaluar automaticamente los requisitos remediados (herramientas, PHP, extensiones, max_input_vars y BD).
        $currentphp = resolve_php_for_branch($currentver['major_minor'], $phpmap);
        start_phase_spinner("Re-verificando requisitos de sistema, PHP y BD tras remediacion", $useinlinebar);
        $preflighterrors = recheck_remediated_preflight_errors(
            $preflighterrors,
            $source,
            $runsasroot,
            $webuser,
            $opts,
            $cfg,
            $phpchecks,
            $phpmap,
            $hops,
            $currentphp,
            $backupdir
        );
        stop_phase_spinner();
    }
}

if (!empty($preflighterrors)) {
    foreach ($preflighterrors as $e) {
        out_problem("[ERROR PRE-FLIGHT] {$e}");
    }
    if ($opts['no_auto_fix_preflight'] && $hasremediableitems) {
        out_problem(
            PHP_EOL . "Sugerencia: vuelva a ejecutar sin --no-auto-fix-preflight como sudo/root para remediar automaticamente paquetes del SO, PHP y BD local."
        );
    }
    out_problem("Pre-flight fallido. No se modifico ningun archivo ni la base de datos de Moodle.");
    exit(2);
}

out_line("Pre-flight superado correctamente.");

if ($isdryrun) {
    out_separator();
    out_heading("Resumen de Simulacion (--dry-run)");
    out_line("1) Se activaria mantenimiento CLI y se respaldaria config.php + BD en: {$backupdir}");
    out_line("2) Se actualizarian primero los " . count($installedplugins) . " plugins propios/terceros sobre Moodle {$currentver['major_minor']} y se ejecutaria upgrade.php.");
    out_line("3) Se ejecutarian " . count($hops) . " salto(s) desatendidos hasta Moodle {$latestcore['release']} ({$latestcore['branch_git']}).");
    out_line("4) Se preservaria intacto moodledata ({$dataroot}), config.php y los scripts CLI personalizados.");
    if ($crossingtopublic) {
        out_line("5) Al cruzar a 5.1+, se generaria .htaccess endurecido en raiz (reescritura transparente hacia /public), public/.htaccess (r.php) y plantillas Apache/Nginx.");
    }
    out_line("6) Al finalizar con exito se purgarian caches y se desactivaria el modo mantenimiento.");
    out_line(PHP_EOL . "Para ejecutar la actualizacion real, relance con --execute --tmux.");
    exit(0);
}

// -----------------------------------------------------------------------------
// 5. EJECUCION REAL (--execute): Preparar directorio de backup, mantenimiento y backups v0.
// -----------------------------------------------------------------------------
unm_verify_watermark_integrity();
$totalsteps = 4 + (count($hops) * 6);
$currentstep = 0;

if (!is_dir($backupdir) && !mkdir($backupdir, 0700, true)) {
    out_problem("Error: No se pudo crear el directorio de backups '{$backupdir}'.");
    exit(3);
}
@chmod($backupdir, 0700);

// Paso A: Activar mantenimiento CLI (se mantendra activo si algo falla).
advance_progress($currentstep, $totalsteps, "Activando modo mantenimiento CLI", $useinlinebar);
run_moodle_cli($moodleroot, 'admin/cli/maintenance.php', ['--enable'], $currentphp, $runsasroot, $webuser, false);

// Paso B: Backup inicial v0 de config.php, BD y (opcionalmente) moodledata.
advance_progress($currentstep, $totalsteps, "Respaldando config.php y BD inicial (v0)", $useinlinebar);
$initialconfigbak = $backupdir . '/config.php.v0.bak';
if (!copy($configpath, $initialconfigbak)) {
    out_problem("Error: No se pudo respaldar config.php en '{$initialconfigbak}'.");
    exit(3);
}
@chmod($initialconfigbak, 0600);

$initialdbdump = null;
if (!$opts['skip_db_backup']) {
    [$initialdbdump, $dumperr] = backup_database_secure($cfg, $backupdir, 'v0_' . $currentver['branch']);
    if ($dumperr !== null) {
        out_problem("Error en backup inicial de BD: {$dumperr}");
        exit(3);
    }
    out_line_safe("Backup BD inicial v0 verificado: {$initialdbdump}", $useinlinebar);
}

if ($opts['backup_moodledata_dir'] !== null) {
    $rsbin = find_binary('rsync');
    if ($rsbin === null) {
        out_problem("Error: --backup-moodledata-dir requiere 'rsync' instalado.");
        exit(3);
    }
    out_line_safe("Sincronizando respaldo de moodledata hacia {$opts['backup_moodledata_dir']}...", $useinlinebar);
    $rscode = run_external([$rsbin, '-aH', rtrim($dataroot, '/') . '/', rtrim($opts['backup_moodledata_dir'], '/') . '/'], null, null, true);
    if ($rscode !== 0) {
        out_problem("Error al respaldar moodledata con rsync (exit {$rscode}).");
        exit(3);
    }
}

// Preservar copia de nuestros scripts CLI personalizados en backupdir antes de cualquier intercambio.
$customclidir = $backupdir . '/preserved_custom_cli';
preserve_custom_cli_scripts($moodleroot, $customclidir);

$pluginwarnings = [];

// -----------------------------------------------------------------------------
// 6. REQUISITO #1: Actualizar TODOS los plugins propios y de terceros ANTES de iniciar upgrade de core.
// -----------------------------------------------------------------------------
advance_progress($currentstep, $totalsteps, "Actualizando plugins propios y de terceros en version actual ({$currentver['major_minor']})", $useinlinebar);
if (!empty($installedplugins)) {
    $preupdates = query_moodle_plugin_updates($currentver['major_minor'], $currentver['version'], $installedplugins, $opts['allow_beta_plugins']);
    $plugchanged = 0;

    foreach ($installedplugins as $p) {
        $comp = $p['component'];
        $targetdir = $p['abspath'];

        if (isset($custommanifest[$comp])) {
            [$ok, $msg] = install_custom_plugin_source($custommanifest[$comp], $targetdir, $p['name']);
            out_line_safe("  [Plugin propio][{$comp}] {$msg}", $useinlinebar);
            if ($ok) {
                $plugchanged++;
            } else {
                out_problem("Error actualizando plugin propio '{$comp}': {$msg}");
                exit(4);
            }
        } else if (is_dir($targetdir . DIRECTORY_SEPARATOR . '.git')) {
            [$ok, $msg] = update_git_plugin_inplace($targetdir);
            out_line_safe("  [Plugin Git][{$comp}] {$msg}", $useinlinebar);
            if ($ok) {
                $plugchanged++;
            }
        } else if (isset($preupdates[$comp]) && version_compare((string)$preupdates[$comp]['version'], (string)$p['versiondisk'], '>')) {
            [$ok, $msg, $issecurity] = download_and_extract_moodleorg_plugin($preupdates[$comp], $targetdir, $p['name'], $comp);
            out_line_safe("  [Plugin Moodle.org][{$comp}] {$msg}", $useinlinebar);
            if ($ok) {
                $plugchanged++;
            } else if ($issecurity || $opts['on_missing_plugin'] === 'abort') {
                out_problem("Error actualizando plugin '{$comp}': {$msg}");
                exit(4);
            } else {
                $warnmsg = "Pre-actualizacion '{$comp}': {$msg} (se conserva la version instalada v{$p['versiondisk']}).";
                $pluginwarnings[] = $warnmsg;
                out_problem("  [AVISO] {$warnmsg}");
            }
        }
    }

    if ($plugchanged > 0) {
        fix_directory_ownership_if_root($moodleroot, $runsasroot, $webuser);
        if (!$resumeinplace) {
            out_line_safe("Ejecutando upgrade.php para aplicar actualizaciones de {$plugchanged} plugin(s) previas al core...", $useinlinebar);
            $ucode = run_moodle_cli($moodleroot, 'admin/cli/upgrade.php', ['--non-interactive'], $currentphp, $runsasroot, $webuser, true);
            if ($ucode !== 0) {
                out_problem("Error: admin/cli/upgrade.php fallo tras actualizar plugins previos (exit {$ucode}). El sitio permanece en mantenimiento.");
                exit(1);
            }
            run_moodle_cli($moodleroot, 'admin/cli/purge_caches.php', [], $currentphp, $runsasroot, $webuser, false);
        } else {
            out_line_safe("Se actualizaron {$plugchanged} plugin(s); la migracion de BD se aplicara en el paso de reanudacion.", $useinlinebar);
        }
    } else {
        out_line_safe("Todos los plugins ya estaban actualizados para Moodle {$currentver['major_minor']}.", $useinlinebar);
    }
}

// -----------------------------------------------------------------------------
// 7. Bucle desatendido de saltos de version (Multi-Hop Upgrade).
// -----------------------------------------------------------------------------
$activever = $currentver;
$initialcodebackup = null;

foreach ($hops as $hopidx => $hop) {
    $stepnum = $hopidx + 1;
    $hopphp = resolve_php_for_branch($hop['major_minor'], $phpmap);
    $ispubliclayout = version_compare($hop['major_minor'], '5.1', '>=');
    $stagingdir = $parentdir . DIRECTORY_SEPARATOR . '.moodle_staging_' . $hop['branch_code'] . '_' . $runts;
    $codebackup = $parentdir . DIRECTORY_SEPARATOR . basename($moodleroot) . '.bak.' . $activever['branch'] . '_' . $runts;

    // 7.1 Backup de BD previo a este salto (si hay multiples saltos y ya paso el primero).
    advance_progress($currentstep, $totalsteps, "[Salto {$stepnum}] Respaldo BD previo a {$hop['major_minor']}", $useinlinebar);
    $hopdbdump = $initialdbdump;
    if ($hopidx > 0 && !$opts['skip_db_backup']) {
        [$hopdbdump, $dumperr] = backup_database_secure($cfg, $backupdir, "step{$stepnum}_pre_{$hop['branch_code']}");
        if ($dumperr !== null) {
            out_problem("Error en backup BD pre-salto {$stepnum}: {$dumperr}");
            exit(3);
        }
    }

    if ($resumeinplace && $hopidx === 0) {
        // Reanudacion in-place: el codigo destino ya reside en $moodleroot; evitar re-clonar y duplicar espacio en disco.
        advance_progress($currentstep, $totalsteps, "[Salto {$stepnum}] Reanudando sobre codigo ya presente ({$hop['branch_git']})", $useinlinebar);
        advance_progress($currentstep, $totalsteps, "[Salto {$stepnum}] Verificando config.php y /public en instalacion actual", $useinlinebar);
        [$cfgok, $cfgmsg] = migrate_config_php($configpath, $configpath, $ispubliclayout, $hopphp);
        if (!$cfgok) {
            out_problem("Error validando config.php para {$hop['major_minor']}: {$cfgmsg}");
            exit(1);
        }
        out_line_safe("  [config.php] {$cfgmsg}", $useinlinebar);

        if ($ispubliclayout && ($opts['generate_public_redirect'] || !is_file($moodleroot . DIRECTORY_SEPARATOR . '.htaccess'))) {
            write_public_redirect_and_vhost_templates($moodleroot, $backupdir, $moodleroot, $cfg['wwwroot'] ?? '', $hopphp);
            out_line_safe("  [/public] Verificado/generado .htaccess endurecido en raiz, public/.htaccess (r.php) y plantillas en {$backupdir}.", $useinlinebar);
        }
        fix_directory_ownership_if_root($moodleroot, $runsasroot, $webuser);
        advance_progress($currentstep, $totalsteps, "[Salto {$stepnum}] Codigo listo en '{$moodleroot}' (sin intercambio redundante)", $useinlinebar);
    } else {
        // 7.2 Descargar/clonar codigo oficial limpio de la rama destino en el MISMO filesystem.
        advance_progress($currentstep, $totalsteps, "[Salto {$stepnum}] Descargando Moodle {$hop['branch_git']}", $useinlinebar);
        [$dlok, $dlerr] = fetch_moodle_core_tree($hop, $stagingdir, $source);
        if (!$dlok) {
            out_problem("Error descargando Moodle {$hop['branch_git']}: {$dlerr}");
            exit(4);
        }

        // 7.3 Preservar y actualizar config.php + scripts CLI personalizados + rutas de plugins en nuevo arbol.
        advance_progress($currentstep, $totalsteps, "[Salto {$stepnum}] Migrando config.php y plugins a {$hop['major_minor']}", $useinlinebar);
        [$cfgok, $cfgmsg] = migrate_config_php($configpath, $stagingdir . '/config.php', $ispubliclayout, $hopphp);
        if (!$cfgok) {
            out_problem("Error migrando config.php para {$hop['major_minor']}: {$cfgmsg}");
            exit(1);
        }
        out_line_safe("  [config.php] {$cfgmsg}", $useinlinebar);

        // Restaurar nuestros scripts CLI personalizados en <staging>/admin/cli/.
        restore_custom_cli_scripts($customclidir, $stagingdir);

        // Resolver mapa de tipos de plugin del NUEVO core destino (incluyendo public/ en 5.1+).
        $plugintypemap = resolve_target_plugin_type_paths($stagingdir, $hopphp, $ispubliclayout);

        // Instalar/actualizar cada plugin propio y de terceros en el arbol destino.
        if (!empty($installedplugins)) {
            $hopupdates = query_moodle_plugin_updates($hop['major_minor'], $hop['version'], $installedplugins, $opts['allow_beta_plugins']);
            foreach ($installedplugins as $p) {
                $comp = $p['component'];
                $destpluginpath = resolve_plugin_destination_dir($stagingdir, $p, $plugintypemap, $ispubliclayout);
                if ($destpluginpath === null) {
                    out_problem("  [AVISO] No se pudo determinar ruta destino para plugin '{$comp}'; omitido.");
                    continue;
                }

                if (isset($custommanifest[$comp])) {
                    [$ok, $msg] = install_custom_plugin_source($custommanifest[$comp], $destpluginpath, $p['name']);
                    out_line_safe("  [Salto {$stepnum}][Propio][{$comp}] {$msg}", $useinlinebar);
                    if (!$ok) {
                        out_problem("Fallo instalando plugin propio '{$comp}': {$msg}");
                        exit(4);
                    }
                } else if (is_dir($p['abspath'] . DIRECTORY_SEPARATOR . '.git')) {
                    [$ok, $msg] = copy_and_update_git_plugin($p['abspath'], $destpluginpath);
                    out_line_safe("  [Salto {$stepnum}][Git][{$comp}] {$msg}", $useinlinebar);
                } else if (isset($hopupdates[$comp])) {
                    [$ok, $msg, $issecurity] = download_and_extract_moodleorg_plugin($hopupdates[$comp], $destpluginpath, $p['name'], $comp);
                    out_line_safe("  [Salto {$stepnum}][Moodle.org][{$comp}] {$msg}", $useinlinebar);
                    if (!$ok) {
                        if ($issecurity || $opts['on_missing_plugin'] === 'abort') {
                            out_problem("Fallo instalando plugin Moodle.org '{$comp}': {$msg}");
                            exit(4);
                        }
                        if ($opts['on_missing_plugin'] === 'keep' && is_dir($p['abspath'])) {
                            recursive_copy_dir($p['abspath'], $destpluginpath);
                            $warnmsg = "Salto {$stepnum} '{$comp}': {$msg} (se preservo la copia anterior v{$p['versiondisk']}).";
                            $pluginwarnings[] = $warnmsg;
                            out_problem("  [AVISO] {$warnmsg}");
                        } else {
                            $warnmsg = "Salto {$stepnum} '{$comp}': {$msg} (omitido por --on-missing-plugin=skip).";
                            $pluginwarnings[] = $warnmsg;
                            out_problem("  [AVISO] {$warnmsg}");
                        }
                    }
                } else if ($opts['on_missing_plugin'] === 'keep') {
                    recursive_copy_dir($p['abspath'], $destpluginpath);
                    out_line_safe("  [Salto {$stepnum}][Preservado][{$comp}] Copiado desde instalacion anterior.", $useinlinebar);
                } else if ($opts['on_missing_plugin'] === 'skip') {
                    out_line_safe("  [Salto {$stepnum}][Omitido][{$comp}] Sin version para {$hop['major_minor']}.", $useinlinebar);
                } else {
                    out_problem("Plugin '{$comp}' no tiene version compatible para {$hop['major_minor']} (--on-missing-plugin=abort).");
                    exit(4);
                }
            }
        }

        // 7.4 Si este salto introduce /public (>= 5.1) y venimos de < 5.1, generar redireccionamiento seguro en raiz.
        if ($ispubliclayout && ($opts['generate_public_redirect'] || version_compare($activever['major_minor'], '5.1', '<'))) {
            write_public_redirect_and_vhost_templates($stagingdir, $backupdir, $moodleroot, $cfg['wwwroot'] ?? '', $hopphp);
            out_line_safe("  [/public] Generado .htaccess endurecido en raiz (redireccion transparente a /public), public/.htaccess (r.php) y plantillas Apache/Nginx en {$backupdir}.", $useinlinebar);
        }

        // Ajustar permisos del nuevo arbol antes del intercambio.
        fix_directory_ownership_if_root($stagingdir, $runsasroot, $webuser);

        // 7.5 Intercambio de directorios (mismo filesystem) y generacion de scripts de rollback.
        advance_progress($currentstep, $totalsteps, "[Salto {$stepnum}] Intercambiando codigo fuente hacia {$hop['major_minor']}", $useinlinebar);
        if (!rename($moodleroot, $codebackup)) {
            out_problem("Error critico: No se pudo mover '{$moodleroot}' a '{$codebackup}'.");
            exit(1);
        }
        if (!rename($stagingdir, $moodleroot)) {
            // Rollback inmediato del codigo si falla el segundo rename.
            @rename($codebackup, $moodleroot);
            out_problem("Error critico: No se pudo mover '{$stagingdir}' a '{$moodleroot}'. Se revirtio el codigo original.");
            exit(1);
        }

        if ($initialcodebackup === null) {
            $initialcodebackup = $codebackup;
            write_rollback_script($backupdir . '/rollback_initial_v0.sh', $moodleroot, $initialcodebackup, $initialconfigbak, $initialdbdump, $cfg);
        }
        write_rollback_script($backupdir . "/rollback_step{$stepnum}.sh", $moodleroot, $codebackup, $initialconfigbak, $hopdbdump, $cfg);
    }

    // 7.55 Compatibilidad automatica Moodle 5.x: limpiar FEATURE_GROUPMEMBERSONLY en mod_*/lib.php (prohibida en 5.0-5.3),
    //      poner en cuarentena subdirectorios de plugins duplicados/invalidos sin version.php (ej. public/enrol/enrol)
    //      y migrar analytics/predictionsprocessor si mlbackend_php fue removido en Moodle 5.3+.
    $quarantineddirs = quarantine_invalid_plugin_directories($moodleroot, $backupdir);
    foreach ($quarantineddirs as $qmsg) {
        out_line_safe("  [Cuarentena plugins v4.8] {$qmsg}", $useinlinebar);
    }
    if (version_compare($hop['major_minor'], '5.0', '>=')) {
        $patchedmods = remediate_deprecated_plugin_features_5x($moodleroot, $hopphp, $backupdir);
        foreach ($patchedmods as $pm) {
            out_line_safe("  [Compat 5.x] {$pm}", $useinlinebar);
        }
    }
    if (version_compare($hop['major_minor'], '5.1', '>=')) {
        [$compok, $compnotes] = ensure_moodle_composer_vendor($moodleroot, $backupdir, $hopphp, $runsasroot, $webuser);
        foreach ($compnotes as $cn) {
            out_line_safe("  [Composer] {$cn}", $useinlinebar);
        }
        if (!$compok) {
            finish_progress_bar($useinlinebar);
            out_problem(
                "ERROR CRITICO en salto {$stepnum} (Moodle {$hop['major_minor']}): la validacion/reconstruccion de Composer/vendor fallo.\n" .
                "El modo mantenimiento permanece ACTIVO para evitar HTTP 500 (InstalledVersions::getAllRawData).\n" .
                "Respaldo de vendor/ y scripts de rollback en: {$backupdir}"
            );
            exit(1);
        }
    }
    if (version_compare($hop['major_minor'], '5.3', '>=')) {
        $mlmsg = remediate_analytics_mlbackend_53($moodleroot, $hopphp, $runsasroot, $webuser);
        if ($mlmsg !== null) {
            out_line_safe("  [Compat 5.3] {$mlmsg}", $useinlinebar);
        }
    }

    // 7.6 Ejecutar admin/cli/upgrade.php --non-interactive y purge_caches.php.
    advance_progress($currentstep, $totalsteps, "[Salto {$stepnum}] Ejecutando admin/cli/upgrade.php ({$hop['major_minor']})", $useinlinebar);
    $ucode = run_moodle_cli($moodleroot, 'admin/cli/upgrade.php', ['--non-interactive'], $hopphp, $runsasroot, $webuser, true);
    if ($ucode !== 0) {
        finish_progress_bar($useinlinebar);
        if ($resumeinplace && $hopidx === 0) {
            out_problem(
                "ERROR CRITICO al reanudar salto {$stepnum} (Moodle {$hop['major_minor']}): admin/cli/upgrade.php devolvio exit {$ucode}.\n" .
                "El modo mantenimiento permanece ACTIVO para proteger el sitio.\n" .
                "El codigo no fue reemplazado en esta corrida (reanudacion in-place). Respaldo de BD y config.php en: {$backupdir}\n" .
                "Revise el mensaje de upgrade.php, corrija el requisito indicado y vuelva a ejecutar upgrade_moodle.php (elija [1] Continuar)."
            );
            exit(1);
        }
        out_problem(
            "ERROR CRITICO en salto {$stepnum} (Moodle {$hop['major_minor']}): admin/cli/upgrade.php devolvio exit {$ucode}.\n" .
            "El modo mantenimiento permanece ACTIVO para proteger el sitio.\n" .
            "Para revertir al estado inicial v0 ejecute: bash {$backupdir}/rollback_initial_v0.sh\n" .
            "Para revertir solo este salto ejecute    : bash {$backupdir}/rollback_step{$stepnum}.sh"
        );
        exit(1);
    }

    advance_progress($currentstep, $totalsteps, "[Salto {$stepnum}] Purgando caches y verificando version", $useinlinebar);
    run_moodle_cli($moodleroot, 'admin/cli/purge_caches.php', [], $hopphp, $runsasroot, $webuser, false);

    $newver = read_moodle_version_static($moodleroot);
    if ($newver === null) {
        out_problem("Advertencia: No se pudo verificar version.php tras el salto {$stepnum}.");
    } else {
        $activever = $newver;
        out_line_safe("  Salto {$stepnum} completado: Moodle {$activever['release']}", $useinlinebar);
        // Refrescar rutas de plugins instalados para el siguiente salto si hubiera otro.
        [$installedplugins] = discover_noncore_plugins($moodleroot, $hopphp, $activever['major_minor'], $runsasroot, $webuser);
    }
}

// -----------------------------------------------------------------------------
// 8. Verificacion final de moodledata, salida de mantenimiento y reporte final.
// -----------------------------------------------------------------------------
advance_progress($currentstep, $totalsteps, "Verificando moodledata y finalizando mantenimiento", $useinlinebar);

if (!is_dir($dataroot)) {
    finish_progress_bar($useinlinebar);
    out_problem("ALERTA: No se detecto moodledata en '{$dataroot}' tras la actualizacion.");
    exit(1);
}

$finalphp = resolve_php_for_branch($activever['major_minor'], $phpmap);
$apacheupdated = [];
if ($runsasroot && version_compare($activever['major_minor'], '5.1', '>=')) {
    $apacheupdated = remediate_apache_public_vhosts($moodleroot, $backupdir, $finalphp);
    foreach ($apacheupdated as $alog) {
        out_line_safe("  [Web /public] {$alog}", $useinlinebar);
    }
}

// 8b. Limpieza profunda v4.8 post-upgrade (plugins redundantes, temporales editpdf, temp/backup, logs, VACUUM).
$deepcleanreport = [];
if (!$opts['skip_deep_clean']) {
    out_line_safe("  [Limpieza profunda v4.8] Auditando plugins redundantes, temporales y retencion de BD...", $useinlinebar);
    $deepcleanreport = run_upgrade_deep_cleanup(
        $moodleroot,
        $dataroot,
        $backupdir,
        $finalphp,
        $runsasroot,
        $webuser,
        $cfg,
        $opts
    );
    foreach ($deepcleanreport as $dline) {
        out_line_safe("  [Limpieza v4.8] {$dline}", $useinlinebar);
    }
}

if (!$opts['keep_maintenance']) {
    run_moodle_cli($moodleroot, 'admin/cli/maintenance.php', ['--disable'], $finalphp, $runsasroot, $webuser, false);
}

finish_progress_bar($useinlinebar);
out_separator();
out_heading("ACTUALIZACION COMPLETADA EXITOSAMENTE [v4.8]");
out_line("Version inicial        : {$currentver['release']}");
out_line("Version final          : {$activever['release']}");
out_line("Moodledata preservado  : {$dataroot} (intacto)");
out_line("Backups y rollback     : {$backupdir}");
out_line("  - Rollback inicial   : {$backupdir}/rollback_initial_v0.sh");
out_line("Mantenimiento CLI      : " . ($opts['keep_maintenance'] ? 'ACTIVO (--keep-maintenance)' : 'DESACTIVADO'));
if ($crossingtopublic) {
    out_line("Migracion /public      : .htaccess endurecido generado en raiz + public/.htaccess (r.php).");
    out_line("  - Plantillas vhost   : {$backupdir}/apache_public_vhost.conf y {$backupdir}/nginx_public.conf");
    if (!empty($apacheupdated)) {
        out_line("  - Apache2 actualizado: VirtualHosts ajustados a {$moodleroot}/public y recargados automaticamente.");
    } else {
        out_line("  - IMPORTANTE         : Verifique que DocumentRoot apunte a {$moodleroot}/public (con DirectoryIndex index.php y FallbackResource /r.php) y recargue Apache/Nginx/PHP-FPM.");
    }
}
if (!empty($deepcleanreport)) {
    out_line("Limpieza profunda v4.8:");
    foreach ($deepcleanreport as $dline) {
        out_line("  - {$dline}");
    }
}
if (!empty($pluginwarnings)) {
    out_line("Avisos de plugins      : " . count($pluginwarnings) . " plugin(s) requirieron preservacion manual:");
    foreach ($pluginwarnings as $pw) {
        out_line("  - {$pw}");
    }
}
$accumulatedupg = array_merge(
    glob('/var/backups/moodle-upgrade-*', GLOB_ONLYDIR) ?: [],
    ($dataroot !== '' && is_dir($dataroot . '/moodle_upgrade_backups'))
        ? (glob($dataroot . '/moodle_upgrade_backups/moodle-upgrade-*', GLOB_ONLYDIR) ?: [])
        : []
);
if (count($accumulatedupg) > 0) {
    out_line("Mantenimiento VM       : Se detectaron " . count($accumulatedupg) . " carpeta(s) moodle-upgrade-* en disco.");
    out_line("  - Una vez validado el sitio, puede auditar/depurar backups y configurar logrotate de cron con:");
    out_line("    consola_moodle --root   (opcion 1 -> maintain_server_storage.php --dry-run)");
}
out_line("Proceso finalizado correctamente.");
exit(0);

// =============================================================================
// Funciones de deteccion de versiones, ruta de saltos y API Moodle.org.
// =============================================================================

/**
 * Localiza la raiz de Moodle (contiene config.php y version.php o public/version.php).
 *
 * @param string|null $explicit
 * @return string|null
 */
function resolve_moodle_root(?string $explicit): ?string {
    $candidates = [];
    if ($explicit !== null && trim($explicit) !== '') {
        $candidates[] = trim($explicit);
    } else {
        $basedir = unm_script_base_dir(__DIR__);
        $candidates[] = dirname($basedir, 2);
        $candidates[] = dirname($basedir, 3);
        $candidates[] = dirname($basedir, 4);
        $candidates[] = getcwd() ?: '';
    }

    foreach ($candidates as $cand) {
        if ($cand === '') {
            continue;
        }
        $real = realpath($cand);
        if ($real === false || !is_dir($real)) {
            continue;
        }
        $hasconfig = is_file($real . DIRECTORY_SEPARATOR . 'config.php');
        $hasver = is_file($real . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'version.php')
            || is_file($real . DIRECTORY_SEPARATOR . 'version.php');
        if ($hasconfig && $hasver) {
            return $real;
        }
    }
    return null;
}

/**
 * Lee $version, $release y $branch de version.php (o public/version.php) mediante analisis lexico seguro.
 *
 * @param string $moodleroot
 * @return array|null
 */
function read_moodle_version_static(string $moodleroot): ?array {
    $files = [
        $moodleroot . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'version.php',
        $moodleroot . DIRECTORY_SEPARATOR . 'version.php',
    ];
    foreach ($files as $vfile) {
        if (!is_readable($vfile)) {
            continue;
        }
        $src = file_get_contents($vfile);
        if ($src === false) {
            continue;
        }
        $version = null;
        $release = null;
        $branch = null;
        if (preg_match('/\$version\s*=\s*([0-9.]+)\s*;/', $src, $m)) {
            $version = $m[1];
        }
        if (preg_match('/\$release\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/', $src, $m)) {
            $release = $m[1];
        }
        if (preg_match('/\$branch\s*=\s*[\'"]?([0-9]+)[\'"]?\s*;/', $src, $m)) {
            $branch = $m[1];
        }
        if ($version === null || $release === null) {
            continue;
        }
        $majorminor = '0.0';
        if (preg_match('/^(\d+\.\d+)/', $release, $mm)) {
            $majorminor = $mm[1];
        }
        return [
            'version' => $version,
            'release' => $release,
            'branch' => $branch ?? str_replace('.', '', $majorminor),
            'major_minor' => $majorminor,
            'is_public' => str_ends_with(dirname($vfile), 'public'),
        ];
    }
    return null;
}

/**
 * Extrae las propiedades de $CFG de config.php sin ejecutar lib/setup.php.
 *
 * @param string $configpath
 * @param string $phpbin
 * @return array{0: array|null, 1: string|null}
 */
function extract_moodle_config_safe(string $configpath, string $phpbin): array {
    $src = file_get_contents($configpath);
    if ($src === false) {
        return [null, "No se pudo leer {$configpath}"];
    }

    // Neutralizar la linea require/include hacia setup.php manteniendo todas las asignaciones $CFG.
    $safe = preg_replace('/\b(?:require|require_once|include|include_once)\s*\([^;]*setup\.php[^;]*\)\s*;/i', '// setup.php omitido;', $src);
    $safe = preg_replace('/\b(?:require|require_once|include|include_once)\s+[^;]*setup\.php[^;]*;/i', '// setup.php omitido;', (string)$safe);

    // Quitar BOM UTF-8, etiqueta de apertura PHP inicial y posible etiqueta de cierre final.
    $body = preg_replace('/^\xEF\xBB\xBF/', '', (string)$safe);
    $body = preg_replace('/^\s*<\?(?:php)?\b/i', '', (string)$body, 1);
    $body = preg_replace('/\?>\s*$/', '', (string)$body, 1);

    // Conservar el valor real de __DIR__ y __FILE__ al evaluar desde /tmp.
    $realcfgdir = var_export(dirname($configpath), true);
    $realcfgfile = var_export($configpath, true);
    $body = str_replace(['__DIR__', '__FILE__'], [$realcfgdir, $realcfgfile], (string)$body);

    $tmpfile = tempnam(sys_get_temp_dir(), 'mcfg_');
    if ($tmpfile === false) {
        return [null, 'No se pudo crear archivo temporal para leer config.php'];
    }
    @chmod($tmpfile, 0600);

    $wrapper = "<?php\n\$CFG = new stdClass();\n" . $body .
        "\necho json_encode((array)\$CFG, JSON_UNESCAPED_UNICODE);\n";
    file_put_contents($tmpfile, $wrapper);

    try {
        [$code, $stdout, $stderr] = run_external_capture([$phpbin, $tmpfile]);
        if ($code !== 0) {
            return [null, trim($stderr !== '' ? $stderr : $stdout)];
        }
        $decoded = json_decode(trim($stdout), true);
        if (!is_array($decoded)) {
            return [null, 'No se pudo decodificar JSON de $CFG'];
        }
        return [$decoded, null];
    } finally {
        @unlink($tmpfile);
    }
}

/**
 * Consulta la API oficial download.moodle.org/api/1.3/updates.php para descubrir la ultima rama estable.
 *
 * @param string|null $explicitbranch
 * @return array|null
 */
function resolve_target_core_release(?string $explicitbranch): ?array {
    // Catalogo de referencia de ramas estables oficiales (respaldo si no hay internet o se especifica rama).
    $knownbranches = [
        'MOODLE_405_STABLE' => ['major_minor' => '4.5', 'branch_code' => '405', 'branch_git' => 'MOODLE_405_STABLE', 'version' => '2024100700', 'release' => '4.5 LTS', 'min_from' => '4.1.2', 'min_php' => '8.1.0', 'max_php' => '8.3.99'],
        'MOODLE_500_STABLE' => ['major_minor' => '5.0', 'branch_code' => '500', 'branch_git' => 'MOODLE_500_STABLE', 'version' => '2025041400', 'release' => '5.0', 'min_from' => '4.2.3', 'min_php' => '8.2.0', 'max_php' => '8.4.99'],
        'MOODLE_501_STABLE' => ['major_minor' => '5.1', 'branch_code' => '501', 'branch_git' => 'MOODLE_501_STABLE', 'version' => '2025100600', 'release' => '5.1', 'min_from' => '4.2.3', 'min_php' => '8.2.0', 'max_php' => '8.4.99'],
        'MOODLE_502_STABLE' => ['major_minor' => '5.2', 'branch_code' => '502', 'branch_git' => 'MOODLE_502_STABLE', 'version' => '2026042000', 'release' => '5.2', 'min_from' => '4.4.0', 'min_php' => '8.3.0', 'max_php' => '8.4.99'],
        'MOODLE_503_STABLE' => ['major_minor' => '5.3', 'branch_code' => '503', 'branch_git' => 'MOODLE_503_STABLE', 'version' => '2026100501', 'release' => '5.3 LTS', 'min_from' => '4.4.0', 'min_php' => '8.3.0', 'max_php' => '8.4.99'],
    ];

    if ($explicitbranch !== null && trim($explicitbranch) !== '') {
        $raw = trim($explicitbranch);
        $key = strtoupper($raw);
        if (isset($knownbranches[$key])) {
            return $knownbranches[$key];
        }
        // Aceptar tambien formato corto ej. '5.2' -> 'MOODLE_502_STABLE'.
        foreach ($knownbranches as $binfo) {
            if ($binfo['major_minor'] === $raw) {
                return $binfo;
            }
        }
        return null;
    }

    // Consultar API oficial de Moodle para detectar la ultima version estable (maturity === 200).
    $raw = http_get_text('https://download.moodle.org/api/1.3/updates.php?branch=5.0&version=2025041400');
    if ($raw !== null) {
        $json = json_decode($raw, true);
        if (is_array($json) && !empty($json['updates']['core'])) {
            $best = null;
            foreach ($json['updates']['core'] as $entry) {
                if ((int)($entry['maturity'] ?? 0) !== 200) {
                    continue; // Ignorar ramas dev/alpha/beta (ej. 6.0dev maturity=50).
                }
                if ($best === null || (float)$entry['version'] > (float)$best['version']) {
                    $best = $entry;
                }
            }
            if ($best !== null) {
                $gitbranch = $best['norelease_index_info']['branch'] ?? 'MOODLE_503_STABLE';
                $release = (string)($best['release'] ?? '5.3 LTS');
                preg_match('/^(\d+\.\d+)/', $release, $mm);
                $majorminor = $mm[1] ?? '5.3';
                $bcode = str_replace('.', '0', $majorminor);
                if (preg_match('/MOODLE_(\d+)_STABLE/', $gitbranch, $bm)) {
                    $bcode = $bm[1];
                }
                return [
                    'major_minor' => $majorminor,
                    'branch_code' => $bcode,
                    'branch_git' => $gitbranch,
                    'version' => (string)$best['version'],
                    'release' => $release,
                    'download' => $best['download'] ?? null,
                    'min_from' => version_compare($majorminor, '5.2', '>=') ? '4.4.0' : '4.2.3',
                    'min_php' => version_compare($majorminor, '5.2', '>=') ? '8.3.0' : '8.2.0',
                    'max_php' => '8.4.99',
                ];
            }
        }
    }

    return $knownbranches['MOODLE_503_STABLE'];
}

/**
 * Calcula la secuencia exacta de saltos LTS oficiales desde Moodle 2.2/3.x/4.x/5.x hasta el objetivo.
 *
 * @param array $current
 * @param array $target
 * @return array{0: array[], 1: string|null}
 */
function compute_upgrade_hops(array $current, array $target): array {
    $cur = $current['major_minor'];
    $tgt = $target['major_minor'];

    if (version_compare($cur, '2.2', '<')) {
        return [[], "Version origen ({$cur}) anterior a Moodle 2.2. Actualice primero manualmente a 2.2."];
    }
    if (version_compare($cur, $tgt, '>')) {
        return [[], "La version instalada ({$cur}) es superior al destino ({$tgt}). No se permite downgrade."];
    }
    if (version_compare($cur, $tgt, '==')) {
        return [[], null];
    }

    // Escalones LTS oficiales verificados segun docs.moodle.org / moodledev.io.
    $ladder = [
        ['major_minor' => '2.7', 'branch_code' => '27', 'branch_git' => 'MOODLE_27_STABLE', 'version' => '2014051200', 'release' => '2.7 LTS', 'min_from' => '2.2', 'min_php' => '5.4.4', 'max_php' => '5.6.99'],
        ['major_minor' => '3.1', 'branch_code' => '31', 'branch_git' => 'MOODLE_31_STABLE', 'version' => '2016052300', 'release' => '3.1 LTS', 'min_from' => '2.7', 'min_php' => '5.4.4', 'max_php' => '7.0.99'],
        ['major_minor' => '3.5', 'branch_code' => '35', 'branch_git' => 'MOODLE_35_STABLE', 'version' => '2018051700', 'release' => '3.5 LTS', 'min_from' => '3.1', 'min_php' => '7.0.0', 'max_php' => '7.2.99'],
        ['major_minor' => '3.9', 'branch_code' => '39', 'branch_git' => 'MOODLE_39_STABLE', 'version' => '2020061500', 'release' => '3.9 LTS', 'min_from' => '3.5', 'min_php' => '7.2.0', 'max_php' => '7.4.99'],
        ['major_minor' => '4.1', 'branch_code' => '401', 'branch_git' => 'MOODLE_401_STABLE', 'version' => '2022112800', 'release' => '4.1 LTS', 'min_from' => '3.9', 'min_php' => '7.4.0', 'max_php' => '8.1.99'],
        ['major_minor' => '4.5', 'branch_code' => '405', 'branch_git' => 'MOODLE_405_STABLE', 'version' => '2024100700', 'release' => '4.5 LTS', 'min_from' => '4.1', 'min_php' => '8.1.0', 'max_php' => '8.3.99'],
    ];

    $hops = [];
    $cursor = $cur;

    // Si la version actual ya cumple el minimo directo del destino (ej. 5.0 -> 5.3 requiere >= 4.4), saltar directo!
    if (version_compare($cursor, $target['min_from'], '>=')) {
        return [[$target], null];
    }

    foreach ($ladder as $step) {
        if (version_compare($cursor, $step['major_minor'], '<') && version_compare($step['major_minor'], $tgt, '<')) {
            $hops[] = $step;
            $cursor = $step['major_minor'];
            if (version_compare($cursor, $target['min_from'], '>=')) {
                break;
            }
        }
    }

    $hops[] = $target;
    return [$hops, null];
}

// =============================================================================
// Descubrimiento, descarga segura y migracion de plugins propios y de terceros.
// =============================================================================

/**
 * Descubre todos los plugins no-core instalados usando core_plugin_manager (>= 2.6)
 * con respaldo de escaneo por sistema de archivos.
 *
 * @param string $moodleroot
 * @param string $phpbin
 * @param string $majorminor
 * @param bool $runsasroot
 * @param string $webuser
 * @return array{0: array[], 1: string|null}
 */
function discover_noncore_plugins(
    string $moodleroot,
    string $phpbin,
    string $majorminor,
    bool $runsasroot,
    string $webuser
): array {
    $probe = <<<'PHP'
define('CLI_SCRIPT', true);
define('CACHE_DISABLE_ALL', true);
require($argv[1] . '/config.php');
$list = [];
if (class_exists('core_plugin_manager')) {
    $pm = core_plugin_manager::instance();
    foreach ($pm->get_plugins() as $type => $plugins) {
        foreach ($plugins as $name => $info) {
            if ($info->is_standard() || empty($info->rootdir) || !is_dir($info->rootdir)) {
                continue;
            }
            $list[] = [
                'component' => $info->component,
                'type' => $type,
                'name' => $name,
                'abspath' => realpath($info->rootdir) ?: $info->rootdir,
                'versiondisk' => (string)($info->versiondisk ?? '0'),
            ];
        }
    }
}
echo json_encode($list, JSON_UNESCAPED_UNICODE);
PHP;

    $tmp = tempnam(sys_get_temp_dir(), 'mplug_');
    if ($tmp !== false) {
        @chmod($tmp, 0644);
        file_put_contents($tmp, "<?php\n" . $probe);
        try {
            $cmd = build_delegated_cmd([$phpbin, $tmp, $moodleroot], $runsasroot, $webuser);
            [$code, $stdout, $stderr] = run_external_capture($cmd);
            if ($code === 0) {
                $trimmed = trim($stdout);
                $decoded = json_decode($trimmed, true);
                if (!is_array($decoded)) {
                    $lines = preg_split('/\R/', $trimmed);
                    if (is_array($lines)) {
                        $decoded = json_decode(trim((string)end($lines)), true);
                    }
                }
                if (is_array($decoded)) {
                    return [$decoded, null];
                }
            }
            return [[], trim($stderr !== '' ? $stderr : $stdout)];
        } finally {
            @unlink($tmp);
        }
    }
    return [[], 'No se pudo crear sonda temporal de plugins.'];
}

/**
 * Consulta la API oficial download.moodle.org/api/1.3/updates.php en bloques de 25 plugins.
 *
 * @param string $branchmajorminor Ej. '5.3'
 * @param string $coreversion
 * @param array[] $plugins
 * @param bool $allowbeta
 * @return array<string, array> [component => ['version', 'download', 'downloadmd5', 'maturity']]
 */
function query_moodle_plugin_updates(string $branchmajorminor, string $coreversion, array $plugins, bool $allowbeta): array {
    $results = [];
    if (empty($plugins)) {
        return $results;
    }

    foreach (array_chunk($plugins, 25) as $chunk) {
        $pairs = [];
        foreach ($chunk as $p) {
            // Pedir desde version 1 para obtener siempre la ultima version disponible para la rama destino.
            $pairs[] = $p['component'] . '@1';
        }
        $url = sprintf(
            'https://download.moodle.org/api/1.3/updates.php?branch=%s&version=%s&plugins=%s',
            rawurlencode($branchmajorminor),
            rawurlencode((string)(int)$coreversion),
            rawurlencode(implode(',', $pairs))
        );
        $raw = http_get_text($url);
        if ($raw === null) {
            continue;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['updates']) || !is_array($data['updates'])) {
            continue;
        }
        foreach ($data['updates'] as $comp => $releases) {
            if ($comp === 'core' || !is_array($releases)) {
                continue;
            }
            $chosen = null;
            foreach ($releases as $rel) {
                $mat = (int)($rel['maturity'] ?? 0);
                if (!$allowbeta && $mat < 200) {
                    continue;
                }
                if (empty($rel['download'])) {
                    continue;
                }
                if ($chosen === null || (float)$rel['version'] > (float)$chosen['version']) {
                    $chosen = $rel;
                }
            }
            if ($chosen !== null) {
                $results[$comp] = [
                    'version' => (string)$chosen['version'],
                    'download' => (string)$chosen['download'],
                    'downloadmd5' => (string)($chosen['downloadmd5'] ?? ''),
                    'maturity' => (int)($chosen['maturity'] ?? 200),
                ];
            }
        }
    }

    return $results;
}

/**
 * Localiza el directorio ancestro existente mas cercano de una ruta (para validar permisos/disco antes de mkdir).
 *
 * @param string $path
 * @return string|null
 */
function find_existing_ancestor_dir(string $path): ?string {
    $cur = rtrim($path, '/\\');
    if ($cur === '') {
        return '/';
    }
    for ($i = 0; $i < 32; $i++) {
        if (is_dir($cur)) {
            return $cur;
        }
        $parent = dirname($cur);
        if ($parent === $cur) {
            return is_dir($cur) ? $cur : null;
        }
        $cur = $parent;
    }
    return null;
}

/**
 * Selecciona automaticamente un directorio de backups escribible fuera del webroot cuando --backup-dir no fue indicado.
 *
 * @param string $runts
 * @param string|null $dataroot
 * @param string $moodleroot
 * @param string $osuser
 * @return array{0: string, 1: string|null} [backupdir, aviso_fallback]
 */
function resolve_default_backup_dir(string $runts, ?string $dataroot, string $moodleroot, string $osuser): array {
    $realroot = realpath($moodleroot);
    $rootprefix = $realroot !== false ? rtrim($realroot, '/') . '/' : null;

    if (is_dir('/var/backups') && is_writable('/var/backups')) {
        return ['/var/backups/moodle-upgrade-' . $runts, null];
    }

    $fallbacks = [];
    if ($dataroot !== null && $dataroot !== '' && is_dir($dataroot) && is_writable($dataroot)) {
        $realdata = realpath($dataroot);
        if ($realdata !== false && ($rootprefix === null || !str_starts_with(rtrim($realdata, '/') . '/', $rootprefix))) {
            $fallbacks[] = rtrim($realdata, '/') . '/moodle_upgrade_backups/moodle-upgrade-' . $runts;
        }
    }
    if (is_dir('/var/tmp') && is_writable('/var/tmp')) {
        $fallbacks[] = '/var/tmp/moodle-upgrade-' . $runts;
    }
    $systmp = rtrim(sys_get_temp_dir(), '/\\');
    if ($systmp !== '' && is_dir($systmp) && is_writable($systmp)) {
        $fallbacks[] = $systmp . '/moodle-upgrade-' . $runts;
    }

    if (!empty($fallbacks)) {
        $chosen = $fallbacks[0];
        $note = "El usuario actual ('{$osuser}') no tiene permisos de escritura en '/var/backups'. " .
            "Se utilizara automaticamente '{$chosen}' para backups y scripts de rollback " .
            "(puede definir otra ubicacion con --backup-dir=RUTA).";
        return [$chosen, $note];
    }

    return ['/var/backups/moodle-upgrade-' . $runts, null];
}

/**
 * Lee estaticamente $plugin->component de un archivo version.php sin ejecutarlo.
 *
 * @param string $versionfile
 * @return string|null
 */
function read_plugin_component_from_version_file(string $versionfile): ?string {
    $raw = @file_get_contents($versionfile, false, null, 0, 16384);
    if ($raw === false) {
        return null;
    }
    if (preg_match('/\$plugin\s*->\s*component\s*=\s*[\'"]([a-z0-9_]+)[\'"]\s*;/i', $raw, $m)) {
        return strtolower($m[1]);
    }
    return null;
}

/**
 * Localiza de forma segura la carpeta raiz real del plugin dentro de un ZIP descomprimido.
 * Soporta:
 *  1) Estandar Moodle.org (<expectedname>/version.php)
 *  2) ZIP plano (version.php en la raiz)
 *  3) Carpeta raiz renombrada (ej. moodle-mod_plenum/, moodle-mod_plenum-v2.0/, Plenum/)
 *  4) Carpeta anidada (hasta profundidad 3) verificando $plugin->component === $expectedcomponent
 *
 * @param string $tmpext
 * @param string $expectedname
 * @param string $expectedcomponent
 * @return array{0: string|null, 1: string|null, 2: string} [rootdir, nota_normalizacion, entradas_raiz]
 */
function locate_extracted_plugin_root(string $tmpext, string $expectedname, string $expectedcomponent): array {
    $expectedcomp = strtolower(trim($expectedcomponent));
    $componentok = static function (string $versionfile) use ($expectedcomp): bool {
        if ($expectedcomp === '') {
            return true;
        }
        $found = read_plugin_component_from_version_file($versionfile);
        return ($found === null || $found === $expectedcomp);
    };

    $entries = @scandir($tmpext);
    $visible = [];
    if (is_array($entries)) {
        foreach ($entries as $e) {
            if ($e === '.' || $e === '..' || $e === '__MACOSX' || $e === '.DS_Store' || $e === 'Thumbs.db') {
                continue;
            }
            $visible[] = $e;
        }
    }
    $entrieslabel = empty($visible) ? '(vacio)' : implode(', ', array_slice($visible, 0, 8));

    // 1. Disposicion estandar: <expectedname>/version.php
    $standard = $tmpext . DIRECTORY_SEPARATOR . $expectedname;
    if (is_dir($standard) && is_file($standard . DIRECTORY_SEPARATOR . 'version.php') && $componentok($standard . DIRECTORY_SEPARATOR . 'version.php')) {
        return [$standard, null, $entrieslabel];
    }

    // 2. Disposicion plana: version.php en la raiz del ZIP
    if (is_file($tmpext . DIRECTORY_SEPARATOR . 'version.php') && $componentok($tmpext . DIRECTORY_SEPARATOR . 'version.php')) {
        return [$tmpext, 'raiz plana del ZIP', $entrieslabel];
    }

    // 3. Unica carpeta de primer nivel (muy comun en releases GitHub/Moodle.org ej. moodle-mod_plenum/)
    $topdirs = [];
    foreach ($visible as $e) {
        if (is_dir($tmpext . DIRECTORY_SEPARATOR . $e)) {
            $topdirs[] = $e;
        }
    }
    if (count($topdirs) === 1) {
        $onlyname = $topdirs[0];
        $onlydir = $tmpext . DIRECTORY_SEPARATOR . $onlyname;
        if (is_file($onlydir . DIRECTORY_SEPARATOR . 'version.php') && $componentok($onlydir . DIRECTORY_SEPARATOR . 'version.php')) {
            return [$onlydir, "carpeta '{$onlyname}' normalizada a '{$expectedname}'", $entrieslabel];
        }
        $nested = $onlydir . DIRECTORY_SEPARATOR . $expectedname;
        if (is_dir($nested) && is_file($nested . DIRECTORY_SEPARATOR . 'version.php') && $componentok($nested . DIRECTORY_SEPARATOR . 'version.php')) {
            return [$nested, "carpeta anidada '{$onlyname}/{$expectedname}'", $entrieslabel];
        }
    }

    // 4. Busqueda acotada (profundidad <= 3) exigiendo coincidencia exacta de $plugin->component
    if ($expectedcomp !== '') {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tmpext, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        $it->setMaxDepth(3);
        $matches = [];
        foreach ($it as $item) {
            if (!$item->isFile() || $item->getFilename() !== 'version.php') {
                continue;
            }
            $vpath = $item->getPathname();
            if (str_contains($vpath, DIRECTORY_SEPARATOR . '__MACOSX' . DIRECTORY_SEPARATOR)) {
                continue;
            }
            $foundcomp = read_plugin_component_from_version_file($vpath);
            if ($foundcomp === $expectedcomp) {
                $matches[] = dirname($vpath);
            }
        }
        if (count($matches) === 1) {
            $rel = ltrim(str_replace($tmpext, '', $matches[0]), '/\\');
            return [$matches[0], "ruta '{$rel}' verificada por \$plugin->component='{$expectedcomp}'", $entrieslabel];
        }
    }

    return [null, null, $entrieslabel];
}

/**
 * Valida lexica y estrictamente que un symlink dentro de un ZIP sea relativo
 * y no escape nunca fuera de la carpeta raiz del plugin ni de la raiz del ZIP.
 *
 * @param string $entryname Ruta del symlink dentro del ZIP (ej. saml2/vendor/.../lib/_autoload.php).
 * @param string $target Destino crudo almacenado en la entrada del ZIP (ej. ../src/_autoload.php).
 * @return bool
 */
function is_safe_internal_zip_symlink(string $entryname, string $target): bool {
    $target = trim($target);
    if (
        $target === '' ||
        str_contains($target, "\0") ||
        str_contains($target, '\\') ||
        str_starts_with($target, '/') ||
        preg_match('/^[A-Za-z]:/', $target)
    ) {
        return false;
    }

    $entryparts = array_values(array_filter(explode('/', ltrim($entryname, '/')), static fn(string $p): bool => $p !== ''));
    if (empty($entryparts)) {
        return false;
    }
    $topsegment = count($entryparts) > 1 ? $entryparts[0] : null;

    // Resolver ruta lexica desde el directorio del symlink.
    $stack = array_slice($entryparts, 0, -1);
    foreach (explode('/', $target) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            if (empty($stack)) {
                return false; // Escapa por encima de la raiz del ZIP.
            }
            array_pop($stack);
        } else {
            $stack[] = $seg;
        }
    }

    if (empty($stack)) {
        return false;
    }
    // Si el plugin viene encapsulado en una carpeta raiz (ej. saml2/...), el destino debe permanecer dentro de ella.
    if ($topsegment !== null && $stack[0] !== $topsegment) {
        return false;
    }
    return true;
}

/**
 * Descarga un ZIP de plugin de Moodle.org, valida MD5 y extrae con proteccion Zip-Slip/Symlink/Zip-Bomb.
 * Permite symlinks relativos internos (ej. Composer/vendor en auth_saml2) validados estrictamente dentro del plugin.
 *
 * @param array $releaseinfo
 * @param string $destpath Ruta destino final del plugin (ej. <root>/public/mod/attendance).
 * @param string $expectedname Nombre esperado de carpeta raiz del plugin (ej. 'attendance').
 * @param string $expectedcomponent Nombre franco del componente (ej. 'mod_plenum') para validar raiz alternativa.
 * @return array{0: bool, 1: string, 2: bool} [ok, mensaje, es_error_seguridad]
 */
function download_and_extract_moodleorg_plugin(
    array $releaseinfo,
    string $destpath,
    string $expectedname,
    string $expectedcomponent = ''
): array {
    if (!class_exists('ZipArchive')) {
        return [false, 'Extension PHP ZipArchive no disponible.', false];
    }

    $tmpzip = tempnam(sys_get_temp_dir(), 'mpzip_');
    $tmpext = sys_get_temp_dir() . '/mpext_' . bin2hex(random_bytes(6));
    if ($tmpzip === false) {
        return [false, 'No se pudo crear archivo temporal ZIP.', false];
    }

    try {
        if (!http_download_file($releaseinfo['download'], $tmpzip)) {
            return [false, "Fallo descarga desde {$releaseinfo['download']}", false];
        }

        if (!empty($releaseinfo['downloadmd5'])) {
            $actualmd5 = md5_file($tmpzip);
            if ($actualmd5 === false || strtolower($actualmd5) !== strtolower($releaseinfo['downloadmd5'])) {
                return [false, "Checksum MD5 invalido (esperado {$releaseinfo['downloadmd5']}, obtenido {$actualmd5})", true];
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpzip) !== true) {
            return [false, 'Archivo ZIP corrupto o ilegible.', false];
        }

        $maxtotalbytes = 250 * 1048576; // Proteccion Zip-Bomb (250 MB max por plugin).
        $totalbytes = 0;
        $internalsymlinks = []; // [entryname => relative_target]

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $entryname = (string)$stat['name'];
            // Anti Zip-Slip: prohibir rutas absolutas, '..' y backslashes.
            if (str_starts_with($entryname, '/') || str_contains($entryname, '..') || str_contains($entryname, '\\')) {
                $zip->close();
                return [false, "Seguridad Zip-Slip: entrada peligrosa '{$entryname}' rechazada.", true];
            }
            // Control de symlinks POSIX (0120000): rechazar escapes/absolutos; permitir solo relativos internos (ej. vendor/).
            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
                $mode = ($attr >> 16) & 0170000;
                if ($mode === 0120000) {
                    $linktarget = $zip->getFromIndex($i);
                    if (!is_string($linktarget) || !is_safe_internal_zip_symlink($entryname, $linktarget)) {
                        $zip->close();
                        return [false, "Seguridad: symlink peligroso o externo detectado dentro del ZIP ('{$entryname}').", true];
                    }
                    $internalsymlinks[$entryname] = trim($linktarget);
                }
            }
            $totalbytes += (int)($stat['size'] ?? 0);
            if ($totalbytes > $maxtotalbytes) {
                $zip->close();
                return [false, 'Seguridad Zip-Bomb: tamano descomprimido supera el limite de 250 MB.', true];
            }
        }

        if (!mkdir($tmpext, 0755, true) || !$zip->extractTo($tmpext)) {
            $zip->close();
            return [false, 'No se pudo extraer el archivo ZIP del plugin.', false];
        }
        $zip->close();

        // Restaurar symlinks relativos internos (ZipArchive::extractTo los vuelca como texto plano)
        // y verificar con realpath() que ninguno apunte fuera de $tmpext (proteccion contra cadenas de symlinks).
        $realtmpext = realpath($tmpext);
        if (!empty($internalsymlinks) && $realtmpext !== false) {
            foreach ($internalsymlinks as $entryname => $linktarget) {
                $fullentry = $tmpext . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entryname);
                if (is_file($fullentry) || is_link($fullentry)) {
                    @unlink($fullentry);
                }
                $entryparent = dirname($fullentry);
                if (!is_dir($entryparent)) {
                    @mkdir($entryparent, 0755, true);
                }
                @symlink($linktarget, $fullentry);
            }
            foreach ($internalsymlinks as $entryname => $linktarget) {
                $fullentry = $tmpext . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entryname);
                $resolved = realpath($fullentry);
                if ($resolved !== false && $resolved !== $realtmpext && !str_starts_with($resolved, $realtmpext . DIRECTORY_SEPARATOR)) {
                    return [false, "Seguridad: symlink '{$entryname}' apunta fuera del directorio del plugin.", true];
                }
            }
        }

        [$extractedplugin, $layoutnote, $entrieslabel] = locate_extracted_plugin_root($tmpext, $expectedname, $expectedcomponent);
        if ($extractedplugin === null) {
            return [
                false,
                "El ZIP no contiene '{$expectedname}/version.php' ni una carpeta valida para '{$expectedcomponent}' (entradas raiz: {$entrieslabel}).",
                false,
            ];
        }

        // Segunda verificacion post-extraccion: si habia symlinks, asegurar que queden dentro de $extractedplugin.
        $realextracted = realpath($extractedplugin);
        if (!empty($internalsymlinks) && $realextracted !== false) {
            foreach ($internalsymlinks as $entryname => $linktarget) {
                $fullentry = $tmpext . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entryname);
                if (!str_starts_with($fullentry, $extractedplugin . DIRECTORY_SEPARATOR)) {
                    continue;
                }
                $resolved = realpath($fullentry);
                if ($resolved !== false && $resolved !== $realextracted && !str_starts_with($resolved, $realextracted . DIRECTORY_SEPARATOR)) {
                    return [false, "Seguridad: symlink '{$entryname}' escapa fuera de la raiz del plugin.", true];
                }
            }
        }

        if (is_dir($destpath)) {
            recursive_delete_dir($destpath);
        }
        $parent = dirname($destpath);
        if (!is_dir($parent)) {
            mkdir($parent, 0755, true);
        }
        recursive_copy_dir($extractedplugin, $destpath);
        if (is_dir($destpath . DIRECTORY_SEPARATOR . '__MACOSX')) {
            recursive_delete_dir($destpath . DIRECTORY_SEPARATOR . '__MACOSX');
        }

        $notes = [];
        if ($layoutnote !== null) {
            $notes[] = $layoutnote;
        }
        if (!empty($internalsymlinks)) {
            $notes[] = count($internalsymlinks) . ' symlink(s) interno(s) validado(s)';
        }
        $extra = empty($notes) ? '' : '; ' . implode('; ', $notes);
        return [true, "Actualizado a v{$releaseinfo['version']} (MD5 verificado{$extra})", false];
    } finally {
        @unlink($tmpzip);
        if (is_dir($tmpext)) {
            recursive_delete_dir($tmpext);
        }
    }
}

/**
 * Parsea el archivo de manifiesto de plugins propios (component|git_url_o_ruta|rama_tag).
 *
 * @param string $filepath
 * @return array{0: array, 1: string|null}
 */
function parse_custom_plugins_manifest(string $filepath): array {
    if (!is_readable($filepath)) {
        return [[], "No se puede leer --custom-plugins-file: '{$filepath}'"];
    }
    $lines = file($filepath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return [[], "Error leyendo --custom-plugins-file: '{$filepath}'"];
    }
    $manifest = [];
    foreach ($lines as $lineno => $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            return [[], "Formato invalido en manifiesto linea " . ($lineno + 1) . " (esperado: component|source|branch)."];
        }
        $manifest[$parts[0]] = [
            'component' => $parts[0],
            'source' => $parts[1],
            'ref' => ($parts[2] ?? '') !== '-' ? ($parts[2] ?? '') : '',
        ];
    }
    return [$manifest, null];
}

/**
 * Instala o actualiza un plugin propio desde Git o carpeta local.
 *
 * @param array $entry
 * @param string $destpath
 * @param string $expectedname
 * @return array{0: bool, 1: string}
 */
function install_custom_plugin_source(array $entry, string $destpath, string $expectedname): array {
    $source = $entry['source'];
    $ref = $entry['ref'];

    // Caso 1: Carpeta local sin URL remota.
    if (is_dir($source) && !preg_match('#^(https?://|ssh://|git@)#i', $source)) {
        if (!is_file(rtrim($source, '/\\') . '/version.php')) {
            return [false, "La ruta local '{$source}' no contiene version.php."];
        }
        if (is_dir($destpath)) {
            recursive_delete_dir($destpath);
        }
        recursive_copy_dir($source, $destpath);
        return [true, "Copiado desde ruta local '{$source}'"];
    }

    // Caso 2: Repositorio Git remoto (con GIT_TERMINAL_PROMPT=0 y '--' anti inyeccion).
    $git = find_binary('git');
    if ($git === null) {
        return [false, "Se requiere 'git' para clonar '{$source}'."];
    }
    if (!preg_match('#^(https?://|ssh://|git@)#i', $source)) {
        return [false, "Esquema de URL Git no permitido: '{$source}'"];
    }

    if (is_dir($destpath)) {
        recursive_delete_dir($destpath);
    }
    $parent = dirname($destpath);
    if (!is_dir($parent)) {
        mkdir($parent, 0755, true);
    }

    $env = array_merge($_ENV, ['GIT_TERMINAL_PROMPT' => '0']);
    $cmd = [$git, 'clone', '--depth', '1'];
    if ($ref !== '') {
        $cmd[] = '--branch';
        $cmd[] = $ref;
    }
    $cmd[] = '--';
    $cmd[] = $source;
    $cmd[] = $destpath;

    [$code, , $err] = run_external_capture($cmd, null, $env);
    if ($code !== 0) {
        return [false, "git clone fallo: " . trim($err)];
    }
    return [true, "Clonado desde Git ({$source}" . ($ref !== '' ? " @ {$ref}" : '') . ")"];
}

/**
 * Actualiza un plugin Git existente in-place (git pull --ff-only).
 *
 * @param string $plugindir
 * @return array{0: bool, 1: string}
 */
function update_git_plugin_inplace(string $plugindir): array {
    $git = find_binary('git');
    if ($git === null) {
        return [false, 'git no instalado'];
    }
    $env = array_merge($_ENV, ['GIT_TERMINAL_PROMPT' => '0']);
    [$code, $out, $err] = run_external_capture([$git, '-C', $plugindir, 'pull', '--ff-only'], null, $env);
    if ($code !== 0) {
        return [false, 'Sin pull automatico (' . trim($err) . '); se conserva copia local'];
    }
    return [true, 'Actualizado via git pull (' . trim(preg_replace('/\s+/', ' ', $out)) . ')'];
}

/**
 * Copia un plugin Git local al nuevo arbol y ejecuta git pull --ff-only.
 *
 * @param string $olddir
 * @param string $newdir
 * @return array{0: bool, 1: string}
 */
function copy_and_update_git_plugin(string $olddir, string $newdir): array {
    recursive_copy_dir($olddir, $newdir);
    return update_git_plugin_inplace($newdir);
}

/**
 * Resuelve el mapa de tipos de plugin del arbol destino (incluye subplugins) y su ruta relativa.
 *
 * @param string $stagingdir
 * @param string $phpbin
 * @param bool $ispublic
 * @return array<string, string>
 */
function resolve_target_plugin_type_paths(string $stagingdir, string $phpbin, bool $ispublic): array {
    $base = $ispublic ? $stagingdir . '/public' : $stagingdir;
    $map = [
        'mod' => 'mod',
        'block' => 'blocks',
        'auth' => 'auth',
        'enrol' => 'enrol',
        'theme' => 'theme',
        'local' => 'local',
        'report' => 'report',
        'format' => 'course/format',
        'tool' => 'admin/tool',
        'qtype' => 'question/type',
        'qbehaviour' => 'question/behaviour',
        'qformat' => 'question/format',
        'qbank' => 'question/bank',
        'filter' => 'filter',
        'editor' => 'lib/editor',
        'repository' => 'repository',
        'portfolio' => 'portfolio',
        'plagiarism' => 'plagiarism',
        'availability' => 'availability/condition',
        'gradereport' => 'grade/report',
        'gradeimport' => 'grade/import',
        'gradeexport' => 'grade/export',
        'gradingform' => 'grade/grading/form',
        'message' => 'message/output',
        'search' => 'search/engine',
        'cachestore' => 'cache/stores',
        'cachelock' => 'cache/locks',
        'calendartype' => 'calendar/type',
        'contenttype' => 'contentbank/contenttype',
        'customfield' => 'customfield/field',
        'dataformat' => 'dataformat',
        'fileconverter' => 'files/converter',
        'media' => 'media/player',
        'mlbackend' => 'lib/mlbackend',
        'payment' => 'payment/gateway',
        'paygw' => 'payment/gateway',
        'profilefield' => 'user/profile/field',
        'webservice' => 'webservice',
        'aiprovider' => 'ai/provider',
        'aiplacement' => 'ai/placement',
        'communication' => 'communication/provider',
        'sms' => 'sms/gateway',
        'assignsubmission' => 'mod/assign/submission',
        'assignfeedback' => 'mod/assign/feedback',
        'quiz' => 'mod/quiz/report',
        'quizaccess' => 'mod/quiz/accessrule',
        'tiny' => 'lib/editor/tiny/plugins',
        'atto' => 'lib/editor/atto/plugins',
        'logstore' => 'admin/tool/log/store',
        'ltisource' => 'mod/lti/source',
        'ltiservice' => 'mod/lti/service',
        'workshopform' => 'mod/workshop/form',
        'workshopallocation' => 'mod/workshop/allocation',
        'workshopeval' => 'mod/workshop/eval',
    ];

    // Enriquecer dinamicamente desde lib/components.json del arbol destino si existe (Moodle 4.x/5.x).
    $compjson = $base . '/lib/components.json';
    if (is_readable($compjson)) {
        $parsed = json_decode((string)file_get_contents($compjson), true);
        if (is_array($parsed) && !empty($parsed['plugintypes'])) {
            foreach ($parsed['plugintypes'] as $ptype => $prel) {
                $map[(string)$ptype] = ltrim((string)$prel, '/');
            }
        }
    }

    return $map;
}

/**
 * Calcula la ruta fisica destino de un plugin dentro de $stagingdir.
 *
 * @param string $stagingdir
 * @param array $plugin
 * @param array $typemap
 * @param bool $ispublic
 * @return string|null
 */
function resolve_plugin_destination_dir(string $stagingdir, array $plugin, array $typemap, bool $ispublic): ?string {
    $type = $plugin['type'];
    $name = $plugin['name'];
    if (!isset($typemap[$type])) {
        return null;
    }
    $prefix = $ispublic ? $stagingdir . '/public/' : $stagingdir . '/';
    return $prefix . trim($typemap[$type], '/') . '/' . $name;
}

// =============================================================================
// Descarga de Moodle core, migracion de config.php, backup BD, .htaccess y rollback.
// =============================================================================

/**
 * Obtiene el arbol limpio de Moodle para un salto via git clone o tarball oficial.
 *
 * @param array $hop
 * @param string $stagingdir
 * @param string $source 'git'|'tarball'
 * @return array{0: bool, 1: string}
 */
function fetch_moodle_core_tree(array $hop, string $stagingdir, string $source): array {
    if (is_dir($stagingdir)) {
        recursive_delete_dir($stagingdir);
    }

    if ($source === 'git') {
        $git = find_binary('git');
        if ($git === null) {
            return [false, 'git no encontrado'];
        }
        $cmd = [
            $git, 'clone',
            '--depth', '1',
            '--branch', $hop['branch_git'],
            '--',
            'https://github.com/moodle/moodle.git',
            $stagingdir,
        ];
        $env = array_merge($_ENV, ['GIT_TERMINAL_PROMPT' => '0']);
        [$code, , $err] = run_external_capture($cmd, null, $env);
        if ($code !== 0) {
            return [false, trim($err)];
        }
        return [true, 'OK'];
    }

    // Tarball oficial download.moodle.org.
    $tgzurl = "https://download.moodle.org/download.php/direct/stable{$hop['branch_code']}/moodle-latest-{$hop['branch_code']}.tgz";
    $tmptgz = tempnam(sys_get_temp_dir(), 'mtgz_');
    $tmpext = sys_get_temp_dir() . '/mext_' . bin2hex(random_bytes(6));
    if ($tmptgz === false) {
        return [false, 'No se pudo crear archivo temporal .tgz'];
    }
    try {
        if (!http_download_file($tgzurl, $tmptgz)) {
            return [false, "No se pudo descargar {$tgzurl}"];
        }
        mkdir($tmpext, 0755, true);
        $tar = find_binary('tar');
        if ($tar === null) {
            return [false, 'tar no disponible'];
        }
        [$code, , $err] = run_external_capture([$tar, '-xzf', $tmptgz, '-C', $tmpext]);
        if ($code !== 0) {
            return [false, 'Error extrayendo tarball: ' . trim($err)];
        }
        if (!is_dir($tmpext . '/moodle')) {
            return [false, 'El tarball no contiene la carpeta moodle/'];
        }
        recursive_copy_dir($tmpext . '/moodle', $stagingdir);
        return [true, 'OK'];
    } finally {
        @unlink($tmptgz);
        if (is_dir($tmpext)) {
            recursive_delete_dir($tmpext);
        }
    }
}

/**
 * Copia config.php preservando toda la configuracion y aplicandole ajustes seguros
 * si se migra a Moodle 5.1+ ($CFG->dirroot) o desde driver legacy mysql.
 *
 * @param string $srcpath
 * @param string $destpath
 * @param bool $ispubliclayout
 * @param string $phpbin
 * @return array{0: bool, 1: string}
 */
function migrate_config_php(string $srcpath, string $destpath, bool $ispubliclayout, string $phpbin): array {
    $content = file_get_contents($srcpath);
    if ($content === false) {
        return [false, "No se pudo leer {$srcpath}"];
    }

    $notes = [];
    $updated = $content;

    // 1. Actualizar driver legacy 'mysql' (Moodle 2.x) a 'mysqli'.
    if (preg_match('/(\$CFG->dbtype\s*=\s*)([\'"])mysql\2(\s*;)/', $updated)) {
        $updated = preg_replace('/(\$CFG->dbtype\s*=\s*)([\'"])mysql\2(\s*;)/', '$1$2mysqli$2$3', $updated);
        $notes[] = "dbtype actualizado mysql -> mysqli";
    }

    // 2. En Moodle 5.1+, un $CFG->dirroot hardcodeado sin /public rompe el autoloading;
    //    comentar la linea para que lib/setup.php resuelva <root>/public automaticamente.
    if ($ispubliclayout && preg_match('/^[ \t]*\$CFG->dirroot\s*=\s*[^;]+;/m', $updated)) {
        $updated = preg_replace_callback(
            '/^([ \t]*)(\$CFG->dirroot\s*=\s*([^;]+);)/m',
            static function (array $m) use (&$notes): string {
                if (str_contains($m[3], '/public')) {
                    return $m[0];
                }
                $notes[] = 'dirroot legado comentado para compatibilidad con /public en 5.1+';
                return $m[1] . '// [upgrade_moodle.php 5.1+] ' . $m[2];
            },
            $updated
        );
    }

    if (file_put_contents($destpath, $updated) === false) {
        return [false, "No se pudo escribir {$destpath}"];
    }
    @chmod($destpath, 0640);

    // Validar sintaxis de config.php resultante con el binario PHP del salto destino.
    [$code, , $err] = run_external_capture([$phpbin, '-l', $destpath]);
    if ($code !== 0) {
        // Restaurar copia exacta sin modificar si fallo php -l.
        copy($srcpath, $destpath);
        return [false, "Error de sintaxis en config.php tras ajuste: " . trim($err)];
    }

    return [true, empty($notes) ? 'Preservado integro y validado (php -l OK)' : implode('; ', $notes) . ' (php -l OK)'];
}

/**
 * Genera .htaccess endurecido en raiz (reescritura transparente hacia /public),
 * public/.htaccess (router r.php) y plantillas Apache/Nginx en $backupdir.
 *
 * @param string $stagingdir
 * @param string $backupdir
 * @param string $moodleroot
 * @param string $wwwroot
 * @param string $phpbin
 * @return void
 */
function write_public_redirect_and_vhost_templates(
    string $stagingdir,
    string $backupdir,
    string $moodleroot,
    string $wwwroot,
    string $phpbin
): void {
    // 1. <moodle_root>/.htaccess endurecido: bloquea archivos sensibles y reescribe transparentemente a public/.
    $roothtaccess = <<<'HTACCESS'
# =============================================================================
# Generado automaticamente por upgrade_moodle.php (Migracion a Moodle 5.1-5.3+ /public)
# Protege los archivos de la raiz y redirige transparentemente el trafico web a /public.
# Recomendacion de produccion: apunte DocumentRoot directamente a <moodle_root>/public.
# =============================================================================
Options -Indexes

# 1. Bloquear acceso HTTP directo a archivos sensibles en la raiz.
<FilesMatch "(?i)^(config(-dist)?\.php|version\.php|Gruntfile\.js|composer\.(json|lock)|package(-lock)?\.json|phpunit\.xml.*|README.*|INSTALL.*|CONTRIBUTING.*|\..+|.*\.(bak|sql|log|sh|md|env))$">
    Require all denied
</FilesMatch>

<IfModule mod_rewrite.c>
    RewriteEngine On

    # 2. Denegar directorios internos fuera de /public (manteniendo /admin/ web via public/admin/).
    RewriteRule ^(?:\.git|vendor|node_modules|lib|admin/cli)(?:/|$) - [F,L]

    # 3. Reescribir transparentemente hacia public/ evitando bucles infinitos.
    RewriteCond %{REQUEST_URI} !^/public(?:/|$)
    RewriteRule ^(.*)$ public/$1 [L,QSA]
</IfModule>
HTACCESS;
    file_put_contents($stagingdir . '/.htaccess', $roothtaccess . "\n");

    // 2. <moodle_root>/public/.htaccess para router r.php de Moodle 5.1+.
    $publichtaccess = <<<'HTACCESS'
# Generado por upgrade_moodle.php: enrutamiento limpio Moodle 5.1-5.3+ (r.php)
Options -Indexes
DirectoryIndex index.php

<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteCond %{REQUEST_FILENAME} -f [OR]
    RewriteCond %{REQUEST_FILENAME} -d
    RewriteRule ^ - [L]
    RewriteRule ^ r.php [L,QSA]
</IfModule>
HTACCESS;
    if (is_dir($stagingdir . '/public')) {
        file_put_contents($stagingdir . '/public/.htaccess', $publichtaccess . "\n");
    }

    // 3. Plantillas de produccion recomendadas (guardadas fuera del webroot, en $backupdir).
    $host = parse_url($wwwroot, PHP_URL_HOST) ?: 'campus.ejemplo.edu';
    $phpver = get_php_binary_version($phpbin) ?? '8.3';
    preg_match('/^(\d+\.\d+)/', $phpver, $pm);
    $phpmm = $pm[1] ?? '8.3';

    $apacheconf = <<<APACHE
# Plantilla recomendada Apache VirtualHost para Moodle 5.1-5.3+ (/public)
<VirtualHost *:443>
    ServerName {$host}
    DocumentRoot {$moodleroot}/public

    <Directory {$moodleroot}/public>
        AllowOverride None
        Require all granted
        DirectoryIndex index.php
        FallbackResource /r.php
    </Directory>

    # Si usa PHP-FPM, evita que rutas virtuales de r.php devuelvan 404:
    <FilesMatch ".+\\.ph(?:ar|p|tml)\$">
        <If "-f %{REQUEST_FILENAME}">
            SetHandler "proxy:unix:/run/php/php{$phpmm}-fpm.sock|fcgi://localhost"
        </If>
    </FilesMatch>
</VirtualHost>
APACHE;
    file_put_contents($backupdir . '/apache_public_vhost.conf', $apacheconf . "\n");

    $nginxconf = <<<NGINX
# Plantilla recomendada Nginx para Moodle 5.1-5.3+ (/public)
server {
    listen 443 ssl http2;
    server_name {$host};
    root {$moodleroot}/public;
    index index.php;

    location / {
        try_files \$uri \$uri/ /r.php?\$query_string;
    }

    location ~ [^/]\.php(/|\$) {
        fastcgi_split_path_info ^(.+\.php)(/.+)\$;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_param PATH_INFO \$fastcgi_path_info;
        fastcgi_pass unix:/run/php/php{$phpmm}-fpm.sock;
    }

    location ~ /\\. {
        deny all;
    }
}
NGINX;
    file_put_contents($backupdir . '/nginx_public.conf', $nginxconf . "\n");
}

/**
 * Respalda la BD completa de forma segura sin exponer credenciales en ps / /proc.
 *
 * @param array $cfg
 * @param string $backupdir
 * @param string $tag
 * @return array{0: string|null, 1: string|null} [dumppath, error]
 */
function backup_database_secure(array $cfg, string $backupdir, string $tag): array {
    $dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
    $dbhost = (string)($cfg['dbhost'] ?? 'localhost');
    $dbname = (string)($cfg['dbname'] ?? '');
    $dbuser = (string)($cfg['dbuser'] ?? '');
    $dbpass = (string)($cfg['dbpass'] ?? '');
    $dbopts = is_array($cfg['dboptions'] ?? null) ? $cfg['dboptions'] : [];
    $dbport = (string)($dbopts['dbport'] ?? '');
    $dbsocket = (string)($dbopts['dbsocket'] ?? '');

    if ($dbname === '') {
        return [null, 'dbname vacio en config.php'];
    }

    if (in_array($dbtype, ['pgsql', 'postgres7'], true)) {
        $pgdump = find_binary('pg_dump');
        $pgrestore = find_binary('pg_restore');
        if ($pgdump === null || $pgrestore === null) {
            return [null, 'pg_dump o pg_restore no encontrados'];
        }

        $dumpfile = "{$backupdir}/db_{$tag}.pgdump";
        $pgpass = tempnam(sys_get_temp_dir(), 'pgpass_');
        if ($pgpass === false) {
            return [null, 'No se pudo crear archivo PGPASSFILE temporal'];
        }
        @chmod($pgpass, 0600);
        $esc = static fn(string $v): string => str_replace(['\\', ':'], ['\\\\', '\\:'], $v);
        $line = sprintf(
            "%s:%s:%s:%s:%s\n",
            $dbhost !== '' ? $esc($dbhost) : '*',
            $dbport !== '' ? $esc($dbport) : '*',
            $esc($dbname),
            $esc($dbuser),
            $esc($dbpass)
        );
        file_put_contents($pgpass, $line);

        try {
            $cmd = [$pgdump, '-Fc', '--no-owner', '-f', $dumpfile];
            if ($dbhost !== '') {
                $cmd[] = '-h';
                $cmd[] = $dbhost;
            }
            if ($dbport !== '') {
                $cmd[] = '-p';
                $cmd[] = $dbport;
            }
            if ($dbuser !== '') {
                $cmd[] = '-U';
                $cmd[] = $dbuser;
            }
            $cmd[] = $dbname;

            $env = array_merge($_ENV, ['PGPASSFILE' => $pgpass]);
            [$code, , $err] = run_external_capture($cmd, null, $env);

            // Fallback automatico v4.8: si pg_dump falla por tablas sin permiso para $CFG->dbuser
            // (ej. tablas institucionales creadas por 'postgres'), reintentar como usuario sistema 'postgres'
            // en PostgreSQL local cuando el orquestador corre como root, escribiendo stdout directo al dumpfile.
            $isPermDenied = preg_match('/permission denied|permiso denegado/i', $err) === 1;
            if (($code !== 0 || !is_file($dumpfile) || filesize($dumpfile) === 0) && $isPermDenied) {
                $localHost = $dbhost !== '' ? $dbhost : 'localhost';
                if (is_local_db_host($localHost) && get_current_os_uid() === 0) {
                    @unlink($dumpfile);
                    $pgRaw = [$pgdump, '-Fc', '--no-owner'];
                    if ($dbport !== '') {
                        $pgRaw[] = '-p';
                        $pgRaw[] = $dbport;
                    }
                    $pgRaw[] = $dbname;
                    $pgDelegated = build_delegated_cmd($pgRaw, true, 'postgres');

                    $pipes = [];
                    $proc = proc_open(
                        $pgDelegated,
                        [0 => ['pipe', 'r'], 1 => ['file', $dumpfile, 'w'], 2 => ['pipe', 'w']],
                        $pipes
                    );
                    if (is_resource($proc)) {
                        fclose($pipes[0]);
                        $fbErr = trim((string)stream_get_contents($pipes[2]));
                        fclose($pipes[2]);
                        $fbCode = proc_close($proc);
                        if ($fbCode === 0 && is_file($dumpfile) && filesize($dumpfile) > 0) {
                            $code = 0;
                            $err = '';
                        } else {
                            $err = trim($err) . ' | Fallback pg_dump como postgres fallo (exit ' . $fbCode . '): ' . $fbErr;
                        }
                    }
                } else {
                    $err = trim($err) . " | Sugerencia: ejecute como root (consola_moodle --root) para fallback automatico como 'postgres', o otorgue GRANT SELECT a '{$dbuser}' sobre las tablas ajenas.";
                }
            }

            if ($code !== 0 || !is_file($dumpfile) || filesize($dumpfile) === 0) {
                return [null, 'pg_dump fallo: ' . trim($err)];
            }
            @chmod($dumpfile, 0600);

            // Verificar integridad estructural del archivo -Fc mediante pg_restore --list.
            [$vcode, , $verr] = run_external_capture([$pgrestore, '--list', $dumpfile]);
            if ($vcode !== 0) {
                return [null, 'Verificacion de integridad pg_restore --list fallo: ' . trim($verr)];
            }
            return [$dumpfile, null];
        } finally {
            @unlink($pgpass);
        }
    }

    if (in_array($dbtype, ['mysqli', 'mariadb', 'mysql'], true)) {
        $dumpbin = find_binary('mysqldump') ?? find_binary('mariadb-dump');
        if ($dumpbin === null) {
            return [null, 'mysqldump/mariadb-dump no encontrado'];
        }

        $dumpfile = "{$backupdir}/db_{$tag}.sql";
        $mycnf = tempnam(sys_get_temp_dir(), 'mycnf_');
        if ($mycnf === false) {
            return [null, 'No se pudo crear defaults-extra-file temporal'];
        }
        @chmod($mycnf, 0600);
        $cnf = "[client]\nuser=\"" . addslashes($dbuser) . "\"\npassword=\"" . addslashes($dbpass) . "\"\n";
        if ($dbhost !== '') {
            $cnf .= "host=\"" . addslashes($dbhost) . "\"\n";
        }
        if ($dbport !== '') {
            $cnf .= "port={$dbport}\n";
        }
        if ($dbsocket !== '') {
            $cnf .= "socket=\"" . addslashes($dbsocket) . "\"\n";
        }
        file_put_contents($mycnf, $cnf);

        try {
            $cmd = [$dumpbin, "--defaults-extra-file={$mycnf}", '--single-transaction', '--routines', '--triggers', '--result-file=' . $dumpfile, $dbname];
            [$code, , $err] = run_external_capture($cmd);
            if ($code !== 0 || !is_file($dumpfile) || filesize($dumpfile) === 0) {
                return [null, 'mysqldump fallo: ' . trim($err)];
            }
            @chmod($dumpfile, 0600);
            return [$dumpfile, null];
        } finally {
            @unlink($mycnf);
        }
    }

    return [null, "Motor BD '{$dbtype}' no soportado para dump automatico."];
}

/**
 * Genera un script ejecutable de rollback sin contrasenas planas.
 *
 * @param string $scriptpath
 * @param string $moodleroot
 * @param string $codebackup
 * @param string $configbackup
 * @param string|null $dbdump
 * @param array $cfg
 * @return void
 */
function write_rollback_script(
    string $scriptpath,
    string $moodleroot,
    string $codebackup,
    string $configbackup,
    ?string $dbdump,
    array $cfg
): void {
    $dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
    $dbname = (string)($cfg['dbname'] ?? '');
    $dbuser = (string)($cfg['dbuser'] ?? '');
    $dbhost = (string)($cfg['dbhost'] ?? 'localhost');

    $dbrestore = "# (No se genero dump de BD en este paso)";
    if ($dbdump !== null && in_array($dbtype, ['pgsql', 'postgres7'], true)) {
        $islocalpg = is_local_db_host($dbhost);
        if ($islocalpg) {
            $dbrestore = <<<SH
echo "Restaurando PostgreSQL local desde {$dbdump}..."
if [ "\$(id -u)" -eq 0 ] && id postgres >/dev/null 2>&1; then
  sudo -u postgres psql -d postgres -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$dbname}' AND pid <> pg_backend_pid();"
  sudo -u postgres psql -d "{$dbname}" -c "DROP SCHEMA public CASCADE; CREATE SCHEMA public AUTHORIZATION \"{$dbuser}\";"
  sudo -u postgres pg_restore --exit-on-error --no-owner --role="{$dbuser}" -d "{$dbname}" "{$dbdump}"
else
  echo "Nota: Exporte PGPASSWORD o configure ~/.pgpass antes de ejecutar (o ejecute este rollback con sudo)."
  psql -h "{$dbhost}" -U "{$dbuser}" -d postgres -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$dbname}' AND pid <> pg_backend_pid();"
  psql -h "{$dbhost}" -U "{$dbuser}" -d "{$dbname}" -c "DROP SCHEMA public CASCADE; CREATE SCHEMA public;"
  pg_restore --exit-on-error --no-owner -h "{$dbhost}" -U "{$dbuser}" -d "{$dbname}" "{$dbdump}"
fi
SH;
        } else {
            $dbrestore = <<<SH
echo "Restaurando PostgreSQL remoto ({$dbhost}) desde {$dbdump}..."
echo "Nota: Exporte PGPASSWORD o configure ~/.pgpass antes de ejecutar."
psql -h "{$dbhost}" -U "{$dbuser}" -d postgres -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$dbname}' AND pid <> pg_backend_pid();"
psql -h "{$dbhost}" -U "{$dbuser}" -d "{$dbname}" -c "DROP SCHEMA public CASCADE; CREATE SCHEMA public;"
pg_restore --exit-on-error --no-owner -h "{$dbhost}" -U "{$dbuser}" -d "{$dbname}" "{$dbdump}"
SH;
        }
    } else if ($dbdump !== null && in_array($dbtype, ['mysqli', 'mariadb', 'mysql'], true)) {
        $dbrestore = <<<SH
echo "Restaurando MySQL/MariaDB desde {$dbdump}..."
mysql -h "{$dbhost}" -u "{$dbuser}" -p "{$dbname}" < "{$dbdump}"
SH;
    }

    $dataroot = rtrim((string)($cfg['dataroot'] ?? ''), '/\\');
    $cachecleanup = $dataroot !== ''
        ? "echo \"Limpiando caches temporales en {$dataroot} (preservando filedir intacto)...\"\n" .
          "rm -rf \"{$dataroot}/cache\"/* \"{$dataroot}/localcache\"/* \"{$dataroot}/muc\"/* 2>/dev/null || true"
        : "# (dataroot no definido)";

    $content = <<<SH
#!/usr/bin/env bash
set -euo pipefail

echo "=== ROLLBACK DE MOODLE ==="
echo "Restaurando codigo desde: {$codebackup}"
if [ ! -d "{$codebackup}" ]; then
  echo "Error: no existe {$codebackup}" >&2
  exit 1
fi

FAILED_DIR="{$moodleroot}.failed.\$(date +%Y%m%d_%H%M%S)"
mv "{$moodleroot}" "\${FAILED_DIR}"
mv "{$codebackup}" "{$moodleroot}"
cp -p "{$configbackup}" "{$moodleroot}/config.php"
if [ -f "\${FAILED_DIR}/admin/cli/upgrade_moodle.php" ] && [ "\${FAILED_DIR}/admin/cli/upgrade_moodle.php" -nt "{$moodleroot}/admin/cli/upgrade_moodle.php" ]; then
  cp -p "\${FAILED_DIR}/admin/cli/upgrade_moodle.php" "{$moodleroot}/admin/cli/upgrade_moodle.php"
fi

{$dbrestore}

{$cachecleanup}

echo "Rollback completado. Recargue PHP-FPM/Apache y verifique el sitio."
SH;

    file_put_contents($scriptpath, $content . "\n");
    @chmod($scriptpath, 0700);
}

/**
 * Preserva los scripts CLI personalizados desarrollados en admin/cli/ (y admin/cli/custom/).
 *
 * @param string $moodleroot
 * @param string $dest
 * @return void
 */
function preserve_custom_cli_scripts(string $moodleroot, string $dest): void {
    $ownscripts = [
        'moodle_cli_console.php',
        'reset_category_courses.php',
        'delete_inactive_users.php',
        'anonymize_users.php',
        'upgrade_moodle.php',
    ];
    if (!is_dir($dest)) {
        mkdir($dest, 0755, true);
    }
    $clidir = $moodleroot . '/admin/cli';
    foreach ($ownscripts as $file) {
        if (is_file($clidir . '/' . $file)) {
            copy($clidir . '/' . $file, $dest . '/' . $file);
        }
    }
    if (is_dir($clidir . '/custom')) {
        recursive_copy_dir($clidir . '/custom', $dest . '/custom');
    }
}

/**
 * Restaura los scripts CLI personalizados en el nuevo arbol descargado.
 *
 * @param string $preserveddir
 * @param string $stagingdir
 * @return void
 */
function restore_custom_cli_scripts(string $preserveddir, string $stagingdir): void {
    $targetcli = $stagingdir . '/admin/cli';
    if (!is_dir($preserveddir) || !is_dir($targetcli)) {
        return;
    }
    foreach (scandir($preserveddir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $src = $preserveddir . '/' . $item;
        $dst = $targetcli . '/' . $item;
        if (is_dir($src)) {
            recursive_copy_dir($src, $dst);
        } else if (is_file($src)) {
            copy($src, $dst);
            @chmod($dst, 0750);
        }
    }
}

// =============================================================================
// Ejecucion de subprocesos, HTTP, FS, barra de progreso y tmux.
// =============================================================================

/**
 * Consulta la version de Moodle actualmente registrada en la tabla {config} (name='version')
 * para detectar actualizaciones previas inconclusas donde el codigo ya avanzo pero la BD no.
 *
 * @param array $cfg
 * @param string $phpbin
 * @return string|null
 */
function detect_moodle_db_version(array $cfg, string $phpbin): ?string {
    $dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
    if (!in_array($dbtype, ['pgsql', 'postgres7', 'mysqli', 'mariadb', 'mysql'], true)) {
        return null;
    }
    $prefix = (string)($cfg['prefix'] ?? 'mdl_');
    if (!preg_match('/^[a-zA-Z0-9_]+$/', $prefix)) {
        return null;
    }

    $probe = <<<'PHP'
$cfg = json_decode(stream_get_contents(STDIN), true);
if (!is_array($cfg)) { exit(1); }
$dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
$host = (string)($cfg['dbhost'] ?? 'localhost');
$dbname = (string)($cfg['dbname'] ?? '');
$user = (string)($cfg['dbuser'] ?? '');
$pass = (string)($cfg['dbpass'] ?? '');
$prefix = (string)($cfg['prefix'] ?? 'mdl_');
if (!preg_match('/^[a-zA-Z0-9_]+$/', $prefix)) { exit(1); }
$opts = is_array($cfg['dboptions'] ?? null) ? $cfg['dboptions'] : [];
$port = $opts['dbport'] ?? '';
$sock = $opts['dbsocket'] ?? '';
$sql = "SELECT value FROM {$prefix}config WHERE name = 'version' LIMIT 1";
try {
    if ($dbtype === 'pgsql' || $dbtype === 'postgres7') {
        if (function_exists('pg_connect')) {
            $baseparts = [];
            if ($port !== '' && $port !== null) { $baseparts[] = "port='" . (int)$port . "'"; }
            if ($dbname !== '') { $baseparts[] = "dbname='" . str_replace("'", "\\'", $dbname) . "'"; }
            if ($user !== '') { $baseparts[] = "user='" . str_replace("'", "\\'", $user) . "'"; }
            if ($pass !== '') { $baseparts[] = "password='" . str_replace("'", "\\'", $pass) . "'"; }
            $attempts = [];
            if (is_string($sock) && $sock !== '') {
                $attempts[] = array_merge(["host='" . str_replace("'", "\\'", $sock) . "'"], $baseparts);
            } else if ($sock === true) {
                $attempts[] = $baseparts;
            }
            if ($host !== '') {
                $attempts[] = array_merge(["host='" . str_replace("'", "\\'", $host) . "'"], $baseparts);
            }
            $attempts[] = $baseparts;
            foreach ($attempts as $parts) {
                $conn = @pg_connect(implode(' ', $parts));
                if ($conn !== false) {
                    $res = @pg_query($conn, $sql);
                    $row = $res ? pg_fetch_row($res) : false;
                    pg_close($conn);
                    if ($row && isset($row[0])) { echo trim((string)$row[0]); exit(0); }
                }
            }
        }
        if (class_exists('PDO')) {
            $dsn = 'pgsql:' . ($host !== '' ? 'host=' . $host . ';' : '') . ($port !== '' && $port !== null ? 'port=' . (int)$port . ';' : '') . 'dbname=' . $dbname;
            $pdo = new PDO($dsn, $user, $pass);
            $val = $pdo->query($sql)->fetchColumn();
            if ($val !== false) { echo trim((string)$val); exit(0); }
        }
    } else if ($dbtype === 'mysqli' || $dbtype === 'mariadb' || $dbtype === 'mysql') {
        $hasMysqlExt = false;
        if (class_exists('mysqli')) {
            $hasMysqlExt = true;
            $m = @new mysqli(
                $host !== '' ? $host : 'localhost',
                $user,
                $pass,
                $dbname,
                ($port !== '' && $port !== null) ? (int)$port : 3306,
                is_string($sock) && $sock !== '' ? $sock : null
            );
            if ($m->connect_errno === 0) {
                $res = $m->query($sql);
                $row = $res ? $res->fetch_row() : null;
                $m->close();
                if ($row && isset($row[0])) { echo trim((string)$row[0]); exit(0); }
            }
        }
        if (class_exists('PDO') && in_array('mysql', PDO::getAvailableDrivers(), true)) {
            $hasMysqlExt = true;
            $dsn = 'mysql:' . (is_string($sock) && $sock !== ''
                ? 'unix_socket=' . $sock . ';'
                : 'host=' . ($host !== '' ? $host : 'localhost') . ';' . (($port !== '' && $port !== null) ? 'port=' . (int)$port . ';' : ''))
                . 'dbname=' . $dbname;
            $pdo = new PDO($dsn, $user, $pass);
            $val = $pdo->query($sql)->fetchColumn();
            if ($val !== false) { echo trim((string)$val); exit(0); }
        }
    }
} catch (Throwable $e) {
    exit(1);
}
exit(1);
PHP;

    $pipes = [];
    $proc = proc_open([$phpbin, '-r', $probe], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($proc)) {
        fwrite($pipes[0], (string)json_encode($cfg));
        fclose($pipes[0]);
        $out = trim((string)stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code === 0 && preg_match('/^\d{10}(?:\.\d+)?$/', $out)) {
            return $out;
        }
    }

    // Respaldo psql en PostgreSQL local como root.
    if (in_array($dbtype, ['pgsql', 'postgres7'], true) && is_local_db_host((string)($cfg['dbhost'] ?? 'localhost')) && get_current_os_uid() === 0) {
        $psql = find_binary('psql');
        $dbname = (string)($cfg['dbname'] ?? '');
        if ($psql !== null && $dbname !== '') {
            $sql = "SELECT value FROM {$prefix}config WHERE name = 'version' LIMIT 1;";
            $cmd = build_delegated_cmd([$psql, '-d', $dbname, '-t', '-A', '-c', $sql], true, 'postgres');
            [$pcode, $pout] = run_external_capture($cmd);
            $pout = trim($pout);
            if ($pcode === 0 && preg_match('/^\d{10}(?:\.\d+)?$/', $pout)) {
                return $pout;
            }
        }
    }

    return null;
}

/**
 * Detecta la version real del servidor de base de datos sin exponer credenciales en argumentos de proceso (ps).
 *
 * @param array $cfg
 * @param string $phpbin
 * @return array{0: string|null, 1: string|null, 2: string|null} [version_numerica, cadena_cruda, error]
 */
function detect_database_server_version(array $cfg, string $phpbin): array {
    $dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
    if (!in_array($dbtype, ['pgsql', 'postgres7', 'mysqli', 'mariadb', 'mysql'], true)) {
        return [null, null, null];
    }
    $ispg = in_array($dbtype, ['pgsql', 'postgres7'], true);

    $probe = <<<'PHP'
$cfg = json_decode(stream_get_contents(STDIN), true);
if (!is_array($cfg)) { fwrite(STDERR, 'cfg invalido'); exit(1); }
$dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
$host = (string)($cfg['dbhost'] ?? 'localhost');
$dbname = (string)($cfg['dbname'] ?? '');
$user = (string)($cfg['dbuser'] ?? '');
$pass = (string)($cfg['dbpass'] ?? '');
$opts = is_array($cfg['dboptions'] ?? null) ? $cfg['dboptions'] : [];
$port = $opts['dbport'] ?? '';
$sock = $opts['dbsocket'] ?? '';
try {
    if ($dbtype === 'pgsql' || $dbtype === 'postgres7') {
        if (function_exists('pg_connect')) {
            $attempts = [];
            $baseparts = [];
            if ($port !== '' && $port !== null) { $baseparts[] = "port='" . (int)$port . "'"; }
            if ($dbname !== '') { $baseparts[] = "dbname='" . str_replace("'", "\\'", $dbname) . "'"; }
            if ($user !== '') { $baseparts[] = "user='" . str_replace("'", "\\'", $user) . "'"; }
            if ($pass !== '') { $baseparts[] = "password='" . str_replace("'", "\\'", $pass) . "'"; }

            if (is_string($sock) && $sock !== '') {
                $attempts[] = array_merge(["host='" . str_replace("'", "\\'", $sock) . "'"], $baseparts);
            } else if ($sock === true) {
                $attempts[] = $baseparts;
            }
            if ($host !== '') {
                $attempts[] = array_merge(["host='" . str_replace("'", "\\'", $host) . "'"], $baseparts);
            }
            $attempts[] = $baseparts;

            foreach ($attempts as $parts) {
                $conn = @pg_connect(implode(' ', $parts));
                if ($conn !== false) {
                    $res = @pg_query($conn, 'SHOW server_version');
                    $row = $res ? pg_fetch_row($res) : false;
                    pg_close($conn);
                    if ($row && isset($row[0])) { echo trim((string)$row[0]); exit(0); }
                }
            }
        }
        if (class_exists('PDO')) {
            $dsn = 'pgsql:' . ($host !== '' ? 'host=' . $host . ';' : '') . ($port !== '' && $port !== null ? 'port=' . (int)$port . ';' : '') . 'dbname=' . $dbname;
            $pdo = new PDO($dsn, $user, $pass);
            echo trim((string)$pdo->query('SHOW server_version')->fetchColumn());
            exit(0);
        }
    } else if ($dbtype === 'mysqli' || $dbtype === 'mariadb' || $dbtype === 'mysql') {
        $hasMysqlDriver = false;
        $lastMysqlErr = '';
        if (class_exists('mysqli')) {
            $hasMysqlDriver = true;
            $m = @new mysqli(
                $host !== '' ? $host : 'localhost',
                $user,
                $pass,
                $dbname,
                ($port !== '' && $port !== null) ? (int)$port : 3306,
                is_string($sock) && $sock !== '' ? $sock : null
            );
            if ($m->connect_errno === 0) {
                $res = $m->query('SELECT VERSION()');
                $row = $res ? $res->fetch_row() : null;
                $ver = ($row && isset($row[0])) ? (string)$row[0] : (string)$m->server_info;
                $m->close();
                if (trim($ver) !== '') { echo trim($ver); exit(0); }
            } else {
                $lastMysqlErr = (string)$m->connect_error;
            }
        }
        if (class_exists('PDO') && in_array('mysql', PDO::getAvailableDrivers(), true)) {
            $hasMysqlDriver = true;
            $dsn = 'mysql:' . (is_string($sock) && $sock !== ''
                ? 'unix_socket=' . $sock . ';'
                : 'host=' . ($host !== '' ? $host : 'localhost') . ';' . (($port !== '' && $port !== null) ? 'port=' . (int)$port . ';' : ''))
                . ($dbname !== '' ? 'dbname=' . $dbname : '');
            $pdo = new PDO($dsn, $user, $pass);
            $ver = trim((string)$pdo->query('SELECT VERSION()')->fetchColumn());
            if ($ver !== '') { echo $ver; exit(0); }
        }
        if (!$hasMysqlDriver) {
            fwrite(STDERR, 'extension PHP mysqli/pdo_mysql no instalada en este binario PHP');
            exit(1);
        }
        if ($lastMysqlErr !== '') {
            fwrite(STDERR, $lastMysqlErr);
            exit(1);
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage());
    exit(1);
}
fwrite(STDERR, 'conexion PHP BD fallo');
exit(1);
PHP;

    $pipes = [];
    $proc = proc_open(
        [$phpbin, '-r', $probe],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $lastErr = null;
    if (is_resource($proc)) {
        fwrite($pipes[0], (string)json_encode($cfg));
        fclose($pipes[0]);
        $out = trim((string)stream_get_contents($pipes[1]));
        $err = trim((string)stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code === 0 && $out !== '' && preg_match('/(\d+\.\d+(?:\.\d+)?)/', $out, $m)) {
            return [$m[1], $out, null];
        }
        $lastErr = $err !== '' ? $err : "codigo {$code}";
    }

    // Respaldo 2 (PostgreSQL): usar psql con PGPASSFILE seguro (mismo metodo probado en pg_dump).
    if ($ispg) {
        $psql = find_binary('psql');
        if ($psql !== null) {
            $host = (string)($cfg['dbhost'] ?? 'localhost');
            $dbname = (string)($cfg['dbname'] ?? '');
            $user = (string)($cfg['dbuser'] ?? '');
            $pass = (string)($cfg['dbpass'] ?? '');
            $opts = is_array($cfg['dboptions'] ?? null) ? $cfg['dboptions'] : [];
            $port = (string)($opts['dbport'] ?? '');
            $pgpass = tempnam(sys_get_temp_dir(), 'pgv_');
            if ($pgpass !== false) {
                @chmod($pgpass, 0600);
                $ep = str_replace(['\\', ':'], ['\\\\', '\\:'], $pass);
                file_put_contents($pgpass, sprintf("*:%s:*:%s:%s\n", $port !== '' ? $port : '*', $user !== '' ? $user : '*', $ep));
                $env = array_merge($_ENV, ['PGPASSFILE' => $pgpass, 'PGCONNECT_TIMEOUT' => '10']);
                $cmd = [$psql, '-t', '-A', '-c', 'SHOW server_version;'];
                if ($host !== '') { $cmd[] = '-h'; $cmd[] = $host; }
                if ($port !== '') { $cmd[] = '-p'; $cmd[] = $port; }
                if ($user !== '') { $cmd[] = '-U'; $cmd[] = $user; }
                if ($dbname !== '') { $cmd[] = '-d'; $cmd[] = $dbname; }
                [$pcode, $pout] = run_external_capture($cmd, null, $env);
                @unlink($pgpass);
                $pout = trim($pout);
                if ($pcode === 0 && $pout !== '' && preg_match('/(\d+\.\d+(?:\.\d+)?)/', $pout, $m)) {
                    return [$m[1], $pout, null];
                }
            }
            // Respaldo 2b (PostgreSQL local como root): consultar como usuario sistema 'postgres' via peer auth.
            if (is_local_db_host($host) && get_current_os_uid() === 0) {
                $pgcmd = build_delegated_cmd([$psql, '-t', '-A', '-c', 'SHOW server_version;'], true, 'postgres');
                [$p2code, $p2out] = run_external_capture($pgcmd);
                $p2out = trim($p2out);
                if ($p2code === 0 && $p2out !== '' && preg_match('/(\d+\.\d+(?:\.\d+)?)/', $p2out, $m)) {
                    return [$m[1], $p2out, null];
                }
            }
        }
        // Respaldo 3 (PostgreSQL local Debian/Ubuntu): inspeccionar cluster online via pg_lsclusters.
        if (is_local_db_host((string)($cfg['dbhost'] ?? 'localhost'))) {
            $pgls = find_binary('pg_lsclusters');
            if ($pgls !== null) {
                [$lcode, $lout] = run_external_capture([$pgls, '-h']);
                if ($lcode === 0 && trim($lout) !== '') {
                    foreach (preg_split('/\R/', trim($lout)) as $line) {
                        $cols = preg_split('/\s+/', trim($line));
                        if (is_array($cols) && count($cols) >= 4 && str_contains($cols[3], 'online') && preg_match('/^\d+(?:\.\d+)?$/', $cols[0])) {
                            $ver = str_contains($cols[0], '.') ? $cols[0] : $cols[0] . '.0';
                            return [$ver, "pg_lsclusters {$cols[0]} {$cols[1]}", null];
                        }
                    }
                }
            }
        }
    } else {
        // Respaldo 2 (MariaDB / MySQL): usar cliente CLI mariadb/mysql con --defaults-extra-file seguro (sin password en ps).
        $host = (string)($cfg['dbhost'] ?? 'localhost');
        $dbname = (string)($cfg['dbname'] ?? '');
        $user = (string)($cfg['dbuser'] ?? '');
        $pass = (string)($cfg['dbpass'] ?? '');
        $opts = is_array($cfg['dboptions'] ?? null) ? $cfg['dboptions'] : [];
        $port = (string)($opts['dbport'] ?? '');
        $sock = is_string($opts['dbsocket'] ?? null) ? (string)$opts['dbsocket'] : '';
        $mycli = find_binary('mariadb') ?? find_binary('mysql');

        if ($mycli !== null) {
            $mycnf = tempnam(sys_get_temp_dir(), 'myv_');
            if ($mycnf !== false) {
                @chmod($mycnf, 0600);
                $escapeIni = static fn(string $v): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
                $lines = ['[client]'];
                if ($sock !== '') {
                    $lines[] = 'socket=' . $escapeIni($sock);
                } else {
                    if ($host !== '') { $lines[] = 'host=' . $escapeIni($host); }
                    if ($port !== '') { $lines[] = 'port=' . (int)$port; }
                }
                if ($user !== '') { $lines[] = 'user=' . $escapeIni($user); }
                if ($pass !== '') { $lines[] = 'password=' . $escapeIni($pass); }
                file_put_contents($mycnf, implode("\n", $lines) . "\n");

                $cmd = [$mycli, "--defaults-extra-file={$mycnf}", '--connect-timeout=10', '-N', '-B', '-e', 'SELECT VERSION();'];
                if ($dbname !== '') { $cmd[] = $dbname; }
                [$mcode, $mout] = run_external_capture($cmd);
                @unlink($mycnf);
                $mout = trim($mout);
                if ($mcode === 0 && $mout !== '' && preg_match('/(\d+\.\d+(?:\.\d+)?)/', $mout, $mm)) {
                    return [$mm[1], $mout, null];
                }
            }

            // Respaldo 2b (MariaDB / MySQL local como root via unix_socket).
            if (is_local_db_host($host) && get_current_os_uid() === 0) {
                [$m2code, $m2out] = run_external_capture([$mycli, '--connect-timeout=10', '-N', '-B', '-e', 'SELECT VERSION();']);
                $m2out = trim($m2out);
                if ($m2code === 0 && $m2out !== '' && preg_match('/(\d+\.\d+(?:\.\d+)?)/', $m2out, $mm)) {
                    return [$mm[1], $m2out, null];
                }
            }
        }

        // Respaldo 3 (MariaDB / MySQL local): inspeccionar version del binario servidor instalado.
        if (is_local_db_host($host)) {
            foreach (['mariadbd', 'mysqld', 'mariadb', 'mysql'] as $cand) {
                $bin = find_binary($cand);
                if ($bin === null) {
                    continue;
                }
                [$vcode, $vout] = run_external_capture([$bin, '--version']);
                $vout = trim($vout);
                if ($vcode === 0 && $vout !== '') {
                    if (preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $vout, $mm)) {
                        return [$mm[1], $vout, null];
                    }
                    if (preg_match('/\bVer\s+(\d+\.\d+\.\d+)/i', $vout, $mm)) {
                        return [$mm[1], $vout, null];
                    }
                }
            }
        }
    }

    return [null, null, $lastErr ?? 'no se pudo detectar version BD'];
}

/**
 * Devuelve la version minima oficial de BD exigida por Moodle para la rama indicada.
 *
 * @param string $dbtype pgsql|mysqli|mariadb
 * @param string $branch Ej. '5.2', '5.3'
 * @return string|null
 */
function get_min_db_version_for_moodle(string $dbtype, string $branch): ?string {
    if ($dbtype === 'pgsql' || $dbtype === 'postgres7') {
        if (version_compare($branch, '5.3', '>=')) {
            return '17.0';
        }
        if (version_compare($branch, '5.2', '>=')) {
            return '16.0';
        }
        if (version_compare($branch, '4.1', '>=')) {
            return '13.0';
        }
        if (version_compare($branch, '3.9', '>=')) {
            return '10.0';
        }
        return '9.6';
    }
    if ($dbtype === 'mysqli' || $dbtype === 'mysql') {
        if (version_compare($branch, '5.0', '>=')) {
            return '8.4.0';
        }
        if (version_compare($branch, '4.1', '>=')) {
            return '8.0.0';
        }
        return '5.7.0';
    }
    if ($dbtype === 'mariadb') {
        if (version_compare($branch, '5.3', '>=')) {
            return '11.4.0';
        }
        if (version_compare($branch, '5.0', '>=')) {
            return '10.11.0';
        }
        if (version_compare($branch, '4.1', '>=')) {
            return '10.6.7';
        }
        return '10.4.0';
    }
    return null;
}

/**
 * Sugiere la rama Moodle estable mas reciente compatible con la version actual de BD.
 *
 * @param string $dbtype
 * @param string $dbver
 * @return string|null
 */
function suggest_max_compatible_moodle_branch(string $dbtype, string $dbver): ?string {
    $candidates = [
        'MOODLE_503_STABLE' => '5.3',
        'MOODLE_502_STABLE' => '5.2',
        'MOODLE_501_STABLE' => '5.1',
        'MOODLE_500_STABLE' => '5.0',
        'MOODLE_405_STABLE' => '4.5',
    ];
    foreach ($candidates as $gitbranch => $mm) {
        $min = get_min_db_version_for_moodle($dbtype, $mm);
        if ($min === null || version_compare($dbver, $min, '>=')) {
            return $gitbranch;
        }
    }
    return null;
}

/**
 * Detecta distribucion Linux, version, codename, gestor de paquetes y estado EOL desde /etc/os-release.
 *
 * @return array
 */
function detect_linux_os_info(): array {
    $info = [
        'id' => 'linux',
        'version_id' => '',
        'codename' => '',
        'pretty_name' => PHP_OS_FAMILY,
        'pkg_mgr' => find_binary('apt-get') !== null ? 'apt' : (find_binary('dnf') !== null ? 'dnf' : 'desconocido'),
        'is_eol' => false,
    ];
    if (!is_readable('/etc/os-release')) {
        return $info;
    }
    $lines = file('/etc/os-release', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return $info;
    }
    $kv = [];
    foreach ($lines as $line) {
        if (!str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $kv[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
    }
    $info['id'] = strtolower($kv['ID'] ?? 'linux');
    $info['version_id'] = (string)($kv['VERSION_ID'] ?? '');
    $info['codename'] = strtolower((string)($kv['VERSION_CODENAME'] ?? ''));
    $info['pretty_name'] = (string)($kv['PRETTY_NAME'] ?? ($info['id'] . ' ' . $info['version_id']));

    if ($info['id'] === 'ubuntu' && $info['version_id'] !== '' && version_compare($info['version_id'], '22.04', '<')) {
        $info['is_eol'] = true;
    } else if ($info['id'] === 'debian' && $info['version_id'] !== '' && version_compare($info['version_id'], '12', '<')) {
        $info['is_eol'] = true;
    } else if (in_array($info['id'], ['centos', 'rhel', 'rocky', 'almalinux'], true) && $info['version_id'] !== '' && version_compare($info['version_id'], '8', '<')) {
        $info['is_eol'] = true;
    }
    return $info;
}

/**
 * Determina si $CFG->dbhost corresponde a un motor de base de datos local en este servidor.
 *
 * @param string $dbhost
 * @return bool
 */
function is_local_db_host(string $dbhost): bool {
    $h = strtolower(trim($dbhost));
    return $h === '' || $h === 'localhost' || $h === '127.0.0.1' || $h === '::1' || str_starts_with($h, '/');
}

/**
 * Devuelve la version menor de PHP recomendada para una rama Moodle determinada.
 *
 * @param string $branch
 * @return string
 */
function recommended_php_minor_for_branch(string $branch): string {
    if (version_compare($branch, '5.2', '>=')) {
        return '8.3';
    }
    if (version_compare($branch, '5.0', '>=')) {
        return '8.2';
    }
    if (version_compare($branch, '4.1', '>=')) {
        return '8.1';
    }
    return '7.4';
}

/**
 * Muestra en --dry-run el plan detallado de remediacion de infraestructura (--auto-fix-preflight).
 *
 * @param array $plan
 * @param array $osinfo
 * @param bool $allowosupgrade
 * @return void
 */
function print_preflight_remediation_plan(array $plan, array $osinfo, bool $allowosupgrade): void {
    out_heading("Plan de Auto-Remediacion Pre-flight (--auto-fix-preflight)");
    out_line("  - SO detectado         : {$osinfo['pretty_name']} (gestor: {$osinfo['pkg_mgr']})");
    out_line("  - Paquetes del SO      : Se ejecutaria actualizacion de seguridad/paquetes del SO ({$osinfo['pkg_mgr']} upgrade).");
    if (!empty($plan['missing_tools'])) {
        out_line("  - Herramientas faltantes: " . implode(', ', array_values($plan['missing_tools'])));
    }
    if (!empty($plan['php_targets'])) {
        foreach ($plan['php_targets'] as $br => $spec) {
            out_line("  - PHP para Moodle {$br}  : Instalar/completar PHP {$spec['minor']} y extensiones (" . implode(', ', $spec['extensions']) . ").");
        }
    }
    if (!empty($plan['php_max_input_vars'])) {
        out_line("  - php.ini              : Ajustar max_input_vars = 5000 en CLI/FPM/Apache (con respaldo .bak previo).");
    }
    if (is_array($plan['db_upgrade'])) {
        $db = $plan['db_upgrade'];
        if (!empty($db['is_local'])) {
            out_line("  - Motor BD local       : Actualizar {$db['dbtype']} {$db['current']} -> >= {$db['required']} (con dump completo previo).");
        } else {
            out_line("  - Motor BD remoto      : NO se puede actualizar localmente (actualice el servidor remoto o use --target-branch={$db['max_compat']}).");
        }
    }
    if (!empty($plan['os_eol'])) {
        out_line(
            "  - Rama SO EOL          : " .
            ($allowosupgrade
                ? "Se autorizo --allow-os-upgrade: se intentara actualizacion mayor del SO (saldra con exit 10 para reiniciar)."
                : "SO en EOL detectado; se generara os_upgrade_helper.sh (pase --allow-os-upgrade si desea ejecutarlo automaticamente).")
        );
    }
}

/**
 * Ejecuta la auto-remediacion de infraestructura (SO, herramientas, PHP, max_input_vars y BD local).
 *
 * @param array $plan
 * @param array $osinfo
 * @param array $cfg
 * @param string $backupdir
 * @param array<string, string> $phpmap
 * @param bool $allowosupgrade
 * @return array{0: bool, 1: bool, 2: string[]} [ok, requiere_reinicio, log]
 */
function execute_preflight_remediation(
    array $plan,
    array $osinfo,
    array $cfg,
    string $backupdir,
    array &$phpmap,
    bool $allowosupgrade,
    bool $useinlinebar = false,
    bool $skipdbbackup = false
): array {
    $log = [];
    $pkgmgr = $osinfo['pkg_mgr'];
    $aptenv = array_merge($_ENV, ['DEBIAN_FRONTEND' => 'noninteractive', 'NEEDRESTART_MODE' => 'a']);
    $needsosmajorupgrade = false;

    if (!in_array($pkgmgr, ['apt', 'dnf'], true)) {
        $log[] = "Gestor de paquetes no soportado para auto-remediacion ({$pkgmgr}); actualice los requisitos manualmente.";
        return [false, false, $log];
    }

    // 1. Actualizacion de indices y paquetes menores de seguridad del SO + herramientas faltantes.
    out_line("[Remediacion 1/4] Actualizando indices de paquetes del SO y herramientas CLI...");
    if ($pkgmgr === 'apt') {
        run_external(['apt-get', 'update'], null, $aptenv, true);
        run_external(
            ['apt-get', 'upgrade', '-y', '-o', 'Dpkg::Options::=--force-confdef', '-o', 'Dpkg::Options::=--force-confold'],
            null,
            $aptenv,
            true
        );
        $basepkgs = array_unique(array_merge(
            ['ca-certificates', 'curl', 'gnupg', 'lsb-release', 'unzip'],
            array_values($plan['missing_tools'])
        ));
        run_external(array_merge(['apt-get', 'install', '-y'], $basepkgs), null, $aptenv, true);
        $log[] = "Paquetes base del SO actualizados y herramientas verificadas: " . implode(', ', $basepkgs);
    } else {
        run_external(['dnf', 'upgrade', '-y'], null, null, true);
        $basepkgs = array_unique(array_merge(['ca-certificates', 'curl', 'unzip'], array_values($plan['missing_tools'])));
        run_external(array_merge(['dnf', 'install', '-y'], $basepkgs), null, null, true);
        $log[] = "Paquetes base del SO actualizados (dnf) y herramientas verificadas.";
    }

    // 2. Remediar version de PHP y extensiones obligatorias para cada salto.
    if (!empty($plan['php_targets'])) {
        out_line("[Remediacion 2/4] Instalando/completando binarios PHP y extensiones requeridas...");
        $dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
        $installedminors = [];
        foreach ($plan['php_targets'] as $branch => $spec) {
            $minor = $spec['minor'];
            if (!isset($installedminors[$minor])) {
                [$phpok, $phpmsg] = remediate_php_packages($minor, $dbtype, $osinfo, $aptenv);
                $installedminors[$minor] = $phpok;
                $log[] = "PHP {$minor}: {$phpmsg}";
            }
            $newbin = "/usr/bin/php{$minor}";
            if (is_executable($newbin)) {
                $phpmap[$branch] = $newbin;
            }
        }
    } else {
        $log[] = "Binarios PHP y extensiones ya cumplian los requisitos.";
    }

    // 3. Remediar max_input_vars >= 5000 en php.ini (CLI, FPM y Apache2) con respaldo previo.
    $minorsforini = array_unique(array_merge(
        array_values($plan['php_max_input_vars']),
        array_map(static fn(array $s): string => $s['minor'], array_values($plan['php_targets']))
    ));
    if (!empty($minorsforini)) {
        out_line("[Remediacion 3/4] Configurando max_input_vars = 5000 en archivos php.ini...");
        $edited = remediate_php_max_input_vars($minorsforini, $backupdir, $useinlinebar);
        $log[] = empty($edited)
            ? "No se requirieron cambios adicionales en php.ini."
            : "max_input_vars=5000 aplicado en: " . implode(', ', $edited);
    }

    // 4. Remediar version del motor de base de datos local (PostgreSQL / MariaDB / MySQL).
    if (is_array($plan['db_upgrade'])) {
        $db = $plan['db_upgrade'];
        out_line("[Remediacion 4/4] Verificando actualizacion del motor de BD ({$db['dbtype']} {$db['current']} -> >= {$db['required']})...");
        if (empty($db['is_local'])) {
            $log[] = "BD remota ('{$cfg['dbhost']}'): no se modifica localmente. Actualice el servidor remoto o use --target-branch={$db['max_compat']}.";
        } else {
            [$dbok, $dbmsg, $needsos] = remediate_local_database($db, $cfg, $osinfo, $backupdir, $aptenv, $useinlinebar, $skipdbbackup);
            $log[] = "BD {$db['dbtype']}: {$dbmsg}";
            if ($needsos) {
                $needsosmajorupgrade = true;
            }
        }
    }

    // 5. Generacion de helper de actualizacion mayor del SO (y ejecucion solo si --allow-os-upgrade).
    if (!empty($osinfo['is_eol']) || $needsosmajorupgrade) {
        $helperscript = write_os_upgrade_helper_script($backupdir, $osinfo);
        $log[] = "Script guia de actualizacion mayor del SO generado en: {$helperscript}";
        if ($allowosupgrade) {
            if ($osinfo['id'] === 'ubuntu' && $pkgmgr === 'apt') {
                out_line("[Remediacion SO] Ejecutando actualizacion mayor de Ubuntu LTS (--allow-os-upgrade)...");
                run_external(['apt-get', 'install', '-y', 'update-manager-core'], null, $aptenv, true);
                $relcfg = '/etc/update-manager/release-upgrades';
                if (is_file($relcfg)) {
                    @copy($relcfg, $backupdir . '/release-upgrades.bak');
                    $rawrel = (string)file_get_contents($relcfg);
                    $rawrel = (string)preg_replace('/^Prompt\s*=.*$/m', 'Prompt=lts', $rawrel);
                    file_put_contents($relcfg, $rawrel);
                }
                run_external(
                    ['apt-get', 'dist-upgrade', '-y', '-o', 'Dpkg::Options::=--force-confdef', '-o', 'Dpkg::Options::=--force-confold'],
                    null,
                    $aptenv,
                    true
                );
                run_external(['apt-get', 'autoremove', '-y'], null, $aptenv, true);
                $dorelease = find_binary('do-release-upgrade');
                if ($dorelease === null) {
                    $log[] = "No se encontro 'do-release-upgrade'; ejecute manualmente: bash {$helperscript}";
                    return [false, false, $log];
                }
                $dcode = run_external([$dorelease, '-f', 'DistUpgradeViewNonInteractive'], null, $aptenv, true);
                if ($dcode === 0) {
                    $log[] = "Actualizacion mayor de Ubuntu completada; se requiere reinicio ('sudo reboot') antes de continuar.";
                    return [true, true, $log];
                }
                $log[] = "do-release-upgrade devolvio codigo {$dcode}. Revise la salida o ejecute interactivamente: sudo do-release-upgrade";
                return [false, false, $log];
            }
            $log[] = "La actualizacion mayor automatica solo soporta Ubuntu LTS via do-release-upgrade; ejecute manualmente: bash {$helperscript}";
        }
    }

    return [true, false, $log];
}

/**
 * Instala la version de PHP requerida y sus extensiones Moodle 5.x (Debian/Ubuntu via Sury/PPA, RHEL via dnf).
 *
 * @param string $minor Ej. '8.3'
 * @param string $dbtype
 * @param array $osinfo
 * @param array $aptenv
 * @return array{0: bool, 1: string}
 */
function remediate_php_packages(string $minor, string $dbtype, array $osinfo, array $aptenv): array {
    $pkgmgr = $osinfo['pkg_mgr'];
    $dbext = in_array($dbtype, ['pgsql', 'postgres7'], true) ? 'pgsql' : 'mysql';

    if ($pkgmgr === 'apt') {
        [$chkcode] = run_external_capture(['apt-cache', 'show', "php{$minor}-cli"]);
        if ($chkcode !== 0) {
            if ($osinfo['id'] === 'ubuntu') {
                run_external(['apt-get', 'install', '-y', 'software-properties-common'], null, $aptenv, true);
                if (find_binary('add-apt-repository') !== null) {
                    run_external(['add-apt-repository', '-y', 'ppa:ondrej/php'], null, $aptenv, true);
                    run_external(['apt-get', 'update'], null, $aptenv, true);
                }
            } else if ($osinfo['id'] === 'debian' && $osinfo['codename'] !== '') {
                $keyring = '/usr/share/keyrings/sury-php.gpg';
                if (http_download_file('https://packages.sury.org/php/apt.gpg', $keyring)) {
                    @chmod($keyring, 0644);
                    file_put_contents(
                        '/etc/apt/sources.list.d/sury-php.list',
                        "deb [signed-by={$keyring}] https://packages.sury.org/php/ {$osinfo['codename']} main\n"
                    );
                    run_external(['apt-get', 'update'], null, $aptenv, true);
                }
            }
        }

        $pkgs = [
            "php{$minor}-cli",
            "php{$minor}-common",
            "php{$minor}-curl",
            "php{$minor}-zip",
            "php{$minor}-gd",
            "php{$minor}-intl",
            "php{$minor}-mbstring",
            "php{$minor}-xml",
            "php{$minor}-soap",
            "php{$minor}-opcache",
            "php{$minor}-readline",
            "php{$minor}-{$dbext}",
        ];
        if (is_dir('/etc/php') && !empty(glob('/etc/php/*/fpm'))) {
            $pkgs[] = "php{$minor}-fpm";
        }
        if (find_binary('apache2') !== null && !empty(glob('/etc/apache2/mods-enabled/php*.load'))) {
            $pkgs[] = "libapache2-mod-php{$minor}";
        }
        $code = run_external(array_merge(['apt-get', 'install', '-y'], $pkgs), null, $aptenv, true);
        if ($code !== 0) {
            return [false, "No se pudieron instalar todos los paquetes de PHP {$minor} (exit {$code})."];
        }
        return [true, "Paquetes instalados (" . implode(', ', $pkgs) . ")"];
    }

    if ($pkgmgr === 'dnf') {
        $pkgs = ['php-cli', 'php-common', 'php-curl', 'php-zip', 'php-gd', 'php-intl', 'php-mbstring', 'php-xml', 'php-soap', 'php-sodium', 'php-opcache', "php-{$dbext}"];
        $code = run_external(array_merge(['dnf', 'install', '-y'], $pkgs), null, null, true);
        return [$code === 0, $code === 0 ? "Paquetes PHP instalados via dnf" : "dnf install PHP devolvio exit {$code}"];
    }

    return [false, "Gestor '{$pkgmgr}' no soportado."];
}

/**
 * Configura max_input_vars = 5000 en los php.ini de CLI, FPM y Apache2 con respaldo .bak previo.
 *
 * @param string[] $minors
 * @param string $backupdir
 * @return string[] Lista de archivos modificados.
 */
function remediate_php_max_input_vars(array $minors, string $backupdir, bool $useinlinebar = false): array {
    $candidates = [];
    foreach ($minors as $m) {
        foreach (['cli', 'fpm', 'apache2'] as $sapi) {
            $p = "/etc/php/{$m}/{$sapi}/php.ini";
            if (is_file($p) && is_writable($p)) {
                $candidates[$p] = $p;
            }
        }
    }
    if (is_file('/etc/php.ini') && is_writable('/etc/php.ini')) {
        $candidates['/etc/php.ini'] = '/etc/php.ini';
    }

    $modified = [];
    $needsreload = [];
    foreach ($candidates as $ini) {
        $raw = file_get_contents($ini);
        if ($raw === false) {
            continue;
        }
        if (preg_match('/^\s*max_input_vars\s*=\s*(\d+)/m', $raw, $m) && (int)$m[1] >= 5000) {
            continue;
        }
        @copy($ini, $backupdir . '/phpini_' . md5($ini) . '.bak');
        if (preg_match('/^\s*;?\s*max_input_vars\s*=.*$/m', $raw)) {
            $updated = (string)preg_replace('/^\s*;?\s*max_input_vars\s*=.*$/m', 'max_input_vars = 5000', $raw, 1);
        } else {
            $updated = rtrim($raw) . "\nmax_input_vars = 5000\n";
        }
        if (file_put_contents($ini, $updated) !== false) {
            $modified[] = $ini;
            if (str_contains($ini, '/fpm/') && preg_match('#/etc/php/([^/]+)/fpm/#', $ini, $fm)) {
                $needsreload["php{$fm[1]}-fpm"] = true;
            } else if (str_contains($ini, '/apache2/')) {
                $needsreload['apache2'] = true;
            }
        }
    }

    $systemctl = find_binary('systemctl');
    if ($systemctl !== null) {
        foreach (array_keys($needsreload) as $svc) {
            start_phase_spinner("Recargando servicio {$svc}", $useinlinebar);
            $rc = run_external([$systemctl, 'reload', $svc], null, null, false);
            stop_phase_spinner("  [" . ($rc === 0 ? 'OK' : 'AVISO') . "] Recarga de {$svc} (exit {$rc})");
        }
    }

    return $modified;
}

/**
 * Formatea una cantidad de bytes en unidad legible (B, KB, MB, GB).
 *
 * @param int $bytes
 * @return string
 */
function format_bytes_human(int $bytes): string {
    if ($bytes >= 1073741824) {
        return sprintf('%.2f GB', $bytes / 1073741824);
    }
    if ($bytes >= 1048576) {
        return sprintf('%.1f MB', $bytes / 1048576);
    }
    if ($bytes >= 1024) {
        return sprintf('%.1f KB', $bytes / 1024);
    }
    return "{$bytes} B";
}

/**
 * Extrae las lineas mas relevantes de error (FATAL/ERROR) desde stderr evitando inundar con WARNINGs de collation.
 *
 * @param string $stderr
 * @param int $maxlen
 * @return string
 */
function extract_error_summary(string $stderr, int $maxlen = 320): string {
    $lines = preg_split('/\R/', trim($stderr)) ?: [];
    $critical = [];
    foreach ($lines as $ln) {
        $t = trim($ln);
        if ($t === '') {
            continue;
        }
        if (preg_match('/\b(FATAL|ERROR|error:|fallo|falló|No space left|Permission denied|could not|failed)\b/i', $t)) {
            $critical[] = $t;
        }
    }
    $picked = !empty($critical) ? implode(' | ', array_slice($critical, -3)) : trim(preg_replace('/\s+/', ' ', $stderr) ?? $stderr);
    if (strlen($picked) > $maxlen) {
        $picked = '...' . substr($picked, -($maxlen - 3));
    }
    return $picked;
}

/**
 * Ejecuta un volcado de BD redirigiendo stdout a archivo con spinner animado, tamano en vivo y captura de stderr.
 *
 * @param string[] $cmd
 * @param string $outfile
 * @param string $label
 * @param bool $useinlinebar
 * @return array{0: int, 1: string, 2: int} [exitcode, stderr, bytes]
 */
function run_dump_to_file_with_spinner(array $cmd, string $outfile, string $label, bool $useinlinebar): array {
    start_phase_spinner($label, $useinlinebar);
    $started = microtime(true);
    $lastHeartbeat = $started;

    $pipes = [];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outfile, 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        stop_phase_spinner("  [ERROR] {$label}: no se pudo iniciar el proceso (proc_open fallo).");
        return [1, 'proc_open fallo', 0];
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[2], false);
    $stderrOpen = true;
    $err = '';
    $capturedExit = null;

    while (true) {
        if ($stderrOpen) {
            $read = [$pipes[2]];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 120000);
            if ($ready !== false && $ready > 0) {
                $chunk = fread($pipes[2], 8192);
                if ($chunk !== false && $chunk !== '') {
                    $err .= $chunk;
                    if (strlen($err) > 16384) {
                        $err = substr($err, -16384);
                    }
                }
                if ($chunk === false || ($chunk === '' && feof($pipes[2]))) {
                    fclose($pipes[2]);
                    $stderrOpen = false;
                }
            } else if (feof($pipes[2])) {
                fclose($pipes[2]);
                $stderrOpen = false;
            }
        } else {
            usleep(120000);
        }

        $status = proc_get_status($proc);
        if (!$status['running'] && $capturedExit === null && isset($status['exitcode']) && (int)$status['exitcode'] >= 0) {
            $capturedExit = (int)$status['exitcode'];
        }

        clearstatcache(true, $outfile);
        $bytes = is_file($outfile) ? (int)filesize($outfile) : 0;
        $sizeStr = format_bytes_human($bytes);

        if ($useinlinebar) {
            tick_progress_spinner("{$sizeStr} escritos");
        } else {
            $now = microtime(true);
            if (($now - $lastHeartbeat) >= 15.0) {
                $elapsed = max(0, (int)floor($now - $started));
                $mmss = sprintf('%02d:%02d', intdiv($elapsed, 60), $elapsed % 60);
                out_line("  [en curso {$mmss}] {$label}: {$sizeStr} escritos...");
                $lastHeartbeat = $now;
            }
        }

        if (!$status['running'] && !$stderrOpen) {
            break;
        }
    }

    if ($stderrOpen) {
        fclose($pipes[2]);
    }
    $closeCode = proc_close($proc);
    $exitcode = ($capturedExit !== null) ? $capturedExit : $closeCode;

    clearstatcache(true, $outfile);
    $finalBytes = is_file($outfile) ? (int)filesize($outfile) : 0;
    $finalSize = format_bytes_human($finalBytes);
    $elapsed = max(0, (int)floor(microtime(true) - $started));
    $mmss = sprintf('%02d:%02d', intdiv($elapsed, 60), $elapsed % 60);

    if ($exitcode === 0) {
        stop_phase_spinner("  [OK] {$label} ({$finalSize} en {$mmss})");
    } else {
        $errClean = extract_error_summary($err, 260);
        stop_phase_spinner("  [ERROR] {$label} fallo (exit {$exitcode}, {$mmss})" . ($errClean !== '' ? ": {$errClean}" : '.'));
    }

    return [$exitcode, trim($err), $finalBytes];
}

/**
 * Actualiza un motor de BD local (PostgreSQL via PGDG + pg_upgradecluster, MariaDB/MySQL via apt/dnf).
 *
 * @param array $db
 * @param array $cfg
 * @param array $osinfo
 * @param string $backupdir
 * @param array $aptenv
 * @param bool $useinlinebar
 * @return array{0: bool, 1: string, 2: bool} [ok, mensaje, requiere_upgrade_so]
 */
function remediate_local_database(
    array $db,
    array $cfg,
    array $osinfo,
    string $backupdir,
    array $aptenv,
    bool $useinlinebar = false,
    bool $skipdbbackup = false
): array {
    $dbtype = $db['dbtype'];
    $pkgmgr = $osinfo['pkg_mgr'];
    $reqmajor = explode('.', $db['required'])[0];

    // --- PostgreSQL en Debian / Ubuntu ---
    if (in_array($dbtype, ['pgsql', 'postgres7'], true) && $pkgmgr === 'apt') {
        $targetpkg = "postgresql-{$reqmajor}";
        start_phase_spinner("[BD 1/5] Verificando disponibilidad de '{$targetpkg}' en repositorios APT", $useinlinebar);
        [$chkcode] = run_external_capture(['apt-cache', 'show', $targetpkg]);
        stop_phase_spinner("  [BD 1/5] Paquete '{$targetpkg}': " . ($chkcode === 0 ? 'disponible en repositorios actuales' : 'no encontrado aun; configurando repositorio PGDG...'));

        // Si no existe en repos actuales, configurar repositorio oficial PGDG (y apt-archive.postgresql.org para distros EOL como Ubuntu 20.04 focal).
        if ($chkcode !== 0 && $osinfo['codename'] !== '') {
            $pgdgdir = '/usr/share/postgresql-common/pgdg';
            if (!is_dir($pgdgdir)) {
                @mkdir($pgdgdir, 0755, true);
            }
            $pgkey = $pgdgdir . '/apt.postgresql.org.asc';
            $keyok = is_file($pgkey);
            if (!$keyok) {
                start_phase_spinner("Descargando clave GPG oficial de PostgreSQL (PGDG)", $useinlinebar);
                $keyok = http_download_file('https://www.postgresql.org/media/keys/ACCC4CF8.asc', $pgkey);
                stop_phase_spinner("  [" . ($keyok ? 'OK' : 'ERROR') . "] Clave GPG oficial PGDG");
            }
            if ($keyok) {
                @chmod($pgkey, 0644);
                $repourls = !empty($osinfo['is_eol'])
                    ? ['https://apt-archive.postgresql.org/pub/repos/apt', 'https://apt.postgresql.org/pub/repos/apt']
                    : ['https://apt.postgresql.org/pub/repos/apt', 'https://apt-archive.postgresql.org/pub/repos/apt'];
                foreach ($repourls as $repourl) {
                    out_line("  [BD 1/5] Probando repositorio PGDG: {$repourl} ({$osinfo['codename']}-pgdg)...");
                    file_put_contents(
                        '/etc/apt/sources.list.d/pgdg.list',
                        "deb [signed-by={$pgkey}] {$repourl} {$osinfo['codename']}-pgdg main\n"
                    );
                    run_external(['apt-get', 'update'], null, $aptenv, true);
                    start_phase_spinner("Comprobando paquete '{$targetpkg}' en {$repourl}", $useinlinebar);
                    [$chkcode] = run_external_capture(['apt-cache', 'show', $targetpkg]);
                    stop_phase_spinner("  [" . ($chkcode === 0 ? 'OK' : 'AVISO') . "] Paquete '{$targetpkg}' " . ($chkcode === 0 ? 'encontrado' : 'no disponible en este espejo'));
                    if ($chkcode === 0) {
                        break;
                    }
                }
            }
        }

        if ($chkcode !== 0) {
            return [
                false,
                "El paquete '{$targetpkg}' no esta disponible para '{$osinfo['pretty_name']}'" .
                (!empty($osinfo['is_eol']) ? " porque esta version del SO llego a EOL (requiere actualizar el SO primero con --allow-os-upgrade, o usar --target-branch={$db['max_compat']})." : "."),
                !empty($osinfo['is_eol']),
            ];
        }

        // Asegurar que el cluster PostgreSQL local este online bajo systemd (recupera instancias huerfanas con hba_file temporal).
        $pgrecov = ensure_local_pg_cluster_online(explode('.', $db['current'])[0]);
        if ($pgrecov !== null) {
            out_line("  [BD Recuperacion] {$pgrecov}");
        }

        // Respaldo acotado y comprimido antes de actualizar PostgreSQL: solo roles globales + BD objetivo de Moodle
        // (evita volcar en texto plano otras BDs ajenas del servidor; ademas pg_upgradecluster preserva intacto el cluster anterior).
        if ($skipdbbackup) {
            out_line("  [BD 2/5] Respaldo previo omitido por --skip-db-backup (pg_upgradecluster conserva intacto el cluster anterior).");
        } else {
            $pgdumpall = find_binary('pg_dumpall');
            if ($pgdumpall !== null) {
                $globalsfile = $backupdir . "/pg_globals_pre_pg{$reqmajor}.sql";
                $gcmd = build_delegated_cmd([$pgdumpall, '--globals-only'], true, 'postgres');
                [$gcode, $gerr] = run_dump_to_file_with_spinner(
                    $gcmd,
                    $globalsfile,
                    "[BD 2/5] Respaldando roles y configuracion global PostgreSQL (--globals-only)",
                    $useinlinebar
                );
                if ($gcode !== 0) {
                    @unlink($globalsfile);
                    $errline = extract_error_summary($gerr, 320);
                    return [
                        false,
                        "Respaldo de roles globales pg_dumpall --globals-only fallo (exit {$gcode})" . ($errline !== '' ? ": {$errline}" : '') . ". Se cancelo la actualizacion de PostgreSQL.",
                        false,
                    ];
                }
                if (is_file($globalsfile)) {
                    @chmod($globalsfile, 0600);
                }
            }

            $pgdump = find_binary('pg_dump');
            $targetdbname = (string)($cfg['dbname'] ?? '');
            if ($pgdump !== null && $targetdbname !== '') {
                $safedb = preg_replace('/[^a-zA-Z0-9._-]/', '_', $targetdbname) ?: 'moodle';
                $dumpfile = $backupdir . "/pg_{$safedb}_pre_pg{$reqmajor}.dump";
                $dcmd = build_delegated_cmd([$pgdump, '-Fc', '-Z', '1', $targetdbname], true, 'postgres');
                [$dumpcode, $dumperr] = run_dump_to_file_with_spinner(
                    $dcmd,
                    $dumpfile,
                    "[BD 2/5] Respaldando BD Moodle '{$targetdbname}' comprimida (pg_dump -Fc -Z 1) en {$dumpfile}",
                    $useinlinebar
                );
                if ($dumpcode !== 0) {
                    @unlink($dumpfile);
                    $errline = extract_error_summary($dumperr, 320);
                    return [
                        false,
                        "Respaldo previo pg_dump de '{$targetdbname}' fallo (exit {$dumpcode})" . ($errline !== '' ? ": {$errline}" : '') . ". Se cancelo la actualizacion de PostgreSQL para proteger los datos (verifique servicio PostgreSQL y espacio con 'df -h').",
                        false,
                    ];
                }
                if (is_file($dumpfile)) {
                    @chmod($dumpfile, 0600);
                }
            }
        }

        // Detectar cluster activo actual antes de instalar el nuevo.
        $oldver = explode('.', $db['current'])[0];
        $oldcluster = 'main';
        $pgls = find_binary('pg_lsclusters');
        if ($pgls !== null) {
            start_phase_spinner("[BD 3/5] Detectando cluster PostgreSQL activo (pg_lsclusters)", $useinlinebar);
            [$lcode, $lout] = run_external_capture([$pgls, '-h']);
            if ($lcode === 0 && trim($lout) !== '') {
                foreach (preg_split('/\R/', trim($lout)) as $line) {
                    $cols = preg_split('/\s+/', trim($line));
                    if (is_array($cols) && count($cols) >= 4 && str_contains($cols[3], 'online')) {
                        $oldver = $cols[0];
                        $oldcluster = $cols[1];
                        break;
                    }
                }
            }
            stop_phase_spinner("  [BD 3/5] Cluster PostgreSQL activo detectado: {$oldver}/{$oldcluster}");
        }

        out_line("  [BD 4/5] Instalando paquetes '{$targetpkg}' y 'postgresql-client-{$reqmajor}' via APT...");
        $icode = run_external(['apt-get', 'install', '-y', $targetpkg, "postgresql-client-{$reqmajor}"], null, $aptenv, true);
        if ($icode !== 0) {
            return [false, "Fallo la instalacion de '{$targetpkg}' (exit {$icode}).", false];
        }

        if ($oldver !== $reqmajor) {
            $pgdrop = find_binary('pg_dropcluster');
            $pgupg = find_binary('pg_upgradecluster');
            $pgctl = find_binary('pg_ctlcluster');
            if ($pgdrop === null || $pgupg === null) {
                return [false, "Faltan herramientas 'pg_dropcluster'/'pg_upgradecluster' de postgresql-common.", false];
            }

            // Detener de forma inmediata y eliminar cualquier cluster destino preexistente (vacio o incompleto).
            if ($pgctl !== null) {
                run_external([$pgctl, $reqmajor, $oldcluster, 'stop', '-m', 'immediate'], null, $aptenv, false);
            }
            run_external([$pgdrop, '--stop', $reqmajor, $oldcluster], null, $aptenv, true);

            // Evaluar tamano del cluster viejo vs espacio libre en /var/lib/postgresql para elegir metodo optimo.
            // Si el espacio libre es menor a 1.6x el cluster viejo (o si el cluster supera 5 GB), usar
            // '-m upgrade --link' (hardlinks instantaneos en el mismo filesystem, ~0 GB extra).
            $olddatadir = "/var/lib/postgresql/{$oldver}/{$oldcluster}";
            $clustersizebytes = 0;
            $dubin = find_binary('du');
            if ($dubin !== null && is_dir($olddatadir)) {
                [$ducode, $duout] = run_external_capture([$dubin, '-sb', $olddatadir]);
                if ($ducode === 0 && preg_match('/^(\d+)/', trim($duout), $dm)) {
                    $clustersizebytes = (int)$dm[1];
                }
            }
            $pgfreebytes = is_dir('/var/lib/postgresql') ? (float)(@disk_free_space('/var/lib/postgresql') ?: 0.0) : 0.0;
            $uselink = ($clustersizebytes > 0) && (
                $pgfreebytes < ($clustersizebytes * 1.6) ||
                $clustersizebytes >= (5 * 1073741824)
            );

            $upgcmd = $uselink
                ? [$pgupg, '-m', 'upgrade', '--link', $oldver, $oldcluster]
                : [$pgupg, $oldver, $oldcluster];
            $methodlabel = $uselink
                ? 'pg_upgradecluster -m upgrade --link (hardlinks sin duplicar disco)'
                : 'pg_upgradecluster (dump/restore)';

            out_line(sprintf(
                "  [BD 5/5] Migrando cluster PostgreSQL %s/%s -> %s/%s via %s (cluster: %.2f GB, libre: %.2f GB)...",
                $oldver,
                $oldcluster,
                $reqmajor,
                $oldcluster,
                $methodlabel,
                $clustersizebytes / 1073741824,
                $pgfreebytes / 1073741824
            ));
            $ucode = run_external($upgcmd, null, $aptenv, true);
            if ($ucode !== 0) {
                // Limpiar cluster destino incompleto para no dejar el disco lleno.
                if ($pgctl !== null) {
                    run_external([$pgctl, $reqmajor, $oldcluster, 'stop', '-m', 'immediate'], null, $aptenv, false);
                }
                run_external([$pgdrop, '--stop', $reqmajor, $oldcluster], null, $aptenv, false);
                return [false, "pg_upgradecluster {$oldver} {$oldcluster} devolvio exit {$ucode}. El cluster anterior {$oldver} permanece intacto y se limpio el cluster destino incompleto.", false];
            }

            // Regenerar estadisticas del planner tras pg_upgrade (-m upgrade no copia estadisticas).
            if ($uselink) {
                $vacuumdb = "/usr/lib/postgresql/{$reqmajor}/bin/vacuumdb";
                if (!is_executable($vacuumdb)) {
                    $vacuumdb = find_binary('vacuumdb') ?? '';
                }
                if ($vacuumdb !== '') {
                    out_line("  [BD post-upgrade] Regenerando estadisticas PostgreSQL {$reqmajor} (vacuumdb --all --analyze-in-stages)...");
                    $sudo = find_binary('sudo');
                    if ($sudo !== null) {
                        run_external([$sudo, '-u', 'postgres', $vacuumdb, '--all', '--analyze-in-stages'], null, null, false);
                    }
                }
            }
        }

        return [true, "PostgreSQL actualizado y migrado correctamente a version {$reqmajor} (cluster '{$oldcluster}', respaldo en {$backupdir}).", false];
    }

    // --- MariaDB / MySQL local ---
    if (in_array($dbtype, ['mariadb', 'mysqli', 'mysql'], true)) {
        if ($skipdbbackup) {
            out_line("  [BD 1/3] Respaldo previo omitido por --skip-db-backup.");
        } else {
            $dumpbin = find_binary('mariadb-dump') ?? find_binary('mysqldump');
            $targetdbname = (string)($cfg['dbname'] ?? '');
            if ($dumpbin !== null && $targetdbname !== '') {
                $safedb = preg_replace('/[^a-zA-Z0-9._-]/', '_', $targetdbname) ?: 'moodle';
                $dumpfile = $backupdir . "/{$safedb}_pre_upgrade.sql";
                [$dumpcode, $dumperr] = run_dump_to_file_with_spinner(
                    [$dumpbin, '--single-transaction', '--routines', '--triggers', $targetdbname],
                    $dumpfile,
                    "[BD 1/3] Respaldando BD Moodle '{$targetdbname}' ({$dbtype}) en {$dumpfile}",
                    $useinlinebar
                );
                if ($dumpcode !== 0) {
                    @unlink($dumpfile);
                    $errline = extract_error_summary($dumperr, 320);
                    return [
                        false,
                        "Respaldo previo ({$dumpbin}) fallo (exit {$dumpcode})" . ($errline !== '' ? ": {$errline}" : '') . ". Se cancelo la actualizacion del motor de BD.",
                        false,
                    ];
                }
                if (is_file($dumpfile)) {
                    @chmod($dumpfile, 0600);
                }
            }
        }

        $pkg = ($dbtype === 'mariadb') ? 'mariadb-server' : 'mysql-server';
        out_line("  [BD 2/3] Actualizando paquete '{$pkg}'...");
        if ($pkgmgr === 'apt') {
            $code = run_external(['apt-get', 'install', '-y', '--only-upgrade', $pkg], null, $aptenv, true);
        } else {
            $code = run_external(['dnf', 'upgrade', '-y', $pkg], null, null, true);
        }
        $upgbin = find_binary('mariadb-upgrade') ?? find_binary('mysql_upgrade');
        if ($upgbin !== null) {
            out_line("  [BD 3/3] Verificando tablas del sistema ({$upgbin})...");
            run_external([$upgbin], null, null, true);
        }
        if ($code !== 0) {
            return [false, "No se pudo actualizar automaticamente '{$pkg}' (exit {$code}); configure el repositorio oficial del motor o actualice el SO.", !empty($osinfo['is_eol'])];
        }
        return [true, "Paquete '{$pkg}' actualizado y tablas del sistema verificadas.", false];
    }

    return [false, "Actualizacion automatica de '{$dbtype}' no soportada para gestor '{$pkgmgr}'.", false];
}

/**
 * Detecta y recupera un cluster PostgreSQL local caido o bloqueado por una instancia temporal de pg_upgradecluster (/tmp/pg_hba.*.conf).
 *
 * @param string $expectedmajor Ej. '16'
 * @return string|null Mensaje de recuperacion si se realizo alguna accion.
 */
function ensure_local_pg_cluster_online(string $expectedmajor): ?string {
    $pgls = find_binary('pg_lsclusters');
    if ($pgls === null) {
        return null;
    }
    [$lcode, $lout] = run_external_capture([$pgls, '-h']);
    if ($lcode !== 0 || trim($lout) === '') {
        return null;
    }

    $downver = null;
    $downcluster = null;
    $downdatadir = null;
    foreach (preg_split('/\R/', trim($lout)) as $line) {
        $cols = preg_split('/\s+/', trim($line));
        if (!is_array($cols) || count($cols) < 6) {
            continue;
        }
        if (str_contains($cols[3], 'online')) {
            return null; // Ya hay un cluster online.
        }
        if ($cols[0] === $expectedmajor || $downver === null) {
            $downver = $cols[0];
            $downcluster = $cols[1];
            $downdatadir = $cols[5];
        }
    }

    if ($downver === null || $downcluster === null) {
        return null;
    }

    // Verificar si existe un proceso postgres huerfano ejecutandose con hba_file temporal fuera de systemd.
    [$pcode, $pout] = run_external_capture(['ps', '-eo', 'pid,args']);
    if ($pcode === 0 && str_contains($pout, 'hba_file=/tmp/pg_hba.')) {
        $pgctl = "/usr/lib/postgresql/{$downver}/bin/pg_ctl";
        if (is_executable($pgctl) && is_dir((string)$downdatadir)) {
            $stopcmd = build_delegated_cmd([$pgctl, '-D', (string)$downdatadir, '-m', 'fast', 'stop'], true, 'postgres');
            run_external($stopcmd, null, null, false);
        }
    }

    $systemctl = find_binary('systemctl');
    if ($systemctl !== null) {
        $sc = run_external([$systemctl, 'start', "postgresql@{$downver}-{$downcluster}.service"], null, null, false);
        if ($sc === 0) {
            return "Cluster PostgreSQL {$downver}/{$downcluster} recuperado e iniciado limpiamente bajo systemd.";
        }
    }

    $pgctlcluster = find_binary('pg_ctlcluster');
    if ($pgctlcluster !== null) {
        $cc = run_external([$pgctlcluster, $downver, $downcluster, 'start'], null, null, false);
        if ($cc === 0) {
            return "Cluster PostgreSQL {$downver}/{$downcluster} iniciado via pg_ctlcluster.";
        }
    }

    return "Aviso: el cluster PostgreSQL {$downver}/{$downcluster} figura detenido y no pudo reiniciarse automaticamente.";
}

/**
 * Escanea directorios de tipos de plugin en Moodle (raiz y public/ en 5.1+) buscando
 * subcarpetas duplicadas o anomalas sin version.php (ej. public/enrol/enrol proveniente
 * de una copia anidada de una version anterior) que provocan warnings en component.php.
 *
 * @param string $moodleroot
 * @return array<int, array{path: string, relpath: string, reason: string}>
 */
function scan_invalid_plugin_directories(string $moodleroot): array {
    $moodleroot = rtrim($moodleroot, '/');
    $plugintypedirs = [
        'enrol',
        'auth',
        'blocks',
        'mod',
        'filter',
        'report',
        'repository',
        'theme',
        'local',
        'availability',
        'plagiarism',
        'portfolio',
        'message/output',
        'question/type',
        'mod/assign/feedback',
        'mod/assign/submission',
    ];
    $corereserved = [
        'classes', 'tests', 'lang', 'db', 'pix', 'templates', 'yui', 'amd', 'cli',
        'styles', 'upgrade', 'scss', 'layout', 'settings', 'lib', 'thirdpartylibs',
        'behat', 'fixtures', 'privacy', 'renderer', 'fonts', 'js', 'css', 'images',
        'img', 'assets', 'vendor', 'node_modules', 'condition',
    ];
    $subsystemmarkers = ['locallib.php', 'externallib.php', 'index.php', 'instances.php', 'UPGRADING.md', 'upgrade.txt'];

    $bases = [];
    if (is_dir($moodleroot . '/public')) {
        $bases[] = $moodleroot . '/public';
    }
    $bases[] = $moodleroot;

    $found = [];
    $seen = [];

    foreach ($bases as $base) {
        foreach ($plugintypedirs as $ptype) {
            $pdir = $base . '/' . $ptype;
            if (!is_dir($pdir)) {
                continue;
            }
            $entries = @scandir($pdir);
            if (!is_array($entries)) {
                continue;
            }
            $parentleaf = basename($ptype);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                    continue;
                }
                $sub = $pdir . '/' . $entry;
                if (!is_dir($sub) || is_link($sub)) {
                    continue;
                }
                $real = @realpath($sub) ?: $sub;
                if (isset($seen[$real])) {
                    continue;
                }
                $seen[$real] = true;

                // Un plugin valido siempre tiene version.php.
                if (is_file($sub . '/version.php')) {
                    continue;
                }
                if (in_array(strtolower($entry), $corereserved, true)) {
                    continue;
                }

                $reason = null;
                if (strtolower($entry) === strtolower($parentleaf)) {
                    $reason = "carpeta duplicada '{$parentleaf}/{$entry}' sin version.php";
                } else {
                    foreach ($subsystemmarkers as $mk) {
                        if (is_file($sub . '/' . $mk)) {
                            $reason = "contiene '{$mk}' pero carece de version.php (posible copia anidada de subsistema)";
                            break;
                        }
                    }
                }

                if ($reason !== null) {
                    $rel = ltrim(str_replace($moodleroot, '', $sub), '/');
                    $found[] = [
                        'path' => $sub,
                        'relpath' => $rel,
                        'reason' => $reason,
                    ];
                }
            }
        }
    }

    return $found;
}

/**
 * Mueve fuera del webroot los subdirectorios de plugins invalidos sin version.php
 * detectados por scan_invalid_plugin_directories(), preservandolos en backupdir.
 *
 * @param string $moodleroot
 * @param string $backupdir
 * @return string[]
 */
function quarantine_invalid_plugin_directories(string $moodleroot, string $backupdir): array {
    $logs = [];
    $invalid = scan_invalid_plugin_directories($moodleroot);
    if (empty($invalid)) {
        return $logs;
    }

    $qbase = rtrim($backupdir, '/') . '/quarantined_invalid_plugin_dirs';
    foreach ($invalid as $item) {
        $src = $item['path'];
        if (!is_dir($src)) {
            continue;
        }
        $dst = $qbase . '/' . $item['relpath'];
        $dstparent = dirname($dst);
        if (!is_dir($dstparent)) {
            @mkdir($dstparent, 0750, true);
        }
        if (file_exists($dst)) {
            $dst .= '_' . date('His');
        }
        if (@rename($src, $dst)) {
            $logs[] = "Movido a cuarentena '{$item['relpath']}' -> {$dst} ({$item['reason']}).";
        } else {
            $logs[] = "AVISO: No se pudo mover a cuarentena '{$item['relpath']}' (revise permisos manualmente).";
        }
    }

    return $logs;
}

/**
 * Remedia incompatibilidad de Moodle 5.3+ donde mlbackend_php fue eliminado del core,
 * pero sitios actualizados desde 4.x/5.0/5.1 conservan analytics/predictionsprocessor = '\mlbackend_php\processor'
 * en {config_plugins}, causando fatal "Class '\mlbackend_php\processor' not found" en admin/settings/analytics.php.
 *
 * @param string $moodleroot
 * @param string $phpbin
 * @param bool $runsasroot
 * @param string $webuser
 * @return string|null Mensaje de remediacion si se aplico, o null si no era necesario.
 */
/**
 * Valida que vendor/autoload.php carga limpio bajo $phpbin y expone Composer\InstalledVersions::getAllRawData().
 *
 * @param string $moodleroot
 * @param string $phpbin
 * @return bool
 */
function validate_moodle_composer_runtime(string $moodleroot, string $phpbin): bool {
    $autoload = rtrim($moodleroot, '/') . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        return false;
    }
    $codeSnippet = 'require $argv[1]; exit((class_exists("Composer\\\\InstalledVersions") && method_exists("Composer\\\\InstalledVersions", "getAllRawData")) ? 0 : 1);';
    [$code] = run_external_capture([$phpbin, '-r', $codeSnippet, '--', $autoload]);
    return $code === 0;
}

/**
 * Obtiene la version de un binario composer.phar ejecutandolo con $phpbin.
 *
 * @param string $phpbin
 * @param string $composerbin
 * @return string|null
 */
function get_composer_binary_version(string $phpbin, string $composerbin): ?string {
    if (!is_file($composerbin)) {
        return null;
    }
    [$code, $out] = run_external_capture([$phpbin, $composerbin, '--version', '--no-ansi']);
    if ($code === 0 && preg_match('/Composer\s+version\s+(\d+\.\d+\.\d+)/i', $out, $m)) {
        return $m[1];
    }
    return null;
}

/**
 * Garantiza un binario Composer >= 2.7.0 en /usr/local/bin/composer (evitando paquetes apt viejos como 2.0.9).
 * Descarga el instalador oficial y verifica su firma SHA-384 desde composer.github.io/installer.sig.
 *
 * @param string $phpbin
 * @param bool $runsasroot
 * @return array{0: string|null, 1: string|null, 2: string[]} [ruta_composer, version, notas]
 */
function ensure_modern_composer_binary(string $phpbin, bool $runsasroot): array {
    $minver = '2.7.0';
    $notes = [];
    $candidates = [];
    if (is_file('/usr/local/bin/composer')) {
        $candidates[] = '/usr/local/bin/composer';
    }
    $found = find_binary('composer');
    if ($found !== null && !in_array($found, $candidates, true)) {
        $candidates[] = $found;
    }

    $oldver = null;
    $oldbin = null;
    foreach ($candidates as $cand) {
        $ver = get_composer_binary_version($phpbin, $cand);
        if ($ver !== null && version_compare($ver, $minver, '>=')) {
            return [$cand, $ver, $notes];
        }
        if ($ver !== null && $oldver === null) {
            $oldver = $ver;
            $oldbin = $cand;
        }
    }

    if (!$runsasroot) {
        $detail = $oldver !== null
            ? "Composer detectado en {$oldbin} es obsoleto ({$oldver} < {$minver})."
            : "Composer >= {$minver} no encontrado.";
        $notes[] = "ERROR: {$detail} Ejecute como root para instalar Composer oficial en /usr/local/bin/composer (NO use 'apt install composer').";
        return [null, $oldver, $notes];
    }

    if ($oldver !== null) {
        $notes[] = "Composer en {$oldbin} es obsoleto ({$oldver} < {$minver}, incompatible con Moodle 5.3); instalando Composer oficial en /usr/local/bin/composer...";
    } else {
        $notes[] = "Composer no encontrado; instalando Composer oficial (>= {$minver}) en /usr/local/bin/composer...";
    }

    $curl = find_binary('curl');
    $tmpSetup = tempnam(sys_get_temp_dir(), 'composer_setup_');
    if ($tmpSetup === false) {
        $notes[] = "ERROR: No se pudo crear archivo temporal para descargar composer-setup.php.";
        return [null, $oldver, $notes];
    }

    try {
        // 1. Obtener firma SHA-384 oficial y script instalador.
        $expectedSig = '';
        if ($curl !== null) {
            [$sc, $sout] = run_external_capture([$curl, '-fsSL', '--connect-timeout', '15', '--max-time', '30', 'https://composer.github.io/installer.sig']);
            if ($sc === 0) {
                $expectedSig = trim($sout);
            }
            [$ic, , $ierr] = run_external_capture([$curl, '-fsSL', '--connect-timeout', '15', '--max-time', '60', '-o', $tmpSetup, 'https://getcomposer.org/installer']);
            if ($ic !== 0) {
                $notes[] = "ERROR: No se pudo descargar getcomposer.org/installer (" . extract_error_summary($ierr, 160) . ").";
                return [null, $oldver, $notes];
            }
        } else {
            [$sc, $sout] = run_external_capture([$phpbin, '-r', 'echo trim((string)@file_get_contents("https://composer.github.io/installer.sig"));']);
            if ($sc === 0) {
                $expectedSig = trim($sout);
            }
            [$ic, , $ierr] = run_external_capture([$phpbin, '-r', 'exit(@copy("https://getcomposer.org/installer", $argv[1]) ? 0 : 1);', '--', $tmpSetup]);
            if ($ic !== 0) {
                $notes[] = "ERROR: No se pudo descargar getcomposer.org/installer via PHP (" . extract_error_summary($ierr, 160) . ").";
                return [null, $oldver, $notes];
            }
        }

        $actualSig = is_file($tmpSetup) ? (string)hash_file('sha384', $tmpSetup) : '';
        if ($expectedSig === '' || !hash_equals($expectedSig, $actualSig)) {
            $notes[] = "ERROR: Fallo la verificacion de firma SHA-384 del instalador oficial de Composer.";
            return [null, $oldver, $notes];
        }

        [$instCode, , $instErr] = run_external_capture([
            $phpbin,
            $tmpSetup,
            '--2',
            '--install-dir=/usr/local/bin',
            '--filename=composer',
            '--quiet',
        ]);
        if ($instCode !== 0 || !is_file('/usr/local/bin/composer')) {
            $notes[] = "ERROR: Instalador oficial de Composer fallo (exit {$instCode}): " . extract_error_summary($instErr, 180);
            return [null, $oldver, $notes];
        }
        @chmod('/usr/local/bin/composer', 0755);
        $newver = get_composer_binary_version($phpbin, '/usr/local/bin/composer');
        if ($newver === null || version_compare($newver, $minver, '<')) {
            $notes[] = "ERROR: Composer instalado en /usr/local/bin/composer no cumple >= {$minver} (obtenido: " . ($newver ?? 'desconocido') . ").";
            return [null, $newver, $notes];
        }
        $notes[] = "Composer {$newver} instalado y verificado (SHA-384 OK) en /usr/local/bin/composer.";
        return ['/usr/local/bin/composer', $newver, $notes];
    } finally {
        @unlink($tmpSetup);
    }
}

/**
 * Valida y, si es necesario, reconstruye vendor/ de Moodle 5.1-5.3+ con Composer >= 2.7 como usuario web.
 * Guardrails incorporados tras incidente real:
 *  - Nunca ejecuta 'composer uninstall' ni 'apt install composer' (2.0.9 obsoleto).
 *  - Respalda vendor/ roto antes de reconstruir.
 *  - Alinea permisos chown -R <webuser>:<webuser> y ejecuta composer install como <webuser> (nunca root).
 *  - Verifica runtime real: Composer\InstalledVersions::getAllRawData().
 *
 * @param string $moodleroot
 * @param string $backupdir
 * @param string $phpbin
 * @param bool $runsasroot
 * @param string $webuser
 * @return array{0: bool, 1: string[]} [ok, notas]
 */
function ensure_moodle_composer_vendor(
    string $moodleroot,
    string $backupdir,
    string $phpbin,
    bool $runsasroot,
    string $webuser
): array {
    $cleanroot = rtrim($moodleroot, '/');
    if (!is_file($cleanroot . '/composer.json') || !is_file($cleanroot . '/composer.lock')) {
        return [true, []];
    }

    $notes = [];
    $vendordir = $cleanroot . '/vendor';
    $chownbin = find_binary('chown');

    // Si vendor/ ya existe y pasa la validacion de runtime, asegurar ownership consistente
    // y garantizar Composer >= 2.7 en /usr/local/bin/composer para futuras actualizaciones de plugins.
    if (validate_moodle_composer_runtime($cleanroot, $phpbin)) {
        if ($runsasroot && $webuser !== '' && $webuser !== 'root' && is_dir($vendordir) && $chownbin !== null) {
            $owneruid = @fileowner($vendordir);
            if ($owneruid === 0) {
                run_external_capture([$chownbin, '-R', "{$webuser}:{$webuser}", $vendordir]);
                $notes[] = "Permisos de vendor/ alineados a {$webuser}:{$webuser} (runtime Composer valido).";
            }
        }
        if ($runsasroot) {
            [$cbin, $cver, $cnotes] = ensure_modern_composer_binary($phpbin, true);
            foreach ($cnotes as $cn) {
                $notes[] = $cn;
            }
            if ($cbin !== null && $cver !== null && empty($cnotes)) {
                $notes[] = "Composer {$cver} ({$cbin}) y runtime vendor/ verificados OK.";
            }
        }
        return [true, $notes];
    }

    $notes[] = "Runtime de Composer/vendor ausente o incompatible (InstalledVersions::getAllRawData); reconstruyendo de forma segura...";

    // 1. Asegurar binario Composer >= 2.7.0 (instalador oficial, nunca apt 2.0.9).
    [$composerbin, $composerver, $binnotes] = ensure_modern_composer_binary($phpbin, $runsasroot);
    foreach ($binnotes as $bn) {
        $notes[] = $bn;
    }
    if ($composerbin === null) {
        return [false, $notes];
    }

    // 2. Respaldar vendor/ previo si existia (sin borrar ni usar 'composer uninstall').
    if (is_dir($vendordir)) {
        $vendorbak = rtrim($backupdir, '/') . '/vendor_backup_' . date('Ymd_His');
        if (@rename($vendordir, $vendorbak)) {
            $notes[] = "Respaldo de vendor/ previo movido a {$vendorbak}.";
        } else {
            // Fallback entre filesystems distintos (ej. /var/www -> /var/backups en otra particion).
            $mvbin = find_binary('mv');
            if ($mvbin !== null) {
                [$mvcode] = run_external_capture([$mvbin, $vendordir, $vendorbak]);
                if ($mvcode === 0) {
                    $notes[] = "Respaldo de vendor/ previo movido a {$vendorbak}.";
                }
            }
        }
    }

    // 3. Crear vendor/ y alinear ownership a $webuser antes de ejecutar composer install.
    if (!is_dir($vendordir)) {
        @mkdir($vendordir, 0755, true);
    }
    $composerhome = sys_get_temp_dir() . '/moodle_composer_home_' . preg_replace('/[^a-zA-Z0-9._-]/', '_', $webuser ?: 'web');
    if (!is_dir($composerhome)) {
        @mkdir($composerhome, 0750, true);
    }
    if ($runsasroot && $webuser !== '' && $webuser !== 'root' && $chownbin !== null) {
        run_external_capture([$chownbin, '-R', "{$webuser}:{$webuser}", $vendordir, $composerhome]);
        run_external_capture([$chownbin, "{$webuser}:{$webuser}", $cleanroot . '/composer.json', $cleanroot . '/composer.lock']);
    }

    // 4. Ejecutar composer install --no-dev --classmap-authoritative como usuario web (nunca root).
    $rawcmd = [
        $phpbin,
        '-d', 'memory_limit=-1',
        $composerbin,
        'install',
        '--no-dev',
        '--classmap-authoritative',
        '--no-interaction',
        '--no-progress',
        '--working-dir=' . $cleanroot,
    ];
    $env = array_merge($_ENV, [
        'COMPOSER_HOME' => $composerhome,
        'COMPOSER_NO_INTERACTION' => '1',
        'COMPOSER_PROCESS_TIMEOUT' => '600',
    ]);
    $cmd = build_delegated_cmd($rawcmd, $runsasroot, $webuser);
    [$ccode, , $cerr] = run_external_capture($cmd, $cleanroot, $env);

    if ($runsasroot && $webuser !== '' && $webuser !== 'root' && $chownbin !== null && is_dir($vendordir)) {
        run_external_capture([$chownbin, '-R', "{$webuser}:{$webuser}", $vendordir]);
    }

    if ($ccode !== 0) {
        $notes[] = "ERROR: composer install fallo (exit {$ccode}): " . extract_error_summary($cerr, 220);
        return [false, $notes];
    }

    // 5. Validar runtime final de Composer\InstalledVersions::getAllRawData().
    if (!validate_moodle_composer_runtime($cleanroot, $phpbin)) {
        $notes[] = "ERROR: Tras composer install, vendor/autoload.php sigue sin exponer Composer\\InstalledVersions::getAllRawData().";
        return [false, $notes];
    }

    $notes[] = "vendor/ reconstruido y validado correctamente con Composer {$composerver} como '{$webuser}' (InstalledVersions::getAllRawData OK).";
    return [true, $notes];
}

function remediate_analytics_mlbackend_53(string $moodleroot, string $phpbin, bool $runsasroot, string $webuser): ?string {
    $cleanroot = rtrim($moodleroot, '/');
    $hasphpbackend = is_file($cleanroot . '/public/lib/mlbackend/php/classes/processor.php')
        || is_file($cleanroot . '/lib/mlbackend/php/classes/processor.php');
    $haspybackend = is_file($cleanroot . '/public/lib/mlbackend/python/classes/processor.php')
        || is_file($cleanroot . '/lib/mlbackend/python/classes/processor.php');
    if ($hasphpbackend || !$haspybackend) {
        return null;
    }

    $cfgscript = $cleanroot . '/admin/cli/cfg.php';
    if (!is_file($cfgscript)) {
        return null;
    }

    $sudo = ($runsasroot && $webuser !== '' && $webuser !== 'root') ? find_binary('sudo') : null;
    $basecmd = $sudo !== null ? [$sudo, '-u', $webuser, $phpbin, $cfgscript] : [$phpbin, $cfgscript];

    [$gcode, $gout] = run_external_capture(array_merge($basecmd, ['--component=analytics', '--name=predictionsprocessor']));
    if ($gcode !== 0) {
        return null;
    }
    $current = trim($gout);
    if ($current !== '\mlbackend_php\processor' && $current !== 'mlbackend_php\processor') {
        return null;
    }

    [$scode, , $serr] = run_external_capture(array_merge(
        $basecmd,
        ['--component=analytics', '--name=predictionsprocessor', '--set=\mlbackend_python\processor']
    ));
    if ($scode === 0) {
        return "Migrado analytics/predictionsprocessor: '\\mlbackend_php\\processor' -> '\\mlbackend_python\\processor' (mlbackend_php eliminado en Moodle 5.3).";
    }
    return "AVISO: No se pudo migrar analytics/predictionsprocessor automaticamente (" . extract_error_summary($serr, 160) . ").";
}

/**
 * Elimina de forma segura declaraciones obsoletas FEATURE_GROUPMEMBERSONLY en mod_<nombre>/lib.php
 * (prohibidas por Moodle 5.0-5.3 en upgradelib.php -> plugin_defective_exception).
 * Respalda cada archivo modificado y valida sintaxis con php -l antes de confirmar.
 *
 * @param string $moodleroot
 * @param string $phpbin
 * @param string $backupdir
 * @return string[] Mensajes de parches aplicados.
 */
function remediate_deprecated_plugin_features_5x(string $moodleroot, string $phpbin, string $backupdir): array {
    $logs = [];
    $moddirs = [];
    foreach ([$moodleroot . '/public/mod', $moodleroot . '/mod'] as $d) {
        if (is_dir($d)) {
            $moddirs[] = $d;
        }
    }
    if (empty($moddirs)) {
        return $logs;
    }

    $patchbakdir = $backupdir . '/plugin_patches';
    foreach ($moddirs as $mdir) {
        $libfiles = glob($mdir . '/*/lib.php') ?: [];
        foreach ($libfiles as $libfile) {
            if (!is_file($libfile) || !is_readable($libfile) || !is_writable($libfile)) {
                continue;
            }
            $raw = file_get_contents($libfile);
            if ($raw === false || !str_contains($raw, 'FEATURE_GROUPMEMBERSONLY')) {
                continue;
            }
            $updated = preg_replace(
                '/^[ \t]*case[ \t]+FEATURE_GROUPMEMBERSONLY[ \t]*:[ \t]*\R(?:[ \t]*return[ \t]+(?:true|false|null)[ \t]*;[ \t]*\R)?/m',
                '',
                $raw,
                -1,
                $count
            );
            if ($updated === null || $count === 0 || $updated === $raw) {
                continue;
            }
            if (!is_dir($patchbakdir)) {
                @mkdir($patchbakdir, 0700, true);
            }
            $modname = basename(dirname($libfile));
            $bakfile = $patchbakdir . "/mod_{$modname}_lib.php.bak";
            @copy($libfile, $bakfile);
            file_put_contents($libfile, $updated);

            [$lcode] = run_external_capture([$phpbin, '-l', $libfile]);
            if ($lcode !== 0) {
                // Revertir inmediatamente si la sintaxis PHP no es valida.
                @copy($bakfile, $libfile);
                $logs[] = "Aviso: no se pudo parchear mod_{$modname}/lib.php (se restauro copia original).";
            } else {
                $logs[] = "Eliminada declaracion obsoleta FEATURE_GROUPMEMBERSONLY en mod_{$modname}/lib.php (respaldo: {$bakfile}).";
            }
        }
    }
    return $logs;
}

/**
 * Actualiza automaticamente VirtualHosts de Apache2 que apunten a <moodleroot> hacia <moodleroot>/public
 * aplicando la configuracion oficial de Moodle 5.1-5.3 (DirectoryIndex index.php + FallbackResource /r.php + AllowOverride None).
 * Valida con apache2ctl configtest y revierte ante cualquier error.
 *
 * @param string $moodleroot
 * @param string $backupdir
 * @param string $phpbin
 * @return string[] Mensajes de acciones realizadas.
 */
function remediate_apache_public_vhosts(string $moodleroot, string $backupdir, string $phpbin): array {
    $logs = [];
    $sitesdir = '/etc/apache2/sites-enabled';
    $apachectl = find_binary('apache2ctl');
    if (!is_dir($sitesdir) || $apachectl === null) {
        return $logs;
    }

    $cleanroot = rtrim($moodleroot, '/');
    $publicroot = $cleanroot . '/public';
    if (!is_dir($publicroot)) {
        return $logs;
    }

    // Habilitar mod_rewrite para que rutas inexistentes terminadas en .php (ej. /lib/exampleshimroute2.php)
    // sean enrutadas a /r.php antes de que mod_php devuelva 404 (requisito core_router en Moodle 5.3).
    $a2enmod = find_binary('a2enmod');
    if ($a2enmod !== null) {
        run_external([$a2enmod, 'rewrite'], null, null, false);
    }

    $confs = glob($sitesdir . '/*.conf') ?: [];
    $backups = [];
    $quotedroot = preg_quote($cleanroot, '#');
    $quotedpublic = preg_quote($publicroot, '#');
    $dirblock = "\n        <Directory {$publicroot}>\n"
        . "            Options -Indexes +FollowSymLinks\n"
        . "            AllowOverride None\n"
        . "            Require all granted\n"
        . "            DirectoryIndex index.php index.html\n"
        . "            FallbackResource /r.php\n"
        . "            RewriteEngine On\n"
        . "            RewriteCond %{REQUEST_FILENAME} !-f\n"
        . "            RewriteCond %{REQUEST_FILENAME} !-d\n"
        . "            RewriteRule ^ /r.php [L]\n"
        . "        </Directory>\n";

    foreach ($confs as $conf) {
        $realconf = realpath($conf);
        if ($realconf === false || !is_file($realconf) || !is_writable($realconf)) {
            continue;
        }
        $raw = file_get_contents($realconf);
        if ($raw === false) {
            continue;
        }

        $isoldroot = (bool)preg_match('#^([ \t]*DocumentRoot[ \t]+)' . $quotedroot . '/?[ \t]*$#m', $raw);
        $ispubroot = (bool)preg_match('#^([ \t]*DocumentRoot[ \t]+)' . $quotedpublic . '/?[ \t]*$#m', $raw);
        if (!$isoldroot && !$ispubroot) {
            continue;
        }

        $hasrewrite = str_contains($raw, 'RewriteRule ^ /r.php');
        if ($ispubroot && $hasrewrite) {
            continue;
        }

        $bakfile = $backupdir . '/apache_' . basename($realconf) . '.bak';
        @copy($realconf, $bakfile);
        $backups[$realconf] = $bakfile;

        $updated = $raw;
        $hasdirblock = (bool)preg_match('#<Directory\s+["\']?' . $quotedpublic . '["\']?\s*>#i', $updated);

        if ($isoldroot) {
            $updated = (string)preg_replace(
                '#^([ \t]*DocumentRoot[ \t]+)' . $quotedroot . '/?[ \t]*$#m',
                '${1}' . $publicroot . ($hasdirblock ? '' : $dirblock),
                $updated
            );
            $hasdirblock = true;
        } else if ($ispubroot && !$hasdirblock) {
            $updated = (string)preg_replace(
                '#^([ \t]*DocumentRoot[ \t]+)' . $quotedpublic . '/?[ \t]*$#m',
                '${1}' . $publicroot . $dirblock,
                $updated,
                1
            );
        }

        // Si ya tenia <Directory .../public> con FallbackResource pero sin RewriteRule, inyectar RewriteEngine.
        if (!str_contains($updated, 'RewriteRule ^ /r.php') && str_contains($updated, 'FallbackResource /r.php')) {
            $updated = (string)preg_replace(
                '#^([ \t]*FallbackResource[ \t]+/r\.php[ \t]*)$#m',
                "$1\n            RewriteEngine On\n            RewriteCond %{REQUEST_FILENAME} !-f\n            RewriteCond %{REQUEST_FILENAME} !-d\n            RewriteRule ^ /r.php [L]",
                $updated,
                1
            );
        }

        file_put_contents($realconf, $updated);
        $logs[] = "Actualizado VirtualHost Apache2 ({$realconf}): DocumentRoot -> {$publicroot} + FallbackResource/mod_rewrite (respaldo: {$bakfile}).";
    }

    if (!empty($backups)) {
        [$tcode, , $terr] = run_external_capture([$apachectl, 'configtest']);
        if ($tcode !== 0) {
            foreach ($backups as $orig => $bak) {
                @copy($bak, $orig);
            }
            return ["Aviso: apache2ctl configtest fallo (" . extract_error_summary($terr, 180) . "); se revirtieron los cambios en Apache2."];
        }

        $systemctl = find_binary('systemctl');
        if ($systemctl !== null) {
            run_external([$systemctl, 'reload', 'apache2'], null, null, false);
            $pver = get_php_binary_version($phpbin);
            if ($pver !== null && preg_match('/^(\d+\.\d+)/', $pver, $pm)) {
                run_external([$systemctl, 'reload', "php{$pm[1]}-fpm"], null, null, false);
            }
            $logs[] = "Apache2 validado (configtest OK) y recargado automaticamente.";
        }
    }

    // Asegurar $CFG->routerconfigured = true; en config.php para que core_router valide OK en Moodle 5.3+.
    $cfgfile = $cleanroot . '/config.php';
    if (is_file($cfgfile) && is_writable($cfgfile)) {
        $cfgraw = file_get_contents($cfgfile);
        if ($cfgraw !== false && !str_contains($cfgraw, 'routerconfigured')) {
            @copy($cfgfile, $backupdir . '/config_pre_router.php.bak');
            $cfgupdated = (string)preg_replace(
                '/^([ \t]*require_once\b[^\r\n]*setup\.php[^\r\n]*)$/m',
                "\$CFG->routerconfigured = true;\n$1",
                $cfgraw,
                1
            );
            if ($cfgupdated !== $cfgraw) {
                file_put_contents($cfgfile, $cfgupdated);
                $logs[] = "Agregado \$CFG->routerconfigured = true; en {$cfgfile} para activar Moodle 5.x core_router.";
            }
        }
    }

    return $logs;
}

/**
 * Genera un script auxiliar en $backupdir con los pasos seguros para actualizar la version mayor del SO.
 *
 * @param string $backupdir
 * @param array $osinfo
 * @return string Ruta del script generado.
 */
function write_os_upgrade_helper_script(string $backupdir, array $osinfo): string {
    $path = $backupdir . '/os_upgrade_helper.sh';
    $pretty = $osinfo['pretty_name'];
    if ($osinfo['id'] === 'ubuntu') {
        $body = <<<BASH
#!/usr/bin/env bash
set -euo pipefail
# Guia de actualizacion mayor de Ubuntu LTS ({$pretty} -> siguiente LTS)
# Generado automaticamente por upgrade_moodle.php - UNM Direccion de Entornos Virtuales
echo "== 1. Actualizando paquetes actuales =="
sudo apt-get update
sudo apt-get dist-upgrade -y
sudo apt-get autoremove -y
echo "== 2. Asegurando update-manager-core y Prompt=lts =="
sudo apt-get install -y update-manager-core
sudo sed -i 's/^Prompt=.*/Prompt=lts/' /etc/update-manager/release-upgrades
echo "== 3. Iniciando do-release-upgrade (siga las indicaciones y reinicie al finalizar) =="
sudo do-release-upgrade
echo "Tras reiniciar (sudo reboot), vuelva a ejecutar upgrade_moodle.php --execute --auto-fix-preflight --tmux."
BASH;
    } else {
        $body = <<<BASH
#!/usr/bin/env bash
set -euo pipefail
# Guia de actualizacion de paquetes del SO ({$pretty})
# Generado automaticamente por upgrade_moodle.php - UNM Direccion de Entornos Virtuales
echo "Sistema detectado: {$pretty}. Consulte la guia oficial de su distribucion para subir de version mayor,"
echo "reinicie el servidor y luego relance: sudo php admin/cli/upgrade_moodle.php --execute --auto-fix-preflight --tmux"
BASH;
    }
    file_put_contents($path, $body . "\n");
    @chmod($path, 0750);
    return $path;
}

/**
 * Elimina recursivamente un archivo o subdirectorio temporal dentro de moodledata/temp/backup.
 *
 * @param string $path
 * @return bool
 */
function unm_remove_temp_path_recursive(string $path): bool {
    if (is_link($path) || is_file($path)) {
        return @unlink($path);
    }
    if (!is_dir($path)) {
        return true;
    }
    $items = @scandir($path);
    if (is_array($items)) {
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            unm_remove_temp_path_recursive($path . DIRECTORY_SEPARATOR . $item);
        }
    }
    return @rmdir($path);
}

/**
 * Ejecuta un micro-script PHP aislado dentro del entorno Moodle como usuario web (sin cargar setup.php en el padre).
 *
 * @param string $moodleroot
 * @param string $phpbin
 * @param bool $runsasroot
 * @param string $webuser
 * @param string $phpbody Codigo PHP a ejecutar despues de require(config.php)
 * @param string[] $args Argumentos pasados en $argv[1..N]
 * @return array{0:int,1:string} [exitcode, stdout]
 */
function run_moodle_isolated_php(
    string $moodleroot,
    string $phpbin,
    bool $runsasroot,
    string $webuser,
    string $phpbody,
    array $args = []
): array {
    $tmpfile = tempnam(sys_get_temp_dir(), 'unm_moodle_clean_');
    if ($tmpfile === false) {
        return [1, ''];
    }
    $script = "<?php\n"
        . "define('CLI_SCRIPT', true);\n"
        . "require(" . var_export($moodleroot . DIRECTORY_SEPARATOR . 'config.php', true) . ");\n"
        . $phpbody . "\n";
    @file_put_contents($tmpfile, $script);
    @chmod($tmpfile, 0644);

    $cmd = array_merge([$phpbin, '-d', 'max_input_vars=5000', $tmpfile], $args);
    if ($runsasroot && $webuser !== '' && $webuser !== 'root') {
        if (find_binary('runuser') !== null) {
            $cmd = array_merge(['runuser', '-u', $webuser, '--'], $cmd);
        } else if (find_binary('sudo') !== null) {
            $cmd = array_merge(['sudo', '-u', $webuser], $cmd);
        }
    }

    $out = '';
    $code = 1;
    try {
        [$code, $out, ] = run_external_capture($cmd, null, null);
    } finally {
        @unlink($tmpfile);
    }
    return [$code, trim($out)];
}

/**
 * Decodifica JSON emitido por un subproceso PHP incluso si Moodle imprimio avisos previos en stdout.
 *
 * @param string $stdout
 * @return array|null
 */
function decode_last_json_line(string $stdout): ?array {
    $stdout = trim($stdout);
    if ($stdout === '') {
        return null;
    }
    $decoded = json_decode($stdout, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    $lines = preg_split('/\R/', $stdout);
    if (is_array($lines)) {
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $try = json_decode(trim($lines[$i]), true);
            if (is_array($try)) {
                return $try;
            }
        }
    }
    return null;
}

/**
 * Audita en modo solo lectura plugins redundantes (ej. editpdfplus), temporales editpdf,
 * temp/backup > 24h y configuracion de retencion de logs/historial de calificaciones.
 *
 * @param string $moodleroot
 * @param string $dataroot
 * @param string $phpbin
 * @param bool $runsasroot
 * @param string $webuser
 * @return array<string,mixed>
 */
function audit_obsolete_plugins_and_storage(
    string $moodleroot,
    string $dataroot,
    string $phpbin,
    bool $runsasroot,
    string $webuser
): array {
    $result = ['alerts' => [], 'data' => []];

    $phpbody = <<<'PHPCODE'
$info = [
    'editpdfplus_installed' => false,
    'editpdfplus_task_active' => false,
    'editpdfplus_bytes' => 0,
    'editpdfplus_files' => 0,
    'editpdf_tmp_bytes' => 0,
    'editpdf_tmp_files' => 0,
    'loglifetime' => null,
    'gradehistorylifetime' => null,
];
try {
    $ver = $DB->get_field('config_plugins', 'value', ['plugin' => 'assignfeedback_editpdfplus', 'name' => 'version']);
    if ($ver !== false) {
        $info['editpdfplus_installed'] = true;
    }
    $task = $DB->get_record('task_scheduled', ['classname' => '\\assignfeedback_editpdfplus\\task\\convert_submissions']);
    if ($task && (int)$task->disabled === 0) {
        $info['editpdfplus_task_active'] = true;
    }
    $ep = $DB->get_record_sql("SELECT COUNT(id) AS cnt, COALESCE(SUM(filesize), 0) AS sz FROM {files} WHERE filename <> '.' AND component = 'assignfeedback_editpdfplus'");
    if ($ep) {
        $info['editpdfplus_files'] = (int)$ep->cnt;
        $info['editpdfplus_bytes'] = (int)$ep->sz;
    }
    $cutoff = time() - 86400;
    $tp = $DB->get_record_sql("SELECT COUNT(id) AS cnt, COALESCE(SUM(filesize), 0) AS sz FROM {files} WHERE filename <> '.' AND component = 'assignfeedback_editpdf' AND filearea IN ('tmp_jpg_to_pdf', 'tmp_rotated_jpg') AND timecreated < ?", [$cutoff]);
    if ($tp) {
        $info['editpdf_tmp_files'] = (int)$tp->cnt;
        $info['editpdf_tmp_bytes'] = (int)$tp->sz;
    }
    $ll = $DB->get_field('config_plugins', 'value', ['plugin' => 'logstore_standard', 'name' => 'loglifetime']);
    if ($ll !== false) {
        $info['loglifetime'] = (int)$ll;
    }
    $gh = $DB->get_field('config', 'value', ['name' => 'gradehistorylifetime']);
    if ($gh !== false) {
        $info['gradehistorylifetime'] = (int)$gh;
    }
} catch (\Throwable $e) {
    $info['error'] = $e->getMessage();
}
echo json_encode($info);
PHPCODE;

    [$code, $out] = run_moodle_isolated_php($moodleroot, $phpbin, $runsasroot, $webuser, $phpbody);
    if ($code === 0 && $out !== '') {
        $decoded = decode_last_json_line($out);
        if (is_array($decoded)) {
            $result['data'] = $decoded;
            $epgb = round(((int)($decoded['editpdfplus_bytes'] ?? 0)) / 1073741824, 2);
            if (!empty($decoded['editpdfplus_installed']) || (int)($decoded['editpdfplus_files'] ?? 0) > 0) {
                $tasknote = !empty($decoded['editpdfplus_task_active']) ? 'tarea cron ACTIVA duplicando entregas' : 'tarea cron deshabilitada';
                $result['alerts'][] = "Plugin redundante detectado: assignfeedback_editpdfplus ({$tasknote}, {$decoded['editpdfplus_files']} archivos / ~{$epgb} GB brutos). Use --remove-obsolete-plugins para desinstalar y purgar sus archivos via File API.";
            }
            $tmpgb = round(((int)($decoded['editpdf_tmp_bytes'] ?? 0)) / 1073741824, 2);
            if ((int)($decoded['editpdf_tmp_files'] ?? 0) > 0) {
                $result['alerts'][] = "Basura temporal editpdf (>24h): {$decoded['editpdf_tmp_files']} archivos (~{$tmpgb} GB) en tmp_jpg_to_pdf/tmp_rotated_jpg (se purgaran automaticamente en --execute).";
            }
            if (isset($decoded['loglifetime']) && (int)$decoded['loglifetime'] === 0) {
                $result['alerts'][] = "Retencion de logs infinita (logstore_standard/loglifetime=0): puede inflar mdl_logstore_standard_log a decenas de GB.";
            }
            if (isset($decoded['gradehistorylifetime']) && (int)$decoded['gradehistorylifetime'] === 0) {
                $result['alerts'][] = "Retencion de historial de calificaciones infinita (gradehistorylifetime=0).";
            }
        }
    }

    // Revisar temp/backup > 24h en disco.
    $tempbackupdir = rtrim($dataroot, '/\\') . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'backup';
    if (is_dir($tempbackupdir) && is_readable($tempbackupdir)) {
        $stale = 0;
        $cutoff = time() - 86400;
        $entries = @scandir($tempbackupdir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $mt = @filemtime($tempbackupdir . DIRECTORY_SEPARATOR . $entry);
                if ($mt !== false && $mt < $cutoff) {
                    $stale++;
                }
            }
        }
        if ($stale > 0) {
            $result['alerts'][] = "Temporales huerfanos en moodledata/temp/backup (>24h): {$stale} elemento(s) (se limpiaran automaticamente en --execute).";
        }
    }

    return $result;
}

/**
 * Ejecuta la limpieza profunda post-upgrade v2beta:
 *  1) Deshabilita cron redundante de assignfeedback_editpdfplus (y lo desinstala + purga archivos si --remove-obsolete-plugins).
 *  2) Purga temporales huerfanos de editpdf (tmp_jpg_to_pdf / tmp_rotated_jpg > 24h) via File API oficial.
 *  3) Limpia moodledata/temp/backup (>24h).
 *  4) Configura retencion de logs e historial de notas si estaban en 0 (infinito) y --set-log-retention > 0.
 *  5) Ejecuta VACUUM ANALYZE ligero en PostgreSQL local y opcionalmente --empty-trash.
 *
 * @param string $moodleroot
 * @param string $dataroot
 * @param string $backupdir
 * @param string $phpbin
 * @param bool $runsasroot
 * @param string $webuser
 * @param array $cfg
 * @param array $opts
 * @return string[]
 */
function run_upgrade_deep_cleanup(
    string $moodleroot,
    string $dataroot,
    string $backupdir,
    string $phpbin,
    bool $runsasroot,
    string $webuser,
    array $cfg,
    array $opts
): array {
    $report = [];

    // 1) Gestionar plugin redundante assignfeedback_editpdfplus.
    $removeobsolete = !empty($opts['remove_obsolete_plugins']);
    if ($removeobsolete) {
        run_moodle_cli(
            $moodleroot,
            'admin/cli/uninstall_plugins.php',
            ['--plugins=assignfeedback_editpdfplus', '--run'],
            $phpbin,
            $runsasroot,
            $webuser,
            false
        );
        foreach ([
            $moodleroot . '/public/mod/assign/feedback/editpdfplus',
            $moodleroot . '/mod/assign/feedback/editpdfplus',
        ] as $epdir) {
            if (is_dir($epdir)) {
                $rmdest = rtrim($backupdir, '/\\') . '/removed_plugins';
                if (!is_dir($rmdest)) {
                    @mkdir($rmdest, 0700, true);
                }
                $target = $rmdest . '/editpdfplus_' . date('Ymd_His');
                if (@rename($epdir, $target)) {
                    $report[] = "Plugin redundante editpdfplus retirado y respaldado en {$target}";
                }
            }
        }
    }

    // 2) Ejecutar bloque consolidado dentro de Moodle como usuario web (cron editpdfplus, File API y retencion).
    $retentiondays = (int)($opts['set_log_retention'] ?? 365);
    $emptytrash = !empty($opts['empty_trash']) ? '1' : '0';
    $purgeeditpdfplus = $removeobsolete ? '1' : '0';

    $phpbody = <<<'PHPCODE'
$purgeEditPdfPlus = ($argv[1] ?? '0') === '1';
$retentionDays = max(0, (int)($argv[2] ?? '365'));
$emptyTrash = ($argv[3] ?? '0') === '1';
$msgs = [];

// A) Asegurar que la tarea redundante de editpdfplus quede deshabilitada para frenar duplicacion.
try {
    $taskrec = $DB->get_record('task_scheduled', ['classname' => '\\assignfeedback_editpdfplus\\task\\convert_submissions']);
    if ($taskrec && (int)$taskrec->disabled === 0) {
        $DB->set_field('task_scheduled', 'disabled', 1, ['id' => $taskrec->id]);
        $msgs[] = 'Tarea redundante \\assignfeedback_editpdfplus\\task\\convert_submissions deshabilitada automaticamente.';
    }
} catch (\Throwable $e) {
    $msgs[] = 'Aviso al revisar cron editpdfplus: ' . $e->getMessage();
}

$fs = get_file_storage();

// B) Si se solicito --remove-obsolete-plugins, purgar archivos huerfanos de assignfeedback_editpdfplus via File API
//    usando paginacion por clave (id > lastid, lotes de 5000) para escalar a >500k filas sin cortar cursor.
if ($purgeEditPdfPlus) {
    $cnt = 0;
    $bytes = 0;
    try {
        $lastid = 0;
        while (true) {
            core_php_time_limit::raise(0);
            $batch = $DB->get_records_select(
                'files',
                "id > ? AND filename <> '.' AND component = 'assignfeedback_editpdfplus'",
                [$lastid],
                'id ASC',
                'id, filesize',
                0,
                5000
            );
            if (empty($batch)) {
                break;
            }
            foreach ($batch as $rec) {
                $lastid = (int)$rec->id;
                $sf = $fs->get_file_by_id($lastid);
                if ($sf) {
                    $sf->delete();
                    $cnt++;
                    $bytes += (int)$rec->filesize;
                }
            }
        }
        if ($cnt > 0) {
            $msgs[] = sprintf('Purgados %d archivos huerfanos de editpdfplus (%.2f GB brutos -> trashdir).', $cnt, $bytes / 1073741824);
        }
    } catch (\Throwable $e) {
        $msgs[] = 'Aviso al purgar editpdfplus via File API: ' . $e->getMessage();
    }
}

// C) Purgar basura temporal de editpdf (>24h): tmp_jpg_to_pdf y tmp_rotated_jpg (paginado por clave, lotes de 5000).
try {
    $cutoff = time() - 86400;
    $tcnt = 0;
    $tbytes = 0;
    $tlastid = 0;
    while (true) {
        core_php_time_limit::raise(0);
        $tbatch = $DB->get_records_select(
            'files',
            "id > ? AND filename <> '.' AND component = 'assignfeedback_editpdf' AND filearea IN ('tmp_jpg_to_pdf', 'tmp_rotated_jpg') AND timecreated < ?",
            [$tlastid, $cutoff],
            'id ASC',
            'id, filesize',
            0,
            5000
        );
        if (empty($tbatch)) {
            break;
        }
        foreach ($tbatch as $rec) {
            $tlastid = (int)$rec->id;
            $sf = $fs->get_file_by_id($tlastid);
            if ($sf) {
                $sf->delete();
                $tcnt++;
                $tbytes += (int)$rec->filesize;
            }
        }
    }
    if ($tcnt > 0) {
        $msgs[] = sprintf('Purgados %d temporales editpdf >24h (%.2f GB -> trashdir).', $tcnt, $tbytes / 1073741824);
    }
} catch (\Throwable $e) {
    $msgs[] = 'Aviso al purgar temporales editpdf: ' . $e->getMessage();
}

// D) Configurar retencion de logs e historial de notas si estaban en 0 (infinito) y $retentionDays > 0.
if ($retentionDays > 0) {
    try {
        $curlog = $DB->get_field('config_plugins', 'value', ['plugin' => 'logstore_standard', 'name' => 'loglifetime']);
        if ($curlog !== false && (int)$curlog === 0) {
            set_config('loglifetime', $retentionDays, 'logstore_standard');
            $msgs[] = "Retencion de logs configurada: logstore_standard/loglifetime = {$retentionDays} dias (antes: infinito).";
        }
        $curgh = $DB->get_field('config', 'value', ['name' => 'gradehistorylifetime']);
        if ($curgh !== false && (int)$curgh === 0) {
            set_config('gradehistorylifetime', $retentionDays);
            $msgs[] = "Retencion de historial de notas configurada: gradehistorylifetime = {$retentionDays} dias (antes: infinito).";
        }
    } catch (\Throwable $e) {
        $msgs[] = 'Aviso al configurar retencion de BD: ' . $e->getMessage();
    }
}

// E) Ejecutar file_trash_cleanup_task si se solicito --empty-trash.
if ($emptyTrash) {
    try {
        $task = new \core\task\file_trash_cleanup_task();
        $task->execute();
        $msgs[] = 'Tarea oficial file_trash_cleanup_task ejecutada.';
    } catch (\Throwable $e) {
        $msgs[] = 'Aviso al ejecutar file_trash_cleanup_task: ' . $e->getMessage();
    }
}

echo json_encode($msgs, JSON_UNESCAPED_UNICODE);
PHPCODE;

    [$code, $out] = run_moodle_isolated_php(
        $moodleroot,
        $phpbin,
        $runsasroot,
        $webuser,
        $phpbody,
        [$purgeeditpdfplus, (string)$retentiondays, $emptytrash]
    );
    if ($code === 0 && $out !== '') {
        $decoded = decode_last_json_line($out);
        if (is_array($decoded)) {
            foreach ($decoded as $m) {
                $report[] = (string)$m;
            }
        }
    }

    // 3) Limpiar temporales huerfanos en moodledata/temp/backup (>24h).
    $tempbackupdir = rtrim($dataroot, '/\\') . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'backup';
    if (is_dir($tempbackupdir) && is_readable($tempbackupdir)) {
        $cutoff = time() - 86400;
        $cleaned = 0;
        $entries = @scandir($tempbackupdir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $tempbackupdir . DIRECTORY_SEPARATOR . $entry;
                $mt = @filemtime($full);
                if ($mt === false || $mt >= $cutoff) {
                    continue;
                }
                if (unm_remove_temp_path_recursive($full)) {
                    $cleaned++;
                }
            }
        }
        if ($cleaned > 0) {
            $report[] = "Limpiados {$cleaned} elemento(s) huerfanos en moodledata/temp/backup (>24h).";
        }
    }

    // 4) VACUUM ANALYZE ligero en PostgreSQL local (sin bloquear tablas) tras el upgrade.
    $dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
    $dbhost = strtolower((string)($cfg['dbhost'] ?? 'localhost'));
    $dbname = (string)($cfg['dbname'] ?? '');
    if ($dbtype === 'pgsql' && $dbname !== '' && in_array($dbhost, ['localhost', '127.0.0.1', '::1', ''], true) && $runsasroot) {
        if (find_binary('psql') !== null && find_binary('runuser') !== null) {
            [$vcode, , ] = run_external_capture(['runuser', '-u', 'postgres', '--', 'psql', '-d', $dbname, '-c', 'VACUUM ANALYZE;']);
            if ($vcode === 0) {
                $report[] = "PostgreSQL VACUUM ANALYZE completado sobre '{$dbname}'.";
            }
        }
    }

    if (empty($report)) {
        $report[] = "Sin residuos pendientes: entorno limpio y optimizado.";
    }
    return $report;
}

/**
 * Re-evalua los requisitos remediados (herramientas, PHP/extensiones y BD) tras --auto-fix-preflight.
 *
 * @param string[] $olderrors
 * @param string $source
 * @param bool $runsasroot
 * @param string $webuser
 * @param array $opts
 * @param array $cfg
 * @param array[] $phpchecks
 * @param array<string, string> $phpmap
 * @param array[] $hops
 * @param string $currentphp
 * @param string $backupdir
 * @return string[] Errores de pre-flight que aun persisten.
 */
function recheck_remediated_preflight_errors(
    array $olderrors,
    string $source,
    bool $runsasroot,
    string $webuser,
    array $opts,
    array $cfg,
    array $phpchecks,
    array $phpmap,
    array $hops,
    string $currentphp,
    string $backupdir
): array {
    // Conservar errores no remediables (moodledata, permisos webroot, manifiesto, plugins abort).
    $kept = [];
    foreach ($olderrors as $err) {
        if (
            str_contains($err, "No se encontro 'git'") ||
            str_contains($err, "comando 'tar'") ||
            str_contains($err, "ni 'runuser'") ||
            str_contains($err, "pg_dump") ||
            str_contains($err, "mysqldump") ||
            str_contains($err, "Binario PHP") ||
            str_contains($err, "version de PHP") ||
            str_contains($err, "incompatible con ") ||
            str_contains($err, "extensiones obligatorias") ||
            str_contains($err, "Motor de BD") ||
            str_contains($err, "No se pudo verificar la version del servidor de BD")
        ) {
            continue; // Se re-evalua fresco abajo.
        }
        $kept[] = $err;
    }

    $dbtype = strtolower((string)($cfg['dbtype'] ?? ''));
    if ($source === 'git' && find_binary('git') === null) {
        $kept[] = "Tras remediacion sigue faltando 'git' en PATH.";
    }
    if (!$opts['skip_db_backup'] && in_array($dbtype, ['pgsql', 'postgres7'], true) && (find_binary('pg_dump') === null || find_binary('pg_restore') === null)) {
        $kept[] = "Tras remediacion siguen faltando 'pg_dump'/'pg_restore'.";
    }
    if (!$opts['skip_db_backup'] && in_array($dbtype, ['mysqli', 'mariadb', 'mysql'], true) && find_binary('mysqldump') === null && find_binary('mariadb-dump') === null) {
        $kept[] = "Tras remediacion sigue faltando 'mysqldump'/'mariadb-dump'.";
    }

    foreach ($phpchecks as $chk) {
        $bin = resolve_php_for_branch($chk['branch'], $phpmap);
        $pver = is_executable($bin) ? get_php_binary_version($bin) : null;
        if ($pver === null || version_compare($pver, $chk['min_php'], '<') || version_compare($pver, $chk['max_php'], '>')) {
            $kept[] = "Tras remediacion PHP ({$bin} = " . ($pver ?? 'no encontrado') . ") sigue siendo incompatible con {$chk['label']} (requiere {$chk['min_php']} - {$chk['max_php']}).";
            continue;
        }
        if (version_compare($chk['branch'], '5.2', '>=')) {
            $reqexts = ['curl', 'zip', 'gd', 'intl', 'mbstring', 'xml', 'sodium'];
            if (in_array($dbtype, ['pgsql', 'postgres7'], true)) {
                $reqexts[] = 'pgsql';
            } else if (in_array($dbtype, ['mysqli', 'mariadb', 'mysql'], true)) {
                $reqexts[] = 'mysqli';
            }
            $miss = array_filter($reqexts, static fn(string $e): bool => !php_binary_has_extension($bin, $e));
            if (!empty($miss)) {
                $kept[] = "Tras remediacion siguen faltando extensiones PHP en '{$bin}': " . implode(', ', $miss) . ".";
            }
        }
        // Refrescar cache de max_input_vars para run_moodle_cli().
        get_php_binary_ini_int($bin, 'max_input_vars', true);
    }

    // Elegir el binario PHP remediado con soporte para la BD (evita reutilizar un PHP CLI viejo sin mysqli/pgsql).
    $dbProbePhp = $currentphp;
    $dbReqExt = in_array($dbtype, ['pgsql', 'postgres7'], true) ? 'pgsql' : 'mysqli';
    $probeCandidates = [];
    foreach ($phpchecks as $chk) {
        $probeCandidates[] = resolve_php_for_branch($chk['branch'], $phpmap);
    }
    foreach ($phpmap as $mappedBin) {
        if (is_string($mappedBin) && $mappedBin !== '') {
            $probeCandidates[] = $mappedBin;
        }
    }
    $probeCandidates[] = $currentphp;
    foreach (array_unique($probeCandidates) as $candPhp) {
        if (is_executable($candPhp) && php_binary_has_extension($candPhp, $dbReqExt)) {
            $dbProbePhp = $candPhp;
            break;
        }
    }

    [$liveDbVer, , $recheckDbErr] = detect_database_server_version($cfg, $dbProbePhp);
    if ($liveDbVer !== null) {
        pause_progress_spinner_for_output();
        out_line("Version servidor BD (post-remediacion): {$dbtype} {$liveDbVer}");
        foreach ($hops as $h) {
            $mindb = get_min_db_version_for_moodle($dbtype, $h['major_minor']);
            if ($mindb !== null && version_compare($liveDbVer, $mindb, '<')) {
                $maxcompat = suggest_max_compatible_moodle_branch($dbtype, $liveDbVer);
                $hint = $maxcompat !== null ? " Puede usar --target-branch={$maxcompat} o revisar {$backupdir}/os_upgrade_helper.sh." : '';
                $kept[] = "Tras remediacion el motor BD '{$dbtype}' ({$liveDbVer}) sigue siendo menor al requerido (>= {$mindb}) para Moodle {$h['major_minor']}.{$hint}";
                break;
            }
        }
    } else if (in_array($dbtype, ['pgsql', 'postgres7', 'mysqli', 'mariadb', 'mysql'], true)) {
        $kept[] = "Tras remediacion no se pudo verificar la version del servidor de BD '{$dbtype}' (" . ($recheckDbErr ?? 'error desconocido') . ").";
    }

    return $kept;
}

/**
 * Consulta el valor entero de una directiva php.ini en un binario PHP concreto (con cache en memoria).
 *
 * @param string $phpbin
 * @param string $directive
 * @param bool $refresh
 * @return int|null
 */
function get_php_binary_ini_int(string $phpbin, string $directive, bool $refresh = false): ?int {
    static $cache = [];
    $key = $phpbin . '|' . $directive;
    if (!$refresh && array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    [$code, $out] = run_external_capture([$phpbin, '-r', 'echo (int)ini_get($argv[1]);', '--', $directive]);
    if ($code !== 0 || !preg_match('/^\d+$/', trim($out))) {
        $cache[$key] = null;
        return null;
    }
    $cache[$key] = (int)trim($out);
    return $cache[$key];
}

/**
 * Ejecuta un script CLI de Moodle (ej. admin/cli/upgrade.php) como el usuario web si el orquestador corre como root.
 * Inyecta automaticamente -d max_input_vars=5000 cuando php.ini CLI tiene un valor inferior (requisito Moodle 4.4+/5.x).
 *
 * @param string $moodleroot
 * @param string $relscript
 * @param string[] $args
 * @param string $phpbin
 * @param bool $runsasroot
 * @param string $webuser
 * @param bool $passthrough
 * @return int
 */
function run_moodle_cli(
    string $moodleroot,
    string $relscript,
    array $args,
    string $phpbin,
    bool $runsasroot,
    string $webuser,
    bool $passthrough
): int {
    $script = $moodleroot . '/' . ltrim($relscript, '/');
    if (!is_file($script)) {
        return 1;
    }
    $raw = [$phpbin, '-d', 'memory_limit=-1', '-d', 'max_execution_time=0'];
    $curmiv = get_php_binary_ini_int($phpbin, 'max_input_vars');
    if ($curmiv === null || $curmiv < 5000) {
        $raw[] = '-d';
        $raw[] = 'max_input_vars=5000';
    }
    $raw[] = $script;
    $raw = array_merge($raw, $args);
    $cmd = build_delegated_cmd($raw, $runsasroot, $webuser);
    return run_external($cmd, $moodleroot, null, $passthrough);
}

/**
 * Envuelve un comando con sudo -u <webuser> o runuser cuando el orquestador corre como root.
 *
 * @param string[] $cmd
 * @param bool $runsasroot
 * @param string $webuser
 * @return string[]
 */
function build_delegated_cmd(array $cmd, bool $runsasroot, string $webuser): array {
    if (!$runsasroot) {
        return $cmd;
    }
    $sudo = find_binary('sudo');
    if ($sudo !== null) {
        return array_merge([$sudo, '-u', $webuser, '--'], $cmd);
    }
    $runuser = find_binary('runuser');
    if ($runuser !== null) {
        return array_merge([$runuser, '-u', $webuser, '--'], $cmd);
    }
    return $cmd;
}

/**
 * Ajusta propietario del arbol de codigo al usuario web cuando corre como root.
 *
 * @param string $dir
 * @param bool $runsasroot
 * @param string $webuser
 * @return void
 */
function fix_directory_ownership_if_root(string $dir, bool $runsasroot, string $webuser): void {
    if (!$runsasroot) {
        return;
    }
    $chown = find_binary('chown');
    if ($chown !== null) {
        run_external([$chown, '-R', "{$webuser}:{$webuser}", $dir], null, null, false);
    }
}

/**
 * Ejecuta comando externo devolviendo codigo de salida.
 *
 * @param string[] $cmd
 * @param string|null $cwd
 * @param array|null $env
 * @param bool $passthrough
 * @return int
 */
function run_external(array $cmd, ?string $cwd = null, ?array $env = null, bool $passthrough = false): int {
    if ($passthrough) {
        pause_progress_spinner_for_output();
    }
    $descriptors = $passthrough
        ? [0 => STDIN, 1 => STDOUT, 2 => STDERR]
        : [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = proc_open($cmd, $descriptors, $pipes, $cwd, $env);
    if (!is_resource($proc)) {
        return 1;
    }
    if (!$passthrough) {
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        while (!empty($open)) {
            $read = array_values($open);
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, 0, 120000);
            if ($ready !== false && $ready > 0) {
                foreach ($read as $r) {
                    $chunk = fread($r, 8192);
                    if ($chunk === false || ($chunk === '' && feof($r))) {
                        foreach ($open as $k => $s) {
                            if ($s === $r) {
                                fclose($s);
                                unset($open[$k]);
                                break;
                            }
                        }
                    }
                }
            } else {
                foreach ($open as $k => $s) {
                    if (feof($s)) {
                        fclose($s);
                        unset($open[$k]);
                    }
                }
            }
            tick_progress_spinner();
        }
    }
    return proc_close($proc);
}

/**
 * Ejecuta comando externo capturando stdout y stderr sin bloquear el spinner de progreso.
 *
 * @param string[] $cmd
 * @param string|null $cwd
 * @param array|null $env
 * @return array{0: int, 1: string, 2: string}
 */
function run_external_capture(array $cmd, ?string $cwd = null, ?array $env = null): array {
    $pipes = [];
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
    if (!is_resource($proc)) {
        return [1, '', 'proc_open fallo'];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = '';
    $err = '';
    $open = [1 => $pipes[1], 2 => $pipes[2]];
    while (!empty($open)) {
        $read = array_values($open);
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, 0, 120000);
        if ($ready !== false && $ready > 0) {
            foreach ($read as $r) {
                $chunk = fread($r, 16384);
                if ($chunk !== false && $chunk !== '') {
                    if ($r === $pipes[1]) {
                        $out .= $chunk;
                    } else {
                        $err .= $chunk;
                    }
                }
                if ($chunk === false || ($chunk === '' && feof($r))) {
                    foreach ($open as $k => $s) {
                        if ($s === $r) {
                            fclose($s);
                            unset($open[$k]);
                            break;
                        }
                    }
                }
            }
        } else {
            foreach ($open as $k => $s) {
                if (feof($s)) {
                    fclose($s);
                    unset($open[$k]);
                }
            }
        }
        tick_progress_spinner();
    }
    return [proc_close($proc), $out, $err];
}

/**
 * Descarga contenido de texto HTTP/HTTPS (cURL preferido, fallback stream).
 *
 * @param string $url
 * @return string|null
 */
function http_get_text(string $url): ?string {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_USERAGENT => 'MoodleAutoUpgrader/5.x',
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static function (): int {
                tick_progress_spinner();
                return 0;
            },
        ]);
        $body = curl_exec($ch);
        $httpcode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($body !== false && $httpcode >= 200 && $httpcode < 300) ? (string)$body : null;
    }
    $ctx = stream_context_create(['http' => ['timeout' => 30, 'user_agent' => 'MoodleAutoUpgrader/5.x']]);
    $body = @file_get_contents($url, false, $ctx);
    return $body !== false ? $body : null;
}

/**
 * Descarga un archivo binario HTTP/HTTPS a disco.
 *
 * @param string $url
 * @param string $destfile
 * @return bool
 */
function http_download_file(string $url, string $destfile): bool {
    if (function_exists('curl_init')) {
        $fp = fopen($destfile, 'wb');
        if ($fp === false) {
            return false;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_USERAGENT => 'MoodleAutoUpgrader/5.x',
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static function ($resource, float $dlTotal, float $dlNow): int {
                $hint = $dlTotal > 0
                    ? sprintf('%.1f/%.1f MB', $dlNow / 1048576, $dlTotal / 1048576)
                    : ($dlNow > 0 ? sprintf('%.1f MB', $dlNow / 1048576) : '');
                tick_progress_spinner($hint);
                return 0;
            },
        ]);
        $ok = curl_exec($ch);
        $httpcode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);
        return $ok !== false && $httpcode >= 200 && $httpcode < 300 && filesize($destfile) > 0;
    }
    $data = http_get_text($url);
    return $data !== null && file_put_contents($destfile, $data) !== false;
}

/**
 * Parsea --php-map="3.9:/usr/bin/php7.4,4.1:/usr/bin/php8.1,5.3:/usr/bin/php8.3".
 *
 * @param string $raw
 * @return array<string, string>
 */
function parse_php_map(string $raw): array {
    $map = [];
    if (trim($raw) === '') {
        return $map;
    }
    foreach (explode(',', $raw) as $item) {
        $parts = explode(':', trim($item), 2);
        if (count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '') {
            $map[trim($parts[0])] = trim($parts[1]);
        }
    }
    return $map;
}

/**
 * Devuelve el binario PHP configurado para una rama (o PHP_BINARY por defecto).
 *
 * @param string $majorminor
 * @param array $phpmap
 * @return string
 */
function resolve_php_for_branch(string $majorminor, array $phpmap): string {
    return $phpmap[$majorminor] ?? PHP_BINARY;
}

/**
 * Obtiene la version de un binario PHP dado.
 *
 * @param string $phpbin
 * @return string|null
 */
function get_php_binary_version(string $phpbin): ?string {
    [$code, $out] = run_external_capture([$phpbin, '-r', 'echo PHP_VERSION;']);
    return ($code === 0 && trim($out) !== '') ? trim($out) : null;
}

/**
 * Verifica si un binario PHP tiene cargada una extension especifica.
 *
 * @param string $phpbin
 * @param string $ext
 * @return bool
 */
function php_binary_has_extension(string $phpbin, string $ext): bool {
    [$code, $out] = run_external_capture([$phpbin, '-r', 'echo extension_loaded($argv[1]) ? "1" : "0";', $ext]);
    return $code === 0 && trim($out) === '1';
}

/**
 * Localiza un binario ejecutable en rutas estandar o PATH sin shell.
 *
 * @param string $name
 * @return string|null
 */
function find_binary(string $name): ?string {
    $dirs = ['/usr/bin', '/usr/local/bin', '/bin', '/usr/sbin'];
    $path = getenv('PATH');
    if (is_string($path) && $path !== '') {
        $dirs = array_merge($dirs, explode(PATH_SEPARATOR, $path));
    }
    foreach (array_unique($dirs) as $dir) {
        $bin = rtrim(trim($dir), '/\\') . DIRECTORY_SEPARATOR . $name;
        if (is_file($bin) && is_executable($bin)) {
            return $bin;
        }
    }
    return null;
}

/**
 * Copia recursiva de directorios preservando permisos.
 *
 * @param string $src
 * @param string $dst
 * @return void
 */
function recursive_copy_dir(string $src, string $dst): void {
    if (!is_dir($dst)) {
        mkdir($dst, 0755, true);
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        tick_progress_spinner();
        $target = $dst . DIRECTORY_SEPARATOR . $it->getSubPathname();
        if ($item->isLink()) {
            if (file_exists($target) || is_link($target)) {
                @unlink($target);
            }
            @symlink((string)readlink($item->getPathname()), $target);
        } else if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0755, true);
            }
        } else {
            copy($item->getPathname(), $target);
        }
    }
}

/**
 * Eliminacion recursiva de un directorio temporal o de plugin reemplazado.
 *
 * @param string $dir
 * @return void
 */
function recursive_delete_dir(string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        tick_progress_spinner();
        if ($item->isDir() && !$item->isLink()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

/**
 * Mantiene el estado global de la barra de progreso y del spinner animado en tiempo real.
 *
 * @param array|null $update
 * @return array
 */
function progress_spinner_state(?array $update = null): array {
    static $state = [
        'active' => false,
        'use_inline' => false,
        'base_line' => '',
        'step_started' => 0.0,
        'frame' => 0,
        'last_draw' => 0.0,
        'dirty_inline' => false,
    ];
    if ($update !== null) {
        $state = array_merge($state, $update);
    }
    return $state;
}

/**
 * Redibuja el spinner animado (Braille + temporizador mm:ss) cada 120ms durante operaciones largas.
 *
 * @param string $detail Detalle opcional en curso (ej. MB descargados).
 * @return void
 */
function tick_progress_spinner(string $detail = ''): void {
    $st = progress_spinner_state();
    if (empty($st['active']) || empty($st['use_inline'])) {
        return;
    }
    $now = microtime(true);
    if (($now - (float)$st['last_draw']) < 0.12) {
        return;
    }
    $frames = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];
    $frameidx = ((int)$st['frame'] + 1) % count($frames);
    $elapsed = max(0, (int)floor($now - (float)$st['step_started']));
    $timestr = sprintf('%02d:%02d', intdiv($elapsed, 60), $elapsed % 60);
    $suffix = $detail !== '' ? " {$frames[$frameidx]} {$timestr} ({$detail})" : " {$frames[$frameidx]} {$timestr}";

    progress_spinner_state([
        'frame' => $frameidx,
        'last_draw' => $now,
        'dirty_inline' => true,
    ]);
    fwrite(STDOUT, "\r\033[K" . $st['base_line'] . $suffix);
    fflush(STDOUT);
}

/**
 * Inicia un spinner animado temporal para fases de consulta/pre-flight (sin barra porcentual).
 *
 * @param string $label
 * @param bool $useinlinebar
 * @return void
 */
function start_phase_spinner(string $label, bool $useinlinebar): void {
    $now = microtime(true);
    progress_spinner_state([
        'active' => true,
        'use_inline' => $useinlinebar,
        'base_line' => "  {$label}...",
        'step_started' => $now,
        'frame' => 0,
        'last_draw' => $now,
        'dirty_inline' => $useinlinebar,
    ]);
    if ($useinlinebar) {
        fwrite(STDOUT, "\r\033[K  {$label}... ⠋ 00:00");
        fflush(STDOUT);
    } else {
        fwrite(STDOUT, "  {$label}..." . PHP_EOL);
        fflush(STDOUT);
    }
}

/**
 * Detiene y limpia el spinner de fase de consulta/pre-flight.
 *
 * @param string $doneline Opcional: linea de cierre a imprimir tras limpiar el spinner.
 * @return void
 */
function stop_phase_spinner(string $doneline = ''): void {
    $st = progress_spinner_state();
    if (!empty($st['dirty_inline'])) {
        fwrite(STDOUT, "\r\033[K");
        fflush(STDOUT);
    }
    progress_spinner_state(['active' => false, 'dirty_inline' => false]);
    if ($doneline !== '') {
        fwrite(STDOUT, $doneline . PHP_EOL);
        fflush(STDOUT);
    }
}

/**
 * Salta a una linea limpia debajo de la barra inline antes de emitir salida de un subproceso en passthrough.
 *
 * @return void
 */
function pause_progress_spinner_for_output(): void {
    $st = progress_spinner_state();
    if (!empty($st['dirty_inline'])) {
        fwrite(STDOUT, PHP_EOL);
        fflush(STDOUT);
        progress_spinner_state(['dirty_inline' => false]);
    }
}

/**
 * Avanza la barra de progreso por etapas e inicializa el spinner animado para esa etapa.
 *
 * @param int $current
 * @param int $total
 * @param string $label
 * @param bool $useinlinebar
 * @return void
 */
function advance_progress(int &$current, int $total, string $label, bool $useinlinebar): void {
    $current = min($total, $current + 1);
    $percent = ($current / max(1, $total)) * 100.0;
    $filled = (int)round(($percent / 100.0) * 24);
    $bar = '[' . str_repeat($useinlinebar ? '█' : '#', $filled) . str_repeat($useinlinebar ? '░' : '-', 24 - $filled) . ']';
    $msg = sprintf("%s %5.1f%% [%02d/%02d] %s", $bar, $percent, $current, $total, $label);
    $now = microtime(true);
    progress_spinner_state([
        'active' => true,
        'use_inline' => $useinlinebar,
        'base_line' => $msg,
        'step_started' => $now,
        'frame' => 0,
        'last_draw' => $now,
        'dirty_inline' => $useinlinebar,
    ]);
    if ($useinlinebar) {
        fwrite(STDOUT, "\r\033[K" . $msg . " ⠋ 00:00");
        fflush(STDOUT);
    } else {
        fwrite(STDOUT, $msg . PHP_EOL);
        fflush(STDOUT);
    }
}

function out_line_safe(string $text, bool $useinlinebar): void {
    if ($useinlinebar) {
        fwrite(STDOUT, "\r\033[K");
        progress_spinner_state(['dirty_inline' => false]);
    }
    fwrite(STDOUT, $text . PHP_EOL);
    fflush(STDOUT);
}

function finish_progress_bar(bool $useinlinebar): void {
    $st = progress_spinner_state();
    if ($useinlinebar && !empty($st['dirty_inline'])) {
        fwrite(STDOUT, PHP_EOL);
        fflush(STDOUT);
    }
    progress_spinner_state(['active' => false, 'dirty_inline' => false]);
}

function out_heading(string $title): void {
    fwrite(STDOUT, "== {$title} ==" . PHP_EOL);
    fflush(STDOUT);
}

function out_line(string $text): void {
    fwrite(STDOUT, $text . PHP_EOL);
    fflush(STDOUT);
}

function out_separator(): void {
    fwrite(STDOUT, str_repeat('-', 79) . PHP_EOL);
    fflush(STDOUT);
}

function out_problem(string $text): void {
    fwrite(STDERR, $text . PHP_EOL);
    fflush(STDERR);
}

function get_current_os_uid(): ?int {
    if (function_exists('posix_geteuid')) {
        return posix_geteuid();
    }
    return DIRECTORY_SEPARATOR === '/' && function_exists('getmyuid') ? getmyuid() : null;
}

function get_current_os_username(): string {
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $pw = posix_getpwuid(posix_geteuid());
        if (is_array($pw) && !empty($pw['name'])) {
            return (string)$pw['name'];
        }
    }
    return get_current_user() ?: 'desconocido';
}

/**
 * Relanza el orquestador dentro de tmux usando execvp() directo (sin /usr/sbin/nologin).
 *
 * @param string $sessionname
 * @param bool $detach
 * @param string[] $argv
 * @return void
 */
function relaunch_in_tmux(string $sessionname, bool $detach, array $argv): void {
    if (getenv('TMUX') !== false && getenv('TMUX') !== '') {
        out_line("Nota: Ya se encuentra dentro de tmux. Continuando sin anidar.");
        return;
    }
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $sessionname)) {
        out_problem("Nombre invalido para --tmux-session: '{$sessionname}'.");
        exit(2);
    }
    $tmuxbin = find_binary('tmux');
    if ($tmuxbin === null) {
        out_problem("Error: 'tmux' no esta instalado. Instalelo con 'sudo apt install tmux' o 'sudo dnf install tmux'.");
        exit(2);
    }

    [$chkcode] = run_external_capture([$tmuxbin, 'has-session', '-t', '=' . $sessionname]);
    if ($chkcode === 0) {
        out_problem("Ya existe la sesion tmux '{$sessionname}'. Reconecte con: tmux attach -t {$sessionname}");
        exit(2);
    }

    $pharfile = class_exists('Phar') ? Phar::running(false) : '';
    $scriptpath = $pharfile !== '' ? $pharfile : realpath(__FILE__);
    if ($scriptpath === false) {
        out_problem("Error: No se pudo resolver la ruta absoluta del script para lanzarlo en tmux.");
        exit(2);
    }
    $childargv = [PHP_BINARY, $scriptpath];
    if ($pharfile !== '') {
        $childargv[] = defined('UNM_PHAR_SUBCOMMAND') ? (string)UNM_PHAR_SUBCOMMAND : 'upgrade';
    }
    $skip = false;
    for ($i = 1; $i < count($argv); $i++) {
        $a = $argv[$i];
        if ($skip) {
            $skip = false;
            continue;
        }
        if ($a === '--tmux' || $a === '--tmux-detach' || str_starts_with($a, '--tmux-session=')) {
            continue;
        }
        if ($a === '--tmux-session') {
            $skip = true;
            continue;
        }
        $childargv[] = $a;
    }

    $workdir = getcwd() ?: dirname((string)$scriptpath);
    $safe = array_map(static fn(string $a): string => $a === ';' ? '\;' : $a, $childargv);
    $createcmd = array_merge(
        [
            $tmuxbin, 'new-session', '-d', '-s', $sessionname, '-c', $workdir, '--', 'sleep', '10',
            ';', 'set-option', '-t', $sessionname . ':', '-w', 'remain-on-exit', 'on',
            ';', 'set-option', '-t', $sessionname, 'history-limit', '10000',
        ],
        unm_tmux_branding_args($sessionname),
        [
            ';', 'respawn-pane', '-k', '-t', $sessionname . ':', '-c', $workdir, '--',
        ],
        $safe
    );

    if (run_external($createcmd, null, null, true) !== 0) {
        out_problem("Error: No se pudo crear la sesion tmux '{$sessionname}'.");
        exit(5);
    }

    out_line("Sesion tmux creada: {$sessionname} (remain-on-exit=on)");
    out_line("  - Despegar : Ctrl+B luego D | Cerrar fin: Ctrl+B luego X y Y");

    $istty = function_exists('stream_isatty') && stream_isatty(STDIN) && stream_isatty(STDOUT);
    if ($detach || !$istty) {
        exit(0);
    }
    exit(run_external([$tmuxbin, 'attach-session', '-t', '=' . $sessionname], null, null, true));
}

/**
 * Parsea opciones CLI de upgrade_moodle.php.
 *
 * @param string[] $argv
 * @return array
 */
function parse_upgrader_cli_options(array $argv): array {
    $opts = [
        'help' => false,
        'dry_run' => false,
        'execute' => false,
        'moodle_root' => null,
        'target_branch' => null,
        'force_same_branch' => false,
        'web_user' => 'www-data',
        'php_map' => '',
        'source' => 'git',
        'custom_plugins_file' => null,
        'on_missing_plugin' => 'keep',
        'allow_beta_plugins' => false,
        'backup_dir' => null,
        'backup_moodledata_dir' => null,
        'skip_db_backup' => false,
        'generate_public_redirect' => false,
        'keep_maintenance' => false,
        'auto_fix_preflight' => false,
        'no_auto_fix_preflight' => false,
        'allow_os_upgrade' => false,
        'skip_deep_clean' => false,
        'remove_obsolete_plugins' => false,
        'set_log_retention' => 365,
        'empty_trash' => false,
        'plain_progress' => false,
        'tmux' => false,
        'tmux_session' => null,
        'tmux_detach' => false,
    ];

    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '-h' || $arg === '--help') {
            $opts['help'] = true;
        } else if ($arg === '--dry-run') {
            $opts['dry_run'] = true;
        } else if ($arg === '--execute') {
            $opts['execute'] = true;
        } else if ($arg === '--force-same-branch') {
            $opts['force_same_branch'] = true;
        } else if ($arg === '--allow-beta-plugins') {
            $opts['allow_beta_plugins'] = true;
        } else if ($arg === '--skip-db-backup') {
            $opts['skip_db_backup'] = true;
        } else if ($arg === '--generate-public-redirect') {
            $opts['generate_public_redirect'] = true;
        } else if ($arg === '--keep-maintenance') {
            $opts['keep_maintenance'] = true;
        } else if ($arg === '--auto-fix-preflight') {
            $opts['auto_fix_preflight'] = true;
        } else if ($arg === '--no-auto-fix-preflight') {
            $opts['no_auto_fix_preflight'] = true;
        } else if ($arg === '--allow-os-upgrade') {
            $opts['allow_os_upgrade'] = true;
        } else if ($arg === '--skip-deep-clean') {
            $opts['skip_deep_clean'] = true;
        } else if ($arg === '--remove-obsolete-plugins') {
            $opts['remove_obsolete_plugins'] = true;
        } else if ($arg === '--empty-trash') {
            $opts['empty_trash'] = true;
        } else if (str_starts_with($arg, '--set-log-retention=')) {
            $rawret = substr($arg, strlen('--set-log-retention='));
            if (!ctype_digit($rawret)) {
                fwrite(STDERR, "Valor invalido para --set-log-retention: '{$rawret}'. Indique un entero >= 0.\n");
                exit(2);
            }
            $opts['set_log_retention'] = (int)$rawret;
        } else if ($arg === '--plain-progress') {
            $opts['plain_progress'] = true;
        } else if ($arg === '--tmux') {
            $opts['tmux'] = true;
        } else if ($arg === '--tmux-detach') {
            $opts['tmux_detach'] = true;
        } else if (str_starts_with($arg, '--moodle-root=')) {
            $opts['moodle_root'] = substr($arg, strlen('--moodle-root='));
        } else if (str_starts_with($arg, '--target-branch=')) {
            $opts['target_branch'] = substr($arg, strlen('--target-branch='));
        } else if (str_starts_with($arg, '--web-user=')) {
            $opts['web_user'] = substr($arg, strlen('--web-user='));
        } else if (str_starts_with($arg, '--php-map=')) {
            $opts['php_map'] = substr($arg, strlen('--php-map='));
        } else if (str_starts_with($arg, '--source=')) {
            $val = strtolower(substr($arg, strlen('--source=')));
            if (!in_array($val, ['git', 'tarball'], true)) {
                fwrite(STDERR, "Valor invalido para --source: '{$val}'. Use 'git' o 'tarball'.\n");
                exit(2);
            }
            $opts['source'] = $val;
        } else if (str_starts_with($arg, '--custom-plugins-file=')) {
            $opts['custom_plugins_file'] = substr($arg, strlen('--custom-plugins-file='));
        } else if (str_starts_with($arg, '--on-missing-plugin=')) {
            $val = strtolower(substr($arg, strlen('--on-missing-plugin=')));
            if (!in_array($val, ['keep', 'abort', 'skip'], true)) {
                fwrite(STDERR, "Valor invalido para --on-missing-plugin: '{$val}'. Use keep, abort o skip.\n");
                exit(2);
            }
            $opts['on_missing_plugin'] = $val;
        } else if (str_starts_with($arg, '--backup-dir=')) {
            $opts['backup_dir'] = substr($arg, strlen('--backup-dir='));
        } else if (str_starts_with($arg, '--backup-moodledata-dir=')) {
            $opts['backup_moodledata_dir'] = substr($arg, strlen('--backup-moodledata-dir='));
        } else if (str_starts_with($arg, '--tmux-session=')) {
            $opts['tmux_session'] = substr($arg, strlen('--tmux-session='));
        } else {
            fwrite(STDERR, "Opcion desconocida: '{$arg}'. Use --help para ver las opciones.\n");
            exit(2);
        }
    }

    return $opts;
}

/**
 * Imprime la ayuda completa del actualizador.
 *
 * @return void
 */
function print_upgrader_help(): void {
    $help = <<<'EOT'
Orquestador automatico de actualizacion de Moodle (2.x/3.x/4.x/5.x -> ultima estable 5.3+ LTS).

Uso recomendado (ejecutando con permisos sobre el padre web y delegando CLI a www-data):
  sudo php admin/cli/upgrade_moodle.php --moodle-root=/var/www/html/moodle --web-user=www-data --dry-run
  sudo php admin/cli/upgrade_moodle.php --moodle-root=/var/www/html/moodle --web-user=www-data --execute --tmux

Modos:
  --dry-run                        Simula y audita todo el plan sin tocar disco ni BD (defecto si se omite --execute).
  --execute                        Ejecuta la actualizacion completa desatendida paso a paso.

Opciones principales:
  --moodle-root=RUTA               Ruta raiz de Moodle (autodetectada si el script esta en admin/cli/).
  --web-user=USUARIO               Usuario del servidor web para ejecutar CLI de Moodle y permisos (defecto: www-data).
  --target-branch=RAMA             Rama objetivo (ej. MOODLE_503_STABLE). Por defecto detecta la ultima estable en moodle.org.
  --force-same-branch              Actualiza al ultimo build semanal aunque ya este en la misma rama.
  --source=git|tarball             Origen del codigo de Moodle (defecto: git).
  --php-map=MAPA                   Binarios PHP por salto para migraciones multi-version:
                                   ej. --php-map="3.9:/usr/bin/php7.4,4.1:/usr/bin/php8.1,4.5:/usr/bin/php8.3,5.3:/usr/bin/php8.3"

Plugins propios y de terceros:
  --custom-plugins-file=RUTA       Manifiesto de plugins propios (formato por linea: component|git_url_o_ruta|rama_o_tag).
  --on-missing-plugin=MODO         Que hacer si un plugin no tiene version en Moodle.org para un salto:
                                     keep (defecto: preserva desde version previa), abort, skip.
  --allow-beta-plugins             Permite instalar versiones beta/RC de plugins si no hay version estable.

Respaldos, /public y tmux:
  --backup-dir=RUTA                Carpeta privada fuera del webroot para backups BD, config.php y rollback_*.sh.
  --backup-moodledata-dir=RUTA     Opcional: respalda moodledata con rsync -aH (evita copiar 1,5 TB si no se pide).
  --skip-db-backup                 Omite dump automatico de BD (solo si ya tomo backup externo/snapshot).
  --generate-public-redirect       Fuerza regeneracion de .htaccess en raiz (-> /public) y public/.htaccess (r.php).
  --keep-maintenance               Deja el sitio en modo mantenimiento al finalizar para verificacion previa.
  --auto-fix-preflight             Fuerza actualizacion de paquetes SO, herramientas CLI, PHP/extensiones,
                                   max_input_vars=5000 y BD local (en --execute como root se activa automaticamente
                                   ante requisitos incumplidos).
  --no-auto-fix-preflight          Desactiva la auto-remediacion automatica en --execute (aborta si falla pre-flight).
  --allow-os-upgrade               Junto con --auto-fix-preflight, autoriza actualizacion mayor de distribucion (Ubuntu
                                   do-release-upgrade LTS) si el SO actual es EOL; sale con codigo 10 pidiendo reinicio.

Limpieza profunda y plugins redundantes/invalidos (v4.8):
  --skip-deep-clean                Desactiva la limpieza profunda post-upgrade (temporales editpdf, temp/backup, logs, VACUUM).
  --remove-obsolete-plugins        Desinstala plugins redundantes detectados (ej. assignfeedback_editpdfplus), respalda su
                                   codigo en <backup-dir>/removed_plugins/ y purga sus archivos huerfanos via File API.
  --set-log-retention=DIAS         Si loglifetime o gradehistorylifetime estan en 0 (infinito), los fija a DIAS (defecto: 365;
                                   use 0 para mantener infinito).
  --empty-trash                    Ejecuta file_trash_cleanup_task al finalizar la limpieza profunda.
  --plain-progress                 Salida linea por linea con barra ASCII.
  --tmux / --tmux-session=NOMBRE / --tmux-detach
  -h, --help                       Muestra esta ayuda.

Codigos de salida:
  0  Exito (o simulacion --dry-run sin bloqueadores)
  1  Error durante ejecucion de upgrade (mantenimiento permanece ACTIVO; use rollback_*.sh)
  2  Error de parametros o pre-flight (no modifico disco ni BD)
  3  Error en backup previo (BD / config.php / moodledata)
  4  Error descargando o verificando core o plugins (MD5 / Zip-Slip)
  5  Error al iniciar sesion tmux
  10 Actualizacion mayor del SO completada: requiere reinicio ('sudo reboot') antes de re-ejecutar upgrade_moodle.php
EOT;
    fwrite(STDOUT, $help . PHP_EOL);
}
