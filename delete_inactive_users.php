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
 * Script CLI para eliminar usuarios inactivos (> 2 anos sin ingresar) que NO tengan
 * perfil de sistema de Gestor (Manager) en Moodle 5.x.
 *
 * Compatible con Moodle 5.0 y Moodle 5.1+ (estructura con directorio public/).
 * Ubicacion recomendada en el servidor: <moodle_root>/admin/cli/delete_inactive_users.php
 *
 * Caracteristicas de seguridad y alta escala (~16.000 usuarios, ~900 cursos, ~1,5 TB):
 *  - Usa la API oficial delete_user($user) con re-verificacion fresca antes de cada eliminacion.
 *  - Protege obligatoriamente: TODOS los Site Admins (de cualquier plugin auth), usuario invitado,
 *    Gestores a nivel de sistema (CONTEXT_SYSTEM: arquetipo/shortname 'manager'), usuarios ya
 *    eliminados y cuentas con tokens activos de Web Services.
 *  - Protege cuentas recien creadas (nunca borra cuentas con lastaccess=0 creadas hace < 2 anos).
 *  - Previene timeouts y OOM: core_php_time_limit::raise(0), liberacion periodica de caches/logs,
 *    soporte de lotes (--limit) y reanudacion consistente con cutoff fijo (--resume-file).
 *  - Incluye simulacion (--dry-run), auditoria de impacto en matriculas/calificaciones/auth externos
 *    y exportacion segura a CSV (--export-csv) con proteccion contra CSV Injection.
 *
 * @package    core
 * @subpackage cli
 * @copyright  Universidad Nacional de Moreno - Direccion de Entornos Virtuales
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

if (!defined('CLI_SCRIPT')) {
    define('CLI_SCRIPT', true);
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
// Compatibilidad PHP 7.4+ (servidores legacy).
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

// Localizar config.php de forma compatible con Moodle 5.0 (<root>/admin/cli/),
// Moodle 5.1-5.3+ (<root>/admin/cli/, <root>/admin/cli/custom/ o <root>/public/admin/cli/) y ejecucion .phar.
$unmbasedir = unm_script_base_dir(__DIR__);
$configcandidates = [
    $unmbasedir . '/../../config.php',
    $unmbasedir . '/../../../config.php',
    $unmbasedir . '/../../../../config.php',
];
if (getcwd() !== false) {
    $configcandidates[] = getcwd() . '/config.php';
}
$configpath = null;
foreach ($configcandidates as $candidate) {
    if (is_readable($candidate)) {
        $configpath = $candidate;
        break;
    }
}
if ($configpath === null) {
    fwrite(
        STDERR,
        "Error: No se encontro config.php en '../../', '../../../' ni '../../../../config.php'. " .
        "Coloque este script en <moodle_root>/admin/cli/delete_inactive_users.php." . PHP_EOL
    );
    exit(2);
}

require($configpath);
require_once($CFG->libdir . '/clilib.php');
if (!method_exists(\core\user::class, 'delete_user') && is_readable($CFG->dirroot . '/user/lib.php')) {
    require_once($CFG->dirroot . '/user/lib.php');
}

// -----------------------------------------------------------------------------
// 1. Definicion y validacion estricta de parametros CLI.
// -----------------------------------------------------------------------------
$usage = <<<'EOT'
Elimina usuarios de Moodle 5.x con mas de 2 anos sin ingresar y sin rol de sistema Gestor.

Uso:
  sudo -u www-data php -d memory_limit=2G admin/cli/delete_inactive_users.php --dry-run [OPCIONES]
  sudo -u www-data php -d memory_limit=2G admin/cli/delete_inactive_users.php --execute [OPCIONES]

Modos de ejecucion (obligatorio indicar exactamente uno):
  --dry-run                     Simula la ejecucion sin eliminar usuarios ni escribir --resume-file.
  --execute                     Ejecuta la eliminacion real mediante delete_user().

Criterio temporal y de seleccion (opcional; por defecto: inactivos > 2 anos calendario):
  --years=INT                   Anos de inactividad/antiguedad requeridos (por defecto: 2).
  --months=INT                  Meses de inactividad/antiguedad requeridos (ej. --months=18).
  --days=INT                    Dias exactos de inactividad/antiguedad requeridos (ej. --days=730).
  --cutoff-date=YYYY-MM-DD      Fecha limite explicita (usuarios sin ingreso o creados antes de esta fecha).
  --include-never-logged-in     Incluye ADEMAS usuarios que NUNCA ingresaron (lastaccess/login=0) cuya cuenta
                                fue creada ANTES de la fecha de corte (timecreated > 0 y < cutoff).
  --only-never-logged-in        Selecciona UNICAMENTE usuarios que NUNCA ingresaron (lastaccess/login=0)
                                cuya cuenta fue creada ANTES de la fecha de corte (timecreated > 0 y < cutoff).
  --all-never-logged-in         Selecciona TODOS los usuarios que NUNCA ingresaron (lastaccess/login=0),
                                SIN filtro de fecha de corte ni fecha de creacion (no combinar con --years/
                                --months/--days/--cutoff-date). Protege igualmente Admins, Gestores y WS.

Protecciones y filtros:
  --exclude-system-roles=LISTA  Shortnames adicionales de roles de sistema a proteger (separados por coma).
                                El rol 'manager' (arquetipo 'manager' y shortname 'manager') en CONTEXT_SYSTEM
                                siempre esta protegido automaticamente.
  --exclude-category-managers   Protege tambien a usuarios con rol Gestor a nivel de categoria (CONTEXT_COURSECAT).
  --exclude-auth=LISTA          Excluye usuarios de determinados plugins auth (ej. --exclude-auth=ldap,oauth2).
  --exclude-suspended           No elimina usuarios actualmente suspendidos (suspended=1).
  --include-webservice-tokens   Permite evaluar usuarios con tokens vigentes en {external_tokens} o auth=webservice
                                (por defecto estan protegidos).
  --include-remote-mnet         Incluye usuarios remotos MNet (por defecto solo mnethostid local).
  --exclude=ID1,ID2,...         Lista de IDs de usuarios especificos a proteger.

Auditoria, control de lotes y rendimiento:
  --export-csv=RUTA             Exporta la lista de candidatos a un archivo CSV (fuera del webroot).
  --limit=INT                   Maximo de usuarios pendientes a procesar en esta corrida (ej. --limit=200).
  --start-after-id=INT          Procesa solo usuarios con ID estrictamente mayor al indicado.
  --resume-file=RUTA            Archivo JSONL con bloqueo exclusivo para reanudar lotes conservando el mismo cutoff.
  --retry-errors                Al usar --resume-file, reintenta usuarios que terminaron previamente en ERROR.
  --sleep-ms=INT                Pausa opcional en milisegundos entre cada usuario eliminado (ej. 50) para reducir carga BD.
  --plain-progress              Fuerza salida linea por linea con barra ASCII (desactiva barra dinamica en TTY).

Limpieza profunda (v4.7 — activa por defecto al eliminar usuarios):
  --skip-deep-clean             Desactiva la limpieza profunda de moodledata/sesiones/tokens post-eliminacion.
  --keep-course-submissions     Conserva entregas de tareas y adjuntos en cursos de los usuarios eliminados
                                (solo purga archivos residuales de contexto de usuario).
  --include-already-deleted-files
                                Incluye tambien en la purga de moodledata archivos residuales de usuarios
                                que ya estaban marcados como deleted=1 en corridas anteriores.
  --empty-trash                 Ejecuta la tarea oficial de limpieza de trashdir al finalizar (libera espacio
                                en disco tras el periodo de retencion configurado en Moodle).
  --tmux                        Relanza automaticamente el proceso dentro de una sesion persistente de tmux
                                (con remain-on-exit=on para conservar el resumen final al terminar).
  --tmux-session=NOMBRE         Nombre personalizado de la sesion tmux (solo letras, numeros, '-' y '_').
  --tmux-detach                 Junto con --tmux, lanza la sesion en segundo plano sin adjuntar la terminal.
  --allow-root                  Permite ejecutar como root (NO recomendado; puede corromper permisos en moodledata).
  -h, --help                    Muestra esta ayuda.

Codigos de salida:
  0   Exito (lote/ejecucion completada sin errores fatales).
  1   Finalizo con uno o mas usuarios en estado ERROR.
  2   Error de parametros, pre-flight o circuit-breaker por fallos consecutivos de BD.
  130 Interrupcion controlada por senal SIGINT/SIGTERM entre usuarios.
EOT;

[$options, $unrecognized] = cli_get_params(
    [
        'help' => false,
        'dry-run' => false,
        'execute' => false,
        'years' => null,
        'months' => null,
        'days' => null,
        'cutoff-date' => null,
        'include-never-logged-in' => false,
        'only-never-logged-in' => false,
        'all-never-logged-in' => false,
        'exclude-system-roles' => '',
        'exclude-category-managers' => false,
        'exclude-auth' => '',
        'exclude-suspended' => false,
        'include-webservice-tokens' => false,
        'include-remote-mnet' => false,
        'exclude' => '',
        'export-csv' => null,
        'limit' => 0,
        'start-after-id' => 0,
        'resume-file' => null,
        'retry-errors' => false,
        'sleep-ms' => 0,
        'plain-progress' => false,
        'skip-deep-clean' => false,
        'keep-course-submissions' => false,
        'include-already-deleted-files' => false,
        'empty-trash' => false,
        'tmux' => false,
        'tmux-session' => null,
        'tmux-detach' => false,
        'allow-root' => false,
    ],
    [
        'h' => 'help',
    ]
);

if (!empty($unrecognized)) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized), 2);
}

if ($options['help']) {
    cli_writeln($usage);
    exit(0);
}

// Guardia de seguridad: impedir ejecucion como root para no corromper permisos en moodledata.
if (function_exists('posix_geteuid') && posix_geteuid() === 0 && empty($options['allow-root'])) {
    cli_error(
        "Seguridad: No ejecute este script como usuario 'root', ya que puede crear archivos de cache/lock/trashdir " .
        "en moodledata inaccesibles para el servidor web.\n" .
        "Ejecutelo con el usuario del servidor web (ej.: sudo -u www-data php admin/cli/delete_inactive_users.php ...)\n" .
        "o pase --allow-root solo si entiende los riesgos.",
        2
    );
}

// Validar modo de ejecucion explicito y mutuamente excluyente.
$isdryrun = !empty($options['dry-run']);
$isexecute = !empty($options['execute']);
if ($isdryrun === $isexecute) {
    cli_error(
        "Debe especificar exactamente uno de estos modos: --dry-run (simulacion) o --execute (ejecucion real).\n" .
        "Use --help para ver todas las opciones.",
        2
    );
}

// Validar que las banderas con valor no hayan sido pasadas sin '=VALOR'.
foreach (['years', 'months', 'days', 'cutoff-date', 'exclude-system-roles', 'exclude-auth', 'exclude', 'export-csv', 'resume-file', 'tmux-session'] as $flag) {
    if ($options[$flag] === true) {
        cli_error("El parametro --{$flag} requiere un valor (ej. --{$flag}=VALOR).", 2);
    }
}

// Si se solicito --tmux (o --tmux-session/--tmux-detach), relanzar dentro de tmux antes de abrir locks/BD.
$wanttmux = !empty($options['tmux']) || $options['tmux-session'] !== null || !empty($options['tmux-detach']);
if ($wanttmux) {
    $defaultsession = 'moodle-delusers-' . date('Ymd-His');
    $sessionname = $options['tmux-session'] !== null ? trim((string)$options['tmux-session']) : $defaultsession;
    relaunch_in_tmux($sessionname, !empty($options['tmux-detach']), $argv);
}

// Validar enteros no negativos para limit, start-after-id y sleep-ms.
foreach (['limit', 'start-after-id', 'sleep-ms'] as $intflag) {
    if ($options[$intflag] === true || ($options[$intflag] !== 0 && !ctype_digit((string)$options[$intflag]))) {
        cli_error("El parametro --{$intflag} debe ser un entero no negativo.", 2);
    }
}
$limit = (int)$options['limit'];
$startafterid = (int)$options['start-after-id'];
$sleepms = (int)$options['sleep-ms'];

// Validar exclusion mutua entre --years, --months, --days y --cutoff-date.
$timeflagscount = 0;
if ($options['years'] !== null) {
    $timeflagscount++;
}
if ($options['months'] !== null) {
    $timeflagscount++;
}
if ($options['days'] !== null) {
    $timeflagscount++;
}
if ($options['cutoff-date'] !== null) {
    $timeflagscount++;
}
if ($timeflagscount > 1) {
    cli_error("Los parametros --years, --months, --days y --cutoff-date son mutuamente excluyentes. Use solo uno.", 2);
}

// Validar exclusion mutua entre modos de seleccion de usuarios que nunca ingresaron.
$includeneverflag = !empty($options['include-never-logged-in']);
$onlyneverflag = !empty($options['only-never-logged-in']);
$allneverflag = !empty($options['all-never-logged-in']);
$neverflagscount = ($includeneverflag ? 1 : 0) + ($onlyneverflag ? 1 : 0) + ($allneverflag ? 1 : 0);
if ($neverflagscount > 1) {
    cli_error(
        "Los parametros --include-never-logged-in, --only-never-logged-in y --all-never-logged-in son mutuamente excluyentes. Use solo uno.",
        2
    );
}
if ($allneverflag && $timeflagscount > 0) {
    cli_error(
        "El parametro --all-never-logged-in selecciona TODOS los usuarios que nunca ingresaron sin fecha de corte. " .
        "No lo combine con --years, --months, --days ni --cutoff-date (si desea filtrar por fecha de creacion, use --only-never-logged-in).",
        2
    );
}
if ($allneverflag) {
    $selectionmode = 'all_never';
} else if ($onlyneverflag) {
    $selectionmode = 'only_never_cutoff';
} else if ($includeneverflag) {
    $selectionmode = 'inactive_and_never';
} else {
    $selectionmode = 'inactive_only';
}

// Validar lista de IDs excluidos (--exclude).
$excludeuserids = [];
if (trim((string)$options['exclude']) !== '') {
    foreach (explode(',', (string)$options['exclude']) as $rawid) {
        $rawid = trim($rawid);
        if ($rawid === '' || !ctype_digit($rawid) || (int)$rawid <= 0) {
            cli_error("Valor invalido en --exclude: '{$rawid}'. Deben ser IDs enteros positivos separados por coma.", 2);
        }
        $excludeuserids[(int)$rawid] = true;
    }
}

// Validar lista de plugins auth excluidos (--exclude-auth).
$excludeauths = [];
if (trim((string)$options['exclude-auth']) !== '') {
    foreach (explode(',', (string)$options['exclude-auth']) as $rawauth) {
        $rawauth = trim($rawauth);
        if ($rawauth !== '') {
            $excludeauths[$rawauth] = $rawauth;
        }
    }
}

// -----------------------------------------------------------------------------
// 2. Prevencion de timeouts, memoria, usuario CLI, zona horaria y senales.
// -----------------------------------------------------------------------------
core_php_time_limit::raise(0);
raise_memory_limit(MEMORY_HUGE);

// Inicializar contexto de administrador/cron oficial de Moodle.
\core\cron::setup_user();

// Salida en consola sin buffering (incluso con tee/pipes).
while (ob_get_level() > 0) {
    ob_end_flush();
}
if (function_exists('ob_implicit_flush')) {
    ob_implicit_flush(true);
}

// Activar pie de pantalla fijo institucional.
unm_init_sticky_footer(true, true);
if (getenv('TMUX') !== false && getenv('TMUX') !== '') {
    register_shutdown_function(static function (): void {
        fwrite(STDOUT, PHP_EOL . "[PROCESO FINALIZADO] (tmux: Ctrl+B luego D para despegar, o Ctrl+B luego X y Y para cerrar)." . PHP_EOL);
        fflush(STDOUT);
    });
}

$sitetz = \core_date::get_server_timezone_object();
$nowts = time();

// Calcular timestamp de corte (por defecto: exactamente 2 anos atras; N/A para --all-never-logged-in).
$cutoff = ($selectionmode === 'all_never')
    ? 0
    : resolve_cutoff_timestamp($options['years'], $options['months'], $options['days'], $options['cutoff-date'], $sitetz, $nowts);
$excludecatmanagers = !empty($options['exclude-category-managers']);
$excludesuspended = !empty($options['exclude-suspended']);
$includewstokens = !empty($options['include-webservice-tokens']);
$includeremotemnet = !empty($options['include-remote-mnet']);

// Manejo controlado de senales POSIX (evaluado unicamente entre usuarios).
$stoprequested = false;
$receivedsignal = 0;
if (function_exists('pcntl_signal')) {
    $signalhandler = static function (int $signo) use (&$stoprequested, &$receivedsignal): void {
        $stoprequested = true;
        $receivedsignal = $signo;
    };
    pcntl_signal(SIGINT, $signalhandler);
    pcntl_signal(SIGTERM, $signalhandler);
}

// -----------------------------------------------------------------------------
// 3. Resolver roles protegidos (Gestor de sistema + extras) y --resume-file.
// -----------------------------------------------------------------------------
$protectedroleids = resolve_protected_manager_role_ids((string)$options['exclude-system-roles']);
if (empty($protectedroleids)) {
    cli_error(
        "Seguridad: No se encontro ningun rol de Gestor (archetype='manager' o shortname='manager') en {role}. " .
        "Se aborta para evitar eliminaciones accidentales.",
        2
    );
}

$resumefile = $options['resume-file'] !== null ? trim((string)$options['resume-file']) : null;
$lockfp = null;
$resumefp = null;
$previousstates = []; // [userid => status]
$resumehasmeta = false;

if ($resumefile !== null && $resumefile !== '') {
    $resumedir = dirname($resumefile);
    if (!is_dir($resumedir) || !is_writable($resumedir)) {
        cli_error("El directorio de --resume-file no existe o no tiene permisos de escritura: {$resumedir}", 2);
    }

    if ($isexecute) {
        $lockpath = $resumefile . '.lock';
        $lockfp = fopen($lockpath, 'c');
        if ($lockfp === false || !flock($lockfp, LOCK_EX | LOCK_NB)) {
            cli_error(
                "No se pudo adquirir bloqueo exclusivo en '{$lockpath}'. " .
                "Verifique que no haya otra instancia corriendo con el mismo --resume-file.",
                2
            );
        }
    }

    if (file_exists($resumefile)) {
        $lines = file($resumefile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            cli_error("No se pudo leer --resume-file: {$resumefile}", 2);
        }
        foreach ($lines as $lineno => $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry)) {
                cli_problem("Advertencia: Linea " . ($lineno + 1) . " corrupta en {$resumefile}, ignorada.");
                continue;
            }
            if (($entry['type'] ?? '') === 'meta') {
                if (isset($entry['selection_mode']) && (string)$entry['selection_mode'] !== $selectionmode) {
                    cli_error(
                        "Error de consistencia en --resume-file: el archivo fue creado con selection_mode='{$entry['selection_mode']}', " .
                        "pero esta corrida solicita '{$selectionmode}'. Use un archivo --resume-file distinto.",
                        2
                    );
                }
                if ($selectionmode !== 'all_never' && isset($entry['cutoff'])) {
                    // Conservar el mismo cutoff entre lotes reanudados para evitar deriva temporal.
                    $savedcutoff = (int)$entry['cutoff'];
                    if ($savedcutoff > 0) {
                        if ($timeflagscount > 0 && $savedcutoff !== $cutoff) {
                            cli_problem(
                                "Advertencia: --resume-file usa cutoff=" . format_iso($savedcutoff, $sitetz) .
                                ". Se reutilizara ese cutoff para mantener consistencia entre lotes."
                            );
                        }
                        $cutoff = $savedcutoff;
                    }
                }
                $resumehasmeta = true;
                continue;
            }
            if (isset($entry['userid'], $entry['status'])) {
                $previousstates[(int)$entry['userid']] = (string)$entry['status'];
            }
        }
    }

    if ($isexecute) {
        $resumefp = fopen($resumefile, 'ab');
        if ($resumefp === false) {
            cli_error("No se pudo abrir --resume-file para escritura: {$resumefile}", 2);
        }
        if (!$resumehasmeta) {
            $meta = [
                'type' => 'meta',
                'selection_mode' => $selectionmode,
                'cutoff' => $cutoff,
                'cutoff_iso' => $selectionmode === 'all_never' ? 'N/A' : format_iso($cutoff, $sitetz),
                'include_never_logged_in' => ($selectionmode === 'inactive_and_never'),
                'only_never_logged_in' => ($selectionmode === 'only_never_cutoff'),
                'all_never_logged_in' => ($selectionmode === 'all_never'),
                'exclude_category_managers' => $excludecatmanagers,
                'created_at' => gmdate('c'),
            ];
            fwrite($resumefp, json_encode($meta, JSON_UNESCAPED_UNICODE) . PHP_EOL);
            fflush($resumefp);
        }
    }
}

// Validar ruta de --export-csv (no debe estar dentro del webroot para no exponer PII).
$exportcsv = $options['export-csv'] !== null ? trim((string)$options['export-csv']) : null;
if ($exportcsv !== null && $exportcsv !== '') {
    validate_export_csv_path($exportcsv, $CFG->dirroot);
}

// -----------------------------------------------------------------------------
// 4. Consultar usuarios candidatos (SQL portable MySQL/PostgreSQL, sin recordset abierto).
// -----------------------------------------------------------------------------
$siteadminids = get_all_siteadmin_ids();
$siteguestid = (int)($CFG->siteguest ?? 1);
$currentcliuserid = (int)($USER->id ?? 0);
$localmnethostid = (int)($CFG->mnet_localhost_id ?? 1);

$hardexcludedids = array_values(array_unique(array_filter(array_merge(
    $siteadminids,
    [$siteguestid, $currentcliuserid],
    array_keys($excludeuserids)
), static fn(int $id): bool => $id > 0)));

[$basewhere, $baseparams] = build_candidate_sql_filter(
    $cutoff,
    $nowts,
    $selectionmode,
    $protectedroleids,
    $excludecatmanagers,
    $hardexcludedids,
    $excludeauths,
    $excludesuspended,
    $includewstokens,
    $includeremotemnet,
    $localmnethostid
);

// Cargar metadatos ligeros en memoria y cerrar la consulta antes de invocar delete_user().
$usersql = "SELECT u.id, u.username, u.email, u.firstname, u.lastname, u.auth,
                   u.confirmed, u.suspended, u.timecreated, u.firstaccess,
                   u.lastaccess, u.currentlogin, u.lastlogin
              FROM {user} u
             WHERE {$basewhere}
          ORDER BY u.id ASC";
$allcandidates = $DB->get_records_sql($usersql, $baseparams);

// Filtrar por --start-after-id, --resume-file (en memoria via hash map) y --limit.
$pendingusers = [];
$skippedcursor = 0;
$skippedresumed = 0;
$skippedpreviouserrors = 0;

foreach ($allcandidates as $u) {
    $uid = (int)$u->id;

    if ($startafterid > 0 && $uid <= $startafterid) {
        $skippedcursor++;
        continue;
    }

    if (isset($previousstates[$uid])) {
        $prevstatus = $previousstates[$uid];
        if ($prevstatus === 'ERROR' && !empty($options['retry-errors'])) {
            // Reintentar usuario fallido explicitamente solicitado.
        } else {
            if ($prevstatus === 'ERROR') {
                $skippedpreviouserrors++;
            } else {
                $skippedresumed++;
            }
            continue;
        }
    }

    $pendingusers[$uid] = $u;
    if ($limit > 0 && count($pendingusers) >= $limit) {
        break;
    }
}

// -----------------------------------------------------------------------------
// 5. Encabezado, diagnostico de seguridad y exportacion CSV opcional.
// -----------------------------------------------------------------------------
unm_verify_watermark_integrity();
$totalmatching = count($allcandidates);
$totaltoprocess = count($pendingusers);
$modebanner = $isdryrun ? 'SIMULACION (--dry-run)' : 'EJECUCION REAL (--execute)';

$selectionlabels = [
    'inactive_only' => 'Solo inactivos (ingresaron alguna vez antes del corte)',
    'inactive_and_never' => 'Inactivos + NUNCA ingresaron creados antes del corte (--include-never-logged-in)',
    'only_never_cutoff' => 'SOLO NUNCA ingresaron creados antes del corte (--only-never-logged-in)',
    'all_never' => 'TODOS los que NUNCA ingresaron, sin fecha de corte (--all-never-logged-in)',
];
cli_heading("Eliminacion de usuarios inactivos - Moodle 5.x [{$modebanner}]");
cli_writeln("Criterio de seleccion       : " . ($selectionlabels[$selectionmode] ?? $selectionmode));
if ($selectionmode === 'all_never') {
    cli_writeln("Fecha/hora de corte         : N/A (sin limite de fecha de creacion)");
} else {
    cli_writeln("Fecha/hora de corte         : " . format_iso($cutoff, $sitetz) . " (timestamp: {$cutoff})");
}
cli_writeln("Zona horaria del sitio      : " . $sitetz->getName());
cli_writeln("Limite de memoria PHP       : " . ini_get('memory_limit'));
cli_writeln("Roles de sistema protegidos : IDs [" . implode(', ', $protectedroleids) . "] (Gestor en CONTEXT_SYSTEM)");
cli_writeln("Proteger gestores categoria : " . ($excludecatmanagers ? 'Si (--exclude-category-managers)' : 'No (solo perfil de sistema)'));
cli_writeln("Site Admins protegidos      : " . count($siteadminids) . " cuentas (todos los plugins auth)");
cli_writeln("Proteger tokens WebService  : " . ($includewstokens ? 'Desactivado (--include-webservice-tokens)' : 'Si (por defecto)'));
cli_writeln("Candidatos totales          : {$totalmatching}");
cli_writeln("Candidatos a procesar       : {$totaltoprocess}" . ($limit > 0 ? " (limitado a --limit={$limit})" : ''));
$intmux = (getenv('TMUX') !== false && getenv('TMUX') !== '');
$inscreen = (getenv('STY') !== false && getenv('STY') !== '');
cli_writeln("Sesion persistente          : " . ($intmux ? 'tmux ACTIVO' : ($inscreen ? 'screen ACTIVO' : 'NO (terminal directa)')));
if ($isexecute && !$intmux && !$inscreen) {
    cli_problem(
        "Aviso: Ejecutando --execute fuera de tmux/screen. Para volumenes grandes (~16.000 usuarios) " .
        "se recomienda relanzar con --tmux para evitar interrupciones por corte de SSH."
    );
}
if ($skippedcursor > 0 || $skippedresumed > 0 || $skippedpreviouserrors > 0) {
    cli_writeln(
        "Omitidos en esta corrida    : cursor={$skippedcursor}, ya_procesados={$skippedresumed}, errores_previos={$skippedpreviouserrors}"
    );
}
if ($skippedpreviouserrors > 0) {
    cli_problem(
        "Nota: Hay {$skippedpreviouserrors} usuario(s) en estado ERROR en {$resumefile}. " .
        "Use --retry-errors si desea reintentarlos."
    );
}
cli_separator();

// En --dry-run, mostrar auditoria exhaustiva de impacto antes de tocar produccion.
if ($isdryrun) {
    print_dryrun_safety_audit(
        $pendingusers,
        $cutoff,
        $nowts,
        $protectedroleids,
        $excludecatmanagers,
        $hardexcludedids,
        $excludeauths,
        $excludesuspended,
        $includewstokens,
        $includeremotemnet,
        $localmnethostid,
        $selectionmode
    );
}

// Exportar CSV si se solicito --export-csv (funciona tanto en --dry-run como en --execute).
if ($exportcsv !== null && $exportcsv !== '') {
    export_candidates_csv($exportcsv, $pendingusers, $sitetz);
    cli_writeln("CSV de candidatos exportado en: {$exportcsv} (" . count($pendingusers) . " filas)");
    cli_separator();
}

$deepcleanenabled = empty($options['skip-deep-clean']);
$purgecoursesubmissions = empty($options['keep-course-submissions']);
$includealreadydeletedfiles = !empty($options['include-already-deleted-files']);
$emptytrash = !empty($options['empty-trash']);

if ($totaltoprocess === 0 && !($deepcleanenabled && $includealreadydeletedfiles)) {
    cli_writeln("No hay usuarios pendientes para eliminar con los criterios indicados.");
    cleanup_handles($resumefp, $lockfp);
    exit(0);
}

// -----------------------------------------------------------------------------
// 6. Bucle principal de eliminacion con barra de progreso, re-verificacion y control de RAM.
// -----------------------------------------------------------------------------
$globalstart = microtime(true);
$processed = 0;
$countdeleted = 0;
$countskipped = 0;
$counterror = 0;
$deleteduserids = [];
$candidateuserids = [];
$consecutivedmlerrors = 0;
$maxconsecutivedmlerrors = 3;
$circuitbreakertriggered = false;
$cleanupinterval = 25;

// Barra dinamica en una sola linea si STDOUT es TTY interactivo (y sin --plain-progress).
// Cuando se redirige a archivo o pipe (ej. | tee -a log.txt), emite lineas limpias con barra ASCII.
$useinlinebar = empty($options['plain-progress'])
    && function_exists('stream_isatty')
    && stream_isatty(STDOUT);

if ($useinlinebar && $totaltoprocess > 0) {
    render_progress_bar(0, $totaltoprocess, 0.0, 0, 'Iniciando...', '-', 0.0, null, 'INIT', 0, 0, 0, true);
}

foreach ($pendingusers as $candidate) {
    // Renovar tiempo limite por cada usuario.
    core_php_time_limit::raise(0);

    $processed++;
    $userstart = microtime(true);
    $percent = ($processed / $totaltoprocess) * 100;
    $uid = (int)$candidate->id;
    $username = (string)$candidate->username;
    $lastactivityts = max((int)$candidate->lastaccess, (int)$candidate->currentlogin, (int)$candidate->lastlogin);
    $lastactivitystr = $lastactivityts > 0
        ? (new DateTimeImmutable('@' . $lastactivityts))->setTimezone($sitetz)->format('Y-m-d')
        : 'NUNCA';

    if ($isdryrun) {
        $elapsed = microtime(true) - $userstart;
        $countdeleted++;
        $candidateuserids[] = $uid;
        render_progress_bar(
            $processed,
            $totaltoprocess,
            $percent,
            $uid,
            $username,
            $lastactivitystr,
            $elapsed,
            0.0,
            'DRY-RUN',
            $countdeleted,
            $countskipped,
            $counterror,
            $useinlinebar
        );
        continue;
    }

    $userstatus = 'OK';
    $reason = '';

    try {
        // Re-verificacion fresca en BD inmediatamente antes de delete_user() (defensa en profundidad).
        [$freshuser, $skipreason] = reverify_user_for_deletion(
            $uid,
            $cutoff,
            $nowts,
            $selectionmode,
            $protectedroleids,
            $excludecatmanagers,
            $excludeauths,
            $excludesuspended,
            $includewstokens,
            $includeremotemnet,
            $localmnethostid,
            $currentcliuserid
        );

        if ($skipreason !== null || $freshuser === null) {
            $userstatus = 'SKIP';
            $reason = $skipreason ?? 'No cumple condiciones en re-verificacion';
            $countskipped++;
            $consecutivedmlerrors = 0;
            clear_progress_bar($useinlinebar);
            cli_problem("  [SKIP][User ID {$uid} - {$username}] {$reason}");
        } else {
            // Eliminar usuario con la API oficial de Moodle 5.x (recibe registro completo fresco).
            // Usa \core\user::delete_user() en Moodle 5.3+ (MDL-82650) y delete_user() en 5.0-5.2.
            if (method_exists(\core\user::class, 'delete_user')) {
                $ok = \core\user::delete_user($freshuser);
            } else {
                $ok = delete_user($freshuser);
            }
            $consecutivedmlerrors = 0;

            if ($ok) {
                $userstatus = 'OK';
                $countdeleted++;
                $deleteduserids[] = $uid;
            } else {
                $userstatus = 'ERROR';
                $reason = 'delete_user() devolvio false';
                $counterror++;
                clear_progress_bar($useinlinebar);
                cli_problem("  [ERROR][User ID {$uid} - {$username}] delete_user() devolvio false.");
            }
        }
    } catch (\dml_exception $e) {
        $userstatus = 'ERROR';
        $reason = get_class($e) . ': ' . $e->getMessage();
        $counterror++;
        $consecutivedmlerrors++;
        clear_progress_bar($useinlinebar);
        cli_problem("  [ERROR BD][User ID {$uid} - {$username}] " . $e->getMessage());
        if (!empty($e->debuginfo)) {
            cli_problem("    Debug BD: " . $e->debuginfo);
        }
    } catch (\Throwable $e) {
        $userstatus = 'ERROR';
        $reason = get_class($e) . ': ' . $e->getMessage();
        $counterror++;
        $consecutivedmlerrors = 0;
        clear_progress_bar($useinlinebar);
        cli_problem("  [ERROR][User ID {$uid} - {$username}] " . $e->getMessage());
    }

    // Persistir estado inmediato en --resume-file (JSONL + fflush).
    if ($resumefp !== null) {
        $record = [
            'userid' => $uid,
            'username' => $username,
            'status' => $userstatus,
            'lastactivity' => $lastactivitystr,
            'duration_s' => round(microtime(true) - $userstart, 3),
            'timestamp' => gmdate('c'),
        ];
        if ($reason !== '') {
            $record['reason'] = $reason;
        }
        fwrite($resumefp, json_encode($record, JSON_UNESCAPED_UNICODE) . PHP_EOL);
        fflush($resumefp);
    }

    // Liberacion periodica de memoria y descarga de buffers de logstore.
    if ($processed % $cleanupinterval === 0) {
        release_periodic_memory();
    }

    $userduration = microtime(true) - $userstart;
    $totalelapsed = microtime(true) - $globalstart;
    $eta = ($totalelapsed / $processed) * ($totaltoprocess - $processed);
    render_progress_bar(
        $processed,
        $totaltoprocess,
        $percent,
        $uid,
        $username,
        $lastactivitystr,
        $userduration,
        $eta,
        $userstatus,
        $countdeleted,
        $countskipped,
        $counterror,
        $useinlinebar
    );

    // Pausa opcional para aliviar carga en BD / replicacion.
    if ($sleepms > 0) {
        usleep($sleepms * 1000);
    }

    // Circuit-breaker ante fallos consecutivos de BD.
    if ($consecutivedmlerrors >= $maxconsecutivedmlerrors) {
        $circuitbreakertriggered = true;
        clear_progress_bar($useinlinebar);
        cli_problem(
            "CIRCUIT-BREAKER: Se detectaron {$consecutivedmlerrors} errores consecutivos de BD (dml_exception). " .
            "Se aborta la ejecucion para proteger la integridad de la plataforma."
        );
        break;
    }

    // Despachar senales POSIX exclusivamente entre usuarios.
    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }
    if ($stoprequested) {
        clear_progress_bar($useinlinebar);
        cli_problem(
            "Senal POSIX ({$receivedsignal}) recibida. Detencion controlada completada tras procesar User ID {$uid}."
        );
        break;
    }
}

// Preservar la linea final de la barra antes de imprimir el resumen.
finish_progress_bar($useinlinebar);

// Liberacion final de buffers de log antes del resumen.
if ($isexecute) {
    release_periodic_memory();
}

// -----------------------------------------------------------------------------
// 6b. Limpieza profunda v4.7 (moodledata vía File API + sesiones/tokens + trashdir).
// -----------------------------------------------------------------------------
$deepcleanstats = null;
if ($deepcleanenabled && !$circuitbreakertriggered && !$stoprequested) {
    $targetuids = $isdryrun ? $candidateuserids : $deleteduserids;
    if (!empty($targetuids) || $includealreadydeletedfiles) {
        cli_separator();
        cli_heading($isdryrun
            ? "Auditoria de limpieza profunda v4.7 [DRY-RUN]"
            : "Ejecutando limpieza profunda v4.7 [EJECUCION REAL]");
        $deepcleanstats = run_user_deep_cleanup(
            $targetuids,
            $isdryrun,
            $purgecoursesubmissions,
            $includealreadydeletedfiles,
            $emptytrash
        );
    }
}

// -----------------------------------------------------------------------------
// 7. Resumen final y codigo de salida.
// -----------------------------------------------------------------------------
$totaltime = microtime(true) - $globalstart;
$peakrammb = round(memory_get_peak_usage(true) / 1048576, 1);

cli_separator();
cli_heading("Resumen final [{$modebanner}] [v4.7]");
cli_writeln("Usuarios evaluados    : {$processed} / {$totaltoprocess}");
cli_writeln("  - " . ($isdryrun ? 'Candidatos (DRY-RUN)' : 'Eliminados (OK)     ') . " : {$countdeleted}");
cli_writeln("  - Omitidos (SKIP)     : {$countskipped}");
cli_writeln("  - Errores (ERROR)     : {$counterror}");
if (is_array($deepcleanstats)) {
    cli_writeln("Limpieza profunda     : " . ($isdryrun ? 'AUDITORIA (sin borrado)' : 'COMPLETADA'));
    cli_writeln("  - Archivos usuario  : {$deepcleanstats['user_files_count']} (" . format_bytes_human($deepcleanstats['user_files_bytes']) . ")");
    cli_writeln("  - TPs/adjuntos curso: {$deepcleanstats['course_files_count']} (" . format_bytes_human($deepcleanstats['course_files_bytes']) . ")");
    cli_writeln("  - Sesiones/tokens   : {$deepcleanstats['sessions_cleaned']} sesiones / {$deepcleanstats['tokens_cleaned']} tokens");
    if ($deepcleanstats['file_errors'] > 0) {
        cli_writeln("  - Errores de archivo: {$deepcleanstats['file_errors']}");
    }
    if ($deepcleanstats['trashdir_bytes'] >= 0) {
        cli_writeln("  - Estado trashdir   : " . format_bytes_human($deepcleanstats['trashdir_bytes']));
    }
}
cli_writeln("Tiempo total          : " . format_duration($totaltime));
cli_writeln("Pico de memoria RAM   : {$peakrammb} MB");

if ($isexecute) {
    try {
        $adhoctasks = $DB->count_records('task_adhoc');
        cli_writeln("Tareas ad-hoc en cola : {$adhoctasks}");
    } catch (\Throwable $e) {
        cli_problem("No se pudo consultar task_adhoc: " . $e->getMessage());
    }
}

cleanup_handles($resumefp, $lockfp);

if ($circuitbreakertriggered) {
    exit(2);
}
if ($stoprequested) {
    exit(130);
}
if ($counterror > 0) {
    exit(1);
}

cli_writeln("Proceso finalizado correctamente.");
exit(0);

// =============================================================================
// Funciones auxiliares.
// =============================================================================

/**
 * Resuelve el timestamp de corte segun --years, --months, --days, --cutoff-date o default (-2 years).
 *
 * @param mixed $yearsopt
 * @param mixed $monthsopt
 * @param mixed $daysopt
 * @param mixed $cutoffdateopt
 * @param DateTimeZone $tz
 * @param int $nowts
 * @return int
 */
function resolve_cutoff_timestamp($yearsopt, $monthsopt, $daysopt, $cutoffdateopt, DateTimeZone $tz, int $nowts): int {
    $nowdt = (new DateTimeImmutable('@' . $nowts))->setTimezone($tz);

    if ($cutoffdateopt !== null) {
        $raw = trim((string)$cutoffdateopt);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
        $errors = DateTimeImmutable::getLastErrors();
        if ($dt === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            cli_error("Formato invalido en --cutoff-date: '{$raw}'. Use YYYY-MM-DD.", 2);
        }
        $ts = $dt->getTimestamp();
        if ($ts >= $nowts) {
            cli_error("La fecha --cutoff-date ('{$raw}') debe ser estrictamente anterior a hoy.", 2);
        }
        return $ts;
    }

    if ($daysopt !== null) {
        $raw = trim((string)$daysopt);
        if (!ctype_digit($raw) || (int)$raw <= 0) {
            cli_error("El parametro --days debe ser un entero positivo (> 0).", 2);
        }
        return $nowts - ((int)$raw * DAYSECS);
    }

    if ($monthsopt !== null) {
        $raw = trim((string)$monthsopt);
        if (!ctype_digit($raw) || (int)$raw <= 0) {
            cli_error("El parametro --months debe ser un entero positivo (> 0).", 2);
        }
        return $nowdt->modify('-' . (int)$raw . ' months')->getTimestamp();
    }

    $years = 2;
    if ($yearsopt !== null) {
        $raw = trim((string)$yearsopt);
        if (!ctype_digit($raw) || (int)$raw <= 0) {
            cli_error("El parametro --years debe ser un entero positivo (> 0).", 2);
        }
        $years = (int)$raw;
    }

    return $nowdt->modify("-{$years} years")->getTimestamp();
}

/**
 * Obtiene todos los IDs de roles de Gestor (arquetipo 'manager' + shortname 'manager'
 * + shortnames extra solicitados por --exclude-system-roles).
 *
 * @param string $extrashortnames
 * @return int[]
 */
function resolve_protected_manager_role_ids(string $extrashortnames): array {
    global $DB;

    $roleids = [];

    // 1. Todos los roles con arquetipo 'manager' (cubre Gestor estandar y roles custom derivados).
    $archetyperoles = get_archetype_roles('manager');
    if (is_array($archetyperoles)) {
        foreach (array_keys($archetyperoles) as $rid) {
            $roleids[(int)$rid] = (int)$rid;
        }
    }

    // 2. Asegurar shortname 'manager' aunque se le haya cambiado el arquetipo.
    $managerrec = $DB->get_record('role', ['shortname' => 'manager'], 'id');
    if ($managerrec) {
        $roleids[(int)$managerrec->id] = (int)$managerrec->id;
    }

    // 3. Roles de sistema adicionales solicitados por el administrador.
    if (trim($extrashortnames) !== '') {
        $requested = [];
        foreach (explode(',', $extrashortnames) as $sn) {
            $sn = trim($sn);
            if ($sn !== '') {
                $requested[] = $sn;
            }
        }
        if (!empty($requested)) {
            $records = $DB->get_records_list('role', 'shortname', $requested, '', 'id, shortname');
            $found = [];
            foreach ($records as $r) {
                $found[$r->shortname] = true;
                $roleids[(int)$r->id] = (int)$r->id;
            }
            $missing = array_diff($requested, array_keys($found));
            if (!empty($missing)) {
                cli_error(
                    "Los siguientes roles en --exclude-system-roles no existen en {role}: " . implode(', ', $missing),
                    2
                );
            }
        }
    }

    return array_values($roleids);
}

/**
 * Obtiene TODOS los IDs de administradores del sitio ($CFG->siteadmins), sin importar plugin auth.
 *
 * @return int[]
 */
function get_all_siteadmin_ids(): array {
    global $CFG;

    $ids = [];
    if (!empty($CFG->siteadmins)) {
        foreach (explode(',', (string)$CFG->siteadmins) as $rawid) {
            $id = (int)trim($rawid);
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
    }
    return array_values($ids);
}

/**
 * Construye la clausula WHERE portable (MySQL/MariaDB/PostgreSQL) y sus parametros nombrados.
 *
 * @param int $cutoff
 * @param int $nowts
 * @param string $selectionmode
 * @param int[] $protectedroleids
 * @param bool $excludecatmanagers
 * @param int[] $hardexcludedids
 * @param string[] $excludeauths
 * @param bool $excludesuspended
 * @param bool $includewstokens
 * @param bool $includeremotemnet
 * @param int $localmnethostid
 * @return array{0: string, 1: array}
 */
function build_candidate_sql_filter(
    int $cutoff,
    int $nowts,
    string $selectionmode,
    array $protectedroleids,
    bool $excludecatmanagers,
    array $hardexcludedids,
    array $excludeauths,
    bool $excludesuspended,
    bool $includewstokens,
    bool $includeremotemnet,
    int $localmnethostid
): array {
    global $DB;

    $clauses = [
        'u.deleted = 0',
        'u.username <> :guestusername',
    ];
    $params = [
        'guestusername' => 'guest',
    ];

    if (!$includeremotemnet) {
        $clauses[] = 'u.mnethostid = :mnethostid';
        $params['mnethostid'] = $localmnethostid;
    }

    if ($excludesuspended) {
        $clauses[] = 'u.suspended = 0';
    }

    // Excluir Site Admins, invitado, usuario CLI y lista --exclude.
    if (!empty($hardexcludedids)) {
        [$notinsql, $notinparams] = $DB->get_in_or_equal($hardexcludedids, SQL_PARAMS_NAMED, 'exuid', false);
        $clauses[] = "u.id {$notinsql}";
        $params = array_merge($params, $notinparams);
    }

    // Excluir plugins auth especificos (y 'webservice' por defecto salvo --include-webservice-tokens).
    $effectiveexcludeauths = $excludeauths;
    if (!$includewstokens) {
        $effectiveexcludeauths['webservice'] = 'webservice';
    }
    if (!empty($effectiveexcludeauths)) {
        [$authsql, $authparams] = $DB->get_in_or_equal(array_values($effectiveexcludeauths), SQL_PARAMS_NAMED, 'exauth', false);
        $clauses[] = "u.auth {$authsql}";
        $params = array_merge($params, $authparams);
    }

    // Excluir usuarios con rol de Gestor en CONTEXT_SYSTEM (y opcionalmente en CONTEXT_COURSECAT).
    [$rolesql, $roleparams] = $DB->get_in_or_equal($protectedroleids, SQL_PARAMS_NAMED, 'mgrrole');
    $ctxlevels = [CONTEXT_SYSTEM];
    if ($excludecatmanagers) {
        $ctxlevels[] = CONTEXT_COURSECAT;
    }
    [$ctxsql, $ctxparams] = $DB->get_in_or_equal($ctxlevels, SQL_PARAMS_NAMED, 'mgrctx');

    $clauses[] = "NOT EXISTS (
        SELECT 1
          FROM {role_assignments} ra
          JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel {$ctxsql}
         WHERE ra.userid = u.id
           AND ra.roleid {$rolesql}
    )";
    $params = array_merge($params, $roleparams, $ctxparams);

    // Excluir cuentas tecnicas con tokens de Web Service vigentes (salvo --include-webservice-tokens).
    if (!$includewstokens) {
        $clauses[] = "NOT EXISTS (
            SELECT 1
              FROM {external_tokens} et
             WHERE et.userid = u.id
               AND (et.validuntil = 0 OR et.validuntil > :wsnow)
        )";
        $params['wsnow'] = $nowts;
    }

    // Criterio temporal / de seleccion de actividad.
    if ($selectionmode === 'all_never') {
        // Todos los usuarios que NUNCA ingresaron, sin filtro de fecha de creacion.
        $clauses[] = '(u.lastaccess = 0 AND u.currentlogin = 0 AND u.lastlogin = 0)';
    } else if ($selectionmode === 'only_never_cutoff') {
        // SOLO usuarios que NUNCA ingresaron y fueron creados estrictamente antes del cutoff.
        $clauses[] = '(u.lastaccess = 0 AND u.currentlogin = 0 AND u.lastlogin = 0 AND u.timecreated > 0 AND u.timecreated < :cutoff5)';
        $params['cutoff5'] = $cutoff;
    } else {
        // Caso A: Usuarios que ingresaron alguna vez, pero todos sus registros de acceso/login son < cutoff
        //         y su cuenta no fue creada despues del cutoff.
        $params['cutoff1'] = $cutoff;
        $params['cutoff2'] = $cutoff;
        $params['cutoff3'] = $cutoff;
        $params['cutoff4'] = $cutoff;
        $loggedincase = "(u.lastaccess > 0 AND u.lastaccess < :cutoff1 AND u.currentlogin < :cutoff2 AND u.lastlogin < :cutoff3 AND (u.timecreated = 0 OR u.timecreated < :cutoff4))";

        if ($selectionmode === 'inactive_and_never') {
            // Caso B: Usuarios que NUNCA ingresaron y fueron creados estrictamente antes del cutoff (timecreated > 0).
            $nevercase = "(u.lastaccess = 0 AND u.currentlogin = 0 AND u.lastlogin = 0 AND u.timecreated > 0 AND u.timecreated < :cutoff5)";
            $params['cutoff5'] = $cutoff;
            $clauses[] = "({$loggedincase} OR {$nevercase})";
        } else {
            $clauses[] = $loggedincase;
        }
    }

    return [implode(' AND ', $clauses), $params];
}

/**
 * Re-verifica en tiempo real el registro fresco del usuario antes de llamar a delete_user().
 * Protege contra promociones recientes a Admin/Gestor, inicios de sesion concurrentes
 * o cambios de estado ocurridos durante una corrida larga.
 *
 * @param int $userid
 * @param int $cutoff
 * @param int $nowts
 * @param string $selectionmode
 * @param int[] $protectedroleids
 * @param bool $excludecatmanagers
 * @param string[] $excludeauths
 * @param bool $excludesuspended
 * @param bool $includewstokens
 * @param bool $includeremotemnet
 * @param int $localmnethostid
 * @param int $currentcliuserid
 * @return array{0: stdClass|null, 1: string|null} [freshuser, skipreason]
 */
function reverify_user_for_deletion(
    int $userid,
    int $cutoff,
    int $nowts,
    string $selectionmode,
    array $protectedroleids,
    bool $excludecatmanagers,
    array $excludeauths,
    bool $excludesuspended,
    bool $includewstokens,
    bool $includeremotemnet,
    int $localmnethostid,
    int $currentcliuserid
): array {
    global $DB;

    $fresh = $DB->get_record('user', ['id' => $userid], '*', IGNORE_MISSING);
    if (!$fresh) {
        return [null, 'Usuario ya no existe en {user}'];
    }
    if ((int)$fresh->deleted !== 0) {
        return [null, 'Usuario ya se encontraba eliminado (deleted=1)'];
    }
    if ($fresh->username === 'guest' || isguestuser($fresh)) {
        return [null, 'Cuenta protegida: usuario invitado'];
    }
    if (is_siteadmin($userid) || ($currentcliuserid > 0 && $userid === $currentcliuserid)) {
        return [null, 'Cuenta protegida: Administrador del sitio / usuario CLI'];
    }
    if (!$includeremotemnet && (int)$fresh->mnethostid !== $localmnethostid) {
        return [null, 'Cuenta remota MNet excluida'];
    }
    if ($excludesuspended && (int)$fresh->suspended !== 0) {
        return [null, 'Usuario suspendido excluido por --exclude-suspended'];
    }
    if (isset($excludeauths[$fresh->auth]) || (!$includewstokens && $fresh->auth === 'webservice')) {
        return [null, "Plugin auth '{$fresh->auth}' excluido"];
    }

    // Re-verificar rol de Gestor en CONTEXT_SYSTEM (y CONTEXT_COURSECAT si aplica).
    [$rolesql, $roleparams] = $DB->get_in_or_equal($protectedroleids, SQL_PARAMS_NAMED, 'chkrole');
    $ctxlevels = [CONTEXT_SYSTEM];
    if ($excludecatmanagers) {
        $ctxlevels[] = CONTEXT_COURSECAT;
    }
    [$ctxsql, $ctxparams] = $DB->get_in_or_equal($ctxlevels, SQL_PARAMS_NAMED, 'chkctx');
    $hasmanager = $DB->record_exists_sql(
        "SELECT 1
           FROM {role_assignments} ra
           JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel {$ctxsql}
          WHERE ra.userid = :uid
            AND ra.roleid {$rolesql}",
        array_merge(['uid' => $userid], $roleparams, $ctxparams)
    );
    if ($hasmanager) {
        return [null, 'Cuenta protegida: posee rol de Gestor (re-verificacion en vivo)'];
    }

    // Re-verificar tokens activos de Web Service.
    if (!$includewstokens) {
        $hastoken = $DB->record_exists_select(
            'external_tokens',
            'userid = :uid AND (validuntil = 0 OR validuntil > :nowts)',
            ['uid' => $userid, 'nowts' => $nowts]
        );
        if ($hastoken) {
            return [null, 'Cuenta protegida: posee token activo en {external_tokens}'];
        }
    }

    // Re-verificar timestamps de actividad (por si el usuario ingreso durante la corrida).
    $la = (int)$fresh->lastaccess;
    $cl = (int)$fresh->currentlogin;
    $ll = (int)$fresh->lastlogin;
    $tc = (int)$fresh->timecreated;

    $isnever = ($la === 0 && $cl === 0 && $ll === 0);
    $isoldnever = ($isnever && $tc > 0 && $tc < $cutoff);
    $isoldactive = ($la > 0 && $la < $cutoff && $cl < $cutoff && $ll < $cutoff && ($tc === 0 || $tc < $cutoff));

    if ($selectionmode === 'all_never') {
        $matches = $isnever;
    } else if ($selectionmode === 'only_never_cutoff') {
        $matches = $isoldnever;
    } else if ($selectionmode === 'inactive_and_never') {
        $matches = ($isoldactive || $isoldnever);
    } else {
        $matches = $isoldactive;
    }

    if (!$matches) {
        return [null, 'Usuario registro actividad reciente o ya no cumple criterio de seleccion'];
    }

    return [$fresh, null];
}

/**
 * Muestra en --dry-run un diagnostico detallado del impacto: desglose por auth,
 * cuentas que nunca ingresaron, gestores de categoria, matriculas y calificaciones.
 *
 * @param stdClass[] $pendingusers
 * @param int $cutoff
 * @param int $nowts
 * @param int[] $protectedroleids
 * @param bool $excludecatmanagers
 * @param int[] $hardexcludedids
 * @param string[] $excludeauths
 * @param bool $excludesuspended
 * @param bool $includewstokens
 * @param bool $includeremotemnet
 * @param int $localmnethostid
 * @param string $selectionmode
 * @return void
 */
function print_dryrun_safety_audit(
    array $pendingusers,
    int $cutoff,
    int $nowts,
    array $protectedroleids,
    bool $excludecatmanagers,
    array $hardexcludedids,
    array $excludeauths,
    bool $excludesuspended,
    bool $includewstokens,
    bool $includeremotemnet,
    int $localmnethostid,
    string $selectionmode
): void {
    global $DB;

    cli_writeln("Auditoria previa de seguridad e impacto (--dry-run):");

    // 1. Desglose por plugin de autenticacion.
    $authcounts = [];
    $externalauths = ['ldap', 'db', 'oauth2', 'saml2', 'cas', 'shibboleth'];
    $externalfound = [];
    $neverinbatch = 0;
    $unconfirmedinbatch = 0;

    foreach ($pendingusers as $u) {
        $auth = (string)$u->auth;
        $authcounts[$auth] = ($authcounts[$auth] ?? 0) + 1;
        if (in_array($auth, $externalauths, true)) {
            $externalfound[$auth] = $authcounts[$auth];
        }
        if ((int)$u->lastaccess === 0 && (int)$u->currentlogin === 0 && (int)$u->lastlogin === 0) {
            $neverinbatch++;
        }
        if ((int)$u->confirmed === 0) {
            $unconfirmedinbatch++;
        }
    }

    if (!empty($authcounts)) {
        arsort($authcounts);
        $parts = [];
        foreach ($authcounts as $a => $c) {
            $parts[] = "{$a}={$c}";
        }
        cli_writeln("  - Distribucion por auth   : " . implode(', ', $parts));
    }
    if (!empty($externalfound)) {
        cli_problem(
            "  [AVISO] Hay usuarios con auth externo (" . implode(', ', array_keys($externalfound)) . "). " .
            "Si existe sincronizacion externa activa (ej. LDAP/DB), pueden recrearse al volver a sincronizar. " .
            "Use --exclude-auth=... si desea excluirlos."
        );
    }

    // 2. Informar cuentas que nunca ingresaron segun el modo de seleccion.
    if ($selectionmode === 'inactive_only') {
        [$neverwhere, $neverparams] = build_candidate_sql_filter(
            $cutoff,
            $nowts,
            'only_never_cutoff',
            $protectedroleids,
            $excludecatmanagers,
            $hardexcludedids,
            $excludeauths,
            $excludesuspended,
            $includewstokens,
            $includeremotemnet,
            $localmnethostid
        );
        $neverconfirmed = $DB->count_records_sql(
            "SELECT COUNT(1) FROM {user} u WHERE {$neverwhere} AND u.confirmed = 1",
            $neverparams
        );
        $neverunconfirmed = $DB->count_records_sql(
            "SELECT COUNT(1) FROM {user} u WHERE {$neverwhere} AND u.confirmed = 0",
            $neverparams
        );
        cli_writeln(
            "  - Nunca ingresaron (>corte, NO incluidos): confirmados={$neverconfirmed}, sin_confirmar={$neverunconfirmed} " .
            "(use --include-never-logged-in, --only-never-logged-in o --all-never-logged-in)"
        );
    } else {
        cli_writeln("  - Nunca ingresaron incluidos en lote     : {$neverinbatch} (sin confirmar: {$unconfirmedinbatch})");
        if ($selectionmode === 'all_never') {
            $recent30d = 0;
            $cutoff30d = $nowts - (30 * 86400);
            foreach ($pendingusers as $u) {
                if ((int)$u->timecreated >= $cutoff30d) {
                    $recent30d++;
                }
            }
            if ($recent30d > 0) {
                cli_problem(
                    "  [AVISO] {$recent30d} cuenta(s) en este lote fueron creadas en los ultimos 30 dias y aun no ingresaron. " .
                    "Si desea proteger cuentas recientes, use --only-never-logged-in junto con --days/--months/--years/--cutoff-date."
                );
            }
        }
    }

    // 3. Cuantificar impacto academico (matriculas, calificaciones y gestores de categoria) en bloques de 500 IDs.
    $userids = array_keys($pendingusers);
    if (!empty($userids)) {
        $totalenrolments = 0;
        $totalgrades = 0;
        $catmanagers = 0;

        [$rolesql, $roleparams] = $DB->get_in_or_equal($protectedroleids, SQL_PARAMS_NAMED, 'cmr');

        foreach (array_chunk($userids, 500) as $chunk) {
            [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'uid');
            $totalenrolments += (int)$DB->count_records_sql(
                "SELECT COUNT(1) FROM {user_enrolments} WHERE userid {$insql}",
                $inparams
            );
            $totalgrades += (int)$DB->count_records_sql(
                "SELECT COUNT(1) FROM {grade_grades} WHERE userid {$insql}",
                $inparams
            );
            if (!$excludecatmanagers) {
                $catmanagers += (int)$DB->count_records_sql(
                    "SELECT COUNT(DISTINCT ra.userid)
                       FROM {role_assignments} ra
                       JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :catlvl
                      WHERE ra.userid {$insql}
                        AND ra.roleid {$rolesql}",
                    array_merge(['catlvl' => CONTEXT_COURSECAT], $inparams, $roleparams)
                );
            }
        }

        cli_writeln("  - Matriculas afectadas ({user_enrolments}): {$totalenrolments}");
        cli_writeln("  - Calificaciones afectadas ({grade_grades}): {$totalgrades} (el historial permanece en grade_grades_history)");
        if (!$excludecatmanagers && $catmanagers > 0) {
            cli_problem(
                "  [AVISO] {$catmanagers} candidato(s) tienen rol Gestor a nivel de CATEGORIA (no de sistema). " .
                "Si desea protegerlos tambien, ejecute con --exclude-category-managers."
            );
        }
    }

    cli_separator();
}

/**
 * Valida que la ruta de exportacion CSV sea escribible y NO este dentro del webroot ($CFG->dirroot).
 *
 * @param string $csvpath
 * @param string $dirroot
 * @return void
 */
function validate_export_csv_path(string $csvpath, string $dirroot): void {
    $dir = dirname($csvpath);
    if (!is_dir($dir) || !is_writable($dir)) {
        cli_error("El directorio para --export-csv no existe o no tiene permisos de escritura: {$dir}", 2);
    }

    $realdir = realpath($dir);
    $realwebroot = realpath($dirroot);
    if ($realdir !== false && $realwebroot !== false) {
        $normdir = rtrim(str_replace('\\', '/', $realdir), '/') . '/';
        $normweb = rtrim(str_replace('\\', '/', $realwebroot), '/') . '/';
        if (str_starts_with($normdir, $normweb)) {
            cli_error(
                "Seguridad (PII): No guarde --export-csv dentro del directorio web de Moodle ({$realwebroot}). " .
                "Use una ruta privada como /var/tmp/usuarios_inactivos.csv.",
                2
            );
        }
    }
}

/**
 * Exporta candidatos a CSV UTF-8 con proteccion contra CSV Formula Injection.
 *
 * @param string $csvpath
 * @param stdClass[] $users
 * @param DateTimeZone $tz
 * @return void
 */
function export_candidates_csv(string $csvpath, array $users, DateTimeZone $tz): void {
    $fp = fopen($csvpath, 'wb');
    if ($fp === false) {
        cli_error("No se pudo abrir --export-csv para escritura: {$csvpath}", 2);
    }

    // BOM UTF-8 para compatibilidad inmediata con Excel.
    fwrite($fp, "\xEF\xBB\xBF");

    fputcsv($fp, [
        'id',
        'username',
        'email',
        'firstname',
        'lastname',
        'auth',
        'confirmed',
        'suspended',
        'category',
        'timecreated',
        'lastaccess',
        'currentlogin',
        'lastlogin',
    ], ',', '"', '');

    foreach ($users as $u) {
        $isnever = ((int)$u->lastaccess === 0 && (int)$u->currentlogin === 0 && (int)$u->lastlogin === 0);
        fputcsv($fp, [
            (int)$u->id,
            sanitize_csv_cell((string)$u->username),
            sanitize_csv_cell((string)$u->email),
            sanitize_csv_cell((string)$u->firstname),
            sanitize_csv_cell((string)$u->lastname),
            sanitize_csv_cell((string)$u->auth),
            (int)$u->confirmed,
            (int)$u->suspended,
            $isnever ? 'never_logged_in' : 'inactive',
            format_iso((int)$u->timecreated, $tz),
            format_iso((int)$u->lastaccess, $tz),
            format_iso((int)$u->currentlogin, $tz),
            format_iso((int)$u->lastlogin, $tz),
        ], ',', '"', '');
    }

    fflush($fp);
    fclose($fp);
}

/**
 * Mitiga CSV Formula Injection prefijando celdas que inicien con caracteres de formula.
 *
 * @param string $value
 * @return string
 */
function sanitize_csv_cell(string $value): string {
    if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
}

/**
 * Libera caches estaticas de proceso y descarga buffers de logstore_standard a BD.
 *
 * @return void
 */
function release_periodic_memory(): void {
    accesslib_clear_all_caches(true);
    if (function_exists('get_log_manager')) {
        get_log_manager()->dispose();
    }
    gc_collect_cycles();
}

/**
 * Formatea un timestamp Unix a ISO-8601 en la zona horaria del sitio (o cadena vacia si 0).
 *
 * @param int $ts
 * @param DateTimeZone $tz
 * @return string
 */
function format_iso(int $ts, DateTimeZone $tz): string {
    if ($ts <= 0) {
        return '';
    }
    return (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->format('Y-m-d H:i:s T');
}

/**
 * Construye una barra de progreso visual de ancho fijo (Unicode en TTY o ASCII en pipes/logs).
 *
 * @param float $percent Porcentaje de avance (0..100).
 * @param int $width Cantidad de segmentos de la barra.
 * @param bool $unicode Si true usa bloques Unicode; si false usa ASCII (#/-).
 * @return string
 */
function safe_strimwidth(string $text, int $width, string $marker = '...'): string {
    if (function_exists('mb_strimwidth')) {
        return mb_strimwidth($text, 0, $width, $marker, 'UTF-8');
    }
    if (strlen($text) <= $width) {
        return $text;
    }
    $cut = max(0, $width - strlen($marker));
    return substr($text, 0, $cut) . ($cut > 0 ? $marker : '');
}

function build_progress_bar(float $percent, int $width = 24, bool $unicode = true): string {
    $clamped = max(0.0, min(100.0, $percent));
    $filled = (int)round(($clamped / 100.0) * $width);
    $empty = $width - $filled;
    $fillchar = $unicode ? '█' : '#';
    $emptychar = $unicode ? '░' : '-';
    return '[' . str_repeat($fillchar, $filled) . str_repeat($emptychar, $empty) . ']';
}

/**
 * Borra la linea actual de la barra dinamica en TTY antes de imprimir avisos o errores.
 *
 * @param bool $useinlinebar
 * @return void
 */
function clear_progress_bar(bool $useinlinebar): void {
    if ($useinlinebar) {
        fwrite(STDOUT, "\r\033[K");
        fflush(STDOUT);
    }
}

/**
 * Cierra la barra dinamica en TTY con un salto de linea para conservarla en pantalla.
 *
 * @param bool $useinlinebar
 * @return void
 */
function finish_progress_bar(bool $useinlinebar): void {
    if ($useinlinebar) {
        fwrite(STDOUT, PHP_EOL);
        fflush(STDOUT);
    }
}

/**
 * Renderiza la barra de progreso en consola (dinamica en TTY o linea por linea en pipe/log).
 *
 * @param int $current
 * @param int $total
 * @param float $percent
 * @param int $userid
 * @param string $username
 * @param string $lastactivity
 * @param float $duration
 * @param float|null $eta
 * @param string $status
 * @param int $countdeleted
 * @param int $countskipped
 * @param int $counterror
 * @param bool $useinlinebar
 * @return void
 */
function render_progress_bar(
    int $current,
    int $total,
    float $percent,
    int $userid,
    string $username,
    string $lastactivity,
    float $duration,
    ?float $eta,
    string $status,
    int $countdeleted,
    int $countskipped,
    int $counterror,
    bool $useinlinebar
): void {
    $width = strlen((string)$total);
    $rammb = round(memory_get_usage(true) / 1048576, 1);
    $bar = build_progress_bar($percent, 24, $useinlinebar);
    $etastr = $eta === null ? 'calculando' : format_duration($eta);

    if ($useinlinebar) {
        static $spinidx = 0;
        $frames = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];
        $spin = $frames[$spinidx++ % count($frames)];
        $userdisplay = safe_strimwidth($username, 20, '...');
        $line = sprintf(
            "\r\033[K%s %s %5.1f%% [%0{$width}d/%d] | OK:%d S:%d E:%d | ETA:%-10s | RAM:%5.1fMB | ID:%d (%s) %s",
            $spin,
            $bar,
            $percent,
            $current,
            $total,
            $countdeleted,
            $countskipped,
            $counterror,
            $etastr,
            $rammb,
            $userid,
            $userdisplay,
            $status
        );
        fwrite(STDOUT, $line);
        fflush(STDOUT);
        return;
    }

    $userdisplay = safe_strimwidth($username, 22, '...');
    $line = sprintf(
        "%s %5.1f%% [%0{$width}d/%d] | ID:%-7d | %-22s | Ult:%-10s | %5.2fs | ETA:%-10s | RAM:%6.1fMB | %s",
        $bar,
        $percent,
        $current,
        $total,
        $userid,
        $userdisplay,
        $lastactivity,
        $duration,
        $etastr,
        $rammb,
        $status
    );
    cli_writeln($line);
    fflush(STDOUT);
}

/**
 * Formatea segundos en formato legible (ej. 1h 12m 05s).
 *
 * @param float $seconds
 * @return string
 */
function format_duration(float $seconds): string {
    $sec = max(0, (int)round($seconds));
    $hours = intdiv($sec, 3600);
    $mins = intdiv($sec % 3600, 60);
    $rem = $sec % 60;
    if ($hours > 0) {
        return sprintf('%dh %02dm %02ds', $hours, $mins, $rem);
    }
    if ($mins > 0) {
        return sprintf('%dm %02ds', $mins, $rem);
    }
    return sprintf('%ds', $rem);
}

/**
 * Localiza el binario ejecutable de tmux en rutas estandar o PATH sin invocar shell.
 *
 * @return string|null
 */
function find_tmux_binary(): ?string {
    $candidates = ['/usr/bin/tmux', '/usr/local/bin/tmux', '/bin/tmux'];
    $pathenv = getenv('PATH');
    if (is_string($pathenv) && $pathenv !== '') {
        foreach (explode(PATH_SEPARATOR, $pathenv) as $dir) {
            $dir = trim($dir);
            if ($dir !== '') {
                $candidates[] = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'tmux';
            }
        }
    }
    foreach (array_unique($candidates) as $bin) {
        if (is_file($bin) && is_executable($bin)) {
            return $bin;
        }
    }
    return null;
}

/**
 * Elimina los flags de tmux de $argv para evitar re-invocacion recursiva infinita.
 *
 * @param string[] $argv
 * @return string[]
 */
function strip_tmux_argv(array $argv): array {
    $filtered = [];
    $skipnext = false;
    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if ($skipnext) {
            $skipnext = false;
            continue;
        }
        if ($arg === '--tmux' || $arg === '--tmux-detach' || str_starts_with($arg, '--tmux-session=')) {
            continue;
        }
        if ($arg === '--tmux-session') {
            $skipnext = true;
            continue;
        }
        $filtered[] = $arg;
    }
    return $filtered;
}

/**
 * Relanza el script actual dentro de una sesion persistente de tmux (remain-on-exit=on).
 * Si ya se ejecuta dentro de tmux, avisa y continua sin anidar sesiones.
 *
 * @param string $sessionname
 * @param bool $detach
 * @param string[] $argv
 * @return void
 */
function relaunch_in_tmux(string $sessionname, bool $detach, array $argv): void {
    if (getenv('TMUX') !== false && getenv('TMUX') !== '') {
        cli_writeln("Nota: Ya se encuentra dentro de una sesion tmux activa. Continuando sin anidar sesiones.");
        return;
    }

    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $sessionname)) {
        cli_error(
            "Nombre invalido para --tmux-session: '{$sessionname}'. " .
            "Use solo letras, numeros, guion (-) y guion bajo (_) (max. 64 caracteres).",
            2
        );
    }

    $tmuxbin = find_tmux_binary();
    if ($tmuxbin === null) {
        cli_error(
            "No se encontro el ejecutable 'tmux' en el sistema.\n" .
            "Instalelo antes de usar --tmux (ej. Debian/Ubuntu: 'sudo apt install tmux' | RHEL/Rocky: 'sudo dnf install tmux').",
            2
        );
    }

    // Verificar si ya existe una sesion con exactamente ese nombre ('=' evita coincidencia parcial).
    $pipes = [];
    $checkproc = proc_open([$tmuxbin, 'has-session', '-t', '=' . $sessionname], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (is_resource($checkproc)) {
        foreach ($pipes as $p) {
            if (is_resource($p)) {
                fclose($p);
            }
        }
        if (proc_close($checkproc) === 0) {
            $osuser = function_exists('posix_geteuid') && function_exists('posix_getpwuid')
                ? (posix_getpwuid(posix_geteuid())['name'] ?? 'www-data')
                : 'www-data';
            cli_error(
                "Ya existe una sesion tmux llamada '{$sessionname}'.\n" .
                "Para reconectarse: sudo -u {$osuser} tmux attach -t {$sessionname}\n" .
                "O elija otro nombre con --tmux-session=OTRO_NOMBRE.",
                2
            );
        }
    }

    $pharfile = class_exists('Phar') ? Phar::running(false) : '';
    $scriptpath = $pharfile !== '' ? $pharfile : realpath(__FILE__);
    if ($scriptpath === false) {
        cli_error("No se pudo resolver la ruta absoluta del script para lanzarlo en tmux.", 2);
    }

    $childargv = [PHP_BINARY];
    $memlimit = ini_get('memory_limit');
    if (is_string($memlimit) && $memlimit !== '') {
        $childargv[] = '-d';
        $childargv[] = 'memory_limit=' . $memlimit;
    }
    $childargv[] = $scriptpath;
    if ($pharfile !== '') {
        $childargv[] = defined('UNM_PHAR_SUBCOMMAND') ? (string)UNM_PHAR_SUBCOMMAND : 'delete-users';
    }
    foreach (strip_tmux_argv($argv) as $arg) {
        $childargv[] = $arg;
    }

    $workdir = getcwd() ?: dirname($scriptpath, 2);

    // Pasar multiples argumentos separados (['sleep', '10'] y ...$childargv) hace que tmux ejecute
    // directamente via execvp() SIN invocar el login shell de www-data (/usr/sbin/nologin).
    $safechildargv = array_map(static fn(string $a): string => $a === ';' ? '\;' : $a, $childargv);
    $createcmd = array_merge(
        [
            $tmuxbin,
            'new-session', '-d',
            '-s', $sessionname,
            '-c', $workdir,
            '--', 'sleep', '10',
            ';', 'set-option', '-t', $sessionname . ':', '-w', 'remain-on-exit', 'on',
            ';', 'set-option', '-t', $sessionname, 'history-limit', '10000',
        ],
        unm_tmux_branding_args($sessionname),
        [
            ';', 'respawn-pane', '-k', '-t', $sessionname . ':', '-c', $workdir,
            '--',
        ],
        $safechildargv
    );

    $pipes = [];
    $proc = proc_open($createcmd, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    if (!is_resource($proc) || proc_close($proc) !== 0) {
        cli_error("Error: No se pudo crear la sesion tmux '{$sessionname}'.", 2);
    }

    $osuser = function_exists('posix_geteuid') && function_exists('posix_getpwuid')
        ? (posix_getpwuid(posix_geteuid())['name'] ?? 'www-data')
        : 'www-data';

    cli_writeln("Sesion tmux creada: {$sessionname} (remain-on-exit=on)");
    cli_writeln("  - Reconectar : sudo -u {$osuser} tmux attach -t {$sessionname}");
    cli_writeln("  - Despegar   : Ctrl+B y luego D (el proceso seguira corriendo en segundo plano)");
    cli_writeln("  - Cerrar fin : sudo -u {$osuser} tmux kill-session -t {$sessionname}");

    $istty = function_exists('stream_isatty') && stream_isatty(STDIN) && stream_isatty(STDOUT);
    if ($detach || !$istty) {
        cli_writeln("Modo detached activo: el proceso ya esta corriendo en segundo plano.");
        exit(0);
    }

    // Adjuntar inmediatamente la terminal interactiva a la sesion recien creada.
    $pipes = [];
    $attachproc = proc_open([$tmuxbin, 'attach-session', '-t', '=' . $sessionname], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    $code = is_resource($attachproc) ? proc_close($attachproc) : 0;
    exit($code);
}

/**
 * Cierra punteros de archivo y libera bloqueo exclusivo de forma segura.
 *
 * @param resource|null $resumefp
 * @param resource|null $lockfp
 * @return void
 */
function cleanup_handles($resumefp, $lockfp): void {
    if (is_resource($resumefp)) {
        fflush($resumefp);
        fclose($resumefp);
    }
    if (is_resource($lockfp)) {
        flock($lockfp, LOCK_UN);
        fclose($lockfp);
    }
}

/**
 * Formatea bytes en unidades legibles (B, KB, MB, GB, TB).
 *
 * @param int $bytes
 * @return string
 */
function format_bytes_human(int $bytes): string {
    if ($bytes < 0) {
        return 'N/D';
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $value = (float)$bytes;
    $idx = 0;
    while ($value >= 1024.0 && $idx < count($units) - 1) {
        $value /= 1024.0;
        $idx++;
    }
    return sprintf('%.2f %s', $value, $units[$idx]);
}

/**
 * Calcula el tamano aproximado en bytes de un directorio local sin seguir symlinks.
 *
 * @param string $dir
 * @return int
 */
function measure_directory_bytes(string $dir): int {
    if (!is_dir($dir) || !is_readable($dir)) {
        return -1;
    }
    $total = 0;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $fileinfo) {
            if ($fileinfo->isFile() && !$fileinfo->isLink()) {
                $total += (int)$fileinfo->getSize();
            }
        }
    } catch (\Throwable $e) {
        return -1;
    }
    return $total;
}

/**
 * Ejecuta la auditoria o purga profunda via File API oficial de Moodle para usuarios eliminados.
 *
 * Nunca borra archivos manualmente en moodledata/filedir; utiliza stored_file::delete()
 * para respetar la deduplicacion por contenthash y mover huerfanos de forma segura a trashdir.
 *
 * @param int[] $userids
 * @param bool $isdryrun
 * @param bool $purgecoursesubmissions
 * @param bool $includealreadydeleted
 * @param bool $emptytrash
 * @return array<string,int>
 */
function run_user_deep_cleanup(
    array $userids,
    bool $isdryrun,
    bool $purgecoursesubmissions,
    bool $includealreadydeleted,
    bool $emptytrash
): array {
    global $DB, $CFG;

    $stats = [
        'user_files_count' => 0,
        'user_files_bytes' => 0,
        'course_files_count' => 0,
        'course_files_bytes' => 0,
        'sessions_cleaned' => 0,
        'tokens_cleaned' => 0,
        'file_errors' => 0,
        'trashdir_bytes' => -1,
    ];

    $alluids = array_values(array_unique(array_map('intval', $userids)));
    if ($includealreadydeleted) {
        $alreadydeleted = $DB->get_fieldset_select('user', 'id', 'deleted = 1');
        foreach ($alreadydeleted as $duid) {
            $alluids[] = (int)$duid;
        }
        $alluids = array_values(array_unique($alluids));
        cli_writeln("Incluyendo usuarios previamente eliminados (deleted=1): total alcance = " . count($alluids) . " IDs.");
    }

    $usercomponents = ['user'];
    $coursecomponents = [
        'assignsubmission_file',
        'assignfeedback_file',
        'mod_forum',
        'mod_workshop',
    ];
    $targetcomponents = $purgecoursesubmissions
        ? array_merge($usercomponents, $coursecomponents)
        : $usercomponents;

    $fs = $isdryrun ? null : get_file_storage();
    $chunks = array_chunk($alluids, 500);
    $purgedcounter = 0;

    foreach ($chunks as $chunk) {
        if (empty($chunk)) {
            continue;
        }
        [$uinsql, $uinparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'du');
        [$cinsql, $cinparams] = $DB->get_in_or_equal($targetcomponents, SQL_PARAMS_NAMED, 'dc');
        $params = array_merge($uinparams, $cinparams);

        if ($isdryrun) {
            $sql = "SELECT component, COUNT(id) AS cnt, COALESCE(SUM(filesize), 0) AS totalbytes
                      FROM {files}
                     WHERE filename <> '.'
                       AND userid {$uinsql}
                       AND component {$cinsql}
                     GROUP BY component";
            $rows = $DB->get_records_sql($sql, $params);
            foreach ($rows as $row) {
                if ($row->component === 'user') {
                    $stats['user_files_count'] += (int)$row->cnt;
                    $stats['user_files_bytes'] += (int)$row->totalbytes;
                } else {
                    $stats['course_files_count'] += (int)$row->cnt;
                    $stats['course_files_bytes'] += (int)$row->totalbytes;
                }
            }
            $stats['sessions_cleaned'] += (int)$DB->count_records_select('sessions', "userid {$uinsql}", $uinparams);
            $stats['tokens_cleaned'] += (int)$DB->count_records_select('external_tokens', "userid {$uinsql}", $uinparams);
            continue;
        }

        // Modo ejecucion real: paginacion por clave (id > lastid, lotes de 5000) para escalar sin cortar cursor.
        $flastid = 0;
        while (true) {
            core_php_time_limit::raise(0);
            $batchparams = array_merge($params, ['flastid' => $flastid]);
            $fbatch = $DB->get_records_select(
                'files',
                "id > :flastid AND filename <> '.' AND userid {$uinsql} AND component {$cinsql}",
                $batchparams,
                'id ASC',
                'id, component, filesize',
                0,
                5000
            );
            if (empty($fbatch)) {
                break;
            }
            foreach ($fbatch as $frec) {
                $flastid = (int)$frec->id;
                try {
                    $storedfile = $fs->get_file_by_id($flastid);
                    if ($storedfile) {
                        $storedfile->delete();
                        if ($frec->component === 'user') {
                            $stats['user_files_count']++;
                            $stats['user_files_bytes'] += (int)$frec->filesize;
                        } else {
                            $stats['course_files_count']++;
                            $stats['course_files_bytes'] += (int)$frec->filesize;
                        }
                        $purgedcounter++;
                        if ($purgedcounter % 500 === 0) {
                            cli_writeln("  [Limpieza profunda] Purgados {$purgedcounter} archivos via File API...");
                            gc_collect_cycles();
                        }
                    }
                } catch (\Throwable $e) {
                    $stats['file_errors']++;
                    cli_problem("  [AVISO File API] No se pudo eliminar file ID {$frec->id}: " . $e->getMessage());
                }
            }
        }

        // Depurar sesiones y tokens residuales de los usuarios eliminados.
        $sesscount = (int)$DB->count_records_select('sessions', "userid {$uinsql}", $uinparams);
        if ($sesscount > 0) {
            $DB->delete_records_select('sessions', "userid {$uinsql}", $uinparams);
            $stats['sessions_cleaned'] += $sesscount;
        }
        $tokcount = (int)$DB->count_records_select('external_tokens', "userid {$uinsql}", $uinparams);
        if ($tokcount > 0) {
            $DB->delete_records_select('external_tokens', "userid {$uinsql}", $uinparams);
            $stats['tokens_cleaned'] += $tokcount;
        }
    }

    if (!$isdryrun && $emptytrash) {
        try {
            cli_writeln("Ejecutando tarea oficial \\core\\task\\file_trash_cleanup_task...");
            $task = new \core\task\file_trash_cleanup_task();
            $task->execute();
            cli_writeln("  [OK] Tarea file_trash_cleanup_task ejecutada.");
        } catch (\Throwable $e) {
            cli_problem("  [AVISO] No se pudo ejecutar file_trash_cleanup_task: " . $e->getMessage());
        }
    }

    $trashdir = rtrim($CFG->dataroot, '/\\') . DIRECTORY_SEPARATOR . 'trashdir';
    $stats['trashdir_bytes'] = measure_directory_bytes($trashdir);
    if (!$isdryrun && ($stats['user_files_count'] + $stats['course_files_count']) > 0 && !$emptytrash) {
        cli_writeln(
            "Nota: Los archivos purgados se movieron de forma segura a moodledata/trashdir y seran " .
            "liberados del disco por el cron de Moodle (file_trash_cleanup_task) tras el periodo de retencion."
        );
    }

    return $stats;
}
