<?php
/**
 * Plugin Name:       my-sms.gr – SMS & Viber Notifications for WooCommerce
 * Plugin URI:        https://my-sms.gr/
 * Description:       Send SMS and Viber messages to WooCommerce customers and run consent-based marketing campaigns through my-sms.gr.
 * Version:           1.3.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            JK Software
 * Author URI:        https://jksoftware.gr/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       my-sms-gr
 * Domain Path:       /languages
 * WC requires at least: 8.9
 * WC tested up to:   11.3
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

// The plugin was previously distributed as my-sms-gr-for-woocommerce; do not load a second copy next to it.
if ( defined( 'MY_SMS_WC_VERSION' ) ) {
	return;
}

define( 'MY_SMS_WC_VERSION', '1.3.0' );
define( 'MY_SMS_WC_DB_VERSION', '6' );
define( 'MY_SMS_WC_FILE', __FILE__ );
define( 'MY_SMS_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'MY_SMS_WC_URL', plugin_dir_url( __FILE__ ) );
define( 'MY_SMS_WC_GROUP', 'my-sms-woocommerce' );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MY_SMS_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MY_SMS_WC_FILE, true );
		}
	}
);

require_once MY_SMS_WC_DIR . 'includes/class-my-sms-wc-plugin.php';
require_once MY_SMS_WC_DIR . 'includes/my-sms-wc-functions.php';

register_activation_hook( __FILE__, array( 'My_SMS_WC_Plugin', 'activate' ) );

add_action( 'plugins_loaded', array( 'My_SMS_WC_Plugin', 'boot' ) );
