<?php
/**
 * Multisite M1 Network Admin governance & UI for FeiMail SMTP (MULTISITE-STD-2026-20).
 *
 * @package FeiMailSmtp
 */

namespace FeiMailSmtp;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class NetworkAdmin {

	const MENU_SLUG    = 'feimail-smtp-network';
	const SAVE_ACTION  = 'feimail_smtp_save_network_options';
	const NONCE_ACTION = 'feimail_smtp_network_config';
	const NONCE_FIELD  = 'feimail_smtp_network_nonce';

	public static function init(): void {
		add_action( 'network_admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'network_admin_edit_' . self::SAVE_ACTION, array( self::class, 'handle_save' ) );
		add_filter( 'network_admin_plugin_action_links', array( self::class, 'plugin_action_links' ), 10, 2 );
		add_action( 'wp_initialize_site', array( self::class, 'on_initialize_site' ), 20, 1 );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			MultisiteStore::register_cleanup_hook();
		}
	}

	public static function activate( bool $network_wide, callable $per_site_callback ): void {
		if ( function_exists( 'is_multisite' ) && is_multisite() && $network_wide ) {
			NetworkConfig::ensure_defaults();
			$site_ids = function_exists( 'get_sites' ) ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array();
			foreach ( (array) $site_ids as $blog_id ) {
				switch_to_blog( (int) $blog_id );
				try {
					call_user_func( $per_site_callback );
				} finally {
					restore_current_blog();
				}
			}
			return;
		}
		call_user_func( $per_site_callback );
	}

	public static function on_initialize_site( $new_site ): void {
		$blog_id = is_object( $new_site ) && isset( $new_site->blog_id ) ? (int) $new_site->blog_id : (int) $new_site;
		if ( $blog_id > 0 && function_exists( 'switch_to_blog' ) && function_exists( 'feimail_smtp_set_options' ) ) {
			switch_to_blog( $blog_id );
			try {
				feimail_smtp_set_options();
				if ( function_exists( 'feimail_smtp_set_stats' ) ) {
					feimail_smtp_set_stats();
				}
				if ( function_exists( 'feimail_smtp_ensure_auto_clear_scheduled' ) ) {
					feimail_smtp_ensure_auto_clear_scheduled();
				}
			} finally {
				restore_current_blog();
			}
		}
	}

	public static function maybe_handle_subsite_ajax_save( array $post ): bool {
		if ( ! NetworkConfig::is_network_sharing_enabled() ) {
			return false;
		}
		$policy = NetworkConfig::get_network_options()['allow_subsite_override'];
		if ( 'none' === $policy ) {
			wp_send_json_error( array( 'message' => esc_html__( 'SMTP settings are enforced by Network Admin.', 'feimail-smtp' ) ) );
			return true;
		}
		if ( 'from_name' === $policy ) {
			$existing = get_option( 'feimail_smtp_options', array() );
			$base     = is_array( $existing ) ? $existing : array();
			$options  = array_merge( NetworkConfig::default_site_options(), $base );
			if ( ! MultisiteStore::is_key_locked( 'from_name' ) ) {
				$from_name            = isset( $post['from_name'] ) ? wp_unslash( (string) $post['from_name'] ) : '';
				$options['from_name'] = sanitize_text_field( trim( $from_name ) );
			}
			if ( ! MultisiteStore::is_key_locked( 'disable_logs' ) ) {
				$options['disable_logs'] = isset( $post['disable_logs'] ) ? 'yes' : '';
			}
			$options = MultisiteStore::enforce_subsite_options( $options, $base );
			update_option( 'feimail_smtp_options', $options );
			wp_send_json_success(
				array(
					'message'      => esc_html__( 'From Name override saved!', 'feimail-smtp' ),
					'disable_logs' => $options['disable_logs'],
				)
			);
			return true;
		}
		return false;
	}

	public static function plugin_action_links( $links, $file ) {
		if ( defined( 'FEIMAIL_SMTP_PLUGIN_PAGE' ) && $file === urldecode( FEIMAIL_SMTP_PLUGIN_PAGE ) ) {
			$url     = network_admin_url( 'settings.php?page=' . self::MENU_SLUG );
			$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Network Settings', 'feimail-smtp' ) . '</a>';
		}
		return $links;
	}

	public static function register_menu(): void {
		add_submenu_page(
			'settings.php',
			esc_html__( '菲邮 SMTP 多站点设置', 'feimail-smtp' ),
			esc_html__( 'FeiMail SMTP', 'feimail-smtp' ),
			'manage_network_options',
			self::MENU_SLUG,
			array( self::class, 'render_page' )
		);
	}

	/**
	 * Validate privileges & nonce and persist network shared SMTP options, locks, and menu policy.
	 *
	 * @param array<string, mixed> $post Raw POST payload.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function process_save( array $post ) {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return new \WP_Error(
				'feimail_network_forbidden',
				__( 'Insufficient privileges!', 'feimail-smtp' ),
				array( 'status' => 403 )
			);
		}

		$nonce = isset( $post[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $post[ self::NONCE_FIELD ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return new \WP_Error(
				'feimail_network_bad_nonce',
				__( 'Security check failed.', 'feimail-smtp' ),
				array( 'status' => 403 )
			);
		}

		$unslashed = array();
		foreach ( $post as $key => $val ) {
			$unslashed[ $key ] = is_string( $val ) ? wp_unslash( $val ) : $val;
		}

		if ( array_key_exists( '_wenpai_hide_subsite_menu', $unslashed ) ) {
			$hide_raw = (string) $unslashed['_wenpai_hide_subsite_menu'];
			MultisiteStore::set_subsite_menu_hidden( in_array( strtolower( trim( $hide_raw ) ), array( '1', 'true', 'yes', 'on' ), true ) );
		}

		$saved = NetworkConfig::save_network_options( $unslashed );

		if ( isset( $unslashed['_wenpai_lock_scope'] ) ) {
			$submitted_locks = isset( $unslashed['_wenpai_locked_keys'] ) && is_array( $unslashed['_wenpai_locked_keys'] )
				? array_map( 'sanitize_key', $unslashed['_wenpai_locked_keys'] )
				: array();
			MultisiteStore::set_locked_keys( $submitted_locks );
		}

		return $saved;
	}

	public static function handle_save(): void {
		$result = self::process_save( $_POST );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 403 ) );
		}

		$redirect = add_query_arg(
			array(
				'page'    => self::MENU_SLUG,
				'updated' => 'true',
			),
			network_admin_url( 'settings.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function render_subsite_banner(): void {
		if ( ! NetworkConfig::is_network_sharing_enabled() ) {
			return;
		}
		MultisiteUI::render_scope_banner( false );
		$net  = NetworkConfig::get_network_options();
		$mode = $net['allow_subsite_override'];
		if ( 'none' === $mode ) {
			$msg = __( '文派多站点网络管理员已锁定全局 SMTP 发信配置，子站发信参数统一由网络层托管。', 'feimail-smtp' );
		} elseif ( 'from_name' === $mode ) {
			$msg = __( '文派多站点共享发信已启用：您可自定义当前子站的发件人名称，服务器与凭据由网络层统一托管。', 'feimail-smtp' );
		} else {
			$msg = __( '文派多站点默认发信已启用：留空主机与发件邮箱即自动继承全网默认通道，未锁定字段可由子站按需覆盖。', 'feimail-smtp' );
		}
		echo '<div class="notice notice-info inline"><p>' . esc_html( $msg ) . '</p></div>';
	}

	/**
	 * Render a single Network Admin field row via Wenpai_Admin_UI::row().
	 *
	 * @param string $title        Row title.
	 * @param string $control_html Escaped form control HTML.
	 * @param string $lock_key     Optional lockable field key.
	 * @param string $desc         Optional row description.
	 * @return void
	 */
	private static function render_net_row( string $title, string $control_html, string $lock_key = '', string $desc = '' ): void {
		$lock_html = '' !== $lock_key ? ' ' . MultisiteUI::network_lock_toggle_html( $lock_key ) : '';
		$combined  = $control_html . $lock_html;
		if ( class_exists( 'Wenpai_Admin_UI', false ) && method_exists( 'Wenpai_Admin_UI', 'row' ) ) {
			\Wenpai_Admin_UI::row(
				array(
					'title'        => $title,
					'desc'         => $desc,
					'control_html' => $combined,
				)
			);
			return;
		}
		echo '<div class="field wenpai-field--row"><div class="field-label">' . esc_html( $title ) . '</div><div class="field-ctl">' . $combined . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( 'Insufficient privileges!', 'feimail-smtp' ), '', array( 'response' => 403 ) );
		}

		if ( function_exists( 'wenpai_admin_ui_boot' ) ) {
			wenpai_admin_ui_boot();
		}

		$opt        = NetworkConfig::get_network_options();
		$has_secret = NetworkConfig::is_encrypted( $opt['password'] );
		$updated    = isset( $_GET['updated'] ) && 'true' === $_GET['updated'];
		$action_url = network_admin_url( 'edit.php?action=' . self::SAVE_ACTION );
		$display    = Ecosystem::display_meta();
		$version    = defined( 'FEIMAIL_SMTP_VERSION' ) ? (string) FEIMAIL_SMTP_VERSION : '1.1.1';
		$has_shell  = class_exists( 'Wenpai_Admin_Shell', false );
		$shell_cfg  = array(
			'slug'           => self::MENU_SLUG,
			'title'          => $display['brand'] . ' · 文派多站点',
			'version'        => $version,
			'home'           => network_admin_url( 'settings.php?page=' . self::MENU_SLUG ),
			'tab'            => 'network',
			'tabs'           => array(
				array(
					'id'    => 'network',
					'label' => '多站点默认与锁定',
					'url'   => network_admin_url( 'settings.php?page=' . self::MENU_SLUG ),
				),
			),
			'whitelabel'     => (bool) ( $display['whitelabel'] || $display['hide_links'] ),
			'footer_name'    => $display['plugin_name'],
			'footer_version' => $version,
			'footer_docs'    => $display['docs_url'],
		);

		if ( $has_shell ) {
			\Wenpai_Admin_Shell::open( $shell_cfg );
		} else {
			echo '<div class="wrap wenpai-app">';
		}

		echo '<div class="wenpai-stack">';
		if ( $updated && class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::notice(
				array(
					'level' => 'ok',
					'text'  => __( '文派多站点 SMTP 网络配置已保存。', 'feimail-smtp' ),
				)
			);
		}
		MultisiteUI::render_scope_banner( true );

		echo '<form method="post" action="' . esc_url( $action_url ) . '" id="feimail-smtp-network-form" class="wenpai-stack">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="_wenpai_lock_scope" value="network" />';

		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::card_open(
				array(
					'title' => '文派多站点发信策略与菜单可见性',
					'icon'  => 'shield-check',
				)
			);
			if ( method_exists( 'Wenpai_Admin_UI', 'network_hide_subsite_menu_row' ) ) {
				\Wenpai_Admin_UI::network_hide_subsite_menu_row(
					array(
						'checked' => MultisiteStore::is_subsite_menu_hidden(),
					)
				);
			}
		}

		self::render_net_row(
			'启用多站点共享发信',
			'<label><input type="checkbox" name="enabled" value="yes" ' . checked( $opt['enabled'], true, false ) . ' /> 在全网子站启用共享默认 SMTP 通道</label>'
		);

		$policy_sel  = '<select name="allow_subsite_override">';
		$policy_sel .= '<option value="none" ' . selected( $opt['allow_subsite_override'], 'none', false ) . '>强制统一全网配置（禁止子站覆盖）</option>';
		$policy_sel .= '<option value="from_name" ' . selected( $opt['allow_subsite_override'], 'from_name', false ) . '>仅允许子站自定义发件人名称</option>';
		$policy_sel .= '<option value="full" ' . selected( $opt['allow_subsite_override'], 'full', false ) . '>网络默认 + 按字段锁定（允许子站覆盖未锁定项）</option>';
		$policy_sel .= '</select>';
		self::render_net_row( '子站覆盖策略', $policy_sel );

		self::render_net_row(
			'发信驱动',
			'<input type="text" name="driver" value="' . esc_attr( $opt['driver'] ) . '" class="regular-text" placeholder="smtp" />',
			'driver'
		);
		self::render_net_row(
			'默认发件邮箱',
			'<input type="email" name="from" value="' . esc_attr( $opt['from'] ) . '" class="regular-text" placeholder="noreply@example-network.invalid" />',
			'from'
		);
		self::render_net_row(
			'默认发件人名称',
			'<input type="text" name="from_name" value="' . esc_attr( $opt['from_name'] ) . '" class="regular-text" placeholder="文派多站点通知" />',
			'from_name'
		);
		self::render_net_row(
			'SMTP 主机',
			'<input type="text" name="host" value="' . esc_attr( $opt['host'] ) . '" class="regular-text" placeholder="smtp.feimail.com" />',
			'host'
		);
		self::render_net_row(
			'SMTP 端口',
			'<input type="number" name="port" value="' . esc_attr( (string) $opt['port'] ) . '" class="small-text" placeholder="465" />',
			'port'
		);

		$sec_radios = '<div class="seg seg--radio" role="radiogroup">';
		foreach ( array( '' => '无', 'ssl' => 'SSL', 'tls' => 'TLS' ) as $val => $label ) {
			$sec_radios .= '<label><input type="radio" name="smtp_secure" value="' . esc_attr( $val ) . '" ' . checked( $opt['smtp_secure'], $val, false ) . ' /><span>' . esc_html( $label ) . '</span></label>';
		}
		$sec_radios .= '</div>';
		self::render_net_row( '加密方式', $sec_radios, 'smtp_secure' );

		$auth_radios = '<div class="seg seg--radio" role="radiogroup">';
		foreach ( array( 'yes' => '开启', 'no' => '关闭' ) as $val => $label ) {
			$auth_radios .= '<label><input type="radio" name="smtp_auth" value="' . esc_attr( $val ) . '" ' . checked( $opt['smtp_auth'], $val, false ) . ' /><span>' . esc_html( $label ) . '</span></label>';
		}
		$auth_radios .= '</div>';
		self::render_net_row( 'SMTP 身份认证', $auth_radios, 'smtp_auth' );

		self::render_net_row(
			'SMTP 账号',
			'<input type="text" name="username" value="' . esc_attr( $opt['username'] ) . '" class="regular-text" autocomplete="off" />'
		);

		$pwd_ctl = '<input type="password" name="password" value="" class="regular-text" autocomplete="new-password" placeholder="' . esc_attr( $has_secret ? '已加密保存，留空保持不变' : '' ) . '" />';
		if ( $has_secret ) {
			$pwd_ctl .= ' <label><input type="checkbox" name="clear_password" value="1" /> 清空已存密码</label>';
		}
		self::render_net_row(
			'SMTP 授权码 / 密码',
			$pwd_ctl,
			'',
			$has_secret ? '网络凭据采用 AES-256-GCM 加密存储，不会暴露给子站。' : ''
		);

		self::render_net_row(
			'关闭日志记录',
			'<label><input type="checkbox" name="disable_logs" value="yes" ' . checked( $opt['disable_logs'], 'yes', false ) . ' /> 全网默认关闭发信日志记录</label>',
			'disable_logs'
		);

		if ( class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::card_close();
			\Wenpai_Admin_UI::savebar(
				array(
					'message'      => '有未保存的文派多站点网络发信更改',
					'submit_label' => '保存网络设置',
				)
			);
		} else {
			submit_button( esc_html__( '保存网络设置', 'feimail-smtp' ) );
		}
		echo '</form></div>';

		if ( $has_shell ) {
			\Wenpai_Admin_Shell::close( $shell_cfg );
		} else {
			echo '</div>';
		}
	}
}
