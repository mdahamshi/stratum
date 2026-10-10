#!/usr/bin/env bash
set -euo pipefail

# Fixed container name chosen by the script. A run killed with SIGKILL never fires a
# bash EXIT trap (and foreman kills wedged workers with -9), so it leaves a *nameable*
# corpse behind; a fixed name is what lets the next run sweep it. Overridable only so
# the unit test can source this file without touching a real daemon.
CONTAINER_NAME="${POSTGRES_GATE_CONTAINER_NAME:-stratum-ci-postgres}"

# Explicit readiness budget: one attempt per second. `docker run` blocks while the
# image pulls, so a cold first pull has already finished before this loop starts and
# the 3-minute ceiling is margin on the container's own start-up, not on the network.
# Without this a dead container spins until the 1800s gate timeout and the verdict is
# an opaque timeout instead of a diagnosis.
READY_MAX_ATTEMPTS="${POSTGRES_GATE_READY_MAX_ATTEMPTS:-180}"

# Runner binary/path, overridable so a test can substitute a stub for the pest call.
PHP_BIN="${POSTGRES_GATE_PHP_BIN:-/home/mohammad/.config/herd-lite/bin/php}"
PEST_BIN="${POSTGRES_GATE_PEST_BIN:-./vendor/bin/pest}"

# Random free host port for PostgreSQL (avoid clashes with existing services)
HOST_PORT=$(shuf -i 32768-60999 -n 1)

# Self-heal a corpse left by a killed run: an EXIT trap cannot run on SIGKILL, so the
# previous run's container may still own this name and its mapped port.
sweep_orphan() {
    docker rm -f "${CONTAINER_NAME}" >/dev/null 2>&1 || true
}

# Boot a throwaway PostgreSQL 16 Alpine container under the fixed name.
boot_container() {
    docker run -d \
        --name "${CONTAINER_NAME}" \
        -p "127.0.0.1:${HOST_PORT}:5432" \
        -e "POSTGRES_PASSWORD=password" \
        -e "POSTGRES_DB=laravel" \
        postgres:16-alpine >/dev/null
}

# Wait until PostgreSQL is ready, bounded by READY_MAX_ATTEMPTS. On exhaustion, name
# the cause and the next diagnostic step and return non-zero — never spin silently.
wait_for_postgres() {
    local attempt=0
    until docker exec "${CONTAINER_NAME}" pg_isready -U postgres -d laravel; do
        attempt=$((attempt + 1))
        if (( attempt >= READY_MAX_ATTEMPTS )); then
            echo "postgres container '${CONTAINER_NAME}' not ready after ${READY_MAX_ATTEMPTS} attempts — check for a host port collision on ${HOST_PORT} (docker ps -a | grep ${CONTAINER_NAME}; docker logs ${CONTAINER_NAME}) and docker daemon health (docker info)" >&2
            return 1
        fi
        sleep 1
    done
}

run_pest() {
    # Forward all arguments verbatim to pest using the herd-lite php binary
    "${PHP_BIN}" -d memory_limit=1G "${PEST_BIN}" "$@"
}

main() {
    sweep_orphan

    boot_container

    # Trap EXIT to ensure container cleanup on all paths (success, failure, signal)
    cleanup() {
        docker rm -f "${CONTAINER_NAME}" >/dev/null 2>&1 || true
    }
    trap cleanup EXIT

    wait_for_postgres

    # Export Laravel database env vars pointing at the container
    export DB_CONNECTION=pgsql
    export DB_HOST=127.0.0.1
    export DB_PORT="${HOST_PORT}"
    export DB_DATABASE=laravel
    export DB_USERNAME=postgres
    export DB_PASSWORD=password

    run_pest "$@"
}

# Run only when executed, not when sourced (the unit test sources this file to call
# the functions above without booting a container or launching pest).
if [[ "${BASH_SOURCE[0]}" == "${0}" ]]; then
    main "$@"
fi
