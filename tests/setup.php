<?php
// Builds the pages and connects every form to Google Sheets. Prints the ids as JSON.
function t_form( $fields, $title = '', $unique = '' ) {
	$a = array();
	if ( $title ) {
		$a['title']['innerContent']['desktop']['value'] = $title;
	}
	if ( $unique ) {
		$a['module']['advanced']['uniqueId']['desktop']['value'] = $unique;
	}
	$inner = '';
	foreach ( $fields as $f ) {
		$inner .= '<!-- wp:divi/contact-field ' . wp_json_encode( array( 'fieldItem' => array( 'advanced' => array( 'id' => array( 'desktop' => array( 'value' => $f ) ) ), 'innerContent' => array( 'desktop' => array( 'value' => "Your $f" ) ) ) ) ) . ' /-->';
	}
	return '<!-- wp:divi/contact-form ' . serialize_block_attributes( $a ?: array( 'x' => 1 ) ) . ' -->' . $inner . '<!-- /wp:divi/contact-form -->';
}
function t_post( $title, $content, $type = 'page' ) {
	return wp_insert_post( wp_slash( array( 'post_title' => $title, 'post_content' => $content, 'post_type' => $type, 'post_status' => 'publish' ) ) );
}
function t_wrap( $c ) {
	return '<!-- wp:divi/section {"a":1} -->' . $c . '<!-- /wp:divi/section -->';
}
$std           = array( 'Name', 'Email', 'Message' );
$ids           = array();
$ids['contact'] = t_post( 'Contact', t_wrap( t_form( $std ) ) );
$ids['two']     = t_post( 'Two', t_wrap( t_form( $std, 'Ask' ) . t_form( array( 'Email', '7' ), 'Quote' ) ) );
$ids['unique']  = t_post( 'Unique', t_wrap( t_form( $std, '', 'uuid-1' ) . t_form( $std, '', 'uuid-2' ) ) );
$ids['footer']  = t_post( 'Site footer', t_wrap( t_form( $std ) ), 'et_footer_layout' );
$ids['global']  = t_post( 'Global form', t_form( array( 'Email', 'Company' ) ), 'et_pb_layout' );
wp_set_object_terms( $ids['global'], 'global', 'scope' );
$ids['template'] = t_post( 'Just a template', t_form( $std ), 'et_pb_layout' );
$ids['useglobal'] = t_post( 'Uses global', t_wrap( '<!-- wp:divi/global-layout {"globalModule":"' . $ids['global'] . '"} /-->' ) );
$ids['divi4']   = t_post( 'Old', '[et_pb_section][et_pb_contact_form title="Old %22form%22" _builder_version="4.27"][et_pb_contact_field field_id="Name" field_title="Name"][/et_pb_contact_field][et_pb_contact_field field_id="Email" field_title="Email"][/et_pb_contact_field][/et_pb_contact_form][/et_pb_section]' );
update_option( 'fake_divi_layouts', array( 'footer' => $ids['footer'] ) );

$s = FSC_Settings::get();
$s['enabled']['google_sheets'] = 1;
update_option( FSC_Settings::OPT_SETTINGS, $s );
delete_option( 'fsc_divi_forms' );
$a = FSC_Plugin::instance()->adapter( 'divi' );
$a->refresh();
foreach ( $a->forms() as $id => $name ) {
	FSC_Settings::save_form( 'divi', $id, array( 'chain' => array( 'google_sheets' ), 'dest' => array(), 'form_type' => '' ) );
}
echo wp_json_encode( $ids );
