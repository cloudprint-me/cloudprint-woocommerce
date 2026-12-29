<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

function pending_key(): string
{
    return 'cpwoo_flow_' . hash('sha256', get_current_user_id() . '/' . wp_get_session_token());
}

function begin_connection(): string
{
    $previous = settings();
    $route = connection_route($previous['id'] ? $previous : null);
    $pending = ['secret' => bin2hex(random_bytes(32)), 'route' => $route, 'previous' => $previous['id']];
    $flow = connector_call('/flows', $pending, [
        'platform' => 'woocommerce',
        'store' => (string) get_current_blog_id(),
        ...(direct_connection() ? ['origin' => preg_replace('~^(https?://[^/]+).*~', '$1', admin_url())]
            : ['return' => setting_url()]),
        'route' => provider_route($route),
    ]);
    if (!is_string($flow['id'] ?? null) || !preg_match('/^[a-f0-9]{48}$/D', $flow['id'])) {
        throw new PrintError('reconnect');
    }
    $pending['id'] = $flow['id'];
    if (!without_query_errors(static fn() => set_transient(pending_key(), $pending, 10 * MINUTE_IN_SECONDS))) {
        throw new PrintError('storeSave');
    }
    return $flow['id'];
}

function handle_connect(): void
{
    authorize_settings('cpwoo_connect');
    try {
        $url = connection_route()['public'] . '/authorize';
        $id = begin_connection();
    } catch (PrintError $error) {
        report_error($error);
    }
    $locale = \CPConnector\UI\supported_language($_COOKIE[\CPConnector\UI\LANGUAGE_COOKIE] ?? null)
        ?? (string) get_user_meta(get_current_user_id(), 'locale', true);
    standalone_start('login'); ?>
    <form method="post" action="<?= esc_url($url) ?>">
        <input type="hidden" name="id" value="<?= esc_attr($id) ?>">
        <input type="hidden" name="profile_locale" value="<?= esc_attr($locale) ?>">
        <button class="cpwoo-btn cpwoo-primary"><?= ui_label('continue') ?></button>
    </form>
    <script>document.forms[0].submit()</script>
    <?php standalone_end();
}

function close_link(array $link): void
{
    $result = connector_call('/flows/' . $link['id'] . '/disconnect', $link);
    if (($result['ok'] ?? null) !== true) {
        throw new PrintError('unexpected');
    }
    delete_transient('cpwoo_token_' . $link['id']);
}

// Another tab can start or cancel a flow while /claim is in flight.
function still_pending(string $key, string $id): bool
{
    if (wp_using_ext_object_cache()) {
        $current = wp_cache_get($key, 'transient', true);
    } else {
        wp_cache_delete('_transient_' . $key, 'options');
        wp_cache_delete('_transient_timeout_' . $key, 'options');
        $current = get_transient($key);
    }
    return ($current['id'] ?? null) === $id;
}

function finish_connection(): string
{
    $key = pending_key();
    $flow = get_transient($key);
    if (!$flow) {
        return '';
    }
    try {
        $reply = connector_call('/flows/' . $flow['id'] . '/claim', $flow);
    } catch (PrintError $error) {
        if (in_array($error->getCode(), [403, 410], true) && still_pending($key, $flow['id'])) {
            delete_transient($key);
        }
        throw $error;
    }
    $status = $reply['status'] ?? '';
    if (in_array($status, ['pending', 'consent', 'verifying'], true)) {
        return '';
    }
    $pending = still_pending($key, $flow['id']);
    [$old] = stored_account();
    if (!$pending) {
        if ($status === 'connected' && $old['id'] !== $flow['id']) {
            close_link($flow);
        }
        return '';
    }
    if ($status === 'cancelled') {
        delete_transient($key);
        return 'cancelled';
    }
    if ($status !== 'connected' || !is_string($reply['account'] ?? null) || trim($reply['account']) === ''
        || ($reply['route'] ?? null) !== provider_route($flow['route']) || !is_string($reply['name'] ?? '')) {
        delete_transient($key);
        throw new PrintError('reconnect');
    }
    if ($old['id'] === $flow['id']) {
        delete_transient($key);
        return '';
    }
    $wrong_mode = ($reply['demo'] ?? null) !== (getenv('CPWOO_MODE') === 'demo');
    if ($wrong_mode || $old['id'] !== $flow['previous']) {
        delete_transient($key);
        close_link($flow);
        throw new PrintError($wrong_mode ? 'mismatchedMode' : 'reconnect');
    }
    $new = [
        'id' => $flow['id'],
        'secret' => $flow['secret'],
        'route' => $flow['route'],
        'account' => $reply['account'],
        'name' => ($reply['name'] ?? '') ?: 'CloudPrint',
        'demo' => $reply['demo'],
        'printer' => '',
    ];
    if (identity($old) === identity($new)) {
        $new['printer'] = $old['printer'];
    }
    save_settings($old, $new);
    delete_transient($key);
    if ($old['id']) {
        close_link($old);
    }
    return 'connected';
}

function handle_disconnect(): never
{
    $old = settings();
    authorize_settings('cpwoo_disconnect' . $old['id']);
    try {
        if ($old['id'] && $old['route'] === []) {
            // Without a verified destination the store can only forget its local credentials.
            delete_transient('cpwoo_token_' . $old['id']);
        } elseif ($old['id']) {
            close_link($old);
        }
        save_settings($old, null);
        delete_transient(pending_key());
        wp_safe_redirect(setting_url() . '&result=disconnected', 303);
        exit;
    } catch (PrintError $error) {
        report_error($error);
    }
}
