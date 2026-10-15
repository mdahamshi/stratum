# syntax=docker/dockerfile:1
FROM docker.io/serversideup/php:8.5-cli@sha256:413018ef66c8a3c4c53f62f3ebee2dc3a6386e839d991194e288453cc642c71f AS vendor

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
RUN composer dump-autoload --optimize --no-dev --no-scripts && \
    composer check-platform-reqs --no-dev

FROM node:22-alpine@sha256:2c752226d477b4a886378baa95b9af252be59301b725fdb0b7e15208131505a8 AS assets

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY --from=vendor /var/www/html/vendor ./vendor
COPY . .
RUN npm run build

FROM docker.io/serversideup/php:8.5-fpm-nginx@sha256:081662b7f29b5d246062eeeffd7842bc385d7ffcb2a87ec0b20c469e2570f733 AS runtime

USER root

# Install restic 0.19.1 (linux/amd64) with inline SHA256SUMS verification
ARG RESTIC_VERSION=0.19.1
RUN apt-get update && apt-get install -y --no-install-recommends \
    curl \
    bzip2 \
    && rm -rf /var/lib/apt/lists/* \
    && curl -fsSL "https://github.com/restic/restic/releases/download/v${RESTIC_VERSION}/restic_${RESTIC_VERSION}_linux_amd64.bz2" -o /tmp/restic.bz2 \
    && curl -fsSL "https://github.com/restic/restic/releases/download/v${RESTIC_VERSION}/SHA256SUMS" -o /tmp/SHA256SUMS \
    && sha256sum /tmp/restic.bz2 | grep -q "$(grep "restic_${RESTIC_VERSION}_linux_amd64.bz2" /tmp/SHA256SUMS | awk '{print $1}')" \
    && bunzip2 -c /tmp/restic.bz2 > /usr/local/bin/restic \
    && chmod +x /usr/local/bin/restic \
    && restic version | grep -q "restic ${RESTIC_VERSION}" \
    && rm -f /tmp/restic.bz2 /tmp/SHA256SUMS

RUN apt-get update && apt-get install -y --no-install-recommends \
    libzip-dev \
    && rm -rf /var/lib/apt/lists/*

# Copy FULL application source from vendor stage (with ownership)
COPY --chown=www-data:www-data --from=vendor /var/www/html/ /var/www/html/

# Copy built assets from assets stage (with ownership)
COPY --chown=www-data:www-data --from=assets /app/public/build /var/www/html/public/build

# Make storage and bootstrap/cache writable by www-data (under app root)
RUN mkdir -p /var/www/html/storage/framework/{cache,sessions,views} /var/www/html/storage/logs /var/www/html/bootstrap/cache \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

# Expose port 8080
EXPOSE 8080

# Default command: base image's /init (s6-overlay) starts BOTH nginx and php-fpm
# Command selection is left to the compose layer (task 15c):
#   - web service: uses default command (nginx + php-fpm via s6-overlay)
#   - horizon service: docker run --entrypoint="" image php artisan horizon
#   - scheduler service: docker run --entrypoint="" image php artisan schedule:work

# Available process commands (select one via docker compose override):
#   - (default)                    → web (nginx + php-fpm via s6-overlay)
#   - php artisan horizon          → start horizon supervisor
#   - php artisan schedule:work    → process scheduled jobs