<?php
// A rendered page reduced to what a reader meets: headings, links, buttons, images and elements left empty.

declare(strict_types=1);

namespace EasyFields\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const OUTLINE_MAX = 500;

// Elements a visitor reads; one with neither text nor media inside is empty.
const OUTLINE_TEXT = array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'li', 'figcaption', 'blockquote' );

const OUTLINE_MEDIA = array( 'img', 'svg', 'video', 'audio', 'iframe', 'picture', 'canvas', 'input', 'select', 'textarea', 'object', 'embed' );

/**
 * @return array{items:list<array<string,mixed>>,problems:list<array{path:string,code:string,message:string,hint:string}>,truncated:bool}
 */
function outline( string $html ): array {
	$out = array(
		'items'    => array(),
		'problems' => array(),
		'truncated' => false,
	);
	if ( '' === trim( $html ) || ! class_exists( '\DOMDocument' ) ) {
		return $out;
	}
	$doc      = new \DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	$body = $doc->getElementsByTagName( 'body' )->item( 0 );
	if ( null === $body ) {
		return $out;
	}
	$index = 0;
	$walk  = static function ( \DOMNode $node ) use ( &$walk, &$out, &$index ): void {
		foreach ( $node->childNodes as $child ) {
			if ( ! $child instanceof \DOMElement ) {
				continue;
			}
			$tag = strtolower( $child->tagName );
			if ( in_array( $tag, array( 'script', 'style', 'template', 'noscript' ), true ) ) {
				continue;
			}
			$item = outline_item( $child, $tag );
			if ( null !== $item ) {
				$at = (string) $index++;
				if ( count( $out['items'] ) < OUTLINE_MAX ) {
					$out['items'][] = $item;
				} else {
					$out['truncated'] = true;
				}
				$problem = outline_problem( $item, $at );
				if ( null !== $problem ) {
					$out['problems'][] = $problem;
				}
				if ( in_array( $tag, array( 'a', 'button', 'img' ), true ) || preg_match( '/^h[1-6]$/', $tag ) ) {
					continue;
				}
			}
			$walk( $child );
		}
	};
	$walk( $body );
	return $out;
}

/** @return array<string,mixed>|null */
function outline_item( \DOMElement $el, string $tag ): ?array {
	$text = outline_text( $el );
	if ( 1 === preg_match( '/^h[1-6]$/', $tag ) ) {
		// A logo image with alt text names its heading, as it names a link.
		return array(
			'tag'  => $tag,
			'text' => '' !== $text ? $text : outline_alts( $el ),
		);
	}
	if ( 'a' === $tag || 'button' === $tag ) {
		$item = array(
			'tag'  => $tag,
			'text' => '' !== $text ? $text : trim( $el->getAttribute( 'aria-label' ) . ' ' . $el->getAttribute( 'title' ) . ' ' . outline_alts( $el ) ),
		);
		if ( 'a' === $tag ) {
			$item['href'] = $el->getAttribute( 'href' );
			if ( '_blank' === strtolower( $el->getAttribute( 'target' ) ) ) {
				$item['new_tab'] = true;
			}
		}
		return $item;
	}
	if ( 'img' === $tag ) {
		return array(
			'tag' => 'img',
			'src' => $el->getAttribute( 'src' ),
			'alt' => $el->hasAttribute( 'alt' ) ? $el->getAttribute( 'alt' ) : null,
		);
	}
	if ( in_array( $tag, OUTLINE_TEXT, true ) && '' === $text && ! outline_has_media( $el ) ) {
		return array(
			'tag'   => $tag,
			'empty' => true,
		);
	}
	return null;
}

function outline_text( \DOMElement $el ): string {
	return trim( (string) preg_replace( '/\s+/u', ' ', str_replace( "\u{A0}", ' ', $el->textContent ) ) );
}

// The alt text of images in a link names it for a screen reader.
function outline_alts( \DOMElement $el ): string {
	$alts = array();
	foreach ( $el->getElementsByTagName( 'img' ) as $img ) {
		$alts[] = trim( $img->getAttribute( 'alt' ) );
	}
	return trim( implode( ' ', $alts ) );
}

function outline_has_media( \DOMElement $el ): bool {
	foreach ( OUTLINE_MEDIA as $tag ) {
		if ( $el->getElementsByTagName( $tag )->length > 0 ) {
			return true;
		}
	}
	return false;
}

/** @return array{path:string,code:string,message:string,hint:string}|null */
function outline_problem( array $item, string $at ): ?array {
	$path = 'items[' . $at . ']';
	// An anchor without href is a target to jump to, not a link.
	if ( in_array( $item['tag'], array( 'a', 'button' ), true ) && '' === $item['text'] && ( 'a' !== $item['tag'] || '' !== $item['href'] ) ) {
		return array(
			'path'    => $path,
			'code'    => 'a' === $item['tag'] ? 'link_no_text' : 'button_no_text',
			'message' => 'a' === $item['tag'] ? 'a link has no text, so it shows as an empty button or nothing at all' : 'a button has no text',
			'hint'    => 'fill the field that gives its text, or name it with aria-label',
		);
	}
	if ( 'img' === $item['tag'] && null === $item['alt'] ) {
		return array(
			'path'    => $path,
			'code'    => 'img_no_alt',
			'message' => 'an image has no alt attribute',
			'hint'    => 'give the image alt text in the media library, or alt="" when it is only decoration',
		);
	}
	if ( 'img' === $item['tag'] && '' === trim( (string) $item['src'] ) ) {
		return array(
			'path'    => $path,
			'code'    => 'img_no_src',
			'message' => 'an image has no address',
			'hint'    => 'choose the image again; its file may be deleted',
		);
	}
	if ( ! empty( $item['empty'] ) ) {
		return array(
			'path'    => $path,
			'code'    => 1 === preg_match( '/^h[1-6]$/', $item['tag'] ) ? 'heading_empty' : 'element_empty',
			'message' => 'an empty <' . $item['tag'] . '> is on the page',
			'hint'    => 'fill the field that gives its text, or leave the element out when the field is empty',
		);
	}
	if ( 1 === preg_match( '/^h[1-6]$/', $item['tag'] ) && '' === $item['text'] ) {
		return array(
			'path'    => $path,
			'code'    => 'heading_empty',
			'message' => 'an empty <' . $item['tag'] . '> is on the page',
			'hint'    => 'fill the field that gives its text, or leave the heading out when the field is empty',
		);
	}
	return null;
}
