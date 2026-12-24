<?php
// A page built anew under its own ID: only what was read may be overwritten, and the old one stays a revision.

declare(strict_types=1);

namespace EasyFields\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Changes with every save and with whatever a rebuild would overwrite. */
function page_version( object $post ): string {
	return md5( implode( "\0", array( $post->post_modified_gmt, $post->post_title, $post->post_excerpt, $post->post_content ) ) );
}

/** @return array<string,int> block name => how often the content holds it */
function blocks_in( string $content ): array {
	$out  = array();
	$walk = static function ( array $blocks ) use ( &$walk, &$out ): void {
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? ( '' === trim( (string) $block['innerHTML'] ) ? null : 'core/freeform' );
			if ( null !== $name ) {
				$out[ $name ] = ( $out[ $name ] ?? 0 ) + 1;
			}
			$walk( $block['innerBlocks'] );
		}
	};
	$walk( parse_blocks( $content ) );
	return $out;
}

/** @return \WP_Post|\WP_Error the page a call wants to build anew, checked, or why not */
function replaced_page( array $input, \WP_Post_Type $object ) {
	$post = get_post( (int) $input['replace'] );
	if ( null === $post ) {
		return missing_post();
	}
	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return new \WP_Error( 'rest_cannot_edit', __( 'You may not edit this post.', 'easy-fields' ), array( 'status' => 403 ) );
	}
	if ( $post->post_type !== $object->name || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
		return refuse( 'replace_type', __( 'Send the post_type of the page you replace. One in the trash cannot be replaced.', 'easy-fields' ) );
	}
	if ( isset( $input['slug'] ) || isset( $input['parent'] ) ) {
		return refuse( 'replace_keeps', __( 'A replaced page keeps its address: leave slug and parent out.', 'easy-fields' ) );
	}
	if ( ! is_array( $input['blocks'] ?? null ) || array() === $input['blocks'] ) {
		return refuse( 'replace_empty', __( 'Send the blocks the page has afterwards; replace takes all old ones away.', 'easy-fields' ) );
	}
	// The new revision pushes the oldest out, and core counts autosaves in without ever deleting one.
	$keep = wp_revisions_to_keep( $post );
	if ( $keep >= 0 && $keep <= 1 + count( array_filter( wp_get_post_revisions( $post->ID ), 'wp_is_post_autosave' ) ) ) {
		return too_few_revisions();
	}
	require_once ABSPATH . 'wp-admin/includes/post.php';
	if ( wp_check_post_lock( $post->ID ) ) {
		return refuse( 'post_locked', __( 'Someone else has this post open in the editor. Try again when they are done.', 'easy-fields' ), 409 );
	}
	$version = (string) ( $input['version'] ?? '' );
	if ( $version !== page_version( $post ) && ( '' !== $version || ! is_dry_run( $input ) ) ) {
		return refuse( 'page_changed', __( 'Send the version of the page as you read it, from preview-page or a dry run. It differs when the page was changed since.', 'easy-fields' ), 409 );
	}
	return $post;
}

function too_few_revisions(): \WP_Error {
	return refuse( 'no_revisions', __( 'This page keeps too few revisions, so the old one would be lost. Change single blocks instead.', 'easy-fields' ) );
}

/** The revision that holds the page as it is now, or 0. */
function keep_revision( \WP_Post $post ): int {
	wp_save_post_revision( $post->ID );
	$latest = array_values( array_filter( wp_get_post_revisions( $post->ID ), static fn( \WP_Post $one ): bool => ! wp_is_post_autosave( $one ) ) )[0] ?? null;
	// As core compares: it makes no revision when only white space changed.
	$same = static fn( string $key ): bool => normalize_whitespace( $latest->$key ) === normalize_whitespace( $post->$key );
	return null !== $latest && $same( 'post_content' ) && $same( 'post_title' ) ? (int) $latest->ID : 0;
}

/** @return array<string,array<string,mixed>> with every meta key, as hooks write beside the fields sent; the lock is somebody else's */
function page_state( int $id ): array {
	clean_post_cache( $id );
	$post = get_post( $id );
	if ( null === $post ) {
		return array();
	}
	$terms = array();
	foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $name => $tax ) {
		$terms[ $name ] = wp_get_object_terms( $id, $name, array( 'fields' => 'ids', 'orderby' => $tax->sort ? 'term_order' : 'name' ) );
	}
	return array(
		'row'   => array_diff_key( get_object_vars( $post ), array_flip( array( 'ID', 'filter', 'comment_count' ) ) ),
		'terms' => $terms,
		'meta'  => array_diff_key( (array) get_post_meta( $id ), array( '_edit_lock' => 1 ) ),
	);
}

/** @return array<string,list<string>> */
function changed_parts( array $was, array $now ): array {
	$out = array();
	foreach ( $was as $part => $held ) {
		foreach ( array_keys( $held + ( $now[ $part ] ?? array() ) ) as $key ) {
			if ( ( $held[ $key ] ?? null ) !== ( $now[ $part ][ $key ] ?? null ) ) {
				$out[ $part ][] = (string) $key;
			}
		}
	}
	return $out;
}

/**
 * @param array<string,array<string,mixed>> $was from page_state()
 * @return list<string> what did not go back, such as post_status, terms.category or meta.mood
 */
function put_back( int $id, array $was ): array {
	// A hook that throws in one part does not keep the others from going back.
	$try = static function ( callable $step ): void {
		try {
			$step();
		} catch ( \Throwable ) {
			return;
		}
	};
	// Unreadable counts as all changed.
	$now = static function () use ( $id ): ?array {
		try {
			return page_state( $id );
		} catch ( \Throwable ) {
			return null;
		}
	};
	if ( isset( changed_parts( $was, $now() ?? array() )['row'] ) ) {
		// Last word on the row: core would set a new change date, and turn a missed schedule into a publish.
		$row = static fn( array $data, array $sent ): array => $id === (int) ( $sent['ID'] ?? 0 ) ? array_intersect_key( wp_slash( $was['row'] ), $data ) + $data : $data;
		add_filter( 'wp_insert_post_data', $row, PHP_INT_MAX, 2 );
		$try( static fn() => wp_update_post( array( 'ID' => $id ) ) );
		remove_filter( 'wp_insert_post_data', $row, PHP_INT_MAX );
	}
	if ( null === get_post( $id ) ) {
		return array( 'page' );
	}
	// Read again: saving the row gives default terms and old dates of its own.
	$changed = changed_parts( $was, $now() ?? array() );
	foreach ( $changed['terms'] ?? array() as $name ) {
		$try( static fn() => wp_set_object_terms( $id, $was['terms'][ $name ], $name ) );
	}
	foreach ( $changed['meta'] ?? array() as $key ) {
		$try( static fn() => put_back_meta( $id, $key, $was['meta'][ $key ] ?? array() ) );
	}
	$last = $now();
	if ( null === $last ) {
		return array( 'page' );
	}
	$left = changed_parts( $was, $last );
	$name = static fn( string $part ): array => array_map( static fn( string $key ): string => $part . '.' . $key, $left[ $part ] ?? array() );
	return array_merge( $left['row'] ?? array(), $name( 'terms' ), $name( 'meta' ) );
}

/**
 * The end of a call that failed: its new pictures and terms go, and what did not go back is named.
 *
 * @param list<string>                $left      from put_back()
 * @param list<int>                   $created   pictures of this call
 * @param list<array{0:int,1:string}> $new_terms
 */
function taken_back( array $left, \WP_Error $failed, array $created, array $new_terms = array() ): \WP_Error {
	if ( array() === $left ) {
		// Only after put_back(): a page that loses its last category with a deleted term gets the default one.
		drop_terms( $new_terms );
		drop_media( $created );
		return $failed;
	}
	// The page may still show the new pictures and terms, so they stay.
	/* translators: %s: names of the parts, comma separated */
	$message = sprintf( __( 'The save failed, and this could not be taken back: %s. Check the page before you send the call again.', 'easy-fields' ), implode( ', ', listed( $left ) ) );
	$cause   = $failed->get_error_data()['cause'] ?? $failed->get_error_message();
	return new \WP_Error( 'easy_fields_not_restored', $message, array( 'status' => 500, 'not_restored' => $left, 'pictures' => $created, 'terms' => array_column( $new_terms, 0 ), 'cause' => scrub( $cause ) ) );
}

/** @param list<string> $rows as the database holds them */
function put_back_meta( int $id, string $key, array $rows ): void {
	global $wpdb;
	try {
		delete_post_meta( $id, $key );
	} catch ( \Throwable ) {
		// The rows are gone by then, or the check below finds them.
	}
	// A hook kept the row: a second one beside it helps nobody.
	if ( isset( get_post_meta( $id )[ $key ] ) ) {
		return;
	}
	foreach ( $rows as $raw ) {
		// Past core's API, which would clean old data by today's rules and change what it cannot unserialize.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => $key, 'meta_value' => $raw ) );
	}
	wp_cache_delete( $id, 'post_meta' );
}
