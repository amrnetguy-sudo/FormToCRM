<?php
/**
 * Google Sheets: append one row per submission, using a service account.
 * The header row (row 1) of the tab defines the columns. Unmapped columns are left blank.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Dest_Google_Sheets extends FSC_Destination {

	const SCOPE     = 'https://www.googleapis.com/auth/spreadsheets';
	const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	const API       = 'https://sheets.googleapis.com/v4/spreadsheets/';

	public function slug() {
		return 'google_sheets';
	}

	public function label() {
		return 'Google Sheets';
	}

	public function credential_help() {
		return __( 'Paste the full JSON key of a Google Cloud service account with the Google Sheets API enabled. Then share each target sheet with the service account email (Editor).', 'form-sync-core' );
	}

	public function mask_credential( $plain ) {
		$sa = json_decode( (string) $plain, true );
		return is_array( $sa ) && ! empty( $sa['client_email'] ) ? sprintf( __( 'Service account: %s (key hidden)', 'form-sync-core' ), $sa['client_email'] ) : parent::mask_credential( $plain );
	}

	public function validate_credential( $plain ) {
		$sa = json_decode( trim( (string) $plain ), true );
		if ( ! is_array( $sa ) || empty( $sa['client_email'] ) || empty( $sa['private_key'] ) ) {
			return new WP_Error( 'fsc_bad_json', __( 'That is not a valid service account JSON key (needs client_email and private_key).', 'form-sync-core' ) );
		}
		return wp_json_encode(
			array(
				'client_email' => $sa['client_email'],
				'private_key'  => $sa['private_key'],
			)
		);
	}

	public function service_account_email() {
		$sa = json_decode( $this->credential(), true );
		return is_array( $sa ) && ! empty( $sa['client_email'] ) ? $sa['client_email'] : '';
	}

	public function form_settings_fields( $field_keys = array() ) {
		return array(
			array(
				'key'   => 'spreadsheet_id',
				'label' => __( 'Spreadsheet ID', 'form-sync-core' ),
				'type'  => 'text',
				'help'  => __( 'The long ID in the sheet URL: docs.google.com/spreadsheets/d/<ID>/edit. You can paste the whole URL.', 'form-sync-core' ),
			),
			array(
				'key'     => 'tab',
				'label'   => __( 'Tab name', 'form-sync-core' ),
				'type'    => 'text',
				'default' => 'Sheet1',
				'help'    => __( 'Row 1 of this tab must hold the column headers.', 'form-sync-core' ),
			),
		);
	}

	public static function clean_spreadsheet_id( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '#/spreadsheets/d/([A-Za-z0-9_-]+)#', $value, $m ) ) {
			return $m[1];
		}
		return preg_replace( '/[^A-Za-z0-9_-]/', '', $value );
	}

	/**
	 * @return string|FSC_Result Access token or a failure result.
	 */
	private function token() {
		$cached = get_transient( 'fsc_gs_token' );
		if ( $cached ) {
			return $cached;
		}
		$sa = json_decode( $this->credential(), true );
		if ( ! is_array( $sa ) || empty( $sa['client_email'] ) || empty( $sa['private_key'] ) ) {
			return FSC_Result::fail( 'Google Sheets credentials are missing.', 0, false );
		}
		$b64 = static function ( $s ) {
			return rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		};
		$now    = time();
		$header = $b64( wp_json_encode( array( 'alg' => 'RS256', 'typ' => 'JWT' ) ) );
		$claims = $b64(
			wp_json_encode(
				array(
					'iss'   => $sa['client_email'],
					'scope' => self::SCOPE,
					'aud'   => self::TOKEN_URL,
					'iat'   => $now,
					'exp'   => $now + 3600,
				)
			)
		);
		$key = openssl_pkey_get_private( $sa['private_key'] );
		if ( ! $key || ! openssl_sign( $header . '.' . $claims, $sig, $key, OPENSSL_ALGO_SHA256 ) ) {
			return FSC_Result::fail( 'The service account private key could not be used to sign.', 0, false );
		}
		$jwt  = $header . '.' . $claims . '.' . $b64( $sig );
		$resp = $this->request(
			'POST',
			self::TOKEN_URL,
			array(
				'body' => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);
		$code = $this->code( $resp );
		$data = $this->json_body( $resp );
		if ( 200 !== $code || empty( $data['access_token'] ) ) {
			$msg = isset( $data['error_description'] ) ? $data['error_description'] : ( isset( $data['error'] ) ? $data['error'] : '' );
			return FSC_Result::from_http( $resp, 'Google auth failed: ' . ( $msg ? $msg : 'HTTP ' . $code ) );
		}
		set_transient( 'fsc_gs_token', $data['access_token'], max( 60, (int) ( isset( $data['expires_in'] ) ? $data['expires_in'] : 3600 ) - 300 ) );
		return $data['access_token'];
	}

	/**
	 * Header cache key. Includes a version number so every cached header row can be
	 * dropped at once (on Retry now and when form settings are saved).
	 */
	public static function header_cache_key( $id, $tab ) {
		return 'fsc_gs_hdr_' . md5( $id . '|' . $tab . '|' . (int) get_option( 'fsc_gs_hdr_ver', 0 ) );
	}

	public static function flush_header_cache() {
		update_option( 'fsc_gs_hdr_ver', (int) get_option( 'fsc_gs_hdr_ver', 0 ) + 1, false );
	}

	private static function range( $tab, $cells ) {
		return "'" . str_replace( "'", "''", $tab ) . "'!" . $cells;
	}

	private function error_message( $resp ) {
		$data = $this->json_body( $resp );
		return isset( $data['error']['message'] ) ? 'Google Sheets: ' . $data['error']['message'] : 'Google Sheets: HTTP ' . $this->code( $resp );
	}

	/**
	 * @return string[]|FSC_Result Header row values or a failure.
	 */
	public function headers( $cfg, $use_cache = true ) {
		$id  = self::clean_spreadsheet_id( isset( $cfg['spreadsheet_id'] ) ? $cfg['spreadsheet_id'] : '' );
		$tab = isset( $cfg['tab'] ) && '' !== $cfg['tab'] ? $cfg['tab'] : 'Sheet1';
		if ( '' === $id ) {
			return FSC_Result::fail( 'No spreadsheet ID set for this form.', 0, false );
		}
		$ck = self::header_cache_key( $id, $tab );
		if ( $use_cache ) {
			$cached = get_transient( $ck );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$token = $this->token();
		if ( $token instanceof FSC_Result ) {
			return $token;
		}
		$resp = $this->request( 'GET', self::API . rawurlencode( $id ) . '/values/' . rawurlencode( self::range( $tab, '1:1' ) ), array( 'headers' => array( 'Authorization' => 'Bearer ' . $token ) ) );
		if ( 200 !== $this->code( $resp ) ) {
			if ( 401 === $this->code( $resp ) ) {
				delete_transient( 'fsc_gs_token' );
			}
			return FSC_Result::from_http( $resp, $this->error_message( $resp ) );
		}
		$data    = $this->json_body( $resp );
		$headers = isset( $data['values'][0] ) ? array_map( 'strval', (array) $data['values'][0] ) : array();
		// Never cache an empty header row: the admin is probably about to add one.
		if ( array_filter( $headers, 'strlen' ) ) {
			set_transient( $ck, $headers, 5 * MINUTE_IN_SECONDS );
		} else {
			delete_transient( $ck );
		}
		return $headers;
	}

	public function available_fields( $cfg ) {
		$h = $this->headers( $cfg, false );
		if ( $h instanceof FSC_Result ) {
			return new WP_Error( 'fsc_gs', $h->message );
		}
		return array_values( array_filter( $h, 'strlen' ) );
	}

	public function send( $submission, $cfg ) {
		$headers = $this->headers( $cfg );
		if ( $headers instanceof FSC_Result ) {
			return $headers;
		}
		$values = $this->mapped_values( $submission, $cfg );
		if ( array_diff( array_keys( $values ), $headers ) ) {
			// A mapped column isn't in the cached header row: the sheet may have changed. Read it again.
			$headers = $this->headers( $cfg, false );
			if ( $headers instanceof FSC_Result ) {
				return $headers;
			}
		}
		if ( empty( array_filter( $headers, 'strlen' ) ) ) {
			return FSC_Result::fail( 'The sheet tab has no header row (row 1 is empty).', 0, false );
		}
		$row = array();
		foreach ( $headers as $h ) {
			$row[] = array_key_exists( $h, $values ) ? $values[ $h ] : '';
		}

		$token = $this->token();
		if ( $token instanceof FSC_Result ) {
			return $token;
		}
		$id  = self::clean_spreadsheet_id( $cfg['spreadsheet_id'] );
		$tab = isset( $cfg['tab'] ) && '' !== $cfg['tab'] ? $cfg['tab'] : 'Sheet1';
		// RAW keeps values as text, so a submitted "=FORMULA" is never executed.
		$url  = self::API . rawurlencode( $id ) . '/values/' . rawurlencode( self::range( $tab, 'A1' ) ) . ':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS';
		$resp = $this->request(
			'POST',
			$url,
			array(
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array( 'values' => array( $row ) ) ),
			)
		);
		$code = $this->code( $resp );
		if ( $code >= 200 && $code < 300 ) {
			return FSC_Result::ok( 'Row appended.', $code );
		}
		if ( 401 === $code ) {
			delete_transient( 'fsc_gs_token' );
		}
		delete_transient( self::header_cache_key( $id, $tab ) );
		return FSC_Result::from_http( $resp, $this->error_message( $resp ) );
	}

	public function test_connection() {
		delete_transient( 'fsc_gs_token' );
		$t = $this->token();
		if ( $t instanceof FSC_Result ) {
			return $t;
		}
		return FSC_Result::ok( sprintf( 'Connected as %s. Share your sheets with this email.', $this->service_account_email() ) );
	}
}
