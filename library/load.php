<?php
// The chosen copy. Only UnleashWP_Fields_Versions requires this file, once, for the newest copy present.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function version(): string {
	static $version = null;
	return $version ??= (string) require __DIR__ . '/version.php';
}

require_once __DIR__ . '/validate.php';
require_once __DIR__ . '/core-adapter.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/lists.php';
require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/field-format.php';
require_once __DIR__ . '/inner-blocks.php';
require_once __DIR__ . '/blocks.php';
require_once __DIR__ . '/folders.php';
require_once __DIR__ . '/conditions.php';
require_once __DIR__ . '/values.php';
require_once __DIR__ . '/post-fields.php';
require_once __DIR__ . '/value-check.php';
require_once __DIR__ . '/stored.php';
require_once __DIR__ . '/options.php';
require_once __DIR__ . '/template-tags.php';
require_once __DIR__ . '/scaffold.php';
require_once __DIR__ . '/content-check.php';
require_once __DIR__ . '/render-check.php';
require_once __DIR__ . '/samples.php';
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/cli.php';
}

/** @param array<string,string> $roots */
function url_under( string $dir, array $roots ): ?string {
	$dir  = rtrim( str_replace( '\\', '/', $dir ), '/' );
	$best = null;
	foreach ( $roots as $root => $url ) {
		$root = rtrim( str_replace( '\\', '/', (string) $root ), '/' );
		if ( '' === $root || ( $dir !== $root && ! str_starts_with( $dir, $root . '/' ) ) ) {
			continue;
		}
		if ( null === $best || strlen( $root ) > strlen( $best[0] ) ) {
			$best = array( $root, rtrim( (string) $url, '/' ) . substr( $dir, strlen( $root ) ) );
		}
	}
	return null === $best ? null : $best[1];
}

// plugins_url() alone cannot shorten a theme's path.
function base_url( string $path = '' ): string {
	$roots = array();
	if ( function_exists( 'get_theme_root' ) && function_exists( 'get_theme_root_uri' ) ) {
		$roots[ get_theme_root() ] = get_theme_root_uri();
	}
	if ( defined( 'WP_CONTENT_DIR' ) && function_exists( 'content_url' ) ) {
		$roots[ WP_CONTENT_DIR ] = content_url();
	}
	$plugins = array_filter( array( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '', defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '' ) );
	$here    = str_replace( '\\', '/', __DIR__ );
	foreach ( $plugins as $root ) {
		if ( null !== url_under( $here, array( $root => '' ) ) ) {
			return plugins_url( $path, __FILE__ );
		}
	}
	$url = url_under( $here, $roots );
	if ( null === $url ) {
		return plugins_url( $path, __FILE__ );
	}
	return '' === $path ? $url : $url . '/' . ltrim( $path, '/' );
}

hook();
blocks_hooks();

if ( function_exists( 'do_action' ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- shared across UnleashWP plugins
	do_action( 'unleashwp_fields_loaded', version() );
}
