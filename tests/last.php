<?php
// Prints "count|form_id|fields" for the newest submission.
require '/var/www/html/wp-load.php';
global $wpdb;
$t = FSC_DB::t( 'submissions' );
$r = $wpdb->get_row( "SELECT * FROM $t ORDER BY id DESC LIMIT 1" );
$f = $r ? FSC_Submission::fields( $r ) : array();
unset( $f['_submitted_at'] );
echo $wpdb->get_var( "SELECT COUNT(*) FROM $t" ) . '|' . ( $r ? $r->form_id : '' ) . '|' . wp_json_encode( $f );
