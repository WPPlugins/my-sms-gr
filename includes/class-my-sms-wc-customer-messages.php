<?php
/**
 * Customer messages that are not tied to an order status.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Message for a note to the customer and welcome message for a new account.
 */
class My_SMS_WC_Customer_Messages {

	const HOOK_NOTE         = 'my_sms_wc_send_customer_note';
	const HOOK_WELCOME      = 'my_sms_wc_send_welcome_message';
	const NOTE_META         = '_my_sms_wc_notes_sent';
	const WELCOME_SENT_META = '_my_sms_wc_welcome_sent';
	const WELCOME_LOG_META  = '_my_sms_wc_welcome_result';
	const MAX_ATTEMPTS      = 3;
	const NOTE_MAX_LENGTH   = 300;
	const NOTE_HASH_LIMIT   = 50;
	const WELCOME_DELAY     = 30;

	/**
	 * Message types.
	 *
	 * @return array<string,array{label:string,description:string}>
	 */
	public static function events() {
		return array(
			'customer_note' => array(
				'label'       => __( 'Note to customer', 'my-sms-gr' ),
				'description' => __( 'Sent when you add an order note with "Note to customer". Notes that are private are never sent.', 'my-sms-gr' ),
			),
			'welcome'       => array(
				'label'       => __( 'Welcome message', 'my-sms-gr' ),
				'description' => __( 'Sent once to a new customer account when it has a Greek mobile number in the billing phone (for example an account created at checkout).', 'my-sms-gr' ),
			),
		);
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_new_customer_note', array( __CLASS__, 'on_customer_note' ) );
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'on_customer_created' ), 20, 1 );
		add_action( self::HOOK_NOTE, array( __CLASS__, 'handle_note' ), 10, 3 );
		add_action( self::HOOK_WELCOME, array( __CLASS__, 'handle_welcome' ), 10, 3 );
	}

	/**
	 * Saved configuration for one message type.
	 *
	 * @param string $event    Event key.
	 * @param string $language Language code, empty for the main message.
	 * @return array{enabled:bool,message:string,viber_message:string,translations:array<string,string>,viber_translations:array<string,string>}
	 */
	public static function config( $event, $language = '' ) {
		$saved = get_option( My_SMS_WC_Settings::OPTION_EVENTS, array() );
		$row   = is_array( $saved ) && isset( $saved[ $event ] ) && is_array( $saved[ $event ] ) ? $saved[ $event ] : array();

		$translations       = My_SMS_WC_Order_Notifications::clean_translations( isset( $row['translations'] ) ? $row['translations'] : array() );
		$viber_translations = My_SMS_WC_Order_Notifications::clean_translations( isset( $row['viber_translations'] ) ? $row['viber_translations'] : array() );

		$default       = My_SMS_WC_Template::default_customer_event_message( $event );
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
	 * Plain single-line text of a note, shortened for a message.
	 *
	 * @param mixed $note Raw note.
	 * @return string
	 */
	public static function clean_note( $note ) {
		if ( ! is_scalar( $note ) ) {
			return '';
		}
		$text = wp_strip_all_tags( html_entity_decode( (string) $note, ENT_QUOTES, 'UTF-8' ) );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > self::NOTE_MAX_LENGTH ) {
			$text = mb_substr( $text, 0, self::NOTE_MAX_LENGTH - 3 ) . '...';
		}
		return $text;
	}

	/**
	 * Fingerprint of a note, used to send each note once.
	 *
	 * @param string $note Clean note text.
	 * @return string
	 */
	private static function note_hash( $note ) {
		return md5( $note );
	}

	/**
	 * A "note to customer" was added to an order.
	 *
	 * @param array<string,mixed> $data Array with order_id and customer_note.
	 * @return void
	 */
	public static function on_customer_note( $data ) {
		if ( ! is_array( $data ) || empty( $data['order_id'] ) || ! isset( $data['customer_note'] ) ) {
			return;
		}
		$config = self::config( 'customer_note' );
		if ( ! $config['enabled'] ) {
			return;
		}
		$note = self::clean_note( $data['customer_note'] );
		if ( '' === $note || 0 === strpos( $note, 'my-sms:' ) || 0 === strpos( $note, __( 'my-sms:', 'my-sms-gr' ) ) ) {
			return;
		}
		$order = wc_get_order( absint( $data['order_id'] ) );
		if ( ! $order || self::note_was_sent( $order, $note ) ) {
			return;
		}

		My_SMS_WC_Order_Notifications::enqueue( self::HOOK_NOTE, array( (int) $order->get_id(), $note, 1 ) );
	}

	/**
	 * Whether this note text was already sent for the order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $note  Clean note text.
	 * @return bool
	 */
	private static function note_was_sent( $order, $note ) {
		$sent = $order->get_meta( self::NOTE_META );
		return is_array( $sent ) && in_array( self::note_hash( $note ), $sent, true );
	}

	/**
	 * Action Scheduler job: send a note to the customer.
	 *
	 * @param int    $order_id Order id.
	 * @param string $note     Clean note text.
	 * @param int    $attempt  Attempt number.
	 * @return void
	 */
	public static function handle_note( $order_id, $note, $attempt = 1 ) {
		$order = wc_get_order( (int) $order_id );
		$note  = self::clean_note( $note );
		if ( ! $order || '' === $note ) {
			return;
		}
		$config = self::config( 'customer_note', My_SMS_WC_I18n::order_language( $order ) );
		if ( ! $config['enabled'] || self::note_was_sent( $order, $note ) ) {
			return;
		}

		$vars         = My_SMS_WC_Template::order_vars( $order );
		$vars['note'] = $note;
		$text         = My_SMS_WC_Template::render( $config['message'], $vars );
		$viber        = My_SMS_WC_Template::render( $config['viber_message'], $vars );

		$result = My_SMS_WC_Order_Notifications::deliver(
			$order,
			$text,
			__( 'a note to the customer', 'my-sms-gr' ),
			(int) $attempt,
			array( self::HOOK_NOTE, array( (int) $order->get_id(), $note, (int) $attempt + 1 ) ),
			$viber
		);
		if ( $result->is_sent() || My_SMS_WC_Result::DUPLICATE === $result->outcome ) {
			$sent = $order->get_meta( self::NOTE_META );
			$sent = is_array( $sent ) ? $sent : array();

			$sent[] = self::note_hash( $note );
			$order->update_meta_data( self::NOTE_META, array_slice( $sent, -self::NOTE_HASH_LIMIT ) );
			$order->save_meta_data();
		}
	}

	/**
	 * A customer account was created.
	 *
	 * The billing phone is saved after this hook fires during checkout, so the
	 * message is sent by a delayed job. The language is captured now because the
	 * job runs outside the visitor's request.
	 *
	 * @param int $customer_id User id.
	 * @return void
	 */
	public static function on_customer_created( $customer_id ) {
		$customer_id = absint( $customer_id );
		$config      = self::config( 'welcome' );
		if ( 0 === $customer_id || ! $config['enabled'] || get_user_meta( $customer_id, self::WELCOME_SENT_META, true ) ) {
			return;
		}
		My_SMS_WC_Order_Notifications::schedule( self::WELCOME_DELAY, self::HOOK_WELCOME, array( $customer_id, My_SMS_WC_I18n::current_language(), 1 ) );
	}

	/**
	 * Variables for the welcome message.
	 *
	 * @param int $customer_id User id.
	 * @return array<string,string>
	 */
	public static function welcome_vars( $customer_id ) {
		$first = (string) get_user_meta( $customer_id, 'billing_first_name', true );
		$last  = (string) get_user_meta( $customer_id, 'billing_last_name', true );
		if ( '' === $first && '' === $last ) {
			$first = (string) get_user_meta( $customer_id, 'first_name', true );
			$last  = (string) get_user_meta( $customer_id, 'last_name', true );
		}
		return array(
			'first_name' => $first,
			'last_name'  => $last,
			'shop_name'  => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'shop_url'   => home_url( '/' ),
		);
	}

	/**
	 * Action Scheduler job: send the welcome message once.
	 *
	 * @param int    $customer_id User id.
	 * @param string $language    Language code captured at registration.
	 * @param int    $attempt     Attempt number.
	 * @return void
	 */
	public static function handle_welcome( $customer_id, $language = '', $attempt = 1 ) {
		$customer_id = absint( $customer_id );
		$language    = My_SMS_WC_I18n::sanitize_code( $language );
		$config      = self::config( 'welcome', $language );
		if ( 0 === $customer_id || ! $config['enabled'] || get_user_meta( $customer_id, self::WELCOME_SENT_META, true ) ) {
			return;
		}

		$phone = My_SMS_WC_Phone::normalize( (string) get_user_meta( $customer_id, 'billing_phone', true ), (string) get_user_meta( $customer_id, 'billing_country', true ) );
		if ( null === $phone ) {
			$result = My_SMS_WC_Result::make( My_SMS_WC_Result::SKIPPED, 'invalid_phone', __( 'No valid Greek mobile number (69XXXXXXXX) on this account.', 'my-sms-gr' ) );
		} else {
			$vars   = self::welcome_vars( $customer_id );
			$text   = My_SMS_WC_Template::render( $config['message'], $vars );
			$viber  = My_SMS_WC_Template::render( $config['viber_message'], $vars );
			$sender = new My_SMS_WC_Sender();
			$result = $sender->send(
				$phone,
				$text,
				array(
					'attempt'    => (int) $attempt,
					'viber_text' => $viber,
				)
			);
		}

		if ( $result->is_sent() ) {
			My_SMS_WC_Notices::clear_failures();
		}
		if ( $result->is_sent() || My_SMS_WC_Result::DUPLICATE === $result->outcome ) {
			update_user_meta( $customer_id, self::WELCOME_SENT_META, time() );
		} elseif ( My_SMS_WC_Result::FAILED === $result->outcome ) {
			if ( $result->retryable && (int) $attempt < self::MAX_ATTEMPTS ) {
				$delay = 'rate_limited' === $result->code ? max( 60, $result->retry_after ) : ( 1 === (int) $attempt ? 300 : 1800 );
				My_SMS_WC_Order_Notifications::schedule( $delay, self::HOOK_WELCOME, array( $customer_id, $language, (int) $attempt + 1 ) );
			} else {
				My_SMS_WC_Order_Notifications::flag_failure( $result );
			}
		}

		update_user_meta(
			$customer_id,
			self::WELCOME_LOG_META,
			array(
				'outcome' => $result->outcome,
				'code'    => $result->code,
				'message' => $result->message,
				'time'    => time(),
			)
		);
	}
}
