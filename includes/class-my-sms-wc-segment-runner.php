<?php
/**
 * Chunked segment sync state machine.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pushes one segment at a time with sync_id chunks. complete:true is only
 * ever sent in the final call, after every chunk succeeded.
 */
class My_SMS_WC_Segment_Runner {

	const CHUNK        = 200;
	const MAX_ATTEMPTS = 3;

	/**
	 * Client with request_raw().
	 *
	 * @var object
	 */
	private $client;

	/**
	 * Callable( array $def, int $after, int $limit ): array{members:array,last:int,done:bool}.
	 *
	 * @var callable
	 */
	private $source;

	/**
	 * Callable( string $key ): array segment definition.
	 *
	 * @var callable
	 */
	private $definitions;

	/**
	 * Callable(): string unique id.
	 *
	 * @var callable
	 */
	private $uuid;

	/**
	 * Constructor.
	 *
	 * @param object   $client      Client.
	 * @param callable $source      Member source.
	 * @param callable $definitions Definition lookup.
	 * @param callable $uuid        Id generator.
	 */
	public function __construct( $client, $source, $definitions, $uuid ) {
		$this->client      = $client;
		$this->source      = $source;
		$this->definitions = $definitions;
		$this->uuid        = $uuid;
	}

	/**
	 * Fresh state for a run.
	 *
	 * @param string[] $keys Segment keys.
	 * @return array<string,mixed>
	 */
	public function start( array $keys ) {
		return array(
			'run_id'  => (string) call_user_func( $this->uuid ),
			'status'  => $keys ? 'running' : 'done',
			'started' => time(),
			'updated' => time(),
			'delay'   => 0,
			'keys'    => array_values( $keys ),
			'index'   => 0,
			'cur'     => $this->fresh_cursor(),
			'results' => array(),
		);
	}

	/**
	 * Empty per-segment cursor.
	 *
	 * @return array<string,mixed>
	 */
	private function fresh_cursor() {
		return array(
			'sync_id'   => (string) call_user_func( $this->uuid ),
			'put'       => false,
			'cursor'    => 0,
			'finish'    => false,
			'attempts'  => 0,
			'restarted' => false,
			'added'     => 0,
			'removed'   => 0,
			'skipped'   => array(),
			'members'   => 0,
		);
	}

	/**
	 * Do one unit of work.
	 *
	 * @param array<string,mixed> $state Run state.
	 * @return array<string,mixed> New state; status running means call again after delay seconds.
	 */
	public function step( array $state ) {
		$state['updated'] = time();
		$state['delay']   = 0;
		if ( 'running' !== $state['status'] ) {
			return $state;
		}
		if ( $state['index'] >= count( $state['keys'] ) ) {
			$state['status'] = 'done';
			return $state;
		}

		$key = (string) $state['keys'][ $state['index'] ];
		$def = call_user_func( $this->definitions, $key );
		if ( ! is_array( $def ) || ! $def ) {
			return $this->fail_key( $state, $key, 'definition_missing' );
		}
		$path = '/segments/' . rawurlencode( $key );
		$cur  = $state['cur'];

		if ( ! $cur['put'] ) {
			$raw = $this->client->request_raw( 'PUT', $path, My_SMS_WC_Segments::remote_body( $def ) );
			if ( 'ok' === My_SMS_WC_API_Client::classify( $raw ) ) {
				$state['cur']['put']      = true;
				$state['cur']['attempts'] = 0;
				return $state;
			}
			return $this->handle_failure( $state, $key, $raw, false );
		}

		if ( ! $cur['finish'] ) {
			$page    = call_user_func( $this->source, $def, (int) $cur['cursor'], self::CHUNK );
			$members = isset( $page['members'] ) ? $page['members'] : array();
			if ( $members ) {
				$raw = $this->client->request_raw(
					'PUT',
					$path . '/members',
					array(
						'members'  => $members,
						'sync_id'  => $cur['sync_id'],
						'complete' => false,
					)
				);
				if ( 'ok' !== My_SMS_WC_API_Client::classify( $raw ) ) {
					return $this->handle_failure( $state, $key, $raw, true );
				}
				$state['cur'] = $this->merge( $state['cur'], $raw );
			}
			$state['cur']['cursor']   = (int) $page['last'];
			$state['cur']['finish']   = (bool) $page['done'];
			$state['cur']['attempts'] = 0;
			return $state;
		}

		$raw = $this->client->request_raw(
			'PUT',
			$path . '/members',
			array(
				'members'  => array(),
				'sync_id'  => $cur['sync_id'],
				'complete' => true,
			)
		);
		if ( 'ok' !== My_SMS_WC_API_Client::classify( $raw ) ) {
			return $this->handle_failure( $state, $key, $raw, true );
		}
		$cur = $this->merge( $state['cur'], $raw );

		$state['results'][ $key ] = array(
			'status'  => 'ok',
			'error'   => '',
			'added'   => (int) $cur['added'],
			'removed' => (int) $cur['removed'],
			'skipped' => $cur['skipped'],
			'members' => (int) $cur['members'],
			'at'      => time(),
		);
		return $this->next_key( $state );
	}

	/**
	 * Fold a members response into the cursor totals.
	 *
	 * @param array<string,mixed> $cur Cursor.
	 * @param array<string,mixed> $raw Raw outcome.
	 * @return array<string,mixed>
	 */
	private function merge( array $cur, array $raw ) {
		$data            = $raw['data'];
		$cur['added']   += isset( $data['added'] ) ? (int) $data['added'] : 0;
		$cur['removed'] += isset( $data['removed'] ) ? (int) $data['removed'] : 0;
		if ( isset( $data['members'] ) ) {
			$cur['members'] = (int) $data['members'];
		}
		if ( isset( $data['skipped'] ) && is_array( $data['skipped'] ) ) {
			foreach ( $data['skipped'] as $skip ) {
				$reason                    = is_array( $skip ) && isset( $skip['reason'] ) ? (string) $skip['reason'] : 'other';
				$cur['skipped'][ $reason ] = ( isset( $cur['skipped'][ $reason ] ) ? $cur['skipped'][ $reason ] : 0 ) + 1;
			}
		}
		return $cur;
	}

	/**
	 * Decide what to do after a failed call.
	 *
	 * @param array<string,mixed> $state      State.
	 * @param string              $key        Segment key.
	 * @param array<string,mixed> $raw        Raw outcome.
	 * @param bool                $on_members Whether the call was a members call.
	 * @return array<string,mixed>
	 */
	private function handle_failure( array $state, $key, array $raw, $on_members ) {
		$class = My_SMS_WC_API_Client::classify( $raw );
		if ( 'auth' === $class ) {
			$state           = $this->fail_key( $state, $key, 'auth' );
			$state['status'] = 'done';
			return $state;
		}
		if ( 'missing' === $class && $on_members && ! $state['cur']['restarted'] ) {
			$state['cur']              = $this->fresh_cursor();
			$state['cur']['restarted'] = true;
			return $state;
		}
		if ( in_array( $class, array( 'retry', 'rate' ), true ) ) {
			++$state['cur']['attempts'];
			if ( $state['cur']['attempts'] < self::MAX_ATTEMPTS ) {
				$state['delay'] = 'rate' === $class ? max( 60, (int) $raw['retry_after'] ) : 30 * $state['cur']['attempts'];
				return $state;
			}
		}
		$message = ! empty( $raw['error'] ) ? (string) $raw['error'] : 'HTTP ' . (int) $raw['http'];
		if ( isset( $raw['data']['message'] ) && is_string( $raw['data']['message'] ) ) {
			$message .= ': ' . $raw['data']['message'];
		}
		return $this->fail_key( $state, $key, substr( $message, 0, 190 ) );
	}

	/**
	 * Record a failed segment and move on. No complete call is ever made for it.
	 *
	 * @param array<string,mixed> $state State.
	 * @param string              $key   Key.
	 * @param string              $error Error.
	 * @return array<string,mixed>
	 */
	private function fail_key( array $state, $key, $error ) {
		$state['results'][ $key ] = array(
			'status'  => 'failed',
			'error'   => $error,
			'added'   => (int) $state['cur']['added'],
			'removed' => (int) $state['cur']['removed'],
			'skipped' => $state['cur']['skipped'],
			'members' => (int) $state['cur']['members'],
			'at'      => time(),
		);
		return $this->next_key( $state );
	}

	/**
	 * Move to the next segment.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	private function next_key( array $state ) {
		++$state['index'];
		$state['cur'] = $this->fresh_cursor();
		if ( $state['index'] >= count( $state['keys'] ) ) {
			$state['status'] = 'done';
		}
		return $state;
	}
}
