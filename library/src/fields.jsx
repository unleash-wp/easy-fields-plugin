/**
 * One panel per taken attribute, holding the component a plugin registered for its type.
 * The build is committed, so a plugin that vendors the library needs no build step.
 * A component gets DataForm's control props: { data, field, onChange }, and attributeType.
 */

import {
	useBlockEditingMode,
	useBlockProps,
	BlockControls,
	BlockIcon,
	InnerBlocks,
	InspectorControls,
	useInnerBlocksProps,
} from '@wordpress/block-editor';
import {
	SelectControl,
	ToggleControl,
	VisuallyHidden,
	RangeControl,
	__experimentalNumberControl as NumberControl,
	TextControl,
	BaseControl,
	Flex,
	Notice,
	DropdownContentWrapper,
	__experimentalDropdownContentWrapper,
	Dropdown,
	ToolbarButton as CoreToolbarButton,
	__experimentalVStack as VStack,
	__experimentalText as Text,
	__experimentalHeading as Heading,
	__experimentalSpacer as Spacer,
	Panel,
	PanelBody,
	Placeholder,
	Modal,
	Button,
	TabPanel,
} from '@wordpress/components';
import { getBlockType, pasteHandler } from '@wordpress/blocks';
import {
	createHigherOrderComponent,
	useDisabled,
	useInstanceId,
} from '@wordpress/compose';
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select, subscribe, useSelect } from '@wordpress/data';
import * as serverRender from '@wordpress/server-side-render';
import {
	createContext,
	createPortal,
	createRoot,
	Fragment,
	useContext,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { addFilter, applyFilters } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';

const root = ( window.unleashwp = window.unleashwp || {} );
const data = root.fieldsData || {};
const blocks = data.blocks || {};
// Blocks with "inner_blocks": block name => the props of core's inner blocks.
const holding = data.inner || {};

// Two copies of this file on one page must not drop what the first registered.
if ( ! root.fields ) {
	const components = {};
	const toolbars = {};
	root.fields = {
		// As in PHP: the first registration stays, a second one is reported and changes nothing.
		register( name, Component, extra ) {
			if ( 'string' !== typeof name || ! Component ) {
				return false;
			}
			if ( components[ name ] ) {
				if ( window.console ) {
					window.console.warn(
						'Easy Fields: field type "' +
							name +
							'": already registered; the first registration stays.'
					);
				}
				return false;
			}
			components[ name ] = Component;
			if ( extra && extra.toolbar ) {
				toolbars[ name ] = extra.toolbar;
			}
			return true;
		},
		get( name ) {
			return withExtensions( name, components[ name ] || null );
		},
		getToolbar( name ) {
			return toolbars[ name ] || null;
		},
	};
}
// An add-on wraps a type's component through this filter instead of registering the name again.
const COMPONENT_FILTER = 'unleashwp.fields.component';
const wrapped = {};
let filterVersion = 0;
if ( window.wp && window.wp.hooks && window.wp.hooks.addAction ) {
	const bump = ( hook ) => {
		if ( COMPONENT_FILTER === hook ) {
			filterVersion++;
		}
	};
	window.wp.hooks.addAction( 'hookAdded', 'unleashwp/fields', bump );
	window.wp.hooks.addAction( 'hookRemoved', 'unleashwp/fields', bump );
}
// Kept per type until the filter changes, so a wrapper is not a new component on every render.
function withExtensions( name, Component ) {
	if ( ! Component ) {
		return null;
	}
	const seen = wrapped[ name ];
	if ( seen && seen.base === Component && seen.version === filterVersion ) {
		return seen.result;
	}
	const result =
		( 'function' === typeof applyFilters &&
			applyFilters( COMPONENT_FILTER, Component, name ) ) ||
		Component;
	wrapped[ name ] = { base: Component, version: filterVersion, result };
	return result;
}

// A copy from an earlier version may have made root.fields without toolbars.
if ( ! root.fields.getToolbar ) {
	root.fields.getToolbar = () => {
		return null;
	};
}

const OPERATORS = [ '==', '!=', '==empty', '!=empty', '==contains', '>', '<' ];
const DECIMAL = /^-?\d+(\.\d+)?$/;
function conditionText( value ) {
	if ( 'boolean' === typeof value ) {
		return value ? '1' : '0';
	}
	return 'string' === typeof value || 'number' === typeof value
		? String( value )
		: '';
}
function ruleHolds( rule, value ) {
	const op = rule.operator;
	if ( '==empty' === op || '!=empty' === op ) {
		const empty =
			null === value ||
			undefined === value ||
			'' === value ||
			false === value ||
			( Array.isArray( value ) && ! value.length );
		return '==empty' === op ? empty : ! empty;
	}
	const wanted = conditionText( undefined === rule.value ? '' : rule.value );
	if ( '==contains' === op ) {
		return '' !== wanted && conditionText( value ).indexOf( wanted ) >= 0;
	}
	if ( '>' === op || '<' === op ) {
		// Same test as conditions.php: no hex, no exponent, no Infinity.
		const a = conditionText( value );
		if ( ! DECIMAL.test( a ) || ! DECIMAL.test( wanted ) ) {
			return false;
		}
		return '>' === op
			? Number( a ) > Number( wanted )
			: Number( a ) < Number( wanted );
	}
	const meant =
		'boolean' === typeof value &&
		( 'true' === wanted || 'false' === wanted )
			? conditionText( 'true' === wanted )
			: wanted;
	const equal = Array.isArray( value )
		? value.map( conditionText ).indexOf( meant ) >= 0
		: conditionText( value ) === meant;
	return '!=' === op ? ! equal : equal;
}
function readable( conditions, names, self ) {
	return (
		Array.isArray( conditions ) &&
		conditions.every( ( group ) => {
			return (
				Array.isArray( group ) &&
				group.length &&
				group.every( ( rule ) => {
					return (
						rule &&
						'object' === typeof rule &&
						'string' === typeof rule.field &&
						rule.field !== self &&
						( ! names || names.indexOf( rule.field ) >= 0 ) &&
						OPERATORS.indexOf( rule.operator ) >= 0
					);
				} )
			);
		} )
	);
}
root.fields.shown = ( conditions, values, names, self ) => {
	if (
		! Array.isArray( conditions ) ||
		! conditions.length ||
		! readable( conditions, names, self )
	) {
		return true;
	}
	values = values || {};
	return conditions.some( ( group ) => {
		return group.every( ( rule ) => {
			return ruleHolds( rule, values[ rule.field ] );
		} );
	} );
};

// A toggle nobody has saved yet is off, as it is drawn; rule_value() in conditions.php reads it so too.
root.fields.togglesOff = ( values, toggles ) => {
	const out = { ...values };
	toggles.forEach( ( name ) => {
		out[ name ] = out[ name ] ?? false;
	} );
	return out;
};
// What the rules of a block read, by its specs.
function ruleValues( taken, attributes ) {
	return root.fields.togglesOff(
		attributes,
		Object.keys( taken ).filter(
			( key ) => 'boolean' === taken[ key ].attribute_type
		)
	);
}

root.fields.namesItself = ( type, options ) => {
	if ( 'select' === type ) {
		return !! ( options && true === options.multiple );
	}
	if ( 'wysiwyg' === type ) {
		return true;
	}
	return 'true_false' === type;
};

root.fields.named = ( label, text ) =>
	label
		? sprintf(
				/* translators: 1: a field's label, 2: what a button does */
				__( '%1$s: %2$s', 'easy-fields' ),
				label,
				text
			)
		: text;

// These draw their own fieldset or group, so a wrapper would name it twice.
root.fields.oneInput = ( type, options ) =>
	'textarea' === type ||
	( 'select' === type && true !== ( options || {} ).multiple );

// A plugin whose type draws its own group adds the type's name.
root.fields.groupsItselfTypes = [
	'image',
	'checkbox',
	'radio',
	'button_group',
];
root.fields.groupsItself = ( type ) =>
	root.fields.groupsItselfTypes.indexOf( type ) >= 0;

// A type that draws rows of fields adds its name: the dialog of a block that has one is core's large one.
root.fields.roomyTypes = [];
const dialogSize = ( taken ) =>
	Object.keys( taken ).some(
		( key ) => root.fields.roomyTypes.indexOf( taken[ key ].component ) >= 0
	)
		? 'large'
		: 'medium';

const warned = {};

function warnMissing( type ) {
	if ( ! warned[ type ] && window.console ) {
		warned[ type ] = true;
		window.console.warn(
			'Easy Fields: no component is registered for the field type "' +
				type +
				'", so its attributes get a plain field.'
		);
	}
}

// A missing script must cost our field, never the field itself.
function PlainField( props ) {
	const id = props.field.id;
	const label = marked( props.field.label, props.field );
	const value = ( props.data || {} )[ id ];
	const named = props.inputId
		? { id: props.inputId }
		: { label, hideLabelFromVision: !! props.hideLabel };
	function set( next ) {
		const change = {};
		change[ id ] = next;
		props.onChange( change );
	}
	if (
		Array.isArray( props.choices ) &&
		props.choices.length &&
		'boolean' !== props.attributeType
	) {
		const choices = props.choices;
		const options = choices.map( ( choice ) => {
			return { label: String( choice ), value: String( choice ) };
		} );
		if ( choices.indexOf( value ) < 0 ) {
			options.unshift( { label: '', value: '' } );
		}
		return (
			<SelectControl
				{ ...named }
				help={ linked( props.field.help ) }
				value={
					undefined === value || null === value ? '' : String( value )
				}
				options={ options }
				disabled={ !! props.disabled }
				onChange={ ( text ) => {
					const index =
						options
							.map( ( o ) => {
								return o.value;
							} )
							.indexOf( text ) -
						( options.length - choices.length );
					set( index >= 0 ? choices[ index ] : undefined );
				} }
				__nextHasNoMarginBottom={ true }
				__next40pxDefaultSize={ true }
			/>
		);
	}
	switch ( props.attributeType ) {
		case 'boolean':
			return (
				<ToggleControl
					label={
						props.hideLabel ? (
							<VisuallyHidden>{ label }</VisuallyHidden>
						) : (
							label
						)
					}
					help={ linked( props.field.help ) }
					checked={ !! value }
					onChange={ set }
					disabled={ !! props.disabled }
					__nextHasNoMarginBottom={ true }
				/>
			);

		case 'number':
		case 'integer':
			if ( props.range && RangeControl ) {
				return (
					<RangeControl
						label={ label }
						hideLabelFromVision={ !! props.hideLabel }
						help={ linked( props.field.help ) }
						value={ 'number' === typeof value ? value : undefined }
						min={ props.range.min }
						max={ props.range.max }
						step={
							props.range.step ||
							( 'integer' === props.attributeType ? 1 : 0.01 )
						}
						disabled={ !! props.disabled }
						allowReset={ true }
						onChange={ ( next ) => {
							set(
								'number' === typeof next && ! isNaN( next )
									? next
									: undefined
							);
						} }
						__nextHasNoMarginBottom={ true }
						__next40pxDefaultSize={ true }
					/>
				);
			}
			const NumberInput = NumberControl || TextControl;
			return (
				<NumberInput
					{ ...named }
					help={ linked( props.field.help ) }
					type="number"
					step={ 'integer' === props.attributeType ? 1 : 'any' }
					value={
						null === value || undefined === value
							? ''
							: String( value )
					}
					disabled={ !! props.disabled }
					onChange={ ( text ) => {
						const number =
							'integer' === props.attributeType
								? parseInt( text, 10 )
								: parseFloat( text );
						set(
							'' === text || isNaN( number ) ? undefined : number
						);
					} }
					__nextHasNoMarginBottom={ true }
					__next40pxDefaultSize={ true }
				/>
			);

		case 'string':
			return (
				<TextControl
					{ ...named }
					help={ linked( props.field.help ) }
					value={ 'string' === typeof value ? value : '' }
					disabled={ !! props.disabled }
					onChange={ set }
					__nextHasNoMarginBottom={ true }
					__next40pxDefaultSize={ true }
				/>
			);

		default:
			return null;
	}
}

function typeInfo( type ) {
	const types = ( root.fieldsData || {} ).types || {};
	return types[ type ] || null;
}

// blank() is value_empty() of value-check.php, so the browser and the server agree on what is empty.
function isBlank( value, nested ) {
	if ( null === value || undefined === value ) {
		return true;
	}
	if ( 'string' === typeof value ) {
		return '' === value.trim();
	}
	if ( 'object' === typeof value ) {
		return Object.keys( value ).every( ( key ) =>
			isBlank( value[ key ], true )
		);
	}
	return !! nested && false === value;
}

function needed( options ) {
	return !! options && true === options.required;
}

const LINK = /<a\s([^<>]*)>([^<>]+)<\/a>/gi;
const LINK_PART = /\s*(href|target|rel)\s*=\s*(?:"([^"]*)"|'([^']*)')/gi;

// Read as a browser reads it: controls and spaces inside an address do not hide its scheme.
function linkOf( written ) {
	const parts = {};
	const rest = written.replace( LINK_PART, ( all, name, one, two ) => {
		parts[ name.toLowerCase() ] = undefined === one ? two : one;
		return '';
	} );
	const href = plainText( parts.href || '' ).replace(
		/[\u0000-\u0020]+/g,
		''
	);
	return '' === rest.trim() &&
		/^(?:https?:\/\/[^/\\]|mailto:|tel:|#|\/(?![/\\]))/i.test( href )
		? { href, blank: '_blank' === parts.target }
		: null;
}

function plainText( text ) {
	return text
		.replace( /&quot;/g, '"' )
		.replace( /&#0?39;/g, "'" )
		.replace( /&lt;/g, '<' )
		.replace( /&gt;/g, '>' )
		.replace( /&amp;/g, '&' );
}

// A text of help or a message with its links drawn from their parts, never as HTML; any other tag stays text.
function linked( text ) {
	if ( 'string' !== typeof text || text.indexOf( '<a' ) < 0 ) {
		return text;
	}
	const out = [];
	let from = 0;
	text.replace( LINK, ( all, written, label, at ) => {
		const link = linkOf( written );
		if ( link ) {
			out.push( text.slice( from, at ) );
			out.push(
				<a
					key={ at }
					href={ link.href }
					{ ...( link.blank
						? { target: '_blank', rel: 'noopener noreferrer' }
						: {} ) }
				>
					{ plainText( label ) }
				</a>
			);
			from = at + all.length;
		}
		return all;
	} );
	if ( ! out.length ) {
		return text;
	}
	out.push( text.slice( from ) );
	return out;
}

function marked( label, options ) {
	if ( ! needed( options ) ) {
		return label;
	}
	return (
		<Fragment>
			{ label } ({ __( 'Required', 'easy-fields' ) })
		</Fragment>
	);
}

function describe( input, id, on ) {
	const words = ( input.getAttribute( 'aria-describedby' ) || '' )
		.split( ' ' )
		.filter( ( word ) => word && word !== id );
	if ( on ) {
		words.push( id );
	}
	if ( words.length ) {
		input.setAttribute( 'aria-describedby', words.join( ' ' ) );
	} else {
		input.removeAttribute( 'aria-describedby' );
	}
}

function markInvalid( input, id, on ) {
	describe( input, id, on );
	if ( on ) {
		input.setAttribute( 'aria-invalid', 'true' );
	} else {
		input.removeAttribute( 'aria-invalid' );
	}
}

const FIELD_INPUT =
	'input:not([type="hidden"]):not([type="checkbox"]), textarea, select, [contenteditable="true"]';

function requiredMessage( input ) {
	let probe = input && input.validity ? input : null;
	if ( ! probe || ! probe.validationMessage ) {
		probe = window.document.createElement( 'input' );
		probe.required = true;
	}
	return probe.validationMessage || __( 'Required', 'easy-fields' );
}

function Checked( props ) {
	const box = useRef( null );
	const [ left, setLeft ] = useState( false );
	const required = needed( props.options );
	const invalid = required && isBlank( props.value );
	const shows = invalid && left;
	const id = props.id + '__invalid';
	useEffect( () => {
		const input = box.current && box.current.querySelector( FIELD_INPUT );
		if ( input ) {
			input.required = required;
			markInvalid( input, id, shows );
		}
	}, [ shows, id, required ] );
	if ( ! required ) {
		return props.children;
	}
	return (
		<div
			ref={ box }
			className="unleashwp-checked"
			onBlur={ () => {
				setLeft( true );
				if ( invalid ) {
					root.fields.tell();
				}
			} }
		>
			{ props.children }
			{ shows ? (
				<Text isDestructive id={ id }>
					{ requiredMessage(
						box.current && box.current.querySelector( FIELD_INPUT )
					) }
				</Text>
			) : null }
		</div>
	);
}

// JSON leaves undefined out and the server keeps what a request does not name, so a cleared field or cell goes out as null.
function toSend( value ) {
	if ( Array.isArray( value ) ) {
		return value.map( ( entry ) =>
			entry && 'object' === typeof entry && ! Array.isArray( entry )
				? Object.fromEntries(
						Object.entries( entry ).map( ( [ key, cell ] ) => [
							key,
							toSend( cell ),
						] )
					)
				: entry
		);
	}
	return undefined === value ? null : value;
}

root.fields.toSend = toSend;
root.fields.isBlank = isBlank;
root.fields.describe = describe;
root.fields.marked = marked;
root.fields.linked = linked;
root.fields.requiredMessage = requiredMessage;
root.fields.Checked = Checked;

function shown( value ) {
	if ( null === value || undefined === value || '' === value ) {
		return '';
	}
	return 'object' === typeof value
		? JSON.stringify( value )
		: String( value );
}

// Why a type is off or missing, as the plugin behind it says, or null.
function whyMissing( type ) {
	const missing = ( root.fieldsData || {} ).missing || {};
	return missing[ type ] || null;
}

// The note on a field whose type is off or missing: the plugin's words and its way out, else ours.
function MissingNotice( props ) {
	const texts = root.texts || {};
	const why = props.why || {};
	const type = props.type || why.type;
	const actions =
		why.url && why.link ? [ { label: why.link, url: why.url } ] : [];
	// A type nothing registers here may be a typo in the code, so its name is said.
	const ours =
		type && ! typeInfo( type )
			? (
					texts.lockedType ||
					/* translators: %s: field type name */
					__(
						'No active plugin adds the field type "%s", so only the plain value is shown. Activate the plugin it comes from.',
						'easy-fields'
					)
				).replace( '%s', type )
			: texts.locked ||
				__(
					'This field is not available on this site.',
					'easy-fields'
				);
	return (
		<Notice status="info" isDismissible={ false } actions={ actions }>
			{ why.message || ours }
		</Notice>
	);
}

// A type switched off or unknown keeps its stored value, never emptied.
function LockedField( props ) {
	const value = shown( props.value );
	return (
		// No input to point the label at, as with core's own locked fields.
		// eslint-disable-next-line @wordpress/no-base-control-with-label-without-id
		<BaseControl
			label={ props.label }
			help={ linked( props.help ) }
			__nextHasNoMarginBottom={ true }
		>
			<Flex
				direction="column"
				gap={ 2 }
				align="flex-start"
				justify="flex-start"
			>
				{ value ? <code>{ value }</code> : null }
				<MissingNotice why={ props.why } type={ props.type } />
			</Flex>
		</BaseControl>
	);
}

function controlProps( props ) {
	const id = props.id || 'value';
	const values = {};
	values[ id ] = props.value;
	return {
		data: values,
		field: {
			id,
			label: props.label || '',
			type: props.type,
			options: props.options || {},
			help: props.help,
			required: !! ( props.options && props.options.required ),
		},
		disabled: !! props.disabled,
		inputId: props.inputId,
		hideLabel: !! props.hideLabel,
		popoverPlacement: props.popoverPlacement,
		onChange( change ) {
			if (
				'function' === typeof props.onChange &&
				change &&
				Object.prototype.hasOwnProperty.call( change, id )
			) {
				props.onChange( change[ id ] );
			}
		},
	};
}

function Control( props ) {
	const info = typeInfo( props.type );
	let Component = root.fields.get( props.type );
	let state = info && info.active ? 'on' : 'locked';
	let inner;
	if (
		'on' === state &&
		! Component &&
		'array' !== info.attribute_type &&
		'object' !== info.attribute_type
	) {
		warnMissing( props.type );
		Component = PlainField;
	}
	if ( 'on' !== state || ! Component ) {
		state = 'locked';
		// A group or an options page draws the name already.
		const drawn =
			( props.inGroup || props.hideLabel ) &&
			! root.fields.namesItself( props.type, props.options );
		inner = (
			<LockedField
				label={ drawn ? undefined : props.label }
				help={ props.help }
				value={ props.value }
				why={ whyMissing( props.type ) }
				type={ props.type }
			/>
		);
	} else {
		const fieldProps = controlProps( props );
		fieldProps.attributeType =
			'string' === typeof props.attributeType
				? props.attributeType
				: info.attribute_type;
		inner = <Component { ...fieldProps } />;
	}
	// Standalone, the block's label names the group, unless the caller draws the name and passes inGroup.
	const group =
		'on' === state &&
		!! props.label &&
		! props.hideLabel &&
		! props.inGroup &&
		! root.fields.namesItself( props.type, props.options ) &&
		! root.fields.groupsItself( props.type ) &&
		! root.fields.oneInput( props.type, props.options );
	return (
		<div
			className="unleashwp-control"
			role={ group ? 'group' : undefined }
			aria-label={ group ? props.label : undefined }
			data-uwpf-control={ props.type }
			data-uwpf-state={ state }
		>
			{ inner }
		</div>
	);
}

function ToolbarButton( props ) {
	const info = typeInfo( props.type );
	const Toolbar = root.fields.getToolbar( props.type );
	if ( ! info || ! info.active || ! info.toolbar || ! Toolbar ) {
		return null;
	}
	return <Toolbar { ...controlProps( props ) } />;
}

root.fields.Control = Control;
root.fields.ToolbarButton = ToolbarButton;
root.fields.PlainField = PlainField;

const GROUPS = [ 'block', 'inline', 'other', 'parent' ];

const DYNAMIC_SOURCES = [ 'post', 'options', 'site' ];

// The sources a field says its value may come from: "dynamic" true or a list, on its options or on a plain field.
function dynamicSources( spec ) {
	const options = spec.options || {};
	const dynamic =
		undefined === options.dynamic ? spec.dynamic : options.dynamic;
	if ( true === dynamic ) {
		return DYNAMIC_SOURCES;
	}
	return Array.isArray( dynamic )
		? DYNAMIC_SOURCES.filter( ( source ) => dynamic.includes( source ) )
		: [];
}

function ToolbarField( props ) {
	const Wrapper =
		DropdownContentWrapper || __experimentalDropdownContentWrapper;
	return (
		<Dropdown
			// DataForm's own field dropdown: core gives it a width and padding, so no CSS of ours.
			popoverProps={ {
				placement: 'bottom-start',
				className: 'dataforms-layouts-panel__field-dropdown',
			} }
			renderToggle={ ( toggle ) => {
				return (
					<CoreToolbarButton
						icon={ props.icon || 'admin-generic' }
						label={ props.label }
						onClick={ toggle.onToggle }
						aria-expanded={ toggle.isOpen }
					/>
				);
			} }
			renderContent={ () => {
				return Wrapper ? (
					<Wrapper paddingSize="medium">{ props.control }</Wrapper>
				) : (
					props.control
				);
			} }
		/>
	);
}

// Core's own fields show only in the default editing mode (content-only patterns, disabled blocks), and so does this panel.
function FieldPanels( props ) {
	const mode = useBlockEditingMode();
	// Core gives help the id "<id>__help", which the control is then described by.
	const idBase = useInstanceId( FieldPanels, 'unleashwp-field' );
	if ( 'default' !== mode ) {
		return null;
	}
	const tools = {};
	const fields = [];
	// A rule may ask for a field that another panel draws.
	const ruled = ruleValues( props.all || props.taken, props.attributes );
	function addTool( group, node ) {
		group = GROUPS.indexOf( group ) < 0 ? 'other' : group;
		( tools[ group ] = tools[ group ] || [] ).push( node );
	}
	Object.keys( props.taken ).forEach( ( attribute ) => {
		const spec = props.taken[ attribute ];
		if (
			! root.fields.shown( spec.conditions, ruled ) ||
			( props.skip && props.skip[ attribute ] )
		) {
			return;
		}
		const fieldProps = {
			data: props.attributes,
			field: {
				id: attribute,
				label: spec.label || attribute,
				type: spec.component,
				options: spec.options || {},
			},
			onChange: props.setAttributes,
			attributeType: spec.attribute_type,
		};
		if ( 'string' === typeof fieldProps.field.options.help ) {
			fieldProps.field.help = fieldProps.field.options.help;
		} else if ( 'string' === typeof spec.help ) {
			fieldProps.field.help = spec.help;
		}
		fieldProps.field.required = true === fieldProps.field.options.required;
		// A bound value (Block Bindings) is not the stored one, so it is locked and never overwritten.
		const bindings =
			props.attributes &&
			props.attributes.metadata &&
			props.attributes.metadata.bindings;
		fieldProps.disabled = !! (
			bindings &&
			Object.prototype.hasOwnProperty.call( bindings, attribute ) &&
			bindings[ attribute ]
		);

		const bar =
			spec.toolbar_field && 'object' === typeof spec.toolbar_field
				? spec.toolbar_field
				: null;
		const Toolbar =
			bar && spec.toolbar
				? root.fields.getToolbar( spec.component )
				: null;
		if ( Toolbar ) {
			addTool(
				bar.group,
				<Toolbar key={ attribute } { ...fieldProps } />
			);
		}
		// A type off or missing: the stored value as core would draw it, a list or object read only, with the note.
		if ( spec.unavailable ) {
			// A list, an object or a value of no known type (its plugin is off) is shown, never edited.
			const scalar =
				[ 'string', 'number', 'integer', 'boolean' ].indexOf(
					spec.attribute_type
				) >= 0;
			fieldProps.choices = Array.isArray( spec.enum ) ? spec.enum : null;
			fieldProps.range =
				spec.range && 'object' === typeof spec.range
					? spec.range
					: null;
			fields.push( {
				key: attribute,
				width: widthOf( fieldProps.field.options ),
				label: fieldProps.field.label,
				locked: ! scalar,
				node: (
					<div
						className="unleashwp-control"
						data-uwpf-control={ spec.unavailable.type }
						data-uwpf-state="missing"
					>
						{ scalar ? (
							<Flex
								direction="column"
								gap={ 2 }
								align="stretch"
								justify="flex-start"
							>
								<PlainField { ...fieldProps } />
								<MissingNotice why={ spec.unavailable } />
							</Flex>
						) : (
							<LockedField
								label={ fieldProps.field.label }
								help={ fieldProps.field.help }
								value={ props.attributes[ attribute ] }
								why={ spec.unavailable }
							/>
						) }
					</div>
				),
			} );
			return;
		}
		let Component =
			'' === spec.component ? null : root.fields.get( spec.component );
		if ( ! Component ) {
			if ( '' !== spec.component ) {
				warnMissing( spec.component );
			}
			if (
				'array' === spec.attribute_type ||
				'object' === spec.attribute_type
			) {
				return;
			}
			Component = PlainField;
			fieldProps.choices = Array.isArray( spec.enum ) ? spec.enum : null;
			fieldProps.range =
				spec.range && 'object' === typeof spec.range
					? spec.range
					: null;
		}
		let control = <Component { ...fieldProps } />;
		const sources = dynamicSources( spec );
		if ( sources.length ) {
			// A plugin may put a button beside the input, or a chip in its place while the field is bound.
			control = applyFilters( 'easyFields.dynamicInput', control, {
				attribute,
				spec,
				label: fieldProps.field.label,
				sources,
				// Whether the field's label is drawn outside the input, so a replacement need not draw it again.
				labelled: PlainField !== Component && !! BaseControl,
				bound: !! fieldProps.disabled,
				attributes: props.attributes,
				setAttributes: props.setAttributes,
				clientId: props.clientId,
			} );
		}

		if (
			PlainField !== Component &&
			BaseControl &&
			BaseControl.VisualLabel
		) {
			const help =
				true === Component.ownsHelp ? undefined : fieldProps.field.help;
			const id = idBase + '-' + attribute;
			control = (
				<BaseControl
					id={ id }
					help={ linked( help ) }
					__nextHasNoMarginBottom={ true }
				>
					{ root.fields.namesItself(
						spec.component,
						fieldProps.field.options
					) ? null : (
						<BaseControl.VisualLabel id={ id + '__label' }>
							{ marked(
								fieldProps.field.label,
								fieldProps.field
							) }
						</BaseControl.VisualLabel>
					) }
					{ ! root.fields.oneInput(
						spec.component,
						fieldProps.field.options
					) &&
					( help ||
						! (
							root.fields.namesItself(
								spec.component,
								fieldProps.field.options
							) || root.fields.groupsItself( spec.component )
						) ) ? (
						<div
							role="group"
							aria-labelledby={
								root.fields.namesItself(
									spec.component,
									fieldProps.field.options
								)
									? undefined
									: id + '__label'
							}
							aria-describedby={
								help ? id + '__help' : undefined
							}
						>
							{ control }
						</div>
					) : (
						control
					) }
				</BaseControl>
			);
		}
		if ( bar && ! Toolbar ) {
			addTool(
				bar.group,
				<ToolbarField
					key={ attribute }
					icon={ bar.icon }
					label={ fieldProps.field.label }
					control={ control }
				/>
			);
		}
		if ( ! bar || false !== bar.sidebar ) {
			fields.push( {
				key: attribute,
				width: widthOf( fieldProps.field.options ),
				label: fieldProps.field.label,
				locked: !! fieldProps.disabled,
				node: (
					<Checked
						id={ idBase + '-' + attribute }
						options={ fieldProps.field }
						value={ props.attributes[ attribute ] }
					>
						{ control }
					</Checked>
				),
			} );
		}
	} );
	const laid = Array.isArray( props.layout ) && props.layout.length;
	// A layout whose fields all sit in the toolbar would draw an empty panel; a message in it still counts.
	const holds =
		laid &&
		props.layout.some( ( section ) =>
			section.items.some( ( item ) => ! item.field )
		);
	let panel = null;
	if ( holds || fields.length ) {
		const body = (
			<div data-uwpf-client={ props.clientId }>
				{ laid ? (
					<LaidOut
						layout={ props.layout }
						fields={ fields }
						values={ ruled }
					/>
				) : (
					stack(
						fields.map( ( f ) => {
							return (
								<Cell key={ f.key } width={ f.width }>
									{ f.node }
								</Cell>
							);
						} )
					)
				) }
			</div>
		);
		panel = props.bare ? (
			body
		) : (
			<PanelBody
				className="unleashwp-fields-settings"
				title={
					props.title ||
					said( 'settings', __( 'Settings', 'easy-fields' ) )
				}
			>
				{ body }
			</PanelBody>
		);
	}
	return (
		<Fragment>
			{ Object.keys( tools ).map( ( group ) => {
				return (
					<BlockControls key={ group } group={ group }>
						{ tools[ group ] }
					</BlockControls>
				);
			} ) }
			{ 'function' === typeof props.place ? (
				props.place( panel )
			) : (
				<InspectorControls group={ props.group }>
					{ panel }
				</InspectorControls>
			) }
		</Fragment>
	);
}

function LaidOut( props ) {
	const named = {};
	props.layout.forEach( ( section ) => {
		section.items.forEach( ( item ) => {
			if ( item.field ) {
				named[ item.field ] = true;
			}
		} );
	} );
	const first =
		'' === props.layout[ 0 ].type
			? props.layout[ 0 ].items
					.map( ( item ) => {
						return item.field;
					} )
					.filter( Boolean )
			: [];
	const nodes = {};
	const loose = [];
	props.fields.forEach( ( f ) => {
		const node = (
			<Cell key={ f.key } width={ f.width }>
				{ f.node }
			</Cell>
		);
		nodes[ f.key ] = node;
		if ( first.indexOf( f.key ) >= 0 || ! named[ f.key ] ) {
			loose.push( node );
		}
	} );
	const rest = props.layout.map( ( section, i ) => {
		return 0 === i && '' === section.type
			? Object.assign( {}, section, {
					items: section.items.filter( ( item ) => {
						return ! item.field;
					} ),
				} )
			: section;
	} );
	return stack(
		loose.concat(
			Sections( {
				sections: rest,
				nodes,
				values: props.values,
				flat: true,
			} )
		)
	);
}

function Message( props ) {
	const lines = String( props.message || '' ).split( /\r?\n/ );
	const text = lines.map( ( line, i ) => {
		return (
			<Fragment key={ i }>
				{ i ? <br /> : null }
				{ linked( line ) }
			</Fragment>
		);
	} );
	return (
		<div className="unleashwp-message">
			{ props.label && BaseControl && BaseControl.VisualLabel ? (
				<BaseControl.VisualLabel>
					{ props.label }
				</BaseControl.VisualLabel>
			) : null }
			{ Text ? <Text as="p">{ text }</Text> : <p>{ text }</p> }
		</div>
	);
}

// Carries the field's width; the row around it is built by inRows.
function Cell( props ) {
	return props.children;
}

const widthOf = ( options ) => {
	const width = ( options || {} ).field_width;
	return 'number' === typeof width && width >= 10 && width < 100
		? width
		: undefined;
};

// Neighbours with a width share a row; the row falls into one column where it is too narrow (ui.css).
function inRows( nodes ) {
	const out = [];
	let row = null;
	nodes.forEach( ( node ) => {
		const width = node && node.type === Cell ? node.props.width : undefined;
		if ( ! width ) {
			row = null;
			out.push( node );
			return;
		}
		if ( ! row ) {
			row = [];
			out.push( row );
		}
		row.push( node );
	} );
	return out.map( ( one ) =>
		Array.isArray( one ) ? (
			<div key={ 'row-' + one[ 0 ].key } className="unleashwp-fields-row">
				<div className="unleashwp-fields-row__cells">
					{ one.map( ( node ) => (
						<div
							key={ node.key }
							className="unleashwp-fields-row__cell"
							style={ {
								'--unleashwp-field-width': node.props.width,
							} }
						>
							{ node }
						</div>
					) ) }
				</div>
			</div>
		) : (
			one
		)
	);
}

function stack( list ) {
	const nodes = inRows( list );
	return VStack ? (
		<VStack className="unleashwp-fields-stack" spacing={ 4 }>
			{ nodes }
		</VStack>
	) : (
		nodes
	);
}

function TabRow( props ) {
	const ref = useRef( null );
	useEffect( () => {
		const list =
			ref.current &&
			ref.current.querySelector( '.components-tab-panel__tabs' );
		if ( ! list ) {
			return undefined;
		}
		const view = list.ownerDocument.defaultView;
		function mark() {
			const start = Math.abs( list.scrollLeft );
			list.classList.toggle( 'is-overflowing-first', start > 1 );
			list.classList.toggle(
				'is-overflowing-last',
				start + list.clientWidth < list.scrollWidth - 1
			);
		}
		function wraps() {
			const tabs = list.children;
			return (
				tabs.length > 1 &&
				tabs[ tabs.length - 1 ].offsetTop > tabs[ 0 ].offsetTop
			);
		}
		function fit() {
			list.classList.remove( 'is-tight' );
			list.classList.toggle( 'is-tight', wraps() );
		}
		list.addEventListener( 'scroll', mark );
		// is-tight can change the row from two lines to one, so it is measured in the next frame, or the browser reports a ResizeObserver loop.
		let frame = 0;
		const sized = view.ResizeObserver
			? new view.ResizeObserver( () => {
					view.cancelAnimationFrame( frame );
					frame = view.requestAnimationFrame( fit );
				} )
			: null;
		if ( sized ) {
			sized.observe( list, { box: 'border-box' } );
		}
		const named = view.MutationObserver
			? new view.MutationObserver( fit )
			: null;
		if ( named ) {
			named.observe( list, {
				childList: true,
				subtree: true,
				characterData: true,
			} );
		}
		const fonts = list.ownerDocument.fonts;
		let live = true;
		if ( fonts && fonts.ready ) {
			fonts.ready.then( () => live && fit() );
		}
		fit();
		return () => {
			live = false;
			view.cancelAnimationFrame( frame );
			list.removeEventListener( 'scroll', mark );
			if ( sized ) {
				sized.disconnect();
			}
			if ( named ) {
				named.disconnect();
			}
		};
	}, [] );
	return <TabPanel ref={ ref } { ...props } />;
}

/**
 * @param {Object} props sections, values, nodes (field name => drawn control), wrap( node, key ) for a tab row,
 *                       flat (accordions as plain rows), bare (core's form-table rows), sideTabs (tab placement "left"),
 *                       reveal (field name => turn: the part that holds the field opens, anew with a higher turn).
 */
function Sections( props ) {
	const values = props.values || {};
	const out = [];
	let tabs = null;
	let panel = null;
	const reveal = props.reveal || {};
	const turnOf = ( section ) =>
		Math.max(
			0,
			...section.items.map( ( item ) => reveal[ item.field ] || 0 )
		);
	// Core reads the tab or panel to open only on mounting, so a new key mounts it again.
	const turned = ( key, turn ) => ( turn ? key + '-' + turn : key );
	const pile = props.bare ? inRows : stack;
	function items( section ) {
		return section.items
			.map( ( item ) => {
				if ( item.field ) {
					return props.nodes[ item.field ] || null;
				}
				if ( ! root.fields.shown( item.conditions, values ) ) {
					return null;
				}
				return props.bare ? (
					<p key={ 'message-' + item.name } className="description">
						{ item.label ? (
							<strong>{ item.label + ' ' }</strong>
						) : null }
						{ String( item.message || '' )
							.split( /\r?\n/ )
							.map( ( line, i ) => (
								<Fragment key={ i }>
									{ i ? <br /> : null }
									{ linked( line ) }
								</Fragment>
							) ) }
					</p>
				) : (
					<Message
						key={ 'message-' + item.name }
						label={ item.label }
						message={ item.message }
					/>
				);
			} )
			.filter( Boolean );
	}
	function closeTabs() {
		if ( tabs && tabs.length ) {
			const row = tabs;
			const left = props.sideTabs && 'left' === row[ 0 ].placement;
			const turn = Math.max( ...row.map( turnOf ) );
			const opens = turn && row.find( ( tab ) => turn === turnOf( tab ) );
			const Row = left || props.bare ? TabPanel : TabRow;
			out.push(
				( props.wrap || ( ( node ) => node ) )(
					<Row
						key={ turned( 'tabs-' + row[ 0 ].name, turn ) }
						initialTabName={ opens ? opens.name : undefined }
						className={
							left
								? 'unleashwp-tabs-side'
								: ( ! props.bare && 'unleashwp-tabs' ) ||
									undefined
						}
						orientation={ left ? 'vertical' : undefined }
						tabs={ row.map( ( tab ) => {
							return { name: tab.name, title: tab.label };
						} ) }
					>
						{ ( tab ) => {
							const found = row.find( ( one ) => {
								return one.name === tab.name;
							} );
							if ( ! found ) {
								return null;
							}
							return Spacer && ! left && ! props.bare ? (
								<Spacer marginTop={ 4 } marginBottom={ 0 }>
									{ stack( items( found ) ) }
								</Spacer>
							) : (
								pile( items( found ) )
							);
						} }
					</Row>,
					'tabs-' + row[ 0 ].name
				)
			);
		}
		tabs = null;
	}
	function closePanel() {
		if ( panel && panel.length ) {
			out.push(
				<Panel key={ 'panel-' + panel[ 0 ].key }>{ panel }</Panel>
			);
		}
		panel = null;
	}
	( props.sections || [] ).forEach( ( section ) => {
		if ( 'tab' !== section.type ) {
			closeTabs();
		}
		if ( 'accordion' !== section.type ) {
			closePanel();
		}
		if (
			! root.fields.shown( section.conditions, values ) ||
			! items( section ).length
		) {
			return;
		}
		if ( 'tab' === section.type ) {
			( tabs = tabs || [] ).push( section );
		} else if ( 'accordion' === section.type ) {
			const body = (
				<PanelBody
					key={ turned(
						'accordion-' + section.name,
						turnOf( section )
					) }
					className={ props.flat ? 'unleashwp-accordion' : undefined }
					title={ section.label }
					initialOpen={ !! section.open || turnOf( section ) > 0 }
				>
					{ pile( items( section ) ) }
				</PanelBody>
			);
			if ( props.wrap || props.flat || props.bare || ! Panel ) {
				out.push( body );
			} else {
				( panel = panel || [] ).push( body );
			}
		} else if ( props.wrap ) {
			const list = items( section );
			if ( list.length ) {
				out.push( props.wrap( stack( list ), 'plain' ) );
			}
		} else {
			out.push(
				...( props.bare
					? inRows( items( section ) )
					: items( section ) )
			);
		}
	} );
	closeTabs();
	closePanel();
	return out;
}

root.fields.sectionShown = ( sections, name, values ) =>
	( sections || [] ).every(
		( section ) =>
			! section.conditions ||
			! section.items.some( ( item ) => item.field === name ) ||
			root.fields.shown( section.conditions, values )
	);

root.fields.Message = Message;
root.fields.Sections = Sections;
root.fields.Cell = Cell;
root.fields.widthOf = widthOf;
root.fields.inRows = inRows;

/** @param {Object} props group (title, sections, plain), specs and conditions by "meta.<key>", meta, onChange. */
function GroupFields( props ) {
	const group = props.group;
	const specs = props.specs || {};
	const conditions = props.conditions || {};
	const meta = props.meta || {};
	const nodes = {};
	group.sections.forEach( ( section ) => {
		section.items.forEach( ( one ) => {
			const name = one.field;
			const id = 'meta.' + name;
			const spec = specs[ id ];
			const own = ( group.plain || {} )[ name ];
			if (
				! name ||
				( ! spec && ! own ) ||
				( conditions[ id ] &&
					! root.fields.shown( conditions[ id ], meta ) )
			) {
				return;
			}
			const set = ( value ) => {
				const edit = {};
				edit[ name ] = toSend( value );
				props.onChange( edit );
			};
			if ( ! spec ) {
				nodes[ name ] = (
					<Checked
						key={ name }
						id={ id }
						options={ own }
						value={ meta[ name ] }
					>
						<PlainField
							data={ meta }
							field={ {
								id: name,
								label: own.label,
								help: own.help,
								required: needed( own ),
							} }
							attributeType={ own.attribute_type }
							choices={ own.enum }
							onChange={ ( change ) => set( change[ name ] ) }
						/>
					</Checked>
				);
				return;
			}
			const named =
				root.fields.namesItself( spec.type, spec.options ) ||
				root.fields.groupsItself( spec.type );
			nodes[ name ] = (
				<div
					key={ name }
					role={ named ? undefined : 'group' }
					aria-labelledby={ named ? undefined : id + '__label' }
				>
					{ root.fields.namesItself(
						spec.type,
						spec.options
					) ? null : (
						<BaseControl.VisualLabel id={ id + '__label' }>
							{ marked( spec.label, spec.options ) }
						</BaseControl.VisualLabel>
					) }
					<Checked
						id={ id }
						options={ spec.options }
						value={ meta[ name ] }
					>
						<Control
							inGroup={ true }
							id={ id }
							type={ spec.type }
							label={ spec.label }
							help={ spec.help }
							options={ spec.options }
							attributeType={ spec.attribute_type }
							value={ meta[ name ] }
							onChange={ set }
						/>
					</Checked>
				</div>
			);
		} );
	} );
	Object.keys( nodes ).forEach( ( name ) => {
		const spec = specs[ 'meta.' + name ];
		nodes[ name ] = (
			<Cell
				key={ name }
				width={ widthOf( spec ? spec.options : group.plain[ name ] ) }
			>
				{ nodes[ name ] }
			</Cell>
		);
	} );
	const drawn = Sections( {
		sections: group.sections,
		nodes,
		values: meta,
		flat: true,
	} );
	return drawn.length ? stack( drawn ) : null;
}

root.fields.GroupFields = GroupFields;

function ModalBody( props ) {
	const ref = useRef( null );
	const [ more, setMore ] = useState( false );
	useEffect( () => {
		const body = ref.current;
		if ( ! body ) {
			return undefined;
		}
		const view = body.ownerDocument.defaultView;
		function look() {
			setMore(
				body.scrollTop + body.clientHeight < body.scrollHeight - 1
			);
		}
		body.addEventListener( 'scroll', look );
		const sized = view.ResizeObserver
			? new view.ResizeObserver( look )
			: null;
		if ( sized ) {
			sized.observe( body );
			Array.from( body.children ).forEach( ( child ) =>
				sized.observe( child )
			);
		}
		look();
		return () => {
			body.removeEventListener( 'scroll', look );
			if ( sized ) {
				sized.disconnect();
			}
		};
	}, [] );
	return (
		<Fragment>
			<div className="unleashwp-fields-modal__body" ref={ ref }>
				{ props.children }
			</div>
			<div
				className={
					'unleashwp-fields-modal__footer' +
					( more ? ' has-more' : '' )
				}
			>
				{ props.footer }
			</div>
		</Fragment>
	);
}
root.fields.ModalBody = ModalBody;
root.fields.TabRow = TabRow;

function usePostGroupFields( props ) {
	const meta = useSelect(
		( store ) => store( 'core/editor' ).getEditedPostAttribute( 'meta' ),
		[]
	);
	return GroupFields( {
		group: props.group,
		specs: props.specs,
		conditions: props.conditions,
		meta,
		onChange: ( edit ) =>
			dispatch( 'core/editor' ).editPost( { meta: edit } ),
	} );
}

function PostGroupPanel( props ) {
	const fields = usePostGroupFields( props );
	if ( ! fields ) {
		return null;
	}
	const DocumentPanel = props.Panel;
	return (
		<DocumentPanel
			name={ props.name }
			title={ props.group.title }
			className="unleashwp-post-group"
		>
			{ fields }
		</DocumentPanel>
	);
}

function PostGroupPlain( props ) {
	const fields = usePostGroupFields( props );
	if ( ! fields ) {
		return null;
	}
	const DocumentPanel = props.Panel;
	return (
		<DocumentPanel
			name={ props.name }
			title={ props.group.title }
			className="unleashwp-post-group is-plain"
		>
			{ () => (
				<Fragment>
					{ props.group.title ? (
						<Heading
							className="unleashwp-post-group__title"
							level={ 2 }
						>
							{ props.group.title }
						</Heading>
					) : null }
					{ fields }
				</Fragment>
			) }
		</DocumentPanel>
	);
}

function PostGroupMainFields( props ) {
	const fields = usePostGroupFields( props );
	return fields || null;
}

// What a refused save waits for is named beside the button, as the fields themselves are out of sight.
function missingLabels( props, meta ) {
	const conditions = props.conditions || {};
	const out = [];
	props.group.sections.forEach( ( section ) => {
		if ( ! root.fields.shown( section.conditions, meta ) ) {
			return;
		}
		section.items.forEach( ( { field: name } ) => {
			const id = 'meta.' + name;
			const spec = ( props.specs || {} )[ id ];
			const own = ( props.group.plain || {} )[ name ];
			if (
				name &&
				( spec || own ) &&
				needed( spec ? spec.options : own ) &&
				( ! conditions[ id ] ||
					root.fields.shown( conditions[ id ], meta ) ) &&
				isBlank( meta[ name ] )
			) {
				out.push( ( spec || own ).label );
			}
		} );
	} );
	return out;
}

const roomy = ( group, specs ) =>
	group.sections.some( ( section ) =>
		section.items.some( ( item ) => {
			const spec = ( specs || {} )[ 'meta.' + item.field ];
			return !! spec && root.fields.roomyTypes.indexOf( spec.type ) >= 0;
		} )
	);

function PostGroupModal( props ) {
	const [ open, setOpen ] = useState( false );
	const meta =
		useSelect(
			( store ) =>
				store( 'core/editor' ).getEditedPostAttribute( 'meta' ),
			[]
		) || {};
	const DocumentPanel = props.Panel;
	const title =
		props.group.title ||
		said( 'settings', __( 'Settings', 'easy-fields' ) );
	const missing = missingLabels( props, meta );
	const close = () => setOpen( false );
	return (
		<Fragment>
			<DocumentPanel
				name={ props.name }
				title={ title }
				className="unleashwp-post-group is-plain"
			>
				{ () => (
					<Fragment>
						<Heading
							className="unleashwp-post-group__title"
							level={ 2 }
						>
							{ title }
						</Heading>
						<Button
							variant="secondary"
							className="unleashwp-fields-edit-button"
							aria-haspopup="dialog"
							aria-label={ root.fields.named(
								title,
								said(
									'editFields',
									__( 'Edit fields', 'easy-fields' )
								)
							) }
							onClick={ () => setOpen( true ) }
						>
							{ said(
								'editFields',
								__( 'Edit fields', 'easy-fields' )
							) }
						</Button>
						{ missing.length ? (
							<p className="components-base-control__help">
								{ missing.join( ', ' ) }:{ ' ' }
								{ requiredMessage( null ) }
							</p>
						) : null }
					</Fragment>
				) }
			</DocumentPanel>
			{ open ? (
				<Modal
					title={ title }
					className="unleashwp-fields-modal"
					size={
						roomy( props.group, props.specs ) ? 'large' : 'medium'
					}
					focusOnMount="firstContentElement"
					onRequestClose={ close }
				>
					<ModalBody
						footer={
							<Flex justify="flex-end">
								<Button
									variant="primary"
									__next40pxDefaultSize={ true }
									onClick={ close }
								>
									{ said(
										'done',
										__( 'Done', 'easy-fields' )
									) }
								</Button>
							</Flex>
						}
					>
						<PostGroupMainFields { ...props } />
					</ModalBody>
				</Modal>
			) : null }
		</Fragment>
	);
}

// The meta box mounts before the editor holds the post, and a control like LinkControl opens as a form for good when first drawn empty.
function PostGroupMain( props ) {
	const loaded = useSelect(
		( store ) => !! store( 'core/editor' ).getCurrentPost().id,
		[]
	);
	return loaded ? <PostGroupMainFields { ...props } /> : null;
}

// The meta box's mount point is printed with the page, but a slow editor may place it later.
function whenPresent( id, mount ) {
	const found = document.getElementById( id );
	if ( found ) {
		mount( found );
		return;
	}
	if ( ! window.MutationObserver ) {
		return;
	}
	const watch = new window.MutationObserver( () => {
		const node = document.getElementById( id );
		if ( node ) {
			watch.disconnect();
			mount( node );
		}
	} );
	watch.observe( document.body, { childList: true, subtree: true } );
}

/**
 * The post editor's scripts are read at call time, because this file loads in every block editor.
 * A group at "main" is drawn once, into its meta box below the content, and not in the sidebar.
 *
 * @param {string} postType The edited post's type.
 */
root.fields.postPanels = ( postType ) => {
	const wp = window.wp || {};
	const DocumentPanel =
		( wp.editor && wp.editor.PluginDocumentSettingPanel ) ||
		( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	const layout = ( root.entityLayout || {} )[ postType ] || {};
	const groups = layout.groups || {};
	const all = Object.keys( groups );
	const ids = all.filter( ( id ) => 'main' !== groups[ id ].position );
	const specs = ( root.entityFields || {} )[ postType ];
	const conditions = ( root.entityConditions || {} )[ postType ];
	const main = all.filter( ( id ) => 'main' === groups[ id ].position );
	if ( main.length ) {
		// Core starts with its meta box area closed, which would hide the fields; what the user chose wins over a default.
		dispatch( 'core/preferences' )?.setDefaults?.( 'core/edit-post', {
			metaBoxesMainIsOpen: true,
		} );
	}
	main.forEach( ( id ) =>
		whenPresent( id + '-main', ( node ) =>
			createRoot( node ).render(
				<PostGroupMain
					group={ groups[ id ] }
					specs={ specs }
					conditions={ conditions }
				/>
			)
		)
	);
	if ( ! DocumentPanel || ! wp.plugins || ! ids.length ) {
		return;
	}
	wp.plugins.registerPlugin( 'unleashwp-post-fields', {
		render: () => (
			<Fragment>
				{ ids.map( ( id ) => {
					const group = groups[ id ];
					const style = group.style || 'plain';
					if ( 'modal' === group.position ) {
						return (
							<PostGroupModal
								key={ id }
								name={ id }
								Panel={ DocumentPanel }
								group={ group }
								specs={ specs }
								conditions={ conditions }
							/>
						);
					}
					if ( 'panel' === style ) {
						return (
							<PostGroupPanel
								key={ id }
								name={ id }
								Panel={ DocumentPanel }
								group={ group }
								specs={ specs }
								conditions={ conditions }
							/>
						);
					}
					return 'plain' === style ? (
						<PostGroupPlain
							key={ id }
							name={ id }
							Panel={ DocumentPanel }
							group={ group }
							specs={ specs }
							conditions={ conditions }
						/>
					) : null;
				} ) }
			</Fragment>
		),
	} );
};

root.fields.FieldPanels = FieldPanels;

const MODES = [ 'sidebar', 'inline', 'panel', 'live' ];

function editMode( name ) {
	const mode = ( data.modes || {} )[ name ];
	return MODES.indexOf( mode ) >= 0 ? mode : 'sidebar';
}

const keptAside = ( spec ) => 'sidebar' === ( spec.options || {} ).edit_in;

// The layout of the sidebar's part: only its fields, so a message shows once, with the others.
const layoutAside = ( layout, aside ) =>
	layout &&
	layout.map( ( section ) => ( {
		...section,
		items: section.items.filter( ( item ) => aside[ item.field ] ),
	} ) );

function said( key, fallback ) {
	const texts = root.texts || {};
	return 'string' === typeof texts[ key ] ? texts[ key ] : fallback;
}

function isEmpty( taken, attributes, name ) {
	const type = getBlockType( name );
	const defaults = ( type && type.attributes ) || {};
	return Object.keys( taken ).every( ( key ) => {
		const value = ( attributes || {} )[ key ];
		if (
			undefined === value ||
			null === value ||
			'' === value ||
			( Array.isArray( value ) && ! value.length )
		) {
			return true;
		}
		const spec = defaults[ key ];
		return (
			!! spec &&
			Object.prototype.hasOwnProperty.call( spec, 'default' ) &&
			JSON.stringify( spec.default ) === JSON.stringify( value )
		);
	} );
}

function blockElement( clientId ) {
	const docs = [ document ];
	document
		.querySelectorAll( 'iframe[name="editor-canvas"]' )
		.forEach( ( frame ) => {
			docs.unshift( frame.contentDocument );
		} );
	for ( const doc of docs ) {
		const found = doc && doc.getElementById( 'block-' + clientId );
		if ( found ) {
			return found;
		}
	}
	return null;
}

// The fields mount a few frames after the click; the first one takes the typing.
const inSidebar = ( clientId ) =>
	document.querySelector(
		`.block-editor-block-inspector [data-uwpf-client="${ clientId }"] :is(input, textarea, select)`
	);
const inBlock = ( clientId ) => {
	const el = blockElement( clientId );
	return (
		el &&
		el.querySelector(
			'.unleashwp-fields-inline__body :is(input, textarea, select, button)'
		)
	);
};
function focusFirst( find, clientId, frame, tries ) {
	const field = find( clientId );
	if ( field ) {
		field.focus();
	} else if ( tries ) {
		frame.current = window.requestAnimationFrame( () =>
			focusFirst( find, clientId, frame, tries - 1 )
		);
	}
}

// Our markup in place of core's preview still needs core's wrapper props, or the block cannot be selected.
function InPlace( props ) {
	return (
		<div { ...useBlockProps( { className: props.className } ) }>
			{ props.children }
		</div>
	);
}

function EmptyBlock( props ) {
	const type = getBlockType( props.name ) || {};
	return (
		<Placeholder
			className="unleashwp-fields-placeholder"
			icon={ BlockIcon ? <BlockIcon icon={ type.icon } /> : null }
			label={ type.title || props.name }
			instructions={ said(
				'emptyBlock',
				__( 'Fill in the fields to show this block.', 'easy-fields' )
			) }
		>
			<Button variant="primary" onClick={ props.onEdit }>
				{ said( 'edit', __( 'Edit', 'easy-fields' ) ) }
			</Button>
		</Placeholder>
	);
}

const ServerSideRender =
	serverRender && ( serverRender.ServerSideRender || serverRender.default );

// A render.php that returns early prints nothing, and core then writes a note of its own. An empty preview instead, so
// it counts as blank like markup without a word in it.
function NoOutput( { className } ) {
	return <div className={ className } />;
}

function previewArgs( context, name ) {
	const postId = ( context || {} ).postId;
	return {
		...( 'number' === typeof postId && Number.isInteger( postId )
			? { post_id: postId }
			: {} ),
		...( holding[ name ] ? { unleashwp_inner: 1 } : {} ),
	};
}

const INNER = 'unleashwp-fields-inner';

// Only the block's own inner blocks: "box" may itself stand inside those of another block.
function inInner( el, box ) {
	const host = el.closest( '.' + INNER );
	return !! host && box.contains( host );
}

// Every element beside the inner blocks, up to the preview: "inert" on the whole would reach into them too.
function restInert( box, host ) {
	for ( let el = host; el !== box; el = el.parentElement ) {
		// Printed twice, $content moves on to a place the first one had closed.
		el.inert = false;
		Array.prototype.forEach.call( el.parentElement.children, ( other ) => {
			if ( other !== el ) {
				other.inert = true;
			}
		} );
	}
}

// The inner blocks live in an element of their own, which moves to where the server printed $content each time core
// draws the preview anew. Drawn inside the preview they would be mounted again and lose the cursor.
function InnerSpot( { name, box, inert } ) {
	const [ host, setHost ] = useState( null );
	// An element that holds nothing but $content is often a grid: the blocks take its place, so they are its children here too.
	const [ frame, setFrame ] = useState( {} );
	// Core reads "template" from the block type; as a prop it is deprecated.
	const { template, ...settings } = holding[ name ];
	const { children, ...list } = useInnerBlocksProps( frame.props, settings );
	useLayoutEffect( () => {
		const own = box.current.ownerDocument.createElement( 'div' );
		own.className = INNER;
		own.style.display = 'contents';
		setHost( own );
	}, [ box ] );
	useLayoutEffect( () => {
		const all = box.current;
		if ( ! host || ! all ) {
			return undefined;
		}
		const focus = keepFocus( host );
		function place() {
			// A nested block's preview has a mark of its own.
			const mark = Array.prototype.find.call(
				all.querySelectorAll( '[data-unleashwp-inner]' ),
				( one ) => ! host.contains( one )
			);
			if ( mark ) {
				const parent = mark.parentElement;
				const alone =
					! parent.matches( '.unleashwp-fields-preview' ) &&
					1 === parent.children.length &&
					'' === parent.textContent.trim();
				setFrame(
					alone
						? { tag: parent.localName, props: propsOf( parent ) }
						: {}
				);
				( alone ? parent : mark ).replaceWith( host );
				focus.back();
			} else if (
				host.parentElement === all
					? host !== all.lastChild
					: ! all.contains( host )
			) {
				// Loading, an error, or a render.php that never prints $content: the blocks stay within reach.
				setFrame( {} );
				all.append( host );
				focus.back();
			}
			if ( inert ) {
				restInert( all, host );
			}
		}
		const observer = new all.ownerDocument.defaultView.MutationObserver(
			place
		);
		observer.observe( all, { childList: true, subtree: true } );
		place();
		return () => {
			observer.disconnect();
			focus.stop();
		};
	}, [ box, host, inert ] );
	const Tag = frame.tag || 'div';
	return host
		? createPortal( <Tag { ...list }>{ children }</Tag>, host )
		: null;
}

// The browser drops focus and cursor when the preview is swapped, also in the middle of a word. Noted at every step, as
// they are gone by the time the swap shows.
function keepFocus( host ) {
	const doc = host.ownerDocument;
	let last = null;
	function note() {
		const el = doc.activeElement;
		const at = doc.getSelection();
		// After a click core focuses the whole canvas, and only the cursor is in the text.
		if (
			host.contains( el ) ||
			( el === doc.body && host.contains( at.anchorNode ) )
		) {
			last = [
				el,
				at.anchorNode,
				at.anchorOffset,
				at.focusNode,
				at.focusOffset,
			];
		} else if ( host.isConnected ) {
			// Left on purpose: a swap must not call it back.
			last = null;
		}
	}
	// By the time this runs, an element that lost the focus to a swap is out of the document or has it again.
	const left = () => Promise.resolve().then( note );
	const events = {
		focusin: note,
		input: note,
		selectionchange: note,
		focusout: left,
	};
	Object.keys( events ).forEach( ( name ) =>
		doc.addEventListener( name, events[ name ] )
	);
	note();
	return {
		back() {
			// The canvas is a frame, and what is typed in the sidebar or a dialog leaves no trace in it.
			if (
				! last ||
				! doc.hasFocus() ||
				doc.activeElement !== doc.body
			) {
				return;
			}
			const [ el, anchor, start, end, stop ] = last;
			if ( host.contains( el ) ) {
				el.focus( { preventScroll: true } );
			}
			if ( host.contains( anchor ) && host.contains( end ) ) {
				// An undo may have shortened the text since.
				const upTo = ( node, at ) =>
					Math.min(
						at,
						( node.nodeValue || node.childNodes ).length
					);
				doc.getSelection().setBaseAndExtent(
					anchor,
					upTo( anchor, start ),
					end,
					upTo( end, stop )
				);
			}
		},
		stop() {
			Object.keys( events ).forEach( ( name ) =>
				doc.removeEventListener( name, events[ name ] )
			);
		},
	};
}

// What styles and scripts of the page may ask of the element.
function propsOf( el ) {
	const out = { className: el.className, style: styleOf( el ) };
	Array.prototype.forEach.call( el.attributes, ( { name, value } ) => {
		if ( /^(?:id|role|(?:data|aria)-.+)$/.test( name ) ) {
			out[ name ] = value;
		}
	} );
	return out;
}

function styleOf( el ) {
	const out = {};
	Array.prototype.forEach.call( el.style, ( name ) => {
		out[
			name.startsWith( '--' )
				? name
				: name.replace( /-([a-z])/g, ( all, letter ) =>
						letter.toUpperCase()
					)
		] = el.style.getPropertyValue( name );
	} );
	return out;
}

// Every mode draws core's server preview in a wrapper of its own: switching to the fields keeps the block's element, and with it the toolbar's focus.
function OwnPreview( props ) {
	const seen = useRef( null );
	const mounted = !! props.keepPreview || ! props.instead;
	const holds = !! holding[ props.name ];
	// A block that holds blocks is never blank: there is always a place to add one.
	const blank = useBlankPreview( seen, mounted ) && ! holds;
	const inert = useDisabled( {
		isDisabled: ! props.inert || blank || holds,
	} );
	const blockProps = useBlockProps( {
		ref: inert,
		className: props.className,
		// Core makes a selected block's wrapper draggable, so a drag begun in open fields would carry a picture of the whole form.
		...( props.keepPreview ? { draggable: false } : {} ),
		onClick: ( event ) => {
			if ( event.target.closest && event.target.closest( 'a' ) ) {
				event.preventDefault();
			}
		},
		// A double click on a word of an inner block selects it, and opens nothing.
		onDoubleClick:
			props.onDoubleClick &&
			( ( event ) =>
				inInner( event.target, event.currentTarget ) ||
				props.onDoubleClick( event ) ),
	} );
	const preview = (
		<ServerSideRender
			className="unleashwp-fields-preview"
			block={ props.name }
			attributes={ props.attributes }
			skipBlockSupportAttributes={ true }
			// By GET the attributes ride in the URL, and a long text gets a 414 from the server.
			httpMethod="POST"
			urlQueryArgs={ previewArgs( props.context, props.name ) }
			{ ...( props.whenBlank || holds
				? { EmptyResponsePlaceholder: NoOutput }
				: {} ) }
		/>
	);
	// A render that shows nothing would leave a block of no height to click, so the empty block's placeholder stands in.
	// Not while a text is typed: emptying the only one would hide it under the cursor.
	const instead =
		props.instead || ( blank && ! props.typing ? props.whenBlank : null );
	// Moving the render makes core's component mount anew and ask the server again, and a blank answer moves it back: a request loop.
	return (
		<div { ...blockProps }>
			{ instead }
			{ mounted ? (
				<div ref={ seen } hidden={ !! instead }>
					{ preview }
				</div>
			) : null }
			{ holds && mounted ? (
				<InnerSpot
					name={ props.name }
					box={ seen }
					inert={ props.inert }
				/>
			) : null }
		</div>
	);
}

const PreviewState = createContext( {} );

// Core's hooks draw their style panels beside the block's own edit, so the preview is that edit, not a replacement for the whole BlockEdit.
function PreviewEdit( props ) {
	const state = useContext( PreviewState );
	return (
		<OwnPreview
			name={ props.name }
			attributes={ props.attributes }
			context={ props.context }
			// A block whose fields core draws has no state here, and its preview is as inert as core's own.
			inert
			{ ...state }
		/>
	);
}

const VISIBLE =
	'img, svg, video, audio, iframe, canvas, picture, object, embed, input, hr';

function useBlankPreview( ref, mounted ) {
	const [ blank, setBlank ] = useState( false );
	useEffect( () => {
		const box = ref.current;
		if ( ! box ) {
			return undefined;
		}
		function look() {
			const drawn = box.querySelector( '.unleashwp-fields-preview' );
			setBlank(
				!! drawn &&
					'' === drawn.textContent.trim() &&
					! drawn.querySelector( VISIBLE )
			);
		}
		const observer = new box.ownerDocument.defaultView.MutationObserver(
			look
		);
		observer.observe( box, {
			childList: true,
			subtree: true,
			characterData: true,
		} );
		look();
		return () => observer.disconnect();
	}, [ ref, mounted ] );
	return blank;
}

function liveKind( spec ) {
	if ( '' === spec.component && 'string' === spec.attribute_type ) {
		return Array.isArray( spec.enum ) ? null : 'line';
	}
	if ( 'textarea' === spec.component ) {
		return 'lines';
	}
	return 'wysiwyg' === spec.component ? 'html' : null;
}

function plain( value, doc ) {
	const holder = doc.implementation.createHTMLDocument( '' ).body;
	holder.innerHTML = value;
	return holder.textContent;
}

function squash( value ) {
	return String( value ).replace( /\s+/g, ' ' ).trim();
}

// Text that stands there more than once could belong to another field or to the template.
function findSpot( box, value, kind ) {
	const doc = box.ownerDocument;
	const wanted = squash( 'html' === kind ? plain( value, doc ) : value );
	if ( '' === wanted ) {
		return null;
	}
	const found = Array.prototype.filter.call(
		box.querySelectorAll( '*' ),
		( el ) => {
			const leaf = Array.prototype.every.call( el.children, ( child ) => {
				return 'BR' === child.tagName;
			} );
			return (
				! inInner( el, box ) &&
				( leaf || 'html' === kind ) &&
				squash( el.textContent ) === wanted &&
				( 'html' !== kind || el.innerHTML.trim() === value.trim() )
			);
		}
	);
	return 1 === found.length ? found[ 0 ] : null;
}

const SPOT_ATTRIBUTES = [
	'contenteditable',
	'role',
	'aria-label',
	'aria-multiline',
	'aria-describedby',
	'tabindex',
	'data-uwpf-live',
];

const HINT = 'unleashwp-fields-live-hint';

function holdHint( doc, step ) {
	let hint = doc.getElementById( HINT );
	if ( ! hint && step > 0 ) {
		hint = doc.createElement( 'span' );
		hint.id = HINT;
		hint.hidden = true;
		hint.textContent = said(
			'liveHint',
			__( 'Escape discards the change.', 'easy-fields' )
		);
		doc.body.appendChild( hint );
	}
	if ( hint ) {
		const users = ( Number( hint.dataset.users ) || 0 ) + step;
		hint.dataset.users = String( users );
		if ( users <= 0 ) {
			hint.remove();
		}
	}
}

// innerText gives the letters as the theme displays them (text-transform), so it is off while reading.
function typedLines( el ) {
	const { style } = el;
	const value = style.getPropertyValue( 'text-transform' );
	const priority = style.getPropertyPriority( 'text-transform' );
	style.setProperty( 'text-transform', 'none', 'important' );
	const text = el.innerText.replace( /\n$/, '' );
	style.setProperty( 'text-transform', value, priority );
	return text;
}

function spotValue( el, kind ) {
	if ( 'html' === kind ) {
		return el.innerHTML;
	}
	return 'lines' === kind ? typedLines( el ) : squash( el.textContent );
}

// The value is stored while typing, so Save, its shortcut and the reload warning see it. Core's preview keeps the
// attributes from before until the text is left, or it would replace the element under the cursor.
function useLiveSpots( props, active ) {
	const latest = useRef( props );
	latest.current = props;
	const [ placed, setPlaced ] = useState( '' );
	const [ frozen, setFrozen ] = useState( null );
	const typed = useRef( [] );
	// Undo and redo change the value under the cursor: the text follows.
	useLayoutEffect( () => {
		typed.current.forEach( ( spot ) => {
			const now = latest.current.attributes[ spot.key ];
			if ( now === spot.sent ) {
				return;
			}
			spot.sent = now;
			spot.pending = undefined;
			spot.el[ 'html' === spot.kind ? 'innerHTML' : 'textContent' ] =
				now || '';
			if ( spot.el !== spot.el.ownerDocument.activeElement ) {
				return;
			}
			const sel = spot.el.ownerDocument.getSelection();
			sel.selectAllChildren( spot.el );
			sel.collapseToEnd();
		} );
	}, [ props.attributes ] );
	useEffect( () => {
		const box = active ? blockElement( props.clientId ) : null;
		if ( ! box ) {
			return undefined;
		}
		const view = box.ownerDocument.defaultView;
		holdHint( box.ownerDocument, 1 );
		let spots = [];
		let frame = 0;
		function release() {
			spots.forEach( ( spot ) => {
				SPOT_ATTRIBUTES.forEach( ( name, i ) => {
					if ( null === spot.before[ i ] ) {
						spot.el.removeAttribute( name );
					} else {
						spot.el.setAttribute( name, spot.before[ i ] );
					}
				} );
				spot.el.removeEventListener( 'focus', spot.focus );
				spot.el.removeEventListener( 'blur', spot.blur );
				spot.el.removeEventListener( 'keydown', spot.keydown );
				spot.el.removeEventListener( 'input', spot.input );
				spot.el.removeEventListener( 'compositionend', spot.commit );
				spot.el.removeEventListener( 'paste', spot.paste );
			} );
			spots = [];
			typed.current = spots;
		}
		function scan() {
			release();
			const now = latest.current;
			const found = {};
			const ruled = ruleValues( now.taken, now.attributes );
			const bindings =
				( now.attributes.metadata &&
					now.attributes.metadata.bindings ) ||
				{};
			Object.keys( now.taken ).forEach( ( key ) => {
				const spec = now.taken[ key ];
				const kind = liveKind( spec );
				const value = now.attributes[ key ];
				if (
					! kind ||
					'string' !== typeof value ||
					bindings[ key ] ||
					! root.fields.shown( spec.conditions, ruled ) ||
					! root.fields.sectionShown(
						( data.layouts || {} )[ now.name ],
						key,
						ruled
					)
				) {
					return;
				}
				const el = findSpot( box, value, kind );
				if ( el ) {
					found[ key ] = { el, spec, kind, value };
				}
			} );
			Object.keys( found ).forEach( ( key ) => {
				const { el, spec, kind, value } = found[ key ];
				// Kept in the sidebar; it stays in "found" so a twin of its text is not guessed.
				if ( keptAside( spec ) ) {
					return;
				}
				const inOther = Object.keys( found ).some(
					( other ) =>
						other !== key && found[ other ].el.contains( el )
				);
				if ( inOther ) {
					return;
				}
				const spot = {
					el,
					key,
					kind,
					sent: value,
					shown: el.innerHTML,
					before: SPOT_ATTRIBUTES.map( ( name ) =>
						el.getAttribute( name )
					),
				};
				spot.stored = () => {
					const held = latest.current.attributes[ key ];
					if ( undefined !== spot.pending && held !== spot.pending ) {
						return spot.pending;
					}
					spot.pending = undefined;
					return held;
				};
				const store = ( next ) => {
					spot.sent = next;
					if ( next !== spot.stored() ) {
						const change = {};
						change[ key ] = next;
						latest.current.setAttributes( change );
						spot.pending = next;
					}
				};
				spot.commit = () => store( spotValue( el, kind ) );
				// Half a composed character (an IME) is no value yet.
				spot.input = ( event ) => {
					if ( ! event.isComposing ) {
						spot.commit();
					}
				};
				spot.focus = () => {
					spot.dropped = false;
					spot.was = spot.sent = spot.stored();
					spot.shown = el.innerHTML;
					setFrozen(
						( before ) => before || latest.current.attributes
					);
				};
				spot.blur = ( event ) => {
					// Untouched text is not written back, or a draft would turn dirty by a click.
					if ( ! spot.dropped && el.innerHTML !== spot.shown ) {
						spot.commit();
						spot.shown = el.innerHTML;
					}
					// On to the next text of this block the preview stays, so it does not change under the cursor there.
					const to = event && event.relatedTarget;
					if (
						! to ||
						! box.contains( to ) ||
						! to.closest( '[data-uwpf-live]' )
					) {
						setFrozen( null );
					}
				};
				spot.keydown = ( event ) => {
					if (
						'Escape' === event.key ||
						( 'Enter' === event.key && 'line' === kind )
					) {
						event.preventDefault();
						event.stopPropagation();
						spot.dropped = 'Escape' === event.key;
						box.focus();
						if ( spot.dropped ) {
							el.innerHTML = spot.shown;
							if ( 'string' === typeof spot.was ) {
								store( spot.was );
							}
							setFrozen( null );
						}
					}
				};
				// Left to the editor, a paste would swap the whole block for a paragraph and lose every value.
				spot.paste = ( event ) => {
					event.preventDefault();
					event.stopPropagation();
					const text = event.clipboardData
						.getData( 'text/plain' )
						.replace( /\r\n?/g, '\n' );
					if ( 'html' === kind ) {
						// Core's cleaning for rich text: no styles, scripts or block markup.
						el.ownerDocument.execCommand(
							'insertHTML',
							false,
							pasteHandler( {
								HTML: event.clipboardData.getData(
									'text/html'
								),
								plainText: text,
								mode: 'INLINE',
							} )
						);
					} else if ( 'line' === kind ) {
						el.ownerDocument.execCommand(
							'insertText',
							false,
							text.replace( /\n+/g, ' ' )
						);
					} else {
						// insertText wraps each empty line in a div, and innerText reads that as two.
						const selection = el.ownerDocument.getSelection();
						const range = selection.getRangeAt( 0 );
						range.deleteContents();
						range.insertNode(
							el.ownerDocument.createTextNode( text )
						);
						selection.collapseToEnd();
						spot.commit();
					}
				};
				el.setAttribute(
					'contenteditable',
					'html' === kind ? 'true' : 'plaintext-only'
				);
				el.setAttribute( 'role', 'textbox' );
				el.setAttribute( 'aria-label', spec.label || key );
				el.setAttribute( 'aria-describedby', HINT );
				if ( 'line' !== kind ) {
					el.setAttribute( 'aria-multiline', 'true' );
				}
				el.setAttribute( 'tabindex', '0' );
				el.setAttribute( 'data-uwpf-live', key );
				// Plain lines with pre-wrap, as the value is stored: core's br plus a newline would show two.
				if ( 'lines' === kind ) {
					el.textContent = value;
				}
				el.addEventListener( 'focus', spot.focus );
				el.addEventListener( 'blur', spot.blur );
				el.addEventListener( 'keydown', spot.keydown );
				el.addEventListener( 'input', spot.input );
				el.addEventListener( 'compositionend', spot.commit );
				el.addEventListener( 'paste', spot.paste );
				spots.push( spot );
			} );
			setPlaced(
				spots
					.map( ( spot ) => {
						return spot.key;
					} )
					.join( ',' )
			);
		}
		// Core's preview swaps its markup after each change, so typing inside a spot is no reason to look again. Neither is a
		// change of the inner blocks, such as their appender on the first click: it would take the cursor from the text.
		const observer = new view.MutationObserver( ( records ) => {
			const outside = records.some( ( record ) => {
				const node =
					1 === record.target.nodeType
						? record.target
						: record.target.parentElement;
				return ! (
					node &&
					( node.closest( '[data-uwpf-live]' ) ||
						inInner( node, box ) )
				);
			} );
			if ( outside && ! frame ) {
				frame = view.requestAnimationFrame( () => {
					frame = 0;
					scan();
				} );
			}
		} );
		scan();
		observer.observe( box, { childList: true, subtree: true } );
		return () => {
			observer.disconnect();
			if ( frame ) {
				view.cancelAnimationFrame( frame );
			}
			release();
			setFrozen( null );
			holdHint( box.ownerDocument, -1 );
		};
	}, [ active, props.clientId ] );
	const skip = {};
	placed
		.split( ',' )
		.filter( Boolean )
		.forEach( ( key ) => {
			skip[ key ] = true;
		} );
	return { skip, held: frozen };
}

function scroller( el ) {
	const view = el.ownerDocument.defaultView;
	for ( let up = el.parentElement; up; up = up.parentElement ) {
		const style = view.getComputedStyle( up );
		if (
			up.scrollHeight > up.clientHeight &&
			/(auto|scroll)/.test( style.overflowY )
		) {
			return up;
		}
	}
	return el.ownerDocument.scrollingElement;
}

const CLOSE_MS = 200;

function useGentleClose( clientId, editing ) {
	const was = useRef( editing );
	const before = useRef( null );
	if ( was.current && ! editing ) {
		const el = blockElement( clientId );
		before.current = el
			? { top: el.getBoundingClientRect().top, height: el.offsetHeight }
			: null;
	}
	was.current = editing;
	useLayoutEffect( () => {
		const seen = before.current;
		before.current = null;
		const el = seen && blockElement( clientId );
		if ( ! el ) {
			return;
		}
		const moved = el.getBoundingClientRect().top - seen.top;
		const box = scroller( el );
		if ( moved && box ) {
			box.scrollTop += moved;
		}
		const view = el.ownerDocument.defaultView;
		const still =
			view.matchMedia &&
			view.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
		if ( ! still && 'function' === typeof el.animate ) {
			el.animate(
				[
					{ height: seen.height + 'px', overflow: 'hidden' },
					{ height: el.offsetHeight + 'px', overflow: 'hidden' },
				],
				{ duration: CLOSE_MS, easing: 'ease-out' }
			);
		}
	}, [ editing, clientId ] );
}

function FieldsEdit( props ) {
	const { BlockEdit } = props;
	const named = editMode( props.name );
	const aside = {};
	const rest = {};
	Object.keys( props.taken ).forEach( ( key ) => {
		const spec = props.taken[ key ];
		( keptAside( spec ) ? aside : rest )[ key ] = spec;
	} );
	// With every field kept in the sidebar there is nothing to edit elsewhere.
	const mode = Object.keys( rest ).length ? named : 'sidebar';
	const taken = 'sidebar' === mode ? props.taken : rest;
	const beside = 'sidebar' === mode ? {} : aside;
	const [ formOpen, setFormOpen ] = useState( false );
	const [ open, setOpen ] = useState( false );
	const editing = props.isSelected && formOpen;
	useEffect( () => {
		if ( ! props.isSelected ) {
			setFormOpen( false );
			setOpen( false );
		}
	}, [ props.isSelected ] );
	useGentleClose( props.clientId, 'inline' === mode && editing );
	const sideFrame = useRef( 0 );
	useEffect(
		() => () => window.cancelAnimationFrame( sideFrame.current ),
		[ props.clientId ]
	);
	const { skip, held } = useLiveSpots( props, 'live' === mode );
	// What the open dialog leaves out stays as it was, or a field would vanish under the cursor once the preview shows it.
	const left = useRef( skip );
	if ( ! open ) {
		left.current = skip;
	}
	const ruled = ruleValues( props.taken, props.attributes );
	const visible = ( key ) =>
		root.fields.shown( props.taken[ key ].conditions, ruled ) &&
		root.fields.sectionShown(
			( data.layouts || {} )[ props.name ],
			key,
			ruled
		);
	// Live with every field typed in the preview has nothing to open.
	const opens =
		open ||
		'live' !== mode ||
		Object.keys( taken ).some( ( key ) => ! skip[ key ] && visible( key ) );
	const empty = isEmpty( props.taken, props.attributes, props.name );
	const title = ( getBlockType( props.name ) || {} ).title || props.name;
	const fields = ( extra ) => {
		return (
			<FieldPanels
				all={ props.taken }
				taken={ taken }
				layout={ ( data.layouts || {} )[ props.name ] }
				attributes={ props.attributes }
				setAttributes={ props.setAttributes }
				clientId={ props.clientId }
				{ ...extra }
			/>
		);
	};
	function toBlock() {
		window.requestAnimationFrame( () => {
			const el = blockElement( props.clientId );
			if ( el ) {
				el.focus();
			}
		} );
	}
	function edit() {
		const editor = dispatch( 'core/block-editor' );
		if ( editor && ! props.isSelected ) {
			editor.selectBlock( props.clientId );
		}
		if ( 'inline' === mode ) {
			setFormOpen( true );
			window.cancelAnimationFrame( sideFrame.current );
			focusFirst( inBlock, props.clientId, sideFrame, 60 );
		} else if ( 'sidebar' === mode ) {
			const area = dispatch( 'core/interface' );
			if ( area && area.enableComplementaryArea ) {
				area.enableComplementaryArea( 'core', 'edit-post/block' );
			}
			window.cancelAnimationFrame( sideFrame.current );
			focusFirst( inSidebar, props.clientId, sideFrame, 60 );
		} else {
			setOpen( true );
		}
	}
	const done = ( onClick ) => {
		return (
			<Flex justify="flex-end">
				<Button
					variant="primary"
					__next40pxDefaultSize={ true }
					onClick={ onClick }
				>
					{ said( 'done', __( 'Done', 'easy-fields' ) ) }
				</Button>
			</Flex>
		);
	};
	const label = said( 'editFields', __( 'Edit fields', 'easy-fields' ) );
	const hosted = ( getBlockType( props.name ) || {} ).edit === PreviewEdit;
	const placeholder =
		empty && ! open && ! ServerSideRender ? (
			<EmptyBlock name={ props.name } onEdit={ edit } />
		) : null;
	const form =
		'inline' === mode && editing ? (
			<div className="unleashwp-fields-inline__body">
				{ stack( [
					<h2 key="title" className="unleashwp-fields-inline__title">
						{ title }
					</h2>,
					<Fragment key="fields">
						{ fields( { bare: true, place: ( panel ) => panel } ) }
					</Fragment>,
					<Fragment key="done">
						{ done( () => {
							setFormOpen( false );
							toBlock();
						} ) }
					</Fragment>,
				] ) }
			</div>
		) : null;
	let body = <BlockEdit { ...props.blockProps } />;
	if ( ServerSideRender ) {
		const state = {
			inert: 'live' !== mode && ! form && ! placeholder,
			className:
				( form && 'unleashwp-fields-inline' ) ||
				( 'panel' === mode && 'unleashwp-fields-panel' ) ||
				undefined,
			instead: form || placeholder,
			keepPreview: !! form,
			...( held ? { attributes: held, typing: true } : {} ),
			whenBlank: <EmptyBlock name={ props.name } onEdit={ edit } />,
			onDoubleClick:
				'panel' === mode
					? () => {
							setOpen( true );
						}
					: undefined,
		};
		body = hosted ? (
			<PreviewState.Provider value={ state }>
				{ body }
			</PreviewState.Provider>
		) : (
			<OwnPreview
				name={ props.name }
				attributes={ props.attributes }
				context={ props.blockProps.context }
				{ ...state }
			/>
		);
	} else if ( form ) {
		body = <InPlace className="unleashwp-fields-inline">{ form }</InPlace>;
	} else if ( placeholder ) {
		body = (
			<InPlace className="unleashwp-fields-empty">
				{ placeholder }
			</InPlace>
		);
	}
	let tools = null;
	if ( props.isSelected && 'sidebar' !== mode && opens ) {
		tools = (
			<BlockControls group="other">
				<CoreToolbarButton
					icon="edit"
					label={ label }
					isPressed={ 'inline' === mode ? editing : undefined }
					aria-expanded={ 'inline' === mode ? undefined : open }
					onClick={ () => {
						if ( 'inline' === mode ) {
							setFormOpen( ! editing );
						} else {
							setOpen( ! open );
						}
					} }
				/>
			</BlockControls>
		);
	}
	// Only 'sidebar' has its fields there; in every other mode the sidebar says where they are, as the toolbar pencil does.
	const reach =
		props.isSelected && opens && 'sidebar' !== mode ? (
			<InspectorControls>
				<PanelBody>
					<Button
						variant="secondary"
						className="unleashwp-fields-edit-button"
						aria-expanded={ 'inline' === mode ? editing : open }
						onClick={ () =>
							'inline' === mode && editing
								? setFormOpen( false )
								: edit()
						}
					>
						{ label }
					</Button>
				</PanelBody>
			</InspectorControls>
		) : null;
	let around = null;
	if ( 'sidebar' === mode && props.isSelected ) {
		around = fields( {} );
	} else if ( open && ( 'panel' === mode || 'live' === mode ) ) {
		const close = () => {
			setOpen( false );
			toBlock();
		};
		around = (
			<Modal
				title={ title }
				className="unleashwp-fields-modal"
				size={ dialogSize( taken ) }
				focusOnMount="firstContentElement"
				onRequestClose={ close }
			>
				<ModalBody footer={ done( close ) }>
					{ fields( {
						bare: true,
						skip: 'live' === mode ? left.current : null,
						place: ( panel ) => panel,
					} ) }
				</ModalBody>
			</Modal>
		);
	}
	if ( props.isSelected && ! around && ! ( 'inline' === mode && editing ) ) {
		around = fields( { place: () => null } );
	}
	return (
		<Fragment>
			{ body }
			{ tools }
			{ reach }
			{ around }
			{ props.isSelected && Object.keys( beside ).some( visible ) ? (
				<FieldPanels
					all={ props.taken }
					taken={ beside }
					layout={ layoutAside(
						( data.layouts || {} )[ props.name ],
						beside
					) }
					attributes={ props.attributes }
					setAttributes={ props.setAttributes }
					clientId={ props.clientId }
				/>
			) : null }
		</Fragment>
	);
}

root.fields.FieldsEdit = FieldsEdit;

const extended = data.extends || {};
addFilter(
	'blocks.registerBlockType',
	'unleashwp/fields-extend',
	( settings, name ) => {
		if ( ! extended[ name ] ) {
			return settings;
		}
		return {
			...settings,
			attributes: { ...extended[ name ], ...settings.attributes },
		};
	}
);

addFilter(
	'blocks.registerBlockType',
	'unleashwp/fields-edit',
	( settings, name ) =>
		ServerSideRender &&
		// Without our save the inner blocks would be dropped, also where someone else adds fields to the block.
		( holding[ name ] || ( blocks[ name ] && ! extended[ name ] ) )
			? {
					...settings,
					edit: PreviewEdit,
					// Core writes nothing between a PHP-only block's comments, and the inner blocks belong there.
					...( holding[ name ]
						? { save: () => <InnerBlocks.Content /> }
						: {} ),
					...( ( holding[ name ] || {} ).template
						? { template: holding[ name ].template }
						: {} ),
				}
			: settings
);

const COPY_KEY = 'easyFields';
// Fields whose values are copied: those added to blocks of others, and those of blocks that set autoRegister themselves.
const copied = { ...data.copies };
Object.keys( extended ).forEach( ( name ) => {
	copied[ name ] = { ...copied[ name ], ...extended[ name ] };
} );
const hollow = ( value ) =>
	undefined === value ||
	null === value ||
	'' === value ||
	( 'object' === typeof value && ! Object.keys( value ).length );
// Emptied on purpose is a value where the default is not empty: without the copy the default would come back.
const unset = ( value, attribute ) =>
	undefined === value ||
	null === value ||
	( hollow( value ) && hollow( ( attribute || {} ).default ) ) ||
	JSON.stringify( value ) === JSON.stringify( ( attribute || {} ).default );

root.fields.mirrored = ( name, attributes, change ) => {
	const added = copied[ name ] || {};
	const keys = Object.keys( change ).filter( ( key ) => added[ key ] );
	if ( ! keys.length ) {
		return change;
	}
	const now = change.metadata || attributes.metadata;
	const next = { ...now };
	const copy = { ...next[ COPY_KEY ] };
	keys.forEach( ( key ) => {
		if ( unset( change[ key ], added[ key ] ) ) {
			delete copy[ key ];
		} else {
			copy[ key ] = change[ key ];
		}
	} );
	// The copy keeps its place: a mere reorder would be a second write of metadata, and core then leaves the first unsaved.
	if ( Object.keys( copy ).length ) {
		next[ COPY_KEY ] = copy;
	} else {
		delete next[ COPY_KEY ];
	}
	const metadata = Object.keys( next ).length ? next : undefined;
	if ( JSON.stringify( metadata ) === JSON.stringify( now ) ) {
		return change;
	}
	return { ...change, metadata };
};

// Saving waits while a required field is empty, drafts too. One lock, one notice naming the fields.
const REQUIRED_LOCK = 'unleashwp-fields-required';

const requiredBlocks = Object.keys( blocks ).filter( ( name ) =>
	Object.keys( blocks[ name ] ).some( ( key ) =>
		needed( blocks[ name ][ key ].options )
	)
);

function missingInBlocks( editor, found ) {
	editor.getBlocksByName( requiredBlocks ).forEach( ( id ) => {
		const name = editor.getBlockName( id );
		const taken = blocks[ name ];
		const attributes = editor.getBlockAttributes( id ) || {};
		const bound = ( attributes.metadata || {} ).bindings || {};
		const ruled = ruleValues( taken, attributes );
		Object.keys( taken ).forEach( ( key ) => {
			const spec = taken[ key ];
			const info = typeInfo( spec.component );
			if (
				! needed( spec.options ) ||
				bound[ key ] ||
				spec.unavailable ||
				( '' !== spec.component && ( ! info || ! info.active ) ) ||
				! root.fields.shown( spec.conditions, ruled ) ||
				! root.fields.sectionShown(
					( data.layouts || {} )[ name ],
					key,
					ruled
				) ||
				! isBlank( attributes[ key ] )
			) {
				return;
			}
			const type = getBlockType( name );
			found.push(
				( spec.label || key ) +
					' (' +
					( ( type && type.title ) || name ) +
					')'
			);
		} );
	} );
}

// Core draws a field of its own types, so the group's layout carries it and not entityFields.
const allSpecs = {};
function postSpecs( postType ) {
	if ( ! allSpecs[ postType ] ) {
		const specs = { ...( root.entityFields || {} )[ postType ] };
		const groups =
			( ( root.entityLayout || {} )[ postType ] || {} ).groups || {};
		Object.values( groups ).forEach( ( group ) => {
			Object.entries( group.plain || {} ).forEach( ( [ name, own ] ) => {
				specs[ 'meta.' + name ] = {
					type: '',
					label: own.label,
					options: own,
				};
			} );
		} );
		allSpecs[ postType ] = specs;
	}
	return allSpecs[ postType ];
}

function missingInMeta( postType, meta, found, unshown ) {
	const specs = postSpecs( postType );
	const conditions = ( root.entityConditions || {} )[ postType ] || {};
	const sections =
		( ( root.entityLayout || {} )[ postType ] || {} ).sections || {};
	Object.keys( specs ).forEach( ( id ) => {
		const spec = specs[ id ];
		const info = typeInfo( spec.type );
		const key = id.slice( 'meta.'.length );
		if (
			! needed( spec.options ) ||
			( '' !== spec.type && ( ! info || ! info.active ) ) ||
			! root.fields.shown( conditions[ id ], meta ) ||
			! root.fields.shown( sections[ id ], meta ) ||
			! isBlank( meta[ key ] ) ||
			// Stored but not showable: it looks empty, so it is not asked for until the author changes it.
			( unshown.includes( key ) && null === ( meta[ key ] ?? null ) )
		) {
			return;
		}
		found.push( spec.label || key );
	} );
}

const SITE_TYPES = [
	'wp_template',
	'wp_template_part',
	'wp_block',
	'wp_navigation',
];

const SKIPPED_NOTICE = 'unleashwp-fields-skipped';
let wasSaving = false;
// The server names the hidden fields it left out of a save, see say_skipped() in value-check.php.
function saySkipped( editor, specs ) {
	const saving = editor.isSavingPost() && ! editor.isAutosavingPost();
	const saved = wasSaving && ! saving && editor.didPostSaveRequestSucceed();
	wasSaving = saving;
	// By the save and not by the list: core keeps an equal list from an earlier answer.
	if ( ! saved ) {
		return;
	}
	const names = editor.getCurrentPostAttribute( 'unleashwp_skipped' ) || [];
	const notices = dispatch( 'core/notices' );
	if ( ! names.length ) {
		notices.removeNotice( SKIPPED_NOTICE );
		return;
	}
	notices.createNotice(
		'warning',
		skippedText(
			names.map(
				( name ) => ( specs[ 'meta.' + name ] || {} ).label || name
			)
		),
		{ id: SKIPPED_NOTICE }
	);
}

function skippedText( labels ) {
	return sprintf(
		said(
			'skippedNotice',
			/* translators: %s: the names of the fields */
			__(
				'Saved, except for hidden fields whose value is not valid: %s. Show them to correct the value.',
				'easy-fields'
			)
		),
		labels.join( ', ' )
	);
}
root.fields.skippedText = skippedText;

const HELD_NOTICE = 'unleashwp-fields-held';
// A revision the editor loads names the fields a restore leaves as they are; the comparison shows their kept value.
function sayHeld( names ) {
	const notices = dispatch( 'core/notices' );
	if ( ! names.length ) {
		notices.removeNotice( HELD_NOTICE );
		return;
	}
	const type = select( 'core/editor' ).getCurrentPostType();
	const specs = postSpecs( type );
	notices.createNotice(
		'info',
		sprintf(
			said(
				'heldNotice',
				/* translators: %s: the field's label */
				__(
					'Restoring this revision keeps the current value of: %s. Its own value is not valid now.',
					'easy-fields'
				)
			),
			names
				.map(
					( name ) => ( specs[ 'meta.' + name ] || {} ).label || name
				)
				.join( ', ' )
		),
		{ id: HELD_NOTICE }
	);
}
root.fields.sayHeld = sayHeld;
if ( apiFetch && apiFetch.use ) {
	apiFetch.use( ( options, next ) => {
		const request = next( options );
		if ( ! /\/revisions\/\d+/.test( ( options && options.path ) || '' ) ) {
			return request;
		}
		return request.then( ( response ) => {
			if ( response && Array.isArray( response.unleashwp_held ) ) {
				sayHeld( response.unleashwp_held );
			}
			return response;
		} );
	} );
}

let seenBlocks = null;
let seenMeta = null;
let seenUnshown = null;
let seenMissing = null;
let told = false;
function syncRequired() {
	let editor;
	let blockEditor;
	try {
		editor = select( 'core/editor' );
		blockEditor = select( 'core/block-editor' );
	} catch {
		return;
	}
	if ( ! editor || ! blockEditor || ! editor.getEditedPostAttribute ) {
		return;
	}
	const type = editor.getCurrentPostType();
	const specs = postSpecs( type );
	saySkipped( editor, specs );
	if (
		SITE_TYPES.indexOf( type ) >= 0 ||
		( ! requiredBlocks.length &&
			! Object.keys( specs ).some( ( id ) =>
				needed( specs[ id ].options )
			) )
	) {
		return;
	}
	const now = blockEditor.getBlocks();
	const meta = editor.getEditedPostAttribute( 'meta' );
	const unshown = editor.getCurrentPostAttribute?.( 'unleashwp_unshown' );
	if ( now === seenBlocks && meta === seenMeta && unshown === seenUnshown ) {
		return;
	}
	seenBlocks = now;
	seenMeta = meta;
	seenUnshown = unshown;
	const found = [];
	missingInBlocks( blockEditor, found );
	missingInMeta( type, meta || {}, found, unshown || [] );
	const signature = JSON.stringify( [ found, told ] );
	if ( signature === seenMissing ) {
		return;
	}
	seenMissing = signature;
	const notices = dispatch( 'core/notices' );
	if ( found.length ) {
		dispatch( 'core/editor' ).lockPostSaving( REQUIRED_LOCK );
		notices.createNotice(
			told ? 'error' : 'info',
			sprintf(
				said(
					'requiredNotice',
					/* translators: %s: the names of the fields */
					__(
						'Saving is paused. Fill in the required fields: %s.',
						'easy-fields'
					)
				),
				found.join( ', ' )
			),
			{ id: REQUIRED_LOCK, isDismissible: false }
		);
	} else {
		dispatch( 'core/editor' ).unlockPostSaving( REQUIRED_LOCK );
		notices.removeNotice( REQUIRED_LOCK );
	}
}
root.fields.tell = () => {
	told = true;
	seenBlocks = null;
	syncRequired();
};
root.fields.syncRequired = syncRequired;
// Not every screen that loads this has the data store (a bare page of tests).
if (
	window.wp &&
	window.wp.data &&
	'function' === typeof window.wp.data.subscribe
) {
	subscribe( syncRequired );
}

const valuesOf = ( name, attributes ) => {
	const values = {};
	Object.keys( copied[ name ] ).forEach( ( key ) => {
		values[ key ] = attributes[ key ];
	} );
	return values;
};
let lastSeen = new Map();
root.fields.keepCopies = () => {
	const editor = select( 'core/block-editor' );
	const ids = editor.getBlocksByName( Object.keys( copied ) ) || [];
	const seenNow = new Map();
	ids.forEach( ( id ) => {
		const attributes = editor.getBlockAttributes( id ) || {};
		seenNow.set( id, attributes );
		if ( lastSeen.get( id ) === attributes ) {
			return;
		}
		const name = editor.getBlockName( id );
		const change = root.fields.mirrored(
			name,
			attributes,
			valuesOf( name, attributes )
		);
		if ( 'metadata' in change ) {
			// Not its own undo step, but only as quiet as the change it follows: core saves by the last one.
			const store = dispatch( 'core/block-editor' );
			if (
				! editor.isLastBlockChangePersistent() &&
				'function' ===
					typeof store.__unstableMarkNextChangeAsNotPersistent
			) {
				store.__unstableMarkNextChangeAsNotPersistent();
			}
			store.updateBlockAttributes( id, { metadata: change.metadata } );
		}
	} );
	lastSeen = seenNow;
};
if ( Object.keys( copied ).length ) {
	subscribe( root.fields.keepCopies, 'core/block-editor' );
}

// A copy edited by hand may hold another type. Strict as core's block parser, while the server is looser.
const ofType = ( value, type ) =>
	undefined === type ||
	[].concat( type ).some(
		( one ) =>
			( {
				string: 'string' === typeof value,
				number: 'number' === typeof value,
				integer: Number.isInteger( value ),
				boolean: 'boolean' === typeof value,
				object:
					null !== value &&
					'object' === typeof value &&
					! Array.isArray( value ),
				array: Array.isArray( value ),
				null: null === value,
			} )[ one ]
	);

addFilter(
	'blocks.getBlockAttributes',
	'unleashwp/fields-extend-copy',
	( attributes, blockType, innerHTML, comment ) => {
		const added = copied[ ( blockType || {} ).name ];
		if ( ! added ) {
			return attributes;
		}
		const copy = ( attributes.metadata || {} )[ COPY_KEY ] || {};
		const filled = { ...attributes };
		Object.keys( added ).forEach( ( key ) => {
			if (
				! ( key in ( comment || {} ) ) &&
				key in copy &&
				ofType( copy[ key ], added[ key ].type )
			) {
				filled[ key ] = copy[ key ];
			}
		} );
		return {
			...filled,
			...root.fields.mirrored(
				blockType.name,
				filled,
				valuesOf( blockType.name, filled )
			),
		};
	}
);

// One group per extension and tab, in the order the fields come: its fields go to core's Content group or the default Settings one.
function extensionGroups( name, taken ) {
	const titles = ( data.extendPanels || {} )[ name ] || {};
	const groups = [];
	Object.keys( taken ).forEach( ( attribute ) => {
		const title = titles[ attribute ] || '';
		const tab =
			'settings' === ( taken[ attribute ].options || {} ).tab
				? 'settings'
				: 'content';
		let group = groups.find( ( g ) => g.title === title && g.tab === tab );
		if ( ! group ) {
			group = { title, tab, taken: {} };
			groups.push( group );
		}
		group.taken[ attribute ] = taken[ attribute ];
	} );
	return groups;
}

const withFieldPanels = createHigherOrderComponent( ( BlockEdit ) => {
	return ( props ) => {
		const taken = blocks[ props.name ];
		// Value and copy in one change, so typing stays one undo step. Only alone: core writes a change into every selected block.
		const setAttributes =
			copied[ props.name ] && props.isSelected
				? ( change ) =>
						props.setAttributes(
							root.fields.mirrored(
								props.name,
								// Read now: an upload that ends later holds the setter of an old render.
								select(
									'core/block-editor'
								).getBlockAttributes( props.clientId ) ||
									props.attributes,
								change
							)
						)
				: props.setAttributes;
		if ( ! taken ) {
			return <BlockEdit { ...props } setAttributes={ setAttributes } />;
		}
		if ( extended[ props.name ] ) {
			const groups = props.isSelected
				? extensionGroups( props.name, taken )
				: [];
			return (
				<Fragment>
					<BlockEdit
						{ ...props }
						setAttributes={
							( data.copies || {} )[ props.name ]
								? setAttributes
								: props.setAttributes
						}
					/>
					{ groups.map( ( group ) => (
						<FieldPanels
							key={ group.tab + group.title }
							all={ taken }
							taken={ group.taken }
							title={ group.title || undefined }
							group={
								'content' === group.tab ? 'content' : undefined
							}
							layout={
								1 === groups.length
									? ( data.layouts || {} )[ props.name ]
									: undefined
							}
							attributes={ props.attributes }
							setAttributes={ setAttributes }
							clientId={ props.clientId }
						/>
					) ) }
				</Fragment>
			);
		}
		return (
			<FieldsEdit
				BlockEdit={ BlockEdit }
				blockProps={ { ...props, setAttributes } }
				taken={ taken }
				name={ props.name }
				clientId={ props.clientId }
				attributes={ props.attributes }
				setAttributes={ setAttributes }
				isSelected={ props.isSelected }
			/>
		);
	};
}, 'withUnleashWPFieldPanels' );

addFilter( 'editor.BlockEdit', 'unleashwp/fields', withFieldPanels );

// A class on core's wrapper for the edit modes' look in editor.css, since core marks the block on hover and selection as it does for its own.
const withFieldLook = createHigherOrderComponent( ( BlockListBlock ) => {
	return ( props ) => {
		if ( ! blocks[ props.name ] || extended[ props.name ] ) {
			return <BlockListBlock { ...props } />;
		}
		return (
			<BlockListBlock
				{ ...props }
				className={ [ props.className, 'unleashwp-fields-block' ]
					.filter( Boolean )
					.join( ' ' ) }
			/>
		);
	};
}, 'withUnleashWPFieldLook' );

addFilter( 'editor.BlockListBlock', 'unleashwp/fields-look', withFieldLook );
