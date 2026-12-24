<?php
// Global helpers for a render_callback or render.php. They live here because other plugins bundle the library without Easy Fields.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'easy_fields_get' ) ) {
	/**
	 * The data of field $name as its type gives it (an image: array, a link: its URL). Escape it where it is printed.
	 *
	 * @param \WP_Block|string|mixed $block the render_callback's third argument, or a block name with $args['attributes']
	 * @param array<string,mixed>    $args
	 */
	function easy_fields_get( string $name, $block, array $args = array() ): mixed {
		return \UnleashWP\Fields\get( $block, $name, $args );
	}
}

if ( ! function_exists( 'easy_fields_register_group' ) ) {
	/**
	 * Fields for posts of $post_type, stored as post meta.
	 *
	 * @param array<string,array<string,mixed>> $fields key => definition shaped like a block attribute
	 * @param array{title?:string,name?:string} $args
	 * @return list<string> the keys registered
	 */
	function easy_fields_register_group( string $post_type, array $fields, array $args = array() ): array {
		return \UnleashWP\Fields\register_group( $post_type, $fields, $args );
	}
}

if ( ! function_exists( 'easy_fields_register_options_page' ) ) {
	/**
	 * Registers an options page. Null when it does not validate.
	 * $args: menu_slug, page_title, menu_title, capability, parent_slug, post_id, icon_url, position, autoload, redirect.
	 *
	 * @param array<string,mixed> $args
	 */
	function easy_fields_register_options_page( array $args ): ?string {
		return \UnleashWP\Fields\register_options_page( $args );
	}
}

if ( ! function_exists( 'easy_fields_register_options_fields' ) ) {
	/**
	 * Fields on an options page, stored as options "<post_id>_<key>".
	 *
	 * @param array<string,array<string,mixed>>                               $fields key => definition shaped like a block attribute
	 * @param array{title?:string,name?:string,references?:array<string,string>} $args
	 * @return list<string> the keys registered
	 */
	function easy_fields_register_options_fields( string $menu_slug, array $fields, array $args = array() ): array {
		return \UnleashWP\Fields\register_options_group( $menu_slug, $fields, $args );
	}
}

if ( ! function_exists( 'easy_fields_get_option' ) ) {
	/**
	 * The data of an options page's field $name. Escape it where it is printed.
	 *
	 * @param array<string,mixed> $args
	 */
	function easy_fields_get_option( string $name, string $post_id = 'options', array $args = array() ): mixed {
		$id = \UnleashWP\Fields\options_post_id( $post_id );
		return null === $id ? null : \UnleashWP\Fields\get( \UnleashWP\Fields\option_source( $id ), $name, $args );
	}
}

if ( ! function_exists( 'easy_fields_update_option' ) ) {
	/**
	 * Writes the value of an options page's field from PHP, as the page saves it (same checks, same storing, the reference
	 * too), so the page stays editable. $post_id is the page's post_id. True, or a WP_Error that names the field and why.
	 * It asks for no capability: call it from code you run (import, seed, WP-CLI), never with a user's input unchecked.
	 *
	 * @param mixed $value
	 * @return true|\WP_Error
	 */
	function easy_fields_update_option( string $name, $value, string $post_id = 'options' ) {
		return \UnleashWP\Fields\update_options_field( $name, $value, $post_id );
	}
}

if ( ! function_exists( 'easy_fields_extend_block' ) ) {
	/**
	 * Adds fields to a block of WordPress or of another plugin. Its own attributes stay as they are.
	 *
	 * @param array<string,mixed> $args array( "extends" => "core/button", "easy_fields" => array( ... ) )
	 */
	function easy_fields_extend_block( array $args ): bool {
		return \UnleashWP\Fields\extend_block( $args );
	}
}
