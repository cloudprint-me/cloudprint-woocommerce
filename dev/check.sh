#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
plugin=plugin/cloudprint-woocommerce
composer validate --working-dir="$plugin" --no-check-publish
composer audit --working-dir="$plugin" --no-dev --locked
composer install --working-dir="$plugin" --no-dev --prefer-dist --no-interaction --no-progress
composer check-platform-reqs --working-dir="$plugin" --no-dev
find plugin dev tests -name vendor -prune -o -name '*.php' -print0 | xargs -0 -n1 php -l
for script in dev/*.sh; do bash -n "$script"; done
php dev/test-locales.php
mkdir -p build
report=$(mktemp build/coverage.XXXXXXXX)
trap 'rm -f "$report"' EXIT
bash dev/test.sh --classic
bash dev/test.sh --coverage-cobertura "$report"
php tests/coverage.php "$report"
# The host runner uploads the report created inside the tools container.
chmod 0644 "$report"
mv "$report" build/coverage.xml
