<?php
/**
 * Free, built-in check that a submitted email address could be real, before anything is sent:
 * 1. valid format;
 * 2. not a known throwaway (disposable) domain;
 * 3. the domain can receive mail (MX record, or an A/AAAA record as fallback; a "null MX" means no mail).
 *
 * It cannot prove a mailbox exists on a real domain such as gmail.com.
 * A DNS outage is never treated as a fake address: the check is retried later.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Email_Check {

	const PASS = 'pass';
	const FAIL = 'fail';
	const TEMP = 'temp';

	private static $disposable;

	/** Find the submitted email: the field mapped to an email destination field, else any email-looking field. */
	public static function find_email( $normalized ) {
		$cfg    = FSC_Settings::form( $normalized['source'], $normalized['form_id'] );
		$fields = $normalized['fields'];
		$want   = array( 'email', 'email_address', 'EMAIL' );
		foreach ( (array) $cfg['dest'] as $dcfg ) {
			foreach ( (array) ( isset( $dcfg['map'] ) ? $dcfg['map'] : array() ) as $key => $to ) {
				if ( in_array( $to, $want, true ) && ! empty( $fields[ $key ] ) ) {
					return trim( (string) $fields[ $key ] );
				}
			}
		}
		foreach ( $fields as $key => $value ) {
			if ( 0 !== strpos( (string) $key, '_' ) && is_string( $value ) && false !== stripos( $key, 'mail' ) && false !== strpos( $value, '@' ) ) {
				return trim( $value );
			}
		}
		return '';
	}

	private static function disposable_domains() {
		if ( null === self::$disposable ) {
			self::$disposable = array();
			$file             = FSC_DIR . 'data/disposable-domains.txt';
			$lines            = is_readable( $file ) ? file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();
			$extra            = preg_split( '/[\s,]+/', strtolower( (string) FSC_Settings::get()['email_check']['extra_blocked'] ) );
			foreach ( array_merge( (array) $lines, (array) $extra ) as $d ) {
				$d = trim( strtolower( $d ) );
				if ( '' !== $d && '#' !== $d[0] ) {
					self::$disposable[ $d ] = true;
				}
			}
		}
		return self::$disposable;
	}

	public static function is_disposable( $domain ) {
		$list  = self::disposable_domains();
		$parts = explode( '.', strtolower( $domain ) );
		// Match the domain and its parent domains (sub.mailinator.com -> mailinator.com).
		while ( count( $parts ) >= 2 ) {
			if ( isset( $list[ implode( '.', $parts ) ] ) ) {
				return true;
			}
			array_shift( $parts );
		}
		return false;
	}

	/**
	 * @return string PASS, FAIL or TEMP (DNS not answering).
	 */
	private static function domain_receives_mail( $domain ) {
		$cached = get_transient( 'fsc_mx_' . md5( $domain ) );
		if ( false !== $cached ) {
			return $cached;
		}
		$lookup = apply_filters( 'fsc_dns_lookup', null, $domain ); // Tests can answer here.
		if ( null === $lookup ) {
			$lookup = self::dns( $domain );
		}
		if ( self::TEMP !== $lookup ) {
			set_transient( 'fsc_mx_' . md5( $domain ), $lookup, self::PASS === $lookup ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
		}
		return $lookup;
	}

	private static function dns( $domain ) {
		$ascii = function_exists( 'idn_to_ascii' ) ? idn_to_ascii( $domain, 0, INTL_IDNA_VARIANT_UTS46 ) : $domain;
		$ascii = $ascii ? rtrim( $ascii, '.' ) . '.' : $domain . '.';
		$mx    = @dns_get_record( $ascii, DNS_MX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( is_array( $mx ) && $mx ) {
			foreach ( $mx as $r ) {
				if ( ! empty( $r['target'] ) && '.' !== $r['target'] ) {
					return self::PASS;
				}
			}
			return self::FAIL; // Null MX: the domain says it accepts no mail.
		}
		if ( @checkdnsrr( $ascii, 'A' ) || @checkdnsrr( $ascii, 'AAAA' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return self::PASS;
		}
		// Nothing found. Make sure DNS itself works before calling the address fake.
		if ( @checkdnsrr( 'gmail.com.', 'MX' ) || @checkdnsrr( 'outlook.com.', 'MX' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return self::FAIL;
		}
		return self::TEMP;
	}

	/**
	 * @return array( result, reason )
	 */
	public static function check( $email ) {
		$email = trim( (string) $email );
		if ( '' === $email ) {
			return array( self::PASS, '' ); // No email on this form: nothing to check.
		}
		if ( ! is_email( $email ) || ! preg_match( '/^[^@\s]+@([^@\s]+\.[a-z0-9-]{2,})$/i', $email, $m ) ) {
			return array( self::FAIL, __( 'Email address is not valid.', 'form-sync-core' ) );
		}
		$domain = strtolower( $m[1] );
		$s      = FSC_Settings::get()['email_check'];
		if ( ! empty( $s['block_disposable'] ) && self::is_disposable( $domain ) ) {
			return array( self::FAIL, sprintf( /* translators: %s domain */ __( 'Throwaway email domain (%s).', 'form-sync-core' ), $domain ) );
		}
		$dns = self::domain_receives_mail( $domain );
		if ( self::FAIL === $dns ) {
			return array( self::FAIL, sprintf( /* translators: %s domain */ __( 'The domain %s cannot receive email.', 'form-sync-core' ), $domain ) );
		}
		if ( self::TEMP === $dns ) {
			return array( self::TEMP, __( 'Could not check the email domain (DNS not answering). Will try again.', 'form-sync-core' ) );
		}
		return array( self::PASS, '' );
	}
}
