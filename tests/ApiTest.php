<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ApiTest extends TestCase
{
    protected function setUp(): void
    {
        delete_option('cpwoo_account');
        delete_option('cpwoo_slip_layout');
    }

    public function testInvalidPrinterCannotReachTheTemplate(): void
    {
        $config = with_defaults(['route' => connection_route(), 'id' => str_repeat('a', 48), 'account' => 'shop', 'secret' => 'test']);
        set_transient('cpwoo_token_' . $config['id'], 'test-token', 60);
        $reply = static fn() => [
            'response' => ['code' => 200],
            'body' => wp_json_encode([
                'printers' => [['printer_id' => wp_generate_uuid4(), 'name' => ['invalid']]],
                'next_cursor' => null,
            ]),
        ];
        add_filter('pre_http_request', $reply);
        try {
            $this->expectExceptionMessage('printerList');
            account_printers($config);
        } finally {
            remove_filter('pre_http_request', $reply);
        }
    }

    public static function invalidReceipts(): array
    {
        $job = '019efa54-0b20-710a-8105-f71d5fadea88';
        return [
            'invalid job' => [['print_job_id' => 'not-a-job-id', 'printer_id' => self::PRINTER]],
            'missing printer' => [['print_job_id' => $job]],
            'another printer' => [['print_job_id' => $job, 'printer_id' => '875f63cf-4292-40c5-97e6-8898fa2cd662']],
        ];
    }

    private const PRINTER = '5a318774-5ade-467d-8be3-8193158e38bc';

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidReceipts')]
    public function testMalformedReceiptMustNotCompleteTheOrder(array $receipt): void
    {
        $order = wc_get_order((int) get_option('cpwoo_demo_order_id'));
        $id = $order->get_id();
        delete_option(operation_name($id));
        $config = with_defaults(['route' => connection_route(), 'id' => str_repeat('a', 48), 'account' => 'shop', 'secret' => 'test']);
        set_transient('cpwoo_token_' . $config['id'], 'test-token', 60);
        update_option('cpwoo_account', $config);
        $operation = reserve_operation($id, [
            'key' => wp_generate_uuid4(),
            'account' => identity($config),
            'source' => 'cloudprint',
            'printer_name' => 'Warehouse',
            'body' => print_body(self::PRINTER, base64_encode(packing_slip($order)['bytes']), "packing-slip-$id.pdf"),
        ]);
        $reply = static fn() => [
            'response' => ['code' => 201],
            'body' => wp_json_encode($receipt),
        ];
        add_filter('pre_http_request', $reply);
        try {
            print_order($order, $config, '', null);
            self::fail('Invalid receipt marked the order complete');
        } catch (PrintError $error) {
            $this->assertSame('jobReceipt', $error->getMessage());
            $this->assertSame($operation, read_operation($id));
        } finally {
            remove_filter('pre_http_request', $reply);
        }
    }

    public function testSwitchingAccountsInvalidatesPreview(): void
    {
        $id = (int) get_option('cpwoo_demo_order_id');
        update_option('cpwoo_account', ['id' => str_repeat('a', 48), 'account' => 'shop', 'secret' => 'test']);
        $token = save_preview($id, '%PDF-test', 'cloudprint');
        $this->assertSame('%PDF-test', preview_document($id, $token)['bytes']);
        update_option('cpwoo_account', ['id' => str_repeat('b', 48), 'account' => 'other']);
        $this->expectException(RuntimeException::class);
        preview_document($id, $token);
    }

    public function testUnrelatedWordPressRequestDoesNotLoadPdfCode(): void
    {
        $dir = realpath(__DIR__ . '/../plugin/cloudprint-woocommerce');
        $files = array_filter(CPWOO_BOOT_FILES, static fn($path) => str_starts_with($path, $dir . '/'));
        $this->assertSame([$dir . '/cloudprint-woocommerce.php'], array_values($files));
    }
    public function testNetworkFailureKeepsPrinterControlsDisabled(): void
    {
        $id = str_repeat('f', 48);
        set_transient('cpwoo_token_' . $id, 'token', 60);
        update_option('cpwoo_account', ['route' => connection_route(), 'id' => $id, 'account' => 'shop', 'secret' => 'test']);
        ob_start();
        try {
            printer_controls(settings(), []);
            $html = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $this->assertStringContainsString('data-cpwoo-text="network"', $html);
        $this->assertStringContainsString('disabled', $html);
        $this->assertStringNotContainsString('Network disabled', $html);
    }
}
