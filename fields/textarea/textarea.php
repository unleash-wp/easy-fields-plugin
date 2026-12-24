<?php
// The textarea field: a string attribute that holds plain text with line breaks, cleaned by core.

declare(strict_types=1);

namespace EasyFields\Textarea;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT    = 'easy-fields-textarea';
const NEW_LINES = array( '', 'br', 'wpautop' );

/** @param array<string,array> $types */
function register_type( $types ): array {
	$types             = is_array( $types ) ? $types : array();
	$types['textarea'] = array(
		'attribute_type' => 'string',
		'options'        => array( 'placeholder', 'maxlength', 'rows', 'new_lines' ),
		'options_schema' => array( 'placeholder' => array( 'type' => 'string' ), 'maxlength' => array( 'type' => 'integer' ), 'rows' => array( 'type' => 'integer' ), 'new_lines' => array( 'type' => 'string', 'enum' => array( '', 'br', 'wpautop' ) ) ),
		'script'         => SCRIPT,
		'check'          => __NAMESPACE__ . '\\check',
		'schema'         => __NAMESPACE__ . '\\schema',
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
	if ( array_key_exists( 'placeholder', $options ) && ! is_string( $options['placeholder'] ) ) {
		$problems[] = '"placeholder" must be a string';
	}
	if ( array_key_exists( 'maxlength', $options ) && ( ! is_int( $options['maxlength'] ) || $options['maxlength'] < 1 ) ) {
		$problems[] = '"maxlength" must be a whole number above 0';
	}
	if ( array_key_exists( 'rows', $options ) && ( ! is_int( $options['rows'] ) || $options['rows'] < 1 || $options['rows'] > 50 ) ) {
		$problems[] = '"rows" must be a whole number from 1 to 50';
	}
	if ( array_key_exists( 'new_lines', $options ) && ! in_array( $options['new_lines'], NEW_LINES, true ) ) {
		$problems[] = '"new_lines" must be "", "br" or "wpautop"';
	}
	return $problems;
}

/**
 * @param array<string,mixed> $options
 * @return array<string,mixed>
 */
function schema( array $options ): array {
	$max = $options['maxlength'] ?? null;
	return is_int( $max ) && $max > 0 ? array( 'maxLength' => $max ) : array();
}

/** @param array<string,mixed> $options */
function sanitize( $value, array $options = array() ): string {
	if ( ! is_string( $value ) ) {
		return '';
	}
	// Core must see the final bytes: a removed control character could join "<" and a tag name ("<\vscript>") after core has looked.
	$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
	$value = preg_replace( '/[\x{00}-\x{08}\x{0B}-\x{1F}\x{7F}-\x{9F}]/u', '', $value ) ?? '';
	$value = sanitize_textarea_field( $value );
	$max   = $options['maxlength'] ?? null;
	// As in core's schema a longer text is dropped whole, not cut. mb_strlen is safe without mbstring because WordPress ships its own.
	return is_int( $max ) && $max > 0 && mb_strlen( $value, 'UTF-8' ) > $max ? '' : $value;
}

/** @param array<string,mixed> $options */
function html( $value, array $options = array() ): string {
	$text = esc_html( sanitize( $value, $options ) );
	$new_lines = $options['new_lines'] ?? '';
	if ( 'br' === $new_lines ) {
		return nl2br( $text );
	}
	if ( 'wpautop' === $new_lines ) {
		return wpautop( $text );
	}
	return $text;
}

/**
 * @param array<string,mixed> $options
 * @param array<string,mixed> $args
 */
function get( $value, array $options = array(), array $args = array() ): string {
	return true === ( $args['html'] ?? false ) ? html( $value, $options ) : sanitize( $value, $options );
}

function register_script(): void {
	$asset = easy_fields_asset( dirname( EASY_FIELDS_FILE ) . '/build/textarea.js' );
	wp_register_script( SCRIPT, plugins_url( 'build/textarea.js', EASY_FIELDS_FILE ), array_merge( array( 'unleashwp-fields' ), $asset['dependencies'] ), $asset['version'], true );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'unleashwp_fields_types', __NAMESPACE__ . '\\register_type', 1 );
	add_action( 'init', __NAMESPACE__ . '\\register_script' );
}
