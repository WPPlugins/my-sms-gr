<?php
/**
 * Bulk transactional messages to the customers of selected orders.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores bulk runs and sends them in the background with Action Scheduler.
 *
 * These are transactional messages about orders: no consent check and no unsubscribe link. Promotional
 * messages belong to Campaigns. The erasure suppression list is not consulted, exactly like the order
 * status notifications, because it only protects marketing audiences.
 */
class My_SMS_WC_Bulk {

	const BATCH_HOOK      = 'my_sms_wc_bulk_batch';
	const CAP             = 1000;
	const CONFIRM_ABOVE   = 50;
	const BATCH_SIZE      = 25;
	const BATCH_SECONDS   = 20;
	const BATCH_DELAY     = 30;
	const MAX_ATTEMPTS    = 3;
	const RETENTION_DAYS  = 90;
	const LOCK_SECONDS    = 120;
	const RATE_LIMIT_MAX  = 1800;
	const RETRY_AFTER_MAX = 3600;

	/**
	 * Runs table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'my_sms_wc_bulk_runs';
	}

	/**
	 * Register the Action Scheduler hook.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::BATCH_HOOK, array( __CLASS__, 'run_batch' ) );
	}

	/**
	 * Run status labels.
	 *
	 * @return array<string,string>
	 */
	public static function status_labels() {
		return array(
			'draft'          => __( 'Draft', 'my-sms-gr' ),
			'running'        => __( 'Sending', 'my-sms-gr' ),
			'paused'         => __( 'Paused', 'my-sms-gr' ),
			'paused_balance' => __( 'Paused: insufficient balance', 'my-sms-gr' ),
			'paused_error'   => __( 'Paused: error', 'my-sms-gr' ),
			'completed'      => __( 'Completed', 'my-sms-gr' ),
			'cancelled'      => __( 'Cancelled', 'my-sms-gr' ),
		);
	}

	/**
	 * Human readable reason for a skip or failure code.
	 *
	 * @param string $code Reason code, or an already readable message.
	 * @return string
	 */
	public static function reason_label( $code ) {
		$labels = array(
			'order_missing'    => __( 'The order no longer exists.', 'my-sms-gr' ),
			'empty_phone'      => __( 'The order has no phone number.', 'my-sms-gr' ),
			'landline'         => __( 'Landline number: only mobile numbers can be messaged.', 'my-sms-gr' ),
			'invalid_phone'    => __( 'No valid Greek mobile number (69XXXXXXXX) on this order.', 'my-sms-gr' ),
			'duplicate_mobile' => __( 'The same mobile number is already used by another selected order.', 'my-sms-gr' ),
			'too_long'         => __( 'The message is longer than the 1000 character limit.', 'my-sms-gr' ),
			'empty_message'    => __( 'The message is empty.', 'my-sms-gr' ),
			'duplicate_recent' => __( 'The same text went to this number within the last hour.', 'my-sms-gr' ),
		);
		return isset( $labels[ $code ] ) ? $labels[ $code ] : (string) $code;
	}

	/**
	 * Parse a list of order ids: unique positive integers.
	 *
	 * @param string|array<int,mixed> $raw Comma separated string or array.
	 * @return int[]
	 */
	public static function parse_ids( $raw ) {
		if ( ! is_array( $raw ) ) {
			$raw = explode( ',', (string) $raw );
		}
		$ids = array();
		foreach ( $raw as $value ) {
			$id = is_numeric( $value ) ? (int) $value : 0;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * Validate the texts for the configured channel.
	 *
	 * @param string $sms   SMS text.
	 * @param string $viber Viber text.
	 * @return string Error message, empty when valid.
	 */
	public static function validate_texts( $sms, $viber ) {
		$max     = My_SMS_WC_Counter::max_length();
		$allowed = array_keys( My_SMS_WC_Template::order_variables() );
		$fields  = array();
		if ( My_SMS_WC_Settings::uses_sms() ) {
			$fields[] = $sms;
		}
		if ( My_SMS_WC_Settings::uses_viber() ) {
			$fields[] = $viber;
		}
		foreach ( $fields as $text ) {
			if ( '' === trim( $text ) ) {
				return __( 'The message is empty.', 'my-sms-gr' );
			}
			if ( mb_strlen( $text ) > $max ) {
				return __( 'The message is longer than the 1000 character limit.', 'my-sms-gr' );
			}
			$unknown = My_SMS_WC_Template::unknown_variables( $text, $allowed );
			if ( $unknown ) {
				/* translators: %s: list of variables. */
				return sprintf( __( 'Unknown variables: %s', 'my-sms-gr' ), '{' . implode( '}, {', $unknown ) . '}' );
			}
		}
		return '';
	}

	/**
	 * Classify why an order cannot be messaged.
	 *
	 * @param WC_Order $order Order.
	 * @return string Reason code, empty when the order has a valid mobile.
	 */
	public static function phone_problem( $order ) {
		if ( null !== My_SMS_WC_Phone::from_order( $order ) ) {
			return '';
		}
		$raw = array( (string) $order->get_billing_phone() );
		if ( method_exists( $order, 'get_shipping_phone' ) ) {
			$raw[] = (string) $order->get_shipping_phone();
		}
		$has_any = false;
		foreach ( $raw as $number ) {
			$digits = preg_replace( '/\D+/', '', $number );
			if ( '' === $digits ) {
				continue;
			}
			$has_any = true;
			if ( 0 === strpos( $digits, '0030' ) ) {
				$digits = substr( $digits, 2 );
			}
			if ( 12 === strlen( $digits ) && 0 === strpos( $digits, '30' ) ) {
				$digits = substr( $digits, 2 );
			}
			if ( 10 === strlen( $digits ) && 0 === strpos( $digits, '2' ) ) {
				return 'landline';
			}
		}
		return $has_any ? 'invalid_phone' : 'empty_phone';
	}

	/**
	 * Work out recipients, skips, an example and the estimated message count.
	 *
	 * @param int[]  $ids   Order ids.
	 * @param string $sms   SMS text template.
	 * @param string $viber Viber text template.
	 * @return array{items:array<int,array<string,mixed>>,summary:array<string,mixed>}
	 */
	public static function plan( array $ids, $sms, $viber ) {
		$items      = array();
		$seen       = array();
		$recipients = 0;
		$sms_parts  = 0;
		$example    = null;
		$uses_sms   = My_SMS_WC_Settings::uses_sms();

		foreach ( $ids as $id ) {
			$item  = array(
				'o' => (int) $id,
				'p' => '',
				's' => 'skipped',
				'r' => '',
				'm' => '',
				'a' => 0,
				'n' => false,
			);
			$order = wc_get_order( (int) $id );
			if ( ! $order || ! method_exists( $order, 'get_billing_phone' ) ) {
				$item['r'] = 'order_missing';
				$item['n'] = true;
				$items[]   = $item;
				continue;
			}
			$problem = self::phone_problem( $order );
			if ( '' !== $problem ) {
				$item['r'] = $problem;
				$items[]   = $item;
				continue;
			}
			$phone = (string) My_SMS_WC_Phone::from_order( $order );
			if ( isset( $seen[ $phone ] ) ) {
				$item['r'] = 'duplicate_mobile';
				$items[]   = $item;
				continue;
			}

			$vars       = My_SMS_WC_Template::order_vars( $order );
			$text_sms   = My_SMS_WC_Template::render( $sms, $vars );
			$text_viber = My_SMS_WC_Template::render( $viber, $vars );
			if ( mb_strlen( $text_sms ) > My_SMS_WC_Counter::max_length() || mb_strlen( $text_viber ) > My_SMS_WC_Counter::max_length() ) {
				$item['r'] = 'too_long';
				$items[]   = $item;
				continue;
			}

			$seen[ $phone ] = true;
			$item['p']      = $phone;
			$item['s']      = 'pending';
			$items[]        = $item;
			++$recipients;
			if ( $uses_sms ) {
				$analysis   = My_SMS_WC_Counter::analyze( $text_sms, 'sms' );
				$sms_parts += (int) $analysis['segments'];
			}
			if ( null === $example ) {
				$example = array(
					'order_id' => (int) $id,
					'sms'      => $text_sms,
					'viber'    => $text_viber,
				);
			}
		}

		return array(
			'items'   => $items,
			'summary' => array(
				'recipients'   => $recipients,
				'sms_parts'    => $sms_parts,
				'viber_count'  => My_SMS_WC_Settings::uses_viber() ? $recipients : 0,
				'example'      => $example,
				'skipped_open' => count( $items ) - $recipients,
			),
		);
	}

	/**
	 * Create a draft run (the preview) from selected orders.
	 *
	 * @param int[]  $ids     Order ids.
	 * @param string $sms     SMS text template.
	 * @param string $viber   Viber text template.
	 * @param int    $user_id Creating user.
	 * @return int|WP_Error Run id.
	 */
	public static function create_draft( array $ids, $sms, $viber, $user_id ) {
		global $wpdb;
		$ids = self::parse_ids( $ids );
		if ( ! $ids ) {
			return new WP_Error( 'no_orders', __( 'No orders were selected.', 'my-sms-gr' ) );
		}
		if ( count( $ids ) > self::CAP ) {
			return new WP_Error(
				'too_many',
				sprintf(
					/* translators: %d: maximum number of orders. */
					__( 'You can message at most %d orders at a time.', 'my-sms-gr' ),
					self::CAP
				)
			);
		}
		$error = self::validate_texts( $sms, $viber );
		if ( '' !== $error ) {
			return new WP_Error( 'invalid_text', $error );
		}

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE status <> %s AND updated_at < %s', self::table(), 'running', gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.

		$plan = self::plan( $ids, $sms, $viber );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
			self::table(),
			array(
				'user_id'       => (int) $user_id,
				'status'        => 'draft',
				'message'       => $sms,
				'viber_message' => $viber,
				'items'         => wp_json_encode( $plan['items'] ),
				'summary'       => wp_json_encode( $plan['summary'] ),
				'total'         => count( $plan['items'] ),
				'created_at'    => gmdate( 'Y-m-d H:i:s' ),
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Give rows without a valid updated_at their creation time, so the purge keeps them.
	 *
	 * @return void
	 */
	public static function backfill_updated_at() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET updated_at = created_at WHERE updated_at IS NULL OR updated_at < %s', self::table(), '1971-01-01 00:00:00' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Load a run.
	 *
	 * @param int $id Run id.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		if ( ! $row ) {
			return null;
		}
		$items          = json_decode( (string) $row['items'], true );
		$summary        = json_decode( (string) $row['summary'], true );
		$row['items']   = is_array( $items ) ? $items : array();
		$row['summary'] = is_array( $summary ) ? $summary : array();
		return $row;
	}

	/**
	 * Update a run. An items array refreshes the counters too.
	 *
	 * @param int                 $id   Run id.
	 * @param array<string,mixed> $data Columns.
	 * @return void
	 */
	public static function set( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		if ( isset( $data['items'] ) && is_array( $data['items'] ) ) {
			$counts          = self::counts( $data['items'] );
			$data['items']   = wp_json_encode( $data['items'] );
			$data['total']   = $counts['total'];
			$data['sent']    = $counts['sent'];
			$data['skipped'] = $counts['skipped'];
			$data['failed']  = $counts['failed'];
		}
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Counts per outcome.
	 *
	 * @param array<int,array<string,mixed>> $items Items.
	 * @return array{total:int,sent:int,skipped:int,failed:int,pending:int}
	 */
	public static function counts( array $items ) {
		$counts = array(
			'total'   => count( $items ),
			'sent'    => 0,
			'skipped' => 0,
			'failed'  => 0,
			'pending' => 0,
		);
		foreach ( $items as $item ) {
			if ( 'sent' === $item['s'] ) {
				++$counts['sent'];
			} elseif ( 'skipped' === $item['s'] ) {
				++$counts['skipped'];
			} elseif ( 'failed' === $item['s'] ) {
				++$counts['failed'];
			} else {
				++$counts['pending'];
			}
		}
		return $counts;
	}

	/**
	 * Whether an item still needs work: sending, or an order note for a skip.
	 *
	 * @param array<string,mixed> $item Item.
	 * @return bool
	 */
	private static function needs_work( array $item ) {
		return 'pending' === $item['s'] || empty( $item['n'] );
	}

	/**
	 * Start a draft run.
	 *
	 * @param int  $id      Run id.
	 * @param bool $confirm Whether the large run was confirmed.
	 * @return string|true True on success, otherwise an error message.
	 */
	public static function start( $id, $confirm = false ) {
		$run = self::get( $id );
		if ( ! $run || 'draft' !== $run['status'] ) {
			return __( 'Only a prepared run can be started.', 'my-sms-gr' );
		}
		$client = new My_SMS_WC_API_Client();
		if ( ! $client->has_token() ) {
			return __( 'Add your API token first.', 'my-sms-gr' );
		}
		$counts = self::counts( $run['items'] );
		if ( 0 === $counts['pending'] ) {
			return __( 'There are no recipients to send to.', 'my-sms-gr' );
		}
		if ( $counts['pending'] > self::CONFIRM_ABOVE && ! $confirm ) {
			return __( 'Please confirm the estimated number of messages before sending.', 'my-sms-gr' );
		}
		global $wpdb;
		$claimed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, last_error = %s, started_at = %s WHERE id = %d AND status = %s', self::table(), 'running', '', gmdate( 'Y-m-d H:i:s' ), (int) $id, 'draft' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		if ( ! $claimed ) {
			return __( 'Only a prepared run can be started.', 'my-sms-gr' );
		}
		My_SMS_WC_Order_Notifications::enqueue( self::BATCH_HOOK, array( (int) $id ) );
		return true;
	}

	/**
	 * Pause a running run.
	 *
	 * @param int $id Run id.
	 * @return bool
	 */
	public static function pause( $id ) {
		$run = self::get( $id );
		if ( ! $run || 'running' !== $run['status'] ) {
			return false;
		}
		self::set(
			$id,
			array(
				'status'     => 'paused',
				'last_error' => '',
			)
		);
		return true;
	}

	/**
	 * Resume a paused run.
	 *
	 * @param int $id Run id.
	 * @return bool
	 */
	public static function resume( $id ) {
		$run = self::get( $id );
		if ( ! $run || ! in_array( $run['status'], array( 'paused', 'paused_balance', 'paused_error' ), true ) ) {
			return false;
		}
		self::set(
			$id,
			array(
				'status'     => 'running',
				'last_error' => '',
			)
		);
		self::queue_next( $id, 0 );
		return true;
	}

	/**
	 * Cancel a run that has not finished.
	 *
	 * @param int $id Run id.
	 * @return bool
	 */
	public static function cancel( $id ) {
		$run = self::get( $id );
		if ( ! $run || in_array( $run['status'], array( 'completed', 'cancelled' ), true ) ) {
			return false;
		}
		self::set(
			$id,
			array(
				'status'      => 'cancelled',
				'last_error'  => '',
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return true;
	}

	/**
	 * Make sure exactly one batch is scheduled.
	 *
	 * @param int $id    Run id.
	 * @param int $delay Seconds until the batch, 0 for now.
	 * @return void
	 */
	private static function queue_next( $id, $delay ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::BATCH_HOOK, array( (int) $id ), MY_SMS_WC_GROUP );
		}
		if ( $delay > 0 ) {
			My_SMS_WC_Order_Notifications::schedule( $delay, self::BATCH_HOOK, array( (int) $id ) );
		} else {
			My_SMS_WC_Order_Notifications::enqueue( self::BATCH_HOOK, array( (int) $id ) );
		}
	}

	/**
	 * Add a private order note.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $note  Note text without the prefix.
	 * @return void
	 */
	private static function note( $order, $note ) {
		$order->add_order_note( __( 'my-sms.gr:', 'my-sms-gr' ) . ' ' . $note, 0, false );
	}

	/**
	 * Action Scheduler job: send one batch of a run.
	 *
	 * @param int $run_id Run id.
	 * @return void
	 */
	public static function run_batch( $run_id ) {
		$run_id = (int) $run_id;
		$run    = self::get( $run_id );
		if ( ! $run || 'running' !== $run['status'] ) {
			return;
		}

		global $wpdb;
		$locked = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET locked_until = %s WHERE id = %d AND locked_until < %s', self::table(), gmdate( 'Y-m-d H:i:s', time() + self::LOCK_SECONDS ), $run_id, gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		if ( ! $locked ) {
			return;
		}

		self::queue_next( $run_id, self::LOCK_SECONDS + 60 );
		$items = $run['items'];
		/**
		 * Filters the sender used for a bulk batch.
		 *
		 * @param My_SMS_WC_Sender $sender Sender.
		 */
		$sender  = apply_filters( 'my_sms_wc_bulk_sender', new My_SMS_WC_Sender( new My_SMS_WC_API_Client() ) );
		$started = microtime( true );
		$delay   = self::BATCH_DELAY;
		$stop    = '';
		$error   = '';
		$done    = 0;
		$moved   = null;
		$any_ok  = false;

		foreach ( $items as $key => $item ) {
			if ( '' !== $stop || $done >= self::BATCH_SIZE || ( microtime( true ) - $started ) > self::BATCH_SECONDS ) {
				break;
			}
			if ( ! self::needs_work( $item ) ) {
				continue;
			}
			if ( $done > 0 && 0 === $done % 5 ) {
				$fresh = self::get( $run_id );
				if ( ! $fresh || 'running' !== $fresh['status'] ) {
					break;
				}
			}
			++$done;
			$order = wc_get_order( (int) $item['o'] );
			if ( ! $order ) {
				$items[ $key ] = array_merge(
					$item,
					array(
						's' => 'skipped',
						'r' => 'order_missing',
						'p' => '',
						'n' => true,
					)
				);
				continue;
			}

			if ( 'skipped' === $item['s'] ) {
				self::note(
					$order,
					sprintf(
						/* translators: %s: reason. */
						__( 'message not sent: %s', 'my-sms-gr' ),
						self::reason_label( $item['r'] )
					)
				);
				$items[ $key ]['n'] = true;
				continue;
			}

			$items[ $key ]['a'] = (int) $item['a'] + 1;
			$item['a']          = $items[ $key ]['a'];
			self::set( $run_id, array( 'items' => $items ) );

			$vars   = My_SMS_WC_Template::order_vars( $order );
			$result = $sender->send(
				$item['p'],
				My_SMS_WC_Template::render( $run['message'], $vars ),
				array(
					'attempt'    => (int) $item['a'],
					'viber_text' => My_SMS_WC_Template::render( $run['viber_message'], $vars ),
				)
			);

			if ( $result->is_sent() ) {
				My_SMS_WC_Notices::clear_failures();
				$any_ok = true;
				$note   = sprintf(
					/* translators: 1: channel name, 2: phone number, 3: message ID. */
					__( 'message sent (%1$s) to %2$s (message ID: %3$s).', 'my-sms-gr' ),
					My_SMS_WC_Order_Notifications::channel_label(),
					$item['p'],
					'' !== $result->message_id ? $result->message_id : '-'
				);
				if ( $result->unconfirmed ) {
					$note .= ' ' . $result->message;
				}
				self::note( $order, $note );
				$items[ $key ] = array_merge(
					$item,
					array(
						's' => 'sent',
						'm' => (string) $result->message_id,
						'p' => '',
						'n' => true,
					)
				);
			} elseif ( My_SMS_WC_Result::SKIPPED === $result->outcome || My_SMS_WC_Result::DUPLICATE === $result->outcome ) {
				$code = My_SMS_WC_Result::DUPLICATE === $result->outcome ? 'duplicate_recent' : $result->code;
				self::note(
					$order,
					sprintf(
						/* translators: %s: reason. */
						__( 'message not sent: %s', 'my-sms-gr' ),
						self::reason_label( $code )
					)
				);
				$items[ $key ] = array_merge(
					$item,
					array(
						's' => 'skipped',
						'r' => $code,
						'p' => '',
						'n' => true,
					)
				);
			} elseif ( 'rate_limited' === $result->code ) {
				$stop               = 'rate_limited';
				$items[ $key ]['a'] = (int) $item['a'] - 1;
				$delay              = min( self::RETRY_AFTER_MAX, max( 60, (int) $result->retry_after ) );
				$error              = __( 'The my-sms.gr API is rate limiting requests. Sending continues automatically.', 'my-sms-gr' );
				$moved              = $key;
				$since              = ( ! $any_ok && ! empty( $run['rate_limited_since'] ) ) ? strtotime( $run['rate_limited_since'] . ' UTC' ) : time();
				if ( time() - $since > self::RATE_LIMIT_MAX ) {
					$stop  = 'paused_error';
					$error = __( 'The my-sms.gr API kept rate limiting requests for over 30 minutes. Resume later.', 'my-sms-gr' );
				}
			} elseif ( 'insufficient_balance' === $result->code ) {
				$stop  = 'paused_balance';
				$error = $result->message;
				My_SMS_WC_Order_Notifications::flag_failure( $result );
			} elseif ( in_array( $result->code, array( 'unauthorized', 'invalid_sender', 'no_token' ), true ) ) {
				$stop  = 'paused_error';
				$error = mb_substr( $result->message, 0, 250 );
				My_SMS_WC_Order_Notifications::flag_failure( $result );
			} elseif ( $result->retryable && (int) $item['a'] < self::MAX_ATTEMPTS ) {
				$delay = 120;
			} else {
				self::note(
					$order,
					sprintf(
						/* translators: %s: error message. */
						__( 'message failed: %s', 'my-sms-gr' ),
						$result->message
					)
				);
				$items[ $key ] = array_merge(
					$item,
					array(
						's' => 'failed',
						'r' => mb_substr( $result->message, 0, 190 ),
						'p' => '',
						'n' => true,
					)
				);
			}
		}

		if ( null !== $moved ) {
			$last = $items[ $moved ];
			unset( $items[ $moved ] );
			$items[] = $last;
			$items   = array_values( $items );
		}
		$streak = null;
		if ( 'rate_limited' === $stop || ( 'paused_error' === $stop && null !== $moved ) ) {
			$streak = ( ! $any_ok && ! empty( $run['rate_limited_since'] ) ) ? $run['rate_limited_since'] : gmdate( 'Y-m-d H:i:s' );
		}
		self::finish_batch( $run_id, $items, $stop, $error, $delay, $streak );
	}

	/**
	 * Save a batch and decide what happens next.
	 *
	 * @param int                            $run_id Run id.
	 * @param array<int,array<string,mixed>> $items  Items.
	 * @param string                         $stop   Empty, rate_limited, paused_balance or paused_error.
	 * @param string                         $error  Message to show.
	 * @param int                            $delay  Seconds to the next batch.
	 * @param string|null                    $since  Start of the current rate limit streak.
	 * @return void
	 */
	private static function finish_batch( $run_id, array $items, $stop, $error, $delay, $since = null ) {
		$remaining = false;
		foreach ( $items as $item ) {
			if ( self::needs_work( $item ) ) {
				$remaining = true;
				break;
			}
		}
		$data = array(
			'items'              => $items,
			'locked_until'       => '1970-01-01 00:00:00',
			'rate_limited_since' => $since,
		);
		if ( 'paused_balance' === $stop || 'paused_error' === $stop ) {
			$data['status']     = $stop;
			$data['last_error'] = $error;
		} elseif ( 'rate_limited' === $stop ) {
			$data['last_error'] = $error;
		} else {
			$data['last_error'] = '';
		}

		$current = self::get( $run_id );
		if ( $current && 'running' !== $current['status'] ) {
			unset( $data['status'], $data['last_error'] );
		} elseif ( ! $remaining ) {
			$data['status']      = 'completed';
			$data['finished_at'] = gmdate( 'Y-m-d H:i:s' );
		}
		self::set( $run_id, $data );

		if ( $current && 'running' === $current['status'] && $remaining && ( '' === $stop || 'rate_limited' === $stop ) ) {
			self::queue_next( $run_id, $delay );
			return;
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::BATCH_HOOK, array( (int) $run_id ), MY_SMS_WC_GROUP );
		}
	}
}
