<?php
/**
 * Unit tests for the Retry module's pure decision logic: the attempt-count cap
 * (should_retry), the exponential-ish backoff schedule, and the max_attempts
 * resolution + clamping. WP-free — the queue/cron scheduling + REST callback
 * need a live WP runtime and are not exercised here.
 *
 * Run: php tests/unit/RetryLogicTest.php
 *
 * @package Inklura\Mail
 */

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Plugin.php';
require __DIR__ . '/../../src/Retry.php';

use Inklura\Mail\Plugin;
use Inklura\Mail\Retry;

$failures = 0;
$check    = function ( $cond, $label ) use ( &$failures ) {
	echo ( $cond ? '  ok   ' : '  FAIL ' ) . $label . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

im_test_reset();
$plugin = Plugin::instance();
$plugin->flush_settings_cache();
$retry = new Retry( $plugin );

// --- should_retry: failed_attempt < max ------------------------------------
// With a cap of 3 total attempts: after attempt 1 fails -> retry (go to 2);
// after attempt 2 fails -> retry (go to 3); after attempt 3 fails -> stop.
$check( $retry->should_retry( 1, 3 ) === true, 'should_retry: 1 of 3 -> retry' );
$check( $retry->should_retry( 2, 3 ) === true, 'should_retry: 2 of 3 -> retry' );
$check( $retry->should_retry( 3, 3 ) === false, 'should_retry: 3 of 3 -> stop' );
$check( $retry->should_retry( 4, 3 ) === false, 'should_retry: beyond cap -> stop' );

// Cap of 1 = no retries at all (first failure is final).
$check( $retry->should_retry( 1, 1 ) === false, 'should_retry: cap 1 -> never retry' );

// Cap of 2 = exactly one retry.
$check( $retry->should_retry( 1, 2 ) === true, 'should_retry: 1 of 2 -> retry' );
$check( $retry->should_retry( 2, 2 ) === false, 'should_retry: 2 of 2 -> stop' );

// Defensive: failed_attempt < 1 treated as 1.
$check( $retry->should_retry( 0, 3 ) === true, 'should_retry: 0 normalized to 1 -> retry' );

// --- backoff_seconds: grows with attempt, then plateaus --------------------
$check( $retry->backoff_seconds( 1 ) === 60, 'backoff: attempt 1 -> 60s' );
$check( $retry->backoff_seconds( 2 ) === 300, 'backoff: attempt 2 -> 300s' );
$check( $retry->backoff_seconds( 3 ) === 900, 'backoff: attempt 3 -> 900s' );
$check( $retry->backoff_seconds( 4 ) === 1800, 'backoff: attempt 4 -> 1800s' );
$check( $retry->backoff_seconds( 9 ) === 3600, 'backoff: beyond schedule -> 3600s plateau' );
$check( $retry->backoff_seconds( 0 ) === 60, 'backoff: 0 normalized to attempt 1' );

// The retry_backoff filter can override the computed delay.
add_filter(
	'inklura/inklura-mail/retry_backoff',
	function ( $delay, $attempt ) {
		return 5;
	},
	10,
	2
);
$check( $retry->backoff_seconds( 1 ) === 5, 'backoff: retry_backoff filter overrides' );
// A filter returning <= 0 is floored to 1.
im_test_reset();
$plugin->flush_settings_cache();
add_filter(
	'inklura/inklura-mail/retry_backoff',
	function () {
		return 0;
	}
);
$check( $retry->backoff_seconds( 1 ) === 1, 'backoff: filtered <=0 floored to 1' );
im_test_reset();
$plugin->flush_settings_cache();

// --- max_attempts: default, setting, clamping ------------------------------
$check( $retry->max_attempts() === Retry::DEFAULT_MAX_ATTEMPTS, 'max_attempts: default applies' );

$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'max_attempts' => 5 );
$plugin->flush_settings_cache();
$check( $retry->max_attempts() === 5, 'max_attempts: setting applies' );

// 0/blank -> default.
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'max_attempts' => 0 );
$plugin->flush_settings_cache();
$check( $retry->max_attempts() === Retry::DEFAULT_MAX_ATTEMPTS, 'max_attempts: 0 -> default' );

// Above the ceiling clamps down.
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'max_attempts' => 999 );
$plugin->flush_settings_cache();
$check( $retry->max_attempts() === Retry::ATTEMPTS_CEILING, 'max_attempts: clamps to ceiling' );

// The max_attempts filter overrides.
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'max_attempts' => 3 );
$plugin->flush_settings_cache();
add_filter(
	'inklura/inklura-mail/max_attempts',
	function () {
		return 2;
	}
);
$check( $retry->max_attempts() === 2, 'max_attempts: filter overrides setting' );
// Filter returning < 1 is floored to 1.
im_test_reset();
$plugin->flush_settings_cache();
add_filter(
	'inklura/inklura-mail/max_attempts',
	function () {
		return -3;
	}
);
$check( $retry->max_attempts() === 1, 'max_attempts: filtered <1 floored to 1' );
im_test_reset();
$plugin->flush_settings_cache();

// --- end-to-end cap walk: simulate a permanently-failing endpoint ----------
// With cap 3, we should allow retries after attempts 1 and 2, then stop at 3.
$cap   = 3;
$tries = 0;
for ( $attempt = 1; $attempt <= 10; $attempt++ ) {
	$tries++;
	if ( ! $retry->should_retry( $attempt, $cap ) ) {
		break;
	}
}
$check( $tries === $cap, 'cap walk: stops after exactly max_attempts tries' );

echo $failures ? "\n$failures failure(s)\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
