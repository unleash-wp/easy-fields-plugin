/**
 * The textarea field: core's TextareaControl. A text longer than maxlength is cut before it is stored, since core's schema would drop it whole.
 */

import { TextareaControl } from '@wordpress/components';

const fields = window.unleashwp && window.unleashwp.fields;
const linked = ( text ) =>
	fields && fields.linked ? fields.linked( text ) : text;

function fit( text, max ) {
	if ( 'string' !== typeof text ) {
		return '';
	}
	return 'number' === typeof max && max > 0
		? Array.from( text ).slice( 0, max ).join( '' )
		: text;
}

function TextareaField( props ) {
	const id = props.field.id;
	const options = props.field.options || {};
	const max =
		'number' === typeof options.maxlength && options.maxlength > 0
			? options.maxlength
			: undefined;
	const value = ( props.data || {} )[ id ];

	return (
		<TextareaControl
			{ ...( props.inputId
				? { id: props.inputId }
				: { label: props.field.label, hideLabelFromVision: true } ) }
			help={
				'string' === typeof props.field.help
					? linked( props.field.help )
					: undefined
			}
			value={ 'string' === typeof value ? value : '' }
			placeholder={
				'string' === typeof options.placeholder
					? options.placeholder
					: undefined
			}
			rows={
				'number' === typeof options.rows && options.rows > 0
					? options.rows
					: undefined
			}
			maxLength={ max }
			disabled={ !! props.disabled }
			onChange={ ( text ) => {
				const change = {};
				change[ id ] = fit( text, max );
				props.onChange( change );
			} }
			__nextHasNoMarginBottom={ true }
		/>
	);
}

if ( fields ) {
	TextareaField.ownsHelp = true;
	fields.register( 'textarea', TextareaField );
}
