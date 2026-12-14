<?php
/**
 * Database access of the sync outbox.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the outbox table.
 */
class My_SMS_WC_Outbox_Store {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public function table() {
		global $wpdb;
		return $wpdb->prefix . 'my_sms_wc_outbox';
	}

	/**
	 * Insert a row.
	 *
	 * @param string              $kind    Row kind.
	 * @param string              $bucket  Ordering bucket (a mobile or seg:<key>).
	 * @param string              $mobile  Mobile or empty.
	 * @param array<string,mixed> $payload Payload.
	 * @return int Row id.
	 */
	public function insert( $kind, $bucket, $mobile, array $payload ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Plugin owned table.
			$this->table(),
			array(
				'kind'       => $kind,
				'bucket'     => $bucket,
				'mobile'     => $mobile,
				'payload'    => wp_json_encode( $payload ),
				'status'     => 'pending',
				'attempts'   => 0,
				'next_at'    => $now,
				'last_error' => '',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Pending rows after an id, oldest first.
	 *
	 * @param int  $after_id    Last seen id.
	 * @param int  $limit       Maximum rows.
	 * @param bool $withdrawals Only consent withdrawals.
	 * @return array<int,array<string,mixed>>
	 */
	public function pending( $after_id, $limit, $withdrawals = false ) {
		global $wpdb;
		if ( $withdrawals ) {
			$like = '%' . $wpdb->esc_like( '"action":"withdrawn"' ) . '%';
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND kind = %s AND payload LIKE %s AND id > %d ORDER BY id ASC LIMIT %d', $this->table(), 'pending', 'consent', $like, (int) $after_id, (int) $limit ), ARRAY_A );  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
			return is_array( $rows ) ? $rows : array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND id > %d ORDER BY id ASC LIMIT %d', $this->table(), 'pending', (int) $after_id, (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Whether any pending row is due now.
	 *
	 * @return bool
	 */
	public function has_due() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND next_at <= %s', $this->table(), 'pending', gmdate( 'Y-m-d H:i:s' ) ) ) > 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Update a row.
	 *
	 * @param int                 $id   Row id.
	 * @param array<string,mixed> $data Columns.
	 * @return void
	 */
	public function update( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update( $this->table(), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Fail the pending consent rows that follow a contact row, up to the next contact row of the bucket.
	 *
	 * @param string $bucket   Bucket.
	 * @param int    $after_id Contact row id.
	 * @param string $reason   Reason.
	 * @return void
	 */
	public function fail_dependents( $bucket, $after_id, $reason ) {
		foreach ( $this->for_mobile( $bucket ) as $row ) {
			if ( (int) $row['id'] <= (int) $after_id ) {
				continue;
			}
			if ( 'contact' === $row['kind'] ) {
				break;
			}
			if ( 'consent' === $row['kind'] && 'pending' === $row['status'] ) {
				$this->update(
					(int) $row['id'],
					array(
						'status'     => 'failed',
						'last_error' => $reason,
					)
				);
			}
		}
	}

	/**
	 * Whether a consent row with this action exists for the mobile (pending or done).
	 *
	 * @param string $mobile Mobile.
	 * @param string $action granted or withdrawn.
	 * @return bool
	 */
	public function has_consent( $mobile, $action ) {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( '"action":"' . $action . '"' ) . '%';
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE kind = %s AND bucket = %s AND status IN (%s, %s) AND payload LIKE %s', $this->table(), 'consent', $mobile, 'pending', 'done', $like ) ) > 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Whether a pending consent row with this action exists for the mobile.
	 *
	 * @param string $mobile Mobile.
	 * @param string $action granted or withdrawn.
	 * @return bool
	 */
	public function has_pending_consent( $mobile, $action ) {
		foreach ( $this->for_mobile( $mobile ) as $row ) {
			if ( 'consent' === $row['kind'] && 'pending' === $row['status'] && false !== strpos( (string) $row['payload'], '"action":"' . $action . '"' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stop the pending rows of a mobile that were never sent.
	 *
	 * @param string $mobile Mobile.
	 * @param string $reason Reason.
	 * @return void
	 */
	public function cancel_pending( $mobile, $reason ) {
		foreach ( $this->for_mobile( $mobile ) as $row ) {
			if ( 'pending' === $row['status'] ) {
				$this->update(
					(int) $row['id'],
					array(
						'status'     => 'cancelled',
						'last_error' => $reason,
					)
				);
			}
		}
	}

	/**
	 * Number of pending withdrawals that have been tried many times.
	 *
	 * @param int $attempts Attempts threshold.
	 * @return int
	 */
	public function stuck_withdrawals( $attempts ) {
		$count = 0;
		foreach ( $this->pending( 0, 1000, true ) as $row ) {
			if ( (int) $row['attempts'] >= (int) $attempts ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Rows of a mobile, for exports and scrubbing.
	 *
	 * @param string $mobile Mobile.
	 * @return array<int,array<string,mixed>>
	 */
	public function for_mobile( $mobile ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE bucket = %s ORDER BY id ASC', $this->table(), $mobile ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Remove names from the contact and segment member payloads of a mobile.
	 *
	 * @param string $mobile Mobile.
	 * @return void
	 */
	public function scrub_names( $mobile ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE bucket = %s OR mobile = %s ORDER BY id ASC', $this->table(), $mobile, $mobile ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! in_array( $row['kind'], array( 'contact', 'member_add' ), true ) ) {
				continue;
			}
			$payload = json_decode( (string) $row['payload'], true );
			if ( ! is_array( $payload ) ) {
				continue;
			}
			unset( $payload['first_name'], $payload['last_name'] );
			if ( isset( $payload['member'] ) && is_array( $payload['member'] ) ) {
				unset( $payload['member']['first_name'], $payload['member']['last_name'] );
			}
			$this->update( (int) $row['id'], array( 'payload' => wp_json_encode( $payload ) ) );
		}
	}

	/**
	 * Delete old finished rows: done after 30 days, failed after 90.
	 *
	 * @return void
	 */
	public function prune() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE (status IN (%s, %s) AND updated_at < %s) OR (status = %s AND updated_at < %s)', $this->table(), 'done', 'cancelled', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ), 'failed', gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Count rows by status.
	 *
	 * @return array<string,int>
	 */
	public function counts() {
		global $wpdb;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', $this->table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
		$counts = array(
			'pending' => 0,
			'done'    => 0,
			'failed'  => 0,
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ $row['status'] ] = (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Latest failure message.
	 *
	 * @return string
	 */
	public function last_error() {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT last_error FROM %i WHERE last_error <> %s ORDER BY updated_at DESC, id DESC LIMIT 1', $this->table(), '' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}

	/**
	 * Turn failed rows back to pending.
	 *
	 * @return int Rows changed.
	 */
	public function retry_failed() {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, attempts = 0, last_error = %s, next_at = %s WHERE status = %s', $this->table(), 'pending', '', gmdate( 'Y-m-d H:i:s' ), 'failed' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin owned table.
	}
}
