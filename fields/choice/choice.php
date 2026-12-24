<?php
// The choice types: select, checkbox, radio, button_group, true_false. One script draws all five.

declare(strict_types=1);

namespace EasyFields\Choice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT = 'easy-fields-choice';

const OPTIONS = array(
	'select'       => array( 'choices', 'allow_null', 'placeholder', 'multiple' ),
	'checkbox'     => array( 'choices', 'layout' ),
	'radio'        => array( 'choices', 'allow_null' ),
	'button_group' => array( 'choices', 'allow_null' ),
	'true_false'   => array( 'message' ),
);

const OPTIONS_SCHEMA = array(
	'choices'     => array( 'type' => array( 'array', 'object' ) ),
	'allow_null'  => array( 'type' => 'boolean' ),
	'placeholder' => array( 'type' => 'string' ),
	'multiple'    => array( 'type' => 'boolean' ),
	'layout'      => array(
		'type' => 'string',
		'enum' => array( 'vertical', 'horizontal' ),
	),
	'message'     => array( 'type' => 'string' ),
);

const FORMATS = array( 'value', 'label', 'array' );

// Core's DataForm draws these too. If core names one in its mark, ours steps back.
const CORE_CONTROLS = array(
	'radio'      => 'radio',
	'true_false' => 'toggle',
);

/** @param mixed $types */
function register_types( $types ): array {
	$types = is_array( $types ) ? $types : array();
	foreach ( OPTIONS as $name => $allowed ) {
		$types[ $name ] = array(
			'attribute_type' => 'checkbox' === $name ? 'array' : ( 'true_false' === $name ? 'boolean' : 'string' ),
			'options'        => $allowed,
			'options_schema' => array_intersect_key( OPTIONS_SCHEMA, array_flip( $allowed ) ),
			'script'         => SCRIPT,
			'check'          => static fn( array $o, array $attribute = array() ): array => check( $name, $o, $attribute ),
			'schema'         => static fn( array $o ): array => schema( $name, $o ),
			'sanitize'       => static fn( $value, array $o = array() ) => sanitize( $name, $value, $o ),
			'get'            => static fn( $value, array $o = array(), array $args = array() ) => get( $name, $value, $o, $args ),
			'editor'         => static fn( array $o ): array => editor( $name, $o ),
		);
		if ( 'select' === $name ) {
			$types[ $name ]['attribute_types'] = array( 'array' );
		}
		if ( isset( CORE_CONTROLS[ $name ] ) ) {
			$types[ $name ]['core'] = static fn( array $attribute ): bool => function_exists( '\\UnleashWP\\Fields\\core_control' ) && CORE_CONTROLS[ $name ] === \UnleashWP\Fields\core_control( $attribute );
		}
	}
	return $types;
}

/**
 * @param array<string,mixed> $o
 * @param bool                $load whether a "choices" function may run now
 * @return array<string,string>|null value => label, null for a function that did not run or failed
 */
function choices( array $o, bool $load = false ): ?array {
	$list = $o['choices'] ?? null;
	if ( $list instanceof \Closure ) {
		$list = \UnleashWP\Fields\list_of( $list, $load );
		if ( null === $list ) {
			return null;
		}
	}
	return \UnleashWP\Fields\choice_map( is_array( $list ) ? $list : array() );
}

/** @param mixed $text */
function is_text( $text ): bool {
	return is_string( $text ) || is_int( $text ) || is_float( $text );
}

/**
 * @param array<string,mixed> $o
 * @return array<string,mixed>
 */
function editor( string $type, array $o ): array {
	// A function stays until with_lists() runs it for the editor; registration must not.
	if ( 'true_false' === $type || ( $o['choices'] ?? null ) instanceof \Closure ) {
		return $o;
	}
	$o['choices'] = \UnleashWP\Fields\choice_pairs( is_array( $o['choices'] ?? null ) ? $o['choices'] : array() );
	return $o;
}

/**
 * @param mixed $list
 * @return list<string>
 */
function choice_problems( $list ): array {
	if ( ! is_array( $list ) || array() === $list ) {
		return array( '"choices" must be a list of values, a map of value to label, or a list of value and label pairs' );
	}
	$pairs = array_is_list( $list ) ? count( array_filter( $list, 'is_array' ) ) : 0;
	if ( 0 !== $pairs && count( $list ) !== $pairs ) {
		return array( '"choices" mixes value and label pairs with plain entries' );
	}
	$seen = array();
	foreach ( $list as $key => $label ) {
		if ( 0 !== $pairs ) {
			if ( ! \UnleashWP\Fields\is_pair( $label ) || ! is_text( $label['value'] ) || ! is_text( $label['label'] ) ) {
				return array( '"choices" holds a pair without a text "value" and "label"' );
			}
			$value = $label['value'];
			$label = $label['label'];
		} else {
			$value = array_is_list( $list ) ? $label : $key;
		}
		if ( ! is_text( $label ) ) {
			return array( '"choices" holds a label that is not text' );
		}
		$value = (string) $value;
		if ( '' === $value ) {
			return array( '"choices" holds an empty value; use "allow_null" for none' );
		}
		// Values compare as strings, so 1 and "1" are the same value.
		if ( isset( $seen[ $value ] ) ) {
			return array( '"choices" holds the value "' . $value . '" twice' );
		}
		$seen[ $value ] = true;
	}
	return array();
}

function is_list_type( string $type, array $o ): bool {
	return 'checkbox' === $type || ( 'select' === $type && true === ( $o['multiple'] ?? false ) );
}

/**
 * @param array<string,mixed> $o
 * @param array<string,mixed> $attribute
 * @return list<string>
 */
function check( string $type, array $o, array $attribute = array() ): array {
	if ( 'true_false' === $type ) {
		return array_key_exists( 'message', $o ) && ! is_string( $o['message'] ) ? array( '"message" must be a string' ) : array();
	}
	$list = $o['choices'] ?? null;
	if ( ! $list instanceof \Closure ) {
		$problems = choice_problems( $list );
	} elseif ( \UnleashWP\Fields\validate\collecting() || \UnleashWP\Fields\validate\notices() ) {
		// Only a check runs it: nothing to list yet is fine, anything else must be a list.
		$list     = \UnleashWP\Fields\list_of( $list, true );
		$problems = null === $list ? array( '"choices": the function threw or returned no array' ) : ( array() === $list ? array() : choice_problems( $list ) );
	} else {
		$problems = array();
	}
	if ( true === ( $o['required'] ?? false ) && true === ( $o['allow_null'] ?? false ) ) {
		$problems[] = '"required" and "allow_null" contradict: one asks for a choice, the other allows none';
	}
	if ( array_key_exists( 'allow_null', $o ) && ! is_bool( $o['allow_null'] ) ) {
		$problems[] = '"allow_null" must be true or false';
	}
	if ( array_key_exists( 'placeholder', $o ) && ! is_string( $o['placeholder'] ) ) {
		$problems[] = '"placeholder" must be a string';
	}
	if ( array_key_exists( 'multiple', $o ) && ! is_bool( $o['multiple'] ) ) {
		$problems[] = '"multiple" must be true or false';
	} elseif ( 'select' === $type && isset( $attribute['type'] ) && ( true === ( $o['multiple'] ?? false ) ) !== ( 'array' === $attribute['type'] ) ) {
		$problems[] = '"multiple" => true goes with "type" => "array", and only with it';
	}
	if ( array_key_exists( 'layout', $o ) && ! in_array( $o['layout'], array( 'vertical', 'horizontal' ), true ) ) {
		$problems[] = '"layout" must be "vertical" or "horizontal"';
	}
	return $problems;
}

/**
 * @param array<string,mixed> $o
 * @return array<string,mixed>
 */
function schema( string $type, array $o ): array {
	if ( 'true_false' === $type ) {
		return array();
	}
	$known  = choices( $o, \did_action( 'wp_loaded' ) && \UnleashWP\Fields\may_load() );
	$values = null === $known ? null : array_map( 'strval', array_keys( $known ) );
	if ( is_list_type( $type, $o ) ) {
		return array(
			'items'       => array( 'type' => 'string' ) + ( null === $values ? array() : array( 'enum' => $values ) ),
			'uniqueItems' => true,
		);
	}
	if ( null === $values ) {
		return array();
	}
	if ( true === ( $o['allow_null'] ?? false ) ) {
		$values[] = '';
	}
	return array( 'enum' => $values );
}

/**
 * @param array<string,mixed> $o
 * @return string|list<string>|bool
 */
function sanitize( string $type, $value, array $o = array() ) {
	if ( 'true_false' === $type ) {
		return true === $value;
	}
	// Without its list a value is only held to be text.
	// An importer fills a function's list while it runs, so the list read once lacks what came since.
	$growing = ( $o['choices'] ?? null ) instanceof \Closure && defined( 'WP_IMPORTING' ) && WP_IMPORTING;
	$known   = $growing ? null : choices( $o, \UnleashWP\Fields\may_load() );
	if ( is_list_type( $type, $o ) ) {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $item ) {
			if ( is_string( $item ) && ( null === $known || isset( $known[ $item ] ) ) && ! in_array( $item, $out, true ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}
	return is_string( $value ) && ( null === $known || isset( $known[ $value ] ) ) ? $value : '';
}

/**
 * @param array<string,mixed> $o
 * @param array<string,mixed> $args
 * @return mixed
 */
function get( string $type, $value, array $o = array(), array $args = array() ) {
	$html = true === ( $args['html'] ?? false );
	// Labels come from the list, so asking for them runs it, and the values are checked too.
	if ( ( $o['choices'] ?? null ) instanceof \Closure && ( $html || 'value' !== ( $args['format'] ?? 'value' ) ) ) {
		\UnleashWP\Fields\list_of( $o['choices'], true );
	}
	$value = sanitize( $type, $value, $o );
	if ( 'true_false' === $type ) {
		return $html ? '' : $value;
	}
	if ( $html ) {
		$labels = choices( $o ) ?? array();
		$named  = array_map( static fn( string $one ): string => esc_html( '' === trim( wp_strip_all_tags( $labels[ $one ] ?? '' ) ) ? $one : wp_strip_all_tags( $labels[ $one ] ) ), (array) $value );
		return implode( ', ', array_filter( $named, static fn( string $one ): bool => '' !== $one ) );
	}
	$format = in_array( $args['format'] ?? 'value', FORMATS, true ) ? ( $args['format'] ?? 'value' ) : 'value';
	if ( 'value' === $format ) {
		return $value;
	}
	$labels = choices( $o ) ?? array();
	$shape  = static function ( string $one ) use ( $format, $labels ) {
		$label = wp_strip_all_tags( $labels[ $one ] ?? '' );
		return 'label' === $format ? $label : array(
			'value' => $one,
			'label' => $label,
		);
	};
	if ( is_array( $value ) ) {
		return array_map( $shape, $value );
	}
	return '' === $value ? '' : $shape( $value );
}

function register_script(): void {
	$asset = easy_fields_asset( dirname( EASY_FIELDS_FILE ) . '/build/choice.js' );
	wp_register_script( SCRIPT, plugins_url( 'build/choice.js', EASY_FIELDS_FILE ), array_merge( array( 'unleashwp-fields' ), $asset['dependencies'] ), $asset['version'], true );
	wp_set_script_translations( SCRIPT, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
}

if ( function_exists( 'add_filter' ) ) {
	// Priority 1: reserved names, so a second registration at the default 10 loses.
	add_filter( 'unleashwp_fields_types', __NAMESPACE__ . '\\register_types', 1 );
	add_action( 'init', __NAMESPACE__ . '\\register_script' );
}
