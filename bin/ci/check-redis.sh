#!/usr/bin/env bash
set -u

# Preflight check: is a Redis listening at REDIS_HOST:REDIS_PORT?
#
# Dependency-free: uses bash's /dev/tcp builtin and coreutils `timeout`,
# so no redis-cli is required on the host. Used by bin/ci/test-postgres.sh
# as its first step so a down Redis fails the gate in ~1s instead of
# burning the whole run on PhpRedisConnector 'Connection refused' errors.

REDIS_HOST="${REDIS_HOST:-127.0.0.1}"
REDIS_PORT="${REDIS_PORT:-6379}"

if REDIS_HOST="$REDIS_HOST" REDIS_PORT="$REDIS_PORT" timeout 2 bash -c 'exec 3<>/dev/tcp/$REDIS_HOST/$REDIS_PORT' >/dev/null 2>&1; then
    echo "redis OK ${REDIS_HOST}:${REDIS_PORT}"
    exit 0
else
    echo "redis unreachable at ${REDIS_HOST}:${REDIS_PORT}: the pest suite's Redis-dependent tests need a live Redis - start the Redis service or container, then re-run" >&2
    exit 1
fi
