<?php
// Field types from the filter, and the `unleashwp` marker on a block attribute checked against them.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/validate.php';

const MARKER       = 'unleashwp';
const TYPES_FILTER = 'unleashwp_fields_types';

// Filter args: ( $value, $name, $type, $block_name, $args ).
const VALUE_FILTER = 'unleashwp_fields_value';

// Where easy_fields_get() asks for a field of an object that is no post, no options page and no block.
const OBJECT_FILTER = 'unleashwp_fields_object';

const ATTRIBUTE_TYPES = array( 'string', 'number', 'integer', 'boolean', 'array', 'object' );

// Unprefixed names belong to UnleashWP. Everybody else names a type "vendor/name".
const RESERVED_TYPES = array( 'icon', 'link', 'image', 'color', 'post', 'term' );

// Common field type names are reserved too, so block authors keep them.
const RESERVED_TYPES_COMMON = array( 'text', 'textarea', 'number', 'range', 'email', 'url', 'password', 'file', 'wysiwyg', 'oembed', 'select', 'checkbox', 'radio', 'button_group', 'true_false', 'date_picker', 'date_time_picker', 'time_picker', 'color_picker', 'message', 'accordion', 'tab', 'group', 'clone' );

// Filter args: ( $extension, $name ). Adds options and scripts to a registered type without replacing it.
const EXTEND_FILTER = 'unleashwp_fields_extend_type';

// Filter args: ( $names ). A plugin that brings unprefixed types adds their names.
const RESERVED_FILTER = 'unleashwp_fields_reserved_types';

/** @return list<string> */
function reserved_types(): array {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, unleashwp_fields_reserved_types
	$more = function_exists( 'apply_filters' ) ? apply_filters( RESERVED_FILTER, array() ) : array();
	return array_merge( RESERVED_TYPES, RESERVED_TYPES_COMMON, array_values( array_filter( is_array( $more ) ? $more : array(), 'is_string' ) ) );
}

// Filter args: ( $why, $name, $registered ). The plugin behind a type says why it is off or missing and where to fix it.
const UNAVAILABLE_FILTER = 'unleashwp_fields_unavailable';

/**
 * Why a type cannot draw its field here: off, or a reserved name no plugin registers. null when it can, or the name is unknown.
 *
 * @param array<string,array<string,mixed>>|null $types
 * @return array{message:string,url:string,link:string}|null
 */
function unavailable( string $name, ?array $types = null ): ?array {
	$types    ??= types();
	$registered = isset( $types[ $name ] );
	if ( $registered ? false !== $types[ $name ]['active'] : ! in_array( $name, reserved_types(), true ) ) {
		return null;
	}
	$why = array(
		'message' => '',
		'url'     => '',
		'link'    => '',
	);
	try {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, unleashwp_fields_unavailable
		$said = function_exists( 'apply_filters' ) ? apply_filters( UNAVAILABLE_FILTER, $why, $name, $registered ) : $why;
	} catch ( \Throwable $error ) {
		$said = $why;
	}
	return clean_why( is_array( $said ) ? $said : $why );
}

/**
 * Plain text and a safe address only, as the editor prints both.
 *
 * @param array<mixed> $said
 * @return array{message:string,url:string,link:string}
 */
function clean_why( array $said ): array {
	$text = static fn( $value ): string => is_string( $value ) ? trim( function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $value ) : (string) preg_replace( '/<[^>]*>/', '', $value ) ) : '';
	$url  = is_string( $said['url'] ?? null ) ? $said['url'] : '';
	$url  = 1 === preg_match( '#^(https?://|/)#i', $url ) ? ( function_exists( 'esc_url_raw' ) ? esc_url_raw( $url ) : $url ) : '';
	return array(
		'message' => $text( $said['message'] ?? '' ),
		'url'     => $url,
		'link'    => '' === $url ? '' : $text( $said['link'] ?? '' ),
	);
}

/**
 * Every reserved name no plugin registers that a plugin explains, and every type switched off, with why.
 *
 * @param array<string,array<string,mixed>>|null $types
 * @return array<string,array{message:string,url:string,link:string}>
 */
function unavailable_types( ?array $types = null ): array {
	$types ??= types();
	$out     = array();
	foreach ( array_unique( array_merge( array_keys( $types ), reserved_types() ) ) as $name ) {
		$why = unavailable( (string) $name, $types );
		// A missing name nobody explains stays out, so the list holds what a plugin says.
		if ( null !== $why && ( isset( $types[ $name ] ) || '' !== $why['message'] ) ) {
			$out[ (string) $name ] = $why;
		}
	}
	return $out;
}

const COMMON_OPTIONS = array( 'help', 'toolbar', 'required', 'dynamic' );

// A field added to another block may say which sidebar tab it sits in; COMMON_OPTIONS stays as the contract fixed it.
const TAB_OPTION = 'tab';

const TAB_VALUES = array( 'content', 'settings' );

// A field of a block whose "edit_mode" is not "sidebar" may stay in the sidebar.
const EDIT_IN_OPTION = 'edit_in';

// How much of a row the field takes in the editor, in percent. "width" is the player's in an oembed field.
const WIDTH_OPTION = 'field_width';
const WIDTH_LEAST  = 10;

// The options field whose value shows while this one is empty: "phone", or "<post_id>:phone". Filled in by a plugin that knows how.
const GLOBAL_OPTION = 'global';
const GLOBAL_NAME   = '/^(?:[A-Za-z0-9_-]+:)?[A-Za-z0-9_-]+$/D';

/** @param mixed $width */
function valid_width( $width ): bool {
	return is_int( $width ) && $width >= WIDTH_LEAST && $width <= 100;
}

const DYNAMIC_SOURCES = array( 'post', 'options', 'site' );

const RULE_OPTION = 'validate';

// What a translation of the post or page does with the value, in the words of WPML and Polylang.
const TRANSLATE_KEY    = 'translate';
const TRANSLATE_VALUES = array( 'translate', 'copy', 'copy-once', 'ignore' );

// Keys of the field array itself; no option of a type may take one.
const FIELD_KEYS = array( 'type', 'label', 'default', 'conditions', TRANSLATE_KEY );

// What a field of a block it extends puts on that block's output; the names are checked again where it prints.
const OUTPUT_OPTION = 'output';
const OUTPUT_KEYS   = array( 'class', 'data', 'style', 'before', 'after' );
const OUTPUT_CLASS  = '/^(?:[A-Za-z_]|%s)(?:[A-Za-z0-9_-]|%s)*$/D';
const OUTPUT_DATA   = '/^(?!(?:data-)?wp-)(?:data-)?[a-z][a-z0-9-]{0,62}$/D';
const OUTPUT_STYLE  = '/^--(?!wp--)[a-z][a-z0-9-]{0,62}$/D';

const TOOLBAR_KEYS     = array( 'icon', 'group', 'sidebar' );
const TOOLBAR_GROUPS   = array( 'block', 'inline', 'other', 'parent' );
const TOOLBAR_DEFAULTS = array(
	'icon'    => 'admin-generic',
	'group'   => 'other',
	'sidebar' => true,
);

function valid_name( string $name ): bool {
	return 1 === preg_match( '/^[a-z0-9](?:[a-z0-9_-]*[a-z0-9])?$/D', $name );
}

function valid_type_name( string $name ): bool {
	if ( in_array( $name, reserved_types(), true ) ) {
		return true;
	}
	$parts = explode( '/', $name );
	return 2 === count( $parts ) && valid_name( $parts[0] ) && valid_name( $parts[1] );
}

function report_type( string $name, string $problem ): void {
	static $said = array();
	if ( isset( $said[ $name . $problem ] ) || ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! function_exists( '_doing_it_wrong' ) ) {
		return;
	}
	$said[ $name . $problem ] = true;
	// A reporter that throws (a debug plugin turning notices into exceptions) would undo every guard.
	try {
		_doing_it_wrong(
			esc_html( TYPES_FILTER ),
			esc_html( sprintf( 'Easy Fields: field type "%1$s": %2$s.', $name, $problem ) ),
			''
		);
	} catch ( \Throwable $error ) {
		return;
	}
}

/** A filter callback's name for a report: never the exception text, which may hold paths and reaches the screen. */
function callback_name( $callback ): string {
	if ( is_string( $callback ) ) {
		return $callback;
	}
	if ( is_array( $callback ) && 2 === count( $callback ) && is_string( $callback[1] ?? null ) && ( is_string( $callback[0] ?? null ) || is_object( $callback[0] ?? null ) ) ) {
		$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : $callback[0];
		// An anonymous class's name carries its file path.
		return ( str_contains( $class, '@anonymous' ) ? 'an anonymous class' : $class ) . '::' . $callback[1];
	}
	return $callback instanceof \Closure ? 'a closure' : 'a callback';
}

/** @return array<mixed> */
function collect_types(): array {
	$hook = $GLOBALS['wp_filter'][ TYPES_FILTER ] ?? null;
	if ( ! is_object( $hook ) || ! isset( $hook->callbacks ) || ! is_array( $hook->callbacks ) ) {
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- shared across UnleashWP plugins
			return function_exists( 'apply_filters' ) ? (array) apply_filters( TYPES_FILTER, array() ) : array();
		} catch ( \Throwable $error ) {
			report_type( '', 'a callback on the filter threw; no types this request' );
			return array();
		}
	}
	$callbacks = $hook->callbacks;
	ksort( $callbacks );
	$types = array();
	foreach ( $callbacks as $at_priority ) {
		foreach ( $at_priority as $callback ) {
			try {
				$out = call_user_func_array( $callback['function'], array_slice( array( $types ), 0, max( 1, (int) ( $callback['accepted_args'] ?? 1 ) ) ) );
			} catch ( \Throwable $error ) {
				report_type( '', callback_name( $callback['function'] ) . ' on the filter threw and was skipped' );
				continue;
			}
			if ( ! is_array( $out ) ) {
				continue;
			}
			foreach ( $types as $name => $type ) {
				if ( ! array_key_exists( $name, $out ) ) {
					report_type( (string) $name, 'left out by a later callback; a type cannot be removed through the filter, it stays' );
				} elseif ( $out[ $name ] !== $type ) {
					report_type( (string) $name, 'already registered; the first registration stays' );
				}
			}
			foreach ( $out as $name => $type ) {
				if ( ! array_key_exists( $name, $types ) ) {
					$types[ $name ] = $type;
				}
			}
		}
	}
	return $types;
}

/** @return array<string,array<string,mixed>> */
function types(): array {
	$types = array();
	foreach ( collect_types() as $name => $type ) {
		$name = (string) $name;
		if ( ! valid_type_name( $name ) ) {
			report_type( $name, 'a name without a vendor is reserved for UnleashWP; use "vendor/name"' );
			continue;
		}
		try {
			// is_callable() may autoload a class, and an autoloader may throw.
			$normal = is_array( $type ) ? normalise_type( $type ) : null;
		} catch ( \Throwable $error ) {
			$normal = null;
		}
		if ( null === $normal ) {
			report_type( $name, 'needs attribute_type, options and script, and active, check, schema, sanitize, core, toolbar and get of the right kind' );
			continue;
		}
		$types[ $name ] = extend_type( $name, $normal );
	}
	return $types;
}

/**
 * Options and scripts another plugin adds to a type. What the type has stays; a clash is reported and left out.
 *
 * @param array<string,mixed> $type
 * @return array<string,mixed>
 */
function extend_type( string $name, array $type ): array {
	if ( ! function_exists( 'apply_filters' ) ) {
		return $type;
	}
	try {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, unleashwp_fields_extend_type
		$more = apply_filters( EXTEND_FILTER, array( 'options' => array(), 'scripts' => array() ), $name );
	} catch ( \Throwable $error ) {
		report_type( $name, 'a callback on ' . EXTEND_FILTER . ' threw; the type stays as registered' );
		return $type;
	}
	if ( ! is_array( $more ) ) {
		return $type;
	}
	// multiple and with_title change the attribute's type for every type that declares them, so only the type may.
	$taken   = array_merge( $type['options'], COMMON_OPTIONS, FIELD_KEYS, array( RULE_OPTION, OUTPUT_OPTION, TAB_OPTION, EDIT_IN_OPTION, WIDTH_OPTION, GLOBAL_OPTION, 'component', 'multiple', 'with_title' ) );
	$added   = array();
	$scripts = array();
	foreach ( is_array( $more['options'] ?? null ) ? $more['options'] : array() as $option => $schema ) {
		$option = (string) $option;
		if ( in_array( $option, $taken, true ) ) {
			report_type( $name, 'option "' . $option . '" is already there; an extension adds options, it never replaces one' );
		} elseif ( ! valid_name( $option ) || ! is_array( $schema ) ) {
			report_type( $name, 'option "' . $option . '" needs a name of letters, digits and "_" and a schema array' );
		} else {
			$type['options'][]                 = $option;
			$type['options_schema'][ $option ] = $schema;
			$added[]                           = $option;
			$taken[]                           = $option;
		}
	}
	foreach ( is_array( $more['scripts'] ?? null ) ? $more['scripts'] : array() as $handle ) {
		if ( is_string( $handle ) && '' !== $handle && $handle !== $type['script'] && ! in_array( $handle, $scripts, true ) ) {
			$scripts[] = $handle;
		}
	}
	// Keys only when something was added, so a type nobody extends keeps its shape.
	if ( array() !== $added ) {
		$type['added_options'] = $added;
	}
	if ( array() !== $scripts ) {
		$type['scripts'] = $scripts;
	}
	return $type;
}

/** @return array{attribute_type:string,options:list<string>,script:string,check:callable|null,active:bool,schema:callable|null,sanitize:callable|null,core:callable|null,toolbar:bool,get:callable|null,attribute_types:list<string>,editor:callable|null,accepts:callable|null,options_schema:array<string,array>,nested_options:callable|null,example:array<string,mixed>,refusal:callable|null,print:string|null}|null */
function normalise_type( array $type ): ?array {
	$attribute_type = $type['attribute_type'] ?? null;
	$more_types     = $type['attribute_types'] ?? array();
	$options        = $type['options'] ?? null;
	$script         = $type['script'] ?? null;
	$check          = $type['check'] ?? null;
	$active         = $type['active'] ?? true;
	$toolbar        = $type['toolbar'] ?? false;
	$callables      = array();
	$callables['editor'] = is_callable( $type['editor'] ?? null ) ? $type['editor'] : null;
	$callables['accepts'] = is_callable( $type['accepts'] ?? null ) ? $type['accepts'] : null;
	$callables['refusal'] = is_callable( $type['refusal'] ?? null ) ? $type['refusal'] : null;
	$callables['nested_options'] = is_callable( $type['nested_options'] ?? null ) ? $type['nested_options'] : null;
	foreach ( array( 'schema', 'sanitize', 'core', 'get' ) as $key ) {
		$callables[ $key ] = $type[ $key ] ?? null;
		if ( null !== $callables[ $key ] && ! is_callable( $callables[ $key ] ) ) {
			return null;
		}
	}
	if ( ! is_bool( $toolbar ) || ! is_array( $more_types ) || ! array_is_list( $more_types ) ) {
		return null;
	}
	$options_schema = is_array( $type['options_schema'] ?? null ) ? $type['options_schema'] : array();
	foreach ( $more_types as $more ) {
		if ( ! in_array( $more, ATTRIBUTE_TYPES, true ) ) {
			return null;
		}
	}

	if ( ! is_string( $attribute_type ) || ! in_array( $attribute_type, ATTRIBUTE_TYPES, true ) ) {
		return null;
	}
	if ( ! is_array( $options ) || ! array_is_list( $options ) ) {
		return null;
	}
	foreach ( $options as $option ) {
		if ( ! is_string( $option ) || '' === $option || 'component' === $option ) {
			return null;
		}
	}
	if ( ! is_string( $script ) || '' === $script || ( null !== $check && ! is_callable( $check ) ) || ! is_bool( $active ) ) {
		return null;
	}

	return array(
		'attribute_type'  => $attribute_type,
		'options'         => $options,
		'script'          => $script,
		'check'           => $check,
		'active'          => $active,
		'schema'          => $callables['schema'],
		'sanitize'        => $callables['sanitize'],
		'core'            => $callables['core'],
		'toolbar'         => $toolbar,
		'get'             => $callables['get'],
		'attribute_types' => array_values( array_unique( array_merge( array( $attribute_type ), $more_types ) ) ),
		'editor'          => $callables['editor'],
		'accepts'         => $callables['accepts'],
		'options_schema'  => $options_schema,
		'nested_options'  => $callables['nested_options'],
		'example'         => is_array( $type['example'] ?? null ) ? $type['example'] : array(),
		'refusal'         => $callables['refusal'],
		// A function name that reaches generated code: a plain one, whole, or none.
		'print'           => is_string( $type['print'] ?? null ) && strlen( $type['print'] ) <= 100 && 1 === preg_match( '/^[A-Za-z_][A-Za-z0-9_]*\z/', $type['print'] ) ? $type['print'] : null,
	);
}

/**
 * Earlier checks take options only, and an internal function such as array_values throws on a second argument.
 *
 * @return mixed
 */
function call_with_attribute( callable $callback, array $options, array $attribute ) {
	$function = new \ReflectionFunction( \Closure::fromCallable( $callback ) );
	// The signal is a second parameter declared "array". A variadic or PHP's own functions mean something else.
	$second   = $function->getParameters()[1] ?? null;
	$type     = null === $second ? null : $second->getType();
	$takes    = $function->isUserDefined() && null !== $second && ! $second->isVariadic() && $type instanceof \ReflectionNamedType && 'array' === $type->getName();
	$args     = $takes ? array( $options, $attribute ) : array( $options );
	return call_user_func_array( $callback, $args );
}

/**
 * @param mixed $output
 * @return list<string>
 */
function output_problems( $output ): array {
	if ( ! is_array( $output ) || array() === $output || array() !== array_diff( array_keys( $output ), OUTPUT_KEYS ) ) {
		return array( '"output" must be a list with some of "' . implode( '", "', OUTPUT_KEYS ) . '"' );
	}
	$grammar = array(
		'class' => array( OUTPUT_CLASS, 'class names (letters, digits, - and _, "%s" for the value) separated by spaces' ),
		'data'  => array( OUTPUT_DATA, 'a data attribute name in lower case, such as "note" or "data-note", not "wp-"' ),
		'style' => array( OUTPUT_STYLE, 'a custom property such as "--note-color", not "--wp--"' ),
	);
	$problems = array();
	foreach ( $output as $key => $text ) {
		$bad = ! is_string( $text ) || '' === trim( $text ) || strlen( $text ) > 200;
		if ( ! $bad && isset( $grammar[ $key ] ) ) {
			$words = 'class' === $key ? preg_split( '/\s+/', trim( $text ) ) : array( $text );
			$bad   = array() !== array_filter( (array) $words, static fn( string $one ): bool => 1 !== preg_match( $grammar[ $key ][0], $one ) );
		}
		if ( $bad ) {
			$problems[] = '"output.' . $key . '" must be ' . ( $grammar[ $key ][1] ?? 'text of up to 200 characters, "%s" for the value' );
		}
	}
	return $problems;
}

/**
 * @param array<string,mixed> $options
 * @return list<string>
 */
function common_problems( array $options, bool $has_toolbar, array $type_options = array() ): array {
	$problems = array();
	if ( array_key_exists( 'help', $options ) && ! is_string( $options['help'] ) ) {
		$problems[] = '"help" must be a string';
	}
	if ( array_key_exists( 'tab', $options ) && ! in_array( $options['tab'], TAB_VALUES, true ) ) {
		$problems[] = '"tab" must be "content" or "settings"';
	}
	if ( array_key_exists( EDIT_IN_OPTION, $options ) && 'sidebar' !== $options[ EDIT_IN_OPTION ] ) {
		$problems[] = '"edit_in" must be "sidebar"';
	}
	if ( array_key_exists( GLOBAL_OPTION, $options ) && ( ! is_string( $options[ GLOBAL_OPTION ] ) || 1 !== preg_match( GLOBAL_NAME, $options[ GLOBAL_OPTION ] ) ) ) {
		$problems[] = '"global" must name a field of an options page: "phone", or "<post_id>:phone"';
	}
	if ( array_key_exists( WIDTH_OPTION, $options ) && ! valid_width( $options[ WIDTH_OPTION ] ) ) {
		$problems[] = '"field_width" must be a whole number from ' . WIDTH_LEAST . ' to 100, the percent of a row the field takes';
	}
	if ( array_key_exists( 'required', $options ) && ! is_bool( $options['required'] ) ) {
		$problems[] = '"required" must be true or false';
	}
	if ( array_key_exists( 'dynamic', $options ) && true !== $options['dynamic'] && ( ! is_array( $options['dynamic'] ) || array() === $options['dynamic'] || array_filter( $options['dynamic'], 'is_string' ) !== $options['dynamic'] || array() !== array_diff( $options['dynamic'], DYNAMIC_SOURCES ) ) ) {
		$problems[] = '"dynamic" must be true or a list of sources: "' . implode( '", "', DYNAMIC_SOURCES ) . '"';
	}
	if ( array_key_exists( 'validate', $options ) && ! is_callable( $options['validate'] ) ) {
		$problems[] = '"validate" must be a callable';
	}
	if ( array_key_exists( OUTPUT_OPTION, $options ) ) {
		$problems = array_merge( $problems, output_problems( $options[ OUTPUT_OPTION ] ) );
	}
	// $has_toolbar stays so callers keep their signature.
	if ( array_key_exists( 'toolbar', $options ) && ! own_toolbar( $type_options, $options['toolbar'] ) ) {
		$problems = array_merge( $problems, toolbar_problems( $options['toolbar'] ) );
	}
	return $problems;
}

/** @param array<int,string> $type_options */
function own_toolbar( array $type_options, $toolbar ): bool {
	return in_array( 'toolbar', $type_options, true ) && ( is_string( $toolbar ) || ( is_array( $toolbar ) && array() !== $toolbar && array_is_list( $toolbar ) ) );
}

/** @return list<string> */
function toolbar_problems( $toolbar ): array {
	if ( is_bool( $toolbar ) ) {
		return array();
	}
	if ( ! is_array( $toolbar ) ) {
		return array( '"toolbar" must be true, false or an object with "icon", "group" and "sidebar"' );
	}
	$problems = array();
	foreach ( array_keys( $toolbar ) as $key ) {
		if ( ! in_array( $key, TOOLBAR_KEYS, true ) ) {
			$problems[] = 'unknown key "' . (string) $key . '" in "toolbar"; it takes "' . implode( '", "', TOOLBAR_KEYS ) . '"';
		}
	}
	if ( array_key_exists( 'icon', $toolbar ) && ! valid_toolbar_icon( $toolbar['icon'] ) ) {
		$problems[] = '"toolbar" "icon" must be a Dashicon name such as "admin-links"';
	}
	if ( array_key_exists( 'group', $toolbar ) && ! in_array( $toolbar['group'], TOOLBAR_GROUPS, true ) ) {
		$problems[] = '"toolbar" "group" must be "' . implode( '", "', TOOLBAR_GROUPS ) . '"';
	}
	if ( array_key_exists( 'sidebar', $toolbar ) && ! is_bool( $toolbar['sidebar'] ) ) {
		$problems[] = '"toolbar" "sidebar" must be true or false';
	}
	return $problems;
}

/** @return list<string> */
function toolbar_icon_problems( $toolbar ): array {
	$icon = is_array( $toolbar ) ? ( $toolbar['icon'] ?? null ) : null;
	return valid_toolbar_icon( $icon ) && ! known_dashicon( $icon )
		? array( '"toolbar" "icon" "' . $icon . '" is no Dashicon of core; the button shows "' . TOOLBAR_DEFAULTS['icon'] . '"' )
		: array();
}

function valid_toolbar_icon( $icon ): bool {
	return is_string( $icon ) && 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $icon );
}

/**
 * Read once, only where an admin or WP-CLI asks. Without the file every name counts as known.
 */
function known_dashicon( string $icon, ?string $file = null ): bool {
	static $names = array();
	if ( null === $file ) {
		$admin = ( function_exists( 'is_admin' ) && is_admin() ) || ( defined( 'WP_CLI' ) && WP_CLI );
		$file  = $admin && defined( 'ABSPATH' ) && defined( 'WPINC' ) ? ABSPATH . WPINC . '/css/dashicons.css' : '';
	}
	if ( ! isset( $names[ $file ] ) ) {
		$css = '' !== $file && is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local core file.
		preg_match_all( '/\.dashicons-([a-z0-9-]+)::?before/', is_string( $css ) ? $css : '', $found );
		$names[ $file ] = false === $css ? null : array_flip( $found[1] );
	}
	return null === $names[ $file ] || isset( $names[ $file ][ $icon ] );
}

/**
 * @param array{icon:string,group:string,sidebar:bool}|null $base
 * @return array{icon:string,group:string,sidebar:bool}|null
 */
function toolbar_settings( $toolbar, ?array $base = null ): ?array {
	if ( true !== $toolbar && ! is_array( $toolbar ) ) {
		return null;
	}
	$settings = $base ?? TOOLBAR_DEFAULTS;
	if ( is_array( $toolbar ) ) {
		if ( valid_toolbar_icon( $toolbar['icon'] ?? null ) && known_dashicon( $toolbar['icon'] ) ) {
			$settings['icon'] = $toolbar['icon'];
		}
		if ( in_array( $toolbar['group'] ?? null, TOOLBAR_GROUPS, true ) ) {
			$settings['group'] = $toolbar['group'];
		}
		if ( is_bool( $toolbar['sidebar'] ?? null ) ) {
			$settings['sidebar'] = $toolbar['sidebar'];
		}
	}
	return $settings;
}

/**
 * @param array<string,mixed> $attribute
 * @param array<string,array>|null $types
 * @return array{spec:array{component:string,label:string,options:array<string,mixed>,attribute_type?:string},problems:list<string>}|null
 */
function parse( array $attribute, ?array $types = null ): ?array {
	if ( ! array_key_exists( MARKER, $attribute ) ) {
		return null;
	}

	$marker   = $attribute[ MARKER ];
	$problems = array();
	$spec     = array(
		'component' => '',
		'label'     => is_string( $attribute['label'] ?? null ) ? $attribute['label'] : '',
		'options'   => array(),
	);

	if ( ! is_array( $marker ) ) {
		return issues_result( $spec, array( validate\problem( 'unleashwp', 'marker_not_array', 'the "unleashwp" key must be an array', 'write "unleashwp" => array( "component" => "link" )' ) ) );
	}

	$types     = $types ?? types();
	$component = $marker['component'] ?? null;
	if ( ! is_string( $component ) || ! isset( $types[ $component ] ) ) {
		// A kept field was written as a "type", where core's types are a choice too.
		$key   = kept_field( $attribute ) ? 'type' : 'component';
		$known = 'type' === $key ? array_column( validate\catalogue(), 'name' ) : array_keys( $types );
		return issues_result( $spec, array( validate\problem( 'type' === $key ? $key : 'unleashwp.component', 'unknown_type', validate\no_type( $component, $key ), validate\type_hint( is_scalar( $component ) ? (string) $component : '', $known ) ) ) );
	}
	$type              = $types[ $component ];
	$spec['component'] = $component;

	$allowed = $type['attribute_types'] ?? array( $type['attribute_type'] );
	$kinds = (array) ( $attribute['type'] ?? null );
	if ( array() === $kinds || ! array_is_list( $kinds ) || count( $kinds ) !== count( array_filter( $kinds, static fn( $kind ): bool => in_array( $kind, $allowed, true ) ) ) ) {
		$problems[] = validate\problem( 'type', 'wrong_attribute_type', validate\article( $component ) . ' "' . $component . '" attribute must have "type" => "' . implode( '" or "', $allowed ) . '"', 'set "type" => "' . $allowed[0] . '"' . ( 'integer' === $allowed[0] ? '; it stores an ID, not a URL' : '' ) );
	} else {
		$spec['attribute_type'] = $kinds[0];
	}

	$options = $marker;
	unset( $options['component'] );
	$valid = array_merge( $type['options'], COMMON_OPTIONS, array( RULE_OPTION, OUTPUT_OPTION, TAB_OPTION, EDIT_IN_OPTION, WIDTH_OPTION, GLOBAL_OPTION ) );
	foreach ( array_keys( $options ) as $key ) {
		if ( ! in_array( $key, $valid, true ) ) {
			$problems[] = validate\problem( 'unleashwp.' . $key, 'unknown_option', 'unknown option "' . (string) $key . '"', validate\suggest( (string) $key, $valid ) . validate\article( $component ) . ' "' . $component . '" takes ' . validate\quoted( $valid ) );
		}
	}
	if ( array_key_exists( 'dynamic', $options ) && ! bindable_target( $component, $spec['attribute_type'] ?? null, isset( $attribute['enum'] ) ) ) {
		$problems[] = validate\problem( 'unleashwp.dynamic', 'dynamic_not_bindable', 'a "' . $component . '" field cannot take a bound value, so "dynamic" does nothing', 'remove "dynamic"; text, textarea, image and link fields can be bound' );
	}
	foreach ( common_problems( $options, ! empty( $type['toolbar'] ), $type['options'] ) as $one ) {
		$problems[] = validate\problem( 'unleashwp.' . ( 1 === preg_match( '/^"(help|required|validate|dynamic|output|tab|edit_in|field_width|global)"/', $one ) ? substr( $one, 1, (int) strpos( $one, '"', 1 ) - 1 ) : 'toolbar' ), 'bad_option_value', $one );
	}
	// A type's own check judges its values. The schema only checks a type without one, and options an extension added.
	$added = array_flip( $type['added_options'] ?? array() );
	$own   = array_diff_key( $options, $added );
	foreach ( schema_problems( null === $type['check'] ? $options : array_intersect_key( $options, $added ), $type['options_schema'] ?? array() ) as $one ) {
		$problems[] = $one;
	}
	$spec['options'] = $options;

	if ( array() === $problems && null !== $type['check'] ) {
		try {
			// The type's check never sees options it does not know of, so an extension cannot make it refuse.
			foreach ( (array) call_with_attribute( $type['check'], $own, $attribute ) as $one ) {
				$one        = (string) $one;
				$named      = 1 === preg_match( '/^"([^"]+)"/', $one, $m ) && array_key_exists( $m[1], $options ) ? '.' . $m[1] : '';
				$problems[] = validate\problem( 'unleashwp' . $named, 'bad_option_value', $one );
			}
		} catch ( \Throwable $error ) {
			$problems[] = validate\problem( 'unleashwp', 'type_failed', 'the type\'s check threw', 'the field type has a fault; tell its author' );
		}
	}

	return issues_result( $spec, $problems );
}

/** @param list<array{path:string,code:string,message:string,hint:string}> $issues */
function issues_result( array $spec, array $issues ): array {
	return array(
		'spec'     => $spec,
		'problems' => array_column( $issues, 'message' ),
		'issues'   => $issues,
	);
}

function schema_type_ok( $value, string $type ): bool {
	switch ( $type ) {
		case 'string':
			return is_string( $value );
		case 'boolean':
			return is_bool( $value );
		case 'integer':
			return is_int( $value );
		case 'number':
			return is_int( $value ) || is_float( $value );
		case 'array':
			return is_array( $value ) && array_is_list( $value );
		case 'object':
			return is_array( $value );
	}
	return true;
}

/**
 * @param array<string,mixed> $options
 * @param array<string,array> $schema option => JSON Schema
 * @return list<array{path:string,code:string,message:string,hint:string}>
 */
function schema_problems( array $options, array $schema ): array {
	$problems = array();
	foreach ( $schema as $name => $rules ) {
		if ( ! array_key_exists( $name, $options ) || ! is_array( $rules ) ) {
			continue;
		}
		$value = $options[ $name ];
		$kinds = isset( $rules['type'] ) ? (array) $rules['type'] : array();
		$fits  = array() === $kinds;
		foreach ( $kinds as $kind ) {
			$fits = $fits || schema_type_ok( $value, (string) $kind );
		}
		if ( ! $fits ) {
			$problems[] = validate\problem( 'unleashwp.' . $name, 'bad_option_value', '"' . $name . '" must be of type ' . implode( ' or ', $kinds ), 'write it as ' . implode( ' or ', $kinds ) );
		} elseif ( isset( $rules['enum'] ) && is_array( $rules['enum'] ) && ! in_array( $value, $rules['enum'], true ) ) {
			$problems[] = validate\problem( 'unleashwp.' . $name, 'bad_option_value', '"' . $name . '" must be one of ' . implode( ', ', array_map( 'json_encode', $rules['enum'] ) ), 'use one of these values' );
		}
	}
	return $problems;
}
