<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap-wp-mock.php';
require_once dirname(__DIR__) . '/lib/wenpai-admin-ui/php/class-wenpai-admin-icons.php';
require_once dirname(__DIR__) . '/lib/wenpai-admin-ui/php/class-wenpai-admin-shell.php';
require_once dirname(__DIR__) . '/lib/wenpai-admin-ui/php/class-wenpai-admin-ui.php';
require_once dirname(__DIR__) . '/includes/Config.php';
require_once dirname(__DIR__) . '/includes/NetworkConfig.php';
require_once dirname(__DIR__) . '/includes/MultisiteStore.php';
require_once dirname(__DIR__) . '/includes/MultisiteUI.php';
require_once dirname(__DIR__) . '/includes/NetworkAdmin.php';
require_once dirname(__DIR__) . '/includes/Ecosystem.php';
require_once dirname(__DIR__) . '/includes/Setting-Page.php';

if (!defined('FEIMAIL_SMTP_VERSION')) {
    define('FEIMAIL_SMTP_VERSION', '1.1.1');
}
if (!defined('FEIMAIL_SMTP_PLUGIN_SLUG')) {
    define('FEIMAIL_SMTP_PLUGIN_SLUG', 'feimail-smtp');
}
if (!function_exists('feimail_smtp_setting_page_tabs')) {
    function feimail_smtp_setting_page_tabs() {
        return [
            'config'  => 'Config',
            'testing' => 'Testing',
            'logs'    => 'Logs',
            'help'    => '帮助',
        ];
    }
}
if (!function_exists('feimail_smtp_init_host_select')) {
    function feimail_smtp_init_host_select($host = '') {
        echo '<select id="configSelect"><option value="">Custom</option></select>';
    }
}
if (!function_exists('feimail_smtp_get_current_tab')) {
    function feimail_smtp_get_current_tab() {
        return 'config';
    }
}

$failed = 0;
$assert = static function (bool $cond, string $label) use (&$failed): void {
    if ($cond) {
        echo "ok  {$label}\n";
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL  {$label}\n");
};

// 1. Shell config provides brand name, SVG mark, current tab, and Chinese Help label
$shell = \FeiMailSmtp\Ecosystem::build_shell_config('config');
$assert(($shell['name'] ?? '') === '菲邮 SMTP', 'shell config sets name to 菲邮 SMTP');
$assert(strpos((string) ($shell['mark_html'] ?? ''), '<svg') !== false, 'shell config provides non-empty SVG mark_html');
$assert(($shell['current'] ?? '') === 'config', 'shell config sets current tab');
$assert(!empty($shell['home_url']), 'shell config sets home_url');

$help_tab = null;
foreach ($shell['tabs'] as $t) {
    if (($t['id'] ?? '') === 'help') {
        $help_tab = $t;
    }
}
$assert($help_tab !== null && ($help_tab['label'] ?? '') === '帮助', 'Help tab is localized to 帮助');

// 2. .po file fixes FeiMail -> feiMail and translates Help -> 帮助
$po = (string) file_get_contents(dirname(__DIR__) . '/languages/feimail-smtp-zh_CN.po');
$assert(strpos($po, '欢迎使用菲邮（feiMail）') !== false && strpos($po, '欢迎使用菲邮（FeiMail）') === false, '.po replaces FeiMail with feiMail');
$assert(strpos($po, 'msgid "Help"') !== false && strpos($po, 'msgstr "帮助"') !== false, '.po translates Help to 帮助');

// 3. S2 Unlock Gate: locked state, server-side guard, unlocked state, white-label
$wpcy_active = false;
add_filter('wenpai_is_wp_china_yes_active', static function () use (&$wpcy_active) {
    return $wpcy_active;
});

ob_start();
feimail_smtp_setting_page();
$locked_html = (string) ob_get_clean();

$assert(strpos($locked_html, 'styles-sync-tabs') === false, 'no duplicate inner .styles-sync-tabs rendered inside Wenpai_Admin_Shell');
$assert(strpos($locked_html, '菲邮 SMTP') !== false && strpos($locked_html, 'wenpai-mark') !== false, 'top bar renders 菲邮 SMTP brand and mark');
$assert(strpos($locked_html, 'data-wenpai-unlock-state="locked"') !== false, 'locked S2 unlock gate renders when wp-china-yes inactive');
$assert(strpos($locked_html, 'name="wpcy_health_sync"') !== false && strpos($locked_html, 'disabled="disabled"') !== false, 'wpcy_health_sync checkbox is disabled when locked');

// Server-side guard rejects forged POST when inactive
$rejected = \FeiMailSmtp\Ecosystem::sanitize_gated_wpcy_option(['wpcy_health_sync' => 'yes'], ['wpcy_health_sync' => '']);
$assert($rejected === '', 'server-side guard rejects forged wpcy_health_sync when wp-china-yes inactive');
$preserved = \FeiMailSmtp\Ecosystem::sanitize_gated_wpcy_option(['wpcy_health_sync' => ''], ['wpcy_health_sync' => 'yes']);
$assert($preserved === 'yes', 'server-side guard preserves stored wpcy_health_sync value when wp-china-yes inactive');

// Unlocked state when wp-china-yes active
$wpcy_active = true;
ob_start();
feimail_smtp_setting_page();
$unlocked_html = (string) ob_get_clean();
$assert(strpos($unlocked_html, 'data-wenpai-unlock-state="unlocked"') !== false && strpos($unlocked_html, '已联动') !== false, 'unlocked S2 gate shows unlocked state and 已联动 pill when active');
$assert(strpos($unlocked_html, 'disabled="disabled"') === false, 'wpcy_health_sync checkbox is enabled when wp-china-yes active');
$accepted = \FeiMailSmtp\Ecosystem::sanitize_gated_wpcy_option(['wpcy_health_sync' => 'yes'], ['wpcy_health_sync' => '']);
$assert($accepted === 'yes', 'server-side guard accepts wpcy_health_sync=yes when wp-china-yes active');

// White-label suppresses wpcy.com / wenpai.org external links
$wpcy_active = false;
$wl_gate = \Wenpai_Admin_UI::unlock_gate_html(['requires_plugin' => 'wp-china-yes', 'whitelabel' => true, 'inline' => true]);
$assert(strpos($wl_gate, 'wpcy.com') === false && strpos($wl_gate, 'wenpai.org') === false, 'whitelabel suppresses wpcy.com and wenpai.org links');

if ($failed > 0) {
    fwrite(STDERR, "{$failed} failed\n");
    exit(1);
}
echo "all passed\n";
