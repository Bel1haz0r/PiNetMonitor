#!/usr/bin/env bash
# Installs PiNetMonitor on a Raspberry Pi (Raspberry Pi OS / Debian 13 "trixie" or newer).
# Run from the project directory on the Pi:   sudo bash deploy/install.sh
#
# Build the frontend BEFORE copying the project to the Pi (npm run build on your
# computer) so Node.js is not needed on the Pi; the script builds it only if
# public/build is missing and npm is available.
set -euo pipefail

APP_DIR=/opt/pinetmonitor
APP_USER=pinet
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

if [[ $EUID -ne 0 ]]; then
    echo "Run as root: sudo bash deploy/install.sh" >&2
    exit 1
fi

echo "==> Installing packages"
apt-get update
apt-get install -y --no-install-recommends \
    php-cli php-fpm php-sqlite3 php-curl php-xml php-mbstring php-zip php-gd \
    nginx openssl \
    curl composer unzip rsync iputils-ping iproute2 iw sqlite3 ca-certificates

# Optional second speed-measurement method: WITH_SPEEDTEST=1 sudo -E bash deploy/install.sh
# installs Debian's open-source speedtest-cli. Ookla's own CLI comes from Ookla's
# repository and has its own licence; install it yourself if you prefer it (see README).
if [[ "${WITH_SPEEDTEST:-0}" == "1" ]]; then
    apt-get install -y --no-install-recommends speedtest-cli
fi

PHP_OK=$(php -r 'echo version_compare(PHP_VERSION, "8.3.0", ">=") ? "yes" : "no";')
if [[ "$PHP_OK" != "yes" ]]; then
    echo "PHP 8.3 or newer is required (found $(php -r 'echo PHP_VERSION;'))." >&2
    echo "Use Raspberry Pi OS based on Debian 13 (trixie), or install PHP from packages.sury.org." >&2
    exit 1
fi
for ext in sockets pcntl posix pdo_sqlite curl zip mbstring dom; do
    php -m | grep -qi "^${ext}$" || { echo "Missing PHP extension: ${ext}" >&2; exit 1; }
done

echo "==> Creating user and copying the application to ${APP_DIR}"
id -u "$APP_USER" >/dev/null 2>&1 || useradd --system --home-dir "$APP_DIR" --shell /usr/sbin/nologin "$APP_USER"
mkdir -p "$APP_DIR"
rsync -a --delete \
    --exclude .git --exclude node_modules --exclude vendor --exclude .env \
    --exclude 'storage/app/monitor' --exclude 'storage/logs/*' --exclude 'database/*.sqlite*' \
    "$SRC_DIR"/ "$APP_DIR"/

cd "$APP_DIR"
if [[ ! -f public/build/manifest.json ]]; then
    if command -v npm >/dev/null 2>&1; then
        echo "==> Building the frontend (this is slow on a Pi)"
        npm ci && npm run build
    else
        echo "public/build is missing. Run 'npm run build' on your computer and copy the project again." >&2
        exit 1
    fi
fi

echo "==> Configuring"
if [[ ! -f .env ]]; then
    cp .env.example .env
    sed -i 's/^APP_ENV=.*/APP_ENV=production/; s/^APP_DEBUG=.*/APP_DEBUG=false/; s/^LOG_LEVEL=.*/LOG_LEVEL=warning/' .env
    sed -i 's|^# MONITOR_RUNTIME_DIR=.*|MONITOR_RUNTIME_DIR=/run/pinetmonitor|' .env
    sed -i "s|^APP_URL=.*|APP_URL=http://$(hostname).local:8080|" .env
fi
touch database/database.sqlite
mkdir -p storage/app/monitor storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
chown -R "$APP_USER:$APP_USER" "$APP_DIR"

run() { sudo -u "$APP_USER" -H env COMPOSER_HOME=/tmp/pinet-composer "$@"; }
run composer install --no-dev --optimize-autoloader --no-interaction
grep -q '^APP_KEY=base64:' .env || run php artisan key:generate --force
run php artisan migrate --force
run php artisan config:cache
run php artisan route:cache
run php artisan view:cache

echo "==> Installing systemd units"
install -m 0644 deploy/pinetmonitor.service /etc/systemd/system/pinetmonitor.service
# Earlier versions served the dashboard with PHP's development server.
if [[ -f /etc/systemd/system/pinetmonitor-web.service ]]; then
    systemctl disable --now pinetmonitor-web.service || true
    rm -f /etc/systemd/system/pinetmonitor-web.service
fi
systemctl daemon-reload
systemctl enable pinetmonitor.service
systemctl restart pinetmonitor.service

IP=$(hostname -I | awk '{print $1}')

echo "==> HTTPS certificate"
CERT_DIR=/etc/pinetmonitor
mkdir -p "$CERT_DIR"
if [[ ! -f "$CERT_DIR/cert.pem" || ! -f "$CERT_DIR/key.pem" ]]; then
    # Self-signed, ten years. Clients pin its fingerprint, so the names in it only
    # matter to browsers; the external address is not known here anyway.
    SAN="DNS:pinetmonitor,DNS:$(hostname),DNS:$(hostname).local"
    [[ -n "$IP" ]] && SAN="${SAN},IP:${IP}"
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3650 \
        -subj "/CN=pinetmonitor" -addext "subjectAltName=${SAN}" \
        -keyout "$CERT_DIR/key.pem" -out "$CERT_DIR/cert.pem" 2>/dev/null
fi
chmod 600 "$CERT_DIR/key.pem"
chmod 644 "$CERT_DIR/cert.pem"

echo "==> Configuring PHP-FPM and nginx"
PHP_V=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
install -m 0644 deploy/php-fpm-pinetmonitor.conf "/etc/php/${PHP_V}/fpm/pool.d/pinetmonitor.conf"
install -m 0644 deploy/nginx-pinetmonitor.conf /etc/nginx/sites-available/pinetmonitor
ln -sf /etc/nginx/sites-available/pinetmonitor /etc/nginx/sites-enabled/pinetmonitor
nginx -t
systemctl enable "php${PHP_V}-fpm.service" nginx.service
systemctl restart "php${PHP_V}-fpm.service"
systemctl restart nginx.service

sleep 3
systemctl --no-pager --lines=0 status pinetmonitor.service "php${PHP_V}-fpm.service" nginx.service || true
if command -v curl >/dev/null 2>&1; then
    curl -fsS -o /dev/null "http://127.0.0.1:8080/api/v1/health" && echo "Dashboard answers on port 8080." \
        || echo "WARNING: the dashboard did not answer on port 8080 - check: journalctl -u nginx -u php${PHP_V}-fpm" >&2
fi
FP=$(openssl x509 -in "$CERT_DIR/cert.pem" -noout -fingerprint -sha256 | cut -d= -f2)
echo
echo "PiNetMonitor is running."
echo "At home:   http://${IP}:8080  (or http://$(hostname).local:8080)"
echo "Remote:    https://<external address>:8443 - forward ONLY port 8443 on the router,"
echo "           then create an access token in Settings > Remote access."
echo "Certificate SHA-256: ${FP}"
echo "Logs:    journalctl -u pinetmonitor -f"
echo "Verify:  cd ${APP_DIR} && sudo -u ${APP_USER} php artisan evidence:verify"
