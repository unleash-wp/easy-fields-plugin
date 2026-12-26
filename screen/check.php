<?php
// Checks and stores a group. The form does both over REST, so a mistake never costs what was typed.

declare(strict_types=1);

namespace EasyFields\Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/types.php';

const COPY        = 'easy_fields_copy';
const MAX_FIELDS  = 100;
const MAX_CHOICES = 200;

function allowed(): bool {
	return current_user_can( 'manage_options' );
}

function routes(): void {
	register_rest_route(
		'easy-fields/v1',
		'/groups/(?P<id>\d+)',
		array(
			'methods'             => 'POST',
			'callback'            => __NAMESPACE__ . '\\save',
			'permission_callback' => __NAMESPACE__ . '\\allowed',
		)
	);
}

/** @return array<string,mixed>|\WP_Error */
function save( \WP_REST_Request $request ): array|\WP_Error {
	// $request['id'] would prefer an id in the body.
	$id = (int) $request->get_url_params()['id'];
	return alone( static fn(): array|\WP_Error => save_sent( (array) $request->get_json_params(), $id ) );
}

/**
 * @param array<mixed> $sent
 * @return array<string,mixed>|\WP_Error
 */
function save_sent( array $sent, int $id ): array|\WP_Error {
	clean_post_cache( $id );
	$post = get_post( $id );
	if ( POST_TYPE !== $post?->post_type || 'trash' === $post->post_status ) {
		return new \WP_Error( 'easy_fields_no_group', __( 'This field group no longer exists.', 'easy-fields' ), array( 'status' => 404 ) );
	}
	$known = $sent['version'] ?? null;
	$sent  = with_stored( $sent, $id );
	$group = clean( $sent, $id );
	// The same group once more is no conflict: the answer to the first save may have got lost.
	if ( null !== $known && version( $id ) !== $known && ( is_wp_error( $group ) || version_of( text( $sent['title'] ), $group ) !== version( $id ) ) ) {
		return new \WP_Error( 'easy_fields_group_changed', __( 'This field group was changed somewhere else in the meantime, so your changes were not saved. Reload the page and make them again.', 'easy-fields' ), array( 'status' => 409 ) );
	}
	$saved = is_wp_error( $group ) ? $group : write( $id, text( $sent['title'] ), $group );
	return is_wp_error( $saved ) ? $saved : state( get_post( $saved ) );
}

/** Tells a group as it was opened from one that was saved since. */
function version( int $id ): string {
	return version_of( get_post( $id )->post_title, stored( $id ) );
}

/** @param array<string,mixed>|null $group */
function version_of( string $title, ?array $group ): string {
	// kses may have stored the title escaped.
	return md5( serialize( array( wp_specialchars_decode( $title, ENT_QUOTES ), $group ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- only compared, never read back.
}

/**
 * What a save does not name stays: keys of the group, of a field that exists, and of its settings.
 *
 * @param array<mixed>        $sent
 * @param array<string,mixed> $fresh what a field starts with that is not stored yet
 * @return array<mixed>
 */
function with_stored( array $sent, int $id, array $fresh = array() ): array {
	$now = stored( $id );
	if ( null !== $now ) {
		$sent += array( 'title' => get_post( $id )->post_title ) + $now;
	}
	$stored = array_column( $now['fields'] ?? array(), null, 'name' );
	foreach ( is_array( $sent['fields'] ?? null ) ? $sent['fields'] : array() as $at => $field ) {
		if ( ! is_array( $field ) ) {
			continue;
		}
		$from                  = stored_name( $field );
		$was                   = null === $from ? $fresh : $stored[ $from ] ?? $fresh;
		$sent['fields'][ $at ] = $field + $was;
		if ( is_array( $field['settings'] ?? null ) ) {
			$sent['fields'][ $at ]['settings'] = $field['settings'] + ( is_array( $was['settings'] ?? null ) ? $was['settings'] : array() );
		}
	}
	return $sent;
}

/**
 * The form says where a field comes from: a new one may carry the ID of one just removed.
 *
 * @param array<mixed> $field
 */
function stored_name( array $field ): ?string {
	$from = array_key_exists( 'saved', $field ) ? $field['from'] ?? null : $field['name'] ?? null;
	return is_string( $from ) ? $from : null;
}

/**
 * Stores what clean() returned. The form and the ability both save here.
 *
 * @param array<string,mixed> $group
 */
function write( int $id, string $title, array $group ): int|\WP_Error {
	$was   = $id > 0 ? get_post( $id )->post_title : '';
	$post  = wp_slash( array( 'post_type' => POST_TYPE, 'post_status' => 'publish', 'post_title' => $title, 'meta_input' => array( META => $group ) ) );
	$saved = $id > 0 ? wp_update_post( array( 'ID' => $id ) + $post, true ) : wp_insert_post( $post, true );
	// Core does not say when the database refused the meta.
	if ( is_wp_error( $saved ) || stored( $saved ) === $group ) {
		return $saved;
	}
	if ( 0 === $id ) {
		wp_delete_post( $saved, true );
	} elseif ( null === stored( $saved ) ) {
		// A new group stays a draft, or the list would show it empty.
		wp_update_post( wp_slash( array( 'ID' => $saved, 'post_status' => 'auto-draft', 'post_title' => $was ) ) );
	} else {
		// As above: with the new title the next try would find a group that somebody else changed.
		wp_update_post( wp_slash( array( 'ID' => $saved, 'post_title' => $was ) ) );
	}
	/* translators: %s: the name of what could not be stored */
	return new \WP_Error( 'easy_fields_not_stored', sprintf( __( 'WordPress could not store %s. Try again.', 'easy-fields' ), $title ), array( 'status' => 500 ) );
}

/** @return array<string,mixed> what the form knows about a group, when it opens and after each save */
function state( \WP_Post $post ): array {
	// Not from the post type: whoever signs in after init gets core's labels there.
	$labels = labels();
	$is_new = 'auto-draft' === $post->post_status;
	$group  = stored( $post->ID );
	$types  = field_types( $group );
	return array(
		'id'        => $post->ID,
		'title'     => $is_new ? $labels['add_new_item'] : $labels['edit_item'],
		'name'      => $is_new ? '' : typed_name( $post->ID ),
		'trash'     => $is_new ? null : html_entity_decode( (string) get_delete_post_link( $post->ID ) ),
		'duplicate' => copy_url( $post->ID ),
		'group'     => $group,
		'version'   => version( $post->ID ),
		// Only the fields with content; any other can take every type.
		'types'     => (object) array_filter( array_combine( array_keys( $types ), array_map( static fn( $name, string $type ): ?array => next_types( (string) $name, $type ), array_keys( $types ), $types ) ) ),
	);
}

/** Core's edit screen escapes the title of its post, and kses may have stored it escaped. */
function typed_name( int $id ): string {
	return wp_specialchars_decode( get_post( $id )->post_title, ENT_QUOTES );
}

function copy_url( int $id ): string {
	return add_query_arg( array( 'post_type' => POST_TYPE, COPY => $id ), admin_url( 'post-new.php' ) );
}

/** @return array<string,string> post types whose posts have the block editor and a page of their own, name => label */
function places(): array {
	$out = array();
	foreach ( get_post_types( array( 'show_ui' => true, 'show_in_rest' => true ), 'objects' ) as $type ) {
		if ( is_post_type_viewable( $type ) && post_type_supports( $type->name, 'editor' ) ) {
			$out[ $type->name ] = $type->labels->name;
		}
	}
	return $out;
}

/** $field: the position of the field the message is about; $part: the control of the form that has to change. */
function refuse( string $message, ?int $field = null, ?string $part = null ): \WP_Error {
	return new \WP_Error(
		'easy_fields_group_refused',
		$message,
		array(
			'status'   => 400,
			'field'    => $field,
			'problems' => array( array( 'field' => $field, 'part' => $part, 'message' => $message ) ),
		)
	);
}

/**
 * All of them at once, so nobody has to save again for each. `field` is that of the first.
 *
 * @param non-empty-list<\WP_Error> $errors
 */
function together( array $errors ): \WP_Error {
	$all  = array_merge( ...array_map( static fn( \WP_Error $error ): array => $error->get_error_data()['problems'], $errors ) );
	$text = static function ( array $one ): string {
		/* translators: 1: the place of a field in its group, 2: what is wrong with it */
		return null === $one['field'] ? $one['message'] : sprintf( __( 'Field %1$d: %2$s', 'easy-fields' ), $one['field'] + 1, $one['message'] );
	};
	$data = array( 'problems' => $all ) + $errors[0]->get_error_data();
	return new \WP_Error( $errors[0]->get_error_code(), implode( ' ', array_map( $text, $all ) ), $data );
}

/** One line as it was typed; every output escapes it. sanitize_text_field() would turn "< 50" into "&lt; 50", in a choice even the stored value. */
function text( mixed $value ): string {
	return is_string( $value ) ? trim( mb_substr( (string) preg_replace( '#[\x00-\x1F\x7F]+#', ' ', wp_check_invalid_utf8( $value ) ), 0, 500 ) ) : '';
}

/**
 * @param array<mixed> $sent title, post_types, position, fields, from the form also copy_of, the group a new one is a copy of
 * @return array<string,mixed>|\WP_Error the group as it is stored, without its title
 */
function clean( array $sent, int $id ): array|\WP_Error {
	$errors = array();
	if ( '' === text( $sent['title'] ?? null ) ) {
		$errors[] = refuse( __( 'Add a name.', 'easy-fields' ), null, 'title' );
	}
	$before = stored( $id );
	$known = array_keys( places() );
	// A place whose plugin is off stays, so saving meanwhile does not lose it.
	$known = array_merge( $known, $before['post_types'] ?? array() );
	$types = is_array( $sent['post_types'] ?? null ) ? array_values( array_unique( array_filter( $sent['post_types'], static fn( $type ): bool => in_array( $type, $known, true ) ) ) ) : array();
	$list = is_array( $sent['fields'] ?? null ) ? array_values( $sent['fields'] ) : array();
	if ( array() === $list ) {
		$errors[] = refuse( __( 'Add at least one field.', 'easy-fields' ) );
	}
	if ( count( $list ) > MAX_FIELDS ) {
		/* translators: %d: the highest number of fields */
		return refuse( sprintf( __( 'A field group holds up to %d fields.', 'easy-fields' ), MAX_FIELDS ) );
	}
	$saved   = field_types( $before );
	$copies  = array_filter( $list, static fn( mixed $one ): bool => is_array( $one ) && is_string( $one['name'] ?? null ) && is_string( $one['from'] ?? null ) );
	$froms   = array_column( $copies, 'name', 'from' );
	// A copy takes over what the form does not show, from the field it was made of.
	$source  = $before ?? ( is_int( $sent['copy_of'] ?? null ) ? stored( $sent['copy_of'] ) : null );
	$stored  = array_column( null === $before ? renamed( $source['fields'] ?? array(), $froms ) : $before['fields'], null, 'name' );
	// A copy keeps a type its plugin took away, as the field it was made of does.
	foreach ( $copies as $one ) {
		$type   = $stored[ $one['from'] ]['type'] ?? null;
		$saved += null !== $type && $type === ( $one['type'] ?? null ) ? array( $one['name'] => $type ) : array();
	}
	$offered = type_labels();
	$seen    = seen_types( $types );
	$fields  = array();
	foreach ( $list as $at => $one ) {
		$field = clean_field( is_array( $one ) ? $one : array(), $at, $saved, $offered, $seen );
		if ( is_wp_error( $field ) ) {
			$errors[] = $field;
			continue;
		}
		if ( isset( $fields[ key( $field['name'] ) ] ) ) {
			/* translators: %s: the field's name */
			$errors[] = refuse( sprintf( __( 'Two fields are named "%s". Rename one.', 'easy-fields' ), $field['name'] ), $at, 'name' );
			continue;
		}
		$from  = stored_name( $one );
		$field = with_settings( $field, $one['settings'] ?? null, null === $from ? null : $stored[ $from ]['settings'] ?? null, $at, array_column( $list, 'name' ), $types );
		if ( is_wp_error( $field ) ) {
			$errors[] = $field;
			continue;
		}
		$fields[ key( $field['name'] ) ] = $field;
	}
	// Last, as in the form: the first mistake gets the focus.
	if ( array() === $types ) {
		$errors[] = refuse( __( 'Choose where the fields appear.', 'easy-fields' ), null, 'post_types' );
	}
	if ( array() !== $errors ) {
		return together( $errors );
	}
	$group = array(
		'post_types' => $types,
		'position'   => position( $sent ),
		'fields'     => array_values( $fields ),
	);
	if ( true === ( $sent['off'] ?? false ) ) {
		$group['off'] = true;
	}
	return check_names( $group, $id ) ?? check_leftovers( $group, $list, $before ) ?? checked( $group );
}

/**
 * The group that passed the checks last in this request, so its write is told from one past the form.
 *
 * @param array<string,mixed>|null $group
 * @return array<string,mixed>|null
 */
function checked( ?array $group = null ): ?array {
	static $last = null;
	$last = $group ?? $last;
	return $last;
}

/**
 * Those in the Trash too: restored, a group could make values public that another one keeps back.
 *
 * @return list<array{bool,?array<string,mixed>}> whether it is in the Trash, and the group
 */
function other_groups( int $id ): array {
	$posts = get_posts( array( 'post_type' => POST_TYPE, 'post_status' => array( 'any', 'trash' ), 'numberposts' => -1 ) );
	return array_map( static fn( \WP_Post $post ): array => array( 'trash' === $post->post_status, $id === $post->ID ? null : stored( $post->ID ) ), $posts );
}

/**
 * A group written past the form cannot open content that is already there, nor a name another group keeps internal: such
 * a field turns internal, and the screen shows that.
 *
 * @param array<string,mixed> $group
 * @return array<string,mixed>
 */
function keep_internal( array $group, int $id ): array {
	$before = groups()[ $id ] ?? null;
	$names  = static fn( ?array $from, bool $open ): array => array_column( array_filter( $from['fields'] ?? array(), static fn( $field ): bool => is_array( $field ) && is_string( $field['name'] ?? null ) && $open === ( true === ( $field['public'] ?? false ) ) ), 'name', 'name' );
	$open   = $names( $before, true );
	$types  = array_values( array_filter( $group['post_types'], 'is_string' ) );
	$taken  = array();
	$twins  = array_change_key_case( $names( $group, false ) );
	foreach ( other_groups( $id ) as list( , $other ) ) {
		if ( null !== $other && array() !== array_intersect( $types, array_filter( $other['post_types'], 'is_string' ) ) ) {
			$taken += array_change_key_case( $names( $other, false ) );
		}
	}
	foreach ( $group['fields'] as $at => $field ) {
		$name = is_array( $field ) && is_string( $field['name'] ?? null ) ? $field['name'] : '';
		if ( '' === $name || true !== ( $field['public'] ?? false ) ) {
			continue;
		}
		$was = isset( $open[ $name ] );
		if ( isset( $twins[ key( $name ) ] ) || ( ! $was && isset( $taken[ key( $name ) ] ) ) || has_content( $name, $was ? array_values( array_diff( $types, $before['post_types'] ) ) : $types ) ) {
			$group['fields'][ $at ]['public'] = false;
		}
	}
	return $group;
}

/**
 * @param array<mixed>         $one
 * @param array<string,string> $saved   name => type of the fields already stored
 * @param array<string,string> $offered type name => label
 * @param array<string,list<string>> $seen key() of the name => its types where the group appears, also of fields that were removed
 * @return array<string,mixed>|\WP_Error
 */
function clean_field( array $one, int $at, array $saved, array $offered, array $seen ): array|\WP_Error {
	$label = text( $one['label'] ?? null );
	$errors = array();
	if ( '' === $label ) {
		$errors[] = refuse( __( 'Add a label.', 'easy-fields' ), $at, 'label' );
		$label    = __( 'New field', 'easy-fields' );
	}
	$name = is_string( $one['name'] ?? null ) ? $one['name'] : '';
	if ( '' === $name ) {
		$errors[] = refuse( __( 'Add a field ID.', 'easy-fields' ), $at, 'name' );
	} elseif ( ! \UnleashWP\Fields\valid_meta_key( $name ) ) {
		/* translators: %s: the field's label */
		$errors[] = refuse( sprintf( __( 'Field ID of "%s": start with a letter, then only a to z, 0 to 9, _ and -.', 'easy-fields' ), $label ), $at, 'name' );
	}
	$type = $one['type'] ?? null;
	// A type its plugin or a filter took away stays on the field that has it.
	if ( ! is_string( $type ) || ( ( $saved[ $name ] ?? null ) !== $type && ! isset( $offered[ $type ] ) ) ) {
		/* translators: %s: the field's label */
		return together( array( ...$errors, refuse( sprintf( __( 'Choose a type for "%s".', 'easy-fields' ), $label ), $at, 'type' ) ) );
	}
	foreach ( array_unique( array( $saved[ $name ] ?? $type, ...( $seen[ key( $name ) ] ?? array() ) ) ) as $was ) {
		if ( $was !== $type && ! in_array( $type, next_types( $name, $was ) ?? array( $type ), true ) ) {
			/* translators: %s: the field's label */
			$errors[] = refuse( sprintf( __( '"%s" has content that does not fit this type. Add a new field.', 'easy-fields' ), $label ), $at, 'type' );
			break;
		}
	}
	$field = array(
		'name'     => $name,
		'type'     => $type,
		'label'    => $label,
		'help'     => text( $one['help'] ?? null ),
		'required' => 'true_false' !== $type && true === ( $one['required'] ?? false ),
		'public'   => in_array( $type, public_types(), true ) && true === ( $one['public'] ?? false ),
	);
	if ( in_array( $type, CHOICE_TYPES, true ) ) {
		$choices = array_values( array_unique( array_filter( array_map( __NAMESPACE__ . '\\text', is_array( $one['choices'] ?? null ) ? $one['choices'] : array() ), 'strlen' ) ) );
		if ( count( $choices ) > MAX_CHOICES ) {
			/* translators: 1: the field's label, 2: the highest number of choices */
			$errors[] = refuse( sprintf( __( '"%1$s" holds up to %2$d choices.', 'easy-fields' ), $label, MAX_CHOICES ), $at, 'choices' );
		}
		if ( array() === $choices ) {
			/* translators: %s: the field's label */
			$errors[] = refuse( sprintf( __( 'Add a choice to "%s".', 'easy-fields' ), $label ), $at, 'choices' );
		}
		$values = array_count_values( array_map( static fn( string $line ): string => choice( $line )['value'], $choices ) );
		if ( array() !== $values && max( $values ) > 1 ) {
			/* translators: %s: the stored value of a choice */
			$errors[] = refuse( sprintf( __( 'Two choices have the value "%s", so change one of them.', 'easy-fields' ), array_search( max( $values ), $values, true ) ), $at, 'choices' );
		}
		$field['choices'] = $choices;
	}
	if ( true === ( $one['off'] ?? false ) ) {
		$field['off'] = true;
	}
	return array() === $errors ? $field : together( $errors );
}

/**
 * A setting the form does not offer now, as what adds it is off, keeps its stored value.
 *
 * @param array<string,mixed> $field
 * @param list<mixed>         $names Of all fields of the group.
 * @param list<string>        $post_types
 * @return array<string,mixed>|\WP_Error
 */
function with_settings( array $field, mixed $sent, mixed $stored, int $at, array $names, array $post_types ): array|\WP_Error {
	$stored  = is_array( $stored ) ? $stored : array();
	$all     = settings();
	$offered = array_filter( $all, static fn( array $one ): bool => false !== ( $one['offered'] ?? true ) );
	$kept    = array_diff_key( $stored, $offered );
	// One that was not sent is checked too, as a type can need it.
	$checked = check_settings( $field, array_intersect_key( is_array( $sent ) ? $sent : $stored, $offered ) + $kept + array_fill_keys( array_keys( $offered ), null ), compact( 'names', 'stored', 'post_types' ) );
	$errors  = array();
	foreach ( array_intersect_key( $checked['errors'], $offered ) as $id => $error ) {
		$errors[] = refuse( $error->get_error_message(), $at, SETTING . $id );
	}
	if ( array() !== $errors ) {
		return together( $errors );
	}
	$settings = $checked['settings'] + array_diff_key( $kept, $all ) + array_intersect_key( $kept, $checked['errors'] );
	return array() === $settings ? $field : $field + array( 'settings' => $settings );
}

/**
 * A field that was removed left its values behind.
 *
 * @param list<string> $post_types
 * @return array<string,list<string>> key() of the name => types, one per place
 */
function seen_types( array $post_types ): array {
	$out  = array();
	$seen = get_option( SEEN );
	foreach ( is_array( $seen ) ? $seen : array() as $key => $type ) {
		$place = explode( ' ', (string) $key, 2 );
		if ( isset( $place[1] ) && in_array( $place[0], $post_types, true ) && is_string( $type ) ) {
			$out[ key( $place[1] ) ][] = $type;
		}
	}
	return $out;
}

/**
 * The types a stored field can still take. Another type would clean its values differently and lose parts of them; only a
 * text area keeps all of a text. Revisions count: restored, they bring their values back.
 *
 * @return list<string>|null null for any
 */
function next_types( string $name, string $type ): ?array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed lookup across all posts, which no core function does; a cached answer could let a value slip through
	$used = null !== $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value NOT IN ( '', 'a:0:{}' ) LIMIT 1", $name ) );
	if ( ! $used ) {
		return null;
	}
	return 'string' === $type ? array( 'string', 'textarea' ) : array( $type );
}

/**
 * Values an earlier field left behind may be internal, and nothing on the screen shows that they are there. So only a
 * field that was there before can be opened to visitors while it has content.
 *
 * @param array<string,mixed>      $group
 * @param list<mixed>              $sent   The fields as sent; the form marks a new one with `saved` false.
 * @param array<string,mixed>|null $before
 */
function check_leftovers( array $group, array $sent, ?array $before ): ?\WP_Error {
	$saved = array_column( $before['fields'] ?? array(), null, 'name' );
	foreach ( $group['fields'] as $at => $field ) {
		$old  = $saved[ $field['name'] ] ?? null;
		$same = null !== $old && ( true === ( $old['public'] ?? false ) || false !== ( $sent[ $at ]['saved'] ?? true ) );
		$new  = $same ? array_diff( $group['post_types'], $before['post_types'] ) : $group['post_types'];
		if ( $field['public'] && has_content( $field['name'], array_values( $new ) ) ) {
			/* translators: %s: the field's name */
			return refuse( sprintf( __( '"%s" already has content that visitors could then see. Turn on "Internal" or choose another ID.', 'easy-fields' ), $field['name'] ), $at, 'name' );
		}
		// Saving would write over what is stored as "notes", while "Notes" never reads it.
		foreach ( null === $old ? $group['post_types'] : array_diff( $group['post_types'], $before['post_types'] ) as $post_type ) {
			if ( has_content( $field['name'], array( $post_type ), true ) ) {
				return refuse( name_used( $field['name'], $post_type ), $at, 'name' );
			}
		}
	}
	return null;
}

/**
 * Revisions count: restored, they bring their values back.
 *
 * @param list<string> $post_types
 * @param bool         $recased only content whose key differs from the name in capitals
 */
function has_content( string $name, array $post_types, bool $recased = false ): bool {
	global $wpdb;
	if ( array() === $post_types ) {
		return false;
	}
	$in = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- as in next_types(); $in holds only placeholders
	return null !== $wpdb->get_var( $wpdb->prepare( "SELECT m.meta_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id LEFT JOIN {$wpdb->posts} r ON p.post_type = 'revision' AND r.ID = p.post_parent WHERE m.meta_key = %s AND m.meta_value NOT IN ( '', 'a:0:{}' ) AND COALESCE( r.post_type, p.post_type ) IN ( {$in} ) AND ( 0 = %d OR HEX( m.meta_key ) <> HEX( %s ) ) LIMIT 1", $name, ...array( ...$post_types, (int) $recased, $name ) ) );
}

function name_used( string $name, string $post_type ): string {
	/* translators: 1: the field's name, 2: a post type such as Posts */
	return sprintf( __( '"%1$s" is already used in %2$s. Choose another ID.', 'easy-fields' ), $name, places()[ $post_type ] ?? $post_type );
}

/**
 * A name is a post meta key, so it can be used once per place.
 *
 * @param array<string,mixed> $group
 */
function check_names( array $group, int $id ): ?\WP_Error {
	$registered = \UnleashWP\Fields\post_groups();
	$others     = other_groups( $id );
	// One with rows keeps them under names of its own, such as faq_0_title, in this group too.
	$full = static fn( array $one ): array => \UnleashWP\Fields\field_attributes( definitions( $one ) )['fields'];
	$mine = array_map( '\\UnleashWP\\Fields\\composite', $full( $group ) );
	foreach ( $group['post_types'] as $post_type ) {
		$taken   = array();
		$trashed = array();
		foreach ( $registered[ $post_type ] ?? array() as $name => $other ) {
			$taken += group_name( $id ) === $name ? array() : $other['fields'];
		}
		foreach ( $others as list( $in_trash, $other ) ) {
			$theirs   = null !== $other && in_array( $post_type, $other['post_types'], true ) ? $full( $other ) + definitions( $other ) : array();
			$taken   += $theirs;
			$trashed += $in_trash ? $theirs : array();
		}
		$holds   = array_map( '\\UnleashWP\\Fields\\composite', $taken );
		$foreign = array_filter( array_keys( get_registered_meta_keys( 'post', $post_type ) + get_registered_meta_keys( 'post' ) ), static fn( $key ): bool => \UnleashWP\Fields\foreign_meta( $post_type, (string) $key ) );
		$taken   = array_change_key_case( $taken + array_flip( $foreign ) );
		$trashed = array_change_key_case( $trashed );
		foreach ( $group['fields'] as $at => $field ) {
			$name = $field['name'];
			if ( isset( $trashed[ key( $name ) ] ) ) {
				/* translators: %s: the field's name */
				return refuse( sprintf( __( 'A field group in the Trash uses "%s". Restore it or choose another ID.', 'easy-fields' ), $name ), $at, 'name' );
			}
			$rest = $holds + array_diff_key( $mine, array( $name => 1 ) );
			$own  = $mine[ $name ] ?? null;
			if ( isset( $taken[ key( $name ) ] ) || null !== ( \UnleashWP\Fields\key_clash( $name, $own, $rest ) ?? \UnleashWP\Fields\key_clash( key( $name ), $own, array_change_key_case( $rest ) ) ) ) {
				return refuse( name_used( $name, $post_type ), $at, 'name' );
			}
		}
	}
	return null;
}

/**
 * A group to start a new one from. Its fields need IDs of their own: a name is a post meta key.
 *
 * @return array<string,mixed>|null
 */
function copied( int $id ): ?array {
	$group = POST_TYPE === get_post_type( $id ) ? stored( $id ) : null;
	if ( null === $group ) {
		return null;
	}
	// The form leaves out a place whose plugin is off, too.
	$group['post_types'] = array_values( array_intersect( $group['post_types'], array_keys( places() ) ) );
	$names               = array_column( $group['fields'], 'name' );
	$map                 = array();
	foreach ( $group['fields'] as $at => $field ) {
		// Code can claim every such name. The old one stays then, and Save says so.
		for ( $n = 2; $n < 100; $n++ ) {
			$name = substr( $field['name'], 0, 60 ) . '_' . $n;
			$one  = array( 'post_types' => $group['post_types'], 'fields' => array( array( 'name' => $name ) + $field ) );
			if ( ! in_array( $name, $names, true ) && null === check_names( $one, 0 ) && ! has_content( $name, $group['post_types'] ) ) {
				$names[]                        = $name;
				$group['fields'][ $at ]['name'] = $name;
				$map[ $field['name'] ]          = $name;
				break;
			}
		}
	}
	$group['fields'] = renamed( $group['fields'], $map );
	return $group;
}

/**
 * The settings of a copy name the fields of the copy, not those of the group it was made of.
 *
 * @param list<array<string,mixed>> $fields
 * @param array<mixed>              $map old name => new one
 * @return list<array<string,mixed>>
 */
function renamed( array $fields, array $map ): array {
	foreach ( settings() as $id => $one ) {
		foreach ( isset( $one['renamed'] ) ? $fields : array() as $at => $field ) {
			if ( isset( $field['settings'][ $id ] ) ) {
				$fields[ $at ]['settings'][ $id ] = $one['renamed']( $field['settings'][ $id ], $map );
			}
		}
	}
	return $fields;
}
