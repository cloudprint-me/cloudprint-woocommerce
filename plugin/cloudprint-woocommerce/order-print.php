<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

function order_printer(array $settings, string $requested): array
{
    $printer = $requested !== '' ? $requested : $settings['printer'];
    $printers = account_printers($settings);
    if (!isset($printers[$printer])) {
        throw new PrintError('accountPrinter');
    }
    return [$printer, $printers[$printer]['name']];
}

function check_pending_order(array $operation, array $settings, int $id): void
{
    if (!$operation || isset($operation['job'])) {
        return;
    }
    if ($operation['account'] !== identity($settings)) {
        throw new PrintError('otherAccount');
    }
    if (($operation['body']['document_filename'] ?? '') !== 'packing-slip-' . $id . '.pdf') {
        throw new PrintError('checkJob');
    }
    if ($operation['source'] === 'wpo') {
        shop_document($id);
    }
}

function prepare_order_print(\WC_Order $order, array $config, string $requested, ?string $preview): array
{
    [$printer, $name] = order_printer($config, $requested);
    $id = $order->get_id();
    $document = $preview !== null ? preview_document($id, $preview) : packing_slip($order);
    require_current_account($config);
    return [
        'key' => wp_generate_uuid4(),
        'first_until' => time() + 2 * MINUTE_IN_SECONDS,
        'account' => identity($config),
        'source' => $document['source'],
        'printer_name' => $name,
        'body' => print_body($printer, base64_encode($document['bytes']), 'packing-slip-' . $id . '.pdf'),
    ];
}

function print_order(\WC_Order $order, array $config, string $requested, ?string $preview): void
{
    $id = $order->get_id();
    $operation = read_operation($id);
    if (isset($operation['job'])) {
        return;
    }
    if (!$config['id']) {
        throw new PrintError('connectPrinter');
    }
    $prepared = null;
    if (!$operation) {
        $prepared = prepare_order_print($order, $config, $requested, $preview);
        $operation = reserve_operation($id, $prepared);
        // A concurrent request may have completed before our INSERT.
        if (isset($operation['job'])) {
            return;
        }
    }
    check_pending_order($operation, $config, $id);
    if ($operation !== $prepared && isset($operation['first_until'])) {
        if ($operation['first_until'] > time()) {
            throw new PrintError('retry');
        }
        // A PHP worker may have died after sending the PDF but before storing its receipt.
        $operation = finish_first_attempt($id, $operation);
    }
    if ($requested !== '' && $operation['body']['printer_id'] !== $requested) {
        throw new PrintError('retryOriginal');
    }
    document_bytes($operation['body']['document_base64'] ?? null);
    try {
        $job = send_slip($config, $operation);
    } catch (PrintError $error) {
        if (isset($operation['first_until'])) {
            finish_first_attempt($id, $operation, $error instanceof DocumentRejected);
        }
        throw $error;
    }
    store_receipt($id, $operation, $job, (bool) $config['demo']);
}

function handle_print(): never
{
    require_post();
    $order = authorized_order(request_id($_POST['order_id'] ?? null), 'cpwoo_print');
    try {
        print_order(
            $order,
            settings(),
            request_text($_POST['job_printer'] ?? null),
            isset($_POST['preview']) ? request_text($_POST['preview']) : null
        );
    } catch (PrintError $error) {
        report_error($error, $order->get_edit_order_url());
    }
    wp_safe_redirect($order->get_edit_order_url(), 303);
    exit;
}

function handle_print_page(): void
{
    $order = authorized_order(request_id($_GET['order_id'] ?? null), 'cpwoo_print_page');
    $id = $order->get_id();
    try {
        $op = read_operation($id);
        check_pending_order($op, settings(), $id);
        $document = isset($op['body'])
            ? ['source' => $op['source'], 'bytes' => document_bytes($op['body']['document_base64'] ?? null)]
            : packing_slip($order);
        $token = save_preview($id, $document['bytes'], $document['source']);
        render_print_page($id, $token, isset($op['body']), $document['source']);
    } catch (PrintError $error) {
        report_error($error, current_user_can('manage_woocommerce') ? null : $order->get_edit_order_url());
    }
}

function handle_preview(): void
{
    $order = authorized_order(request_id($_GET['order_id'] ?? null), 'cpwoo_preview');
    try {
        $document = preview_document($order->get_id(), request_text($_GET['preview'] ?? null));
        send_pdf_response($document['bytes'], $order->get_id());
    } catch (PrintError $error) {
        report_error($error, current_user_can('manage_woocommerce') ? null : $order->get_edit_order_url());
    }
}
