<?php
// The color field: a theme palette color or gradient in core's preset format (var:preset|color|slug), or with "custom" a hex color or CSS gradient.

declare(strict_types=1);

namespace EasyFields\Color;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT = 'easy-fields-color';

// Core makes the CSS name with _wp_to_kebab_case(), so css() does too. "~" is the delimiter so "#" needs no escape.
const PRESET_COLOR    = '~^var:preset\|color\|[A-Za-z0-9_-]*[A-Za-z0-9][A-Za-z0-9_-]*$~';
const PRESET_GRADIENT = '~^var:preset\|gradient\|[A-Za-z0-9_-]*[A-Za-z0-9][A-Za-z0-9_-]*$~';
const CUSTOM_COLOR    = '~^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$~';
// A gradient as core's picker writes it: no quotes, braces, semicolons, url() or escapes.
const CUSTOM_GRADIENT = '~^(?:linear|radial)-gradient\((?:[a-zA-Z0-9#%.,\s-]|rgba?\([0-9.,%\s]+\))+\)$~';

/** @param array<string,array> $types */
function register_type( $types ): array {
	$types          = is_array( $types ) ? $types : array();
	$types['color'] = array(
		'attribute_type' => 'string',
		'options'        => array( 'gradients', 'custom' ),
		'options_schema' => array( 'gradients' => array( 'type' => 'boolean' ), 'custom' => array( 'type' => 'boolean' ) ),
		'script'         => SCRIPT,
		'check'          => __NAMESPACE__ . '\\check',
		'schema'         => __NAMESPACE__ . '\\schema',
		'sanitize'       => __NAMESPACE__ . '\\sanitize',
		'accepts'        => __NAMESPACE__ . '\\accepts',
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
	foreach ( array( 'gradients', 'custom' ) as $key ) {
		if ( array_key_exists( $key, $options ) && ! is_bool( $options[ $key ] ) ) {
			$problems[] = '"' . $key . '" must be true or false';
		}
	}
	return $problems;
}

/**
 * @param array<string,mixed> $options
 * @return list<string>
 */
function patterns( array $options ): array {
	$gradients = true === ( $options['gradients'] ?? false );
	$custom    = true === ( $options['custom'] ?? false );
	$patterns  = array( PRESET_COLOR );
	if ( $gradients ) {
		$patterns[] = PRESET_GRADIENT;
	}
	if ( $custom ) {
		$patterns[] = CUSTOM_COLOR;
	}
	if ( $custom && $gradients ) {
		$patterns[] = CUSTOM_GRADIENT;
	}
	return $patterns;
}

/**
 * @param array<string,mixed> $options
 * @return array<string,mixed>
 */
function schema( array $options ): array {
	// JSON Schema patterns are ECMA regexes without delimiters, so one alternation covers every form.
	$parts = array_map(
		static fn( string $p ): string => '(?:' . substr( $p, 2, -2 ) . ')',
		patterns( $options )
	);
	return array( 'pattern' => '^(?:' . implode( '|', $parts ) . ')$' );
}

/** @param array<string,mixed> $options */
function sanitize( $value, array $options = array() ): string {
	if ( ! is_string( $value ) ) {
		return '';
	}
	foreach ( patterns( $options ) as $pattern ) {
		// "$" would let a final line break through, hence the D modifier.
		if ( 1 === preg_match( $pattern . 'D', $value ) ) {
			return $value;
		}
	}
	return '';
}

/** @param array<string,mixed> $options */
function accepts( $value, array $options = array() ): bool {
	if ( ! is_string( $value ) || ! function_exists( 'wp_get_global_settings' ) ) {
		return true;
	}
	$key = 1 === preg_match( CUSTOM_COLOR . 'D', $value ) ? 'custom' : ( 1 === preg_match( CUSTOM_GRADIENT . 'D', $value ) ? 'customGradient' : '' );
	// Core gives the whole settings array for a key that theme.json leaves out, so only an explicit false refuses.
	return '' === $key || false !== wp_get_global_settings( array( 'color', $key ) );
}

/** @param array<string,mixed> $options */
function css( $value, array $options = array() ): string {
	$value = sanitize( $value, $options );
	if ( 1 !== preg_match( '~^var:preset\|(color|gradient)\|(.+)$~', $value, $m ) ) {
		return $value;
	}
	// Without core (unit tests) a close stand-in is used.
	$slug = function_exists( '_wp_to_kebab_case' ) ? _wp_to_kebab_case( $m[2] ) : strtolower( str_replace( '_', '-', $m[2] ) );
	return 1 === preg_match( '~^[a-z0-9]+(?:-[a-z0-9]+)*$~D', $slug ) ? 'var(--wp--preset--' . $m[1] . '--' . $slug . ')' : '';
}

/** @param array<string,mixed> $options */
function get( $value, array $options = array(), array $args = array() ): ?string {
	$css = css( $value, $options );
	if ( true === ( $args['html'] ?? false ) ) {
		return esc_html( $css );
	}
	return '' === $css ? null : $css;
}

function register_script(): void {
	$asset = easy_fields_asset( dirname( EASY_FIELDS_FILE ) . '/build/color.js' );
	wp_register_script( SCRIPT, plugins_url( 'build/color.js', EASY_FIELDS_FILE ), array_merge( array( 'unleashwp-fields' ), $asset['dependencies'] ), $asset['version'], true );
	wp_set_script_translations( SCRIPT, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'unleashwp_fields_types', __NAMESPACE__ . '\\register_type', 1 );
	add_action( 'init', __NAMESPACE__ . '\\register_script' );
}
