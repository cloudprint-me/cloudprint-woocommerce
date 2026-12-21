<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;
require_once __DIR__.'/languages/language-preference.php';

use const CPConnector\UI\{LANGUAGES, LANGUAGE_COOKIE};
use function CPConnector\UI\{browser_language, supported_language};

function automatic_language(): string {
    return supported_language(get_user_meta(get_current_user_id(), 'locale', true))
        ?? browser_language($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')
        ?? supported_language(get_locale()) ?? 'en';
}

function ui_language(): string {
    return supported_language($_COOKIE[LANGUAGE_COOKIE] ?? null) ?? automatic_language();
}

function ui_catalog(string $language): array {
    static $catalogs = [];
    return $catalogs[$language] ??= json_decode(file_get_contents(__DIR__.'/languages/'.$language.'.json'), true, 16, JSON_THROW_ON_ERROR);
}

function ui_value(string $key): string {
    return ui_catalog(ui_language())[$key];
}

// Only the label is replaced on a language change, preserving adjacent icons, fields and order data.
function ui_label(string $key): string {
    return '<span data-cpwoo-text="'.esc_attr($key).'">'.esc_html(ui_value($key)).'</span>';
}

function ui_feedback(PrintError $error): string
{
    $prefix = $error->getCode() ? 'CloudPrint · HTTP ' . (int) $error->getCode() . '. ' : '';
    return $prefix . ui_label($error->getMessage());
}

function ui_language_attributes(): string {
    $language = ui_language();
    return 'lang="'.esc_attr($language).'" dir="'.($language === 'ar' ? 'rtl' : 'ltr').'"';
}

function language_picker(bool $for_print = false): void {
    $auto = $for_print ? store_language() : automatic_language();
    $value = supported_language($for_print ? get_option('cpwoo_print_language') : ($_COOKIE[LANGUAGE_COOKIE] ?? null)) ?? 'auto';
    $label = $for_print ? 'printLanguage' : 'language'; ?>
    <span class="cpwoo-select <?= $for_print ? 'cpwoo-print-select' : 'cpwoo-language' ?>" <?= $for_print ? '' : 'hidden' ?>>
        <select data-cpwoo-aria="<?= $label ?>" aria-label="<?= esc_attr(ui_value($label)) ?>"
            <?php if ($for_print) : ?>name="print_language"<?php else : ?>data-auto="<?= esc_attr($auto) ?>" data-cookie="<?= esc_attr(LANGUAGE_COOKIE) ?>" data-catalog="<?= esc_url(plugins_url('languages/', __FILE__)) ?>"<?php endif; ?>>
            <option value="auto" <?php selected($value, 'auto'); ?> <?= $for_print ? 'data-store-name="'.esc_attr(LANGUAGES[$auto]).'"' : '' ?>><?= esc_html(ui_value($for_print ? 'storeLocale' : 'auto').' · '.LANGUAGES[$auto]) ?></option>
            <?php foreach (LANGUAGES as $code => $name) : ?><option value="<?= esc_attr($code) ?>" lang="<?= esc_attr($code) ?>" dir="auto" <?php selected($code, $value); ?>><?= esc_html($name) ?></option><?php endforeach; ?>
        </select>
        <button type="button" class="cpwoo-select-trigger" role="combobox" aria-haspopup="listbox" aria-expanded="false" hidden>
            <svg class="cpwoo-globe" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="12" cy="12" r="9"/><ellipse cx="12" cy="12" rx="4" ry="9"/><path d="M3 12h18"/></svg>
            <bdi class="cpwoo-select-value"></bdi>
        </button>
        <span class="cpwoo-language-list" role="listbox" popover="manual" hidden></span>
    </span>
<?php }

function print_language(): string {
    $configured = get_option('cpwoo_print_language', 'auto');
    return supported_language($configured) ?? store_language();
}

function store_language(): string {
    return supported_language(get_option('WPLANG')) ?? supported_language(defined('WPLANG') ? WPLANG : '') ?? 'en';
}
