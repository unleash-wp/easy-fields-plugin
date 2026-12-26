/**
 * The choice fields: select, checkbox, radio, button_group, true_false.
 */

import {
	SelectControl,
	RadioControl,
	Flex,
	Button,
	CheckboxControl,
	ToggleControl,
	VisuallyHidden,
	FormTokenField,
	ToggleGroupControl as StableToggleGroupControl,
	ToggleGroupControlOption as StableToggleGroupControlOption,
	__experimentalToggleGroupControl,
	__experimentalToggleGroupControlOption,
} from '@wordpress/components';
import { useLayoutEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const fields = window.unleashwp && window.unleashwp.fields;
const linked = ( text ) =>
	fields && fields.linked ? fields.linked( text ) : text;
// Experimental in 7.2: the stable name wins once core has it.
const ToggleGroupControl =
	StableToggleGroupControl || __experimentalToggleGroupControl;
const ToggleGroupControlOption =
	StableToggleGroupControlOption || __experimentalToggleGroupControlOption;

// Kept in step with choices() in fields/choice/choice.php. A map is read with Object.keys, which puts number-like keys first.
function choices( options ) {
	const given = ( options || {} ).choices;
	if ( Array.isArray( given ) ) {
		return given.map( ( entry ) => {
			if ( entry && 'object' === typeof entry ) {
				return {
					value: String( entry.value ),
					label: String( entry.label ),
				};
			}
			return { value: String( entry ), label: String( entry ) };
		} );
	}
	if ( given && 'object' === typeof given ) {
		return Object.keys( given ).map( ( value ) => {
			return { value, label: String( given[ value ] ) };
		} );
	}
	return [];
}

function known( entries, value ) {
	return entries.some( ( entry ) => {
		return entry.value === value;
	} );
}

function writer( props ) {
	return ( value ) => {
		const change = {};
		change[ props.field.id ] = value;
		props.onChange( change );
	};
}

function wrap( type, props, child, ref ) {
	return (
		<div
			ref={ ref }
			data-uwpf-field={ type }
			data-uwpf-id={ props.field.id }
		>
			{ child }
		</div>
	);
}

function current( props ) {
	const value = ( props.data || {} )[ props.field.id ];
	return 'string' === typeof value ? value : '';
}

function list( props ) {
	const value = ( props.data || {} )[ props.field.id ];
	return Array.isArray( value ) ? value : [];
}

function MultiSelectField( props ) {
	const set = writer( props );
	const all = choices( props.field.options );
	const value = list( props );
	if ( ! FormTokenField ) {
		return wrap(
			'select',
			props,
			<SelectControl
				label={ props.field.label }
				hideLabelFromVision={ true }
				multiple={ true }
				value={ value }
				options={ all }
				disabled={ !! props.disabled }
				onChange={ ( next ) => {
					set( Array.isArray( next ) ? next : [] );
				} }
				__nextHasNoMarginBottom={ true }
			/>
		);
	}
	// Core knows a token by its text alone, so every value, one that is no choice today too, gets a text of its own.
	const entries = all
		.concat(
			value
				.filter( ( v ) => ! known( all, v ) )
				.map( ( v ) => ( { value: v, label: v } ) )
		)
		.map( ( { value: v, label } ) => ( {
			value: v,
			label: String( label ).trim() || String( v ),
		} ) );
	const texts = new Map();
	entries.forEach( ( { value: v, label } ) => {
		const same = entries.filter( ( other ) => other.label === label );
		let name = label;
		let clash = same.some( ( other ) => other.value !== v );
		while ( clash || ( texts.has( name ) && texts.get( name ) !== v ) ) {
			name += ' (' + v + ')';
			clash = false;
		}
		texts.set( name, v );
	} );
	const labelOf = ( v ) =>
		[ ...texts.keys() ].find( ( name ) => texts.get( name ) === v );
	return wrap(
		'select',
		props,
		<FormTokenField
			label={
				props.hideLabel ? (
					<VisuallyHidden>{ props.field.label }</VisuallyHidden>
				) : (
					props.field.label
				)
			}
			value={ value.map( labelOf ) }
			suggestions={ all.map( ( c ) => labelOf( c.value ) ) }
			disabled={ !! props.disabled }
			__experimentalExpandOnFocus={ true }
			__experimentalValidateInput={ ( label ) => texts.has( label ) }
			help=""
			onChange={ ( tokens ) => {
				const next = [];
				tokens.forEach( ( token ) => {
					const label =
						'string' === typeof token ? token : token.value;
					const v = texts.get( label );
					if ( undefined !== v && next.indexOf( v ) < 0 ) {
						next.push( v );
					}
				} );
				set( next );
			} }
			__next40pxDefaultSize={ true }
			__nextHasNoMarginBottom={ true }
		/>
	);
}

function SelectField( props ) {
	const options = props.field.options || {};
	if ( true === options.multiple ) {
		return MultiSelectField( props );
	}
	const set = writer( props );
	const entries = choices( options );
	const value = known( entries, current( props ) ) ? current( props ) : '';
	if ( true === options.allow_null || '' === value ) {
		entries.unshift( {
			value: '',
			label:
				'string' === typeof options.placeholder && options.placeholder
					? options.placeholder
					: __( 'Select', 'easy-fields' ),
			disabled: true !== options.allow_null,
		} );
	}
	return wrap(
		'select',
		props,
		<SelectControl
			{ ...( props.inputId
				? { id: props.inputId }
				: { label: props.field.label, hideLabelFromVision: true } ) }
			value={ value }
			options={ entries }
			disabled={ !! props.disabled }
			onChange={ ( next ) => {
				set(
					'' === next && true !== options.allow_null
						? undefined
						: next
				);
			} }
			__nextHasNoMarginBottom={ true }
			__next40pxDefaultSize={ true }
		/>
	);
}

function RadioField( props ) {
	const options = props.field.options || {};
	const entries = choices( options );
	if ( true === options.allow_null ) {
		entries.push( { value: '', label: __( 'None', 'easy-fields' ) } );
	}
	return wrap(
		'radio',
		props,
		<RadioControl
			label={ props.field.label }
			hideLabelFromVision={ true }
			selected={ current( props ) }
			options={ entries }
			disabled={ !! props.disabled }
			onChange={ writer( props ) }
		/>
	);
}

/**
 * Core gives every option the same width, so the widest label sets it for all of them.
 *
 * @param {Element} row core's segmented control
 * @return {number} the width it needs
 */
function rowWidth( row ) {
	const { ownerDocument: doc } = row;
	const options = Array.from( row.querySelectorAll( 'button' ) );
	const widest = options.map( ( option ) => {
		const text = doc.createRange();
		text.selectNodeContents( option );
		const { paddingLeft, paddingRight } =
			doc.defaultView.getComputedStyle( option );
		return (
			text.getBoundingClientRect().width +
			parseFloat( paddingLeft ) +
			parseFloat( paddingRight )
		);
	} );
	return Math.floor( Math.max( 0, ...widest ) * options.length );
}

/**
 * Core's segmented control is one row that never wraps, so long labels ran over each other and out of the sidebar.
 *
 * @param {string} labels all labels, a new text measures again
 * @return {Array} the ref of the element around the control, and whether its labels fit in one row
 */
function useOneRow( labels ) {
	const ref = useRef( null );
	const [ fits, setFits ] = useState( true );
	// The other control takes this one's place: the option that had the focus keeps it.
	const focused = useRef( -1 );
	useLayoutEffect( () => {
		const option =
			ref.current?.querySelectorAll( 'button' )[ focused.current ];
		focused.current = -1;
		if ( ! option ) {
			return;
		}
		if ( ! fits || ! option.hasAttribute( 'aria-checked' ) ) {
			option.focus();
			return;
		}
		// Core's row chooses the radio that gets the focus, so it goes to the one already chosen, or to the field.
		const box = ref.current;
		box.tabIndex = -1;
		( box.querySelector( '[aria-checked="true"]' ) || box ).focus();
	}, [ fits ] );
	// Before the paint, or long labels would flash as one row.
	useLayoutEffect( () => {
		const box = ref.current;
		if ( ! box ) {
			return undefined;
		}
		const view = box.ownerDocument.defaultView;
		// The width one row needs, kept while the buttons wrap: they cannot say it themselves.
		let needed = 0;
		let live = true;
		function measure() {
			if ( ! live || ! box.clientWidth ) {
				return;
			}
			const row = box.querySelector( '.components-toggle-group-control' );
			if ( row ) {
				const before = row.style.whiteSpace;
				row.style.whiteSpace = 'nowrap';
				needed = rowWidth( row );
				row.style.whiteSpace = before;
			}
			const next = needed <= box.clientWidth;
			if ( next !== !! row ) {
				focused.current = Array.prototype.indexOf.call(
					box.querySelectorAll( 'button' ),
					box.ownerDocument.activeElement
				);
			}
			setFits( next );
		}
		const sized = view.ResizeObserver
			? new view.ResizeObserver( measure )
			: null;
		if ( sized ) {
			sized.observe( box );
		}
		const fonts = box.ownerDocument.fonts;
		if ( fonts && fonts.ready ) {
			fonts.ready.then( measure );
		}
		measure();
		return () => {
			live = false;
			if ( sized ) {
				sized.disconnect();
			}
		};
	}, [ labels ] );
	return [ ref, fits ];
}

// Core's button keeps its label on one line; one wider than the sidebar breaks instead.
const LONG_LABEL = {
	height: 'auto',
	maxWidth: '100%',
	overflowWrap: 'anywhere',
	minHeight: '2.5rem',
	whiteSpace: 'normal',
};

function ButtonGroupField( props ) {
	const options = props.field.options || {};
	const value = current( props );
	const set = writer( props );
	const [ ref, fits ] = useOneRow(
		choices( options )
			.map( ( choice ) => choice.label )
			.join( '\n' )
	);
	if ( fits && ToggleGroupControl && ToggleGroupControlOption ) {
		return wrap(
			'button_group',
			props,
			<ToggleGroupControl
				label={ props.field.label }
				hideLabelFromVision={ true }
				value={ value || undefined }
				isBlock={ true }
				isDeselectable={ true === options.allow_null }
				disabled={ !! props.disabled }
				onChange={ ( next ) => {
					const chosen = undefined === next ? '' : String( next );
					// Core's radio store reports its value on mount, so only a real change writes or the post is dirty.
					if ( chosen !== ( value || '' ) ) {
						set( chosen );
					}
				} }
				__next40pxDefaultSize={ true }
				__nextHasNoMarginBottom={ true }
			>
				{ choices( options ).map( ( choice ) => {
					return (
						<ToggleGroupControlOption
							key={ choice.value }
							value={ choice.value }
							label={ choice.label }
							disabled={ !! props.disabled }
						/>
					);
				} ) }
			</ToggleGroupControl>,
			ref
		);
	}
	return wrap(
		'button_group',
		props,
		<Flex
			role="group"
			aria-label={ props.field.label }
			gap={ 1 }
			wrap={ true }
			justify="flex-start"
		>
			{ choices( options ).map( ( choice ) => {
				const pressed = choice.value === value;
				return (
					<Button
						key={ choice.value }
						variant={ pressed ? 'primary' : 'secondary' }
						aria-pressed={ pressed }
						style={ LONG_LABEL }
						disabled={ !! props.disabled }
						__next40pxDefaultSize={ true }
						onClick={ () => {
							set(
								pressed && true === options.allow_null
									? ''
									: choice.value
							);
						} }
					>
						{ choice.label }
					</Button>
				);
			} ) }
		</Flex>,
		ref
	);
}

function CheckboxField( props ) {
	const options = props.field.options || {};
	const value = list( props );
	const set = writer( props );
	const all = choices( options );
	const horizontal = 'horizontal' === options.layout;
	return wrap(
		'checkbox',
		props,
		<fieldset>
			<legend className="screen-reader-text">
				{ props.field.label }
			</legend>
			<Flex
				direction={ horizontal ? 'row' : 'column' }
				wrap={ horizontal }
				gap={ horizontal ? 4 : 3 }
				justify="flex-start"
				align="flex-start"
			>
				{ all.map( ( choice ) => {
					return (
						<CheckboxControl
							key={ choice.value }
							label={ choice.label }
							checked={ -1 !== value.indexOf( choice.value ) }
							disabled={ !! props.disabled }
							onChange={ ( on ) => {
								// A stored value that is no choice today has no box to clear, so it stays.
								set(
									all
										.map( ( c ) => {
											return c.value;
										} )
										.filter( ( item ) => {
											return item === choice.value
												? on
												: -1 !== value.indexOf( item );
										} )
										.concat(
											value.filter(
												( item ) => ! known( all, item )
											)
										)
								);
							} }
							__nextHasNoMarginBottom={ true }
						/>
					);
				} ) }
			</Flex>
		</fieldset>
	);
}

function TrueFalseField( props ) {
	const options = props.field.options || {};
	const set = writer( props );
	const message =
		'string' === typeof options.message && options.message
			? options.message
			: '';
	return wrap(
		'true_false',
		props,
		<ToggleControl
			label={
				! message && props.hideLabel ? (
					<VisuallyHidden>{ props.field.label }</VisuallyHidden>
				) : (
					message || props.field.label
				)
			}
			aria-label={
				message ? props.field.label + ': ' + message : undefined
			}
			help={ linked( props.field.help ) }
			checked={ true === ( props.data || {} )[ props.field.id ] }
			disabled={ !! props.disabled }
			onChange={ ( on ) => {
				set( !! on );
			} }
			__nextHasNoMarginBottom={ true }
		/>
	);
}

if ( fields ) {
	fields.register( 'select', SelectField );
	fields.register( 'checkbox', CheckboxField );
	fields.register( 'radio', RadioField );
	fields.register( 'button_group', ButtonGroupField );
	TrueFalseField.ownsHelp = true;
	fields.register( 'true_false', TrueFalseField );
}
