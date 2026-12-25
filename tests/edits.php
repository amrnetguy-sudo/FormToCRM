<?php
// Editing a page must not move a form's settings to another form, or lose them.
$ids = json_decode( $args[0], true );
$a   = FSC_Plugin::instance()->adapter( 'divi' );
$bad = 0;
$ok  = function ( $what, $pass ) use ( &$bad ) {
	echo ( $pass ? 'ok   ' : 'FAIL ' ) . $what . "\n";
	$bad += $pass ? 0 : 1;
};
$set  = function ( $id, $c ) {
	wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $c ) ) );
};
$reg  = function () {
	return get_option( 'fsc_divi_forms' );
};
$form = function ( $fields, $title = '', $unique = '' ) {
	$x = array( 'title' => array( 'innerContent' => array( 'desktop' => array( 'value' => $title ) ) ), 'module' => array( 'advanced' => array( 'uniqueId' => array( 'desktop' => array( 'value' => $unique ) ) ) ) );
	$i = '';
	foreach ( $fields as $f ) {
		$i .= '<!-- wp:divi/contact-field ' . wp_json_encode( array( 'fieldItem' => array( 'advanced' => array( 'id' => array( 'desktop' => array( 'value' => $f ) ) ) ) ) ) . ' /-->';
	}
	return '<!-- wp:divi/contact-form ' . wp_json_encode( $x ) . ' -->' . $i . '<!-- /wp:divi/contact-form -->';
};
$two  = $ids['two'];
$std  = array( 'Name', 'Email', 'Message' );

$names = $a->forms();
$ok( 'template library items are not listed', ! preg_grep( '/Just a template/', $names ) );
$ok( 'global item listed once, page using it not listed', 1 === count( preg_grep( '/Global form/', $names ) ) && ! preg_grep( '/Uses global/', $names ) );
$ok( 'footer named', 1 === count( preg_grep( '/Theme Builder footer: Site footer/', $names ) ) );
$ok( 'Divi 4 title decoded', 1 === count( preg_grep( '/^Old "form" \(Old\)$/', $names ) ) );

$set( $two, $form( array( 'Email', '7' ), 'Quote' ) . $form( $std, 'Ask' ) );
$ok( 'swapped forms keep their ids', 'Ask' === $reg()[ "p$two-1" ]['label'] && 'Quote' === $reg()[ "p$two-2" ]['label'] );
$set( $two, $form( array( 'Email', '7' ), 'Quote', 'new-uuid' ) . $form( $std, 'Ask' ) );
$ok( 'a uniqueId added later keeps the id', 'new-uuid' === $reg()[ "p$two-2" ]['unique'] );
$set( $two, $form( array( 'Email', '7' ), 'Quote', 'new-uuid' ) . $form( array( 'Name', 'Email', 'Message', 'Phone' ), 'Ask us' ) );
$ok( 'an added field and a new title keep the id', isset( $reg()[ "p$two-1" ]['fields']['phone'] ) );
$set( $two, $form( array( 'Size', 'Colour', 'Email' ), 'Order' ) . $form( array( 'Email', '7' ), 'Quote', 'new-uuid' ) );
$ok( 'a different form gets its own id', 'Order' === $reg()[ "p$two-3" ]['label'] && ! empty( $reg()[ "p$two-1" ]['gone'] ) );
$ok( 'a removed, connected form is still named', (bool) preg_match( '/no longer on the page/', $a->forms()[ "p$two-1" ] ) );
$set( $two, $form( array( 'Name', 'Email', 'Message', 'Phone' ), 'Ask us' ) );
$ok( 'it comes back with its settings', empty( $reg()[ "p$two-1" ]['gone'] ) );
wp_trash_post( $ids['contact'] );
$ok( 'trash hides the form', ! empty( $reg()[ "p{$ids['contact']}-1" ]['gone'] ) );
wp_untrash_post( $ids['contact'] );
wp_publish_post( $ids['contact'] );
$ok( 'restore brings it back', empty( $reg()[ "p{$ids['contact']}-1" ]['gone'] ) );

$p = FSC_Purge::params_from_request( array( 'form' => "divi:p{$ids['contact']}-1" ) );
global $wpdb;
$t = FSC_DB::t( 'submissions' );
$wpdb->query( "UPDATE $t SET state = 'success'" );
$n   = FSC_Purge::preview( $p )['delete'];
$job = FSC_Purge::get_job( FSC_Purge::start( $p ) );
$ok( 'purge deletes delivered Divi submissions', $n > 0 && 'done' === $job->status && (int) $job->deleted === $n );

wp_set_current_user( 1 );
require_once FSC_DIR . 'includes/admin/class-fsc-admin.php';
foreach ( array( 'forms', 'status', 'backfill', 'purge' ) as $page ) {
	ob_start();
	call_user_func( array( 'FSC_Admin', "page_$page" ) );
	$html = ob_get_clean();
	$ok( "$page screen", false !== strpos( $html, '</div>' ) && ( 'forms' !== $page || false !== strpos( $html, 'Divi #p' ) ) && ( 'backfill' !== $page || false === strpos( $html, 'value="divi:' ) ) );
}
$_GET['form'] = "divi:p{$ids['contact']}-1";
ob_start();
FSC_Admin::page_forms();
$ok( 'form setup screen lists the Divi fields', false !== strpos( ob_get_clean(), 'Your Message' ) );
exit( $bad ? 1 : 0 );
