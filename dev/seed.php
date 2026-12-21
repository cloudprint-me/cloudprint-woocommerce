<?php
// Executed by WP-CLI inside the local store.
if (!defined('WP_CLI') || !WP_CLI) exit;
$saved = (int) get_option('cpwoo_demo_order_id');
if ($saved && wc_get_order($saved)) {
    WP_CLI::success('Тестовый заказ #' . $saved);
    return;
}
add_filter('pre_wp_mail', '__return_true');
$product = new WC_Product_Variable();
$product->set_name('Перчатки складские');
$attr = new WC_Product_Attribute();
$attr->set_name('Size');
$attr->set_options(['L']);
$attr->set_visible(true);
$attr->set_variation(true);
$product->set_attributes([$attr]);
$product->save();
$variant = new WC_Product_Variation();
$variant->set_parent_id($product->get_id());
$variant->set_attributes(['size'=>'L']);
$variant->set_sku('GLV-L');
$variant->set_regular_price('15');
$variant->save();
$simple = new WC_Product_Simple();
$simple->set_name('Коробка упаковочная');
$simple->set_regular_price('5');
$simple->save();
$order = wc_create_order();
$order->add_product($variant, 2);
$order->add_product($simple, 1);
$order->set_created_via('cpwoo-demo');
$order->set_status('processing');
$order->calculate_totals();
$order->save();
update_option('cpwoo_demo_order_id', $order->get_id(), false);
WP_CLI::success('Тестовый заказ #' . $order->get_id());
