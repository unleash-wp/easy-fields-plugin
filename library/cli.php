<?php

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields\cli;

use UnleashWP\Fields\validate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks Easy Fields blocks and fields, and each folder block's render.php against its fields. One line per problem.
 * Exit 0 when clean or with notices only (field_not_rendered), 1 with problems, 2 on a usage error.
 * STDERR says what was looked at and which blocks were skipped.
 *
 * ## OPTIONS
 *
 * [<path>...]
 * : A block folder (blocks/<slug>), a field folder (fields/<post-type>/<field>), or the block.php or field.php in one.
 * Without a path: every block and field folder of the site, and the blocks and groups registered in code.
 *
 * [--format=<format>]
 * : line (default) or json.
 *
 * [--content]
 * : Check stored values instead: blocks in posts, post meta of field groups, options pages.
 *
 * [--post=<ids>]
 * : With --content: only these posts, comma separated.
 *
 * [--batch=<n>]
 * : With --content: posts read per query, 1 to 500 (default 100).
 *
 * [--<field>=<value>]
 * : Any other flag is a usage error (exit 2).
 *
 * ## EXAMPLES
 *
 *     wp easy-fields check
 *     wp easy-fields check wp-content/themes/my-theme/blocks/card --format=json
 *     wp easy-fields check --content --post=12,14
 *
 * @param list<string>        $args
 * @param array<string,mixed> $assoc
 */
function command( array $args, array $assoc ): void {
	$format = $assoc['format'] ?? 'line';
	unset( $assoc['format'] );
	if ( ! in_array( $format, array( 'line', 'json' ), true ) ) {
		\WP_CLI::error( 'The check takes paths and --format=line or --format=json, nothing else.', 2 );
		return;
	}
	validate\notices( true );
	$looked = array();
	if ( isset( $assoc['content'] ) ) {
		$problems = content( $args, $assoc );
		if ( null === $problems ) {
			return;
		}
	} elseif ( array() !== $assoc ) {
		\WP_CLI::error( 'The check takes paths and --format=line or --format=json, nothing else.', 2 );
		return;
	} else {
		$found    = scan();
		$problems = array() === $args ? site( $found, $looked ) : paths( $args, $found, $looked );
	}
	validate\notices( false );
	if ( 'json' === $format ) {
		\WP_CLI::line( (string) json_encode( $problems, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- plain JSON on a terminal.
	} else {
		foreach ( $problems as $p ) {
			\WP_CLI::line( $p['file'] . ( '' === $p['path'] ? '' : ':' . $p['path'] ) . ' ' . $p['code'] . ' ' . $p['message'] . ( '' === $p['hint'] ? '' : ' (' . $p['hint'] . ')' ) );
		}
	}
	if ( array() !== $looked ) {
		// STDERR, so STDOUT stays one problem per line, or the JSON list.
		fwrite( STDERR, summary( $looked ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the terminal.
	}
	if ( array() !== array_diff( array_column( $problems, 'code' ), \UnleashWP\Fields\render_check\NOTICES, \UnleashWP\Fields\content\NOTICES, validate\NOTICES ) ) {
		\WP_CLI::halt( 1 );
	}
}

/**
 * @param list<string>        $args
 * @param array<string,mixed> $assoc
 * @return list<array>|null null after a usage error
 */
function content( array $args, array $assoc ): ?array {
	$post  = (string) ( $assoc['post'] ?? '' );
	$batch = (string) ( $assoc['batch'] ?? (string) \UnleashWP\Fields\content\BATCH );
	unset( $assoc['content'], $assoc['post'], $assoc['batch'] );
	$ids = '' === $post ? array() : explode( ',', $post );
	if ( array() !== $args || array() !== $assoc
		|| 1 !== preg_match( '/^\d{1,4}$/D', $batch ) || (int) $batch < 1 || (int) $batch > \UnleashWP\Fields\content\BATCH_MAX
		|| array() !== array_filter( $ids, static fn( string $id ): bool => 1 !== preg_match( '/^[1-9]\d*$/D', $id ) ) ) {
		\WP_CLI::error( 'The content check takes --post=<ids>, --batch=<1 to 500> and --format, no paths.', 2 );
		return null;
	}
	$problems = array() === $ids ? \UnleashWP\Fields\content\options() : array();
	$after    = 0;
	do {
		$page     = \UnleashWP\Fields\content\posts( $after, (int) $batch, array_map( 'intval', $ids ) );
		$problems = array_merge( $problems, $page['problems'] );
		$after    = $page['next'];
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		} else {
			array_map( 'clean_post_cache', array_keys( $page['by_post'] ) );
		}
	} while ( 0 !== $after );
	return $problems;
}

// Without its cache, so scanning writes nothing.
function scan(): array {
	$roots = \UnleashWP\Fields\folder_roots();
	$times = array();
	return array( 'roots' => $roots ) + \UnleashWP\Fields\scan_folders( $roots, $times );
}

/** @return list<array{file:string,path:string,code:string,message:string,hint:string}> */
function site( array $found, array &$looked = array() ): array {
	$out = array();
	foreach ( array_merge( $found['problems'], $found['fields_problems'], $found['foreign'] ) as $text ) {
		$out[] = array( 'file' => (string) strtok( $text, ' ' ) ) + \UnleashWP\Fields\missing_problem( $text );
	}
	$names = array();
	foreach ( $found['blocks'] as $entry ) {
		$out = array_merge( $out, block_file( $entry['file'], $entry['namespace'], $entry['render'], $names ) );
	}
	$out    = array_merge( $out, field_files( array_column( $found['fields'], 'file' ), $found ) );
	$looked = array(
		'folders'       => count( $found['blocks'] ),
		'field_folders' => count( $found['fields'] ),
	);
	return array_merge( $out, code( $names, $looked ) );
}

function counted( int $n, string $what, string $more = '' ): string {
	return $n . ' ' . $what . ( 1 === $n ? '' : 's' ) . $more;
}

// Silence alone does not say whether anything was read.
function summary( array $looked ): string {
	$said = array( counted( $looked['folders'], 'block folder' ), counted( $looked['field_folders'], 'field folder' ) );
	if ( ! isset( $looked['code'] ) ) {
		return 'Checked the given paths: ' . implode( ', ', $said ) . '. Nothing registered in PHP was looked at; run the check without a path for that.';
	}
	$said[] = counted( $looked['code'], 'block', ' registered in PHP' );
	$said[] = counted( $looked['groups'], 'field group', ' registered in PHP' );
	$out    = 'Checked: ' . implode( ', ', $said ) . '.';
	if ( array() === $looked['skipped'] ) {
		return $out;
	}
	return $out . ' Skipped ' . counted( count( $looked['skipped'] ), 'block', ' registered in PHP without an Easy Fields field type' ) . ': ' . validate\quoted( $looked['skipped'] ) . '.';
}

/** @param list<string> $args */
function paths( array $args, array $found, array &$looked = array() ): array {
	$themes = array_filter( array( theme_dir( 'get_stylesheet_directory' ), theme_dir( 'get_template_directory' ) ) );
	$known  = array();
	foreach ( $found['roots']['blocks'] as $root => $namespace ) {
		$known[ real_or( (string) $root ) ] = $namespace;
	}
	$allowed = array_merge( $themes, array_keys( $known ), array_map( static fn( $dir ) => real_or( (string) $dir ), $found['roots']['fields'] ) );
	$allowed = array_filter( array_merge( $allowed, array( defined( 'WP_PLUGIN_DIR' ) ? (string) realpath( WP_PLUGIN_DIR ) : '' ) ) );
	$blocks  = array();
	$fields  = array();
	foreach ( $args as $arg ) {
		$real = realpath( (string) $arg );
		if ( false === $real ) {
			\WP_CLI::error( $arg . ' does not exist.', 2 );
			return array();
		}
		$folder = is_dir( $real ) ? $real : dirname( $real );
		$file   = is_dir( $real ) ? ( is_file( $real . '/block.php' ) ? $real . '/block.php' : $real . '/field.php' ) : $real;
		// A child theme's folder with only render.php is checked against the parent's block.php.
		$over = null;
		foreach ( is_dir( $real ) && ! is_file( $file ) ? ( $found['roots']['child'] ?? array() ) : array() as $child => $parent ) {
			if ( real_or( (string) $child ) === dirname( $real ) ) {
				$over = \UnleashWP\Fields\child_override( $real, $parent . '/' . basename( $real ), $known[ dirname( $real ) ] ?? '', basename( $real ) );
			}
		}
		if ( null !== $over && null !== under( $folder, $allowed ) ) {
			$blocks[ $over['file'] ] = array( $over['namespace'], $over['render'] );
			continue;
		}
		if ( ! is_file( $file ) || ! in_array( basename( $file ), array( 'block.php', 'field.php' ), true ) ) {
			\WP_CLI::error( $arg . ' is no block or field folder: give blocks/<slug>, fields/<post-type>/<field>, or the block.php or field.php in one.', 2 );
			return array();
		}
		if ( null === under( $folder, $allowed ) ) {
			\WP_CLI::error( $arg . ' is outside the theme, the plugins and the folders Easy Fields reads.', 2 );
			return array();
		}
		if ( 'field.php' === basename( $file ) ) {
			$fields[] = $file;
			continue;
		}
		$parent = dirname( $folder );
		$namespace       = $known[ $parent ] ?? ( null !== under( $folder, $themes ) && function_exists( 'get_template' ) ? \UnleashWP\Fields\block_namespace( get_template() ) : \UnleashWP\Fields\block_namespace( \UnleashWP\Fields\plugin_slug( $parent ) ) );
		$blocks[ $file ] = array( $namespace, is_file( $folder . '/render.php' ) ? $folder . '/render.php' : null );
	}
	$looked = array(
		'folders'       => count( $blocks ),
		'field_folders' => count( array_unique( $fields ) ),
	);
	$out    = array();
	$names  = array();
	foreach ( $blocks as $file => $entry ) {
		$out = array_merge( $out, block_file( (string) $file, $entry[0], $entry[1], $names ) );
	}
	return array_merge( $out, field_files( array_values( array_unique( $fields ) ), $found ) );
}

// realpath( '' ) is the working folder, so an empty theme must not count as a root.
function theme_dir( string $getter ): string {
	$dir = function_exists( $getter ) ? (string) $getter() : '';
	return '' === $dir ? '' : (string) realpath( $dir );
}

/** @param list<string> $roots real paths */
function under( string $path, array $roots ): ?string {
	foreach ( $roots as $root ) {
		if ( '' !== $root && str_starts_with( $path . '/', rtrim( $root, '/' ) . '/' ) ) {
			return $root;
		}
	}
	return null;
}

function real_or( string $path ): string {
	$real = realpath( $path );
	return false === $real ? $path : $real;
}

/** @return array{value?:mixed,threw?:true,printed?:string,skipped?:string,registered?:true} */
function read( string $file ): array {
	$read = \UnleashWP\Fields\folder_reads()[ real_or( $file ) ] ?? array();
	if ( array_key_exists( 'value', $read ) || isset( $read['threw'] ) ) {
		return $read;
	}
	return \UnleashWP\Fields\run_folder_file( $file );
}

/** What reading the file itself gave; without an array there is nothing more to check. */
function read_problems( string $file, array $read ): array {
	$code = $read['skipped'] ?? match ( true ) {
		isset( $read['threw'] )               => 'folder_file_threw',
		! is_array( $read['value'] ?? null ) => 'folder_bad_return',
		isset( $read['printed'] )             => 'folder_file_printed',
		default                               => null,
	};
	return null === $code ? array() : with_file( \UnleashWP\Fields\short_path( $file ), array( \UnleashWP\Fields\folder_problem( $code, $file, 'folder_file_printed' === $code ? $read['printed'] : '' ) ) );
}

function registered( string $name ): bool {
	return class_exists( '\WP_Block_Type_Registry' ) && \WP_Block_Type_Registry::get_instance()->is_registered( $name );
}

function with_file( string $file, array $problems ): array {
	return array_map( static fn( array $p ): array => array( 'file' => $file ) + $p, $problems );
}

/** @param array<string,true> $names block names of the folders checked so far, not taken */
function block_file( string $file, string $namespace, ?string $render, array &$names ): array {
	$short = \UnleashWP\Fields\short_path( $file );
	$read  = read( $file );
	$args  = $read['value'] ?? null;
	$first = read_problems( $file, $read );
	if ( ! is_array( $args ) ) {
		return $first;
	}
	// An extension registers no block, so there is no name to take.
	if ( array_key_exists( \UnleashWP\Fields\EXTENDS_KEY, $args ) ) {
		$out = array_merge( $first, with_file( $short, validate\block( $args ) ) );
		if ( null !== $render ) {
			$out[] = array( 'file' => \UnleashWP\Fields\short_path( $render ) ) + \UnleashWP\Fields\render_unused_problem();
		}
		return $out;
	}
	$name = is_string( $args['name'] ?? null ) ? $args['name'] : $namespace . '/' . basename( dirname( $file ) );
	if ( 1 !== preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#D', $name ) ) {
		return array_merge( $first, with_file( $short, array( \UnleashWP\Fields\folder_problem( 'folder_bad_name', $file, $name ) ) ) );
	}
	if ( isset( $names[ $name ] ) || ( ! isset( $read['registered'] ) && registered( $name ) ) ) {
		return array_merge( $first, with_file( $short, array( \UnleashWP\Fields\folder_problem( 'folder_name_taken', $file, $name ) ) ) );
	}
	$names[ $name ] = true;
	$theirs         = \UnleashWP\Fields\theme_render_folder( $args, $name );
	$made_for       = $args[ \UnleashWP\Fields\THEME_RENDER_KEY ] ?? null;
	unset( $args[ \UnleashWP\Fields\THEME_RENDER_KEY ] );
	if ( null !== $theirs && null !== \UnleashWP\Fields\child_file( $theirs, 'render.php' ) ) {
		$render = $theirs . '/render.php';
		$old    = \UnleashWP\Fields\theme_render_old( $made_for, $render );
		$first  = null === $old ? $first : array_merge( $first, with_file( \UnleashWP\Fields\short_path( $render ), array( $old ) ) );
		unset( $args['render_callback'] );
	}
	if ( null !== $render && ! isset( $args['render_callback'] ) ) {
		$args['render_callback'] = \UnleashWP\Fields\render_file( $render );
	}
	$out = array_merge( $first, with_file( $short, validate\block( array( 'name' => $name ) + $args ) ) );
	return null === $render || ! is_array( $args['easy_fields'] ?? null ) ? $out : array_merge( $out, render_file( $render, $short, $args['easy_fields'] ) );
}

function render_file( string $render, string $short, array $fields ): array {
	$out = array();
	foreach ( \UnleashWP\Fields\render_check\file( $render, $fields ) as $p ) {
		$out[] = array( 'file' => str_starts_with( $p['path'], 'easy_fields.' ) ? $short : \UnleashWP\Fields\short_path( $render ) ) + $p;
	}
	return $out;
}

/** @param list<string> $files the field.php files to say problems of */
function field_files( array $files, array $found ): array {
	$by_type = array();
	foreach ( $found['fields'] as $entry ) {
		$by_type[ $entry['post_type'] ][ $entry['key'] ] = $entry['file'];
	}
	$asked = array();
	$out   = array();
	foreach ( $files as $file ) {
		// Said by itself: a parent theme's field of the same key takes its place in the group.
		$code = \UnleashWP\Fields\skip_code( $file );
		if ( null !== $code ) {
			$out = array_merge( $out, read_problems( $file, array( 'skipped' => $code ) ) );
			continue;
		}
		$type_dir = dirname( $file, 2 );
		foreach ( \UnleashWP\Fields\listed( $type_dir ) as $sibling ) {
			if ( is_file( $sibling . '/field.php' ) ) {
				$by_type[ basename( $type_dir ) ][ basename( $sibling ) ] ??= $sibling . '/field.php';
			}
		}
		$by_type[ basename( $type_dir ) ][ basename( dirname( $file ) ) ] = $file;
		$asked[ $file ]                                                  = true;
	}
	foreach ( $by_type as $members ) {
		$group = array();
		foreach ( $members as $key => $file ) {
			$read = read( $file );
			if ( isset( $asked[ $file ] ) ) {
				$out = array_merge( $out, read_problems( $file, $read ) );
			}
			if ( ! is_array( $read['value'] ?? null ) ) {
				continue;
			}
			// "order" belongs to the folder loader, which takes it out before the field is read.
			$group[ (string) $key ] = array_diff_key( $read['value'], array( 'order' => 0 ) );
		}
		foreach ( validate\group( $group ) as $problem ) {
			$key = owner( $problem['path'], array_keys( $group ) );
			if ( null !== $key && isset( $asked[ $members[ $key ] ] ) ) {
				$out[] = array( 'file' => \UnleashWP\Fields\short_path( $members[ $key ] ) ) + $problem;
			}
		}
	}
	return $out;
}

function owner( string $path, array $keys ): ?string {
	$best = null;
	foreach ( $keys as $key ) {
		$key = (string) $key;
		if ( ( $path === $key || str_starts_with( $path, $key . '.' ) || str_starts_with( $path, $key . '[' ) ) && strlen( $key ) > strlen( (string) $best ) ) {
			$best = $key;
		}
	}
	return $best;
}

/** @param array<string,true> $folder_blocks names of folder blocks that were not taken, so registered from there */
function code( array $folder_blocks, array &$looked ): array {
	$out     = array();
	$looked += array(
		'code'    => 0,
		'skipped' => array(),
		'groups'  => 0,
	);
	if ( class_exists( '\WP_Block_Type_Registry' ) ) {
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $type ) {
			$name = (string) $type->name;
			if ( isset( $folder_blocks[ $name ] ) ) {
				continue;
			}
			// Registration took "edit_mode" and "inner_blocks" off the args, so they are handed to the check again.
			$mode  = \UnleashWP\Fields\edit_modes()[ $name ] ?? null;
			$inner = \UnleashWP\Fields\inner_blocks()[ $name ] ?? null;
			// "help" or "toolbar" alone draw a block of core types too, which no marker shows.
			if ( null === $mode && null === $inner && ! isset( \UnleashWP\Fields\recorded()[ $name ] ) && ! ours( is_array( $type->attributes ) ? $type->attributes : array() ) ) {
				$by_hand = hand_settings( $type );
				if ( array() !== $by_hand ) {
					++$looked['code'];
					$out = array_merge( $out, with_file( 'block:' . $name, $by_hand ) );
					continue;
				}
				if ( ! str_starts_with( $name, 'core/' ) ) {
					$looked['skipped'][] = $name;
				}
				continue;
			}
			++$looked['code'];
			$args = array(
				'name'            => $name,
				'attributes'      => $type->attributes,
				'supports'        => is_array( $type->supports ) ? $type->supports : array(),
				'render_callback' => $type->render_callback,
			) + ( null === $mode ? array() : array( 'edit_mode' => $mode ) ) + ( null === $inner ? array() : array( 'inner_blocks' => $inner ) );
			$out  = array_merge( $out, with_file( 'block:' . $name, validate\block( $args ) ) );
		}
	}
	foreach ( \UnleashWP\Fields\post_groups() as $post_type => $groups ) {
		foreach ( $groups as $name => $group ) {
			if ( \UnleashWP\Fields\FOLDERS_GROUP !== $name ) {
				++$looked['groups'];
				$out = array_merge( $out, with_file( 'group:' . $post_type . '/' . $name, validate\group( $group['fields'] ) ) );
			}
		}
	}
	foreach ( \UnleashWP\Fields\options_group_store() as $slug => $groups ) {
		foreach ( $groups as $name => $group ) {
			++$looked['groups'];
			$out = array_merge( $out, with_file( 'options:' . $slug . '/' . $name, validate\group( $group['fields'] ) ) );
		}
	}
	return $out;
}

/**
 * "help" or "toolbar" on an attribute written by hand: WordPress draws the field and reads neither.
 *
 * @return list<array<string,mixed>>
 */
function hand_settings( \WP_Block_Type $type ): array {
	$out = array();
	foreach ( empty( $type->supports['autoRegister'] ) || ! is_array( $type->attributes ) ? array() : $type->attributes as $key => $attribute ) {
		foreach ( array( 'help', 'toolbar' ) as $setting ) {
			if ( is_array( $attribute ) && ! empty( $attribute[ $setting ] ) ) {
				$out[] = validate\problem( 'attributes.' . $key . '.' . $setting, 'settings_without_fields', '"' . $setting . '" does nothing here, as WordPress draws the fields of this block', 'define the fields under "' . \UnleashWP\Fields\FIELDS_KEY . '"' );
			}
		}
	}
	return $out;
}

function ours( array $attributes ): bool {
	return \UnleashWP\Fields\content\ours( $attributes );
}

/**
 * Prints the front end HTML of a block with fields, as the render-preview ability draws it. A field left out shows
 * its default or a sample. Exit 1 on bad JSON, an unknown block or invalid attributes (one line per problem).
 *
 * ## OPTIONS
 *
 * <block>
 * : The block name, as wp easy-fields check or the list-blocks ability names it.
 *
 * [--attributes=<json>]
 * : The field values as a JSON object.
 *
 * ## EXAMPLES
 *
 *     wp easy-fields render acme/card --attributes='{"title":"Hello"}'
 *
 * @param list<string>        $args
 * @param array<string,mixed> $assoc
 */
function render( array $args, array $assoc ): void {
	$json  = $assoc['attributes'] ?? '{}';
	$name  = (string) $args[0];
	$attrs = is_string( $json ) ? json_decode( $json, true ) : null;
	if ( ! is_array( $attrs ) || ! str_starts_with( ltrim( (string) $json ), '{' ) ) {
		\WP_CLI::error( '--attributes is no JSON object: give it as \'{"field":"value"}\'.' );
		return;
	}
	$attributes = \UnleashWP\Fields\block_attributes( $name );
	if ( ! ours( $attributes ) ) {
		\WP_CLI::error( 'There is no block "' . $name . '" with fields. Run wp easy-fields check to see the blocks.' );
		return;
	}
	$problems = array();
	foreach ( $attrs as $key => $value ) {
		$key = (string) $key;
		$problems = array_merge(
			$problems,
			isset( $attributes[ $key ] )
				? \UnleashWP\Fields\content\judge( (array) $attributes[ $key ], $value, 'attributes.' . $key, 'block "' . $name . '", field "' . $key . '"', true, true )
				: array( validate\problem( 'attributes.' . $key, 'unknown_field', 'block "' . $name . '" has no field "' . $key . '"', 'use a field the block defines' ) )
		);
	}
	foreach ( $problems as $p ) {
		\WP_CLI::line( 'block:' . $name . ':' . $p['path'] . ' ' . $p['code'] . ' ' . $p['message'] . ( '' === $p['hint'] ? '' : ' (' . $p['hint'] . ')' ) );
	}
	if ( array() !== $problems ) {
		\WP_CLI::halt( 1 );
		return;
	}
	// The preview lives in the Easy Fields plugin, not in a vendored library.
	if ( ! function_exists( '\EasyFields\Abilities\render_preview' ) ) {
		\WP_CLI::error( 'Rendering needs the Easy Fields plugin to be active.' );
		return;
	}
	$html = \EasyFields\Abilities\render_preview( array( 'block' => $name, 'values' => $attrs ) );
	// The ability's messages point to other abilities, so a shell user gets the shell command.
	if ( is_wp_error( $html ) ) {
		\WP_CLI::error(
			match ( $html->get_error_code() ) {
				'easy_fields_unknown_block' => 'The block "' . $name . '" has no render callback. Add render.php to its folder or a render_callback to its registration.',
				'easy_fields_render_threw' => 'Rendering "' . $name . '" failed. Run wp easy-fields check and read the notices.',
				'easy_fields_too_many_keys' => 'Too many fields were given. Give at most ' . \EasyFields\Abilities\KEYS_MAX . ' fields, keys up to 64 characters.',
				'easy_fields_reply_too_large' => 'The output is too large. Use shorter values.',
				default => $html->get_error_message(),
			}
		);
		return;
	}
	\WP_CLI::line( (string) $html['html'] );
}

/**
 * Prints the starting files of a block, of fields, of an options page or of a field type, or writes them.
 *
 * ## OPTIONS
 *
 * <what>
 * : block, fields, options-page or field-type.
 *
 * <name>
 * : The block ("acme/card"), the post type, the menu slug or the field type ("acme/stars").
 *
 * [--title=<title>]
 * : The title of the block or of the options page.
 *
 * [--fields=<fields>]
 * : "photo:image,claim:string" or a JSON list of { name, type, label, ... }. wp easy-fields check names the types.
 *
 * [--data-type=<type>]
 * : Of a field type: string (default), integer, number or boolean.
 *
 * [--dir=<folder>]
 * : Write the files below this folder, such as your theme. A file that exists is never touched. Without it they are printed.
 *
 * ## EXAMPLES
 *
 *     wp easy-fields scaffold block acme/card --title="Card" --fields="photo:image,claim:string"
 *     wp easy-fields scaffold fields page --fields="lead:textarea" --dir=wp-content/themes/my-theme
 *
 * @param list<string>        $args
 * @param array<string,mixed> $assoc
 */
function scaffold( array $args, array $assoc ): void {
	$name  = (string) ( $args[1] ?? '' );
	$title = $assoc['title'] ?? null;
	$list  = field_words( $assoc['fields'] ?? null );
	$makes = array(
		'block'        => static fn(): array => \UnleashWP\Fields\scaffold\block( array( 'name' => $name, 'title' => $title ?? ucfirst( str_replace( '-', ' ', (string) substr( (string) strrchr( '/' . $name, '/' ), 1 ) ) ), 'fields' => $list, 'namespace' => function_exists( 'get_template' ) ? \UnleashWP\Fields\block_namespace( get_template() ) : 'theme' ) ),
		'fields'       => static fn(): array => \UnleashWP\Fields\scaffold\fields( array( 'post_type' => $name, 'fields' => $list ) ),
		'options-page' => static fn(): array => \UnleashWP\Fields\scaffold\options_page( array( 'menu_slug' => $name, 'page_title' => $title ?? ucfirst( str_replace( '-', ' ', $name ) ), 'fields' => $list ) ),
		'field-type'   => static fn(): array => \UnleashWP\Fields\scaffold\field_type( array( 'name' => $name, 'data_type' => $assoc['data-type'] ?? 'string' ) ),
	);
	$make = $makes[ $args[0] ?? '' ] ?? null;
	if ( null === $make || 2 !== count( $args ) || array() !== array_diff_key( $assoc, array_flip( array( 'title', 'fields', 'data-type', 'dir' ) ) ) ) {
		\WP_CLI::error( 'Say what to make and its name: wp easy-fields scaffold block|fields|options-page|field-type <name> [--title=] [--fields=] [--data-type=] [--dir=].', 2 );
		return;
	}
	$made = $make();
	foreach ( $made['problems'] as $p ) {
		\WP_CLI::line( ( '' === $p['path'] ? '' : $p['path'] . ' ' ) . $p['code'] . ' ' . $p['message'] . ( '' === $p['hint'] ? '' : ' (' . $p['hint'] . ')' ) );
	}
	if ( array() !== $made['problems'] ) {
		\WP_CLI::halt( 1 );
		return;
	}
	if ( ! isset( $assoc['dir'] ) ) {
		foreach ( $made['files'] as $file ) {
			\WP_CLI::line( '=== ' . $file['path'] );
			\WP_CLI::line( $file['content'] );
		}
		return;
	}
	$dir = is_string( $assoc['dir'] ) ? realpath( $assoc['dir'] ) : false;
	if ( false === $dir || ! is_dir( $dir ) ) {
		\WP_CLI::error( 'The folder of --dir does not exist.', 2 );
		return;
	}
	// All or nothing: half a block beside someone's own file helps nobody.
	foreach ( $made['files'] as $file ) {
		if ( file_exists( $dir . '/' . $file['path'] ) || is_link( $dir . '/' . $file['path'] ) ) {
			\WP_CLI::error( $file['path'] . ' exists already, so nothing was written. Choose another name or folder.', 1 );
			return;
		}
	}
	foreach ( $made['files'] as $file ) {
		$path = $dir . '/' . $file['path'];
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a developer's own shell, as wp scaffold.
		if ( ! wp_mkdir_p( dirname( $path ) ) || false === file_put_contents( $path, $file['content'] ) ) {
			\WP_CLI::error( $file['path'] . ' could not be written.', 1 );
			return;
		}
		\WP_CLI::line( 'Wrote ' . $file['path'] );
	}
}

/** @return mixed a list of fields; what is no list goes on as it is, and the scaffold says what is wrong */
function field_words( mixed $words ): mixed {
	if ( ! is_string( $words ) ) {
		return null === $words ? array() : $words;
	}
	if ( str_starts_with( ltrim( $words ), '[' ) ) {
		return json_decode( $words, true );
	}
	$out = array();
	foreach ( array_filter( array_map( 'trim', explode( ',', $words ) ), 'strlen' ) as $word ) {
		$parts = array_map( 'trim', explode( ':', $word, 2 ) );
		$out[] = array( 'name' => $parts[0], 'type' => $parts[1] ?? 'string' );
	}
	return $out;
}

if ( class_exists( '\WP_CLI' ) ) {
	\WP_CLI::add_command( 'easy-fields check', __NAMESPACE__ . '\\command' );
	\WP_CLI::add_command( 'easy-fields render', __NAMESPACE__ . '\\render' );
	\WP_CLI::add_command( 'easy-fields scaffold', __NAMESPACE__ . '\\scaffold' );
}
