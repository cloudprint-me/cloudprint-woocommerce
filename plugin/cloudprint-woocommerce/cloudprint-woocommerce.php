<?php
/**
 * Plugin Name: CloudPrint
 * Plugin URI: https://github.com/cloudprint-me/cloudprint-woocommerce
 * Description: Preview and print A4 packing slips from WooCommerce orders.
 * Author: CloudPrint
 * Author URI: https://cloudprint.me/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Version: 0.5.0
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 *
 * @copyright 2026 CAR SOLUTIONS NETWORK SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ
 * @license GPL-2.0-or-later
 */
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

if (!is_admin()) {
    return;
}

function load_admin(): void
{
    require_once __DIR__ . '/language.php';
    require_once __DIR__ . '/admin-ui.php';
    require_once __DIR__ . '/http.php';
    require_once __DIR__ . '/account.php';
    require_once __DIR__ . '/cloud-api.php';
    require_once __DIR__ . '/slip-layout.php';
    require_once __DIR__ . '/documents.php';
    require_once __DIR__ . '/packing-slip.php';
    require_once __DIR__ . '/wp-overnight.php';
}

function load_orders(): void
{
    load_admin();
    require_once __DIR__ . '/order-store.php';
    require_once __DIR__ . '/order-print.php';
    require_once __DIR__ . '/order-ui.php';
}

function load_settings(): void
{
    load_admin();
    require_once __DIR__ . '/connection.php';
    require_once __DIR__ . '/settings.php';
    require_once __DIR__ . '/slip-editor.php';
}

add_action('admin_menu', static function (): void {
    $hook = add_submenu_page('woocommerce', 'CloudPrint', 'CloudPrint', 'manage_woocommerce', 'cpwoo',
        static function (): void {
            load_settings();
            settings_screen();
        }
    );
    if ($hook) {
        add_action('admin_print_styles-' . $hook, static function (): void {
            require_once __DIR__ . '/admin-ui.php';
            enqueue_ui_style();
            wp_enqueue_script('cpwoo-layout', ui_asset('slip-editor.js'), [], UI_VERSION, true);
        });
    }
});

add_action('admin_enqueue_scripts', static function (string $hook): void {
    $screen = get_current_screen();
    $classic = $screen && $screen->id === 'shop_order' && in_array($hook, ['post.php', 'post-new.php'], true);
    $hpos = $screen && $screen->id === 'woocommerce_page_wc-orders' && in_array($_GET['action'] ?? '', ['edit', 'new'], true);
    if ($classic || $hpos) {
        require_once __DIR__ . '/admin-ui.php';
        enqueue_ui_style();
    }
});

add_action('add_meta_boxes', static function (): void {
    foreach (['shop_order', 'woocommerce_page_wc-orders'] as $screen) {
        add_meta_box('cpwoo-slip', 'CloudPrint', __NAMESPACE__ . '\\order_box', $screen, 'side', 'high');
    }
});

function order_box($record): void
{
    load_orders();
    render_order_box($record);
}

function register_post_actions(array $actions, callable $load): void
{
    foreach ($actions as $action) {
        add_action('admin_post_cpwoo_' . $action, static function () use ($load, $action): never {
            $load();
            $handler = __NAMESPACE__ . '\\handle_' . $action;
            $handler();
            // The response is complete. Never append WordPress or another plugin's output to a PDF.
            exit;
        });
    }
}

register_post_actions(['print_page', 'preview', 'print'], load_orders(...));
register_post_actions(['connect', 'disconnect', 'save', 'test', 'set_language', 'layout'], load_settings(...));
