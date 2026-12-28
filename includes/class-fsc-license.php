<?php
/**
 * Form Sync Pro licence, updates and requests to the owner.
 *
 * Form Sync is free with Google Sheets. A Form Sync Pro licence key (FSC-XXXXX-XXXXX-XXXXX-XXXXX, bought from the
 * store) unlocks the Pro destinations (Mailchimp, HubSpot, Kit, ActiveCampaign, Zapier / webhooks) and the "Request a connection" button.
 * Settings of Pro destinations are always kept, with or without a licence.
 *
 * - The key is checked with the store once a day in the background (never on page load). If the store can't be
 *   reached, the last answer is kept, and Pro keeps working for 14 days after the paid period.
 * - Updates come from the store through WordPress's normal Updates screen, for free and Pro sites. Every release is
 *   signed offline with the owner's Ed25519 key; a download whose signature doesn't verify is refused.
 * - What is sent to the store: the plugin version, this site's address and (Pro) the licence key. Nothing else,
 *   except a connection request, which sends what the admin typed into it.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_License {

	/** The store. A site can point elsewhere (e.g. a test store) with FSC_SERVER_URL in wp-config.php. */
	const SERVER = 'https://tech.amrnetguy.com/';

	/** This plugin in the store's catalog (WooCommerce → Licences → Plugins). */
	const SOFTWARE = 'form-sync-core';

	/** Key prefix in the store's catalog. */
	const PREFIX = 'FSC';

	/** The release-signing public key (the owner's key, shared with LetsBook and Post to Many). Override: FSC_UPDATE_PUBLIC_KEY. */
	const PUBLIC_KEY = 'GqnYLvWXBZ0wzMzyuzKOnbTJPYygIelgiUeah64dLCE=';

	const OPTION     = 'fsc_licence';
	const CRON       = 'fsc_licence_check';
	const CACHE      = 'fsc_update_info';
	const GRACE_DAYS = 14;

	/** A free trial ends on its day; this only bridges the time until the daily check after buying. */
	const TRIAL_GRACE_DAYS = 1;

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'check' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'download' ), 10, 4 );
	}

	public static function server() {
		$url = defined( 'FSC_SERVER_URL' ) ? (string) FSC_SERVER_URL : self::SERVER;
		return trailingslashit( esc_url_raw( $url ) );
	}

	/** Where to buy or renew Form Sync Pro: the page the store names, else the store itself. */
	public static function store_url() {
		$s = self::state();
		return ! empty( $s['store_url'] ) ? (string) $s['store_url'] : self::server();
	}

	/** This site as the store counts it: host and path, lower-case, without scheme or "www.". */
	public static function site() {
		$p    = wp_parse_url( home_url( '/' ) );
		$host = strtolower( isset( $p['host'] ) ? (string) $p['host'] : '' );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return $host . rtrim( isset( $p['path'] ) ? (string) $p['path'] : '', '/' );
	}

	/**
	 * @return array status (int, 0 = not reached), body (array), error (string)
	 */
	private static function post( $route, $body, $timeout = 10 ) {
		$res = wp_remote_post(
			self::server() . 'wp-json/letsbook-server/v1/' . $route,
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => (string) wp_json_encode( $body + array( 'software' => self::SOFTWARE ) ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 'status' => 0, 'body' => array(), 'error' => $res->get_error_message() );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		return array( 'status' => (int) wp_remote_retrieve_response_code( $res ), 'body' => is_array( $data ) ? $data : array(), 'error' => '' );
	}

	public static function state() {
		$s = get_option( self::OPTION );
		return is_array( $s ) ? $s : array();
	}

	public static function key() {
		$enc = isset( self::state()['key'] ) ? (string) self::state()['key'] : '';
		$key = '' === $enc ? '' : FSC_Crypto::decrypt( $enc );
		return is_string( $key ) ? $key : '';
	}

	/** Pro is unlocked: an active licence, until its paid period ends plus the grace period. */
	public static function is_pro() {
		$s       = self::state();
		$expires = isset( $s['expires'] ) ? (int) $s['expires'] : 0;
		return '' !== self::key() && isset( $s['status'] ) && 'active' === $s['status'] && ( 0 === $expires || time() < $expires + ( self::is_trial() ? self::TRIAL_GRACE_DAYS : self::GRACE_DAYS ) * DAY_IN_SECONDS );
	}

	public static function is_trial() {
		return ! empty( self::state()['trial'] );
	}

	/**
	 * The free Pro trial the store offers this site, or an empty array. Not offered once a key was entered.
	 *
	 * @return array days (int), url (string)
	 */
	public static function trial_offer() {
		$s = self::state();
		$t = isset( $s['trial_offer'] ) && is_array( $s['trial_offer'] ) ? $s['trial_offer'] : array();
		return ! empty( $t['days'] ) && ! empty( $t['url'] ) && '' === self::key() ? $t : array();
	}

	/** Only an https address on the store itself is accepted. */
	private static function clean_offer( $t ) {
		$url  = is_array( $t ) && isset( $t['url'] ) ? (string) $t['url'] : '';
		$days = is_array( $t ) && isset( $t['days'] ) ? (int) $t['days'] : 0;
		$ok   = $days > 0 && 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && wp_parse_url( self::server(), PHP_URL_HOST ) === wp_parse_url( $url, PHP_URL_HOST );
		return $ok ? array( 'days' => $days, 'url' => esc_url_raw( $url ) ) : array();
	}

	public static function expires() {
		$s = self::state();
		return isset( $s['expires'] ) ? (int) $s['expires'] : 0;
	}

	/**
	 * Activates a key on this site.
	 *
	 * @return array success (bool), message (string)
	 */
	public static function activate( $key ) {
		$key = strtoupper( (string) preg_replace( '/\s+/', '', (string) $key ) );
		if ( ! preg_match( '/^' . self::PREFIX . '(-[A-Z0-9]{5}){4}$/', $key ) ) {
			/* translators: %s: key format */
			return array( 'success' => false, 'message' => sprintf( __( 'That does not look like a Form Sync Pro licence key (%s).', 'form-sync-core' ), self::PREFIX . '-XXXXX-XXXXX-XXXXX-XXXXX' ) );
		}
		$res = self::post( 'activate', array( 'key' => $key, 'site' => self::site() ) );
		if ( 200 !== $res['status'] ) {
			$msg = '' !== $res['error'] ? __( 'Could not reach the store. Please try again in a few minutes.', 'form-sync-core' ) : ( isset( $res['body']['message'] ) ? (string) $res['body']['message'] : __( 'The key was not accepted.', 'form-sync-core' ) );
			return array( 'success' => false, 'message' => $msg );
		}
		self::save( self::from_reply( $res['body'] ) + array( 'key' => FSC_Crypto::encrypt( $key ) ) );
		wp_clear_scheduled_hook( self::CRON );
		self::schedule();
		self::refresh_updates();
		return array( 'success' => true, 'message' => __( 'Form Sync Pro is active on this site.', 'form-sync-core' ) );
	}

	/** Frees this site on the store and removes the key here. Pro settings stay saved. */
	public static function deactivate() {
		$key = self::key();
		if ( '' !== $key ) {
			self::post( 'deactivate', array( 'key' => $key, 'site' => self::site() ), 5 );
		}
		delete_option( self::OPTION );
		wp_clear_scheduled_hook( self::CRON );
		delete_site_transient( self::CACHE );
	}

	public static function schedule() {
		if ( '' !== ( isset( self::state()['key'] ) ? (string) self::state()['key'] : '' ) && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/** Daily: refresh the stored answer. If the store can't be reached, keep the last one (grace applies). */
	public static function check() {
		$key = self::key();
		if ( '' === $key ) {
			return;
		}
		$res = self::post( 'check', array( 'key' => $key, 'site' => self::site() ) );
		$s   = self::state();
		if ( 200 === $res['status'] ) {
			self::save( self::from_reply( $res['body'] ) );
		} elseif ( in_array( $res['status'], array( 403, 404, 410 ), true ) ) {
			self::save(
				array(
					'status'  => isset( $res['body']['code'] ) ? sanitize_key( (string) $res['body']['code'] ) : 'invalid',
					'message' => isset( $res['body']['message'] ) ? sanitize_text_field( (string) $res['body']['message'] ) : '',
					'checked' => time(),
				)
			);
		}
	}

	private static function save( $s ) {
		update_option( self::OPTION, array_merge( self::state(), $s ), false );
	}

	private static function from_reply( $b ) {
		return array(
			'status'  => isset( $b['status'] ) && in_array( $b['status'], array( 'active', 'expired', 'revoked' ), true ) ? $b['status'] : 'invalid',
			'trial'   => ! empty( $b['trial'] ),
			'expires' => isset( $b['expires'] ) ? (int) $b['expires'] : 0,
			'checked' => time(),
			'message' => '',
		);
	}

	/**
	 * "Request a connection" (Pro): sent to the store, which emails the owner. No owner address is in this plugin.
	 *
	 * @return array success (bool), message (string)
	 */
	public static function request( $email, $subject, $message ) {
		if ( ! self::is_pro() ) {
			return array( 'success' => false, 'message' => __( 'Requests are part of Form Sync Pro.', 'form-sync-core' ) );
		}
		$res = self::post(
			'request',
			array(
				'key'     => self::key(),
				'site'    => self::site(),
				'email'   => (string) $email,
				'subject' => (string) $subject,
				'message' => (string) $message,
			),
			15
		);
		if ( 200 === $res['status'] ) {
			return array( 'success' => true, 'message' => __( 'Thanks! Your request was sent. You will get a reply by email.', 'form-sync-core' ) );
		}
		$msg = '' !== $res['error'] ? __( 'Could not reach the store. Please try again in a few minutes.', 'form-sync-core' ) : ( isset( $res['body']['message'] ) ? sanitize_text_field( (string) $res['body']['message'] ) : __( 'The request could not be sent.', 'form-sync-core' ) );
		return array( 'success' => false, 'message' => $msg );
	}

	/* ---------------- Updates ---------------- */

	private static function public_key() {
		$k   = defined( 'FSC_UPDATE_PUBLIC_KEY' ) ? (string) FSC_UPDATE_PUBLIC_KEY : self::PUBLIC_KEY;
		$raw = base64_decode( $k, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		return false !== $raw && SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES === strlen( $raw ) ? $raw : '';
	}

	private static function basename() {
		return plugin_basename( FSC_FILE );
	}

	private static function folder() {
		return dirname( self::basename() );
	}

	/** What the store offers this site, cached for 12 hours (1 hour after a failure). */
	public static function info( $fresh = false ) {
		$cached = get_site_transient( self::CACHE );
		if ( ! $fresh && is_array( $cached ) ) {
			return $cached;
		}
		$res  = self::post(
			'updates',
			array(
				'site'     => self::site(),
				'key'      => self::key(),
				'plugins'  => array( self::folder() => FSC_VERSION ),
				'messages' => false,
			)
		);
		$info = array();
		if ( 200 === $res['status'] && isset( $res['body']['plugins'][ self::folder() ] ) && is_array( $res['body']['plugins'][ self::folder() ] ) ) {
			$info = $res['body']['plugins'][ self::folder() ];
		}
		if ( 200 === $res['status'] && ! empty( $res['body']['pro_url'] ) && 0 === strpos( (string) $res['body']['pro_url'], 'https://' ) ) {
			self::save( array( 'store_url' => esc_url_raw( (string) $res['body']['pro_url'] ) ) );
		}
		if ( 200 === $res['status'] ) {
			self::save( array( 'trial_offer' => self::clean_offer( isset( $res['body']['trial'] ) ? $res['body']['trial'] : null ) ) );
		}
		set_site_transient( self::CACHE, $info, 200 === $res['status'] ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $info;
	}

	public static function refresh_updates() {
		self::info( true );
		$t = get_site_transient( 'update_plugins' );
		if ( is_object( $t ) ) {
			set_site_transient( 'update_plugins', $t ); // Runs inject() with the fresh answer.
		}
	}

	/** Whether the store's answer is a release newer than this one. */
	private static function newer( $r ) {
		return ! empty( $r['version'] ) && ! empty( $r['package'] ) && version_compare( (string) $r['version'], FSC_VERSION, '>' );
	}

	/** Adds an available update to WordPress's list. */
	public static function inject( $transient ) {
		if ( ! is_object( $transient ) || '' === self::public_key() ) {
			return $transient;
		}
		foreach ( array( 'response', 'no_update' ) as $list ) {
			if ( ! isset( $transient->$list ) || ! is_array( $transient->$list ) ) {
				$transient->$list = array();
			}
			unset( $transient->{$list}[ self::basename() ] ); // Only the store decides about this plugin.
		}
		$r = self::info();
		if ( ! self::newer( $r ) ) {
			// Up to date. WordPress shows "Enable auto-updates" only for plugins it finds in one of its two lists.
			$transient->no_update[ self::basename() ] = (object) array(
				'id'           => self::folder(),
				'slug'         => self::folder(),
				'plugin'       => self::basename(),
				'new_version'  => FSC_VERSION,
				'package'      => '',
				'url'          => self::store_url(),
				'requires_php' => '',
			);
			return $transient;
		}
		$transient->response[ self::basename() ] = (object) array(
			'id'           => self::folder(),
			'slug'         => self::folder(),
			'plugin'       => self::basename(),
			'new_version'  => (string) $r['version'],
			'package'      => (string) $r['package'],
			'url'          => self::store_url(),
			'requires'     => isset( $r['requires'] ) ? (string) $r['requires'] : '',
			'requires_php' => isset( $r['requires_php'] ) ? (string) $r['requires_php'] : '',
			'tested'       => isset( $r['tested'] ) ? (string) $r['tested'] : '',
		);
		return $transient;
	}

	/** "View details" on the Plugins screen. */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || self::folder() !== $args->slug ) {
			return $result;
		}
		$r = self::info();
		return (object) array(
			'name'          => 'Form Sync',
			'slug'          => self::folder(),
			'version'       => isset( $r['version'] ) ? (string) $r['version'] : FSC_VERSION,
			'author'        => 'Amr the Internet Guy',
			'homepage'      => self::store_url(),
			'requires'      => isset( $r['requires'] ) ? (string) $r['requires'] : '',
			'requires_php'  => isset( $r['requires_php'] ) ? (string) $r['requires_php'] : '',
			'tested'        => isset( $r['tested'] ) ? (string) $r['tested'] : '',
			'sections'      => array( 'changelog' => wp_kses_post( wpautop( isset( $r['changelog'] ) ? (string) $r['changelog'] : '' ) ) ),
			'download_link' => isset( $r['package'] ) ? (string) $r['package'] : '',
		);
	}

	/**
	 * Downloads our package and checks its signature before WordPress unpacks anything.
	 *
	 * The store's download links work for one hour, but WordPress may install an update many hours after it found it
	 * (automatic updates do), so the store is asked for a new link first.
	 */
	public static function download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		if ( false !== $reply ) {
			return $reply;
		}
		if ( ! is_array( $hook_extra ) || ! isset( $hook_extra['plugin'] ) || self::basename() !== $hook_extra['plugin'] ) {
			$r = self::info();
			if ( empty( $r['package'] ) || $r['package'] !== $package ) {
				return $reply; // Not ours.
			}
		}
		$r = self::info( true );
		if ( ! self::newer( $r ) ) {
			return new WP_Error( 'fsc_unavailable', __( 'The store did not offer this Form Sync update. Please try again in an hour.', 'form-sync-core' ) );
		}
		$package = (string) $r['package'];
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = download_url( $package, 120 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		if ( ! self::verify( $file, isset( $r['signature'] ) ? (string) $r['signature'] : '' ) ) {
			wp_delete_file( $file );
			return new WP_Error( 'fsc_signature', __( 'This Form Sync update was refused because its signature did not match. Nothing was installed.', 'form-sync-core' ) );
		}
		return $file;
	}

	public static function verify( $file, $signature_b64 ) {
		$key = self::public_key();
		$sig = base64_decode( (string) $signature_b64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( '' === $key || false === $sig || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $sig ) || ! is_readable( $file ) ) {
			return false;
		}
		return sodium_crypto_sign_verify_detached( $sig, (string) file_get_contents( $file ), $key ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local temp file.
	}
}
