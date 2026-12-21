<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

function wpo_slip_enabled(): bool {
    if (!function_exists('wcpdf_get_document')) return false;
    try {
        $document = wcpdf_get_document('packing-slip', null);
        return $document && $document->is_enabled();
    } catch (\Throwable $error) {
        return false;
    }
}

// WP Overnight filters can restrict or replace a document for a particular order.
// Recheck access even when we already have PDF bytes for a preview or a retry.
function shop_document(\WC_Order|int $order): object
{
    if (!function_exists('wcpdf_get_document')) {
        throw new PrintError('providerUnavailable');
    }
    if (is_callable([\WPO\IPS\Admin::class, 'user_can_manage_document'])
        && !\WPO\IPS\Admin::user_can_manage_document('packing-slip')) {
        throw new PrintError('forbidden');
    }

    try {
        $order = is_int($order) ? wc_get_order($order) : $order;
        // WP Overnight can redirect order IDs through filters. Defer init/save until ownership is verified.
        $document = wcpdf_get_document('packing-slip', $order, false);
        if ($document && $document->get_type() === 'packing-slip' && $document->is_allowed()
            && ($document->order ?? null) instanceof \WC_Order
            && $document->order->get_id() === $order->get_id()) {
            return $document;
        }
    } catch (\Throwable) {
        throw new PrintError('providerUnavailable');
    }
    throw new PrintError('providerUnavailable');
}

function shop_slip(\WC_Order $order, bool $initialize = false): string
{
    $document = shop_document($order);
    try {
        if (!$document->exists()) {
            if ($initialize) {
                $document->init();
                $document->save();
            } else {
                $document->set_date(current_time('timestamp', true));
            }
        }
        $bytes = $document->get_pdf();
        if (!is_string($bytes) || !str_starts_with($bytes, '%PDF-')) {
            throw new PrintError('providerUnavailable');
        }
        assert_portrait_a4($bytes);
        return $bytes;
    } catch (PrintError $error) {
        throw $error;
    } catch (\Throwable) {
        throw new PrintError('providerUnavailable');
    }
}

// Inspect all pages, including rotation, without rewriting the original file.
function assert_portrait_a4(string $bytes): void
{
    require_once __DIR__ . '/vendor/autoload.php';
    $stream = \setasign\Fpdi\PdfParser\StreamReader::createByString($bytes);
    $reader = new \setasign\Fpdi\PdfReader\PdfReader(new \setasign\Fpdi\PdfParser\PdfParser($stream));
    $pages = $reader->getPageCount();
    if (!$pages) {
        throw new PrintError('providerUnavailable');
    }
    for ($i = 1; $i <= $pages; $i++) {
        [$width, $height] = $reader->getPage($i)->getWidthAndHeight();
        if (abs($width - 595.28) > 3 || abs($height - 841.89) > 3) {
            throw new PrintError('providerPaper');
        }
    }
}
