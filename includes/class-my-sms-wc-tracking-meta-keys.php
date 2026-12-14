<?php
/**
 * Discovery of tracking meta keys on recent orders.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lists the order meta keys found on the latest orders, so the shop owner can
 * pick the one a courier plugin stores the tracking number in.
 */
class My_SMS_WC_Tracking_Meta_Keys {

	const ORDER_LIMIT   = 20;
	const SAMPLE_LENGTH = 40;
	const KEEP_PATTERN  = '/track|voucher|parcel|shipment|courier|awb/i';

	/**
	 * Meta key prefixes that are never tracking numbers.
	 *
	 * @var string[]
	 */
	const EXCLUDED_PREFIXES = array( '_wc_', '_edit_', '_wp_', '_my_sms_wc' );

	/**
	 * Exact meta keys that are WooCommerce bookkeeping.
	 *
	 * @var string[]
	 */
	const EXCLUDED_KEYS = array(
		'is_vat_exempt',
		'_new_order_email_sent',
		'_order_stock_reduced',
		'_recorded_sales',
		'_recorded_coupon_usage_counts',
		'_download_permissions_granted',
		'_cart_hash',
		'_order_version',
		'_prices_include_tax',
		'_created_via',
		'_order_key',
		'_customer_user',
		'_billing_address_index',
		'_shipping_address_index',
		'_paid_date',
		'_completed_date',
	);

	/**
	 * Find meta keys on the latest orders.
	 *
	 * @param int $limit Number of orders to inspect.
	 * @return array<int,array{key:string,sample:string,count:int,courier:string}>
	 */
	public static function discover( $limit = self::ORDER_LIMIT ) {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'limit'   => (int) $limit,
				'orderby' => 'date',
				'order'   => 'DESC',
				'type'    => 'shop_order',
				'return'  => 'objects',
			)
		);
		if ( ! is_array( $orders ) ) {
			return array();
		}

		$found = array();
		foreach ( $orders as $order ) {
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta_data' ) ) {
				continue;
			}
			$seen = array();
			foreach ( (array) $order->get_meta_data() as $meta ) {
				$entry = self::read_meta( $meta );
				if ( null === $entry || self::is_excluded( $entry['key'] ) ) {
					continue;
				}
				$key = $entry['key'];
				if ( ! isset( $found[ $key ] ) ) {
					$found[ $key ] = array(
						'key'     => $key,
						'sample'  => '',
						'count'   => 0,
						'courier' => '',
					);
				}
				if ( '' === $found[ $key ]['sample'] ) {
					$found[ $key ]['sample'] = self::sample( $entry['value'] );
				}
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = true;
					++$found[ $key ]['count'];
				}
			}
		}

		$couriers = self::courier_labels();
		foreach ( $found as $key => $row ) {
			$found[ $key ]['courier'] = isset( $couriers[ $key ] ) ? $couriers[ $key ] : '';
		}

		$rows = array_values( $found );
		usort(
			$rows,
			static function ( $a, $b ) {
				$known = ( '' === $b['courier'] ? 0 : 1 ) - ( '' === $a['courier'] ? 0 : 1 );
				if ( 0 !== $known ) {
					return $known;
				}
				if ( $a['count'] !== $b['count'] ) {
					return $b['count'] - $a['count'];
				}
				return strcmp( $a['key'], $b['key'] );
			}
		);
		return $rows;
	}

	/**
	 * Whether a meta key is internal and should not be offered.
	 *
	 * @param mixed $key Meta key.
	 * @return bool
	 */
	public static function is_excluded( $key ) {
		if ( ! is_string( $key ) || '' === $key ) {
			return true;
		}
		$excluded = false;
		if ( ! preg_match( self::KEEP_PATTERN, $key ) ) {
			$excluded = in_array( $key, self::EXCLUDED_KEYS, true );
			foreach ( self::EXCLUDED_PREFIXES as $prefix ) {
				if ( 0 === strpos( $key, $prefix ) ) {
					$excluded = true;
				}
			}
		}

		/**
		 * Filters whether a meta key is hidden from the tracking key picker.
		 *
		 * @param bool   $excluded Whether the key is hidden.
		 * @param string $key      Meta key.
		 */
		return (bool) apply_filters( 'my_sms_wc_tracking_meta_key_excluded', $excluded, $key );
	}

	/**
	 * Meta key => courier label for the known courier plugins.
	 *
	 * @return array<string,string>
	 */
	private static function courier_labels() {
		$map = array();
		foreach ( My_SMS_WC_Courier_Tracking::adapters() as $adapter ) {
			if ( ! is_array( $adapter ) || empty( $adapter['label'] ) || ! is_scalar( $adapter['label'] ) || empty( $adapter['meta_keys'] ) || ! is_array( $adapter['meta_keys'] ) ) {
				continue;
			}
			foreach ( $adapter['meta_keys'] as $key ) {
				if ( is_string( $key ) && '' !== $key ) {
					$map[ $key ] = (string) $adapter['label'];
				}
			}
		}
		return $map;
	}

	/**
	 * Read key and value from a WC_Meta_Data like object.
	 *
	 * @param mixed $meta Meta object.
	 * @return array{key:string,value:mixed}|null
	 */
	private static function read_meta( $meta ) {
		if ( is_object( $meta ) && method_exists( $meta, 'get_data' ) ) {
			$meta = $meta->get_data();
		}
		if ( is_object( $meta ) ) {
			$meta = get_object_vars( $meta );
		}
		if ( ! is_array( $meta ) || ! isset( $meta['key'] ) || ! is_string( $meta['key'] ) ) {
			return null;
		}
		return array(
			'key'   => $meta['key'],
			'value' => isset( $meta['value'] ) ? $meta['value'] : '',
		);
	}

	/**
	 * Short plain text sample of a meta value.
	 *
	 * @param mixed $value Meta value.
	 * @return string
	 */
	private static function sample( $value ) {
		$values = is_array( $value ) ? $value : array( $value );
		foreach ( $values as $candidate ) {
			if ( ! is_scalar( $candidate ) || is_bool( $candidate ) ) {
				continue;
			}
			$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $candidate ) ) );
			if ( '' === $text ) {
				continue;
			}
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
			if ( $length > self::SAMPLE_LENGTH ) {
				$text = ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::SAMPLE_LENGTH ) : substr( $text, 0, self::SAMPLE_LENGTH ) ) . '…';
			}
			return $text;
		}
		return '';
	}
}
