<?php
/**
 * Greek mobile number normalisation.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Normalises phone numbers to the 69XXXXXXXX format accepted by the API.
 */
class My_SMS_WC_Phone {

	/**
	 * Normalise a raw phone number.
	 *
	 * @param string $raw     Raw number as typed by the customer.
	 * @param string $country Two letter billing country, empty when unknown.
	 * @return string|null Normalised number or null when it is not a Greek mobile.
	 */
	public static function normalize( $raw, $country = '' ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return null;
		}

		$raw    = str_replace( '(0)', '', $raw );
		$digits = preg_replace( '/\D+/', '', $raw );
		if ( '' === $digits ) {
			return null;
		}

		if ( 0 === strpos( $raw, '+' ) || 0 === strpos( $digits, '00' ) ) {
			$digits = 0 === strpos( $digits, '00' ) ? substr( $digits, 2 ) : $digits;
			if ( 0 !== strpos( $digits, '30' ) ) {
				return null;
			}
			$digits = substr( $digits, 2 );
		} elseif ( 12 === strlen( $digits ) && 0 === strpos( $digits, '30' ) ) {
			$digits = substr( $digits, 2 );
		} elseif ( '' !== $country && 'GR' !== strtoupper( $country ) ) {
			return null;
		}

		return preg_match( '/^69\d{8}$/', $digits ) ? $digits : null;
	}

	/**
	 * Parse a comma or newline separated list of numbers.
	 *
	 * @param string $text Raw list.
	 * @return array{valid:string[],invalid:string[]}
	 */
	public static function parse_list( $text ) {
		$valid   = array();
		$invalid = array();
		$items   = preg_split( '/[,;\r\n]+/', (string) $text, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( $items as $item ) {
			$item = trim( $item );
			if ( '' === $item ) {
				continue;
			}
			$number = self::normalize( $item );
			if ( null === $number ) {
				$invalid[] = $item;
			} elseif ( ! in_array( $number, $valid, true ) ) {
				$valid[] = $number;
			}
		}
		return array(
			'valid'   => $valid,
			'invalid' => $invalid,
		);
	}

	/**
	 * Pick the first valid mobile number of an order.
	 *
	 * @param WC_Order $order Order.
	 * @return string|null
	 */
	public static function from_order( $order ) {
		$candidates = array(
			array( $order->get_billing_phone(), $order->get_billing_country() ),
		);
		if ( method_exists( $order, 'get_shipping_phone' ) ) {
			$candidates[] = array( $order->get_shipping_phone(), $order->get_shipping_country() );
		}
		foreach ( $candidates as $candidate ) {
			$number = self::normalize( $candidate[0], $candidate[1] );
			if ( null !== $number ) {
				return $number;
			}
		}
		return null;
	}

	/**
	 * Mask a number for logs: keep the last three digits.
	 *
	 * @param string $phone Normalised number.
	 * @return string
	 */
	public static function mask( $phone ) {
		return str_repeat( '*', max( 0, strlen( $phone ) - 3 ) ) . substr( $phone, -3 );
	}
}
