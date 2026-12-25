<?php
/**
 * HubSpot: create a contact (CRM v3). On 409 (duplicate), search by email and update it.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Dest_HubSpot extends FSC_Destination {

	const API = 'https://api.hubapi.com/crm/v3/';

	public function slug() {
		return 'hubspot';
	}

	public function label() {
		return 'HubSpot';
	}

	public function credential_help() {
		return __( 'Private App access token (Settings > Integrations > Private Apps, or Development > Legacy apps). Scopes: crm.objects.contacts.read, crm.objects.contacts.write, crm.schemas.contacts.read.', 'form-sync-core' );
	}

	private function headers() {
		return array(
			'Authorization' => 'Bearer ' . $this->credential(),
			'Content-Type'  => 'application/json',
		);
	}

	private function error_text( $resp ) {
		$data = $this->json_body( $resp );
		$msg  = isset( $data['message'] ) ? $data['message'] : 'HTTP ' . $this->code( $resp );
		return 'HubSpot: ' . $msg;
	}

	public function available_fields( $cfg ) {
		if ( '' === $this->credential() ) {
			return array( 'email', 'firstname', 'lastname', 'phone' );
		}
		$resp = $this->request( 'GET', self::API . 'properties/contacts', array( 'headers' => $this->headers() ) );
		if ( 200 !== $this->code( $resp ) ) {
			return new WP_Error( 'fsc_hs', $this->error_text( $resp ) );
		}
		$data = $this->json_body( $resp );
		$out  = array();
		foreach ( (array) ( isset( $data['results'] ) ? $data['results'] : array() ) as $p ) {
			if ( ! empty( $p['name'] ) && empty( $p['modificationMetadata']['readOnlyValue'] ) && empty( $p['calculated'] ) ) {
				$out[] = $p['name'];
			}
		}
		sort( $out );
		return $out;
	}

	public function send( $submission, $cfg ) {
		if ( '' === $this->credential() ) {
			return FSC_Result::fail( 'HubSpot access token is missing.', 0, false );
		}
		$props = $this->mapped_values( $submission, $cfg );
		if ( empty( $props ) ) {
			return FSC_Result::fail( 'No fields are mapped for HubSpot.', 0, false );
		}
		if ( isset( $props['email'] ) ) {
			$props['email'] = strtolower( trim( $props['email'] ) );
		}

		$resp = $this->request(
			'POST',
			self::API . 'objects/contacts',
			array(
				'headers' => $this->headers(),
				'body'    => wp_json_encode( array( 'properties' => $props ) ),
			)
		);
		$code = $this->code( $resp );
		if ( 201 === $code || 200 === $code ) {
			return FSC_Result::ok( 'Contact created.', $code );
		}
		if ( 409 !== $code ) {
			return FSC_Result::from_http( $resp, $this->error_text( $resp ) );
		}

		// Duplicate: find by email, then update.
		if ( empty( $props['email'] ) ) {
			return FSC_Result::fail( 'HubSpot reported a duplicate but no email is mapped to look it up.', $code, false );
		}
		$search = $this->request(
			'POST',
			self::API . 'objects/contacts/search',
			array(
				'headers' => $this->headers(),
				'body'    => wp_json_encode(
					array(
						'filterGroups' => array(
							array(
								'filters' => array(
									array(
										'propertyName' => 'email',
										'operator'     => 'EQ',
										'value'        => $props['email'],
									),
								),
							),
						),
						'properties'   => array( 'email' ),
						'limit'        => 1,
					)
				),
			)
		);
		$scode = $this->code( $search );
		$sdata = $this->json_body( $search );
		if ( 200 !== $scode ) {
			return FSC_Result::from_http( $search, $this->error_text( $search ) );
		}
		$contact_id = isset( $sdata['results'][0]['id'] ) ? preg_replace( '/[^0-9]/', '', $sdata['results'][0]['id'] ) : '';
		if ( '' === $contact_id ) {
			// Search index can lag a few seconds behind; retrying is worthwhile.
			return FSC_Result::fail( 'HubSpot reported a duplicate but the contact was not found by email yet.', 409, true );
		}
		$upd   = $this->request(
			'PATCH',
			self::API . 'objects/contacts/' . $contact_id,
			array(
				'headers' => $this->headers(),
				'body'    => wp_json_encode( array( 'properties' => $props ) ),
			)
		);
		$ucode = $this->code( $upd );
		if ( 200 === $ucode ) {
			return FSC_Result::ok( 'Existing contact updated.', $ucode );
		}
		return FSC_Result::from_http( $upd, $this->error_text( $upd ) );
	}

	public function test_connection() {
		if ( '' === $this->credential() ) {
			return FSC_Result::fail( 'HubSpot access token is missing.' );
		}
		$resp = $this->request( 'GET', self::API . 'objects/contacts?limit=1', array( 'headers' => $this->headers() ) );
		if ( 200 === $this->code( $resp ) ) {
			return FSC_Result::ok( 'Connected to HubSpot.' );
		}
		return FSC_Result::from_http( $resp, $this->error_text( $resp ) );
	}
}
