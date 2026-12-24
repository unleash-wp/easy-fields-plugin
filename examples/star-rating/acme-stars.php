<?php
/**
 * Plugin Name: Acme Stars
 * Description: A star rating field type for Easy Fields blocks.
 * Version: 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter(
	'unleashwp_fields_types',
	function ( $types ) {
		$types['acme/stars'] = array(
			'attribute_type' => 'integer',
			'options'        => array( 'max' ),
			'options_schema' => array( 'max' => array( 'type' => 'integer' ) ),
			'script'         => 'acme-stars',
			// Core's render and every save refuse a number outside 0 to max.
			'schema'         => fn( $options ) => array( 'minimum' => 0, 'maximum' => (int) ( $options['max'] ?? 5 ) ),
			'sanitize'       => fn( $value, $options ) => is_numeric( $value ) ? max( 0, min( (int) $value, (int) ( $options['max'] ?? 5 ) ) ) : 0,
		);
		return $types;
	}
);

// The review block in blocks/ uses the type.
add_filter( 'easy_fields_block_folders', fn( $dirs ) => array_merge( $dirs, array( __DIR__ . '/blocks' ) ) );

add_action(
	'init',
	function () {
		wp_register_script( 'acme-stars', plugins_url( 'acme-stars.js', __FILE__ ), array( 'unleashwp-fields', 'wp-components', 'wp-element', 'wp-i18n' ), '1.0.0', true );
	}
);
