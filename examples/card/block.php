<?php
// Card: an image and a title that links.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'name'        => 'acme/card',
	'title'       => 'Card',
	'category'    => 'design',
	'easy_fields' => array(
		'image' => array( 'type' => 'image', 'label' => 'Image', 'size' => 'medium' ),
		'title' => array( 'type' => 'string', 'label' => 'Title' ),
		'url'   => array( 'type' => 'link', 'label' => 'Link' ),
	),
);
