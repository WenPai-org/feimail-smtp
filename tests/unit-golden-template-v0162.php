<?php
/**
 * Offline unit tests for Wave S3-B Golden Template (v0.16.2 + core v0.2.0) on FeiMail SMTP:
 * - SuiteRegistrar M1 registration & D-54 UsageBeacon opt-in (strictly default OFF, zero PII/secrets)
 * - Multisite M1 (MultisiteOptionStore, scope banner, provenance badges, inline lock toggles, tamper-proof lock, hide-subsite-menu, wp_delete_site cleanup)
 * - Standard Demo-Data Fixture Pack (DEMO-STD-2026-21: prod guard, idempotent seed/reset, zero residue)
 * - Declarative .tushuo/feimail-smtp.json & <= 500L / <= 320L file budgets
 */

declare(strict_types=1);

define('WENPAI_CORE_UNIT_TEST', true);

require_once __DIR__ . '/bootstrap-wp-mock.php';

$GLOBALS['__wp_mock']['env_type'] = 'local';
$GLOBALS['__wp_mock']['is_network_admin'] = false;
$GLOBALS['__wp_mock']['crons'] = [];

if (!function_exists('wp_get_environment_type')) {
    function wp_get_environment_type(): string {
        return (string) ($GLOBALS['__wp_mock']['env_type'] ?? 'local');
    }
}
if (!function_exists('is_network_admin')) {
    function is_network_admin(): bool {
        return !empty($GLOBALS['__wp_mock']['is_network_admin']);
    }
}
if (!function_exists('is_super_admin')) {
    function is_super_admin(): bool {
        return !empty($GLOBALS['__wp_mock']['caps']['manage_network_options']);
    }
}
if (!function_exists('get_site')) {
    function get_site($blog_id) {
        $bid = (int) $blog_id;
        return in_array($bid, $GLOBALS['__wp_mock']['site_ids'], true)
            ? (object) ['blog_id' => $bid, 'domain' => "site{$bid}.invalid", 'path' => '/']
            : null;
    }
}
if (!function_exists('delete_blog_option')) {
    function delete_blog_option(int $blog_id, string $name): bool {
        unset($GLOBALS['__wp_mock']['options'][$blog_id][$name]);
        return true;
    }
}
if (!function_exists('delete_site_option')) {
    function delete_site_option(string $name): bool {
        unset($GLOBALS['__wp_mock']['site_options'][$name]);
        return true;
    }
}
if (!function_exists('wp_clear_scheduled_hook')) {
    function wp_clear_scheduled_hook(string $hook): int {
        unset($GLOBALS['__wp_mock']['crons'][$hook]);
        return 1;
    }
}
if (!function_exists('home_url')) {
    function home_url(string $path = ''): string {
        return 'https://feimail-demo-site.invalid/' . ltrim($path, '/');
    }
}
if (!function_exists('get_locale')) {
    function get_locale(): string {
        return 'zh_CN';
    }
}
if (!function_exists('get_bloginfo')) {
    function get_bloginfo(string $show = ''): string {
        return 'version' === $show ? '6.8' : '示例站点';
    }
}
if (!function_exists('sanitize_html_class')) {
    function sanitize_html_class(string $cls): string {
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '', $cls);
    }
}
if (!function_exists('wp_parse_args')) {
    function wp_parse_args($args, array $defaults = []): array {
        return is_array($args) ? array_merge($defaults, $args) : $defaults;
    }
}
if (!function_exists('disabled')) {
    function disabled($disabled, $current = true, $display = true): string {
        $out = ((string) $disabled === (string) $current) ? ' disabled="disabled"' : '';
        if ($display) {
            echo $out;
        }
        return $out;
    }
}

require_once dirname(__DIR__) . '/feimail-smtp.php';
do_action('plugins_loaded');

use FeiMailSmtp\Demo\DemoFixtures;
use FeiMailSmtp\Ecosystem;
use FeiMailSmtp\MultisiteStore;
use FeiMailSmtp\MultisiteUI;
use FeiMailSmtp\NetworkAdmin;
use FeiMailSmtp\NetworkConfig;
use FeiMailSmtp\Telemetry;

$passed = 0;
$failed = 0;
$assert = static function (bool $cond, string $msg) use (&$passed, &$failed): void {
    if ($cond) {
        ++$passed;
    } else {
        ++$failed;
        fwrite(STDERR, "FAIL: {$msg}\n");
    }
};

// === 1. SuiteRegistrar & D-54 UsageBeacon Opt-In ===
Telemetry::init();
$meta = \WenPai\PluginCore\Ecosystem\SuiteRegistrar::display_meta('feimail-smtp');
$assert('菲邮 SMTP' === $meta['name'] && 'https://wpcy.com/document' === $meta['docs_url'], 'SuiteRegistrar registers feimail-smtp with wpcy.com docs URL');

$beacon = \WenPai\PluginCore\Ecosystem\SuiteRegistrar::beacon('feimail-smtp');
$assert(null !== $beacon, 'SuiteRegistrar attaches UsageBeacon for feimail-smtp');
$assert(false === Telemetry::is_opted_in(), 'Telemetry opt-in defaults strictly to OFF');
$assert(null !== $beacon && false === $beacon->is_opted_in() && false === $beacon->can_send(), 'UsageBeacon cannot send when opt-in is default OFF');

$diag = apply_filters('wenpai_site_diagnostics', []);
$assert(isset($diag['feimail-smtp']['multisite']['profile']) && 'M1' === $diag['feimail-smtp']['multisite']['profile'], 'SuiteRegistrar diagnostics reports multisite profile M1');

ob_start();
Ecosystem::render_help_tab();
$help_html = (string) ob_get_clean();
$assert(false !== strpos($help_html, 'data-wenpai-telemetry-card="1"'), 'Help page renders D-54 telemetry card');
$assert(false !== strpos($help_html, 'data-wenpai-telemetry-toggle="1"') && false === strpos($help_html, 'updates.wenpai.net'), 'Help page renders telemetry toggle without exposing internal updates.wenpai.net endpoint');
$assert(false === strpos($help_html, 'checked="checked"'), 'Help page telemetry toggle is unchecked by default');

$wl_cb = static function ($d, $slug = '') {
    if ('feimail-smtp' === $slug && is_array($d)) {
        $d['whitelabel'] = true;
        $d['hide_links'] = true;
    }
    return $d;
};
add_filter('wenpai_plugin_display', $wl_cb, 10, 2);
ob_start();
Ecosystem::render_help_tab();
$wl_help_html = (string) ob_get_clean();
$GLOBALS['__wp_mock']['filters']['wenpai_plugin_display'] = [];
Telemetry::reset_for_tests();
\WenPai\PluginCore\Ecosystem\SuiteRegistrar::reset_for_tests();
Telemetry::init();
add_filter('wenpai_plugin_display', [Ecosystem::class, 'filter_whitelabel_links'], 99, 2);
$assert(false === strpos($wl_help_html, 'data-wenpai-telemetry-card="1"'), 'White-label mode suppresses D-54 telemetry card');

update_option('feimail_smtp_options', [
    'host'        => 'smtp.feimail.invalid',
    'port'        => 465,
    'smtp_secure' => 'ssl',
    'smtp_auth'   => 'yes',
    'username'    => base64_encode('private-admin@feimail-demo-site.invalid'),
    'password'    => base64_encode('TOP-SECRET-AUTH-CODE-888'),
    'from'        => 'private-admin@feimail-demo-site.invalid',
]);
$beacon = \WenPai\PluginCore\Ecosystem\SuiteRegistrar::beacon('feimail-smtp');
Telemetry::set_opt_in(true);
$assert(true === Telemetry::is_opted_in() && null !== $beacon && true === $beacon->is_opted_in(), 'Telemetry::set_opt_in(true) enables UsageBeacon');
$payload = null !== $beacon ? $beacon->build_payload() : [];
$payload_json = (string) json_encode($payload);
$assert(
    false === strpos($payload_json, 'feimail-demo-site.invalid')
    && false === strpos($payload_json, 'TOP-SECRET-AUTH-CODE-888')
    && false === strpos($payload_json, '@'),
    'UsageBeacon payload contains zero domain, email, or SMTP password PII'
);
Telemetry::set_opt_in(false);

// === 2. Multisite M1 (MULTISITE-STD-2026-20) ===
$GLOBALS['__wp_mock']['multisite'] = true;
$GLOBALS['__wp_mock']['is_network_admin'] = true;
$GLOBALS['__wp_mock']['caps']['manage_network_options'] = true;

$store = MultisiteStore::store(true);
$assert(
    null !== $store && \WenPai\PluginCore\Storage\MultisiteOptionStore::MODE_NETWORK_DEFAULT_SITE_OVERRIDE === $store->get_mode(),
    'MultisiteStore uses M1 MODE_NETWORK_DEFAULT_SITE_OVERRIDE'
);

NetworkAdmin::process_save([
    NetworkAdmin::NONCE_FIELD => wp_create_nonce(NetworkAdmin::NONCE_ACTION),
    'enabled'                 => 'yes',
    'driver'                  => 'smtp',
    'host'                    => 'smtp.network-default.invalid',
    'port'                    => '465',
    'smtp_secure'             => 'ssl',
    'smtp_auth'               => 'yes',
    'from'                    => 'noreply@network-default.invalid',
    'from_name'               => '文派多站点统一通知',
    'allow_subsite_override'  => 'full',
    '_wenpai_lock_scope'      => 'network',
    '_wenpai_locked_keys'     => ['port', 'smtp_secure'],
]);
$assert(in_array('port', MultisiteStore::get_locked_keys(), true) && in_array('smtp_secure', MultisiteStore::get_locked_keys(), true), 'Fine-grained locked keys persisted via MultisiteStore');

ob_start();
NetworkAdmin::render_page();
$net_html = (string) ob_get_clean();
$assert(false !== strpos($net_html, 'wenpai-app'), 'Network Admin page renders inside .wenpai-app');
$assert(false !== strpos($net_html, 'data-wenpai-ms-scope="network"'), 'Network Admin page renders multisite_scope_banner (network)');
$assert(false !== strpos($net_html, 'data-wenpai-ms-hide-menu="1"'), 'Network Admin page renders network_hide_subsite_menu_row');
$assert(false !== strpos($net_html, 'data-wenpai-ms-lock-key="host"') && false !== strpos($net_html, 'data-wenpai-ms-lock-key="port"'), 'Network Admin page renders inline network_lock_toggle controls');

// Server-side tamper protection on subsite #2 when port & smtp_secure are locked under full override policy
$GLOBALS['__wp_mock']['is_network_admin'] = false;
switch_to_blog(2);
$enforced_sub = MultisiteStore::enforce_subsite_options(
    [
        'from'         => 'sub2@example-sub.invalid',
        'from_name'    => '子站独立名称',
        'host'         => 'smtp.sub2-custom.invalid',
        'port'         => 2525,
        'smtp_secure'  => 'tls',
        'smtp_auth'    => 'yes',
        'username'     => '',
        'password'     => '',
        'disable_logs' => '',
    ],
    [
        'port'        => 465,
        'smtp_secure' => 'ssl',
    ]
);
$assert(465 === $enforced_sub['port'] && 'ssl' === $enforced_sub['smtp_secure'] && 'smtp.sub2-custom.invalid' === $enforced_sub['host'], 'Server-side lock protection blocks subsite tamper of locked port/smtp_secure while allowing unlocked host');
update_option('feimail_smtp_options', array_merge($enforced_sub, ['port' => 2525]));
$resolved_sub2 = NetworkConfig::resolve(false);
$assert(465 === $resolved_sub2['port'] && 'smtp.sub2-custom.invalid' === $resolved_sub2['host'], 'NetworkConfig::resolve enforces locked port from network even if subsite DB was tampered');

// Provenance badges on subsite setting page (all 3 states: 全网锁定, 子站自定义, 继承全网)
$assert('network_locked' === MultisiteUI::field_provenance('port'), 'Locked port resolves to network_locked');
$assert('site_override' === MultisiteUI::field_provenance('host'), 'Custom subsite host resolves to site_override');
$assert('network_default' === MultisiteUI::field_provenance('disable_logs'), 'Unchanged disable_logs resolves to network_default');

ob_start();
feimail_smtp_setting_page();
$sub_page_html = (string) ob_get_clean();
$assert(false !== strpos($sub_page_html, 'data-wenpai-ms-scope="site"'), 'Subsite page renders multisite_scope_banner (site)');
$assert(false !== strpos($sub_page_html, '全网锁定') && false !== strpos($sub_page_html, '子站自定义') && false !== strpos($sub_page_html, '继承全网'), 'Subsite page renders 全网锁定, 子站自定义, and 继承全网 provenance badges');
restore_current_blog();

// Subsite menu hide policy
$GLOBALS['__wp_mock']['caps']['manage_network_options'] = true;
MultisiteStore::set_subsite_menu_hidden(true);
$assert(true === MultisiteStore::is_subsite_menu_hidden(), 'is_subsite_menu_hidden returns true when enabled');

$GLOBALS['__wp_mock']['caps']['manage_network_options'] = false;
$assert(true === MultisiteStore::should_hide_subsite_menu(), 'should_hide_subsite_menu is true for subsite admin');
$GLOBALS['__wp_mock']['menus'] = [];
feimail_smtp_add_setting_page();
$assert(!isset($GLOBALS['__wp_mock']['menus']['feimail-smtp']), 'Subsite SMTP menu is hidden for subsite admin when policy is enabled');

$GLOBALS['__wp_mock']['caps']['manage_network_options'] = true;
$assert(false === MultisiteStore::should_hide_subsite_menu(), 'Super Admin retains subsite menu visibility');
MultisiteStore::set_subsite_menu_hidden(false);

// wp_delete_site cleanup hook
MultisiteStore::reset_for_tests();
MultisiteStore::register_cleanup_hook();
$GLOBALS['__wp_mock']['options'][2]['feimail_smtp_options'] = ['host' => 'old'];
$GLOBALS['__wp_mock']['options'][2]['feimail_smtp_ms_store'] = ['host' => 'old'];
do_action('wp_delete_site', (object) ['blog_id' => 2]);
$assert(
    !isset($GLOBALS['__wp_mock']['options'][2]['feimail_smtp_options'])
    && !isset($GLOBALS['__wp_mock']['options'][2]['feimail_smtp_ms_store']),
    'wp_delete_site hook cleans deleted blog FeiMail options'
);

// === 3. DemoFixtures (DEMO-STD-2026-21) ===
$GLOBALS['__wp_mock']['multisite'] = false;
$GLOBALS['__wp_mock']['options'] = [
    1 => [
        'feimail_smtp_options' => [
            'from'         => 'origin@my-site.invalid',
            'from_name'    => '原始站点名称',
            'host'         => 'smtp.origin.invalid',
            'port'         => 587,
            'smtp_secure'  => 'tls',
            'smtp_auth'    => 'yes',
            'username'     => '',
            'password'     => '',
            'disable_logs' => '',
        ],
    ],
    2 => [],
    3 => [],
];
$GLOBALS['__wp_mock']['site_options'] = [];

$GLOBALS['__wp_mock']['env_type'] = 'production';
$prod_err = DemoFixtures::seed('demo', false);
$assert(is_wp_error($prod_err) && 'feimail_smtp_demo_prod_blocked' === $prod_err->get_error_code(), 'DemoFixtures::seed refuses production without --allow-prod');
$prod_reset_err = DemoFixtures::reset(false);
$assert(is_wp_error($prod_reset_err) && 'feimail_smtp_demo_prod_blocked' === $prod_reset_err->get_error_code(), 'DemoFixtures::reset refuses production without --allow-prod');

$prod_ok = DemoFixtures::seed('demo', true);
$assert(!is_wp_error($prod_ok) && 'demo' === $prod_ok['state'] && true === $prod_ok['active'], 'DemoFixtures::seed succeeds with explicit --allow-prod');
$GLOBALS['__wp_mock']['env_type'] = 'local';

$err_res = DemoFixtures::seed('error');
$assert(!is_wp_error($err_res) && 'error' === $err_res['state'] && null !== DemoFixtures::active_notice(), 'DemoFixtures::seed(error) activates controlled notice');
$snap_after_second = get_option(DemoFixtures::BACKUP_OPTION);
$assert('smtp.origin.invalid' === ($snap_after_second['site']['feimail_smtp_options']['value']['host'] ?? ''), 'Second seed call is idempotent and preserves original pre-demo backup');

$GLOBALS['__wp_mock']['multisite'] = true;
$ms_res = DemoFixtures::seed('multisite');
$assert(!is_wp_error($ms_res) && 'multisite' === $ms_res['state'], 'DemoFixtures::seed(multisite) activates multisite fixture');
$assert('示例资讯分站通知' === ($GLOBALS['__wp_mock']['options'][2]['feimail_smtp_options']['from_name'] ?? ''), 'Multisite fixture seeds blog 2 override');

$reset_res = DemoFixtures::reset();
$assert(!is_wp_error($reset_res) && false === $reset_res['active'] && false === $reset_res['has_backup'], 'DemoFixtures::reset clears active status and backup');
$restored = get_option('feimail_smtp_options');
$assert('smtp.origin.invalid' === ($restored['host'] ?? '') && '原始站点名称' === ($restored['from_name'] ?? ''), 'DemoFixtures::reset restores exact pre-demo options');
$leftovers = array_filter(
    array_keys($GLOBALS['__wp_mock']['options'][1]),
    static fn($k) => 0 === strpos((string) $k, '_feimail_smtp_demo_')
);
$assert([] === $leftovers, 'Zero _feimail_smtp_demo_* keys remain after DemoFixtures::reset');

// === 4. Declarative .tushuo/feimail-smtp.json & Line-Budget Invariants ===
$root_dir = dirname(__DIR__);
$recipe_path = $root_dir . '/.tushuo/feimail-smtp.json';
$assert(is_file($recipe_path), '.tushuo/feimail-smtp.json exists');
$recipe = json_decode((string) file_get_contents($recipe_path), true);
$assert(
    is_array($recipe)
    && 'tutorial' === ($recipe['preset'] ?? '')
    && 'options-general.php?page=feimail-smtp&tab=config' === ($recipe['wpAdminPath'] ?? '')
    && 4 === count($recipe['shots'] ?? []),
    '.tushuo/feimail-smtp.json uses portable wpAdminPath, tutorial preset, and 4 shots'
);
$distignore = (string) file_get_contents($root_dir . '/.distignore');
$assert(false !== strpos($distignore, '.tushuo'), '.distignore excludes .tushuo');

$GLOBALS['__wp_mock']['multisite'] = false;
$tab_html = [];
foreach (['config', 'testing', 'logs', 'help'] as $tname) {
    $_GET['tab'] = $tname;
    ob_start();
    feimail_smtp_setting_page();
    $tab_html[$tname] = (string) ob_get_clean();
}
$_GET['tab'] = 'config';
$all_tabs_html = implode("\n", $tab_html);
foreach (['id="feimail-smtp-config-form"', 'id="configSelect"', 'id="host"', 'id="feimail-smtp-port"', 'id="feimail-smtp-from"', 'id="feimail-smtp-username"', 'id="feimail-smtp-password"', 'id="feimail-smtp-test-form"', 'id="feimail-smtp-test-to"', 'id="feimail-smtp-log"', 'data-wenpai-telemetry-card="1"'] as $needle) {
    $assert(false !== strpos($all_tabs_html, $needle), "Admin HTML contains tushuo selector/mask target {$needle}");
}
$assert(false === strpos($tab_html['help'], '发信统计'), 'Help tab does not render Email Statistics card below help content');

$over_500 = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root_dir . '/includes'));
foreach ($it as $f) {
    if (!$f->isFile() || 'php' !== $f->getExtension()) {
        continue;
    }
    $lc = count(file($f->getPathname()));
    if ($lc > 500) {
        $over_500[] = $f->getFilename() . ':' . $lc;
    }
}
$assert([] === $over_500 && count(file($root_dir . '/feimail-smtp.php')) <= 500, 'All business PHP files are <= 500 lines');
$assert(count(file($root_dir . '/includes/Demo/DemoFixtures.php')) <= 320, 'DemoFixtures.php is <= 320 lines');

echo "FeiMail SMTP Golden Template v0.16.2 unit tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
