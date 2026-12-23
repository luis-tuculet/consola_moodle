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
 * Script CLI para anonimizar masivamente username y email de usuarios en entornos
 * de desarrollo/pruebas de Moodle 5.x, protegiendo a todos los Administradores del Sitio.
 *
 * Compatible con Moodle 5.0 y Moodle 5.1+ (estructura con directorio public/).
 * Ubicacion recomendada en el servidor: <moodle_root>/admin/cli/anonymize_users.php
 *
 * Disenado para entornos de alta escala (~16.000 usuarios, PostgreSQL/MySQL):
 *  - Protege obligatoriamente a TODOS los Site Admins ($CFG->siteadmins, cualquier auth),
 *    al usuario invitado (guest / $CFG->siteguest) y al usuario CLI activo.
 *  - Reemplaza username y email de forma segura evitando colisiones con la restriccion
 *    UNIQUE (mnethostid, username) y opcionalmente fija emailstop=1 + limpia 'newemail'.
 *  - Usa por defecto dominio RFC 2606 no enrutable (example.invalid) para evitar fugas
 *    reales de correo, permitiendo personalizar prefijos y dominio por parametro.
 *  - Incluye simulacion (--dry-run), exportacion de mapeo CSV (--export-map), barra de
 *    progreso adaptable, soporte de lotes (--limit), reanudacion (--resume-file) y --tmux.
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
        "Coloque este script en <moodle_root>/admin/cli/anonymize_users.php." . PHP_EOL
    );
    exit(2);
}

require($configpath);
require_once($CFG->libdir . '/clilib.php');
// En Moodle 5.3+ (MDL-82650) user_update_user() esta deprecado en favor de \core\user::update_user().
if (!method_exists(\core\user::class, 'update_user') && is_readable($CFG->dirroot . '/user/lib.php')) {
    require_once($CFG->dirroot . '/user/lib.php');
}

// -----------------------------------------------------------------------------
// 1. Definicion y validacion estricta de parametros CLI.
// -----------------------------------------------------------------------------
$usage = <<<'EOT'
Anonimiza masivamente username y email de los usuarios en Moodle 5.x (entornos de prueba/migracion),
protegiendo a todos los Administradores del Sitio y al usuario invitado.

ADVERTENCIA: Este script esta pensado EXCLUSIVAMENTE para entornos de desarrollo/pruebas/staging.
             Nunca lo ejecute en produccion.

Uso:
  sudo -u www-data php -d memory_limit=2G admin/cli/anonymize_users.php --dry-run [OPCIONES]
  sudo -u www-data php -d memory_limit=2G admin/cli/anonymize_users.php --execute --tmux [OPCIONES]

Modos de ejecucion (obligatorio indicar exactamente uno):
  --dry-run                     Simula la ejecucion, muestra vista previa y NO modifica la BD.
  --execute                     Aplica los cambios reales sobre la tabla {user}.

Formato de nombres y correos falsos:
  --username-prefix=PREFIJO     Prefijo para username (por defecto: 'usuario' -> usuario1, usuario2...).
  --email-prefix=PREFIJO        Prefijo para email (por defecto: 'mail' -> mail1@..., mail2@...).
  --email-domain=DOMINIO        Dominio de correo falso (por defecto: 'example.invalid', RFC 2606 no enrutable).
                                Nota: 'mail.com' es un proveedor publico real; prefiera 'example.invalid' o '.test'.
  --numbering=MODO              Esquema de numeracion:
                                  'seq' (por defecto): correlativo 1, 2, 3... (evita colisiones automaticamente).
                                  'id'               : usa el ID real del usuario (ej. usuario452 / mail452@...).
  --start-index=INT             Numero inicial para --numbering=seq (por defecto: 1).
  --keep-emailstop              No modifica el campo emailstop (por defecto lo fija en 1 para bloquear envios).
  --include-deleted             Incluye tambien usuarios eliminados (deleted=1); por defecto solo deleted=0.

Exclusiones y protecciones:
  --exclude-system-managers     Protege tambien a usuarios con rol Gestor a nivel de sistema (CONTEXT_SYSTEM).
  --exclude=ID1,ID2,...         Lista de IDs de usuarios adicionales a proteger.
  --exclude-usernames=U1,U2     Lista de usernames adicionales a proteger (separados por coma).
  --include-remote-mnet         Incluye usuarios remotos MNet (por defecto solo mnethostid local).

Auditoria, lotes, progreso y tmux:
  --export-map=RUTA             Exporta CSV (fuera del webroot) con mapeo: id, old_username, new_username, old_email, new_email.
  --limit=INT                   Maximo de usuarios pendientes a procesar en esta corrida (ej. --limit=1000).
  --start-after-id=INT          Procesa solo usuarios con ID estrictamente mayor al indicado.
  --resume-file=RUTA            Archivo JSONL con bloqueo exclusivo para reanudar lotes sin reprocesar usuarios.
  --retry-errors                Al usar --resume-file, reintenta usuarios que terminaron previamente en ERROR.
  --sleep-ms=INT                Pausa opcional en milisegundos entre usuarios (ej. 10) para aliviar carga en BD.
  --plain-progress              Fuerza salida linea por linea con barra ASCII (desactiva barra dinamica en TTY).
  --tmux                        Relanza automaticamente el proceso dentro de una sesion persistente de tmux
                                (con remain-on-exit=on para conservar el resumen final al terminar).
  --tmux-session=NOMBRE         Nombre personalizado de la sesion tmux (solo letras, numeros, '-' y '_').
  --tmux-detach                 Junto con --tmux, lanza la sesion en segundo plano sin adjuntar la terminal.
  --allow-root                  Permite ejecutar como root (NO recomendado; puede corromper permisos en moodledata).
  -h, --help                    Muestra esta ayuda.

Codigos de salida:
  0   Exito (ejecucion/lote completado sin errores fatales).
  1   Finalizo con uno o mas usuarios en estado ERROR.
  2   Error de parametros, pre-flight o circuit-breaker por fallos consecutivos de BD.
  130 Interrupcion controlada por senal SIGINT/SIGTERM entre usuarios.
EOT;

[$options, $unrecognized] = cli_get_params(
    [
        'help' => false,
        'dry-run' => false,
        'execute' => false,
        'username-prefix' => 'usuario',
        'email-prefix' => 'mail',
        'email-domain' => 'example.invalid',
        'numbering' => 'seq',
        'start-index' => 1,
        'keep-emailstop' => false,
        'include-deleted' => false,
        'exclude-system-managers' => false,
        'exclude' => '',
        'exclude-usernames' => '',
        'include-remote-mnet' => false,
        'export-map' => null,
        'limit' => 0,
        'start-after-id' => 0,
        'resume-file' => null,
        'retry-errors' => false,
        'sleep-ms' => 0,
        'plain-progress' => false,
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

// Guardia anti-root.
if (function_exists('posix_geteuid') && posix_geteuid() === 0 && empty($options['allow-root'])) {
    cli_error(
        "Seguridad: No ejecute este script como usuario 'root', ya que puede crear archivos de cache/lock " .
        "en moodledata inaccesibles para el servidor web.\n" .
        "Ejecutelo con el usuario del servidor web (ej.: sudo -u www-data php admin/cli/anonymize_users.php ...)\n" .
        "o pase --allow-root solo si entiende los riesgos.",
        2
    );
}

// Validar modo mutuamente excluyente.
$isdryrun = !empty($options['dry-run']);
$isexecute = !empty($options['execute']);
if ($isdryrun === $isexecute) {
    cli_error(
        "Debe especificar exactamente uno de estos modos: --dry-run (simulacion) o --execute (ejecucion real).\n" .
        "Use --help para ver todas las opciones.",
        2
    );
}

// Validar que flags de cadena no se pasen como booleano sin '=VALOR'.
foreach (['username-prefix', 'email-prefix', 'email-domain', 'numbering', 'exclude', 'exclude-usernames', 'export-map', 'resume-file', 'tmux-session'] as $flag) {
    if ($options[$flag] === true) {
        cli_error("El parametro --{$flag} requiere un valor (ej. --{$flag}=VALOR).", 2);
    }
}

// Validar enteros.
foreach (['limit', 'start-after-id', 'sleep-ms', 'start-index'] as $intflag) {
    if ($options[$intflag] === true || ($options[$intflag] !== 0 && !ctype_digit((string)$options[$intflag]))) {
        cli_error("El parametro --{$intflag} debe ser un entero no negativo.", 2);
    }
}
$limit = (int)$options['limit'];
$startafterid = (int)$options['start-after-id'];
$sleepms = (int)$options['sleep-ms'];
$startindex = (int)$options['start-index'];

// Validar prefijos, dominio y esquema de numeracion.
$usernameprefix = strtolower(trim((string)$options['username-prefix']));
if (!preg_match('/^[a-z][a-z0-9_.-]{0,40}$/', $usernameprefix)) {
    cli_error(
        "Valor invalido en --username-prefix: '{$usernameprefix}'. " .
        "Debe empezar con letra minuscula y contener solo [a-z0-9_.-] (max. 41 caracteres).",
        2
    );
}

$emailprefix = strtolower(trim((string)$options['email-prefix']));
if (!preg_match('/^[a-z0-9._+-]{1,40}$/', $emailprefix)) {
    cli_error("Valor invalido en --email-prefix: '{$emailprefix}'. Use solo caracteres validos de parte local de email.", 2);
}

$emaildomain = strtolower(trim((string)$options['email-domain']));
if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $emaildomain) || !validate_email("{$emailprefix}1@{$emaildomain}")) {
    cli_error("Dominio invalido en --email-domain: '{$emaildomain}'. Ejemplo valido: example.invalid", 2);
}

$numbering = strtolower(trim((string)$options['numbering']));
if (!in_array($numbering, ['seq', 'id'], true)) {
    cli_error("Valor invalido en --numbering: '{$numbering}'. Use 'seq' o 'id'.", 2);
}

// Validar exclusiones por ID y por username.
$excludeids = [];
if (trim((string)$options['exclude']) !== '') {
    foreach (explode(',', (string)$options['exclude']) as $rawid) {
        $rawid = trim($rawid);
        if ($rawid === '' || !ctype_digit($rawid) || (int)$rawid <= 0) {
            cli_error("Valor invalido en --exclude: '{$rawid}'. Deben ser IDs enteros positivos separados por coma.", 2);
        }
        $excludeids[(int)$rawid] = true;
    }
}

$excludeusernames = [];
if (trim((string)$options['exclude-usernames']) !== '') {
    foreach (explode(',', (string)$options['exclude-usernames']) as $rawu) {
        $rawu = strtolower(trim($rawu));
        if ($rawu !== '') {
            $excludeusernames[$rawu] = $rawu;
        }
    }
}

// Relanzar dentro de tmux si se solicito --tmux (antes de abrir locks/BD).
$wanttmux = !empty($options['tmux']) || $options['tmux-session'] !== null || !empty($options['tmux-detach']);
if ($wanttmux) {
    $defaultsession = 'moodle-anonymize-' . date('Ymd-His');
    $sessionname = $options['tmux-session'] !== null ? trim((string)$options['tmux-session']) : $defaultsession;
    relaunch_in_tmux($sessionname, !empty($options['tmux-detach']), $argv);
}

// -----------------------------------------------------------------------------
// 2. Prevencion de timeouts, memoria, usuario CLI y senales POSIX.
// -----------------------------------------------------------------------------
core_php_time_limit::raise(0);
raise_memory_limit(MEMORY_HUGE);

\core\cron::setup_user();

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

// Validar ruta de --export-map (prohibir guardar dentro del webroot para no exponer PII).
$exportmap = $options['export-map'] !== null ? trim((string)$options['export-map']) : null;
if ($exportmap !== null && $exportmap !== '') {
    validate_export_path_outside_webroot($exportmap, $CFG->dirroot);
}

// -----------------------------------------------------------------------------
// 3. Gestion de --resume-file con bloqueo exclusivo y persistencia de contador.
// -----------------------------------------------------------------------------
$resumefile = $options['resume-file'] !== null ? trim((string)$options['resume-file']) : null;
$lockfp = null;
$resumefp = null;
$previousstates = []; // [userid => status]
$nextseq = $startindex;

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
            if (!is_array($entry) || !isset($entry['userid'], $entry['status'])) {
                cli_problem("Advertencia: Linea " . ($lineno + 1) . " invalida en {$resumefile}, ignorada.");
                continue;
            }
            $previousstates[(int)$entry['userid']] = (string)$entry['status'];
            if (isset($entry['seq']) && is_int($entry['seq']) && $entry['seq'] >= $nextseq) {
                $nextseq = $entry['seq'] + 1;
            }
        }
    }

    if ($isexecute) {
        $resumefp = fopen($resumefile, 'ab');
        if ($resumefp === false) {
            cli_error("No se pudo abrir --resume-file para escritura: {$resumefile}", 2);
        }
    }
}

// -----------------------------------------------------------------------------
// 4. Construir lista de cuentas protegidas y consultar usuarios objetivo.
// -----------------------------------------------------------------------------
$siteadminids = get_all_siteadmin_ids();
$siteguestid = (int)($CFG->siteguest ?? 1);
$currentcliuserid = (int)($USER->id ?? 0);
$localmnethostid = (int)($CFG->mnet_localhost_id ?? 1);
$includedeleted = !empty($options['include-deleted']);
$excludemanagers = !empty($options['exclude-system-managers']);
$includeremotemnet = !empty($options['include-remote-mnet']);
$setemailstop = empty($options['keep-emailstop']);

$hardexcludedids = array_values(array_unique(array_filter(array_merge(
    $siteadminids,
    [$siteguestid, $currentcliuserid],
    array_keys($excludeids)
), static fn(int $id): bool => $id > 0)));

$protectedmanagerroleids = $excludemanagers ? resolve_system_manager_role_ids() : [];

// Consultar candidatos ordenados de forma determinista por u.id ASC.
$clauses = ['u.username <> :guestusername'];
$params = ['guestusername' => 'guest'];

if (!$includedeleted) {
    $clauses[] = 'u.deleted = 0';
}
if (!$includeremotemnet) {
    $clauses[] = 'u.mnethostid = :mnethostid';
    $params['mnethostid'] = $localmnethostid;
}
if (!empty($hardexcludedids)) {
    [$notinsql, $notinparams] = $DB->get_in_or_equal($hardexcludedids, SQL_PARAMS_NAMED, 'exuid', false);
    $clauses[] = "u.id {$notinsql}";
    $params = array_merge($params, $notinparams);
}
if (!empty($excludeusernames)) {
    [$unsql, $unparams] = $DB->get_in_or_equal(array_values($excludeusernames), SQL_PARAMS_NAMED, 'exun', false);
    $clauses[] = "u.username {$unsql}";
    $params = array_merge($params, $unparams);
}
if ($excludemanagers && !empty($protectedmanagerroleids)) {
    [$rsql, $rparams] = $DB->get_in_or_equal($protectedmanagerroleids, SQL_PARAMS_NAMED, 'mgrr');
    $clauses[] = "NOT EXISTS (
        SELECT 1
          FROM {role_assignments} ra
          JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :syslvl
         WHERE ra.userid = u.id
           AND ra.roleid {$rsql}
    )";
    $params['syslvl'] = CONTEXT_SYSTEM;
    $params = array_merge($params, $rparams);
}

$where = implode(' AND ', $clauses);
$allcandidates = $DB->get_records_sql(
    "SELECT u.id, u.mnethostid, u.username, u.email, u.auth, u.deleted, u.emailstop
       FROM {user} u
      WHERE {$where}
   ORDER BY u.id ASC",
    $params
);

// Aplicar filtros --start-after-id, --resume-file y --limit.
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
            // Reintentar explicitamente.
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

// Precargar mapa de usernames existentes (mnethostid|username => userid) para evitar colisiones
// en O(1) sin hacer miles de queries extra y proteger la restriccion UNIQUE mdl_user_mneuse_uix.
$occupiedusernames = [];
$existingrows = $DB->get_records_sql("SELECT id, mnethostid, username FROM {user}");
foreach ($existingrows as $er) {
    $key = (int)$er->mnethostid . '|' . strtolower((string)$er->username);
    $occupiedusernames[$key] = (int)$er->id;
}
unset($existingrows);

// -----------------------------------------------------------------------------
// 5. Encabezado, advertencias de dominio/correo y vista previa en --dry-run.
// -----------------------------------------------------------------------------
unm_verify_watermark_integrity();
$totalmatching = count($allcandidates);
$totaltoprocess = count($pendingusers);
$modebanner = $isdryrun ? 'SIMULACION (--dry-run)' : 'EJECUCION REAL (--execute)';
$patternsample = $numbering === 'id'
    ? "{$usernameprefix}<ID>  /  {$emailprefix}<ID>@{$emaildomain}"
    : "{$usernameprefix}{$nextseq}, {$usernameprefix}" . ($nextseq + 1) . "...  /  {$emailprefix}{$nextseq}@{$emaildomain}, {$emailprefix}" . ($nextseq + 1) . "@{$emaildomain}...";

cli_heading("Anonimizacion masiva de usuarios - Moodle 5.x [{$modebanner}]");
cli_writeln("Sitio Moodle (\$CFG->wwwroot) : {$CFG->wwwroot}");
cli_writeln("Motor BD / Memoria PHP        : {$CFG->dbtype} / " . ini_get('memory_limit'));
cli_writeln("Patron destino                : {$patternsample}");
cli_writeln("Fijar emailstop = 1           : " . ($setemailstop ? 'Si (bloquea envios a estos usuarios)' : 'No (--keep-emailstop)'));
cli_writeln("Site Admins protegidos        : " . format_protected_admins_summary($siteadminids));
cli_writeln("Proteger Gestores sistema     : " . ($excludemanagers ? 'Si (--exclude-system-managers)' : 'No (solo Administradores)'));
cli_writeln("Candidatos totales            : {$totalmatching}");
cli_writeln("Candidatos a procesar         : {$totaltoprocess}" . ($limit > 0 ? " (limitado a --limit={$limit})" : ''));
if ($skippedcursor > 0 || $skippedresumed > 0 || $skippedpreviouserrors > 0) {
    cli_writeln(
        "Omitidos en esta corrida      : cursor={$skippedcursor}, ya_procesados={$skippedresumed}, errores_previos={$skippedpreviouserrors}"
    );
}
$intmux = (getenv('TMUX') !== false && getenv('TMUX') !== '');
$inscreen = (getenv('STY') !== false && getenv('STY') !== '');
cli_writeln("Sesion persistente            : " . ($intmux ? 'tmux ACTIVO' : ($inscreen ? 'screen ACTIVO' : 'NO (terminal directa)')));

// Advertencia critica si se usa un dominio real (como mail.com) en lugar de RFC 2606 (.invalid/.test).
if (!is_reserved_nonroutable_domain($emaildomain)) {
    cli_problem(
        "AVISO DE SEGURIDAD DE CORREO: El dominio '{$emaildomain}' NO es un dominio reservado RFC 2606 " .
        "(.invalid / .test / example.com). Proveedores como 'mail.com' existen en Internet y podrian entregar " .
        "notificaciones a personas reales si el SMTP esta activo. Se recomienda usar '--email-domain=example.invalid' " .
        "y configurar '\$CFG->noemailever = true;' en config.php."
    );
}
if (empty($CFG->noemailever)) {
    cli_problem(
        "RECOMENDACION: \$CFG->noemailever NO esta activo en config.php. Para garantizar 0% de fugas de correos " .
        "en entornos de prueba/desarrollo, agregue '\$CFG->noemailever = true;' a su config.php."
    );
}
if ($isexecute && !$intmux && !$inscreen) {
    cli_problem(
        "Aviso: Ejecutando --execute fuera de tmux/screen. Para ~16.000 usuarios se recomienda usar --tmux."
    );
}
cli_separator();

if ($totaltoprocess === 0) {
    cli_writeln("No hay usuarios pendientes para anonimizar con los criterios indicados.");
    cleanup_handles($resumefp, $lockfp);
    exit(0);
}

// Preparar archivo CSV de mapeo (--export-map) si fue solicitado.
$mapfp = null;
if ($exportmap !== null && $exportmap !== '') {
    $mapfp = open_map_csv($exportmap);
}

// -----------------------------------------------------------------------------
// 6. Bucle principal con barra de progreso, anti-colision y limpieza de RAM.
// -----------------------------------------------------------------------------
$globalstart = microtime(true);
$processed = 0;
$countok = 0;
$countskipped = 0;
$counterror = 0;
$consecutivedmlerrors = 0;
$maxconsecutivedmlerrors = 3;
$circuitbreakertriggered = false;
$cleanupinterval = 100;
$previewshown = 0;
$maxpreview = 10;

$useinlinebar = empty($options['plain-progress'])
    && function_exists('stream_isatty')
    && stream_isatty(STDOUT);

if ($isdryrun) {
    cli_writeln("Vista previa (primeros {$maxpreview} usuarios a modificar):");
} else if ($useinlinebar) {
    render_progress_bar(0, $totaltoprocess, 0.0, 0, 'Iniciando...', 0.0, null, 'INIT', 0, 0, 0, true);
}

foreach ($pendingusers as $u) {
    core_php_time_limit::raise(0);

    $processed++;
    $userstart = microtime(true);
    $percent = ($processed / $totaltoprocess) * 100;
    $uid = (int)$u->id;
    $mnethostid = (int)$u->mnethostid;
    $oldusername = (string)$u->username;
    $oldemail = (string)$u->email;

    // Defensa en profundidad: nunca tocar Site Admins ni invitado.
    if (is_siteadmin($uid) || $oldusername === 'guest' || $uid === $siteguestid || ($currentcliuserid > 0 && $uid === $currentcliuserid)) {
        $countskipped++;
        clear_progress_bar($useinlinebar);
        cli_problem("  [SKIP][User ID {$uid}] Cuenta protegida (Admin/Guest/CLI).");
        continue;
    }

    // Calcular nuevos username y email garantizando unicidad contra {user} (mnethostid, username).
    [$newusername, $newemail, $usedseq] = allocate_unique_fake_identity(
        $uid,
        $mnethostid,
        $usernameprefix,
        $emailprefix,
        $emaildomain,
        $numbering,
        $nextseq,
        $occupiedusernames
    );

    // Actualizar mapa local en memoria para que el siguiente usuario no colisione con el nuevo valor.
    $oldkey = $mnethostid . '|' . strtolower($oldusername);
    if (($occupiedusernames[$oldkey] ?? null) === $uid) {
        unset($occupiedusernames[$oldkey]);
    }
    $occupiedusernames[$mnethostid . '|' . $newusername] = $uid;

    if ($isdryrun) {
        if ($previewshown < $maxpreview) {
            cli_writeln(
                sprintf(
                    "  ID:%-7d | %-24s -> %-18s | %-30s -> %s",
                    $uid,
                    safe_strimwidth($oldusername, 24, '...'),
                    $newusername,
                    safe_strimwidth($oldemail, 30, '...'),
                    $newemail
                )
            );
            $previewshown++;
        }
        if ($mapfp !== null) {
            write_map_csv_row($mapfp, $uid, $oldusername, $newusername, $oldemail, $newemail);
        }
        $countok++;
        continue;
    }

    $userstatus = 'OK';
    $reason = '';

    try {
        // Re-verificar que el usuario sigue existiendo y no fue promovido a Admin.
        $fresh = $DB->get_record('user', ['id' => $uid], 'id, username, email, deleted, mnethostid', IGNORE_MISSING);
        if (!$fresh || is_siteadmin($uid) || $fresh->username === 'guest' || (!$includedeleted && (int)$fresh->deleted !== 0)) {
            $userstatus = 'SKIP';
            $reason = 'Usuario protegido, eliminado o inexistente en re-verificacion';
            $countskipped++;
            $consecutivedmlerrors = 0;
            clear_progress_bar($useinlinebar);
            cli_problem("  [SKIP][User ID {$uid}] {$reason}");
        } else {
            // Actualizar mediante la API oficial de Moodle 5.x (sin re-hashear password ni inundar logstore).
            // Usa \core\user::update_user() en Moodle 5.3+ (MDL-82650) y fallback user_update_user() en 5.0-5.2.
            $update = new stdClass();
            $update->id = $uid;
            $update->username = $newusername;
            $update->email = $newemail;
            if ($setemailstop) {
                $update->emailstop = 1;
            }
            if (method_exists(\core\user::class, 'update_user')) {
                \core\user::update_user($update, false, false);
            } else {
                user_update_user($update, false, false);
            }

            // Limpiar preferencia 'newemail' (cambio de correo pendiente) y contadores de rebote
            // para evitar que quede un correo real almacenado en {user_preferences}.
            $DB->delete_records_select(
                'user_preferences',
                "userid = :uid AND name IN ('newemail', 'email_bounce_count', 'email_send_count')",
                ['uid' => $uid]
            );

            if ($mapfp !== null) {
                write_map_csv_row($mapfp, $uid, $oldusername, $newusername, $oldemail, $newemail);
            }

            $userstatus = 'OK';
            $countok++;
            $consecutivedmlerrors = 0;
        }
    } catch (\dml_exception $e) {
        $userstatus = 'ERROR';
        $reason = get_class($e) . ': ' . $e->getMessage();
        $counterror++;
        $consecutivedmlerrors++;
        clear_progress_bar($useinlinebar);
        cli_problem("  [ERROR BD][User ID {$uid} - {$oldusername}] " . $e->getMessage());
        if (!empty($e->debuginfo)) {
            cli_problem("    Debug BD: " . $e->debuginfo);
        }
    } catch (\Throwable $e) {
        $userstatus = 'ERROR';
        $reason = get_class($e) . ': ' . $e->getMessage();
        $counterror++;
        $consecutivedmlerrors = 0;
        clear_progress_bar($useinlinebar);
        cli_problem("  [ERROR][User ID {$uid} - {$oldusername}] " . $e->getMessage());
    }

    // Registrar progreso inmediato en --resume-file (JSONL + fflush).
    if ($resumefp !== null) {
        $record = [
            'userid' => $uid,
            'status' => $userstatus,
            'new_username' => $newusername,
            'new_email' => $newemail,
            'seq' => $usedseq,
            'timestamp' => gmdate('c'),
        ];
        if ($reason !== '') {
            $record['reason'] = $reason;
        }
        fwrite($resumefp, json_encode($record, JSON_UNESCAPED_UNICODE) . PHP_EOL);
        fflush($resumefp);
    }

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
        $newusername,
        $userduration,
        $eta,
        $userstatus,
        $countok,
        $countskipped,
        $counterror,
        $useinlinebar
    );

    if ($sleepms > 0) {
        usleep($sleepms * 1000);
    }

    if ($consecutivedmlerrors >= $maxconsecutivedmlerrors) {
        $circuitbreakertriggered = true;
        clear_progress_bar($useinlinebar);
        cli_problem(
            "CIRCUIT-BREAKER: Se detectaron {$consecutivedmlerrors} errores consecutivos de BD (dml_exception). " .
            "Se aborta la ejecucion."
        );
        break;
    }

    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }
    if ($stoprequested) {
        clear_progress_bar($useinlinebar);
        cli_problem("Senal POSIX ({$receivedsignal}) recibida. Detencion controlada tras User ID {$uid}.");
        break;
    }
}

if (!$isdryrun) {
    finish_progress_bar($useinlinebar);
    release_periodic_memory();
}

// -----------------------------------------------------------------------------
// 7. Resumen final y cierre limpio.
// -----------------------------------------------------------------------------
$totaltime = microtime(true) - $globalstart;
$peakrammb = round(memory_get_peak_usage(true) / 1048576, 1);

if ($isdryrun && $totaltoprocess > $maxpreview) {
    cli_writeln("  ... y " . ($totaltoprocess - $maxpreview) . " usuarios mas.");
}

cli_separator();
cli_heading("Resumen final [{$modebanner}]");
cli_writeln("Usuarios evaluados    : {$processed} / {$totaltoprocess}");
cli_writeln("  - " . ($isdryrun ? 'A modificar (DRY-RUN)' : 'Anonimizados (OK)    ') . " : {$countok}");
cli_writeln("  - Omitidos (SKIP)     : {$countskipped}");
cli_writeln("  - Errores (ERROR)     : {$counterror}");
cli_writeln("Tiempo total          : " . format_duration($totaltime));
cli_writeln("Pico de memoria RAM   : {$peakrammb} MB");
if ($exportmap !== null && $exportmap !== '') {
    cli_writeln("Mapeo CSV generado    : {$exportmap}");
}
if ($isexecute) {
    cli_writeln("Sugerencia post-proceso: ejecute 'admin/cli/purge_caches.php' para limpiar caches de usuario.");
}

cleanup_handles($resumefp, $lockfp, $mapfp);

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
 * Asigna un par (username, email) libre garantizando no colisionar con {user}(mnethostid, username).
 *
 * @param int $uid
 * @param int $mnethostid
 * @param string $usernameprefix
 * @param string $emailprefix
 * @param string $emaildomain
 * @param string $numbering
 * @param int $nextseq Referencia al contador secuencial.
 * @param array $occupiedusernames Mapa "mnethostid|username" => userid.
 * @return array{0: string, 1: string, 2: int} [newusername, newemail, usedseq]
 */
function allocate_unique_fake_identity(
    int $uid,
    int $mnethostid,
    string $usernameprefix,
    string $emailprefix,
    string $emaildomain,
    string $numbering,
    int &$nextseq,
    array $occupiedusernames
): array {
    if ($numbering === 'id') {
        $canduser = $usernameprefix . $uid;
        $candemail = $emailprefix . $uid . '@' . $emaildomain;
        $key = $mnethostid . '|' . $canduser;
        $suffix = 0;
        while (isset($occupiedusernames[$key]) && $occupiedusernames[$key] !== $uid) {
            $suffix++;
            $canduser = $usernameprefix . $uid . '_' . $suffix;
            $candemail = $emailprefix . $uid . '_' . $suffix . '@' . $emaildomain;
            $key = $mnethostid . '|' . $canduser;
        }
        return [$canduser, $candemail, $uid];
    }

    // Modo secuencial: usuario1/mail1@..., usuario2/mail2@... saltando cualquier username ya ocupado por otro ID.
    while (true) {
        $seq = $nextseq++;
        $canduser = $usernameprefix . $seq;
        $candemail = $emailprefix . $seq . '@' . $emaildomain;
        $key = $mnethostid . '|' . $canduser;
        if (!isset($occupiedusernames[$key]) || $occupiedusernames[$key] === $uid) {
            return [$canduser, $candemail, $seq];
        }
    }
}

/**
 * Comprueba si un dominio es un dominio reservado RFC 2606 / RFC 6761 no enrutable.
 *
 * @param string $domain
 * @return bool
 */
function is_reserved_nonroutable_domain(string $domain): bool {
    $d = strtolower($domain);
    if (in_array($d, ['example.com', 'example.org', 'example.net', 'localhost.localdomain'], true)) {
        return true;
    }
    foreach (['.invalid', '.test', '.example', '.localhost'] as $tld) {
        if (str_ends_with($d, $tld)) {
            return true;
        }
    }
    return false;
}

/**
 * Obtiene TODOS los IDs de Administradores del Sitio ($CFG->siteadmins), sin importar auth.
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
 * Genera una cadena legible con los Administradores protegidos (ID y username).
 *
 * @param int[] $adminids
 * @return string
 */
function format_protected_admins_summary(array $adminids): string {
    global $DB;

    if (empty($adminids)) {
        return 'Ninguno detectado';
    }
    [$insql, $inparams] = $DB->get_in_or_equal($adminids, SQL_PARAMS_NAMED, 'adm');
    $rows = $DB->get_records_sql("SELECT id, username FROM {user} WHERE id {$insql} ORDER BY id ASC", $inparams);
    $labels = [];
    foreach ($rows as $r) {
        $labels[] = "{$r->id}:{$r->username}";
    }
    return count($adminids) . ' cuenta(s) [' . implode(', ', $labels) . ']';
}

/**
 * Resuelve los IDs de roles con arquetipo/shortname 'manager' para --exclude-system-managers.
 *
 * @return int[]
 */
function resolve_system_manager_role_ids(): array {
    global $DB;

    $ids = [];
    $arch = get_archetype_roles('manager');
    if (is_array($arch)) {
        foreach (array_keys($arch) as $rid) {
            $ids[(int)$rid] = (int)$rid;
        }
    }
    $rec = $DB->get_record('role', ['shortname' => 'manager'], 'id');
    if ($rec) {
        $ids[(int)$rec->id] = (int)$rec->id;
    }
    return array_values($ids);
}

/**
 * Valida que la ruta de exportacion CSV sea escribible y no este dentro del webroot.
 *
 * @param string $path
 * @param string $dirroot
 * @return void
 */
function validate_export_path_outside_webroot(string $path, string $dirroot): void {
    $dir = dirname($path);
    if (!is_dir($dir) || !is_writable($dir)) {
        cli_error("El directorio para --export-map no existe o no tiene permisos de escritura: {$dir}", 2);
    }
    $realdir = realpath($dir);
    $realweb = realpath($dirroot);
    if ($realdir !== false && $realweb !== false) {
        $nd = rtrim(str_replace('\\', '/', $realdir), '/') . '/';
        $nw = rtrim(str_replace('\\', '/', $realweb), '/') . '/';
        if (str_starts_with($nd, $nw)) {
            cli_error(
                "Seguridad (PII): No guarde --export-map dentro del directorio web ({$realweb}). " .
                "Use una ruta privada como /var/tmp/mapeo_anonimizacion.csv.",
                2
            );
        }
    }
}

/**
 * Abre el archivo CSV de mapeo con BOM UTF-8, permisos 0600 y encabezado.
 *
 * @param string $csvpath
 * @return resource
 */
function open_map_csv(string $csvpath) {
    $fp = fopen($csvpath, 'wb');
    if ($fp === false) {
        cli_error("No se pudo abrir --export-map para escritura: {$csvpath}", 2);
    }
    @chmod($csvpath, 0600);
    fwrite($fp, "\xEF\xBB\xBF");
    fputcsv($fp, ['id', 'old_username', 'new_username', 'old_email', 'new_email'], ',', '"', '');
    return $fp;
}

/**
 * Escribe una fila sanitizada (anti CSV Injection) en el archivo de mapeo.
 *
 * @param resource $fp
 * @param int $uid
 * @param string $olduser
 * @param string $newuser
 * @param string $oldemail
 * @param string $newemail
 * @return void
 */
function write_map_csv_row($fp, int $uid, string $olduser, string $newuser, string $oldemail, string $newemail): void {
    $clean = static function (string $v): string {
        return ($v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true)) ? "'" . $v : $v;
    };
    fputcsv($fp, [$uid, $clean($olduser), $clean($newuser), $clean($oldemail), $clean($newemail)], ',', '"', '');
}

/**
 * Libera caches estaticas de proceso y descarga buffers de logstore.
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
 * Construye una barra de progreso visual de ancho fijo (Unicode en TTY o ASCII en pipes/logs).
 *
 * @param float $percent
 * @param int $width
 * @param bool $unicode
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
 * @param string $newusername
 * @param float $duration
 * @param float|null $eta
 * @param string $status
 * @param int $countok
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
    string $newusername,
    float $duration,
    ?float $eta,
    string $status,
    int $countok,
    int $countskipped,
    int $counterror,
    bool $useinlinebar
): void {
    $width = strlen((string)$total);
    $rammb = round(memory_get_usage(true) / 1048576, 1);
    $bar = build_progress_bar($percent, 24, $useinlinebar);
    $etastr = $eta === null ? 'calculando' : format_duration($eta);
    $userdisplay = safe_strimwidth($newusername, 20, '...');

    if ($useinlinebar) {
        static $spinidx = 0;
        $frames = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];
        $spin = $frames[$spinidx++ % count($frames)];
        $line = sprintf(
            "\r\033[K%s %s %5.1f%% [%0{$width}d/%d] | OK:%d S:%d E:%d | ETA:%-10s | RAM:%5.1fMB | ID:%d -> %s (%s)",
            $spin,
            $bar,
            $percent,
            $current,
            $total,
            $countok,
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

    $line = sprintf(
        "%s %5.1f%% [%0{$width}d/%d] | ID:%-7d | -> %-20s | %5.2fs | ETA:%-10s | RAM:%6.1fMB | %s",
        $bar,
        $percent,
        $current,
        $total,
        $userid,
        $userdisplay,
        $duration,
        $etastr,
        $rammb,
        $status
    );
    cli_writeln($line);
    fflush(STDOUT);
}

/**
 * Formatea segundos en formato legible.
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
 * Localiza el binario ejecutable de tmux sin invocar shell.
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
 * Elimina flags de tmux de $argv para evitar re-invocacion recursiva.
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
 * Relanza el script dentro de una sesion persistente de tmux usando execvp() directo
 * (evita /usr/sbin/nologin en cuentas www-data/apache y fija remain-on-exit=on).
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
        cli_error("No se encontro 'tmux'. Instalelo con 'sudo apt install tmux' o 'sudo dnf install tmux'.", 2);
    }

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
                "Para reconectarse: sudo -u {$osuser} tmux attach -t {$sessionname}",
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
        $childargv[] = defined('UNM_PHAR_SUBCOMMAND') ? (string)UNM_PHAR_SUBCOMMAND : 'anonymize';
    }
    foreach (strip_tmux_argv($argv) as $arg) {
        $childargv[] = $arg;
    }

    $workdir = getcwd() ?: dirname($scriptpath, 2);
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
    cli_writeln("  - Despegar   : Ctrl+B y luego D");
    cli_writeln("  - Cerrar fin : Ctrl+B, luego X y Y (o sudo -u {$osuser} tmux kill-session -t {$sessionname})");

    $istty = function_exists('stream_isatty') && stream_isatty(STDIN) && stream_isatty(STDOUT);
    if ($detach || !$istty) {
        cli_writeln("Modo detached activo: el proceso ya esta corriendo en segundo plano.");
        exit(0);
    }

    $pipes = [];
    $attachproc = proc_open([$tmuxbin, 'attach-session', '-t', '=' . $sessionname], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    exit(is_resource($attachproc) ? proc_close($attachproc) : 0);
}

/**
 * Cierra punteros de archivo y libera bloqueo exclusivo de forma segura.
 *
 * @param resource|null $resumefp
 * @param resource|null $lockfp
 * @param resource|null $mapfp
 * @return void
 */
function cleanup_handles($resumefp, $lockfp, $mapfp = null): void {
    if (is_resource($mapfp)) {
        fflush($mapfp);
        fclose($mapfp);
    }
    if (is_resource($resumefp)) {
        fflush($resumefp);
        fclose($resumefp);
    }
    if (is_resource($lockfp)) {
        flock($lockfp, LOCK_UN);
        fclose($lockfp);
    }
}
