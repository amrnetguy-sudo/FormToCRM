<?php
/**
 * Zapier / webhook destination (Pro). Posts each submission as JSON to an address the admin pastes per form:
 * a Zapier "Catch Hook", a Make or n8n webhook, or any https endpoint.
 *
 * Shared format with LetsBook Pro and Post to Many Pro:
 *   {"event":"form.submitted","id":"<uuid, same on retries>","created_at":"2026-12-25T18:04:05Z","test":false,
 *    "plugin":"form-sync-core","version":"x.y.z","site":"https://example.com/","data":{flat key/value, every key present}}
 * Headers: X-Webhook-Event, X-Webhook-Id, X-Webhook-Timestamp (unix seconds),
 *   X-Webhook-Signature: sha256=<hex HMAC-SHA256 of "timestamp.body"> with this site's secret.
 * https only, no redirects, no private or local addresses. 2xx = delivered; 410 = stop; anything else is retried.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Dest_Webhook extends FSC_Destination {

	const EVENT = 'form.submitted';

	public function slug() {
		return 'webhook';
	}

	public function label() {
		return __( 'Zapier / webhook', 'form-sync-core' );
	}

	public function is_pro() {
		return true;
	}

	public function has_credential_field() {
		return false;
	}

	public function credential_help() {
		return __( 'Sends each submission to Zapier, Make, n8n or any https address. Set the address for each form on the Forms screen (in Zapier: "Webhooks by Zapier" → "Catch Hook", then copy its URL). Every request is signed with the secret below, so your receiver can check it came from this site.', 'form-sync-core' );
	}

	public function form_settings_fields( $field_keys = array() ) {
		return array(
			array(
				'key'   => 'url',
				'label' => __( 'Webhook address', 'form-sync-core' ),
				'type'  => 'secret_url',
				'help'  => __( 'Kept encrypted, because anyone with this address can post to your Zap.', 'form-sync-core' ),
			),
		);
	}

	public function map_help() {
		return __( 'Every field is sent, named after its label ("Email Address" becomes email_address). Type a name here only to call a field something else in Zapier.', 'form-sync-core' );
	}

	/** This site's signing secret, created the first time it's needed. */
	public static function secret() {
		$s = FSC_Settings::credential( 'webhook' );
		if ( ! is_string( $s ) || '' === $s ) {
			$s = 'whsec_' . bin2hex( random_bytes( 24 ) );
			FSC_Settings::set_credential( 'webhook', $s );
		}
		return $s;
	}

	public static function regenerate_secret() {
		FSC_Settings::set_credential( 'webhook', '' );
		return self::secret();
	}

	/**
	 * Checks a pasted address: https, a public host name or IP. (Sending uses wp_safe_remote_post, which also checks
	 * where the name points, so a name that leads to a private address is refused then.) @return string|WP_Error
	 */
	public static function validate_url( $url ) {
		$url   = trim( (string) $url );
		$parts = wp_parse_url( $url );
		$host  = isset( $parts['host'] ) ? strtolower( trim( (string) $parts['host'], '[]' ) ) : '';
		$ok    = isset( $parts['scheme'] ) && 'https' === strtolower( $parts['scheme'] ) && '' !== $host && empty( $parts['user'] ) && empty( $parts['pass'] ) && false === strpos( $url, ' ' );
		if ( $ok && filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ok = (bool) filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		} elseif ( $ok ) {
			$ok = false !== strpos( $host, '.' ) && ! preg_match( '/(^|\.)(localhost|local|internal|test|invalid)$/', $host ) && (bool) preg_match( '/^[a-z0-9.-]+$/', $host );
		}
		if ( ! $ok ) {
			return new WP_Error( 'fsc_webhook_url', __( 'The webhook address must be a public https:// address.', 'form-sync-core' ) );
		}
		return esc_url_raw( $url, array( 'https' ) );
	}

	public static function url_from_cfg( $cfg ) {
		$u = isset( $cfg['url'] ) ? FSC_Crypto::decrypt( (string) $cfg['url'] ) : '';
		return is_string( $u ) ? $u : '';
	}

	/** Same id on every retry of one submission, different across sites, forms and entries. */
	private static function delivery_id( $submission ) {
		$h = hash( 'sha256', home_url( '/' ) . '|' . $submission['source'] . '|' . $submission['form_id'] . '|' . $submission['submission_id'] );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-' . dechex( 8 | ( hexdec( $h[16] ) & 3 ) ) . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}

	/**
	 * Flat data: every form field plus Form Sync's own fields. A field is named by what was typed in the mapping,
	 * else by its label in lower case ("Email Address" → email_address), else by its key.
	 */
	public static function data( $submission, $cfg ) {
		$map     = isset( $cfg['map'] ) ? (array) $cfg['map'] : array();
		$adapter = FSC_Plugin::instance()->adapter( $submission['source'] );
		$labels  = ( $adapter ? $adapter->field_keys( $submission['form_id'] ) : array() ) + FSC_Plugin::meta_field_keys();
		$keys    = array_values( array_unique( array_merge( array_keys( $labels ), array_keys( (array) $submission['fields'] ) ) ) );
		$meta    = FSC_Plugin::meta_field_keys();
		$out     = array();
		foreach ( $keys as $k ) {
			if ( isset( $map[ $k ] ) && '' !== trim( (string) $map[ $k ] ) ) {
				$name = trim( (string) $map[ $k ] );
			} elseif ( isset( $meta[ $k ] ) ) {
				$name = ltrim( (string) $k, '_' );
			} else {
				$name = isset( $labels[ $k ] ) ? trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( remove_accents( wp_strip_all_tags( (string) $labels[ $k ] ) ) ) ), '_' ) : '';
				if ( '' === $name || isset( $out[ $name ] ) ) {
					$name = (string) $k;
				}
			}
			$value = isset( $submission['fields'][ $k ] ) ? $submission['fields'][ $k ] : '';
			if ( is_array( $value ) ) {
				$value = implode( ', ', array_filter( array_map( 'strval', $value ), 'strlen' ) );
			}
			$out[ $name ] = (string) $value;
		}
		$out['submission_id'] = (string) $submission['submission_id'];
		$out['form_id']       = (string) $submission['form_id'];
		return $out;
	}

	/** @return FSC_Result */
	public function post( $url, $submission, $cfg, $test = false ) {
		$body = wp_json_encode(
			array(
				'event'      => self::EVENT,
				'id'         => self::delivery_id( $submission ),
				'created_at' => (string) $submission['received_at'],
				'test'       => (bool) $test,
				'plugin'     => FSC_License::SOFTWARE,
				'version'    => FSC_VERSION,
				'site'       => home_url( '/' ),
				'data'       => (object) self::data( $submission, $cfg ),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		$ts   = (string) time();
		$res  = wp_safe_remote_post(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'        => 'application/json',
					'User-Agent'          => 'FormSync/' . FSC_VERSION . '; ' . home_url( '/' ),
					'X-Webhook-Event'     => self::EVENT,
					'X-Webhook-Id'        => self::delivery_id( $submission ),
					'X-Webhook-Timestamp' => $ts,
					'X-Webhook-Signature' => 'sha256=' . hash_hmac( 'sha256', $ts . '.' . $body, self::secret() ),
				),
				'body'        => $body,
			)
		);
		if ( is_wp_error( $res ) ) {
			return FSC_Result::fail( 'Connection error: ' . $res->get_error_message(), 0, true );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 200 && $code < 300 ) {
			return FSC_Result::ok( 'Delivered (HTTP ' . $code . ').', $code );
		}
		if ( 410 === $code ) {
			return FSC_Result::fail( 'The receiver says this address is gone (HTTP 410). Check the Zap, then paste its new address for this form.', $code, false );
		}
		return FSC_Result::fail( 'The receiver answered HTTP ' . $code . '.', $code, true );
	}

	public function send( $submission, $cfg ) {
		$url = self::url_from_cfg( $cfg );
		if ( '' === $url ) {
			return FSC_Result::fail( 'No webhook address is set for this form (Form Sync → Forms).', 0, false );
		}
		return $this->post( $url, $submission, $cfg );
	}

	/** Sample submission for "Send test": the form's real field names with sample values. */
	public static function sample( $source, $form_id ) {
		$adapter = FSC_Plugin::instance()->adapter( $source );
		$fields  = array();
		foreach ( ( $adapter ? $adapter->field_keys( $form_id ) : array() ) as $k => $label ) {
			$fields[ $k ] = false !== stripos( (string) $label, 'mail' ) ? 'test@example.com' : sprintf( 'Sample %s', $label );
		}
		$sub = FSC_Plugin::instance()->add_meta_fields(
			array(
				'source'        => $source,
				'form_id'       => $form_id,
				'submission_id' => 'test-' . time(),
				'received_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'fields'        => $fields,
			)
		);
		return $sub;
	}

	public function test_connection() {
		return FSC_Result::ok( __( 'Each form has its own address: use "Send test" on the form\'s screen.', 'form-sync-core' ) );
	}
}
