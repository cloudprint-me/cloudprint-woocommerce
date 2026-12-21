<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

const UI_VERSION = '0.5.0';

function ui_asset(string $filename): string {
    return plugins_url('assets/'.$filename, __FILE__);
}

function enqueue_ui_style(): void {
    wp_enqueue_style('cpwoo-admin', ui_asset('admin.css'), [], UI_VERSION);
    wp_enqueue_script('cpwoo-language', ui_asset('language.js'), [], UI_VERSION, true);
}

function brand(): void { ?>
    <span class="cpwoo-brand"><img src="<?= esc_url(ui_asset('logo.svg')) ?>" alt="" width="28" height="28">CloudPrint</span>
<?php }

function integration_art(): void { ?>
    <div class="cpwoo-art" aria-hidden="true"><img src="<?= esc_url(ui_asset('connection-printer.svg')) ?>" alt="" width="300" height="192"><span><img src="<?= esc_url(ui_asset('store.svg')) ?>" alt="" width="64" height="64"></span></div>
<?php }

function ui_icon(string $name): void {
    $paths = [
        'printer' => '<path d="M6 9V3h12v6M6 17H4a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v7H6zM17.5 11.5h.5"/>',
        'file' => '<path d="M14 2H6a1 1 0 0 0-1 1v18a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V7zM14 2v6h5M8.5 13h7M8.5 17h5"/>',
        'refresh' => '<path d="M20 6v5h-5M4 18v-5h5"/><path d="M5.2 8a7.5 7.5 0 0 1 12.5-2L20 9M4 15l2.3 3A7.5 7.5 0 0 0 18.8 16"/>',
        'account' => '<circle cx="12" cy="8" r="3.5"/><path d="M4.5 20a7.5 7.5 0 0 1 15 0"/>',
    ];
    echo '<svg class="cpwoo-icon" aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">'.$paths[$name].'</svg>';
}

// admin-post.php has no WordPress admin shell. Keep navigation usable without JavaScript.
function standalone_start(string $title, bool $preview = false): void {
    nocache_headers();
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Content-Type: text/html; charset=utf-8'); ?>
    <!doctype html><html <?= ui_language_attributes() ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?= esc_html(ui_value($title)) ?> · CloudPrint</title><link rel="stylesheet" href="<?= esc_url(add_query_arg('ver', UI_VERSION, ui_asset('admin.css'))) ?>"><script defer src="<?= esc_url(add_query_arg('ver', UI_VERSION, ui_asset('language.js'))) ?>"></script></head>
    <body class="cpwoo-standalone"><main class="cpwoo-ui cpwoo-message <?= $preview ? 'cpwoo-preview' : '' ?>" <?= ui_language_attributes() ?>><header class="cpwoo-message-head"><?php brand(); language_picker(); ?></header><div class="cpwoo-pane"><h1><?= ui_label($title) ?></h1>
<?php }

function standalone_end(): void {
    echo '</div></main></body></html>';
}

function report_error(PrintError $error, ?string $order_url = null): never {
    status_header(400);
    standalone_start('failed'); ?>
    <p role="alert"><?= ui_feedback($error) ?></p>
    <a class="cpwoo-btn cpwoo-primary" href="<?= esc_url($order_url ?? setting_url()) ?>"><?= ui_label($order_url ? 'backOrder' : 'backSettings') ?></a>
    <?php standalone_end();
    exit;
}

function setting_url(): string
{
    return admin_url('admin.php?page=cpwoo');
}

function order_action_url(int $id, string $action): string
{
    return add_query_arg([
        'action' => $action,
        'order_id' => $id,
        '_wpnonce' => wp_create_nonce($action . '_' . $id),
    ], admin_url('admin-post.php'));
}

function request_id(mixed $value): int
{
    return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : 0;
}

function request_text(mixed $value): string
{
    return is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
}

function require_post(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        wp_die(esc_html(ui_value('postOnly')), '', ['response' => 405]);
    }
}

function authorize_settings(string $action): void
{
    if (!current_user_can('manage_woocommerce')) {
        wp_die(esc_html(ui_value('forbidden')), '', ['response' => 403]);
    }
    require_post();
    check_admin_referer($action);
}

function authorized_order(int $id, ?string $action = null): \WC_Order
{
    if (!function_exists('wc_get_order')) {
        wp_die(esc_html(ui_value('activateWoo')), '', ['response' => 503]);
    }
    if (!$id || !current_user_can('edit_shop_order', $id)) {
        wp_die(esc_html(ui_value('forbidden')), '', ['response' => 403]);
    }
    if ($action !== null) {
        check_admin_referer($action . '_' . $id);
    }
    $order = wc_get_order($id);
    if (!$order instanceof \WC_Order || $order->get_type() !== 'shop_order') {
        wp_die(esc_html(ui_value('missingOrder')), '', ['response' => 404]);
    }
    return $order;
}

function return_to_settings(string $result, string $section): never
{
    $id = request_id($_POST['return_order'] ?? null);
    $url = $id && current_user_can('edit_shop_order', $id)
        ? order_action_url($id, 'cpwoo_print_page')
        : setting_url() . '&result=' . $result . '#cpwoo-' . $section;
    wp_safe_redirect($url, 303);
    exit;
}
