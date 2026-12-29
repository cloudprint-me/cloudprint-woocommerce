#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p build .local/downloads
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
slug=cloudprint-woocommerce
source_dir="plugin/$slug"
stage="$tmp/$slug"
mkdir "$stage"
cp "$source_dir"/{LICENSE,THIRD_PARTY_NOTICES.txt,readme.txt,composer.json,composer.lock} "$source_dir"/*.php "$stage/"
cp -R "$source_dir"/{assets,languages} "$stage/"
# The clean staging directory has no VCS metadata for Composer to infer a version from.
COMPOSER_ROOT_VERSION=$(awk '$1 == "*" && $2 == "Version:" { print $3; exit }' "$stage/$slug.php")
: "${COMPOSER_ROOT_VERSION:?Missing WordPress plugin version}"
export COMPOSER_ROOT_VERSION
composer install --working-dir="$stage" --prefer-dist --no-dev --no-scripts --no-plugins \
    --no-interaction --no-progress --optimize-autoloader
composer check-platform-reqs --working-dir="$stage" --no-dev
php dev/package.php "$stage" "$tmp/$slug.zip"
unzip -tq "$tmp/$slug.zip"

# Install the actual archive via WordPress. Keep the demo tree and its database untouched.
store="$tmp/wordpress"
database="$tmp/store.sqlite"
source dev/prepare-store.sh
wp+=(--context=cli)
"${wp[@]}" core install --url=https://shop.example.test --title=QA --admin_user=shopadmin --admin_email=admin@example.test --skip-email >/dev/null
"${wp[@]}" plugin activate woocommerce
"${wp[@]}" plugin install "$tmp/$slug.zip" --activate
"${wp[@]}" plugin is-active "$slug"
"${wp[@]}" eval-file dev/seed.php
export CPWOO_PACKAGE_DB="$database"
"${wp[@]}" eval-file dev/check-install.php install
"${wp[@]}" plugin install "$tmp/$slug.zip" --force --activate
"${wp[@]}" plugin is-active "$slug"
"${wp[@]}" eval-file dev/check-install.php replacement
mv "$tmp/$slug.zip" "build/$slug.zip"
sha256sum "build/$slug.zip" > build/SHA256SUMS
sha256sum -c build/SHA256SUMS
