<?php
// Blocks and post fields from folders: blocks/<slug>/block.php and fields/<post-type>/<field>/field.php.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const BLOCK_FOLDERS_FILTER = 'easy_fields_block_folders';
const FIELD_FOLDERS_FILTER = 'easy_fields_field_folders';

const FOLDERS_OPTION = 'easy_fields_folders';

const FOLDERS_OLDER = 'easy_fields_folders_older';

// A filter may differ between the front end, admin and REST.
const FOLDERS_KEEP = 4;

// Seconds a current set stays before an older one in use may take its place.
const FOLDERS_TURN = 3600;

// In block.php: true, or the version of its render.php a theme's copy is checked against.
const THEME_RENDER_KEY = 'theme_render';

const FOLDERS_GROUP = 'folders';

// A definition is far smaller; a larger file is not read.
const FOLDER_FILE_MAX = 262144;

// Folders under fields/ that are no post type's, such as fields/<kind>/<taxonomy>/: a plugin that reads them names them here.
const OBJECT_FOLDERS_FILTER = 'easy_fields_object_folders';

/** @return list<string> */
function object_folders(): array {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, easy_fields_object_folders
	return function_exists( 'apply_filters' ) ? array_values( array_filter( (array) apply_filters( OBJECT_FOLDERS_FILTER, array() ), 'is_string' ) ) : array();
}

/** @return array{blocks:array<string,string>,fields:list<string>} block folder => block namespace, field folders */
function folder_roots(): array {
	// Another plugin that ships this library must not run a theme's files: only Easy Fields itself reads folders.
	if ( ! defined( 'EASY_FIELDS_VERSION' ) ) {
		return array(
			'blocks' => array(),
			'fields' => array(),
			'child'  => array(),
		);
	}
	$themes = array();
	if ( function_exists( 'get_stylesheet_directory' ) && function_exists( 'get_template_directory' ) ) {
		$themes = array_values( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) );
	}
	// A child that overrides a block keeps the block's name.
	$theme  = function_exists( 'get_template' ) ? block_namespace( get_template() ) : 'theme';
	$blocks = array();
	$fields = array();
	foreach ( $themes as $dir ) {
		$blocks[ $dir . '/blocks' ] = $theme;
		$fields[]                   = $dir . '/fields';
	}
	// A child folder without block.php takes the parent's and replaces only the files it has.
	$child = 2 === count( $themes ) ? array( $themes[0] . '/blocks' => $themes[1] . '/blocks' ) : array();
	$hooked = function_exists( 'apply_filters' );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, easy_fields_block_folders
	foreach ( $hooked ? (array) apply_filters( BLOCK_FOLDERS_FILTER, array() ) : array() as $dir ) {
		$dir = is_string( $dir ) ? rtrim( $dir, '/\\' ) : '';
		if ( '' !== $dir && ! isset( $blocks[ $dir ] ) ) {
			$blocks[ $dir ] = block_namespace( plugin_slug( $dir ) );
		}
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, easy_fields_field_folders
	foreach ( $hooked ? (array) apply_filters( FIELD_FOLDERS_FILTER, array() ) : array() as $dir ) {
		$dir = is_string( $dir ) ? rtrim( $dir, '/\\' ) : '';
		if ( '' !== $dir && ! in_array( $dir, $fields, true ) ) {
			$fields[] = $dir;
		}
	}
	return array(
		'blocks' => $blocks,
		'fields' => $fields,
		'child'  => $child,
	);
}

function plugin_slug( string $dir ): string {
	$plugins = defined( 'WP_PLUGIN_DIR' ) ? rtrim( str_replace( '\\', '/', WP_PLUGIN_DIR ), '/' ) . '/' : '';
	$dir     = str_replace( '\\', '/', $dir );
	if ( '' !== $plugins && str_starts_with( $dir, $plugins ) ) {
		return explode( '/', substr( $dir, strlen( $plugins ) ) )[0];
	}
	return basename( dirname( $dir ) );
}

function block_namespace( string $name ): string {
	$name = trim( (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( $name ) ), '-' );
	return '' === $name ? 'theme' : $name;
}

function short_path( string $path ): string {
	$path = str_replace( '\\', '/', $path );
	// A path given on the command line arrives resolved.
	foreach ( defined( 'WP_CONTENT_DIR' ) ? array( WP_CONTENT_DIR, (string) realpath( WP_CONTENT_DIR ) ) : array() as $content ) {
		$content = rtrim( str_replace( '\\', '/', $content ), '/' ) . '/';
		if ( '/' !== $content && str_starts_with( $path, $content ) ) {
			return substr( $path, strlen( $content ) );
		}
	}
	return basename( dirname( $path ) ) . '/' . basename( $path );
}

/** @param array{path:string,code:string,message:string,hint:string} $problem */
function report_folder( array $problem ): void {
	if ( ! function_exists( '_doing_it_wrong' ) ) {
		return;
	}
	try {
		_doing_it_wrong( esc_html( BLOCK_FOLDERS_FILTER ), esc_html( 'Easy Fields: ' . validate\text( $problem ) . '.' ), '' );
	} catch ( \Throwable $error ) {
		return;
	}
}

function folder_problem( string $code, string $file, string $name = '', string $key = '' ): array {
	$short = short_path( $file );
	return match ( $code ) {
		'folder_file_threw' => validate\problem( '', $code, $short . ' threw', 'fix the error in the file' ),
		'folder_file_unreadable' => validate\problem( '', $code, $short . ' cannot be read; it is not run', 'let the web server read the file' ),
		'folder_file_printed' => validate\problem( '', $code, $short . ' prints text or a PHP warning, which is thrown away' . ( '' === $name ? '' : ': ' . $name ), 'fix the warning, and only return the array; markup belongs in render.php' ),
		'folder_foreign_file' => validate\problem( '', $code, $short . ( filesize( $file ) > FOLDER_FILE_MAX ? ' is larger than 256 KB; it is not read' : ' is no Easy Fields definition; it is not run' ), 'end the file with return array( ... );, or leave it if other code uses it' ),
		'folder_bad_name'   => validate\problem( 'name', $code, $short . ': "' . $name . '" is no block name', 'use "namespace/slug" in lowercase' ),
		'folder_name_taken' => validate\problem( 'name', $code, $short . ': the block "' . $name . '" is registered already; this folder is skipped', 'give the block another "name" in its block.php' ),
		'folder_bad_asset'  => validate\problem( $key, $code, $short . ': ' . $key . ' "' . $name . '" is no file inside the block folder; it is not loaded', 'use "file:./name.css" for a file next to block.php, or the handle of a registered asset' ),
		default             => 'field.php' === basename( $file )
			? validate\problem( '', 'folder_bad_return', $short . ' must return an array', 'end the file with return array( "type" => "string", "label" => "Title" );' )
			: validate\problem( '', 'folder_bad_return', $short . ' must return an array of block arguments', 'end the file with return array( "easy_fields" => array( ... ) );' ),
	};
}

function missing_problem( string $text ): array {
	return validate\problem( '', 'folder_missing_file', $text, 'add the file, or remove the folder' );
}

function folders_key( array $roots ): string {
	$versions = array( version() );
	if ( function_exists( 'wp_get_theme' ) ) {
		$theme      = wp_get_theme();
		$versions[] = (string) $theme->get( 'Version' );
		$parent     = $theme->parent();
		$versions[] = $parent ? (string) $parent->get( 'Version' ) : '';
	}
	return md5( (string) json_encode( array( $versions, $roots, object_folders(), function_exists( 'token_get_all' ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- a cache key only.
}

// A folder's mtime changes when a folder inside is added or removed.
function folder_time( string $dir ): int {
	return is_dir( $dir ) ? (int) filemtime( $dir ) : 0;
}

// What the list was made from: a folder's time, a file's time and size and whether it can be read, which changes neither.
function path_stamp( string $path ): int|string {
	return is_file( $path ) ? filemtime( $path ) . ':' . filesize( $path ) . ( is_readable( $path ) ? '' : ':unreadable' ) : folder_time( $path );
}

/**
 * @param array<string,?string>|null $set what the list says of its files
 * @return ?string as not_a_definition()
 */
function skip_code( string $file, ?array $set = null ): ?string {
	static $codes = array();
	if ( null !== $set ) {
		$codes = $set;
		return null;
	}
	return array_key_exists( $file, $codes ) ? $codes[ $file ] : not_a_definition( $file );
}

/** @return array{blocks:list<array{file:string,render:string|null,namespace:string,slug:string}>,fields:list<array{file:string,post_type:string,key:string}>,problems:list<string>} */
function found_folders( bool $reset = false ): array {
	static $memo = array();
	if ( $reset ) {
		$memo = array();
		skip_code( '', array() );
		return array();
	}
	$roots = folder_roots();
	$times = array();
	if ( array() === $roots['blocks'] && array() === $roots['fields'] ) {
		return scan_folders( $roots, $times );
	}
	$key = folders_key( $roots );
	if ( isset( $memo[ $key ] ) ) {
		return $memo[ $key ];
	}
	$store  = folder_sets( FOLDERS_OPTION );
	$older  = null;
	$cached = $store[ $key ] ?? null;
	if ( ! is_array( $cached ) ) {
		$older  = folder_sets( FOLDERS_OLDER );
		$cached = $older[ $key ] ?? null;
	}
	if ( is_array( $cached ) && is_array( $cached['times'] ?? null ) && is_array( $cached['found'] ?? null ) ) {
		$fresh = true;
		foreach ( $cached['times'] as $dir => $time ) {
			if ( path_stamp( (string) $dir ) !== $time ) {
				$fresh = false;
				break;
			}
		}
		if ( $fresh && found_inside( $cached['found'], $roots ) ) {
			// Taken from the older sets, which cost a query. It becomes the current one, but at most once an hour: a filter
			// that differs between the front end and REST must not write on every request.
			$current = array_values( $store )[0] ?? null;
			if ( null !== $older && ( null === $current || (int) ( $current['at'] ?? 0 ) < time() - FOLDERS_TURN || (int) ( $current['at'] ?? 0 ) > time() ) ) {
				keep_folder_set( $key, $cached, $store, (array) $older );
			}
			skip_code( '', $cached['found']['codes'] ?? array() );
			return $memo[ $key ] = $cached['found'];
		}
	}
	$now   = time();
	$found = scan_folders( $roots, $times );
	// Times count in seconds: a folder changed in the second of the scan may change again in it, so it is read once more.
	// A minute allows for a file server whose clock is ahead; a time further ahead is kept as it is.
	$times = array_map( static fn( int|string $time ): int|string => (int) $time >= $now && (int) $time <= $now + 60 ? -1 : $time, $times );
	keep_folder_set(
		$key,
		array(
			'times' => $times,
			'found' => $found,
		),
		$store,
		$older ?? folder_sets( FOLDERS_OLDER )
	);
	skip_code( '', $found['codes'] );
	return $memo[ $key ] = $found;
}

/**
 * @param array<string,mixed>               $set
 * @param array<string,array<string,mixed>> $store
 * @param array<string,array<string,mixed>> $older
 */
function keep_folder_set( string $key, array $set, array $store, array $older ): void {
	foreach ( $store as $other => $kept ) {
		unset( $older[ $other ] );
		$older[ $other ] = $kept;
	}
	unset( $older[ $key ] );
	$older = array_slice( $older, -( FOLDERS_KEEP - 1 ), null, true );
	$set['at'] = time();
	if ( function_exists( 'update_option' ) ) {
		update_option( FOLDERS_OPTION, array( $key => $set ), true );
		update_option( FOLDERS_OLDER, $older, false );
	}
}

/** @return array<string,array<string,mixed>> */
function folder_sets( string $option ): array {
	$store = function_exists( 'get_option' ) ? get_option( $option ) : false;
	return array_filter( is_array( $store ) ? $store : array(), static fn( $set ) => is_array( $set ) && isset( $set['times'], $set['found'] ) );
}

/**
 * @param array{blocks:array<string,string>,fields:list<string>} $roots
 * @param array<string,int|string>                              $times every folder and file read, with its stamp
 */
function scan_folders( array $roots, array &$times ): array {
	$found = array(
		'blocks'          => array(),
		'fields'          => array(),
		'groups'          => array(),
		'problems'        => array(),
		'fields_problems' => array(),
		// Named by the check only: another plugin's folders are no mistake.
		'foreign'         => array(),
		// file => why it does not run, null for a definition.
		'codes'           => array(),
	);
	$judge = static function ( string $file ) use ( &$found, &$times ): ?string {
		$times[ $file ] ??= path_stamp( $file );
		if ( array_key_exists( $file, $found['codes'] ) ) {
			return $found['codes'][ $file ];
		}
		$code = not_a_definition( $file );
		// Only what was read is kept; a list made without the tokenizer has a key of its own.
		if ( 'folder_file_unreadable' !== $code ) {
			$found['codes'][ $file ] = $code;
		}
		return $code;
	};
	$seen  = array();
	foreach ( $roots['blocks'] as $root => $namespace ) {
		$times[ $root ] = folder_time( $root );
		$parent         = $roots['child'][ $root ] ?? null;
		foreach ( listed( $root ) as $folder ) {
			$times[ $folder ] = folder_time( $folder );
			$slug             = basename( $folder );
			if ( ! is_file( $folder . '/block.php' ) ) {
				$entry = null === $parent ? null : child_override( $folder, $parent . '/' . $slug, $namespace, $slug );
				if ( null === $entry && holds_theme_renders( $folder ) ) {
					continue;
				}
				if ( null === $entry ) {
					$found[ foreign_folder( $folder ) ? 'foreign' : 'problems' ][] = short_path( $folder ) . ' has no block.php; shared CSS belongs in the theme\'s assets';
					continue;
				}
				$times[ $parent . '/' . $slug ] = folder_time( $parent . '/' . $slug );
				if ( is_file( $folder . '/render.php' ) && $entry['render'] !== $folder . '/render.php' ) {
					$found['problems'][] = short_path( $folder . '/render.php' ) . ' leads out of its folder; the parent theme\'s render.php is used';
				}
			} else {
				$entry = array(
					'file'      => $folder . '/block.php',
					'render'    => is_file( $folder . '/render.php' ) ? $folder . '/render.php' : null,
					'namespace' => $namespace,
					'slug'      => $slug,
				);
			}
			if ( isset( $seen[ $namespace . '/' . $slug ] ) ) {
				continue;
			}
			// What is no definition is kept to be said, and hides no parent's block of the same name.
			if ( null === $judge( $entry['file'] ) ) {
				$seen[ $namespace . '/' . $slug ] = true;
			}
			$found['blocks'][] = $entry;
		}
	}
	$seen  = array();
	$apart = object_folders();
	foreach ( $roots['fields'] as $root ) {
		$times[ $root ] = folder_time( $root );
		foreach ( listed( $root ) as $type_dir ) {
			$times[ $type_dir ] = folder_time( $type_dir );
			$post_type          = basename( $type_dir );
			if ( in_array( $post_type, $apart, true ) ) {
				// Read by the plugin that named the folder, with a level more for a taxonomy; judged here, for the cache.
				foreach ( array_merge( array( $type_dir ), listed( $type_dir ) ) as $dir ) {
					foreach ( array_merge( array( $dir ), listed( $dir ) ) as $folder ) {
						$times[ $folder ] = folder_time( $folder );
						array_map( $judge, array_filter( array( $folder . '/field.php', $folder . '/group.php' ), 'is_file' ) );
					}
				}
				continue;
			}
			if ( ! isset( $found['groups'][ $post_type ] ) && is_file( $type_dir . '/group.php' ) && ! in_array( $judge( $type_dir . '/group.php' ), array( 'folder_foreign_file', 'folder_bad_return' ), true ) ) {
				$found['groups'][ $post_type ] = $type_dir . '/group.php';
			}
			foreach ( listed( $type_dir ) as $folder ) {
				$key              = basename( $folder );
				$times[ $folder ] = folder_time( $folder );
				if ( ! is_file( $folder . '/field.php' ) ) {
					$found[ foreign_folder( $folder ) ? 'foreign' : 'fields_problems' ][] = short_path( $folder ) . ' has no field.php';
					continue;
				}
				if ( isset( $seen[ $post_type . '/' . $key ] ) ) {
					continue;
				}
				if ( null === $judge( $folder . '/field.php' ) ) {
					$seen[ $post_type . '/' . $key ] = true;
				}
				$found['fields'][] = array(
					'file'      => $folder . '/field.php',
					'post_type' => $post_type,
					'key'       => $key,
				);
			}
		}
	}
	return $found;
}

// Holds a block.json or PHP we never read, such as hero/hero.php; render.php alone is ours, its block.php missing.
function foreign_folder( string $folder ): bool {
	$names = scandir( $folder );
	return array() !== preg_grep( '/^(?!render\.php$)(?:block\.json|.+\.php)$/D', is_array( $names ) ? $names : array() );
}

/**
 * A child theme's block folder without block.php over the parent's folder of the same slug: the parent's block.php,
 * the child's render.php when it has one, and its folder for assets. Null when the parent has no such block.
 *
 * @return array{file:string,render:string|null,namespace:string,slug:string,override:string}|null
 */
function child_override( string $folder, string $parent, string $namespace, string $slug ): ?array {
	if ( ! is_file( $parent . '/block.php' ) ) {
		return null;
	}
	$render = child_file( $folder, 'render.php' ) ?? ( is_file( $parent . '/render.php' ) ? $parent . '/render.php' : null );
	return array(
		'file'      => $parent . '/block.php',
		'render'    => $render,
		'namespace' => $namespace,
		'slug'      => $slug,
		'override'  => $folder,
	);
}

/**
 * A block of a plugin says with "theme_render" that the theme may bring its render.php and assets, from
 * blocks/<namespace>/<slug>/ of the child theme, then of the parent. Asked only for such a block, so nothing is cached.
 *
 * @param array<string,mixed> $args of its block.php
 * @return string|null the theme's folder for it
 */
function theme_render_folder( array $args, string $name ): ?string {
	$may = $args[ THEME_RENDER_KEY ] ?? null;
	if ( ( true !== $may && ! is_string( $may ) ) || '' === $may || ! function_exists( 'get_stylesheet_directory' ) || ! function_exists( 'get_template_directory' ) ) {
		return null;
	}
	foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $theme ) {
		$folder = $theme . '/blocks/' . $name;
		$base   = is_dir( $folder ) ? realpath( $theme . '/blocks' ) : false;
		$real   = realpath( $folder );
		if ( false !== $base && false !== $real && str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
			return $folder;
		}
	}
	return null;
}

/** blocks/<namespace>/ of a theme: folders for blocks of a plugin and no file of its own. */
function holds_theme_renders( string $folder ): bool {
	$inside = listed( $folder );
	return array() !== $inside && array() === array_filter( (array) glob( $folder . '/*' ), 'is_file' )
		&& array() === array_filter( $inside, static fn( string $one ): bool => is_file( $one . '/block.php' ) );
}

/** @return array{path:string,code:string,message:string,hint:string}|null */
function theme_render_old( mixed $made_for, string $file ): ?array {
	if ( ! is_string( $made_for ) || '' === $made_for ) {
		return null;
	}
	$head = (string) file_get_contents( $file, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local PHP file, read as text.
	$has  = 1 === preg_match( '/@version\s+([0-9][0-9A-Za-z.-]*)/', $head, $found ) ? $found[1] : '';
	return '' !== $has && version_compare( $has, $made_for, '>=' ) ? null : validate\problem( '', 'theme_render_old', '' === $has ? 'does not say which version of the block it was made for; the block is at ' . $made_for : 'was made for version ' . $has . ' of the block, which is at ' . $made_for, 'compare it with the render.php of the plugin, then write "@version ' . $made_for . '" in its first comment' );
}

// A file of the child's folder only when it is one inside the child theme's blocks folder: a link that leads out is not.
function child_file( string $folder, string $name ): ?string {
	$base = realpath( dirname( $folder ) );
	$file = realpath( $folder . '/' . $name );
	return false !== $base && false !== $file && is_file( $file ) && str_starts_with( $file, $base . DIRECTORY_SEPARATOR ) ? $folder . '/' . $name : null;
}

/** @return list<string> the folders inside, in alphabetical order as core reads a collection */
function listed( string $dir ): array {
	if ( ! is_dir( $dir ) ) {
		return array();
	}
	$folders = glob( $dir . '/*', GLOB_ONLYDIR );
	$folders = is_array( $folders ) ? $folders : array();
	sort( $folders, SORT_STRING );
	return $folders;
}

/**
 * The cache lives in an option, so every file it names must still sit in a folder root before it is required.
 *
 * @param array<mixed> $found
 * @param array{blocks:array<string,string>,fields:list<string>} $roots
 */
function found_inside( array $found, array $roots ): bool {
	$dirs = array();
	foreach ( array_merge( array_keys( $roots['blocks'] ), $roots['fields'] ) as $dir ) {
		$real = realpath( (string) $dir );
		if ( false !== $real ) {
			$dirs[] = $real . DIRECTORY_SEPARATOR;
		}
	}
	$files = array_merge( array_values( is_array( $found['groups'] ?? null ) ? $found['groups'] : array() ) );
	foreach ( array( 'blocks', 'fields' ) as $kind ) {
		foreach ( is_array( $found[ $kind ] ?? null ) ? $found[ $kind ] : array() as $entry ) {
			$files[] = $entry['file'] ?? null;
			if ( null !== ( $entry['render'] ?? null ) ) {
				$files[] = $entry['render'];
			}
		}
	}
	foreach ( $files as $file ) {
		$real = is_string( $file ) ? realpath( $file ) : false;
		if ( false === $real || array() === array_filter( $dirs, static fn( string $dir ): bool => str_starts_with( $real, $dir ) ) ) {
			return false;
		}
	}
	return true;
}

/**
 * What keeps a file from running, null for a definition: one whose last statement outside every brace is a return of
 * something that can be a filled array. Read as PHP tokens; what is no definition but names 'easy_fields' is a mistake.
 */
function not_a_definition( string $file ): ?string {
	if ( ! is_readable( $file ) ) {
		return 'folder_file_unreadable';
	}
	if ( ! function_exists( 'token_get_all' ) ) {
		return null;
	}
	if ( filesize( $file ) > FOLDER_FILE_MAX ) {
		return 'folder_foreign_file';
	}
	$ours  = false;
	$depth = 0;
	$now   = array(); // The statement being read.
	$last  = array();
	foreach ( token_get_all( (string) file_get_contents( $file ) ) as $token ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local PHP file, read as text.
		$id = is_array( $token ) ? $token[0] : $token;
		if ( T_WHITESPACE === $id || T_COMMENT === $id || T_DOC_COMMENT === $id || T_OPEN_TAG === $id || ( T_INLINE_HTML === $id && '' === printed_text( $token[1] ) ) ) {
			continue;
		}
		$ours = $ours || ( T_CONSTANT_ENCAPSED_STRING === $id && 'easy_fields' === substr( $token[1], 1, -1 ) );
		if ( 0 === $depth && ( ';' === $id || T_CLOSE_TAG === $id ) ) {
			$last = array() === $now ? $last : $now;
			$now  = array();
			continue;
		}
		// "#[" and the braces of "{$x}" and "${x}" are tokens of their own; what closes them is not.
		if ( '(' === $id || '[' === $id || '{' === $id || T_ATTRIBUTE === $id || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
			++$depth;
		} elseif ( ')' === $id || ']' === $id || '}' === $id ) {
			--$depth;
		}
		$now[] = array( $id, $depth, is_array( $token ) ? $token[1] : $token );
		// A block or a function ends without a semicolon, a match or closure in a return does not end it.
		if ( '}' === $id && 0 === $depth && T_RETURN !== $now[0][0] ) {
			$last = $now;
			$now  = array();
		}
	}
	// One left open is an error PHP itself names when the file runs.
	$last = array() === $now ? $last : $now;
	if ( T_RETURN === ( $last[0][0] ?? null ) && may_be_array( array_slice( $last, 1 ) ) ) {
		return null;
	}
	return $ours ? 'folder_bad_return' : 'folder_foreign_file';
}

/** @param list<array{0:int|string,1:int,2:string}> $tokens a returned expression: token, depth, text */
function may_be_array( array $tokens ): bool {
	$ids = array_column( $tokens, 0 );
	if ( array_intersect( array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), $ids ) ) {
		return true;
	}
	$bare = array_values( array_diff( $ids, array( '(', ')' ) ) );
	if ( array( '[', ']' ) === $bare || array( T_ARRAY ) === $bare ) {
		return false;
	}
	// Joined or quoted text, a cast or a negation, unless it only asks for one of two values.
	$top = array_column( array_filter( $tokens, static fn( array $token ): bool => 0 === $token[1] ), 0 );
	if ( ! in_array( '?', $top, true ) && ( in_array( '.', $top, true ) || in_array( $ids[0] ?? null, array( '"', '`', T_START_HEREDOC, '!', T_STRING_CAST, T_BOOL_CAST, T_INT_CAST, T_DOUBLE_CAST ), true ) ) ) {
		return false;
	}
	$literal = true;
	foreach ( $tokens as list( $id, , $text ) ) {
		// Asked until the first token that is none: a long array has many.
		$literal = $literal && ( in_array( $id, array( T_CONSTANT_ENCAPSED_STRING, T_LNUMBER, T_DNUMBER, '(', ')', '-', '+' ), true ) || in_array( strtolower( ltrim( $text, '\\' ) ), array( 'null', 'true', 'false' ), true ) );
	}
	return ! $literal;
}

// A byte order mark and blank lines around the PHP tags are no text.
function printed_text( string $text ): string {
	return trim( str_replace( "\u{FEFF}", '', $text ) );
}

/**
 * Runs a definition with its output thrown away; any other file is left alone.
 *
 * @return array{value?:mixed,threw?:true,printed?:string,skipped?:string}
 */
function run_folder_file( string $file ): array {
	$skipped = skip_code( $file );
	if ( null !== $skipped ) {
		return array( 'skipped' => $skipped );
	}
	$level = ob_get_level();
	$text  = '';
	ob_start();
	try {
		$read = array( 'value' => ( static fn( string $path ) => require $path )( $file ) );
	} catch ( \Throwable $error ) {
		$read = array( 'threw' => true );
	}
	// The file may have left a buffer of its own open.
	while ( ob_get_level() > $level && false !== ( $part = ob_get_clean() ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition -- a buffer that cannot be removed ends the loop.
		$text = $part . $text;
	}
	if ( '' === printed_text( $text ) ) {
		return $read;
	}
	// Its first words for the check; a PHP warning names the file by its server path.
	$text = str_replace( array( (string) realpath( $file ), $file ), short_path( $file ), wp_strip_all_tags( $text ) );
	return $read + array( 'printed' => mb_substr( trim( (string) preg_replace( '/[\s[:cntrl:]]+/', ' ', $text ) ), 0, 120 ) );
}

/**
 * What a file throws or prints is reported, never shown. $threw is also true for a file that was not run.
 */
function read_folder_file( string $file, ?bool &$threw = null ) {
	$read  = run_folder_file( $file );
	$threw = ! array_key_exists( 'value', $read );
	if ( isset( $read['skipped'] ) ) {
		$say = static function () use ( $read, $file ): void {
			if ( 'folder_foreign_file' !== $read['skipped'] || field_place( $file ) ) {
				report_folder( folder_problem( $read['skipped'], $file ) );
			}
		};
		// A theme registers its post types on init, often after us.
		if ( 'folder_foreign_file' === $read['skipped'] && ! did_action( 'wp_loaded' ) ) {
			add_action( 'wp_loaded', $say );
		} else {
			$say();
		}
		return null;
	}
	folder_reads( $file, $read );
	if ( $threw || isset( $read['printed'] ) ) {
		report_folder( folder_problem( $threw ? 'folder_file_threw' : 'folder_file_printed', $file ) );
	}
	return $read['value'] ?? null;
}

// fields/<post type>/<field>/field.php, and the folders another plugin named: a field that is missing there is said.
function field_place( string $file ): bool {
	$type = basename( dirname( $file, 2 ) );
	return 'field.php' === basename( $file )
		&& ( ( function_exists( 'post_type_exists' ) && post_type_exists( $type ) ) || array_intersect( array( $type, basename( dirname( $file, 3 ) ) ), object_folders() ) );
}

// A template may end with a returned text or number; null or an object, or a file that names 'easy_fields', is said.
function report_no_array( $value, string $file ): void {
	if ( ! is_scalar( $value ) || 1 === preg_match( '/[\'"]easy_fields[\'"]/', (string) file_get_contents( $file ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local PHP file, read as text.
		report_folder( folder_problem( 'folder_bad_return', $file ) );
	}
}

/**
 * A second require may declare a function twice, so the check reads the file here.
 *
 * @param array{value?:mixed,threw?:true,printed?:string,registered?:true}|null $read
 * @return array<string,array{value?:mixed,threw?:true,printed?:string,registered?:true}> by real path
 */
function folder_reads( ?string $file = null, ?array $read = null ): array {
	static $reads = array();
	if ( null !== $file && null !== $read && defined( 'WP_CLI' ) && WP_CLI ) {
		$real          = realpath( $file );
		$key           = false === $real ? $file : $real;
		$reads[ $key ] = array_key_exists( 'value', $read ) || isset( $read['threw'] ) ? $read : $read + ( $reads[ $key ] ?? array() );
	}
	return $reads;
}

function render_file( string $file ): \Closure {
	return static function ( $attributes, $content = '', $block = null ) use ( $file ): string {
		ob_start();
		try {
			require $file;
		} catch ( \Throwable $error ) {
			ob_end_clean();
			throw $error;
		}
		return (string) ob_get_clean();
	};
}

/** @return array<string,string> */
function folder_blocks( ?string $name = null, ?string $file = null ): array {
	static $files = array();
	if ( null !== $name && null !== $file ) {
		$files[ $name ] = $file;
	}
	return $files;
}

function folder_asset_keys(): array {
	$script = 'register_block_script_handle';
	$style  = 'register_block_style_handle';
	$module = 'register_block_script_module_id';
	return array(
		'style'                => array( 'style', $style ),
		'style_handles'        => array( 'style', $style ),
		'editor_style'         => array( 'editorStyle', $style ),
		'editor_style_handles' => array( 'editorStyle', $style ),
		'view_style'           => array( 'viewStyle', $style ),
		'view_style_handles'   => array( 'viewStyle', $style ),
		'script'               => array( 'script', $script ),
		'script_handles'       => array( 'script', $script ),
		'editor_script'        => array( 'editorScript', $script ),
		'editor_script_handles' => array( 'editorScript', $script ),
		'view_script'          => array( 'viewScript', $script ),
		'view_script_handles'  => array( 'viewScript', $script ),
		'view_script_module'   => array( 'viewScriptModule', $module ),
		'view_script_module_ids' => array( 'viewScriptModule', $module ),
	);
}

function folder_asset_inside( string $dir, string $value ): bool {
	$file = realpath( $dir . '/' . substr( $value, 5 ) );
	$base = realpath( $dir );
	return false !== $file && false !== $base && is_file( $file ) && str_starts_with( $file, $base . DIRECTORY_SEPARATOR );
}

/**
 * Core reads "file:" paths only from a block.json.
 *
 * @param array<string,mixed> $args
 * @return array<string,mixed>
 */
function resolve_folder_assets( array $args, string $name, string $file, ?string $override = null ): array {
	$dir    = dirname( $file );
	$groups = array();
	// style and style_handles name one core field, so they form one list.
	foreach ( folder_asset_keys() as $key => list( $field, $helper ) ) {
		if ( isset( $args[ $key ] ) && function_exists( $helper ) ) {
			$groups[ $field ]['helper'] = $helper;
			$groups[ $field ]['keys'][] = $key;
		}
	}
	foreach ( $groups as $field => $group ) {
		$values = array();
		foreach ( $group['keys'] as $key ) {
			foreach ( is_array( $args[ $key ] ) ? array_values( $args[ $key ] ) : array( $args[ $key ] ) as $value ) {
				$values[] = array( $key, $value );
			}
		}
		$all      = array_column( $values, 1 );
		$resolved = array();
		foreach ( $values as $index => list( $key, $value ) ) {
			if ( is_string( $value ) && str_starts_with( $value, 'file:' ) ) {
				// A child theme's file of the same name wins, read from the child's folder.
				// Inside the child's blocks root and, as for any block, inside its own folder.
				$from = null !== $override && null !== child_file( $override, substr( $value, 5 ) ) && folder_asset_inside( $override, $value ) ? $override . '/block.php' : $file;
				if ( $from === $file && ! folder_asset_inside( $dir, $value ) ) {
					report_folder( folder_problem( 'folder_bad_asset', $file, $value, $key ) );
					continue;
				}
				$metadata = array(
					'name' => $name,
					'file' => $from,
					$field => $all,
				) + array_intersect_key( $args, array( 'version' => 1, 'supports' => 1 ) );
				$value    = $group['helper']( $metadata, $field, $index );
			}
			if ( is_string( $value ) && '' !== $value ) {
				$resolved[] = $value;
			}
		}
		$first = $group['keys'][0];
		$list  = is_array( $args[ $first ] ) || count( $group['keys'] ) > 1 || count( $values ) > 1;
		foreach ( $group['keys'] as $key ) {
			unset( $args[ $key ] );
		}
		// Core knows the module list only as view_script_module_ids.
		$target = 'view_script_module' === $first ? 'view_script_module_ids' : $first;
		if ( $resolved ) {
			$args[ $target ] = $list || $target !== $first ? $resolved : $resolved[0];
		}
	}
	return $args;
}

function register_folder_blocks(): void {
	if ( ! function_exists( 'register_block_type' ) ) {
		return;
	}
	$found = found_folders();
	foreach ( $found['problems'] as $problem ) {
		report_folder( missing_problem( $problem ) );
	}
	foreach ( $found['blocks'] as $entry ) {
		if ( ! is_file( $entry['file'] ) ) {
			continue;
		}
		$args = read_folder_file( $entry['file'], $threw );
		if ( $threw ) {
			continue;
		}
		if ( ! is_array( $args ) ) {
			report_no_array( $args, $entry['file'] );
			continue;
		}
		if ( array_key_exists( EXTENDS_KEY, $args ) ) {
			if ( extend_block( $args, $entry['namespace'] ) ) {
				folder_reads( $entry['file'], array( 'registered' => true ) );
			}
			if ( null !== $entry['render'] ) {
				$problem = render_unused_problem();
				$target  = is_string( $args[ EXTENDS_KEY ] ) ? $args[ EXTENDS_KEY ] : '';
				report_folder( array( 'message' => short_path( $entry['render'] ) . ' beside "' . EXTENDS_KEY . '" => "' . $target . '": ' . $problem['message'] ) + $problem );
			}
			continue;
		}
		$name = is_string( $args['name'] ?? null ) ? $args['name'] : $entry['namespace'] . '/' . $entry['slug'];
		unset( $args['name'] );
		if ( 1 !== preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#D', $name ) ) {
			report_folder( folder_problem( 'folder_bad_name', $entry['file'], $name ) );
			continue;
		}
		if ( class_exists( '\WP_Block_Type_Registry' ) && \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			report_folder( folder_problem( 'folder_name_taken', $entry['file'], $name ) );
			continue;
		}
		$theirs = theme_render_folder( $args, $name );
		unset( $args[ THEME_RENDER_KEY ] );
		if ( null !== $theirs && null !== child_file( $theirs, 'render.php' ) ) {
			$entry['render'] = $theirs . '/render.php';
			unset( $args['render_callback'] );
		}
		if ( null !== $entry['render'] && ! isset( $args['render_callback'] ) ) {
			$args['render_callback'] = render_file( $entry['render'] );
		}
		$args = resolve_folder_assets( $args, $name, $entry['file'], $theirs ?? $entry['override'] ?? null );
		$registered = register_block_type( $name, $args );
		// A folder block is not registered at all without Easy Fields, so it needs no copy.
		copied_blocks( $name, array() );
		if ( $registered ) {
			folder_reads( $entry['file'], array( 'registered' => true ) );
			folder_blocks( $name, $entry['file'] );
		}
	}
}

function register_folder_fields(): void {
	$found  = found_folders();
	$groups = array();
	foreach ( $found['fields_problems'] ?? array() as $problem ) {
		report_folder( missing_problem( $problem ) );
	}
	foreach ( $found['fields'] as $entry ) {
		if ( ! is_file( $entry['file'] ) ) {
			continue;
		}
		$field = read_folder_file( $entry['file'], $threw );
		if ( $threw ) {
			continue;
		}
		if ( ! is_array( $field ) ) {
			report_no_array( $field, $entry['file'] );
			continue;
		}
		$groups[ $entry['post_type'] ][ $entry['key'] ] = $field;
	}
	foreach ( $groups as $post_type => $fields ) {
		$groups[ $post_type ] = ordered_fields( $fields );
	}
	foreach ( $groups as $post_type => $fields ) {
		$group = isset( $found['groups'][ $post_type ] ) ? read_folder_file( $found['groups'][ $post_type ] ) : null;
		$title = is_string( $group['title'] ?? null ) ? $group['title'] : ( function_exists( '__' ) ? __( 'Fields', 'easy-fields' ) : 'Fields' );
		register_group(
			(string) $post_type,
			$fields,
			array(
				'name'     => FOLDERS_GROUP,
				'title'    => $title,
				'position' => $group['position'] ?? null,
			)
		);
	}
}

/**
 * Lower "order" first; a tie, a missing or non-number "order" keeps the order the folders were read in, after the
 * numbered ones, so a site without "order" renders as before. The key is not a field option.
 *
 * @param array<string,array<string,mixed>> $fields
 * @return array<string,array<string,mixed>>
 */
function ordered_fields( array $fields ): array {
	$rank = array();
	$at   = 0;
	foreach ( $fields as $key => $field ) {
		$order = $field['order'] ?? null;
		// A bool or numeric text is no order: only a real number sorts.
		$rank[ $key ] = array( is_int( $order ) || is_float( $order ) ? 0 : 1, is_int( $order ) || is_float( $order ) ? $order : 0, $at++ );
		unset( $fields[ $key ]['order'] );
	}
	uksort( $fields, static fn( $a, $b ) => $rank[ $a ] <=> $rank[ $b ] );
	return $fields;
}

function folders_hooks(): void {
	add_action( 'init', __NAMESPACE__ . '\\register_folder_blocks' );
	add_action( 'init', __NAMESPACE__ . '\\register_folder_fields' );
}
