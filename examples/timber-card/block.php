<?php
// The card again, rendered by a Twig template in a Timber theme.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'name'        => 'acme/timber-card',
	'title'       => 'Timber card',
	'category'    => 'design',
	'easy_fields' => array(
		'image' => array( 'type' => 'image', 'label' => 'Image', 'size' => 'medium' ),
		'title' => array( 'type' => 'string', 'label' => 'Title' ),
		'url'   => array( 'type' => 'link', 'label' => 'Link' ),
	),
);
