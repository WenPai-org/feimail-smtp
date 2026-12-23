<?php
declare(strict_types=1);

/**
 * Offline test suite entrypoint for FeiMail SMTP.
 * Runs each test file in an isolated PHP subprocess to prevent global state leakage.
 */

$tests = array(
	__DIR__ . '/unit-test-email.php',
	__DIR__ . '/unit-multisite-network-and-abilities.php',
	__DIR__ . '/smoke-tier-a-updater-uninstall.php',
	__DIR__ . '/unit-l0-ecosystem-and-help.php',
	__DIR__ . '/unit-golden-template-v0162.php',
	__DIR__ . '/unit-p0-ajax-cap-sqlite-ttl.php',
	__DIR__ . '/unit-wave7-s2-and-ui-fixes.php',
);

$php = PHP_BINARY ?: 'php';
$rc  = 0;

foreach ( $tests as $test_file ) {
	echo '>>> Running ' . basename( $test_file ) . "\n";
	$cmd = escapeshellarg( $php ) . ' ' . escapeshellarg( $test_file );
	passthru( $cmd, $code );
	if ( 0 !== $code ) {
		fwrite( STDERR, 'FAILED: ' . basename( $test_file ) . " (exit {$code})\n" );
		$rc = 1;
	}
}

exit( $rc );
