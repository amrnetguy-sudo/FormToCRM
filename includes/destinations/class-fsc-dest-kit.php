<?php
/**
 * Kit, formerly ConvertKit (Pro). API v4 with the customer's own API key.
 *
 * New people are created as "inactive" and added to the chosen Kit form, so Kit sends that form's confirmation email
 * (double opt-in). With "Subscribed right away" they are created as "active" instead. Kit never changes the state of
 * someone it already knows, and we never add people who unsubscribed, bounced or complained to a form or tag.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Dest_Kit extends FSC_Destination {

	const API         = 'https://api.kit.com/v4/';
	const EMAIL_FIELD = 'email_address';

	public function slug() {
		return 'kit';
	}

	public function label() {
		return 'Kit (ConvertKit)';
	}

	public function is_pro() {
		return true;
	}

	public function credential_help() {
		return __( 'Kit API key, version 4 (Kit > Account settings > Developer > Add API key). It must be allowed to read forms, tags and custom fields, and to read and write subscribers. Copy it right away: Kit shows it only once.', 'form-sync-core' );
	}

	public function map_help() {
		return __( 'Map the email field to email_address (required) and the first name to first_name. Other fields go to Kit custom fields, by their key, such as last_name: create them in Kit first. Empty answers never erase what Kit already has.', 'form-sync-core' );
	}

	public function suggested_fields() {
		return array( self::EMAIL_FIELD, 'first_name' );
	}

	private function call( $method, $path, $body = null ) {
		$args = array(
			'headers' => array(
				'X-Kit-Api-Key' => $this->credential(),
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		return $this->request( $method, self::API . $path, $args );
	}

	private function error_text( $resp ) {
		$code = $this->code( $resp );
		$data = $this->json_body( $resp );
		$msg  = isset( $data['errors'] ) ? implode( ' ', array_filter( (array) $data['errors'], 'is_scalar' ) ) : '';
		if ( 403 === $code ) {
			$msg .= ' The API key is not allowed to do this. Make a new key in Kit with more access.';
		}
		return 'Kit: ' . ( '' !== trim( $msg ) ? trim( $msg ) : 'HTTP ' . $code );
	}

	/**
	 * All forms, tags or custom fields in the account: id (or key) => name.
	 *
	 * @param string $what  forms, tags or custom_fields.
	 * @param string $id    Property used as the array key.
	 * @param bool   $fresh Skip the cache.
	 * @return array|WP_Error
	 */
	private function names( $what, $id = 'id', $fresh = false ) {
		if ( '' === $this->credential() ) {
			return new WP_Error( 'fsc_kit', __( 'the API key is missing', 'form-sync-core' ) );
		}
		return $this->remember(
			$what,
			$fresh,
			function () use ( $what, $id ) {
				$resp = $this->call( 'GET', $what . '?per_page=1000' );
				$data = $this->json_body( $resp );
				if ( 200 !== $this->code( $resp ) || ! isset( $data[ $what ] ) ) {
					return new WP_Error( 'fsc_kit', is_wp_error( $resp ) ? $resp->get_error_message() : $this->error_text( $resp ) );
				}
				$out = array();
				foreach ( (array) $data[ $what ] as $row ) {
					if ( isset( $row[ $id ] ) ) {
						$name                       = isset( $row['name'] ) ? $row['name'] : ( isset( $row['label'] ) ? $row['label'] : '' );
						$out[ (string) $row[ $id ] ] = '' !== (string) $name ? (string) $name : (string) $row[ $id ];
					}
				}
				return $out;
			}
		);
	}

	public function form_settings_fields( $field_keys = array() ) {
		return array(
			$this->choice_field(
				'form_id',
				__( 'Kit form', 'form-sync-core' ),
				$this->names( 'forms' ),
				__( 'None', 'form-sync-core' ),
				__( 'People are added to this form in Kit. Its settings decide about the confirmation email.', 'form-sync-core' )
			),
			array(
				'key'     => 'status',
				'label'   => __( 'New subscribers', 'form-sync-core' ),
				'type'    => 'select',
				'options' => array(
					'inactive' => __( 'Must confirm by email first (double opt-in, recommended)', 'form-sync-core' ),
					'active'   => __( 'Subscribed right away (only if you already have consent)', 'form-sync-core' ),
				),
				'default' => 'inactive',
				'help'    => __( 'Double opt-in needs a Kit form with its confirmation (incentive) email switched on. Kit shows people as unconfirmed until they click the link in it.', 'form-sync-core' ),
			),
			$this->choice_field(
				'tag_id',
				__( 'Kit tag', 'form-sync-core' ),
				$this->names( 'tags' ),
				__( 'None', 'form-sync-core' ),
				__( 'Optional.', 'form-sync-core' )
			),
			$this->subscribe_if_field( $field_keys, __( 'Only send to Kit when this field is filled in', 'form-sync-core' ), __( 'For a contact form with an "also sign me up" checkbox, pick that checkbox here. Everyone else is not sent to Kit, so also connect another destination for the messages themselves.', 'form-sync-core' ) ),
		);
	}

	public function available_fields( $cfg ) {
		$custom = $this->names( 'custom_fields', 'key', true );
		return is_wp_error( $custom ) ? $custom : array_merge( $this->suggested_fields(), array_map( 'strval', array_keys( $custom ) ) );
	}

	public function config_warning( $cfg ) {
		$map = isset( $cfg['map'] ) ? (array) $cfg['map'] : array();
		if ( ! array_intersect( array( self::EMAIL_FIELD, 'email' ), $map ) ) {
			return __( 'Kit needs a field mapped to email_address.', 'form-sync-core' );
		}
		return $this->needs_form( $cfg ) ? __( 'Kit: pick a Kit form, because people can only confirm by email through a form.', 'form-sync-core' ) : '';
	}

	private static function id( $cfg, $key ) {
		return isset( $cfg[ $key ] ) ? preg_replace( '/[^0-9]/', '', (string) $cfg[ $key ] ) : '';
	}

	/** Double opt-in without a form would leave people unconfirmed for ever. */
	private function needs_form( $cfg ) {
		return '' === self::id( $cfg, 'form_id' ) && ( ! isset( $cfg['status'] ) || 'active' !== $cfg['status'] );
	}

	public function send( $submission, $cfg ) {
		if ( '' === $this->credential() ) {
			return FSC_Result::fail( 'Kit API key is missing.', 0, false );
		}
		if ( ! $this->wants_subscription( $submission, $cfg ) ) {
			return FSC_Result::skip( 'Not sent to Kit: the sign-up field was left empty.' );
		}
		if ( $this->needs_form( $cfg ) ) {
			return FSC_Result::fail( 'No Kit form is picked for this form, so nobody could confirm by email.', 0, false );
		}
		$values = array_filter( $this->mapped_values( $submission, $cfg ), 'strlen' );
		$email  = isset( $values[ self::EMAIL_FIELD ] ) ? $values[ self::EMAIL_FIELD ] : ( isset( $values['email'] ) ? $values['email'] : '' );
		$email  = strtolower( trim( $email ) );
		if ( ! is_email( $email ) ) {
			return FSC_Result::fail( 'No valid email address mapped to email_address.', 0, false );
		}
		$body = array( 'email_address' => $email );
		if ( isset( $values['first_name'] ) ) {
			$body['first_name'] = $values['first_name'];
		}
		unset( $values[ self::EMAIL_FIELD ], $values['email'], $values['first_name'] );
		list( $fields, $unknown ) = $this->known_fields( $values );
		if ( $fields ) {
			$body['fields'] = $fields;
		}

		$resp = $this->call( 'POST', 'subscribers', $body + array( 'state' => isset( $cfg['status'] ) && 'active' === $cfg['status'] ? 'active' : 'inactive' ) );
		$code = $this->code( $resp );
		$data = $this->json_body( $resp );
		$id   = isset( $data['subscriber']['id'] ) ? (int) $data['subscriber']['id'] : 0;
		if ( ! in_array( $code, array( 200, 201, 202 ), true ) ) {
			return FSC_Result::from_http( $resp, $this->error_text( $resp ) );
		}
		if ( ! $id ) {
			return FSC_Result::fail( 'Kit gave an answer without a subscriber.', $code, true );
		}
		if ( 200 === $code && $fields ) {
			// Someone Kit already knew: the call above only updates their first name.
			$resp = $this->call( 'PUT', 'subscribers/' . $id, $body );
			if ( ! in_array( $this->code( $resp ), array( 200, 202 ), true ) ) {
				return FSC_Result::from_http( $resp, $this->error_text( $resp ) );
			}
			$data = array_merge( (array) $data, (array) $this->json_body( $resp ) );
		}
		$state = isset( $data['subscriber']['state'] ) ? (string) $data['subscriber']['state'] : '';
		if ( in_array( $state, array( 'cancelled', 'bounced', 'complained' ), true ) ) {
			return FSC_Result::fail( 'Kit: this person is ' . ( 'cancelled' === $state ? 'unsubscribed' : $state ) . ' and was not re-subscribed.', $code, false );
		}

		$form = self::id( $cfg, 'form_id' );
		if ( '' !== $form ) {
			$resp = $this->call( 'POST', 'forms/' . $form . '/subscribers/' . $id, array( 'referrer' => home_url( '/' ) ) );
			if ( ! in_array( $this->code( $resp ), array( 200, 201 ), true ) ) {
				return FSC_Result::from_http( $resp, 'Subscriber saved, but not added to the Kit form (is it archived or deleted?). ' . $this->error_text( $resp ) );
			}
		}
		$tag = self::id( $cfg, 'tag_id' );
		if ( '' !== $tag ) {
			$resp = $this->call( 'POST', 'tags/' . $tag . '/subscribers/' . $id, new stdClass() );
			if ( ! in_array( $this->code( $resp ), array( 200, 201 ), true ) ) {
				return FSC_Result::from_http( $resp, 'Subscriber saved, but not tagged. ' . $this->error_text( $resp ) );
			}
		}
		if ( $unknown ) {
			return FSC_Result::fail( 'Subscriber saved, but Kit has no custom field with the key: ' . implode( ', ', $unknown ) . '. Create it in Kit or fix the mapping, then retry.', $code, false );
		}
		if ( ! empty( $data['warnings'] ) ) {
			return FSC_Result::fail( 'Subscriber saved, but Kit ignored some fields: ' . wp_json_encode( $data['warnings'] ), $code, false );
		}
		return FSC_Result::ok( 'Kit subscriber: ' . $state, $code );
	}

	/**
	 * Splits the mapped custom fields into the ones Kit has and the ones it doesn't.
	 * If the list can't be read, everything is sent and Kit decides.
	 *
	 * @return array array( key => value, unknown keys )
	 */
	private function known_fields( $values ) {
		if ( ! $values ) {
			return array( array(), array() );
		}
		$known = $this->names( 'custom_fields', 'key' );
		if ( ! is_wp_error( $known ) && array_diff_key( $values, $known ) ) {
			$known = $this->names( 'custom_fields', 'key', true ); // It may have been created since.
		}
		if ( is_wp_error( $known ) ) {
			return array( $values, array() );
		}
		return array( array_intersect_key( $values, $known ), array_keys( array_diff_key( $values, $known ) ) );
	}

	public function test_connection() {
		// These three need the permissions people most often forget to give the key.
		foreach ( array( 'forms', 'tags', 'custom_fields' ) as $what ) {
			$r = $this->names( $what, 'custom_fields' === $what ? 'key' : 'id', true );
			if ( is_wp_error( $r ) ) {
				return FSC_Result::fail( $r->get_error_message() );
			}
		}
		return FSC_Result::ok( __( 'Connected to Kit.', 'form-sync-core' ) );
	}
}
