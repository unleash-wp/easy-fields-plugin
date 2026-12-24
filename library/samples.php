<?php
// A sample value per field type, for a preview with nothing filled in yet.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields\samples;

use const UnleashWP\Fields\MARKER;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Image and file stay null: a preview makes no attachment.
const SAMPLES = array(
	'string'           => 'Sample text',
	'integer'          => 1,
	'number'           => 1.5,
	'boolean'          => true,
	'array'            => array(),
	'object'           => array(),
	'textarea'         => 'Sample text',
	'wysiwyg'          => '<p>Sample text</p>',
	'link'             => 'https://example.com/',
	'oembed'           => 'https://example.com/',
	'email'            => 'name@example.com',
	'url'              => 'https://example.com/',
	'tel'              => '+1 555 0100',
	'color'            => 'var:preset|color|contrast',
	'date_picker'      => '2026-01-01',
	'date_time_picker' => '2026-01-01 12:00:00',
	'time_picker'      => '12:00:00',
	'true_false'       => true,
	'image'            => null,
	'file'             => null,
);

/** @param array<string,mixed> $field a field of the field array, or a marked attribute */
function value( array $field ): mixed {
	if ( array_key_exists( 'default', $field ) ) {
		return $field['default'];
	}
	$marker  = is_array( $field[ MARKER ] ?? null ) ? $field[ MARKER ] : null;
	$type    = (string) ( $marker['component'] ?? $field['type'] ?? '' );
	$options = $marker ?? $field;
	if ( in_array( $type, array( 'select', 'radio', 'button_group', 'checkbox' ), true ) ) {
		$first = first_choice( $options['choices'] ?? null );
		$list  = 'checkbox' === $type || ( 'select' === $type && true === ( $options['multiple'] ?? false ) );
		return $list ? ( null === $first ? array() : array( $first ) ) : ( $first ?? '' );
	}
	return SAMPLES[ $type ] ?? null;
}

function first_choice( $choices ): ?string {
	$choices = $choices instanceof \Closure ? \UnleashWP\Fields\list_of( $choices, true ) : $choices;
	if ( ! is_array( $choices ) || array() === $choices ) {
		return null;
	}
	$key   = array_key_first( $choices );
	$label = $choices[ $key ];
	if ( is_array( $label ) && array_key_exists( 'value', $label ) ) {
		$value = $label['value'];
	} else {
		$value = array_is_list( $choices ) ? $label : $key;
	}
	return is_scalar( $value ) ? (string) $value : null;
}
