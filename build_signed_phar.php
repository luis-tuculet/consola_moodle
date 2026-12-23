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
 * Generador de paquete PHAR firmado criptograficamente (OpenSSL RSA-2048) para la suite
 * de scripts CLI de Moodle 5.x de la Universidad Nacional de Moreno.
 *
 * Ejecutar en el servidor Linux (o estacion con PHP 8.2+ y extension openssl):
 *   php -d phar.readonly=0 build_signed_phar.php
 *
 * Salida generada:
 *  - moodle_unm_tools.phar          (archivo ejecutable firmado con clave privada RSA-2048)
 *  - moodle_unm_tools.phar.pubkey   (clave publica requerida junto al .phar para verificacion nativa)
 *  - unm_dev_private.pem            (clave privada 0600 — CUSTODIAR FUERA DEL SERVIDOR DE PRODUCCION)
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
    exit("Acceso denegado: este generador solo puede ejecutarse desde CLI.\n");
}

define('UNM_DEV_WATERMARK', 'Desarrollado por la Dirección de Entornos Virtuales de la Universidad Nacional de Moreno');
define('UNM_DEV_WATERMARK_SHA256', '8ae2508807b0d0f925c3dd5172fe7911ccb90df6996f2d54ec08542c6ab8cbf8');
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

if (!hash_equals(UNM_DEV_WATERMARK_SHA256, hash('sha256', UNM_DEV_WATERMARK))) {
    fwrite(STDERR, "Error de integridad: la marca institucional de la Direccion de Entornos Virtuales (UNM) fue alterada.\n");
    exit(2);
}

$opts = parse_builder_options($argv);
if ($opts['help']) {
    print_builder_help();
    exit(0);
}

// -----------------------------------------------------------------------------
// 1. Pre-flight: requisitos de PHP (Phar escribible + OpenSSL).
// -----------------------------------------------------------------------------
if (!class_exists('Phar')) {
    fwrite(STDERR, "Error: La extension PHP 'Phar' no esta disponible en este binario (" . PHP_BINARY . ").\n");
    exit(2);
}
if (!Phar::canWrite()) {
    fwrite(
        STDERR,
        "Error: phar.readonly esta habilitado en php.ini.\n" .
        "Ejecute este script desactivandolo temporalmente:\n" .
        "  php -d phar.readonly=0 " . basename(__FILE__) . "\n"
    );
    exit(2);
}
if (!extension_loaded('openssl') || !function_exists('openssl_pkey_new')) {
    fwrite(STDERR, "Error: La extension PHP 'openssl' es obligatoria para firmar el PHAR con RSA-2048.\n");
    exit(2);
}

$sourcedir = realpath($opts['source_dir']);
if ($sourcedir === false || !is_dir($sourcedir)) {
    fwrite(STDERR, "Error: Directorio fuente invalido: '{$opts['source_dir']}'.\n");
    exit(2);
}

$outputpath = $opts['output'];
if (!str_ends_with(strtolower($outputpath), '.phar')) {
    fwrite(STDERR, "Error: El archivo de salida (--output) debe terminar en '.phar'.\n");
    exit(2);
}
$outputdir = dirname($outputpath);
if (!is_dir($outputdir) && !mkdir($outputdir, 0755, true)) {
    fwrite(STDERR, "Error: No se pudo crear el directorio de salida '{$outputdir}'.\n");
    exit(2);
}

$privkeypath = $opts['private_key'] ?? ($outputdir . DIRECTORY_SEPARATOR . 'unm_dev_private.pem');
$pubkeypath = $outputpath . '.pubkey';

$scripts = [
    'console'      => 'moodle_cli_console.php',
    'reset'        => 'reset_category_courses.php',
    'delete-users' => 'delete_inactive_users.php',
    'anonymize'    => 'anonymize_users.php',
    'upgrade'      => 'upgrade_moodle.php',
];

fwrite(STDOUT, str_repeat('=', 79) . PHP_EOL);
fwrite(STDOUT, "  COMPILADOR DE PHAR FIRMADO (OpenSSL RSA-2048) - SUITE CLI MOODLE 5.x" . PHP_EOL);
fwrite(STDOUT, "  " . UNM_DEV_WATERMARK . PHP_EOL);
fwrite(STDOUT, str_repeat('=', 79) . PHP_EOL);

// -----------------------------------------------------------------------------
// 2. Validar existencia, sintaxis (php -l) e integridad de la marca en los 5 scripts.
// -----------------------------------------------------------------------------
fwrite(STDOUT, "[1/5] Validando scripts fuente, sintaxis PHP e integridad de marca institucional...\n");
foreach ($scripts as $subcmd => $filename) {
    $fullpath = $sourcedir . DIRECTORY_SEPARATOR . $filename;
    if (!is_file($fullpath) || !is_readable($fullpath)) {
        fwrite(STDERR, "Error: Falta el script obligatorio '{$fullpath}'.\n");
        exit(2);
    }

    $content = file_get_contents($fullpath);
    if ($content === false) {
        fwrite(STDERR, "Error: No se pudo leer '{$fullpath}'.\n");
        exit(2);
    }

    if (strpos($content, UNM_DEV_WATERMARK) === false || strpos($content, UNM_DEV_WATERMARK_SHA256) === false) {
        fwrite(
            STDERR,
            "Error de integridad: '{$filename}' no contiene la marca institucional UNM o su hash SHA-256 intactos.\n"
        );
        exit(2);
    }

    // Validar sintaxis PHP mediante php -l sin shell intermedio.
    $pipes = [];
    $proc = proc_open([PHP_BINARY, '-l', $fullpath], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        fwrite(STDERR, "Error: No se pudo ejecutar 'php -l' sobre '{$filename}'.\n");
        exit(2);
    }
    fclose($pipes[0]);
    $lintout = trim((string)stream_get_contents($pipes[1]));
    $linterr = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0) {
        fwrite(STDERR, "Error de sintaxis en '{$filename}':\n{$lintout}\n{$linterr}\n");
        exit(2);
    }

    fwrite(STDOUT, sprintf("  OK  %-28s -> subcomando '%s'\n", $filename, $subcmd));
}

// -----------------------------------------------------------------------------
// 3. Cargar o generar par de claves RSA-2048 OpenSSL.
// -----------------------------------------------------------------------------
fwrite(STDOUT, "[2/5] Preparando par de claves OpenSSL RSA-2048...\n");
$privkeypem = '';
$pubkeypem = '';

if (!$opts['force_new_key'] && is_file($privkeypath) && is_readable($privkeypath)) {
    $rawpriv = file_get_contents($privkeypath);
    $pkey = $rawpriv !== false ? openssl_pkey_get_private($rawpriv) : false;
    if ($pkey === false) {
        fwrite(STDERR, "Error: La clave privada existente '{$privkeypath}' no es valida (o tiene passphrase).\n");
        exit(2);
    }
    $details = openssl_pkey_get_details($pkey);
    if (!is_array($details) || empty($details['key'])) {
        fwrite(STDERR, "Error: No se pudo derivar la clave publica desde '{$privkeypath}'.\n");
        exit(2);
    }
    $privkeypem = (string)$rawpriv;
    $pubkeypem = (string)$details['key'];
    fwrite(STDOUT, "  Reutilizando clave privada existente: {$privkeypath}\n");
} else {
    $res = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    if ($res === false) {
        fwrite(STDERR, "Error: openssl_pkey_new() fallo al generar RSA-2048: " . (string)openssl_error_string() . "\n");
        exit(2);
    }
    if (!openssl_pkey_export($res, $privkeypem)) {
        fwrite(STDERR, "Error: openssl_pkey_export() fallo: " . (string)openssl_error_string() . "\n");
        exit(2);
    }
    $details = openssl_pkey_get_details($res);
    if (!is_array($details) || empty($details['key'])) {
        fwrite(STDERR, "Error: No se pudo extraer la clave publica RSA-2048.\n");
        exit(2);
    }
    $pubkeypem = (string)$details['key'];

    if (file_put_contents($privkeypath, $privkeypem) === false) {
        fwrite(STDERR, "Error: No se pudo guardar la clave privada en '{$privkeypath}'.\n");
        exit(2);
    }
    @chmod($privkeypath, 0600);
    fwrite(STDOUT, "  Nueva clave privada RSA-2048 generada (0600): {$privkeypath}\n");
}

// -----------------------------------------------------------------------------
// 4. Construir archivo PHAR con stub multi-comando y firmar con RSA-2048.
// -----------------------------------------------------------------------------
fwrite(STDOUT, "[3/5] Empaquetando scripts en '{$outputpath}'...\n");
if (is_file($outputpath) && !@unlink($outputpath)) {
    fwrite(STDERR, "Error: No se pudo reemplazar el archivo existente '{$outputpath}'.\n");
    exit(2);
}

$alias = basename($outputpath);
$phar = new Phar($outputpath, 0, $alias);
$phar->startBuffering();

foreach ($scripts as $filename) {
    $fullpath = $sourcedir . DIRECTORY_SEPARATOR . $filename;
    $raw = file_get_contents($fullpath);
    if ($raw === false) {
        fwrite(STDERR, "Error leyendo '{$fullpath}'.\n");
        exit(2);
    }
    // Eliminar shebang inicial en los scripts embebidos para evitar que PHP lo imprima al hacer require.
    $raw = (string)preg_replace('/\A#![^\r\n]*\r?\n/', '', $raw);
    $phar->addFromString($filename, $raw);
}

$readmepath = $sourcedir . DIRECTORY_SEPARATOR . 'readme.txt';
if (is_file($readmepath) && is_readable($readmepath)) {
    $phar->addFile($readmepath, 'readme.txt');
}

$builddate = gmdate('Y-m-d\TH:i:s\Z');
$stub = build_phar_stub($alias, $builddate);
$phar->setStub($stub);

fwrite(STDOUT, "[4/5] Firmando criptograficamente el PHAR con OpenSSL RSA-2048...\n");
$phar->setSignatureAlgorithm(Phar::OPENSSL, $privkeypem);
$phar->stopBuffering();
unset($phar);

if (file_put_contents($pubkeypath, $pubkeypem) === false) {
    fwrite(STDERR, "Error: No se pudo escribir la clave publica en '{$pubkeypath}'.\n");
    exit(2);
}
@chmod($outputpath, 0755);
@chmod($pubkeypath, 0644);

// -----------------------------------------------------------------------------
// 5. Verificacion criptografica inmediata (apertura + ejecucion --verify).
// -----------------------------------------------------------------------------
fwrite(STDOUT, "[5/5] Verificando firma criptografica OpenSSL del PHAR generado...\n");
try {
    $check = new Phar($outputpath);
    $sig = $check->getSignature();
    if (!is_array($sig) || ($sig['hash_type'] ?? '') !== 'OpenSSL') {
        throw new RuntimeException('Tipo de firma inesperado: ' . var_export($sig, true));
    }
    fwrite(STDOUT, "  Firma verificada : {$sig['hash_type']} ({$sig['hash']})\n");
} catch (Throwable $e) {
    fwrite(STDERR, "Error verificando la firma del PHAR: " . $e->getMessage() . "\n");
    exit(2);
}

$pipes = [];
$vproc = proc_open([PHP_BINARY, $outputpath, '--verify'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (is_resource($vproc)) {
    fclose($pipes[0]);
    $vout = trim((string)stream_get_contents($pipes[1]));
    $verr = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($vproc) !== 0) {
        fwrite(STDERR, "Error en auto-prueba --verify:\n{$vout}\n{$verr}\n");
        exit(2);
    }
}

$pharsize = number_format((int)filesize($outputpath));
fwrite(STDOUT, PHP_EOL . str_repeat('=', 79) . PHP_EOL);
fwrite(STDOUT, "  PHAR FIRMADO GENERADO CORRECTAMENTE ({$pharsize} bytes)" . PHP_EOL);
fwrite(STDOUT, str_repeat('=', 79) . PHP_EOL);
fwrite(STDOUT, "  Archivo ejecutable : {$outputpath}\n");
fwrite(STDOUT, "  Clave publica      : {$pubkeypath}\n");
fwrite(STDOUT, "  Clave privada      : {$privkeypath}  [NO COPIAR A PRODUCCION]\n\n");
fwrite(STDOUT, "Despliegue recomendado en el servidor Moodle:\n");
fwrite(STDOUT, "  1. Copie UNICAMENTE los archivos .phar y .phar.pubkey a <moodle_root>/admin/cli/:\n");
fwrite(STDOUT, "       sudo cp {$alias} {$alias}.pubkey /var/www/html/moodle/admin/cli/\n");
fwrite(STDOUT, "       sudo chown root:www-data /var/www/html/moodle/admin/cli/{$alias}*\n");
fwrite(STDOUT, "       sudo chmod 0750 /var/www/html/moodle/admin/cli/{$alias}\n");
fwrite(STDOUT, "       sudo chmod 0640 /var/www/html/moodle/admin/cli/{$alias}.pubkey\n");
fwrite(STDOUT, "  2. (Opcional, inmutabilidad en disco Linux ext4/xfs):\n");
fwrite(STDOUT, "       sudo chattr +i /var/www/html/moodle/admin/cli/{$alias} /var/www/html/moodle/admin/cli/{$alias}.pubkey\n");
fwrite(STDOUT, "  3. Uso diario:\n");
fwrite(STDOUT, "       sudo -u www-data php /var/www/html/moodle/admin/cli/{$alias} console\n");
fwrite(STDOUT, "       sudo -u www-data php /var/www/html/moodle/admin/cli/{$alias} reset --categoryid=5 --dry-run\n");
fwrite(STDOUT, "       sudo -u www-data php /var/www/html/moodle/admin/cli/{$alias} --verify\n");
fwrite(STDOUT, "  4. Guarde '{$privkeypath}' en una boveda segura fuera del servidor de produccion.\n");
exit(0);

// =============================================================================
// Funciones auxiliares del compilador.
// =============================================================================

/**
 * Genera el stub CLI multi-comando embebido dentro del PHAR.
 *
 * @param string $alias
 * @param string $builddate
 * @return string
 */
function build_phar_stub(string $alias, string $builddate): string {
    $watermark = UNM_DEV_WATERMARK;
    $hash = UNM_DEV_WATERMARK_SHA256;
    $close = '?' . '>';

    return <<<PHP
#!/usr/bin/env php
<?php
if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
    }
    exit("Acceso denegado: este paquete PHAR solo puede ejecutarse desde CLI.\\n");
}

define('UNM_DEV_WATERMARK', '{$watermark}');
define('UNM_DEV_WATERMARK_SHA256', '{$hash}');
define('UNM_PHAR_BUILD_DATE', '{$builddate}');

if (!hash_equals(UNM_DEV_WATERMARK_SHA256, hash('sha256', UNM_DEV_WATERMARK))) {
    fwrite(STDERR, "Error de integridad: marca institucional UNM alterada.\\n");
    exit(2);
}

Phar::mapPhar('{$alias}');

\$routes = [
    'console'      => 'moodle_cli_console.php',
    'reset'        => 'reset_category_courses.php',
    'delete-users' => 'delete_inactive_users.php',
    'anonymize'    => 'anonymize_users.php',
    'upgrade'      => 'upgrade_moodle.php',
];

\$subcmd = \$argv[1] ?? '--help';

if (\$subcmd === '--verify' || \$subcmd === '--version' || \$subcmd === '-V') {
    \$pharobj = new Phar(Phar::running(false));
    \$sig = \$pharobj->getSignature();
    fwrite(STDOUT, "Suite CLI Moodle 5.x - {$alias}\\n");
    fwrite(STDOUT, "Autoria   : " . UNM_DEV_WATERMARK . "\\n");
    fwrite(STDOUT, "Compilado : " . UNM_PHAR_BUILD_DATE . "\\n");
    fwrite(STDOUT, "Firma     : " . (\$sig['hash_type'] ?? 'desconocida') . " (" . (\$sig['hash'] ?? '') . ")\\n");
    fwrite(STDOUT, "Marca SHA : " . UNM_DEV_WATERMARK_SHA256 . " [OK]\\n");
    exit(0);
}

if (\$subcmd === '--help' || \$subcmd === '-h' || !isset(\$routes[\$subcmd])) {
    \$out = (\$subcmd === '--help' || \$subcmd === '-h') ? STDOUT : STDERR;
    if (\$subcmd !== '--help' && \$subcmd !== '-h') {
        fwrite(STDERR, "Subcomando desconocido: '{\$subcmd}'.\\n\\n");
    }
    fwrite(\$out, "Suite CLI de Administracion Moodle 5.x (PHAR firmado criptograficamente)\\n");
    fwrite(\$out, UNM_DEV_WATERMARK . "\\n\\n");
    fwrite(\$out, "Uso:\\n");
    fwrite(\$out, "  sudo -u www-data php admin/cli/{$alias} <subcomando> [opciones del script]\\n\\n");
    fwrite(\$out, "Subcomandos disponibles:\\n");
    fwrite(\$out, "  console       Consola interactiva (menu guiado, 31 scripts core + 4 propios + tmux)\\n");
    fwrite(\$out, "  reset         Reinicio masivo de cursos por categoria y subcategorias\\n");
    fwrite(\$out, "  delete-users  Eliminacion segura de usuarios inactivos (>2 anos sin rol Gestor)\\n");
    fwrite(\$out, "  anonymize     Anonimizacion masiva de username/email para entornos de prueba\\n");
    fwrite(\$out, "  upgrade       Actualizador automatico multi-salto (2.x-5.x -> 5.3+ LTS)\\n");
    fwrite(\$out, "  --verify      Muestra autoria institucional y verifica la firma OpenSSL del PHAR\\n");
    fwrite(\$out, "  --help        Muestra esta ayuda\\n\\n");
    fwrite(\$out, "Ejemplos:\\n");
    fwrite(\$out, "  sudo -u www-data php admin/cli/{$alias} console\\n");
    fwrite(\$out, "  sudo -u www-data php -d memory_limit=2G admin/cli/{$alias} reset --categoryid=5 --dry-run\\n");
    fwrite(\$out, "  sudo -u www-data php admin/cli/{$alias} upgrade --dry-run\\n");
    exit((\$subcmd === '--help' || \$subcmd === '-h') ? 0 : 2);
}

// Reconstruir \$argv y \$_SERVER['argv'] removiendo el subcomando para que cada script reciba sus flags limpios.
\$newargv = array_merge([\$argv[0]], array_slice(\$argv, 2));
\$argv = \$newargv;
\$argc = count(\$newargv);
\$_SERVER['argv'] = \$newargv;
\$_SERVER['argc'] = \$argc;
define('UNM_PHAR_SUBCOMMAND', \$subcmd);

require 'phar://{$alias}/' . \$routes[\$subcmd];
__HALT_COMPILER(); {$close}

PHP;
}

/**
 * Parsea las opciones CLI del compilador.
 *
 * @param string[] $argv
 * @return array
 */
function parse_builder_options(array $argv): array {
    $opts = [
        'help' => false,
        'source_dir' => __DIR__,
        'output' => __DIR__ . DIRECTORY_SEPARATOR . 'moodle_unm_tools.phar',
        'private_key' => null,
        'force_new_key' => false,
    ];
    for ($i = 1; $i < count($argv); $i++) {
        $arg = $argv[$i];
        if ($arg === '-h' || $arg === '--help') {
            $opts['help'] = true;
        } else if (str_starts_with($arg, '--source-dir=')) {
            $opts['source_dir'] = substr($arg, 13);
        } else if (str_starts_with($arg, '--output=')) {
            $opts['output'] = substr($arg, 9);
        } else if (str_starts_with($arg, '--private-key=')) {
            $opts['private_key'] = substr($arg, 14);
        } else if ($arg === '--force-new-key') {
            $opts['force_new_key'] = true;
        } else {
            fwrite(STDERR, "Opcion desconocida: '{$arg}'. Use --help.\n");
            exit(2);
        }
    }
    return $opts;
}

/**
 * Imprime la ayuda del compilador PHAR.
 *
 * @return void
 */
function print_builder_help(): void {
    fwrite(STDOUT, <<<'EOT'
Compilador de PHAR firmado con OpenSSL RSA-2048 para la Suite CLI Moodle 5.x.
Desarrollado por la Dirección de Entornos Virtuales de la Universidad Nacional de Moreno

Uso:
  php -d phar.readonly=0 build_signed_phar.php [OPCIONES]

Opciones:
  --source-dir=RUTA    Directorio donde residen los 5 scripts .php (por defecto: directorio actual).
  --output=RUTA        Ruta del archivo .phar de salida (por defecto: ./moodle_unm_tools.phar).
  --private-key=RUTA   Clave privada RSA PEM existente a reutilizar (si no existe, se genera una nueva 2048 bits).
  --force-new-key      Fuerza la generacion de un nuevo par de claves RSA-2048 sobrescribiendo la clave privada.
  -h, --help           Muestra esta ayuda.

Notas de seguridad:
  - PHP exige que 'moodle_unm_tools.phar.pubkey' se ubique junto a 'moodle_unm_tools.phar'.
  - Si alguien altera aunque sea 1 byte del .phar (incluida la marca institucional), PHP rechazara ejecutarlo.
  - NUNCA copie 'unm_dev_private.pem' a los servidores de produccion.
EOT . PHP_EOL);
}
