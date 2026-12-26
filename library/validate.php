<?php
// One checker: registration reports the list that a dry run returns, so a definition never passes one and fails the other.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields\validate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CORE_ATTRIBUTES = array( 'lock', 'metadata', 'className', 'style', 'anchor' );

function problem( string $path, string $code, string $message, string $hint = '' ): array {
	return array(
		'path'    => $path,
		'code'    => $code,
		'message' => $message,
		'hint'    => $hint,
	);
}

function text( array $problem ): string {
	return $problem['message'] . ( '' === $problem['hint'] ? '' : '; ' . $problem['hint'] );
}

const NAME_MAX = 64;

// Input written to be slow (many wrong names against many fields) must cost a fixed time.
const GUESS_BUDGET = 20000000;

function spent( ?int $set = null ): int {
	static $spent = 0;
	if ( null !== $set ) {
		$spent = $set;
	}
	return $spent;
}

const NAMES_SAID = 20;

// Every type a site is likely to have fits; one left out of the list reads as one that does not exist.
const TYPES_SAID = 60;

/** @param list<string> $valid */
function nearest( string $wrong, array $valid ): ?string {
	if ( strlen( $wrong ) > NAME_MAX ) {
		return null;
	}
	$wrong = strtolower( $wrong );
	$best  = null;
	$dist  = PHP_INT_MAX;
	foreach ( $valid as $name ) {
		$name = (string) $name;
		if ( strlen( $name ) > NAME_MAX ) {
			continue;
		}
		if ( spent( spent() + ( strlen( $wrong ) + 1 ) * ( strlen( $name ) + 1 ) ) > GUESS_BUDGET ) {
			return null;
		}
		$d = levenshtein( $wrong, strtolower( $name ) );
		if ( $d < $dist ) {
			$best = $name;
			$dist = $d;
		}
	}
	return $best;
}

function suggest( string $wrong, array $valid ): string {
	$near = nearest( $wrong, $valid );
	if ( null === $near || levenshtein( strtolower( $wrong ), strtolower( $near ) ) > max( 2, intdiv( strlen( $wrong ), 2 ) ) ) {
		return '';
	}
	return 'did you mean "' . $near . '"? ';
}

function quoted( array $names, int $most = NAMES_SAID ): string {
	$rest = count( $names ) - $most;
	// A name past NAME_MAX is shown by its start, so a hint stays small.
	$said = array_map( static fn( $name ): string => strlen( (string) $name ) > NAME_MAX ? substr( (string) $name, 0, NAME_MAX ) . '...' : (string) $name, array_slice( $names, 0, $most ) );
	return '"' . implode( '", "', $said ) . '"' . ( $rest > 0 ? ' and ' . $rest . ' more' : '' );
}

function join_path( string $root, string $rest ): string {
	if ( '' === $rest ) {
		return $root;
	}
	return '' === $root || '[' === $rest[0] ? $root . $rest : $root . '.' . $rest;
}

function state( ?array $set = null ): array {
	static $state = array(
		'list' => null,
		'seen' => array(),
	);
	if ( null !== $set ) {
		$state = $set;
	}
	return $state;
}

function collecting(): bool {
	return null !== state()['list'];
}

function collect( array $problem ): void {
	$state = state();
	if ( null !== $state['list'] ) {
		$state['list'][] = $problem;
		state( $state );
	}
}

function seen( ?string $name = null ): array {
	$state = state();
	if ( null !== $name ) {
		$state['seen'][ $name ] = true;
		state( $state );
	}
	return $state['seen'];
}

// A real registration during a dry run keeps its own notices, records and memory.
function aside( callable $work ) {
	$outer = state();
	state(
		array(
			'list' => null,
			'seen' => array(),
		)
	);
	try {
		return $work();
	} finally {
		state( $outer );
	}
}

// Input comes from outside, so other plugins' callbacks must not fire.
function block( array $args ): array {
	$name = is_string( $args['name'] ?? null ) && '' !== $args['name'] ? $args['name'] : 'easy-fields/check';
	$extension = array_key_exists( \UnleashWP\Fields\EXTENDS_KEY, $args ) ? $args : null;
	unset( $args['name'] );
	$outer       = state();
	$outer_spent = spent();
	spent( 0 );
	state(
		array(
			'list' => array(),
			'seen' => array(),
		)
	);
	try {
		if ( array_key_exists( \UnleashWP\Fields\EXTENDS_KEY, $args ) ) {
			\UnleashWP\Fields\extension_check( $extension ?? $args );
		} elseif ( isset( \UnleashWP\Fields\extended_blocks()[ $name ] ) ) {
			\UnleashWP\Fields\extension_check( array( \UnleashWP\Fields\FIELDS_KEY => \UnleashWP\Fields\extended_blocks()[ $name ]['fields'] ), $name );
		} elseif ( ! \UnleashWP\Fields\core_supported() ) {
			\UnleashWP\Fields\unsupported_args( $args, $name, true );
		} else {
			$marker = \UnleashWP\Fields\CORE_MARKER;
			\UnleashWP\Fields\filter_args( $marker( \UnleashWP\Fields\build_args( $args, $name, true ) ), $name, true );
		}
		$fields = $args[ \UnleashWP\Fields\FIELDS_KEY ] ?? $args['attributes'] ?? null;
		foreach ( is_array( $fields ) ? color_notes( $fields, isset( $args[ \UnleashWP\Fields\FIELDS_KEY ] ) ? \UnleashWP\Fields\FIELDS_KEY : 'attributes' ) : array() as $note ) {
			collect( $note );
		}
	} catch ( \Throwable $error ) {
		collect( problem( '', 'check_threw', 'checking the block threw', 'register the block and read the notices' ) );
	} finally {
		$problems = state()['list'] ?? array();
		state( $outer );
		spent( $outer_spent );
	}
	return $problems;
}

function group( array $fields ): array {
	$outer = spent();
	spent( 0 );
	try {
		return group_problems( $fields );
	} finally {
		spent( $outer );
	}
}

function group_problems( array $fields ): array {
	$built  = \UnleashWP\Fields\field_attributes( $fields );
	$by_key = $built['issues'];
	$types  = null;
	$plain = static fn( string $key ): bool => is_array( $fields[ $key ] ?? null ) && ! array_key_exists( \UnleashWP\Fields\MARKER, $fields[ $key ] );
	foreach ( $built['fields'] as $key => $field ) {
		$key = (string) $key;
		if ( ! \UnleashWP\Fields\valid_meta_key( $key ) ) {
			$by_key[ $key ][] = problem( '', 'bad_name', 'the key must start with a letter and hold only letters, digits, "_" and "-"', 'rename the field' );
		}
		if ( array_key_exists( \UnleashWP\Fields\MARKER, $field ) ) {
			$types ??= \UnleashWP\Fields\types();
			foreach ( \UnleashWP\Fields\parse( $field, $types )['issues'] as $issue ) {
				$by_key[ $key ][] = $issue;
			}
		}
	}
	foreach ( \UnleashWP\Fields\conditions_issues( $built['fields'] ) as $entry ) {
		foreach ( $entry['problems'] as $issue ) {
			$by_key[ $entry['top'] ][] = $issue;
		}
	}
	$all = array();
	foreach ( $by_key as $key => $issues ) {
		foreach ( $issues as $issue ) {
			$all[] = array( 'path' => join_path( (string) $key, $plain( (string) $key ) ? from_marker( $issue['path'] ) : $issue['path'] ) ) + $issue;
		}
	}
	return array_merge( $all, color_notes( $fields ) );
}

function from_marker( string $path ): string {
	if ( 'unleashwp.component' === $path ) {
		return 'type';
	}
	// A sub field's path holds the marker once per level.
	return str_replace( '.unleashwp.', '.', str_starts_with( $path, 'unleashwp.' ) ? substr( $path, 10 ) : $path );
}

function with_outcome( array $problems, string $outcome ): array {
	foreach ( $problems as $i => $problem ) {
		$problems[ $i ]['hint'] = ( '' === $problem['hint'] ? '' : $problem['hint'] . '; ' ) . $outcome;
	}
	return $problems;
}

function no_type( $type, string $key = 'type' ): string {
	return is_scalar( $type ) && '' !== (string) $type ? '"' . $type . '" is no field type this site knows' : 'needs "' . $key . '" => a field type this site knows';
}

// "u" sounding like "you" (user, url, uuid, unique) takes "a".
function article( string $word ): string {
	return 1 === preg_match( '/^(?!u(?:s|rl|uid|ni))[aeiou]/i', $word ) ? 'an' : 'a';
}

const TYPE_ALIASES = array(
	'toggle' => 'true_false',
	'switch' => 'true_false',
	'text'   => 'string',
	// The words of the readme and of everyday speech.
	'time'      => 'time_picker',
	'date'      => 'date_picker',
	'datetime'  => 'date_time_picker',
	'date_time' => 'date_time_picker',
	'rich text' => 'wysiwyg',
	'richtext'  => 'wysiwyg',
	'rich_text' => 'wysiwyg',
	'editor'    => 'wysiwyg',
	'phone'     => 'tel',
	'telephone' => 'tel',
	'phone number' => 'tel',
	'mail'      => 'email',
	'dropdown'  => 'select',
	'embed'     => 'oembed',
	'video'     => 'oembed',
	'bool'      => 'boolean',
);

function type_hint( string $type, array $known ): string {
	// A plugin that brings a type may say how to get it.
	$hint = apply_filters( 'unleashwp_fields_type_hint', '', $type, $known );
	if ( is_string( $hint ) && '' !== $hint ) {
		return $hint;
	}
	if ( array() === $known ) {
		return 'no field type is active on this site; activate the plugin that brings one';
	}
	$alias = TYPE_ALIASES[ strtolower( $type ) ] ?? null;
	$guess = null !== $alias && in_array( $alias, $known, true ) ? 'did you mean "' . $alias . '"? ' : suggest( $type, $known );
	return $guess . 'use one of ' . quoted( $known, TYPES_SAID );
}

// Codes the check says without failing: nothing is broken, a promise is only not kept.
const NOTICES = array( 'format_unchecked', 'color_choices' );

const COLOR_WORDS = array( 'light', 'dark', 'accent', 'contrast', 'white', 'black', 'gray', 'grey', 'silver', 'red', 'green', 'blue', 'yellow', 'orange', 'purple', 'violet', 'pink', 'brown', 'beige', 'navy', 'teal', 'gold', 'transparent' );

// Choices that mean "no color" say nothing about the others.
const NO_COLOR_WORDS = array( 'none', 'default', 'auto', 'inherit' );

/** @param mixed $choices a list, a map of value to label, or value and label pairs */
function color_words( $choices ): bool {
	if ( ! is_array( $choices ) ) {
		return false;
	}
	$values = array();
	foreach ( $choices as $key => $entry ) {
		$value = is_array( $entry ) ? ( $entry['value'] ?? null ) : ( array_is_list( $choices ) ? $entry : $key );
		$values[] = is_string( $value ) ? strtolower( $value ) : '?';
	}
	$values = array_diff( $values, NO_COLOR_WORDS );
	return count( $values ) > 1 && array() === array_diff( $values, COLOR_WORDS );
}

// A choice of color words is a color to the author, who then gets no swatch and no theme color. Any depth, for fields in fields.
function color_notes( array $fields, string $at = '', int $depth = 0 ): array {
	$out = array();
	if ( ! notices() || $depth > 8 ) {
		return $out;
	}
	foreach ( $fields as $name => $field ) {
		if ( ! is_array( $field ) ) {
			continue;
		}
		$path = join_path( $at, (string) $name );
		if ( color_words( $field['choices'] ?? null ) ) {
			$out[] = problem( from_marker( $path . '.choices' ), 'color_choices', 'the choices are color words', 'use "type" => "color", which offers the theme\'s colors as swatches' );
		}
		$out = array_merge( $out, color_notes( $field, $path, $depth + 1 ) );
	}
	return $out;
}

// What core checks of a string; the rest it keeps unchecked.
const CHECKED_FORMATS = array( 'email', 'hex-color', 'ip', 'uuid', 'date-time' );

// On only while a check is asked for (check, validate-definition): registration and the scaffolds never see a notice.
function notices( ?bool $set = null ): bool {
	static $on = false;
	if ( null !== $set ) {
		$on = $set;
	}
	return $on;
}

function format_checked( string $format ): bool {
	// Core's own answer to a text no format accepts; a newer core may check more.
	return function_exists( 'rest_validate_value_from_schema' )
		? is_wp_error( rest_validate_value_from_schema( 'x y', array( 'type' => 'string', 'format' => $format ) ) )
		: in_array( $format, CHECKED_FORMATS, true );
}

const CORE_FIELD_KEYS = array( 'source', 'selector', 'attribute', 'multiline', 'query', 'role', '__experimentalRole', 'autoGenerateControl', 'meta', 'shortcode', 'public', 'readonly', 'context', 'arg_options' );

const REST_SCHEMA_KEYS = array( 'title', 'description', 'default', 'type', 'format', 'enum', 'items', 'properties', 'additionalProperties', 'patternProperties', 'minProperties', 'maxProperties', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'pattern', 'minItems', 'maxItems', 'uniqueItems', 'anyOf', 'oneOf' );

/** @return list<string> */
function core_field_keys( string $type ): array {
	$ours = array_merge( \UnleashWP\Fields\ATTRIBUTE_KEYS, \UnleashWP\Fields\COMMON_OPTIONS, array( \UnleashWP\Fields\RULE_OPTION, \UnleashWP\Fields\OUTPUT_OPTION, \UnleashWP\Fields\TAB_OPTION, \UnleashWP\Fields\EDIT_IN_OPTION, \UnleashWP\Fields\WIDTH_OPTION, \UnleashWP\Fields\GLOBAL_OPTION ) );
	foreach ( catalogue_core() as $entry ) {
		if ( $entry['name'] === $type ) {
			$ours = array_merge( array_keys( describe( $type, array( $entry ) )['schema']['properties'] ?? array() ), $ours );
		}
	}
	$rest = function_exists( 'rest_get_allowed_schema_keywords' ) ? (array) rest_get_allowed_schema_keywords() : REST_SCHEMA_KEYS;
	return array_values( array_unique( array_merge( $ours, CORE_FIELD_KEYS, $rest, REST_SCHEMA_KEYS ) ) );
}

/** @return list<array<string,mixed>> the core part of catalogue(), without reading the site's types */
function catalogue_core(): array {
	return array_map(
		static fn( string $name ): array => array(
			'name'           => $name,
			'kind'           => 'core',
			'attribute_type' => $name,
			'options'        => core_options( $name ),
		),
		CORE_TYPES
	);
}

/**
 * @param array<mixed> $field
 * @return list<array{path:string,code:string,message:string,hint:string}>
 */
function core_field_problems( array $field ): array {
	$type     = (string) $field['type'];
	$valid    = core_field_keys( $type );
	$problems = array();
	foreach ( array( 'help', 'required', 'validate', 'dynamic', 'tab', \UnleashWP\Fields\EDIT_IN_OPTION, \UnleashWP\Fields\WIDTH_OPTION, \UnleashWP\Fields\GLOBAL_OPTION, \UnleashWP\Fields\OUTPUT_OPTION ) as $key ) {
		// An object's "required" may be the JSON Schema list of its keys.
		if ( ! array_key_exists( $key, $field ) || ( 'required' === $key && 'object' === $type && is_array( $field[ $key ] ) ) ) {
			continue;
		}
		foreach ( \UnleashWP\Fields\common_problems( array( $key => $field[ $key ] ), false ) as $one ) {
			$problems[] = problem( $key, 'bad_option_value', $one );
		}
	}
	if ( notices() && 'string' === $type && is_string( $field['format'] ?? null ) && ! format_checked( $field['format'] ) ) {
		$problems[] = problem( 'format', 'format_unchecked', 'core does not check the format "' . $field['format'] . '", so any text is saved', 'use the field type "email" or "url", which check their value, or a "pattern"' );
	}
	if ( array_key_exists( 'dynamic', $field ) ) {
		if ( ! \UnleashWP\Fields\bindable_target( '', $type, isset( $field['enum'] ) ) ) {
			$problems[] = problem( 'dynamic', 'dynamic_not_bindable', 'a "' . $type . '" field cannot take a bound value, so "dynamic" does nothing', 'remove "dynamic"; only a string field can be bound' );
		}
	}
	foreach ( array_keys( $field ) as $key ) {
		if ( ! in_array( $key, $valid, true ) ) {
			$problems[] = problem( (string) $key, 'unknown_option', 'unknown option "' . (string) $key . '"', suggest( (string) $key, $valid ) . article( $type ) . ' "' . $type . '" takes ' . quoted( $valid ) );
		}
	}
	return $problems;
}

const CORE_TYPES = array( 'string', 'integer', 'number', 'boolean' );

const LAYOUT_OPTIONS = array(
	'tab'       => array(
		'label'     => array( 'type' => 'string' ),
		'placement' => array(
			'type'    => 'string',
			'enum'    => array( 'top', 'left' ),
			'default' => 'top',
		),
	),
	'accordion' => array(
		'label' => array( 'type' => 'string' ),
		'open'  => array( 'type' => 'boolean' ),
	),
	'message'   => array(
		'message' => array( 'type' => 'string' ),
		'label'   => array( 'type' => 'string' ),
	),
);

const SCHEMA_WORDS = array( 'type', 'enum', 'default', 'minimum', 'maximum', 'items', 'properties', 'required' );

/**
 * @param mixed $schema
 * @return array<string,mixed>
 */
function tool_schema( $schema, int $depth = 0 ): array {
	if ( ! is_array( $schema ) || $depth > 8 ) {
		return array();
	}
	$out = array_intersect_key( $schema, array_flip( SCHEMA_WORDS ) );
	// Core reads enum and an object's required only as lists.
	foreach ( array( 'enum', 'required' ) as $word ) {
		if ( isset( $out[ $word ] ) && ( ! is_array( $out[ $word ] ) || ! array_is_list( $out[ $word ] ) ) ) {
			unset( $out[ $word ] );
		}
	}
	if ( isset( $out['items'] ) ) {
		$out['items'] = tool_schema( $out['items'], $depth + 1 );
	}
	if ( isset( $out['properties'] ) ) {
		$out['properties'] = is_array( $out['properties'] ) ? array_map( static fn( $one ) => tool_schema( $one, $depth + 1 ), $out['properties'] ) : array();
	}
	return $out;
}

/** @return array<string,array<string,mixed>> option name => schema; an option without one takes anything ({}) */
function core_options( string $type ): array {
	if ( 'boolean' === $type ) {
		return array();
	}
	$options = array(
		'enum' => array(
			'type'  => 'array',
			'items' => array( 'type' => $type ),
		),
	);
	if ( 'string' !== $type ) {
		foreach ( array( 'minimum', 'maximum', 'multipleOf' ) as $word ) {
			$options[ $word ] = array( 'type' => 'number' );
		}
	}
	return $options;
}

/** @return list<array{name:string,kind:string,options:array<string,array>,attribute_type?:string,attribute_types?:list<string>,active?:bool}> */
function catalogue(): array {
	$out = catalogue_core();
	foreach ( LAYOUT_OPTIONS as $name => $options ) {
		$out[] = array(
			'name'    => $name,
			'kind'    => 'layout',
			'options' => $options,
		);
	}
	$types = \UnleashWP\Fields\types();
	foreach ( $types as $name => $type ) {
		if ( array_key_exists( $name, LAYOUT_OPTIONS ) ) {
			continue;
		}
		$options = array();
		foreach ( $type['options'] as $option ) {
			$options[ $option ] = tool_schema( $type['options_schema'][ $option ] ?? array() );
		}
		$entry = array(
			'name'           => (string) $name,
			'kind'           => 'field',
			'attribute_type' => $type['attribute_type'],
			'options'        => $options,
		);
		if ( count( $type['attribute_types'] ) > 1 ) {
			$entry['attribute_types'] = $type['attribute_types'];
		}
		if ( ! $type['active'] ) {
			$entry['active']      = false;
			$entry['unavailable'] = \UnleashWP\Fields\unavailable( (string) $name, $types );
		}
		$out[] = $entry;
	}
	return $out;
}

/** @return array<string,mixed>|null null for a type the site does not know */
function describe( string $name, ?array $catalogue = null ): ?array {
	foreach ( $catalogue ?? catalogue() as $entry ) {
		if ( $entry['name'] !== $name ) {
			continue;
		}
		$kind  = $entry['kind'];
		$props = array(
			'type'  => array(
				'type' => 'string',
				'enum' => array( $name ),
			),
			'label' => array( 'type' => 'string' ),
		);
		if ( 'layout' !== $kind ) {
			$props['default'] = array( 'type' => $entry['attribute_types'] ?? $entry['attribute_type'] );
			$props[ \UnleashWP\Fields\TRANSLATE_KEY ] = array(
				'type' => 'string',
				'enum' => \UnleashWP\Fields\TRANSLATE_VALUES,
			);
			$props[ \UnleashWP\Fields\EDIT_IN_OPTION ] = array(
				'type' => 'string',
				'enum' => array( 'sidebar' ),
			);
			$props[ \UnleashWP\Fields\WIDTH_OPTION ] = array(
				'type'    => 'integer',
				'minimum' => \UnleashWP\Fields\WIDTH_LEAST,
				'maximum' => 100,
			);
			$props[ \UnleashWP\Fields\GLOBAL_OPTION ] = array( 'type' => 'string' );
		}
		$props['conditions'] = array(
			'type'  => 'array',
			'items' => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'field'    => array( 'type' => 'string' ),
						'operator' => array(
							'type' => 'string',
							'enum' => \UnleashWP\Fields\OPERATORS,
						),
						'value'    => array( 'type' => array( 'string', 'number', 'boolean' ) ),
					),
					'required'   => array( 'field', 'operator' ),
				),
			),
		);
		if ( 'field' === $kind ) {
			$props += array(
				'help'     => array( 'type' => 'string' ),
				'required' => array( 'type' => 'boolean' ),
				'toolbar'  => array( 'type' => array_values( array_unique( array_merge( array( 'boolean', 'object' ), (array) ( $entry['options']['toolbar']['type'] ?? array() ) ) ) ) ),
			);
		}
		$required = array( 'type' );
		if ( 'layout' === $kind ) {
			$required[] = array_key_first( $entry['options'] );
		}
		return $entry + array(
			'schema'  => array(
				'type'                 => 'object',
				'properties'           => $props + $entry['options'],
				'required'             => $required,
				// Core keeps any other key of its own attribute. Ours reports it as unknown_option.
				'additionalProperties' => 'core' === $kind,
			),
			'example' => example( $entry ),
		);
	}
	return null;
}

/** @return array<string,array<string,mixed>> */
function example( array $entry ): array {
	$name  = $entry['name'];
	$key   = (string) preg_replace( '/[^a-z0-9_]/', '_', strtolower( substr( (string) strrchr( '/' . $name, '/' ), 1 ) ) );
	$key = 'title' === $key || 1 !== preg_match( '/^[a-z]/', $key ) ? 'field' : $key;
	$field = array(
		'type'  => $name,
		'label' => ucfirst( str_replace( '_', ' ', $key ) ),
	);
	$title = array(
		'type'  => 'string',
		'label' => 'Title',
	);
	$fill  = array(
		'message' => 'Short words work best.',
		'choices' => array(
			'one' => 'One',
			'two' => 'Two',
		),
	);
	$field += array_intersect_key( ( 'field' === $entry['kind'] ? \UnleashWP\Fields\types()[ $name ]['example'] ?? array() : array() ) + $fill, $entry['options'] );
	return 'string' === $name ? array( 'title' => $title ) : array( 'title' => $title, $key => $field );
}
