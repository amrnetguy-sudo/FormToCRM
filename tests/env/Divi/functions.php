<?php
function fake_divi_layout( $type, $id ) {
	if ( ! $id ) {
		return;
	}
	do_action( 'et_theme_builder_after_layout_opening_wrappers', $type, $id );
	echo do_shortcode( do_blocks( get_post( $id )->post_content ) );
	do_action( 'et_theme_builder_before_layout_closing_wrappers', $type, $id );
}

function et_theme_builder_get_template_layouts() {
	$out = array();
	foreach ( get_option( 'fake_divi_layouts', array() ) as $area => $id ) {
		$out[ "et_{$area}_layout" ] = array( 'id' => $id, 'enabled' => true, 'override' => true );
	}
	return $out;
}

// Divi's parser puts an id and an order number on every block, and swaps global layouts for the library item.
class Fake_Divi_Parser extends WP_Block_Parser {
	public static $n = 0;
	public function parse( $document ) {
		$document = preg_replace_callback(
			'/<!-- wp:divi\/global-layout \{"globalModule":"(\d+)"\} \/-->/',
			function ( $m ) {
				return get_post( $m[1] )->post_content;
			},
			$document
		);
		$blocks   = parent::parse( $document );
		return $this->number( $blocks );
	}
	private function number( $blocks ) {
		foreach ( $blocks as $i => $b ) {
			if ( 'divi/contact-form' === $b['blockName'] ) {
				$blocks[ $i ]['orderIndex'] = self::$n;
				$blocks[ $i ]['id']         = 'divi/contact-form-' . self::$n++;
			}
			$blocks[ $i ]['innerBlocks'] = $this->number( $b['innerBlocks'] );
		}
		return $blocks;
	}
}
add_filter( 'block_parser_class', function () {
	return 'Fake_Divi_Parser';
} );

add_action( 'init', function () {
	register_block_type( 'divi/section', array( 'render_callback' => function ( $a, $content ) {
		return $content;
	} ) );
	register_block_type( 'divi/contact-field', array( 'render_callback' => '__return_empty_string' ) );
	register_block_type( 'divi/contact-form', array( 'render_callback' => 'fake_divi_form' ) );
	add_shortcode( 'et_pb_contact_form', 'fake_divi4_form' );
} );

function fake_divi_form( $attrs, $content, $block ) {
	static $n = -1;
	$n++; // The tests pick a form by its place on the page.
	$b  = $block->parsed_block;
	$id = $attrs['module']['advanced']['uniqueId']['desktop']['value'] ?? md5( $b['id'] );
	if ( isset( $_POST['submit_n'] ) && in_array( (string) $n, explode( ',', $_POST['submit_n'] ), true ) ) {
		$fields = array();
		$error  = ! empty( $_POST['bad_captcha'] );
		foreach ( $b['innerBlocks'] as $f ) {
			$key = strtolower( $f['attrs']['fieldItem']['advanced']['id']['desktop']['value'] );
			if ( ! isset( $_POST['f'][ $key ] ) ) {
				continue; // Hidden by a condition.
			}
			$fields[ $key ] = array( 'id' => $key, 'label' => 'x', 'value' => sanitize_textarea_field( wp_unslash( $_POST['f'][ $key ] ) ) );
		}
		do_action( 'et_pb_contact_form_submit', $fields, $error, array( 'contact_form_unique_id' => $id, 'contact_form_number' => $b['orderIndex'], 'module_slug' => 'divi/contact-form', 'post_id' => get_queried_object_id() ) );
	}
	return '<form data-n="' . $b['orderIndex'] . '"></form>';
}

function fake_divi4_form( $atts ) {
	static $n = -1;
	$n++;
	if ( isset( $_POST['submit4_n'] ) && (int) $_POST['submit4_n'] === $n ) {
		$fields = array();
		foreach ( $_POST['f'] as $k => $v ) {
			$fields[ $k ] = array( 'value' => $v, 'label' => 'x' ); // Divi 4 passes slashed values.
		}
		do_action( 'et_pb_contact_form_submit', $fields, false, array( 'contact_form_unique_id' => $atts['_unique_id'] ?? '', 'contact_form_number' => $n, 'module_slug' => 'et_pb_contact_form', 'post_id' => get_the_ID() ) );
	}
	return '<form></form>';
}
