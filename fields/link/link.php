<?php
// The link field: core's LinkControl, as in the Button block. A string attribute holds the URL, an object attribute LinkControl's value (url, title, opensInNewTab).

declare(strict_types=1);

namespace EasyFields\Link;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT = 'easy-fields-link';

/** @param array<string,array> $types */
function register_type( $types ): array {
	$types         = is_array( $types ) ? $types : array();
	$types['link'] = array(
		'attribute_type'  => 'string',
		'attribute_types' => array( 'object' ),
		// with_title keeps the text and new tab beside the URL. appearance: 'inline' (default) or 'button'.
		'options'         => array( 'with_title', 'appearance' ),
		'script'          => SCRIPT,
		'sanitize'        => __NAMESPACE__ . '\\sanitize',
		'get'             => __NAMESPACE__ . '\\get',
		'options_schema'  => array(
			'with_title' => array( 'type' => 'boolean' ),
			'appearance' => array(
				'type' => 'string',
				'enum' => array( 'inline', 'button' ),
			),
		),
	);
	return $types;
}

function url( $value ): string {
	$target = easy_fields_link_target( $value );
	return '' === $target || ! function_exists( 'esc_url_raw' ) ? $target : esc_url_raw( $target );
}

/** @return string|array{url:string,title:string,opensInNewTab:bool} */
function sanitize( $value ) {
	$value = apply_filters( 'easy_fields_stored_value', $value, 'link' );
	if ( ! is_array( $value ) || array_is_list( $value ) ) {
		return url( $value );
	}
	return array(
		'url'           => url( $value['url'] ?? null ),
		'title'         => is_string( $value['title'] ?? null ) ? title( $value['title'] ) : '',
		'opensInNewTab' => true === ( $value['opensInNewTab'] ?? false ),
	);
}

// Control characters go first, because core would keep "<\vscript>", which the removal after it would turn into a tag.
function title( string $text ): string {
	return sanitize_text_field( preg_replace( '/[\x{00}-\x{1F}\x{7F}-\x{9F}]/u', ' ', $text ) ?? '' );
}

/**
 * @param array<string,mixed> $options
 * @param array<string,mixed> $args
 * @return string|array{url:string,title:string,target:string}|null
 */
function get( $value, array $options = array(), array $args = array() ) {
	$link = is_array( $value ) ? $value : array( 'url' => $value );
	$url  = is_string( $link['url'] ?? null ) ? $link['url'] : '';
	$html = true === ( $args['html'] ?? false );
	if ( '' === $url ) {
		return $html ? '' : null;
	}
	$url = function_exists( 'apply_filters' ) ? (string) apply_filters( 'easy_fields_link_url', $url ) : $url;
	$title = is_string( $link['title'] ?? null ) ? $link['title'] : '';
	$blank = true === ( $link['opensInNewTab'] ?? false );
	if ( $html ) {
		// noopener as core's Button block sets it, so the new tab cannot reach back into this one.
		$target = $blank ? ' target="_blank" rel="noopener"' : '';
		$note = $blank ? '<span class="screen-reader-text"> ' . esc_html( __( '(opens in a new tab)', 'easy-fields' ) ) . '</span>' : '';
		return '<a href="' . esc_url( $url ) . '"' . $target . '>' . esc_html( '' === $title ? $url : $title ) . $note . '</a>';
	}
	if ( 'array' === ( $args['format'] ?? null ) ) {
		return array(
			'url'    => $url,
			'title'  => $title,
			'target' => $blank ? '_blank' : '',
		);
	}
	return $url;
}

function register_script(): void {
	$asset = easy_fields_asset( dirname( EASY_FIELDS_FILE ) . '/build/link.js' );
	wp_register_script( SCRIPT, plugins_url( 'build/link.js', EASY_FIELDS_FILE ), array_merge( array( 'unleashwp-fields' ), $asset['dependencies'] ), $asset['version'], true );
	// Third argument required until the plugin is on wordpress.org.
	wp_set_script_translations( SCRIPT, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'unleashwp_fields_types', __NAMESPACE__ . '\\register_type', 1 );
	add_action( 'init', __NAMESPACE__ . '\\register_script' );
}
