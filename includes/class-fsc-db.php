<?php
/**
 * Database tables.
 *
 * submissions: one row per form submission tracked by this plugin (with an encrypted snapshot of the
 *              normalized fields, so retries still work if the form plugin doesn't keep entries).
 * dest_status: one row per submission per destination (pending / success / failed / na).
 * log:         one row per attempt (personal data: deleted with its submission on purge).
 * purges:      count-only purge summaries, kept permanently. No personal data.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_DB {

	const DB_VERSION = '2';

	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'fsc_' . $name;
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		$sql = 'CREATE TABLE ' . self::t( 'submissions' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source varchar(40) NOT NULL,
			form_id varchar(64) NOT NULL,
			submission_id varchar(64) NOT NULL,
			received_at datetime NOT NULL,
			state varchar(10) NOT NULL DEFAULT 'pending',
			payload longtext NULL,
			email_check varchar(10) NULL,
			lock_until datetime NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY source_sub (source,submission_id),
			KEY form_state (source,form_id,state),
			KEY received_at (received_at)
		) $c;

		CREATE TABLE " . self::t( 'dest_status' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			sub_id bigint(20) unsigned NOT NULL,
			destination varchar(40) NOT NULL,
			position smallint(5) unsigned NOT NULL DEFAULT 0,
			status varchar(10) NOT NULL DEFAULT 'pending',
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			next_attempt_at datetime NULL,
			last_error varchar(255) NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY sub_dest (sub_id,destination),
			KEY status_next (status,next_attempt_at)
		) $c;

		CREATE TABLE " . self::t( 'log' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			sub_id bigint(20) unsigned NOT NULL,
			destination varchar(40) NOT NULL,
			attempt smallint(5) unsigned NOT NULL,
			created_at datetime NOT NULL,
			result varchar(10) NOT NULL,
			http_code smallint(5) unsigned NOT NULL DEFAULT 0,
			message varchar(255) NULL,
			PRIMARY KEY  (id),
			KEY sub_id (sub_id)
		) $c;

		CREATE TABLE " . self::t( 'purges' ) . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			finished_at datetime NULL,
			status varchar(12) NOT NULL DEFAULT 'running',
			failed_step varchar(80) NULL,
			params text NULL,
			total_to_delete int(10) unsigned NOT NULL DEFAULT 0,
			deleted int(10) unsigned NOT NULL DEFAULT 0,
			deleted_preinstall int(10) unsigned NOT NULL DEFAULT 0,
			kept_pending int(10) unsigned NOT NULL DEFAULT 0,
			kept_failed int(10) unsigned NOT NULL DEFAULT 0,
			form_ids text NULL,
			size_before bigint(20) unsigned NULL,
			size_after bigint(20) unsigned NULL,
			PRIMARY KEY  (id)
		) $c;";

		dbDelta( $sql );
		update_option( 'fsc_db_version', self::DB_VERSION, false );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'fsc_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Total data + index size of the given tables, in bytes. Null if not available (e.g. non-MySQL).
	 */
	public static function table_size( $tables ) {
		global $wpdb;
		if ( empty( $tables ) ) {
			return null;
		}
		$placeholders = implode( ',', array_fill( 0, count( $tables ), '%s' ) );
		$args         = array_merge( array( DB_NAME ), $tables );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$size = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name IN ($placeholders)", $args ) );
		return null === $size ? null : (int) $size;
	}

	/**
	 * Run OPTIMIZE TABLE on each table. Returns true or an error string.
	 */
	public static function optimize( $tables ) {
		global $wpdb;
		foreach ( $tables as $table ) {
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				return 'Invalid table name.';
			}
			$r = $wpdb->query( "OPTIMIZE TABLE `$table`" ); // phpcs:ignore WordPress.DB
			if ( false === $r ) {
				return 'OPTIMIZE TABLE failed for ' . $table . ': ' . $wpdb->last_error;
			}
		}
		return true;
	}

	public static function core_tables() {
		return array( self::t( 'submissions' ), self::t( 'dest_status' ), self::t( 'log' ) );
	}
}
