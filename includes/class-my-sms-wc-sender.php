<?php
/**
 * Message sender.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the API payload for the configured channel and sends it.
 */
class My_SMS_WC_Sender {

	/**
	 * API client.
	 *
	 * @var My_SMS_WC_API_Client
	 */
	private $client;

	/**
	 * Channel: sms, viber or viber_sms.
	 *
	 * @var string
	 */
	private $channel;

	/**
	 * Sender (short) id, 0 when unset.
	 *
	 * @var int
	 */
	private $sender_id;

	/**
	 * Create a sender.
	 *
	 * @param My_SMS_WC_API_Client|null $client    API client.
	 * @param string|null               $channel   Channel override.
	 * @param int|null                  $sender_id Sender id override.
	 */
	public function __construct( $client = null, $channel = null, $sender_id = null ) {
		$this->client    = null === $client ? new My_SMS_WC_API_Client() : $client;
		$channel         = null === $channel ? (string) My_SMS_WC_Settings::get( 'channel', 'sms' ) : $channel;
		$this->channel   = in_array( $channel, My_SMS_WC_Settings::channels(), true ) ? $channel : 'sms';
		$this->sender_id = null === $sender_id ? absint( My_SMS_WC_Settings::get( 'sender_id' ) ) : absint( $sender_id );
	}

	/**
	 * Build the request body.
	 *
	 * @param string      $phone      Normalised mobile number.
	 * @param string      $text       SMS text.
	 * @param bool        $marketing  Whether this is a marketing message.
	 * @param string|null $viber_text Viber text, null to reuse the SMS text.
	 * @return array<string,mixed>
	 */
	public function build_payload( $phone, $text, $marketing = false, $viber_text = null ) {
		$payload = array( 'mobile' => $phone );
		$viber   = null === $viber_text ? $text : $viber_text;

		if ( 'sms' === $this->channel ) {
			$payload['gateway']  = 1;
			$payload['sms_text'] = $text;
		} elseif ( 'viber' === $this->channel ) {
			$payload['gateway']    = 2;
			$payload['viber_text'] = $viber;
			$payload['timeout']    = 3600;
		} else {
			$payload['gateway']        = 2;
			$payload['backup_gateway'] = 1;
			$payload['viber_text']     = $viber;
			$payload['sms_text']       = $text;
			$payload['timeout']        = 3600;
		}

		if ( $this->sender_id > 0 ) {
			$payload['sender_id'] = $this->sender_id;
		}
		if ( $marketing ) {
			$payload['marketing']        = true;
			$payload['unsubscribe_link'] = true;
		}

		/**
		 * Filters the API payload before sending.
		 *
		 * @param array  $payload   Request body.
		 * @param string $channel   Channel.
		 * @param bool   $marketing Marketing flag.
		 */
		$payload = apply_filters( 'my_sms_wc_payload', $payload, $this->channel, $marketing );

		if ( ! $marketing && is_array( $payload ) ) {
			unset( $payload['marketing'], $payload['unsubscribe_link'] );
		}

		return $payload;
	}

	/**
	 * Send one message.
	 *
	 * @param string $phone   Raw or normalised phone number.
	 * @param string $text    SMS text (also the Viber text when no separate one is given).
	 * @param array  $args    Options: marketing (bool), attempt (int), country (string), viber_text (string).
	 * @return My_SMS_WC_Result
	 */
	public function send( $phone, $text, array $args = array() ) {
		$args   = array_merge(
			array(
				'marketing' => false,
				'attempt'   => 1,
				'country'   => '',
			),
			$args
		);
		$normal = My_SMS_WC_Phone::normalize( $phone, $args['country'] );
		$text   = trim( (string) $text );
		$viber  = isset( $args['viber_text'] ) ? trim( (string) $args['viber_text'] ) : '';
		if ( '' === $viber ) {
			$viber = $text;
		}

		if ( null === $normal ) {
			return My_SMS_WC_Result::make( My_SMS_WC_Result::SKIPPED, 'invalid_phone', __( 'No valid Greek mobile number (69XXXXXXXX) is available.', 'my-sms-gr' ) );
		}

		$used = array();
		if ( 'viber' !== $this->channel ) {
			$used[] = $text;
		}
		if ( 'sms' !== $this->channel ) {
			$used[] = $viber;
		}
		$max = My_SMS_WC_Counter::max_length( (bool) $args['marketing'] );
		foreach ( $used as $candidate ) {
			if ( '' === $candidate ) {
				return My_SMS_WC_Result::make( My_SMS_WC_Result::SKIPPED, 'empty_message', __( 'The message is empty.', 'my-sms-gr' ) );
			}
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $candidate ) : strlen( $candidate );
			if ( $length > $max ) {
				return My_SMS_WC_Result::make(
					My_SMS_WC_Result::FAILED,
					'too_long',
					sprintf(
						/* translators: %d: character limit for this kind of message. */
						__( 'The message is longer than the %d character limit.', 'my-sms-gr' ),
						$max
					)
				);
			}
		}

		if ( $this->sender_id <= 0 ) {
			$this->sender_id = $this->client->default_sender_id();
		}

		$result = $this->client->send( $this->build_payload( $normal, $text, (bool) $args['marketing'], $viber ) );

		if ( My_SMS_WC_Result::DUPLICATE === $result->outcome && (int) $args['attempt'] > 1 ) {
			$result->outcome     = My_SMS_WC_Result::SENT;
			$result->code        = 'sent_unconfirmed';
			$result->unconfirmed = true;
			$result->message     = __( 'Probably already sent by an earlier attempt that timed out.', 'my-sms-gr' );
		}
		return $result;
	}
}
