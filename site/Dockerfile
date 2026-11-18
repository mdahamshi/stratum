# syntax=docker/dockerfile:1
FROM docker.io/serversideup/php:8.5-cli@sha256:413018ef66c8a3c4c53f62f3ebee2dc3a6386e839d991194e288453cc642c71f AS php

# Install system dependencies for build stage
USER root
RUN apt-get update && apt-get install -y --no-install-recommends \
    libzip-dev \
    && rm -rf /var/lib/apt/lists/*

# Set working directory
WORKDIR /var/www/html

# Install Composer
COPY --from=composer:2.6 /usr/bin/composer /usr/bin/composer

# Copy composer.json and lock file, then install dependencies
COPY composer.json .
COPY composer.lock .
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

# Copy the rest of the application
COPY . .

# Run composer dump-autoload
RUN composer dump-autoload --optimize --no-dev --no-scripts

FROM node:22-alpine@sha256:2c752226d477b4a886378baa95b9af252be59301b725fdb0b7e15208131505a8 AS node

RUN apk add --no-cache php85

ENV PHP_BIN=/usr/bin/php85

WORKDIR /repo
COPY --from=php /var/www/html .
COPY site/package.json site/package-lock.json ./site/
RUN cd site && npm ci
RUN cd site && npm run docs:build

FROM nginx:alpine@sha256:fed7e14be83cbd2661a75cdc5b872d936cf155d46c327084d30b8df19ae88d72 AS nginx

COPY site/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=node /repo/site/.vitepress/dist /usr/share/nginx/html

EXPOSE 80
