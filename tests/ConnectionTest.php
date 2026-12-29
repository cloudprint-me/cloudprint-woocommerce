<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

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

    private function link(array $values): array
    {
        return with_defaults($values + ['route' => connection_route()]);
    }

    private function connected(string $account): array
    {
        return [200, [
            'status' => 'connected',
            'account' => $account,
            'name' => 'Shop',
            'route' => provider_route(connection_route()),
            'demo' => false,
        ]];
    }

    public function testDirectStoreUsesConfiguredHttpsOrigins(): void
    {
        $service = getenv('CPWOO_CONNECTOR_PUBLIC');
        putenv('CPWOO_CONNECTOR_PUBLIC');
        try {
            $route = connection_route();
            $this->assertSame('https://public-api.cloudprint.me/developer-api/v1/stores', $route['connector']);
            $this->assertSame('https://my.cloudprint.me/account-api/v1/stores', $route['public']);

            putenv('CPWOO_API_URL=https://api.example.test:8443/');
            putenv('CPWOO_ACCOUNT_URL=https://account.example.test');
            $route = connection_route();
            $this->assertSame('https://api.example.test:8443/developer-api/v1/stores', $route['connector']);
            $this->assertSame('https://account.example.test/account-api/v1/stores', $route['public']);
            $id = str_repeat('4', 48);
            $this->responses = [[200, ['id' => $id]], $this->connected('shop'), [200, ['ok' => true]]];
            $this->assertSame($id, begin_connection());
            $this->assertSame('connected', finish_connection());
            close_link(settings());
            $this->assertSame([
                $route['connector'] . '/flows',
                $route['connector'] . "/flows/$id/claim",
                $route['connector'] . "/flows/$id/disconnect",
            ], array_column($this->calls, 0));
        } finally {
            putenv("CPWOO_CONNECTOR_PUBLIC=$service");
            putenv('CPWOO_API_URL');
            putenv('CPWOO_ACCOUNT_URL');
        }
    }

    public static function invalidDemoConfigurations(): array
    {
        return [
            'no mode with API' => ['http://api.example.test', null, null],
            'empty mode with account' => [null, 'https://account.example.test', ''],
            'mistyped mode' => ['http://api.example.test', 'http://account.example.test', 'demoo'],
            'live mode with demo origins' => ['https://api.example.test', 'https://account.example.test', 'live'],
            'missing both' => [null, null],
            'missing account' => ['http://api.example.test', null],
            'missing API' => [null, 'https://account.example.test'],
            'empty API' => ['', 'https://account.example.test'],
            'credentials' => ['https://user@api.example.test', 'https://account.example.test'],
            'unexpected path' => ['https://api.example.test', 'https://account.example.test/path'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidDemoConfigurations')]
    public function testDemoRequiresModeAndBothOriginsBeforeAnyRequest(?string $api, ?string $account, ?string $mode = 'demo'): void
    {
        $service = getenv('CPWOO_CONNECTOR_PUBLIC');
        putenv($mode === null ? 'CPWOO_MODE' : "CPWOO_MODE=$mode");
        putenv('CPWOO_API_URL=https://other-api.example.test');
        putenv('CPWOO_ACCOUNT_URL=https://other-account.example.test');
        putenv($api === null ? 'CPWOO_DEMO_API_URL' : "CPWOO_DEMO_API_URL=$api");
        putenv($account === null ? 'CPWOO_DEMO_ACCOUNT_URL' : "CPWOO_DEMO_ACCOUNT_URL=$account");
        try {
            foreach ([true, false] as $direct) {
                putenv($direct ? 'CPWOO_CONNECTOR_PUBLIC' : "CPWOO_CONNECTOR_PUBLIC=$service");
                try {
                    begin_connection();
                    self::fail('An incomplete demo connection was accepted');
                } catch (PrintError $error) {
                    $this->assertSame('checkSettings', $error->getMessage());
                }
            }
            $this->assertSame([], $this->calls);
            $this->assertFalse(get_transient(pending_key()));
        } finally {
            putenv("CPWOO_CONNECTOR_PUBLIC=$service");
            putenv('CPWOO_MODE');
            putenv('CPWOO_API_URL');
            putenv('CPWOO_ACCOUNT_URL');
            putenv('CPWOO_DEMO_API_URL');
            putenv('CPWOO_DEMO_ACCOUNT_URL');
        }
    }

    public function testConfiguredOriginsCannotBeTakenFromTheReply(): void
    {
        $api = 'https://api.example.test:8443';
        $account = 'https://account.example.test';
        putenv("CPWOO_API_URL=$api/");
        putenv("CPWOO_ACCOUNT_URL=$account");
        $id = str_repeat('7', 48);
        $route = hash('sha256', "$api\n$account");
        $this->responses = [
            [200, ['id' => $id]],
            [200, ['status' => 'connected', 'account' => 'shop', 'demo' => false, 'route' => $route,
                'api_url' => 'https://wrong.example.test']],
            [200, ['token' => 'temporary', 'ttl' => 60, 'route' => $route]],
            [200, ['printers' => [], 'next_cursor' => null]],
        ];
        try {
            $this->assertSame($id, begin_connection());
            $this->assertSame(['platform' => 'woocommerce', 'store' => (string) get_current_blog_id(), 'return' => setting_url(), 'route' => $route], json_decode($this->calls[0][1]['body'], true));
            $this->assertSame('connected', finish_connection());
            $this->assertSame([], account_printers(settings()));
            $this->assertSame("$api/api/v1/printers?limit=100", $this->calls[3][0]);
            $this->assertSame('Bearer temporary', $this->calls[3][1]['headers']['Authorization']);
        } finally {
            putenv('CPWOO_API_URL');
            putenv('CPWOO_ACCOUNT_URL');
            delete_transient('cpwoo_token_' . $id);
        }
    }

    public function testInvalidServerOriginsBlockLoginBeforeAnyRequest(): void
    {
        foreach (['CPWOO_API_URL', 'CPWOO_ACCOUNT_URL'] as $name) {
            foreach (['', 'http://example.test', 'wrong', 'https://user@example.test', 'https://example.test:0',
                'https://example.test:65536', 'https://example.test/path', 'https://example.test//',
                'https://example.test?x', 'https://example.test#x', "https://example.test\n"] as $invalid) {
                putenv("$name=$invalid");
                try {
                    begin_connection();
                    self::fail('Accepted an invalid server origin');
                } catch (PrintError $error) {
                    $this->assertSame('checkSettings', $error->getMessage());
                } finally {
                    putenv($name);
                }
            }
        }
        $this->assertSame([], $this->calls);
    }

    public static function unconfirmedRoutes(): array
    {
        return ['missing' => [[]], 'different' => [['route' => hash('sha256', 'other')]]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unconfirmedRoutes')]
    public function testUnconfirmedTokenIsNeitherCachedNorSentToTheApi(array $route): void
    {
        $id = str_repeat('5', 48);
        $link = $this->link(['id' => $id, 'account' => 'shop', 'secret' => 'test']);
        delete_transient('cpwoo_token_' . $id);
        $this->responses = [[200, $route + ['token' => 'unconfirmed', 'ttl' => 60]]];
        try {
            account_printers($link);
            self::fail('Accepted a token without a matching route');
        } catch (PrintError $error) {
            $this->assertSame('checkSettings', $error->getMessage());
        }
        $this->assertFalse(get_transient('cpwoo_token_' . $id));
        $this->assertSame(["https://service.example.test/flows/$id/token"], array_column($this->calls, 0));
    }

    public function testMissingRouteCannotUseACachedToken(): void
    {
        $id = str_repeat('6', 48);
        $link = with_defaults(['id' => $id, 'account' => 'shop', 'secret' => 'test']);
        set_transient('cpwoo_token_' . $id, 'cached', 300);
        try {
            $this->expectExceptionMessage('checkSettings');
            account_printers($link);
        } finally {
            delete_transient('cpwoo_token_' . $id);
            $this->assertSame([], $this->calls);
        }
    }

    public function testServiceChangeBlocksClaimDisconnectAndCachedToken(): void
    {
        $id = str_repeat('8', 48);
        $link = $this->link(['id' => $id, 'account' => 'shop', 'secret' => 'test']);
        save_settings(settings(), $link);
        set_transient('cpwoo_token_' . $id, 'cached', 300);
        $this->responses = [[200, ['id' => str_repeat('9', 48)]]];
        begin_connection();
        foreach (['CPWOO_API_URL', 'CPWOO_ACCOUNT_URL', 'CPWOO_CONNECTOR_API'] as $name) {
            putenv("$name=https://other.example.test");
            try {
                foreach ([finish_connection(...), fn() => account_printers($link), fn() => close_link($link)] as $call) {
                    try {
                        $call();
                        self::fail('Sent a credential after the server changed');
                    } catch (PrintError $error) {
                        $this->assertSame('checkSettings', $error->getMessage());
                    }
                }
            } finally {
                putenv($name);
            }
        }
        $this->assertCount(1, $this->calls);
        $this->assertSame($link, settings());
        delete_transient('cpwoo_token_' . $id);
    }

    public function testConnectionPreservesPrinterOnlyForSameAccount(): void
    {
        $printer = wp_generate_uuid4();
        $old = $this->link(['id' => str_repeat('a', 48), 'account' => 'store', 'printer' => $printer]);
        save_settings(settings(), $old);
        foreach (['store' => 'b', 'another' => 'c'] as $account => $letter) {
            $id = str_repeat($letter, 48);
            $previous = settings();
            $this->responses = [
                [200, ['id' => $id]],
                $this->connected($account),
                [200, ['ok' => true]],
            ];
            $this->assertSame($id, begin_connection());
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
            $this->connected('shop'),
            [200, ['ok' => true]],
        ];
        begin_connection();
        $new = $this->link(['id' => str_repeat('c', 48), 'account' => 'other']);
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
        $settings = $this->link(['id' => $id, 'account' => 'shop', 'secret' => 'secret', 'printer' => $two]);
        update_option('cpwoo_account', $settings);
        set_transient('cpwoo_token_' . $id, 'expired', 300);
        $job = strtoupper(wp_generate_uuid4());
        $this->responses = [
            [401, ['error' => 'expired']],
            [200, ['token' => 'new', 'ttl' => 60, 'route' => provider_route($settings['route'])]],
            [200, ['printers' => [['printer_id' => $one, 'name' => 'A']], 'next_cursor' => 'a+b']],
            [200, ['printers' => [['printer_id' => $two, 'name' => 'B']], 'next_cursor' => null]],
            [201, ['print_job_id' => $job, 'printer_id' => strtoupper($two)]],
        ];
        $key = wp_generate_uuid4();
        $result = test_print($settings, $key, 'ru');
        $this->assertSame(['job' => $job, 'link' => $id, 'name' => 'B'], $result);
        $this->assertSame('Bearer expired', $this->calls[0][1]['headers']['Authorization']);
        $this->assertSame('https://service.example.test/flows/' . $id . '/token', $this->calls[1][0]);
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
        account_printers($this->link(['id' => $id, 'account' => 'shop', 'secret' => 'test']));
    }
    public function testPendingThenCancelledFlowDoesNotChangeShop(): void
    {
        $this->responses = [
            [200, ['id' => str_repeat('b', 48)]],
            [200, ['status' => 'consent']],
            [200, ['status' => 'cancelled']],
        ];
        begin_connection();
        $this->assertSame('', finish_connection());
        $this->assertNotFalse(get_transient(pending_key()));
        $this->assertSame('cancelled', finish_connection());
        $this->assertFalse(get_transient(pending_key()));
        $this->assertFalse(get_option('cpwoo_account'));
    }

    public function testMismatchedRouteIsRejected(): void
    {
        $this->responses = [
            [200, ['id' => str_repeat('c', 48)]],
            [200, ['status' => 'connected', 'route' => 'wrong', 'account' => 'shop', 'demo' => false]],
        ];
        begin_connection();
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
            begin_connection();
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
            [302, ['location' => 'https://wrong.example.test']],
            [400, []], [403, []], [404, []], [409, []], [422, []], [429, []], [200, 'not an object'],
        ];
        $errors = ['retry', 'checkSettings', 'consentRequired', 'refreshPrinters', 'checkJob', 'checkPaper', 'retry', 'unexpected'];
        foreach ($errors as $key) {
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
            $this->connected('old'),
            [200, ['id' => $new]],
            [200, ['ok' => true]],
        ];
        begin_connection();
        $replace = static function ($response, $args, $url) {
            if (str_ends_with($url, '/claim')) {
                begin_connection();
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
        begin_connection();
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
        $config = $this->link(['id' => $id, 'account' => 'store', 'secret' => 'test']);
        update_option('cpwoo_account', $config);
        set_transient('cpwoo_token_' . $id, 'old', 300);
        $this->responses = [
            [401, []],
            [200, ['token' => 'fresh', 'ttl' => 60, 'route' => provider_route($config['route'])]],
            [401, []],
        ];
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
