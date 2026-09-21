#!/usr/bin/env bash
# stratum's gates deck (P2.2): pint (style) / phpstan (static analysis) / pest (tests).
# Consumed by foreman's bin/gates.sh shim — see bin/gates-lib.sh for the contract.
# Byte-equivalent to the pre-shim inline invocation (same flags, same memory limits).
set -uo pipefail
# shellcheck disable=SC1090
source "${GATES_LIB:?gates-lib.sh required (set by the gates shim)}"

run_gate pint "${PHP_BIN}" ./vendor/bin/pint --format agent

if [[ "${DECK_SCOPE}" == "target" ]]; then
  # Targeted (DEBUG-only): pint/phpstan stay full; pest narrows to modified test files
  run_gate phpstan "${PHP_BIN}" -d memory_limit=1G ./vendor/bin/phpstan analyse --memory-limit=1G
  run_gate pest "${PHP_BIN}" -d memory_limit=1G ./vendor/bin/pest --compact ${TARGETS[@]+"${TARGETS[@]}"}
else
  run_gate phpstan "${PHP_BIN}" -d memory_limit=1G ./vendor/bin/phpstan analyse --memory-limit=1G
  run_gate pest "${PHP_BIN}" -d memory_limit=1G ./vendor/bin/pest --compact
fi
