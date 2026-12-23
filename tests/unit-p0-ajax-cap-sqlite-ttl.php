<?php
/**
 * Offline unit tests for Wave-4A P0 security, SQLite/MySQL compatibility,
 * default 30-day log TTL scheduling, autoload=false, and host-surface fixes.
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap-wp-mock.php';
require_once dirname(__DIR__) . '/feimail-smtp.php';

$passed = 0;
$failed = 0;

function p0_assert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
}

$valid_nonce = wp_create_nonce('feimail_smtp_logs');

// 1. Unauthorized AJAX calls must return 403 without executing DB queries or changing options.
$GLOBALS['__wp_mock']['caps']['manage_options'] = false;
$GLOBALS['wpdb']->queries = [];
$GLOBALS['__wp_mock']['last_json'] = null;
$_REQUEST['security'] = $valid_nonce;
$_POST['security'] = $valid_nonce;
$_POST['days'] = '7';
update_option('feimail_smtp_auto_clear_days', 30, false);

feimail_smtp_clear_logs();
p0_assert(
    false === ($GLOBALS['__wp_mock']['last_json']['success'] ?? true)
    && 403 === ($GLOBALS['__wp_mock']['last_json']['status_code'] ?? null)
    && [] === $GLOBALS['wpdb']->queries,
    'Unprivileged feimail_smtp_clear_logs() returns 403 and executes zero DB queries'
);

$GLOBALS['__wp_mock']['last_json'] = null;
feimail_smtp_save_auto_clear();
p0_assert(
    false === ($GLOBALS['__wp_mock']['last_json']['success'] ?? true)
    && 403 === ($GLOBALS['__wp_mock']['last_json']['status_code'] ?? null)
    && 30 === get_option('feimail_smtp_auto_clear_days'),
    'Unprivileged feimail_smtp_save_auto_clear() returns 403 and does not mutate auto-clear days'
);

$GLOBALS['__wp_mock']['last_json'] = null;
feimail_smtp_get_logs();
p0_assert(
    false === ($GLOBALS['__wp_mock']['last_json']['success'] ?? true)
    && 403 === ($GLOBALS['__wp_mock']['last_json']['status_code'] ?? null),
    'Unprivileged feimail_smtp_get_logs() returns 403'
);

// 2. Privileged AJAX clear & save use DELETE FROM (SQLite/MySQL compatible) and autoload=false.
$GLOBALS['__wp_mock']['caps']['manage_options'] = true;
$GLOBALS['wpdb']->queries = [];
$GLOBALS['__wp_mock']['last_json'] = null;
feimail_smtp_clear_logs();
p0_assert(
    true === ($GLOBALS['__wp_mock']['last_json']['success'] ?? false)
    && count($GLOBALS['wpdb']->queries) === 1
    && 'DELETE FROM wp_feimail_smtp_logs' === $GLOBALS['wpdb']->queries[0],
    'Privileged feimail_smtp_clear_logs() runs SQLite-compatible DELETE FROM instead of TRUNCATE'
);

$GLOBALS['__wp_mock']['last_json'] = null;
$_POST['days'] = '14';
feimail_smtp_save_auto_clear();
p0_assert(
    true === ($GLOBALS['__wp_mock']['last_json']['success'] ?? false)
    && 14 === get_option('feimail_smtp_auto_clear_days')
    && false === ($GLOBALS['__wp_mock']['option_autoload'][1]['feimail_smtp_auto_clear_days'] ?? null),
    'Privileged feimail_smtp_save_auto_clear() persists days with autoload=false'
);

// 3. Auto-clear cron uses PHP UTC cutoff (zero DATE_SUB / NOW()).
$GLOBALS['wpdb']->queries = [];
feimail_smtp_auto_clear_logs();
$auto_sql = $GLOBALS['wpdb']->queries[0] ?? '';
p0_assert(
    1 === preg_match("/^DELETE FROM wp_feimail_smtp_logs WHERE timestamp < '\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}'$/", $auto_sql)
    && false === stripos($auto_sql, 'DATE_SUB(')
    && false === stripos($auto_sql, 'NOW('),
    'feimail_smtp_auto_clear_logs() uses PHP UTC cutoff without DATE_SUB/NOW()'
);

// 4. Activation runs standard dbDelta with get_charset_collate(), embeds column, autoload=false stats, and default 30-day cron.
$GLOBALS['__wp_mock']['options'][1] = [];
$GLOBALS['__wp_mock']['option_autoload'][1] = [];
$GLOBALS['__wp_mock']['scheduled_events'][1] = [];
$GLOBALS['__wp_mock']['dbdelta_tables'] = [];
$GLOBALS['__wp_mock']['dbdelta_sql'] = [];

feimail_smtp_activate(false);
$create_sql = $GLOBALS['__wp_mock']['dbdelta_sql'][0] ?? '';
p0_assert(
    false !== stripos($create_sql, 'CREATE TABLE wp_feimail_smtp_logs')
    && false === stripos($create_sql, 'IF NOT EXISTS')
    && false !== stripos($create_sql, 'embeds text NULL')
    && false !== strpos($create_sql, 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'),
    'feimail_smtp_install_table() uses standard dbDelta CREATE TABLE + embeds + get_charset_collate()'
);
p0_assert(
    false !== wp_next_scheduled('feimail_smtp_auto_clear_logs')
    && 'daily' === ($GLOBALS['__wp_mock']['scheduled_events'][1]['feimail_smtp_auto_clear_logs']['recurrence'] ?? '')
    && 30 === get_option('feimail_smtp_auto_clear_days')
    && false === ($GLOBALS['__wp_mock']['option_autoload'][1]['feimail_smtp_auto_clear_days'] ?? null),
    'Activation schedules daily feimail_smtp_auto_clear_logs with default 30 days and autoload=false'
);
p0_assert(
    false === ($GLOBALS['__wp_mock']['option_autoload'][1]['feimail_smtp_stats'] ?? null),
    'Activation initializes feimail_smtp_stats with autoload=false'
);

// 5. Upgrade routine from migration v1 runs dbDelta and schedules default cron without SHOW COLUMNS / ALTER TABLE.
$GLOBALS['__wp_mock']['scheduled_events'][1] = [];
$GLOBALS['__wp_mock']['dbdelta_sql'] = [];
$GLOBALS['wpdb']->queries = [];
update_option('feimail_smtp_migration_done', 1, false);
feimail_smtp_maybe_upgrade();
p0_assert(
    2 === get_option('feimail_smtp_migration_done')
    && count($GLOBALS['__wp_mock']['dbdelta_sql']) === 1
    && false !== wp_next_scheduled('feimail_smtp_auto_clear_logs')
    && [] === $GLOBALS['wpdb']->queries,
    'Upgrade routine aligns schema via dbDelta and schedules daily TTL cron without SHOW COLUMNS/ALTER TABLE'
);

// 6. Runtime stats updates pass autoload=false.
$GLOBALS['__wp_mock']['option_autoload'][1] = [];
feimail_smtp_update_success_status([]);
p0_assert(
    false === ($GLOBALS['__wp_mock']['option_autoload'][1]['feimail_smtp_stats'] ?? null),
    'feimail_smtp_update_success_status() updates feimail_smtp_stats with autoload=false'
);

// 7. Static source checks (zero TRUNCATE TABLE, zero DATE_SUB(, zero SHOW COLUMNS, headers & target=_blank a11y).
$main_src = (string) file_get_contents(dirname(__DIR__) . '/feimail-smtp.php');
$ajax_src = (string) file_get_contents(dirname(__DIR__) . '/includes/AjaxLogs.php');
$page_src = (string) file_get_contents(dirname(__DIR__) . '/includes/Setting-Page.php');
$readme_src = (string) file_get_contents(dirname(__DIR__) . '/readme.txt');

p0_assert(
    false === stripos($main_src . $ajax_src, 'TRUNCATE TABLE')
    && false === stripos($main_src . $ajax_src, 'DATE_SUB(')
    && false === stripos($main_src, 'SHOW COLUMNS')
    && false === stripos($main_src, 'ALTER TABLE')
    && false !== strpos($main_src, 'get_charset_collate()'),
    'Source files contain zero TRUNCATE TABLE / DATE_SUB( / SHOW COLUMNS / ALTER TABLE and use get_charset_collate()'
);
p0_assert(
    false !== strpos($main_src, 'Requires at least: 6.2')
    && false !== strpos($main_src, 'Tested up to: 7.2')
    && false !== strpos($readme_src, 'Requires at least: 6.2'),
    'Plugin header and readme declare Requires at least: 6.2 and Tested up to: 7.2'
);

$missing_rel = 0;
if (preg_match_all('/<a\b[^>]*\btarget\s*=\s*["\']_blank["\'][^>]*>/i', $page_src, $matches)) {
    foreach ($matches[0] as $tag) {
        if (!preg_match('/\brel\s*=\s*["\'][^"\']*noopener[^"\']*noreferrer[^"\']*["\']/i', $tag)) {
            $missing_rel++;
        }
    }
}
p0_assert(0 === $missing_rel, 'All target="_blank" anchors in Setting-Page.php include rel="noopener noreferrer"');

echo "\nFeiMail SMTP P0 security/SQLite/TTL unit tests: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
