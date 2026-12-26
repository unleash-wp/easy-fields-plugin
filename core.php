<?php
/**
 * The plugin's code, loaded once by whichever plugin file includes it first.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EASY_FIELDS_VERSION', '1.1.0' );

// Another plugin's newer copy may be the one that loads.
require_once __DIR__ . '/library/bootstrap.php';

function easy_fields_asset( string $script ): array {
	$file  = substr( $script, 0, -3 ) . '.asset.php';
	if ( ! is_readable( $file ) ) {
		// Without it the script loads without its dependencies.
		if ( function_exists( '_doing_it_wrong' ) ) {
			/* translators: %s: file name of the script's dependency list */
			$text = sprintf( __( 'Easy Fields: %s is missing; run npm run build.', 'easy-fields' ), basename( $file ) );
			_doing_it_wrong( __FUNCTION__, esc_html( $text ), '0.1.1' );
		}
		$asset = array();
	} else {
		$asset = require $file;
	}
	return array(
		'dependencies' => (array) ( $asset['dependencies'] ?? array() ),
		'version'      => (string) ( $asset['version'] ?? EASY_FIELDS_VERSION ),
	);
}

require_once __DIR__ . '/fields/link/link.php';
require_once __DIR__ . '/fields/link/template-tags.php';
require_once __DIR__ . '/fields/color/color.php';
require_once __DIR__ . '/fields/media/media.php';
require_once __DIR__ . '/fields/textarea/textarea.php';
require_once __DIR__ . '/fields/choice/choice.php';
require_once __DIR__ . '/fields/date/date.php';
require_once __DIR__ . '/fields/time/time.php';
require_once __DIR__ . '/fields/wysiwyg/wysiwyg.php';
require_once __DIR__ . '/fields/contact/contact.php';
require_once __DIR__ . '/fields/oembed/oembed.php';
require_once __DIR__ . '/fields/oembed/template-tags.php';
require_once __DIR__ . '/screen/store.php';
require_once __DIR__ . '/screen/number.php';

// A visitor's page never needs the abilities. Core opens the categories first, before any ability; WP-CLI renders through them.
function easy_fields_load_abilities(): void {
	require_once __DIR__ . '/fields/abilities/abilities.php';
	require_once __DIR__ . '/screen/abilities.php';
}
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	easy_fields_load_abilities();
} else {
	add_action( 'wp_abilities_api_categories_init', 'easy_fields_load_abilities', 0 );
}

// Timber themes only: the Twig file loads when Timber builds its environment, else never.
function easy_fields_twig( $twig ) {
	require_once __DIR__ . '/integrations/twig.php';
	return easy_fields_twig_register( $twig );
}
// First, so a theme's catch-all function callback comes after ours; a function it registers beats both.
add_filter( 'timber/twig', 'easy_fields_twig', PHP_INT_MIN );

// Sites with WPML or Polylang only; both name themselves while they load.
function easy_fields_multilingual(): void {
	if ( ( defined( 'ICL_SITEPRESS_VERSION' ) || defined( 'POLYLANG_VERSION' ) ) && function_exists( 'UnleashWP\\Fields\\options_pages' ) ) {
		require_once __DIR__ . '/integrations/multilingual.php';
	}
}
add_action( 'plugins_loaded', 'easy_fields_multilingual' );

// The WordPress importer fires this before its first post; without an import the file never loads.
function easy_fields_importer(): void {
	require_once __DIR__ . '/integrations/importer.php';
	EasyFields\Importer\hooks();
}
add_action( 'import_start', 'easy_fields_importer' );

function easy_fields_library_texts(): array {
	return array(
		'settings' => __( 'Settings', 'easy-fields' ),
		/* translators: %s: field type name */
		'lockedType' => __( 'No active plugin adds the field type "%s", so only the plain value is shown. Activate the plugin it comes from.', 'easy-fields' ),
		'done'     => __( 'Done', 'easy-fields' ),
		'search'   => __( 'Search', 'easy-fields' ),
		'loadMore' => __( 'Load more', 'easy-fields' ),
		'loading'  => __( 'Loading…', 'easy-fields' ),
		/* translators: %s: the names of the required fields that are empty */
		'requiredNotice' => __( 'Saving is paused. Fill in the required fields: %s.', 'easy-fields' ),
		/* translators: %s: the names of the hidden fields that were not saved */
		'skippedNotice'  => __( 'Saved, except for hidden fields whose value is not valid: %s. Show them to correct the value.', 'easy-fields' ),
		/* translators: %s: the names of the fields a restored revision does not change */
		'heldNotice'     => __( 'Restoring this revision keeps the current value of: %s. Its own value is not valid now.', 'easy-fields' ),
	);
}

// The library has no texts of its own. The plugin hands it translated ones.
function easy_fields_editor_texts(): void {
	if ( ! wp_script_is( 'unleashwp-fields', 'enqueued' ) ) {
		return;
	}
	$texts = array(
		'locked'     => __( 'This field is not available on this site.', 'easy-fields' ),
		/* translators: %s: the names of the fields that are not shown */
		'keyClash'   => __( 'Rename %s so Easy Fields can show it here: another field already stores values under this name.', 'easy-fields' ),
		'editFields' => __( 'Edit fields', 'easy-fields' ),
		'edit'       => __( 'Edit', 'easy-fields' ),
		'emptyBlock' => __( 'Fill in the fields to show this block.', 'easy-fields' ),
		'liveHint'   => __( 'Escape discards the change.', 'easy-fields' ),
	) + easy_fields_library_texts();
	wp_add_inline_script( 'unleashwp-fields', 'window.unleashwp = window.unleashwp || {}; window.unleashwp.texts = ' . wp_json_encode( $texts, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
}
add_action( 'enqueue_block_editor_assets', 'easy_fields_editor_texts', 101 );

/** The library's styles for the field scripts that use its parts, only where one of them loads. */
function easy_fields_ui_style(): void {
	foreach ( array( \EasyFields\Link\SCRIPT, \EasyFields\Media\SCRIPT, \EasyFields\Oembed\SCRIPT ) as $script ) {
		if ( wp_script_is( $script, 'enqueued' ) ) {
			wp_enqueue_style( 'unleashwp-fields-ui' );
			return;
		}
	}
}
add_action( 'enqueue_block_editor_assets', 'easy_fields_ui_style', 101 );

function easy_fields_options_texts(): void {
	if ( ! wp_script_is( 'unleashwp-fields-options', 'enqueued' ) ) {
		return;
	}
	$texts = array(
		'locked'             => __( 'This field is not available on this site.', 'easy-fields' ),
		'optionsSave'        => __( 'Save Changes', 'easy-fields' ),
		'optionsSaved'       => __( 'Settings saved.', 'easy-fields' ),
		'optionsUnsaved'     => __( 'You have unsaved changes.', 'easy-fields' ),
		'optionsDismiss'     => __( 'Dismiss this notice.', 'easy-fields' ),
		'optionsSaveFailed'  => __( 'Your changes were not saved. Check the fields and try again.', 'easy-fields' ),
		/* translators: %s: the field's label */
		'optionsFieldFailed' => __( 'Your changes were not saved: "%s" does not hold a valid value. Correct it and save again.', 'easy-fields' ),
		/* translators: %s: the field's label */
		'optionsFieldTaken'  => __( 'Your changes were not saved: WordPress or another plugin already keeps a value where "%s" would be stored.', 'easy-fields' ),
		'optionsLocked'      => __( 'WordPress or another plugin manages this value, so there is nothing for you to do here.', 'easy-fields' ),
		'optionsForeign'     => __( 'This option was stored without Easy Fields and may belong to another plugin, so it stays as it is. If it is yours, note its value, delete it and store the value with easy_fields_update_option(). If not, give this field another name.', 'easy-fields' ),
		'optionsUnread'      => __( 'This value could not be loaded from the database. Reload the page to try again.', 'easy-fields' ),
		'optionsNoAnswer'    => __( 'Your changes were not saved because of a database error. Save again.', 'easy-fields' ),
		/* translators: %s: the field's label */
		'optionsNotStored'   => __( '"%s" could not be stored. Save again.', 'easy-fields' ),
		/* translators: 1: the field's label, 2: the names of the fields saved before it */
		'optionsPartStored'  => __( '"%1$s" could not be stored. These fields were saved: %2$s. Save again.', 'easy-fields' ),
		'optionsInvalid'     => __( 'This value is not valid.', 'easy-fields' ),
		/* translators: %s: the names of the required fields that are empty */
		'optionsRequired'    => __( 'Your changes were not saved. Fill in the required fields: %s.', 'easy-fields' ),
		'optionsLoadFailed'  => __( 'The settings could not be loaded. Reload the page to try again.', 'easy-fields' ),
	) + easy_fields_library_texts();
	wp_add_inline_script( 'unleashwp-fields-options', 'window.unleashwp = window.unleashwp || {}; window.unleashwp.texts = Object.assign( window.unleashwp.texts || {}, ' . wp_json_encode( $texts, JSON_HEX_TAG | JSON_HEX_AMP ) . ' );', 'before' );
}
add_action( 'admin_enqueue_scripts', 'easy_fields_options_texts', 11 );

// The library's scripts use the plugin's text domain.
function easy_fields_library_translations(): void {
	foreach ( array( 'unleashwp-fields', 'unleashwp-fields-ui', 'unleashwp-fields-options' ) as $handle ) {
		if ( wp_script_is( $handle, 'registered' ) ) {
			wp_set_script_translations( $handle, 'easy-fields', dirname( EASY_FIELDS_FILE ) . '/languages' );
		}
	}
}
add_action( 'enqueue_block_editor_assets', 'easy_fields_library_translations', 101 );
add_action( 'admin_enqueue_scripts', 'easy_fields_library_translations', 101 );

// Bundled until wordpress.org serves a language pack: core finds none in WP_LANG_DIR, so it reads languages/.
function easy_fields_lang_dir( $path, $domain ) {
	return false === $path && 'easy-fields' === $domain ? dirname( EASY_FIELDS_FILE ) . '/languages/' : $path;
}
add_filter( 'lang_dir_for_domain', 'easy_fields_lang_dir', 10, 2 );

// Core reads the JSON in languages/ before WP_LANG_DIR, so a pack from wordpress.org must win there too.
function easy_fields_script_pack( $file, $handle, $domain ) {
	if ( 'easy-fields' !== $domain || ! is_string( $file ) || ! str_starts_with( $file, dirname( EASY_FIELDS_FILE ) . '/languages/' ) ) {
		return $file;
	}
	$pack = WP_LANG_DIR . '/plugins/' . basename( $file );
	return is_readable( $pack ) ? $pack : $file;
}
add_filter( 'load_script_translation_file', 'easy_fields_script_pack', 9, 3 );

// Only de_DE ships. A de_AT, de_CH or formal site reads it instead of falling back to English.
function easy_fields_german_fallback( $file, $handle_or_domain, $domain = '' ) {
	$domain = '' === $domain ? $handle_or_domain : $domain;
	if ( 'easy-fields' !== $domain || ! is_string( $file ) || is_readable( $file ) ) {
		return $file;
	}
	$german = preg_replace( '/(\/easy-fields-)de_[A-Za-z_]+((?:-[0-9a-f]{32}\.json|\.mo)$)/', '$1de_DE$2', $file );
	return is_string( $german ) && $german !== $file && is_readable( $german ) ? $german : $file;
}
add_filter( 'load_textdomain_mofile', 'easy_fields_german_fallback', 10, 2 );
add_filter( 'load_script_translation_file', 'easy_fields_german_fallback', 10, 3 );

