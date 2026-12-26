<?php
// Field groups on a post type: post meta, plus the editor sidebar fields through core's Entity Fields API from 7.2.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Core's registry stores the shared library's slug as the origin, not one plugin's.
const ENTITY_ORIGIN = 'unleashwp-fields';

const ENTITY_MODULE = 'unleashwp-fields-entity';

const DATAVIEWS_TYPES = array(
	'string'  => 'text',
	'integer' => 'integer',
	'number'  => 'number',
	'boolean' => 'boolean',
);

const SCALARS = array( 'string', 'number', 'integer', 'boolean' );

// A sanitize that threw returns this, so the meta filters keep the stored value.
const KEEP_STORED = "\0unleashwp-fields-keep\0";

/**
 * @param array{name:string,title:string,fields:array<string,array<string,mixed>>,layout?:array<mixed>,style?:string,position?:string|null}|null $group
 * @return array<string,array<string,array{title:string,fields:array<string,array<string,mixed>>,layout:array<mixed>,style:string,position:string|null}>>
 */
function post_groups( ?string $post_type = null, ?array $group = null, bool $reset = false, ?string $drop = null ): array {
	static $groups = array();
	if ( $reset ) {
		$groups = array();
	}
	if ( null !== $post_type && null !== $drop ) {
		foreach ( array_keys( $groups[ $post_type ] ?? array() ) as $name ) {
			unset( $groups[ $post_type ][ $name ]['fields'][ $drop ] );
		}
	}
	if ( null !== $post_type && null !== $group ) {
		$groups[ $post_type ][ $group['name'] ] = array(
			'title'  => $group['title'],
			'fields' => $group['fields'],
			'layout' => $group['layout'] ?? array(),
			'style'  => $group['style'] ?? 'plain',
			'position' => $group['position'] ?? null,
		);
	}
	return $groups;
}

// Keys already handed to core as "post_type key". The rest waits for init.
/** @return array<string,true> */
function registered_meta( ?string $id = null, bool $reset = false ): array {
	static $done = array();
	if ( $reset ) {
		$done = array();
	}
	if ( null !== $id ) {
		$done[ $id ] = true;
	}
	return $done;
}

/** @param list<array{path:string,code:string,message:string,hint:string}|string> $problems */
function report_group( string $post_type, string $key, array $problems ): void {
	if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! function_exists( '_doing_it_wrong' ) ) {
		return;
	}
	$said = array_map( static fn( $one ): string => is_array( $one ) ? validate\text( $one ) : (string) $one, $problems );
	try {
		_doing_it_wrong(
			'easy_fields_register_group',
			esc_html( sprintf( 'Easy Fields: post type "%1$s", field "%2$s": %3$s.', $post_type, $key, implode( '; ', array_unique( $said ) ) ) ),
			''
		);
	} catch ( \Throwable $error ) {
		return;
	}
}

/** @return array<string,list<string>> */
function refused_fields( ?string $post_type = null, ?string $key = null, bool $reset = false ): array {
	static $refused = array();
	if ( $reset ) {
		$refused = array();
	}
	if ( null !== $post_type && null !== $key && ! in_array( $key, $refused[ $post_type ] ?? array(), true ) ) {
		$refused[ $post_type ][] = $key;
	}
	return $refused;
}

// Core's DataForm reads "meta.<key>" as a path, so no dots.
function valid_meta_key( string $key ): bool {
	return 1 === preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $key );
}

/**
 * @param array<string,array<string,mixed>> $fields
 * @param array{title?:string,name?:string,style?:string,position?:string} $args
 * @return list<string>
 */
function register_group( string $post_type, array $fields, array $args = array() ): array {
	if ( 1 !== preg_match( '/^[a-z0-9_-]{1,20}$/D', $post_type ) ) {
		report_group( $post_type, '', array( validate\problem( '', 'bad_post_type', 'the post type must be a post type name', 'use the name it was registered with, such as "post" or "page"' ) ) );
		return array();
	}
	$built  = field_attributes( $fields );
	$fields = $built['fields'];
	foreach ( $built['issues'] as $key => $problems ) {
		if ( ! kept_field( $fields[ $key ] ?? null ) ) {
			report_group( $post_type, (string) $key, $problems );
		}
	}
	$taken = array();
	foreach ( post_groups()[ $post_type ] ?? array() as $group ) {
		$taken += $group['fields'];
	}
	$holds    = array_map( __NAMESPACE__ . '\\composite', $taken );
	$accepted = array();
	foreach ( $fields as $key => $field ) {
		$key      = (string) $key;
		$problems = array();
		$clash    = is_array( $field ) ? key_clash( $key, composite( $field ), $holds ) : null;
		if ( ! valid_meta_key( $key ) ) {
			$problems[] = validate\problem( '', 'bad_name', 'the key must start with a letter and hold only letters, digits, "_" and "-"', 'rename the field' );
		} elseif ( isset( $taken[ $key ] ) || isset( $accepted[ $key ] ) ) {
			$problems[] = validate\problem( '', 'name_taken', 'registered twice for this post type; the first registration stays', 'give the field another name' );
		} elseif ( foreign_meta( $post_type, $key ) ) {
			$problems[] = validate\problem( '', 'name_taken', 'already registered as post meta by someone else; theirs stays', 'give the field another name' );
		} elseif ( null !== $clash ) {
			$problems[] = validate\problem( '', 'name_taken', 'its meta key meets the stored keys of "' . $clash . '" (or its own meet that field); the first registration stays', 'give the field another name' );
			refused_fields( $post_type, $key );
		}
		if ( ! kept_field( $field ) && ( ! is_array( $field ) || ! in_array( $field['type'] ?? null, ATTRIBUTE_TYPES, true ) ) ) {
			$problems[] = validate\problem( 'type', 'unknown_type', 'needs "type" => one of "' . implode( '", "', ATTRIBUTE_TYPES ) . '"', 'use a field type, or one of these' );
		}
		if ( array() !== $problems ) {
			report_group( $post_type, $key, $problems );
			continue;
		}
		$accepted[ $key ] = $field;
		$holds[ $key ]    = composite( $field );
	}
	if ( array() === $accepted ) {
		return array();
	}
	foreach ( conditions_issues( $accepted ) as $entry ) {
		report_group( $post_type, $entry['key'], validate\with_outcome( $entry['problems'], 'the field shows always' ) );
	}
	$name  = is_string( $args['name'] ?? null ) && valid_name( $args['name'] ) ? $args['name'] : 'group-' . ( count( post_groups()[ $post_type ] ?? array() ) + 1 );
	$style = $args['style'] ?? 'plain';
	if ( ! in_array( $style, GROUP_STYLES, true ) ) {
		report_group( $post_type, '', array( validate\problem( 'style', 'bad_style', '"style" must be "' . implode( '", "', array_slice( GROUP_STYLES, 0, -1 ) ) . '" or "' . GROUP_STYLES[ count( GROUP_STYLES ) - 1 ] . '"', 'the group shows plain' ) ) );
		$style = 'plain';
	}
	$position = $args['position'] ?? null;
	if ( null !== $position && ! in_array( $position, GROUP_POSITIONS, true ) ) {
		report_group( $post_type, '', array( validate\problem( 'position', 'bad_position', '"position" must be "sidebar", "main" or "modal"', 'the group goes where its post type puts it' ) ) );
		$position = null;
	}
	post_groups(
		$post_type,
		array(
			'name'     => $name,
			'title'    => is_string( $args['title'] ?? null ) ? $args['title'] : '',
			'fields'   => $accepted,
			'layout'   => $built['sections'],
			'style'    => $style,
			'position' => $position,
		)
	);
	// Core checks revisions support against the post type, so the meta waits for init.
	if ( function_exists( 'did_action' ) && did_action( 'init' ) && ! doing_action( 'init' ) ) {
		register_group_meta();
		if ( 'rows' === $style ) {
			form_hook( $post_type );
		}
	}
	return array_keys( $accepted );
}

const GROUP_STYLES = array( 'plain', 'panel', 'rows' );

const GROUP_POSITIONS = array( 'sidebar', 'main', 'modal' );

/**
 * Where a group is drawn. Unset, a post type without body text has no canvas to put fields beside, so they go below it;
 * rows are core's own form in the sidebar and stay there.
 *
 * @param array<string,mixed> $group
 */
function group_position( string $post_type, array $group ): string {
	if ( 'rows' === ( $group['style'] ?? 'plain' ) ) {
		return 'sidebar';
	}
	if ( in_array( $group['position'] ?? null, GROUP_POSITIONS, true ) ) {
		return $group['position'];
	}
	return function_exists( 'post_type_supports' ) && ! post_type_supports( $post_type, 'editor' ) ? 'main' : 'sidebar';
}

function foreign_meta( string $post_type, string $key ): bool {
	if ( ! function_exists( 'registered_meta_key_exists' ) || isset( registered_meta()[ $post_type . ' ' . $key ] ) ) {
		return false;
	}
	return registered_meta_key_exists( 'post', $key, $post_type ) || registered_meta_key_exists( 'post', $key );
}

/**
 * @param array<string,mixed> $field
 * @return array{component:string,type:array<string,mixed>|null,options:array<string,mixed>,problems:list<string>}
 */
function resolve_field( array $field ): array {
	static $cache = array();
	static $for   = null;
	$types        = types_for_render();
	if ( $types !== $for ) {
		$cache = array();
		$for   = $types;
	}
	$id = field_key( $field );
	return $cache[ $id ] ??= resolved( $field, $types );
}

// "validate" stays out: these options go to the editor as they are.
/**
 * @param array<string,mixed> $field a field of one of core's types, which carries its options itself
 * @return array{help?:string,required?:true,tab?:string,edit_in?:string,field_width?:int,global?:string}
 */
function native_options( array $field ): array {
	return array_filter(
		array(
			'help'     => is_string( $field['help'] ?? null ) ? $field['help'] : '',
			'required' => true === ( $field['required'] ?? null ),
			'tab'      => in_array( $field['tab'] ?? null, TAB_VALUES, true ) ? $field['tab'] : '',
			'edit_in'  => 'sidebar' === ( $field['edit_in'] ?? null ) ? 'sidebar' : '',
			WIDTH_OPTION => valid_width( $field[ WIDTH_OPTION ] ?? null ) ? $field[ WIDTH_OPTION ] : 0,
			GLOBAL_OPTION => is_string( $field[ GLOBAL_OPTION ] ?? null ) ? $field[ GLOBAL_OPTION ] : '',
		)
	);
}

/**
 * @param array<string,mixed>               $field
 * @param array<string,array<string,mixed>> $types
 * @return array{component:string,type:?array,options:array,problems:array}
 */
function resolved( array $field, array $types ): array {
	$marker    = is_array( $field[ MARKER ] ?? null ) ? $field[ MARKER ] : null;
	$component = is_string( $marker['component'] ?? null ) ? $marker['component'] : '';
	$options   = is_array( $marker ) ? $marker : array();
	unset( $options['component'] );
	if ( '' === $component ) {
		return array(
			'component' => '',
			'type'      => null,
			'options'   => native_options( $field ),
			'problems'  => array(),
		);
	}
	$parsed = isset( $types[ $component ] ) ? parse( $field, $types ) : null;
	return array(
		'component' => $component,
		'type'      => $types[ $component ] ?? null,
		'options'   => $options,
		'problems'  => null === $parsed ? array() : $parsed['problems'],
	);
}

/**
 * @param array<string,mixed> $field
 * @return array<string,mixed>
 */
function type_keywords( array $field ): array {
	$resolved = resolve_field( $field );
	if ( null === $resolved['type'] || null === $resolved['type']['schema'] || array() !== $resolved['problems'] ) {
		return array();
	}
	try {
		return (array) call_with_attribute( $resolved['type']['schema'], $resolved['options'], $field );
	} catch ( \Throwable $error ) {
		return array();
	}
}

// No validation keywords: core refuses a whole save when an untouched empty field fails one.
/**
 * @param array<string,mixed> $field
 * @return array<string,mixed>
 */
function meta_schema( array $field ): array {
	$schema = array( 'type' => $field['type'] );
	$from   = type_keywords( $field );
	if ( 'array' === $field['type'] ) {
		$item            = $field['items']['type'] ?? $from['items']['type'] ?? SCALARS;
		$schema['items'] = array( 'type' => $item );
		$composite       = composite( $field );
		if ( null !== $composite ) {
			$schema = ( $composite['schema'] )() + $schema;
		}
	}
	if ( 'object' === $field['type'] ) {
		if ( is_array( $field['properties'] ?? null ) ) {
			$schema['properties'] = $field['properties'];
		}
		$schema['additionalProperties'] = $field['additionalProperties'] ?? array( 'type' => SCALARS );
	}
	return $schema;
}

// Meta holds "5" for 5, "1" and "" for true and false.
/**
 * @param string|list<string> $type a list when the field stores more kinds than one; none of the casts below fits it
 * @return mixed
 */
function typed( $value, string|array $type ) {
	if ( ! is_string( $value ) ) {
		return $value;
	}
	switch ( $type ) {
		case 'integer':
			return '' === $value || ! is_numeric( $value ) ? null : (int) $value;
		case 'number':
			return '' === $value || ! is_numeric( $value ) ? null : (float) $value;
		case 'boolean':
			return '1' === $value || 'true' === $value;
		case 'array':
		case 'object':
			return '' === $value ? null : $value;
	}
	return $value;
}

// Its plugin is only off, so a write it turns down is not worth a line in the log.
function missing_reserved( array $field ): bool {
	return is_reserved_name( $field ) && null === resolve_field( $field )['type'];
}

// Locked: shown and read, never rewritten.
/** @param array<string,mixed> $field */
function editable( array $field ): bool {
	$resolved = resolve_field( $field );
	return '' === $resolved['component'] || ( null !== $resolved['type'] && true === $resolved['type']['active'] );
}

/**
 * @param array<string,mixed> $field
 * @return mixed
 */
function sanitize_field( array $field, $value ) {
	// Unchanged, so core's same-as-stored check matches the editor's resend.
	if ( ! editable( $field ) ) {
		return $value;
	}
	$composite = composite( $field );
	if ( null !== $composite && ( ! is_array( $value ) || array_is_list( $value ) ) ) {
		return ( $composite['sanitize'] )( $value );
	}
	$resolved = resolve_field( $field );
	$value    = typed( $value, $field['type'] );
	try {
		$clean = null === $resolved['type'] || null === $resolved['type']['sanitize'] ? plain( $value ) : call_user_func( $resolved['type']['sanitize'], $value, $resolved['options'] );
		// A type that can say why refuses what it would empty, so a typo from an import or wp-cli does not wipe the stored value.
		$emptied = null !== ( $resolved['type']['refusal'] ?? null ) && ! value_empty( $value ) && value_empty( $clean );
		if ( $emptied && false === $value ) {
			// false empties a field, as in 1.0.0, unless its type refuses it with a text. One that throws keeps the stored value.
			$said    = call_user_func( $resolved['type']['refusal'], false, $resolved['options'], '' );
			$emptied = is_string( $said ) && '' !== $said;
		}
		return $emptied || refused( $resolved['type'], $clean, $resolved['options'] ) ? KEEP_STORED : $clean;
	} catch ( \Throwable $error ) {
		report_type( $resolved['component'], 'sanitize or refusal threw on a post field; the stored value stays' );
		return KEEP_STORED;
	}
}

// Whether writing $value would take the stored one away although nothing was emptied: the type keeps nothing of it.
/** @param array<string,mixed> $field */
function loses_value( array $field, mixed $value, mixed $clean ): bool {
	if ( ! editable( $field ) || value_empty( $value ) ) {
		return false;
	}
	if ( 'boolean' === ( $field['type'] ?? '' ) ) {
		return function_exists( 'rest_is_boolean' ) && ! rest_is_boolean( $value );
	}
	// false empties a field, as it did in 1.0.0.
	if ( false === $value ) {
		return false;
	}
	if ( outside_limits( $field, $clean ) ) {
		return true;
	}
	// A type whose IDs start at 1 reads 0 as "none", alone and in a list.
	$keywords = type_keywords( $field );
	$some     = array_filter( (array) $value, static fn( $one ): bool => 0 !== $one && '0' !== $one );
	if ( 1 === ( $keywords['minimum'] ?? $keywords['items']['minimum'] ?? null ) && value_empty( $some ) ) {
		return false;
	}
	// A link with a title is not empty without its address, but the address is what would be gone.
	return value_empty( $clean ) || ( is_array( $value ) && ! value_empty( $value['url'] ?? null ) && is_array( $clean ) && value_empty( $clean['url'] ?? null ) );
}

// A number REST would turn down for its "minimum" or "maximum".
/** @param array<string,mixed> $field */
function outside_limits( array $field, mixed $value ): bool {
	$type = $field['type'] ?? '';
	// An import carries stored data over, so an old number comes along.
	if ( 'integer' !== $type && 'number' !== $type || defined( 'WP_IMPORTING' ) && WP_IMPORTING ) {
		return false;
	}
	$number   = typed( $value, $type );
	$keywords = type_keywords( $field );
	// An ID type says "none" as 0, below its minimum of 1.
	if ( ! is_int( $number ) && ! is_float( $number ) || 0 === $number && 1 === ( $keywords['minimum'] ?? null ) ) {
		return false;
	}
	$rules = $keywords + $field;
	$min   = $rules['minimum'] ?? null;
	$max   = $rules['maximum'] ?? null;
	return is_numeric( $min ) && ( $number < $min || ! empty( $rules['exclusiveMinimum'] ) && $number == $min ) // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 5.0 is the bound 5
		|| is_numeric( $max ) && ( $number > $max || ! empty( $rules['exclusiveMaximum'] ) && $number == $max ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 5.0 is the bound 5
}

/**
 * sanitize_field() for a write: an invalid value keeps the stored one.
 *
 * @param array<string,mixed> $field
 */
function written_value( array $field, mixed $value ): mixed {
	$clean = sanitize_field( $field, $value );
	return loses_value( $field, $value, $clean ) ? KEEP_STORED : $clean;
}

/**
 * What a restored revision leaves alone, "post_id key" => "all", or "row" where only the delete before the write is kept off.
 *
 * @param array<string,string>|null $keys
 * @return array<string,string>
 */
function held( ?array $keys = null ): array {
	static $held = array();
	$held = $keys ?? $held;
	return $held;
}

/**
 * Lists as they are to be stored, "post_type key" => what was sent, what stands for it and the object's ID. Core cleans
 * a value without saying which object it is for, so the entries that were stored are put in here first.
 *
 * @param array<string,array{0:mixed,1:list<mixed>|null,2:int}>|null $lists
 * @return array<string,array{0:mixed,1:list<mixed>|null,2:int}>
 */
function laid_out( ?array $lists = null ): array {
	static $laid = array();
	$laid = $lists ?? $laid;
	return $laid;
}

/**
 * @param array<string,mixed> $field
 * @return mixed
 */
function clean_write( string $post_type, string $key, array $field, mixed $value ) {
	$list = laid_out()[ $post_type . ' ' . $key ] ?? null;
	// Only the object the list was laid out for gets its stored entries; any other is cleaned in full.
	if ( null !== $list && ( $list[2] ?? null ) === written_object() && as_shown( $field, $list[0], $value ) ) {
		return $list[1];
	}
	$clean = written_value( $field, $value );
	if ( KEEP_STORED === $clean && outside_limits( $field, $value ) ) {
		report_outside( $key );
	}
	return $clean;
}

// A copy onto a post without the field leaves no row, so it is said. Never the value.
function report_outside( string $key ): void {
	static $said = array();
	if ( isset( $said[ $key ] ) || ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! function_exists( '_doing_it_wrong' ) ) {
		return;
	}
	$said[ $key ] = true;
	try {
		_doing_it_wrong( 'easy_fields_register_group', esc_html( sprintf( 'Easy Fields: field "%s": a number outside "minimum" or "maximum" was not written.', $key ) ), '' );
	} catch ( \Throwable $error ) {
		return;
	}
}

// The ID of the object whose meta core cleans now: add, update and update by meta ID ask its subtype just before.
function written_object( ?int $id = null ): int {
	static $last = 0;
	$last = $id ?? $last;
	return $last;
}

/**
 * Filter of get_object_subtype_{post,term,user}: notes the ID and leaves the subtype as it is.
 *
 * @param mixed $subtype
 * @return mixed
 */
function note_written_object( $subtype, $object_id = 0 ) {
	written_object( (int) $object_id );
	return $subtype;
}

/**
 * Whether a revision's value may replace the one stored now. One that would be refused today would only delete it.
 *
 * @param array<string,mixed> $field
 */
function comes_back( array $field, int $post_id, string $key, mixed $then, bool $autosave ): bool {
	// A revision never holds the rows, so their count alone would cut them off. An autosave holds them as they were sent.
	if ( ! editable( $field ) || ( null !== composite( $field ) && ! $autosave ) ) {
		return false;
	}
	if ( null === $then ) {
		return ! $autosave && ! field_required( $field );
	}
	$value = shown( $field, $then );
	if ( null === $value || is_wp_error( check_value( $field, $value, 'post', $key, stored_write_value( $field, $post_id, $key ) ) ) ) {
		return false;
	}
	// Rows the write would refuse (one moved since) are named as kept, not left out without a word.
	$composite = composite( $field );
	return null === $composite || null === ( $composite['refuse'] )( $value, $post_id, $key );
}

// Core deletes every field and adds the revision's value, cleaned by today's rules.
function hold_untouched( $post_id, $revision_id ): void {
	$post_id  = (int) $post_id;
	$type     = (string) get_post_type( $post_id );
	$autosave = false !== wp_is_post_autosave( $revision_id );
	$keys     = array();
	$lists    = array();
	foreach ( post_groups()[ $type ] ?? array() as $group ) {
		foreach ( $group['fields'] as $key => $field ) {
			$key    = (string) $key;
			$then   = get_metadata_raw( 'post', $revision_id, $key, true );
			$stored = get_metadata_raw( 'post', $post_id, $key, true );
			$same   = $autosave ? as_shown( $field, shown_now( $field, $post_id, $key ), shown( $field, $then ) ) : maybe_serialize( $stored ) === maybe_serialize( $then );
			if ( $same || ! comes_back( $field, $post_id, $key, $then, $autosave ) ) {
				$keys[ $post_id . ' ' . $key ] = 'all';
			} elseif ( null !== composite( $field ) ) {
				$keys[ $post_id . ' ' . $key ] = 'row';
			} else {
				$items = null === $then ? null : kept_items( $field, $stored, $then );
				if ( is_array( $items ) ) {
					$lists[ $type . ' ' . $key ] = array( $then, $items, $post_id );
				}
			}
		}
	}
	held( $keys );
	laid_out( $lists );
}

function release_held(): void {
	held( array() );
	laid_out( array() );
}

/**
 * The editor restores a revision by saving the meta it got with it. A key that is not in there keeps its stored value.
 *
 * @param mixed $response
 * @param mixed $revision
 * @return mixed
 */
function rest_revision( $response, $revision = null ) {
	$data = $response instanceof \WP_REST_Response ? $response->get_data() : null;
	if ( ! is_array( $data['meta'] ?? null ) || ! $revision instanceof \WP_Post ) {
		return $response;
	}
	// Core answers the autosave of an own draft with the post itself, and the editor goes on from that.
	if ( 'revision' !== $revision->post_type ) {
		foreach ( array_keys( $data['meta'] ) as $key ) {
			$field = group_field( $revision->post_type, (string) $key );
			if ( null !== $field && null !== composite( $field ) ) {
				$data['meta'][ $key ] = shown_now( $field, $revision->ID, (string) $key );
			}
		}
		$response->set_data( $data );
		return $response;
	}
	$parent = (int) $revision->post_parent;
	$type   = (string) get_post_type( $parent );
	$held = array();
	foreach ( array_keys( $data['meta'] ) as $key ) {
		$field = group_field( $type, (string) $key );
		if ( null !== $field && ! comes_back( $field, $parent, (string) $key, get_metadata_raw( 'post', $revision->ID, (string) $key, true ), false !== wp_is_post_autosave( $revision ) ) ) {
			$held[] = (string) $key;
			// The value it keeps, so a comparison does not show the field as emptied; sent back as shown it is no write.
			$now = null === composite( $field ) ? shown_now( $field, $parent, (string) $key ) : null;
			if ( null === $now ) {
				unset( $data['meta'][ $key ] );
			} else {
				$data['meta'][ $key ] = $now;
			}
		}
	}
	$data['unleashwp_held'] = $held;
	$response->set_data( $data );
	return $response;
}

// The part of a field's cleaning that depends on who writes: rich text without unfiltered_html.
function revision_clean( mixed $value, mixed $field ): mixed {
	$marker = is_array( $field ) && is_array( $field[ MARKER ] ?? null ) ? $field[ MARKER ] : array();
	return 'wysiwyg' === ( $marker['component'] ?? '' ) && is_string( $value ) && ! current_user_can( 'unfiltered_html' ) ? wp_kses_post( $value ) : $value;
}

/**
 * The field of the post a revision belongs to, when this write puts something there that the post does not hold.
 *
 * @return array{string,array<string,mixed>,int}|null the post type, the field and the post
 */
function revision_target( mixed $object_id, mixed $meta_key, mixed $value ): ?array {
	if ( ! is_int( $object_id ) || $object_id <= 0 || ! is_string( $meta_key ) || KEEP_STORED === $value || 'revision' !== get_post_type( $object_id ) ) {
		return null;
	}
	$parent = (int) wp_get_post_parent_id( $object_id );
	$type   = $parent > 0 ? get_post_type( $parent ) : false;
	$field  = is_string( $type ) ? group_field( $type, $meta_key ) : null;
	if ( null === $field ) {
		return null;
	}
	// What core copies from the post on a save, row by row, is what the post holds already.
	foreach ( (array) get_metadata_raw( 'post', $parent, $meta_key, false ) as $stored ) {
		if ( same_value( $stored, $value ) ) {
			return null;
		}
	}
	return array( $type, $field, $parent );
}

/** The write again with the cleaned value, without this filter, which would meet it a second time. */
function rewrite_revision_meta( string $callback, int $object_id, string $meta_key, mixed $clean, mixed $extra ): mixed {
	$hook = current_filter();
	remove_filter( $hook, $callback, 9 );
	// Core unslashes what it is given, and so does a filter's input: slash again.
	$done = 'add_post_metadata' === $hook ? add_metadata( 'post', $object_id, $meta_key, wp_slash( $clean ), (bool) $extra ) : update_metadata( 'post', $object_id, $meta_key, wp_slash( $clean ), $extra ?? '' );
	add_filter( $hook, $callback, 9, 5 );
	return $done;
}

// An autosave is a revision: core cleans no meta on it, and a restore, in the browser or in revision.php, writes it as an
// administrator. So the writer's own cleaning is done where it is written.
/**
 * @param mixed $check
 * @param mixed $meta_value
 * @return mixed
 */
function clean_revision_meta( $check, $object_id = 0, $meta_key = '', $meta_value = null, $extra = null ) {
	$target = null === $check ? revision_target( $object_id, $meta_key, $meta_value ) : null;
	if ( null === $target ) {
		return $check;
	}
	$clean = revision_clean( $meta_value, $target[1] );
	return $clean === $meta_value ? $check : rewrite_revision_meta( __FUNCTION__, $object_id, $meta_key, $clean, $extra );
}

// The same for a write that names the entry by its ID. Core's own routes refuse it on a revision, another plugin's need not.
function clean_revision_meta_by_mid( mixed $check, int $meta_id, int $revision, string $key, mixed $value ): mixed {
	$target = revision_target( $revision, $key, $value );
	$clean  = null === $target ? $value : revision_clean( $value, $target[1] );
	if ( $clean === $value ) {
		return $check;
	}
	$hook = 'update_post_metadata_by_mid';
	remove_filter( $hook, __NAMESPACE__ . '\\keep_stored_by_mid', 10 );
	// Unlike a write by key, core takes this value unslashed.
	$done = update_metadata_by_mid( 'post', $meta_id, $clean, $key );
	add_filter( $hook, __NAMESPACE__ . '\\keep_stored_by_mid', 10, 4 );
	return $done;
}

// A sanitize that threw writes nothing and reports success, so the post still saves.
/**
 * @param mixed $check
 * @return mixed
 */
function keep_stored( $check, $object_id = 0, $meta_key = '', $meta_value = null ) {
	$held = held()[ $object_id . ' ' . $meta_key ] ?? '';
	if ( KEEP_STORED === $meta_value || 'all' === $held || ( 'row' === $held && 'delete_post_metadata' === current_filter() ) ) {
		return true;
	}
	$post_type = is_int( $object_id ) && $object_id > 0 && is_string( $meta_key ) && function_exists( 'get_post_type' ) ? get_post_type( $object_id ) : false;
	$field     = is_string( $post_type ) ? group_field( $post_type, $meta_key ) : null;
	if ( null === $field ) {
		return $check;
	}
	if ( editable( $field ) ) {
		return $check;
	}
	// Only the editor's resend comes over REST. Imports, wp-cli and plugins are stored as given.
	if ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) {
		$stored = function_exists( 'get_metadata_raw' ) ? get_metadata_raw( 'post', $object_id, $meta_key, true ) : null;
		$delete = 'delete_post_metadata' === current_filter();
		if ( ! missing_reserved( $field ) && ( $delete ? null !== $stored : ! same_value( $stored, $meta_value ) ) ) {
			report_type( resolve_field( $field )['component'], 'post field "' . $meta_key . '" is locked; a REST write that would change it was ignored' );
		}
		return true;
	}
	if ( ! missing_reserved( $field ) ) {
		report_type( resolve_field( $field )['component'], 'post field "' . $meta_key . '" is locked; a write outside REST was stored as given' );
	}
	return $check;
}

// The meta ID of the entry a single read of the key gives. BINARY, as PHP tells "Rows" from "rows" and the database does not.
function first_entry( int $post_id, string $key ): int {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- core caches the values of a post's meta without their IDs.
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(meta_id) FROM {$wpdb->postmeta} WHERE post_id = %d AND BINARY meta_key = %s", $post_id, $key ) );
}

// Core cleans a write by meta ID (XML-RPC) only after this filter, so clean here first.
/**
 * @param mixed $check
 * @param mixed $meta_value
 * @return mixed
 */
function keep_stored_by_mid( $check, $meta_id = 0, $meta_value = null, $meta_key = false ) {
	$meta = null === $check && is_numeric( $meta_id ) && function_exists( 'get_metadata_by_mid' ) ? get_metadata_by_mid( 'post', (int) $meta_id ) : false;
	if ( ! is_object( $meta ) ) {
		return $check;
	}
	$key       = is_string( $meta_key ) ? $meta_key : (string) $meta->meta_key;
	$post_type = function_exists( 'get_post_type' ) ? get_post_type( (int) $meta->post_id ) : false;
	if ( 'revision' === $post_type ) {
		return clean_revision_meta_by_mid( $check, (int) $meta_id, (int) $meta->post_id, $key, $meta_value );
	}
	$field     = is_string( $post_type ) ? group_field( $post_type, $key ) : null;
	if ( null === $field ) {
		return $check;
	}
	if ( mid_refused( 'post', $post_type, (int) $meta->post_id, $field, $key, $meta_value ) ) {
		return true;
	}
	// Rows are more than this one entry, so they are written by their key. A second entry under it holds none.
	if ( null !== composite( $field ) && ( null === $meta_value || false === $meta_value || is_array( $meta_value ) ) && $key === (string) $meta->meta_key && first_entry( (int) $meta->post_id, $key ) === (int) $meta_id ) {
		return (bool) update_metadata( 'post', (int) $meta->post_id, wp_slash( $key ), wp_slash( $meta_value ) );
	}
	$check = KEEP_STORED === written_value( $field, $meta_value ) ? true : keep_stored( $check, (int) $meta->post_id, $key, $meta_value );
	// Core does not clean what is not written, so the list laid out for it goes now.
	if ( null !== $check ) {
		mid_let_go();
	}
	return $check;
}

/** @param array<string,mixed> $field */
function is_titled( array $field ): bool {
	return 'object' === ( $field['type'] ?? null ) && true === ( $field[ MARKER ]['with_title'] ?? null );
}

// Like WP_REST_Meta_Fields::prepare_value(): an imported "" for a number is 0.
/**
 * @param mixed $stored
 * @return mixed
 */
function shown( array $field, $stored ) {
	$schema = meta_schema( $field );
	// An address saved before with_title was switched on is text. It shows as the link it is.
	if ( is_string( $stored ) && '' !== $stored && is_titled( $field ) ) {
		$stored = array(
			'url'           => $stored,
			'title'         => '',
			'opensInNewTab' => false,
		);
	}
	if ( '' === $stored && in_array( $schema['type'], array( 'boolean', 'integer', 'number' ), true ) ) {
		$stored = 'boolean' === $schema['type'] ? false : 0;
	}
	if ( ! function_exists( 'rest_validate_value_from_schema' ) || is_wp_error( rest_validate_value_from_schema( $stored, $schema ) ) ) {
		return null;
	}
	return rest_sanitize_value_from_schema( $stored, $schema );
}

// Two stored forms: the 5 just written is the "5" read back. A sent value is compared by as_shown().
function same_value( $stored, $sent ): bool {
	if ( null === $stored || null === $sent ) {
		return $stored === $sent;
	}
	if ( is_array( $stored ) || is_array( $sent ) ) {
		if ( ! is_array( $stored ) || ! is_array( $sent ) || array_keys( $stored ) !== array_keys( $sent ) ) {
			return false;
		}
		foreach ( $stored as $key => $item ) {
			if ( ! same_value( $item, $sent[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}
	$text = static fn( $value ): string => is_bool( $value ) ? ( $value ? '1' : '0' ) : ( is_scalar( $value ) ? (string) $value : '' );
	return $text( $stored ) === $text( $sent );
}

// A stored "" fails an integer or list schema on the next save, so a value that cleaned to nothing gets no row.
/**
 * @param mixed $check
 * @return mixed
 */
function store_nothing( $check, $object_id = 0, $meta_key = '', $meta_value = null, $extra = null ) {
	if ( null !== $meta_value || null !== $check || ! is_int( $object_id ) || ! is_string( $meta_key ) || ! function_exists( 'get_post_type' ) ) {
		return $check;
	}
	$post_type = get_post_type( $object_id );
	if ( ! is_string( $post_type ) || null === group_field( $post_type, $meta_key ) ) {
		return $check;
	}
	// The value before, when the caller names one: core takes an empty one for none, and changes no other entry.
	if ( 'update_post_metadata' === current_filter() && function_exists( 'delete_metadata' ) ) {
		$outer = emptying();
		emptying( ( $GLOBALS['wpdb']->postmeta ?? '' ) . ' ' . $object_id . ' ' . $meta_key );
		try {
			if ( ! delete_metadata( 'post', $object_id, $meta_key, empty( $extra ) ? '' : wp_slash( $extra ) ) ) {
				return ! metadata_exists( 'post', $object_id, $meta_key );
			}
		} finally {
			emptying( $outer );
		}
	}
	return true;
}

/** "meta table, post ID, key" while a write of null deletes the entry, '' else: rows are emptied then, not on every delete. */
function emptying( ?string $set = null ): string {
	static $field = '';
	$field = $set ?? $field;
	return $field;
}

// Core's post-meta binding source refuses a protected key.
function protect_meta( mixed $protected, mixed $meta_key = '', mixed $meta_type = '' ): mixed {
	if ( 'post' !== $meta_type || ! is_string( $meta_key ) || ! function_exists( 'is_admin' ) || ! is_admin() ) {
		return $protected;
	}
	foreach ( array_keys( registered_meta() ) as $id ) {
		if ( str_ends_with( $id, ' ' . $meta_key ) ) {
			return true;
		}
	}
	return $protected;
}

// core/post-meta prints any key shown in REST, so a field without "public" stays hidden here too.
function bound_meta( mixed $value, mixed $source = '', mixed $args = array(), mixed $block = null ): mixed {
	if ( 'core/post-meta' !== $source || null === $value || ! is_array( $args ) || ! is_string( $args['key'] ?? null ) || ! function_exists( 'get_post_type' ) ) {
		return $value;
	}
	$context = $block instanceof \WP_Block ? $block->context : array();
	$post_id = (int) ( $context['postId'] ?? ( function_exists( 'get_the_ID' ) ? get_the_ID() : 0 ) );
	$type    = $post_id > 0 ? get_post_type( $post_id ) : false;
	$field   = is_string( $type ) ? group_field( $type, $args['key'] ) : null;
	if ( null === $field || true === ( $field['public'] ?? false ) ) {
		return $value;
	}
	return function_exists( 'current_user_can' ) && current_user_can( 'edit_post', $post_id ) ? $value : null;
}

// The editor lists what a block can connect to (core/post-meta) from OPTIONS ?context=edit. A visitor gets nothing of a
// field without "public", so it is not named there; reading and writing its value stay as they are.
function connectable_meta( mixed $response, mixed $server = null, mixed $request = null ): mixed {
	if ( ! is_object( $request ) || 'OPTIONS' !== $request->get_method() || 'edit' !== $request->get_param( 'context' ) ) {
		return $response;
	}
	$type = rest_post_type( (string) $request->get_route() );
	$data = '' === $type ? null : $response->get_data();
	if ( ! isset( $data['schema']['properties']['meta']['properties'] ) ) {
		return $response;
	}
	foreach ( array_keys( $data['schema']['properties']['meta']['properties'] ) as $key ) {
		$field = group_field( $type, (string) $key );
		if ( null !== $field && true !== ( $field['public'] ?? false ) ) {
			unset( $data['schema']['properties']['meta']['properties'][ $key ] );
		}
	}
	$response->set_data( $data );
	return $response;
}

/**
 * Core takes one type per key: text registers a kept field, and REST hands its value out in the shape it is stored in.
 *
 * @param array<string,mixed> $args  register_meta() args
 * @param array<string,mixed> $field
 * @return array<string,mixed>
 */
function kept_meta_args( array $args, array $field ): array {
	$args['type'] = 'string';
	if ( ! is_array( $args['show_in_rest'] ) ) {
		return $args;
	}
	$args['show_in_rest']['schema']['type']   = 'string';
	$args['show_in_rest']['prepare_callback'] = static fn( $value ) => shown( $field, $value );
	// For REST only: a registered default would be checked as text and stand in for a missing value.
	if ( array_key_exists( 'default', $field ) ) {
		$args['show_in_rest']['schema']['default'] = $field['default'];
	}
	return $args;
}

/**
 * @param array<string,mixed> $field
 * @return array<string,mixed>
 */
function meta_args( string $post_type, string $key, array $field ): array {
	$help = resolve_field( $field )['options']['help'] ?? null;
	$args = array(
		'type'              => $field['type'],
		'label'             => is_string( $field['label'] ?? null ) ? $field['label'] : $key,
		'description'       => is_string( $help ) ? $help : '',
		'single'            => true,
		// Only the edit context sees a field unless it says "public" => true.
		'show_in_rest'      => array( 'schema' => meta_schema( $field ) + array( 'context' => true === ( $field['public'] ?? false ) ? array( 'view', 'edit' ) : array( 'edit' ) ) ),
		'sanitize_callback' => static fn( $value ) => clean_write( $post_type, $key, $field, $value ),
		'auth_callback'     => static fn( $allowed, $meta_key, $object_id, $user_id = 0 ) => user_can( (int) $user_id, 'edit_post', (int) $object_id ),
		'revisions_enabled' => function_exists( 'post_type_supports' ) && post_type_supports( $post_type, 'revisions' ),
	);
	if ( kept_field( $field ) ) {
		return kept_meta_args( $args, $field );
	}
	if ( is_titled( $field ) ) {
		$args['show_in_rest']['prepare_callback'] = static fn( $value ) => shown( $field, $value );
	}
	if ( array_key_exists( 'default', $field ) ) {
		$args['default'] = $field['default'];
	} elseif ( in_array( $field['type'], array( 'integer', 'number' ), true ) ) {
		$args['show_in_rest']['prepare_callback'] = __NAMESPACE__ . '\\rest_number';
	}
	return $args;
}

// Core refuses null for a number without a row, so it is dropped on our posts routes.
function drop_empty_numbers( mixed $response, mixed $handler, mixed $request ): mixed {
	if ( ! is_object( $request ) || ! method_exists( $request, 'get_param' ) || 'GET' === $request->get_method() ) {
		return $response;
	}
	$meta = $request->get_param( 'meta' );
	if ( ! is_array( $meta ) ) {
		return $response;
	}
	$type = rest_post_type( (string) $request->get_route() );
	if ( '' === $type ) {
		return $response;
	}
	$id = (int) $request->get_param( 'id' );
	if ( ! may_edit( $type, $id ) ) {
		return $response;
	}
	$out = $meta;
	foreach ( $meta as $key => $value ) {
		if ( null !== $value || ! is_string( $key ) || ( $id > 0 && null !== get_metadata_raw( 'post', $id, $key, true ) ) ) {
			continue;
		}
		$field = group_field( $type, $key );
		// A link stays in, so that a required one is still refused.
		if ( null !== $field && ! is_titled( $field ) && isset( meta_args( $type, $key, $field )['show_in_rest']['prepare_callback'] ) ) {
			unset( $out[ $key ] );
		}
	}
	if ( $out !== $meta ) {
		$request->set_param( 'meta', $out );
	}
	return $response;
}

function rest_post_type( string $route ): string {
	foreach ( array_keys( post_groups() ) as $type ) {
		$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( (string) $type ) : null;
		if ( ! is_object( $object ) || empty( $object->show_in_rest ) ) {
			continue;
		}
		$base = '/' . trim( (string) ( $object->rest_namespace ?? 'wp/v2' ), '/' ) . '/' . ( is_string( $object->rest_base ?? null ) && '' !== $object->rest_base ? $object->rest_base : $type );
		if ( 1 === preg_match( '#^' . preg_quote( $base, '#' ) . '(?:/\d+(?:/autosaves)?)?/?$#i', $route ) ) {
			return (string) $type;
		}
	}
	return '';
}

// Core's stand-in for a number without a row is not a stored string, so it goes out as null.
function rest_number( $value, $request, array $args ) {
	if ( ! is_string( $value ) ) {
		return null;
	}
	return \WP_REST_Meta_Fields::prepare_value( $value, $request, $args );
}

// The block editor draws field panels only for a type with show_in_rest, and the sidebar ones only with "editor" support.
function editor_gap( string $post_type ): ?array {
	if ( ! function_exists( 'post_type_supports' ) || ! function_exists( 'get_post_type_object' ) ) {
		return null;
	}
	$object = get_post_type_object( $post_type );
	$rest   = is_object( $object ) && ! empty( $object->show_in_rest );
	// Core opens the block editor only with both, so a main group has nowhere to show without them either.
	if ( $rest && post_type_supports( $post_type, 'editor' ) ) {
		return null;
	}
	return validate\problem( '', 'no_block_editor', 'the post type has no block editor (it needs show_in_rest and "editor" support), so its fields are not shown', 'register the post type with show_in_rest and editor support; a group at position "main" shows its fields below the content' );
}

function register_group_meta(): void {
	if ( ! function_exists( 'register_post_meta' ) ) {
		return;
	}
	$told = array();
	foreach ( post_groups() as $post_type => $groups ) {
		foreach ( $groups as $group ) {
			foreach ( $group['fields'] as $key => $field ) {
				if ( isset( registered_meta()[ $post_type . ' ' . $key ] ) ) {
					continue;
				}
				// Someone registered the key between our call and init: theirs stays.
				if ( foreign_meta( (string) $post_type, (string) $key ) ) {
					report_group( (string) $post_type, (string) $key, array( validate\problem( '', 'name_taken', 'already registered as post meta by someone else; theirs stays', 'give the field another name' ) ) );
					post_groups( (string) $post_type, null, false, (string) $key );
					continue;
				}
				// Core hands meta to the REST API only for a type with custom-fields.
				if ( function_exists( 'add_post_type_support' ) && ! post_type_supports( $post_type, 'custom-fields' ) ) {
					add_post_type_support( $post_type, 'custom-fields' );
				}
				registered_meta( $post_type . ' ' . $key );
				$gap = editor_gap( (string) $post_type );
				if ( null !== $gap && ! isset( $told[ $post_type ] ) ) {
					$told[ $post_type ] = true;
					report_group( (string) $post_type, '', array( $gap ) );
				}
				register_post_meta( $post_type, $key, meta_args( $post_type, (string) $key, $field ) );
				guard_late( (string) $post_type, (string) $key, $field );
			}
		}
	}
}

/** @return array<string,array<string,true>> post type => keys without "public" that core's cached REST schema may miss */
function late_fields( ?string $post_type = null, ?string $key = null ): array {
	static $late = array();
	if ( null !== $post_type && null !== $key ) {
		$late[ $post_type ][ $key ] = true;
	}
	return $late;
}

// Core builds a route's schema during rest_api_init and drops by context only what is in it.
/** @param array<string,mixed> $field */
function guard_late( string $post_type, string $key, array $field ): void {
	if ( true === ( $field['public'] ?? false ) || ! function_exists( 'did_action' ) || ! did_action( 'rest_api_init' ) ) {
		return;
	}
	late_fields( $post_type, $key );
	add_filter( 'rest_prepare_' . $post_type, __NAMESPACE__ . '\\hide_late', 10, 3 );
	if ( ! doing_action( 'rest_api_init' ) ) {
		report_group( $post_type, $key, array( validate\problem( '', 'registered_late', 'registered after the REST API started, so its value is left out of REST answers except when editing', 'register the field on "init"' ) ) );
	}
}

// What the schema's context does for a field registered in time: the edit context alone, for who may edit the post.
function hide_late( mixed $response, mixed $post = null, mixed $request = null ): mixed {
	if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post ) {
		return $response;
	}
	$data = $response->get_data();
	$keys = late_fields()[ $post->post_type ] ?? array();
	if ( ! is_array( $data['meta'] ?? null ) || ( is_object( $request ) && 'edit' === $request['context'] && current_user_can( 'edit_post', $post->ID ) ) ) {
		return $response;
	}
	$data['meta'] = array_diff_key( $data['meta'], $keys );
	$response->set_data( $data );
	return $response;
}

/** @return array<string,mixed>|null */
function group_field( string $post_type, string $key ): ?array {
	return field_in( post_groups()[ $post_type ] ?? array(), $key );
}

/**
 * @param array<string,array<string,mixed>> $groups
 * @return array<string,mixed>|null
 */
function field_in( array $groups, string $key ): ?array {
	foreach ( $groups as $group ) {
		if ( isset( $group['fields'][ $key ] ) ) {
			return $group['fields'][ $key ];
		}
	}
	return null;
}

/** @return array<string,array<string,mixed>> the fields of the group that holds $key: those its conditions may name */
function group_of( string $post_type, string $key ): array {
	return group_in( post_groups()[ $post_type ] ?? array(), $key );
}

/** @param array<string,array<string,mixed>> $groups */
function group_in( array $groups, string $key ): array {
	foreach ( $groups as $group ) {
		if ( isset( $group['fields'][ $key ] ) ) {
			return $group['fields'];
		}
	}
	return array();
}

/** @return array{id:int,type:string}|null */
function post_of( $source ): ?array {
	if ( is_object( $source ) && ( $source instanceof \WP_Post || ( isset( $source->ID, $source->post_type ) && ! isset( $source->attributes ) ) ) ) {
		return array(
			'id'   => (int) $source->ID,
			'type' => (string) $source->post_type,
		);
	}
	if ( is_int( $source ) && $source > 0 && function_exists( 'get_post_type' ) ) {
		$type = get_post_type( $source );
		return is_string( $type ) ? array(
			'id'   => $source,
			'type' => $type,
		) : null;
	}
	return null;
}

/**
 * @param array<string,mixed> $field
 * @return mixed
 */
function stored_post_value( int $post_id, string $key, array $field ) {
	$composite = composite( $field );
	if ( null !== $composite ) {
		return ( $composite['read'] )( $post_id, $key ) ?? ( $field['default'] ?? null );
	}
	// Raw, so a registered default does not pass for a stored value.
	$raw = function_exists( 'get_metadata_raw' ) ? get_metadata_raw( 'post', $post_id, $key, true ) : null;
	return null === $raw ? ( $field['default'] ?? null ) : typed( $raw, $field['type'] );
}

/** @return list<array<string,mixed>> */
function entity_fields( string $post_type ): array {
	$out = array();
	foreach ( post_groups()[ $post_type ] ?? array() as $name => $group ) {
		$before = count( $out );
		foreach ( $group['fields'] as $key => $field ) {
			$resolved   = resolve_field( $field );
			$definition = array(
				'id'    => 'meta.' . $key,
				'label' => is_string( $field['label'] ?? null ) ? $field['label'] : (string) $key,
			);
			if ( field_required( $field ) ) {
				$definition['isValid'] = array( 'required' => true );
			}
			// Like core's "(no excerpt)": otherwise the empty row has nothing to click.
			if ( 'rows' === ( $group['style'] ?? '' ) ) {
				$definition['placeholder'] = function_exists( '__' ) ? __( '(not set)', 'easy-fields' ) : '(not set)';
			}
			if ( '' === $resolved['component'] || array() !== $resolved['problems'] ) {
				if ( ! isset( DATAVIEWS_TYPES[ $field['type'] ] ) ) {
					continue;
				}
				$definition['type'] = DATAVIEWS_TYPES[ $field['type'] ];
				if ( array() !== $resolved['problems'] ) {
					report_group( $post_type, (string) $key, $resolved['problems'] );
				}
			}
			$out[] = $definition;
		}
		foreach ( group_messages( (string) $name, $group ) as $id => $message ) {
			$out[] = array(
				'id'    => $id,
				'label' => $message['label'],
			);
		}
		if ( count( $out ) === $before ) {
			continue;
		}
		$out[] = array(
			'id'    => group_id( (string) $name ),
			'label' => $group['title'],
		);
	}
	return $out;
}

function group_id( string $name ): string {
	return 'unleashwp-group-' . $name;
}

/** @param array<string,mixed> $item */
function message_id( string $group, array $item ): string {
	return 'unleashwp-message-' . $group . '-' . $item['id'];
}

/**
 * @param array<string,mixed> $group
 * @return array<string,array<string,mixed>>
 */
function group_messages( string $name, array $group ): array {
	$out = array();
	foreach ( $group['layout'] ?? array() as $section ) {
		foreach ( $section['items'] as $item ) {
			if ( isset( $item['message'] ) ) {
				$out[ message_id( $name, $item ) ] = $item;
			}
		}
	}
	return $out;
}

function register_entity_fields(): void {
	if ( ! function_exists( 'wp_register_entity_fields' ) ) {
		return;
	}
	foreach ( array_keys( post_groups() ) as $post_type ) {
		$fields = entity_fields( (string) $post_type );
		if ( array() !== $fields ) {
			wp_register_entity_fields( ENTITY_ORIGIN, 'postType', (string) $post_type, $fields, ENTITY_MODULE );
		}
	}
}

/** @return list<array<string,mixed>> */
function form_fields( string $post_type ): array {
	$out    = array();
	$listed = array_column( entity_fields( $post_type ), 'id' );
	// A group registered after core read its registry has no definition, and core would show a bare heading.
	if ( function_exists( 'wp_get_registered_entity_fields' ) ) {
		$listed = array_intersect( $listed, array_column( wp_get_registered_entity_fields( 'postType', $post_type ), 'id' ) );
	}
	foreach ( post_groups()[ $post_type ] ?? array() as $name => $group ) {
		if ( 'rows' !== ( $group['style'] ?? 'plain' ) ) {
			continue;
		}
		array_push( $out, ...form_children( (string) $name, $group, $listed, array( 'type' => 'panel', 'showPlaceholderIfEmpty' => true ) ) );
	}
	return $out;
}

/**
 * @param array<string,mixed> $group
 * @param list<string>        $listed the entity field ids core knows
 * @param array<string,mixed> $layout each field's layout
 * @return list<array<string,mixed>>
 */
function form_children( string $name, array $group, array $listed, array $layout = array(
	'type'          => 'regular',
	'labelPosition' => 'top',
) ): array {
	$sections = $group['layout'] ?? array();
	if ( array() === $sections ) {
		$sections = array( array( 'type' => '', 'items' => array_map( static fn( $key ) => array( 'field' => (string) $key ), array_keys( $group['fields'] ) ) ) );
	}
	$out      = array();
	$previous = '';
	foreach ( $sections as $section ) {
		$children = array();
		foreach ( $section['items'] as $item ) {
			$id = isset( $item['field'] ) ? 'meta.' . $item['field'] : message_id( $name, $item );
			if ( ! is_string( $id ) || ! in_array( $id, $listed, true ) ) {
				continue;
			}
			$children[] = array(
				'id'     => $id,
				'layout' => $layout,
			);
		}
		if ( '' === $section['type'] ) {
			array_push( $out, ...$children );
		} elseif ( array() !== $children ) {
			$out[] = array(
				'id'       => 'unleashwp-group-' . $name . '-' . preg_replace( '/[^A-Za-z0-9_-]/', '-', (string) $section['name'] ),
				'label'    => $section['label'],
				'layout'   => array(
					'type'          => 'card',
					'withHeader'    => true,
					'isCollapsible' => true,
					'isOpened'      => 'tab' === $section['type'] ? 'tab' !== $previous : $section['open'],
				),
				'children' => $children,
			);
		}
		$previous = $section['type'];
	}
	return $out;
}

/**
 * @param mixed               $data  WP_View_Config_Data
 * @param array<string,mixed> $entity
 * @return mixed
 */
function view_config( $data, $entity = array() ) {
	$post_type = is_array( $entity ) && is_string( $entity['name'] ?? null ) ? $entity['name'] : '';
	$fields    = '' === $post_type ? array() : form_fields( $post_type );
	if ( array() !== $fields && is_object( $data ) && method_exists( $data, 'merge' ) ) {
		$data->merge( array( 'form' => array( 'fields' => $fields ) ), 1 );
	}
	return $data;
}

function entity_hooks(): void {
	if ( ! function_exists( 'wp_register_entity_fields' ) ) {
		return;
	}
	if ( function_exists( 'wp_register_script_module' ) ) {
		$asset = asset( 'entity' );
		wp_register_script_module( ENTITY_MODULE, base_url( 'build/entity.js' ), $asset['dependencies'], $asset['version'] );
	}
	foreach ( post_groups() as $post_type => $groups ) {
		if ( in_array( 'rows', array_column( $groups, 'style' ), true ) ) {
			form_hook( (string) $post_type );
		}
	}
}

function form_hook( string $post_type ): void {
	if ( function_exists( 'wp_register_entity_fields' ) && function_exists( 'wp_get_entity_view_config_hook_name' ) ) {
		add_filter( wp_get_entity_view_config_hook_name( 'postType', $post_type ), __NAMESPACE__ . '\\view_config', 10, 2 );
	}
}

/** @return array<string,array<string,array<string,mixed>>> the groups of every type the user edits, and of the one on the screen */
function entity_groups(): array {
	if ( ! function_exists( 'current_user_can' ) || ! function_exists( 'get_post_type_object' ) ) {
		return post_groups();
	}
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	return array_filter(
		post_groups(),
		static function ( $post_type ) use ( $screen ): bool {
			$object = get_post_type_object( (string) $post_type );
			// A right to this one post is enough to open its editor.
			return (string) $post_type === ( $screen->post_type ?? null ) || ( null !== $object && current_user_can( $object->cap->edit_posts ) );
		},
		ARRAY_FILTER_USE_KEY
	);
}

/** @return array<string,array<string,array<string,mixed>>> */
function entity_editor_data(): array {
	$out = array();
	foreach ( entity_groups() as $post_type => $groups ) {
		foreach ( $groups as $group ) {
			foreach ( $group['fields'] as $key => $field ) {
				$resolved = resolve_field( $field );
				if ( '' === $resolved['component'] || array() !== $resolved['problems'] ) {
					continue;
				}
				$options = $resolved['options'];
				if ( null !== $resolved['type'] ) {
					$ignored = array();
					$options = editor_options( $resolved['type'], $options, $ignored );
				}
				$out[ $post_type ][ 'meta.' . $key ] = array(
					'type'           => $resolved['component'],
					'label'          => is_string( $field['label'] ?? null ) ? $field['label'] : (string) $key,
					'help'           => is_string( $resolved['options']['help'] ?? null ) ? $resolved['options']['help'] : '',
					'options'        => (object) with_lists( $options ),
					'attribute_type' => $field['type'],
				);
			}
		}
	}
	return $out;
}

/** @return array<string,array<string,array<mixed>>> */
function entity_conditions(): array {
	$out = array();
	foreach ( entity_groups() as $post_type => $groups ) {
		foreach ( $groups as $group ) {
			foreach ( $group['fields'] as $key => $field ) {
				$conditions = readable_conditions( $field, (string) $key, $group['fields'] );
				if ( null !== $conditions ) {
					$out[ $post_type ][ 'meta.' . $key ] = $conditions;
				}
			}
		}
	}
	return $out;
}

/** @return array<string,array{messages?:array<string,mixed>,sections?:array<string,array<mixed>>,groups?:array<string,array<string,mixed>>}> */
function entity_layout(): array {
	$out = array();
	foreach ( entity_groups() as $post_type => $groups ) {
		foreach ( $groups as $name => $group ) {
			foreach ( group_messages( (string) $name, $group ) as $id => $item ) {
				$out[ $post_type ]['messages'][ $id ] = array(
					'label'      => $item['label'],
					'message'    => $item['message'],
					'conditions' => $item['conditions'],
				);
			}
			foreach ( $group['layout'] ?? array() as $section ) {
				foreach ( $section['items'] as $item ) {
					$id = isset( $item['field'] ) ? 'meta.' . $item['field'] : message_id( (string) $name, $item );
					if ( null !== ( $section['conditions'] ?? null ) ) {
						$out[ $post_type ]['sections'][ $id ] = $section['conditions'];
					}
				}
			}
			$out[ $post_type ]['groups'][ group_id( (string) $name ) ] = group_view( $group ) + array( 'position' => group_position( (string) $post_type, $group ) );
		}
	}
	return $out;
}

/**
 * @param array<string,mixed> $group
 * @return array<string,mixed>
 */
function group_view( array $group ): array {
	$sections = $group['layout'] ?? array();
	if ( array() === $sections ) {
		$sections = array(
			array(
				'type'       => '',
				'name'       => '',
				'label'      => '',
				'open'       => true,
				'conditions' => null,
				'items'      => array_map( static fn( $key ) => array( 'field' => (string) $key ), array_keys( $group['fields'] ) ),
			),
		);
	}
	$plain = array();
	foreach ( $group['fields'] as $key => $field ) {
		$resolved = resolve_field( $field );
		if ( ( '' === $resolved['component'] || array() !== $resolved['problems'] ) && isset( DATAVIEWS_TYPES[ $field['type'] ] ) ) {
			$plain[ (string) $key ] = array(
				'label'          => is_string( $field['label'] ?? null ) ? $field['label'] : (string) $key,
				'help'           => is_string( $resolved['options']['help'] ?? null ) ? $resolved['options']['help'] : '',
				'attribute_type' => $field['type'],
				'enum'           => is_array( $field['enum'] ?? null ) ? array_values( $field['enum'] ) : null,
				'required'       => true === ( $resolved['options']['required'] ?? false ),
				WIDTH_OPTION     => $resolved['options'][ WIDTH_OPTION ] ?? 0,
			);
		}
	}
	return array(
		'title'    => $group['title'],
		'style'    => $group['style'] ?? 'plain',
		'sections' => $sections,
		'plain'    => (object) $plain,
	);
}

/**
 * Groups at "main" sit in core's meta box area below the content, the one place the block editor keeps for it. The box
 * holds a mount point only; the editor draws the same controls into it, so the value goes the sidebar's way (the post's
 * meta over REST).
 */
function main_meta_boxes( string $post_type ): void {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! function_exists( 'add_meta_box' ) || ! is_object( $screen ) || ! method_exists( $screen, 'is_block_editor' ) || ! $screen->is_block_editor() ) {
		return;
	}
	foreach ( post_groups()[ $post_type ] ?? array() as $name => $group ) {
		if ( 'main' !== group_position( $post_type, $group ) ) {
			continue;
		}
		$id = group_id( (string) $name );
		add_meta_box(
			$id,
			// Core prints it as HTML, and in Preferences as text, where a full escape would show "&amp;".
			'' !== $group['title'] ? str_replace( '<', '&lt;', $group['title'] ) : ( function_exists( '__' ) ? __( 'Fields', 'easy-fields' ) : 'Fields' ),
			static function () use ( $id ): void {
				echo '<div class="unleashwp-post-main" id="' . esc_attr( $id . '-main' ) . '"></div>';
			},
			$post_type,
			'normal',
			'high',
			array(
				'__block_editor_compatible_meta_box' => true,
				'__back_compat_meta_box'             => false,
			)
		);
	}
}

// What the post editor opens in place of the post: patterns, templates, menus, an image's details.
const EDITED_IN_PLACE = array( 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'attachment' );

/** The post type of an editor screen that has groups of its own, or ''. */
function post_editor_type(): string {
	if ( ! function_exists( 'wp_register_entity_fields' ) || ! function_exists( 'get_current_screen' ) ) {
		return '';
	}
	$screen = get_current_screen();
	$type   = is_object( $screen ) && is_string( $screen->post_type ?? null ) ? $screen->post_type : '';
	return isset( post_groups()[ $type ] ) ? $type : '';
}

/** @return list<array<string,array<string,mixed>>> the fields of every group this editor may draw */
function post_editor_fields(): array {
	$type = post_editor_type();
	$out  = array();
	foreach ( '' === $type ? array() : array_unique( array_merge( array( $type ), EDITED_IN_PLACE ) ) as $one ) {
		$out = array_merge( $out, array_column( post_groups()[ $one ] ?? array(), 'fields' ) );
	}
	return $out;
}

function post_editor_assets(): void {
	$type = post_editor_type();
	if ( '' === $type ) {
		return;
	}
	wp_enqueue_script( SCRIPT );
	add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\form_controls_assets', 999 );
	// Core fires this one later on the same screen.
	add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\form_controls_assets', 999 );
	if ( in_array( 'rows', array_column( post_groups()[ $type ], 'style' ), true ) ) {
		add_filter( 'admin_body_class', static fn( $classes ) => $classes . ' unleashwp-rows' );
	}
	$json       = wp_json_encode( (object) entity_editor_data(), JSON_HEX_TAG | JSON_HEX_AMP );
	$conditions = wp_json_encode( (object) entity_conditions(), JSON_HEX_TAG | JSON_HEX_AMP );
	$layout     = wp_json_encode( (object) entity_layout(), JSON_HEX_TAG | JSON_HEX_AMP );
	wp_add_inline_script( SCRIPT, 'window.unleashwp = window.unleashwp || {}; window.unleashwp.entityFields = ' . ( false === $json ? '{}' : $json ) . '; window.unleashwp.entityConditions = ' . ( false === $conditions ? '{}' : $conditions ) . '; window.unleashwp.entityLayout = ' . ( false === $layout ? '{}' : $layout ) . ';', 'before' );
	wp_enqueue_script( 'wp-plugins' );
	wp_enqueue_script( 'wp-editor' );
	$type_json = wp_json_encode( $type );
	// After every script ran, so the post editor's scripts exist.
	wp_add_inline_script( SCRIPT, '( function ( start ) { "loading" === document.readyState ? document.addEventListener( "DOMContentLoaded", start ) : start(); }( function () { var f = window.unleashwp && window.unleashwp.fields; f && f.postPanels && f.postPanels( ' . ( false === $type_json ? '""' : $type_json ) . ' ); } ) );' );
}

function refused_note(): void {
	if ( ! function_exists( 'get_current_screen' ) || ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$screen  = get_current_screen();
	$type    = is_object( $screen ) && is_string( $screen->post_type ?? null ) ? $screen->post_type : '';
	$refused = refused_fields()[ $type ] ?? array();
	if ( array() === $refused || ! wp_script_is( SCRIPT, 'enqueued' ) ) {
		return;
	}
	/* translators: %s: the names of the fields that are not shown */
	$text  = __( 'Rename %s so it can be shown here: another field already stores values under this name.', 'easy-fields' );
	$names = wp_json_encode( implode( ', ', $refused ), JSON_HEX_TAG | JSON_HEX_AMP );
	wp_add_inline_script( SCRIPT, '( function ( wp, root ) { var text = ( root.texts || {} ).keyClash || ' . wp_json_encode( $text, JSON_HEX_TAG | JSON_HEX_AMP ) . '; text && wp.data && wp.data.dispatch( "core/notices" ).createNotice( "warning", wp.i18n.sprintf( text, ' . $names . ' ), { id: "unleashwp-row-clash" } ); }( window.wp, window.unleashwp || {} ) );' );
}

/**
 * The fields of a post whose stored value the editor cannot show. They look empty but are not, so the required check
 * leaves them alone, as on an options page.
 *
 * @return list<string>
 */
function unshown_fields( string $type, int $post_id ): array {
	$names = array();
	foreach ( post_groups()[ $type ] ?? array() as $group ) {
		foreach ( $group['fields'] as $key => $field ) {
			if ( null === shown_now( $field, $post_id, (string) $key ) && null !== stored_raw( $post_id, (string) $key ) ) {
				$names[] = (string) $key;
			}
		}
	}
	return $names;
}

// The editor reads it from the post it loaded or saved; see unleashwp_skipped in say_skipped().
function say_unshown( mixed $response, mixed $handler, mixed $request ): mixed {
	if ( ! is_object( $request ) || ! $response instanceof \WP_REST_Response || ! method_exists( $request, 'get_route' ) ) {
		return $response;
	}
	$type = rest_post_type( (string) $request->get_route() );
	$data = $response->get_data();
	if ( '' === $type || ! is_array( $data ) || ! is_int( $data['id'] ?? null ) || ! is_array( $data['meta'] ?? null ) ) {
		return $response;
	}
	// Only the editor's answer: core gives context=edit to someone who may edit the post, and names no key it left out.
	if ( 'edit' !== ( method_exists( $request, 'get_param' ) ? $request->get_param( 'context' ) : null ) ) {
		return $response;
	}
	$names = array_values( array_filter( unshown_fields( $type, $data['id'] ), static fn( string $key ): bool => array_key_exists( $key, $data['meta'] ) ) );
	$response->set_data( $data + array( 'unleashwp_unshown' => $names ) );
	return $response;
}

function post_fields_hooks(): void {
	add_action( 'init', __NAMESPACE__ . '\\register_group_meta', 999 );
	add_action( 'wp_loaded', __NAMESPACE__ . '\\register_group_meta' );
	add_action( 'init', __NAMESPACE__ . '\\entity_hooks', 999 );
	add_action( 'wp_entity_fields_api_init', __NAMESPACE__ . '\\register_entity_fields' );
	add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\post_editor_assets' );
	add_action( 'add_meta_boxes', __NAMESPACE__ . '\\main_meta_boxes', 10, 1 );
	// After the library enqueued its script (100) and the plugin its texts (101).
	add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\refused_note', 102 );
	add_action( 'wp_restore_post_revision', __NAMESPACE__ . '\\hold_untouched', 9, 2 );
	add_filter( 'update_post_metadata', __NAMESPACE__ . '\\clean_revision_meta', 9, 5 );
	add_filter( 'add_post_metadata', __NAMESPACE__ . '\\clean_revision_meta', 9, 5 );
	add_action( 'wp_restore_post_revision', __NAMESPACE__ . '\\release_held', 11, 0 );
	add_filter( 'rest_prepare_revision', __NAMESPACE__ . '\\rest_revision', 10, 2 );
	add_filter( 'update_post_metadata', __NAMESPACE__ . '\\keep_stored', 10, 4 );
	add_filter( 'add_post_metadata', __NAMESPACE__ . '\\keep_stored', 10, 4 );
	add_filter( 'delete_post_metadata', __NAMESPACE__ . '\\keep_stored', 10, 4 );
	add_filter( 'update_post_metadata_by_mid', __NAMESPACE__ . '\\keep_stored_by_mid', 10, 4 );
	add_filter( 'update_post_metadata', __NAMESPACE__ . '\\store_nothing', 11, 5 );
	add_filter( 'add_post_metadata', __NAMESPACE__ . '\\store_nothing', 11, 4 );
	add_filter( 'is_protected_meta', __NAMESPACE__ . '\\protect_meta', 10, 3 );
	add_filter( 'block_bindings_source_value', __NAMESPACE__ . '\\bound_meta', 10, 4 );
	add_filter( 'rest_post_dispatch', __NAMESPACE__ . '\\connectable_meta', 10, 3 );
	add_filter( 'rest_request_before_callbacks', __NAMESPACE__ . '\\drop_empty_numbers', 10, 3 );
	// After the empty numbers are dropped, so a left-out key is not a write.
	add_filter( 'rest_request_before_callbacks', __NAMESPACE__ . '\\check_meta_write', 11, 3 );
	add_filter( 'rest_request_after_callbacks', __NAMESPACE__ . '\\say_skipped', 10, 3 );
	add_filter( 'rest_request_after_callbacks', __NAMESPACE__ . '\\say_unshown', 10, 3 );
	// Last, so the ID noted is the one core cleans for. A plugin with fields on other objects hooks it for those.
	add_filter( 'get_object_subtype_post', __NAMESPACE__ . '\\note_written_object', PHP_INT_MAX, 2 );
}

/**
 * A write the type's accepts turns down. Reads never ask.
 *
 * @param array<string,mixed>|null $type
 * @param mixed                    $clean
 * @param array<string,mixed>      $options
 */
function refused( ?array $type, $clean, array $options ): bool {
	return null !== ( $type['accepts'] ?? null ) && true !== call_user_func( $type['accepts'], $clean, $options );
}
