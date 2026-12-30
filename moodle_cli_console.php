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
 * Consola Interactiva CLI para Administracion de Moodle 5.x.
 *
 * Ubicacion recomendada en el servidor: <moodle_root>/admin/cli/moodle_cli_console.php
 *
 * Permite al administrador listar, buscar, consultar ayuda, validar sintaxis y ejecutar
 * de forma segura:
 *  - Los scripts personalizados desarrollados (reset_category_courses.php, delete_inactive_users.php)
 *    y cualquier script CLI nuevo agregado en admin/cli/ o admin/cli/custom/ (autodescubrimiento).
 *  - Los 31 scripts oficiales incluidos por defecto en Moodle 5.x (/admin/cli).
 *
 * Disenado sin dependencias externas y con aislamiento seguro:
 *  - No carga lib/setup.php en el proceso padre (funciona incluso en modo mantenimiento,
 *    pre-instalacion o actualizacion pendiente, sin conexiones BD ociosas).
 *  - Ejecuta cada herramienta mediante proc_open() en modo array (cero inyeccion de shell)
 *    heredando STDIN/STDOUT/STDERR nativamente (preserva barras de progreso TTY y prompts).
 *  - Proteccion anti-root, confirmacion explicita para scripts destructivos y log sanitizado.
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
    exit("Acceso denegado: este script solo puede ejecutarse desde la linea de comandos (CLI).\n");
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
// 1. Parseo de opciones propias de la consola (sin depender de clilib.php).
// -----------------------------------------------------------------------------
$consoleopts = parse_console_own_options($argv);

if ($consoleopts['help']) {
    print_console_help();
    exit(0);
}

// Guardia anti-root: ejecutar scripts de Moodle como root corrompe permisos en moodledata.
$euid = get_current_os_uid();
if ($euid === 0 && !$consoleopts['allow_root']) {
    fwrite(
        STDERR,
        "Seguridad: No ejecute la consola de Moodle como usuario 'root', ya que los scripts hijos " .
        "crearian caches/locks en moodledata inaccesibles para el servidor web.\n" .
        "Ejecutela con el usuario del servidor web:\n" .
        "  sudo -u www-data php admin/cli/moodle_cli_console.php\n" .
        "(o pase --allow-root solo si entiende los riesgos).\n"
    );
    exit(2);
}

// Si se solicito --tmux, relanzar la consola dentro de una sesion persistente de tmux.
if ($consoleopts['tmux'] || $consoleopts['tmux_session'] !== null || $consoleopts['tmux_detach']) {
    $sname = $consoleopts['tmux_session'] ?? ('moodle-console-' . date('Ymd-His'));
    relaunch_console_in_tmux($sname, $consoleopts['tmux_detach'], $argv);
}

// -----------------------------------------------------------------------------
// 2. Configuracion de entorno, deteccion de Moodle 5.x y rutas base.
// -----------------------------------------------------------------------------
$clidir = realpath(unm_script_base_dir(__DIR__));
if ($clidir === false) {
    fwrite(STDERR, "Error: No se pudo resolver la ruta del directorio actual (__DIR__).\n");
    exit(2);
}
$selfbasename = basename(__FILE__);

$usecolor = !$consoleopts['no_color'] && function_exists('stream_isatty') && stream_isatty(STDOUT);
$isinteractivestdin = function_exists('stream_isatty') && stream_isatty(STDIN);

// Activar pie de pantalla fijo institucional (se restaura automaticamente al lanzar scripts hijos o al salir).
unm_init_sticky_footer(!$consoleopts['no_color'], true);

$historyfile = resolve_history_file($consoleopts['history_file'], $euid);
$sessionhistory = [];

// Detectar contexto ligero de Moodle (ABORT_AFTER_CONFIG, sin conectar a BD en el padre).
$siteinfo = detect_moodle_environment($clidir);

// Construir catalogo inicial (scripts propios + 31 core Moodle 5.x + autodescubiertos).
$catalog = build_script_catalog($clidir, $selfbasename);

// -----------------------------------------------------------------------------
// 3. Bucle interactivo del menu principal.
// -----------------------------------------------------------------------------
while (true) {
    // Refrescar estado de mantenimiento en disco en cada redibujado (instantaneo, 0 queries BD).
    $siteinfo['cli_maintenance'] = detect_cli_maintenance($siteinfo['dataroot']);

    print_main_header($siteinfo, $catalog, $usecolor);
    print_categories_menu($catalog, $usecolor);

    $choice = prompt_line(
        colorize("Categoria [1-6], '/' buscar, 'a' todos, 't' tmux, 'r' recargar, 'h' historial, 'q' salir: ", 'cyan', $usecolor)
    );
    if ($choice === null) {
        // EOF (Ctrl+D) en menu principal -> salida limpia.
        fwrite(STDOUT, PHP_EOL . "Saliendo de la consola CLI de Moodle." . PHP_EOL);
        exit(0);
    }

    $choice = trim($choice);
    $lower = strtolower($choice);

    if ($lower === 'q' || $lower === 'salir' || $lower === 'exit' || $choice === '0') {
        fwrite(STDOUT, "Hasta luego." . PHP_EOL);
        exit(0);
    }

    if ($lower === 't') {
        manage_tmux_sessions_menu($usecolor);
        continue;
    }

    if ($lower === 'r') {
        $siteinfo = detect_moodle_environment($clidir);
        $catalog = build_script_catalog($clidir, $selfbasename);
        fwrite(STDOUT, colorize("Catalogo recargado desde {$clidir}." . PHP_EOL, 'green', $usecolor));
        continue;
    }

    if ($lower === 'h') {
        show_session_history($sessionhistory, $historyfile, $usecolor);
        continue;
    }

    if ($lower === 'a') {
        $allscripts = flatten_catalog($catalog);
        browse_script_list("Todos los scripts disponibles", $allscripts, $clidir, $siteinfo, $historyfile, $sessionhistory, $usecolor);
        continue;
    }

    if ($choice === '/' || str_starts_with($choice, '/')) {
        $query = trim(substr($choice, 1));
        if ($query === '') {
            $query = prompt_line("Buscar por nombre o descripcion: ");
            if ($query === null) {
                continue;
            }
            $query = trim($query);
        }
        if ($query !== '') {
            $matches = search_catalog($catalog, $query);
            browse_script_list("Resultados de busqueda: \"{$query}\"", $matches, $clidir, $siteinfo, $historyfile, $sessionhistory, $usecolor);
        }
        continue;
    }

    if (ctype_digit($choice)) {
        $catindex = (int)$choice - 1;
        if (isset($catalog[$catindex])) {
            $cat = $catalog[$catindex];
            browse_script_list($cat['title'], $cat['scripts'], $clidir, $siteinfo, $historyfile, $sessionhistory, $usecolor);
            continue;
        }
    }

    fwrite(STDOUT, colorize("Opcion no reconocida: '{$choice}'. Intente nuevamente." . PHP_EOL, 'yellow', $usecolor));
}

// =============================================================================
// Navegacion de listas y submenus de ejecucion.
// =============================================================================

/**
 * Muestra una lista numerada de scripts y permite seleccionar uno para operar sobre el.
 *
 * @param string $title
 * @param array $scripts
 * @param string $clidir
 * @param array $siteinfo
 * @param string|null $historyfile
 * @param array $sessionhistory
 * @param bool $usecolor
 * @return void
 */
function browse_script_list(
    string $title,
    array $scripts,
    string $clidir,
    array $siteinfo,
    ?string $historyfile,
    array &$sessionhistory,
    bool $usecolor
): void {
    while (true) {
        fwrite(STDOUT, PHP_EOL);
        fwrite(STDOUT, colorize("=== {$title} (" . count($scripts) . ") ===", 'bold', $usecolor) . PHP_EOL);

        if (empty($scripts)) {
            fwrite(STDOUT, colorize("No se encontraron scripts en esta vista.", 'yellow', $usecolor) . PHP_EOL);
            return;
        }

        foreach ($scripts as $idx => $script) {
            $num = $idx + 1;
            $statusbadge = $script['exists']
                ? colorize('[OK]   ', 'green', $usecolor)
                : colorize('[FALTA]', 'red', $usecolor);
            $riskbadge = format_risk_badge($script['risk'], $usecolor);
            $tag = !empty($script['autodiscovered']) ? colorize(' (auto)', 'magenta', $usecolor) : '';
            $rel = $script['relpath'];
            $desc = safe_strimwidth($script['description'], 68, '...');

            fwrite(
                STDOUT,
                sprintf("  %2d) %s %s %-36s%s\n      %s\n", $num, $statusbadge, $riskbadge, $rel, $tag, $desc)
            );
        }

        $sel = prompt_line(
            colorize("Numero de script [1-" . count($scripts) . "] o '0'/Enter para volver: ", 'cyan', $usecolor)
        );
        if ($sel === null) {
            return;
        }
        $sel = trim($sel);
        if ($sel === '' || $sel === '0' || strtolower($sel) === 'b') {
            return;
        }

        if (ctype_digit($sel)) {
            $index = (int)$sel - 1;
            if (isset($scripts[$index])) {
                handle_script_submenu($scripts[$index], $clidir, $siteinfo, $historyfile, $sessionhistory, $usecolor);
                continue;
            }
        }

        fwrite(STDOUT, colorize("Seleccion invalida: '{$sel}'." . PHP_EOL, 'yellow', $usecolor));
    }
}

/**
 * Submenu de acciones para un script especifico.
 *
 * @param array $script
 * @param string $clidir
 * @param array $siteinfo
 * @param string|null $historyfile
 * @param array $sessionhistory
 * @param bool $usecolor
 * @return void
 */
function handle_script_submenu(
    array $script,
    string $clidir,
    array $siteinfo,
    ?string $historyfile,
    array &$sessionhistory,
    bool $usecolor
): void {
    while (true) {
        fwrite(STDOUT, PHP_EOL);
        fwrite(STDOUT, str_repeat('-', 79) . PHP_EOL);
        fwrite(STDOUT, colorize("Script      : ", 'bold', $usecolor) . $script['relpath'] . PHP_EOL);
        fwrite(STDOUT, colorize("Descripcion : ", 'bold', $usecolor) . $script['description'] . PHP_EOL);
        fwrite(STDOUT, colorize("Riesgo      : ", 'bold', $usecolor) . format_risk_badge($script['risk'], $usecolor) . PHP_EOL);
        fwrite(
            STDOUT,
            colorize("Estado      : ", 'bold', $usecolor) .
            ($script['exists'] ? colorize("Instalado ({$script['abspath']})", 'green', $usecolor) : colorize("NO INSTALADO en {$script['abspath']}", 'red', $usecolor)) .
            PHP_EOL
        );
        fwrite(STDOUT, str_repeat('-', 79) . PHP_EOL);

        if (!$script['exists']) {
            fwrite(
                STDOUT,
                colorize(
                    "Este script no se encuentra aun en {$script['abspath']}.\n" .
                    "Copielo alli con permisos del usuario web y presione 'r' en el menu principal para recargar.\n",
                    'yellow',
                    $usecolor
                )
            );
            prompt_line("Presione Enter para volver...");
            return;
        }

        $haswizard = in_array(
            $script['relpath'],
            ['reset_category_courses.php', 'delete_inactive_users.php', 'anonymize_users.php', 'upgrade_moodle.php', 'maintain_server_storage.php'],
            true
        );

        fwrite(STDOUT, "  1) Ver ayuda del script (--help)\n");
        if ($haswizard) {
            fwrite(STDOUT, colorize("  2) Ejecutar con asistente guiado interactivo (recomendado)\n", 'green', $usecolor));
        } else {
            fwrite(STDOUT, "  2) Ejecutar sin parametros\n");
        }
        fwrite(STDOUT, "  3) Ejecutar pasando parametros manuales\n");
        if ($haswizard) {
            fwrite(STDOUT, colorize("  4) Ejecutar con asistente guiado directamente en sesion tmux\n", 'cyan', $usecolor));
        } else {
            fwrite(STDOUT, colorize("  4) Ejecutar en sesion tmux dedicada (persistente / segundo plano)\n", 'cyan', $usecolor));
        }
        fwrite(STDOUT, "  5) Validar sintaxis PHP basica (php -l)\n");
        fwrite(STDOUT, "  6) Ver comentario/encabezado PHPDoc del archivo\n");
        fwrite(STDOUT, "  0) Volver\n");

        $action = prompt_line(colorize("Elija una accion [0-6]: ", 'cyan', $usecolor));
        if ($action === null) {
            return;
        }
        $action = trim($action);

        if ($action === '' || $action === '0') {
            return;
        }

        if ($action === '1') {
            execute_cli_script($script, ['--help'], null, $clidir, $historyfile, $sessionhistory, $usecolor, false);
            prompt_line(PHP_EOL . "Presione Enter para continuar...");
            continue;
        }

        if ($action === '2') {
            if ($script['relpath'] === 'reset_category_courses.php') {
                run_wizard_reset_category($script, $clidir, $historyfile, $sessionhistory, $usecolor);
            } else if ($script['relpath'] === 'delete_inactive_users.php') {
                run_wizard_delete_inactive_users($script, $clidir, $historyfile, $sessionhistory, $usecolor);
            } else if ($script['relpath'] === 'anonymize_users.php') {
                run_wizard_anonymize_users($script, $clidir, $historyfile, $sessionhistory, $usecolor);
            } else if ($script['relpath'] === 'upgrade_moodle.php') {
                run_wizard_upgrade_moodle($script, $clidir, $historyfile, $sessionhistory, $usecolor);
            } else if ($script['relpath'] === 'maintain_server_storage.php') {
                run_wizard_maintain_server_storage($script, $clidir, $historyfile, $sessionhistory, $usecolor);
            } else {
                execute_cli_script($script, [], null, $clidir, $historyfile, $sessionhistory, $usecolor, true);
            }
            prompt_line(PHP_EOL . "Presione Enter para continuar...");
            continue;
        }

        if ($action === '3') {
            $rawargs = prompt_line("Ingrese parametros del script (ej. --dry-run --limit=50) [vacio = cancelar]: ");
            if ($rawargs === null || trim($rawargs) === '') {
                continue;
            }
            [$tokens, $parseerr] = tokenize_cli_args($rawargs);
            if ($parseerr !== null) {
                fwrite(STDOUT, colorize("Error al parsear parametros: {$parseerr}" . PHP_EOL, 'red', $usecolor));
                continue;
            }
            $memlimit = prompt_memory_limit($usecolor);
            if ($memlimit === false) {
                continue;
            }
            execute_cli_script($script, $tokens, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor, true);
            prompt_line(PHP_EOL . "Presione Enter para continuar...");
            continue;
        }

        if ($action === '4') {
            if ($script['relpath'] === 'reset_category_courses.php') {
                run_wizard_reset_category($script, $clidir, $historyfile, $sessionhistory, $usecolor, true);
                prompt_line(PHP_EOL . "Presione Enter para continuar...");
                continue;
            }
            if ($script['relpath'] === 'delete_inactive_users.php') {
                run_wizard_delete_inactive_users($script, $clidir, $historyfile, $sessionhistory, $usecolor, true);
                prompt_line(PHP_EOL . "Presione Enter para continuar...");
                continue;
            }
            if ($script['relpath'] === 'anonymize_users.php') {
                run_wizard_anonymize_users($script, $clidir, $historyfile, $sessionhistory, $usecolor, true);
                prompt_line(PHP_EOL . "Presione Enter para continuar...");
                continue;
            }
            if ($script['relpath'] === 'upgrade_moodle.php') {
                run_wizard_upgrade_moodle($script, $clidir, $historyfile, $sessionhistory, $usecolor, true);
                prompt_line(PHP_EOL . "Presione Enter para continuar...");
                continue;
            }
            if ($script['relpath'] === 'maintain_server_storage.php') {
                run_wizard_maintain_server_storage($script, $clidir, $historyfile, $sessionhistory, $usecolor, true);
                prompt_line(PHP_EOL . "Presione Enter para continuar...");
                continue;
            }

            $rawargs = prompt_line("Parametros del script para ejecutar en tmux (Enter = sin parametros): ");
            if ($rawargs === null) {
                continue;
            }
            $tokens = [];
            if (trim($rawargs) !== '') {
                [$tokens, $parseerr] = tokenize_cli_args($rawargs);
                if ($parseerr !== null) {
                    fwrite(STDOUT, colorize("Error al parsear parametros: {$parseerr}" . PHP_EOL, 'red', $usecolor));
                    continue;
                }
            }
            $memlimit = prompt_memory_limit($usecolor, '2G');
            if ($memlimit === false) {
                continue;
            }
            launch_script_in_tmux_interactive($script, $tokens, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
            prompt_line(PHP_EOL . "Presione Enter para continuar...");
            continue;
        }

        if ($action === '5') {
            run_php_lint($script, $clidir, $usecolor);
            prompt_line(PHP_EOL . "Presione Enter para continuar...");
            continue;
        }

        if ($action === '6') {
            show_file_docblock($script['abspath'], $usecolor);
            prompt_line(PHP_EOL . "Presione Enter para continuar...");
            continue;
        }

        fwrite(STDOUT, colorize("Accion invalida: '{$action}'." . PHP_EOL, 'yellow', $usecolor));
    }
}

// =============================================================================
// Asistentes guiados para los scripts institucionales desarrollados.
// =============================================================================

/**
 * Asistente guiado para reset_category_courses.php.
 *
 * @param array $script
 * @param string $clidir
 * @param string|null $historyfile
 * @param array $sessionhistory
 * @param bool $usecolor
 * @return void
 */
function run_wizard_reset_category(
    array $script,
    string $clidir,
    ?string $historyfile,
    array &$sessionhistory,
    bool $usecolor,
    bool $forcetmux = false
): void {
    fwrite(STDOUT, PHP_EOL . colorize("--- Asistente: Reinicio masivo de cursos por categoria ---", 'bold', $usecolor) . PHP_EOL);

    // 1. Solicitar ID de la categoria raiz.
    $catidraw = prompt_line("ID de la categoria raiz (--categoryid, entero > 0): ");
    if ($catidraw === null || !ctype_digit(trim($catidraw)) || (int)trim($catidraw) <= 0) {
        fwrite(STDOUT, colorize("Cancelado: se requiere un ID de categoria numerico positivo." . PHP_EOL, 'yellow', $usecolor));
        return;
    }
    $catid = (int)trim($catidraw);
    $args = ['--categoryid=' . $catid];

    // 2. Consultar arbol real de la categoria y subcategorias en Moodle (subproceso rapido aislado).
    fwrite(STDOUT, "Consultando categoria {$catid} y sus subcategorias en Moodle..." . PHP_EOL);
    [$subtreedata, $queryerr] = query_category_subcategories_json($script, $catid, $clidir);
    if ($queryerr !== null || $subtreedata === null) {
        fwrite(STDOUT, colorize("Error al consultar la categoria {$catid}: {$queryerr}" . PHP_EOL, 'red', $usecolor));
        return;
    }

    $root = $subtreedata['root'] ?? ['id' => $catid, 'name' => ''];
    $nodes = $subtreedata['nodes'] ?? [];
    $totalcourses = (int)($subtreedata['total_courses'] ?? 0);
    $subcatcount = max(0, count($nodes) - 1);

    fwrite(
        STDOUT,
        colorize(
            "Categoria encontrada: [{$root['id']}] {$root['name']} ({$subcatcount} subcategoria(s), {$totalcourses} curso(s) en total)" . PHP_EOL,
            'green',
            $usecolor
        )
    );

    // 3. Preguntar si desea reiniciar TODO (categoria + subcategorias) o seleccionar subcategorias.
    if ($subcatcount > 0) {
        $resetall = prompt_line("Desea reiniciar TODO (la categoria raiz y todas sus subcategorias)? [S/n]: ");
        if ($resetall === null) {
            return;
        }
        $resetallval = strtolower(trim($resetall));
        if (in_array($resetallval, ['n', 'no'], true)) {
            fwrite(STDOUT, PHP_EOL . colorize("Listado de categorias/subcategorias disponibles:", 'bold', $usecolor) . PHP_EOL);
            foreach ($nodes as $idx => $node) {
                $num = $idx + 1;
                $reldepth = (int)($node['rel_depth'] ?? 0);
                $prefix = str_repeat('  ', $reldepth) . ($reldepth > 0 ? '└─ ' : '');
                $vis = !empty($node['visible']) ? '' : ' [oculta]';
                $dc = (int)($node['direct_courses'] ?? 0);
                fwrite(
                    STDOUT,
                    sprintf("  %2d) %s[ID: %d] %s%s (cursos directos: %d)\n", $num, $prefix, $node['id'], $node['name'], $vis, $dc)
                );
            }

            $pickraw = prompt_line(
                colorize("Seleccione los numeros a reiniciar separados por coma (ej. 2,3,5) [vacio = cancelar]: ", 'cyan', $usecolor)
            );
            if ($pickraw === null || trim($pickraw) === '') {
                fwrite(STDOUT, colorize("Cancelado: no se selecciono ninguna subcategoria." . PHP_EOL, 'yellow', $usecolor));
                return;
            }

            $selectedids = [];
            $selectedcourses = 0;
            foreach (explode(',', $pickraw) as $token) {
                $token = trim($token);
                if ($token === '' || !ctype_digit($token) || !isset($nodes[(int)$token - 1])) {
                    fwrite(STDOUT, colorize("Cancelado: seleccion invalida '{$token}'." . PHP_EOL, 'yellow', $usecolor));
                    return;
                }
                $chosen = $nodes[(int)$token - 1];
                $cid = (int)$chosen['id'];
                if (!isset($selectedids[$cid])) {
                    $selectedids[$cid] = $cid;
                    $selectedcourses += (int)($chosen['direct_courses'] ?? 0);
                }
            }

            $args[] = '--subcategoryids=' . implode(',', array_values($selectedids));
            fwrite(
                STDOUT,
                colorize(
                    "Seleccionadas " . count($selectedids) . " categoria(s) ({$selectedcourses} cursos): IDs [" . implode(', ', array_values($selectedids)) . "]" . PHP_EOL,
                    'green',
                    $usecolor
                )
            );
        }
    }

    $mode = prompt_line("Modo: [1] Simulacion (--dry-run) [defecto]  |  [2] Ejecucion real (--execute): ");
    if ($mode === null) {
        return;
    }
    if (trim($mode) === '2') {
        $args[] = '--execute';
    } else {
        $args[] = '--dry-run';
    }

    $startdate = prompt_line("Nueva fecha de inicio YYYY-MM-DD (Enter para no modificar fechas): ");
    if ($startdate === null) {
        return;
    }
    if (trim($startdate) !== '') {
        $args[] = '--start-date=' . trim($startdate);
    }

    // 4. Consultar eliminacion de usuarios matriculados y de grupos/agrupamientos.
    $delusers = prompt_line("Desea eliminar (desmatricular) a los usuarios matriculados? [S/n]: ");
    if ($delusers === null) {
        return;
    }
    if (in_array(strtolower(trim($delusers)), ['n', 'no'], true)) {
        $args[] = '--no-unenrol';
    }

    fwrite(STDOUT, "Desea eliminar grupos y agrupamientos?\n");
    fwrite(STDOUT, "  [1] Solo vaciar miembros (conservar estructura de grupos/agrupamientos) [defecto]\n");
    fwrite(STDOUT, "  [2] Si, eliminar grupos y agrupamientos completos (--delete-groups)\n");
    fwrite(STDOUT, "  [3] No, conservar grupos, agrupamientos y todos sus miembros (--keep-groups)\n");
    $grpopt = prompt_line("Elija una opcion [1-3] (Enter = 1): ");
    if ($grpopt === null) {
        return;
    }
    $grpopt = trim($grpopt);
    if ($grpopt === '2') {
        $args[] = '--delete-groups';
    } else if ($grpopt === '3') {
        $args[] = '--keep-groups';
    } else if ($grpopt !== '' && $grpopt !== '1') {
        fwrite(STDOUT, colorize("Cancelado: opcion de grupos invalida ('{$grpopt}')." . PHP_EOL, 'yellow', $usecolor));
        return;
    }

    $limit = prompt_line("Limite de cursos por lote (--limit, ej. 50; Enter = todos): ");
    if ($limit === null) {
        return;
    }
    if (trim($limit) !== '') {
        if (!ctype_digit(trim($limit))) {
            fwrite(STDOUT, colorize("Cancelado: --limit debe ser numerico." . PHP_EOL, 'yellow', $usecolor));
            return;
        }
        $args[] = '--limit=' . (int)trim($limit);
    }

    $resumefile = prompt_line("Archivo de reanudacion (--resume-file, ej. /var/tmp/reset_cat.jsonl; Enter = ninguno): ");
    if ($resumefile === null) {
        return;
    }
    if (trim($resumefile) !== '') {
        $args[] = '--resume-file=' . trim($resumefile);
    }

    $deepresp = prompt_line("Ejecutar limpieza profunda v4.8 (residuales editpdf/editpdfplus, recyclebin, temp/backup >24h)? [S/n]: ");
    if ($deepresp === null) {
        return;
    }
    if (in_array(strtolower(trim($deepresp)), ['n', 'no'], true)) {
        $args[] = '--skip-deep-clean';
    } else {
        $trashresp = prompt_line("Ejecutar tambien file_trash_cleanup_task (--empty-trash) al finalizar? [s/N]: ");
        if ($trashresp === null) {
            return;
        }
        if (in_array(strtolower(trim($trashresp)), ['s', 'si', 'y', 'yes'], true)) {
            $args[] = '--empty-trash';
        }
    }

    $memlimit = prompt_memory_limit($usecolor, '2G');
    if ($memlimit === false) {
        return;
    }

    if ($forcetmux) {
        launch_script_in_tmux_interactive($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
        return;
    }

    $wanttmux = prompt_use_tmux_for_wizard(in_array('--execute', $args, true), $usecolor);
    if ($wanttmux === null) {
        return;
    }
    if ($wanttmux) {
        launch_script_in_tmux_interactive($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
        return;
    }

    execute_cli_script($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor, true);
}

/**
 * Consulta en vivo la estructura de categoria y subcategorias ejecutando reset_category_courses.php
 * con --list-subcategories --json en un subproceso breve aislado.
 *
 * @param array $script
 * @param int $catid
 * @param string $clidir
 * @return array{0: array|null, 1: string|null} [data, error]
 */
function query_category_subcategories_json(array $script, int $catid, string $clidir): array {
    $inv = resolve_script_invocation($script, $clidir);
    if ($inv === null) {
        return [null, "Ruta de script invalida: {$script['abspath']}"];
    }

    $cmd = array_merge([PHP_BINARY], $inv['cmd'], ['--categoryid=' . $catid, '--list-subcategories', '--json']);
    $pipes = [];
    $workdir = is_dir(dirname($clidir, 2)) ? dirname($clidir, 2) : $clidir;
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workdir);
    if (!is_resource($proc)) {
        return [null, 'No se pudo iniciar subproceso PHP para consultar subcategorias.'];
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $open = [1 => $pipes[1], 2 => $pipes[2]];
    $istty = function_exists('stream_isatty') && @stream_isatty(STDOUT);
    $frames = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];
    $fidx = 0;
    $t0 = microtime(true);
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
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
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
        if ($istty) {
            $elapsed = max(0, (int)floor(microtime(true) - $t0));
            $tstr = sprintf('%02d:%02d', intdiv($elapsed, 60), $elapsed % 60);
            fwrite(STDOUT, "\r\033[K  Consultando subcategorias en Moodle... {$frames[$fidx]} {$tstr}");
            fflush(STDOUT);
            $fidx = ($fidx + 1) % count($frames);
        }
    }
    if ($istty) {
        fwrite(STDOUT, "\r\033[K");
        fflush(STDOUT);
    }
    $code = proc_close($proc);

    if ($code !== 0) {
        $msg = trim((string)$stderr) !== '' ? trim((string)$stderr) : trim((string)$stdout);
        return [null, $msg !== '' ? $msg : "El subproceso finalizo con codigo {$code}."];
    }

    // Extraer el ultimo bloque JSON valido por si Moodle emitio algun aviso previo en stdout.
    $stdout = trim((string)$stdout);
    $decoded = json_decode($stdout, true);
    if (!is_array($decoded) || !isset($decoded['nodes'])) {
        $lines = preg_split('/\R/', $stdout);
        if (is_array($lines)) {
            for ($i = count($lines) - 1; $i >= 0; $i--) {
                $try = json_decode(trim($lines[$i]), true);
                if (is_array($try) && isset($try['nodes'])) {
                    $decoded = $try;
                    break;
                }
            }
        }
    }

    if (!is_array($decoded) || !isset($decoded['nodes'])) {
        return [null, 'Respuesta JSON invalida al listar subcategorias.'];
    }

    return [$decoded, null];
}

/**
 * Asistente guiado para delete_inactive_users.php.
 *
 * @param array $script
 * @param string $clidir
 * @param string|null $historyfile
 * @param array $sessionhistory
 * @param bool $usecolor
 * @param bool $forcetmux
 * @return void
 */
function run_wizard_delete_inactive_users(
    array $script,
    string $clidir,
    ?string $historyfile,
    array &$sessionhistory,
    bool $usecolor,
    bool $forcetmux = false
): void {
    fwrite(STDOUT, PHP_EOL . colorize("--- Asistente: Eliminacion de usuarios inactivos (sin Gestor sistema) ---", 'bold', $usecolor) . PHP_EOL);

    $args = [];

    $mode = prompt_line("Modo: [1] Simulacion (--dry-run) [defecto]  |  [2] Ejecucion real (--execute): ");
    if ($mode === null) {
        return;
    }
    if (trim($mode) === '2') {
        $args[] = '--execute';
    } else {
        $args[] = '--dry-run';
    }

    fwrite(STDOUT, "Criterio de seleccion de usuarios:\n");
    fwrite(STDOUT, "  [1] Inactivos sin ingresar desde antes de la fecha de corte [defecto]\n");
    fwrite(STDOUT, "  [2] Inactivos + usuarios que NUNCA ingresaron creados antes del corte (--include-never-logged-in)\n");
    fwrite(STDOUT, "  [3] SOLO usuarios que NUNCA ingresaron creados antes del corte (--only-never-logged-in)\n");
    fwrite(STDOUT, "  [4] TODOS los usuarios que NUNCA ingresaron, sin fecha de corte (--all-never-logged-in)\n");
    $selmode = prompt_line("Elija criterio [1-4] (Enter = 1): ");
    if ($selmode === null) {
        return;
    }
    $selmode = trim($selmode);
    if ($selmode === '') {
        $selmode = '1';
    }
    if (!in_array($selmode, ['1', '2', '3', '4'], true)) {
        fwrite(STDOUT, colorize("Cancelado: criterio de seleccion invalido ('{$selmode}')." . PHP_EOL, 'yellow', $usecolor));
        return;
    }

    if ($selmode === '4') {
        $args[] = '--all-never-logged-in';
    } else {
        $cutofflabel = ($selmode === '3') ? 'Antiguedad minima de creacion (fecha de corte):' : 'Tiempo minimo de inactividad (fecha de corte):';
        fwrite(STDOUT, $cutofflabel . "\n");
        fwrite(STDOUT, "  [1] Anos   (defecto: 2 anos)\n");
        fwrite(STDOUT, "  [2] Meses  (ej. 18 meses)\n");
        fwrite(STDOUT, "  [3] Dias   (ej. 730 dias)\n");
        fwrite(STDOUT, "  [4] Fecha de corte exacta (YYYY-MM-DD)\n");
        $unit = prompt_line("Elija unidad [1-4] (Enter = 2 anos): ");
        if ($unit === null) {
            return;
        }
        $unit = trim($unit);
        if ($unit === '' || $unit === '1') {
            $val = prompt_line("Cantidad de anos (Enter = 2): ");
            if ($val === null) {
                return;
            }
            $val = trim($val);
            if ($val !== '') {
                if (!ctype_digit($val) || (int)$val <= 0) {
                    fwrite(STDOUT, colorize("Cancelado: la cantidad de anos debe ser un entero positivo." . PHP_EOL, 'yellow', $usecolor));
                    return;
                }
                $args[] = '--years=' . (int)$val;
            } else {
                $args[] = '--years=2';
            }
        } else if ($unit === '2') {
            $val = prompt_line("Cantidad de meses (ej. 18): ");
            if ($val === null || !ctype_digit(trim($val)) || (int)trim($val) <= 0) {
                fwrite(STDOUT, colorize("Cancelado: la cantidad de meses debe ser un entero positivo." . PHP_EOL, 'yellow', $usecolor));
                return;
            }
            $args[] = '--months=' . (int)trim($val);
        } else if ($unit === '3') {
            $val = prompt_line("Cantidad de dias (ej. 730): ");
            if ($val === null || !ctype_digit(trim($val)) || (int)trim($val) <= 0) {
                fwrite(STDOUT, colorize("Cancelado: la cantidad de dias debe ser un entero positivo." . PHP_EOL, 'yellow', $usecolor));
                return;
            }
            $args[] = '--days=' . (int)trim($val);
        } else if ($unit === '4') {
            $val = prompt_line("Fecha de corte exacta YYYY-MM-DD (ej. 2024-01-01): ");
            if ($val === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($val))) {
                fwrite(STDOUT, colorize("Cancelado: formato de fecha invalido, use YYYY-MM-DD." . PHP_EOL, 'yellow', $usecolor));
                return;
            }
            $args[] = '--cutoff-date=' . trim($val);
        } else {
            fwrite(STDOUT, colorize("Cancelado: opcion de unidad invalida ('{$unit}')." . PHP_EOL, 'yellow', $usecolor));
            return;
        }

        if ($selmode === '2') {
            $args[] = '--include-never-logged-in';
        } else if ($selmode === '3') {
            $args[] = '--only-never-logged-in';
        }
    }

    $catmgr = prompt_line("Proteger tambien Gestores de CATEGORIA (--exclude-category-managers)? [s/N]: ");
    if ($catmgr === null) {
        return;
    }
    if (in_array(strtolower(trim($catmgr)), ['s', 'si', 'y', 'yes'], true)) {
        $args[] = '--exclude-category-managers';
    }

    $exauth = prompt_line("Excluir plugins auth externos (ej. ldap,oauth2; Enter = ninguno): ");
    if ($exauth === null) {
        return;
    }
    if (trim($exauth) !== '') {
        $args[] = '--exclude-auth=' . trim($exauth);
    }

    $csv = prompt_line("Exportar candidatos a CSV (--export-csv, escriba RUTA ej. /var/tmp/inactivos.csv; Enter = no): ");
    if ($csv === null) {
        return;
    }
    $csv = trim($csv);
    if (in_array(strtolower($csv), ['s', 'si', 'y', 'yes'], true)) {
        $csv = '/var/tmp/inactivos_' . date('Ymd_His') . '.csv';
        fwrite(STDOUT, colorize("  -> Usando ruta privada automatica: {$csv}" . PHP_EOL, 'cyan', $usecolor));
    }
    if ($csv !== '') {
        $args[] = '--export-csv=' . $csv;
    }

    $limit = prompt_line("Limite de usuarios por lote (--limit, ej. 200; Enter = todos): ");
    if ($limit === null) {
        return;
    }
    if (trim($limit) !== '') {
        if (!ctype_digit(trim($limit))) {
            fwrite(STDOUT, colorize("Cancelado: --limit debe ser numerico." . PHP_EOL, 'yellow', $usecolor));
            return;
        }
        $args[] = '--limit=' . (int)trim($limit);
    }

    $resumefile = prompt_line("Archivo de reanudacion (--resume-file, ej. /var/tmp/del_users.jsonl; Enter = ninguno): ");
    if ($resumefile === null) {
        return;
    }
    if (trim($resumefile) !== '') {
        $args[] = '--resume-file=' . trim($resumefile);
    }

    $deepresp = prompt_line("Ejecutar limpieza profunda v4.8 (archivos/TPs de usuarios eliminados via File API + sesiones/tokens)? [S/n]: ");
    if ($deepresp === null) {
        return;
    }
    if (in_array(strtolower(trim($deepresp)), ['n', 'no'], true)) {
        $args[] = '--skip-deep-clean';
    } else {
        $olddel = prompt_line("Incluir tambien archivos residuales de usuarios ya marcados deleted=1 en corridas previas (--include-already-deleted-files)? [s/N]: ");
        if ($olddel === null) {
            return;
        }
        if (in_array(strtolower(trim($olddel)), ['s', 'si', 'y', 'yes'], true)) {
            $args[] = '--include-already-deleted-files';
        }
        $trashresp = prompt_line("Ejecutar tambien file_trash_cleanup_task (--empty-trash) al finalizar? [s/N]: ");
        if ($trashresp === null) {
            return;
        }
        if (in_array(strtolower(trim($trashresp)), ['s', 'si', 'y', 'yes'], true)) {
            $args[] = '--empty-trash';
        }
    }

    $memlimit = prompt_memory_limit($usecolor, '2G');
    if ($memlimit === false) {
        return;
    }

    if ($forcetmux) {
        launch_script_in_tmux_interactive($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
        return;
    }

    $wanttmux = prompt_use_tmux_for_wizard(in_array('--execute', $args, true), $usecolor);
    if ($wanttmux === null) {
        return;
    }
    if ($wanttmux) {
        launch_script_in_tmux_interactive($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
        return;
    }

    execute_cli_script($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor, true);
}

/**
 * Asistente guiado para anonymize_users.php (anonimizacion de usuarios en entornos de pruebas).
 *
 * @param array $script
 * @param string $clidir
 * @param string|null $historyfile
 * @param array $sessionhistory
 * @param bool $usecolor
 * @param bool $forcetmux
 * @return void
 */
function run_wizard_anonymize_users(
    array $script,
    string $clidir,
    ?string $historyfile,
    array &$sessionhistory,
    bool $usecolor,
    bool $forcetmux = false
): void {
    fwrite(
        STDOUT,
        PHP_EOL . colorize("--- Asistente: Anonimizar username y email de usuarios (entornos de prueba) ---", 'bold', $usecolor) . PHP_EOL
    );
    fwrite(
        STDOUT,
        colorize("Nota: Todos los Administradores del Sitio y el usuario invitado se excluyen automaticamente." . PHP_EOL, 'green', $usecolor)
    );

    $args = [];

    $mode = prompt_line("Modo: [1] Simulacion (--dry-run) [defecto]  |  [2] Ejecucion real (--execute): ");
    if ($mode === null) {
        return;
    }
    if (trim($mode) === '2') {
        $args[] = '--execute';
    } else {
        $args[] = '--dry-run';
    }

    $uprefix = prompt_line("Prefijo para nuevo username (Enter = usuario -> usuario1, usuario2...): ");
    if ($uprefix === null) {
        return;
    }
    if (trim($uprefix) !== '') {
        $args[] = '--username-prefix=' . trim($uprefix);
    }

    $eprefix = prompt_line("Prefijo para nuevo email (Enter = mail -> mail1@..., mail2@...): ");
    if ($eprefix === null) {
        return;
    }
    if (trim($eprefix) !== '') {
        $args[] = '--email-prefix=' . trim($eprefix);
    }

    $edomain = prompt_line("Dominio de correo falso (Enter = example.invalid [RFC 2606 seguro, recomendado]): ");
    if ($edomain === null) {
        return;
    }
    if (trim($edomain) !== '') {
        $args[] = '--email-domain=' . trim($edomain);
    }

    $nummode = prompt_line("Numeracion: [1] Correlativa 1, 2, 3... [defecto]  |  [2] Por ID de usuario (--numbering=id): ");
    if ($nummode === null) {
        return;
    }
    if (trim($nummode) === '2') {
        $args[] = '--numbering=id';
    }

    $exmgr = prompt_line("Proteger tambien Gestores de sistema (--exclude-system-managers)? [s/N]: ");
    if ($exmgr === null) {
        return;
    }
    if (in_array(strtolower(trim($exmgr)), ['s', 'si', 'y', 'yes'], true)) {
        $args[] = '--exclude-system-managers';
    }

    $keepstop = prompt_line("Bloquear envio de correos fijando emailstop=1 en estos usuarios? [S/n]: ");
    if ($keepstop === null) {
        return;
    }
    if (in_array(strtolower(trim($keepstop)), ['n', 'no'], true)) {
        $args[] = '--keep-emailstop';
    }

    $mapcsv = prompt_line("Exportar mapeo CSV antiguo->nuevo (ej. /var/tmp/mapeo_users.csv; Enter = no): ");
    if ($mapcsv === null) {
        return;
    }
    if (trim($mapcsv) !== '') {
        $args[] = '--export-map=' . trim($mapcsv);
    }

    $limit = prompt_line("Limite de usuarios por lote (--limit, ej. 1000; Enter = todos): ");
    if ($limit === null) {
        return;
    }
    if (trim($limit) !== '') {
        if (!ctype_digit(trim($limit))) {
            fwrite(STDOUT, colorize("Cancelado: --limit debe ser numerico." . PHP_EOL, 'yellow', $usecolor));
            return;
        }
        $args[] = '--limit=' . (int)trim($limit);
    }

    $resumefile = prompt_line("Archivo de reanudacion (--resume-file, ej. /var/tmp/anonymize.jsonl; Enter = ninguno): ");
    if ($resumefile === null) {
        return;
    }
    if (trim($resumefile) !== '') {
        $args[] = '--resume-file=' . trim($resumefile);
    }

    $memlimit = prompt_memory_limit($usecolor, '2G');
    if ($memlimit === false) {
        return;
    }

    if ($forcetmux) {
        launch_script_in_tmux_interactive($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
        return;
    }

    $wanttmux = prompt_use_tmux_for_wizard(in_array('--execute', $args, true), $usecolor);
    if ($wanttmux === null) {
        return;
    }
    if ($wanttmux) {
        launch_script_in_tmux_interactive($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
        return;
    }

    execute_cli_script($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor, true);
}

/**
 * Asistente guiado para upgrade_moodle.php (actualizacion multi-salto + plugins + /public).
 *
 * @param array $script
 * @param string $clidir
 * @param string|null $historyfile
 * @param array $sessionhistory
 * @param bool $usecolor
 * @param bool $forcetmux
 * @return void
 */
function run_wizard_upgrade_moodle(
    array $script,
    string $clidir,
    ?string $historyfile,
    array &$sessionhistory,
    bool $usecolor,
    bool $forcetmux = false
): void {
    fwrite(
        STDOUT,
        PHP_EOL . colorize("--- Asistente: Actualizacion Automatica de Moodle (2.x/3.x/4.x/5.x -> 5.3+ LTS) ---", 'bold', $usecolor) . PHP_EOL
    );
    fwrite(
        STDOUT,
        colorize("Nota: Para reemplazar el directorio Moodle, el usuario activo debe tener escritura sobre el directorio padre (o ejecutar via sudo php upgrade_moodle.php --web-user=www-data)." . PHP_EOL, 'yellow', $usecolor)
    );

    $args = [];

    $mode = prompt_line("Modo: [1] Simulacion y auditoria (--dry-run) [defecto]  |  [2] Actualizacion real (--execute): ");
    if ($mode === null) {
        return;
    }
    if (trim($mode) === '2') {
        $args[] = '--execute';
    } else {
        $args[] = '--dry-run';
    }

    $branch = prompt_line("Rama destino (Enter = ultima estable automatica en moodle.org, ej. MOODLE_503_STABLE): ");
    if ($branch === null) {
        return;
    }
    if (trim($branch) !== '') {
        $args[] = '--target-branch=' . trim($branch);
    }

    $source = prompt_line("Origen de descarga: [1] Git oficial (defecto)  |  [2] Tarball download.moodle.org: ");
    if ($source === null) {
        return;
    }
    if (trim($source) === '2') {
        $args[] = '--source=tarball';
    }

    $manifest = prompt_line("Archivo manifiesto de plugins propios (--custom-plugins-file, Enter = ninguno): ");
    if ($manifest === null) {
        return;
    }
    if (trim($manifest) !== '') {
        $args[] = '--custom-plugins-file=' . trim($manifest);
    }

    $phpmap = prompt_line("Mapa multi-PHP para saltos antiguos (--php-map, ej. 3.9:/usr/bin/php7.4,5.3:/usr/bin/php8.3; Enter = PHP actual): ");
    if ($phpmap === null) {
        return;
    }
    if (trim($phpmap) !== '') {
        $args[] = '--php-map=' . trim($phpmap);
    }

    $defaultbdirhint = (is_dir('/var/backups') && is_writable('/var/backups'))
        ? '/var/backups/moodle-upgrade-<fecha>'
        : 'auto: <moodledata>/moodle_upgrade_backups o /var/tmp (sin requerir permisos en /var/backups)';
    if (!is_dir('/var/backups') || !is_writable('/var/backups')) {
        fwrite(
            STDOUT,
            colorize(
                "Nota: el usuario actual ('" . get_current_os_username() . "') no tiene escritura en /var/backups; " .
                "si presiona Enter, upgrade_moodle.php elegira automaticamente una carpeta escribible fuera del webroot." . PHP_EOL,
                'yellow',
                $usecolor
            )
        );
    }
    $bdir = prompt_line("Carpeta privada de backups (--backup-dir, Enter = {$defaultbdirhint}): ");
    if ($bdir === null) {
        return;
    }
    if (trim($bdir) !== '') {
        $args[] = '--backup-dir=' . trim($bdir);
    }

    if (get_current_os_uid() !== 0) {
        fwrite(
            STDOUT,
            colorize(
                "Nota: esta consola corre como '" . get_current_os_username() . "'. Si el pre-flight requiere actualizar paquetes de SO, PHP o PostgreSQL/MariaDB, ejecute upgrade_moodle.php con 'sudo php ... --execute --tmux'." . PHP_EOL,
                'yellow',
                $usecolor
            )
        );
    }
    $wantautofix = prompt_line(
        "Permitir auto-remediacion transparente de pre-flight (SO, herramientas, PHP/extensiones, max_input_vars, BD local)? [S/n]: "
    );
    if ($wantautofix === null) {
        return;
    }
    $afval = strtolower(trim($wantautofix));
    if (in_array($afval, ['n', 'no'], true)) {
        $args[] = '--no-auto-fix-preflight';
    } else {
        $args[] = '--auto-fix-preflight';
        $wantosupg = prompt_line(
            "Autorizar tambien actualizacion mayor del Sistema Operativo (--allow-os-upgrade, ej. Ubuntu LTS) si el SO actual es EOL? [s/N]: "
        );
        if ($wantosupg === null) {
            return;
        }
        if (in_array(strtolower(trim($wantosupg)), ['s', 'si', 'y', 'yes'], true)) {
            $args[] = '--allow-os-upgrade';
        }
    }

    $deepupg = prompt_line("Ejecutar limpieza profunda v4.8 post-upgrade (cuarentena plugins invalidos, temporales editpdf, temp/backup, retencion logs 365d, VACUUM)? [S/n]: ");
    if ($deepupg === null) {
        return;
    }
    if (in_array(strtolower(trim($deepupg)), ['n', 'no'], true)) {
        $args[] = '--skip-deep-clean';
    } else {
        $rmobs = prompt_line("Desinstalar y purgar plugins redundantes/obsoletos detectados (ej. assignfeedback_editpdfplus -> --remove-obsolete-plugins)? [s/N]: ");
        if ($rmobs === null) {
            return;
        }
        if (in_array(strtolower(trim($rmobs)), ['s', 'si', 'y', 'yes'], true)) {
            $args[] = '--remove-obsolete-plugins';
        }
        $trashresp = prompt_line("Ejecutar tambien file_trash_cleanup_task (--empty-trash) al finalizar? [s/N]: ");
        if ($trashresp === null) {
            return;
        }
        if (in_array(strtolower(trim($trashresp)), ['s', 'si', 'y', 'yes'], true)) {
            $args[] = '--empty-trash';
        }
    }

    $memlimit = prompt_memory_limit($usecolor, '2G');
    if ($memlimit === false) {
        return;
    }

    if ($forcetmux) {
        launch_script_in_tmux_interactive($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
        return;
    }

    $wanttmux = prompt_use_tmux_for_wizard(in_array('--execute', $args, true), $usecolor);
    if ($wanttmux === null) {
        return;
    }
    if ($wanttmux) {
        launch_script_in_tmux_interactive($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
        return;
    }

    execute_cli_script($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor, true);
}

/**
 * Asistente guiado para maintain_server_storage.php (logrotate cron, caches, retencion backups).
 *
 * @param array $script
 * @param string $clidir
 * @param string|null $historyfile
 * @param array $sessionhistory
 * @param bool $usecolor
 * @param bool $forcetmux
 * @return void
 */
function run_wizard_maintain_server_storage(
    array $script,
    string $clidir,
    ?string $historyfile,
    array &$sessionhistory,
    bool $usecolor,
    bool $forcetmux = false
): void {
    fwrite(STDOUT, PHP_EOL . colorize("--- Asistente: Mantenimiento de almacenamiento, cron y backups (v4.8) ---", 'bold', $usecolor) . PHP_EOL);
    fwrite(STDOUT, colorize("Nota: Para aplicar logrotate (/etc/logrotate.d) o gestionar /var/backups y /BACKUP/DB ejecute la consola como root (consola_moodle --root)." . PHP_EOL, 'yellow', $usecolor));

    $mode = prompt_line("Modo: [1] Simulacion segura (--dry-run) [defecto]  |  [2] Ejecucion real (--apply): ");
    if ($mode === null) {
        return;
    }
    $isapply = (trim($mode) === '2');
    $args = [$isapply ? '--apply' : '--dry-run'];

    $cronlog = prompt_line("Ruta del log de cron (--cron-log; Enter = auto-detectar desde crontab / /log/campus_cron.txt): ");
    if ($cronlog === null) {
        return;
    }
    if (trim($cronlog) !== '') {
        $args[] = '--cron-log=' . trim($cronlog);
    }

    $backupdb = prompt_line("Directorio de backups diarios de BD (--backup-db-dir; Enter = /BACKUP/DB): ");
    if ($backupdb === null) {
        return;
    }
    if (trim($backupdb) !== '') {
        $args[] = '--backup-db-dir=' . trim($backupdb);
    }

    $keepn = prompt_line("Cantidad de backups integros (pg_restore -l) a conservar en /BACKUP/DB (--keep-backups; Enter = 7): ");
    if ($keepn === null) {
        return;
    }
    if (trim($keepn) !== '' && ctype_digit(trim($keepn)) && (int)trim($keepn) >= 1) {
        $args[] = '--keep-backups=' . trim($keepn);
    }

    $inctemp = prompt_line("Incluir limpieza de moodledata/temp y trashdir >7 dias (--include-moodledata-temp; filedir NUNCA se toca)? [s/N]: ");
    if ($inctemp === null) {
        return;
    }
    if (strtolower(trim($inctemp)) === 's') {
        $args[] = '--include-moodledata-temp';
        $tdays = prompt_line("Antiguedad minima en dias para temp/trashdir (--temp-days; Enter = 7): ");
        if ($tdays === null) {
            return;
        }
        if (trim($tdays) !== '' && ctype_digit(trim($tdays)) && (int)trim($tdays) >= 1) {
            $args[] = '--temp-days=' . trim($tdays);
        }
    }

    if ($isapply) {
        $delbkp = prompt_line(colorize("Autorizar borrado real de backups excedentes y carpetas moodle-upgrade-* (preservando preserved_custom_cli/)? [s/N]: ", 'red', $usecolor));
        if ($delbkp === null) {
            return;
        }
        if (strtolower(trim($delbkp)) === 's') {
            $args[] = '--yes-delete-backups';
            $arch = prompt_line("Directorio de resguardo para preserved_custom_cli/ (--archive-dir; Enter = /root/preserved_custom_cli_<fecha>): ");
            if ($arch === null) {
                return;
            }
            if (trim($arch) !== '') {
                $args[] = '--archive-dir=' . trim($arch);
            }
        }
    }

    $memlimit = prompt_memory_limit($usecolor, '512M');
    if ($memlimit === false) {
        return;
    }

    if ($forcetmux) {
        launch_script_in_tmux_interactive($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
        return;
    }

    $wanttmux = prompt_use_tmux_for_wizard($isapply, $usecolor);
    if ($wanttmux === null) {
        return;
    }
    if ($wanttmux) {
        launch_script_in_tmux_interactive($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor);
        return;
    }

    execute_cli_script($script, $args, $memlimit, $clidir, $historyfile, $sessionhistory, $usecolor, true);
}

// =============================================================================
// Motor de ejecucion segura (proc_open array, TTY passthrough, SIGINT, historial).
// =============================================================================

/**
 * Ejecuta un script CLI de forma segura sin invocar shell intermedio.
 *
 * @param array $script
 * @param string[] $args
 * @param string|null $memorylimit
 * @param string $clidir
 * @param string|null $historyfile
 * @param array $sessionhistory
 * @param bool $usecolor
 * @param bool $requireconfirmifrisky
 * @return int Codigo de salida del proceso hijo.
 */
function execute_cli_script(
    array $script,
    array $args,
    ?string $memorylimit,
    string $clidir,
    ?string $historyfile,
    array &$sessionhistory,
    bool $usecolor,
    bool $requireconfirmifrisky
): int {
    // Re-validar integridad institucional y destino (archivo real dentro de $clidir o subcomando dentro de .phar).
    unm_verify_watermark_integrity();
    $inv = resolve_script_invocation($script, $clidir);
    if ($inv === null) {
        fwrite(
            STDOUT,
            colorize("Seguridad: Ruta rechazada (fuera de {$clidir} o invalida): {$script['abspath']}" . PHP_EOL, 'red', $usecolor)
        );
        return 2;
    }

    // Construir argv seguro para proc_open().
    $cmd = [PHP_BINARY];
    if ((int)ini_get('max_input_vars') < 5000) {
        $cmd[] = '-d';
        $cmd[] = 'max_input_vars=5000';
    }
    if ($memorylimit !== null && $memorylimit !== '') {
        if (!preg_match('/^(?:-1|\d+[KMG]?)$/i', $memorylimit)) {
            fwrite(STDOUT, colorize("Valor invalido de memory_limit: '{$memorylimit}'." . PHP_EOL, 'red', $usecolor));
            return 2;
        }
        $cmd[] = '-d';
        $cmd[] = 'memory_limit=' . $memorylimit;
    }
    foreach ($inv['cmd'] as $targetpart) {
        $cmd[] = $targetpart;
    }
    foreach ($args as $a) {
        $cmd[] = $a;
    }

    $sanitizedargs = sanitize_args_for_log($script['relpath'], $args);
    $preview = PHP_BINARY .
        ($memorylimit !== null && $memorylimit !== '' ? " -d memory_limit={$memorylimit}" : '') .
        ' ' . $inv['label'] .
        (empty($sanitizedargs) ? '' : ' ' . implode(' ', $sanitizedargs));

    // Confirmacion explicita para scripts de riesgo alto o custom sin --dry-run/--help.
    $issafeinvocation = in_array('--help', $args, true) || in_array('-h', $args, true) || in_array('--dry-run', $args, true);
    $needsconfirm = $requireconfirmifrisky
        && !$issafeinvocation
        && in_array($script['risk'], ['DESTRUCTIVO', 'INSTALACION', 'CUSTOM'], true);

    fwrite(STDOUT, PHP_EOL . colorize("Comando a ejecutar: ", 'bold', $usecolor) . $preview . PHP_EOL);

    if ($needsconfirm) {
        $confirm = prompt_line(
            colorize("ATENCION [{$script['risk']}]: Escriba 'SI' (en mayusculas) para confirmar ejecucion: ", 'red', $usecolor)
        );
        if ($confirm === null || trim($confirm) !== 'SI') {
            fwrite(STDOUT, colorize("Ejecucion cancelada por el usuario." . PHP_EOL, 'yellow', $usecolor));
            return 0;
        }
    }

    fwrite(STDOUT, str_repeat('=', 79) . PHP_EOL);

    // Instalar handler no-op en el padre durante el subproceso para que Ctrl+C (SIGINT)
    // detenga limpiamente al script hijo y regrese a esta consola (execve resetea a SIG_DFL en el hijo).
    $haspcntl = function_exists('pcntl_signal');
    if ($haspcntl) {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }
        pcntl_signal(SIGINT, static function (): void {
            // No terminar el proceso padre; el hijo recibe SIGINT y decide su salida.
        });
    }

    $start = microtime(true);
    $descriptors = [
        0 => STDIN,
        1 => STDOUT,
        2 => STDERR,
    ];

    // Liberar temporalmente el pie fijo del padre para evitar colision con la salida/pie del hijo.
    unm_restore_sticky_footer(true);

    $pipes = [];
    $workdir = is_dir(dirname($clidir, 2)) ? dirname($clidir, 2) : $clidir;
    $proc = proc_open($cmd, $descriptors, $pipes, $workdir);
    if (!is_resource($proc)) {
        restore_parent_signals($haspcntl);
        unm_init_sticky_footer($usecolor, false);
        fwrite(STDOUT, colorize("Error: No se pudo iniciar el subproceso PHP." . PHP_EOL, 'red', $usecolor));
        return 2;
    }

    // Esperar finalizacion del subproceso capturando estado de senal si ocurrio.
    $exitcode = -1;
    $signaled = false;
    $termsig = 0;
    while (true) {
        $status = proc_get_status($proc);
        if ($status === false) {
            break;
        }
        if (!$status['running']) {
            $exitcode = (int)$status['exitcode'];
            $signaled = !empty($status['signaled']);
            $termsig = (int)($status['termsig'] ?? 0);
            break;
        }
        usleep(50000); // 50ms: baja CPU sin bloquear eventos.
    }
    $closecode = proc_close($proc);
    if ($exitcode < 0 && $closecode >= 0) {
        $exitcode = $closecode;
    }
    if ($signaled && $termsig > 0) {
        $exitcode = 128 + $termsig;
    }

    restore_parent_signals($haspcntl);
    restore_tty_sanity();
    unm_init_sticky_footer($usecolor, false);

    $duration = round(microtime(true) - $start, 2);

    fwrite(STDOUT, PHP_EOL . str_repeat('=', 79) . PHP_EOL);
    $statuscolor = $exitcode === 0 ? 'green' : ($exitcode === 130 ? 'yellow' : 'red');
    fwrite(
        STDOUT,
        colorize("Finalizado | Codigo de salida: {$exitcode} | Duracion: {$duration}s", $statuscolor, $usecolor) . PHP_EOL
    );

    // Registrar en historial de sesion y archivo de auditoria (con secretos enmascarados).
    $entry = [
        'timestamp' => gmdate('c'),
        'user' => get_current_os_username(),
        'script' => $script['relpath'],
        'args' => $sanitizedargs,
        'memory_limit' => $memorylimit,
        'exit_code' => $exitcode,
        'duration_s' => $duration,
    ];
    $sessionhistory[] = $entry;
    append_history_log($historyfile, $entry);

    return $exitcode;
}

/**
 * Ejecuta comprobacion de sintaxis PHP basica (php -l) sin shell intermedio.
 *
 * @param array $script
 * @param string $clidir
 * @param bool $usecolor
 * @return void
 */
function run_php_lint(array $script, string $clidir, bool $usecolor): void {
    $inv = resolve_script_invocation($script, $clidir);
    if ($inv === null) {
        fwrite(STDOUT, colorize("Ruta invalida para lint." . PHP_EOL, 'red', $usecolor));
        return;
    }
    if (!empty($inv['is_phar'])) {
        fwrite(
            STDOUT,
            colorize("Script empaquetado dentro de PHAR firmado criptograficamente ({$inv['label']}); firma verificada por PHP." . PHP_EOL, 'green', $usecolor)
        );
        return;
    }
    $realtarget = $inv['cmd'][0];

    fwrite(STDOUT, "Ejecutando comprobacion sintactica basica (php -l)..." . PHP_EOL);
    $pipes = [];
    $proc = proc_open([PHP_BINARY, '-l', $realtarget], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    if (is_resource($proc)) {
        $code = proc_close($proc);
        if ($code === 0) {
            fwrite(STDOUT, colorize("Sintaxis PHP valida (exit 0)." . PHP_EOL, 'green', $usecolor));
        } else {
            fwrite(STDOUT, colorize("Se detectaron errores de sintaxis (exit {$code})." . PHP_EOL, 'red', $usecolor));
        }
    }
}

/**
 * Restaura SIGINT al comportamiento por defecto en el padre tras finalizar el subproceso.
 *
 * @param bool $haspcntl
 * @return void
 */
function restore_parent_signals(bool $haspcntl): void {
    if ($haspcntl) {
        pcntl_signal(SIGINT, SIG_DFL);
    }
}

/**
 * Restaura el estado del TTY (por si un script interactivo desactivo echo antes de Ctrl+C).
 *
 * @return void
 */
function restore_tty_sanity(): void {
    if (DIRECTORY_SEPARATOR === '/' && function_exists('stream_isatty') && stream_isatty(STDIN)) {
        $pipes = [];
        $proc = @proc_open(['stty', 'sane'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($proc)) {
            foreach ($pipes as $p) {
                if (is_resource($p)) {
                    fclose($p);
                }
            }
            proc_close($proc);
        }
    }
}

// =============================================================================
// Catalogo oficial Moodle 5.x + Autodescubrimiento de scripts personalizados.
// =============================================================================

/**
 * Construye el catalogo categorizado de scripts (personalizados + 31 core Moodle 5.x + autodescubiertos).
 *
 * @param string $clidir
 * @param string $selfbasename
 * @return array
 */
function build_script_catalog(string $clidir, string $selfbasename): array {
    $categories = [
        [
            'id' => 'custom',
            'title' => 'Scripts Personalizados (Institucionales)',
            'scripts' => [
                make_script_entry(
                    $clidir,
                    'reset_category_courses.php',
                    'Reinicio masivo de todos los cursos de una categoria y sus subcategorias (con barra de progreso y lotes).',
                    'DESTRUCTIVO',
                    'reset'
                ),
                make_script_entry(
                    $clidir,
                    'delete_inactive_users.php',
                    'Eliminacion de usuarios con mas de 2 anos sin ingresar y sin perfil de sistema de Gestor.',
                    'DESTRUCTIVO',
                    'delete-users'
                ),
                make_script_entry(
                    $clidir,
                    'anonymize_users.php',
                    'Anonimizacion masiva de username y email para entornos de prueba/migracion (protege Site Admins).',
                    'DESTRUCTIVO',
                    'anonymize'
                ),
                make_script_entry(
                    $clidir,
                    'upgrade_moodle.php',
                    'Actualizacion automatica multi-salto (2.x-5.x -> 5.3+ LTS), plugins propios/terceros, backups y /public.',
                    'INSTALACION',
                    'upgrade'
                ),
                make_script_entry(
                    $clidir,
                    'maintain_server_storage.php',
                    'Mantenimiento seguro de VM: logrotate de cron, caches, temp/trashdir y retencion auditada de backups.',
                    'MODERADO',
                    'storage'
                ),
            ],
        ],
        [
            'id' => 'tasks_maintenance',
            'title' => 'Tareas, Cron y Mantenimiento (Moodle 5.x Core)',
            'scripts' => [
                make_script_entry($clidir, 'cron.php', 'Ejecuta el cron principal de Moodle (tareas programadas y ad-hoc).', 'SEGURO'),
                make_script_entry($clidir, 'scheduled_task.php', 'Lista o ejecuta tareas programadas individuales de Moodle.', 'MODERADO'),
                make_script_entry($clidir, 'adhoc_task.php', 'Ejecuta y gestiona la cola de tareas ad-hoc pendientes.', 'MODERADO'),
                make_script_entry($clidir, 'maintenance.php', 'Activa, desactiva o consulta el modo mantenimiento CLI.', 'MODERADO'),
                make_script_entry($clidir, 'purge_caches.php', 'Purga todas las caches de Moodle (MUC, temas, JS, configuracion).', 'SEGURO'),
                make_script_entry($clidir, 'kill_all_sessions.php', 'Cierra forzadamente todas las sesiones activas de usuarios.', 'MODERADO'),
                make_script_entry($clidir, 'checks.php', 'Ejecuta chequeos de estado, salud y seguridad del sitio.', 'SEGURO'),
                make_script_entry($clidir, 'cfg.php', 'Consulta o modifica variables de configuracion ($CFG / plugins).', 'MODERADO'),
            ],
        ],
        [
            'id' => 'courses_backups',
            'title' => 'Cursos, Respaldos y Restauracion (Moodle 5.x Core)',
            'scripts' => [
                make_script_entry($clidir, 'backup.php', 'Genera un respaldo (.mbz) de un curso especifico por CLI.', 'SEGURO'),
                make_script_entry($clidir, 'restore_backup.php', 'Restaura un archivo de respaldo (.mbz) en una categoria o curso.', 'MODERADO'),
                make_script_entry($clidir, 'automated_backups.php', 'Ejecuta manualmente el proceso de copias de seguridad automatizadas.', 'MODERADO'),
                make_script_entry($clidir, 'import.php', 'Importa contenidos desde un curso origen hacia un curso destino.', 'MODERADO'),
                make_script_entry($clidir, 'delete_course.php', 'Elimina permanentemente un curso por ID o shortname.', 'DESTRUCTIVO'),
                make_script_entry($clidir, 'fix_course_sequence.php', 'Verifica y repara inconsistencias en la secuencia de secciones/modulos de cursos.', 'MODERADO'),
                make_script_entry($clidir, 'dashboard_reset.php', 'Restablece el Area Personal (Dashboard) o Mis Cursos para todos los usuarios.', 'MODERADO'),
            ],
        ],
        [
            'id' => 'users_security',
            'title' => 'Usuarios, Seguridad y Correos (Moodle 5.x Core)',
            'scripts' => [
                make_script_entry($clidir, 'reset_password.php', 'Cambia la contrasena de un usuario manual de Moodle.', 'MODERADO'),
                make_script_entry($clidir, 'fix_deleted_users.php', 'Repara cuentas eliminadas con datos residuales inconsistentes en BD.', 'MODERADO'),
                make_script_entry($clidir, 'emailstop.php', 'Habilita o deshabilita el envio de correos (emailstop) para usuarios.', 'MODERADO'),
                make_script_entry($clidir, 'generate_key.php', 'Genera claves criptograficas de cifrado para secrets de Moodle.', 'MODERADO'),
            ],
        ],
        [
            'id' => 'database_repair',
            'title' => 'Base de Datos y Reparacion (Moodle 5.x Core)',
            'scripts' => [
                make_script_entry($clidir, 'check_database_schema.php', 'Compara el esquema real de BD contra install.xml para detectar errores.', 'SEGURO'),
                make_script_entry($clidir, 'mysql_collation.php', 'Inspecciona o convierte la colacion UTF-8 (utf8mb4) en MySQL/MariaDB.', 'MODERADO'),
                make_script_entry($clidir, 'mysql_compressed_rows.php', 'Verifica o convierte formato de filas Barracuda/Dynamic en MySQL/MariaDB.', 'MODERADO'),
                make_script_entry($clidir, 'fix_orphaned_calendar_events.php', 'Detecta y limpia eventos de calendario huerfanos en BD.', 'MODERADO'),
                make_script_entry($clidir, 'fix_orphaned_question_categories.php', 'Detecta y repara categorias de preguntas huerfanas en el banco.', 'MODERADO'),
            ],
        ],
        [
            'id' => 'install_upgrade_plugins',
            'title' => 'Instalacion, Actualizacion, Temas y Plugins (Moodle 5.x Core)',
            'scripts' => [
                make_script_entry($clidir, 'upgrade.php', 'Solo migra BD sobre codigo ya descargado (para actualizar version completa use upgrade_moodle.php en Cat. 1).', 'INSTALACION'),
                make_script_entry($clidir, 'install.php', 'Asistente CLI completo para instalar un sitio Moodle nuevo.', 'INSTALACION'),
                make_script_entry($clidir, 'install_database.php', 'Inicializa las tablas de BD cuando config.php ya existe.', 'INSTALACION'),
                make_script_entry($clidir, 'uninstall_plugins.php', 'Lista o desinstala plugins de Moodle por CLI.', 'DESTRUCTIVO'),
                make_script_entry($clidir, 'build_theme_css.php', 'Precompila los archivos CSS de los temas para mejorar rendimiento.', 'SEGURO'),
                make_script_entry($clidir, 'alternative_component_cache.php', 'Reconstruye el archivo de cache alternativo de componentes.', 'SEGURO'),
                make_script_entry($clidir, 'svgtool.php', 'Utilidad de analisis y verificacion de archivos SVG.', 'SEGURO'),
            ],
        ],
    ];

    // Recopilar todos los relpaths ya registrados o excluidos intencionalmente del catalogo.
    $excludedbasenames = [
        $selfbasename => true,
        'build_signed_phar.php' => true,
    ];
    $known = [
        $selfbasename => true,
        'build_signed_phar.php' => true,
        'custom/build_signed_phar.php' => true,
    ];
    foreach ($categories as $cat) {
        foreach ($cat['scripts'] as $sc) {
            $known[$sc['relpath']] = true;
        }
    }

    // Autodescubrimiento de nuevos scripts CLI en <clidir>/*.php y <clidir>/custom/*.php.
    $discovered = [];
    $scandirs = [
        ['dir' => $clidir, 'prefix' => ''],
        ['dir' => $clidir . DIRECTORY_SEPARATOR . 'custom', 'prefix' => 'custom/'],
    ];

    foreach ($scandirs as $scan) {
        if (!is_dir($scan['dir']) || !is_readable($scan['dir'])) {
            continue;
        }
        $files = scandir($scan['dir']);
        if ($files === false) {
            continue;
        }
        sort($files);
        foreach ($files as $file) {
            if (!str_ends_with($file, '.php')) {
                continue;
            }
            if (isset($excludedbasenames[$file])) {
                continue;
            }
            $relpath = $scan['prefix'] . $file;
            if (isset($known[$relpath])) {
                continue;
            }
            $abspath = $scan['dir'] . DIRECTORY_SEPARATOR . $file;
            if (!is_file($abspath) || !is_readable($abspath)) {
                continue;
            }
            // Filtrar librerias auxiliares: incluir solo archivos que sean scripts CLI reales.
            if (!looks_like_cli_script($abspath)) {
                continue;
            }
            $docdesc = extract_phpdoc_summary($abspath);
            $entry = make_script_entry($clidir, $relpath, $docdesc, 'CUSTOM');
            $entry['autodiscovered'] = true;
            $discovered[] = $entry;
            $known[$relpath] = true;
        }
    }

    if (!empty($discovered)) {
        $categories[0]['scripts'] = array_merge($categories[0]['scripts'], $discovered);
    }

    return $categories;
}

/**
 * Construye una entrada estructurada del catalogo de scripts.
 *
 * @param string $clidir
 * @param string $relpath
 * @param string $description
 * @param string $risk SEGURO|MODERADO|DESTRUCTIVO|INSTALACION|CUSTOM
 * @return array
 */
function make_script_entry(
    string $clidir,
    string $relpath,
    string $description,
    string $risk,
    ?string $pharsubcommand = null
): array {
    $abspath = $clidir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relpath);
    $fileexists = is_file($abspath) && is_readable($abspath);
    $inphar = class_exists('Phar') && Phar::running(false) !== '';
    return [
        'relpath' => $relpath,
        'abspath' => $abspath,
        'description' => $description,
        'risk' => $risk,
        'exists' => $fileexists || ($inphar && $pharsubcommand !== null),
        'autodiscovered' => false,
        'phar_subcommand' => $pharsubcommand,
    ];
}

/**
 * Resuelve la invocacion segura de un script (archivo real dentro de $clidir o subcomando .phar).
 *
 * @param array $script
 * @param string $clidir
 * @return array{cmd: string[], label: string, is_phar: bool}|null
 */
function resolve_script_invocation(array $script, string $clidir): ?array {
    $realtarget = validate_script_path_inside_clidir($script['abspath'], $clidir);
    if ($realtarget !== null) {
        return [
            'cmd' => [$realtarget],
            'label' => $script['relpath'],
            'is_phar' => false,
        ];
    }
    $pharsub = $script['phar_subcommand'] ?? null;
    if (is_string($pharsub) && $pharsub !== '' && class_exists('Phar')) {
        $pharfile = Phar::running(false);
        if ($pharfile !== '' && is_file($pharfile)) {
            return [
                'cmd' => [$pharfile, $pharsub],
                'label' => basename($pharfile) . ' ' . $pharsub,
                'is_phar' => true,
            ];
        }
    }
    return null;
}

/**
 * Verifica de forma estatica (sin include) si un archivo PHP parece ser un script CLI ejecutable.
 *
 * @param string $filepath
 * @return bool
 */
function looks_like_cli_script(string $filepath): bool {
    $head = @file_get_contents($filepath, false, null, 0, 8192);
    if ($head === false) {
        return false;
    }
    return (bool)preg_match("/define\s*\(\s*['\"]CLI_SCRIPT['\"]\s*,\s*true\s*\)|PHP_SAPI\s*!==\s*['\"]cli['\"]/", $head);
}

/**
 * Extrae de forma estatica la primera linea descriptiva del PHPDoc principal de un script.
 *
 * @param string $filepath
 * @return string
 */
function extract_phpdoc_summary(string $filepath): string {
    $head = @file_get_contents($filepath, false, null, 0, 4096);
    if ($head === false) {
        return 'Script CLI personalizado (autodescubierto).';
    }
    if (preg_match('/\/\*\*(.*?)\*\//s', $head, $m)) {
        $lines = preg_split('/\R/', $m[1]);
        if (is_array($lines)) {
            foreach ($lines as $line) {
                $clean = trim(ltrim(trim($line), '*'));
                if ($clean === '' || str_starts_with($clean, '@')) {
                    continue;
                }
                return $clean;
            }
        }
    }
    return 'Script CLI personalizado (autodescubierto).';
}

/**
 * Muestra las primeras lineas del bloque PHPDoc de un script.
 *
 * @param string $filepath
 * @param bool $usecolor
 * @return void
 */
function show_file_docblock(string $filepath, bool $usecolor): void {
    $target = $filepath;
    if (!is_readable($target) && class_exists('Phar') && Phar::running(false) !== '') {
        $pharcand = 'phar://' . Phar::running(false) . '/' . basename($filepath);
        if (is_readable($pharcand)) {
            $target = $pharcand;
        }
    }
    $head = @file_get_contents($target, false, null, 0, 4096);
    if ($head === false) {
        fwrite(STDOUT, colorize("No se pudo leer el archivo." . PHP_EOL, 'red', $usecolor));
        return;
    }
    fwrite(STDOUT, PHP_EOL . colorize("--- Documentacion del archivo ---", 'bold', $usecolor) . PHP_EOL);
    if (preg_match('/\/\*\*(.*?)\*\//s', $head, $m)) {
        fwrite(STDOUT, "/**" . $m[1] . "*/" . PHP_EOL);
    } else {
        fwrite(STDOUT, "(El archivo no contiene bloque PHPDoc inicial.)" . PHP_EOL);
    }
}

// =============================================================================
// Deteccion ligera del entorno Moodle (sin levantar lib/setup.php ni BD ociosa).
// =============================================================================

/**
 * Detecta version de Moodle, wwwroot, dbtype y dataroot leyendo config.php con ABORT_AFTER_CONFIG
 * y version.php de forma segura (no falla si Moodle aun no esta instalado).
 *
 * @param string $clidir
 * @return array
 */
function detect_moodle_environment(string $clidir): array {
    $info = [
        'moodle_root' => dirname($clidir, 2),
        'config_found' => false,
        'release' => 'Desconocida',
        'wwwroot' => '(sin config.php)',
        'dbtype' => '-',
        'dataroot' => null,
        'cli_maintenance' => false,
        'os_user' => get_current_os_username(),
    ];

    // Localizar config.php (2 niveles en <root>/admin/cli, 3 en <root>/public/admin/cli o custom/, 4 en public/admin/cli/custom/).
    $configpath = null;
    foreach ([
        dirname($clidir, 2) . DIRECTORY_SEPARATOR . 'config.php',
        dirname($clidir, 3) . DIRECTORY_SEPARATOR . 'config.php',
        dirname($clidir, 4) . DIRECTORY_SEPARATOR . 'config.php',
    ] as $cand) {
        if (is_readable($cand)) {
            $configpath = $cand;
            $info['moodle_root'] = dirname($cand);
            $info['config_found'] = true;
            break;
        }
    }

    // Leer release desde version.php (en Moodle 5.1-5.3+ esta en public/version.php; en 5.0 en version.php).
    $versioncandidates = [
        $info['moodle_root'] . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'version.php',
        $info['moodle_root'] . DIRECTORY_SEPARATOR . 'version.php',
    ];
    foreach ($versioncandidates as $vfile) {
        if (is_readable($vfile)) {
            $vcontent = @file_get_contents($vfile, false, null, 0, 4096);
            if ($vcontent !== false && preg_match('/\$release\s*=\s*[\'"]([^\'"]+)[\'"]/', $vcontent, $m)) {
                $info['release'] = $m[1];
                break;
            }
        }
    }

    // Leer metadatos basicos desde config.php de manera estatica (sin ejecutar setup.php ni tocar BD).
    if ($configpath !== null) {
        $ccontent = @file_get_contents($configpath, false, null, 0, 16384);
        if ($ccontent !== false) {
            if (preg_match('/\$CFG->wwwroot\s*=\s*[\'"]([^\'"]+)[\'"]/', $ccontent, $m)) {
                $info['wwwroot'] = $m[1];
            }
            if (preg_match('/\$CFG->dbtype\s*=\s*[\'"]([^\'"]+)[\'"]/', $ccontent, $m)) {
                $info['dbtype'] = $m[1];
            }
            if (preg_match('/\$CFG->dataroot\s*=\s*[\'"]([^\'"]+)[\'"]/', $ccontent, $m)) {
                $info['dataroot'] = $m[1];
            }
        }
    }

    $info['cli_maintenance'] = detect_cli_maintenance($info['dataroot']);
    return $info;
}

/**
 * Verifica si el archivo de mantenimiento CLI existe en dataroot.
 *
 * @param string|null $dataroot
 * @return bool
 */
function detect_cli_maintenance(?string $dataroot): bool {
    if ($dataroot === null || $dataroot === '') {
        return false;
    }
    return file_exists(rtrim($dataroot, '/\\') . DIRECTORY_SEPARATOR . 'climaintenance.html');
}

// =============================================================================
// Utilidades de interfaz, seguridad, tokenizacion e historial.
// =============================================================================

/**
 * Imprime el encabezado principal de la consola con telemetria del sitio Moodle.
 *
 * @param array $siteinfo
 * @param array $catalog
 * @param bool $usecolor
 * @return void
 */
function print_main_header(array $siteinfo, array $catalog, bool $usecolor): void {
    $total = 0;
    $installed = 0;
    foreach ($catalog as $cat) {
        foreach ($cat['scripts'] as $sc) {
            $total++;
            if ($sc['exists']) {
                $installed++;
            }
        }
    }

    $maintstr = $siteinfo['cli_maintenance']
        ? colorize('ACTIVO (climaintenance.html)', 'red', $usecolor)
        : colorize('INACTIVO', 'green', $usecolor);

    $intmux = (getenv('TMUX') !== false && getenv('TMUX') !== '');
    $tmuxsessions = list_tmux_sessions();
    $tmuxcount = count($tmuxsessions);
    if ($intmux) {
        $tmuxstr = colorize("ACTIVO ({$tmuxcount} sesion(es) del usuario)", 'green', $usecolor);
    } else if (find_tmux_binary() !== null) {
        $tmuxstr = colorize("Disponible ({$tmuxcount} sesion(es) en segundo plano; use --tmux o 't')", 'yellow', $usecolor);
    } else {
        $tmuxstr = colorize("No instalado (instale con apt/dnf install tmux)", 'red', $usecolor);
    }

    $pharfile = class_exists('Phar') ? Phar::running(false) : '';
    $phartag = $pharfile !== '' ? ' [PHAR firmado: ' . basename($pharfile) . ']' : '';

    fwrite(STDOUT, PHP_EOL);
    fwrite(STDOUT, colorize(str_repeat('=', 79), 'cyan', $usecolor) . PHP_EOL);
    fwrite(STDOUT, colorize("  CONSOLA DE ADMINISTRACION CLI - MOODLE 5.0 - 5.3+ [v4.8]{$phartag}", 'bold', $usecolor) . PHP_EOL);
    fwrite(STDOUT, colorize("  " . UNM_DEV_WATERMARK, 'cyan', $usecolor) . PHP_EOL);
    fwrite(STDOUT, colorize(str_repeat('=', 79), 'cyan', $usecolor) . PHP_EOL);
    fwrite(STDOUT, "  Moodle        : {$siteinfo['release']}\n");
    fwrite(STDOUT, "  Sitio         : {$siteinfo['wwwroot']} (BD: {$siteinfo['dbtype']})\n");
    fwrite(STDOUT, "  Usuario OS    : {$siteinfo['os_user']} | PHP: " . PHP_VERSION . " (" . PHP_BINARY . ")\n");
    fwrite(STDOUT, "  Mantenimiento : {$maintstr}\n");
    fwrite(STDOUT, "  Tmux          : {$tmuxstr}\n");
    fwrite(STDOUT, "  Scripts       : {$installed}/{$total} disponibles en disco\n");
    fwrite(STDOUT, colorize(str_repeat('-', 79), 'cyan', $usecolor) . PHP_EOL);
}

/**
 * Imprime el menu de categorias.
 *
 * @param array $catalog
 * @param bool $usecolor
 * @return void
 */
function print_categories_menu(array $catalog, bool $usecolor): void {
    foreach ($catalog as $idx => $cat) {
        $num = $idx + 1;
        $total = count($cat['scripts']);
        $avail = 0;
        foreach ($cat['scripts'] as $sc) {
            if ($sc['exists']) {
                $avail++;
            }
        }
        $padded = sprintf('%-58s', $cat['title']);
        $label = $num === 1 ? colorize($padded, 'green', $usecolor) : $padded;
        fwrite(STDOUT, sprintf("  %d) %s [%d/%d]\n", $num, $label, $avail, $total));
    }
    fwrite(STDOUT, PHP_EOL);
}

/**
 * Aplana todas las categorias del catalogo en una unica lista.
 *
 * @param array $catalog
 * @return array
 */
function flatten_catalog(array $catalog): array {
    $all = [];
    foreach ($catalog as $cat) {
        foreach ($cat['scripts'] as $sc) {
            $all[] = $sc;
        }
    }
    return $all;
}

/**
 * Recorta texto de forma segura aun cuando la extension mbstring no esta disponible.
 *
 * @param string $text
 * @param int $width
 * @param string $marker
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

/**
 * Convierte a minusculas de forma segura aun sin extension mbstring.
 *
 * @param string $text
 * @return string
 */
function safe_strtolower(string $text): string {
    return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
}

/**
 * Busca scripts por nombre o descripcion (case-insensitive).
 *
 * @param array $catalog
 * @param string $query
 * @return array
 */
function search_catalog(array $catalog, string $query): array {
    $q = safe_strtolower($query);
    $matches = [];
    foreach ($catalog as $cat) {
        foreach ($cat['scripts'] as $sc) {
            if (
                str_contains(safe_strtolower($sc['relpath']), $q) ||
                str_contains(safe_strtolower($sc['description']), $q)
            ) {
                $matches[] = $sc;
            }
        }
    }
    return $matches;
}

/**
 * Valida que el script objetivo resida estrictamente dentro de $clidir (con separador de directorio).
 *
 * @param string $abspath
 * @param string $clidir
 * @return string|null Ruta real validada o null si es insegura.
 */
function validate_script_path_inside_clidir(string $abspath, string $clidir): ?string {
    $realtarget = realpath($abspath);
    $realbase = realpath($clidir);
    if ($realtarget === false || $realbase === false || !is_file($realtarget) || !is_readable($realtarget)) {
        return null;
    }
    $prefix = rtrim($realbase, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (!str_starts_with($realtarget, $prefix)) {
        return null;
    }
    return $realtarget;
}

/**
 * Tokenizador seguro tipo shell para argumentos CLI (soporta comillas simples, dobles y escapes).
 * No ejecuta shell ni evalua expresiones.
 *
 * @param string $input
 * @return array{0: string[], 1: string|null} [tokens, error]
 */
function tokenize_cli_args(string $input): array {
    $tokens = [];
    $current = '';
    $intoken = false;
    $quote = null; // null | "'" | '"'
    $len = strlen($input);

    for ($i = 0; $i < $len; $i++) {
        $ch = $input[$i];

        if ($quote === "'") {
            if ($ch === "'") {
                $quote = null;
            } else {
                $current .= $ch;
            }
            continue;
        }

        if ($quote === '"') {
            if ($ch === '"') {
                $quote = null;
            } else if ($ch === '\\' && $i + 1 < $len && in_array($input[$i + 1], ['"', '\\'], true)) {
                $i++;
                $current .= $input[$i];
            } else {
                $current .= $ch;
            }
            continue;
        }

        // Fuera de comillas.
        if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") {
            if ($intoken) {
                $tokens[] = $current;
                $current = '';
                $intoken = false;
            }
            continue;
        }

        if ($ch === "'" || $ch === '"') {
            $quote = $ch;
            $intoken = true;
            continue;
        }

        if ($ch === '\\') {
            if ($i + 1 >= $len) {
                return [[], 'Barra invertida (\) suelta al final de la linea.'];
            }
            $i++;
            $current .= $input[$i];
            $intoken = true;
            continue;
        }

        $current .= $ch;
        $intoken = true;
    }

    if ($quote !== null) {
        return [[], "Comilla sin cerrar ({$quote})."];
    }

    if ($intoken) {
        $tokens[] = $current;
    }

    return [$tokens, null];
}

/**
 * Enmascara valores de parametros sensibles (contrasenas, claves, tokens) antes de imprimir/loguear.
 *
 * @param string $scriptrelpath
 * @param string[] $args
 * @return string[]
 */
function sanitize_args_for_log(string $scriptrelpath, array $args): array {
    $sanitized = [];
    $masknext = false;
    $cfgnamesensitive = false;
    $sensitivepattern = '/pass|pwd|secret|token|key/i';

    // Detectar en cfg.php si --name apunta a una clave sensible (ej. smtppass).
    if ($scriptrelpath === 'cfg.php') {
        foreach ($args as $idx => $arg) {
            if (preg_match('/^--name=(.+)$/', $arg, $m) && preg_match($sensitivepattern, $m[1])) {
                $cfgnamesensitive = true;
            } else if (($arg === '--name' || $arg === '-n') && isset($args[$idx + 1]) && preg_match($sensitivepattern, $args[$idx + 1])) {
                $cfgnamesensitive = true;
            }
        }
    }

    foreach ($args as $arg) {
        $cleanarg = preg_replace('/[\r\n\x00-\x1F\x7F]/', ' ', $arg);

        if ($masknext) {
            $sanitized[] = '***REDACTED***';
            $masknext = false;
            continue;
        }

        if (preg_match('/^(--?[a-z0-9_-]+)=(.*)$/i', $cleanarg, $m)) {
            $flag = $m[1];
            if (
                preg_match($sensitivepattern, $flag) ||
                ($cfgnamesensitive && in_array($flag, ['--set', '-s'], true))
            ) {
                $sanitized[] = $flag . '=***REDACTED***';
            } else {
                $sanitized[] = $cleanarg;
            }
            continue;
        }

        if (
            preg_match('/^--?[a-z0-9_-]+$/i', $cleanarg) &&
            (
                preg_match($sensitivepattern, $cleanarg) ||
                ($cfgnamesensitive && in_array($cleanarg, ['--set', '-s'], true))
            )
        ) {
            $sanitized[] = $cleanarg;
            $masknext = true;
            continue;
        }

        $sanitized[] = $cleanarg;
    }

    return $sanitized;
}

/**
 * Resuelve la ruta segura para el log de auditoria de ejecuciones.
 *
 * @param string|null $custompath
 * @param int|null $euid
 * @return string|null
 */
function resolve_history_file(?string $custompath, ?int $euid): ?string {
    if ($custompath !== null && trim($custompath) !== '') {
        return trim($custompath);
    }
    $home = getenv('HOME');
    if (is_string($home) && $home !== '' && is_dir($home) && is_writable($home)) {
        return rtrim($home, '/\\') . DIRECTORY_SEPARATOR . '.moodle_cli_console.log';
    }
    $suffix = $euid !== null ? (string)$euid : 'cli';
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . "moodle_cli_console_{$suffix}.log";
}

/**
 * Agrega una entrada JSONL al archivo de historial con permisos seguros (0600) y LOCK_EX.
 *
 * @param string|null $historyfile
 * @param array $entry
 * @return void
 */
function append_history_log(?string $historyfile, array $entry): void {
    if ($historyfile === null || $historyfile === '') {
        return;
    }
    if (file_exists($historyfile) && is_link($historyfile)) {
        return; // Evitar symlink attack.
    }
    $dir = dirname($historyfile);
    if (!is_dir($dir) || !is_writable($dir)) {
        return;
    }
    $isnew = !file_exists($historyfile);
    $fp = @fopen($historyfile, 'ab');
    if ($fp === false) {
        return;
    }
    if (flock($fp, LOCK_EX)) {
        if ($isnew) {
            @chmod($historyfile, 0600);
        }
        fwrite($fp, json_encode($entry, JSON_UNESCAPED_UNICODE) . PHP_EOL);
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
}

/**
 * Muestra el historial de comandos ejecutados durante la sesion actual.
 *
 * @param array $sessionhistory
 * @param string|null $historyfile
 * @param bool $usecolor
 * @return void
 */
function show_session_history(array $sessionhistory, ?string $historyfile, bool $usecolor): void {
    fwrite(STDOUT, PHP_EOL . colorize("=== Historial de la sesion ===", 'bold', $usecolor) . PHP_EOL);
    if (empty($sessionhistory)) {
        fwrite(STDOUT, "  (Aun no se ha ejecutado ningun script en esta sesion.)\n");
    } else {
        foreach ($sessionhistory as $i => $h) {
            $argsstr = empty($h['args']) ? '' : ' ' . implode(' ', $h['args']);
            fwrite(
                STDOUT,
                sprintf(
                    "  %2d) [%s] %s%s -> exit=%d (%ss)\n",
                    $i + 1,
                    $h['timestamp'],
                    $h['script'],
                    $argsstr,
                    $h['exit_code'],
                    $h['duration_s']
                )
            );
        }
    }
    if ($historyfile !== null) {
        fwrite(STDOUT, "Archivo de auditoria: {$historyfile}\n");
    }
    prompt_line("Presione Enter para volver...");
}

/**
 * Solicita limite de memoria opcional para el subproceso PHP.
 *
 * @param bool $usecolor
 * @param string $default
 * @return string|null|false Null si usa valor por defecto de php.ini, false si se cancelo/EOF.
 */
function prompt_memory_limit(bool $usecolor, string $default = '') {
    $hint = $default !== '' ? "Enter = {$default}" : "Enter = defecto php.ini";
    $val = prompt_line("Limite de memoria PHP -d memory_limit (ej. 512M, 2G; {$hint}): ");
    if ($val === null) {
        return false;
    }
    $val = trim($val);
    if ($val === '') {
        return $default !== '' ? $default : null;
    }
    if (!preg_match('/^(?:-1|\d+[KMG]?)$/i', $val)) {
        fwrite(STDOUT, colorize("Formato invalido para memory_limit: '{$val}'. Use ej. 512M o 2G." . PHP_EOL, 'red', $usecolor));
        return false;
    }
    return $val;
}

/**
 * Lee una linea desde STDIN devolviendo null ante EOF (Ctrl+D).
 *
 * @param string $prompt
 * @return string|null
 */
function prompt_line(string $prompt): ?string {
    fwrite(STDOUT, $prompt);
    fflush(STDOUT);
    $line = fgets(STDIN);
    if ($line === false) {
        return null;
    }
    return rtrim($line, "\r\n");
}

/**
 * Formatea la etiqueta visual de nivel de riesgo.
 *
 * @param string $risk
 * @param bool $usecolor
 * @return string
 */
function format_risk_badge(string $risk, bool $usecolor): string {
    switch ($risk) {
        case 'SEGURO':
            return colorize('[SEGURO]     ', 'green', $usecolor);
        case 'MODERADO':
            return colorize('[MODERADO]   ', 'yellow', $usecolor);
        case 'DESTRUCTIVO':
            return colorize('[DESTRUCTIVO]', 'red', $usecolor);
        case 'INSTALACION':
            return colorize('[INSTALACION]', 'magenta', $usecolor);
        default:
            return colorize('[CUSTOM]     ', 'cyan', $usecolor);
    }
}

/**
 * Aplica color ANSI si la salida es TTY y los colores estan habilitados.
 *
 * @param string $text
 * @param string $color
 * @param bool $usecolor
 * @return string
 */
function colorize(string $text, string $color, bool $usecolor): string {
    if (!$usecolor) {
        return $text;
    }
    $codes = [
        'bold' => '1',
        'red' => '31',
        'green' => '32',
        'yellow' => '33',
        'cyan' => '36',
        'magenta' => '35',
    ];
    if (!isset($codes[$color])) {
        return $text;
    }
    return "\033[{$codes[$color]}m{$text}\033[0m";
}

/**
 * Obtiene el UID efectivo del sistema operativo (portable si ext-posix no esta cargada).
 *
 * @return int|null
 */
function get_current_os_uid(): ?int {
    if (function_exists('posix_geteuid')) {
        return posix_geteuid();
    }
    if (DIRECTORY_SEPARATOR === '/' && function_exists('getmyuid')) {
        $uid = getmyuid();
        return is_int($uid) ? $uid : null;
    }
    return null;
}

/**
 * Obtiene el nombre del usuario OS actual.
 *
 * @return string
 */
function get_current_os_username(): string {
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $pw = posix_getpwuid(posix_geteuid());
        if (is_array($pw) && !empty($pw['name'])) {
            return (string)$pw['name'];
        }
    }
    $user = get_current_user();
    return $user !== '' ? $user : 'desconocido';
}

/**
 * Parsea las opciones CLI propias de moodle_cli_console.php.
 *
 * @param string[] $argv
 * @return array
 */
function parse_console_own_options(array $argv): array {
    $opts = [
        'help' => false,
        'no_color' => false,
        'allow_root' => false,
        'history_file' => null,
        'tmux' => false,
        'tmux_session' => null,
        'tmux_detach' => false,
    ];

    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if ($arg === '-h' || $arg === '--help') {
            $opts['help'] = true;
        } else if ($arg === '--no-color') {
            $opts['no_color'] = true;
        } else if ($arg === '--allow-root') {
            $opts['allow_root'] = true;
        } else if ($arg === '--tmux') {
            $opts['tmux'] = true;
        } else if ($arg === '--tmux-detach') {
            $opts['tmux_detach'] = true;
        } else if (str_starts_with($arg, '--tmux-session=')) {
            $opts['tmux_session'] = substr($arg, strlen('--tmux-session='));
        } else if (str_starts_with($arg, '--history-file=')) {
            $opts['history_file'] = substr($arg, strlen('--history-file='));
        } else {
            fwrite(STDERR, "Opcion desconocida: '{$arg}'. Use --help para ver las opciones.\n");
            exit(2);
        }
    }

    return $opts;
}

/**
 * Imprime la ayuda de la consola interactiva.
 *
 * @return void
 */
function print_console_help(): void {
    $help = <<<'EOT'
Consola Interactiva CLI para Administracion de Moodle 5.x.

Uso:
  sudo -u www-data php admin/cli/moodle_cli_console.php [OPCIONES]
  sudo -u www-data php admin/cli/moodle_cli_console.php --tmux

Opciones:
  --tmux                  Relanza la consola completa dentro de una sesion persistente de tmux.
  --tmux-session=NOMBRE   Nombre personalizado de la sesion tmux (solo letras, numeros, '-' y '_').
  --tmux-detach           Junto con --tmux, inicia la sesion en segundo plano sin adjuntar.
  --history-file=RUTA     Archivo JSONL donde registrar el historial de ejecuciones (permisos 0600).
  --no-color              Desactiva colores ANSI en la consola.
  --allow-root            Permite ejecutar como root (NO recomendado).
  -h, --help              Muestra esta ayuda.

Funciones tmux integradas:
  - Desde el menu principal presione 't' para listar, monitorear (ultimas 40 lineas), adjuntar o cerrar sesiones tmux.
  - Desde cualquier script (propio o core) elija la opcion 4 para lanzarlo en su propia sesion tmux (remain-on-exit=on).

Como agregar nuevos scripts propios:
  Guarde cualquier script CLI nuevo (con define('CLI_SCRIPT', true);) en:
    - <moodle_root>/admin/cli/mi_nuevo_script.php
    - o <moodle_root>/admin/cli/custom/mi_nuevo_script.php
  La consola lo autodescubrira automaticamente y extraera su descripcion del PHPDoc.
EOT;
    fwrite(STDOUT, $help . PHP_EOL);
}

// =============================================================================
// Subsistema integrado de sesiones tmux (lanzamiento, monitoreo y gestion).
// =============================================================================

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
 * Comprueba si existe una sesion tmux con nombre exacto.
 *
 * @param string $tmuxbin
 * @param string $sessionname
 * @return bool
 */
function tmux_session_exists(string $tmuxbin, string $sessionname): bool {
    $pipes = [];
    $proc = proc_open(
        [$tmuxbin, 'has-session', '-t', '=' . $sessionname],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($proc)) {
        return false;
    }
    foreach ($pipes as $p) {
        if (is_resource($p)) {
            fclose($p);
        }
    }
    return proc_close($proc) === 0;
}

/**
 * Relanza la propia consola moodle_cli_console.php dentro de una sesion tmux.
 *
 * @param string $sessionname
 * @param bool $detach
 * @param string[] $argv
 * @return void
 */
function relaunch_console_in_tmux(string $sessionname, bool $detach, array $argv): void {
    if (getenv('TMUX') !== false && getenv('TMUX') !== '') {
        fwrite(STDOUT, "Nota: Ya se encuentra dentro de una sesion tmux activa. Continuando sin anidar.\n");
        return;
    }

    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $sessionname)) {
        fwrite(STDERR, "Nombre invalido para --tmux-session: '{$sessionname}'. Use solo letras, numeros, '-' y '_'.\n");
        exit(2);
    }

    $tmuxbin = find_tmux_binary();
    if ($tmuxbin === null) {
        fwrite(STDERR, "Error: 'tmux' no esta instalado. Instalelo con 'sudo apt install tmux' o 'sudo dnf install tmux'.\n");
        exit(2);
    }

    $osuser = get_current_os_username();
    if (tmux_session_exists($tmuxbin, $sessionname)) {
        fwrite(
            STDERR,
            "Ya existe una sesion tmux llamada '{$sessionname}'.\n" .
            "Para reconectarse: sudo -u {$osuser} tmux attach -t {$sessionname}\n"
        );
        exit(2);
    }

    $pharfile = class_exists('Phar') ? Phar::running(false) : '';
    $scriptpath = $pharfile !== '' ? $pharfile : realpath(__FILE__);
    if ($scriptpath === false) {
        fwrite(STDERR, "Error: No se pudo resolver la ruta de moodle_cli_console.php.\n");
        exit(2);
    }

    $childargv = [PHP_BINARY, $scriptpath];
    if ($pharfile !== '') {
        $childargv[] = defined('UNM_PHAR_SUBCOMMAND') ? (string)UNM_PHAR_SUBCOMMAND : 'console';
    }
    $count = count($argv);
    for ($i = 1; $i < $count; $i++) {
        $arg = $argv[$i];
        if ($arg === '--tmux' || $arg === '--tmux-detach' || str_starts_with($arg, '--tmux-session=')) {
            continue;
        }
        $childargv[] = $arg;
    }

    $workdir = getcwd() ?: dirname($scriptpath, 2);

    // Pasar multiples argumentos separados (['sleep', '10'] y ...$childargv) hace que tmux use execvp() directo
    // sin invocar el shell de login de www-data (/usr/sbin/nologin) y aplica la barra institucional antes de lanzar.
    $safechildargv = array_map(static fn(string $a): string => $a === ';' ? '\;' : $a, $childargv);
    $createcmd = array_merge(
        [
            $tmuxbin,
            'new-session', '-d',
            '-s', $sessionname,
            '-c', $workdir,
            '--', 'sleep', '10',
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
        fwrite(STDERR, "Error: No se pudo crear la sesion tmux '{$sessionname}'.\n");
        exit(2);
    }

    fwrite(STDOUT, "Consola iniciada en sesion tmux: {$sessionname}\n");
    fwrite(STDOUT, "  - Reconectar: sudo -u {$osuser} tmux attach -t {$sessionname}\n");
    fwrite(STDOUT, "  - Despegar  : Ctrl+B y luego D\n");

    $istty = function_exists('stream_isatty') && stream_isatty(STDIN) && stream_isatty(STDOUT);
    if ($detach || !$istty) {
        exit(0);
    }

    $pipes = [];
    $attach = proc_open([$tmuxbin, 'attach-session', '-t', '=' . $sessionname], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    exit(is_resource($attach) ? proc_close($attach) : 0);
}

/**
 * Pregunta en los asistentes guiados si se desea lanzar en una sesion tmux dedicada.
 *
 * @param bool $defaultyes True cuando se eligio --execute (recomendado usar tmux).
 * @param bool $usecolor
 * @return bool|null Null si el usuario cancelo con EOF.
 */
function prompt_use_tmux_for_wizard(bool $defaultyes, bool $usecolor): ?bool {
    if (find_tmux_binary() === null) {
        return false;
    }
    $hint = $defaultyes ? '[S/n]' : '[s/N]';
    $resp = prompt_line(
        colorize("Ejecutar en sesion tmux dedicada (remain-on-exit=on, ideal para procesos largos)? {$hint}: ", 'cyan', $usecolor)
    );
    if ($resp === null) {
        return null;
    }
    $val = strtolower(trim($resp));
    if ($val === '') {
        return $defaultyes;
    }
    return in_array($val, ['s', 'si', 'y', 'yes'], true);
}

/**
 * Lanza cualquier script del catalogo dentro de su propia sesion tmux dedicada.
 *
 * @param array $script
 * @param string[] $args
 * @param string|null $memorylimit
 * @param string $clidir
 * @param string|null $historyfile
 * @param array $sessionhistory
 * @param bool $usecolor
 * @return void
 */
function launch_script_in_tmux_interactive(
    array $script,
    array $args,
    ?string $memorylimit,
    string $clidir,
    ?string $historyfile,
    array &$sessionhistory,
    bool $usecolor
): void {
    $tmuxbin = find_tmux_binary();
    if ($tmuxbin === null) {
        fwrite(
            STDOUT,
            colorize("Error: 'tmux' no esta instalado. Instalelo con 'sudo apt install tmux' o 'sudo dnf install tmux'." . PHP_EOL, 'red', $usecolor)
        );
        return;
    }

    unm_verify_watermark_integrity();
    $inv = resolve_script_invocation($script, $clidir);
    if ($inv === null) {
        fwrite(STDOUT, colorize("Seguridad: Ruta de script rechazada: {$script['abspath']}" . PHP_EOL, 'red', $usecolor));
        return;
    }

    // Construir nombre por defecto limpio para la sesion.
    $slug = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo($script['relpath'], PATHINFO_FILENAME));
    $slug = trim((string)$slug, '-');
    $defaultname = substr('moodle-' . ($slug !== '' ? $slug : 'job'), 0, 45) . '-' . date('His');

    $customname = prompt_line("Nombre de sesion tmux (Enter = {$defaultname}): ");
    if ($customname === null) {
        return;
    }
    $sessionname = trim($customname) !== '' ? trim($customname) : $defaultname;
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $sessionname)) {
        fwrite(STDOUT, colorize("Nombre invalido: use solo letras, numeros, '-' y '_' (max. 64)." . PHP_EOL, 'red', $usecolor));
        return;
    }
    if (tmux_session_exists($tmuxbin, $sessionname)) {
        fwrite(STDOUT, colorize("Ya existe una sesion tmux llamada '{$sessionname}'. Elija otro nombre." . PHP_EOL, 'yellow', $usecolor));
        return;
    }

    // Construir argv del hijo eliminando cualquier flag --tmux duplicado.
    $cmd = [PHP_BINARY];
    if ((int)ini_get('max_input_vars') < 5000) {
        $cmd[] = '-d';
        $cmd[] = 'max_input_vars=5000';
    }
    if ($memorylimit !== null && $memorylimit !== '') {
        if (!preg_match('/^(?:-1|\d+[KMG]?)$/i', $memorylimit)) {
            fwrite(STDOUT, colorize("Valor invalido de memory_limit: '{$memorylimit}'." . PHP_EOL, 'red', $usecolor));
            return;
        }
        $cmd[] = '-d';
        $cmd[] = 'memory_limit=' . $memorylimit;
    }
    foreach ($inv['cmd'] as $targetpart) {
        $cmd[] = $targetpart;
    }
    foreach ($args as $a) {
        if ($a === '--tmux' || $a === '--tmux-detach' || str_starts_with($a, '--tmux-session=')) {
            continue;
        }
        $cmd[] = $a;
    }

    $sanitizedargs = sanitize_args_for_log($script['relpath'], $args);
    $preview = PHP_BINARY .
        ($memorylimit !== null && $memorylimit !== '' ? " -d memory_limit={$memorylimit}" : '') .
        ' ' . $inv['label'] .
        (empty($sanitizedargs) ? '' : ' ' . implode(' ', $sanitizedargs));

    $issafe = in_array('--help', $args, true) || in_array('-h', $args, true) || in_array('--dry-run', $args, true);
    $needsconfirm = !$issafe && in_array($script['risk'], ['DESTRUCTIVO', 'INSTALACION', 'CUSTOM'], true);

    fwrite(STDOUT, PHP_EOL . colorize("Sesion tmux : ", 'bold', $usecolor) . $sessionname . PHP_EOL);
    fwrite(STDOUT, colorize("Comando     : ", 'bold', $usecolor) . $preview . PHP_EOL);

    if ($needsconfirm) {
        $confirm = prompt_line(
            colorize("ATENCION [{$script['risk']}]: Escriba 'SI' (en mayusculas) para lanzar en tmux: ", 'red', $usecolor)
        );
        if ($confirm === null || trim($confirm) !== 'SI') {
            fwrite(STDOUT, colorize("Cancelado por el usuario." . PHP_EOL, 'yellow', $usecolor));
            return;
        }
    }

    $workdir = is_dir(dirname($clidir, 2)) ? dirname($clidir, 2) : $clidir;

    // Pasar multiples argumentos separados (['sleep', '10'] y ...$cmd) hace que tmux ejecute
    // directamente via execvp() SIN invocar el login shell de www-data (/usr/sbin/nologin).
    $safechildargv = array_map(static fn(string $a): string => $a === ';' ? '\;' : $a, $cmd);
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
        fwrite(STDOUT, colorize("Error: No se pudo crear la sesion tmux '{$sessionname}'." . PHP_EOL, 'red', $usecolor));
        return;
    }

    $osuser = get_current_os_username();
    fwrite(STDOUT, colorize("Sesion tmux '{$sessionname}' lanzada correctamente (remain-on-exit=on)." . PHP_EOL, 'green', $usecolor));
    fwrite(STDOUT, "  - Reconectar : sudo -u {$osuser} tmux attach -t {$sessionname}\n");
    fwrite(STDOUT, "  - Monitorear : Presione 't' en el menu principal de esta consola.\n");

    // Registrar lanzamiento en historial de auditoria.
    $entry = [
        'timestamp' => gmdate('c'),
        'user' => $osuser,
        'script' => $script['relpath'],
        'args' => $sanitizedargs,
        'memory_limit' => $memorylimit,
        'tmux_session' => $sessionname,
        'exit_code' => 0,
        'duration_s' => 0.0,
    ];
    $sessionhistory[] = $entry;
    append_history_log($historyfile, $entry);

    $wantattach = prompt_line(
        "Desea entrar ahora a la sesion '{$sessionname}'? (Ctrl+B luego D para salir; Ctrl+B luego X y Y para cerrar al terminar) [s/N]: "
    );
    if ($wantattach !== null && in_array(strtolower(trim($wantattach)), ['s', 'si', 'y', 'yes'], true)) {
        attach_or_switch_tmux($tmuxbin, $sessionname, $usecolor);
    }
}

/**
 * Lista las sesiones tmux activas del usuario OS actual.
 *
 * @return array[] Lista de sesiones con metadatos (name, windows, attached, dead, dead_status).
 */
function list_tmux_sessions(): array {
    $tmuxbin = find_tmux_binary();
    if ($tmuxbin === null) {
        return [];
    }

    $format = "#{session_name}\t#{session_windows}\t#{session_attached}\t#{pane_dead}\t#{pane_dead_status}";
    $pipes = [];
    $proc = proc_open(
        [$tmuxbin, 'list-sessions', '-F', $format],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($proc)) {
        return [];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0 || !is_string($out) || trim($out) === '') {
        return [];
    }

    $sessions = [];
    foreach (preg_split('/\R/', trim($out)) as $line) {
        $parts = explode("\t", $line);
        if (count($parts) >= 5) {
            $sessions[] = [
                'name' => $parts[0],
                'windows' => (int)$parts[1],
                'attached' => ((int)$parts[2]) > 0,
                'dead' => ((int)$parts[3]) > 0,
                'dead_status' => $parts[4],
            ];
        }
    }
    return $sessions;
}

/**
 * Menu interactivo para listar, monitorear (capture-pane), adjuntar o cerrar sesiones tmux.
 *
 * @param bool $usecolor
 * @return void
 */
function manage_tmux_sessions_menu(bool $usecolor): void {
    $tmuxbin = find_tmux_binary();
    if ($tmuxbin === null) {
        fwrite(
            STDOUT,
            colorize("Error: 'tmux' no esta instalado en este servidor (instale con 'sudo apt install tmux' o 'sudo dnf install tmux')." . PHP_EOL, 'red', $usecolor)
        );
        prompt_line("Presione Enter para volver...");
        return;
    }

    $osuser = get_current_os_username();

    while (true) {
        $sessions = list_tmux_sessions();
        fwrite(STDOUT, PHP_EOL . colorize("=== Gestor de sesiones tmux (usuario: {$osuser}) ===", 'bold', $usecolor) . PHP_EOL);

        if (empty($sessions)) {
            fwrite(STDOUT, "  (No hay sesiones tmux activas para el usuario '{$osuser}'.)\n");
            prompt_line("Presione Enter para volver...");
            return;
        }

        foreach ($sessions as $idx => $s) {
            $num = $idx + 1;
            if ($s['dead']) {
                $state = colorize("FINALIZADA (exit={$s['dead_status']})", 'yellow', $usecolor);
            } else {
                $state = colorize('EN EJECUCION', 'green', $usecolor);
            }
            $att = $s['attached'] ? ' [adjunta]' : '';
            fwrite(STDOUT, sprintf("  %2d) %-36s | %s%s\n", $num, $s['name'], $state, $att));
        }

        $sel = prompt_line(
            colorize("Seleccione sesion [1-" . count($sessions) . "], 'r' refrescar o '0'/Enter volver: ", 'cyan', $usecolor)
        );
        if ($sel === null || trim($sel) === '' || trim($sel) === '0') {
            return;
        }
        $sel = trim($sel);
        if (strtolower($sel) === 'r') {
            continue;
        }
        if (!ctype_digit($sel) || !isset($sessions[(int)$sel - 1])) {
            fwrite(STDOUT, colorize("Seleccion invalida." . PHP_EOL, 'yellow', $usecolor));
            continue;
        }

        $target = $sessions[(int)$sel - 1];
        $sname = $target['name'];

        fwrite(STDOUT, PHP_EOL . colorize("Sesion seleccionada: {$sname}", 'bold', $usecolor) . PHP_EOL);
        fwrite(STDOUT, "  1) Ver ultimas 40 lineas de salida (sin salir de esta consola)\n");
        fwrite(STDOUT, "  2) Entrar/Adjuntar a la sesion (Ctrl+B luego D para despegar)\n");
        fwrite(STDOUT, "  3) Cerrar / eliminar sesion (kill-session)\n");
        fwrite(STDOUT, "  0) Volver\n");

        $act = prompt_line(colorize("Accion [0-3]: ", 'cyan', $usecolor));
        if ($act === null) {
            return;
        }
        $act = trim($act);

        if ($act === '1') {
            fwrite(STDOUT, PHP_EOL . str_repeat('-', 79) . PHP_EOL);
            $pipes = [];
            $proc = proc_open(
                [$tmuxbin, 'capture-pane', '-p', '-t', $sname . ':', '-S', '-40'],
                [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR],
                $pipes
            );
            if (is_resource($proc)) {
                fclose($pipes[0]);
                proc_close($proc);
            }
            fwrite(STDOUT, str_repeat('-', 79) . PHP_EOL);
            prompt_line("Presione Enter para continuar...");
        } else if ($act === '2') {
            attach_or_switch_tmux($tmuxbin, $sname, $usecolor);
        } else if ($act === '3') {
            $confirm = prompt_line(colorize("Confirmar cierre de sesion '{$sname}'? Escriba 'SI': ", 'red', $usecolor));
            if ($confirm !== null && trim($confirm) === 'SI') {
                $pipes = [];
                $proc = proc_open([$tmuxbin, 'kill-session', '-t', '=' . $sname], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
                if (is_resource($proc) && proc_close($proc) === 0) {
                    fwrite(STDOUT, colorize("Sesion '{$sname}' eliminada." . PHP_EOL, 'green', $usecolor));
                }
            }
        }
    }
}

/**
 * Adjunta la terminal a una sesion tmux (o usa switch-client si ya se encuentra dentro de tmux).
 *
 * @param string $tmuxbin
 * @param string $sessionname
 * @param bool $usecolor
 * @return void
 */
function attach_or_switch_tmux(string $tmuxbin, string $sessionname, bool $usecolor): void {
    $intmux = (getenv('TMUX') !== false && getenv('TMUX') !== '');
    $cmd = $intmux
        ? [$tmuxbin, 'switch-client', '-t', '=' . $sessionname]
        : [$tmuxbin, 'attach-session', '-t', '=' . $sessionname];

    unm_restore_sticky_footer(true);
    $pipes = [];
    $proc = proc_open($cmd, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    if (!is_resource($proc)) {
        unm_init_sticky_footer($usecolor, false);
        fwrite(STDOUT, colorize("No se pudo adjuntar a la sesion '{$sessionname}'." . PHP_EOL, 'red', $usecolor));
        return;
    }
    proc_close($proc);
    restore_tty_sanity();
    unm_init_sticky_footer($usecolor, false);
}
