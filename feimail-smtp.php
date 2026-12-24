<?php
/*
 * Plugin Name: 菲邮 SMTP
 * Plugin URI: https://feimail.com/
 * Description: A WordPress email plugin that makes it convenient for users to configure SMTP settings.
 * Version: 1.1.1
 * Author: feiMail.com
 * Author URI: https://feimail.com/
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.2
 * Tested up to: 7.2
 * Requires PHP: 7.4
 * Text Domain: feimail-smtp
 * Update URI: https://updates.wenpai.net
 */

if (!defined('ABSPATH')) {
    exit;
}

define('FEIMAIL_SMTP_VERSION', '1.1.1');
define('FEIMAIL_SMTP_PLUGIN_SLUG', 'feimail-smtp');
define('FEIMAIL_SMTP_PLUGIN_PAGE', plugin_basename(dirname(__FILE__)) . '%2F' . basename(__FILE__));
define('FEIMAIL_SMTP_URL', plugins_url('/', __FILE__));
define('FEIMAIL_SMTP_ASSETS_URL', FEIMAIL_SMTP_URL . 'assets/');

// Legacy constant aliases for backward compatibility.
define('FEWMAIL_SMTP_VERSION', FEIMAIL_SMTP_VERSION);
define('FEWMAIL_SMTP_PLUGIN_SLUG', FEIMAIL_SMTP_PLUGIN_SLUG);
define('FEWMAIL_SMTP_PLUGIN_PAGE', FEIMAIL_SMTP_PLUGIN_PAGE);
define('FEWMAIL_SMTP_URL', FEIMAIL_SMTP_URL);
define('FEWMAIL_SMTP_ASSETS_URL', FEIMAIL_SMTP_ASSETS_URL);

// Register vendored WenPai dual-kernel (wenpai-admin-ui + wenpai-plugin-core) at top level.
$feimail_smtp_admin_ui_loader = __DIR__ . '/lib/wenpai-admin-ui/php/load.php';
if (is_readable($feimail_smtp_admin_ui_loader)) {
    require_once $feimail_smtp_admin_ui_loader;
}
$feimail_smtp_plugin_core_loader = __DIR__ . '/lib/wenpai-admin-ui/core/load.php';
if (is_readable($feimail_smtp_plugin_core_loader)) {
    require_once $feimail_smtp_plugin_core_loader;
}
unset($feimail_smtp_admin_ui_loader, $feimail_smtp_plugin_core_loader);

if (file_exists(dirname(__FILE__) . '/vendor/autoload.php')) {
    require_once dirname(__FILE__) . '/vendor/autoload.php';
}
require_once dirname(__FILE__) . '/includes/Db.php';
require_once dirname(__FILE__) . '/includes/Config.php';
require_once dirname(__FILE__) . '/includes/MultisiteStore.php';
require_once dirname(__FILE__) . '/includes/MultisiteUI.php';
require_once dirname(__FILE__) . '/includes/NetworkConfig.php';
require_once dirname(__FILE__) . '/includes/NetworkAdmin.php';
require_once dirname(__FILE__) . '/includes/Abilities.php';
require_once dirname(__FILE__) . '/includes/Telemetry.php';
require_once dirname(__FILE__) . '/includes/Ecosystem.php';
require_once dirname(__FILE__) . '/includes/AjaxLogs.php';
require_once dirname(__FILE__) . '/includes/Setting-Page.php';
require_once dirname(__FILE__) . '/includes/Demo/DemoCatalog.php';
require_once dirname(__FILE__) . '/includes/Demo/DemoFixtures.php';
require_once dirname(__FILE__) . '/includes/Demo/DemoCliCommand.php';

use FeiMailSmtp\Abilities;
use FeiMailSmtp\Ecosystem;
use FeiMailSmtp\Config;
use FeiMailSmtp\Db;
use FeiMailSmtp\NetworkAdmin;
use FeiMailSmtp\NetworkConfig;

NetworkAdmin::init();
Abilities::init();
Ecosystem::init();
add_action('plugins_loaded', static function () {
    \FeiMailSmtp\Telemetry::init();
    if (function_exists('is_multisite') && is_multisite()) {
        \FeiMailSmtp\MultisiteStore::register_cleanup_hook();
    }
}, 12);
if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
    \WP_CLI::add_command('feimail-smtp demo', '\FeiMailSmtp\Demo\DemoCliCommand');
}

register_activation_hook(__FILE__, 'feimail_smtp_activate');
if (function_exists('register_deactivation_hook')) {
    register_deactivation_hook(__FILE__, function () {
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook('feimail_smtp_auto_clear_logs');
            wp_clear_scheduled_hook('wenpai_core_usage_beacon_feimail_smtp');
        }
    });
}

add_action('init', 'feimail_smtp_load_textdomain', 1);
function feimail_smtp_load_textdomain() {
    load_plugin_textdomain('feimail-smtp', false, dirname(plugin_basename(__FILE__)) . '/languages/');
}


// [CC] 2026-11-12: fewmail→feimail 品牌更名迁移与增量升级（options / stats / 日志表 / 默认 30 天 TTL 清理）。
add_action('admin_init', 'feimail_smtp_maybe_upgrade');
function feimail_smtp_maybe_upgrade() {
    $migration_version = (int) get_option('feimail_smtp_migration_done', 0);
    if ($migration_version >= 2) {
        return;
    }
    global $wpdb;

    if ($migration_version < 1) {
        // 1) 旧前缀 option 全量搬新名；激活钩子已建的新默认值以旧值覆盖（旧数据为准）
        $old_options = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'fewmail\\_smtp\\_%'");
        foreach ((array) $old_options as $old_name) {
            $new_name = 'feimail' . substr($old_name, strlen('fewmail'));
            $autoload = in_array($new_name, ['feimail_smtp_stats', 'feimail_smtp_auto_clear_days'], true) ? false : true;
            update_option($new_name, get_option($old_name), $autoload);
        }

        // 2) 日志表：新表未建则直接改名；已建（激活钩子建了空表）则并入后删旧表
    $old_table = $wpdb->prefix . 'fewmail_smtp_logs';
    $new_table = $wpdb->prefix . 'feimail_smtp_logs';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old_table)) === $old_table) {
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $new_table)) !== $new_table) {
            $wpdb->query("RENAME TABLE {$old_table} TO {$new_table}");
        } else {
            $wpdb->query("INSERT INTO {$new_table} SELECT * FROM {$old_table}");
            $wpdb->query("DROP TABLE {$old_table}");
        }
    }

    }

    // 3) 通过标准 dbDelta() 对齐表结构（含 embeds 列）并启用默认 30 天日志清理调度
    feimail_smtp_install_table();
    feimail_smtp_ensure_auto_clear_scheduled();

    update_option('feimail_smtp_migration_done', 2, false);
}

function feimail_smtp_ensure_auto_clear_scheduled() {
    if (false === get_option('feimail_smtp_auto_clear_days', false)) {
        add_option('feimail_smtp_auto_clear_days', 30, '', false);
    }
    if (function_exists('wp_next_scheduled') && function_exists('wp_schedule_event')) {
        if (!wp_next_scheduled('feimail_smtp_auto_clear_logs')) {
            wp_schedule_event(time(), 'daily', 'feimail_smtp_auto_clear_logs');
        }
    }
}

function feimail_smtp_activate($network_wide = false) {
    ob_start();
    NetworkAdmin::activate((bool) $network_wide, function () {
        feimail_smtp_set_options();
        feimail_smtp_set_stats();
        feimail_smtp_ensure_auto_clear_scheduled();
    });
    $output = ob_get_contents();
    if (!empty($output)) {
        error_log('FeiMail SMTP Activation Output: ' . bin2hex($output));
    }
    ob_end_clean();
}


function feimail_smtp_set_options() {
    $options = [
        'from' => '',
        'from_name' => '',
        'host' => '',
        'port' => '',
        'smtp_secure' => '',
        'smtp_auth' => 'yes',
        'username' => '',
        'password' => '',
        'disable_logs' => '',
    ];
    if (!get_option('feimail_smtp_options')) {
        add_option('feimail_smtp_options', $options, '', 'yes');
    }
    feimail_smtp_install_table();
}

function feimail_smtp_set_stats() {
    $stats = [
        'total_emails' => 0,
        'successful_sends' => 0,
        'failed_sends' => 0,
        'last_send_time' => null
    ];
    if (!get_option('feimail_smtp_stats')) {
        add_option('feimail_smtp_stats', $stats, '', false);
    }
}

function feimail_smtp_install_table() {
    global $wpdb;
    $table_name      = $wpdb->prefix . 'feimail_smtp_logs';
    $charset_collate = $wpdb->get_charset_collate();
    $sql             = "CREATE TABLE {$table_name} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        timestamp timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `to` varchar(200) NOT NULL DEFAULT '0',
        subject varchar(200) NOT NULL DEFAULT '0',
        message text NULL,
        headers text NULL,
        error text NULL,
        embeds text NULL,
        PRIMARY KEY  (id)
    ) {$charset_collate};";
    if (!function_exists('dbDelta')) {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    }
    dbDelta($sql);
    if ($wpdb->last_error) {
        error_log('FeiMail SMTP table creation error: ' . $wpdb->last_error);
    }
}

function feimail_smtp_setting_page_tabs() {
    return [
        'config' => esc_html__('Config', 'feimail-smtp'),
        'testing' => esc_html__('Testing', 'feimail-smtp'),
        'logs' => esc_html__('Logs', 'feimail-smtp'),
        'help' => esc_html__('帮助', 'feimail-smtp'),
    ];
}

function feimail_smtp_get_current_tab() {
    $tabs = feimail_smtp_setting_page_tabs();
    $current = sanitize_text_field($_GET['tab'] ?? 'config');
    return !isset($tabs[$current]) ? 'config' : $current;
}

add_action('admin_menu', 'feimail_smtp_add_setting_page');
add_filter('wp_mail', 'feimail_smtp_log_mails', PHP_INT_MAX);
add_action('wp_mail_failed', 'feimail_smtp_update_failed_status', PHP_INT_MAX);
add_action('wp_mail_succeeded', 'feimail_smtp_update_success_status');

function feimail_smtp_log_mails($parts) {
    $resolved = NetworkConfig::resolve(false);
    if ('yes' === ($resolved['disable_logs'] ?? '')) {
        Db::$id = null;
        return $parts;
    }
    $data = $parts;
    unset($data['attachments']);
    $stats = get_option('feimail_smtp_stats', []);
    $stats = is_array($stats) ? $stats : [];
    $stats['total_emails'] = ($stats['total_emails'] ?? 0) + 1;
    update_option('feimail_smtp_stats', $stats, false);
    Db::$id = Db::create()->insert($data);
    return $parts;
}

function feimail_smtp_update_failed_status($wp_error) {
    Db::$phpmailer_error = $wp_error;
    $resolved = NetworkConfig::resolve(false);
    $stats = get_option('feimail_smtp_stats', []);
    $stats = is_array($stats) ? $stats : [];
    $stats['failed_sends'] = ($stats['failed_sends'] ?? 0) + 1;
    $stats['last_send_time'] = current_time('mysql');
    update_option('feimail_smtp_stats', $stats, false);
    if ('yes' !== ($resolved['disable_logs'] ?? '')) {
        $data = $wp_error->get_error_data('wp_mail_failed');
        unset($data['phpmailer_exception_code']);
        unset($data['attachments']);
        $data['error'] = $wp_error->get_error_message();
        if (!is_numeric(Db::$id)) {
            Db::create()->insert($data);
        } else {
            Db::create()->update($data, ['id' => Db::$id]);
        }
    }
}

function feimail_smtp_update_success_status($mail_data) {
    $stats = get_option('feimail_smtp_stats', []);
    $stats['successful_sends'] = ($stats['successful_sends'] ?? 0) + 1;
    $stats['last_send_time'] = current_time('mysql');
    update_option('feimail_smtp_stats', $stats, false);
}

add_action('phpmailer_init', 'feimail_smtp_init');
function feimail_smtp_init($phpmailer) {
    $options = NetworkConfig::resolve(true);
    if (!is_email($options['from']) || empty($options['host'])) {
        return;
    }
    $phpmailer->Timeout = 5;
    $phpmailer->Mailer = 'smtp';
    $phpmailer->From = $options['from'];
    $phpmailer->FromName = $options['from_name'];
    $phpmailer->Sender = $phpmailer->From;
    $phpmailer->AddReplyTo($phpmailer->From, $phpmailer->FromName);
    $phpmailer->Host = $options['host'];
    $phpmailer->SMTPAuth = 'yes' === $options['smtp_auth'];
    $phpmailer->Port = $options['port'];
    $phpmailer->SMTPSecure = $options['smtp_secure'];
    if ($phpmailer->SMTPAuth) {
        $phpmailer->Username = $options['username'];
        $phpmailer->Password = $options['password'];
    }
}

function feimail_smtp_check_credentials($options = []) {
    if (!is_admin()) return false;
    if (empty($options)) $options = get_option('feimail_smtp_options');
    $keys = ['username', 'password', 'host', 'port', 'smtp_auth'];
    foreach ($keys as $key) {
        if (empty($options[$key])) return false;
    }
    global $phpmailer;
    if (!($phpmailer instanceof PHPMailer\PHPMailer\PHPMailer)) {
        require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
        require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
        require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
        $phpmailer = new PHPMailer\PHPMailer\PHPMailer(true);
    }
    $smtp = $phpmailer->getSMTPInstance();
    $smtp->Timeout = 5;
    $phpmailer->Timeout = 5;
    $phpmailer->Mailer = 'smtp';
    $phpmailer->Host = $options['host'];
    $phpmailer->SMTPAuth = 'yes' === $options['smtp_auth'];
    $phpmailer->Port = $options['port'];
    $phpmailer->SMTPKeepAlive = false;
    if ($phpmailer->SMTPAuth) {
        $phpmailer->Username = base64_decode($options['username']);
        $phpmailer->Password = base64_decode($options['password']);
    }
    $phpmailer->SMTPSecure = $options['smtp_secure'];
    try {
        return $phpmailer->smtpConnect();
    } catch (Throwable $e) {
        error_log('FeiMail SMTP credential check failed: ' . $e->getMessage());
        return false;
    }
}

function feimail_smtp_plugin_action_links($links, $file) {
    if ($file == urldecode(FEIMAIL_SMTP_PLUGIN_PAGE)) {
        $page = FEIMAIL_SMTP_PLUGIN_SLUG;
        $url = class_exists('Wenpai_Admin_Menu', false) ? \Wenpai_Admin_Menu::url($page) : admin_url('options-general.php?page=' . $page);
        $links[] = "<a href='" . esc_url($url) . "'>" . esc_html__('设置', 'feimail-smtp') . "</a>";
    }
    return $links;
}
add_filter('plugin_action_links', 'feimail_smtp_plugin_action_links', 10, 2);

function feimail_smtp_add_setting_page() {
    if (class_exists('\FeiMailSmtp\MultisiteStore', false) && \FeiMailSmtp\MultisiteStore::should_hide_subsite_menu()) {
        return;
    }
    if (class_exists('Wenpai_Admin_Menu', false)) {
        \Wenpai_Admin_Menu::register(array(
            'slug'       => FEIMAIL_SMTP_PLUGIN_SLUG,
            'label'      => esc_html__('菲邮', 'feimail-smtp'),
            'title'      => esc_html__('菲邮 SMTP', 'feimail-smtp'),
            'capability' => 'manage_options',
            'render'     => 'feimail_smtp_setting_page',
        ));
        return;
    }
    add_options_page(
        esc_html__('菲邮 SMTP', 'feimail-smtp'),
        esc_html__('菲邮', 'feimail-smtp'),
        'manage_options',
        FEIMAIL_SMTP_PLUGIN_SLUG,
        'feimail_smtp_setting_page'
    );
}

function feimail_smtp_init_host_select() {
    $lists = Config::lists();
    $html = '<select id="configSelect" class="regular-text">';
    $html .= "<option value='' data-host='' data-port='' data-secure=''>" . esc_html__('Select a provider', 'feimail-smtp') . "</option>";

    foreach ($lists as $group_key => $group) {
        $html .= "<optgroup label='" . esc_attr($group['label']) . "'>";
        foreach ($group['services'] as $key => $value) {
            $secure = isset($value['secure']) && $value['secure'] ? 'ssl' : '';
            $provider_key = sanitize_title($key);
            $html .= "<option value='{$provider_key}' data-host='{$value['host']}' data-port='{$value['port']}' data-secure='{$secure}' data-provider-name='" . esc_attr($key) . "'>{$key}</option>";
        }
        $html .= "</optgroup>";
    }
    $html .= '</select>';
    $html .= '<div id="provider-info" style="margin-top: 5px;">';
    $html .= '<span id="provider-link"></span>';
    $html .= '<p id="provider-tip" style="color: #646970; font-size: 12px; margin: 5px 0 0 0;"></p>';
    $html .= '</div>';

    echo wp_kses($html, [
        'select' => ['id' => [], 'class' => []],
        'optgroup' => ['label' => []],
        'option' => ['value' => [], 'data-host' => [], 'data-port' => [], 'data-secure' => [], 'data-provider-name' => []],
        'div' => ['id' => [], 'style' => []],
        'span' => ['id' => []],
        'p' => ['id' => [], 'style' => []],
    ]);
}

add_action('wp_ajax_feimail_smtp_save_config', 'feimail_smtp_save_config');
add_action('wp_ajax_feimail_smtp_test_email', 'feimail_smtp_test_email');
add_action('admin_enqueue_scripts', 'feimail_smtp_enqueue_scripts');

function feimail_smtp_enqueue_scripts() {
    $screen = get_current_screen();
    if (!$screen) return;
    if (strpos($screen->id, 'feimail-smtp') !== false) {
        wp_enqueue_style('datatable', FEIMAIL_SMTP_ASSETS_URL . 'datatables.min.css', [], FEIMAIL_SMTP_VERSION);
        wp_register_script('datatable', FEIMAIL_SMTP_ASSETS_URL . 'datatables.min.js', ['jquery'], FEIMAIL_SMTP_VERSION, true);
        wp_localize_script('datatable', 'feimail_smtp', ['ajaxurl' => admin_url('admin-ajax.php')]);
        wp_enqueue_script('datatable');
    }
}

function feimail_smtp_save_config() {
    check_ajax_referer('feimail_smtp_config', 'feimail_smtp_config-nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => esc_html__('Insufficient privileges!', 'feimail-smtp')]);
        return;
    }
    if (NetworkAdmin::maybe_handle_subsite_ajax_save($_POST)) {
        return;
    }
    $options = [];
    $options['from'] = sanitize_email(wp_unslash(trim($_POST['from'])));
    $options['from_name'] = sanitize_text_field(trim($_POST['from_name']));
    $options['host'] = sanitize_text_field(wp_unslash(trim($_POST['host'])));
    $options['smtp_secure'] = sanitize_text_field(wp_unslash(trim($_POST['smtp_secure'])));
    $options['port'] = is_numeric(trim($_POST['port'])) ? absint(trim($_POST['port'])) : '';
    $options['smtp_auth'] = sanitize_text_field(wp_unslash(trim($_POST['smtp_auth'])));
    $options['username'] = base64_encode(sanitize_text_field(wp_unslash(trim($_POST['username']))));
    $options['password'] = base64_encode(sanitize_text_field(trim($_POST['password'])));
    $options['disable_logs'] = isset($_POST['disable_logs']) ? 'yes' : '';
    $existing_site_opts = get_option('feimail_smtp_options', []);
    $existing_arr = is_array($existing_site_opts) ? $existing_site_opts : [];
    $options['wpcy_health_sync'] = \FeiMailSmtp\Ecosystem::sanitize_gated_wpcy_option($_POST, $existing_arr);
    $options = \FeiMailSmtp\MultisiteStore::enforce_subsite_options($options, $existing_arr);
    update_option('feimail_smtp_options', $options);
    if (feimail_smtp_check_credentials($options)) {
        wp_send_json_success(['message' => esc_html__('Configuration saved successfully!', 'feimail-smtp')]);
    } else {
        wp_send_json_error(['message' => esc_html__('Configuration error, please check and resave!', 'feimail-smtp')]);
    }
}

function feimail_smtp_test_email() {
    check_ajax_referer('feimail_smtp_testing', 'feimail_smtp_testing-nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => esc_html__('Insufficient privileges!', 'feimail-smtp')]);
        return;
    }
    $to = sanitize_email(wp_unslash(trim($_POST['to'])));
    $subject = sanitize_text_field(trim($_POST['subject']));
    $message = sanitize_textarea_field(trim($_POST['message']));
    if (!empty($to) && is_email($to) && !empty($subject) && !empty($message)) {
        global $phpmailer;
        if (!($phpmailer instanceof PHPMailer\PHPMailer\PHPMailer)) {
            require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
            require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
            require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
            $phpmailer = new PHPMailer\PHPMailer\PHPMailer(true);
        }
        $phpmailer->Timeout = 5;
        try {
            $result = wp_mail($to, $subject, $message);
            if ($result === true) {
                wp_send_json_success(['message' => esc_html__('Email sent!', 'feimail-smtp')]);
            } else {
                $error = Db::$phpmailer_error ? Db::$phpmailer_error->get_error_message() : esc_html__('Email failed to send.', 'feimail-smtp');
                wp_send_json_error(['message' => $error]);
            }
        } catch (Exception $e) {
            wp_send_json_error(['message' => esc_html__('SMTP connection failed: ' . $e->getMessage(), 'feimail-smtp')]);
        }
    } else {
        wp_send_json_error(['message' => esc_html__('Fields are not filled in or there is an error.', 'feimail-smtp')]);
    }
}

// Register WenPai Cloud Bridge self-updater via WenPai\PluginCore\Updater\UpdaterClient.
add_action('plugins_loaded', 'feimail_smtp_init_updater', 10);
function feimail_smtp_init_updater() {
    if (defined('FEIMAIL_SMTP_TESTING') && FEIMAIL_SMTP_TESTING) {
        return null;
    }
    if (!class_exists('\WenPai\PluginCore\Updater\UpdaterClient')) {
        return null;
    }
    $plugin_file = function_exists('plugin_basename')
        ? plugin_basename(__FILE__)
        : 'feimail-smtp/feimail-smtp.php';
    $updater = new \WenPai\PluginCore\Updater\UpdaterClient(
        $plugin_file,
        FEIMAIL_SMTP_VERSION,
        [
            'slug'     => FEIMAIL_SMTP_PLUGIN_SLUG,
            'home_url' => 'https://feimail.com/',
            'api_url'  => 'https://updates.wenpai.net/api/v1',
        ]
    );
    $updater->register();
    return $updater;
}
