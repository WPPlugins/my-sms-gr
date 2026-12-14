<?php
/**
 * Contact and consent sync settings, queueing, backfill and schedules.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns local consent changes into outbox rows.
 */
class My_SMS_WC_Sync {

	const OPTION         = 'my_sms_wc_sync';
	const BACKFILL_HOOK  = 'my_sms_wc_backfill';
	const BACKFILL_CHUNK = 200;
	const SCHEDULE_STATE = 'my_sms_wc_sync_schedule';

	/**
	 * Sources whose contact is sent with the mobile only.
	 *
	 * @var string[]
	 */
	private static $mobile_only_sources = array( 'erasure', 'user_deleted' );

	/**
	 * Default sync options.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'enabled'           => 'no',
			'abandoned_enabled' => 'no',
			'abandoned_hours'   => 2,
			'frequency'         => 'hourly',
		);
	}

	/**
	 * Allowed segment sync frequencies, in seconds.
	 *
	 * @return array<string,int>
	 */
	public static function frequencies() {
		return array(
			'hourly'     => HOUR_IN_SECONDS,
			'twicedaily' => 12 * HOUR_IN_SECONDS,
			'daily'      => DAY_IN_SECONDS,
		);
	}

	/**
	 * Read one sync option, or all of them.
	 *
	 * @param string $key Key, or empty for all.
	 * @return mixed
	 */
	public static function option( $key = '' ) {
		$saved = get_option( self::OPTION, array() );
		$all   = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		return '' === $key ? $all : ( isset( $all[ $key ] ) ? $all[ $key ] : null );
	}

	/**
	 * Sanitise the sync options.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$freq  = isset( $input['frequency'] ) ? sanitize_key( $input['frequency'] ) : 'hourly';
		$hours = isset( $input['abandoned_hours'] ) ? absint( $input['abandoned_hours'] ) : 2;
		return array(
			'enabled'           => ! empty( $input['enabled'] ) ? 'yes' : 'no',
			'abandoned_enabled' => ! empty( $input['abandoned_enabled'] ) ? 'yes' : 'no',
			'abandoned_hours'   => max( 1, min( 24 * 6, $hours ) ),
			'frequency'         => isset( self::frequencies()[ $freq ] ) ? $freq : 'hourly',
		);
	}

	/**
	 * Whether the sync is switched on.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return 'yes' === self::option( 'enabled' );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'my_sms_wc_consent_changed', array( __CLASS__, 'on_consent_changed' ), 10, 2 );
		add_action( self::BACKFILL_HOOK, array( __CLASS__, 'backfill_chunk' ), 10, 1 );
		add_action( 'admin_init', array( __CLASS__, 'reconcile_schedules' ) );
	}

	/**
	 * Registry change: queue the contact and the consent record.
	 *
	 * @param array<string,mixed>      $row      New registry row.
	 * @param array<string,mixed>|null $existing Previous row.
	 * @return void
	 */
	public static function on_consent_changed( $row, $existing = null ) {
		if ( empty( $row['phone'] ) ) {
			return;
		}
		$phone  = (string) $row['phone'];
		$action = self::action_for( $row['status'] );
		$synced = '';
		if ( isset( $row['synced_status'] ) ) {
			$synced = (string) $row['synced_status'];
		} elseif ( is_array( $existing ) && isset( $existing['synced_status'] ) ) {
			$synced = (string) $existing['synced_status'];
		}
		$source = isset( $row['source'] ) ? (string) $row['source'] : '';

		if ( ! self::is_enabled() ) {
			if ( 'withdrawn' === $action && 'granted' === $synced ) {
				self::queue_withdrawal( $phone, $source, $row );
			}
			return;
		}
		if ( ! is_array( $existing ) && 'yes' !== $row['status'] ) {
			return;
		}
		if ( is_array( $existing ) && (string) $existing['status'] === (string) $row['status'] ) {
			if ( $synced === $action || ( 'withdrawn' === $action && 'granted' !== $synced ) || My_SMS_WC_Outbox::store()->has_pending_consent( $phone, $action ) ) {
				return;
			}
		}
		self::queue_consent( $phone, $action, $source, $row );
	}

	/**
	 * Queue a withdrawal for a number that my-sms.gr knows as granted.
	 *
	 * With sync off only the consent row is queued: the contact exists already and
	 * rows that were never sent are cancelled, so they cannot grant consent later.
	 *
	 * @param string              $phone Mobile.
	 * @param string              $note  Source note.
	 * @param array<string,mixed> $row   Registry row, for names.
	 * @return void
	 */
	public static function queue_withdrawal( $phone, $note, array $row = array() ) {
		if ( self::is_enabled() ) {
			self::queue_consent( $phone, 'withdrawn', $note, $row );
			return;
		}
		My_SMS_WC_Outbox::store()->cancel_pending( $phone, 'superseded' );
		My_SMS_WC_Outbox::enqueue(
			'consent',
			$phone,
			$phone,
			array(
				'action'  => 'withdrawn',
				'channel' => 'sms',
				'source'  => My_SMS_WC_Outbox::SOURCE,
				'note'    => $note,
			)
		);
	}

	/**
	 * Queue a contact row followed by a consent row.
	 *
	 * @param string              $phone       Mobile.
	 * @param string              $action      granted or withdrawn.
	 * @param string              $note        Source note.
	 * @param array<string,mixed> $row         Registry row, for names.
	 * @param string              $recorded_at ISO-8601 time, backfill only.
	 * @return void
	 */
	public static function queue_consent( $phone, $action, $note, array $row = array(), $recorded_at = '' ) {
		$contact = array( 'mobile' => $phone );
		if ( ! in_array( $note, self::$mobile_only_sources, true ) ) {
			foreach ( array( 'first_name', 'last_name' ) as $key ) {
				if ( ! empty( $row[ $key ] ) ) {
					$contact[ $key ] = (string) $row[ $key ];
				}
			}
		}
		$consent = array(
			'action'  => $action,
			'channel' => 'sms',
			'source'  => My_SMS_WC_Outbox::SOURCE,
			'note'    => $note,
		);
		if ( '' !== $recorded_at ) {
			$consent['recorded_at'] = $recorded_at;
		}
		My_SMS_WC_Outbox::enqueue( 'contact', $phone, $phone, $contact );
		My_SMS_WC_Outbox::enqueue( 'consent', $phone, $phone, $consent );
	}

	/**
	 * Registry status to consent action.
	 *
	 * @param string $status yes or revoked.
	 * @return string
	 */
	public static function action_for( $status ) {
		return 'yes' === $status ? 'granted' : 'withdrawn';
	}

	/**
	 * Backfill time: only within the last 10 years.
	 *
	 * @param string $consented_at UTC datetime from the registry.
	 * @return string ISO-8601, or empty.
	 */
	public static function recorded_at( $consented_at ) {
		$time = $consented_at ? strtotime( $consented_at . ' UTC' ) : false;
		if ( false === $time || $time > time() || $time < time() - 10 * YEAR_IN_SECONDS ) {
			return '';
		}
		return gmdate( 'c', $time );
	}

	/**
	 * Start the initial sync of existing registry rows.
	 *
	 * @return void
	 */
	public static function start_backfill() {
		My_SMS_WC_Order_Notifications::enqueue( self::BACKFILL_HOOK, array( 0 ) );
	}

	/**
	 * Action Scheduler job: queue one chunk of registry rows that are not synced yet.
	 *
	 * @param int $after_id Last processed registry id.
	 * @return void
	 */
	public static function backfill_chunk( $after_id = 0 ) {
		global $wpdb;
		if ( ! self::is_enabled() ) {
			return;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', My_SMS_WC_Consent::table(), (int) $after_id, self::BACKFILL_CHUNK ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		$rows = is_array( $rows ) ? $rows : array();
		$last = (int) $after_id;
		foreach ( $rows as $row ) {
			$last   = (int) $row['id'];
			$action = self::action_for( $row['status'] );
			$synced = isset( $row['synced_status'] ) ? (string) $row['synced_status'] : '';
			if ( '' === $synced && 'withdrawn' === $action ) {
				continue;
			}
			if ( $synced === $action || My_SMS_WC_Outbox::store()->has_consent( $row['phone'], $action ) ) {
				continue;
			}
			self::queue_consent( $row['phone'], $action, 'backfill', $row, self::recorded_at( $row['consented_at'] ) );
		}
		if ( count( $rows ) >= self::BACKFILL_CHUNK ) {
			My_SMS_WC_Order_Notifications::enqueue( self::BACKFILL_HOOK, array( $last ) );
		}
	}

	/**
	 * Mobiles of a person: registry rows by email and billing phones of their orders.
	 *
	 * @param string $email Email.
	 * @return string[]
	 */
	public static function phones_for_email( $email ) {
		global $wpdb;
		$phones = array();
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT phone FROM %i WHERE email = %s', My_SMS_WC_Consent::table(), $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$phones[] = $row['phone'];
		}
		$orders = wc_get_orders(
			array(
				'billing_email' => $email,
				'limit'         => -1,
				'return'        => 'objects',
			)
		);
		foreach ( $orders as $order ) {
			$phone = My_SMS_WC_Phone::from_order( $order );
			if ( null !== $phone ) {
				$phones[] = $phone;
			}
		}
		return array_values( array_unique( $phones ) );
	}

	/**
	 * Erasure: withdraw once with the mobile only, scrub names from queued rows and drop cart data.
	 *
	 * @param string[] $phones  Mobiles.
	 * @param int[]    $user_ids User ids.
	 * @return void
	 */
	public static function queue_erasure( array $phones, array $user_ids = array() ) {
		foreach ( $phones as $phone ) {
			My_SMS_WC_Outbox::store()->scrub_names( $phone );
			My_SMS_WC_Abandoned_Cart::forget( $phone, false );
			$registry = My_SMS_WC_Consent::find( $phone );
			if ( $registry && 'granted' === (string) ( isset( $registry['synced_status'] ) ? $registry['synced_status'] : '' ) ) {
				self::queue_withdrawal( $phone, 'erasure' );
			} else {
				My_SMS_WC_Outbox::store()->cancel_pending( $phone, 'erased' );
			}
		}
		foreach ( $user_ids as $user_id ) {
			delete_user_meta( (int) $user_id, My_SMS_WC_Abandoned_Cart::TOUCH_META );
		}
	}

	/**
	 * Data shown in the personal data export for a mobile.
	 *
	 * @param string $phone Mobile.
	 * @return array<int,array{name:string,value:string}>
	 */
	public static function export_fields( $phone ) {
		$pending = 0;
		foreach ( My_SMS_WC_Outbox::store()->for_mobile( $phone ) as $row ) {
			if ( 'pending' === $row['status'] ) {
				++$pending;
			}
		}
		$fields   = array();
		$fields[] = array(
			'name'  => __( 'Synced to my-sms.gr', 'my-sms-gr' ),
			'value' => My_SMS_WC_Consent::synced_status( $phone ),
		);
		$fields[] = array(
			'name'  => __( 'Queued sync entries', 'my-sms-gr' ),
			'value' => (string) $pending,
		);
		foreach ( My_SMS_WC_Abandoned_Cart::entries( $phone ) as $entry ) {
			$fields[] = array(
				'name'  => __( 'Abandoned cart since (UTC)', 'my-sms-gr' ),
				'value' => (string) $entry['since'],
			);
		}
		return $fields;
	}

	/**
	 * Whether every recurring job that should exist is still scheduled.
	 *
	 * @param string              $wanted  Wanted state.
	 * @param array<string,mixed> $options Sync options.
	 * @return bool
	 */
	private static function schedules_complete( $wanted, array $options ) {
		if ( 'off' === $wanted ) {
			return true;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return true;
		}
		$hooks = array( My_SMS_WC_Outbox::RUN_HOOK, My_SMS_WC_Outbox::PRUNE_HOOK, My_SMS_WC_Segments::SYNC_HOOK );
		if ( 'yes' === $options['abandoned_enabled'] ) {
			$hooks[] = My_SMS_WC_Abandoned_Cart::SCAN_HOOK;
		}
		foreach ( $hooks as $hook ) {
			if ( ! as_has_scheduled_action( $hook, array(), MY_SMS_WC_GROUP ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Create or remove the recurring jobs to match the settings.
	 *
	 * @return void
	 */
	public static function reconcile_schedules() {
		if ( ! function_exists( 'as_schedule_recurring_action' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		$options = self::option();
		$wanted  = self::is_enabled() ? $options['frequency'] . ':' . $options['abandoned_enabled'] : 'off';
		if ( get_option( self::SCHEDULE_STATE ) === $wanted && self::schedules_complete( $wanted, $options ) ) {
			return;
		}
		$hooks = array( My_SMS_WC_Outbox::RUN_HOOK, My_SMS_WC_Outbox::PRUNE_HOOK, My_SMS_WC_Segments::SYNC_HOOK, My_SMS_WC_Abandoned_Cart::SCAN_HOOK );
		foreach ( $hooks as $hook ) {
			as_unschedule_all_actions( $hook, array(), MY_SMS_WC_GROUP );
		}
		if ( 'off' !== $wanted ) {
			$jobs = array(
				My_SMS_WC_Outbox::RUN_HOOK    => 5 * MINUTE_IN_SECONDS,
				My_SMS_WC_Outbox::PRUNE_HOOK  => DAY_IN_SECONDS,
				My_SMS_WC_Segments::SYNC_HOOK => self::frequencies()[ $options['frequency'] ],
			);
			if ( 'yes' === $options['abandoned_enabled'] ) {
				$jobs[ My_SMS_WC_Abandoned_Cart::SCAN_HOOK ] = 10 * MINUTE_IN_SECONDS;
			}
			foreach ( $jobs as $hook => $interval ) {
				as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, $interval, $hook, array(), MY_SMS_WC_GROUP, true );
			}
		}
		update_option( self::SCHEDULE_STATE, $wanted, false );
	}
}
