<?php
/**
 * Divi adapter: Divi's own Contact Form module (Divi 5 blocks and Divi 4 shortcodes).
 *
 * Verified against Divi 5.21.0 source (Dec 2026):
 * - do_action( 'et_pb_contact_form_submit', $fields, $has_error, $info ), since Divi 4.13.1.
 *   $fields: field id => array( 'value', 'label', ... ). $info: contact_form_unique_id, contact_form_number,
 *   module_slug ("divi/contact-form" or "et_pb_contact_form"), post_id. It fires after Divi's captcha, spam and
 *   required-field checks; $has_error is true when any of them failed. We only record and queue work.
 * - Divi 4 passes slashed values, Divi 5 unslashed ones.
 * - et_theme_builder_after_layout_opening_wrappers / ..._before_layout_closing_wrappers ( $type, $layout_id )
 *   surround each Theme Builder layout; et_theme_builder_(before|after)_render_post_content surround the page's
 *   own content inside a body layout.
 *
 * Divi keeps neither entries nor a list of forms, so:
 * - there are no older entries to send and nothing of Divi's to purge;
 * - forms are found by reading page, Theme Builder and global library content. Each gets a permanent ID
 *   ("p<post id>-<n>") kept in the option fsc_divi_forms, because Divi's own fallback ID changes when forms are
 *   moved, and many saved forms have no uniqueId. After an edit a form is recognised by its uniqueId, or by its fields.
 *
 * Field keys: each field's "Field ID" in Divi, in lower case. Extra key: "_submitted_at" (UTC, ISO 8601).
 *
 * @package FormSyncCore
 */

defined( 'ABSPATH' ) || exit;

class FSC_Adapter_Divi extends FSC_Adapter {

	const OPTION   = 'fsc_divi_forms';
	const STATUSES = array( 'publish', 'private', 'draft', 'pending', 'future' );

	/** Post IDs of the layouts being rendered, innermost last (0 = the page's own content). */
	private $layouts = array();

	/** The Divi 5 contact form being rendered: unique, keys, order. */
	private $current = null;

	/** Contact forms rendered so far in this request: layout => list of block ids. */
	private $rendered = array();

	/** Submissions already handled in this request (content can be rendered twice). */
	private $handled = array();

	public function slug() {
		return 'divi';
	}

	public function label() {
		return 'Divi';
	}

	/** Divi is a theme, so its code isn't loaded yet when adapters are registered: look at what is active. */
	public function is_available() {
		if ( in_array( get_template(), array( 'Divi', 'Extra' ), true ) ) {
			return true;
		}
		if ( in_array( 'divi-builder/divi-builder.php', (array) get_option( 'active_plugins', array() ), true ) ) {
			return true;
		}
		if ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins', array() )['divi-builder/divi-builder.php'] ) ) {
			return true;
		}
		return in_array( wp_get_theme( get_template() )->get( 'Name' ), array( 'Divi', 'Extra' ), true ); // Renamed theme folder.
	}

	public function stores_entries() {
		return false;
	}

	public function init() {
		add_action( 'et_pb_contact_form_submit', array( $this, 'on_submit' ), 50, 3 );
		add_action( 'save_post', array( $this, 'on_save_post' ), 50, 2 );

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			add_filter( 'render_block_data', array( $this, 'on_render_block' ), 5 );
			add_action( 'et_theme_builder_after_layout_opening_wrappers', array( $this, 'on_layout_open' ), 10, 2 );
			add_action( 'et_theme_builder_before_layout_closing_wrappers', array( $this, 'on_layout_close' ), 10, 0 );
			add_action( 'et_theme_builder_before_render_post_content', array( $this, 'on_layout_open' ), 10, 0 );
			add_action( 'et_theme_builder_after_render_post_content', array( $this, 'on_layout_close' ), 10, 0 );
		}
	}

	/* ---------------- Knowing which form is being submitted ---------------- */

	public function on_layout_open( $type = '', $layout_id = 0 ) {
		$this->layouts[] = (int) $layout_id;
	}

	public function on_layout_close() {
		array_pop( $this->layouts );
	}

	public function on_render_block( $block ) {
		if ( isset( $block['blockName'] ) && 'divi/contact-form' === $block['blockName'] ) {
			$layout = $this->layouts ? end( $this->layouts ) : 0;
			$id     = isset( $block['id'] ) ? (string) $block['id'] : '';
			if ( ! isset( $this->rendered[ $layout ] ) ) {
				$this->rendered[ $layout ] = array();
			}
			$order = array_search( $id, $this->rendered[ $layout ], true );
			if ( false === $order ) {
				$order                       = count( $this->rendered[ $layout ] );
				$this->rendered[ $layout ][] = $id;
			}
			$form          = self::form_from_block( $block );
			$this->current = array(
				'unique' => $form['unique'],
				'keys'   => array_keys( $form['fields'] ),
				'order'  => $order,
			);
		}
		return $block;
	}

	public function on_submit( $fields, $has_error = false, $info = array() ) {
		if ( $has_error || ! is_array( $fields ) || ! $fields ) {
			return;
		}
		try {
			if ( ! $this->has_connected_form() ) {
				return;
			}
			$normalized = $this->normalize_submit( $fields, (array) $info );
			if ( ! $normalized ) {
				return;
			}
			$key = md5( $normalized['form_id'] . wp_json_encode( $normalized['fields'] ) );
			if ( isset( $this->handled[ $key ] ) ) {
				return;
			}
			$this->handled[ $key ] = true;

			$normalized['fields']['_submitted_at'] = $normalized['received_at'];
			$this->emit( $normalized );
		} catch ( Throwable $e ) {
			// Never break the form submission.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'Form Sync Core: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}
	}

	private function has_connected_form() {
		foreach ( FSC_Settings::forms() as $key => $cfg ) {
			if ( 0 === strpos( $key, 'divi:' ) && ! empty( $cfg['chain'] ) ) {
				return true;
			}
		}
		return false;
	}

	private function normalize_submit( $fields, $info ) {
		$is_d5  = isset( $info['module_slug'] ) && 'divi/contact-form' === $info['module_slug'];
		$values = array();
		foreach ( $fields as $id => $field ) {
			$value = is_array( $field ) && isset( $field['value'] ) ? $field['value'] : '';
			$value = is_array( $value ) ? implode( ', ', array_filter( $value, 'is_scalar' ) ) : (string) $value;

			$values[ strtolower( (string) $id ) ] = trim( $is_d5 ? $value : wp_unslash( $value ) );
		}

		$form_id = $this->find_form( array_map( 'strval', array_keys( $values ) ), $info, $is_d5 );
		if ( '' === $form_id ) {
			return null;
		}
		$out = array();
		foreach ( array_keys( self::registry()[ $form_id ]['fields'] ) as $key ) {
			$out[ $key ] = ''; // Fields hidden by a condition aren't submitted.
		}
		return array(
			'source'        => 'divi',
			'form_id'       => $form_id,
			'submission_id' => wp_generate_uuid4(),
			'received_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'fields'        => $values + $out,
		);
	}

	/** The registered form that was submitted, or ''. */
	private function find_form( $keys, $info, $is_d5 ) {
		$cur = $is_d5 && $this->current ? $this->current : array(
			'unique' => isset( $info['contact_form_unique_id'] ) ? (string) $info['contact_form_unique_id'] : '',
			'keys'   => $keys,
			'order'  => isset( $info['contact_form_number'] ) ? (int) $info['contact_form_number'] : 0,
		);

		// Where it can come from, most likely first.
		$posts = array();
		$page  = isset( $info['post_id'] ) ? (int) $info['post_id'] : 0;
		foreach ( array_reverse( $this->layouts ) as $layout ) {
			$posts[] = $layout ? $layout : $page;
		}
		$posts[] = $page;
		$posts   = array_merge( $posts, self::template_layouts() );
		for ( $i = 0; $i < count( $posts ) && $i < 50; $i++ ) { // phpcs:ignore Generic.CodeAnalysis.ForLoopWithTestFunctionCall -- the list grows.
			$posts = array_values( array_unique( array_filter( array_merge( $posts, self::referenced_layouts( $posts[ $i ] ) ) ) ) );
			if ( ! isset( $posts[ $i ] ) ) {
				break;
			}
		}
		foreach ( $posts as $post_id ) {
			$this->sync_post( $post_id, true );
		}

		$reg  = self::registry();
		$best = '';
		$top  = null;
		foreach ( $reg as $id => $form ) {
			$rank = array_search( $form['post'], $posts, true );
			if ( false === $rank || ! empty( $form['gone'] ) ) {
				continue;
			}
			$score = self::similarity( $cur, $form, ! $is_d5 );
			if ( $score < 0.5 ) {
				continue;
			}
			$sort = array( $score, -$rank, -abs( $form['order'] - $cur['order'] ) );
			if ( null === $top || $sort > $top ) {
				$top  = $sort;
				$best = $id;
			}
		}
		if ( '' !== $best ) {
			return (string) $best;
		}

		// Shown some other way (widget, canvas, shortcode in a template): accept it only if exactly one form fits.
		$fits = array();
		foreach ( $reg as $id => $form ) {
			if ( empty( $form['gone'] ) && self::similarity( $cur, $form, false ) >= 1 ) {
				$fits[] = (string) $id;
			}
		}
		return 1 === count( $fits ) ? $fits[0] : '';
	}

	/** 2 = same uniqueId, 1 = same fields, otherwise the share of fields in common. */
	private static function similarity( $cur, $form, $cur_is_partial ) {
		if ( '' !== $cur['unique'] && $cur['unique'] === $form['unique'] ) {
			return 2;
		}
		$have = array_map( 'strval', array_keys( $form['fields'] ) );
		if ( ! $cur['keys'] || ! $have ) {
			return 0;
		}
		$common = count( array_intersect( $cur['keys'], $have ) );
		return $common / ( $cur_is_partial ? count( $cur['keys'] ) : max( count( $cur['keys'] ), count( $have ) ) );
	}

	private static function template_layouts() {
		$out = array();
		if ( function_exists( 'et_theme_builder_get_template_layouts' ) ) {
			foreach ( (array) et_theme_builder_get_template_layouts() as $layout ) {
				if ( is_array( $layout ) && ! empty( $layout['id'] ) ) {
					$out[] = (int) $layout['id'];
				}
			}
		}
		return $out;
	}

	/** Library items a post shows through Divi's global modules. */
	private static function referenced_layouts( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! preg_match_all( '/(?:"globalModule":"?|global_module=")(\d+)/', $post->post_content, $m ) ) {
			return array();
		}
		return array_map( 'intval', $m[1] );
	}

	/* ---------------- The list of forms ---------------- */

	private static function registry() {
		$reg = get_option( self::OPTION, array() );
		return is_array( $reg ) ? $reg : array();
	}

	public function on_save_post( $post_id, $post ) {
		if ( 'revision' === $post->post_type || 'auto-draft' === $post->post_status || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		$this->sync_post( $post_id );
	}

	/** Find every contact form on the site. Runs when the Forms screen is opened. */
	public function refresh() {
		global $wpdb;
		$in  = "'" . implode( "','", self::STATUSES ) . "'";
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_status IN ($in) AND post_type <> 'revision' AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID", // phpcs:ignore WordPress.DB
				'%' . $wpdb->esc_like( 'wp:divi/contact-form ' ) . '%',
				'%' . $wpdb->esc_like( '[et_pb_contact_form ' ) . '%'
			)
		);
		foreach ( array_unique( array_merge( array_map( 'intval', $ids ), wp_list_pluck( self::registry(), 'post' ) ) ) as $id ) {
			$this->sync_post( $id );
		}
	}

	/**
	 * Bring the list up to date with one post's content.
	 *
	 * @param int  $post_id Post.
	 * @param bool $shown   The post is on the page being submitted, so its forms count wherever they are stored.
	 */
	private function sync_post( $post_id, $shown = false ) {
		$reg = self::registry();
		$old = array();
		$max = 0;
		foreach ( $reg as $id => $form ) {
			if ( (int) $form['post'] === (int) $post_id ) {
				$old[ $id ] = $form;
				$max        = max( $max, (int) substr( strrchr( $id, '-' ), 1 ) );
			}
		}
		$post  = get_post( $post_id );
		$found = array();
		if ( $post && in_array( $post->post_status, self::STATUSES, true ) && ( $shown || $old || self::is_place_for_forms( $post ) ) ) {
			$found = self::parse_forms( $post->post_content );
		}
		if ( ! $found && ! $old ) {
			return;
		}

		// Pair the forms found with the ones we know, best match first.
		$pairs = array();
		foreach ( $found as $n => $form ) {
			$cur = array(
				'unique' => $form['unique'],
				'keys'   => array_map( 'strval', array_keys( $form['fields'] ) ),
			);
			foreach ( $old as $id => $known ) {
				$score = self::similarity( $cur, $known, false );
				if ( $score >= 0.5 ) {
					$pairs[] = array( $score, empty( $known['gone'] ) ? 1 : 0, $form['label'] === $known['label'] ? 1 : 0, -abs( $n - $known['order'] ), $n, $id );
				}
			}
		}
		rsort( $pairs );
		$new  = $reg;
		$used = array();
		foreach ( $pairs as $pair ) {
			list( , , , , $n, $id ) = $pair;
			if ( isset( $found[ $n ] ) && ! isset( $used[ $id ] ) ) {
				$new[ $id ]  = $found[ $n ];
				$used[ $id ] = true;
				unset( $found[ $n ] );
			}
		}
		foreach ( $found as $form ) {
			$id          = 'p' . (int) $post_id . '-' . ( ++$max );
			$new[ $id ]  = $form;
			$used[ $id ] = true;
		}
		foreach ( array_keys( $used ) as $id ) {
			$new[ $id ]['post'] = (int) $post_id;
		}
		foreach ( array_diff_key( $old, $used ) as $id => $form ) {
			$new[ $id ]['gone'] = true; // Kept, so its settings and name survive if the form comes back.
		}
		if ( $new !== $reg ) {
			update_option( self::OPTION, $new, false );
		}
	}

	/** Library items are only templates to copy from, unless they are global. */
	private static function is_place_for_forms( $post ) {
		return 'et_pb_layout' !== $post->post_type || ( taxonomy_exists( 'scope' ) && has_term( 'global', 'scope', $post ) );
	}

	/** All contact forms stored in a post's content, in order. */
	private static function parse_forms( $content ) {
		$out = array();
		if ( false !== strpos( $content, 'wp:divi/contact-form ' ) ) {
			// WordPress's own parser: Divi's changes the numbering of the page being rendered.
			$parser = new WP_Block_Parser();
			self::collect_blocks( $parser->parse( $content ), $out );
		}
		if ( false !== strpos( $content, '[et_pb_contact_form ' ) && preg_match_all( '/\[et_pb_contact_form (.*?)\](.*?)\[\/et_pb_contact_form\]/s', $content, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $match ) {
				$form = self::form_from_shortcode( $match[1], $match[2] );
				if ( $form ) {
					$out[] = $form;
				}
			}
		}
		foreach ( $out as $n => $form ) {
			$out[ $n ]['order'] = $n;
		}
		return $out;
	}

	private static function collect_blocks( $blocks, &$out ) {
		foreach ( $blocks as $block ) {
			$block = (array) $block;
			if ( 'divi/contact-form' === $block['blockName'] ) {
				$out[] = self::form_from_block( $block );
			} elseif ( 'divi/global-layout' !== $block['blockName'] && ! empty( $block['innerBlocks'] ) ) {
				self::collect_blocks( $block['innerBlocks'], $out ); // A global layout's forms belong to the library item.
			}
		}
	}

	private static function dig( $data, $path ) {
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $data ) || ! isset( $data[ $key ] ) ) {
				return '';
			}
			$data = $data[ $key ];
		}
		return is_scalar( $data ) ? (string) $data : '';
	}

	/** Plain text for a label; '' for Divi's dynamic content placeholders. */
	private static function text( $value ) {
		return false !== strpos( $value, '$variable(' ) || 0 === strpos( $value, '@ET-DC@' ) ? '' : trim( html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' ) );
	}

	private static function form_from_block( $block ) {
		$attrs = isset( $block['attrs'] ) ? (array) $block['attrs'] : array();
		$title = self::text( self::dig( $attrs, 'title.innerContent.desktop.value' ) );
		$form  = array(
			'unique' => self::dig( $attrs, 'module.advanced.uniqueId.desktop.value' ),
			'label'  => '' !== $title ? $title : self::text( self::dig( $attrs, 'module.meta.adminLabel.desktop.value' ) ),
			'fields' => array(),
		);
		self::collect_fields( isset( $block['innerBlocks'] ) ? (array) $block['innerBlocks'] : array(), $form['fields'] );
		return $form;
	}

	private static function collect_fields( $blocks, &$fields ) {
		foreach ( $blocks as $block ) {
			$block = (array) $block;
			if ( 'divi/contact-field' === $block['blockName'] ) {
				$attrs = (array) $block['attrs'];
				$key   = strtolower( self::dig( $attrs, 'fieldItem.advanced.id.desktop.value' ) );
				$label = self::text( self::dig( $attrs, 'fieldItem.innerContent.desktop.value' ) );
				if ( '' !== $key ) {
					$fields[ $key ] = '' !== $label ? $label : $key;
				}
			}
		}
	}

	private static function form_from_shortcode( $atts, $inner ) {
		$atts   = (array) shortcode_parse_atts( $atts );
		$global = 0;
		foreach ( array( 'global_module', 'global_parent' ) as $key ) {
			$global = ! empty( $atts[ $key ] ) ? (int) $atts[ $key ] : $global;
		}
		if ( $global && 'publish' === get_post_status( $global ) ) {
			return null; // A copy of a global module: the library item is the real one.
		}
		$title = isset( $atts['title'] ) ? self::shortcode_text( $atts['title'] ) : '';
		$form  = array(
			'unique' => isset( $atts['_unique_id'] ) ? (string) $atts['_unique_id'] : '',
			'label'  => '' !== $title ? $title : self::shortcode_text( isset( $atts['admin_label'] ) ? $atts['admin_label'] : '' ),
			'fields' => array(),
		);
		if ( preg_match_all( '/\[et_pb_contact_field (.*?)\]/s', $inner, $m ) ) {
			foreach ( $m[1] as $field_atts ) {
				$field = (array) shortcode_parse_atts( $field_atts );
				$key   = isset( $field['field_id'] ) ? strtolower( (string) $field['field_id'] ) : '';
				if ( '' !== $key ) {
					$label                  = self::shortcode_text( isset( $field['field_title'] ) ? $field['field_title'] : '' );
					$form['fields'][ $key ] = '' !== $label ? $label : $key;
				}
			}
		}
		if ( ! $form['fields'] ) { // Divi 4 shows these three when a form has no fields of its own.
			$form['fields'] = array(
				'name'    => __( 'Name', 'form-sync-core' ),
				'email'   => __( 'Email Address', 'form-sync-core' ),
				'message' => __( 'Message', 'form-sync-core' ),
			);
		}
		return $form;
	}

	/** Divi 4 writes quotes and brackets in attributes as %22, %91 and %93. */
	private static function shortcode_text( $value ) {
		return self::text( str_replace( array( '%22', '%91', '%93', '%92' ), array( '"', '[', ']', '\\' ), (string) $value ) );
	}

	/* ---------------- Adapter interface ---------------- */

	public function forms() {
		$out   = array();
		$count = array();
		$types = array(
			'et_header_layout' => __( 'Theme Builder header', 'form-sync-core' ),
			'et_body_layout'   => __( 'Theme Builder body', 'form-sync-core' ),
			'et_footer_layout' => __( 'Theme Builder footer', 'form-sync-core' ),
			'et_pb_layout'     => __( 'Divi Library', 'form-sync-core' ),
		);
		$cfg   = FSC_Settings::forms();
		foreach ( self::registry() as $id => $form ) {
			$gone = ! empty( $form['gone'] );
			if ( $gone && empty( $cfg[ 'divi:' . $id ] ) ) {
				continue;
			}
			$post  = get_post( $form['post'] );
			$title = $post ? html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES, 'UTF-8' ) : '';
			$where = '' !== $title ? $title : '#' . $form['post'];
			if ( $post && isset( $types[ $post->post_type ] ) ) {
				$where = $types[ $post->post_type ] . ( '' !== $title ? ': ' . $title : '' );
			}
			if ( $gone ) {
				$where .= ', ' . __( 'no longer on the page', 'form-sync-core' );
			} elseif ( $post && 'publish' !== $post->post_status && 'private' !== $post->post_status ) {
				$where .= ', ' . __( 'not published', 'form-sync-core' );
			}
			$name           = ( '' !== $form['label'] ? $form['label'] : __( 'Contact form', 'form-sync-core' ) ) . ' (' . $where . ')';
			$count[ $name ] = isset( $count[ $name ] ) ? $count[ $name ] + 1 : 1;
			$out[ $id ]     = $count[ $name ] > 1 ? $name . ' ' . $count[ $name ] : $name;
		}
		return $out;
	}

	public function field_keys( $form_id ) {
		$reg = self::registry();
		$out = isset( $reg[ $form_id ] ) ? $reg[ $form_id ]['fields'] : array();

		$out['_submitted_at'] = __( 'Submitted at (UTC)', 'form-sync-core' );
		return $out;
	}

	/** Divi stores nothing, so there is nothing to delete, measure, find or read back. */
	public function delete_submission( $submission_id ) {
		return true;
	}

	public function tables() {
		return array();
	}

	public function untracked_entries( $form_id, $before, $limit = 0, $opts = array() ) {
		return array();
	}

	public function count_untracked_entries( $form_id, $before, $opts = array() ) {
		return 0;
	}

	public function normalize( $submission_id ) {
		return null;
	}
}
