<?php
/**
 * Erasure suppression markers.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * After a GDPR erasure only a one-way keyed hash of the normalised mobile is kept, so the number is never
 * added to campaigns again unless the same person gives a fresh explicit opt-in.
 */
class My_SMS_WC_Suppression {

	/**
	 * Suppression table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'my_sms_wc_suppression';
	}

	/**
	 * One-way keyed hash of a normalised mobile number.
	 *
	 * The key is the site's `auth` salt, so the hash cannot be reversed or matched without wp-config.php.
	 * Changing the salt invalidates existing markers.
	 *
	 * @param string $phone Normalised phone.
	 * @return string 64 hex characters.
	 */
	public static function hash( $phone ) {
		return hash_hmac( 'sha256', (string) $phone, wp_salt( 'auth' ) );
	}

	/**
	 * Whether a number was erased and has not opted in again since.
	 *
	 * @param string $phone Normalised phone.
	 * @return bool
	 */
	public static function is_suppressed( $phone ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE hash = %s', self::table(), self::hash( $phone ) ) ) > 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Store the marker for a number. Safe to call repeatedly.
	 *
	 * @param string $phone Normalised phone.
	 * @return void
	 */
	public static function suppress( $phone ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (hash, created_at) VALUES (%s, %s)', self::table(), self::hash( $phone ), gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Remove the marker after a fresh explicit opt-in by the customer.
	 *
	 * @param string $phone Normalised phone.
	 * @return void
	 */
	public static function clear( $phone ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'hash' => self::hash( $phone ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}
}
