<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

function operation_name(int $order_id): string
{
    return 'cpwoo_manual_' . $order_id;
}

function read_operation(int $order_id): array
{
    global $wpdb;
    $value = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM $wpdb->options WHERE option_name = %s",
        operation_name($order_id)
    ));
    if ($wpdb->last_error) {
        throw new PrintError('saveJob');
    }
    if ($value === null) {
        return [];
    }

    $operation = json_decode($value, true);
    if (!valid_uuid($operation['key'] ?? null)) {
        throw new PrintError('checkJob');
    }
    if (isset($operation['job'])) {
        if (!valid_uuid($operation['job']) || !is_bool($operation['demo'] ?? null)) {
            throw new PrintError('checkJob');
        }
    } elseif (!valid_uuid($operation['body']['printer_id'] ?? null)
        || !in_array($operation['source'] ?? null, ['cloudprint', 'wpo'], true)
        || !is_string($operation['printer_name'] ?? null)
        || !is_string($operation['account'] ?? null)
        || (isset($operation['first_until']) && !is_int($operation['first_until']))) {
        throw new PrintError('checkJob');
    }
    return $operation;
}

// A unique option per order elects the winning click, including its exact PDF and key.
// Read directly after INSERT IGNORE: the WordPress option cache can still contain a miss.
function reserve_operation(int $order_id, array $operation): array
{
    global $wpdb;
    $result = without_query_errors(static fn() => $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
        operation_name($order_id),
        wp_json_encode($operation)
    )));
    if ($result === false) {
        throw new PrintError('saveJob');
    }

    return read_operation($order_id) ?: throw new PrintError('saveJob');
}

// A late response may only change the exact pending operation it submitted.
function replace_operation(int $order_id, array $pending, ?array $replacement): bool
{
    global $wpdb;
    $where = ['option_name' => operation_name($order_id), 'option_value' => wp_json_encode($pending)];
    $changed = without_query_errors(static fn() => $replacement === null
        ? $wpdb->delete($wpdb->options, $where)
        : $wpdb->update($wpdb->options, ['option_value' => wp_json_encode($replacement)], $where));
    if ($changed === false) {
        throw new PrintError(isset($replacement['job']) ? 'storeReceipt' : 'saveJob');
    }
    return $changed === 1 || read_operation($order_id) === ($replacement ?? []);
}

// Only the first sender can discard a rejected PDF. Clear that right before any replay.
function finish_first_attempt(int $order_id, array $operation, bool $rejected = false): array
{
    $retry = $operation;
    unset($retry['first_until']);
    if (!replace_operation($order_id, $operation, $rejected ? null : $retry)) {
        throw new PrintError('checkJob');
    }
    return $rejected ? [] : $retry;
}

function store_receipt(int $order_id, array $operation, string $job, bool $demo): void
{
    $receipt = ['job' => $job, 'key' => $operation['key'], 'demo' => $demo];
    if (!replace_operation($order_id, $operation, $receipt)) {
        throw new PrintError('checkJob');
    }
}
