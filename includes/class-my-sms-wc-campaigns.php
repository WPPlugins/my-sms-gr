<?php
/**
 * Marketing campaigns.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Campaign storage, audience building and batched sending.
 */
class My_SMS_WC_Campaigns {

	const BUILD_HOOK    = 'my_sms_wc_build_audience';
	const BATCH_HOOK    = 'my_sms_wc_campaign_batch';
	const BATCH_SIZE    = 25;
	const BUILD_SIZE    = 100;
	const BATCH_DELAY   = 30;
	const MAX_ATTEMPTS  = 3;
	const BATCH_SECONDS = 20;
	const STALE_SECONDS = 600;
	const PREVIEW_LIMIT = 2000;

	/**
	 * Campaigns table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'my_sms_wc_campaigns';
	}

	/**
	 * Recipients table name.
	 *
	 * @return string
	 */
	public static function recipients_table() {
		global $wpdb;
		return $wpdb->prefix . 'my_sms_wc_campaign_recipients';
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::BUILD_HOOK, array( __CLASS__, 'build_chunk' ), 10, 2 );
		add_action( self::BATCH_HOOK, array( __CLASS__, 'run_batch' ), 10, 1 );
	}

	/**
	 * Human readable status labels.
	 *
	 * @return array<string,string>
	 */
	public static function status_labels() {
		return array(
			'draft'          => __( 'Draft', 'my-sms-gr' ),
			'building'       => __( 'Building audience', 'my-sms-gr' ),
			'running'        => __( 'Sending', 'my-sms-gr' ),
			'paused'         => __( 'Paused', 'my-sms-gr' ),
			'paused_balance' => __( 'Paused: insufficient balance', 'my-sms-gr' ),
			'paused_error'   => __( 'Paused: error', 'my-sms-gr' ),
			'completed'      => __( 'Completed', 'my-sms-gr' ),
			'cancelled'      => __( 'Cancelled', 'my-sms-gr' ),
		);
	}

	/**
	 * Default audience filters.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_filters() {
		return array(
			'date_from'  => '',
			'date_to'    => '',
			'min_total'  => 0.0,
			'min_orders' => 0,
			'statuses'   => array( 'completed', 'processing' ),
		);
	}

	/**
	 * Sanitise audience filters.
	 *
	 * @param mixed $input Raw filters.
	 * @return array<string,mixed>
	 */
	public static function sanitize_filters( $input ) {
		$input   = is_array( $input ) ? $input : array();
		$filters = self::default_filters();

		foreach ( array( 'date_from', 'date_to' ) as $key ) {
			$value           = isset( $input[ $key ] ) ? sanitize_text_field( $input[ $key ] ) : '';
			$filters[ $key ] = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ? $value : '';
		}
		$total                 = isset( $input['min_total'] ) ? str_replace( ',', '.', sanitize_text_field( $input['min_total'] ) ) : '0';
		$filters['min_total']  = is_numeric( $total ) && (float) $total > 0 ? (float) $total : 0.0;
		$filters['min_orders'] = isset( $input['min_orders'] ) ? absint( $input['min_orders'] ) : 0;

		if ( isset( $input['statuses'] ) && is_array( $input['statuses'] ) ) {
			$known    = array_keys( My_SMS_WC_Order_Notifications::statuses() );
			$selected = array();
			foreach ( $input['statuses'] as $status ) {
				$status = My_SMS_WC_Order_Notifications::normalize_status( sanitize_key( $status ) );
				if ( in_array( $status, $known, true ) && ! in_array( $status, $selected, true ) ) {
					$selected[] = $status;
				}
			}
			$filters['statuses'] = $selected ? $selected : self::default_filters()['statuses'];
		}
		return $filters;
	}

	/**
	 * Whether order data is needed to evaluate the filters.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return bool
	 */
	public static function uses_order_filters( array $filters ) {
		return '' !== (string) $filters['date_from'] || '' !== (string) $filters['date_to'] || (float) $filters['min_total'] > 0 || (int) $filters['min_orders'] > 0;
	}

	/**
	 * Decide whether a customer matches the filters.
	 *
	 * @param array<string,mixed>          $filters Filters.
	 * @param array{count:int,total:float} $stats   Qualifying order statistics.
	 * @return bool
	 */
	public static function passes_filters( array $filters, array $stats ) {
		if ( ! self::uses_order_filters( $filters ) ) {
			return true;
		}
		$min_orders = max( 1, (int) $filters['min_orders'] );
		if ( (int) $stats['count'] < $min_orders ) {
			return false;
		}
		return (float) $stats['total'] >= (float) $filters['min_total'];
	}

	/**
	 * Count and sum a customer's qualifying orders.
	 *
	 * @param string              $email   Billing email.
	 * @param array<string,mixed> $filters Filters.
	 * @return array{count:int,total:float}
	 */
	public static function customer_stats( $email, array $filters ) {
		$args = array(
			'billing_email' => $email,
			'limit'         => -1,
			'return'        => 'objects',
		);
		if ( ! empty( $filters['statuses'] ) ) {
			$args['status'] = $filters['statuses'];
		}
		if ( '' !== $filters['date_from'] && '' !== $filters['date_to'] ) {
			$args['date_created'] = $filters['date_from'] . ' 00:00:00...' . $filters['date_to'] . ' 23:59:59';
		} elseif ( '' !== $filters['date_from'] ) {
			$args['date_created'] = '>=' . $filters['date_from'];
		} elseif ( '' !== $filters['date_to'] ) {
			$args['date_created'] = '<=' . $filters['date_to'] . ' 23:59:59';
		}

		$count = 0;
		$total = 0.0;
		foreach ( wc_get_orders( $args ) as $order ) {
			++$count;
			$total += (float) $order->get_total();
		}
		return array(
			'count' => $count,
			'total' => $total,
		);
	}

	/**
	 * Summarise recipient status counts.
	 *
	 * @param array<string,int> $by_status Status => count.
	 * @return array{total:int,sent:int,skipped:int,failed:int,pending:int}
	 */
	public static function summarize( array $by_status ) {
		$get     = static function ( $key ) use ( $by_status ) {
			return isset( $by_status[ $key ] ) ? (int) $by_status[ $key ] : 0;
		};
		$pending = $get( 'pending' ) + $get( 'sending' );
		return array(
			'total'   => $pending + $get( 'sent' ) + $get( 'skipped' ) + $get( 'failed' ),
			'sent'    => $get( 'sent' ),
			'skipped' => $get( 'skipped' ),
			'failed'  => $get( 'failed' ),
			'pending' => $pending,
		);
	}

	/**
	 * Load one campaign.
	 *
	 * @param int $id Campaign id.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		if ( ! $row ) {
			return null;
		}
		$filters        = json_decode( (string) $row['filters'], true );
		$row['filters'] = array_merge( self::default_filters(), is_array( $filters ) ? $filters : array() );
		return $row;
	}

	/**
	 * List campaigns, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function all() {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 200', self::table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Create or update a draft campaign.
	 *
	 * @param int                 $id      Campaign id, 0 to create.
	 * @param string              $name    Name.
	 * @param string              $message Message template (SMS text).
	 * @param array<string,mixed> $filters Filters.
	 * @param string|null         $viber   Viber text, null to keep the saved one.
	 * @return int Campaign id.
	 */
	public static function save( $id, $name, $message, array $filters, $viber = null ) {
		global $wpdb;
		$data = array(
			'name'    => $name,
			'message' => $message,
			'filters' => wp_json_encode( $filters ),
		);
		if ( null !== $viber ) {
			$data['viber_message'] = $viber;
		} elseif ( $id <= 0 ) {
			$data['viber_message'] = '';
		}
		if ( $id > 0 ) {
			$wpdb->update( self::table(), $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
			return $id;
		}
		$data['status']     = 'draft';
		$data['created_by'] = get_current_user_id();
		$data['created_at'] = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( self::table(), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin owned table.
		return (int) $wpdb->insert_id;
	}

	/**
	 * Give every campaign a Viber text equal to its SMS text (idempotent).
	 *
	 * @return bool False when the query failed.
	 */
	public static function migrate_viber_texts() {
		global $wpdb;
		$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET viber_message = message WHERE viber_message = %s', self::table(), '' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		return false !== $done;
	}

	/**
	 * Set campaign columns.
	 *
	 * @param int                 $id   Campaign id.
	 * @param array<string,mixed> $data Columns.
	 * @return void
	 */
	public static function set( $id, array $data ) {
		global $wpdb;
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Delete a campaign and its recipients.
	 *
	 * @param int $id Campaign id.
	 * @return void
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( self::recipients_table(), array( 'campaign_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		$wpdb->delete( self::table(), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Start a draft campaign: build the audience in the background.
	 *
	 * @param int $id Campaign id.
	 * @return string|true True on success, otherwise an error message.
	 */
	public static function start( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || 'draft' !== $campaign['status'] ) {
			return __( 'Only draft campaigns can be started.', 'my-sms-gr' );
		}
		$client = new My_SMS_WC_API_Client();
		if ( ! $client->has_token() ) {
			return __( 'Add your API token first.', 'my-sms-gr' );
		}
		if ( 'yes' !== $client->supports_marketing( true ) ) {
			return __( 'Your my-sms.gr account does not support marketing messages yet, so campaigns are disabled.', 'my-sms-gr' );
		}
		$viber = isset( $campaign['viber_message'] ) ? (string) $campaign['viber_message'] : '';
		if ( '' === trim( $campaign['message'] ) || mb_strlen( $campaign['message'] ) > My_SMS_WC_Counter::max_length( true ) || mb_strlen( $viber ) > My_SMS_WC_Counter::max_length( true ) ) {
			return __( 'The message is empty or too long.', 'my-sms-gr' );
		}
		self::set(
			$id,
			array(
				'status'     => 'building',
				'last_error' => '',
				'started_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		My_SMS_WC_Order_Notifications::enqueue( self::BUILD_HOOK, array( (int) $id, 0 ) );
		return true;
	}

	/**
	 * Pause a running campaign.
	 *
	 * @param int $id Campaign id.
	 * @return bool
	 */
	public static function pause( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || 'running' !== $campaign['status'] ) {
			return false;
		}
		self::set( $id, array( 'status' => 'paused' ) );
		return true;
	}

	/**
	 * Resume a paused campaign.
	 *
	 * @param int $id Campaign id.
	 * @return bool
	 */
	public static function resume( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || ! in_array( $campaign['status'], array( 'paused', 'paused_balance', 'paused_error' ), true ) ) {
			return false;
		}
		self::set(
			$id,
			array(
				'status'     => 'running',
				'last_error' => '',
			)
		);
		My_SMS_WC_Order_Notifications::enqueue( self::BATCH_HOOK, array( (int) $id ) );
		return true;
	}

	/**
	 * Cancel a campaign.
	 *
	 * @param int $id Campaign id.
	 * @return bool
	 */
	public static function cancel( $id ) {
		$campaign = self::get( $id );
		if ( ! $campaign || in_array( $campaign['status'], array( 'completed', 'cancelled' ), true ) ) {
			return false;
		}
		self::set(
			$id,
			array(
				'status'      => 'cancelled',
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return true;
	}

	/**
	 * Action Scheduler job: add the next chunk of subscribers to a campaign.
	 *
	 * @param int $campaign_id Campaign id.
	 * @param int $after_id    Last processed registry row id.
	 * @return void
	 */
	public static function build_chunk( $campaign_id, $after_id = 0 ) {
		global $wpdb;
		$campaign = self::get( (int) $campaign_id );
		if ( ! $campaign || 'building' !== $campaign['status'] ) {
			return;
		}

		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND id > %d ORDER BY id ASC LIMIT %d', My_SMS_WC_Consent::table(), 'yes', (int) $after_id, self::BUILD_SIZE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		$rows    = is_array( $rows ) ? $rows : array();
		$filters = $campaign['filters'];
		$orders  = self::uses_order_filters( $filters );
		$last_id = (int) $after_id;

		foreach ( $rows as $row ) {
			$last_id = (int) $row['id'];
			if ( My_SMS_WC_Suppression::is_suppressed( $row['phone'] ) ) {
				continue;
			}
			if ( $orders ) {
				if ( '' === $row['email'] || ! self::passes_filters( $filters, self::customer_stats( $row['email'], $filters ) ) ) {
					continue;
				}
			}
			self::add_recipient( (int) $campaign_id, $row );
		}

		if ( count( $rows ) >= self::BUILD_SIZE ) {
			My_SMS_WC_Order_Notifications::enqueue( self::BUILD_HOOK, array( (int) $campaign_id, $last_id ) );
			return;
		}

		self::set( (int) $campaign_id, array( 'status' => 'running' ) );
		self::refresh_counters( (int) $campaign_id );
		My_SMS_WC_Order_Notifications::enqueue( self::BATCH_HOOK, array( (int) $campaign_id ) );
	}

	/**
	 * Insert one recipient, ignoring duplicates.
	 *
	 * @param int                 $campaign_id Campaign id.
	 * @param array<string,mixed> $row         Consent registry row.
	 * @return void
	 */
	private static function add_recipient( $campaign_id, array $row ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (campaign_id, phone, first_name, last_name, status, updated_at) VALUES (%d, %s, %s, %s, %s, %s)', self::recipients_table(), $campaign_id, $row['phone'], $row['first_name'], $row['last_name'], 'pending', gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Atomically claim pending recipients for this batch.
	 *
	 * @param int    $campaign_id Campaign id.
	 * @param string $token       Unique batch token.
	 * @return array<int,array<string,mixed>> Claimed rows.
	 */
	private static function claim( $campaign_id, $token ) {
		global $wpdb;
		$table = self::recipients_table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, batch_token = %s WHERE campaign_id = %d AND status = %s AND updated_at < %s', $table, 'pending', '', $campaign_id, 'sending', gmdate( 'Y-m-d H:i:s', time() - self::STALE_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.

		$count = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, batch_token = %s, updated_at = %s WHERE campaign_id = %d AND status = %s ORDER BY id ASC LIMIT %d', $table, 'sending', $token, $now, $campaign_id, 'pending', self::BATCH_SIZE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		if ( ! $count ) {
			return array();
		}

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d AND batch_token = %s AND status = %s ORDER BY id ASC', $table, $campaign_id, $token, 'sending' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Update one recipient row.
	 *
	 * @param int                 $id   Recipient id.
	 * @param array<string,mixed> $data Columns.
	 * @return void
	 */
	private static function update_recipient( $id, array $data ) {
		global $wpdb;
		$data['updated_at']  = gmdate( 'Y-m-d H:i:s' );
		$data['batch_token'] = '';
		$wpdb->update( self::recipients_table(), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Action Scheduler job: send one batch of a campaign.
	 *
	 * @param int $campaign_id Campaign id.
	 * @return void
	 */
	public static function run_batch( $campaign_id ) {
		$campaign_id = (int) $campaign_id;
		$campaign    = self::get( $campaign_id );
		if ( ! $campaign || 'running' !== $campaign['status'] ) {
			return;
		}

		$rows    = self::claim( $campaign_id, wp_generate_password( 12, false ) );
		$client  = new My_SMS_WC_API_Client();
		$sender  = new My_SMS_WC_Sender( $client );
		$started = microtime( true );
		$delay   = self::BATCH_DELAY;
		$stop    = false;
		$shop    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );

		foreach ( $rows as $row ) {
			if ( $stop || ( microtime( true ) - $started ) > self::BATCH_SECONDS ) {
				self::update_recipient( $row['id'], array( 'status' => 'pending' ) );
				continue;
			}

			$current = My_SMS_WC_Consent::find( $row['phone'] );
			if ( ! $current || 'yes' !== $current['status'] || My_SMS_WC_Suppression::is_suppressed( $row['phone'] ) ) {
				self::update_recipient(
					$row['id'],
					array(
						'status' => 'skipped',
						'reason' => 'consent_revoked',
					)
				);
				continue;
			}

			$support = $client->supports_marketing();
			if ( 'yes' !== $support ) {
				self::update_recipient( $row['id'], array( 'status' => 'pending' ) );
				$stop = true;
				if ( 'no' === $support ) {
					My_SMS_WC_Notices::add( 'marketing_unsupported', __( 'A campaign was paused because your my-sms.gr account no longer supports marketing messages.', 'my-sms-gr' ) );
					self::set(
						$campaign_id,
						array(
							'status'     => 'paused_error',
							'last_error' => __( 'Marketing messages are not supported by the API.', 'my-sms-gr' ),
						)
					);
				} else {
					$delay = 300;
				}
				continue;
			}

			$vars   = array(
				'first_name' => $row['first_name'],
				'last_name'  => $row['last_name'],
				'shop_name'  => $shop,
			);
			$text   = My_SMS_WC_Template::render( $campaign['message'], $vars );
			$viber  = My_SMS_WC_Template::render( isset( $campaign['viber_message'] ) ? (string) $campaign['viber_message'] : '', $vars );
			$result = $sender->send(
				$row['phone'],
				$text,
				array(
					'marketing'  => true,
					'attempt'    => (int) $row['attempts'] + 1,
					'viber_text' => $viber,
				)
			);

			if ( $result->is_sent() ) {
				My_SMS_WC_Notices::clear_failures();
				self::update_recipient(
					$row['id'],
					array(
						'status'     => 'sent',
						'message_id' => $result->message_id,
						'reason'     => $result->unconfirmed ? $result->code : '',
						'attempts'   => (int) $row['attempts'] + 1,
					)
				);
			} elseif ( My_SMS_WC_Result::SKIPPED === $result->outcome || My_SMS_WC_Result::DUPLICATE === $result->outcome ) {
				self::update_recipient(
					$row['id'],
					array(
						'status' => 'skipped',
						'reason' => $result->code,
					)
				);
			} else {
				$stop  = self::handle_failure( $campaign_id, $row, $result );
				$delay = 'rate_limited' === $result->code ? max( 60, $result->retry_after ) : $delay;
			}
		}

		self::refresh_counters( $campaign_id );
		self::after_batch( $campaign_id, $delay );
	}

	/**
	 * Apply a failed result to a recipient and the campaign.
	 *
	 * @param int                 $campaign_id Campaign id.
	 * @param array<string,mixed> $row         Recipient row.
	 * @param My_SMS_WC_Result    $result      Failed result.
	 * @return bool True when the batch must stop.
	 */
	private static function handle_failure( $campaign_id, array $row, $result ) {
		if ( 'insufficient_balance' === $result->code ) {
			self::update_recipient( $row['id'], array( 'status' => 'pending' ) );
			My_SMS_WC_Order_Notifications::flag_failure( $result );
			self::set(
				$campaign_id,
				array(
					'status'     => 'paused_balance',
					'last_error' => $result->message,
				)
			);
			return true;
		}
		if ( in_array( $result->code, array( 'unauthorized', 'invalid_sender', 'no_token' ), true ) ) {
			self::update_recipient( $row['id'], array( 'status' => 'pending' ) );
			My_SMS_WC_Order_Notifications::flag_failure( $result );
			self::set(
				$campaign_id,
				array(
					'status'     => 'paused_error',
					'last_error' => mb_substr( $result->message, 0, 250 ),
				)
			);
			return true;
		}
		if ( 'rate_limited' === $result->code ) {
			self::update_recipient( $row['id'], array( 'status' => 'pending' ) );
			return true;
		}

		$attempts = (int) $row['attempts'] + 1;
		if ( $result->retryable && $attempts < self::MAX_ATTEMPTS ) {
			self::update_recipient(
				$row['id'],
				array(
					'status'   => 'pending',
					'attempts' => $attempts,
				)
			);
			return false;
		}
		self::update_recipient(
			$row['id'],
			array(
				'status'   => 'failed',
				'reason'   => mb_substr( $result->message, 0, 190 ),
				'attempts' => $attempts,
			)
		);
		return false;
	}

	/**
	 * Schedule the next batch or complete the campaign.
	 *
	 * @param int $campaign_id Campaign id.
	 * @param int $delay       Seconds until the next batch.
	 * @return void
	 */
	private static function after_batch( $campaign_id, $delay ) {
		$campaign = self::get( $campaign_id );
		if ( ! $campaign || 'running' !== $campaign['status'] ) {
			return;
		}
		$counts = self::counts( $campaign_id );
		if ( 0 === $counts['pending'] ) {
			self::set(
				$campaign_id,
				array(
					'status'      => 'completed',
					'finished_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
			return;
		}
		My_SMS_WC_Order_Notifications::schedule( $delay, self::BATCH_HOOK, array( (int) $campaign_id ) );
	}

	/**
	 * Recipient counts per outcome.
	 *
	 * @param int $campaign_id Campaign id.
	 * @return array{total:int,sent:int,skipped:int,failed:int,pending:int}
	 */
	public static function counts( $campaign_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE campaign_id = %d GROUP BY status', self::recipients_table(), (int) $campaign_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		$by   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by[ $row['status'] ] = (int) $row['n'];
		}
		return self::summarize( $by );
	}

	/**
	 * Store the counters on the campaign row.
	 *
	 * @param int $campaign_id Campaign id.
	 * @return void
	 */
	public static function refresh_counters( $campaign_id ) {
		$counts = self::counts( $campaign_id );
		self::set(
			$campaign_id,
			array(
				'total'   => $counts['total'],
				'sent'    => $counts['sent'],
				'skipped' => $counts['skipped'],
				'failed'  => $counts['failed'],
			)
		);
	}

	/**
	 * Recipients of a campaign, paginated.
	 *
	 * @param int    $campaign_id Campaign id.
	 * @param string $status      Optional status filter.
	 * @param int    $page        Page number.
	 * @param int    $per_page    Rows per page.
	 * @return array<int,array<string,mixed>>
	 */
	public static function recipients( $campaign_id, $status = '', $page = 1, $per_page = 50 ) {
		global $wpdb;
		$table  = self::recipients_table();
		$offset = max( 0, ( (int) $page - 1 ) * (int) $per_page );
		if ( '' !== $status ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d AND status = %s ORDER BY id ASC LIMIT %d OFFSET %d', $table, (int) $campaign_id, $status, (int) $per_page, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', $table, (int) $campaign_id, (int) $per_page, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Estimate the audience size for a set of filters.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return array{count:int,exact:bool,subscribers:int}
	 */
	public static function preview( array $filters ) {
		global $wpdb;
		$consent = My_SMS_WC_Consent::table();
		$total   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $consent, 'yes' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		if ( ! self::uses_order_filters( $filters ) ) {
			return array(
				'count'       => $total,
				'exact'       => true,
				'subscribers' => $total,
			);
		}

		$count   = 0;
		$scanned = 0;
		$after   = 0;
		while ( $scanned < self::PREVIEW_LIMIT ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, email FROM %i WHERE status = %s AND id > %d ORDER BY id ASC LIMIT %d', $consent, 'yes', $after, 200 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
			if ( empty( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				++$scanned;
				if ( '' !== $row['email'] && self::passes_filters( $filters, self::customer_stats( $row['email'], $filters ) ) ) {
					++$count;
				}
			}
		}
		return array(
			'count'       => $count,
			'exact'       => $scanned >= $total,
			'subscribers' => $total,
		);
	}
}
