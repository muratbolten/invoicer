# Invoicer: php-fpm (8.3), pdo_pgsql (Wholex, salt okuma) + pdo_sqlite (kendi DB'si) + Composer bağımlılıkları
# (PhpSpreadsheet, Dompdf: fatura eki Excel/PDF). nginx (docker/web.Dockerfile) önünde.
FROM php:8.3.38-fpm-alpine AS base
RUN apk add --no-cache libpq libzip libpng freetype libjpeg-turbo \
 && apk add --no-cache --virtual .build-deps postgresql-dev libzip-dev libpng-dev freetype-dev libjpeg-turbo-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install pdo_pgsql zip gd \
 && apk del .build-deps

FROM base AS vendor
COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --optimize-autoloader

FROM base
RUN { echo 'memory_limit = 256M'; echo 'expose_php = Off'; } > /usr/local/etc/php/conf.d/invoicer.ini
WORKDIR /app
COPY --from=vendor /app/vendor/ vendor/
COPY *.php ./
COPY assets/ assets/
COPY tools/ tools/
RUN chmod -R a+rX /app
