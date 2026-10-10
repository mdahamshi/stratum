#!/usr/bin/env bash
set -euo pipefail
exec /home/mohammad/.config/herd-lite/bin/php -d memory_limit=1G ./vendor/bin/pint --format agent
