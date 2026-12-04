#!/usr/bin/env bash
# Installiert oder aktualisiert den cthorny-Viewer (Scanner-Quartett): lädt das Release nach <dir>/app
# und richtet eine nginx-Site ein, die PHP über den PHP-FPM des Systems ausführt (nur HTTP).
#
# Vorher selbst installieren: nginx, php-fpm (PHP >= 8.2) mit php-curl, php-xml und php-mbstring.
# Die Config gehört nach <dir>/config.yaml (Vorlage: viewer-config.example.yaml aus demselben Release),
# lesbar für www-data.
#
#   sudo bash install-viewer.sh --dir /opt/cthorny-viewer [--version v0.2.0] [--port 80]
#
# Upgrade oder Rollback: dasselbe mit einer anderen --version.
set -euo pipefail

REPO=eliasheithecker/cthorny
DEFAULT_VERSION="__VERSION__"   # setzt die CI auf den Tag des Release
SITE=/etc/nginx/sites-available/cthorny-viewer

dir="" version=$DEFAULT_VERSION port=80
while [ $# -gt 0 ]; do
    case "$1" in
        --dir) dir=$2; shift 2 ;;
        --version) version=$2; shift 2 ;;
        --port) port=$2; shift 2 ;;
        -h|--help) sed -n '2,/^set -euo/p' "$0" | sed '$d' | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Unbekannte Option: $1" >&2; exit 1 ;;
    esac
done
[ -n "$dir" ] || { echo "--dir fehlt (siehe -h)" >&2; exit 1; }

# Socket des installierten PHP-FPM, z. B. /run/php/php8.4-fpm.sock (Debian 13)
fpm_socket=$(echo /run/php/php*-fpm.sock)
[ -S "$fpm_socket" ] || { echo "kein (oder mehr als ein) PHP-FPM-Socket unter /run/php/: php-fpm installieren" >&2; exit 1; }

echo "==> Lade $version nach $dir/app"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
curl -fsSL "https://github.com/$REPO/releases/download/$version/viewer.tar.gz" -o "$tmp/viewer.tar.gz"
rm -rf "$dir/app"
mkdir -p "$dir/app"
tar -xzf "$tmp/viewer.tar.gz" -C "$dir/app"
# Cache der Dateien aus dem Bucket (cache.dir: .cache); ein Upgrade leert ihn
install -d -o www-data -g www-data "$dir/app/.cache"

echo "==> nginx-Site $SITE (Port $port)"
cat > "$SITE" <<EOF
server {
    listen $port default_server;
    listen [::]:$port default_server;
    root $dir/app/public;
    server_tokens off;

    # Dateien aus public/ direkt, alles andere an index.php (wie router.php lokal)
    location / {
        try_files \$uri /index.php\$is_args\$args;
    }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
        fastcgi_param VIEWER_CONFIG $dir/config.yaml;
        fastcgi_pass unix:$fpm_socket;
    }
}
EOF
ln -sfn "$SITE" /etc/nginx/sites-enabled/cthorny-viewer
rm -f /etc/nginx/sites-enabled/default   # die Begrüßungsseite belegt sonst default_server
nginx -t
systemctl reload nginx

echo "==> Fertig: http://localhost:$port/ (Config: $dir/config.yaml, Logs: /var/log/nginx/error.log)"
