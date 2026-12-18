FROM php:8.5-cli

# Octane uses pgrep from procps to stop Swoole workers.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev procps unzip \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install -j"$(nproc)" pcntl pdo_pgsql

ARG SWOOLE_VERSION=6.3.2
RUN curl -fsSL --retry 3 "https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz" -o /tmp/swoole.tgz \
    && MAKEFLAGS="-j4" pecl install -D 'enable-brotli="no"' /tmp/swoole.tgz \
    && rm /tmp/swoole.tgz \
    && docker-php-ext-enable swoole \
    && php --ri swoole

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app

CMD ["php", "artisan", "octane:start", "--host=0.0.0.0"]
