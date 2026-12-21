<?php
declare(strict_types=1);

namespace Carro\CloudPrintWoo;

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

function connector_url(bool $browser = false): string
{
    $public = defined('CPWOO_CONNECTOR_PUBLIC') ? CPWOO_CONNECTOR_PUBLIC : getenv('CPWOO_CONNECTOR_PUBLIC');
    $internal = defined('CPWOO_CONNECTOR_API') ? CPWOO_CONNECTOR_API : getenv('CPWOO_CONNECTOR_API');
    $url = $browser ? $public : ($internal ?: $public);
    $parts = is_string($url) ? wp_parse_url($url) : false;
    $schemes = getenv('CPWOO_MODE') === 'demo' ? ['https', 'http'] : ['https'];
    if (empty($parts['host']) || !in_array($parts['scheme'] ?? '', $schemes, true)
        || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
        throw new PrintError('missingService');
    }
    return rtrim($url, '/');
}

function connector_call(string $path, string $secret, array $data = []): array
{
    return api_request(connector_url() . $path, [
        'headers' => ['Authorization' => 'Bearer ' . $secret, 'Content-Type' => 'application/json'],
        'body' => wp_json_encode($data),
    ]);
}
