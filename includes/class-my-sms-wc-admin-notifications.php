<?php
/**
 * Notifications to the shop owner.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * New order, cancelled order and stock alerts sent to configured numbers.
 */
class My_SMS_WC_Admin_Notifications {

	const HOOK           = 'my_sms_wc_send_admin_message';
	const NOTIFIED_META  = '_my_sms_wc_admin_notified';
	const CANCELLED_META = '_my_sms_wc_admin_cancel_notified';

	/**
	 * Notification events.
	 *
	 * @return array<string,string> Key => label.
	 */
	public static function events() {
		return array(
			'new_order' => array( 'label' => __( 'New order', 'my-sms-gr' ) ),
			'cancelled' => array( 'label' => __( 'Cancelled order', 'my-sms-gr' ) ),
			'low_stock' => array( 'label' => __( 'Low stock', 'my-sms-gr' ) ),
			'no_stock'  => array( 'label' => __( 'Out of stock', 'my-sms-gr' ) ),
		);
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );
		add_action( 'woocommerce_low_stock', array( __CLASS__, 'on_low_stock' ) );
		add_action( 'woocommerce_no_stock', array( __CLASS__, 'on_no_stock' ) );
		add_action( self::HOOK, array( __CLASS__, 'handle_send' ), 10, 4 );
	}

	/**
	 * Whether an event is enabled and has recipients.
	 *
	 * @param string $event Event key.
	 * @return bool
	 */
	private static function is_active( $event ) {
		$settings = My_SMS_WC_Settings::admin_settings();
		return ! empty( $settings['events'][ $event ]['enabled'] ) && ! empty( self::recipients() );
	}

	/**
	 * Configured recipients, normalised.
	 *
	 * @return string[]
	 */
	public static function recipients() {
		$settings = My_SMS_WC_Settings::admin_settings();
		$parsed   = My_SMS_WC_Phone::parse_list( $settings['recipients'] );
		return $parsed['valid'];
	}

	/**
	 * Order status change callback.
	 *
	 * @param int           $order_id Order id.
	 * @param string        $from     Previous status.
	 * @param string        $to       New status.
	 * @param WC_Order|null $order    Order.
	 * @return void
	 */
	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		$to = My_SMS_WC_Order_Notifications::normalize_status( $to );
		if ( ! in_array( $to, array( 'processing', 'on-hold', 'completed', 'cancelled' ), true ) ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( 'cancelled' === $to ) {
			if ( 'yes' === $order->get_meta( self::NOTIFIED_META ) && 'yes' !== $order->get_meta( self::CANCELLED_META ) && self::is_active( 'cancelled' ) ) {
				$order->update_meta_data( self::CANCELLED_META, 'yes' );
				$order->save_meta_data();
				self::queue( 'cancelled', (int) $order->get_id() );
			}
			return;
		}

		if ( 'yes' === $order->get_meta( self::NOTIFIED_META ) ) {
			return;
		}
		$order->update_meta_data( self::NOTIFIED_META, 'yes' );
		$order->save_meta_data();
		if ( self::is_active( 'new_order' ) ) {
			self::queue( 'new_order', (int) $order->get_id() );
		}
	}

	/**
	 * Low stock callback.
	 *
	 * @param WC_Product $product Product.
	 * @return void
	 */
	public static function on_low_stock( $product ) {
		self::stock_event( 'low_stock', $product );
	}

	/**
	 * Out of stock callback.
	 *
	 * @param WC_Product $product Product.
	 * @return void
	 */
	public static function on_no_stock( $product ) {
		self::stock_event( 'no_stock', $product );
	}

	/**
	 * Queue a stock alert once per product, level and day.
	 *
	 * @param string          $event   Event key.
	 * @param WC_Product|null $product Product.
	 * @return void
	 */
	private static function stock_event( $event, $product ) {
		if ( ! $product instanceof WC_Product || ! self::is_active( $event ) ) {
			return;
		}
		$key = 'my_sms_wc_' . $event . '_' . $product->get_id();
		if ( get_transient( $key ) ) {
			return;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		self::queue( $event, (int) $product->get_id() );
	}

	/**
	 * Queue one job per recipient.
	 *
	 * @param string $event     Event key.
	 * @param int    $object_id Order or product id.
	 * @return void
	 */
	private static function queue( $event, $object_id ) {
		foreach ( self::recipients() as $phone ) {
			My_SMS_WC_Order_Notifications::enqueue( self::HOOK, array( $event, $object_id, $phone, 1 ) );
		}
	}

	/**
	 * Build the variable values for an event.
	 *
	 * @param string $event     Event key.
	 * @param int    $object_id Order or product id.
	 * @return array<string,string>|null Null when the object is gone.
	 */
	public static function vars( $event, $object_id ) {
		$shop = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		if ( in_array( $event, array( 'low_stock', 'no_stock' ), true ) ) {
			$product = wc_get_product( $object_id );
			if ( ! $product ) {
				return null;
			}
			$name = $product->get_name();
			if ( $product->is_type( 'variation' ) ) {
				$name = wp_strip_all_tags( $product->get_formatted_name() );
			}
			return array(
				'product_name'   => $name,
				'stock_quantity' => (string) wc_stock_amount( $product->get_stock_quantity() ),
				'shop_name'      => $shop,
			);
		}
		$order = wc_get_order( $object_id );
		if ( ! $order ) {
			return null;
		}
		return array(
			'order_number' => $order->get_order_number(),
			'order_total'  => My_SMS_WC_Template::plain_price( $order->get_formatted_order_total() ),
			'full_name'    => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'order_status' => wc_get_order_status_name( $order->get_status() ),
			'shop_name'    => $shop,
		);
	}

	/**
	 * Action Scheduler job: send an admin message to one recipient.
	 *
	 * @param string $event     Event key.
	 * @param int    $object_id Order or product id.
	 * @param string $phone     Normalised recipient number.
	 * @param int    $attempt   Attempt number.
	 * @return void
	 */
	public static function handle_send( $event, $object_id, $phone, $attempt = 1 ) {
		$settings = My_SMS_WC_Settings::admin_settings();
		if ( empty( $settings['events'][ $event ]['enabled'] ) ) {
			return;
		}
		$vars = self::vars( $event, (int) $object_id );
		if ( null === $vars ) {
			return;
		}
		$text   = My_SMS_WC_Template::render( $settings['events'][ $event ]['message'], $vars );
		$viber  = My_SMS_WC_Template::render( $settings['events'][ $event ]['viber_message'], $vars );
		$sender = new My_SMS_WC_Sender();
		$result = $sender->send(
			$phone,
			$text,
			array(
				'attempt'    => (int) $attempt,
				'viber_text' => $viber,
			)
		);

		if ( $result->is_sent() ) {
			My_SMS_WC_Notices::clear_failures();
		}
		if ( $result->is_failed() ) {
			if ( $result->retryable && (int) $attempt < My_SMS_WC_Order_Notifications::MAX_ATTEMPTS ) {
				$delay = 'rate_limited' === $result->code ? max( 60, $result->retry_after ) : ( 1 === (int) $attempt ? 300 : 1800 );
				My_SMS_WC_Order_Notifications::schedule( $delay, self::HOOK, array( $event, (int) $object_id, $phone, (int) $attempt + 1 ) );
				return;
			}
			My_SMS_WC_Order_Notifications::flag_failure( $result );
		}

		if ( in_array( $event, array( 'new_order', 'cancelled' ), true ) ) {
			$order = wc_get_order( (int) $object_id );
			if ( $order ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: event name, 2: phone number, 3: outcome message. */
						__( 'my-sms: admin notification "%1$s" to %2$s: %3$s', 'my-sms-gr' ),
						self::events()[ $event ]['label'],
						$phone,
						$result->is_sent() ? __( 'sent', 'my-sms-gr' ) : $result->message
					),
					0,
					false
				);
			}
		}
	}
}
