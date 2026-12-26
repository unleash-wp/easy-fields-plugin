<?php
// One field array for blocks, post groups and options pages. It becomes the marked attribute the rest reads.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const FIELDS_KEY = 'easy_fields';

const ATTRIBUTE_KEYS = array( 'type', 'label', 'default', 'conditions', 'name', 'public', TRANSLATE_KEY );

// Every stored value stays as it is: core takes a text for a list and any array for an object, so the order counts.
const ANY_TYPE = array( 'string', 'integer', 'number', 'boolean', 'array', 'object', 'null' );

const LAYOUT_TYPES = array( 'tab', 'accordion', 'message' );

const TAB_PLACEMENTS = array( 'top', 'left' );

/** @return array<string,list<array<string,mixed>>> */
function layouts( ?string $block = null, ?array $sections = null ): array {
	static $layouts = array();
	if ( null !== $block && null !== $sections ) {
		if ( validate\collecting() ) {
			validate\seen( '@taken ' . $block );
		} else {
			$layouts[ $block ] = $sections;
		}
	}
	return $layouts;
}

// The developer picks it in block.php. It is never stored in a post.
const EDIT_MODE_KEY = 'edit_mode';
const EDIT_MODES    = array( 'sidebar', 'inline', 'panel', 'live' );

/** @return array<string,string> block name => edit mode, only blocks that name one */
function edit_modes( ?string $block = null, ?string $mode = null ): array {
	static $modes = array();
	if ( null !== $block && null !== $mode && ! validate\collecting() ) {
		$modes[ $block ] = $mode;
	}
	return $modes;
}

// A dry run records no mode, so it keeps a mark of its own.
function edits_elsewhere( string $block ): bool {
	return validate\collecting() ? isset( validate\seen()[ '@elsewhere ' . $block ] ) : 'sidebar' !== ( edit_modes()[ $block ] ?? 'sidebar' );
}

// Taken off the args so core never sees the key.
function edit_mode_args( $args, $name ) {
	if ( ! is_array( $args ) || ! array_key_exists( EDIT_MODE_KEY, $args ) ) {
		return $args;
	}
	$mode = $args[ EDIT_MODE_KEY ];
	$name = (string) $name;
	unset( $args[ EDIT_MODE_KEY ] );
	if ( ! in_array( $mode, EDIT_MODES, true ) ) {
		$guess = is_string( $mode ) ? validate\suggest( $mode, EDIT_MODES ) : '';
		report( $name, EDIT_MODE_KEY, array( validate\problem( '', 'bad_edit_mode', '"' . EDIT_MODE_KEY . '" must be ' . validate\quoted( EDIT_MODES ), $guess . 'until then the fields show in the "sidebar"' ) ), EDIT_MODE_KEY );
		return $args;
	}
	edit_modes( $name, $mode );
	if ( validate\collecting() && 'sidebar' !== $mode ) {
		validate\seen( '@elsewhere ' . $name );
	}
	return $args;
}

// A field of a reserved type whose plugin is off: kept and read only, its stored shape unknown.
function kept_field( mixed $field ): bool {
	return is_array( $field ) && ANY_TYPE === ( $field['type'] ?? null ) && is_array( $field[ MARKER ] ?? null );
}

/**
 * @param array<mixed> $fields name => field
 * @return array{fields:array<mixed>,sections:list<array<string,mixed>>,problems:array<string,list<array>>}
 */
function layout_split( array $fields ): array {
	$plain    = array();
	$entries  = array();
	$problems = array();
	foreach ( $fields as $name => $field ) {
		if ( is_array( $field ) && in_array( $field['type'] ?? null, LAYOUT_TYPES, true ) && ! array_key_exists( MARKER, $field ) ) {
			$entries[ (string) $name ] = $field;
			continue;
		}
		$plain[ $name ] = $field;
	}
	if ( array() === $entries ) {
		return array(
			'fields'   => $fields,
			'sections' => array(),
			'problems' => array(),
		);
	}
	$names    = array_map( 'strval', array_keys( $plain ) );
	$ids      = array();
	$sections = array( array( 'type' => '', 'name' => '', 'label' => '', 'open' => true, 'conditions' => null, 'items' => array() ) );
	foreach ( $fields as $name => $field ) {
		$name = (string) $name;
		if ( ! isset( $entries[ $name ] ) ) {
			$sections[ count( $sections ) - 1 ]['items'][] = array( 'field' => $name );
			continue;
		}
		$type  = $field['type'];
		$label = $field['label'] ?? '';
		$wrong = null;
		if ( 'message' === $type && ! is_string( $field['message'] ?? null ) ) {
			$wrong = validate\problem( 'message', 'layout_message', 'a message needs "message" => its text', 'add "message" => "Your text"' );
		} elseif ( ! is_string( $label ) || ( '' === $label && 'message' !== $type ) ) {
			$wrong = validate\problem( 'label', 'layout_label', 'a ' . $type . ' needs "label" => its title as text', 'add "label" => "Title"' );
		}
		if ( null !== $wrong ) {
			$problems[ $name ] = array( $wrong );
			continue;
		}
		$conditions = null;
		if ( array_key_exists( 'conditions', $field ) ) {
			$why = condition_issues( $field['conditions'], $names, $name );
			if ( array() === $why ) {
				$conditions = array() === $field['conditions'] ? null : $field['conditions'];
			} else {
				$problems[ $name ] = validate\with_outcome( $why, 'it shows always' );
			}
		}
		$entry = array(
			'type'       => $type,
			'name'       => $name,
			'label'      => $label,
			'conditions' => $conditions,
		);
		if ( 'tab' === $type ) {
			$placement = $field['placement'] ?? 'top';
			if ( ! in_array( $placement, TAB_PLACEMENTS, true ) ) {
				$problems[ $name ] = array_merge( $problems[ $name ] ?? array(), array( validate\problem( 'placement', 'bad_placement', '"placement" must be ' . validate\quoted( TAB_PLACEMENTS ), 'the tabs stay on top' ) ) );
				$placement         = 'top';
			}
			$last = $sections[ count( $sections ) - 1 ];
			if ( 'tab' === $last['type'] ) {
				if ( array_key_exists( 'placement', $field ) && $placement !== $last['placement'] ) {
					$problems[ $name ] = array_merge( $problems[ $name ] ?? array(), array( validate\problem( 'placement', 'mixed_placement', 'tabs that follow each other sit in one row, and its placement is the first tab\'s: "' . $last['placement'] . '"', 'give every tab of the row the same "placement"' ) ) );
				}
				$placement = $last['placement'];
			}
			$entry['placement'] = $placement;
		}
		if ( 'message' === $type ) {
			// Two keys that read the same there (a.b, a-b) get a number.
			$id = (string) preg_replace( '/[^A-Za-z0-9_-]/', '-', $name );
			if ( isset( $ids[ $id ] ) ) {
				$n = 2;
				while ( isset( $ids[ $id . '-' . $n ] ) ) {
					++$n;
				}
				$problems[ $name ] = array( validate\problem( '', 'message_id_taken', 'its id "' . $id . '" is taken by another message; it gets "' . $id . '-' . $n . '"', 'give each message a key of letters, digits, "_" and "-" that no other has' ) );
				$id               .= '-' . $n;
			}
			$ids[ $id ] = true;
			$sections[ count( $sections ) - 1 ]['items'][] = $entry + array(
				'message' => $field['message'],
				'id'      => $id,
			);
			continue;
		}
		$sections[] = $entry + array(
			'open'  => true === ( $field['open'] ?? false ),
			'items' => array(),
		);
	}
	$sections = array_values( array_filter( $sections, static fn( array $section ): bool => array() !== $section['items'] ) );
	return array(
		'fields'   => $plain,
		'sections' => $sections,
		'problems' => $problems,
	);
}

/**
 * @param array<string,mixed> $field
 * @return list<array{path:string,code:string,message:string,hint:string}>
 */
function translate_problems( array $field ): array {
	return ! array_key_exists( TRANSLATE_KEY, $field ) || in_array( $field[ TRANSLATE_KEY ], TRANSLATE_VALUES, true ) ? array() : array(
		validate\problem( TRANSLATE_KEY, 'bad_translate', '"translate" must be ' . validate\quoted( TRANSLATE_VALUES ), 'until then a text is translated and any other value copied' ),
	);
}

/**
 * @param mixed                                  $field
 * @param array<string,array<string,mixed>>|null $types
 * @return array{field:array<string,mixed>|null,problems:list<array{path:string,code:string,message:string,hint:string}>,notes?:list<array>}
 */
function field_attribute( $field, ?array $types = null ): array {
	if ( ! is_array( $field ) ) {
		return array(
			'field'    => null,
			'problems' => array( validate\problem( '', 'field_not_array', 'a field must be an array', 'write array( "type" => "string", "label" => "Title" )' ) ),
		);
	}
	$type = $field['type'] ?? null;
	if ( array_key_exists( MARKER, $field ) ) {
		return array(
			'field'    => $field,
			'problems' => array(),
		);
	}
	// An unknown key costs a core field nothing, as core keeps it.
	if ( in_array( $type, ATTRIBUTE_TYPES, true ) ) {
		return array(
			'field'    => $field,
			'problems' => array(),
			'notes'    => array_merge( validate\core_field_problems( $field ), translate_problems( $field ) ),
		);
	}
	$types ??= types_for_render();
	if ( ! is_string( $type ) || ! isset( $types[ $type ] ) ) {
		$known = array_column( validate\catalogue(), 'name' );
		$said  = validate\problem( 'type', 'unknown_type', validate\no_type( $type ), validate\type_hint( is_scalar( $type ) ? (string) $type : '', $known ) );
		// A reserved type whose plugin is off keeps its attribute and says why. Core wants a "type" at every render.
		if ( is_string( $type ) && in_array( $type, reserved_types(), true ) ) {
			$attribute = array_intersect_key( $field, array_flip( array_diff( ATTRIBUTE_KEYS, array( 'type', 'enum' ) ) ) );
			$attribute['type']   = ANY_TYPE;
			$attribute[ MARKER ] = array( 'component' => $type ) + array_diff_key( $field, array_flip( ATTRIBUTE_KEYS ) );
			return array(
				'field'    => $attribute,
				'problems' => array(),
				'notes'    => array( $said ),
			);
		}
		return array(
			'field'    => null,
			'problems' => array( $said ),
		);
	}
	$options   = array_diff_key( $field, array_flip( ATTRIBUTE_KEYS ) );
	$attribute = array_intersect_key( $field, array_flip( ATTRIBUTE_KEYS ) );
	$attribute['type'] = true === ( $options['multiple'] ?? null ) && in_array( 'array', $types[ $type ]['attribute_types'], true ) ? 'array' : $types[ $type ]['attribute_type'];
	if ( true === ( $options['with_title'] ?? null ) && in_array( 'object', $types[ $type ]['attribute_types'], true ) ) {
		$attribute['type'] = 'object';
	}

	$problems = array();
	$notes    = translate_problems( $field );
	if ( is_callable( $types[ $type ]['nested_options'] ?? null ) ) {
		try {
			$nested   = (array) call_user_func( $types[ $type ]['nested_options'], $options, static fn( $sub ): array => field_attribute( $sub, $types ) );
			$options  = (array) ( $nested['options'] ?? $options );
			$problems = (array) ( $nested['problems'] ?? array() );
			$notes    = array_merge( $notes, (array) ( $nested['notes'] ?? array() ) );
		} catch ( \Throwable $error ) {
			$problems[] = validate\problem( '', 'type_failed', 'the type\'s nested_options threw', 'the field type has a fault; tell its author' );
		}
	}
	$attribute[ MARKER ] = array( 'component' => $type ) + $options;
	return array(
		'field'    => array() === $problems ? $attribute : null,
		'problems' => $problems,
		'notes'    => $notes,
	);
}

/**
 * @param array<mixed> $fields name => field
 * @return array{fields:array<string,array<string,mixed>>,problems:array<string,list<string>>,issues:array<string,list<array>>,sections:list<array<string,mixed>>}
 */
function field_attributes( array $fields ): array {
	$split    = layout_split( $fields );
	$fields   = $split['fields'];
	$out      = array();
	$problems = $split['problems'];
	$types    = null;
	foreach ( $fields as $name => $field ) {
		if ( null === $types && is_array( $field ) && ! array_key_exists( MARKER, $field ) && ! in_array( $field['type'] ?? null, ATTRIBUTE_TYPES, true ) ) {
			$types = types_for_render();
		}
		$turned = field_attribute( $field, $types );
		if ( null === $turned['field'] ) {
			$problems[ (string) $name ] = $turned['problems'];
			continue;
		}
		if ( array() !== ( $turned['notes'] ?? array() ) ) {
			$problems[ (string) $name ] = $turned['notes'];
		}
		$out[ $name ] = $turned['field'];
	}
	return array(
		'fields'   => $out,
		'problems' => array_map( static fn( array $list ): array => array_column( $list, 'message' ), $problems ),
		'issues'   => $problems,
		'sections' => $split['sections'],
	);
}

function core_lacks( array $attribute ): bool {
	return true === ( $attribute['required'] ?? null ) || ! empty( $attribute['help'] ) || ! empty( $attribute['toolbar'] ) || ! empty( $attribute['dynamic'] ) || isset( $attribute[ WIDTH_OPTION ] ) || isset( $attribute[ GLOBAL_OPTION ] );
}

function render_reported( string $block, bool $mark = false ): bool {
	static $said = array();
	if ( validate\collecting() ) {
		if ( $mark ) {
			validate\seen( '@render ' . $block );
		}
		return isset( validate\seen()[ '@render ' . $block ] );
	}
	if ( $mark ) {
		$said[ $block ] = true;
	}
	return isset( $said[ $block ] );
}

function build_args( $args, $name = '', bool $own = false ) {
	if ( ! $own && validate\collecting() ) {
		return validate\aside( static fn() => build_args( $args, $name, true ) );
	}
	$args = edit_mode_args( $args, $name );
	$args = is_array( $args ) && array_key_exists( INNER_KEY, $args ) ? inner_args( $args, (string) $name ) : $args;
	if ( ! is_array( $args ) || ! array_key_exists( FIELDS_KEY, $args ) ) {
		return $args;
	}
	$fields = $args[ FIELDS_KEY ];
	unset( $args[ FIELDS_KEY ] );
	$name = (string) $name;
	if ( ! is_array( $fields ) ) {
		report( $name, FIELDS_KEY, array( validate\problem( '', 'fields_not_array', '"' . FIELDS_KEY . '" must be an array of fields by name', 'write "' . FIELDS_KEY . '" => array( "title" => array( "type" => "string", "label" => "Title" ) )' ) ), FIELDS_KEY );
		return $args;
	}
	$built      = field_attributes( $fields );
	$attributes = is_array( $args['attributes'] ?? null ) ? $args['attributes'] : array();
	foreach ( $built['issues'] as $key => $problems ) {
		// A plugin that is only off is no mistake: the check names it, a page load does not.
		if ( validate\collecting() || ! kept_field( $built['fields'][ $key ] ?? null ) ) {
			report( $name, (string) $key, $problems, FIELDS_KEY . '.' . $key );
		}
	}
	$draw = false;
	foreach ( $built['fields'] as $key => $attribute ) {
		if ( array_key_exists( $key, $attributes ) ) {
			report( $name, (string) $key, array( validate\problem( '', 'name_clash', 'an attribute of this name is written by hand too; it stays, the field from "' . FIELDS_KEY . '" is left out', 'rename the field or remove the attribute from "attributes"' ) ), FIELDS_KEY . '.' . $key );
			continue;
		}
		if ( in_array( (string) $key, validate\CORE_ATTRIBUTES, true ) ) {
			report( $name, (string) $key, array( validate\problem( '', 'reserved_name', 'WordPress gives every block an attribute of this name', 'rename the field, for example "' . $key . '_field"' ) ), FIELDS_KEY . '.' . $key );
		}
		if ( in_array( $attribute['type'] ?? null, array( 'array', 'object' ), true ) && ! array_key_exists( MARKER, $attribute ) ) {
			report( $name, (string) $key, array( validate\problem( 'type', 'core_unchecked', 'core draws no field for an "' . $attribute['type'] . '" attribute, so nothing can be entered', 'use a field type for lists, such as "checkbox" or a "select" with "multiple" => true' ) ), FIELDS_KEY . '.' . $key );
		}
		if ( validate\collecting() ) {
			validate\seen( (string) $key );
			if ( is_array( $fields[ $key ] ?? null ) && array_key_exists( MARKER, $fields[ $key ] ) ) {
				validate\seen( '@marked ' . $key );
			}
		}
		$attribute = without_rule( $name, (string) $key, $attribute );
		// A block that turns with_title on later keeps its stored URL string, which core would drop as not an object.
		if ( is_titled( $attribute ) ) {
			$attribute['type'] = array( 'object', 'string' );
		}
		$attributes[ $key ] = $attribute;
		$draw               = $draw || ( ! array_key_exists( MARKER, $attribute ) && core_lacks( $attribute ) );
	}
	$args['attributes'] = $attributes;
	// Core's field knows none of these settings, so a block with one is drawn here even without a field type or a tab.
	if ( $draw || array() !== $built['sections'] ) {
		layouts( $name, $built['sections'] );
	}
	if ( empty( $args['render_callback'] ) ) {
		render_reported( $name, true );
		report( $name, FIELDS_KEY, array( validate\problem( 'render_callback', 'no_render', 'the block needs a "render_callback", or a render.php beside its block.php', 'add "render_callback" => "acme_render_card", the name of your function' ) ), '' );
	}
	if ( ! isset( $args['supports']['autoRegister'] ) ) {
		$args['supports']                 = is_array( $args['supports'] ?? null ) ? $args['supports'] : array();
		$args['supports']['autoRegister'] = true;
	}
	return html_off( $args, (string) $name );
}

function unsupported_args( $args, $name = '', bool $own = false ) {
	if ( ! $own && validate\collecting() ) {
		return validate\aside( static fn() => unsupported_args( $args, $name, true ) );
	}
	static $said = false;
	if ( is_array( $args ) ) {
		unset( $args[ EDIT_MODE_KEY ], $args[ INNER_KEY ] );
	}
	if ( ! is_array( $args ) || ! array_key_exists( FIELDS_KEY, $args ) ) {
		return $args;
	}
	unset( $args[ FIELDS_KEY ] );
	if ( ! $said || validate\collecting() ) {
		$said = $said || ! validate\collecting();
		report( (string) $name, FIELDS_KEY, array( validate\problem( '', 'unsupported_wordpress', 'this WordPress has no PHP-only blocks with auto register (7.0+); the fields stay out', 'update WordPress to 7.0 or later' ) ), FIELDS_KEY );
	}
	return $args;
}
