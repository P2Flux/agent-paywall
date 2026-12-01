<?php
/**
 * Remove everything the plugin stored. Payments already made stay on the chain.
 *
 * @package P2Flux_Agent_Paywall
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

delete_option( 'p2flux_ap_settings' );
delete_option( 'p2flux_ap_db_version' );
delete_option( 'p2flux_ap_pass_key' );
delete_post_meta_by_key( '_p2flux_ap_price' );
// The rule for paid files in the uploads folder.
if ( is_file( wp_upload_dir()['basedir'] . '/.htaccess' ) ) {
	require_once ABSPATH . 'wp-admin/includes/misc.php';
	insert_with_markers( wp_upload_dir()['basedir'] . '/.htaccess', 'P2Flux Agent Paywall', array() );
}
// The rule that lets AI agents skip the page cache, in the site's .htaccess.
require_once __DIR__ . '/includes/class-p2flux-ap-detector.php';
require_once __DIR__ . '/includes/class-p2flux-ap-cache.php';
P2Flux_AP_Cache::sync( true );
wp_clear_scheduled_hook( 'p2flux_ap_prune' );
wp_clear_scheduled_hook( 'p2flux_ap_refresh_listing' );
// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'p2flux_ap_payments' ) );
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_p2flux_ap_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_p2flux_ap_' ) . '%'
	)
);
// phpcs:enable
