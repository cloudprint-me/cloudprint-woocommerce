<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

use Automattic\WooCommerce\Utilities\OrderUtil;
use PHPUnit\Framework\TestCase;
use WC_Order;

final class OrderTest extends TestCase
{
    private WC_Order $order;

    protected function setUp(): void
    {
        $this->order = wc_get_order((int) get_option('cpwoo_demo_order_id'));
        delete_option('cpwoo_account');
        delete_option('cpwoo_slip_layout');
        delete_option(operation_name($this->order->get_id()));
    }

    public function testOrderStorageAndRealA4Slip(): void
    {
        $this->assertSame(getenv('CPWOO_TEST_STORAGE') === 'hpos', OrderUtil::custom_orders_table_usage_is_enabled());
        $this->assertCount(2, $this->order->get_items());
        $pdf = packing_slip($this->order)['bytes'];
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertMatchesRegularExpression('~/MediaBox\s*\[\s*0\s+0\s+595\.\d+ 841\.\d+~', $pdf);
    }

    public function testPhotoAndPublicProductMetadataInDraft(): void
    {
        $items = array_values($this->order->get_items());
        $item = $items[0]->get_product()->is_type('variation') ? $items[0] : $items[1];
        $variant = $item->get_product();
        $parent = wc_get_product($variant->get_parent_id());
        $parent->update_meta_data('OEM', ' A <b>10</b> ');
        $parent->save();
        $this->assertSame('A 10', product_field_value($variant, 'meta:OEM'));
        $this->assertSame('', product_field_value($variant, 'meta:_sku'));
        $this->assertArrayHasKey('meta:OEM', product_field_choices());

        $file = wp_upload_bits('sample.gif', null, file_get_contents(ABSPATH . 'wp-includes/images/blank.gif'));
        self::assertFalse($file['error']);
        $attachment = wp_insert_attachment(['post_mime_type' => 'image/gif'], $file['file']);
        $variant->set_image_id($attachment);
        $variant->save();
        $this->assertStringContainsString('data:image/gif;base64,', product_photo($variant));
        $this->order->set_customer_note('<b>Gift</b>');
        $layout = read_slip_form([
            'source' => 'cloudprint',
            'custom' => ['meta:OEM'],
            'fields' => ['note', 'photo', 'sku', 'variants'],
        ]);
        $html = slip_html($this->order, $layout, 'ru');
        $this->assertStringContainsString('GLV-L', $html);
        $this->assertStringContainsString('Перчатки складские', $html);
        $this->assertStringContainsString('Коробка упаковочная', $html);
        $this->assertStringContainsString('class="qty">2</td>', $html);
        $this->assertStringContainsString('OEM — A 10', $html);
        $this->assertStringContainsString('src="data:image/gif;base64,', $html);
        $this->assertStringNotContainsString('<b>Gift</b>', $html);
        $this->assertStringStartsWith('%PDF-', packing_slip($this->order, $layout)['bytes']);
    }

    public function testCorruptedRecordCannotTriggerAnotherPrint(): void
    {
        $id = $this->order->get_id();
        add_option(operation_name($id), '{"key":', '', false);
        $this->expectExceptionMessage('checkJob');
        print_order($this->order, settings(), '', null);
    }

    public function testPrintingRequiresAnAccount(): void
    {
        $this->expectExceptionMessage('connectPrinter');
        print_order($this->order, settings(), '', null);
    }
}
