<?php
/**
 * Customer notifications on order status changes.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queues and sends a message when an order reaches an enabled status.
 */
class My_SMS_WC_Order_Notifications {

	const HOOK         = 'my_sms_wc_send_order_message';
	const SENT_META    = '_my_sms_wc_sent_statuses';
	const MAX_ATTEMPTS = 3;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 4 );
		add_action( self::HOOK, array( __CLASS__, 'handle_send' ), 10, 3 );
		add_action( 'action_scheduler_init', array( __CLASS__, 'schedule_balance_check' ) );
		add_action( 'my_sms_wc_check_balance', array( __CLASS__, 'check_balance' ) );
	}

	/**
	 * Strip the wc- prefix from a status slug.
	 *
	 * @param string $status Status slug.
	 * @return string
	 */
	public static function normalize_status( $status ) {
		return 0 === strpos( (string) $status, 'wc-' ) ? substr( $status, 3 ) : (string) $status;
	}

	/**
	 * All order statuses, including custom ones.
	 *
	 * @return array<string,string> Slug without prefix => label.
	 */
	public static function statuses() {
		$statuses = array();
		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$slug = self::normalize_status( $slug );
			if ( 'checkout-draft' !== $slug ) {
				$statuses[ $slug ] = $label;
			}
		}
		return $statuses;
	}

	/**
	 * Saved configuration for one status.
	 *
	 * @param string $status   Status slug.
	 * @param string $language Order language code, empty for the main message.
	 * @return array{enabled:bool,message:string,viber_message:string,translations:array<string,string>,viber_translations:array<string,string>}
	 */
	public static function status_config( $status, $language = '' ) {
		$saved  = get_option( My_SMS_WC_Settings::OPTION_STATUSES, array() );
		$status = self::normalize_status( $status );
		$row    = is_array( $saved ) && isset( $saved[ $status ] ) && is_array( $saved[ $status ] ) ? $saved[ $status ] : array();

		$translations       = self::clean_translations( isset( $row['translations'] ) ? $row['translations'] : array() );
		$viber_translations = self::clean_translations( isset( $row['viber_translations'] ) ? $row['viber_translations'] : array() );

		$default       = My_SMS_WC_Template::default_message( $status );
		$message       = isset( $row['message'] ) && is_scalar( $row['message'] ) && '' !== trim( (string) $row['message'] ) ? (string) $row['message'] : $default;
		$viber_message = isset( $row['viber_message'] ) && is_scalar( $row['viber_message'] ) && '' !== trim( (string) $row['viber_message'] ) ? (string) $row['viber_message'] : $default;
		if ( '' !== $language && isset( $translations[ $language ] ) ) {
			$message = $translations[ $language ];
		}
		if ( '' !== $language && isset( $viber_translations[ $language ] ) ) {
			$viber_message = $viber_translations[ $language ];
		}

		return array(
			'enabled'            => ! empty( $row['enabled'] ),
			'message'            => $message,
			'viber_message'      => $viber_message,
			'translations'       => $translations,
			'viber_translations' => $viber_translations,
		);
	}

	/**
	 * Saved translations without empty or non-text entries.
	 *
	 * @param mixed $raw Saved translations.
	 * @return array<string,string>
	 */
	public static function clean_translations( $raw ) {
		$translations = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $code => $text ) {
				if ( is_scalar( $text ) && '' !== trim( (string) $text ) ) {
					$translations[ (string) $code ] = (string) $text;
				}
			}
		}
		return $translations;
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
		$to = self::normalize_status( $to );
		if ( in_array( $to, array( 'checkout-draft', 'auto-draft', 'trash' ), true ) ) {
			return;
		}
		$config = self::status_config( $to );
		if ( ! $config['enabled'] ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$sent = $order->get_meta( self::SENT_META );
		$sent = is_array( $sent ) ? $sent : array();
		if ( in_array( $to, $sent, true ) ) {
			return;
		}

		self::enqueue( self::HOOK, array( (int) $order->get_id(), $to, 1 ) );
	}

	/**
	 * Queue an async Action Scheduler job (or run inline when unavailable).
	 *
	 * @param string $hook Action hook.
	 * @param array  $args Scalar arguments.
	 * @return void
	 */
	public static function enqueue( $hook, array $args ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( $hook, $args, MY_SMS_WC_GROUP, true );
			return;
		}
		do_action_ref_array( $hook, $args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Callers only pass this plugin's own hooks.
	}

	/**
	 * Schedule a delayed Action Scheduler job.
	 *
	 * @param int    $delay Seconds from now.
	 * @param string $hook  Action hook.
	 * @param array  $args  Scalar arguments.
	 * @return void
	 */
	public static function schedule( $delay, $hook, array $args ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + max( 30, (int) $delay ), $hook, $args, MY_SMS_WC_GROUP, true );
		}
	}

	/**
	 * Action Scheduler job: send the status message for an order.
	 *
	 * @param int    $order_id Order id.
	 * @param string $status   Status slug.
	 * @param int    $attempt  Attempt number.
	 * @return void
	 */
	public static function handle_send( $order_id, $status, $attempt = 1 ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order ) {
			return;
		}
		$config = self::status_config( $status, My_SMS_WC_I18n::order_language( $order ) );
		if ( ! $config['enabled'] ) {
			return;
		}
		$done = $order->get_meta( self::SENT_META );
		$done = is_array( $done ) ? $done : array();
		if ( in_array( $status, $done, true ) ) {
			return;
		}

		$vars  = My_SMS_WC_Template::order_vars( $order );
		$text  = My_SMS_WC_Template::render( $config['message'], $vars );
		$viber = My_SMS_WC_Template::render( $config['viber_message'], $vars );
		$label = sprintf(
			/* translators: %s: order status name. */
			__( 'status "%s"', 'my-sms-gr' ),
			wc_get_order_status_name( $status )
		);

		$result = self::deliver(
			$order,
			$text,
			$label,
			(int) $attempt,
			array( self::HOOK, array( (int) $order->get_id(), (string) $status, (int) $attempt + 1 ) ),
			$viber
		);
		if ( $result->is_sent() || My_SMS_WC_Result::DUPLICATE === $result->outcome ) {
			$done[] = (string) $status;
			$order->update_meta_data( self::SENT_META, $done );
			$order->save_meta_data();
		}
	}

	/**
	 * Send a message to an order's customer and record the outcome as an order note.
	 *
	 * @param WC_Order    $order      Order.
	 * @param string      $text       Rendered SMS message.
	 * @param string      $label      Short description for the note.
	 * @param int         $attempt    Attempt number.
	 * @param array|null  $retry      Array of hook and next-attempt args, or null for no retries.
	 * @param string|null $viber_text Rendered Viber message, null to send the same text.
	 * @return My_SMS_WC_Result
	 */
	public static function deliver( $order, $text, $label, $attempt = 1, $retry = null, $viber_text = null ) {
		$phone = My_SMS_WC_Phone::from_order( $order );
		if ( null === $phone ) {
			$result = My_SMS_WC_Result::make( My_SMS_WC_Result::SKIPPED, 'invalid_phone', __( 'No valid Greek mobile number (69XXXXXXXX) on this order.', 'my-sms-gr' ) );
		} else {
			$sender = new My_SMS_WC_Sender();
			$args   = array( 'attempt' => $attempt );
			if ( null !== $viber_text ) {
				$args['viber_text'] = $viber_text;
			}
			$result = $sender->send( $phone, $text, $args );
		}

		$prefix = __( 'my-sms:', 'my-sms-gr' ) . ' ';
		if ( $result->is_sent() ) {
			My_SMS_WC_Notices::clear_failures();
			$note = sprintf(
				/* translators: 1: channel name, 2: label, 3: phone number, 4: message id. */
				__( '%1$s sent for %2$s to %3$s (message ID: %4$s).', 'my-sms-gr' ),
				self::channel_label(),
				$label,
				(string) $phone,
				'' !== $result->message_id ? $result->message_id : '-'
			);
			if ( $result->unconfirmed ) {
				$note .= ' ' . $result->message;
			}
		} elseif ( My_SMS_WC_Result::SKIPPED === $result->outcome ) {
			$note = sprintf(
				/* translators: 1: label, 2: reason. */
				__( 'Message for %1$s was not sent: %2$s', 'my-sms-gr' ),
				$label,
				$result->message
			);
		} elseif ( My_SMS_WC_Result::DUPLICATE === $result->outcome ) {
			$note = sprintf(
				/* translators: %s: label. */
				__( 'Message for %s was not sent again: the same text went to this number within the last hour.', 'my-sms-gr' ),
				$label
			);
		} else {
			$will_retry = $result->retryable && null !== $retry && $attempt < self::MAX_ATTEMPTS;
			if ( $will_retry ) {
				$delay = 'rate_limited' === $result->code ? max( 60, $result->retry_after ) : ( 1 === $attempt ? 300 : 1800 );
				self::schedule( $delay, $retry[0], $retry[1] );
				$note = sprintf(
					/* translators: 1: label, 2: error message, 3: seconds until retry. */
					__( 'Message for %1$s failed (%2$s). Retrying in about %3$d seconds.', 'my-sms-gr' ),
					$label,
					$result->message,
					$delay
				);
			} else {
				$note = sprintf(
					/* translators: 1: label, 2: error message. */
					__( 'Message for %1$s failed: %2$s', 'my-sms-gr' ),
					$label,
					$result->message
				);
				self::flag_failure( $result );
			}
		}

		$order->add_order_note( $prefix . $note, 0, false );
		return $result;
	}

	/**
	 * Raise an admin notice for failures that need merchant action.
	 *
	 * @param My_SMS_WC_Result $result Failed result.
	 * @return void
	 */
	public static function flag_failure( $result ) {
		switch ( $result->code ) {
			case 'insufficient_balance':
				if ( isset( $result->data['balance'] ) ) {
					set_transient( 'my_sms_wc_balance', (string) $result->data['balance'], HOUR_IN_SECONDS );
				}
				My_SMS_WC_Notices::add( 'insufficient_balance', __( 'A message was not sent because your balance is insufficient.', 'my-sms-gr' ) );
				break;
			case 'unauthorized':
				My_SMS_WC_Notices::add( 'unauthorized', __( 'The API token was rejected. Check the connection settings.', 'my-sms-gr' ) );
				break;
			case 'invalid_sender':
				My_SMS_WC_Notices::add( 'invalid_sender', __( 'The selected sender name is not valid any more. Choose another one in the connection settings.', 'my-sms-gr' ) );
				break;
		}
	}

	/**
	 * Human readable name of the configured channel.
	 *
	 * @return string
	 */
	public static function channel_label() {
		switch ( My_SMS_WC_Settings::get( 'channel', 'sms' ) ) {
			case 'viber':
				return __( 'Viber message', 'my-sms-gr' );
			case 'viber_sms':
				return __( 'Viber message with SMS fallback', 'my-sms-gr' );
			default:
				return __( 'SMS', 'my-sms-gr' );
		}
	}

	/**
	 * Schedule the daily balance check.
	 *
	 * @return void
	 */
	public static function schedule_balance_check() {
		if ( '' === My_SMS_WC_Settings::token() || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( 'my_sms_wc_check_balance', array(), MY_SMS_WC_GROUP ) ) {
			as_schedule_recurring_action( time() + 300, DAY_IN_SECONDS, 'my_sms_wc_check_balance', array(), MY_SMS_WC_GROUP );
		}
	}

	/**
	 * Action Scheduler job: refresh the cached balance.
	 *
	 * @return void
	 */
	public static function check_balance() {
		$client = new My_SMS_WC_API_Client();
		if ( $client->has_token() ) {
			$client->balance();
		}
	}
}
