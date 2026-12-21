<?php
declare(strict_types=1);

$directory = __DIR__.'/../plugin/cloudprint-woocommerce/languages/';
$keys = array_keys(json_decode(file_get_contents($directory.'en.json'), true, flags: JSON_THROW_ON_ERROR));
foreach (glob($directory.'*.json') as $path) {
    $labels = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    if (array_keys($labels) !== $keys || in_array('', $labels, true)
        || substr_count($labels['orderNumber'], '{number}') !== 1) {
        throw new RuntimeException('Invalid catalog '.basename($path));
    }
}
