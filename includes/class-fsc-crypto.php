<?php
/**
 * Encrypts secrets at rest with a key derived from the site's WordPress salts.
 * WordPress ships a sodium polyfill, so this works even without ext-sodium.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Crypto {

	const PREFIX = 'fsc1:';

	private static function key() {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . '|form-sync-core', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function encrypt( $plain ) {
		if ( '' === (string) $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( (string) $plain, $nonce, self::key() );
		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/**
	 * @return string|false Plain text, '' for empty, false if it can't be decrypted (salts changed).
	 */
	public static function decrypt( $stored ) {
		if ( '' === (string) $stored ) {
			return '';
		}
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return false;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return false;
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		try {
			$plain = sodium_crypto_secretbox_open( $box, $nonce, self::key() );
		} catch ( Exception $e ) {
			return false;
		}
		return false === $plain ? false : $plain;
	}
}
