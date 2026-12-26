<?php
// Core's own list for field groups. src/screen.jsx draws the edit screen and saves over REST.

declare(strict_types=1);

namespace EasyFields\Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT = 'easy-fields-screen';

function on_edit_screen(): bool {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	return 'post' === $screen?->base && POST_TYPE === $screen->post_type;
}

// Outside core's form, so the bar spans the page and stays in view.
function bar(): void {
	if ( on_edit_screen() ) {
		echo '<div id="easy-fields-bar"></div>';
	}
}
add_action( 'in_admin_header', __NAMESPACE__ . '\\bar' );

// No boxes to arrange or to hide.
add_filter( 'screen_options_show_screen', static fn( $show ) => $show && ! on_edit_screen() );
add_filter( 'get_user_option_screen_layout_' . POST_TYPE, static fn(): int => 1 );

function form( \WP_Post $post ): void {
	if ( POST_TYPE !== $post->post_type ) {
		return;
	}
	$is_new = 'auto-draft' === $post->post_status;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only fills the form; nothing is stored before Save
	$source = $is_new && isset( $_GET[ COPY ] ) ? absint( wp_unslash( $_GET[ COPY ] ) ) : 0;
	$copy   = $source ? copied( $source ) : null;
	foreach ( null === $copy ? array() : stored( $source )['fields'] as $at => $field ) {
		$copy['fields'][ $at ]['from'] = $field['name'];
	}
	$categories = type_categories();
	$data   = array(
		'source' => null === $copy ? 0 : $source,
		'list'   => admin_url( 'edit.php?post_type=' . POST_TYPE ),
		/* translators: %s: the name of the field group that is copied */
		'copied' => null === $copy ? null : sprintf( __( '%s (Copy)', 'easy-fields' ), typed_name( $source ) ),
		'fields' => array_map( '\\UnleashWP\\Fields\\form_descriptors', form_fields( null === $copy ? $post->ID : $source ) ),
		'categories' => array_values( array_map( static fn( array $category ): array => array( 'label' => $category['label'], 'types' => array_keys( $category['types'] ) ), $categories ) ),
		'icons'  => (object) array_filter( array_map( static fn( array $type ): ?string => $type['icon'] ?? null, array_merge( ...array_values( array_column( $categories, 'types' ) ) ) ) ),
		'theme'  => __( 'Your theme shows this field.', 'easy-fields' ),
		'settings' => array_keys( array_filter( settings(), static fn( array $one ): bool => false !== ( $one['offered'] ?? true ) ) ),
		'locked' => array(
			'name' => __( 'Cannot be changed after saving.', 'easy-fields' ),
			'type' => __( 'Locked, as it already has content.', 'easy-fields' ),
			'text' => __( 'Only text types fit the existing content.', 'easy-fields' ),
		),
	);
	$data   = ( null === $copy ? array() : array( 'group' => $copy ) ) + $data + state( $post );
	echo '<div id="easy-fields-screen"></div>';
	wp_add_inline_script( SCRIPT, 'window.easyFieldsScreen = ' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
}

add_action( 'edit_form_after_title', __NAMESPACE__ . '\\form' );

/**
 * The form is made of our own fields: those of the group, and those each of its fields is described with.
 *
 * @return array{group:array<string,array<string,mixed>>,field:array<string,array<string,mixed>>}
 */
function form_fields( int $post_id ): array {
	$places = places();
	$types  = type_labels();
	foreach ( stored( $post_id )['fields'] ?? array() as $one ) {
		$types[ $one['type'] ] ??= $one['type'];
	}
	foreach ( stored( $post_id )['post_types'] ?? array() as $type ) {
		/* translators: %s: the name of a post type */
		$places[ $type ] ??= sprintf( __( '%s (not available)', 'easy-fields' ), $type );
	}
	$group = array(
		'post_types' => array( 'type' => 'checkbox', 'label' => __( 'Post types', 'easy-fields' ), 'choices' => $places ),
		'position'   => array(
			'type'    => 'radio',
			'label'   => __( 'Position', 'easy-fields' ),
			'choices' => array( 'sidebar' => __( 'Sidebar', 'easy-fields' ), 'main' => __( 'Meta box', 'easy-fields' ), 'modal' => __( 'Window', 'easy-fields' ) ),
		),
		'on'         => array( 'type' => 'true_false', 'label' => __( 'Active', 'easy-fields' ), 'help' => __( 'Shows these fields in the editor.', 'easy-fields' ) ),
	);
	$only  = static fn( array $types ): array => array_map( static fn( string $type ): array => array( array( 'field' => 'type', 'operator' => '==', 'value' => $type ) ), array_values( $types ) );
	$field = array(
		'type'     => array(
			'type'    => 'select',
			'label'   => __( 'Field type', 'easy-fields' ),
			'choices' => $types,
		),
		'label'    => array( 'type' => 'string', 'label' => __( 'Label', 'easy-fields' ) ),
		'name'     => array( 'type' => 'string', 'label' => __( 'Field ID', 'easy-fields' ), 'help' => __( 'Cannot be changed after saving.', 'easy-fields' ) ),
		'help'     => array( 'type' => 'string', 'label' => __( 'Help text', 'easy-fields' ), 'help' => __( 'Shown below the field.', 'easy-fields' ) ),
		'choices'  => array(
			'type'       => 'textarea',
			'label'      => __( 'Choices', 'easy-fields' ),
			'help'       => __( 'One choice per line, such as "red : Red". Later, change only the text after the colon.', 'easy-fields' ),
			'conditions' => $only( CHOICE_TYPES ),
		),
	);
	$added = array();
	foreach ( settings() as $id => $one ) {
		if ( false !== ( $one['offered'] ?? true ) ) {
			$added[ SETTING . $id ] = array( 'conditions' => $only( $one['types'] ) ) + $one['field']();
		}
	}
	$field += $added + array(
		'required' => array( 'type' => 'true_false', 'label' => __( 'Required field', 'easy-fields' ), 'conditions' => $only( array_diff( array_map( 'strval', array_keys( $types ) ), array( 'true_false' ) ) ) ),
		'internal' => array(
			'type'       => 'true_false',
			'label'      => __( 'Internal', 'easy-fields' ),
			'help'       => __( 'Keeps the value private. Otherwise anyone can read it once the post is published.', 'easy-fields' ),
			'conditions' => $only( public_types() ),
		),
	);
	return array_map( static fn( array $fields ): array => \UnleashWP\Fields\field_attributes( $fields )['fields'], compact( 'group', 'field' ) );
}

/** @param list<string> $needs */
function style( string $handle, string $name, array $needs = array() ): void {
	$file = 'build/' . $name . '.css';
	wp_enqueue_style( $handle, plugins_url( $file, EASY_FIELDS_FILE ), $needs, (string) filemtime( dirname( __DIR__ ) . '/' . $file ) );
}

function assets( string $hook ): void {
	if ( POST_TYPE === get_current_screen()?->post_type ) {
		style( 'easy-fields-badge', 'screen-badge' );
	}
	if ( POST_TYPE . '_page_' . TOOLS_PAGE === $hook ) {
		style( 'easy-fields-tools', 'screen-tools' );
	}
	if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || POST_TYPE !== get_current_screen()?->post_type ) {
		return;
	}
	\UnleashWP\Fields\form_assets( array_merge( ...array_values( form_fields( 0 ) ) ) );
	$asset = easy_fields_asset( dirname( __DIR__ ) . '/build/screen.js' );
	wp_enqueue_script( SCRIPT, plugins_url( 'build/screen.js', EASY_FIELDS_FILE ), array_merge( $asset['dependencies'], array( \UnleashWP\Fields\SCRIPT ) ), $asset['version'], true );
	wp_set_script_translations( SCRIPT, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
	style( SCRIPT, 'screen', array( 'wp-components' ) );
	// It would store the title alone, without the fields.
	wp_dequeue_script( 'autosave' );
}
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\assets' );

/** @return array<string,string> */
function columns(): array {
	return array(
		'cb'     => '<input type="checkbox">',
		'title'  => __( 'Name', 'easy-fields' ),
		'places' => __( 'Used in', 'easy-fields' ),
		'fields' => __( 'Fields', 'easy-fields' ),
	);
}
add_filter( 'manage_' . POST_TYPE . '_posts_columns', __NAMESPACE__ . '\\columns' );

function column( string $column, int $post_id ): void {
	$group = stored( $post_id );
	if ( null === $group ) {
		return;
	}
	if ( 'places' === $column ) {
		$places = places();
		echo esc_html( implode( ', ', array_map( static fn( string $type ): string => $places[ $type ] ?? $type, $group['post_types'] ) ) );
		return;
	}
	if ( 'fields' !== $column ) {
		return;
	}
	echo esc_html( implode( ', ', array_column( $group['fields'], 'label' ) ) );
	$lost = 'publish' === get_post_status( $post_id ) ? lost( $post_id ) : array();
	$gone = array_diff( array_column( $lost, 'type', 'label' ), known_types(), array_keys( own_types() ) );
	if ( array() !== $gone ) {
		/* translators: %s: the labels of the fields */
		echo '<p>' . esc_html( sprintf( __( 'Not shown, the plugin with the field type is off: %s.', 'easy-fields' ), implode( ', ', array_keys( $gone ) ) ) ) . '</p>';
	}
	$lost = array_diff( array_column( $lost, 'label' ), array_keys( $gone ) );
	if ( array() !== $lost ) {
		/* translators: %s: the labels of the fields */
		echo '<p>' . esc_html( sprintf( __( 'Not shown, name already used: %s.', 'easy-fields' ), implode( ', ', $lost ) ) ) . '</p>';
	}
}
add_action( 'manage_' . POST_TYPE . '_posts_custom_column', __NAMESPACE__ . '\\column', 10, 2 );

/**
 * @param array<string,string> $states
 * @return array<string,string>
 */
function states( array $states, \WP_Post $post ): array {
	if ( POST_TYPE === $post->post_type && true === ( stored( $post->ID )['off'] ?? false ) ) {
		$states['easy-fields-off'] = '<span class="easy-fields-badge"><span class="dashicons dashicons-hidden" aria-hidden="true"></span>' . esc_html__( 'Inactive', 'easy-fields' ) . '</span>';
	}
	return $states;
}
add_filter( 'display_post_states', __NAMESPACE__ . '\\states', 10, 2 );

/**
 * The fields that do not register: their name went to the theme or a plugin since they were saved, or their type is gone.
 *
 * @return array<string,array<string,mixed>> name => field
 */
function lost( int $post_id ): array {
	$group      = active()[ $post_id ] ?? array( 'post_types' => array() );
	$registered = \UnleashWP\Fields\post_groups();
	$out        = array();
	$fields     = array_column( array_filter( $group['fields'] ?? array(), static fn( $one ): bool => is_array( $one ) && is_string( $one['name'] ?? null ) && is_string( $one['type'] ?? null ) && is_string( $one['label'] ?? null ) ), null, 'name' );
	foreach ( $group['post_types'] as $post_type ) {
		if ( post_type_exists( $post_type ) ) {
			$out += array_diff_key( $fields, $registered[ $post_type ][ group_name( $post_id ) ]['fields'] ?? array() );
		}
	}
	return $out;
}

/**
 * Groups from the theme or a plugin are no posts, so the list links to where they are.
 *
 * @param array<string,string> $views
 * @return array<string,string>
 */
function views( array $views ): array {
	require_once __DIR__ . '/code.php';
	$count = count( from_code() );
	if ( $count > 0 ) {
		$views['from-code'] = sprintf( '<a href="%s">%s <span class="count">(%s)</span></a>', esc_url( admin_url( 'edit.php?post_type=' . POST_TYPE . '&page=' . TOOLS_PAGE ) ), esc_html__( 'Registered', 'easy-fields' ), number_format_i18n( $count ) );
	}
	return $views;
}
add_filter( 'views_edit-' . POST_TYPE, __NAMESPACE__ . '\\views' );

/** Nobody looks for a field group by its month. */
function no_months( bool $off, string $post_type ): bool {
	return $off || POST_TYPE === $post_type;
}
add_filter( 'disable_months_dropdown', __NAMESPACE__ . '\\no_months', 10, 2 );

/**
 * Quick Edit and its bulk form set a status or a slug, which a group does not have.
 *
 * @param array<string,string> $actions
 * @return array<string,string>
 */
function row_actions( array $actions, \WP_Post $post ): array {
	if ( POST_TYPE === $post->post_type ) {
		unset( $actions['inline hide-if-no-js'] );
		if ( 'trash' !== $post->post_status && null !== stored( $post->ID ) ) {
			$copy    = '<a href="' . esc_url( copy_url( $post->ID ) ) . '">' . esc_html__( 'Duplicate', 'easy-fields' ) . '</a>';
			$actions = array_slice( $actions, 0, 1, true ) + array( 'easy-fields-copy' => $copy ) + $actions;
		}
	}
	return $actions;
}
add_filter( 'post_row_actions', __NAMESPACE__ . '\\row_actions', 10, 2 );

/**
 * @param array<string,string> $actions
 * @return array<string,string>
 */
function bulk_actions( array $actions ): array {
	unset( $actions['edit'] );
	return $actions;
}
add_filter( 'bulk_actions-edit-' . POST_TYPE, __NAMESPACE__ . '\\bulk_actions' );
