FROM php:8.5-fpm

ARG UID=1000
ARG GID=1000

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libfreetype6-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" bcmath exif gd intl pcntl pdo_mysql zip \
    && (php -m | grep -qi '^Zend OPcache$' || docker-php-ext-install opcache) \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/entrypoint.sh /usr/local/bin/app-entrypoint
COPY docker/php/healthcheck.sh /usr/local/bin/app-healthcheck

# Non-root user matching the host UID/GID, so files written to the bind mount stay editable on the host.
# -o allows reusing an existing id (e.g. macOS GID 20 = "dialout" in Debian).
RUN groupadd -o -g "${GID}" app \
    && useradd -o -m -u "${UID}" -g "${GID}" -s /bin/bash app \
    && sed -i -e 's/^user = www-data/;user = www-data/' -e 's/^group = www-data/;group = www-data/' /usr/local/etc/php-fpm.d/www.conf \
    && chmod 0755 /usr/local/bin/app-entrypoint /usr/local/bin/app-healthcheck \
    && mkdir -p /var/www/html/storage/app/private /var/www/html/storage/app/public \
    && chown -R app:app /var/www/html

WORKDIR /var/www/html

USER app

ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]
