<?php
// The oembed field: a string attribute that holds an address, drawn on the page as core's embed of it.

declare(strict_types=1);

namespace EasyFields\Oembed;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT = 'easy-fields-oembed';

/** @param array<string,array> $types */
function register_type( $types ): array {
	$types           = is_array( $types ) ? $types : array();
	$types['oembed'] = array(
		'attribute_type' => 'string',
		'options'        => array( 'width', 'height' ),
		'options_schema' => array( 'width' => array( 'type' => 'integer' ), 'height' => array( 'type' => 'integer' ) ),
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
	foreach ( array( 'width', 'height' ) as $key ) {
		if ( array_key_exists( $key, $options ) && ( ! is_int( $options[ $key ] ) || $options[ $key ] < 1 ) ) {
			$problems[] = '"' . $key . '" must be a whole number above 0';
		}
	}
	return $problems;
}

/** @param array<string,mixed> $options */
function sanitize( $value, array $options = array() ): string {
	if ( ! is_string( $value ) ) {
		return '';
	}
	$url = trim( $value );
	if ( 1 !== preg_match( '#^https?://[^\s]+$#iD', $url ) ) {
		return '';
	}
	return esc_url_raw( $url, array( 'http', 'https' ) );
}

/** @param array<string,mixed> $options */
function embed( string $url, array $options ): string {
	$embed = $GLOBALS['wp_embed'] ?? null;
	if ( '' === $url || ! $embed instanceof \WP_Embed ) {
		return '';
	}
	$size = array_filter( array_intersect_key( $options, array_flip( array( 'width', 'height' ) ) ), static fn( $n ) => is_int( $n ) && $n > 0 );
	$html = $embed->shortcode( $size, $url );
	return is_string( $html ) ? $html : '';
}

// $args['html'] true gives the embed HTML of the address, otherwise the address.
/**
 * @param array<string,mixed> $options
 * @param array<string,mixed> $args
 */
function get( $value, array $options = array(), array $args = array() ): string {
	$url = sanitize( $value, $options );
	return true === ( $args['html'] ?? false ) ? embed( $url, $options ) : $url;
}

function register_script(): void {
	$asset = easy_fields_asset( dirname( EASY_FIELDS_FILE ) . '/build/oembed.js' );
	wp_register_script( SCRIPT, plugins_url( 'build/oembed.js', EASY_FIELDS_FILE ), array_merge( array( 'unleashwp-fields' ), $asset['dependencies'] ), $asset['version'], true );
	wp_set_script_translations( SCRIPT, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'unleashwp_fields_types', __NAMESPACE__ . '\\register_type', 1 );
	add_action( 'init', __NAMESPACE__ . '\\register_script' );
}
