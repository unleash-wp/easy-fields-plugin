<?php
// What WPML and Polylang need to know about the fields, made from the field definitions. Loaded only when one of them runs.

declare(strict_types=1);

namespace EasyFields\Multilingual;

use const UnleashWP\Fields\FIELDS_KEY;
use const UnleashWP\Fields\MARKER;
use const UnleashWP\Fields\TRANSLATE_KEY;
use const UnleashWP\Fields\TRANSLATE_VALUES;
use function UnleashWP\Fields\extended_blocks;
use function UnleashWP\Fields\option_name;
use function UnleashWP\Fields\option_names;
use function UnleashWP\Fields\options_pages;
use function UnleashWP\Fields\page_fields;
use function UnleashWP\Fields\post_groups;
use function UnleashWP\Fields\recorded;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const TEXT_TYPES = array( 'textarea', 'wysiwyg', 'url', 'link' );

const STRINGS = 'Easy Fields';

// The definitions WPML last read, so it reads them again only after a change.
const SEEN_OPTION = 'easy_fields_multilingual';

/** @param array<string,mixed> $field */
function action( array $field ): string {
	if ( in_array( $field[ TRANSLATE_KEY ] ?? null, TRANSLATE_VALUES, true ) ) {
		return $field[ TRANSLATE_KEY ];
	}
	$type = $field[ MARKER ]['component'] ?? '';
	$text = '' === $type ? 'string' === ( $field['type'] ?? '' ) && ! isset( $field['enum'] ) && ! isset( $field['format'] ) : in_array( $type, TEXT_TYPES, true );
	// Never "copy" unasked: it would write over values that already differ by language.
	return $text ? 'translate' : 'copy-once';
}

/**
 * One key may stand for several fields, in two post types or two layouts: "copy" only where all of them say so.
 *
 * @param array<string,string|null> $keys
 * @param array<string,string|null> $more
 * @return array<string,string|null>
 */
function joined( array $keys, array $more ): array {
	foreach ( $more as $key => $action ) {
		if ( array_key_exists( $key, $keys ) && $keys[ $key ] !== $action ) {
			$action = in_array( 'translate', array( $keys[ $key ], $action ), true ) ? 'translate' : 'copy-once';
		}
		$keys[ $key ] = $action;
	}
	return $keys;
}

/** @return array<string,string> meta key => action; a type that stores more keys than one adds them */
function post_keys( string $post_type, bool $public = false ): array {
	static $known = array();
	$site = get_current_blog_id() . ( $public ? ' public' : '' );
	if ( isset( $known[ $site ][ $post_type ] ) ) {
		return $known[ $site ][ $post_type ];
	}
	$fields = array_merge( array(), ...array_values( array_column( post_groups()[ $post_type ] ?? array(), 'fields' ) ) );
	$fields = $public ? array_filter( $fields, static fn( array $field ): bool => true === ( $field['public'] ?? false ) ) : $fields;
	$keys   = array() === $fields ? array() : (array) apply_filters( 'easy_fields_translation_keys', array_map( __NAMESPACE__ . '\\action', $fields ), $fields );
	// Fields may still be added until then.
	if ( did_action( 'wp_loaded' ) ) {
		$known[ $site ][ $post_type ] = $keys;
	}
	return $keys;
}

/** @param array<string,string> $keys */
function action_of( string $key, array $keys ): ?string {
	return $keys[ $key ] ?? apply_filters( 'easy_fields_translation_action', null, $key, $keys );
}

// A colleague may translate a post without the right to edit the original. Cron and WP-CLI have no user to ask.
function may_edit( int $post_id ): bool {
	return wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( 'edit_post', $post_id );
}

/**
 * Polylang asks which meta keys a new translation gets, and on each later write ($sync) which stay the same in every language.
 *
 * @param mixed $keys
 * @return mixed
 */
function polylang_keys( $keys, $sync = false, $from = 0, $to = 0 ) {
	$own = is_array( $keys ) ? post_keys( (string) get_post_type( (int) $from ) ) : array();
	if ( array() === $own ) {
		return $keys;
	}
	$keys = array_fill_keys( $keys, true );
	// Only keys the source holds: Polylang deletes the others in the translation, also where a value was never copied.
	$stored = array_fill_keys( (array) get_post_custom_keys( (int) $from ), true );
	// Who may not edit the original may not read its other values either.
	$open   = $sync || may_edit( (int) $from ) ? $own : post_keys( (string) get_post_type( (int) $from ), true );
	$write  = ! $sync || may_edit( (int) $to );
	$adding = $sync && doing_action( 'added_post_meta' );
	// Most sites have no field to keep in step, and this runs on every single write.
	foreach ( $sync && ! in_array( 'copy', $own, true ) ? $keys : $keys + $stored as $key => $yes ) {
		$action = action_of( (string) $key, $own );
		if ( null === $action ) {
			continue;
		}
		unset( $keys[ $key ] );
		// Polylang would add a second row beside one that is there; added_copy() updates that one.
		if ( $write && null !== action_of( (string) $key, $open ) && isset( $stored[ $key ] ) && ( $sync ? 'copy' === $action : 'ignore' !== $action ) && ! ( $adding && metadata_exists( 'post', (int) $to, (string) $key ) ) ) {
			$keys[ $key ] = true;
		}
	}
	return array_map( 'strval', array_keys( $keys ) );
}

/** @param mixed $value */
function added_copy( $meta_id, $post_id, $key, $value ): void {
	// Without a language yet, and while it is switched off, Polylang runs without its functions.
	if ( ! function_exists( 'pll_get_post_translations' ) || 'copy' !== action_of( (string) $key, post_keys( (string) get_post_type( (int) $post_id ) ) ) ) {
		return;
	}
	foreach ( pll_get_post_translations( (int) $post_id ) as $to ) {
		if ( (int) $to !== (int) $post_id && metadata_exists( 'post', (int) $to, (string) $key ) && may_edit( (int) $to ) ) {
			update_metadata( 'post', (int) $to, wp_slash( (string) $key ), wp_slash( $value ) );
		}
	}
}

/**
 * @param mixed $id
 * @return mixed
 */
function translated_id( $id, $type = 'post' ) {
	return is_int( $id ) && $id > 0 ? (int) apply_filters( 'wpml_object_id', $id, $type, true ) : $id; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's hook, Polylang answers it too.
}

/**
 * An address of this site becomes the one of the post's translation; every other address stays.
 *
 * @param mixed $url
 * @return mixed
 */
function translated_url( $url ) {
	static $known = array();
	if ( ! is_string( $url ) || is_admin() || 1 === preg_match( '/^(?:#|(?!https?:)[a-z][a-z0-9+.-]*:)/i', $url ) ) {
		return $url;
	}
	$language = get_current_blog_id() . ' ' . apply_filters( 'wpml_current_language', '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's hook, Polylang answers it too.
	return $known[ $language ][ $url ] ??= ( static function () use ( $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( null !== $host && wp_parse_url( home_url(), PHP_URL_HOST ) !== $host ) {
			return $url;
		}
		$id   = url_to_postid( $url );
		$type = $id > 0 ? get_post_type( $id ) : false;
		$to   = is_string( $type ) ? translated_id( $id, $type ) : 0;
		if ( 0 === $to || ! is_post_publicly_viewable( $to ) ) {
			return $url;
		}
		// By address, not by ID: Polylang already has url_to_postid() answer with the translation.
		$path = static fn( string $address ): string => trailingslashit( (string) wp_parse_url( $address, PHP_URL_PATH ) );
		$new  = (string) get_permalink( $to );
		$own  = $path( $new );
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		wp_parse_str( (string) wp_parse_url( $new, PHP_URL_QUERY ), $own_query );
		// What names a post or its language; the one of the original is not carried over.
		$names = $own_query + array( 'p' => 1, 'page_id' => 1, 'lang' => 1 );
		if ( '/' !== $own && str_starts_with( $path( $url ), $own ) && array_intersect_key( $query, $names ) === $own_query ) {
			return $url;
		}
		return add_query_arg( urlencode_deep( array_diff_key( $query, $names ) ), $new ) . strstr( $url, '#' );
	} )();
}

/** @return array<string,true> the options that hold a text of their own */
function text_options(): array {
	$out = array();
	foreach ( options_pages() as $slug => $page ) {
		foreach ( page_fields( (string) $slug ) as $name => $field ) {
			if ( 'translate' === action( $field ) ) {
				$out[ option_name( $page['post_id'], (string) $name ) ] = true;
			}
		}
	}
	return $out;
}

/**
 * The texts in a value, each through $turn: a text itself, or the address and title of a link.
 *
 * @param mixed                          $value
 * @param callable(string,string):string $turn text, name
 * @return mixed
 */
function texts( $value, string $name, callable $turn ) {
	if ( is_string( $value ) && '' !== trim( $value ) ) {
		return $turn( $value, $name );
	}
	if ( is_array( $value ) ) {
		foreach ( array( 'url', 'title' ) as $part ) {
			if ( is_string( $value[ $part ] ?? null ) ) {
				$value[ $part ] = texts( $value[ $part ], $name . '_' . $part, $turn );
			}
		}
	}
	return $value;
}

/**
 * @param mixed $value
 * @return mixed
 */
function translated_text( $value, string $name ) {
	// Forms and REST edit the original; a translation there would be saved over it.
	if ( is_admin() || wp_is_serving_rest_request() ) {
		return $value;
	}
	return texts( $value, $name, static fn( string $text, string $id ): string => (string) apply_filters( 'wpml_translate_single_string', $text, STRINGS, $id ) );
}

/** @param mixed $value */
function register_text( $value, string $name ): void {
	texts(
		$value,
		$name,
		static function ( string $text, string $id ): string {
			do_action( 'wpml_register_single_string', STRINGS, $id, $text ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's hook, Polylang answers it too.
			return $text;
		}
	);
}

/** @param mixed $value */
function saved_option( $option, $value ): void {
	static $known = null;
	$known ??= text_options();
	if ( isset( $known[ $option ] ) ) {
		register_text( $value, (string) $option );
	} else {
		do_action( 'easy_fields_translation_saved_option', (string) $option, $value );
	}
}

function option_hooks(): void {
	foreach ( array_keys( text_options() ) as $option ) {
		add_filter( 'option_' . $option, static fn( $value ) => translated_text( $value, (string) $option ) );
	}
	add_action( 'added_option', __NAMESPACE__ . '\\saved_option', 10, 2 );
	add_action( 'updated_option', static fn( $option, $old, $value ) => saved_option( $option, $value ), 10, 3 );
}

// Values saved before the translation plugin was there appear once its list of texts opens.
function register_stored(): void {
	if ( wp_doing_ajax() || ! ( current_user_can( 'manage_options' ) || current_user_can( 'wpml_manage_string_translation' ) ) ) {
		return;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only which screen opens
	$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
	if ( 'mlang_strings' !== $page && ! str_ends_with( $page, '/menu/string-translation.php' ) ) {
		return;
	}
	foreach ( array_unique( array_column( options_pages(), 'post_id' ) ) as $post_id ) {
		foreach ( array_keys( option_names( (string) $post_id ) ?? array() ) as $option ) {
			saved_option( $option, get_option( (string) $option ) );
		}
	}
	// Polylang adds its list only when a text was there as the request began.
	if ( function_exists( 'PLL' ) && class_exists( 'PLL_WPML_Compat' ) ) {
		add_filter( 'pll_get_strings', array( \PLL_WPML_Compat::instance(), 'get_strings' ) );
	}
}

/**
 * @param array<string,mixed> $field
 * @return array<string,mixed>|null the entry of an attribute that holds text, for WPML
 */
function block_key( string $name, array $field ): ?array {
	if ( 'translate' !== action( $field ) ) {
		return apply_filters( 'easy_fields_translation_block_key', null, $name, $field );
	}
	$key  = array(
		'value' => '',
		'attr'  => array( 'name' => $name ) + ( is_string( $field['label'] ?? null ) ? array( 'label' => $field['label'] ) : array() ),
	);
	$type = $field[ MARKER ]['component'] ?? '';
	if ( 'link' === $type && 'string' !== ( $field['type'] ?? '' ) ) {
		$key['key'] = array(
			array( 'value' => '', 'attr' => array( 'name' => 'title' ) ),
			array( 'value' => '', 'attr' => array( 'name' => 'url', 'type' => 'link' ) ),
		);
	} elseif ( in_array( $type, array( 'link', 'url' ), true ) ) {
		$key['attr']['type'] = 'link';
	}
	return apply_filters( 'easy_fields_translation_block_key', $key, $name, $field );
}

/** @return array<string,true> the blocks that name their fields under "easy_fields" */
function own_blocks( ?string $name = null ): array {
	static $names = array();
	if ( null !== $name ) {
		$names[ $name ] = true;
	}
	return $names;
}

/**
 * @param mixed $args
 * @return mixed
 */
function note_block( $args, $name = '' ) {
	if ( is_array( $args ) && array_key_exists( FIELDS_KEY, $args ) ) {
		own_blocks( (string) $name );
	}
	return $args;
}

/** @return array<string,list<array<string,mixed>>> block name => its attributes with text */
function block_keys(): array {
	$out = array();
	foreach ( array_keys( own_blocks() + recorded() + extended_blocks() ) as $name ) {
		$type  = \WP_Block_Type_Registry::get_instance()->get_registered( (string) $name );
		$added = extended_blocks()[ $name ]['added'] ?? null;
		$keys  = array();
		foreach ( null === $type ? array() : (array) $type->attributes as $key => $field ) {
			if ( is_array( $field ) && ! in_array( $key, \UnleashWP\Fields\validate\CORE_ATTRIBUTES, true ) && ( null === $added || in_array( (string) $key, $added, true ) ) ) {
				$keys[] = block_key( (string) $key, $field );
			}
		}
		$keys = array_values( array_filter( $keys ) );
		if ( array() !== $keys ) {
			$out[ (string) $name ] = $keys;
		}
	}
	return $out;
}

/** @return array<string,string> meta key => action, for the fields of every post type */
function meta_keys(): array {
	$out = array();
	foreach ( array_keys( post_groups() ) as $post_type ) {
		$out = joined( $out, post_keys( (string) $post_type ) );
	}
	return $out;
}

/**
 * The entries a wpml-config.xml would hold. What the site's own file says about a key or a block stays.
 *
 * @param mixed $config
 * @return mixed
 */
function wpml_config( $config ) {
	if ( ! is_array( $config ) ) {
		return $config;
	}
	$root  = (array) ( $config['wpml-config'] ?? array() );
	$metas = listed( $root['custom-fields']['custom-field'] ?? array() );
	$known = array_column( $metas, 'value' );
	foreach ( (array) apply_filters( 'easy_fields_translation_stored_keys', meta_keys() ) as $key => $action ) {
		if ( ! in_array( (string) $key, $known, true ) ) {
			$metas[] = array( 'value' => (string) $key, 'attr' => array( 'action' => $action ) );
		}
	}
	$blocks = listed( $root['gutenberg-blocks']['gutenberg-block'] ?? array() );
	$places = array();
	foreach ( $blocks as $i => $block ) {
		$places[ $block['attr']['type'] ?? '' ] = $i;
	}
	foreach ( block_keys() as $name => $keys ) {
		if ( ! isset( $places[ $name ] ) ) {
			$blocks[] = array( 'value' => '', 'attr' => array( 'type' => $name, 'translate' => '1' ), 'key' => $keys );
			continue;
		}
		$there = listed( $blocks[ $places[ $name ] ]['key'] ?? array() );
		$names = array_column( array_column( $there, 'attr' ), 'name' );
		$blocks[ $places[ $name ] ]['key'] = array_merge( $there, array_values( array_filter( $keys, static fn( array $key ): bool => ! in_array( $key['attr']['name'], $names, true ) ) ) );
	}
	if ( array() !== $metas ) {
		$root['custom-fields'] = array( 'custom-field' => $metas );
	}
	if ( array() !== $blocks ) {
		$root['gutenberg-blocks'] = array( 'gutenberg-block' => $blocks );
	}
	$config['wpml-config'] = $root;
	return $config;
}

/**
 * XML with one entry reads as that entry, with more as a list.
 *
 * @param mixed $entries
 * @return list<array<string,mixed>>
 */
function listed( $entries ): array {
	return is_array( $entries ) && array() !== $entries ? ( array_is_list( $entries ) ? $entries : array( $entries ) ) : array();
}

// WPML reads its configuration on a few screens only; a new field must reach it before the next translation.
function wpml_refresh(): void {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's hook.
	if ( wp_doing_ajax() || ! current_user_can( 'edit_posts' ) || ! is_callable( array( 'WPML_Config', 'load_config_run' ) ) || ! apply_filters( 'wpml_default_language', null ) ) {
		return;
	}
	// Labels are in the language of the user, so they are no change.
	$now = md5( (string) preg_replace( '/"label":"(?:[^"\\\\]|\\\\.)*"/', '', (string) wp_json_encode( block_keys() ) ) . wp_json_encode( meta_keys() ) );
	if ( get_option( SEEN_OPTION ) !== $now ) {
		update_option( SEEN_OPTION, $now, false );
		\WPML_Config::load_config_run();
	}
}

add_filter( 'easy_fields_object_id', __NAMESPACE__ . '\\translated_id', 10, 2 );
add_filter( 'easy_fields_link_url', __NAMESPACE__ . '\\translated_url' );
add_action( 'wp_loaded', __NAMESPACE__ . '\\option_hooks', 11 );
add_action( 'admin_init', __NAMESPACE__ . '\\register_stored' );
if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
	add_filter( 'register_block_type_args', __NAMESPACE__ . '\\note_block', 1, 2 );
	add_filter( 'wpml_config_array', __NAMESPACE__ . '\\wpml_config' );
	add_action( 'admin_init', __NAMESPACE__ . '\\wpml_refresh', 20 );
} else {
	add_filter( 'pll_copy_post_metas', __NAMESPACE__ . '\\polylang_keys', 10, 4 );
	add_action( 'added_post_meta', __NAMESPACE__ . '\\added_copy', 11, 4 );
}
do_action( 'easy_fields_multilingual' );
