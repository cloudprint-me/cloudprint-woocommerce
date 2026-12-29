#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p .local/downloads build
export CPWOO_TEST_ROOT
CPWOO_TEST_ROOT=$(mktemp -d)
trap 'rm -rf "$CPWOO_TEST_ROOT"' EXIT
store="$CPWOO_TEST_ROOT/wordpress"
database="$CPWOO_TEST_ROOT/store.sqlite"
source dev/prepare-store.sh
fetch phpunit.phar https://phar.phpunit.de/phpunit-10.5.67.phar 0635a0a340df88ea3a2c4e726a0df14160fbb542550a36cbda70921dbd756f95
"${wp[@]}" core install --url=https://shop.example.test --title=QA --admin_user=shopadmin --admin_email=admin@example.test --skip-email >/dev/null
ln -s "$PWD/plugin/cloudprint-woocommerce" "$plugins/cloudprint-woocommerce"
export CPWOO_TEST_STORAGE=hpos
if [[ ${1:-} == --classic ]]; then
    export CPWOO_TEST_STORAGE=classic
    shift
fi
echo "WooCommerce order storage: $CPWOO_TEST_STORAGE"
source dev/activate.sh "$CPWOO_TEST_STORAGE"
fetch wpo.zip https://downloads.wordpress.org/plugin/woocommerce-pdf-invoices-packing-slips.6.0.2.zip a74a62442bd482e5558cef73a69ba2832a1468480ca606fb146e2544e1570f95
unzip -q .local/downloads/wpo.zip -d "$plugins"
"${wp[@]}" plugin activate woocommerce-pdf-invoices-packing-slips
"${wp[@]}" option update wpo_wcpdf_settings_general '{"paper_size":"a4"}' --format=json
"${wp[@]}" option update wpo_wcpdf_documents_settings_packing-slip '{"enabled":1}' --format=json
php -d pcov.enabled=1 -d pcov.directory="$PWD/plugin" -d 'pcov.exclude=~vendor/~' \
    .local/downloads/phpunit.phar --stderr --configuration tests/phpunit.xml "$@"
