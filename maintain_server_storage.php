#!/usr/bin/env php
<?php
/**
 * Mantenimiento de almacenamiento, rotacion de cron y retencion de backups - Moodle 4.x / 5.x (UNM) [v4.8].
 *
 * Modulo seguro, idempotente y auditable para servidores Linux (Debian/Ubuntu + Apache2 + PostgreSQL/MariaDB):
 *  1. preflight_check()      : valida privilegios, entorno Moodle, rutas y espacio libre (df) previo.
 *  2. setup_logrotate_cron() : genera/respalda /etc/logrotate.d/campus_cron (con su www-data www-data) y valida con logrotate -d.
 *  3. clean_moodle_caches()  : ejecuta purge_caches.php como usuario web, audita cron y (solo con flag) limpia temp/trashdir antiguos.
 *                              PROHIBIDO tocar moodledata/filedir.
 *  4. manage_backups()       : valida integridad con pg_restore -l en /BACKUP/DB, aplica retencion (--keep-backups),
 *                              resguarda preserved_custom_cli/ antes de tocar moodle-upgrade-* y exige --yes-delete-backups.
 *  5. postflight_report()    : compara espacio antes/despues, escribe log de auditoria y muestra tabla resumen.
 *
 * Modo por defecto: --dry-run (100% no destructivo).
 *
 * @package    local_unm_cli
 * @copyright  Direccion de Entornos Virtuales - Universidad Nacional de Moreno
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
    }
    exit("Acceso denegado: este script solo puede ejecutarse desde la linea de comandos (CLI).\n");
}

// =============================================================================
// Marca de agua institucional inalterable y compatibilidad PHP 7.4+.
// =============================================================================
if (!defined('UNM_DEV_WATERMARK')) {
    define('UNM_DEV_WATERMARK', 'Desarrollado por la Dirección de Entornos Virtuales de la Universidad Nacional de Moreno');
}
if (!defined('UNM_DEV_WATERMARK_SHA256')) {
    define('UNM_DEV_WATERMARK_SHA256', '8ae2508807b0d0f925c3dd5172fe7911ccb90df6996f2d54ec08542c6ab8cbf8');
}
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
if (!function_exists('safe_strimwidth')) {
    function safe_strimwidth(string $str, int $start, int $width, string $trimmarker = ''): string {
        if (function_exists('mb_strimwidth')) {
            return mb_strimwidth($str, $start, $width, $trimmarker, 'UTF-8');
        }
        $slice = substr($str, $start);
        if (strlen($slice) <= $width) {
            return $slice;
        }
        $keep = max(0, $width - strlen($trimmarker));
        return substr($slice, 0, $keep) . $trimmarker;
    }
}

unm_verify_watermark_integrity();

// Registro de archivos temporales para limpieza automatica al finalizar (equivalente a trap EXIT).
$GLOBALS['UNM_MAINT_TEMP_FILES'] = [];
register_shutdown_function(static function (): void {
    foreach ($GLOBALS['UNM_MAINT_TEMP_FILES'] as $tmp) {
        if (is_string($tmp) && $tmp !== '' && is_file($tmp)) {
            @unlink($tmp);
        }
    }
});

// =============================================================================
// Punto de entrada principal
// =============================================================================
$opts = parse_cli_options($argv);

if ($opts['help']) {
    print_help();
    exit(0);
}

if ($opts['tmux'] && (getenv('TMUX') === false || getenv('TMUX') === '')) {
    relaunch_in_tmux($argv, $opts);
}

$audit = [
    'started_at' => date('Y-m-d H:i:s'),
    'mode' => $opts['apply'] ? 'APPLY' : 'DRY-RUN',
    'entries' => [],
    'warnings' => [],
    'errors' => [],
    'bytes_reclaimable' => 0,
    'bytes_freed' => 0,
];

out_heading("Mantenimiento de Almacenamiento, Cron y Backups - Moodle 4.x/5.x [v4.8] [" . ($opts['apply'] ? 'EJECUCION REAL --apply' : 'SIMULACION --dry-run') . "]");
out_line("  " . UNM_DEV_WATERMARK);
out_separator();

// 1. Pre-flight
$ctx = preflight_check($opts, $audit);
if (!$ctx['ok']) {
    foreach ($audit['errors'] as $err) {
        out_error($err);
    }
    postflight_report($ctx, $opts, [], $audit, 2);
    exit(2);
}

$results = [
    'logrotate' => ['status' => 'OMITIDO', 'detail' => 'Omitido por --skip-logrotate'],
    'caches' => ['status' => 'OMITIDO', 'detail' => 'Omitido por --skip-caches'],
    'backups_db' => ['status' => 'OMITIDO', 'detail' => 'Omitido por --skip-backups'],
    'backups_upgrade' => ['status' => 'OMITIDO', 'detail' => 'Omitido por --skip-backups'],
];

// 2. Logrotate de cron
if (!$opts['skip_logrotate']) {
    $results['logrotate'] = setup_logrotate_cron($ctx, $opts, $audit);
}

// 3. Caches de Moodle y limpieza opcional de temp/trashdir (filedir protegido)
if (!$opts['skip_caches']) {
    $results['caches'] = clean_moodle_caches($ctx, $opts, $audit);
}

// 4. Retencion de backups (/BACKUP/DB y moodle-upgrade-*)
if (!$opts['skip_backups']) {
    [$results['backups_db'], $results['backups_upgrade']] = manage_backups($ctx, $opts, $audit);
}

// 5. Post-flight, auditoria y tabla resumen
$exitcode = !empty($audit['errors']) ? 2 : (!empty($audit['warnings']) ? 1 : 0);
postflight_report($ctx, $opts, $results, $audit, $exitcode);
exit($exitcode);

// =============================================================================
// 1. PRE-FLIGHT CHECK
// =============================================================================

/**
 * Valida privilegios, rutas de Moodle/cron/backups y registra espacio en disco previo.
 *
 * @param array $opts
 * @param array $audit
 * @return array
 */
function preflight_check(array $opts, array &$audit): array {
    out_section("[1/5] Pre-flight: privilegios, entorno Moodle y espacio libre");

    $isroot = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : false;
    $currentuser = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
        ? ((posix_getpwuid(posix_geteuid())['name'] ?? 'desconocido'))
        : (get_current_user() ?: 'desconocido');

    $moodleroot = resolve_moodle_root($opts['moodle_root']);
    $cfg = ($moodleroot !== null) ? parse_moodle_config_safe($moodleroot . '/config.php') : [];
    $dataroot = isset($cfg['dataroot']) ? rtrim((string)$cfg['dataroot'], '/') : '';
    $webuser = detect_web_user($opts['web_user'], $moodleroot);
    $webgroup = detect_user_group($webuser);
    $phpbin = detect_best_php_binary();

    $cronlog = $opts['cron_log'];
    $cronlogsource = 'parametro --cron-log';
    if ($cronlog === '') {
        $detected = detect_cron_log_from_crontab($webuser);
        if ($detected !== null) {
            $cronlog = $detected;
            $cronlogsource = "crontab de {$webuser}";
        } else {
            $cronlog = '/log/campus_cron.txt';
            $cronlogsource = 'defecto (/log/campus_cron.txt)';
        }
    }

    $backupdbdir = rtrim($opts['backup_db_dir'], '/');
    $upgradebackupsdirs = [];
    $primaryupg = rtrim($opts['upgrade_backups_dir'], '/');
    if ($primaryupg !== '') {
        $upgradebackupsdirs[] = $primaryupg;
    }
    if ($dataroot !== '' && is_dir($dataroot . '/moodle_upgrade_backups')) {
        $alt = $dataroot . '/moodle_upgrade_backups';
        if (!in_array($alt, $upgradebackupsdirs, true)) {
            $upgradebackupsdirs[] = $alt;
        }
    }

    $archivedir = $opts['archive_dir'];
    if ($archivedir === '') {
        $archivedir = '/root/preserved_custom_cli_' . date('Ymd_His');
    }

    $ctx = [
        'ok' => true,
        'is_root' => $isroot,
        'current_user' => $currentuser,
        'hostname' => gethostname() ?: 'localhost',
        'moodle_root' => $moodleroot,
        'cfg' => $cfg,
        'dataroot' => $dataroot,
        'web_user' => $webuser,
        'web_group' => $webgroup,
        'php_bin' => $phpbin,
        'cron_log' => $cronlog,
        'cron_log_source' => $cronlogsource,
        'backup_db_dir' => $backupdbdir,
        'upgrade_backups_dirs' => $upgradebackupsdirs,
        'archive_dir' => rtrim($archivedir, '/'),
        'disk_before' => [],
    ];

    out_line("  Host               : {$ctx['hostname']}");
    out_line("  Usuario actual     : {$currentuser}" . ($isroot ? ' (root)' : ' (sin privilegios root)'));
    out_line("  Raiz Moodle        : " . ($moodleroot ?? 'NO DETECTADA'));
    out_line("  Moodledata         : " . ($dataroot !== '' ? $dataroot : 'NO DETECTADO') . " (filedir: PROTEGIDO)");
    out_line("  Usuario web/cron   : {$webuser}:{$webgroup}");
    out_line("  PHP CLI            : {$phpbin}");
    out_line("  Log de cron        : {$cronlog} ({$cronlogsource})");
    out_line("  Backups BD         : {$backupdbdir} (retener ultimos {$opts['keep_backups']} integros)");
    out_line("  Backups upgrade    : " . implode(', ', $upgradebackupsdirs));
    out_line("  Resguardo custom   : {$ctx['archive_dir']}");
    out_line("  Borrado backups    : " . ($opts['yes_delete_backups'] ? 'AUTORIZADO (--yes-delete-backups)' : 'BLOQUEADO (requiere --yes-delete-backups)'));
    out_line("  Temp/Trashdir      : " . ($opts['include_moodledata_temp'] ? "HABILITADO (> {$opts['temp_days']} dias)" : 'OMITIDO (use --include-moodledata-temp)'));

    if (!$isroot) {
        if ($opts['apply']) {
            $audit['errors'][] = "El modo --apply requiere privilegios de root/sudo para configurar /etc/logrotate.d y gestionar backups del sistema.";
            $ctx['ok'] = false;
        } else {
            $msg = "Ejecutando --dry-run sin root: algunas rutas de /root, /var/backups o /BACKUP/DB podrian no ser legibles.";
            $audit['warnings'][] = $msg;
            out_warn($msg);
        }
    }

    if ($moodleroot === null && !$opts['skip_caches']) {
        $msg = "No se detecto la raiz de Moodle (use --moodle-root=RUTA). Se omitiran tareas CLI de Moodle.";
        $audit['warnings'][] = $msg;
        out_warn($msg);
    }

    $dfpaths = array_unique(array_filter(['/', '/var', $dataroot, $backupdbdir, $primaryupg], static function ($p): bool {
        return is_string($p) && $p !== '' && file_exists($p);
    }));
    $ctx['disk_before'] = collect_disk_snapshot($dfpaths);
    out_line("  Espacio libre previo:");
    foreach ($ctx['disk_before'] as $mount => $info) {
        out_line(sprintf("    - %-24s : %s libre de %s (%s usado)", $mount, format_bytes($info['free']), format_bytes($info['total']), $info['use_pct']));
    }

    audit_log($audit, 'PREFLIGHT', 'OK', "Host={$ctx['hostname']}, Mode={$audit['mode']}, Moodle=" . ($moodleroot ?? 'N/A'));
    return $ctx;
}

// =============================================================================
// 2. ACONDICIONAMIENTO DE LOGROTATE PARA CRON
// =============================================================================

/**
 * Genera/valida /etc/logrotate.d/campus_cron con su www-data www-data y copytruncate.
 *
 * @param array $ctx
 * @param array $opts
 * @param array $audit
 * @return array{status: string, detail: string}
 */
function setup_logrotate_cron(array $ctx, array $opts, array &$audit): array {
    out_section("[2/5] Logrotate para log de cron ({$ctx['cron_log']})");

    $cronlog = $ctx['cron_log'];
    $rulefile = '/etc/logrotate.d/campus_cron';
    $webuser = $ctx['web_user'];
    $webgroup = $ctx['web_group'];

    $logexists = is_file($cronlog);
    $logsize = $logexists ? (int)@filesize($cronlog) : 0;
    $logdir = dirname($cronlog);

    out_line("  Archivo log cron   : {$cronlog} (" . ($logexists ? format_bytes($logsize) : 'no existe aun') . ")");
    if (is_dir($logdir)) {
        $dirperms = substr(sprintf('%o', @fileperms($logdir)), -4);
        $dirowner = function_exists('posix_getpwuid') ? ((posix_getpwuid((int)@fileowner($logdir))['name'] ?? '?')) : '?';
        out_line("  Directorio padre   : {$logdir} (permisos: {$dirperms}, owner: {$dirowner})");
    } else {
        out_warn("El directorio '{$logdir}' no existe en este servidor.");
    }

    $rulecontent = implode("\n", [
        "# Generado por maintain_server_storage.php [v4.8] - " . UNM_DEV_WATERMARK,
        "{$cronlog} {",
        "    su {$webuser} {$webgroup}",
        "    daily",
        "    rotate 7",
        "    compress",
        "    delaycompress",
        "    missingok",
        "    notifempty",
        "    copytruncate",
        "    create 0644 {$webuser} {$webgroup}",
        "}",
        "",
    ]);

    $logrotatebin = find_binary('logrotate');
    if ($logrotatebin === null) {
        $msg = "No se encontro el binario 'logrotate' en el sistema (instale con apt install logrotate).";
        $audit['warnings'][] = $msg;
        out_warn($msg);
        audit_log($audit, 'LOGROTATE', 'WARN', $msg);
        return ['status' => 'AVISO', 'detail' => $msg];
    }

    $currentrule = is_file($rulefile) ? @file_get_contents($rulefile) : false;
    $alreadyidentical = ($currentrule !== false && trim($currentrule) === trim($rulecontent));

    if (!$opts['apply']) {
        out_line("  [DRY-RUN] Regla destino: {$rulefile}" . ($alreadyidentical ? ' (ya coincide)' : ' (se crearia/actualizaria con respaldo .bak previo)'));
        // Validar con logrotate -d usando archivo temporal seguro.
        $tmprule = create_temp_file('unm_logrotate_');
        if ($tmprule !== null) {
            file_put_contents($tmprule, $rulecontent);
            @chmod($tmprule, 0644);
            [$lcode, $lout, $lerr] = run_external_capture([$logrotatebin, '-d', $tmprule]);
            $combined = $lout . "\n" . $lerr;
            $permwarn = detect_logrotate_permission_issue($combined);
            if ($permwarn !== null) {
                $audit['warnings'][] = "logrotate -d reporto aviso de permisos: {$permwarn}";
                out_warn("logrotate -d: {$permwarn}");
            } else if ($lcode === 0) {
                out_ok("Validacion logrotate -d exitosa (sin errores de permisos en {$logdir}).");
            } else {
                $summary = extract_first_error_line($combined);
                $audit['warnings'][] = "logrotate -d devolvio exit {$lcode}: {$summary}";
                out_warn("logrotate -d exit {$lcode}: {$summary}");
            }
        }
        audit_log($audit, 'LOGROTATE', 'DRY-RUN', "Regla evaluada para {$cronlog} (" . format_bytes($logsize) . ")");
        return ['status' => 'DRY-RUN', 'detail' => $alreadyidentical ? 'Regla ya vigente y validada' : "Regla lista para aplicar en {$rulefile}"];
    }

    // Modo --apply: respaldar regla anterior si existe y escribir la nueva.
    if (is_file($rulefile) && !$alreadyidentical) {
        $bak = $rulefile . '.bak_' . date('Ymd_His');
        if (@copy($rulefile, $bak)) {
            out_ok("Regla previa respaldada en: {$bak}");
            audit_log($audit, 'LOGROTATE', 'BACKUP', "Respaldo previo en {$bak}");
        } else {
            $msg = "No se pudo respaldar la regla previa {$rulefile}; se omite sobrescritura por seguridad.";
            $audit['errors'][] = $msg;
            out_error($msg);
            return ['status' => 'ERROR', 'detail' => $msg];
        }
    }

    if (!$alreadyidentical) {
        if (@file_put_contents($rulefile, $rulecontent) === false) {
            $msg = "No se pudo escribir {$rulefile} (verifique permisos root).";
            $audit['errors'][] = $msg;
            out_error($msg);
            return ['status' => 'ERROR', 'detail' => $msg];
        }
        @chmod($rulefile, 0644);
        out_ok("Regla escrita en {$rulefile} (su {$webuser} {$webgroup}, daily, rotate 7, copytruncate).");
    } else {
        out_ok("La regla {$rulefile} ya estaba actualizada.");
    }

    [$lcode, $lout, $lerr] = run_external_capture([$logrotatebin, '-d', $rulefile]);
    $combined = $lout . "\n" . $lerr;
    $permwarn = detect_logrotate_permission_issue($combined);
    if ($permwarn !== null) {
        $audit['warnings'][] = "logrotate -d reporto problema de permisos en {$logdir}: {$permwarn}";
        out_warn("Persiste aviso de permisos en {$logdir}: {$permwarn}");
        audit_log($audit, 'LOGROTATE', 'WARN', $permwarn);
        return ['status' => 'AVISO', 'detail' => "Regla aplicada pero persiste aviso: {$permwarn}"];
    }

    if ($lcode !== 0) {
        $summary = extract_first_error_line($combined);
        $audit['warnings'][] = "logrotate -d devolvio exit {$lcode}: {$summary}";
        out_warn("logrotate -d devolvio exit {$lcode}: {$summary}");
        audit_log($audit, 'LOGROTATE', 'WARN', "exit={$lcode}: {$summary}");
        return ['status' => 'AVISO', 'detail' => "Regla aplicada con aviso (exit {$lcode})"];
    }

    out_ok("Validacion logrotate -d {$rulefile} completada sin errores.");
    audit_log($audit, 'LOGROTATE', 'OK', "Regla aplicada y validada en {$rulefile}");
    return ['status' => 'OK', 'detail' => "Regla aplicada y validada ({$rulefile})"];
}

// =============================================================================
// 3. LIMPIEZA DE CACHES MOODLE Y TEMP/TRASHDIR CONTROLADO (FILEDIR PROTEGIDO)
// =============================================================================

/**
 * Ejecuta purge_caches.php como usuario web, audita cron y (si se habilita) purga temp/trashdir antiguos.
 *
 * @param array $ctx
 * @param array $opts
 * @param array $audit
 * @return array{status: string, detail: string}
 */
function clean_moodle_caches(array $ctx, array $opts, array &$audit): array {
    out_section("[3/5] Caches de Moodle, estado de cron y temporales (filedir protegido)");

    $moodleroot = $ctx['moodle_root'];
    $dataroot = $ctx['dataroot'];
    $webuser = $ctx['web_user'];
    $phpbin = $ctx['php_bin'];
    $notes = [];

    if ($moodleroot !== null) {
        $purgecli = resolve_moodle_cli_script($moodleroot, 'purge_caches.php');
        if ($purgecli !== null) {
            if ($opts['apply']) {
                $cmd = build_delegated_cmd([$phpbin, $purgecli], $ctx['is_root'], $webuser);
                [$pcode, , $perr] = run_external_capture($cmd);
                if ($pcode === 0) {
                    out_ok("purge_caches.php ejecutado correctamente como {$webuser}.");
                    $notes[] = 'caches purgadas';
                    audit_log($audit, 'MOODLE_CACHE', 'OK', "purge_caches.php OK ({$webuser})");
                } else {
                    $errline = extract_first_error_line($perr);
                    $audit['warnings'][] = "purge_caches.php devolvio exit {$pcode}: {$errline}";
                    out_warn("purge_caches.php devolvio exit {$pcode}: {$errline}");
                    $notes[] = "purge_caches exit {$pcode}";
                }
            } else {
                out_line("  [DRY-RUN] Se ejecutaria: {$phpbin} {$purgecli} (como {$webuser})");
                $notes[] = 'purge_caches pendiente';
            }
        }

        // Auditar estado del cron (solo lectura).
        $checkscli = resolve_moodle_cli_script($moodleroot, 'checks.php');
        if ($checkscli !== null) {
            $cmd = build_delegated_cmd([$phpbin, $checkscli, '--filter=tool_task_cronrunning'], $ctx['is_root'], $webuser);
            [$ccode, $cout] = run_external_capture($cmd);
            $statusline = trim(preg_replace('/\s+/', ' ', $cout));
            if ($ccode === 0) {
                out_ok("Cron de Moodle verificado OK (tool_task_cronrunning).");
                $notes[] = 'cron OK';
            } else {
                out_warn("Estado cron Moodle (exit {$ccode}): " . safe_strimwidth($statusline, 0, 120, '...'));
                $notes[] = 'cron con aviso';
            }
        }
    }

    // Limpieza controlada de moodledata/temp y moodledata/trashdir SOLO bajo bandera explicita.
    if ($opts['include_moodledata_temp']) {
        if ($dataroot === '' || !is_dir($dataroot)) {
            $msg = "No se encontro moodledata para limpiar temp/trashdir.";
            $audit['warnings'][] = $msg;
            out_warn($msg);
        } else {
            $filedirreal = realpath($dataroot . '/filedir');
            $cutoff = time() - ($opts['temp_days'] * 86400);
            $targets = ['temp', 'trashdir'];
            $totalfiles = 0;
            $totalbytes = 0;
            $deletedfiles = 0;
            $deletedbytes = 0;

            foreach ($targets as $sub) {
                $dir = $dataroot . '/' . $sub;
                if (!is_dir($dir)) {
                    continue;
                }
                $dirreal = realpath($dir);
                if ($dirreal === false || is_inside_protected_filedir($dirreal, $filedirreal)) {
                    $msg = "BLOQUEO DE SEGURIDAD: ruta '{$dir}' rechazada por proteccion de filedir.";
                    $audit['errors'][] = $msg;
                    out_error($msg);
                    continue;
                }

                [$files, $bytes] = scan_old_files_safe($dirreal, $cutoff, $filedirreal);
                $count = count($files);
                $totalfiles += $count;
                $totalbytes += $bytes;
                $audit['bytes_reclaimable'] += $bytes;

                out_line(sprintf("  moodledata/%-8s (>%dd): %d archivo(s) | %s", $sub, $opts['temp_days'], $count, format_bytes($bytes)));
                if ($opts['apply'] && $count > 0) {
                    foreach ($files as $fpath => $fsize) {
                        if (is_inside_protected_filedir($fpath, $filedirreal)) {
                            continue;
                        }
                        if (@unlink($fpath)) {
                            $deletedfiles++;
                            $deletedbytes += $fsize;
                        }
                    }
                    remove_empty_subdirs_safe($dirreal);
                }
            }

            if ($opts['apply']) {
                $audit['bytes_freed'] += $deletedbytes;
                out_ok("Temporales eliminados: {$deletedfiles}/{$totalfiles} archivos (" . format_bytes($deletedbytes) . " liberados).");
                audit_log($audit, 'MOODLEDATA_TEMP', 'OK', "Eliminados {$deletedfiles} archivos (" . format_bytes($deletedbytes) . ")");
                $notes[] = format_bytes($deletedbytes) . " en temp/trashdir";
            } else {
                out_line("  [DRY-RUN] Candidatos en temp/trashdir: {$totalfiles} archivo(s) (" . format_bytes($totalbytes) . ").");
                audit_log($audit, 'MOODLEDATA_TEMP', 'DRY-RUN', "Candidatos={$totalfiles}, Bytes={$totalbytes}");
                $notes[] = format_bytes($totalbytes) . " recuperables en temp/trashdir";
            }
        }
    } else {
        out_line("  moodledata/temp y trashdir: omitidos (use --include-moodledata-temp para incluirlos).");
    }

    return [
        'status' => $opts['apply'] ? 'OK' : 'DRY-RUN',
        'detail' => implode(' | ', $notes) ?: 'Sin acciones pendientes',
    ];
}

// =============================================================================
// 4. GESTION Y RETENCION AUDITADA DE BACKUPS
// =============================================================================

/**
 * Gestiona retencion en /BACKUP/DB (con pg_restore -l) y carpetas moodle-upgrade-* (preservando preserved_custom_cli/).
 *
 * @param array $ctx
 * @param array $opts
 * @param array $audit
 * @return array{0: array{status: string, detail: string}, 1: array{status: string, detail: string}}
 */
function manage_backups(array $ctx, array $opts, array &$audit): array {
    out_section("[4/5] Retencion de backups BD (/BACKUP/DB) y carpetas moodle-upgrade-*");

    $dbres = manage_db_backups_dir($ctx, $opts, $audit);
    $upgres = manage_upgrade_backups_dirs($ctx, $opts, $audit);
    return [$dbres, $upgres];
}

/**
 * Retencion en /BACKUP/DB con validacion pg_restore -l antes de rotar/eliminar excedentes.
 *
 * @param array $ctx
 * @param array $opts
 * @param array $audit
 * @return array{status: string, detail: string}
 */
function manage_db_backups_dir(array $ctx, array $opts, array &$audit): array {
    $dir = $ctx['backup_db_dir'];
    out_line("  -- Backups de BD en {$dir} --");

    if (!is_dir($dir)) {
        out_line("  Directorio '{$dir}' no existe en este servidor (omitido).");
        return ['status' => 'OMITIDO', 'detail' => "No existe {$dir}"];
    }

    $entries = @scandir($dir);
    if (!is_array($entries)) {
        $msg = "No se pudo leer '{$dir}' (verifique permisos root).";
        $audit['warnings'][] = $msg;
        out_warn($msg);
        return ['status' => 'AVISO', 'detail' => $msg];
    }

    $dbbackups = [];
    $incidentfiles = [];
    foreach ($entries as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $full = $dir . '/' . $name;
        if (!is_file($full)) {
            continue;
        }
        $size = (int)@filesize($full);
        $mtime = (int)@filemtime($full);

        if (preg_match('/^logs_.*_incidente\.tar(\.gz|\.xz|\.bz2)?$/i', $name)) {
            $incidentfiles[] = ['path' => $full, 'name' => $name, 'size' => $size, 'mtime' => $mtime];
        } else if (preg_match('/\.(backup|pgdump|dump|sql\.gz)$/i', $name)) {
            $dbbackups[] = ['path' => $full, 'name' => $name, 'size' => $size, 'mtime' => $mtime];
        }
    }

    // Ordenar del mas reciente al mas antiguo.
    usort($dbbackups, static function (array $a, array $b): int {
        return $b['mtime'] <=> $a['mtime'];
    });

    $keepn = max(1, (int)$opts['keep_backups']);
    $keepdays = max(0, (int)$opts['keep_days']);
    $pgrestore = find_binary('pg_restore');
    $gzipbin = find_binary('gzip');

    out_line("  Encontrados: " . count($dbbackups) . " backup(s) BD, " . count($incidentfiles) . " archivo(s) de incidente.");

    // Validar integridad de los ultimos $keepn backups (o todos si hay pocos) con pg_restore -l.
    $verifiedok = 0;
    $verifiedbad = 0;
    $tokeep = [];
    $candidates = [];
    $now = time();

    foreach ($dbbackups as $idx => $item) {
        $ageDays = (int)floor(($now - $item['mtime']) / 86400);
        if (count($tokeep) < $keepn) {
            [$ok, $vmsg] = verify_backup_integrity($item['path'], $pgrestore, $gzipbin);
            if ($ok) {
                $verifiedok++;
                $tokeep[] = $item;
                out_ok(sprintf("Conservar [%d/%d]: %s (%s, %dd) | integridad: %s", count($tokeep), $keepn, $item['name'], format_bytes($item['size']), $ageDays, $vmsg));
                audit_log($audit, 'DB_BACKUP_VERIFY', 'OK', "{$item['name']} ({$vmsg})");
            } else {
                $verifiedbad++;
                $audit['warnings'][] = "Backup corrupto o no verificable: {$item['path']} ({$vmsg})";
                out_warn("Integridad FALLIDA: {$item['name']} ({$vmsg}) - NO cuenta como copia valida.");
                audit_log($audit, 'DB_BACKUP_VERIFY', 'FAIL', "{$item['name']} ({$vmsg})");
                // No lo borramos automaticamente salvo que haya al menos 1 copia integra verificada.
                $candidates[] = $item + ['reason' => 'integridad fallida'];
            }
        } else {
            if ($keepdays > 0 && $ageDays < $keepdays) {
                $tokeep[] = $item;
                out_line(sprintf("  Conservar (edad %dd < %dd): %s (%s)", $ageDays, $keepdays, $item['name'], format_bytes($item['size'])));
            } else {
                $candidates[] = $item + ['reason' => "excede retencion (keep={$keepn})"];
            }
        }
    }

    foreach ($incidentfiles as $inc) {
        $candidates[] = $inc + ['reason' => 'archivo de incidente'];
    }

    $candbytes = 0;
    foreach ($candidates as $c) {
        $candbytes += $c['size'];
        out_line(sprintf("  Candidato a purgar: %s (%s) [%s]", $c['name'], format_bytes($c['size']), $c['reason']));
    }
    $audit['bytes_reclaimable'] += $candbytes;

    if (empty($candidates)) {
        out_ok("Sin excedentes para purgar en {$dir}.");
        return ['status' => 'OK', 'detail' => count($tokeep) . " conservados ({$verifiedok} verificados)"];
    }

    // Guardrail critico: si NO hay al menos 1 backup integro verificado, prohibido borrar backups BD.
    if ($verifiedok === 0 && !empty($dbbackups)) {
        $msg = "BLOQUEO DE SEGURIDAD: ningun backup en {$dir} paso pg_restore -l; no se eliminara ningun archivo.";
        $audit['warnings'][] = $msg;
        out_warn($msg);
        audit_log($audit, 'DB_BACKUP_DELETE', 'BLOCKED', $msg);
        return ['status' => 'BLOQUEADO', 'detail' => '0 backups verificados; borrado bloqueado'];
    }

    if (!$opts['apply'] || !$opts['yes_delete_backups']) {
        $why = !$opts['apply'] ? 'modo --dry-run' : 'falta --yes-delete-backups';
        out_line("  [PROTEGIDO - {$why}] " . count($candidates) . " archivo(s) (" . format_bytes($candbytes) . ") NO eliminados.");
        audit_log($audit, 'DB_BACKUP_DELETE', 'SKIPPED', "Protegido ({$why}): " . count($candidates) . " archivos, " . format_bytes($candbytes));
        return ['status' => $opts['apply'] ? 'PROTEGIDO' : 'DRY-RUN', 'detail' => count($candidates) . " candidatos (" . format_bytes($candbytes) . "), {$why}"];
    }

    $deleted = 0;
    $freed = 0;
    foreach ($candidates as $c) {
        if (@unlink($c['path'])) {
            $deleted++;
            $freed += $c['size'];
            audit_log($audit, 'DB_BACKUP_DELETE', 'DELETED', "{$c['path']} (" . format_bytes($c['size']) . ")");
        } else {
            $audit['warnings'][] = "No se pudo eliminar {$c['path']}.";
        }
    }
    $audit['bytes_freed'] += $freed;
    out_ok("Eliminados {$deleted}/" . count($candidates) . " archivo(s) en {$dir} (" . format_bytes($freed) . " liberados).");
    return ['status' => 'OK', 'detail' => "{$deleted} eliminados (" . format_bytes($freed) . "), {$verifiedok} integros conservados"];
}

/**
 * Audita y limpia carpetas moodle-upgrade-YYYYMMDD_HHMMSS preservando SIEMPRE preserved_custom_cli/.
 *
 * @param array $ctx
 * @param array $opts
 * @param array $audit
 * @return array{status: string, detail: string}
 */
function manage_upgrade_backups_dirs(array $ctx, array $opts, array &$audit): array {
    out_line("  -- Carpetas de migracion moodle-upgrade-* --");

    $folders = [];
    foreach ($ctx['upgrade_backups_dirs'] as $parent) {
        if (!is_dir($parent)) {
            continue;
        }
        $matches = glob($parent . '/moodle-upgrade-*', GLOB_ONLYDIR);
        if (!is_array($matches)) {
            continue;
        }
        foreach ($matches as $m) {
            $size = compute_dir_size_bytes($m);
            $hascustom = is_dir($m . '/preserved_custom_cli');
            $dumps = array_merge(
                glob($m . '/*.dump') ?: [],
                glob($m . '/*.pgdump') ?: [],
                glob($m . '/*.backup') ?: [],
                glob($m . '/*.sql') ?: [],
                glob($m . '/*.sql.gz') ?: []
            );
            $folders[] = [
                'path' => $m,
                'name' => basename($m),
                'size' => $size,
                'has_custom' => $hascustom,
                'dumps' => $dumps,
            ];
        }
    }

    if (empty($folders)) {
        out_ok("No se encontraron carpetas moodle-upgrade-* pendientes.");
        return ['status' => 'OK', 'detail' => 'Sin carpetas moodle-upgrade-*'];
    }

    $totalbytes = 0;
    foreach ($folders as $f) {
        $totalbytes += $f['size'];
        $dumpnames = array_map('basename', $f['dumps']);
        out_line(sprintf(
            "  Carpeta: %s | %s | dumps: %s | preserved_custom_cli: %s",
            $f['path'],
            format_bytes($f['size']),
            empty($dumpnames) ? 'ninguno' : implode(', ', $dumpnames),
            $f['has_custom'] ? 'SI (se resguarda antes)' : 'no'
        ));
    }
    $audit['bytes_reclaimable'] += $totalbytes;

    if (!$opts['apply'] || !$opts['yes_delete_backups']) {
        $why = !$opts['apply'] ? 'modo --dry-run' : 'falta --yes-delete-backups';
        out_line("  [PROTEGIDO - {$why}] " . count($folders) . " carpeta(s) (" . format_bytes($totalbytes) . ") NO eliminadas.");
        audit_log($audit, 'UPGRADE_BACKUPS', 'SKIPPED', "Protegido ({$why}): " . count($folders) . " carpetas, " . format_bytes($totalbytes));
        return ['status' => $opts['apply'] ? 'PROTEGIDO' : 'DRY-RUN', 'detail' => count($folders) . " carpetas (" . format_bytes($totalbytes) . "), {$why}"];
    }

    $deleted = 0;
    $freed = 0;
    $preservedcount = 0;
    foreach ($folders as $f) {
        // Paso obligatorio: resguardar preserved_custom_cli/ antes de tocar la carpeta.
        if ($f['has_custom']) {
            $src = $f['path'] . '/preserved_custom_cli';
            $dest = $ctx['archive_dir'] . '/' . $f['name'] . '_preserved_custom_cli';
            $freal = realpath($f['path']);
            $archnorm = rtrim(str_replace('\\', '/', $ctx['archive_dir']), '/');
            if ($freal !== false && ($archnorm === $freal || str_starts_with($archnorm, rtrim(str_replace('\\', '/', $freal), '/') . '/'))) {
                $msg = "BLOQUEO DE SEGURIDAD: --archive-dir ({$ctx['archive_dir']}) esta dentro de {$f['path']}; se aborta borrado.";
                $audit['errors'][] = $msg;
                out_error($msg);
                audit_log($audit, 'UPGRADE_BACKUPS', 'ERROR', $msg);
                continue;
            }
            if (!copy_directory_recursive($src, $dest)) {
                $msg = "No se pudo resguardar {$src} en {$dest}; se aborta borrado de {$f['path']}.";
                $audit['errors'][] = $msg;
                out_error($msg);
                audit_log($audit, 'UPGRADE_BACKUPS', 'ERROR', $msg);
                continue;
            }
            $preservedcount++;
            out_ok("Resguardado preserved_custom_cli en: {$dest}");
            audit_log($audit, 'PRESERVE_CLI', 'OK', "{$src} -> {$dest}");
        }

        if (delete_directory_recursive($f['path'])) {
            $deleted++;
            $freed += $f['size'];
            out_ok("Eliminada carpeta de migracion: {$f['path']} (" . format_bytes($f['size']) . ")");
            audit_log($audit, 'UPGRADE_BACKUPS', 'DELETED', "{$f['path']} (" . format_bytes($f['size']) . ")");
        } else {
            $msg = "Error parcial al eliminar {$f['path']}.";
            $audit['warnings'][] = $msg;
            out_warn($msg);
        }
    }

    $audit['bytes_freed'] += $freed;
    return [
        'status' => empty($audit['errors']) ? 'OK' : 'ERROR',
        'detail' => "{$deleted}/" . count($folders) . " eliminadas (" . format_bytes($freed) . "), {$preservedcount} custom_cli resguardados",
    ];
}

// =============================================================================
// 5. POST-FLIGHT REPORT Y LOG DE AUDITORIA
// =============================================================================

/**
 * Emite tabla resumen final, compara espacio libre y escribe log de auditoria.
 *
 * @param array $ctx
 * @param array $opts
 * @param array $results
 * @param array $audit
 * @param int $exitcode
 * @return void
 */
function postflight_report(array $ctx, array $opts, array $results, array $audit, int $exitcode): void {
    out_section("[5/5] Post-flight: resumen de auditoria y espacio en disco");

    $dfpaths = array_keys($ctx['disk_before'] ?? []);
    $diskafter = !empty($dfpaths) ? collect_disk_snapshot($dfpaths) : [];

    out_line("  +--------------------------+------------+------------------------------------------------------+");
    out_line("  | Modulo                   | Estado     | Detalle                                              |");
    out_line("  +--------------------------+------------+------------------------------------------------------+");
    $labels = [
        'logrotate' => 'Logrotate Cron',
        'caches' => 'Caches / Temp Moodle',
        'backups_db' => 'Backups BD (/BACKUP/DB)',
        'backups_upgrade' => 'Backups moodle-upgrade-*',
    ];
    foreach ($labels as $key => $label) {
        $st = $results[$key]['status'] ?? 'N/A';
        $det = safe_strimwidth((string)($results[$key]['detail'] ?? ''), 0, 52, '...');
        out_line(sprintf("  | %-24s | %-10s | %-52s |", $label, $st, $det));
    }
    out_line("  +--------------------------+------------+------------------------------------------------------+");

    if (!$opts['apply']) {
        out_line("  Espacio recuperable est. : " . format_bytes((int)$audit['bytes_reclaimable']) . " (simulacion --dry-run)");
    } else {
        out_line("  Espacio liberado total   : " . format_bytes((int)$audit['bytes_freed']));
    }

    if (!empty($diskafter)) {
        out_line("  Espacio libre posterior:");
        foreach ($diskafter as $mount => $info) {
            $beforefree = $ctx['disk_before'][$mount]['free'] ?? $info['free'];
            $delta = $info['free'] - $beforefree;
            $deltastr = $delta >= 0 ? ('+' . format_bytes($delta)) : ('-' . format_bytes(abs($delta)));
            out_line(sprintf("    - %-24s : %s libre (%s usado, delta %s)", $mount, format_bytes($info['free']), $info['use_pct'], $deltastr));
        }
    }

    // Escribir archivo de auditoria.
    $auditpath = $opts['audit_log'];
    if ($auditpath === '') {
        $auditpath = '/var/tmp/moodle_storage_audit_' . date('Ymd_His') . '.log';
    }
    $lines = [
        "=== Auditoria maintain_server_storage.php [v4.8] ===",
        UNM_DEV_WATERMARK,
        "Inicio           : {$audit['started_at']}",
        "Fin              : " . date('Y-m-d H:i:s'),
        "Modo             : {$audit['mode']}",
        "Host             : " . ($ctx['hostname'] ?? 'localhost'),
        "Codigo de salida : {$exitcode}",
        "Recuperable est. : " . format_bytes((int)$audit['bytes_reclaimable']),
        "Liberado real    : " . format_bytes((int)$audit['bytes_freed']),
        "--- Eventos ---",
    ];
    foreach ($audit['entries'] as $e) {
        $lines[] = "[{$e['ts']}] [{$e['module']}] [{$e['status']}] {$e['message']}";
    }
    if (!empty($audit['warnings'])) {
        $lines[] = "--- Avisos ---";
        foreach ($audit['warnings'] as $w) {
            $lines[] = "WARN: {$w}";
        }
    }
    if (!empty($audit['errors'])) {
        $lines[] = "--- Errores ---";
        foreach ($audit['errors'] as $er) {
            $lines[] = "ERROR: {$er}";
        }
    }
    if (@file_put_contents($auditpath, implode("\n", $lines) . "\n") !== false) {
        @chmod($auditpath, 0640);
        out_line("  Log de auditoria         : {$auditpath}");
    }

    out_separator();
    out_line("  Codigo de salida: {$exitcode} | " . UNM_DEV_WATERMARK);
}

// =============================================================================
// Helpers de sistema, validacion y parsing CLI
// =============================================================================

/**
 * Parsea opciones CLI.
 *
 * @param array $argv
 * @return array
 */
function parse_cli_options(array $argv): array {
    $opts = [
        'help' => false,
        'apply' => false,
        'moodle_root' => '',
        'web_user' => '',
        'cron_log' => '',
        'backup_db_dir' => '/BACKUP/DB',
        'upgrade_backups_dir' => '/var/backups',
        'keep_backups' => 7,
        'keep_days' => 0,
        'archive_dir' => '',
        'include_moodledata_temp' => false,
        'temp_days' => 7,
        'yes_delete_backups' => false,
        'skip_logrotate' => false,
        'skip_caches' => false,
        'skip_backups' => false,
        'audit_log' => '',
        'tmux' => false,
    ];

    $n = count($argv);
    for ($i = 1; $i < $n; $i++) {
        $arg = (string)$argv[$i];
        if ($arg === '-h' || $arg === '--help') {
            $opts['help'] = true;
        } else if ($arg === '--dry-run') {
            $opts['apply'] = false;
        } else if ($arg === '--apply' || $arg === '--execute') {
            $opts['apply'] = true;
        } else if ($arg === '--include-moodledata-temp') {
            $opts['include_moodledata_temp'] = true;
        } else if ($arg === '--yes-delete-backups' || $arg === '--force-backups') {
            $opts['yes_delete_backups'] = true;
        } else if ($arg === '--skip-logrotate') {
            $opts['skip_logrotate'] = true;
        } else if ($arg === '--skip-caches') {
            $opts['skip_caches'] = true;
        } else if ($arg === '--skip-backups') {
            $opts['skip_backups'] = true;
        } else if ($arg === '--tmux') {
            $opts['tmux'] = true;
        } else if (preg_match('/^--([a-z0-9-]+)=(.*)$/i', $arg, $m)) {
            assign_option_value($opts, strtolower($m[1]), $m[2]);
        } else if (str_starts_with($arg, '--') && isset($argv[$i + 1]) && !str_starts_with((string)$argv[$i + 1], '--')) {
            assign_option_value($opts, strtolower(substr($arg, 2)), (string)$argv[++$i]);
        }
    }

    return $opts;
}

/**
 * Asigna un valor parseado al arreglo de opciones.
 *
 * @param array $opts
 * @param string $key
 * @param string $val
 * @return void
 */
function assign_option_value(array &$opts, string $key, string $val): void {
    switch ($key) {
        case 'moodle-root':
            $opts['moodle_root'] = $val;
            break;
        case 'web-user':
            $opts['web_user'] = $val;
            break;
        case 'cron-log':
            $opts['cron_log'] = $val;
            break;
        case 'backup-db-dir':
            $opts['backup_db_dir'] = $val;
            break;
        case 'upgrade-backups-dir':
            $opts['upgrade_backups_dir'] = $val;
            break;
        case 'keep-backups':
            $opts['keep_backups'] = max(1, (int)$val);
            break;
        case 'keep-days':
            $opts['keep_days'] = max(0, (int)$val);
            break;
        case 'archive-dir':
            $opts['archive_dir'] = $val;
            break;
        case 'temp-days':
            $opts['temp_days'] = max(1, (int)$val);
            break;
        case 'audit-log':
            $opts['audit_log'] = $val;
            break;
    }
}

/**
 * Muestra la ayuda completa del script.
 *
 * @return void
 */
function print_help(): void {
    echo <<<HELP
Mantenimiento de Almacenamiento, Rotacion de Cron y Retencion de Backups - Moodle 4.x/5.x [v4.8]
Desarrollado por la Dirección de Entornos Virtuales de la Universidad Nacional de Moreno

Uso:
  sudo php maintain_server_storage.php [OPCIONES]

Modos de ejecucion:
  --dry-run                       Simulacion segura sin modificar ni borrar nada (DEFECTO).
  --apply  (alias --execute)      Aplica logrotate, caches y (si se autoriza) limpieza.
  --yes-delete-backups            Confirmacion obligatoria para borrar backups excedentes y
    (alias --force-backups)       carpetas moodle-upgrade-* (requiere tambien --apply).

Opciones de rutas y retencion:
  --moodle-root=RUTA              Raiz de Moodle (auto-detectada por defecto).
  --web-user=USUARIO              Usuario web/cron (auto-detectado de config.php, defecto www-data).
  --cron-log=RUTA                 Log de cron (auto-detectado desde crontab, fallback /log/campus_cron.txt).
  --backup-db-dir=RUTA            Directorio de backups diarios de BD (defecto: /BACKUP/DB).
  --upgrade-backups-dir=RUTA      Directorio padre de moodle-upgrade-* (defecto: /var/backups).
  --keep-backups=N                Cantidad de backups integros a conservar en /BACKUP/DB (defecto: 7).
  --keep-days=N                   Edad minima en dias para purgar backups excedentes (defecto: 0).
  --archive-dir=RUTA              Destino para resguardar preserved_custom_cli/ antes de borrar
                                  carpetas moodle-upgrade-* (defecto: /root/preserved_custom_cli_<fecha>).
  --include-moodledata-temp       Habilita limpieza de moodledata/temp y trashdir (> --temp-days).
                                  NUNCA toca moodledata/filedir.
  --temp-days=N                   Edad minima en dias para temp/trashdir (defecto: 7).
  --audit-log=RUTA                Archivo donde guardar el reporte de auditoria.
  --skip-logrotate                Omitir configuracion/validacion de logrotate.
  --skip-caches                   Omitir purge_caches.php y limpieza temp/trashdir.
  --skip-backups                  Omitir gestion de backups.
  --tmux                          Ejecutar dentro de una sesion tmux persistente.
  -h, --help                      Mostrar esta ayuda.

Ejemplos:
  # 1) Simulacion completa (segura, solo lectura):
  sudo php maintain_server_storage.php --dry-run

  # 2) Configurar logrotate + purgar caches sin borrar backups:
  sudo php maintain_server_storage.php --apply

  # 3) Limpieza completa tras validar upgrade (retiene 7 backups integros, resguarda custom CLI):
  sudo php maintain_server_storage.php --apply --yes-delete-backups --include-moodledata-temp --keep-backups=7

HELP;
}

/**
 * Resuelve la raiz de Moodle.
 *
 * @param string $explicit
 * @return string|null
 */
function resolve_moodle_root(string $explicit): ?string {
    $candidates = [];
    if ($explicit !== '') {
        $candidates[] = rtrim($explicit, '/');
    }
    $candidates[] = dirname(__DIR__, 2);
    $candidates[] = dirname(__DIR__, 3);
    $candidates[] = '/var/www/html/moodle';

    foreach ($candidates as $dir) {
        if (is_file($dir . '/config.php')) {
            return $dir;
        }
    }
    return null;
}

/**
 * Lee dataroot/dbname/dbtype desde config.php sin ejecutar setup.php.
 *
 * @param string $configpath
 * @return array
 */
function parse_moodle_config_safe(string $configpath): array {
    $raw = @file_get_contents($configpath);
    if ($raw === false) {
        return [];
    }
    $out = [];
    foreach (['dataroot', 'dbname', 'dbtype', 'wwwroot'] as $key) {
        if (preg_match('/\$CFG->' . $key . '\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/', $raw, $m)) {
            $out[$key] = $m[1];
        }
    }
    return $out;
}

/**
 * Detecta usuario web/cron a partir de config.php o usuarios estandar.
 *
 * @param string $explicit
 * @param string|null $moodleroot
 * @return string
 */
function detect_web_user(string $explicit, ?string $moodleroot): string {
    if ($explicit !== '') {
        return $explicit;
    }
    if ($moodleroot !== null && is_file($moodleroot . '/config.php') && function_exists('posix_getpwuid')) {
        $owner = posix_getpwuid((int)@fileowner($moodleroot . '/config.php'))['name'] ?? '';
        if ($owner !== '' && $owner !== 'root') {
            return $owner;
        }
    }
    foreach (['www-data', 'apache', 'nginx', 'http'] as $u) {
        if (function_exists('posix_getpwnam') && posix_getpwnam($u) !== false) {
            return $u;
        }
    }
    return 'www-data';
}

/**
 * Obtiene el grupo primario de un usuario del SO.
 *
 * @param string $user
 * @return string
 */
function detect_user_group(string $user): string {
    if (function_exists('posix_getpwnam') && function_exists('posix_getgrgid')) {
        $pw = posix_getpwnam($user);
        if (is_array($pw) && isset($pw['gid'])) {
            $gr = posix_getgrgid((int)$pw['gid']);
            if (is_array($gr) && !empty($gr['name'])) {
                return (string)$gr['name'];
            }
        }
    }
    return $user;
}

/**
 * Auto-detecta la ruta de log de cron a partir de crontab -u <webuser> -l.
 *
 * @param string $webuser
 * @return string|null
 */
function detect_cron_log_from_crontab(string $webuser): ?string {
    $crontab = find_binary('crontab');
    if ($crontab === null) {
        return null;
    }
    [$code, $out] = run_external_capture([$crontab, '-u', $webuser, '-l']);
    if ($code !== 0 || trim($out) === '') {
        return null;
    }
    foreach (preg_split('/\R/', $out) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, 'cron.php')) {
            continue;
        }
        if (preg_match('/(?:>>|>)\s*(\/[^\s;&|]+)/', $line, $m)) {
            $path = trim($m[1]);
            if ($path !== '/dev/null') {
                return $path;
            }
        }
    }
    return null;
}

/**
 * Elige el mejor binario PHP CLI disponible (priorizando 8.3/8.2/8.4/8.1).
 *
 * @return string
 */
function detect_best_php_binary(): string {
    foreach (['/usr/bin/php8.3', '/usr/bin/php8.2', '/usr/bin/php8.4', '/usr/bin/php8.1', '/usr/bin/php8.0', PHP_BINARY] as $cand) {
        if (is_string($cand) && $cand !== '' && is_executable($cand)) {
            return $cand;
        }
    }
    return 'php';
}

/**
 * Resuelve la ruta a un script CLI oficial de Moodle (layout 4.x/5.0 o 5.1+ /public).
 *
 * @param string $moodleroot
 * @param string $scriptname
 * @return string|null
 */
function resolve_moodle_cli_script(string $moodleroot, string $scriptname): ?string {
    foreach (["{$moodleroot}/admin/cli/{$scriptname}", "{$moodleroot}/public/admin/cli/{$scriptname}"] as $cand) {
        if (is_file($cand)) {
            return $cand;
        }
    }
    return null;
}

/**
 * Verifica integridad de un archivo de backup (pg_restore -l o gzip -t).
 *
 * @param string $filepath
 * @param string|null $pgrestore
 * @param string|null $gzipbin
 * @return array{0: bool, 1: string}
 */
function verify_backup_integrity(string $filepath, ?string $pgrestore, ?string $gzipbin): array {
    if (!is_file($filepath) || (int)@filesize($filepath) <= 0) {
        return [false, 'archivo vacio o inexistente'];
    }
    if (preg_match('/\.(backup|pgdump|dump)$/i', $filepath)) {
        if ($pgrestore === null) {
            return [false, 'pg_restore no disponible en PATH'];
        }
        [$code, $out, $err] = run_external_capture([$pgrestore, '-l', $filepath]);
        if ($code === 0 && trim($out) !== '') {
            $lines = count(preg_split('/\R/', trim($out)));
            return [true, "pg_restore -l OK ({$lines} entradas)"];
        }
        return [false, 'pg_restore -l fallo: ' . extract_first_error_line($err ?: $out)];
    }
    if (str_ends_with(strtolower($filepath), '.gz') && $gzipbin !== null) {
        [$code, , $err] = run_external_capture([$gzipbin, '-t', $filepath]);
        return $code === 0 ? [true, 'gzip -t OK'] : [false, 'gzip -t fallo: ' . extract_first_error_line($err)];
    }
    return [true, 'verificacion basica de tamano OK'];
}

/**
 * Detecta errores de permisos de directorio en la salida de logrotate -d.
 *
 * @param string $output
 * @return string|null
 */
function detect_logrotate_permission_issue(string $output): ?string {
    foreach (preg_split('/\R/', $output) as $line) {
        $t = trim($line);
        if (preg_match('/skipping.*insecure permissions|parent directory has insecure permissions|error:.*permission/i', $t)) {
            return $t;
        }
    }
    return null;
}

/**
 * Garantiza que una ruta nunca apunte dentro de moodledata/filedir.
 *
 * @param string $path
 * @param string|false $filedirreal
 * @return bool
 */
function is_inside_protected_filedir(string $path, $filedirreal): bool {
    if (!is_string($filedirreal) || $filedirreal === '') {
        return str_contains(str_replace('\\', '/', $path), '/filedir');
    }
    $normpath = rtrim(str_replace('\\', '/', $path), '/');
    $normfiledir = rtrim(str_replace('\\', '/', $filedirreal), '/');
    return $normpath === $normfiledir || str_starts_with($normpath, $normfiledir . '/');
}

/**
 * Escanea archivos antiguos dentro de un directorio seguro (temp/trashdir).
 *
 * @param string $dirreal
 * @param int $cutoff
 * @param string|false $filedirreal
 * @return array{0: array<string, int>, 1: int}
 */
function scan_old_files_safe(string $dirreal, int $cutoff, $filedirreal): array {
    $files = [];
    $totalbytes = 0;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dirreal, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $fi) {
            if ($fi->isLink() || !$fi->isFile()) {
                continue;
            }
            $real = $fi->getRealPath();
            if ($real === false || is_inside_protected_filedir($real, $filedirreal)) {
                continue;
            }
            if ((int)$fi->getMTime() < $cutoff) {
                $sz = (int)$fi->getSize();
                $files[$real] = $sz;
                $totalbytes += $sz;
            }
        }
    } catch (Throwable $e) {
        // Ignorar subdirectorios ilegibles sin abortar.
    }
    return [$files, $totalbytes];
}

/**
 * Elimina subdirectorios vacios dentro de temp/trashdir sin borrar el directorio raiz.
 *
 * @param string $rootdir
 * @return void
 */
function remove_empty_subdirs_safe(string $rootdir): void {
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($rootdir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $fi) {
            if ($fi->isDir() && !$fi->isLink()) {
                @rmdir($fi->getPathname());
            }
        }
    } catch (Throwable $e) {
        // Silencioso.
    }
}

/**
 * Calcula tamano total de un directorio en bytes.
 *
 * @param string $dir
 * @return int
 */
function compute_dir_size_bytes(string $dir): int {
    $total = 0;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $fi) {
            if ($fi->isFile() && !$fi->isLink()) {
                $total += (int)$fi->getSize();
            }
        }
    } catch (Throwable $e) {
        // Ignorar errores de lectura.
    }
    return $total;
}

/**
 * Copia recursivamente un directorio (para resguardar preserved_custom_cli/).
 *
 * @param string $src
 * @param string $dest
 * @return bool
 */
function copy_directory_recursive(string $src, string $dest): bool {
    if (!is_dir($src)) {
        return false;
    }
    if (!is_dir($dest) && !@mkdir($dest, 0750, true)) {
        return false;
    }
    $entries = @scandir($src);
    if (!is_array($entries)) {
        return false;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $s = $src . '/' . $entry;
        $d = $dest . '/' . $entry;
        if (is_dir($s)) {
            if (!copy_directory_recursive($s, $d)) {
                return false;
            }
        } else if (is_file($s)) {
            if (!@copy($s, $d)) {
                return false;
            }
        }
    }
    return true;
}

/**
 * Elimina recursivamente un directorio de backup tras pasar todos los guardrails.
 *
 * @param string $dir
 * @return bool
 */
function delete_directory_recursive(string $dir): bool {
    if (!is_dir($dir)) {
        return true;
    }
    $ok = true;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $fi) {
            if ($fi->isDir() && !$fi->isLink()) {
                if (!@rmdir($fi->getPathname())) {
                    $ok = false;
                }
            } else {
                if (!@unlink($fi->getPathname())) {
                    $ok = false;
                }
            }
        }
    } catch (Throwable $e) {
        return false;
    }
    return @rmdir($dir) && $ok;
}

/**
 * Captura instantanea de espacio libre por punto de montaje.
 *
 * @param string[] $paths
 * @return array<string, array{total: int, free: int, use_pct: string}>
 */
function collect_disk_snapshot(array $paths): array {
    $snap = [];
    foreach ($paths as $p) {
        $total = @disk_total_space($p);
        $free = @disk_free_space($p);
        if ($total === false || $free === false || $total <= 0) {
            continue;
        }
        $usedpct = sprintf('%.1f%%', (($total - $free) / $total) * 100.0);
        $snap[$p] = ['total' => (int)$total, 'free' => (int)$free, 'use_pct' => $usedpct];
    }
    return $snap;
}

/**
 * Crea un archivo temporal registrado para limpieza automatica al salir.
 *
 * @param string $prefix
 * @return string|null
 */
function create_temp_file(string $prefix): ?string {
    $path = @tempnam('/tmp', $prefix);
    if ($path === false) {
        return null;
    }
    $GLOBALS['UNM_MAINT_TEMP_FILES'][] = $path;
    return $path;
}

/**
 * Busca un binario ejecutable en PATH y rutas estandar de sbin/bin.
 *
 * @param string $name
 * @return string|null
 */
function find_binary(string $name): ?string {
    $dirs = array_unique(array_merge(
        explode(PATH_SEPARATOR, (string)(getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin')),
        ['/usr/local/sbin', '/usr/local/bin', '/usr/sbin', '/usr/bin', '/sbin', '/bin']
    ));
    foreach ($dirs as $d) {
        $cand = rtrim($d, '/') . '/' . $name;
        if (is_file($cand) && is_executable($cand)) {
            return $cand;
        }
    }
    return null;
}

/**
 * Construye comando delegado al usuario web cuando el script corre como root.
 *
 * @param string[] $cmd
 * @param bool $isroot
 * @param string $webuser
 * @return string[]
 */
function build_delegated_cmd(array $cmd, bool $isroot, string $webuser): array {
    if (!$isroot || $webuser === '' || $webuser === 'root') {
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
 * Ejecuta comando externo capturando stdout y stderr.
 *
 * @param string[] $cmd
 * @return array{0: int, 1: string, 2: string}
 */
function run_external_capture(array $cmd): array {
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return [127, '', 'No se pudo lanzar proceso externo'];
    }
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code, $out, $err];
}

/**
 * Relanza el script dentro de una sesion tmux dedicada.
 *
 * @param array $argv
 * @param array $opts
 * @return void
 */
function relaunch_in_tmux(array $argv, array $opts): void {
    $tmux = find_binary('tmux');
    if ($tmux === null) {
        out_warn("tmux no esta instalado; continuando en terminal directa.");
        return;
    }
    $session = 'moodle-storage-' . date('Ymd-His');
    $forwarded = [];
    foreach (array_slice($argv, 1) as $a) {
        if ($a === '--tmux') {
            continue;
        }
        $forwarded[] = escapeshellarg((string)$a);
    }
    $inner = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . (empty($forwarded) ? '' : ' ' . implode(' ', $forwarded));
    $wrapped = $inner . '; echo ""; echo "[PROCESO FINALIZADO] (tmux: Ctrl+B luego D para despegar, o Ctrl+B luego X y Y para cerrar)."';
    [$code, , $err] = run_external_capture([$tmux, 'new-session', '-d', '-s', $session, 'bash', '-lc', $wrapped]);
    if ($code !== 0) {
        out_warn("No se pudo iniciar tmux ({$err}); continuando en terminal directa.");
        return;
    }
    run_external_capture([$tmux, 'set-option', '-t', $session, 'remain-on-exit', 'on']);
    out_ok("Sesion tmux iniciada: {$session}");
    out_line("  Adjuntar: tmux attach -t {$session}");
    exit(0);
}

/**
 * Extrae la primera linea util de un mensaje de error.
 *
 * @param string $text
 * @return string
 */
function extract_first_error_line(string $text): string {
    foreach (preg_split('/\R/', trim($text)) as $line) {
        $t = trim($line);
        if ($t !== '') {
            return safe_strimwidth($t, 0, 180, '...');
        }
    }
    return 'sin detalle';
}

/**
 * Formatea bytes a unidades legibles.
 *
 * @param int $bytes
 * @return string
 */
function format_bytes(int $bytes): string {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $v = (float)max(0, $bytes);
    $i = 0;
    while ($v >= 1024 && $i < count($units) - 1) {
        $v /= 1024;
        $i++;
    }
    return sprintf('%.2f %s', $v, $units[$i]);
}

function audit_log(array &$audit, string $module, string $status, string $message): void {
    $audit['entries'][] = [
        'ts' => date('Y-m-d H:i:s'),
        'module' => $module,
        'status' => $status,
        'message' => $message,
    ];
}

function out_heading(string $msg): void {
    fwrite(STDOUT, "== {$msg} ==\n");
}

function out_section(string $msg): void {
    fwrite(STDOUT, "\n{$msg}\n");
}

function out_separator(): void {
    fwrite(STDOUT, str_repeat('-', 79) . "\n");
}

function out_line(string $msg): void {
    fwrite(STDOUT, "{$msg}\n");
}

function out_ok(string $msg): void {
    fwrite(STDOUT, "  [OK] {$msg}\n");
}

function out_warn(string $msg): void {
    fwrite(STDOUT, "  [AVISO] {$msg}\n");
}

function out_error(string $msg): void {
    fwrite(STDERR, "  [ERROR] {$msg}\n");
}
