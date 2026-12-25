<?php
/**
 * Formidable Forms adapter.
 *
 * Verified against Formidable 7.2 source (Dec 2026):
 * - do_action( 'frm_after_create_entry', $entry_id, $form_id, array( 'is_child' => bool ) ).
 *   Formidable sends its own emails from this hook at priority 20; we only record and queue
 *   work at priority 50, so notification emails are untouched.
 * - FrmEntry::getOne( $id, true ) returns the entry with ->metas keyed by field id.
 * - FrmField::get_all_for_form( $form_id, '', 'exclude', 'exclude' ) lists top-level fields.
 * - FrmEntry::destroy( $id ) deletes an entry and its metas and fires Formidable's delete hooks.
 *
 * Field keys: each field's Formidable "field key" (Form > field > Advanced > Field Key), e.g. "email_abc12".
 * Extra keys: "_entry_id" and "_submitted_at" (UTC, ISO 8601).
 *
 * Forms set to "Do not store entries" still work: values are snapshotted (encrypted) at submit time.
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Adapter_Formidable extends FSC_Adapter {

	public function slug() {
		return 'formidable';
	}

	public function label() {
		return 'Formidable Forms';
	}

	public function is_available() {
		return class_exists( 'FrmEntry' ) && class_exists( 'FrmField' ) && class_exists( 'FrmForm' );
	}

	public function init() {
		add_action( 'frm_after_create_entry', array( $this, 'on_create_entry' ), 50, 3 );
	}

	public function on_create_entry( $entry_id, $form_id, $args = array() ) {
		if ( ! empty( $args['is_child'] ) ) {
			return; // Repeater rows; the parent entry is what we sync.
		}
		try {
			$normalized = $this->normalize( $entry_id );
			if ( $normalized ) {
				$this->emit( $normalized );
			}
		} catch ( Throwable $e ) {
			// Never break the form submission.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Form Sync Core: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}
	}

	private function fields_for_form( $form_id ) {
		$out = array();
		foreach ( (array) FrmField::get_all_for_form( (int) $form_id, '', 'exclude', 'exclude' ) as $field ) {
			if ( FrmField::is_no_save_field( $field->type ) ) {
				continue;
			}
			$out[] = $field;
		}
		return $out;
	}

	public function normalize( $entry_id ) {
		$entry = FrmEntry::getOne( (int) $entry_id, true );
		if ( ! $entry || ! empty( $entry->is_draft ) ) {
			return null;
		}
		$fields = array();
		foreach ( $this->fields_for_form( $entry->form_id ) as $field ) {
			$raw = isset( $entry->metas[ $field->id ] ) ? $entry->metas[ $field->id ] : '';
			$fields[ $field->field_key ] = $this->to_text( $raw, $field, $entry );
		}
		$created = ! empty( $entry->created_at ) ? $entry->created_at : FSC_Util::now();
		$iso     = gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $created . ' UTC' ) );

		$fields['_entry_id']     = (string) $entry->id;
		$fields['_submitted_at'] = $iso;

		return array(
			'source'        => 'formidable',
			'form_id'       => (string) $entry->form_id,
			'submission_id' => (string) $entry->id,
			'received_at'   => $iso,
			'fields'        => $fields,
		);
	}

	private function to_text( $raw, $field, $entry ) {
		$raw = maybe_unserialize( $raw );
		if ( '' === $raw || null === $raw ) {
			return '';
		}
		$value = null;
		if ( class_exists( 'FrmEntriesHelper' ) ) {
			try {
				$value = FrmEntriesHelper::display_value(
					$raw,
					$field,
					array(
						'type'     => $field->type,
						'post_id'  => isset( $entry->post_id ) ? $entry->post_id : 0,
						'entry_id' => $entry->id,
						'html'     => false,
						'sep'      => ', ',
					)
				);
			} catch ( Throwable $e ) {
				$value = null;
			}
		}
		if ( null === $value || is_array( $value ) ) {
			$value = is_array( $raw ) ? self::flatten( $raw ) : (string) $raw;
		}
		return trim( html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES, 'UTF-8' ) );
	}

	private static function flatten( $arr ) {
		$parts = array();
		array_walk_recursive(
			$arr,
			static function ( $v ) use ( &$parts ) {
				if ( is_scalar( $v ) && '' !== (string) $v ) {
					$parts[] = (string) $v;
				}
			}
		);
		return implode( ', ', $parts );
	}

	public function forms() {
		$out = array();
		foreach ( (array) FrmForm::get_published_forms( array(), 999, 'exclude' ) as $form ) {
			$out[ (string) $form->id ] = $form->name;
		}
		return $out;
	}

	public function field_keys( $form_id ) {
		$out = array();
		foreach ( $this->fields_for_form( $form_id ) as $field ) {
			$out[ $field->field_key ] = $field->name;
		}
		$out['_entry_id']     = __( 'Entry ID', 'form-sync-core' );
		$out['_submitted_at'] = __( 'Submitted at (UTC)', 'form-sync-core' );
		return $out;
	}

	public function delete_submission( $submission_id ) {
		$id = (int) $submission_id;
		if ( ! FrmEntry::getOne( $id ) ) {
			return true; // Already gone (e.g. "Do not store entries" forms).
		}
		FrmEntry::destroy( $id );
		if ( FrmEntry::getOne( $id ) ) {
			return new WP_Error( 'fsc_frm_delete', sprintf( 'Formidable could not delete entry #%d.', $id ) );
		}
		return true;
	}

	public function tables() {
		global $wpdb;
		return array( $wpdb->prefix . 'frm_items', $wpdb->prefix . 'frm_item_metas' );
	}

	/**
	 * @param array $opts after (UTC datetime, inclusive), after_id (int), exclude_drafts (bool).
	 */
	private function untracked_where( $form_id, $before, $opts = array() ) {
		global $wpdb;
		$sql  = ' FROM ' . $wpdb->prefix . 'frm_items i WHERE i.parent_item_id = 0 AND i.created_at < %s';
		$args = array( $before );
		if ( ! empty( $opts['after'] ) ) {
			$sql   .= ' AND i.created_at >= %s';
			$args[] = $opts['after'];
		}
		if ( ! empty( $opts['after_id'] ) ) {
			$sql   .= ' AND i.id > %d';
			$args[] = (int) $opts['after_id'];
		}
		if ( ! empty( $opts['exclude_drafts'] ) ) {
			$sql .= ' AND i.is_draft = 0';
		}
		if ( null !== $form_id && '' !== $form_id ) {
			$sql   .= ' AND i.form_id = %d';
			$args[] = (int) $form_id;
		}
		$sql .= ' AND NOT EXISTS (SELECT 1 FROM ' . FSC_DB::t( 'submissions' ) . " s WHERE s.source = 'formidable' AND s.submission_id = CAST(i.id AS CHAR))";
		return array( $sql, $args );
	}

	public function untracked_entries( $form_id, $before, $limit = 0, $opts = array() ) {
		global $wpdb;
		list( $sql, $args ) = $this->untracked_where( $form_id, $before, $opts );
		$sql = 'SELECT i.id' . $sql . ' ORDER BY i.id ASC';
		if ( $limit ) {
			$sql   .= ' LIMIT %d';
			$args[] = (int) $limit;
		}
		return $wpdb->get_col( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB
	}

	public function count_untracked_entries( $form_id, $before, $opts = array() ) {
		global $wpdb;
		list( $sql, $args ) = $this->untracked_where( $form_id, $before, $opts );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*)' . $sql, $args ) ); // phpcs:ignore WordPress.DB
	}
}
