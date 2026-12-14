<?php
/**
 * Processes the sync outbox.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends outbox rows in id order. A failing mobile blocks only its own rows.
 */
class My_SMS_WC_Outbox_Runner {

	const MAX_ATTEMPTS = 8;

	/**
	 * Row store.
	 *
	 * @var object
	 */
	private $store;

	/**
	 * Callable( array $row ): array raw outcome.
	 *
	 * @var callable
	 */
	private $transport;

	/**
	 * Callable( array $row ): void, called after a row succeeded.
	 *
	 * @var callable|null
	 */
	private $on_done;

	/**
	 * Callable(): int, current time.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Time budget in seconds.
	 *
	 * @var int
	 */
	private $budget;

	/**
	 * Only process consent withdrawals (sync switched off).
	 *
	 * @var bool
	 */
	private $withdrawals_only;

	/**
	 * Constructor.
	 *
	 * @param object        $store     Row store.
	 * @param callable      $transport Sends a row, returns the raw outcome.
	 * @param callable|null $on_done   Called after success.
	 * @param callable|null $clock     Time source.
	 * @param int           $budget    Seconds per run.
	 * @param bool          $withdrawals_only Only process consent withdrawals.
	 */
	public function __construct( $store, $transport, $on_done = null, $clock = null, $budget = 40, $withdrawals_only = false ) {
		$this->withdrawals_only = (bool) $withdrawals_only;
		$this->store            = $store;
		$this->transport        = $transport;
		$this->on_done          = $on_done;
		$this->clock            = $clock ? $clock : 'time';
		$this->budget           = (int) $budget;
	}

	/**
	 * Seconds to wait after the nth failed attempt.
	 *
	 * @param int $attempts Attempts so far.
	 * @return int
	 */
	public static function backoff( $attempts ) {
		$steps = array( 60, 300, 900, 3600 );
		$index = max( 0, min( count( $steps ) - 1, (int) $attempts - 1 ) );
		return $steps[ $index ];
	}

	/**
	 * Seconds to wait before another try of a consent withdrawal: up to 24 hours.
	 *
	 * @param int $attempts Attempts so far.
	 * @return int
	 */
	public static function withdrawal_backoff( $attempts ) {
		if ( (int) $attempts <= 4 ) {
			return self::backoff( $attempts );
		}
		return (int) min( DAY_IN_SECONDS, HOUR_IN_SECONDS * pow( 2, (int) $attempts - 4 ) );
	}

	/**
	 * Whether a row withdraws consent.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return bool
	 */
	private static function is_withdrawal( array $row ) {
		return 'consent' === $row['kind'] && false !== strpos( (string) $row['payload'], '"action":"withdrawn"' );
	}

	/**
	 * Process due rows.
	 *
	 * @return array{processed:int,more:bool,halt:string}
	 */
	public function run() {
		$now       = (int) call_user_func( $this->clock );
		$deadline  = $now + $this->budget;
		$blocked   = array();
		$processed = 0;
		$halt      = '';
		$more      = false;
		$after     = 0;

		while ( true ) {
			$rows = $this->store->pending( $after, 100, $this->withdrawals_only );
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$after  = (int) $row['id'];
				$bucket = (string) $row['bucket'];
				if ( isset( $blocked[ $bucket ] ) ) {
					continue;
				}
				$now = (int) call_user_func( $this->clock );
				if ( $now >= $deadline ) {
					$more = true;
					break 2;
				}
				if ( strtotime( $row['next_at'] . ' UTC' ) > $now ) {
					$blocked[ $bucket ] = true;
					continue;
				}

				$raw     = call_user_func( $this->transport, $row );
				$outcome = My_SMS_WC_API_Client::classify( $raw );
				++$processed;

				if ( 'auth' === $outcome ) {
					$halt = 'auth';
					break 2;
				}
				if ( 'rate' === $outcome ) {
					$wait = max( 60, (int) $raw['retry_after'] );
					$this->store->update( (int) $row['id'], array( 'next_at' => gmdate( 'Y-m-d H:i:s', $now + $wait ) ) );
					$halt = 'rate';
					break 2;
				}
				$this->settle( $row, $outcome, $raw, $now, $blocked );
			}
		}

		return array(
			'processed' => $processed,
			'more'      => $more,
			'halt'      => $halt,
		);
	}

	/**
	 * Record the outcome of one row.
	 *
	 * @param array<string,mixed> $row     Row.
	 * @param string              $outcome   Outcome class.
	 * @param array<string,mixed> $raw     Raw outcome.
	 * @param int                 $now     Current time.
	 * @param array<string,bool>  $blocked Blocked buckets, updated here.
	 * @return void
	 */
	private function settle( array $row, $outcome, array $raw, $now, array &$blocked ) {
		$id       = (int) $row['id'];
		$attempts = (int) $row['attempts'] + 1;
		$bucket   = (string) $row['bucket'];
		$message  = $this->message( $raw );

		$withdrawal = self::is_withdrawal( $row );
		if ( 'ok' === $outcome || ( 'missing' === $outcome && ( $withdrawal || in_array( $row['kind'], array( 'member_remove', 'segment_delete' ), true ) ) ) ) {
			$this->store->update(
				$id,
				array(
					'status'     => 'done',
					'attempts'   => $attempts,
					'last_error' => '',
				)
			);
			if ( $this->on_done ) {
				call_user_func( $this->on_done, $row );
			}
			return;
		}

		if ( $withdrawal && in_array( $outcome, array( 'retry', 'reject', 'missing' ), true ) ) {
			$this->store->update(
				$id,
				array(
					'attempts'   => $attempts,
					'last_error' => $message,
					'next_at'    => gmdate( 'Y-m-d H:i:s', $now + self::withdrawal_backoff( $attempts ) ),
				)
			);
			$blocked[ $bucket ] = true;
			return;
		}

		if ( 'retry' === $outcome && $attempts < self::MAX_ATTEMPTS ) {
			$this->store->update(
				$id,
				array(
					'attempts'   => $attempts,
					'last_error' => $message,
					'next_at'    => gmdate( 'Y-m-d H:i:s', $now + self::backoff( $attempts ) ),
				)
			);
			$blocked[ $bucket ] = true;
			return;
		}

		$this->store->update(
			$id,
			array(
				'status'     => 'failed',
				'attempts'   => $attempts,
				'last_error' => $message,
			)
		);
		if ( 'contact' === $row['kind'] ) {
			$this->store->fail_dependents( $bucket, $id, 'contact_failed' );
			$blocked[ $bucket ] = true;
		}
	}

	/**
	 * Short failure text, without personal data.
	 *
	 * @param array<string,mixed> $raw Raw outcome.
	 * @return string
	 */
	private function message( array $raw ) {
		if ( ! empty( $raw['error'] ) ) {
			return substr( (string) $raw['error'], 0, 180 );
		}
		$http = isset( $raw['http'] ) ? (int) $raw['http'] : 0;
		return 'HTTP ' . $http;
	}
}
