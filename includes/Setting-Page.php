<?php
if (!defined('ABSPATH')) exit;

function feimail_smtp_setting_page() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('权限不足。', 'feimail-smtp'));
    }
    $rawOptions = get_option('feimail_smtp_options', []);
    $smtpOptions = array_merge(\FeiMailSmtp\NetworkConfig::default_site_options(), is_array($rawOptions) ? $rawOptions : []);
    if (function_exists('wenpai_admin_ui_boot')) {
        wenpai_admin_ui_boot();
    }
    $currentTab = feimail_smtp_get_current_tab();
    $displayMeta = \FeiMailSmtp\Ecosystem::display_meta();
    $shellCfg = \FeiMailSmtp\Ecosystem::build_shell_config($currentTab);
    $hasShell = class_exists('Wenpai_Admin_Shell', false);
    $isWhitelabel = (bool) ($displayMeta['whitelabel'] || $displayMeta['hide_links']);

    if ($hasShell) {
        \Wenpai_Admin_Shell::open($shellCfg);
    } else {
        echo '<div class="wrap wenpai-app">';
    }

    echo '<div id="feimail-smtp-notices"></div>';

    if ('testing' === $currentTab) {
        feimail_smtp_render_testing_tab();
    } elseif ('logs' === $currentTab) {
        feimail_smtp_render_logs_tab();
    } elseif ('help' === $currentTab) {
        if ($hasShell) {
            \Wenpai_Admin_Shell::page_head('帮助与支持', '查阅常见邮箱参数、排障指南与环境诊断。');
        }
        \FeiMailSmtp\Ecosystem::render_help_tab(false);
    } else {
        feimail_smtp_render_config_tab($smtpOptions, $displayMeta, $isWhitelabel);
    }

    if ($hasShell) {
        \Wenpai_Admin_Shell::close($shellCfg);
    } else {
        echo '</div>';
    }

}

function feimail_smtp_is_subsite_locked(string $key): bool {
    if (!(function_exists('is_multisite') && is_multisite())) {
        return false;
    }
    if (function_exists('is_network_admin') && is_network_admin()) {
        return false;
    }
    if (\FeiMailSmtp\NetworkConfig::is_network_sharing_enabled()) {
        $policy = \FeiMailSmtp\NetworkConfig::get_network_options()['allow_subsite_override'] ?? 'full';
        if ('none' === $policy) {
            return true;
        }
        if ('from_name' === $policy && !in_array($key, ['from_name', 'disable_logs'], true)) {
            return true;
        }
    }
    return \FeiMailSmtp\MultisiteStore::is_key_locked($key);
}

function feimail_smtp_render_config_tab(array $smtpOptions, array $displayMeta, bool $isWhitelabel): void {
    if (class_exists('Wenpai_Admin_Shell', false)) {
        \Wenpai_Admin_Shell::page_head('发信配置');
    }
    echo '<div class="wenpai-stack">';
    \FeiMailSmtp\NetworkAdmin::render_subsite_banner();
    $demoNotice = class_exists('\FeiMailSmtp\Demo\DemoFixtures', false) ? \FeiMailSmtp\Demo\DemoFixtures::active_notice() : null;
    if (is_array($demoNotice) && class_exists('Wenpai_Admin_UI', false)) {
        \Wenpai_Admin_UI::notice($demoNotice);
    }

    $stats = get_option('feimail_smtp_stats', []);
    $stats = is_array($stats) ? $stats : [];
    \Wenpai_Admin_UI::card_open(['title' => '发信统计', 'icon' => 'overview', 'tile' => false]);
    \Wenpai_Admin_UI::statbar([
        'items' => [
            ['label' => '累计尝试', 'value' => (string) (int) ($stats['total_emails'] ?? 0), 'unit' => '封'],
            ['label' => '发送成功', 'value' => (string) (int) ($stats['successful_sends'] ?? 0), 'unit' => '封'],
            ['label' => '发送失败', 'value' => (string) (int) ($stats['failed_sends'] ?? 0), 'unit' => '封'],
            ['label' => '最近发信', 'value' => !empty($stats['last_send_time']) ? (string) $stats['last_send_time'] : '未发信'],
        ],
    ]);
    \Wenpai_Admin_UI::card_close();

    $lockAttr = static function (string $key): string {
        return feimail_smtp_is_subsite_locked($key) ? ' disabled="disabled"' : '';
    };
    $provArg = static function (string $key) {
        if (!(function_exists('is_multisite') && is_multisite()) || (function_exists('is_network_admin') && is_network_admin())) {
            return '';
        }
        $src = \FeiMailSmtp\MultisiteUI::field_provenance($key);
        $labels = ['constant' => '由 wp-config.php 锁定', 'network_locked' => '全网锁定', 'network_default' => '继承全网', 'site_override' => '子站自定义'];
        return ['source' => $src, 'label' => $labels[$src] ?? '', 'field_key' => $key];
    };

    echo '<form id="feimail-smtp-config-form" method="post" class="wenpai-stack">';
    echo '<input type="hidden" name="action" value="feimail_smtp_save_config" />';
    wp_nonce_field('feimail_smtp_config', 'feimail_smtp_config-nonce');

    \Wenpai_Admin_UI::card_open(['title' => 'SMTP 服务器设置', 'icon' => 'settings']);
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('发件邮箱', 'feimail-smtp'),
        'for'          => 'feimail-smtp-from',
        'tip'          => esc_html__('收件人看到的发件人邮箱地址。', 'feimail-smtp'),
        'provenance'   => $provArg('from'),
        'locked'       => feimail_smtp_is_subsite_locked('from'),
        'control_html' => '<input type="email" id="feimail-smtp-from" name="from" value="' . esc_attr((string) $smtpOptions['from']) . '" placeholder="noreply@yourdomain.cn" required' . $lockAttr('from') . ' />',
    ]);
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('发件人名称', 'feimail-smtp'),
        'for'          => 'feimail-smtp-from-name',
        'tip'          => esc_html__('收件箱中显示的发件人昵称或站点名称。', 'feimail-smtp'),
        'provenance'   => $provArg('from_name'),
        'locked'       => feimail_smtp_is_subsite_locked('from_name'),
        'control_html' => '<input type="text" id="feimail-smtp-from-name" name="from_name" value="' . esc_attr((string) $smtpOptions['from_name']) . '" placeholder="站点通知" required' . $lockAttr('from_name') . ' />',
    ]);

    ob_start();
    feimail_smtp_init_host_select();
    $providerHtml = (string) ob_get_clean();
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('常见邮箱预设', 'feimail-smtp'),
        'for'          => 'configSelect',
        'tip'          => esc_html__('选择常用邮箱服务商以自动填充主机、端口与加密方式。', 'feimail-smtp'),
        'control_html' => $providerHtml,
    ]);
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('SMTP 主机', 'feimail-smtp'),
        'for'          => 'host',
        'tip'          => esc_html__('邮件服务商提供的 SMTP 服务器域名。', 'feimail-smtp'),
        'provenance'   => $provArg('host'),
        'locked'       => feimail_smtp_is_subsite_locked('host'),
        'control_html' => '<input type="text" name="host" id="host" value="' . esc_attr((string) $smtpOptions['host']) . '" placeholder="smtp.qq.com" required' . $lockAttr('host') . ' />',
    ]);
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('SMTP 端口', 'feimail-smtp'),
        'for'          => 'feimail-smtp-port',
        'tip'          => esc_html__('SSL 常用 465，TLS 常用 587。', 'feimail-smtp'),
        'provenance'   => $provArg('port'),
        'locked'       => feimail_smtp_is_subsite_locked('port'),
        'control_html' => '<input type="text" name="port" id="feimail-smtp-port" value="' . esc_attr((string) $smtpOptions['port']) . '" placeholder="465" required' . $lockAttr('port') . ' />',
    ]);
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('加密方式', 'feimail-smtp'),
        'tip'          => esc_html__('建议开启 SSL 或 TLS 保障发信传输安全。', 'feimail-smtp'),
        'provenance'   => $provArg('smtp_secure'),
        'locked'       => feimail_smtp_is_subsite_locked('smtp_secure'),
        'control_html' => \Wenpai_Admin_UI::seg_radio_html([
            'name'     => 'smtp_secure',
            'value'    => (string) $smtpOptions['smtp_secure'],
            'label'    => '加密方式',
            'disabled' => feimail_smtp_is_subsite_locked('smtp_secure'),
            'items'    => ['' => '无', 'ssl' => 'SSL', 'tls' => 'TLS'],
        ]),
    ]);
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('SMTP 身份认证', 'feimail-smtp'),
        'tip'          => esc_html__('绝大多数公网 SMTP 服务均要求开启身份认证。', 'feimail-smtp'),
        'provenance'   => $provArg('smtp_auth'),
        'locked'       => feimail_smtp_is_subsite_locked('smtp_auth'),
        'control_html' => \Wenpai_Admin_UI::seg_radio_html([
            'name'     => 'smtp_auth',
            'value'    => (string) $smtpOptions['smtp_auth'],
            'label'    => 'SMTP 身份认证',
            'disabled' => feimail_smtp_is_subsite_locked('smtp_auth'),
            'items'    => ['yes' => '开启', 'no' => '关闭'],
        ]),
    ]);

    $authDep = ['data-wenpai-depends-on' => 'smtp_auth', 'data-wenpai-depends-value' => 'yes'];
    $decodedUser = '' !== (string) $smtpOptions['username'] ? (string) base64_decode((string) $smtpOptions['username']) : '';
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('登录账号', 'feimail-smtp'),
        'for'          => 'feimail-smtp-username',
        'tip'          => esc_html__('通常为完整的发件邮箱地址。', 'feimail-smtp'),
        'attrs'        => $authDep,
        'control_html' => '<input type="text" id="feimail-smtp-username" name="username" value="' . esc_attr($decodedUser) . '" placeholder="noreply@yourdomain.cn" autocomplete="off"' . $lockAttr('username') . ' />',
    ]);

    $hasSavedPwd = '' !== trim((string) $smtpOptions['password']);
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('授权码 / 密码', 'feimail-smtp'),
        'for'          => 'feimail-smtp-password',
        'desc'         => $hasSavedPwd ? esc_html__('已保存凭据，留空提交将保持现有密码不变。', 'feimail-smtp') : '',
        'tip'          => esc_html__('国内邮箱请填写独立 SMTP 授权码，后台永不回显明文。', 'feimail-smtp'),
        'attrs'        => $authDep,
        'control_html' => \Wenpai_Admin_UI::secret_input_html([
            'id'          => 'feimail-smtp-password',
            'name'        => 'password',
            'saved'       => $hasSavedPwd,
            'placeholder' => $hasSavedPwd ? '留空保持不变' : '请输入授权码或密码',
            'disabled'    => feimail_smtp_is_subsite_locked('password'),
        ]),
    ]);

    $disableLogsCtl = class_exists('Wenpai_Admin_Settings', false)
        ? \Wenpai_Admin_Settings::switch_html([
            'id'       => 'feimail-smtp-disable-logs',
            'name'     => 'disable_logs',
            'checked'  => 'yes' === (string) $smtpOptions['disable_logs'],
            'disabled' => feimail_smtp_is_subsite_locked('disable_logs'),
            'on'       => '已关闭日志',
            'off'      => '记录日志',
        ])
        : '<input type="checkbox" id="feimail-smtp-disable-logs" name="disable_logs" value="yes"' . checked($smtpOptions['disable_logs'], 'yes', false) . $lockAttr('disable_logs') . ' />';
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('关闭发信日志', 'feimail-smtp'),
        'for'          => 'feimail-smtp-disable-logs',
        'tip'          => esc_html__('开启后不再将已发送邮件写入本地数据库日志表。', 'feimail-smtp'),
        'provenance'   => $provArg('disable_logs'),
        'locked'       => feimail_smtp_is_subsite_locked('disable_logs'),
        'control_html' => $disableLogsCtl,
    ]);

    $wpcyActive = \FeiMailSmtp\Ecosystem::is_wpcy_active();
    $wpcyLabel = $isWhitelabel ? esc_html__('全站健康汇总', 'feimail-smtp') : esc_html__('文派叶子健康汇总', 'feimail-smtp');
    $wpcyTip = $isWhitelabel
        ? esc_html__('将发信成功率汇总至站点总览并继承品牌白标。', 'feimail-smtp')
        : esc_html__('将发信成功率汇总至文派叶子服务总览并继承全套白标。', 'feimail-smtp');
    $wpcySwitch = class_exists('Wenpai_Admin_Settings', false)
        ? \Wenpai_Admin_Settings::switch_html([
            'id'       => 'feimail-smtp-wpcy-sync',
            'name'     => 'wpcy_health_sync',
            'checked'  => 'yes' === (string) ($smtpOptions['wpcy_health_sync'] ?? ''),
            'disabled' => !$wpcyActive,
            'on'       => '已开启',
            'off'      => '已关闭',
        ])
        : '<input type="checkbox" id="feimail-smtp-wpcy-sync" name="wpcy_health_sync" value="yes"' . checked($smtpOptions['wpcy_health_sync'] ?? '', 'yes', false) . ($wpcyActive ? '' : ' disabled="disabled"') . ' />';
    $wpcyGateHtml = \Wenpai_Admin_UI::unlock_gate_html([
        'requires_plugin' => 'wp-china-yes',
        'feature_title'   => $isWhitelabel ? '站点健康汇总与品牌白标' : '全站发信健康汇总与全套白标',
        'feature_desc'    => $isWhitelabel ? '启用配套中枢后自动汇总发信健康状态与白标设置。' : '启用文派叶子后自动汇总发信健康状态并继承全套白标。',
        'active_desc'     => $isWhitelabel ? '已启用站点健康汇总与品牌白标。' : '已联动文派叶子，健康汇总与白标已就绪。',
        'whitelabel'      => $isWhitelabel,
        'inline'          => true,
    ]);
    \Wenpai_Admin_UI::field_row([
        'label'        => $wpcyLabel,
        'for'          => 'feimail-smtp-wpcy-sync',
        'tip'          => $wpcyTip,
        'class'        => $wpcyActive ? '' : 'is-disabled',
        'attrs'        => [
            'data-wenpai-requires-plugin' => 'wp-china-yes',
            'data-wenpai-plugin-locked'   => $wpcyActive ? '0' : '1',
        ],
        'control_html' => $wpcySwitch . $wpcyGateHtml,
    ]);

    \Wenpai_Admin_UI::card_foot([
        'start'   => true,
        'meta'    => '保存时自动测试 SMTP 凭据连通性。',
        'actions' => [['id' => 'feimail-smtp-save-btn', 'label' => '保存设置', 'type' => 'submit', 'variant' => 'primary']],
    ]);
    \Wenpai_Admin_UI::card_close();
    echo '</form>';

    if (method_exists('Wenpai_Admin_UI', 'ecosystem_card')) {
        \Wenpai_Admin_UI::ecosystem_card(
            [
                [
                    'requires_plugin' => 'wp-china-yes',
                    'feature_title'   => $isWhitelabel ? '站点健康汇总与品牌白标' : '发信健康汇总与全套白标',
                    'feature_desc'    => $isWhitelabel ? '启用配套中枢后解锁健康汇总与白标继承。' : '启用文派叶子后解锁健康汇总与全套白标。',
                    'active_desc'     => $isWhitelabel ? '已启用站点健康汇总与品牌白标。' : '已联动文派叶子，健康汇总与白标已就绪。',
                    'whitelabel'      => $isWhitelabel,
                ],
            ],
            [
                'title'      => $isWhitelabel ? '运行联动' : '生态联动',
                'whitelabel' => $isWhitelabel,
                'slug'       => \FeiMailSmtp\Ecosystem::SLUG,
            ]
        );
    }

    echo '</div>';
}

function feimail_smtp_render_testing_tab(): void {
    if (class_exists('Wenpai_Admin_Shell', false)) {
        \Wenpai_Admin_Shell::page_head('发信测试', '发送测试邮件以验证当前 SMTP 配置。');
    }
    echo '<form id="feimail-smtp-test-form" method="post" class="wenpai-stack">';
    echo '<input type="hidden" name="action" value="feimail_smtp_test_email" />';
    wp_nonce_field('feimail_smtp_testing', 'feimail_smtp_testing-nonce');
    \Wenpai_Admin_UI::card_open(['title' => '发送测试邮件', 'icon' => 'flash']);
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('收件人', 'feimail-smtp'),
        'for'          => 'feimail-smtp-test-to',
        'control_html' => '<input type="email" id="feimail-smtp-test-to" name="to" value="' . esc_attr((string) get_option('admin_email')) . '" required />',
    ]);
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('邮件主题', 'feimail-smtp'),
        'for'          => 'feimail-smtp-test-subject',
        'control_html' => '<input type="text" id="feimail-smtp-test-subject" name="subject" value="' . esc_attr__('菲邮 SMTP 发信测试', 'feimail-smtp') . '" required />',
    ]);
    \Wenpai_Admin_UI::field_row([
        'label'        => esc_html__('邮件正文', 'feimail-smtp'),
        'for'          => 'feimail-smtp-test-message',
        'control_html' => '<textarea id="feimail-smtp-test-message" name="message" rows="5" required>' . esc_textarea(__('您的 WordPress 站点 SMTP 邮件发送功能已正常运行。', 'feimail-smtp')) . '</textarea>',
    ]);
    \Wenpai_Admin_UI::card_foot([
        'start'   => true,
        'actions' => [['id' => 'feimail-smtp-send-test-btn', 'label' => '发送测试', 'type' => 'submit', 'variant' => 'primary']],
    ]);
    \Wenpai_Admin_UI::card_close();
    echo '</form>';
}

function feimail_smtp_render_logs_tab(): void {
    if (class_exists('Wenpai_Admin_Shell', false)) {
        \Wenpai_Admin_Shell::page_head('发信日志', '查看邮件发送记录并管理自动清理周期。');
    }
    $days = (int) get_option('feimail_smtp_auto_clear_days', 30);
    echo '<div class="wenpai-stack">';
    echo '<div id="md-security" data-security="' . esc_attr(wp_create_nonce('feimail_smtp_logs')) . '"></div>';

    \Wenpai_Admin_UI::card_open(['title' => '发信记录', 'icon' => 'overview']);
    echo '<div class="feimail-table-wrap"><table id="feimail-smtp-log" class="wenpai-table">';
    echo '<thead><tr><th>ID</th><th>收件人</th><th>时间</th><th>主题</th><th>状态</th></tr></thead><tbody></tbody>';
    echo '</table></div>';
    \Wenpai_Admin_UI::card_foot([
        'start'   => true,
        'actions' => [['id' => 'refresh-logs', 'label' => '刷新日志', 'type' => 'button', 'variant' => 'secondary']],
    ]);
    \Wenpai_Admin_UI::card_close();

    \Wenpai_Admin_UI::card_open(['title' => '日志保留与清理', 'icon' => 'tools', 'class' => 'wenpai-tool-card']);
    \Wenpai_Admin_UI::field_row([
        'label'        => '自动清理周期',
        'for'          => 'auto-clear-days',
        'desc'         => '超过指定天数的历史发信日志将每日自动清理（默认 30 天）。',
        'control_html' => '<span class="feimail-inline-control"><input type="number" id="auto-clear-days" name="auto_clear_days" min="1" max="3650" value="' . esc_attr((string) $days) . '" /><span>天</span>'
            . \Wenpai_Admin_UI::button_html(['id' => 'save-auto-clear', 'label' => '保存周期', 'type' => 'button', 'variant' => 'secondary']) . '</span>',
    ]);
    echo '<div id="feimail-clear-logs-wrap">';
    \Wenpai_Admin_UI::gate([
        'name'    => 'feimail_clear_logs_gate',
        'label'   => '确认清空全部本地发信日志记录（不可恢复）',
        'text_id' => 'feimail-clear-logs-gate-text',
    ]);
    \Wenpai_Admin_UI::card_foot([
        'actions' => [
            [
                'id'         => 'clear-logs',
                'label'      => '清空日志',
                'type'       => 'button',
                'variant'    => 'danger',
                'need_apply' => true,
                'attrs'      => ['aria-describedby' => 'feimail-clear-logs-gate-text'],
            ],
        ],
    ]);
    echo '</div>';
    \Wenpai_Admin_UI::card_close();
    echo '</div>';
}

if (!function_exists('feimail_smtp_init_host_select')) {
function feimail_smtp_init_host_select() {
    $lists = \FeiMailSmtp\Config::lists();
    $html = '<select id="configSelect" class="regular-text">';
    $html .= "<option value='' data-host='' data-port='' data-secure=''>" . esc_html__('Select a provider', 'feimail-smtp') . "</option>";

    foreach ($lists as $group_key => $group) {
        $html .= "<optgroup label='" . esc_attr($group['label']) . "'>";
        foreach ($group['services'] as $key => $value) {
            $secure = isset($value['secure']) && $value['secure'] ? 'ssl' : '';
            $provider_key = sanitize_title($key);
            $html .= "<option value='{$provider_key}' data-host='{$value['host']}' data-port='{$value['port']}' data-secure='{$secure}' data-provider-name='" . esc_attr($key) . "'>{$key}</option>";
        }
        $html .= "</optgroup>";
    }
    $html .= '</select>';
    $html .= '<div id="provider-info" class="wenpai-stack wenpai-stack--xs">';
    $html .= '<span id="provider-link"></span>';
    $html .= '<p id="provider-tip" class="d"></p>';
    $html .= '</div>';

    echo wp_kses($html, [
        'select' => ['id' => [], 'class' => []],
        'optgroup' => ['label' => []],
        'option' => ['value' => [], 'data-host' => [], 'data-port' => [], 'data-secure' => [], 'data-provider-name' => []],
        'div' => ['id' => [], 'class' => []],
        'span' => ['id' => []],
        'p' => ['id' => [], 'class' => []],
    ]);
}
}
