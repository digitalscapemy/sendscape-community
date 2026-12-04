#!/usr/bin/env bash
#
# Runs on every API container boot (serversideup runs /etc/entrypoint.d/*).
# Only the `api` service runs it; workers and the scheduler share the image
# (SENDSCAPE_ROLE=worker in docker-compose.yml) and must not migrate
# concurrently, so they skip it.
set -e

cd /var/www/html

if [ "${SENDSCAPE_ROLE:-api}" != "api" ]; then
    exit 0
fi

echo "[sendscape] running migrations..."
php artisan migrate --force

# OAuth keys for the MCP server (AI assistants). Kept in the storage volume so
# connected assistants survive a rebuild; PASSPORT_*_KEY env wins if set.
if [ -z "${PASSPORT_PRIVATE_KEY:-}" ] && [ ! -f storage/oauth-private.key ]; then
    echo "[sendscape] generating OAuth keys..."
    php artisan passport:keys --no-interaction
fi

echo "[sendscape] caching config + views..."
php artisan config:cache
php artisan view:cache

php artisan storage:link 2>/dev/null || true

# Optional unattended first-run: create the operator account from env.
if [ -n "${SENDSCAPE_ADMIN_EMAIL:-}" ] && [ -n "${SENDSCAPE_ADMIN_PASSWORD:-}" ]; then
    php artisan sendscape:install --no-interaction --email="$SENDSCAPE_ADMIN_EMAIL" --name="${SENDSCAPE_ADMIN_NAME:-Admin}" || true
fi

echo "[sendscape] init done."
