<?php
// The server-side check of a field's value: "required", the field's "validate" callable and a filter. Sanitizing runs after it.

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- shared across UnleashWP plugins
namespace UnleashWP\Fields;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VALIDATE_FILTER = 'easy_fields_validate_value';

// A single false is an answer (a toggle). Inside a list or object it is a switch left off.
function value_empty( mixed $value, bool $nested = false ): bool {
	if ( null === $value ) {
		return true;
	}
	if ( is_string( $value ) ) {
		return '' === trim( $value );
	}
	if ( is_array( $value ) ) {
		foreach ( $value as $one ) {
			if ( ! value_empty( $one, true ) ) {
				return false;
			}
		}
		return true;
	}
	return $nested && false === $value;
}

/** @param array<string,mixed> $field */
function field_required( array $field ): bool {
	return editable( $field ) && true === ( resolve_field( $field )['options']['required'] ?? false );
}

/**
 * @param array<string,mixed> $field
 * @return callable|null
 */
function field_rule( array $field ) {
	$rule = is_array( $field[ MARKER ] ?? null ) ? ( $field[ MARKER ]['validate'] ?? null ) : ( $field['validate'] ?? null );
	return null !== $rule && is_callable( $rule ) ? $rule : null;
}

/** @return true|\WP_Error */
function verdict( mixed $result, string $name, string $label ) {
	if ( $result instanceof \WP_Error ) {
		return $result;
	}
	if ( is_string( $result ) && '' !== $result ) {
		return refusal_error( $result, $name, 'rejected' );
	}
	if ( false === $result ) {
		/* translators: %s: the field's label */
		return refusal_error( sprintf( __( '%s does not hold a valid value. Correct it and save again.', 'easy-fields' ), $label ), $name, 'rejected' );
	}
	return true;
}

function refusal_error( string $message, string $name, string $reason ): \WP_Error {
	return new \WP_Error(
		'easy_fields_invalid_value',
		$message,
		array(
			'status' => 400,
			'field'  => $name,
			'reason' => $reason,
		)
	);
}

/**
 * @param array<string,mixed> $field   the definition as registered
 * @param mixed               $value
 * @param string              $context 'post' or 'option'
 * @return true|\WP_Error 400 with the field's name and the reason ('required' or 'rejected') in its data
 */
function check_value( array $field, $value, string $context, string $name, $stored = null ) {
	$label  = is_string( $field['label'] ?? null ) && '' !== $field['label'] ? $field['label'] : $name;
	$result = true;
	$broken = value_empty( $value ) ? null : ( schema_refusal( $field, $value, $label, $stored ) ?? lost_refusal( $field, $value, $label, $stored ) );
	if ( field_required( $field ) && ( value_empty( $value ) || cleaned_empty( $field, $value ) ) ) {
		/* translators: %s: the field's label */
		$result = refusal_error( sprintf( __( '%s is required. Fill it in and save again.', 'easy-fields' ), $label ), $name, 'required' );
	} elseif ( null !== $broken ) {
		$result = refusal_error( $broken, $name, 'rejected' );
	} elseif ( ! value_empty( $value ) && null !== field_rule( $field ) ) {
		try {
			$result = verdict( call_user_func( field_rule( $field ), $value, $field + array( 'name' => $name ), $context ), $name, $label );
		} catch ( \Throwable $error ) {
			// A rule that throws cannot say yes. Its message may hold paths, so it is not shown.
			/* translators: %s: the field's label */
			$result = refusal_error( sprintf( __( '%s could not be checked. Try again, and tell the site owner if it keeps failing.', 'easy-fields' ), $label ), $name, 'rejected' );
		}
	}
	if ( function_exists( 'apply_filters' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- a constant, easy_fields_validate_value; shared by every UnleashWP plugin
		$result = apply_filters( VALIDATE_FILTER, $result, $value, $field + array( 'name' => $name ), $context );
	}
	return verdict( $result, $name, $label );
}

// Markup alone ("<b></b>") is no answer once sanitizing strips it.
/** @param array<string,mixed> $field */
function cleaned_empty( array $field, mixed $value ): bool {
	if ( null !== composite( $field ) || ! function_exists( __NAMESPACE__ . '\\sanitize_field' ) ) {
		return false;
	}
	$clean = sanitize_field( $field, $value );
	return KEEP_STORED !== $clean && value_empty( $clean );
}

/**
 * Why a new value is refused that the type would not store: written, it would take the one before away without a word,
 * and not written, the save would still say it was.
 *
 * @param array<string,mixed> $field
 * @param mixed               $stored what the field holds now; entries of a list that are in there may stay
 */
function lost_refusal( array $field, mixed $value, string $label, mixed $stored = null ): ?string {
	$typed = typed( $value, $field['type'] ?? '' );
	// 0 is an ID type's "none", and a text sent for a number is the type check's.
	if ( null === $typed || value_empty( $value ) || null !== composite( $field ) || ! function_exists( __NAMESPACE__ . '\\sanitize_field' ) || ( 0 === $typed && 1 === ( type_keywords( $field )['minimum'] ?? null ) ) ) {
		return null;
	}
	$items = kept_items( $field, $stored, $value );
	if ( is_array( $items ) ) {
		return null;
	}
	$clean = null === $items ? sanitize_field( $field, $value ) : null;
	// A link with a title is not empty without its address, but the address is what would be gone.
	$no_url = is_array( $value ) && ! value_empty( $value['url'] ?? null ) && is_array( $clean ) && value_empty( $clean['url'] ?? null );
	if ( KEEP_STORED !== $clean && ! value_empty( $clean ) && ! $no_url ) {
		return null;
	}
	/* translators: %s: the field's label */
	return sprintf( __( '%s does not hold a valid value. Correct it and save again.', 'easy-fields' ), $label );
}

const SCHEMA_RULES = array( 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'multipleOf', 'minLength', 'maxLength', 'pattern', 'format', 'enum', 'minItems', 'maxItems', 'uniqueItems' );

/**
 * A row that is as stored is no new write, and a text sent for a number counts as that number.
 *
 * @param array<string,mixed> $field
 * @param mixed               $value
 * @param mixed               $stored what the field holds now, to leave an unchanged row alone
 */
function schema_refusal( array $field, $value, string $label, $stored = null ): ?string {
	if ( ! function_exists( 'rest_validate_value_from_schema' ) ) {
		return null;
	}
	// A list such as "object or string" (a link with a title) names no single type to check the rules as.
	$type  = is_string( $field['type'] ?? null ) ? $field['type'] : '';
	$kinds = type_keywords( $field );
	$rules = array_intersect_key( $kinds + $field, array_flip( SCHEMA_RULES ) );
	// An entry stored twice may stay so; kept_items() refuses a new one.
	if ( is_array( $stored ) ) {
		unset( $rules['uniqueItems'] );
	}
	if ( array() !== $rules && '' !== $type ) {
		$typed = typed( $value, $type );
		// An ID type (an image) says "none" as 0, not a number below its minimum of 1.
		if ( 0 === $typed && 1 === ( $kinds['minimum'] ?? null ) ) {
			$typed = null;
		}
		$checked = null === $typed ? true : rest_validate_value_from_schema( $typed, array( 'type' => $type ) + $rules, $label );
		if ( is_wp_error( $checked ) ) {
			// Core's sentence for a format names no field ("Invalid email address."), the type's own does.
			return type_refusal( $field, $value, $label ) ?? $checked->get_error_message();
		}
	}
	$refusal = composite( $field )['refusal'] ?? null;
	if ( is_callable( $refusal ) ) {
		return $refusal( $value, $stored );
	}
	return type_refusal( $field, $value, $label );
}

// The type's own sentence for a value it would not keep. A type that throws or answers no text has no opinion.
/** @param array<string,mixed> $field */
function type_refusal( array $field, mixed $value, string $label ): ?string {
	$resolved = resolve_field( $field );
	$ask      = $resolved['type']['refusal'] ?? null;
	if ( null === $ask || array() !== $resolved['problems'] || null !== composite( $field ) ) {
		return null;
	}
	try {
		$said = $ask( $value, $resolved['options'], $label );
	} catch ( \Throwable $error ) {
		return null;
	}
	return is_string( $said ) && '' !== $said ? $said : null;
}

function check_meta_write( mixed $response, mixed $handler, mixed $request ): mixed {
	return check_meta_request(
		$response,
		$request,
		static function ( object $request, string $route ): ?array {
			$type = str_contains( $route, '/autosaves' ) ? '' : rest_post_type( $route );
			$id   = (int) $request->get_param( 'id' );
			// Stored values are read only for someone who may edit them; core turns everyone else away.
			return '' === $type || ! may_edit( $type, $id ) ? null : array(
				'kind'   => 'post',
				'scope'  => $type,
				'id'     => $id,
				'groups' => post_groups()[ $type ] ?? array(),
			);
		}
	);
}

/**
 * The write of a REST request to an object that has fields, checked before core writes it: posts, and the terms and
 * users a plugin adds fields to. $target gives the object the route is for (kind, scope, id and the groups whose fields
 * count; "only" the keys REST carries, "lenient" that an empty required field may be sent), or null to leave it to core.
 *
 * @param callable(object,string):?array{kind:string,scope:string,id:int,groups:array<string,array<string,mixed>>,only?:list<string>,lenient?:bool} $target
 */
function check_meta_request( mixed $response, mixed $request, callable $target ): mixed {
	if ( ! is_object( $request ) || ! method_exists( $request, 'get_param' ) || in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS', 'DELETE' ), true ) ) {
		return $response;
	}
	// A write by meta ID another filter cut short left its list; it is no business of this request.
	mid_let_go();
	$meta  = $request->get_param( 'meta' );
	$found = is_array( $meta ) ? $target( $request, (string) $request->get_route() ) : null;
	if ( null === $found ) {
		return $response;
	}
	$kind   = $found['kind'];
	$id     = $found['id'];
	$groups = $found['groups'];
	list( $errors, $skipped, $kept, $lists ) = check_found_meta( $found, $meta );
	if ( array() !== $errors ) {
		return refusal_of( $errors );
	}
	// Core answers null with a 500 where nothing or "" is stored and the type has no such value. A "" left by an import for a
	// number goes with the save instead, so it does not show as 0 again. An address stored as text where the field is a link
	// object by now is refused too, so an empty link goes in its place, laid out as no row.
	$gone = array();
	foreach ( $kept as $key => $value ) {
		$field = null === $value && is_string( $key ) && $id > 0 && ( ! isset( $found['only'] ) || in_array( $key, $found['only'], true ) ) ? field_in( $groups, $key ) : null;
		if ( null === $field || null !== composite( $field ) ) {
			continue;
		}
		$stored = stored_raw( $id, $key, $kind );
		if ( '' === $stored && in_array( $field['type'], array( 'integer', 'number' ), true ) ) {
			$gone[] = $key;
		} elseif ( is_string( $stored ) && is_titled( $field ) ) {
			$kept[ $key ] = array();
			$lists[ laid_prefix( $kind, $found['scope'] ) . ' ' . $key ] = array( array(), null, $id );
		}
	}
	cleared_meta( $request, array( $kind, $id, $gone ) );
	$kept = array_filter( $kept, static fn( $value, $key ): bool => null !== $value || ! is_string( $key ) || null === field_in( $groups, $key ) || ( $id > 0 && ! in_array( stored_raw( $id, $key, $kind ), array( null, '' ), true ) ), ARRAY_FILTER_USE_BOTH );
	if ( $kept !== $meta ) {
		$request->set_param( 'meta', $kept );
	}
	skipped_meta( $request, $skipped );
	// A request inside another one adds its lists and gives the outer ones back when it ends (say_skipped()).
	$outer = laid_out();
	outer_lists( $request, $outer );
	laid_out( $lists + $outer );
	return $response;
}

/**
 * The check of a post's meta before core writes it, without writing: a dry run of a save reads the same answer.
 *
 * @param array<string,mixed> $meta
 * @return array{0:array<string,\WP_Error>,1:list<string>,2:array<string,mixed>,3:array<string,array{0:mixed,1:list<mixed>|null,2:int}>} errors, skipped, kept, lists
 */
function check_post_meta( string $type, int $id, array $meta ): array {
	return check_found_meta( array( 'kind' => 'post', 'scope' => $type, 'id' => $id, 'groups' => post_groups()[ $type ] ?? array() ), $meta );
}

/**
 * @param array{kind:string,scope:string,id:int,groups:array<string,array<string,mixed>>,only?:list<string>,lenient?:bool} $found the object, as check_meta_request() describes it
 * @param array<string,mixed> $meta
 * @return array{0:array<string,\WP_Error>,1:list<string>,2:array<string,mixed>,3:array<string,array{0:mixed,1:list<mixed>|null,2:int}>} errors, skipped, kept, lists
 */
function check_found_meta( array $found, array $meta ): array {
	$kind     = $found['kind'];
	$id       = $found['id'];
	$groups   = $found['groups'];
	$prefix   = laid_prefix( $kind, $found['scope'] );
	$errors   = array();
	$skipped  = array();
	$kept     = $meta;
	$lists    = array();
	foreach ( $meta as $key => $value ) {
		$field = is_string( $key ) && ( ! isset( $found['only'] ) || in_array( $key, $found['only'], true ) ) ? field_in( $groups, $key ) : null;
		if ( null === $field ) {
			continue;
		}
		// The editor sends every value with each save. Core leaves a key alone that the request does not name.
		if ( $id > 0 && untouched( $field, $id, $key, $value, $kind ) ) {
			unset( $kept[ $key ] );
			continue;
		}
		// keep_stored() would ignore the change, so it is named.
		if ( ! editable( $field ) ) {
			if ( ! untouched( $field, $id, $key, $value, $kind ) ) {
				if ( ! missing_reserved( $field ) ) {
					report_type( resolve_field( $field )['component'], $kind . ' field "' . $key . '" is locked; a REST write that would change it was ignored' );
				}
				$skipped[] = $key;
			}
			unset( $kept[ $key ] );
			continue;
		}
		// Core would delete the count alone and leave the rows behind.
		if ( null === $value && null !== composite( $field ) ) {
			$value        = array();
			$kept[ $key ] = $value;
		}
		$siblings = group_in( $groups, $key );
		$stored   = $id > 0 ? stored_write_value( $field, $id, $key, $kind ) : null;
		// Old data may stay empty, but a default that is shown is not empty.
		$same  = $id > 0 && value_empty( $stored ) && value_empty( shown_now( $field, $id, $key, $kind ) ) && value_empty( $value );
		$wrong = null !== $value && function_exists( 'rest_validate_value_from_schema' ) ? rest_validate_value_from_schema( $value, meta_schema( $field ), $key ) : true;
		if ( $same && ! is_wp_error( $wrong ) ) {
			continue;
		}
		$read  = static fn( string $other ) => array_key_exists( $other, $meta ) ? $meta[ $other ] : ( isset( $siblings[ $other ] ) ? shown_now( $siblings[ $other ], $id, $other, $kind ) : null );
		$asked = field_asked( $field, $key, $groups, $read );
		// A hidden field may be emptied, but core refuses the whole save for a value of the wrong type, an empty one too.
		if ( $asked ? $same : value_empty( $value ) && ! is_wp_error( $wrong ) ) {
			continue;
		}
		$checked = ! $asked && is_wp_error( $wrong ) ? $wrong : check_value( $field, $value, $kind, $key, $stored );
		// A form rule for terms and users: an empty required field may be sent, a value that only cleans to nothing may not.
		if ( ! empty( $found['lenient'] ) && is_wp_error( $checked ) && 'required' === error_reason( $checked ) && value_empty( $value ) ) {
			continue;
		}
		if ( is_wp_error( $checked ) && $asked ) {
			$errors[ $key ] = $checked;
		} elseif ( is_wp_error( $checked ) ) {
			// An error at a field nobody sees could not be corrected, so the value is left out instead.
			unset( $kept[ $key ] );
			$skipped[] = $key;
		} else {
			$items = kept_items( $field, $stored, $value );
			if ( is_array( $items ) ) {
				$lists[ $prefix . ' ' . $key ] = array( $value, $items, $id );
			}
		}
	}
	return array( $errors, $skipped, $kept, $lists );
}

// Posts keep the lists under their type, terms and users under their kind (a type is never named "@term").
function laid_prefix( string $kind, string $scope ): string {
	return 'post' === $kind ? $scope : '@' . $kind;
}

/** @return string 'required' or 'rejected'; an error a rule gave without data is a rejection */
function error_reason( \WP_Error $error ): string {
	return (string) ( ( (array) $error->get_error_data() )['reason'] ?? 'rejected' );
}

/**
 * Whether a write by meta ID must not happen: the field refuses the value, or it is not even of the type. Core cleans such
 * a write only after its filter, and would store the empty clean-up over the value. A list that keeps an entry that was
 * stored is laid out for that clean-up.
 *
 * @param array<string,mixed> $field
 */
function mid_refused( string $kind, string $scope, int $id, array $field, string $key, mixed $value ): bool {
	// false empties a field, as a write by key does; only a true/false field holds it as a value.
	if ( false === $value && 'boolean' !== ( $field['type'] ?? '' ) && null === composite( $field ) ) {
		return false;
	}
	$stored  = stored_write_value( $field, $id, $key, $kind );
	$checked = check_value( $field, $value, $kind, $key, $stored );
	$wrong   = null !== $value && null === composite( $field ) && function_exists( 'rest_validate_value_from_schema' ) && is_wp_error( rest_validate_value_from_schema( $value, meta_schema( $field ), $key ) );
	// Required is a form rule; only a value that is not empty and cleans to nothing is refused.
	if ( $wrong || ( is_wp_error( $checked ) && ( 'required' !== error_reason( $checked ) || ! value_empty( $value ) ) ) ) {
		return true;
	}
	$items = kept_items( $field, $stored, $value );
	if ( is_array( $items ) ) {
		mid_let_go();
		$entry  = laid_prefix( $kind, $scope ) . ' ' . $key;
		$before = laid_out()[ $entry ] ?? null;
		$hooks  = array( 'sanitize_' . $kind . '_meta_' . $key, 'sanitize_' . $kind . '_meta_' . $key . '_for_' . $scope );
		$done   = false;
		// Takes back only this entry and puts back what it covered, so the lists of a request around it stay.
		$clear = static function ( $clean = null ) use ( &$clear, &$done, $hooks, $entry, $before ) {
			if ( ! $done ) {
				$done = true;
				$now  = laid_out();
				unset( $now[ $entry ] );
				laid_out( null === $before ? $now : array( $entry => $before ) + $now );
				foreach ( $hooks as $hook ) {
					remove_filter( $hook, $clear, 99 );
				}
			}
			return $clean;
		};
		laid_out( array( $entry => array( $value, $items, $id ) ) + laid_out() );
		foreach ( $hooks as $hook ) {
			add_filter( $hook, $clear, 99 );
		}
		mid_let_go( $clear );
	}
	return false;
}

// The clean-up of the last write by meta ID; run when core will not clean that write after all (a filter cut it short).
function mid_let_go( ?\Closure $clear = null ): void {
	static $pending = null;
	if ( null !== $clear ) {
		$pending = $clear;
		return;
	}
	if ( null !== $pending ) {
		$run     = $pending;
		$pending = null;
		$run();
	}
}

/**
 * @param list<string>|null $names the fields check_meta_write() took out of this request
 * @return list<string>|null null for a request it did not check
 */
function skipped_meta( object $request, ?array $names = null ): ?array {
	static $skipped = null;
	$skipped ??= new \WeakMap();
	if ( null !== $names ) {
		$skipped[ $request ] = $names;
	}
	return $skipped[ $request ] ?? null;
}

/**
 * The stored "" rows of cleared numbers that go once the save went through: kind, object id, meta keys.
 *
 * @param array{0:string,1:int,2:list<string>}|null $rows
 * @return array{0:string,1:int,2:list<string>}|null
 */
function cleared_meta( object $request, ?array $rows = null ): ?array {
	static $cleared = null;
	$cleared ??= new \WeakMap();
	if ( null !== $rows ) {
		$cleared[ $request ] = $rows;
	}
	return $cleared[ $request ] ?? null;
}

/**
 * A save_post hook may send a request of its own before core writes the meta of the one around it. Given lists are put
 * on the request's stack; without, the last ones come off it, so the same request sent again inside itself unwinds too.
 *
 * @param array<string,array{0:mixed,1:list<mixed>|null,2:int}>|null $lists
 * @return array<string,array{0:mixed,1:list<mixed>|null,2:int}>
 */
function outer_lists( object $request, ?array $lists = null ): array {
	static $outer = null;
	$outer ??= new \WeakMap();
	$stack   = $outer[ $request ] ?? array();
	if ( null !== $lists ) {
		$stack[] = $lists;
	}
	$last              = null === $lists ? array_pop( $stack ) ?? array() : $lists;
	$outer[ $request ] = $stack;
	return $last;
}

// The editor reads it from the saved post and tells the author; an empty list takes an old notice away.
function say_skipped( mixed $response, mixed $handler, mixed $request ): mixed {
	$names = is_object( $request ) ? skipped_meta( $request ) : null;
	if ( null !== $names ) {
		mid_let_go();
		laid_out( outer_lists( $request ) );
	}
	$rows = is_object( $request ) && ! is_wp_error( $response ) ? cleared_meta( $request ) : null;
	// Only a row that still holds "": a hook may have written a number meanwhile, and core's delete takes "" as any value.
	foreach ( $rows[2] ?? array() as $key ) {
		if ( '' === stored_raw( $rows[1], $key, $rows[0] ) ) {
			delete_metadata( $rows[0], $rows[1], $key );
		}
	}
	if ( null !== $names && $response instanceof \WP_REST_Response && is_array( $response->get_data() ) ) {
		$response->set_data( $response->get_data() + array( 'unleashwp_skipped' => $names ) );
	}
	return $response;
}

function may_edit( string $type, int $id ): bool {
	if ( ! function_exists( 'current_user_can' ) ) {
		return true;
	}
	if ( $id > 0 ) {
		return current_user_can( 'edit_post', $id );
	}
	$object = get_post_type_object( $type );
	return is_object( $object ) && current_user_can( $object->cap->edit_posts ?? 'edit_posts' );
}

/** @param array<string,mixed> $extra more data beside status, params and details */
function invalid_param( string $param, string $message, string $summary, array $extra = array() ): \WP_Error {
	return new \WP_Error(
		'rest_invalid_param',
		$summary,
		array(
			'status'  => 400,
			'params'  => array( $param => $message ),
			'details' => array(
				$param => array(
					'code'    => 'rest_invalid_param',
					'message' => $message,
					'data'    => array( 'status' => 400 ),
				),
			),
		) + $extra
	);
}

/** @param array<string,\WP_Error> $errors by field name */
function refusal_of( array $errors ): \WP_Error {
	$first  = (array) reset( $errors )->get_error_data();
	$fields = array();
	foreach ( $errors as $name => $error ) {
		$fields[ (string) $name ] = array(
			'reason'  => error_reason( $error ),
			'message' => $error->get_error_message(),
		);
	}
	$messages = array_map( static fn( \WP_Error $error ): string => $error->get_error_message(), $errors );
	// The editor shows "Updating failed. " plus this, so the user learns which field.
	return invalid_param(
		'meta',
		implode( ' ', $messages ),
		(string) reset( $messages ),
		array(
			'field'  => (string) ( $first['field'] ?? '' ),
			'reason' => (string) ( $first['reason'] ?? 'rejected' ),
			'fields' => $fields,
		)
	);
}

/**
 * @param array<string,mixed>                $field
 * @param array<string,array<string,mixed>> $groups the groups of the post type or page
 */
function field_asked( array $field, string $key, array $groups, callable $read ): bool {
	foreach ( $groups as $group ) {
		if ( ! isset( $group['fields'][ $key ] ) ) {
			continue;
		}
		$names = array_map( 'strval', array_keys( $group['fields'] ) );
		if ( ! rules_show( $field, $key, $names, $read ) ) {
			return false;
		}
		foreach ( $group['layout'] ?? array() as $section ) {
			foreach ( $section['items'] as $item ) {
				if ( ( $item['field'] ?? null ) === $key && null !== ( $section['conditions'] ?? null ) && ! rules_show( array( 'conditions' => $section['conditions'] ), $key, $names, $read ) ) {
					return false;
				}
			}
		}
	}
	return true;
}

// A value stored under more keys than one is rebuilt here, as the editor sends it.
function stored_write_value( array $field, int|string $post_id, string $name, string $kind = 'post' ): mixed {
	if ( null === composite( $field ) ) {
		return stored_raw( $post_id, $name, $kind );
	}
	return is_int( $post_id ) ? stored_post_value( $post_id, $name, $field ) : stored_option_value( $post_id, $name, $field );
}
