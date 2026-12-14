<?php
/**
 * Public functions for other plugins and themes.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'my_sms_send' ) ) {
	/**
	 * Send a transactional message through the configured my-sms.gr account.
	 *
	 * Uses the token, sender name and channel from the plugin settings. Marketing
	 * messages cannot be sent with this function.
	 *
	 * @param string              $to      Recipient mobile number.
	 * @param string              $message Message text.
	 * @param array<string,mixed> $args    Optional: channel (sms, viber, viber_sms), sender_id (int), country (two letters), context (string).
	 * @return array<string,mixed>|WP_Error Array with status, to, message_id, channel, unconfirmed and code on success, WP_Error otherwise.
	 */
	function my_sms_send( $to, $message, $args = array() ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Public API name requested by the spec.
		if ( ! class_exists( 'My_SMS_WC_Public_API' ) ) {
			return new WP_Error( 'my_sms_unavailable', __( 'The my-sms.gr plugin is not loaded yet or WooCommerce is not active.', 'my-sms-gr' ) );
		}
		return My_SMS_WC_Public_API::send( $to, $message, $args );
	}
}
