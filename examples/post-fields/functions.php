<?php
// Post fields in PHP: a group in the post sidebar, stored as post meta.
// Without the plugin: skipped, saved meta stays.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'init',
	static function () {
		if ( ! function_exists( 'easy_fields_register_group' ) ) {
			return;
		}
		easy_fields_register_group(
			'post',
			array(
				'acme_source' => array( 'type' => 'link', 'label' => 'Source' ),
			),
			array( 'title' => 'Details' )
		);
	}
);
