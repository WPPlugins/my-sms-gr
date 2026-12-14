<?php
/**
 * Client for the my-sms.gr API v2.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around wp_remote_request for the my-sms.gr API.
 */
class My_SMS_WC_API_Client {

	/**
	 * API token.
	 *
	 * @var string
	 */
	private $token;

	/**
	 * API base URL without trailing slash.
	 *
	 * @var string
	 */
	private $base;

	/**
	 * Create a client.
	 *
	 * @param string|null $token API token, defaults to the saved one.
	 * @param string|null $base  API base URL, defaults to the configured one.
	 */
	public function __construct( $token = null, $base = null ) {
		$this->token = null === $token ? My_SMS_WC_Settings::token() : (string) $token;
		$this->base  = null === $base ? My_SMS_WC_Settings::api_base() : untrailingslashit( $base );
	}

	/**
	 * Whether a token is configured.
	 *
	 * @return bool
	 */
	public function has_token() {
		return '' !== $this->token;
	}

	/**
	 * Invalidate all cached API answers.
	 *
	 * @return void
	 */
	public static function flush_cache() {
		update_option( 'my_sms_wc_cache_version', (string) time(), false );
		delete_transient( 'my_sms_wc_balance' );
	}

	/**
	 * Cache key scoped to token, base and cache version.
	 *
	 * @param string $name Key suffix.
	 * @return string
	 */
	private function cache_key( $name ) {
		return 'my_sms_wc_' . $name . '_' . substr( md5( $this->token . '|' . $this->base . '|' . get_option( 'my_sms_wc_cache_version', '0' ) ), 0, 12 );
	}

	/**
	 * Fetch the account balance.
	 *
	 * @return My_SMS_WC_Result Balance in data['balance'] as a string.
	 */
	public function balance() {
		$result = $this->request( 'GET', '/balance' );
		if ( $result->is_sent() && isset( $result->data['balance'] ) ) {
			set_transient( 'my_sms_wc_balance', (string) $result->data['balance'], HOUR_IN_SECONDS );
		}
		return $result;
	}

	/**
	 * Fetch available sender names, cached for ten minutes.
	 *
	 * @param bool $force Bypass the cache.
	 * @return My_SMS_WC_Result Senders in data['sender_names'].
	 */
	public function sender_names( $force = false ) {
		$key = $this->cache_key( 'senders' );
		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) ) {
				return My_SMS_WC_Result::make( My_SMS_WC_Result::SENT, 'cached', '', array( 'data' => $cached ) );
			}
		}
		$result = $this->request( 'GET', '/sender-names' );
		if ( $result->is_sent() ) {
			set_transient( $key, $result->data, 10 * MINUTE_IN_SECONDS );
		}
		return $result;
	}

	/**
	 * Short id of the first available sender, 0 when none could be loaded.
	 *
	 * @return int
	 */
	public function default_sender_id() {
		$result = $this->sender_names();
		if ( $result->is_sent() && ! empty( $result->data['sender_names'][0]['short_id'] ) ) {
			return absint( $result->data['sender_names'][0]['short_id'] );
		}
		return 0;
	}

	/**
	 * Send a message.
	 *
	 * @param array<string,mixed> $payload Request body.
	 * @return My_SMS_WC_Result
	 */
	public function send( array $payload ) {
		return $this->request( 'POST', '/sms', $payload );
	}

	/**
	 * Check whether the API supports marketing messages (blacklist endpoint).
	 *
	 * @param bool $force Bypass the cache.
	 * @return string yes, no, unauthorized or unknown.
	 */
	public function supports_marketing( $force = false ) {
		$key = $this->cache_key( 'marketing' );
		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( in_array( $cached, array( 'yes', 'no' ), true ) ) {
				return $cached;
			}
		}
		$result = $this->request( 'GET', '/blacklist?per_page=1' );
		if ( 200 === $result->http_status ) {
			set_transient( $key, 'yes', HOUR_IN_SECONDS );
			return 'yes';
		}
		if ( 404 === $result->http_status ) {
			set_transient( $key, 'no', HOUR_IN_SECONDS );
			return 'no';
		}
		return 401 === $result->http_status ? 'unauthorized' : 'unknown';
	}

	/**
	 * Perform an API request and map it to a result.
	 *
	 * @param string                   $method HTTP method.
	 * @param string                   $path   Path beginning with a slash.
	 * @param array<string,mixed>|null $body   JSON body.
	 * @return My_SMS_WC_Result
	 */
	public function request( $method, $path, $body = null ) {
		if ( ! $this->has_token() ) {
			return My_SMS_WC_Result::make( My_SMS_WC_Result::FAILED, 'no_token', __( 'No API token is configured.', 'my-sms-gr' ) );
		}

		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->token,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base . $path, $args );
		return self::parse_response( $response );
	}

	/**
	 * Perform an API request and return the raw outcome, for the contact and segment sync.
	 *
	 * Unlike request(), every 2xx answer (200, 201) is a success and the body is returned as is.
	 *
	 * @param string                   $method HTTP method.
	 * @param string                   $path   Path beginning with a slash.
	 * @param array<string,mixed>|null $body   JSON body.
	 * @return array{http:int,data:array<string,mixed>,retry_after:int,error:string}
	 */
	public function request_raw( $method, $path, $body = null ) {
		if ( ! $this->has_token() ) {
			return array(
				'http'        => 0,
				'data'        => array(),
				'retry_after' => 0,
				'error'       => 'no_token',
			);
		}

		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->token,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( $this->base . $path, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'http'        => 0,
				'data'        => array(),
				'retry_after' => 0,
				'error'       => $response->get_error_message(),
			);
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'http'        => (int) wp_remote_retrieve_response_code( $response ),
			'data'        => is_array( $data ) ? $data : array(),
			'retry_after' => (int) wp_remote_retrieve_header( $response, 'retry-after' ),
			'error'       => '',
		);
	}

	/**
	 * Classify a raw outcome: ok, auth, rate, retry, missing or reject.
	 *
	 * @param array<string,mixed> $raw Outcome of request_raw().
	 * @return string
	 */
	public static function classify( array $raw ) {
		$http = isset( $raw['http'] ) ? (int) $raw['http'] : 0;
		if ( isset( $raw['error'] ) && '' !== $raw['error'] ) {
			return 'no_token' === $raw['error'] ? 'auth' : 'retry';
		}
		if ( $http >= 200 && $http < 300 ) {
			return 'ok';
		}
		if ( 401 === $http || 403 === $http ) {
			return 'auth';
		}
		if ( 429 === $http ) {
			return 'rate';
		}
		if ( $http >= 500 || 0 === $http ) {
			return 'retry';
		}
		if ( 404 === $http ) {
			return 'missing';
		}
		return 'reject';
	}

	/**
	 * Map a wp_remote_* response to a result.
	 *
	 * @param array<string,mixed>|WP_Error $response Response.
	 * @return My_SMS_WC_Result
	 */
	public static function parse_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return My_SMS_WC_Result::make(
				My_SMS_WC_Result::FAILED,
				'network',
				$response->get_error_message(),
				array(
					'retryable'   => true,
					'unconfirmed' => true,
				)
			);
		}

		$http = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : array();
		$text = isset( $data['message'] ) && is_string( $data['message'] ) ? $data['message'] : '';
		$base = array(
			'http_status' => $http,
			'data'        => $data,
		);
		$id   = isset( $data['message_id'] ) ? (string) $data['message_id'] : '';

		if ( $http >= 200 && $http < 300 ) {
			$status = isset( $data['status'] ) ? (string) $data['status'] : '';
			if ( 'blacklisted' === $status ) {
				return My_SMS_WC_Result::make( My_SMS_WC_Result::SKIPPED, 'blacklisted', __( 'The number is on the blacklist (unsubscribed); not sent and not charged.', 'my-sms-gr' ), array_merge( $base, array( 'message_id' => $id ) ) );
			}
			if ( ! in_array( $status, array( '', 'success', 'pending', 'verified' ), true ) ) {
				return My_SMS_WC_Result::make( My_SMS_WC_Result::FAILED, 'unexpected_status', '' !== $text ? $text : $status, $base );
			}
			return My_SMS_WC_Result::make( My_SMS_WC_Result::SENT, 'ok', $text, array_merge( $base, array( 'message_id' => $id ) ) );
		}

		switch ( $http ) {
			case 401:
				return My_SMS_WC_Result::make( My_SMS_WC_Result::FAILED, 'unauthorized', __( 'Invalid API token.', 'my-sms-gr' ), $base );
			case 402:
				return My_SMS_WC_Result::make( My_SMS_WC_Result::FAILED, 'insufficient_balance', __( 'Insufficient balance.', 'my-sms-gr' ), $base );
			case 400:
				$detail = isset( $data['details'] ) && is_string( $data['details'] ) ? $data['details'] : '';
				return My_SMS_WC_Result::make( My_SMS_WC_Result::FAILED, 'invalid_sender', trim( $text . ' ' . $detail ), $base );
			case 422:
				return My_SMS_WC_Result::make( My_SMS_WC_Result::FAILED, 'validation', self::flatten_errors( $data ), $base );
			case 429:
				if ( 0 === stripos( $text, 'Spam detected' ) || isset( $data['duplicate_count'] ) ) {
					return My_SMS_WC_Result::make( My_SMS_WC_Result::DUPLICATE, 'duplicate', __( 'The same text was already sent to this number within the last hour.', 'my-sms-gr' ), $base );
				}
				$retry = (int) wp_remote_retrieve_header( $response, 'retry-after' );
				return My_SMS_WC_Result::make(
					My_SMS_WC_Result::FAILED,
					'rate_limited',
					__( 'API rate limit reached.', 'my-sms-gr' ),
					array_merge(
						$base,
						array(
							'retryable'   => true,
							'retry_after' => $retry > 0 ? $retry : 60,
						)
					)
				);
		}

		if ( $http >= 500 ) {
			return My_SMS_WC_Result::make( My_SMS_WC_Result::FAILED, 'server_error', '' !== $text ? $text : __( 'The API is temporarily unavailable.', 'my-sms-gr' ), array_merge( $base, array( 'retryable' => true ) ) );
		}

		return My_SMS_WC_Result::make( My_SMS_WC_Result::FAILED, 'http_' . $http, '' !== $text ? $text : __( 'Unexpected API response.', 'my-sms-gr' ), $base );
	}

	/**
	 * Flatten a 422 validation error body to one line.
	 *
	 * @param array<string,mixed> $data Decoded body.
	 * @return string
	 */
	private static function flatten_errors( array $data ) {
		$parts = array();
		if ( isset( $data['errors'] ) && is_array( $data['errors'] ) ) {
			foreach ( $data['errors'] as $field => $messages ) {
				$parts[] = $field . ': ' . implode( ' ', array_map( 'strval', (array) $messages ) );
			}
		}
		return $parts ? implode( '; ', $parts ) : __( 'The API rejected the request.', 'my-sms-gr' );
	}
}
