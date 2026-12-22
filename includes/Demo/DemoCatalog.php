<?php
/**
 * Deterministic zero-PII fixture catalog for FeiMail SMTP (DEMO-STD-2026-21).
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

final class DemoCatalog {

	/**
	 * Site options tracked in backup snapshot.
	 *
	 * @return string[]
	 */
	public static function tracked_site_options(): array {
		return array(
			'feimail_smtp_options',
			'feimail_smtp_stats',
			'feimail_smtp_auto_clear_days',
			MultisiteStore::STORE_OPTION,
			Telemetry::OPT_IN_OPTION,
		);
	}

	/**
	 * Network site options tracked in backup snapshot.
	 *
	 * @return string[]
	 */
	public static function tracked_network_options(): array {
		return array(
			NetworkConfig::SITE_OPTION,
			MultisiteStore::STORE_OPTION,
			'wenpai_core_hide_subsite_menu_feimail-smtp',
		);
	}

	/**
	 * Return deterministic zero-PII fixture definition for a target state.
	 *
	 * @param string $state One of: empty, demo, error, multisite.
	 * @return array<string, mixed>
	 */
	public static function fixture_for_state( string $state ): array {
		if ( 'empty' === $state ) {
			return array(
				'site'  => array(
					'feimail_smtp_options'         => NetworkConfig::default_site_options(),
					'feimail_smtp_stats'           => array(
						'total_emails'     => 0,
						'successful_sends' => 0,
						'failed_sends'     => 0,
						'last_send_time'   => null,
					),
					'feimail_smtp_auto_clear_days' => 180,
				),
				'stats' => array(
					'active' => true,
					'state'  => 'empty',
				),
			);
		}

		if ( 'error' === $state ) {
			return array(
				'site'  => array(
					'feimail_smtp_options'         => array(
						'from'         => 'notice@example-site.invalid',
						'from_name'    => '示例站点通知',
						'host'         => 'smtp.feimail.invalid',
						'port'         => 465,
						'smtp_secure'  => 'ssl',
						'smtp_auth'    => 'yes',
						'username'     => '',
						'password'     => '',
						'disable_logs' => '',
					),
					'feimail_smtp_stats'           => array(
						'total_emails'     => 16,
						'successful_sends' => 11,
						'failed_sends'     => 5,
						'last_send_time'   => '2026-12-22 10:15:00',
					),
					'feimail_smtp_auto_clear_days' => 90,
				),
				'stats' => array(
					'active'       => true,
					'state'        => 'error',
					'error_code'   => 'SMTP_535',
					'notice_level' => 'warn',
					'notice_text'  => '演示故障态：SMTP 授权码未配置或已失效（错误码 535），发信已降级记录（无外部连接模拟）。',
				),
			);
		}

		if ( 'multisite' === $state ) {
			$net_opts = array(
				'enabled'                => true,
				'driver'                 => 'smtp',
				'host'                   => 'smtp.feimail.invalid',
				'port'                   => 465,
				'smtp_secure'            => 'ssl',
				'smtp_auth'              => 'yes',
				'username'               => 'mailer@example-network.invalid',
				'password'               => '',
				'from'                   => 'noreply@example-network.invalid',
				'from_name'              => '文派多站点统一通知',
				'allow_subsite_override' => 'from_name',
				'disable_logs'           => '',
			);
			return array(
				'site'            => array(
					'feimail_smtp_options'         => NetworkConfig::default_site_options(),
					'feimail_smtp_stats'           => array(
						'total_emails'     => 92,
						'successful_sends' => 92,
						'failed_sends'     => 0,
						'last_send_time'   => '2026-12-22 11:00:00',
					),
					'feimail_smtp_auto_clear_days' => 180,
				),
				'network_options' => $net_opts,
				'locked'          => array( 'driver', 'from', 'host', 'port', 'smtp_secure', 'smtp_auth' ),
				'blog_2_override' => array(
					'from_name'    => '示例资讯分站通知',
					'disable_logs' => '',
				),
				'stats'           => array(
					'active' => true,
					'state'  => 'multisite',
				),
			);
		}

		return array(
			'site'  => array(
				'feimail_smtp_options'         => array(
					'from'         => 'notice@example-site.invalid',
					'from_name'    => '示例站点通知中心',
					'host'         => 'smtp.feimail.invalid',
					'port'         => 465,
					'smtp_secure'  => 'ssl',
					'smtp_auth'    => 'yes',
					'username'     => '',
					'password'     => '',
					'disable_logs' => '',
				),
				'feimail_smtp_stats'           => array(
					'total_emails'     => 128,
					'successful_sends' => 126,
					'failed_sends'     => 2,
					'last_send_time'   => '2026-12-22 12:00:00',
				),
				'feimail_smtp_auto_clear_days' => 180,
			),
			'stats' => array(
				'active' => true,
				'state'  => 'demo',
			),
		);
	}
}
