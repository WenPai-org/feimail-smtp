<?php

namespace FeiMailSmtp;

if (!defined('ABSPATH')) {
    exit;
}

class Abilities
{
    const CATEGORY = 'feimail';

    public static function init(): void
    {
        add_action('wp_abilities_api_categories_init', [self::class, 'register_category']);
        add_action('wp_abilities_api_init', [self::class, 'register_abilities'], 20);
        add_filter('wp_ability_validate_input', [self::class, 'allow_null_optional_input'], 10, 3);
        add_filter('wpbee_connect_external_tools', [self::class, 'register_wpbee_tools']);
    }

    public static function register_category(): void
    {
        if (!function_exists('wp_register_ability_category')) {
            return;
        }
        if (function_exists('wp_has_ability_category') && wp_has_ability_category(self::CATEGORY)) {
            return;
        }
        wp_register_ability_category(
            self::CATEGORY,
            [
                'label'       => __('菲邮 SMTP', 'feimail-smtp'),
                'description' => __('菲邮 SMTP 发信配置状态与脱敏日志只读诊断工具。', 'feimail-smtp'),
            ]
        );
    }

    public static function register_abilities(): void
    {
        if (!function_exists('wp_register_ability')) {
            return;
        }
        foreach (self::get_tools() as $name => $tool) {
            if (function_exists('wp_has_ability') && wp_has_ability($name)) {
                continue;
            }
            wp_register_ability(
                $name,
                [
                    'label'               => $tool['label'],
                    'description'         => $tool['description'],
                    'category'            => $tool['category'],
                    'input_schema'        => $tool['input_schema'],
                    'output_schema'       => $tool['output_schema'],
                    'permission_callback' => $tool['permission_callback'],
                    'execute_callback'    => $tool['execute_callback'],
                    'meta'                => [
                        'public'       => true,
                        'show_in_rest' => true,
                        'annotations'  => $tool['annotations'],
                        'mcp'          => ['public' => true],
                    ],
                ]
            );
        }
    }

    public static function allow_null_optional_input($validity, $input, $name)
    {
        if (true === $validity || null !== $input) {
            return $validity;
        }
        $tools = self::get_tools();
        if (isset($tools[(string) $name]) && empty($tools[(string) $name]['input_schema']['required'])) {
            return true;
        }
        return $validity;
    }

    public static function register_wpbee_tools($tools): array
    {
        if (!is_array($tools)) {
            $tools = [];
        }
        foreach (self::get_tools() as $name => $tool) {
            if (!isset($tools[$name])) {
                $tools[$name] = $tool;
            }
        }
        return $tools;
    }

    public static function get_tools(): array
    {
        $readonly = [
            'readonly'    => true,
            'destructive' => false,
            'idempotent'  => true,
        ];
        $output = [
            'type'                 => 'object',
            'additionalProperties' => true,
        ];

        return [
            'feimail/status'      => [
                'label'               => __('菲邮发信状态诊断', 'feimail-smtp'),
                'description'         => '返回当前站点生效的菲邮 SMTP 发信模式（single / network_inherited / subsite_override）、主机与端口、加密方式、发件人地址与名称，以及最近发信成功率统计。只读，不返回任何明文密码或 API Key。',
                'category'            => self::CATEGORY,
                'annotations'         => $readonly,
                'input_schema'        => [
                    'type'                 => 'object',
                    'properties'           => [],
                    'additionalProperties' => false,
                ],
                'output_schema'       => $output,
                'permission_callback' => [self::class, 'check_permission'],
                'execute_callback'    => [self::class, 'execute_status'],
            ],
            'feimail/recent-logs' => [
                'label'               => __('菲邮最近发信日志摘要', 'feimail-smtp'),
                'description'         => '分页返回当前站点最近发信日志脱敏摘要（状态、时间、主题摘要、错误码、掩码收件人）。只读，严禁返回邮件完整正文、邮件头或凭据。',
                'category'            => self::CATEGORY,
                'annotations'         => $readonly,
                'input_schema'        => [
                    'type'                 => 'object',
                    'properties'           => [
                        'page'     => [
                            'type'        => 'integer',
                            'minimum'     => 1,
                            'default'     => 1,
                            'description' => '页码，从 1 开始。',
                        ],
                        'per_page' => [
                            'type'        => 'integer',
                            'minimum'     => 1,
                            'maximum'     => 100,
                            'default'     => 20,
                            'description' => '每页返回条数（1-100，默认 20）。',
                        ],
                        'status'   => [
                            'type'        => 'string',
                            'enum'        => ['all', 'sent', 'failed'],
                            'default'     => 'all',
                            'description' => '按状态过滤：all、sent 或 failed。',
                        ],
                    ],
                    'additionalProperties' => false,
                ],
                'output_schema'       => $output,
                'permission_callback' => [self::class, 'check_permission'],
                'execute_callback'    => [self::class, 'execute_recent_logs'],
            ],
        ];
    }

    public static function check_permission($input = []): bool
    {
        return (bool) current_user_can('manage_options');
    }

    public static function execute_status($input = []): array
    {
        $cfg = NetworkConfig::resolve(false);
        $stats = function_exists('get_option') ? get_option('feimail_smtp_stats', []) : [];
        $stats = is_array($stats) ? $stats : [];

        $total = isset($stats['total_emails']) ? max(0, (int) $stats['total_emails']) : 0;
        $success = isset($stats['successful_sends']) ? max(0, (int) $stats['successful_sends']) : 0;
        $failed = isset($stats['failed_sends']) ? max(0, (int) $stats['failed_sends']) : 0;
        $denom = max($total, $success + $failed);
        $rate = $denom > 0 ? round(min(100.0, ($success / $denom) * 100), 2) : 0.0;

        return [
            'mode'            => (string) $cfg['mode'],
            'override_scope'  => (string) $cfg['override_scope'],
            'is_multisite'    => (bool) (function_exists('is_multisite') && is_multisite()),
            'blog_id'         => function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1,
            'configured'      => ($cfg['host'] !== '' && is_email($cfg['from'])),
            'driver'          => (string) $cfg['driver'],
            'host'            => (string) $cfg['host'],
            'port'            => $cfg['port'] !== '' ? (int) $cfg['port'] : 0,
            'encryption'      => $cfg['smtp_secure'] !== '' ? (string) $cfg['smtp_secure'] : 'none',
            'smtp_secure'     => (string) $cfg['smtp_secure'],
            'smtp_auth'       => ('yes' === $cfg['smtp_auth']),
            'has_credentials' => (bool) $cfg['has_credentials'],
            'from_email'      => (string) $cfg['from'],
            'from_name'       => (string) $cfg['from_name'],
            'logs_enabled'    => ('yes' !== $cfg['disable_logs']),
            'stats'           => [
                'total_emails'     => $total,
                'successful_sends' => $success,
                'failed_sends'     => $failed,
                'success_rate'     => $rate,
                'last_send_time'   => $stats['last_send_time'] ?? null,
            ],
        ];
    }

    public static function execute_recent_logs($input = []): array
    {
        $input = is_array($input) ? $input : [];
        $page = isset($input['page']) ? max(1, (int) $input['page']) : 1;
        $per_page = isset($input['per_page']) ? min(100, max(1, (int) $input['per_page'])) : 20;
        $status_filter = isset($input['status']) && in_array($input['status'], ['all', 'sent', 'failed'], true)
            ? $input['status']
            : 'all';
        $offset = ($page - 1) * $per_page;

        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->prefix)) {
            return ['items' => [], 'page' => $page, 'per_page' => $per_page, 'total' => 0, 'total_pages' => 0];
        }

        $table = preg_replace('/[^A-Za-z0-9_]/', '', (string) $wpdb->prefix . 'feimail_smtp_logs');
        $where = '';
        if ('sent' === $status_filter) {
            $where = "WHERE (`error` IS NULL OR `error` = '')";
        } elseif ('failed' === $status_filter) {
            $where = "WHERE (`error` IS NOT NULL AND `error` <> '')";
        }

        // Structurally exclude `message`, `headers`, and `embeds` columns from SQL query.
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}` {$where}");
        $sql = $wpdb->prepare(
            "SELECT `id`, `timestamp`, `to`, `subject`, `error` FROM `{$table}` {$where} ORDER BY `id` DESC LIMIT %d OFFSET %d",
            $per_page,
            $offset
        );
        $rows = $wpdb->get_results($sql, ARRAY_A);
        $rows = is_array($rows) ? $rows : [];

        $items = [];
        foreach ($rows as $row) {
            $raw_error = isset($row['error']) ? trim((string) $row['error']) : '';
            $is_failed = ($raw_error !== '');
            $items[] = [
                'id'              => isset($row['id']) ? (int) $row['id'] : 0,
                'status'          => $is_failed ? 'failed' : 'sent',
                'timestamp'       => isset($row['timestamp']) ? (string) $row['timestamp'] : '',
                'recipient'       => self::mask_recipients((string) ($row['to'] ?? '')),
                'subject_summary' => self::summarize_subject((string) ($row['subject'] ?? '')),
                'error_code'      => $is_failed ? self::extract_error_code($raw_error) : null,
            ];
        }

        return [
            'items'       => $items,
            'page'        => $page,
            'per_page'    => $per_page,
            'total'       => $total,
            'total_pages' => $total > 0 ? (int) ceil($total / $per_page) : 0,
        ];
    }

    public static function mask_recipients(string $raw_to): string
    {
        $unserialized = function_exists('maybe_unserialize') ? maybe_unserialize($raw_to) : $raw_to;
        $parts = is_array($unserialized) ? $unserialized : preg_split('/[,;]+/', $raw_to);
        $masked = [];
        foreach ((array) $parts as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (preg_match('/<([^>]+)>/', $entry, $m)) {
                $entry = trim($m[1]);
            }
            $at = strpos($entry, '@');
            if (false === $at || $at === 0) {
                $masked[] = '***';
                continue;
            }
            $local = substr($entry, 0, $at);
            $domain = substr($entry, $at + 1);
            if (strlen($local) <= 2) {
                $masked_local = substr($local, 0, 1) . '***';
            } else {
                $masked_local = substr($local, 0, 1) . '***' . substr($local, -1);
            }
            $masked[] = $masked_local . '@' . $domain;
        }
        return implode(', ', $masked);
    }

    public static function summarize_subject(string $subject): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags($subject)));
        // Redact URLs, secret assignments, and 4-8 digit verification codes.
        $clean = preg_replace('#https?://\S+#i', '[URL]', $clean);
        $clean = preg_replace('/(?:password|passwd|pwd|token|secret|api[_-]?key|code)\s*[:=]\s*\S+/i', '[REDACTED]', $clean);
        $clean = preg_replace('/\b\d{4,8}\b/', '[CODE]', $clean);
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($clean, 'UTF-8') > 48 ? mb_substr($clean, 0, 48, 'UTF-8') . '…' : $clean;
        }
        return strlen($clean) > 48 ? substr($clean, 0, 48) . '...' : $clean;
    }

    public static function extract_error_code(string $error): string
    {
        if (preg_match('/\b([45]\d{2})\b/', $error, $m)) {
            return 'SMTP_' . $m[1];
        }
        $lower = strtolower($error);
        if (strpos($lower, 'auth') !== false || strpos($lower, 'credential') !== false || strpos($lower, 'password') !== false) {
            return 'smtp_auth_failed';
        }
        if (strpos($lower, 'connect') !== false || strpos($lower, 'timed out') !== false || strpos($lower, 'timeout') !== false) {
            return 'smtp_connect_failed';
        }
        if (strpos($lower, 'tls') !== false || strpos($lower, 'ssl') !== false || strpos($lower, 'certificate') !== false) {
            return 'smtp_tls_failed';
        }
        if (strpos($lower, 'recipient') !== false || strpos($lower, 'rcpt') !== false) {
            return 'smtp_recipient_rejected';
        }
        return 'mail_send_failed';
    }
}
