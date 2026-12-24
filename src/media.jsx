/**
 * The image and file fields: core's media library (MediaUpload), a preview, Replace and Remove.
 * The stored value is the attachment ID, as core's image block stores one.
 */

import { MediaUpload, MediaUploadCheck } from '@wordpress/block-editor';
import {
	Spinner,
	DropZone,
	Button,
	Card,
	CardBody,
	ExternalLink,
	Flex,
	FlexBlock,
	FlexItem,
	Icon,
	Notice,
	TextControl,
	VisuallyHidden,
	__experimentalVStack as VStack,
	__experimentalHStack as HStack,
	__experimentalText as Text,
} from '@wordpress/components';
import { decodeEntities } from '@wordpress/html-entities';
import { useSelect, useDispatch } from '@wordpress/data';
import {
	useRef,
	useEffect,
	useLayoutEffect,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { MediaControl, MediaControlPreview, fileIcon } from './media-control';

const fields = window.unleashwp && window.unleashwp.fields;

// The file's type and size under its name, as the media library's details say them ("PDF, 120 KB").
function fileFacts( media ) {
	const type = ( ( media.mime_type || '' ).split( '/' )[ 1 ] || '' )
		.split( /[.+-]/ )
		.pop()
		.toUpperCase();
	const bytes = Number(
		( media.media_details && media.media_details.filesize ) || 0
	);
	let size = '';
	if ( bytes > 0 ) {
		const units = [ 'B', 'KB', 'MB', 'GB' ];
		const at = Math.min(
			units.length - 1,
			Math.floor( Math.log( bytes ) / Math.log( 1024 ) )
		);
		size =
			( at ? ( bytes / Math.pow( 1024, at ) ).toFixed( 1 ) : bytes ) +
			' ' +
			units[ at ];
	}
	return [ type, size ].filter( Boolean ).join( ', ' );
}

// The block sidebar is narrow: there the image field is core's Cover media control, elsewhere the featured image's look.
function useInSidebar( ref ) {
	// Null until the field is laid out and knows where it is.
	const [ inSidebar, setInSidebar ] = useState( null );
	useLayoutEffect( () => {
		setInSidebar(
			!! (
				ref.current &&
				ref.current.closest( '.block-editor-block-inspector' )
			)
		);
	}, [ ref ] );
	return true === inSidebar;
}

function idOf( value ) {
	return 'number' === typeof value &&
		value > 0 &&
		Math.floor( value ) === value
		? value
		: 0;
}

function mimeList( types ) {
	return (
		Array.isArray( types ) &&
		types.length > 0 &&
		types.every( ( type ) => {
			return (
				'string' === typeof type &&
				/^[a-z]+\/[a-z0-9.+-]+$/.test( type )
			);
		} )
	);
}

function brokenTypes( options ) {
	return (
		Object.prototype.hasOwnProperty.call( options, 'mime_types' ) &&
		! mimeList( options.mime_types )
	);
}

function allowedTypes( kind, options ) {
	if ( mimeList( options.mime_types ) ) {
		return options.mime_types;
	}
	return 'image' === kind ? [ 'image' ] : undefined;
}

function fileName( media ) {
	const url = ( media && media.source_url ) || '';
	return (
		url.split( '/' ).pop() ||
		( media && media.title && media.title.rendered ) ||
		''
	);
}

function previewUrl( media, options ) {
	const sizes = ( media.media_details && media.media_details.sizes ) || {};
	const size =
		sizes[
			'string' === typeof options.size && options.size
				? options.size
				: 'large'
		];

	return ( size && size.source_url ) || media.source_url;
}

function isImage( media ) {
	return (
		'image' === media.media_type || /^image\//.test( media.mime_type || '' )
	);
}

function AltText( { media } ) {
	const [ alt, setAlt ] = useState( '' );
	const [ failed, setFailed ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ saved, setSaved ] = useState( false );
	const { saveEntityRecord } = useDispatch( 'core' );
	const allowed = useSelect(
		( select ) =>
			select( 'core' ).canUser( 'update', {
				kind: 'postType',
				name: 'attachment',
				id: media.id,
			} ),
		[ media.id ]
	);

	function save() {
		setSaving( true );
		setFailed( false );
		saveEntityRecord(
			'postType',
			'attachment',
			{ id: media.id, alt_text: alt.trim() },
			{ throwOnError: true }
		)
			.then( () => setSaved( true ) )
			.catch( () => setFailed( true ) )
			.finally( () => setSaving( false ) );
	}

	// The preview's record may come from another context and stay stale, so the field says it itself.
	if ( saved ) {
		return (
			<Notice status="success" isDismissible={ false }>
				{ __( 'Alternative text saved.', 'easy-fields' ) }
			</Notice>
		);
	}

	const missing = (
		<Notice status="warning" isDismissible={ false }>
			{ __(
				'This image has no alternative text. Describe it for people who cannot see it.',
				'easy-fields'
			) }
		</Notice>
	);
	if ( false === allowed ) {
		return (
			<Flex direction="column" gap={ 2 } align="stretch">
				{ missing }
				<p>
					{ __(
						'Only someone who may edit this image can add its alternative text.',
						'easy-fields'
					) }
				</p>
			</Flex>
		);
	}
	if ( ! allowed ) {
		return missing;
	}

	return (
		<Flex direction="column" gap={ 2 } align="stretch">
			{ missing }
			<TextControl
				label={ __( 'Alternative text', 'easy-fields' ) }
				value={ alt }
				onChange={ setAlt }
				__next40pxDefaultSize={ true }
				__nextHasNoMarginBottom={ true }
			/>
			{ failed ? (
				<Notice status="error" isDismissible={ false }>
					{ __(
						'The alternative text could not be saved. Try again, or add it in the media library.',
						'easy-fields'
					) }
				</Notice>
			) : null }
			<FlexItem>
				<Button
					variant={ alt.trim() ? 'primary' : 'secondary' }
					isBusy={ saving }
					disabled={ saving || ! alt.trim() }
					accessibleWhenDisabled={ true }
					onClick={ save }
					__next40pxDefaultSize={ true }
				>
					{ __( 'Save alternative text', 'easy-fields' ) }
				</Button>
			</FlexItem>
		</Flex>
	);
}

function Picker( props ) {
	const { open, label, attachment, busy, blocked, onFilesDrop, pickerRef } =
		props;
	return (
		<div
			ref={ pickerRef }
			className={
				'media-edit__picker-button' +
				( attachment ? ' has-attachment' : '' )
			}
			role="button"
			tabIndex={ 0 }
			aria-label={ label }
			aria-disabled={ blocked }
			onClick={ () => {
				if ( ! blocked ) {
					open();
				}
			} }
			onKeyDown={ ( event ) => {
				if ( blocked ) {
					return;
				}
				if ( 'Enter' === event.key || ' ' === event.key ) {
					event.preventDefault();
					open();
				}
			} }
		>
			{ props.children }
			{ busy ? (
				<span className="media-edit__picker-button-spinner">
					<Spinner />
				</span>
			) : null }
			{ ! blocked && onFilesDrop ? (
				<DropZone onFilesDrop={ onFilesDrop } />
			) : null }
		</div>
	);
}

function mediaField( kind ) {
	return ( props ) => {
		const id = idOf( ( props.data || {} )[ props.field.id ] );
		const options = props.field.options || {};
		const named = ( text ) => fields.named( props.field.label, text );
		const button = useRef( null );
		const refocus = useRef( false );
		const where = useRef( null );
		const inSidebar = useInSidebar( where );
		// The post's featured image, offered in the sidebar's menu as core's Cover block offers it.
		const featured = useSelect( ( select ) => {
			const editor = select( 'core/editor' );
			const value =
				editor && editor.getEditedPostAttribute
					? editor.getEditedPostAttribute( 'featured_media' )
					: 0;
			return idOf( value );
		}, [] );
		const [ uploading, setUploading ] = useState( false );
		const [ uploadError, setUploadError ] = useState( '' );
		const [ broken, setBroken ] = useState( '' );
		const mediaUpload = useSelect(
			( select ) =>
				select( 'core/block-editor' ).getSettings().mediaUpload,
			[]
		);
		// undefined while core still fetches, null once a fetch failed (trashed, deleted, not allowed).
		const media = useSelect(
			( select ) => {
				if ( ! id ) {
					return null;
				}
				const store = select( 'core' );
				const record = store.getEntityRecord(
					'postType',
					'attachment',
					id,
					{
						context: 'view',
					}
				);
				return (
					record ||
					( store.hasFinishedResolution( 'getEntityRecord', [
						'postType',
						'attachment',
						id,
						{ context: 'view' },
					] )
						? null
						: undefined )
				);
			},
			[ id ]
		);

		useEffect( () => {
			if ( refocus.current && ! id ) {
				refocus.current = false;
				if ( button.current ) {
					button.current.focus();
				}
			}
		}, [ id ] );

		function set( next ) {
			setUploadError( '' );
			const change = {};
			change[ props.field.id ] = next;
			props.onChange( change );
		}

		const isImageField = 'image' === kind;
		function onDropFiles( filesList ) {
			setUploadError( '' );
			mediaUpload( {
				allowedTypes: allowedTypes( kind, options ),
				filesList,
				onFileChange( [ item ] ) {
					if ( ! item ) {
						return;
					}
					if ( /^blob:/.test( item.url || '' ) ) {
						setUploading( true );
						return;
					}
					if ( idOf( item.id ) ) {
						set( item.id );
					}
					setUploading( false );
				},
				onError( error ) {
					// core's uploader hands over a string, media-utils (the options page) an Error.
					const message =
						'string' === typeof error
							? error
							: error && error.message;
					setUploading( false );
					setUploadError(
						'string' === typeof message && message
							? message
							: __(
									'The image could not be uploaded.',
									'easy-fields'
								)
					);
				},
				multiple: false,
			} );
		}
		const unusable = id && media && isImageField && ! isImage( media );
		let preview = null;
		let note = null;
		const source =
			id && media && isImageField ? previewUrl( media, options ) : '';
		if ( ( id && null === media ) || ( source && source === broken ) ) {
			note = __( 'Not available', 'easy-fields' );
		} else if ( unusable ) {
			note = __( 'Not an image', 'easy-fields' );
		} else if ( id && media && ! isImageField ) {
			preview = <span>{ fileName( media ) }</span>;
		} else if ( uploading || ( id && undefined === media ) ) {
			preview = (
				<Spinner
					role="img"
					aria-label={ __( 'Loading', 'easy-fields' ) }
				/>
			);
		}
		const altPrompt =
			id &&
			media &&
			isImageField &&
			! unusable &&
			true === options.alt_required &&
			! ( media.alt_text || '' ).trim() &&
			! props.disabled ? (
				<div className="easy-fields-alt-text">
					<AltText media={ media } />
				</div>
			) : null;

		function remove() {
			// Core's media control moves the focus itself in the sidebar.
			refocus.current = ! inSidebar;
			set( undefined );
		}

		const replaceText = __( 'Replace', 'easy-fields' );
		const removeText = __( 'Remove', 'easy-fields' );
		// Every remove and clear button of a field: core's secondary destructive one, in core's default size.
		const removeButton =
			id && ! props.disabled ? (
				<Button
					variant="secondary"
					isDestructive={ true }
					aria-label={ named( removeText ) }
					onClick={ remove }
					__next40pxDefaultSize={ true }
				>
					{ removeText }
				</Button>
			) : null;

		if ( brokenTypes( options ) ) {
			return (
				<Flex direction="column" gap={ 2 } align="flex-start">
					<p>
						{ __(
							"This field's file types are not set up correctly.",
							'easy-fields'
						) }
					</p>
					{ removeButton }
				</Flex>
			);
		}

		const choose =
			'image' === kind
				? __( 'Choose image', 'easy-fields' )
				: __( 'Choose file', 'easy-fields' );
		const uploadNotice = uploadError ? (
			<Notice status="error" onRemove={ () => setUploadError( '' ) }>
				{ uploadError }
			</Notice>
		) : null;
		const noteNotice = note ? (
			<Notice status="warning" isDismissible={ false }>
				{ note }
			</Notice>
		) : null;
		function picked( item ) {
			if ( ! item ) {
				return;
			}
			// An upload hands over its local copy first, then the attachment.
			if ( /^blob:/.test( item.url || '' ) ) {
				setUploading( true );
				return;
			}
			setUploading( false );
			if ( idOf( item.id ) ) {
				set( item.id );
			}
		}
		function failed( error ) {
			const message =
				'string' === typeof error ? error : error && error.message;
			setUploading( false );
			setUploadError(
				'string' === typeof message && message
					? message
					: __( 'The image could not be uploaded.', 'easy-fields' )
			);
		}

		if ( isImageField && inSidebar ) {
			const url = id && media && ! unusable && ! note ? source : '';
			const filename = url ? fileName( media ) : undefined;
			// A stored ID without a picture (loading, gone, no image) says so instead of reading as empty.
			let empty = choose;
			if ( id ) {
				empty = note || __( 'Loading', 'easy-fields' );
			}
			return (
				<div ref={ where }>
					<VStack spacing={ 2 }>
						{ props.disabled ? (
							<MediaControlPreview
								url={ url }
								filename={ filename }
								label={ empty }
							/>
						) : (
							<MediaControl
								mediaId={ id || undefined }
								mediaUrl={ url || undefined }
								mediaType="image"
								filename={ filename }
								allowedTypes={ allowedTypes( kind, options ) }
								onSelect={ picked }
								onError={ failed }
								onReset={ id ? remove : undefined }
								isUploading={ uploading }
								emptyLabel={ empty }
								resetLabel={ named(
									__( 'Reset', 'easy-fields' )
								) }
								toggleLabel={ named( filename || empty ) }
								useFeaturedImage={
									featured > 0 && featured === id
								}
								onToggleFeaturedImage={
									featured
										? () =>
												set(
													featured === id
														? undefined
														: featured
												)
										: undefined
								}
							/>
						) }
						{ noteNotice }
						{ id && ! url && media !== undefined ? (
							<HStack justify="flex-start">
								{ removeButton }
							</HStack>
						) : null }
						{ uploadNotice }
						{ altPrompt }
					</VStack>
				</div>
			);
		}

		return (
			<div ref={ where }>
				<MediaUploadCheck
					fallback={
						<p>
							{ __(
								'You cannot choose files here.',
								'easy-fields'
							) }
						</p>
					}
				>
					<MediaUpload
						allowedTypes={ allowedTypes( kind, options ) }
						value={ id || undefined }
						onSelect={ ( item ) => {
							set(
								item && idOf( item.id ) ? item.id : undefined
							);
						} }
						render={ ( upload ) => {
							// The picture is the focus target of an image field; a file's button is its own.
							const chooseButton = ( ref ) => (
								<Button
									ref={ ref }
									variant="secondary"
									disabled={ !! props.disabled }
									accessibleWhenDisabled={ true }
									aria-label={ named(
										id ? replaceText : choose
									) }
									onClick={ upload.open }
									__next40pxDefaultSize={ true }
								>
									{ id ? replaceText : choose }
								</Button>
							);
							if ( ! isImageField ) {
								const file = id && media && ! note;
								return (
									<VStack spacing={ 2 }>
										{ noteNotice }
										{ file ? (
											<Card size="small">
												<CardBody>
													<HStack
														justify="flex-start"
														alignment="top"
													>
														<Icon
															icon={ fileIcon }
														/>
														<FlexBlock>
															<VStack
																spacing={ 1 }
															>
																<ExternalLink
																	href={
																		media.source_url
																	}
																>
																	{ fileName(
																		media
																	) }
																</ExternalLink>
																{ fileFacts(
																	media
																) ? (
																	<Text variant="muted">
																		{ fileFacts(
																			media
																		) }
																	</Text>
																) : null }
															</VStack>
														</FlexBlock>
													</HStack>
												</CardBody>
											</Card>
										) : (
											preview
										) }
										<HStack
											spacing={ 2 }
											justify="flex-start"
											wrap
										>
											{ chooseButton( button ) }
											{ removeButton }
										</HStack>
									</VStack>
								);
							}
							const showsPicture =
								id && media && ! unusable && ! note;
							const blocked =
								!! props.disabled ||
								uploading ||
								!! ( id && undefined === media );
							const drop =
								mediaUpload && ! props.disabled
									? onDropFiles
									: undefined;
							const title =
								media && media.title && media.title.rendered
									? decodeEntities( media.title.rendered )
									: '';
							return (
								<fieldset className="media-edit">
									<VisuallyHidden as="legend">
										{ props.field.label }
									</VisuallyHidden>
									<div
										className={
											'media-edit__expanded is-single' +
											( showsPicture ? '' : ' is-empty' )
										}
									>
										{ noteNotice }
										{ id && ! note ? (
											<div
												className={
													'media-edit__expanded-item' +
													( showsPicture
														? ' has-preview-image'
														: '' )
												}
											>
												<Picker
													open={ upload.open }
													pickerRef={ button }
													label={ named(
														title
															? sprintf(
																	/* translators: %s: The title of the media item. */
																	__(
																		'Replace %s',
																		'easy-fields'
																	),
																	title
																)
															: replaceText
													) }
													attachment={ true }
													busy={ uploading }
													blocked={ blocked }
													onFilesDrop={ drop }
												>
													<div className="media-edit__expanded-preview">
														<VStack
															spacing={ 0 }
															alignment="center"
															justify="center"
															className="media-edit__expanded-preview-stack"
														>
															{ showsPicture ? (
																<img
																	className="media-edit__thumbnail"
																	alt={
																		media.alt_text ||
																		''
																	}
																	src={
																		source
																	}
																	onError={ () =>
																		setBroken(
																			source
																		)
																	}
																/>
															) : (
																<Spinner
																	role="img"
																	aria-label={ __(
																		'Loading',
																		'easy-fields'
																	) }
																/>
															) }
														</VStack>
													</div>
												</Picker>
											</div>
										) : (
											<Picker
												open={ upload.open }
												label={ named( choose ) }
												pickerRef={ button }
												busy={ uploading }
												blocked={ blocked }
												onFilesDrop={ drop }
											>
												<span className="media-edit__placeholder">
													{ choose }
												</span>
											</Picker>
										) }
									</div>
									{ id && ! blocked ? (
										<HStack
											className="media-edit__actions"
											spacing={ 2 }
											justify="flex-start"
											wrap
										>
											{ note
												? null
												: chooseButton( undefined ) }
											{ removeButton }
										</HStack>
									) : null }
									{ uploadNotice }
									{ altPrompt }
								</fieldset>
							);
						} }
					/>
				</MediaUploadCheck>
			</div>
		);
	};
}

if ( fields && MediaUpload && MediaUploadCheck ) {
	fields.register( 'image', mediaField( 'image' ) );
	fields.register( 'file', mediaField( 'file' ) );
}
