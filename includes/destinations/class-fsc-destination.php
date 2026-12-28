<?php
/**
 * Base class for destinations. A destination receives a normalized submission and the
 * form's config for this destination (including the field mapping), makes the API call
 * and returns an FSC_Result. It knows nothing about form plugins.
 *
 * Mapping format: array( normalized_field_key => destination_field_name ).
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

abstract class FSC_Destination {

	const TIMEOUT = 15;

	/** Slug, e.g. "mailchimp". */
	abstract public function slug();

	/** Display name. */
	abstract public function label();

	/**
	 * Send one submission.
	 *
	 * @param array $submission Normalized submission.
	 * @param array $cfg        Per-form config for this destination: settings + 'map'.
	 * @return FSC_Result
	 */
	abstract public function send( $submission, $cfg );

	/** @return FSC_Result */
	abstract public function test_connection();

	/**
	 * Per-form settings fields (besides the mapping) for the admin screen.
	 *
	 * @param array $field_keys The form's field keys (key => label), for settings that pick a field.
	 * @return array[] Each: key, label, type (text|select), options, default, help.
	 */
	public function form_settings_fields( $field_keys = array() ) {
		return array();
	}

	/**
	 * Known destination field names for the mapping screen (suggestions). May call the API.
	 *
	 * @param array $cfg Per-form config.
	 * @return string[]|WP_Error
	 */
	public function available_fields( $cfg ) {
		return array();
	}

	/** Pro destinations need a Form Sync Pro licence. Their settings are kept either way. */
	public function is_pro() {
		return false;
	}

	/** Pro destination on a site without an active Form Sync Pro licence. */
	public function is_locked() {
		return $this->is_pro() && ! FSC_License::is_pro();
	}

	/** Whether the Settings screen asks for an API key or token. */
	public function has_credential_field() {
		return true;
	}

	/** Field names offered in the mapping before the service's own list is loaded. */
	public function suggested_fields() {
		return array();
	}

	/** What is missing in a form's settings for this destination, or ''. Shown after saving the form. */
	public function config_warning( $cfg ) {
		return '';
	}

	/** Credentials made of several parts: input name => label. Empty = one box. */
	public function credential_fields() {
		return array();
	}

	/** Turn the parts typed in Settings into the one text that is saved ('' = nothing typed). */
	public function join_credential( $parts ) {
		return '';
	}

	/** Help above the field mapping on the Forms screen. */
	public function map_help() {
		return '';
	}

	/** Help text shown under the credential box. */
	public function credential_help() {
		return '';
	}

	/** Mask a stored credential for display. */
	public function mask_credential( $plain ) {
		$plain = (string) $plain;
		return strlen( $plain ) > 8 ? str_repeat( '•', 8 ) . substr( $plain, -4 ) : str_repeat( '•', 8 );
	}

	/** Validate (and possibly normalize) a credential before it's saved. Return string or WP_Error. */
	public function validate_credential( $plain ) {
		return trim( (string) $plain );
	}

	protected function credential() {
		$c = FSC_Settings::credential( $this->slug() );
		return is_string( $c ) ? $c : '';
	}

	/**
	 * A list from the service (forms, tags, fields…), kept for 10 minutes; an error for 1 minute, so a service that is
	 * down doesn't slow every screen. Tied to the credential, so another account never shows the old one's lists.
	 *
	 * @param string   $what  Name of the list.
	 * @param bool     $fresh Ask again.
	 * @param callable $load  Returns array or WP_Error.
	 * @return array|WP_Error
	 */
	protected function remember( $what, $fresh, $load ) {
		$key    = 'fsc_' . substr( hash_hmac( 'sha256', $this->slug() . '|' . $what . '|' . $this->credential(), wp_salt() ), 0, 32 );
		$cached = $fresh ? false : get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( is_string( $cached ) && '' !== $cached ) {
			return new WP_Error( 'fsc_cached', $cached );
		}
		$value = $load();
		set_transient( $key, is_wp_error( $value ) ? $value->get_error_message() : $value, is_wp_error( $value ) ? MINUTE_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		return $value;
	}

	/** A per-form setting picked from a list in the service; a plain ID box when the list can't be loaded. */
	protected function choice_field( $key, $label, $choices, $none, $help ) {
		if ( is_wp_error( $choices ) ) {
			return array(
				'key'   => $key,
				'label' => $label . ' (ID)',
				'type'  => 'text',
				/* translators: 1: service name 2: reason */
				'help'  => sprintf( __( 'Could not load the choices from %1$s: %2$s', 'form-sync-core' ), $this->label(), FSC_Util::redact( $choices->get_error_message() ) ),
			);
		}
		return array(
			'key'     => $key,
			'label'   => $label,
			'type'    => 'select',
			'options' => array( '' => $none ) + $choices,
			'default' => '',
			'help'    => $help,
		);
	}

	/** Setting: only sign people up when a certain form field, such as a checkbox, is filled in. */
	protected function subscribe_if_field( $field_keys, $label, $help ) {
		return array(
			'key'     => 'subscribe_if',
			'label'   => $label,
			'type'    => 'select',
			'options' => array( '' => __( 'Always (newsletter signup form)', 'form-sync-core' ) ) + array_diff_key( $field_keys, FSC_Plugin::meta_field_keys() ),
			'default' => '',
			'help'    => $help,
		);
	}

	/** Did this person fill in the field picked in subscribe_if? */
	protected function wants_subscription( $submission, $cfg ) {
		if ( empty( $cfg['subscribe_if'] ) ) {
			return true;
		}
		$v = isset( $submission['fields'][ $cfg['subscribe_if'] ] ) ? $submission['fields'][ $cfg['subscribe_if'] ] : '';
		$v = strtolower( trim( is_array( $v ) ? implode( ', ', $v ) : (string) $v ) );
		return ! in_array( $v, array( '', '0', 'no', 'false' ), true );
	}

	/**
	 * Build the outgoing values from the mapping.
	 *
	 * @return array destination_field => value
	 */
	protected function mapped_values( $submission, $cfg ) {
		$out = array();
		$map = isset( $cfg['map'] ) ? (array) $cfg['map'] : array();
		foreach ( $map as $field_key => $dest_field ) {
			$dest_field = trim( (string) $dest_field );
			if ( '' === $dest_field ) {
				continue;
			}
			$value = isset( $submission['fields'][ $field_key ] ) ? $submission['fields'][ $field_key ] : '';
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_filter( array_map( 'strval', $value ), 'strlen' ) );
			}
			$out[ $dest_field ] = (string) $value;
		}
		return $out;
	}

	protected function request( $method, $url, $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'method'  => $method,
				'timeout' => self::TIMEOUT,
				'headers' => array(),
			)
		);
		$args['method']                = $method;
		$args['headers']['User-Agent'] = 'FormSyncCore/' . FSC_VERSION . '; WordPress';
		return wp_remote_request( $url, $args );
	}

	protected function json_body( $response ) {
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? $data : null;
	}

	protected function code( $response ) {
		return is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
	}
}
