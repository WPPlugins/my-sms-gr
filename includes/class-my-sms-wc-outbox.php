<?php
/**
 * Outbox for contact, consent and segment calls to my-sms.gr.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queues API calls so that checkout and account pages never wait for the network.
 */
class My_SMS_WC_Outbox {

	const RUN_HOOK    = 'my_sms_wc_outbox_run';
	const PRUNE_HOOK  = 'my_sms_wc_outbox_prune';
	const LOCK_NAME   = 'my_sms_wc_outbox';
	const SOURCE      = 'woocommerce-plugin';
	const AUTH_OPTION = 'my_sms_wc_sync_auth_error';

	/**
	 * Row store.
	 *
	 * @var object|null
	 */
	private static $store = null;

	/**
	 * Replace the store (tests).
	 *
	 * @param object|null $store Store.
	 * @return void
	 */
	public static function set_store( $store ) {
		self::$store = $store;
	}

	/**
	 * Row store.
	 *
	 * @return object
	 */
	public static function store() {
		if ( null === self::$store ) {
			self::$store = new My_SMS_WC_Outbox_Store();
		}
		return self::$store;
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		return self::store()->table();
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::RUN_HOOK, array( __CLASS__, 'run' ), 10, 1 );
		add_action( self::PRUNE_HOOK, array( __CLASS__, 'prune' ) );
	}

	/**
	 * Queue a row and make sure a runner will pick it up.
	 *
	 * @param string              $kind    contact, consent, segment_put, segment_delete, member_add or member_remove.
	 * @param string              $bucket  Ordering bucket: a mobile, or seg:<key>.
	 * @param string              $mobile  Mobile or empty.
	 * @param array<string,mixed> $payload Payload.
	 * @return int Row id.
	 */
	public static function enqueue( $kind, $bucket, $mobile, array $payload ) {
		$id = self::store()->insert( $kind, $bucket, $mobile, $payload );
		self::wake();
		return $id;
	}

	/**
	 * Ask Action Scheduler for one async run.
	 *
	 * A continuation uses its own arguments: the unique check would otherwise
	 * see the job that is running right now and queue nothing.
	 *
	 * @param bool $continuation Whether the current run asks for the next one.
	 * @return void
	 */
	public static function wake( $continuation = false ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			$args = $continuation ? array( 'continue', microtime( true ) ) : array( 'wake' );
			as_enqueue_async_action( self::RUN_HOOK, $args, MY_SMS_WC_GROUP, true );
		}
	}

	/**
	 * Remove old finished rows.
	 *
	 * @return void
	 */
	public static function prune() {
		self::store()->prune();
	}

	/**
	 * Try to take the run lock on the current database connection.
	 *
	 * The lock belongs to the connection, so the whole run uses the same one.
	 *
	 * @return bool
	 */
	private static function lock() {
		global $wpdb;
		$name   = $wpdb->prefix . self::LOCK_NAME;
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Named database lock.
		if ( null !== $result ) {
			return '1' === (string) $result;
		}
		$beat = (int) get_option( 'my_sms_wc_outbox_beat', 0 );
		if ( time() - $beat < 120 ) {
			return false;
		}
		update_option( 'my_sms_wc_outbox_beat', time(), false );
		return true;
	}

	/**
	 * Release the run lock.
	 *
	 * @return void
	 */
	private static function unlock() {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $wpdb->prefix . self::LOCK_NAME ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Named database lock.
		delete_option( 'my_sms_wc_outbox_beat' );
	}

	/**
	 * Action Scheduler job: send due rows for about 40 seconds.
	 *
	 * @param string $trigger Only keeps the async job apart from the recurring one.
	 * @return void
	 */
	public static function run( $trigger = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The argument only keeps the async job apart from the recurring one.
		if ( ! self::lock() ) {
			return;
		}
		try {
			$client = new My_SMS_WC_API_Client();
			if ( ! $client->has_token() ) {
				return;
			}
			$runner = new My_SMS_WC_Outbox_Runner(
				self::store(),
				static function ( $row ) use ( $client ) {
					return self::send( $client, $row );
				},
				array( 'My_SMS_WC_Consent', 'mark_synced_from_row' )
			);
			$result = $runner->run();

			if ( 'auth' === $result['halt'] ) {
				update_option( self::AUTH_OPTION, 'yes', false );
			} else {
				delete_option( self::AUTH_OPTION );
			}
			if ( $result['more'] || ( 'rate' === $result['halt'] ) ) {
				self::schedule_follow_up( 'rate' === $result['halt'] ? 60 : 0 );
			}
		} finally {
			self::unlock();
		}
	}

	/**
	 * Schedule another run.
	 *
	 * @param int $delay Seconds.
	 * @return void
	 */
	private static function schedule_follow_up( $delay ) {
		if ( $delay > 0 && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + $delay, self::RUN_HOOK, array( 'continue', time() ), MY_SMS_WC_GROUP, true );
			return;
		}
		self::wake( true );
	}

	/**
	 * Send one row.
	 *
	 * @param My_SMS_WC_API_Client $client Client.
	 * @param array<string,mixed>  $row    Row.
	 * @return array<string,mixed> Raw outcome.
	 */
	public static function send( $client, array $row ) {
		$payload = json_decode( (string) $row['payload'], true );
		$payload = is_array( $payload ) ? $payload : array();
		$mobile  = rawurlencode( (string) $row['mobile'] );

		switch ( $row['kind'] ) {
			case 'contact':
				return $client->request_raw( 'POST', '/contacts', $payload );
			case 'consent':
				return $client->request_raw( 'POST', '/contacts/' . $mobile . '/consent', $payload );
			case 'segment_put':
				return $client->request_raw( 'PUT', '/segments/' . rawurlencode( (string) $payload['key'] ), My_SMS_WC_Segments::remote_body( $payload ) );
			case 'segment_delete':
				return $client->request_raw( 'DELETE', '/segments/' . rawurlencode( (string) $payload['key'] ) );
			case 'member_remove':
				return $client->request_raw( 'DELETE', '/segments/' . rawurlencode( (string) $payload['key'] ) . '/members/' . $mobile );
			case 'member_add':
				$path = '/segments/' . rawurlencode( (string) $payload['key'] ) . '/members';
				$body = array( 'members' => array( $payload['member'] ) );
				$raw  = $client->request_raw( 'POST', $path, $body );
				if ( 404 === (int) $raw['http'] ) {
					$put = $client->request_raw( 'PUT', '/segments/' . rawurlencode( (string) $payload['key'] ), My_SMS_WC_Segments::remote_body( My_SMS_WC_Segments::definition( (string) $payload['key'] ) ) );
					if ( 'ok' === My_SMS_WC_API_Client::classify( $put ) ) {
						$raw = $client->request_raw( 'POST', $path, $body );
					}
				}
				return $raw;
		}
		return array(
			'http'        => 400,
			'data'        => array(),
			'retry_after' => 0,
			'error'       => '',
		);
	}
}
