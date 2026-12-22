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
    check_ajax_referer('feimail_smtp_logs', 'security');
    global $wpdb;
    $table = $wpdb->prefix . 'feimail_smtp_logs';
    $wpdb->query("TRUNCATE TABLE $table");
    wp_send_json_success(['message' => esc_html__('Logs cleared successfully!', 'feimail-smtp')]);
}

function feimail_smtp_save_auto_clear() {
    check_ajax_referer('feimail_smtp_logs', 'security');
    $days = isset($_POST['days']) ? absint($_POST['days']) : 30;
    update_option('feimail_smtp_auto_clear_days', $days);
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
    $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE timestamp < DATE_SUB(NOW(), INTERVAL %d DAY)", $days));
}

