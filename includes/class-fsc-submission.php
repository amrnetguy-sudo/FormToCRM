<?php
/**
 * Submission records and per-destination status.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Submission {

	const STATES      = array( 'pending', 'success', 'failed', 'blocked' );
	const DEST_STATES = array( 'pending', 'success', 'failed', 'na', 'blocked' );

	/**
	 * Record a normalized submission and its destinations. Returns the row id or 0.
	 *
	 * @param array $normalized Normalized submission (see adapter docs).
	 * @param array $chain      Ordered destination slugs.
	 */
	public static function create( $normalized, $chain ) {
		global $wpdb;
		$now = FSC_Util::now();

		$ok = $wpdb->insert(
			FSC_DB::t( 'submissions' ),
			array(
				'source'        => $normalized['source'],
				'form_id'       => (string) $normalized['form_id'],
				'submission_id' => (string) $normalized['submission_id'],
				'received_at'   => gmdate( 'Y-m-d H:i:s', strtotime( $normalized['received_at'] ) ),
				'state'         => 'pending',
				'payload'       => FSC_Crypto::encrypt( wp_json_encode( $normalized['fields'] ) ),
				'updated_at'    => $now,
			)
		);
		if ( ! $ok ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;

		foreach ( array_values( $chain ) as $pos => $dest ) {
			$wpdb->insert(
				FSC_DB::t( 'dest_status' ),
				array(
					'sub_id'          => $id,
					'destination'     => $dest,
					'position'        => $pos,
					'status'          => 'pending',
					'attempts'        => 0,
					'next_attempt_at' => $now,
					'updated_at'      => $now,
				)
			);
		}
		return $id;
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FSC_DB::t( 'submissions' ) . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB
	}

	public static function fields( $row ) {
		$json = FSC_Crypto::decrypt( $row->payload );
		if ( ! is_string( $json ) || '' === $json ) {
			return null;
		}
		$fields = json_decode( $json, true );
		return is_array( $fields ) ? $fields : null;
	}

	public static function normalized( $row ) {
		$fields = self::fields( $row );
		if ( null === $fields ) {
			return null;
		}
		return array(
			'source'        => $row->source,
			'form_id'       => $row->form_id,
			'submission_id' => $row->submission_id,
			'received_at'   => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $row->received_at . ' UTC' ) ),
			'fields'        => $fields,
		);
	}

	public static function statuses( $sub_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FSC_DB::t( 'dest_status' ) . ' WHERE sub_id = %d ORDER BY position ASC', $sub_id ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Derive the overall state from destination results and store it.
	 * Failed if any failed; otherwise Pending if any pending; otherwise Success.
	 * A submission whose destinations are all "not applicable" is Failed (nothing was delivered),
	 * so it is never purged by mistake.
	 */
	public static function recalculate( $sub_id ) {
		global $wpdb;
		$statuses = wp_list_pluck( self::statuses( $sub_id ), 'status' );
		$relevant = array_diff( $statuses, array( 'na' ) );

		if ( empty( $relevant ) ) {
			$state = 'failed';
		} elseif ( in_array( 'failed', $relevant, true ) ) {
			$state = 'failed';
		} elseif ( in_array( 'pending', $relevant, true ) ) {
			$state = 'pending';
		} elseif ( in_array( 'blocked', $relevant, true ) ) {
			$state = 'blocked'; // Email failed the check: nothing was sent.
		} else {
			$state = 'success';
		}

		$wpdb->update(
			FSC_DB::t( 'submissions' ),
			array(
				'state'      => $state,
				'updated_at' => FSC_Util::now(),
			),
			array( 'id' => $sub_id )
		);
		return $state;
	}

	public static function log( $sub_id, $dest, $attempt, $result, $code, $message ) {
		global $wpdb;
		$wpdb->insert(
			FSC_DB::t( 'log' ),
			array(
				'sub_id'      => $sub_id,
				'destination' => $dest,
				'attempt'     => $attempt,
				'created_at'  => FSC_Util::now(),
				'result'      => $result,
				'http_code'   => (int) $code,
				'message'     => $message,
			)
		);
	}

	/**
	 * A destination was removed from a form (or disabled globally): mark its pending results
	 * as not applicable and recalculate the affected submissions.
	 */
	public static function mark_destination_removed( $source, $form_id, $dest ) {
		global $wpdb;
		$s  = FSC_DB::t( 'submissions' );
		$ds = FSC_DB::t( 'dest_status' );
		// phpcs:ignore WordPress.DB
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT d.sub_id FROM $ds d JOIN $s s ON s.id = d.sub_id WHERE s.source = %s AND s.form_id = %s AND d.destination = %s AND d.status = 'pending'", $source, (string) $form_id, $dest ) );
		foreach ( $ids as $sub_id ) {
			$wpdb->update(
				$ds,
				array(
					'status'     => 'na',
					'last_error' => 'Destination removed from this form.',
					'updated_at' => FSC_Util::now(),
				),
				array(
					'sub_id'      => $sub_id,
					'destination' => $dest,
				)
			);
			self::recalculate( $sub_id );
		}
		return count( $ids );
	}

	/**
	 * Email check: mark every pending destination as blocked, with the reason.
	 */
	public static function block( $sub_id, $reason ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . FSC_DB::t( 'dest_status' ) . " SET status = 'blocked', last_error = %s, next_attempt_at = NULL, updated_at = %s WHERE sub_id = %d AND status = 'pending'", $reason, FSC_Util::now(), $sub_id ) ); // phpcs:ignore WordPress.DB
		$wpdb->update( FSC_DB::t( 'submissions' ), array( 'email_check' => 'blocked' ), array( 'id' => $sub_id ) );
		foreach ( self::statuses( $sub_id ) as $st ) {
			if ( 'blocked' === $st->status ) {
				self::log( $sub_id, $st->destination, 0, 'blocked', 0, $reason );
			}
		}
		return self::recalculate( $sub_id );
	}

	/**
	 * Admin "send anyway" for a submission blocked by the email check.
	 */
	public static function send_anyway( $sub_id ) {
		global $wpdb;
		$row = self::get( $sub_id );
		if ( ! $row || 'blocked' !== $row->state ) {
			return false;
		}
		$wpdb->update( FSC_DB::t( 'submissions' ), array( 'email_check' => 'override' ), array( 'id' => $sub_id ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . FSC_DB::t( 'dest_status' ) . " SET status = 'pending', attempts = 0, last_error = NULL, next_attempt_at = %s, updated_at = %s WHERE sub_id = %d AND status = 'blocked'", FSC_Util::now(), FSC_Util::now(), $sub_id ) ); // phpcs:ignore WordPress.DB
		self::recalculate( $sub_id );
		FSC_Scheduler::schedule( 'fsc_run_chain', array( (int) $sub_id ) );
		FSC_Scheduler::kick();
		return true;
	}

	/**
	 * Admin "retry now": reset failed destinations of a Failed submission and run the chain again.
	 */
	public static function retry_now( $sub_id ) {
		global $wpdb;
		$row = self::get( $sub_id );
		if ( ! $row || 'failed' !== $row->state ) {
			return false;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . FSC_DB::t( 'dest_status' ) . " SET status = 'pending', attempts = 0, next_attempt_at = %s, updated_at = %s WHERE sub_id = %d AND status = 'failed'", FSC_Util::now(), FSC_Util::now(), $sub_id ) ); // phpcs:ignore WordPress.DB
		self::recalculate( $sub_id );
		FSC_Dest_Google_Sheets::flush_header_cache(); // The admin may have fixed the sheet's header row.
		FSC_Scheduler::schedule( 'fsc_run_chain', array( (int) $sub_id ) );
		FSC_Scheduler::kick();
		return true;
	}
}
