<?php
// Whole pages for assistants: pictures into the library, pages and menus built from one call. Core does every write
// (REST controllers, sideload, revisions, kses); this file checks first, so a refused call stores nothing.

declare(strict_types=1);

namespace EasyFields\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const IMPORT_LIMIT = 10485760;
const IMPORT_META  = '_easy_fields_source_url';
const IMPORT_URLS  = 20;
const PAGE_BLOCKS  = 300;
const PAGE_DEPTH   = 8;
const MENU_ITEMS   = 100;
const MENU_DEPTH   = 4;
// Names an error lists as the allowed ones.
const LISTED = 50;
// Core blocks whose editor saves no markup of their own, so a comment is a whole block. Other core blocks are saved as markup.
const CORE_COMMENT_BLOCKS = array( 'core/latest-posts', 'core/latest-comments', 'core/archives', 'core/categories', 'core/tag-cloud', 'core/page-list', 'core/calendar', 'core/search', 'core/navigation', 'core/navigation-link', 'core/navigation-submenu', 'core/site-title', 'core/site-tagline', 'core/site-logo', 'core/post-template', 'core/query-no-results', 'core/query-pagination', 'core/query-pagination-previous', 'core/query-pagination-numbers', 'core/query-pagination-next', 'core/post-title', 'core/post-excerpt', 'core/post-featured-image', 'core/post-date', 'core/post-terms', 'core/post-author-name', 'core/read-more' );
// The two halves of an accordion item, in the order core's own template has them.
const ACCORDION_ITEM = array( 'core/accordion-heading', 'core/accordion-panel' );

/** @return array<string,array<string,mixed>> */
function pages_definitions(): array {
	$dry_run = array(
		'type'        => 'boolean',
		'description' => __( 'Check everything the same way and store nothing, no picture either.', 'easy-fields' ),
		'default'     => false,
	);
	$post_id   = array(
		'type'        => 'integer',
		'minimum'     => 1,
		'description' => __( 'The ID of the post or page.', 'easy-fields' ),
	);
	$post_type = array(
		'type'        => 'string',
		'pattern'     => '^[a-z0-9_-]+$',
		'maxLength'   => 20,
		'description' => __( 'The post type, as describe-site names it. Pages by default.', 'easy-fields' ),
	);
	$block     = array(
		'type'                 => 'object',
		'additionalProperties' => false,
		'properties'           => array(
			'name'   => array(
				'type'        => 'string',
				'pattern'     => '^[a-z0-9-]+/[a-z0-9-]+$',
				'maxLength'   => 128,
				'description' => __( 'The block name, such as core/heading or acme/card.', 'easy-fields' ),
			),
			'values' => array(
				'type'          => 'object',
				'maxProperties' => KEYS_MAX,
				'description'   => __( 'The values of the block, by attribute key. core/paragraph: content. core/heading: content, level. core/list: items, ordered. core/image: id or url, alt, size. core/button: text, url. core/accordion: autoclose; inside it core/accordion-item: openByDefault, with core/accordion-heading: title, level and core/accordion-panel, which holds the blocks. core/query: post_type, per_page, offset, order, order_by; inside it core/post-template with core/post-title, core/post-excerpt and the like. core/block: ref, the ID of a synced pattern. Most blocks take anchor. A picture field takes an ID or a public URL. core/group, core/columns, core/column and blocks with the support also take align, layout, spacing, backgroundColor, textColor and gradient, as preset slugs.', 'easy-fields' ),
			),
			'style'  => array(
				'type'        => 'string',
				'pattern'     => '^[A-Za-z0-9_-]{1,100}$',
				'description' => __( 'A registered block style, as describe-site names them.', 'easy-fields' ),
			),
			'inner'  => array(
				'type'        => 'array',
				'maxItems'    => PAGE_BLOCKS,
				'items'       => array( 'type' => 'object' ),
				'description' => __( 'Blocks inside this one, with the same keys. For core/group, core/columns, core/column, core/buttons, core/accordion, core/query and blocks that take inner blocks.', 'easy-fields' ),
			),
		),
		'required'             => array( 'name' ),
	);
	// A plugin adds a key of one block (JSON Schema property), and checks it with easy_fields_ability_block_bindings.
	$block['properties'] = (array) apply_filters( 'easy_fields_ability_block_properties', $block['properties'] );
	return array(
		'build-page'   => args(
			__( 'Build a page', 'easy-fields' ),
			__( 'Creates a page, or a post of another type, with its fields and a list of blocks, and no block markup to write. It can set the featured image, terms, excerpt, date, order and template too. With replace and version it builds an existing page anew under its ID; the old one stays a revision, which holds title, blocks and excerpt, but not fields, terms or the featured image. Every value is checked first; when one is wrong nothing is saved and the reply names its path, the reason and what is allowed. A new page is a draft unless you ask for more and may publish. Send dry_run first for a large page.', 'easy-fields' ),
			array(
				'properties' => array(
					'title'     => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 200,
					),
					'slug'      => array(
						'type'        => 'string',
						'pattern'     => '^[a-z0-9-]{1,200}$',
						'description' => __( 'The last part of the address. Leave it out and WordPress makes one from the title.', 'easy-fields' ),
					),
					'post_type' => $post_type,
					'parent'    => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The ID of the parent page.', 'easy-fields' ),
					),
					'status'    => array(
						'type'        => 'string',
						'enum'        => array( 'draft', 'pending', 'private', 'publish' ),
						'description' => __( 'Left out: draft for a new page; a replaced page keeps its status. private and publish need the right to publish.', 'easy-fields' ),
					),
					'fields'    => array(
						'type'          => 'object',
						'maxProperties' => KEYS_MAX,
						'description'   => __( 'Field key and value, as update-field-values takes them.', 'easy-fields' ),
					),
					'blocks'    => array(
						'type'     => 'array',
						'maxItems' => PAGE_BLOCKS,
						'items'    => $block,
					),
					'front_page' => array(
						'type'        => 'boolean',
						'description' => __( 'Make this page the start page of the site. Needs a page with status publish and the right to manage options.', 'easy-fields' ),
					),
					'posts_page' => array(
						'type'        => 'boolean',
						'description' => __( 'Make this page the one that lists the latest posts. Needs a page with status publish and the right to manage options.', 'easy-fields' ),
					),
					'replace'   => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The ID of an existing page to build anew: its blocks are replaced, ID and address stay. The old version stays a revision with title, blocks and excerpt, but not fields, terms or the featured image: read those first if you send new ones. Needs version, except in a dry run. Refused while someone else has the page open in the editor; your own open editor is not noticed.', 'easy-fields' ),
					),
					'version'   => array(
						'type'        => 'string',
						'maxLength'   => 32,
						'description' => __( 'With replace: the version of the page as you read it.', 'easy-fields' ),
					),
					'dry_run'   => $dry_run,
				) + post_data_input(),
				'required'   => array( 'title' ),
			),
			array(
				'properties' => array(
					'dry_run'     => array( 'type' => 'boolean' ),
					'reading'     => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					'previous'    => array(
						'type'        => 'object',
						'description' => __( 'The reading settings before this call changed them: show_on_front and page_on_front or page_for_posts.', 'easy-fields' ),
					),
					'post_id'     => array( 'type' => 'integer' ),
					'version'     => array( 'type' => 'string', 'description' => __( 'Send it with replace to build this page anew.', 'easy-fields' ) ),
					'status'      => array( 'type' => 'string' ),
					'link'        => array( 'type' => 'string' ),
					'written'     => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					'rejected'    => array( 'type' => 'array' ),
					'pictures'    => array( 'type' => 'object' ),
					'terms'       => array( 'type' => 'object', 'description' => __( 'The term IDs set, under the same names as sent.', 'easy-fields' ) ),
					'problems'    => array( 'type' => 'array' ),
					'valid'       => array( 'type' => 'boolean' ),
					'errors'      => array( 'type' => 'array' ),
					'would_write' => array(
						'type'       => 'object',
						'properties' => array(
							'reading'  => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
							'previous' => array( 'type' => 'object' ),
							'removes'  => array( 'type' => 'object', 'description' => __( 'With replace: the blocks that go, by name.', 'easy-fields' ) ),
							'version'  => array( 'type' => 'string' ),
						),
					),
				),
				'required'   => array( 'dry_run' ),
			),
			'build_page',
			'can_build_page',
			// It can change the site's front page setting, so it is not only additive.
			array( false, true, false )
		),
		'set-block-values' => args(
			__( 'Change the values of one block', 'easy-fields' ),
			__( 'Changes the values of one block on an existing post, found by its name and position. Everything else in the content stays byte for byte as it was. Only the keys you send change; null clears one. A core block saved as markup (paragraph, heading, list, image, button) is written again from its current values and the ones you send; one with an anchor, link, caption or class is refused. problems says when an image block keeps its old alt text next to another picture. A revision is made as when you save in the editor. Refused while someone else has the post open in the editor; your own open editor is not noticed.', 'easy-fields' ),
			array(
				'properties' => array(
					'post_id'  => $post_id,
					'block'    => array(
						'type'        => 'string',
						'pattern'     => '^[a-z0-9-]+/[a-z0-9-]+$',
						'maxLength'   => 128,
						'description' => __( 'The block name, such as acme/card.', 'easy-fields' ),
					),
					'position' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'default'     => 1,
						'description' => __( 'Which block of that name: 1 is the first in the content, counting inner blocks in the order they are written.', 'easy-fields' ),
					),
					'values'   => array(
						'type'          => 'object',
						'maxProperties' => KEYS_MAX,
						'description'   => __( 'Attribute key and new value, as build-page takes them.', 'easy-fields' ),
					),
					'dry_run'  => $dry_run,
				),
				'required'   => array( 'post_id', 'block', 'values' ),
			),
			array(
				'properties' => array(
					'post_id'  => array( 'type' => 'integer' ),
					'block'    => array( 'type' => 'string' ),
					'position' => array( 'type' => 'integer' ),
					'changed'  => array( 'type' => 'boolean' ),
					'dry_run'  => array( 'type' => 'boolean' ),
					'written'  => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					'pictures' => array( 'type' => 'object' ),
					'problems' => array( 'type' => 'array' ),
				),
				'required'   => array( 'post_id', 'block', 'position', 'changed', 'dry_run', 'written', 'pictures' ),
			),
			'set_block_values',
			'can_edit_post',
			// Idempotent and destructive route as DELETE, which carries no typed body.
			array( false, true, false )
		),
		'set-menu'     => args(
			__( 'Set a menu', 'easy-fields' ),
			__( 'Makes a menu with its sub items in one call and, when you name a location, puts it there. A block theme keeps its menu as a navigation post that the Navigation block shows (a Navigation block with no menu chosen shows the newest one); send no location for it. A menu that already has this name is never changed unless you send replace.', 'easy-fields' ),
			array(
				'properties' => array(
					'name'     => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 200,
					),
					'location' => array(
						'type'        => 'string',
						'pattern'     => '^[A-Za-z0-9_-]{1,100}$',
						'description' => __( 'A menu location of the theme, as describe-site names them. Block themes have none: leave it out.', 'easy-fields' ),
					),
					'items'    => array(
						'type'        => 'array',
						'minItems'    => 1,
						'maxItems'    => MENU_ITEMS,
						'items'       => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'title'    => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ),
								'url'      => array( 'type' => 'string', 'maxLength' => 2000, 'description' => __( 'A link to anywhere: https://, a path such as /contact/, #anchor, mailto: or tel:.', 'easy-fields' ) ),
								'post_id'  => array( 'type' => 'integer', 'minimum' => 1, 'description' => __( 'Instead of url: the ID of a page or post to link to.', 'easy-fields' ) ),
								'children' => array( 'type' => 'array', 'maxItems' => MENU_ITEMS, 'items' => array( 'type' => 'object' ), 'description' => __( 'Sub items, with the same keys, nested up to 4 deep.', 'easy-fields' ) ),
							),
							'required'             => array( 'title' ),
						),
					),
					'replace'  => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => __( 'Only with replace a menu of this name is rebuilt, or a location that holds another menu is taken over. The other menu is not deleted.', 'easy-fields' ),
					),
					'dry_run'  => $dry_run,
				),
				'required'   => array( 'name', 'items' ),
			),
			array(
				'properties' => array(
					'dry_run'    => array( 'type' => 'boolean' ),
					'kind'       => array( 'type' => 'string' ),
					'menu_id'    => array( 'type' => 'integer' ),
					'name'       => array( 'type' => 'string' ),
					'location'   => array( 'type' => 'string' ),
					'items'      => array( 'type' => 'integer' ),
					'replaced'   => array( 'type' => 'boolean' ),
					'would_write' => array( 'type' => 'object' ),
				),
				'required'   => array( 'dry_run', 'kind', 'name', 'items', 'replaced' ),
			),
			'set_menu',
			'can_set_menu',
			array( false, true, false )
		),
		'import-media' => args(
			__( 'Import a picture', 'easy-fields' ),
			__( 'Puts a picture into the media library from a URL or from base64 data and returns its ID. Only the file types WordPress allows, only public addresses. The same URL is not imported twice; an empty alt text of that picture is filled with the one sent, an existing one stays. Use the ID in an image field or block.', 'easy-fields' ),
			array(
				'properties' => array(
					'url'      => array(
						'type'        => 'string',
						'maxLength'   => 2000,
						'description' => __( 'A public http or https address of the picture.', 'easy-fields' ),
					),
					'data'     => array(
						'type'        => 'string',
						'maxLength'   => (int) ceil( IMPORT_LIMIT * 4 / 3 ) + 100,
						'description' => __( 'The picture as base64, instead of url. Needs filename.', 'easy-fields' ),
					),
					'filename' => array(
						'type'        => 'string',
						'maxLength'   => 200,
						'description' => __( 'The file name for data, with its extension, such as hero.png.', 'easy-fields' ),
					),
					'alt'      => array(
						'type'        => 'string',
						'maxLength'   => 500,
						'description' => __( 'The alt text. Describe what the picture shows.', 'easy-fields' ),
					),
					'dry_run'  => $dry_run,
				),
			),
			array(
				'properties' => array(
					'id'      => array( 'type' => 'integer' ),
					'url'     => array( 'type' => 'string' ),
					'mime'    => array( 'type' => 'string' ),
					'alt'     => array( 'type' => 'string' ),
					'reused'  => array( 'type' => 'boolean' ),
					'note'    => array( 'type' => 'string' ),
					'dry_run' => array( 'type' => 'boolean' ),
				),
				'required'   => array( 'dry_run' ),
			),
			'import_media',
			'can_upload',
			// Not idempotent: data puts in a new picture each time, only a URL is known again.
			array( false, false, false )
		),
	);
}

function can_upload(): bool {
	return current_user_can( 'upload_files' );
}

// A message from core can name a folder of the server.
function scrub( string $message ): string {
	$paths = array( ABSPATH, get_temp_dir(), (string) wp_upload_dir( null, false )['basedir'] );
	return short( trim( str_replace( array_filter( $paths ), '', wp_strip_all_tags( $message ) ) ) );
}

function refuse( string $code, string $message, int $status = 400 ): \WP_Error {
	return new \WP_Error( 'easy_fields_' . $code, $message, array( 'status' => $status ) );
}

/** An exception can name anything of the site; its type says enough to others. get_class() would add the file of an anonymous one. */
function stopped( \Throwable $error ): \WP_Error {
	try {
		$may = current_user_can( 'manage_options' );
	} catch ( \Throwable ) {
		$may = false;
	}
	$cause = scrub( $may ? $error->getMessage() : get_debug_type( $error ) );
	/* translators: %s: what the error says, or only its type */
	return new \WP_Error( 'easy_fields_stopped', sprintf( __( 'Code of a plugin or the theme stopped this call with an error (%s). Have it fixed before you send the call again.', 'easy-fields' ), $cause ), array( 'status' => 500, 'cause' => $cause ) );
}

function cannot_upload(): \WP_Error {
	return refuse( 'cannot_upload', __( 'You may not upload pictures, so a picture address cannot be used. Send picture IDs.', 'easy-fields' ), 403 );
}

/** Takes back the pictures a call imported, when a later step failed. A hook that throws at one does not keep the others. */
function drop_media( array $ids ): void {
	foreach ( $ids as $id ) {
		try {
			wp_delete_attachment( $id, true );
		} catch ( \Throwable ) {
			continue;
		}
	}
}

/** The largest picture: ours, never above what the server lets an upload be. */
function import_limit(): int {
	return min( IMPORT_LIMIT, (int) wp_max_upload_size() );
}

/** True when the address is one we may fetch: public http(s), no login in it, no IPv6 literal core cannot judge. */
function public_url( string $url ): bool {
	return ! str_contains( (string) wp_parse_url( $url, PHP_URL_HOST ), '[' ) && false !== wp_http_validate_url( $url );
}

/** Queues a picture address for import. Without the upload right nothing is looked up, no address is resolved. */
function queue_import( string $url, string $alt, string $at, array &$errors, array &$imports ): bool {
	if ( current_user_can( 'upload_files' ) ) {
		if ( ! isset( $imports[ $url ] ) && count( $imports ) >= IMPORT_URLS ) {
			$errors[] = problem_at( $at, 'too_large', __( 'Send at most 20 different picture addresses in one call.', 'easy-fields' ) );
			return false;
		}
		if ( ! public_url( $url ) ) {
			$errors[] = problem_at( $at, 'invalid', __( 'Send the ID of a picture in the library, or a public http or https address.', 'easy-fields' ) );
			return false;
		}
	}
	$imports[ $url ] ??= array( 'url' => $url, 'alt' => $alt );
	return true;
}

/** The picture of an earlier import of this URL that the user may use. */
function imported_before( string $url ): int {
	$found = get_posts(
		array(
			'post_type'        => 'attachment',
			'post_status'      => 'any',
			'posts_per_page'   => 5,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one exact key.
			'meta_key'         => IMPORT_META,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_value'       => $url,
		)
	);
	foreach ( $found as $id ) {
		if ( current_user_can( 'edit_post', (int) $id ) ) {
			return (int) $id;
		}
	}
	return 0;
}

/** Writes the alt text where the picture has none; another's words stay. Only for a picture the user may edit. */
function fill_alt( int $id, string $alt ): bool {
	$alt = sanitize_text_field( $alt );
	if ( '' === $alt || '' !== trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) ) {
		return false;
	}
	update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $alt ) );
	return true;
}

/** @return array<string,mixed> */
function imported_reply( int $id, bool $reused ): array {
	return array(
		'id'      => $id,
		'url'     => (string) wp_get_attachment_url( $id ),
		'mime'    => (string) get_post_mime_type( $id ),
		'alt'     => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		'reused'  => $reused,
		'dry_run' => false,
	);
}

/**
 * The file in a temporary place: downloaded the way core downloads (wp_safe_remote_get, which asks again at each redirect), or decoded.
 *
 * @param array<string,mixed> $input
 * @return array{0:string,1:string}|\WP_Error temporary file, file name
 */
function import_file( array $input ) {
	$max = import_limit();
	require_once ABSPATH . 'wp-admin/includes/file.php'; // REST does not load it; wp_tempnam and download_url live there.
	if ( isset( $input['url'] ) ) {
		// One byte past the limit shows a file that is too big.
		$cap = static fn( array $args ): array => array( 'limit_response_size' => $max + 1 ) + $args;
		add_filter( 'http_request_args', $cap );
		$tmp = download_url( (string) $input['url'], 20 );
		remove_filter( 'http_request_args', $cap );
		if ( is_wp_error( $tmp ) ) {
			return refuse( 'import_download', __( 'The picture could not be downloaded. Check the address and that the picture is public.', 'easy-fields' ) );
		}
		$name = sanitize_file_name( basename( (string) wp_parse_url( (string) $input['url'], PHP_URL_PATH ) ) );
	} else {
		$data = (string) preg_replace( '~^data:[^,]*,~', '', (string) $input['data'] );
		if ( strlen( $data ) > (int) ceil( $max * 4 / 3 ) + 100 ) {
			return refuse( 'import_too_large', __( 'The picture is larger than this site accepts.', 'easy-fields' ), 413 );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- picture bytes the user sends, never run.
		$bytes = base64_decode( $data, true );
		if ( false === $bytes || '' === $bytes || strlen( $bytes ) > $max ) {
			return refuse( 'import_data', __( 'The data is not valid base64.', 'easy-fields' ) );
		}
		$name = sanitize_file_name( basename( str_replace( '\\', '/', (string) ( $input['filename'] ?? '' ) ) ) );
		$tmp  = wp_tempnam( $name );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- core's own temporary file.
		if ( ! $tmp || false === file_put_contents( $tmp, $bytes ) ) {
			wp_delete_file( (string) $tmp );
			return refuse( 'import_data', __( 'The picture could not be stored.', 'easy-fields' ), 500 );
		}
	}
	if ( filesize( $tmp ) > $max ) {
		wp_delete_file( $tmp );
		return refuse( 'import_too_large', __( 'The picture is larger than this site accepts.', 'easy-fields' ), 413 );
	}
	// The bytes must be a picture; this also keeps SVG out, which can carry script.
	$mime = wp_get_image_mime( $tmp );
	if ( false === $mime ) {
		wp_delete_file( $tmp );
		return refuse( 'import_type', __( 'Only pictures can be imported: jpeg, png, gif, webp or avif.', 'easy-fields' ), 415 );
	}
	// No extension in the address: the bytes say what it is.
	if ( '' === pathinfo( $name, PATHINFO_EXTENSION ) ) {
		$ext  = wp_get_default_extension_for_mime_type( $mime );
		$name = ( '' === $name ? 'picture' : $name ) . ( $ext ? '.' . $ext : '' );
	}
	return array( $tmp, $name );
}

/** @return array<string,mixed>|\WP_Error */
function import_media( $input = null, bool $fill = true ) {
	$input = input( $input );
	if ( isset( $input['url'] ) === isset( $input['data'] ) || ( isset( $input['data'] ) && ! is_string( $input['filename'] ?? null ) ) ) {
		return refuse( 'import_source', __( 'Send either url, or data together with filename.', 'easy-fields' ) );
	}
	if ( isset( $input['url'] ) ) {
		$url = (string) $input['url'];
		if ( ! public_url( $url ) ) {
			return refuse( 'import_url', __( 'This address cannot be used. Send a public http or https address without a login in it.', 'easy-fields' ) );
		}
		$known = imported_before( $url );
		if ( $known > 0 ) {
			$reply = array( 'dry_run' => is_dry_run( $input ) ) + imported_reply( $known, true );
			$alt = $input['alt'] ?? null;
			// A picture found by imported_before() is one this user may edit.
			if ( is_string( $alt ) && '' === trim( $reply['alt'] ) ) {
				if ( $fill && ! $reply['dry_run'] && fill_alt( $known, $alt ) ) {
					$reply['alt'] = sanitize_text_field( $alt );
				}
			} elseif ( is_string( $alt ) && $alt !== $reply['alt'] ) {
				$reply['note'] = __( 'This picture was imported before, so the alt text was not changed.', 'easy-fields' );
			}
			return $reply;
		}
	}
	if ( is_dry_run( $input ) ) {
		return array( 'dry_run' => true );
	}
	$file = import_file( $input );
	if ( is_wp_error( $file ) ) {
		return $file;
	}
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	// Core stores post data slashed.
	$id = media_handle_sideload( array( 'name' => $file[1], 'tmp_name' => $file[0] ), 0, null, array( 'post_title' => wp_slash( sanitize_text_field( pathinfo( $file[1], PATHINFO_FILENAME ) ) ) ) );
	wp_delete_file( $file[0] );
	if ( is_wp_error( $id ) ) {
		return refuse( 'import_refused', scrub( $id->get_error_message() ) );
	}
	if ( isset( $input['url'] ) ) {
		update_post_meta( $id, IMPORT_META, wp_slash( (string) $input['url'] ) );
	}
	if ( is_string( $input['alt'] ?? null ) ) {
		update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $input['alt'] ) ) );
	}
	return imported_reply( (int) $id, false );
}

/**
 * @param array<string,array{url:string,alt:string}> $imports
 * @param array<string,int> $ids picture URL => ID
 * @return list<array<string,mixed>> problems: the page is saved by then, and an error would have it built twice
 */
function fill_alts( array $imports, array $ids, int $post_id ): array {
	$out = array();
	foreach ( $imports as $url => $one ) {
		try {
			fill_alt( $ids[ $url ], $one['alt'] );
		} catch ( \Throwable ) {
			$out[] = \UnleashWP\Fields\validate\problem( 'media.' . $ids[ $url ], 'alt_not_saved', 'other code of the site stopped saving the alt text of picture ' . $ids[ $url ], 'check its alt text in the media library; the post itself is saved' );
		}
	}
	return \UnleashWP\Fields\content\with_file( 'post:' . $post_id, $out );
}

/**
 * Imports the queued pictures. A failure takes back what this call imported so far, and what a later step adds to $created.
 *
 * @param array<string,array{url:string,alt:string}> $imports
 * @param list<int> $created
 * @return array<string,int>|\WP_Error picture URL => ID
 */
function import_all( array $imports, array &$created ) {
	$ids = array();
	foreach ( $imports as $url => $one ) {
		// An alt text for a picture already there is written by the caller, once its save went through.
		$at   = count( $created );
		$note = static function ( int $id ) use ( &$created, $at ): void {
			$created[ $at ] ??= $id;
		};
		// Noted as it is stored: a later hook may throw.
		add_action( 'add_attachment', $note, PHP_INT_MIN );
		try {
			$got = import_media( $one, false );
		} catch ( \Throwable $error ) {
			$got = stopped( $error );
		} finally {
			remove_action( 'add_attachment', $note, PHP_INT_MIN );
		}
		if ( is_wp_error( $got ) ) {
			drop_media( $created );
			return $got;
		}
		$ids[ $url ] = (int) $got['id'];
	}
	return $ids;
}

/** @return array<string,mixed> */
function problem_at( string $path, string $reason, string $message, mixed $allowed = null ): array {
	$cut = is_array( $allowed ) && count( $allowed ) > LISTED;
	$out = array( 'path' => $path, 'reason' => $reason, 'message' => short( $message ) ) + ( null === $allowed ? array() : array( 'allowed' => $cut ? array_slice( $allowed, 0, LISTED ) : $allowed ) );
	return $out + ( $cut ? array( 'allowed_truncated' => true ) : array() );
}

// An MCP client gets the message alone, so the first problem goes into it.
function first_problem( string $message, array $errors ): string {
	$first   = $errors[0];
	$allowed = array_filter( (array) ( $first['allowed'] ?? array() ), 'is_scalar' );
	/* translators: %s: the values a field takes, comma separated */
	$list = array() === $allowed ? '' : ' ' . sprintf( __( 'Allowed: %s.', 'easy-fields' ), implode( ', ', $allowed ) );
	// Said after the cut of the list, which would drop it.
	$more = empty( $first['allowed_truncated'] ) ? '' : ' ' . __( 'The list of allowed values is cut, there are more.', 'easy-fields' );
	return $message . ' ' . $first['path'] . ': ' . $first['message'] . short( $list ) . $more;
}

/** @return list<string> problem_at() cuts it and says so */
function listed( array $names ): array {
	return array_values( array_map( 'strval', $names ) );
}

/** The choices of a field, when it has a short list. */
function allowed_of( array $spec ): ?array {
	$field   = \UnleashWP\Fields\resolve_field( $spec );
	$choices = $field['options']['choices'] ?? $spec['enum'] ?? null;
	if ( 'color' === $field['component'] ) {
		$sets    = (array) wp_get_global_settings( array( 'color', 'palette' ) );
		$palette = array_merge( $sets['theme'] ?? array(), $sets['custom'] ?? array() );
		$choices = array_map( static fn( array $one ): string => 'var:preset|color|' . $one['slug'], array() === $palette ? ( $sets['default'] ?? array() ) : $palette );
	}
	if ( $choices instanceof \Closure ) {
		$list    = \UnleashWP\Fields\list_of( $choices, true );
		$choices = null === $list ? null : array_keys( \UnleashWP\Fields\choice_map( $list ) );
	}
	return is_array( $choices ) ? listed( array_is_list( $choices ) ? $choices : array_keys( $choices ) ) : null;
}

// Core's kses sits on the whole content and turns an & in a block's JSON into &amp;; so the values are filtered here, the JSON is not.
function safe_value( $value ) {
	if ( current_user_can( 'unfiltered_html' ) ) {
		return $value;
	}
	if ( is_object( $value ) ) {
		return array() === (array) $value ? $value : (object) safe_value( (array) $value );
	}
	if ( ! is_array( $value ) ) {
		return filter_block_kses_value( $value, 'post' );
	}
	$out = array();
	foreach ( $value as $key => $one ) {
		$out[ is_string( $key ) ? filter_block_kses_value( $key, 'post' ) : $key ] = safe_value( $one );
	}
	return $out;
}

/**
 * Runs a content write with core's kses on the content stepping aside for exactly $own, which safe_value() filtered already.
 * Any other write that happens meanwhile (a save_post hook) still goes through core's filter.
 */
function without_content_kses( callable $write, string $own ) {
	$guard = static fn( $content ) => $own === wp_unslash( (string) $content ) ? $content : wp_filter_post_kses( $content );
	$moved = array();
	foreach ( array( 'content_save_pre', 'content_filtered_save_pre' ) as $tag ) {
		$priority = has_filter( $tag, 'wp_filter_post_kses' );
		if ( false !== $priority ) {
			remove_filter( $tag, 'wp_filter_post_kses', $priority );
			add_filter( $tag, $guard, $priority );
			$moved[ $tag ] = $priority;
		}
	}
	try {
		return $write();
	} finally {
		foreach ( $moved as $tag => $priority ) {
			remove_filter( $tag, $guard, $priority );
			add_filter( $tag, 'wp_filter_post_kses', $priority );
		}
	}
}

// A rich text value is inline HTML: a block inside the line, or a tag left open, makes the editor drop the block.
function rich_problem( string $html ): ?string {
	if ( str_contains( $html, '<!--' ) ) {
		return __( 'Send no HTML comments.', 'easy-fields' );
	}
	if ( 1 === preg_match( '~</?(?:p|div|h[1-6]|ul|ol|li|figure|section|table|blockquote|pre|hr)\b~i', $html ) ) {
		return __( 'Send inline HTML only (a, strong, em, br, span, code); one block holds one paragraph or heading.', 'easy-fields' );
	}
	$open = array();
	preg_match_all( '~<(/?)([a-z][a-z0-9]*)\b[^>]*?(/?)>~i', $html, $tags, PREG_SET_ORDER );
	foreach ( $tags as $tag ) {
		$name = strtolower( $tag[2] );
		if ( '' !== $tag[3] || in_array( $name, array( 'br', 'img', 'wbr' ), true ) ) {
			continue;
		}
		if ( '' === $tag[1] ) {
			$open[] = $name;
		} elseif ( array_pop( $open ) !== $name ) {
			return __( 'A closing tag does not match its opening tag.', 'easy-fields' );
		}
	}
	return array() === $open ? null : __( 'A tag is left open. Close every tag you open.', 'easy-fields' );
}

/**
 * The core blocks saved as markup, which PHP can write the way the editor's save() does. Anything else static is refused.
 *
 * @return array<string,array{values:array<string,array<string,mixed>>,required:list<string>,rich:list<string>,make:callable|null}>
 */
function static_blocks(): array {
	$text = array( 'type' => 'string', 'maxLength' => 20000 );
	$none = array( 'values' => array(), 'required' => array(), 'rich' => array() );
	return array(
		'core/paragraph' => array(
			'values'   => array( 'content' => $text ),
			'required' => array( 'content' ),
			'rich'     => array( 'content' ),
			'make'     => static fn( array $v ): array => array( array(), '<p>' . $v['content'] . '</p>', '' ),
		),
		'core/heading'   => array(
			'values'   => array( 'content' => $text, 'level' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 6 ) ),
			'required' => array( 'content' ),
			'rich'     => array( 'content' ),
			'make'     => static function ( array $v ): array {
				$level = (int) ( $v['level'] ?? 2 );
				return array( 2 === $level ? array() : array( 'level' => $level ), '<h' . $level . ' class="wp-block-heading">' . $v['content'] . '</h' . $level . '>', '' );
			},
		),
		'core/list'      => array(
			'values'   => array( 'items' => array( 'type' => 'array', 'minItems' => 1, 'maxItems' => 100, 'items' => $text ), 'ordered' => array( 'type' => 'boolean' ) ),
			'required' => array( 'items' ),
			'rich'     => array(),
			'make'     => static fn( array $v ): array => array( empty( $v['ordered'] ) ? array() : array( 'ordered' => true ), '<' . ( empty( $v['ordered'] ) ? 'ul' : 'ol' ) . ' class="wp-block-list">', '</' . ( empty( $v['ordered'] ) ? 'ul' : 'ol' ) . '>' ),
		),
		'core/list-item' => array(
			'values'   => array( 'content' => $text ),
			'required' => array( 'content' ),
			'rich'     => array( 'content' ),
			'make'     => static fn( array $v ): array => array( array(), '<li>' . $v['content'] . '</li>', '' ),
		),
		'core/image'     => array(
			'values'   => array( 'id' => array( 'type' => 'integer', 'minimum' => 1 ), 'url' => array( 'type' => 'string', 'maxLength' => 2000 ), 'alt' => array( 'type' => 'string', 'maxLength' => 500 ), 'size' => array( 'type' => 'string', 'maxLength' => 64 ) ),
			'required' => array(),
			'rich'     => array(),
			'make'     => static function ( array $v ): array {
				// Url bound: the editor saves an image without src, id or wp-image class; the page fills the address.
				if ( ! isset( $v['id'] ) ) {
					return array( array(), '<figure class="wp-block-image"><img alt="' . esc_attr( (string) ( $v['alt'] ?? '' ) ) . '"/></figure>', '' );
				}
				$size = (string) ( $v['size'] ?? 'large' );
				$src  = wp_get_attachment_image_src( (int) $v['id'], $size );
				$alt  = (string) ( $v['alt'] ?? get_post_meta( (int) $v['id'], '_wp_attachment_image_alt', true ) );
				$img  = '<img src="' . esc_url( is_array( $src ) ? $src[0] : '' ) . '" alt="' . esc_attr( $alt ) . '" class="wp-image-' . (int) $v['id'] . '"/>';
				return array( array( 'id' => (int) $v['id'], 'sizeSlug' => $size, 'linkDestination' => 'none' ), '<figure class="wp-block-image size-' . esc_attr( $size ) . '">' . $img . '</figure>', '' );
			},
		),
		'core/buttons'   => $none + array( 'make' => static fn(): array => array( array(), '<div class="wp-block-buttons">', '</div>' ) ),
		'core/button'    => array(
			'values'   => array( 'text' => $text, 'url' => array( 'type' => 'string', 'maxLength' => 2000 ) ),
			'required' => array( 'text' ),
			'rich'     => array( 'text' ),
			'make'     => static fn( array $v ): array => array( array(), '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button"' . ( isset( $v['url'] ) ? ' href="' . esc_url( $v['url'] ) . '"' : '' ) . '>' . $v['text'] . '</a></div>', '' ),
		),
		'core/group'     => $none + array( 'make' => static fn(): array => array( array(), '<div class="wp-block-group">', '</div>' ) ),
		'core/columns'   => $none + array( 'make' => static fn(): array => array( array(), '<div class="wp-block-columns">', '</div>' ) ),
		'core/column'    => $none + array( 'make' => static fn(): array => array( array(), '<div class="wp-block-column">', '</div>' ) ),
		'core/block'     => array(
			'values'   => array( 'ref' => array( 'type' => 'integer', 'minimum' => 1 ) ),
			'required' => array( 'ref' ),
			'rich'     => array(),
			'make'     => static fn( array $v ): array => array( array( 'ref' => (int) $v['ref'] ), '', '' ),
		),
		'core/accordion' => array( 'values' => array( 'autoclose' => array( 'type' => 'boolean' ) ) ) + $none + array( 'make' => static fn( array $v ): array => array( empty( $v['autoclose'] ) ? array() : array( 'autoclose' => true ), '<div role="group" class="wp-block-accordion">', '</div>' ) ),
		'core/accordion-item' => array( 'values' => array( 'openByDefault' => array( 'type' => 'boolean' ) ) ) + $none + array( 'make' => static fn( array $v ): array => empty( $v['openByDefault'] ) ? array( array(), '<div class="wp-block-accordion-item">', '</div>' ) : array( array( 'openByDefault' => true ), '<div class="wp-block-accordion-item is-open">', '</div>' ) ),
		'core/accordion-heading' => array(
			'values'   => array( 'title' => $text, 'level' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 6 ) ),
			'required' => array( 'title' ),
			'rich'     => array( 'title' ),
			'make'     => static function ( array $v ): array {
				$level = (int) ( $v['level'] ?? 3 );
				return array( 3 === $level ? array() : array( 'level' => $level ), '<h' . $level . ' class="wp-block-accordion-heading has-icon has-icon-right"><button type="button" class="wp-block-accordion-heading__toggle"><span class="wp-block-accordion-heading__toggle-title">' . $v['title'] . '</span><span class="wp-block-accordion-heading__toggle-icon" aria-hidden="true">+</span></button></h' . $level . '>', '' );
			},
		),
		'core/accordion-panel' => $none + array( 'make' => static fn(): array => array( array(), '<div role="region" class="wp-block-accordion-panel">', '</div>' ) ),
		'core/query'     => array(
			'values'   => array(
				'post_type' => array( 'type' => 'string', 'maxLength' => 20 ),
				'per_page'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
				'offset'    => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 1000 ),
				'order'     => array( 'type' => 'string', 'enum' => array( 'asc', 'desc' ) ),
				'order_by'  => array( 'type' => 'string', 'enum' => array( 'date', 'title' ) ),
			),
			'required' => array(),
			'rich'     => array(),
			'make'     => static fn( array $v ): array => array(
				array(
					'queryId' => (int) $v['queryId'],
					'query'   => array(
						'perPage'  => (int) ( $v['per_page'] ?? 3 ),
						'pages'    => 0,
						'offset'   => (int) ( $v['offset'] ?? 0 ),
						'postType' => (string) ( $v['post_type'] ?? 'post' ),
						'order'    => (string) ( $v['order'] ?? 'desc' ),
						'orderBy'  => (string) ( $v['order_by'] ?? 'date' ),
						'author'   => '',
						'search'   => '',
						// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- an attribute of core's block, no query.
						'exclude'  => array(),
						'sticky'   => '',
						'inherit'  => false,
					),
				),
				'<div class="wp-block-query">',
				'</div>',
			),
		),
		'core/separator' => $none + array( 'make' => static fn(): array => array( array(), '<hr class="wp-block-separator has-alpha-channel-opacity"/>', '' ) ),
	);
}

// A dynamic block of a plugin or theme is taken to save no markup; one that does shows as invalid in the editor.
function comment_block( ?\WP_Block_Type $type ): bool {
	// An attribute read from the saved markup (not from post meta) cannot be set through the comment.
	$read = static fn( $attribute ): bool => is_array( $attribute ) && isset( $attribute['source'] ) && 'meta' !== $attribute['source'];
	return null !== $type && $type->is_dynamic() && ( in_array( $type->name, CORE_COMMENT_BLOCKS, true ) || ! str_starts_with( $type->name, 'core/' ) ) && array() === array_filter( (array) $type->attributes, $read );
}

/** The blocks a call may name: the core ones saved as markup, and the dynamic ones. */
function usable_blocks(): array {
	$ours   = array();
	$others = array();
	foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
		if ( comment_block( $type ) ) {
			if ( our_block( $type ) ) {
				$ours[] = (string) $name;
			} else {
				$others[] = (string) $name;
			}
		}
	}
	return array_values( array_merge( $ours, array_diff( array_keys( static_blocks() ), array( 'core/list-item' ) ), $others ) );
}

/**
 * Core's schema check, then the value in the type the schema names: "false" passes as a boolean, but a block that
 * reads the text would take it as true. A text is no list, though core splits one at each space.
 *
 * @param array<string,mixed> $schema
 * @return true|\WP_Error
 */
function typed_value( mixed &$value, array $schema, string $key ) {
	$types = (array) ( $schema['type'] ?? array() );
	$text  = is_string( $value ) && ! in_array( 'string', $types, true );
	if ( $text ) {
		$types          = array_values( array_diff( $types, array( 'array' ) ) );
		$schema['type'] = 1 === count( $types ) ? $types[0] : $types;
	}
	if ( $text && array() === $types ) {
		/* translators: %s: the name of a block value */
		return new \WP_Error( 'rest_invalid_type', sprintf( __( '%s must be a list.', 'easy-fields' ), $key ) );
	}
	$valid = rest_validate_value_from_schema( $value, $schema, $key );
	// With several types core takes the first that fits, "0049" as 49: such a value stays as sent, unless no text is allowed.
	if ( true === $valid && ! is_object( $value ) && ( $text || is_array( $value ) || 1 === count( $types ) ) ) {
		$value = rest_sanitize_value_from_schema( $value, $schema, $key );
	}
	return $valid;
}

function synced_pattern( int $id ): bool {
	$post = get_post( $id );
	return null !== $post && 'wp_block' === $post->post_type && 'publish' === $post->post_status && 'unsynced' !== get_post_meta( $id, 'wp_pattern_sync_status', true ) && current_user_can( 'read_post', $id );
}

/** @return list<int> the first ones, for the message of an error */
function synced_patterns(): array {
	$found = get_posts(
		array(
			'post_type'      => 'wp_block',
			'posts_per_page' => LISTED,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only after a wrong ID.
			'meta_query'     => array( array( 'key' => 'wp_pattern_sync_status', 'compare' => 'NOT EXISTS' ) ),
		)
	);
	return array_values( array_filter( array_column( $found, 'ID' ), __NAMESPACE__ . '\\synced_pattern' ) );
}

/**
 * The values of one block, checked against its schema: a list of problems, and the attributes that would be stored.
 * A picture field given a public URL is queued in $imports and holds a marker until the picture has an ID.
 *
 * @param array<string,mixed> $values
 * @param array<string,array{url:string,alt:string}> $imports
 * @param list<array<string,mixed>> $errors
 * @return array<string,mixed>
 */
function check_values( string $name, array $values, string $path, array &$errors, array &$imports, array $bound = array() ): array {
	$static = static_blocks()[ $name ] ?? null;
	$type   = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
	if ( null === $static && ! comment_block( $type ) ) {
		$errors[] = problem_at( $path, 'unsupported_block', null === $type ? __( 'This block is not registered.', 'easy-fields' ) : __( 'This block is saved as markup that only the editor can write. Use one of the allowed blocks.', 'easy-fields' ), listed( usable_blocks() ) );
		return array();
	}
	$schemas = null !== $static ? $static['values'] : block_fields( $type );
	$dressed = in_array( $name, DRESSED_BLOCKS, true );
	$out     = array();
	foreach ( $values as $key => $value ) {
		$key  = (string) $key;
		$at   = $path . '.values.' . $key;
		$spec = $schemas[ $key ] ?? null;
		// The block's own settings; a field of this name that the block defines itself wins.
		if ( in_array( $key, DESIGN_KEYS, true ) && null !== $type && ( null === $static || ( $dressed && in_array( $key, WRAPPER_KEYS, true ) ) ) && ! own_field( $name, $key, $spec ) && block_supports_design( $type, $key ) ) {
			$design = design_value( $type, $key, $value );
			if ( array_key_exists( 'value', $design ) ) {
				// Spacing lives in core's style attribute, and nothing else of it can be sent.
				$out[ 'spacing' === $key ? 'style' : $key ] = 'spacing' === $key ? array( 'spacing' => $design['value'] ) : $design['value'];
			} else {
				$errors[] = problem_at( $at, 'invalid', $design['message'], $design['allowed'] ?? null );
			}
			continue;
		}
		// Core writes the anchor as the id of the block's element.
		if ( 'anchor' === $key && null !== $type && ! own_field( $name, $key, $spec ) && ! empty( $type->supports['anchor'] ) ) {
			if ( is_string( $value ) && 1 === preg_match( '/^[^\s#"\'<>&]{1,100}$/Du', $value ) ) {
				$out[ $key ] = $value;
			} else {
				$errors[] = problem_at( $at, 'invalid', __( 'An anchor is one word without spaces and without #.', 'easy-fields' ) );
			}
			continue;
		}
		if ( in_array( $key, $bound, true ) ) {
			$errors[] = problem_at( $at, 'bound', __( 'This value is bound to a field. Leave it out.', 'easy-fields' ) );
			continue;
		}
		if ( null === $spec ) {
			$errors[] = problem_at( $at, 'unknown_field', __( 'This block has no such value.', 'easy-fields' ), $dressed ? array_values( array_filter( WRAPPER_KEYS, static fn( string $one ): bool => block_supports_design( $type, $one ) ) ) : listed( array_keys( $schemas ) ) );
			continue;
		}
		$image = null === $static && 'image' === \UnleashWP\Fields\resolve_field( $spec )['component'];
		if ( ( $image || ( 'core/image' === $name && 'url' === $key ) ) && is_string( $value ) ) {
			if ( ! queue_import( $value, is_string( $values['alt'] ?? null ) ? $values['alt'] : '', $at, $errors, $imports ) ) {
				continue;
			}
			if ( $image ) {
				$out[ $key ] = array( '__import' => $value );
			} else {
				$out['id'] = array( '__import' => $value );
			}
			continue;
		}
		if ( null !== $static ) {
			$valid = typed_value( $value, $spec, $key );
			if ( ! is_wp_error( $valid ) && in_array( $key, array( 'content', 'text', 'items', 'title' ), true ) ) {
				$value = safe_value( $value );
			}
			$why   = is_wp_error( $valid ) ? array( 'reason' => 'invalid', 'message' => $valid->get_error_message() ) : null;
			$items = in_array( $key, $static['rich'], true ) ? array( $value ) : ( 'items' === $key && is_array( $value ) ? $value : array() );
			foreach ( null === $why ? $items : array() as $one ) {
				$said = is_string( $one ) ? rich_problem( $one ) : null;
				$why  = null !== $said ? array( 'reason' => 'invalid', 'message' => $said ) : $why;
			}
			if ( null === $why && 'url' === $key && 'core/button' === $name && esc_url_raw( (string) $value ) !== $value ) {
				$why = array( 'reason' => 'invalid', 'message' => __( 'This address is not valid.', 'easy-fields' ) );
			}
			if ( null === $why && 'core/image' === $name && 'id' === $key && ( ! wp_attachment_is_image( (int) $value ) || ! current_user_can( 'read_post', (int) $value ) ) ) {
				$why = array( 'reason' => 'invalid', 'message' => __( 'This ID is not a picture in the library.', 'easy-fields' ) );
			}
			if ( null === $why && 'core/query' === $name && 'post_type' === $key && ! is_post_type_viewable( (string) $value ) ) {
				$why = array( 'reason' => 'invalid', 'message' => __( 'Visitors cannot see posts of this type.', 'easy-fields' ), 'allowed' => listed( array_values( array_filter( get_post_types(), 'is_post_type_viewable' ) ) ) );
			}
			if ( null === $why && 'core/block' === $name && ! synced_pattern( (int) $value ) ) {
				$why = array( 'reason' => 'invalid', 'message' => __( 'This ID is not a published synced pattern that you may read.', 'easy-fields' ), 'allowed' => listed( synced_patterns() ) );
			}
			if ( null === $why && 'core/image' === $name && 'size' === $key && ! in_array( $value, array_merge( get_intermediate_image_sizes(), array( 'full' ) ), true ) ) {
				$why = array( 'reason' => 'invalid', 'message' => __( 'This image size does not exist.', 'easy-fields' ), 'allowed' => listed( array_merge( get_intermediate_image_sizes(), array( 'full' ) ) ) );
			}
		} elseif ( our_block( $type ) ) {
			$why = refusal( $key, $spec, $value, 0 );
			// The check a save of post fields runs: without it a wrong value is emptied and reported as written.
			$checked = null === $why && null !== $value ? \UnleashWP\Fields\check_value( $spec, $value, 'post', $key ) : true;
			$why     = is_wp_error( $checked ) ? array( 'reason' => 'refused', 'message' => short( $checked->get_error_message() ) ) : $why;
			// "Not a valid value" says nothing about a picture or an address.
			$takes = array(
				'image' => __( 'This ID is not a picture in the library.', 'easy-fields' ),
				'link'  => __( 'This address is not valid.', 'easy-fields' ),
			)[ \UnleashWP\Fields\resolve_field( $spec )['component'] ] ?? null;
			// "Required" stays: an empty field has no wrong address.
			$why   = null === $why || null === $takes || ( is_wp_error( $checked ) && 'required' === ( $checked->get_error_data()['reason'] ?? '' ) ) ? $why : array( 'reason' => $why['reason'], 'message' => $takes );
		} elseif ( isset( $spec['source'] ) ) {
			$why = array( 'reason' => 'unsupported_field', 'message' => __( 'This value is read from the saved markup, which only the editor writes.', 'easy-fields' ) );
		} else {
			$valid = isset( $spec['type'] ) ? typed_value( $value, array_intersect_key( $spec, array_flip( array( 'type', 'enum', 'items', 'minimum', 'maximum' ) ) ), $key ) : true;
			$why   = is_wp_error( $valid ) ? array( 'reason' => 'invalid', 'message' => $valid->get_error_message() ) + ( isset( $spec['enum'] ) ? array( 'allowed' => $spec['enum'] ) : array() ) : null;
		}
		if ( null !== $why ) {
			$errors[] = problem_at( $at, $why['reason'], $why['message'], $why['allowed'] ?? ( null === $static ? allowed_of( $spec ) : null ) );
			continue;
		}
		$out[ $key ] = null !== $static ? $value : safe_value( our_block( $type ) ? \UnleashWP\Fields\sanitize_field( $spec, $value ) : $value );
	}
	if ( isset( $out['backgroundColor'], $out['gradient'] ) ) {
		$errors[] = problem_at( $path . '.values.gradient', 'invalid', __( 'Send a background color or a gradient, not both.', 'easy-fields' ) );
	}
	foreach ( null !== $static ? $static['required'] : array() as $key ) {
		// A bound text is filled when the page is shown; the saved markup holds none.
		if ( in_array( $key, $bound, true ) ) {
			$out[ $key ] = '';
		} elseif ( ! array_key_exists( $key, $out ) ) {
			$errors[] = problem_at( $path . '.values.' . $key, 'required', __( 'This value is needed.', 'easy-fields' ) );
		}
	}
	if ( 'core/image' === $name && ! isset( $out['id'] ) && ! in_array( 'url', $bound, true ) && array() === array_filter( $errors, static fn( array $e ): bool => str_starts_with( $e['path'], $path . '.values' ) ) ) {
		$errors[] = problem_at( $path . '.values', 'required', __( 'Send id or url.', 'easy-fields' ) );
	}
	return $out;
}

/** Whether the block type may stand inside these blocks: its parent and ancestor rules, and what the block around it allows. */
function fits_in( string $name, array $above ): bool {
	$registry = \WP_Block_Type_Registry::get_instance();
	$type     = $registry->get_registered( $name );
	$near     = array() === $above ? null : end( $above );
	$room     = null === $near ? null : $registry->get_registered( $near )?->allowed_blocks;
	if ( is_array( $room ) && ! in_array( $name, $room, true ) ) {
		return false;
	}
	if ( null === $type || ( ! is_array( $type->parent ) && ! is_array( $type->ancestor ) ) ) {
		return true;
	}
	return ( is_array( $type->parent ) && in_array( $near ?? 'core/post-content', $type->parent, true ) ) || ( is_array( $type->ancestor ) && array() !== array_intersect( $type->ancestor, $above ) );
}

/**
 * The bindings of one block as a plugin accepts them, or null when it takes none or refused: then $keys still names the
 * attributes sent, so their values are not reported as missing as well.
 *
 * @param array<string,mixed> $spec
 * @param list<array<string,mixed>> $errors
 * @param list<string> $keys
 * @return array<string,mixed>|null
 */
function plan_bindings( array $spec, string $name, string $path, string $type, array &$errors, array &$keys ): ?array {
	if ( ! array_key_exists( 'bindings', $spec ) ) {
		return null;
	}
	$at      = $path . '.bindings';
	$sent    = json_decode( (string) wp_json_encode( $spec['bindings'] ), true );
	$keys    = is_array( $sent ) ? array_map( 'strval', array_keys( $sent ) ) : array();
	$checked = apply_filters( 'easy_fields_ability_block_bindings', null, $sent, $name, $at, $type );
	if ( ! is_array( $checked ) ) {
		$errors[] = problem_at( $at, 'unknown_field', __( 'This block has no such key here.', 'easy-fields' ), array( 'name', 'values', 'inner' ) );
		return null;
	}
	foreach ( (array) ( $checked['errors'] ?? array() ) as $error ) {
		$errors[] = $error;
	}
	return is_array( $checked['bindings'] ?? null ) ? (array) safe_value( $checked['bindings'] ) : null;
}

/**
 * One block of the list, with its inner blocks, as a plan: nothing is stored and nothing is fetched here.
 *
 * @param array<string,mixed> $spec
 * @param list<array<string,mixed>> $errors
 * @param array<string,array{url:string,alt:string}> $imports
 * @param list<string>|null $above the blocks around this one, nearest last; null when it is not known (a block that is already in the content)
 * @param string $type the post type the blocks are for
 * @return array{name:string,attrs:array<string,mixed>,kids:list<array<string,mixed>>}|null null when the entry has no name or the call is too large
 */
function plan_block( $spec, string $path, array &$errors, array &$imports, int $depth, int &$count, ?array $above = array(), string $type = '' ): ?array {
	$spec = $spec instanceof \stdClass ? (array) $spec : $spec;
	$name = is_array( $spec ) && is_string( $spec['name'] ?? null ) ? $spec['name'] : '';
	if ( ++$count > PAGE_BLOCKS || $depth > PAGE_DEPTH || '' === $name ) {
		$errors[] = problem_at( $path, 'too_large', __( 'Send at most 300 blocks in all, nested at most 8 deep, each with a name.', 'easy-fields' ) );
		return null;
	}
	$values = $spec['values'] ?? array();
	$values = $values instanceof \stdClass ? (array) $values : $values;
	$inner  = $spec['inner'] ?? array();
	$bound  = array();
	$stored = is_array( $spec ) ? plan_bindings( $spec, $name, $path, $type, $errors, $bound ) : null;
	$attrs  = check_values( $name, is_array( $values ) ? $values : array(), $path, $errors, $imports, $bound );
	if ( null !== $stored ) {
		$attrs['metadata'] = array( 'bindings' => $stored );
	}
	if ( null !== $above && ! fits_in( $name, $above ) ) {
		$errors[] = problem_at( $path, 'not_allowed', __( 'This block cannot be placed here: its type needs another block around it, or the block around it does not take it.', 'easy-fields' ) );
	}
	$style = is_array( $spec ) ? ( $spec['style'] ?? null ) : null;
	$type_of = null === $style ? null : \WP_Block_Type_Registry::get_instance()->get_registered( $name );
	if ( null !== $type_of && 'default' !== $style ) {
		if ( in_array( $style, style_names( $type_of ), true ) ) {
			$attrs['className'] = 'is-style-' . $style;
		} else {
			$errors[] = problem_at( $path . '.style', 'invalid', __( 'This block has no such style.', 'easy-fields' ), style_names( $type_of ) );
		}
	}
	if ( 'core/query' === $name ) {
		// The editor numbers each list, so that turning the page of one leaves the others alone.
		$attrs['queryId'] = $count;
	}
	$kids   = array();
	if ( 'core/list' === $name && is_array( $attrs['items'] ?? null ) ) {
		foreach ( $attrs['items'] as $item ) {
			$kids[] = array( 'name' => 'core/list-item', 'attrs' => array( 'content' => $item ), 'kids' => array() );
		}
		unset( $attrs['items'] );
	}
	$leaf = array( 'core/paragraph', 'core/heading', 'core/list-item', 'core/image', 'core/button', 'core/separator', 'core/list', 'core/block', 'core/accordion-heading' );
	if ( is_array( $inner ) && array() !== $inner && in_array( $name, $leaf, true ) ) {
		$errors[] = problem_at( $path . '.inner', 'not_allowed', __( 'This block holds no inner blocks.', 'easy-fields' ) );
	}
	foreach ( is_array( $inner ) && ! in_array( $name, $leaf, true ) ? $inner : array() as $i => $child ) {
		$plan = plan_block( $child, $path . '.inner[' . $i . ']', $errors, $imports, $depth + 1, $count, array_merge( (array) $above, array( $name ) ), $type );
		if ( null !== $plan ) {
			$kids[] = $plan;
		}
	}
	// A kid that was refused is named already.
	if ( 'core/accordion-item' === $name && count( $kids ) === count( (array) $inner ) && ACCORDION_ITEM !== array_column( $kids, 'name' ) ) {
		$errors[] = problem_at( $path . '.inner', 'not_allowed', __( 'An accordion item holds one heading and one panel, in this order.', 'easy-fields' ), ACCORDION_ITEM );
	}
	$level  = '';
	$wanted = \UnleashWP\Fields\template_breach( $name, $kids, $level );
	if ( null !== $wanted ) {
		$errors[] = problem_at( $path . $level . '.inner', 'not_allowed', __( 'The template of this block is locked. Send its blocks in the order named, or no inner blocks.', 'easy-fields' ), $wanted );
	}
	return array( 'name' => $name, 'attrs' => $attrs, 'kids' => $kids );
}

/** @param mixed $value */
function with_ids( $value, array $ids ) {
	if ( ! is_array( $value ) ) {
		return $value;
	}
	if ( array( '__import' ) === array_keys( $value ) ) {
		return $ids[ $value['__import'] ] ?? 0;
	}
	return array_map( static fn( $one ) => with_ids( $one, $ids ), $value );
}

/**
 * The plan as the block array core serializes: dynamic blocks hold their values in the comment only, the saved ones get their markup.
 *
 * @param array<string,mixed> $plan
 * @param array<string,int>   $ids picture URL => ID
 * @return array<string,mixed>
 */
function block_of( array $plan, array $ids ): array {
	$attrs = with_ids( $plan['attrs'], $ids );
	$kids  = array_map( static fn( array $kid ): array => block_of( $kid, $ids ), $plan['kids'] );
	$make  = static_blocks()[ $plan['name'] ]['make'] ?? null;
	$set   = null === $make ? array( $attrs, '', '' ) : $make( $attrs );
	if ( null !== $make ) {
		$set[1]  = dressed( $set[1], $attrs );
		if ( isset( $attrs['anchor'] ) && '' !== $set[1] ) {
			$set[1]  = (string) preg_replace( '~^<[a-z0-9]+(?: role="[a-z]+")?~', '$0 id="' . esc_attr( $attrs['anchor'] ) . '"', $set[1], 1 );
			$set[0] += array( 'anchor' => $attrs['anchor'] );
		}
		$set[0] += array_intersect_key( $attrs, array_flip( array( 'align', 'layout', 'style', 'backgroundColor', 'textColor', 'gradient', 'className' ) ) );
		// The editor writes the comment in the order the type registers its attributes.
		$order  = array_keys( (array) \WP_Block_Type_Registry::get_instance()->get_registered( $plan['name'] )?->attributes );
		$set[0] = array_replace( array_intersect_key( array_flip( $order ), $set[0] ), $set[0] );
	}
	$mark  = $set[1] . $set[2];
	$parts = array_merge( '' === $set[1] ? array() : array( $set[1] ), array_fill( 0, count( $kids ), null ), '' === $set[2] ? array() : array( $set[2] ) );
	return array(
		'blockName'    => $plan['name'],
		'attrs'        => null === $make ? $attrs : $set[0] + array_intersect_key( $attrs, array( 'metadata' => 1 ) ),
		'innerBlocks'  => $kids,
		'innerHTML'    => $mark,
		'innerContent' => $parts,
	);
}

function page_type( array $input ): string {
	return is_string( $input['post_type'] ?? null ) ? $input['post_type'] : 'page';
}

function can_build_page( $input = null ): bool {
	$input  = input( $input );
	$object = get_post_type_object( page_type( $input ) );
	// Building anew is editing that page; one that is not there is answered as such below.
	$replaced = isset( $input['replace'] ) ? get_post( (int) $input['replace'] ) : null;
	if ( null !== $replaced ) {
		return current_user_can( 'edit_post', $replaced->ID );
	}
	return null !== $object && current_user_can( $object->cap->create_posts );
}

/**
 * Everything a page call says, checked before anything is stored.
 *
 * @param array<string,mixed> $input
 * @return array{errors:list<array<string,mixed>>,plans:list<array<string,mixed>>,fields:array<string,mixed>,imports:array<string,array{url:string,alt:string}>}
 */
function check_page( array $input, \WP_Post_Type $object, int $post_id = 0 ): array {
	$errors  = array();
	$imports = array();
	$plans   = array();
	$count   = 0;
	if ( isset( $input['parent'] ) ) {
		$parent = get_post( (int) $input['parent'] );
		if ( ! $object->hierarchical || null === $parent || $parent->post_type !== $object->name || ! current_user_can( 'read_post', $parent->ID ) ) {
			$errors[] = problem_at( 'parent', 'invalid', __( 'There is no such parent page of this type that you may use.', 'easy-fields' ) );
		}
	}
	$fields = array();
	$known  = post_fields( $object->name );
	$given  = input( $input['fields'] ?? null );
	foreach ( $given as $key => $value ) {
		$key   = (string) $key;
		$field = $known[ $key ] ?? null;
		if ( null !== $field && is_string( $value ) && 'image' === \UnleashWP\Fields\resolve_field( $field )['component'] ) {
			if ( queue_import( $value, '', 'fields.' . $key, $errors, $imports ) ) {
				$fields[ $key ] = array( '__import' => $value );
			}
			continue;
		}
		$why = refusal( $key, $field, $value, $post_id );
		if ( null === $why ) {
			$fields[ $key ] = $value;
		} else {
			$errors[] = problem_at( 'fields.' . $key, $why['reason'], $why['message'], 'unknown_field' === $why['reason'] ? listed( array_keys( $known ) ) : ( null === $field ? null : allowed_of( $field ) ) );
		}
	}
	// The checks of the editor's save on values that can be known now: choices, conditions, required fields.
	list( $meta ) = \UnleashWP\Fields\check_post_meta( $object->name, $post_id, array_filter( $fields, static fn( $v ): bool => ! is_array( $v ) || array( '__import' ) !== array_keys( $v ) ) );
	foreach ( $meta as $key => $error ) {
		$errors[] = problem_at( 'fields.' . $key, 'invalid', $error->get_error_message(), isset( $known[ $key ] ) ? allowed_of( $known[ $key ] ) : null );
	}
	foreach ( (array) ( $input['blocks'] ?? array() ) as $i => $spec ) {
		$plan = plan_block( $spec, 'blocks[' . $i . ']', $errors, $imports, 1, $count, array(), $object->name );
		if ( null !== $plan ) {
			$plans[] = $plan;
		}
	}
	$data = plan_post_data( $input, $object, $errors );
	return array( 'errors' => $errors, 'plans' => $plans, 'fields' => $fields, 'imports' => $imports ) + $data;
}

/**
 * What the reading options hold now, for the options a call is about to change.
 *
 * @param list<string> $reading
 * @return array<string,string|int>
 */
function reading_now( array $reading ): array {
	$now = array( 'show_on_front' => (string) get_option( 'show_on_front', 'posts' ) );
	foreach ( $reading as $which ) {
		$key         = 'front_page' === $which ? 'page_on_front' : 'page_for_posts';
		$now[ $key ] = (int) get_option( $key, 0 );
	}
	return $now;
}

/**
 * The reading options a built page asks for ("front_page", "posts_page"), checked before anything is saved.
 *
 * @param array<string,mixed> $input
 * @return list<string>|\WP_Error
 */
function reading_of( array $input, \WP_Post_Type $object, string $status ) {
	$want = array_values( array_filter( array( 'front_page', 'posts_page' ), static fn( string $key ): bool => ! empty( $input[ $key ] ) ) );
	if ( array() === $want ) {
		return array();
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return refuse( 'cannot_manage_options', __( 'You may not change the reading settings. Ask an administrator, or leave front_page and posts_page out.', 'easy-fields' ), 403 );
	}
	if ( 2 === count( $want ) ) {
		return refuse( 'front_page_twice', __( 'One page cannot be both the start page and the posts page. Send only one of them.', 'easy-fields' ) );
	}
	if ( 'page' !== $object->name ) {
		return refuse( 'front_page_not_page', __( 'Only a page can be the start page or the posts page. Send post_type page.', 'easy-fields' ) );
	}
	// A later date makes it scheduled, which visitors cannot open yet.
	$date = isset( $input['date'] ) ? full_date( (string) $input['date'] ) : null;
	if ( 'publish' !== $status || ( null !== $date && $date > current_time( 'mysql' ) ) ) {
		return refuse( 'front_page_not_published', __( 'The start page and the posts page must be published. Send status publish.', 'easy-fields' ) );
	}
	return $want;
}

/** @return array<string,mixed> what a dry run says beside blocks and fields, under the input's names */
function would_set( array $plan ): array {
	$params = $plan['params'];
	if ( isset( $params['featured_media'] ) ) {
		$params['featured_image'] = $params['featured_media'];
		unset( $params['featured_media'] );
	}
	return $params + ( array() === $plan['terms'] ? array() : array( 'terms' => $plan['terms'] ) );
}

/** @return array<string,mixed>|\WP_Error */
function build_page( $input = null ) {
	$input  = input( $input );
	$object = get_post_type_object( page_type( $input ) );
	$route  = null === $object || 'attachment' === $object->name || ! $object->public ? '' : rest_get_route_for_post_type_items( $object->name );
	if ( '' === $route ) {
		return refuse( 'unknown_post_type', __( 'This post type cannot be built here. Use a public post type, such as page or post.', 'easy-fields' ) );
	}
	$encoded = wp_json_encode( $input );
	if ( false === $encoded || strlen( $encoded ) > DEFINITION_TEXT_MAX ) {
		return refuse( 'page_too_large', __( 'The call is too large. Build the page in two steps.', 'easy-fields' ), 413 );
	}
	$over = too_many( $input, 'fields' );
	if ( null !== $over ) {
		return $over;
	}
	$replaced = isset( $input['replace'] ) ? replaced_page( $input, $object ) : null;
	if ( is_wp_error( $replaced ) ) {
		return $replaced;
	}
	// A replaced page keeps its status unless another is sent.
	$status = (string) ( $input['status'] ?? ( $replaced->post_status ?? 'draft' ) );
	if ( isset( $input['status'] ) && $status !== ( $replaced->post_status ?? '' ) && in_array( $status, array( 'publish', 'private' ), true ) && ! current_user_can( $object->cap->publish_posts ) ) {
		return refuse( 'cannot_publish', __( 'You may not publish. Send status draft or pending.', 'easy-fields' ), 403 );
	}
	$reading = reading_of( $input, $object, $status );
	if ( is_wp_error( $reading ) ) {
		return $reading;
	}
	$plan = check_page( $input, $object, $replaced->ID ?? 0 );
	if ( array() !== $plan['imports'] && ! current_user_can( 'upload_files' ) ) {
		return cannot_upload();
	}
	$dry = is_dry_run( $input );
	if ( array() !== $plan['errors'] && ! $dry ) {
		/* translators: %d: how many values were refused */
		return new \WP_Error( 'easy_fields_invalid_page', first_problem( sprintf( _n( 'Nothing was saved: %d value is not valid. Fix it and send the call again.', 'Nothing was saved: %d values are not valid. Fix them and send the call again.', count( $plan['errors'] ), 'easy-fields' ), count( $plan['errors'] ) ), $plan['errors'] ), array( 'status' => 400, 'errors' => array_slice( $plan['errors'], 0, LISTED ) ) );
	}
	if ( $dry ) {
		return array(
			'dry_run'     => true,
			'valid'       => array() === $plan['errors'],
			'errors'      => array_slice( $plan['errors'], 0, LISTED ),
			'would_write' => array(
				'post_type' => $object->name,
				'status'    => $status,
				'fields'    => array_map( 'strval', array_keys( $plan['fields'] ) ),
				'blocks'    => count( $plan['plans'] ),
				'pictures'  => array_values( array_keys( $plan['imports'] ) ),
			) + would_set( $plan ) + ( null === $replaced ? array() : array( 'removes' => (object) blocks_in( $replaced->post_content ), 'version' => page_version( $replaced ) ) ) + ( array() === $reading ? array() : array( 'reading' => $reading, 'previous' => reading_now( $reading ) ) ),
		);
	}
	$created = array();
	$ids     = import_all( $plan['imports'], $created );
	if ( is_wp_error( $ids ) ) {
		return $ids;
	}
	$content = implode( "\n\n", array_map( static fn( array $one ): string => serialize_block( block_of( $one, $ids ) ), $plan['plans'] ) );
	$params  = array( 'title' => (string) $input['title'], 'content' => $content ) + ( null === $replaced || isset( $input['status'] ) ? array( 'status' => $status ) : array() );
	foreach ( array( 'slug', 'parent' ) as $key ) {
		if ( isset( $input[ $key ] ) ) {
			$params[ $key ] = $input[ $key ];
		}
	}
	if ( array() !== $plan['fields'] ) {
		$params['meta'] = with_ids( $plan['fields'], $ids );
	}
	$new_terms = array();
	$was       = array();
	try {
		$terms = create_terms( $plan['terms'], $new_terms );
		$ready = $terms;
		if ( null !== $replaced && ! is_wp_error( $terms ) ) {
			// Loading pictures takes time: someone may have saved or opened the page meanwhile, in another request.
			clean_post_cache( $replaced->ID );
			$ready = replaced_page( $input, $object );
			if ( ! is_wp_error( $ready ) ) {
				$ready = 0 === keep_revision( $ready ) ? too_few_revisions() : $ready;
				$was   = page_state( $replaced->ID );
			}
		}
	} catch ( \Throwable $error ) {
		$ready = stopped( $error );
	}
	if ( is_wp_error( $ready ) ) {
		return taken_back( array(), $ready, $created, $new_terms );
	}
	$params += $plan['params'] + $terms;
	$route  .= null === $replaced ? '' : '/' . $replaced->ID;
	// The page may exist when a later step of the save fails: only that one goes, with the pictures this call brought.
	$made    = 0;
	$sure    = false;
	$request = null;
	// Only the page this request created: a hook may save other pages through REST meanwhile.
	$note = static function ( \WP_Post $post, \WP_REST_Request $sent, bool $creating ) use ( &$made, &$sure, &$request ): void {
		if ( $creating && $sent === $request && ! $sure ) {
			$made = $post->ID;
			$sure = true;
		}
	};
	// That one comes after save_post, where a hook may throw: until then the first new page with this title and content is ours.
	$early = static function ( string $new, string $old, \WP_Post $post ) use ( &$made, $object, $params, $replaced ): void {
		if ( null === $replaced && 0 === $made && 'new' === $old && $post->post_type === $object->name && $post->post_title === $params['title'] && $post->post_content === $params['content'] ) {
			$made = $post->ID;
		}
	};
	add_action( 'rest_insert_' . $object->name, $note, 10, 3 );
	add_action( 'transition_post_status', $early, PHP_INT_MIN, 3 );
	$left = array();
	try {
		$data = without_content_kses( static function () use ( $route, $params, &$request ) {
			return dispatch( 'POST', $route, $params, $request );
		}, $content );
	} catch ( \Throwable $error ) {
		$data = stopped( $error );
		// A page may be there that we do not know, with the new pictures in it.
		$left = 0 === $made ? array( 'page' ) : array();
	} finally {
		remove_action( 'rest_insert_' . $object->name, $note, 10 );
		remove_action( 'transition_post_status', $early, PHP_INT_MIN );
	}
	if ( is_wp_error( $data ) ) {
		if ( $made > 0 ) {
			try {
				wp_delete_post( $made, true );
			} catch ( \Throwable ) {
				// Core clears its cache only after the hooks.
				wp_cache_delete( $made, 'posts' );
			}
			$left = null === get_post( $made ) ? array() : array( 'page' );
		}
		return taken_back( null === $replaced ? $left : put_back( $replaced->ID, $was ), $data, $created, $new_terms );
	}
	$id      = (int) $data['id'];
	$unsaved = fill_alts( $plan['imports'], $ids, $id );
	$skipped = \UnleashWP\Fields\skipped_meta( $request ) ?? array();
	// The page is saved: from here on a hook that throws is a problem of that step, and the ID still comes back.
	$step = static function ( string $part, callable $run, mixed $none ) use ( &$unsaved, $id ): mixed {
		try {
			return $run();
		} catch ( \Throwable ) {
			$unsaved = array_merge( $unsaved, \UnleashWP\Fields\content\with_file( 'post:' . $id, array( \UnleashWP\Fields\validate\problem( $part, 'not_finished', 'other code of the site stopped this step after the page was saved', 'do not build the page again; check this part' ) ) ) );
			return $none;
		}
	};
	$previous = $step( 'reading', static fn(): array => reading_now( $reading ), array() );
	foreach ( $reading as $which ) {
		$step(
			'reading',
			static function () use ( $which, $id ): void {
				update_option( 'show_on_front', 'page' );
				update_option( 'front_page' === $which ? 'page_on_front' : 'page_for_posts', $id );
			},
			null
		);
	}
	$version = $step( 'version', static fn(): string => page_version( get_post( $id ) ), '' );
	$set     = array();
	foreach ( array_keys( $plan['terms'] ) as $name ) {
		$set[ $name ] = $step( 'terms.' . $name, static fn(): array => array_map( 'intval', (array) wp_get_object_terms( $id, $name, array( 'fields' => 'ids' ) ) ), array() );
	}
	// What check-content would say about the page just saved, such as a picture without alt text.
	$found = $step( 'check', static fn(): array => \UnleashWP\Fields\content\posts( 0, 1, array( $id ) )['problems'], array() );
	return array(
		'dry_run'  => false,
		'post_id'  => $id,
		'version'  => $version,
		'status'   => (string) $data['status'],
		'link'     => (string) $data['link'],
		'written'  => array_map( 'strval', array_keys( array_diff_key( $plan['fields'], array_flip( $skipped ) ) ) ),
		'rejected' => skipped( $skipped, array() ),
		'pictures' => (object) $ids,
		'terms'    => (object) $set,
		'problems' => array_slice( array_merge( $unsaved, $found ), 0, LISTED ),
	) + ( array() === $reading ? array() : array( 'reading' => $reading, 'previous' => $previous ) );
}

// The delimiters as core's parser reads them, with where each stands, so one block can be changed and the rest left alone.
const BLOCK_DELIMITER = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

/** @return list<array{name:string,kind:string,start:int,end:int,name_end:int,attrs:array{0:int,1:int}|null}> */
function block_tokens( string $content ): array {
	preg_match_all( BLOCK_DELIMITER, $content, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL );
	$out = array();
	foreach ( $found as $t ) {
		$out[] = array(
			'name'     => ( isset( $t['namespace'][0] ) ? $t['namespace'][0] : 'core/' ) . $t['name'][0],
			'kind'     => isset( $t['closer'][0] ) ? 'close' : ( isset( $t['void'][0] ) ? 'void' : 'open' ),
			'start'    => $t[0][1],
			'end'      => $t[0][1] + strlen( $t[0][0] ),
			'name_end' => $t['name'][1] + strlen( $t['name'][0] ),
			'attrs'    => isset( $t['attrs'][0] ) ? array( $t['attrs'][1], strlen( rtrim( $t['attrs'][0] ) ) ) : null,
		);
	}
	return $out;
}

/** The same markup, whatever the editor's line breaks and entity spelling, and which folder a picture is in (its file name must match). */
function plain( string $markup ): string {
	return (string) preg_replace( '~ src="(?:[^"]*/)?([^"/]*)"~', ' src="$1"', str_replace( array( "\n", "\r", '&#038;', '&amp;' ), array( '', '', '&', '&' ), $markup ) );
}

/**
 * The values a static core block holds, read back from its markup, or null when that markup has something we cannot read.
 *
 * @param array<string,mixed> $block a parsed block
 * @return array<string,mixed>|null
 */
function read_static( string $name, array $block ): ?array {
	$html  = (string) $block['innerHTML'];
	$attrs = (array) $block['attrs'];
	$match = static fn( string $re ): ?array => 1 === preg_match( $re, $html, $m ) ? $m : null;
	switch ( $name ) {
		case 'core/paragraph':
			$m = $match( '~^\s*<p>(.*)</p>\s*$~s' );
			return null === $m ? null : array( 'content' => $m[1] );
		case 'core/heading':
			$m = $match( '~^\s*<h([1-6]) class="wp-block-heading">(.*)</h\1>\s*$~s' );
			return null === $m ? null : array( 'content' => $m[2], 'level' => (int) $m[1] );
		case 'core/list':
			$items = array();
			foreach ( (array) $block['innerBlocks'] as $kid ) {
				if ( 'core/list-item' !== $kid['blockName'] || array() !== $kid['innerBlocks'] || 1 !== preg_match( '~^\s*<li>(.*)</li>\s*$~s', (string) $kid['innerHTML'], $m ) ) {
					return null;
				}
				$items[] = $m[1];
			}
			return array( 'items' => $items, 'ordered' => ! empty( $attrs['ordered'] ) );
		case 'core/image':
			$m = $match( '~ alt="([^"]*)"~' );
			return null === $m || ! isset( $attrs['id'] ) ? null : array( 'id' => (int) $attrs['id'], 'size' => (string) ( $attrs['sizeSlug'] ?? 'large' ), 'alt' => html_entity_decode( $m[1], ENT_QUOTES ) );
		case 'core/block':
			return isset( $attrs['ref'] ) ? array( 'ref' => (int) $attrs['ref'] ) : null;
		case 'core/button':
			$m = $match( '~<a class="wp-block-button__link wp-element-button"(?: href="([^"]*)")?>(.*)</a>~s' );
			return null === $m ? null : array( 'text' => $m[2] ) + ( '' === ( $m[1] ?? '' ) ? array() : array( 'url' => html_entity_decode( $m[1], ENT_QUOTES ) ) );
	}
	return null;
}

/** @return array<string,mixed>|\WP_Error */
function set_block_values( $input = null ) {
	$input = input( $input );
	$over  = too_many( $input, 'values' );
	if ( null !== $over ) {
		return $over;
	}
	$post = get_post( post_id_of( $input ) );
	if ( null === $post ) {
		return missing_post();
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return new \WP_Error( 'rest_cannot_edit', __( 'You may not edit this post.', 'easy-fields' ), array( 'status' => 403 ) );
	}
	if ( 'revision' === $post->post_type ) {
		return refuse( 'not_editable', __( 'A revision or an autosave cannot be changed. Change the post itself.', 'easy-fields' ) );
	}
	require_once ABSPATH . 'wp-admin/includes/post.php';
	if ( wp_check_post_lock( $post->ID ) ) {
		return refuse( 'post_locked', __( 'Someone else has this post open in the editor. Try again when they are done.', 'easy-fields' ), 409 );
	}
	$name     = (string) ( $input['block'] ?? '' );
	$position = max( 1, (int) ( $input['position'] ?? 1 ) );
	$old      = (string) $post->post_content;
	$tokens   = block_tokens( $old );
	$at       = null;
	$seen     = 0;
	foreach ( $tokens as $i => $t ) {
		if ( 'close' !== $t['kind'] && $t['name'] === $name && ++$seen === $position ) {
			$at = $i;
			break;
		}
	}
	if ( null === $at ) {
		/* translators: 1: block name, 2: how many such blocks the content has */
		return refuse( 'no_block', sprintf( __( 'The content has no block %1$s at this position. It has %2$d of that name.', 'easy-fields' ), $name, $seen ), 404 );
	}
	$token = $tokens[ $at ];
	$end   = $token['end'];
	$depth = 'open' === $token['kind'] ? 1 : 0;
	for ( $j = $at + 1; $depth > 0 && isset( $tokens[ $j ] ); $j++ ) {
		$depth += 'open' === $tokens[ $j ]['kind'] ? 1 : ( 'close' === $tokens[ $j ]['kind'] ? -1 : 0 );
		$end    = $tokens[ $j ]['end'];
	}
	$span   = substr( $old, $token['start'], $end - $token['start'] );
	$block  = (array) ( parse_blocks( $span )[0] ?? array() );
	$values = input( $input['values'] ?? null );
	$sent   = array_keys( $values );
	// Attributes a binding fills: the page shows the field, so a value sent here (null too) would change nothing.
	$fixed  = array_map( 'strval', array_keys( (array) ( $block['attrs']['metadata']['bindings'] ?? array() ) ) );
	$static = static_blocks()[ $name ] ?? null;
	$clear  = array();
	$errors = array();
	$plan   = null;
	$spare  = array();
	$count  = 0;
	$lost   = __( 'This block has markup or settings that would be lost, such as an anchor, a link, a class or a caption. Change it in the editor.', 'easy-fields' );
	if ( null !== $static ) {
		// Rewritten only when its markup is exactly what we would write for the values it holds now.
		$have  = array() === $static['values'] ? null : read_static( $name, $block );
		$canon = null === $have ? null : plan_block( array( 'name' => $name, 'values' => $have ), 'block', $errors, $spare, 1, $count, null );
		$same  = null !== $canon && array() === $errors && plain( serialize_block( block_of( $canon, array() ) ) ) === plain( $span );
		if ( ! $same ) {
			$errors = array( problem_at( 'block', 'unsupported_block', array() !== $fixed ? __( 'This block is bound to a field. Change its binding in the editor.', 'easy-fields' ) : ( array() === $static['values'] ? __( 'This block has no values of its own. Its inner blocks are changed with build-page or in the editor.', 'easy-fields' ) : $lost ) ) );
		} elseif ( isset( $values['url'] ) && 'core/image' === $name ) {
			unset( $have['id'] );
		}
		$values += (array) $have;
	} else {
		$clear  = array_keys( array_filter( $values, 'is_null' ) );
		$values = array_filter( $values, static fn( $v ): bool => null !== $v );
		// Core's own settings (lock, metadata with its bindings) are no values, so null does not take them away either.
		// spacing is part of core's style attribute, so null would clear nothing.
		foreach ( array_intersect( $clear, array_merge( \UnleashWP\Fields\validate\CORE_ATTRIBUTES, array( 'spacing' ) ) ) as $key ) {
			$errors[] = problem_at( 'block.values.' . $key, 'unknown_field', __( 'This block has no such value.', 'easy-fields' ) );
		}
		foreach ( array_intersect( array_map( 'strval', $sent ), $fixed ) as $key ) {
			$errors[] = problem_at( 'block.values.' . $key, 'bound', __( 'This value is bound to a field. Leave it out.', 'easy-fields' ) );
		}
		if ( 'open' === $token['kind'] && '' !== trim( (string) $block['innerHTML'] ) ) {
			$errors[] = problem_at( 'block', 'unsupported_block', __( 'This block saves HTML of its own, which this call would not keep valid. Change it in the editor.', 'easy-fields' ) );
		}
	}
	$imports = array();
	$count   = 0;
	if ( array() === $errors ) {
		$plan = plan_block( array( 'name' => $name, 'values' => $values ), 'block', $errors, $imports, 1, $count, null );
	}
	// The block's alt text describes the picture it had: the library takes only one the caller sent.
	if ( ! in_array( 'alt', $sent, true ) ) {
		$imports = array_map( static fn( array $one ): array => array( 'alt' => '' ) + $one, $imports );
	}
	if ( array() !== $imports && ! current_user_can( 'upload_files' ) ) {
		return cannot_upload();
	}
	if ( array() !== $errors ) {
		return new \WP_Error( 'easy_fields_invalid_values', first_problem( __( 'Nothing was saved: a value is not valid. Fix it and send the call again.', 'easy-fields' ), $errors ), array( 'status' => 400, 'errors' => array_slice( $errors, 0, LISTED ) ) );
	}
	$reply = array(
		'post_id'  => (int) $post->ID,
		'block'    => $name,
		'position' => $position,
		'dry_run'  => is_dry_run( $input ),
		'changed'  => false,
		'written'  => array_map( 'strval', $sent ),
		'pictures' => (object) array(),
		'problems' => array(),
	);
	$ids     = array();
	$created = array();
	if ( ! $reply['dry_run'] ) {
		$ids = import_all( $imports, $created );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$reply['pictures'] = (object) $ids;
	}
	if ( null !== $static ) {
		$new = substr_replace( $old, serialize_block( block_of( (array) $plan, $ids ) ), $token['start'], $end - $token['start'] );
	} else {
		// Decoded as objects, so an empty {} in the comment stays {} and is not written back as [].
		$was   = null === $token['attrs'] ? null : json_decode( substr( $old, $token['attrs'][0], $token['attrs'][1] ) );
		$was   = is_object( $was ) ? (array) $was : array();
		// A cleared value leaves the copy too, or it would come back from there.
		if ( is_object( $was['metadata']->easyFields ?? null ) ) {
			foreach ( $clear as $key ) {
				unset( $was['metadata']->easyFields->$key );
			}
		}
		$new_attrs = (array) with_ids( (array) $plan['attrs'], $ids );
		if ( isset( $new_attrs['style']['spacing'] ) ) {
			$style = (array) ( $was['style'] ?? array() );
			// Only the sides sent change, like every other value.
			$new_attrs['style']['spacing'] = array_replace_recursive( (array) json_decode( (string) wp_json_encode( $style['spacing'] ?? array() ), true ), $new_attrs['style']['spacing'] );
			$new_attrs['style']           += $style;
		}
		// The editor keeps one of the two.
		foreach ( array( 'gradient' => 'backgroundColor', 'backgroundColor' => 'gradient' ) as $sent_one => $other ) {
			if ( isset( $new_attrs[ $sent_one ] ) ) {
				$clear[] = $other;
			}
		}
		$attrs = array_diff_key( array_replace( $was, $new_attrs ), array_flip( $clear ) );
		$json  = array() === $attrs ? '' : serialize_block_attributes( $attrs );
		if ( null !== $token['attrs'] ) {
			$from = $token['attrs'][0];
			while ( '' === $json && $from > $token['name_end'] && ctype_space( $old[ $from - 1 ] ) ) {
				--$from;
			}
			$new = substr_replace( $old, $json, $from, $token['attrs'][0] + $token['attrs'][1] - $from );
		} else {
			$new = substr_replace( $old, ' ' . $json, $token['name_end'], 0 );
		}
	}
	$reply['changed'] = $new !== $old;
	// Only sent keys change, so an old alt text stays next to another picture: the caller is told.
	if ( 'core/image' === $name && ! in_array( 'alt', $sent, true ) && '' !== trim( (string) ( $have['alt'] ?? '' ) ) ) {
		$picture = $plan['attrs']['id'] ?? 0;
		$picture = is_array( $picture ) ? ( $ids[ $picture['__import'] ] ?? imported_before( $picture['__import'] ) ) : (int) $picture;
		if ( (int) ( $block['attrs']['id'] ?? 0 ) !== $picture ) {
			$kept              = \UnleashWP\Fields\validate\problem( 'block.values.alt', 'alt_kept', 'block "core/image" (position ' . $position . ') shows another picture and keeps the alt text of the one before', 'send alt with the new picture' );
			$reply['problems'] = \UnleashWP\Fields\content\with_file( 'post:' . $post->ID, array( $kept ) );
		}
	}
	if ( $reply['dry_run'] || ! $reply['changed'] ) {
		drop_media( $created );
		return $reply;
	}
	$state = array();
	try {
		// Loading pictures takes time, and another request may have saved, opened or deleted the post meanwhile.
		clean_post_cache( $post->ID );
		$now     = get_post( $post->ID );
		$trashed = 'trash' === $now?->post_status && 'trash' !== $post->post_status;
		if ( $now?->post_content !== $old || $trashed || ! current_user_can( 'edit_post', $post->ID ) || wp_check_post_lock( $post->ID ) ) {
			drop_media( $created );
			return refuse( 'post_changed', __( 'Nothing was saved: someone changed, opened or deleted this post while the call ran. Read the post again before you repeat the call.', 'easy-fields' ), 409 );
		}
		$state = page_state( $post->ID );
		// Not REST: its block hooks may write the markup again, and the rest of the content must keep its bytes.
		$saved = without_content_kses( static fn() => wp_update_post( wp_slash( array( 'ID' => $post->ID, 'post_content' => $new ) ), true ), $new );
	} catch ( \Throwable $error ) {
		$saved = stopped( $error );
	}
	if ( is_wp_error( $saved ) ) {
		// A hook that throws does so after the row is written, so the post has to go back before its pictures go.
		return taken_back( array() === $state ? array() : put_back( $post->ID, $state ), $saved, $created );
	}
	$reply['problems'] = array_merge( $reply['problems'], fill_alts( $imports, $ids, $post->ID ) );
	return $reply;
}

function can_set_menu(): bool {
	return current_user_can( 'edit_theme_options' );
}

/**
 * One level of menu entries, checked: the link of each is a post of the site or a safe address.
 *
 * @param mixed                     $items
 * @param list<array<string,mixed>> $errors
 * @return list<array<string,mixed>>
 */
function check_menu_items( $items, string $path, int $depth, int &$count, array &$errors ): array {
	$out = array();
	if ( $depth > MENU_DEPTH || ! is_array( $items ) ) {
		$errors[] = problem_at( $path, 'too_large', __( 'Nest sub items at most 4 deep.', 'easy-fields' ) );
		return $out;
	}
	foreach ( $items as $i => $item ) {
		$item = $item instanceof \stdClass ? (array) $item : $item;
		$at   = $path . '[' . $i . ']';
		if ( ++$count > MENU_ITEMS || ! is_array( $item ) || ! is_string( $item['title'] ?? null ) || '' === trim( $item['title'] ) ) {
			$errors[] = problem_at( $at, 'invalid', __( 'Send at most 100 items in all, each with a title.', 'easy-fields' ) );
			continue;
		}
		$entry = array( 'title' => $item['title'] );
		$post  = isset( $item['post_id'] ) ? get_post( (int) $item['post_id'] ) : null;
		if ( isset( $item['post_id'] ) === isset( $item['url'] ) ) {
			$errors[] = problem_at( $at, 'invalid', __( 'Send either url or post_id.', 'easy-fields' ) );
		} elseif ( isset( $item['post_id'] ) ) {
			if ( null === $post || ! current_user_can( 'read_post', $post->ID ) || ! in_array( $post->post_type, get_post_types( array( 'public' => true ) ), true ) ) {
				$errors[] = problem_at( $at . '.post_id', 'invalid', __( 'There is no such post that you may link to.', 'easy-fields' ) );
			} else {
				$entry['post'] = $post;
			}
		} elseif ( ! is_string( $item['url'] ) || '' === $item['url'] || esc_url_raw( $item['url'] ) !== $item['url'] ) {
			$errors[] = problem_at( $at . '.url', 'invalid', __( 'This address is not valid. Use https://, a path such as /contact/, #anchor, mailto: or tel:.', 'easy-fields' ) );
		} else {
			$entry['url'] = $item['url'];
		}
		$entry['children'] = isset( $item['children'] ) ? check_menu_items( $item['children'], $at . '.children', $depth + 1, $count, $errors ) : array();
		$out[]             = $entry;
	}
	return $out;
}

/** The items as navigation blocks: a link, or a submenu that holds its links. */
function navigation_blocks( array $items ): array {
	$out = array();
	foreach ( $items as $item ) {
		$post  = $item['post'] ?? null;
		$attrs = array( 'label' => sanitize_text_field( $item['title'] ) ) + ( null === $post ? array( 'url' => $item['url'], 'kind' => 'custom' ) : array( 'type' => $post->post_type, 'id' => $post->ID, 'url' => get_permalink( $post ), 'kind' => 'post-type' ) );
		$kids  = navigation_blocks( $item['children'] );
		$out[] = array(
			'blockName'    => array() === $kids ? 'core/navigation-link' : 'core/navigation-submenu',
			'attrs'        => $attrs,
			'innerBlocks'  => $kids,
			'innerHTML'    => '',
			'innerContent' => array_fill( 0, count( $kids ), null ),
		);
	}
	return $out;
}

/**
 * The entries of a classic menu in order, each below its parent, written through core's menu item route.
 *
 * @param list<array<string,mixed>> $items
 * @param list<int>                 $made  the IDs written so far
 * @return true|\WP_Error
 */
function write_menu_items( array $items, int $menu, int $parent, int &$order, array &$made ) {
	foreach ( $items as $item ) {
		$post   = $item['post'] ?? null;
		$params = array( 'title' => $item['title'], 'menus' => $menu, 'parent' => $parent, 'menu_order' => ++$order, 'status' => 'publish' )
			+ ( null === $post ? array( 'type' => 'custom', 'url' => $item['url'] ) : array( 'type' => 'post_type', 'object' => $post->post_type, 'object_id' => $post->ID ) );
		$data   = dispatch( 'POST', '/wp/v2/menu-items', $params );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$made[] = (int) $data['id'];
		$done   = write_menu_items( $item['children'], $menu, (int) $data['id'], $order, $made );
		if ( is_wp_error( $done ) ) {
			return $done;
		}
	}
	return true;
}

/** @return array<string,mixed>|\WP_Error */
function set_menu( $input = null ) {
	$input = input( $input );
	if ( ! can_set_menu() ) {
		return refuse( 'menu_forbidden', __( 'You may not change menus.', 'easy-fields' ), 403 );
	}
	$name     = (string) ( $input['name'] ?? '' );
	$location = isset( $input['location'] ) ? (string) $input['location'] : '';
	$replace  = true === ( $input['replace'] ?? false );
	$errors   = array();
	$count    = 0;
	$items    = check_menu_items( $input['items'] ?? array(), 'items', 1, $count, $errors );
	$places   = get_registered_nav_menus();
	if ( '' !== $location && ! isset( $places[ $location ] ) ) {
		$errors[] = problem_at( 'location', 'invalid', __( 'The theme has no such menu location.', 'easy-fields' ), listed( array_keys( $places ) ) );
	}
	if ( array() !== $errors ) {
		return new \WP_Error( 'easy_fields_invalid_menu', __( 'Nothing was saved: a value is not valid. Fix it and send the call again.', 'easy-fields' ), array( 'status' => 400, 'errors' => array_slice( $errors, 0, LISTED ) ) );
	}
	$classic = '' !== $location || ! wp_is_block_theme();
	$menu    = $classic ? get_term_by( 'name', wp_slash( $name ), 'nav_menu' ) : ( get_posts( array( 'post_type' => 'wp_navigation', 'post_status' => 'any', 'title' => wp_slash( $name ), 'numberposts' => 1 ) )[0] ?? null );
	$exists  = $classic ? $menu instanceof \WP_Term : $menu instanceof \WP_Post;
	$holder  = '' === $location ? 0 : (int) ( get_nav_menu_locations()[ $location ] ?? 0 );
	if ( $exists && ! $replace ) {
		return refuse( 'menu_exists', __( 'A menu with this name already exists. Send replace to rebuild it, or choose another name.', 'easy-fields' ), 409 );
	}
	if ( $holder > 0 && ( ! $exists || $holder !== (int) $menu->term_id ) && ! $replace ) {
		return refuse( 'menu_location_taken', __( 'This location already shows another menu. Send replace to put this menu there, or choose another location.', 'easy-fields' ), 409 );
	}
	$reply = array(
		'dry_run'  => is_dry_run( $input ),
		'kind'     => $classic ? 'menu' : 'navigation',
		'name'     => $name,
		'location' => $location,
		'items'    => $count,
		'replaced' => $exists,
	);
	if ( $reply['dry_run'] ) {
		return $reply + array( 'would_write' => array_intersect_key( $reply, array_flip( array( 'kind', 'items', 'location' ) ) ) );
	}
	if ( ! $classic ) {
		$params = array( 'title' => $name, 'status' => 'publish', 'content' => implode( '', array_map( 'serialize_block', navigation_blocks( $items ) ) ) );
		$route  = '/wp/v2/navigation' . ( $exists ? '/' . $menu->ID : '' );
		$data   = without_content_kses( static fn() => dispatch( 'POST', $route, $params ), $params['content'] );
		return is_wp_error( $data ) ? $data : $reply + array( 'menu_id' => (int) $data['id'] );
	}
	$old  = array();
	$made = array();
	$id   = $exists ? (int) $menu->term_id : 0;
	if ( $exists ) {
		$old = wp_list_pluck( (array) wp_get_nav_menu_items( $id, array( 'post_status' => 'any' ) ), 'ID' );
	} else {
		$data = dispatch( 'POST', '/wp/v2/menus', array( 'name' => $name ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$id = (int) $data['id'];
	}
	// What this call wrote goes; a menu that was there before keeps its entries.
	$undo = static function () use ( &$made, $exists, $id ): void {
		foreach ( array_reverse( $made ) as $one ) {
			dispatch( 'DELETE', '/wp/v2/menu-items/' . $one, array( 'force' => true ) );
		}
		if ( ! $exists ) {
			dispatch( 'DELETE', '/wp/v2/menus/' . $id, array( 'force' => true ) );
		}
	};
	$order = 0;
	$done  = write_menu_items( $items, $id, 0, $order, $made );
	if ( ! is_wp_error( $done ) && '' !== $location ) {
		// The menu keeps the other locations it already had.
		$shown = array_keys( array_filter( get_nav_menu_locations(), static fn( $term ): bool => (int) $term === $id ) );
		$done  = dispatch( 'POST', '/wp/v2/menus/' . $id, array( 'locations' => array_values( array_unique( array_merge( array_intersect( $shown, array_keys( $places ) ), array( $location ) ) ) ) ) );
	}
	if ( is_wp_error( $done ) ) {
		$undo();
		return $done;
	}
	foreach ( $old as $one ) {
		dispatch( 'DELETE', '/wp/v2/menu-items/' . $one, array( 'force' => true ) );
	}
	return $reply + array( 'menu_id' => $id );
}
