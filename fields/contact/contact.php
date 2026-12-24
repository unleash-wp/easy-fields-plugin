<?php
// The email, url and tel fields: a string attribute each, checked the way its kind of value is written.

declare(strict_types=1);

namespace EasyFields\Contact;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT  = 'easy-fields-contact';
const SCHEMES = array( 'http', 'https', 'mailto', 'tel' );
// Characters, as the schema counts them: an address is 254 at most, a phone number 40, a URL 2048.
const LIMITS = array(
	'email' => 254,
	'url'   => 2048,
	'tel'   => 40,
);
// A plus only leads, bare or in brackets; the rest is digits, space and ( ) - /, with a digit among them.
const TEL = '#^(?:\(?\+)?[0-9 ()/\-]*[0-9][0-9 ()/\-]*$#D';
const URL = '#^(?:https?://|mailto:|tel:)\S+$#iD';

/** @param array<string,array> $types */
function register_types( $types ): array {
	$types = is_array( $types ) ? $types : array();
	foreach ( array_keys( LIMITS ) as $kind ) {
		$types[ $kind ] = array(
			'attribute_type' => 'string',
			'options'        => array(),
			'options_schema' => array(),
			'script'         => SCRIPT,
			'schema'         => static fn(): array => schema( $kind ),
			'sanitize'       => static fn( $value ) => sanitize( $kind, $value ),
			'refusal'        => static fn( $value, array $options = array(), string $label = '' ) => refusal( $kind, $value, $label ),
			'get'            => static fn( $value, array $options = array(), array $args = array() ) => get( $kind, $value, $args ),
		);
	}
	return $types;
}

/** @return array<string,mixed> */
function schema( string $kind ): array {
	return array( 'maxLength' => LIMITS[ $kind ] ) + ( 'email' === $kind ? array( 'format' => 'email' ) : array() );
}

// The value as it is kept, or '' when the field would not keep it. Whitespace around it is not part of it; nothing inside it is changed.
function sanitize( string $kind, $value ): string {
	if ( ! is_string( $value ) ) {
		return '';
	}
	$text = trim( $value );
	if ( strlen( $text ) > LIMITS[ $kind ] * 4 || mb_strlen( $text ) > LIMITS[ $kind ] ) {
		return '';
	}
	switch ( $kind ) {
		case 'email':
			return sanitize_email( $text ) === $text && false !== is_email( $text ) ? $text : '';
		case 'url':
			// esc_url_raw() writes [ and ] as %5B and %5D, so they are compared in that form; the value itself is kept as typed.
			$encoded = str_replace( array( '[', ']' ), array( '%5B', '%5D' ), $text );
			return 1 === preg_match( URL, $text ) && host_ok( $text ) && esc_url_raw( $encoded, SCHEMES ) === $encoded ? $text : '';
	}
	return 1 === preg_match( TEL, $text ) ? $text : '';
}

// A bracket in the host of an http(s) address is only an IPv6 address; elsewhere in the address it is a character like any other.
function host_ok( string $url ): bool {
	if ( 1 !== preg_match( '~^https?://([^/?#]*)~i', $url, $found ) || 1 !== preg_match( '/[\[\]]/', $found[1] ) ) {
		return true;
	}
	return 1 === preg_match( '/^(?:[^@\[\]]*@)?\[[0-9a-f:.]+\](?::[0-9]*)?$/i', $found[1] );
}

// Why a new value is turned down; null when it is fine or empty. Written for the person who typed it.
function refusal( string $kind, $value, string $label = '' ): ?string {
	if ( null === $value || ( is_string( $value ) && '' === trim( $value ) ) || '' !== sanitize( $kind, $value ) ) {
		return null;
	}
	switch ( $kind ) {
		case 'email':
			/* translators: %s: the field's label */
			return sprintf( __( '%s needs an email address in the form name@example.com. Correct it and save again.', 'easy-fields' ), $label );
		case 'url':
			/* translators: %s: the field's label */
			return sprintf( __( '%s needs a full address that starts with https://, http://, mailto: or tel:. Correct it and save again.', 'easy-fields' ), $label );
	}
	/* translators: %s: the field's label */
	return sprintf( __( '%s needs a phone number with digits and the characters + ( ) - / and spaces, a plus only at the start. Correct it and save again.', 'easy-fields' ), $label );
}

// Digits, and a plus when the number starts with one: what a tel: link needs. In international form "(0)" is not dialled.
function number( string $text ): string {
	$plus = 1 === preg_match( '#^\(?\+#', $text );
	return ( $plus ? '+' : '' ) . preg_replace( '#\D#', '', $plus ? str_replace( '(0)', '', $text ) : $text );
}

// $args['html'] true gives a link; tel with 'format' => 'number' gives the cleaned number. None is null, as for a link.
/** @param array<string,mixed> $args */
function get( string $kind, $value, array $args = array() ): ?string {
	$text = sanitize( $kind, $value );
	if ( '' === $text ) {
		return true === ( $args['html'] ?? false ) ? '' : null;
	}
	if ( 'tel' === $kind && 'number' === ( $args['format'] ?? null ) ) {
		return number( $text );
	}
	if ( true !== ( $args['html'] ?? false ) ) {
		return $text;
	}
	$href = 'email' === $kind ? 'mailto:' . $text : ( 'tel' === $kind ? 'tel:' . number( $text ) : $text );
	return '<a href="' . esc_url( $href, SCHEMES ) . '">' . esc_html( $text ) . '</a>';
}

function register_script(): void {
	$asset = easy_fields_asset( dirname( EASY_FIELDS_FILE ) . '/build/contact.js' );
	wp_register_script( SCRIPT, plugins_url( 'build/contact.js', EASY_FIELDS_FILE ), array_merge( array( 'unleashwp-fields' ), $asset['dependencies'] ), $asset['version'], true );
	wp_set_script_translations( SCRIPT, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
}

if ( function_exists( 'add_filter' ) ) {
	// The library does not reserve "tel"; this plugin owns it.
	add_filter( 'unleashwp_fields_reserved_types', static fn( $names ) => array_merge( is_array( $names ) ? $names : array(), array( 'tel' ) ) );
	add_filter( 'unleashwp_fields_types', __NAMESPACE__ . '\\register_types', 1 );
	add_action( 'init', __NAMESPACE__ . '\\register_script' );
}
