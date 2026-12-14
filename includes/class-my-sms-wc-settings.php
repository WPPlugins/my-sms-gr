<?php
/**
 * Settings access and sanitisation.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads and sanitises plugin options.
 */
class My_SMS_WC_Settings {

	const OPTION_CONNECTION = 'my_sms_wc_settings';
	const OPTION_STATUSES   = 'my_sms_wc_order_statuses';
	const OPTION_ADMIN      = 'my_sms_wc_admin';
	const OPTION_EVENTS     = 'my_sms_wc_customer_events';
	const DEFAULT_API_BASE  = 'https://my-sms.gr/api/v2';

	/**
	 * Allowed channels.
	 *
	 * @return string[]
	 */
	public static function channels() {
		return array( 'sms', 'viber', 'viber_sms' );
	}

	/**
	 * Whether the configured channel sends a Viber text.
	 *
	 * @return bool
	 */
	public static function uses_viber() {
		return 'sms' !== self::channel();
	}

	/**
	 * Whether the configured channel sends an SMS text.
	 *
	 * @return bool
	 */
	public static function uses_sms() {
		return 'viber' !== self::channel();
	}

	/**
	 * The configured channel, sms when unset or unknown.
	 *
	 * @return string
	 */
	public static function channel() {
		$channel = (string) self::get( 'channel', 'sms' );
		return in_array( $channel, self::channels(), true ) ? $channel : 'sms';
	}

	/**
	 * Whether a Viber text is over the 1000 character limit.
	 *
	 * @param string $text Viber text.
	 * @return bool
	 */
	public static function viber_too_long( $text ) {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( (string) $text ) : strlen( (string) $text );
		return $length > My_SMS_WC_Counter::MAX_LENGTH;
	}

	/**
	 * Default connection settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'token'                 => '',
			'sender_id'             => '',
			'channel'               => 'sms',
			'low_balance'           => '5.00',
			'tracking_meta_key'     => '',
			'tracking_url_template' => '',
			'consent_label'         => '',
			'delete_data'           => 'no',
		);
	}

	/**
	 * Get all connection settings merged with defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		$saved = get_option( self::OPTION_CONNECTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	/**
	 * Get one connection setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $fallback Fallback value.
	 * @return mixed
	 */
	public static function get( $key, $fallback = '' ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : $fallback;
	}

	/**
	 * API token.
	 *
	 * @return string
	 */
	public static function token() {
		return (string) self::get( 'token' );
	}

	/**
	 * Masked token for display.
	 *
	 * @return string
	 */
	public static function masked_token() {
		$token = self::token();
		if ( '' === $token ) {
			return '';
		}
		return '****' . substr( $token, -4 );
	}

	/**
	 * API base URL. Only a constant can override it.
	 *
	 * @return string
	 */
	public static function api_base() {
		$base = defined( 'MY_SMS_WC_API_BASE' ) ? (string) MY_SMS_WC_API_BASE : self::DEFAULT_API_BASE;
		return untrailingslashit( $base );
	}

	/**
	 * Option name -> sanitised value for the connection tab.
	 *
	 * @param mixed $input Raw posted value.
	 * @return array<string,mixed>
	 */
	public static function sanitize_connection( $input ) {
		$input = is_array( $input ) ? $input : array();
		$old   = self::all();
		$new   = $old;

		$remove = ! empty( $input['remove_token'] );
		$token  = isset( $input['token'] ) ? trim( sanitize_text_field( $input['token'] ) ) : '';
		if ( $remove ) {
			$new['token'] = '';
		} elseif ( '' !== $token && 0 !== strpos( $token, '*' ) ) {
			$new['token'] = $token;
		}

		$new['sender_id'] = isset( $input['sender_id'] ) ? (string) absint( $input['sender_id'] ) : $old['sender_id'];
		if ( '0' === $new['sender_id'] ) {
			$new['sender_id'] = '';
		}

		$channel        = isset( $input['channel'] ) ? sanitize_key( $input['channel'] ) : $old['channel'];
		$new['channel'] = in_array( $channel, self::channels(), true ) ? $channel : 'sms';

		$low                = isset( $input['low_balance'] ) ? str_replace( ',', '.', sanitize_text_field( $input['low_balance'] ) ) : $old['low_balance'];
		$new['low_balance'] = is_numeric( $low ) && (float) $low >= 0 ? number_format( (float) $low, 2, '.', '' ) : '5.00';

		$new['tracking_meta_key'] = isset( $input['tracking_meta_key'] ) ? sanitize_text_field( $input['tracking_meta_key'] ) : '';
		if ( isset( $input['tracking_url_template'] ) ) {
			$new['tracking_url_template'] = self::sanitize_tracking_url_template( $input['tracking_url_template'] );
		}
		$new['consent_label'] = isset( $input['consent_label'] ) ? sanitize_text_field( $input['consent_label'] ) : '';
		$new['delete_data']   = ! empty( $input['delete_data'] ) && 'no' !== $input['delete_data'] ? 'yes' : 'no';

		if ( $new['token'] !== $old['token'] || $new['sender_id'] !== $old['sender_id'] ) {
			My_SMS_WC_API_Client::flush_cache();
		}

		return $new;
	}

	/**
	 * Sanitise a tracking link template.
	 *
	 * The template must be an http(s) link containing the {tracking_number}
	 * placeholder outside the host name. sanitize_text_field() is not used
	 * because it would delete percent-encoded octets.
	 *
	 * @param mixed $value Raw template.
	 * @return string Sanitised template, empty when invalid.
	 */
	public static function sanitize_tracking_url_template( $value ) {
		$token = 'MYSMSWCTRACKINGNUMBER';
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $value || false === strpos( $value, '{tracking_number}' ) ) {
			return '';
		}

		$url = esc_url_raw( str_replace( '{tracking_number}', $token, $value ), array( 'http', 'https' ) );
		if ( '' === $url || false === strpos( $url, $token ) ) {
			return '';
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host || false !== strpos( $host, $token ) ) {
			return '';
		}

		return str_replace( $token, '{tracking_number}', $url );
	}

	/**
	 * Sanitise the per-status customer notification settings.
	 *
	 * Translations are merged over the saved ones: a posted code with an empty
	 * value is removed, codes that are not posted are kept, and a row without a
	 * translations key keeps all saved translations. This way a save while no
	 * multilingual plugin is active does not wipe them. The result is idempotent.
	 *
	 * @param mixed $input Raw posted value.
	 * @return array<string,array<string,mixed>>
	 */
	public static function sanitize_statuses( $input ) {
		$input  = is_array( $input ) ? $input : array();
		$output = array();
		$saved  = null;
		foreach ( $input as $slug => $row ) {
			$slug = My_SMS_WC_Order_Notifications::normalize_status( sanitize_key( $slug ) );
			if ( '' === $slug || ! is_array( $row ) ) {
				continue;
			}
			if ( null === $saved ) {
				$saved = get_option( self::OPTION_STATUSES, array() );
				$saved = is_array( $saved ) ? $saved : array();
			}

			$saved_row       = isset( $saved[ $slug ] ) && is_array( $saved[ $slug ] ) ? $saved[ $slug ] : array();
			$default         = My_SMS_WC_Template::default_message( $slug );
			$output[ $slug ] = array(
				'enabled'       => ! empty( $row['enabled'] ),
				'message'       => self::message_value( $row, 'message', $saved_row, $default, self::OPTION_STATUSES ),
				'viber_message' => self::message_value( $row, 'viber_message', $saved_row, $default, self::OPTION_STATUSES, true ),
			);

			$translations = self::sanitize_translations( $row, isset( $saved_row['translations'] ) ? $saved_row['translations'] : array() );
			if ( ! empty( $translations ) ) {
				$output[ $slug ]['translations'] = $translations;
			}
			$viber_translations = self::sanitize_translations( $row, isset( $saved_row['viber_translations'] ) ? $saved_row['viber_translations'] : array(), 'viber_translations', self::OPTION_STATUSES );
			if ( ! empty( $viber_translations ) ) {
				$output[ $slug ]['viber_translations'] = $viber_translations;
			}
		}
		return $output;
	}

	/**
	 * Sanitised message text of one posted field.
	 *
	 * A field that was not posted (the configured channel hides it) keeps its
	 * saved value. A Viber text over the limit is refused and the saved value
	 * is kept. A text equal to the translated default is stored as ''.
	 *
	 * @param array<string,mixed> $row     Posted row.
	 * @param string              $key     Field key.
	 * @param array<string,mixed> $saved   Saved row.
	 * @param string|null         $fallback Translated default text, null to store as posted.
	 * @param string              $option  Option name, for error messages.
	 * @param bool                $viber   Whether this is a Viber text with a length limit.
	 * @return string
	 */
	private static function message_value( array $row, $key, array $saved, $fallback, $option, $viber = false ) {
		$kept = isset( $saved[ $key ] ) && is_scalar( $saved[ $key ] ) ? (string) $saved[ $key ] : '';
		if ( ! isset( $row[ $key ] ) || ! is_scalar( $row[ $key ] ) ) {
			return $kept;
		}
		$text = sanitize_textarea_field( (string) $row[ $key ] );
		if ( $viber && self::viber_too_long( $text ) ) {
			self::viber_too_long_error( $option );
			return $kept;
		}
		return null !== $fallback && $fallback === $text ? '' : $text;
	}

	/**
	 * Report a Viber text that is over the limit.
	 *
	 * @param string $option   Option name.
	 * @param string $language Language label of a Viber translation, empty for the main text.
	 * @return void
	 */
	private static function viber_too_long_error( $option, $language = '' ) {
		if ( '' === $language ) {
			$message = sprintf(
				/* translators: %d: character limit. */
				__( 'A Viber text is longer than %d characters. It was not saved; the previous text was kept.', 'my-sms-gr' ),
				My_SMS_WC_Counter::MAX_LENGTH
			);
		} else {
			$message = sprintf(
				/* translators: 1: language name or code, 2: character limit. */
				__( 'The Viber text for %1$s is longer than %2$d characters. It was not saved; the previous text was kept.', 'my-sms-gr' ),
				$language,
				My_SMS_WC_Counter::MAX_LENGTH
			);
		}
		add_settings_error( $option, 'my_sms_wc_viber_too_long', $message );
	}

	/**
	 * Merge posted translations over the saved ones.
	 *
	 * @param array<string,mixed> $row    Posted row, may hold a translations array.
	 * @param mixed               $saved  Saved translations.
	 * @param string              $key    Row key: translations or viber_translations.
	 * @param string              $option Option name, set for Viber translations to enforce the length limit.
	 * @return array<string,string>
	 */
	private static function sanitize_translations( array $row, $saved, $key = 'translations', $option = '' ) {
		$translations = is_array( $saved ) ? $saved : array();
		if ( isset( $row[ $key ] ) && is_array( $row[ $key ] ) ) {
			$labels = '' !== $option ? My_SMS_WC_I18n::languages() : array();
			foreach ( $row[ $key ] as $code => $text ) {
				$code = My_SMS_WC_I18n::sanitize_code( $code );
				if ( '' === $code ) {
					continue;
				}
				$text = is_scalar( $text ) ? sanitize_textarea_field( (string) $text ) : '';
				if ( '' === $text ) {
					unset( $translations[ $code ] );
				} elseif ( '' !== $option && self::viber_too_long( $text ) ) {
					self::viber_too_long_error( $option, isset( $labels[ $code ] ) ? $labels[ $code ] : $code );
				} else {
					$translations[ $code ] = $text;
				}
			}
		}
		return $translations;
	}

	/**
	 * Sanitise the customer note and welcome message settings.
	 *
	 * Same merge rules for translations as sanitize_statuses().
	 *
	 * @param mixed $input Raw posted value.
	 * @return array<string,array<string,mixed>>
	 */
	public static function sanitize_customer_events( $input ) {
		$input  = is_array( $input ) ? $input : array();
		$saved  = get_option( self::OPTION_EVENTS, array() );
		$saved  = is_array( $saved ) ? $saved : array();
		$output = array();
		foreach ( My_SMS_WC_Customer_Messages::events() as $event => $meta ) {
			$row = isset( $input[ $event ] ) && is_array( $input[ $event ] ) ? $input[ $event ] : array();

			$saved_row        = isset( $saved[ $event ] ) && is_array( $saved[ $event ] ) ? $saved[ $event ] : array();
			$default          = My_SMS_WC_Template::default_customer_event_message( $event );
			$output[ $event ] = array(
				'enabled'       => ! empty( $row['enabled'] ),
				'message'       => self::message_value( $row, 'message', $saved_row, $default, self::OPTION_EVENTS ),
				'viber_message' => self::message_value( $row, 'viber_message', $saved_row, $default, self::OPTION_EVENTS, true ),
			);
			$translations     = self::sanitize_translations( $row, isset( $saved_row['translations'] ) ? $saved_row['translations'] : array() );
			if ( ! empty( $translations ) ) {
				$output[ $event ]['translations'] = $translations;
			}
			$viber_translations = self::sanitize_translations( $row, isset( $saved_row['viber_translations'] ) ? $saved_row['viber_translations'] : array(), 'viber_translations', self::OPTION_EVENTS );
			if ( ! empty( $viber_translations ) ) {
				$output[ $event ]['viber_translations'] = $viber_translations;
			}
		}
		return $output;
	}

	/**
	 * Default admin notification settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function admin_defaults() {
		$events = array();
		foreach ( My_SMS_WC_Admin_Notifications::events() as $event => $meta ) {
			$events[ $event ] = array(
				'enabled'       => false,
				'message'       => My_SMS_WC_Template::default_admin_message( $event ),
				'viber_message' => My_SMS_WC_Template::default_admin_message( $event ),
			);
		}
		return array(
			'recipients' => '',
			'events'     => $events,
		);
	}

	/**
	 * Admin notification settings merged with defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function admin_settings() {
		$defaults = self::admin_defaults();
		$saved    = get_option( self::OPTION_ADMIN, array() );
		if ( ! is_array( $saved ) ) {
			return $defaults;
		}
		$merged               = $defaults;
		$merged['recipients'] = isset( $saved['recipients'] ) ? (string) $saved['recipients'] : '';
		foreach ( $defaults['events'] as $event => $row ) {
			if ( isset( $saved['events'][ $event ] ) && is_array( $saved['events'][ $event ] ) ) {
				$merged['events'][ $event ] = array_merge( $row, $saved['events'][ $event ] );
			}
		}
		return $merged;
	}

	/**
	 * Sanitise admin notification settings.
	 *
	 * @param mixed $input Raw posted value.
	 * @return array<string,mixed>
	 */
	public static function sanitize_admin( $input ) {
		$input  = is_array( $input ) ? $input : array();
		$output = array(
			'recipients' => '',
			'events'     => array(),
		);

		$raw        = isset( $input['recipients'] ) ? sanitize_textarea_field( $input['recipients'] ) : '';
		$parsed     = My_SMS_WC_Phone::parse_list( $raw );
		$normalized = $parsed['valid'];

		$output['recipients'] = implode( "\n", $normalized );
		if ( ! empty( $parsed['invalid'] ) ) {
			add_settings_error(
				self::OPTION_ADMIN,
				'my_sms_wc_invalid_recipients',
				sprintf(
					/* translators: %s: comma separated list of rejected numbers. */
					__( 'These numbers are not valid Greek mobile numbers and were removed: %s', 'my-sms-gr' ),
					implode( ', ', array_map( 'esc_html', $parsed['invalid'] ) )
				)
			);
		}

		$current = self::admin_settings();
		foreach ( My_SMS_WC_Admin_Notifications::events() as $event => $meta ) {
			$row                        = isset( $input['events'][ $event ] ) && is_array( $input['events'][ $event ] ) ? $input['events'][ $event ] : array();
			$output['events'][ $event ] = array(
				'enabled'       => ! empty( $row['enabled'] ),
				'message'       => self::message_value( $row, 'message', $current['events'][ $event ], null, self::OPTION_ADMIN ),
				'viber_message' => self::message_value( $row, 'viber_message', $current['events'][ $event ], null, self::OPTION_ADMIN, true ),
			);
		}
		return $output;
	}

	/**
	 * Give every saved message a Viber text equal to its SMS text.
	 *
	 * Runs once on upgrade and is safe to repeat: a row that already has a
	 * viber_message is left alone. A default stays '' (the Viber default is the
	 * same text), a custom text and its translations are copied.
	 *
	 * @return bool
	 */
	public static function migrate_viber_texts() {
		$ok = true;
		foreach ( array( self::OPTION_STATUSES, self::OPTION_EVENTS ) as $option ) {
			$saved = get_option( $option, array() );
			if ( ! is_array( $saved ) ) {
				continue;
			}
			$changed = false;
			foreach ( $saved as $key => $row ) {
				if ( ! is_array( $row ) || array_key_exists( 'viber_message', $row ) ) {
					continue;
				}
				$row['viber_message'] = isset( $row['message'] ) && is_scalar( $row['message'] ) ? (string) $row['message'] : '';
				if ( ! empty( $row['translations'] ) && is_array( $row['translations'] ) ) {
					$row['viber_translations'] = $row['translations'];
				}
				$saved[ $key ] = $row;
				$changed       = true;
			}
			if ( $changed && ! update_option( $option, $saved ) ) {
				$ok = false;
			}
		}

		$admin = get_option( self::OPTION_ADMIN, array() );
		if ( is_array( $admin ) && isset( $admin['events'] ) && is_array( $admin['events'] ) ) {
			$changed = false;
			foreach ( $admin['events'] as $event => $row ) {
				if ( ! is_array( $row ) || array_key_exists( 'viber_message', $row ) || ! isset( $row['message'] ) ) {
					continue;
				}
				$admin['events'][ $event ]['viber_message'] = (string) $row['message'];
				$changed                                    = true;
			}
			if ( $changed && ! update_option( self::OPTION_ADMIN, $admin ) ) {
				$ok = false;
			}
		}
		return $ok;
	}
}
