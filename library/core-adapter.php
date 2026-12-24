<?php
// The only file that knows WordPress's auto-register internals for PHP-only blocks.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// After core's register_block_type_args filter at 5, which marks the fields.
const PRIORITY = 20;

// Before core's filter at 5: attributes built from "easy_fields" must exist when core marks.
const BUILD_PRIORITY = 4;

const CORE_MARKER = 'wp_mark_auto_generate_control_attributes';

// Core marks the fields with this function (7.0+). It is @access private, so we also check that it is hooked.
function core_supported(): bool {
	return function_exists( CORE_MARKER )
		&& function_exists( 'has_filter' )
		&& false !== has_filter( 'register_block_type_args', CORE_MARKER );
}

function is_auto_registered( array $args ): bool {
	return ! empty( $args['supports']['autoRegister'] );
}

function core_marks_type( string $type ): bool {
	return in_array( $type, array( 'string', 'number', 'integer', 'boolean' ), true );
}

function core_drew_control( array $attribute ): bool {
	return ! empty( $attribute['autoGenerateControl'] );
}

// Removed whatever the type: core may start marking array or object, and two fields must never show.
function take_control( array $attribute ): array {
	unset( $attribute['autoGenerateControl'] );
	return $attribute;
}

function core_control( array $attribute ): string {
	$mark = $attribute['autoGenerateControl'] ?? null;
	if ( is_string( $mark ) ) {
		return $mark;
	}
	return is_array( $mark ) && is_string( $mark['type'] ?? null ) ? $mark['type'] : '';
}
