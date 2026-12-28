<?php
/** Kit and ActiveCampaign against pretend APIs. Run by tests/run.sh with wp eval-file. */
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once FSC_DIR . 'includes/admin/class-fsc-admin.php';
$fail = 0;
$ok   = static function ( $cond, $what ) use ( &$fail ) {
	echo ( $cond ? 'ok   ' : 'FAIL ' ) . $what . "\n";
	$fail += $cond ? 0 : 1;
};
wp_set_current_user( 1 );
global $wpdb;

// What the pretend services know, every call they got, and answers forced for one path.
$kit    = array(); // email => subscriber
$ac     = array(); // email => array( id, contact, lists, tags )
$fields = array( 'last_name' );
$calls  = array();
$force  = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$kit, &$ac, &$fields, &$calls, &$force ) {
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		$path   = wp_parse_url( $url, PHP_URL_PATH );
		$body   = isset( $args['body'] ) && is_string( $args['body'] ) ? json_decode( $args['body'], true ) : null;
		$answer = static function ( $code, $data ) {
			return array( 'headers' => array(), 'body' => is_string( $data ) ? $data : wp_json_encode( $data ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
		};
		if ( ! in_array( $host, array( 'api.kit.com', 'acct.api-us1.com' ), true ) ) {
			return $pre;
		}
		$calls[] = $args['method'] . ' ' . $path;
		foreach ( $force as $part => $r ) {
			if ( false !== strpos( $path, $part ) ) {
				return $answer( $r[0], $r[1] );
			}
		}
		if ( 'api.kit.com' === $host ) {
			if ( 'kit_good' !== $args['headers']['X-Kit-Api-Key'] ) {
				return $answer( 401, array( 'errors' => array( 'The access token is invalid' ) ) );
			}
			switch ( true ) {
				case '/v4/forms' === $path:
					return $answer( 200, array( 'forms' => array( array( 'id' => 11, 'name' => 'Newsletter' ) ) ) );
				case '/v4/tags' === $path:
					return $answer( 200, array( 'tags' => array( array( 'id' => 22, 'name' => 'Website' ) ) ) );
				case '/v4/custom_fields' === $path:
					return $answer( 200, array( 'custom_fields' => array_map( static function ( $k ) {
						return array( 'id' => 1, 'key' => $k, 'label' => $k );
					}, $fields ) ) );
				case '/v4/subscribers' === $path && 'POST' === $args['method']:
					$e   = $body['email_address'];
					$new = ! isset( $kit[ $e ] );
					if ( $new ) {
						$kit[ $e ] = array( 'id' => 100 + count( $kit ), 'state' => $body['state'], 'fields' => isset( $body['fields'] ) ? $body['fields'] : array(), 'on' => array() );
					}
					$kit[ $e ]['first_name'] = isset( $body['first_name'] ) ? $body['first_name'] : null;
					return $answer( $new ? 201 : 200, array( 'subscriber' => $kit[ $e ] ) );
				case (bool) preg_match( '#^/v4/subscribers/(\d+)$#', $path ) && 'PUT' === $args['method']:
					$e                   = $body['email_address'];
					$kit[ $e ]['fields'] = array_merge( $kit[ $e ]['fields'], $body['fields'] );
					return $answer( 200, array( 'subscriber' => $kit[ $e ] ) );
				case (bool) preg_match( '#^/v4/(forms/11|tags/22)/subscribers/(\d+)$#', $path, $m ):
					foreach ( $kit as $e => $s ) {
						if ( (int) $m[2] === $s['id'] ) {
							$kit[ $e ]['on'][] = $m[1];
						}
					}
					return $answer( 201, array( 'subscriber' => array( 'id' => (int) $m[2] ) ) );
			}
			return $answer( 404, array( 'errors' => array( 'Not Found' ) ) );
		}
		if ( 'ac_good' !== $args['headers']['Api-Token'] || 0 !== $args['redirection'] ) {
			return $answer( 403, array( 'message' => 'You do not have permission' ) );
		}
		switch ( true ) {
			case '/api/3/lists' === $path:
				return $answer( 200, array( 'lists' => array( array( 'id' => '3', 'name' => 'Master list' ) ) ) );
			case '/api/3/fields' === $path:
				return $answer( 200, array(
					'fields'       => array(
						array( 'id' => '6', 'title' => 'Birthday', 'type' => 'date', 'perstag' => 'BDAY' ),
						array( 'id' => '7', 'title' => 'Interests', 'type' => 'checkbox', 'perstag' => '%INTERESTS%' ),
					),
					'fieldOptions' => array( array( 'field' => '7', 'value' => 'Web' ), array( 'field' => '7', 'value' => 'Web, print' ), array( 'field' => '7', 'value' => 'SEO' ) ),
				) );
			case '/api/3/tags' === $path:
				return $answer( 200, array( 'tags' => array( array( 'id' => '8', 'tag' => 'Website lead', 'tagType' => 'contact' ), array( 'id' => '9', 'tag' => 'Website', 'tagType' => 'contact' ) ) ) );
			case '/api/3/contact/sync' === $path:
				$e   = $body['contact']['email'];
				$new = ! isset( $ac[ $e ] );
				if ( $new ) {
					$ac[ $e ] = array( 'id' => 500 + count( $ac ), 'lists' => array(), 'tags' => array() );
				}
				$ac[ $e ]['contact'] = $body['contact'];
				return $answer( $new ? 201 : 200, array( 'contact' => array( 'id' => (string) $ac[ $e ]['id'] ) ) );
			case (bool) preg_match( '#^/api/3/contacts/(\d+)/contactLists$#', $path, $m ):
				$rows = array();
				foreach ( $ac as $c ) {
					if ( (int) $m[1] === $c['id'] ) {
						foreach ( $c['lists'] as $l => $st ) {
							$rows[] = array( 'list' => (string) $l, 'status' => (string) $st );
						}
					}
				}
				return $answer( 200, array( 'contactLists' => $rows ) );
			case '/api/3/contactLists' === $path || '/api/3/contactTags' === $path:
				foreach ( $ac as $e => $c ) {
					if ( isset( $body['contactList'] ) && $body['contactList']['contact'] === $c['id'] ) {
						$ac[ $e ]['lists'][ $body['contactList']['list'] ] = $body['contactList']['status'];
					} elseif ( isset( $body['contactTag'] ) && $body['contactTag']['contact'] === $c['id'] ) {
						$ac[ $e ]['tags'][] = $body['contactTag']['tag'];
					}
				}
				return $answer( 201, array() );
		}
		return $answer( 404, array( 'message' => 'No Result found' ) );
	},
	20,
	3
);

$sub  = static function ( $email, $more = array() ) {
	return array( 'source' => 'divi', 'form_id' => 'nl-1', 'submission_id' => 'x' . wp_rand(), 'received_at' => gmdate( 'c' ), 'fields' => $more + array( 'email' => $email, 'name' => 'Amy', 'last' => 'Lee', 'box' => 'Yes' ) );
};
$k    = FSC_Plugin::destination( 'kit' );
$a    = FSC_Plugin::destination( 'activecampaign' );
$kcfg = array( 'form_id' => '11', 'status' => 'inactive', 'tag_id' => '22', 'subscribe_if' => 'box', 'map' => array( 'email' => 'email_address', 'name' => 'first_name', 'last' => 'last_name' ) );
$acfg = array( 'list_id' => '3', 'subscribe_if' => 'box', 'tag' => 'website', 'map' => array( 'email' => 'email', 'name' => 'FIRSTNAME', 'born' => 'bday', 'likes' => 'Interests' ) );

$ok( $k && $a && $k->is_locked() && $a->is_locked(), 'Kit and ActiveCampaign need Pro' );

// Kit.
$ok( ! $k->test_connection()->ok && ! $calls, 'Kit: no key, no request' );
FSC_Settings::set_credential( 'kit', 'kit_bad' );
$r = $k->test_connection();
$ok( ! $r->ok && false !== strpos( $r->message, 'access token is invalid' ), 'Kit: a wrong key is reported' );
FSC_Settings::set_credential( 'kit', 'kit_good' );
$ok( $k->test_connection()->ok, 'Kit: a good key connects (the old key\'s error is not remembered)' );
$f = array_column( $k->form_settings_fields( array( 'box' => 'Sign me up' ) ), null, 'key' );
$ok( 'Newsletter' === $f['form_id']['options'][11] && 'Website' === $f['tag_id']['options'][22] && 'Sign me up' === $f['subscribe_if']['options']['box'], 'Kit: forms and tags to pick from' );
$r = $k->send( $sub( 'New@Example.com' ), $kcfg );
$s = isset( $kit['new@example.com'] ) ? $kit['new@example.com'] : array();
$ok( $r->ok && 'inactive' === $s['state'] && 'Amy' === $s['first_name'] && array( 'last_name' => 'Lee' ) === $s['fields'] && array( 'forms/11', 'tags/22' ) === $s['on'], 'Kit: a new person waits for confirmation, on the form and with the tag' );
$r = $k->send( $sub( 'now@example.com' ), array( 'status' => 'active', 'form_id' => '' ) + $kcfg );
$ok( $r->ok && 'active' === $kit['now@example.com']['state'] && array( 'tags/22' ) === $kit['now@example.com']['on'], 'Kit: subscribed right away, without a form' );
$r = $k->send( $sub( 'new@example.com', array( 'last' => 'Changed' ) ), $kcfg );
$ok( $r->ok && 'Changed' === $kit['new@example.com']['fields']['last_name'], 'Kit: custom fields of a known person are updated' );
$k->send( $sub( 'new@example.com', array( 'last' => '' ) ), $kcfg );
$ok( 'Changed' === $kit['new@example.com']['fields']['last_name'], 'Kit: an empty answer erases nothing' );
$kit['gone@example.com'] = array( 'id' => 900, 'state' => 'cancelled', 'fields' => array(), 'on' => array() );
$r = $k->send( $sub( 'gone@example.com' ), $kcfg );
$ok( ! $r->ok && ! $r->retryable && array() === $kit['gone@example.com']['on'] && 'cancelled' === $kit['gone@example.com']['state'], 'Kit: someone who unsubscribed is not added again' );
$calls = array();
$r     = $k->send( $sub( 'noform@example.com' ), array( 'form_id' => '' ) + $kcfg );
$ok( ! $r->ok && ! $r->retryable && ! $calls && '' !== $k->config_warning( array( 'form_id' => '' ) + $kcfg ) && '' === $k->config_warning( $kcfg ), 'Kit: double opt-in without a form is refused, with a warning' );
$r = $k->send( $sub( 'nobox@example.com', array( 'box' => '' ) ), $kcfg );
$ok( $r->skipped && ! $calls, 'Kit: nothing is sent when the box is not ticked' );
$bad = $kcfg;
$bad['map']['last'] = 'surname';
$r   = $k->send( $sub( 'typo@example.com' ), $bad );
$ok( ! $r->ok && ! $r->retryable && isset( $kit['typo@example.com'] ) && false !== strpos( $r->message, 'surname' ), 'Kit: an unknown custom field is named, the person is still saved' );
$fields[] = 'surname';
$r        = $k->send( $sub( 'typo@example.com' ), $bad );
$ok( $r->ok && 'Lee' === $kit['typo@example.com']['fields']['surname'], 'Kit: retry works once the field exists' );
$force = array( '/v4/subscribers' => array( 429, 'Retry later' ) );
$ok( $k->send( $sub( 'x@example.com' ), $kcfg )->retryable, 'Kit: too many requests is retried' );
$force = array( '/forms/11/' => array( 422, array( 'errors' => array( 'Form is archived' ) ) ) );
$r     = $k->send( $sub( 'x@example.com' ), $kcfg );
$ok( ! $r->ok && ! $r->retryable && false !== strpos( $r->message, 'archived' ), 'Kit: an archived form is reported' );
$force = array();

// ActiveCampaign.
$v = array( $a->validate_credential( 'acct.api-us1.com/api/3/|ac_good' ), $a->validate_credential( 'http://acct.api-us1.com|k' ), $a->validate_credential( 'https://127.0.0.1|k' ), $a->validate_credential( 'https://acct.api-us1.com|' ) );
$ok( 'https://acct.api-us1.com|ac_good' === $v[0] && is_wp_error( $v[1] ) && is_wp_error( $v[2] ) && is_wp_error( $v[3] ), 'ActiveCampaign: the address is tidied; http, local addresses and a missing key are refused' );
$calls = array();
$ok( ! $a->test_connection()->ok && ! $calls, 'ActiveCampaign: no key, no request' );
FSC_Settings::set_credential( 'activecampaign', 'https://acct.api-us1.com|ac_bad' );
$ok( ! $a->test_connection()->ok, 'ActiveCampaign: a wrong key is reported' );
$ok( 'https://acct.api-us1.com|ac_good' === $a->join_credential( array( 'url' => '', 'key' => 'ac_good' ) ) && '' === $a->join_credential( array( 'url' => '', 'key' => '' ) ), 'ActiveCampaign: an empty box keeps the saved half' );
FSC_Settings::set_credential( 'activecampaign', $v[0] );
$ok( $a->test_connection()->ok && false === strpos( $a->mask_credential( 'https://acct.api-us1.com|0123456789secret' ), '0123' ), 'ActiveCampaign: connects; the key is masked' );
$r = $a->send( $sub( 'New@Example.com', array( 'born' => 'March 5, 1990', 'likes' => 'SEO, Web, print' ) ), $acfg );
$c = isset( $ac['new@example.com'] ) ? $ac['new@example.com'] : array();
$ok( $r->ok && 'Amy' === $c['contact']['firstName'] && array( 3 => 1 ) === $c['lists'] && array( 9 ) === $c['tags'], 'ActiveCampaign: contact, list and exactly the right tag' );
$ok( array( array( 'field' => '6', 'value' => '1990-03-05' ), array( 'field' => '7', 'value' => '||Web, print||SEO||' ) ) === $c['contact']['fieldValues'], 'ActiveCampaign: dates and checkboxes in its own format' );
$r = $a->send( $sub( 'nobox@example.com', array( 'box' => 'No' ) ), $acfg );
$ok( $r->ok && isset( $ac['nobox@example.com'] ) && array() === $ac['nobox@example.com']['lists'], 'ActiveCampaign: box not ticked: saved, not subscribed' );
foreach ( array( 2 => 'unsubscribed', 3 => 'bounced' ) as $st => $word ) {
	$ac['new@example.com']['lists'] = array( 3 => $st );
	$r = $a->send( $sub( 'new@example.com' ), $acfg );
	$ok( ! $r->ok && ! $r->retryable && false !== strpos( $r->message, $word ) && array( 3 => $st ) === $ac['new@example.com']['lists'], "ActiveCampaign: $word is not subscribed again" );
}
$force = array( '/contactLists' => array( 500, 'oops' ) );
$n     = count( $calls );
$r     = $a->send( $sub( 'unsure@example.com' ), $acfg );
$ok( ! $r->ok && $r->retryable && ! in_array( 'POST /api/3/contactLists', array_slice( $calls, $n ), true ), 'ActiveCampaign: not subscribed while it is unknown whether they left' );
$force = array( '/lists' => array( 200, '<html>login</html>' ) );
$ok( ! $a->test_connection()->ok, 'ActiveCampaign: a web page is not a connection' );
$force = array();
$a->test_connection();
$r = $a->send( $sub( 'new2@example.com' ), array( 'tag' => 'Nope' ) + $acfg );
$ok( ! $r->ok && ! $r->retryable && false !== strpos( $r->message, 'Nope' ), 'ActiveCampaign: an unknown tag is named' );
$bad = $acfg;
$bad['map']['last'] = 'Shoe size';
$r   = $a->send( $sub( 'shoe@example.com' ), $bad );
$ok( ! $r->ok && false !== strpos( $r->message, 'Shoe size' ) && array( 3 => 1 ) === $ac['shoe@example.com']['lists'], 'ActiveCampaign: an unknown field is named, the rest is saved' );

// Through the queue, with and without Pro.
$s                              = FSC_Settings::get();
$before                         = $s;
$s['enabled']['google_sheets']  = false;
$s['enabled']['kit']            = true;
$s['enabled']['activecampaign'] = true;
$s['email_check']['enabled']    = false;
FSC_Settings::save( $s );
$run = static function ( $email, $more = array() ) use ( $sub, $wpdb ) {
	$n  = $sub( $email, $more );
	$id = FSC_Submission::create( $n, FSC_Settings::active_chain( 'divi', 'nl-1' ) );
	FSC_Chain::run( $id );
	return array( FSC_Submission::get( $id )->state ) + wp_list_pluck( FSC_Submission::statuses( $id ), 'status', 'destination' );
};
FSC_Settings::save_form( 'divi', 'nl-1', array( 'chain' => array( 'kit', 'activecampaign' ), 'dest' => array( 'kit' => $kcfg, 'activecampaign' => $acfg ), 'form_type' => '' ) );
$calls = array();
$ok( array( 'failed', 'kit' => 'failed', 'activecampaign' => 'failed' ) === $run( 'free@example.com' ) && ! $calls, 'without Pro nothing is sent, and it is kept for later' );
update_option( FSC_License::OPTION, array( 'key' => FSC_Crypto::encrypt( 'FSC-ABCDE-FGHJK-LMNPQ-RSTUV' ), 'status' => 'active', 'plan' => 'pro', 'expires' => time() + YEAR_IN_SECONDS, 'checked' => time() ) );
if ( ! FSC_License::is_pro() ) {
	echo "FAIL test setup: the licence is not active\n";
	$fail++;
}
$ok( array( 'success', 'kit' => 'success', 'activecampaign' => 'success' ) === $run( 'pro@example.com' ), 'with Pro both get it' );
$ok( array( 'success', 'kit' => 'na', 'activecampaign' => 'success' ) === $run( 'pro2@example.com', array( 'box' => '' ) ), 'box not ticked: Kit does not apply, and that is not an error' );
FSC_Settings::save_form( 'divi', 'nl-1', array( 'chain' => array( 'kit' ), 'dest' => array( 'kit' => $kcfg ), 'form_type' => '' ) );
$ok( array( 'failed', 'kit' => 'na' ) === $run( 'pro3@example.com', array( 'box' => '' ) ), 'sent nowhere at all: never counted as delivered, so never purged' );

ob_start();
FSC_Admin::page_settings();
$html = ob_get_clean();
$ok( false !== strpos( $html, 'name="cred[activecampaign][url]"' ) && false !== strpos( $html, 'name="cred[kit]"' ) && false === strpos( $html, 'ac_good' ) && false === strpos( $html, 'kit_good' ), 'settings screen has both, and shows no key' );
$ids          = json_decode( $args[0], true );
$_GET['form'] = "divi:p{$ids['contact']}-1";
$_GET['load'] = 'activecampaign';
ob_start();
FSC_Admin::page_forms();
$html = ob_get_clean();
$ok( false !== strpos( $html, '>Newsletter</option>' ) && false !== strpos( $html, '>Master list</option>' ) && false !== strpos( $html, '<option value="BDAY">' ), 'form screen lists the Kit forms, the lists and the custom fields' );

FSC_Settings::save( $before );
foreach ( array( 'kit', 'activecampaign' ) as $d ) {
	FSC_Settings::set_credential( $d, '' );
}
delete_option( FSC_License::OPTION );
exit( $fail ? 1 : 0 );
