<?php
declare(strict_types=1);

/**
 * Offline unit tests for FeiMail SMTP L0 ecosystem hooks, canonical URLs,
 * readme.txt metadata, D-54 help_page(), and affiliated_plugins() white-label hiding.
 */

require_once __DIR__ . '/bootstrap-wp-mock.php';
if (!function_exists('sanitize_html_class')) {
    function sanitize_html_class($class, $fallback = '') {
        $sanitized = preg_replace('|%[a-fA-F0-9][a-fA-F0-9]|', '', (string) $class);
        $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $sanitized);
        return '' === $sanitized ? (string) $fallback : $sanitized;
    }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
    }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($url) {
        return trim((string) $url);
    }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, $options = 0, $depth = 512) {
        return json_encode($data, $options, max(1, (int) $depth));
    }
}
if (!function_exists('wp_kses_allowed_html')) {
    function wp_kses_allowed_html($context = 'post') {
        return [];
    }
}
require_once dirname(__DIR__) . '/lib/wenpai-admin-ui/php/load.php';
if (function_exists('wenpai_admin_ui_boot')) {
    wenpai_admin_ui_boot();
}
require_once dirname(__DIR__) . '/includes/NetworkConfig.php';
require_once dirname(__DIR__) . '/includes/Ecosystem.php';

use FeiMailSmtp\Ecosystem;

$fails = 0;
$total = 0;

function assert_l0(bool $cond, string $label): void
{
    global $fails, $total;
    ++$total;
    if ($cond) {
        echo "  PASS: {$label}\n";
        return;
    }
    ++$fails;
    fwrite(STDERR, "  FAIL: {$label}\n");
}

// 1. Canonical URLs & readme.txt (Tested up to: 7.2, zero 404 wenpai.org/plugins/feimail-smtp).
$root = dirname(__DIR__);
$main_src = (string) file_get_contents($root . '/feimail-smtp.php');
$readme_path = $root . '/readme.txt';
$readme_src = is_file($readme_path) ? (string) file_get_contents($readme_path) : '';

assert_l0(false === strpos($main_src, 'https://wenpai.org/plugins/feimail-smtp'), 'feimail-smtp.php has zero 404 wenpai.org/plugins/feimail-smtp URLs');
assert_l0(false !== strpos($main_src, 'Plugin URI: https://feimail.com/'), 'feimail-smtp.php Plugin URI uses https://feimail.com/');
assert_l0(is_file($readme_path) && false !== strpos($readme_src, 'Tested up to: 7.2'), 'readme.txt exists and declares Tested up to: 7.2');

// 2. Initialize L0 ecosystem hooks.
Ecosystem::init();

// 3. wenpai_plugin_display default + white-label link stripping.
$default_display = Ecosystem::display_meta();
assert_l0('https://feimail.com/' === $default_display['homepage_url'] && false === $default_display['whitelabel'] && true === $default_display['show_promotions'], 'display_meta returns canonical URLs and promotions enabled by default');

$wl_cb = static function ($display, $slug = '') {
    if ('feimail-smtp' === $slug && is_array($display)) {
        $display['whitelabel'] = true;
        $display['brand'] = '企业邮件通道';
    }
    return $display;
};
add_filter('wenpai_plugin_display', $wl_cb, 10, 2);
$wl_display = Ecosystem::display_meta();
assert_l0('企业邮件通道' === $wl_display['brand'] && '' === $wl_display['homepage_url'] && '' === $wl_display['docs_url'] && '' === $wl_display['support_url'] && false === $wl_display['show_promotions'], 'wenpai_plugin_display strips all official feimail.com links under white-label');

// Reset filter for normal checks.
$GLOBALS['__wp_mock']['filters']['wenpai_plugin_display'] = [];
add_filter('wenpai_plugin_display', [Ecosystem::class, 'filter_whitelabel_links'], 99, 2);

// 4. Diagnostics & wpcy_service_status when unconfigured (warn state).
update_option('feimail_smtp_options', [
    'host'        => '',
    'port'        => 465,
    'smtp_secure' => 'ssl',
    'smtp_auth'   => 'yes',
    'username'    => 'secret-user@example.com',
    'password'    => 'SUPER-SECRET-SMTP-PASS-999',
    'from'        => 'private-sender@example.com',
]);
$diag_warn = apply_filters('wenpai_site_diagnostics', []);
$diag_alias = apply_filters('wenpai_admin_ui_site_diagnostics', []);
$svc_warn = apply_filters('wpcy_service_status', [], []);

assert_l0(isset($diag_warn['feimail-smtp']) && 'warn' === $diag_warn['feimail-smtp']['status'], 'wenpai_site_diagnostics reports warn when SMTP host unconfigured');
assert_l0(isset($diag_alias['feimail-smtp']) && $diag_alias['feimail-smtp']['status'] === $diag_warn['feimail-smtp']['status'], 'wenpai_admin_ui_site_diagnostics alias returns matching payload');
assert_l0(isset($svc_warn['feimail-smtp']) && 'warn' === $svc_warn['feimail-smtp']['state'] && '' !== $svc_warn['feimail-smtp']['action_url'], 'wpcy_service_status reports warn state with action_url when unconfigured');

// 5. Diagnostics & wpcy_service_status when configured (ok state) + zero-secret verification.
update_option('feimail_smtp_options', [
    'host'        => 'smtp.feimail.com',
    'port'        => 465,
    'smtp_secure' => 'ssl',
    'smtp_auth'   => 'yes',
    'username'    => 'secret-user@example.com',
    'password'    => 'SUPER-SECRET-SMTP-PASS-999',
    'from'        => 'private-sender@example.com',
]);
update_option('feimail_smtp_stats', ['successful_sends' => 12, 'failed_sends' => 1]);

$diag_ok = apply_filters('wenpai_site_diagnostics', []);
$svc_ok = apply_filters('wpcy_service_status', [], []);
$combined_json = (string) json_encode(['diag' => $diag_ok, 'svc' => $svc_ok]);

assert_l0(isset($diag_ok['feimail-smtp']) && 'ok' === $diag_ok['feimail-smtp']['status'], 'wenpai_site_diagnostics reports ok when SMTP host configured');
assert_l0(isset($svc_ok['feimail-smtp']) && 'ok' === $svc_ok['feimail-smtp']['state'], 'wpcy_service_status reports ok state when configured');
assert_l0(false === strpos($combined_json, 'SUPER-SECRET-SMTP-PASS-999') && false === strpos($combined_json, 'secret-user@example.com') && false === strpos($combined_json, 'private-sender@example.com'), 'diagnostics and wpcy_service_status leak ZERO SMTP passwords, usernames, or sender emails');

// 6. D-54 help_page() + affiliated_plugins() rendering (normal vs white-label).
ob_start();
Ecosystem::render_help_tab();
$help_html = (string) ob_get_clean();

assert_l0(false !== strpos($help_html, 'wenpai-help-page') && false !== strpos($help_html, 'SMTP 环境诊断摘要'), 'render_help_tab renders Wenpai_Admin_UI::help_page()');
assert_l0(false !== strpos($help_html, '文派叶子') && false !== strpos($help_html, '文派心思') && false !== strpos($help_html, '文派验证'), 'render_help_tab renders affiliated_plugins allowlist (wp-china-yes, wpmind, wpcaptcha)');
assert_l0(false === strpos($help_html, 'SUPER-SECRET-SMTP-PASS-999') && false === strpos($help_html, 'secret-user@example.com'), 'help_page diagnostics leak ZERO SMTP credentials');

add_filter('wenpai_plugin_display', $wl_cb, 10, 2);
ob_start();
Ecosystem::render_help_tab();
$wl_help_html = (string) ob_get_clean();
assert_l0(false === strpos($wl_help_html, 'feimail.com') && false === strpos($wl_help_html, 'wpcy.com'), 'render_help_tab hides official feimail.com and wpcy.com links under white-label');

echo "\nTotal L0/Help assertions: {$total}, Failed: {$fails}\n";
exit($fails > 0 ? 1 : 0);
