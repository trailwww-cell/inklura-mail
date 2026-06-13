<?php
/**
 * Uninstall cleanup: remove everything Inklura Mail creates — options, the
 * per-blog mail-log table, the DB-version marker, and any scheduled retry cron.
 *
 * Runs only when the plugin is deleted via the WordPress admin (normal-plugin
 * install). For must-use installs, removal is handled out of band.
 *
 * @package Inklura\Mail
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove all per-blog artifacts for the CURRENT blog: options, the log table,
 * and any scheduled retry events.
 */
function inklura_mail_uninstall_blog() {
	global $wpdb;

	$options = array(
		'inklura_mail_settings',
		'inklura_mail_log',          // Legacy option-backed log (v0.1.0).
		'inklura_mail_db_version',
	);
	foreach ( $options as $opt ) {
		delete_option( $opt );
	}

	// Drop the per-blog custom log table.
	$table = $wpdb->prefix . 'inklura_mail_log';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );

	// Clear any pending retry cron events for this blog.
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( 'inklura_mail_retry' );
	}
}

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
		inklura_mail_uninstall_blog();
		restore_current_blog();
	}
	// Network-wide settings (a site option, not per-blog).
	delete_site_option( 'inklura_mail_network_settings' );
	delete_site_transient( 'inklura_mail_update_manifest' );
} else {
	inklura_mail_uninstall_blog();
	delete_transient( 'inklura_mail_update_manifest' );
}
