<?php
/**
 * Uninstall cleanup for FeiMail SMTP.
 *
 * Runs standalone without loading plugin classes or vendored libraries.
 * Removes FeiMail SMTP options, transients, scheduled hooks, and Multisite
 * network options while preserving adjacent and core WordPress data.
 *
 * @package FeiMailSmtp
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clean FeiMail SMTP site-level options, transients, and scheduled hooks for the active blog.
 *
 * @return void
 */
function feimail_smtp_uninstall_site_data() {
	$options = array(
		'feimail_smtp_options',
		'feimail_smtp_stats',
		'feimail_smtp_auto_clear_days',
		'feimail_smtp_migration_done',
		'feimail_smtp_ms_store',
		'feimail_smtp_telemetry_opt_in',
		'_feimail_smtp_demo_backup',
		'_feimail_smtp_demo_state',
		'_feimail_smtp_demo_stats',
	);

	if ( function_exists( 'delete_option' ) ) {
		foreach ( $options as $option_name ) {
			delete_option( $option_name );
		}
	}

	if (
		isset( $GLOBALS['wpdb'] )
		&& is_object( $GLOBALS['wpdb'] )
		&& ! empty( $GLOBALS['wpdb']->options )
		&& method_exists( $GLOBALS['wpdb'], 'prepare' )
		&& method_exists( $GLOBALS['wpdb'], 'esc_like' )
	) {
		$wpdb           = $GLOBALS['wpdb'];
		$transient_like = $wpdb->esc_like( '_transient_feimail_smtp_' ) . '%';
		$timeout_like   = $wpdb->esc_like( '_transient_timeout_feimail_smtp_' ) . '%';
		$prefix_len     = strlen( '_transient_' );

		if ( method_exists( $wpdb, 'get_col' ) && function_exists( 'delete_transient' ) ) {
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
					$transient_like
				)
			);
			if ( is_array( $rows ) ) {
				foreach ( $rows as $option_key ) {
					$option_key = (string) $option_key;
					if ( 0 === strpos( $option_key, '_transient_feimail_smtp_' ) ) {
						delete_transient( substr( $option_key, $prefix_len ) );
					}
				}
			}
		}

		if ( method_exists( $wpdb, 'query' ) ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
					$transient_like,
					$timeout_like
				)
			);
		}
	}

	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( 'feimail_smtp_auto_clear_logs' );
		wp_clear_scheduled_hook( 'wenpai_core_usage_beacon_feimail_smtp' );
	}
}

/**
 * Clean Multisite network-level FeiMail SMTP site options and site transients.
 *
 * @return void
 */
function feimail_smtp_uninstall_network_data() {
	if ( function_exists( 'delete_site_option' ) ) {
		delete_site_option( 'feimail_smtp_network_options' );
		delete_site_option( 'feimail_smtp_ms_store' );
		delete_site_option( 'wenpai_core_hide_subsite_menu_feimail-smtp' );
	}

	if (
		isset( $GLOBALS['wpdb'] )
		&& is_object( $GLOBALS['wpdb'] )
		&& ! empty( $GLOBALS['wpdb']->sitemeta )
		&& method_exists( $GLOBALS['wpdb'], 'prepare' )
		&& method_exists( $GLOBALS['wpdb'], 'esc_like' )
	) {
		$wpdb                = $GLOBALS['wpdb'];
		$site_transient_like = $wpdb->esc_like( '_site_transient_feimail_smtp_' ) . '%';
		$site_timeout_like   = $wpdb->esc_like( '_site_transient_timeout_feimail_smtp_' ) . '%';
		$prefix_len          = strlen( '_site_transient_' );

		if ( method_exists( $wpdb, 'get_col' ) && function_exists( 'delete_site_transient' ) ) {
			$rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s",
					$site_transient_like
				)
			);
			if ( is_array( $rows ) ) {
				foreach ( $rows as $meta_key ) {
					$meta_key = (string) $meta_key;
					if ( 0 === strpos( $meta_key, '_site_transient_feimail_smtp_' ) ) {
						delete_site_transient( substr( $meta_key, $prefix_len ) );
					}
				}
			}
		}

		if ( method_exists( $wpdb, 'query' ) ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
					$site_transient_like,
					$site_timeout_like
				)
			);
		}
	}
}

if ( function_exists( 'is_multisite' ) && is_multisite() ) {
	if ( function_exists( 'get_sites' ) && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
		$feimail_smtp_site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		if ( is_array( $feimail_smtp_site_ids ) ) {
			foreach ( $feimail_smtp_site_ids as $feimail_smtp_blog_id ) {
				switch_to_blog( (int) $feimail_smtp_blog_id );
				feimail_smtp_uninstall_site_data();
				restore_current_blog();
			}
		}
	} else {
		feimail_smtp_uninstall_site_data();
	}

	feimail_smtp_uninstall_network_data();
} else {
	feimail_smtp_uninstall_site_data();
}

if ( function_exists( 'delete_site_transient' ) ) {
	$feimail_smtp_plugin_hash = md5( 'feimail-smtp/feimail-smtp.php' );
	delete_site_transient( 'wenpai_upd_neg_' . $feimail_smtp_plugin_hash );
	delete_site_transient( 'wenpai_upd_inf_' . $feimail_smtp_plugin_hash );
}
