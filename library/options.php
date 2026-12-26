<?php
// Options pages. Each is an admin page in core's menu whose fields
// are stored as options named "<post_id>_<name>" ("options_<name>" by default); a composite type stores more keys under that name.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared by every UnleashWP plugin; the newest bundled copy is elected
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const OPTIONS_SCRIPT = 'unleashwp-fields-options';

const OPTIONS_ROUTE = 'unleashwp-fields/v1';

// Core's own options (from populate_options()) are never allowed as a field's option, because a user who may edit posts could change them.
const CORE_OPTIONS = array( 'siteurl', 'home', 'blogname', 'blogdescription', 'users_can_register', 'admin_email', 'start_of_week', 'use_balanceTags', 'use_smilies', 'require_name_email', 'comments_notify', 'posts_per_rss', 'rss_use_excerpt', 'mailserver_url', 'mailserver_login', 'mailserver_pass', 'mailserver_port', 'default_category', 'default_comment_status', 'default_ping_status', 'default_pingback_flag', 'posts_per_page', 'date_format', 'time_format', 'links_updated_date_format', 'comment_moderation', 'moderation_notify', 'permalink_structure', 'rewrite_rules', 'hack_file', 'blog_charset', 'moderation_keys', 'active_plugins', 'category_base', 'ping_sites', 'comment_max_links', 'gmt_offset', 'default_email_category', 'recently_edited', 'template', 'stylesheet', 'comment_registration', 'html_type', 'use_trackback', 'default_role', 'db_version', 'uploads_use_yearmonth_folders', 'upload_path', 'blog_public', 'default_link_category', 'show_on_front', 'tag_base', 'show_avatars', 'avatar_rating', 'upload_url_path', 'thumbnail_size_w', 'thumbnail_size_h', 'thumbnail_crop', 'medium_size_w', 'medium_size_h', 'avatar_default', 'large_size_w', 'large_size_h', 'image_default_link_type', 'image_default_size', 'image_default_align', 'close_comments_for_old_posts', 'close_comments_days_old', 'thread_comments', 'thread_comments_depth', 'page_comments', 'comments_per_page', 'default_comments_page', 'comment_order', 'sticky_posts', 'widget_categories', 'widget_text', 'widget_rss', 'uninstall_plugins', 'timezone_string', 'page_for_posts', 'page_on_front', 'default_post_format', 'link_manager_enabled', 'finished_splitting_shared_terms', 'site_icon', 'medium_large_size_w', 'medium_large_size_h', 'wp_page_for_privacy_policy', 'show_comments_cookies_opt_in', 'admin_email_lifespan', 'disallowed_keys', 'comment_previously_approved', 'auto_plugin_theme_update_emails', 'auto_update_core_dev', 'auto_update_core_minor', 'auto_update_core_major', 'wp_force_deactivated_plugins', 'wp_attachment_pages_enabled', 'wp_notes_notify', 'wp_random_base', 'wp_user_roles', 'cron', 'recovery_keys', 'initial_db_version', 'fresh_site', 'can_compress_scripts', 'auth_key', 'auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'theme_switched', 'recently_activated', 'active_sitewide_plugins' );

// What a saved field leaves in "_<option>".
const OPTION_MARK = 'easy_fields_';

// Filter args: ( $owned, $reference, $option ). A plugin says which further references mark a value as this field's.
const OWNED_FILTER = 'unleashwp_fields_option_owned';

function option_owned( string $reference, string $option ): bool {
	// Earlier versions wrote field_uwpf_.
	if ( str_starts_with( $reference, OPTION_MARK ) || str_starts_with( $reference, 'field_uwpf_' ) ) {
		return true;
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, unleashwp_fields_option_owned
	return true === apply_filters( OWNED_FILTER, false, $reference, $option );
}

/** @return array<string,true> core's options and the settings registered so far, as a set */
function core_options(): array {
	global $wpdb;
	// The roles are stored under the table prefix, so each site of a network has its own.
	$roles = is_object( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) ? array( $wpdb->get_blog_prefix() . 'user_roles' ) : array();
	$set   = array_fill_keys( array_merge( CORE_OPTIONS, $roles ), true );
	return function_exists( 'get_registered_settings' ) ? $set + array_fill_keys( array_keys( get_registered_settings() ), true ) : $set;
}

/**
 * Returns "core", "taken" (another field's option or stored key; $known maps name => its composite handlers) or null.
 * It runs on init, so it makes no query.
 *
 * @param array<string,callable>|null                $handlers this field's composite handlers
 * @param array<string,array<string,callable>|null> $known
 */
function option_conflict( string $option, ?array $handlers, array $known, ?array $core = null ): ?string {
	$core = $core ?? core_options();
	if ( isset( $core[ $option ] ) ) {
		return 'core';
	}
	foreach ( null === $handlers ? array() : $core as $name => $yes ) {
		if ( claims( $handlers, $option, (string) $name ) ) {
			return 'core';
		}
	}
	if ( array_key_exists( $option, $known ) ) {
		return 'taken';
	}
	return null === key_clash( $option, $handlers, $known ) ? null : 'taken';
}

/**
 * @param array<string,callable>|null $handlers
 * @return array<string,array<string,callable>|null> every field's option name => its composite handlers, built up as fields register
 */
function known_options( ?string $option = null, ?array $handlers = null, bool $reset = false ): array {
	static $known = array();
	if ( $reset ) {
		$known = array();
	}
	if ( null !== $option ) {
		$known[ $option ] = $handlers;
	}
	return $known;
}

/**
 * Returns "core", "foreign" (a value or stored keys without a reference "_<option>" that option_owned() knows), or null.
 *
 * @param array<string,callable>|null $handlers
 * @param array<string,mixed>         $snap option_names()
 */
function option_lock( string $option, ?array $handlers, array $snap, array $core ): ?string {
	if ( isset( $core[ $option ] ) ) {
		return 'core';
	}
	if ( array_key_exists( $option, $snap ) ) {
		$reference = $snap[ '_' . $option ] ?? null;
		return is_string( $reference ) && option_owned( $reference, $option ) ? null : 'foreign';
	}
	foreach ( $snap as $other => $value ) {
		if ( claims( $handlers, $option, (string) $other ) ) {
			return 'foreign';
		}
	}
	return null;
}

// The first read of an options post_id fetches the options and references of all its fields at once instead of one by one.
function prime_options( string $post_id ): void {
	static $primed = array();
	if ( isset( $primed[ $post_id ] ) || ! function_exists( 'wp_prime_option_caches' ) ) {
		return;
	}
	$names = array();
	foreach ( options_pages() as $slug => $page ) {
		if ( $page['post_id'] !== $post_id ) {
			continue;
		}
		foreach ( array_keys( page_fields( (string) $slug ) ) as $name ) {
			$names[] = option_name( $post_id, (string) $name );
			$names[] = option_name( $post_id, (string) $name, true );
		}
	}
	// Nothing can be fetched before the fields are registered, so a later read tries again.
	if ( array() !== $names ) {
		$primed[ $post_id ] = true;
		wp_prime_option_caches( array_values( array_unique( $names ) ) );
	}
}

/** @return array<string,true|string>|null the options of a post_id by name: true, or a reference's value; null when the query failed */
function option_names( string $post_id ): ?array {
	global $wpdb;
	if ( ! is_object( $wpdb ) ) {
		return array();
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- core has no read of options by prefix.
	$found = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, IF(option_name LIKE %s, option_value, NULL) AS reference FROM {$wpdb->options} WHERE option_name = %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_' ) . '%', $post_id, $wpdb->esc_like( $post_id . '_' ) . '%', $wpdb->esc_like( '_' . $post_id . '_' ) . '%' ), ARRAY_A );
	// Core answers a failed query with an empty list too, so only last_error tells them apart.
	if ( ! is_array( $found ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
		return null;
	}
	$out = array();
	foreach ( $found as $row ) {
		$out[ (string) $row['option_name'] ] = null === $row['reference'] ? true : (string) $row['reference'];
	}
	return $out;
}

/** @return array<string,string> field name => option_lock(), or "unread" for each when the database did not answer */
function options_locked( string $slug ): array {
	$page = options_pages()[ $slug ];
	$snap = option_names( $page['post_id'] );
	// Whose values these are is unknown, so none is shown or written.
	if ( null === $snap ) {
		return array_fill_keys( array_keys( page_fields( $slug ) ), 'unread' );
	}
	$core = core_options();
	$keys = page_references( $slug );
	$out  = array();
	foreach ( page_fields( $slug ) as $name => $field ) {
		$lock = option_lock( option_name( $page['post_id'], (string) $name ), composite( $field ), isset( $keys[ $name ] ) ? array() : $snap, $core );
		if ( null !== $lock ) {
			$out[ $name ] = $lock;
		}
	}
	return $out;
}

/**
 * @param array<string,mixed>|null $page
 * @return array<string,array<string,mixed>> menu slug => page
 */
function options_pages( ?array $page = null, bool $reset = false ): array {
	static $pages = array();
	if ( $reset ) {
		$pages = array();
	}
	if ( null !== $page && ! isset( $pages[ $page['menu_slug'] ] ) ) {
		$pages[ $page['menu_slug'] ] = $page;
	}
	return $pages;
}

/** @param string|list<array{path:string,code:string,message:string,hint:string}> $problem */
function report_options( string $slug, string $key, $problem ): void {
	if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG || ! function_exists( '_doing_it_wrong' ) ) {
		return;
	}
	$problem = is_array( $problem ) ? implode( '; ', array_unique( array_map( __NAMESPACE__ . '\\validate\\text', $problem ) ) ) : $problem;
	_doing_it_wrong( 'easy_fields_register_options_page', esc_html( sprintf( 'Easy Fields: options page "%1$s"%2$s: %3$s.', $slug, '' === $key ? '' : ', field "' . $key . '"', $problem ) ), '' );
}

// The post_id of an options page. "option" is treated as "options", and a post, term or user ID is not an options page.
function options_post_id( $post_id ): ?string {
	if ( 'option' === $post_id ) {
		return 'options';
	}
	if ( ! is_string( $post_id ) || 1 !== preg_match( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D', $post_id ) || 1 === preg_match( '/^(block_|widget_|[a-z_]+_[0-9]+$)/D', $post_id ) ) {
		return null;
	}
	return $post_id;
}

/** @param array<string,mixed> $args page arguments; null when they do not check out */
function register_options_page( array $args ): ?string {
	$title = is_string( $args['page_title'] ?? null ) ? $args['page_title'] : '';
	$menu  = is_string( $args['menu_title'] ?? null ) && '' !== $args['menu_title'] ? $args['menu_title'] : $title;
	$slug  = is_string( $args['menu_slug'] ?? null ) ? $args['menu_slug'] : '';
	$page  = array(
		'page_title'  => $title,
		'menu_title'  => $menu,
		'menu_slug'   => $slug,
		'parent_slug' => is_string( $args['parent_slug'] ?? null ) ? $args['parent_slug'] : '',
		// Site settings belong to admins unless the page says otherwise.
		'capability'  => is_string( $args['capability'] ?? null ) && '' !== $args['capability'] ? $args['capability'] : 'manage_options',
		'post_id'     => options_post_id( $args['post_id'] ?? 'options' ),
		'autoload'    => (bool) ( $args['autoload'] ?? false ),
		'redirect'    => (bool) ( $args['redirect'] ?? true ),
		'position'    => is_numeric( $args['position'] ?? null ) ? (float) $args['position'] : null,
		'icon_url'    => is_string( $args['icon_url'] ?? null ) ? $args['icon_url'] : '',
	);
	$problem = null;
	if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{1,100}$/D', $slug ) ) {
		$problem = 'needs a "menu_slug" of letters, digits, "_" and "-"';
	} elseif ( null === $page['post_id'] ) {
		$problem = '"post_id" must name options (such as "options"), not a post, term or user';
	} elseif ( 1 !== preg_match( '#^[A-Za-z0-9_.?=&/-]{0,200}$#D', $page['parent_slug'] ) ) {
		$problem = '"parent_slug" is no menu slug';
	} elseif ( isset( options_pages()[ $slug ] ) ) {
		$problem = 'registered twice; the first registration stays';
	}
	if ( null !== $problem ) {
		report_options( $slug, '', $problem );
		return null;
	}
	options_pages( $page );
	return $slug;
}

/**
 * @param array<string,array<string,mixed>>                          $fields shaped like block attributes
 * @param array{title?:string,name?:string,references?:array<string,string>} $args
 * @return list<string> the keys registered
 */
function register_options_group( string $slug, array $fields, array $args = array() ): array {
	$page = options_pages()[ $slug ] ?? null;
	if ( null === $page ) {
		report_options( $slug, '', 'register the page before its fields' );
		return array();
	}
	$built  = field_attributes( $fields );
	$fields = $built['fields'];
	foreach ( $built['issues'] as $key => $problems ) {
		if ( ! kept_field( $fields[ $key ] ?? null ) ) {
			report_options( $slug, (string) $key, $problems );
		}
	}
	$taken = array();
	foreach ( options_pages() as $other => $settings ) {
		if ( $settings['post_id'] === $page['post_id'] ) {
			$taken += page_fields( (string) $other );
		}
	}
	$accepted = array();
	$known    = known_options();
	$core     = core_options();
	foreach ( $fields as $key => $field ) {
		$key     = (string) $key;
		$problem = null;
		if ( ! valid_meta_key( $key ) ) {
			$problem = 'the key must start with a letter and hold only letters, digits, "_" and "-"';
		} elseif ( ( isset( $taken[ $key ] ) && $taken[ $key ] !== $field ) || isset( $accepted[ $key ] ) ) {
			// The same field on a second page with the same post_id shares its value.
			$problem = 'another field of post_id "' . $page['post_id'] . '" has this name; the first stays';
		} elseif ( ! kept_field( $field ) && ( ! is_array( $field ) || ! in_array( $field['type'] ?? null, ATTRIBUTE_TYPES, true ) ) ) {
			$problem = 'needs "type" => one of "' . implode( '", "', ATTRIBUTE_TYPES ) . '"';
		} elseif ( ! isset( $taken[ $key ] ) ) {
			$conflict = option_conflict( option_name( $page['post_id'], $key ), composite( $field ), $known, $core );
			$problem  = null === $conflict ? null : 'its option "' . option_name( $page['post_id'], $key ) . '" is ' . array(
				'core'  => 'one of WordPress core',
				'taken' => 'that of another field, or one of its stored keys',
			)[ $conflict ];
		}
		if ( null !== $problem ) {
			report_options( $slug, $key, $problem );
			continue;
		}
		$accepted[ $key ] = $field;
		$known[ option_name( $page['post_id'], $key ) ] = composite( $field );
		known_options( option_name( $page['post_id'], $key ), composite( $field ) );
	}
	if ( array() === $accepted ) {
		return array();
	}
	foreach ( conditions_issues( $accepted ) as $entry ) {
		report_options( $slug, $entry['key'], validate\with_outcome( $entry['problems'], 'the field shows always' ) );
	}
	$references = array();
	foreach ( is_array( $args['references'] ?? null ) ? $args['references'] : array() as $key => $reference ) {
		if ( isset( $accepted[ $key ] ) && is_string( $reference ) && 1 === preg_match( '/^[A-Za-z0-9_]{1,106}$/D', $reference ) ) {
			$references[ $key ] = $reference;
		}
	}
	$name = is_string( $args['name'] ?? null ) && valid_name( $args['name'] ) ? $args['name'] : 'group-' . ( count( options_group_store()[ $slug ] ?? array() ) + 1 );
	options_group_store(
		$slug,
		array(
			'name'       => $name,
			'title'      => is_string( $args['title'] ?? null ) ? $args['title'] : '',
			'fields'     => $accepted,
			'references' => $references,
			'layout'     => $built['sections'],
		)
	);
	return array_keys( $accepted );
}

/**
 * @param array<string,mixed>|null $group
 * @return array<string,array<string,array<string,mixed>>> menu slug => group name => group
 */
function options_group_store( ?string $slug = null, ?array $group = null, bool $reset = false ): array {
	static $groups = array();
	if ( $reset ) {
		$groups = array();
	}
	if ( null !== $slug && null !== $group ) {
		$groups[ $slug ][ $group['name'] ] = $group;
	}
	return $groups;
}

/** @return array<string,array<string,mixed>> field name => definition, for every group of the page */
function page_fields( string $slug ): array {
	$out = array();
	foreach ( options_group_store()[ $slug ] ?? array() as $group ) {
		$out += $group['fields'];
	}
	return $out;
}

/** @return array<string,string> field name => field key */
function page_references( string $slug ): array {
	$out = array();
	foreach ( options_group_store()[ $slug ] ?? array() as $group ) {
		$out += $group['references'];
	}
	return $out;
}

/** @return array<string,mixed>|null the field from any page with this post_id */
function options_field( string $post_id, string $name ): ?array {
	foreach ( options_pages() as $slug => $page ) {
		if ( $page['post_id'] === $post_id && isset( page_fields( (string) $slug )[ $name ] ) ) {
			return page_fields( (string) $slug )[ $name ];
		}
	}
	return null;
}

/** @return array<string,array<string,mixed>> the fields of the group that holds $name, which are the ones its conditions may refer to */
function option_group_of( string $post_id, string $name ): array {
	foreach ( options_pages() as $slug => $page ) {
		foreach ( $page['post_id'] === $post_id ? options_group_store()[ $slug ] ?? array() : array() as $group ) {
			if ( isset( $group['fields'][ $name ] ) ) {
				return $group['fields'];
			}
		}
	}
	return array();
}

/**
 * @param array<string,mixed> $field
 * @return mixed
 */
function stored_option_value( string $post_id, string $name, array $field ) {
	$composite = composite( $field );
	if ( null !== $composite ) {
		return ( $composite['read'] )( $post_id, $name ) ?? ( $field['default'] ?? null );
	}
	$raw = stored_raw( $post_id, $name );
	return null === $raw ? ( $field['default'] ?? null ) : typed( $raw, $field['type'] );
}

// The source that easy_fields_get() reads an options page's field from.
function option_source( string $post_id ): object {
	return (object) array( 'unleashwp_option' => $post_id );
}

/** @return array<string,mixed> per field, the value as REST returns a post's meta */
function options_values( string $slug, array $locked = array() ): array {
	$page = options_pages()[ $slug ];
	$out  = array();
	foreach ( page_fields( $slug ) as $name => $field ) {
		$name = (string) $name;
		// A value that belongs to another plugin or to core is never returned over REST, whoever asks.
		if ( isset( $locked[ $name ] ) ) {
			$out[ $name ] = null;
			continue;
		}
		$out[ $name ] = shown_now( $field, $page['post_id'], $name );
	}
	return $out;
}

/**
 * Checks every value before writing any, and fails with a 400 WP_Error if one is invalid. A value sent back as shown is
 * no write, and a field left out counts with what it shows: its stored value or its default.
 *
 * @param array<string,mixed> $values
 * @param list<string>|null   $skipped set to the hidden fields whose value was not valid, so not written
 * @param bool                $check_only check as a save does and write nothing, for a dry run
 * @return true|\WP_Error
 */
function save_options( string $slug, array $values, ?array $locked = null, ?array &$skipped = null, bool $check_only = false ) {
	$skipped = array();
	$page   = options_pages()[ $slug ];
	$fields = page_fields( $slug );
	$writes = array();
	$locked = $locked ?? options_locked( $slug );
	$unread = array_search( 'unread', $locked, true );
	if ( false !== $unread ) {
		return options_error( __( 'Nothing was saved because of a database error. Try again.', 'easy-fields' ), (string) $unread, 'unread' );
	}
	foreach ( $values as $name => $value ) {
		$name  = (string) $name;
		$field = $fields[ $name ] ?? null;
		if ( null === $field ) {
			/* translators: %s: the field's name */
			return options_error( sprintf( __( '%s is no field of this page.', 'easy-fields' ), $name ), $name );
		}
		if ( isset( $locked[ $name ] ) ) {
			if ( 'foreign' === $locked[ $name ] ) {
				/* translators: 1: the field's name, 2: the option's name */
				return options_error( sprintf( __( '%1$s is not written: the option %2$s exists without the reference that is stored with a field, so it may belong to another plugin. Seed values with easy_fields_update_option() instead of update_option(); to keep this one, delete the option and write it again that way. Delete it only if you are certain no other plugin uses it, and back it up first.', 'easy-fields' ), $name, option_name( $page['post_id'], $name ) ), $name, 'foreign' );
			}
			/* translators: %s: the field's name */
			return options_error( sprintf( __( '%s is stored where WordPress or another plugin keeps a value.', 'easy-fields' ), $name ), $name, $locked[ $name ] );
		}
		if ( untouched( $field, $page['post_id'], $name, $value ) ) {
			continue;
		}
		if ( ! editable( $field ) ) {
			$skipped[] = $name;
			continue;
		}
		// A field hidden by its own conditions or its tab's is never refused, because the form does not draw it.
		$siblings = option_group_of( $page['post_id'], $name );
		$read     = static fn( string $other ) => array_key_exists( $other, $values ) ? $values[ $other ] : ( isset( $siblings[ $other ] ) && ! isset( $locked[ $other ] ) ? rule_value( shown_now( $siblings[ $other ], $page['post_id'], $other ), $siblings[ $other ] ) : null );
		$stored   = stored_write_value( $field, $page['post_id'], $name );
		$asked    = field_asked( $field, $name, options_group_store()[ $slug ] ?? array(), $read );
		$composite = composite( $field );
		$refused   = null;
		$ready     = null;
		// Old data may stay empty, but a default that is shown is not empty.
		if ( ! value_empty( $value ) || ( $asked && ! ( value_empty( $stored ) && value_empty( shown_now( $field, $page['post_id'], $name ) ) ) ) ) {
			$checked = check_value( $field, $value, 'option', $name, $stored );
			$refused = is_wp_error( $checked ) ? options_error( $checked->get_error_message(), $name, (string) ( $checked->get_error_data()['reason'] ?? 'invalid' ) ) : null;
		}
		if ( null === $refused && null !== $composite ) {
			// The type answers null to skip, a text to refuse, or what its write needs.
			$ready   = ( $composite['prepare'] )( $page['post_id'], $name, $value );
			$refused = is_string( $ready ) ? options_error( $ready, $name ) : null;
		} elseif ( null === $refused && null !== $value && function_exists( 'rest_validate_value_from_schema' ) ) {
			if ( is_wp_error( rest_validate_value_from_schema( $value, meta_schema( $field ), $name ) ) ) {
				/* translators: %s: the field's name */
				$refused = options_error( sprintf( __( '%s does not hold a valid value.', 'easy-fields' ), $name ), $name );
			} else {
				// Core prepares a post's meta the same way, so a number arrives as the float that the stored value is shown as.
				$values[ $name ] = rest_sanitize_value_from_schema( $value, meta_schema( $field ), $name );
			}
		}
		if ( null !== $refused && $asked ) {
			return $refused;
		}
		if ( null !== $refused ) {
			$skipped[] = $name;
		} elseif ( null === $composite || null !== $ready ) {
			$writes[ $name ] = $ready;
		}
	}
	if ( $check_only ) {
		return true;
	}
	$written = array();
	foreach ( $writes as $name => $snap ) {
		$name  = (string) $name;
		$was   = stored_raw( $page['post_id'], $name );
		$field = $fields[ $name ];
		$composite = composite( $field );
		// An older handler answers true whatever happened.
		$stored    = null !== $composite ? false !== ( $composite['write'] )( $page['post_id'], $name, $values[ $name ] ?? null, $snap, $page['autoload'] ) : save_option_value( $page['post_id'], $name, $field, $values[ $name ], $page['autoload'] );
		if ( ! $stored ) {
			/* translators: %s: the field's name */
			return new \WP_Error( 'unleashwp_fields_not_saved', sprintf( __( 'WordPress could not store %s. Try again.', 'easy-fields' ), $name ), array( 'status' => 500, 'field' => $name, 'reason' => 'not_saved', 'written' => $written ) );
		}
		note_option( $slug, $name, null === $was );
		$written[] = $name;
	}
	return true;
}

/**
 * Writes one field of an options page from PHP (import, seed, WP-CLI) through the checks and the store of the page's save,
 * the reference included. No capability is asked: the caller runs code on the server, no request is served.
 *
 * @param mixed $value
 * @return true|\WP_Error
 */
function update_options_field( string $name, $value, string $post_id = 'options' ) {
	$id   = options_post_id( $post_id );
	$slug = null;
	foreach ( null === $id ? array() : options_pages() as $key => $page ) {
		if ( $page['post_id'] === $id && isset( page_fields( (string) $key )[ $name ] ) ) {
			$slug = (string) $key;
			break;
		}
	}
	if ( null === $slug ) {
		/* translators: %s: the field's name */
		return options_error( sprintf( __( '%s is no field of an options page.', 'easy-fields' ), $name ), $name, 'unknown' );
	}
	$saved = save_options( $slug, array( $name => $value ), null, $skipped );
	if ( true === $saved && in_array( $name, $skipped, true ) ) {
		/* translators: %s: the field's name */
		return options_error( sprintf( __( '%s was not written: its type cannot be written or the value is not valid.', 'easy-fields' ), $name ), $name );
	}
	return $saved;
}

// A field is found by its reference, and the next registration recognizes the option as a field's through it.
function note_option( string $slug, string $name, bool $new ): void {
	$page      = options_pages()[ $slug ];
	$reference = page_references( $slug )[ $name ] ?? ( $new ? OPTION_MARK . substr( md5( option_name( $page['post_id'], $name ) ), 0, 13 ) : null );
	if ( null !== $reference && null !== stored_raw( $page['post_id'], $name ) ) {
		add_option( option_name( $page['post_id'], $name, true ), $reference, '', $page['autoload'] );
	}
}

/**
 * Stores the default a caller sent on purpose. The form leaves it out, as it sends every field, also those nobody
 * touched; a caller that names one wants it to stay when the default in the code changes.
 *
 * @return bool false when the database kept nothing
 */
function store_default( string $slug, string $name, mixed $value ): bool {
	$page  = options_pages()[ $slug ];
	$field = page_fields( $slug )[ $name ] ?? null;
	if ( null === $field || in_array( $value, array( null, '', array() ), true ) || ( $field['default'] ?? null ) !== $value || null !== composite( $field ) || ! editable( $field ) || null !== stored_raw( $page['post_id'], $name ) || true !== check_value( $field, $value, 'option', $name, null ) ) {
		return true;
	}
	$done = save_option_value( $page['post_id'], $name, $field, $value, $page['autoload'] );
	note_option( $slug, $name, true );
	return $done;
}

// The field is included so the form can name it by its label in the user's language.
function options_error( string $message, string $field, string $reason = 'invalid' ): \WP_Error {
	return invalid_param( $field, $message, $message, array( 'field' => $field, 'reason' => $reason ) );
}

/**
 * @param array<string,mixed> $field
 * @param mixed               $value
 * @return bool false when the database kept what it had
 */
function save_option_value( string $post_id, string $name, array $field, $value, bool $autoload ): bool {
	// An empty value deletes the option, as core deletes a post's meta when it receives null.
	$stored = stored_raw( $post_id, $name );
	$items  = null === $value ? null : kept_items( $field, $stored, $value );
	$clean  = null === $value ? null : ( is_array( $items ) ? $items : sanitize_field( $field, $value ) );
	if ( KEEP_STORED === $clean ) {
		return true;
	}
	if ( null === $clean ) {
		if ( null !== $stored ) {
			drop_stored( $post_id, $name );
			return null === stored_raw( $post_id, $name );
		}
		return true;
	}
	// update_option() also answers false for an unchanged value, so what is stored now decides.
	return put_stored( $post_id, $name, stored_form( $clean ), $autoload ) || same_value( stored_raw( $post_id, $name ), stored_form( $clean ) );
}

function options_can( string $slug ): bool {
	$page = options_pages()[ $slug ] ?? null;
	return null !== $page && function_exists( 'current_user_can' ) && current_user_can( $page['capability'] );
}

function options_routes(): void {
	register_rest_route(
		OPTIONS_ROUTE,
		'/options/(?P<page>[A-Za-z0-9_-]{1,100})',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => static function ( \WP_REST_Request $request ) {
					return options_answer( (string) $request['page'], options_locked( (string) $request['page'] ) );
				},
				'permission_callback' => static fn( \WP_REST_Request $request ) => options_can( (string) $request['page'] ),
			),
			array(
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\\options_rest_save',
				'permission_callback' => static fn( \WP_REST_Request $request ) => options_can( (string) $request['page'] ),
				'args'                => array(
					'values' => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			),
		)
	);
}

/**
 * @param array<string,string> $locked
 * @return array{values:object,locked:object,unshown:list<string>} unshown: fields whose stored value the form cannot show
 */
function options_answer( string $slug, array $locked ): array {
	$values  = options_values( $slug, $locked );
	$page    = options_pages()[ $slug ];
	$unshown = array_filter( array_map( 'strval', array_keys( array_diff_key( $values, $locked ) ) ), static fn( string $name ): bool => null === $values[ $name ] && null !== stored_raw( $page['post_id'], $name ) );
	return array(
		'values'  => (object) $values,
		'locked'  => (object) $locked,
		'unshown' => array_values( $unshown ),
	);
}

/** @return array<string,mixed>|\WP_Error */
function options_rest_save( \WP_REST_Request $request ) {
	$slug   = (string) $request['page'];
	$locked = options_locked( $slug );
	$saved  = save_options( $slug, (array) $request['values'], $locked, $skipped );
	return is_wp_error( $saved ) ? $saved : options_answer( $slug, $locked ) + array( 'skipped' => $skipped );
}

// Core's menu: a top page with redirect opens its first sub page.
function options_menu(): void {
	$pages = options_pages();
	$first = array();
	foreach ( $pages as $slug => $page ) {
		if ( isset( $pages[ $page['parent_slug'] ] ) && ! isset( $first[ $page['parent_slug'] ] ) ) {
			$first[ $page['parent_slug'] ] = (string) $slug;
		}
	}
	foreach ( $pages as $slug => $page ) {
		$slug   = (string) $slug;
		$render = static fn() => render_options_page( $slug );
		if ( '' === $page['parent_slug'] ) {
			$top = $page['redirect'] && isset( $first[ $slug ] ) ? $first[ $slug ] : $slug;
			add_menu_page( $page['page_title'], $page['menu_title'], $page['capability'], $top, $top === $slug ? $render : '__return_null', '' === $page['icon_url'] ? 'dashicons-admin-generic' : $page['icon_url'], $page['position'] );
			continue;
		}
		$parent = $page['parent_slug'];
		if ( isset( $pages[ $parent ] ) && '' === $pages[ $parent ]['parent_slug'] && $pages[ $parent ]['redirect'] ) {
			$parent = $first[ $parent ];
		}
		add_submenu_page( $parent, $page['page_title'], $page['menu_title'], $page['capability'], $slug, $render, null === $page['position'] ? null : (int) $page['position'] );
	}
}

// The script draws the form, and the heading comes from core.
function render_options_page( string $slug ): void {
	$page = options_pages()[ $slug ] ?? null;
	if ( null === $page || ! options_can( $slug ) ) {
		return;
	}
	echo '<div class="wrap"><h1>' . esc_html( $page['page_title'] ) . '</h1><hr class="wp-header-end"><div id="unleashwp-options"></div></div>';
}

/**
 * @param array<string,array<string,mixed>> $fields
 * @return list<array<string,mixed>> the fields as a form script draws them
 */
function form_descriptors( array $fields ): array {
	$out = array();
	foreach ( $fields as $name => $field ) {
		$resolved = resolve_field( $field );
		$options  = $resolved['options'];
		if ( null !== $resolved['type'] && array() === $resolved['problems'] ) {
			$ignored = array();
			$options = editor_options( $resolved['type'], $options, $ignored );
		}
		$out[] = array(
			'name'           => (string) $name,
			'type'           => array() === $resolved['problems'] ? $resolved['component'] : '',
			'label'          => is_string( $field['label'] ?? null ) ? $field['label'] : (string) $name,
			'help'           => is_string( $resolved['options']['help'] ?? null ) ? $resolved['options']['help'] : '',
			'options'        => (object) with_lists( $options ),
			'attribute_type' => $field['type'],
			'conditions'     => readable_conditions( $field, (string) $name, $fields ),
		);
	}
	return $out;
}

/** @return list<array<string,mixed>> each group, with its fields as the form draws them */
function options_form( string $slug ): array {
	$out = array();
	foreach ( options_group_store()[ $slug ] ?? array() as $group ) {
		$out[] = array(
			'title'    => $group['title'],
			'fields'   => form_descriptors( $group['fields'] ),
			'sections' => $group['layout'] ?? array(),
		);
	}
	return $out;
}

/** The slug of our page on this screen, or ''. */
function options_screen( string $hook ): string {
	$found = '';
	foreach ( array_map( 'strval', array_keys( options_pages() ) ) as $slug ) {
		if ( strlen( $slug ) > strlen( $found ) && str_ends_with( $hook, '_page_' . $slug ) ) {
			$found = $slug;
		}
	}
	return $found;
}

/**
 * The scripts and styles the controls of these fields need on a core admin screen.
 *
 * @param array<string,array<string,mixed>> $fields
 * @return object the editor settings the form hands to the block editor, such as the colour palettes
 */
function form_assets( array $fields ): object {
	// The controls of these fields' types; every type only for a script that depends on the controls handle.
	editor_assets( $fields );
	add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\form_controls_assets', 999 );
	wp_enqueue_style( 'wp-components' );
	wp_enqueue_style( UI );
	// Media and rich text fields open core's media library and editor, as in the post editor. A form without such a field loads neither.
	if ( function_exists( 'wp_enqueue_media' ) && needs_media_library( $fields ) ) {
		enqueue_media_library();
	}
	if ( function_exists( 'wp_enqueue_editor' ) && holds_component( $fields, EDITOR_COMPONENTS ) ) {
		wp_enqueue_editor();
	}
	// Core's colour and link controls bring their look in the block editor's own style.
	if ( holds_component( $fields, array( 'color', 'link' ) ) ) {
		wp_enqueue_style( 'wp-block-editor' );
	}
	// As core gives the block editor its palettes; a form without a color field goes without.
	return (object) ( holds_component( $fields, array( 'color' ) ) ? array( 'color' => wp_get_global_settings( array( 'color' ) ) ) : array() );
}

function options_assets( string $hook = '' ): void {
	$slug = options_screen( $hook );
	if ( '' === $slug || ! options_can( $slug ) ) {
		return;
	}
	$asset = asset( 'options' );
	wp_register_script( OPTIONS_SCRIPT, base_url( 'build/options.js' ), array_merge( array( SCRIPT ), $asset['dependencies'] ), $asset['version'], true );
	$fields   = page_fields( $slug );
	$features = form_assets( $fields );
	// After the scripts of the types: drawn before them, a field stays a plain input on a slow line.
	wp_enqueue_script( OPTIONS_SCRIPT );
	$json     = wp_json_encode(
		array(
			'path'     => '/' . OPTIONS_ROUTE . '/options/' . $slug,
			'groups'   => options_form( $slug ),
			'features' => $features,
		),
		JSON_HEX_TAG | JSON_HEX_AMP
	);
	wp_add_inline_script( OPTIONS_SCRIPT, 'window.unleashwp = window.unleashwp || {}; window.unleashwp.optionsPage = ' . ( false === $json ? 'null' : $json ) . ';', 'before' );
}

function options_hooks(): void {
	add_action( 'admin_menu', __NAMESPACE__ . '\\options_menu' );
	add_action( 'rest_api_init', __NAMESPACE__ . '\\options_routes' );
	add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\options_assets' );
}
