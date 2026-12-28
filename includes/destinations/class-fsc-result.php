<?php
/**
 * Result of one destination attempt.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Result {

	public $ok;
	public $message;
	public $code;
	public $retryable;

	/** On purpose not sent (for example: the sign-up box was left empty). */
	public $skipped = false;

	public function __construct( $ok, $message = '', $code = 0, $retryable = false ) {
		$this->ok        = (bool) $ok;
		$this->message   = (string) $message;
		$this->code      = (int) $code;
		$this->retryable = (bool) $retryable;
	}

	public static function ok( $message = '', $code = 200 ) {
		return new self( true, $message, $code, false );
	}

	public static function fail( $message, $code = 0, $retryable = false ) {
		return new self( false, $message, $code, $retryable );
	}

	/** This destination doesn't apply to this submission: nothing was sent, and nothing is wrong. */
	public static function skip( $message ) {
		$r          = new self( false, $message );
		$r->skipped = true;
		return $r;
	}

	/**
	 * Retry rules: network errors, 408, 429 and 5xx are retried. Other 4xx fail immediately.
	 */
	public static function is_retryable_code( $code ) {
		$code = (int) $code;
		return 0 === $code || 408 === $code || 429 === $code || $code >= 500;
	}

	/**
	 * Build a failure from an HTTP response (or WP_Error).
	 */
	public static function from_http( $response, $message = '' ) {
		if ( is_wp_error( $response ) ) {
			return self::fail( 'Connection error: ' . $response->get_error_message(), 0, true );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( '' === $message ) {
			$message = 'HTTP ' . $code;
		}
		return self::fail( $message, $code, self::is_retryable_code( $code ) );
	}
}
