<?php
declare(strict_types=1);

namespace Carro\CloudPrintWoo;

defined('ABSPATH') || exit;

function with_defaults(array $value): array
{
    return $value + [
        'region' => 'by',
        'secret' => '',
        'printer' => '',
        'id' => '',
        'account' => '',
        'name' => '',
        'demo' => false,
    ];
}

function settings(): array
{
    return with_defaults((array) get_option('cpwoo_account', []));
}

// Keep SQL containing credentials or document bytes out of WordPress database error logs.
function without_query_errors(callable $write): mixed
{
    global $wpdb;
    $previous = $wpdb->suppress_errors();
    try {
        return $write();
    } finally {
        $wpdb->suppress_errors($previous);
    }
}

// The in-request option cache can still contain a previous link after a slow HTTP request.
function stored_account(): array
{
    global $wpdb;
    $raw = $wpdb->get_var("SELECT option_value FROM $wpdb->options WHERE option_name = 'cpwoo_account'");
    if ($wpdb->last_error) {
        throw new PrintError('storeSave');
    }
    return [with_defaults($raw === null ? [] : (array) maybe_unserialize($raw)), $raw];
}

function require_current_account(array $expected): void
{
    [$current] = stored_account();
    if ($current['id'] !== $expected['id'] || identity($current) !== identity($expected)
        || $current['secret'] !== $expected['secret']) {
        throw new PrintError('stale');
    }
}

// A slow printer lookup or callback must not restore a link another manager has replaced.
function save_settings(array $previous, ?array $next): void
{
    global $wpdb;
    $name = 'cpwoo_account';
    [$current, $raw] = stored_account();
    if ($next !== null && $current == with_defaults($next)) {
        return;
    }
    $disconnecting = $next === null && $previous['id'] && $current['id'] === $previous['id'];
    if ($current != $previous && !$disconnecting) {
        throw new PrintError('stale');
    }
    if ($next === null && $raw === null) {
        return;
    }

    $where = ['option_name' => $name, 'option_value' => $raw];
    $changed = without_query_errors(static fn() => match (true) {
        $next === null => $wpdb->delete($wpdb->options, $where),
        $raw === null => $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            maybe_serialize($next)
        )),
        default => $wpdb->update($wpdb->options, ['option_value' => maybe_serialize($next)], $where),
    });
    if ($changed !== 1) {
        throw new PrintError('storeSave');
    }

    wp_cache_delete($name, 'options');
    wp_cache_delete('notoptions', 'options');
    wp_cache_delete('alloptions', 'options');
}

function identity(array $settings): string
{
    return hash('sha256', implode('/', [
        $settings['demo'] ? 'demo' : 'live',
        $settings['region'],
        $settings['account'],
    ]));
}
