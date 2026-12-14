<?php
/**
 * Message length and SMS segment counter.
 *
 * @package My_SMS_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Approximates how the API bills a message.
 *
 * The API uppercases Greek SMS text and strips accents, so Greek letters stay
 * in the GSM 7-bit alphabet. Viber text is sent unchanged.
 */
class My_SMS_WC_Counter {

	const MAX_LENGTH  = 1000;
	const LINK_LENGTH = 30;

	/**
	 * Basic GSM 7-bit characters plus Greek capitals and Latin look-alikes.
	 */
	const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüàΑΒΕΖΗΙΚΜΝΟΡΤΥΧ";

	/**
	 * GSM extension table characters (count as two).
	 */
	const GSM_EXTENDED = "^{}\\[~]|€\f";

	/**
	 * Maximum characters for a channel/marketing combination.
	 *
	 * @param bool $marketing Whether the unsubscribe link is appended.
	 * @return int
	 */
	public static function max_length( $marketing = false ) {
		return $marketing ? self::MAX_LENGTH - self::LINK_LENGTH : self::MAX_LENGTH;
	}

	/**
	 * Convert Greek text to how the API sends it: uppercase without accents.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function greek_upper( $text ) {
		$upper = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $text, 'UTF-8' ) : strtoupper( $text );
		return strtr(
			$upper,
			array(
				'Ά' => 'Α',
				'Έ' => 'Ε',
				'Ή' => 'Η',
				'Ί' => 'Ι',
				'Ϊ' => 'Ι',
				'Ό' => 'Ο',
				'Ύ' => 'Υ',
				'Ϋ' => 'Υ',
				'Ώ' => 'Ω',
			)
		);
	}

	/**
	 * Analyse a message.
	 *
	 * @param string $text      Rendered text.
	 * @param string $channel   sms, viber or viber_sms.
	 * @param bool   $marketing Whether the unsubscribe link is appended.
	 * @return array{length:int,segments:int,encoding:string,max:int,over:bool,units:int}
	 */
	public static function analyze( $text, $channel = 'sms', $marketing = false ) {
		$text      = (string) $text;
		$chars     = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$chars     = is_array( $chars ) ? $chars : array();
		$display   = count( $chars );
		$extra     = $marketing ? self::LINK_LENGTH : 0;
		$max       = self::MAX_LENGTH;
		$over      = ( $display + $extra ) > $max;
		$uses_sms  = 'viber' !== $channel;
		$segments  = 0;
		$encoding  = 'none';
		$sms_chars = 0;

		if ( $uses_sms ) {
			$upper    = preg_split( '//u', self::greek_upper( $text ), -1, PREG_SPLIT_NO_EMPTY );
			$upper    = is_array( $upper ) ? $upper : array();
			$encoding = 'gsm7';
			$units    = 0;
			foreach ( $upper as $char ) {
				if ( false !== strpos( self::GSM_BASIC, $char ) ) {
					++$units;
				} elseif ( false !== strpos( self::GSM_EXTENDED, $char ) ) {
					$units += 2;
				} else {
					$encoding = 'ucs2';
					break;
				}
			}
			if ( 'ucs2' === $encoding ) {
				$units = 0;
				foreach ( $upper as $char ) {
					$units += strlen( $char ) >= 4 ? 2 : 1;
				}
				$single = 70;
				$multi  = 67;
			} else {
				$single = 160;
				$multi  = 153;
			}
			$units    += $extra;
			$sms_chars = $units;
			if ( $units > 0 ) {
				$segments = $units <= $single ? 1 : (int) ceil( $units / $multi );
			}
		}

		return array(
			'length'   => $display + $extra,
			'segments' => $segments,
			'encoding' => $encoding,
			'max'      => $max,
			'over'     => $over,
			'units'    => $sms_chars,
		);
	}
}
