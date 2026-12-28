<?php
/**
 * Encrypts secrets at rest with a key of Form Sync's own. It starts as the key older versions derived from WordPress's
 * salts, so what they saved stays readable, and then never changes, because security plugins and hosts replace the salts.
 * Two copies are kept: one in the database, locked with the current salts, and one in a small file outside the database.
 * Either copy is enough, and whichever is lost or out of date is made again from the other. The database alone is never
 * enough to read the secrets. (The same as in LetsBook.)
 * WordPress ships a sodium polyfill, so this works even without ext-sodium.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions -- base64 for encryption output, never to hide code.
class FSC_Crypto {

	const OPTION = 'fsc_key';
	const PREFIX = 'fsc1:';

	/** Straight after an update, before the salts can change. Then the check runs in wp-admin, and daily with a licence. */
	public static function init() {
		if ( false === get_option( self::OPTION ) ) {
			self::keep();
		}
		add_action( 'admin_init', array( __CLASS__, 'keep' ) );
		add_action( 'fsc_licence_check', array( __CLASS__, 'keep' ) );
	}

	/** Makes sure both copies of the key exist and are up to date. Cheap: one autoloaded option and one small file. */
	public static function keep() {
		$key = self::own_key();
		if ( '' !== $key && self::read_file( self::fingerprint( $key ) ) !== $key ) {
			self::write_file( $key );
		}
	}

	/** For uninstalling. */
	public static function forget() {
		delete_option( self::OPTION );
		foreach ( self::files() as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	public static function encrypt( $plain ) {
		if ( '' === (string) $plain ) {
			return '';
		}
		$key = self::own_key();
		if ( '' === $key ) { // Both copies are lost, and everything saved with that key too: start again.
			$key = random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
			self::save( $key );
		}
		return self::PREFIX . self::lock( (string) $plain, $key );
	}

	/**
	 * @return string|false Plain text, '' for empty, false if it can't be decrypted (the key is lost).
	 */
	public static function decrypt( $stored ) {
		if ( '' === (string) $stored ) {
			return '';
		}
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return false;
		}
		$box = substr( $stored, strlen( self::PREFIX ) );
		foreach ( array( self::own_key(), self::salts_key( '|form-sync-core' ) ) as $key ) { // A wrong key never opens anything.
			$plain = '' === $key ? '' : self::unlock( $box, $key );
			if ( '' !== $plain ) {
				return $plain;
			}
		}
		return false;
	}

	/** Form Sync's own key, '' if both copies are lost. */
	private static function own_key() {
		$saved = get_option( self::OPTION );
		if ( ! is_array( $saved ) ) {
			$key = self::salts_key( '|form-sync-core' ); // What versions before 1.0.1 encrypted with.
			self::save( $key );
			return $key;
		}
		$print = isset( $saved['print'] ) ? (string) $saved['print'] : '';
		$key   = self::unlock( isset( $saved['box'] ) ? (string) $saved['box'] : '', self::salts_key( '|form-sync-core-key-lock' ) );
		if ( '' !== $key && hash_equals( $print, self::fingerprint( $key ) ) ) {
			return $key;
		}
		$key = self::read_file( $print ); // WordPress's keys have changed.
		if ( '' !== $key ) {
			self::save( $key );
		}
		return $key;
	}

	private static function save( $key ) {
		update_option( self::OPTION, array( 'print' => self::fingerprint( $key ), 'box' => self::lock( $key, self::salts_key( '|form-sync-core-key-lock' ) ) ), true );
		if ( self::read_file( self::fingerprint( $key ) ) !== $key ) {
			self::write_file( $key );
		}
	}

	private static function salts_key( $purpose ) {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . $purpose, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/** Tells which key is which without giving it away. */
	private static function fingerprint( $key ) {
		return bin2hex( sodium_crypto_generichash( 'form-sync-core-key-print|' . $key, '', 16 ) );
	}

	private static function lock( $plain, $key ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, $key ) );
	}

	private static function unlock( $box, $key ) {
		$raw = base64_decode( $box, true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
		return false === $plain ? '' : $plain;
	}

	/** Where the file may be: wp-content, or uploads if wp-content can't be written to. One per site on multisite. @return string[] */
	private static function files() {
		$name = 'form-sync-key-' . get_current_blog_id() . '.php';
		return array( WP_CONTENT_DIR . '/' . $name, wp_upload_dir( null, false )['basedir'] . '/' . $name );
	}

	private static function read_file( $print ) {
		foreach ( self::files() as $file ) {
			$text = is_file( $file ) && is_readable( $file ) ? (string) file_get_contents( $file ) : '';
			$key  = preg_match( '~^// key: ([A-Za-z0-9+/]{43}=)$~m', $text, $m ) ? (string) base64_decode( $m[1], true ) : '';
			if ( 32 === strlen( $key ) && hash_equals( $print, self::fingerprint( $key ) ) ) {
				return $key;
			}
		}
		return '';
	}

	/** Opened in a browser, the file shows nothing: PHP stops at its first line. */
	private static function write_file( $key ) {
		$text = "<?php exit;\n// Form Sync uses this key to read your saved connections. Keep this file, and never share it.\n// key: " . base64_encode( $key ) . "\n";
		foreach ( self::files() as $file ) {
			$tmp = $file . '.' . bin2hex( random_bytes( 6 ) ) . '.php';
			if ( ! wp_is_writable( dirname( $file ) ) || strlen( $text ) !== @file_put_contents( $tmp, $text ) ) {
				if ( is_file( $tmp ) ) {
					wp_delete_file( $tmp );
				}
				continue;
			}
			chmod( $tmp, 0600 );
			if ( @rename( $tmp, $file ) ) {
				return;
			}
			wp_delete_file( $tmp );
		}
	}
}
