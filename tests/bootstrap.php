<?php
declare(strict_types=1);

$root = getenv('CPWOO_TEST_ROOT');
if (!$root || !is_file($root . '/store.sqlite')) {
    throw new RuntimeException('Run bash dev/test.sh to create the isolated test shop.');
}

define('WP_ADMIN', true);
putenv('CPWOO_CONNECTOR_PUBLIC=https://service.example.test');
$_SERVER['HTTP_HOST'] = 'shop.example.test';
$_SERVER['REQUEST_METHOD'] = 'GET';
require $root . '/wordpress/wp-load.php';
wp_set_current_user(get_user_by('login', 'shopadmin')->ID);

add_filter('pre_http_request', static fn() => new WP_Error('fixture', 'Network disabled'), 1);

define('CPWOO_BOOT_FILES', get_included_files());
\CloudPrint\WooCommerce\load_orders();
\CloudPrint\WooCommerce\load_settings();
