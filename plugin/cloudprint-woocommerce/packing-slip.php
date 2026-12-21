<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

use Mpdf\Mpdf;
use Mpdf\Output\Destination;

defined('ABSPATH') || exit;

/** @return array{source: string, bytes: string} */
function packing_slip(\WC_Order $order, ?array $draft = null): array
{
    // Keep the PDF and its provider together even if settings change during rendering.
    $layout = $draft ?? slip_layout();
    if ($layout['source'] === 'wpo') {
        return ['source' => 'wpo', 'bytes' => shop_slip($order, $draft === null)];
    }
    $language = print_language();
    return [
        'source' => 'cloudprint',
        'bytes' => render_a4(slip_html($order, $layout, $language), $language),
    ];
}

function slip_html(\WC_Order $order, array $layout, string $language): string
{
    $labels = ui_catalog($language);
    $fields = array_flip($layout['fields']);
    $number = str_replace('{number}', (string) $order->get_order_number(), $labels['orderNumber']);
    $html = '<h1>'.esc_html($labels['slip']).'</h1><p>'.esc_html($number).'</p>';
    $header = static fn($key, $class) => '<th class="'.$class.'">'.esc_html($labels[$key]).'</th>';
    $html .= '<table><thead><tr>'.(isset($fields['photo']) ? $header('productPhoto', 'photo') : '')
        .$header(isset($fields['variants']) ? 'item' : 'productName', '')
        .(isset($fields['sku']) ? $header('sku','sku') : '').$header('qty','qty').'</tr></thead><tbody>';
    foreach ($order->get_items('line_item') as $item) {
        $product = $item->get_product();
        $html .= '<tr>';
        if (isset($fields['photo'])) $html .= '<td>'.($product ? product_photo($product) : '').'</td>';
        $html .= '<td>'.esc_html($item->get_name());
        if (isset($fields['variants'])) {
            foreach ($item->get_formatted_meta_data('_', true) as $meta) {
                $html .= slip_detail(wp_strip_all_tags($meta->display_key), wp_strip_all_tags($meta->display_value));
            }
        }
        if ($product) {
            foreach ($layout['custom'] as $choice) {
                $value = product_field_value($product, $choice);
                if ($value === '') continue;
                [$type, $key] = explode(':', $choice, 2);
                $html .= slip_detail($type === 'attr' ? wc_attribute_label($key) : $key, $value);
            }
        }
        $html .= '</td>';
        if (isset($fields['sku'])) {
            $sku = $product ? $product->get_sku() : '';
            $html .= '<td>'.esc_html($sku === '' ? '—' : $sku).'</td>';
        }
        $html .= '<td class="qty">'.esc_html((string)$item->get_quantity()).'</td></tr>';
    }
    $html .= '</tbody></table>';
    if (isset($fields['note']) && trim($order->get_customer_note()) !== '') {
        $html .= '<h2>'.esc_html($labels['customerNote']).'</h2><p>'.nl2br(esc_html($order->get_customer_note())).'</p>';
    }
    return $html;
}

function slip_detail(string $label, string $value): string {
    return '<div class="detail">'.esc_html($label).' — '.esc_html($value).'</div>';
}

function render_a4(string $content, string $language): string {
    try {
        return build_pdf($content, $language);
    } catch (\Throwable) {
        throw new PrintError('serviceUnavailable');
    }
}

function build_pdf(string $content, string $language): string
{
    require_once __DIR__.'/vendor/autoload.php';
    $rtl = $language === 'ar';
    $pdf = new Mpdf([
        'format'=>'A4', 'margin_left'=>16, 'margin_right'=>16, 'margin_top'=>18, 'margin_bottom'=>18,
        'default_font'=>'dejavusans', 'autoScriptToLang'=>true, 'autoLangToFont'=>true,
        'tempDir'=>get_temp_dir().'cpwoo-fonts-'.substr(hash('sha256', ABSPATH), 0, 12),
    ]);
    if ($rtl) $pdf->SetDirectionality('rtl');
    $align = $rtl ? 'right' : 'left';
    $html = '<html lang="'.esc_attr($language).'" dir="'.($rtl ? 'rtl' : 'ltr').'"><head><meta charset="utf-8"><style>
        body { font-size: 10pt; color: #172f39; }
        h1 { font-size: 22pt; margin: 0 0 6pt; }
        p { margin: 0 0 18pt; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 8pt 4pt; text-align: '.$align.'; vertical-align: top; border-bottom: .6pt solid #bac9cd; }
        th { background: #e7eff0; font-size: 9pt; }
        h2 { font-size: 13pt; margin-top: 16pt; } .photo { width: 15%; }
        .qty { width: 13%; text-align: right; } .sku { width: 24%; }
        .detail { font-size: 9pt; color: #42545c; }
    </style></head><body>'.$content.'</body></html>';
    $pdf->WriteHTML($html);
    return $pdf->Output('', Destination::STRING_RETURN);
}
