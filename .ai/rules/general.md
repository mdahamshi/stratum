---
paths:
  - '**'
---

# General

## Quality-gate binaries: pest via /usr/bin/php, pint/phpstan via herd-lite php
In this environment: `/usr/bin/php` (8.5.10) runs `vendor/bin/pest` fine but LACKS mbstring, so `vendor/bin/pint` fails with "Your system is not ready". The herd-lite binary `/home/mohammad/.config/herd-lite/bin/php` HAS mbstring and runs pint/phpstan fine (its earlier "Illegal instruction" crash was transient). phpstan needs `-d memory_limit=1G` (php.ini default 128M crashes the parallel worker). Working commands: `/usr/bin/php ./vendor/bin/pest`, `/home/mohammad/.config/herd-lite/bin/php ./vendor/bin/pint --format agent`, `/home/mohammad/.config/herd-lite/bin/php -d memory_limit=1G ./vendor/bin/phpstan analyse`.
