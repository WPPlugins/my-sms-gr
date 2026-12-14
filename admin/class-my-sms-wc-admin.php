<?php
/**
 * Admin menu, assets and shared helpers.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the WooCommerce > my-sms page.
 */
class My_SMS_WC_Admin {

	const PAGE = 'my-sms-woocommerce';

	/**
	 * Admin page hook suffix.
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
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_filter( 'woocommerce_screen_ids', array( __CLASS__, 'add_screen_id' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( MY_SMS_WC_FILE ), array( __CLASS__, 'action_links' ) );
		My_SMS_WC_Notices::init();
		My_SMS_WC_Settings_Page::init();
		My_SMS_WC_Campaigns_Page::init();
		My_SMS_WC_Sync_Page::init();
		My_SMS_WC_Bulk_Page::init();
	}

	/**
	 * Let WooCommerce load its product search and select scripts on the plugin page.
	 *
	 * @param string[] $ids Screen ids.
	 * @return string[]
	 */
	public static function add_screen_id( $ids ) {
		if ( '' !== self::$hook_suffix ) {
			$ids[] = self::$hook_suffix;
		}
		return $ids;
	}

	/**
	 * Add the submenu under WooCommerce.
	 *
	 * @return void
	 */
	public static function register_menu() {
		self::$hook_suffix = (string) add_submenu_page(
			'woocommerce',
			__( 'my-sms', 'my-sms-gr' ),
			__( 'my-sms', 'my-sms-gr' ),
			'manage_woocommerce',
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Plugin list links.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'my-sms-gr' ) . '</a>' );
		return $links;
	}

	/**
	 * URL of a plugin tab.
	 *
	 * @param string              $tab  Tab key.
	 * @param array<string,mixed> $args Extra query args.
	 * @return string
	 */
	public static function url( $tab = 'connection', array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::PAGE,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Tabs of the plugin page.
	 *
	 * @return array<string,string>
	 */
	public static function tabs() {
		return array(
			'connection' => __( 'Connection', 'my-sms-gr' ),
			'customers'  => __( 'Customer notifications', 'my-sms-gr' ),
			'admin'      => __( 'Admin notifications', 'my-sms-gr' ),
			'campaigns'  => __( 'Campaigns', 'my-sms-gr' ),
			'sync'       => __( 'Contacts & Segments', 'my-sms-gr' ),
		);
	}

	/**
	 * Current tab.
	 *
	 * @return string
	 */
	public static function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection';
		return isset( self::tabs()[ $tab ] ) ? $tab : 'connection';
	}

	/**
	 * Render the page shell.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'my-sms-gr' ), '', array( 'response' => 403 ) );
		}
		$current = self::current_tab();
		echo '<div class="wrap my-sms-wc-wrap"><h1>' . esc_html__( 'my-sms.gr – SMS & Viber Notifications for WooCommerce', 'my-sms-gr' ) . '</h1>';
		settings_errors();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( self::tabs() as $key => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
				esc_url( self::url( $key ) ),
				$key === $current ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		My_SMS_WC_Sync_Page::render_stuck_notice();

		if ( 'customers' === $current ) {
			My_SMS_WC_Settings_Page::render_customers();
		} elseif ( 'admin' === $current ) {
			My_SMS_WC_Settings_Page::render_admin();
		} elseif ( 'campaigns' === $current ) {
			My_SMS_WC_Campaigns_Page::render();
		} elseif ( 'sync' === $current ) {
			My_SMS_WC_Sync_Page::render();
		} else {
			My_SMS_WC_Settings_Page::render_connection();
		}
		echo '</div>';
	}

	/**
	 * Load CSS and JS on plugin screens only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public static function enqueue_assets( $hook ) {
		$screen    = get_current_screen();
		$order_id  = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		$is_plugin = self::$hook_suffix === $hook || My_SMS_WC_Bulk_Page::is_hook( $hook );
		$is_order  = $screen && $screen->id === $order_id;
		if ( ! $is_plugin && ! $is_order ) {
			return;
		}

		wp_enqueue_style( 'my-sms-wc-admin', MY_SMS_WC_URL . 'assets/admin.css', array(), MY_SMS_WC_VERSION );
		wp_enqueue_script( 'my-sms-wc-admin', MY_SMS_WC_URL . 'assets/admin.js', array( 'jquery' ), MY_SMS_WC_VERSION, true );
		wp_localize_script(
			'my-sms-wc-admin',
			'mySmsWc',
			array(
				'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
				'sendNonce'      => wp_create_nonce( 'my_sms_wc_send_order' ),
				'campaignNonce'  => wp_create_nonce( 'my_sms_wc_campaign_ajax' ),
				'bulkNonce'      => wp_create_nonce( 'my_sms_wc_bulk_ajax' ),
				'trackingNonce'  => wp_create_nonce( 'my_sms_wc_tracking_meta_keys' ),
				'trackingSample' => '1234567890',
				'channel'        => (string) My_SMS_WC_Settings::get( 'channel', 'sms' ),
				'maxLength'      => My_SMS_WC_Counter::MAX_LENGTH,
				'linkLength'     => My_SMS_WC_Counter::LINK_LENGTH,
				'gsmBasic'       => My_SMS_WC_Counter::GSM_BASIC,
				'gsmExtended'    => My_SMS_WC_Counter::GSM_EXTENDED,
				'i18n'           => array(
					'characters'        => __( 'characters', 'my-sms-gr' ),
					'sms'               => __( 'SMS parts', 'my-sms-gr' ),
					'smsOne'            => __( 'SMS part', 'my-sms-gr' ),
					'ucs2'              => __( 'Unicode', 'my-sms-gr' ),
					'tooLong'           => __( 'Too long', 'my-sms-gr' ),
					'sending'           => __( 'Sending...', 'my-sms-gr' ),
					'error'             => __( 'Request failed. Please try again.', 'my-sms-gr' ),
					'counting'          => __( 'Counting...', 'my-sms-gr' ),
					'keysLoading'       => __( 'Loading meta keys…', 'my-sms-gr' ),
					'keysNone'          => __( 'No meta keys found on recent orders.', 'my-sms-gr' ),
					'keysError'         => __( 'The meta keys could not be loaded.', 'my-sms-gr' ),
					/* translators: 1: meta key, 2: sample value, 3: number of orders. */
					'keyOption'         => __( '%1$s — e.g. %2$s (%3$d orders)', 'my-sms-gr' ),
					/* translators: 1: meta key, 2: number of orders. */
					'keyOptionNoSample' => __( '%1$s (%2$d orders)', 'my-sms-gr' ),
					'keysChoose'        => __( 'Choose from your recent orders…', 'my-sms-gr' ),
					/* translators: %s: example tracking link. */
					'exampleLink'       => __( 'Example link: %s', 'my-sms-gr' ),
					'exampleAuto'       => __( 'The link of the detected courier plugin is used.', 'my-sms-gr' ),
				),
			)
		);
	}

	/**
	 * Print variable chips that insert into a textarea.
	 *
	 * @param array<string,string> $variables Name => label.
	 * @return void
	 */
	public static function chips( array $variables ) {
		echo '<div class="my-sms-wc-chips">';
		foreach ( $variables as $name => $label ) {
			printf(
				'<button type="button" class="button button-small my-sms-wc-chip" data-var="{%1$s}" title="%2$s">{%1$s}</button> ',
				esc_attr( $name ),
				esc_attr( $label )
			);
		}
		echo '</div>';
	}
}
