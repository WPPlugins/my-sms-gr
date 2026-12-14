<?php
/**
 * Message templates and variables.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders {variable} placeholders and provides default texts.
 */
class My_SMS_WC_Template {

	/**
	 * Replace {variables} in a template. Unknown variables become empty.
	 *
	 * @param string               $template Template text.
	 * @param array<string,string> $vars     Variable values keyed by name.
	 * @return string
	 */
	public static function render( $template, array $vars ) {
		$text = preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( $matches ) use ( $vars ) {
				return isset( $vars[ $matches[1] ] ) ? (string) $vars[ $matches[1] ] : '';
			},
			(string) $template
		);
		$text = preg_replace( '/[ \t]{2,}/', ' ', (string) $text );
		return trim( (string) $text );
	}

	/**
	 * List variables used in a template that are not in the allowed set.
	 *
	 * @param string   $template Template text.
	 * @param string[] $allowed  Allowed variable names.
	 * @return string[]
	 */
	public static function unknown_variables( $template, array $allowed ) {
		preg_match_all( '/\{([a-z_]+)\}/', (string) $template, $matches );
		return array_values( array_diff( array_unique( $matches[1] ), $allowed ) );
	}

	/**
	 * Variables available for order messages.
	 *
	 * @return array<string,string> Name => label.
	 */
	public static function order_variables() {
		return array(
			'first_name'      => __( 'Billing first name', 'my-sms-gr' ),
			'last_name'       => __( 'Billing last name', 'my-sms-gr' ),
			'full_name'       => __( 'Billing full name', 'my-sms-gr' ),
			'order_number'    => __( 'Order number', 'my-sms-gr' ),
			'order_id'        => __( 'Order ID', 'my-sms-gr' ),
			'order_total'     => __( 'Order total', 'my-sms-gr' ),
			'order_status'    => __( 'Order status', 'my-sms-gr' ),
			'order_date'      => __( 'Order date', 'my-sms-gr' ),
			'order_items'     => __( 'Ordered items', 'my-sms-gr' ),
			'payment_method'  => __( 'Payment method', 'my-sms-gr' ),
			'shipping_method' => __( 'Shipping method', 'my-sms-gr' ),
			'tracking_number' => __( 'Tracking number', 'my-sms-gr' ),
			'tracking_url'    => __( 'Tracking link', 'my-sms-gr' ),
			'shop_name'       => __( 'Shop name', 'my-sms-gr' ),
			'shop_url'        => __( 'Shop URL', 'my-sms-gr' ),
			'billing_phone'   => __( 'Billing phone', 'my-sms-gr' ),
			'order_view_url'  => __( 'Order link', 'my-sms-gr' ),
		);
	}

	/**
	 * Variables available for the customer note message.
	 *
	 * @return array<string,string> Name => label.
	 */
	public static function customer_note_variables() {
		return array_merge(
			array( 'note' => __( 'Note text', 'my-sms-gr' ) ),
			self::order_variables()
		);
	}

	/**
	 * Variables available for the welcome message.
	 *
	 * @return array<string,string> Name => label.
	 */
	public static function welcome_variables() {
		return array(
			'first_name' => __( 'First name', 'my-sms-gr' ),
			'last_name'  => __( 'Last name', 'my-sms-gr' ),
			'shop_name'  => __( 'Shop name', 'my-sms-gr' ),
			'shop_url'   => __( 'Shop URL', 'my-sms-gr' ),
		);
	}

	/**
	 * Variables available for campaigns.
	 *
	 * @return array<string,string>
	 */
	public static function campaign_variables() {
		return array(
			'first_name' => __( 'First name', 'my-sms-gr' ),
			'last_name'  => __( 'Last name', 'my-sms-gr' ),
			'shop_name'  => __( 'Shop name', 'my-sms-gr' ),
		);
	}

	/**
	 * Variables available for admin notifications.
	 *
	 * @param string $event Event key.
	 * @return array<string,string>
	 */
	public static function admin_variables( $event ) {
		if ( in_array( $event, array( 'low_stock', 'no_stock' ), true ) ) {
			return array(
				'product_name'   => __( 'Product name', 'my-sms-gr' ),
				'stock_quantity' => __( 'Stock quantity', 'my-sms-gr' ),
				'shop_name'      => __( 'Shop name', 'my-sms-gr' ),
			);
		}
		return array(
			'order_number' => __( 'Order number', 'my-sms-gr' ),
			'order_total'  => __( 'Order total', 'my-sms-gr' ),
			'full_name'    => __( 'Billing full name', 'my-sms-gr' ),
			'order_status' => __( 'Order status', 'my-sms-gr' ),
			'shop_name'    => __( 'Shop name', 'my-sms-gr' ),
		);
	}

	/**
	 * Build the variable values for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string,string>
	 */
	public static function order_vars( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = $item->get_name();
		}
		$items_text = implode( ', ', $items );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $items_text ) > 100 ) {
			$items_text = mb_substr( $items_text, 0, 97 ) . '...';
		}

		$date = $order->get_date_created();
		$vars = array(
			'first_name'      => $order->get_billing_first_name(),
			'last_name'       => $order->get_billing_last_name(),
			'full_name'       => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'order_number'    => $order->get_order_number(),
			'order_id'        => (string) $order->get_id(),
			'order_total'     => self::plain_price( $order->get_formatted_order_total() ),
			'order_status'    => wc_get_order_status_name( $order->get_status() ),
			'order_date'      => $date ? wc_format_datetime( $date ) : '',
			'order_items'     => $items_text,
			'payment_method'  => $order->get_payment_method_title(),
			'shipping_method' => $order->get_shipping_method(),
			'tracking_number' => '',
			'tracking_url'    => '',
			'shop_name'       => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'shop_url'        => home_url( '/' ),
			'billing_phone'   => $order->get_billing_phone(),
			'order_view_url'  => $order->get_view_order_url(),
		);

		$tracking                = self::tracking( $order );
		$vars['tracking_number'] = $tracking['number'];
		$vars['tracking_url']    = $tracking['url'];

		/**
		 * Filters the variables available to order message templates.
		 *
		 * @param array    $vars  Variable values.
		 * @param WC_Order $order Order.
		 */
		return apply_filters( 'my_sms_wc_order_vars', $vars, $order );
	}

	/**
	 * Resolve tracking number and link for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return array{number:string,url:string}
	 */
	public static function tracking( $order ) {
		$number = '';
		$url    = '';
		$keys   = array_filter( array( (string) My_SMS_WC_Settings::get( 'tracking_meta_key' ), '_tracking_number', 'tracking_number' ) );
		foreach ( $keys as $key ) {
			$values = $order->get_meta( $key );
			$values = is_array( $values ) ? $values : array( $values );
			foreach ( $values as $value ) {
				if ( ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) && '' !== trim( (string) $value ) ) {
					$number = trim( (string) $value );
					break 2;
				}
			}
		}
		if ( '' === $number ) {
			$items = $order->get_meta( '_wc_shipment_tracking_items' );
			if ( is_array( $items ) && ! empty( $items[0] ) && is_array( $items[0] ) ) {
				$number = isset( $items[0]['tracking_number'] ) ? (string) $items[0]['tracking_number'] : '';
				$url    = isset( $items[0]['formatted_tracking_link'] ) ? (string) $items[0]['formatted_tracking_link'] : '';
			}
		}

		/**
		 * Filters the tracking number and link for an order.
		 *
		 * @param array    $tracking Array with number and url keys.
		 * @param WC_Order $order    Order.
		 */
		$tracking = apply_filters(
			'my_sms_wc_tracking',
			array(
				'number' => $number,
				'url'    => $url,
			),
			$order
		);
		return array(
			'number' => isset( $tracking['number'] ) ? (string) $tracking['number'] : '',
			'url'    => isset( $tracking['url'] ) ? (string) $tracking['url'] : '',
		);
	}

	/**
	 * Convert a formatted price to plain text.
	 *
	 * @param string $html Price HTML.
	 * @return string
	 */
	public static function plain_price( $html ) {
		$text = wp_strip_all_tags( html_entity_decode( (string) $html, ENT_QUOTES, 'UTF-8' ) );
		return trim( str_replace( "\xC2\xA0", ' ', $text ) );
	}

	/**
	 * Default customer message for an order status.
	 *
	 * @param string $status Status slug without the wc- prefix.
	 * @return string
	 */
	public static function default_message( $status ) {
		switch ( $status ) {
			case 'processing':
				return __( 'Hello {first_name}, we received your order #{order_number} ({order_total}) and it is being processed. {shop_name}', 'my-sms-gr' );
			case 'completed':
				return __( 'Hello {first_name}, your order #{order_number} has been completed and shipped. Thank you! {shop_name}', 'my-sms-gr' );
			case 'on-hold':
				return __( 'Hello {first_name}, your order #{order_number} is on hold until we confirm your payment. {shop_name}', 'my-sms-gr' );
			case 'pending':
				return __( 'Hello {first_name}, your order #{order_number} is waiting for payment. {shop_name}', 'my-sms-gr' );
			case 'cancelled':
				return __( 'Hello {first_name}, your order #{order_number} has been cancelled. {shop_name}', 'my-sms-gr' );
			case 'refunded':
				return __( 'Hello {first_name}, your order #{order_number} has been refunded. {shop_name}', 'my-sms-gr' );
			case 'failed':
				return __( 'Hello {first_name}, the payment for your order #{order_number} failed. Please try again. {shop_name}', 'my-sms-gr' );
			default:
				return __( 'Hello {first_name}, the status of your order #{order_number} is now: {order_status}. {shop_name}', 'my-sms-gr' );
		}
	}

	/**
	 * Default text of a customer message that is not tied to an order status.
	 *
	 * @param string $event Event key: customer_note or welcome.
	 * @return string
	 */
	public static function default_customer_event_message( $event ) {
		if ( 'welcome' === $event ) {
			return __( 'Hello {first_name}, welcome to {shop_name}! Your account has been created. {shop_url}', 'my-sms-gr' );
		}
		return __( 'Hello {first_name}, new update on your order #{order_number}: {note} {shop_name}', 'my-sms-gr' );
	}

	/**
	 * Default admin notification text.
	 *
	 * @param string $event Event key.
	 * @return string
	 */
	public static function default_admin_message( $event ) {
		switch ( $event ) {
			case 'cancelled':
				return __( 'Order #{order_number} ({order_total}) by {full_name} was cancelled. {shop_name}', 'my-sms-gr' );
			case 'low_stock':
				return __( 'Low stock: {product_name} has {stock_quantity} left. {shop_name}', 'my-sms-gr' );
			case 'no_stock':
				return __( 'Out of stock: {product_name}. {shop_name}', 'my-sms-gr' );
			default:
				return __( 'New order #{order_number} ({order_total}) by {full_name}. {shop_name}', 'my-sms-gr' );
		}
	}
}
