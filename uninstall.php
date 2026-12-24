<?php
// Deletes only what is rebuilt on demand; field values stay, and with them easy_fields_screen_field_types: it keeps a
// value of a removed field from being cleaned as another type.

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$easy_fields_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $easy_fields_sites as $easy_fields_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $easy_fields_site );
	}
	delete_option( 'easy_fields_folders' );
	delete_option( 'easy_fields_folders_older' );
	delete_option( 'easy_fields_multilingual' );
	delete_option( 'easy_fields_screen_groups' );
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
