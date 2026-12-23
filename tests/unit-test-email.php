<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap-wp-mock.php';
require_once dirname(__DIR__) . '/feimail-smtp.php';

class TestMailStub {
    public $Timeout;
}
class_alias(TestMailStub::class, 'PHPMailer\PHPMailer\PHPMailer');
$phpmailer = new TestMailStub();

function wp_mail($to, $subject, $message): bool {
    $GLOBALS['captured_mail'] = [$subject, $message];
    return true;
}

$GLOBALS['__wp_mock']['caps']['manage_options'] = true;
$_REQUEST['feimail_smtp_testing-nonce'] = wp_create_nonce('feimail_smtp_testing');
$subject = "Today's test";
$message = 'Check "SMTP" in C:\logs';
$_POST = [
    'to' => 'test@example.test',
    'subject' => addslashes($subject),
    'message' => addslashes($message),
];

feimail_smtp_test_email();
if (($GLOBALS['captured_mail'] ?? null) !== [$subject, $message]) {
    fwrite(STDERR, "Test email did not preserve quotes and backslashes.\n");
    exit(1);
}
