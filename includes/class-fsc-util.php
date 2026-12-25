<?php
/**
 * Small helpers.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Util {

	/**
	 * Current UTC time as MySQL datetime.
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Remove personal data from an error message and truncate it.
	 * Emails are always masked; any submitted field value longer than 3 characters is masked too.
	 *
	 * @param string $message Raw message.
	 * @param array  $fields  Normalized field values of the submission (optional).
	 */
	public static function redact( $message, $fields = array() ) {
		$message = wp_strip_all_tags( (string) $message );
		$message = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $message );
		foreach ( (array) $fields as $value ) {
			$value = trim( is_scalar( $value ) ? (string) $value : '' );
			if ( strlen( $value ) > 3 ) {
				$message = str_ireplace( $value, '[value]', $message );
			}
		}
		$message = preg_replace( '/\s+/', ' ', $message );
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( trim( $message ), 0, 250 );
		}
		return substr( trim( $message ), 0, 250 );
	}

	/**
	 * Human readable age from a UTC datetime.
	 */
	public static function age( $datetime ) {
		$ts = strtotime( $datetime . ' UTC' );
		return $ts ? human_time_diff( $ts, time() ) : '';
	}

	/**
	 * Seconds since a UTC datetime.
	 */
	public static function age_seconds( $datetime ) {
		$ts = strtotime( $datetime . ' UTC' );
		return $ts ? time() - $ts : 0;
	}

	/**
	 * Convert a UTC datetime to site-local display.
	 */
	public static function local( $datetime ) {
		if ( ! $datetime ) {
			return '';
		}
		return get_date_from_gmt( $datetime, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}
}
