<?php
// Abilities for the field groups made in the admin, so an assistant can do what the form does, under the same checks.

declare(strict_types=1);

namespace EasyFields\Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function register_abilities(): void {
	if ( ! shown() || ! \EasyFields\Abilities\api_supported() ) {
		return;
	}
	require_once __DIR__ . '/check.php';
	$id    = array( 'type' => 'integer', 'minimum' => 1, 'description' => __( 'The ID of the field group, from list-field-groups.', 'easy-fields' ) );
	$list  = static fn( array $items, string $text ): array => array( 'type' => 'array', 'items' => $items, 'description' => $text );
	$group = array(
		'title'      => array( 'type' => 'string', 'description' => __( 'The name of the field group.', 'easy-fields' ) ),
		'post_types' => $list( array( 'type' => 'string' ), __( 'Post types whose posts get the fields.', 'easy-fields' ) ),
		'position'   => array( 'type' => 'string', 'enum' => POSITIONS, 'description' => __( 'In the sidebar, below the content, or in a window the sidebar opens.', 'easy-fields' ) ),
		'off'        => array( 'type' => 'boolean', 'description' => __( 'True hides the whole group in the editor only. Its values stay, and the site shows them as before.', 'easy-fields' ) ),
		'fields'     => $list(
			array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'name' ),
				'properties'           => array(
					'name'     => array( 'type' => 'string', 'description' => __( 'The field ID, which is the post meta key. A new ID makes a new field, so keep it for a field that exists.', 'easy-fields' ) ),
					'label'    => array( 'type' => 'string' ),
					'type'     => array( 'type' => 'string', 'description' => __( 'A field type from list-field-groups. It can change only while the field has no content, or from string to textarea.', 'easy-fields' ) ),
					'help'     => array( 'type' => 'string', 'description' => __( 'Shown below the field.', 'easy-fields' ) ),
					'required' => array( 'type' => 'boolean' ),
					'public'   => array( 'type' => 'boolean', 'description' => __( 'True lets blocks show the value, and anyone can read it; a new text field starts with it. It is not on a page by itself: a block or the theme has to show it. Set it to false for internal notes.', 'easy-fields' ) ),
					'choices'  => $list( array( 'type' => 'string' ), __( 'The choices of select, radio, button_group and checkbox. "red : Dark red" stores red and shows Dark red; "Red" does both.', 'easy-fields' ) ),
					'off'      => array( 'type' => 'boolean', 'description' => __( 'True hides the field in the editor only. Its value stays, and the site shows it as before.', 'easy-fields' ) ),
				),
			),
			__( 'All fields in their order. A field you leave out is removed from the group; its values stay in the database. For a field that exists, the name and what changes are enough; a new one needs label and type.', 'easy-fields' )
		),
	);
	if ( array() !== settings() ) {
		$group['fields']['items']['properties']['settings'] = array( 'type' => 'object', 'description' => __( 'More options of the field. The settings in the answer of list-field-groups name them all with the field types that take them. What you leave out stays as it is; null removes it.', 'easy-fields' ) );
	}
	$one   = array( 'type' => 'object', 'properties' => array( 'id' => $id ) + $group );
	$named = array( 'type' => 'object', 'additionalProperties' => array( 'type' => 'string' ) );
	$add   = static function ( string $name, callable $run, string $label, string $text, array $input, array $output, array $flags ): void {
		$args = \EasyFields\Abilities\args( $label, $text, $input, array( 'properties' => $output ), '', '', $flags );
		$args['execute_callback']    = \EasyFields\Abilities\guarded( $run );
		$args['permission_callback'] = \EasyFields\Abilities\guarded( allowed( ... ) );
		wp_register_ability( \EasyFields\Abilities\CATEGORY . '/' . $name, $args );
	};
	$add(
		'list-field-groups',
		list_field_groups( ... ),
		__( 'List field groups', 'easy-fields' ),
		__( 'The field groups made in the admin with all their fields, and the field types and post types a group can use. Groups from the theme or a plugin are not in the list. Call it before save-field-group.', 'easy-fields' ),
		array( 'properties' => array( 'id' => $id, 'status' => array( 'type' => 'string', 'enum' => array( 'publish', 'trash' ), 'default' => 'publish', 'description' => __( 'Use trash for the groups in the Trash.', 'easy-fields' ) ) ) ),
		array(
			'groups'      => $list( $one, __( 'The field groups.', 'easy-fields' ) ),
			'field_types' => $named,
			'post_types'  => $named,
			'settings'    => array( 'type' => 'object', 'additionalProperties' => array( 'type' => 'object' ), 'description' => __( 'The settings a field can have, by their ID: the field types that take it, its label and, for a list, the keys of a row. A field in such a row has its settings beside its other keys.', 'easy-fields' ) ),
		),
		array( true, false, true )
	);
	$add(
		'save-field-group',
		save_field_group( ... ),
		__( 'Save a field group', 'easy-fields' ),
		__( 'Makes a field group, or changes one when you send its id. What you leave out stays as it is; fields replaces the whole list. The same checks as in the form apply.', 'easy-fields' ),
		array(
			'properties' => array( 'id' => $id ) + $group + array( 'dry_run' => array( 'type' => 'boolean', 'default' => false, 'description' => __( 'Check only and save nothing.', 'easy-fields' ) ) ),
			// Never empty: a call without any key would come in as null.
			'minProperties' => 1,
		),
		array( 'group' => $one, 'saved' => array( 'type' => 'boolean' ), 'ignored' => $list( array( 'type' => 'string' ), __( 'What you sent and the group did not take, such as "price.settings.minimum": the field type does not have it, or it is not available on this site.', 'easy-fields' ) ) ),
		array( false, true, false )
	);
	$add(
		'trash-field-group',
		trash_field_group( ... ),
		__( 'Move a field group to the Trash', 'easy-fields' ),
		__( 'Moves a field group to the Trash. The values of its fields stay, and restore-field-group brings it back.', 'easy-fields' ),
		array( 'properties' => array( 'id' => $id ), 'required' => array( 'id' ) ),
		array( 'trashed' => array( 'type' => 'boolean' ) ),
		array( false, true, true )
	);
	$add(
		'restore-field-group',
		restore_field_group( ... ),
		__( 'Restore a field group from the Trash', 'easy-fields' ),
		__( 'Takes a field group out of the Trash with all its fields. What it shows on the site is there again. Get the ID from list-field-groups with the status trash.', 'easy-fields' ),
		array( 'properties' => array( 'id' => $id ), 'required' => array( 'id' ) ),
		array( 'group' => $one, 'restored' => array( 'type' => 'boolean' ) ),
		array( false, false, true )
	);
}
add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register_abilities' );

/** @return array<string,mixed> */
function described( int $id ): array {
	$known           = static fn( array $from, array $keys ): array => array_intersect_key( $from, array_flip( $keys ) ) + array( 'off' => false );
	$group           = $known( stored( $id ), array( 'post_types', 'position', 'off', 'fields' ) );
	$keys            = array( 'name', 'label', 'type', 'help', 'required', 'public', 'choices', 'off', ...( array() === settings() ? array() : array( 'settings' ) ) );
	$group['fields'] = array_map( static fn( array $field ): array => $known( $field, $keys ), array_values( array_filter( $group['fields'], 'is_array' ) ) );
	return array( 'id' => $id, 'title' => get_post( $id )->post_title ) + $group;
}

function no_group(): \WP_Error {
	return new \WP_Error( 'easy_fields_no_group', __( 'There is no field group with this ID. Get the IDs with list-field-groups.', 'easy-fields' ), array( 'status' => 404 ) );
}

function is_group( int $id, string $status = 'publish' ): bool {
	return POST_TYPE === get_post_type( $id ) && $status === get_post_status( $id ) && null !== stored( $id );
}

/** @return array<string,mixed>|\WP_Error */
function list_field_groups( mixed $input = null ): array|\WP_Error {
	$id     = (int) ( $input['id'] ?? 0 );
	$status = $input['status'] ?? 'publish';
	if ( $id > 0 && ! is_group( $id, $status ) ) {
		return no_group();
	}
	$ids = $id > 0 ? array( $id ) : array_filter( get_posts( array( 'post_type' => POST_TYPE, 'post_status' => $status, 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC', 'fields' => 'ids' ) ), static fn( int $one ): bool => is_group( $one, $status ) );
	return array(
		'groups'      => array_map( __NAMESPACE__ . '\\described', array_values( $ids ) ),
		'field_types' => (object) type_labels(),
		'post_types'  => (object) places(),
		'settings'    => (object) array_map( __NAMESPACE__ . '\\described_setting', array_filter( settings(), static fn( array $one ): bool => false !== ( $one['offered'] ?? true ) ) ),
	);
}

/**
 * @param array<string,mixed> $one
 * @return array<string,mixed>
 */
function described_setting( array $one ): array {
	$field = $one['field']();
	$keys  = is_callable( $one['keys'] ?? null ) ? $one['keys']() : array();
	return array( 'types' => $one['types'] ) + array_intersect_key( $field, array( 'label' => 1, 'help' => 1 ) ) + ( array() === $keys ? array() : array( 'keys' => $keys ) );
}

/**
 * What a call sent for the fields and they did not take, by its place.
 *
 * @param list<array<string,mixed>> $sent
 * @param list<array<string,mixed>> $fields as they are now
 * @return list<string>
 */
function ignored( array $sent, array $fields ): array {
	$closed = array_filter( settings(), static fn( array $one ): bool => false === ( $one['offered'] ?? true ) );
	foreach ( $sent as $at => $field ) {
		$now = $fields[ $at ]['settings'] ?? array();
		foreach ( array_intersect_key( is_array( $field['settings'] ?? null ) ? $field['settings'] : array(), $closed, $now ) as $id => $value ) {
			// Loose, as JSON may bring the keys in another order.
			if ( $value != $now[ $id ] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
				unset( $now[ $id ] );
			}
		}
		$fields[ $at ]['settings'] = $now;
	}
	return missing( $sent, $fields );
}

/**
 * @param array<mixed> $sent
 * @param array<mixed> $got
 * @return list<string>
 */
function missing( array $sent, array $got, string $path = '' ): array {
	$out = array();
	foreach ( $sent as $key => $value ) {
		// Empty asks for nothing.
		if ( in_array( $value, array( null, '', false, array() ), true ) ) {
			continue;
		}
		$at = $path . ( is_array( $value ) && is_string( $value['name'] ?? null ) ? $value['name'] : $key );
		// A yes the type cannot have is stored as a no.
		if ( ! array_key_exists( $key, $got ) || ( true === $value && false === $got[ $key ] ) ) {
			$out[] = $at;
		} elseif ( is_array( $value ) && is_array( $got[ $key ] ) ) {
			array_push( $out, ...missing( $value, $got[ $key ], $at . '.' ) );
		}
	}
	return $out;
}

/** @return array<string,mixed>|\WP_Error */
function save_field_group( mixed $input = null ): array|\WP_Error {
	return alone( static fn(): array|\WP_Error => save_input( (array) $input ) );
}

/**
 * @param array<string,mixed> $input
 * @return array<string,mixed>|\WP_Error
 */
function save_input( array $input ): array|\WP_Error {
	$id = (int) ( $input['id'] ?? 0 );
	if ( $id > 0 ) {
		clean_post_cache( $id );
		if ( ! is_group( $id ) ) {
			return no_group();
		}
	}
	// A new field starts as in the form.
	$sent  = with_stored( array_intersect_key( $input, array_flip( array( 'title', 'post_types', 'position', 'off', 'fields' ) ) ), $id, array( 'public' => true ) );
	$title = text( $sent['title'] ?? null );
	$group = clean( $sent, $id );
	if ( is_wp_error( $group ) ) {
		return $group;
	}
	$places  = array_filter( is_array( $input['post_types'] ?? null ) ? $input['post_types'] : array(), 'is_string' );
	$ignored = array( ...array_map( static fn( string $name ): string => 'post_types.' . $name, array_values( array_diff( $places, $group['post_types'] ) ) ), ...ignored( array_values( $input['fields'] ?? array() ), $group['fields'] ) );
	if ( true === ( $input['dry_run'] ?? false ) ) {
		return array( 'group' => ( $id > 0 ? array( 'id' => $id ) : array() ) + array( 'title' => $title ) + $group, 'saved' => false, 'ignored' => $ignored );
	}
	$saved = write( $id, $title, $group );
	return is_wp_error( $saved ) ? $saved : array( 'group' => described( $saved ), 'saved' => true, 'ignored' => $ignored );
}

/** @return array{trashed:bool}|\WP_Error */
function trash_field_group( mixed $input = null ): array|\WP_Error {
	return alone( static fn(): array|\WP_Error => trash_now( (int) ( $input['id'] ?? 0 ) ) );
}

/** @return array{trashed:bool}|\WP_Error */
function trash_now( int $id ): array|\WP_Error {
	// Another request may have saved it while this one waited.
	clean_post_cache( $id );
	if ( ! is_group( $id ) ) {
		return no_group();
	}
	// Where the Trash is off, core would delete the group for good.
	if ( ! EMPTY_TRASH_DAYS ) {
		return new \WP_Error( 'easy_fields_no_trash', __( 'The Trash is off on this site, so the field group would be gone for good. Delete it in the admin.', 'easy-fields' ), array( 'status' => 409 ) );
	}
	return array( 'trashed' => (bool) wp_trash_post( $id ) );
}

/** @return array<string,mixed>|\WP_Error */
function restore_field_group( mixed $input = null ): array|\WP_Error {
	return alone( static fn(): array|\WP_Error => restore_now( (int) ( $input['id'] ?? 0 ) ) );
}

/** @return array<string,mixed>|\WP_Error */
function restore_now( int $id ): array|\WP_Error {
	clean_post_cache( $id );
	if ( ! is_group( $id, 'trash' ) ) {
		return new \WP_Error( 'easy_fields_no_group', __( 'There is no field group with this ID in the Trash. Get the IDs from list-field-groups with the status trash.', 'easy-fields' ), array( 'status' => 404 ) );
	}
	$restored = (bool) wp_untrash_post( $id );
	return array( 'group' => described( $id ), 'restored' => $restored );
}
