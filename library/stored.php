<?php
// Where a field's value is stored, and the handlers a type brings when its value spans more keys than one.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Filter args: ( null, $field ). Answer an array with every key of COMPOSITE_KEYS a callable.
const COMPOSITE_FILTER = 'unleashwp_fields_composite';
const COMPOSITE_KEYS   = array( 'read', 'value', 'schema', 'sanitize', 'refusal', 'nested', 'claims', 'describe', 'refuse', 'rest', 'prepare', 'write' );

/**
 * The handlers of a field whose type stores it under more keys than one, null for a plain field.
 *
 * @param mixed $field
 * @return array<string,callable>|null
 */
function composite( $field ): ?array {
	static $cache = array();
	if ( ! is_array( $field ) || ! function_exists( 'apply_filters' ) ) {
		return null;
	}
	// Keyed by the field and the callbacks hooked, so a filter added or swapped later is asked.
	$hooked = $GLOBALS['wp_filter'][ COMPOSITE_FILTER ]->callbacks ?? array();
	if ( array() === $hooked && isset( $GLOBALS['wp_filter'] ) ) {
		return null;
	}
	$key = field_key( array( $field, array_map( 'array_keys', $hooked ) ) );
	if ( array_key_exists( $key, $cache ) ) {
		return $cache[ $key ];
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, unleashwp_fields_composite
	$handlers = apply_filters( COMPOSITE_FILTER, null, $field );
	if ( null !== $handlers && ( ! is_array( $handlers ) || array() !== array_filter( COMPOSITE_KEYS, static fn( string $k ): bool => ! is_callable( $handlers[ $k ] ?? null ) ) ) ) {
		if ( function_exists( '_doing_it_wrong' ) ) {
			_doing_it_wrong( 'unleashwp_fields_composite', 'Easy Fields: a composite type must answer with a callable for each of ' . esc_html( implode( ', ', COMPOSITE_KEYS ) ) . '.', '' );
		}
		$handlers = null;
	}
	$cache[ $key ] = $handlers;
	return $handlers;
}

/** @param array<string,callable>|null $by */
function claims( ?array $by, string $own, string $other ): bool {
	return null !== $by && is_callable( $by['claims'] ?? null ) && true === ( $by['claims'] )( $own, $other );
}

/**
 * Another field whose stored keys meet this name, or whose name meets this field's stored keys.
 *
 * @param array<string,callable>|null              $handlers this field's
 * @param array<string,array<string,callable>|null> $known    name => that field's handlers
 */
function key_clash( string $name, ?array $handlers, array $known ): ?string {
	// Two plain fields never meet here, so with hundreds of them only the composite ones are asked.
	foreach ( null === $handlers ? array_filter( $known ) : $known as $other => $by ) {
		if ( claims( $by, (string) $other, $name ) || claims( $handlers, $name, (string) $other ) ) {
			return (string) $other;
		}
	}
	return null;
}

/** @return mixed */
function stored_form( $value ) {
	return is_bool( $value ) ? ( $value ? '1' : '0' ) : $value;
}

// Options page values are options named "<post_id>_<key>".
function option_name( string $post_id, string $name, bool $reference = false ): string {
	return ( $reference ? '_' : '' ) . $post_id . '_' . $name;
}

/** @return mixed the stored value, null for none */
function stored_raw( int|string $post_id, string $name, string $kind = 'post' ) {
	if ( is_int( $post_id ) ) {
		return get_metadata_raw( $kind, $post_id, $name, true );
	}
	prime_options( $post_id );
	return get_option( option_name( $post_id, $name ), null );
}

/**
 * What REST gives the editor or the form for the value stored now.
 *
 * @param array<string,mixed> $field
 */
function shown_now( array $field, int|string $post_id, string $name, string $kind = 'post' ): mixed {
	// A post that is being created holds nothing yet.
	$raw = 0 === $post_id ? null : stored_raw( $post_id, $name, $kind );
	if ( null !== $raw ) {
		$composite = composite( $field );
		return null === $composite ? shown( $field, $raw ) : ( $composite['rest'] )( $post_id, $name );
	}
	if ( null !== ( $field['default'] ?? null ) ) {
		return is_int( $post_id ) ? shown( $field, $field['default'] ) : $field['default'];
	}
	// Core gives a post without the row its type's empty value; a number goes out as null, see rest_number().
	// A type may be a list (a link with a title is object or string): the first kind named decides.
	$empty = array( 'string' => '', 'boolean' => false, 'array' => array(), 'object' => array() );
	$kinds = (array) ( $field['type'] ?? '' );
	return is_int( $post_id ) ? $empty[ (string) reset( $kinds ) ] ?? null : null;
}

/**
 * Whether a sent value is the one that was shown. Compared by the field's type, so false is the stored "0" but not nothing.
 *
 * @param array<string,mixed> $field
 */
function as_shown( array $field, mixed $shown, mixed $sent ): bool {
	$schema = meta_schema( $field );
	$typed  = static fn( $value ) => function_exists( 'rest_validate_value_from_schema' ) && ! is_wp_error( rest_validate_value_from_schema( $value, $schema ) ) ? rest_sanitize_value_from_schema( $value, $schema ) : $value;
	return alike( $typed( $shown ), $typed( $sent ) );
}

// JSON keeps neither 5.0 apart from 5, nor the order of number-like keys, nor a whole number past 2^53.
function alike( mixed $a, mixed $b ): bool {
	if ( is_array( $a ) && is_array( $b ) ) {
		foreach ( $a as $key => $item ) {
			if ( ! array_key_exists( $key, $b ) || ! alike( $item, $b[ $key ] ) ) {
				return false;
			}
		}
		return count( $a ) === count( $b );
	}
	return is_int( $a ) || is_float( $a ) ? ( is_int( $b ) || is_float( $b ) ) && (float) $a === (float) $b : $a === $b;
}

/** The same text for two values exactly when they are alike(), so a long list is matched without comparing each with each. */
function alike_key( mixed $value ): string {
	$form = static function ( mixed $one ) use ( &$form ): mixed {
		if ( is_array( $one ) ) {
			ksort( $one, SORT_STRING );
			return array_map( $form, $one );
		}
		// Adding 0.0 makes a float of a whole number, and 0.0 of -0.0.
		return is_int( $one ) || is_float( $one ) ? $one + 0.0 : $one;
	};
	return serialize( $form( $value ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- compared only, never stored or read back.
}

/**
 * What nobody touched comes back as it was shown. It is no write: it keeps its bytes and holds up no other field.
 *
 * @param array<string,mixed> $field
 */
function untouched( array $field, int|string $post_id, string $name, mixed $sent, string $kind = 'post' ): bool {
	return as_shown( $field, shown_now( $field, $post_id, $name, $kind ), $sent );
}

/**
 * A changed list to store: an entry that was stored and is sent again stays as it was stored, also one that would not
 * pass today (an image in the trash), and a new one is cleaned.
 *
 * @param array<string,mixed> $field
 * @return list<mixed>|false|null null for a field that is no such list, false when a new entry is not valid
 */
function kept_items( array $field, mixed $stored, mixed $sent ): array|false|null {
	if ( 'array' !== ( $field['type'] ?? '' ) || null !== composite( $field ) || ! editable( $field ) ) {
		return null;
	}
	$sent = shown( $field, $sent ) ?? $sent;
	if ( ! is_array( $sent ) || ! array_is_list( $sent ) ) {
		return null;
	}
	$had  = null === $stored ? array() : ( shown( $field, $stored ) ?? array() );
	$raw  = is_array( $stored ) && count( $stored ) === count( $had ) ? array_values( $stored ) : $had;
	$out  = array();
	$free = array();
	// Last first, so array_pop() gives the first place an entry is stored at.
	foreach ( array_reverse( $had, true ) as $at => $one ) {
		$free[ alike_key( $one ) ][] = $at;
	}
	$keys  = array_map( __NAMESPACE__ . '\\alike_key', $sent );
	$times = array_count_values( $keys );
	foreach ( $sent as $i => $item ) {
		$at = isset( $free[ $keys[ $i ] ] ) ? array_pop( $free[ $keys[ $i ] ] ) : null;
		if ( null !== $at ) {
			$out[] = $raw[ $at ];
			continue;
		}
		$clean = sanitize_field( $field, array( $item ) );
		// A type that takes each entry once makes one of two.
		$twice = $times[ $keys[ $i ] ] > 1 && 1 === count( (array) sanitize_field( $field, array( $item, $item ) ) );
		if ( ! is_array( $clean ) || $twice || ( value_empty( $clean ) && ! value_empty( $item ) ) ) {
			return false;
		}
		array_push( $out, ...array_values( $clean ) );
	}
	return $out;
}

function drop_stored( int|string $post_id, string $name, bool $reference = false ): void {
	if ( is_int( $post_id ) ) {
		delete_metadata( 'post', $post_id, ( $reference ? '_' : '' ) . $name );
		return;
	}
	delete_option( option_name( $post_id, $name, $reference ) );
}

/**
 * @param mixed $value
 * @return bool core's answer: false for a failure, and for a value that was stored already
 */
function put_stored( int|string $post_id, string $name, $value, bool $autoload = false ): bool {
	if ( is_int( $post_id ) ) {
		return (bool) update_metadata( 'post', $post_id, $name, wp_slash( $value ) );
	}
	$option = option_name( $post_id, $name );
	if ( null === get_option( $option, null ) ) {
		return add_option( $option, $value, '', $autoload );
	}
	return update_option( $option, $value );
}
