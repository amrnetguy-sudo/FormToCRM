<?php
/** Links to the help desk. Run by tests/run.sh with wp eval-file. */
require_once ABSPATH . 'wp-admin/includes/admin.php';
require_once FSC_DIR . 'includes/admin/class-fsc-admin.php'; // Only loaded in the admin area.
$fail = 0;
$ok   = static function ( $cond, $what ) use ( &$fail ) {
	echo ( $cond ? 'ok   ' : 'FAIL ' ) . $what . "\n";
	$fail += $cond ? 0 : 1;
};
global $submenu;
wp_set_current_user( 1 );
FSC_Admin::init();
FSC_Admin::menu();
$ok( in_array( FSC_Admin::GUIDES, array_column( $submenu['fsc-status'], 2 ), true ), 'Help in the Form Sync menu' );
foreach ( array( 'toplevel_page_fsc-status', 'form-sync_page_fsc-forms' ) as $id ) {
	set_current_screen( $id );
	$html = apply_filters( 'admin_footer_text', 'WP' );
	$ok( false !== strpos( $html, 'knowledgebase.php?category=4' ) && false !== strpos( $html, 'index.php?a=add' ), "guides and support at the bottom of $id" );
}
set_current_screen( 'dashboard' );
$ok( 'WP' === apply_filters( 'admin_footer_text', 'WP' ), 'not on other screens' );
$ok( 3 === count( apply_filters( 'plugin_row_meta', array( 'v' ), plugin_basename( FSC_FILE ), array(), 'all' ) ), 'guides and support on the Plugins screen' );
$ok( array( 'v' ) === apply_filters( 'plugin_row_meta', array( 'v' ), 'other/other.php', array(), 'all' ), 'not on other plugins' );
exit( $fail ? 1 : 0 );
