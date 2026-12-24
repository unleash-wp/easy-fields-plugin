<?php
// A stored field value made safe for a render_callback, by the type that drew the field.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @return array<string,mixed>|null the attribute definition, or null */
function block_attribute( string $block, string $key ): ?array {
	$attribute = block_attributes( $block )[ $key ] ?? null;
	return is_array( $attribute ) ? $attribute : null;
}

/** @return array<string,mixed> the block type's attributes, or none */
function block_attributes( string $block ): array {
	if ( '' === $block || ! class_exists( '\\WP_Block_Type_Registry' ) ) {
		return array();
	}
	$type = \WP_Block_Type_Registry::get_instance()->get_registered( $block );
	return is_object( $type ) && is_array( $type->attributes ?? null ) ? $type->attributes : array();
}

// Called on every render and for every block, so the filter runs once per request unless a callback was added or swapped.
/** @return array<string,array<string,mixed>> */
function types_for_render(): array {
	static $cache = null;
	static $seen  = null;
	$now          = array();
	foreach ( array( TYPES_FILTER, EXTEND_FILTER ) as $filter ) {
		$hook  = $GLOBALS['wp_filter'][ $filter ] ?? null;
		$now[] = is_object( $hook ) && isset( $hook->callbacks ) && is_array( $hook->callbacks ) ? array_map( 'array_keys', $hook->callbacks ) : array();
	}
	if ( null === $cache || $now !== $seen ) {
		$cache = types();
		$seen  = $now;
	}
	return $cache;
}

/**
 * @param mixed $value
 * @return mixed
 */
function plain( $value ) {
	if ( is_string( $value ) ) {
		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $value ) : $value;
	}
	if ( ! is_array( $value ) ) {
		return $value;
	}
	$out = array();
	foreach ( $value as $key => $item ) {
		$out[ is_string( $key ) ? plain( $key ) : $key ] = plain( $item );
	}
	return $out;
}

/**
 * @param \WP_Block|string|mixed $block
 * @param array<string,mixed>    $args
 */
function get( $block, string $name, array $args = array() ): mixed {
	// Anything that throws costs this value, never the page.
	try {
		$post   = post_of( $block );
		$option = is_object( $block ) && is_string( $block->unleashwp_option ?? null ) ? $block->unleashwp_option : null;
		// A term or a user, or a post of a type this field is none of (a menu item's): whoever registered such fields answers with the
		// definition, the stored value and the siblings.
		$unknown = null === $post || null === group_field( $post['type'], $name );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, unleashwp_fields_object
		$object = $unknown && null === $option && function_exists( 'apply_filters' ) ? apply_filters( OBJECT_FILTER, null, $block, $name ) : null;
		if ( is_array( $object ) ) {
			$block_name = (string) ( $object['type'] ?? '' );
			$attribute  = $object['field'] ?? null;
			$value      = $object['value'] ?? null;
			$siblings   = (array) ( $object['siblings'] ?? array() );
			$read       = is_callable( $object['read'] ?? null ) ? $object['read'] : static fn( string $other ) => null;
			unset( $args['attributes'] );
		} elseif ( null !== $option ) {
			$block_name = '';
			$attribute  = options_field( $option, $name );
			$value      = null === $attribute ? null : stored_option_value( $option, $name, $attribute );
			$siblings   = option_group_of( $option, $name );
			$read       = static fn( string $other ) => stored_option_value( $option, $other, $siblings[ $other ] );
			unset( $args['attributes'] );
		} elseif ( null !== $post ) {
			$block_name = $post['type'];
			$attribute  = group_field( $post['type'], $name );
			$value      = null === $attribute ? null : stored_post_value( $post['id'], $name, $attribute );
			$siblings   = group_of( $post['type'], $name );
			$read       = static fn( string $other ) => stored_post_value( $post['id'], $other, $siblings[ $other ] );
			unset( $args['attributes'] );
		} else {
			$block_name = is_object( $block ) && is_string( $block->name ?? null ) ? $block->name : ( is_string( $block ) ? $block : '' );
			$attributes = is_object( $block ) && is_array( $block->attributes ?? null ) ? $block->attributes : ( is_array( $args['attributes'] ?? null ) ? $args['attributes'] : array() );
			unset( $args['attributes'] );
			// A WP_Block has defaults filled in, so its parsed attrs tell whether the comment holds the value.
			$present    = is_object( $block ) && is_array( $block->parsed_block['attrs'] ?? null ) ? $block->parsed_block['attrs'] : null;
			$attributes = with_copy( $block_name, $attributes, $present );
			$attribute  = '' === $block_name ? null : block_attribute( $block_name, $name );
			$value      = array_key_exists( $name, $attributes ) ? $attributes[ $name ] : ( $attribute['default'] ?? null );
			$siblings   = block_attributes( $block_name );
			$read       = static fn( string $other ) => array_key_exists( $other, $attributes ) ? $attributes[ $other ] : ( $siblings[ $other ]['default'] ?? null );
		}
		// Hidden only where the visibility filter says so.
		$rule_read = static fn( string $other ) => rule_value( $read( $other ), $siblings[ $other ] ?? null );
		if ( is_array( $attribute ) && ! field_shown( $attribute, $name, array_map( 'strval', array_keys( $siblings ) ), $rule_read ) ) {
			$value = null;
		}
		$marker    = is_array( $attribute[ MARKER ] ?? null ) ? $attribute[ MARKER ] : null;
		$component = is_string( $marker['component'] ?? null ) ? $marker['component'] : '';
		$type      = '' === $component ? null : ( types_for_render()[ $component ] ?? null );
		$options   = is_array( $marker ) ? $marker : array();
		unset( $options['component'] );

		$composite = composite( $attribute );
		if ( null !== $composite ) {
			$value = while_reading( static fn() => ( $composite['value'] )( $value, $args ) );
		} elseif ( null === $type && null === $value && 'string' === ( $attribute['type'] ?? null ) ) {
			$value = '';
		} else {
			$value = while_reading(
				static function () use ( $type, $value, $options, $args ) {
					$value = null === $type || null === $type['sanitize'] ? plain( $value ) : call_user_func( $type['sanitize'], $value, $options );
					return null === $type || null === $type['get'] ? $value : call_user_func( $type['get'], $value, $options, $args );
				}
			);
		}
		if ( null === $composite && true === ( $args['html'] ?? false ) && ( null === $type || null === $type['get'] ) ) {
			// The plugin behind the type is off: its icon name or ID is nothing for a visitor to read. A plain type keeps its text.
			// A block's short form without its type is no attribute at all: only its text is known to be text.
			$plain   = 'tel' === $component || 'file' !== $component && in_array( $component, RESERVED_TYPES_COMMON, true );
			$missing = null === $attribute ? ! is_string( $value ) : null === $type && '' !== $component && ! $plain;
			$value   = is_scalar( $value ) && ! is_bool( $value ) && ! $missing ? esc_html( (string) $value ) : '';
		}
		// The last word for a developer. It gets data under the same contract:
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, unleashwp_fields_value; shared by every UnleashWP plugin
		return function_exists( 'apply_filters' ) ? apply_filters( VALUE_FILTER, $value, $name, null === $type ? '' : $component, $block_name, $args ) : $value;
	} catch ( \Throwable $error ) {
		report_type( $component ?? '', 'reading field "' . $name . '" threw; easy_fields_get() gave null' );
		return null;
	}
}
