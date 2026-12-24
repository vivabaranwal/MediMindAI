#!/bin/sh
# Container start: render nginx for $PORT, migrate, cache config/routes, refresh the demo, start supervisord.
# Never exits on a configuration problem: the API comes up and /up explains what is missing, instead of
# Render restarting it in a loop.
set -u
cd /var/www/html

PORT="${PORT:-8000}"
sed "s/__PORT__/${PORT}/" /etc/medimind/nginx.conf.template > /tmp/nginx.conf

[ -n "${APP_KEY:-}" ] || echo "[entrypoint] WARNING: APP_KEY is not set. Generate one with: php artisan key:generate --show"
[ -n "${DB_URL:-}${DB_HOST:-}" ] || echo "[entrypoint] WARNING: DB_URL is not set."

# Migrations first, from the environment (DB_MIGRATE_URL, Neon's direct host, if given; else DB_URL).
# Retried because a Neon database may be waking up.
migrated=0
attempt=1
while [ "$attempt" -le 5 ]; do
    if DB_URL="${DB_MIGRATE_URL:-${DB_URL:-}}" php artisan migrate --force --no-interaction; then
        migrated=1
        break
    fi
    echo "[entrypoint] migrate failed (attempt ${attempt}/5); retrying in 6 s"
    attempt=$((attempt + 1))
    sleep 6
done

# The environment only exists at runtime, so configuration and routes are cached here, not at build time.
php artisan config:cache --no-interaction || echo "[entrypoint] config:cache failed"
php artisan route:cache --no-interaction || echo "[entrypoint] route:cache failed"
php artisan event:cache --no-interaction || true

if [ "$migrated" -eq 1 ]; then
    # DEMO_MODE only: seed, or reset when the last reset is older than 24 h (sleeping instances miss 03:00).
    php artisan demo:bootstrap --no-interaction || echo "[entrypoint] demo:bootstrap failed"
else
    echo "[entrypoint] database not reachable: skipping demo bootstrap; see GET /up"
fi

exec supervisord -c /etc/medimind/supervisord.conf
