<?php
// A block folder as text (blocks/<slug>/block.php and render.php) from a name, a title and fields. It writes nothing.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields\scaffold;

use UnleashWP\Fields\validate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const FIELDS_MAX = 200;
const TEXT_MAX   = 200;
const NEST_MAX   = 3;

/**
 * @param array<string,mixed> $input name, title, fields: list of { name, type, label? }
 * @return array{files:list<array{path:string,content:string}>,problems:list<array{path:string,code:string,message:string,hint:string}>}
 */
function block( array $input ): array {
	$fail = static fn( array $problems ): array => array(
		'files'    => array(),
		'problems' => $problems,
	);
	$name = $input['name'] ?? null;
	if ( ! is_string( $name ) || 1 !== preg_match( '#^([a-z0-9-]+/)?[a-z0-9-]+$#D', $name ) || strlen( $name ) > TEXT_MAX ) {
		return $fail( array( validate\problem( 'name', 'bad_name', 'the block name must be "namespace/slug" or "slug"', 'use lowercase letters, digits and dashes, such as "acme/card"' ) ) );
	}
	$title = $input['title'] ?? null;
	if ( ! is_string( $title ) || '' === trim( $title ) || mb_strlen( $title ) > TEXT_MAX ) {
		return $fail( array( validate\problem( 'title', 'bad_title', 'the title must be text of 1 to ' . TEXT_MAX . ' characters', 'give the block a short title, such as "Card"' ) ) );
	}
	$cat    = validate\catalogue();
	$parsed = field_list( $input['fields'] ?? null, 'fields', 0, $cat );
	if ( array() !== $parsed['problems'] ) {
		return $fail( $parsed['problems'] );
	}
	$fields = $parsed['fields'];
	$args   = array_filter(
		array(
			'name'      => str_contains( $name, '/' ) ? $name : null,
			'title'     => $title,
			'edit_mode' => $input['edit_mode'] ?? null,
		),
		static fn( $one ): bool => null !== $one
	) + array(
		'style'       => 'file:./style.css',
		'easy_fields' => $fields,
	);
	$problems = validate\block( $args + array( 'render_callback' => static fn(): string => '' ) );
	if ( array() !== $problems ) {
		return $fail( array_map( static fn( array $p ): array => array( 'path' => input_path( $p['path'], array_keys( $fields ) ) ) + $p, array_values( $problems ) ) );
	}
	$slug = (string) substr( (string) strrchr( '/' . $name, '/' ), 1 );
	return array(
		'files'    => array(
			array(
				'path'    => 'blocks/' . $slug . '/block.php',
				'content' => block_php( $args ),
			),
			array(
				'path'    => 'blocks/' . $slug . '/render.php',
				'content' => render_php( $fields, $cat ),
			),
			array(
				'path'    => 'blocks/' . $slug . '/style.css',
				// A name without namespace is registered under the theme's; the caller passes it, "theme" alone guesses.
				'content' => style_css( str_contains( $name, '/' ) ? $name : ( is_string( $input['namespace'] ?? null ) && 1 === preg_match( '/^[a-z0-9-]+$/D', $input['namespace'] ) ? $input['namespace'] : 'theme' ) . '/' . $name, $fields, is_array( $input['tokens'] ?? null ) ? $input['tokens'] : array(), $cat ),
			),
		),
		'problems' => array(),
		'filled'   => $parsed['filled'],
	);
}

/**
 * The fields asked for, as a field array; the first input problem stops it. A field takes name, type, label, required
 * and the options the catalogue describes for its type, nothing else, on every level: a list of fields inside one, and
 * the layouts of one that has layouts, are read the same way, down to NEST_MAX levels.
 *
 * @param mixed                  $list list of { name, type, label?, required?, <options of the type> }
 * @param list<array>|null       $cat  the catalogue, fetched once and passed down
 * @return array{fields:array<string,array<string,mixed>>,problems:list<array{path:string,code:string,message:string,hint:string}>,filled:array<string,list<string>>}
 */
function field_list( $list, string $at = 'fields', int $depth = 0, ?array $cat = null ): array {
	$cat ??= validate\catalogue();
	$fail = static fn( array $problem ): array => array(
		'fields'   => array(),
		'problems' => array( $problem ),
		'filled'   => array(),
	);
	if ( ! is_array( $list ) || ! array_is_list( $list ) ) {
		return $fail( validate\problem( $at, 'fields_not_array', $at . ' must be a list of objects, each with a name and a type; a map keyed by field name is not taken', 'send [ { "name": "title", "type": "string", "label": "Title", "required": true } ]' ) );
	}
	if ( count( $list ) > FIELDS_MAX ) {
		return $fail( validate\problem( $at, 'too_many_fields', 'a block takes at most ' . FIELDS_MAX . ' fields here', 'make fewer fields, or two blocks' ) );
	}
	$fields = array();
	$filled = array();
	$vars   = array();
	foreach ( $list as $i => $field ) {
		$path = $at . '[' . $i . ']';
		$ok   = is_array( $field ) && is_string( $field['name'] ?? null ) && '' !== $field['name'] && strlen( $field['name'] ) <= 64
			&& is_string( $field['type'] ?? null ) && '' !== $field['type'] && strlen( $field['type'] ) <= 100
			&& ( ! isset( $field['label'] ) || ( is_string( $field['label'] ) && mb_strlen( $field['label'] ) <= TEXT_MAX ) )
			&& ( ! isset( $field['required'] ) || is_bool( $field['required'] ) );
		if ( ! $ok ) {
			return $fail( validate\problem( $path, 'bad_field', 'each field needs a name (up to 64 characters) and a type, and may have a label (up to ' . TEXT_MAX . ' characters) and required (true or false)', 'send { "name": "title", "type": "string", "label": "Title", "required": true }' ) );
		}
		// A letter first: digits alone become an int key, and the name is written into PHP and a CSS class.
		if ( 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]*$/D', $field['name'] ) ) {
			return $fail( validate\problem( $path . '.name', 'bad_name', 'the field name "' . mb_substr( $field['name'], 0, 64 ) . '" must start with a letter and hold only letters, digits, _ and -', 'use a name such as "title" or "button_text"' ) );
		}
		if ( isset( $fields[ $field['name'] ] ) ) {
			return $fail( validate\problem( $path . '.name', 'duplicate_name', 'the field "' . $field['name'] . '" is named twice', 'give each field a name of its own' ) );
		}
		// Two colour fields as Bg_Color and bg-color would share one CSS variable, the second hiding the first.
		$var = 0 === $depth && 'color' === $field['type'] ? css_name( $field['name'] ) : null;
		if ( null !== $var && in_array( $var, $vars, true ) ) {
			return $fail( validate\problem( $path . '.name', 'duplicate_name', 'the colour field "' . $field['name'] . '" gives the CSS variable --' . $var . ', which another colour field already gives', 'name the colour fields so they differ in more than case, _ and -' ) );
		}
		$vars[] = $var;
		$known  = type_keys( $field['type'], $cat );
		// A type the site does not know keeps only the base keys; the check then says the type is unknown.
		if ( null === $known ) {
			$field = array_intersect_key( $field, array_flip( array( 'name', 'type', 'label', 'required' ) ) );
		}
		$problem = data_problem( $field, $path, null === $known ? array( 'name', 'type', 'label', 'required' ) : $known, 'a field of the type "' . $field['type'] . '"' );
		if ( null !== $problem ) {
			return $fail( $problem );
		}
		$nest = nest_of( (string) $field['type'], $cat );
		if ( null !== $nest && array_key_exists( $nest['key'], $field ) ) {
			if ( $depth >= NEST_MAX ) {
				return $fail( validate\problem( $path . '.' . $nest['key'], 'too_deep', $nest['key'] . ' nests deeper than ' . NEST_MAX . ' levels here', 'flatten the fields' ) );
			}
			$read = nested_input( $field[ $nest['key'] ], $nest, $path . '.' . $nest['key'], $depth, $cat );
			if ( array() !== $read['problems'] ) {
				return $fail( $read['problems'][0] );
			}
			$field[ $nest['key'] ] = $read['value'];
			foreach ( $read['filled'] as $where => $keys ) {
				$filled[ $field['name'] . '.' . $where ] = $keys;
			}
		}
		$lacking                  = array();
		$fields[ $field['name'] ] = field( $field, $lacking, $cat );
		if ( array() !== $lacking ) {
			$filled[ $field['name'] ] = $lacking;
		}
	}
	return array(
		'fields'   => $fields,
		'problems' => array(),
		'filled'   => $filled,
	);
}

/**
 * Whether a field, layout or option set holds a key the catalogue does not describe, or a value that is more than text,
 * numbers, truth values and lists of them. Names that can hold a callable or PHP are never taken, whatever a type lists.
 *
 * @param array<mixed>  $data
 * @param list<string>  $takes
 * @return array{path:string,code:string,message:string,hint:string}|null
 */
function data_problem( array $data, string $path, array $takes, string $what ): ?array {
	foreach ( $data as $key => $value ) {
		$key = (string) $key;
		if ( ! in_array( $key, $takes, true ) || never_key( $key ) ) {
			return validate\problem( $path . '.' . mb_substr( $key, 0, 64 ), 'unknown_option', 'the key "' . mb_substr( $key, 0, 64 ) . '" is not taken by ' . $what . '; it takes ' . implode( ', ', array_filter( $takes, static fn( string $one ): bool => ! never_key( $one ) ) ), 'drop the key, or see get-field-schema for the type' );
		}
		if ( ! plain_data( $value ) ) {
			return validate\problem( $path . '.' . $key, 'bad_value', 'the value of "' . $key . '" must be text, a number, true or false, or a list of them', 'send plain data' );
		}
	}
	return null;
}

function plain_data( $value ): bool {
	return is_scalar( $value ) || null === $value || ( is_array( $value ) && array() === array_filter( $value, static fn( $one ): bool => ! plain_data( $one ) ) );
}

// Keys whose value is run or called, or that hand the field array to core as it is.
function never_key( string $key ): bool {
	return in_array( strtolower( $key ), array( 'validate', 'dynamic', 'output', 'tab', 'unleashwp', 'arg_options', 'meta', 'print' ), true ) || str_contains( strtolower( $key ), 'callback' );
}

/**
 * The keys a field of the type takes, from the catalogue; null for a type the site does not know.
 *
 * @param list<array> $cat
 * @return list<string>|null
 */
function type_keys( string $type, array $cat ): ?array {
	$one = validate\describe( $type, $cat );
	if ( null === $one ) {
		return null;
	}
	// Core's own types keep any other key of their attribute; the others refuse description and public.
	$base = true === $one['schema']['additionalProperties'] ? array( 'name', 'type', 'label', 'required', 'description', 'public' ) : array( 'name', 'type', 'label', 'required' );
	return array_values( array_unique( array_merge( $base, array_keys( $one['schema']['properties'] ) ) ) );
}

/**
 * The field of a type's example without its type and label: the options that make the type work.
 *
 * @param list<array> $cat
 * @return array<string,mixed>
 */
function type_example( string $type, array $cat ): array {
	$one = validate\describe( $type, $cat );
	if ( null === $one || 'string' === $type ) {
		return array();
	}
	$example = (array) end( $one['example'] );
	unset( $example['type'], $example['label'] );
	return $example;
}

/** The option of an example that holds a list of { name, type }. */
function list_option( array $example ): ?string {
	foreach ( $example as $key => $value ) {
		if ( is_array( $value ) && array() !== $value && array_is_list( $value ) && array() === array_filter( $value, static fn( $one ): bool => ! is_array( $one ) || ! is_string( $one['name'] ?? null ) || ! is_string( $one['type'] ?? null ) ) ) {
			return (string) $key;
		}
	}
	return null;
}

/**
 * Where a type holds fields, as its example in the catalogue shows it: the option with a list of fields, or with a list
 * of layouts that each hold such a list.
 *
 * @param list<array> $cat
 * @return array{key:string,inner:string|null,keys:list<string>}|null
 */
function nest_of( string $type, array $cat ): ?array {
	$example = type_example( $type, $cat );
	$key     = list_option( $example );
	if ( null !== $key ) {
		return array( 'key' => $key, 'inner' => null, 'keys' => array() );
	}
	foreach ( $example as $key => $value ) {
		$layout = is_array( $value ) && array_is_list( $value ) && is_array( $value[0] ?? null ) && is_string( $value[0]['name'] ?? null ) ? $value[0] : null;
		if ( null !== $layout && null !== list_option( $layout ) ) {
			return array( 'key' => (string) $key, 'inner' => list_option( $layout ), 'keys' => array_map( 'strval', array_keys( $layout ) ) );
		}
	}
	return null;
}

/**
 * The input of a nesting option read as fields: a list of fields, or a list of layouts, each with its fields.
 *
 * @param mixed                                                  $value
 * @param array{key:string,inner:string|null,keys:list<string>}  $nest
 * @param list<array>                                            $cat
 * @return array{value:mixed,problems:list<array>,filled:array<string,list<string>>}
 */
function nested_input( $value, array $nest, string $path, int $depth, array $cat ): array {
	$named = static fn( array $fields ): array => array_map( static fn( string $n, array $one ): array => array( 'name' => $n ) + $one, array_keys( $fields ), array_values( $fields ) );
	if ( null === $nest['inner'] ) {
		$sub = field_list( $value, $path, $depth + 1, $cat );
		return array( 'value' => $named( $sub['fields'] ), 'problems' => $sub['problems'], 'filled' => $sub['filled'] );
	}
	$fail = static fn( array $problem ): array => array( 'value' => null, 'problems' => array( $problem ), 'filled' => array() );
	if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > FIELDS_MAX ) {
		return $fail( validate\problem( $path, 'fields_not_array', $path . ' must be a list of objects, each with a name and a list of fields', 'send what get-field-schema shows' ) );
	}
	$types  = array();
	$filled = array();
	foreach ( $value as $j => $layout ) {
		$at = $path . '[' . $j . ']';
		if ( ! is_array( $layout ) || ! is_string( $layout['name'] ?? null ) || 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $layout['name'] ) ) {
			return $fail( validate\problem( $at, 'bad_field', 'each entry needs a name that starts with a letter and holds only letters, digits, _ and -', 'send what get-field-schema shows' ) );
		}
		$problem = data_problem( $layout, $at, $nest['keys'], 'an entry of ' . $nest['key'] );
		if ( null !== $problem ) {
			return $fail( $problem );
		}
		if ( ! array_key_exists( $nest['inner'], $layout ) ) {
			continue;
		}
		$sub = field_list( $layout[ $nest['inner'] ], $at . '.' . $nest['inner'], $depth + 1, $cat );
		if ( array() !== $sub['problems'] ) {
			return $fail( $sub['problems'][0] );
		}
		// One cell with two types in two layouts, at any depth, would need two reads of it.
		foreach ( cell_types( $sub['fields'], $cat ) as $cell => $type ) {
			if ( ( $types[ $cell ] ?? $type ) !== $type ) {
				$k = (int) array_search( explode( '.', $cell )[0], array_keys( $sub['fields'] ), true );
				return $fail( validate\problem( $at . '.' . $nest['inner'] . '[' . $k . '].name', 'duplicate_name', 'the field "' . $cell . '" is a ' . $types[ $cell ] . ' in one layout and a ' . $type . ' in another', 'name the two fields differently' ) );
			}
			$types[ $cell ] = $type;
		}
		foreach ( $sub['filled'] as $where => $keys ) {
			$filled[ $layout['name'] . '.' . $where ] = $keys;
		}
		$value[ $j ][ $nest['inner'] ] = $named( $sub['fields'] );
	}
	return array( 'value' => $value, 'problems' => array(), 'filled' => $filled );
}

/**
 * The type of each field and of the fields inside it, by dotted path.
 *
 * @param array<string,array<string,mixed>> $fields
 * @param list<array>                       $cat
 * @return array<string,string>
 */
function cell_types( array $fields, array $cat, string $prefix = '' ): array {
	$out = array();
	foreach ( $fields as $name => $field ) {
		$out[ $prefix . $name ] = (string) $field['type'];
		foreach ( groups_of( $field, $cat ) ?? array() as $group ) {
			$out += cell_types( array_column( $group['fields'], null, 'name' ), $cat, $prefix . $name . '.' );
		}
	}
	return $out;
}

/**
 * Field folders for a post type: fields/<post-type>/<name>/field.php each. It writes nothing.
 *
 * @param array<string,mixed> $input post_type, fields: list of { name, type, label? }
 * @return array{files:list<array{path:string,content:string}>,problems:list<array{path:string,code:string,message:string,hint:string}>}
 */
function fields( array $input ): array {
	$type = $input['post_type'] ?? null;
	if ( ! is_string( $type ) || 1 !== preg_match( '/^[a-z0-9_-]{1,20}$/D', $type ) ) {
		return array(
			'files'    => array(),
			'problems' => array( validate\problem( 'post_type', 'bad_post_type', 'the post type must be 1 to 20 lowercase letters, digits, _ or -', 'use a post type describe-site names, such as "post" or "page"' ) ),
		);
	}
	$parsed = field_list( $input['fields'] ?? null );
	if ( array() !== $parsed['problems'] ) {
		return array(
			'files'    => array(),
			'problems' => $parsed['problems'],
		);
	}
	$found = validate\group( $parsed['fields'] );
	if ( array() !== $found ) {
		return array(
			'files'    => array(),
			'problems' => array_map( static fn( array $p ): array => array( 'path' => input_path( 'easy_fields.' . $p['path'], array_keys( $parsed['fields'] ) ) ) + $p, array_values( $found ) ),
		);
	}
	$files = array();
	foreach ( $parsed['fields'] as $name => $field ) {
		$files[] = array(
			'path'    => 'fields/' . $type . '/' . $name . '/field.php',
			'content' => "<?php\n// The folder fields/" . $type . '/' . $name . " names the post type and the field; read it with function_exists( 'easy_fields_get' ) ? easy_fields_get( '" . $name . "', get_the_ID() ) : ''.\n\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nreturn " . export( $field, '' ) . ";\n",
		);
	}
	return array(
		'files'    => $files,
		'problems' => array(),
		'filled'   => $parsed['filled'],
	);
}

/**
 * An options page with its fields as one PHP file to include from the theme. It writes nothing.
 *
 * @param array<string,mixed> $input menu_slug, page_title, fields: list of { name, type, label? }
 * @return array{files:list<array{path:string,content:string}>,problems:list<array{path:string,code:string,message:string,hint:string}>}
 */
function options_page( array $input ): array {
	$fail = static fn( array $problems ): array => array(
		'files'    => array(),
		'problems' => $problems,
	);
	$slug = $input['menu_slug'] ?? null;
	if ( ! is_string( $slug ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,100}$/D', $slug ) ) {
		return $fail( array( validate\problem( 'menu_slug', 'bad_slug', 'the menu slug must be 1 to 100 letters, digits, _ or -', 'use a slug such as "site-settings"' ) ) );
	}
	$title = $input['page_title'] ?? null;
	if ( ! is_string( $title ) || '' === trim( $title ) || mb_strlen( $title ) > TEXT_MAX ) {
		return $fail( array( validate\problem( 'page_title', 'bad_title', 'the page title must be text of 1 to ' . TEXT_MAX . ' characters', 'give the page a short title, such as "Site settings"' ) ) );
	}
	$parsed = field_list( $input['fields'] ?? null );
	if ( array() !== $parsed['problems'] ) {
		return $fail( $parsed['problems'] );
	}
	$found = validate\group( $parsed['fields'] );
	if ( array() !== $found ) {
		return $fail( array_map( static fn( array $p ): array => array( 'path' => input_path( 'easy_fields.' . $p['path'], array_keys( $parsed['fields'] ) ) ) + $p, array_values( $found ) ) );
	}
	$page = array(
		'menu_slug'  => $slug,
		'page_title' => $title,
	);
	$function = 'theme_options_' . str_replace( '-', '_', strtolower( $slug ) );
	return array(
		'files'    => array(
			array(
				'path'    => 'inc/options-' . strtolower( $slug ) . '.php',
				'content' => "<?php\n// The options page \"" . $slug . "\"; require this file from functions.php. Read a value with function_exists( 'easy_fields_get_option' ) ? easy_fields_get_option( '<field>' ) : ''.\n\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nadd_action( 'init', '" . $function . "' );\n\nfunction " . $function . "(): void {\n\t// Switched off, the plugin must not take the site down with it.\n\tif ( ! function_exists( 'easy_fields_register_options_page' ) ) {\n\t\treturn;\n\t}\n\teasy_fields_register_options_page( " . export( $page, "\t" ) . " );\n\teasy_fields_register_options_fields( " . export( $slug, '' ) . ', ' . export( $parsed['fields'], "\t" ) . " );\n}\n",
			),
		),
		'problems' => array(),
		'filled'   => $parsed['filled'],
	);
}

function input_path( string $path, array $names ): string {
	foreach ( $names as $i => $name ) {
		$at = 'easy_fields.' . $name;
		if ( $path === $at || str_starts_with( $path, $at . '.' ) || str_starts_with( $path, $at . '[' ) ) {
			return 'fields[' . $i . ']' . substr( $path, strlen( $at ) );
		}
	}
	return $path;
}

/**
 * @param array<string,mixed> $field name, type, label, required and the options of the type
 * @param list<string>        $lacking set to the options of the type's example that the field did not bring
 * @param list<array>|null    $cat the catalogue, when the caller has it
 * @return array<string,mixed>
 */
function field( array $field, array &$lacking = array(), ?array $cat = null ): array {
	$out = array(
		'type'  => $field['type'],
		'label' => $field['label'] ?? ucfirst( str_replace( '_', ' ', $field['name'] ) ),
	) + ( true === ( $field['required'] ?? false ) ? array( 'required' => true ) : array() );
	$own = array_diff_key( $field, array_flip( array( 'name', 'type', 'label', 'required' ) ) );
	$example = type_example( (string) $field['type'], $cat ?? validate\catalogue() );
	$lacking = array_keys( array_diff_key( $example, $own ) );
	// A link renders as a button, so it keeps its text and new tab.
	if ( 'link' === $field['type'] ) {
		$example['with_title'] = true;
	}
	return $out + $own + $example;
}

// Every value goes through var_export(), so text from the input can never close the string or the file.
function export( $value, string $indent ): string {
	if ( ! is_array( $value ) ) {
		return var_export( $value, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writes PHP source.
	}
	$list  = array_is_list( $value );
	$lines = array();
	foreach ( $value as $key => $item ) {
		$lines[] = $indent . "\t" . ( $list ? '' : export( $key, '' ) . ' => ' ) . export( $item, $indent . "\t" ) . ',';
	}
	return array() === $lines ? 'array()' : "array(\n" . implode( "\n", $lines ) . "\n" . $indent . ')';
}

function block_php( array $args ): string {
	return "<?php\n// Block args for Easy Fields; render.php beside this file draws the block.\n\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nreturn " . export( $args, '' ) . ";\n";
}

// Read with html => true and printed through kses, as the recipes of list-field-types show.
const HTML_TYPES = array( 'image', 'file', 'wysiwyg', 'oembed', 'email', 'url', 'tel', 'select', 'radio', 'button_group', 'checkbox' );

/**
 * @param array<string,array<string,mixed>> $fields
 * @param list<array>|null                  $cat the catalogue, when the caller has it
 */
function render_php( array $fields, ?array $cat = null ): string {
	$cat ??= validate\catalogue();
	// A colour or gradient becomes a CSS variable on the wrapper, for style.css to use.
	$colors = array_keys( array_filter( $fields, static fn( array $field ): bool => 'color' === $field['type'] ) );
	$style  = '';
	foreach ( $colors as $name ) {
		$style .= "\$style .= ( static fn( \$c ): string => is_string( \$c ) && '' !== \$c ? '--" . css_name( (string) $name ) . ": ' . \$c . ';' : '' )( easy_fields_get( " . export( (string) $name, '' ) . ', $block ) );' . "\n";
	}
	$open = array() === $colors
		? "?>\n<div <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core escapes it. ?>>\n"
		: "\$style = '';\n" . $style . "?>\n<div <?php echo get_block_wrapper_attributes( '' === \$style ? array() : array( 'style' => \$style ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core escapes it. ?>>\n";
	$out  = "<?php\n// Core passes \$attributes, \$content and \$block; easy_fields_get() reads each field.\n\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\nif ( ! function_exists( 'easy_fields_get' ) ) {\n\treturn;\n}\n" . $open;
	foreach ( $fields as $name => $field ) {
		if ( 'color' !== $field['type'] ) {
			$out .= field_php( (string) $name, $field, $cat, 'easy_fields_get( ' . export( (string) $name, '' ) . ', $block' . read_args( $field, $cat ) . ' )', "\t", 0 );
		}
	}
	return $out . "</div>\n";
}

/**
 * What easy_fields_get() is asked for a field: a link as the array, the types with an html form as that, and what a
 * plugin's own types need through the filter unleashwp_fields_scaffold_read( $args, $field, $reads ): $reads holds the
 * args of each field inside a field that holds fields, so one read gives every row as it should be printed.
 *
 * @param array<string,mixed> $field
 * @param list<array>         $cat
 */
function read_args( array $field, array $cat ): string {
	$args = read_array( $field, $cat );
	return array() === $args ? '' : ', ' . export( $args, "\t" );
}

/**
 * @param array<string,mixed> $field
 * @param list<array>         $cat
 * @return array<string,mixed>
 */
function read_array( array $field, array $cat ): array {
	$groups = groups_of( $field, $cat );
	$reads  = array();
	$args   = array();
	if ( null !== $groups ) {
		foreach ( $groups as $group ) {
			foreach ( $group['fields'] as $sub ) {
				// A name in two layouts is one read: what each needs is kept.
				$reads[ $sub['name'] ] = array_replace_recursive( $reads[ $sub['name'] ] ?? array(), read_array( $sub, $cat ) );
			}
		}
		$reads = array_filter( $reads );
	} elseif ( 'link' === $field['type'] ) {
		$args = array( 'format' => 'array' );
	} elseif ( in_array( $field['type'], HTML_TYPES, true ) ) {
		$args = array( 'html' => true );
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- a constant name of the library, unleashwp_fields_scaffold_read
	$said = function_exists( 'apply_filters' ) ? apply_filters( 'unleashwp_fields_scaffold_read', $args, $field, $reads ) : $args;
	return is_array( $said ) && plain_data( $said ) ? $said : $args;
}

/**
 * The fields a field holds, by layout (a name, or null for one list), as its type's catalogue entry says where they are.
 * A layout without fields is left out. Null for a field that holds none.
 *
 * @param array<string,mixed> $field
 * @param list<array>         $cat
 * @return list<array{layout:string|null,fields:list<array<string,mixed>>}>|null
 */
function groups_of( array $field, array $cat ): ?array {
	$nest = nest_of( (string) $field['type'], $cat );
	if ( null === $nest ) {
		return null;
	}
	$held = is_array( $field[ $nest['key'] ] ?? null ) ? $field[ $nest['key'] ] : array();
	if ( null === $nest['inner'] ) {
		return array( array( 'layout' => null, 'fields' => $held ) );
	}
	$out = array();
	foreach ( $held as $layout ) {
		if ( is_array( $layout ) && is_array( $layout[ $nest['inner'] ] ?? null ) && array() !== $layout[ $nest['inner'] ] ) {
			$out[] = array( 'layout' => (string) $layout['name'], 'fields' => $layout[ $nest['inner'] ] );
		}
	}
	return $out;
}

/**
 * The lines of render.php that print one field. $get is the PHP that gives its value: a call of easy_fields_get() for a
 * field of the block, a cell of the row for a field inside rows.
 *
 * @param array<string,mixed> $field
 * @param list<array>         $cat
 */
function field_php( string $name, array $field, array $cat, string $get, string $in, int $depth ): string {
	$entry = array_column( $cat, null, 'name' )[ $field['type'] ] ?? array();
	if ( 'layout' === ( $entry['kind'] ?? '' ) ) {
		return '';
	}
	$class  = 'field-' . preg_replace( '/[^a-z0-9-]+/', '-', strtolower( $name ) );
	$groups = groups_of( $field, $cat );
	if ( null !== $groups ) {
		$rows = '$rows' . ( $depth > 0 ? (string) $depth : '' );
		$row  = '$row' . ( $depth > 0 ? (string) $depth : '' );
		// The key a row names its layout by; a type that has layouts gives it, else the rows are printed whole.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- a constant name of the library, unleashwp_fields_scaffold_layout_key
		$key = function_exists( 'apply_filters' ) ? apply_filters( 'unleashwp_fields_scaffold_layout_key', '', $field ) : '';
		$key = is_string( $key ) ? $key : '';
		$out = "{$in}<?php {$rows} = {$get}; ?>\n{$in}<?php if ( is_array( {$rows} ) && array() !== {$rows} ) : ?>\n{$in}\t<div class=\"{$class}\">\n{$in}\t\t<?php foreach ( {$rows} as {$row} ) : if ( ! is_array( {$row} ) ) { continue; } ?>\n{$in}\t\t\t<div class=\"{$class}-row\">\n";
		foreach ( $groups as $group ) {
			$branch = null !== $group['layout'] && '' !== $key;
			$at     = $in . "\t\t\t\t";
			if ( $branch ) {
				$out .= "{$at}<?php if ( ( {$row}[ " . export( $key, '' ) . " ] ?? '' ) === " . export( $group['layout'], '' ) . " ) : ?>\n";
			}
			foreach ( $group['fields'] as $sub ) {
				$out .= field_php( $sub['name'], $sub, $cat, "{$row}[ " . export( $sub['name'], '' ) . ' ] ?? null', $at . ( $branch ? "\t" : '' ), $depth + 1 );
			}
			$out .= $branch ? "{$at}<?php endif; ?>\n" : '';
		}
		return $out . "{$in}\t\t\t</div>\n{$in}\t\t<?php endforeach; ?>\n{$in}\t</div>\n{$in}<?php endif; ?>\n";
	}
	if ( 'link' === $field['type'] ) {
		return "{$in}<?php \$link = {$get}; ?>\n"
			. "{$in}<?php if ( is_array( \$link ) && '' !== \$link['url'] ) : ?>\n"
			. "{$in}\t<div class=\"wp-block-button {$class}\"><a class=\"wp-block-button__link wp-element-button\" href=\"<?php echo esc_url( \$link['url'] ); ?>\"<?php echo '_blank' === \$link['target'] ? ' target=\"_blank\" rel=\"noopener\"' : ''; ?>><?php echo esc_html( '' !== \$link['title'] ? \$link['title'] : \$link['url'] ); ?><?php if ( '_blank' === \$link['target'] ) : ?><span class=\"screen-reader-text\"> <?php esc_html_e( '(opens in a new tab)' ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- core's own text. ?></span><?php endif; ?></a></div>\n"
			. "{$in}<?php endif; ?>\n";
	}
	// A type's own print function gives finished, cleaned markup, so it is printed as it is; nothing when it gives nothing.
	$print = print_function( (string) $field['type'] );
	if ( null !== $print ) {
		return "{$in}<?php \$markup = function_exists( " . export( $print, '' ) . ' ) ? ' . $print . "( {$get} ) : ''; ?>\n{$in}<?php if ( '' !== \$markup ) : ?>\n{$in}\t<div class=\"{$class}\"><?php echo \$markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the type's print function returns cleaned markup. ?></div>\n{$in}<?php endif; ?>\n";
	}
	if ( 'boolean' === ( $entry['attribute_type'] ?? '' ) ) {
		return "{$in}<?php if ( {$get} ) : ?>\n{$in}\t<p class=\"{$class}\"><?php echo esc_html( " . export( (string) ( $field['label'] ?? $name ), '' ) . " ); ?></p>\n{$in}<?php endif; ?>\n";
	}
	if ( true === ( read_array( $field, $cat )['html'] ?? false ) ) {
		return "{$in}<?php \$value = {$get}; ?>\n{$in}<?php if ( is_string( \$value ) && '' !== \$value ) : ?>\n{$in}\t<div class=\"{$class}\"><?php echo " . ( in_array( $field['type'], array( 'oembed', 'image' ), true ) ? 'wp_kses( $value, easy_fields_printed_html() )' : 'wp_kses_post( $value )' ) . "; ?></div>\n{$in}<?php endif; ?>\n";
	}
	return "{$in}<?php \$value = {$get}; ?>\n{$in}<p class=\"{$class}\"><?php echo esc_html( is_array( \$value ) ? implode( ', ', array_filter( \$value, 'is_scalar' ) ) : ( is_scalar( \$value ) ? (string) \$value : '' ) ); ?></p>\n";
}

function css_name( string $name ): string {
	return strtolower( (string) preg_replace( '/[^A-Za-z0-9-]+/', '-', $name ) );
}

/**
 * What a field prints at the top of render.php, as field_php() draws it: 'none' (colour, layout), 'rows', 'button',
 * 'markup' (html from easy_fields_get) or 'text' (a paragraph).
 *
 * @param array<string,mixed> $field
 * @param list<array>         $cat
 */
function printed_as( array $field, array $cat ): string {
	$entry = array_column( $cat, null, 'name' )[ $field['type'] ] ?? array();
	if ( 'color' === $field['type'] || 'layout' === ( $entry['kind'] ?? '' ) ) {
		return 'none';
	}
	if ( null !== groups_of( $field, $cat ) ) {
		return 'rows';
	}
	if ( 'link' === $field['type'] ) {
		return 'button';
	}
	if ( null !== print_function( (string) $field['type'] ) ) {
		return 'markup';
	}
	return 'boolean' !== ( $entry['attribute_type'] ?? '' ) && true === ( read_array( $field, $cat )['html'] ?? false ) ? 'markup' : 'text';
}

/**
 * The CSS class of a field that holds fields, and of each one inside it, as field_php() names them.
 *
 * @param array<string,mixed> $field
 * @param list<array>         $cat
 * @return list<string>
 */
function row_names( array $field, string $name, array $cat ): array {
	$groups = groups_of( $field, $cat );
	if ( null === $groups || 'rows' !== printed_as( $field, $cat ) ) {
		return array();
	}
	$out = array( 'field-' . preg_replace( '/[^a-z0-9-]+/', '-', strtolower( $name ) ) );
	foreach ( $groups as $group ) {
		foreach ( $group['fields'] as $sub ) {
			$out = array_merge( $out, row_names( $sub, (string) $sub['name'], $cat ) );
		}
	}
	return $out;
}

/**
 * Whether a field, or one inside it, may print an img: html from a type that is not a plain text form.
 *
 * @param array<string,mixed> $field
 * @param list<array>         $cat
 */
function may_print_image( array $field, array $cat ): bool {
	if ( 'markup' === printed_as( $field, $cat ) ) {
		return null === print_function( (string) $field['type'] ) && ! in_array( $field['type'], array( 'file', 'email', 'url', 'tel', 'oembed', 'select', 'radio', 'button_group', 'checkbox' ), true );
	}
	foreach ( groups_of( $field, $cat ) ?? array() as $group ) {
		foreach ( $group['fields'] as $sub ) {
			if ( may_print_image( $sub, $cat ) ) {
				return true;
			}
		}
	}
	return false;
}

/** The function a type names to print its value, set only by the type's PHP registration (schema.php checks the name). */
function print_function( string $type ): ?string {
	$print = \UnleashWP\Fields\types()[ $type ]['print'] ?? null;
	return is_string( $print ) ? $print : null;
}

/**
 * The block's stylesheet: spacing and type from theme.json's presets, rem where a theme has none, the colours of its
 * colour fields through their CSS variables, and rules only for what its fields print.
 *
 * @param array<string,array<string,mixed>> $fields
 * @param array<string,mixed>               $tokens spacing and font_size: preset slugs the theme has
 * @param list<array>|null                  $cat the catalogue, when the caller has it
 */
function style_css( string $name, array $fields, array $tokens, ?array $cat = null ): string {
	$cat   ??= validate\catalogue();
	$class   = '.wp-block-' . str_replace( '/', '-', $name );
	$spacing = is_string( $tokens['spacing'] ?? null ) && 1 === preg_match( '/^[a-z0-9-]+$/D', $tokens['spacing'] ) ? 'var(--wp--preset--spacing--' . $tokens['spacing'] . ', 1.5rem)' : '1.5rem';
	$size    = is_string( $tokens['font_size'] ?? null ) && 1 === preg_match( '/^[a-z0-9-]+$/D', $tokens['font_size'] ) ? 'var(--wp--preset--font-size--' . $tokens['font_size'] . ', 1rem)' : '1rem';
	$out     = "/* Loaded by block.php (\"style\"). Sizes in rem or theme.json presets. */\n{$class} {\n\tdisplay: flex;\n\tflex-direction: column;\n\tgap: {$spacing};\n\tpadding: {$spacing};\n\tfont-size: {$size};\n";
	$rows    = array();
	$markup  = false;
	$text    = false;
	foreach ( $fields as $field_name => $field ) {
		if ( 'color' === $field['type'] ) {
			$var  = '--' . css_name( (string) $field_name );
			$out .= "\t/* {$var} holds the colour of the field \"" . css_name( (string) $field_name ) . "\". */\n\tborder-color: var({$var}, currentColor);\n";
			// A gradient is no border colour, so a field that may hold one also gives the background.
			$out .= true === ( $field['gradients'] ?? false ) ? "\tbackground-image: var({$var}, none);\n" : '';
		}
		$as      = printed_as( $field, $cat );
		$text    = $text || 'text' === $as;
		$markup  = $markup || may_print_image( $field, $cat );
		foreach ( row_names( $field, (string) $field_name, $cat ) as $field_c ) {
			$rows[ $field_c ] = "{$class} .{$field_c},\n{$class} .{$field_c}-row {\n\tdisplay: flex;\n\tflex-direction: column;\n\tgap: {$spacing};\n}\n{$class} .{$field_c}-row > p {\n\tmargin: 0;\n}\n";
		}
	}
	$out .= "}\n";
	$out .= $markup ? "{$class} img {\n\tmax-width: 100%;\n\theight: auto;\n}\n" : '';
	$out .= $text ? "{$class} > p {\n\tmargin: 0;\n}\n" : '';
	return $out . implode( '', $rows );
}

const OPTIONS_MAX = 20;

/**
 * A field type plugin as text: <slug>/<slug>.php registers the type and its script, <slug>/<slug>.js the component. No build.
 *
 * @param array<string,mixed> $input name ("vendor/name"), data_type (string, integer, number, boolean), options (names)
 * @param list<string>|null   $known the type names the site has; a name among them is refused
 * @return array{files:list<array{path:string,content:string}>,problems:list<array{path:string,code:string,message:string,hint:string}>}
 */
function field_type( array $input, ?array $known = null ): array {
	$fail = static fn( string $path, string $code, string $message, string $hint ): array => array(
		'files'    => array(),
		'problems' => array( validate\problem( $path, $code, $message, $hint ) ),
	);
	$name  = $input['name'] ?? null;
	$parts = is_string( $name ) ? explode( '/', $name ) : array();
	if ( ! is_string( $name ) || strlen( $name ) > 100 || 2 !== count( $parts ) || ! \UnleashWP\Fields\valid_name( $parts[0] ) || ! \UnleashWP\Fields\valid_name( $parts[1] ) ) {
		return $fail( 'name', 'bad_name', 'the type name must be "vendor/name"', 'use lowercase letters, digits, "-" and "_", such as "acme/stars"' );
	}
	if ( in_array( $name, $known ?? array_keys( \UnleashWP\Fields\types() ), true ) ) {
		return $fail( 'name', 'type_taken', 'the type "' . $name . '" is already registered on this site', 'pick another name, or extend that type with unleashwp_fields_extend_type' );
	}
	$data = $input['data_type'] ?? null;
	if ( ! in_array( $data, array( 'string', 'integer', 'number', 'boolean' ), true ) ) {
		return $fail( 'data_type', 'bad_data_type', 'data_type must be "string", "integer", "number" or "boolean"', 'a list or an object needs a component of your own; start from "string"' );
	}
	$options = $input['options'] ?? array();
	if ( ! is_array( $options ) || ! array_is_list( $options ) || count( $options ) > OPTIONS_MAX ) {
		return $fail( 'options', 'bad_options', 'options must be a list of at most ' . OPTIONS_MAX . ' names', 'send [ "max" ]' );
	}
	$taken = array_merge( \UnleashWP\Fields\COMMON_OPTIONS, \UnleashWP\Fields\FIELD_KEYS, array( \UnleashWP\Fields\RULE_OPTION, \UnleashWP\Fields\OUTPUT_OPTION, \UnleashWP\Fields\TAB_OPTION, \UnleashWP\Fields\EDIT_IN_OPTION, \UnleashWP\Fields\WIDTH_OPTION, \UnleashWP\Fields\GLOBAL_OPTION, 'component' ) );
	foreach ( $options as $i => $option ) {
		if ( ! is_string( $option ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $option ) ) {
			return $fail( 'options[' . $i . ']', 'bad_option', 'an option name must start with a letter and hold only lowercase letters, digits and "_"', 'use a name such as "max" or "unit"' );
		}
		if ( in_array( $option, $taken, true ) || count( array_keys( $options, $option, true ) ) > 1 ) {
			return $fail( 'options[' . $i . ']', 'option_taken', 'the option "' . $option . '" is taken or named twice', 'every field already takes ' . implode( ', ', $taken ) . '; pick another name' );
		}
	}
	$slug = $parts[0] . '-' . $parts[1];
	return array(
		'files'    => array(
			array(
				'path'    => $slug . '/' . $slug . '.php',
				'content' => type_php( $name, $slug, $data, $options ),
			),
			array(
				'path'    => $slug . '/' . $slug . '.js',
				'content' => type_js( $name, $data ),
			),
		),
		'problems' => array(),
	);
}

/** @param list<string> $options */
function type_php( string $name, string $slug, string $data, array $options ): string {
	$sanitize = array(
		'string'  => "is_scalar( \$value ) ? sanitize_text_field( (string) \$value ) : ''",
		'integer' => 'is_numeric( $value ) ? (int) $value : 0',
		'number'  => 'is_numeric( $value ) ? (float) $value : 0',
		'boolean' => 'rest_sanitize_boolean( $value )',
	)[ $data ];
	$handle = $slug . '-field';
	return "<?php\n/**\n * Plugin Name: " . $name . " field\n * Description: The " . $name . " field type for Easy Fields blocks.\n * Version: 1.0.0\n */\n\n"
		. "if ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\n"
		. "add_filter(\n\t'unleashwp_fields_types',\n\tfunction ( \$types ) {\n"
		. "\t\t\$types[" . export( $name, '' ) . "] = array(\n"
		. "\t\t\t'attribute_type' => " . export( $data, '' ) . ",\n"
		. "\t\t\t'options'        => " . ( array() === $options ? 'array()' : 'array( ' . implode( ', ', array_map( static fn( string $o ): string => export( $o, '' ), $options ) ) . ' )' ) . ",\n"
		. "\t\t\t'script'         => " . export( $handle, '' ) . ",\n"
		. "\t\t\t// Limits such as 'maximum' or 'maxLength' here are checked by core and on every save.\n"
		. "\t\t\t'schema'         => fn( \$options ) => array(),\n"
		. "\t\t\t'sanitize'       => fn( \$value, \$options ) => " . $sanitize . ",\n"
		. "\t\t);\n\t\treturn \$types;\n\t}\n);\n\n"
		. "add_action(\n\t'init',\n\tfunction () {\n"
		. "\t\twp_register_script( " . export( $handle, '' ) . ", plugins_url( " . export( $slug . '.js', '' ) . ", __FILE__ ), array( 'unleashwp-fields', 'wp-components', 'wp-element' ), '1.0.0', true );\n"
		. "\t}\n);\n";
}

function type_js( string $name, string $data ): string {
	// The library draws the label above the field, so the control keeps its own for screen readers only.
	$control = array(
		'string'  => "el( wp.components.TextControl, {\n\t\t\tlabel: field.label,\n\t\t\thideLabelFromVision: true,\n\t\t\tvalue: value ?? '',\n\t\t\tonChange: ( next ) => store( next ),\n\t\t\t__next40pxDefaultSize: true,\n\t\t} )",
		'integer' => "el( wp.components.TextControl, {\n\t\t\tlabel: field.label,\n\t\t\thideLabelFromVision: true,\n\t\t\ttype: 'number',\n\t\t\tvalue: value ?? '',\n\t\t\tonChange: ( next ) => store( '' === next ? undefined : parseInt( next, 10 ) ),\n\t\t\t__next40pxDefaultSize: true,\n\t\t} )",
		'number'  => "el( wp.components.TextControl, {\n\t\t\tlabel: field.label,\n\t\t\thideLabelFromVision: true,\n\t\t\ttype: 'number',\n\t\t\tvalue: value ?? '',\n\t\t\tonChange: ( next ) => store( '' === next ? undefined : parseFloat( next ) ),\n\t\t\t__next40pxDefaultSize: true,\n\t\t} )",
		'boolean' => "el( wp.components.ToggleControl, {\n\t\t\tlabel: el( wp.components.VisuallyHidden, null, field.label ),\n\t\t\tchecked: !! value,\n\t\t\tonChange: ( next ) => store( next ),\n\t\t} )",
	)[ $data ];
	$json = (string) js_string( $name );
	return "( function ( wp ) {\n\tconst el = wp.element.createElement;\n\n"
		. "\t// field.options holds the marker's options; data[ field.id ] the stored value.\n"
		. "\tfunction Field( { data, field, onChange } ) {\n"
		. "\t\tconst value = data[ field.id ];\n"
		. "\t\tconst store = ( next ) => onChange( { [ field.id ]: next } );\n"
		. "\t\treturn " . $control . ";\n\t}\n"
		. "\twindow.unleashwp.fields.register( " . $json . ", Field );\n"
		. "} )( window.wp );\n";
}

// The name is checked above; JSON with HEX flags keeps any quote or tag out of the script all the same.
function js_string( string $text ): string {
	return (string) json_encode( $text, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES );
}
