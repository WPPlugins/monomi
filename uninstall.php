<?php
/**
 * Uninstall: delete all plugin data.
 *
 * @package MT8\Monomi
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'monomi_scores' );
delete_option( 'monomi_settings' );
delete_option( 'monomi_usage' );
delete_option( 'monomi_scoring' );
delete_option( 'monomi_jobs' );
delete_option( 'monomi_code_diff' );
delete_option( 'monomi_forum' );
wp_clear_scheduled_hook( 'monomi_auto_analyze' );
wp_clear_scheduled_hook( 'monomi_cleanup' );
wp_unschedule_hook( 'monomi_run_job' );

global $wpdb;
// Cached remote data and job locks (transients monomi_info_*, monomi_sums_*, monomi_tplv_*, monomi_feed_*, monomi_job_lock_*, monomi_corehooks_*).
foreach ( array( 'monomi_info_', 'monomi_sums_', 'monomi_tplv_', 'monomi_feed_', 'monomi_job_lock_', 'monomi_corehooks_' ) as $monomi_prefix ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_' . $monomi_prefix ) . '%',
			$wpdb->esc_like( '_transient_timeout_' . $monomi_prefix ) . '%'
		)
	);
}

// Temporary files of the code diff (zip, working state) in the temp directory.
foreach ( (array) glob( trailingslashit( get_temp_dir() ) . 'monomi-*.tmp' ) as $monomi_file ) {
	if ( is_string( $monomi_file ) && is_file( $monomi_file ) ) {
		wp_delete_file( $monomi_file );
	}
}
