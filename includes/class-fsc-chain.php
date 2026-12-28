<?php
/**
 * Runs a submission's destination chain in the background.
 *
 * One job per submission processes every due destination in the admin's order. Each destination
 * is independent: a failure in one never blocks or rolls back another. Destinations that need a
 * retry get their own next_attempt_at, and the job reschedules itself for the earliest one.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Chain {

	const LOCK_SECONDS = 300;

	public static function init() {
		add_action( 'fsc_run_chain', array( __CLASS__, 'run' ), 10, 1 );
		add_action( 'fsc_sweep', array( __CLASS__, 'sweep' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_sweeper' ) );
	}

	/**
	 * Safety net: every 15 minutes, re-queue submissions whose retry is overdue by 10+ minutes
	 * (e.g. a job was lost while the plugin was deactivated).
	 */
	public static function ensure_sweeper() {
		if ( FSC_Scheduler::has_as() && function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( 'fsc_sweep', array(), FSC_Scheduler::GROUP ) ) {
			as_schedule_recurring_action( time() + 15 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS, 'fsc_sweep', array(), FSC_Scheduler::GROUP );
		} elseif ( ! FSC_Scheduler::has_as() && ! wp_next_scheduled( 'fsc_sweep' ) ) {
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, 'hourly', 'fsc_sweep' );
		}
	}

	public static function sweep() {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS );
		// phpcs:ignore WordPress.DB
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT d.sub_id FROM ' . FSC_DB::t( 'dest_status' ) . ' d JOIN ' . FSC_DB::t( 'submissions' ) . " s ON s.id = d.sub_id WHERE d.status = 'pending' AND d.next_attempt_at < %s AND (s.lock_until IS NULL OR s.lock_until < %s) LIMIT 200", $cutoff, FSC_Util::now() ) );
		foreach ( $ids as $id ) {
			self::run( (int) $id );
		}
	}

	/**
	 * Admin "Send due items now": run every submission with a destination that is due, right now.
	 *
	 * @return int Number of submissions processed.
	 */
	public static function run_due_now( $limit = 25 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT sub_id FROM ' . FSC_DB::t( 'dest_status' ) . " WHERE status = 'pending' AND next_attempt_at <= %s ORDER BY sub_id ASC LIMIT %d", FSC_Util::now(), $limit ) );
		foreach ( $ids as $id ) {
			self::run( (int) $id );
		}
		return count( $ids );
	}

	private static function lock( $sub_id ) {
		global $wpdb;
		$now   = FSC_Util::now();
		$until = gmdate( 'Y-m-d H:i:s', time() + self::LOCK_SECONDS );
		// phpcs:ignore WordPress.DB
		return (bool) $wpdb->query( $wpdb->prepare( 'UPDATE ' . FSC_DB::t( 'submissions' ) . ' SET lock_until = %s WHERE id = %d AND (lock_until IS NULL OR lock_until < %s)', $until, $sub_id, $now ) );
	}

	private static function unlock( $sub_id ) {
		global $wpdb;
		$wpdb->update( FSC_DB::t( 'submissions' ), array( 'lock_until' => null ), array( 'id' => $sub_id ) );
	}

	public static function run( $sub_id ) {
		global $wpdb;
		$sub_id = (int) $sub_id;
		$row    = FSC_Submission::get( $sub_id );
		if ( ! $row ) {
			return;
		}
		if ( ! self::lock( $sub_id ) ) {
			// Another worker has it. Try again shortly in case that worker died.
			FSC_Scheduler::schedule( 'fsc_run_chain', array( $sub_id ), time() + 60 );
			return;
		}

		try {
			self::process( $row );
		} finally {
			self::unlock( $sub_id );
		}

		// Reschedule for the earliest pending retry, if any.
		// phpcs:ignore WordPress.DB
		$next = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(next_attempt_at) FROM ' . FSC_DB::t( 'dest_status' ) . " WHERE sub_id = %d AND status = 'pending'", $sub_id ) );
		if ( $next ) {
			FSC_Scheduler::schedule( 'fsc_run_chain', array( $sub_id ), max( time() + 1, strtotime( $next . ' UTC' ) ) );
		}
	}

	private static function process( $row ) {
		global $wpdb;
		$sub_id     = (int) $row->id;
		$normalized = FSC_Submission::normalized( $row );
		if ( null !== $normalized ) {
			$normalized = FSC_Plugin::instance()->add_meta_fields( $normalized );
		}
		$form_cfg   = FSC_Settings::form( $row->source, $row->form_id );

		// Email check, once per submission, before anything is sent.
		$ec = FSC_Settings::get()['email_check'];
		if ( null !== $normalized && ! empty( $ec['enabled'] ) && ! in_array( (string) $row->email_check, array( 'pass', 'override' ), true ) ) {
			list( $verdict, $reason ) = FSC_Email_Check::check( FSC_Email_Check::find_email( $normalized ) );
			if ( FSC_Email_Check::FAIL === $verdict ) {
				FSC_Submission::block( $sub_id, $reason );
				return;
			}
			if ( FSC_Email_Check::TEMP === $verdict ) {
				// DNS trouble is not a fake address: try again in 15 minutes, without using up attempts.
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . FSC_DB::t( 'dest_status' ) . " SET next_attempt_at = %s, last_error = %s WHERE sub_id = %d AND status = 'pending'", gmdate( 'Y-m-d H:i:s', time() + 15 * MINUTE_IN_SECONDS ), $reason, $sub_id ) ); // phpcs:ignore WordPress.DB
				return;
			}
			$wpdb->update( FSC_DB::t( 'submissions' ), array( 'email_check' => 'pass' ), array( 'id' => $sub_id ) );
		}
		$max        = FSC_Settings::max_attempts();
		$now        = time();

		foreach ( FSC_Submission::statuses( $sub_id ) as $st ) {
			if ( 'pending' !== $st->status ) {
				continue;
			}
			if ( $st->next_attempt_at && strtotime( $st->next_attempt_at . ' UTC' ) > $now ) {
				continue;
			}

			$attempt = (int) $st->attempts + 1;
			$dest    = FSC_Plugin::destination( $st->destination );

			if ( null === $normalized ) {
				$result = FSC_Result::fail( 'Stored submission data could not be read (were the WordPress salts changed?).', 0, false );
			} elseif ( ! $dest ) {
				$result = FSC_Result::fail( 'Unknown destination.', 0, false );
			} elseif ( ! FSC_Settings::is_enabled( $st->destination ) ) {
				$result = FSC_Result::fail( 'Destination is turned off in settings.', 0, false );
			} elseif ( $dest->is_locked() ) {
				$result = FSC_Result::fail( $dest->label() . ' needs a Form Sync Pro licence (Form Sync → Licence). Nothing was sent; use Retry once the licence is active.', 0, false );
			} else {
				$cfg = isset( $form_cfg['dest'][ $st->destination ] ) ? (array) $form_cfg['dest'][ $st->destination ] : array();
				try {
					$result = $dest->send( $normalized, $cfg );
				} catch ( Throwable $e ) {
					$result = FSC_Result::fail( 'Unexpected error: ' . $e->getMessage(), 0, true );
				}
			}

			// Only mask what the visitor typed, not Form Sync's own fields (form name, website).
			$message = FSC_Util::redact( $result->message, $normalized ? array_diff_key( $normalized['fields'], FSC_Plugin::meta_field_keys() ) : array() );

			if ( $result->skipped ) {
				$status = 'na';
				$next   = null;
			} elseif ( $result->ok ) {
				$status = 'success';
				$next   = null;
			} elseif ( ! $result->retryable || $attempt >= $max ) {
				$status = 'failed';
				$next   = null;
				if ( $result->retryable ) {
					$message = FSC_Util::redact( 'Gave up after ' . $attempt . ' attempts. Last error: ' . $message );
				}
			} else {
				$status = 'pending';
				$next   = gmdate( 'Y-m-d H:i:s', time() + FSC_Settings::delay_after( $attempt ) );
			}

			$wpdb->update(
				FSC_DB::t( 'dest_status' ),
				array(
					'status'          => $status,
					'attempts'        => $attempt,
					'next_attempt_at' => $next,
					'last_error'      => $result->ok ? null : $message,
					'updated_at'      => FSC_Util::now(),
				),
				array( 'id' => $st->id )
			);
			FSC_Submission::log( $sub_id, $st->destination, $attempt, in_array( $status, array( 'success', 'failed', 'na' ), true ) ? $status : 'retry', $result->code, $result->ok ? '' : $message );
		}

		FSC_Submission::recalculate( $sub_id );
	}
}
