<?php
/**
 * Tracking numbers from Greek courier plugins.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fills the tracking number from the order meta written by courier plugins.
 *
 * Only runs when My_SMS_WC_Template::tracking() found nothing, so the meta key
 * setting, _tracking_number and WooCommerce Shipment Tracking keep priority.
 */
class My_SMS_WC_Courier_Tracking {

	const PLACEHOLDER = '{tracking_number}';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'my_sms_wc_tracking', array( __CLASS__, 'filter_tracking' ), 5, 2 );
	}

	/**
	 * Known courier plugins and the order meta keys they store vouchers in.
	 *
	 * @return array<string,array{label:string,meta_keys:string[],url:string}>
	 */
	public static function adapters() {
		$presets  = self::default_presets();
		$defaults = array(
			'acs'            => array(
				'label'     => 'ACS Courier',
				'meta_keys' => array( '_athac_voucher', '_woo_zo_myacs_reference' ),
				'url'       => $presets['acs']['url'],
			),
			'elta'           => array(
				'label'     => 'ELTA Courier',
				'meta_keys' => array( '_athel_voucher' ),
				'url'       => $presets['elta']['url'],
			),
			'geniki'         => array(
				'label'     => 'Geniki Taxydromiki',
				'meta_keys' => array( '_athgt_voucher', 'geniki-taxidromiki-voucher-number' ),
				'url'       => $presets['geniki']['url'],
			),
			'boxnow'         => array(
				'label'     => 'BOX NOW',
				'meta_keys' => array( '_boxnow_parcel_ids', '_boxnow_parcel_id' ),
				'url'       => '',
			),
			'courier_center' => array(
				'label'     => 'Courier Center',
				'meta_keys' => array( '_athcc_voucher', '_cc_tracking_number' ),
				'url'       => '',
			),
		);

		/**
		 * Filters the courier adapters.
		 *
		 * Each adapter is an array with label (string), meta_keys (string[]) and
		 * url (optional link pattern containing {tracking_number}).
		 *
		 * @param array $defaults Adapters keyed by slug.
		 */
		$adapters = apply_filters( 'my_sms_wc_courier_adapters', $defaults );
		return is_array( $adapters ) ? $adapters : $defaults;
	}

	/**
	 * Verified default link presets.
	 *
	 * @return array<string,array{label:string,url:string}>
	 */
	private static function default_presets() {
		return array(
			'acs'     => array(
				'label' => 'ACS Courier',
				'url'   => 'https://www.acscourier.net/el/myacs/anafores-apostolwn/anazitisi-apostolwn/?generalCode={tracking_number}',
			),
			'elta'    => array(
				'label' => 'ELTA Courier',
				'url'   => 'https://www.elta-courier.gr/search?br={tracking_number}',
			),
			'speedex' => array(
				'label' => 'Speedex',
				'url'   => 'https://www.speedex.gr/isapohi.asp?voucher_code={tracking_number}',
			),
			'geniki'  => array(
				'label' => 'Geniki Taxydromiki',
				'url'   => 'https://taxydromiki.com/track/{tracking_number}/',
			),
		);
	}

	/**
	 * Ready tracking links of couriers whose page reads the number from the URL.
	 *
	 * @return array<string,array{label:string,url:string}>
	 */
	public static function link_presets() {
		/**
		 * Filters the ready tracking link presets.
		 *
		 * @param array $presets Presets keyed by slug, each with label and url.
		 */
		$presets = apply_filters( 'my_sms_wc_tracking_link_presets', self::default_presets() );
		$valid   = array();
		if ( ! is_array( $presets ) ) {
			return $valid;
		}
		foreach ( $presets as $slug => $preset ) {
			if ( ! is_string( $slug ) || '' === $slug || ! is_array( $preset ) || empty( $preset['label'] ) || ! is_string( $preset['label'] ) || empty( $preset['url'] ) || ! is_string( $preset['url'] ) ) {
				continue;
			}
			if ( '' === My_SMS_WC_Settings::sanitize_tracking_url_template( $preset['url'] ) ) {
				continue;
			}
			$valid[ $slug ] = array(
				'label' => $preset['label'],
				'url'   => $preset['url'],
			);
		}
		return $valid;
	}

	/**
	 * Labels of the supported couriers, for the settings screen.
	 *
	 * @return string[]
	 */
	public static function labels() {
		$labels = array();
		foreach ( self::adapters() as $adapter ) {
			if ( is_array( $adapter ) && ! empty( $adapter['label'] ) && is_scalar( $adapter['label'] ) ) {
				$labels[] = (string) $adapter['label'];
			}
		}
		return $labels;
	}

	/**
	 * Fill the tracking number and link from courier plugin meta.
	 *
	 * @param mixed    $tracking Array with number and url keys.
	 * @param WC_Order $order    Order.
	 * @return array{number:string,url:string}
	 */
	public static function filter_tracking( $tracking, $order ) {
		$tracking = is_array( $tracking ) ? $tracking : array();
		$number   = isset( $tracking['number'] ) && is_scalar( $tracking['number'] ) ? (string) $tracking['number'] : '';
		$url      = isset( $tracking['url'] ) && is_scalar( $tracking['url'] ) ? (string) $tracking['url'] : '';

		$matched = null;
		if ( '' === $number && is_object( $order ) ) {
			foreach ( self::adapters() as $adapter ) {
				$found = self::find_number( $adapter, $order );
				if ( '' === $found ) {
					continue;
				}
				$number  = $found;
				$matched = $adapter;
				break;
			}
		} elseif ( '' !== $number && '' === $url && is_object( $order ) ) {
			foreach ( self::adapters() as $adapter ) {
				if ( self::find_number( $adapter, $order ) === $number ) {
					$matched = $adapter;
					break;
				}
			}
		}

		if ( '' !== $number && '' === $url ) {
			$template = (string) My_SMS_WC_Settings::get( 'tracking_url_template' );
			if ( '' !== $template ) {
				$url = self::build_url( $template, $number );
			} elseif ( is_array( $matched ) && ! empty( $matched['url'] ) && is_string( $matched['url'] ) ) {
				$url = self::build_url( $matched['url'], $number );
			}
		}

		return array(
			'number' => $number,
			'url'    => $url,
		);
	}

	/**
	 * Read the first usable tracking number of one adapter.
	 *
	 * @param mixed    $adapter Adapter definition.
	 * @param WC_Order $order   Order.
	 * @return string Empty when nothing was found.
	 */
	private static function find_number( $adapter, $order ) {
		if ( ! is_array( $adapter ) || empty( $adapter['meta_keys'] ) || ! is_array( $adapter['meta_keys'] ) ) {
			return '';
		}
		foreach ( $adapter['meta_keys'] as $key ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			$value  = $order->get_meta( $key, true );
			$values = is_array( $value ) ? $value : array( $value );
			foreach ( $values as $candidate ) {
				if ( ( is_string( $candidate ) || is_int( $candidate ) || is_float( $candidate ) ) && '' !== trim( (string) $candidate ) ) {
					return trim( (string) $candidate );
				}
			}
		}
		return '';
	}

	/**
	 * Insert a tracking number into a link pattern.
	 *
	 * @param string $pattern Link pattern containing {tracking_number}.
	 * @param string $number  Tracking number.
	 * @return string
	 */
	private static function build_url( $pattern, $number ) {
		if ( false === strpos( $pattern, self::PLACEHOLDER ) ) {
			return '';
		}
		return str_replace( self::PLACEHOLDER, rawurlencode( $number ), $pattern );
	}
}
