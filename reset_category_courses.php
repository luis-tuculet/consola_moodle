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
 * Script CLI para reiniciar masivamente todos los cursos de una categoria y sus subcategorias.
 *
 * Compatible con Moodle 5.x (5.0 y 5.1+ con estructura public/).
 * Ubicacion recomendada en el servidor: <moodle_root>/admin/cli/reset_category_courses.php
 *
 * Disenado para entornos de alta escala (~900 cursos, ~16.000 usuarios, ~1,5 TB):
 *  - Elimina limites de tiempo de ejecucion PHP y eleva el limite de memoria.
 *  - Libera caches estaticas en memoria y buffers de logstore tras cada curso.
 *  - Clona el objeto de opciones por curso para evitar contaminacion de estado.
 *  - Soporta simulacion (--dry-run), ejecucion por lotes (--limit), reanudacion (--resume-file),
 *    barra de progreso adaptable y lanzamiento integrado en sesion tmux (--tmux).
 *  - Detiene limpiamente entre cursos ante SIGINT/SIGTERM y aplica circuit-breaker ante caidas de BD.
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
        "Coloque este script en <moodle_root>/admin/cli/reset_category_courses.php." . PHP_EOL
    );
    exit(2);
}

require($configpath);
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/course/lib.php');

// -----------------------------------------------------------------------------
// 1. Definicion y validacion de parametros CLI.
// -----------------------------------------------------------------------------
$usage = <<<'EOT'
Reinicia todos los cursos de una categoria y sus subcategorias en Moodle 5.x.

Uso:
  sudo -u www-data php -d memory_limit=2G admin/cli/reset_category_courses.php --categoryid=ID --dry-run
  sudo -u www-data php -d memory_limit=2G admin/cli/reset_category_courses.php --categoryid=ID --execute --tmux [OPCIONES]

Modos de ejecucion (obligatorio indicar exactamente uno, salvo --list-subcategories o --interactive):
  --dry-run                   Simula la ejecucion sin modificar la BD ni escribir el archivo de estado.
  --execute                   Ejecuta el reinicio real de los cursos seleccionados.
  --list-subcategories        Lista la categoria raiz y todas sus subcategorías (con cantidad de cursos) y sale.
  --json                      Junto con --list-subcategories, emite la estructura en formato JSON.
  --interactive               Inicia asistente interactivo en consola (pide categoria, subcategorias, usuarios y grupos).

Opciones principales:
  -c, --categoryid=INT        ID de la categoria raiz a reiniciar (obligatorio salvo --interactive; debe ser > 0).
  --subcategoryids=ID1,ID2    Reinicia unicamente las categorias/subcategorias indicadas (pertenecientes al arbol).
  --no-recursive              Sin --subcategoryids, reinicia solo los cursos directos de --categoryid.
  --start-date=YYYY-MM-DD     Nueva fecha de inicio para desplazar fechas de actividades (opcional).
  --end-date=YYYY-MM-DD       Nueva fecha de fin para los cursos (opcional).
  --role-shortnames=LISTA     Shortnames de roles a desmatricular separados por coma.
                              Si se omite, usa todos los roles con arquetipo 'student'.
  --no-unenrol                No desmatricula usuarios (ignora --role-shortnames).
  --reset-gradebook-items     Elimina tambien items y categorias del libro de calificaciones
                              (por defecto solo se eliminan las calificaciones).
  --delete-groups             Elimina grupos y agrupamientos completos (por defecto solo vacia miembros).
  --keep-groups               Conserva grupos, agrupamientos y todos sus miembros (mutuamente excluyente con --delete-groups).
  --no-mod-defaults           No carga automaticamente los valores por defecto de reinicio de los modulos
                              (*_reset_course_form_defaults); usa solo los overrides explicitos del script.

Control de lotes, filtros, progreso y tmux:
  --limit=INT                 Maximo de cursos pendientes a procesar en esta ejecucion (ej. 50).
  --start-after-id=INT        Procesa solo cursos con ID estrictamente mayor al indicado.
  --exclude=ID1,ID2,...       Lista de IDs de cursos a omitir, separados por coma.
  --resume-file=RUTA          Archivo JSONL para registrar progreso y omitir cursos ya procesados.
  --retry-errors              Al usar --resume-file, reintenta cursos marcados previamente como ERROR.
                              (Precaucion: revisar antes si se usa --start-date para evitar desfases).
  --allow-root                Permite ejecutar como root (NO recomendado; puede corromper permisos en moodledata).
  --plain-progress            Fuerza salida linea por linea con barra ASCII (desactiva barra dinamica en TTY).
  --tmux                      Relanza automaticamente el proceso dentro de una sesion persistente de tmux
                              (con remain-on-exit=on para conservar el resumen final al terminar).
  --tmux-session=NOMBRE       Nombre personalizado de la sesion tmux (solo letras, numeros, '-' y '_').
  --tmux-detach               Junto con --tmux, lanza la sesion en segundo plano sin adjuntar la terminal.
  -v, --verbose               Muestra el detalle item por item devuelto por reset_course_userdata().

Limpieza profunda (v4.7 — activa por defecto al reiniciar cursos):
  --skip-deep-clean           Desactiva la limpieza profunda de artefactos residuales (editpdf/editpdfplus,
                              temporales tmp_jpg_to_pdf, papelera del curso y temp/backup > 24h).
  --empty-trash               Ejecuta la tarea oficial file_trash_cleanup_task al finalizar el lote.
  -h, --help                  Muestra esta ayuda.

Codigos de salida:
  0   Exito (todos los cursos procesados sin errores fatales; puede incluir advertencias de modulos).
  1   Finalizo con uno o mas cursos en estado ERROR.
  2   Error de parametros, pre-flight o circuit-breaker por fallos consecutivos de BD.
  130 Interrupcion controlada por senal SIGINT/SIGTERM entre cursos.
EOT;

[$options, $unrecognized] = cli_get_params(
    [
        'help' => false,
        'categoryid' => null,
        'subcategoryids' => '',
        'no-recursive' => false,
        'list-subcategories' => false,
        'json' => false,
        'interactive' => false,
        'dry-run' => false,
        'execute' => false,
        'start-date' => null,
        'end-date' => null,
        'role-shortnames' => null,
        'no-unenrol' => false,
        'reset-gradebook-items' => false,
        'delete-groups' => false,
        'keep-groups' => false,
        'no-mod-defaults' => false,
        'limit' => 0,
        'start-after-id' => 0,
        'exclude' => '',
        'resume-file' => null,
        'retry-errors' => false,
        'allow-root' => false,
        'plain-progress' => false,
        'tmux' => false,
        'tmux-session' => null,
        'tmux-detach' => false,
        'skip-deep-clean' => false,
        'empty-trash' => false,
        'verbose' => false,
    ],
    [
        'h' => 'help',
        'c' => 'categoryid',
        'v' => 'verbose',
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

// Guardia de seguridad: evitar ejecucion como root para proteger permisos de moodledata.
if (function_exists('posix_geteuid') && posix_geteuid() === 0 && empty($options['allow-root'])) {
    cli_error(
        "Seguridad: No ejecute este script como usuario 'root', ya que puede crear archivos de cache/lock " .
        "en moodledata inaccesibles para el servidor web.\n" .
        "Ejecutelo con el usuario del servidor web (ej.: sudo -u www-data php admin/cli/reset_category_courses.php ...)\n" .
        "o pase --allow-root solo si entiende los riesgos.",
        2
    );
}

// Detectar modo listado de subcategorias o modo interactivo directo en TTY.
$listsubcats = !empty($options['list-subcategories']);
$isttyinteractive = function_exists('stream_isatty') && stream_isatty(STDIN) && stream_isatty(STDOUT);
$isinteractive = !empty($options['interactive']) || (!$listsubcats && $options['categoryid'] === null && $isttyinteractive);

// Validar opciones mutuamente excluyentes de grupos.
if (!empty($options['delete-groups']) && !empty($options['keep-groups'])) {
    cli_error("Los parametros --delete-groups y --keep-groups son mutuamente excluyentes.", 2);
}

// Validar modo de ejecucion mutuamente excluyente y explicito (salvo --list-subcategories o --interactive).
$isdryrun = !empty($options['dry-run']);
$isexecute = !empty($options['execute']);
if (!$listsubcats && !$isinteractive && ($isdryrun === $isexecute)) {
    cli_error(
        "Debe especificar exactamente uno de estos modos: --dry-run (simulacion) o --execute (ejecucion real).\n" .
        "Use --help para ver el detalle completo.",
        2
    );
}
if ($isdryrun && $isexecute) {
    cli_error("No puede combinar --dry-run y --execute simultaneamente.", 2);
}

// Validar que las opciones de cadena no se hayan pasado como bandera sin valor (bool true).
foreach (['start-date', 'end-date', 'role-shortnames', 'resume-file', 'exclude', 'subcategoryids', 'tmux-session'] as $strflag) {
    if ($options[$strflag] === true) {
        cli_error("El parametro --{$strflag} requiere un valor (ej. --{$strflag}=VALOR).", 2);
    }
}

// En modo interactivo sin --categoryid, solicitar ID de la categoria raiz al operador.
if ($isinteractive && $options['categoryid'] === null) {
    $rawcat = trim((string)cli_input("Ingrese el ID de la categoria raiz (> 0): "));
    if ($rawcat === '' || !ctype_digit($rawcat) || (int)$rawcat <= 0) {
        cli_error("ID de categoria invalido: debe ser un entero positivo (> 0).", 2);
    }
    $options['categoryid'] = $rawcat;
}

// Validar categoryid > 0 (prohibir 0 para prevenir reinicio accidental de todo el sitio).
if ($options['categoryid'] === null || !ctype_digit((string)$options['categoryid']) || (int)$options['categoryid'] <= 0) {
    cli_error("El parametro --categoryid es obligatorio y debe ser un entero positivo (> 0).", 2);
}
$categoryid = (int)$options['categoryid'];

// Validar limit y start-after-id (rechazar cadenas no numericas o flags sin valor).
if ($options['limit'] === true || ($options['limit'] !== 0 && !ctype_digit((string)$options['limit']))) {
    cli_error("El parametro --limit debe ser un entero no negativo (ej. --limit=50).", 2);
}
$limit = (int)$options['limit'];

if ($options['start-after-id'] === true || ($options['start-after-id'] !== 0 && !ctype_digit((string)$options['start-after-id']))) {
    cli_error("El parametro --start-after-id debe ser un entero no negativo.", 2);
}
$startafterid = (int)$options['start-after-id'];

// Validar --subcategoryids si fue provisto.
$selectedsubcatids = [];
if (trim((string)$options['subcategoryids']) !== '') {
    foreach (explode(',', (string)$options['subcategoryids']) as $rawscid) {
        $rawscid = trim($rawscid);
        if ($rawscid === '' || !ctype_digit($rawscid) || (int)$rawscid <= 0) {
            cli_error("Valor invalido en --subcategoryids: '{$rawscid}'. Deben ser IDs enteros positivos separados por coma.", 2);
        }
        $selectedsubcatids[(int)$rawscid] = (int)$rawscid;
    }
}

// Si se solicito --tmux (o --tmux-session/--tmux-detach) en modo no-interactivo, relanzar dentro de tmux antes de abrir locks/BD.
$wanttmux = !empty($options['tmux']) || $options['tmux-session'] !== null || !empty($options['tmux-detach']);
if ($wanttmux && !$listsubcats && !$isinteractive) {
    $defaultsession = 'moodle-reset-cat' . $categoryid . '-' . date('Ymd-His');
    $sessionname = $options['tmux-session'] !== null ? trim((string)$options['tmux-session']) : $defaultsession;
    relaunch_in_tmux($sessionname, !empty($options['tmux-detach']), $argv);
}

// Validar lista de exclusiones.
$excludeids = [];
if (trim((string)$options['exclude']) !== '') {
    foreach (explode(',', (string)$options['exclude']) as $rawid) {
        $rawid = trim($rawid);
        if ($rawid === '' || !ctype_digit($rawid)) {
            cli_error("Valor invalido en --exclude: '{$rawid}'. Deben ser IDs numericos separados por coma.", 2);
        }
        $excludeids[(int)$rawid] = true;
    }
}

// -----------------------------------------------------------------------------
// 2. Prevencion de timeouts, configuracion de memoria, usuario CLI y senales.
// -----------------------------------------------------------------------------
core_php_time_limit::raise(0);
raise_memory_limit(MEMORY_HUGE);

// Inicializar contexto de administrador/cron oficial de Moodle (necesario para eventos, permisos y modulos).
\core\cron::setup_user();

// Desactivar buffering de salida para progreso en tiempo real (incluso con pipes/tee).
while (ob_get_level() > 0) {
    ob_end_flush();
}
if (function_exists('ob_implicit_flush')) {
    ob_implicit_flush(true);
}

// Activar pie de pantalla fijo institucional (desactivado en --json para no alterar salida JSON).
unm_init_sticky_footer(empty($options['json']), !$listsubcats);
if (empty($options['json']) && getenv('TMUX') !== false && getenv('TMUX') !== '') {
    register_shutdown_function(static function (): void {
        fwrite(STDOUT, PHP_EOL . "[PROCESO FINALIZADO] (tmux: Ctrl+B luego D para despegar, o Ctrl+B luego X y Y para cerrar)." . PHP_EOL);
        fflush(STDOUT);
    });
}

// Configurar zona horaria consistente del sitio para parseo de fechas y timeshift.
$sitetz = \core_date::get_server_timezone_object();

// Parsear fechas opcionales (--start-date y --end-date).
$resetstartdate = parse_cli_date($options['start-date'], '--start-date', $sitetz);
$resetenddate = parse_cli_date($options['end-date'], '--end-date', $sitetz);
if ($resetstartdate > 0 && $resetenddate > 0 && $resetenddate < $resetstartdate) {
    cli_error("La fecha --end-date no puede ser anterior a --start-date.", 2);
}

// Manejo controlado de senales POSIX (evaluado unicamente entre cursos, nunca a mitad de uno).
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
// 3. Validar categoria y obtener todos los cursos (categoria + subcategorias).
// -----------------------------------------------------------------------------
try {
    // El tercer parametro ($alwaysreturnhidden = true) garantiza incluir categorias ocultas.
    $category = \core_course_category::get($categoryid, MUST_EXIST, true);
} catch (\Throwable $e) {
    cli_error("No se encontro la categoria con ID {$categoryid}: " . $e->getMessage(), 2);
}

if (empty($category->path) || $category->path[0] !== '/') {
    cli_error("La ruta materializada (path) de la categoria {$categoryid} es invalida: '{$category->path}'.", 2);
}

// Obtener la categoria raiz y todas sus subcategorias mediante la columna materializada 'path'.
// La barra final '/%' impide falsos positivos (ej. '/1/12' nunca coincidira con '/1/120').
$subtreedata = fetch_category_subtree_with_counts($category);
$subtreenodes = $subtreedata['nodes'];
$allsubtreeids = array_map(static fn(array $n): int => (int)$n['id'], $subtreenodes);

if (empty($allsubtreeids)) {
    cli_error("No se pudieron resolver categorias para el ID {$categoryid}.", 2);
}

// Modo --list-subcategories: emitir estructura jerarquica (texto o JSON) y finalizar sin tocar nada.
if ($listsubcats) {
    if (!empty($options['json'])) {
        cli_writeln(json_encode($subtreedata, JSON_UNESCAPED_UNICODE));
    } else {
        cli_heading("Estructura de categoria [{$category->id}] {$category->name}");
        cli_writeln("Subcategorias: " . (count($subtreenodes) - 1) . " | Cursos totales en arbol: {$subtreedata['total_courses']}");
        cli_separator();
        foreach ($subtreenodes as $idx => $node) {
            $prefix = str_repeat('  ', (int)$node['rel_depth']) . ($node['rel_depth'] > 0 ? '└─ ' : '');
            $vis = !empty($node['visible']) ? '' : ' [oculta]';
            cli_writeln(
                sprintf(
                    "%3d) %s[ID: %d] %s%s (cursos directos: %d)",
                    $idx + 1,
                    $prefix,
                    $node['id'],
                    $node['name'],
                    $vis,
                    $node['direct_courses']
                )
            );
        }
    }
    exit(0);
}

// Flujo interactivo directo en reset_category_courses.php (cuando se invoca sin flags completos en TTY).
if ($isinteractive) {
    cli_heading("Asistente interactivo: Reinicio de cursos - [{$category->id}] {$category->name}");
    cli_writeln("Subcategorias encontradas: " . (count($subtreenodes) - 1) . " | Cursos totales: {$subtreedata['total_courses']}");

    if (empty($selectedsubcatids) && empty($options['no-recursive']) && count($subtreenodes) > 1) {
        $resetall = strtolower(trim((string)cli_input("¿Desea reiniciar TODO (categoria raiz y todas sus subcategorias)? [S/n]: ", 's')));
        if (!in_array($resetall, ['', 's', 'si', 'y', 'yes'], true)) {
            cli_writeln(PHP_EOL . "Seleccione las categorias/subcategorias a reiniciar:");
            foreach ($subtreenodes as $idx => $node) {
                $prefix = str_repeat('  ', (int)$node['rel_depth']) . ($node['rel_depth'] > 0 ? '└─ ' : '');
                $vis = !empty($node['visible']) ? '' : ' [oculta]';
                cli_writeln(
                    sprintf(
                        "  %2d) %s[ID: %d] %s%s (cursos: %d)",
                        $idx + 1,
                        $prefix,
                        $node['id'],
                        $node['name'],
                        $vis,
                        $node['direct_courses']
                    )
                );
            }
            $rawpick = trim((string)cli_input("Ingrese numeros de lista separados por coma (ej. 2,3): "));
            if ($rawpick === '') {
                cli_error("Operacion cancelada: no se selecciono ninguna categoria.", 0);
            }
            foreach (explode(',', $rawpick) as $token) {
                $token = trim($token);
                if (!ctype_digit($token) || !isset($subtreenodes[(int)$token - 1])) {
                    cli_error("Seleccion invalida: '{$token}'.", 2);
                }
                $pickedid = (int)$subtreenodes[(int)$token - 1]['id'];
                $selectedsubcatids[$pickedid] = $pickedid;
            }
        }
    }

    if (!$isdryrun && !$isexecute) {
        $rawmode = trim((string)cli_input("Modo: [1] Simulacion (--dry-run) [defecto] | [2] Ejecucion real (--execute): ", '1'));
        if ($rawmode === '2') {
            $isexecute = true;
        } else {
            $isdryrun = true;
        }
    }

    $rawunenrol = strtolower(trim((string)cli_input("¿Desea eliminar (desmatricular) a los usuarios matriculados? [S/n]: ", 's')));
    if (in_array($rawunenrol, ['n', 'no'], true)) {
        $options['no-unenrol'] = true;
    }

    cli_writeln("¿Desea eliminar grupos y agrupamientos?");
    cli_writeln("  [1] Solo vaciar miembros (conservar estructura de grupos) [defecto]");
    cli_writeln("  [2] Si, eliminar grupos y agrupamientos completos (--delete-groups)");
    cli_writeln("  [3] No, conservar grupos, agrupamientos y miembros (--keep-groups)");
    $rawgrp = trim((string)cli_input("Elija una opcion [1-3] (Enter = 1): ", '1'));
    if ($rawgrp === '2') {
        $options['delete-groups'] = true;
        $options['keep-groups'] = false;
    } else if ($rawgrp === '3') {
        $options['delete-groups'] = false;
        $options['keep-groups'] = true;
    }
}

// Determinar la lista final de IDs de categorias objetivo.
if (!empty($selectedsubcatids)) {
    $validlookup = array_flip($allsubtreeids);
    $invalid = [];
    foreach ($selectedsubcatids as $scid) {
        if (!isset($validlookup[$scid])) {
            $invalid[] = $scid;
        }
    }
    if (!empty($invalid)) {
        cli_error(
            "Los siguientes IDs en --subcategoryids no pertenecen al arbol de la categoria {$categoryid}: " .
            implode(', ', $invalid),
            2
        );
    }
    $categoryids = array_values($selectedsubcatids);
} else if (!empty($options['no-recursive'])) {
    $categoryids = [(int)$category->id];
} else {
    $categoryids = $allsubtreeids;
}

// Cargar metadatos minimos de todos los cursos en memoria (evita mantener un recordset abierto durante horas).
[$insql, $inparams] = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED, 'cat');
$coursesql = "SELECT c.id, c.shortname, c.fullname, c.category, c.startdate, c.enddate, c.visible
                FROM {course} c
               WHERE c.category {$insql}
                 AND c.id <> :siteid
                 AND c.format <> :siteformat
            ORDER BY c.id ASC";
$courseparams = array_merge($inparams, [
    'siteid' => SITEID,
    'siteformat' => 'site',
]);
$allcourses = $DB->get_records_sql($coursesql, $courseparams);

// -----------------------------------------------------------------------------
// 4. Gestion del archivo de reanudacion (--resume-file) con bloqueo exclusivo.
// -----------------------------------------------------------------------------
$resumefile = $options['resume-file'] !== null ? trim((string)$options['resume-file']) : null;
$lockfp = null;
$resumefp = null;
$previousstates = []; // [courseid => status]

if ($resumefile !== null && $resumefile !== '') {
    $resumedir = dirname($resumefile);
    if (!is_dir($resumedir) || !is_writable($resumedir)) {
        cli_error("El directorio del archivo --resume-file no existe o no tiene permisos de escritura: {$resumedir}", 2);
    }

    if ($isexecute) {
        $lockpath = $resumefile . '.lock';
        $lockfp = fopen($lockpath, 'c');
        if ($lockfp === false || !flock($lockfp, LOCK_EX | LOCK_NB)) {
            cli_error(
                "No se pudo obtener el bloqueo exclusivo sobre '{$lockpath}'. " .
                "Verifique que no exista otra instancia del script ejecutandose con el mismo --resume-file.",
                2
            );
        }
    }

    if (file_exists($resumefile)) {
        $lines = file($resumefile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            cli_error("No se pudo leer el archivo --resume-file: {$resumefile}", 2);
        }
        foreach ($lines as $lineno => $line) {
            $entry = json_decode($line, true);
            if (!is_array($entry) || !isset($entry['courseid'], $entry['status'])) {
                cli_problem("Advertencia: Linea " . ($lineno + 1) . " invalida en {$resumefile}, ignorada.");
                continue;
            }
            $previousstates[(int)$entry['courseid']] = (string)$entry['status'];
        }
    }

    if ($isexecute) {
        $resumefp = fopen($resumefile, 'ab');
        if ($resumefp === false) {
            cli_error("No se pudo abrir para escritura el archivo --resume-file: {$resumefile}", 2);
        }
    }
}

// -----------------------------------------------------------------------------
// 5. Filtrado determinista de cursos pendientes:
//    Orden exacto: (1) --exclude -> (2) --start-after-id -> (3) --resume-file -> (4) --limit
// -----------------------------------------------------------------------------
$pendingcourses = [];
$skippedexcluded = 0;
$skippedcursor = 0;
$skippedresumed = 0;
$skippedpreviouserrors = 0;

foreach ($allcourses as $course) {
    $cid = (int)$course->id;

    if (isset($excludeids[$cid])) {
        $skippedexcluded++;
        continue;
    }

    if ($startafterid > 0 && $cid <= $startafterid) {
        $skippedcursor++;
        continue;
    }

    if (isset($previousstates[$cid])) {
        $prevstatus = $previousstates[$cid];
        if ($prevstatus === 'ERROR' && !empty($options['retry-errors'])) {
            // Reintentar curso fallido explicitamente solicitado por el operador.
        } else {
            if ($prevstatus === 'ERROR') {
                $skippedpreviouserrors++;
            } else {
                $skippedresumed++;
            }
            continue;
        }
    }

    $pendingcourses[$cid] = $course;
    if ($limit > 0 && count($pendingcourses) >= $limit) {
        break;
    }
}

// -----------------------------------------------------------------------------
// 6. Construccion del objeto base de opciones de reinicio (Moodle 5.x).
// -----------------------------------------------------------------------------
$unenrolroleids = resolve_unenrol_roles(
    (bool)$options['no-unenrol'],
    $options['role-shortnames'] !== null ? (string)$options['role-shortnames'] : null
);
$groupmode = !empty($options['delete-groups'])
    ? 'delete'
    : (!empty($options['keep-groups']) ? 'keep' : 'members');
$baseoptions = build_base_reset_options(
    $unenrolroleids,
    $resetstartdate,
    $resetenddate,
    !empty($options['reset-gradebook-items']),
    $groupmode
);

// Precargar archivos lib.php de modulos instalados una sola vez si se cargan defaults de modulos.
$loadmoddefaults = empty($options['no-mod-defaults']);
$installedmods = [];
if ($loadmoddefaults) {
    $installedmods = preload_module_reset_libs();
}

// -----------------------------------------------------------------------------
// 7. Encabezado y auditoria previa (especialmente detallada en --dry-run).
// -----------------------------------------------------------------------------
unm_verify_watermark_integrity();
$totalincategory = count($allcourses);
$totaltoprocess = count($pendingcourses);
$modebanner = $isdryrun ? 'SIMULACION (--dry-run)' : 'EJECUCION REAL (--execute)';

cli_heading("Reinicio masivo de cursos por categoria - Moodle 5.x [{$modebanner}]");
cli_writeln("Categoria raiz        : [{$category->id}] {$category->name} (path: {$category->path})");
if (!empty($selectedsubcatids)) {
    cli_writeln("Alcance seleccionado  : Subcategorias especificas -> IDs [" . implode(', ', $categoryids) . "]");
} else if (!empty($options['no-recursive'])) {
    cli_writeln("Alcance seleccionado  : Solo categoria raiz (sin subcategorias)");
} else {
    cli_writeln("Subcategorias totales : " . (count($categoryids) - 1) . " (total nodos: " . count($categoryids) . ")");
}
cli_writeln("Cursos en alcance     : {$totalincategory}");
cli_writeln("Cursos a procesar     : {$totaltoprocess}" . ($limit > 0 ? " (limitado a --limit={$limit})" : ''));
if ($skippedexcluded > 0 || $skippedcursor > 0 || $skippedresumed > 0 || $skippedpreviouserrors > 0) {
    cli_writeln(
        "Omitidos              : excluidos={$skippedexcluded}, cursor={$skippedcursor}, " .
        "ya_procesados={$skippedresumed}, errores_previos={$skippedpreviouserrors}"
    );
}
if ($skippedpreviouserrors > 0) {
    cli_problem(
        "Nota: Hay {$skippedpreviouserrors} curso(s) en estado ERROR en {$resumefile}. " .
        "Revise los logs y use --retry-errors si desea reintentarlos."
    );
}
cli_writeln("Zona horaria activa   : " . $sitetz->getName());
cli_writeln("Limite de memoria PHP : " . ini_get('memory_limit'));
cli_writeln("Defaults de modulos   : " . ($loadmoddefaults ? 'Activos (' . count($installedmods) . ' modulos detectados)' : 'Desactivados (--no-mod-defaults)'));
cli_writeln("Roles a desmatricular : " . (empty($unenrolroleids) ? 'Ninguno (--no-unenrol)' : 'IDs [' . implode(', ', $unenrolroleids) . ']'));
if ($groupmode === 'delete') {
    $groupmodelabel = 'Eliminar grupos y agrupamientos completos (--delete-groups)';
} elseif ($groupmode === 'keep') {
    $groupmodelabel = 'Conservar grupos, agrupamientos y miembros (--keep-groups)';
} else {
    $groupmodelabel = 'Vaciar miembros conservando estructura de grupos';
}
cli_writeln("Grupos/Agrupamientos  : {$groupmodelabel}");
$intmux = (getenv('TMUX') !== false && getenv('TMUX') !== '');
$inscreen = (getenv('STY') !== false && getenv('STY') !== '');
cli_writeln("Sesion persistente    : " . ($intmux ? 'tmux ACTIVO' : ($inscreen ? 'screen ACTIVO' : 'NO (terminal directa)')));
if ($isexecute && !$intmux && !$inscreen) {
    cli_problem(
        "Aviso: Ejecutando --execute fuera de tmux/screen. Para volumenes grandes (~900 cursos / 1,5 TB) " .
        "se recomienda relanzar con --tmux para evitar interrupciones por corte de SSH."
    );
}
cli_separator();

if ($totaltoprocess === 0) {
    cli_writeln("No hay cursos pendientes para procesar con los filtros indicados.");
    cleanup_handles($resumefp, $lockfp);
    exit(0);
}

// En modo --dry-run, mostrar objeto efectivo, diagnostico de metodos enrol y retencion trashdir.
if ($isdryrun) {
    cli_writeln("Objeto base de opciones de reinicio (\$baseoptions):");
    cli_writeln(json_encode($baseoptions, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    cli_separator();

    print_enrol_audit_warnings(array_keys($pendingcourses));

    $cleanupperiod = isset($CFG->filescleanupperiod) ? (int)$CFG->filescleanupperiod : 345600;
    $cleanupdays = round($cleanupperiod / 86400, 1);
    cli_writeln(
        "Retencion de moodledata/trashdir (\$CFG->filescleanupperiod): {$cleanupperiod} s (~{$cleanupdays} dias)."
    );
    cli_writeln(
        "Importante (~1,5 TB): reset_course_userdata() desvincula archivos en BD y los mueve a trashdir; " .
        "el espacio en disco se liberara cuando ejecute la tarea programada \\core\\task\\file_trash_cleanup_task " .
        "una vez vencido ese periodo."
    );
    // Verificar si existen tareas de reinicio asincrono pendientes (Moodle 5.2/5.3+ enableasyncresets).
    try {
        $asyncresets = $DB->count_records('task_adhoc', ['classname' => '\\core_course\\task\\reset_course']);
        if ($asyncresets > 0) {
            cli_problem(
                "Advertencia (Moodle 5.2/5.3+): Existen {$asyncresets} tarea(s) de reinicio asincrono " .
                "(\\core_course\\task\\reset_course) pendientes en {task_adhoc}. Drenelas o verifique antes de ejecutar."
            );
        }
    } catch (\Throwable $e) {
        // Ignorar si la tabla no esta accesible en simulacion.
    }
    cli_separator();
}

// -----------------------------------------------------------------------------
// 8. Bucle principal de reinicio con barra de progreso en consola y liberacion de RAM.
// -----------------------------------------------------------------------------
$globalstart = microtime(true);
$processed = 0;
$countok = 0;
$countwarn = 0;
$counterror = 0;
$resetcourseids = [];
$candidatecourseids = [];
$deepcleanenabled = empty($options['skip-deep-clean']);
$emptytrash = !empty($options['empty-trash']);
$consecutivedmlerrors = 0;
$maxconsecutivedmlerrors = 3;
$circuitbreakertriggered = false;

// Barra dinamica en una sola linea si STDOUT es TTY interactivo (y sin --plain-progress/--verbose).
// Cuando se redirige a archivo o pipe (ej. | tee -a log.txt), emite lineas limpias con barra ASCII.
$useinlinebar = empty($options['plain-progress'])
    && empty($options['verbose'])
    && function_exists('stream_isatty')
    && stream_isatty(STDOUT);

if ($useinlinebar) {
    render_progress_bar(0, $totaltoprocess, 0.0, 0, 'Iniciando...', 0.0, null, 'INIT', 0, 0, 0, true);
}

foreach ($pendingcourses as $course) {
    // Renovar explicitamente el tiempo limite por cada curso (defensa adicional contra timeouts).
    core_php_time_limit::raise(0);

    $processed++;
    $coursestart = microtime(true);
    $percent = ($processed / $totaltoprocess) * 100;
    $cid = (int)$course->id;
    $shortname = trim(preg_replace('/\s+/', ' ', (string)$course->shortname));

    // Mostrar curso en ejecucion dentro de la barra viva (util si un curso grande demora varios segundos).
    if ($useinlinebar && !$isdryrun) {
        $prevpercent = (($processed - 1) / $totaltoprocess) * 100;
        $preeta = $processed > 1
            ? ((microtime(true) - $globalstart) / ($processed - 1)) * ($totaltoprocess - ($processed - 1))
            : null;
        render_progress_bar(
            $processed - 1,
            $totaltoprocess,
            $prevpercent,
            $cid,
            $shortname,
            0.0,
            $preeta,
            'PROCESANDO',
            $countok,
            $countwarn,
            $counterror,
            true
        );
    }

    // Clonar siempre el objeto base: reset_course_userdata() muta $data->courseid,
    // $data->timeshift y acumula usuarios en $data->unenrolled.
    $data = clone $baseoptions;
    $data->id = $cid;
    $data->reset_start_date_old = (int)$course->startdate;
    $data->reset_end_date_old = (int)$course->enddate;

    // Fusionar defaults de modulos instalados para este curso (si no se desactivo con --no-mod-defaults).
    if ($loadmoddefaults) {
        apply_module_reset_defaults($data, $course, $installedmods);
    }

    // Guardia critica para fechas: evitar timeshift de ~56 anos si startdate === 0.
    $datewarnings = apply_safe_course_dates($data, $course);

    if ($isdryrun) {
        $elapsed = microtime(true) - $coursestart;
        $candidatecourseids[] = $cid;
        $warnflag = empty($datewarnings) ? 'DRY-RUN' : 'DRY-RUN(WARN)';
        if (!empty($datewarnings)) {
            $countwarn++;
            clear_progress_bar($useinlinebar);
            foreach ($datewarnings as $dw) {
                cli_problem("  [WARN][Curso {$cid}] {$dw}");
            }
        } else {
            $countok++;
        }
        render_progress_bar(
            $processed,
            $totaltoprocess,
            $percent,
            $cid,
            $shortname,
            $elapsed,
            0.0,
            $warnflag,
            $countok,
            $countwarn,
            $counterror,
            $useinlinebar
        );
        continue;
    }

    $coursestatus = 'OK';
    $errordetails = [];

    try {
        // Ejecutar reinicio oficial de Moodle 5.x.
        $statusitems = reset_course_userdata($data);
        $consecutivedmlerrors = 0;

        $moduleerrors = [];
        if (is_array($statusitems)) {
            foreach ($statusitems as $item) {
                $itemerror = $item['error'] ?? false;
                if ($itemerror !== false && $itemerror !== '' && $itemerror !== null) {
                    $comp = $item['component'] ?? 'desconocido';
                    $label = $item['item'] ?? '';
                    $moduleerrors[] = "{$comp} ({$label}): {$itemerror}";
                } else if (!empty($options['verbose'])) {
                    $comp = $item['component'] ?? '';
                    $label = $item['item'] ?? '';
                    cli_writeln("    [DETALLE][Curso {$cid}] {$comp} - {$label}: OK");
                }
            }
        }

        if (!empty($datewarnings) || !empty($moduleerrors)) {
            $coursestatus = 'WARN';
            $countwarn++;
            $resetcourseids[] = $cid;
            clear_progress_bar($useinlinebar);
            foreach ($datewarnings as $dw) {
                cli_problem("  [WARN][Curso {$cid}] {$dw}");
            }
            foreach ($moduleerrors as $me) {
                cli_problem("  [WARN][Curso {$cid}] {$me}");
            }
        } else {
            $countok++;
            $resetcourseids[] = $cid;
        }
    } catch (\dml_exception $e) {
        $coursestatus = 'ERROR';
        $counterror++;
        $consecutivedmlerrors++;
        $errordetails[] = get_class($e) . ': ' . $e->getMessage();
        clear_progress_bar($useinlinebar);
        cli_problem("  [ERROR BD][Curso {$cid} - {$shortname}] " . $e->getMessage());
        if (!empty($e->debuginfo)) {
            cli_problem("    Debug BD: " . $e->debuginfo);
        }
    } catch (\Throwable $e) {
        $coursestatus = 'ERROR';
        $counterror++;
        $consecutivedmlerrors = 0;
        $errordetails[] = get_class($e) . ': ' . $e->getMessage();
        clear_progress_bar($useinlinebar);
        cli_problem("  [ERROR][Curso {$cid} - {$shortname}] " . $e->getMessage());
    }

    // Registrar progreso inmediato en --resume-file (JSONL + fflush).
    if ($resumefp !== null) {
        $record = [
            'courseid' => $cid,
            'shortname' => $shortname,
            'status' => $coursestatus,
            'old_startdate' => (int)$course->startdate,
            'duration_s' => round(microtime(true) - $coursestart, 3),
            'timestamp' => gmdate('c'),
        ];
        if (!empty($errordetails)) {
            $record['errors'] = $errordetails;
        }
        fwrite($resumefp, json_encode($record, JSON_UNESCAPED_UNICODE) . PHP_EOL);
        fflush($resumefp);
    }

    // Liberacion agresiva de memoria en proceso (sin purgar caches compartidas de Redis/MUC).
    release_iteration_memory($cid);

    // Calcular ETA promedio acumulada y actualizar barra de progreso en consola.
    $courseduration = microtime(true) - $coursestart;
    $totalelapsed = microtime(true) - $globalstart;
    $avgpercourse = $totalelapsed / $processed;
    $remaining = $totaltoprocess - $processed;
    $eta = $avgpercourse * $remaining;

    render_progress_bar(
        $processed,
        $totaltoprocess,
        $percent,
        $cid,
        $shortname,
        $courseduration,
        $eta,
        $coursestatus,
        $countok,
        $countwarn,
        $counterror,
        $useinlinebar
    );

    // Circuit-breaker: detener ante fallos consecutivos de base de datos.
    if ($consecutivedmlerrors >= $maxconsecutivedmlerrors) {
        $circuitbreakertriggered = true;
        clear_progress_bar($useinlinebar);
        cli_problem(
            "CIRCUIT-BREAKER: Se detectaron {$consecutivedmlerrors} errores consecutivos de BD (dml_exception). " .
            "Se aborta la ejecucion para proteger el resto de los cursos."
        );
        break;
    }

    // Despachar senales POSIX exclusivamente entre cursos para no dejar ningun curso a medio reiniciar.
    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }
    if ($stoprequested) {
        clear_progress_bar($useinlinebar);
        cli_problem(
            "Senal POSIX ({$receivedsignal}) recibida. Detencion controlada completada tras finalizar el curso ID {$cid}."
        );
        break;
    }
}

// Preservar la linea final de la barra antes de imprimir el resumen.
finish_progress_bar($useinlinebar);

// -----------------------------------------------------------------------------
// 8b. Limpieza profunda v4.7 (residuales editpdf/editpdfplus, recyclebin, temp/backup).
// -----------------------------------------------------------------------------
$deepcleanstats = null;
if ($deepcleanenabled && !$circuitbreakertriggered && !$stoprequested) {
    $targetcids = $isdryrun ? $candidatecourseids : $resetcourseids;
    if (!empty($targetcids)) {
        cli_separator();
        cli_heading($isdryrun
            ? "Auditoria de limpieza profunda v4.7 [DRY-RUN]"
            : "Ejecutando limpieza profunda v4.7 [EJECUCION REAL]");
        $deepcleanstats = run_course_deep_cleanup($targetcids, $isdryrun, $emptytrash);
    }
}

// -----------------------------------------------------------------------------
// 9. Finalizacion del proceso y reporte resumen.
// -----------------------------------------------------------------------------
$totaltime = microtime(true) - $globalstart;
$peakrammb = round(memory_get_peak_usage(true) / 1048576, 1);

cli_separator();
cli_heading("Resumen final [{$modebanner}] [v4.7]");
cli_writeln("Cursos procesados     : {$processed} / {$totaltoprocess}");
cli_writeln("  - OK                : {$countok}");
cli_writeln("  - WARN (modulos)    : {$countwarn}");
cli_writeln("  - ERROR (fatales)   : {$counterror}");
if (is_array($deepcleanstats)) {
    cli_writeln("Limpieza profunda     : " . ($isdryrun ? 'AUDITORIA (sin borrado)' : 'COMPLETADA'));
    cli_writeln("  - Residuales editpdf/TPs : {$deepcleanstats['residual_files_count']} (" . format_bytes_human($deepcleanstats['residual_files_bytes']) . ")");
    cli_writeln("  - Temporales editpdf >24h: {$deepcleanstats['tmp_pdf_count']} (" . format_bytes_human($deepcleanstats['tmp_pdf_bytes']) . ")");
    cli_writeln("  - Papelera (recyclebin)  : {$deepcleanstats['recyclebin_count']} (" . format_bytes_human($deepcleanstats['recyclebin_bytes']) . ")");
    cli_writeln("  - temp/backup (>24h)     : {$deepcleanstats['temp_backup_items']} (" . format_bytes_human($deepcleanstats['temp_backup_bytes']) . ")");
    if ($deepcleanstats['file_errors'] > 0) {
        cli_writeln("  - Errores de limpieza    : {$deepcleanstats['file_errors']}");
    }
    if ($deepcleanstats['trashdir_bytes'] >= 0) {
        cli_writeln("  - Estado trashdir        : " . format_bytes_human($deepcleanstats['trashdir_bytes']));
    }
}
cli_writeln("Tiempo total          : " . format_duration($totaltime));
cli_writeln("Pico de memoria RAM   : {$peakrammb} MB");

if ($isexecute) {
    // Informar estado de la cola de tareas ad-hoc (p.ej. grade_regrade_final_grades generadas por el reinicio).
    try {
        $adhoctasks = $DB->count_records('task_adhoc');
        cli_writeln("Tareas ad-hoc en cola : {$adhoctasks} (ejecutar admin/cli/adhoc_task.php --execute si corresponde)");
    } catch (\Throwable $e) {
        cli_problem("No se pudo consultar la tabla task_adhoc: " . $e->getMessage());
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
 * Construye el objeto base de opciones de reinicio compatible con reset_course_userdata() en Moodle 5.x.
 *
 * Personalice las banderas de esta funcion segun las politicas institucionales antes de ejecutar.
 *
 * @param int[] $unenrolroleids IDs de roles a desmatricular.
 * @param int $resetstartdate Timestamp de nueva fecha de inicio (0 = no modificar).
 * @param int $resetenddate Timestamp de nueva fecha de fin (0 = no modificar).
 * @param bool $resetgradebookitems Si true elimina items/categorias; si false solo borra calificaciones.
 * @param string $groupmode 'members' (vacia miembros), 'delete' (elimina grupos/agrupamientos) o 'keep' (conserva todo).
 * @return stdClass
 */
function build_base_reset_options(
    array $unenrolroleids,
    int $resetstartdate,
    int $resetenddate,
    bool $resetgradebookitems,
    string $groupmode
): stdClass {
    $data = new stdClass();

    // --- 1. Opciones generales (verificadas en public/course/reset_form.php y lib/moodlelib.php) ---
    $data->reset_start_date = $resetstartdate;
    $data->reset_end_date = $resetenddate;
    $data->reset_events = 1;                 // Eliminar todos los eventos del calendario del curso.
    $data->reset_notes = 1;                  // Eliminar notas del curso.
    $data->reset_comments = 1;               // Eliminar comentarios.
    $data->reset_completion = 1;             // Eliminar datos de finalizacion de curso y actividades.
    $data->delete_blog_associations = 1;     // Eliminar asociaciones de blog (nombre exacto en Moodle 5.x).
    $data->reset_competency_ratings = 1;     // Eliminar valoraciones de competencias.

    // --- 2. Roles y matriculaciones ---
    $data->unenrol_users = $unenrolroleids;  // Array indexado de int (IDs de {role}).
    $data->reset_roles_local = 1;            // Eliminar asignaciones de roles locales en actividades/bloques.
    $data->reset_roles_overrides = 0;        // Mantener anulaciones de permisos configuradas por docentes (cambiar a 1 si desea borrarlas).

    // --- 3. Libro de calificaciones ---
    if ($resetgradebookitems) {
        $data->reset_gradebook_items = 1;
        $data->reset_gradebook_grades = 0;
    } else {
        $data->reset_gradebook_items = 0;
        $data->reset_gradebook_grades = 1;   // Eliminar todas las calificaciones conservando estructura de items.
    }

    // --- 4. Grupos y agrupamientos ---
    if ($groupmode === 'delete') {
        $data->reset_groups_remove = 1;
        $data->reset_groups_members = 0;
        $data->reset_groupings_remove = 1;
        $data->reset_groupings_members = 0;
    } else if ($groupmode === 'keep') {
        $data->reset_groups_remove = 0;
        $data->reset_groups_members = 0;
        $data->reset_groupings_remove = 0;
        $data->reset_groupings_members = 0;
    } else {
        $data->reset_groups_remove = 0;
        $data->reset_groups_members = 1;     // Vaciar miembros conservando la estructura de grupos.
        $data->reset_groupings_remove = 0;
        $data->reset_groupings_members = 0;
    }

    // --- 5. Overrides explicitos de modulos principales (Moodle 5.x) ---
    // Nota: Si no se pasa --no-mod-defaults, el resto de los modulos instalados (incluso plugins
    // de terceros) aportaran sus valores por defecto via {$modname}_reset_course_form_defaults($course)
    // sin sobrescribir las claves ya definidas aqui.
    $data->reset_assign_submissions = 1;     // mod_assign: eliminar todas las entregas y archivos subidos.
    $data->reset_assign_user_overrides = 1;  // mod_assign: eliminar excepciones de usuario.
    $data->reset_assign_group_overrides = 1; // mod_assign: eliminar excepciones de grupo.

    $data->reset_quiz_attempts = 1;          // mod_quiz: eliminar todos los intentos de cuestionarios.
    $data->reset_quiz_user_overrides = 1;    // mod_quiz: eliminar excepciones de usuario.
    $data->reset_quiz_group_overrides = 1;   // mod_quiz: eliminar excepciones de grupo.

    $data->reset_forum_all = 1;              // mod_forum: eliminar todos los mensajes de foros.
    $data->reset_forum_subscriptions = 1;    // mod_forum: eliminar suscripciones de usuarios.
    $data->reset_forum_digests = 1;          // mod_forum: eliminar preferencias de resumen.
    $data->reset_forum_track_prefs = 1;      // mod_forum: eliminar preferencias de rastreo.
    $data->reset_forum_ratings = 1;          // mod_forum: eliminar calificaciones de foros.

    return $data;
}

/**
 * Obtiene en orden jerarquico (DFS) la categoria raiz y todas sus subcategorias junto
 * con la cantidad de cursos directos en cada nodo.
 *
 * @param \core_course_category $rootcategory
 * @return array{root: array, total_courses: int, nodes: array[]}
 */
function fetch_category_subtree_with_counts(\core_course_category $rootcategory): array {
    global $DB;

    $catwhere = 'id = :catid OR ' . $DB->sql_like('path', ':catpath');
    $catparams = [
        'catid' => (int)$rootcategory->id,
        'catpath' => $DB->sql_like_escape($rootcategory->path) . '/%',
    ];
    $records = $DB->get_records_select(
        'course_categories',
        $catwhere,
        $catparams,
        'sortorder ASC, id ASC',
        'id, name, parent, depth, path, visible, sortorder'
    );

    $allids = array_map('intval', array_keys($records));
    $countsbycat = [];
    $totalcourses = 0;

    if (!empty($allids)) {
        [$insql, $inparams] = $DB->get_in_or_equal($allids, SQL_PARAMS_NAMED, 'cntcat');
        $countsql = "SELECT c.category, COUNT(c.id) AS coursecount
                       FROM {course} c
                      WHERE c.category {$insql}
                        AND c.id <> :siteid
                        AND c.format <> :siteformat
                   GROUP BY c.category";
        $countrows = $DB->get_records_sql($countsql, array_merge($inparams, [
            'siteid' => SITEID,
            'siteformat' => 'site',
        ]));
        foreach ($countrows as $row) {
            $cnt = (int)$row->coursecount;
            $countsbycat[(int)$row->category] = $cnt;
            $totalcourses += $cnt;
        }
    }

    // Construir indice padre -> hijos para recorrido pre-orden (DFS) limpio.
    $children = [];
    foreach ($records as $rec) {
        $pid = (int)$rec->parent;
        $children[$pid][] = $rec;
    }

    $rootid = (int)$rootcategory->id;
    $rootdepth = isset($records[$rootid]) ? (int)$records[$rootid]->depth : 0;
    $ordered = [];

    $walk = static function (int $nodeid) use (&$walk, &$ordered, $records, $children, $countsbycat, $rootdepth): void {
        if (!isset($records[$nodeid])) {
            return;
        }
        $rec = $records[$nodeid];
        $ordered[] = [
            'id' => (int)$rec->id,
            'name' => (string)$rec->name,
            'parent' => (int)$rec->parent,
            'depth' => (int)$rec->depth,
            'rel_depth' => max(0, (int)$rec->depth - $rootdepth),
            'path' => (string)$rec->path,
            'visible' => (int)$rec->visible,
            'direct_courses' => $countsbycat[(int)$rec->id] ?? 0,
        ];
        if (!empty($children[$nodeid])) {
            foreach ($children[$nodeid] as $child) {
                $walk((int)$child->id);
            }
        }
    };

    $walk($rootid);

    return [
        'root' => [
            'id' => (int)$rootcategory->id,
            'name' => (string)$rootcategory->name,
            'path' => (string)$rootcategory->path,
        ],
        'total_courses' => $totalcourses,
        'nodes' => $ordered,
    ];
}

/**
 * Resuelve los IDs de roles a desmatricular segun los parametros CLI.
 *
 * @param bool $nounenrol
 * @param string|null $roleshortnames
 * @return int[]
 */
function resolve_unenrol_roles(bool $nounenrol, ?string $roleshortnames): array {
    global $DB;

    if ($nounenrol) {
        return [];
    }

    if ($roleshortnames !== null && trim($roleshortnames) !== '') {
        $shortnames = [];
        foreach (explode(',', $roleshortnames) as $sn) {
            $sn = trim($sn);
            if ($sn !== '') {
                $shortnames[] = $sn;
            }
        }
        if (empty($shortnames)) {
            cli_error("El parametro --role-shortnames esta vacio.", 2);
        }

        $roles = $DB->get_records_list('role', 'shortname', $shortnames, '', 'id, shortname');
        $found = [];
        $ids = [];
        foreach ($roles as $role) {
            $found[$role->shortname] = true;
            $ids[] = (int)$role->id;
        }
        $missing = array_diff($shortnames, array_keys($found));
        if (!empty($missing)) {
            cli_error("Los siguientes roles en --role-shortnames no existen en {role}: " . implode(', ', $missing), 2);
        }
        return $ids;
    }

    // Comportamiento por defecto identico a course_reset_form::load_defaults().
    $studentroles = get_archetype_roles('student');
    if (empty($studentroles)) {
        cli_problem("Advertencia: No se encontraron roles con arquetipo 'student'. Ningun usuario sera desmatriculado.");
        return [];
    }

    return array_map('intval', array_keys($studentroles));
}

/**
 * Precarga los archivos mod/<modname>/lib.php que implementan *_reset_course_form_defaults().
 *
 * @return string[] Lista de nombres de modulos con funcion de defaults disponible.
 */
function preload_module_reset_libs(): array {
    global $CFG, $DB;

    $available = [];
    $allmods = $DB->get_records('modules', null, 'name ASC', 'id, name');
    foreach ($allmods as $mod) {
        $modname = $mod->name;
        $modfile = $CFG->dirroot . '/mod/' . $modname . '/lib.php';
        if (is_readable($modfile)) {
            require_once($modfile);
            if (function_exists($modname . '_reset_course_form_defaults')) {
                $available[] = $modname;
            }
        }
    }
    return $available;
}

/**
 * Aplica los defaults de reinicio de cada modulo instalado sin pisar las claves explicitas de $data.
 *
 * @param stdClass $data
 * @param stdClass $course
 * @param string[] $installedmods
 * @return void
 */
function apply_module_reset_defaults(stdClass $data, stdClass $course, array $installedmods): void {
    foreach ($installedmods as $modname) {
        $fn = $modname . '_reset_course_form_defaults';
        $moddefs = $fn($course);
        if (!is_array($moddefs)) {
            continue;
        }
        foreach ($moddefs as $key => $value) {
            // Respetar siempre las claves configuradas explicitamente en build_base_reset_options().
            if (!property_exists($data, $key)) {
                $data->{$key} = $value;
            }
        }
    }
}

/**
 * Valida y aplica de forma segura las fechas de inicio/fin sobre $data para evitar
 * corrupciones de timeshift (ej. curso con startdate = 0).
 *
 * @param stdClass $data
 * @param stdClass $course
 * @return string[] Advertencias generadas.
 */
function apply_safe_course_dates(stdClass $data, stdClass $course): array {
    $warnings = [];

    if (!empty($data->reset_start_date) && (int)$course->startdate <= 0) {
        // Evitar que Moodle calcule timeshift = reset_start_date - 0 (~56 anos al futuro).
        $data->reset_start_date = 0;
        $warnings[] = "Curso con startdate=0: se omitio --start-date para evitar un desplazamiento anomalo de fechas.";
    }

    // Validar coherencia final de fechas usando la funcion oficial de Moodle course_validate_dates().
    if (!empty($data->reset_start_date) || !empty($data->reset_end_date)) {
        $effective = [
            'startdate' => !empty($data->reset_start_date) ? (int)$data->reset_start_date : (int)$course->startdate,
            'enddate' => 0,
        ];
        if (!empty($data->reset_end_date)) {
            $effective['enddate'] = (int)$data->reset_end_date;
        } else if (!empty($data->reset_start_date) && (int)$course->enddate > 0) {
            $timeshift = (int)$data->reset_start_date - (int)$course->startdate;
            $effective['enddate'] = (int)$course->enddate + $timeshift;
        } else {
            $effective['enddate'] = (int)$course->enddate;
        }

        $dateerror = course_validate_dates($effective);
        if ($dateerror !== false) {
            $data->reset_start_date = 0;
            $data->reset_end_date = 0;
            $warnings[] = "Validacion de fechas fallida ('{$dateerror}'): se omitio el cambio de fechas para este curso.";
        }
    }

    return $warnings;
}

/**
 * Parsea una fecha YYYY-MM-DD en la zona horaria del servidor Moodle.
 *
 * @param string|null $rawdate
 * @param string $flagname
 * @param DateTimeZone $tz
 * @return int Timestamp Unix (0 si no se especifico).
 */
function parse_cli_date(?string $rawdate, string $flagname, DateTimeZone $tz): int {
    if ($rawdate === null || trim($rawdate) === '') {
        return 0;
    }
    $rawdate = trim($rawdate);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $rawdate, $tz);
    $errors = DateTimeImmutable::getLastErrors();
    if ($dt === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
        cli_error("Formato de fecha invalido en {$flagname}: '{$rawdate}'. Use formato estricto YYYY-MM-DD.", 2);
    }
    return $dt->getTimestamp();
}

/**
 * Audita metodos de matriculacion en los cursos objetivo para advertir sobre plugins que
 * reset_course_userdata() no puede desmatricular (cohort, meta, database, ldap, etc.).
 *
 * @param int[] $courseids
 * @return void
 */
function print_enrol_audit_warnings(array $courseids): void {
    global $DB;

    if (empty($courseids)) {
        return;
    }

    $plugins = enrol_get_plugins(true);
    $nonunenrollable = [];

    // Procesar en bloques de 500 para no exceder limites de parametros IN() en BD.
    foreach (array_chunk($courseids, 500) as $chunk) {
        [$insql, $inparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'cid');
        $sql = "SELECT e.id, e.enrol, e.courseid, e.status, COUNT(ue.id) AS enrolcount
                  FROM {enrol} e
                  JOIN {user_enrolments} ue ON ue.enrolid = e.id
                 WHERE e.courseid {$insql}
              GROUP BY e.id, e.enrol, e.courseid, e.status";
        $instances = $DB->get_records_sql($sql, $inparams);
        foreach ($instances as $inst) {
            if (!isset($plugins[$inst->enrol])) {
                continue;
            }
            $plugin = $plugins[$inst->enrol];
            if (!$plugin->allow_unenrol($inst)) {
                if (!isset($nonunenrollable[$inst->enrol])) {
                    $nonunenrollable[$inst->enrol] = ['courses' => 0, 'enrolments' => 0];
                }
                $nonunenrollable[$inst->enrol]['courses']++;
                $nonunenrollable[$inst->enrol]['enrolments'] += (int)$inst->enrolcount;
            }
        }
    }

    if (!empty($nonunenrollable)) {
        cli_problem("Advertencia de matriculaciones externas/sincronizadas detectadas:");
        foreach ($nonunenrollable as $enroltype => $stats) {
            cli_problem(
                "  - Plugin 'enrol_{$enroltype}': {$stats['enrolments']} matriculaciones en {$stats['courses']} instancias " .
                "(allow_unenrol=false; reset_course_userdata() NO desmatriculara a estos usuarios)."
            );
        }
        cli_separator();
    }
}

/**
 * Libera caches estaticas en memoria y descarga buffers de logstore tras cada curso.
 *
 * @param int $courseid
 * @return void
 */
function release_iteration_memory(int $courseid): void {
    // 1. Limpiar cache estatica local de modinfo sin tocar caches compartidas (Redis/Memcached).
    get_fast_modinfo($courseid, 0, true);

    // 2. Limpiar caches estaticas de accesslib y contextos en memoria del proceso CLI.
    accesslib_clear_all_caches(true);

    // 3. Vaciar buffer en memoria de logstore_standard hacia la BD para evitar crecimiento lineal de RAM.
    if (function_exists('get_log_manager')) {
        get_log_manager()->dispose();
    }

    // 4. Recolectar referencias circulares en PHP.
    gc_collect_cycles();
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
 * @param int $courseid
 * @param string $shortname
 * @param float $duration
 * @param float|null $eta
 * @param string $status
 * @param int $countok
 * @param int $countwarn
 * @param int $counterror
 * @param bool $useinlinebar
 * @return void
 */
function render_progress_bar(
    int $current,
    int $total,
    float $percent,
    int $courseid,
    string $shortname,
    float $duration,
    ?float $eta,
    string $status,
    int $countok,
    int $countwarn,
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
        $shortdisplay = safe_strimwidth($shortname, 22, '...');
        $line = sprintf(
            "\r\033[K%s %s %5.1f%% [%0{$width}d/%d] | OK:%d W:%d E:%d | ETA:%-10s | RAM:%5.1fMB | ID:%d (%s) %s",
            $spin,
            $bar,
            $percent,
            $current,
            $total,
            $countok,
            $countwarn,
            $counterror,
            $etastr,
            $rammb,
            $courseid,
            $shortdisplay,
            $status
        );
        fwrite(STDOUT, $line);
        fflush(STDOUT);
        return;
    }

    $shortdisplay = safe_strimwidth($shortname, 24, '...');
    $line = sprintf(
        "%s %5.1f%% [%0{$width}d/%d] | ID:%-6d | %-24s | %6.2fs | ETA:%-10s | RAM:%6.1fMB | %s",
        $bar,
        $percent,
        $current,
        $total,
        $courseid,
        $shortdisplay,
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
        $childargv[] = defined('UNM_PHAR_SUBCOMMAND') ? (string)UNM_PHAR_SUBCOMMAND : 'reset';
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
 * Mide el tamano total en bytes de un directorio local sin seguir symlinks.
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
 * Elimina recursivamente un archivo o directorio temporal dentro de moodledata/temp/backup.
 *
 * @param string $path
 * @return bool
 */
function remove_temp_path_recursive(string $path): bool {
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
            remove_temp_path_recursive($path . DIRECTORY_SEPARATOR . $item);
        }
    }
    return @rmdir($path);
}

/**
 * Limpieza profunda v4.7 post-reinicio de cursos via File API oficial de Moodle.
 *
 * Conserva intactos los recursos docentes (mod_resource, mod_folder, mod_label, etc.)
 * y purga unicamente artefactos residuales de entregas/editpdf/editpdfplus, papelera
 * de los cursos reiniciados, temporales PDF (>24h) y temp/backup huerfanos (>24h).
 *
 * @param int[] $courseids
 * @param bool $isdryrun
 * @param bool $emptytrash
 * @return array<string,int>
 */
function run_course_deep_cleanup(array $courseids, bool $isdryrun, bool $emptytrash): array {
    global $DB, $CFG;

    $stats = [
        'residual_files_count' => 0,
        'residual_files_bytes' => 0,
        'tmp_pdf_count' => 0,
        'tmp_pdf_bytes' => 0,
        'recyclebin_count' => 0,
        'recyclebin_bytes' => 0,
        'temp_backup_items' => 0,
        'temp_backup_bytes' => 0,
        'file_errors' => 0,
        'trashdir_bytes' => -1,
    ];

    $fs = $isdryrun ? null : get_file_storage();
    $residualcomponents = [
        'assignsubmission_file',
        'assignfeedback_editpdf',
        'assignfeedback_editpdfplus',
        'assignfeedback_file',
    ];
    $purgedcounter = 0;

    // 1) Residuales de entregas / editpdf / editpdfplus en contextos de modulos de los cursos reiniciados.
    $coursechunks = array_chunk(array_values(array_unique(array_map('intval', $courseids))), 200);
    foreach ($coursechunks as $cchunk) {
        if (empty($cchunk)) {
            continue;
        }
        [$cinsql, $cinparams] = $DB->get_in_or_equal($cchunk, SQL_PARAMS_NAMED, 'rc');

        // Contextos de modulos (CONTEXT_MODULE = 70) pertenecientes a los cursos reiniciados.
        $modctxids = $DB->get_fieldset_sql(
            "SELECT ctx.id
               FROM {context} ctx
               JOIN {course_modules} cm ON cm.id = ctx.instanceid
              WHERE ctx.contextlevel = :ctxmod
                AND cm.course {$cinsql}",
            array_merge(['ctxmod' => CONTEXT_MODULE], $cinparams)
        );

        foreach (array_chunk(array_map('intval', $modctxids), 500) as $ctxchunk) {
            [$ctxsql, $ctxparams] = $DB->get_in_or_equal($ctxchunk, SQL_PARAMS_NAMED, 'mx');
            [$compsql, $compparams] = $DB->get_in_or_equal($residualcomponents, SQL_PARAMS_NAMED, 'cp');
            $params = array_merge($ctxparams, $compparams);

            if ($isdryrun) {
                $row = $DB->get_record_sql(
                    "SELECT COUNT(id) AS cnt, COALESCE(SUM(filesize), 0) AS totalbytes
                       FROM {files}
                      WHERE filename <> '.'
                        AND contextid {$ctxsql}
                        AND component {$compsql}",
                    $params
                );
                if ($row) {
                    $stats['residual_files_count'] += (int)$row->cnt;
                    $stats['residual_files_bytes'] += (int)$row->totalbytes;
                }
            } else {
                $flastid = 0;
                while (true) {
                    core_php_time_limit::raise(0);
                    $fbatch = $DB->get_records_select(
                        'files',
                        "id > :flastid AND filename <> '.' AND contextid {$ctxsql} AND component {$compsql}",
                        array_merge($params, ['flastid' => $flastid]),
                        'id ASC',
                        'id, filesize',
                        0,
                        5000
                    );
                    if (empty($fbatch)) {
                        break;
                    }
                    foreach ($fbatch as $frec) {
                        $flastid = (int)$frec->id;
                        try {
                            $sf = $fs->get_file_by_id($flastid);
                            if ($sf) {
                                $sf->delete();
                                $stats['residual_files_count']++;
                                $stats['residual_files_bytes'] += (int)$frec->filesize;
                                $purgedcounter++;
                                if ($purgedcounter % 500 === 0) {
                                    cli_writeln("  [Limpieza profunda] Purgados {$purgedcounter} archivos residuales via File API...");
                                    gc_collect_cycles();
                                }
                            }
                        } catch (\Throwable $e) {
                            $stats['file_errors']++;
                            cli_problem("  [AVISO File API] No se pudo eliminar file ID {$frec->id}: " . $e->getMessage());
                        }
                    }
                }
            }
        }

        // 2) Papelera de reciclaje (tool_recyclebin) en contextos de los cursos reiniciados.
        $coursectxids = $DB->get_fieldset_sql(
            "SELECT id FROM {context} WHERE contextlevel = :ctxcourse AND instanceid {$cinsql}",
            array_merge(['ctxcourse' => CONTEXT_COURSE], $cinparams)
        );
        if (!empty($coursectxids)) {
            [$ccsql, $ccparams] = $DB->get_in_or_equal(array_map('intval', $coursectxids), SQL_PARAMS_NAMED, 'rb');
            if ($isdryrun) {
                $rbrow = $DB->get_record_sql(
                    "SELECT COUNT(id) AS cnt, COALESCE(SUM(filesize), 0) AS totalbytes
                       FROM {files}
                      WHERE filename <> '.'
                        AND component = 'tool_recyclebin'
                        AND contextid {$ccsql}",
                    $ccparams
                );
                if ($rbrow) {
                    $stats['recyclebin_count'] += (int)$rbrow->cnt;
                    $stats['recyclebin_bytes'] += (int)$rbrow->totalbytes;
                }
            } else {
                $rblastid = 0;
                while (true) {
                    core_php_time_limit::raise(0);
                    $rbbatch = $DB->get_records_select(
                        'files',
                        "id > :rblastid AND filename <> '.' AND component = 'tool_recyclebin' AND contextid {$ccsql}",
                        array_merge($ccparams, ['rblastid' => $rblastid]),
                        'id ASC',
                        'id, filesize',
                        0,
                        5000
                    );
                    if (empty($rbbatch)) {
                        break;
                    }
                    foreach ($rbbatch as $frec) {
                        $rblastid = (int)$frec->id;
                        try {
                            $sf = $fs->get_file_by_id($rblastid);
                            if ($sf) {
                                $sf->delete();
                                $stats['recyclebin_count']++;
                                $stats['recyclebin_bytes'] += (int)$frec->filesize;
                            }
                        } catch (\Throwable $e) {
                            $stats['file_errors']++;
                        }
                    }
                }
                // Limpiar registros huerfanos de la tabla de papelera de curso si existe.
                try {
                    if ($DB->get_manager()->table_exists('tool_recyclebin_course')) {
                        $DB->delete_records_select('tool_recyclebin_course', "courseid {$cinsql}", $cinparams);
                    }
                } catch (\Throwable $e) {
                    // No critico.
                }
            }
        }
    }

    // 3) Basura temporal global de conversion PDF (tmp_jpg_to_pdf y tmp_rotated_jpg > 24h).
    $cutoff24h = time() - 86400;
    $tmpareas = ['tmp_jpg_to_pdf', 'tmp_rotated_jpg'];
    [$tasql, $taparams] = $DB->get_in_or_equal($tmpareas, SQL_PARAMS_NAMED, 'ta');
    $taparams['cutoff24h'] = $cutoff24h;
    if ($isdryrun) {
        $trow = $DB->get_record_sql(
            "SELECT COUNT(id) AS cnt, COALESCE(SUM(filesize), 0) AS totalbytes
               FROM {files}
              WHERE filename <> '.'
                AND component = 'assignfeedback_editpdf'
                AND filearea {$tasql}
                AND timecreated < :cutoff24h",
            $taparams
        );
        if ($trow) {
            $stats['tmp_pdf_count'] = (int)$trow->cnt;
            $stats['tmp_pdf_bytes'] = (int)$trow->totalbytes;
        }
    } else {
        $tlastid = 0;
        while (true) {
            core_php_time_limit::raise(0);
            $tbatch = $DB->get_records_select(
                'files',
                "id > :tlastid AND filename <> '.' AND component = 'assignfeedback_editpdf' AND filearea {$tasql} AND timecreated < :cutoff24h",
                array_merge($taparams, ['tlastid' => $tlastid]),
                'id ASC',
                'id, filesize',
                0,
                5000
            );
            if (empty($tbatch)) {
                break;
            }
            foreach ($tbatch as $frec) {
                $tlastid = (int)$frec->id;
                try {
                    $sf = $fs->get_file_by_id($tlastid);
                    if ($sf) {
                        $sf->delete();
                        $stats['tmp_pdf_count']++;
                        $stats['tmp_pdf_bytes'] += (int)$frec->filesize;
                    }
                } catch (\Throwable $e) {
                    $stats['file_errors']++;
                }
            }
        }
    }

    // 4) Directorios/archivos huerfanos en moodledata/temp/backup (> 24h).
    $tempbackupdir = rtrim($CFG->dataroot, '/\\') . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR . 'backup';
    if (is_dir($tempbackupdir) && is_readable($tempbackupdir)) {
        $entries = @scandir($tempbackupdir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $full = $tempbackupdir . DIRECTORY_SEPARATOR . $entry;
                $mtime = @filemtime($full);
                if ($mtime === false || $mtime >= $cutoff24h) {
                    continue;
                }
                $bytes = is_dir($full) ? max(0, measure_directory_bytes($full)) : (int)@filesize($full);
                if ($isdryrun) {
                    $stats['temp_backup_items']++;
                    $stats['temp_backup_bytes'] += $bytes;
                } else {
                    if (remove_temp_path_recursive($full)) {
                        $stats['temp_backup_items']++;
                        $stats['temp_backup_bytes'] += $bytes;
                    } else {
                        $stats['file_errors']++;
                    }
                }
            }
        }
    }

    // 5) Aviso proactivo si el plugin redundante editpdfplus sigue activo generando duplicados.
    try {
        $editpdfplustask = $DB->get_record('task_scheduled', ['classname' => '\\assignfeedback_editpdfplus\\task\\convert_submissions']);
        if ($editpdfplustask && (int)$editpdfplustask->disabled === 0) {
            cli_problem(
                "ALERTA DE ESPACIO: La tarea programada \\assignfeedback_editpdfplus\\task\\convert_submissions " .
                "sigue ACTIVA y duplica cada entrega PDF junto al editpdf nativo. Deshabilitela o ejecute " .
                "upgrade_moodle.php --remove-obsolete-plugins."
            );
        }
    } catch (\Throwable $e) {
        // Ignorar si no existe.
    }

    // 6) Ejecutar limpieza oficial de trashdir si se solicito --empty-trash.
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
    return $stats;
}
