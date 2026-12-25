<?php
/**
 * HubSpot: create a contact (CRM v3). On 409 (duplicate), search by email and update it.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Dest_HubSpot extends FSC_Destination {

	const API = 'https://api.hubapi.com/crm/v3/';

	/** Communication preferences (subscription types) API, date-versioned. */
	const PREFS = 'https://api.hubapi.com/communication-preferences/2026-09/';

	public function is_pro() {
		return true;
	}

	public function slug() {
		return 'hubspot';
	}

	public function label() {
		return 'HubSpot';
	}

	public function credential_help() {
		return __( 'Private App access token (Settings > Integrations > Private Apps, or Development > Legacy apps). Scopes: crm.objects.contacts.read, crm.objects.contacts.write, crm.schemas.contacts.read. For newsletters also add communication_preferences.read_write (or subscriptions-definition-read, subscriptions-status-read and subscriptions-status-write).', 'form-sync-core' );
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

	/**
	 * Active email subscription types (newsletters) in HubSpot: id => name. Cached 10 minutes.
	 *
	 * @return array|WP_Error
	 */
	public function subscription_types( $fresh = false ) {
		if ( '' === $this->credential() ) {
			return new WP_Error( 'fsc_hs', 'HubSpot access token is missing.' );
		}
		$cached = $fresh ? false : get_transient( 'fsc_hs_subs' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$resp = $this->request( 'GET', self::PREFS . 'definitions', array( 'headers' => $this->headers() ) );
		if ( 200 !== $this->code( $resp ) ) {
			return new WP_Error( 'fsc_hs', $this->error_text( $resp ) );
		}
		$data = $this->json_body( $resp );
		$out  = array();
		foreach ( (array) ( isset( $data['results'] ) ? $data['results'] : array() ) as $def ) {
			if ( isset( $def['id'], $def['name'] ) && ( ! isset( $def['isActive'] ) || $def['isActive'] ) && ( ! isset( $def['communicationMethod'] ) || 'EMAIL' === strtoupper( $def['communicationMethod'] ) ) ) {
				$out[ (string) $def['id'] ] = (string) $def['name'];
			}
		}
		set_transient( 'fsc_hs_subs', $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	public function form_settings_fields( $field_keys = array() ) {
		$subs   = $this->subscription_types();
		$fields = array();
		if ( is_wp_error( $subs ) ) {
			$fields[] = array(
				'key'   => 'subscription_id',
				'label' => __( 'Newsletter (HubSpot subscription type ID)', 'form-sync-core' ),
				'type'  => 'text',
				'help'  => __( 'Could not load newsletters from HubSpot', 'form-sync-core' ) . ' (' . FSC_Util::redact( $subs->get_error_message() ) . '). ' . __( 'Leave empty for none, or type the subscription type ID.', 'form-sync-core' ),
			);
		} else {
			$fields[] = array(
				'key'     => 'subscription_id',
				'label'   => __( 'Newsletter', 'form-sync-core' ),
				'type'    => 'select',
				'options' => array( '' => __( 'None (do not subscribe)', 'form-sync-core' ) ) + $subs,
				'default' => '',
				'help'    => __( 'People who send this form are subscribed to this HubSpot newsletter (subscription type). Make one per website in HubSpot: Settings > Marketing > Email > Subscriptions. Anyone who unsubscribed is never re-subscribed.', 'form-sync-core' ),
			);
		}
		$fields[] = array(
			'key'     => 'subscribe_if',
			'label'   => __( 'Only subscribe when this field is filled in', 'form-sync-core' ),
			'type'    => 'select',
			'options' => array( '' => __( 'Always (newsletter signup form)', 'form-sync-core' ) ) + array_diff_key( $field_keys, FSC_Plugin::meta_field_keys() ),
			'default' => '',
			'help'    => __( 'For a contact form with an "also sign me up" checkbox, pick that checkbox here.', 'form-sync-core' ),
		);
		$fields[] = array(
			'key'     => 'legal_basis',
			'label'   => __( 'Legal basis (for HubSpot GDPR settings)', 'form-sync-core' ),
			'type'    => 'select',
			'options' => array(
				'CONSENT_WITH_NOTICE'         => __( 'Consent given on the form (recommended)', 'form-sync-core' ),
				'LEGITIMATE_INTEREST_CLIENT'  => __( 'Legitimate interest: existing client', 'form-sync-core' ),
				'LEGITIMATE_INTEREST_PQL'     => __( 'Legitimate interest: prospect', 'form-sync-core' ),
				'NON_GDPR'                    => __( 'Not covered by GDPR', 'form-sync-core' ),
			),
			'default' => 'CONSENT_WITH_NOTICE',
		);
		return $fields;
	}

	/**
	 * True if HubSpot says this email is unsubscribed from all email.
	 *
	 * @return bool|FSC_Result
	 */
	private function unsubscribed_from_all( $email ) {
		$resp = $this->request( 'GET', self::PREFS . 'statuses/' . rawurlencode( $email ) . '/unsubscribe-all?channel=EMAIL', array( 'headers' => $this->headers() ) );
		$code = $this->code( $resp );
		if ( 404 === $code ) {
			return false;
		}
		if ( 200 !== $code ) {
			return FSC_Result::from_http( $resp, 'HubSpot newsletter check: ' . $this->error_text( $resp ) );
		}
		$found = false;
		$walk  = static function ( $node ) use ( &$walk, &$found ) {
			if ( ! is_array( $node ) ) {
				return;
			}
			if ( isset( $node['wideStatusType'], $node['status'] ) && 'UNSUBSCRIBED' === strtoupper( (string) $node['status'] ) ) {
				$found = true;
			}
			foreach ( $node as $child ) {
				$walk( $child );
			}
		};
		$walk( $this->json_body( $resp ) );
		return $found;
	}

	/**
	 * Subscribe the contact to the form's newsletter, unless they unsubscribed before.
	 *
	 * @return FSC_Result
	 */
	private function subscribe( $email, $submission, $cfg ) {
		$sub_id = preg_replace( '/[^0-9]/', '', (string) $cfg['subscription_id'] );

		// Never re-subscribe someone who opted out, of this newsletter or of all email.
		$resp = $this->request( 'GET', self::PREFS . 'statuses/' . rawurlencode( $email ) . '?channel=EMAIL', array( 'headers' => $this->headers() ) );
		$code = $this->code( $resp );
		if ( 200 === $code ) {
			foreach ( (array) ( $this->json_body( $resp )['results'] ?? array() ) as $st ) {
				if ( isset( $st['subscriptionId'], $st['status'] ) && (string) $st['subscriptionId'] === $sub_id ) {
					if ( 'UNSUBSCRIBED' === strtoupper( $st['status'] ) ) {
						return FSC_Result::fail( 'HubSpot: contact saved, but they unsubscribed from this newsletter before, so they were not re-subscribed.', 200, false );
					}
					if ( 'SUBSCRIBED' === strtoupper( $st['status'] ) ) {
						return FSC_Result::ok( 'Contact saved; already subscribed to the newsletter.', 200 );
					}
				}
			}
		} elseif ( 404 !== $code ) {
			return FSC_Result::from_http( $resp, 'HubSpot newsletter check: ' . $this->error_text( $resp ) );
		}
		$all = $this->unsubscribed_from_all( $email );
		if ( $all instanceof FSC_Result ) {
			return $all;
		}
		if ( $all ) {
			return FSC_Result::fail( 'HubSpot: contact saved, but they unsubscribed from all email before, so they were not subscribed.', 200, false );
		}

		$fields = isset( $submission['fields'] ) ? $submission['fields'] : array();
		$where  = trim( ( isset( $fields['_form_name'] ) ? $fields['_form_name'] : 'form' ) . ' on ' . ( isset( $fields['_site_url'] ) ? $fields['_site_url'] : home_url( '/' ) ) );
		$basis  = isset( $cfg['legal_basis'] ) && '' !== $cfg['legal_basis'] ? $cfg['legal_basis'] : 'CONSENT_WITH_NOTICE';
		$resp   = $this->request(
			'POST',
			self::PREFS . 'statuses/' . rawurlencode( $email ),
			array(
				'headers' => $this->headers(),
				'body'    => wp_json_encode(
					array(
						'channel'               => 'EMAIL',
						'statusState'           => 'SUBSCRIBED',
						'subscriptionId'        => (int) $sub_id,
						'legalBasis'            => $basis,
						'legalBasisExplanation' => 'Signed up with ' . $where . ' (Form Sync Core).',
					)
				),
			)
		);
		$code = $this->code( $resp );
		if ( $code >= 200 && $code < 300 ) {
			return FSC_Result::ok( 'Contact saved and subscribed to the newsletter.', $code );
		}
		return FSC_Result::from_http( $resp, 'HubSpot newsletter: ' . $this->error_text( $resp ) );
	}

	/** Should this submission be subscribed, given the form's newsletter settings? */
	private function wants_subscription( $submission, $cfg ) {
		if ( empty( $cfg['subscription_id'] ) || '' === preg_replace( '/[^0-9]/', '', (string) $cfg['subscription_id'] ) ) {
			return false;
		}
		if ( ! empty( $cfg['subscribe_if'] ) ) {
			$v = isset( $submission['fields'][ $cfg['subscribe_if'] ] ) ? trim( (string) $submission['fields'][ $cfg['subscribe_if'] ] ) : '';
			return '' !== $v && ! in_array( strtolower( $v ), array( '0', 'no', 'false' ), true );
		}
		return true;
	}

	/** After the contact is saved: subscribe if this form has a newsletter. */
	private function after_contact( FSC_Result $saved, $props, $submission, $cfg ) {
		if ( ! $saved->ok || ! $this->wants_subscription( $submission, $cfg ) ) {
			return $saved;
		}
		if ( empty( $props['email'] ) ) {
			return FSC_Result::fail( 'HubSpot newsletter needs a field mapped to "email".', 0, false );
		}
		return $this->subscribe( $props['email'], $submission, $cfg );
	}

	/**
	 * Contact property types from HubSpot: name => type (e.g. date, datetime, string). Cached 1 hour.
	 * Empty array if they can't be read (then values are sent as they are).
	 */
	private function property_types() {
		$cached = get_transient( 'fsc_hs_prop_types' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$resp = $this->request( 'GET', self::API . 'properties/contacts', array( 'headers' => $this->headers() ) );
		if ( 200 !== $this->code( $resp ) ) {
			return array();
		}
		$data  = $this->json_body( $resp );
		$types = array();
		foreach ( (array) ( isset( $data['results'] ) ? $data['results'] : array() ) as $p ) {
			if ( ! empty( $p['name'] ) && ! empty( $p['type'] ) ) {
				$types[ $p['name'] ] = $p['type'];
			}
		}
		set_transient( 'fsc_hs_prop_types', $types, HOUR_IN_SECONDS );
		return $types;
	}

	/**
	 * HubSpot "date" properties only take midnight UTC. Turn any date or date-time value into the
	 * site's local calendar day, sent as midnight UTC in milliseconds. "datetime" properties get
	 * the exact moment in milliseconds. Values that don't look like dates are left alone.
	 */
	public function format_dates( $props ) {
		$types = $this->property_types();
		foreach ( $props as $name => $value ) {
			$type = isset( $types[ $name ] ) ? $types[ $name ] : '';
			if ( ( 'date' !== $type && 'datetime' !== $type ) || '' === trim( (string) $value ) ) {
				continue;
			}
			$value = trim( (string) $value );
			if ( preg_match( '/^\d{12,14}$/', $value ) ) {
				$ts = (int) floor( (int) $value / 1000 ); // Already milliseconds.
			} elseif ( 'date' === $type && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value ) ) {
				$props[ $name ] = (string) ( strtotime( $value . ' 00:00:00 UTC' ) * 1000 ); // A plain date: keep that day.
				continue;
			} else {
				$dt = date_create( $value, wp_timezone() ); // Times without a zone are the site's local time.
				if ( ! $dt ) {
					continue;
				}
				$ts = $dt->getTimestamp();
			}
			if ( 'date' === $type ) {
				$day            = wp_date( 'Y-m-d', $ts ); // The site's local day.
				$props[ $name ] = (string) ( strtotime( $day . ' 00:00:00 UTC' ) * 1000 );
			} else {
				$props[ $name ] = (string) ( $ts * 1000 );
			}
		}
		return $props;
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
		$props = $this->format_dates( $props );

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
			return $this->after_contact( FSC_Result::ok( 'Contact created.', $code ), $props, $submission, $cfg );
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
			return $this->after_contact( FSC_Result::ok( 'Existing contact updated.', $ucode ), $props, $submission, $cfg );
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
