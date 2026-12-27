<?php
/**
 * Form Sync Pro for AI assistants, through WordPress's Abilities API.
 *
 * Form Sync talks to no AI service. It only tells WordPress what it can do; the site owner connects an assistant with
 * a tool that understands abilities, such as WPVibe. Administrators only, like Form Sync's screens. An assistant sees
 * counts, states and error messages, never what a visitor typed. Anything that sends data first answers with a
 * preview and does nothing until it is called again with confirm.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Abilities {

	const CATEGORY = 'form-sync';
	const CAP      = 'manage_options';
	const MAX      = 50;

	public static function init() {
		// WordPress fires these only when something asks for abilities, so ordinary page loads pay nothing.
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	public static function category() {
		if ( FSC_License::is_pro() ) {
			wp_register_ability_category(
				self::CATEGORY,
				array(
					'label'       => __( 'Form Sync', 'form-sync-core' ),
					'description' => __( 'Form submissions sent to other services.', 'form-sync-core' ),
				)
			);
		}
	}

	/** Descriptions are instructions for the assistant, not text for people, so they are not translated. */
	public static function register() {
		if ( ! FSC_License::is_pro() ) {
			return;
		}
		$form    = array(
			'type'        => 'string',
			'pattern'     => '^[a-z0-9_]+:[A-Za-z0-9_-]+$',
			'description' => 'Only this form: its form key from form-sync/status.',
		);
		$change  = array(
			'submission_ids' => array(
				'type'        => 'array',
				'items'       => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'minItems'    => 1,
				'maxItems'    => self::MAX,
				'description' => 'Ids from form-sync/list-submissions.',
			),
			'confirm'        => array(
				'type'        => 'boolean',
				'default'     => false,
				'description' => 'Leave out or false to get a preview; nothing is sent. True only after the user has said yes to that exact preview.',
			),
		);
		$preview = ' First call it without confirm, read the summary to the user and wait for their yes. Then call it again with the same input and confirm: true. Sending happens in the background: check the result with form-sync/list-submissions a minute later.';

		self::add( 'status', __( 'Show the sync status', 'form-sync-core' ), 'Shows, for every connected form, how many submissions were sent, are waiting, failed or were blocked, and where they go. Use it to answer "is everything syncing?".', 'status', array(), array(), true );
		self::add(
			'list-submissions',
			__( 'List failed or blocked submissions', 'form-sync-core' ),
			'Lists submissions in one state, newest first, with the error for each destination. "failed": a destination refused it or retries ran out. "blocked": the email address looked fake, so nothing was sent. "pending": still being sent or waiting for a retry. What the visitor typed is never included.',
			'submissions',
			array(
				'state' => array(
					'type'    => 'string',
					'enum'    => FSC_Submission::STATES,
					'default' => 'failed',
				),
				'form'  => $form,
				'page'  => array(
					'type'    => 'integer',
					'minimum' => 1,
					'default' => 1,
				),
			),
			array(),
			true
		);
		self::add( 'retry-submissions', __( 'Send failed submissions again', 'form-sync-core' ), 'Sends failed submissions again, only to the destinations that failed. If the error says a key or setting is wrong, that must be fixed in Form Sync first, or it will fail again.' . $preview, 'retry', $change, array( 'submission_ids' ), false );
		self::add( 'send-blocked', __( 'Send blocked submissions anyway', 'form-sync-core' ), 'Sends submissions that the email check blocked as fake. Only for addresses the user knows are real.' . $preview, 'send_blocked', $change, array( 'submission_ids' ), false );
	}

	private static function add( $name, $label, $about, $method, $props, $required, $readonly ) {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $props,
			'additionalProperties' => false,
			'default'              => array(),
		);
		if ( $required ) {
			$schema['required'] = $required;
		}
		wp_register_ability(
			'form-sync/' . $name,
			array(
				'label'               => $label,
				'description'         => $about,
				'category'            => self::CATEGORY,
				'input_schema'        => $schema,
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( __CLASS__, 'can' ),
				'execute_callback'    => static function ( $in = array() ) use ( $method ) {
					// Checked again: the licence can end between two calls in one long-running process.
					return FSC_License::is_pro() ? self::$method( (array) $in ) : new WP_Error( 'fsc_licence', __( 'This needs an active Form Sync Pro licence.', 'form-sync-core' ), array( 'status' => 403 ) );
				},
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => $readonly,
						'destructive' => false,
						'idempotent'  => $readonly,
					),
				),
			)
		);
	}

	public static function can() {
		return current_user_can( self::CAP );
	}

	/** @return array "source:form id" => form name */
	private static function form_names() {
		$out = array();
		foreach ( FSC_Plugin::instance()->adapters() as $slug => $adapter ) {
			foreach ( $adapter->forms() as $id => $name ) {
				$out[ $slug . ':' . $id ] = (string) $name;
			}
		}
		return $out;
	}

	private static function dest_name( $slug ) {
		$d = FSC_Plugin::destination( $slug );
		return $d ? $d->label() : $slug;
	}

	private static function status() {
		global $wpdb;
		$rows  = $wpdb->get_results( 'SELECT source, form_id, state, COUNT(*) n, MIN(received_at) oldest FROM ' . FSC_DB::t( 'submissions' ) . ' GROUP BY source, form_id, state' ); // phpcs:ignore WordPress.DB
		$names = self::form_names();
		$forms = array();
		$blank = static function ( $key ) use ( $names ) {
			list( $source, $id ) = explode( ':', $key, 2 );
			return array(
				'form'         => $key,
				'name'         => isset( $names[ $key ] ) ? $names[ $key ] : __( '(form no longer exists)', 'form-sync-core' ),
				'destinations' => array_map( array( __CLASS__, 'dest_name' ), array_values( FSC_Settings::active_chain( $source, $id ) ) ),
				'success'      => 0,
				'pending'      => 0,
				'failed'       => 0,
				'blocked'      => 0,
			);
		};
		foreach ( array_keys( $names ) as $key ) {
			$f = $blank( $key );
			if ( $f['destinations'] ) {
				$forms[ $key ] = $f;
			}
		}
		foreach ( $rows as $r ) {
			$key = $r->source . ':' . $r->form_id;
			if ( ! isset( $forms[ $key ] ) ) {
				$forms[ $key ] = $blank( $key );
			}
			$forms[ $key ][ $r->state ] = (int) $r->n;
			if ( in_array( $r->state, array( 'pending', 'failed' ), true ) ) {
				$forms[ $key ][ 'oldest_' . $r->state ] = FSC_Util::local( $r->oldest );
			}
		}
		return array(
			'forms'       => array_values( $forms ),
			'status_page' => admin_url( 'admin.php?page=fsc-status' ),
		);
	}

	private static function submissions( $in ) {
		global $wpdb;
		$state = isset( $in['state'] ) ? (string) $in['state'] : 'failed';
		$page  = max( 1, isset( $in['page'] ) ? (int) $in['page'] : 1 );
		$where = 'state = %s';
		$args  = array( $state );
		if ( ! empty( $in['form'] ) ) {
			list( $source, $id ) = explode( ':', (string) $in['form'], 2 );
			$where .= ' AND source = %s AND form_id = %s';
			array_push( $args, $source, $id );
		}
		$t     = FSC_DB::t( 'submissions' );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE $where", $args ) ); // phpcs:ignore WordPress.DB
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, source, form_id, submission_id, received_at, state FROM $t WHERE $where ORDER BY id DESC LIMIT %d OFFSET %d", array_merge( $args, array( self::MAX, ( $page - 1 ) * self::MAX ) ) ) ); // phpcs:ignore WordPress.DB
		return array(
			'state'       => $state,
			'total'       => $total,
			'page'        => $page,
			'pages'       => (int) ceil( $total / self::MAX ),
			'submissions' => self::describe( $rows ),
		);
	}

	/** Rows with their destinations, in one more query. Errors are already free of personal data (FSC_Util::redact). */
	private static function describe( $rows ) {
		global $wpdb;
		if ( ! $rows ) {
			return array();
		}
		$ids   = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$dests = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT sub_id, destination, status, attempts, last_error FROM ' . FSC_DB::t( 'dest_status' ) . " WHERE sub_id IN ($marks) ORDER BY position", $ids ) ) as $d ) { // phpcs:ignore WordPress.DB
			$dests[ (int) $d->sub_id ][] = array(
				'name'     => self::dest_name( $d->destination ),
				'status'   => 'na' === $d->status ? 'not applicable' : $d->status,
				'attempts' => (int) $d->attempts,
				'error'    => FSC_Util::redact( (string) $d->last_error ),
			);
		}
		$names = self::form_names();
		$out   = array();
		foreach ( $rows as $r ) {
			$key   = $r->source . ':' . $r->form_id;
			$out[] = array(
				'submission_id' => (int) $r->id,
				'entry'         => (string) $r->submission_id,
				'form'          => $key,
				'form_name'     => isset( $names[ $key ] ) ? $names[ $key ] : '',
				'received'      => FSC_Util::local( $r->received_at ),
				'state'         => $r->state,
				'destinations'  => isset( $dests[ (int) $r->id ] ) ? $dests[ (int) $r->id ] : array(),
			);
		}
		return $out;
	}

	private static function retry( $in ) {
		/* translators: %d: number of submissions */
		return self::send( $in, 'failed', array( 'FSC_Submission', 'retry_now' ), __( 'Send %d failed submission(s) again, to the destinations that failed.', 'form-sync-core' ) );
	}

	private static function send_blocked( $in ) {
		/* translators: %d: number of submissions */
		return self::send( $in, 'blocked', array( 'FSC_Submission', 'send_anyway' ), __( 'Send %d blocked submission(s) even though the email address looked fake.', 'form-sync-core' ) );
	}

	/** Same rules as the buttons on the Status screen, which only work on submissions in that one state. */
	private static function send( $in, $state, $send, $text ) {
		global $wpdb;
		$ids   = array_values( array_unique( array_map( 'intval', (array) $in['submission_ids'] ) ) );
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, form_id, submission_id, received_at, state FROM ' . FSC_DB::t( 'submissions' ) . " WHERE state = %s AND id IN ($marks) ORDER BY id DESC", array_merge( array( $state ), $ids ) ) ); // phpcs:ignore WordPress.DB
		$found = array_map( 'intval', wp_list_pluck( $rows, 'id' ) );
		$left  = array_values( array_diff( $ids, $found ) );
		if ( ! $found ) {
			/* translators: %s: state, such as failed */
			return new WP_Error( 'fsc_state', sprintf( __( 'None of these submissions is %s any more.', 'form-sync-core' ), $state ), array( 'status' => 409 ) );
		}
		if ( empty( $in['confirm'] ) || ! rest_sanitize_boolean( $in['confirm'] ) ) {
			return array(
				'done'        => false,
				'summary'     => sprintf( $text, count( $found ) ),
				'submissions' => self::describe( $rows ),
				'left_out'    => $left,
				'next'        => 'Nothing has been sent yet. Read the summary to the user. If they say yes, call this again with the same input and confirm: true.',
			);
		}
		return array(
			'done'     => true,
			'queued'   => array_values( array_filter( $found, $send ) ),
			'left_out' => $left,
		);
	}
}
