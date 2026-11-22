#!/usr/bin/env bash
set -euo pipefail

# Keep-warm Postgres gate container lifecycle
#
# States:
#   running:      reuse the container (skip boot, no teardown)
#   stopped:      docker start the existing container
#   absent:       boot a new container and leave it running (keep-warm)
#   EPHEMERAL=1:  restore the old create+destroy behaviour
#
# DB cleanliness across runs needs no new machinery:
# Laravel's RefreshDatabase runs migrate:fresh per pest process, so a reused
# DB self-cleans between runs. No new machinery is needed for DB cleanup.
#
# Environment vars:
#   POSTGRES_GATE_CONTAINER_NAME  - fixed name (default: stratum-ci-postgres)
#   POSTGRES_GATE_HOST_PORT       - host port for PostgreSQL (default: 5433)
#   POSTGRES_GATE_READY_MAX_ATTEMPTS - pg_isready budget (default: 180)
#   POSTGRES_GATE_EPHEMERAL       - if "1", boot + teardown on exit (old behaviour)
#   POSTGRES_GATE_PHP_BIN         - php binary path
#   POSTGRES_GATE_PEST_BIN        - pest binary path

CONTAINER_NAME="${POSTGRES_GATE_CONTAINER_NAME:-stratum-ci-postgres}"

# Fixed host port, default 5433, overridable via POSTGRES_GATE_HOST_PORT
HOST_PORT="${POSTGRES_GATE_HOST_PORT:-5433}"

# Readiness budget: one attempt per second
READY_MAX_ATTEMPTS="${POSTGRES_GATE_READY_MAX_ATTEMPTS:-180}"

# Runner binary/path, overridable so a test can substitute a stub for the pest call
PHP_BIN="${POSTGRES_GATE_PHP_BIN:-/home/mohammad/.config/herd-lite/bin/php}"
PEST_BIN="${POSTGRES_GATE_PEST_BIN:-./vendor/bin/pest}"

# Ephemeral mode: if set to "1", boot + teardown on exit (old behaviour)
IS_EPHEMERAL="${POSTGRES_GATE_EPHEMERAL:-0}"

# :: container_state
# Inspect the container and return "running", "stopped", or "absent".
# Uses docker inspect's Go template so the output is a bare `true`/`false` with
# no JSON formatting/whitespace to depend on. A non-zero exit (absent) or empty
# output both fall through to "absent"; no JSON substring matching, no jq/python.
container_state() {
    local running
    running=$(docker inspect --format '{{.State.Running}}' "${CONTAINER_NAME}" 2>/dev/null) || {
        echo "absent"
        return
    }
    case "${running}" in
        true) echo "running" ;;
        false) echo "stopped" ;;
        *) echo "absent" ;;
    esac
}

# :: boot_container
# Boot a PostgreSQL 16 Alpine container under the fixed name with the fixed host port.
boot_container() {
    docker run -d \
        --name "${CONTAINER_NAME}" \
        -p "127.0.0.1:${HOST_PORT}:5432" \
        -e "POSTGRES_PASSWORD=password" \
        -e "POSTGRES_DB=laravel" \
        postgres:16-alpine >/dev/null
}

# :: wait_for_postgres
# Wait until PostgreSQL is ready, bounded by READY_MAX_ATTEMPTS.
# On exhaustion, name the cause and the next diagnostic step and return non-zero — never spin silently.
wait_for_postgres() {
    local attempt=0
    until docker exec "${CONTAINER_NAME}" pg_isready -U postgres -d laravel >/dev/null 2>&1; do
        attempt=$((attempt + 1))
        if (( attempt >= READY_MAX_ATTEMPTS )); then
            echo "postgres container '${CONTAINER_NAME}' not ready after ${READY_MAX_ATTEMPTS} attempts — check for a host port collision on ${HOST_PORT} (docker ps -a | grep ${CONTAINER_NAME}; docker logs ${CONTAINER_NAME}) and docker daemon health (docker info)" >&2
            return 1
        fi
        sleep 1
    done
}

# :: diagnose_and_heal
# If the container was reused (keep-warm mode) but is unhealthy after the pg_isready
# budget, diagnose the root cause, sweep the old container, boot fresh once, and
# return 0 so the caller can proceed (the fresh container may already be ready).
diagnose_and_heal() {
    # Diagnose
    echo "postgres container '${CONTAINER_NAME}' not ready after ${READY_MAX_ATTEMPTS} attempts — check for a host port collision on ${HOST_PORT} (docker ps -a | grep ${CONTAINER_NAME}; docker logs ${CONTAINER_NAME}) and docker daemon health (docker info)" >&2
    # Sweep the old container
    docker rm -f "${CONTAINER_NAME}" >/dev/null 2>&1 || true
    # Boot fresh once
    boot_container
    # Try once more with the fresh container, with a reduced budget
    local attempt=0
    until docker exec "${CONTAINER_NAME}" pg_isready -U postgres -d laravel >/dev/null 2>&1; do
        attempt=$((attempt + 1))
        if (( attempt >= READY_MAX_ATTEMPTS )); then
            echo "postgres container '${CONTAINER_NAME}' still not ready after fresh boot — check diagnostics above" >&2
            return 1
        fi
        sleep 1
    done
    return 0
}

# :: run_pest
# Forward all arguments verbatim to pest using the herd-lite php binary
run_pest() {
    "${PHP_BIN}" -d memory_limit=1G "${PEST_BIN}" "$@"
}

# :: cleanup (ephemeral mode only)
# Remove the container on exit when running in ephemeral mode, restoring the old
# create+destroy behaviour.
cleanup() {
    docker rm -f "${CONTAINER_NAME}" >/dev/null 2>&1 || true
}

main() {
    # Preflight: Redis must be reachable before any other work.
    local _script_dir
    _script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
    "${_script_dir}/check-redis.sh" || exit $?

    if [ "${IS_EPHEMERAL}" = "1" ]; then
        # Ephemeral mode: old behaviour — boot + teardown on exit.
        # Pre-boot orphan sweep: remove any leftover container from a previous
        # run (e.g. SIGKILLed) so that `docker run --name` does not fail
        # on the existing container name.
        docker rm -f "${CONTAINER_NAME}" || true
        boot_container
        trap cleanup EXIT
    else
        # Keep-warm lifecycle
        state=$(container_state)
        case "$state" in
            running)
                # Reuse: container already running, skip boot, no teardown
                :
                ;;
            stopped)
                # Container exists but stopped — start it
                docker start "${CONTAINER_NAME}" >/dev/null 2>&1 || true
                ;;
            absent)
                # No container — boot one and leave it running (keep-warm)
                boot_container
                ;;
        esac
    fi

    # Wait for PostgreSQL to be ready
    if ! wait_for_postgres; then
        # Budget exhausted — in keep-warm mode, attempt a heal (sweep + boot fresh once)
        if [ "${IS_EPHEMERAL}" != "1" ]; then
            if ! diagnose_and_heal; then
                exit 1
            fi
        else
            exit 1
        fi
    fi

    # Export Laravel database env vars pointing at the container
    export DB_CONNECTION=pgsql
    export DB_HOST=127.0.0.1
    export DB_PORT="${HOST_PORT}"
    export DB_DATABASE=laravel
    export DB_USERNAME=postgres
    export DB_PASSWORD=password

    run_pest "$@"
}

# Run the gate when executed directly; stay inert when sourced by the unit test.
if [[ "${BASH_SOURCE[0]}" == "${0}" ]]; then
    main "$@"
fi
