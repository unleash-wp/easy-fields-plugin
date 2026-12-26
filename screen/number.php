<?php
// Core's binding menu offers a paragraph text fields only. This source adds the number fields of the screen to it.

declare(strict_types=1);

namespace EasyFields\Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const NUMBER_SOURCE = 'easy-fields/number';
const NUMBER_SCRIPT = 'easy-fields-screen-number';

/** @return array<string,array<string,string>> post type => name => label, only of numbers a visitor sees */
function numbers(): array {
	$out = array();
	foreach ( groups() as $group ) {
		$fields = array_column( array_filter( $group['fields'], static fn( $field ): bool => is_array( $field ) && 'number' === ( $field['type'] ?? null ) && true === ( $field['public'] ?? false ) ), 'label', 'name' );
		foreach ( array() === $fields ? array() : array_filter( $group['post_types'], 'is_string' ) as $post_type ) {
			$out[ $post_type ] = ( $out[ $post_type ] ?? array() ) + $fields;
		}
	}
	return $out;
}

/**
 * Core's own source answers, so its checks and ours for values that are not public apply here too.
 *
 * @param array<string,mixed> $args
 */
function number_value( array $args, \WP_Block $block, string $attribute ): ?string {
	$source = get_block_bindings_source( 'core/post-meta' );
	$value  = null === $source ? null : $source->get_value( $args, $block, $attribute );
	return is_scalar( $value ) ? (string) $value : null;
}

function register_number_source(): void {
	register_block_bindings_source(
		NUMBER_SOURCE,
		array(
			'label'              => shows_labels() ? __( 'Number fields', 'easy-fields' ) : 'Number fields',
			'get_value_callback' => __NAMESPACE__ . '\\number_value',
			'uses_context'       => array( 'postId', 'postType' ),
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\\register_number_source' );

function number_assets(): void {
	$numbers = numbers();
	if ( array() === $numbers ) {
		return;
	}
	$asset = easy_fields_asset( dirname( __DIR__ ) . '/build/screen-number.js' );
	wp_enqueue_script( NUMBER_SCRIPT, plugins_url( 'build/screen-number.js', EASY_FIELDS_FILE ), $asset['dependencies'], $asset['version'], true );
	wp_add_inline_script( NUMBER_SCRIPT, 'window.easyFieldsNumbers = ' . wp_json_encode( $numbers, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
}
add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\number_assets' );
