#!/usr/bin/env bash
# Installiert, aktualisiert oder entfernt den cthorny-Viewer (Scanner-Quartett) auf Ubuntu 24.04 (ohne Docker).
# Der Viewer läuft mit nginx und einem eigenen PHP-FPM-Pool und wird nur per HTTP ausgeliefert
# (HTTPS z. B. über einen vorgeschalteten Reverse Proxy).
#
# Erstinstallation (Config-Vorlage viewer-config.example.yaml aus demselben Release):
#   sudo bash install-viewer.sh --config config.yaml --dir /opt/cthorny-viewer [--port 80] [--server-name example.org]
# Upgrade (install-viewer.sh des neuen Release; Config, Port, Servername und User bleiben):
#   sudo bash install-viewer.sh --dir /opt/cthorny-viewer
# Deinstallation:
#   sudo bash install-viewer.sh --dir /opt/cthorny-viewer --uninstall [--purge]
#
# Optionen:
#   --dir <pfad>            Installationsort (Pflicht)
#   --config <datei>        Config übernehmen (Pflicht bei der Erstinstallation, sonst bleibt die bestehende)
#   --port <port>           HTTP-Port von nginx (Standard 80 bzw. der bisherige)
#   --server-name <name>    Hostname(s) für nginx, z. B. "quartett.example.org"; ohne Angabe ist der Viewer
#                           der Standard-Server auf dem Port (die nginx-Begrüßungsseite wird deaktiviert)
#   --user <name>           System-User des PHP-FPM-Pools (Standard cthorny-viewer)
#   --version <tag>         zu installierende Version, z. B. v0.2.0 (Standard: die Version dieses Skripts)
#   --uninstall             nginx-Site und PHP-FPM-Pool entfernen; <dir> bleibt erhalten
#   --purge                 mit --uninstall: zusätzlich <dir> und den User löschen
#   --yes                   Rückfrage bei --purge überspringen
#   -h, --help              diese Hilfe
#
# Aufbau von <dir>:
#   config.yaml             Konfiguration (nur für den User lesbar)
#   install.env             Version, User, Port und Servername der Installation
#   releases/<tag>/         entpackte Versionen (die letzten 3) mit vendor/
#   current -> releases/<tag>
#   cache/                  Cache der Dateien aus dem Bucket (cache.dir in der Config zeigt hierher)
set -euo pipefail

REPO=eliasheithecker/cthorny
DEFAULT_VERSION="__VERSION__"   # setzt release.yml auf den Tag des Release
NAME=cthorny-viewer
PHP_VERSION=8.3                 # PHP von Ubuntu 24.04
FPM_SERVICE="php$PHP_VERSION-fpm"
POOL_FILE="/etc/php/$PHP_VERSION/fpm/pool.d/$NAME.conf"
SOCKET="/run/php/$NAME.sock"
SITE_FILE="/etc/nginx/sites-available/$NAME"
SITE_LINK="/etc/nginx/sites-enabled/$NAME"
KEEP_RELEASES=3

# Prüft eine Config mit dem Code der Version (php <release>/… <config>) und gibt cache.dir aus.
# Viewer\Config::source() prüft Pflichtfelder und Endpunkt, ohne den Bucket zu kontaktieren.
# shellcheck disable=SC2016  # $argv usw. sind PHP, nicht Shell
CHECK_CONFIG_PHP='
require $argv[1] . "/vendor/autoload.php";
putenv("VIEWER_CONFIG=" . $argv[2]);
try {
    Viewer\Config::source();
} catch (Throwable $e) {
    fwrite(STDERR, "Konfiguration " . $argv[2] . " ungültig: " . $e->getMessage() . "\n");
    exit(1);
}
$config = Symfony\Component\Yaml\Yaml::parseFile($argv[2]);
echo (string) ($config["cache"]["dir"] ?? ".cache"), "\n";
'

usage() { sed -n '2,/^set -euo/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }
log() { echo "==> $*"; }
die() { echo "FEHLER: $*" >&2; exit 1; }

dir="" config="" port="" server_name="" run_user="" version="" uninstall=0 purge=0 yes=0
while [ $# -gt 0 ]; do
    case "$1" in
        --dir) dir="${2:?--dir braucht einen Pfad}"; shift 2 ;;
        --config) config="${2:?--config braucht eine Datei}"; shift 2 ;;
        --port) port="${2:?--port braucht eine Zahl}"; shift 2 ;;
        --server-name) server_name="${2:?--server-name braucht einen Namen}"; shift 2 ;;
        --user) run_user="${2:?--user braucht einen Namen}"; shift 2 ;;
        --version) version="${2:?--version braucht einen Tag}"; shift 2 ;;
        --uninstall) uninstall=1; shift ;;
        --purge) purge=1; shift ;;
        --yes) yes=1; shift ;;
        -h|--help) usage 0 ;;
        *) echo "Unbekannte Option: $1" >&2; usage 1 ;;
    esac
done

[ -n "$dir" ] || die "--dir fehlt (siehe -h)"
[ "$(id -u)" -eq 0 ] || die "bitte mit sudo bzw. als root ausführen"
dir=$(realpath -m "$dir")
case "$dir" in /|/usr|/usr/*|/etc|/etc/*|/var|/var/www|/bin|/sbin|/lib|/home|/root) die "--dir $dir ist kein geeigneter Installationsort" ;; esac
[ "$purge" -eq 0 ] || [ "$uninstall" -eq 1 ] || die "--purge nur zusammen mit --uninstall"

# Werte einer bestehenden Installation
INSTALLED_VERSION="" RUN_USER="" PORT="" SERVER_NAME=""
if [ -f "$dir/install.env" ]; then
    # shellcheck disable=SC1091
    . "$dir/install.env"
fi

# ---------------------------------------------------------------- Deinstallation
if [ "$uninstall" -eq 1 ]; then
    log "Entferne nginx-Site und PHP-FPM-Pool"
    rm -f "$SITE_LINK" "$SITE_FILE" "$POOL_FILE"
    if command -v nginx >/dev/null && nginx -t -q; then systemctl reload nginx; fi
    systemctl restart "$FPM_SERVICE" 2>/dev/null || true
    if [ "$purge" -eq 0 ]; then
        log "Fertig. $dir (Config, Cache) ist erhalten; komplett löschen mit --uninstall --purge"
        exit 0
    fi
    # Schutz: nur ein Verzeichnis löschen, das dieses Skript angelegt hat
    [ -f "$dir/install.env" ] || die "$dir/install.env fehlt; $dir stammt nicht von install-viewer.sh, lösche nicht"
    if [ "$yes" -eq 0 ]; then
        read -r -p "$dir und User ${RUN_USER:-?} endgültig löschen? [y/N] " answer < /dev/tty
        [[ "$answer" =~ ^[yYjJ]$ ]] || die "abgebrochen"
    fi
    rm -rf "$dir"
    if [ -n "$RUN_USER" ] && id "$RUN_USER" >/dev/null 2>&1; then
        userdel "$RUN_USER"
    fi
    log "Fertig. nginx und PHP sind weiter installiert."
    exit 0
fi

# ---------------------------------------------------------------- Parameter
version=${version:-$DEFAULT_VERSION}
case "$version" in
    v[0-9]*) ;;
    *) die "keine Version: dieses Skript stammt nicht aus einem Release, bitte --version <tag> angeben" ;;
esac

port=${port:-${PORT:-80}}
[[ "$port" =~ ^[0-9]+$ ]] && [ "$port" -ge 1 ] && [ "$port" -le 65535 ] || die "--port erwartet eine Zahl von 1 bis 65535"
server_name=${server_name:-$SERVER_NAME}
[[ "$server_name" =~ ^[A-Za-z0-9.*\ -]*$ ]] || die "--server-name: nur Hostnamen, durch Leerzeichen getrennt"

if [ -n "$RUN_USER" ] && [ -n "$run_user" ] && [ "$run_user" != "$RUN_USER" ]; then
    die "installiert für User $RUN_USER; einen anderen User nur nach --uninstall --purge"
fi
run_user=${run_user:-${RUN_USER:-cthorny-viewer}}

if [ -n "$config" ]; then
    [ -f "$config" ] || die "Config $config nicht gefunden"
elif [ ! -f "$dir/config.yaml" ]; then
    die "Erstinstallation: --config <datei> angeben (Vorlage: viewer-config.example.yaml aus dem Release $version)"
fi

# in einer Subshell, weil /etc/os-release u. a. VERSION setzt
# shellcheck disable=SC1091
os_id=$(. /etc/os-release && echo "${ID:-}")
# shellcheck disable=SC1091
os_version=$(. /etc/os-release && echo "${VERSION_ID:-}")
[ "$os_id" = ubuntu ] && [ "$os_version" = 24.04 ] || die "nur Ubuntu 24.04 wird unterstützt (gefunden: $os_id $os_version)"

release_url="https://github.com/$REPO/releases/download/$version"
if [ -n "$INSTALLED_VERSION" ]; then
    log "Upgrade $INSTALLED_VERSION -> $version in $dir (Port $port, Servername ${server_name:-Standard-Server})"
else
    log "Installiere $version nach $dir (Port $port, Servername ${server_name:-Standard-Server})"
fi

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
fetch() { curl -fsSL --retry 3 "$1" -o "$2" || die "Download fehlgeschlagen: $1"; }

# ---------------------------------------------------------------- Pakete
log "Installiere Pakete (apt)"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq --no-install-recommends \
    nginx "php$PHP_VERSION-fpm" "php$PHP_VERSION-cli" "php$PHP_VERSION-curl" "php$PHP_VERSION-xml" \
    "php$PHP_VERSION-mbstring" curl ca-certificates >/dev/null

# ---------------------------------------------------------------- User und Verzeichnisse
if ! id "$run_user" >/dev/null 2>&1; then
    log "Lege System-User $run_user an"
    useradd --system --user-group --home-dir "$dir" --no-create-home --shell /usr/sbin/nologin "$run_user"
fi
install -d -m 755 -o root -g root "$dir" "$dir/releases"
install -d -m 750 -o "$run_user" -g "$run_user" "$dir/cache"

# ---------------------------------------------------------------- Release
release_dir="$dir/releases/$version"
if [ -f "$release_dir/vendor/autoload.php" ]; then
    log "Version $version liegt bereits unter $release_dir"
else
    log "Lade $version"
    fetch "$release_url/SHA256SUMS" "$tmp/SHA256SUMS"
    fetch "$release_url/viewer.tar.gz" "$tmp/viewer.tar.gz"
    (cd "$tmp" && sha256sum --check --ignore-missing --quiet SHA256SUMS) || die "Prüfsumme falsch"
    rm -rf "$release_dir.tmp"
    mkdir -p "$release_dir.tmp"
    tar -xzf "$tmp/viewer.tar.gz" -C "$release_dir.tmp"
    rm -rf "$release_dir"
    mv "$release_dir.tmp" "$release_dir"
fi
touch "$release_dir"   # Reihenfolge beim Aufräumen alter Versionen

# ---------------------------------------------------------------- Config prüfen
if [ -n "$config" ]; then
    install -m 600 -o "$run_user" -g "$run_user" "$config" "$dir/config.yaml.new"
    candidate="$dir/config.yaml.new"
else
    candidate="$dir/config.yaml"
fi
# Platzhalter der Vorlage wie "<key>" oder https://<url> würden sonst erst beim ersten Seitenaufruf auffallen
placeholders=$(grep -nE '^[^#]*<[A-Za-z_-]+>' "$candidate" || true)
if [ -n "$placeholders" ]; then
    rm -f "$dir/config.yaml.new"
    echo "$placeholders" | sed 's/^/  Zeile /' >&2
    die "die Config enthält noch Platzhalter der Vorlage (siehe oben)"
fi
# als run_user, damit auch die Dateirechte geprüft sind
if ! cache_dir=$(runuser -u "$run_user" -- "php$PHP_VERSION" -r "$CHECK_CONFIG_PHP" "$release_dir" "$candidate"); then
    rm -f "$dir/config.yaml.new"
    echo >&2
    echo "Die Config passt nicht zu $version. Unterschiede zur Vorlage dieser Version:" >&2
    echo "  diff <(curl -fsSL $release_url/viewer-config.example.yaml) $dir/config.yaml" >&2
    die "Installation von $version abgebrochen, ${INSTALLED_VERSION:-nichts} bleibt aktiv"
fi
if [ -n "$config" ]; then
    mv "$dir/config.yaml.new" "$dir/config.yaml"
fi
# cache.dir: relativ = relativ zum Release-Verzeichnis, dort ein Link auf <dir>/cache (überlebt Upgrades);
# absolut = so verwenden, das Verzeichnis muss für den User beschreibbar sein
case "$cache_dir" in
    /*) install -d -m 750 -o "$run_user" -g "$run_user" "$cache_dir" ;;
    ""|.|..|*..*) die "cache.dir $cache_dir: bitte .cache (Standard) oder einen absoluten Pfad angeben" ;;
    *) mkdir -p "$(dirname "$release_dir/$cache_dir")"; ln -sfn "$dir/cache" "$release_dir/$cache_dir" ;;
esac

# ---------------------------------------------------------------- Aktivieren
ln -sfn "releases/$version" "$dir/current.tmp"
mv -T "$dir/current.tmp" "$dir/current"

cat > "$dir/install.env" <<EOF
# geschrieben von install-viewer.sh, wird bei jeder Installation überschrieben
INSTALLED_VERSION="$version"
RUN_USER="$run_user"
PORT="$port"
SERVER_NAME="$server_name"
EOF

cat > "$POOL_FILE" <<EOF
; geschrieben von install-viewer.sh ($dir), wird bei jeder Installation überschrieben
[$NAME]
user = $run_user
group = $run_user
listen = $SOCKET
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 10
pm.process_idle_timeout = 60s
env[VIEWER_CONFIG] = $dir/config.yaml
php_admin_value[expose_php] = Off
EOF

if [ -n "$server_name" ]; then
    listen_opts="" names="$server_name"
else
    # Standard-Server auf dem Port; die Begrüßungsseite von nginx belegt sonst default_server
    listen_opts=" default_server" names="_"
    if [ -L /etc/nginx/sites-enabled/default ]; then
        log "Deaktiviere die nginx-Begrüßungsseite (sites-enabled/default)"
        rm -f /etc/nginx/sites-enabled/default
    fi
fi
cat > "$SITE_FILE" <<EOF
# geschrieben von install-viewer.sh ($dir), wird bei jeder Installation überschrieben
server {
    listen $port$listen_opts;
    listen [::]:$port$listen_opts;
    server_name $names;

    root $dir/current/public;
    server_tokens off;

    # Dateien aus public/ (CSS, JS, Logos) direkt, alles andere an index.php (wie router.php lokal)
    location / {
        try_files \$uri /index.php\$is_args\$args;
    }
    location = /index.php {
        include fastcgi_params;
        # \$realpath_root löst den Link current auf, damit ein Upgrade sofort greift
        fastcgi_param SCRIPT_FILENAME \$realpath_root/index.php;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        fastcgi_pass unix:$SOCKET;
    }
    location ~ \.php\$ {
        return 404;
    }
}
EOF
ln -sfn "$SITE_FILE" "$SITE_LINK"

if ! nginx -t -q; then
    rm -f "$SITE_LINK"
    die "nginx-Konfiguration ungültig (siehe oben); Site $SITE_FILE wurde deaktiviert"
fi
systemctl enable --quiet "$FPM_SERVICE" nginx
systemctl restart "$FPM_SERVICE"   # neuer Pool, leert auch den OPcache
systemctl reload nginx

# ---------------------------------------------------------------- Aufräumen
# die neuesten KEEP_RELEASES Versionen behalten, die aktive immer
active=$(readlink -f "$dir/current")
n=0
while IFS= read -r old; do
    old=${old%/}
    [ "$(readlink -f "$old")" = "$active" ] && continue
    n=$((n + 1))
    if [ "$n" -ge "$KEEP_RELEASES" ]; then
        log "Entferne alte Version $(basename "$old")"
        rm -rf "$old"
    fi
done < <(ls -1dt "$dir"/releases/*/)

# ---------------------------------------------------------------- Test
host=${server_name%% *}
[ -n "$host" ] && [ "$host" != "_" ] || host=localhost
code=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $host" "http://127.0.0.1:$port/css/base.css" || true)
[ "$code" = 200 ] || log "WARNUNG: http://127.0.0.1:$port/css/base.css antwortet mit $code statt 200 (nginx)"
# / leitet auf den jüngsten Stichtag im Bucket um (302); 500 = Bucket nicht erreichbar oder leer
code=$(curl -s -o /dev/null -m 30 -w '%{http_code}' -H "Host: $host" "http://127.0.0.1:$port/" || true)
case "$code" in
    200|302) log "Viewer antwortet ($code), Bucket erreichbar" ;;
    *) log "WARNUNG: http://127.0.0.1:$port/ antwortet mit $code; Details: /var/log/nginx/error.log, /var/log/$FPM_SERVICE.log" ;;
esac

# ---------------------------------------------------------------- Zusammenfassung
cat <<EOF

cthorny-viewer $version ist installiert.
  Installationsort:  $dir
  Config:            $dir/config.yaml
  Adresse:           http://${host}:$port/

  Logs:              /var/log/nginx/error.log, /var/log/$FPM_SERVICE.log
  Cache leeren:      sudo find $dir/cache -mindepth 1 -delete
EOF
