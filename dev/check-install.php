<?php
// WP-CLI runs this only in the temporary package verification store.
if (!defined('WP_CLI') || !WP_CLI || getenv('CPWOO_PACKAGE_DB') !== DB_PATH) {
    exit(1);
}

$plugin = WP_PLUGIN_DIR . '/cloudprint-woocommerce';
$header = get_file_data($plugin . '/cloudprint-woocommerce.php', ['version' => 'Version']);
$installed = require $plugin . '/vendor/composer/installed.php';
if ($header['version'] === '' || $header['version'] !== ($installed['root']['pretty_version'] ?? null)) {
    WP_CLI::error('The installed Composer package version must match the WordPress plugin header.');
}

\CloudPrint\WooCommerce\load_orders();
if (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
    WP_CLI::error('This smoke test requires classic order storage.');
}

putenv('CPWOO_MODE=demo');
putenv('CPWOO_DEMO_API_URL=http://api.example.test');
putenv('CPWOO_DEMO_ACCOUNT_URL=http://account.example.test');
if ($args[0] === 'install') {
    \CloudPrint\WooCommerce\load_settings();
    $admin = static fn () => 'https://admin.example.test:8443/wordpress/wp-admin/';
    $start = static function ($previous, $request, $url) {
        $body = json_decode($request['body'], true);
        if ($url !== 'http://api.example.test/developer-api/v1/stores/flows'
            || ($body['route'] ?? '') !== hash('sha256', "http://api.example.test\nhttp://account.example.test")
            || ($body['platform'] ?? '') !== 'woocommerce' || ($body['store'] ?? '') !== (string) get_current_blog_id()
            || ($body['origin'] ?? '') !== 'https://admin.example.test:8443' || isset($body['return'])) {
            WP_CLI::error('Unexpected direct connection request.');
        }
        return ['response' => ['code' => 200], 'body' => wp_json_encode(['id' => str_repeat('d', 48)])];
    };
    add_filter('admin_url', $admin);
    add_filter('pre_http_request', $start, 10, 3);
    if (\CloudPrint\WooCommerce\connection_route()['public'] !== 'http://account.example.test/account-api/v1/stores') {
        WP_CLI::error('Unexpected direct sign-in address.');
    }
    \CloudPrint\WooCommerce\begin_connection();
    delete_transient(\CloudPrint\WooCommerce\pending_key());
    remove_filter('pre_http_request', $start);
    remove_filter('admin_url', $admin);
}
define('CPWOO_CONNECTOR_PUBLIC', 'https://login.example.test');
putenv('CPWOO_CONNECTOR_API=https://service.example.test');
putenv('CPWOO_API_URL=https://unused.example.test');
$order = wc_get_order((int) get_option('cpwoo_demo_order_id'));
$account = [
    'id' => str_repeat('a', 48),
    'secret' => str_repeat('b', 64),
    'route' => \CloudPrint\WooCommerce\connection_route(),
    'account' => 'package-test',
    'name' => 'Test shop',
    'demo' => true,
    'printer' => '5a318774-5ade-467d-8be3-8193158e38bc',
];
$layout = ['source' => 'cloudprint', 'fields' => ['sku'], 'custom' => []];
$installing = $args[0] === 'install';
if ($installing) {
    \CloudPrint\WooCommerce\save_settings(\CloudPrint\WooCommerce\settings(), $account);
    add_option('cpwoo_slip_layout', $layout, '', false);
    add_option('cpwoo_print_language', 'ru', '', false);
}
if (\CloudPrint\WooCommerce\settings() !== $account
    || \CloudPrint\WooCommerce\slip_layout() !== $layout
    || \CloudPrint\WooCommerce\print_language() !== 'ru') {
    WP_CLI::error('Plugin did not load the saved settings.');
}

$job = 'eb6ac967-254a-4a05-b205-bd236174d915';
$sent = null;
set_transient('cpwoo_token_' . $account['id'], 'package-test', 300);
add_filter('pre_http_request', static function ($previous, $request, $url) use ($account, $job, $installing, &$sent) {
    if (!$installing || $sent !== null) {
        WP_CLI::error('Unexpected request after the order was accepted.');
    }
    $printer = $account['printer'];
    if ($url === 'http://api.example.test/api/v1/printers?limit=100') {
        $list = ['printers' => [['printer_id' => $printer, 'name' => 'Warehouse']], 'next_cursor' => null];
        return ['response' => ['code' => 200], 'body' => wp_json_encode($list)];
    }
    if ($url !== 'http://api.example.test/api/v1/print-jobs/from-base64' || $request['method'] !== 'POST') {
        WP_CLI::error('Unexpected package test request.');
    }
    $sent = $request['headers']['Idempotency-Key'];
    $body = json_decode($request['body'], true, flags: JSON_THROW_ON_ERROR);
    \CloudPrint\WooCommerce\assert_portrait_a4(\CloudPrint\WooCommerce\document_bytes($body['document_base64']));
    $receipt = ['print_job_id' => $job, 'printer_id' => $printer];
    return ['response' => ['code' => 201], 'body' => wp_json_encode($receipt)];
}, 10, 3);

\CloudPrint\WooCommerce\print_order($order, $account, '', null);
$receipt = \CloudPrint\WooCommerce\read_operation($order->get_id());
if (($receipt['job'] ?? '') !== $job || ($installing && $receipt['key'] !== $sent)) {
    WP_CLI::error('Stored receipt missing.');
}
WP_CLI::success("Verified settings and order receipt after $args[0].");
