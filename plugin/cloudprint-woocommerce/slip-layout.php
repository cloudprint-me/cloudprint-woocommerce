<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

const SLIP_FIELDS = ['sku'=>'sku', 'variants'=>'variationFields', 'photo'=>'productPhoto', 'note'=>'customerNote'];

function slip_layout(): array {
    $defaults = ['source'=>'cloudprint', 'fields'=>['sku','variants'], 'custom'=>[]];
    return array_replace($defaults, (array)get_option('cpwoo_slip_layout', []));
}

// Discover names only. Order/customer metadata and protected product keys are outside the picker.
function product_field_choices(): array {
    global $wpdb;
    $keys = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT pm.meta_key FROM $wpdb->postmeta pm JOIN $wpdb->posts p ON p.ID = pm.post_id
         WHERE p.post_type IN ('product','product_variation') AND p.post_status = 'publish'
         AND pm.meta_key NOT LIKE %s ORDER BY pm.meta_key",
        $wpdb->esc_like('_').'%'
    ));
    $choices = [];
    $internal = \WC_Data_Store::load('product')->get_internal_meta_keys();
    foreach (array_diff($keys, (array)$internal) as $key) {
        if (!$key || is_protected_meta($key, 'post') || str_starts_with($key, 'attribute_') || sanitize_text_field($key) !== $key) continue;
        $choices['meta:'.$key] = $key;
    }
    foreach (wc_get_attribute_taxonomies() as $attribute) {
        $choices['attr:'.wc_attribute_taxonomy_name($attribute->attribute_name)] = $attribute->attribute_label ?: $attribute->attribute_name;
    }
    natcasesort($choices);
    return $choices;
}

function read_slip_form(array $input): array {
    $source = $input['source'] ?? '';
    if (!in_array($source, ['cloudprint','wpo'], true)) throw new PrintError('storeSave');
    if ($source === 'wpo' && !wpo_slip_enabled()) throw new PrintError('providerUnavailable');
    $selected = static function ($values, array $choices): array {
        return array_values(array_filter(array_keys($choices), static fn($key) => in_array($key, (array)$values, true)));
    };
    return [
        'source'=>$source,
        'fields'=>$selected($input['fields'] ?? [], SLIP_FIELDS),
        'custom'=>$selected($input['custom'] ?? [], product_field_choices()),
    ];
}

function product_field_value(\WC_Product $product, string $choice): string {
    [$type, $key] = array_pad(explode(':', $choice, 2), 2, '');
    if ($type === 'attr' && taxonomy_exists($key) && str_starts_with($key, 'pa_')) {
        $value = $product->get_attribute($key);
    } elseif ($type === 'meta' && $key !== '' && !is_protected_meta($key, 'post')) {
        $value = $product->get_meta($key);
    } else {
        return '';
    }
    if (($value === '' || $value === null) && $product->is_type('variation')) {
        $parent = wc_get_product($product->get_parent_id());
        return $parent ? product_field_value($parent, $choice) : '';
    }
    return is_scalar($value) ? trim(wp_strip_all_tags((string)$value)) : '';
}

function product_photo(\WC_Product $product): string {
    $id = $product->get_image_id();
    $file = $id ? get_attached_file($id) : false;
    if (!$file) return '';
    $thumb = image_get_intermediate_size($id, 'thumbnail');
    if (!empty($thumb['file'])) $file = dirname($file).'/'.wp_basename($thumb['file']);
    $file = realpath($file);
    $uploads = realpath(wp_get_upload_dir()['basedir']);
    if (!$file || !$uploads || !str_starts_with($file, $uploads.DIRECTORY_SEPARATOR) || !is_readable($file) || filesize($file) > 1024*1024) return '';
    $info = wp_getimagesize($file);
    if (!$info || $info[0] * $info[1] > 4000000 || !in_array($info['mime'], ['image/jpeg','image/png','image/gif','image/webp'], true)) return '';
    return '<img width="50" src="data:'.$info['mime'].';base64,'.base64_encode(file_get_contents($file)).'">';
}
