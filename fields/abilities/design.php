<?php
// The look of a block through abilities: only what WordPress and the theme allow on that block, never a free value or CSS.

declare(strict_types=1);

namespace EasyFields\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A theme.json setting as the editor reads it for this block: the block's own entry first, then the site's. */
function theme_setting( string $block, array $path ): mixed {
	static $none;
	$all = (array) wp_get_global_settings();
	$own = _wp_array_get( $all, array_merge( array( 'blocks', $block ), $path ), $none );
	return null === $own ? _wp_array_get( $all, $path, $none ) : $own;
}

/** @return list<string> the alignments the editor offers for this block on this theme */
function block_aligns( \WP_Block_Type $type ): array {
	$support = $type->supports['align'] ?? false;
	$offered = array( 'left', 'center', 'right', 'wide', 'full' );
	$offered = true === $support ? $offered : array_values( array_intersect( $offered, is_array( $support ) ? $support : array() ) );
	if ( array() === array_intersect( $offered, array( 'wide', 'full' ) ) ) {
		return $offered;
	}
	// Without a wide width the editor offers neither wide nor full.
	$wide = false !== ( $type->supports['alignWide'] ?? true ) && ( current_theme_supports( 'align-wide' ) || ! empty( theme_setting( $type->name, array( 'layout', 'wideSize' ) ) ) );
	return $wide ? $offered : array_values( array_diff( $offered, array( 'wide', 'full' ) ) );
}

// The blocks saved as markup whose look can be set: the wrappers of a section.
const DRESSED_BLOCKS = array( 'core/group', 'core/columns', 'core/column' );
// What dressed() writes into the markup of such a wrapper; another setting would be lost.
const WRAPPER_KEYS   = array( 'align', 'layout', 'spacing', 'backgroundColor', 'textColor', 'gradient' );
const DESIGN_KEYS    = array( ...WRAPPER_KEYS, 'fontSize', 'fontFamily', 'borderColor', 'shadow' );
// Where theme.json keeps the presets of a key, and the switch that takes WordPress's own out.
const PRESETS = array(
	'backgroundColor' => array( array( 'color', 'palette' ), array( 'color', 'defaultPalette' ) ),
	'textColor'       => array( array( 'color', 'palette' ), array( 'color', 'defaultPalette' ) ),
	'borderColor'     => array( array( 'color', 'palette' ), array( 'color', 'defaultPalette' ) ),
	'gradient'        => array( array( 'color', 'gradients' ), array( 'color', 'defaultGradients' ) ),
	'fontSize'        => array( array( 'typography', 'fontSizes' ), array( 'typography', 'defaultFontSizes' ) ),
	'fontFamily'      => array( array( 'typography', 'fontFamilies' ), array() ),
	'shadow'          => array( array( 'shadow', 'presets' ), array( 'shadow', 'defaultPresets' ) ),
	'spacing'         => array( array( 'spacing', 'spacingSizes' ), array( 'spacing', 'defaultSpacingSizes' ) ),
);

/** @return list<string> the preset slugs the editor offers for this block */
function preset_slugs( string $block, string $key ): array {
	list( $path, $switch ) = PRESETS[ $key ];
	$sets = (array) theme_setting( $block, $path );
	if ( array() !== $switch && false === theme_setting( $block, $switch ) ) {
		unset( $sets['default'] );
	}
	$slugs = array();
	foreach ( $sets as $origin ) {
		foreach ( (array) $origin as $entry ) {
			if ( isset( $entry['slug'] ) ) {
				$slugs[] = (string) $entry['slug'];
			}
		}
	}
	return array_values( array_unique( $slugs ) );
}

/** Whether the block itself has this setting, whatever the theme says. */
function block_supports_design( \WP_Block_Type $type, string $key ): bool {
	$color = $type->supports['color'] ?? false;
	$part  = static fn( string $name, bool $unsaid ): bool => true === $color ? $unsaid : is_array( $color ) && ( $color[ $name ] ?? $unsaid );
	return (bool) match ( $key ) {
		'align'           => array() !== block_aligns( $type ),
		'layout'          => $type->supports['layout'] ?? $type->supports['__experimentalLayout'] ?? false,
		'spacing'         => array_intersect_key( (array) ( $type->supports['spacing'] ?? array() ), array( 'padding' => 1, 'margin' => 1, 'blockGap' => 1 ) ),
		'backgroundColor' => $part( 'background', true ),
		'textColor'       => $part( 'text', true ),
		'gradient'        => is_array( $color ) && ! empty( $color['gradients'] ),
		'fontSize'        => $type->supports['typography']['fontSize'] ?? false,
		'fontFamily'      => $type->supports['typography']['__experimentalFontFamily'] ?? false,
		'borderColor'     => $type->supports['__experimentalBorder']['color'] ?? $type->supports['border']['color'] ?? false,
		'shadow'          => $type->supports['shadow'] ?? false,
		default           => false,
	};
}

/** Whether the theme or its developer switched the control of this setting off. */
function design_locked( \WP_Block_Type $type, string $key ): bool {
	$name = $type->name;
	return match ( $key ) {
		'backgroundColor' => false === theme_setting( $name, array( 'color', 'background' ) ),
		'textColor'       => false === theme_setting( $name, array( 'color', 'text' ) ),
		'borderColor'     => true !== theme_setting( $name, array( 'border', 'color' ) ),
		'layout'          => false === theme_setting( $name, array( 'layout', 'allowEditing' ) ) || false === ( $type->supports['layout']['allowEditing'] ?? true ),
		default           => false,
	};
}

function switched_off(): array {
	return array( 'message' => __( 'This setting is off for this block on this site.', 'easy-fields' ) );
}

/** @return array{value:mixed}|array{message:string,allowed?:list<string>} */
function layout_value( \WP_Block_Type $type, mixed $value ): array {
	$support = (array) ( $type->supports['layout'] ?? $type->supports['__experimentalLayout'] ?? array() );
	$types   = false === ( $support['allowSwitching'] ?? false ) && isset( $support['default']['type'] ) ? array( $support['default']['type'] ) : array( 'default', 'constrained', 'flex', 'grid' );
	$rules   = array(
		'type'           => $types,
		'orientation'    => false === ( $support['allowOrientation'] ?? true ) ? array() : array( 'horizontal', 'vertical' ),
		'justifyContent' => false === ( $support['allowJustification'] ?? true ) ? array() : array( 'left', 'center', 'right', 'space-between', 'stretch' ),
		'flexWrap'       => array( 'wrap', 'nowrap' ),
	);
	$fine = is_array( $value ) && isset( $value['type'] );
	foreach ( $fine ? $value : array() as $key => $one ) {
		$fine = $fine && in_array( $one, $rules[ $key ] ?? array(), true );
	}
	return $fine ? array( 'value' => $value ) : array(
		'message' => __( 'Send a layout with a type, and only orientation, justifyContent and flexWrap beside it; widths come from the theme.', 'easy-fields' ),
		'allowed' => $types,
	);
}

/** @return array{value:mixed}|array{message:string,allowed?:list<string>} the value as the style attribute keeps it */
function spacing_value( \WP_Block_Type $type, mixed $value ): array {
	$sizes = preset_slugs( $type->name, 'spacing' );
	$wrong = array(
		'message' => __( 'Send padding, margin or blockGap with spacing sizes of the theme, as describe-site names them.', 'easy-fields' ),
		'allowed' => $sizes,
	);
	if ( ! is_array( $value ) || array() === $value ) {
		return $wrong;
	}
	$preset = static function ( mixed $one ) use ( $sizes ): ?string {
		$slug = is_string( $one ) || is_int( $one ) ? str_replace( 'var:preset|spacing|', '', (string) $one ) : '';
		return in_array( $slug, $sizes, true ) ? 'var:preset|spacing|' . $slug : null;
	};
	$out = array();
	foreach ( $value as $key => $one ) {
		$support = ( (array) ( $type->supports['spacing'] ?? array() ) )[ $key ] ?? false;
		if ( ! in_array( $key, array( 'padding', 'margin', 'blockGap' ), true ) ) {
			return $wrong;
		}
		if ( ! $support || true !== theme_setting( $type->name, array( 'spacing', $key ) ) ) {
			return switched_off();
		}
		if ( 'blockGap' === $key ) {
			$out[ $key ] = $preset( $one );
			if ( null === $out[ $key ] ) {
				return $wrong;
			}
			continue;
		}
		$sides   = is_array( $support ) ? array_values( array_intersect( array( 'top', 'right', 'bottom', 'left' ), array_merge( $support, in_array( 'vertical', $support, true ) ? array( 'top', 'bottom' ) : array(), in_array( 'horizontal', $support, true ) ? array( 'left', 'right' ) : array() ) ) ) : array( 'top', 'right', 'bottom', 'left' );
		$one     = is_array( $one ) ? $one : array_fill_keys( $sides, $one );
		// In the order the editor writes the sides.
		$out[ $key ] = array_map( $preset, array_replace( array_intersect_key( array_flip( $sides ), $one ), $one ) );
		if ( array() === $one || array() !== array_diff( array_keys( $one ), $sides ) || in_array( null, $out[ $key ], true ) ) {
			return $wrong;
		}
	}
	return array( 'value' => $out );
}

/**
 * One setting of a block, as its control would take it.
 *
 * @return array{value:mixed}|array{message:string,allowed?:list<string>}
 */
function design_value( \WP_Block_Type $type, string $key, mixed $value ): array {
	if ( design_locked( $type, $key ) ) {
		return switched_off();
	}
	// From JSON an object may arrive as stdClass.
	$value = json_decode( (string) wp_json_encode( $value ), true );
	if ( 'align' === $key ) {
		$offered = block_aligns( $type );
		return in_array( $value, $offered, true ) ? array( 'value' => $value ) : array( 'message' => __( 'This block cannot be aligned like that.', 'easy-fields' ), 'allowed' => $offered );
	}
	if ( 'layout' === $key ) {
		return layout_value( $type, $value );
	}
	if ( 'spacing' === $key ) {
		return spacing_value( $type, $value );
	}
	$slugs = preset_slugs( $type->name, $key );
	return in_array( $value, $slugs, true ) ? array( 'value' => $value ) : array( 'message' => __( 'Send a preset of the theme by its slug, as describe-site names them.', 'easy-fields' ), 'allowed' => $slugs );
}

/** @return list<string> the block styles the editor offers for this block */
function style_names( \WP_Block_Type $type ): array {
	if ( false === ( $type->supports['customClassName'] ?? true ) ) {
		return array();
	}
	$registered = array_keys( \WP_Block_Styles_Registry::get_instance()->get_registered_styles_for_block( $type->name ) );
	return array_values( array_unique( array_merge( array_map( 'strval', array_column( (array) $type->styles, 'name' ) ), array_map( 'strval', $registered ) ) ) );
}

/** The saved opening tag with the classes and styles the editor's save() adds for these settings. */
function dressed( string $markup, array $attrs ): string {
	$classes = array();
	if ( isset( $attrs['align'] ) ) {
		$classes[] = 'align' . $attrs['align'];
	}
	if ( isset( $attrs['className'] ) ) {
		$classes[] = $attrs['className'];
	}
	$slug = static fn( string $key ): string => _wp_to_kebab_case( (string) $attrs[ $key ] );
	if ( isset( $attrs['textColor'] ) ) {
		$classes[] = 'has-' . $slug( 'textColor' ) . '-color';
	}
	if ( isset( $attrs['gradient'] ) ) {
		$classes[] = 'has-' . $slug( 'gradient' ) . '-gradient-background';
	}
	if ( isset( $attrs['backgroundColor'] ) ) {
		$classes[] = 'has-' . $slug( 'backgroundColor' ) . '-background-color';
	}
	if ( isset( $attrs['textColor'] ) ) {
		$classes[] = 'has-text-color';
	}
	if ( isset( $attrs['backgroundColor'] ) || isset( $attrs['gradient'] ) ) {
		$classes[] = 'has-background';
	}
	$css = '';
	foreach ( array( 'margin', 'padding' ) as $box ) {
		foreach ( (array) ( $attrs['style']['spacing'][ $box ] ?? array() ) as $side => $size ) {
			$css .= $box . '-' . $side . ':var(--wp--preset--spacing--' . _wp_to_kebab_case( substr( $size, strlen( 'var:preset|spacing|' ) ) ) . ');';
		}
	}
	if ( array() === $classes && '' === $css ) {
		return $markup;
	}
	return (string) preg_replace_callback(
		'~^<([a-z0-9]+(?: role="[a-z]+")?)(?: class="([^"]*)")?~',
		static fn( array $m ): string => '<' . $m[1] . ( '' === trim( ( $m[2] ?? '' ) . implode( ' ', $classes ) ) ? '' : ' class="' . esc_attr( trim( ( $m[2] ?? '' ) . ' ' . implode( ' ', $classes ) ) ) . '"' ) . ( '' === $css ? '' : ' style="' . esc_attr( rtrim( $css, ';' ) ) . '"' ),
		$markup,
		1
	);
}
