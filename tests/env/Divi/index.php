<?php
$layouts = get_option( 'fake_divi_layouts', array() );
fake_divi_layout( 'et_header_layout', isset( $layouts['header'] ) ? $layouts['header'] : 0 );
while ( have_posts() ) {
	the_post();
	the_content();
	if ( isset( $_GET['twice'] ) ) {
		the_content();
	}
}
fake_divi_layout( 'et_footer_layout', isset( $layouts['footer'] ) ? $layouts['footer'] : 0 );
