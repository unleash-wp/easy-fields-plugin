/**
 * The media control of core's Cover block for the image field in the block sidebar. Copied from Gutenberg,
 * packages/block-library/src/utils/media-control.tsx (@wordpress/block-library 12.4.1, GPL-2.0-or-later), as
 * core keeps it private. Compare at each WordPress release; switch to the import once core makes it public.
 * Changes: our text domain, the field's name in the labels (toggleLabel, resetLabel), the icons drawn here.
 */
import {
	Button,
	DropZone,
	FlexBlock,
	Icon,
	Spinner,
	SVG,
	Path,
	__experimentalItemGroup as ItemGroup,
	__experimentalHStack as HStack,
	__experimentalTruncate as Truncate,
} from '@wordpress/components';
import { MediaReplaceFlow } from '@wordpress/block-editor';
import { focus } from '@wordpress/dom';
import { useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { useSelect } from '@wordpress/data';
import { getFilename } from '@wordpress/url';

// Gutenberg's line icons (@wordpress/icons 21.2.1), which a plugin cannot load as a script.
const line = ( ...paths ) => (
	<SVG
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		style={ { fill: 'none' } }
		stroke="currentColor"
		strokeWidth="1.5"
	>
		{ paths }
	</SVG>
);
export const fileIcon = line(
	<Path key="a" d="M14 4.75V7.75C14 8.44036 14.5596 9 15.25 9H18.25" />,
	<Path
		key="b"
		d="M5.75 18L5.75 6C5.75 5.30964 6.30964 4.75 7 4.75H14L18.25 9V18C18.25 18.6904 17.6904 19.25 17 19.25H7C6.30964 19.25 5.75 18.6904 5.75 18Z"
		strokeLinejoin="round"
	/>
);
const resetIcon = line( <Path key="a" d="M7 12H17" /> );

// Keyboard focus goes back to the control's toggle once its media is reset.
const focusToggleButton = ( containerRef ) => {
	window.requestAnimationFrame( () => {
		const [ toggleButton ] = containerRef.current
			? focus.tabbable.find( containerRef.current )
			: [];
		if ( toggleButton ) {
			toggleButton.focus();
		}
	} );
};

// The slot left of the label: core's empty tile without media, a thumbnail for an image, else the file icon.
function MediaControlIndicator( { url, mediaType } ) {
	if ( ! url || 'image' === mediaType ) {
		return (
			<span
				className="block-library-utils__media-control__inspector-image-indicator"
				style={ url ? { backgroundImage: `url(${ url })` } : undefined }
			/>
		);
	}
	return (
		<span className="block-library-utils__media-control__inspector-icon-indicator">
			<Icon icon={ fileIcon } />
		</span>
	);
}

export function MediaControlPreview( {
	url,
	mediaType = 'image',
	filename,
	itemGroupProps,
	className,
	label,
} ) {
	return (
		<ItemGroup role="presentation" { ...itemGroupProps } as="span">
			<HStack justify="flex-start">
				<MediaControlIndicator url={ url } mediaType={ mediaType } />
				<FlexBlock>
					<Truncate numberOfLines={ 1 } className={ className }>
						{ filename ?? label }
					</Truncate>
				</FlexBlock>
			</HStack>
		</ItemGroup>
	);
}

export function MediaControl( {
	mediaId,
	mediaUrl,
	mediaType,
	filename,
	allowedTypes,
	onSelect,
	onError,
	onReset,
	isUploading = false,
	emptyLabel,
	resetLabel,
	toggleLabel,
	useFeaturedImage,
	onToggleFeaturedImage,
	children,
} ) {
	const mediaUpload = useSelect(
		( select ) => select( 'core/block-editor' ).getSettings().mediaUpload,
		[]
	);
	const onFilesDrop = ( filesList ) => {
		if ( ! mediaUpload ) {
			return;
		}
		mediaUpload( {
			allowedTypes,
			filesList,
			onFileChange( [ media ] ) {
				onSelect( media );
			},
			onError,
			multiple: false,
		} );
	};
	const containerRef = useRef( null );

	return (
		<div
			ref={ containerRef }
			className="block-library-utils__media-control"
		>
			<MediaReplaceFlow
				className="block-library-utils__media-control__replace-flow"
				mediaId={ mediaId }
				mediaURL={ mediaUrl }
				allowedTypes={ allowedTypes }
				onSelect={ onSelect }
				onError={ onError }
				useFeaturedImage={ useFeaturedImage }
				onToggleFeaturedImage={ onToggleFeaturedImage }
				name={
					<MediaControlPreview
						url={ mediaUrl }
						mediaType={ mediaType }
						filename={ filename }
						className="block-library-utils__media-control__inspector-media-replace-title"
						label={
							mediaUrl
								? getFilename( filename ) || emptyLabel
								: emptyLabel
						}
					/>
				}
				renderToggle={ ( props ) => (
					<Button
						{ ...props }
						aria-label={ toggleLabel }
						__next40pxDefaultSize
					>
						{ isUploading ? <Spinner /> : props.children }
					</Button>
				) }
				onReset={ onReset }
			>
				{ children }
			</MediaReplaceFlow>
			{ mediaUrl && onReset && (
				<Button
					label={ resetLabel || __( 'Reset', 'easy-fields' ) }
					className="block-library-utils__media-control__reset"
					size="small"
					icon={ resetIcon }
					onClick={ () => {
						onReset();
						focusToggleButton( containerRef );
					} }
				/>
			) }
			<DropZone onFilesDrop={ onFilesDrop } />
		</div>
	);
}
