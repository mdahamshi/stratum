#!/usr/bin/env bash
set -euo pipefail

composer install
npm ci
