<?php
// Field groups and blocks with fields that the theme or a plugin registered. To look at only: they change in the code.

declare(strict_types=1);

namespace EasyFields\Screen;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Where a file belongs.
 *
 * @return array{0:string,1:string}|null the name of the theme or plugin, and the path inside it
 */
function place_of( string $file ): ?array {
	static $plugins = null;
	$plugins ??= get_plugins() + get_mu_plugins();
	$file      = wp_normalize_path( $file );
	foreach ( array( get_stylesheet() => get_stylesheet_directory(), get_template() => get_template_directory() ) as $theme => $dir ) {
		// A linked theme folder runs under its real path.
		foreach ( array( $dir, (string) realpath( $dir ) ) as $root ) {
			$root = trailingslashit( wp_normalize_path( $root ) );
			if ( '/' !== $root && str_starts_with( $file, $root ) ) {
				return array( (string) wp_get_theme( $theme )->get( 'Name' ), substr( $file, strlen( $root ) ) );
			}
		}
	}
	// Resolves a linked plugin folder too.
	$path = plugin_basename( $file );
	$slug = explode( '/', $path )[0];
	foreach ( $plugins as $main => $data ) {
		if ( $main === $path || ( str_contains( $path, '/' ) && str_starts_with( $main, $slug . '/' ) ) ) {
			return array( (string) $data['Name'], $main === $path ? basename( $path ) : substr( $path, strlen( $slug ) + 1 ) );
		}
	}
	return null;
}

/** @return array{0:string,1:string}|null */
function source_of( string $block ): ?array {
	$folder = \UnleashWP\Fields\folder_blocks()[ $block ] ?? null;
	foreach ( null === $folder ? block_notes()[ $block ][1] ?? array() : array( $folder ) as $file ) {
		$place = str_starts_with( wp_normalize_path( $file ), wp_normalize_path( dirname( __DIR__ ) ) . '/' ) ? null : place_of( $file );
		if ( null !== $place ) {
			return $place;
		}
	}
	return null;
}

/** @return list<array{name:string,kind:string,places:string,fields:string,source:array{0:string,1:string}|null}> */
function from_code(): array {
	$out    = array();
	$labels = static fn( array $fields ): string => implode( ', ', array_map( static fn( $key, $field ): string => is_string( $field['label'] ?? null ) && '' !== $field['label'] ? $field['label'] : (string) $key, array_keys( $fields ), $fields ) );
	$places = array();
	foreach ( \UnleashWP\Fields\found_folders()['fields'] ?? array() as $entry ) {
		$place = place_of( dirname( $entry['file'], 2 ) );
		$places[ $entry['post_type'] ][ implode( ' ', $place ?? array() ) ] = $place;
	}
	$groups = array();
	foreach ( \UnleashWP\Fields\post_groups() as $post_type => $by_name ) {
		foreach ( $by_name as $name => $group ) {
			if ( 1 !== preg_match( '/^screen-\d+$/D', (string) $name ) ) {
				// The folders of a theme and a plugin make one group: then no single source is right.
				$from     = \UnleashWP\Fields\FOLDERS_GROUP === $name ? $places[ $post_type ] ?? array() : array();
				$groups[] = array( $name, $group, get_post_type_object( (string) $post_type )->labels->name ?? (string) $post_type, 1 === count( $from ) ? reset( $from ) : null );
			}
		}
	}
	foreach ( \UnleashWP\Fields\options_group_store() as $slug => $by_name ) {
		foreach ( $by_name as $name => $group ) {
			$groups[] = array( $name, $group, \UnleashWP\Fields\options_pages()[ $slug ]['menu_title'] ?? (string) $slug, null );
		}
	}
	foreach ( $groups as list( $name, $group, $where, $source ) ) {
		if ( array() !== $group['fields'] ) {
			$out[] = array(
				'name'   => '' === $group['title'] ? (string) $name : $group['title'],
				'kind'   => __( 'Field group', 'easy-fields' ),
				'places' => $where,
				'fields' => $labels( $group['fields'] ),
				'source' => $source,
			);
		}
	}
	$blocks = array();
	foreach ( block_notes() as $block => $note ) {
		$blocks[ $block ] = array( __( 'Block', 'easy-fields' ), $note[0], source_of( $block ) );
	}
	foreach ( \UnleashWP\Fields\extended_blocks() as $block => $extension ) {
		$fields = is_array( $extension['fields'] ) ? \UnleashWP\Fields\field_attributes( $extension['fields'] )['fields'] : array();
		// Only the fields that made it onto the block.
		$fields = array_intersect_key( $fields, array_flip( $extension['added'] ) );
		if ( isset( $blocks[ $block ] ) ) {
			$blocks[ $block ][1] += $fields;
		} else {
			$blocks[ $block ] = array( __( 'Extended block', 'easy-fields' ), $fields, null );
		}
	}
	foreach ( $blocks as $block => list( $kind, $fields, $source ) ) {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $block );
		if ( null === $type || array() === $fields ) {
			continue;
		}
		$out[] = array(
			'name'   => '' === (string) $type->title ? $block : (string) $type->title,
			'kind'   => $kind,
			'places' => $block,
			'fields' => $labels( $fields ),
			'source' => $source,
		);
	}
	return $out;
}

function tools_page(): void {
	$columns = array(
		'name'   => __( 'Name', 'easy-fields' ),
		'kind'   => __( 'Type', 'easy-fields' ),
		'places' => __( 'Used in', 'easy-fields' ),
		'fields' => __( 'Fields', 'easy-fields' ),
		'source' => __( 'Source', 'easy-fields' ),
	);
	$rows    = from_code();
	echo '<div class="wrap easy-fields-tools"><div class="easy-fields-tools__bar"><h1>' . esc_html__( 'Tools', 'easy-fields' ) . '</h1>';
	printf(
		'<nav class="easy-fields-tools__tabs" aria-label="%1$s"><a href="%2$s" aria-current="page">%3$s</a></nav></div><hr class="wp-header-end"><div class="easy-fields-tools__body">',
		esc_attr__( 'Tools', 'easy-fields' ),
		esc_url( admin_url( 'edit.php?post_type=' . POST_TYPE . '&page=' . TOOLS_PAGE ) ),
		esc_html__( 'Registered', 'easy-fields' )
	);
	if ( array() === $rows ) {
		echo '<div class="easy-fields-tools__card easy-fields-tools__empty"><span class="dashicons dashicons-editor-code" aria-hidden="true"></span><p>' . esc_html__( 'Your theme and plugins have not registered any fields.', 'easy-fields' ) . '</p></div></div></div>';
		return;
	}
	echo '<p>' . esc_html__( 'These fields come from the code of your theme or plugins, so you can view them here but not change them.', 'easy-fields' ) . '</p>';
	// Core's classes and toggle button, so the table folds on a phone as every list does.
	echo '<div class="easy-fields-tools__card"><table class="wp-list-table widefat fixed"><thead><tr>';
	foreach ( $columns as $key => $label ) {
		printf( '<th scope="col" class="manage-column column-%1$s%2$s">%3$s</th>', esc_attr( $key ), 'name' === $key ? ' column-primary' : '', esc_html( $label ) );
	}
	echo '</tr></thead><tbody>';
	foreach ( $rows as $row ) {
		echo '<tr><th scope="row" class="column-name column-primary"><strong>' . esc_html( $row['name'] ) . '</strong><button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'easy-fields' ) . '</span></button></th>';
		foreach ( array( 'kind', 'places', 'fields' ) as $key ) {
			// On a phone core gives a full line from the third cell on, as it expects a checkbox first.
			printf( '<td data-colname="%1$s" style="flex-basis:100%%">%2$s</td>', esc_attr( $columns[ $key ] ), esc_html( $row[ $key ] ) );
		}
		printf( '<td data-colname="%s">', esc_attr( $columns['source'] ) );
		if ( null === $row['source'] ) {
			esc_html_e( 'Theme or plugin', 'easy-fields' );
		} else {
			echo esc_html( $row['source'][0] ) . '<br><code>' . esc_html( $row['source'][1] ) . '</code>';
		}
		echo '</td></tr>';
	}
	echo '</tbody></table></div></div></div>';
}
