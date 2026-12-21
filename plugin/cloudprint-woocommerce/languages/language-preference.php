<?php
declare(strict_types=1);

namespace CPConnector\UI;

// The same language set and native names as the CloudPrint landing.
const LANGUAGES = [
    'ru'=>'Русский', 'en'=>'English', 'pl'=>'Polski', 'de'=>'Deutsch',
    'es'=>'Español', 'fr'=>'Français', 'it'=>'Italiano', 'uk'=>'Українська',
    'lt'=>'Lietuvių', 'tr'=>'Türkçe', 'ar'=>'العربية', 'zh'=>'简体中文',
    'ja'=>'日本語', 'ko'=>'한국어',
];
const LANGUAGE_COOKIE = 'cloudprint_ui_language';

function supported_language(mixed $tag): ?string {
    if (!is_string($tag) || !preg_match('/^([a-z]{2,3})(?:[-_][a-z0-9]{1,8})*$/iD', trim($tag), $match)) return null;
    $code = strtolower($match[1]);
    return isset(LANGUAGES[$code]) ? $code : null;
}

function browser_language(string $accept): ?string {
    $ranked = [];
    foreach (explode(',', $accept) as $entry) {
        if (!preg_match('/^\s*([^;,\s]+)\s*(?:;\s*q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?\s*$/iD', $entry, $match)) continue;
        $code = supported_language($match[1]);
        $quality = isset($match[2]) ? (float)$match[2] : 1;
        if ($code && $quality > 0) $ranked[$code] = max($quality, $ranked[$code] ?? 0);
    }
    arsort($ranked, SORT_NUMERIC);
    return array_key_first($ranked);
}
