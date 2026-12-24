<?php
// The field types the form offers, in the categories of its picker.

declare(strict_types=1);

namespace EasyFields\Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @return array<string,array{label:string,types:array<string,array{label:string,icon?:string}>}> category => its types */
function type_categories(): array {
	$label      = static fn( string $text ): array => array( 'label' => $text );
	$categories = array(
		'text'   => array(
			'label' => __( 'Text', 'easy-fields' ),
			'types' => array(
				'string'   => $label( __( 'Text', 'easy-fields' ) ),
				'textarea' => $label( __( 'Text area', 'easy-fields' ) ),
				'wysiwyg'  => $label( __( 'Rich text', 'easy-fields' ) ),
				'number'   => $label( __( 'Number', 'easy-fields' ) ),
				'email'    => $label( __( 'Email', 'easy-fields' ) ),
				'tel'      => $label( __( 'Phone', 'easy-fields' ) ),
			),
		),
		'choice' => array(
			'label' => __( 'Choice', 'easy-fields' ),
			'types' => array(
				'select'       => $label( __( 'Dropdown', 'easy-fields' ) ),
				'radio'        => $label( __( 'Radio buttons', 'easy-fields' ) ),
				'button_group' => $label( __( 'Button group', 'easy-fields' ) ),
				'checkbox'     => $label( __( 'Checkboxes', 'easy-fields' ) ),
				'true_false'   => $label( __( 'Yes/No', 'easy-fields' ) ),
			),
		),
		'media'  => array(
			'label' => __( 'Media and links', 'easy-fields' ),
			'types' => array(
				'image'  => $label( __( 'Image', 'easy-fields' ) ),
				'file'   => $label( __( 'File', 'easy-fields' ) ),
				'oembed' => $label( __( 'Embed', 'easy-fields' ) ),
				'link'   => $label( __( 'Link', 'easy-fields' ) ),
				'url'    => $label( __( 'URL', 'easy-fields' ) ),
			),
		),
		'date'   => array(
			'label' => __( 'Date and color', 'easy-fields' ),
			'types' => array(
				'date_picker'      => $label( __( 'Date', 'easy-fields' ) ),
				'date_time_picker' => $label( __( 'Date and time', 'easy-fields' ) ),
				'time_picker'      => $label( __( 'Time', 'easy-fields' ) ),
				'color'            => $label( __( 'Color', 'easy-fields' ) ),
			),
		),
	);
	$own        = own_types();
	foreach ( $own as $name => $type ) {
		$key                 = isset( $categories[ $type['category'] ] ) ? $type['category'] : sanitize_title( $type['category'] );
		$categories[ $key ] ??= array( 'label' => $type['category'], 'types' => array() );
		$categories[ $key ]['types'][ $name ] = array( 'label' => $type['label'], 'icon' => $type['icon'] );
	}
	/**
	 * Move, rename or leave out field types and categories in the picker. Fields that use a type left out keep it.
	 *
	 * @param array $categories key => array( 'label' => string, 'types' => array( type name => array( 'label' => string, 'icon' => Dashicon name ) ) )
	 */
	$filtered = apply_filters( 'easy_fields_screen_types', $categories );
	return clean_categories( is_array( $filtered ) ? $filtered : $categories, array_merge( known_types(), array_keys( $own ) ) );
}

/**
 * @param array<mixed> $categories
 * @param list<string> $known
 * @return array<string,array{label:string,types:array<string,array{label:string,icon?:string}>}>
 */
function clean_categories( array $categories, array $known ): array {
	$out  = array();
	$seen = array();
	foreach ( $categories as $key => $category ) {
		$types = array();
		foreach ( is_array( $category ) && is_array( $category['types'] ?? null ) ? $category['types'] : array() as $name => $type ) {
			if ( in_array( $name, $known, true ) && ! isset( $seen[ $name ] ) ) {
				$seen[ $name ]  = true;
				$types[ $name ] = array( 'label' => said( $type, 'label', $name ) ) + ( preg_match( '/^[a-z0-9-]+$/', said( $type, 'icon', '' ) ) ? array( 'icon' => $type['icon'] ) : array() );
			}
		}
		if ( array() !== $types ) {
			$out[ (string) $key ] = array( 'label' => said( $category, 'label', (string) $key ), 'types' => $types );
		}
	}
	return $out;
}

/** The text under a key, or $other when there is none. */
function said( mixed $from, string $key, string $other ): string {
	return is_array( $from ) && is_string( $from[ $key ] ?? null ) && '' !== trim( $from[ $key ] ) ? $from[ $key ] : $other;
}

function is_own( string $type ): bool {
	return str_contains( $type, '/' );
}

/**
 * Types of the theme and other plugins ("vendor/name") that work without options, since the form has none for them. Their
 * registration can say `label`, `category` and `icon` (a Dashicon).
 *
 * @return array<string,array{label:string,category:string,icon:string}>
 */
function own_types(): array {
	$out = array();
	$raw = \UnleashWP\Fields\collect_types();
	foreach ( \UnleashWP\Fields\types() as $name => $type ) {
		if ( ! is_own( $name ) || true !== $type['active'] ) {
			continue;
		}
		$label = said( $raw[ $name ], 'label', $name );
		if ( array() === \UnleashWP\Fields\validate\group( array( 'value' => array( 'type' => $name, 'label' => $label ) ) ) ) {
			$out[ $name ] = array(
				'label'    => $label,
				'category' => said( $raw[ $name ], 'category', __( 'More', 'easy-fields' ) ),
				'icon'     => said( $raw[ $name ], 'icon', 'admin-generic' ),
			);
		}
	}
	return $out;
}

/** @return array<string,string> type name => label */
function type_labels(): array {
	return array_map( static fn( array $type ): string => $type['label'], array_merge( ...array_values( array_column( type_categories(), 'types' ) ) ) );
}
