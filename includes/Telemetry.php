<?php
/**
 * SuiteRegistrar registration & D-54 opt-in UsageBeacon integration for FeiMail SMTP.
 *
 * Strictly opt-in (default OFF), zero PII/credentials, white-label suppressed.
 *
 * @package FeiMailSmtp
 */

namespace FeiMailSmtp;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

class Telemetry {

	public const OPT_IN_OPTION = 'feimail_smtp_telemetry_opt_in';
	public const POST_ACTION   = 'feimail_smtp_save_telemetry';
	public const NONCE_ACTION  = 'feimail_smtp_telemetry_opt_in';
	public const ENDPOINT_URL  = 'https://updates.wenpai.net/api/v1/telemetry';

	/**
	 * Whether admin_post hook is registered.
	 *
	 * @var bool
	 */
	private static bool $initialized = false;

	/**
	 * Register admin_post handler and SuiteRegistrar registration idempotently.
	 *
	 * @return void
	 */
	public static function init(): void {
		self::register_suite();
		if ( self::$initialized || ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'admin_post_' . self::POST_ACTION, array( __CLASS__, 'handle_post_save' ) );
		self::$initialized = true;
	}

	/**
	 * Reset registration state for isolated unit tests.
	 *
	 * @return void
	 */
	public static function reset_for_tests(): void {
		self::$initialized = false;
	}

	/**
	 * Whether anonymous usage telemetry is explicitly opted in (strictly default false).
	 *
	 * @return bool
	 */
	public static function is_opted_in(): bool {
		$val = function_exists( 'get_option' ) ? get_option( self::OPT_IN_OPTION, false ) : false;
		if ( is_bool( $val ) ) {
			return $val;
		}
		if ( is_int( $val ) ) {
			return 1 === $val;
		}
		if ( is_string( $val ) ) {
			return in_array( strtolower( trim( $val ) ), array( '1', 'true', 'yes', 'on' ), true );
		}
		return false;
	}

	/**
	 * Persist opt-in preference (non-autoload) and reconcile UsageBeacon weekly cron.
	 *
	 * @param bool $enabled Desired opt-in state.
	 * @return bool
	 */
	public static function set_opt_in( bool $enabled ): bool {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPT_IN_OPTION, $enabled ? 1 : 0, false );
		if ( class_exists( '\WenPai\PluginCore\Ecosystem\EcoServiceGuard' ) ) {
			$sid   = class_exists( '\WenPai\PluginCore\Telemetry\UsageBeacon' ) ? \WenPai\PluginCore\Telemetry\UsageBeacon::SERVICE_ID : 'telemetry_bugsink';
			$guard = new \WenPai\PluginCore\Ecosystem\EcoServiceGuard( 'feimail-smtp', array( $sid ) );
			$guard->set_service_enabled( $sid, $enabled );
		}
		}
		if ( class_exists( '\WenPai\PluginCore\Ecosystem\SuiteRegistrar' ) ) {
			$beacon = \WenPai\PluginCore\Ecosystem\SuiteRegistrar::beacon( Ecosystem::SLUG );
			if ( null !== $beacon ) {
				$beacon->register_cron();
			}
		}
		return true;
	}

	/**
	 * Register FeiMail SMTP with WenPai\PluginCore\Ecosystem\SuiteRegistrar (M1 + UsageBeacon).
	 *
	 * @return bool
	 */
	public static function register_suite(): bool {
		if ( ! class_exists( '\WenPai\PluginCore\Ecosystem\SuiteRegistrar' ) && ! ( defined( 'WPINC' ) && function_exists( 'did_action' ) && ! did_action( 'plugins_loaded' ) ) && function_exists( 'wenpai_plugin_core_boot' ) ) {
			wenpai_plugin_core_boot();
		}
		if ( ! class_exists( '\WenPai\PluginCore\Ecosystem\SuiteRegistrar' ) ) {
			return false;
		}
		$version = defined( 'FEIMAIL_SMTP_VERSION' ) ? (string) FEIMAIL_SMTP_VERSION : '1.1.1';
		\WenPai\PluginCore\Ecosystem\SuiteRegistrar::register(
			array(
				'slug'              => Ecosystem::SLUG,
				'name'              => Ecosystem::DEFAULT_BRAND,
				'plugin_name'       => Ecosystem::DEFAULT_PLUGIN_NAME,
				'version'           => $version,
				'homepage_url'      => Ecosystem::DEFAULT_HOMEPAGE_URL,
				'docs_url'          => Ecosystem::DEFAULT_DOCS_URL,
				'support_url'       => Ecosystem::DEFAULT_SUPPORT_URL,
				'multisite_profile' => 'M1',
				'store'             => MultisiteStore::store(),
				'diagnostics'       => array( __CLASS__, 'diagnostics_payload' ),
				'status'            => array( __CLASS__, 'suite_status_payload' ),
				'telemetry'         => self::beacon_spec(),
			)
		);
		return true;
	}

	/**
	 * Build secret-free diagnostic payload for SuiteRegistrar.
	 *
	 * @return array<string, mixed>
	 */
	public static function diagnostics_payload(): array {
		$snap   = Ecosystem::runtime_snapshot();
		$health = $snap['configured'] ? 'ok' : 'warn';
		return array(
			'version' => defined( 'FEIMAIL_SMTP_VERSION' ) ? (string) FEIMAIL_SMTP_VERSION : '1.1.1',
			'health'  => $health,
			'summary' => $snap['configured']
				? sprintf( 'SMTP 已配置（端口 %d / %s，成功 %d，失败 %d）', $snap['port'], strtoupper( $snap['encryption'] ), $snap['sent'], $snap['failed'] )
				: 'SMTP 主机尚未配置，当前回退至站点默认发信通道。',
			'details' => array(
				'mode'            => $snap['mode'],
				'configured'      => $snap['configured'],
				'port'            => $snap['port'],
				'encryption'      => $snap['encryption'],
				'auth_enabled'    => $snap['auth_enabled'],
				'logs_enabled'    => $snap['logs_enabled'],
				'has_credentials' => ! empty( $snap['has_credentials'] ),
			),
		);
	}

	/**
	 * Build SuiteRegistrar service status payload.
	 *
	 * @return array<string, string>
	 */
	public static function suite_status_payload(): array {
		$statuses = Ecosystem::filter_wpcy_service_status( array() );
		$entry    = isset( $statuses[ Ecosystem::SLUG ] ) ? $statuses[ Ecosystem::SLUG ] : array();
		return array(
			'status'       => isset( $entry['state'] ) ? (string) $entry['state'] : 'inactive',
			'summary'      => isset( $entry['summary'] ) ? (string) $entry['summary'] : '',
			'action_label' => isset( $entry['action_label'] ) ? (string) $entry['action_label'] : '',
			'action_url'   => isset( $entry['action_url'] ) ? (string) $entry['action_url'] : '',
		);
	}

	/**
	 * Return UsageBeacon telemetry configuration spec.
	 *
	 * @return array<string, mixed>
	 */
	public static function beacon_spec(): array {
		return array(
			'endpoint'          => self::ENDPOINT_URL,
			'opt_in_option'     => self::OPT_IN_OPTION,
			'features_callback' => array( __CLASS__, 'enabled_features' ),
		);
	}

	/**
	 * Return strictly zero-PII active feature flags for UsageBeacon.
	 *
	 * @return string[]
	 */
	public static function enabled_features(): array {
		$snap     = Ecosystem::runtime_snapshot();
		$features = array();
		if ( ! empty( $snap['configured'] ) ) {
			$features[] = 'smtp_configured';
		}
		if ( 'ssl' === $snap['encryption'] || 'tls' === $snap['encryption'] ) {
			$features[] = 'TLS_' . $snap['encryption'];
		}
		if ( ! empty( $snap['logs_enabled'] ) ) {
			$features[] = 'mail_logs';
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$features[] = 'multisite_m1';
		}
		return $features;
	}

	/**
	 * Build D-54 help_page() telemetry_opt_in config array.
	 *
	 * @param array<string, mixed> $display Display metadata.
	 * @return array<string, mixed>
	 */
	public static function help_page_config( array $display ): array {
		$action_url = function_exists( 'admin_url' ) ? admin_url( 'admin-post.php' ) : 'admin-post.php';
		$nonce      = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( self::NONCE_ACTION ) : '';
		return array(
			'enabled'        => self::is_opted_in(),
			'option_name'    => self::OPT_IN_OPTION,
			'action_url'     => $action_url,
			'ajax_action'    => self::POST_ACTION,
			'nonce'          => $nonce,
			'nonce_name'     => '_wpnonce',
			'endpoint_label' => 'updates.wenpai.net',
			'whitelabel'     => ! empty( $display['whitelabel'] ),
			'hide_links'     => ! empty( $display['hide_links'] ),
		);
	}

	/**
	 * Handle POST submission from Help page telemetry opt-in card.
	 *
	 * @return void
	 */
	public static function handle_post_save(): void {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient privileges!', 'feimail-smtp' ), '', array( 'response' => 403 ) );
			return;
		}
		check_admin_referer( self::NONCE_ACTION );

		$raw_val = isset( $_POST[ self::OPT_IN_OPTION ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::OPT_IN_OPTION ] ) ) : '0';
		$enabled = in_array( strtolower( trim( $raw_val ) ), array( '1', 'true', 'yes', 'on' ), true );
		self::set_opt_in( $enabled );

		if ( class_exists( 'Wenpai_Admin_Menu', false ) ) {
			$target = \Wenpai_Admin_Menu::url( Ecosystem::SLUG, array( 'tab' => 'help', 'settings-updated' => 'true' ) );
		} else {
			$target = function_exists( 'admin_url' )
				? admin_url( 'options-general.php?page=' . Ecosystem::SLUG . '&tab=help&settings-updated=true' )
				: 'options-general.php?page=' . Ecosystem::SLUG . '&tab=help&settings-updated=true';
		}
		wp_safe_redirect( $target );
		exit;
	}
}
