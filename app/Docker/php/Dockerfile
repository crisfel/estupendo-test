# syntax=docker/dockerfile:1
#
# Imagen PHP 8.2 CLI para Laravel 12 (app, setup, worker, relay, reconciler).
# Extensiones requeridas por el contrato: pdo_mysql, pcntl, zip y redis (pecl).
# Se instala composer y curl (healthcheck del compose).
#
# Nota: se instala con dependencias de desarrollo para permitir
# `php artisan test` dentro del contenedor si el usuario lo necesita.

FROM php:8.2-cli

# Clave demo válida de 32 bytes SOLO para el build: `composer install` ejecuta
# `artisan package:discover` y la imagen no incluye .env (excluido por
# .dockerignore). El compose la sobrescribe en runtime. No usar en producción.
# base64 -> "demo-invoices-app-key-32-bytes!!" (32 bytes exactos).
ENV APP_KEY="base64:ZGVtby1pbnZvaWNlcy1hcHAta2V5LTMyLWJ5dGVzISE="

ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1 \
    PHP_CLI_SERVER_WORKERS=4

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        $PHPIZE_DEPS \
        git \
        unzip \
        curl \
        libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql pcntl zip \
    && yes '' | pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# El contexto de build es la raíz del repositorio; .dockerignore excluye
# vendor, node_modules, .git, .env, storage/logs, etc.
COPY . .

RUN composer install --no-interaction --prefer-dist --optimize-autoloader \
    && mkdir -p \
        storage/framework/cache \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data

EXPOSE 8000
