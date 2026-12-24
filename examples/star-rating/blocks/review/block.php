<?php
// Review: a quote and its star rating, the field type of acme-stars.php.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'name'        => 'acme/review',
	'title'       => 'Review',
	'category'    => 'text',
	'easy_fields' => array(
		'quote'  => array( 'type' => 'textarea', 'label' => 'Quote' ),
		'rating' => array( 'type' => 'acme/stars', 'label' => 'Rating', 'max' => 5 ),
	),
);
