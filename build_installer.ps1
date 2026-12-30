# Rebuilds moodle_5x_cli_scripts.zip and the self-contained Linux installer install_moodle_cli_suite.sh
# Desarrollado por la Dirección de Entornos Virtuales de la Universidad Nacional de Moreno
$ErrorActionPreference = 'Stop'

$root = 'd:\Proyectos\Scripts'
$suiteFiles = @(
    'moodle_cli_console.php',
    'reset_category_courses.php',
    'delete_inactive_users.php',
    'anonymize_users.php',
    'upgrade_moodle.php',
    'maintain_server_storage.php',
    'build_signed_phar.php',
    'consola_moodle',
    'readme.txt'
)

# 1. Verify all files exist and normalize to UTF-8 (no BOM) + Linux LF.
$utf8NoBom = [System.Text.UTF8Encoding]::new($false)
foreach ($f in $suiteFiles) {
    $full = Join-Path $root $f
    if (-not (Test-Path $full)) {
        throw "Falta archivo requerido: $full"
    }
    $raw = [System.IO.File]::ReadAllText($full, $utf8NoBom)
    $norm = $raw -replace "`r`n", "`n" -replace "`r", "`n"
    [System.IO.File]::WriteAllText($full, $norm, $utf8NoBom)
}

# 2. Rebuild moodle_5x_cli_scripts_v4.8.zip (and canonical moodle_5x_cli_scripts.zip) + VERSION
$suiteVersion = '4.8'
[System.IO.File]::WriteAllText((Join-Path $root 'VERSION'), "$suiteVersion`n", $utf8NoBom)
$zipPath = Join-Path $root 'moodle_5x_cli_scripts.zip'
$zipVersionedPath = Join-Path $root "moodle_5x_cli_scripts_v${suiteVersion}.zip"
if (Test-Path $zipPath) { Remove-Item $zipPath -Force }
if (Test-Path $zipVersionedPath) { Remove-Item $zipVersionedPath -Force }
$fullPaths = $suiteFiles | ForEach-Object { Join-Path $root $_ }
Compress-Archive -Path $fullPaths -DestinationPath $zipVersionedPath -CompressionLevel Optimal
Copy-Item $zipVersionedPath $zipPath -Force

# 3. Build tar.gz payload (clean staging dir) and compute SHA-256
$tmpStage = Join-Path $env:TEMP ('unm_moodle_pkg_' + [Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $tmpStage | Out-Null
$tarGz = Join-Path $env:TEMP ('unm_moodle_pkg_' + [Guid]::NewGuid().ToString('N') + '.tar.gz')

try {
    foreach ($f in $suiteFiles) {
        Copy-Item (Join-Path $root $f) (Join-Path $tmpStage $f)
    }
    Push-Location $tmpStage
    & tar -czf $tarGz @suiteFiles
    if ($LASTEXITCODE -ne 0) {
        throw "tar -czf fallo con codigo $LASTEXITCODE"
    }
    Pop-Location

    $tarBytes = [System.IO.File]::ReadAllBytes($tarGz)
    $sha = [System.Security.Cryptography.SHA256]::Create()
    $payloadSha = ([System.BitConverter]::ToString($sha.ComputeHash($tarBytes)) -replace '-', '').ToLower()
    $b64Raw = [System.Convert]::ToBase64String($tarBytes)
    # Wrap base64 at 76 chars per line for clean POSIX compatibility
    $sb = [System.Text.StringBuilder]::new($b64Raw.Length + [int]($b64Raw.Length / 76) + 16)
    for ($i = 0; $i -lt $b64Raw.Length; $i += 76) {
        $len = [Math]::Min(76, $b64Raw.Length - $i)
        [void]$sb.Append($b64Raw.Substring($i, $len))
        [void]$sb.Append("`n")
    }
    $b64Wrapped = $sb.ToString()

    $header = @'
#!/usr/bin/env bash
# ==============================================================================
# Instalador / Actualizador Global Autocontenido v4.8 — Suite CLI Moodle 5.x
# Desarrollado por la Dirección de Entornos Virtuales de la Universidad Nacional de Moreno
#
# Uso (instala desde cero o actualiza automaticamente una instalacion previa):
#   sudo bash install_moodle_cli_suite_v4.8.sh
#   sudo bash install_moodle_cli_suite_v4.8.sh --moodle-root=/var/www/html/moodle
# ==============================================================================
set -euo pipefail

SUITE_VERSION="4.8"
PAYLOAD_SHA256="__PAYLOAD_SHA256__"
EXPLICIT_ROOT="${MOODLE_ROOT:-}"
WEB_USER="${MOODLE_WEB_USER:-}"
KEEP_INSTALLER=0

for arg in "$@"; do
    case "$arg" in
        --moodle-root=*)
            EXPLICIT_ROOT="${arg#--moodle-root=}"
            ;;
        --web-user=*)
            WEB_USER="${arg#--web-user=}"
            ;;
        --keep-installer)
            KEEP_INSTALLER=1
            ;;
        -h|--help)
            cat <<'USAGE'
Uso: sudo bash install_moodle_cli_suite.sh [OPCIONES]

Instala todos los scripts CLI de la suite UNM en <moodle_root>/admin/cli/ y
registra el comando global /usr/local/bin/consola_moodle.

Opciones:
  --moodle-root=RUTA   Ruta explicita a la raiz de Moodle (defecto: auto-detectada
                       desde la ubicacion del instalador, $PWD o /var/www/html/moodle).
  --web-user=USUARIO   Usuario propietario web (defecto: auto-detectado, ej. www-data).
  --keep-installer     Conserva este script instalador tras finalizar.
  -h, --help           Muestra esta ayuda.
USAGE
            exit 0
            ;;
        *)
            echo "Error: Opcion desconocida '$arg'. Use --help." >&2
            exit 1
            ;;
    esac
done

if [[ "$(id -u)" -ne 0 ]]; then
    echo "Error: Ejecute el instalador como root o con sudo:" >&2
    echo "  sudo bash $0 $*" >&2
    exit 1
fi

for req in base64 tar; do
    if ! command -v "$req" >/dev/null 2>&1; then
        echo "Error: Falta la herramienta requerida '$req' en PATH." >&2
        exit 1
    fi
done

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

detect_moodle_root() {
    if [[ -n "$EXPLICIT_ROOT" ]]; then
        [[ -f "$EXPLICIT_ROOT/config.php" && -d "$EXPLICIT_ROOT/admin/cli" ]] && { printf '%s\n' "$EXPLICIT_ROOT"; return 0; }
        return 1
    fi
    local start_dir
    for start_dir in "$SCRIPT_DIR" "$PWD"; do
        local dir="$start_dir"
        while true; do
            if [[ -f "$dir/config.php" && -d "$dir/admin/cli" ]]; then
                printf '%s\n' "$dir"
                return 0
            fi
            [[ "$dir" == "/" ]] && break
            dir="$(dirname "$dir")"
        done
    done
    local candidate
    for candidate in /var/www/html/moodle /var/www/moodle /srv/www/moodle; do
        if [[ -f "$candidate/config.php" && -d "$candidate/admin/cli" ]]; then
            printf '%s\n' "$candidate"
            return 0
        fi
    done
    return 1
}

if ! MOODLE_ROOT_RESOLVED="$(detect_moodle_root)"; then
    echo "Error: No se pudo detectar la raiz de Moodle (config.php + admin/cli)." >&2
    echo "Indiquela manualmente: sudo bash $0 --moodle-root=/var/www/html/moodle" >&2
    exit 1
fi

CLI_DIR="$MOODLE_ROOT_RESOLVED/admin/cli"

detect_web_user() {
    if [[ -n "$WEB_USER" ]]; then
        printf '%s\n' "$WEB_USER"
        return 0
    fi
    local owner
    owner="$(stat -c '%U' "$MOODLE_ROOT_RESOLVED/config.php" 2>/dev/null || true)"
    if [[ -n "$owner" && "$owner" != "root" && "$owner" != "UNKNOWN" ]]; then
        printf '%s\n' "$owner"
        return 0
    fi
    local u
    for u in www-data apache nginx http httpd; do
        if id "$u" >/dev/null 2>&1; then
            printf '%s\n' "$u"
            return 0
        fi
    done
    printf 'root\n'
}

TARGET_USER="$(detect_web_user)"
TARGET_GROUP="$(id -gn "$TARGET_USER" 2>/dev/null || printf '%s' "$TARGET_USER")"

PREV_VERSION="ninguna (instalacion limpia)"
IS_UPGRADE=0
if [[ -f "$CLI_DIR/.unm_cli_suite_version" ]]; then
    PREV_VERSION="$(cat "$CLI_DIR/.unm_cli_suite_version" 2>/dev/null || echo 'desconocida')"
    IS_UPGRADE=1
elif [[ -f "$CLI_DIR/moodle_cli_console.php" || -x "/usr/local/bin/consola_moodle" ]]; then
    PREV_VERSION="v1.x (instalacion previa detectada)"
    IS_UPGRADE=1
fi

echo "== Instalador / Actualizador Global Suite CLI Moodle 5.x (UNM) [v${SUITE_VERSION}] =="
echo "  Modo         : $([[ "$IS_UPGRADE" -eq 1 ]] && echo "ACTUALIZACION (${PREV_VERSION} -> v${SUITE_VERSION})" || echo "INSTALACION NUEVA (v${SUITE_VERSION})")"
echo "  Raiz Moodle  : $MOODLE_ROOT_RESOLVED"
echo "  Destino CLI  : $CLI_DIR"
echo "  Comando      : /usr/local/bin/consola_moodle"
echo "  Usuario web  : $TARGET_USER:$TARGET_GROUP"
echo ""

if [[ "$IS_UPGRADE" -eq 1 ]]; then
    PREV_BAK="/tmp/unm_moodle_suite_prev_$(date +%Y%m%d_%H%M%S)"
    mkdir -p "$PREV_BAK"
    for f in moodle_cli_console.php reset_category_courses.php delete_inactive_users.php anonymize_users.php upgrade_moodle.php maintain_server_storage.php build_signed_phar.php readme.txt; do
        [[ -f "$CLI_DIR/$f" ]] && cp -a "$CLI_DIR/$f" "$PREV_BAK/"
    done
    [[ -f "/usr/local/bin/consola_moodle" ]] && cp -a "/usr/local/bin/consola_moodle" "$PREV_BAK/"
    echo "  [BACKUP] Version anterior respaldada en: $PREV_BAK"
    echo ""
fi

TMP_DIR="$(mktemp -d /tmp/unm_moodle_install.XXXXXX)"
trap 'rm -rf "$TMP_DIR"' EXIT

ARCHIVE_LINE="$(awk '/^__ARCHIVE_BELOW__$/{print NR + 1; exit 0;}' "$0")"
if [[ -z "$ARCHIVE_LINE" ]]; then
    echo "Error: No se encontro el marcador de paquete embebido." >&2
    exit 1
fi

echo "[1/4] Extrayendo y verificando integridad SHA-256 del paquete..."
tail -n +"$ARCHIVE_LINE" "$0" | base64 -d > "$TMP_DIR/suite.tar.gz"

if command -v sha256sum >/dev/null 2>&1; then
    ACTUAL_SHA="$(sha256sum "$TMP_DIR/suite.tar.gz" | awk '{print $1}')"
    if [[ "$ACTUAL_SHA" != "$PAYLOAD_SHA256" ]]; then
        echo "Error: Integridad SHA-256 invalida (esperado $PAYLOAD_SHA256, obtenido $ACTUAL_SHA)." >&2
        exit 1
    fi
    echo "  [OK] SHA-256 verificado: $ACTUAL_SHA"
fi

tar -xzf "$TMP_DIR/suite.tar.gz" -C "$TMP_DIR"

echo "[2/4] Instalando scripts en $CLI_DIR..."
SUITE_CLI_FILES=(
    moodle_cli_console.php
    reset_category_courses.php
    delete_inactive_users.php
    anonymize_users.php
    upgrade_moodle.php
    maintain_server_storage.php
    build_signed_phar.php
    readme.txt
)
for f in "${SUITE_CLI_FILES[@]}"; do
    install -m 0644 -o "$TARGET_USER" -g "$TARGET_GROUP" "$TMP_DIR/$f" "$CLI_DIR/$f"
    echo "  [OK] $CLI_DIR/$f"
done
printf '%s\n' "$SUITE_VERSION" > "$CLI_DIR/.unm_cli_suite_version"
chown "$TARGET_USER:$TARGET_GROUP" "$CLI_DIR/.unm_cli_suite_version"
chmod 0644 "$CLI_DIR/.unm_cli_suite_version"

echo "[3/4] Instalando comando global /usr/local/bin/consola_moodle..."
install -m 0755 -o root -g root "$TMP_DIR/consola_moodle" /usr/local/bin/consola_moodle
echo "  [OK] /usr/local/bin/consola_moodle"

echo "[4/4] Validando sintaxis PHP y Bash..."
PHP_LINT_BIN=""
for cand in /usr/bin/php8.3 /usr/bin/php8.2 /usr/bin/php8.4 /usr/bin/php8.1 /usr/bin/php8.0 "$(command -v php 2>/dev/null || true)"; do
    if [[ -n "$cand" && -x "$cand" ]]; then
        PHP_LINT_BIN="$cand"
        break
    fi
done
if [[ -n "$PHP_LINT_BIN" ]]; then
    PHP_LINT_VER="$("$PHP_LINT_BIN" -r 'echo PHP_VERSION;' 2>/dev/null || echo 'desconocida')"
    for f in "${SUITE_CLI_FILES[@]}"; do
        [[ "$f" == *.php ]] || continue
        "$PHP_LINT_BIN" -l "$CLI_DIR/$f" >/dev/null
    done
    echo "  [OK] Sintaxis PHP validada en todos los scripts ($PHP_LINT_BIN / PHP $PHP_LINT_VER)."
else
    echo "  [AVISO] 'php' no encontrado en PATH; validacion php -l omitida."
fi
bash -n /usr/local/bin/consola_moodle
echo "  [OK] Sintaxis Bash validada en /usr/local/bin/consola_moodle."

echo ""
echo "=============================================================================="
echo " $([[ "$IS_UPGRADE" -eq 1 ]] && echo "Actualizacion a v${SUITE_VERSION}" || echo "Instalacion v${SUITE_VERSION}") completada correctamente."
echo " Ahora puede operar desde CUALQUIER directorio escribiendo:"
echo "   consola_moodle                # Modo normal (como $TARGET_USER)"
echo "   consola_moodle --tmux         # Modo normal en sesion tmux persistente"
echo "   consola_moodle --root --tmux  # Modo administrador (para upgrade_moodle.php)"
echo "=============================================================================="
exit 0
__ARCHIVE_BELOW__
'@

    $headerNorm = (($header -replace "`r`n", "`n" -replace "`r", "`n").TrimEnd("`n") + "`n").Replace('__PAYLOAD_SHA256__', $payloadSha)
    $installerPath = Join-Path $root 'install_moodle_cli_suite.sh'
    $installerVersionedPath = Join-Path $root "install_moodle_cli_suite_v${suiteVersion}.sh"
    [System.IO.File]::WriteAllText($installerVersionedPath, $headerNorm + $b64Wrapped, $utf8NoBom)
    [System.IO.File]::WriteAllText($installerPath, $headerNorm + $b64Wrapped, $utf8NoBom)

    Write-Output "install_moodle_cli_suite_v${suiteVersion}.sh generado: $((Get-Item $installerVersionedPath).Length) bytes | payload_sha256=$payloadSha"
    Write-Output "install_moodle_cli_suite.sh actualizado     : $((Get-Item $installerPath).Length) bytes"
    Write-Output "moodle_5x_cli_scripts_v${suiteVersion}.zip generado  : $((Get-Item $zipVersionedPath).Length) bytes"
    Write-Output "moodle_5x_cli_scripts.zip actualizado       : $((Get-Item $zipPath).Length) bytes"
} finally {
    if (Test-Path $tmpStage) { Remove-Item $tmpStage -Recurse -Force }
    if (Test-Path $tarGz) { Remove-Item $tarGz -Force }
}
