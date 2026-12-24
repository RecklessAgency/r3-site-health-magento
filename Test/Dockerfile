ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-cli-alpine

RUN docker-php-ext-install pdo_mysql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1
