---
paths:
  - '**'
---

# General

## Quality-gate binaries: pest via /usr/bin/php, pint/phpstan via herd-lite php
In this environment: `/usr/bin/php` (8.5) runs `vendor/bin/pest` fine but LACKS mbstring, so `vendor/bin/pint` fails with "Your system is not ready". Run pest with `/usr/bin/php ./vendor/bin/pest` because the herd-lite binary `/home/mohammad/.config/herd-lite/bin/php` SIGILLs (exit 132, "Illegal instruction") on every pest invocation — pest under herd-lite crashes, it is NOT transient (verified repeatedly 2026-09-06; `php -v` and `artisan --version` work under herd-lite, but booting PHPUnit does not). Herd-lite HAS mbstring and runs pint and phpstan fine. Safety of `/usr/bin/php` for pest: phpunit.xml pins DB_CONNECTION=sqlite + DB_DATABASE=:memory:, and system PHP ships pdo_sqlite — pdo_pgsql is NOT needed for the suite. Working commands: `/usr/bin/php ./vendor/bin/pest`, `/home/mohammad/.config/herd-lite/bin/php ./vendor/bin/pint --format agent`, `/home/mohammad/.config/herd-lite/bin/php -d memory_limit=1G ./vendor/bin/phpstan analyse` (herd-lite php.ini default 128M crashes phpstan's parallel worker). Verify public/build exists before pest.
