<?php
// Takes core's field off the marked attributes and hands it to the editor.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SCRIPT            = 'unleashwp-fields';
const UI                = 'unleashwp-fields-ui';
const CANVAS_STYLES     = array(
	'unleashwp-fields-core-media'  => array( 'wp-media-utils', array( 'image' ) ),
	'unleashwp-fields-core-editor' => array( 'wp-block-editor', array( 'link', 'color' ) ),
);
const CONTROLS          = 'unleashwp-fields-controls';
const LOOK              = 'unleashwp-fields-look';

// Filters a field's toolbar ( $settings, $attribute, $block ): icon, group, sidebar move; false removes it.
const TOOLBAR_FILTER = 'unleashwp_fields_toolbar';

/** @return array<string,array<string,array{component:string,label:string,options:array<string,mixed>,script:string,toolbar_field?:array|false}>> */
function recorded( ?string $block = null, ?string $attribute = null, ?array $spec = null, ?array $order = null ): array {
	static $recorded = array();
	if ( validate\collecting() ) {
		if ( null !== $block && null !== $spec ) {
			validate\seen( '@taken ' . $block );
		}
		$taken = array();
		foreach ( array_keys( validate\seen() ) as $mark ) {
			if ( str_starts_with( (string) $mark, '@taken ' ) ) {
				$taken[ substr( (string) $mark, 7 ) ] = array();
			}
		}
		return $taken;
	}
	if ( null !== $block && null !== $attribute && null !== $spec ) {
		$recorded[ $block ][ $attribute ] = $spec;
	}
	if ( null !== $block && null !== $order && isset( $recorded[ $block ] ) ) {
		$recorded[ $block ] = array_replace( array_intersect_key( array_flip( $order ), $recorded[ $block ] ), $recorded[ $block ] );
	}
	return $recorded;
}

/** @param list<array{path:string,code:string,message:string,hint:string}|string> $problems */
function report( string $block, string $attribute, array $problems, ?string $at = null ): void {
	$problems = array_map( static fn( $one ): array => is_array( $one ) ? $one : validate\problem( '', 'reported', (string) $one ), $problems );
	if ( validate\collecting() ) {
		$root = $at ?? ( isset( validate\seen()[ $attribute ] ) ? FIELDS_KEY : 'attributes' ) . '.' . $attribute;
		$flat = str_starts_with( $root, FIELDS_KEY . '.' ) && ! isset( validate\seen()[ '@marked ' . substr( $root, strlen( FIELDS_KEY ) + 1 ) ] );
		foreach ( $problems as $problem ) {
			validate\collect( array( 'path' => validate\join_path( $root, $flat ? validate\from_marker( $problem['path'] ) : $problem['path'] ) ) + $problem );
		}
		return;
	}
	if ( array() === $problems || ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! function_exists( '_doing_it_wrong' ) ) {
		return;
	}
	// A reporter that throws must not cost the block its registration.
	try {
		_doing_it_wrong(
			'register_block_type',
			esc_html( sprintf( 'Easy Fields: block "%1$s", attribute "%2$s": %3$s.', $block, $attribute, implode( '; ', array_unique( array_map( __NAMESPACE__ . '\\validate\\text', $problems ) ) ) ) ),
			''
		);
	} catch ( \Throwable $error ) {
		return;
	}
}

function is_reserved_name( array $attribute ): bool {
	$wanted = is_array( $attribute[ MARKER ] ?? null ) ? ( $attribute[ MARKER ]['component'] ?? null ) : null;
	return is_string( $wanted ) && in_array( $wanted, reserved_types(), true );
}

/** @return array{min:int|float,max:int|float,step:int|float|null}|null */
function plain_range( array $attribute ): ?array {
	// "min" and "max" read as "minimum" and "maximum" for the control only; the stored value and core's schema are untouched.
	$min  = $attribute['minimum'] ?? $attribute['min'] ?? null;
	$max  = $attribute['maximum'] ?? $attribute['max'] ?? null;
	$step = $attribute['multipleOf'] ?? null;
	if ( ! in_array( $attribute['type'] ?? null, array( 'number', 'integer' ), true ) || ! is_int( $min ) && ! is_float( $min ) || ! is_int( $max ) && ! is_float( $max ) || $min >= $max ) {
		return null;
	}
	return array(
		'min'  => $min,
		'max'  => $max,
		'step' => ( is_int( $step ) || is_float( $step ) ) && $step > 0 ? $step : null,
	);
}

/**
 * What a developer should hear about the bounds of a plain number: the short names, and a slider that needs both.
 *
 * @return list<array{path:string,code:string,message:string,hint:string}>
 */
function range_problems( array $attribute ): array {
	if ( ! in_array( $attribute['type'] ?? null, array( 'number', 'integer' ), true ) ) {
		return array();
	}
	$problems = array();
	foreach ( array(
		'min' => 'minimum',
		'max' => 'maximum',
	) as $short => $long ) {
		if ( ! array_key_exists( $short, $attribute ) ) {
			continue;
		}
		$problems[] = array_key_exists( $long, $attribute )
			? validate\problem( $short, 'range_name_ignored', '"' . $short . '" is ignored, "' . $long . '" is set', 'remove "' . $short . '"' )
			: validate\problem( $short, 'range_name', '"' . $short . '" is read as "' . $long . '" by the editor control only; core\'s schema checks "' . $long . '"', 'write "' . $long . '" instead of "' . $short . '"' );
	}
	$has = static fn( string $long, string $short ): bool => is_int( $attribute[ $long ] ?? $attribute[ $short ] ?? null ) || is_float( $attribute[ $long ] ?? $attribute[ $short ] ?? null );
	if ( $has( 'minimum', 'min' ) xor $has( 'maximum', 'max' ) ) {
		$problems[] = validate\problem( '', 'range_one_bound', 'the editor draws a number field, not a slider: a slider needs both "minimum" and "maximum"', 'set the other bound too if you want the slider' );
	}
	return $problems;
}

/** @return list<string|int|float|bool>|null */
function plain_enum( array $attribute ): ?array {
	$enum = $attribute['enum'] ?? null;
	if ( ! is_array( $enum ) || ! array_is_list( $enum ) || array() === $enum ) {
		return null;
	}
	foreach ( $enum as $choice ) {
		if ( ! is_scalar( $choice ) ) {
			return null;
		}
	}
	return $enum;
}

/**
 * @param array<string,mixed> $attribute an attribute of one of core's types
 * @param array<string,mixed> $siblings  the block's attributes, which its conditions may name
 * @return array<string,mixed> what the editor needs to draw it in place of core
 */
function native_spec( array $attribute, string $key, array $siblings ): array {
	return array(
		'component'      => '',
		'label'          => is_string( $attribute['label'] ?? null ) ? $attribute['label'] : '',
		'dynamic'        => $attribute['dynamic'] ?? null,
		'options'        => native_options( $attribute ),
		'script'         => '',
		'attribute_type' => is_string( $attribute['type'] ?? null ) ? $attribute['type'] : '',
		'toolbar'        => false,
		'toolbar_field'  => false,
		'enum'           => plain_enum( $attribute ),
		'help'           => is_string( $attribute['help'] ?? null ) ? $attribute['help'] : null,
		'range'          => plain_range( $attribute ),
		'conditions'     => readable_conditions( $attribute, $key, $siblings ),
	);
}

/**
 * A field whose type is off or missing keeps its stored value, drawn as core's plain field would be (nothing for
 * a list or object), with a note on why and where to fix it, so it never shows as a silent text field.
 *
 * @param array<string,mixed>               $args
 * @param array<string,string>              $off   attribute => the type it asks for
 * @param array<string,array<string,mixed>> $types
 * @return array<string,mixed>
 */
function off_fields( array $args, string $name, array $off, array $types ): array {
	if ( array() === $off || ! is_auto_registered( $args ) || empty( $args['render_callback'] ) ) {
		return $args;
	}
	foreach ( $off as $key => $component ) {
		$attribute = $args['attributes'][ $key ];
		$type      = is_string( $attribute['type'] ?? null ) ? $attribute['type'] : '';
		$why       = unavailable( $component, $types );
		if ( null === $why || ( core_marks_type( $type ) && ! core_drew_control( $attribute ) ) ) {
			continue;
		}
		$args['attributes'][ $key ] = take_control( $attribute );
		recorded( $name, (string) $key, array( 'unavailable' => $why + array( 'type' => $component ) ) + native_spec( $attribute, (string) $key, $args['attributes'] ) );
	}
	return $args;
}

function first_unknown( array $attribute ): bool {
	static $said = array();
	$wanted = is_array( $attribute[ MARKER ] ) ? ( $attribute[ MARKER ]['component'] ?? null ) : null;
	if ( ! is_string( $wanted ) ) {
		return true;
	}
	if ( is_reserved_name( $attribute ) ) {
		return false;
	}
	if ( validate\collecting() ) {
		return true;
	}
	if ( isset( $said[ $wanted ] ) ) {
		return false;
	}
	$said[ $wanted ] = true;
	return true;
}

// Server-rendered, so "Edit as HTML" would show only the block comment.
function html_off( array $args, string $name ): array {
	$args['supports'] = is_array( $args['supports'] ?? null ) ? $args['supports'] : array();
	if ( true === ( $args['supports']['html'] ?? null ) ) {
		report( $name, 'supports', array( validate\problem( 'html', 'html_off', '"html" is always off in a block with Easy Fields: its HTML is only the block comment with the stored values', 'remove "html" from "supports"' ) ), 'supports' );
	}
	$args['supports']['html'] = false;
	return $args;
}

// Core checks a block by its schema alone, so a rule would never run, and the name of its function must not reach the editor.
function without_rule( string $block, string $key, array $attribute, string $at = '' ): array {
	$marked = is_array( $attribute[ MARKER ] ?? null );
	if ( array_key_exists( RULE_OPTION, $marked ? $attribute[ MARKER ] : $attribute ) ) {
		report( $block, $key, array( validate\problem( validate\join_path( $at, $marked ? MARKER . '.' . RULE_OPTION : RULE_OPTION ), 'validate_in_block', '"validate" does nothing in a block, its values are not checked on the server', 'remove it and check the value in the render, or use the field in a post group or on an options page' ) ) );
		if ( $marked ) {
			unset( $attribute[ MARKER ][ RULE_OPTION ] );
		} else {
			unset( $attribute[ RULE_OPTION ] );
		}
	}
	$nested = composite( $attribute )['nested'] ?? null;
	foreach ( is_callable( $nested ) ? $nested() : array() as $where => list( $written ) ) {
		// "list" or "lists[2].list", as the type names them.
		$list = &$attribute[ MARKER ];
		foreach ( preg_split( '/[.\[\]]+/', (string) $where, -1, PREG_SPLIT_NO_EMPTY ) as $step ) {
			$list = &$list[ $step ];
		}
		foreach ( $written as $i => $sub ) {
			if ( is_array( $sub ) ) {
				$list[ $i ] = without_rule( $block, $key, $sub, validate\join_path( $at, MARKER . '.' . $where . '[' . $i . ']' ) );
			}
		}
		unset( $list );
	}
	return $attribute;
}

function filter_args( $args, $name, bool $own = false ) {
	if ( ! $own && validate\collecting() ) {
		return validate\aside( static fn() => filter_args( $args, $name, true ) );
	}
	if ( ! is_array( $args ) ) {
		return $args;
	}
	$name = (string) $name;
	if ( ! is_array( $args['attributes'] ?? null ) ) {
		unused_mode( $args, $name );
		return $args;
	}
	$types = null;
	$ruled = array();
	foreach ( conditions_issues( $args['attributes'] ) as $entry ) {
		$ruled[ $entry['top'] ] = true;
		report( $name, $entry['key'], validate\with_outcome( $entry['problems'], 'the field shows always' ), validate\collecting() ? ( isset( validate\seen()[ $entry['top'] ] ) ? FIELDS_KEY : 'attributes' ) . '.' . $entry['top'] : null );
	}
	$leave   = array();
	$off     = array();
	$refused = false;

	foreach ( $args['attributes'] as $key => $attribute ) {
		if ( ! is_array( $attribute ) ) {
			continue;
		}
		if ( ! array_key_exists( MARKER, $attribute ) ) {
			continue;
		}
		$attribute = without_rule( $name, (string) $key, $attribute );
		$args['attributes'][ $key ] = $attribute;
		$types ??= types_for_render();
		$parsed  = parse( $attribute, $types );
		if ( null === $parsed ) {
			continue;
		}
		$component = $parsed['spec']['component'];
		if ( '' !== $component && false === $types[ $component ]['active'] ) {
			$off[ $key ] = $component;
			continue;
		}
		if ( '' === $component && ! first_unknown( $attribute ) ) {
			if ( ! is_reserved_name( $attribute ) ) {
				$leave[ $key ] = true;
			} else {
				$off[ $key ] = (string) $attribute[ MARKER ]['component'];
			}
			continue;
		}
		if ( '' !== $component && ! edits_elsewhere( $name ) && core_owns( $types[ $component ], $attribute ) ) {
			$leave[ $key ] = true;
			continue;
		}
		$problems = $parsed['issues'];
		$schema   = array();
		$spec     = $parsed['spec'];
		$toolbar = own_toolbar( (array) ( $types[ $component ]['options'] ?? array() ), $spec['options']['toolbar'] ?? null ) ? null : toolbar_settings( $spec['options']['toolbar'] ?? null );
		if ( null !== $toolbar && array() !== toolbar_icon_problems( $spec['options']['toolbar'] ?? null ) ) {
			report( $name, (string) $key, toolbar_icon_problems( $spec['options']['toolbar'] ) );
		}
		if ( array() === $problems ) {
			$said            = array();
			$schema          = type_schema( $types[ $component ], $spec['options'], $said, $attribute );
			$spec['options'] = editor_options( $types[ $component ], $spec['options'], $said );
			foreach ( $said as $one ) {
				$problems[] = validate\problem( 'unleashwp', 'type_failed', $one, 'the field type has a fault; tell its author' );
			}
		}
		if ( ! is_auto_registered( $args ) ) {
			$problems[] = validate\problem( '', 'no_auto_register', 'the block needs "supports" => array( "autoRegister" => true )', 'add it, or define the fields under "' . FIELDS_KEY . '", which turns it on' );
		} elseif ( empty( $args['render_callback'] ) ) {
			// Core only passes an autoRegister block to the editor when it has one.
			if ( ! render_reported( $name ) ) {
				$problems[] = validate\problem( '', 'no_render', 'the block needs a "render_callback"', 'add "render_callback" => "acme_render_card", the name of your function' );
			} else {
				$leave[ $key ] = true;
				continue;
			}
		} elseif ( array() === $problems && core_marks_type( $parsed['spec']['attribute_type'] ?? $types[ $component ]['attribute_type'] ) && ! core_drew_control( $attribute ) ) {
			$problems[] = validate\problem( '', 'core_no_control', 'core draws no field for this attribute (a "source" or "role" => "local" keeps it out)', 'remove "source" and "role" from the attribute' );
		}
		if ( array() !== $problems ) {
			report( $name, (string) $key, $problems );
			$leave[ $key ] = true;
			$refused       = true;
			continue;
		}
		$args['attributes'][ $key ] = take_control( merge_schema( $attribute, $schema, $name, (string) $key ) );
		recorded(
			$name,
			(string) $key,
			$spec + array(
				'script'         => $types[ $component ]['script'],
				'attribute_type' => $types[ $component ]['attribute_type'],
				'toolbar'        => $types[ $component ]['toolbar'],
				'toolbar_field'  => $toolbar ?? false,
				'conditions'     => readable_conditions( $attribute, (string) $key, $args['attributes'] ),
			)
		);
	}

	$args = off_fields( $args, $name, $off, $types ?? array() );

	// A block has one Settings panel: once a field is ours, the fields core would still draw move into it.
	if ( isset( recorded()[ $name ] ) || isset( layouts()[ $name ] ) || edits_elsewhere( $name ) ) {
		foreach ( $args['attributes'] as $key => $attribute ) {
			// Core's preview would refuse the block while the value is missing.
			if ( true === ( $attribute['required'] ?? null ) ) {
				unset( $args['attributes'][ $key ]['required'] );
			}
			if ( ! is_array( $attribute ) || isset( $leave[ $key ] ) || ! core_drew_control( $attribute )
				|| ! core_marks_type( is_string( $attribute['type'] ?? null ) ? $attribute['type'] : '' ) ) {
				continue;
			}
			$bar   = $attribute['toolbar'] ?? null;
			$wrong = array_map( static fn( string $one ): array => validate\problem( 'toolbar', 'bad_option_value', $one ), null === $bar ? array() : toolbar_problems( $bar ) );
			$wrong = array_merge( $wrong, toolbar_icon_problems( $bar ) );
			if ( array() !== $wrong ) {
				report( $name, (string) $key, $wrong );
			}
			if ( array() !== range_problems( $attribute ) ) {
				report( $name, (string) $key, range_problems( $attribute ) );
			}
			$args['attributes'][ $key ] = take_control( $args['attributes'][ $key ] );
			recorded( $name, (string) $key, array( 'toolbar_field' => toolbar_settings( $attribute['toolbar'] ?? null ) ?? false ) + native_spec( $attribute, (string) $key, $args['attributes'] ) );
		}
		recorded( $name, null, null, array_keys( $args['attributes'] ) );
		$args = html_off( $args, $name );
	} else {
		// Nothing reads "conditions" unless a field of ours is there.
		foreach ( $args['attributes'] as $key => $attribute ) {
			if ( is_array( $attribute ) && array_key_exists( 'conditions', $attribute ) && ! isset( $ruled[ $key ] ) ) {
				report( $name, (string) $key, array( validate\problem( 'conditions', 'conditions_without_fields', '"conditions" work only in a block with an Easy Fields field', 'define the fields under "' . FIELDS_KEY . '"' ) ) );
			}
			// Core's editor reads neither on an attribute written by hand.
			foreach ( array( 'help', 'toolbar' ) as $setting ) {
				if ( is_array( $attribute ) && ! empty( $attribute[ $setting ] ) && is_auto_registered( $args ) ) {
					report( $name, (string) $key, array( validate\problem( $setting, 'settings_without_fields', '"' . $setting . '" does nothing here, as WordPress draws the fields of this block', 'define the fields under "' . FIELDS_KEY . '"' ) ) );
				}
			}
		}
	}

	// A refused field has said why already.
	if ( ! $refused ) {
		unused_mode( $args, $name );
	}
	return $args;
}

// "edit_mode" moves the fields Easy Fields draws, so a block without one would ignore it without a word.
function unused_mode( array $args, string $name ): void {
	if ( ! edits_elsewhere( $name ) || render_reported( $name ) || ( isset( recorded()[ $name ] ) && ! empty( $args['render_callback'] ) ) ) {
		return;
	}
	report( $name, EDIT_MODE_KEY, array( validate\problem( '', 'edit_mode_unused', '"' . EDIT_MODE_KEY . '" does nothing, as Easy Fields draws no field of this block', 'define its fields under "' . FIELDS_KEY . '" and give it a "render_callback", or remove "' . EDIT_MODE_KEY . '"' ) ), EDIT_MODE_KEY );
}

/**
 * @param array{icon:string,group:string,sidebar:bool}|false $settings
 * @return array{icon:string,group:string,sidebar:bool}|false
 */
function toolbar_field( $settings, string $attribute, string $block ) {
	if ( ! is_array( $settings ) || ! function_exists( 'apply_filters' ) ) {
		return is_array( $settings ) ? $settings : false;
	}
	try {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- shared across UnleashWP plugins
		$filtered = apply_filters( TOOLBAR_FILTER, $settings, $attribute, $block );
	} catch ( \Throwable $error ) {
		report( $block, $attribute, array( validate\problem( 'unleashwp.toolbar', 'toolbar_filter', 'a callback on "' . TOOLBAR_FILTER . '" threw; the marker\'s toolbar settings stay', 'fix the callback' ) ) );
		return $settings;
	}
	if ( false === $filtered ) {
		return false;
	}
	$problems = is_array( $filtered ) ? array_merge( toolbar_problems( $filtered ), toolbar_icon_problems( $filtered ) ) : array( '"' . TOOLBAR_FILTER . '" must return an array or false' );
	if ( array() !== $problems ) {
		report( $block, $attribute, array_map( static fn( string $one ): array => validate\problem( 'unleashwp.toolbar', 'toolbar_filter', $one, 'return true, false or array( "icon" => ..., "group" => ..., "sidebar" => ... ) from the filter' ), $problems ) );
	}
	return is_array( $filtered ) ? ( toolbar_settings( $filtered, $settings ) ?? $settings ) : $settings;
}

/** @param array<string,mixed> $type */
function core_owns( array $type, array $attribute ): bool {
	if ( null === $type['core'] ) {
		return false;
	}
	try {
		return true === call_user_func( $type['core'], $attribute );
	} catch ( \Throwable $error ) {
		return false;
	}
}

/**
 * @param array<string,mixed> $type
 * @param array<string,mixed> $options
 * @param list<string>        $problems
 * @return array<string,mixed>
 */
function type_schema( array $type, array $options, array &$problems, array $attribute = array() ): array {
	$schema = array();
	if ( null !== $type['schema'] ) {
		try {
			$schema = (array) while_reading( static fn() => call_with_attribute( $type['schema'], $options, $attribute ) );
		} catch ( \Throwable $error ) {
			// The message may contain paths and is printed with WP_DEBUG_DISPLAY.
			$problems[] = 'the type\'s schema threw';
			return array();
		}
	}
	if ( true === ( $options['required'] ?? false ) && 'string' === ( $attribute['type'] ?? $type['attribute_type'] ) && ! isset( $schema['minLength'] ) ) {
		$schema['minLength'] = 1;
	}
	if ( true === ( $options['required'] ?? false ) && 'array' === ( $attribute['type'] ?? $type['attribute_type'] ) && ! isset( $schema['minItems'] ) ) {
		$schema['minItems'] = 1;
	}
	return $schema;
}

/**
 * @param array<string,mixed> $type
 * @param array<string,mixed> $options
 * @param list<string>        $problems
 * @return array<string,mixed>
 */
function editor_options( array $type, array $options, array &$problems ): array {
	unset( $options['validate'] );
	if ( null === ( $type['editor'] ?? null ) ) {
		return $options;
	}
	try {
		$shaped = call_user_func( $type['editor'], $options );
		if ( is_array( $shaped ) ) {
			return $shaped;
		}
		$problems[] = 'the type\'s editor options must be an array';
		return $options;
	} catch ( \Throwable $error ) {
		$problems[] = 'the type\'s editor options threw';
		return $options;
	}
}

// A key that is already set wins.
function merge_schema( array $attribute, array $schema, string $block, string $key ): array {
	foreach ( $schema as $keyword => $value ) {
		if ( ! array_key_exists( $keyword, $attribute ) ) {
			$attribute[ $keyword ] = $value;
		} elseif ( $attribute[ $keyword ] !== $value ) {
			report( $block, $key, array( validate\problem( $keyword, 'schema_clash', '"' . $keyword . '" is set on the attribute already; it stays, the field type would set another value', 'remove "' . $keyword . '" from the attribute, the field type sets it' ) ) );
		}
	}
	return $attribute;
}

function asset( string $name ): array {
	$file  = __DIR__ . '/build/' . $name . '.asset.php';
	if ( ! is_readable( $file ) ) {
		// Without this file the script loads without its dependencies.
		if ( function_exists( '_doing_it_wrong' ) ) {
			_doing_it_wrong( __FUNCTION__, esc_html( sprintf( 'Easy Fields: %s is missing; run npm run build.', basename( $file ) ) ), '' );
		}
		$asset = array();
	} else {
		$asset = require $file;
	}
	return array(
		'dependencies' => (array) ( $asset['dependencies'] ?? array() ),
		'version'      => (string) ( $asset['version'] ?? version() ),
	);
}

function register_assets(): void {
	if ( ! function_exists( 'wp_register_script' ) ) {
		return;
	}
	$fields = asset( 'fields' );
	wp_register_script( SCRIPT, base_url( 'build/fields.js' ), $fields['dependencies'], $fields['version'], true );
	$ui = asset( 'ui' );
	wp_register_script( UI, base_url( 'build/ui.js' ), $ui['dependencies'], $ui['version'], true );
	wp_register_script( CONTROLS, false, array( SCRIPT ), version(), true );
	if ( function_exists( 'wp_register_style' ) ) {
		wp_register_style( UI, base_url( 'assets/ui.css' ), array( 'wp-components', 'wp-edit-blocks' ), version() );
	}
}

// $form: the fields one of our admin forms draws. No block draws there, so only the types of these fields load.
function editor_assets( mixed $form = null ): void {
	// do_action() hands a hooked call ''.
	$form     = is_array( $form ) ? $form : null;
	$blocks   = recorded();
	$controls = wp_script_is( CONTROLS, 'enqueued' );
	$groups   = null === $form ? post_editor_fields() : array( $form );
	if ( null === $form && array() === $blocks && array() === inner_blocks() && array() === copied_blocks() && ! $controls && array() === $groups ) {
		return;
	}
	wp_enqueue_script( SCRIPT );
	wp_enqueue_style( UI );
	// Not on the handle, because the canvas frame loads it too.
	if ( null === $form || $controls || needs_media_library( $form ) ) {
		wp_enqueue_style( 'wp-media-utils' );
	}

	$types   = types();
	$scripts = array();
	foreach ( $blocks as $block => $attributes ) {
		foreach ( $attributes as $attribute => $spec ) {
			// Filtered here, because a theme may add its callback after the block.
			$blocks[ $block ][ $attribute ]['toolbar_field'] = toolbar_field( $spec['toolbar_field'] ?? false, (string) $attribute, (string) $block );
			// A form screen draws no block, so the blocks' lists stay unread there.
			if ( null === $form ) {
				$blocks[ $block ][ $attribute ]['options'] = with_lists( (array) ( $spec['options'] ?? array() ) );
			}
			if ( null !== $form || '' === $spec['script'] ) {
				continue;
			}
			$scripts[ $spec['script'] ][] = array( (string) $block, (string) $attribute );
		}
		// A field nested in another field's options (a row's icon, say) draws through its own script too.
		foreach ( null === $form ? $attributes : array() as $attribute => $spec ) {
			foreach ( nested_components( (array) ( $spec['options'] ?? array() ) ) as $component ) {
				if ( isset( $types[ $component ] ) && $types[ $component ]['active'] ) {
					$scripts[ $types[ $component ]['script'] ][] = array( (string) $block, (string) $attribute );
				}
			}
		}
	}
	// A list of fields per group, as two post types may give one name to different fields.
	foreach ( $groups as $fields ) {
		// The declared options and the shaped ones the script is handed.
		foreach ( nested_components( array( $fields, array_map( static fn( array $field ): array => (array) $field['options'], form_descriptors( $fields ) ) ) ) as $component ) {
			if ( isset( $types[ $component ] ) && $types[ $component ]['active'] ) {
				$scripts[ $types[ $component ]['script'] ][] = array( 'controls', $component );
			}
		}
	}
	$listed = array();
	foreach ( $types as $name => $type ) {
		$listed[ $name ] = array(
			'attribute_type' => $type['attribute_type'],
			'toolbar'        => $type['toolbar'],
			'active'         => $type['active'],
		);
	}
	if ( $controls ) {
		$scripts += every_type_script( $types );
	}
	enqueue_type_scripts( $scripts, $types );

	// HEX_TAG, so a label containing </script> cannot end the script.
	$json = wp_json_encode(
		array(
			'blocks'  => (object) $blocks,
			'types'   => (object) $listed,
			// Why a type is off or missing, from the plugin behind it, so the field says where to fix it.
			'missing' => (object) unavailable_types( $types ),
			'layouts' => (object) array_intersect_key( layouts(), $blocks ),
			'modes'   => (object) array_intersect_key( edit_modes(), $blocks ),
			'inner'   => (object) inner_editor_data(),
		),
		JSON_HEX_TAG | JSON_HEX_AMP
	);
	if ( false === $json ) {
		// INF or too deep an option would leave "fieldsData = ;" and break every panel.
		$first = array_key_first( $blocks );
		report( (string) ( $first ?? 'controls' ), null === $first ? '' : (string) array_key_first( $blocks[ $first ] ), array( validate\problem( 'unleashwp', 'options_not_json', 'the marker options cannot be sent to the editor as JSON', 'use only text, numbers, true, false and arrays of them' ) ) );
		// Without the names the editor would save those blocks without their inner blocks.
		$inner = array_map( static fn(): object => (object) array(), inner_blocks() );
		$json  = (string) wp_json_encode( array( 'blocks' => (object) array(), 'types' => (object) array() ) + ( array() === $inner ? array() : array( 'inner' => $inner ) ), JSON_HEX_TAG | JSON_HEX_AMP );
	}
	wp_add_inline_script( SCRIPT, 'window.unleashwp = window.unleashwp || {}; window.unleashwp.fieldsData = ' . $json . ';', 'before' );
}

/**
 * @param array<string,array<string,mixed>> $types
 * @return array<string,list<array{0:string,1:string}>> handle => who uses it, for every active type
 */
function every_type_script( array $types ): array {
	$scripts = array();
	foreach ( $types as $name => $type ) {
		if ( $type['active'] ) {
			$scripts[ $type['script'] ][] = array( 'controls', (string) $name );
		}
	}
	return $scripts;
}

/**
 * @param array<string,list<array{0:string,1:string}>> $scripts handle => who uses it
 * @param array<string,array<string,mixed>>            $types
 */
function enqueue_type_scripts( array $scripts, array $types ): void {
	foreach ( $scripts as $handle => $users ) {
		if ( ! wp_script_is( (string) $handle, 'registered' ) ) {
			// Loading every type's script is ours, so a type that registers its own only where it is used is no fault.
			if ( 'controls' === $users[0][0] ) {
				continue;
			}
			report( $users[0][0], $users[0][1], array( validate\problem( 'unleashwp.component', 'script_missing', 'the field script "' . $handle . '" is not registered', 'register the script before the editor loads, on "init"' ) ) );
			continue;
		}
		wp_enqueue_script( (string) $handle );
		// An extension's script comes after the type's, which it names as a dependency.
		foreach ( $types as $name => $type ) {
			if ( $type['script'] !== $handle ) {
				continue;
			}
			foreach ( $type['scripts'] ?? array() as $more ) {
				if ( wp_script_is( $more, 'registered' ) ) {
					wp_enqueue_script( $more );
				} else {
					report_type( (string) $name, 'the extension script "' . $more . '" is not registered; register it on "init"' );
				}
			}
		}
	}
}

// Another plugin's script on the controls handle may draw any type, also one queued after our fields.
function form_controls_assets(): void {
	if ( wp_script_is( CONTROLS, 'enqueued' ) ) {
		$types = types();
		enqueue_type_scripts( every_type_script( $types ), $types );
		wp_enqueue_style( 'wp-media-utils' );
	}
}

/**
 * The types of fields written inside a type's options, at any depth.
 *
 * @param array<mixed> $options
 * @return list<string>
 */
function nested_components( array $options, int $depth = 0 ): array {
	$found = array();
	// Each level of rows is up to five arrays deep, three levels of them must be read.
	if ( $depth > 32 ) {
		return $found;
	}
	foreach ( $options as $value ) {
		if ( ! is_array( $value ) ) {
			continue;
		}
		$wanted = is_array( $value[ MARKER ] ?? null ) ? ( $value[ MARKER ]['component'] ?? null ) : null;
		if ( is_string( $wanted ) && '' !== $wanted ) {
			$found[] = $wanted;
		}
		// Another plugin's type may name a type in a shape of its own; one script too many beats a broken field.
		if ( is_string( $value['type'] ?? null ) ) {
			$found[] = $value['type'];
		}
		$found = array_merge( $found, nested_components( $value, $depth + 1 ) );
	}
	return array_values( array_unique( $found ) );
}

const EDITOR_COMPONENTS = array( 'wysiwyg' );
const MEDIA_COMPONENTS  = array( 'image', 'file' );

/**
 * @param list<string>                    $components
 * @param (callable(array):bool)|null     $with       Also asked of the field's options when it is of a component.
 */
function holds_component( mixed $fields, array $components, ?callable $with = null ): bool {
	foreach ( is_array( $fields ) ? $fields : array() as $field ) {
		if ( ! is_array( $field ) ) {
			continue;
		}
		$marker  = is_array( $field[ MARKER ] ?? null ) ? $field[ MARKER ] : $field;
		$options = is_array( $marker['options'] ?? null ) ? $marker['options'] : $marker;
		if ( ( in_array( $marker['component'] ?? null, $components, true ) || in_array( $field['type'] ?? null, $components, true ) ) && ( null === $with || $with( $options ) ) ) {
			return true;
		}
		if ( isset( $field['component'] ) ) {
			$field = array( 'type' => $field['attribute_type'] ?? null, MARKER => array( 'component' => $field['component'] ) + $options );
		}
		foreach ( ( composite( isset( $field[ MARKER ] ) ? $field : field_attribute( $field )['field'] )['nested'] ?? static fn(): array => array() )() as $lists ) {
			if ( holds_component( $lists[0], $components, $with ) ) {
				return true;
			}
		}
	}
	return false;
}

function enqueue_media_library(): void {
	wp_enqueue_media();
	if ( ! current_user_can( 'upload_files' ) || ! wp_script_is( SCRIPT, 'registered' ) ) {
		return;
	}
	wp_add_inline_script( SCRIPT, 'window.unleashwp = window.unleashwp || {}; window.unleashwp.mediaLibrary = true;', 'before' );
	$registered = wp_scripts()->registered[ SCRIPT ] ?? null;
	if ( is_object( $registered ) && ! in_array( 'media-editor', (array) $registered->deps, true ) ) {
		$registered->deps[] = 'media-editor';
	}
}

function wants_editor_media( array $options ): bool {
	return false !== ( $options['media_upload'] ?? true );
}

function needs_media_library( mixed $fields ): bool {
	// Filter args: ( $components ). A plugin whose field picks from the media library adds its component.
	$media = function_exists( 'apply_filters' ) ? apply_filters( 'unleashwp_fields_media_components', MEDIA_COMPONENTS ) : MEDIA_COMPONENTS;
	if ( holds_component( $fields, array_values( array_filter( is_array( $media ) ? $media : MEDIA_COMPONENTS, 'is_string' ) ) ) ) {
		return true;
	}
	return function_exists( 'current_user_can' ) && current_user_can( 'upload_files' ) && holds_component( $fields, EDITOR_COMPONENTS, __NAMESPACE__ . '\\wants_editor_media' );
}

function screen_holds( array $components, ?callable $with = null ): bool {
	foreach ( recorded() as $fields ) {
		if ( holds_component( $fields, $components, $with ) ) {
			return true;
		}
	}
	foreach ( extended_blocks() as $entry ) {
		if ( holds_component( $entry['fields'] ?? null, $components, $with ) ) {
			return true;
		}
	}
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	$type   = is_object( $screen ) && is_string( $screen->post_type ?? null ) ? $screen->post_type : '';
	foreach ( post_groups()[ $type ] ?? array() as $group ) {
		if ( holds_component( $group['fields'], $components, $with ) ) {
			return true;
		}
	}
	return false;
}

function editor_needs( array $components, ?callable $with = null ): bool {
	if ( screen_holds( $components, $with ) ) {
		return true;
	}
	if ( ! function_exists( 'wp_scripts' ) ) {
		return false;
	}
	$scripts = wp_scripts();
	return depends_on( $scripts, (array) $scripts->queue, CONTROLS );
}

// WP_Dependencies::recurse_deps() is protected, so walk the dependencies here.
function depends_on( object $scripts, array $handles, string $target, array &$seen = array() ): bool {
	foreach ( $handles as $handle ) {
		if ( isset( $seen[ $handle ] ) ) {
			continue;
		}
		$seen[ $handle ] = true;
		$deps            = $scripts->registered[ $handle ]->deps ?? array();
		if ( in_array( $target, $deps, true ) || depends_on( $scripts, $deps, $target, $seen ) ) {
			return true;
		}
	}
	return false;
}

// enqueue_block_assets reaches the iframed canvas, and is_admin() keeps these off the front end.
function look_assets(): void {
	if ( ! is_admin() || array() === recorded() ) {
		return;
	}
	wp_enqueue_style( LOOK, base_url( 'assets/editor.css' ), array(), version() );
	wp_enqueue_style( UI );
	canvas_core_styles();
}

// The canvas iframe has none of core's styles, so a field drawn inside its block takes the one sheet of its core control.
function canvas_core_styles(): void {
	// enqueue_block_assets also fires on every other admin screen.
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! function_exists( 'wp_styles' ) || ! is_object( $screen ) || ! $screen->is_block_editor() ) {
		return;
	}
	// Core says no while it collects for the iframe. The page around it has these sheets, a second copy there would come after ours and win.
	if ( wp_should_load_block_editor_scripts_and_styles() ) {
		return;
	}
	foreach ( CANVAS_STYLES as $handle => list( $from, $components ) ) {
		$core = wp_styles()->registered[ $from ] ?? null;
		if ( ! is_object( $core ) || ! is_string( $core->src ) || '' === $core->src || ! screen_holds( $components ) ) {
			continue;
		}
		wp_enqueue_style( $handle, $core->src, array(), $core->ver );
		// Core picks the rtl and minified files from this data.
		foreach ( array( 'rtl', 'suffix' ) as $key ) {
			if ( isset( $core->extra[ $key ] ) ) {
				wp_style_add_data( $handle, $key, $core->extra[ $key ] );
			}
		}
	}
}

// The editor asks by POST, and get_param() reads the JSON body just as it read the query.
function preview_known_attributes( mixed $result, mixed $server, mixed $request ): mixed {
	if ( null !== $result || ! $request instanceof \WP_REST_Request || ! preg_match( '#^/wp/v2/block-renderer/([a-z0-9-]+/[a-z0-9-]+)$#', $request->get_route(), $m ) || ! isset( recorded()[ $m[1] ] ) && ! isset( copied_blocks()[ $m[1] ] ) ) {
		return $result;
	}
	$type       = \WP_Block_Type_Registry::get_instance()->get_registered( $m[1] );
	$attributes = $request->get_param( 'attributes' );
	if ( null === $type || ! is_array( $attributes ) ) {
		return $result;
	}
	$schemas = (array) $type->get_attributes();
	$known   = array_intersect_key( $attributes, $schemas );
	foreach ( $known as $name => $value ) {
		$known[ $name ] = known_entries( $value, (array) $schemas[ $name ] );
	}
	// Core answers 400 to a value the schema refuses, an empty required field or a choice since removed. The page
	// drops such a value and takes the default (prepare_attributes_for_render), so the preview shows the same.
	foreach ( $known as $name => $value ) {
		if ( is_wp_error( rest_validate_value_from_schema( $value, (array) $schemas[ $name ], (string) $name ) ) ) {
			unset( $known[ $name ] );
		}
	}
	if ( $known !== $attributes ) {
		$request->set_param( 'attributes', $known );
	}
	return $result;
}

function hook(): void {
	if ( ! function_exists( 'add_action' ) ) {
		return;
	}
	add_action( 'init', __NAMESPACE__ . '\\register_assets' );
	post_fields_hooks();
	options_hooks();
	add_filter( 'render_block_data', __NAMESPACE__ . '\\known_block_entries', 11 );
	folders_hooks();
	if ( core_supported() ) {
		add_filter( 'register_block_type_args', __NAMESPACE__ . '\\build_args', BUILD_PRIORITY, 2 );
		add_filter( 'register_block_type_args', __NAMESPACE__ . '\\filter_args', PRIORITY, 2 );
		// After the blocks queued their editor scripts, since one may depend on the controls handle.
		add_action( 'enqueue_block_editor_assets', __NAMESPACE__ . '\\editor_assets', 100 );
		add_action( 'enqueue_block_assets', __NAMESPACE__ . '\\look_assets' );
		add_filter( 'rest_pre_dispatch', __NAMESPACE__ . '\\preview_known_attributes', 10, 3 );
		inner_hooks();
	} else {
		add_filter( 'register_block_type_args', __NAMESPACE__ . '\\unsupported_args', BUILD_PRIORITY, 2 );
	}
}
