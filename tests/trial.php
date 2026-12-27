<?php
/** The free Pro trial against a pretend store. Run by tests/run.sh with wp eval-file. */
if ( ! class_exists( 'FSC_Admin' ) ) {
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	require_once FSC_DIR . 'includes/admin/class-fsc-admin.php'; // Only loaded in the admin area.
}
$fail  = 0;
$ok    = static function ( $cond, $what ) use ( &$fail ) {
	echo ( $cond ? 'ok   ' : 'FAIL ' ) . $what . "\n";
	$fail += $cond ? 0 : 1;
};
$reply = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$reply ) {
		$r = isset( $reply[ basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ] ) ? $reply[ basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ] : array( 404, array() );
		return array( 'headers' => array(), 'body' => wp_json_encode( $r[1] ), 'response' => array( 'code' => $r[0], 'message' => '' ), 'cookies' => array(), 'filename' => null );
	},
	10,
	3
);
$page = static function () {
	ob_start();
	FSC_Admin::page_licence();
	return (string) ob_get_clean();
};
wp_set_current_user( 1 );
delete_option( FSC_License::OPTION );
$reply['updates'] = array( 200, array( 'plugins' => array() ) );
FSC_License::info( true );
$ok( array() === FSC_License::trial_offer() && false === strpos( $page(), 'Try Pro free' ), 'no trial offered: no button' );
$reply['updates'][1]['trial'] = array( 'days' => 30, 'url' => 'https://evil.example/' );
FSC_License::info( true );
$ok( array() === FSC_License::trial_offer(), 'a trial link that is not on the store is ignored' );
$reply['updates'][1]['trial']['url'] = FSC_License::server() . '?lbs_trial=form-sync-core';
FSC_License::info( true );
$ok( false !== strpos( $page(), 'Try Pro free for 30 days, no card needed' ) && false !== strpos( $page(), '?lbs_trial=form-sync-core' ), 'the button leads to the store' );
$lic = array( 'status' => 'active', 'plan' => 'pro', 'trial' => true, 'expires' => time() + 30 * DAY_IN_SECONDS );
$reply['activate'] = array( 200, $lic );
$r = FSC_License::activate( 'FSC-ABCDE-FGHJK-LMNPQ-RSTUV' );
$ok( $r['success'] && FSC_License::is_pro() && false !== strpos( $page(), 'Free trial until' ) && false === strpos( $page(), 'Try Pro free' ), 'a trial key switches Pro on; the button goes away' );
$reply['check'] = array( 403, array( 'code' => 'trial_ended', 'message' => 'Your free trial has ended.' ) );
FSC_License::check();
$ok( ! FSC_License::is_pro() && '' !== FSC_License::key() && false !== strpos( $page(), 'Your free trial has ended.' ), 'trial over: back to free at once, with the reason' );
$reply['check'] = array( 200, array( 'trial' => false, 'expires' => time() + YEAR_IN_SECONDS ) + $lic );
FSC_License::check();
$ok( FSC_License::is_pro() && ! FSC_License::is_trial() && false !== strpos( $page(), 'Paid until' ), 'bought: the same key works again' );
delete_option( FSC_License::OPTION );
exit( $fail ? 1 : 0 );
