<?php
// The WordPress importer gives attachments new IDs but moves only the featured image. Loaded only during an import.

declare(strict_types=1);

namespace EasyFields\Importer;

use const UnleashWP\Fields\COPY_KEY;
use const UnleashWP\Fields\OPENER;
use function UnleashWP\Fields\post_groups;
use function UnleashWP\Fields\recorded;
use function UnleashWP\Fields\resolve_field;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TOKEN = '/"(?:[^"\\\\]++|\\\\.)*+"|[{}\[\]:,]|[^\s{}\[\]:,"]++/s';

function hooks(): void {
	add_filter( 'wp_import_existing_post', __NAMESPACE__ . '\\existing', PHP_INT_MAX, 2 );
	add_filter( 'wp_insert_attachment_data', __NAMESPACE__ . '\\inserting', 10, 2 );
	add_action( 'add_attachment', __NAMESPACE__ . '\\attached' );
	add_action( 'wp_import_insert_post', __NAMESPACE__ . '\\inserted' );
	add_filter( 'wp_import_post_meta', __NAMESPACE__ . '\\meta', PHP_INT_MAX, 2 );
	add_action( 'import_end', __NAMESPACE__ . '\\finish' );
}

/** @return array<int,int> old attachment ID => ID on the current site */
function ids( int $old = 0, int $new = 0 ): array {
	static $ids = array();
	if ( $old > 0 && $new > 0 ) {
		$ids[ get_current_blog_id() ][ $old ] = $new;
	}
	return $ids[ get_current_blog_id() ] ?? array();
}

/** @return array<int,array<string,mixed>> the posts this import created => their meta as the file has it */
function created( ?int $id = null, ?array $meta = null, bool $reset = false ): array {
	static $created = array();
	$site = get_current_blog_id();
	if ( $reset ) {
		unset( $created[ $site ] );
	}
	if ( null !== $id ) {
		$created[ $site ][ $id ] = $meta ?? array();
	}
	return $created[ $site ] ?? array();
}

// The ID the file has for the attachment core is about to insert. Only an import passes one.
function old_id( ?int $id = null ): int {
	static $old = 0;
	$old = $id ?? $old;
	return $old;
}

function inserting( $data, $postarr = array() ) {
	old_id( (int) ( $postarr['import_id'] ?? 0 ) );
	return $data;
}

function attached( $id ): void {
	if ( old_id() > 0 ) {
		ids( old_id(), (int) $id );
		created( (int) $id );
	}
}

function inserted( $id ): void {
	if ( is_int( $id ) && $id > 0 ) {
		created( $id );
	}
}

// The importer skips an attachment with the same title and date; that alone could be another picture, so the file must match.
function existing( $found, $post = array() ) {
	if ( $found && 'attachment' === ( $post['post_type'] ?? '' ) && 'attachment' === get_post_type( $found ) ) {
		$source = (string) ( $post['attachment_url'] ?? '' );
		foreach ( (array) ( $post['postmeta'] ?? array() ) as $row ) {
			$source = '_wp_attached_file' === ( $row['key'] ?? '' ) ? (string) $row['value'] : $source;
		}
		$here = (string) get_post_meta( (int) $found, '_wp_attached_file', true );
		if ( '' !== $here && same_file( $source, $here ) ) {
			ids( (int) ( $post['post_id'] ?? 0 ), (int) $found );
		}
	}
	return $found;
}

// Name and upload month. Core adds "-scaled" to a big image it resized.
function same_file( string $source, string $here ): bool {
	$plain = static fn( string $path ): string => (string) preg_replace( '/-scaled(?=\.[^.\/]+$)/', '', $path );
	$here  = $plain( $here );
	$name  = $plain( $source );
	return $name === $here || str_ends_with( $name, '/' . $here );
}

// The values are taken from the file: core drops one whose attachment has not arrived yet.
function meta( $rows, $id = 0 ) {
	if ( isset( created()[ $id ] ) ) {
		// Reversed, so of two rows with one key the first stays: that is the one get_post_meta() reads.
		created( (int) $id, array_column( array_reverse( (array) $rows ), 'value', 'key' ) );
	}
	return $rows;
}

/**
 * The value with the new IDs. Image and file fields are done here; other types join through the filter.
 *
 * @param array{component:string,options:array<string,mixed>} $field
 */
function moved( mixed $value, array $field, int $post_id, string $key ): mixed {
	$ids = ids();
	$new = $value;
	if ( in_array( $field['component'], array( 'image', 'file' ), true ) && ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) ) {
		$new = $ids[ (int) $value ] ?? $value;
	}
	/**
	 * A value of a field in an imported post, after image and file IDs were moved.
	 *
	 * @param mixed                $new     the value to store
	 * @param array                $field   "component" and "options"
	 * @param array<int,int>       $ids     old attachment ID => new
	 * @param int                  $post_id the imported post
	 * @param string               $key     meta key or block attribute
	 */
	return apply_filters( 'easy_fields_import_value', $new, $field, $ids, $post_id, $key );
}

function finish(): void {
	if ( array() !== ids() ) {
		foreach ( created() as $id => $meta ) {
			move_meta( $id, $meta );
			move_content( $id );
		}
	}
	created( null, null, true );
}

/** @param array<string,mixed> $meta */
function move_meta( int $id, array $meta ): void {
	foreach ( post_groups()[ (string) get_post_type( $id ) ] ?? array() as $group ) {
		foreach ( $group['fields'] as $key => $field ) {
			if ( ! array_key_exists( $key, $meta ) ) {
				continue;
			}
			$value = unpacked( $meta[ $key ] );
			$new   = moved( $value, resolve_field( $field ), $id, (string) $key );
			if ( $new !== $value ) {
				update_post_meta( $id, (string) $key, wp_slash( $new ) );
			}
		}
	}
}

// The file holds meta as stored. No objects are built from it, as in the importer.
function unpacked( mixed $value ): mixed {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- classes are not allowed.
	return is_serialized( $value ) ? unserialize( trim( $value ), array( 'allowed_classes' => false ) ) : $value;
}

// Written past wp_update_post(): no revision, no new date, and no filter that would rewrite the rest.
function move_content( int $id ): void {
	global $wpdb;
	$content = (string) ( get_post( $id )->post_content ?? '' );
	$new     = preg_replace_callback(
		OPENER,
		static function ( array $found ) use ( $id ): string {
			$name   = str_contains( $found['name'][0], '/' ) ? $found['name'][0] : 'core/' . $found['name'][0];
			$fields = recorded()[ $name ] ?? array();
			$json   = $found['attrs'][0];
			if ( array() !== $fields ) {
				$json = move_attributes( $json, $fields, $id );
			}
			return substr_replace( $found[0][0], $json, $found['attrs'][1] - $found[0][1], strlen( $found['attrs'][0] ) );
		},
		$content,
		-1,
		$count,
		PREG_OFFSET_CAPTURE
	);
	if ( is_string( $new ) && $new !== $content ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- wp_update_post() would add a revision and a new date; the cache is cleared below.
		$wpdb->update( $wpdb->posts, array( 'post_content' => $new ), array( 'ID' => $id ) );
		clean_post_cache( $id );
	}
}

/** @param array<string,array<string,mixed>> $fields */
function move_attributes( string $json, array $fields, int $post_id ): string {
	$edits = array();
	foreach ( spans( $json ) as list( $path, $start, $length ) ) {
		// The attribute, or its copy in the metadata of another's block.
		$key = 1 === count( $path ) ? $path[0] : ( 3 === count( $path ) && array( 'metadata', COPY_KEY ) === array( $path[0], $path[1] ) ? $path[2] : null );
		if ( null === $key || ! isset( $fields[ $key ] ) ) {
			continue;
		}
		$value = json_decode( substr( $json, $start, $length ), true );
		$new   = moved( $value, $fields[ $key ], $post_id, (string) $key );
		$new   = is_string( $value ) && is_int( $new ) ? (string) $new : $new;
		if ( $new !== $value ) {
			$edits[ $start ] = array( serialize_value( $new ), $length );
		}
	}
	// From the end, so the earlier positions still fit.
	krsort( $edits );
	foreach ( $edits as $start => list( $text, $length ) ) {
		$json = substr_replace( $json, $text, $start, $length );
	}
	return $json;
}

// A number needs no escaping; anything else is written as core writes block attributes.
function serialize_value( mixed $value ): string {
	return is_int( $value ) ? (string) $value : \serialize_block_attributes( $value );
}

/** @return list<array{list<string|int>,int,int}> every value in the object: its path of keys, where it starts and how long it is */
function spans( string $json ): array {
	preg_match_all( TOKEN, $json, $tokens, PREG_OFFSET_CAPTURE );
	$spans = array();
	$open  = array();
	$path  = array();
	$key   = null;
	foreach ( $tokens[0] as list( $token, $at ) ) {
		if ( ':' === $token ) {
			continue;
		}
		$last = count( $open ) - 1;
		if ( ',' === $token ) {
			$key = null;
		} elseif ( '}' === $token || ']' === $token ) {
			list( $start, , $inner ) = array_pop( $open );
			if ( null !== $inner ) {
				$spans[] = array( $path, $start, $at + 1 - $start );
				array_pop( $path );
			}
			$key = null;
		} elseif ( $last >= 0 && '{' === $open[ $last ][1] && null === $key ) {
			$key = (string) json_decode( $token );
		} else {
			$step = $last < 0 ? null : ( '{' === $open[ $last ][1] ? $key : $open[ $last ][3]++ );
			if ( '{' === $token || '[' === $token ) {
				if ( null !== $step ) {
					$path[] = $step;
				}
				$open[] = array( $at, $token, $step, 0 );
				$key    = null;
			} else {
				$spans[] = array( array_merge( $path, array( $step ) ), $at, strlen( $token ) );
			}
		}
	}
	return $spans;
}
