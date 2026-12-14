<?php
/**
 * Abandoned cart segment.
 *
 * Sources: carts of logged-in customers who agreed to marketing messages
 * (touched on add, remove and quantity changes, confirmed by the persistent
 * cart) and unfinished orders (pending, failed, checkout-draft). Orders are
 * read through wc_get_orders() only, so HPOS and legacy storage both work.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tracks who left a cart and keeps the abandoned_cart segment up to date.
 */
class My_SMS_WC_Abandoned_Cart {

	const SCAN_HOOK   = 'my_sms_wc_abandoned_scan';
	const SEGMENT_KEY = 'abandoned_cart';
	const TOUCH_META  = '_my_sms_wc_cart_touch';
	const MAX_DAYS    = 7;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'my_sms_wc_abandoned';
	}

	/**
	 * Whether the feature is on.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return My_SMS_WC_Sync::is_enabled() && 'yes' === My_SMS_WC_Sync::option( 'abandoned_enabled' );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::SCAN_HOOK, array( __CLASS__, 'scan' ) );
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'touch' ) );
		add_action( 'woocommerce_cart_item_removed', array( __CLASS__, 'touch' ) );
		add_action( 'woocommerce_cart_item_restored', array( __CLASS__, 'touch' ) );
		add_action( 'woocommerce_cart_item_set_quantity', array( __CLASS__, 'touch' ) );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_classic_order' ), 30, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_order' ), 30 );
	}

	/**
	 * Remember when a consenting logged-in customer last changed the cart.
	 *
	 * @return void
	 */
	public static function touch() {
		if ( ! self::is_enabled() ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id < 1 ) {
			return;
		}
		$cart = function_exists( 'WC' ) && WC()->cart ? WC()->cart : null;
		if ( ! $cart || $cart->is_empty() ) {
			delete_user_meta( $user_id, self::TOUCH_META );
			return;
		}
		$phone = My_SMS_WC_Consent::user_phone( $user_id );
		$row   = $phone ? My_SMS_WC_Consent::find( $phone ) : null;
		if ( ! $row || 'yes' !== $row['status'] ) {
			return;
		}
		update_user_meta( $user_id, self::TOUCH_META, time() );
	}

	/**
	 * Classic checkout order created.
	 *
	 * @param int           $order_id Order id.
	 * @param array         $posted   Posted data.
	 * @param WC_Order|null $order    Order.
	 * @return void
	 */
	public static function on_classic_order( $order_id, $posted = array(), $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( $order ) {
			self::on_order( $order );
		}
	}

	/**
	 * An order was placed: the customer leaves the segment.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function on_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( $order->get_customer_id() ) {
			delete_user_meta( (int) $order->get_customer_id(), self::TOUCH_META );
		}
		$phone = My_SMS_WC_Phone::from_order( $order );
		if ( null !== $phone ) {
			self::forget( $phone, true );
		}
	}

	/**
	 * Current entries of a mobile.
	 *
	 * @param string $phone Mobile.
	 * @return array<int,array<string,mixed>>
	 */
	public static function entries( $phone ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE phone = %s', self::table(), $phone ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Remove a mobile from the local list and optionally from the remote segment.
	 *
	 * @param string $phone        Mobile.
	 * @param bool   $queue_remove Queue the remote removal.
	 * @return void
	 */
	public static function forget( $phone, $queue_remove ) {
		global $wpdb;
		if ( ! self::entries( $phone ) ) {
			return;
		}
		$wpdb->delete( self::table(), array( 'phone' => $phone ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		if ( $queue_remove && My_SMS_WC_Sync::is_enabled() ) {
			My_SMS_WC_Outbox::enqueue( 'member_remove', 'seg:' . self::SEGMENT_KEY, $phone, array( 'key' => self::SEGMENT_KEY ) );
		}
	}

	/**
	 * Whether the customer paid for an order after a point in time.
	 *
	 * @param array<string,mixed> $who      customer_id or billing_email argument.
	 * @param int                 $since_ts Timestamp.
	 * @return bool
	 */
	private static function has_paid_order_after( array $who, $since_ts ) {
		$args = array_merge(
			$who,
			array(
				'status'       => array( 'processing', 'completed', 'on-hold' ),
				'date_created' => '>' . (int) $since_ts,
				'limit'        => 1,
				'return'       => 'ids',
			)
		);
		return (bool) wc_get_orders( $args );
	}

	/**
	 * The people who currently have an abandoned cart.
	 *
	 * @return array<string,array<string,mixed>> Mobile => member.
	 */
	public static function compute_members() {
		$hours   = max( 1, (int) My_SMS_WC_Sync::option( 'abandoned_hours' ) );
		$now     = time();
		$end     = $now - $hours * HOUR_IN_SECONDS;
		$start   = $now - self::MAX_DAYS * DAY_IN_SECONDS;
		$members = array();

		$consenting = static function ( $phone ) {
			$row = $phone ? My_SMS_WC_Consent::find( $phone ) : null;
			return $row && 'yes' === $row['status'] && ! My_SMS_WC_Suppression::is_suppressed( $phone ) ? $row : null;
		};

		if ( apply_filters( 'woocommerce_persistent_cart_enabled', true ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce filter.
			$page = 1;
			do {
				$ids   = get_users(
					array(
						'meta_key'     => self::TOUCH_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Small set: only users who changed their cart in the last days.
						'meta_value'   => array( $start, $end ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
						'meta_compare' => 'BETWEEN',
						'meta_type'    => 'NUMERIC',
						'fields'       => 'ID',
						'number'       => 500,
						'paged'        => $page,
					)
				);
				$found = count( $ids );
				foreach ( $ids as $user_id ) {
					$user_id = (int) $user_id;
					$touch   = (int) get_user_meta( $user_id, self::TOUCH_META, true );
					$phone   = My_SMS_WC_Consent::user_phone( $user_id );
					$row     = $consenting( $phone );
					$saved   = get_user_meta( $user_id, '_woocommerce_persistent_cart_' . get_current_blog_id(), true );
					if ( ! $row || empty( $saved['cart'] ) || self::has_paid_order_after( array( 'customer_id' => $user_id ), $touch ) ) {
						continue;
					}
					self::add_member( $members, $phone, $row, 'cart', $touch, $user_id );
				}
				++$page;
			} while ( 500 === $found );
		}

		$page = 1;
		do {
			$orders = wc_get_orders(
				array(
					'status'        => array( 'pending', 'failed', 'checkout-draft' ),
					'date_modified' => $start . '...' . $end,
					'limit'         => 200,
					'paged'         => $page,
					'return'        => 'objects',
				)
			);
			$found  = count( $orders );
			foreach ( $orders as $order ) {
				$phone    = My_SMS_WC_Phone::from_order( $order );
				$row      = $consenting( $phone );
				$modified = $order->get_date_modified();
				$since    = $modified ? $modified->getTimestamp() : $end;
				if ( ! $row ) {
					continue;
				}
				$who = $order->get_customer_id() ? array( 'customer_id' => (int) $order->get_customer_id() ) : array( 'billing_email' => $order->get_billing_email() );
				if ( self::has_paid_order_after( $who, $since ) ) {
					continue;
				}
				self::add_member( $members, $phone, $row, 'order', $since, (int) $order->get_customer_id() );
			}
			++$page;
		} while ( 200 === $found );

		return $members;
	}

	/**
	 * Add or refresh a member, keeping the most recent activity.
	 *
	 * @param array<string,array<string,mixed>> $members Members, updated here.
	 * @param string                            $phone   Mobile.
	 * @param array<string,mixed>               $row     Registry row.
	 * @param string                            $source  cart or order.
	 * @param int                               $since   Timestamp.
	 * @param int                               $user_id User id.
	 * @return void
	 */
	private static function add_member( array &$members, $phone, array $row, $source, $since, $user_id ) {
		if ( isset( $members[ $phone ] ) && $members[ $phone ]['since'] >= $since ) {
			return;
		}
		$members[ $phone ] = array(
			'mobile'     => $phone,
			'first_name' => (string) $row['first_name'],
			'last_name'  => (string) $row['last_name'],
			'source'     => $source,
			'since'      => (int) $since,
			'user_id'    => (int) $user_id,
		);
	}

	/**
	 * Action Scheduler job: compare with the stored list and queue the differences.
	 *
	 * @return void
	 */
	public static function scan() {
		global $wpdb;
		if ( ! self::is_enabled() ) {
			return;
		}
		self::ensure_segment();
		$current = self::compute_members();
		$stored  = $wpdb->get_col( $wpdb->prepare( 'SELECT phone FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		$stored  = is_array( $stored ) ? $stored : array();
		$known   = array_flip( array_map( 'strval', $stored ) );

		foreach ( $current as $phone => $member ) {
			$phone = (string) $phone;
			if ( isset( $known[ $phone ] ) ) {
				continue;
			}
			$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
				self::table(),
				array(
					'phone'    => $phone,
					'user_id'  => $member['user_id'],
					'source'   => $member['source'],
					'since'    => gmdate( 'Y-m-d H:i:s', $member['since'] ),
					'added_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			My_SMS_WC_Outbox::enqueue(
				'member_add',
				'seg:' . self::SEGMENT_KEY,
				$phone,
				array(
					'key'    => self::SEGMENT_KEY,
					'member' => array(
						'mobile'     => $phone,
						'first_name' => $member['first_name'],
						'last_name'  => $member['last_name'],
					),
				)
			);
		}
		foreach ( $stored as $phone ) {
			if ( ! isset( $current[ (string) $phone ] ) ) {
				self::forget( (string) $phone, true );
			}
		}
	}

	/**
	 * Queue the remote segment definition when it is new or the window changed.
	 *
	 * @return void
	 */
	public static function ensure_segment() {
		$hours = (int) My_SMS_WC_Sync::option( 'abandoned_hours' );
		if ( (int) get_option( 'my_sms_wc_abandoned_put', 0 ) === $hours ) {
			return;
		}
		$def = My_SMS_WC_Segments::definition( self::SEGMENT_KEY );
		My_SMS_WC_Outbox::enqueue( 'segment_put', 'seg:' . self::SEGMENT_KEY, '', $def );
		update_option( 'my_sms_wc_abandoned_put', $hours, false );
	}
}
