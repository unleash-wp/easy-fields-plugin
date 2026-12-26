<?php
// Stored values checked against today's definitions: blocks in post_content, post meta of groups, options pages. Read only.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields\content;

use UnleashWP\Fields as Lib;
use UnleashWP\Fields\validate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Findings of stored content that say something worth fixing without failing the check.
const NOTICES = array( 'image_no_alt' );

const BATCH = 100;

const BATCH_MAX = 500;

const CORE_KEYS = array( 'lock', 'metadata', 'className', 'style', 'anchor', 'align' );

/**
 * Judging calls each field type's sanitize and accepts, so they must have no side effects.
 *
 * @param list<int> $only post IDs, or none for every post
 * @return array{problems:list<array{file:string,path:string,code:string,message:string,hint:string}>,by_post:array<int,list<array>>,checked:int,next:int}
 */
function posts( int $after = 0, int $limit = BATCH, array $only = array() ): array {
	global $wpdb;
	$limit = max( 1, $limit );
	$types = array_map( 'strval', array_keys( Lib\post_groups() ) );
	$types = array() === $types ? array( '' ) : $types;
	$any   = array() === $only ? 1 : 0;
	$only  = array() === $only ? array( 0 ) : array_map( 'intval', $only );
	// One more row than asked tells whether a next page exists. Content is read directly, never through the post cache.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a paged scan of post content; caching one page would hide the next.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per type and per ID.
			"SELECT ID, post_type, post_title, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_status NOT IN ('auto-draft','trash') AND (post_content LIKE %s OR post_type IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')) AND (1 = %d OR ID IN (' . implode( ',', array_fill( 0, count( $only ), '%d' ) ) . ')) ORDER BY ID ASC LIMIT %d',
			array_merge( array( $after, '%' . $wpdb->esc_like( '<!-- wp:' ) . '%' ), $types, array( $any ), $only, array( $limit + 1 ) )
		),
		ARRAY_A
	);
	$rows     = is_array( $rows ) ? $rows : array();
	$more     = count( $rows ) > $limit;
	$rows     = array_slice( $rows, 0, $limit );
	$by_post  = array();
	foreach ( $rows as $row ) {
		$id             = (int) $row['ID'];
		$page           = page( (string) ( $row['post_title'] ?? '' ), $id );
		$by_post[ $id ] = array_merge( blocks( $id, (string) $row['post_content'], $page ), meta( $id, (string) $row['post_type'], $page ) );
	}
	return array(
		'problems' => array() === $by_post ? array() : array_merge( ...array_values( $by_post ) ),
		'by_post'  => $by_post,
		'checked'  => count( $rows ),
		'next'     => $more && array() !== $rows ? (int) end( $rows )['ID'] : 0,
	);
}

/** @return list<array> */
function blocks( int $id, string $content, string $page = '' ): array {
	if ( ! str_contains( $content, '<!-- wp:' ) ) {
		return array();
	}
	$out  = array();
	$walk = static function ( array $list, string $path ) use ( &$walk, &$out, $id, $page ): void {
		foreach ( $list as $at => $parsed ) {
			$here = $path . '[' . $at . ']';
			$name = is_string( $parsed['blockName'] ?? null ) ? $parsed['blockName'] : '';
			$out  = array_merge( $out, block( $id, $name, is_array( $parsed['attrs'] ?? null ) ? $parsed['attrs'] : array(), $here, $page ) );
			$walk( is_array( $parsed['innerBlocks'] ?? null ) ? $parsed['innerBlocks'] : array(), $here . '.innerBlocks' );
		}
	};
	$walk( parse_blocks( $content ), 'blocks' );
	return $out;
}

/** @return list<array> */
function block( int $id, string $name, array $attrs, string $path, string $page = '' ): array {
	$attributes = '' === $name ? array() : Lib\block_attributes( $name );
	if ( ! ours( $attributes ) ) {
		return with_file( 'post:' . $id, unregistered( $name, $path, $page ) );
	}
	$what = static fn( string $key ): string => $page . 'block "' . $name . '", field "' . $key . '"';
	$out  = array();
	foreach ( $attrs as $key => $value ) {
		$key = (string) $key;
		if ( ! isset( $attributes[ $key ] ) ) {
			if ( ! in_array( $key, CORE_KEYS, true ) ) {
				$out[] = validate\problem( $path . '.attrs.' . $key, 'field_renamed', $page . 'block "' . $name . '" stores "' . $key . '", a field it no longer defines', 'define "' . $key . '" again, or move the value to the new field and save the post' );
			}
			continue;
		}
		$out = array_merge( $out, judge( (array) $attributes[ $key ], $value, $path . '.attrs.' . $key, $what( $key ) ) );
	}
	foreach ( $attributes as $key => $attribute ) {
		$key = (string) $key;
		if ( is_array( $attribute ) && ( array_key_exists( Lib\MARKER, $attribute ) || array_key_exists( 'conditions', $attribute ) ) ) {
			$out = add( $out, findings( $attribute, array_key_exists( $key, $attrs ) ? $attrs[ $key ] : ( $attribute['default'] ?? null ), $path . '.attrs.' . $key, $what( $key ) ) );
		}
	}
	return with_file( 'post:' . $id, $out );
}

// A file gone is said once, as media_missing, not again as a value the field refuses.
function add( array $out, array $findings ): array {
	foreach ( $findings as $finding ) {
		if ( 'media_missing' === $finding['code'] ) {
			$out = array_values( array_filter( $out, static fn( array $p ): bool => $p['path'] !== $finding['path'] ) );
		}
		$out[] = $finding;
	}
	return $out;
}

// The start of a finding's message: which page, by title and ID.
function page( string $title, int $id ): string {
	// One line of plain text: a title may hold markup or line breaks.
	$title = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $title ) ) );
	return 'page "' . ( '' === $title ? '(no title)' : $title ) . '" (' . $id . '), ';
}

/**
 * A block the page holds but this site does not register shows nothing. Only names in a namespace that has blocks
 * with fields count, so a block of a plugin turned off on purpose or registered in JavaScript alone is no alarm.
 *
 * @return list<array>
 */
function unregistered( string $name, string $path, string $page ): array {
	if ( '' === $name || ! str_contains( $name, '/' ) || ! class_exists( '\WP_Block_Type_Registry' ) ) {
		return array();
	}
	$registry = \WP_Block_Type_Registry::get_instance();
	if ( $registry->is_registered( $name ) ) {
		return array();
	}
	$namespace = strtok( $name, '/' ) . '/';
	foreach ( $registry->get_all_registered() as $type ) {
		if ( str_starts_with( (string) $type->name, $namespace ) && ours( is_array( $type->attributes ) ? $type->attributes : array() ) ) {
			return array( validate\problem( $path, 'block_unregistered', $page . 'block "' . $name . '" is not registered, so the page shows nothing for it', 'register the block again (its folder with block.php), or remove it from the page' ) );
		}
	}
	return array();
}

/**
 * What a visitor would miss: a required field left empty, a link with text but no address, an image without alt
 * text, a media ID whose attachment is gone. A field hidden by conditions is left alone.
 *
 * @param mixed $value the stored value, or the default when none is stored
 * @return list<array>
 */
function findings( array $attribute, $value, string $path, string $what ): array {
	if ( array_key_exists( 'conditions', $attribute ) || array_key_exists( 'conditions', (array) ( $attribute[ Lib\MARKER ] ?? array() ) ) ) {
		return array();
	}
	$resolved  = Lib\resolve_field( $attribute );
	$component = $resolved['component'];
	if ( Lib\value_empty( $value ) ) {
		return true === ( $resolved['options']['required'] ?? null )
			? array( validate\problem( $path, 'required_empty', $what . ' is required and empty', 'fill it in the editor, or take "required" off the field' ) )
			: array();
	}
	if ( 'link' === $component && is_array( $value ) && '' === trim( (string) ( is_string( $value['url'] ?? null ) ? $value['url'] : '' ) ) && '' !== trim( (string) ( is_string( $value['title'] ?? null ) ? $value['title'] : '' ) ) ) {
		return array( validate\problem( $path, 'link_no_target', $what . ' has link text but no address, so the link is left out', 'give the link a URL or a page in the editor' ) );
	}
	if ( ! in_array( $component, array( 'image', 'file' ), true ) || ! is_int( $value ) || $value < 1 || ! function_exists( 'get_post_type' ) ) {
		return array();
	}
	if ( 'attachment' !== get_post_type( $value ) ) {
		return array( validate\problem( $path, 'media_missing', $what . ' holds the ID ' . $value . ', which is no file in the media library (deleted?)', 'choose the ' . ( 'image' === $component ? 'image' : 'file' ) . ' again, or clear the field' ) );
	}
	if ( 'image' === $component && function_exists( 'get_post_meta' ) && '' === trim( (string) get_post_meta( $value, '_wp_attachment_image_alt', true ) ) ) {
		return array( validate\problem( $path, 'image_no_alt', $what . ' shows image ' . $value . ', which has no alt text', 'describe the image in the media library (Alternative Text), or leave it empty only when it is decoration' ) );
	}
	return array();
}

/** @return list<array> */
function meta( int $id, string $post_type, string $page = '' ): array {
	$out = array();
	foreach ( Lib\post_groups()[ $post_type ] ?? array() as $group ) {
		foreach ( $group['fields'] as $key => $field ) {
			$key = (string) $key;
			$raw = Lib\stored_raw( $id, $key );
			$out = array_merge( $out, stored( $field, $raw, 'meta.' . $key, $page . 'post meta "' . $key . '"' ) );
			if ( null === Lib\composite( $field ) ) {
				$out = add( $out, findings( $field, null === $raw || '' === $raw ? ( $field['default'] ?? null ) : Lib\typed( $raw, is_string( $field['type'] ?? null ) ? $field['type'] : '' ), 'meta.' . $key, $page . 'post meta "' . $key . '"' ) );
			}
		}
	}
	$gap = Lib\editor_gap( $post_type );
	if ( null !== $gap && array() !== ( Lib\post_groups()[ $post_type ] ?? array() ) ) {
		$out[] = $gap;
	}
	wp_cache_delete( $id, 'post_meta' );
	return with_file( 'post:' . $id, $out );
}

/**
 * @param callable(string):bool|null $may asked with each page's slug, none for every page
 * @return list<array> the options pages: every field of every group, by the page's post_id
 */
function options( ?callable $may = null ): array {
	$out = array();
	foreach ( Lib\options_pages() as $slug => $page ) {
		if ( null !== $may && ! $may( (string) $slug ) ) {
			continue;
		}
		foreach ( Lib\options_group_store()[ $slug ] ?? array() as $group ) {
			foreach ( $group['fields'] as $key => $field ) {
				$key = (string) $key;
				$out = array_merge( $out, with_file( 'options:' . $page['post_id'], stored( $field, option_raw( (string) $page['post_id'], $key ), $key, 'option "' . $page['post_id'] . '_' . $key . '"' ) ) );
			}
		}
	}
	return $out;
}

/**
 * A missing option would land in the notoptions cache, and a check should leave no trace.
 *
 * @return mixed the stored value, null for none
 */
function option_raw( string $post_id, string $name ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read once, never cached on purpose.
	$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", Lib\option_name( $post_id, $name ) ) );
	return null === $raw ? null : maybe_unserialize( $raw );
}

/**
 * @param mixed $raw
 * @return list<array>
 */
function stored( array $field, $raw, string $path, string $what ): array {
	if ( null === $raw || null !== Lib\composite( $field ) ) {
		return array();
	}
	$type = is_string( $field['type'] ?? null ) ? $field['type'] : '';
	if ( is_string( $raw ) && '' !== $raw ) {
		$fits = match ( $type ) {
			'integer' => 1 === preg_match( '/^-?\d+$/D', $raw ),
			'number' => is_numeric( $raw ),
			'boolean' => in_array( $raw, array( '0', '1', 'true', 'false' ), true ),
			'array', 'object' => false,
			default => true,
		};
		if ( ! $fits ) {
			return array( changed( $path, $what, $raw, $type ) );
		}
	}
	return '' === $raw ? array() : judge( $field, Lib\typed( $raw, $type ), $path, $what, false );
}

// "09:00" is a time to a reader and none to the field, so the format is said by an example.
function allowed_hint( string $component ): string {
	$sample = in_array( $component, array( 'date_picker', 'date_time_picker', 'time_picker' ), true ) ? \UnleashWP\Fields\samples\SAMPLES[ $component ] : '';
	return 'give a value the field allows' . ( '' === $sample ? '' : ', written as "' . $sample . '"' );
}

/**
 * @param mixed $value
 * @return list<array>
 */
function judge( array $attribute, $value, string $path, string $what, bool $strict = true, bool $given = false ): array {
	if ( null === $value ) {
		return array();
	}
	$type = is_string( $attribute['type'] ?? null ) ? $attribute['type'] : '';
	if ( $strict && '' !== $type && ! Lib\schema_type_ok( $value, $type ) && ! ( 'number' === $type && is_numeric( $value ) && ! is_string( $value ) ) ) {
		return array( changed( $path, $what, $value, $type, $given ) );
	}
	$resolved = Lib\resolve_field( $attribute );
	if ( null !== Lib\schema_refusal( $attribute, $value, '' ) ) {
		return array( $given
			? validate\problem( $path, 'value_invalid', $what . ' is given a value its "' . $resolved['component'] . '" field does not accept', allowed_hint( $resolved['component'] ) )
			: validate\problem( $path, 'value_invalid', $what . ' holds a value its "' . $resolved['component'] . '" field no longer accepts', 'pick a value the field allows, or add the old one back to its definition' ) );
	}
	$sanitize = $resolved['type']['sanitize'] ?? null;
	// A wysiwyg keeps what the saving user may post, so its loss says nothing about the field.
	if ( null === $sanitize || null !== Lib\composite( $attribute ) || 'wysiwyg' === $resolved['component'] ) {
		return array();
	}
	try {
		$clean = call_user_func( $sanitize, $value, $resolved['options'] );
	} catch ( \Throwable $error ) {
		return array();
	}
	// Only a loss counts: plain text cleanup is none.
	$lost = ( ! empty_value( $value ) && empty_value( $clean ) )
		|| ( is_array( $value ) && array_is_list( $value ) && is_array( $clean ) && count( $clean ) < count( $value ) )
		|| Lib\refused( $resolved['type'], $clean, $resolved['options'] );
	if ( ! $lost ) {
		return array();
	}
	// A value passed in now (wp easy-fields render) was never stored.
	if ( $given ) {
		return array( validate\problem( $path, 'value_invalid', $what . ' is given a value its "' . $resolved['component'] . '" field does not accept', allowed_hint( $resolved['component'] ) ) );
	}
	return array( validate\problem( $path, 'value_invalid', $what . ' holds a value its "' . $resolved['component'] . '" field no longer accepts', 'pick a value the field allows, or add the old one back to its definition' ) );
}

/** @param mixed $value */
function empty_value( $value ): bool {
	return null === $value || '' === $value || array() === $value || false === $value;
}

/** @param mixed $value */
function changed( string $path, string $what, $value, string $type, bool $given = false ): array {
	if ( $given ) {
		return validate\problem( $path, 'type_changed', $what . ' is given ' . kind( $value ) . ', the field takes ' . validate\article( $type ) . ' ' . $type, 'give a value of that type' );
	}
	return validate\problem( $path, 'type_changed', $what . ' stores ' . kind( $value ) . ', the field now takes ' . validate\article( $type ) . ' ' . $type, 'set the field again in the editor, or give it back its old type' );
}

/** @param mixed $value */
function kind( $value ): string {
	return match ( true ) {
		is_string( $value ) => 'text',
		is_bool( $value ) => 'true or false',
		is_int( $value ), is_float( $value ) => 'a number',
		is_array( $value ) && array_is_list( $value ) => 'a list',
		is_array( $value ) => 'an object',
		default => 'a value',
	};
}

function with_file( string $file, array $problems ): array {
	return array_map( static fn( array $p ): array => array( 'file' => $file ) + $p, $problems );
}

function ours( array $attributes ): bool {
	foreach ( $attributes as $attribute ) {
		if ( is_array( $attribute ) && ( array_key_exists( Lib\MARKER, $attribute ) || array_key_exists( 'conditions', $attribute ) ) ) {
			return true;
		}
	}
	return false;
}
