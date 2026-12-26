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
			wp_send_json_error( array( 'message' => esc_html__( '发信配置已由文派多站点网络管理员统一锁定。', 'feimail-smtp' ) ) );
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
				$options['disable_logs'] = ! empty( $post['disable_logs'] ) && '0' !== (string) $post['disable_logs'] && 'no' !== (string) $post['disable_logs'] ? 'yes' : '';
			}
			$options = MultisiteStore::enforce_subsite_options( $options, $base );
			update_option( 'feimail_smtp_options', $options );
			wp_send_json_success(
				array(
					'message'      => esc_html__( '发件人名称已保存。', 'feimail-smtp' ),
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
			$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( '网络设置', 'feimail-smtp' ) . '</a>';
		}
		return $links;
	}

	public static function register_menu(): void {
		add_submenu_page(
			'settings.php',
			esc_html__( '菲邮 SMTP 多站点设置', 'feimail-smtp' ),
			esc_html__( '菲邮', 'feimail-smtp' ),
			'manage_network_options',
			self::MENU_SLUG,
			array( self::class, 'render_page' )
		);
	}

	public static function process_save( array $post ) {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return new \WP_Error(
				'feimail_network_forbidden',
				__( '权限不足。', 'feimail-smtp' ),
				array( 'status' => 403 )
			);
		}

		$nonce = isset( $post[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $post[ self::NONCE_FIELD ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return new \WP_Error(
				'feimail_network_bad_nonce',
				__( '安全校验失败，请刷新页面后重试。', 'feimail-smtp' ),
				array( 'status' => 403 )
			);
		}

		$unslashed = array();
		foreach ( $post as $key => $val ) {
			$unslashed[ $key ] = is_string( $val ) ? wp_unslash( $val ) : $val;
		}
		if ( array_key_exists( 'enabled', $unslashed ) ) {
			$ev                   = strtolower( trim( (string) $unslashed['enabled'] ) );
			$unslashed['enabled'] = in_array( $ev, array( '1', 'true', 'yes', 'on' ), true ) ? 'yes' : 'no';
		}
		if ( array_key_exists( 'disable_logs', $unslashed ) ) {
			$dv                        = strtolower( trim( (string) $unslashed['disable_logs'] ) );
			$unslashed['disable_logs'] = in_array( $dv, array( '1', 'true', 'yes', 'on' ), true ) ? 'yes' : '';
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
			$code = $result->get_error_code();
			$msg  = 'feimail_network_forbidden' === $code
				? __( '权限不足，无法修改多站点发信设置。', 'feimail-smtp' )
				: ( 'feimail_network_bad_nonce' === $code
					? __( '安全校验失败，请刷新页面后重试。', 'feimail-smtp' )
					: __( '保存多站点发信设置失败，请稍后重试。', 'feimail-smtp' ) );
			wp_die( esc_html( $msg ), '', array( 'response' => 403 ) );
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
		if ( 'none' === $mode && class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::notice(
				array(
					'level' => 'info',
					'text'  => __( '当前网络策略已锁定全部发信参数，由网络管理员统一托管。', 'feimail-smtp' ),
				)
			);
		} elseif ( 'from_name' === $mode && class_exists( 'Wenpai_Admin_UI', false ) ) {
			\Wenpai_Admin_UI::notice(
				array(
					'level' => 'info',
					'text'  => __( '当前网络策略仅允许子站自定义发件人名称与日志开关，服务器由网络层统一托管。', 'feimail-smtp' ),
				)
			);
		}
	}

	private static function switch_html( string $id, string $name, bool $checked ): string {
		if ( class_exists( 'Wenpai_Admin_Settings', false ) ) {
			return \Wenpai_Admin_Settings::switch_html(
				array(
					'id'      => $id,
					'name'    => $name,
					'checked' => $checked,
					'on'      => '已开启',
					'off'     => '已关闭',
				)
			);
		}
		return '<input type="hidden" name="' . esc_attr( $name ) . '" value="0" />'
			. '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( $checked, true, false ) . ' />';
	}

	private static function render_net_field( string $label, string $control_html, string $lock_key = '', string $desc = '', string $for = '', array $attrs = array() ): void {
		$lock_html = '' !== $lock_key ? ' ' . MultisiteUI::network_lock_toggle_html( $lock_key ) : '';
		$combined  = $control_html . $lock_html;
		if ( class_exists( 'Wenpai_Admin_UI', false ) && method_exists( 'Wenpai_Admin_UI', 'field_row' ) ) {
			$args = array(
				'label'        => $label,
				'for'          => $for,
				'desc'         => $desc,
				'control_html' => $combined,
			);
			if ( ! empty( $attrs ) ) {
				$args['attrs'] = $attrs;
			}
			\Wenpai_Admin_UI::field_row( $args );
			return;
		}
		echo '<div class="field"><div class="field-label">' . esc_html( $label ) . '</div><div class="field-ctl">' . $combined . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			wp_die( esc_html__( '权限不足。', 'feimail-smtp' ), '', array( 'response' => 403 ) );
		}

		if ( function_exists( 'wenpai_admin_ui_boot' ) ) {
			wenpai_admin_ui_boot();
		}

		$opt        = NetworkConfig::get_network_options();
		$has_secret = NetworkConfig::is_encrypted( $opt['password'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flash flag.
		$updated    = isset( $_GET['updated'] ) && 'true' === $_GET['updated'];
		$action_url = network_admin_url( 'edit.php?action=' . self::SAVE_ACTION );
		$net_url    = network_admin_url( 'settings.php?page=' . self::MENU_SLUG );
		$display    = Ecosystem::display_meta();
		$version    = defined( 'FEIMAIL_SMTP_VERSION' ) ? (string) FEIMAIL_SMTP_VERSION : '1.1.1';
		$has_shell  = class_exists( 'Wenpai_Admin_Shell', false );
		$shell_cfg  = array(
			'slug'           => Ecosystem::SLUG,
			'name'           => $display['brand'],
			'mark_html'      => Ecosystem::brand_mark_svg(),
			'home_url'       => $net_url,
			'current'        => 'network',
			'row_icon_style' => 'bare',
			'tabs'           => array(
				array(
					'id'    => 'network',
					'label' => '全网配置',
					'url'   => $net_url,
				),
			),
			'whitelabel'     => (bool) ( $display['whitelabel'] || $display['hide_links'] ),
			'version'        => $display['plugin_name'] . ' ' . $version,
			'doc_url'        => $display['docs_url'],
			'doc_label'      => '使用文档',
		);

		if ( $has_shell ) {
			\Wenpai_Admin_Shell::open( $shell_cfg );
			\Wenpai_Admin_Shell::page_head( '文派多站点配置', '统一管理全网默认发信通道与字段锁定。' );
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

		\Wenpai_Admin_UI::card_open(
			array(
				'title' => '网络策略与菜单可见性',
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
		self::render_net_field(
			'启用多站点共享发信',
			self::switch_html( 'feimail-net-enabled', 'enabled', ! empty( $opt['enabled'] ) ),
			'',
			'开启后全网子站默认继承下方 SMTP 发信通道。',
			'feimail-net-enabled'
		);

		$policy_sel  = '<select id="feimail-net-policy" name="allow_subsite_override">';
		$policy_sel .= '<option value="none" ' . selected( $opt['allow_subsite_override'], 'none', false ) . '>强制统一全网配置（禁止子站覆盖）</option>';
		$policy_sel .= '<option value="from_name" ' . selected( $opt['allow_subsite_override'], 'from_name', false ) . '>仅允许子站自定义发件人名称</option>';
		$policy_sel .= '<option value="full" ' . selected( $opt['allow_subsite_override'], 'full', false ) . '>网络默认 + 按字段锁定（允许子站覆盖未锁定项）</option>';
		$policy_sel .= '</select>';
		self::render_net_field( '子站覆盖策略', $policy_sel, '', '', 'feimail-net-policy' );
		\Wenpai_Admin_UI::card_close();

		\Wenpai_Admin_UI::card_open(
			array(
				'title' => '默认 SMTP 通道与字段锁定',
				'icon'  => 'server',
			)
		);
		self::render_net_field( '发信驱动', '<input type="text" id="feimail-net-driver" name="driver" value="' . esc_attr( $opt['driver'] ) . '" placeholder="smtp" />', 'driver', '', 'feimail-net-driver' );
		self::render_net_field( '默认发件邮箱', '<input type="email" id="feimail-net-from" name="from" value="' . esc_attr( $opt['from'] ) . '" placeholder="noreply@yourdomain.cn" />', 'from', '', 'feimail-net-from' );
		self::render_net_field( '默认发件人名称', '<input type="text" id="feimail-net-from-name" name="from_name" value="' . esc_attr( $opt['from_name'] ) . '" placeholder="文派多站点通知" />', 'from_name', '', 'feimail-net-from-name' );
		self::render_net_field( 'SMTP 主机', '<input type="text" id="feimail-net-host" name="host" value="' . esc_attr( $opt['host'] ) . '" placeholder="smtp.feimail.com" />', 'host', '', 'feimail-net-host' );
		self::render_net_field( 'SMTP 端口', '<input type="number" id="feimail-net-port" name="port" value="' . esc_attr( (string) $opt['port'] ) . '" placeholder="465" />', 'port', '', 'feimail-net-port' );

		$sec_radios = \Wenpai_Admin_UI::seg_radio_html(
			array(
				'name'  => 'smtp_secure',
				'value' => (string) $opt['smtp_secure'],
				'label' => '加密方式',
				'items' => array( '' => '无', 'ssl' => 'SSL', 'tls' => 'TLS' ),
			)
		);
		self::render_net_field( '加密方式', $sec_radios, 'smtp_secure' );

		$auth_radios = \Wenpai_Admin_UI::seg_radio_html(
			array(
				'name'  => 'smtp_auth',
				'value' => (string) $opt['smtp_auth'],
				'label' => 'SMTP 身份认证',
				'items' => array( 'yes' => '开启', 'no' => '关闭' ),
			)
		);
		self::render_net_field( 'SMTP 身份认证', $auth_radios, 'smtp_auth' );

		$auth_dep = array( 'data-wenpai-depends-on' => 'smtp_auth', 'data-wenpai-depends-value' => 'yes' );
		self::render_net_field( 'SMTP 账号', '<input type="text" id="feimail-net-user" name="username" value="' . esc_attr( $opt['username'] ) . '" autocomplete="off" />', '', '', 'feimail-net-user', $auth_dep );

		$pwd_ctl = \Wenpai_Admin_UI::secret_input_html(
			array(
				'id'          => 'feimail-net-password',
				'name'        => 'password',
				'saved'       => $has_secret,
				'placeholder' => $has_secret ? '已加密保存，留空保持不变' : '请输入授权码或密码',
			)
		);
		if ( $has_secret ) {
			$pwd_ctl .= ' <label><input type="checkbox" name="clear_password" value="1" /> 清空已存密码</label>';
		}
		self::render_net_field(
			'SMTP 授权码',
			$pwd_ctl,
			'',
			$has_secret ? '网络凭据采用 AES-256-GCM 加密存储，不会暴露给子站。' : '',
			'feimail-net-password',
			$auth_dep
		);

		self::render_net_field(
			'关闭日志记录',
			self::switch_html( 'feimail-net-disable-logs', 'disable_logs', 'yes' === (string) $opt['disable_logs'] ),
			'disable_logs',
			'',
			'feimail-net-disable-logs'
		);

		\Wenpai_Admin_UI::card_close();
		\Wenpai_Admin_UI::savebar(
			array(
				'message'      => '有未保存的文派多站点网络发信更改',
				'submit_label' => '保存设置',
			)
		);
		echo '</form></div>';

		if ( $has_shell ) {
			\Wenpai_Admin_Shell::close( $shell_cfg );
		} else {
			echo '</div>';
		}
	}
}
