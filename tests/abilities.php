<?php
/** Form Sync Pro for AI assistants, called over REST the way WPVibe calls it. Run by tests/run.sh with wp eval-file. */
$fail = 0;
$ok   = static function ( $cond, $what ) use ( &$fail ) {
	echo ( $cond ? 'ok   ' : 'FAIL ' ) . $what . "\n";
	$fail += $cond ? 0 : 1;
};
add_filter( 'fsc_kick_queue', '__return_false' );
$pro = static function ( $on ) {
	$on ? update_option( FSC_License::OPTION, array( 'status' => 'active', 'plan' => 'pro', 'expires' => time() + YEAR_IN_SECONDS, 'key' => FSC_Crypto::encrypt( 'FSC-ABCDE-FGHJK-LMNPQ-RSTUV' ) ) ) : delete_option( FSC_License::OPTION );
	foreach ( array( 'WP_Abilities_Registry', 'WP_Ability_Categories_Registry' ) as $class ) { // WordPress builds its list once per request.
		$p = new ReflectionProperty( $class, 'instance' );
		$p->setValue( null, null );
	}
};
$ours = static function () {
	return count( preg_grep( '#^form-sync/#', array_keys( wp_get_abilities() ) ) );
};
$run  = static function ( $name, $in = array() ) {
	$get = in_array( $name, array( 'status', 'list-submissions' ), true );
	$r   = new WP_REST_Request( $get ? 'GET' : 'POST', "/wp-abilities/v1/abilities/form-sync/$name/run" );
	if ( $get && $in ) {
		parse_str( http_build_query( array( 'input' => $in ) ), $q );
		$r->set_query_params( $q );
	} elseif ( ! $get ) {
		$r->set_header( 'content-type', 'application/json' );
		$r->set_body( wp_json_encode( array( 'input' => $in ) ) );
	}
	$res = rest_do_request( $r );
	return array( $res->get_status(), json_decode( wp_json_encode( $res->get_data() ), true ) );
};
global $wpdb;
wp_set_current_user( 1 );
$pro( false );
$ok( 0 === $ours(), 'assistant: nothing without a Pro licence' );
$pro( true );
$ok( 4 === $ours(), 'assistant: four abilities with one' );

$forms = FSC_Plugin::instance()->adapter( 'divi' )->forms();
$form  = (string) array_key_first( $forms );
$make  = static function ( $n ) use ( $form ) {
	return FSC_Submission::create( array( 'source' => 'divi', 'form_id' => $form, 'submission_id' => "ai-$n", 'received_at' => gmdate( 'c' ), 'fields' => array( 'email' => 'secret.person@example.com', 'message' => 'Private words' ) ), array( 'google_sheets', 'mailchimp' ) );
};
$t    = FSC_DB::t( 'dest_status' );
$f    = $make( 1 );
$wpdb->update( $t, array( 'status' => 'success' ), array( 'sub_id' => $f, 'destination' => 'google_sheets' ) );
$wpdb->update( $t, array( 'status' => 'failed', 'attempts' => 5, 'last_error' => 'Key refused for secret.person@example.com' ), array( 'sub_id' => $f, 'destination' => 'mailchimp' ) );
FSC_Submission::recalculate( $f );
$b = $make( 2 );
FSC_Submission::block( $b, 'Throwaway address.' );

$sub = wp_insert_user( array( 'user_login' => 'ed', 'user_pass' => 'x', 'user_email' => 'ed@example.com', 'role' => 'editor' ) );
foreach ( array( 0, $sub ) as $uid ) {
	wp_set_current_user( $uid );
	$codes = array( $run( 'status' )[0], $run( 'list-submissions' )[0], $run( 'retry-submissions', array( 'submission_ids' => array( $f ), 'confirm' => true ) )[0], $run( 'send-blocked', array( 'submission_ids' => array( $b ), 'confirm' => true ) )[0] );
	$ok( ! array_diff( $codes, array( 401, 403 ) ) && 'failed' === FSC_Submission::get( $f )->state, 'assistant: refused for ' . ( $uid ? 'an editor' : 'a visitor' ) );
}
wp_set_current_user( 1 );

list( $code, $d ) = $run( 'status' );
$row = current( array_filter( $d['forms'], static function ( $x ) use ( $form ) { return "divi:$form" === $x['form']; } ) );
$ok( 200 === $code && 1 === $row['failed'] && 1 === $row['blocked'] && $forms[ $form ] === $row['name'], 'assistant: status per form' );
$all = wp_json_encode( $d );
list( $code, $d ) = $run( 'list-submissions' );
$all .= wp_json_encode( $d );
$ok( 200 === $code && array( $f ) === array_column( $d['submissions'], 'submission_id' ) && 'failed' === $d['submissions'][0]['destinations'][1]['status'], 'assistant: failed submissions with the error, by default' );
list( , $d ) = $run( 'list-submissions', array( 'state' => 'blocked', 'form' => "divi:$form", 'page' => 1 ) );
$all .= wp_json_encode( $d );
$ok( array( $b ) === array_column( $d['submissions'], 'submission_id' ), 'assistant: blocked ones, for one form' );
$ok( false === strpos( $all, 'secret.person' ) && false === strpos( $all, 'Private words' ), 'assistant: never sees what the visitor typed' );
$ok( 400 === $run( 'list-submissions', array( 'state' => "x' OR 1=1" ) )[0] && 400 === $run( 'list-submissions', array( 'form' => "divi:1' OR 1" ) )[0], 'assistant: odd input is refused' );

list( , $d ) = $run( 'retry-submissions', array( 'submission_ids' => array( $f, $b ) ) );
$ok( false === $d['done'] && array( $b ) === $d['left_out'] && 'failed' === FSC_Submission::get( $f )->state, 'assistant: retry shows a summary first: ' . $d['summary'] );
list( , $d ) = $run( 'retry-submissions', array( 'submission_ids' => array( $f ), 'confirm' => true ) );
$st = wp_list_pluck( FSC_Submission::statuses( $f ), 'status', 'destination' );
$ok( true === $d['done'] && array( $f ) === $d['queued'] && 'pending' === $st['mailchimp'] && 'success' === $st['google_sheets'], 'assistant: after the yes, only the failed destination is sent again' );
$ok( 409 === $run( 'retry-submissions', array( 'submission_ids' => array( $f ), 'confirm' => true ) )[0], 'assistant: not twice' );
list( , $d ) = $run( 'send-blocked', array( 'submission_ids' => array( $b ), 'confirm' => true ) );
$ok( array( $b ) === $d['queued'] && 'pending' === FSC_Submission::get( $b )->state, 'assistant: a blocked one sent anyway' );
update_option( FSC_License::OPTION, array() );
$ok( 403 === $run( 'status' )[0], 'assistant: licence over, refused at once' );
delete_option( FSC_License::OPTION );
exit( $fail ? 1 : 0 );
