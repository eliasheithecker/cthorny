#!/usr/bin/env bash
# Installiert oder aktualisiert den cthorny-Analyser: lädt das Release nach <dir>/app, legt das venv an
# und richtet einen systemd-Timer ein, der jeden Tag den Vortag (UTC) auswertet.
#
# Vorher selbst installieren: Python 3.11 bis 3.13 mit venv, Java 21, tshark/mergecap, AWS CLI v2, zdns (im PATH).
# Die Config gehört nach <dir>/config.yaml (Vorlage: analyser-config.example.yaml aus demselben Release).
#
#   sudo bash install-analyser.sh --dir /opt/cthorny-analyser [--version v0.2.0] [--time 03:00] [--user cthorny]
#
# Upgrade oder Rollback: dasselbe mit einer anderen --version.
set -euo pipefail

REPO=eliasheithecker/cthorny
DEFAULT_VERSION="__VERSION__"   # setzt die CI auf den Tag des Release
SERVICE=cthorny-analyser

dir="" version=$DEFAULT_VERSION time=03:00 run_user=cthorny
while [ $# -gt 0 ]; do
    case "$1" in
        --dir) dir=$2; shift 2 ;;
        --version) version=$2; shift 2 ;;
        --time) time=$2; shift 2 ;;
        --user) run_user=$2; shift 2 ;;
        -h|--help) sed -n '2,/^set -euo/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Unbekannte Option: $1" >&2; exit 1 ;;
    esac
done
[ -n "$dir" ] || { echo "--dir fehlt (siehe -h)" >&2; exit 1; }

echo "==> Lade $version nach $dir/app"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
curl -fsSL "https://github.com/$REPO/releases/download/$version/analyser.tar.gz" -o "$tmp/analyser.tar.gz"
rm -rf "$dir/app"
mkdir -p "$dir/app"
tar -xzf "$tmp/analyser.tar.gz" -C "$dir/app"

echo "==> Python-Umgebung $dir/venv"
[ -d "$dir/venv" ] || python3 -m venv "$dir/venv"
# editable, weil der Analyser Standardpfade relativ zum Quellbaum auflöst
"$dir/venv/bin/pip" install --quiet -e "$dir/app"

id "$run_user" >/dev/null 2>&1 || useradd --system --user-group --home-dir "$dir/work" --shell /usr/sbin/nologin "$run_user"
install -d -o "$run_user" -g "$run_user" "$dir/work"

echo "==> systemd-Timer $SERVICE.timer (täglich $time UTC)"
cat > "/etc/systemd/system/$SERVICE.service" <<EOF
[Unit]
Description=cthorny analyser (daily + aggregate for the previous UTC day)
Wants=network-online.target
After=network-online.target

[Service]
Type=oneshot
User=$run_user
WorkingDirectory=$dir/work
ExecStart=$dir/venv/bin/python $dir/app/src/main.py --config $dir/config.yaml --working-tmp-dir $dir/work
EOF
cat > "/etc/systemd/system/$SERVICE.timer" <<EOF
[Unit]
Description=Nightly cthorny analyser run

[Timer]
OnCalendar=*-*-* $time:00 UTC
Persistent=true

[Install]
WantedBy=timers.target
EOF
systemctl daemon-reload
systemctl enable --now "$SERVICE.timer"

echo "==> Fertig. Config: $dir/config.yaml (lesbar für $run_user), Logs: journalctl -u $SERVICE"
