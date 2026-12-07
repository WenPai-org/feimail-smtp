<?php
/**
 * Offline unit tests for G-WPMU-03:
 * - Single-site zero regression & main plugin entrypoint compatibility
 * - Multisite network shared SMTP config layer, AES-256-GCM encrypted site_option & 5-tier precedence
 * - Subsite enforcement (no plaintext secret exposure, from_name override, full override, network default)
 * - 2 read-only diagnostic Abilities (feimail/status, feimail/recent-logs) permission denial & redaction
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap-wp-mock.php';
require_once dirname(__DIR__) . '/feimail-smtp.php';

use FeiMailSmtp\Db;
use FeiMailSmtp\NetworkAdmin;
use FeiMailSmtp\NetworkConfig;

$passed = 0;
$failed = 0;

function assert_true(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

echo "=== G-WPMU-03: feimail-smtp Multisite Network & Abilities Unit Tests ===\n";

// 1. Plugin header & legacy constant alias compatibility
$main_src = (string) file_get_contents(dirname(__DIR__) . '/feimail-smtp.php');
assert_true(stripos($main_src, 'mcp-adapter') === false, 'Main plugin header does NOT declare Requires Plugins: mcp-adapter');
assert_true(!preg_match('/^\s*\*\s*Network\s*:\s*true/mi', $main_src), 'Main plugin header retains single-site activation compatibility');
assert_true(defined('FEWMAIL_SMTP_VERSION') && FEWMAIL_SMTP_VERSION === FEIMAIL_SMTP_VERSION, 'Legacy FEWMAIL_SMTP_* constant aliases preserved untouched');

// 2. Single-site zero regression (including feimail_smtp_init PHPMailer hook)
$GLOBALS['__wp_mock']['multisite'] = false;
feimail_smtp_activate(false);
update_option('feimail_smtp_options', [
    'from'         => 'single@shop.example.com',
    'from_name'    => 'Single Shop',
    'host'         => 'smtp.single.example.com',
    'port'         => 587,
    'smtp_secure'  => 'tls',
    'smtp_auth'    => 'yes',
    'username'     => base64_encode('single_user'),
    'password'     => base64_encode('SingleS3cr3t!111'),
    'disable_logs' => '',
]);
update_option('feimail_smtp_stats', [
    'total_emails' => 20, 'successful_sends' => 19, 'failed_sends' => 1, 'last_send_time' => '2026-12-07 15:00:00',
]);

$single_public = NetworkConfig::resolve(false);
assert_true('single' === $single_public['mode'] && 'smtp.single.example.com' === $single_public['host'], 'Single-site resolves mode=single with site host');
assert_true(!isset($single_public['password']) && !isset($single_public['username']), 'Public resolve(false) strips username & password');

$mailer = new MockPHPMailer();
feimail_smtp_init($mailer);
assert_true('smtp.single.example.com' === $mailer->Host && 'single_user' === $mailer->Username && 'SingleS3cr3t!111' === $mailer->Password, 'Single-site feimail_smtp_init configures PHPMailer with decoded legacy base64 credentials');

// 3. Multisite Network Activation & Network Admin save gate (manage_network_options + nonce + AES-256-GCM)
$GLOBALS['__wp_mock']['multisite'] = true;
$GLOBALS['__wp_mock']['dbdelta_tables'] = [];
feimail_smtp_activate(true);
assert_true(in_array('wp_2_feimail_smtp_logs', $GLOBALS['__wp_mock']['dbdelta_tables'], true) && in_array('wp_3_feimail_smtp_logs', $GLOBALS['__wp_mock']['dbdelta_tables'], true), 'Network activation initializes log tables across all subsites');

do_action('network_admin_menu');
assert_true(isset($GLOBALS['__wp_mock']['menus'][NetworkAdmin::MENU_SLUG]) && 'manage_network_options' === $GLOBALS['__wp_mock']['menus'][NetworkAdmin::MENU_SLUG]['capability'], 'Network Admin menu registered under settings.php with manage_network_options');

$GLOBALS['__wp_mock']['caps']['manage_network_options'] = false;
$denied_save = NetworkAdmin::process_save([NetworkAdmin::NONCE_FIELD => wp_create_nonce(NetworkAdmin::NONCE_ACTION), 'enabled' => 'yes']);
assert_true(is_wp_error($denied_save) && 'feimail_network_forbidden' === $denied_save->get_error_code(), 'Network Admin save rejects user without manage_network_options');

$GLOBALS['__wp_mock']['caps']['manage_network_options'] = true;
$bad_nonce = NetworkAdmin::process_save([NetworkAdmin::NONCE_FIELD => 'invalid_nonce', 'enabled' => 'yes']);
assert_true(is_wp_error($bad_nonce) && 'feimail_network_bad_nonce' === $bad_nonce->get_error_code(), 'Network Admin save rejects invalid nonce');

$net_secret = 'NetMasterKey#2026$UltraSecret';
$saved_net = NetworkAdmin::process_save([
    NetworkAdmin::NONCE_FIELD => wp_create_nonce(NetworkAdmin::NONCE_ACTION),
    'enabled'                 => 'yes',
    'driver'                  => 'smtp',
    'host'                    => 'smtp.feimail.com',
    'port'                    => '465',
    'smtp_secure'             => 'ssl',
    'smtp_auth'               => 'yes',
    'username'                => 'network_mailer@feimail.com',
    'password'                => $net_secret,
    'from'                    => 'noreply@feimail.com',
    'from_name'               => 'FeiMail Network',
    'allow_subsite_override'  => 'none',
]);
assert_true(is_array($saved_net) && true === $saved_net['enabled'], 'Network Admin save succeeds for Super Admin with valid nonce');

$stored_site_opt = get_site_option(NetworkConfig::SITE_OPTION);
assert_true(NetworkConfig::is_encrypted($stored_site_opt['password']), 'Network password stored with enc:v1: AES-256-GCM prefix');
assert_true(strpos((string) json_encode($stored_site_opt), $net_secret) === false, 'Plaintext password absent from stored site_option');
assert_true(strpos((string) base64_decode(substr($stored_site_opt['password'], 7)), $net_secret) === false, 'Ciphertext payload is AES-256-GCM encrypted, not base64 plaintext');

// Re-save with blank password keeps existing encrypted password; tampered ciphertext fails auth tag
NetworkAdmin::process_save([
    NetworkAdmin::NONCE_FIELD => wp_create_nonce(NetworkAdmin::NONCE_ACTION),
    'enabled' => 'yes', 'host' => 'smtp.feimail.com', 'port' => '465', 'smtp_secure' => 'ssl',
    'smtp_auth' => 'yes', 'username' => 'network_mailer@feimail.com', 'password' => '',
    'from' => 'noreply@feimail.com', 'from_name' => 'FeiMail Network', 'allow_subsite_override' => 'none',
]);
assert_true($net_secret === NetworkConfig::decrypt_secret(get_site_option(NetworkConfig::SITE_OPTION)['password']), 'Blank password update preserves existing encrypted secret');
assert_true('' === NetworkConfig::decrypt_secret(substr($stored_site_opt['password'], 0, -4) . 'XXXX'), 'Tampered AES-256-GCM ciphertext rejected by auth tag');

ob_start();
NetworkAdmin::render_page();
$net_html = (string) ob_get_clean();
assert_true(strpos($net_html, $net_secret) === false && strpos($net_html, NetworkAdmin::SAVE_ACTION) !== false, 'Network Admin HTML renders edit.php action and zero plaintext secret');

// 4. Network Enforced mode on Subsite #2: inherits network config, blocks AJAX override, zero secret exposure
switch_to_blog(2);
update_option('feimail_smtp_options', [
    'from' => 'rogue@subsite2.test', 'from_name' => 'Subsite 2 Custom Name', 'host' => 'smtp.rogue.test',
    'port' => 2525, 'smtp_secure' => '', 'smtp_auth' => 'yes',
    'username' => base64_encode('sub2'), 'password' => base64_encode('sub2pass'), 'disable_logs' => '',
]);

$_POST = ['feimail_smtp_config-nonce' => wp_create_nonce('feimail_smtp_config'), 'host' => 'hack.test', 'from_name' => 'Hack'];
feimail_smtp_save_config();
assert_true(false === ($GLOBALS['__wp_mock']['last_json']['success'] ?? true), 'Subsite AJAX save blocked when network config is enforced');

$sub2_enforced = NetworkConfig::resolve(false);
assert_true('network_inherited' === $sub2_enforced['mode'] && 'smtp.feimail.com' === $sub2_enforced['host'] && 'FeiMail Network' === $sub2_enforced['from_name'], 'Network enforced mode ignores subsite host, from & from_name');
assert_true(!isset($sub2_enforced['password']) && strpos((string) json_encode($sub2_enforced), $net_secret) === false, 'Subsite public config exposes zero network secret');

$sub2_mailer = new MockPHPMailer();
feimail_smtp_init($sub2_mailer);
assert_true('smtp.feimail.com' === $sub2_mailer->Host && $net_secret === $sub2_mailer->Password, 'Subsite PHPMailer transport uses decrypted network credentials internally');

// 5. allow_subsite_override = 'from_name': subsite overrides from_name ONLY
NetworkConfig::save_network_options(array_merge(NetworkConfig::get_network_options(), ['allow_subsite_override' => 'from_name']));
$_POST = ['feimail_smtp_config-nonce' => wp_create_nonce('feimail_smtp_config'), 'from_name' => 'WenPai Store #2', 'host' => 'hijack.test', 'from' => 'hijack@test.com'];
feimail_smtp_save_config();
assert_true(true === ($GLOBALS['__wp_mock']['last_json']['success'] ?? false), 'Subsite AJAX save accepts from_name override under from_name policy');

$sub2_fn = NetworkConfig::resolve(false);
assert_true('subsite_override' === $sub2_fn['mode'] && 'from_name' === $sub2_fn['override_scope'] && 'WenPai Store #2' === $sub2_fn['from_name'], 'Subsite from_name override takes effect with mode=subsite_override');
assert_true('smtp.feimail.com' === $sub2_fn['host'] && 'noreply@feimail.com' === $sub2_fn['from'], 'Transport host & sender address remain locked to network under from_name policy');
assert_true(strpos((string) json_encode($sub2_fn), $net_secret) === false, 'Zero secret leaked under from_name override');

switch_to_blog(3);
assert_true('network_inherited' === NetworkConfig::resolve(false)['mode'], 'Unconfigured Subsite #3 falls back to network default');
restore_current_blog();

// 6. allow_subsite_override = 'full' & 5-tier wp-config.php constant priority
NetworkConfig::save_network_options(array_merge(NetworkConfig::get_network_options(), ['allow_subsite_override' => 'full']));
$sub2_full = NetworkConfig::resolve(false);
assert_true('subsite_override' === $sub2_full['mode'] && 'full' === $sub2_full['override_scope'] && 'smtp.rogue.test' === $sub2_full['host'], 'Full subsite override takes precedence over network default');

NetworkConfig::save_network_options(array_merge(NetworkConfig::get_network_options(), ['allow_subsite_override' => 'none']));
NetworkConfig::set_test_constants(['FEIMAIL_SMTP_HOST' => 'const-relay.feimail.internal', 'FEIMAIL_SMTP_PASSWORD' => 'ConstTopSecret!999']);
$const_cfg = NetworkConfig::resolve(false);
assert_true('const-relay.feimail.internal' === $const_cfg['host'] && strpos((string) json_encode($const_cfg), 'ConstTopSecret!999') === false, 'wp-config.php constant overrides network enforced config without leaking secret');
NetworkConfig::set_test_constants(null);

// 7. 2 Read-only Diagnostic Abilities (WP 6.9+ Core Abilities + wpbee_connect_external_tools)
do_action('wp_abilities_api_categories_init');
do_action('wp_abilities_api_init');
assert_true(wp_has_ability_category('feimail') && wp_has_ability('feimail/status') && wp_has_ability('feimail/recent-logs'), 'WP 6.9+ Core Abilities registered under category "feimail"');

$wpbee_tools = apply_filters('wpbee_connect_external_tools', []);
$name_regex = '/^[a-z0-9]+(-[a-z0-9]+)*\/[a-z0-9]+(-[a-z0-9]+)*$/';
foreach (['feimail/status', 'feimail/recent-logs'] as $tool_name) {
    $def = $wpbee_tools[$tool_name] ?? [];
    $ok = (1 === preg_match($name_regex, $tool_name))
        && ('feimail' === ($def['category'] ?? ''))
        && !empty($def['label']) && !empty($def['description'])
        && true === ($def['annotations']['readonly'] ?? null)
        && false === ($def['annotations']['destructive'] ?? null)
        && true === ($def['annotations']['idempotent'] ?? null)
        && ('object' === ($def['input_schema']['type'] ?? null))
        && (false === ($def['input_schema']['additionalProperties'] ?? null))
        && is_callable($def['permission_callback'] ?? null)
        && is_callable($def['execute_callback'] ?? null);
    assert_true($ok, "WPBee external tool contract strictly satisfied for {$tool_name}");
}
assert_true(true === apply_filters('wp_ability_validate_input', new WP_Error('invalid', 'null'), null, 'feimail/status'), 'Null input accepted for all-optional feimail/status GET calls');

// Permission denial without manage_options
$GLOBALS['__wp_mock']['caps']['manage_options'] = false;
assert_true(false === call_user_func($wpbee_tools['feimail/status']['permission_callback'], []), 'feimail/status denies user without manage_options');
assert_true(false === call_user_func($wpbee_tools['feimail/recent-logs']['permission_callback'], []), 'feimail/recent-logs denies user without manage_options');

// Authorized execution & strict redaction assertions
$GLOBALS['__wp_mock']['caps']['manage_options'] = true;
update_option('feimail_smtp_stats', ['total_emails' => 8, 'successful_sends' => 6, 'failed_sends' => 2, 'last_send_time' => '2026-12-07 16:25:00']);

$status_out = call_user_func($wpbee_tools['feimail/status']['execute_callback'], []);
$status_json = (string) json_encode($status_out);
assert_true('network_inherited' === $status_out['mode'] && 'smtp.feimail.com' === $status_out['host'] && 465 === $status_out['port'] && 'ssl' === $status_out['encryption'] && 75.0 === $status_out['stats']['success_rate'], 'feimail/status returns accurate mode, host, port, encryption & 75% success rate');
assert_true(strpos($status_json, $net_secret) === false && strpos($status_json, 'sub2pass') === false && strpos($status_json, 'enc:v1:') === false, 'feimail/status leaks zero plaintext password, API key, or ciphertext');

Db::create()->insert([
    'to'      => 'Alice Wang <alice.wang@vip.example.com>, jb@shop.cn',
    'subject' => '您的验证码 482910 重置链接 https://shop.example.com/reset?token=SubjTokenSecret',
    'message' => '<p>Full sensitive email body with password=BodySuperSecret777</p>',
    'headers' => 'Authorization: Bearer HeaderJwtSecret666',
    'error'   => '',
]);
Db::create()->insert([
    'to'      => 'bob@customer.org',
    'subject' => '订单支付通知 password=OrderSubjSecret999',
    'message' => 'Sensitive invoice body SecretInvoice555',
    'headers' => 'X-API-Key: MailHeaderApiKey444',
    'error'   => 'SMTP Error: 535 5.7.8 Authentication credentials invalid for password=SmtpErrLeak333',
]);
assert_true(2 === count($GLOBALS['wpdb']->tables['wp_2_feimail_smtp_logs'] ?? []), 'Db::create() isolates Subsite #2 logs into wp_2_feimail_smtp_logs');

$logs_out = call_user_func($wpbee_tools['feimail/recent-logs']['execute_callback'], ['page' => 1, 'per_page' => 10]);
$logs_json = (string) json_encode($logs_out, JSON_UNESCAPED_UNICODE);
assert_true(2 === $logs_out['total'] && 'failed' === $logs_out['items'][0]['status'] && 'SMTP_535' === $logs_out['items'][0]['error_code'] && 'b***b@customer.org' === $logs_out['items'][0]['recipient'], 'Failed log item masks recipient and extracts error_code=SMTP_535');
assert_true('sent' === $logs_out['items'][1]['status'] && null === $logs_out['items'][1]['error_code'] && 'a***g@vip.example.com, j***@shop.cn' === $logs_out['items'][1]['recipient'], 'Successful log item masks multiple recipients properly');

$leaked = array_filter([
    $net_secret, 'alice.wang@vip.example.com', 'jb@shop.cn', 'bob@customer.org', '482910',
    'SubjTokenSecret', 'BodySuperSecret777', 'HeaderJwtSecret666', 'OrderSubjSecret999', 'SecretInvoice555', 'MailHeaderApiKey444', 'SmtpErrLeak333',
], static fn($needle) => strpos($logs_json, $needle) !== false);
assert_true([] === $leaked, 'feimail/recent-logs leaks ZERO body, headers, unmasked emails, OTPs, or credentials');

$failed_only = call_user_func($wpbee_tools['feimail/recent-logs']['execute_callback'], ['page' => 1, 'per_page' => 1, 'status' => 'failed']);
assert_true(1 === $failed_only['total'] && 1 === count($failed_only['items']), 'feimail/recent-logs pagination & status filter work accurately');

// Real PHP define() constant override check (final step so global constant state does not affect prior cases)
define('FEIMAIL_SMTP_HOST', 'wpconfig-hardcoded.feimail.com');
define('FEIMAIL_SMTP_PASSWORD', 'WpConfigConstSecret!000');
$real_const_status = call_user_func($wpbee_tools['feimail/status']['execute_callback'], []);
assert_true('wpconfig-hardcoded.feimail.com' === $real_const_status['host'] && strpos((string) json_encode($real_const_status), 'WpConfigConstSecret!000') === false, 'Real PHP define(FEIMAIL_SMTP_*) overrides network enforced config with zero secret leak');

restore_current_blog();
echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
