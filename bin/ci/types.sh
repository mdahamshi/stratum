#!/usr/bin/env bash
set -euo pipefail
exec /home/mohammad/.config/herd-lite/bin/php -d memory_limit=1G ./vendor/bin/phpstan analyse --memory-limit=1G
