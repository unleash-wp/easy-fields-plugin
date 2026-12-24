<?php
// Hands the block to views/card.twig; put that file into the theme's views folder.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
if ( ! class_exists( '\\Timber\\Timber' ) || ! function_exists( 'easy_fields_get' ) ) {
	return;
}
\Timber\Timber::render(
	'card.twig',
	array(
		'block'   => $block,
		'wrapper' => get_block_wrapper_attributes(),
	)
);
