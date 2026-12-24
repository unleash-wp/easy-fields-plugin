<?php
// A folder block's render.php checked against its fields. It is read as PHP tokens and never run.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields\render_check;

use UnleashWP\Fields\validate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const MAX_BYTES = 262144;

// Codes that point at something to look at, not an error. The check still exits 0 for them.
const NOTICES = array( 'field_not_rendered', 'render_skipped', 'new_tab_no_note', 'extension_render_unused', 'with_title_url_only', 'image_through_kses' );

const READERS = array( 'easy_fields_get', 'easy_field' );
const VALUES  = array( 'easy_fields_get', 'easy_field', 'easy_fields_get_option', 'easy_option_field' );
// Gone since 1.33.0; a render that calls one ends in a fatal error.
const REMOVED = array(
	'easy_field'        => 'easy_fields_get',
	'easy_option_field' => 'easy_fields_get_option',
);
const PRINTERS = array( 'printf', 'vprintf' );
// Calls whose result names a post, so easy_fields_get() reads post meta there, not the block.
const POST_SOURCES = array( 'get_the_id', 'get_post', 'get_queried_object', 'get_queried_object_id', 'get_option', 'url_to_postid', 'get_page_by_path', 'get_post_field', 'wp_get_post_parent_id' );

const ATTRS = '(?:"[^"]*"|\'[^\']*\'|[^>"\'])*';

/**
 * @param array<string,mixed> $fields the block's fields by name
 * @return list<array{path:string,code:string,message:string,hint:string}>
 */
function file( string $render, array $fields ): array {
	$size = is_file( $render ) ? filesize( $render ) : false;
	if ( false === $size ) {
		return array();
	}
	if ( $size > MAX_BYTES ) {
		return array( validate\problem( '', 'render_skipped', 'render.php is larger than ' . intdiv( MAX_BYTES, 1024 ) . ' KB and was not checked', 'split it into smaller files' ) );
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file, read as text.
	$all    = token_get_all( (string) file_get_contents( $render ) );
	$tokens = array_values(
		array_filter(
			$all,
			static fn( $t ): bool => ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
		)
	);
	$names   = array_map( 'strval', array_keys( $fields ) );
	$found = reads( $tokens, array( '$block' ), array( '$attributes' ), $names );
	$out   = $found['problems'];
	foreach ( $found['bare'] as $name => $at ) {
		if ( true === ( $fields[ $name ]['with_title'] ?? null ) && ! isset( $found['rich'][ $name ] ) ) {
			$out[] = validate\problem( (string) $at, 'with_title_url_only', 'easy_fields_get() gives the address of "' . $name . '" alone, the title is left out', "read the title too with easy_fields_get( '" . $name . "', \$block, array( 'format' => 'array' ) ), which gives url, title and target" );
		}
	}
	$used  = $found['used'];
	// A helper given the block reads fields too: they count where its source can be read, else nothing is said.
	$dynamic = $found['dynamic'];
	foreach ( $found['helpers'] as $helper ) {
		$read = helper( $tokens, $helper['name'], $helper['args'], $names );
		if ( null === $read ) {
			$dynamic = true;
			continue;
		}
		$used    += $read['used'];
		$dynamic  = $dynamic || $read['dynamic'] || array() !== $read['helpers'];
	}
	$out = array_merge( $out, unescaped( $tokens ), image_kses( $tokens, $fields ), markup( $all ) );
	usort( $out, static fn( array $a, array $b ): int => (int) $a['path'] <=> (int) $b['path'] );
	if ( ! $dynamic ) {
		foreach ( $names as $name ) {
			if ( ! isset( $used[ $name ] ) && ! array_key_exists( (string) ( $fields[ $name ]['type'] ?? '' ), validate\LAYOUT_OPTIONS ) ) {
				$out[] = validate\problem( 'easy_fields.' . $name, 'field_not_rendered', 'render.php never reads the field "' . $name . '"', 'print it in render.php, or remove it from easy_fields if no one needs it' );
			}
		}
	}
	return $out;
}

function literal( string $quoted ): string {
	return stripcslashes( substr( $quoted, 1, -1 ) );
}

/**
 * The fields some code reads. $blocks hold the block, $arrays its attributes; a read from a post or the options is
 * none of them. Each call given the whole block is a helper, a call that cannot be followed makes it dynamic.
 *
 * @param list<string> $blocks variable names
 * @param list<string> $arrays variable names
 * @param list<string> $names  the block's field names
 * @return array{used:array<string,true>,bare:array<string,int>,rich:array<string,true>,problems:list<array>,dynamic:bool,helpers:list<array{name:string,args:array<int,string>}>}
 */
function reads( array $tokens, array $blocks, array $arrays, array $names ): array {
	$used     = array();
	$problems = array();
	$dynamic  = false;
	$helpers  = array();
	$bare     = array();
	$rich     = array();
	$count    = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		if ( is_array( $t ) && in_array( $t[0], array( T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE ), true ) ) {
			$dynamic = true;
			continue;
		}
		if ( is_array( $t ) && T_VARIABLE === $t[0] ) {
			$at = in_array( $t[1], $blocks, true ) && is_array( $tokens[ $i + 1 ] ?? null ) && T_OBJECT_OPERATOR === $tokens[ $i + 1 ][0]
				&& 'attributes' === ( $tokens[ $i + 2 ][1] ?? '' ) ? $i + 3 : ( in_array( $t[1], $arrays, true ) ? $i + 1 : 0 );
			$key = $at > 0 && '[' === ( $tokens[ $at ] ?? null ) ? ( $tokens[ $at + 1 ] ?? null ) : null;
			if ( is_array( $key ) && T_CONSTANT_ENCAPSED_STRING === $key[0] ) {
				$used[ literal( $key[1] ) ] = true;
			} elseif ( is_array( $key ) && T_STRING === $key[0] && ']' === ( $tokens[ $at + 2 ] ?? null ) ) {
				// "$attributes[title]" inside a string names the key without quotes.
				$used[ $key[1] ] = true;
			} elseif ( $at > 0 && ( null !== $key || ! in_array( $tokens[ $i - 1 ] ?? null, array( '(', ',' ), true ) || $at > $i + 1 || ( is_array( $tokens[ $i - 2 ] ?? null ) && T_FOREACH === $tokens[ $i - 2 ][0] ) ) ) {
				// A key held in a variable, or the attributes copied, looped, unpacked or passed on: any field may be read.
				$dynamic = true;
			}
		}
		if ( call( $tokens, $i, array_keys( REMOVED ) ) ) {
			$old = strtolower( ltrim( $t[1], '\\' ) );
			if ( ! function_exists( $old ) ) {
				$problems[] = validate\problem( (string) $t[2], 'removed_function', $old . '() no longer exists, the block ends in a fatal error', 'call ' . REMOVED[ $old ] . '() with the same arguments' );
			}
		}
		if ( '(' === $t && $i > 0 ) {
			$given = given( $tokens, $i, array_merge( $blocks, $arrays ) );
			if ( array() !== $given ) {
				$callee = $tokens[ $i - 1 ];
				$before = $tokens[ $i - 2 ] ?? null;
				$named  = is_array( $callee ) && in_array( $callee[0], array( T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED ), true );
				$method = is_array( $before ) && in_array( $before[0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW ), true );
				if ( $named && ! $method && ! in_array( strtolower( ltrim( $callee[1], '\\' ) ), READERS, true ) ) {
					$helpers[] = array(
						'name' => strtolower( ltrim( $callee[1], '\\' ) ),
						'args' => $given,
					);
				} elseif ( ( $named && $method ) || ( is_array( $callee ) && T_VARIABLE === $callee[0] ) || ')' === $callee ) {
					$dynamic = true;
				}
			}
		}
		if ( ! call( $tokens, $i, READERS ) ) {
			continue;
		}
		$source = source( $tokens, $i + 1, $blocks );
		if ( 'other' === $source ) {
			continue;
		}
		$arg  = $tokens[ $i + 2 ] ?? null;
		$next = $tokens[ $i + 3 ] ?? null;
		if ( ! is_array( $arg ) || T_CONSTANT_ENCAPSED_STRING !== $arg[0] || ! in_array( $next, array( ',', ')' ), true ) ) {
			$dynamic = true;
			continue;
		}
		$name          = literal( $arg[1] );
		$used[ $name ] = true;
		// Two arguments: no way for the call to ask for more than the address of a link.
		if ( 'block' === $source ) {
			if ( 2 === count( arguments( $tokens, $i + 1 ) ) ) {
				$bare[ $name ] ??= $arg[2];
			} else {
				$rich[ $name ] = true;
			}
		}
		if ( 'block' === $source && ! in_array( $name, $names, true ) ) {
			$problems[] = validate\problem( (string) $arg[2], 'unknown_field', 'easy_fields_get() reads "' . $name . '", which the block does not define', rtrim( validate\suggest( $name, $names ) . 'use a name from easy_fields in block.php', ' ' ) );
		}
	}
	return array(
		'used'     => $used,
		'problems' => $problems,
		'dynamic'  => $dynamic,
		'helpers'  => $helpers,
		'bare'     => $bare,
		'rich'     => $rich,
	);
}

/**
 * The arguments of the call opened at $open that are one of $vars alone.
 *
 * @return array<int,string> argument position => variable name
 */
function given( array $tokens, int $open, array $vars ): array {
	$out = array();
	foreach ( arguments( $tokens, $open ) as $at => $arg ) {
		if ( 1 === count( $arg ) && is_array( $arg[0] ) && T_VARIABLE === $arg[0][0] && in_array( $arg[0][1], $vars, true ) ) {
			$out[ $at ] = $arg[0][1];
		}
	}
	return $out;
}

/** @return list<list<mixed>> the tokens of each argument of the call opened at $open */
function arguments( array $tokens, int $open ): array {
	$args  = array( array() );
	$depth = 0;
	$count = count( $tokens );
	for ( $i = $open + 1; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		if ( in_array( $t, array( '(', '[', '{' ), true ) || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			++$depth;
		} elseif ( in_array( $t, array( ')', ']', '}' ), true ) ) {
			if ( 0 === $depth-- ) {
				break;
			}
		} elseif ( ',' === $t && 0 === $depth ) {
			$args[] = array();
			continue;
		}
		$args[ count( $args ) - 1 ][] = $t;
	}
	return array() === $args[0] && 1 === count( $args ) ? array() : $args;
}

// Where easy_fields_get() reads from: the block, a post or the options ("other"), or a value not known here.
function source( array $tokens, int $open, array $blocks ): string {
	$arg   = arguments( $tokens, $open )[1] ?? array();
	$first = $arg[0] ?? null;
	if ( ! is_array( $first ) ) {
		return 'unknown';
	}
	if ( 1 === count( $arg ) && T_VARIABLE === $first[0] && in_array( $first[1], $blocks, true ) ) {
		return 'block';
	}
	$post = in_array( $first[0], array( T_LNUMBER, T_INT_CAST ), true )
		|| ( 1 === count( $arg ) && T_CONSTANT_ENCAPSED_STRING === $first[0] && 'options' === literal( $first[1] ) )
		|| ( T_VARIABLE === $first[0] && 1 === preg_match( '/^\$(post|.*_id$|id$)/i', $first[1] ) )
		|| ( in_array( $first[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) && in_array( strtolower( ltrim( $first[1], '\\' ) ), POST_SOURCES, true ) );
	return $post ? 'other' : 'unknown';
}

/**
 * The fields a helper reads, from its definition in render.php or, when loaded, in its own file. Null when that
 * cannot be read; a function of PHP itself reads none.
 *
 * @param array<int,string> $args argument position => the variable render.php gives
 * @return array{used:array<string,true>,problems:list<array>,dynamic:bool,helpers:list<array>}|null
 */
function helper( array $tokens, string $name, array $args, array $names ): ?array {
	$found = definition( $tokens, $name );
	if ( null === $found && function_exists( $name ) ) {
		$fn = new \ReflectionFunction( $name );
		if ( $fn->isInternal() ) {
			// extract() or array_keys() given the attributes whole may read any field; count() or the block, none.
			return array(
				'used'     => array(),
				'problems' => array(),
				'dynamic'  => in_array( '$attributes', $args, true ) && ! in_array( $name, array( 'count', 'sizeof', 'is_array', 'is_iterable', 'gettype' ), true ),
				'helpers'  => array(),
			);
		}
		$file = (string) $fn->getFileName();
		$size = is_file( $file ) ? filesize( $file ) : false;
		if ( false !== $size && $size <= MAX_BYTES ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file, read as text.
			$lines = array_slice( explode( "\n", (string) file_get_contents( $file ) ), (int) $fn->getStartLine() - 1, (int) $fn->getEndLine() - (int) $fn->getStartLine() + 1 );
			$found = definition( code( "<?php\n" . implode( "\n", $lines ) ), $name );
		}
	}
	if ( null === $found ) {
		return null;
	}
	$blocks = array();
	$arrays = array();
	foreach ( $args as $at => $var ) {
		if ( isset( $found['params'][ $at ] ) ) {
			if ( '$attributes' === $var ) {
				$arrays[] = $found['params'][ $at ];
			} else {
				$blocks[] = $found['params'][ $at ];
			}
		}
	}
	return reads( $found['body'], $blocks, $arrays, $names );
}

/** @return array{params:list<string>,body:list<mixed>}|null */
function definition( array $tokens, string $name ): ?array {
	$count = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		if ( ! is_array( $t ) || T_FUNCTION !== $t[0] || ! is_array( $tokens[ $i + 1 ] ?? null ) || strtolower( $tokens[ $i + 1 ][1] ) !== $name || '(' !== ( $tokens[ $i + 2 ] ?? null ) ) {
			continue;
		}
		$params = array();
		foreach ( arguments( $tokens, $i + 2 ) as $param ) {
			$vars     = array_values( array_filter( $param, static fn( $p ): bool => is_array( $p ) && T_VARIABLE === $p[0] ) );
			$params[] = is_array( $vars[0] ?? null ) ? $vars[0][1] : '';
		}
		$open = $i + 2;
		while ( $open < $count && '{' !== $tokens[ $open ] ) {
			++$open;
		}
		$depth = 0;
		for ( $end = $open; $end < $count; $end++ ) {
			$depth += in_array( $tokens[ $end ], array( '{' ), true ) || ( is_array( $tokens[ $end ] ) && in_array( $tokens[ $end ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ? 1 : ( '}' === $tokens[ $end ] ? -1 : 0 );
			if ( 0 === $depth ) {
				break;
			}
		}
		return array(
			'params' => $params,
			'body'   => array_slice( $tokens, $open, $end - $open + 1 ),
		);
	}
	return null;
}

/** @return list<mixed> the tokens of PHP code, without white space and comments */
function code( string $php ): array {
	return array_values(
		array_filter(
			token_get_all( $php ),
			static fn( $t ): bool => ! is_array( $t ) || ! in_array( $t[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
		)
	);
}

function call( array $tokens, int $i, array $functions ): bool {
	$t    = $tokens[ $i ];
	$prev = $tokens[ $i - 1 ] ?? null;
	return is_array( $t ) && in_array( $t[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true )
		&& in_array( strtolower( ltrim( $t[1], '\\' ) ), $functions, true ) && '(' === ( $tokens[ $i + 1 ] ?? null )
		&& ! ( is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ), true ) );
}

/**
 * Values inside any other call are not judged, because what that call returns is not known here.
 */
function unescaped( array $tokens ): array {
	$out     = array();
	$tainted = array();
	$count   = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		$op = $tokens[ $i + 1 ] ?? null;
		// Do not skip past the value: a closure in it may print.
		if ( is_array( $t ) && T_VARIABLE === $t[0] && ( '=' === $op || ( is_array( $op ) && T_CONCAT_EQUAL === $op[0] ) ) ) {
			$raw              = null !== raw( $tokens, $i + 2, statement_end( $tokens, $i + 2 ), array_keys( array_filter( $tainted ) ) );
			$tainted[ $t[1] ] = '=' === $op ? $raw : ( $raw || ! empty( $tainted[ $t[1] ] ) );
			continue;
		}
		if ( call( $tokens, $i, PRINTERS ) ) {
			$line = raw( $tokens, $i + 2, closing( $tokens, $i + 1 ), array_keys( array_filter( $tainted ) ) );
			if ( null !== $line ) {
				$out[] = unescaped_problem( $line );
			}
			continue;
		}
		if ( ! is_array( $t ) || ! in_array( $t[0], array( T_ECHO, T_PRINT, T_OPEN_TAG_WITH_ECHO ), true ) ) {
			continue;
		}
		$end  = statement_end( $tokens, $i + 1 );
		$line = raw( $tokens, $i + 1, $end, array_keys( array_filter( $tainted ) ) );
		if ( null !== $line ) {
			$out[] = unescaped_problem( $line );
		}
		$i = $end - 1;
	}
	return $out;
}

function unescaped_problem( int $line ): array {
	return validate\problem( (string) $line, 'unescaped_output', 'a field value is printed without escaping', 'wrap it in esc_html(), esc_attr() or esc_url(), or read it with array( "html" => true )' );
}

/**
 * The finished image of a field of the block that goes through wp_kses_post(), directly or by way of a variable.
 *
 * @param array<string,mixed> $fields the block's fields by name
 */
function image_kses( array $tokens, array $fields ): array {
	$out   = array();
	$vars  = array();
	$count = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		$t  = $tokens[ $i ];
		$op = $tokens[ $i + 1 ] ?? null;
		foreach ( rebound( $tokens, $i ) as $name ) {
			unset( $vars[ $name ] );
		}
		if ( is_array( $t ) && T_VARIABLE === $t[0] && ( '=' === $op || ( is_array( $op ) && T_CONCAT_EQUAL === $op[0] ) ) ) {
			$holds         = holds_image( array_slice( $tokens, $i + 2, statement_end( $tokens, $i + 2 ) - $i - 2 ), $vars, $fields );
			$vars[ $t[1] ] = $holds || ( '=' !== $op && ! empty( $vars[ $t[1] ] ) );
		} elseif ( call( $tokens, $i, array( 'wp_kses_post', 'wp_kses' ) ) ) {
			$args = arguments( $tokens, $i + 1 );
			$post = str_ends_with( strtolower( $t[1] ), 'wp_kses_post' ) || 'post' === literal( (string) ( $args[1][0][1] ?? '' ) );
			if ( $post && holds_image( $args[0] ?? array(), $vars, $fields ) ) {
				$out[] = validate\problem( (string) $t[2], 'image_through_kses', 'wp_kses_post() takes srcset and sizes away from the image, so a phone loads the large file', 'print it with wp_kses( $value, easy_fields_printed_html() )' );
			}
		}
	}
	return $out;
}

/** @return list<string> the variables that a foreach, a list or the parameters of a function at $i give another value */
function rebound( array $tokens, int $i ): array {
	$type = is_array( $tokens[ $i ] ) ? $tokens[ $i ][0] : $tokens[ $i ];
	$prev = $tokens[ $i - 1 ] ?? ';';
	// "[" opens a list only where a statement begins.
	if ( ! in_array( $type, array( T_AS, T_LIST, T_FUNCTION, T_FN, '[' ), true ) || ( '[' === $type && ! in_array( is_array( $prev ) ? $prev[0] : $prev, array( ';', '{', '}', T_OPEN_TAG ), true ) ) ) {
		return array();
	}
	$names = array();
	// "as" stands inside the brackets of its foreach.
	$depth = T_AS === $type ? 1 : 0;
	$count = count( $tokens );
	for ( $n = $i; $n < $count; $n++ ) {
		$t = $tokens[ $n ];
		if ( '(' === $t || '[' === $t ) {
			++$depth;
		} elseif ( ';' === $t || '{' === $t || ( ( ')' === $t || ']' === $t ) && 0 === --$depth ) ) {
			break;
		} elseif ( is_array( $t ) && T_VARIABLE === $t[0] ) {
			$names[] = $t[1];
		}
	}
	return '[' === $type && '=' !== ( $tokens[ $n + 1 ] ?? null ) ? array() : $names;
}

/**
 * Whether an expression gives the image itself. Within brackets, in a comparison and in a choice nothing is said.
 *
 * @param array<string,bool>  $vars   variables that hold one
 * @param array<string,mixed> $fields
 */
function holds_image( array $tokens, array $vars, array $fields ): bool {
	$found = false;
	$depth = 0;
	foreach ( $tokens as $i => $t ) {
		if ( '(' === $t || '[' === $t ) {
			++$depth;
		} elseif ( ')' === $t || ']' === $t ) {
			--$depth;
		} elseif ( 0 !== $depth ) {
			continue;
		} elseif ( '?' === $t || ( is_array( $t ) && in_array( $t[0], array( T_MATCH, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL ), true ) ) ) {
			return false;
		} elseif ( is_array( $t ) && T_VARIABLE === $t[0] ) {
			$found = $found || ! empty( $vars[ $t[1] ] );
		} elseif ( call( $tokens, $i, READERS ) && 'block' === source( $tokens, $i + 1, array( '$block' ) ) && html( $tokens, $i + 1 ) ) {
			$name  = $tokens[ $i + 2 ];
			$found = $found || ( is_array( $name ) && T_CONSTANT_ENCAPSED_STRING === $name[0] && 'image' === ( $fields[ literal( $name[1] ) ]['type'] ?? '' ) );
		}
	}
	return $found;
}

function closing( array $tokens, int $open ): int {
	$depth = 0;
	$count = count( $tokens );
	for ( $i = $open; $i < $count; $i++ ) {
		$depth += '(' === $tokens[ $i ] ? 1 : ( ')' === $tokens[ $i ] ? -1 : 0 );
		if ( 0 === $depth ) {
			return $i;
		}
	}
	return $count;
}

function statement_end( array $tokens, int $from ): int {
	$depth = 0;
	$count = count( $tokens );
	for ( $i = $from; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		if ( in_array( $t, array( '(', '[', '{' ), true ) || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			$depth++;
		} elseif ( in_array( $t, array( ')', ']', '}' ), true ) ) {
			$depth--;
		}
		if ( $depth <= 0 && ( ';' === $t || ( is_array( $t ) && T_CLOSE_TAG === $t[0] ) ) ) {
			return $i;
		}
	}
	return $count;
}

/** @param list<string> $tainted variables that hold a raw value */
function raw( array $tokens, int $from, int $end, array $tainted ): ?int {
	$calls = 0;
	$stack = array();
	$found = array();
	$marks = array( 0 );
	for ( $i = $from; $i < $end; $i++ ) {
		$t = $tokens[ $i ];
		if ( '(' === $t ) {
			$prev    = $tokens[ $i - 1 ] ?? null;
			$named   = is_array( $prev ) && in_array( $prev[0], array( T_STRING, T_NAME_FULLY_QUALIFIED, T_VARIABLE, T_EMPTY, T_ISSET ), true );
			$stack[] = $named;
			$calls  += $named ? 1 : 0;
			$marks[] = count( $found );
			continue;
		}
		if ( ')' === $t ) {
			$calls -= array_pop( $stack ) ? 1 : 0;
			array_pop( $marks );
			continue;
		}
		if ( 0 !== $calls ) {
			continue;
		}
		if ( ',' === $t ) {
			$marks[ count( $marks ) - 1 ] = count( $found );
			continue;
		}
		if ( '?' === $t && ':' !== ( $tokens[ $i + 1 ] ?? null ) ) {
			$found = array_slice( $found, 0, (int) end( $marks ) );
			continue;
		}
		if ( ! is_array( $t ) ) {
			continue;
		}
		$cast = is_array( $tokens[ $i - 1 ] ?? null ) && in_array( $tokens[ $i - 1 ][0], array( T_INT_CAST, T_DOUBLE_CAST, T_BOOL_CAST ), true );
		if ( ( T_VARIABLE === $t[0] && in_array( $t[1], $tainted, true ) && ! $cast )
			|| ( call( $tokens, $i, VALUES ) && ! $cast && ! html( $tokens, $i + 1 ) ) ) {
			$found[] = (int) $t[2];
		}
	}
	return $found[0] ?? null;
}

function html( array $tokens, int $open ): bool {
	$depth = 0;
	$count = count( $tokens );
	for ( $i = $open; $i < $count; $i++ ) {
		$t      = $tokens[ $i ];
		$depth += '(' === $t ? 1 : ( ')' === $t ? -1 : 0 );
		if ( 0 === $depth ) {
			return false;
		}
		if ( is_array( $t ) && T_CONSTANT_ENCAPSED_STRING === $t[0] && 'html' === literal( $t[1] ) && is_array( $tokens[ $i + 1 ] ?? null ) && T_DOUBLE_ARROW === $tokens[ $i + 1 ][0]
			&& is_array( $tokens[ $i + 2 ] ?? null ) && 'true' === strtolower( $tokens[ $i + 2 ][1] ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Whatever PHP prints there stands as "\0", so a tag or link text holding it is not judged.
 */
function markup( array $tokens ): array {
	$html = '';
	foreach ( $tokens as $t ) {
		$html .= is_array( $t ) && T_INLINE_HTML === $t[0] ? $t[1] : "\0" . str_repeat( "\n", substr_count( is_array( $t ) ? $t[1] : $t, "\n" ) );
	}
	// Its line breaks stay so the lines after it keep their numbers.
	$html = (string) preg_replace_callback( '/<!--.*?(-->|$)/s', static fn( array $m ): string => str_repeat( "\n", substr_count( $m[0], "\n" ) ), $html );
	$line = static fn( int $at ): string => (string) ( 1 + substr_count( substr( $html, 0, $at ), "\n" ) );
	$out  = array();
	preg_match_all( '/<img(?=[\s\/>])' . ATTRS . '>/i', $html, $images, PREG_OFFSET_CAPTURE );
	foreach ( $images[0] as list( $tag, $at ) ) {
		if ( null === attribute( $tag, 'alt' ) && ! str_contains( unquoted( $tag ), "\0" ) ) {
			$out[] = validate\problem( $line( $at ), 'img_no_alt', 'an img has no alt attribute', 'describe the image in alt="", or leave it empty (alt="") when it is only decoration' );
		}
	}
	preg_match_all( '/<a(?=[\s>])(' . ATTRS . ')>(.*?)<\/a\s*>/is', $html, $links, PREG_OFFSET_CAPTURE | PREG_SET_ORDER );
	foreach ( $links as $link ) {
		list( $tag, $at ) = $link[0];
		$inner            = $link[2][0];
		if ( str_contains( $inner, "\0" ) || str_contains( unquoted( $link[1][0] ), "\0" ) ) {
			continue;
		}
		$named = null !== attribute( $tag, 'aria-label' ) || null !== attribute( $tag, 'aria-labelledby' );
		$text = preg_replace_callback( '/<img(?=[\s\/>])' . ATTRS . '>/i', static fn( array $m ): string => ' ' . (string) attribute( $m[0], 'alt' ) . ' ', $inner );
		if ( ! $named && '' === trim( html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES | ENT_HTML5 ), " \t\n\r\0\x0B\u{A0}" ) ) {
			$out[] = validate\problem( $line( $at ), 'link_no_text', 'a link has no text a screen reader can say', 'put text in the link, or name it with aria-label' );
		}
		$blank = 1 === preg_match( '/\starget\s*=\s*(["\']?)_blank\1/i', $link[1][0] );
		if ( $blank && null === attribute( $tag, 'aria-label' ) && null === attribute( $tag, 'aria-describedby' ) && 1 !== preg_match( '/class\s*=\s*["\'][^"\']*\b(screen-reader-text|visually-hidden)\b/i', $inner ) ) {
			$out[] = validate\problem( $line( $at ), 'new_tab_no_note', 'a link opens a new tab without telling a screen reader', 'add <span class="screen-reader-text"> (opens in a new tab)</span>, or read the link with array( "html" => true )' );
		}
	}
	return $out;
}

function unquoted( string $tag ): string {
	return (string) preg_replace( '/"[^"]*"|\'[^\']*\'/', '""', $tag );
}

function attribute( string $tag, string $name ): ?string {
	$open = preg_match( '/^<[a-z]+(' . ATTRS . ')/i', $tag, $m ) ? $m[1] : '';
	preg_match_all( '/([^\s=\/>"\'\0]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]*)))?/', $open, $all, PREG_SET_ORDER );
	foreach ( $all as $m ) {
		if ( strtolower( $m[1] ) === $name ) {
			return ( $m[2] ?? '' ) . ( $m[3] ?? '' ) . ( $m[4] ?? '' );
		}
	}
	return null;
}
