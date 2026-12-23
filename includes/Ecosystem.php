<?php
/**
 * WenPai L0 ecosystem integration and D-54 help page renderer for FeiMail SMTP.
 *
 * Implements:
 * - `wenpai_plugin_display` white-label brand & official link hiding.
 * - `wenpai_site_diagnostics` + `wenpai_admin_ui_site_diagnostics` zero-secret summary.
 * - `wpcy_service_status` live status reporting for WP-China-Yes hub.
 * - D-54 `Wenpai_Admin_UI::help_page()` + `affiliated_plugins()` renderer.
 *
 * @package FeiMailSmtp
 */

namespace FeiMailSmtp;

if (!defined('ABSPATH')) {
    exit;
}

class Ecosystem
{
    public const SLUG = 'feimail-smtp';
    public const DEFAULT_BRAND = '菲邮 SMTP';
    public const DEFAULT_PLUGIN_NAME = 'FeiMail SMTP';
    public const DEFAULT_HOMEPAGE_URL = 'https://feimail.com/';
    public const DEFAULT_DOCS_URL = 'https://wpcy.com/document';
    public const DEFAULT_SUPPORT_URL = 'https://feimail.com/forums/';

    private const OFFICIAL_DOMAINS = [
        'feimail.com',
        'wpcy.com',
        'wenpai.net',
        'wenpai.org',
        'wenpai.cn',
        'feicode.com',
    ];

    private static bool $initialized = false;

    public static function init(): void
    {
        if (self::$initialized) {
            return;
        }
        self::$initialized = true;

        if (class_exists(__NAMESPACE__ . '\\Telemetry', false)) {
            Telemetry::init();
        }
        add_filter('wenpai_plugin_display', [self::class, 'filter_whitelabel_links'], 99, 2);
        add_filter('wenpai_site_diagnostics', [self::class, 'filter_site_diagnostics'], 20, 1);
        add_filter('wenpai_admin_ui_site_diagnostics', [self::class, 'filter_site_diagnostics'], 20, 1);
        add_filter('wpcy_service_status', [self::class, 'filter_wpcy_service_status'], 20, 2);
        add_action('admin_enqueue_scripts', [self::class, 'enqueue_kit_assets']);
    }

    public static function enqueue_kit_assets(string $hook_suffix = ''): void
    {
        if (!in_array($hook_suffix, ['tools_page_' . self::SLUG, 'settings_page_' . NetworkAdmin::MENU_SLUG], true)) {
            return;
        }
        if (function_exists('wenpai_admin_ui_boot')) {
            wenpai_admin_ui_boot();
        }
        if (class_exists('Wenpai_Admin_Loader', false) && method_exists('Wenpai_Admin_Loader', 'enqueue')) {
            \Wenpai_Admin_Loader::enqueue(['full' => true]);
        }
    }

    public static function is_official_url(string $url): bool
    {
        $url = trim($url);
        if ('' === $url) {
            return false;
        }
        $parts = function_exists('wp_parse_url') ? wp_parse_url($url) : parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $host = rtrim(strtolower((string) $parts['host']), '.');
        foreach (self::OFFICIAL_DOMAINS as $suffix) {
            if ($host === $suffix || substr($host, -strlen('.' . $suffix)) === '.' . $suffix) {
                return true;
            }
        }
        return false;
    }

    /**
     * Strip official URLs when white-label or hide_links is active.
     *
     * @param mixed  $display Display metadata array.
     * @param string $slug    Target plugin slug.
     * @return mixed
     */
    public static function filter_whitelabel_links($display, $slug = '')
    {
        if (self::SLUG !== (string) $slug || !is_array($display)) {
            return $display;
        }
        $hide = !empty($display['hide_links'])
            || !empty($display['whitelabel'])
            || (defined('WPCY_WHITELABEL') && (bool) constant('WPCY_WHITELABEL'))
            || (defined('WPCY_WHITELABEL_HIDE_LINKS') && (bool) constant('WPCY_WHITELABEL_HIDE_LINKS'));
        if (!$hide) {
            return $display;
        }
        foreach (['homepage_url', 'help_url', 'docs_url', 'support_url', 'feedback_url'] as $key) {
            if (isset($display[$key]) && self::is_official_url((string) $display[$key])) {
                $display[$key] = '';
            }
        }
        return $display;
    }

    /**
     * Resolve white-label-aware display metadata via `wenpai_plugin_display`.
     *
     * @return array<string, mixed>
     */
    public static function display_meta(): array
    {
        $defaults = [
            'brand'        => self::DEFAULT_BRAND,
            'plugin_name'  => self::DEFAULT_PLUGIN_NAME,
            'homepage_url' => self::DEFAULT_HOMEPAGE_URL,
            'help_url'     => self::DEFAULT_DOCS_URL,
            'docs_url'     => self::DEFAULT_DOCS_URL,
            'support_url'  => self::DEFAULT_SUPPORT_URL,
            'feedback_url' => self::DEFAULT_SUPPORT_URL,
            'hide_links'   => false,
            'whitelabel'   => false,
        ];

        $filtered = function_exists('apply_filters')
            ? apply_filters('wenpai_plugin_display', $defaults, self::SLUG)
            : $defaults;
        $merged = is_array($filtered) ? array_merge($defaults, $filtered) : $defaults;

        $hide_links = !empty($merged['hide_links'])
            || (defined('WPCY_WHITELABEL_HIDE_LINKS') && (bool) constant('WPCY_WHITELABEL_HIDE_LINKS'));
        $whitelabel = !empty($merged['whitelabel'])
            || $hide_links
            || (defined('WPCY_WHITELABEL') && (bool) constant('WPCY_WHITELABEL'));

        foreach (['homepage_url', 'help_url', 'docs_url', 'support_url', 'feedback_url'] as $key) {
            $raw = isset($merged[$key]) && is_scalar($merged[$key]) ? trim((string) $merged[$key]) : '';
            if ('' !== $raw && 0 !== stripos($raw, 'https://')) {
                $raw = '';
            }
            if (($whitelabel || $hide_links) && self::is_official_url($raw)) {
                $raw = '';
            }
            $merged[$key] = $raw;
        }

        $merged['brand'] = is_scalar($merged['brand']) && '' !== trim((string) $merged['brand'])
            ? trim((string) $merged['brand'])
            : self::DEFAULT_BRAND;
        $merged['plugin_name'] = is_scalar($merged['plugin_name']) && '' !== trim((string) $merged['plugin_name'])
            ? trim((string) $merged['plugin_name'])
            : self::DEFAULT_PLUGIN_NAME;
        $merged['hide_links'] = $hide_links;
        $merged['whitelabel'] = $whitelabel;
        $merged['show_promotions'] = !$whitelabel && !$hide_links;

        return $merged;
    }

    /**
     * Collect zero-secret runtime SMTP summary (never exposes password, username, or raw emails).
     *
     * @return array<string, mixed>
     */
    public static function runtime_snapshot(): array
    {
        $resolved = NetworkConfig::resolve(false);
        $host = trim((string) ($resolved['host'] ?? ''));
        $port = (int) ($resolved['port'] ?? 465);
        $enc = strtolower(trim((string) ($resolved['smtp_secure'] ?? '')));
        if (!in_array($enc, ['ssl', 'tls'], true)) {
            $enc = 'none';
        }
        $mode = (string) ($resolved['mode'] ?? 'site');
        $logs_disabled = 'yes' === (string) ($resolved['disable_logs'] ?? 'no');
        $configured = '' !== $host;

        $stats = function_exists('get_option') ? get_option('feimail_smtp_stats', []) : [];
        $stats = is_array($stats) ? $stats : [];
        $sent = isset($stats['successful_sends']) ? (int) $stats['successful_sends'] : 0;
        $failed = isset($stats['failed_sends']) ? (int) $stats['failed_sends'] : 0;

        return [
            'configured'    => $configured,
            'mode'          => $mode,
            'port'          => $port,
            'encryption'    => $enc,
            'auth_enabled'  => 'yes' === (string) ($resolved['smtp_auth'] ?? 'yes'),
            'logs_enabled'  => !$logs_disabled,
            'sent'          => $sent,
            'failed'        => $failed,
        ];
    }

    /**
     * Register zero-secret FeiMail SMTP diagnostics in `wenpai_site_diagnostics`.
     *
     * @param mixed $diagnostics Diagnostics array.
     * @return array<string, mixed>
     */
    public static function filter_site_diagnostics($diagnostics): array
    {
        $diagnostics = is_array($diagnostics) ? $diagnostics : [];
        $display = self::display_meta();
        $snap = self::runtime_snapshot();
        $version = defined('FEIMAIL_SMTP_VERSION') ? (string) FEIMAIL_SMTP_VERSION : '1.1.1';

        $prev = isset($diagnostics[self::SLUG]) && is_array($diagnostics[self::SLUG]) ? $diagnostics[self::SLUG] : [];
        $diagnostics[self::SLUG] = array_merge($prev, [
            'slug'    => self::SLUG,
            'name'    => $display['brand'],
            'version' => $version,
            'status'  => $snap['configured'] ? 'ok' : 'warn',
            'summary' => $snap['configured']
                ? sprintf('SMTP 已配置（%s / 端口 %d / %s），累计成功 %d 次、失败 %d 次', $snap['mode'], $snap['port'], strtoupper($snap['encryption']), $snap['sent'], $snap['failed'])
                : '尚未配置 SMTP 服务器主机',
            'items'   => [
                'mode'         => $snap['mode'],
                'configured'   => $snap['configured'] ? 'yes' : 'no',
                'port'         => (string) $snap['port'],
                'encryption'   => $snap['encryption'],
                'auth_enabled' => $snap['auth_enabled'] ? 'yes' : 'no',
                'logs_enabled' => $snap['logs_enabled'] ? 'yes' : 'no',
                'sent'         => (string) $snap['sent'],
                'failed'       => (string) $snap['failed'],
            ],
        ]);

        return $diagnostics;
    }

    /**
     * Report live FeiMail SMTP status for WP-China-Yes `wpcy_service_status`.
     *
     * @param mixed $reports  Status reports keyed by slug.
     * @param mixed $settings Optional WPCY settings snapshot.
     * @return array<string, mixed>
     */
    public static function filter_wpcy_service_status($reports, $settings = []): array
    {
        unset($settings);
        $reports = is_array($reports) ? $reports : [];
        $snap = self::runtime_snapshot();
        $action_url = function_exists('admin_url') ? admin_url('tools.php?page=' . self::SLUG) : 'tools.php?page=' . self::SLUG;

        $reports[self::SLUG] = [
            'summary'      => $snap['configured']
                ? sprintf('SMTP 已启用（%s / 端口 %d / %s），成功 %d 次', $snap['mode'], $snap['port'], strtoupper($snap['encryption']), $snap['sent'])
                : '尚未配置 SMTP 服务器，站点仍使用主机默认发信通道',
            'pill'         => $snap['configured'] ? '已配置' : '待配置',
            'state'        => $snap['configured'] ? 'ok' : 'warn',
            'action_label' => '发信设置',
            'action_url'   => $action_url,
        ];

        return $reports;
    }

    /**
     * Build Wenpai_Admin_Shell configuration for FeiMail SMTP settings page.
     *
     * @param string $current_tab Active tab slug.
     * @return array<string, mixed>
     */
    public static function build_shell_config(string $current_tab): array
    {
        $display = self::display_meta();
        $version = defined('FEIMAIL_SMTP_VERSION') ? (string) FEIMAIL_SMTP_VERSION : '1.1.1';
        $svg = static function (string $name): string {
            return class_exists('Wenpai_Admin_Icons', false) ? \Wenpai_Admin_Icons::svg($name) : '';
        };
        $tab_url = static function (string $tab): string {
            return function_exists('admin_url')
                ? admin_url('tools.php?page=' . self::SLUG . '&tab=' . $tab)
                : 'tools.php?page=' . self::SLUG . '&tab=' . $tab;
        };

        $tabs = [
            ['id' => 'config', 'label' => esc_html__('Config', 'feimail-smtp'), 'url' => $tab_url('config'), 'icon_html' => $svg('settings')],
            ['id' => 'testing', 'label' => esc_html__('Testing', 'feimail-smtp'), 'url' => $tab_url('testing'), 'icon_html' => $svg('flash')],
            ['id' => 'logs', 'label' => esc_html__('Logs', 'feimail-smtp'), 'url' => $tab_url('logs'), 'icon_html' => $svg('overview')],
            ['id' => 'help', 'label' => esc_html__('帮助', 'feimail-smtp'), 'url' => $tab_url('help'), 'icon_html' => $svg('help')],
        ];
        $links = [];
        if ('' !== $display['docs_url']) {
            $links[] = ['url' => $display['docs_url'], 'label' => esc_html__('使用文档', 'feimail-smtp')];
        }

        return [
            'slug'           => self::SLUG,
            'name'           => $display['brand'],
            'mark_html'      => self::brand_mark_svg(),
            'home_url'       => $tab_url('config'),
            'current'        => $current_tab,
            'tabs'           => $tabs,
            'row_icon_style' => 'bare',
            'version'        => $display['plugin_name'] . ' ' . $version,
            'doc_url'        => $display['docs_url'],
            'doc_label'      => esc_html__('使用文档', 'feimail-smtp'),
            'links'          => $links,
            'whitelabel'     => (bool) ($display['whitelabel'] || $display['hide_links']),
        ];
    }

    /**
     * Render D-54 help_page() + affiliated_plugins() (auto-hides external links under white-label).
     *
     * @param bool $wrap_app Whether to wrap in div.wenpai-app when rendered outside Wenpai_Admin_Shell.
     * @return void
     */
    public static function render_help_tab(bool $wrap_app = true): void
    {
        $display = self::display_meta();
        $snap = self::runtime_snapshot();
        $whitelabel = (bool) ($display['whitelabel'] || $display['hide_links']);
        $version = defined('FEIMAIL_SMTP_VERSION') ? (string) FEIMAIL_SMTP_VERSION : '1.1.1';

        if (function_exists('wenpai_admin_ui_boot')) {
            wenpai_admin_ui_boot();
        }

        if (!class_exists('Wenpai_Admin_UI', false) || !method_exists('Wenpai_Admin_UI', 'help_page')) {
            echo '<div class="notice notice-info"><p>' . esc_html($display['brand'] . ' v' . $version) . '</p></div>';
            return;
        }

        $quick_links = [];
        if ('' !== $display['docs_url']) {
            $quick_links[] = [
                'icon'     => 'help',
                'title'    => '配置文档',
                'desc'     => '查看常见邮箱 SMTP 参数与授权码获取方式',
                'href'     => $display['docs_url'],
                'target'   => '_blank',
                'official' => true,
            ];
        }
        if ('' !== $display['support_url']) {
            $quick_links[] = [
                'icon'     => 'feedback',
                'title'    => '社区支持',
                'desc'     => '提交发信排障问题或功能建议',
                'href'     => $display['support_url'],
                'target'   => '_blank',
                'official' => true,
            ];
        }

        $diag_items = [
            ['label' => '插件版本', 'value' => $version],
            ['label' => '配置模式', 'value' => $snap['mode']],
            ['label' => 'SMTP 主机状态', 'value' => $snap['configured'] ? '已配置' : '未配置'],
            ['label' => '端口与加密', 'value' => $snap['port'] . ' / ' . strtoupper($snap['encryption'])],
            ['label' => '认证与日志', 'value' => ($snap['auth_enabled'] ? '认证已开启' : '未开启认证') . ' · ' . ($snap['logs_enabled'] ? '日志开启' : '日志关闭')],
            ['label' => '发送统计', 'value' => sprintf('成功 %d / 失败 %d', $snap['sent'], $snap['failed'])],
        ];
        $copy_lines = [
            'Plugin: ' . $display['plugin_name'] . ' ' . $version,
            'Mode: ' . $snap['mode'],
            'Configured: ' . ($snap['configured'] ? 'yes' : 'no'),
            'Port/Encryption: ' . $snap['port'] . '/' . $snap['encryption'],
            'Stats: sent=' . $snap['sent'] . ', failed=' . $snap['failed'],
            'PHP: ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        ];

        if ($wrap_app) {
            echo '<div class="wenpai-app">';
        }
        \Wenpai_Admin_UI::help_page([
            'slug'             => self::SLUG,
            'whitelabel'       => $whitelabel,
            'quick_links'      => $quick_links,
            'telemetry_opt_in' => class_exists(__NAMESPACE__ . '\\Telemetry', false)
                ? Telemetry::help_page_config($display)
                : [],
            'faq_title'   => '常见问题与排障指南',
            'groups'      => [
                [
                    'title' => '发信配置与连接排障',
                    'items' => [
                        [
                            'q' => '测试邮件提示认证失败怎么办？',
                            'a' => '国内主流邮箱（QQ、163、阿里云企业邮等）通常要求在邮箱网页端开启 SMTP 服务并填写独立的授权码，而非网页登录密码。',
                        ],
                        [
                            'q' => '应该选择 465（SSL）还是 587（TLS）端口？',
                            'a' => '多数云服务器默认放行 465（SSL）与 587（STARTTLS），25 端口常被机房封禁。优先使用 465 + SSL。',
                        ],
                        [
                            'q' => '如何在多站点或无库明文环境下安全保存密码？',
                            'a' => '可在 wp-config.php 中定义 FEIMAIL_SMTP_HOST、FEIMAIL_SMTP_PORT、FEIMAIL_SMTP_USERNAME 与 FEIMAIL_SMTP_PASSWORD 常量，或在多站点网络后台统一托管。',
                        ],
                    ],
                ],
            ],
            'diagnostics' => [
                'title'      => 'SMTP 环境诊断摘要（零凭据）',
                'desc'       => '仅包含脱敏后的运行参数，不包含 SMTP 密码、账号或收件人地址。',
                'items'      => $diag_items,
                'copy_text'  => implode("\n", $copy_lines),
                'copy_label' => '复制诊断信息',
            ],
        ]);

        \Wenpai_Admin_UI::affiliated_plugins([
            'current_slug'    => self::SLUG,
            'only'            => ['wp-china-yes', 'wpmind', 'wpcaptcha'],
            'show_learn_more' => true,
            'whitelabel'      => $whitelabel,
            'synergies'       => [
                'wp-china-yes' => '在文派叶子统一查看全站邮件通道健康状态与国内更新镜像。',
                'wpmind'       => '结合站内 AI 能力自动润色通知邮件模板与回复草稿。',
                'wpcaptcha'    => '为注册、登录与联系表单增加人机验证，防止恶意表单刷爆邮件额度。',
            ],
        ]);
        if ($wrap_app) {
            echo '</div>';
        }
    }

    /**
     * Brand mark SVG for the Wenpai_Admin_Shell top-left badge (envelope / mail icon).
     */
    public static function brand_mark_svg(): string
    {
        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2.2"/><path d="M3.5 7l8.5 6 8.5-6"/></svg>';
    }

    /**
     * Whether WP-China-Yes is active for native S2 unlock gates.
     */
    public static function is_wpcy_active(): bool
    {
        if (class_exists('Wenpai_Admin_UI', false) && method_exists('Wenpai_Admin_UI', 'is_required_plugin_active')) {
            return (bool) \Wenpai_Admin_UI::is_required_plugin_active('wp-china-yes');
        }
        return false;
    }

    /**
     * Server-side S2 unlock gate guard for wpcy_health_sync option.
     * Preserves the stored value whenever WP-China-Yes is inactive.
     *
     * @param array<string, mixed> $posted   Raw posted payload.
     * @param array<string, mixed> $existing Stored options array.
     */
    public static function sanitize_gated_wpcy_option(array $posted, array $existing): string
    {
        $prev = (isset($existing['wpcy_health_sync']) && 'yes' === (string) $existing['wpcy_health_sync']) ? 'yes' : '';
        if (!self::is_wpcy_active()) {
            return $prev;
        }
        return (!empty($posted['wpcy_health_sync']) && 'no' !== (string) $posted['wpcy_health_sync'] && '0' !== (string) $posted['wpcy_health_sync']) ? 'yes' : '';
    }
}
