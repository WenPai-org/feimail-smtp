<?php
/**
 * Standard Demo-Data Fixture Pack for FeiMail SMTP (DEMO-STD-2026-21).
 *
 * Deterministic zero-PII empty/demo/error/multisite states with exact rollback.
 *
 * @package FeiMailSmtp\Demo
 */

namespace FeiMailSmtp\Demo;

use FeiMailSmtp\MultisiteStore;
use FeiMailSmtp\NetworkConfig;
use FeiMailSmtp\Telemetry;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

final class DemoFixtures {

	public const BACKUP_OPTION  = '_feimail_smtp_demo_backup';
	public const STATE_OPTION   = '_feimail_smtp_demo_state';
	public const STATS_OPTION   = '_feimail_smtp_demo_stats';
	public const ALLOWED_STATES = array( 'empty', 'demo', 'error', 'multisite' );
	public const MISSING_MARKER = '__feimail_smtp_demo_missing__';

	/**
	 * Check whether environment guard allows mutating demo state.
	 *
	 * @param bool $allow_prod Explicit override for production environment.
	 * @return true|\WP_Error
	 */
	public static function check_environment_guard( bool $allow_prod = false ) {
		$env = function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : 'local';
		if ( 'production' === $env && ! $allow_prod ) {
			return new \WP_Error(
				'feimail_smtp_demo_prod_blocked',
				'当前站点环境为 production，禁止直接写入演示数据；如确需执行，请显式传入 --allow-prod。'
			);
		}
		return true;
	}

	/**
	 * Seed deterministic zero-PII demo fixtures (idempotent initial backup).
	 *
	 * @param string $state      Target state: empty|demo|error|multisite.
	 * @param bool   $allow_prod Allow execution in production.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function seed( string $state = 'demo', bool $allow_prod = false ) {
		$guard = self::check_environment_guard( $allow_prod );
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $guard ) ) {
			return $guard;
		}

		$clean_state = strtolower( trim( $state ) );
		if ( ! in_array( $clean_state, self::ALLOWED_STATES, true ) ) {
			return new \WP_Error(
				'feimail_smtp_demo_invalid_state',
				'无效的演示状态，支持：' . implode( ', ', self::ALLOWED_STATES )
			);
		}

		self::ensure_backup_snapshot( 'multisite' === $clean_state );

		$fixture = DemoCatalog::fixture_for_state( $clean_state );
		foreach ( $fixture['site'] as $opt_key => $opt_val ) {
			$autoload = in_array( $opt_key, array( 'feimail_smtp_stats', 'feimail_smtp_auto_clear_days' ), true ) ? false : null;
			update_option( $opt_key, $opt_val, $autoload );
		}
		update_option( Telemetry::OPT_IN_OPTION, 0, false );

		if ( 'multisite' === $clean_state ) {
			self::apply_multisite_fixture( $fixture );
		}

		update_option(
			self::STATE_OPTION,
			array(
				'state'     => $clean_state,
				'seeded_at' => gmdate( 'c' ),
			),
			false
		);
		update_option( self::STATS_OPTION, $fixture['stats'], false );

		return self::status();
	}

	/**
	 * Restore exact pre-demo options and remove all _feimail_smtp_demo_* keys.
	 *
	 * @param bool $allow_prod Allow execution in production.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function reset( bool $allow_prod = false ) {
		$guard = self::check_environment_guard( $allow_prod );
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $guard ) ) {
			return $guard;
		}

		$backup = get_option( self::BACKUP_OPTION, self::MISSING_MARKER );
		if ( is_array( $backup ) ) {
			if ( isset( $backup['site'] ) && is_array( $backup['site'] ) ) {
				self::restore_option_map( $backup['site'], false );
			}
			if ( isset( $backup['network'] ) && is_array( $backup['network'] ) && function_exists( 'update_site_option' ) ) {
				self::restore_option_map( $backup['network'], true );
			}
			if ( isset( $backup['blog_2'] ) && is_array( $backup['blog_2'] ) && self::has_blog( 2 ) ) {
				switch_to_blog( 2 );
				try {
					self::restore_option_map( $backup['blog_2'], false );
				} finally {
					restore_current_blog();
				}
			}
		}

		$demo_keys = array( self::BACKUP_OPTION, self::STATE_OPTION, self::STATS_OPTION );
		array_map( 'delete_option', $demo_keys );
		if ( self::has_blog( 2 ) ) {
			switch_to_blog( 2 );
			try {
				array_map( 'delete_option', $demo_keys );
			} finally {
				restore_current_blog();
			}
		}

		MultisiteStore::reset_for_tests();
		return self::status();
	}

	/**
	 * Return read-only demo fixture status.
	 *
	 * @return array{active: bool, state: string, has_backup: bool, environment: string, is_multisite: bool, seeded_at: string}
	 */
	public static function status(): array {
		$meta       = get_option( self::STATE_OPTION, self::MISSING_MARKER );
		$backup     = get_option( self::BACKUP_OPTION, self::MISSING_MARKER );
		$has_meta   = is_array( $meta ) && ! empty( $meta['state'] );
		$has_backup = is_array( $backup );
		$env        = function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : 'local';

		return array(
			'active'       => $has_meta,
			'state'        => $has_meta ? (string) $meta['state'] : 'none',
			'has_backup'   => $has_backup,
			'environment'  => $env,
			'is_multisite' => function_exists( 'is_multisite' ) && is_multisite(),
			'seeded_at'    => $has_meta && isset( $meta['seeded_at'] ) ? (string) $meta['seeded_at'] : '',
		);
	}

	/**
	 * Return active error-state diagnostic notice if present.
	 *
	 * @return array{level: string, text: string}|null
	 */
	public static function active_notice(): ?array {
		$demo = function_exists( 'get_option' ) ? get_option( self::STATS_OPTION, false ) : false;
		if ( ! is_array( $demo ) || empty( $demo['notice_text'] ) ) {
			return null;
		}
		return array(
			'level' => ! empty( $demo['notice_level'] ) ? (string) $demo['notice_level'] : 'warn',
			'text'  => (string) $demo['notice_text'],
		);
	}

	/**
	 * Capture initial pre-demo snapshot once without overwriting an existing backup.
	 *
	 * @param bool $include_network Include network options in snapshot.
	 * @return void
	 */
	private static function ensure_backup_snapshot( bool $include_network ): void {
		if ( is_array( get_option( self::BACKUP_OPTION, self::MISSING_MARKER ) ) ) {
			return;
		}
		$snapshot = array(
			'captured_at' => gmdate( 'c' ),
			'site'        => self::capture_option_map( DemoCatalog::tracked_site_options(), false ),
		);
		$is_ms = function_exists( 'is_multisite' ) && is_multisite();
		if ( ( $is_ms || $include_network ) && function_exists( 'get_site_option' ) ) {
			$snapshot['network'] = self::capture_option_map( DemoCatalog::tracked_network_options(), true );
		}
		if ( self::has_blog( 2 ) ) {
			switch_to_blog( 2 );
			try {
				$snapshot['blog_2'] = self::capture_option_map( DemoCatalog::tracked_site_options(), false );
			} finally {
				restore_current_blog();
			}
		}
		update_option( self::BACKUP_OPTION, $snapshot, false );
	}

	/**
	 * Capture existence and exact values for option keys.
	 *
	 * @param string[] $keys       Option keys.
	 * @param bool     $is_network Read site_option when true.
	 * @return array<string, array{exists: bool, value: mixed}>
	 */
	private static function capture_option_map( array $keys, bool $is_network ): array {
		$map = array();
		foreach ( $keys as $key ) {
			$val         = $is_network ? get_site_option( $key, self::MISSING_MARKER ) : get_option( $key, self::MISSING_MARKER );
			$map[ $key ] = array(
				'exists' => self::MISSING_MARKER !== $val,
				'value'  => self::MISSING_MARKER !== $val ? $val : null,
			);
		}
		return $map;
	}

	/**
	 * Restore option map exactly, deleting keys absent prior to seeding.
	 *
	 * @param array<string, array{exists: bool, value: mixed}> $map        Snapshot map.
	 * @param bool                                             $is_network Restore site_option when true.
	 * @return void
	 */
	private static function restore_option_map( array $map, bool $is_network ): void {
		foreach ( $map as $key => $entry ) {
			if ( ! empty( $entry['exists'] ) ) {
				$is_network ? update_site_option( $key, $entry['value'] ) : update_option( $key, $entry['value'] );
			} elseif ( $is_network && function_exists( 'delete_site_option' ) ) {
				delete_site_option( $key );
			} else {
				delete_option( $key );
			}
		}
	}

	/**
	 * Apply multisite network options, locked keys, and blog 2 override.
	 *
	 * @param array<string, mixed> $fixture Fixture payload.
	 * @return void
	 */
	private static function apply_multisite_fixture( array $fixture ): void {
		if ( function_exists( 'update_site_option' ) ) {
			$net_opts = isset( $fixture['network_options'] ) && is_array( $fixture['network_options'] ) ? $fixture['network_options'] : array();
			update_site_option( NetworkConfig::SITE_OPTION, $net_opts );
			update_site_option( 'wenpai_core_hide_subsite_menu_feimail-smtp', false );

			$locked     = isset( $fixture['locked'] ) && is_array( $fixture['locked'] ) ? $fixture['locked'] : array();
			$store_vals = array_intersect_key( $net_opts, MultisiteStore::defaults() );
			$store_vals['_network_locked'] = $locked;
			update_site_option( MultisiteStore::STORE_OPTION, $store_vals );
		}

		$override = isset( $fixture['blog_2_override'] ) && is_array( $fixture['blog_2_override'] ) ? $fixture['blog_2_override'] : array();
		if ( self::has_blog( 2 ) ) {
			switch_to_blog( 2 );
			try {
				$sub_opts = array_merge( NetworkConfig::default_site_options(), $override );
				update_option( 'feimail_smtp_options', $sub_opts );
				update_option( MultisiteStore::STORE_OPTION, $override, false );
			} finally {
				restore_current_blog();
			}
			return;
		}
		update_option( MultisiteStore::STORE_OPTION, $override, false );
	}

	/**
	 * Whether a target multisite blog ID exists and can be switched to.
	 *
	 * @param int $blog_id Blog ID.
	 * @return bool
	 */
	private static function has_blog( int $blog_id ): bool {
		return function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site' )
			&& function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) && (bool) get_site( $blog_id );
	}
}
