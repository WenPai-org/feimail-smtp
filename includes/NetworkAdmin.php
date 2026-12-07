<?php

namespace FeiMailSmtp;

if (!defined('ABSPATH')) {
    exit;
}

class NetworkAdmin
{
    const MENU_SLUG = 'feimail-smtp-network';
    const SAVE_ACTION = 'feimail_smtp_save_network_options';
    const NONCE_ACTION = 'feimail_smtp_network_config';
    const NONCE_FIELD = 'feimail_smtp_network_nonce';

    public static function init(): void
    {
        add_action('network_admin_menu', [self::class, 'register_menu']);
        add_action('network_admin_edit_' . self::SAVE_ACTION, [self::class, 'handle_save']);
        add_filter('network_admin_plugin_action_links', [self::class, 'plugin_action_links'], 10, 2);
        add_action('wp_initialize_site', [self::class, 'on_initialize_site'], 20, 1);
    }

    public static function activate(bool $network_wide, callable $per_site_callback): void
    {
        if (function_exists('is_multisite') && is_multisite() && $network_wide) {
            NetworkConfig::ensure_defaults();
            $site_ids = function_exists('get_sites') ? get_sites(['fields' => 'ids', 'number' => 0]) : [];
            foreach ((array) $site_ids as $blog_id) {
                switch_to_blog((int) $blog_id);
                try {
                    call_user_func($per_site_callback);
                } finally {
                    restore_current_blog();
                }
            }
            return;
        }
        call_user_func($per_site_callback);
    }

    public static function on_initialize_site($new_site): void
    {
        $blog_id = is_object($new_site) && isset($new_site->blog_id) ? (int) $new_site->blog_id : (int) $new_site;
        if ($blog_id > 0 && function_exists('switch_to_blog') && function_exists('feimail_smtp_set_options')) {
            switch_to_blog($blog_id);
            try {
                feimail_smtp_set_options();
                if (function_exists('feimail_smtp_set_stats')) {
                    feimail_smtp_set_stats();
                }
            } finally {
                restore_current_blog();
            }
        }
    }

    public static function maybe_handle_subsite_ajax_save(array $post): bool
    {
        if (!NetworkConfig::is_network_sharing_enabled()) {
            return false;
        }
        $policy = NetworkConfig::get_network_options()['allow_subsite_override'];
        if ('none' === $policy) {
            wp_send_json_error(['message' => esc_html__('SMTP settings are enforced by Network Admin.', 'feimail-smtp')]);
            return true;
        }
        if ('from_name' === $policy) {
            $existing = get_option('feimail_smtp_options', []);
            $options = array_merge(NetworkConfig::default_site_options(), is_array($existing) ? $existing : []);
            $from_name = isset($post['from_name']) ? wp_unslash((string) $post['from_name']) : '';
            $options['from_name'] = sanitize_text_field(trim($from_name));
            $options['disable_logs'] = isset($post['disable_logs']) ? 'yes' : '';
            update_option('feimail_smtp_options', $options);
            wp_send_json_success([
                'message'      => esc_html__('From Name override saved!', 'feimail-smtp'),
                'disable_logs' => $options['disable_logs'],
            ]);
            return true;
        }
        return false;
    }

    public static function plugin_action_links($links, $file)
    {
        if (defined('FEIMAIL_SMTP_PLUGIN_PAGE') && $file === urldecode(FEIMAIL_SMTP_PLUGIN_PAGE)) {
            $url = network_admin_url('settings.php?page=' . self::MENU_SLUG);
            $links[] = '<a href="' . esc_url($url) . '">' . esc_html__('Network Settings', 'feimail-smtp') . '</a>';
        }
        return $links;
    }

    public static function register_menu(): void
    {
        add_submenu_page(
            'settings.php',
            esc_html__('FeiMail SMTP Network Settings', 'feimail-smtp'),
            esc_html__('FeiMail SMTP', 'feimail-smtp'),
            'manage_network_options',
            self::MENU_SLUG,
            [self::class, 'render_page']
        );
    }

    /**
     * Validate privileges & nonce and persist network shared SMTP options.
     *
     * @param array<string, mixed> $post Raw POST payload.
     * @return array<string, mixed>|\WP_Error
     */
    public static function process_save(array $post)
    {
        if (!current_user_can('manage_network_options')) {
            return new \WP_Error(
                'feimail_network_forbidden',
                __('Insufficient privileges!', 'feimail-smtp'),
                ['status' => 403]
            );
        }

        $nonce = isset($post[self::NONCE_FIELD]) ? sanitize_text_field(wp_unslash((string) $post[self::NONCE_FIELD])) : '';
        if ('' === $nonce || !wp_verify_nonce($nonce, self::NONCE_ACTION)) {
            return new \WP_Error(
                'feimail_network_bad_nonce',
                __('Security check failed.', 'feimail-smtp'),
                ['status' => 403]
            );
        }

        $unslashed = [];
        foreach ($post as $key => $val) {
            $unslashed[$key] = is_string($val) ? wp_unslash($val) : $val;
        }

        return NetworkConfig::save_network_options($unslashed);
    }

    public static function handle_save(): void
    {
        $result = self::process_save($_POST);
        if (is_wp_error($result)) {
            wp_die(esc_html($result->get_error_message()), '', ['response' => 403]);
        }

        $redirect = add_query_arg(
            [
                'page'    => self::MENU_SLUG,
                'updated' => 'true',
            ],
            network_admin_url('settings.php')
        );
        wp_safe_redirect($redirect);
        exit;
    }

    public static function render_subsite_banner(): void
    {
        if (!NetworkConfig::is_network_sharing_enabled()) {
            return;
        }
        $net = NetworkConfig::get_network_options();
        $mode = $net['allow_subsite_override'];
        if ('none' === $mode) {
            $msg = __('Network Shared SMTP is enforced by the Network Administrator. Subsite SMTP overrides are locked.', 'feimail-smtp');
        } elseif ('from_name' === $mode) {
            $msg = __('Network Shared SMTP is active. You may customize the "From Name" for this site; SMTP server and credentials remain managed at the network level.', 'feimail-smtp');
        } else {
            $msg = __('Network Shared SMTP is active as the default fallback. Leave SMTP Host/From empty to inherit network delivery, or save valid site settings below to override.', 'feimail-smtp');
        }
        echo '<div class="notice notice-info inline" style="margin:12px 0;"><p>' . esc_html($msg) . '</p></div>';
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_network_options')) {
            wp_die(esc_html__('Insufficient privileges!', 'feimail-smtp'), '', ['response' => 403]);
        }

        $opt = NetworkConfig::get_network_options();
        $has_secret = NetworkConfig::is_encrypted($opt['password']);
        $updated = isset($_GET['updated']) && 'true' === $_GET['updated'];
        $action_url = network_admin_url('edit.php?action=' . self::SAVE_ACTION);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('FeiMail SMTP Network Settings', 'feimail-smtp'); ?></h1>
            <?php if ($updated) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Network SMTP settings saved.', 'feimail-smtp'); ?></p></div>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url($action_url); ?>">
                <?php wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e('Network Shared Delivery', 'feimail-smtp'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="enabled" value="yes" <?php checked($opt['enabled'], true); ?> />
                                <?php esc_html_e('Enable shared network SMTP configuration across subsites', 'feimail-smtp'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Subsite Override Policy', 'feimail-smtp'); ?></th>
                        <td>
                            <select name="allow_subsite_override">
                                <option value="none" <?php selected($opt['allow_subsite_override'], 'none'); ?>><?php esc_html_e('Enforce network config (no subsite override)', 'feimail-smtp'); ?></option>
                                <option value="from_name" <?php selected($opt['allow_subsite_override'], 'from_name'); ?>><?php esc_html_e('Allow subsites to override From Name only', 'feimail-smtp'); ?></option>
                                <option value="full" <?php selected($opt['allow_subsite_override'], 'full'); ?>><?php esc_html_e('Network default (allow full subsite override)', 'feimail-smtp'); ?></option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Driver / Preset', 'feimail-smtp'); ?></th>
                        <td>
                            <input type="text" name="driver" value="<?php echo esc_attr($opt['driver']); ?>" class="regular-text" placeholder="smtp" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Default From Email', 'feimail-smtp'); ?></th>
                        <td>
                            <input type="email" name="from" value="<?php echo esc_attr($opt['from']); ?>" class="regular-text" placeholder="noreply@example.com" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Default From Name', 'feimail-smtp'); ?></th>
                        <td>
                            <input type="text" name="from_name" value="<?php echo esc_attr($opt['from_name']); ?>" class="regular-text" placeholder="Network Mailer" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('SMTP Host', 'feimail-smtp'); ?></th>
                        <td>
                            <input type="text" name="host" value="<?php echo esc_attr($opt['host']); ?>" class="regular-text" placeholder="smtp.feimail.com" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('SMTP Port', 'feimail-smtp'); ?></th>
                        <td>
                            <input type="number" name="port" value="<?php echo esc_attr((string) $opt['port']); ?>" class="small-text" placeholder="465" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Encryption', 'feimail-smtp'); ?></th>
                        <td>
                            <?php foreach (['' => 'None', 'ssl' => 'SSL', 'tls' => 'TLS'] as $val => $label) : ?>
                                <label style="margin-right:14px;">
                                    <input type="radio" name="smtp_secure" value="<?php echo esc_attr($val); ?>" <?php checked($opt['smtp_secure'], $val); ?> />
                                    <?php echo esc_html($label); ?>
                                </label>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('SMTP Authentication', 'feimail-smtp'); ?></th>
                        <td>
                            <?php foreach (['yes' => 'Yes', 'no' => 'No'] as $val => $label) : ?>
                                <label style="margin-right:14px;">
                                    <input type="radio" name="smtp_auth" value="<?php echo esc_attr($val); ?>" <?php checked($opt['smtp_auth'], $val); ?> />
                                    <?php echo esc_html($label); ?>
                                </label>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('SMTP Username', 'feimail-smtp'); ?></th>
                        <td>
                            <input type="text" name="username" value="<?php echo esc_attr($opt['username']); ?>" class="regular-text" autocomplete="off" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('SMTP Password', 'feimail-smtp'); ?></th>
                        <td>
                            <input type="password" name="password" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr($has_secret ? '•••••••• (Encrypted, leave empty to keep)' : ''); ?>" />
                            <?php if ($has_secret) : ?>
                                <p class="description">
                                    <?php esc_html_e('Encrypted secret stored (never exposed to subsites).', 'feimail-smtp'); ?>
                                    <label style="margin-left:10px;">
                                        <input type="checkbox" name="clear_password" value="1" />
                                        <?php esc_html_e('Clear saved password', 'feimail-smtp'); ?>
                                    </label>
                                </p>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Disable Logs', 'feimail-smtp'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="disable_logs" value="yes" <?php checked($opt['disable_logs'], 'yes'); ?> />
                                <?php esc_html_e('Disable email logging by default across network', 'feimail-smtp'); ?>
                            </label>
                        </td>
                    </tr>
                </table>
                <?php submit_button(esc_html__('Save Network Settings', 'feimail-smtp')); ?>
            </form>
        </div>
        <?php
    }
}
