<?php
// "inner_blocks" in the block args: a PHP-only block that holds blocks of its own, edited where render.php prints $content.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Named as in core's PHP: "allowed_blocks" of a block type, "template" and "template_lock" of a post type.
const INNER_KEY      = 'inner_blocks';
const INNER_KEYS     = array( 'allowed_blocks', 'template', 'template_lock' );
const TEMPLATE_LOCKS = array( 'all', 'insert', 'contentOnly', false );

// The editor asks for its preview with this parameter, and gets the mark where the page has the inner blocks.
const INNER_PARAM = 'unleashwp_inner';
const INNER_MARK  = '<div data-unleashwp-inner=""></div>';

/** @return array<string,array<string,mixed>> block name => its settings, only blocks that hold inner blocks */
function inner_blocks( ?string $block = null, ?array $settings = null ): array {
	static $inner = array();
	if ( null !== $block && null !== $settings && ! validate\collecting() ) {
		$inner[ $block ] = $settings;
	}
	return $inner;
}

/**
 * Taken off the args so core never sees the key. A setting that is wrong is said and left out, the rest works.
 *
 * @param array<string,mixed> $args
 * @return array<string,mixed>
 */
function inner_args( array $args, string $name ): array {
	$given = $args[ INNER_KEY ] ?? null;
	unset( $args[ INNER_KEY ] );
	if ( false === $given || null === $given ) {
		return $args;
	}
	if ( true !== $given && ! is_array( $given ) ) {
		report( $name, INNER_KEY, array( validate\problem( '', 'bad_inner_blocks', '"' . INNER_KEY . '" must be true or an array of settings', 'write "' . INNER_KEY . '" => true, or "' . INNER_KEY . '" => array( "allowed_blocks" => array( "core/paragraph" ) )' ) ), INNER_KEY );
		// On all the same: off, the next save would drop the inner blocks a page has.
		$given = true;
	}
	$settings = true === $given ? array() : $given;
	foreach ( inner_problems( $settings ) as $key => $problem ) {
		report( $name, INNER_KEY, array( $problem ), INNER_KEY . '.' . $key );
		unset( $settings[ $key ] );
	}
	if ( empty( $args['render_callback'] ) ) {
		// A block with fields is told so where they are read.
		if ( ! array_key_exists( FIELDS_KEY, $args ) ) {
			report( $name, INNER_KEY, array( validate\problem( 'render_callback', 'no_render', 'the block needs a "render_callback", or a render.php beside its block.php', 'print $content in it, where the inner blocks belong' ) ), '' );
		}
		return $args;
	}
	if ( ! isset( $args['supports']['autoRegister'] ) ) {
		$args['supports']                 = is_array( $args['supports'] ?? null ) ? $args['supports'] : array();
		$args['supports']['autoRegister'] = true;
	}
	// Core and build-page read the list there.
	if ( isset( $settings['allowed_blocks'] ) && ! isset( $args['allowed_blocks'] ) ) {
		$args['allowed_blocks'] = $settings['allowed_blocks'];
	}
	inner_blocks( $name, $settings );
	return $args;
}

/**
 * @param array<mixed> $settings
 * @return array<string,array<string,string>> key => what is wrong with it
 */
function inner_problems( array $settings ): array {
	$out = array();
	foreach ( array_diff( array_map( 'strval', array_keys( $settings ) ), INNER_KEYS ) as $key ) {
		$out[ $key ] = validate\problem( '', 'unknown_key', '"' . $key . '" is no setting of "' . INNER_KEY . '"', validate\suggest( $key, INNER_KEYS ) . 'use ' . validate\quoted( INNER_KEYS ) );
	}
	$allowed = $settings['allowed_blocks'] ?? array();
	if ( ! is_array( $allowed ) || ! array_is_list( $allowed ) || $allowed !== array_filter( $allowed, __NAMESPACE__ . '\\is_block_name' ) ) {
		$out['allowed_blocks'] = validate\problem( '', 'bad_allowed_blocks', '"allowed_blocks" must be a list of block names', 'write "allowed_blocks" => array( "core/heading", "core/paragraph" )' );
	}
	if ( ! is_template( $settings['template'] ?? array() ) ) {
		$out['template'] = validate\problem( '', 'bad_template', '"template" must be a list of blocks, each array( name, attributes, inner blocks )', 'write "template" => array( array( "core/paragraph", array( "placeholder" => "Text" ) ) )' );
	}
	if ( ! in_array( $settings['template_lock'] ?? false, TEMPLATE_LOCKS, true ) ) {
		$out['template_lock'] = validate\problem( '', 'bad_template_lock', '"template_lock" must be "all", "insert", "contentOnly" or false', '"all" keeps the blocks as they are, "insert" lets them move' );
	}
	return $out;
}

function is_block_name( mixed $name ): bool {
	return is_string( $name ) && 1 === preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#D', $name );
}

function is_template( mixed $template, int $depth = 0 ): bool {
	if ( ! is_array( $template ) || ! array_is_list( $template ) || $depth > 8 ) {
		return false;
	}
	foreach ( $template as $one ) {
		if ( ! is_array( $one ) || ! array_is_list( $one ) || ! is_block_name( $one[0] ?? null ) || ! is_array( $one[1] ?? array() ) || ! is_template( $one[2] ?? array(), $depth + 1 ) ) {
			return false;
		}
	}
	return true;
}

/** @return array<string,array<string,mixed>> the settings as the editor's own names, and {} for a block's empty attributes */
function inner_editor_data(): array {
	$out = array();
	foreach ( inner_blocks() as $name => $settings ) {
		$one = array();
		foreach ( array( 'allowed_blocks' => 'allowedBlocks', 'template' => 'template', 'template_lock' => 'templateLock' ) as $key => $prop ) {
			if ( isset( $settings[ $key ] ) ) {
				$one[ $prop ] = 'template' === $key ? template_data( $settings[ $key ] ) : $settings[ $key ];
			}
		}
		$out[ $name ] = (object) $one;
	}
	return $out;
}

/** @param list<array<int,mixed>> $template */
function template_data( array $template ): array {
	// An empty list tells core that nothing may stand in that block, and a locked template then empties it.
	return array_map( static fn( array $one ): array => array_merge( array( $one[0], (object) ( $one[1] ?? array() ) ), empty( $one[2] ) ? array() : array( template_data( $one[2] ) ) ), $template );
}

/**
 * With these locks the editor swaps every inner block that differs from the template as soon as the page is opened.
 *
 * @param list<array{name:string,kids:array<mixed>}> $kids
 * @param string $level set to where below $block it does not fit, as ".inner[0].inner[2]"
 * @return list<string>|null the names the template asks for, or null when the blocks fit it
 */
function template_breach( string $block, array $kids, string &$level = '' ): ?array {
	$settings = inner_blocks()[ $block ] ?? array();
	$template = in_array( $settings['template_lock'] ?? false, array( 'all', 'contentOnly' ), true ) ? ( $settings['template'] ?? null ) : null;
	return null === $template ? null : breach( $kids, $template, $level );
}

/**
 * @param list<array{name:string,kids:array<mixed>}> $kids
 * @param list<array<int,mixed>> $template
 * @return list<string>|null
 */
function breach( array $kids, array $template, string &$level = '' ): ?array {
	foreach ( $kids as $i => $kid ) {
		if ( ( $template[ $i ][0] ?? null ) !== $kid['name'] ) {
			return array_column( $template, 0 );
		}
		$deeper = empty( $template[ $i ][2] ) ? null : breach( $kid['kids'], $template[ $i ][2], $level );
		if ( null !== $deeper ) {
			$level = ".inner[{$i}]" . $level;
			return $deeper;
		}
	}
	return null;
}

/**
 * The block whose preview is being asked for, or ''.
 */
function inner_preview( ?string $set = null ): string {
	static $name = '';
	$name = $set ?? $name;
	return $name;
}

/**
 * After the permission check: a preview that was refused draws nothing, and the mark would wait for the next block.
 *
 * @param mixed $result
 * @param mixed $request
 * @return mixed
 */
function note_inner_preview( $result, $request = null ) {
	if ( $request instanceof \WP_REST_Request && null !== $request->get_param( INNER_PARAM ) && preg_match( '#^/wp/v2/block-renderer/([a-z0-9-]+/[a-z0-9-]+)$#', $request->get_route(), $m ) ) {
		inner_preview( isset( inner_blocks()[ $m[1] ] ) ? $m[1] : '' );
	}
	return $result;
}

/**
 * Core renders a preview without inner blocks, so $content would be empty and its place unknown.
 *
 * @param mixed $parsed
 * @return mixed
 */
function mark_inner( $parsed ) {
	if ( '' === inner_preview() || ! is_array( $parsed ) || inner_preview() !== ( $parsed['blockName'] ?? null ) ) {
		return $parsed;
	}
	// Once: a block of this name that render.php prints itself is no part of the editor.
	inner_preview( '' );
	return array( 'innerHTML' => INNER_MARK, 'innerContent' => array( INNER_MARK ) ) + $parsed;
}

function inner_hooks(): void {
	add_filter( 'rest_dispatch_request', __NAMESPACE__ . '\\note_inner_preview', 10, 2 );
	add_filter( 'render_block_data', __NAMESPACE__ . '\\mark_inner' );
}
