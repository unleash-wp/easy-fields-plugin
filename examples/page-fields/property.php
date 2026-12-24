<?php
// Fields on a post type of your own: it needs show_in_rest and editor support, or the fields have no sidebar.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'init',
	static function () {
		register_post_type(
			'acme_property',
			array(
				'label'        => 'Properties',
				'public'       => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor', 'thumbnail' ),
			)
		);
		if ( ! function_exists( 'easy_fields_register_group' ) ) {
			return;
		}
		easy_fields_register_group(
			'acme_property',
			array(
				'acme_price' => array( 'type' => 'integer', 'label' => 'Price', 'minimum' => 0 ),
				'acme_rooms' => array( 'type' => 'number', 'label' => 'Rooms' ),
				'acme_city'  => array( 'type' => 'string', 'label' => 'City' ),
			),
			array( 'title' => 'Property' )
		);
	}
);
