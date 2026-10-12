#!/usr/bin/env bash
set -euo pipefail

# Manual teardown script for the keep-warm Postgres gate container.
# Removes the container named by POSTGRES_GATE_CONTAINER_NAME (default: stratum-ci-postgres).
# Unlike the ephemeral mode in test-postgres.sh, this does NOT restart or recreate
# anything — it simply removes the container for manual cleanup.

CONTAINER_NAME="${POSTGRES_GATE_CONTAINER_NAME:-stratum-ci-postgres}"

docker rm -f "${CONTAINER_NAME}" >/dev/null 2>&1 || true
