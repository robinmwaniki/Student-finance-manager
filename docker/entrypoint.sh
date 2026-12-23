#!/usr/bin/env bash
set -Eeuo pipefail

PORT="${PORT:-10000}"
if ! [[ "$PORT" =~ ^[0-9]+$ ]] || (( PORT < 1024 || PORT > 65535 )); then
    echo "PORT must be an integer between 1024 and 65535 for the non-root web server." >&2
    exit 1
fi

# Render terminates TLS at its proxy. Use its public URL for generated links
# and static assets when an explicit canonical URL has not been configured.
# Render generateValue creates a 32-byte base64 key without Laravel's prefix.
# Prefix only the 44-character generated value; preserve standard Laravel keys.
if [[ -n "${APP_KEY:-}" && "${APP_KEY}" != base64:* && ${#APP_KEY} -eq 44 ]]; then
    export APP_KEY="base64:${APP_KEY}"
fi

if [[ -z "${APP_URL:-}" && -n "${RENDER_EXTERNAL_URL:-}" ]]; then
    export APP_URL="$RENDER_EXTERNAL_URL"
fi
if [[ -z "${ASSET_URL:-}" && -n "${RENDER_EXTERNAL_URL:-}" ]]; then
    export ASSET_URL="$RENDER_EXTERNAL_URL"
fi

# Render's PORT is injected at runtime. Render the site configuration into
# the writable temporary directory; the image's /etc/nginx tree stays read-only.
mkdir -p /tmp/nginx/client_temp /tmp/nginx/fastcgi_temp /tmp/nginx/proxy_temp /tmp/nginx/uwsgi_temp /tmp/nginx/scgi_temp
sed "s/__PORT__/$PORT/g" /etc/nginx/templates/default.conf.template > /tmp/nginx-site.conf
nginx -t -c /etc/nginx/nginx.conf

# Application runtime directories are created and owned by www-data at build
# time. The container intentionally has no root startup phase or chown step.

# Wait for the configured PostgreSQL database before starting the web server.
# The retry window is bounded so a bad staging DB configuration fails clearly.
if [[ "${DB_CONNECTION:-pgsql}" == "pgsql" ]]; then
    echo "Waiting for PostgreSQL connectivity..."
    connected=false
    for attempt in $(seq 1 30); do
        if php -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); Illuminate\\Support\\Facades\\DB::connection()->getPdo();' >/dev/null 2>&1; then
            connected=true
            break
        fi
        sleep 2
    done
    if [[ "$connected" != "true" ]]; then
        echo "PostgreSQL was not reachable after 60 seconds; refusing to start." >&2
        exit 1
    fi
fi

# Migrations are deliberately opt-in. Render staging sets RUN_MIGRATIONS=true
# against its dedicated disposable database; production should use a reviewed
# pre-deploy migration step instead of enabling migrations on every boot.
if [[ "${RUN_MIGRATIONS:-false}" == "true" ]]; then
    php artisan migrate --force --no-interaction
fi

php artisan config:cache

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
