<?php
// Call to action: the button link shows only while "Show button" is on.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$acme_when_on = array( array( array( 'field' => 'show_button', 'operator' => '==', 'value' => '1' ) ) );

return array(
	'name'        => 'acme/cta',
	'title'       => 'Call to action',
	'category'    => 'design',
	'easy_fields' => array(
		'heading'     => array( 'type' => 'string', 'label' => 'Heading' ),
		'show_button' => array( 'type' => 'true_false', 'label' => 'Show button' ),
		'button_url'  => array( 'type' => 'link', 'label' => 'Button link', 'with_title' => true, 'conditions' => $acme_when_on ),
	),
);
