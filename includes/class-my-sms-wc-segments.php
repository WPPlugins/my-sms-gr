<?php
/**
 * Segment definitions, membership rules and the sync job.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * E-shop segments pushed to my-sms.gr: bought a product or category, inactive customers, abandoned cart.
 */
class My_SMS_WC_Segments {

	const OPTION     = 'my_sms_wc_segments';
	const STATE      = 'my_sms_wc_segment_run';
	const SYNC_HOOK  = 'my_sms_wc_segments_sync';
	const STEP_HOOK  = 'my_sms_wc_segments_step';
	const MAX        = 50;
	const STALE_SECS = 1800;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::SYNC_HOOK, array( __CLASS__, 'start' ) );
		add_action( self::STEP_HOOK, array( __CLASS__, 'step' ), 10, 1 );
	}

	/**
	 * Rule types an admin can define.
	 *
	 * @return array<string,string>
	 */
	public static function types() {
		return array(
			'purchased_product'  => __( 'Bought a product', 'my-sms-gr' ),
			'purchased_category' => __( 'Bought from a category', 'my-sms-gr' ),
			'inactive_days'      => __( 'Has not ordered for X days', 'my-sms-gr' ),
		);
	}

	/**
	 * Stored definitions, key => definition.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function definitions() {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * One definition, including the built-in abandoned cart segment.
	 *
	 * @param string $key Key.
	 * @return array<string,mixed> Empty when unknown.
	 */
	public static function definition( $key ) {
		if ( My_SMS_WC_Abandoned_Cart::SEGMENT_KEY === $key ) {
			return array(
				'key'    => $key,
				'name'   => __( 'Abandoned cart', 'my-sms-gr' ),
				'type'   => 'abandoned_cart',
				'params' => array( 'hours' => max( 1, (int) My_SMS_WC_Sync::option( 'abandoned_hours' ) ) ),
			);
		}
		$all = self::definitions();
		return isset( $all[ $key ] ) ? $all[ $key ] : array();
	}

	/**
	 * Request body of PUT /segments/{key}.
	 *
	 * @param array<string,mixed> $def Definition.
	 * @return array<string,mixed>
	 */
	public static function remote_body( array $def ) {
		return array(
			'name'     => (string) $def['name'],
			'platform' => 'woocommerce',
			'rule'     => array(
				'type'   => (string) $def['type'],
				'params' => isset( $def['params'] ) ? $def['params'] : array(),
			),
		);
	}

	/**
	 * Validate and normalise a posted definition.
	 *
	 * @param array<string,mixed>               $input    Raw input.
	 * @param array<string,array<string,mixed>> $existing Existing definitions.
	 * @return array{def:array<string,mixed>,error:string}
	 */
	public static function sanitize_definition( array $input, array $existing ) {
		$name = isset( $input['name'] ) ? trim( sanitize_text_field( $input['name'] ) ) : '';
		$type = isset( $input['type'] ) ? sanitize_key( $input['type'] ) : '';
		$key  = isset( $input['key'] ) ? sanitize_key( $input['key'] ) : '';
		$key  = '' !== $key ? $key : sanitize_key( str_replace( ' ', '-', strtolower( $name ) ) );
		$key  = substr( preg_replace( '/[^a-z0-9_-]/', '', $key ), 0, 64 );

		if ( '' === $name || mb_strlen( $name ) > 100 ) {
			return array(
				'def'   => array(),
				'error' => __( 'Give the segment a name of up to 100 characters.', 'my-sms-gr' ),
			);
		}
		if ( '' === $key || My_SMS_WC_Abandoned_Cart::SEGMENT_KEY === $key ) {
			$key = '' === $key ? 'segment-' . substr( md5( $name ), 0, 8 ) : 'abandoned_cart_custom';
		}
		if ( ! isset( self::types()[ $type ] ) ) {
			return array(
				'def'   => array(),
				'error' => __( 'Choose a segment type.', 'my-sms-gr' ),
			);
		}
		if ( ! isset( $existing[ $key ] ) && count( $existing ) >= self::MAX ) {
			return array(
				'def'   => array(),
				'error' => __( 'You can have at most 50 segments.', 'my-sms-gr' ),
			);
		}

		$params = array();
		if ( 'purchased_product' === $type ) {
			$ids = isset( $input['product_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) $input['product_ids'] ) ) ) : array();
			if ( ! $ids ) {
				return array(
					'def'   => array(),
					'error' => __( 'Choose at least one product.', 'my-sms-gr' ),
				);
			}
			$names = array();
			foreach ( $ids as $id ) {
				$product = wc_get_product( $id );
				if ( $product ) {
					$names[] = $product->get_name();
				}
			}
			$params = array(
				'product_ids'   => $ids,
				'product_names' => $names,
			);
		} elseif ( 'purchased_category' === $type ) {
			$ids = isset( $input['category_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) $input['category_ids'] ) ) ) : array();
			if ( ! $ids ) {
				return array(
					'def'   => array(),
					'error' => __( 'Choose at least one category.', 'my-sms-gr' ),
				);
			}
			$names = array();
			foreach ( $ids as $id ) {
				$term = get_term( $id, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$names[] = $term->name;
				}
			}
			$params = array(
				'category_ids'   => $ids,
				'category_names' => $names,
			);
		} else {
			$days = isset( $input['days'] ) ? absint( $input['days'] ) : 0;
			if ( $days < 1 || $days > 3650 ) {
				return array(
					'def'   => array(),
					'error' => __( 'Enter a number of days between 1 and 3650.', 'my-sms-gr' ),
				);
			}
			$params = array( 'days' => $days );
		}

		return array(
			'def'   => array(
				'key'    => $key,
				'name'   => $name,
				'type'   => $type,
				'params' => $params,
			),
			'error' => '',
		);
	}

	/**
	 * Save a definition.
	 *
	 * @param array<string,mixed> $def Definition.
	 * @return void
	 */
	public static function save_definition( array $def ) {
		$all                = self::definitions();
		$all[ $def['key'] ] = $def;
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Delete a definition and queue the remote deletion.
	 *
	 * @param string $key Key.
	 * @return void
	 */
	public static function delete_definition( $key ) {
		$all = self::definitions();
		if ( ! isset( $all[ $key ] ) ) {
			return;
		}
		unset( $all[ $key ] );
		update_option( self::OPTION, $all, false );
		if ( My_SMS_WC_Sync::is_enabled() ) {
			My_SMS_WC_Outbox::enqueue( 'segment_delete', 'seg:' . $key, '', array( 'key' => $key ) );
		}
	}

	/**
	 * Segment keys the next run will push.
	 *
	 * @return string[]
	 */
	public static function run_keys() {
		$keys = array_keys( self::definitions() );
		if ( My_SMS_WC_Abandoned_Cart::is_enabled() ) {
			$keys[] = My_SMS_WC_Abandoned_Cart::SEGMENT_KEY;
		}
		return $keys;
	}

	/**
	 * Current run state.
	 *
	 * @return array<string,mixed>
	 */
	public static function state() {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Whether a run is in progress (not stale).
	 *
	 * @return bool
	 */
	public static function is_running() {
		$state = self::state();
		return ! empty( $state['status'] ) && 'running' === $state['status'] && ( time() - (int) $state['updated'] ) < self::STALE_SECS;
	}

	/**
	 * Build the runner.
	 *
	 * @return My_SMS_WC_Segment_Runner
	 */
	private static function runner() {
		return new My_SMS_WC_Segment_Runner(
			new My_SMS_WC_API_Client(),
			array( __CLASS__, 'members_page' ),
			array( __CLASS__, 'definition' ),
			'wp_generate_uuid4'
		);
	}

	/**
	 * Start a run unless one is already in progress.
	 *
	 * @return bool Whether a run was started.
	 */
	public static function start() {
		if ( ! My_SMS_WC_Sync::is_enabled() || self::is_running() ) {
			return false;
		}
		$client = new My_SMS_WC_API_Client();
		if ( ! $client->has_token() ) {
			return false;
		}
		update_option( self::STATE, self::runner()->start( self::run_keys() ), false );
		self::queue_step( 0 );
		return true;
	}

	/**
	 * Action Scheduler job: one step of the run.
	 *
	 * @param int $number Step number, only there to keep each queued step unique.
	 * @return void
	 */
	public static function step( $number = 0 ) {
		$state = self::state();
		if ( empty( $state['status'] ) || 'running' !== $state['status'] ) {
			return;
		}
		$state = self::runner()->step( $state );
		update_option( self::STATE, $state, false );
		if ( 'running' !== $state['status'] ) {
			return;
		}
		self::queue_step( (int) $number + 1, (int) $state['delay'] );
	}

	/**
	 * Queue the next step. The step number keeps it apart from the step that is running now.
	 *
	 * @param int $number Step number.
	 * @param int $delay  Seconds to wait.
	 * @return void
	 */
	private static function queue_step( $number, $delay = 0 ) {
		if ( $delay > 0 && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::STEP_HOOK, array( $number ), MY_SMS_WC_GROUP, true );
			return;
		}
		My_SMS_WC_Order_Notifications::enqueue( self::STEP_HOOK, array( $number ) );
	}

	/**
	 * One page of members for a definition.
	 *
	 * @param array<string,mixed> $def   Definition.
	 * @param int                 $after Cursor.
	 * @param int                 $limit Page size.
	 * @return array{members:array<int,array<string,string>>,last:int,done:bool}
	 */
	public static function members_page( array $def, $after, $limit ) {
		global $wpdb;
		$members = array();

		if ( 'abandoned_cart' === $def['type'] ) {
			$all   = array_values( My_SMS_WC_Abandoned_Cart::compute_members() );
			$slice = array_slice( $all, (int) $after, (int) $limit );
			foreach ( $slice as $member ) {
				$members[] = self::member( $member['mobile'], $member['first_name'], $member['last_name'] );
			}
			return array(
				'members' => $members,
				'last'    => (int) $after + count( $slice ),
				'done'    => (int) $after + (int) $limit >= count( $all ),
			);
		}

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND id > %d ORDER BY id ASC LIMIT %d', My_SMS_WC_Consent::table(), 'yes', (int) $after, (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		$rows = is_array( $rows ) ? $rows : array();
		$last = (int) $after;
		foreach ( $rows as $row ) {
			$last = (int) $row['id'];
			if ( My_SMS_WC_Suppression::is_suppressed( $row['phone'] ) ) {
				continue;
			}
			if ( self::matches( $def, self::customer_orders( $row ) ) ) {
				$members[] = self::member( $row['phone'], $row['first_name'], $row['last_name'] );
			}
		}
		return array(
			'members' => $members,
			'last'    => $last,
			'done'    => count( $rows ) < (int) $limit,
		);
	}

	/**
	 * Member payload.
	 *
	 * @param string $mobile Mobile.
	 * @param string $first  First name.
	 * @param string $last   Last name.
	 * @return array<string,string>
	 */
	private static function member( $mobile, $first, $last ) {
		$member = array( 'mobile' => $mobile );
		if ( '' !== (string) $first ) {
			$member['first_name'] = (string) $first;
		}
		if ( '' !== (string) $last ) {
			$member['last_name'] = (string) $last;
		}
		return $member;
	}

	/**
	 * Paid orders of a registry customer.
	 *
	 * @param array<string,mixed> $row Registry row.
	 * @return WC_Order[]
	 */
	public static function customer_orders( array $row ) {
		$args = array(
			'status' => array( 'processing', 'completed' ),
			'limit'  => -1,
			'return' => 'objects',
		);
		if ( '' !== (string) $row['email'] ) {
			$args['billing_email'] = $row['email'];
		} elseif ( (int) $row['user_id'] > 0 ) {
			$args['customer_id'] = (int) $row['user_id'];
		} else {
			return array();
		}
		return wc_get_orders( $args );
	}

	/**
	 * Whether a customer's paid orders satisfy a rule.
	 *
	 * @param array<string,mixed> $def    Definition.
	 * @param WC_Order[]          $orders Paid orders.
	 * @return bool
	 */
	public static function matches( array $def, array $orders ) {
		if ( ! $orders ) {
			return false;
		}
		$params = isset( $def['params'] ) ? $def['params'] : array();

		if ( 'inactive_days' === $def['type'] ) {
			$latest = 0;
			foreach ( $orders as $order ) {
				$date   = $order->get_date_created();
				$latest = max( $latest, $date ? $date->getTimestamp() : 0 );
			}
			return $latest > 0 && $latest < time() - (int) $params['days'] * DAY_IN_SECONDS;
		}

		$wanted_products = isset( $params['product_ids'] ) ? array_map( 'intval', $params['product_ids'] ) : array();
		$wanted_cats     = isset( $params['category_ids'] ) ? array_map( 'intval', $params['category_ids'] ) : array();
		foreach ( $orders as $order ) {
			foreach ( $order->get_items() as $item ) {
				if ( ! $item instanceof WC_Order_Item_Product ) {
					continue;
				}
				$product_id = (int) $item->get_product_id();
				if ( 'purchased_product' === $def['type'] ) {
					if ( in_array( $product_id, $wanted_products, true ) || in_array( (int) $item->get_variation_id(), $wanted_products, true ) ) {
						return true;
					}
					continue;
				}
				foreach ( wc_get_product_term_ids( $product_id, 'product_cat' ) as $term_id ) {
					$chain = array_merge( array( (int) $term_id ), array_map( 'intval', get_ancestors( $term_id, 'product_cat', 'taxonomy' ) ) );
					if ( array_intersect( $chain, $wanted_cats ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}
}
