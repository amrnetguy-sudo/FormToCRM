<?php
// Test site only: nothing leaves the machine, and Divi's library "scope" taxonomy and post types exist.
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	return false !== strpos( $url, 'wp-cron.php' ) || false !== strpos( $url, 'admin-ajax.php' ) ? $pre : new WP_Error( 'blocked', 'No network in tests' );
}, 10, 3 );
add_filter( 'pre_wp_mail', '__return_true' );
add_action( 'init', function () {
	foreach ( array( 'et_pb_layout', 'et_header_layout', 'et_body_layout', 'et_footer_layout' ) as $t ) {
		register_post_type( $t, array( 'public' => false, 'label' => $t ) );
	}
	register_taxonomy( 'scope', 'et_pb_layout' );
} );
