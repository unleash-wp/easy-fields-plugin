<?php
// Global template tag for a render_callback, so a block author needs no namespace.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'easy_fields_link_target' ) ) {
	function easy_fields_link_target( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		// The field takes "example.com" as an address, as link.js does, and links it over https.
		if ( 1 === preg_match( '#^[^\s/:?\#@]+\.[a-z]{2,}(?:[/:?\#]|$)#i', $value ) ) {
			$value = 'https://' . $value;
		}
		// A search word left in the field is no URL: esc_url() would turn "about" into http://about.
		if ( 1 !== preg_match( '#^(?:https?://|mailto:|tel:|/|\#|\?)#i', $value ) ) {
			return '';
		}
		return $value;
	}
}

if ( ! function_exists( 'easy_fields_url' ) ) {
	/** @param array<string,mixed> $attributes */
	function easy_fields_url( array $attributes, string $key ): string {
		_deprecated_function( __FUNCTION__, '0.2.0', 'easy_fields_get()' );
		$target = easy_fields_link_target( $attributes[ $key ] ?? null );
		return '' === $target ? '' : esc_url( $target );
	}
}

// The earlier name, kept for blocks that still call it.
if ( ! function_exists( 'unleashwp_field_url' ) ) {
	/** @param array<string,mixed> $attributes */
	function unleashwp_field_url( array $attributes, string $key ): string { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- the public name before the rename to Easy Fields, kept for blocks that call it.
		_deprecated_function( __FUNCTION__, '0.1.1', 'easy_fields_url()' );
		// Not through easy_fields_url(), so one call reports one notice.
		$target = easy_fields_link_target( $attributes[ $key ] ?? null );
		return '' === $target ? '' : esc_url( $target );
	}
}
