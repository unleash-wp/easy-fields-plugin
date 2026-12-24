/**
 * The oembed field: an address in core's TextControl, checked against core's oEmbed proxy.
 */

import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { Flex, TextControl, Spinner, Notice } from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import { useState, useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

const fields = window.unleashwp && window.unleashwp.fields;

const ADDRESS = /^https?:\/\/\S+$/i;

function OembedField( props ) {
	const id = props.field.id;
	const stored = ( props.data || {} )[ id ];
	const value = 'string' === typeof stored ? stored : '';
	const draft = useState( null );
	const found = useState( null );
	const asked = useState( value );
	const ask = useDebounce( asked[ 1 ], 500 );
	const typed = useRef( null );
	typed.current = draft[ 0 ];

	// A text that is no address is only a draft; closing or moving the row takes it away, so say so.
	useEffect( () => {
		return () => {
			if ( null !== typed.current ) {
				const text = sprintf(
					/* translators: %s: what was typed */
					__(
						'"%s" was not kept because it is not a full address.',
						'easy-fields'
					),
					typed.current
				);
				const notices =
					window.wp.data && window.wp.data.dispatch( 'core/notices' );
				// A snackbar speaks for itself; without the store the text is said here.
				if ( notices ) {
					notices.createNotice( 'warning', text, {
						type: 'snackbar',
					} );
				} else {
					speak( text );
				}
			}
		};
	}, [] );

	useEffect( () => {
		ask( value );
	}, [ value ] );

	useEffect( () => {
		const url = asked[ 0 ];
		let live = true;
		if ( '' === url ) {
			return;
		}
		apiFetch( {
			path: addQueryArgs( '/oembed/1.0/proxy', { url } ),
		} )
			.then( ( data ) => {
				if ( live ) {
					found[ 1 ]( {
						url,
						title: ( data && data.title ) || '',
						provider: ( data && data.provider_name ) || '',
					} );
				}
			} )
			.catch( ( error ) => {
				// Only core's "no provider" is a verdict. A missing route, a server or network error says nothing about the address.
				const none =
					error &&
					( 'oembed_invalid_url' === error.code ||
						( 'rest_no_route' !== error.code &&
							error.data &&
							404 === error.data.status ) );
				if ( live ) {
					found[ 1 ]( {
						url,
						none: !! none,
						unknown: ! none,
					} );
				}
			} );
		return () => {
			live = false;
		};
	}, [ asked[ 0 ] ] );

	const bad = null !== draft[ 0 ];
	const answer =
		'' !== value && ! bad && found[ 0 ] && value === found[ 0 ].url
			? found[ 0 ]
			: null;
	let help;
	if ( bad ) {
		help = __(
			'Enter a full address that starts with https:// or http://.',
			'easy-fields'
		);
	} else if ( answer && answer.title && answer.provider ) {
		help = answer.title + ' (' + answer.provider + ')';
	} else if ( answer && ! answer.none && ! answer.unknown ) {
		help =
			answer.title ||
			answer.provider ||
			__( 'The page shows this address embedded.', 'easy-fields' );
	}

	return (
		<Flex direction="column" gap={ 2 }>
			<TextControl
				label={ props.field.label }
				hideLabelFromVision={ true }
				type="url"
				help={ help }
				aria-invalid={ bad ? true : undefined }
				value={ bad ? draft[ 0 ] : value }
				disabled={ !! props.disabled }
				onChange={ ( text ) => {
					const next = String( text ).trim();
					const change = {};
					if ( '' !== next && ! ADDRESS.test( next ) ) {
						draft[ 1 ]( text );
						return;
					}
					draft[ 1 ]( null );
					change[ id ] = next;
					props.onChange( change );
				} }
				__nextHasNoMarginBottom={ true }
				__next40pxDefaultSize={ true }
			/>
			{ '' !== value && ! bad && ! answer ? (
				<Spinner className="unleashwp-oembed__spinner" />
			) : null }
			{ answer && answer.none ? (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'This address cannot be embedded. The page shows it as a link.',
						'easy-fields'
					) }
				</Notice>
			) : null }
		</Flex>
	);
}

if ( fields ) {
	fields.register( 'oembed', OembedField );
}
