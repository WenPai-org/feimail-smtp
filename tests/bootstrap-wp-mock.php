<?php
/**
 * Minimal deterministic WordPress offline runtime mock for feimail-smtp unit tests.
 */

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__) . '/');
define('WPINC', 'wp-includes');
define('ARRAY_A', 'ARRAY_A');
if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}
define('FEIMAIL_SMTP_TESTING', true);
define('AUTH_KEY', 'unit-test-auth-key-g-wpmu-03-fixed-entropy-01');
define('SECURE_AUTH_KEY', 'unit-test-secure-auth-key-g-wpmu-03-fixed-entropy-02');
define('LOGGED_IN_KEY', 'unit-test-logged-in-key-g-wpmu-03-fixed-entropy-03');

$GLOBALS['__wp_mock'] = [
    'multisite'          => false,
    'current_blog_id'    => 1,
    'blog_stack'         => [],
    'site_ids'           => [1, 2, 3],
    'options'            => [1 => [], 2 => [], 3 => []],
    'site_options'       => [],
    'caps'               => ['manage_options' => true, 'manage_network_options' => false],
    'actions'            => [],
    'filters'            => [],
    'ability_categories' => [],
    'abilities'          => [],
    'menus'              => [],
    'dbdelta_tables'     => [],
    'dbdelta_sql'        => [],
    'scheduled_events'   => [],
    'option_autoload'    => [],
    'last_json'          => null,
];

class WP_Error
{
    private $code;
    private $message;
    private $data;

    public function __construct($code = '', $message = '', $data = '')
    {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data($code = '') { return $this->data; }
}

function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
function is_multisite(): bool { return (bool) $GLOBALS['__wp_mock']['multisite']; }
function get_current_blog_id(): int { return (int) $GLOBALS['__wp_mock']['current_blog_id']; }
function get_sites($args = []): array { return $GLOBALS['__wp_mock']['site_ids']; }
function dbDelta($sql): array
{
    $GLOBALS['__wp_mock']['dbdelta_sql'][] = (string) $sql;
    if (preg_match('/CREATE TABLE(?:\s+IF NOT EXISTS)?\s+`?([A-Za-z0-9_]+)`?/i', (string) $sql, $m)) {
        $GLOBALS['__wp_mock']['dbdelta_tables'][] = $m[1];
    }
    return [];
}

function switch_to_blog(int $blog_id): bool
{
    $GLOBALS['__wp_mock']['blog_stack'][] = $GLOBALS['__wp_mock']['current_blog_id'];
    $GLOBALS['__wp_mock']['current_blog_id'] = $blog_id;
    $GLOBALS['wpdb']->set_blog($blog_id);
    return true;
}

function restore_current_blog(): bool
{
    $prev = array_pop($GLOBALS['__wp_mock']['blog_stack']);
    if (null !== $prev) {
        $GLOBALS['__wp_mock']['current_blog_id'] = (int) $prev;
        $GLOBALS['wpdb']->set_blog((int) $prev);
    }
    return true;
}

function wp_salt(string $scheme = 'auth'): string
{
    return ('secure_auth' === $scheme ? SECURE_AUTH_KEY : AUTH_KEY) . ':salt:' . $scheme;
}

function plugin_basename(string $file): string { return basename(dirname($file)) . '/' . basename($file); }
function plugin_dir_path(string $file): string { return rtrim(dirname($file), '/\\') . '/'; }
function plugins_url(string $path = '', string $plugin = ''): string { return 'https://example.com/wp-content/plugins/feimail-smtp/' . ltrim($path, '/'); }
function admin_url(string $path = ''): string { return 'https://example.com/wp-admin/' . ltrim($path, '/'); }
function network_admin_url(string $path = ''): string { return 'https://example.com/wp-admin/network/' . ltrim($path, '/'); }
function add_query_arg(array $args, string $url): string { return $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($args); }

function __($text, $domain = 'default') { return (string) $text; }
function esc_html__($text, $domain = 'default') { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr__($text, $domain = 'default') { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($url) { return htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8'); }
function esc_textarea($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_js($text) { return addslashes((string) $text); }
function esc_html_e($text, $domain = 'default'): void { echo esc_html__($text, $domain); }
function wp_kses($string, $allowed_html) { return (string) $string; }
function wp_kses_post($string) { return (string) $string; }
function wp_strip_all_tags($text) { return strip_tags((string) $text); }
function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
function sanitize_text_field($str): string { return trim(strip_tags((string) $str)); }
function sanitize_textarea_field($str): string { return trim(strip_tags((string) $str)); }
function sanitize_key($key): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function sanitize_title($title): string { return sanitize_key(str_replace(' ', '-', (string) $title)); }
function sanitize_email($email): string { return filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL) ? trim((string) $email) : ''; }
function is_email($email) { return false !== filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL) ? $email : false; }
function absint($maybeint): int { return abs((int) $maybeint); }
function current_time(string $type): string { return '2026-12-07 16:30:00'; }
function is_admin(): bool { return true; }
function get_current_screen() { return null; }
function load_plugin_textdomain($domain, $deprecated = false, $plugin_rel_path = false): bool { return true; }
function register_activation_hook($file, $callback): void {}
function wp_next_scheduled($hook)
{
    $blog = get_current_blog_id();
    return $GLOBALS['__wp_mock']['scheduled_events'][$blog][$hook]['timestamp'] ?? false;
}
function wp_schedule_event($timestamp, $recurrence, $hook): bool
{
    $blog = get_current_blog_id();
    $GLOBALS['__wp_mock']['scheduled_events'][$blog][$hook] = [
        'timestamp'  => (int) $timestamp,
        'recurrence' => (string) $recurrence,
    ];
    return true;
}

function checked($checked, $current = true, $display = true): string
{
    $out = ((string) $checked === (string) $current) ? 'checked="checked"' : '';
    if ($display) echo $out;
    return $out;
}
function selected($selected, $current = true, $display = true): string
{
    $out = ((string) $selected === (string) $current) ? 'selected="selected"' : '';
    if ($display) echo $out;
    return $out;
}
function wp_create_nonce($action = -1): string { return 'nonce_' . md5((string) $action); }
function wp_verify_nonce($nonce, $action = -1): bool { return is_string($nonce) && hash_equals(wp_create_nonce($action), $nonce); }
function wp_nonce_field($action = -1, $name = '_wpnonce', $referer = true, $display = true): string
{
    $field = '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr(wp_create_nonce($action)) . '" />';
    if ($display) echo $field;
    return $field;
}
function check_ajax_referer($action = -1, $query_arg = false, $stop = true): bool
{
    $key = $query_arg ? (string) $query_arg : '_ajax_nonce';
    $val = $_REQUEST[$key] ?? $_POST[$key] ?? $_GET[$key] ?? '';
    if (!wp_verify_nonce((string) $val, $action)) {
        throw new RuntimeException('Bad AJAX nonce');
    }
    return true;
}
function submit_button($text = 'Save Changes'): void { echo '<button type="submit">' . esc_html($text) . '</button>'; }
function wp_send_json($response): void { $GLOBALS['__wp_mock']['last_json'] = $response; }
function wp_send_json_success($data = null): void { $GLOBALS['__wp_mock']['last_json'] = ['success' => true, 'data' => $data]; }
function wp_send_json_error($data = null, $status_code = null): void { $GLOBALS['__wp_mock']['last_json'] = ['success' => false, 'data' => $data, 'status_code' => $status_code]; }
function current_user_can(string $capability): bool { return !empty($GLOBALS['__wp_mock']['caps'][$capability]); }

function get_option(string $option, $default = false)
{
    $blog = get_current_blog_id();
    return array_key_exists($option, $GLOBALS['__wp_mock']['options'][$blog] ?? [])
        ? $GLOBALS['__wp_mock']['options'][$blog][$option]
        : $default;
}
function add_option(string $option, $value = '', $deprecated = '', $autoload = 'yes'): bool
{
    $blog = get_current_blog_id();
    if (array_key_exists($option, $GLOBALS['__wp_mock']['options'][$blog] ?? [])) return false;
    $GLOBALS['__wp_mock']['options'][$blog][$option] = $value;
    $GLOBALS['__wp_mock']['option_autoload'][$blog][$option] = $autoload;
    return true;
}
function update_option(string $option, $value, $autoload = null): bool
{
    $blog = get_current_blog_id();
    $GLOBALS['__wp_mock']['options'][$blog][$option] = $value;
    if (null !== $autoload) {
        $GLOBALS['__wp_mock']['option_autoload'][$blog][$option] = $autoload;
    }
    return true;
}

function get_site_option(string $option, $default = false)
{
    return array_key_exists($option, $GLOBALS['__wp_mock']['site_options'])
        ? $GLOBALS['__wp_mock']['site_options'][$option]
        : $default;
}
function add_site_option(string $option, $value): bool
{
    if (array_key_exists($option, $GLOBALS['__wp_mock']['site_options'])) return false;
    $GLOBALS['__wp_mock']['site_options'][$option] = $value;
    return true;
}
function update_site_option(string $option, $value): bool
{
    $GLOBALS['__wp_mock']['site_options'][$option] = $value;
    return true;
}

function add_action(string $hook, $callback, int $priority = 10, int $accepted_args = 1): bool
{
    $GLOBALS['__wp_mock']['actions'][$hook][$priority][] = [$callback, $accepted_args];
    return true;
}
function do_action(string $hook, ...$args): void
{
    if (empty($GLOBALS['__wp_mock']['actions'][$hook])) return;
    ksort($GLOBALS['__wp_mock']['actions'][$hook]);
    foreach ($GLOBALS['__wp_mock']['actions'][$hook] as $callbacks) {
        foreach ($callbacks as [$cb, $accepted]) {
            call_user_func_array($cb, array_slice($args, 0, $accepted));
        }
    }
}
function add_filter(string $hook, $callback, int $priority = 10, int $accepted_args = 1): bool
{
    $GLOBALS['__wp_mock']['filters'][$hook][$priority][] = [$callback, $accepted_args];
    return true;
}
function apply_filters(string $hook, $value, ...$args)
{
    if (empty($GLOBALS['__wp_mock']['filters'][$hook])) return $value;
    ksort($GLOBALS['__wp_mock']['filters'][$hook]);
    $all = array_merge([$value], $args);
    foreach ($GLOBALS['__wp_mock']['filters'][$hook] as $callbacks) {
        foreach ($callbacks as [$cb, $accepted]) {
            $all[0] = call_user_func_array($cb, array_slice($all, 0, max(1, $accepted)));
        }
    }
    return $all[0];
}
function add_submenu_page($parent, $page_title, $menu_title, $capability, $menu_slug, $callback = ''): string
{
    $GLOBALS['__wp_mock']['menus'][$menu_slug] = compact('parent', 'page_title', 'menu_title', 'capability', 'menu_slug', 'callback');
    return $menu_slug;
}

function maybe_serialize($data) { return (is_array($data) || is_object($data)) ? serialize($data) : $data; }
function is_serialized($data): bool { return is_string($data) && ($data === 'b:0;' || @unserialize($data) !== false); }
function maybe_unserialize($data) { return is_serialized($data) ? @unserialize($data) : $data; }

function wp_register_ability_category(string $slug, array $args): bool
{
    $GLOBALS['__wp_mock']['ability_categories'][$slug] = $args;
    return true;
}
function wp_has_ability_category(string $slug): bool { return isset($GLOBALS['__wp_mock']['ability_categories'][$slug]); }
function wp_register_ability(string $name, array $args): bool
{
    $GLOBALS['__wp_mock']['abilities'][$name] = $args;
    return true;
}
function wp_has_ability(string $name): bool { return isset($GLOBALS['__wp_mock']['abilities'][$name]); }

class MockWpdb
{
    public $prefix = 'wp_';
    public $base_prefix = 'wp_';
    public $options = 'wp_options';
    public $last_error = '';
    public $insert_id = 0;
    public $tables = [];
    public $queries = [];

    public function set_blog(int $blog_id): void
    {
        $this->prefix = $blog_id > 1 ? "wp_{$blog_id}_" : 'wp_';
        $this->options = $this->prefix . 'options';
    }

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
    }

    public function query(string $sql): int
    {
        $this->queries[] = $sql;
        return 1;
    }

    public function get_col(string $sql): array
    {
        $this->queries[] = $sql;
        return [];
    }

    public function insert(string $table, array $data, $format = null): int
    {
        if (!isset($this->tables[$table])) $this->tables[$table] = [];
        $id = count($this->tables[$table]) + 1;
        $this->tables[$table][] = array_merge(['id' => $id, 'timestamp' => '2026-12-07 16:30:00', 'error' => ''], $data);
        $this->insert_id = $id;
        return 1;
    }

    public function update(string $table, array $data, array $where, $format = null, $where_format = null): int
    {
        foreach ($this->tables[$table] ?? [] as $idx => $row) {
            if (isset($where['id']) && (int) $row['id'] === (int) $where['id']) {
                $this->tables[$table][$idx] = array_merge($row, $data);
                return 1;
            }
        }
        return 0;
    }

    public function prepare(string $query, ...$args): string
    {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        $i = 0;
        return preg_replace_callback('/%[sd]/', static function ($m) use ($args, &$i) {
            $val = $args[$i++] ?? '';
            return '%d' === $m[0] ? (string) ((int) $val) : "'" . addslashes((string) $val) . "'";
        }, $query);
    }

    private function filter_rows(string $sql): array
    {
        if (!preg_match('/FROM\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m)) return [];
        $rows = $this->tables[$m[1]] ?? [];
        if (strpos($sql, "(`error` IS NULL OR `error` = '')") !== false) {
            $rows = array_values(array_filter($rows, static fn($r) => trim((string) ($r['error'] ?? '')) === ''));
        } elseif (strpos($sql, "(`error` IS NOT NULL AND `error` <> '')") !== false) {
            $rows = array_values(array_filter($rows, static fn($r) => trim((string) ($r['error'] ?? '')) !== ''));
        }
        usort($rows, static fn($a, $b) => ((int) $b['id']) <=> ((int) $a['id']));
        return $rows;
    }

    public function get_var(string $sql) { return count($this->filter_rows($sql)); }

    public function get_results(string $sql, $output = ARRAY_A): array
    {
        if (preg_match('/\b(message|headers|embeds|\*)\b/i', $sql)) {
            throw new RuntimeException('Prohibited sensitive columns in SQL: ' . $sql);
        }
        $rows = $this->filter_rows($sql);
        if (preg_match('/LIMIT\s+(\d+)\s+OFFSET\s+(\d+)/i', $sql, $m)) {
            $rows = array_slice($rows, (int) $m[2], (int) $m[1]);
        }
        return array_map(static fn($r) => [
            'id' => $r['id'], 'timestamp' => $r['timestamp'],
            'to' => $r['to'] ?? '', 'subject' => $r['subject'] ?? '', 'error' => $r['error'] ?? '',
        ], $rows);
    }
}

class MockPHPMailer
{
    public $Timeout = 0;
    public $Mailer = '';
    public $From = '';
    public $FromName = '';
    public $Sender = '';
    public $Host = '';
    public $SMTPAuth = false;
    public $Port = 0;
    public $SMTPSecure = '';
    public $Username = '';
    public $Password = '';
    public $replyTo = [];

    public function AddReplyTo($address, $name = ''): void { $this->replyTo[] = [$address, $name]; }
}

$GLOBALS['wpdb'] = new MockWpdb();


if (!function_exists('sanitize_html_class')) {
    function sanitize_html_class($class, $fallback = ''): string {
        $sanitized = preg_replace('|%[a-fA-F0-9][a-fA-F0-9]|', '', (string) $class);
        $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $sanitized);
        return '' === $sanitized ? (string) $fallback : (string) $sanitized;
    }
}
if (!function_exists('wp_kses_allowed_html')) {
    function wp_kses_allowed_html($context = ''): array { return []; }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($url): string { return trim((string) $url); }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, int $options = 0, int $depth = 512) { return json_encode($data, $options, max(1, $depth)); }
}
if (!function_exists('wp_parse_args')) {
    function wp_parse_args($args, array $defaults = []): array { return is_array($args) ? array_merge($defaults, $args) : $defaults; }
}
if (!function_exists('disabled')) {
    function disabled($disabled, $current = true, $display = true): string {
        $out = ((string) $disabled === (string) $current) ? 'disabled="disabled"' : '';
        if ($display) echo $out;
        return $out;
    }
}
if (!function_exists('delete_option')) {
    function delete_option(string $option): bool {
        $blog = get_current_blog_id();
        unset($GLOBALS['__wp_mock']['options'][$blog][$option]);
        return true;
    }
}
if (!function_exists('delete_site_option')) {
    function delete_site_option(string $option): bool {
        unset($GLOBALS['__wp_mock']['site_options'][$option]);
        return true;
    }
}
