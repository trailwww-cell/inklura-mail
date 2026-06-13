<?php
/**
 * Plugin Name:       Inklura Mail
 * Plugin URI:        https://github.com/webdesign29/inklura-mail
 * Description:        Route WordPress transactional email (wp_mail) through the bext managed email send service, with a mail log, a settings page, a "Send test email" button, and multisite support. Fails open to native wp_mail.
 * Version:           0.2.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            webdesign29
 * Author URI:        https://inklura.fr
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       inklura-mail
 *
 * This file carries a standard plugin header so the package works BOTH as a
 * normal activatable plugin AND as a must-use plugin (loaded via a loader).
 *
 * @package Inklura\Mail
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'INKLURA_MAIL_VERSION' ) ) {
	// Already loaded (e.g. present as both mu-plugin and normal plugin).
	return;
}

define( 'INKLURA_MAIL_VERSION', '0.2.0' );
define( 'INKLURA_MAIL_FILE', __FILE__ );
define( 'INKLURA_MAIL_DIR', __DIR__ );
// Must-use installs can't self-update through wp-admin; the Updater only
// registers for normal-plugin installs.
define( 'INKLURA_MAIL_IS_MU', false !== strpos( __DIR__, 'mu-plugins' ) );
define(
	'INKLURA_MAIL_URL',
	untrailingslashit(
		defined( 'WPMU_PLUGIN_URL' ) && false !== strpos( __DIR__, 'mu-plugins' )
			? rtrim( WPMU_PLUGIN_URL, '/' ) . '/' . basename( __DIR__ )
			: plugin_dir_url( __FILE__ )
	)
);

/**
 * Minimal PSR-4-ish autoloader for the Inklura\Mail namespace.
 * Inklura\Mail\Foo -> src/Foo.php
 */
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'Inklura\\Mail\\' ) ) {
			return;
		}
		$relative = substr( $class, strlen( 'Inklura\\Mail\\' ) );
		$relative = str_replace( '\\', '/', $relative );
		$path     = INKLURA_MAIL_DIR . '/src/' . $relative . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

// Activation: create the per-blog mail-log table (network-wide on multisite).
// Registered only for normal-plugin installs (must-use plugins don't activate).
if ( function_exists( 'register_activation_hook' ) && ! INKLURA_MAIL_IS_MU ) {
	register_activation_hook( __FILE__, '\Inklura\Mail\Plugin::on_activate' );
}

// New multisite blog → create its log table so the first send doesn't error.
if ( function_exists( 'add_action' ) ) {
	add_action( 'wp_initialize_site', '\Inklura\Mail\Plugin::on_new_site', 20 );
}

// Boot once WordPress core helpers are available.
\Inklura\Mail\Plugin::instance()->boot();
