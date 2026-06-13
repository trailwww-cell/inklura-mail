<?php
/**
 * Unit tests for the Mailer's v0.2.0 features: content-type detection (incl. the
 * wp_mail_content_type filter), HTML→text derivation + multipart, the default
 * Reply-To, and the transient-vs-permanent failure decision. WP-free.
 *
 * Run: php tests/unit/MailerMultipartTest.php
 *
 * @package Inklura\Mail
 */

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Plugin.php';
require __DIR__ . '/../../src/Mailer.php';

use Inklura\Mail\Plugin;
use Inklura\Mail\Mailer;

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
$mailer = new Mailer( $plugin );

// --- content_type(): header > wp_mail_content_type filter > default ---------
$check( $mailer->content_type( array() ) === 'text/plain', 'content_type: default is text/plain' );
$check(
	$mailer->content_type( array( 'content-type' => 'text/html; charset=UTF-8' ) ) === 'text/html',
	'content_type: header parsed + charset stripped'
);
$check(
	$mailer->content_type( array( 'content-type' => 'TEXT/HTML' ) ) === 'text/html',
	'content_type: lowercased'
);

// wp_mail_content_type filter is consulted when no header is present.
add_filter(
	'wp_mail_content_type',
	function () {
		return 'text/html';
	}
);
$check( $mailer->content_type( array() ) === 'text/html', 'content_type: honors wp_mail_content_type filter' );
// Explicit header still wins over the filter.
$check(
	$mailer->content_type( array( 'content-type' => 'text/plain' ) ) === 'text/plain',
	'content_type: explicit header beats filter'
);
im_test_reset();
$plugin->flush_settings_cache();

// --- is_html_type ----------------------------------------------------------
$check( $mailer->is_html_type( 'text/html' ) === true, 'is_html_type: text/html -> true' );
$check( $mailer->is_html_type( 'text/plain' ) === false, 'is_html_type: text/plain -> false' );

// --- html_to_text ----------------------------------------------------------
$check( $mailer->html_to_text( '' ) === '', 'html_to_text: empty -> empty' );
$check( $mailer->html_to_text( '<b>Hello</b>' ) === 'Hello', 'html_to_text: strips inline tags' );

$html = '<p>Line one</p><p>Line two</p>';
$check( $mailer->html_to_text( $html ) === "Line one\nLine two", 'html_to_text: <p> -> newlines' );

$check(
	$mailer->html_to_text( 'A<br>B' ) === "A\nB",
	'html_to_text: <br> -> newline'
);

$check(
	$mailer->html_to_text( '<ul><li>one</li><li>two</li></ul>' ) === "- one\n- two",
	'html_to_text: list items -> dashes'
);

// Scripts/styles dropped entirely.
$check(
	$mailer->html_to_text( '<style>.x{}</style><p>Body</p><script>alert(1)</script>' ) === 'Body',
	'html_to_text: drops <script>/<style> content'
);

// Entities decoded.
$check(
	$mailer->html_to_text( '<p>Caf&eacute; &amp; tea</p>' ) === 'Café & tea',
	'html_to_text: decodes entities'
);

// Excessive blank lines collapsed.
$check(
	$mailer->html_to_text( '<p>a</p><p></p><p></p><p>b</p>' ) === "a\n\nb",
	'html_to_text: collapses >2 blank lines'
);

// --- multipart: HTML body yields html + a derived text alternative ---------
$p = $mailer->build_payload(
	array(
		'to'      => 'a@x.co',
		'subject' => 'Hi',
		'message' => '<p>Hello <b>world</b></p>',
		'headers' => 'Content-Type: text/html',
	)
);
$check( isset( $p['html'] ) && $p['html'] === '<p>Hello <b>world</b></p>', 'multipart: html preserved verbatim' );
$check( isset( $p['text'] ) && $p['text'] === 'Hello world', 'multipart: text alternative derived' );

// The text_alternative filter can override the derived text.
add_filter(
	'inklura/inklura-mail/text_alternative',
	function ( $text, $html ) {
		return 'CUSTOM';
	},
	10,
	2
);
$p = $mailer->build_payload(
	array(
		'to'      => 'a@x.co',
		'message' => '<p>x</p>',
		'headers' => 'Content-Type: text/html',
	)
);
$check( isset( $p['text'] ) && $p['text'] === 'CUSTOM', 'multipart: text_alternative filter overrides' );

// Filtering the alternative to empty drops the text key (html-only).
im_test_reset();
$plugin->flush_settings_cache();
add_filter(
	'inklura/inklura-mail/text_alternative',
	function () {
		return '';
	}
);
$p = $mailer->build_payload(
	array(
		'to'      => 'a@x.co',
		'message' => '<p>x</p>',
		'headers' => 'Content-Type: text/html',
	)
);
$check( isset( $p['html'] ) && ! isset( $p['text'] ), 'multipart: empty text alternative -> html only' );
im_test_reset();
$plugin->flush_settings_cache();

// --- wp_mail_content_type filter drives build_payload (block-editor case) ---
add_filter(
	'wp_mail_content_type',
	function () {
		return 'text/html';
	}
);
$p = $mailer->build_payload(
	array(
		'to'      => 'a@x.co',
		'message' => '<p>Filtered HTML</p>',
	)
);
$check( isset( $p['html'] ), 'build_payload: wp_mail_content_type filter forces html' );
$check( isset( $p['text'] ) && $p['text'] === 'Filtered HTML', 'build_payload: derived text when filter forces html' );
im_test_reset();
$plugin->flush_settings_cache();

// --- default Reply-To: setting applied when no Reply-To header -------------
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'reply_to' => 'support@example.test' );
$plugin->flush_settings_cache();
$p = $mailer->build_payload( array( 'to' => 'a@x.co' ) );
$check( ( isset( $p['reply_to'] ) ? $p['reply_to'] : '' ) === 'support@example.test', 'reply_to: configured default applied' );

// Reply-To header still wins over the configured default.
$p = $mailer->build_payload(
	array(
		'to'      => 'a@x.co',
		'headers' => array( 'Reply-To: header@example.test' ),
	)
);
$check( ( isset( $p['reply_to'] ) ? $p['reply_to'] : '' ) === 'header@example.test', 'reply_to: header overrides default' );
im_test_reset();
$plugin->flush_settings_cache();

// No reply_to header + no setting -> no reply_to key.
$p = $mailer->build_payload( array( 'to' => 'a@x.co' ) );
$check( ! isset( $p['reply_to'] ), 'reply_to: omitted when unset' );

// --- is_transient_failure --------------------------------------------------
$check( $mailer->is_transient_failure( new WP_Error( 'http', 'boom' ) ) === true, 'transient: WP_Error -> true' );
$check( $mailer->is_transient_failure( array( 'code' => 0, 'body' => '' ) ) === true, 'transient: code 0 -> true' );
$check( $mailer->is_transient_failure( array( 'code' => 500, 'body' => '' ) ) === true, 'transient: 500 -> true' );
$check( $mailer->is_transient_failure( array( 'code' => 503, 'body' => '' ) ) === true, 'transient: 503 -> true' );
$check( $mailer->is_transient_failure( array( 'code' => 429, 'body' => '' ) ) === true, 'transient: 429 -> true' );
$check( $mailer->is_transient_failure( array( 'code' => 408, 'body' => '' ) ) === true, 'transient: 408 -> true' );
$check( $mailer->is_transient_failure( array( 'code' => 400, 'body' => '' ) ) === false, 'permanent: 400 -> false' );
$check( $mailer->is_transient_failure( array( 'code' => 401, 'body' => '' ) ) === false, 'permanent: 401 -> false' );
$check( $mailer->is_transient_failure( array( 'code' => 404, 'body' => '' ) ) === false, 'permanent: 404 -> false' );
// 200 with ok:false is a real bext rejection (e.g. no SMTP) -> permanent.
$check( $mailer->is_transient_failure( array( 'code' => 200, 'body' => '{"ok":false}' ) ) === false, 'permanent: 200/ok:false -> false' );
$check( $mailer->is_transient_failure( 'garbage' ) === false, 'permanent: non-array -> false' );

echo $failures ? "\n$failures failure(s)\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
