<?php
/**
 * Send older entries: entries that were stored before Form Sync was installed or before the
 * form was connected. The admin starts it by hand for one form; it runs in the background.
 * Each older entry becomes a normal tracked submission (same states, retries and purge rules).
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Backfill {

	const OPT   = 'fsc_backfill_job';
	const BATCH = 25;

	public static function init() {
		add_action( 'fsc_backfill_batch', array( __CLASS__, 'run_batch' ) );
	}

	public static function params_from_request( $req ) {
		$p = FSC_Purge::params_from_request( $req );
		return array(
			'form' => $p['form'],
			'from' => $p['from'],
			'to'   => $p['to'],
		);
	}

	private static function opts( $p, $after_id = 0 ) {
		return array(
			'after'          => '' !== $p['from'] ? get_gmt_from_date( $p['from'] . ' 00:00:00' ) : '',
			'after_id'       => $after_id,
			'exclude_drafts' => true,
		);
	}

	private static function before( $p, $cutoff = '' ) {
		$before = '' !== $cutoff ? $cutoff : FSC_Util::now();
		if ( '' !== $p['to'] ) {
			$before = min( $before, get_gmt_from_date( $p['to'] . ' 23:59:59' ) );
		}
		return $before;
	}

	/**
	 * @return array|WP_Error source, form_id, adapter, chain.
	 */
	private static function resolve( $p ) {
		if ( '' === $p['form'] ) {
			return new WP_Error( 'fsc_bf', __( 'Pick a form.', 'form-sync-core' ) );
		}
		list( $source, $form_id ) = explode( ':', $p['form'], 2 );
		$adapter                  = FSC_Plugin::instance()->adapter( $source );
		if ( ! $adapter ) {
			return new WP_Error( 'fsc_bf', __( 'That form plugin is not active.', 'form-sync-core' ) );
		}
		$chain = FSC_Settings::active_chain( $source, $form_id, false );
		if ( ! $chain ) {
			return new WP_Error( 'fsc_bf', __( 'This form has no active destinations yet. Set it up under Form Sync > Forms first.', 'form-sync-core' ) );
		}
		return compact( 'source', 'form_id', 'adapter', 'chain' );
	}

	/** @return array|WP_Error count, chain. */
	public static function preview( $p ) {
		$r = self::resolve( $p );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return array(
			'count' => $r['adapter']->count_untracked_entries( $r['form_id'], self::before( $p ), self::opts( $p ) ),
			'chain' => $r['chain'],
		);
	}

	public static function job() {
		$j = get_option( self::OPT );
		return is_array( $j ) ? $j : null;
	}

	public static function is_running() {
		$j = self::job();
		return $j && 'running' === $j['status'];
	}

	/** @return true|WP_Error */
	public static function start( $p ) {
		if ( self::is_running() ) {
			return new WP_Error( 'fsc_bf', __( 'Older entries are already being sent. Wait for that to finish.', 'form-sync-core' ) );
		}
		$prev = self::preview( $p );
		if ( is_wp_error( $prev ) ) {
			return $prev;
		}
		update_option(
			self::OPT,
			array(
				'status'   => 'running',
				'params'   => $p,
				'cutoff'   => gmdate( 'Y-m-d H:i:s', time() + 1 ), // Entries after this are handled live. Overlap is safe: a submission can only be recorded once.
				'total'    => (int) $prev['count'],
				'queued'   => 0,
				'skipped'  => 0,
				'last_id'  => 0,
				'started'  => FSC_Util::now(),
				'finished' => '',
				'error'    => '',
			),
			false
		);
		FSC_Scheduler::schedule( 'fsc_backfill_batch', array() );
		FSC_Scheduler::kick();
		return true;
	}

	public static function cancel() {
		$j = self::job();
		if ( $j && 'running' === $j['status'] ) {
			$j['status']   = 'cancelled';
			$j['finished'] = FSC_Util::now();
			update_option( self::OPT, $j, false );
		}
	}

	/**
	 * Turn the next batch of older entries into tracked submissions and queue them.
	 * Sends are spaced 2 seconds apart to stay well under API rate limits.
	 */
	public static function run_batch() {
		$j = self::job();
		if ( ! $j || 'running' !== $j['status'] ) {
			return;
		}
		$r = self::resolve( $j['params'] );
		if ( is_wp_error( $r ) ) {
			$j['status']   = 'failed';
			$j['error']    = $r->get_error_message();
			$j['finished'] = FSC_Util::now();
			update_option( self::OPT, $j, false );
			return;
		}

		$ids = $r['adapter']->untracked_entries( $r['form_id'], self::before( $j['params'], $j['cutoff'] ), self::BATCH, self::opts( $j['params'], $j['last_id'] ) );
		if ( ! $ids ) {
			$j['status']   = 'done';
			$j['finished'] = FSC_Util::now();
			update_option( self::OPT, $j, false );
			return;
		}

		$delay = 0;
		foreach ( $ids as $id ) {
			$j['last_id'] = max( (int) $j['last_id'], (int) $id );
			$normalized   = $r['adapter']->normalize( $id );
			$sub_id       = $normalized ? FSC_Submission::create( $normalized, $r['chain'] ) : 0;
			if ( ! $sub_id ) {
				++$j['skipped'];
				continue;
			}
			FSC_Scheduler::schedule( 'fsc_run_chain', array( $sub_id ), time() + $delay );
			$delay += 2;
			++$j['queued'];
		}
		update_option( self::OPT, $j, false );
		FSC_Scheduler::schedule( 'fsc_backfill_batch', array(), time() + max( 5, $delay ) );
	}
}
