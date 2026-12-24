<?php
// The read helpers as Twig functions for Timber themes, under their PHP names and arguments.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// $twig is untyped on purpose: another callback on timber/twig could hand on anything.
function easy_fields_twig_register( $twig ) {
	if ( is_object( $twig ) && method_exists( $twig, 'registerUndefinedFunctionCallback' ) && class_exists( '\\Twig\\TwigFunction' ) ) {
		$twig->registerUndefinedFunctionCallback( 'easy_fields_twig_function' );
	}
	return $twig;
}

// Twig asks only for a name nobody registered, so a theme's own function wins, whenever it was added.
function easy_fields_twig_function( $name ) {
	$callbacks = array(
		'easy_fields_get'        => 'easy_fields_twig_get',
		'easy_fields_get_option' => 'easy_fields_twig_get_option',
	);
	// No is_safe: it would also mark plain values, which are clean but not escaped.
	return isset( $callbacks[ $name ] ) ? new \Twig\TwigFunction( $name, $callbacks[ $name ] ) : false;
}

// Only the html form is finished markup. Marked per value, so it prints once with autoescape on or off.
function easy_fields_twig_value( $value, array $args ) {
	return true === ( $args['html'] ?? false ) && is_string( $value ) && '' !== $value ? new \Twig\Markup( $value, 'UTF-8' ) : $value;
}

// A wrong type from a template is dropped, not a TypeError that takes the page down.
function easy_fields_twig_get( $name = '', $block = null, $args = array() ) {
	$args = is_array( $args ) ? $args : array();
	return is_string( $name ) ? easy_fields_twig_value( easy_fields_get( $name, $block, $args ), $args ) : null;
}

function easy_fields_twig_get_option( $name = '', $post_id = 'options', $args = array() ) {
	$args = is_array( $args ) ? $args : array();
	return is_string( $name ) && is_string( $post_id ) ? easy_fields_twig_value( easy_fields_get_option( $name, $post_id, $args ), $args ) : null;
}
