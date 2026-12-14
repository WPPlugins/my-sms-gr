<?php
/**
 * Order edit screen metabox.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lets staff send a single message from an order.
 */
class My_SMS_WC_Order_Metabox {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'register' ) );
		add_action( 'wp_ajax_my_sms_wc_send_order_message', array( __CLASS__, 'ajax_send' ) );
	}

	/**
	 * Add the metabox on the order screen (HPOS or legacy).
	 *
	 * @return void
	 */
	public static function register() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box(
			'my_sms_wc_metabox',
			__( 'my-sms: send message', 'my-sms-gr' ),
			array( __CLASS__, 'render' ),
			$screen,
			'side',
			'default'
		);
	}

	/**
	 * Render the metabox.
	 *
	 * @param WP_Post|WC_Order $post_or_order Legacy post or HPOS order.
	 * @return void
	 */
	public static function render( $post_or_order ) {
		$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$phone = My_SMS_WC_Phone::from_order( $order );
		if ( null === $phone ) {
			echo '<p>' . esc_html__( 'This order has no valid Greek mobile number (69XXXXXXXX), so no message can be sent.', 'my-sms-gr' ) . '</p>';
			return;
		}
		if ( '' === My_SMS_WC_Settings::token() ) {
			echo '<p>' . esc_html__( 'Add your API token in WooCommerce > my-sms first.', 'my-sms-gr' ) . '</p>';
			return;
		}
		?>
		<div class="my-sms-wc-metabox" data-order="<?php echo esc_attr( $order->get_id() ); ?>">
			<p>
				<?php
				printf(
					/* translators: %s: phone number. */
					esc_html__( 'To: %s', 'my-sms-gr' ),
					'<strong>' . esc_html( $phone ) . '</strong>'
				);
				?>
			</p>
			<label class="screen-reader-text" for="my-sms-wc-text"><?php esc_html_e( 'Message', 'my-sms-gr' ); ?></label>
			<textarea id="my-sms-wc-text" class="widefat my-sms-wc-message" rows="4" data-counter="1"></textarea>
			<span class="my-sms-wc-counter" aria-live="polite"></span>
			<?php My_SMS_WC_Admin::chips( My_SMS_WC_Template::order_variables() ); ?>
			<p>
				<button type="button" class="button button-primary my-sms-wc-send"><?php esc_html_e( 'Send', 'my-sms-gr' ); ?></button>
				<span class="spinner my-sms-wc-spinner"></span>
			</p>
			<p class="my-sms-wc-result" role="status" aria-live="polite"></p>
		</div>
		<?php
	}

	/**
	 * AJAX: send the message.
	 *
	 * @return void
	 */
	public static function ajax_send() {
		check_ajax_referer( 'my_sms_wc_send_order', 'nonce' );

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		if ( ! $order_id || ! current_user_can( 'edit_shop_order', $order_id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'my-sms-gr' ) ), 403 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'my-sms-gr' ) ), 404 );
		}

		$template = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		$text     = My_SMS_WC_Template::render( $template, My_SMS_WC_Template::order_vars( $order ) );
		if ( '' === $text ) {
			wp_send_json_error( array( 'message' => __( 'Write a message first.', 'my-sms-gr' ) ) );
		}

		$result = My_SMS_WC_Order_Notifications::deliver( $order, $text, __( 'a manual message', 'my-sms-gr' ), 1, null );
		if ( $result->is_sent() ) {
			wp_send_json_success( array( 'message' => __( 'Message sent. See the order notes for details.', 'my-sms-gr' ) ) );
		}
		$message = My_SMS_WC_Result::DUPLICATE === $result->outcome
			? __( 'The same text was already sent to this number within the last hour.', 'my-sms-gr' )
			: $result->message;
		wp_send_json_error( array( 'message' => $message ) );
	}
}
