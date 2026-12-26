/**
 * The email, url and tel fields: core's TextControl with the input type that opens the right keyboard.
 * A value the server would refuse is not stored; the field says why once it is left.
 */

import { speak } from '@wordpress/a11y';
import { TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const fields = window.unleashwp && window.unleashwp.fields;
const linked = ( text ) =>
	fields && fields.linked ? fields.linked( text ) : text;

// The same rules as contact.php, so the editor and the server agree on what an address is.
const LABEL = '[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?';
const EMAIL = new RegExp(
	"^[A-Za-z0-9!#$%&'*+/=?^_`{|}~.-]+@" + LABEL + '(?:\\.' + LABEL + ')+$'
);
// The characters esc_url_raw() keeps; the rest would be cut by the server, so the editor refuses them.
const URL_START =
	/^(?:https?:\/\/|mailto:|tel:)[a-z0-9\-~+_.?#=!&;,/:%@$|*'()[\]\u0080-\uffff]+$/i;
// A bracket in the host is only an IPv6 address, as in contact.php.
const HOST = /^https?:\/\/([^/?#]*)/i;
const IPV6_HOST = /^(?:[^@[\]]*@)?\[[0-9a-f:.]+\](?::[0-9]*)?$/i;
const hostFits = ( text ) => {
	const host = HOST.exec( text );
	return ! host || ! /[[\]]/.test( host[ 1 ] ) || IPV6_HOST.test( host[ 1 ] );
};
const TEL = /^(?:\(?\+)?[0-9 ()/-]*[0-9][0-9 ()/-]*$/;

const KINDS = {
	email: {
		limit: 254,
		test: ( text ) => text.length >= 6 && EMAIL.test( text ),
		input: { type: 'email', autoComplete: 'email', inputMode: 'email' },
	},
	url: {
		limit: 2048,
		test: ( text ) => URL_START.test( text ) && hostFits( text ),
		input: { type: 'url', autoComplete: 'url', inputMode: 'url' },
	},
	tel: {
		limit: 40,
		test: ( text ) => TEL.test( text ),
		input: { type: 'tel', autoComplete: 'tel', inputMode: 'tel' },
	},
};

function reason( kind ) {
	if ( 'email' === kind ) {
		return __(
			'Enter an email address in the form name@example.com.',
			'easy-fields'
		);
	}
	if ( 'url' === kind ) {
		return __(
			'Enter a full address that starts with https://, http://, mailto: or tel:.',
			'easy-fields'
		);
	}
	return __(
		'Enter a phone number with digits and the characters + ( ) - / and spaces, a plus only at the start.',
		'easy-fields'
	);
}

function ContactField( kind, props ) {
	const { limit, test, input } = KINDS[ kind ];
	const id = props.field.id;
	const stored = ( props.data || {} )[ id ];
	const value = 'string' === typeof stored ? stored : '';
	const draft = useState( null );
	const left = useState( false );
	const fits = ( text ) => Array.from( text ).length <= limit && test( text );
	// A draft is what was typed while it could not be stored (or had spaces around it); it yields to a changed value.
	const typed = draft[ 0 ];
	const shown =
		null !== typed && ( typed.trim() === value || ! fits( typed.trim() ) )
			? typed
			: value;
	const bad = '' !== shown.trim() && ! fits( shown.trim() );
	// A stored value that does not fit says so at once; a text being typed waits until the field is left.
	const stale = null === typed && bad;
	const showError = bad && ( left[ 0 ] || stale );
	let help =
		'string' === typeof props.field.help ? props.field.help : undefined;
	if ( showError ) {
		help = reason( kind );
	}

	return (
		<TextControl
			{ ...( props.inputId
				? { id: props.inputId }
				: { label: props.field.label, hideLabelFromVision: true } ) }
			{ ...input }
			help={ linked( help ) }
			aria-invalid={ showError ? true : undefined }
			value={ shown }
			disabled={ !! props.disabled }
			onBlur={ () => {
				left[ 1 ]( true );
				if ( bad ) {
					speak( reason( kind ), 'assertive' );
				}
			} }
			onChange={ ( text ) => {
				const next = String( text ).trim();
				const change = {};
				left[ 1 ]( false );
				if ( '' !== next && ! fits( next ) ) {
					draft[ 1 ]( String( text ) );
					return;
				}
				draft[ 1 ]( next === text ? null : String( text ) );
				change[ id ] = next;
				props.onChange( change );
			} }
			__nextHasNoMarginBottom={ true }
			__next40pxDefaultSize={ true }
		/>
	);
}

if ( fields ) {
	for ( const kind of Object.keys( KINDS ) ) {
		const Field = ( props ) => ContactField( kind, props );
		Field.ownsHelp = true;
		fields.register( kind, Field );
	}
}
