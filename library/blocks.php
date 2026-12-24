<?php
// Fields on blocks from other plugins: a definition names a target block and adds its fields as attributes.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const EXTENDS_KEY = 'extends';

// The keys a definition with "extends" reads; "title" names its panel (title constant below).
const EXTENSION_KEYS = array( 'extends', 'easy_fields', 'title' );

// Runs after our own args filter, so the target's attributes are final.
const EXTEND_PRIORITY = 21;

// Core keeps the copy when a block is edited without Easy Fields.
const COPY_KEY = 'easyFields';

// Before "easy_fields" is built into attributes, which removes the key.
const COPY_PRIORITY = 3;

// A block comment with attributes, as core's block parser reads it.
const OPENER = '/<!--\s+wp:(?P<name>(?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?})\s+\/?-->/s';

/** @return array<string,array{fields:mixed,added:list<string>,titles?:array<string,string>}> */
function extended_blocks( ?string $target = null, ?array $entry = null ): array {
	static $extended = array();
	if ( null !== $target && null !== $entry && ! validate\collecting() ) {
		$extended[ $target ] = $entry;
	}
	return $extended;
}

/**
 * The fields of blocks that set autoRegister themselves: core keeps such a block without Easy Fields, but not these attributes.
 *
 * @param list<string> $keys
 * @return array<string,list<string>>
 */
function copied_blocks( ?string $name = null, array $keys = array() ): array {
	static $copied = array();
	if ( null !== $name ) {
		$copied[ $name ] = $keys;
		// No keys takes the block off the list again.
		$copied = array_filter( $copied );
	}
	return $copied;
}

function note_copied( $args, $name = '' ) {
	$fields = is_array( $args ) ? ( $args[ FIELDS_KEY ] ?? null ) : null;
	if ( is_array( $fields ) && is_auto_registered( $args ) && ! validate\collecting() ) {
		$by_hand = array_keys( is_array( $args['attributes'] ?? null ) ? $args['attributes'] : array() );
		copied_blocks( (string) $name, array_values( array_diff( array_map( 'strval', array_keys( $fields ) ), $by_hand, validate\CORE_ATTRIBUTES ) ) );
	}
	return $args;
}

/**
 * @param array<string,mixed> $attributes the target's attributes
 * @param list<string>        $added      names this definition added before, so they do not clash with themselves
 * @return array<string,mixed>
 */
function extension_attributes( string $target, array $attributes, $fields, array $added = array() ): array {
	if ( ! is_array( $fields ) ) {
		report( $target, FIELDS_KEY, array( validate\problem( '', 'fields_not_array', '"' . FIELDS_KEY . '" must be an array of fields by name', 'write "' . FIELDS_KEY . '" => array( "note" => array( "type" => "string", "label" => "Note" ) )' ) ), FIELDS_KEY );
		return $attributes;
	}
	foreach ( array_keys( $fields ) as $key ) {
		if ( array_key_exists( $key, $attributes ) && ! in_array( (string) $key, $added, true ) ) {
			report( $target, (string) $key, array( validate\problem( '', 'name_clash', 'the block "' . $target . '" has an attribute of this name; it stays as it is, the field is left out', 'rename the field, for example "' . $key . '_field"' ) ), FIELDS_KEY . '.' . $key );
			unset( $fields[ $key ] );
		}
	}
	$probe = array(
		FIELDS_KEY        => $fields,
		'supports'        => array( 'autoRegister' => true ),
		'render_callback' => '__return_empty_string',
	);
	if ( ! core_supported() ) {
		unsupported_args( $probe, $target, true );
		return $attributes;
	}
	$marker = CORE_MARKER;
	$built  = (array) ( filter_args( $marker( build_args( $probe, $target, true ) ), $target, true )['attributes'] ?? array() );
	foreach ( $built as $key => $attribute ) {
		// Core draws no field on a block that is not auto registered, so a plain field left to core is ours here.
		if ( is_array( $attribute ) && core_drew_control( $attribute ) && core_marks_type( is_string( $attribute['type'] ?? null ) ? $attribute['type'] : '' ) ) {
			recorded( $target, (string) $key, native_spec( $attribute, (string) $key, $built ) );
		}
		$attributes[ $key ] = is_array( $attribute ) ? take_control( $attribute ) : $attribute;
	}
	return $attributes;
}

// Where an extension's fields sit in the sidebar: one panel per extension, named by its title.
const TITLE_KEY = 'title';

/** @return string the panel title a definition names, or the source's own name, or '' */
function extension_title( array $args, string $source ): string {
	$title = $args[ TITLE_KEY ] ?? null;
	if ( is_string( $title ) && '' !== trim( $title ) ) {
		return trim( $title );
	}
	return '' === $source ? '' : ucwords( trim( str_replace( array( '-', '_' ), ' ', $source ) ) );
}

/**
 * @param array<string,mixed> $args   array( "extends" => "core/button", "title" => "Acme", "easy_fields" => array( ... ) )
 * @param string              $source the folder's theme or plugin slug, the panel title when the definition has none
 */
function extend_block( array $args, string $source = '' ): bool {
	$target = $args[ EXTENDS_KEY ] ?? null;
	if ( ! is_string( $target ) || 1 !== preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#D', $target ) ) {
		report( is_scalar( $target ) ? (string) $target : '', EXTENDS_KEY, array( target_problem( $target ) ), EXTENDS_KEY );
		return false;
	}
	foreach ( array_diff( array_keys( $args ), EXTENSION_KEYS ) as $key ) {
		report( $target, (string) $key, array( key_problem( (string) $key ) ), (string) $key );
	}
	if ( array_key_exists( TITLE_KEY, $args ) && ! title_ok( $args[ TITLE_KEY ] ) ) {
		report( $target, TITLE_KEY, array( title_problem() ), TITLE_KEY );
	}
	$before = extended_blocks()[ $target ] ?? array(
		'fields' => array(),
		'added'  => array(),
		'titles' => array(),
	);
	$fields = $args[ FIELDS_KEY ] ?? array();
	$title  = extension_title( $args, $source );
	$titles = $before['titles'] ?? array();
	foreach ( '' === $title || ! is_array( $fields ) ? array() : array_keys( $fields ) as $key ) {
		$titles[ (string) $key ] = $title;
	}
	extended_blocks(
		$target,
		array(
			'fields' => is_array( $fields ) && is_array( $before['fields'] ) ? array_merge( $before['fields'], $fields ) : $fields,
			'added'  => $before['added'],
			'titles' => $titles,
		)
	);
	$type = class_exists( '\WP_Block_Type_Registry' ) ? \WP_Block_Type_Registry::get_instance()->get_registered( $target ) : null;
	if ( null !== $type ) {
		$type->attributes = apply_extension( $target, is_array( $type->attributes ) ? $type->attributes : array() );
	}
	return true;
}

// Recorded, so a second pass does not report a clash with it.
function apply_extension( string $target, array $attributes ): array {
	$entry = extended_blocks()[ $target ] ?? null;
	if ( null === $entry ) {
		return $attributes;
	}
	$out = extension_attributes( $target, $attributes, $entry['fields'], $entry['added'] );
	extended_blocks(
		$target,
		array(
			'fields' => $entry['fields'],
			'titles' => $entry['titles'] ?? array(),
			'added'  => array_values( array_unique( array_merge( $entry['added'], array_map( 'strval', array_keys( array_diff_key( $out, $attributes ) ) ) ) ) ),
		)
	);
	return $out;
}

function extend_args( $args, $name = '' ) {
	if ( ! is_array( $args ) || ! isset( extended_blocks()[ (string) $name ] ) ) {
		return $args;
	}
	$args['attributes'] = apply_extension( (string) $name, is_array( $args['attributes'] ?? null ) ? $args['attributes'] : array() );
	return $args;
}

function target_problem( $target ): array {
	if ( ! is_string( $target ) || 1 !== preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#D', $target ) ) {
		return validate\problem( EXTENDS_KEY, 'bad_target', '"' . EXTENDS_KEY . '" must name a block as "namespace/slug"', 'write "' . EXTENDS_KEY . '" => "core/button"' );
	}
	$names = class_exists( '\WP_Block_Type_Registry' ) ? array_keys( \WP_Block_Type_Registry::get_instance()->get_all_registered() ) : array();
	return validate\problem( EXTENDS_KEY, 'unknown_block', '"' . $target . '" is no block this site registers', validate\suggest( $target, $names ) . 'name a registered block; the plugin that brings it must be active' );
}

function title_ok( $title ): bool {
	return is_string( $title ) && '' !== trim( $title );
}

function title_problem(): array {
	return validate\problem( TITLE_KEY, 'bad_title', '"' . TITLE_KEY . '" must be a non-empty string; the panel is named after the folder instead', 'write "' . TITLE_KEY . '" => "Acme add-on"' );
}

function render_unused_problem(): array {
	return validate\problem(
		'',
		'extension_render_unused',
		function_exists( '__' ) ? __( 'render.php is never used: a block that adds fields to another block keeps that block\'s output', 'easy-fields' ) : 'render.php is never used: a block that adds fields to another block keeps that block\'s output',
		function_exists( '__' ) ? __( 'remove render.php, or read the fields in a render_block filter', 'easy-fields' ) : 'remove render.php, or read the fields in a render_block filter'
	);
}

function key_problem( string $key ): array {
	return validate\problem( $key, 'extension_key', 'a definition with "' . EXTENDS_KEY . '" reads only "' . EXTENDS_KEY . '", "' . TITLE_KEY . '" and "' . FIELDS_KEY . '"; "' . $key . '" is left out', 'remove "' . $key . '"; the target block keeps its own settings' );
}

/** @param array<string,mixed> $args */
function extension_check( array $args, string $target = '' ): void {
	$target = '' === $target ? ( $args[ EXTENDS_KEY ] ?? null ) : $target;
	$type   = is_string( $target ) && class_exists( '\WP_Block_Type_Registry' ) ? \WP_Block_Type_Registry::get_instance()->get_registered( $target ) : null;
	if ( null === $type ) {
		validate\collect( target_problem( $target ) );
		return;
	}
	foreach ( array_diff( array_keys( $args ), EXTENSION_KEYS ) as $key ) {
		validate\collect( key_problem( (string) $key ) );
	}
	if ( array_key_exists( TITLE_KEY, $args ) && ! title_ok( $args[ TITLE_KEY ] ) ) {
		validate\collect( title_problem() );
	}
	$added = extended_blocks()[ $target ]['added'] ?? array();
	extension_attributes( $target, is_array( $type->attributes ) ? $type->attributes : array(), $args[ FIELDS_KEY ] ?? array(), $added );
}

function report_missing_targets(): void {
	if ( ! class_exists( '\WP_Block_Type_Registry' ) ) {
		return;
	}
	foreach ( array_keys( extended_blocks() ) as $target ) {
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( (string) $target ) ) {
			report( (string) $target, EXTENDS_KEY, array( target_problem( (string) $target ) ), EXTENDS_KEY );
		}
	}
}

function extension_editor_data(): void {
	$copies = array();
	foreach ( copied_blocks() as $name => $keys ) {
		foreach ( $keys as $key ) {
			$attribute = block_attribute( (string) $name, $key );
			if ( null !== $attribute ) {
				$copies[ $name ][ $key ] = array_intersect_key( $attribute, array_flip( array( 'type', 'default', 'enum' ) ) );
			}
		}
	}
	$out    = array();
	$panels = array();
	foreach ( extended_blocks() as $target => $entry ) {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( (string) $target );
		foreach ( null === $type ? array() : $entry['added'] as $key ) {
			$attribute              = $type->attributes[ $key ] ?? array();
			$out[ $target ][ $key ] = array_intersect_key( is_array( $attribute ) ? $attribute : array(), array_flip( array( 'type', 'default', 'enum' ) ) );
			if ( isset( $entry['titles'][ $key ] ) ) {
				$panels[ $target ][ $key ] = $entry['titles'][ $key ];
			}
		}
	}
	if ( ( array() === $out && array() === $copies ) || ! wp_script_is( SCRIPT, 'enqueued' ) ) {
		return;
	}
	$json   = wp_json_encode( (object) $out, JSON_HEX_TAG | JSON_HEX_AMP );
	$own    = wp_json_encode( (object) $copies, JSON_HEX_TAG | JSON_HEX_AMP );
	$titles = wp_json_encode( $panels, JSON_HEX_TAG | JSON_HEX_AMP );
	// The panel titles an editor reads to group the fields, one panel per extension.
	$panel_js = array() === $panels || false === $titles ? '' : ' window.unleashwp.fieldsData.extendPanels = ' . $titles . ';';
	if ( false !== $json && false !== $own ) {
		wp_add_inline_script( SCRIPT, 'window.unleashwp.fieldsData = window.unleashwp.fieldsData || {}; window.unleashwp.fieldsData.extends = ' . $json . '; window.unleashwp.fieldsData.copies = ' . $own . ';' . $panel_js, 'before' );
	}
}

/**
 * @param array<string,mixed>      $attrs
 * @param array<string,mixed>|null $present the attributes in the block comment, when $attrs has defaults filled in
 * @return array<string,mixed>
 */
function with_copy( string $name, array $attrs, ?array $present = null ): array {
	$copy    = $attrs['metadata'][ COPY_KEY ] ?? null;
	$present = $present ?? $attrs;
	if ( ! is_array( $copy ) ) {
		return $attrs;
	}
	foreach ( array_merge( extended_blocks()[ $name ]['added'] ?? array(), copied_blocks()[ $name ] ?? array() ) as $key ) {
		if ( array_key_exists( $key, $present ) || ! array_key_exists( $key, $copy ) ) {
			continue;
		}
		// A hand-edited copy may hold another type, and core would drop such an attribute too.
		$type = block_attribute( $name, $key )['type'] ?? null;
		if ( null === $type || ! function_exists( 'rest_validate_value_from_schema' ) || true === rest_validate_value_from_schema( $copy[ $key ], array( 'type' => $type ) ) ) {
			$attrs[ $key ] = $copy[ $key ];
		}
	}
	return $attrs;
}

function fill_from_copy( $parsed ) {
	if ( ! is_array( $parsed ) || ! is_string( $parsed['blockName'] ?? null ) || ! is_array( $parsed['attrs'] ?? null ) ) {
		return $parsed;
	}
	$parsed['attrs'] = with_copy( $parsed['blockName'], $parsed['attrs'] );
	return $parsed;
}

// The editor's unset(): a value the comment does not need, since it is the default or nothing.
function copy_unset( mixed $value, array $attribute ): bool {
	$hollow = static fn( $one ): bool => null === $one || '' === $one || ( ( is_array( $one ) || is_object( $one ) ) && array() === (array) $one );
	return null === $value || ( $hollow( $value ) && $hollow( $attribute['default'] ?? null ) ) || wp_json_encode( $value ) === wp_json_encode( $attribute['default'] ?? null );
}

// Keeps the copy of copied_blocks() in step on a save the editor did not write (REST, abilities, wp-cli), so an
// older copy never stands in for a newer value. A field missing from the comment keeps its copy.
function sync_copies( $content ) {
	if ( ! is_string( $content ) || array() === copied_blocks() || ! str_contains( $content, '<!--' ) ) {
		return $content;
	}
	$raw = wp_unslash( $content );
	$new = preg_replace_callback(
		OPENER,
		static function ( array $found ): string {
			$name  = $found['name'];
			$keys  = copied_blocks()[ $name ] ?? array();
			// Decoded as objects, so an empty {} stays {}.
			$attrs = array() === $keys ? null : json_decode( $found['attrs'] );
			if ( ! is_object( $attrs ) ) {
				return $found[0];
			}
			$metadata = is_object( $attrs->metadata ?? null ) ? $attrs->metadata : new \stdClass();
			$copy     = (array) ( $metadata->{COPY_KEY} ?? array() );
			$before   = wp_json_encode( $copy );
			foreach ( $keys as $key ) {
				$attribute = block_attribute( $name, $key );
				if ( null === $attribute || ! property_exists( $attrs, $key ) ) {
					continue;
				}
				if ( copy_unset( $attrs->$key, $attribute ) ) {
					unset( $copy[ $key ] );
				} else {
					$copy[ $key ] = $attrs->$key;
				}
			}
			if ( wp_json_encode( $copy ) === $before ) {
				return $found[0];
			}
			unset( $metadata->{COPY_KEY} );
			if ( array() !== $copy ) {
				$metadata->{COPY_KEY} = (object) $copy;
			}
			unset( $attrs->metadata );
			if ( array() !== (array) $metadata ) {
				$attrs->metadata = $metadata;
			}
			return str_replace( $found['attrs'], serialize_block_attributes( (array) $attrs ), $found[0] );
		},
		$raw
	);
	return null === $new || $new === $raw ? $content : wp_slash( $new );
}

const BINDABLE_COMPONENTS = array( '', 'textarea', 'image', 'link' );

function bindable_target( string $component, ?string $attribute_type, bool $has_enum ): bool {
	return in_array( $component, BINDABLE_COMPONENTS, true ) && ! $has_enum && ! in_array( $attribute_type, array( 'array', 'boolean' ), true ) && ( '' !== $component || 'string' === $attribute_type );
}

/**
 * @param array<string,mixed> $spec a recorded field: a marker field keeps the option under "options", a plain one on itself
 * @return list<string>
 */
function dynamic_sources( array $spec ): array {
	$dynamic = $spec['options']['dynamic'] ?? $spec['dynamic'] ?? null;
	if ( true === $dynamic ) {
		return DYNAMIC_SOURCES;
	}
	return is_array( $dynamic ) ? array_values( array_intersect( DYNAMIC_SOURCES, array_filter( $dynamic, 'is_string' ) ) ) : array();
}

function dynamic_allows( string $block_name, string $attribute, string $source ): bool {
	$spec = recorded()[ $block_name ][ $attribute ] ?? null;
	return ! is_array( $spec ) || in_array( $source, dynamic_sources( $spec ), true );
}

/**
 * @param mixed $value
 * @param mixed $block
 * @return mixed
 */
function dynamic_value( $value, $source = '', $args = array(), $block = null, $attribute = '' ) {
	if ( 'core/post-meta' === $source && $block instanceof \WP_Block && is_string( $attribute ) && ! dynamic_allows( $block->name, $attribute, 'post' ) ) {
		return null;
	}
	return $value;
}

/**
 * A developer changes the list with easy_fields_bindable_attributes( $names, $block_type, $attributes ).
 *
 * @param mixed $supported
 * @return mixed
 */
function bindable_attributes( $supported, $block_type = '' ) {
	if ( ! is_array( $supported ) || ! is_string( $block_type ) ) {
		return $supported;
	}
	$attributes = block_attributes( $block_type );
	$names      = array();
	foreach ( recorded()[ $block_type ] ?? array() as $name => $spec ) {
		$attribute = is_array( $attributes[ $name ] ?? null ) ? $attributes[ $name ] : array();
		if ( array() !== dynamic_sources( $spec ) && bindable_target( (string) ( $spec['component'] ?? '' ), $spec['attribute_type'] ?? null, isset( $attribute['enum'] ) || is_array( $spec['enum'] ?? null ) ) ) {
			$names[] = (string) $name;
		}
	}
	if ( function_exists( 'apply_filters' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- shared by every UnleashWP plugin
		$names = apply_filters( 'easy_fields_bindable_attributes', $names, $block_type, $attributes );
	}
	return array() === $names || ! is_array( $names ) ? $supported : array_values( array_unique( array_merge( $supported, array_map( 'strval', $names ) ) ) );
}

function blocks_hooks(): void {
	if ( ! function_exists( 'add_filter' ) ) {
		return;
	}
	add_filter( 'register_block_type_args', __NAMESPACE__ . '\\extend_args', EXTEND_PRIORITY, 2 );
	if ( core_supported() ) {
		add_filter( 'register_block_type_args', __NAMESPACE__ . '\\note_copied', COPY_PRIORITY, 2 );
		// After core's kses at 10, so the copy holds what kses let through.
		add_filter( 'content_save_pre', __NAMESPACE__ . '\\sync_copies', 20 );
	}
	add_action( 'wp_loaded', __NAMESPACE__ . '\\report_missing_targets' );
	add_filter( 'render_block_data', __NAMESPACE__ . '\\fill_from_copy' );
	add_filter( 'block_bindings_supported_attributes', __NAMESPACE__ . '\\bindable_attributes', 10, 2 );
	add_filter( 'block_bindings_source_value', __NAMESPACE__ . '\\dynamic_value', 10, 5 );
	// Runs after the editor data at priority 100, whose fieldsData this adds to.
	add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\extension_editor_data', 101 );
}
