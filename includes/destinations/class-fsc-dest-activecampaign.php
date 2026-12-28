<?php
/**
 * ActiveCampaign (Pro). API v3 with the account's own API address and key.
 *
 * The contact is created or updated by email, then added to the chosen list and given the chosen tag. ActiveCampaign's
 * API can't send a confirmation email (that belongs to its own forms), so the list is only for people who agreed.
 * Anyone who unsubscribed from the list, or whose address bounced, is never re-subscribed.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Dest_ActiveCampaign extends FSC_Destination {

	/** ActiveCampaign's own contact fields, in lower case => as the API names them. */
	const OWN = array(
		'email'     => 'email',
		'firstname' => 'firstName',
		'lastname'  => 'lastName',
		'phone'     => 'phone',
	);

	public function slug() {
		return 'activecampaign';
	}

	public function label() {
		return 'ActiveCampaign';
	}

	public function is_pro() {
		return true;
	}

	public function credential_help() {
		return __( 'API URL and key: in ActiveCampaign, Settings (the gear) > Developer. In wp-config.php, write them together as address|key.', 'form-sync-core' );
	}

	public function credential_fields() {
		return array(
			'url' => __( 'API URL, for example https://youraccount.api-us1.com', 'form-sync-core' ),
			'key' => __( 'API key', 'form-sync-core' ),
		);
	}

	/** Address and key are saved as one text, "address|key". A box left empty keeps its saved half. */
	public function join_credential( $parts ) {
		$new = array();
		foreach ( array( 'url', 'key' ) as $k ) {
			$new[ $k ] = isset( $parts[ $k ] ) && is_scalar( $parts[ $k ] ) ? trim( (string) $parts[ $k ] ) : '';
		}
		if ( '' === $new['url'] . $new['key'] ) {
			return '';
		}
		$old = self::split( $this->credential() );
		return ( '' !== $new['url'] ? $new['url'] : $old[0] ) . '|' . ( '' !== $new['key'] ? $new['key'] : $old[1] );
	}

	/** @return string[] array( address, key ) */
	private static function split( $credential ) {
		$p = explode( '|', (string) $credential, 2 );
		return array( trim( $p[0] ), isset( $p[1] ) ? trim( $p[1] ) : '' );
	}

	/** "https://acct.api-us1.com", whatever was pasted around it. @return string|WP_Error */
	private static function base( $url ) {
		if ( '' !== $url && false === strpos( $url, '://' ) ) {
			$url = 'https://' . $url;
		}
		$ok = FSC_Dest_Webhook::validate_url( $url );
		return is_wp_error( $ok ) ? new WP_Error( 'fsc_ac_url', __( 'The API URL must look like https://youraccount.api-us1.com. Copy it from Settings > Developer in ActiveCampaign.', 'form-sync-core' ) ) : 'https://' . strtolower( (string) wp_parse_url( $ok, PHP_URL_HOST ) );
	}

	public function validate_credential( $plain ) {
		list( $url, $key ) = self::split( $plain );
		$base              = self::base( $url );
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		if ( '' === $key || preg_match( '/[^\x21-\x7e]/', $key ) ) {
			return new WP_Error( 'fsc_ac_key', __( 'Paste the API key too, from the same screen as the API URL.', 'form-sync-core' ) );
		}
		return $base . '|' . $key;
	}

	public function mask_credential( $plain ) {
		list( $url, $key ) = self::split( $plain );
		return $url . ' ' . parent::mask_credential( $key );
	}

	private function is_set_up() {
		return ! is_wp_error( $this->validate_credential( $this->credential() ) );
	}

	private function call( $method, $path, $body = null ) {
		list( $url, $key ) = self::split( $this->credential() );
		$args              = array(
			'headers'            => array(
				'Api-Token'    => $key,
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'redirection'        => 0, // The key must not travel to another address.
			'reject_unsafe_urls' => true,
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		return $this->request( $method, self::base( $url ) . '/api/3/' . $path, $args );
	}

	private function error_text( $resp ) {
		$code = $this->code( $resp );
		$data = $this->json_body( $resp );
		$msg  = isset( $data['message'] ) && is_scalar( $data['message'] ) ? array( (string) $data['message'] ) : array();
		foreach ( (array) ( isset( $data['errors'] ) ? $data['errors'] : array() ) as $e ) {
			$msg[] = is_array( $e ) ? ( isset( $e['title'] ) && is_scalar( $e['title'] ) ? (string) $e['title'] : '' ) : (string) $e;
		}
		$msg = trim( implode( ' ', $msg ) );
		if ( 401 === $code || 403 === $code ) {
			$msg = 'the API key was refused, or its user may not do this. ' . $msg;
		} elseif ( $code >= 300 && $code < 400 || 404 === $code && '' === $msg ) {
			$msg = 'nothing found at this address. Check the API URL.';
		}
		return 'ActiveCampaign: ' . ( '' !== $msg ? trim( $msg ) : 'HTTP ' . $code );
	}

	/**
	 * Every row of a list endpoint, page by page.
	 *
	 * @return array|WP_Error
	 */
	private function rows( $what, $per, $query = '' ) {
		$out = array();
		for ( $page = 0; $page < 10; $page++ ) {
			$resp = $this->call( 'GET', $what . '?limit=' . $per . '&offset=' . $page * $per . $query );
			$data = $this->json_body( $resp );
			if ( 200 !== $this->code( $resp ) || ! isset( $data[ $what ] ) ) {
				return new WP_Error( 'fsc_ac', is_wp_error( $resp ) ? $resp->get_error_message() : ( 200 === $this->code( $resp ) ? 'this address did not answer like ActiveCampaign. Check the API URL.' : $this->error_text( $resp ) ), array( 'response' => $resp ) );
			}
			$out = array_merge( $out, array_values( (array) $data[ $what ] ) );
			if ( count( (array) $data[ $what ] ) < $per ) {
				break;
			}
		}
		return $out;
	}

	/** Lists in the account: id => name. @return array|WP_Error */
	private function lists( $fresh = false ) {
		if ( ! $this->is_set_up() ) {
			return new WP_Error( 'fsc_ac', __( 'the API URL or key is missing', 'form-sync-core' ) );
		}
		return $this->remember(
			'lists',
			$fresh,
			function () {
				$rows = $this->rows( 'lists', 100 );
				return is_wp_error( $rows ) ? $rows : array_column( $rows, 'name', 'id' );
			}
		);
	}

	/**
	 * Custom contact fields: id => array( type, tag, title, options ). "tag" is the personalization tag without % signs.
	 *
	 * @return array|WP_Error
	 */
	private function custom_fields( $fresh = false ) {
		return $this->remember(
			'fields',
			$fresh,
			function () {
				$out = array();
				for ( $page = 0; $page < 10; $page++ ) {
					$resp = $this->call( 'GET', 'fields?limit=100&offset=' . $page * 100 );
					$data = $this->json_body( $resp );
					if ( 200 !== $this->code( $resp ) || ! isset( $data['fields'] ) ) {
						return new WP_Error( 'fsc_ac', is_wp_error( $resp ) ? $resp->get_error_message() : $this->error_text( $resp ), array( 'response' => $resp ) );
					}
					foreach ( (array) $data['fields'] as $f ) {
						if ( ! empty( $f['id'] ) ) {
							$out[ (string) $f['id'] ] = array(
								'type'    => isset( $f['type'] ) ? strtolower( (string) $f['type'] ) : '',
								'tag'     => isset( $f['perstag'] ) ? trim( (string) $f['perstag'], '% ' ) : '',
								'title'   => isset( $f['title'] ) ? trim( (string) $f['title'] ) : '',
								'options' => array(),
							);
						}
					}
					foreach ( (array) ( isset( $data['fieldOptions'] ) ? $data['fieldOptions'] : array() ) as $o ) {
						if ( isset( $o['field'], $o['value'], $out[ (string) $o['field'] ] ) && '' !== (string) $o['value'] ) {
							$out[ (string) $o['field'] ]['options'][] = (string) $o['value'];
						}
					}
					if ( count( (array) $data['fields'] ) < 100 ) {
						break;
					}
				}
				return $out;
			}
		);
	}

	/** A custom field by its personalization tag, its title or its ID. @return string Field ID or ''. */
	private static function find_field( $name, $fields ) {
		$name = strtolower( trim( $name, '% ' ) );
		foreach ( array( 'tag', 'title' ) as $by ) {
			foreach ( $fields as $id => $f ) {
				if ( strtolower( $f[ $by ] ) === $name ) {
					return (string) $id;
				}
			}
		}
		return isset( $fields[ $name ] ) ? $name : '';
	}

	public function form_settings_fields( $field_keys = array() ) {
		return array(
			$this->choice_field(
				'list_id',
				__( 'List', 'form-sync-core' ),
				$this->lists(),
				__( 'None (only save the contact)', 'form-sync-core' ),
				__( 'People are subscribed to this list right away, without a confirmation email, so only use it when the form asks for consent. Anyone who unsubscribed is never re-subscribed.', 'form-sync-core' )
			),
			$this->subscribe_if_field( $field_keys, __( 'Only subscribe when this field is filled in', 'form-sync-core' ), __( 'For a contact form with an "also sign me up" checkbox, pick that checkbox here. Everyone is saved as a contact; only those who ticked it join the list.', 'form-sync-core' ) ),
			array(
				'key'   => 'tag',
				'label' => __( 'Tag', 'form-sync-core' ),
				'type'  => 'text',
				'help'  => __( 'Optional. The name of a contact tag that exists in ActiveCampaign. Everyone who sends this form gets it.', 'form-sync-core' ),
			),
		);
	}

	public function map_help() {
		return __( 'Map the email field to "email" (required). Also: firstName, lastName, phone. Other fields go to ActiveCampaign custom fields, by their name or personalization tag, such as COMPANY: create them there first. Empty answers never erase what ActiveCampaign already has.', 'form-sync-core' );
	}

	public function suggested_fields() {
		return array_values( self::OWN );
	}

	public function available_fields( $cfg ) {
		$fields = $this->custom_fields( true );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}
		$out = $this->suggested_fields();
		foreach ( $fields as $id => $f ) {
			$out[] = '' !== $f['tag'] ? $f['tag'] : ( '' !== $f['title'] ? $f['title'] : (string) $id );
		}
		return $out;
	}

	public function config_warning( $cfg ) {
		$map = array_map( 'strtolower', isset( $cfg['map'] ) ? (array) $cfg['map'] : array() );
		return in_array( 'email', $map, true ) ? '' : __( 'ActiveCampaign needs a field mapped to "email".', 'form-sync-core' );
	}

	/** A value in the format ActiveCampaign wants for this kind of field. */
	private static function format( $value, $field ) {
		if ( 'checkbox' === $field['type'] || 'listbox' === $field['type'] ) {
			// Answers arrive as "A, B". Known options are matched first, because an option can contain a comma itself.
			$rest    = ', ' . $value . ', ';
			$picked  = array();
			$options = $field['options'];
			usort( $options, static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			} );
			foreach ( $options as $o ) {
				if ( false !== strpos( $rest, ', ' . $o . ', ' ) ) {
					$picked[] = $o;
					$rest     = str_replace( ', ' . $o . ', ', ', ', $rest );
				}
			}
			$picked = array_merge( $picked, array_filter( array_map( 'trim', explode( ', ', $rest ) ), 'strlen' ) );
			return '||' . implode( '||', $picked ) . '||';
		}
		if ( 'date' === $field['type'] || 'datetime' === $field['type'] ) {
			$dt = date_create( $value, wp_timezone() );
			if ( $dt ) {
				return $dt->setTimezone( wp_timezone() )->format( 'date' === $field['type'] ? 'Y-m-d' : 'c' );
			}
		}
		return $value;
	}

	/** A failed look-up, with the same retry rules as any other request. */
	private static function lookup_failed( WP_Error $e ) {
		$data = $e->get_error_data();
		return isset( $data['response'] ) ? FSC_Result::from_http( $data['response'], $e->get_error_message() ) : FSC_Result::fail( $e->get_error_message(), 0, true );
	}

	public function send( $submission, $cfg ) {
		if ( ! $this->is_set_up() ) {
			return FSC_Result::fail( 'ActiveCampaign API URL or key is missing.', 0, false );
		}
		$contact = array();
		$custom  = array();
		foreach ( array_filter( $this->mapped_values( $submission, $cfg ), 'strlen' ) as $name => $value ) {
			$own = strtolower( (string) $name );
			if ( isset( self::OWN[ $own ] ) ) {
				$contact[ self::OWN[ $own ] ] = $value;
			} else {
				$custom[ (string) $name ] = $value;
			}
		}
		$contact['email'] = isset( $contact['email'] ) ? strtolower( trim( $contact['email'] ) ) : '';
		if ( ! is_email( $contact['email'] ) ) {
			return FSC_Result::fail( 'No valid email address mapped to email.', 0, false );
		}

		$unknown = array();
		if ( $custom ) {
			$fields = $this->custom_fields();
			foreach ( array( false, true ) as $again ) {
				if ( $again ) {
					$fields = $this->custom_fields( true ); // It may have been created since.
				}
				if ( is_wp_error( $fields ) ) {
					return self::lookup_failed( $fields );
				}
				$unknown = array();
				foreach ( array_keys( $custom ) as $name ) {
					if ( '' === self::find_field( (string) $name, $fields ) ) {
						$unknown[] = $name;
					}
				}
				if ( ! $unknown ) {
					break;
				}
			}
			foreach ( $custom as $name => $value ) {
				$id = self::find_field( (string) $name, $fields );
				if ( '' !== $id ) {
					$contact['fieldValues'][] = array(
						'field' => $id,
						'value' => self::format( $value, $fields[ $id ] ),
					);
				}
			}
		}

		$resp = $this->call( 'POST', 'contact/sync', array( 'contact' => $contact ) );
		$code = $this->code( $resp );
		$data = $this->json_body( $resp );
		if ( 200 !== $code && 201 !== $code ) {
			return FSC_Result::from_http( $resp, $this->error_text( $resp ) );
		}
		$id = isset( $data['contact']['id'] ) ? (int) $data['contact']['id'] : 0;
		if ( ! $id ) {
			return FSC_Result::fail( 'ActiveCampaign gave an answer without a contact.', $code, true );
		}

		$tag = isset( $cfg['tag'] ) ? trim( (string) $cfg['tag'] ) : '';
		if ( '' !== $tag ) {
			$r = $this->add_tag( $id, $tag );
			if ( ! $r->ok ) {
				return $r;
			}
		}
		$list = isset( $cfg['list_id'] ) ? preg_replace( '/[^0-9]/', '', (string) $cfg['list_id'] ) : '';
		$done = FSC_Result::ok( 201 === $code ? 'Contact created.' : 'Existing contact updated.', $code );
		if ( '' !== $list && $this->wants_subscription( $submission, $cfg ) ) {
			$done = $this->subscribe( $id, (int) $list );
			if ( ! $done->ok ) {
				return $done;
			}
		}
		if ( $unknown ) {
			return FSC_Result::fail( 'Contact saved, but ActiveCampaign has no custom field called: ' . implode( ', ', $unknown ) . '. Create it there or fix the mapping, then retry.', $code, false );
		}
		return $done;
	}

	/** @return FSC_Result */
	private function add_tag( $contact, $name ) {
		$tags = $this->rows( 'tags', 100, '&search=' . rawurlencode( $name ) );
		if ( is_wp_error( $tags ) ) {
			return self::lookup_failed( $tags );
		}
		$id = 0;
		foreach ( $tags as $t ) {
			if ( isset( $t['id'], $t['tag'] ) && 0 === strcasecmp( trim( (string) $t['tag'] ), $name ) && ( ! isset( $t['tagType'] ) || 'contact' === $t['tagType'] ) ) {
				$id = (int) $t['id'];
				break;
			}
		}
		if ( ! $id ) {
			return FSC_Result::fail( 'Contact saved, but ActiveCampaign has no contact tag called "' . $name . '". Create it there or change it on the Forms screen, then retry.', 200, false );
		}
		$resp = $this->call( 'POST', 'contactTags', array( 'contactTag' => array( 'contact' => $contact, 'tag' => $id ) ) );
		return in_array( $this->code( $resp ), array( 200, 201 ), true ) ? FSC_Result::ok() : FSC_Result::from_http( $resp, 'Contact saved, but not tagged. ' . $this->error_text( $resp ) );
	}

	/** Add the contact to the list, unless they left it before. @return FSC_Result */
	private function subscribe( $contact, $list ) {
		$resp = $this->call( 'GET', 'contacts/' . $contact . '/contactLists' );
		$data = $this->json_body( $resp );
		if ( 200 !== $this->code( $resp ) || ! isset( $data['contactLists'] ) ) {
			// Without this answer we can't know whether they unsubscribed, so don't add them.
			return FSC_Result::from_http( $resp, 'Contact saved, but not added to the list. ' . $this->error_text( $resp ) );
		}
		foreach ( (array) $data['contactLists'] as $m ) {
			if ( ! isset( $m['list'], $m['status'] ) || (int) $m['list'] !== $list ) {
				continue;
			}
			if ( 1 === (int) $m['status'] ) {
				return FSC_Result::ok( 'Contact saved; already on the list.' );
			}
			if ( 0 === (int) $m['status'] ) {
				return FSC_Result::ok( 'Contact saved; still has to confirm this list by email.' );
			}
			return FSC_Result::fail( 'ActiveCampaign: contact saved, but they ' . ( 2 === (int) $m['status'] ? 'unsubscribed from this list before' : 'bounced on this list before' ) . ', so they were not re-subscribed.', 200, false );
		}
		$resp = $this->call( 'POST', 'contactLists', array( 'contactList' => array( 'list' => $list, 'contact' => $contact, 'status' => 1 ) ) );
		return in_array( $this->code( $resp ), array( 200, 201 ), true ) ? FSC_Result::ok( 'Contact saved and added to the list.' ) : FSC_Result::from_http( $resp, 'Contact saved, but not added to the list. ' . $this->error_text( $resp ) );
	}

	public function test_connection() {
		$r = $this->lists( true );
		return is_wp_error( $r ) ? FSC_Result::fail( $r->get_error_message() ) : FSC_Result::ok( __( 'Connected to ActiveCampaign.', 'form-sync-core' ) );
	}
}
