# Contributing to Stratum

## Prerequisites

- PHP ^8.5 (with ext-redis and ext-pgsql), Composer
- Node 22+
- Docker (for the pest gate container)

## Setup

```sh
cp .env.example .env
sed -i 's/^APP_ENV=production/APP_ENV=local/' .env
composer install --no-interaction --prefer-dist
npm ci
npm run build
php artisan key:generate --force --no-interaction
```

## Quality gates

Run before opening a PR: pint, phpstan, and `bin/ci/test-postgres.sh`.

## Pull requests

Fork and branch off `main`; ensure all gates are green before opening a PR.

## Documentation

site/ pages carry file:line evidence; update the affected page in the same change.

## Questions

Usage questions: https://docs.storvanta.app