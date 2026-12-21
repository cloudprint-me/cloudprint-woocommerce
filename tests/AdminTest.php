<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

use LogicException;
use PHPUnit\Framework\TestCase;

final class AdminTest extends TestCase
{
    private const PRINTER = '5a318774-5ade-467d-8be3-8193158e38bc';
    private const JOB = '019efa54-0b20-710a-8105-f71d5fadea88';
    private array $submitted = [];
    private array $requests = [];
    private int $id;
    private int $user;

    protected function setUp(): void
    {
        $this->id = (int) get_option('cpwoo_demo_order_id');
        $this->user = get_current_user_id();
        delete_option('cpwoo_account');
        delete_option('cpwoo_print_language');
        delete_transient(pending_key());
        delete_option('cpwoo_slip_layout');
        delete_option(operation_name($this->id));
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $_GET = $_REQUEST = [];
        add_filter('pre_http_request', [$this, 'cloudPrint'], 10, 3);
        add_filter('wp_die_handler', [$this, 'dieHandler']);
        add_filter('wp_redirect', [$this, 'redirect'], 10, 2);
    }

    protected function tearDown(): void
    {
        remove_filter('pre_http_request', [$this, 'cloudPrint']);
        delete_transient(pending_key());
        remove_filter('wp_die_handler', [$this, 'dieHandler']);
        remove_filter('wp_redirect', [$this, 'redirect']);
        wp_set_current_user($this->user);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = $_GET = $_REQUEST = [];
    }

    public function dieHandler(): callable
    {
        return static function ($message, $title, $args): never {
            throw new LogicException('wp_die', $args['response']);
        };
    }

    public function redirect(string $url, int $status): never
    {
        throw new LogicException($url, $status);
    }

    public function testRendersSettingsAndBothOrderScreens(): void
    {
        ob_start();
        try {
            settings_screen();
            $settings = ob_get_clean();
            ob_start();
            order_box(wc_get_order($this->id));
            $hpos = ob_get_clean();
            ob_start();
            order_box(get_post($this->id));
            $classic = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        foreach (['cpwoo_connect', 'cpwoo_layout', 'cpwoo_set_language', 'WP Overnight'] as $label) {
            $this->assertStringContainsString($label, $settings);
        }
        $this->assertStringContainsString('cpwoo_print_page', $hpos);
        $this->assertSame($hpos, $classic);
    }

    public function testOrderNonceCannotBeReusedForAnotherAction(): void
    {
        $_POST = $_REQUEST = ['order_id' => $this->id, '_wpnonce' => wp_create_nonce('cpwoo_preview_' . $this->id)];
        $this->expectException(LogicException::class);
        $this->expectExceptionCode(403);
        do_action('admin_post_cpwoo_print');
    }

    public function testOrderCannotBePrintedThroughGet(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->expectException(LogicException::class);
        $this->expectExceptionCode(405);
        do_action('admin_post_cpwoo_print');
    }

    public function testNoAccessEvenWithNonce(): void
    {
        wp_set_current_user(0);
        $_GET = $_REQUEST = ['order_id' => $this->id, '_wpnonce' => wp_create_nonce('cpwoo_preview_' . $this->id)];
        $this->expectException(LogicException::class);
        $this->expectExceptionCode(403);
        do_action('admin_post_cpwoo_preview');
    }

    public function testSaveLayoutFiltersPrivateFieldsAndReturnsToOrder(): void
    {
        $_POST = $_REQUEST = [
            '_wpnonce' => wp_create_nonce('cpwoo_layout'),
            'return_order' => $this->id,
            'source' => 'cloudprint',
            'intent' => 'save',
            'fields' => ['note', 'sku', 'unknown'],
            'custom' => ['meta:_sku', 'meta:_billing_email'],
        ];
        try {
            do_action('admin_post_cpwoo_layout');
            self::fail('Redirect missing');
        } catch (LogicException $result) {
            $this->assertSame(303, $result->getCode());
            $this->assertStringContainsString('cpwoo_print_page', $result->getMessage());
        }
        $this->assertSame(['source' => 'cloudprint', 'fields' => ['sku', 'note'], 'custom' => []], slip_layout());
    }

    public function testProviderDraftAndPermissionRevocation(): void
    {
        $order = wc_get_order($this->id);
        $this->assertTrue(wpo_slip_enabled());
        $layout = read_slip_form(['source' => 'wpo']);
        update_option('cpwoo_slip_layout', $layout);
        $draft = packing_slip($order, $layout)['bytes'];
        $this->assertStringStartsWith('%PDF-', $draft);
        $this->assertFalse(wcpdf_get_document('packing-slip', $order, false)->exists());
        $token = save_preview($this->id, $draft, 'wpo');
        add_filter('wpo_wcpdf_current_user_is_allowed', '__return_false');
        try {
            $this->expectException(PrintError::class);
            $this->expectExceptionMessage('forbidden');
            preview_document($this->id, $token);
        } finally {
            remove_filter('wpo_wcpdf_current_user_is_allowed', '__return_false');
        }
    }
    public function cloudPrint(mixed $previous, array $request, string $url): array
    {
        $this->requests[] = $url;
        $status = 200;
        if (str_ends_with($url, '/api/v1/print-jobs/from-base64')) {
            $status = 201;
            $this->submitted[] = $request;
            $data = ['print_job_id' => self::JOB, 'printer_id' => self::PRINTER];
        } elseif (str_ends_with($url, '/api/v1/printers?limit=100')) {
            $data = [
                'printers' => [[
                    'printer_id' => self::PRINTER,
                    'name' => '<Warehouse>',
                    'agent_name' => 'Desk',
                    'status' => 'online',
                ]],
                'next_cursor' => null,
            ];
        } elseif ($url === 'https://connector.example.test/flows') {
            $data = ['id' => str_repeat('e', 48)];
        } elseif (str_ends_with($url, '/claim')) {
            $data = [
                'status' => 'connected',
                'account' => 'shop',
                'name' => 'Test',
                'route' => provider_route(connection_route()),
                'demo' => false,
            ];
        } elseif (str_ends_with($url, '/disconnect')) {
            $data = ['ok' => true];
        } else {
            self::fail("Unexpected URL: $url");
        }
        return ['response' => ['code' => $status], 'body' => wp_json_encode($data)];
    }

    private function connect(): string
    {
        $id = str_repeat('b', 48);
        save_settings(settings(), [
            'id' => $id,
            'account' => 'shop',
            'name' => 'Test',
            'secret' => 'test-only',
            'route' => connection_route(),
            'printer' => self::PRINTER,
        ]);
        set_transient('cpwoo_token_' . $id, 'shop-token', 300);
        return $id;
    }

    private function submit(string $action, string $context, array $form = []): string
    {
        $_POST = $_REQUEST = $form + ['_wpnonce' => wp_create_nonce('cpwoo_' . $action . $context)];
        try {
            do_action('admin_post_cpwoo_' . $action);
            self::fail('Redirect missing');
        } catch (LogicException $result) {
            $this->assertSame(303, $result->getCode());
            return $result->getMessage();
        }
    }

    private function render(callable $view): string
    {
        ob_start();
        try {
            $view();
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function testShopSettingsSampleAndDisconnect(): void
    {
        $id = $this->connect();
        $url = $this->submit('save', $id, ['printer' => self::PRINTER]);
        $this->assertStringContainsString('result=saved', $url);
        $url = $this->submit('set_language', '', ['print_language' => 'ar']);
        $this->assertStringContainsString('#cpwoo-print-language', $url);
        $this->assertSame('ar', print_language());
        $key = wp_generate_uuid4();
        $this->submit('test', $id . self::PRINTER . $key . 'ar', ['key' => $key, 'language' => 'ar']);
        $_GET = ['test' => $key];
        $html = $this->render(static fn() => settings_screen());
        $this->assertStringContainsString(self::JOB, $html);
        $this->assertStringContainsString('&lt;Warehouse&gt;', $html);
        $this->assertStringContainsString('https://cloudprint.me/download-agent/', $html);
        $this->assertStringNotContainsString('shop-token', $html);
        $this->assertSame($key, $this->submitted[0]['headers']['Idempotency-Key']);
        $this->submit('disconnect', $id);
        $this->assertSame("https://connector.example.test/flows/$id/disconnect", end($this->requests));
        $this->assertFalse(get_option('cpwoo_account'));
        $this->assertFalse(get_transient('cpwoo_token_' . $id));
    }

    public function testExplicitDisconnectWithoutRouteKeepsPendingJobAndAllowsNewLogin(): void
    {
        $id = str_repeat('9', 48);
        update_option('cpwoo_account', ['id' => $id, 'secret' => 'unverified', 'account' => 'shop']);
        set_transient('cpwoo_token_' . $id, 'cached', 300);
        $pending = reserve_operation($this->id, [
            'key' => wp_generate_uuid4(),
            'account' => identity(settings()),
            'printer_name' => 'Warehouse',
            'source' => 'cloudprint',
            'body' => print_body(self::PRINTER, base64_encode('%PDF-test'), "packing-slip-$this->id.pdf"),
        ]);

        $this->assertStringContainsString('result=disconnected', $this->submit('disconnect', $id));
        $this->assertSame([], $this->requests);
        $this->assertFalse(get_option('cpwoo_account'));
        $this->assertFalse(get_transient('cpwoo_token_' . $id));
        $new = begin_connection();
        $this->assertSame('connected', finish_connection());
        $this->assertSame($new, settings()['id']);
        $this->assertSame(connection_route(), settings()['route']);
        $this->assertSame($pending, read_operation($this->id));
        $this->expectExceptionMessage('otherAccount');
        check_pending_order($pending, settings(), $this->id);
    }

    public function testOrderFormSendsPreviewOnceAndShowsReceipt(): void
    {
        $this->connect();
        $order = wc_get_order($this->id);
        $html = $this->render(static fn() => order_box($order));
        $this->assertStringContainsString(self::PRINTER, $html);
        $this->assertStringContainsString('&lt;Warehouse&gt;', $html);
        $bytes = packing_slip($order)['bytes'];
        $token = save_preview($this->id, $bytes, 'cloudprint');
        $form = $this->render(fn() => print_form($this->id, $token));
        $this->assertStringContainsString($token, $form);
        $data = ['order_id' => $this->id, 'preview' => $token, 'job_printer' => self::PRINTER];
        $this->submit('print', '_' . $this->id, $data);
        $this->submit('print', '_' . $this->id, $data);
        $this->assertCount(1, $this->submitted);
        $payload = json_decode($this->submitted[0]['body'], true);
        $this->assertSame(base64_encode($bytes), $payload['document_base64']);
        $html = $this->render(static fn() => order_box($order));
        $this->assertStringContainsString(self::JOB, $html);
        $this->assertStringNotContainsString('cpwoo-send-order', $html);
    }

    public function testPrinterOfAnotherAccountIsRejectedBeforeReserving(): void
    {
        $this->connect();
        try {
            print_order(wc_get_order($this->id), settings(), wp_generate_uuid4(), null);
            self::fail('Unknown printer was accepted');
        } catch (PrintError $error) {
            $this->assertSame('accountPrinter', $error->getMessage());
        }
        $this->assertSame([], read_operation($this->id));
        $this->assertSame([], $this->submitted);
    }

    public function testDisabledProviderAndWrongPaperAreRejected(): void
    {
        add_filter('wpo_wcpdf_document_is_enabled', '__return_false');
        try {
            read_slip_form(['source' => 'wpo']);
            self::fail('Disabled provider selected');
        } catch (PrintError $error) {
            $this->assertSame('providerUnavailable', $error->getMessage());
        } finally {
            remove_filter('wpo_wcpdf_document_is_enabled', '__return_false');
        }
        $landscape = static fn() => 'landscape';
        add_filter('wpo_wcpdf_paper_orientation', $landscape);
        try {
            $this->expectExceptionMessage('providerPaper');
            shop_slip(wc_get_order($this->id));
        } finally {
            remove_filter('wpo_wcpdf_paper_orientation', $landscape);
        }
    }

    public function testUnauthorizedSettingsAction(): void
    {
        wp_set_current_user(0);
        $_REQUEST = ['_wpnonce' => wp_create_nonce('cpwoo_set_language')];
        $this->expectException(LogicException::class);
        $this->expectExceptionCode(403);
        do_action('admin_post_cpwoo_set_language');
    }

    public function testPreviewDoesNotCrossUsersOrOrders(): void
    {
        $token = save_preview($this->id, '%PDF-preview', 'cloudprint');
        try {
            preview_document($this->id + 1, $token);
            self::fail('Wrong order was accepted');
        } catch (PrintError $error) {
            $this->assertSame('previewExpired', $error->getMessage());
        }
        wp_set_current_user(0);
        $this->expectExceptionMessage('previewExpired');
        preview_document($this->id, $token);
    }

    public function testConnectionFormOnlyExposesTheFlowId(): void
    {
        $_POST = $_REQUEST = [
            'api_url' => 'https://wrong.example.test',
            'account_url' => 'https://wrong.example.test',
            '_wpnonce' => wp_create_nonce('cpwoo_connect'),
        ];
        $html = $this->render(static fn() => handle_connect());
        $pending = get_transient(pending_key());
        $this->assertSame('https://public-api.cloudprint.me', $pending['route']['api']);
        $this->assertSame('https://my.cloudprint.me', $pending['route']['account']);
        $this->assertStringContainsString('https://connector.example.test/authorize', $html);
        $this->assertStringContainsString($pending['id'], $html);
        $this->assertStringNotContainsString($pending['secret'], $html);
    }

    public function testPrintPageAndInlinePdfUseOneSnapshot(): void
    {
        $this->connect();
        $_GET = $_REQUEST = ['order_id' => $this->id, '_wpnonce' => wp_create_nonce('cpwoo_print_page_' . $this->id)];
        $html = $this->render(static fn() => handle_print_page());
        $this->assertStringContainsString('<iframe', $html);
        $this->assertSame(1, preg_match('/name="preview" value="([^"]+)"/', $html, $match));
        $this->assertStringContainsString('preview=' . $match[1], $html);
        $_GET = $_REQUEST = [
            'order_id' => $this->id,
            '_wpnonce' => wp_create_nonce('cpwoo_preview_' . $this->id),
            'preview' => $match[1],
        ];
        $bytes = $this->render(static fn() => handle_preview());
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertSame(preview_document($this->id, $match[1])['bytes'], $bytes);
        $this->assertSame([], read_operation($this->id));
    }

    public function testDraftPdfDoesNotSaveTheTemplate(): void
    {
        $_POST = $_REQUEST = [
            '_wpnonce' => wp_create_nonce('cpwoo_layout'),
            'sample' => $this->id,
            'intent' => 'preview',
            'source' => 'cloudprint',
            'fields' => ['note'],
        ];
        $pdf = $this->render(static fn() => handle_layout());
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertFalse(get_option('cpwoo_slip_layout'));
    }

    public function testAssetsForOrderScreensOnly(): void
    {
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        set_current_screen('dashboard');
        do_action('admin_enqueue_scripts', 'index.php');
        $this->assertFalse(wp_style_is('cpwoo-admin'));
        set_current_screen('shop_order');
        do_action('admin_enqueue_scripts', 'post.php');
        $this->assertTrue(wp_style_is('cpwoo-admin'));
        $this->assertTrue(wp_script_is('cpwoo-language'));
        $this->assertFalse(wp_script_is('cpwoo-layout'));
    }

    public function testCachedProviderDocumentRespectsOrderRestrictions(): void
    {
        $layout = read_slip_form(['source' => 'wpo']);
        update_option('cpwoo_slip_layout', $layout);
        $bytes = packing_slip(wc_get_order($this->id), $layout)['bytes'];
        $token = save_preview($this->id, $bytes, 'wpo');
        add_filter('wpo_wcpdf_document_is_allowed', '__return_false');
        try {
            $this->expectExceptionMessage('providerUnavailable');
            preview_document($this->id, $token);
        } finally {
            remove_filter('wpo_wcpdf_document_is_allowed', '__return_false');
        }
    }

    public function testAChangedTemplateDoesNotBreakAnExistingSnapshot(): void
    {
        $bytes = packing_slip(wc_get_order($this->id))['bytes'];
        $token = save_preview($this->id, $bytes, 'cloudprint');
        update_option('cpwoo_slip_layout', read_slip_form(['source' => 'wpo']));
        $this->assertSame($bytes, preview_document($this->id, $token)['bytes']);
    }

    public function testLayoutChangeDuringRenderingCannotRemoveProviderRestrictions(): void
    {
        $this->connect();
        update_option('cpwoo_slip_layout', read_slip_form(['source' => 'wpo']));
        $changeLayout = static function (bool $allowed): bool {
            update_option('cpwoo_slip_layout', read_slip_form(['source' => 'cloudprint']));
            return $allowed;
        };
        add_filter('wpo_wcpdf_document_is_allowed', $changeLayout);
        try {
            $_GET = $_REQUEST = ['order_id' => $this->id, '_wpnonce' => wp_create_nonce('cpwoo_print_page_' . $this->id)];
            $html = $this->render(static fn() => handle_print_page());
        } finally {
            remove_filter('wpo_wcpdf_document_is_allowed', $changeLayout);
        }
        $this->assertSame('cloudprint', slip_layout()['source']);
        $this->assertSame(1, preg_match('/name="preview" value="([^"]+)"/', $html, $match));
        add_filter('wpo_wcpdf_current_user_is_allowed', '__return_false');
        try {
            $this->expectExceptionMessage('forbidden');
            preview_document($this->id, $match[1]);
        } finally {
            remove_filter('wpo_wcpdf_current_user_is_allowed', '__return_false');
        }
    }

    public function testProviderCannotReturnAnotherOrdersDocument(): void
    {
        $other = wc_create_order();
        $document = wcpdf_get_document('packing-slip', $other, false);
        $swap = static fn() => $document;
        add_filter('wcpdf_get_document', $swap);
        try {
            $this->expectExceptionMessage('providerUnavailable');
            shop_slip(wc_get_order($this->id));
        } finally {
            remove_filter('wcpdf_get_document', $swap);
        }
    }

    public function testRedirectedProviderOrderIsNotInitialized(): void
    {
        $other = wc_create_order();
        $swap = static fn() => [$other->get_id()];
        add_filter('wpo_wcpdf_process_order_ids', $swap);
        try {
            shop_slip(wc_get_order($this->id), true);
            self::fail('A different order was returned');
        } catch (PrintError $error) {
            $this->assertSame('providerUnavailable', $error->getMessage());
        } finally {
            remove_filter('wpo_wcpdf_process_order_ids', $swap);
        }
        $this->assertFalse(wcpdf_get_document('packing-slip', wc_get_order($other->get_id()), false)->exists());
    }

    public function testDisconnectedWhileLoadingPrintersDoesNotReserveAnOrder(): void
    {
        $this->connect();
        $disconnect = static function ($response, $request, $url) {
            if (str_contains($url, '/printers?')) {
                delete_option('cpwoo_account');
            }
            return $response;
        };
        add_filter('pre_http_request', $disconnect, 20, 3);
        try {
            print_order(wc_get_order($this->id), settings(), self::PRINTER, null);
            self::fail('Disconnected account printed an order');
        } catch (PrintError $error) {
            $this->assertSame('stale', $error->getMessage());
        } finally {
            remove_filter('pre_http_request', $disconnect, 20);
        }
        $this->assertSame([], read_operation($this->id));
        $this->assertSame([], $this->submitted);
    }

    public function testDenialForOneOrderCannotBeBypassedBySettingsPermission(): void
    {
        $deny = function ($caps, $cap, $user, $args) {
            if ($cap === 'edit_post' && ($args[0] ?? 0) === $this->id) {
                return ['do_not_allow'];
            }
            return $caps;
        };
        add_filter('map_meta_cap', $deny, 100, 4);
        try {
            $this->assertTrue(current_user_can('manage_woocommerce'));
            $this->assertSame('', $this->render(fn() => order_box(wc_get_order($this->id))));
            $_POST = $_REQUEST = [
                '_wpnonce' => wp_create_nonce('cpwoo_layout'),
                'sample' => $this->id,
                'intent' => 'preview',
                'source' => 'cloudprint',
            ];
            $this->expectException(LogicException::class);
            $this->expectExceptionCode(403);
            handle_layout();
        } finally {
            remove_filter('map_meta_cap', $deny, 100);
        }
    }

    public function testVerifiedProviderOrderIsInitializedForPrinting(): void
    {
        $order = wc_get_order($this->id);
        $bytes = shop_slip($order, true);
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertTrue(wcpdf_get_document('packing-slip', wc_get_order($this->id), false)->exists());
    }
}
