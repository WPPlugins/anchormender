<?php
/**
 * Uninstall. Cron events, queued actions, locks and transients always go; tables,
 * options and meta survive only when "Keep data on uninstall" is on.
 *
 * @package Anchormender
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$anchormender_settings = get_option( 'anchormender_settings', array() );
$anchormender_keep     = ! empty( $anchormender_settings['keep_data'] );

foreach ( array( 'anchormender_audit_weekly', 'anchormender_index_batch', 'anchormender_index_single', 'anchormender_bulk_apply' ) as $anchormender_hook ) {
	wp_unschedule_hook( $anchormender_hook );
}
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'anchormender_index_batch', 'anchormender_index_single', 'anchormender_bulk_apply' ) as $anchormender_hook ) {
		as_unschedule_all_actions( $anchormender_hook );
	}
}
// The bundled Action Scheduler is not loaded during uninstall, so remove our rows directly when its tables exist.
$anchormender_as_actions = $wpdb->prefix . 'actionscheduler_actions';
$anchormender_as_logs    = $wpdb->prefix . 'actionscheduler_logs';
$anchormender_as_groups  = $wpdb->prefix . 'actionscheduler_groups';
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $anchormender_as_actions ) ) === $anchormender_as_actions ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$anchormender_action_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT action_id FROM %i WHERE hook IN (%s, %s, %s)', $anchormender_as_actions, 'anchormender_index_batch', 'anchormender_index_single', 'anchormender_bulk_apply' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( array_map( 'intval', (array) $anchormender_action_ids ) as $anchormender_action_id ) {
		$wpdb->delete( $anchormender_as_logs, array( 'action_id' => $anchormender_action_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $anchormender_as_actions, array( 'action_id' => $anchormender_action_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	$wpdb->delete( $anchormender_as_groups, array( 'slug' => 'anchormender' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

delete_option( 'anchormender_index_state' );
delete_option( 'anchormender_batch_lock' );
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'anchormender_bulk_lock_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_anchormender_' ) . '%', $wpdb->esc_like( '_transient_timeout_anchormender_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

if ( $anchormender_keep ) {
	return;
}

foreach ( array( 'docs', 'terms', 'postings', 'links', 'skips', 'bulk_jobs', 'ai_usage', 'keywords' ) as $anchormender_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'anchormender_' . $anchormender_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
foreach ( array( 'anchormender_settings', 'anchormender_db_version', 'anchormender_ai_key', 'anchormender_activated_at', 'anchormender_audit_results', 'anchormender_audit_last' ) as $anchormender_option ) {
	delete_option( $anchormender_option );
}
delete_metadata( 'user', 0, 'anchormender_dismissed_notices', '', true );
delete_metadata( 'post', 0, '_anchormender_no_link_to', '', true );
delete_metadata( 'post', 0, '_anchormender_never_suggest', '', true );
