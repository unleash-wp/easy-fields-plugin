<?php
// The short guide for assistants, served by easy-fields/get-guide, and its example calls, which wrong input points to.

declare(strict_types=1);

namespace EasyFields\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const GUIDE_FILE = __DIR__ . '/llms.txt';

function guide_text(): string {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of this plugin.
	return is_readable( GUIDE_FILE ) ? (string) file_get_contents( GUIDE_FILE ) : '';
}

/**
 * The example call of each ability, from the guide's last section, so the guide and the errors show the same.
 *
 * @return array<string,array<string,mixed>> ability name => input
 */
function examples(): array {
	static $out = null;
	if ( null !== $out ) {
		return $out;
	}
	$out = array();
	preg_match_all( '/^(easy-fields\/[a-z-]+)\s+(\{.*\})\s*$/m', guide_text(), $lines, PREG_SET_ORDER );
	foreach ( $lines as $line ) {
		$input = json_decode( $line[2], true );
		if ( is_array( $input ) ) {
			$out[ $line[1] ] = $input;
		}
	}
	return $out;
}

/** @return array<string,mixed> */
function get_guide( $input = null ): array {
	$text = guide_text();
	return array(
		'guide' => $text,
		'words' => str_word_count( $text ),
	);
}

/**
 * An input refusal of ours carries the input the ability takes and an example that passes, so the next call is
 * a fix, not a guess.
 *
 * @param mixed $result
 * @return mixed
 */
function with_example( $result, string $ability, array $schema ) {
	if ( ! is_wp_error( $result ) ) {
		return $result;
	}
	$data   = $result->get_error_data();
	$data   = is_array( $data ) ? $data : array();
	$status = (int) ( $data['status'] ?? 0 );
	if ( 400 !== $status && 404 !== $status ) {
		return $result;
	}
	$example = examples()[ $ability ] ?? null;
	$result->add_data(
		$data + array(
			'expected' => $schema,
			'example'  => null === $example ? (object) array() : (object) $example,
		)
	);
	return $result;
}
