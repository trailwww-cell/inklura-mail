<?php
/**
 * Uninstall cleanup: remove all options Inklura Mail creates.
 *
 * Runs only when the plugin is deleted via the WordPress admin (normal-plugin
 * install). For must-use installs, removal is handled out of band.
 *
 * @package Inklura\Mail
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$inklura_mail_options = array(
	'inklura_mail_settings',
	'inklura_mail_log',
);

if ( is_multisite() ) {
	// number => 0 = no limit, so large networks are fully cleaned.
	$inklura_mail_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $inklura_mail_site_ids as $inklura_mail_site_id ) {
		switch_to_blog( (int) $inklura_mail_site_id );
		foreach ( $inklura_mail_options as $inklura_mail_opt ) {
			delete_option( $inklura_mail_opt );
		}
		restore_current_blog();
	}
	// Network-wide settings (a site option, not per-blog).
	delete_site_option( 'inklura_mail_network_settings' );
	delete_site_transient( 'inklura_mail_update_manifest' );
} else {
	foreach ( $inklura_mail_options as $inklura_mail_opt ) {
		delete_option( $inklura_mail_opt );
	}
	delete_transient( 'inklura_mail_update_manifest' );
}
