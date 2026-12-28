<?php
/**
 * Uninstall: always removes saved credentials and settings. Sync tables (submission
 * snapshots, logs, purge history) are removed only if FSC_REMOVE_DATA_ON_UNINSTALL is
 * true in wp-config.php. Form plugin entries are never touched.
 *
 * @package FormSyncCore
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'fsc_credentials' );
delete_option( 'fsc_settings' );
delete_option( 'fsc_forms' );
delete_option( 'fsc_divi_forms' );
delete_option( 'fsc_backfill_job' );
delete_option( 'fsc_licence' );
delete_transient( 'fsc_gs_token' );
delete_site_transient( 'fsc_update_info' );
wp_clear_scheduled_hook( 'fsc_licence_check' );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'fsc_run_chain', 'fsc_purge_batch', 'fsc_sweep', 'fsc_backfill_batch' ) as $hook ) {
		as_unschedule_all_actions( $hook );
	}
}
foreach ( array( 'fsc_run_chain', 'fsc_purge_batch', 'fsc_sweep', 'fsc_backfill_batch' ) as $hook ) {
	wp_unschedule_hook( $hook );
}

if ( defined( 'FSC_REMOVE_DATA_ON_UNINSTALL' ) && FSC_REMOVE_DATA_ON_UNINSTALL ) {
	global $wpdb;
	foreach ( array( 'submissions', 'dest_status', 'log', 'purges' ) as $t ) {
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}fsc_{$t}" ); // phpcs:ignore WordPress.DB
	}
	require_once __DIR__ . '/includes/class-fsc-crypto.php';
	FSC_Crypto::forget(); // Kept with the tables, because it also opens the submissions in them.
	delete_option( 'fsc_db_version' );
	delete_option( 'fsc_installed_at' );
}
