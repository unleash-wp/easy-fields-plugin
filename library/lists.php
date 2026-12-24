<?php
// Choices from a function, say get_posts(): read where someone edits or writes, never to show a page.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// On while a value is read to show it, or a block registers: then only lists_load() reads a list.
function reading( ?bool $set = null ): bool {
	static $on = false;
	if ( null !== $set ) {
		$on = $set;
	}
	return $on;
}

function while_reading( callable $work ): mixed {
	$before = reading();
	reading( true );
	try {
		return $work();
	} finally {
		reading( $before );
	}
}

// A cache key for a field: JSON writes every function as {}. The number is never given twice, as PHP's object ids are.
function field_key( array $data ): string {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- only a cache key; wp_json_encode() may not be loaded.
	return md5( (string) json_encode( numbered( $data ), JSON_PARTIAL_OUTPUT_ON_ERROR ) );
}

// A new array: writing into the given one would reach the definition through any PHP reference it still holds.
function numbered( array $in, int $depth = 0 ): array {
	static $ids  = null;
	static $next = 0;
	$ids       ??= new \WeakMap();
	$out         = array();
	foreach ( $in as $key => $value ) {
		if ( $value instanceof \Closure ) {
			$ids[ $value ] ??= ++$next;
			$value           = "\0closure " . $ids[ $value ];
		}
		$out[ $key ] = is_array( $value ) && $depth < 32 ? numbered( $value, $depth + 1 ) : $value;
	}
	return $out;
}

// The editor, the admin, WP-CLI and REST for who may edit, once init has registered what a list may read.
function lists_load(): bool {
	return function_exists( 'did_action' ) && did_action( 'wp_loaded' )
		&& ( ( function_exists( 'is_admin' ) && is_admin() ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST && current_user_can( 'edit_posts' ) ) );
}

// A write is checked against the real list wherever it happens.
function may_load(): bool {
	return ! reading() || lists_load();
}

/**
 * Only a Closure: "date" is a function name too. Run once per request.
 *
 * @return array<mixed>|null null while not loaded, or when the function failed
 */
function list_of( \Closure $source, bool $load ): ?array {
	static $lists = null;
	$lists      ??= new \WeakMap();
	if ( ! isset( $lists[ $source ] ) ) {
		if ( ! $load ) {
			return null;
		}
		// Kept before the run, so a function that reads its own field ends here.
		$lists[ $source ] = array( null );
		try {
			$list             = $source();
			$lists[ $source ] = array( is_array( $list ) ? $list : null );
		} catch ( \Throwable $error ) {
			$list = null;
		}
		if ( ! is_array( $list ) && ! validate\collecting() && function_exists( '_doing_it_wrong' ) ) {
			// The error's own message may hold a server path.
			_doing_it_wrong( 'choices', esc_html( 'Easy Fields: a "choices" function threw or returned no array; the values are not checked. Return a list, as array( "1" => "One" ).' ), '' );
		}
	}
	return $lists[ $source ][0];
}

/** @param mixed $entry */
function is_pair( $entry ): bool {
	return is_array( $entry ) && array_key_exists( 'value', $entry ) && array_key_exists( 'label', $entry );
}

/**
 * @param array<mixed> $list values, value => label, or value and label pairs
 * @return array<string,string> value => label
 */
function choice_map( array $list ): array {
	$out = array();
	foreach ( $list as $key => $label ) {
		if ( is_pair( $label ) ) {
			$value = $label['value'];
			$label = $label['label'];
		} else {
			$value = array_is_list( $list ) ? $label : $key;
		}
		$value = is_scalar( $value ) ? (string) $value : '';
		// PHP turns a key like "1" into 1, so schema() and sanitize() compare as strings.
		$out[ $value ] = is_scalar( $label ) ? (string) $label : '';
	}
	return $out;
}

/** @return list<array{value:string,label:string}> what the editor's script reads */
function choice_pairs( array $list ): array {
	$pairs = array();
	foreach ( choice_map( $list ) as $value => $label ) {
		$pairs[] = array(
			'value' => (string) $value,
			'label' => $label,
		);
	}
	return $pairs;
}

// Registration left the functions in the options, at any depth; the editor gets what they list.
function with_lists( array $options, int $depth = 0 ): array {
	foreach ( $options as $key => $value ) {
		if ( 'choices' === $key && $value instanceof \Closure ) {
			$options[ $key ] = choice_pairs( list_of( $value, true ) ?? array() );
		} elseif ( is_array( $value ) && $depth < 32 ) {
			$options[ $key ] = with_lists( $value, $depth + 1 );
		}
	}
	return $options;
}

// Core drops a whole list for one entry its enum no longer holds, so the others are kept here.
function known_entries( mixed $value, array $schema ): mixed {
	if ( ! is_array( $value ) ) {
		return $value;
	}
	$enum = $schema['items']['enum'] ?? null;
	if ( is_array( $enum ) && array_is_list( $value ) ) {
		$kept = array_values( array_filter( $value, static fn( $one ): bool => ! is_string( $one ) || in_array( $one, $enum, true ) ) );
		// With nothing left, core's default stands, as before.
		return array() === $kept ? $value : $kept;
	}
	foreach ( $value as $key => $item ) {
		$sub = $schema['properties'][ $key ] ?? $schema['items'] ?? null;
		if ( is_array( $sub ) ) {
			$value[ $key ] = known_entries( $item, $sub );
		}
	}
	return $value;
}

function known_block_entries( $parsed ) {
	$name = is_array( $parsed ) ? ( $parsed['blockName'] ?? null ) : null;
	if ( ! is_string( $name ) || ! is_array( $parsed['attrs'] ?? null ) || ! isset( recorded()[ $name ] ) ) {
		return $parsed;
	}
	$attributes = block_attributes( $name );
	foreach ( $parsed['attrs'] as $key => $value ) {
		if ( is_array( $value ) && is_array( $attributes[ $key ] ?? null ) ) {
			$parsed['attrs'][ $key ] = known_entries( $value, $attributes[ $key ] );
		}
	}
	return $parsed;
}
