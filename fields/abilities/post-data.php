<?php
// What build-page sets beside title and blocks, each with the right the editor asks for it.

declare(strict_types=1);

namespace EasyFields\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TERMS_MAX = 50;

/** @return array<string,array<string,mixed>> the input keys of build-page */
function post_data_input(): array {
	return array(
		'featured_image' => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'The ID of a picture in the library. Needs the right to upload, and a post type with a featured image.', 'easy-fields' ),
		),
		'terms'          => array(
			'type'                 => 'object',
			'additionalProperties' => array( 'type' => 'array', 'maxItems' => TERMS_MAX, 'items' => array( 'type' => array( 'integer', 'string' ) ) ),
			'description'          => __( 'Under each name in post_types[].taxonomies of describe-site, a list of term names or IDs. A missing name is created when you may create terms.', 'easy-fields' ),
		),
		'excerpt'        => array( 'type' => 'string', 'maxLength' => 2000 ),
		'date'           => array(
			'type'        => 'string',
			'maxLength'   => 19,
			'description' => __( 'The publish date on the clock of the site, as YYYY-MM-DD HH:MM:SS. Needs the right to publish; a later date schedules the post.', 'easy-fields' ),
		),
		'menu_order'     => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 100000 ),
		'template'       => array(
			'type'        => 'string',
			'maxLength'   => 200,
			'description' => __( 'A template of the theme for this post type, as describe-site names them.', 'easy-fields' ),
		),
	);
}

/** @return array<string,object> the term kinds of the type the user may assign in the editor */
function assignable_taxonomies( string $post_type ): array {
	return array_filter(
		get_object_taxonomies( $post_type, 'objects' ),
		static fn( $tax ): bool => $tax->show_in_rest && current_user_can( $tax->cap->assign_terms )
	);
}

/** @return list<string> template slugs the theme offers for the type */
function theme_templates( string $post_type ): array {
	return array_map( 'strval', array_keys( wp_get_theme()->get_page_templates( null, $post_type ) ) );
}

function full_date( string $date ): ?string {
	$date = str_replace( 'T', ' ', $date );
	$read = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $date, wp_timezone() );
	return false !== $read && $read->format( 'Y-m-d H:i:s' ) === $date ? $date : null;
}

/**
 * @param list<array<string,mixed>> $errors
 * @return array{assign:list<array{id:int,name:string}>,create:list<string>}
 */
function plan_terms( object $tax, array $wanted, array &$errors ): array {
	$out = array( 'assign' => array(), 'create' => array() );
	// The rule of core's terms route: a tag anyone may assign may add, a category needs the right to edit terms.
	$may = current_user_can( $tax->hierarchical ? $tax->cap->edit_terms : $tax->cap->assign_terms );
	foreach ( $wanted as $i => $one ) {
		$at    = 'terms.' . $tax->name . '[' . $i . ']';
		$found = array();
		if ( is_int( $one ) ) {
			$term  = get_term( $one, $tax->name );
			$found = $term instanceof \WP_Term ? array( $term ) : array();
		} elseif ( is_string( $one ) && '' !== trim( sanitize_text_field( $one ) ) ) {
			// Core reads names slashed.
			$found = (array) get_terms( array( 'taxonomy' => $tax->name, 'name' => wp_slash( trim( $one ) ), 'hide_empty' => false ) );
		}
		if ( count( $found ) > 1 ) {
			$errors[] = problem_at( $at, 'invalid', __( 'Several terms have this name. Send the ID.', 'easy-fields' ), listed( wp_list_pluck( $found, 'term_id' ) ) );
		} elseif ( array() !== $found ) {
			if ( current_user_can( 'assign_term', $found[0]->term_id ) ) {
				$out['assign'][] = array( 'id' => $found[0]->term_id, 'name' => $found[0]->name );
			} else {
				$errors[] = problem_at( $at, 'invalid', __( 'You may not assign this term.', 'easy-fields' ) );
			}
		} elseif ( ! is_string( $one ) || '' === trim( sanitize_text_field( $one ) ) ) {
			$errors[] = problem_at( $at, 'invalid', __( 'There is no such term. Send a name or the ID of a term of this kind.', 'easy-fields' ) );
		} elseif ( ! $may ) {
			$errors[] = problem_at( $at, 'invalid', __( 'There is no term with this name, and you may not create one. Use one that exists.', 'easy-fields' ) );
		} else {
			$name = trim( $one );
			// WordPress runs without mbstring and brings no stand-in for this one.
			$out['create'][ function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name ) ] = $name;
		}
	}
	$out['create'] = array_values( $out['create'] );
	return $out;
}

/**
 * @param list<array<string,mixed>> $errors
 * @return array{params:array<string,mixed>,terms:array<string,array<string,mixed>>} params as the posts route takes them
 */
function plan_post_data( array $input, \WP_Post_Type $object, array &$errors ): array {
	$type   = $object->name;
	$params = array();
	$none   = __( 'This post type has no such setting.', 'easy-fields' );
	if ( isset( $input['featured_image'] ) ) {
		$id = (int) $input['featured_image'];
		if ( ! post_type_supports( $type, 'thumbnail' ) || ! current_theme_supports( 'post-thumbnails', $type ) ) {
			$errors[] = problem_at( 'featured_image', 'invalid', $none );
		} elseif ( ! current_user_can( 'upload_files' ) || ! wp_attachment_is_image( $id ) || ! current_user_can( 'read_post', $id ) ) {
			// One sentence for every reason, so nothing is learnt about another's file.
			$errors[] = problem_at( 'featured_image', 'invalid', __( 'This ID is not a picture in the library that you may use.', 'easy-fields' ) );
		} else {
			$params['featured_media'] = $id;
		}
	}
	foreach ( array( 'excerpt' => 'excerpt', 'menu_order' => 'page-attributes' ) as $key => $support ) {
		if ( ! isset( $input[ $key ] ) ) {
			continue;
		}
		if ( post_type_supports( $type, $support ) ) {
			$params[ $key ] = 'excerpt' === $key ? (string) $input[ $key ] : (int) $input[ $key ];
		} else {
			$errors[] = problem_at( $key, 'invalid', $none );
		}
	}
	if ( isset( $input['date'] ) ) {
		$date = full_date( (string) $input['date'] );
		if ( ! current_user_can( $object->cap->publish_posts ) ) {
			$errors[] = problem_at( 'date', 'invalid', __( 'You may not set the date. It needs the right to publish.', 'easy-fields' ) );
		} elseif ( null === $date ) {
			$errors[] = problem_at( 'date', 'invalid', __( 'Send the date as YYYY-MM-DD HH:MM:SS, such as 2027-03-01 09:30:00.', 'easy-fields' ) );
		} else {
			$params['date'] = $date;
		}
	}
	if ( isset( $input['template'] ) ) {
		$offered = theme_templates( $type );
		if ( in_array( $input['template'], $offered, true ) ) {
			$params['template'] = $input['template'];
		} else {
			$errors[] = problem_at( 'template', 'invalid', __( 'The theme has no such template for this post type.', 'easy-fields' ), listed( $offered ) );
		}
	}
	$terms      = array();
	$sent       = input( $input['terms'] ?? null );
	$assignable = array() === $sent ? array() : assignable_taxonomies( $type );
	foreach ( $sent as $name => $wanted ) {
		if ( ! isset( $assignable[ $name ] ) || ! is_array( $wanted ) || count( $wanted ) > TERMS_MAX ) {
			$errors[] = problem_at( 'terms.' . $name, 'invalid', __( 'Send a list of at most 50 terms under a name this post type has and you may assign.', 'easy-fields' ), listed( array_keys( $assignable ) ) );
		} else {
			$terms[ $name ] = plan_terms( $assignable[ $name ], array_values( $wanted ), $errors );
		}
	}
	return array( 'params' => $params, 'terms' => $terms );
}

/**
 * Creates the missing terms and gives the posts route its list per name. After a failure the caller takes back what was made.
 *
 * @param array<string,array<string,mixed>> $terms
 * @param list<array{0:int,1:string}>       $made  term ID and kind of each term this call created
 * @return array<string,list<int>>|\WP_Error rest_base => term IDs
 */
function create_terms( array $terms, array &$made ) {
	$params = array();
	foreach ( $terms as $name => $plan ) {
		$tax = get_taxonomy( $name );
		$base     = $tax->rest_base ? $tax->rest_base : $name;
		$ids      = array_column( $plan['assign'], 'id' );
		foreach ( $plan['create'] as $new ) {
			// Noted as it is stored: a later hook may throw. Only the first is ours, hooks may add terms too.
			$at   = count( $made );
			$note = static function ( int $id, int $row, string $kind ) use ( &$made, $at, $name ): void {
				if ( $kind === $name && ! isset( $made[ $at ] ) ) {
					$made[ $at ] = array( $id, $name );
				}
			};
			add_action( 'create_term', $note, PHP_INT_MIN, 3 );
			try {
				$data = dispatch( 'POST', '/' . ( $tax->rest_namespace ? $tax->rest_namespace : 'wp/v2' ) . '/' . $base, array( 'name' => $new ) );
			} finally {
				remove_action( 'create_term', $note, PHP_INT_MIN );
			}
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$ids[] = (int) $data['id'];
		}
		$params[ $base ] = array_values( array_unique( $ids ) );
	}
	return $params;
}

/** @param list<array{0:int,1:string}> $made */
function drop_terms( array $made ): void {
	foreach ( $made as $one ) {
		try {
			wp_delete_term( $one[0], $one[1] );
		} catch ( \Throwable ) {
			continue;
		}
	}
}
