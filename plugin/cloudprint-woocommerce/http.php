<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

// Only catalog keys reach the UI. HTTP errors and response bodies can contain secrets.
class PrintError extends \RuntimeException
{
}

final class DocumentRejected extends PrintError
{
}

function api_request(string $url, array $args, int $expectedStatus = 200): array
{
    $response = wp_remote_request($url, [
        'timeout' => 25,
        'redirection' => 0,
        'limit_response_size' => 2 * MB_IN_BYTES,
    ] + $args + ['method' => 'POST']);
    if (is_wp_error($response)) {
        throw new PrintError('network');
    }

    $status = (int) wp_remote_retrieve_response_code($response);
    if ($status < 200 || $status >= 300) {
        throw new PrintError(match ($status) {
            400 => 'checkSettings',
            401, 410 => 'reconnect',
            403 => 'consentRequired',
            404 => 'refreshPrinters',
            409 => 'checkJob',
            422 => 'checkPaper',
            default => 'retry',
        }, $status);
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);
    if ($status !== $expectedStatus || !is_array($data)) {
        throw new PrintError('unexpected');
    }
    return $data;
}

function cloudprint_origin(string $setting, string $default): string
{
    $url = defined($setting) ? constant($setting) : getenv($setting);
    if ($url === false && !defined($setting)) {
        return $default;
    }
    if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)
        || !preg_match('~^https://(?:[a-z0-9.-]+|\[[0-9a-f:.]+\])(?::[1-9][0-9]{0,4})?/?$~iD', $url)) {
        throw new PrintError('checkSettings');
    }
    return preg_replace('~:443$~', '', strtolower(rtrim($url, '/')));
}

function direct_connection(): bool
{
    return !defined('CPWOO_CONNECTOR_PUBLIC') && getenv('CPWOO_CONNECTOR_PUBLIC') === false
        && !defined('CPWOO_CONNECTOR_API') && getenv('CPWOO_CONNECTOR_API') === false;
}

function connector_url(bool $browser = false): string
{
    if (direct_connection()) {
        if (getenv('CPWOO_MODE') === 'demo') {
            return $browser ? 'http://localhost:28481/account-api/v1/stores' : 'http://demo-cloudprint:8080/developer-api/v1/stores';
        }
        return $browser
            ? cloudprint_origin('CPWOO_ACCOUNT_URL', 'https://my.cloudprint.me') . '/account-api/v1/stores'
            : cloudprint_origin('CPWOO_API_URL', 'https://public-api.cloudprint.me') . '/developer-api/v1/stores';
    }
    $public = defined('CPWOO_CONNECTOR_PUBLIC') ? CPWOO_CONNECTOR_PUBLIC : getenv('CPWOO_CONNECTOR_PUBLIC');
    $internal = defined('CPWOO_CONNECTOR_API') ? CPWOO_CONNECTOR_API : getenv('CPWOO_CONNECTOR_API');
    $url = $browser ? $public : ($internal ?: $public);
    $parts = is_string($url) ? wp_parse_url($url) : false;
    $schemes = getenv('CPWOO_MODE') === 'demo' ? ['https', 'http'] : ['https'];
    if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL) || empty($parts['host'])
        || !in_array($parts['scheme'] ?? '', $schemes, true)
        || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
        throw new PrintError('missingService');
    }
    return rtrim($url, '/');
}

// Only server configuration can supply destinations. Stored links may only confirm them.
function connection_route(?array $link = null): array
{
    $demo = getenv('CPWOO_MODE') === 'demo';
    $direct = $demo && direct_connection();
    $route = [
        'api' => $demo ? ($direct ? 'http://demo-cloudprint:8080' : 'http://demo-cloudprint:8190') : cloudprint_origin('CPWOO_API_URL', 'https://public-api.cloudprint.me'),
        'account' => $demo ? ($direct ? 'http://localhost:28481' : 'http://127.0.0.1:8190') : cloudprint_origin('CPWOO_ACCOUNT_URL', 'https://my.cloudprint.me'),
        'connector' => connector_url(),
        'public' => connector_url(true),
    ];
    if ($link !== null && ($link['route'] ?? null) !== $route) {
        throw new PrintError('checkSettings');
    }
    return $route;
}

function provider_route(array $route): string
{
    return hash('sha256', $route['api'] . "\n" . $route['account']);
}

function connector_call(string $path, array $link, array $data = []): array
{
    return api_request(connection_route($link)['connector'] . $path, [
        'headers' => ['Authorization' => 'Bearer ' . $link['secret'], 'Content-Type' => 'application/json'],
        'body' => wp_json_encode($data),
    ]);
}
