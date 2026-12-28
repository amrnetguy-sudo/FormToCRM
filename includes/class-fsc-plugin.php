<?php
/**
 * Bootstrap: registers adapters and destinations, receives normalized submissions.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Plugin {

	private static $instance;

	/** @var FSC_Adapter[] */
	private $adapters = array();

	/** @var FSC_Destination[] */
	private static $destinations;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	public static function activate() {
		FSC_DB::install();
		if ( ! get_option( 'fsc_installed_at' ) ) {
			// Entries before this moment are "pre-install": never sent or deleted automatically.
			add_option( 'fsc_installed_at', FSC_Util::now(), '', false );
		}
	}

	private function boot() {
		FSC_Crypto::init();
		FSC_DB::maybe_upgrade();
		FSC_Chain::init();
		FSC_Purge::init();
		FSC_Backfill::init();
		FSC_License::init();
		FSC_Abilities::init();

		$candidates = apply_filters( 'fsc_adapters', array( new FSC_Adapter_Formidable(), new FSC_Adapter_Divi() ) );
		foreach ( $candidates as $adapter ) {
			if ( $adapter instanceof FSC_Adapter && $adapter->is_available() ) {
				$this->adapters[ $adapter->slug() ] = $adapter;
				$adapter->init();
			}
		}

		if ( is_admin() ) {
			require_once FSC_DIR . 'includes/admin/class-fsc-admin.php';
			FSC_Admin::init();
		}
	}

	/** @return FSC_Adapter[] */
	public function adapters() {
		return $this->adapters;
	}

	public function adapter( $slug ) {
		return isset( $this->adapters[ $slug ] ) ? $this->adapters[ $slug ] : null;
	}

	/** @return FSC_Destination[] slug => instance */
	public static function destinations() {
		if ( null === self::$destinations ) {
			self::$destinations = array();
			$list               = apply_filters( 'fsc_destinations', array( new FSC_Dest_Google_Sheets(), new FSC_Dest_Mailchimp(), new FSC_Dest_HubSpot(), new FSC_Dest_Kit(), new FSC_Dest_ActiveCampaign(), new FSC_Dest_Webhook() ) );
			foreach ( $list as $d ) {
				if ( $d instanceof FSC_Destination ) {
					self::$destinations[ $d->slug() ] = $d;
				}
			}
		}
		return self::$destinations;
	}

	public static function destination( $slug ) {
		$all = self::destinations();
		return isset( $all[ $slug ] ) ? $all[ $slug ] : null;
	}

	/**
	 * Extra fields Form Sync adds to every submission, so destinations can record where it came from.
	 * They are added when sending, so they also reach older and already-queued submissions.
	 *
	 * @return array key => label
	 */
	public static function meta_field_keys() {
		return array(
			'_form_name' => __( 'Form name', 'form-sync-core' ),
			'_form_type' => __( 'Form type (set on this screen)', 'form-sync-core' ),
			'_site_name' => __( 'Website name', 'form-sync-core' ),
			'_site_url'  => __( 'Website address', 'form-sync-core' ),
		);
	}

	public function add_meta_fields( $normalized ) {
		$adapter = $this->adapter( $normalized['source'] );
		$forms   = $adapter ? $adapter->forms() : array();
		$cfg     = FSC_Settings::form( $normalized['source'], $normalized['form_id'] );

		$normalized['fields']['_form_name'] = isset( $forms[ $normalized['form_id'] ] ) ? (string) $forms[ $normalized['form_id'] ] : '';
		$normalized['fields']['_form_type'] = isset( $cfg['form_type'] ) ? (string) $cfg['form_type'] : '';
		$normalized['fields']['_site_name'] = html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' );
		$normalized['fields']['_site_url']  = home_url( '/' );
		return $normalized;
	}

	/**
	 * Called by adapters on a new submission. Records it and queues the chain.
	 * No API calls happen here, so the form response is never delayed.
	 */
	public function receive( $normalized ) {
		$chain = FSC_Settings::active_chain( $normalized['source'], $normalized['form_id'] );
		if ( empty( $chain ) ) {
			return 0; // Form isn't connected to any destination: leave it alone.
		}
		$id = FSC_Submission::create( $normalized, $chain );
		if ( $id ) {
			FSC_Scheduler::schedule( 'fsc_run_chain', array( $id ) );
			FSC_Scheduler::kick();
		}
		return $id;
	}
}
