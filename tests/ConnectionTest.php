<?php
declare(strict_types=1);

namespace Carro\CloudPrintWoo;

use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    private array $calls = [];
    private array $responses = [];

    protected function setUp(): void
    {
        delete_option('cpwoo_account');
        delete_transient(pending_key());
        add_filter('pre_http_request', [$this, 'http'], 10, 3);
    }

    protected function tearDown(): void
    {
        remove_filter('pre_http_request', [$this, 'http']);
        delete_transient(pending_key());
    }

    public function http(mixed $previous, array $request, string $url): array
    {
        self::assertSame(0, $request['redirection']);
        $this->calls[] = [$url, $request];
        self::assertNotEmpty($this->responses, "Unexpected request to $url");
        [$status, $data] = array_shift($this->responses);
        return ['response' => ['code' => $status], 'body' => wp_json_encode($data)];
    }

    public function testConnectionPreservesPrinterOnlyForSameAccount(): void
    {
        $printer = wp_generate_uuid4();
        $old = with_defaults(['id' => str_repeat('a', 48), 'account' => 'store', 'printer' => $printer]);
        save_settings(settings(), $old);
        foreach (['store' => 'b', 'another' => 'c'] as $account => $letter) {
            $id = str_repeat($letter, 48);
            $previous = settings();
            $this->responses = [
                [200, ['id' => $id]],
                [200, ['status' => 'connected', 'account' => $account, 'name' => 'Shop', 'region' => 'by', 'demo' => false]],
                [200, ['ok' => true]],
            ];
            $this->assertSame($id, begin_connection('by'));
            $this->assertSame('connected', finish_connection());
            $this->assertSame($id, settings()['id']);
            $this->assertSame($account === 'store' ? $printer : '', settings()['printer']);
            $this->assertStringEndsWith('/flows/' . $previous['id'] . '/disconnect', end($this->calls)[0]);
            $this->assertFalse(get_transient(pending_key()));
        }
        $this->expectExceptionMessage('stale');
        save_settings($old, array_replace($old, ['printer' => 'new']));
    }

    public function testStaleCallbackClosesOnlyTheRejectedLink(): void
    {
        $flow = str_repeat('a', 48);
        $this->responses = [
            [200, ['id' => $flow]],
            [200, ['status' => 'connected', 'account' => 'shop', 'region' => 'by', 'demo' => false]],
            [200, ['ok' => true]],
        ];
        begin_connection('by');
        $new = with_defaults(['id' => str_repeat('c', 48), 'account' => 'other']);
        save_settings(settings(), $new);
        try {
            finish_connection();
            self::fail('Stale callback replaced a newer account');
        } catch (PrintError $error) {
            $this->assertSame('reconnect', $error->getMessage());
        }
        $this->assertSame($new, settings());
        $this->assertStringEndsWith('/flows/' . $flow . '/disconnect', end($this->calls)[0]);
    }

    public function testTokenRefreshPaginationAndTestPage(): void
    {
        $one = wp_generate_uuid4();
        $two = wp_generate_uuid4();
        $id = str_repeat('d', 48);
        $settings = with_defaults(['id' => $id, 'account' => 'shop', 'region' => 'me', 'secret' => 'secret', 'printer' => $two]);
        update_option('cpwoo_account', $settings);
        set_transient('cpwoo_token_' . $id, 'expired', 300);
        $job = strtoupper(wp_generate_uuid4());
        $this->responses = [
            [401, ['error' => 'expired']],
            [200, ['token' => 'new', 'ttl' => 60]],
            [200, ['printers' => [['printer_id' => $one, 'name' => 'A']], 'next_cursor' => 'a+b']],
            [200, ['printers' => [['printer_id' => $two, 'name' => 'B']], 'next_cursor' => null]],
            [201, ['print_job_id' => $job, 'printer_id' => strtoupper($two)]],
        ];
        $key = wp_generate_uuid4();
        $result = test_print($settings, $key, 'ru');
        $this->assertSame(['job' => $job, 'link' => $id, 'name' => 'B'], $result);
        $this->assertSame('Bearer expired', $this->calls[0][1]['headers']['Authorization']);
        $this->assertSame('https://connector.example.test/flows/' . $id . '/token', $this->calls[1][0]);
        $this->assertSame('Bearer secret', $this->calls[1][1]['headers']['Authorization']);
        $this->assertStringEndsWith('&cursor=a%2Bb', $this->calls[3][0]);
        [$path, $request] = $this->calls[4];
        $this->assertSame('https://public-api.cloudprint.me/api/v1/print-jobs/from-base64', $path);
        $this->assertSame('Bearer new', $request['headers']['Authorization']);
        $this->assertSame($key, $request['headers']['Idempotency-Key']);
        $this->assertSame(print_body($two, sample_pdf('ru'), 'cloudprint-test-a4.pdf'), json_decode($request['body'], true));
    }

    public function testSampleKeepsItsLanguageAndBytesWhenTheStoreLanguageChanges(): void
    {
        $pdf = sample_pdf('en');
        update_option('cpwoo_print_language', 'ru');
        $this->assertSame($pdf, sample_pdf('en'));
        $this->assertNotSame($pdf, sample_pdf('ru'));
        $this->expectExceptionMessage('checkSettings');
        sample_pdf('invalid');
    }

    public function testRepeatedCursorStopsPagination(): void
    {
        $id = str_repeat('e', 48);
        set_transient('cpwoo_token_' . $id, 'token', 300);
        $this->responses = array_fill(0, 2, [200, ['printers' => [], 'next_cursor' => 'same']]);
        $this->expectExceptionMessage('printerList');
        account_printers(with_defaults(['id' => $id, 'account' => 'shop', 'secret' => 'test']));
    }
    public function testPendingThenCancelledFlowDoesNotChangeShop(): void
    {
        $this->responses = [
            [200, ['id' => str_repeat('b', 48)]],
            [200, ['status' => 'consent']],
            [200, ['status' => 'cancelled']],
        ];
        begin_connection('me');
        $this->assertSame('', finish_connection());
        $this->assertNotFalse(get_transient(pending_key()));
        $this->assertSame('cancelled', finish_connection());
        $this->assertFalse(get_transient(pending_key()));
        $this->assertFalse(get_option('cpwoo_account'));
    }

    public function testMismatchedRegionIsRejected(): void
    {
        $this->responses = [
            [200, ['id' => str_repeat('c', 48)]],
            [200, ['status' => 'connected', 'region' => 'me', 'account' => 'shop', 'demo' => false]],
        ];
        begin_connection('by');
        $this->expectExceptionMessage('reconnect');
        finish_connection();
    }

    public function testModeCannotCrossFromDemoToLive(): void
    {
        $this->expectExceptionMessage('mismatchedMode');
        account_printers(with_defaults(['demo' => true]));
    }

    public function testInvalidTokenAndMalformedFlowIdAreRejected(): void
    {
        $this->responses = [[200, ['id' => ['invalid']]]];
        try {
            begin_connection('me');
            self::fail('Malformed flow id accepted');
        } catch (PrintError $error) {
            $this->assertSame('reconnect', $error->getMessage());
        }
        $this->expectExceptionMessage('token');
        checked_token("secret\r\nInvalid: header");
    }

    public function testErrorResponsesExposeNoProviderDetails(): void
    {
        $this->responses = [
            [400, []], [403, []], [404, []], [409, []], [422, []], [429, []], [200, 'not an object'],
        ];
        foreach (['checkSettings', 'consentRequired', 'refreshPrinters', 'checkJob', 'checkPaper', 'retry', 'unexpected'] as $key) {
            try {
                api_request('https://example.test', []);
                self::fail('Malformed response accepted');
            } catch (PrintError $error) {
                $this->assertSame($key, $error->getMessage());
                $this->assertStringContainsString('data-cpwoo-text="' . $key . '"', ui_feedback($error));
            }
        }
    }

    public function testOldClaimCannotConsumeANewLoginFromTheSameSession(): void
    {
        $old = str_repeat('a', 48);
        $new = str_repeat('b', 48);
        $this->responses = [
            [200, ['id' => $old]],
            [200, ['status' => 'connected', 'account' => 'old', 'region' => 'by', 'demo' => false]],
            [200, ['id' => $new]],
            [200, ['ok' => true]],
        ];
        begin_connection('by');
        $replace = static function ($response, $args, $url) {
            if (str_ends_with($url, '/claim')) {
                begin_connection('me');
            }
            return $response;
        };
        add_filter('pre_http_request', $replace, 20, 3);
        try {
            $this->assertSame('', finish_connection());
        } finally {
            remove_filter('pre_http_request', $replace, 20);
        }
        $this->assertSame('', settings()['id']);
        $this->assertSame($new, get_transient(pending_key())['id']);
        $this->assertStringEndsWith('/flows/' . $old . '/disconnect', end($this->calls)[0]);
    }

    public function testExpiredClaimDoesNotRepeatOnEverySettingsLoad(): void
    {
        $this->responses = [[200, ['id' => str_repeat('f', 48)]], [410, []]];
        begin_connection('by');
        try {
            finish_connection();
            self::fail('Expired connection was accepted');
        } catch (PrintError $error) {
            $this->assertSame(410, $error->getCode());
        }
        $this->assertFalse(get_transient(pending_key()));
        $this->assertSame('', finish_connection());
    }

    public function testJobRefreshReusesExactPayloadAndStopsAfterSecondRejection(): void
    {
        $id = str_repeat('c', 48);
        $config = with_defaults(['id' => $id, 'account' => 'store', 'secret' => 'test']);
        update_option('cpwoo_account', $config);
        set_transient('cpwoo_token_' . $id, 'old', 300);
        $this->responses = [[401, []], [200, ['token' => 'fresh', 'ttl' => 60]], [401, []]];
        $operation = [
            'key' => wp_generate_uuid4(),
            'body' => print_body(wp_generate_uuid4(), sample_pdf('en'), 'cloudprint-test-a4.pdf'),
        ];
        try {
            send_slip($config, $operation);
            self::fail('Second 401 should stop delivery');
        } catch (PrintError $error) {
            $this->assertSame(401, $error->getCode());
        }
        $this->assertCount(3, $this->calls);
        $this->assertSame($this->calls[0][0], $this->calls[2][0]);
        $this->assertSame($this->calls[0][1]['body'], $this->calls[2][1]['body']);
        $this->assertSame($operation['key'], $this->calls[2][1]['headers']['Idempotency-Key']);
        $this->assertSame('Bearer fresh', $this->calls[2][1]['headers']['Authorization']);
        $this->assertFalse(get_transient('cpwoo_token_' . $id));
    }
}
