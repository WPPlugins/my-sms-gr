<?php
/**
 * Bulk order message: orders list action and admin screens.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Compose, preview and results screens for messages to the customers of selected orders.
 */
class My_SMS_WC_Bulk_Page {

	const ACTION   = 'my_sms_wc_bulk_message';
	const PAGE     = 'my-sms-wc-bulk';
	const PER_PAGE = 50;

	/**
	 * Hook suffix of the hidden page.
	 *
	 * @var string
	 */
	private static $hook_suffix = '';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'register_action' ) );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'register_action' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'handle_action' ), 10, 3 );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'handle_action' ), 10, 3 );
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
		add_action( 'admin_notices', array( __CLASS__, 'list_notice' ) );
		add_action( 'admin_post_my_sms_wc_bulk_preview', array( __CLASS__, 'handle_preview' ) );
		add_action( 'admin_post_my_sms_wc_bulk_start', array( __CLASS__, 'handle_start' ) );
		add_action( 'admin_post_my_sms_wc_bulk_do', array( __CLASS__, 'handle_do' ) );
		add_action( 'wp_ajax_my_sms_wc_bulk_progress', array( __CLASS__, 'ajax_progress' ) );
	}

	/**
	 * Whether a screen hook is the bulk page.
	 *
	 * @param string $hook Hook suffix.
	 * @return bool
	 */
	public static function is_hook( $hook ) {
		return '' !== self::$hook_suffix && self::$hook_suffix === $hook;
	}

	/**
	 * Stop unless the user may send messages.
	 *
	 * @return void
	 */
	private static function authorize() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'my-sms-gr' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Add the bulk action to an orders list.
	 *
	 * @param array<string,string> $actions Actions.
	 * @return array<string,string>
	 */
	public static function register_action( $actions ) {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			$actions[ self::ACTION ] = __( 'Send my-sms.gr message', 'my-sms-gr' );
		}
		return $actions;
	}

	/**
	 * URL of the compose screen for a set of orders.
	 *
	 * @param int[] $ids    Order ids.
	 * @param int   $run_id Draft run whose texts are reused, 0 for none.
	 * @return string
	 */
	public static function compose_url( array $ids, $run_id = 0 ) {
		$token = wp_generate_password( 12, false );
		set_transient( self::selection_key( $token ), $ids, HOUR_IN_SECONDS );
		$args = array(
			'page'     => self::PAGE,
			'sel'      => $token,
			'_wpnonce' => wp_create_nonce( 'my_sms_wc_bulk_compose' ),
		);
		if ( $run_id > 0 ) {
			$args['from'] = (int) $run_id;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Transient key of a stored selection, scoped to the current user.
	 *
	 * @param string $token Selection token.
	 * @return string
	 */
	private static function selection_key( $token ) {
		return 'my_sms_wc_bulk_sel_' . get_current_user_id() . '_' . sanitize_key( $token );
	}

	/**
	 * URL of a run screen.
	 *
	 * @param int $run_id Run id.
	 * @return string
	 */
	public static function run_url( $run_id ) {
		return add_query_arg(
			array(
				'page'     => self::PAGE,
				'run'      => (int) $run_id,
				'_wpnonce' => wp_create_nonce( 'my_sms_wc_bulk_view_' . (int) $run_id ),
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Handle the bulk action: send the user to the compose screen.
	 *
	 * @param string           $redirect_to Redirect URL.
	 * @param string           $action      Chosen action.
	 * @param array<int,mixed> $ids        Selected order ids.
	 * @return string
	 */
	public static function handle_action( $redirect_to, $action, $ids ) {
		if ( self::ACTION !== $action ) {
			return $redirect_to;
		}
		self::authorize();
		$ids = My_SMS_WC_Bulk::parse_ids( is_array( $ids ) ? $ids : array() );
		if ( ! $ids ) {
			return add_query_arg( 'my_sms_wc_bulk_error', 'empty', $redirect_to );
		}
		if ( count( $ids ) > My_SMS_WC_Bulk::CAP ) {
			return add_query_arg( 'my_sms_wc_bulk_error', 'too_many', $redirect_to );
		}
		return self::compose_url( $ids );
	}

	/**
	 * Notice on the orders list after a rejected selection.
	 *
	 * @return void
	 */
	public static function list_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only allow-listed flag.
		$error = isset( $_GET['my_sms_wc_bulk_error'] ) ? sanitize_key( wp_unslash( $_GET['my_sms_wc_bulk_error'] ) ) : '';
		if ( 'empty' === $error ) {
			$text = __( 'Select at least one order.', 'my-sms-gr' );
		} elseif ( 'too_many' === $error ) {
			/* translators: %d: maximum number of orders. */
			$text = sprintf( __( 'You can message at most %d orders at a time.', 'my-sms-gr' ), My_SMS_WC_Bulk::CAP );
		} else {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Register the hidden page.
	 *
	 * @return void
	 */
	public static function register_page() {
		self::$hook_suffix = (string) add_submenu_page(
			'options.php',
			__( 'Send my-sms.gr message', 'my-sms-gr' ),
			__( 'Send my-sms.gr message', 'my-sms-gr' ),
			'manage_woocommerce',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Store a one-time message for the next page load.
	 *
	 * @param string $message Error message.
	 * @return void
	 */
	private static function flash( $message ) {
		set_transient( 'my_sms_wc_bulk_flash_' . get_current_user_id(), $message, MINUTE_IN_SECONDS );
	}

	/**
	 * Build the draft run from the compose form.
	 *
	 * @return void
	 */
	public static function handle_preview() {
		self::authorize();
		check_admin_referer( 'my_sms_wc_bulk_preview' );
		$ids   = My_SMS_WC_Bulk::parse_ids( isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '' );
		$sms   = isset( $_POST['sms_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['sms_text'] ) ) : '';
		$viber = isset( $_POST['viber_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['viber_text'] ) ) : '';

		$run_id = My_SMS_WC_Bulk::create_draft( $ids, $sms, $viber, get_current_user_id() );
		if ( is_wp_error( $run_id ) ) {
			self::flash( $run_id->get_error_message() );
			wp_safe_redirect( self::compose_url( $ids ) );
			exit;
		}
		wp_safe_redirect( self::run_url( $run_id ) );
		exit;
	}

	/**
	 * Start a prepared run.
	 *
	 * @return void
	 */
	public static function handle_start() {
		self::authorize();
		$run_id = isset( $_POST['run_id'] ) ? absint( $_POST['run_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below, the nonce is bound to the id.
		check_admin_referer( 'my_sms_wc_bulk_start_' . $run_id );
		$confirm = ! empty( $_POST['confirm'] );
		$result  = My_SMS_WC_Bulk::start( $run_id, $confirm );
		if ( true !== $result ) {
			self::flash( $result );
		}
		wp_safe_redirect( self::run_url( $run_id ) );
		exit;
	}

	/**
	 * Pause, resume or cancel a run.
	 *
	 * @return void
	 */
	public static function handle_do() {
		self::authorize();
		$run_id = isset( $_POST['run_id'] ) ? absint( $_POST['run_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below, the nonce is bound to the id.
		check_admin_referer( 'my_sms_wc_bulk_do_' . $run_id );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'pause' === $do ) {
			My_SMS_WC_Bulk::pause( $run_id );
		} elseif ( 'resume' === $do ) {
			My_SMS_WC_Bulk::resume( $run_id );
		} elseif ( 'cancel' === $do ) {
			My_SMS_WC_Bulk::cancel( $run_id );
		}
		wp_safe_redirect( self::run_url( $run_id ) );
		exit;
	}

	/**
	 * AJAX: run progress.
	 *
	 * @return void
	 */
	public static function ajax_progress() {
		check_ajax_referer( 'my_sms_wc_bulk_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'my-sms-gr' ) ), 403 );
		}
		$run = My_SMS_WC_Bulk::get( isset( $_POST['run_id'] ) ? absint( $_POST['run_id'] ) : 0 );
		if ( ! $run ) {
			wp_send_json_error( array( 'message' => __( 'Run not found.', 'my-sms-gr' ) ), 404 );
		}
		$counts = My_SMS_WC_Bulk::counts( $run['items'] );
		$labels = My_SMS_WC_Bulk::status_labels();
		wp_send_json_success(
			array(
				'status'       => $run['status'],
				'status_label' => isset( $labels[ $run['status'] ] ) ? $labels[ $run['status'] ] : $run['status'],
				'total'        => $counts['total'],
				'sent'         => $counts['sent'],
				'skipped'      => $counts['skipped'],
				'failed'       => $counts['failed'],
				'pending'      => $counts['pending'],
				'done'         => $counts['sent'] + $counts['skipped'] + $counts['failed'],
				'finished'     => 'running' !== $run['status'],
			)
		);
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public static function render() {
		self::authorize();
		echo '<div class="wrap my-sms-wc-wrap"><h1>' . esc_html__( 'Send my-sms.gr message', 'my-sms-gr' ) . '</h1>';
		$flash = get_transient( 'my_sms_wc_bulk_flash_' . get_current_user_id() );
		if ( $flash ) {
			delete_transient( 'my_sms_wc_bulk_flash_' . get_current_user_id() );
			echo '<div class="notice notice-error"><p>' . esc_html( (string) $flash ) . '</p></div>';
		}
		self::render_warning();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, the compose link is verified below.
		$run_id = isset( $_GET['run'] ) ? absint( $_GET['run'] ) : 0;
		$run    = $run_id ? My_SMS_WC_Bulk::get( $run_id ) : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified right below.
		$view = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( $run && ! wp_verify_nonce( $view, 'my_sms_wc_bulk_view_' . $run_id ) ) {
			echo '<p>' . esc_html__( 'This link has expired. Open the run again from the orders list.', 'my-sms-gr' ) . '</p></div>';
			return;
		}
		if ( $run && 'draft' === $run['status'] ) {
			self::render_preview( $run );
		} elseif ( $run ) {
			self::render_status( $run );
		} else {
			self::render_compose();
		}
		echo '</div>';
	}

	/**
	 * Transactional-only warning.
	 *
	 * @return void
	 */
	private static function render_warning() {
		echo '<div class="notice notice-warning inline"><p>' . wp_kses(
			sprintf(
				/* translators: %s: link to the Campaigns tab. */
				__( 'These are transactional messages about orders (for example delays or pickup information). They are sent without a consent check and without an unsubscribe link, so do not use them for promotions. For promotional messages use %s.', 'my-sms-gr' ),
				'<a href="' . esc_url( My_SMS_WC_Admin::url( 'campaigns' ) ) . '">' . esc_html__( 'Campaigns', 'my-sms-gr' ) . '</a>'
			),
			array(
				'a' => array( 'href' => array() ),
			)
		) . '</p></div>';
	}

	/**
	 * Compose screen.
	 *
	 * @return void
	 */
	private static function render_compose() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Verified right below.
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$token = isset( $_GET['sel'] ) ? sanitize_key( wp_unslash( $_GET['sel'] ) ) : '';
		$from  = isset( $_GET['from'] ) ? absint( $_GET['from'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$stored = '' !== $token ? get_transient( self::selection_key( $token ) ) : false;
		$ids    = My_SMS_WC_Bulk::parse_ids( is_array( $stored ) ? $stored : array() );
		if ( ! wp_verify_nonce( $nonce, 'my_sms_wc_bulk_compose' ) || ! $ids || count( $ids ) > My_SMS_WC_Bulk::CAP ) {
			echo '<p>' . esc_html__( 'Select orders in the orders list and choose the bulk action "Send my-sms.gr message". The selection may have expired (it is kept for one hour).', 'my-sms-gr' ) . '</p>';
			return;
		}
		$texts = array(
			'sms'   => '',
			'viber' => '',
		);
		$draft = $from ? My_SMS_WC_Bulk::get( $from ) : null;
		if ( $draft && 'draft' === $draft['status'] ) {
			$texts = array(
				'sms'   => (string) $draft['message'],
				'viber' => (string) $draft['viber_message'],
			);
		}
		?>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: number of orders. */
					_n( '%d order selected.', '%d orders selected.', count( $ids ), 'my-sms-gr' ),
					count( $ids )
				)
			);
			?>
			<?php
			echo esc_html(
				sprintf(
					/* translators: %d: maximum number of orders. */
					__( 'At most %d orders can be messaged per run.', 'my-sms-gr' ),
					My_SMS_WC_Bulk::CAP
				)
			);
			?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="my_sms_wc_bulk_preview" />
			<input type="hidden" name="ids" value="<?php echo esc_attr( implode( ',', $ids ) ); ?>" />
			<?php wp_nonce_field( 'my_sms_wc_bulk_preview' ); ?>
			<?php
			My_SMS_WC_Settings_Page::render_message_fields(
				'my-sms-wc-bulk',
				array(
					'sms'   => 'sms_text',
					'viber' => 'viber_text',
				),
				$texts,
				5
			);
			My_SMS_WC_Admin::chips( My_SMS_WC_Template::order_variables() );
			?>
			<p class="description"><?php esc_html_e( 'The variables are replaced separately for every order.', 'my-sms-gr' ); ?></p>
			<?php submit_button( __( 'Preview', 'my-sms-gr' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Preview screen of a draft run.
	 *
	 * @param array<string,mixed> $run Run.
	 * @return void
	 */
	private static function render_preview( array $run ) {
		$run_id  = (int) $run['id'];
		$summary = $run['summary'];
		$counts  = My_SMS_WC_Bulk::counts( $run['items'] );
		$count   = $counts['pending'];
		$large   = $count > My_SMS_WC_Bulk::CONFIRM_ABOVE;
		$ids     = array();
		foreach ( $run['items'] as $item ) {
			$ids[] = (int) $item['o'];
		}
		?>
		<h2><?php esc_html_e( 'Preview', 'my-sms-gr' ); ?></h2>
		<p>
			<strong><?php echo esc_html( sprintf( /* translators: %d: number of recipients. */ _n( '%d recipient', '%d recipients', $count, 'my-sms-gr' ), $count ) ); ?></strong>
			<?php esc_html_e( '(one message per mobile number: orders sharing a number are counted once).', 'my-sms-gr' ); ?>
		</p>
		<p><?php echo esc_html( self::estimate_text( $summary ) ); ?></p>
		<?php if ( isset( $summary['example'] ) && is_array( $summary['example'] ) ) : ?>
			<h3>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: order id. */
						__( 'Example (order #%d)', 'my-sms-gr' ),
						(int) $summary['example']['order_id']
					)
				);
				?>
			</h3>
			<?php if ( My_SMS_WC_Settings::uses_viber() ) : ?>
				<p><strong><?php esc_html_e( 'Viber text', 'my-sms-gr' ); ?></strong></p>
				<blockquote><?php echo nl2br( esc_html( (string) $summary['example']['viber'] ) ); ?></blockquote>
			<?php endif; ?>
			<?php if ( My_SMS_WC_Settings::uses_sms() ) : ?>
				<?php if ( My_SMS_WC_Settings::uses_viber() ) : ?>
					<p><strong><?php esc_html_e( 'SMS text', 'my-sms-gr' ); ?></strong></p>
				<?php endif; ?>
				<blockquote><?php echo nl2br( esc_html( (string) $summary['example']['sms'] ) ); ?></blockquote>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( $counts['skipped'] > 0 ) : ?>
			<h3><?php echo esc_html( sprintf( /* translators: %d: number of orders. */ __( 'Skipped orders (%d)', 'my-sms-gr' ), $counts['skipped'] ) ); ?></h3>
			<?php self::render_items( $run['items'], 'skipped', 1 ); ?>
		<?php endif; ?>

		<?php if ( $count > 0 ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="my_sms_wc_bulk_start" />
				<input type="hidden" name="run_id" value="<?php echo esc_attr( (string) $run_id ); ?>" />
				<?php wp_nonce_field( 'my_sms_wc_bulk_start_' . $run_id ); ?>
				<?php if ( $large ) : ?>
					<p>
						<label>
							<input type="checkbox" name="confirm" value="1" required />
							<?php echo esc_html( sprintf( /* translators: %s: estimate of messages. */ __( 'I confirm sending to more than 50 recipients. %s', 'my-sms-gr' ), self::estimate_text( $summary ) ) ); ?>
						</label>
					</p>
				<?php endif; ?>
				<?php submit_button( __( 'Send messages', 'my-sms-gr' ), 'primary', 'submit', false ); ?>
				<a class="button" href="<?php echo esc_url( self::compose_url( $ids, $run_id ) ); ?>"><?php esc_html_e( 'Edit message', 'my-sms-gr' ); ?></a>
			</form>
		<?php else : ?>
			<p><?php esc_html_e( 'There is nobody to send to.', 'my-sms-gr' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Estimated message count text.
	 *
	 * @param array<string,mixed> $summary Run summary.
	 * @return string
	 */
	public static function estimate_text( array $summary ) {
		$parts = array();
		if ( My_SMS_WC_Settings::uses_viber() ) {
			$parts[] = sprintf(
				/* translators: %d: number of Viber messages. */
				_n( '%d Viber message', '%d Viber messages', (int) $summary['viber_count'], 'my-sms-gr' ),
				(int) $summary['viber_count']
			);
		}
		if ( My_SMS_WC_Settings::uses_sms() ) {
			$parts[] = sprintf(
				/* translators: %d: number of SMS parts. */
				_n( '%d SMS part', '%d SMS parts', (int) $summary['sms_parts'], 'my-sms-gr' ),
				(int) $summary['sms_parts']
			);
		}
		return sprintf(
			/* translators: %s: estimated messages. */
			__( 'Estimated messages: %s.', 'my-sms-gr' ),
			implode( ' / ', $parts )
		);
	}

	/**
	 * Status and results screen.
	 *
	 * @param array<string,mixed> $run Run.
	 * @return void
	 */
	private static function render_status( array $run ) {
		$run_id = (int) $run['id'];
		$labels = My_SMS_WC_Bulk::status_labels();
		$counts = My_SMS_WC_Bulk::counts( $run['items'] );
		$live   = 'running' === $run['status'];
		$done   = $counts['sent'] + $counts['skipped'] + $counts['failed'];
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filters.
		$filter = isset( $_GET['item_status'] ) ? sanitize_key( wp_unslash( $_GET['item_status'] ) ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $filter, array( 'pending', 'sent', 'skipped', 'failed' ), true ) ) {
			$filter = '';
		}
		?>
		<p>
			<?php esc_html_e( 'Status:', 'my-sms-gr' ); ?>
			<strong class="my-sms-wc-status"><?php echo esc_html( isset( $labels[ $run['status'] ] ) ? $labels[ $run['status'] ] : $run['status'] ); ?></strong>
			<?php if ( '' !== (string) $run['last_error'] ) : ?>
				&mdash; <?php echo esc_html( (string) $run['last_error'] ); ?>
			<?php endif; ?>
		</p>
		<div class="my-sms-wc-progress" data-run="<?php echo esc_attr( (string) $run_id ); ?>" data-action="my_sms_wc_bulk_progress" data-nonce="bulkNonce" data-live="<?php echo esc_attr( $live ? 'yes' : 'no' ); ?>">
			<progress value="<?php echo esc_attr( (string) $done ); ?>" max="<?php echo esc_attr( (string) max( 1, $counts['total'] ) ); ?>"></progress>
			<div class="my-sms-wc-stats">
				<div><strong class="my-sms-wc-stat-total"><?php echo esc_html( (string) $counts['total'] ); ?></strong><?php esc_html_e( 'Orders', 'my-sms-gr' ); ?></div>
				<div><strong class="my-sms-wc-stat-sent"><?php echo esc_html( (string) $counts['sent'] ); ?></strong><?php esc_html_e( 'Sent', 'my-sms-gr' ); ?></div>
				<div><strong class="my-sms-wc-stat-skipped"><?php echo esc_html( (string) $counts['skipped'] ); ?></strong><?php esc_html_e( 'Skipped', 'my-sms-gr' ); ?></div>
				<div><strong class="my-sms-wc-stat-failed"><?php echo esc_html( (string) $counts['failed'] ); ?></strong><?php esc_html_e( 'Failed', 'my-sms-gr' ); ?></div>
				<div><strong class="my-sms-wc-stat-pending"><?php echo esc_html( (string) $counts['pending'] ); ?></strong><?php esc_html_e( 'Waiting', 'my-sms-gr' ); ?></div>
			</div>
		</div>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="my-sms-wc-actions">
			<input type="hidden" name="action" value="my_sms_wc_bulk_do" />
			<input type="hidden" name="run_id" value="<?php echo esc_attr( (string) $run_id ); ?>" />
			<?php wp_nonce_field( 'my_sms_wc_bulk_do_' . $run_id ); ?>
			<?php if ( 'running' === $run['status'] ) : ?>
				<button class="button" name="do" value="pause"><?php esc_html_e( 'Pause', 'my-sms-gr' ); ?></button>
			<?php endif; ?>
			<?php if ( in_array( $run['status'], array( 'paused', 'paused_balance', 'paused_error' ), true ) ) : ?>
				<button class="button button-primary" name="do" value="resume"><?php esc_html_e( 'Resume', 'my-sms-gr' ); ?></button>
			<?php endif; ?>
			<?php if ( ! in_array( $run['status'], array( 'completed', 'cancelled' ), true ) ) : ?>
				<button class="button" name="do" value="cancel"><?php esc_html_e( 'Cancel', 'my-sms-gr' ); ?></button>
			<?php endif; ?>
		</form>
		<?php
		self::render_items( $run['items'], $filter, $page, $run_id );
	}

	/**
	 * Table of orders with outcome and reason.
	 *
	 * @param array<int,array<string,mixed>> $items  Items.
	 * @param string                         $filter Status filter, empty for all.
	 * @param int                            $page   Page number.
	 * @param int                            $run_id Run id for pagination links, 0 for none.
	 * @return void
	 */
	private static function render_items( array $items, $filter, $page, $run_id = 0 ) {
		$rows = array();
		foreach ( $items as $item ) {
			if ( '' === $filter || $item['s'] === $filter ) {
				$rows[] = $item;
			}
		}
		$total = count( $rows );
		$rows  = array_slice( $rows, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$names = array(
			'pending' => __( 'Waiting', 'my-sms-gr' ),
			'sent'    => __( 'Sent', 'my-sms-gr' ),
			'skipped' => __( 'Skipped', 'my-sms-gr' ),
			'failed'  => __( 'Failed', 'my-sms-gr' ),
		);
		if ( $run_id ) {
			echo '<p>';
			foreach ( array_merge( array( '' => __( 'All', 'my-sms-gr' ) ), $names ) as $key => $label ) {
				printf(
					'<a href="%1$s"%2$s>%3$s</a> | ',
					esc_url( add_query_arg( 'item_status', $key, self::run_url( $run_id ) ) ),
					$key === $filter ? ' style="font-weight:600"' : '',
					esc_html( $label )
				);
			}
			echo '</p>';
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Order', 'my-sms-gr' ) . '</th><th>' . esc_html__( 'Result', 'my-sms-gr' ) . '</th><th>' . esc_html__( 'Reason', 'my-sms-gr' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $item ) {
			$order = wc_get_order( (int) $item['o'] );
			printf(
				'<tr><td><a href="%1$s">#%2$d</a></td><td>%3$s</td><td>%4$s</td></tr>',
				esc_url( $order ? $order->get_edit_order_url() : '' ),
				(int) $item['o'],
				esc_html( $names[ $item['s'] ] ),
				esc_html( My_SMS_WC_Bulk::reason_label( (string) $item['r'] ) )
			);
		}
		echo '</tbody></table>';
		if ( ! $run_id && $total > self::PER_PAGE ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of further orders. */
					__( '...and %d more.', 'my-sms-gr' ),
					$total - self::PER_PAGE
				)
			) . '</p>';
		}
		if ( $run_id && $total > self::PER_PAGE ) {
			echo '<p>';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', add_query_arg( 'item_status', $filter, self::run_url( $run_id ) ) ),
						'format'  => '',
						'current' => $page,
						'total'   => (int) ceil( $total / self::PER_PAGE ),
					)
				)
			);
			echo '</p>';
		}
	}
}
