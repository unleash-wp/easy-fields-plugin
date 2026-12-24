<?php
// The theme's blocks and stylesheets checked as files: what a visitor would miss without opening a browser.

declare(strict_types=1);

namespace EasyFields\Abilities;

use UnleashWP\Fields as Lib;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const THEME_CSS_MAX   = 262144;
const THEME_CSS_FILES = 200;

// Only hints: a design may need them. The check exits 0 for these.
const THEME_NOTICES = array( 'block_no_css', 'px_not_rem', 'color_not_token' );

// Block args that load a stylesheet.
const STYLE_KEYS = array( 'style', 'style_handles', 'view_style', 'view_style_handles', 'editor_style', 'editor_style_handles' );

/**
 * @param string                                     $folder a block folder
 * @param array<string,mixed>|null                   $args   what its block.php returns, null when it is unreadable
 * @return list<array{file:string,path:string,code:string,message:string,hint:string}>
 */
function block_folder_findings( string $folder, ?array $args, string $short ): array {
	$out = array();
	if ( null === $args ) {
		return $out;
	}
	$extends = array_key_exists( Lib\EXTENDS_KEY, $args );
	if ( ! $extends && ! is_file( $folder . '/render.php' ) && ! isset( $args['render_callback'] ) ) {
		$out[] = theme_problem( $short . '/block.php', '', 'render_missing', 'the block has neither render.php nor a render_callback, so it shows nothing on the page', 'add render.php to ' . $short . '/, or a render_callback to block.php' );
	}
	$named = array();
	foreach ( STYLE_KEYS as $key ) {
		foreach ( (array) ( $args[ $key ] ?? array() ) as $value ) {
			if ( is_string( $value ) ) {
				$named[] = $value;
			}
		}
	}
	$css = glob( $folder . '/*.css' );
	foreach ( is_array( $css ) ? $css : array() as $file ) {
		if ( ! in_array( 'file:./' . basename( $file ), $named, true ) && ! in_array( 'file:' . basename( $file ), $named, true ) ) {
			$out[] = theme_problem( $short . '/' . basename( $file ), '', 'stylesheet_unused', basename( $file ) . ' is never loaded: block.php does not name it', 'add "style" => "file:./' . basename( $file ) . '" to block.php' );
		}
	}
	if ( ! $extends && array() === $named ) {
		$out[] = theme_problem( $short . '/block.php', '', 'block_no_css', 'the block loads no stylesheet of its own', 'add style.css to the folder and "style" => "file:./style.css" to block.php, or style it in theme.json' );
	}
	return $out;
}

/**
 * px where rem would scale with the reader's font size, and colours written out where theme.json has a token.
 *
 * @param array<string,string> $palette colour (lower case hex) => slug
 * @return list<array{file:string,path:string,code:string,message:string,hint:string}>
 */
function css_findings( string $css, string $file, array $palette ): array {
	$out   = array();
	$clean = (string) preg_replace_callback( '#/\*.*?\*/#s', static fn( array $m ): string => str_repeat( "\n", substr_count( $m[0], "\n" ) ), $css );
	foreach ( explode( "\n", $clean ) as $at => $line ) {
		$number = (string) ( $at + 1 );
		// A breakpoint in px is common and harmless, a hairline of 1px too.
		if ( ! str_contains( $line, '@media' ) && ! str_contains( $line, '@container' ) && 1 === preg_match( '/(?<![\w.-])(?:[2-9]|\d{2,})(?:\.\d+)?px\b/', $line, $px ) ) {
			$out[] = theme_problem( $file, $number, 'px_not_rem', $px[0] . ' is a fixed size that does not follow the reader\'s font size', 'write it in rem (' . rtrim( rtrim( number_format( (float) $px[0] / 16, 4, '.', '' ), '0' ), '.' ) . 'rem at 16px), or use a spacing or font size token of theme.json' );
		}
		if ( array() === $palette || ! preg_match_all( '/:([^;{}]*)(?=;|}|$)/', $line, $values ) ) {
			continue;
		}
		// Only declaration values: "#main" in a selector is no colour.
		foreach ( $values[1] as $value ) {
			preg_match_all( '/#(?:[0-9a-f]{3}){1,2}\b/i', (string) preg_replace( '/(?:var|url)\([^)]*\)/', '', $value ), $colors );
			foreach ( $colors[0] as $color ) {
				$slug  = $palette[ hex( $color ) ] ?? null;
				$out[] = theme_problem(
					$file,
					$number,
					'color_not_token',
					$color . ' is written out' . ( null === $slug ? '' : ', the palette has it as "' . $slug . '"' ),
					null === $slug ? 'use a colour of the palette: var(--wp--preset--color--<slug>), or add this one to theme.json' : 'use var(--wp--preset--color--' . $slug . ')'
				);
			}
		}
	}
	return $out;
}

function hex( string $color ): string {
	$color = strtolower( ltrim( $color, '#' ) );
	return '#' . ( 3 === strlen( $color ) ? $color[0] . $color[0] . $color[1] . $color[1] . $color[2] . $color[2] : $color );
}

/**
 * Stylesheets of the theme no page loads. A file counts as loaded when a registered style points at it or a loaded
 * one imports it; style.css only when it holds rules besides its header.
 *
 * @param array<string,string> $files  path below the theme => CSS
 * @param list<string>         $loaded paths below the theme that a registered style points at
 * @return list<array{file:string,path:string,code:string,message:string,hint:string}>
 */
function unloaded_findings( array $files, array $loaded ): array {
	$seen  = array_flip( $loaded );
	$queue = $loaded;
	while ( array() !== $queue ) {
		$path = (string) array_shift( $queue );
		if ( ! preg_match_all( '/@import\s+(?:url\()?\s*["\']?([^"\')\s;]+)/i', $files[ $path ] ?? '', $imports ) ) {
			continue;
		}
		foreach ( $imports[1] as $import ) {
			$target = normal_path( dirname( $path ) . '/' . $import );
			if ( ! isset( $seen[ $target ] ) ) {
				$seen[ $target ] = true;
				$queue[]         = $target;
			}
		}
	}
	$out = array();
	foreach ( $files as $path => $css ) {
		if ( isset( $seen[ $path ] ) ) {
			continue;
		}
		$rules = substr_count( (string) preg_replace( '#/\*.*?\*/#s', '', $css ), '{' );
		if ( 0 === $rules ) {
			continue;
		}
		$out[] = 'style.css' === $path
			? theme_problem( $path, '', 'stylesheet_unused', 'style.css holds ' . $rules . ' rules, but no page loads it', 'a block theme does not load style.css by itself: enqueue it with wp_enqueue_style() on wp_enqueue_scripts, or move the rules to theme.json' )
			: theme_problem( $path, '', 'stylesheet_unused', $path . ' holds ' . $rules . ' rules, but no page loads it', 'enqueue it with wp_enqueue_style(), or import it from a stylesheet that loads; if a condition loads it on some pages only, leave it as it is' );
	}
	return $out;
}

function normal_path( string $path ): string {
	$parts = array();
	foreach ( explode( '/', str_replace( '\\', '/', $path ) ) as $part ) {
		if ( '..' === $part ) {
			array_pop( $parts );
		} elseif ( '' !== $part && '.' !== $part ) {
			$parts[] = $part;
		}
	}
	return implode( '/', $parts );
}

/** @return array{file:string,path:string,code:string,message:string,hint:string} */
function theme_problem( string $file, string $path, string $code, string $message, string $hint ): array {
	return array(
		'file'    => $file,
		'path'    => $path,
		'code'    => $code,
		'message' => $message,
		'hint'    => $hint,
	);
}

/**
 * Every finding for the active theme (and its parent).
 *
 * @return list<array{file:string,path:string,code:string,message:string,hint:string}>
 */
function check_theme_findings(): array {
	$out  = array();
	$dirs = array_values( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) );
	$palette = array();
	foreach ( (array) ( wp_get_global_settings( array( 'color', 'palette' ) )['theme'] ?? array() ) as $entry ) {
		if ( is_array( $entry ) && is_string( $entry['color'] ?? null ) && preg_match( '/^#(?:[0-9a-f]{3}){1,2}$/i', $entry['color'] ) ) {
			$palette[ hex( $entry['color'] ) ] = (string) ( $entry['slug'] ?? '' );
		}
	}
	foreach ( $dirs as $dir ) {
		foreach ( glob( $dir . '/blocks/*', GLOB_ONLYDIR ) ?: array() as $folder ) {
			if ( ! is_file( $folder . '/block.php' ) ) {
				continue;
			}
			$out = array_merge( $out, block_folder_findings( $folder, block_args( $folder . '/block.php' ), 'blocks/' . basename( $folder ) ) );
		}
	}
	$files = theme_css( get_stylesheet_directory() );
	foreach ( $files as $path => $css ) {
		$out = array_merge( $out, css_findings( $css, $path, $palette ) );
	}
	// A sheet beside a block.json belongs to that block, which loads it with itself.
	$block_css = array_filter( array_keys( $files ), static fn( string $path ): bool => str_starts_with( $path, 'blocks/' ) || is_file( get_stylesheet_directory() . '/' . dirname( $path ) . '/block.json' ) );
	return array_merge( $out, unloaded_findings( array_diff_key( $files, array_flip( $block_css ) ), loaded_styles( get_stylesheet_directory(), get_stylesheet_directory_uri() ) ) );
}

/**
 * What block.php gave: as read this request (WP-CLI), else rebuilt from the registered block. Null when unknown,
 * so nothing is said about the folder.
 *
 * @return array<string,mixed>|null
 */
function block_args( string $file ): ?array {
	$real = realpath( $file );
	$read = false === $real ? array() : ( Lib\folder_reads()[ $real ] ?? array() );
	if ( is_array( $read['value'] ?? null ) ) {
		return $read['value'];
	}
	$name = array_search( $file, Lib\folder_blocks(), true );
	$type = false === $name ? null : \WP_Block_Type_Registry::get_instance()->get_registered( (string) $name );
	if ( null === $type ) {
		return null;
	}
	$args = null === $type->render_callback ? array() : array( 'render_callback' => $type->render_callback );
	$dir  = rtrim( str_replace( '\\', '/', dirname( $file ) ), '/' ) . '/';
	foreach ( array( 'style_handles', 'view_style_handles', 'editor_style_handles' ) as $key ) {
		foreach ( (array) $type->$key as $handle ) {
			$src = (string) ( wp_styles()->registered[ $handle ]->src ?? '' );
			$at  = strpos( $src, '/' . basename( dirname( $file ) ) . '/' );
			// A sheet of this folder is named as block.php names it, any other by its handle.
			$args[ $key ][] = false !== $at && is_file( $dir . basename( (string) strtok( $src, '?' ) ) ) ? 'file:./' . basename( (string) strtok( $src, '?' ) ) : (string) $handle;
		}
	}
	return $args;
}

/** @return array<string,string> path below the theme => CSS, without node_modules and vendor */
function theme_css( string $dir ): array {
	$out = array();
	$it  = new \RecursiveIteratorIterator(
		new \RecursiveCallbackFilterIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			static fn( \SplFileInfo $f ): bool => ! ( $f->isDir() && in_array( $f->getFilename(), array( 'node_modules', 'vendor', '.git' ), true ) )
		)
	);
	$it->setMaxDepth( 3 );
	foreach ( $it as $file ) {
		if ( count( $out ) >= THEME_CSS_FILES ) {
			break;
		}
		if ( $file->isFile() && 'css' === strtolower( $file->getExtension() ) && ! str_ends_with( $file->getFilename(), '.min.css' ) && $file->getSize() <= THEME_CSS_MAX ) {
			$path         = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) ) ), '/' );
			$out[ $path ] = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local theme file, read as text.
		}
	}
	ksort( $out );
	return $out;
}

/**
 * The theme files that registered styles point at, after the front end and the block editor registered theirs.
 * Only reads: a style registered by a hook is kept in memory and dropped with the request.
 *
 * @return list<string> paths below the theme
 */
function loaded_styles( string $dir, string $uri ): array {
	if ( ! did_action( 'wp_enqueue_scripts' ) ) {
		$level = ob_get_level();
		ob_start();
		try {
			wp_enqueue_scripts();
		} catch ( \Throwable $error ) {
			// A callback that needs a front end request fails here; what it would add stays unknown.
			unset( $error );
		}
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
	}
	$uri = rtrim( set_url_scheme( $uri, 'relative' ), '/' ) . '/';
	$out = array();
	foreach ( wp_styles()->registered as $style ) {
		$src = is_string( $style->src ) ? set_url_scheme( (string) strtok( $style->src, '?' ), 'relative' ) : '';
		if ( str_starts_with( $src, $uri ) ) {
			$out[] = normal_path( substr( $src, strlen( $uri ) ) );
		}
	}
	foreach ( queued_block_styles() as $args ) {
		$src = set_url_scheme( (string) strtok( (string) ( $args['src'] ?? '' ), '?' ), 'relative' );
		if ( str_starts_with( $src, $uri ) ) {
			$out[] = normal_path( substr( $src, strlen( $uri ) ) );
		}
		$path = str_replace( '\\', '/', (string) ( $args['path'] ?? '' ) );
		$root = rtrim( str_replace( '\\', '/', $dir ), '/' ) . '/';
		if ( str_starts_with( $path, $root ) ) {
			$out[] = normal_path( substr( $path, strlen( $root ) ) );
		}
	}
	// Editor styles load in the editor only, yet they are not forgotten either.
	foreach ( (array) get_editor_stylesheets() as $sheet ) {
		$sheet = set_url_scheme( (string) strtok( (string) $sheet, '?' ), 'relative' );
		if ( str_starts_with( $sheet, $uri ) ) {
			$out[] = normal_path( substr( $sheet, strlen( $uri ) ) );
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * wp_enqueue_block_style() registers a sheet only when its block is drawn; until then the call sits in the hook's closure.
 *
 * @return list<array<string,mixed>> the args of each call
 */
function queued_block_styles(): array {
	$out = array();
	foreach ( array( 'render_block', 'wp_enqueue_scripts', 'wp_footer', 'enqueue_block_assets' ) as $hook ) {
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array() as $set ) {
			foreach ( $set as $one ) {
				$used = $one['function'] instanceof \Closure ? ( new \ReflectionFunction( $one['function'] ) )->getStaticVariables() : array();
				if ( ( $used['callback'] ?? null ) instanceof \Closure ) {
					$used = ( new \ReflectionFunction( $used['callback'] ) )->getStaticVariables();
				}
				if ( is_array( $used['args'] ?? null ) && isset( $used['args']['handle'] ) ) {
					$out[] = $used['args'];
				}
			}
		}
	}
	return $out;
}

function can_check_theme(): bool {
	return current_user_can( 'edit_theme_options' );
}

/** @return array<string,mixed>|\WP_Error */
function check_theme( $input = null ) {
	return envelope_fits(
		array(
			'problems'  => check_theme_findings(),
			'truncated' => false,
		),
		array( 'problems' )
	);
}

/**
 * Checks the active theme's blocks and stylesheets: a block folder without render.php, a stylesheet no page loads, a
 * block without CSS, px where rem would scale, colours written out where theme.json has a token. One line each.
 * Exit 0 when clean or with hints only (block_no_css, px_not_rem, color_not_token), 1 with problems.
 *
 * ## OPTIONS
 *
 * [--format=<format>]
 * : line (default) or json.
 *
 * ## EXAMPLES
 *
 *     wp easy-fields check-theme
 *
 * @param list<string>        $args
 * @param array<string,mixed> $assoc
 */
function theme_command( array $args, array $assoc ): void {
	$format = $assoc['format'] ?? 'line';
	if ( array() !== $args || array() !== array_diff_key( $assoc, array( 'format' => true ) ) || ! in_array( $format, array( 'line', 'json' ), true ) ) {
		\WP_CLI::error( 'check-theme takes --format=line or --format=json, nothing else.', 2 );
		return;
	}
	$problems = check_theme_findings();
	if ( 'json' === $format ) {
		\WP_CLI::line( (string) wp_json_encode( $problems, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	} else {
		foreach ( $problems as $p ) {
			\WP_CLI::line( $p['file'] . ( '' === $p['path'] ? '' : ':' . $p['path'] ) . ' ' . $p['code'] . ' ' . $p['message'] . ' (' . $p['hint'] . ')' );
		}
	}
	if ( array() !== array_diff( array_column( $problems, 'code' ), THEME_NOTICES ) ) {
		\WP_CLI::halt( 1 );
	}
}

// Not class_exists(): it runs autoloaders, and a broken one of another plugin takes the site down.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'easy-fields check-theme', __NAMESPACE__ . '\\theme_command' );
}
