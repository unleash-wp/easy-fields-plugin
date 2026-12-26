<?php
// Abilities (WordPress 6.9+) for an agent to find, read and set field values through the same REST routes as the editor.

declare(strict_types=1);

namespace EasyFields\Abilities;

use UnleashWP\Fields as Lib;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/design.php';
require_once __DIR__ . '/guide.php';
require_once __DIR__ . '/outline.php';
require_once __DIR__ . '/theme-check.php';
require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/post-data.php';
require_once __DIR__ . '/rebuild.php';

const CATEGORY = 'easy-fields';

// MCP sends a result twice (content and structuredContent), so a reply gets about 100 KB at most.
const REPLY_BUDGET = 51200;

// Escaped as JSON a message can reach about 2400 bytes, so envelope_fits() guards the list.
const MESSAGE_MAX = 200;

// More keys are refused before any work, so a reply that names them all still fits.
const KEYS_MAX = 200;

const DEFINITION_TEXT_MAX = 200000;
const DEFINITION_DEPTH    = 20;
const DEFINITION_NODES    = 5000;
const DEFINITION_STRING   = 2000;

const CONTENT_LIMIT = 200;
// Pages of posts the user may not edit that find-usage reads past in one call.
const USAGE_ROUNDS = 20;

// Attributes core adds for block supports; list-blocks leaves them out of the fields.
const SUPPORT_ATTRIBUTES = array( 'align', 'backgroundColor', 'textColor', 'gradient', 'fontSize', 'fontFamily', 'borderColor', 'shadow', 'layout', 'ariaLabel', 'textAlign' );

function api_supported(): bool {
	return function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' );
}

function register_category(): void {
	if ( ! api_supported() ) {
		return;
	}
	wp_register_ability_category(
		CATEGORY,
		array(
			'label'       => __( 'Easy Fields', 'easy-fields' ),
			'description' => __( 'Find the custom fields of posts and options pages, read their values and change them.', 'easy-fields' ),
		)
	);
}

function register(): void {
	if ( ! api_supported() ) {
		return;
	}
	foreach ( definitions() as $name => $args ) {
		$run                      = $args['execute_callback'];
		$schema                   = $args['input_schema'];
		$args['execute_callback'] = guarded( static fn( $input = null ) => with_example( call_user_func( $run, $input ), CATEGORY . '/' . $name, $schema ) );
		// REST answers with what this one throws, too.
		$args['permission_callback'] = guarded( $args['permission_callback'] );
		wp_register_ability( CATEGORY . '/' . $name, $args );
	}
}

/** Core would answer with the words of an exception, whoever asks. */
function guarded( callable $call ): \Closure {
	return static function ( $input = null ) use ( $call ) {
		try {
			return $call( $input );
		} catch ( \Throwable $error ) {
			return stopped( $error );
		}
	};
}

/**
 * @param array<string,mixed> $input
 * @param array<string,mixed> $output
 * @param array{0:bool,1:bool,2:bool} $flags readonly, destructive, idempotent
 * @return array<string,mixed>
 */
function args( string $label, string $description, array $input, array $output, string $execute, string $permission, array $flags ): array {
	$input += array(
		'type'                 => 'object',
		'additionalProperties' => false,
	);
	// Core fills only the top-level default, so a call with no input arrives as null.
	if ( empty( $input['required'] ) ) {
		$input['default'] = array();
	}
	return array(
		'label'               => $label,
		'description'         => $description,
		'category'            => CATEGORY,
		'input_schema'        => $input,
		'output_schema'       => array( 'type' => 'object' ) + $output,
		'execute_callback'    => __NAMESPACE__ . '\\' . $execute,
		'permission_callback' => __NAMESPACE__ . '\\' . $permission,
		'meta'                => array(
			'public'       => true,
			'show_in_rest' => true,
			// Read by the MCP adapter, ignored by core.
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
			'annotations'  => array(
				'readonly'    => $flags[0],
				'destructive' => $flags[1],
				'idempotent'  => $flags[2],
			),
		),
	);
}

/** @return array<string,array<string,mixed>> */
function definitions(): array {
	$post_id  = array(
		'type'        => 'integer',
		'minimum'     => 1,
		'description' => __( 'The ID of the post, page or custom post.', 'easy-fields' ),
	);
	$page     = array(
		'type'        => 'string',
		'pattern'     => '^[A-Za-z0-9_-]{1,100}$',
		'description' => __( 'The slug of the options page, as list-fields names it.', 'easy-fields' ),
	);
	$keys     = array(
		'type'        => 'array',
		'items'       => array(
			'type'      => 'string',
			'maxLength' => 64,
		),
		'maxItems'    => KEYS_MAX,
		'description' => __( 'Only these field keys. Leave it out for every field.', 'easy-fields' ),
	);
	$values   = array(
		'type'          => 'object',
		'maxProperties' => KEYS_MAX,
		// Filter args: ( $text ). A type whose values need more care says so to the assistant.
		'description' => (string) apply_filters( 'easy_fields_ability_values_help', __( 'Field key and new value. Only the keys you send change. Send null to clear a field.', 'easy-fields' ) ),
	);
	$truncated = array(
		'type'        => 'boolean',
		'description' => __( 'True when a list in this reply was cut to fit its size. Ask again with fewer keys.', 'easy-fields' ),
	);
	$read     = array(
		'truncated' => $truncated,
		'values'  => array(
			'type'        => 'object',
			'description' => __( 'Field key and value, in the form the REST API gives the editor.', 'easy-fields' ),
		),
		'omitted' => array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'description' => __( 'Fields left out because the reply grew too large. Ask for them with keys.', 'easy-fields' ),
		),
	);
	$written  = array(
		'written'  => array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'description' => __( 'The fields that were saved.', 'easy-fields' ),
		),
		'rejected' => array(
			'type'        => 'array',
			'items'       => array(
				'type'       => 'object',
				'properties' => array(
					'key'     => array( 'type' => 'string' ),
					'reason'  => array(
						'type' => 'string',
						'enum' => array( 'unknown_field', 'locked', 'invalid', 'refused', 'read_only', 'not_saved' ),
					),
					'message' => array( 'type' => 'string' ),
				),
				'required'   => array( 'key', 'reason', 'message' ),
			),
			'description' => __( 'The fields that were not saved, each with the reason.', 'easy-fields' ),
		),
		'values'   => array(
			'type'        => 'object',
			'description' => __( 'The saved fields as they are stored now.', 'easy-fields' ),
		),
		'omitted'  => $read['omitted'],
		'truncated' => $truncated,
		'dry_run'  => array(
			'type'        => 'boolean',
			'description' => __( 'True when this was a dry run: nothing was saved.', 'easy-fields' ),
		),
		'would_write' => array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'description' => __( 'In a dry run, the fields that passed the check and would be saved.', 'easy-fields' ),
		),
	);
	$dry_run  = array(
		'type'        => 'boolean',
		'description' => __( 'Check the values the same way and save nothing. The reply names what would be saved and what not.', 'easy-fields' ),
		'default'     => false,
	);
	$field    = array(
		'type'       => 'object',
		'properties' => array(
			'key'        => array( 'type' => 'string' ),
			'support'    => array(
				'type'        => 'boolean',
				'description' => __( 'True for an attribute a block support adds, such as align or fontSize: styling, set in the editor, not content.', 'easy-fields' ),
			),
			'label'      => array( 'type' => 'string' ),
			'type'       => array(
				'type'        => 'string',
				'description' => __( 'The JSON type of the value.', 'easy-fields' ),
			),
			'types'      => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => __( 'Every JSON type the value can have, when there is more than one.', 'easy-fields' ),
			),
			'component'  => array(
				'type'        => 'string',
				'description' => __( 'The field type, such as text, select or image. Empty for a plain value.', 'easy-fields' ),
			),
			'required'   => array( 'type' => 'boolean' ),
			'editable'   => array(
				'type'        => 'boolean',
				'description' => __( 'False when the field type is off on this site: the value can be read, not changed.', 'easy-fields' ),
			),
			'options'    => array(
				'type'        => 'object',
				'description' => __( 'The settings of the field type, such as its choices.', 'easy-fields' ),
			),
			'description' => array(
				'type'        => 'string',
				'description' => __( 'What the field is for, from its help text.', 'easy-fields' ),
			),
			'example'    => array(
				'type'        => array( 'array', 'object', 'string', 'integer', 'number', 'boolean', 'null' ),
				'description' => __( 'list-blocks only: a value the field takes, as a preview shows it.', 'easy-fields' ),
			),
		),
		'required'   => array( 'key' ),
	);
	// Filter args: ( $properties ). A type whose describe handler adds keys names them here.
	$field['properties'] = (array) apply_filters( 'easy_fields_ability_field_properties', $field['properties'] );
	$group    = array(
		'type'       => 'object',
		'properties' => array(
			'name'   => array( 'type' => 'string' ),
			'title'  => array( 'type' => 'string' ),
			'fields' => array(
				'type'  => 'array',
				'items' => $field,
			),
		),
		'required'   => array( 'name', 'title', 'fields' ),
	);
	// Filter args: ( $properties ). Keys a plugin adds to an entry of list-fields through easy_fields_ability_list_fields_entry.
	$entry_extra = (array) apply_filters( 'easy_fields_ability_entry_properties', array() );
	$readonly    = array( true, false, true );

	return array(
		'list-fields'           => args(
			__( 'List custom fields', 'easy-fields' ),
			__( 'Lists the field groups of each post type and options page you may edit, with each field\'s key, label, type, settings and whether it is required. Use the keys with get-field-values and update-field-values.', 'easy-fields' ),
			array(
				'properties' => array(
					'post_type' => array(
						'type'        => 'string',
						'pattern'     => '^[a-z0-9_-]+$',
						'maxLength'   => 20,
						'description' => __( 'Only this post type. Leave it out for all.', 'easy-fields' ),
					),
					'page'      => array(
						'type'        => 'string',
						'pattern'     => '^[A-Za-z0-9_-]{1,100}$',
						'maxLength'   => 100,
						'description' => __( 'Only this options page. Leave it out for all.', 'easy-fields' ),
					),
					'fields'    => pick( array_keys( $field['properties'] ), __( 'Only these keys of each field; key always comes. Leave it out for all.', 'easy-fields' ) ),
				),
			),
			array(
				'properties' => array(
					'post_types'    => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'post_type' => array( 'type' => 'string' ),
								'groups'    => array(
									'type'  => 'array',
									'items' => $group,
								),
							) + $entry_extra,
						),
					),
					'options_pages' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'page'   => array( 'type' => 'string' ),
								'title'  => array( 'type' => 'string' ),
								'groups' => array(
									'type'  => 'array',
									'items' => $group,
								),
							) + $entry_extra,
						),
					),
					'truncated'     => $truncated,
					'omitted'       => array(
						'type'        => 'array',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'kind' => array(
									'type' => 'string',
									'enum' => array( 'post_type', 'page' ),
								),
								'name' => array( 'type' => 'string' ),
							),
						),
						'description' => __( 'Post types and options pages left out because the reply grew too large. Ask for each with post_type or page.', 'easy-fields' ),
					),
				),
				'required'   => array( 'post_types', 'options_pages', 'omitted', 'truncated' ),
			),
			'list_fields',
			'can_list_fields',
			$readonly
		),
		'get-field-values'      => args(
			__( 'Get field values of a post', 'easy-fields' ),
			__( 'Returns the custom field values of one post. You need the right to read the post; fields not marked public also need the right to edit it, otherwise they are left out.', 'easy-fields' ),
			array(
				'properties' => array(
					'post_id' => $post_id,
					'keys'    => $keys,
				),
				'required'   => array( 'post_id' ),
			),
			array(
				'properties' => array(
					'post_id'   => array( 'type' => 'integer' ),
					'post_type' => array( 'type' => 'string' ),
					'context'   => array(
						'type'        => 'string',
						'enum'        => array( 'view', 'edit' ),
						'description' => __( 'edit when you may edit the post and see every field, view when you see public fields only.', 'easy-fields' ),
					),
					'hidden'    => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'Fields hidden in the editor by their conditions. Their saved value is kept.', 'easy-fields' ),
					),
					'media'     => array(
						'type'        => 'object',
						'description' => __( 'For an image or file field with a value: its id, url and, for an image, alt text.', 'easy-fields' ),
					),
				) + $read,
				'required'   => array( 'post_id', 'post_type', 'context', 'values', 'omitted', 'truncated' ),
			),
			'get_field_values',
			'can_read_post',
			$readonly
		),
		// Not idempotent: every save moves the post's modified date.
		'update-field-values'   => args(
			__( 'Update field values of a post', 'easy-fields' ),
			__( 'Saves custom field values of one post as the editor does. Only the fields you send change; the others keep their values. Each value is checked and cleaned like a save in the editor. The reply names what was saved and, with a reason, what was not.', 'easy-fields' ),
			array(
				'properties' => array(
					'post_id' => $post_id,
					'values'  => $values,
					'dry_run' => $dry_run,
				),
				'required'   => array( 'post_id', 'values' ),
			),
			array(
				'properties' => array( 'post_id' => array( 'type' => 'integer' ) ) + $written,
				'required'   => array( 'post_id', 'written', 'rejected', 'values', 'omitted', 'truncated' ),
			),
			'update_field_values',
			'can_edit_post',
			array( false, true, false )
		),
		'get-options-values'    => args(
			__( 'Get options page values', 'easy-fields' ),
			__( 'Returns the field values of one options page. You need the capability the page asks for.', 'easy-fields' ),
			array(
				'properties' => array(
					'page' => $page,
					'keys' => $keys,
				),
				'required'   => array( 'page' ),
			),
			array(
				'properties' => array(
					'page'   => array( 'type' => 'string' ),
					'locked' => array(
						'type'        => 'object',
						'description' => __( 'Fields whose option WordPress or another plugin keeps, or whose owner the database did not tell (unread). They read as null and cannot be changed here.', 'easy-fields' ),
					),
					'hidden' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'Fields hidden in the editor by their conditions. Their saved value is kept.', 'easy-fields' ),
					),
				) + $read,
				'required'   => array( 'page', 'values', 'locked', 'omitted', 'truncated' ),
			),
			'get_options_values',
			'can_options',
			$readonly
		),
		'update-options-values' => args(
			__( 'Update options page values', 'easy-fields' ),
			__( 'Saves field values of one options page as its form does. Only the fields you send change. The reply names what was saved and, with a reason, what was not.', 'easy-fields' ),
			array(
				'properties' => array(
					'page'    => $page,
					'values'  => $values,
					'dry_run' => $dry_run,
				),
				'required'   => array( 'page', 'values' ),
			),
			array(
				'properties' => array( 'page' => array( 'type' => 'string' ) ) + $written,
				'required'   => array( 'page', 'written', 'rejected', 'values', 'omitted', 'truncated' ),
			),
			'update_options_values',
			'can_options',
			// Idempotent and destructive route as DELETE, which carries no typed body.
			array( false, true, false )
		),
	) + define_definitions( $truncated, $field ) + pages_definitions();
}

/**
 * Over REST a GET or DELETE hands input over as query strings and 7.1 does not cast it.
 *
 * @param mixed $input
 * @return array<string,mixed>
 */
function input( $input ): array {
	if ( $input instanceof \stdClass ) {
		$input = (array) $input;
	}
	return is_array( $input ) ? $input : array();
}

function post_id_of( array $input ): int {
	$id = $input['post_id'] ?? 0;
	return is_numeric( $id ) ? max( 0, (int) $id ) : 0;
}

function can_list(): bool {
	foreach ( array_keys( Lib\post_groups() ) as $post_type ) {
		$object = get_post_type_object( (string) $post_type );
		if ( null !== $object && current_user_can( $object->cap->edit_posts ) ) {
			return true;
		}
	}
	if ( function_exists( 'UnleashWP\\Fields\\options_pages' ) ) {
		foreach ( array_keys( Lib\options_pages() ) as $slug ) {
			if ( array() !== ( Lib\options_group_store()[ $slug ] ?? array() ) && Lib\options_can( (string) $slug ) ) {
				return true;
			}
		}
	}
	return false;
}

function no_fields(): bool {
	return array() === Lib\post_groups() && ( ! function_exists( 'UnleashWP\\Fields\\options_pages' ) || array() === Lib\options_group_store() );
}

// A plain "no" reads as "Permission denied". With nothing registered at all, list_fields() says why instead.
function can_list_fields(): bool {
	return can_list() || ( current_user_can( 'edit_posts' ) && no_fields() );
}

// A direct PHP call skips the schema.
function too_many( array $input, string $field ): ?\WP_Error {
	$list = $input[ $field ] ?? null;
	$list = $list instanceof \stdClass ? (array) $list : $list;
	if ( ! is_array( $list ) ) {
		return null;
	}
	// "values" and "fields" are maps: their keys are limited, not what they hold.
	$names = in_array( $field, array( 'values', 'fields' ), true ) ? array_keys( $list ) : $list;
	$long  = array_filter( $names, static fn( $name ): bool => ! is_scalar( $name ) || strlen( (string) $name ) > 64 );
	if ( count( $list ) <= KEYS_MAX && array() === $long ) {
		return null;
	}
	/* translators: %d: the most keys one call takes */
	return new \WP_Error( 'easy_fields_too_many_keys', sprintf( __( 'Send at most %d fields per call, each key at most 64 characters.', 'easy-fields' ), KEYS_MAX ), array( 'status' => 400 ) );
}

function can_read_post( $input = null ): bool {
	$id   = post_id_of( input( $input ) );
	$post = $id > 0 ? get_post( $id ) : null;
	if ( null === $post ) {
		return $id > 0 && can_list();
	}
	// Stricter than core: behind a password only those who may edit see the fields.
	if ( '' !== $post->post_password ) {
		return current_user_can( 'edit_post', $id );
	}
	return current_user_can( 'read_post', $id ) || is_post_publicly_viewable( $post );
}

function can_edit_post( $input = null ): bool {
	$id = post_id_of( input( $input ) );
	if ( $id > 0 && null === get_post( $id ) ) {
		return can_list();
	}
	return $id > 0 && current_user_can( 'edit_post', $id );
}

function can_options( $input = null ): bool {
	$page = input( $input )['page'] ?? '';
	if ( ! is_string( $page ) || ! function_exists( 'UnleashWP\\Fields\\options_can' ) ) {
		return false;
	}
	// An unknown page is refused like a protected one, so the reply never tells which pages exist.
	return Lib\options_can( $page );
}

function missing_post(): \WP_Error {
	return new \WP_Error( 'easy_fields_no_post', __( 'There is no post with this ID.', 'easy-fields' ), array( 'status' => 404 ) );
}

function missing_page( string $page ): ?\WP_Error {
	if ( isset( Lib\options_pages()[ $page ] ) ) {
		return null;
	}
	return new \WP_Error( 'easy_fields_unknown_page', __( 'There is no options page with this slug. list-fields names the pages you may use.', 'easy-fields' ), array( 'status' => 404 ) );
}

/** @return array<string,array<string,mixed>> */
function post_fields( string $post_type ): array {
	$out = array();
	foreach ( Lib\post_groups()[ $post_type ] ?? array() as $group ) {
		$out += $group['fields'];
	}
	return $out;
}

/**
 * @param list<string>|null $keys
 * @return array<string,mixed>
 */
function describe( string $key, array $field, ?array $keys = null ): array {
	$resolved = Lib\resolve_field( $field );
	$options  = $resolved['options'];
	// A type with sub fields describes them with this same function.
	$describe = Lib\composite( $field )['describe'] ?? null;
	$nested   = is_callable( $describe ) ? $describe( static fn( string $name, array $sub ): array => describe( $name, $sub, $keys ) ) : array();
	// Of a type this site does not know, a list may hold definitions, so only plain settings go out.
	$options = null === $resolved['type'] ? array_filter( $options, 'is_scalar' ) : array_diff_key( $options, $nested );
	unset( $options['required'], $options['validate'] );
	$options = listed_choices( $options );
	if ( ! Lib\own_toolbar( (array) ( $resolved['type']['options'] ?? array() ), $options['toolbar'] ?? null ) ) {
		unset( $options['toolbar'] );
	}
	$out  = array(
		'key'       => $key,
		'label'     => is_string( $field['label'] ?? null ) ? $field['label'] : $key,
		'type'      => is_array( $field['type'] ) ? (string) reset( $field['type'] ) : (string) $field['type'],
		'component' => $resolved['component'],
		'required'  => true === ( $resolved['options']['required'] ?? false ),
		'editable'  => Lib\editable( $field ),
		'options'   => (object) $options,
	);
	// The field's help says what it is for.
	if ( is_string( $resolved['options']['help'] ?? null ) && '' !== $resolved['options']['help'] ) {
		$out['description'] = $resolved['options']['help'];
	}
	// A link with its title stores an object or a string.
	if ( is_array( $field['type'] ) && count( $field['type'] ) > 1 ) {
		$out['types'] = array_values( array_map( 'strval', $field['type'] ) );
	}
	return only( $out + $nested, $keys, 'key' );
}

// A "choices" function as an agent reads it: the entries, cut to LISTED and said to be cut.
function listed_choices( array $options, int $depth = 0 ): array {
	foreach ( $options as $key => $value ) {
		if ( 'choices' === $key && $value instanceof \Closure ) {
			$list = \UnleashWP\Fields\list_of( $value, true );
			if ( null === $list ) {
				unset( $options[ $key ] );
				$options['choices_unavailable'] = true;
				continue;
			}
			$map = \UnleashWP\Fields\choice_map( $list );
			if ( count( $map ) > LISTED ) {
				$options['choices_total'] = count( $map );
			}
			$options[ $key ] = (object) array_slice( $map, 0, LISTED, true );
		} elseif ( is_array( $value ) && $depth < 32 ) {
			$options[ $key ] = listed_choices( $value, $depth + 1 );
		}
	}
	return $options;
}

/** @return list<array<string,mixed>> */
function describe_groups( array $groups, ?array $keys = null ): array {
	$out = array();
	foreach ( $groups as $name => $group ) {
		$fields = array();
		foreach ( $group['fields'] as $key => $field ) {
			$fields[] = describe( (string) $key, $field, $keys );
		}
		$out[] = array(
			'name'   => (string) ( $group['name'] ?? $name ),
			'title'  => (string) ( $group['title'] ?? '' ),
			'fields' => $fields,
		);
	}
	return $out;
}

/** @return array<string,mixed>|\WP_Error */
function list_fields( $input = null ) {
	$input = input( $input );
	$type  = is_string( $input['post_type'] ?? null ) ? $input['post_type'] : '';
	$page  = is_string( $input['page'] ?? null ) ? $input['page'] : '';
	$keys  = picked( $input );
	if ( '' !== $type && '' !== $page ) {
		return new \WP_Error( 'easy_fields_post_type_and_page', __( 'Ask for a post type or an options page, not both.', 'easy-fields' ), array( 'status' => 400 ) );
	}
	if ( no_fields() ) {
		// A running connection read the theme's folders when it started.
		return new \WP_Error( 'easy_fields_no_fields', __( 'No post fields or options page fields are registered. list-blocks names the blocks that have fields. If you have just saved new field folders, restart the connection and ask again.', 'easy-fields' ), array( 'status' => 404 ) );
	}
	$found = array();
	$add   = static function ( string $list, string $kind, string $name, array $entry ) use ( &$found ): void {
		// Filter args: ( $entry, $kind, $name ). Asked only for an entry the user may see; it adds keys, changes none.
		$more = apply_filters( 'easy_fields_ability_list_fields_entry', $entry, $kind, $name );
		$more = is_array( $more ) ? $entry + array_diff_key( $more, array_flip( array( 'post_type', 'page', 'title' ) ) ) : $entry;
		// What JSON cannot hold would slip past the size budget and break the reply, so the plain entry stays.
		$entry   = false === wp_json_encode( $more ) ? $entry : $more;
		$found[] = array( $list, array( 'kind' => $kind, 'name' => $name ), $entry );
	};
	if ( '' === $page ) {
		foreach ( Lib\post_groups() as $post_type => $groups ) {
			$object = get_post_type_object( (string) $post_type );
			if ( ( '' !== $type && $type !== $post_type ) || null === $object || ! current_user_can( $object->cap->edit_posts ) ) {
				continue;
			}
			$add( 'post_types', 'post_type', (string) $post_type, array( 'post_type' => (string) $post_type, 'groups' => describe_groups( $groups, $keys ) ) );
		}
	}
	if ( '' === $type && function_exists( 'UnleashWP\\Fields\\options_pages' ) ) {
		foreach ( Lib\options_pages() as $slug => $settings ) {
			$groups = Lib\options_group_store()[ $slug ] ?? array();
			if ( ( '' !== $page && $page !== $slug ) || array() === $groups || ! Lib\options_can( (string) $slug ) ) {
				continue;
			}
			$add( 'options_pages', 'page', (string) $slug, array( 'page' => (string) $slug, 'title' => (string) $settings['page_title'], 'groups' => describe_groups( $groups, $keys ) ) );
		}
	}
	$out = envelope_fits(
		array(
			'post_types'    => array(),
			'options_pages' => array(),
			'omitted'       => array_column( $found, 1 ),
			'truncated'     => false,
		),
		array( 'omitted' ),
		__( 'The reply would be too large. Ask with post_type or page.', 'easy-fields' )
	);
	if ( is_wp_error( $out ) ) {
		return $out;
	}
	$left    = REPLY_BUDGET - reply_size( $out );
	$omitted = array();
	foreach ( array_slice( $found, 0, count( $out['omitted'] ) ) as $item ) {
		// Leaving omitted does not count the saved comma, to stay on the safe side.
		$cost = json_size( $item[2] ) + 1 - json_size( $item[1] );
		if ( $cost > $left ) {
			$omitted[] = $item[1];
			continue;
		}
		$out[ $item[0] ][] = $item[2];
		$left             -= $cost;
	}
	$out['omitted'] = $omitted;
	return $out;
}

/**
 * @param list<string> $keys
 * @return array<string,mixed>
 */
function pick( array $keys, string $description ): array {
	return array(
		'type'        => 'array',
		'items'       => array(
			'type' => 'string',
			'enum' => $keys,
		),
		'maxItems'    => count( $keys ),
		'description' => $description,
	);
}

/** @return list<string>|null the asked keys, null for all */
function picked( array $input ): ?array {
	$keys = $input['fields'] ?? null;
	return is_array( $keys ) ? array_values( array_filter( $keys, 'is_string' ) ) : null;
}

/**
 * @param array<string,mixed> $entry
 * @param list<string>|null   $keys
 * @return array<string,mixed>
 */
function only( array $entry, ?array $keys, string $id ): array {
	if ( null === $keys ) {
		return $entry;
	}
	return array_intersect_key( $entry, array_flip( array_merge( array( $id ), $keys ) ) );
}

// Values go out as an object, so {} and [] count alike.
function reply_size( array $reply ): int {
	return json_size( $reply );
}

// Every budget encode goes through here, so a test can count it.
function json_size( $value ): int {
	$size = strlen( (string) wp_json_encode( $value ) );
	encoded_total( $size );
	return $size;
}

function encoded_total( int $add = 0 ): int {
	static $total = 0;
	$total += $add;
	return $total;
}

function short( string $message ): string {
	return mb_strlen( $message ) > MESSAGE_MAX ? mb_substr( $message, 0, MESSAGE_MAX ) : $message;
}

/**
 * @param array<string,mixed> $reply
 * @param list<string>        $lists
 * @return array<string,mixed>|\WP_Error
 */
function envelope_fits( array $reply, array $lists, string $ask = '' ) {
	$size = reply_size( $reply );
	foreach ( $lists as $list ) {
		$items = (array) ( $reply[ $list ] ?? array() );
		while ( $size > REPLY_BUDGET && array() !== $items ) {
			$over = $size - REPLY_BUDGET;
			while ( $over > 0 && array() !== $items ) {
				$last  = array_key_last( $items );
				$over -= json_size( array( $last => $items[ $last ] ) ) - 2;
				unset( $items[ $last ] );
			}
			$reply[ $list ]     = is_object( $reply[ $list ] ) ? (object) $items : array_values( $items );
			$reply['truncated'] = true;
			$size               = reply_size( $reply );
		}
	}
	return $size > REPLY_BUDGET ? new \WP_Error( 'easy_fields_reply_too_large', '' !== $ask ? $ask : __( 'The reply would be too large. Ask for fewer fields.', 'easy-fields' ), array( 'status' => 413 ) ) : $reply;
}

/** @return mixed|\WP_Error the response data; $request as the route's checks left it */
function dispatch( string $method, string $route, array $params = array(), ?\WP_REST_Request &$request = null ) {
	$request = new \WP_REST_Request( $method, $route );
	if ( 'GET' === $method ) {
		$request->set_query_params( $params );
	} else {
		$request->set_body_params( $params );
	}
	$response = rest_do_request( $request );
	return $response->is_error() ? $response->as_error() : $response->get_data();
}

/**
 * @param array<string,mixed> $reply
 * @param array<string,mixed> $all
 * @return array<string,mixed>|\WP_Error
 */
function fit( array $reply, array $all, array $keys ) {
	$reply += array( 'truncated' => false );
	$reply['values']  = (object) array();
	// PHP turns a key such as "123" into an int, which JSON writes without quotes.
	$reply['omitted'] = array_values( array_map( 'strval', array_filter( $keys, static fn( $key ) => array_key_exists( $key, $all ) ) ) );
	$reply            = envelope_fits( $reply, array( 'hidden', 'locked', 'omitted', 'rejected' ) );
	if ( is_wp_error( $reply ) ) {
		return $reply;
	}
	$left    = REPLY_BUDGET - reply_size( $reply );
	$values  = array();
	$omitted = array();
	foreach ( $reply['omitted'] as $key ) {
		if ( is_string( $all[ $key ] ) && strlen( $all[ $key ] ) + 4 > $left ) {
			$omitted[] = $key;
			continue;
		}
		$cost = json_size( $all[ $key ] ) + 2;
		if ( $cost > $left ) {
			$omitted[] = $key;
			continue;
		}
		$values[ $key ] = $all[ $key ];
		$left          -= $cost;
	}
	$reply['values']  = (object) $values;
	$reply['omitted'] = $omitted;
	return $reply;
}

/** @return list<string> */
function asked_keys( array $input, array $known ): array {
	$keys = $input['keys'] ?? null;
	return is_array( $keys ) ? array_values( array_intersect( array_map( 'strval', $keys ), $known ) ) : $known;
}

/**
 * @param array<mixed> $groups each with "fields"
 * @return list<string>
 */
function hidden_keys( array $groups, callable $stored ): array {
	$out = array();
	foreach ( $groups as $group ) {
		$fields = $group['fields'];
		foreach ( $fields as $key => $field ) {
			$read = static fn( string $other ) => $stored( $other, $fields[ $other ] );
			if ( ! Lib\rules_show( $field, (string) $key, array_map( 'strval', array_keys( $fields ) ), $read ) ) {
				$out[] = (string) $key;
			}
		}
	}
	return $out;
}

/** @return array<string,mixed>|\WP_Error */
function get_field_values( $input = null ) {
	$input = input( $input );
	$over  = too_many( $input, 'keys' );
	if ( null !== $over ) {
		return $over;
	}
	$post = get_post( post_id_of( $input ) );
	if ( null === $post ) {
		return missing_post();
	}
	$route = rest_get_route_for_post( $post );
	if ( '' === $route ) {
		return new \WP_Error( 'easy_fields_no_rest', __( 'This post type is not available in the REST API, so its fields cannot be read here.', 'easy-fields' ), array( 'status' => 404 ) );
	}
	$context = current_user_can( 'edit_post', $post->ID ) ? 'edit' : 'view';
	$data    = dispatch( 'GET', $route, array( 'context' => $context ) );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$meta   = is_array( $data['meta'] ?? null ) ? $data['meta'] : array();
	$hidden = hidden_keys(
		Lib\post_groups()[ $post->post_type ] ?? array(),
		static fn( string $key, array $field ) => Lib\rule_value( Lib\stored_post_value( (int) $post->ID, $key, $field ), $field )
	);
	// Only an editor learns which fields the editor hides.
	$hidden = array_values( array_filter( $hidden, static fn( string $key ): bool => array_key_exists( $key, $meta ) ) );
	$reply  = fit(
		array(
			'post_id'   => (int) $post->ID,
			'post_type' => (string) $post->post_type,
			'context'   => $context,
		) + ( 'edit' === $context ? array( 'hidden' => $hidden ) : array() ),
		$meta,
		asked_keys( $input, array_keys( post_fields( $post->post_type ) ) )
	);
	return is_wp_error( $reply ) ? $reply : with_media( $reply, $post, post_fields( $post->post_type ) );
}

/**
 * An image or file field also gives its address and alt text, as easy_fields_get() reads them for a page, so an
 * assistant need not look the ID up.
 *
 * @param array<string,array<string,mixed>> $fields
 * @return array<string,mixed>|\WP_Error
 */
function with_media( array $reply, \WP_Post $post, array $fields ) {
	$media = array();
	foreach ( (array) $reply['values'] as $key => $value ) {
		$component = Lib\resolve_field( $fields[ (string) $key ] ?? array() )['component'];
		if ( ! in_array( $component, array( 'image', 'file' ), true ) || ! is_numeric( $value ) ) {
			continue;
		}
		$data = Lib\get( $post, (string) $key );
		if ( is_array( $data ) && is_string( $data['url'] ?? null ) ) {
			$media[ (string) $key ] = array_filter(
				array(
					'id'  => (int) ( $data['id'] ?? 0 ),
					'url' => $data['url'],
					'alt' => is_string( $data['alt'] ?? null ) ? $data['alt'] : null,
				),
				static fn( $part ): bool => null !== $part
			);
		}
	}
	if ( array() === $media ) {
		return $reply;
	}
	$reply['media'] = (object) $media;
	return envelope_fits( $reply, array(), __( 'The reply would be too large. Ask for fewer fields.', 'easy-fields' ) );
}

/**
 * @param array<string,mixed>|null $field
 * @param mixed                    $value
 * @return array{reason:string,message:string}|null
 */
function refusal( string $key, ?array $field, $value, int|string $where ): ?array {
	if ( null === $field ) {
		return array( 'reason' => 'unknown_field', 'message' => __( 'There is no such field here.', 'easy-fields' ) . ' ' . __( 'A field you just made exists only after its files are saved in the theme.', 'easy-fields' ) );
	}
	if ( ! Lib\editable( $field ) ) {
		return array( 'reason' => 'locked', 'message' => __( 'The type of this field is off on this site, so it can be read but not changed.', 'easy-fields' ) );
	}
	if ( null === $value ) {
		return null;
	}
	$refuse = Lib\composite( $field )['refuse'] ?? null;
	if ( is_callable( $refuse ) ) {
		return $refuse( $value, $where, $key );
	}
	// As it was read, which says nothing about whether it would pass today.
	if ( Lib\untouched( $field, $where, $key, $value ) ) {
		return null;
	}
	$schema = Lib\meta_schema( $field );
	$valid  = rest_validate_value_from_schema( $value, $schema, $key );
	if ( is_wp_error( $valid ) ) {
		return array( 'reason' => 'invalid', 'message' => short( $valid->get_error_message() ) );
	}
	// The type's own check (accepts) would keep the stored value and still report success.
	if ( Lib\KEEP_STORED === Lib\sanitize_field( $field, rest_sanitize_value_from_schema( $value, $schema, $key ) ) ) {
		$label = is_string( $field['label'] ?? null ) && '' !== $field['label'] ? $field['label'] : $key;
		// The type's own sentence names the field and what to enter, as the REST answer does.
		$said = Lib\type_refusal( $field, $value, $label );
		return array( 'reason' => 'refused', 'message' => null !== $said ? short( $said ) : __( 'The field type does not accept this value on this site.', 'easy-fields' ) );
	}
	return null;
}

/**
 * A dry run unless plainly switched off: a value such as "true" sent as text never saves by mistake.
 *
 * @param array<string,mixed> $input
 */
function is_dry_run( array $input ): bool {
	$flag = $input['dry_run'] ?? false;
	return ! in_array( $flag, array( false, null, 0, '0', '', 'false' ), true );
}

/**
 * The reply of a dry run: the check a save runs, what passed in would_write, nothing stored.
 *
 * @param array<string,mixed> $out
 * @param array<string,mixed> $ok      the values that passed sort_values()
 * @param true|\WP_Error      $checked the save's own check: an error fails the whole save
 * @param list<string>        $skipped hidden fields the save would leave out
 * @return array<string,mixed>|\WP_Error
 */
function checked_only( array $out, array $ok, $checked, array $skipped ) {
	$out['dry_run'] = true;
	if ( is_wp_error( $checked ) ) {
		$out['rejected']    = not_saved( $ok, $out['rejected'], $checked );
		$out['would_write'] = array();
		return fit( $out, array(), array() );
	}
	$out['rejected']    = skipped( $skipped, $out['rejected'] );
	$out['would_write'] = array_map( 'strval', array_keys( array_diff_key( $ok, array_flip( $skipped ) ) ) );
	return fit( $out, array(), array() );
}

/**
 * @param array<string,mixed> $values
 * @return array{0:array<string,mixed>,1:list<array{key:string,reason:string,message:string}>}
 */
function sort_values( array $values, callable $field_of, int|string $where ): array {
	$accepted = array();
	$rejected = array();
	foreach ( $values as $key => $value ) {
		$key = (string) $key;
		$why = refusal( $key, $field_of( $key ), $value, $where );
		if ( null === $why ) {
			$accepted[ $key ] = $value;
		} else {
			$rejected[] = array( 'key' => (string) $key ) + $why;
		}
	}
	return array( $accepted, $rejected );
}

/** @return list<array{key:string,reason:string,message:string}> */
function not_saved( array $accepted, array $rejected, \WP_Error $error ): array {
	$data  = (array) $error->get_error_data();
	$named = is_array( $data['fields'] ?? null ) ? $data['fields'] : array();
	// The options route names one field, as it always did.
	if ( array() === $named && in_array( $data['reason'] ?? null, array( 'required', 'rejected' ), true ) && is_string( $data['field'] ?? null ) ) {
		$named[ $data['field'] ] = array( 'message' => $error->get_error_message() );
	}
	$rest = $error->get_error_message();
	// The options route answers with the one wrong field's sentence, which says nothing true about the others.
	if ( in_array( $rest, array_column( $named, 'message' ), true ) ) {
		/* translators: %s: field keys, comma separated */
		$rest = sprintf( __( 'Not saved, because another value in this call was refused: %s.', 'easy-fields' ), implode( ', ', array_keys( $named ) ) );
	}
	foreach ( array_diff( array_map( 'strval', array_keys( $accepted ) ), (array) ( $data['written'] ?? array() ) ) as $key ) {
		$rejected[] = array(
			'key'     => (string) $key,
			'reason'  => isset( $named[ (string) $key ] ) ? 'invalid' : 'not_saved',
			'message' => short( (string) ( $named[ (string) $key ]['message'] ?? $rest ) ),
		);
	}
	return $rejected;
}

/**
 * @param list<int|string> $keys hidden fields the route left out because their value is not valid
 * @return list<array{key:string,reason:string,message:string}>
 */
function skipped( array $keys, array $rejected ): array {
	foreach ( $keys as $key ) {
		$rejected[] = array(
			'key'     => (string) $key,
			'reason'  => 'refused',
			'message' => __( 'The conditions of this field hide it and the value is not valid, so it was not saved.', 'easy-fields' ),
		);
	}
	return $rejected;
}

/** @return array<string,mixed>|\WP_Error */
function update_field_values( $input = null ) {
	$input  = input( $input );
	$over   = too_many( $input, 'values' );
	if ( null !== $over ) {
		return $over;
	}
	$post = get_post( post_id_of( $input ) );
	if ( null === $post ) {
		return missing_post();
	}
	$route  = rest_get_route_for_post( $post );
	$values = input( $input['values'] ?? null );
	if ( '' === $route ) {
		return new \WP_Error( 'easy_fields_no_rest', __( 'This post type is not available in the REST API, so its fields cannot be changed here.', 'easy-fields' ), array( 'status' => 404 ) );
	}
	$fields               = post_fields( $post->post_type );
	list( $ok, $refused ) = sort_values(
		$values,
		static fn( string $key ): ?array => $fields[ $key ] ?? null,
		(int) $post->ID
	);
	$out = array(
		'post_id'  => (int) $post->ID,
		'written'  => array(),
		'rejected' => $refused,
		'values'   => (object) array(),
		'omitted'  => array(),
	);
	if ( is_dry_run( $input ) ) {
		list( $errors, $hidden ) = Lib\check_post_meta( $post->post_type, (int) $post->ID, $ok );
		// Core asks edit_post_meta per key before it writes; a refused key fails the whole save.
		foreach ( array_keys( $ok ) as $key ) {
			if ( ! current_user_can( 'edit_post_meta', (int) $post->ID, (string) $key ) ) {
				$errors[ (string) $key ] = new \WP_Error( 'rest_cannot_update', __( 'You may not change this field.', 'easy-fields' ), array( 'status' => 403, 'field' => (string) $key, 'reason' => 'rejected' ) );
			}
		}
		return checked_only( $out, $ok, array() === $errors ? true : Lib\refusal_of( $errors ), $hidden );
	}
	if ( array() === $ok ) {
		return fit( $out, array(), array() );
	}
	// Only the named keys travel, since core's meta handler never touches a key the request leaves out.
	$data = dispatch( 'POST', $route, array( 'meta' => $ok ), $request );
	if ( is_wp_error( $data ) ) {
		$out['rejected'] = not_saved( $ok, $refused, $data );
		return fit( $out, array(), array() );
	}
	$meta = is_array( $data['meta'] ?? null ) ? $data['meta'] : array();
	$skipped         = Lib\skipped_meta( $request ) ?? array();
	$out['rejected'] = skipped( $skipped, $refused );
	$out['written']  = array_map( 'strval', array_keys( array_diff_key( $ok, array_flip( $skipped ) ) ) );
	return fit( $out, $meta, $out['written'] );
}

function options_route( string $page ): string {
	return '/' . Lib\OPTIONS_ROUTE . '/options/' . $page;
}

/** @return array<string,mixed>|\WP_Error */
function get_options_values( $input = null ) {
	$input = input( $input );
	$over  = too_many( $input, 'keys' );
	if ( null !== $over ) {
		return $over;
	}
	$page  = (string) ( $input['page'] ?? '' );
	$gone  = missing_page( $page );
	if ( null !== $gone ) {
		return $gone;
	}
	$data = dispatch( 'GET', options_route( $page ) );
	if ( is_wp_error( $data ) ) {
		return $data;
	}
	$values  = (array) ( $data['values'] ?? array() );
	$locked  = (array) ( $data['locked'] ?? array() );
	$post_id = (string) ( Lib\options_pages()[ $page ]['post_id'] ?? '' );
	// The locked list rides in the reply, so it counts against the budget.
	return fit(
		array(
			'page'   => $page,
			'locked' => (object) $locked,
			'hidden' => hidden_keys(
				Lib\options_group_store()[ $page ] ?? array(),
				// A condition on a locked field reads nothing, as in the form.
				static fn( string $key, array $field ) => isset( $locked[ $key ] ) ? null : Lib\rule_value( Lib\stored_option_value( $post_id, $key, $field ), $field )
			),
		),
		$values,
		asked_keys( $input, array_keys( Lib\page_fields( $page ) ) )
	);
}

/** @return array<string,mixed>|\WP_Error */
function update_options_values( $input = null ) {
	$input                = input( $input );
	$over                 = too_many( $input, 'values' );
	if ( null !== $over ) {
		return $over;
	}
	$page                 = (string) ( $input['page'] ?? '' );
	$gone                 = missing_page( $page );
	if ( null !== $gone ) {
		return $gone;
	}
	$fields               = Lib\page_fields( $page );
	$locked               = Lib\options_locked( $page );
	$post_id              = (string) ( Lib\options_pages()[ $page ]['post_id'] ?? '' );
	list( $ok, $refused ) = sort_values(
		input( $input['values'] ?? null ),
		static fn( string $key ): ?array => $fields[ $key ] ?? null,
		$post_id
	);
	// Another plugin's or core's option is never written from a page.
	foreach ( array_keys( array_intersect_key( $ok, $locked ) ) as $key ) {
		unset( $ok[ $key ] );
		$refused[] = array(
			'key'     => (string) $key,
			'reason'  => 'locked',
			'message' => 'unread' === $locked[ $key ] ? __( 'Nothing was saved because of a database error. Try again.', 'easy-fields' ) : __( 'WordPress or another plugin keeps a value under this name.', 'easy-fields' ),
		);
	}
	$out = array(
		'page'     => $page,
		'written'  => array(),
		'rejected' => $refused,
		'values'   => (object) array(),
		'omitted'  => array(),
	);
	if ( is_dry_run( $input ) ) {
		$hidden = array();
		$check  = array() === $ok ? true : Lib\save_options( $page, $ok, $locked, $hidden, true );
		return checked_only( $out, $ok, $check, (array) $hidden );
	}
	if ( array() === $ok ) {
		return fit( $out, array(), array() );
	}
	$data = dispatch( 'POST', options_route( $page ), array( 'values' => $ok ) );
	if ( is_wp_error( $data ) ) {
		$out['rejected'] = not_saved( $ok, $refused, $data );
		$out['written']  = (array) ( ( (array) $data->get_error_data() )['written'] ?? array() );
		return fit( $out, array(), array() );
	}
	$skipped         = (array) ( $data['skipped'] ?? array() );
	$out['rejected'] = skipped( $skipped, $refused );
	$out['written']  = array_map( 'strval', array_keys( array_diff_key( $ok, array_flip( $skipped ) ) ) );
	foreach ( $out['written'] as $at => $key ) {
		if ( ! Lib\store_default( $page, $key, $ok[ $key ] ) ) {
			unset( $out['written'][ $at ] );
			$out['rejected'][] = array(
				'key'     => $key,
				'reason'  => 'not_saved',
				/* translators: %s: the field's name */
				'message' => sprintf( __( 'WordPress could not store %s. Try again.', 'easy-fields' ), $key ),
			);
		}
	}
	$out['written'] = array_values( $out['written'] );
	return fit( $out, (array) ( $data['values'] ?? array() ), $out['written'] );
}

/**
 * @param array<string,mixed> $truncated
 * @param array<string,mixed> $field the schema of one field, as list-fields gives it
 * @return array<string,array<string,mixed>>
 */
function define_definitions( array $truncated, array $field ): array {
	$readonly = array( true, false, true );
	$options  = array(
		'type'        => 'object',
		'description' => __( 'Option name and its JSON Schema (type, enum, default, minimum, maximum, items, properties, required). {} takes any value.', 'easy-fields' ),
	);
	$why      = array(
		'type'        => 'object',
		'description' => __( 'Why the type cannot be used here and where to fix it: message, and url with its link text when there is a way out.', 'easy-fields' ),
		'properties'  => array(
			'message' => array( 'type' => 'string' ),
			'url'     => array( 'type' => 'string' ),
			'link'    => array( 'type' => 'string' ),
		),
	);
	$entry    = array(
		'name'            => array( 'type' => 'string' ),
		'kind'            => array(
			'type'        => 'string',
			'enum'        => array( 'core', 'layout', 'field' ),
			'description' => __( 'core: WordPress draws the field itself. layout: a tab, accordion or message that stores nothing. field: a field type of Easy Fields or another plugin.', 'easy-fields' ),
		),
		'attribute_type'  => array(
			'type'        => 'string',
			'description' => __( 'The JSON type the value is stored as.', 'easy-fields' ),
		),
		'attribute_types' => array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'description' => __( 'Every JSON type the field can store, when there is more than one (a select with "multiple" stores a list).', 'easy-fields' ),
		),
		'active'          => array(
			'type'        => 'boolean',
			'description' => __( 'False when the type is switched off on this site; WordPress then keeps its own field.', 'easy-fields' ),
		),
		'unavailable'     => $why,
		'options'         => $options,
		'recipe'          => array(
			'type'        => 'object',
			'description' => __( 'How to use the type: definition (the shortest field that checks clean), stored (a value as it is saved), returns (what easy_fields_get() gives), render (a line for render.php).', 'easy-fields' ),
		),
	);
	$text     = array(
		'type'      => array( 'object', 'string' ),
		'maxLength' => DEFINITION_TEXT_MAX,
	);
	$problem  = array(
		'type'       => 'object',
		'properties' => array(
			'path'    => array(
				'type'        => 'string',
				'description' => __( 'Where in the definition, such as easy_fields.link.target or button.conditions[0][0].field.', 'easy-fields' ),
			),
			'code'    => array( 'type' => 'string' ),
			'message' => array( 'type' => 'string' ),
			'hint'    => array( 'type' => 'string' ),
		),
		'required'   => array( 'path', 'code', 'message', 'hint' ),
	);

	$field_list = array(
		'type'        => 'array',
		'maxItems'    => KEYS_MAX,
		'description' => __( 'A list, not a map keyed by field name: [ { "name": "title", "type": "string", "label": "Title", "required": true } ]. A field also takes the options of its type under the names validate-definition uses, such as choices or with_title; a type that holds fields takes them as such a list.', 'easy-fields' ),
		'items'       => array(
			'type'                 => 'object',
			'properties'           => array(
				'name'  => array(
					'type'      => 'string',
					'maxLength' => 64,
				),
				'type'  => array(
					'type'        => 'string',
					'maxLength'   => 100,
					'description' => __( 'A type as list-field-types names it.', 'easy-fields' ),
				),
				'label' => array(
					'type'      => 'string',
					'maxLength' => 200,
				),
				'required' => array(
					'type'        => 'boolean',
					'description' => __( 'True when the field must be filled before the post can be saved.', 'easy-fields' ),
				),
			),
			'required'             => array( 'name', 'type' ),
			// The options of the type; a key it does not take is named in a problem, with the keys it takes.
			'additionalProperties' => true,
		),
	);
	$made_files = array(
		'properties' => array(
			'valid'     => array( 'type' => 'boolean' ),
			'note'      => array( 'type' => 'string', 'description' => __( 'What to do with the files.', 'easy-fields' ) ),
			'files'     => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'path'    => array( 'type' => 'string' ),
						'target'  => array( 'type' => 'string', 'description' => __( 'Where to save it, from the WordPress root.', 'easy-fields' ) ),
						'content' => array( 'type' => 'string' ),
					),
					'required'   => array( 'path', 'content' ),
				),
			),
			'problems'  => array(
				'type'  => 'array',
				'items' => $problem,
			),
			'truncated' => $truncated,
		),
		'required'   => array( 'valid', 'files', 'problems', 'truncated' ),
	);

	return array(
		'list-field-types'    => args(
			__( 'List field types', 'easy-fields' ),
			__( 'Lists every type a field can have on this site, WordPress\'s own types first. By default each with its name and kind; detail "full" adds the JSON type it stores and its options as JSON Schema, fields picks keys. Use get-field-schema for one type in full, with an example.', 'easy-fields' ),
			array(
				'properties' => array(
					'detail' => array(
						'type'        => 'string',
						'enum'        => array( 'names', 'full' ),
						'default'     => 'names',
						'description' => __( 'names: name and kind of each type. full: every key.', 'easy-fields' ),
					),
					'fields' => pick( array_keys( $entry ), __( 'Only these keys of each type; name always comes. Takes the place of detail.', 'easy-fields' ) ),
				),
			),
			array(
				'properties' => array(
					'version'   => array( 'type' => 'string' ),
					'library'   => array( 'type' => 'string' ),
					'types'     => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => $entry,
							'required'   => array( 'name' ),
						),
					),
					'omitted'     => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'Types left out because the reply grew too large. Ask for each with get-field-schema.', 'easy-fields' ),
					),
					'unavailable' => array(
						'type'        => 'array',
						'description' => __( 'Types switched off, and types a field may ask for that no active plugin brings, each with why and the way out.', 'easy-fields' ),
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'name'       => array( 'type' => 'string' ),
								'registered' => array( 'type' => 'boolean' ),
							) + $why['properties'],
							'required'   => array( 'name', 'registered', 'message', 'url', 'link' ),
						),
					),
					'truncated'   => $truncated,
				),
				'required'   => array( 'library', 'types', 'omitted', 'truncated' ),
			),
			'list_field_types',
			'can_define',
			$readonly
		),
		'get-field-schema'    => args(
			__( 'Get the schema of a field type', 'easy-fields' ),
			__( 'Returns one field type in full: the JSON Schema of a field of this type in the field array, and an example field array that checks out clean.', 'easy-fields' ),
			array(
				'properties' => array(
					'type' => array(
						'type'        => 'string',
						'minLength'   => 1,
						'maxLength'   => 100,
						'description' => __( 'The type name, as list-field-types names it.', 'easy-fields' ),
					),
				),
				'required'   => array( 'type' ),
			),
			array(
				'properties' => array_diff_key( $entry, array( 'options' => true ) ) + array(
					'schema'    => array(
						'type'        => 'object',
						'description' => __( 'JSON Schema of one field of this type in the field array.', 'easy-fields' ),
					),
					'example'   => array(
						'type'        => 'object',
						'description' => __( 'A field array with a field of this type, as easy_fields of a block or the fields of a group take it.', 'easy-fields' ),
					),
					'truncated' => $truncated,
				),
				'required'   => array( 'name', 'kind', 'schema', 'example', 'truncated' ),
			),
			'get_field_schema',
			'can_define',
			$readonly
		),
		'validate-definition' => args(
			__( 'Check a field definition', 'easy-fields' ),
			__( 'Checks the fields of a block or of a field group as registration would, and returns each problem with its path, a code, a message and a hint. Nothing is registered or saved. Send block (the block args with easy_fields) or fields (the field array of a group or an options page), as JSON or as JSON text.', 'easy-fields' ),
			array(
				'properties' => array(
					'block'  => $text + array(
						'properties'  => array(
							'name'        => array(
								'type'      => 'string',
								'maxLength' => 200,
							),
							'easy_fields' => array(
								'type'          => 'object',
								'maxProperties' => KEYS_MAX,
							),
							'attributes'  => array(
								'type'          => 'object',
								'maxProperties' => KEYS_MAX,
							),
							'supports'    => array( 'type' => 'object' ),
							'extends'     => array(
								'type'      => 'string',
								'maxLength' => 200,
							),
							'has_render'  => array(
								'type'        => 'boolean',
								'default'     => true,
								'description' => __( 'False when the block has neither a render_callback nor a render.php.', 'easy-fields' ),
							),
						),
						'description' => __( 'The block args, with easy_fields.', 'easy-fields' ),
					),
					'fields' => $text + array(
						'maxProperties' => KEYS_MAX,
						'description'   => __( 'The field array of a field group or an options page.', 'easy-fields' ),
					),
				),
			),
			array(
				'properties' => array(
					'valid'     => array( 'type' => 'boolean' ),
					'problems'  => array(
						'type'  => 'array',
						'items' => $problem,
					),
					'warnings'  => array(
						'type'        => 'array',
						'items'       => $problem,
						'description' => __( 'Only when there are some: what the check does not count as wrong yet, such as a default the field type would refuse. The definition stays valid.', 'easy-fields' ),
					),
					'truncated' => $truncated,
				),
				'required'   => array( 'valid', 'problems', 'truncated' ),
			),
			'validate_definition',
			'can_define',
			// Not readonly, since core runs readonly as GET and a definition belongs in a POST body.
			array( false, false, true )
		),
		'scaffold-block'      => args(
			__( 'Make a block folder', 'easy-fields' ),
			__( 'Returns the files of a block folder, blocks/<slug>/block.php, render.php and style.css, for a name, a title and a list of fields. render.php prints each field as its type needs it (an image as img, a link as a button, a colour as a CSS variable); style.css uses the presets of theme.json, in rem, and block.php loads it. The fields are checked as registration would; with a problem no files come back. Nothing is written: save the files in the theme or plugin yourself, then run wp easy-fields check.', 'easy-fields' ),
			array(
				'properties' => array(
					'name'   => array(
						'type'        => 'string',
						'maxLength'   => 200,
						'description' => __( 'The block name, "namespace/slug", or the slug alone to take the folder\'s namespace.', 'easy-fields' ),
					),
					'title'  => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 200,
					),
					'edit_mode' => array(
						'type'        => 'string',
						'enum'        => array( 'sidebar', 'inline', 'panel', 'live' ),
						'description' => __( 'Where editors fill the fields: "sidebar" (the default), "inline" in the block, "panel" beside it, or "live" in the preview.', 'easy-fields' ),
					),
					'fields' => $field_list,
				),
				'required'   => array( 'name', 'title', 'fields' ),
			),
			array(
				'properties' => array(
					'valid'     => array( 'type' => 'boolean' ),
					'note'      => array( 'type' => 'string', 'description' => __( 'What to do with the files.', 'easy-fields' ) ),
					'files'     => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'path'    => array( 'type' => 'string' ),
								'target'  => array( 'type' => 'string', 'description' => __( 'Where to save it, from the WordPress root.', 'easy-fields' ) ),
								'content' => array( 'type' => 'string' ),
							),
							'required'   => array( 'path', 'content' ),
						),
					),
					'problems'  => array(
						'type'  => 'array',
						'items' => $problem,
					),
					'truncated' => $truncated,
				),
				'required'   => array( 'valid', 'files', 'problems', 'truncated' ),
			),
			'scaffold_block',
			'can_define',
			$readonly
		),
		'scaffold-fields'     => args(
			__( 'Make field folders', 'easy-fields' ),
			__( 'Returns field folders for a post type, fields/<post-type>/<name>/field.php each, for a list of fields. The fields are checked as registration would; with a problem no files come back. Nothing is written: save the files in the theme yourself.', 'easy-fields' ),
			array(
				'properties' => array(
					'post_type' => array(
						'type'        => 'string',
						'pattern'     => '^[a-z0-9_-]{1,20}$',
						'description' => __( 'A post type, as describe-site names it.', 'easy-fields' ),
					),
					'fields'    => $field_list,
				),
				'required'   => array( 'post_type', 'fields' ),
			),
			$made_files,
			'scaffold_fields',
			'can_define',
			$readonly
		),
		'scaffold-options-page' => args(
			__( 'Make an options page', 'easy-fields' ),
			__( 'Returns one PHP file that registers an options page and its fields on init, for a menu slug, a page title and a list of fields. The fields are checked as registration would; with a problem no file comes back. Nothing is written: save the file in the theme and require it from functions.php.', 'easy-fields' ),
			array(
				'properties' => array(
					'menu_slug'  => array(
						'type'    => 'string',
						'pattern' => '^[A-Za-z0-9_-]{1,100}$',
					),
					'page_title' => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 200,
					),
					'fields'     => $field_list,
				),
				'required'   => array( 'menu_slug', 'page_title', 'fields' ),
			),
			$made_files,
			'scaffold_options_page',
			'can_define',
			$readonly
		),
		'scaffold-field-type' => args(
			__( 'Make a field type', 'easy-fields' ),
			__( 'Returns the two files of a small plugin that adds a field type: <slug>/<slug>.php registers the type and its script, <slug>/<slug>.js draws it with a core control, no build step. A name this site already has is refused; extend that type instead. Nothing is written: save the files as a plugin and activate it.', 'easy-fields' ),
			array(
				'properties' => array(
					'name'      => array(
						'type'        => 'string',
						'maxLength'   => 100,
						'description' => __( 'The type name, "vendor/name", such as "acme/stars".', 'easy-fields' ),
					),
					'data_type' => array(
						'type'        => 'string',
						'enum'        => array( 'string', 'integer', 'number', 'boolean' ),
						'description' => __( 'What the block attribute stores.', 'easy-fields' ),
					),
					'options'   => array(
						'type'        => 'array',
						'maxItems'    => 20, // scaffold\OPTIONS_MAX
						'items'       => array(
							'type'      => 'string',
							'maxLength' => 64,
						),
						'description' => __( 'Names of the options a field of this type takes, such as "max".', 'easy-fields' ),
					),
				),
				'required'   => array( 'name', 'data_type' ),
			),
			array(
				'properties' => array(
					'valid'     => array( 'type' => 'boolean' ),
					'note'      => array( 'type' => 'string', 'description' => __( 'What to do with the files.', 'easy-fields' ) ),
					'files'     => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'path'    => array( 'type' => 'string' ),
								'target'  => array( 'type' => 'string', 'description' => __( 'Where to save it, from the WordPress root.', 'easy-fields' ) ),
								'content' => array( 'type' => 'string' ),
							),
							'required'   => array( 'path', 'content' ),
						),
					),
					'problems'  => array(
						'type'  => 'array',
						'items' => $problem,
					),
					'truncated' => $truncated,
				),
				'required'   => array( 'valid', 'files', 'problems', 'truncated' ),
			),
			'scaffold_field_type',
			'can_define',
			$readonly
		),
		'list-blocks'         => args(
			__( 'List blocks with fields', 'easy-fields' ),
			__( 'Lists the blocks with fields on this site, each with its name and fields, and the names of the field groups and options pages. path, the block.php below the theme, comes only for those who may edit the theme. fields picks keys of each field. Use render-preview to see a block.', 'easy-fields' ),
			array(
				'properties' => array(
					'fields' => pick( array_keys( $field['properties'] ), __( 'Only these keys of each field; key always comes. Leave it out for all.', 'easy-fields' ) ),
					'names'  => array(
						'type'        => 'array',
						'maxItems'    => 50,
						'items'       => array( 'type' => 'string', 'maxLength' => 128 ),
						'description' => __( 'Only these blocks, by name, such as acme/card. Leave it out for all.', 'easy-fields' ),
					),
				),
			),
			array(
				'properties' => array(
					'blocks'        => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'name'        => array( 'type' => 'string' ),
								'title'       => array( 'type' => 'string' ),
								'description' => array(
									'type'        => 'string',
									'description' => __( 'What the block is for, when its registration says so.', 'easy-fields' ),
								),
								'fields'      => array(
									'type'  => 'array',
									'items' => $field,
								),
								'path'   => array(
									'type'        => 'string',
									'description' => __( 'The block.php of a block from a folder, below the theme, or below wp-content for a plugin.', 'easy-fields' ),
								),
								'extends' => array( 'type' => 'boolean' ),
							),
							'required'   => array( 'name', 'fields' ),
						),
					),
					'groups'        => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'post_type' => array( 'type' => 'string' ),
								'name'      => array( 'type' => 'string' ),
								'title'     => array( 'type' => 'string' ),
							),
						),
					),
					'options_pages' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'page'  => array( 'type' => 'string' ),
								'title' => array( 'type' => 'string' ),
							),
						),
					),
					'truncated'     => $truncated,
				),
				'required'   => array( 'blocks', 'groups', 'options_pages', 'truncated' ),
			),
			'list_blocks',
			'can_define',
			$readonly
		),
		'render-preview'      => args(
			__( 'Preview a block', 'easy-fields' ),
			__( 'Returns the HTML of a registered block with fields, drawn with the values you send. A field you leave out shows its default or a sample. While it draws, the database is only read, transients and new cache entries are not stored, and mail and web requests are blocked. A cache entry the block changes with wp_cache_set() is not held back.', 'easy-fields' ),
			array(
				'properties' => array(
					'block'  => array(
						'type'        => 'string',
						'pattern'     => '^[a-z0-9-]+/[a-z0-9-]+$',
						'maxLength'   => 200,
						'description' => __( 'The block name, as list-blocks names it.', 'easy-fields' ),
					),
					'values' => array(
						'type'          => 'object',
						'maxProperties' => KEYS_MAX,
						'description'   => __( 'Field key and value to show.', 'easy-fields' ),
					),
				),
				'required'   => array( 'block' ),
			),
			array(
				'properties' => array(
					'html'    => array( 'type' => 'string' ),
					'note'    => array(
						'type'        => 'string',
						'description' => __( 'Only when the block drew nothing: why, and what to send.', 'easy-fields' ),
					),
					'missing' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => __( 'Only when the block drew nothing: the fields without a value.', 'easy-fields' ),
					),
					'rejected' => array(
						'type'        => 'array',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'key'     => array( 'type' => 'string' ),
								'reason'  => array( 'type' => 'string' ),
								'message' => array( 'type' => 'string' ),
							),
							'required'   => array( 'key', 'reason', 'message' ),
						),
						'description' => __( 'Only when a value was not used: the field and why, as update-field-values says it. The preview drew the field with the value the type kept.', 'easy-fields' ),
					),
				),
				'required'   => array( 'html' ),
			),
			'render_preview',
			'can_define',
			$readonly
		),
		'preview-page'        => args(
			__( 'Preview a page as its structure', 'easy-fields' ),
			__( 'Draws the content of one post or page as a visitor sees it, without the theme\'s header and footer, and returns its structure: headings, links and buttons with their text, images with src and alt, and elements left empty. problems names what a reader would miss, such as a button without text, an image without alt or an empty heading, each with a hint. You need the right to edit the post. While it draws, database writes, mail and HTTP requests through WordPress are blocked.', 'easy-fields' ),
			array(
				'properties' => array(
					'post_id' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => __( 'The ID of the post, page or custom post.', 'easy-fields' ),
					),
				),
				'required'   => array( 'post_id' ),
			),
			array(
				'properties' => array(
					'post_id'   => array( 'type' => 'integer' ),
					'title'     => array( 'type' => 'string' ),
					'version'   => array( 'type' => 'string', 'description' => __( 'Send it to build-page with replace.', 'easy-fields' ) ),
					'items'     => array(
						'type'        => 'array',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'tag'     => array( 'type' => 'string' ),
								'text'    => array( 'type' => 'string' ),
								'href'    => array( 'type' => 'string' ),
								'new_tab' => array( 'type' => 'boolean' ),
								'src'     => array( 'type' => 'string' ),
								'alt'     => array( 'type' => array( 'string', 'null' ) ),
								'empty'   => array( 'type' => 'boolean' ),
							),
							'required'   => array( 'tag' ),
						),
						'description' => __( 'In page order: h1 to h6 and a, button with text, img with src and alt (null when it has none), and p, li or a heading with empty true when it holds nothing.', 'easy-fields' ),
					),
					'problems'  => array(
						'type'  => 'array',
						'items' => $problem,
					),
					'truncated' => $truncated,
				),
				'required'   => array( 'post_id', 'title', 'items', 'problems', 'truncated' ),
			),
			'preview_page',
			'can_edit_post',
			$readonly
		),
		'check-theme'         => args(
			__( 'Check the theme', 'easy-fields' ),
			__( 'Checks the active theme as files, without a browser: a block folder without render.php, a stylesheet no page loads (style.css of a block theme, a CSS file block.php never names), a block without CSS, px where rem would scale and colours written out where theme.json has a token. Returns each with its file below the theme, line as path, code, message and hint. block_no_css, px_not_rem and color_not_token are hints. You need the right to edit the theme.', 'easy-fields' ),
			array(),
			array(
				'properties' => array(
					'problems'  => array(
						'type'  => 'array',
						'items' => array( 'properties' => array( 'file' => array( 'type' => 'string' ) ) + $problem['properties'] ) + $problem,
					),
					'truncated' => $truncated,
				),
				'required'   => array( 'problems', 'truncated' ),
			),
			'check_theme',
			'can_check_theme',
			$readonly
		),
		'get-guide'           => args(
			__( 'Read the guide', 'easy-fields' ),
			__( 'Returns a short guide to Easy Fields for assistants (at most 800 words): which ability to call in which order, how a block and a field look, and one example call per ability. Read it first.', 'easy-fields' ),
			array(),
			array(
				'properties' => array(
					'guide' => array( 'type' => 'string' ),
					'words' => array( 'type' => 'integer' ),
				),
				'required'   => array( 'guide', 'words' ),
			),
			'get_guide',
			'can_define',
			$readonly
		),
		'describe-site'       => args(
			__( 'Describe the site', 'easy-fields' ),
			__( 'Returns what a block or a page on this site can use: post types you may edit, field groups and options pages by name, menu locations, the colour palette and gradients of theme.json with their CSS variables, and the image sizes. Use these slugs instead of inventing them.', 'easy-fields' ),
			array(),
			array(
				'properties' => array(
					'theme'          => array(
						'type'        => 'object',
						'description' => __( 'The active theme: name, folder (stylesheet), the parent theme (template) of a child theme, and its folder from the WordPress root. Blocks go to <path>/blocks/<name>/, post fields to <path>/fields/<post-type>/<field>/.', 'easy-fields' ),
					),
					'post_types'     => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'name'         => array( 'type' => 'string' ),
								'label'        => array( 'type' => 'string' ),
								'hierarchical' => array( 'type' => 'boolean' ),
								'groups'       => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
								'taxonomies'   => array(
									'type'        => 'array',
									'items'       => array( 'type' => 'string' ),
									'description' => __( 'Whose terms you may set with build-page.', 'easy-fields' ),
								),
								'templates'    => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
							),
						),
					),
					'options_pages'  => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'page'  => array( 'type' => 'string' ),
								'title' => array( 'type' => 'string' ),
							),
						),
					),
					'menu_locations' => array(
						'type'        => 'object',
						'description' => __( 'Location slug and its name.', 'easy-fields' ),
					),
					'palette'        => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'slug'  => array( 'type' => 'string' ),
								'name'  => array( 'type' => 'string' ),
								'color' => array( 'type' => 'string' ),
								'css'   => array( 'type' => 'string' ),
							),
						),
					),
					'gradients'      => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'slug'     => array( 'type' => 'string' ),
								'name'     => array( 'type' => 'string' ),
								'gradient' => array( 'type' => 'string' ),
								'css'      => array( 'type' => 'string' ),
							),
						),
					),
					'image_sizes'    => array(
						'type'        => 'object',
						'description' => __( 'Size name and its width, height and whether it is cropped.', 'easy-fields' ),
					),
					'truncated'      => $truncated,
				),
				'required'   => array( 'theme', 'post_types', 'options_pages', 'menu_locations', 'palette', 'gradients', 'image_sizes', 'truncated' ),
			),
			'describe_site',
			'can_define',
			$readonly
		),
		'find-usage'          => args(
			__( 'Find where a block or field is used', 'easy-fields' ),
			__( 'Lists the posts that hold a block (block, as list-blocks names it) or a stored value of a post field (field, a key from list-fields), with ID, title, post type, status and how often the block occurs. Only posts you may edit are listed. Pages through the posts: send next as after until next is 0.', 'easy-fields' ),
			array(
				'properties' => array(
					'block' => array(
						'type'        => 'string',
						'pattern'     => '^[a-z0-9-]+(/[a-z0-9-]+)?$',
						'maxLength'   => 200,
						'description' => __( 'A block name, such as acme/card or core/paragraph.', 'easy-fields' ),
					),
					'field' => array(
						'type'        => 'string',
						'maxLength'   => 64,
						'description' => __( 'The key of a post field.', 'easy-fields' ),
					),
					'after' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'limit' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => CONTENT_LIMIT,
						'default' => 50,
					),
				),
			),
			array(
				'properties' => array(
					'posts'     => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'        => array( 'type' => 'integer' ),
								'title'     => array( 'type' => 'string' ),
								'post_type' => array( 'type' => 'string' ),
								'status'    => array( 'type' => 'string' ),
								'count'     => array( 'type' => 'integer' ),
							),
						),
					),
					'next'      => array( 'type' => 'integer' ),
					'truncated' => $truncated,
				),
				'required'   => array( 'posts', 'next', 'truncated' ),
			),
			'find_usage',
			'can_define',
			$readonly
		),
		'check-content'       => args(
			__( 'Check stored content', 'easy-fields' ),
			__( 'Compares stored values with the field definitions of today: blocks in posts, post meta of field groups and, on the first page, options pages. Returns each problem with its file (post:<id> or options:<post_id>), path, code (field_renamed, type_changed, value_invalid, required_empty, link_no_target, media_missing, image_no_alt, block_unregistered), message and hint. Each message names the page, the block and the field. Nothing is changed. Pages through the posts: send next as after until next is 0.', 'easy-fields' ),
			array(
				'properties' => array(
					'post'  => array(
						'type'        => 'array',
						'items'       => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'maxItems'    => KEYS_MAX,
						'description' => __( 'Only these posts. Leave it out for every post.', 'easy-fields' ),
					),
					'after' => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'default'     => 0,
						'description' => __( 'Start after this post ID: next of the previous page.', 'easy-fields' ),
					),
					'limit' => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'maximum'     => CONTENT_LIMIT,
						'default'     => 50,
						'description' => __( 'Posts per page.', 'easy-fields' ),
					),
				),
			),
			array(
				'properties' => array(
					'problems'  => array(
						'type'  => 'array',
						'items' => array( 'properties' => array( 'file' => array( 'type' => 'string' ) ) + $problem['properties'] ) + $problem,
					),
					'next'      => array(
						'type'        => 'integer',
						'description' => __( 'The after of the next page, 0 when this was the last.', 'easy-fields' ),
					),
					'truncated' => $truncated,
				),
				'required'   => array( 'problems', 'next', 'truncated' ),
			),
			'check_content',
			'can_check_content',
			$readonly
		),
	);
}

function can_check_content(): bool {
	return current_user_can( 'manage_options' );
}

/** @return array<string,mixed>|\WP_Error */
function check_content( $input = null ) {
	$input = input( $input );
	$ids   = array_values( array_filter( array_map( 'intval', (array) ( $input['post'] ?? array() ) ), static fn( int $id ): bool => $id > 0 ) );
	if ( count( $ids ) > KEYS_MAX ) {
		/* translators: %d: the most posts one call takes */
		return new \WP_Error( 'easy_fields_too_many_posts', sprintf( __( 'Send at most %d posts per call.', 'easy-fields' ), KEYS_MAX ), array( 'status' => 400 ) );
	}
	$after = max( 0, (int) ( $input['after'] ?? 0 ) );
	$last  = $after;
	$page  = Lib\content\posts( $after, min( CONTENT_LIMIT, max( 1, (int) ( $input['limit'] ?? 50 ) ) ), $ids );
	$problems = 0 === $after && array() === $ids ? Lib\content\options( 'UnleashWP\\Fields\\options_can' ) : array();
	$size     = reply_size(
		array(
			'problems'  => $problems,
			'next'      => PHP_INT_MAX,
			'truncated' => true,
		)
	);
	$next     = $page['next'];
	$taken    = 0;
	// Whole posts only, so next never skips a problem. A post too large on its own is cut.
	foreach ( $page['by_post'] as $id => $found ) {
		if ( array() === $found || ! current_user_can( 'edit_post', (int) $id ) ) {
			$last = (int) $id;
			continue;
		}
		$add = array_sum( array_map( static fn( array $p ): int => json_size( $p ) + 1, $found ) );
		if ( $taken > 0 && $size + $add > REPLY_BUDGET ) {
			$next = $last;
			break;
		}
		$problems = array_merge( $problems, $found );
		$size    += $add;
		$last     = (int) $id;
		++$taken;
	}
	return envelope_fits(
		array(
			'problems'  => $problems,
			'next'      => $next,
			'truncated' => false,
		),
		array( 'problems' )
	);
}

function can_define(): bool {
	return current_user_can( 'edit_posts' );
}

/**
 * PHP writes an empty array as [], and {} is the schema that takes anything.
 *
 * @param mixed $schema
 * @return mixed
 */
function as_schema( $schema ) {
	if ( ! is_array( $schema ) ) {
		return $schema;
	}
	foreach ( array( 'items', 'properties' ) as $word ) {
		if ( isset( $schema[ $word ] ) && is_array( $schema[ $word ] ) ) {
			$schema[ $word ] = 'items' === $word ? as_schema( $schema[ $word ] ) : (object) array_map( __NAMESPACE__ . '\\as_schema', $schema[ $word ] );
		}
	}
	return (object) $schema;
}

/** @return array<string,mixed> */
function type_entry( array $entry ): array {
	$entry['options'] = (object) array_map( __NAMESPACE__ . '\\as_schema', $entry['options'] );
	return $entry;
}

// What easy_fields_get() gives, by type; a type of another plugin says nothing here.
const RETURNS = array(
	'string'           => 'the text',
	'integer'          => 'the number',
	'number'           => 'the number',
	'boolean'          => 'true or false',
	'textarea'         => 'the text',
	'wysiwyg'          => 'HTML cleaned by wp_kses_post()',
	'true_false'       => 'true or false',
	'select'           => 'the chosen value (a list with multiple); html => true gives the label',
	'radio'            => 'the chosen value; html => true gives the label',
	'button_group'     => 'the chosen value; html => true gives the label',
	'checkbox'         => 'a list of values; html => true gives the labels',
	'image'            => 'array of id, url, alt, width, height, or null; html => true gives the img tag',
	'file'             => 'array of id, url, filename, mime, or null; html => true gives a link',
	'link'             => 'the URL or null; format => array gives url, title, target; html => true gives the link',
	'color'            => 'a CSS colour or null',
	'date_picker'      => 'Y-m-d or null',
	'date_time_picker' => 'Y-m-d H:i:s or null',
	'time_picker'      => 'H:i:s or null',
	'oembed'           => 'the URL; html => true gives the embed',
	'email'            => 'the address; html => true gives a mailto link',
	'url'              => 'the URL; html => true gives the link',
	'tel'              => 'the number as typed; html => true gives a tel link',
);

// Types whose html => true output is the best line for render.php.
const HTML_TYPES = array( 'wysiwyg', 'image', 'file', 'link', 'oembed', 'select', 'radio', 'button_group', 'checkbox', 'email', 'url', 'tel' );

/**
 * @param array<string,mixed> $entry a catalogue entry
 * @return array<string,mixed>
 */
function recipe( array $entry ): array {
	$name = (string) $entry['name'];
	$definition = Lib\scaffold\field(
		array(
			'name' => 'field',
			'type' => $name,
		)
	);
	// A tab, accordion or message stores and prints nothing.
	if ( 'layout' === ( $entry['kind'] ?? '' ) ) {
		return array( 'definition' => array( 'field' => $definition ) );
	}
	$out = array(
		'definition' => array( 'field' => $definition ),
		'stored'     => Lib\samples\value( array( 'type' => $name ) ),
	);
	if ( isset( RETURNS[ $name ] ) ) {
		$out['returns'] = RETURNS[ $name ];
	}
	$out['render'] = in_array( $name, array( 'oembed', 'image' ), true )
		? "<?php echo wp_kses( easy_fields_get( 'field', \$block, array( 'html' => true ) ), easy_fields_printed_html() ); ?>"
		: ( in_array( $name, HTML_TYPES, true )
		? "<?php echo wp_kses_post( easy_fields_get( 'field', \$block, array( 'html' => true ) ) ); ?>"
		: ( 'boolean' === ( $entry['attribute_type'] ?? '' ) ? "<?php if ( easy_fields_get( 'field', \$block ) ) : ?>...<?php endif; ?>" : "<?php echo esc_html( (string) easy_fields_get( 'field', \$block ) ); ?>" ) );
	// A list or an object cannot be printed as text; how is the type's own business.
	if ( array() !== array_intersect( array( 'array', 'object' ), array_merge( array( $entry['attribute_type'] ?? '' ), (array) ( $entry['attribute_types'] ?? array() ) ) ) && ! in_array( $name, HTML_TYPES, true ) && 'oembed' !== $name ) {
		unset( $out['render'] );
	}
	return $out;
}

/** @return array<string,mixed>|\WP_Error */
function list_field_types( $input = null ) {
	$input = input( $input );
	$keys  = picked( $input ) ?? ( 'full' === ( $input['detail'] ?? 'names' ) ? null : array( 'kind' ) );
	$cook  = null === $keys || in_array( 'recipe', $keys, true );
	$all   = array_map( static fn( array $entry ): array => only( $cook ? $entry + array( 'recipe' => recipe( $entry ) ) : $entry, $keys, 'name' ), Lib\validate\catalogue() );
	$reply = array(
		'version'   => defined( 'EASY_FIELDS_VERSION' ) ? (string) EASY_FIELDS_VERSION : '',
		'library'   => Lib\version(),
		'types'     => array(),
		'omitted'   => array_column( $all, 'name' ),
		'truncated' => false,
	);
	$reply = envelope_fits( $reply, array( 'omitted' ) );
	if ( is_wp_error( $reply ) ) {
		return $reply;
	}
	$left    = REPLY_BUDGET - reply_size( $reply );
	$omitted = array();
	foreach ( array_slice( $all, 0, count( $reply['omitted'] ) ) as $entry ) {
		$item = isset( $entry['options'] ) ? type_entry( $entry ) : $entry;
		// Naming every type comes first; a recipe nobody asked for by name takes what room is left.
		if ( null === $keys ) {
			unset( $item['recipe'] );
		}
		$cost = json_size( $item ) + 1 - json_size( $entry['name'] );
		if ( $cost > $left ) {
			$omitted[] = $entry['name'];
			continue;
		}
		$reply['types'][] = $item;
		$left            -= $cost;
	}
	$recipes = null === $keys ? array_column( $all, 'recipe', 'name' ) : array();
	foreach ( $reply['types'] as &$item ) {
		$cost = isset( $recipes[ $item['name'] ] ) ? json_size( array( 'recipe' => $recipes[ $item['name'] ] ) ) : $left + 1;
		if ( $cost <= $left ) {
			$item['recipe'] = $recipes[ $item['name'] ];
			$left          -= $cost;
		}
	}
	unset( $item );
	$reply['omitted'] = $omitted;
	$off              = unavailable_list();
	if ( array() !== $off && reply_size( $reply + array( 'unavailable' => $off ) ) <= REPLY_BUDGET ) {
		$reply['unavailable'] = $off;
	}
	return $reply;
}

/** @return list<array{name:string,registered:bool,message:string,url:string,link:string}> */
function unavailable_list(): array {
	if ( ! function_exists( '\\UnleashWP\\Fields\\unavailable_types' ) ) {
		return array();
	}
	$types = Lib\types();
	$out   = array();
	foreach ( Lib\unavailable_types( $types ) as $name => $why ) {
		$out[] = array(
			'name'       => (string) $name,
			'registered' => isset( $types[ $name ] ),
		) + $why;
	}
	return $out;
}

/** @return array<string,mixed>|\WP_Error */
function get_field_schema( $input = null ) {
	$name = input( $input )['type'] ?? '';
	$name = is_string( $name ) ? $name : '';
	$all  = Lib\validate\catalogue();
	$one  = Lib\validate\describe( $name, $all );
	if ( null === $one ) {
		foreach ( unavailable_list() as $off ) {
			if ( $off['name'] === $name && ! $off['registered'] ) {
				$text = sprintf(
					/* translators: 1: the type that was asked for, 2: why it is missing and what to do, from the plugin behind it */
					__( 'No active plugin brings the field type "%1$s". %2$s', 'easy-fields' ),
					$name,
					$off['message'] . ( '' === $off['url'] ? '' : ' ' . $off['link'] . ': ' . $off['url'] )
				);
				return new \WP_Error(
					'easy_fields_type_unavailable',
					short( $text ),
					array(
						'status'      => 404,
						'unavailable' => array_diff_key( $off, array( 'name' => true, 'registered' => true ) ),
					)
				);
			}
		}
		$known = array_column( $all, 'name' );
		$text  = sprintf(
			/* translators: 1: the type that was asked for, 2: a hint in English naming the known types */
			__( '"%1$s" is no field type this site knows; %2$s', 'easy-fields' ),
			$name,
			Lib\validate\type_hint( $name, $known )
		);
		return new \WP_Error( 'easy_fields_unknown_type', short( $text ), array( 'status' => 404 ) );
	}
	unset( $one['options'] );
	$one['schema']['properties'] = array_map( __NAMESPACE__ . '\\as_schema', $one['schema']['properties'] );
	$reply                       = $one + array( 'truncated' => false );
	// A huge option list gives way first: each property keeps its type only.
	if ( reply_size( $reply ) > REPLY_BUDGET ) {
		$bare                          = static fn( $schema ): object => (object) array_intersect_key( (array) $schema, array( 'type' => true ) );
		$reply['schema']['properties'] = array_map( $bare, $reply['schema']['properties'] );
		$reply['truncated']            = true;
	}
	return envelope_fits( $reply, array() );
}

/**
 * @param mixed $value
 * @return array<mixed>|\WP_Error
 */
function definition( $value ) {
	$big = new \WP_Error( 'easy_fields_definition_too_large', __( 'The definition is too large to check. Check fewer fields at a time.', 'easy-fields' ), array( 'status' => 400 ) );
	$text = is_string( $value );
	if ( $text ) {
		if ( strlen( $value ) > DEFINITION_TEXT_MAX ) {
			return $big;
		}
		$value = json_decode( $value, true, DEFINITION_DEPTH + 1 );
		if ( JSON_ERROR_DEPTH === json_last_error() ) {
			return $big;
		}
	}
	$value = $value instanceof \stdClass ? (array) $value : $value;
	if ( ! is_array( $value ) ) {
		return new \WP_Error( 'easy_fields_definition_not_json', __( 'Send the definition as a JSON object.', 'easy-fields' ), array( 'status' => 400 ) );
	}
	if ( ! $text ) {
		$encoded = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $encoded || strlen( $encoded ) > DEFINITION_TEXT_MAX ) {
			return $big;
		}
	}
	$nodes = 0;
	return within( $value, 1, $nodes ) ? $value : $big;
}

function within( array $value, int $depth, int &$nodes ): bool {
	if ( $depth > DEFINITION_DEPTH ) {
		return false;
	}
	foreach ( $value as $key => $item ) {
		if ( ++$nodes > DEFINITION_NODES || strlen( (string) $key ) > DEFINITION_STRING ) {
			return false;
		}
		if ( is_array( $item ) ? ! within( $item, $depth + 1, $nodes ) : is_string( $item ) && strlen( $item ) > DEFINITION_STRING ) {
			return false;
		}
	}
	return true;
}

/** @return array<string,mixed>|\WP_Error */
function validate_definition( $input = null ) {
	$input = input( $input );
	if ( array_key_exists( 'block', $input ) === array_key_exists( 'fields', $input ) ) {
		return new \WP_Error( 'easy_fields_block_or_fields', __( 'Send either block or fields.', 'easy-fields' ), array( 'status' => 400 ) );
	}
	$block      = array_key_exists( 'block', $input );
	$definition = definition( $block ? $input['block'] : $input['fields'] );
	if ( is_wp_error( $definition ) ) {
		return $definition;
	}
	$counted = $block ? array( $definition['easy_fields'] ?? array(), $definition['attributes'] ?? array() ) : array( $definition );
	foreach ( $counted as $list ) {
		if ( is_array( $list ) && count( $list ) > KEYS_MAX ) {
			/* translators: %d: the most fields one check takes */
			return new \WP_Error( 'easy_fields_definition_too_large', sprintf( __( 'Check at most %d fields at a time.', 'easy-fields' ), KEYS_MAX ), array( 'status' => 400 ) );
		}
	}
	Lib\validate\notices( true );
	if ( $block ) {
		// A render callback from outside is never taken. has_render stands for it.
		$args = array_intersect_key( $definition, array_flip( array( 'name', 'easy_fields', 'attributes', 'supports', 'extends' ) ) );
		if ( ! isset( $args['extends'] ) && rest_sanitize_boolean( $definition['has_render'] ?? true ) ) {
			$args['render_callback'] = static fn(): string => '';
		}
		$problems = Lib\validate\block( $args );
	} else {
		// A group's check runs the site's type callbacks unguarded.
		try {
			$problems = Lib\validate\group( $definition );
		} catch ( \Throwable $error ) {
			Lib\validate\notices( false );
			return new \WP_Error( 'easy_fields_check_threw', __( 'Checking the fields failed. Register them and read the notices.', 'easy-fields' ), array( 'status' => 500 ) );
		}
	}
	Lib\validate\notices( false );
	// A notice of the check is a warning here: the definition stays valid.
	$notices  = array_filter( $problems, static fn( array $p ): bool => in_array( $p['code'], Lib\validate\NOTICES, true ) );
	$problems = array_diff_key( $problems, $notices );
	$warnings = array_merge( array_values( $notices ), default_warnings( $block ? ( is_array( $definition['easy_fields'] ?? null ) ? $definition['easy_fields'] : array() ) : $definition ) );
	return envelope_fits(
		array(
			'valid'     => array() === $problems,
			'problems'  => array_values( $problems ),
		) + ( array() === $warnings ? array() : array( 'warnings' => $warnings ) ) + array(
			'truncated' => false,
		),
		array( 'problems', 'warnings' )
	);
}

/**
 * A default the field's type would refuse as a value, by the type's own check. A warning, not a problem: a
 * definition that was fine before stays valid.
 *
 * @param array<string,mixed> $fields
 * @return list<array{path:string,code:string,message:string,hint:string}>
 */
function default_warnings( array $fields ): array {
	$out = array();
	foreach ( $fields as $key => $field ) {
		$default = is_array( $field ) ? ( $field['default'] ?? null ) : null;
		if ( null === $default || '' === $default || ! is_string( $field['type'] ?? null ) ) {
			continue;
		}
		try {
			$attribute = Lib\field_attributes( array( (string) $key => $field ) )['fields'][ (string) $key ] ?? null;
			$label     = is_string( $field['label'] ?? null ) && '' !== $field['label'] ? $field['label'] : (string) $key;
			$said      = is_array( $attribute ) ? Lib\type_refusal( $attribute, $default, $label ) : null;
		} catch ( \Throwable $error ) {
			continue;
		}
		if ( null !== $said ) {
			$out[] = Lib\validate\problem( $key . '.default', 'bad_default', short( $said ), 'change the default to a value the field accepts, or remove it' );
		}
	}
	return $out;
}

/**
 * A folder of this WordPress from its root, never an absolute server path.
 *
 * @param string $dir the folder core gives; '' is returned when it lies outside the root, as a guess would mislead
 */
function from_root( string $dir ): string {
	$dir  = str_replace( '\\', '/', rtrim( $dir, '/\\' ) );
	$root = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
	if ( str_starts_with( $dir . '/', $root ) ) {
		return trim( substr( $dir, strlen( $root ) ), '/' );
	}
	return '';
}

/**
 * The active theme: the folder a block or a field folder goes into is path.
 *
 * @return array<string,string>
 */
function theme_info(): array {
	$folder = function_exists( 'get_stylesheet' ) ? (string) get_stylesheet() : 'theme';
	$parent = function_exists( 'get_template' ) ? (string) get_template() : $folder;
	$name   = function_exists( 'wp_get_theme' ) ? (string) wp_get_theme()->get( 'Name' ) : '';
	$dir    = function_exists( 'get_stylesheet_directory' ) ? (string) get_stylesheet_directory() : '';
	return array(
		'name'       => '' !== $name ? $name : $folder,
		'stylesheet' => $folder,
	) + ( $parent !== $folder ? array( 'template' => $parent ) : array() ) + array(
		'path' => from_root( $dir ),
	);
}

function base_folder( string $where ): string {
	return 'plugins' === $where ? ( defined( 'WP_PLUGIN_DIR' ) ? from_root( WP_PLUGIN_DIR ) : '' ) : theme_info()['path'];
}

/**
 * Each file with the full folder it is saved in, from the WordPress root; path stays as it was.
 *
 * @param list<array{path:string,content:string}> $files
 * @param string                                  $where "theme" or "plugins"
 * @return list<array{path:string,target:string,content:string}>
 */
function targeted( array $files, string $where ): array {
	$base = base_folder( $where );
	if ( '' === $base ) {
		return $files;
	}
	return array_map( static fn( array $file ): array => array( 'path' => $file['path'], 'target' => $base . '/' . $file['path'] ) + $file, $files );
}

/** One sentence that the plugin writes nothing, then what makes the result exist; empty without files. */
function save_note( array $files, string $where, string $after ): string {
	if ( array() === $files ) {
		return '';
	}
	$text = 'plugins' === $where
		? __( 'The plugin does not write these files: save each at its target.', 'easy-fields' )
		: __( 'The plugin does not write these files: save each at its target in the active theme.', 'easy-fields' );
	// Without a known folder there is no target: path is meant from the theme's or the plugins' folder.
	$where_note = '' === base_folder( $where ) ? ( 'plugins' === $where ? __( 'The plugins folder lies outside the WordPress root: save each path in it.', 'easy-fields' ) : __( 'The theme lies outside the WordPress root: save each path in the active theme\'s folder.', 'easy-fields' ) ) : '';
	return trim( $text . ' ' . $where_note . ' ' . $after );
}

/**
 * Which options the files hold only as a sample, "thing (choices)", so the caller knows to replace them.
 *
 * @param array<string,list<string>> $filled field name => options
 */
function filled_note( array $filled ): string {
	if ( array() === $filled ) {
		return '';
	}
	$list = array_map( static fn( string $name, array $keys ): string => $name . ' (' . implode( ', ', $keys ) . ')', array_keys( $filled ), $filled );
	/* translators: %s: field names with the options in brackets */
	return sprintf( __( 'A sample was put in for options you did not send: %s. A list of fields gets one sample field. Replace it in the files, or send the option.', 'easy-fields' ), implode( ', ', $list ) );
}

/** @return array<string,mixed>|\WP_Error */
function scaffold_block( $input = null ) {
	$input = input( $input );
	$text = definition( $input );
	if ( is_wp_error( $text ) ) {
		return $text;
	}
	$theme = function_exists( 'get_template' ) && function_exists( 'UnleashWP\\Fields\\block_namespace' ) ? Lib\block_namespace( get_template() ) : 'theme';
	// The folder loader registers a block without namespace under the theme's, so its CSS class carries that.
	$made = Lib\scaffold\block( $text + array( 'tokens' => theme_tokens(), 'namespace' => $theme ) );
	$out  = envelope_fits(
		array(
			'valid'     => array() === $made['problems'],
			'note'      => trim( save_note( $made['files'], 'theme', __( 'The block exists once the files are saved.', 'easy-fields' ) ) . ' ' . ( array() === $made['files'] ? '' : filled_note( $made['filled'] ?? array() ) ) ),
			'files'     => targeted( $made['files'], 'theme' ),
			'problems'  => $made['problems'],
			'truncated' => false,
		),
		array( 'problems' ),
		__( 'The block would be too large to send. Make it with fewer fields, or with shorter labels.', 'easy-fields' )
	);
	return $out;
}

/**
 * The middle spacing and font size of theme.json, for a scaffolded style.css to use.
 *
 * @return array{spacing?:string,font_size?:string}
 */
function theme_tokens(): array {
	$out = array();
	// A direct call outside a full WordPress gets the rem sizes.
	if ( ! function_exists( 'wp_get_global_settings' ) ) {
		return $out;
	}
	foreach ( array( 'spacing' => array( 'spacing', 'spacingSizes' ), 'font_size' => array( 'typography', 'fontSizes' ) ) as $key => $path ) {
		$slugs = array();
		foreach ( (array) wp_get_global_settings( $path ) as $origin ) {
			foreach ( (array) $origin as $entry ) {
				if ( is_array( $entry ) && is_string( $entry['slug'] ?? null ) ) {
					$slugs[] = $entry['slug'];
				}
			}
		}
		if ( array() !== $slugs ) {
			$out[ $key ] = in_array( 'medium', $slugs, true ) ? 'medium' : $slugs[ intdiv( count( $slugs ), 2 ) ];
		}
	}
	return $out;
}

/**
 * @param array{files:list<array>,problems:list<array>,filled?:array<string,list<string>>} $made
 * @return array<string,mixed>|\WP_Error
 */
function made_files( array $made, string $after = '' ) {
	return envelope_fits(
		array(
			'valid'     => array() === $made['problems'],
			'note'      => trim( save_note( $made['files'], 'theme', $after ) . ' ' . ( array() === $made['files'] ? '' : filled_note( $made['filled'] ?? array() ) ) ),
			'files'     => targeted( $made['files'], 'theme' ),
			'problems'  => $made['problems'],
			'truncated' => false,
		),
		array( 'problems' ),
		__( 'The files would be too large to send. Make them with fewer fields, or with shorter labels.', 'easy-fields' )
	);
}

/** @return array<string,mixed>|\WP_Error */
function scaffold_fields( $input = null ) {
	$input = definition( input( $input ) );
	if ( is_wp_error( $input ) ) {
		return $input;
	}
	return made_files( Lib\scaffold\fields( $input ), __( 'The fields exist once the folders are saved; a field group is made by these files or by easy_fields_register_group() in PHP.', 'easy-fields' ) );
}

/** @return array<string,mixed>|\WP_Error */
function scaffold_options_page( $input = null ) {
	$input = definition( input( $input ) );
	if ( is_wp_error( $input ) ) {
		return $input;
	}
	return made_files( Lib\scaffold\options_page( $input ), __( 'Require the file from functions.php; the page exists after that.', 'easy-fields' ) );
}

/** @return array<string,mixed>|\WP_Error */
function scaffold_field_type( $input = null ) {
	$made = Lib\scaffold\field_type( input( $input ) );
	return array(
		'valid'     => array() === $made['problems'],
		'note'      => save_note( $made['files'], 'plugins', __( 'Activate the plugin; the type exists after that.', 'easy-fields' ) ),
		'files'     => targeted( $made['files'], 'plugins' ),
		'problems'  => $made['problems'],
		'truncated' => false,
	);
}

function our_block( \WP_Block_Type $type ): bool {
	if ( ! empty( $type->supports['autoRegister'] ) ) {
		return true;
	}
	foreach ( (array) $type->attributes as $attribute ) {
		if ( is_array( $attribute ) && array_key_exists( Lib\MARKER, $attribute ) ) {
			return true;
		}
	}
	return false;
}

/** @return array<string,array<string,mixed>> the block's fields, without the attributes core gives every block */
function block_fields( \WP_Block_Type $type ): array {
	return array_diff_key( array_filter( (array) $type->attributes, 'is_array' ), array_flip( Lib\validate\CORE_ATTRIBUTES ) );
}

// Never the server's full path.
function block_path( string $file ): string {
	$file = str_replace( '\\', '/', $file );
	foreach ( array( get_stylesheet_directory(), get_template_directory() ) as $dir ) {
		$dir = rtrim( str_replace( '\\', '/', $dir ), '/' ) . '/';
		if ( str_starts_with( $file, $dir ) ) {
			return substr( $file, strlen( $dir ) );
		}
	}
	return Lib\short_path( $file );
}

/** @return array<string,mixed>|\WP_Error */
function list_blocks( $input = null ) {
	$keys  = picked( input( $input ) );
	$only  = array_map( 'strval', (array) ( input( $input )['names'] ?? array() ) );
	$files = current_user_can( 'edit_theme_options' ) && function_exists( 'UnleashWP\\Fields\\folder_blocks' ) ? Lib\folder_blocks() : array();
	$types = \WP_Block_Type_Registry::get_instance()->get_all_registered();
	ksort( $types );
	$reply = array(
		'blocks'        => array(),
		'groups'        => array(),
		'options_pages' => array(),
		'truncated'     => false,
	);
	foreach ( $types as $name => $type ) {
		$added = Lib\extended_blocks()[ $name ]['added'] ?? null;
		if ( ( null === $added && ! our_block( $type ) ) || ( array() !== $only && ! in_array( (string) $name, $only, true ) ) ) {
			continue;
		}
		$fields = array();
		$own    = block_fields( $type );
		foreach ( null === $added ? $own : array_intersect_key( $own, array_flip( $added ) ) as $key => $attribute ) {
			// What a block support adds (colours, font size) is styling: still listed, as before, but marked.
			$support = in_array( (string) $key, SUPPORT_ATTRIBUTES, true ) && ! array_key_exists( Lib\MARKER, $attribute ) && ! isset( Lib\recorded()[ $name ][ $key ] );
			// Core's types keep "required" in the editor record, not on the attribute.
			$needed = array( 'required' => true === ( Lib\recorded()[ $name ][ $key ]['options']['required'] ?? null ) );
			$field  = describe( (string) $key, $needed + $attribute, $keys );
			// What build-page would refuse is not called editable.
			if ( $support && in_array( $key, DESIGN_KEYS, true ) && isset( $field['editable'] ) && ( design_locked( $type, (string) $key ) || ( 'align' === $key && array() === block_aligns( $type ) ) ) ) {
				$field['editable'] = false;
			}
			if ( $support && 'align' === $key && isset( $field['options'] ) && array() !== block_aligns( $type ) ) {
				$field['options'] = (object) array( 'choices' => block_aligns( $type ) );
			}
			if ( null === $keys || in_array( 'example', $keys, true ) ) {
				$field['example'] = Lib\samples\value( $attribute );
			}
			if ( $support ) {
				$field['support'] = true;
			}
			$fields[] = $field;
		}
		$entry = array(
			'name'   => (string) $name,
			'title'  => (string) ( $type->title ?? '' ),
			'fields' => $fields,
		);
		if ( is_string( $type->description ?? null ) && '' !== $type->description ) {
			$entry['description'] = $type->description;
		}
		if ( null !== $added ) {
			$entry['extends'] = true;
		} elseif ( isset( $files[ $name ] ) ) {
			$entry['path'] = block_path( $files[ $name ] );
		}
		$reply['blocks'][] = $entry;
	}
	foreach ( Lib\post_groups() as $post_type => $groups ) {
		$object = get_post_type_object( (string) $post_type );
		if ( null === $object || ! current_user_can( $object->cap->edit_posts ) ) {
			continue;
		}
		foreach ( $groups as $name => $group ) {
			$reply['groups'][] = array(
				'post_type' => (string) $post_type,
				'name'      => (string) ( $group['name'] ?? $name ),
				'title'     => (string) ( $group['title'] ?? '' ),
			);
		}
	}
	if ( function_exists( 'UnleashWP\\Fields\\options_pages' ) ) {
		foreach ( Lib\options_pages() as $slug => $settings ) {
			if ( array() !== ( Lib\options_group_store()[ $slug ] ?? array() ) && Lib\options_can( (string) $slug ) ) {
				$reply['options_pages'][] = array(
					'page'  => (string) $slug,
					'title' => (string) $settings['page_title'],
				);
			}
		}
	}
	return envelope_fits( $reply, array( 'blocks', 'groups', 'options_pages' ), __( 'The reply would be too large. Ask with fewer keys in fields.', 'easy-fields' ) );
}

/**
 * @param array<string,mixed> $attribute
 * @return mixed
 */
function preview_value( array $attribute, bool $sent, $value ) {
	if ( ! $sent ) {
		return Lib\samples\value( $attribute );
	}
	$resolved = Lib\resolve_field( $attribute );
	if ( null !== $resolved['type'] && null !== $resolved['type']['sanitize'] ) {
		return call_user_func( $resolved['type']['sanitize'], $value, $resolved['options'] );
	}
	return Lib\plain( rest_sanitize_value_from_schema( $value, array_intersect_key( $attribute, array( 'type' => true, 'enum' => true ) ) ) );
}

// Checked on the text without strings and comments, so neither hides a word nor fakes one.
function preview_query( $query ): string {
	$query = (string) $query;
	$bare  = preg_replace_callback(
		'~`(?:[^`]|``)*`|\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|/\*(!?)[0-9]*(.*?)\*/|#[^\n]*|--(?:[ \t\r\f\x0B][^\n]*|(?=\n)|$)~s',
		// MySQL runs the body of /*! ... */, so it stays.
		static fn( array $m ): string => match ( $m[0][0] ) {
			'`'      => '`name`',
			'\'', '"' => "''",
			default  => '!' === ( $m[1] ?? '' ) ? ' ' . $m[2] . ' ' : ' ',
		},
		$query
	);
	// The regex gave up (backtrack limit), so what it could not read counts as no read.
	if ( null === $bare ) {
		return '';
	}
	$read  = 1 === preg_match( '/^\s*(SELECT|SHOW|DESCRIBE|EXPLAIN)\b/i', $bare );
	return $read && 1 !== preg_match( '/\bINTO\b|\bFOR\s+(UPDATE|SHARE)\b|\bLOCK\s+IN\s+SHARE\s+MODE\b|\b(GET|RELEASE)_LOCK\s*\(/i', $bare ) ? $query : '';
}

/**
 * Runs a draw with writes, mail and web requests held back, and takes the guards off after, after a throw too.
 *
 * @param callable():string $draw
 * @return string|\WP_Error
 */
function drawn( callable $draw ) {
	// A preview writes and sends nothing, though a render may.
	$held   = static fn() => new \WP_Error( 'easy_fields_preview', __( 'Nothing is saved or sent in a preview.', 'easy-fields' ) );
	$guards = array(
		array( 'query', __NAMESPACE__ . '\\preview_query', 1 ),
		array( 'pre_wp_mail', '__return_false', 1 ),
		array( 'pre_http_request', $held, 1 ),
	);
	foreach ( $guards as $guard ) {
		add_filter( $guard[0], $guard[1], PHP_INT_MAX, $guard[2] );
	}
	// A persistent object cache takes transients past the database, and core has no filter that turns a transient write down.
	$suspended = wp_suspend_cache_addition();
	$external  = wp_using_ext_object_cache();
	wp_suspend_cache_addition( true );
	wp_using_ext_object_cache( false );
	try {
		return (string) $draw();
	} catch ( \Throwable $error ) {
		return new \WP_Error( 'easy_fields_render_threw', __( 'Drawing the block failed. Run wp easy-fields check and read the notices.', 'easy-fields' ), array( 'status' => 500 ) );
	} finally {
		foreach ( $guards as $guard ) {
			remove_filter( $guard[0], $guard[1], PHP_INT_MAX );
		}
		wp_using_ext_object_cache( $external );
		wp_suspend_cache_addition( $suspended );
	}
}

/**
 * A preview that shows nothing says why, so an empty string is never the whole answer.
 *
 * @param array<string,mixed> $attrs the values drawn
 * @return array{note?:string,missing?:list<string>}
 */
function empty_note( string $html, array $attrs ): array {
	if ( '' !== trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES ) ) || 1 === preg_match( '/<(img|svg|video|audio|iframe|picture|canvas)\b/i', $html ) ) {
		return array();
	}
	$missing = array_values( array_map( 'strval', array_keys( array_filter( $attrs, static fn( $value ): bool => null === $value || '' === $value || array() === $value ) ) ) );
	return array(
		'note'    => array() === $missing
			? __( 'The block drew nothing with these values. Its render may print only under a condition: read its render.php, or run wp easy-fields check.', 'easy-fields' )
			/* translators: %s: field keys, comma separated */
			: sprintf( __( 'The block drew nothing. These fields have no value: %s. Send values for them.', 'easy-fields' ), implode( ', ', $missing ) ),
		'missing' => $missing,
	);
}

/** @return array<string,mixed>|\WP_Error */
function render_preview( $input = null ) {
	$input = input( $input );
	$over  = too_many( $input, 'values' );
	if ( null !== $over ) {
		return $over;
	}
	$name = is_string( $input['block'] ?? null ) ? $input['block'] : '';
	$type = '' === $name ? null : \WP_Block_Type_Registry::get_instance()->get_registered( $name );
	if ( null === $type || ! our_block( $type ) || ! $type->is_dynamic() ) {
		/* translators: %s: the block name asked for */
		return new \WP_Error( 'easy_fields_unknown_block', sprintf( __( 'There is no block "%s" with fields. Ask list-blocks for the names.', 'easy-fields' ), short( $name ) ) . ' ' . __( 'A block you just made exists only after its files are saved in the theme.', 'easy-fields' ), array( 'status' => 404 ) );
	}
	$values = $input['values'] ?? array();
	$values = $values instanceof \stdClass ? (array) $values : ( is_array( $values ) ? $values : array() );
	$fields = block_fields( $type );
	$extra  = array_diff( array_map( 'strval', array_keys( $values ) ), array_map( 'strval', array_keys( $fields ) ) );
	if ( array() !== $extra ) {
		/* translators: %s: a field key the block does not have */
		return new \WP_Error( 'easy_fields_unknown_field', sprintf( __( 'The block has no field "%s". Ask list-blocks for its fields.', 'easy-fields' ), short( (string) reset( $extra ) ) ), array( 'status' => 400 ) );
	}
	$attrs    = array();
	$rejected = array();
	foreach ( $fields as $key => $attribute ) {
		$sent          = array_key_exists( $key, $values );
		$attrs[ $key ] = preview_value( $attribute, $sent, $values[ $key ] ?? null );
		// The check of update-field-values, only for values the caller sent: the samples are ours.
		$why = $sent ? refusal( (string) $key, $attribute, $values[ $key ], 0 ) : null;
		// Rows judge the values inside them in a second step, as a save does.
		$rows = $sent && null === $why ? Lib\composite( $attribute )['refusal'] ?? null : null;
		$said = is_callable( $rows ) ? $rows( $values[ $key ], null ) : null;
		$why  = null === $said ? $why : array( 'reason' => 'refused', 'message' => short( $said ) );
		if ( null !== $why ) {
			$rejected[] = array( 'key' => (string) $key ) + $why;
		}
	}
	$html = drawn(
		static fn(): string => render_block(
			array(
				'blockName'    => $name,
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		)
	);
	if ( is_wp_error( $html ) ) {
		return $html;
	}
	return envelope_fits( array( 'html' => $html ) + empty_note( $html, $attrs ) + ( array() === $rejected ? array() : array( 'rejected' => $rejected ) ), array(), __( 'The preview would be too large to send. Send shorter values.', 'easy-fields' ) );
}

/**
 * Presets as a block or a stylesheet names them: slug, name, value and the CSS variable.
 *
 * @return list<array<string,string>>
 */
function presets( array $path, string $value, string $kind ): array {
	$out = array();
	$sets = (array) wp_get_global_settings( $path );
	// A theme that switches WordPress's own colors off offers none of them, so neither do we.
	if ( false === wp_get_global_settings( array( 'color', 'color' === $kind ? 'defaultPalette' : 'defaultGradients' ) ) ) {
		unset( $sets['default'] );
	}
	foreach ( $sets as $origin ) {
		foreach ( (array) $origin as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['slug'] ?? null ) && is_string( $entry[ $value ] ?? null ) ) {
				$out[ $entry['slug'] ] = array(
					'slug' => $entry['slug'],
					'name' => is_string( $entry['name'] ?? null ) ? $entry['name'] : $entry['slug'],
					$value => $entry[ $value ],
					'css'  => 'var(--wp--preset--' . $kind . '--' . _wp_to_kebab_case( $entry['slug'] ) . ')',
				);
			}
		}
	}
	return array_values( $out );
}

// A field the block defines itself, which no setting of core takes over.
function own_field( string $block, string $key, ?array $attribute ): bool {
	return null !== $attribute && ( array_key_exists( Lib\MARKER, $attribute ) || isset( Lib\recorded()[ $block ][ $key ] ) );
}

/** @return array<string,list<string>> */
function styled_blocks(): array {
	$out = array();
	foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
		$styles = style_names( $type );
		if ( array() !== $styles ) {
			$out[ (string) $name ] = $styles;
		}
	}
	return $out;
}

/** @return array<string,mixed>|\WP_Error */
function describe_site( $input = null ) {
	$groups = Lib\post_groups();
	$types  = array();
	foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $name => $object ) {
		if ( 'attachment' === $name || ! current_user_can( $object->cap->edit_posts ) ) {
			continue;
		}
		$types[] = array(
			'name'         => (string) $name,
			'label'        => (string) $object->label,
			'hierarchical' => (bool) $object->hierarchical,
			'groups'       => array_values( array_map( static fn( $group, $key ): string => (string) ( $group['name'] ?? $key ), $groups[ $name ] ?? array(), array_keys( $groups[ $name ] ?? array() ) ) ),
			'taxonomies'   => array_map( 'strval', array_keys( assignable_taxonomies( (string) $name ) ) ),
			'templates'    => theme_templates( (string) $name ),
		);
	}
	$pages = array();
	if ( function_exists( 'UnleashWP\\Fields\\options_pages' ) ) {
		foreach ( Lib\options_pages() as $slug => $settings ) {
			if ( array() !== ( Lib\options_group_store()[ $slug ] ?? array() ) && Lib\options_can( (string) $slug ) ) {
				$pages[] = array(
					'page'  => (string) $slug,
					'title' => (string) $settings['page_title'],
				);
			}
		}
	}
	$sizes = array();
	foreach ( wp_get_registered_image_subsizes() as $name => $size ) {
		$sizes[ $name ] = array(
			'width'  => (int) $size['width'],
			'height' => (int) $size['height'],
			'crop'   => (bool) $size['crop'],
		);
	}
	return envelope_fits(
		array(
			'theme'          => theme_info(),
			'post_types'     => $types,
			'options_pages'  => $pages,
			// Core's menu locations route asks for edit_theme_options.
			'menu_locations' => (object) ( current_user_can( 'edit_theme_options' ) ? get_registered_nav_menus() : array() ),
			'palette'        => presets( array( 'color', 'palette' ), 'color', 'color' ),
			'gradients'      => presets( array( 'color', 'gradients' ), 'gradient', 'gradient' ),
			'image_sizes'    => (object) $sizes,
			'spacing_sizes'  => array_map( static fn( string $slug ): array => array( 'slug' => $slug, 'css' => 'var(--wp--preset--spacing--' . _wp_to_kebab_case( $slug ) . ')' ), preset_slugs( '', 'spacing' ) ),
			'block_styles'   => (object) styled_blocks(),
			'truncated'      => false,
		),
		array( 'post_types', 'palette', 'gradients', 'spacing_sizes' )
	);
}

/** @return array<string,mixed>|\WP_Error */
function find_usage( $input = null ) {
	global $wpdb;
	$input = input( $input );
	$block = is_string( $input['block'] ?? null ) ? $input['block'] : '';
	$field = is_string( $input['field'] ?? null ) ? $input['field'] : '';
	if ( ( '' === $block ) === ( '' === $field ) || ( '' !== $block && 1 !== preg_match( '#^[a-z0-9-]+(/[a-z0-9-]+)?$#D', $block ) ) ) {
		return new \WP_Error( 'easy_fields_usage_input', __( 'Send either block or field, not both.', 'easy-fields' ), array( 'status' => 400 ) );
	}
	$after = max( 0, (int) ( $input['after'] ?? 0 ) );
	$limit = min( CONTENT_LIMIT, max( 1, (int) ( $input['limit'] ?? 50 ) ) );
	if ( '' !== $block ) {
		// Core writes its own blocks without "core/".
		$comment = '<!-- wp:' . ( str_starts_with( $block, 'core/' ) ? substr( $block, 5 ) : $block ) . ' ';
	} else {
		$known = false;
		foreach ( Lib\post_groups() as $type => $groups ) {
			$object = get_post_type_object( (string) $type );
			// A key on a post type the user may not edit is not confirmed either.
			if ( null === $object || ! current_user_can( $object->cap->edit_posts ) ) {
				continue;
			}
			foreach ( $groups as $group ) {
				$known = $known || isset( $group['fields'][ $field ] );
			}
		}
		if ( ! $known ) {
			/* translators: %s: the field key asked for */
			return new \WP_Error( 'easy_fields_unknown_field', sprintf( __( 'There is no post field "%s". Ask list-fields for the keys.', 'easy-fields' ), short( $field ) ), array( 'status' => 404 ) );
		}
	}
	$posts = array();
	$more  = false;
	// The cursor is the last post shown, never one the user may not edit; a page of hidden posts is read past.
	for ( $round = 0; $round < USAGE_ROUNDS && count( $posts ) < $limit; $round++ ) {
		if ( '' !== $block ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a paged scan of content, as check-content does.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_status NOT IN ('auto-draft','trash') AND post_content LIKE %s ORDER BY ID ASC LIMIT %d", $after, '%' . $wpdb->esc_like( $comment ) . '%', $limit + 1 ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one key, paged.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT p.ID, p.post_title, p.post_type, p.post_status, '' AS post_content FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.ID > %d AND p.post_type <> 'revision' AND p.post_status NOT IN ('auto-draft','trash') AND m.meta_key = %s AND m.meta_value <> '' ORDER BY p.ID ASC LIMIT %d", $after, $field, $limit + 1 ), ARRAY_A );
		}
		$rows = is_array( $rows ) ? $rows : array();
		$more = count( $rows ) > $limit;
		foreach ( $rows as $row ) {
			$after = (int) $row['ID'];
			if ( ! current_user_can( 'edit_post', $after ) ) {
				continue;
			}
			if ( count( $posts ) === $limit ) {
				$more = true;
				break;
			}
			$entry = array(
				'id'        => $after,
				'title'     => wp_strip_all_tags( (string) $row['post_title'] ),
				'post_type' => (string) $row['post_type'],
				'status'    => (string) $row['post_status'],
			);
			if ( '' !== $block ) {
				$entry['count'] = substr_count( (string) $row['post_content'], $comment );
			}
			$posts[] = $entry;
		}
		if ( ! $more ) {
			break;
		}
	}
	$next = $more && array() !== $posts ? (int) end( $posts )['id'] : 0;
	return envelope_fits(
		array(
			'posts'     => $posts,
			'next'      => $next,
			'truncated' => false,
		),
		array( 'posts' )
	);
}

/** @return array<string,mixed>|\WP_Error */
function preview_page( $input = null ) {
	$post = get_post( post_id_of( input( $input ) ) );
	if ( null === $post ) {
		return missing_post();
	}
	$html = drawn(
		static function () use ( $post ): string {
			// The loop's globals as a page sets them, put back after.
			$saved           = $GLOBALS['post'] ?? null;
			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the post drawn, restored below.
			setup_postdata( $post );
			$level = ob_get_level();
			ob_start();
			try {
				the_content();
				return (string) ob_get_contents();
			} finally {
				// A throw in a block leaves no buffer open.
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
				$GLOBALS['post'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored.
				if ( $saved instanceof \WP_Post ) {
					setup_postdata( $saved );
				}
			}
		}
	);
	if ( is_wp_error( $html ) ) {
		return $html;
	}
	$found = outline( $html );
	return envelope_fits(
		array(
			'post_id'   => (int) $post->ID,
			'title'     => wp_strip_all_tags( get_the_title( $post ) ),
			'version'   => page_version( $post ),
			'items'     => $found['items'],
			'problems'  => array_merge( $found['problems'], Lib\content\posts( 0, 1, array( (int) $post->ID ) )['problems'] ),
			'truncated' => $found['truncated'],
		),
		array( 'items', 'problems' ),
		__( 'The structure would be too large to send.', 'easy-fields' )
	);
}

add_action( 'wp_abilities_api_categories_init', __NAMESPACE__ . '\\register_category' );
add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\\register' );
