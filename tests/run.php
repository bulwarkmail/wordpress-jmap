<?php
/**
 * Minimal zero-dependency test runner for Bulwark JMAP Mail.
 */

require_once __DIR__ . '/bootstrap.php';

class TestAssertionError extends RuntimeException {}

function assert_true( $cond, $msg = 'Expected true' ) {
	if ( true !== $cond ) {
		throw new TestAssertionError( $msg . ' (got ' . var_export( $cond, true ) . ')' );
	}
}

function assert_false( $cond, $msg = 'Expected false' ) {
	if ( false !== $cond ) {
		throw new TestAssertionError( $msg . ' (got ' . var_export( $cond, true ) . ')' );
	}
}

function assert_same( $expected, $actual, $msg = '' ) {
	if ( $expected !== $actual ) {
		$prefix = '' !== $msg ? $msg . ': ' : '';
		throw new TestAssertionError(
			$prefix . 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true )
		);
	}
}

function assert_contains( $needle, $haystack, $msg = '' ) {
	if ( false === strpos( (string) $haystack, (string) $needle ) ) {
		$prefix = '' !== $msg ? $msg . ': ' : '';
		throw new TestAssertionError(
			$prefix . 'expected ' . var_export( $haystack, true ) . ' to contain ' . var_export( $needle, true )
		);
	}
}

$tests = array();
foreach ( glob( __DIR__ . '/*Test.php' ) as $file ) {
	$loaded = require $file;
	if ( is_array( $loaded ) ) {
		foreach ( $loaded as $name => $fn ) {
			$tests[ basename( $file, '.php' ) . '::' . $name ] = $fn;
		}
	}
}

$passed = 0;
$failed = 0;
foreach ( $tests as $name => $fn ) {
	test_wp_reset();
	try {
		$fn();
		$passed++;
		echo "PASS $name\n";
	} catch ( Throwable $e ) {
		$failed++;
		echo "FAIL $name\n  " . $e->getMessage() . "\n";
	}
}

echo sprintf( "\n%d passed, %d failed\n", $passed, $failed );
exit( $failed > 0 ? 1 : 0 );
