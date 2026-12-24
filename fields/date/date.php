<?php
// The date field: a string attribute that holds a calendar day, YYYY-MM-DD, with no time and no time zone.

declare(strict_types=1);

namespace EasyFields\Date;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT = 'easy-fields-date';
// Eight digits pass, though they are no day here: core refuses the whole preview of a block over a value it does not let through.
// Core matches with /u and without D. JavaScript reads it too, so no \z: [0-9] and "nothing follows" are exact in both.
const PATTERN = '^(?:[0-9]{4}-[0-9]{2}-[0-9]{2}|[0-9]{8})?(?![\s\S])';

/** @param array<string,array> $types */
function register_type( $types ): array {
	$types                = is_array( $types ) ? $types : array();
	$types['date_picker'] = array(
		'attribute_type' => 'string',
		'options'        => array( 'first_day' ),
		'options_schema' => array( 'first_day' => array( 'type' => 'integer', 'enum' => array( 0, 1, 2, 3, 4, 5, 6 ) ) ),
		'script'         => SCRIPT,
		'check'          => __NAMESPACE__ . '\\check',
		'schema'         => __NAMESPACE__ . '\\schema',
		'refusal'        => __NAMESPACE__ . '\\refusal',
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
	if ( array_key_exists( 'first_day', $options ) && ( ! is_int( $options['first_day'] ) || $options['first_day'] < 0 || $options['first_day'] > 6 ) ) {
		return array( '"first_day" must be a whole number from 0 (Sunday) to 6' );
	}
	return array();
}

/**
 * '' (cleared) must pass.
 *
 * @param array<string,mixed> $options
 * @return array<string,mixed>
 */
function schema( array $options ): array {
	return array( 'pattern' => PATTERN );
}

/** @param array<string,mixed> $options */
function sanitize( $value, array $options = array() ): string {
	// Filter args: ( $value, $type ). A plugin that takes over values another one stored gives them in our form.
	$value = apply_filters( 'easy_fields_stored_value', $value, 'date_picker' );
	// createFromFormat() throws on a NUL byte.
	if ( ! is_string( $value ) || str_contains( $value, "\0" ) ) {
		return '';
	}
	// Any other shape is refused: 2026-1-3, a line break, a time.
	$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
	return false !== $day && $day->format( 'Y-m-d' ) === $value ? $value : '';
}

/** @param array<string,mixed> $options */
function refusal( $value, array $options = array(), string $label = '' ): ?string {
	/* translators: %s: the field's label */
	return in_array( $value, array( '', null, false ), true ) || '' !== sanitize( $value ) ? null : sprintf( __( '%s needs a date as YYYY-MM-DD, such as 2027-03-01. Correct it and save again.', 'easy-fields' ), $label );
}

/** @param array<string,mixed> $options */
function formatted( $value, string $format = '', array $options = array() ): string {
	$value = sanitize( $value, $options );
	if ( '' === $value ) {
		return '';
	}
	$utc  = new \DateTimeZone( 'UTC' );
	$site = (string) get_option( 'date_format', 'Y-m-d' );
	// A date format saved empty would print nothing.
	$format = '' !== $format ? $format : ( '' !== $site ? $site : 'Y-m-d' );
	return (string) wp_date( $format, ( new \DateTimeImmutable( $value, $utc ) )->getTimestamp(), $utc );
}

/**
 * @param array<string,mixed> $options
 * @param array<string,mixed> $args
 */
function get( $value, array $options = array(), array $args = array() ): ?string {
	$day = sanitize( $value, $options );
	if ( '' === $day ) {
		return null;
	}
	$format = is_string( $args['format'] ?? null ) ? $args['format'] : '';
	if ( true === ( $args['html'] ?? false ) ) {
		return esc_html( formatted( $day, $format, $options ) );
	}
	return '' === $format ? $day : formatted( $day, $format, $options );
}

function register_script(): void {
	$asset = easy_fields_asset( dirname( EASY_FIELDS_FILE ) . '/build/date.js' );
	wp_register_script( SCRIPT, plugins_url( 'build/date.js', EASY_FIELDS_FILE ), array_merge( array( 'unleashwp-fields' ), $asset['dependencies'] ), $asset['version'], true );
	wp_set_script_translations( SCRIPT, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'unleashwp_fields_types', __NAMESPACE__ . '\\register_type', 1 );
	add_action( 'init', __NAMESPACE__ . '\\register_script' );
}
