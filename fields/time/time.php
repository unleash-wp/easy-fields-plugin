<?php
// The date_time_picker and time_picker fields, stored as Y-m-d H:i:s and H:i:s, on the site's clock.

declare(strict_types=1);

namespace EasyFields\Time;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT = 'easy-fields-time';
// Read by core with /u and without D, and by JavaScript: [0-9] and "nothing follows" as in date.php.
const MOMENT_PATTERN = '^(?:[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})?(?![\s\S])';
const TIME_PATTERN   = '^(?:[0-9]{2}:[0-9]{2}:[0-9]{2})?(?![\s\S])';

/** @param array<string,array> $types */
function register_types( $types ): array {
	$types                     = is_array( $types ) ? $types : array();
	$types['date_time_picker'] = array(
		'attribute_type' => 'string',
		'options'        => array( 'first_day' ),
		'options_schema' => array( 'first_day' => array( 'type' => 'integer', 'enum' => array( 0, 1, 2, 3, 4, 5, 6 ) ) ),
		'script'         => SCRIPT,
		'check'          => __NAMESPACE__ . '\\check',
		'schema'         => __NAMESPACE__ . '\\schema_moment',
		'refusal'        => __NAMESPACE__ . '\\refusal_moment',
		'sanitize'       => __NAMESPACE__ . '\\sanitize_moment',
		'get'            => __NAMESPACE__ . '\\get_moment',
	);
	$types['time_picker']      = array(
		'attribute_type' => 'string',
		'options'        => array(),
		'options_schema' => array(),
		'script'         => SCRIPT,
		'schema'         => __NAMESPACE__ . '\\schema_time',
		'refusal'        => __NAMESPACE__ . '\\refusal_time',
		'sanitize'       => __NAMESPACE__ . '\\sanitize_time',
		'get'            => __NAMESPACE__ . '\\get_time',
	);
	return $types;
}

/**
 * @param array<string,mixed> $options
 * @return list<string>
 */
function check( array $options ): array {
	return \EasyFields\Date\check( $options );
}

/**
 * @param array<string,mixed> $options
 * @return array<string,mixed>
 */
function schema_moment( array $options ): array {
	return array( 'pattern' => MOMENT_PATTERN );
}

/**
 * @param array<string,mixed> $options
 * @return array<string,mixed>
 */
function schema_time( array $options ): array {
	return array( 'pattern' => TIME_PATTERN );
}

function exact( $value, string $format ): string {
	// createFromFormat() throws on a NUL byte.
	if ( ! is_string( $value ) || str_contains( $value, "\0" ) ) {
		return '';
	}
	$read = \DateTimeImmutable::createFromFormat( '!' . $format, $value, new \DateTimeZone( 'UTC' ) );
	return false !== $read && $read->format( $format ) === $value ? $value : '';
}

/** @param array<string,mixed> $options */
function sanitize_moment( $value, array $options = array() ): string {
	return exact( $value, 'Y-m-d H:i:s' );
}

/** @param array<string,mixed> $options */
function sanitize_time( $value, array $options = array() ): string {
	return exact( $value, 'H:i:s' );
}

/** @param array<string,mixed> $options */
function refusal_moment( $value, array $options = array(), string $label = '' ): ?string {
	/* translators: %s: the field's label */
	return in_array( $value, array( '', null, false ), true ) || '' !== sanitize_moment( $value ) ? null : sprintf( __( '%s needs a date and time as YYYY-MM-DD HH:MM:SS, such as 2027-03-01 09:30:00. Correct it and save again.', 'easy-fields' ), $label );
}

/** @param array<string,mixed> $options */
function refusal_time( $value, array $options = array(), string $label = '' ): ?string {
	/* translators: %s: the field's label */
	return in_array( $value, array( '', null, false ), true ) || '' !== sanitize_time( $value ) ? null : sprintf( __( '%s needs a time as HH:MM:SS, such as 09:30:00. Correct it and save again.', 'easy-fields' ), $label );
}

// A site format, or $fallback when it was saved empty.
function site_format( string $name, string $fallback ): string {
	$format = (string) get_option( $name, $fallback );
	return '' !== $format ? $format : $fallback;
}

/**
 * @param array<string,mixed> $options
 * @param array<string,mixed> $args
 */
function get_moment( $value, array $options = array(), array $args = array() ): ?string {
	$moment = sanitize_moment( $value );
	if ( '' === $moment ) {
		return null;
	}
	$format = is_string( $args['format'] ?? null ) ? $args['format'] : '';
	$html   = true === ( $args['html'] ?? false );
	if ( '' === $format && ! $html ) {
		return $moment;
	}
	$format = '' !== $format ? $format : site_format( 'date_format', 'Y-m-d' ) . ' ' . site_format( 'time_format', 'H:i' );
	$zone   = wp_timezone();
	$text   = (string) wp_date( $format, ( new \DateTimeImmutable( $moment, $zone ) )->getTimestamp(), $zone );
	return $html ? esc_html( $text ) : $text;
}

/**
 * A time has no day, so it is read in UTC and no zone moves it.
 *
 * @param array<string,mixed> $options
 * @param array<string,mixed> $args
 */
function get_time( $value, array $options = array(), array $args = array() ): ?string {
	$time = sanitize_time( $value );
	if ( '' === $time ) {
		return null;
	}
	$format = is_string( $args['format'] ?? null ) ? $args['format'] : '';
	$html   = true === ( $args['html'] ?? false );
	if ( '' === $format && ! $html ) {
		return $time;
	}
	$utc  = new \DateTimeZone( 'UTC' );
	$text = (string) wp_date( '' !== $format ? $format : site_format( 'time_format', 'H:i' ), ( new \DateTimeImmutable( '1970-01-01 ' . $time, $utc ) )->getTimestamp(), $utc );
	return $html ? esc_html( $text ) : $text;
}

function register_script(): void {
	$asset = easy_fields_asset( dirname( EASY_FIELDS_FILE ) . '/build/time.js' );
	wp_register_script( SCRIPT, plugins_url( 'build/time.js', EASY_FIELDS_FILE ), array_merge( array( 'unleashwp-fields' ), $asset['dependencies'] ), $asset['version'], true );
	wp_set_script_translations( SCRIPT, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'unleashwp_fields_types', __NAMESPACE__ . '\\register_types', 1 );
	add_action( 'init', __NAMESPACE__ . '\\register_script' );
}
