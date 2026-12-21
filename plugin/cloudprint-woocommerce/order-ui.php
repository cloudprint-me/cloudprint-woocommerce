<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

function printer_controls(array $config, array $op): void {
    $form = 'cpwoo-send-order';
    $printers = [];
    $error = '';
    if ($config['id'] && !$op) {
        try { $printers = account_printers($config); }
        catch (PrintError $exception) { $error = $exception; }
    }
    $enabled = $op || $printers;
    if ($op) : ?><p><?= ui_label('pendingPrinter') ?><?php if (!empty($op['printer_name'])) : ?> <bdi><?= esc_html($op['printer_name']) ?></bdi><?php endif; ?></p>
    <?php elseif ($printers) : ?>
        <label class="cpwoo-label" for="cpwoo-job-printer"><?= ui_label('orderPrinter') ?></label>
        <select id="cpwoo-job-printer" form="<?= esc_attr($form) ?>" name="job_printer" required>
            <?php if (!isset($printers[$config['printer']])) : ?><option value="" data-cpwoo-text="choosePrinter"><?= esc_html(ui_value('choosePrinter')) ?></option><?php endif; ?>
            <?php foreach ($printers as $printer => $item) :
                $default = $printer === $config['printer'];
                $status = ['online'=>'online','offline'=>'offline'][$item['status'] ?? ''] ?? 'unknown';
                $name = implode(' · ', array_filter([$item['name'], $item['agent_name'] ?? $item['agent_hostname'] ?? ''])); ?>
                <option value="<?= esc_attr($printer) ?>" data-printer-name="<?= esc_attr($name) ?>" data-printer-status="<?= esc_attr($status) ?>" data-default="<?= $default ? '1' : '0' ?>" <?php selected($default); ?>><?= esc_html($name.' · '.ui_value($status).($default ? ' · '.ui_value('defaultPrinter') : '')) ?></option>
            <?php endforeach; ?>
        </select>
    <?php elseif (!$enabled) : ?><p><?= $error ? ui_feedback($error) : ui_label($config['id'] ? 'choosePrinter' : 'connectPrinter') ?> <?php if (current_user_can('manage_woocommerce')) : ?><a href="<?= esc_url(setting_url()) ?>"><?= ui_label('configure') ?></a><?php endif; ?></p><?php endif; ?>
    <?php if ($config['demo']) : ?><p class="cpwoo-demo"><?= ui_label('demoOrder') ?></p><?php endif; ?>
    <button type="submit" class="cpwoo-btn cpwoo-primary" form="<?= esc_attr($form) ?>" <?php disabled(!$enabled); ?>><?php ui_icon('printer'); ?><?= ui_label('print') ?></button>
<?php }

function print_form(int $id, string $preview = ''): void { ?>
    <form method="post" id="cpwoo-send-order" action="<?= esc_url(admin_url('admin-post.php')) ?>">
        <?php if ($preview) : ?><input type="hidden" name="preview" value="<?= esc_attr($preview) ?>"><?php endif; ?>
        <input type="hidden" name="action" value="cpwoo_print"><input type="hidden" name="order_id" value="<?= $id ?>">
        <input type="hidden" name="_wpnonce" value="<?= esc_attr(wp_create_nonce('cpwoo_print_'.$id)) ?>">
    </form>
<?php }

function job_controls(int $id): bool {
    try {
        $op = read_operation($id);
        check_pending_order($op, settings(), $id);
    } catch (PrintError $error) {
        echo '<p class="cpwoo-error" role="alert">' . ui_feedback($error) . '</p>';
        return false;
    }
    if (!empty($op['job'])) { ?>
        <div class="cpwoo-feedback" role="status"><?= ui_label(!empty($op['demo']) ? 'acceptedDemo' : 'accepted') ?><br><code><?= esc_html($op['job']) ?></code></div>
        <?php return false;
    }
    printer_controls(settings(), $op);
    return true;
}

function render_order_box($record): void {
    $order = $record instanceof \WC_Order ? $record : wc_get_order($record->ID);
    if (!$order instanceof \WC_Order || !current_user_can('edit_shop_order', $order->get_id())) return;
    $id = $order->get_id(); ?>
    <section class="cpwoo-ui cpwoo-order" <?= ui_language_attributes() ?> aria-label="<?= esc_attr(ui_value('slip')) ?>" data-cpwoo-aria="slip">
        <div class="cpwoo-order-head"><span class="cpwoo-tile"><?php ui_icon('file'); ?></span><div><h3><?= ui_label('slip') ?></h3><span class="cpwoo-muted">PDF · A4</span></div><?php language_picker(); ?></div>
        <?php $needs_form = job_controls($id); ?>
        <a class="cpwoo-btn" href="<?= esc_url(order_action_url($id, 'cpwoo_print_page')) ?>" target="_blank" rel="noopener"><?= ui_label('openPdf') ?></a>
    </section>
    <?php // Keep printing independent from the WooCommerce edit form.
    if ($needs_form) add_action('admin_footer', static fn() => print_form($id));
}

function render_print_page(int $id, string $preview, bool $pending, string $source): void
{
    $pdf = add_query_arg('preview', $preview, order_action_url($id, 'cpwoo_preview'));
    $external = $source === 'wpo';
    standalone_start('slip', true); ?>
    <div class="cpwoo-preview-controls"><div class="cpwoo-doc-tools">
        <?php if (!$pending) : ?>
            <?php if ($external) : ?><p><?= ui_label('providerTemplate') ?></p>
            <?php else : ?><p><?= ui_label('printLanguage') ?> · <bdi><?= esc_html(\CPConnector\UI\LANGUAGES[print_language()]) ?></bdi></p><?php endif; ?>
        <?php endif; ?>
        <?php if (current_user_can('manage_woocommerce')) :
            $settings_url = add_query_arg('return_order', $id, setting_url()); ?>
            <a href="<?= esc_url($settings_url.'#cpwoo-slip-layout') ?>"><?= ui_label('slipLayout') ?></a>
            <?php if (!$external) : ?><a href="<?= esc_url($settings_url.'#cpwoo-print-language') ?>"><?= ui_label('languageSettings') ?></a><?php endif; ?>
        <?php endif; ?>
        <a href="<?= esc_url($pdf) ?>" target="_blank" rel="noopener"><?= ui_label('directPdf') ?></a></div>
        <div class="cpwoo-preview-job"><?php if (job_controls($id)) print_form($id, $preview); ?></div></div>
    <iframe class="cpwoo-pdf" data-cpwoo-title="slip" title="<?= esc_attr(ui_value('slip')) ?>" src="<?= esc_url($pdf) ?>"></iframe>
    <?php standalone_end();
}
