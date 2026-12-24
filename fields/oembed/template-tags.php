<?php
// Template function for the types that give HTML.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a post may hold plus the frame of a core embed and the sizes of an image, for the types that print as given (rich text, embeds, images).
 *
 * @return array<string,array<string,bool|array<string,list<string>>>>
 */
function easy_fields_printed_html(): array {
	$allowed           = wp_kses_allowed_html( 'post' );
	$allowed['iframe'] = array_fill_keys(
		array( 'src', 'width', 'height', 'title', 'class', 'frameborder', 'allow', 'allowfullscreen', 'loading', 'sandbox', 'security', 'scrolling', 'marginwidth', 'marginheight', 'data-secret', 'referrerpolicy' ),
		true
	);
	// Core hides the frame of an embedded post until it has loaded. This one style and no other: a frame laid over the page would take its clicks.
	$allowed['iframe']['style'] = array( 'values' => array( 'position: absolute;visibility: hidden' ) );
	// Core adds these to its own img tag, but wp_kses_post() takes them away, and a phone then loads the large file.
	$allowed['img'] = ( $allowed['img'] ?? array() ) + array_fill_keys( array( 'srcset', 'sizes', 'decoding', 'fetchpriority' ), true );
	return $allowed;
}
