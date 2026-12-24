/**
 * The link field: core's LinkControl, as the Button block draws it.
 * A string attribute stores the URL, an object attribute url, title and opensInNewTab.
 */

import { LinkControl } from '@wordpress/block-editor';
import {
	Button,
	Flex,
	FlexBlock,
	Icon,
	Notice,
	Path,
	Popover,
	SVG,
	__experimentalTruncate as Truncate,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useEffect, useRef, useState } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';
import { __, sprintf } from '@wordpress/i18n';
import { filterURLForDisplay, safeDecodeURI } from '@wordpress/url';

const fields = window.unleashwp && window.unleashwp.fields;
const Stack = VStack || 'div';
const Line = Truncate || 'div';

// Gutenberg's line icons (@wordpress/icons), which a plugin cannot load as a script.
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
const pencil = line(
	<Path key="a" d="M5 19.25H12" />,
	<Path
		key="b"
		d="M10 15L7.5 15.5L8 13L16 5L18 7L10 15Z"
		fill="currentColor"
	/>
);
const linkOff = line(
	<Path
		key="a"
		d="M9.5 12H12.5M10 7.75H8.25C5.90279 7.75 4 9.65279 4 12C4 14.3472 5.90279 16.25 8.25 16.25H10.2333M14 16.25H15.75C18.0972 16.25 20 14.3472 20 12C20 9.65279 18.0972 7.75 15.75 7.75H14.7667M8.5 19.5L16.5 4.5"
		strokeLinejoin="round"
	/>
);

// The browser drops outer spaces and controls and every tab or line break, so "java\tscript:" is checked as it would run.
function linkable( url ) {
	const clean = url
		.replace( /^[\u0000-\u0020]+|[\u0000-\u0020]+$/g, '' )
		.replace( /[\t\n\r]/g, '' );
	const scheme = /^([a-z][a-z0-9+.-]*):/i.exec( clean );
	return ! scheme || /^(?:https?|mailto|tel)$/i.test( scheme[ 1 ] );
}

// A chosen link is one row that opens it, in the classes of core's LinkPicker, which core keeps private.
function LinkButton( { value, hasText, onChange, onRemove, name } ) {
	const [ open, setOpen ] = useState( false );
	const box = useRef( null );
	const refocus = useRef( false );
	const about = useInstanceId( LinkButton, 'easy-fields-link' );
	const set = !! value && !! value.url;
	const address =
		set &&
		( filterURLForDisplay( safeDecodeURI( value.url ) ) || value.url );
	const shown = set && ( value.title || address );
	useEffect( () => {
		if ( refocus.current && ! open && box.current ) {
			refocus.current = false;
			const main = box.current.querySelector( 'button' );
			if ( main ) {
				main.focus();
			}
		}
	} );
	const close = () => {
		refocus.current = true;
		setOpen( false );
	};
	const remove = () => {
		close();
		onRemove();
	};
	return (
		<div ref={ box }>
			{ set ? (
				<Flex gap={ 1 }>
					<FlexBlock>
						<Button
							className="link-preview-button"
							aria-label={ fields.named(
								name,
								`${ shown }: ${ __( 'Edit link', 'easy-fields' ) }`
							) }
							aria-describedby={ about }
							aria-expanded={ open }
							onClick={ () => setOpen( ! open ) }
						>
							<Flex>
								<FlexBlock
									id={ about }
									className="link-preview-button__details"
								>
									<Line
										className="link-preview-button__title"
										style={ { marginTop: 0 } }
										numberOfLines={ 1 }
										title={ value.title || value.url }
									>
										{ shown }
									</Line>
									{ value.title && (
										<Line
											className="link-preview-button__hint"
											numberOfLines={ 1 }
											title={ value.url }
										>
											{ address }
										</Line>
									) }
								</FlexBlock>
								<Icon
									icon={ pencil }
									className="link-preview-button__icon"
								/>
							</Flex>
						</Button>
					</FlexBlock>
					<Button
						icon={ linkOff }
						label={ fields.named(
							name,
							__( 'Remove link', 'easy-fields' )
						) }
						__next40pxDefaultSize={ true }
						onClick={ remove }
					/>
				</Flex>
			) : (
				<Button
					variant="secondary"
					__next40pxDefaultSize={ true }
					aria-label={ fields.named(
						name,
						__( 'Add link', 'easy-fields' )
					) }
					onClick={ () => setOpen( ! open ) }
				>
					{ __( 'Add link', 'easy-fields' ) }
				</Button>
			) }
			{ open && (
				<Popover
					placement="bottom"
					// Enter without a change leaves core's form for its preview and calls nothing.
					onKeyUp={ ( event ) => {
						if (
							set &&
							'Enter' === event.key &&
							! event.currentTarget.querySelector( 'input' )
						) {
							close();
						}
					} }
					onClose={ close }
					onFocusOutside={ ( event ) => {
						const to = event && event.relatedTarget;
						if ( ! (
							to &&
							box.current &&
							box.current.contains( to )
						) ) {
							setOpen( false );
						}
					} }
					focusOnMount="firstElement"
					shift
				>
					<LinkControl
						value={ set ? value : null }
						onChange={ ( next ) => {
							onChange( next );
							close();
						} }
						onCancel={ close }
						// The row shows the link already, so the click goes straight to changing it.
						forceIsEditingLink={ true }
						settings={ hasText ? undefined : [] }
						hasTextControl={ hasText }
					/>
				</Popover>
			) }
		</div>
	);
}

function LinkField( props ) {
	const id = props.field.id;
	const stored = applyFilters(
		'easyFields.storedValue',
		( props.data || {} )[ id ],
		'link'
	);
	const rich =
		'object' === props.attributeType ||
		( !! stored &&
			'object' === typeof stored &&
			! Array.isArray( stored ) );
	// A string kept from before the attribute became an object still shows, so the next edit keeps it.
	const value =
		stored && 'object' === typeof stored && ! Array.isArray( stored )
			? stored
			: { url: 'string' === typeof stored ? stored : '' };

	// Only the keys the field keeps: LinkControl also hands over id, kind and type of a picked post.
	function save( next ) {
		const change = {};
		const url = next && 'string' === typeof next.url ? next.url : '';
		if ( ! rich ) {
			change[ id ] = url;
		} else {
			change[ id ] =
				'' === url
					? undefined
					: {
							url,
							title: [ next.title, value.title, '' ].find(
								( title ) => 'string' === typeof title
							),
							opensInNewTab:
								'boolean' === typeof next.opensInNewTab
									? next.opensInNewTab
									: true === value.opensInNewTab,
						};
		}
		props.onChange( change );
	}

	if ( props.disabled ) {
		return <div data-uwpf-link={ id }>{ value.url || '' }</div>;
	}

	const refused =
		'string' === typeof value.url &&
		!! value.url &&
		! linkable( value.url );

	const shown = value.url && ! refused ? value : null;
	const control =
		'button' === ( props.field.options || {} ).appearance ? (
			<LinkButton
				name={ props.field.label }
				value={ shown }
				hasText={ rich }
				onChange={ save }
				onRemove={ () => {
					save( null );
				} }
			/>
		) : (
			<LinkControl
				value={ shown }
				onChange={ save }
				onRemove={ () => {
					save( null );
				} }
				settings={ rich ? undefined : [] }
				hasTextControl={ rich }
			/>
		);

	return (
		<Stack { ...( VStack ? { spacing: 2 } : {} ) } data-uwpf-link={ id }>
			{ refused && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: the saved address, shown as text */
						__(
							'The saved link %s is not a valid address, so it is not linked. Enter a new link.',
							'easy-fields'
						),
						value.url
					) }
				</Notice>
			) }
			{ control }
		</Stack>
	);
}

if ( fields && LinkControl ) {
	fields.register( 'link', LinkField );
}
