# Single-stage production image: PHP 8.5 FPM + NGINX + Supervisor
# Alpine packages come from ONE repo version: no ABI mismatches
FROM php:8.5.12-fpm-alpine3.24

# ── Runtime packages + build deps (layer 1/2: cached for re-runs) ──
RUN apk add --no-cache \
    libpq \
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
    supervisor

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
RUN apk add --no-cache \
        $PHPIZE_DEPS \
        oniguruma-dev \
        libxml2-dev \
        postgresql-dev \
        sqlite-dev \
        icu-dev \
        libzip-dev \
        freetype-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libwebp-dev \
        linux-headers && \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp && \
    docker-php-ext-install -j$(nproc) \
        pdo_pgsql \
        pgsql \
        pdo_mysql \
        pdo_sqlite \
        gd \
        bcmath \
        zip \
        intl \
        exif \
        pcntl && \
    apk del $PHPIZE_DEPS \
        oniguruma-dev \
        libxml2-dev \
        postgresql-dev \
        sqlite-dev \
        icu-dev \
        libzip-dev \
        freetype-dev \
        libjpeg-turbo-dev \
        libpng-dev \
        libwebp-dev \
        linux-headers && \
    rm -rf /tmp/* /var/cache/apk/*

# ── PHP opcache (production settings) + custom ini ───────────────────
RUN { \
        echo "opcache.enable=1"; \
        echo "opcache.memory_consumption=128"; \
        echo "opcache.interned_strings_buffer=8"; \
        echo "opcache.max_accelerated_files=10000"; \
        echo "opcache.revalidate_freq=2"; \
        echo "opcache.fast_shutdown=1"; \
        echo "imagick.skip_version_check=1"; \
        echo "memory_limit=256M"; \
    } > /usr/local/etc/php/conf.d/99-pos.ini

# ── PHP-FPM: listen on Unix socket ───────────────────────────────────
RUN sed -i 's|^;listen = 127.0.0.1:9000|listen = /var/run/php-fpm.sock|' \
        /usr/local/etc/php-fpm.d/www.conf && \
    sed -i 's|^;listen.owner = .*|listen.owner = nginx|' \
        /usr/local/etc/php-fpm.d/www.conf && \
    sed -i 's|^;listen.group = .*|listen.group = nginx|' \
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
    chown -R www-data:www-data storage bootstrap/cache && \
    mkdir -p \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs && \
    chmod -R 775 storage bootstrap/cache

# ── NGINX config ─────────────────────────────────────────────────────
RUN rm -f /etc/nginx/http.d/default.conf
COPY docker/nginx/default.conf /etc/nginx/http.d/default.conf
RUN mkdir -p /run/nginx /run

# ── Supervisor config ────────────────────────────────────────────────
RUN printf '%s\n' \
    '[supervisord]' \
    'nodaemon=true' \
    'user=root' \
    'logfile=/dev/stdout' \
    'logfile_maxbytes=0' \
    '' \
    '[program:php-fpm]' \
    'command=/usr/local/sbin/php-fpm -F' \
    'stdout_logfile=/dev/stdout' \
    'stdout_logfile_maxbytes=0' \
    'stderr_logfile=/dev/stderr' \
    'stderr_logfile_maxbytes=0' \
    '' \
    '[program:nginx]' \
    'command=/usr/sbin/nginx -g "daemon off;"' \
    'stdout_logfile=/dev/stdout' \
    'stdout_logfile_maxbytes=0' \
    'stderr_logfile=/dev/stderr' \
    'stderr_logfile_maxbytes=0' \
    > /etc/supervisord.conf

# ── Startup script (fixes storage permissions at runtime for volume mounts) ─
RUN printf '%s\n' \
    '#!/bin/sh' \
    'chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null' \
    'chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null' \
    'exec /usr/bin/supervisord -c /etc/supervisord.conf' \
    > /usr/local/bin/startup.sh && \
    chmod +x /usr/local/bin/startup.sh

# ── Final ────────────────────────────────────────────────────────────
EXPOSE 80
CMD ["/usr/local/bin/startup.sh"]
