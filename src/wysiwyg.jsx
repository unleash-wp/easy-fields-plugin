/**
 * The wysiwyg field: core's classic editor (TinyMCE) and "Edit HTML" in a modal. It stores what the classic editor saves: no <p>, paragraphs as blank lines.
 * Without TinyMCE on the screen, only the TextareaControl.
 */

import {
	TextareaControl,
	BaseControl,
	Flex,
	Button,
	Modal,
	SandBox,
	VisuallyHidden,
} from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useRef, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const fields = window.unleashwp && window.unleashwp.fields;

function classic() {
	const old = window.wp.oldEditor;
	return old &&
		'function' === typeof old.initialize &&
		'function' === typeof old.getContent &&
		window.tinymce
		? old
		: null;
}

const BASIC_BUTTONS =
	'bold,italic,underline,strikethrough,blockquote,bullist,numlist,alignleft,aligncenter,alignright,undo,redo,link,unlink';

// A second layer under the sandboxed frame: scripts, frames, on* attributes and script addresses dropped.
function previewHtml( html ) {
	if ( ! window.DOMParser ) {
		return '';
	}
	const doc = new window.DOMParser().parseFromString( html, 'text/html' );
	doc.querySelectorAll(
		'script, noscript, iframe, object, embed, animate, set'
	).forEach( ( n ) => n.remove() );
	doc.querySelectorAll( '*' ).forEach( ( n ) => {
		Array.from( n.attributes ).forEach( ( a ) => {
			const name = a.name.toLowerCase();
			const url = a.value.replace( /[\u0000-\u0020]/g, '' );
			if (
				name.startsWith( 'on' ) ||
				'srcdoc' === name ||
				/^(javascript|vbscript|data:text\/html)/i.test( url )
			) {
				n.removeAttribute( a.name );
			}
		} );
	} );
	return doc.head.innerHTML + doc.body.innerHTML;
}

const FRAME_CSS =
	'body{margin:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}';
const FRAME_STYLE = '<style>' + FRAME_CSS + '</style>';

// Core's SandBox runs scripts in the editor's own origin, so a user without unfiltered_html gets sandbox="" instead.
function Preview( props ) {
	const data = window.unleashwp && window.unleashwp.wysiwyg;
	const free = data && true === data.unfiltered;
	return (
		<div className="unleashwp-wysiwyg-html__preview">
			{ free ? (
				<SandBox
					html={ props.html }
					title={ props.title }
					styles={ [ FRAME_CSS ] }
				/>
			) : (
				<iframe
					className="unleashwp-wysiwyg-html__frame"
					sandbox=""
					title={ props.title }
					srcDoc={ FRAME_STYLE + previewHtml( props.html ) }
				/>
			) }
		</div>
	);
}

function optionsOf( field ) {
	const options = ( field && field.options ) || {};
	return {
		tabs: [ 'visual', 'text' ].includes( options.tabs )
			? options.tabs
			: 'all',
		toolbar: options.toolbar,
		media: false !== options.media_upload,
	};
}

function toolbarSettings( toolbar ) {
	let buttons = '';
	if ( 'basic' === toolbar ) {
		buttons = BASIC_BUTTONS;
	} else if ( Array.isArray( toolbar ) ) {
		// A name with a comma or space would smuggle a second button in.
		buttons = toolbar
			.filter(
				( n ) => 'string' === typeof n && /^[a-z0-9_]+$/.test( n )
			)
			.join( ',' );
	}
	return buttons ? { toolbar1: buttons, toolbar2: '' } : {};
}

const READ = [
	'change',
	'input',
	'keyup',
	'undo',
	'redo',
	'blur',
	'ExecCommand',
	'paste',
	'cut',
	'drop',
	'ObjectResized',
	'compositionend',
	'SetContent',
];
const TOUCH = [
	'keydown',
	'input',
	'paste',
	'cut',
	'drop',
	'undo',
	'redo',
	'ExecCommand',
	'ObjectResized',
	'compositionend',
	'SetContent',
];
// Core's own housekeeping commands change no content.
const QUIET = /^(mceFocus|mceRepaint|mceAutoResize|mceResize|mceCleanup)$/;
const KEYS = [ 'Backspace', 'Delete', 'Enter', 'Tab' ];

// Does this event come from a person changing the content? An event that does not say counts as one.
function touches( name, event ) {
	if ( ! event ) {
		return true;
	}
	if ( 'ExecCommand' === name ) {
		return ! QUIET.test( String( event.command || '' ) );
	}
	if ( 'SetContent' === name ) {
		return ! event.initial;
	}
	if ( 'keydown' !== name ) {
		return true;
	}
	const key = event.key;
	if ( 'string' !== typeof key ) {
		return true;
	}
	if ( event.ctrlKey || event.metaKey ) {
		return /^[vxzy]$/i.test( key ) || KEYS.slice( 0, 2 ).includes( key );
	}
	return 1 === key.length || KEYS.includes( key );
}

// Core's save shortcut never reaches the block editor from inside the editor's frame.
function isSave( event ) {
	return (
		!! event &&
		( event.ctrlKey || event.metaKey ) &&
		! event.altKey &&
		! event.shiftKey &&
		's' === String( event.key ).toLowerCase()
	);
}

function Classic( props ) {
	const old = classic();
	const id = useInstanceId( Classic, 'easy-fields-wysiwyg' );
	const value = props.value;
	const last = useRef( value );
	// Whether the user did anything since the editor last took a value: only then is its content theirs to write.
	// The editor rewrites a value it is given (and fires change by itself, late), which is no input.
	const touched = useRef( false );
	// True while our own setContent runs: the events it fires are not input.
	const ours = useRef( false );
	const write = useRef( props.onChange );
	write.current = props.onChange;

	useEffect( () => {
		// TinyMCE lives in the editor's window only, so in the canvas frame a modal opens, as core's Classic block.
		const doc = window.document;
		if ( doc && ! doc.getElementById( id ) && props.onFramed ) {
			props.onFramed();
			return undefined;
		}
		old.initialize( id, {
			tinymce: {
				wpautop: true,
				readonly: props.disabled ? 1 : 0,
				wp_autoresize_on: true,
				autoresize_min_height: 96,
				statusbar: false,
				...toolbarSettings( props.toolbar ),
			},
			quicktags: false,
			mediaButtons: props.media && !! window.wp.media,
		} );
		const listeners = [];
		function read() {
			const next = old.getContent( id );
			if (
				! (
					touched.current ||
					( editor &&
						'function' === typeof editor.isDirty &&
						editor.isDirty() )
				) ||
				! editor ||
				! editor.initialized ||
				'string' !== typeof next ||
				next === last.current
			) {
				return;
			}
			last.current = next;
			write.current( next );
		}
		const editor = window.tinymce.get( id );
		// Hand the shortcut to the block editor in the main window, as if it had been pressed there.
		function forward( event ) {
			const frame = editor.iframeElement;
			if ( ! frame || 'function' !== typeof frame.dispatchEvent ) {
				return;
			}
			read();
			if ( 'function' === typeof event.preventDefault ) {
				event.preventDefault();
			}
			frame.dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: event.key,
					code: 'KeyS',
					keyCode: 83,
					which: 83,
					ctrlKey: !! event.ctrlKey,
					metaKey: !! event.metaKey,
					bubbles: true,
					cancelable: true,
				} )
			);
		}
		if ( editor ) {
			// Anything a person does to the content counts; when in doubt, it counts.
			const calm = () => {
				// A screen reader reads the frame's title when the text takes the focus; core's names no field.
				const frame = editor.iframeElement;
				if ( frame && props.label ) {
					frame.title = props.label + '. ' + ( frame.title || '' );
				}
				if ( 'function' === typeof editor.setDirty ) {
					editor.setDirty( false );
				}
			};
			if ( editor.initialized ) {
				calm();
			} else {
				editor.on( 'init', calm );
			}
			[ ...new Set( [ ...TOUCH, ...READ ] ) ].forEach( ( name ) => {
				const listener = ( event ) => {
					if ( ours.current ) {
						return;
					}
					if ( 'keydown' === name && isSave( event ) ) {
						forward( event );
					}
					if ( TOUCH.includes( name ) && touches( name, event ) ) {
						touched.current = true;
					}
					if ( READ.includes( name ) ) {
						read();
					}
				};
				listeners.push( [ name, listener ] );
				editor.on( name, listener );
			} );
		}
		if ( props.flush ) {
			props.flush.current = read;
		}
		return () => {
			// Core's remove fires a change once its textarea is gone, which would write nothing: report what is typed first, then stop listening.
			read();
			if ( editor && 'function' === typeof editor.off ) {
				listeners.forEach( ( [ name, listener ] ) =>
					editor.off( name, listener )
				);
			}
			old.remove( id );
		};
	}, [ id ] );

	useEffect( () => {
		if ( value === last.current ) {
			return;
		}
		last.current = value;
		const editor = window.tinymce.get( id );
		if ( editor ) {
			ours.current = true;
			try {
				editor.setContent(
					'function' === typeof old.autop ? old.autop( value ) : value
				);
			} finally {
				ours.current = false;
			}
			if ( 'function' === typeof editor.setDirty ) {
				editor.setDirty( false );
			}
			// The value is the editor's now; whatever it fires about that is not the user's.
			touched.current = false;
		}
	}, [ value ] );

	useEffect( () => {
		const editor = window.tinymce.get( id );
		if ( editor && 'function' === typeof editor.setMode ) {
			editor.setMode( props.disabled ? 'readonly' : 'design' );
		}
	}, [ props.disabled ] );

	// The editor builds its own media button only with Quicktags, which are off. The server says whether the library is there, since its script may load after this one.
	const root = window.unleashwp || {};
	const addMedia = props.media && true === root.mediaLibrary && (
		<Button
			className="unleashwp-wysiwyg__media"
			variant="secondary"
			size="compact"
			icon={
				<span
					className="dashicons dashicons-admin-media"
					aria-hidden="true"
				/>
			}
			disabled={ !! props.disabled }
			accessibleWhenDisabled={ true }
			onClick={ () => {
				const media = window.wp.media;
				if ( media && media.editor ) {
					media.editor.open( id );
				}
			} }
		>
			{ __( 'Add Media', 'easy-fields' ) }
		</Button>
	);
	return (
		<>
			{ addMedia }
			<textarea
				id={ id }
				className="wp-editor-area"
				aria-label={ props.label }
				defaultValue={ value }
				readOnly={ !! props.disabled }
				rows={ 4 }
			/>
		</>
	);
}

function HtmlModal( props ) {
	const [ draft, setDraft ] = useState( props.value );
	return (
		<Modal
			title={ __( 'Edit HTML', 'easy-fields' ) }
			className="unleashwp-fields-modal unleashwp-wysiwyg-modal"
			size="large"
			focusOnMount="firstContentElement"
			onRequestClose={ props.onClose }
		>
			<fields.ModalBody
				footer={
					<Flex justify="flex-end">
						<Button
							variant="tertiary"
							__next40pxDefaultSize={ true }
							onClick={ props.onClose }
						>
							{ __( 'Cancel', 'easy-fields' ) }
						</Button>
						<Button
							variant="primary"
							__next40pxDefaultSize={ true }
							onClick={ () => {
								// Unchanged code is no edit: writing it again would only mark the post changed.
								if ( draft !== props.value ) {
									props.onUpdate( draft );
								}
								props.onClose();
							} }
						>
							{ __( 'Update', 'easy-fields' ) }
						</Button>
					</Flex>
				}
			>
				<div className="unleashwp-wysiwyg-html">
					<div className="unleashwp-wysiwyg-html__code">
						<TextareaControl
							label={ props.label }
							hideLabelFromVision={ true }
							value={ draft }
							rows={ 12 }
							onChange={ setDraft }
							__nextHasNoMarginBottom={ true }
						/>
					</div>
					<Preview html={ draft } title={ props.label } />
				</div>
			</fields.ModalBody>
		</Modal>
	);
}

function WysiwygField( props ) {
	const id = props.field.id;
	const choice = optionsOf( props.field );
	const stored = ( props.data || {} )[ id ];
	const value = 'string' === typeof stored ? stored : '';
	const set = ( next ) => {
		const change = {};
		change[ id ] = next;
		props.onChange( change );
	};
	const html = useState( false );
	const framed = useState( false );
	const visual = useState( false );
	const flush = useRef( null );
	const area = (
		<TextareaControl
			label={ props.field.label }
			hideLabelFromVision={ true }
			value={ value }
			rows={ 4 }
			disabled={ !! props.disabled }
			onChange={ set }
			__nextHasNoMarginBottom={ true }
		/>
	);

	const label = props.hideLabel ? (
		<VisuallyHidden>{ props.field.label }</VisuallyHidden>
	) : (
		<BaseControl.VisualLabel>{ props.field.label }</BaseControl.VisualLabel>
	);
	if ( 'text' === choice.tabs || ! classic() ) {
		return (
			<div className="unleashwp-wysiwyg">
				{ label }
				{ area }
			</div>
		);
	}
	const edit = (
		<Button
			className="unleashwp-wysiwyg__mode"
			variant="tertiary"
			size="small"
			disabled={ !! props.disabled }
			accessibleWhenDisabled={ true }
			onClick={ () => {
				if ( flush.current ) {
					flush.current();
				}
				html[ 1 ]( true );
			} }
		>
			{ __( 'Edit HTML', 'easy-fields' ) }
		</Button>
	);
	if ( framed[ 0 ] ) {
		const close = () => {
			if ( flush.current ) {
				flush.current();
			}
			visual[ 1 ]( false );
		};
		return (
			<Flex
				className="unleashwp-wysiwyg"
				direction="column"
				gap={ 2 }
				align="stretch"
			>
				<Flex className="unleashwp-wysiwyg__head" align="center">
					{ label }
					<Button
						className="unleashwp-wysiwyg__mode"
						variant="tertiary"
						size="small"
						disabled={ !! props.disabled }
						accessibleWhenDisabled={ true }
						onClick={ () => visual[ 1 ]( true ) }
					>
						{ __( 'Edit visually', 'easy-fields' ) }
					</Button>
				</Flex>
				{ 'visual' === choice.tabs ? (
					<Preview html={ value } title={ props.field.label } />
				) : (
					area
				) }
				{ visual[ 0 ] && (
					<Modal
						title={ props.field.label }
						className="unleashwp-fields-modal"
						size="large"
						onRequestClose={ close }
					>
						<fields.ModalBody
							footer={
								<Flex justify="flex-end">
									<Button
										variant="primary"
										__next40pxDefaultSize={ true }
										onClick={ close }
									>
										{ __( 'Done', 'easy-fields' ) }
									</Button>
								</Flex>
							}
						>
							<Classic
								value={ value }
								label={ props.field.label }
								disabled={ !! props.disabled }
								toolbar={ choice.toolbar }
								media={ choice.media }
								onChange={ set }
								flush={ flush }
							/>
						</fields.ModalBody>
					</Modal>
				) }
			</Flex>
		);
	}
	return (
		<Flex
			className="unleashwp-wysiwyg"
			direction="column"
			gap={ 2 }
			align="stretch"
		>
			<Flex className="unleashwp-wysiwyg__head" align="center">
				{ label }
				{ 'all' === choice.tabs && edit }
			</Flex>
			<Classic
				value={ value }
				label={ props.field.label }
				disabled={ !! props.disabled }
				toolbar={ choice.toolbar }
				media={ choice.media }
				onChange={ set }
				flush={ flush }
				onFramed={ () => framed[ 1 ]( true ) }
			/>
			{ html[ 0 ] && (
				<HtmlModal
					value={ value }
					label={ props.field.label }
					onUpdate={ set }
					onClose={ () => html[ 1 ]( false ) }
				/>
			) }
		</Flex>
	);
}

if ( fields ) {
	fields.register( 'wysiwyg', WysiwygField );
}
