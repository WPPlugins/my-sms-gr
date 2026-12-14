<?php
/**
 * Uninstall cleanup.
 *
 * Runs only when the merchant enabled "Delete all plugin data" in the settings.
 * Single-site installs only; order notes and order meta are left untouched.
 *
 * @package My_SMS_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$my_sms_wc_settings = get_option( 'my_sms_wc_settings', array() );

if ( is_array( $my_sms_wc_settings ) && isset( $my_sms_wc_settings['delete_data'] ) && 'yes' === $my_sms_wc_settings['delete_data'] ) {
	global $wpdb;

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( array( 'my_sms_wc_send_order_message', 'my_sms_wc_send_admin_message', 'my_sms_wc_send_customer_note', 'my_sms_wc_send_welcome_message', 'my_sms_wc_build_audience', 'my_sms_wc_bulk_batch', 'my_sms_wc_campaign_batch', 'my_sms_wc_check_balance', 'my_sms_wc_outbox_run', 'my_sms_wc_outbox_prune', 'my_sms_wc_segments_sync', 'my_sms_wc_segments_step', 'my_sms_wc_abandoned_scan', 'my_sms_wc_backfill' ) as $my_sms_wc_hook ) {
			as_unschedule_all_actions( $my_sms_wc_hook, array(), 'my-sms-woocommerce' );
		}
	} else {
		$wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s WHERE status = %s AND `group_id` IN (SELECT group_id FROM %i WHERE slug = %s)', $wpdb->prefix . 'actionscheduler_actions', 'canceled', 'pending', $wpdb->prefix . 'actionscheduler_groups', 'my-sms-woocommerce' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- WooCommerce is inactive at uninstall; cancel this plugin's pending jobs directly.
		$wpdb->suppress_errors( false );
	}

	$my_sms_wc_like = $wpdb->esc_like( 'my_sms_wc_' ) . '%';
	$my_sms_wc_all  = $wpdb->esc_like( '_transient_my_sms_wc_' ) . '%';
	$my_sms_wc_time = $wpdb->esc_like( '_transient_timeout_my_sms_wc_' ) . '%';
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $my_sms_wc_like, $my_sms_wc_all, $my_sms_wc_time ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup of this plugin's own options and transients.

	$wpdb->delete( $wpdb->usermeta, array( 'meta_key' => '_my_sms_wc_cart_touch' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-off cleanup.

	foreach ( array( 'my_sms_wc_campaign_recipients', 'my_sms_wc_campaigns', 'my_sms_wc_bulk_runs', 'my_sms_wc_consent', 'my_sms_wc_suppression', 'my_sms_wc_outbox', 'my_sms_wc_abandoned' ) as $my_sms_wc_table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $my_sms_wc_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own tables; names are fixed strings.
	}
}
