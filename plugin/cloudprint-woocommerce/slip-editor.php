<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

function slip_editor(): void {
    $layout = slip_layout();
    $provider = wpo_slip_enabled();
    $custom = product_field_choices();
    $return_id = request_id($_GET['return_order'] ?? null);
    $orders = wc_get_orders(['type'=>'shop_order', 'status'=>array_keys(wc_get_order_statuses()), 'limit'=>15, 'orderby'=>'date', 'order'=>'DESC']);
    $current = $return_id && current_user_can('edit_shop_order', $return_id) ? wc_get_order($return_id) : false;
    if ($current instanceof \WC_Order && $current->get_type() === 'shop_order') array_unshift($orders, $current);
    $samples = [];
    foreach ($orders as $order) {
        if (current_user_can('edit_shop_order', $order->get_id())) $samples[$order->get_id()] = $order->get_order_number();
    } ?>
    <section class="cpwoo-pane cpwoo-layout" id="cpwoo-slip-layout">
        <header class="cpwoo-layout-head"><span class="cpwoo-tile"><?php ui_icon('file'); ?></span><h2><?= ui_label('slipLayout') ?></h2></header>
        <?php if (($_GET['result'] ?? '') === 'layout') : ?><p role="status" class="cpwoo-feedback"><?= ui_label('layoutSaved') ?></p><?php endif; ?>
        <?php form_start('cpwoo_layout'); ?>
        <input type="hidden" name="return_order" value="<?= $current ? (int)$current->get_id() : 0 ?>">
        <fieldset><legend><?= ui_label('pdfSource') ?></legend>
            <div class="cpwoo-source-grid">
                <label class="cpwoo-device"><input type="radio" name="source" value="cloudprint" <?php checked($layout['source'], 'cloudprint'); ?> required>
                    <span class="cpwoo-device-name"><strong>CloudPrint</strong><small><?= ui_label('chooseSlipFields') ?></small></span></label>
                <label class="cpwoo-device"><input type="radio" name="source" value="wpo" <?php checked($layout['source'], 'wpo'); disabled(!$provider); ?>>
                    <span class="cpwoo-device-name"><strong>WP Overnight</strong><small><?= ui_label($provider ? 'providerTemplate' : 'enableProvider') ?></small></span></label>
            </div>
        </fieldset>
        <?php if (function_exists('wcpdf_get_document')) : ?>
            <a class="cpwoo-provider-settings" href="<?= esc_url(admin_url('admin.php?page=wpo_wcpdf_options_page&tab=documents&section=packing-slip')) ?>"><?= ui_label('providerSettings') ?></a>
        <?php endif; ?>
        <div class="cpwoo-fields">
            <fieldset><legend><?= ui_label('chooseSlipFields') ?></legend>
                <p class="cpwoo-field-help"><?= ui_label('requiredFields') ?></p>
                <div class="cpwoo-field-grid">
                    <?php foreach (SLIP_FIELDS as $id=>$key) : ?>
                        <label class="cpwoo-check"><input type="checkbox" name="fields[]" value="<?= esc_attr($id) ?>" <?php checked(in_array($id, $layout['fields'], true)); ?>><?= ui_label($key) ?></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <details class="cpwoo-extra"><summary><?= ui_label('productFields') ?></summary>
                <?php if ($custom) : ?><div class="cpwoo-field-grid">
                    <?php foreach ($custom as $key=>$label) : ?><label class="cpwoo-check"><input type="checkbox" name="custom[]" value="<?= esc_attr($key) ?>" <?php checked(in_array($key, $layout['custom'], true)); ?>><bdi><?= esc_html($label) ?></bdi></label><?php endforeach; ?>
                </div><?php else : ?><p class="cpwoo-field-help"><?= ui_label('noProductFields') ?></p><?php endif; ?>
            </details>
        </div>
        <?php if ($samples) : ?>
            <label class="cpwoo-label" for="cpwoo-sample"><?= ui_label('previewOrder') ?></label>
            <div class="cpwoo-actions">
                <select id="cpwoo-sample" name="sample"><?php foreach ($samples as $id=>$number) : ?><option value="<?= (int)$id ?>">#<?= esc_html($number) ?></option><?php endforeach; ?></select>
                <button class="cpwoo-btn" type="submit" formtarget="_blank" name="intent" value="preview" data-cpwoo-preview><?php ui_icon('file'); ?><?= ui_label('previewDraft') ?></button>
                <button class="cpwoo-text-btn" data-cpwoo-open hidden type="submit" formtarget="_blank" name="intent" value="preview"><?= ui_label('directPdf') ?></button>
            </div>
            <iframe hidden class="cpwoo-pdf cpwoo-layout-preview" name="cpwoo-draft-view" title="<?= esc_attr(ui_value('previewDraft')) ?>" data-cpwoo-title="previewDraft"></iframe>
        <?php else : ?><p class="cpwoo-field-help"><?= ui_label('noPreviewOrders') ?></p><?php endif; ?>
        <div class="cpwoo-actions cpwoo-layout-save">
            <button type="submit" class="cpwoo-btn cpwoo-primary" name="intent" value="save"><?= ui_label('saveLayout') ?></button>
        </div></form>
    </section>
<?php }

function handle_layout(): void
{
    authorize_settings('cpwoo_layout');
    try {
        $layout = read_slip_form(wp_unslash($_POST));
        if (($_POST['intent'] ?? '') === 'preview') {
            $order = authorized_order(request_id($_POST['sample'] ?? null));
            send_pdf_response(packing_slip($order, $layout)['bytes'], $order->get_id());
            return;
        }
        if (($_POST['intent'] ?? '') !== 'save') {
            throw new PrintError('storeSave');
        }
        update_option('cpwoo_slip_layout', $layout, false);
        if (slip_layout() !== $layout) {
            throw new PrintError('storeSave');
        }
        return_to_settings('layout', 'slip-layout');
    } catch (PrintError $error) {
        report_error($error);
    }
}
