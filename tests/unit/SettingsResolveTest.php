<?php
/**
 * Unit tests for Plugin settings resolution (single-site + multisite layering)
 * and the X-Bext-App-Id derivation (host / host-path disambiguation).
 *
 * Run: php tests/unit/SettingsResolveTest.php
 *
 * @package Inklura\Mail
 */

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Plugin.php';

use Inklura\Mail\Plugin;

$failures = 0;
$check    = function ( $cond, $label ) use ( &$failures ) {
	echo ( $cond ? '  ok   ' : '  FAIL ' ) . $label . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

$p = Plugin::instance();

$set_site = function ( array $s ) use ( $p ) {
	$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = $s;
	$p->flush_settings_cache();
};

// --- single-site resolution: site > default ---
im_test_reset();
$set_site( array() );
$check( $p->resolved( 'enabled', 'def' ) === 'def', 'single-site: falls back to default' );
$check( $p->routing_enabled() === false, 'single-site: routing off by default' );
$check( $p->logging_enabled() === true, 'single-site: logging on by default' );

$set_site( array( 'enabled' => 1 ) );
$check( $p->routing_enabled() === true, 'single-site: routing enabled via setting' );

$set_site( array( 'log_enabled' => 0 ) );
$check( $p->logging_enabled() === false, 'single-site: logging disabled via setting' );

// --- multisite layering: network(enforced) > site > network(default) > default ---
im_test_reset();
$GLOBALS['_im_multisite'] = true;

// network default used when site has nothing.
$GLOBALS['_im_netopts'][ Plugin::NETWORK_OPTION ] = array( 'enabled' => 1 );
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ]   = array();
$p->flush_settings_cache();
$check( $p->routing_enabled() === true, 'multisite: network default applies when site unset' );

// site overrides network default (not enforced).
$GLOBALS['_im_netopts'][ Plugin::NETWORK_OPTION ] = array( 'enabled' => 1 );
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ]   = array( 'enabled' => 0 );
$p->flush_settings_cache();
$check( $p->routing_enabled() === false, 'multisite: site overrides non-enforced network default' );

// enforced network value wins over site.
$GLOBALS['_im_netopts'][ Plugin::NETWORK_OPTION ] = array(
	'_enforce' => 1,
	'enabled'  => 1,
);
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'enabled' => 0 );
$p->flush_settings_cache();
$check( $p->network_enforced() === true, 'multisite: enforce flag detected' );
$check( $p->routing_enabled() === true, 'multisite: enforced network value overrides site' );

// --- app_id: single-site = host ---
im_test_reset();
$GLOBALS['_im_home'] = 'https://shop.example.test';
$p->flush_settings_cache();
$check( $p->app_id() === 'shop.example.test', 'app_id: single-site = host' );

// explicit override wins.
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'app_id' => 'custom-app' );
$p->flush_settings_cache();
$check( $p->app_id() === 'custom-app', 'app_id: setting override wins' );

// subdirectory multisite -> host-path.
im_test_reset();
$GLOBALS['_im_multisite'] = true;
$GLOBALS['_im_subdomain'] = false;
$GLOBALS['_im_home']      = 'https://example.test/blog';
$p->flush_settings_cache();
$check( $p->app_id() === 'example.test-blog', 'app_id: subdirectory multisite -> host-path' );

// nested subdirectory.
$GLOBALS['_im_home'] = 'https://example.test/team/eu';
$p->flush_settings_cache();
$check( $p->app_id() === 'example.test-team-eu', 'app_id: nested subdir -> host-path with dashes' );

// subdomain multisite -> just host (unique already).
im_test_reset();
$GLOBALS['_im_multisite'] = true;
$GLOBALS['_im_subdomain'] = true;
$GLOBALS['_im_home']      = 'https://sub.example.test';
$p->flush_settings_cache();
$check( $p->app_id() === 'sub.example.test', 'app_id: subdomain multisite -> host only' );

// --- endpoint_base default ---
im_test_reset();
$p->flush_settings_cache();
$check( $p->endpoint_base() === 'http://127.0.0.1', 'endpoint_base: loopback default' );

echo $failures ? "\n$failures failure(s)\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
