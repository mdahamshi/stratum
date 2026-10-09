#!/usr/bin/env bash
set -euo pipefail

# Random free host port for PostgreSQL (avoid clashes with existing services)
HOST_PORT=$(shuf -i 32768-60999 -n 1)

# Boot a throwaway PostgreSQL 16 Alpine container
CONTAINER_ID=$(docker run -d \
    -p "127.0.0.1:${HOST_PORT}:5432" \
    -e "POSTGRES_PASSWORD=password" \
    -e "POSTGRES_DB=laravel" \
    postgres:16-alpine)

# Trap EXIT to ensure container cleanup on all paths (success, failure, signal)
cleanup() {
    docker rm -f "${CONTAINER_ID}" >/dev/null 2>&1 || true
}
trap cleanup EXIT

# Wait until PostgreSQL is ready
until docker exec "${CONTAINER_ID}" pg_isready -U postgres -d laravel; do
    sleep 1
done

# Export Laravel database env vars pointing at the container
export DB_CONNECTION=pgsql
export DB_HOST=127.0.0.1
export DB_PORT="${HOST_PORT}"
export DB_DATABASE=laravel
export DB_USERNAME=postgres
export DB_PASSWORD=password

# Forward all arguments verbatim to pest using the herd-lite php binary
/home/mohammad/.config/herd-lite/bin/php -d memory_limit=1G ./vendor/bin/pest "$@"