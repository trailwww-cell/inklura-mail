<?php
/**
 * Unit tests for the Log module's pure logic: row building, status
 * normalization, the configurable cap (max_entries) + clamping, the search /
 * filter WHERE-clause builder, and the stats aggregation. WP-free — the
 * DB-touching methods (install/query/count/trim) need a live $wpdb and are
 * covered by integration, not here.
 *
 * Run: php tests/unit/LogRowTest.php
 *
 * @package Inklura\Mail
 */

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Plugin.php';
require __DIR__ . '/../../src/Log.php';

use Inklura\Mail\Plugin;
use Inklura\Mail\Log;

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
$log = new Log( $plugin );

// --- normalize_status ------------------------------------------------------
$check( $log->normalize_status( array( 'ok' => true ) ) === Log::STATUS_OK, 'normalize: ok:true -> ok' );
$check( $log->normalize_status( array( 'ok' => false ) ) === Log::STATUS_FAIL, 'normalize: ok:false -> fail' );
$check( $log->normalize_status( array() ) === Log::STATUS_FAIL, 'normalize: missing -> fail' );
$check( $log->normalize_status( array( 'status' => 'fallback' ) ) === Log::STATUS_FALLBACK, 'normalize: explicit fallback' );
$check( $log->normalize_status( array( 'status' => 'ok' ) ) === Log::STATUS_OK, 'normalize: explicit ok' );
// Invalid explicit status falls back to ok-boolean.
$check( $log->normalize_status( array( 'status' => 'bogus', 'ok' => true ) ) === Log::STATUS_OK, 'normalize: bogus status -> uses ok bool' );
// Explicit status takes precedence over the ok bool.
$check( $log->normalize_status( array( 'status' => 'fallback', 'ok' => true ) ) === Log::STATUS_FALLBACK, 'normalize: explicit status beats ok bool' );

// --- build_row -------------------------------------------------------------
$row = $log->build_row(
	array(
		'to'      => 'a@x.co, b@x.co',
		'subject' => 'Hello',
		'via'     => 'bext',
		'status'  => 'ok',
		'note'    => 'fine',
		'time'    => 1700000000,
	)
);
$check( $row['recipient'] === 'a@x.co, b@x.co', 'build_row: recipient mapped' );
$check( $row['subject'] === 'Hello', 'build_row: subject mapped' );
$check( $row['via'] === 'bext', 'build_row: via=bext preserved' );
$check( $row['status'] === Log::STATUS_OK, 'build_row: status mapped' );
$check( $row['note'] === 'fine', 'build_row: note mapped' );
$check( $row['created_at'] === 1700000000, 'build_row: time -> created_at' );
$check( $row['attempts'] === 1, 'build_row: attempts defaults to 1' );

// via normalizes to wp for anything that isn't 'bext'.
$row = $log->build_row( array( 'via' => 'smtp' ) );
$check( $row['via'] === 'wp', 'build_row: unknown via -> wp' );

// attempts clamps to >= 1.
$row = $log->build_row( array( 'attempts' => 0 ) );
$check( $row['attempts'] === 1, 'build_row: attempts<1 clamped to 1' );
$row = $log->build_row( array( 'attempts' => 4 ) );
$check( $row['attempts'] === 4, 'build_row: attempts passes through' );

// recipient/subject/note are truncated to 255 chars.
$long = str_repeat( 'x', 400 );
$row  = $log->build_row( array( 'to' => $long, 'subject' => $long, 'note' => $long ) );
$check( mb_strlen( $row['recipient'] ) === 255, 'build_row: recipient truncated to 255' );
$check( mb_strlen( $row['subject'] ) === 255, 'build_row: subject truncated to 255' );
$check( mb_strlen( $row['note'] ) === 255, 'build_row: note truncated to 255' );

// ok-bool path (no explicit status).
$row = $log->build_row( array( 'ok' => true, 'via' => 'wp' ) );
$check( $row['status'] === Log::STATUS_OK, 'build_row: ok bool -> ok status' );

// --- max_entries: default, setting, clamping -------------------------------
im_test_reset();
$plugin->flush_settings_cache();
$check( $log->max_entries() === Log::DEFAULT_MAX_ENTRIES, 'max_entries: default applies' );

$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'max_log_rows' => 100 );
$plugin->flush_settings_cache();
$check( $log->max_entries() === 100, 'max_entries: setting applies' );

// Below the floor clamps up.
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'max_log_rows' => 1 );
$plugin->flush_settings_cache();
$check( $log->max_entries() === Log::MIN_MAX_ENTRIES, 'max_entries: clamps up to MIN' );

// Above the ceiling clamps down.
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'max_log_rows' => 9999999 );
$plugin->flush_settings_cache();
$check( $log->max_entries() === Log::MAX_MAX_ENTRIES, 'max_entries: clamps down to MAX' );

// The log_max_entries filter overrides the setting.
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'max_log_rows' => 100 );
$plugin->flush_settings_cache();
add_filter(
	'inklura/inklura-mail/log_max_entries',
	function () {
		return 42;
	}
);
$check( $log->max_entries() === 42, 'max_entries: filter overrides setting' );
im_test_reset();
$plugin->flush_settings_cache();

// --- build_where: search / status / via ------------------------------------
$wb = $log->build_where( array() );
$check( $wb['where'] === '' && $wb['params'] === array(), 'build_where: no filters -> empty' );

$wb = $log->build_where( array( 'search' => 'bob@x.co' ) );
$check( strpos( $wb['where'], 'recipient LIKE' ) !== false && strpos( $wb['where'], 'subject LIKE' ) !== false, 'build_where: search hits recipient+subject' );
$check( $wb['params'] === array( '%bob@x.co%', '%bob@x.co%' ), 'build_where: search wraps in %...%' );

$wb = $log->build_where( array( 'status' => 'fallback' ) );
$check( $wb['where'] === 'WHERE status = %s' && $wb['params'] === array( 'fallback' ), 'build_where: status filter' );

// Invalid status is ignored.
$wb = $log->build_where( array( 'status' => 'nope' ) );
$check( $wb['where'] === '', 'build_where: invalid status ignored' );

$wb = $log->build_where( array( 'via' => 'bext' ) );
$check( $wb['where'] === 'WHERE via = %s' && $wb['params'] === array( 'bext' ), 'build_where: via filter' );

// Invalid via ignored.
$wb = $log->build_where( array( 'via' => 'smtp' ) );
$check( $wb['where'] === '', 'build_where: invalid via ignored' );

// Combined search + status + via -> three AND clauses, four params.
$wb = $log->build_where(
	array(
		'search' => 'x',
		'status' => 'ok',
		'via'    => 'wp',
	)
);
$check( substr_count( $wb['where'], ' AND ' ) === 2, 'build_where: combined -> two ANDs (three clauses)' );
$check( count( $wb['params'] ) === 4, 'build_where: combined -> four params' );

// LIKE wildcards in the search term are escaped (no wpdb -> addcslashes path).
$wb = $log->build_where( array( 'search' => '50%_off' ) );
$check( $wb['params'][0] === '%50\\%\\_off%', 'build_where: escapes LIKE wildcards in term' );

// --- summarize_status_counts ----------------------------------------------
$sum = $log->summarize_status_counts(
	array(
		array( 'status' => 'ok', 'c' => 5 ),
		array( 'status' => 'fail', 'c' => 2 ),
		array( 'status' => 'fallback', 'c' => 3 ),
	)
);
$check( $sum['ok'] === 5 && $sum['fail'] === 2 && $sum['fallback'] === 3, 'summarize: per-status counts' );
$check( $sum['total'] === 10, 'summarize: total = sum of all' );

// Unknown status still counts toward total but not a bucket.
$sum = $log->summarize_status_counts(
	array(
		array( 'status' => 'ok', 'c' => 1 ),
		array( 'status' => 'weird', 'c' => 4 ),
	)
);
$check( $sum['ok'] === 1 && $sum['fail'] === 0 && $sum['fallback'] === 0, 'summarize: unknown status not bucketed' );
$check( $sum['total'] === 5, 'summarize: total includes unknown' );

// Empty input -> all zero.
$sum = $log->summarize_status_counts( array() );
$check( $sum === array( 'ok' => 0, 'fail' => 0, 'fallback' => 0, 'total' => 0 ), 'summarize: empty -> zeros' );

echo $failures ? "\n$failures failure(s)\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
