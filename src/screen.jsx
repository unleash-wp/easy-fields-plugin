/**
 * The edit screen of a field group, drawn with core's components and our own fields, which PHP describes. It saves over
 * REST, so the page stays; core's form around it is never sent.
 */

import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import {
	BaseControl,
	Button,
	Card,
	CardFooter,
	CardHeader,
	CheckboxControl,
	Draggable,
	DropdownMenu,
	Icon,
	MenuGroup,
	MenuItem,
	Modal,
	Notice,
	SnackbarList,
	TextControl,
	VisuallyHidden,
	__experimentalHStack as HStack,
	__experimentalHeading as Heading,
	__experimentalText as Text,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useCopyToClipboard, useKeyboardShortcut } from '@wordpress/compose';
import {
	createElement,
	createPortal,
	createRoot,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Path, Rect, SVG } from '@wordpress/primitives';
import {
	check as checkIcon,
	chevronDown,
	chevronLeft,
	chevronUp,
	copy as copyIcon,
	dragHandle,
	moreVertical,
	pencil,
	plus,
	rowAfter,
	rowBefore,
	seen,
	trash as trashIcon,
	unseen,
	error as warning,
} from './icons';
import { TypeIcon, TypePicker } from './type-picker';

// For a field and for a whole group that the editor does not show.
function Hidden( { text } ) {
	return (
		<span className="easy-fields-badge">
			<Icon icon={ unseen } />
			{ text }
		</span>
	);
}

// One of our fields outside the block editor, labelled as core labels its own controls.
function Setting( { spec, id, value, locked, onChange } ) {
	const { Control, PlainField, namesItself, oneInput } =
		window.unleashwp.fields;
	const { name, type, label, options } = spec;
	const help = locked || spec.help || undefined;
	if ( '' === type ) {
		return (
			<PlainField
				data={ { [ name ]: value } }
				field={ { id: name, label, help } }
				attributeType={ spec.attribute_type }
				disabled={ !! locked }
				onChange={ ( change ) => onChange( change[ name ] ) }
			/>
		);
	}
	const inputId = oneInput( type, options ) ? id : undefined;
	const control = (
		<Control
			id={ name }
			type={ type }
			label={ label }
			help={ help }
			options={ options }
			attributeType={ spec.attribute_type }
			value={ value }
			disabled={ !! locked }
			inputId={ inputId }
			inGroup={ true }
			onChange={ onChange }
		/>
	);
	if ( namesItself( type, options ) ) {
		return control;
	}
	return (
		<BaseControl id={ id }>
			<BaseControl.VisualLabel
				as={ inputId ? 'label' : 'span' }
				htmlFor={ inputId }
			>
				{ label }
			</BaseControl.VisualLabel>
			{ control }
		</BaseControl>
	);
}

// Where in the editor the group sits, as a small drawing of it.
const AREAS = {
	sidebar: { x: 39, y: 11, width: 14, height: 26 },
	main: { x: 3, y: 27, width: 33, height: 10 },
	modal: { x: 13, y: 12, width: 30, height: 20 },
};

function PositionPicker( { spec, id, value, onChange } ) {
	return (
		<fieldset className="easy-fields-position">
			<BaseControl.VisualLabel as="legend">
				{ spec.label }
			</BaseControl.VisualLabel>
			<div className="easy-fields-position__options">
				{ spec.options.choices.map( ( { value: area, label } ) => (
					<label
						key={ area }
						htmlFor={ id + '-' + area }
						className="easy-fields-position__option"
					>
						<input
							type="radio"
							id={ id + '-' + area }
							name={ id }
							value={ area }
							checked={ area === value }
							onChange={ () => onChange( area ) }
						/>
						<SVG viewBox="0 0 56 40" aria-hidden="true">
							<Rect
								x="0.5"
								y="0.5"
								width="55"
								height="39"
								rx="2.5"
							/>
							<Path d="M0.5 8.5H55.5M8 16H31M8 21H25" />
							<Rect
								className="easy-fields-position__area"
								rx="1"
								{ ...AREAS[ area ] }
							/>
						</SVG>
						<span>{ label }</span>
					</label>
				) ) }
			</div>
		</fieldset>
	);
}

const CONTROLS = { type: TypePicker, position: PositionPicker };

const REQUIRED = [ 'title', 'post_types', 'label', 'name', 'choices' ];

// One control with what is wrong about it. Core's controls take no message, so the attributes are set on the element.
function Item( { name, id, problem, wide, children } ) {
	const node = useRef();
	const needed = REQUIRED.includes( name );
	useEffect( () => {
		// In a list the message says which row it is about.
		const inputs = wide
			? []
			: node.current.querySelectorAll(
					'input, textarea, .easy-fields-type__toggle'
				);
		inputs.forEach( ( input ) => {
			if ( needed && 'checkbox' !== input.type ) {
				input.setAttribute( 'aria-required', 'true' );
			}
		} );
		if ( ! problem ) {
			return undefined;
		}
		const before = Array.from( inputs, ( input ) =>
			input.getAttribute( 'aria-describedby' )
		);
		inputs.forEach( ( input, at ) => {
			input.setAttribute( 'aria-invalid', 'true' );
			input.setAttribute(
				'aria-describedby',
				[ id + '-problem', before[ at ] ].filter( Boolean ).join( ' ' )
			);
		} );
		return () =>
			inputs.forEach( ( input, at ) => {
				input.removeAttribute( 'aria-invalid' );
				if ( before[ at ] ) {
					input.setAttribute( 'aria-describedby', before[ at ] );
				} else {
					input.removeAttribute( 'aria-describedby' );
				}
			} );
	}, [ problem, needed, wide, id ] );
	return (
		<div
			ref={ node }
			className={ [
				'easy-fields-form__item is-' + name,
				needed && 'needs-value',
				wide && 'is-wide',
				problem && 'has-problem',
			]
				.filter( Boolean )
				.join( ' ' ) }
		>
			{ children }
			{ problem && (
				<p id={ id + '-problem' } className="easy-fields-form__problem">
					<Icon icon={ warning } />
					{ problem }
				</p>
			) }
		</div>
	);
}

function Settings( { specs, id, values, locked, change, fresh, problems } ) {
	const { shown, roomyTypes } = window.unleashwp.fields;
	return specs
		.filter( ( spec ) => shown( spec.conditions, values ) )
		.map( ( spec ) => (
			<Item
				key={ spec.name }
				name={ spec.name }
				id={ id + '-' + spec.name }
				wide={ roomyTypes.includes( spec.type ) }
				problem={ problems[ spec.name ] }
			>
				{ createElement( CONTROLS[ spec.name ] || Setting, {
					spec,
					id: id + '-' + spec.name,
					value: values[ spec.name ],
					locked: locked[ spec.name ],
					...( 'type' === spec.name && { fresh } ),
					onChange: ( value ) => change( { [ spec.name ]: value } ),
				} ) }
			</Item>
		) );
}

// A post meta key from a label: "Größe in m²" gives "groesse_in_m2".
function nameFrom( label, taken ) {
	const plain = label
		.toLowerCase()
		.replace( /ä/g, 'ae' )
		.replace( /ö/g, 'oe' )
		.replace( /ü/g, 'ue' )
		.replace( /ß/g, 'ss' )
		.normalize( 'NFKD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.replace( /[^a-z0-9]+/g, '_' )
		.replace( /^_+|_+$/g, '' );
	if ( '' === plain ) {
		return '';
	}
	const base = ( /^[a-z]/.test( plain ) ? plain : 'value_' + plain ).slice(
		0,
		60
	);
	// Upper and lower case are one ID.
	const used = taken.map( ( one ) => one.toLowerCase() );
	let name = base;
	for ( let n = 2; used.includes( name ); n++ ) {
		name = base + '_' + n;
	}
	return name;
}

// What a filter in PHP added to the form, by the name of its control.
const ADDED = window.easyFieldsScreen?.settings || [];
const settingKey = ( id ) => 'setting-' + id;

const labelOf = ( field ) => field.label || __( 'New field', 'easy-fields' );

let lastKey = 0;
// `key` is React's; `saved` locks the name, since stored values hang on it.
function draftField( field ) {
	return {
		label: '',
		name: '',
		type: OFFERED.includes( 'string' ) ? 'string' : OFFERED[ 0 ],
		help: '',
		required: false,
		off: false,
		...field,
		// Stored the other way round, so a field nothing is known about stays private.
		internal: !! field && ! field.public,
		choices: ( ( field && field.choices ) || [] ).join( '\n' ),
		...Object.fromEntries(
			ADDED.map( ( id ) => [ settingKey( id ), field?.settings?.[ id ] ] )
		),
		key: ++lastKey,
		saved: !! field,
		// The stored field this one is, or is a copy of.
		from: field?.from ?? field?.name,
		named: !! field,
	};
}

const freshField = () => ( { ...draftField(), fresh: true } );

function draftGroup( group, copied ) {
	return {
		post_types: [],
		position: 'sidebar',
		...group,
		on: ! group?.off,
		fields: group
			? group.fields.map( ( field ) => ( {
					...draftField( field ),
					...( copied && { saved: false, closed: true } ),
				} ) )
			: [ draftField() ],
	};
}

function payload( draft ) {
	return {
		post_types: draft.post_types,
		position: draft.position,
		off: ! draft.on,
		copy_of: window.easyFieldsScreen?.source,
		fields: draft.fields.map( ( field ) => ( {
			label: field.label,
			name: field.name,
			// A new field may carry the ID of one just removed.
			saved: field.saved,
			from: field.from,
			type: field.type,
			help: field.help,
			required: field.required,
			public: ! field.internal,
			off: field.off,
			choices: field.choices.split( '\n' ),
			...( ADDED.length > 0 && {
				// JSON leaves out undefined, and what a save does not name stays.
				settings: Object.fromEntries(
					ADDED.map( ( id ) => [
						id,
						field[ settingKey( id ) ] ?? null,
					] )
				),
			} ),
		} ) ),
	};
}

// The draft after a save: as the server stored it, or with what was typed meanwhile, where only the ID is settled.
function savedDraft( current, sent, { group, name } ) {
	const stored = new Map(
		sent.fields.map( ( { key }, at ) => [
			key,
			{ ...draftField( group.fields[ at ] ), key },
		] )
	);
	if ( current === sent ) {
		return {
			...current,
			...group,
			title: name,
			on: ! group.off,
			fields: [ ...stored.values() ],
		};
	}
	return {
		...current,
		fields: current.fields.map( ( field ) =>
			stored.has( field.key )
				? {
						...field,
						name: stored.get( field.key ).name,
						from: stored.get( field.key ).name,
						saved: true,
						named: true,
					}
				: field
		),
	};
}

// The ID as code calls it, with a button that puts it on the clipboard.
function CopyId( { name } ) {
	const [ copied, setCopied ] = useState( false );
	const ref = useCopyToClipboard( name, () => {
		setCopied( true );
		speak( __( 'Copied.', 'easy-fields' ) );
	} );
	useEffect( () => {
		if ( ! copied ) {
			return undefined;
		}
		const timer = setTimeout( () => setCopied( false ), 2000 );
		return () => clearTimeout( timer );
	}, [ copied ] );
	return (
		<span className="easy-fields-row__id">
			{ name && (
				<>
					<code>{ name }</code>
					<Button
						ref={ ref }
						size="small"
						icon={ copied ? checkIcon : copyIcon }
						label={
							copied
								? __( 'Copied.', 'easy-fields' )
								: sprintf(
										/* translators: %s: the field's ID */
										__( 'Copy "%s"', 'easy-fields' ),
										name
									)
						}
					/>
				</>
			) }
		</span>
	);
}

const OFFERED = window.easyFieldsScreen.categories.flatMap(
	( category ) => category.types
);

const specOf = ( specs, name ) => specs.find( ( spec ) => name === spec.name );

function focusProblem( node ) {
	const input = node.querySelector(
		'[aria-invalid="true"], .is-wide.has-problem button'
	);
	input?.scrollIntoView( { block: 'center' } );
	// The ID of a saved field is locked and takes no focus.
	( input?.disabled ? node.querySelector( 'input:enabled' ) : input )?.focus(
		{ preventScroll: true }
	);
}

function FieldRow( {
	field,
	specs,
	locked,
	types,
	theme,
	at,
	count,
	problems,
	failed,
	first,
	opened,
	busy,
	change,
	act,
	drag,
	picking,
	picked,
	pick,
} ) {
	const label = labelOf( field );
	// Without the switch no block can show the field, so the form says who does.
	const inBlocks = window.unleashwp.fields.shown(
		specOf( specs, 'internal' ).conditions,
		field
	);
	let how = theme;
	if ( inBlocks && [ 'image', 'file' ].includes( field.type ) ) {
		how = __(
			'To show it, connect "url" in an image or a button.',
			'easy-fields'
		);
	} else if ( inBlocks ) {
		how = __(
			'To show it, connect "content" in a paragraph.',
			'easy-fields'
		);
	}
	const hint = inBlocks && field.internal ? undefined : how;
	const describeSpec = ( spec ) => {
		if ( 'type' === spec.name ) {
			const { choices } = spec.options;
			return {
				...spec,
				help: types ? locked.text : hint,
				options: {
					// A type that is not offered any more stays on the field that has it.
					choices: choices.filter(
						( { value } ) =>
							value === field.type ||
							( types || OFFERED ).includes( value )
					),
				},
			};
		}
		return spec;
	};
	const [ unfolded, setOpen ] = useState( opened );
	const open = unfolded && ! picking;
	// A field just added asks for its type first.
	const fresh = useRef( !! field.fresh );
	const body = useRef();
	const wrong = Object.keys( problems ).length > 0;
	// Per try to save, not while the last mistakes are being fixed.
	const shown = useRef( 0 );
	useEffect( () => {
		if ( failed && wrong ) {
			setOpen( true );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ failed ] );
	useEffect( () => {
		if ( first && open && shown.current !== failed ) {
			shown.current = failed;
			focusProblem( body.current );
		}
	}, [ first, failed, open ] );
	const toggle = () => setOpen( ! open );
	const movable = count > 1 && ! picking;
	const name = (
		<>
			<span className="easy-fields-row__label">{ label }</span>
			{ wrong && ! open && (
				<>
					<Icon
						className="easy-fields-row__warning"
						icon={ warning }
					/>
					<VisuallyHidden>
						{ __(
							'Something is missing or not right',
							'easy-fields'
						) }
					</VisuallyHidden>
				</>
			) }
			{ field.off && <Hidden text={ __( 'Hidden', 'easy-fields' ) } /> }
		</>
	);
	const id = 'easy-fields-row-' + field.key;
	return (
		<div
			ref={ body }
			id={ id }
			data-key={ field.key }
			className={ [
				'easy-fields-row',
				open && 'is-open',
				picked && 'is-picked',
				field.off && 'is-off',
				wrong && ! open && 'has-problem',
				drag.over === at && 'is-drop-before',
				at === count - 1 && drag.over === count && 'is-drop-after',
			]
				.filter( Boolean )
				.join( ' ' ) }
		>
			<Draggable
				elementId={ id + '-title' }
				transferData={ {} }
				onDragStart={ () => drag.start( field.key ) }
				onDragEnd={ drag.end }
			>
				{ ( { onDraggableStart, onDraggableEnd } ) => (
					<div
						className="easy-fields-row__head"
						draggable={ movable }
						onDragStart={ onDraggableStart }
						onDragEnd={ onDraggableEnd }
					>
						{ picking ? (
							<CheckboxControl
								className="easy-fields-row__check"
								label={ name }
								checked={ picked }
								onChange={ pick }
								__nextHasNoMarginBottom={ true }
							/>
						) : (
							<>
								<span
									className="easy-fields-row__handle"
									// The menu moves a field for the keyboard and screen readers.
									aria-hidden="true"
								>
									<Icon icon={ dragHandle } />
								</span>
								<Button
									id={ id + '-title' }
									className="easy-fields-row__toggle"
									aria-expanded={ open }
									aria-controls={ id + '-body' }
									onClick={ toggle }
								>
									{ name }
								</Button>
							</>
						) }
						<CopyId name={ field.name } />
						<span className="easy-fields-row__type">
							<TypeIcon type={ field.type } />
							{
								specOf( specs, 'type' ).options.choices.find(
									( choice ) => field.type === choice.value
								)?.label
							}
						</span>
						<Button
							size="small"
							icon={ trashIcon }
							isDestructive={ true }
							label={ sprintf(
								/* translators: %s: the field's label */
								__( 'Remove "%s"', 'easy-fields' ),
								label
							) }
							onClick={ () => act( 'remove' ) }
						/>
						<DropdownMenu
							className="easy-fields-row__menu"
							icon={ moreVertical }
							label={ sprintf(
								/* translators: %s: the field's label */
								__( 'Options for "%s"', 'easy-fields' ),
								label
							) }
							toggleProps={ { size: 'small' } }
							popoverProps={ { placement: 'bottom-end' } }
						>
							{ ( { onClose } ) => {
								const item = (
									what,
									icon,
									text,
									disabled = false
								) => (
									<MenuItem
										icon={ icon }
										iconPosition="left"
										disabled={ disabled }
										onClick={ () => {
											onClose();
											act( what );
										} }
									>
										{ text }
									</MenuItem>
								);
								return (
									<>
										<MenuGroup>
											{ item(
												'up',
												chevronUp,
												__( 'Move up', 'easy-fields' ),
												0 === at
											) }
											{ item(
												'down',
												chevronDown,
												__(
													'Move down',
													'easy-fields'
												),
												count - 1 === at
											) }
										</MenuGroup>
										<MenuGroup>
											{ item(
												'before',
												rowBefore,
												__(
													'Add before',
													'easy-fields'
												)
											) }
											{ item(
												'after',
												rowAfter,
												__( 'Add after', 'easy-fields' )
											) }
											{ item(
												'copy',
												copyIcon,
												__( 'Duplicate', 'easy-fields' )
											) }
										</MenuGroup>
										<MenuGroup>
											{ item(
												'switch',
												field.off ? seen : unseen,
												field.off
													? __(
															'Show in the editor',
															'easy-fields'
														)
													: __(
															'Hide in the editor',
															'easy-fields'
														)
											) }
										</MenuGroup>
									</>
								);
							} }
						</DropdownMenu>
						<span
							className="easy-fields-row__chevron"
							aria-hidden="true"
							onClick={ toggle }
						>
							<Icon icon={ chevronDown } />
						</span>
					</div>
				) }
			</Draggable>
			<div id={ id + '-body' }>
				{ open && (
					<div className="easy-fields-form">
						<Settings
							problems={ problems }
							specs={ specs.map( describeSpec ) }
							id={ 'easy-fields-' + field.key }
							fresh={ fresh }
							values={ field }
							locked={
								field.saved
									? {
											name: locked.name,
											type:
												1 === types?.length &&
												locked.type,
										}
									: { name: busy && locked.name }
							}
							change={ change }
						/>
					</div>
				) }
			</div>
			{ at > 0 && ! picking && (
				// For the mouse only; the menu adds a field for everyone.
				<div className="easy-fields-row__between" aria-hidden="true">
					<Button
						variant="primary"
						size="small"
						icon={ plus }
						label={ __( 'Add field', 'easy-fields' ) }
						tabIndex={ -1 }
						onClick={ () => act( 'before' ) }
					/>
				</div>
			) }
		</div>
	);
}

const rowsOf = ( list ) =>
	Array.from( list.querySelectorAll( '.easy-fields-row' ) );

function GroupForm( {
	list,
	copied,
	fields: specs,
	locked,
	theme,
	...loaded
} ) {
	// What the server knows of the group; each save answers with it anew.
	const [ server, setServer ] = useState( loaded );
	const { id, group, types } = server;
	const [ first ] = useState( () => ( {
		...draftGroup( group, !! copied ),
		title: copied || loaded.name,
	} ) );
	const [ draft, setDraft ] = useState( first );
	const [ dirty, setDirty ] = useState( false );
	// What the server refused: `problems` name a field by its key and the control by `part`; `failed` tells one try from the next.
	const [ notice, setNotice ] = useState( null );
	const failed = notice?.failed || 0;
	const problemsOf = ( key ) =>
		Object.fromEntries(
			( notice?.problems || [] )
				.filter( ( one ) => one.part && key === one.key )
				.map( ( { part, text } ) => [ part, text ] )
		);
	const solved = ( key, parts ) =>
		setNotice( ( now ) => {
			const left = now?.problems.filter(
				( one ) => key !== one.key || ! parts.includes( one.part )
			);
			return left?.length ? { ...now, problems: left } : null;
		} );
	const [ busy, setBusy ] = useState( false );
	// "Saved.", below as in the editor, so nothing on the page moves.
	const [ snackbars, setSnackbars ] = useState( [] );
	const latest = useRef( draft );
	// The fields of a save on its way: its answer settles their names, so no other field may take one.
	const sending = useRef( [] );
	useLayoutEffect( () => {
		latest.current = draft;
	}, [ draft ] );
	const top = useRef();
	const tops = useRef( null );
	const wanted = useRef( null );
	// The key of the dragged field, and the place it would go to.
	const [ dragged, setDragged ] = useState( null );
	const [ over, setOver ] = useState( null );
	// The fields to remove, once confirmed.
	const [ leaving, setLeaving ] = useState( null );
	// The keys of the selected fields; null while none can be selected.
	const [ picked, setPicked ] = useState( null );

	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		const warn = ( event ) => event.preventDefault();
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	useEffect( () => {
		if ( ! failed ) {
			return;
		}
		const [ { key, part } ] = notice.problems;
		if ( ! part ) {
			top.current
				.querySelector( '.components-notice' )
				.scrollIntoView( { block: 'center' } );
		} else if ( ! key ) {
			focusProblem( top.current.querySelector( '.is-' + part ) );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ failed ] );

	// Enter in a text field sends core's form.
	useEffect( () => {
		const form = top.current.closest( 'form' );
		const submit = ( event ) => {
			if ( event.target === form ) {
				event.preventDefault();
				event.stopPropagation();
				save();
			}
		};
		// Before core's own handler, which locks the buttons.
		document.addEventListener( 'submit', submit, true );
		return () => document.removeEventListener( 'submit', submit, true );
	} );

	function change( values ) {
		setDraft( ( now ) => ( { ...now, ...values } ) );
		setDirty( true );
		solved( undefined, Object.keys( values ) );
	}

	async function save() {
		if ( busy ) {
			return;
		}
		setBusy( true );
		setSnackbars( [] );
		sending.current = draft.fields;
		try {
			const now = await apiFetch( {
				path: '/easy-fields/v1/groups/' + id,
				method: 'POST',
				data: {
					...payload( draft ),
					title: draft.title,
					// So the server can tell whether someone else saved since.
					version: server.version,
				},
			} );
			// Typed while it was saving, so it is not saved yet.
			const typed = latest.current !== draft;
			setServer( now );
			setDraft( ( current ) => savedDraft( current, draft, now ) );
			setDirty( typed );
			setNotice( null );
			setSnackbars( [
				{
					id: String( Date.now() ),
					content: __( 'Field group saved.', 'easy-fields' ),
				},
			] );
			// A new group now has an address of its own.
			window.history.replaceState(
				null,
				'',
				'post.php?post=' + now.id + '&action=edit'
			);
			document.title = document.title.replace( server.title, now.title );
		} catch ( error ) {
			setPicked( null );
			setNotice( {
				failed: Date.now(),
				// Kept, as the list gets shorter with every mistake fixed.
				first: draft.fields[ error?.data?.field ]?.key,
				problems: ( error?.data?.problems || [ {} ] ).map(
					( { field, part, message } ) => ( {
						key: draft.fields[ field ]?.key,
						part,
						text:
							message ||
							error?.message ||
							__(
								'The field group was not saved. Check your connection and try again.',
								'easy-fields'
							),
					} )
				),
			} );
		}
		sending.current = [];
		setBusy( false );
	}

	// The editor's shortcut; an open menu or window keeps its own.
	useKeyboardShortcut(
		'mod+s',
		( event ) => {
			if (
				event.target === document.body ||
				event.target.closest(
					'#easy-fields-bar, #easy-fields-screen, .easy-fields-picker'
				)
			) {
				event.preventDefault();
				save();
			}
		},
		{ bindGlobal: true }
	);

	function changeField( at, values ) {
		const fields = draft.fields.slice();
		const next = { ...fields[ at ], ...values };
		if ( 'name' in values ) {
			next.named = true;
		}
		// The name follows the label until someone writes one.
		if ( 'label' in values && ! next.named ) {
			next.name = nameFrom(
				values.label,
				[ ...fields, ...sending.current ]
					.filter( ( one ) => one.key !== next.key )
					.map( ( one ) => one.name )
			);
		}
		fields[ at ] = next;
		change( { fields } );
		const parts = Object.keys( values );
		solved( next.key, [
			...parts,
			// These settle the ID, and whether choices are needed.
			...( ( 'label' in values && ! next.named ) || 'internal' in values
				? [ 'name' ]
				: [] ),
			...( 'type' in values ? [ 'choices' ] : [] ),
		] );
	}

	// Writes a new order or number of fields; the rows glide there, and the focus follows what the user did.
	function arrange( fields, key, target, said ) {
		tops.current = new Map(
			rowsOf( top.current ).map( ( el ) => [
				el.dataset.key,
				el.getBoundingClientRect().top,
			] )
		);
		wanted.current = { key, target };
		speak( said );
		setNotice( null );
		change( { fields } );
	}

	function move( from, to, target ) {
		const fields = draft.fields.slice();
		const [ field ] = fields.splice( from, 1 );
		fields.splice( to, 0, field );
		arrange(
			fields,
			field.key,
			target,
			sprintf(
				/* translators: 1: the field's label, 2: its new place, 3: the number of fields */
				__( '%1$s moved to position %2$d of %3$d.', 'easy-fields' ),
				labelOf( field ),
				to + 1,
				fields.length
			)
		);
	}

	function insert( at, field ) {
		const fields = draft.fields.slice();
		fields.splice( at, 0, field );
		arrange(
			fields,
			field.key,
			field.fresh
				? '.easy-fields-type__toggle'
				: '.easy-fields-form input:enabled',
			sprintf(
				/* translators: %s: the field's label */
				__( '%s added.', 'easy-fields' ),
				labelOf( field )
			)
		);
	}

	// A copy is a new field, so it needs an ID of its own.
	const copyOf = ( field, fields ) => ( {
		...field,
		key: ++lastKey,
		fresh: false,
		closed: false,
		saved: false,
		named: false,
		name: nameFrom(
			field.label,
			fields.map( ( one ) => one.name )
		),
	} );

	function remove( gone ) {
		// By key, as a save meanwhile replaces the fields.
		const keys = gone.map( ( { key } ) => key );
		const at = draft.fields.findIndex( ( { key } ) => key === keys[ 0 ] );
		const fields = draft.fields.filter(
			( { key } ) => ! keys.includes( key )
		);
		setLeaving( null );
		setPicked( null );
		arrange(
			fields,
			( fields[ at ] || fields[ fields.length - 1 ] )?.key,
			'.easy-fields-row__toggle',
			1 === gone.length
				? sprintf(
						/* translators: %s: the field's label */
						__( '%s removed.', 'easy-fields' ),
						labelOf( gone[ 0 ] )
					)
				: sprintf(
						/* translators: %d: the number of fields */
						_n(
							'%d field removed.',
							'%d fields removed.',
							gone.length,
							'easy-fields'
						),
						gone.length
					)
		);
	}

	// Each copy goes below its field, and all stay closed.
	function duplicate( some ) {
		const fields = draft.fields.slice();
		let firstCopy;
		some.forEach( ( field ) => {
			const copy = { ...copyOf( field, fields ), closed: true };
			fields.splice( fields.indexOf( field ) + 1, 0, copy );
			firstCopy ??= copy.key;
		} );
		setPicked( null );
		arrange(
			fields,
			firstCopy,
			'.easy-fields-row__toggle',
			sprintf(
				/* translators: %d: the number of fields */
				_n(
					'%d field duplicated.',
					'%d fields duplicated.',
					some.length,
					'easy-fields'
				),
				some.length
			)
		);
	}

	function act( at, what ) {
		const field = draft.fields[ at ];
		if ( 'up' === what || 'down' === what ) {
			move(
				at,
				'up' === what ? at - 1 : at + 1,
				'.easy-fields-row__menu button'
			);
		} else if ( 'remove' === what ) {
			setLeaving( [ field ] );
		} else if ( 'switch' === what ) {
			speak(
				field.off
					? __( 'Shown in the editor.', 'easy-fields' )
					: __(
							'Hidden in the editor, but the site keeps showing the content.',
							'easy-fields'
						)
			);
			changeField( at, { off: ! field.off } );
		} else if ( 'copy' === what ) {
			insert( at + 1, copyOf( field, draft.fields ) );
		} else {
			insert( 'before' === what ? at : at + 1, freshField() );
		}
	}

	useLayoutEffect( () => {
		const before = tops.current;
		if ( ! before ) {
			return;
		}
		tops.current = null;
		if (
			! window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches
		) {
			rowsOf( top.current ).forEach( ( el ) => {
				const by =
					before.get( el.dataset.key ) -
					el.getBoundingClientRect().top;
				if ( Math.abs( by ) > 1 ) {
					el.animate(
						[
							{ transform: `translateY(${ by }px)` },
							{ transform: 'none' },
						],
						{ duration: 200, easing: 'ease-out' }
					);
				}
			} );
		}
		const { key, target } = wanted.current;
		const row = rowsOf( top.current ).find(
			( el ) => String( key ) === el.dataset.key
		);
		(
			row?.querySelector( target ) ||
			top.current.querySelector( '.easy-fields-screen__add' )
		).focus();
	} );

	const chosen = draft.fields.filter( ( { key } ) =>
		picked?.includes( key )
	);

	// Anywhere on the page: above the list it is the first place, below it the last.
	useEffect( () => {
		if ( ! dragged ) {
			return undefined;
		}
		const target = ( event ) => {
			event.preventDefault();
			const rows = rowsOf( top.current );
			const at = rows.findIndex( ( row ) => {
				const { top: start, height } = row.getBoundingClientRect();
				return event.clientY <= start + height / 2;
			} );
			return at < 0 ? rows.length : at;
		};
		const hover = ( event ) => setOver( target( event ) );
		const drop = ( event ) => {
			const from = draft.fields.findIndex(
				( { key } ) => dragged === key
			);
			let to = target( event );
			if ( from < to ) {
				to--;
			}
			drag.end();
			if ( from !== to ) {
				move( from, to, '.easy-fields-row__toggle' );
			}
		};
		document.addEventListener( 'dragover', hover );
		document.addEventListener( 'drop', drop );
		return () => {
			document.removeEventListener( 'dragover', hover );
			document.removeEventListener( 'drop', drop );
		};
	} );
	const drag = {
		over,
		start: setDragged,
		end: () => {
			setDragged( null );
			setOver( null );
		},
	};

	return (
		<div ref={ top } className="easy-fields-screen">
			{ createPortal(
				<div className="easy-fields-bar">
					<VisuallyHidden as="h1">{ server.title }</VisuallyHidden>
					<Button
						className="easy-fields-bar__back"
						icon={ chevronLeft }
						label={ __( 'All field groups', 'easy-fields' ) }
						href={ list }
						__next40pxDefaultSize={ true }
					/>
					<Button
						className="easy-fields-bar__save"
						variant="primary"
						onClick={ save }
						isBusy={ busy }
						disabled={ busy }
						accessibleWhenDisabled={ true }
						__next40pxDefaultSize={ true }
					>
						{ __( 'Save', 'easy-fields' ) }
					</Button>
				</div>,
				document.getElementById( 'easy-fields-bar' )
			) }
			{ leaving && (
				<Modal
					title={
						1 === leaving.length
							? sprintf(
									/* translators: %s: the field's label */
									__( 'Remove "%s"?', 'easy-fields' ),
									labelOf( leaving[ 0 ] )
								)
							: sprintf(
									/* translators: %d: the number of fields */
									_n(
										'Remove %d field?',
										'Remove %d fields?',
										leaving.length,
										'easy-fields'
									),
									leaving.length
								)
					}
					size="small"
					onRequestClose={ () => setLeaving( null ) }
				>
					<VStack spacing={ 6 }>
						<Text>
							{ draft.fields.some(
								( { key, saved } ) =>
									saved &&
									leaving.some( ( one ) => key === one.key )
							)
								? __(
										'After saving, what you remove is gone from the editor and from blocks. Content already entered stays stored.',
										'easy-fields'
									)
								: __( 'Not saved yet.', 'easy-fields' ) }
						</Text>
						<HStack justify="flex-end">
							<Button
								variant="tertiary"
								onClick={ () => setLeaving( null ) }
								__next40pxDefaultSize={ true }
							>
								{ __( 'Cancel', 'easy-fields' ) }
							</Button>
							<Button
								variant="primary"
								isDestructive={ true }
								onClick={ () => remove( leaving ) }
								__next40pxDefaultSize={ true }
							>
								{ __( 'Remove', 'easy-fields' ) }
							</Button>
						</HStack>
					</VStack>
				</Modal>
			) }
			{ notice && (
				<Notice status="error" onRemove={ () => setNotice( null ) }>
					<HStack alignment="left" spacing={ 2 }>
						<Icon icon={ warning } />
						<span>
							{ notice.problems
								.filter( ( { part } ) => ! part )
								.map( ( { text } ) => text )
								.join( ' ' ) ||
								__(
									'The field group was not saved, because something is missing or not right.',
									'easy-fields'
								) }
						</span>
					</HStack>
				</Notice>
			) }
			<div className="easy-fields-screen__columns">
				<div className="easy-fields-screen__head">
					<Item
						name="title"
						id="easy-fields-title"
						problem={ problemsOf( undefined ).title }
					>
						<TextControl
							className="easy-fields-screen__title"
							label={ __(
								'Name of the field group',
								'easy-fields'
							) }
							placeholder={ __( 'Add title', 'easy-fields' ) }
							hideLabelFromVision={ true }
							// A new group starts with its name, as core's own screen does.
							// eslint-disable-next-line jsx-a11y/no-autofocus
							autoFocus={ '' === first.title && ! group }
							value={ draft.title }
							onChange={ ( value ) => change( { title: value } ) }
							__next40pxDefaultSize={ true }
							__nextHasNoMarginBottom={ true }
						/>
					</Item>
					{ ( picked || draft.fields.length > 1 ) && (
						<Button
							className="easy-fields-screen__select"
							variant="secondary"
							icon={ picked ? undefined : pencil }
							isDestructive={ !! picked }
							onClick={ () => {
								setNotice( null );
								setPicked( picked ? null : [] );
							} }
							size="compact"
						>
							{ picked
								? __( 'Exit', 'easy-fields' )
								: __( 'Select', 'easy-fields' ) }
						</Button>
					) }
					{ ! draft.on && (
						<Hidden text={ __( 'Inactive', 'easy-fields' ) } />
					) }
				</div>
				<Card>
					{ picked && (
						<CardHeader
							className="easy-fields-screen__picked"
							size="small"
						>
							<CheckboxControl
								label={ __( 'Select all', 'easy-fields' ) }
								checked={
									chosen.length === draft.fields.length
								}
								indeterminate={
									chosen.length > 0 &&
									chosen.length < draft.fields.length
								}
								onChange={ ( all ) =>
									setPicked(
										all
											? draft.fields.map(
													( { key } ) => key
												)
											: []
									)
								}
								__nextHasNoMarginBottom={ true }
							/>
							<HStack justify="flex-end" expanded={ false }>
								<Text variant="muted" aria-live="polite">
									{ sprintf(
										/* translators: %d: the number of selected fields */
										__( '%d selected', 'easy-fields' ),
										chosen.length
									) }
								</Text>
								<Button
									variant="secondary"
									disabled={ ! chosen.length }
									accessibleWhenDisabled={ true }
									onClick={ () => duplicate( chosen ) }
									size="compact"
								>
									{ __( 'Duplicate', 'easy-fields' ) }
								</Button>
								<Button
									variant="secondary"
									isDestructive={ true }
									disabled={ ! chosen.length }
									accessibleWhenDisabled={ true }
									onClick={ () => setLeaving( chosen ) }
									size="compact"
								>
									{ __( 'Remove', 'easy-fields' ) }
								</Button>
							</HStack>
						</CardHeader>
					) }
					{ draft.fields.map( ( field, at ) => (
						<FieldRow
							key={ field.key }
							field={ field }
							specs={ specs.field }
							locked={ locked }
							// What a stored field can still become.
							types={
								field.saved &&
								Object.hasOwn( types, field.name ) &&
								types[ field.name ]
							}
							theme={ theme }
							at={ at }
							count={ draft.fields.length }
							opened={ ! field.saved && ! field.closed }
							busy={ busy }
							problems={ problemsOf( field.key ) }
							failed={ failed }
							first={ failed > 0 && field.key === notice.first }
							change={ ( values ) => changeField( at, values ) }
							act={ ( what ) => act( at, what ) }
							drag={ drag }
							picking={ null !== picked }
							picked={ chosen.includes( field ) }
							pick={ ( on ) =>
								setPicked(
									on
										? [ ...picked, field.key ]
										: picked.filter(
												( key ) => key !== field.key
											)
								)
							}
						/>
					) ) }
					{ ! picked && (
						<CardFooter>
							<Button
								className="easy-fields-screen__add"
								variant="secondary"
								icon={ plus }
								onClick={ () =>
									insert( draft.fields.length, freshField() )
								}
								__next40pxDefaultSize={ true }
							>
								{ __( 'Add field', 'easy-fields' ) }
							</Button>
						</CardFooter>
					) }
				</Card>
				<section
					className="easy-fields-sidebar"
					aria-labelledby="easy-fields-sidebar-title"
				>
					<div className="easy-fields-sidebar__head">
						<Heading
							id="easy-fields-sidebar-title"
							level={ 2 }
							size={ 13 }
							weight={ 500 }
						>
							{ __( 'Settings', 'easy-fields' ) }
						</Heading>
					</div>
					<div className="easy-fields-sidebar__body">
						<VStack spacing={ 6 }>
							<Settings
								problems={ problemsOf( undefined ) }
								specs={ specs.group }
								id="easy-fields-group"
								values={ draft }
								locked={ {} }
								change={ change }
							/>
						</VStack>
					</div>
					{ server.trash && (
						<div className="easy-fields-sidebar__body">
							<HStack alignment="left" spacing={ 4 }>
								<Button
									variant="link"
									href={ server.duplicate }
								>
									{ __( 'Duplicate', 'easy-fields' ) }
								</Button>
								<Button
									variant="link"
									isDestructive={ true }
									href={ server.trash }
								>
									{ __( 'Move to Trash', 'easy-fields' ) }
								</Button>
							</HStack>
						</div>
					) }
				</section>
			</div>
			<SnackbarList
				className="easy-fields-screen__saved"
				notices={ snackbars }
				onRemove={ () => setSnackbars( [] ) }
			/>
		</div>
	);
}

const node = document.getElementById( 'easy-fields-screen' );
if ( node && window.easyFieldsScreen ) {
	createRoot( node ).render( <GroupForm { ...window.easyFieldsScreen } /> );
}
