<?php
/**
 * Settings, credentials and per-form configuration.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Settings {

	const OPT_SETTINGS = 'fsc_settings';
	const OPT_CREDS    = 'fsc_credentials';
	const OPT_FORMS    = 'fsc_forms';

	/** wp-config constants that override stored credentials. */
	const CONSTANTS = array(
		'google_sheets' => 'FSC_GOOGLE_SERVICE_ACCOUNT_JSON',
		'mailchimp'     => 'FSC_MAILCHIMP_API_KEY',
		'hubspot'       => 'FSC_HUBSPOT_TOKEN',
		'kit'            => 'FSC_KIT_API_KEY',
		'activecampaign' => 'FSC_ACTIVECAMPAIGN_API',
	);

	public static function defaults() {
		return array(
			'enabled'    => array(
				'google_sheets' => false,
				'mailchimp'     => false,
				'hubspot'       => false,
				'kit'            => false,
				'activecampaign' => false,
				'webhook'       => false,
			),
			'retry'      => array(
				'max_attempts' => 5,
				'delays'       => array( 1, 5, 30, 120 ), // Minutes between attempts.
			),
			'stale_days'  => 7,
			'email_check' => array(
				'enabled'          => true,
				'block_disposable' => true,
				'extra_blocked'    => '',
			),
		);
	}

	public static function get() {
		$saved = get_option( self::OPT_SETTINGS, array() );
		$s     = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		$s['enabled'] = wp_parse_args( (array) $s['enabled'], self::defaults()['enabled'] );
		$s['retry']   = wp_parse_args( (array) $s['retry'], self::defaults()['retry'] );
		$s['email_check'] = wp_parse_args( (array) $s['email_check'], self::defaults()['email_check'] );
		return $s;
	}

	public static function save( $settings ) {
		update_option( self::OPT_SETTINGS, $settings, false );
	}

	public static function is_enabled( $dest ) {
		$s = self::get();
		return ! empty( $s['enabled'][ $dest ] );
	}

	public static function max_attempts() {
		return max( 1, (int) self::get()['retry']['max_attempts'] );
	}

	/**
	 * Delay in seconds before the next attempt, after $attempts attempts have been made.
	 */
	public static function delay_after( $attempts ) {
		$delays = array_values( array_map( 'absint', (array) self::get()['retry']['delays'] ) );
		if ( empty( $delays ) ) {
			$delays = array( 5 );
		}
		$i = min( max( 0, $attempts - 1 ), count( $delays ) - 1 );
		return max( 60, $delays[ $i ] * MINUTE_IN_SECONDS );
	}

	/* ---------- Credentials ---------- */

	public static function credential_from_constant( $dest ) {
		$const = isset( self::CONSTANTS[ $dest ] ) ? self::CONSTANTS[ $dest ] : '';
		return ( $const && defined( $const ) ) ? (string) constant( $const ) : '';
	}

	public static function uses_constant( $dest ) {
		return '' !== self::credential_from_constant( $dest );
	}

	/**
	 * @return string|false Plain credential ('' if none, false if it can't be decrypted).
	 */
	public static function credential( $dest ) {
		$const = self::credential_from_constant( $dest );
		if ( '' !== $const ) {
			return $const;
		}
		$creds = get_option( self::OPT_CREDS, array() );
		return isset( $creds[ $dest ] ) ? FSC_Crypto::decrypt( $creds[ $dest ] ) : '';
	}

	public static function set_credential( $dest, $plain ) {
		$creds          = get_option( self::OPT_CREDS, array() );
		$creds          = is_array( $creds ) ? $creds : array();
		$creds[ $dest ] = FSC_Crypto::encrypt( $plain );
		update_option( self::OPT_CREDS, $creds, false );
	}

	public static function has_credential( $dest ) {
		$c = self::credential( $dest );
		return is_string( $c ) && '' !== $c;
	}

	/* ---------- Per-form config ---------- */

	public static function forms() {
		$f = get_option( self::OPT_FORMS, array() );
		return is_array( $f ) ? $f : array();
	}

	public static function form( $source, $form_id ) {
		$all = self::forms();
		$key = $source . ':' . $form_id;
		$cfg = isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : array();
		return wp_parse_args(
			$cfg,
			array(
				'chain'     => array(),
				'dest'      => array(),
				'form_type' => '',
			)
		);
	}

	public static function save_form( $source, $form_id, $cfg ) {
		$all                            = self::forms();
		$all[ $source . ':' . $form_id ] = $cfg;
		update_option( self::OPT_FORMS, $all, false );
	}

	/**
	 * Destinations that will actually run for a form, in order: chosen for the form AND enabled globally.
	 * Pro destinations without a licence are included for new submissions (they are recorded as needing Pro, so
	 * they can be retried once the licence is active), and left out when sending older entries.
	 */
	public static function active_chain( $source, $form_id, $include_locked = true ) {
		$cfg = self::form( $source, $form_id );
		$out = array();
		foreach ( (array) $cfg['chain'] as $dest ) {
			$d = FSC_Plugin::destination( $dest );
			if ( self::is_enabled( $dest ) && $d && ( $include_locked || ! $d->is_locked() ) ) {
				$out[] = $dest;
			}
		}
		return $out;
	}
}
