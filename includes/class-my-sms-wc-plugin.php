<?php
/**
 * Plugin bootstrap.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads the plugin components once WooCommerce is available.
 */
class My_SMS_WC_Plugin {

	const DISMISSED_META          = 'my_sms_wc_dismissed_wc_missing';
	const UPGRADE_RETRY_TRANSIENT = 'my_sms_wc_upgrade_retry';

	/**
	 * Boot the plugin.
	 *
	 * @return void
	 */
	public static function boot() {
		load_plugin_textdomain( 'my-sms-gr', false, dirname( plugin_basename( MY_SMS_WC_FILE ) ) . '/languages' );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_woocommerce_notice' ) );
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_missing_woocommerce_script' ) );
			add_action( 'wp_ajax_my_sms_wc_dismiss_wc_missing', array( __CLASS__, 'dismiss_missing_woocommerce_notice' ) );
			return;
		}

		self::load_files();
		self::maybe_upgrade();

		My_SMS_WC_Order_Notifications::init();
		My_SMS_WC_Customer_Messages::init();
		My_SMS_WC_Public_API::init();
		My_SMS_WC_Courier_Tracking::init();
		My_SMS_WC_Admin_Notifications::init();
		My_SMS_WC_Consent::init();
		My_SMS_WC_Outbox::init();
		My_SMS_WC_Sync::init();
		My_SMS_WC_Segments::init();
		My_SMS_WC_Abandoned_Cart::init();
		My_SMS_WC_Account_Consent::init();
		My_SMS_WC_Campaigns::init();
		My_SMS_WC_Bulk::init();

		if ( is_admin() ) {
			My_SMS_WC_Admin::init();
			My_SMS_WC_Order_Metabox::init();
		}
	}

	/**
	 * Require all class files.
	 *
	 * @return void
	 */
	public static function load_files() {
		$files = array(
			'includes/class-my-sms-wc-settings.php',
			'includes/class-my-sms-wc-phone.php',
			'includes/class-my-sms-wc-counter.php',
			'includes/class-my-sms-wc-template.php',
			'includes/class-my-sms-wc-result.php',
			'includes/class-my-sms-wc-api-client.php',
			'includes/class-my-sms-wc-sender.php',
			'includes/class-my-sms-wc-notices.php',
			'includes/class-my-sms-wc-i18n.php',
			'includes/class-my-sms-wc-courier-tracking.php',
			'includes/class-my-sms-wc-tracking-meta-keys.php',
			'includes/class-my-sms-wc-public-api.php',
			'includes/class-my-sms-wc-order-notifications.php',
			'includes/class-my-sms-wc-customer-messages.php',
			'includes/class-my-sms-wc-admin-notifications.php',
			'includes/class-my-sms-wc-suppression.php',
			'includes/class-my-sms-wc-consent.php',
			'includes/class-my-sms-wc-outbox-store.php',
			'includes/class-my-sms-wc-outbox-runner.php',
			'includes/class-my-sms-wc-outbox.php',
			'includes/class-my-sms-wc-sync.php',
			'includes/class-my-sms-wc-abandoned-cart.php',
			'includes/class-my-sms-wc-segments.php',
			'includes/class-my-sms-wc-segment-runner.php',
			'includes/class-my-sms-wc-account-consent.php',
			'includes/class-my-sms-wc-campaigns.php',
			'includes/class-my-sms-wc-bulk.php',
			'admin/class-my-sms-wc-admin.php',
			'admin/class-my-sms-wc-settings-page.php',
			'admin/class-my-sms-wc-order-metabox.php',
			'admin/class-my-sms-wc-campaigns-page.php',
			'admin/class-my-sms-wc-bulk-page.php',
			'admin/class-my-sms-wc-sync-page.php',
		);

		foreach ( $files as $file ) {
			require_once MY_SMS_WC_DIR . $file;
		}
	}

	/**
	 * Plugin activation: create tables when WooCommerce is available.
	 *
	 * @return void
	 */
	public static function activate() {
		self::load_files();
		self::create_tables();
		self::migrate_viber_texts();
		update_option( 'my_sms_wc_db_version', MY_SMS_WC_DB_VERSION, false );
	}

	/**
	 * Copy the SMS texts into the new Viber texts (idempotent).
	 *
	 * @return bool True when every copy succeeded.
	 */
	public static function migrate_viber_texts() {
		$options   = My_SMS_WC_Settings::migrate_viber_texts();
		$campaigns = My_SMS_WC_Campaigns::migrate_viber_texts();
		return $options && $campaigns;
	}

	/**
	 * Run database upgrades when the stored version is outdated.
	 *
	 * A failed upgrade is retried at most once an hour and shows an admin notice.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'my_sms_wc_db_version' ) === MY_SMS_WC_DB_VERSION || get_transient( self::UPGRADE_RETRY_TRANSIENT ) ) {
			return;
		}

		self::create_tables();
		if ( self::migrate_viber_texts() ) {
			update_option( 'my_sms_wc_db_version', MY_SMS_WC_DB_VERSION, false );
			My_SMS_WC_Notices::remove( 'upgrade_failed' );
			return;
		}

		set_transient( self::UPGRADE_RETRY_TRANSIENT, 1, HOUR_IN_SECONDS );
		My_SMS_WC_Notices::add( 'upgrade_failed', __( 'The database upgrade did not finish. The plugin will try again within the hour. If this notice stays, deactivate and activate the plugin or contact support.', 'my-sms-gr' ) );
	}

	/**
	 * Create or update the custom tables.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$consent = My_SMS_WC_Consent::table();
		$camps   = My_SMS_WC_Campaigns::table();
		$recips  = My_SMS_WC_Campaigns::recipients_table();
		$suppr   = My_SMS_WC_Suppression::table();
		$bulk    = My_SMS_WC_Bulk::table();

		$outbox = My_SMS_WC_Outbox::table();
		$aband  = My_SMS_WC_Abandoned_Cart::table();

		dbDelta(
			"CREATE TABLE {$outbox} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(20) NOT NULL,
  bucket varchar(80) NOT NULL DEFAULT '',
  mobile varchar(20) NOT NULL DEFAULT '',
  payload longtext NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'pending',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  next_at datetime NOT NULL,
  last_error varchar(190) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status_id (status,id),
  KEY bucket_id (bucket,id)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$aband} (
  phone varchar(20) NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source varchar(10) NOT NULL DEFAULT '',
  since datetime NOT NULL,
  added_at datetime NOT NULL,
  PRIMARY KEY  (phone)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$bulk} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'draft',
  message text NOT NULL,
  viber_message text NOT NULL,
  items longtext NOT NULL,
  summary longtext NOT NULL,
  total int(10) unsigned NOT NULL DEFAULT 0,
  sent int(10) unsigned NOT NULL DEFAULT 0,
  skipped int(10) unsigned NOT NULL DEFAULT 0,
  failed int(10) unsigned NOT NULL DEFAULT 0,
  last_error varchar(250) NOT NULL DEFAULT '',
  locked_until datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  rate_limited_since datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  started_at datetime DEFAULT NULL,
  finished_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY updated_at (updated_at)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$suppr} (
  hash char(64) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (hash)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$consent} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  phone varchar(20) NOT NULL,
  email varchar(190) NOT NULL DEFAULT '',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'yes',
  source varchar(30) NOT NULL DEFAULT '',
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  consented_at datetime NOT NULL,
  last_order_date datetime DEFAULT NULL,
  synced_status varchar(10) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY phone (phone),
  KEY email (email),
  KEY status (status)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$camps} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL DEFAULT '',
  message text NOT NULL,
  viber_message text NOT NULL,
  filters longtext NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'draft',
  last_error varchar(255) NOT NULL DEFAULT '',
  total int(10) unsigned NOT NULL DEFAULT 0,
  sent int(10) unsigned NOT NULL DEFAULT 0,
  skipped int(10) unsigned NOT NULL DEFAULT 0,
  failed int(10) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  started_at datetime DEFAULT NULL,
  finished_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$recips} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  campaign_id bigint(20) unsigned NOT NULL,
  phone varchar(20) NOT NULL,
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'pending',
  reason varchar(190) NOT NULL DEFAULT '',
  message_id varchar(64) NOT NULL DEFAULT '',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  batch_token varchar(32) NOT NULL DEFAULT '',
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY campaign_phone (campaign_id,phone),
  KEY campaign_status (campaign_id,status)
) {$charset};"
		);

		My_SMS_WC_Bulk::backfill_updated_at();
	}

	/**
	 * Whether the current screen is the Plugins list.
	 *
	 * @return bool
	 */
	private static function is_plugins_screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return is_object( $screen ) && 'plugins' === $screen->id;
	}

	/**
	 * Admin notice shown on the Plugins screen while WooCommerce is not active.
	 *
	 * @return void
	 */
	public static function missing_woocommerce_notice() {
		if ( ! current_user_can( 'activate_plugins' ) || ! self::is_plugins_screen() ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::DISMISSED_META, true ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error is-dismissible" data-my-sms-code="missing_woocommerce" data-my-sms-action="my_sms_wc_dismiss_wc_missing" data-my-sms-nonce="%1$s"><p>%2$s</p></div>',
			esc_attr( wp_create_nonce( 'my_sms_wc_dismiss_missing_woocommerce' ) ),
			esc_html__( 'my-sms.gr – SMS & Viber Notifications for WooCommerce requires WooCommerce to be installed and active.', 'my-sms-gr' )
		);
	}

	/**
	 * Load the dismiss script for the missing WooCommerce notice.
	 *
	 * @return void
	 */
	public static function enqueue_missing_woocommerce_script() {
		if ( ! current_user_can( 'activate_plugins' ) || ! self::is_plugins_screen() ) {
			return;
		}
		wp_enqueue_script( 'my-sms-wc-notices', MY_SMS_WC_URL . 'assets/notices.js', array(), MY_SMS_WC_VERSION, true );
	}

	/**
	 * Remember that the current user dismissed the missing WooCommerce notice.
	 *
	 * @return void
	 */
	public static function dismiss_missing_woocommerce_notice() {
		check_ajax_referer( 'my_sms_wc_dismiss_missing_woocommerce', 'nonce' );
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
			return;
		}
		update_user_meta( get_current_user_id(), self::DISMISSED_META, 1 );
		wp_send_json_success();
	}
}
