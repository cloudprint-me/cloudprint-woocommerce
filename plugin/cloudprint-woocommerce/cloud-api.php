<?php
declare(strict_types=1);

namespace Carro\CloudPrintWoo;

defined('ABSPATH') || exit;

const JOB_PATH = '/api/v1/print-jobs/from-base64';

function account_token(array $settings): string
{
    if (!$settings['id'] || !$settings['secret'] || !$settings['account']) {
        throw new PrintError('connectPrinter');
    }
    $cache = 'cpwoo_token_' . $settings['id'];
    $cached = get_transient($cache);
    if ($cached !== false) {
        return checked_token($cached);
    }
    $issued = connector_call('/flows/' . $settings['id'] . '/token', $settings['secret']);
    $token = checked_token($issued['token'] ?? null);
    if (is_int($issued['ttl'] ?? null) && $issued['ttl'] > 30) {
        without_query_errors(static fn() => set_transient($cache, $token, $issued['ttl'] - 30));
    }
    return $token;
}

function checked_token(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^[!-~]+$/D', $value)) {
        throw new PrintError('token');
    }
    return $value;
}

function print_request(array $settings, string $path, array $args): array
{
    if ((bool) $settings['demo'] !== (getenv('CPWOO_MODE') === 'demo')) {
        throw new PrintError('mismatchedMode');
    }
    $host = $settings['demo'] ? 'http://demo-cloudprint:8190' : match ($settings['region']) {
        'by' => 'https://public-api.cloudprint.by',
        'me' => 'https://public-api.cloudprint.me',
        default => throw new PrintError('selectRegion'),
    };

    // Refresh once on an expired installation token. Never change the payload or key.
    for ($attempt = 0; ; ++$attempt) {
        $args['headers']['Authorization'] = 'Bearer ' . account_token($settings);
        if ($path === JOB_PATH) {
            require_current_account($settings);
        }
        try {
            return api_request($host . $path, $args, $path === JOB_PATH ? 201 : 200);
        } catch (PrintError $error) {
            // Only the job POST can reject the document. Token failures occur outside this try.
            if ($path === JOB_PATH && in_array($error->getCode(), [400, 413, 415, 422], true)) {
                throw new DocumentRejected($error->getMessage(), $error->getCode(), $error);
            }
            if ($error->getCode() !== 401) {
                throw $error;
            }
            delete_transient('cpwoo_token_' . $settings['id']);
            if ($attempt > 0) {
                throw $error;
            }
        }
    }
}

function valid_uuid(mixed $value): bool
{
    return is_string($value) && strlen($value) === 36 && wp_is_uuid(strtolower($value));
}

function send_slip(array $settings, array $operation): string
{
    $job = print_request($settings, JOB_PATH, [
        'headers' => [
            'Content-Type' => 'application/json',
            'Idempotency-Key' => $operation['key'],
        ],
        'body' => wp_json_encode($operation['body']),
    ]);
    if (!valid_uuid($job['print_job_id'] ?? null) || !valid_uuid($job['printer_id'] ?? null)
        || strcasecmp($job['printer_id'], $operation['body']['printer_id']) !== 0) {
        throw new PrintError('jobReceipt');
    }
    return $job['print_job_id'];
}

function account_printers(array $settings): array
{
    $printers = [];
    $cursor = null;
    $seen = [];
    do {
        $path = '/api/v1/printers?limit=100' . ($cursor !== null ? '&cursor=' . rawurlencode($cursor) : '');
        $page = print_request($settings, $path, ['method' => 'GET']);
        if (!is_array($page['printers'] ?? null) || !array_is_list($page['printers'])
            || !array_key_exists('next_cursor', $page)) {
            throw new PrintError('printerList');
        }
        foreach ($page['printers'] as $item) {
            if (!valid_uuid($item['printer_id'] ?? null) || !is_string($item['name'] ?? null)
                || trim($item['name']) === '') {
                throw new PrintError('printerList');
            }
            foreach (['status', 'agent_name', 'agent_hostname'] as $field) {
                if (isset($item[$field]) && !is_string($item[$field])) {
                    throw new PrintError('printerList');
                }
            }
            $printers[$item['printer_id']] = $item;
        }
        $cursor = $page['next_cursor'];
        if ($cursor === null) {
            return $printers;
        }
        if (!is_string($cursor) || $cursor === '' || isset($seen[$cursor])) {
            throw new PrintError('printerList');
        }
        $seen[$cursor] = true;
    } while (true);
}

function print_body(string $printer, string $base64, string $filename): array
{
    return [
        'printer_id' => $printer,
        'document_base64' => $base64,
        'document_format' => 'pdf',
        'document_filename' => $filename,
        'intent' => 'packing_slip',
        'copies' => 1,
        'orientation' => 'portrait',
        'media_width_mm' => 210,
        'media_height_mm' => 297,
    ];
}
