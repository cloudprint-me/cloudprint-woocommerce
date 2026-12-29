<?php
declare(strict_types=1);

namespace CloudPrint\WooCommerce;

defined('ABSPATH') || exit;

function form_start(string $action, string $context = ''): void { ?>
    <form method="post" id="<?= esc_attr($action) ?>" action="<?= esc_url(admin_url('admin-post.php')) ?>">
        <input type="hidden" name="action" value="<?= esc_attr($action) ?>">
        <input type="hidden" name="_wpnonce" value="<?= esc_attr(wp_create_nonce($action.$context)) ?>">
<?php }

function account_controls(array $config): void {
    form_start('cpwoo_connect'); ?>
    <div class="cpwoo-actions"><button class="cpwoo-btn <?= $config['id'] ? '' : 'cpwoo-primary' ?>"><?= ui_label($config['id'] ? 'switchAccount' : 'connect') ?></button></div></form>
    <?php if (direct_connection()) : ?>
        <script>
        document.querySelector('#cpwoo_connect')?.addEventListener('submit', event => {
          const form = event.currentTarget;
          const name = 'cloudprint_' + crypto.getRandomValues(new Uint32Array(2)).join('_');
          const tab = window.open('', name);
          if (!tab) {
            form.target = '_blank';
            return;
          }
          tab.opener = null;
          form.target = name;
          const timer = setInterval(() => {
            if (!tab.closed) return;
            clearInterval(timer);
            location.replace(<?= wp_json_encode(setting_url()) ?>);
          }, 500);
          setTimeout(() => clearInterval(timer), 600000);
        });
        </script>
    <?php endif; ?>
    <?php if ($config['id']) : form_start('cpwoo_disconnect', $config['id']); ?>
        <button class="cpwoo-btn cpwoo-danger"><?= ui_label('disconnect') ?></button></form>
    <?php endif;
}

function printer_picker(array $config, array $printers): void {
    $saved = $printers[$config['printer']] ?? null;
    form_start('cpwoo_save', $config['id']); ?>
    <fieldset class="cpwoo-picker"><legend class="screen-reader-text"><?= ui_label('printerField') ?></legend>
        <?php foreach ($printers as $id => $item) :
            $status = $item['status'] ?? '';
            $state = ['online'=>'online', 'offline'=>'offline'][$status] ?? 'unknown';
            $computer = ($item['agent_name'] ?? '') ?: ($item['agent_hostname'] ?? ''); ?>
            <label class="cpwoo-device"><input type="radio" name="printer" required value="<?= esc_attr($id) ?>" <?php checked($id, $config['printer']); ?>>
                <span class="cpwoo-device-name"><strong><?= esc_html($item['name']) ?></strong><?php if ($computer) : ?><small><?= esc_html($computer) ?></small><?php endif; ?></span>
                <span class="cpwoo-state <?= $status === 'online' ? 'cpwoo-online' : '' ?>"><?= ui_label($state) ?></span>
            </label>
        <?php endforeach; ?>
    </fieldset></form>
    <?php if ($saved) :
        $key = wp_generate_uuid4();
        $language = print_language();
        form_start('cpwoo_test', $config['id'].$config['printer'].$key.$language); ?>
        <input type="hidden" name="language" value="<?= esc_attr($language) ?>"><input type="hidden" name="key" value="<?= esc_attr($key) ?>"></form>
    <?php endif; ?>
    <div class="cpwoo-actions cpwoo-printer-actions"><button class="cpwoo-btn cpwoo-primary" type="submit" form="cpwoo_save"><?= ui_label('save') ?></button>
        <?php if ($saved) : ?><button class="cpwoo-btn" type="submit" form="cpwoo_test"><?php ui_icon('printer'); ?><?= ui_label('test') ?></button><?php endif; ?>
    </div>
    <?php if ($saved) : ?><p class="cpwoo-caption"><?= ui_label('testPrinter') ?> — <strong><?= esc_html($saved['name']) ?></strong>.</p><?php endif;
}

function settings_screen(): void {
    if (!current_user_can('manage_woocommerce')) return;
    $notice = '';
    $error = '';
    try { $notice = finish_connection(); }
    catch (PrintError $exception) { $error = $exception; }
    $config = settings();
    $messages = ['saved' => 'saved', 'disconnected' => 'disconnected', 'language' => 'languageSaved'];
    $notice = $notice ?: ($messages[request_text($_GET['result'] ?? null)] ?? '');
    $printers = [];
    $printer_error = '';
    if ($config['id']) {
        try { $printers = account_printers($config); }
        catch (PrintError $exception) { $printer_error = $exception; }
    }
    $test = isset($_GET['test']) && wp_is_uuid($_GET['test']) ? get_transient('cpwoo_result_'.get_current_user_id().'_'.$_GET['test']) : false;
    ?>
    <div class="wrap cpwoo-ui cpwoo-settings" <?= ui_language_attributes() ?>>
        <div class="cpwoo-mast"><?php brand(); ?><div class="cpwoo-tools"><?php language_picker(); ?><?php if (getenv('CPWOO_MODE') === 'demo') : ?><span class="cpwoo-demo"><?= ui_label('demo') ?></span><?php endif; ?></div></div>
        <hr class="wp-header-end">
        <div class="cpwoo-card">
            <header class="cpwoo-hero"><div><h1><?= ui_label('orderPrinting') ?></h1><p><?= ui_label('intro') ?></p></div><?php integration_art(); ?></header>
            <div class="cpwoo-pane">
                <?php if ($notice) : ?><p class="cpwoo-feedback" role="status"><?= ui_label($notice) ?></p><?php endif; ?>
                <?php if ($error) : ?><p class="cpwoo-feedback cpwoo-error" role="alert"><?= ui_feedback($error) ?></p><?php endif; ?>
                <?php if ($test && $test['link'] === $config['id']) : ?><div class="cpwoo-feedback" role="status"><strong><?= ui_label('testAccepted') ?></strong> <?= esc_html($test['name']) ?> · <code><?= esc_html($test['job']) ?></code></div><?php endif; ?>
                <?php if ($config['id']) : ?>
                    <div class="cpwoo-account"><span class="cpwoo-tile"><?php ui_icon('account'); ?></span><div><span class="cpwoo-label"><?= ui_label('linkedAccount') ?></span><strong><?= esc_html($config['name']) ?></strong></div></div>
                    <div class="cpwoo-section-head"><h2><?= ui_label('printers') ?></h2><a class="cpwoo-refresh" href="<?= esc_url(setting_url()) ?>" aria-label="<?= esc_attr(ui_value('refreshFull')) ?>" data-cpwoo-aria="refreshFull"><?php ui_icon('refresh'); ?><?= ui_label('refresh') ?></a></div>
                    <?php if ($printer_error) : ?><p class="cpwoo-feedback cpwoo-error" role="alert"><?= ui_feedback($printer_error) ?></p>
                    <?php elseif ($config['printer'] && !isset($printers[$config['printer']])) : ?><p class="cpwoo-feedback cpwoo-warning"><?= ui_label('lost').' '.ui_label($printers ? 'pickOther' : 'agentRefresh') ?></p>
                    <?php endif; ?>
                    <?php if ($printers) : printer_picker($config, $printers);
                    elseif (!$printer_error) : ?><div class="cpwoo-empty"><?php ui_icon('printer'); ?><strong><?= ui_label('noPrinters') ?></strong></div><?php endif; ?>
                    <p class="cpwoo-help"><?= ui_label('agentHelp') ?> <a href="https://cloudprint.me/download-agent/" target="_blank" rel="noopener noreferrer"><?= ui_label('install') ?></a></p>
                <?php else : ?>
                    <h2><?= ui_label('setup') ?></h2><p class="cpwoo-intro"><?= ui_label('setupHelp') ?></p>
                    <?php account_controls($config); ?>
                <?php endif; ?>
            </div>
            <?php if (function_exists('wc_get_orders')) slip_editor(); ?>
            <?php print_language_settings(); ?>
            <?php if ($config['id']) : ?><details class="cpwoo-manage"><summary><?= ui_label('manage') ?></summary><div class="cpwoo-actions"><?php account_controls($config); ?></div></details><?php endif; ?>
        </div>
        <?php if (getenv('CPWOO_MODE') === 'demo') : ?><p class="cpwoo-footnote"><?= ui_label('demoHint') ?></p><?php endif; ?>
    </div>
    <?php
}

function print_language_settings(): void { ?>
    <section class="cpwoo-lang-settings" id="cpwoo-print-language"><h2><?= ui_label('printLanguage') ?></h2>
        <?php form_start('cpwoo_set_language'); ?>
        <input type="hidden" name="return_order" value="<?= request_id($_GET['return_order'] ?? null) ?>">
        <div class="cpwoo-actions"><?php language_picker(for_print: true); ?><button class="cpwoo-btn"><?= ui_label('saveLanguage') ?></button></div></form>
    </section>
<?php }

function handle_save(): never
{
    $config = settings();
    authorize_settings('cpwoo_save' . $config['id']);
    $printer = request_text($_POST['printer'] ?? null);
    try {
        if (!$config['id'] || !isset(account_printers($config)[$printer])) {
            throw new PrintError('accountPrinter');
        }
        save_settings($config, array_replace($config, ['printer' => $printer]));
        wp_safe_redirect(setting_url() . '&result=saved', 303);
        exit;
    } catch (PrintError $error) {
        report_error($error);
    }
}

function handle_test(): never
{
    $config = settings();
    $key = request_text($_POST['key'] ?? null);
    $language = request_text($_POST['language'] ?? null);
    authorize_settings('cpwoo_test' . $config['id'] . $config['printer'] . $key . $language);
    try {
        $result = test_print($config, $key, $language);
        set_transient('cpwoo_result_' . get_current_user_id() . '_' . $key, $result, 10 * MINUTE_IN_SECONDS);
        wp_safe_redirect(setting_url() . '&test=' . $key, 303);
        exit;
    } catch (PrintError $error) {
        report_error($error);
    }
}

function handle_set_language(): never
{
    authorize_settings('cpwoo_set_language');
    $language = request_text($_POST['print_language'] ?? null);
    if ($language !== 'auto' && !isset(\CPConnector\UI\LANGUAGES[$language])) {
        report_error(new PrintError('checkSettings'));
    }
    update_option('cpwoo_print_language', $language, false);
    if (get_option('cpwoo_print_language') !== $language) {
        report_error(new PrintError('storeSave'));
    }
    return_to_settings('language', 'print-language');
}
