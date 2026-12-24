<?php
// The wysiwyg field: a string attribute that holds HTML as core's classic editor stores it, without <p>.

declare(strict_types=1);

namespace EasyFields\Wysiwyg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT = 'easy-fields-wysiwyg';

/** @param array<string,array> $types */
function register_type( $types ): array {
	$types            = is_array( $types ) ? $types : array();
	$types['wysiwyg'] = array(
		'attribute_type' => 'string',
		'options'        => array( 'tabs', 'toolbar', 'media_upload' ),
		'options_schema' => array(
			'tabs'         => array( 'type' => 'string', 'enum' => array( 'all', 'visual', 'text' ) ),
			'toolbar'      => array( 'type' => array( 'string', 'array' ) ),
			'media_upload' => array( 'type' => 'boolean' ),
		),
		'script'         => SCRIPT,
		'check'          => __NAMESPACE__ . '\\check',
		'sanitize'       => __NAMESPACE__ . '\\sanitize',
		'get'            => __NAMESPACE__ . '\\get',
	);
	return $types;
}

/**
 * @param array<string,mixed> $options
 * @return list<string>
 */
function check( array $options ): array {
	$problems = array();
	if ( array_key_exists( 'tabs', $options ) && ! in_array( $options['tabs'], array( 'all', 'visual', 'text' ), true ) ) {
		$problems[] = '"tabs" must be "all", "visual" or "text"';
	}
	$bar = $options['toolbar'] ?? null;
	$button = is_bool( $bar ) || ( is_array( $bar ) && array() !== $bar && ! array_is_list( $bar ) );
	if ( array_key_exists( 'toolbar', $options ) && ! $button ) {
		// A name with a comma or space would smuggle in a second button.
		$names = is_array( $bar ) && array() !== $bar && array_is_list( $bar ) && array() === array_filter( $bar, static fn( $name ) => ! is_string( $name ) || 1 !== preg_match( '/^[a-z0-9_]+$/D', $name ) );
		if ( ! $names && ! in_array( $bar, array( 'full', 'basic' ), true ) ) {
			$problems[] = '"toolbar" must be "full", "basic" or a list of button names';
		}
	}
	if ( array_key_exists( 'media_upload', $options ) && ! is_bool( $options['media_upload'] ) ) {
		$problems[] = '"media_upload" must be true or false';
	}
	return $problems;
}

/**
 * Reading goes through get(), which cleans again for every visitor.
 *
 * @param array<string,mixed> $options
 */
function sanitize( $value, array $options = array() ): string {
	if ( ! is_string( $value ) ) {
		return '';
	}
	return function_exists( 'current_user_can' ) && current_user_can( 'unfiltered_html' ) ? $value : wp_kses_post( $value );
}

function formatted( string $html ): string {
	if ( '' === $html ) {
		return '';
	}
	$embed = $GLOBALS['wp_embed'] ?? null;
	if ( $embed instanceof \WP_Embed ) {
		$html = $embed->autoembed( $embed->run_shortcode( $html ) );
	}
	$html = wp_filter_content_tags( shortcode_unautop( wpautop( wptexturize( $html ) ) ), 'easy_fields_the_content' );
	$html = convert_smilies( do_shortcode( capital_P_dangit( $html ) ) );
	return str_replace( ']]>', ']]&gt;', $html );
}

// $args['html'] true gives the HTML as the_content() would, otherwise the cleaned stored HTML.
/**
 * @param array<string,mixed> $options
 * @param array<string,mixed> $args
 */
function get( $value, array $options = array(), array $args = array() ): string {
	// Cleaned on every read, so a value that an admin stored unfiltered never reaches a visitor raw.
	$html = is_string( $value ) ? wp_kses_post( $value ) : '';
	return true === ( $args['html'] ?? false ) ? formatted( $html ) : $html;
}

function register_script(): void {
	$asset = easy_fields_asset( dirname( EASY_FIELDS_FILE ) . '/build/wysiwyg.js' );
	wp_register_script( SCRIPT, plugins_url( 'build/wysiwyg.js', EASY_FIELDS_FILE ), array_merge( array( 'unleashwp-fields' ), $asset['dependencies'] ), $asset['version'], true );
	wp_set_script_translations( SCRIPT, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
	// The previews run HTML in the editor's origin, so without unfiltered_html they show it cleaned.
	$data = array( 'unfiltered' => current_user_can( 'unfiltered_html' ) );
	wp_add_inline_script( SCRIPT, 'window.unleashwp = window.unleashwp || {}; window.unleashwp.wysiwyg = ' . wp_json_encode( $data ) . ';', 'before' );
}

// Core's classic editor, as the Classic block loads it. The editor screens may not have it.
function editor_assets(): void {
	if ( ! wp_script_is( SCRIPT, 'enqueued' ) || ! function_exists( 'wp_enqueue_editor' ) ) {
		return;
	}
	if ( ! function_exists( '\\UnleashWP\\Fields\\editor_needs' ) || \UnleashWP\Fields\editor_needs( array( 'wysiwyg' ) ) ) {
		wp_enqueue_editor();
		$button = ! function_exists( '\\UnleashWP\\Fields\\editor_needs' ) || \UnleashWP\Fields\editor_needs( array( 'wysiwyg' ), '\\UnleashWP\\Fields\\wants_editor_media' );
		if ( $button && function_exists( 'wp_enqueue_media' ) && current_user_can( 'upload_files' ) ) {
			function_exists( '\\UnleashWP\\Fields\\enqueue_media_library' ) ? \UnleashWP\Fields\enqueue_media_library() : wp_enqueue_media();
		}
	}
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'unleashwp_fields_types', __NAMESPACE__ . '\\register_type', 1 );
	add_action( 'init', __NAMESPACE__ . '\\register_script' );
	add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\editor_assets', 101 );
}
