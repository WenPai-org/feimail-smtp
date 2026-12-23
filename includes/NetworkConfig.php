<?php

namespace FeiMailSmtp;

if (!defined('ABSPATH')) {
    exit;
}

class NetworkConfig
{
    const SITE_OPTION = 'feimail_smtp_network_options';
    const CIPHER_PREFIX = 'enc:v1:';
    const CIPHER_AAD = 'feimail-smtp-network-v1';

    /** @var array<string, mixed>|null Optional constant override map for isolated unit tests. */
    private static $test_constants = null;

    public static function default_site_options(): array
    {
        return [
            'from'         => '',
            'from_name'    => '',
            'host'         => '',
            'port'         => '',
            'smtp_secure'  => '',
            'smtp_auth'    => 'yes',
            'username'     => '',
            'password'     => '',
            'disable_logs'     => '',
            'wpcy_health_sync' => '',
        ];
    }

    public static function default_network_options(): array
    {
        return [
            'enabled'                => false,
            'driver'                 => 'smtp',
            'host'                   => '',
            'port'                   => 465,
            'smtp_secure'            => 'ssl',
            'smtp_auth'              => 'yes',
            'username'               => '',
            'password'               => '',
            'from'                   => '',
            'from_name'              => '',
            'allow_subsite_override' => 'none',
            'disable_logs'           => '',
        ];
    }

    public static function ensure_defaults(): void
    {
        if (function_exists('get_site_option') && false === get_site_option(self::SITE_OPTION, false)) {
            add_site_option(self::SITE_OPTION, self::default_network_options());
        }
    }

    public static function set_test_constants(?array $constants): void
    {
        self::$test_constants = $constants;
    }

    public static function is_encrypted(string $value): bool
    {
        return strpos($value, self::CIPHER_PREFIX) === 0;
    }

    private static function derive_key(): string
    {
        $material = '';
        if (function_exists('wp_salt')) {
            $material = wp_salt('auth') . '|' . wp_salt('secure_auth');
        }
        if ($material === '' || $material === '|') {
            $auth = defined('AUTH_KEY') ? (string) AUTH_KEY : '';
            $secure = defined('SECURE_AUTH_KEY') ? (string) SECURE_AUTH_KEY : '';
            $logged = defined('LOGGED_IN_KEY') ? (string) LOGGED_IN_KEY : 'feimail-smtp-fallback-key';
            $material = $auth . '|' . $secure . '|' . $logged;
        }
        return hash('sha256', $material, true);
    }

    public static function encrypt_secret(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }
        if (self::is_encrypted($plaintext)) {
            return $plaintext;
        }
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            self::derive_key(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            self::CIPHER_AAD,
            16
        );
        if (false === $ciphertext) {
            return '';
        }
        return self::CIPHER_PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt_secret(string $stored, bool $allow_legacy_base64 = false): string
    {
        if ($stored === '') {
            return '';
        }
        if (self::is_encrypted($stored)) {
            $raw = base64_decode(substr($stored, strlen(self::CIPHER_PREFIX)), true);
            if (!is_string($raw) || strlen($raw) <= 28) {
                return '';
            }
            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $ciphertext = substr($raw, 28);
            $plain = openssl_decrypt(
                $ciphertext,
                'aes-256-gcm',
                self::derive_key(),
                OPENSSL_RAW_DATA,
                $iv,
                $tag,
                self::CIPHER_AAD
            );
            return is_string($plain) ? $plain : '';
        }
        if ($allow_legacy_base64) {
            $decoded = base64_decode($stored, true);
            return (is_string($decoded) && base64_encode($decoded) === $stored) ? $decoded : $stored;
        }
        return '';
    }

    public static function normalize_bool($value): bool
    {
        return true === $value || 1 === $value || '1' === $value || 'yes' === $value || 'on' === $value || 'true' === $value;
    }

    public static function normalize_override_mode($value): string
    {
        if ('from_name' === $value) {
            return 'from_name';
        }
        if ('full' === $value || 'all' === $value || self::normalize_bool($value)) {
            return 'full';
        }
        return 'none';
    }

    public static function get_network_options(): array
    {
        $raw = function_exists('get_site_option') ? get_site_option(self::SITE_OPTION, []) : [];
        $raw = is_array($raw) ? $raw : [];
        $merged = array_merge(self::default_network_options(), $raw);
        $merged['enabled'] = self::normalize_bool($merged['enabled']);
        $merged['driver'] = sanitize_key((string) $merged['driver']) ?: 'smtp';
        $merged['host'] = trim((string) $merged['host']);
        $merged['port'] = is_numeric($merged['port']) ? absint($merged['port']) : '';
        $merged['smtp_secure'] = in_array($merged['smtp_secure'], ['', 'ssl', 'tls'], true) ? $merged['smtp_secure'] : '';
        $merged['smtp_auth'] = ('no' === $merged['smtp_auth']) ? 'no' : 'yes';
        $merged['username'] = trim((string) $merged['username']);
        $merged['password'] = (string) $merged['password'];
        $merged['from'] = trim((string) $merged['from']);
        $merged['from_name'] = trim((string) $merged['from_name']);
        $merged['allow_subsite_override'] = self::normalize_override_mode($merged['allow_subsite_override']);
        $merged['disable_logs'] = ('yes' === $merged['disable_logs']) ? 'yes' : '';
        return $merged;
    }

    public static function save_network_options(array $input): array
    {
        $existing = self::get_network_options();
        $secure = isset($input['smtp_secure']) ? sanitize_text_field((string) $input['smtp_secure']) : '';
        $port_raw = isset($input['port']) ? trim((string) $input['port']) : '';

        if (!empty($input['clear_password'])) {
            $password = '';
        } elseif (isset($input['password']) && trim((string) $input['password']) !== '') {
            $password = self::encrypt_secret(trim((string) $input['password']));
        } else {
            $password = self::is_encrypted($existing['password']) ? $existing['password'] : '';
        }

        $clean = [
            'enabled'                => self::normalize_bool($input['enabled'] ?? false),
            'driver'                 => sanitize_key((string) ($input['driver'] ?? 'smtp')) ?: 'smtp',
            'host'                   => sanitize_text_field(trim((string) ($input['host'] ?? ''))),
            'port'                   => is_numeric($port_raw) ? absint($port_raw) : '',
            'smtp_secure'            => in_array($secure, ['', 'ssl', 'tls'], true) ? $secure : '',
            'smtp_auth'              => (('no' === ($input['smtp_auth'] ?? 'yes')) ? 'no' : 'yes'),
            'username'               => sanitize_text_field(trim((string) ($input['username'] ?? ''))),
            'password'               => $password,
            'from'                   => sanitize_email(trim((string) ($input['from'] ?? ''))),
            'from_name'              => sanitize_text_field(trim((string) ($input['from_name'] ?? ''))),
            'allow_subsite_override' => self::normalize_override_mode($input['allow_subsite_override'] ?? 'none'),
            'disable_logs'           => !empty($input['disable_logs']) && 'no' !== $input['disable_logs'] ? 'yes' : '',
        ];

        if (function_exists('update_site_option')) {
            update_site_option(self::SITE_OPTION, $clean);
        }
        if (class_exists(__NAMESPACE__ . '\\MultisiteStore', false)) {
            MultisiteStore::save_network_values($clean);
        }
        return $clean;
    }

    public static function is_network_sharing_enabled(): bool
    {
        return function_exists('is_multisite') && is_multisite() && self::get_network_options()['enabled'];
    }

    public static function get_constant_overrides(): array
    {
        $map = [
            'FEIMAIL_SMTP_DRIVER'    => 'driver',
            'FEIMAIL_SMTP_HOST'      => 'host',
            'FEIMAIL_SMTP_PORT'      => 'port',
            'FEIMAIL_SMTP_SECURE'    => 'smtp_secure',
            'FEIMAIL_SMTP_AUTH'      => 'smtp_auth',
            'FEIMAIL_SMTP_USERNAME'  => 'username',
            'FEIMAIL_SMTP_PASSWORD'  => 'password',
            'FEIMAIL_SMTP_FROM'      => 'from',
            'FEIMAIL_SMTP_FROM_NAME' => 'from_name',
        ];
        $overrides = [];
        foreach ($map as $const => $field) {
            if (is_array(self::$test_constants) && array_key_exists($const, self::$test_constants)) {
                $val = self::$test_constants[$const];
            } elseif (defined($const)) {
                $val = constant($const);
            } else {
                continue;
            }
            if ('port' === $field) {
                $val = is_numeric($val) ? absint($val) : '';
            } elseif ('smtp_auth' === $field) {
                $val = ('no' === $val || false === $val || 0 === $val || '0' === $val) ? 'no' : 'yes';
            } elseif ('smtp_secure' === $field) {
                $val = in_array((string) $val, ['', 'ssl', 'tls'], true) ? (string) $val : '';
            } else {
                $val = (string) $val;
            }
            $overrides[$field] = $val;
        }
        return $overrides;
    }

    /**
     * Resolve effective SMTP configuration using 5-tier precedence:
     * wp-config.php constants > network enforced > subsite override > network default > single-site.
     *
     * Plaintext credentials are strictly stripped unless $include_secrets === true.
     */
    public static function resolve(bool $include_secrets = false): array
    {
        $site_raw = function_exists('get_option') ? get_option('feimail_smtp_options', []) : [];
        $site_raw = is_array($site_raw) ? $site_raw : [];
        $site = array_merge(self::default_site_options(), $site_raw);

        $site_user = self::decrypt_secret((string) $site['username'], true);
        $site_pass = self::decrypt_secret((string) $site['password'], true);

        $net_enabled = self::is_network_sharing_enabled();
        if (!$net_enabled) {
            $resolved = [
                'mode'           => 'single',
                'override_scope' => 'none',
                'driver'         => 'smtp',
                'host'           => trim((string) $site['host']),
                'port'           => is_numeric($site['port']) ? absint($site['port']) : '',
                'smtp_secure'    => in_array((string) $site['smtp_secure'], ['', 'ssl', 'tls'], true) ? (string) $site['smtp_secure'] : '',
                'smtp_auth'      => ('no' === $site['smtp_auth']) ? 'no' : 'yes',
                'username'       => $site_user,
                'password'       => $site_pass,
                'from'           => trim((string) $site['from']),
                'from_name'      => trim((string) $site['from_name']),
                'disable_logs'   => ('yes' === $site['disable_logs']) ? 'yes' : '',
            ];
        } else {
            $net = self::get_network_options();
            $net_user = $net['username'];
            $net_pass = self::decrypt_secret($net['password'], false);
            $allow = $net['allow_subsite_override'];

            $resolved = [
                'mode'           => 'network_inherited',
                'override_scope' => 'none',
                'driver'         => $net['driver'],
                'host'           => $net['host'],
                'port'           => $net['port'],
                'smtp_secure'    => $net['smtp_secure'],
                'smtp_auth'      => $net['smtp_auth'],
                'username'       => $net_user,
                'password'       => $net_pass,
                'from'           => $net['from'],
                'from_name'      => $net['from_name'],
                'disable_logs'   => $net['disable_logs'],
            ];

            $site_from_name = trim((string) $site['from_name']);
            $site_host = trim((string) $site['host']);
            $site_from = trim((string) $site['from']);
            $use_net_default = isset($site_raw['use_network_default']) && 'yes' === $site_raw['use_network_default'];

            if ('from_name' === $allow) {
                if ($site_from_name !== '') {
                    $resolved['from_name'] = $site_from_name;
                    $resolved['mode'] = 'subsite_override';
                    $resolved['override_scope'] = 'from_name';
                }
                if ('yes' === $site['disable_logs']) {
                    $resolved['disable_logs'] = 'yes';
                }
            } elseif ('full' === $allow && !$use_net_default) {
                $explicit_locks = class_exists(__NAMESPACE__ . '\\MultisiteStore', false)
                    ? MultisiteStore::get_explicit_locked_keys()
                    : [];
                if ($site_host !== '' && is_email($site_from) && !in_array('host', $explicit_locks, true)) {
                    $candidate = [
                        'mode'           => 'subsite_override',
                        'override_scope' => 'full',
                        'driver'         => 'smtp',
                        'host'           => $site_host,
                        'port'           => is_numeric($site['port']) ? absint($site['port']) : '',
                        'smtp_secure'    => in_array((string) $site['smtp_secure'], ['', 'ssl', 'tls'], true) ? (string) $site['smtp_secure'] : '',
                        'smtp_auth'      => ('no' === $site['smtp_auth']) ? 'no' : 'yes',
                        'username'       => $site_user,
                        'password'       => $site_pass,
                        'from'           => $site_from,
                        'from_name'      => $site_from_name !== '' ? $site_from_name : $net['from_name'],
                        'disable_logs'   => ('yes' === $site['disable_logs']) ? 'yes' : $net['disable_logs'],
                    ];
                    foreach ($explicit_locks as $lk) {
                        if (array_key_exists($lk, $resolved)) {
                            $candidate[$lk] = $resolved[$lk];
                        }
                    }
                    $resolved = $candidate;
                } elseif ($site_from_name !== '' && !in_array('from_name', $explicit_locks, true)) {
                    $resolved['from_name'] = $site_from_name;
                    $resolved['mode'] = 'subsite_override';
                    $resolved['override_scope'] = 'from_name';
                }
            }
        }

        // Tier 1: wp-config.php constants always take highest precedence.
        $constants = self::get_constant_overrides();
        foreach ($constants as $field => $val) {
            $resolved[$field] = $val;
        }
        $resolved['constant_overrides'] = array_keys($constants);
        $resolved['has_credentials'] = ($resolved['username'] !== '' && $resolved['password'] !== '');

        if (!$include_secrets) {
            unset($resolved['username'], $resolved['password']);
        }

        return $resolved;
    }
}
