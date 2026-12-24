<?php
// Boxes: a heading and a row of boxes, each an ordinary group the author fills with blocks.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$acme_box = array(
	'core/group',
	array(),
	array(
		array( 'core/heading', array( 'level' => 3, 'placeholder' => 'Title of the box' ) ),
		array( 'core/paragraph', array( 'placeholder' => 'Text of the box' ) ),
	),
);

return array(
	'name'         => 'acme/boxes',
	'title'        => 'Boxes',
	'category'     => 'design',
	'easy_fields'  => array(
		'title'   => array( 'type' => 'string', 'label' => 'Title' ),
		'columns' => array( 'type' => 'integer', 'label' => 'Boxes per row', 'default' => 3, 'minimum' => 1, 'maximum' => 4 ),
	),
	'inner_blocks' => array(
		'allowed_blocks' => array( 'core/group' ),
		'template'       => array( $acme_box, $acme_box, $acme_box ),
	),
);
