<?php
/**
 * Background jobs: Action Scheduler (bundled), falling back to WP-Cron if it's somehow missing.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Scheduler {

	const GROUP = 'form-sync-core';

	public static function has_as() {
		return function_exists( 'as_schedule_single_action' );
	}

	/**
	 * Schedule $hook with $args to run at $timestamp (or as soon as possible when 0).
	 */
	public static function schedule( $hook, $args, $timestamp = 0 ) {
		$timestamp = $timestamp ? (int) $timestamp : time();
		if ( self::has_as() ) {
			if ( $timestamp <= time() && function_exists( 'as_enqueue_async_action' ) ) {
				return as_enqueue_async_action( $hook, $args, self::GROUP );
			}
			return as_schedule_single_action( $timestamp, $hook, $args, self::GROUP );
		}
		return wp_schedule_single_event( $timestamp, $hook, $args );
	}

	private static $kick_hooked = false;

	/**
	 * Ask Action Scheduler to start its queue right after this request ends, with a
	 * non-blocking loopback request, so a new submission is sent within seconds even on
	 * the front end (Action Scheduler normally only starts its async runner on admin pages).
	 * Falls back silently to WP-Cron / the next admin page load if loopbacks are blocked.
	 */
	public static function kick() {
		if ( self::$kick_hooked || ! self::has_as() || ! apply_filters( 'fsc_kick_queue', true ) ) {
			return;
		}
		self::$kick_hooked = true;
		add_action( 'shutdown', array( __CLASS__, 'dispatch_runner' ), 20 );
	}

	public static function dispatch_runner() {
		if ( ! class_exists( 'ActionScheduler_AsyncRequest_QueueRunner' ) || ! class_exists( 'ActionScheduler' ) ) {
			return;
		}
		try {
			$lock = ActionScheduler::lock();
			if ( $lock->is_locked( 'async-request-runner' ) || ! $lock->set( 'async-request-runner' ) ) {
				return; // A runner was started in the last minute; it will pick our job up.
			}
			$runner = new ActionScheduler_AsyncRequest_QueueRunner( ActionScheduler::store() );
			$runner->maybe_dispatch();
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * Counts of this plugin's background jobs, for the Status screen.
	 *
	 * @return array|null pending, overdue (due 5+ minutes ago), failed; null without Action Scheduler.
	 */
	public static function queue_counts() {
		if ( ! self::has_as() || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return null;
		}
		$base = array(
			'group'    => self::GROUP,
			'per_page' => 500,
		);
		return array(
			'pending' => count( as_get_scheduled_actions( $base + array( 'status' => 'pending' ), 'ids' ) ),
			'overdue' => count( as_get_scheduled_actions( $base + array( 'status' => 'pending', 'date' => gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS ), 'date_compare' => '<=' ), 'ids' ) ),
			'failed'  => count( as_get_scheduled_actions( $base + array( 'status' => 'failed', 'date' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ), 'date_compare' => '>=' ), 'ids' ) ),
		);
	}

	public static function unschedule_all() {
		foreach ( array( 'fsc_run_chain', 'fsc_purge_batch', 'fsc_sweep', 'fsc_backfill_batch' ) as $hook ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( $hook, array(), self::GROUP );
			}
			wp_unschedule_hook( $hook );
		}
	}
}
