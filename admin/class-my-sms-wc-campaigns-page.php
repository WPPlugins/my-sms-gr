<?php
/**
 * Campaigns admin screens.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Campaign list, form and detail screens.
 */
class My_SMS_WC_Campaigns_Page {

	const PER_PAGE = 50;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_my_sms_wc_campaign_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_my_sms_wc_campaign_do', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_post_my_sms_wc_campaign_recheck', array( __CLASS__, 'handle_recheck' ) );
		add_action( 'wp_ajax_my_sms_wc_campaign_preview', array( __CLASS__, 'ajax_preview' ) );
		add_action( 'wp_ajax_my_sms_wc_campaign_progress', array( __CLASS__, 'ajax_progress' ) );
	}

	/**
	 * Stop unless the user may manage campaigns.
	 *
	 * @return void
	 */
	private static function authorize() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'my-sms-gr' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Store a one-time message for the next page load.
	 *
	 * @param string $type    success or error.
	 * @param string $message Message.
	 * @return void
	 */
	private static function flash( $type, $message ) {
		set_transient(
			'my_sms_wc_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * Save a draft campaign.
	 *
	 * @return void
	 */
	public static function handle_save() {
		check_admin_referer( 'my_sms_wc_campaign_save' );
		self::authorize();

		$id      = isset( $_POST['campaign_id'] ) ? absint( $_POST['campaign_id'] ) : 0;
		$name    = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		$message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		$viber   = isset( $_POST['viber_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['viber_message'] ) ) : null;
		if ( ! My_SMS_WC_Settings::uses_sms() && '' === trim( $message ) && null !== $viber ) {
			$message = $viber;
		}
		$filters = My_SMS_WC_Campaigns::sanitize_filters( isset( $_POST['filters'] ) && is_array( $_POST['filters'] ) ? wp_unslash( $_POST['filters'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every value is sanitised in sanitize_filters().

		$existing = $id ? My_SMS_WC_Campaigns::get( $id ) : null;
		if ( $id && ( ! $existing || 'draft' !== $existing['status'] ) ) {
			self::flash( 'error', __( 'Only draft campaigns can be edited.', 'my-sms-gr' ) );
			wp_safe_redirect( My_SMS_WC_Admin::url( 'campaigns' ) );
			exit;
		}

		$problem = '';
		if ( '' === $name ) {
			$problem = __( 'Give the campaign a name.', 'my-sms-gr' );
		} elseif ( '' === trim( $message ) ) {
			$problem = __( 'Write the campaign message.', 'my-sms-gr' );
		} elseif ( mb_strlen( $message ) > My_SMS_WC_Counter::max_length( true ) ) {
			$problem = sprintf(
				/* translators: %d: maximum characters of a campaign text. */
				__( 'The message is too long. A campaign text can have at most %d characters because the unsubscribe link takes about 30.', 'my-sms-gr' ),
				My_SMS_WC_Counter::max_length( true )
			);
		} elseif ( null !== $viber && mb_strlen( $viber ) > My_SMS_WC_Counter::max_length( true ) ) {
			$problem = sprintf(
				/* translators: %d: maximum characters of a campaign text. */
				__( 'The Viber text is too long. A campaign text can have at most %d characters because the unsubscribe link takes about 30.', 'my-sms-gr' ),
				My_SMS_WC_Counter::max_length( true )
			);
		} elseif ( My_SMS_WC_Template::unknown_variables( $message, array_keys( My_SMS_WC_Template::campaign_variables() ) ) || ( null !== $viber && My_SMS_WC_Template::unknown_variables( $viber, array_keys( My_SMS_WC_Template::campaign_variables() ) ) ) ) {
			$problem = __( 'The message uses variables that are not available in campaigns. Use only {first_name}, {last_name} and {shop_name}.', 'my-sms-gr' );
		}
		if ( '' !== $problem ) {
			self::flash( 'error', $problem );
			wp_safe_redirect(
				$id ? My_SMS_WC_Admin::url(
					'campaigns',
					array(
						'view' => 'edit',
						'id'   => $id,
					)
				) : My_SMS_WC_Admin::url(
					'campaigns',
					array( 'view' => 'new' )
				)
			);
			exit;
		}

		$id = My_SMS_WC_Campaigns::save( $id, $name, $message, $filters, $viber );
		self::flash( 'success', __( 'Campaign saved. Review it and press Start when you are ready.', 'my-sms-gr' ) );
		wp_safe_redirect(
			My_SMS_WC_Admin::url(
				'campaigns',
				array(
					'view' => 'view',
					'id'   => $id,
				)
			)
		);
		exit;
	}

	/**
	 * Start, pause, resume, cancel or delete a campaign.
	 *
	 * @return void
	 */
	public static function handle_action() {
		$id = isset( $_POST['campaign_id'] ) ? absint( $_POST['campaign_id'] ) : 0;
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		check_admin_referer( 'my_sms_wc_campaign_' . $do . '_' . $id );
		self::authorize();

		$back = My_SMS_WC_Admin::url(
			'campaigns',
			array(
				'view' => 'view',
				'id'   => $id,
			)
		);
		switch ( $do ) {
			case 'start':
				$result = My_SMS_WC_Campaigns::start( $id );
				if ( true === $result ) {
					self::flash( 'success', __( 'Campaign started. Messages are sent in the background in small batches.', 'my-sms-gr' ) );
				} else {
					self::flash( 'error', $result );
				}
				break;
			case 'pause':
				My_SMS_WC_Campaigns::pause( $id );
				self::flash( 'success', __( 'Campaign paused.', 'my-sms-gr' ) );
				break;
			case 'resume':
				My_SMS_WC_Campaigns::resume( $id );
				self::flash( 'success', __( 'Campaign resumed.', 'my-sms-gr' ) );
				break;
			case 'cancel':
				My_SMS_WC_Campaigns::cancel( $id );
				self::flash( 'success', __( 'Campaign cancelled.', 'my-sms-gr' ) );
				break;
			case 'delete':
				$campaign = My_SMS_WC_Campaigns::get( $id );
				if ( $campaign && ! in_array( $campaign['status'], array( 'building', 'running' ), true ) ) {
					My_SMS_WC_Campaigns::delete( $id );
					self::flash( 'success', __( 'Campaign deleted.', 'my-sms-gr' ) );
				} else {
					self::flash( 'error', __( 'Pause or cancel a running campaign before deleting it.', 'my-sms-gr' ) );
				}
				$back = My_SMS_WC_Admin::url( 'campaigns' );
				break;
		}
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Re-run the marketing capability probe.
	 *
	 * @return void
	 */
	public static function handle_recheck() {
		check_admin_referer( 'my_sms_wc_campaign_recheck' );
		self::authorize();
		$client = new My_SMS_WC_API_Client();
		$client->supports_marketing( true );
		wp_safe_redirect( My_SMS_WC_Admin::url( 'campaigns' ) );
		exit;
	}

	/**
	 * AJAX: estimate the audience size.
	 *
	 * @return void
	 */
	public static function ajax_preview() {
		check_ajax_referer( 'my_sms_wc_campaign_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'my-sms-gr' ) ), 403 );
		}
		$raw     = isset( $_POST['filters'] ) && is_array( $_POST['filters'] ) ? wp_unslash( $_POST['filters'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every value is sanitised in sanitize_filters().
		$preview = My_SMS_WC_Campaigns::preview( My_SMS_WC_Campaigns::sanitize_filters( $raw ) );

		if ( $preview['exact'] ) {
			$message = sprintf(
				/* translators: %d: number of matching subscribers. */
				_n( '%d subscriber matches. Some may have unsubscribed through the link and will be skipped for free.', '%d subscribers match. Some may have unsubscribed through the link and will be skipped for free.', $preview['count'], 'my-sms-gr' ),
				$preview['count']
			);
		} else {
			$message = sprintf(
				/* translators: 1: matching subscribers among the checked ones, 2: number of checked subscribers, 3: total subscribers. */
				__( '%1$d of the first %2$d subscribers match (%3$d subscribers in total). The final audience is built when the campaign starts.', 'my-sms-gr' ),
				$preview['count'],
				My_SMS_WC_Campaigns::PREVIEW_LIMIT,
				$preview['subscribers']
			);
		}
		wp_send_json_success( array( 'message' => $message ) );
	}

	/**
	 * AJAX: campaign progress.
	 *
	 * @return void
	 */
	public static function ajax_progress() {
		check_ajax_referer( 'my_sms_wc_campaign_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'my-sms-gr' ) ), 403 );
		}
		$id       = isset( $_POST['campaign_id'] ) ? absint( $_POST['campaign_id'] ) : 0;
		$campaign = My_SMS_WC_Campaigns::get( $id );
		if ( ! $campaign ) {
			wp_send_json_error( array( 'message' => __( 'Campaign not found.', 'my-sms-gr' ) ), 404 );
		}
		$counts = My_SMS_WC_Campaigns::counts( $id );
		$labels = My_SMS_WC_Campaigns::status_labels();
		wp_send_json_success(
			array(
				'status'       => $campaign['status'],
				'status_label' => $labels[ $campaign['status'] ],
				'total'        => $counts['total'],
				'sent'         => $counts['sent'],
				'skipped'      => $counts['skipped'],
				'failed'       => $counts['failed'],
				'pending'      => $counts['pending'],
				'done'         => $counts['sent'] + $counts['skipped'] + $counts['failed'],
				'finished'     => ! in_array( $campaign['status'], array( 'building', 'running' ), true ),
			)
		);
	}

	/**
	 * Render the campaigns tab.
	 *
	 * @return void
	 */
	public static function render() {
		$flash = get_transient( 'my_sms_wc_flash_' . get_current_user_id() );
		if ( is_array( $flash ) ) {
			delete_transient( 'my_sms_wc_flash_' . get_current_user_id() );
			printf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', esc_attr( $flash['type'] ), esc_html( $flash['message'] ) );
		}

		$client    = new My_SMS_WC_API_Client();
		$supported = $client->has_token() ? $client->supports_marketing() : 'no_token';
		self::render_support_notice( $supported );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view selection.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list';
		$id   = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'new' === $view ) {
			self::render_form( null );
		} elseif ( in_array( $view, array( 'edit', 'view' ), true ) && $id ) {
			$campaign = My_SMS_WC_Campaigns::get( $id );
			if ( ! $campaign ) {
				echo '<p>' . esc_html__( 'Campaign not found.', 'my-sms-gr' ) . '</p>';
			} elseif ( 'edit' === $view && 'draft' === $campaign['status'] ) {
				self::render_form( $campaign );
			} else {
				self::render_detail( $campaign, 'yes' === $supported );
			}
		} else {
			self::render_list( 'yes' === $supported );
		}
	}

	/**
	 * Explain why campaigns are disabled.
	 *
	 * @param string $supported Probe result.
	 * @return void
	 */
	private static function render_support_notice( $supported ) {
		if ( 'yes' === $supported ) {
			return;
		}
		$messages = array(
			'no_token'     => __( 'Add your API token on the Connection tab to use campaigns.', 'my-sms-gr' ),
			'no'           => __( 'Campaigns are disabled: your my-sms.gr account does not support marketing messages with an unsubscribe link yet. Marketing messages are never sent without that link. Try again after the service is updated.', 'my-sms-gr' ),
			'unauthorized' => __( 'Campaigns are disabled: the API token was rejected.', 'my-sms-gr' ),
			'unknown'      => __( 'Campaigns are disabled: the my-sms.gr API could not be reached to check marketing support.', 'my-sms-gr' ),
		);
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $messages[ $supported ] ) . '</p>';
		if ( 'no_token' !== $supported ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="my_sms_wc_campaign_recheck" />';
			wp_nonce_field( 'my_sms_wc_campaign_recheck' );
			submit_button( __( 'Check again', 'my-sms-gr' ), 'secondary', 'recheck', false );
			echo '</form>';
		}
		echo '</div>';
	}

	/**
	 * Render the campaign list.
	 *
	 * @param bool $enabled Whether campaigns can be created.
	 * @return void
	 */
	private static function render_list( $enabled ) {
		$labels    = My_SMS_WC_Campaigns::status_labels();
		$campaigns = My_SMS_WC_Campaigns::all();
		if ( $enabled ) {
			echo '<p><a class="button button-primary" href="' . esc_url( My_SMS_WC_Admin::url( 'campaigns', array( 'view' => 'new' ) ) ) . '">' . esc_html__( 'New campaign', 'my-sms-gr' ) . '</a></p>';
		}
		?>
		<p class="description"><?php esc_html_e( 'Campaigns go only to customers who ticked the marketing opt-in box. Every message carries an unsubscribe link added by my-sms.gr.', 'my-sms-gr' ); ?></p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Name', 'my-sms-gr' ); ?></th>
					<th><?php esc_html_e( 'Status', 'my-sms-gr' ); ?></th>
					<th><?php esc_html_e( 'Recipients', 'my-sms-gr' ); ?></th>
					<th><?php esc_html_e( 'Sent', 'my-sms-gr' ); ?></th>
					<th><?php esc_html_e( 'Skipped', 'my-sms-gr' ); ?></th>
					<th><?php esc_html_e( 'Failed', 'my-sms-gr' ); ?></th>
					<th><?php esc_html_e( 'Created', 'my-sms-gr' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php if ( ! $campaigns ) : ?>
				<tr><td colspan="7"><?php esc_html_e( 'No campaigns yet.', 'my-sms-gr' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $campaigns as $campaign ) : ?>
				<tr>
					<td><a href="
					<?php
					echo esc_url(
						My_SMS_WC_Admin::url(
							'campaigns',
							array(
								'view' => 'view',
								'id'   => $campaign['id'],
							)
						)
					);
					?>
									"><strong><?php echo esc_html( $campaign['name'] ); ?></strong></a></td>
					<td><?php echo esc_html( $labels[ $campaign['status'] ] ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $campaign['total'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $campaign['sent'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $campaign['skipped'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( (int) $campaign['failed'] ) ); ?></td>
					<td><?php echo esc_html( get_date_from_gmt( $campaign['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the create/edit form.
	 *
	 * @param array<string,mixed>|null $campaign Draft campaign or null for a new one.
	 * @return void
	 */
	private static function render_form( $campaign ) {
		$filters = $campaign ? $campaign['filters'] : My_SMS_WC_Campaigns::default_filters();
		$name    = $campaign ? $campaign['name'] : '';
		$message = $campaign ? $campaign['message'] : '';
		$viber   = $campaign && '' !== trim( (string) $campaign['viber_message'] ) ? (string) $campaign['viber_message'] : $message;
		?>
		<h2><?php echo esc_html( $campaign ? __( 'Edit campaign', 'my-sms-gr' ) : __( 'New campaign', 'my-sms-gr' ) ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="my-sms-wc-filters">
			<input type="hidden" name="action" value="my_sms_wc_campaign_save" />
			<input type="hidden" name="campaign_id" value="<?php echo esc_attr( $campaign ? $campaign['id'] : 0 ); ?>" />
			<?php wp_nonce_field( 'my_sms_wc_campaign_save' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="my-sms-wc-name"><?php esc_html_e( 'Name', 'my-sms-gr' ); ?></label></th>
					<td><input type="text" id="my-sms-wc-name" class="regular-text" name="name" value="<?php echo esc_attr( $name ); ?>" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="my-sms-wc-campaign-message"><?php esc_html_e( 'Message', 'my-sms-gr' ); ?></label></th>
					<td>
						<?php if ( My_SMS_WC_Settings::uses_viber() ) : ?>
							<p class="my-sms-wc-field my-sms-wc-field-viber">
								<?php if ( My_SMS_WC_Settings::uses_sms() ) : ?>
									<label for="my-sms-wc-campaign-viber" class="my-sms-wc-field-label"><?php esc_html_e( 'Viber text', 'my-sms-gr' ); ?></label>
								<?php endif; ?>
								<textarea id="my-sms-wc-campaign-viber" class="large-text my-sms-wc-message" rows="4" name="viber_message" data-counter="1" data-channel="viber" data-marketing="1" required><?php echo esc_textarea( $viber ); ?></textarea>
								<span class="my-sms-wc-counter" aria-live="polite"></span>
							</p>
						<?php endif; ?>
						<?php if ( My_SMS_WC_Settings::uses_sms() ) : ?>
							<p class="my-sms-wc-field my-sms-wc-field-sms">
								<?php if ( My_SMS_WC_Settings::uses_viber() ) : ?>
									<label for="my-sms-wc-campaign-message" class="my-sms-wc-field-label"><?php esc_html_e( 'SMS text', 'my-sms-gr' ); ?></label>
								<?php endif; ?>
								<textarea id="my-sms-wc-campaign-message" class="large-text my-sms-wc-message" rows="4" name="message" data-counter="1" data-channel="sms" data-marketing="1" required><?php echo esc_textarea( $message ); ?></textarea>
								<span class="my-sms-wc-counter" aria-live="polite"></span>
							</p>
						<?php endif; ?>
						<?php My_SMS_WC_Admin::chips( My_SMS_WC_Template::campaign_variables() ); ?>
						<p class="description"><?php esc_html_e( 'The unsubscribe link is added automatically at the end and uses about 30 characters.', 'my-sms-gr' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Order date range', 'my-sms-gr' ); ?></th>
					<td>
						<label for="my-sms-wc-date-from" class="screen-reader-text"><?php esc_html_e( 'From', 'my-sms-gr' ); ?></label>
						<input type="date" id="my-sms-wc-date-from" name="filters[date_from]" value="<?php echo esc_attr( $filters['date_from'] ); ?>" />
						&ndash;
						<label for="my-sms-wc-date-to" class="screen-reader-text"><?php esc_html_e( 'To', 'my-sms-gr' ); ?></label>
						<input type="date" id="my-sms-wc-date-to" name="filters[date_to]" value="<?php echo esc_attr( $filters['date_to'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Only customers with an order in this period. Leave empty for no limit.', 'my-sms-gr' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="my-sms-wc-min-total"><?php esc_html_e( 'Minimum total spent', 'my-sms-gr' ); ?></label></th>
					<td><input type="text" id="my-sms-wc-min-total" class="small-text" name="filters[min_total]" value="<?php echo esc_attr( $filters['min_total'] > 0 ? $filters['min_total'] : '' ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="my-sms-wc-min-orders"><?php esc_html_e( 'Minimum number of orders', 'my-sms-gr' ); ?></label></th>
					<td><input type="number" min="0" id="my-sms-wc-min-orders" class="small-text" name="filters[min_orders]" value="<?php echo esc_attr( $filters['min_orders'] > 0 ? $filters['min_orders'] : '' ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Counted order statuses', 'my-sms-gr' ); ?></th>
					<td>
						<?php foreach ( My_SMS_WC_Order_Notifications::statuses() as $slug => $label ) : ?>
							<label class="my-sms-wc-status-label"><input type="checkbox" name="filters[statuses][]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $filters['statuses'], true ) ); ?> /> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
						<p class="description"><?php esc_html_e( 'Used together with the date range, minimum total and minimum orders above. Without those filters every subscriber is included.', 'my-sms-gr' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Audience', 'my-sms-gr' ); ?></th>
					<td>
						<button type="button" class="button my-sms-wc-preview"><?php esc_html_e( 'Preview audience', 'my-sms-gr' ); ?></button>
						<span class="my-sms-wc-preview-result" role="status" aria-live="polite"></span>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save draft', 'my-sms-gr' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Render the campaign detail and progress screen.
	 *
	 * @param array<string,mixed> $campaign Campaign.
	 * @param bool                $enabled  Whether sending is possible.
	 * @return void
	 */
	private static function render_detail( $campaign, $enabled ) {
		$id      = (int) $campaign['id'];
		$labels  = My_SMS_WC_Campaigns::status_labels();
		$counts  = My_SMS_WC_Campaigns::counts( $id );
		$live    = in_array( $campaign['status'], array( 'building', 'running' ), true );
		$done    = $counts['sent'] + $counts['skipped'] + $counts['failed'];
		$filters = $campaign['filters'];

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
		$status_filter = isset( $_GET['recipient_status'] ) ? sanitize_key( wp_unslash( $_GET['recipient_status'] ) ) : '';
		$page          = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $status_filter, array( 'pending', 'sending', 'sent', 'skipped', 'failed' ), true ) ) {
			$status_filter = '';
		}
		?>
		<p><a href="<?php echo esc_url( My_SMS_WC_Admin::url( 'campaigns' ) ); ?>">&larr; <?php esc_html_e( 'All campaigns', 'my-sms-gr' ); ?></a></p>
		<h2><?php echo esc_html( $campaign['name'] ); ?></h2>
		<p>
			<?php esc_html_e( 'Status:', 'my-sms-gr' ); ?>
			<strong class="my-sms-wc-status"><?php echo esc_html( $labels[ $campaign['status'] ] ); ?></strong>
			<?php if ( '' !== $campaign['last_error'] ) : ?>
				&mdash; <?php echo esc_html( $campaign['last_error'] ); ?>
			<?php endif; ?>
		</p>
		<?php if ( My_SMS_WC_Settings::uses_viber() && '' !== trim( (string) $campaign['viber_message'] ) && ( ! My_SMS_WC_Settings::uses_sms() || $campaign['viber_message'] !== $campaign['message'] ) ) : ?>
			<p><strong><?php esc_html_e( 'Viber text', 'my-sms-gr' ); ?></strong></p>
			<blockquote><?php echo nl2br( esc_html( $campaign['viber_message'] ) ); ?></blockquote>
			<?php if ( My_SMS_WC_Settings::uses_sms() ) : ?>
				<p><strong><?php esc_html_e( 'SMS text', 'my-sms-gr' ); ?></strong></p>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( My_SMS_WC_Settings::uses_sms() || '' === trim( (string) $campaign['viber_message'] ) ) : ?>
			<blockquote><?php echo nl2br( esc_html( $campaign['message'] ) ); ?></blockquote>
		<?php endif; ?>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: date from, 2: date to, 3: minimum total, 4: minimum orders. */
					__( 'Filters: from %1$s to %2$s, minimum spent %3$s, minimum orders %4$s.', 'my-sms-gr' ),
					'' !== $filters['date_from'] ? $filters['date_from'] : '-',
					'' !== $filters['date_to'] ? $filters['date_to'] : '-',
					$filters['min_total'] > 0 ? (string) $filters['min_total'] : '-',
					$filters['min_orders'] > 0 ? (string) $filters['min_orders'] : '-'
				)
			);
			?>
		</p>

		<div class="my-sms-wc-progress" data-campaign="<?php echo esc_attr( $id ); ?>" data-live="<?php echo esc_attr( $live ? 'yes' : 'no' ); ?>">
			<progress value="<?php echo esc_attr( $done ); ?>" max="<?php echo esc_attr( max( 1, $counts['total'] ) ); ?>"></progress>
			<div class="my-sms-wc-stats">
				<div><strong class="my-sms-wc-stat-total"><?php echo esc_html( $counts['total'] ); ?></strong><?php esc_html_e( 'Recipients', 'my-sms-gr' ); ?></div>
				<div><strong class="my-sms-wc-stat-sent"><?php echo esc_html( $counts['sent'] ); ?></strong><?php esc_html_e( 'Sent', 'my-sms-gr' ); ?></div>
				<div><strong class="my-sms-wc-stat-skipped"><?php echo esc_html( $counts['skipped'] ); ?></strong><?php esc_html_e( 'Skipped', 'my-sms-gr' ); ?></div>
				<div><strong class="my-sms-wc-stat-failed"><?php echo esc_html( $counts['failed'] ); ?></strong><?php esc_html_e( 'Failed', 'my-sms-gr' ); ?></div>
				<div><strong class="my-sms-wc-stat-pending"><?php echo esc_html( $counts['pending'] ); ?></strong><?php esc_html_e( 'Waiting', 'my-sms-gr' ); ?></div>
			</div>
		</div>

		<div class="my-sms-wc-actions">
			<?php
			if ( 'draft' === $campaign['status'] ) {
				echo '<a class="button" href="' . esc_url(
					My_SMS_WC_Admin::url(
						'campaigns',
						array(
							'view' => 'edit',
							'id'   => $id,
						)
					)
				) . '">' . esc_html__( 'Edit', 'my-sms-gr' ) . '</a> ';
				if ( $enabled ) {
					self::action_button( $id, 'start', __( 'Start campaign', 'my-sms-gr' ), 'button button-primary' );
				}
			}
			if ( 'running' === $campaign['status'] ) {
				self::action_button( $id, 'pause', __( 'Pause', 'my-sms-gr' ), 'button' );
			}
			if ( in_array( $campaign['status'], array( 'paused', 'paused_balance', 'paused_error' ), true ) && $enabled ) {
				self::action_button( $id, 'resume', __( 'Resume', 'my-sms-gr' ), 'button button-primary' );
			}
			if ( ! in_array( $campaign['status'], array( 'draft', 'completed', 'cancelled' ), true ) ) {
				self::action_button( $id, 'cancel', __( 'Cancel', 'my-sms-gr' ), 'button' );
			}
			if ( ! $live ) {
				self::action_button( $id, 'delete', __( 'Delete', 'my-sms-gr' ), 'button button-link-delete' );
			}
			?>
		</div>

		<?php
		if ( $counts['total'] > 0 ) {
			self::render_recipients( $campaign, $status_filter, $page, $counts );
		}
	}

	/**
	 * Render the recipient table.
	 *
	 * @param array<string,mixed> $campaign Campaign.
	 * @param string              $status   Status filter.
	 * @param int                 $page     Page number.
	 * @param array<string,int>   $counts   Counts.
	 * @return void
	 */
	private static function render_recipients( $campaign, $status, $page, $counts ) {
		$id    = (int) $campaign['id'];
		$rows  = My_SMS_WC_Campaigns::recipients( $id, $status, $page, self::PER_PAGE );
		$total = '' === $status ? $counts['total'] : ( isset( $counts[ $status ] ) ? $counts[ $status ] : count( $rows ) );
		echo '<h3>' . esc_html__( 'Recipients', 'my-sms-gr' ) . '</h3><p>';
		$links = array(
			''        => __( 'All', 'my-sms-gr' ),
			'sent'    => __( 'Sent', 'my-sms-gr' ),
			'skipped' => __( 'Skipped', 'my-sms-gr' ),
			'failed'  => __( 'Failed', 'my-sms-gr' ),
			'pending' => __( 'Waiting', 'my-sms-gr' ),
		);
		$parts = array();
		foreach ( $links as $key => $label ) {
			$url     = My_SMS_WC_Admin::url(
				'campaigns',
				array(
					'view'             => 'view',
					'id'               => $id,
					'recipient_status' => $key,
				)
			);
			$parts[] = '<a href="' . esc_url( $url ) . '"' . ( $key === $status ? ' class="my-sms-wc-current"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo wp_kses_post( implode( ' | ', $parts ) ) . '</p>';
		?>
		<table class="widefat striped">
			<thead><tr>
				<th><?php esc_html_e( 'Phone', 'my-sms-gr' ); ?></th>
				<th><?php esc_html_e( 'Name', 'my-sms-gr' ); ?></th>
				<th><?php esc_html_e( 'Status', 'my-sms-gr' ); ?></th>
				<th><?php esc_html_e( 'Details', 'my-sms-gr' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td><?php echo esc_html( $row['phone'] ); ?></td>
					<td><?php echo esc_html( trim( $row['first_name'] . ' ' . $row['last_name'] ) ); ?></td>
					<td><?php echo esc_html( $row['status'] ); ?></td>
					<td><?php echo esc_html( '' !== $row['message_id'] ? $row['message_id'] : $row['reason'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<p class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg(
							'paged',
							'%#%',
							My_SMS_WC_Admin::url(
								'campaigns',
								array(
									'view'             => 'view',
									'id'               => $id,
									'recipient_status' => $status,
								)
							)
						),
						'format'  => '',
						'current' => $page,
						'total'   => $pages,
					)
				)
			);
			echo '</p>';
		}
	}

	/**
	 * Print a one-button POST form for a campaign action.
	 *
	 * @param int    $id    Campaign id.
	 * @param string $action_key Action key.
	 * @param string $label Button label.
	 * @param string $css_class Button classes.
	 * @return void
	 */
	private static function action_button( $id, $action_key, $label, $css_class ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="my-sms-wc-inline-form">';
		echo '<input type="hidden" name="action" value="my_sms_wc_campaign_do" />';
		echo '<input type="hidden" name="do" value="' . esc_attr( $action_key ) . '" />';
		echo '<input type="hidden" name="campaign_id" value="' . esc_attr( $id ) . '" />';
		wp_nonce_field( 'my_sms_wc_campaign_' . $action_key . '_' . $id );
		echo '<button type="submit" class="' . esc_attr( $css_class ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}
}
