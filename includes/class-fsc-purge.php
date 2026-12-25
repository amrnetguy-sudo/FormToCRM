<?php
/**
 * Manual purge of submissions confirmed delivered to every destination (state = success).
 * Pending and Failed submissions are never deleted. Untracked pre-install entries can be
 * included with an explicit date. Nothing here runs automatically.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Purge {

	const SYNC_LIMIT = 100; // Up to this many deletions run immediately; more run in the background.
	const BATCH      = 50;

	public static function init() {
		add_action( 'fsc_purge_batch', array( __CLASS__, 'run_batch' ), 10, 1 );
	}

	/**
	 * Clean and validate scope parameters from a request.
	 */
	public static function params_from_request( $req ) {
		$form = isset( $req['form'] ) ? sanitize_text_field( wp_unslash( $req['form'] ) ) : '';
		if ( '' !== $form && ! preg_match( '/^[a-z0-9_]+:[A-Za-z0-9_-]+$/', $form ) ) {
			$form = '';
		}
		$date = static function ( $k ) use ( $req ) {
			$v = isset( $req[ $k ] ) ? sanitize_text_field( wp_unslash( $req[ $k ] ) ) : '';
			return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ? $v : '';
		};
		return array(
			'form'              => $form,
			'from'              => $date( 'from' ),
			'to'                => $date( 'to' ),
			'preinstall'        => ! empty( $req['preinstall'] ),
			'blocked'           => ! empty( $req['blocked'] ),
			'preinstall_before' => $date( 'preinstall_before' ),
		);
	}

	/** Site-local Y-m-d to UTC datetime. */
	private static function utc( $ymd, $end_of_day = false ) {
		return get_gmt_from_date( $ymd . ( $end_of_day ? ' 23:59:59' : ' 00:00:00' ) );
	}

	/**
	 * WHERE clause for tracked submissions in scope.
	 *
	 * @return array( sql, args )
	 */
	private static function scope( $p, $state, $cutoff = '' ) {
		$states = (array) $state;
		$sql    = ' FROM ' . FSC_DB::t( 'submissions' ) . ' WHERE state IN (' . implode( ',', array_fill( 0, count( $states ), '%s' ) ) . ')';
		$args   = $states;
		if ( '' !== $p['form'] ) {
			list( $source, $form_id ) = explode( ':', $p['form'], 2 );
			$sql   .= ' AND source = %s AND form_id = %s';
			$args[] = $source;
			$args[] = $form_id;
		}
		if ( '' !== $p['from'] ) {
			$sql   .= ' AND received_at >= %s';
			$args[] = self::utc( $p['from'] );
		}
		if ( '' !== $p['to'] ) {
			$sql   .= ' AND received_at <= %s';
			$args[] = self::utc( $p['to'], true );
		}
		if ( '' !== $cutoff ) {
			$sql   .= ' AND received_at <= %s';
			$args[] = $cutoff;
		}
		return array( $sql, $args );
	}

	private static function count_state( $p, $state, $cutoff = '' ) {
		global $wpdb;
		list( $sql, $args ) = self::scope( $p, $state, $cutoff );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*)' . $sql, $args ) ); // phpcs:ignore WordPress.DB
	}

	/** Cut-off for untracked entries: earlier of the chosen date and the plugin's install time. */
	private static function preinstall_before( $p ) {
		if ( empty( $p['preinstall'] ) || '' === $p['preinstall_before'] ) {
			return '';
		}
		$installed = get_option( 'fsc_installed_at', FSC_Util::now() );
		$chosen    = self::utc( $p['preinstall_before'] );
		return min( $installed, $chosen );
	}

	/** Adapters to touch for the pre-install part of this scope. */
	private static function preinstall_adapters( $p ) {
		$out = array();
		foreach ( FSC_Plugin::instance()->adapters() as $slug => $adapter ) {
			if ( '' === $p['form'] || 0 === strpos( $p['form'], $slug . ':' ) ) {
				$out[ $slug ] = $adapter;
			}
		}
		return $out;
	}

	private static function preinstall_form_id( $p ) {
		return '' === $p['form'] ? null : explode( ':', $p['form'], 2 )[1];
	}

	/** Success always; Blocked (fake email) only when the admin ticks it. */
	private static function deletable_states( $p ) {
		return ! empty( $p['blocked'] ) ? array( 'success', 'blocked' ) : array( 'success' );
	}

	public static function preview( $p ) {
		$out = array(
			'delete'     => self::count_state( $p, 'success' ),
			'pending'    => self::count_state( $p, 'pending' ),
			'failed'     => self::count_state( $p, 'failed' ),
			'blocked'    => self::count_state( $p, 'blocked' ),
			'preinstall' => 0,
		);
		$before = self::preinstall_before( $p );
		if ( '' !== $before ) {
			foreach ( self::preinstall_adapters( $p ) as $adapter ) {
				$out['preinstall'] += $adapter->count_untracked_entries( self::preinstall_form_id( $p ), $before );
			}
		}
		return $out;
	}

	private static function tables_for( $p ) {
		$tables = FSC_DB::core_tables();
		foreach ( FSC_Plugin::instance()->adapters() as $slug => $adapter ) {
			if ( '' === $p['form'] || 0 === strpos( $p['form'], $slug . ':' ) ) {
				$tables = array_merge( $tables, $adapter->tables() );
			}
		}
		return array_values( array_unique( $tables ) );
	}

	/**
	 * Start a purge. Server re-queries everything; nothing from the browser is trusted beyond scope.
	 *
	 * @return int Purge job id.
	 */
	public static function start( $p ) {
		global $wpdb;
		$preview = self::preview( $p );
		$total   = $preview['delete'] + $preview['preinstall'] + ( ! empty( $p['blocked'] ) ? $preview['blocked'] : 0 );
		$params  = $p;

		$params['cutoff'] = FSC_Util::now(); // Never delete anything that arrives after the click.

		$wpdb->insert(
			FSC_DB::t( 'purges' ),
			array(
				'created_at'      => FSC_Util::now(),
				'status'          => 'running',
				'params'          => wp_json_encode( $params ),
				'total_to_delete' => $total,
				'kept_pending'    => $preview['pending'],
				'kept_failed'     => $preview['failed'],
				'form_ids'        => '',
				'size_before'     => FSC_DB::table_size( self::tables_for( $p ) ),
			)
		);
		$job_id = (int) $wpdb->insert_id;

		if ( $total <= self::SYNC_LIMIT ) {
			// Small: run now. Loop guards against an endless loop if something refuses to delete.
			for ( $i = 0; $i < 1000; $i++ ) {
				if ( ! self::step( $job_id ) ) {
					break;
				}
			}
		} else {
			FSC_Scheduler::schedule( 'fsc_purge_batch', array( $job_id ) );
		}
		return $job_id;
	}

	public static function get_job( $job_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . FSC_DB::t( 'purges' ) . ' WHERE id = %d', $job_id ) ); // phpcs:ignore WordPress.DB
	}

	public static function run_batch( $job_id ) {
		if ( self::step( (int) $job_id ) ) {
			FSC_Scheduler::schedule( 'fsc_purge_batch', array( (int) $job_id ) );
		}
	}

	private static function fail( $job_id, $step ) {
		global $wpdb;
		$wpdb->update(
			FSC_DB::t( 'purges' ),
			array(
				'status'      => 'failed',
				'failed_step' => substr( $step, 0, 80 ),
				'finished_at' => FSC_Util::now(),
			),
			array( 'id' => $job_id )
		);
		return false;
	}

	private static function add_form_ids( $job, $ids ) {
		$have = array_filter( explode( ',', (string) $job->form_ids ) );
		return implode( ',', array_unique( array_merge( $have, $ids ) ) );
	}

	/**
	 * Process one batch. Returns true if more work remains.
	 */
	private static function step( $job_id ) {
		global $wpdb;
		$job = self::get_job( $job_id );
		if ( ! $job || 'running' !== $job->status ) {
			return false;
		}
		$p        = json_decode( $job->params, true );
		$adapters = FSC_Plugin::instance()->adapters();

		// Tracked Success submissions (re-queried on the server every batch).
		list( $sql, $args ) = self::scope( $p, self::deletable_states( $p ), $p['cutoff'] );
		$args[]             = self::BATCH;
		$rows               = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, form_id, submission_id' . $sql . ' ORDER BY id ASC LIMIT %d', $args ) ); // phpcs:ignore WordPress.DB

		if ( $rows ) {
			$form_ids = array();
			foreach ( $rows as $r ) {
				// Step 3: delete the entry with the form plugin's own routine.
				if ( ! isset( $adapters[ $r->source ] ) ) {
					return self::fail( $job_id, 'Step 3: form plugin "' . $r->source . '" is not active' );
				}
				$res = $adapters[ $r->source ]->delete_submission( $r->submission_id );
				if ( is_wp_error( $res ) ) {
					return self::fail( $job_id, 'Step 3: ' . $res->get_error_message() );
				}
				// Step 4: delete our log, status and submission rows.
				$ok = false !== $wpdb->delete( FSC_DB::t( 'log' ), array( 'sub_id' => $r->id ) )
					&& false !== $wpdb->delete( FSC_DB::t( 'dest_status' ), array( 'sub_id' => $r->id ) )
					&& false !== $wpdb->delete( FSC_DB::t( 'submissions' ), array( 'id' => $r->id ) );
				if ( ! $ok ) {
					return self::fail( $job_id, 'Step 4: could not delete sync log rows' );
				}
				$form_ids[] = $r->source . ':' . $r->form_id;
			}
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . FSC_DB::t( 'purges' ) . ' SET deleted = deleted + %d, form_ids = %s WHERE id = %d', count( $rows ), self::add_form_ids( $job, $form_ids ), $job_id ) ); // phpcs:ignore WordPress.DB
			return true;
		}

		// Untracked pre-install entries, if included.
		$before = self::preinstall_before( $p );
		if ( '' !== $before ) {
			foreach ( self::preinstall_adapters( $p ) as $slug => $adapter ) {
				$ids = $adapter->untracked_entries( self::preinstall_form_id( $p ), $before, self::BATCH );
				if ( ! $ids ) {
					continue;
				}
				foreach ( $ids as $id ) {
					$res = $adapter->delete_submission( $id );
					if ( is_wp_error( $res ) ) {
						return self::fail( $job_id, 'Step 3 (pre-install): ' . $res->get_error_message() );
					}
				}
				$wpdb->query( $wpdb->prepare( 'UPDATE ' . FSC_DB::t( 'purges' ) . ' SET deleted_preinstall = deleted_preinstall + %d, form_ids = %s WHERE id = %d', count( $ids ), self::add_form_ids( $job, array( $slug . ':pre-install' ) ), $job_id ) ); // phpcs:ignore WordPress.DB
				return true;
			}
		}

		// Step 5: optimize.
		$opt = FSC_DB::optimize( self::tables_for( $p ) );
		if ( true !== $opt ) {
			return self::fail( $job_id, 'Step 5: ' . $opt );
		}

		// Step 6: count-only summary.
		$wpdb->update(
			FSC_DB::t( 'purges' ),
			array(
				'status'      => 'done',
				'finished_at' => FSC_Util::now(),
				'size_after'  => FSC_DB::table_size( self::tables_for( $p ) ),
				'params'      => null, // Scope isn't needed once done; summary keeps counts only.
			),
			array( 'id' => $job_id )
		);
		return false;
	}

	public static function recent( $limit = 20 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . FSC_DB::t( 'purges' ) . ' ORDER BY id DESC LIMIT %d', $limit ) ); // phpcs:ignore WordPress.DB
	}
}
