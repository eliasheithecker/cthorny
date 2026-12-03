#!/usr/bin/env bash
# Installiert, aktualisiert oder entfernt den cthorny-Analyser auf Ubuntu 24.04 (ohne Docker).
# Der Analyser läuft als systemd-Timer einmal täglich und wertet den Vortag (UTC) aus.
#
# Erstinstallation (Config-Vorlage analyser-config.example.yaml aus demselben Release):
#   sudo bash install-analyser.sh --config config.yaml --dir /opt/cthorny-analyser [--time 03:00]
# Upgrade (install-analyser.sh des neuen Release; Config, Uhrzeit und User bleiben):
#   sudo bash install-analyser.sh --dir /opt/cthorny-analyser
# Deinstallation:
#   sudo bash install-analyser.sh --dir /opt/cthorny-analyser --uninstall [--purge]
#
# Optionen:
#   --dir <pfad>            Installationsort (Pflicht)
#   --config <datei>        Config übernehmen (Pflicht bei der Erstinstallation, sonst bleibt die bestehende)
#   --time HH:MM            tägliche Startzeit in UTC (Standard 03:00 bzw. die bisherige)
#   --on-calendar <ausdr>   statt --time ein beliebiger systemd-OnCalendar-Ausdruck
#   --user <name>           System-User, unter dem der Analyser läuft (Standard cthorny)
#   --version <tag>         zu installierende Version, z. B. v0.2.0 (Standard: die Version dieses Skripts)
#   --wait                  läuft gerade eine Analyse: warten statt abbrechen
#   --uninstall             Timer und Service entfernen; <dir> bleibt erhalten
#   --purge                 mit --uninstall: zusätzlich <dir> und den User löschen
#   --yes                   Rückfrage bei --purge überspringen
#   -h, --help              diese Hilfe
#
# Aufbau von <dir>:
#   config.yaml             Konfiguration (nur für den User lesbar)
#   install.env             Version, User und Zeitplan der Installation
#   releases/<tag>/         entpackte Versionen (die letzten 3), mit bin/zdns
#   current -> releases/<tag>
#   venv/                   Python-Umgebung
#   run.sh                  Start des Analysers (auch für manuelle Läufe), run.sh --check-config prüft die Config
#   work/                   Arbeitsverzeichnis (--working-tmp-dir)
#   home/                   Home des Users (Caches)
set -euo pipefail

REPO=eliasheithecker/cthorny
DEFAULT_VERSION="__VERSION__"   # setzt release.yml auf den Tag des Release
SERVICE=cthorny-analyser
UNIT_DIR=/etc/systemd/system
KEEP_RELEASES=3
DEFAULT_TIME=03:00

# Prüft eine Config mit dem Code der installierten Version (alle drei S3-Speicher sind Pflicht, da der
# Timer daily und aggregate ausführt). Wird auch in run.sh --check-config verwendet.
CHECK_CONFIG_PY='
import sys
from pathlib import Path
from utils import ConfigError, load_config
try:
    load_config(Path(sys.argv[1]), need=["raw", "daily", "aggregated"])
except ConfigError as e:
    sys.exit(f"Konfiguration {sys.argv[1]} ungültig: {e}")
print(f"Konfiguration {sys.argv[1]} ist gültig")
'

usage() { sed -n '2,/^set -euo/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-0}"; }
log() { echo "==> $*"; }
die() { echo "FEHLER: $*" >&2; exit 1; }

dir="" config="" time="" on_calendar="" run_user="" version="" wait=0 uninstall=0 purge=0 yes=0
while [ $# -gt 0 ]; do
    case "$1" in
        --dir) dir="${2:?--dir braucht einen Pfad}"; shift 2 ;;
        --config) config="${2:?--config braucht eine Datei}"; shift 2 ;;
        --time) time="${2:?--time braucht HH:MM}"; shift 2 ;;
        --on-calendar) on_calendar="${2:?--on-calendar braucht einen Ausdruck}"; shift 2 ;;
        --user) run_user="${2:?--user braucht einen Namen}"; shift 2 ;;
        --version) version="${2:?--version braucht einen Tag}"; shift 2 ;;
        --wait) wait=1; shift ;;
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
case "$dir" in /|/usr|/usr/*|/etc|/etc/*|/var|/bin|/sbin|/lib|/home|/root) die "--dir $dir ist kein geeigneter Installationsort" ;; esac
[ "$purge" -eq 0 ] || [ "$uninstall" -eq 1 ] || die "--purge nur zusammen mit --uninstall"

# Werte einer bestehenden Installation (INSTALLED_VERSION, RUN_USER, ON_CALENDAR)
INSTALLED_VERSION="" RUN_USER="" ON_CALENDAR=""
if [ -f "$dir/install.env" ]; then
    # shellcheck disable=SC1091
    . "$dir/install.env"
fi

# Läuft gerade eine Analyse (Timer oder manuell per run.sh)?
analysis_running() {
    systemctl is-active --quiet "$SERVICE.service" && return 0
    [ -f "$dir/work/.lock" ] && ! flock -n "$dir/work/.lock" true && return 0
    return 1
}

wait_if_running() {
    analysis_running || return 0
    [ "$wait" -eq 1 ] || die "es läuft gerade eine Analyse; später erneut ausführen oder --wait angeben"
    log "Warte, bis die laufende Analyse fertig ist …"
    while analysis_running; do sleep 30; done
}

# ---------------------------------------------------------------- Deinstallation
if [ "$uninstall" -eq 1 ]; then
    wait_if_running
    log "Entferne Timer und Service"
    systemctl disable --now "$SERVICE.timer" 2>/dev/null || true
    rm -f "$UNIT_DIR/$SERVICE.timer" "$UNIT_DIR/$SERVICE.service"
    systemctl daemon-reload
    if [ "$purge" -eq 0 ]; then
        log "Fertig. $dir (Config, Arbeitsverzeichnis) ist erhalten; komplett löschen mit --uninstall --purge"
        exit 0
    fi
    # Schutz: nur ein Verzeichnis löschen, das dieses Skript angelegt hat
    [ -f "$dir/install.env" ] || die "$dir/install.env fehlt; $dir stammt nicht von install-analyser.sh, lösche nicht"
    if [ "$yes" -eq 0 ]; then
        read -r -p "$dir und User ${RUN_USER:-?} endgültig löschen? [y/N] " answer < /dev/tty
        [[ "$answer" =~ ^[yYjJ]$ ]] || die "abgebrochen"
    fi
    rm -rf "$dir"
    if [ -n "$RUN_USER" ] && id "$RUN_USER" >/dev/null 2>&1; then
        userdel "$RUN_USER"
    fi
    log "Fertig. Pakete aus apt (Java, tshark, python3.12-venv) und die AWS CLI sind weiter installiert."
    exit 0
fi

# ---------------------------------------------------------------- Parameter
version=${version:-$DEFAULT_VERSION}
case "$version" in
    v[0-9]*) ;;
    *) die "keine Version: dieses Skript stammt nicht aus einem Release, bitte --version <tag> angeben" ;;
esac

if [ -n "$on_calendar" ]; then
    :
elif [ -n "$time" ]; then
    [[ "$time" =~ ^([01][0-9]|2[0-3]):[0-5][0-9]$ ]] || die "--time erwartet HH:MM (UTC), z. B. 03:00"
    on_calendar="*-*-* $time:00 UTC"
else
    on_calendar=${ON_CALENDAR:-"*-*-* $DEFAULT_TIME:00 UTC"}
fi

if [ -n "$RUN_USER" ] && [ -n "$run_user" ] && [ "$run_user" != "$RUN_USER" ]; then
    die "installiert für User $RUN_USER; einen anderen User nur nach --uninstall --purge"
fi
run_user=${run_user:-${RUN_USER:-cthorny}}

if [ -n "$config" ]; then
    [ -f "$config" ] || die "Config $config nicht gefunden"
elif [ ! -f "$dir/config.yaml" ]; then
    die "Erstinstallation: --config <datei> angeben (Vorlage: analyser-config.example.yaml aus dem Release $version)"
fi

# in einer Subshell, weil /etc/os-release u. a. VERSION setzt
# shellcheck disable=SC1091
os_id=$(. /etc/os-release && echo "${ID:-}")
# shellcheck disable=SC1091
os_version=$(. /etc/os-release && echo "${VERSION_ID:-}")
[ "$os_id" = ubuntu ] && [ "$os_version" = 24.04 ] || die "nur Ubuntu 24.04 wird unterstützt (gefunden: $os_id $os_version)"
arch=$(dpkg --print-architecture)
case "$arch" in amd64|arm64) ;; *) die "Architektur $arch wird nicht unterstützt (amd64, arm64)" ;; esac

systemd-analyze calendar "$on_calendar" >/dev/null 2>&1 || die "ungültiger Zeitplan: $on_calendar"

release_url="https://github.com/$REPO/releases/download/$version"
if [ -n "$INSTALLED_VERSION" ]; then
    log "Upgrade $INSTALLED_VERSION -> $version in $dir (User $run_user, Zeitplan: $on_calendar)"
else
    log "Installiere $version nach $dir (User $run_user, Zeitplan: $on_calendar)"
fi
wait_if_running

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
fetch() { curl -fsSL --retry 3 "$1" -o "$2" || die "Download fehlgeschlagen: $1"; }

# ---------------------------------------------------------------- Pakete
log "Installiere Pakete (apt)"
export DEBIAN_FRONTEND=noninteractive
echo "wireshark-common wireshark-common/install-setuid boolean false" | debconf-set-selections
apt-get update -qq
apt-get install -y -qq --no-install-recommends \
    python3.12 python3.12-venv openjdk-21-jre-headless tshark gzip curl unzip ca-certificates util-linux >/dev/null
java_home="/usr/lib/jvm/java-21-openjdk-$arch"
[ -x "$java_home/bin/java" ] || die "Java 21 nicht gefunden unter $java_home"

# AWS CLI v2 für alle S3-Transfers (nicht in apt)
if ! command -v aws >/dev/null; then
    log "Installiere AWS CLI v2"
    fetch "https://awscli.amazonaws.com/awscli-exe-linux-$(uname -m).zip" "$tmp/awscliv2.zip"
    unzip -qo "$tmp/awscliv2.zip" -d "$tmp"
    "$tmp/aws/install" --update >/dev/null
fi

# ---------------------------------------------------------------- User und Verzeichnisse
if ! id "$run_user" >/dev/null 2>&1; then
    log "Lege System-User $run_user an"
    useradd --system --user-group --home-dir "$dir/home" --no-create-home --shell /usr/sbin/nologin "$run_user"
fi
install -d -m 755 -o root -g root "$dir" "$dir/releases"
install -d -m 750 -o "$run_user" -g "$run_user" "$dir/work" "$dir/home"

# ---------------------------------------------------------------- Release
release_dir="$dir/releases/$version"
if [ -f "$release_dir/pyproject.toml" ] && [ -x "$release_dir/bin/zdns" ]; then
    log "Version $version liegt bereits unter $release_dir"
else
    log "Lade $version"
    fetch "$release_url/SHA256SUMS" "$tmp/SHA256SUMS"
    fetch "$release_url/analyser.tar.gz" "$tmp/analyser.tar.gz"
    fetch "$release_url/zdns-linux-$arch" "$tmp/zdns-linux-$arch"
    (cd "$tmp" && sha256sum --check --ignore-missing --quiet SHA256SUMS) || die "Prüfsumme falsch"
    rm -rf "$release_dir.tmp"
    mkdir -p "$release_dir.tmp/bin"
    tar -xzf "$tmp/analyser.tar.gz" -C "$release_dir.tmp"
    install -m 755 "$tmp/zdns-linux-$arch" "$release_dir.tmp/bin/zdns"
    rm -rf "$release_dir"
    mv "$release_dir.tmp" "$release_dir"
fi
touch "$release_dir"   # Reihenfolge beim Aufräumen alter Versionen

# ---------------------------------------------------------------- Python-Umgebung
# editable, weil der Analyser Config- und editorial-Standardpfade relativ zum Quellbaum auflöst
pip_install() {
    "$dir/venv/bin/pip" install --quiet --disable-pip-version-check -e "$1"
}
if [ ! -x "$dir/venv/bin/python" ]; then
    log "Lege Python-Umgebung an"
    python3.12 -m venv "$dir/venv"
fi
log "Installiere Python-Abhängigkeiten"
pip_install "$release_dir"

# ---------------------------------------------------------------- Config prüfen
check_config() {  # <datei>; als run_user, damit auch die Dateirechte geprüft sind
    (cd "$dir/work" && runuser -u "$run_user" -- env PYTHONPATH="$release_dir/src" \
        "$dir/venv/bin/python" -c "$CHECK_CONFIG_PY" "$1")
}
previous=""
[ -L "$dir/current" ] && previous=$(readlink -f "$dir/current")

if [ -n "$config" ]; then
    install -m 600 -o "$run_user" -g "$run_user" "$config" "$dir/config.yaml.new"
    candidate="$dir/config.yaml.new"
else
    candidate="$dir/config.yaml"
fi
# Die Prüfung des Analysers ist strukturell: Platzhalter der Vorlage wie "<key>" oder https://<url> gelten dort als gültig
placeholders=$(grep -nE '^[^#]*<[A-Za-z_-]+>' "$candidate" || true)
if [ -n "$placeholders" ]; then
    rm -f "$dir/config.yaml.new"
    echo "$placeholders" | sed 's/^/  Zeile /' >&2
    die "die Config enthält noch Platzhalter der Vorlage (siehe oben)"
fi
if ! check_config "$candidate"; then
    rm -f "$dir/config.yaml.new"
    if [ -n "$previous" ] && [ "$previous" != "$(readlink -f "$release_dir")" ]; then
        log "Setze die Python-Umgebung auf die bisherige Version ${INSTALLED_VERSION:-$previous} zurück"
        pip_install "$previous"
    fi
    echo >&2
    echo "Die Config passt nicht zu $version. Unterschiede zur Vorlage dieser Version:" >&2
    echo "  diff <(curl -fsSL $release_url/analyser-config.example.yaml) $dir/config.yaml" >&2
    echo "Config anpassen (oder mit --config eine neue übergeben) und das Skript erneut ausführen." >&2
    die "Installation von $version abgebrochen, ${INSTALLED_VERSION:-nichts} bleibt aktiv"
fi
if [ -n "$config" ]; then
    mv "$dir/config.yaml.new" "$dir/config.yaml"
fi

# ---------------------------------------------------------------- Aktivieren
ln -sfn "releases/$version" "$dir/current.tmp"
mv -T "$dir/current.tmp" "$dir/current"

cat > "$dir/install.env" <<EOF
# geschrieben von install-analyser.sh, wird bei jeder Installation überschrieben
INSTALLED_VERSION="$version"
RUN_USER="$run_user"
ON_CALENDAR="$on_calendar"
EOF

cat > "$dir/run.sh" <<EOF
#!/usr/bin/env bash
# Startet den Analyser; geschrieben von install-analyser.sh, wird bei jeder Installation überschrieben.
# Manuell (als User $run_user):  sudo -u $run_user $dir/run.sh [--date YYYY-MM-DD] [--only daily|aggregate] [--debug]
#                                sudo -u $run_user $dir/run.sh --check-config
set -euo pipefail
DIR="$dir"
export PATH="\$DIR/current/bin:\$PATH"   # zdns
export PYTHONPATH="\$DIR/current/src"   # immer der Code der aktiven Version
export JAVA_HOME="$java_home"
cd "\$DIR/work"
if [ "\${1:-}" = "--check-config" ]; then
    exec "\$DIR/venv/bin/python" -c '$CHECK_CONFIG_PY' "\$DIR/config.yaml"
fi
# nie zwei Läufe gleichzeitig (Timer und manueller Lauf teilen sich work/)
exec 9>"\$DIR/work/.lock"
flock -n 9 || { echo "Es läuft bereits eine Analyse" >&2; exit 1; }
exec "\$DIR/venv/bin/python" "\$DIR/current/src/main.py" \\
    --config "\$DIR/config.yaml" --working-tmp-dir "\$DIR/work" "\$@"
EOF
chmod 755 "$dir/run.sh"

cat > "$UNIT_DIR/$SERVICE.service" <<EOF
# geschrieben von install-analyser.sh ($dir)
[Unit]
Description=cthorny analyser (daily + aggregate for the previous UTC day)
Wants=network-online.target
After=network-online.target

[Service]
Type=oneshot
User=$run_user
Group=$run_user
Environment=HOME=$dir/home
WorkingDirectory=$dir/work
ExecStart=$dir/run.sh
TimeoutStartSec=infinity
Nice=10
EOF

cat > "$UNIT_DIR/$SERVICE.timer" <<EOF
# geschrieben von install-analyser.sh ($dir)
[Unit]
Description=Nightly cthorny analyser run

[Timer]
OnCalendar=$on_calendar
Persistent=true
Unit=$SERVICE.service

[Install]
WantedBy=timers.target
EOF

systemctl daemon-reload
systemctl enable --quiet "$SERVICE.timer"
systemctl restart "$SERVICE.timer"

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

# ---------------------------------------------------------------- Zusammenfassung
cat <<EOF

cthorny-analyser $version ist installiert.
  Installationsort:  $dir
  Config:            $dir/config.yaml
  Zeitplan:          $on_calendar
  Nächster Lauf:     $(systemctl show "$SERVICE.timer" --property=NextElapseUSecRealtime --value)

  Logs:              journalctl -u $SERVICE -f
  Jetzt ausführen:   sudo systemctl start --no-block $SERVICE.service
  Bestimmter Tag:    sudo -u $run_user $dir/run.sh --date YYYY-MM-DD
  Config prüfen:     sudo -u $run_user $dir/run.sh --check-config
EOF
