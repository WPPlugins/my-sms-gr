<?php
/**
 * Contacts and segments admin tab.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Contact sync switch, segment definitions, sync results and abandoned cart settings.
 */
class My_SMS_WC_Sync_Page {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_my_sms_wc_sync_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_my_sms_wc_sync_do', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_post_my_sms_wc_segment_save', array( __CLASS__, 'handle_segment_save' ) );
		add_action( 'admin_post_my_sms_wc_segment_delete', array( __CLASS__, 'handle_segment_delete' ) );
		add_action( 'wp_ajax_my_sms_wc_segments_status', array( __CLASS__, 'ajax_status' ) );
	}

	/**
	 * Stop unless the user may manage the shop.
	 *
	 * @return void
	 */
	private static function authorize() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'my-sms-gr' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Flash a message and go back to the tab.
	 *
	 * @param string $type    success or error.
	 * @param string $message Message.
	 * @return void
	 */
	private static function back( $type, $message ) {
		set_transient(
			'my_sms_wc_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( My_SMS_WC_Admin::url( 'sync' ) );
		exit;
	}

	/**
	 * Readable text for a skipped-member reason.
	 *
	 * @param string $reason Reason key from my-sms.gr.
	 * @return string
	 */
	private static function skip_label( $reason ) {
		$labels = array(
			'no_consent'  => __( 'no consent', 'my-sms-gr' ),
			'blacklisted' => __( 'blocked number', 'my-sms-gr' ),
		);
		return isset( $labels[ $reason ] ) ? $labels[ $reason ] : $reason;
	}

	/**
	 * Warn about consent withdrawals that could not be delivered after many tries.
	 *
	 * @return void
	 */
	public static function render_stuck_notice() {
		$stuck = (int) My_SMS_WC_Outbox::store()->stuck_withdrawals( My_SMS_WC_Outbox_Runner::MAX_ATTEMPTS );
		if ( $stuck > 0 ) {
			/* translators: %d: number of withdrawals. */
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( _n( '%d consent withdrawal could not be delivered to my-sms.gr yet. It keeps being retried (at most once a day). Check the API token and the connection.', '%d consent withdrawals could not be delivered to my-sms.gr yet. They keep being retried (at most once a day). Check the API token and the connection.', $stuck, 'my-sms-gr' ), $stuck ) ) . '</p></div>';
		}
	}

	/**
	 * Save the sync switch, the abandoned cart window and the frequency.
	 *
	 * @return void
	 */
	public static function handle_save() {
		self::authorize();
		check_admin_referer( 'my_sms_wc_sync_save' );
		$was_enabled = My_SMS_WC_Sync::is_enabled();
		$input       = isset( $_POST['sync'] ) && is_array( $_POST['sync'] ) ? wp_unslash( $_POST['sync'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every value is sanitised in My_SMS_WC_Sync::sanitize().
		update_option( My_SMS_WC_Sync::OPTION, My_SMS_WC_Sync::sanitize( $input ), false );
		delete_option( 'my_sms_wc_abandoned_put' );
		delete_option( My_SMS_WC_Sync::SCHEDULE_STATE );
		My_SMS_WC_Sync::reconcile_schedules();
		if ( ! $was_enabled && My_SMS_WC_Sync::is_enabled() ) {
			My_SMS_WC_Sync::start_backfill();
		}
		self::back( 'success', __( 'Settings saved.', 'my-sms-gr' ) );
	}

	/**
	 * Buttons: initial sync, retry failed, sync segments now.
	 *
	 * @return void
	 */
	public static function handle_action() {
		self::authorize();
		check_admin_referer( 'my_sms_wc_sync_do' );
		$operation = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( ! My_SMS_WC_Sync::is_enabled() ) {
			self::back( 'error', __( 'Turn contact sync on first.', 'my-sms-gr' ) );
		}
		if ( 'backfill' === $operation ) {
			My_SMS_WC_Sync::start_backfill();
			self::back( 'success', __( 'The initial sync was queued. Customers who agreed to marketing messages are sent in the background.', 'my-sms-gr' ) );
		}
		if ( 'retry' === $operation ) {
			My_SMS_WC_Outbox::store()->retry_failed();
			My_SMS_WC_Outbox::wake();
			self::back( 'success', __( 'Failed entries were queued again.', 'my-sms-gr' ) );
		}
		if ( 'segments' === $operation ) {
			$started = My_SMS_WC_Segments::start();
			self::back( $started ? 'success' : 'error', $started ? __( 'Segment sync started.', 'my-sms-gr' ) : __( 'A segment sync is already running, or no API token is set.', 'my-sms-gr' ) );
		}
		self::back( 'error', __( 'Unknown action.', 'my-sms-gr' ) );
	}

	/**
	 * Add or change a segment.
	 *
	 * @return void
	 */
	public static function handle_segment_save() {
		check_admin_referer( 'my_sms_wc_segment_save' );
		self::authorize();
		$input  = isset( $_POST['segment'] ) && is_array( $_POST['segment'] ) ? wp_unslash( $_POST['segment'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every value is sanitised in sanitize_definition().
		$result = My_SMS_WC_Segments::sanitize_definition( $input, My_SMS_WC_Segments::definitions() );
		if ( '' !== $result['error'] ) {
			self::back( 'error', $result['error'] );
		}
		My_SMS_WC_Segments::save_definition( $result['def'] );
		self::back( 'success', __( 'Segment saved. It is sent to my-sms.gr on the next sync.', 'my-sms-gr' ) );
	}

	/**
	 * Delete a segment.
	 *
	 * @return void
	 */
	public static function handle_segment_delete() {
		check_admin_referer( 'my_sms_wc_segment_delete' );
		self::authorize();
		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		My_SMS_WC_Segments::delete_definition( $key );
		self::back( 'success', __( 'Segment deleted.', 'my-sms-gr' ) );
	}

	/**
	 * AJAX: whether a segment sync is running.
	 *
	 * @return void
	 */
	public static function ajax_status() {
		check_ajax_referer( 'my_sms_wc_campaign_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array(), 403 );
		}
		wp_send_json_success( array( 'running' => My_SMS_WC_Segments::is_running() ) );
	}

	/**
	 * Describe a segment definition in one line.
	 *
	 * @param array<string,mixed> $def Definition.
	 * @return string
	 */
	private static function describe( array $def ) {
		$params = isset( $def['params'] ) ? $def['params'] : array();
		if ( 'purchased_product' === $def['type'] ) {
			return implode( ', ', isset( $params['product_names'] ) ? $params['product_names'] : array() );
		}
		if ( 'purchased_category' === $def['type'] ) {
			return implode( ', ', isset( $params['category_names'] ) ? $params['category_names'] : array() );
		}
		if ( 'inactive_days' === $def['type'] ) {
			/* translators: %d: number of days. */
			return sprintf( _n( 'No order for %d day', 'No order for %d days', (int) $params['days'], 'my-sms-gr' ), (int) $params['days'] );
		}
		/* translators: %d: number of hours. */
		return sprintf( _n( 'Cart left %d hour ago or more', 'Cart left %d hours ago or more', (int) $params['hours'], 'my-sms-gr' ), (int) $params['hours'] );
	}

	/**
	 * Render the tab.
	 *
	 * @return void
	 */
	public static function render() {
		$flash = get_transient( 'my_sms_wc_flash_' . get_current_user_id() );
		if ( is_array( $flash ) ) {
			delete_transient( 'my_sms_wc_flash_' . get_current_user_id() );
			printf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', esc_attr( $flash['type'] ), esc_html( $flash['message'] ) );
		}
		$options = My_SMS_WC_Sync::option();
		$counts  = My_SMS_WC_Outbox::store()->counts();
		$error   = My_SMS_WC_Outbox::store()->last_error();
		$state   = My_SMS_WC_Segments::state();
		$running = My_SMS_WC_Segments::is_running();

		if ( 'yes' === get_option( My_SMS_WC_Outbox::AUTH_OPTION ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'my-sms.gr rejected the API token. Queued entries wait until a valid token is saved on the Connection tab.', 'my-sms-gr' ) . '</p></div>';
		}
		?>
		<h2><?php esc_html_e( 'Contact sync', 'my-sms-gr' ); ?></h2>
		<p><?php esc_html_e( 'Customers who tick the marketing consent box are sent to my-sms.gr as contacts, together with their consent. Withdrawals (My Account, a changed phone number, a deleted account) are sent too. Nothing else is sent while this is off, except withdrawals of consent for numbers that were already synced.', 'my-sms-gr' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="my-sms-wc-sync-form">
			<input type="hidden" name="action" value="my_sms_wc_sync_save" />
			<?php wp_nonce_field( 'my_sms_wc_sync_save' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Sync contacts and consent', 'my-sms-gr' ); ?></th>
					<td><label><input type="checkbox" name="sync[enabled]" value="1" <?php checked( 'yes', $options['enabled'] ); ?> /> <?php esc_html_e( 'Enabled', 'my-sms-gr' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Segment sync frequency', 'my-sms-gr' ); ?></th>
					<td>
						<select name="sync[frequency]">
							<option value="hourly" <?php selected( 'hourly', $options['frequency'] ); ?>><?php esc_html_e( 'Every hour', 'my-sms-gr' ); ?></option>
							<option value="twicedaily" <?php selected( 'twicedaily', $options['frequency'] ); ?>><?php esc_html_e( 'Twice a day', 'my-sms-gr' ); ?></option>
							<option value="daily" <?php selected( 'daily', $options['frequency'] ); ?>><?php esc_html_e( 'Once a day', 'my-sms-gr' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Abandoned cart segment', 'my-sms-gr' ); ?></th>
					<td>
						<label><input type="checkbox" name="sync[abandoned_enabled]" value="1" <?php checked( 'yes', $options['abandoned_enabled'] ); ?> /> <?php esc_html_e( 'Enabled', 'my-sms-gr' ); ?></label><br />
						<label>
							<?php esc_html_e( 'A cart counts as abandoned after', 'my-sms-gr' ); ?>
							<input type="number" min="1" max="144" name="sync[abandoned_hours]" value="<?php echo esc_attr( (string) $options['abandoned_hours'] ); ?>" class="small-text" />
							<?php esc_html_e( 'hours, and for up to 7 days.', 'my-sms-gr' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Only customers who agreed to marketing messages are included. Carts of logged-in customers need the WooCommerce persistent cart; unfinished orders (pending, failed, checkout draft) are always used, and WooCommerce removes draft orders after about a day. No message is sent automatically: the segment is for campaigns made in my-sms.gr.', 'my-sms-gr' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save changes', 'my-sms-gr' ) ); ?>
		</form>

		<h3><?php esc_html_e( 'Queue', 'my-sms-gr' ); ?></h3>
		<div class="my-sms-wc-stats">
			<div><strong><?php echo esc_html( (string) $counts['pending'] ); ?></strong><?php esc_html_e( 'Waiting', 'my-sms-gr' ); ?></div>
			<div><strong><?php echo esc_html( (string) $counts['done'] ); ?></strong><?php esc_html_e( 'Sent', 'my-sms-gr' ); ?></div>
			<div><strong><?php echo esc_html( (string) $counts['failed'] ); ?></strong><?php esc_html_e( 'Failed', 'my-sms-gr' ); ?></div>
		</div>
		<?php if ( '' !== $error ) : ?>
			<p class="description"><?php echo esc_html( sprintf( /* translators: %s: error text. */ __( 'Last error: %s', 'my-sms-gr' ), $error ) ); ?></p>
		<?php endif; ?>
		<?php self::render_action_button( 'backfill', __( 'Initial sync of existing customers', 'my-sms-gr' ) ); ?>
		<?php self::render_action_button( 'retry', __( 'Retry failed entries', 'my-sms-gr' ) ); ?>

		<h2><?php esc_html_e( 'Segments', 'my-sms-gr' ); ?></h2>
		<p><?php esc_html_e( 'Segments are groups of customers (with marketing consent) that you can pick in my-sms.gr when you send a campaign.', 'my-sms-gr' ); ?></p>
		<table class="widefat striped my-sms-wc-segments">
			<thead><tr>
				<th><?php esc_html_e( 'Name', 'my-sms-gr' ); ?></th>
				<th><?php esc_html_e( 'Rule', 'my-sms-gr' ); ?></th>
				<th><?php esc_html_e( 'Members', 'my-sms-gr' ); ?></th>
				<th><?php esc_html_e( 'Last result', 'my-sms-gr' ); ?></th>
				<th></th>
			</tr></thead>
			<tbody>
			<?php
			$defs = My_SMS_WC_Segments::definitions();
			if ( 'yes' === $options['abandoned_enabled'] ) {
				$defs[ My_SMS_WC_Abandoned_Cart::SEGMENT_KEY ] = My_SMS_WC_Segments::definition( My_SMS_WC_Abandoned_Cart::SEGMENT_KEY );
			}
			if ( ! $defs ) {
				echo '<tr><td colspan="5">' . esc_html__( 'No segments yet.', 'my-sms-gr' ) . '</td></tr>';
			}
			foreach ( $defs as $key => $def ) {
				$result = isset( $state['results'][ $key ] ) ? $state['results'][ $key ] : null;
				echo '<tr><td>' . esc_html( $def['name'] ) . '<br /><code>' . esc_html( $key ) . '</code></td>';
				echo '<td>' . esc_html( self::describe( $def ) ) . '</td>';
				echo '<td>' . ( $result ? esc_html( (string) $result['members'] ) : '&ndash;' ) . '</td>';
				echo '<td>' . wp_kses_post( self::describe_result( $result ) ) . '</td><td>';
				if ( 'abandoned_cart' !== $def['type'] ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="my-sms-wc-inline-form">';
					echo '<input type="hidden" name="action" value="my_sms_wc_segment_delete" /><input type="hidden" name="key" value="' . esc_attr( $key ) . '" />';
					wp_nonce_field( 'my_sms_wc_segment_delete' );
					echo '<button class="button-link-delete" type="submit">' . esc_html__( 'Delete', 'my-sms-gr' ) . '</button></form>';
				}
				echo '</td></tr>';
			}
			?>
			</tbody>
		</table>
		<p>
			<?php self::render_action_button( 'segments', __( 'Sync now', 'my-sms-gr' ), $running ); ?>
			<?php if ( $running ) : ?>
				<span class="my-sms-wc-segments-running" data-live="yes"><?php esc_html_e( 'Sync in progress…', 'my-sms-gr' ); ?></span>
			<?php endif; ?>
		</p>
		<?php self::render_segment_form(); ?>
		<?php
	}

	/**
	 * Result cell of a segment.
	 *
	 * @param array<string,mixed>|null $result Result.
	 * @return string
	 */
	private static function describe_result( $result ) {
		if ( ! $result ) {
			return esc_html__( 'Not synced yet', 'my-sms-gr' );
		}
		if ( 'ok' !== $result['status'] ) {
			return '<span class="my-sms-wc-error">' . esc_html( sprintf( /* translators: %s: error text. */ __( 'Failed: %s', 'my-sms-gr' ), $result['error'] ) ) . '</span>';
		}
		$skipped = array();
		foreach ( $result['skipped'] as $reason => $count ) {
			$skipped[] = esc_html( self::skip_label( (string) $reason ) ) . ': ' . (int) $count;
		}
		return esc_html(
			sprintf(
				/* translators: 1: added, 2: removed, 3: time. */
				__( 'Added %1$d, removed %2$d (%3$s)', 'my-sms-gr' ),
				(int) $result['added'],
				(int) $result['removed'],
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $result['at'] )
			)
		) . ( $skipped ? '<br />' . esc_html__( 'Skipped', 'my-sms-gr' ) . ' ' . implode( ', ', $skipped ) : '' );
	}

	/**
	 * A small POST button.
	 *
	 * @param string $operation       Action key.
	 * @param string $label    Label.
	 * @param bool   $disabled Disabled.
	 * @return void
	 */
	private static function render_action_button( $operation, $label, $disabled = false ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="my-sms-wc-inline-form">';
		echo '<input type="hidden" name="action" value="my_sms_wc_sync_do" /><input type="hidden" name="do" value="' . esc_attr( $operation ) . '" />';
		wp_nonce_field( 'my_sms_wc_sync_do' );
		echo '<button type="submit" class="button"' . ( $disabled ? ' disabled' : '' ) . '>' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Add-a-segment form.
	 *
	 * @return void
	 */
	private static function render_segment_form() {
		$categories = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		?>
		<h3><?php esc_html_e( 'Add a segment', 'my-sms-gr' ); ?></h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="my-sms-wc-segment-form">
			<input type="hidden" name="action" value="my_sms_wc_segment_save" />
			<?php wp_nonce_field( 'my_sms_wc_segment_save' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="my-sms-wc-seg-name"><?php esc_html_e( 'Name', 'my-sms-gr' ); ?></label></th>
					<td><input type="text" class="regular-text" id="my-sms-wc-seg-name" name="segment[name]" maxlength="100" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="my-sms-wc-seg-type"><?php esc_html_e( 'Rule', 'my-sms-gr' ); ?></label></th>
					<td>
						<select id="my-sms-wc-seg-type" name="segment[type]">
							<?php foreach ( My_SMS_WC_Segments::types() as $type => $label ) : ?>
								<option value="<?php echo esc_attr( $type ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr class="my-sms-wc-seg-param" data-type="purchased_product">
					<th scope="row"><label for="my-sms-wc-seg-products"><?php esc_html_e( 'Products', 'my-sms-gr' ); ?></label></th>
					<td><select id="my-sms-wc-seg-products" class="wc-product-search" multiple="multiple" style="width: 360px;" name="segment[product_ids][]" data-placeholder="<?php esc_attr_e( 'Search for a product…', 'my-sms-gr' ); ?>" data-action="woocommerce_json_search_products_and_variations"></select></td>
				</tr>
				<tr class="my-sms-wc-seg-param" data-type="purchased_category" style="display:none;">
					<th scope="row"><label for="my-sms-wc-seg-cats"><?php esc_html_e( 'Categories', 'my-sms-gr' ); ?></label></th>
					<td>
						<select id="my-sms-wc-seg-cats" class="wc-enhanced-select" multiple="multiple" style="width: 360px;" name="segment[category_ids][]" data-placeholder="<?php esc_attr_e( 'Choose categories…', 'my-sms-gr' ); ?>">
							<?php foreach ( is_array( $categories ) ? $categories : array() as $term ) : ?>
								<option value="<?php echo esc_attr( (string) $term->term_id ); ?>"><?php echo esc_html( $term->name ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr class="my-sms-wc-seg-param" data-type="inactive_days" style="display:none;">
					<th scope="row"><label for="my-sms-wc-seg-days"><?php esc_html_e( 'Days without an order', 'my-sms-gr' ); ?></label></th>
					<td><input type="number" min="1" max="3650" class="small-text" id="my-sms-wc-seg-days" name="segment[days]" value="90" /></td>
				</tr>
			</table>
			<?php submit_button( __( 'Add segment', 'my-sms-gr' ), 'secondary' ); ?>
		</form>
		<?php
	}
}
