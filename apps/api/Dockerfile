# syntax=docker/dockerfile:1
#
# Sendscape backend (Laravel) - production image.
# Uses serversideup/php (php-fpm + nginx, production-tuned for Laravel).
# Serves HTTP on port 8080. Build context = repo root.

#
# PHP patch level is PINNED: 8.4.27 fixes CVE-2026-109618/109619 (PHP2Shell).
# A floating tag can be served from a stale build cache, so bump this by hand
# when a new PHP patch ships.
FROM serversideup/php:8.4.27-fpm-nginx

# Postgres driver + common extensions
USER root
RUN install-php-extensions pdo_pgsql pgsql bcmath intl

# Hardening ini (session upload progress off - CVE-2026-109619 vector, unused here).
# zzz- prefix loads after the base image's generated ini.
COPY deploy/zzz-sendscape.ini /usr/local/etc/php/conf.d/zzz-sendscape.ini
USER www-data

WORKDIR /var/www/html

# Composer dependencies first (better layer caching)
COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

# Application code
COPY --chown=www-data:www-data . .

# Optimized autoloader + package discovery
RUN composer dump-autoload --optimize --no-dev --no-interaction

# Runtime init (migrations + caches) - serversideup runs /etc/entrypoint.d/* on boot
COPY --chown=www-data:www-data deploy/10-init.sh /etc/entrypoint.d/10-init.sh
USER root
RUN chmod +x /etc/entrypoint.d/10-init.sh
USER www-data

# serversideup image already EXPOSEs 8080 and defines the entrypoint/CMD.

# queue-worker and scheduler reuse this image with `queue:work` / `schedule:work`
# as their command, so nginx never starts there. The base image's HEALTHCHECK
# curls nginx on 8080, so Docker marked them unhealthy and Swarm killed them about
# every 90 s (exit 131), cutting jobs off mid-run. Healthy while a queue or
# scheduler process runs, otherwise the normal web check. The [q]/[s] brackets
# stop pgrep matching this check's own shell.
HEALTHCHECK --interval=10s --timeout=3s --start-period=60s --retries=3 \
  CMD pgrep -f "[s]chedule:work" >/dev/null || pgrep -f "[q]ueue:work" >/dev/null \
      || curl --insecure --silent --location --show-error --fail "http://localhost:${NGINX_HTTP_PORT}${HEALTHCHECK_PATH}" || exit 1
