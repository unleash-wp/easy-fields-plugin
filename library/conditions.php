<?php
// Conditions between fields: a field shows when any group of rules holds, and a group holds when all its rules do. A rule that cannot be read shows the field, so a typo never hides content.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/validate.php';

const VISIBLE_FILTER = 'unleashwp_fields_visible';

// Same list as fields.js.
const OPERATORS = array( '==', '!=', '==empty', '!=empty', '==contains', '>', '<' );

const DECIMAL = '/^-?\d+(\.\d+)?$/D';

/**
 * @param mixed        $conditions
 * @param list<string> $names the fields of the same group, block or row
 * @return list<string>
 */
function condition_problems( $conditions, array $names, string $self ): array {
	return array_values( array_unique( array_column( condition_issues( $conditions, $names, $self ), 'message' ) ) );
}

/**
 * @param mixed        $conditions
 * @param list<string> $names
 * @return list<array{path:string,code:string,message:string,hint:string}>
 */
function condition_issues( $conditions, array $names, string $self ): array {
	if ( ! is_array( $conditions ) || ! array_is_list( $conditions ) ) {
		return array( conditions_shape( 'conditions' ) );
	}
	$problems = array();
	foreach ( $conditions as $g => $group ) {
		if ( ! is_array( $group ) || ! array_is_list( $group ) || array() === $group ) {
			$problems[] = conditions_shape( 'conditions[' . $g . ']' );
			continue;
		}
		foreach ( $group as $r => $rule ) {
			$at    = 'conditions[' . $g . '][' . $r . ']';
			$field = is_array( $rule ) ? ( $rule['field'] ?? null ) : null;
			if ( ! is_string( $field ) || $field === $self || ! in_array( $field, $names, true ) ) {
				$named      = is_scalar( $field ) ? (string) $field : '';
				$others     = array_values( array_diff( $names, array( $self ) ) );
				$problems[] = validate\problem( $at . '.field', 'condition_unknown_field', 'a rule names "' . $named . '", which is no other field here', array() === $others ? 'add the field the rule reads to the same block, group or row' : validate\suggest( $named, $others ) . 'name one of ' . validate\quoted( $others ) );
			}
			$operator = is_array( $rule ) ? ( $rule['operator'] ?? null ) : null;
			if ( ! in_array( $operator, OPERATORS, true ) ) {
				$named      = is_scalar( $operator ) ? (string) $operator : '';
				$problems[] = validate\problem( $at . '.operator', 'condition_bad_operator', 'unknown operator "' . $named . '"; known are ' . implode( ' ', OPERATORS ), validate\suggest( $named, OPERATORS ) . 'use one of the known' );
			}
		}
	}
	return $problems;
}

function conditions_shape( string $at ): array {
	return validate\problem( $at, 'conditions_shape', '"conditions" must be a list of groups, each a list of rules', 'write array( array( array( "field" => "other", "operator" => "==", "value" => "1" ) ) ); a group holds when all its rules do, the field shows when any group holds' );
}

function condition_text( $value ): string {
	if ( is_bool( $value ) ) {
		return $value ? '1' : '0';
	}
	// Written as JavaScript writes it (1.5e20, 1e-5), so both sides compare the same text.
	if ( is_float( $value ) && is_finite( $value ) && floor( $value ) !== $value ) {
		return rtrim( rtrim( sprintf( '%.15F', $value ), '0' ), '.' );
	}
	if ( is_float( $value ) && is_finite( $value ) && abs( $value ) < 1e21 ) {
		return sprintf( '%.0F', $value );
	}
	return is_scalar( $value ) ? (string) $value : '';
}

/** A toggle nobody has saved yet is off, as the editor draws it; other types keep "nothing". */
function rule_value( $value, $field ) {
	return null === $value && is_array( $field ) && 'boolean' === ( $field['type'] ?? null ) ? false : $value;
}

/** @param array<string,mixed> $rule */
function rule_holds( array $rule, $value ): bool {
	$operator = $rule['operator'];
	$wanted   = condition_text( $rule['value'] ?? '' );
	switch ( $operator ) {
		case '==empty':
		case '!=empty':
			$empty = null === $value || '' === $value || array() === $value || false === $value;
			return '==empty' === $operator ? $empty : ! $empty;
		case '==contains':
			return '' !== $wanted && str_contains( condition_text( $value ), $wanted );
		case '>':
		case '<':
			// Decimal text only, same test as fields.js.
			$have = condition_text( $value );
			if ( 1 !== preg_match( DECIMAL, $have ) || 1 !== preg_match( DECIMAL, $wanted ) ) {
				return false;
			}
			return '>' === $operator ? (float) $have > (float) $wanted : (float) $have < (float) $wanted;
	}
	if ( is_bool( $value ) && in_array( $wanted, array( 'true', 'false' ), true ) ) {
		$wanted = 'true' === $wanted ? '1' : '0';
	}
	$equal = is_array( $value ) ? in_array( $wanted, array_map( __NAMESPACE__ . '\\condition_text', $value ), true ) : condition_text( $value ) === $wanted;
	return '!=' === $operator ? ! $equal : $equal;
}

/**
 * @param array<string,mixed> $field the definition, "conditions" beside "type"
 * @param list<string>        $names the fields a rule may name
 * @param array<string,mixed> $data
 */
function rules_show( array $field, string $name, array $names, callable $read, ?array &$data = null ): bool {
	$data       = array();
	$conditions = $field['conditions'] ?? null;
	if ( null === $conditions || array() === $conditions || array() !== condition_problems( $conditions, $names, $name ) ) {
		return true;
	}
	$visible = false;
	foreach ( $conditions as $group ) {
		$all = true;
		foreach ( $group as $rule ) {
			$data[ $rule['field'] ] ??= $read( $rule['field'] );
			$all = $all && rule_holds( $rule, $data[ $rule['field'] ] );
		}
		$visible = $visible || $all;
	}
	return $visible;
}

/**
 * The rules only steer the editor, so the page gets every value unless the filter opts in.
 *
 * @param array<string,mixed> $field
 * @param list<string>        $names
 */
function field_shown( array $field, string $name, array $names, callable $read ): bool {
	if ( ! function_exists( 'apply_filters' ) || ( function_exists( 'has_filter' ) && ! has_filter( VISIBLE_FILTER ) ) ) {
		return true;
	}
	$data     = array();
	$by_rules = rules_show( $field, $name, $names, $read, $data );
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, unleashwp_fields_visible; shared by every UnleashWP plugin
	return false !== apply_filters( VISIBLE_FILTER, true, $name, $field, $data, $by_rules );
}

/**
 * @param array<string,array<string,mixed>> $fields
 * @return list<array{key:string,top:string,problems:list<array>}>
 */
function conditions_issues( array $fields ): array {
	$out   = array();
	$names = array_map( 'strval', array_keys( $fields ) );
	foreach ( $fields as $name => $field ) {
		if ( is_array( $field ) ) {
			field_conditions( $field, (string) $name, $names, (string) $name, (string) $name, '', $out );
		}
	}
	return $out;
}

/**
 * @param list<string> $names the siblings a rule may name
 * @param list<array>  $out
 */
function field_conditions( array $field, string $name, array $names, string $key, string $top, string $at, array &$out ): void {
	if ( array_key_exists( 'conditions', $field ) ) {
		$problems = condition_issues( $field['conditions'], $names, $name );
		if ( array() !== $problems ) {
			$out[] = array(
				'key'      => $key,
				'top'      => $top,
				'problems' => array_map( static fn( array $p ): array => array( 'path' => validate\join_path( $at, $p['path'] ) ) + $p, $problems ),
			);
		}
	}
	// A type with sub fields names its lists: where => [as written, as readable].
	$nested = composite( $field )['nested'] ?? null;
	if ( ! is_callable( $nested ) ) {
		return;
	}
	foreach ( $nested() as $where => list( $written, $readable ) ) {
		$siblings = array_column( $readable, 'name' );
		foreach ( $written as $i => $sub ) {
			if ( is_array( $sub ) && in_array( $sub['name'] ?? null, $siblings, true ) ) {
				field_conditions( $sub, $sub['name'], $siblings, $key . '.' . $sub['name'], $top, validate\join_path( $at, 'unleashwp.' . $where . '[' . $i . ']' ), $out );
			}
		}
	}
}

/**
 * @param array<string,mixed> $field
 * @param array<string,mixed> $siblings name => definition
 */
function readable_conditions( array $field, string $name, array $siblings ): ?array {
	$conditions = $field['conditions'] ?? null;
	if ( ! is_array( $conditions ) || array() === $conditions ) {
		return null;
	}
	return array() === condition_problems( $conditions, array_map( 'strval', array_keys( $siblings ) ), $name ) ? $conditions : null;
}
