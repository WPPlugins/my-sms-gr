<?php
/**
 * Persistent admin notices.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores functional notices (failed sends, low balance) and renders them.
 */
class My_SMS_WC_Notices {

	const OPTION      = 'my_sms_wc_notices';
	const PAGE_SLUG   = 'my-sms-woocommerce';
	const AJAX_ACTION = 'my_sms_wc_dismiss_notice_ajax';
	const MAX_VISIBLE = 3;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
		add_action( 'admin_post_my_sms_wc_dismiss_notice', array( __CLASS__, 'handle_dismiss' ) );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'handle_ajax_dismiss' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Store a notice. The same code overwrites the previous one.
	 *
	 * @param string $code    Notice code.
	 * @param string $message Plain text message.
	 * @return void
	 */
	public static function add( $code, $message ) {
		$notices          = self::all();
		$notices[ $code ] = array(
			'message' => $message,
			'time'    => time(),
		);
		update_option( self::OPTION, $notices, false );
	}

	/**
	 * Remove a notice.
	 *
	 * @param string $code Notice code.
	 * @return void
	 */
	public static function remove( $code ) {
		$notices = self::all();
		if ( isset( $notices[ $code ] ) ) {
			unset( $notices[ $code ] );
			update_option( self::OPTION, $notices, false );
		}
	}

	/**
	 * Remove failure notices after a message went through.
	 *
	 * @return void
	 */
	public static function clear_failures() {
		if ( ! self::all() ) {
			return;
		}
		foreach ( array( 'insufficient_balance', 'unauthorized', 'invalid_sender' ) as $code ) {
			self::remove( $code );
		}
	}

	/**
	 * All stored notices.
	 *
	 * @return array<string,array{message:string,time:int}>
	 */
	public static function all() {
		$notices = get_option( self::OPTION, array() );
		return is_array( $notices ) ? $notices : array();
	}

	/**
	 * Whether the cached balance is below the configured threshold.
	 *
	 * @return string Empty when fine, otherwise the formatted balance.
	 */
	public static function low_balance() {
		$balance = get_transient( 'my_sms_wc_balance' );
		if ( false === $balance || '' === My_SMS_WC_Settings::token() || get_transient( 'my_sms_wc_low_snooze' ) ) {
			return '';
		}
		if ( (float) $balance < (float) My_SMS_WC_Settings::get( 'low_balance', '5.00' ) ) {
			return number_format_i18n( (float) $balance, 2 );
		}
		return '';
	}

	/**
	 * Whether the current admin screen is one of the plugin's own pages (all tabs, campaigns included).
	 *
	 * @return bool
	 */
	public static function is_plugin_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}
		$screen = get_current_screen();
		if ( ! is_object( $screen ) || ! is_string( $screen->id ) ) {
			return false;
		}
		$suffix = '_page_' . self::PAGE_SLUG;
		return substr( $screen->id, -strlen( $suffix ) ) === $suffix;
	}

	/**
	 * Load the dismiss script on the plugin's pages only.
	 *
	 * @return void
	 */
	public static function enqueue_assets() {
		if ( ! self::is_plugin_screen() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		wp_enqueue_script( 'my-sms-wc-notices', MY_SMS_WC_URL . 'assets/notices.js', array(), MY_SMS_WC_VERSION, true );
	}

	/**
	 * Notices to show: newest first, at most MAX_VISIBLE.
	 *
	 * @return array{shown:array<string,array{message:string,time:int}>,hidden:int}
	 */
	public static function visible() {
		$notices = self::all();
		$balance = self::low_balance();
		if ( '' !== $balance ) {
			$notices['low_balance'] = array(
				'message' => sprintf(
					/* translators: %s: current balance. */
					__( 'Your my-sms.gr balance is low (%s). Top up to keep order notifications flowing.', 'my-sms-gr' ),
					$balance
				),
				'time'    => time(),
			);
		}

		uasort(
			$notices,
			static function ( $a, $b ) {
				return (int) ( $b['time'] ?? 0 ) <=> (int) ( $a['time'] ?? 0 );
			}
		);

		return array(
			'shown'  => array_slice( $notices, 0, self::MAX_VISIBLE, true ),
			'hidden' => max( 0, count( $notices ) - self::MAX_VISIBLE ),
		);
	}

	/**
	 * Print notices on the plugin's own pages for shop managers.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::is_plugin_screen() ) {
			return;
		}

		$visible = self::visible();
		foreach ( $visible['shown'] as $code => $notice ) {
			$code = (string) $code;
			$url  = wp_nonce_url(
				add_query_arg(
					array(
						'action' => 'my_sms_wc_dismiss_notice',
						'code'   => $code,
					),
					admin_url( 'admin-post.php' )
				),
				'my_sms_wc_dismiss_' . $code
			);
			printf(
				'<div class="notice notice-warning is-dismissible" data-my-sms-code="%1$s" data-my-sms-action="%2$s" data-my-sms-nonce="%3$s"><p><strong>%4$s</strong> %5$s <a href="%6$s">%7$s</a></p></div>',
				esc_attr( $code ),
				esc_attr( self::AJAX_ACTION ),
				esc_attr( wp_create_nonce( 'my_sms_wc_dismiss_' . $code ) ),
				esc_html__( 'my-sms:', 'my-sms-gr' ),
				esc_html( $notice['message'] ),
				esc_url( $url ),
				esc_html__( 'Dismiss', 'my-sms-gr' )
			);
		}

		if ( $visible['hidden'] > 0 ) {
			printf(
				'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s</p></div>',
				esc_html__( 'my-sms:', 'my-sms-gr' ),
				esc_html(
					sprintf(
						/* translators: %d: number of notices that are not shown. */
						_n( '%d more notice. Dismiss the ones above to see it.', '%d more notices. Dismiss the ones above to see them.', $visible['hidden'], 'my-sms-gr' ),
						$visible['hidden']
					)
				)
			);
		}
	}

	/**
	 * Remove a notice, or snooze the low balance warning for a day.
	 *
	 * @param string $code Notice code.
	 * @return void
	 */
	public static function dismiss( $code ) {
		if ( 'low_balance' === $code ) {
			set_transient( 'my_sms_wc_low_snooze', 1, DAY_IN_SECONDS );
		} else {
			self::remove( $code );
		}
	}

	/**
	 * Handle the dismiss link.
	 *
	 * @return void
	 */
	public static function handle_dismiss() {
		$code = isset( $_GET['code'] ) ? sanitize_key( wp_unslash( $_GET['code'] ) ) : '';
		check_admin_referer( 'my_sms_wc_dismiss_' . $code );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'my-sms-gr' ), '', array( 'response' => 403 ) );
		}
		self::dismiss( $code );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Handle the dismiss button (X) of a notice.
	 *
	 * @return void
	 */
	public static function handle_ajax_dismiss() {
		$code = isset( $_POST['code'] ) ? sanitize_key( wp_unslash( $_POST['code'] ) ) : '';
		check_ajax_referer( 'my_sms_wc_dismiss_' . $code, 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
			return;
		}
		self::dismiss( $code );
		wp_send_json_success();
	}
}
