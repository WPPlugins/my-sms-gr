<?php
/**
 * API result value object.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Outcome of one API call.
 *
 * Outcomes: sent, skipped (not sent, not an error), duplicate, failed.
 */
class My_SMS_WC_Result {

	const SENT      = 'sent';
	const SKIPPED   = 'skipped';
	const DUPLICATE = 'duplicate';
	const FAILED    = 'failed';

	/**
	 * Outcome constant.
	 *
	 * @var string
	 */
	public $outcome = self::FAILED;

	/**
	 * Machine readable reason.
	 *
	 * @var string
	 */
	public $code = '';

	/**
	 * Human readable message.
	 *
	 * @var string
	 */
	public $message = '';

	/**
	 * HTTP status, 0 for transport errors.
	 *
	 * @var int
	 */
	public $http_status = 0;

	/**
	 * Provider message id.
	 *
	 * @var string
	 */
	public $message_id = '';

	/**
	 * Whether a later retry can succeed.
	 *
	 * @var bool
	 */
	public $retryable = false;

	/**
	 * Seconds to wait before retrying, 0 for default.
	 *
	 * @var int
	 */
	public $retry_after = 0;

	/**
	 * True when the send may have gone through without confirmation.
	 *
	 * @var bool
	 */
	public $unconfirmed = false;

	/**
	 * Decoded response body.
	 *
	 * @var array<string,mixed>
	 */
	public $data = array();

	/**
	 * Create a result.
	 *
	 * @param string              $outcome Outcome constant.
	 * @param string              $code    Reason code.
	 * @param string              $message Message.
	 * @param array<string,mixed> $extra   Extra properties.
	 * @return self
	 */
	public static function make( $outcome, $code = '', $message = '', array $extra = array() ) {
		$result          = new self();
		$result->outcome = $outcome;
		$result->code    = $code;
		$result->message = $message;
		foreach ( $extra as $key => $value ) {
			if ( property_exists( $result, $key ) ) {
				$result->$key = $value;
			}
		}
		return $result;
	}

	/**
	 * Whether the message was accepted by the API.
	 *
	 * @return bool
	 */
	public function is_sent() {
		return self::SENT === $this->outcome;
	}

	/**
	 * Whether the call failed.
	 *
	 * @return bool
	 */
	public function is_failed() {
		return self::FAILED === $this->outcome;
	}
}
