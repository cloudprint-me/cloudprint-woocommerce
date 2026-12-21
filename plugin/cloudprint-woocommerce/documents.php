<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

function preview_key(int $id, string $token): string
{
    $scope = [get_current_user_id(), wp_get_session_token(), $id, identity(settings()), $token];
    return 'cpwoo_view_' . hash('sha256', implode('/', $scope));
}

function save_preview(int $id, string $bytes, string $source): string
{
    $token = wp_generate_uuid4();
    $document = ['source' => $source, 'pdf' => base64_encode($bytes)];
    $key = preview_key($id, $token);
    if (!without_query_errors(static fn() => set_transient($key, $document, 30 * MINUTE_IN_SECONDS))) {
        throw new PrintError('previewExpired');
    }
    return $token;
}

function preview_document(int $id, string $token): array
{
    $document = wp_is_uuid($token) ? get_transient(preview_key($id, $token)) : false;
    if (!is_array($document) || !in_array($document['source'] ?? null, ['cloudprint', 'wpo'], true)) {
        throw new PrintError('previewExpired');
    }
    if ($document['source'] === 'wpo') {
        shop_document($id);
    }
    return ['bytes' => document_bytes($document['pdf'] ?? null), 'source' => $document['source']];
}

function document_bytes(mixed $encoded): string
{
    $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
    if (!$bytes || !str_starts_with($bytes, '%PDF-')) {
        throw new PrintError('previewExpired');
    }
    return $bytes;
}

function send_pdf_response(string $pdf, int $id): void
{
    nocache_headers();
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="packing-slip-' . $id . '.pdf"');
    echo $pdf;
}

function test_print(array $config, string $key, string $language): array
{
    if (!$config['id'] || !wp_is_uuid($key)) {
        throw new PrintError('connect');
    }
    $printer = account_printers($config)[$config['printer']] ?? null;
    if (!$printer) {
        throw new PrintError('firstSave');
    }
    $sample = sample_pdf($language);
    $job = send_slip($config, [
        'key' => $key,
        'body' => print_body($config['printer'], $sample, 'cloudprint-test-a4.pdf'),
    ]);
    return ['job' => $job, 'link' => $config['id'], 'name' => $printer['name']];
}

function sample_pdf(string $language): string
{
    if (!isset(\CPConnector\UI\LANGUAGES[$language])) {
        throw new PrintError('checkSettings');
    }
    $cache = 'cpwoo_sample_pdf_' . $language;
    $document = get_option($cache);
    if (!$document) {
        $title = esc_html(ui_catalog($language)['testPage']);
        $pdf = render_a4('<h1>' . $title . '</h1><p>WooCommerce · A4 · 210 × 297 mm</p>', $language);
        add_option($cache, base64_encode($pdf), '', false);
        $document = get_option($cache);
    }
    document_bytes($document);
    return $document;
}
