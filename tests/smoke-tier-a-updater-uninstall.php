<?php
declare(strict_types=1);

/**
 * Offline Tier-A smoke test for FeiMail SMTP:
 * 1. Update URI header & removal of PUC v5.3
 * 2. Dual-kernel vendor integrity (wenpai-admin-ui v0.16.0 + wenpai-plugin-core v0.1.0 + VENDOR_MANIFEST.sha256)
 * 3. UpdaterClient wiring via php/load.php + core/load.php, override yielding, and mock update check
 * 4. Standalone root uninstall.php (single-site + Multisite + updater site transients)
 *
 * Run: php tests/smoke-tier-a-updater-uninstall.php
 */

error_reporting( E_ALL );

$root = dirname( __DIR__ );
$pass = 0;
$fail = 0;

$assert = static function ( bool $cond, string $label ) use ( &$pass, &$fail ): void {
	if ( $cond ) {
		++$pass;
		echo "  [PASS] {$label}\n";
	} else {
		++$fail;
		fwrite( STDERR, "  [FAIL] {$label}\n" );
	}
};

echo "=== FeiMail SMTP Tier-A Dual-Kernel, UpdaterClient & Uninstall Smoke Tests ===\n";

// 1. Header & PUC removal checks.
$main_src = (string) file_get_contents( $root . '/feimail-smtp.php' );
$has_uri  = (bool) preg_match( '/^\s*\*\s*Update URI:\s*(\S+)\s*$/m', $main_src, $uri_m );
$assert( $has_uri && 'https://updates.wenpai.net/feimail-smtp' === ( $uri_m[1] ?? '' ), 'feimail-smtp.php declares Update URI: https://updates.wenpai.net/feimail-smtp' );
$assert( ! is_dir( $root . '/lib/plugin-update-checker' ), 'lib/plugin-update-checker directory removed' );
$assert( false === strpos( $main_src, 'PucFactory' ) && false === strpos( $main_src, 'updates.weixiaoduo.com' ), 'feimail-smtp.php has zero PUC v5.3 or updates.weixiaoduo.com references' );
$assert( false !== strpos( $main_src, 'lib/wenpai-admin-ui/php/load.php' ) && false !== strpos( $main_src, 'lib/wenpai-admin-ui/core/load.php' ), 'feimail-smtp.php requires both php/load.php and core/load.php' );

// 2. Dual-kernel version & VENDOR_MANIFEST.sha256 integrity.
$kit_dir      = $root . '/lib/wenpai-admin-ui';
$kit_version  = is_file( $kit_dir . '/VERSION' ) ? trim( (string) file_get_contents( $kit_dir . '/VERSION' ) ) : '';
$core_version = is_file( $kit_dir . '/core/VERSION' ) ? trim( (string) file_get_contents( $kit_dir . '/core/VERSION' ) ) : '';
$assert( version_compare( $kit_version, '0.16.0', '>=' ), 'vendored lib/wenpai-admin-ui/VERSION >= 0.16.0' );
$assert( version_compare( $core_version, '0.1.0', '>=' ), 'vendored lib/wenpai-admin-ui/core/VERSION === 0.1.0' );

$manifest_path = $kit_dir . '/VENDOR_MANIFEST.sha256';
$manifest_ok   = is_file( $manifest_path );
$manifest_cnt  = 0;
if ( $manifest_ok ) {
	foreach ( file( $manifest_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
		$line = trim( $line );
		if ( '' === $line || '#' === $line[0] ) {
			continue;
		}
		$parts = preg_split( '/\s+/', $line, 2 );
		if ( ! is_array( $parts ) || 2 !== count( $parts ) ) {
			$manifest_ok = false;
			break;
		}
		$rel    = ltrim( $parts[1], '*' );
		$target = $kit_dir . '/' . $rel;
		if ( ! is_file( $target ) || hash_file( 'sha256', $target ) !== $parts[0] ) {
			$manifest_ok = false;
			break;
		}
		++$manifest_cnt;
	}
}
$assert( $manifest_ok && $manifest_cnt >= 40, 'VENDOR_MANIFEST.sha256 verifies all vendored dual-kernel files' );

// 3. Boot dual-kernel & test UpdaterClient wiring in isolated mock WordPress runtime.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $root . '/' );
}
if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}

$GLOBALS['fm_smoke_actions']         = array();
$GLOBALS['fm_smoke_filters']         = array();
$GLOBALS['fm_smoke_override']        = array();
$GLOBALS['fm_smoke_site_transients'] = array();
$GLOBALS['fm_smoke_options']         = array(
	1 => array(
		'feimail_smtp_options'         => array( 'host' => 'smtp.example.test' ),
		'feimail_smtp_stats'           => array( 'total_emails' => 5 ),
		'feimail_smtp_auto_clear_days' => 30,
		'feimail_smtp_migration_done'  => 1,
		'blogname'                     => 'Keep Me',
		'feimail_other_keep'           => 'preserve',
	),
	2 => array(
		'feimail_smtp_options'         => array( 'host' => 'smtp2.example.test' ),
		'feimail_smtp_stats'           => array( 'total_emails' => 2 ),
		'feimail_other_keep'           => 'preserve2',
	),
);
$GLOBALS['fm_smoke_transients']      = array(
	1 => array(
		'feimail_smtp_rate_limit' => 1,
		'other_transient'         => 'keep',
	),
	2 => array(
		'feimail_smtp_b2_cache' => 'x',
		'other_transient_2'     => 'keep2',
	),
);
$GLOBALS['fm_smoke_site_options']    = array(
	'feimail_smtp_network_options' => array( 'enabled' => true ),
	'other_network_option'         => 'keep',
);
$GLOBALS['fm_smoke_cleared_hooks']   = array();
$GLOBALS['fm_smoke_multisite']       = false;
$GLOBALS['fm_smoke_blog']            = 1;
$GLOBALS['fm_smoke_blog_stack']      = array();

function add_action( string $hook, $cb, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['fm_smoke_actions'][ $hook ][ $priority ][] = $cb;
	return true;
}
function add_filter( string $hook, $cb, int $priority = 10, int $args = 1 ): bool {
	$GLOBALS['fm_smoke_filters'][ $hook ][ $priority ][] = $cb;
	return true;
}
function apply_filters( string $hook, $value, ...$args ) {
	if ( array_key_exists( $hook, $GLOBALS['fm_smoke_override'] ) ) {
		return $GLOBALS['fm_smoke_override'][ $hook ];
	}
	return $value;
}
function register_activation_hook( string $file, $cb ): void {}
function plugin_basename( string $file ): string {
	return 'feimail-smtp/feimail-smtp.php';
}
function plugins_url( string $path = '', string $plugin = '' ): string {
	return 'https://example.test/wp-content/plugins/feimail-smtp/' . ltrim( $path, '/' );
}
function is_multisite(): bool {
	return (bool) $GLOBALS['fm_smoke_multisite'];
}
function get_sites( array $args = array() ): array {
	return array( 1, 2 );
}
function switch_to_blog( int $blog_id ): bool {
	$GLOBALS['fm_smoke_blog_stack'][] = $GLOBALS['fm_smoke_blog'];
	$GLOBALS['fm_smoke_blog']         = $blog_id;
	return true;
}
function restore_current_blog(): bool {
	$GLOBALS['fm_smoke_blog'] = (int) array_pop( $GLOBALS['fm_smoke_blog_stack'] );
	return true;
}
function get_option( string $name, $default = false ) {
	$b = $GLOBALS['fm_smoke_blog'];
	return array_key_exists( $name, $GLOBALS['fm_smoke_options'][ $b ] ?? array() )
		? $GLOBALS['fm_smoke_options'][ $b ][ $name ]
		: $default;
}
function delete_option( string $name ): bool {
	unset( $GLOBALS['fm_smoke_options'][ $GLOBALS['fm_smoke_blog'] ][ $name ] );
	return true;
}
function delete_transient( string $name ): bool {
	unset( $GLOBALS['fm_smoke_transients'][ $GLOBALS['fm_smoke_blog'] ][ $name ] );
	return true;
}
function delete_site_option( string $name ): bool {
	unset( $GLOBALS['fm_smoke_site_options'][ $name ] );
	return true;
}
function get_site_transient( string $name ) {
	return $GLOBALS['fm_smoke_site_transients'][ $name ] ?? false;
}
function set_site_transient( string $name, $val, int $ttl = 0 ): bool {
	$GLOBALS['fm_smoke_site_transients'][ $name ] = $val;
	return true;
}
function delete_site_transient( string $name ): bool {
	unset( $GLOBALS['fm_smoke_site_transients'][ $name ] );
	return true;
}
function wp_clear_scheduled_hook( string $hook ): int {
	$GLOBALS['fm_smoke_cleared_hooks'][] = $hook;
	return 1;
}
function is_wp_error( $thing ): bool {
	return false;
}

$GLOBALS['wpdb'] = new class() {
	public string $options  = 'wp_options';
	public string $sitemeta = 'wp_sitemeta';
	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}
	public function prepare( string $query, ...$args ): string {
		foreach ( $args as $arg ) {
			$query = preg_replace( '/%s/', "'" . (string) $arg . "'", $query, 1 );
		}
		return (string) $query;
	}
	public function get_col( string $sql ): array {
		$b = $GLOBALS['fm_smoke_blog'];
		if ( false !== strpos( $sql, 'wp_sitemeta' ) ) {
			$out = array();
			foreach ( array_keys( $GLOBALS['fm_smoke_site_transients'] ) as $k ) {
				if ( 0 === strpos( $k, 'feimail_smtp_' ) ) {
					$out[] = '_site_transient_' . $k;
				}
			}
			return $out;
		}
		$out = array();
		foreach ( array_keys( $GLOBALS['fm_smoke_transients'][ $b ] ?? array() ) as $k ) {
			if ( 0 === strpos( $k, 'feimail_smtp_' ) ) {
				$out[] = '_transient_' . $k;
			}
		}
		return $out;
	}
	public function query( string $sql ): int {
		return 1;
	}
};

require_once $root . '/feimail-smtp.php';

// Execute plugins_loaded callbacks in ascending priority order (0 -> core boot, 1 -> kit boot, 10 -> updater init).
$pl_hooks = $GLOBALS['fm_smoke_actions']['plugins_loaded'] ?? array();
ksort( $pl_hooks );
foreach ( $pl_hooks as $priority => $callbacks ) {
	foreach ( $callbacks as $cb ) {
		if ( is_callable( $cb ) && 'feimail_smtp_load_textdomain' !== $cb ) {
			$cb();
		}
	}
}

$assert( class_exists( '\\WenPai\\PluginCore\\Updater\\UpdaterClient', false ), 'Dual-kernel core/load.php booted WenPai\\PluginCore\\Updater\\UpdaterClient' );
$assert( ! empty( $GLOBALS['fm_smoke_filters']['update_plugins_updates.wenpai.net'] ), 'UpdaterClient registered update_plugins_updates.wenpai.net filter' );
$assert( ! empty( $GLOBALS['fm_smoke_filters']['plugins_api'] ), 'UpdaterClient registered plugins_api filter' );

// Verify override filter yields cleanly.
$GLOBALS['fm_smoke_override']['feimail_smtp_updater_override'] = true;
$yielded = feimail_smtp_init_updater();
$assert( $yielded instanceof \WenPai\PluginCore\Updater\UpdaterClient && ! $yielded->is_registered(), 'UpdaterClient yields cleanly when feimail_smtp_updater_override is true' );
unset( $GLOBALS['fm_smoke_override']['feimail_smtp_updater_override'] );

// Verify mock update-check hits https://updates.wenpai.net/feimail-smtp/update-check.
$captured_url = '';
$mock_updater = new \WenPai\PluginCore\Updater\UpdaterClient(
	'feimail-smtp/feimail-smtp.php',
	FEIMAIL_SMTP_VERSION,
	array(
		'slug'      => 'feimail-smtp',
		'home_url'  => 'https://feimail.com/',
		'api_url'   => 'https://updates.wenpai.net/feimail-smtp',
		'transport' => static function ( string $url, array $args = array() ) use ( &$captured_url ): array {
			$captured_url = $url;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => json_encode(
					array(
						'plugins' => array(
							'feimail-smtp/feimail-smtp.php' => array(
								'slug'    => 'feimail-smtp',
								'version' => '1.2.0',
								'package' => 'https://updates.wenpai.net/downloads/feimail-smtp-1.2.0.zip',
								'sha256'  => str_repeat( 'a', 64 ),
							),
						),
					)
				),
			);
		},
	)
);
$update_obj = $mock_updater->check_update( false, array( 'Version' => FEIMAIL_SMTP_VERSION ), 'feimail-smtp/feimail-smtp.php', array() );
$assert( 'https://updates.wenpai.net/feimail-smtp/update-check' === $captured_url, 'UpdaterClient requests https://updates.wenpai.net/feimail-smtp/update-check' );
$assert( is_object( $update_obj ) && '1.2.0' === ( $update_obj->new_version ?? '' ), 'UpdaterClient returns update payload for newer version' );

// 4. Uninstall.php guard & cleanup tests.
$uninstall_src = (string) file_get_contents( $root . '/uninstall.php' );
$assert( false !== strpos( $uninstall_src, "defined( 'WP_UNINSTALL_PLUGIN' )" ), 'uninstall.php contains WP_UNINSTALL_PLUGIN guard' );

$GLOBALS['fm_smoke_site_transients']['feimail_smtp_net_cache']                                    = 'v';
$GLOBALS['fm_smoke_site_transients']['wenpai_upd_neg_' . md5( 'feimail-smtp/feimail-smtp.php' )] = 1;
$GLOBALS['fm_smoke_site_transients']['other_net_transient']                                       = 'keep';

define( 'WP_UNINSTALL_PLUGIN', 'feimail-smtp/feimail-smtp.php' );
require $root . '/uninstall.php';

$assert(
	! isset(
		$GLOBALS['fm_smoke_options'][1]['feimail_smtp_options'],
		$GLOBALS['fm_smoke_options'][1]['feimail_smtp_stats'],
		$GLOBALS['fm_smoke_options'][1]['feimail_smtp_auto_clear_days'],
		$GLOBALS['fm_smoke_options'][1]['feimail_smtp_migration_done']
	),
	'single-site uninstall removes all feimail_smtp_* options'
);
$assert(
	'Keep Me' === ( $GLOBALS['fm_smoke_options'][1]['blogname'] ?? '' )
	&& 'preserve' === ( $GLOBALS['fm_smoke_options'][1]['feimail_other_keep'] ?? '' ),
	'single-site uninstall preserves core and adjacent options'
);
$assert(
	! isset( $GLOBALS['fm_smoke_transients'][1]['feimail_smtp_rate_limit'] )
	&& 'keep' === ( $GLOBALS['fm_smoke_transients'][1]['other_transient'] ?? '' ),
	'single-site uninstall cleans feimail_smtp_* transients while preserving others'
);
$assert( in_array( 'feimail_smtp_auto_clear_logs', $GLOBALS['fm_smoke_cleared_hooks'], true ), 'uninstall clears feimail_smtp_auto_clear_logs scheduled hook' );
$assert( ! isset( $GLOBALS['fm_smoke_site_transients']['wenpai_upd_neg_' . md5( 'feimail-smtp/feimail-smtp.php' )] ), 'uninstall clears WenPai updater site transients' );

// Multisite uninstall sweep.
$GLOBALS['fm_smoke_multisite'] = true;
feimail_smtp_uninstall_network_data();
foreach ( array( 1, 2 ) as $bid ) {
	switch_to_blog( $bid );
	feimail_smtp_uninstall_site_data();
	restore_current_blog();
}
$assert( 1 === $GLOBALS['fm_smoke_blog'] && empty( $GLOBALS['fm_smoke_blog_stack'] ), 'multisite uninstall restores active blog cleanly' );
$assert( ! isset( $GLOBALS['fm_smoke_options'][2]['feimail_smtp_options'] ) && 'preserve2' === ( $GLOBALS['fm_smoke_options'][2]['feimail_other_keep'] ?? '' ), 'multisite uninstall cleans subsite #2 options while preserving adjacent keys' );
$assert( ! isset( $GLOBALS['fm_smoke_transients'][2]['feimail_smtp_b2_cache'] ) && 'keep2' === ( $GLOBALS['fm_smoke_transients'][2]['other_transient_2'] ?? '' ), 'multisite uninstall cleans subsite #2 transients' );
$assert( ! isset( $GLOBALS['fm_smoke_site_options']['feimail_smtp_network_options'] ) && 'keep' === ( $GLOBALS['fm_smoke_site_options']['other_network_option'] ?? '' ), 'multisite uninstall cleans feimail_smtp_network_options while preserving adjacent site options' );
$assert( ! isset( $GLOBALS['fm_smoke_site_transients']['feimail_smtp_net_cache'] ) && 'keep' === ( $GLOBALS['fm_smoke_site_transients']['other_net_transient'] ?? '' ), 'multisite uninstall cleans feimail_smtp_* site transients while preserving others' );

echo "\nSummary: {$pass} passed, {$fail} failed.\n";
exit( $fail > 0 ? 1 : 0 );
