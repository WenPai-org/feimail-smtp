<?php
/**
 * Multisite M1 option governance adapter for FeiMail SMTP (MULTISITE-STD-2026-20).
 *
 * Bridges WenPai\PluginCore\Storage\MultisiteOptionStore (MODE_NETWORK_DEFAULT_SITE_OVERRIDE)
 * with FeiMailSmtp\NetworkConfig while keeping credentials isolated in encrypted storage.
 *
 * @package FeiMailSmtp
 */

namespace FeiMailSmtp;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

class MultisiteStore {

	public const STORE_OPTION = 'feimail_smtp_ms_store';

	public const LOCKABLE_KEYS = array(
		'driver',
		'from',
		'from_name',
		'host',
		'port',
		'smtp_secure',
		'smtp_auth',
		'disable_logs',
	);

	/**
	 * Cached MultisiteOptionStore instance.
	 *
	 * @var \WenPai\PluginCore\Storage\MultisiteOptionStore|null
	 */
	private static $store = null;

	/**
	 * Whether wp_delete_site cleanup hook is registered.
	 *
	 * @var bool
	 */
	private static $cleanup_registered = false;

	/**
	 * Default non-secret option schema managed by MultisiteOptionStore.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'driver'       => 'smtp',
			'from'         => '',
			'from_name'    => '',
			'host'         => '',
			'port'         => '',
			'smtp_secure'  => '',
			'smtp_auth'    => 'yes',
			'disable_logs' => '',
		);
	}

	/**
	 * Map of option field keys to wp-config.php override constant names.
	 *
	 * @return array<string, string>
	 */
	public static function constant_map(): array {
		return array(
			'driver'      => 'FEIMAIL_SMTP_DRIVER',
			'host'        => 'FEIMAIL_SMTP_HOST',
			'port'        => 'FEIMAIL_SMTP_PORT',
			'smtp_secure' => 'FEIMAIL_SMTP_SECURE',
			'smtp_auth'   => 'FEIMAIL_SMTP_AUTH',
			'username'    => 'FEIMAIL_SMTP_USERNAME',
			'password'    => 'FEIMAIL_SMTP_PASSWORD',
			'from'        => 'FEIMAIL_SMTP_FROM',
			'from_name'   => 'FEIMAIL_SMTP_FROM_NAME',
		);
	}

	/**
	 * Return shared M1 MultisiteOptionStore instance.
	 *
	 * @param bool $fresh Force a fresh store instance for unit tests.
	 * @return \WenPai\PluginCore\Storage\MultisiteOptionStore|null
	 */
	public static function store( bool $fresh = false ): ?\WenPai\PluginCore\Storage\MultisiteOptionStore {
		if ( ! class_exists( '\WenPai\PluginCore\Storage\MultisiteOptionStore' ) ) {
			$loader = dirname( __DIR__ ) . '/lib/wenpai-admin-ui/core/load.php';
			if ( is_readable( $loader ) ) {
				require_once $loader;
			}
			if ( ! class_exists( '\WenPai\PluginCore\Storage\MultisiteOptionStore' ) && ! ( defined( 'WPINC' ) && function_exists( 'did_action' ) && ! did_action( 'plugins_loaded' ) ) && function_exists( 'wenpai_plugin_core_boot' ) ) {
				wenpai_plugin_core_boot();
			}
		}
		if ( ! class_exists( '\WenPai\PluginCore\Storage\MultisiteOptionStore' ) ) {
			return null;
		}
		if ( $fresh || null === self::$store ) {
			self::$store = new \WenPai\PluginCore\Storage\MultisiteOptionStore(
				'feimail-smtp',
				self::STORE_OPTION,
				\WenPai\PluginCore\Storage\MultisiteOptionStore::MODE_NETWORK_DEFAULT_SITE_OVERRIDE,
				array(
					'defaults'      => self::defaults(),
					'constant_map'  => self::constant_map(),
					'autoload'      => false,
					'lock_meta_key' => '_network_locked',
				)
			);
		}
		return self::$store;
	}

	/**
	 * Reset cached store state for isolated unit tests.
	 *
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$store              = null;
		self::$cleanup_registered = false;
	}

	/**
	 * Register wp_delete_site cleanup hook once via MultisiteOptionStore.
	 *
	 * @return void
	 */
	public static function register_cleanup_hook(): void {
		if ( self::$cleanup_registered ) {
			return;
		}
		$store = self::store();
		if ( null !== $store ) {
			$store->register_site_delete_cleanup( array( __CLASS__, 'cleanup_deleted_site_extras' ) );
			self::$cleanup_registered = true;
		}
	}

	/**
	 * Clean per-site FeiMail SMTP options when a subsite is deleted.
	 *
	 * @param int $blog_id Deleted blog ID.
	 * @return void
	 */
	public static function cleanup_deleted_site_extras( int $blog_id ): void {
		if ( $blog_id <= 0 ) {
			return;
		}
		$keys = array(
			'feimail_smtp_options',
			'feimail_smtp_stats',
			'feimail_smtp_auto_clear_days',
			'feimail_smtp_migration_done',
			'feimail_smtp_telemetry_opt_in',
			'_feimail_smtp_demo_backup',
			'_feimail_smtp_demo_state',
			'_feimail_smtp_demo_stats',
		);
		if ( class_exists( '\WenPai\PluginCore\Storage\OptionMergeHelper' ) ) {
			\WenPai\PluginCore\Storage\OptionMergeHelper::delete_site_options_for_blog( $blog_id, $keys );
		} elseif ( function_exists( 'delete_blog_option' ) ) {
			foreach ( $keys as $key ) {
				delete_blog_option( $blog_id, $key );
			}
		}
	}

	/**
	 * Whether network policy hides the subsite menu from subsite admins.
	 *
	 * @return bool
	 */
	public static function is_subsite_menu_hidden(): bool {
		$store = self::store();
		if ( null !== $store ) {
			return $store->is_subsite_menu_hidden();
		}
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() ) || ! function_exists( 'get_site_option' ) ) {
			return false;
		}
		return (bool) get_site_option( 'wenpai_core_hide_subsite_menu_feimail-smtp', false );
	}

	/**
	 * Whether the subsite menu should be hidden for the current user (Super Admins stay visible).
	 *
	 * @return bool
	 */
	public static function should_hide_subsite_menu(): bool {
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() ) ) {
			return false;
		}
		$store = self::store();
		return null !== $store && $store->should_hide_subsite_menu();
	}

	/**
	 * Persist subsite menu visibility policy via MultisiteOptionStore.
	 *
	 * @param bool $hidden True to hide menu from subsite admins.
	 * @return bool|\WP_Error
	 */
	public static function set_subsite_menu_hidden( bool $hidden ) {
		$store = self::store();
		if ( null !== $store ) {
			return $store->set_subsite_menu_hidden( $hidden );
		}
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_network_options' ) ) {
			return false;
		}
		return function_exists( 'update_site_option' ) && (bool) update_site_option( 'wenpai_core_hide_subsite_menu_feimail-smtp', $hidden );
	}

	/**
	 * Return explicit fine-grained locked keys stored in MultisiteOptionStore.
	 *
	 * @return string[]
	 */
	public static function get_explicit_locked_keys(): array {
		$store   = self::store();
		$net_raw = null !== $store ? $store->read_raw( true ) : array();
		if ( array_key_exists( '_network_locked', $net_raw ) && is_array( $net_raw['_network_locked'] ) ) {
			if ( in_array( '*', $net_raw['_network_locked'], true ) ) {
				return self::LOCKABLE_KEYS;
			}
			return array_values( array_intersect( self::LOCKABLE_KEYS, $net_raw['_network_locked'] ) );
		}
		return array();
	}

	/**
	 * Return effective locked keys combining policy mode and fine-grained locks.
	 *
	 * @return string[]
	 */
	public static function get_locked_keys(): array {
		if ( ! NetworkConfig::is_network_sharing_enabled() ) {
			return array();
		}
		$net    = NetworkConfig::get_network_options();
		$policy = $net['allow_subsite_override'];
		if ( 'none' === $policy ) {
			return self::LOCKABLE_KEYS;
		}
		if ( 'from_name' === $policy ) {
			$policy_locked = array_values( array_diff( self::LOCKABLE_KEYS, array( 'from_name', 'disable_logs' ) ) );
			return array_values( array_unique( array_merge( $policy_locked, self::get_explicit_locked_keys() ) ) );
		}
		return self::get_explicit_locked_keys();
	}

	/**
	 * Persist fine-grained network locked keys in MultisiteOptionStore.
	 *
	 * @param array<int, string> $keys Keys to lock.
	 * @return bool|\WP_Error
	 */
	public static function set_locked_keys( array $keys ) {
		$clean = array_values( array_unique( array_intersect( self::LOCKABLE_KEYS, array_map( 'strval', $keys ) ) ) );
		$store = self::store();
		if ( null !== $store ) {
			return $store->set_network_locked_keys( $clean );
		}
		return false;
	}

	/**
	 * Check whether a specific field key is locked by constant or network policy.
	 *
	 * @param string $key Field key.
	 * @return bool
	 */
	public static function is_key_locked( string $key ): bool {
		$overrides = NetworkConfig::get_constant_overrides();
		if ( array_key_exists( $key, $overrides ) ) {
			return true;
		}
		return in_array( $key, self::get_locked_keys(), true );
	}

	/**
	 * Mirror non-secret network values into MultisiteOptionStore.
	 *
	 * @param array<string, mixed> $values Non-secret network fields.
	 * @return bool|\WP_Error
	 */
	public static function save_network_values( array $values ) {
		$clean = array_intersect_key( $values, self::defaults() );
		if ( array() === $clean ) {
			return true;
		}
		$store = self::store();
		if ( null !== $store ) {
			return $store->save( $clean, true );
		}
		return true;
	}

	/**
	 * Enforce server-side lock protection on subsite option writes.
	 *
	 * Strips/reverts any locked field back to existing subsite value and syncs unlocked fields.
	 *
	 * @param array<string, mixed> $submitted Sanitized subsite option candidate.
	 * @param array<string, mixed> $existing  Previous stored subsite options.
	 * @return array<string, mixed>
	 */
	public static function enforce_subsite_options( array $submitted, array $existing ): array {
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() ) ) {
			return $submitted;
		}
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return $submitted;
		}

		$result = $submitted;
		foreach ( self::LOCKABLE_KEYS as $key ) {
			if ( self::is_key_locked( $key ) ) {
				$result[ $key ] = array_key_exists( $key, $existing ) ? $existing[ $key ] : ( self::defaults()[ $key ] ?? '' );
			}
		}
		if ( self::is_key_locked( 'host' ) ) {
			$result['username'] = isset( $existing['username'] ) ? (string) $existing['username'] : '';
			$result['password'] = isset( $existing['password'] ) ? (string) $existing['password'] : '';
		}

		$store = self::store();
		if ( null !== $store ) {
			$non_secret = array_intersect_key( $result, self::defaults() );
			$store->save( $non_secret, false );
		}
		return $result;
	}
}
