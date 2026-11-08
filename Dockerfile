# Development runtime only: no application dependencies or database operations.
FROM composer:2 AS composer_binary

FROM php:8.4-apache-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        libicu-dev \
        libonig-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" intl mbstring pdo_mysql zip opcache \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer_binary /usr/bin/composer /usr/local/bin/composer
COPY docker/apache/000-default.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php/meteo.ini /usr/local/etc/php/conf.d/zz-meteo.ini

WORKDIR /var/www/html

# Named volumes inherit these initial permissions when first created.
RUN install -d -o www-data -g www-data \
        /var/www/html/var \
        /var/www/html/vendor \
        /var/cache/meteo-weather

ENV COMPOSER_HOME=/tmp/meteo-composer

# The application is supplied by Compose as a read/write development bind mount.
# No Composer install, Symfony command, SQL setup or HTTP request on startup.
EXPOSE 80
CMD ["apache2-foreground"]
