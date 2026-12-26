<?php
/**
 * Base class for source adapters. An adapter listens to one form plugin's submit hook,
 * reads the values and hands a normalized submission to the core. No destination logic here.
 *
 * Normalized submission:
 * array(
 *   'source'        => 'formidable',
 *   'form_id'       => '123',
 *   'submission_id' => '456',
 *   'received_at'   => '2026-12-12T10:00:00Z',
 *   'fields'        => array( 'email' => 'person@example.com', ... ),
 * )
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

abstract class FSC_Adapter {

	abstract public function slug();

	abstract public function label();

	abstract public function is_available();

	/** Register the form plugin's hooks. */
	abstract public function init();

	/** Whether the form plugin keeps its entries, so older ones can be sent. */
	public function stores_entries() {
		return true;
	}

	/** Look for new or changed forms. Called when the Forms screen is opened. */
	public function refresh() {}

	/** @return array form_id => form name */
	abstract public function forms();

	/** @return array normalized_field_key => human label */
	abstract public function field_keys( $form_id );

	/**
	 * Delete one submission with the form plugin's own delete routine.
	 *
	 * @return true|WP_Error True if deleted or already gone.
	 */
	abstract public function delete_submission( $submission_id );

	/** Table names holding this plugin's entries (for OPTIMIZE TABLE and size reports). */
	abstract public function tables();

	/**
	 * IDs of entries this plugin never tracked, created before $before (UTC datetime).
	 *
	 * @param string|null $form_id Limit to one form, or null for all.
	 * @param string      $before  UTC datetime.
	 * @param int         $limit   Max rows (0 = no limit).
	 * @param array       $opts    Optional: after (UTC datetime), after_id (int), exclude_drafts (bool).
	 * @return string[]
	 */
	abstract public function untracked_entries( $form_id, $before, $limit = 0, $opts = array() );

	abstract public function count_untracked_entries( $form_id, $before, $opts = array() );

	/**
	 * Read one stored entry as a normalized submission (used to send older entries).
	 *
	 * @return array|null
	 */
	abstract public function normalize( $submission_id );

	/** Hand a normalized submission to the core. */
	protected function emit( $normalized ) {
		FSC_Plugin::instance()->receive( $normalized );
	}
}
