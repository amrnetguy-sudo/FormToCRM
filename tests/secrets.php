<?php
/** One step per WordPress start, because the salts are constants. tests/run.sh changes them between the steps. */
$file  = WP_CONTENT_DIR . '/form-sync-key-1.php';
$old   = 'older version';
$fail  = 0;
$ok    = static function ( $cond, $what ) use ( &$fail ) {
	echo ( $cond ? 'ok   ' : 'FAIL ' ) . $what . "\n";
	$fail += $cond ? 0 : 1;
};
$creds = static function () {
	return array( FSC_Settings::credential( 't_old' ), FSC_Settings::credential( 't_new' ) );
};
switch ( $args[0] ) {
	case 'old': // A site on 1.0.0 or older, just before the update.
		FSC_Crypto::forget();
		$n              = random_bytes( 24 );
		$all            = (array) get_option( 'fsc_credentials', array() );
		$all['t_old']   = 'fsc1:' . base64_encode( $n . sodium_crypto_secretbox( $old, $n, sodium_crypto_generichash( wp_salt( 'auth' ) . '|form-sync-core', '', 32 ) ) );
		update_option( 'fsc_credentials', $all );
		$ok( ! file_exists( $file ) && false === get_option( FSC_Crypto::OPTION ), 'an older version has no key of its own' );
		update_option( 't_salt', wp_salt( 'auth' ) );
		break;
	case 'updated':
		$ok( is_array( get_option( FSC_Crypto::OPTION ) ) && file_exists( $file ), 'the first page load after the update makes both copies of the key' );
		$ok( $old === FSC_Settings::credential( 't_old' ), 'what the older version saved still opens' );
		FSC_Settings::set_credential( 't_new', 'newer' );
		preg_match( '~key: (\S+)~', (string) file_get_contents( $file ), $m );
		$ok( false === strpos( maybe_serialize( get_option( FSC_Crypto::OPTION ) ), $m[1] ), 'the database does not hold the readable key' );
		$ok( 0600 === ( fileperms( $file ) & 0777 ), 'only the web server can read the key file' );
		break;
	case 'changed':
		$ok( get_option( 't_salt' ) !== wp_salt( 'auth' ), 'the salts really changed' );
		$ok( array( $old, 'newer' ) === $creds(), 'everything opens after the salts changed' );
		wp_delete_file( $file );
		$ok( array( $old, 'newer' ) === $creds(), 'and without the file' );
		FSC_Crypto::keep();
		$ok( file_exists( $file ), 'a missing file is made again' );
		break;
	case 'again':
		$ok( array( $old, 'newer' ) === $creds(), 'everything opens after a second change' );
		wp_delete_file( $file );
		break;
	case 'lost':
		$ok( array( false, false ) === $creds(), 'both copies lost: nothing opens, and nothing breaks' );
		$ok( 'x' === FSC_Crypto::decrypt( FSC_Crypto::encrypt( 'x' ) ) && file_exists( $file ), 'new secrets can be saved' );
		break;
	case 'uninstall':
		FSC_Crypto::forget();
		$ok( array() === glob( WP_CONTENT_DIR . '/form-sync-key-*' ) && false === get_option( FSC_Crypto::OPTION ), 'uninstalling with the data removes the key' );
		break;
}
exit( $fail ? 1 : 0 );
