# Single-stage production image: PHP 8.5 FPM + NGINX + Supervisor.
# SQLite-only: no legacy SQL server driver or client is installed.
# Alpine packages come from ONE repo version: no ABI mismatches.
FROM php:8.5.12-fpm-alpine3.24

# ── Runtime packages + build deps (layer 1/2: cached for re-runs) ──
RUN apk add --no-cache \
    sqlite-libs \
    icu-libs \
    libpng \
    libjpeg-turbo \
    libwebp \
    freetype \
    libzip \
    oniguruma \
    libxml2 \
    libsodium \
    curl \
    ca-certificates \
    tzdata \
    nginx \
    supervisor \
    su-exec

# ── Patch CVE curl/libcurl ───────────────────────────────────────────
# Alpine 3.24 menyediakan curl/libcurl 8.23.0-r0 (perbaikan CVE-2026-92392).
# Hanya dua paket ini yang dinaikkan; PHP dan ekstensi tetap dari base image.
RUN apk upgrade --no-cache curl libcurl

# ── Timezone ─────────────────────────────────────────────────────────
ENV TZ=Asia/Jakarta
RUN ln -snf /usr/share/zoneinfo/$TZ /etc/localtime && echo $TZ > /etc/timezone

# ── PHP extensions ───────────────────────────────────────────────────
# Build deps are installed and removed in the SAME layer so the compiler
# toolchain never becomes part of the final image. Runtime libs above stay
# because they are explicitly installed in the earlier layer.
#
# pdo_sqlite and sqlite3 are compiled into the official PHP base image.
# They are asserted below instead of rebuilt, which would load a duplicate
# shared module. imagick is intentionally absent: image processing uses GD
# through intervention/image-laravel.
RUN apk add --no-cache \
        $PHPIZE_DEPS \
        oniguruma-dev \
        libxml2-dev \
        icu-dev \
        libzip-dev \
        freetype-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libwebp-dev \
        linux-headers && \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp && \
    docker-php-ext-install -j$(nproc) \
        gd \
        bcmath \
        zip \
        intl \
        exif \
        pcntl && \
    apk del $PHPIZE_DEPS \
        oniguruma-dev \
        libxml2-dev \
        icu-dev \
        libzip-dev \
        freetype-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libwebp-dev \
        linux-headers && \
    rm -rf /tmp/* /var/cache/apk/*

# Fail the build if the base image ever loses SQLite or gains a SQL driver
# this single-instance VPS topology must not use.
RUN set -eux; \
    for ext in pdo_sqlite sqlite3 gd bcmath zip intl exif pcntl; do \
        php -m | grep -qix "$ext"; \
    done; \
    if php -m | grep -Eiq '^(pdo_pg|pdo_my)sql$|^(pg|my)sql$'; then \
        echo "Unsupported SQL driver loaded; this image is SQLite-only" >&2; \
        exit 1; \
    fi

# ── PHP ini: production errors, OPcache, uploads ─────────────────────
RUN { \
        echo "expose_php=Off"; \
        echo "display_errors=Off"; \
        echo "log_errors=On"; \
        echo "error_log=/proc/self/fd/2"; \
        echo "opcache.enable=1"; \
        echo "opcache.enable_cli=1"; \
        echo "opcache.memory_consumption=128"; \
        echo "opcache.interned_strings_buffer=8"; \
        echo "opcache.max_accelerated_files=10000"; \
        echo "opcache.revalidate_freq=2"; \
        echo "opcache.fast_shutdown=1"; \
        echo "memory_limit=256M"; \
        echo "upload_max_filesize=10M"; \
        echo "post_max_size=12M"; \
    } > /usr/local/etc/php/conf.d/99-pos.ini

# ── PHP-FPM: listen on Unix socket as www-data ───────────────────────
# The socket directory is created by startup.sh and is writable by the
# unprivileged runtime user (Supervisor, PHP-FPM, and NGINX all run as
# www-data). docker.conf also carries a default `listen = 9000`; override
# both so pool ordering cannot reintroduce a TCP listener.
RUN sed -i 's|^;listen = 127.0.0.1:9000|listen = /run/php-fpm/php-fpm.sock|' \
        /usr/local/etc/php-fpm.d/www.conf && \
    sed -i 's|^listen = 9000|listen = /run/php-fpm/php-fpm.sock|' \
        /usr/local/etc/php-fpm.d/docker.conf && \
    sed -i 's|^;listen.owner = .*|listen.owner = www-data|' \
        /usr/local/etc/php-fpm.d/www.conf && \
    sed -i 's|^;listen.group = .*|listen.group = www-data|' \
        /usr/local/etc/php-fpm.d/www.conf && \
    sed -i 's|^;listen.mode = 0660|listen.mode = 0660|' \
        /usr/local/etc/php-fpm.d/www.conf

# ── Composer ─────────────────────────────────────────────────────────
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# ── Application ──────────────────────────────────────────────────────
WORKDIR /var/www/html
COPY . .

RUN composer install \
        --no-dev \
        --no-interaction \
        --optimize-autoloader \
        --no-scripts && \
    mkdir -p \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs && \
    chown -R www-data:www-data storage bootstrap/cache && \
    chmod -R 775 storage bootstrap/cache

# ── NGINX config (unprivileged runtime) ──────────────────────────────
# /var/lib/nginx/tmp is the writable temp root for the www-data worker.
RUN rm -f /etc/nginx/http.d/default.conf && \
    mkdir -p \
        /var/lib/nginx/tmp/client_body \
        /var/lib/nginx/tmp/proxy \
        /var/lib/nginx/tmp/fastcgi \
        /var/lib/nginx/tmp/uwsgi \
        /var/lib/nginx/tmp/scgi \
        /run/php-fpm && \
    chown -R www-data:www-data /var/lib/nginx /run/php-fpm
COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/default.conf /etc/nginx/http.d/default.conf

# Allow the www-data NGINX master to bind container port 80 without root.
# The capability is stored on the binary, so libcap-setcap itself is not
# shipped in the final image.
RUN apk add --no-cache --virtual .cap-deps libcap-setcap && \
    setcap cap_net_bind_service=+ep /usr/sbin/nginx && \
    apk del .cap-deps

# ── Supervisor config (runs as www-data, logs to container streams) ──
RUN printf '%s\n' \
    '[supervisord]' \
    'nodaemon=true' \
    'pidfile=/tmp/supervisord.pid' \
    'childlogdir=/tmp' \
    'logfile=/dev/stdout' \
    'logfile_maxbytes=0' \
    '' \
    '[program:php-fpm]' \
    'command=/usr/local/sbin/php-fpm -F' \
    'priority=10' \
    'autorestart=true' \
    'stdout_logfile=/dev/stdout' \
    'stdout_logfile_maxbytes=0' \
    'stderr_logfile=/dev/stderr' \
    'stderr_logfile_maxbytes=0' \
    '' \
    '[program:nginx]' \
    'command=/usr/sbin/nginx -g "daemon off;"' \
    'priority=20' \
    'autorestart=true' \
    'stdout_logfile=/dev/stdout' \
    'stdout_logfile_maxbytes=0' \
    'stderr_logfile=/dev/stderr' \
    'stderr_logfile_maxbytes=0' \
    > /etc/supervisord.conf

# ── Startup script (fixes volume ownership, then drops root) ─────────
# Compose mounts /data and storage as root-owned volumes, so PID 1 starts
# as root only long enough to repair ownership. supervisord execs as
# www-data; NGINX binds :80 through its file capability.
RUN printf '%s\n' \
    '#!/bin/sh' \
    'set -eu' \
    'mkdir -p /data /run/php-fpm /var/lib/nginx/tmp/client_body /var/lib/nginx/tmp/proxy /var/lib/nginx/tmp/fastcgi /var/lib/nginx/tmp/uwsgi /var/lib/nginx/tmp/scgi' \
    'chown www-data:www-data /data /run/php-fpm 2>/dev/null || true' \
    'if [ -f /data/database.sqlite ]; then chown www-data:www-data /data/database.sqlite 2>/dev/null || true; fi' \
    'chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true' \
    'chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true' \
    'chmod 775 /run/php-fpm' \
    'chown -R www-data:www-data /var/lib/nginx 2>/dev/null || true' \
    'exec /sbin/su-exec www-data:www-data /usr/bin/supervisord -c /etc/supervisord.conf' \
    > /usr/local/bin/startup.sh && \
    chmod +x /usr/local/bin/startup.sh

# ── Runtime defaults ─────────────────────────────────────────────────
ENV LOG_CHANNEL=stderr

# ── Final ────────────────────────────────────────────────────────────
EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl -fsS --max-time 4 http://127.0.0.1/up || exit 1

CMD ["/usr/local/bin/startup.sh"]
