# Use the CLI context to avoid WooCommerce onboarding redirects during activation.
wp+=(--context=cli)
"${wp[@]}" plugin activate woocommerce cloudprint-woocommerce
"${wp[@]}" plugin is-active cloudprint-woocommerce
if [[ ${1:-hpos} == hpos && "$("${wp[@]}" option get woocommerce_custom_orders_table_enabled 2>/dev/null || true)" != "yes" ]]; then
    "${wp[@]}" wc hpos sync --user=shopadmin
    "${wp[@]}" wc hpos enable --user=shopadmin
fi
"${wp[@]}" eval-file "${seed:-dev/seed.php}"
