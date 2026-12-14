<?php
/**
 * Public API for sending transactional messages from other plugins.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Backs the my_sms_send() function and the my_sms_send action.
 */
class My_SMS_WC_Public_API {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'my_sms_send', array( __CLASS__, 'handle_action' ), 10, 3 );
	}

	/**
	 * Action callback: do_action( 'my_sms_send', $to, $message, $args ).
	 *
	 * @param string              $to      Recipient mobile number.
	 * @param string              $message Message text.
	 * @param array<string,mixed> $args    Options, see send().
	 * @return void
	 */
	public static function handle_action( $to = '', $message = '', $args = array() ) {
		self::send( $to, $message, $args );
	}

	/**
	 * Send a transactional message.
	 *
	 * @param mixed                     $to      Recipient mobile number.
	 * @param mixed                     $message Message text.
	 * @param mixed                     $args    Options: channel, sender_id, country, context.
	 * @param My_SMS_WC_API_Client|null $client  API client, used by tests only.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function send( $to, $message, $args = array(), $client = null ) {
		$request = self::clean_request(
			array(
				'to'      => $to,
				'message' => $message,
				'args'    => $args,
			)
		);

		/**
		 * Filters a send request before it reaches the API.
		 *
		 * Return a WP_Error to cancel the send.
		 *
		 * @param array $request Array with to, message and args keys.
		 */
		$request = apply_filters( 'my_sms_pre_send', $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public API name requested by the spec.

		if ( is_wp_error( $request ) ) {
			return $request;
		}
		if ( ! is_array( $request ) ) {
			return new WP_Error( 'my_sms_invalid_request', __( 'The message request was rejected by a filter.', 'my-sms-gr' ) );
		}

		$request = self::clean_request( $request );
		$args    = $request['args'];
		$channel = in_array( $args['channel'], My_SMS_WC_Settings::channels(), true ) ? $args['channel'] : null;
		$sender  = $args['sender_id'] > 0 ? $args['sender_id'] : null;
		$client  = null === $client ? new My_SMS_WC_API_Client() : $client;

		$sender_obj = new My_SMS_WC_Sender( $client, $channel, $sender );
		$result     = $sender_obj->send(
			$request['to'],
			$request['message'],
			array(
				'marketing' => false,
				'attempt'   => 1,
				'country'   => $args['country'],
			)
		);

		if ( $result->is_sent() ) {
			$response = array(
				'status'      => 'sent',
				'to'          => (string) My_SMS_WC_Phone::normalize( $request['to'], $args['country'] ),
				'message_id'  => $result->message_id,
				'channel'     => null === $channel ? (string) My_SMS_WC_Settings::get( 'channel', 'sms' ) : $channel,
				'unconfirmed' => (bool) $result->unconfirmed,
				'code'        => $result->code,
			);
		} else {
			if ( $result->is_failed() ) {
				My_SMS_WC_Order_Notifications::flag_failure( $result );
			}
			$response = new WP_Error(
				$result->code,
				$result->message,
				array(
					'outcome'     => $result->outcome,
					'http_status' => $result->http_status,
				)
			);
		}

		/**
		 * Filters the outcome of my_sms_send().
		 *
		 * @param array|WP_Error $response Success array or WP_Error.
		 * @param string         $to       Recipient as sent.
		 * @param string         $message  Message text as sent.
		 * @param array          $args     Cleaned options.
		 */
		return apply_filters( 'my_sms_sent', $response, $request['to'], $request['message'], $request['args'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public API name requested by the spec.
	}

	/**
	 * Sanitise a request and drop options that must never be set from outside.
	 *
	 * @param array<string,mixed> $request Array with to, message and args keys.
	 * @return array{to:string,message:string,args:array<string,mixed>}
	 */
	private static function clean_request( array $request ) {
		$to   = isset( $request['to'] ) && is_scalar( $request['to'] ) ? sanitize_text_field( (string) $request['to'] ) : '';
		$text = isset( $request['message'] ) ? self::sanitize_message( $request['message'] ) : '';
		$args = isset( $request['args'] ) && is_array( $request['args'] ) ? $request['args'] : array();

		unset( $args['marketing'], $args['unsubscribe_link'] );

		$args = array_merge(
			array(
				'channel'   => '',
				'sender_id' => 0,
				'country'   => '',
				'context'   => '',
			),
			$args
		);

		$args['channel']   = is_scalar( $args['channel'] ) ? sanitize_key( (string) $args['channel'] ) : '';
		$args['sender_id'] = is_scalar( $args['sender_id'] ) ? absint( $args['sender_id'] ) : 0;
		$args['country']   = is_scalar( $args['country'] ) ? strtoupper( substr( sanitize_key( (string) $args['country'] ), 0, 2 ) ) : '';
		$args['context']   = is_scalar( $args['context'] ) ? sanitize_key( (string) $args['context'] ) : '';

		return array(
			'to'      => $to,
			'message' => $text,
			'args'    => $args,
		);
	}

	/**
	 * Clean message text while keeping it plain text.
	 *
	 * Deliberately not sanitize_textarea_field(): that function turns "<" into an
	 * HTML entity and removes percent-encoded octets, which would corrupt SMS text
	 * and links. The text is never rendered as HTML here.
	 *
	 * @param mixed $text Raw text.
	 * @return string
	 */
	public static function sanitize_message( $text ) {
		if ( ! is_scalar( $text ) ) {
			return '';
		}
		$text = wp_check_invalid_utf8( (string) $text );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
		return trim( (string) $text );
	}
}
