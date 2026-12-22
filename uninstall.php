<?php
/**
 * Removes Altly's settings, table and schedule. Alt text is content and stays.
 *
 * @package Altly
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Clean up the current site.
 */
function altly_uninstall_site() {
	global $wpdb;
	foreach ( array( 'altly_license_key', 'altly_default_mode', 'altly_auto_generate', 'altly_state', 'altly_data_version', 'altly_cron_late' ) as $altly_option ) {
		delete_option( $altly_option );
	}
	wp_clear_scheduled_hook( 'altly_sync_results_cron' );
	wp_clear_scheduled_hook( 'altly_run_queue' );
	// phpcs:ignore WordPress.DB -- the plugin's own table.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}altly_queue" );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $altly_site_id ) {
		switch_to_blog( $altly_site_id );
		altly_uninstall_site();
		restore_current_blog();
	}
} else {
	altly_uninstall_site();
}
