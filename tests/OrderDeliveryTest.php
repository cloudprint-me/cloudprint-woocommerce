<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WC_Order;

final class OrderDeliveryTest extends TestCase
{
    private WC_Order $order;
    private array $config;
    private array $posts = [];
    private array $responses = [];

    protected function setUp(): void
    {
        $this->order = wc_get_order((int) get_option('cpwoo_demo_order_id'));
        delete_option(operation_name($this->order->get_id()));
        delete_option('cpwoo_slip_layout');
        $this->config = with_defaults([
            'route' => connection_route(),
            'id' => str_repeat('e', 48),
            'account' => 'store',
            'secret' => 'test',
            'printer' => wp_generate_uuid4(),
        ]);
        update_option('cpwoo_account', $this->config);
        set_transient('cpwoo_token_' . $this->config['id'], 'fixture-token', 300);
        add_filter('pre_http_request', [$this, 'http'], 10, 3);
    }

    protected function tearDown(): void
    {
        remove_filter('pre_http_request', [$this, 'http']);
        delete_transient('cpwoo_token_' . $this->config['id']);
    }

    public function http(mixed $previous, array $request, string $url): array|\WP_Error
    {
        if (str_ends_with($url, '/printers?limit=100')) {
            return ['response' => ['code' => 200], 'body' => wp_json_encode([
                'printers' => [['printer_id' => $this->config['printer'], 'name' => 'Warehouse']],
                'next_cursor' => null,
            ])];
        }
        if (str_ends_with($url, '/token')) {
            return ['response' => ['code' => 422], 'body' => '{}'];
        }

        self::assertSame('https://public-api.cloudprint.me/api/v1/print-jobs/from-base64', $url);
        self::assertSame('Bearer fixture-token', $request['headers']['Authorization']);
        self::assertTrue(wp_is_uuid($request['headers']['Idempotency-Key']));
        self::assertSame('POST', $request['method']);
        $this->posts[] = [$request['headers']['Idempotency-Key'], $request['body']];
        self::assertNotEmpty($this->responses, 'Unexpected additional POST');
        $response = array_shift($this->responses);
        $code = is_callable($response) ? $response() : $response;
        if ($code === 0) {
            return new \WP_Error('fixture', 'Response lost');
        }
        $receipt = ['print_job_id' => wp_generate_uuid4(), 'printer_id' => $this->config['printer']];
        return ['response' => ['code' => $code], 'body' => in_array($code, [201, 202], true) ? wp_json_encode($receipt) : '{}'];
    }

    private function failedPrint(int $status, ?string $preview = null): void
    {
        try {
            print_order($this->order, $this->config, '', $preview);
            self::fail('Expected print error');
        } catch (PrintError $error) {
            $this->assertSame($status, $error->getCode());
        }
    }

    public static function invalidOperationFields(): array
    {
        return [['source'], ['printer_id']];
    }

    #[DataProvider('invalidOperationFields')]
    public function testCorruptedPendingJobStopsBeforeDelivery(string $field): void
    {
        $id = $this->order->get_id();
        $pending = prepare_order_print($this->order, $this->config, '', null);
        unset($pending['first_until']);
        if ($field === 'source') {
            $pending['source'] = 'unknown';
        } else {
            $pending['body']['printer_id'] = 'invalid';
        }
        add_option(operation_name($id), wp_json_encode($pending), '', false);
        $this->responses = [201];
        try {
            print_order($this->order, $this->config, '', null);
            self::fail('Corrupted job was submitted');
        } catch (PrintError $error) {
            $this->assertSame('checkJob', $error->getMessage());
        }
        $this->assertSame([], $this->posts);
    }

    public static function rejections(): array
    {
        return [[400], [413], [415], [422]];
    }

    #[DataProvider('rejections')]
    public function testFirstRejectionAllowsACorrectedDocumentAndNewPrinter(int $status): void
    {
        $id = $this->order->get_id();
        $this->responses = [$status, 201];
        $this->failedPrint($status, save_preview($id, '%PDF-old', 'cloudprint'));
        $this->assertSame([], read_operation($id));
        $this->config['printer'] = wp_generate_uuid4();
        update_option('cpwoo_account', $this->config);
        print_order($this->order, $this->config, '', save_preview($id, '%PDF-fixed', 'cloudprint'));
        $this->assertNotSame($this->posts[0][0], $this->posts[1][0]);
        $body = json_decode($this->posts[1][1], true);
        $this->assertSame($this->config['printer'], $body['printer_id']);
        $this->assertSame('%PDF-fixed', base64_decode($body['document_base64']));
        $this->assertSame($this->posts[1][0], read_operation($id)['key']);
    }

    public static function uncertainResponses(): array
    {
        return [[0], [202], [307], [409], [500], [503]];
    }

    #[DataProvider('uncertainResponses')]
    public function testLaterRejectionCannotReleaseAnUncertainJob(int $first): void
    {
        $id = $this->order->get_id();
        // Even a plausible receipt with HTTP 202 is not the documented creation response.
        $this->responses = [$first, 422, 201];
        $this->failedPrint($first === 202 ? 0 : $first);
        $pending = read_operation($id);
        $this->failedPrint(422);
        $this->assertSame($pending, read_operation($id));
        print_order($this->order, $this->config, '', null);
        $this->assertSame($this->posts[0], $this->posts[1]);
        $this->assertSame($this->posts[0], $this->posts[2]);
    }

    public function testUncertainJobStaysWithOriginalRouteEvenForTheSameAccount(): void
    {
        $id = $this->order->get_id();
        $this->responses = [0, 201];
        $this->failedPrint(0);
        $pending = read_operation($id);
        putenv('CPWOO_API_URL=https://other.example.test');
        try {
            $this->failedPrint(0);
            $another = array_replace($this->config, ['route' => connection_route()]);
            try {
                print_order($this->order, $another, '', null);
                self::fail('Pending job moved to another server');
            } catch (PrintError $error) {
                $this->assertSame('otherAccount', $error->getMessage());
            }
            $this->assertCount(1, $this->posts);
            $this->assertSame($pending, read_operation($id));
        } finally {
            putenv('CPWOO_API_URL');
        }
        print_order($this->order, $this->config, '', null);
        $this->assertSame($this->posts[0], $this->posts[1]);
    }

    public function testTokenRefreshFailureIsNotADocumentRejection(): void
    {
        $this->responses = [401];
        $this->failedPrint(422);
        $pending = read_operation($this->order->get_id());
        $this->assertSame($this->posts[0], [$pending['key'], wp_json_encode($pending['body'])]);
    }

    public function testDoubleClickCannotSendASecondRequestWhileTheFirstCanStillBeRejected(): void
    {
        $this->responses = [function (): int {
            $this->failedPrint(0);
            return 422;
        }];
        $this->failedPrint(422);
        $this->assertCount(1, $this->posts);
        $this->assertSame([], read_operation($this->order->get_id()));
    }

    public function testAbandonedFirstRequestCanOnlyRetryTheOriginalDocument(): void
    {
        $id = $this->order->get_id();
        $original = prepare_order_print($this->order, $this->config, '', null);
        $original['first_until'] = time() - 1;
        reserve_operation($id, $original);
        $this->responses = [422, 201];
        $this->failedPrint(422);
        $this->assertSame([$original['key'], wp_json_encode($original['body'])], $this->posts[0]);
        $this->assertFalse(replace_operation($id, $original, null));
        print_order($this->order, $this->config, '', null);
        $this->assertSame($this->posts[0], $this->posts[1]);
    }

    public function testLateRejectionCannotRemoveAnAcceptedReceipt(): void
    {
        $id = $this->order->get_id();
        $job = wp_generate_uuid4();
        $this->responses = [static function () use ($id, $job): int {
            store_receipt($id, read_operation($id), $job, false);
            return 422;
        }];
        $this->failedPrint(0);
        print_order($this->order, $this->config, '', null);
        $this->assertCount(1, $this->posts);
        $this->assertSame($job, read_operation($id)['job']);
    }

    public function testPendingOrderCannotBeOpenedUnderAnotherAccount(): void
    {
        $id = $this->order->get_id();
        $op = reserve_operation($id, prepare_order_print($this->order, $this->config, '', null));
        delete_option('cpwoo_account');
        $this->assertSame(identity($this->config), $op['account']);
        ob_start();
        try {
            $this->assertFalse(job_controls($id));
            $this->assertStringContainsString('otherAccount', ob_get_contents());
            $this->assertStringNotContainsString('cpwoo-send-order', ob_get_contents());
        } finally {
            ob_end_clean();
        }
        $this->expectExceptionMessage('checkJob');
        check_pending_order($op, $this->config, $id + 1);
    }

    public function testLateReceiptCannotReplaceAnAcceptedJob(): void
    {
        $id = $this->order->get_id();
        $pending = reserve_operation($id, prepare_order_print($this->order, $this->config, '', null));
        $accepted = wp_generate_uuid4();
        store_receipt($id, $pending, $accepted, false);
        store_receipt($id, $pending, $accepted, false);
        try {
            store_receipt($id, $pending, wp_generate_uuid4(), false);
            self::fail('A late response overwrote the first job');
        } catch (PrintError $error) {
            $this->assertSame('checkJob', $error->getMessage());
        }
        $this->assertSame($accepted, read_operation($id)['job']);
    }

    public function testLostReplyRetainsOriginalPdfAndKeyAndCompletionRemovesPdf(): void
    {
        $id = $this->order->get_id();
        $this->responses = [503, 201];
        $this->failedPrint(503);
        $pending = read_operation($id);
        $this->assertSame($pending, reserve_operation($id, ['key' => wp_generate_uuid4()]));
        [$key, $json] = $this->posts[0];
        $body = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($key, $pending['key']);
        $this->assertSame($pending['body'], $body);
        $this->assertSame($this->config['printer'], $body['printer_id']);
        $this->assertSame("packing-slip-$id.pdf", $body['document_filename']);
        $this->assertStringStartsWith('%PDF-', base64_decode($body['document_base64'], true));
        $this->assertSame('pdf', $body['document_format']);
        $this->assertSame('packing_slip', $body['intent']);
        $this->assertSame(1, $body['copies']);
        $this->assertSame([210, 297], [$body['media_width_mm'], $body['media_height_mm']]);

        $other = array_replace($this->config, ['account' => 'other']);
        foreach (['otherAccount' => $other, 'retryOriginal' => $this->config] as $reason => $config) {
            try {
                print_order($this->order, $config, wp_generate_uuid4(), null);
                self::fail('Unsafe replay');
            } catch (PrintError $error) {
                $this->assertSame($reason, $error->getMessage());
            }
        }
        $this->order->set_customer_note('Changed since original print');
        print_order($this->order, $this->config, '', null);
        print_order($this->order, $this->config, '', null);
        $this->assertSame([$this->posts[0], $this->posts[0]], $this->posts);
        $receipt = read_operation($id);
        $this->assertTrue(wp_is_uuid($receipt['job']));
        $this->assertSame(['job' => $receipt['job'], 'key' => $key, 'demo' => false], $receipt);
    }
}
