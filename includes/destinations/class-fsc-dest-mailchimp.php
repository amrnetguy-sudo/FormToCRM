<?php
/**
 * Mailchimp: upsert a list member by subscriber hash (PUT).
 *
 * New contacts get the form's status (pending = double opt-in by default). Existing contacts
 * keep their status, because we only send status_if_new. If the contact is unsubscribed,
 * cleaned or compliance-blocked, the result is Failed and never retried, and we never
 * re-subscribe them.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Dest_Mailchimp extends FSC_Destination {

	const EMAIL_FIELD = 'email_address';

	public function is_pro() {
		return true;
	}

	public function slug() {
		return 'mailchimp';
	}

	public function label() {
		return 'Mailchimp';
	}

	public function credential_help() {
		return __( 'Mailchimp API key (Profile > Extras > API keys). It ends with your datacenter, for example -us21. Keys made since June 22, 2026 stop working after one year, so note the date and paste a new one in time.', 'form-sync-core' );
	}

	public static function datacenter( $key ) {
		if ( preg_match( '/-([a-z]+[0-9]+)$/', trim( (string) $key ), $m ) ) {
			return $m[1];
		}
		return '';
	}

	public function validate_credential( $plain ) {
		$plain = trim( (string) $plain );
		if ( '' === self::datacenter( $plain ) ) {
			return new WP_Error( 'fsc_mc_key', __( 'That Mailchimp API key has no datacenter suffix (like -us21).', 'form-sync-core' ) );
		}
		return $plain;
	}

	private function base() {
		$dc = self::datacenter( $this->credential() );
		return $dc ? 'https://' . $dc . '.api.mailchimp.com/3.0' : '';
	}

	private function auth_headers() {
		return array(
			'Authorization' => 'Basic ' . base64_encode( 'fsc:' . $this->credential() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			'Content-Type'  => 'application/json',
		);
	}

	public function form_settings_fields( $field_keys = array() ) {
		return array(
			array(
				'key'   => 'list_id',
				'label' => __( 'Audience (list) ID', 'form-sync-core' ),
				'type'  => 'text',
				'help'  => __( 'Audience > Settings > Audience name and defaults > Audience ID.', 'form-sync-core' ),
			),
			array(
				'key'     => 'status',
				'label'   => __( 'Status for new contacts', 'form-sync-core' ),
				'type'    => 'select',
				'options' => array(
					'pending'    => __( 'Pending (double opt-in, recommended)', 'form-sync-core' ),
					'subscribed' => __( 'Subscribed (only if you already have consent)', 'form-sync-core' ),
				),
				'default' => 'pending',
			),
		);
	}

	public function available_fields( $cfg ) {
		$list = isset( $cfg['list_id'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', $cfg['list_id'] ) : '';
		if ( '' === $list || '' === $this->base() ) {
			return array( self::EMAIL_FIELD );
		}
		$resp = $this->request( 'GET', $this->base() . '/lists/' . $list . '/merge-fields?count=100&fields=merge_fields.tag', array( 'headers' => $this->auth_headers() ) );
		$data = $this->json_body( $resp );
		if ( 200 !== $this->code( $resp ) ) {
			return new WP_Error( 'fsc_mc', isset( $data['detail'] ) ? $data['detail'] : 'HTTP ' . $this->code( $resp ) );
		}
		$out = array( self::EMAIL_FIELD );
		foreach ( (array) ( isset( $data['merge_fields'] ) ? $data['merge_fields'] : array() ) as $mf ) {
			if ( ! empty( $mf['tag'] ) ) {
				$out[] = $mf['tag'];
			}
		}
		return $out;
	}

	private function error_text( $data, $code ) {
		$t = isset( $data['title'] ) ? $data['title'] : 'HTTP ' . $code;
		if ( ! empty( $data['detail'] ) ) {
			$t .= ': ' . $data['detail'];
		}
		return 'Mailchimp: ' . $t;
	}

	public function send( $submission, $cfg ) {
		if ( '' === $this->base() ) {
			return FSC_Result::fail( 'Mailchimp API key is missing or invalid.', 0, false );
		}
		$list = isset( $cfg['list_id'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', $cfg['list_id'] ) : '';
		if ( '' === $list ) {
			return FSC_Result::fail( 'No Mailchimp audience ID set for this form.', 0, false );
		}
		$values = $this->mapped_values( $submission, $cfg );
		if ( ! isset( $values[ self::EMAIL_FIELD ] ) && isset( $values['EMAIL'] ) ) {
			$values[ self::EMAIL_FIELD ] = $values['EMAIL'];
			unset( $values['EMAIL'] );
		}
		$email  =isset( $values[ self::EMAIL_FIELD ] ) ? strtolower( trim( $values[ self::EMAIL_FIELD ] ) ) : '';
		unset( $values[ self::EMAIL_FIELD ] );
		if ( '' === $email || ! is_email( $email ) ) {
			return FSC_Result::fail( 'No valid email address mapped to email_address.', 0, false );
		}
		$status = ( isset( $cfg['status'] ) && 'subscribed' === $cfg['status'] ) ? 'subscribed' : 'pending';

		$body = array(
			'email_address' => $email,
			'status_if_new' => $status,
		);
		if ( $values ) {
			$merge = array();
			foreach ( $values as $tag => $v ) {
				$merge[ strtoupper( $tag ) ] = $v;
			}
			$body['merge_fields'] = $merge;
		}

		$url  = $this->base() . '/lists/' . $list . '/members/' . md5( $email ) . '?skip_merge_validation=false';
		$resp = $this->request(
			'PUT',
			$url,
			array(
				'headers' => $this->auth_headers(),
				'body'    => wp_json_encode( $body ),
			)
		);
		$code = $this->code( $resp );
		$data = $this->json_body( $resp );

		if ( 200 === $code ) {
			$member_status = isset( $data['status'] ) ? $data['status'] : '';
			if ( in_array( $member_status, array( 'unsubscribed', 'cleaned', 'archived' ), true ) ) {
				return FSC_Result::fail( 'Mailchimp: contact is ' . $member_status . ' and was not re-subscribed.', $code, false );
			}
			return FSC_Result::ok( 'Mailchimp member status: ' . $member_status, $code );
		}

		$title = isset( $data['title'] ) ? strtolower( $data['title'] ) : '';
		if ( false !== strpos( $title, 'compliance' ) || false !== strpos( $title, 'forgotten' ) ) {
			return FSC_Result::fail( $this->error_text( $data, $code ), $code, false );
		}
		return FSC_Result::from_http( $resp, $this->error_text( $data, $code ) );
	}

	public function test_connection() {
		if ( '' === $this->base() ) {
			return FSC_Result::fail( 'Mailchimp API key is missing or invalid.' );
		}
		$resp = $this->request( 'GET', $this->base() . '/ping', array( 'headers' => $this->auth_headers() ) );
		$data = $this->json_body( $resp );
		if ( 200 === $this->code( $resp ) ) {
			return FSC_Result::ok( 'Connected to Mailchimp.' );
		}
		return FSC_Result::from_http( $resp, $this->error_text( $data, $this->code( $resp ) ) );
	}
}
