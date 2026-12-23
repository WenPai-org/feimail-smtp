<?php
/**
 * Email log AJAX and scheduled cleanup callbacks for FeiMail SMTP.
 *
 * @package FeiMailSmtp
 */

if (!defined('ABSPATH')) {
    exit;
}

use FeiMailSmtp\Db;

add_action('wp_ajax_feimail_smtp_get_logs', 'feimail_smtp_get_logs');
add_action('wp_ajax_feimail_smtp_clear_logs', 'feimail_smtp_clear_logs');
add_action('wp_ajax_feimail_smtp_save_auto_clear', 'feimail_smtp_save_auto_clear');

function feimail_smtp_get_logs() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => esc_html__( '无权执行此操作。', 'feimail-smtp' ) ), 403 );
        return;
    }
    check_ajax_referer('feimail_smtp_logs', 'security');
    $result = Db::create()->get();
    $records_count = Db::create()->records_count();
    foreach ($result as $key => $value) {
        foreach ($value as $index => $data) {
            if ($index == 'message') {
                if (!preg_match('/<br>/', $data) && !preg_match('/<p>/', $data)) $data = nl2br($data);
                $result[$key][$index] = wp_kses_post($data);
            } elseif (is_serialized($data)) {
                $result[$key][$index] = implode(',', array_map('esc_html', maybe_unserialize($data)));
            } else {
                $result[$key][$index] = esc_html($data);
            }
        }
    }
    $response = [
        'draw' => isset($_GET['draw']) ? absint($_GET['draw']) : 1,
        'recordsTotal' => $records_count,
        'recordsFiltered' => $records_count,
        'data' => $result
    ];
    if (isset($_GET['search']['value']) && !empty($_GET['search']['value'])) {
        $response['recordsFiltered'] = count($result);
    }
    wp_send_json($response);
}

function feimail_smtp_clear_logs() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => esc_html__( '无权执行此操作。', 'feimail-smtp' ) ), 403 );
        return;
    }
    check_ajax_referer('feimail_smtp_logs', 'security');
    global $wpdb;
    $table = $wpdb->prefix . 'feimail_smtp_logs';
    $wpdb->query("DELETE FROM {$table}");
    wp_send_json_success(['message' => esc_html__('Logs cleared successfully!', 'feimail-smtp')]);
}

function feimail_smtp_save_auto_clear() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => esc_html__( '无权执行此操作。', 'feimail-smtp' ) ), 403 );
        return;
    }
    check_ajax_referer('feimail_smtp_logs', 'security');
    $days = isset($_POST['days']) ? max(1, absint($_POST['days'])) : 30;
    update_option('feimail_smtp_auto_clear_days', $days, false);
    if (!wp_next_scheduled('feimail_smtp_auto_clear_logs')) {
        wp_schedule_event(time(), 'daily', 'feimail_smtp_auto_clear_logs');
    }
    wp_send_json_success(['message' => esc_html__('Auto-clear settings saved!', 'feimail-smtp')]);
}


add_action('feimail_smtp_auto_clear_logs', 'feimail_smtp_auto_clear_logs');
function feimail_smtp_auto_clear_logs() {
    global $wpdb;
    $days = get_option('feimail_smtp_auto_clear_days', 30);
    $table = $wpdb->prefix . 'feimail_smtp_logs';
    $day_in_seconds = defined('DAY_IN_SECONDS') ? DAY_IN_SECONDS : 86400;
    $cutoff = gmdate('Y-m-d H:i:s', time() - max(1, (int) $days) * $day_in_seconds);
    $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE timestamp < %s", $cutoff));
}

