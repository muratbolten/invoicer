# Invoicer: php-fpm (8.3), pdo_pgsql (Wholex, salt okuma) + pdo_sqlite (kendi DB'si). nginx (docker/web.Dockerfile) önünde.
FROM php:8.3.36-fpm-alpine
RUN apk add --no-cache libpq \
 && apk add --no-cache --virtual .build-deps postgresql-dev \
 && docker-php-ext-install pdo_pgsql \
 && apk del .build-deps
RUN { echo 'memory_limit = 256M'; echo 'expose_php = Off'; } > /usr/local/etc/php/conf.d/invoicer.ini
WORKDIR /app
COPY *.php ./
COPY assets/ assets/
COPY tools/ tools/
RUN chmod -R a+rX /app
