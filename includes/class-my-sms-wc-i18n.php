<?php
/**
 * Multilingual support for WPML and Polylang.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Detects the active multilingual plugin and the language of an order.
 *
 * Nothing here executes WooCommerce or multilingual plugin code at load time.
 */
class My_SMS_WC_I18n {

	/**
	 * Active provider: polylang, wpml or an empty string.
	 *
	 * Polylang is checked first because it emulates the WPML filter API.
	 *
	 * @return string
	 */
	public static function provider() {
		if ( function_exists( 'pll_languages_list' ) && function_exists( 'pll_default_language' ) ) {
			return 'polylang';
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$active = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook.
			if ( is_array( $active ) && ! empty( $active ) ) {
				return 'wpml';
			}
		}
		return '';
	}

	/**
	 * Human readable name of the active provider.
	 *
	 * @return string
	 */
	public static function provider_label() {
		switch ( self::provider() ) {
			case 'polylang':
				return 'Polylang';
			case 'wpml':
				return 'WPML';
			default:
				return '';
		}
	}

	/**
	 * Normalise a language code.
	 *
	 * @param mixed $code Raw code.
	 * @return string Lowercase code made of a-z, 0-9, dash and underscore.
	 */
	public static function sanitize_code( $code ) {
		if ( ! is_scalar( $code ) ) {
			return '';
		}
		return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $code ) );
	}

	/**
	 * Configured languages.
	 *
	 * @return array<string,string> Code => label.
	 */
	public static function languages() {
		$languages = array();
		$provider  = self::provider();

		if ( 'polylang' === $provider ) {
			$slugs = pll_languages_list( array( 'fields' => 'slug' ) );
			$names = pll_languages_list( array( 'fields' => 'name' ) );
			$slugs = is_array( $slugs ) ? array_values( $slugs ) : array();
			$names = is_array( $names ) ? array_values( $names ) : array();
			foreach ( $slugs as $index => $slug ) {
				$code = self::sanitize_code( $slug );
				if ( '' === $code ) {
					continue;
				}
				$languages[ $code ] = isset( $names[ $index ] ) && '' !== (string) $names[ $index ] ? (string) $names[ $index ] : $code;
			}
		} elseif ( 'wpml' === $provider ) {
			$active = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook.
			foreach ( (array) $active as $key => $row ) {
				$row  = is_array( $row ) ? $row : array();
				$code = self::sanitize_code( isset( $row['code'] ) ? $row['code'] : $key );
				if ( '' === $code ) {
					continue;
				}
				$label = '';
				foreach ( array( 'native_name', 'translated_name' ) as $field ) {
					if ( '' === $label && isset( $row[ $field ] ) && is_scalar( $row[ $field ] ) ) {
						$label = (string) $row[ $field ];
					}
				}
				$languages[ $code ] = '' !== $label ? $label : $code;
			}
		}

		return $languages;
	}

	/**
	 * Default language code.
	 *
	 * @return string
	 */
	public static function default_language() {
		switch ( self::provider() ) {
			case 'polylang':
				return self::sanitize_code( pll_default_language( 'slug' ) );
			case 'wpml':
				return self::sanitize_code( apply_filters( 'wpml_default_language', null ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook.
			default:
				return '';
		}
	}

	/**
	 * Languages other than the default one.
	 *
	 * @return array<string,string> Code => label.
	 */
	public static function translatable_languages() {
		$languages = self::languages();
		unset( $languages[ self::default_language() ] );
		return $languages;
	}

	/**
	 * Whether WooCommerce stores orders in custom tables (HPOS).
	 *
	 * @return bool
	 */
	protected static function hpos_enabled() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Order language stored by Polylang for WooCommerce (works with HPOS).
	 *
	 * Every call is guarded: when the add-on API differs, an empty string is
	 * returned so that the other lookups can run.
	 *
	 * @param WC_Order $order Order.
	 * @return string Language slug, empty when unknown or the add-on is missing.
	 */
	protected static function polylang_woocommerce_language( $order ) {
		if ( ! class_exists( 'PLLWC_Data_Store' ) || ! method_exists( 'PLLWC_Data_Store', 'load' ) ) {
			return '';
		}
		try {
			$store = PLLWC_Data_Store::load( 'order_language' );
			if ( ! is_object( $store ) || ! method_exists( $store, 'get_language' ) ) {
				return '';
			}
			$value = $store->get_language( $order->get_id() );
		} catch ( \Throwable $e ) {
			return '';
		}
		return is_scalar( $value ) && false !== $value ? (string) $value : '';
	}

	/**
	 * Language code that is current for the visitor, empty when unknown.
	 *
	 * @return string
	 */
	public static function current_language() {
		$language = '';
		switch ( self::provider() ) {
			case 'polylang':
				if ( function_exists( 'pll_current_language' ) ) {
					$value = pll_current_language( 'slug' );
					if ( is_scalar( $value ) && false !== $value ) {
						$language = (string) $value;
					}
				}
				break;
			case 'wpml':
				$value = apply_filters( 'wpml_current_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API hook.
				if ( is_scalar( $value ) ) {
					$language = (string) $value;
				}
				break;
		}
		return self::sanitize_code( $language );
	}

	/**
	 * Language code of an order, empty when unknown or no multilingual plugin is active.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function order_language( $order ) {
		$provider = self::provider();
		if ( '' === $provider ) {
			return '';
		}

		$language = '';
		if ( 'wpml' === $provider ) {
			$value = $order->get_meta( 'wpml_language', true );
			if ( is_scalar( $value ) ) {
				$language = (string) $value;
			}
		} else {
			$language = self::polylang_woocommerce_language( $order );
			if ( '' === $language && function_exists( 'pll_get_post_language' ) && ! self::hpos_enabled() ) {
				$value = pll_get_post_language( $order->get_id(), 'slug' );
				if ( is_scalar( $value ) ) {
					$language = (string) $value;
				}
			}
		}

		/**
		 * Filters the language code of an order used to pick a message translation.
		 *
		 * @param string   $language Language code, empty when unknown.
		 * @param WC_Order $order    Order.
		 */
		$language = apply_filters( 'my_sms_wc_order_language', $language, $order );

		return self::sanitize_code( $language );
	}
}
