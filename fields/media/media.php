<?php
// The image and file fields: an integer attribute that holds an attachment ID, as core's image block stores one.

declare(strict_types=1);

namespace EasyFields\Media;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT = 'easy-fields-media';

/** @param array<string,array> $types */
function register_types( $types ): array {
	$types = is_array( $types ) ? $types : array();
	foreach ( array( 'image' => array( 'size', 'mime_types', 'alt_required' ), 'file' => array( 'mime_types' ) ) as $name => $options ) {
		$types[ $name ] = array(
			'attribute_type' => 'integer',
			'options'        => $options,
			'options_schema' => array_intersect_key( array( 'size' => array( 'type' => 'string' ), 'mime_types' => array( 'type' => 'array' ), 'alt_required' => array( 'type' => 'boolean' ) ), array_flip( $options ) ),
			'script'         => SCRIPT,
			'check'          => __NAMESPACE__ . '\\check',
			'schema'         => __NAMESPACE__ . '\\schema',
			'sanitize'       => 'image' === $name ? __NAMESPACE__ . '\\sanitize_image' : __NAMESPACE__ . '\\sanitize_file',
			'get'            => 'image' === $name ? __NAMESPACE__ . '\\get_image' : __NAMESPACE__ . '\\get_file',
		);
	}
	return $types;
}

/**
 * @param array<string,mixed> $options
 * @return list<string>
 */
function check( array $options ): array {
	$problems = array();
	if ( array_key_exists( 'size', $options ) && ( ! is_string( $options['size'] ) || '' === $options['size'] ) ) {
		$problems[] = '"size" must be the name of an image size, such as "large"';
	}
	if ( array_key_exists( 'mime_types', $options ) && ! mime_list( $options['mime_types'] ) ) {
		$problems[] = '"mime_types" must be a list of types such as "image/png" or "application/pdf"';
	}
	if ( array_key_exists( 'alt_required', $options ) && ! is_bool( $options['alt_required'] ) ) {
		$problems[] = '"alt_required" must be true or false';
	}
	return $problems;
}

function mime_list( $types ): bool {
	if ( ! is_array( $types ) || array() === $types || ! array_is_list( $types ) ) {
		return false;
	}
	foreach ( $types as $type ) {
		if ( ! is_string( $type ) || 1 !== preg_match( '~^[a-z]+/[a-z0-9.+-]+$~D', $type ) ) {
			return false;
		}
	}
	return true;
}

/**
 * @param array<string,mixed> $options
 * @return array<string,mixed>
 */
function schema( array $options ): array {
	return array( 'minimum' => 1 );
}

/** @param array<string,mixed> $options */
function attachment( $value, array $options ): ?int {
	if ( ! is_int( $value ) || $value < 1 || 'attachment' !== get_post_type( $value ) ) {
		return null;
	}
	// In the library means raw status "inherit". A private or trashed parent hides it. Draft, future and protected parents stay allowed because their images are used elsewhere and upload URLs are public. For a trashed parent get_post_status() gives the earlier status, so the parent is asked.
	$parent = (int) wp_get_post_parent_id( $value );
	if ( 'inherit' !== get_post_field( 'post_status', $value ) || 'private' === get_post_status( $value ) || ( $parent && 'trash' === get_post_status( $parent ) ) ) {
		return null;
	}
	if ( ! array_key_exists( 'mime_types', $options ) ) {
		return $value;
	}
	// easy_fields_get() does not run check(), so a list it would reject allows nothing rather than everything.
	$allowed = $options['mime_types'];
	return mime_list( $allowed ) && in_array( get_post_mime_type( $value ), $allowed, true ) ? $value : null;
}

/** @param array<string,mixed> $options */
function sanitize_image( $value, array $options = array() ): ?int {
	$id = attachment( $value, $options );
	return null !== $id && wp_attachment_is_image( $id ) ? $id : null;
}

/** @param array<string,mixed> $options */
function sanitize_file( $value, array $options = array() ): ?int {
	return attachment( $value, $options );
}

// Output only: what is stored stays the ID the editor chose.
function translated( $id ) {
	return function_exists( 'apply_filters' ) ? apply_filters( 'easy_fields_object_id', $id, 'attachment' ) : $id;
}

/** @param array<string,mixed> $options */
function image_size( array $options, string $size = '' ): string {
	return '' !== $size ? $size : ( is_string( $options['size'] ?? null ) && '' !== $options['size'] ? $options['size'] : 'large' );
}

/**
 * @param array<string,mixed> $options
 * @param array<string,mixed> $args
 * @return array{id:int,url:string,alt:string,width:int,height:int}|string|null
 */
function get_image( $value, array $options = array(), array $args = array() ): array|string|null {
	$id = sanitize_image( translated( $value ), $options ) ?? sanitize_image( $value, $options );
	if ( null === $id ) {
		return true === ( $args['html'] ?? false ) ? '' : null;
	}
	$size = image_size( $options, is_string( $args['size'] ?? null ) ? $args['size'] : '' );
	if ( true === ( $args['html'] ?? false ) ) {
		$attr = is_array( $args['attr'] ?? null ) ? $args['attr'] : array();
		return (string) wp_get_attachment_image( $id, $size, false, $attr );
	}
	$src = wp_get_attachment_image_src( $id, $size );
	if ( ! is_array( $src ) ) {
		return null;
	}
	return array(
		'id'     => $id,
		'url'    => (string) $src[0],
		'alt'    => trim( wp_strip_all_tags( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) ),
		'width'  => (int) ( $src[1] ?? 0 ),
		'height' => (int) ( $src[2] ?? 0 ),
	);
}

/**
 * @param array<string,mixed> $options
 * @param array<string,mixed> $args
 * @return array{id:int,url:string,filename:string,mime:string}|string|null
 */
function get_file( $value, array $options = array(), array $args = array() ): array|string|null {
	$id  = sanitize_file( translated( $value ), $options ) ?? sanitize_file( $value, $options );
	$url = null === $id ? '' : (string) wp_get_attachment_url( $id );
	if ( true === ( $args['html'] ?? false ) ) {
		return '' === $url ? '' : '<a href="' . esc_url( $url ) . '">' . esc_html( file_text( (int) $id, basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) ) . '</a>';
	}
	if ( null === $id || '' === $url ) {
		return null;
	}
	return array(
		'id'       => $id,
		'url'      => $url,
		'filename' => basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ),
		'mime'     => (string) get_post_mime_type( $id ),
	);
}

function file_text( int $id, string $name ): string {
	$type  = wp_check_filetype( $name )['ext'];
	$meta  = wp_get_attachment_metadata( $id );
	$bytes = is_array( $meta ) && is_int( $meta['filesize'] ?? null ) ? $meta['filesize'] : 0;
	// Once per attachment and request, because a list of files reads each often. A network repeats IDs per site.
	static $disk = array();
	if ( 0 === $bytes ) {
		$key = get_current_blog_id() . ':' . $id;
		if ( ! array_key_exists( $key, $disk ) ) {
			$path         = get_attached_file( $id );
			$disk[ $key ] = is_string( $path ) && is_file( $path ) ? (int) filesize( $path ) : 0;
		}
		$bytes = $disk[ $key ];
	}
	$about = array_filter( array( is_string( $type ) ? strtoupper( $type ) : '', $bytes > 0 ? (string) size_format( $bytes ) : '' ) );
	/* translators: 1: file name, 2: file type and size, such as "PDF, 2 MB" */
	return array() === $about ? $name : sprintf( __( '%1$s (%2$s)', 'easy-fields' ), $name, implode( ', ', $about ) );
}

/**
 * Reads all images and files of a page's blocks at once; each field on its own would cost two queries.
 *
 * @param mixed $content
 * @return mixed
 */
function prime_content( $content ) {
	static $names = null;
	if ( ! is_string( $content ) || ! str_contains( $content, '<!-- wp:' ) ) {
		return $content;
	}
	if ( null === $names ) {
		$names = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $block ) {
			foreach ( (array) $block->attributes as $name => $attribute ) {
				if ( in_array( $attribute['unleashwp']['component'] ?? '', array( 'image', 'file' ), true ) ) {
					$names[] = preg_quote( (string) $name, '/' );
				}
			}
		}
	}
	if ( array() !== $names && preg_match_all( '/"(?:' . implode( '|', array_unique( $names ) ) . ')":(\d+)/', $content, $found ) > 1 ) {
		_prime_post_caches( array_values( array_unique( array_map( 'intval', $found[1] ) ) ), false, true );
	}
	return $content;
}

function register_script(): void {
	$asset = easy_fields_asset( dirname( EASY_FIELDS_FILE ) . '/build/media.js' );
	wp_register_script( SCRIPT, plugins_url( 'build/media.js', EASY_FIELDS_FILE ), array_merge( array( 'unleashwp-fields', 'wp-core-data' ), $asset['dependencies'] ), $asset['version'], true );
	wp_set_script_translations( SCRIPT, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'unleashwp_fields_types', __NAMESPACE__ . '\\register_types', 1 );
	add_action( 'init', __NAMESPACE__ . '\\register_script' );
	// Before do_blocks() at 9.
	add_filter( 'the_content', __NAMESPACE__ . '\\prime_content', 8 );
}
