/**
 * An options page's form, drawn as core's settings pages are. Built into build/options.js, as fields.jsx.
 */

import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { __experimentalText as Text } from '@wordpress/components';
import { __experimentalFetchLinkSuggestions as fetchLinkSuggestions } from '@wordpress/core-data';
import { dispatch } from '@wordpress/data';
import {
	useRef,
	useEffect,
	useState,
	Fragment,
	createRoot,
	render,
} from '@wordpress/element';
import { hasFilter, addFilter } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import { MediaUpload, uploadMedia } from '@wordpress/media-utils';

const root = ( window.unleashwp = window.unleashwp || {} );
const page = root.optionsPage;
const node = document.getElementById( 'unleashwp-options' );

// Fields ask the block editor's settings for the media library, the palettes and the link search.
function connectEditorSettings() {
	if ( ! hasFilter( 'editor.MediaUpload' ) ) {
		addFilter( 'editor.MediaUpload', 'unleashwp/options-media', () => {
			return MediaUpload;
		} );
	}
	if ( dispatch( 'core/block-editor' ) ) {
		dispatch( 'core/block-editor' ).updateSettings( {
			mediaUpload: uploadMedia,
			__experimentalFeatures: page.features,
			__experimentalFetchLinkSuggestions: fetchLinkSuggestions,
		} );
	}
}

function text( key, fallback ) {
	const texts = root.texts || {};
	return 'string' === typeof texts[ key ] ? texts[ key ] : fallback;
}

function fieldOf( name ) {
	let found = null;
	page.groups.forEach( ( group ) => {
		group.fields.forEach( ( f ) => {
			if ( f.name === name ) {
				found = f;
			}
		} );
	} );
	return found;
}

function failure( error ) {
	const field = fieldOf( error && error.data && error.data.field );
	if ( ! field ) {
		return {
			text: text(
				'optionsSaveFailed',
				__(
					'Your changes were not saved. Check the fields and try again.',
					'easy-fields'
				)
			),
		};
	}
	const named = ( name ) => ( fieldOf( name ) || {} ).label || name;
	if ( 'not_saved' === error.data.reason ) {
		const written = error.data.written || [];
		return {
			field: field.name,
			text: written.length
				? sprintf(
						text(
							'optionsPartStored',
							/* translators: 1: the field's label, 2: the names of the fields saved before it */
							__(
								'"%1$s" could not be stored. These fields were saved: %2$s. Save again.',
								'easy-fields'
							)
						),
						named( field.name ),
						written.map( named ).join( ', ' )
					)
				: sprintf(
						text(
							'optionsNotStored',
							/* translators: %s: the field's label */
							__(
								'"%s" could not be stored. Save again.',
								'easy-fields'
							)
						),
						named( field.name )
					),
		};
	}
	if ( 'unread' === error.data.reason ) {
		return {
			text: text(
				'optionsNoAnswer',
				__(
					'Your changes were not saved because of a database error. Save again.',
					'easy-fields'
				)
			),
		};
	}
	if ( 'required' === error.data.reason ) {
		return {
			field: field.name,
			text: sprintf(
				text(
					'optionsRequired',
					/* translators: %s: the names of the fields */
					__(
						'Your changes were not saved. Fill in the required fields: %s.',
						'easy-fields'
					)
				),
				field.label || field.name
			),
			help: root.fields.requiredMessage( null ),
		};
	}
	if ( 'rejected' === error.data.reason ) {
		return {
			field: field.name,
			text: sprintf(
				text(
					'optionsFieldFailed',
					/* translators: %s: the field's label */
					__(
						'Your changes were not saved: "%s" does not hold a valid value. Correct it and save again.',
						'easy-fields'
					)
				),
				field.label || field.name
			),
			help: error.message,
		};
	}
	const taken =
		'core' === error.data.reason || 'foreign' === error.data.reason;
	const message = taken
		? text(
				'optionsFieldTaken',
				/* translators: %s: the field's label */
				__(
					'Your changes were not saved: WordPress or another plugin already keeps a value where "%s" would be stored.',
					'easy-fields'
				)
			)
		: text(
				'optionsFieldFailed',
				/* translators: %s: the field's label */
				__(
					'Your changes were not saved: "%s" does not hold a valid value. Correct it and save again.',
					'easy-fields'
				)
			);
	return {
		field: field.name,
		text: sprintf( message, field.label || field.name ),
		help: taken
			? text(
					'optionsLocked',
					__(
						'WordPress or another plugin manages this value, so there is nothing for you to do here.',
						'easy-fields'
					)
				)
			: text(
					'optionsInvalid',
					__( 'This value is not valid.', 'easy-fields' )
				),
	};
}

// What the rules of a group read: a toggle nobody has saved yet is off, a locked one reads nothing.
function ruleValues( group, values, locked ) {
	return root.fields.togglesOff(
		values,
		group.fields
			.filter(
				( f ) => 'boolean' === f.attribute_type && ! locked[ f.name ]
			)
			.map( ( f ) => f.name )
	);
}

// Nobody can fill in a field that is locked or whose type is switched off.
function needs( f, locked ) {
	const types = ( root.fieldsData || {} ).types || {};
	return (
		!! f.options &&
		true === f.options.required &&
		! locked &&
		( '' === f.type || ( types[ f.type ] || {} ).active === true )
	);
}

function changed( values, loaded ) {
	const out = {};
	Object.keys( values ).forEach( ( name ) => {
		const now = root.fields.toSend( values[ name ] );
		if (
			JSON.stringify( now ) !== JSON.stringify( loaded[ name ] ?? null )
		) {
			out[ name ] = now;
		}
	} );
	return out;
}

function plainForm( value ) {
	if ( Array.isArray( value ) ) {
		return value.map( plainForm );
	}
	if ( value && 'object' === typeof value ) {
		const out = {};
		Object.keys( value )
			.sort()
			.forEach( ( key ) => {
				const cell = plainForm( value[ key ] );
				if ( null !== cell ) {
					out[ key ] = cell;
				}
			} );
		return out;
	}
	return undefined === value || '' === value ? null : value;
}
const canon = ( value ) => JSON.stringify( plainForm( value ) );

// A plugin whose type needs the full width adds the type's name to wideTypes.
const WIDE = [ 'wysiwyg', 'textarea', 'oembed' ];

function Field( props ) {
	const f = props.field;
	const value = props.values[ f.name ];
	const box = useRef( null );
	let note = f.help;
	if ( 'unread' === props.locked ) {
		note = text(
			'optionsUnread',
			__(
				'This value could not be loaded from the database. Reload the page to try again.',
				'easy-fields'
			)
		);
	} else if ( 'foreign' === props.locked ) {
		note = text(
			'optionsForeign',
			__(
				'This option was stored without this form and may belong to another plugin, so it stays as it is. If it is yours, note its value, delete it and store the value with easy_fields_update_option(). If not, give this field another name.',
				'easy-fields'
			)
		);
	} else if ( props.locked ) {
		note = text(
			'optionsLocked',
			__(
				'WordPress or another plugin manages this value, so there is nothing for you to do here.',
				'easy-fields'
			)
		);
	}
	const help = props.error ? (
		<Text isDestructive>{ props.error }</Text>
	) : (
		root.fields.linked( note ) || undefined
	);

	useEffect( () => {
		const wrapper = box.current;
		const input =
			wrapper &&
			( wrapper.querySelector(
				'input:not([type="hidden"]):not([type="checkbox"]), textarea, select, [contenteditable="true"]'
			) ||
				wrapper.querySelector( 'input, button' ) );
		if ( ! input ) {
			return;
		}
		// In a group of inputs any one would do, so none of them is required for the browser.
		input.required = needs( f, props.locked ) && single;
		root.fields.describe( input, f.name + '__help', !! help );
		input.classList.toggle( 'form-required', !! props.error );
		if ( props.error ) {
			input.setAttribute( 'aria-invalid', 'true' );
			if ( props.focus ) {
				input.focus();
			}
		} else {
			input.removeAttribute( 'aria-invalid' );
		}
	}, [ props.error, props.locked, !! help ] );
	function set( next ) {
		props.onChange( f.name, next );
	}
	const wrapperClass = props.error ? 'form-required form-invalid' : '';
	const plain = '' === f.type;
	const self = plain
		? 'boolean' === f.attribute_type
		: root.fields.namesItself( f.type, f.options );
	const single =
		! self &&
		( plain
			? 'object' !== f.attribute_type && 'array' !== f.attribute_type
			: 'textarea' === f.type ||
				( 'select' === f.type &&
					true !== ( f.options || {} ).multiple ) );
	const inputId = single ? f.name + '__input' : undefined;
	let control;
	if ( plain ) {
		control = (
			<root.fields.PlainField
				data={ props.values }
				disabled={ !! props.locked }
				field={ {
					id: f.name,
					label: f.label,
					required: needs( f, props.locked ),
				} }
				attributeType={ f.attribute_type }
				hideLabel={ true }
				inputId={ inputId }
				onChange={ ( change ) => {
					set( change[ f.name ] );
				} }
			/>
		);
	} else {
		control = (
			<root.fields.Control
				id={ f.name }
				type={ f.type }
				label={ f.label }
				options={ f.options }
				attributeType={ f.attribute_type }
				value={ value }
				disabled={ !! props.locked }
				hideLabel={ true }
				inputId={ inputId }
				// Core's own left opening would cover the label and the admin menu on a page.
				popoverPlacement="bottom-start"
				onChange={ set }
			/>
		);
	}
	const narrow = WIDE.concat( root.wideTypes || [] ).indexOf( f.type ) < 0;
	const named =
		single || plain || self || root.fields.groupsItself( f.type ) ? (
			control
		) : (
			<fieldset aria-labelledby={ f.name + '__label' }>
				{ control }
			</fieldset>
		);
	return (
		<table className="form-table" role="presentation">
			<tbody>
				<tr className={ wrapperClass || undefined }>
					<th scope="row" id={ f.name + '__label' }>
						{ single ? (
							<label htmlFor={ inputId }>
								{ root.fields.marked( f.label, f.options ) }
							</label>
						) : (
							root.fields.marked( f.label, f.options )
						) }
					</th>
					<td>
						<div
							ref={ box }
							className={ narrow ? 'regular-text' : undefined }
						>
							{ named }
							{ help ? (
								<p
									className="description"
									id={ f.name + '__help' }
								>
									{ help }
								</p>
							) : null }
						</div>
					</td>
				</tr>
			</tbody>
		</table>
	);
}

function Form() {
	const state = useState( null );
	const values = state[ 0 ];
	const setValues = state[ 1 ];
	const noticeState = useState( null );
	const notice = noticeState[ 0 ];
	const setNotice = noticeState[ 1 ];
	const busyState = useState( false );
	const busy = busyState[ 0 ];
	const setBusy = busyState[ 1 ];
	const lockedState = useState( {} );
	const locked = lockedState[ 0 ];
	const setLocked = lockedState[ 1 ];
	const missingState = useState( [] );
	const missing = missingState[ 0 ];
	const setMissing = missingState[ 1 ];
	const errorState = useState( null );
	const error = errorState[ 0 ];
	const setError = errorState[ 1 ];
	const revealState = useState( {} );
	const reveal = revealState[ 0 ];
	const setReveal = revealState[ 1 ];
	const loaded = useRef( {} );
	// Fields whose stored value does not fit the type: they look empty but are not.
	const unshown = useRef( [] );
	const noticeBox = useRef( null );
	const saveButton = useRef( null );

	// Core reloads a page after saving; here the notice takes the focus, so it is read once wherever the page was scrolled.
	useEffect( () => {
		if ( ! notice ) {
			return;
		}
		if (
			noticeBox.current &&
			( 'success' === notice.status || ( ! error && ! missing.length ) )
		) {
			noticeBox.current.focus();
			return;
		}
		speak( notice.text, 'assertive' );
	}, [ notice ] );

	useEffect( () => {
		apiFetch( { path: page.path } )
			.then( ( response ) => {
				loaded.current = response.values || {};
				unshown.current = response.unshown || [];
				setValues( loaded.current );
				setLocked( response.locked || {} );
			} )
			.catch( () => {
				setNotice( {
					status: 'error',
					text: text(
						'optionsLoadFailed',
						__(
							'The settings could not be loaded. Reload the page to try again.',
							'easy-fields'
						)
					),
				} );
			} );
	}, [] );

	function change( name, next ) {
		setValues( ( current ) => {
			const copy = Object.assign( {}, current );
			copy[ name ] = next;
			return copy;
		} );
	}

	// A field in a closed tab or accordion is not drawn and could not take the focus.
	function open( name ) {
		if ( ! document.getElementById( name + '__label' ) ) {
			// The parts opened before keep their turn, so they stay as they are.
			setReveal( ( now ) => ( {
				...now,
				[ name ]: Math.max( 0, ...Object.values( now ) ) + 1,
			} ) );
		}
	}

	function save( event ) {
		event.preventDefault();
		setNotice( null );
		setError( null );
		const absent = [];
		page.groups.forEach( ( group ) => {
			const ruled = ruleValues( group, values, locked );
			group.fields.forEach( ( f ) => {
				if (
					needs( f, locked[ f.name ] ) &&
					! (
						unshown.current.includes( f.name ) &&
						null === ( values[ f.name ] ?? null )
					) &&
					root.fields.shown( f.conditions, ruled ) &&
					root.fields.sectionShown( group.sections, f.name, ruled ) &&
					root.fields.isBlank( values[ f.name ] )
				) {
					absent.push( f );
				}
			} );
		} );
		setMissing( absent.map( ( f ) => f.name ) );
		if ( absent.length ) {
			open( absent[ 0 ].name );
			setNotice( {
				status: 'error',
				text: sprintf(
					text(
						'optionsRequired',
						/* translators: %s: the names of the fields */
						__(
							'Your changes were not saved. Fill in the required fields: %s.',
							'easy-fields'
						)
					),
					absent.map( ( f ) => f.label || f.name ).join( ', ' )
				),
			} );
			return;
		}
		setBusy( true );
		// Only what was changed here, so a second window's changes to other fields stay.
		const sent = changed( values, loaded.current );
		apiFetch( { path: page.path, method: 'POST', data: { values: sent } } )
			.then( ( response ) => {
				loaded.current = response.values;
				unshown.current = response.unshown || [];
				setLocked( response.locked || {} );
				// What was typed while the save was on its way stays.
				setValues( ( now ) => {
					const next = { ...response.values };
					Object.keys( now ).forEach( ( name ) => {
						if ( now[ name ] !== values[ name ] ) {
							next[ name ] = now[ name ];
						}
					} );
					return next;
				} );
				const skipped = response.skipped || [];
				setNotice(
					skipped.length
						? {
								status: 'warning',
								text: root.fields.skippedText(
									skipped.map(
										( name ) =>
											fieldOf( name )?.label || name
									)
								),
							}
						: {
								status: 'success',
								text: text(
									'optionsSaved',
									__( 'Settings saved.', 'easy-fields' )
								),
							}
				);
			} )
			.catch( ( refusal ) => {
				const why = failure( refusal );
				// Stored before the database failed, so going back to the old value is a change again.
				( refusal?.data?.written || [] ).forEach( ( name ) => {
					loaded.current = {
						...loaded.current,
						[ name ]: sent[ name ],
					};
				} );
				setError( why.field ? why : null );
				if ( why.field ) {
					open( why.field );
				}
				setNotice( { status: 'error', text: why.text } );
			} )
			.finally( () => {
				setBusy( false );
			} );
	}

	// Only a value that differs from the stored one counts; empty, null and absent are alike, key order is not.
	const dirty =
		null !== values &&
		Object.keys( changed( values, loaded.current ) ).some(
			( name ) =>
				canon( root.fields.toSend( values[ name ] ) ) !==
				canon( loaded.current[ name ] )
		);
	useEffect( () => {
		if ( ! dirty || ! window.addEventListener ) {
			return;
		}
		const warn = ( event ) => {
			event.preventDefault();
			// Older browsers show their question only when this is set.
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	let body;
	if ( null === values ) {
		body = notice ? null : (
			<>
				<span className="spinner is-active" aria-hidden="true" />
				<p className="screen-reader-text" role="status">
					{ __( 'Loading…', 'easy-fields' ) }
				</p>
			</>
		);
	} else {
		body = page.groups.map( ( group, i ) => {
			const nodes = {};
			const ruled = ruleValues( group, values, locked );
			const fields = group.fields
				.filter( ( f ) => {
					return root.fields.shown( f.conditions, ruled );
				} )
				.map( ( f ) => {
					nodes[ f.name ] = (
						<root.fields.Cell
							key={ f.name }
							width={ root.fields.widthOf( f.options ) }
						>
							{ fieldNode( f ) }
						</root.fields.Cell>
					);
					return nodes[ f.name ];
				} );
			function fieldNode( f ) {
				return (
					<Field
						key={ f.name }
						field={ f }
						values={ values }
						locked={ locked[ f.name ] }
						error={
							( error && error.field === f.name
								? error.help
								: null ) ||
							( missing.indexOf( f.name ) >= 0 &&
							root.fields.isBlank( values[ f.name ] )
								? root.fields.requiredMessage( null )
								: null )
						}
						focus={
							!! error ||
							( missing.length > 0 && missing[ 0 ] === f.name )
						}
						onChange={ change }
					/>
				);
			}
			const laid =
				group.sections &&
				group.sections.length &&
				root.fields.Sections ? (
					<root.fields.Sections
						sections={ group.sections }
						nodes={ nodes }
						values={ ruled }
						bare={ true }
						sideTabs={ true }
						reveal={ reveal }
					/>
				) : null;
			return (
				<Fragment key={ i }>
					{ group.title ? (
						<h2 className="title">{ group.title }</h2>
					) : null }
					{ laid || root.fields.inRows( fields ) }
				</Fragment>
			);
		} );
	}
	// common.js only binds the notices present at load.
	return (
		<>
			{ notice ? (
				<div
					ref={ noticeBox }
					tabIndex={ -1 }
					className={
						'notice is-dismissible notice-' + notice.status
					}
				>
					<p>{ notice.text }</p>
					<button
						type="button"
						className="notice-dismiss"
						onClick={ () => {
							setNotice( null );
							if ( saveButton.current ) {
								saveButton.current.focus();
							}
						} }
					>
						<span className="screen-reader-text">
							{ text(
								'optionsDismiss',
								__( 'Dismiss this notice.', 'easy-fields' )
							) }
						</span>
					</button>
				</div>
			) : null }
			<form onSubmit={ save } noValidate>
				{ body }
				{ null === values ? null : (
					<p className="submit">
						<input
							ref={ saveButton }
							type="submit"
							className="button button-primary"
							disabled={ busy }
							value={ text(
								'optionsSave',
								__( 'Save Changes', 'easy-fields' )
							) }
						/>
						{ /* Always there, so screen readers hear the note when it appears. */ }
						<span className="description" role="status">
							{ dirty
								? text(
										'optionsUnsaved',
										__(
											'You have unsaved changes.',
											'easy-fields'
										)
									)
								: '' }
						</span>
					</p>
				) }
			</form>
		</>
	);
}

if ( page && node && root.fields && root.fields.Control ) {
	connectEditorSettings();
	if ( createRoot ) {
		createRoot( node ).render( <Form /> );
	} else {
		render( <Form />, node );
	}
}
