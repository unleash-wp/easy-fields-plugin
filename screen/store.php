<?php
// Field groups made in the admin: each is a post of its own type, registered like a group from code.

declare(strict_types=1);

namespace EasyFields\Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const POST_TYPE = 'easy_fields_group';
const META      = '_easy_fields_group';

// The published groups in one autoloaded option, so a page view asks the database for nothing more. Rebuilt from the posts.
const OPTION = 'easy_fields_screen_groups';

// "post type, field ID" => its type, also of fields that were removed: their values are still there, and only this type
// fits them.
const SEEN = 'easy_fields_screen_field_types';
// The size from which WordPress itself no longer loads an option on every request.
const AUTOLOAD_MAX = 150000;

const TYPES = array( 'string', 'textarea', 'wysiwyg', 'number', 'email', 'tel', 'url', 'link', 'select', 'radio', 'button_group', 'checkbox', 'true_false', 'image', 'file', 'oembed', 'color', 'date_picker', 'date_time_picker', 'time_picker' );

const CHOICE_TYPES = array( 'select', 'radio', 'button_group', 'checkbox' );

// Their stored value is text a block can show through core's post meta binding. The theme shows the others, so the form
// offers no switch for visitors there and they never become public.
const TEXT_TYPES = array( 'string', 'textarea', 'number', 'email', 'tel', 'url', 'link', 'select', 'radio', 'button_group' );

// Before the ID of an added setting, so it cannot meet a control of the form.
const SETTING = 'setting-';

/** Off with add_filter( 'easy_fields_show_screen', '__return_false' ). The groups keep working. */
function shown(): bool {
	return (bool) apply_filters( 'easy_fields_show_screen', true );
}

/**
 * Visitors never see our labels, and the first one would load the whole translation file for each of them. Who signs in
 * later than init (an application password, WP-CLI without --user) gets core's labels.
 */
function shows_labels(): bool {
	// The admin bar offers a new group on the site itself too.
	return is_admin() || is_user_logged_in();
}

/** @return array<string,string> */
function labels(): array {
	return array(
		'name'               => __( 'Field groups', 'easy-fields' ),
		'singular_name'      => __( 'Field group', 'easy-fields' ),
		'menu_name'          => 'Easy Fields',
		// Short, so the menu keeps each on one line in German too.
		'all_items'          => __( 'All groups', 'easy-fields' ),
		'add_new'            => __( 'Add group', 'easy-fields' ),
		'add_new_item'       => __( 'Add group', 'easy-fields' ),
		'new_item'           => __( 'New field group', 'easy-fields' ),
		'edit_item'          => __( 'Edit field group', 'easy-fields' ),
		'search_items'       => __( 'Search field groups', 'easy-fields' ),
		'not_found'          => __( 'No field groups yet.', 'easy-fields' ),
		'not_found_in_trash' => __( 'No field groups in the Trash.', 'easy-fields' ),
	);
}

function register_type(): void {
	register_post_type(
		POST_TYPE,
		array(
			'labels'        => shows_labels() ? labels() : array( 'name' => 'Field groups' ),
			'public'        => false,
			'show_ui'       => shown(),
			'menu_icon'     => is_admin() ? menu_icon() : null,
			'menu_position' => 80,
			'supports'      => array( 'title' ),
			'rewrite'       => false,
			'query_var'     => false,
			'capabilities'  => array_fill_keys( array( 'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'delete_posts', 'publish_posts', 'read_private_posts', 'create_posts' ), 'manage_options' ),
		)
	);
}
add_action( 'init', __NAMESPACE__ . '\\register_type' );

/** The Easy Fields icon in one colour: two fields and a button with a check. Core paints only the fill of a menu icon. */
function menu_icon(): string {
	$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="#a7aaad" fill-rule="evenodd" d="M3 1h14a1 1 0 0 1 1 1v4a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V2a1 1 0 0 1 1-1zm.25 1.25v3.5h13.5v-3.5zM4.5 3h1.25v2H4.5zM3 8h14a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1zm.25 1.25v2.5h13.5v-2.5zM4.5 10h7v1h-7zM3 14h14a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1v-3a1 1 0 0 1 1-1zm5.25 1.75-.75.75 1.75 1.75 3.25-3.25-.75-.75-2.5 2.5z"/></svg>';
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- core takes an SVG menu icon only as a base64 data URI
	return 'data:image/svg+xml;base64,' . base64_encode( $svg );
}

/** An import or a filter can hand over anything. The title is the post's own, so what is stored for it has none. */
function has_shape( mixed $group, bool $titled = true ): bool {
	return is_array( $group ) && is_array( $group['post_types'] ?? null ) && is_array( $group['fields'] ?? null ) && ( ! $titled || is_string( $group['title'] ?? null ) );
}

/** @return array<string,mixed>|null what is stored for a group, without its title */
function stored( int $post_id ): ?array {
	$group = get_post_meta( $post_id, META, true );
	if ( ! has_shape( $group, false ) ) {
		return null;
	}
	// An import can hold anything, and one broken field must not keep the screen from opening.
	$group['post_types'] = array_values( array_filter( $group['post_types'], 'is_string' ) );
	$group['fields']     = array_values(
		array_filter(
			$group['fields'],
			static fn( $field ): bool => is_array( $field ) && is_string( $field['name'] ?? null ) && is_string( $field['type'] ?? null ) && is_string( $field['label'] ?? null ) && is_array( $field['choices'] ?? array() )
		)
	);
	return $group;
}

/**
 * An import can hold anything, so only what is a field counts.
 *
 * @param ?array<string,mixed> $group
 * @return array<string,string> name => type
 */
function field_types( ?array $group ): array {
	$fields = array_filter( $group['fields'] ?? array(), static fn( $field ): bool => is_array( $field ) && is_string( $field['name'] ?? null ) && is_string( $field['type'] ?? null ) );
	return array_column( $fields, 'type', 'name' );
}

/** The database compares meta keys without case: "Notes" and "notes" would share one value, internal or not. */
function key( string $name ): string {
	return strtolower( $name );
}

/**
 * Runs $do while no other request saves a group. After ten seconds it goes ahead, as does a database without such locks.
 *
 * @template T
 * @param callable():T $do
 * @return T
 */
function alone( callable $do ): mixed {
	global $wpdb;
	static $deep = 0;
	$name = 'easy_fields_' . md5( DB_NAME . $wpdb->options );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock of the database; nothing is read from a table.
	if ( 0 === $deep++ ) {
		$wpdb->query( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $name ) );
	}
	try {
		return $do();
	} finally {
		if ( 0 === --$deep ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		}
	}
	// phpcs:enable
}

function sync(): void {
	alone( __NAMESPACE__ . '\\sync_now' );
}

function sync_now(): void {
	$groups = array();
	$ids    = get_posts(
		array(
			'post_type'     => POST_TYPE,
			'post_status'   => 'publish',
			'numberposts'   => -1,
			'orderby'       => 'ID',
			'order'         => 'ASC',
			'fields'        => 'ids',
			'cache_results' => false,
		)
	);
	// Another request may have saved since this one read them.
	wp_cache_delete_multiple( $ids, 'posts' );
	wp_cache_delete_multiple( $ids, 'post_meta' );
	wp_cache_delete_multiple( array( 'alloptions', 'notoptions', OPTION, SEEN ), 'options' );
	_prime_post_caches( $ids, false );
	foreach ( $ids as $id ) {
		$group = stored( $id );
		if ( null !== $group ) {
			$groups[ $id ] = array( 'title' => get_post( $id )->post_title ) + $group;
		}
	}
	$first = false === get_option( OPTION );
	$seen = get_option( SEEN );
	$seen = is_array( $seen ) ? $seen : array();
	// Those stored until now too: what this save removes is no longer in the new ones.
	$before = groups();
	foreach ( array_merge( array_values( $before ), array_values( $groups ) ) as $group ) {
		foreach ( array_filter( $group['post_types'], 'is_string' ) as $post_type ) {
			foreach ( field_types( $group ) as $name => $type ) {
				$seen[ $post_type . ' ' . $name ] = $type;
			}
		}
	}
	update_option( SEEN, $seen, false );
	// Read on every request, so loaded with the others while it is small; above that it costs one query of its own.
	update_option( OPTION, $groups, strlen( maybe_serialize( $groups ) ) <= AUTOLOAD_MAX );
	if ( $first ) {
		return;
	}
	foreach ( $groups as $id => $group ) {
		if ( ( $before[ $id ] ?? null ) !== $group ) {
			do_action( 'easy_fields_group_saved', $id, $group );
		}
	}
	foreach ( array_keys( array_diff_key( $before, $groups ) ) as $id ) {
		do_action( 'easy_fields_group_removed', $id, $before[ $id ] );
	}
}
add_action( 'save_post_' . POST_TYPE, __NAMESPACE__ . '\\sync', 20, 0 );

/** @param mixed $post */
function sync_deleted( int $post_id, $post ): void {
	if ( $post instanceof \WP_Post && POST_TYPE === $post->post_type ) {
		sync();
	}
}
add_action( 'after_delete_post', __NAMESPACE__ . '\\sync_deleted', 10, 2 );

// The WordPress Importer adds the meta after the post, and past the form's checks.
function sync_meta( mixed $meta_id, mixed $post_id, mixed $key ): void {
	if ( META !== $key ) {
		return;
	}
	require_once __DIR__ . '/check.php';
	$group = stored( (int) $post_id );
	$safe  = null === $group || checked() === $group ? $group : keep_internal( $group, (int) $post_id );
	if ( $safe !== $group ) {
		// Comes back here with nothing left to change.
		update_post_meta( (int) $post_id, META, wp_slash( $safe ) );
		return;
	}
	// Core clears this only after the hook, and a persistent object cache would hand out the old title.
	clean_post_cache( (int) $post_id );
	sync();
}
add_action( 'added_post_meta', __NAMESPACE__ . '\\sync_meta', 10, 3 );
add_action( 'updated_post_meta', __NAMESPACE__ . '\\sync_meta', 10, 3 );

// Core restores as a draft, which would leave the fields away until someone publishes the group again.
function restore_status( string $status, int $post_id, string $before ): string {
	return POST_TYPE === get_post_type( $post_id ) ? $before : $status;
}
add_filter( 'wp_untrash_post_status', __NAMESPACE__ . '\\restore_status', 10, 3 );

/** @return array<int,array<string,mixed>> post ID => title, post_types, position, fields */
function groups(): array {
	$stored = get_option( OPTION );
	return array_filter(
		is_array( $stored ) ? $stored : array(),
		static fn( $group, $id ): bool => is_int( $id ) && has_shape( $group ),
		ARRAY_FILTER_USE_BOTH
	);
}

/** @return array<int,array<string,mixed>> the groups as they register, after code had its say */
function active(): array {
	$out = array();
	foreach ( groups() as $id => $group ) {
		$group = apply_filters( 'easy_fields_screen_group', $group, $id );
		if ( has_shape( $group ) ) {
			$out[ $id ] = $group;
		}
	}
	return $out;
}

function group_name( int $id ): string {
	return 'screen-' . $id;
}

/**
 * A line of the form: "red : Dark red" stores red and shows Dark red, "Red" does both.
 *
 * @return array{value:string,label:string}
 */
function choice( string $line ): array {
	$parts = array_map( 'trim', explode( ' : ', $line, 2 ) );
	$pair  = 2 === count( $parts ) && '' !== $parts[0] && '' !== $parts[1];
	return array( 'value' => $pair ? $parts[0] : $line, 'label' => $pair ? $parts[1] : $line );
}

// A block bound to a choice prints what is stored; a visitor should read its label. A link or an ID needs the value.
function choice_label( mixed $value, mixed $source = '', mixed $args = array(), mixed $block = null, mixed $attribute = '' ): mixed {
	$key = is_array( $args ) ? ( $args['key'] ?? null ) : null;
	if ( 'core/post-meta' !== $source || ! is_string( $value ) || ! is_string( $key ) || ! $block instanceof \WP_Block || ! in_array( $attribute, array( 'content', 'text', 'alt', 'title', 'caption' ), true ) ) {
		return $value;
	}
	$groups = \UnleashWP\Fields\post_groups()[ (string) get_post_type( (int) ( $block->context['postId'] ?? 0 ) ) ] ?? array();
	foreach ( array_keys( groups() ) as $id ) {
		foreach ( $groups[ group_name( $id ) ]['fields'][ $key ][ \UnleashWP\Fields\MARKER ]['choices'] ?? array() as $choice ) {
			if ( $choice['value'] === $value ) {
				return $choice['label'];
			}
		}
	}
	return $value;
}
add_filter( 'block_bindings_source_value', __NAMESPACE__ . '\\choice_label', 20, 5 );

/**
 * More settings a field can have in the form. The form has none of its own here: the filter adds them.
 *
 * @param ?bool $hold True keeps the answer until false: registering asks for it once per field, on every page view.
 * @return array<string,array{types:list<string>,field:callable,check:callable,option?:string,give?:callable,renamed?:callable,offered?:bool}>
 */
function settings( ?bool $hold = null ): array {
	static $held = null;
	if ( false === $hold ) {
		$held = null;
		return array();
	}
	if ( null !== $held ) {
		return $held;
	}
	/**
	 * Add settings to the fields of the form.
	 *
	 * @param array $settings ID => array( 'types' => field types that have it, also types the form does not know by itself, 'field' => callable, the control as a field, 'check' => callable( $value, $field, $context ): the clean value, null for none or a WP_Error, 'option' => the option of the field it sets, default the ID, 'give' => callable( $clean value ): what the option gets, 'renamed' => callable( $value, $names ) for one that names other fields: the value in a copy, $names is old => new, 'keys' => callable, for a list: the names a row of it takes, told by list-field-groups, 'offered' => false keeps stored values working and leaves the control out ). $context on a save: 'names' of the group's fields and what was 'stored'.
	 */
	$settings = apply_filters( 'easy_fields_screen_settings', array() );
	$settings = array_filter(
		is_array( $settings ) ? $settings : array(),
		static fn( $one, $id ): bool => 1 === preg_match( '/^[a-z][a-z0-9_]*$/', (string) $id ) && is_array( $one ) && is_array( $one['types'] ?? null ) && is_callable( $one['field'] ?? null ) && is_callable( $one['check'] ?? null ),
		ARRAY_FILTER_USE_BOTH
	);
	$held = true === $hold ? $settings : null;
	return $settings;
}

/**
 * The types visitors can be shown without a template. An image or a date needs a binding source of its own, so whoever
 * brings one adds them.
 *
 * @return list<string>
 */
function public_types(): array {
	/**
	 * More field types whose values a field group may show to visitors.
	 *
	 * @param list<string> $types
	 */
	$types = apply_filters( 'easy_fields_screen_public_types', TEXT_TYPES );
	return is_array( $types ) ? array_values( array_unique( array_merge( TEXT_TYPES, array_filter( $types, 'is_string' ) ) ) ) : TEXT_TYPES;
}

/** @return list<string> the types a stored field can have, without those of the theme and other plugins */
function known_types(): array {
	return array_values( array_unique( array_merge( TYPES, ...array_values( array_column( settings(), 'types' ) ) ) ) );
}

/**
 * Each check sees the settings before it, so a maximum can look at the minimum.
 *
 * @param array<string,mixed> $field
 * @param array<mixed>        $values
 * @param array{names?:list<mixed>,stored?:array<string,mixed>} $context
 * @return array{settings:array<string,mixed>,errors:array<string,\WP_Error>}
 */
function check_settings( array $field, array $values, array $context = array() ): array {
	$good   = array();
	$errors = array();
	foreach ( array() === $values ? array() : settings() as $id => $one ) {
		if ( ! array_key_exists( $id, $values ) || ! in_array( $field['type'], $one['types'], true ) ) {
			continue;
		}
		$value = $one['check']( $values[ $id ], array( 'settings' => $good ) + $field, array( 'stored' => $context['stored'][ $id ] ?? null ) + $context );
		if ( is_wp_error( $value ) ) {
			$errors[ $id ] = $value;
		} elseif ( null !== $value ) {
			$good[ $id ] = $value;
		}
	}
	return array( 'settings' => $good, 'errors' => $errors );
}

/**
 * A stored field as code would write it.
 *
 * @param array<string,mixed> $field
 * @param bool                $checked Its settings come from their check, as those of a field inside a list do.
 * @return array<string,mixed>
 */
function definition( array $field, bool $checked = false ): array {
	$out = array_intersect_key( $field, array_flip( array( 'type', 'label', 'help', 'required', 'public', 'choices' ) ) );
	// The form checks this too, but an import or another plugin can write the meta directly.
	$out['public'] = true === ( $field['public'] ?? false ) && in_array( $field['type'], public_types(), true );
	if ( is_array( $out['choices'] ?? null ) ) {
		$out['choices'] = array_map( __NAMESPACE__ . '\\choice', array_values( array_filter( $out['choices'], 'is_string' ) ) );
	}
	// Without an empty choice an optional field could never be cleared.
	if ( in_array( $field['type'], array( 'select', 'radio', 'button_group' ), true ) && true !== ( $field['required'] ?? false ) ) {
		$out['allow_null'] = true;
	}
	// A theme without a palette would offer no color at all; theme.json can still forbid custom ones.
	if ( 'color' === $field['type'] ) {
		$out['custom'] = true;
	}
	// Checked once more, as an import can write the meta directly.
	$stored = is_array( $field['settings'] ?? null ) ? $field['settings'] : array();
	if ( array() !== $stored ) {
		require_once __DIR__ . '/check.php';
		$all = settings();
		foreach ( $checked ? $stored : check_settings( $field, $stored )['settings'] as $id => $value ) {
			$out[ $all[ $id ]['option'] ?? $id ] = isset( $all[ $id ]['give'] ) ? $all[ $id ]['give']( $value ) : $value;
		}
	}
	return $out;
}

/**
 * @param array<string,mixed> $group
 * @return array<string,array<string,mixed>>
 */
function definitions( array $group ): array {
	$out   = array();
	$known = known_types();
	foreach ( $group['fields'] as $field ) {
		if ( is_array( $field ) && is_string( $field['name'] ?? null ) && is_string( $field['label'] ?? null ) && is_string( $field['type'] ?? null ) && ( in_array( $field['type'], $known, true ) || str_contains( $field['type'], '/' ) ) ) {
			// Nobody can fill in what the editor does not show.
			$required = true === ( $field['required'] ?? false ) && ! is_off( $group, $field );
			$out[ $field['name'] ] = definition( array( 'required' => $required ) + $field );
		}
	}
	return $out;
}

/**
 * @param array<string,mixed> $group
 * @param array<string,mixed> $field
 */
function is_off( array $group, array $field ): bool {
	return true === ( $group['off'] ?? false ) || true === ( $field['off'] ?? false );
}

/**
 * Takes what is switched off out of the editor's form. It stays registered in every other request, so the site and the
 * theme show its values as before. Runs after core preloaded the post.
 */
function hide_off(): void {
	// An editor on the site itself fires the hook too.
	if ( ! is_admin() ) {
		return;
	}
	$hidden = array();
	foreach ( active() as $id => $group ) {
		$hidden[ group_name( $id ) ] = array_column( array_filter( $group['fields'], static fn( $field ): bool => is_array( $field ) && is_off( $group, $field ) ), 'name', 'name' );
	}
	if ( array() === array_filter( $hidden ) ) {
		return;
	}
	$all = \UnleashWP\Fields\post_groups();
	\UnleashWP\Fields\post_groups( null, null, true );
	foreach ( $all as $post_type => $by_name ) {
		foreach ( $by_name as $name => $group ) {
			$group['fields'] = array_diff_key( $group['fields'], $hidden[ $name ] ?? array() );
			if ( array() !== $group['fields'] ) {
				\UnleashWP\Fields\post_groups( (string) $post_type, array( 'name' => (string) $name ) + $group );
			}
		}
	}
}
add_action( 'add_meta_boxes', __NAMESPACE__ . '\\hide_off', 0, 0 );
add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\hide_off', 0 );

/**
 * Of two IDs that differ only in capitals the first registers; an import can bring the second one. The database takes
 * both for one key, so this also holds against a key of another plugin and the stored keys of rows. The library itself
 * refuses the same spelling and says so.
 *
 * @param array<string,array<string,mixed>> $fields
 * @return array<string,array<string,mixed>>
 */
function without_twins( array $fields, string $post_type ): array {
	$first = array();
	$holds = array();
	foreach ( \UnleashWP\Fields\post_groups()[ $post_type ] ?? array() as $group ) {
		foreach ( $group['fields'] as $name => $field ) {
			$first[ key( (string) $name ) ] ??= $name;
			$holds[ key( (string) $name ) ] ??= \UnleashWP\Fields\composite( $field );
		}
	}
	foreach ( array_keys( get_registered_meta_keys( 'post', $post_type ) + get_registered_meta_keys( 'post' ) ) as $name ) {
		if ( \UnleashWP\Fields\foreign_meta( $post_type, (string) $name ) ) {
			$first[ key( (string) $name ) ] ??= $name;
		}
	}
	$out = array();
	foreach ( $fields as $name => $field ) {
		$name = (string) $name;
		$low  = key( $name );
		$rows = \UnleashWP\Fields\composite( $field );
		if ( $name !== ( $first[ $low ] ??= $name ) || ( $name !== $low && null !== \UnleashWP\Fields\key_clash( $low, $rows, $holds ) ) ) {
			continue;
		}
		$holds[ $low ] ??= $rows;
		$out[ $name ]    = $field;
	}
	return $out;
}

const POSITIONS = array( 'sidebar', 'main', 'modal' );

/** @param array<string,mixed> $group */
function position( array $group ): string {
	return in_array( $group['position'] ?? null, POSITIONS, true ) ? $group['position'] : 'sidebar';
}

function register(): void {
	if ( false === get_option( OPTION ) ) {
		sync();
	}
	$groups = active();
	if ( array() === $groups ) {
		return;
	}
	settings( true );
	try {
		foreach ( $groups as $id => $group ) {
			$all = definitions( $group );
			foreach ( array_filter( $group['post_types'], 'is_string' ) as $post_type ) {
				$fields = without_twins( $all, $post_type );
				if ( array() === $fields ) {
					continue;
				}
				easy_fields_register_group(
					$post_type,
					$fields,
					array(
						'title'    => $group['title'],
						'name'     => group_name( $id ),
						'position' => position( $group ),
					)
				);
			}
		}
	} finally {
		settings( false );
	}
}
// Late, so a field of the same name from the theme or a plugin wins; before the library hands the fields to core (999).
add_action( 'init', __NAMESPACE__ . '\\register', 900 );

function load_rest(): void {
	if ( shown() ) {
		require_once __DIR__ . '/check.php';
		routes();
	}
}
add_action( 'rest_api_init', __NAMESPACE__ . '\\load_rest' );

function load_edit(): void {
	if ( shown() ) {
		require_once __DIR__ . '/check.php';
		require_once __DIR__ . '/edit.php';
	}
}
add_action( 'admin_init', __NAMESPACE__ . '\\load_edit' );

/** Core's command palette knows our menu; this adds each group, found by its fields too. */
function commands(): void {
	$groups = groups();
	if ( array() === $groups || ! shown() || ! current_user_can( 'manage_options' ) || ! wp_script_is( 'wp-commands', 'registered' ) ) {
		return;
	}
	$commands = array();
	foreach ( $groups as $id => $group ) {
		$commands[] = array(
			'name'     => 'easy-fields/group-' . $id,
			/* translators: %s: the name of a field group */
			'label'    => sprintf( __( 'Edit field group: %s', 'easy-fields' ), wp_specialchars_decode( $group['title'], ENT_QUOTES ) ),
			'keywords' => array_values( array_filter( array_column( $group['fields'], 'label' ), 'is_string' ) ),
			'url'      => admin_url( 'post.php?post=' . $id . '&action=edit' ),
		);
	}
	wp_enqueue_script( 'easy-fields-commands', plugins_url( 'commands.js', __FILE__ ), array( 'wp-commands', 'wp-data', 'wp-element', 'wp-primitives' ), (string) filemtime( __DIR__ . '/commands.js' ), true );
	wp_add_inline_script( 'easy-fields-commands', 'window.easyFieldsCommands = ' . wp_json_encode( $commands, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
}
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\commands' );

const TOOLS_PAGE = 'easy-fields-tools';

/** Blocks register before core knows the screen, so the address has to say it. */
function on_tools_page(): bool {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only compared, nothing is changed
	return is_admin() && TOOLS_PAGE === sanitize_key( wp_unslash( $_GET['page'] ?? '' ) );
}

/**
 * Notes a block's fields before they become attributes: core draws plain ones itself, and nothing else remembers them.
 */
function note_block( mixed $args, mixed $name = '' ): mixed {
	if ( is_admin() && is_array( $args ) ) {
		$written = is_array( $args['attributes'] ?? null ) ? $args['attributes'] : array();
		$marked  = array_filter( $written, static fn( $attribute ): bool => is_array( $attribute ) && is_array( $attribute[ \UnleashWP\Fields\MARKER ] ?? null ) );
		$fields  = is_array( $args['easy_fields'] ?? null ) ? $args['easy_fields'] : array();
		if ( array() !== $marked || array() !== $fields ) {
			// A field named like an attribute of the block is refused.
			$fields = $marked + array_diff_key( \UnleashWP\Fields\field_attributes( $fields )['fields'], $written );
			// Only the column "Source" of the Tools page reads the files, and a trace for each block costs time.
			block_notes( (string) $name, array( $fields, on_tools_page() ? array_column( ( new \Exception() )->getTrace(), 'file' ) : array() ) );
		}
	}
	return $args;
}

/**
 * @param array{0:array<string,mixed>,1:list<string>}|null $note the fields, and the files that ran, nearest first
 * @return array<string,array{0:array<string,mixed>,1:list<string>}>
 */
function block_notes( ?string $name = null, ?array $note = null ): array {
	static $notes = array();
	if ( null !== $name && null !== $note ) {
		$notes[ $name ] = $note;
	}
	return $notes;
}
add_filter( 'register_block_type_args', __NAMESPACE__ . '\\note_block', 1, 2 );

function tools_menu(): void {
	if ( ! shown() ) {
		return;
	}
	add_submenu_page(
		'edit.php?post_type=' . POST_TYPE,
		__( 'Tools', 'easy-fields' ),
		__( 'Tools', 'easy-fields' ),
		'manage_options',
		TOOLS_PAGE,
		static function (): void {
			require_once __DIR__ . '/code.php';
			tools_page();
		}
	);
}
add_action( 'admin_menu', __NAMESPACE__ . '\\tools_menu' );
