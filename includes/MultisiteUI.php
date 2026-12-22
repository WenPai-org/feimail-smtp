<?php
/**
 * Multisite M1 UI helpers for FeiMail SMTP (MULTISITE-STD-2026-20).
 *
 * Renders wenpai-admin-ui v0.16.2 scope banners, provenance badges, and inline lock toggles.
 *
 * @package FeiMailSmtp
 */

namespace FeiMailSmtp;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

class MultisiteUI {

	/**
	 * Resolve field provenance source on subsite screens.
	 *
	 * @param string $key Field key.
	 * @return string 'constant'|'network_locked'|'site_override'|'network_default'
	 */
	public static function field_provenance( string $key ): string {
		$constants = NetworkConfig::get_constant_overrides();
		if ( array_key_exists( $key, $constants ) ) {
			return 'constant';
		}
		if ( MultisiteStore::is_key_locked( $key ) ) {
			return 'network_locked';
		}

		$site_raw = function_exists( 'get_option' ) ? get_option( 'feimail_smtp_options', array() ) : array();
		$site_raw = is_array( $site_raw ) ? $site_raw : array();
		$use_net  = isset( $site_raw['use_network_default'] ) && 'yes' === $site_raw['use_network_default'];
		if ( $use_net ) {
			return 'network_default';
		}

		if ( 'from_name' === $key && '' !== trim( (string) ( $site_raw['from_name'] ?? '' ) ) ) {
			return 'site_override';
		}
		if ( 'disable_logs' === $key && 'yes' === (string) ( $site_raw['disable_logs'] ?? '' ) ) {
			return 'site_override';
		}

		$has_full_site = '' !== trim( (string) ( $site_raw['host'] ?? '' ) )
			&& function_exists( 'is_email' ) && is_email( trim( (string) ( $site_raw['from'] ?? '' ) ) );
		if ( $has_full_site && isset( $site_raw[ $key ] ) && '' !== trim( (string) $site_raw[ $key ] ) ) {
			return 'site_override';
		}

		$store    = MultisiteStore::store();
		$store_in = null !== $store ? $store->read_raw( false ) : array();
		if ( isset( $store_in[ $key ] ) && '' !== trim( (string) $store_in[ $key ] ) ) {
			return 'site_override';
		}

		return 'network_default';
	}

	/**
	 * Summarize locked, inherited, and overridden field counts.
	 *
	 * @param array<int, string> $keys Field keys.
	 * @return array{locked: int, inherited: int, overridden: int}
	 */
	public static function provenance_summary( array $keys = array() ): array {
		$target = array() !== $keys ? $keys : MultisiteStore::LOCKABLE_KEYS;
		$counts = array(
			'locked'     => 0,
			'inherited'  => 0,
			'overridden' => 0,
		);
		foreach ( $target as $key ) {
			$src = self::field_provenance( (string) $key );
			if ( 'constant' === $src || 'network_locked' === $src ) {
				++$counts['locked'];
			} elseif ( 'site_override' === $src ) {
				++$counts['overridden'];
			} else {
				++$counts['inherited'];
			}
		}
		return $counts;
	}

	/**
	 * Render multisite_scope_banner for Network Admin or subsite settings screens.
	 *
	 * @param bool $is_network True when rendering Network Admin.
	 * @return void
	 */
	public static function render_scope_banner( bool $is_network ): void {
		if ( ! ( function_exists( 'is_multisite' ) && is_multisite() ) ) {
			return;
		}
		if ( function_exists( 'wenpai_admin_ui_boot' ) ) {
			wenpai_admin_ui_boot();
		}
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) || ! method_exists( 'Wenpai_Admin_UI', 'multisite_scope_banner' ) ) {
			return;
		}

		if ( $is_network ) {
			\Wenpai_Admin_UI::multisite_scope_banner(
				array(
					'scope' => 'network',
				)
			);
			return;
		}

		if ( ! NetworkConfig::is_network_sharing_enabled() ) {
			return;
		}

		$summary = self::provenance_summary();
		$net_url = function_exists( 'network_admin_url' )
			? network_admin_url( 'settings.php?page=' . NetworkAdmin::MENU_SLUG )
			: 'settings.php?page=' . NetworkAdmin::MENU_SLUG;

		\Wenpai_Admin_UI::multisite_scope_banner(
			array(
				'scope'           => 'site',
				'locked_count'    => $summary['locked'],
				'inherited_count' => $summary['inherited'],
				'network_url'     => $net_url,
			)
		);
	}

	/**
	 * Render provenance badge pill HTML for a subsite field row.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	public static function provenance_badge_html( string $key ): string {
		if ( '' === $key || ! NetworkConfig::is_network_sharing_enabled() ) {
			return '';
		}
		if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
			return '';
		}
		if ( function_exists( 'wenpai_admin_ui_boot' ) ) {
			wenpai_admin_ui_boot();
		}
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) || ! method_exists( 'Wenpai_Admin_UI', 'field_provenance_badge_html' ) ) {
			return '';
		}

		$source = self::field_provenance( $key );
		$labels = array(
			'constant'        => '由 wp-config.php 锁定',
			'network_locked'  => '全网锁定',
			'network_default' => '继承全网',
			'site_override'   => '子站自定义',
		);

		return \Wenpai_Admin_UI::field_provenance_badge_html(
			$source,
			array(
				'label'     => isset( $labels[ $source ] ) ? $labels[ $source ] : '',
				'field_key' => $key,
			)
		);
	}

	/**
	 * Render inline network lock toggle HTML for Network Admin setting rows.
	 *
	 * @param string $key      Field key.
	 * @param bool   $disabled Whether disabled.
	 * @return string
	 */
	public static function network_lock_toggle_html( string $key, bool $disabled = false ): string {
		if ( '' === $key ) {
			return '';
		}
		if ( function_exists( 'wenpai_admin_ui_boot' ) ) {
			wenpai_admin_ui_boot();
		}
		if ( ! class_exists( 'Wenpai_Admin_UI', false ) || ! method_exists( 'Wenpai_Admin_UI', 'network_lock_toggle_html' ) ) {
			return '';
		}
		$locked = in_array( $key, MultisiteStore::get_locked_keys(), true );
		return \Wenpai_Admin_UI::network_lock_toggle_html(
			$key,
			$locked,
			'_wenpai_locked_keys[]',
			array( 'disabled' => $disabled )
		);
	}
}
