<?php
/**
 * Shared WP-free test bootstrap: minimal stubs of the WordPress functions the
 * plugin touches, including a faithful action/filter registry (actions and
 * filters share one registry, exactly like WordPress).
 *
 * Tests set behavior via these globals:
 *   $GLOBALS['_im_opts']       option store (array)
 *   $GLOBALS['_im_netopts']    site-option store (array)
 *   $GLOBALS['_im_multisite']  bool
 *   $GLOBALS['_im_subdomain']  bool
 *   $GLOBALS['_im_home']       home_url base (string)
 *
 * @package Inklura\Mail
 */

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['_im_opts']      = array();
$GLOBALS['_im_netopts']   = array();
$GLOBALS['_im_filters']   = array();
$GLOBALS['_im_multisite'] = false;
$GLOBALS['_im_subdomain'] = false;
$GLOBALS['_im_home']      = 'https://example.test';

/** Reset all mutable test state between scenarios. */
function im_test_reset() {
	$GLOBALS['_im_opts']      = array();
	$GLOBALS['_im_netopts']   = array();
	$GLOBALS['_im_filters']   = array();
	$GLOBALS['_im_multisite'] = false;
	$GLOBALS['_im_subdomain'] = false;
	$GLOBALS['_im_home']      = 'https://example.test';
}

if ( ! function_exists( 'get_option' ) ) {
	// --- options ---
	function get_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['_im_opts'] ) ? $GLOBALS['_im_opts'][ $k ] : $d;
	}
	function update_option( $k, $v, $a = null ) {
		$GLOBALS['_im_opts'][ $k ] = $v;
		return true;
	}
	function add_option( $k, $v ) {
		$GLOBALS['_im_opts'][ $k ] = $v;
		return true;
	}
	function delete_option( $k ) {
		unset( $GLOBALS['_im_opts'][ $k ] );
		return true;
	}
	function get_site_option( $k, $d = false ) {
		return array_key_exists( $k, $GLOBALS['_im_netopts'] ) ? $GLOBALS['_im_netopts'][ $k ] : $d;
	}
	function update_site_option( $k, $v ) {
		$GLOBALS['_im_netopts'][ $k ] = $v;
		return true;
	}
	function delete_site_option( $k ) {
		unset( $GLOBALS['_im_netopts'][ $k ] );
		return true;
	}

	// --- hooks (actions + filters share ONE registry, like WordPress) ---
	function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['_im_filters'][ $tag ][] = array(
			'cb'   => $cb,
			'args' => (int) $args,
		);
		return true;
	}
	function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
		return add_filter( $tag, $cb, $prio, $args );
	}
	function do_action( $tag, ...$a ) {
		if ( empty( $GLOBALS['_im_filters'][ $tag ] ) ) {
			return;
		}
		foreach ( $GLOBALS['_im_filters'][ $tag ] as $h ) {
			call_user_func_array( $h['cb'], array_slice( $a, 0, $h['args'] ) );
		}
	}
	function apply_filters( $tag, $value, ...$a ) {
		if ( empty( $GLOBALS['_im_filters'][ $tag ] ) ) {
			return $value;
		}
		foreach ( $GLOBALS['_im_filters'][ $tag ] as $h ) {
			$all   = array_merge( array( $value ), $a );
			$value = call_user_func_array( $h['cb'], array_slice( $all, 0, $h['args'] ) );
		}
		return $value;
	}

	// --- environment / url ---
	function is_multisite() {
		return ! empty( $GLOBALS['_im_multisite'] );
	}
	function is_subdomain_install() {
		return ! empty( $GLOBALS['_im_subdomain'] );
	}
	function is_super_admin( $id = null ) {
		return true;
	}
	function home_url( $p = '/' ) {
		return rtrim( $GLOBALS['_im_home'], '/' ) . $p;
	}
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}

	// --- sanitization / strings ---
	function untrailingslashit( $s ) {
		return rtrim( (string) $s, '/' );
	}
	function trailingslashit( $s ) {
		return rtrim( (string) $s, '/' ) . '/';
	}
	function wp_unslash( $v ) {
		return $v;
	}
	function sanitize_text_field( $s ) {
		return trim( preg_replace( '/[\r\n\t]+/', ' ', (string) $s ) );
	}
	function sanitize_email( $s ) {
		return trim( (string) $s );
	}
	function is_email( $s ) {
		$s = (string) $s;
		return false !== filter_var( $s, FILTER_VALIDATE_EMAIL ) ? $s : false;
	}
	function esc_url_raw( $s ) {
		return trim( (string) $s );
	}
	function wp_json_encode( $v ) {
		return json_encode( $v );
	}

	// --- misc helpers used by the Mailer / Log / Retry ---
	function wp_strip_all_tags( $s, $remove_breaks = false ) {
		$s = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $s );
		$s = strip_tags( $s );
		if ( $remove_breaks ) {
			$s = preg_replace( '/[\r\n\t ]+/', ' ', $s );
		}
		return trim( $s );
	}
	function is_wp_error( $thing ) {
		return ( $thing instanceof WP_Error );
	}
	function wp_rand( $min = 0, $max = 0 ) {
		return random_int( (int) $min, (int) $max );
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	/** Minimal WP_Error stub: just enough for is_wp_error() + message. */
	class WP_Error {
		/** @var string */
		private $message;
		public function __construct( $code = '', $message = '' ) {
			$this->message = (string) $message;
		}
		public function get_error_message() {
			return $this->message;
		}
	}
}
