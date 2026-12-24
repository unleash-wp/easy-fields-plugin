/**
 * The date field: core's DatePicker in a Dropdown. A day is stored as YYYY-MM-DD and shown in UTC, so no time zone moves it.
 */

import { Flex, Dropdown, Button, DatePicker } from '@wordpress/components';
import { getSettings, dateI18n } from '@wordpress/date';
import { applyFilters } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';
import ClearButton from './clear-button';

const fields = window.unleashwp && window.unleashwp.fields;

const DAY = /^\d{4}-\d{2}-\d{2}$/;

function real( value ) {
	if ( 'string' !== typeof value || ! DAY.test( value ) ) {
		return false;
	}
	const day = new Date( value + 'T00:00:00Z' );
	return (
		! isNaN( day.getTime() ) && day.toISOString().slice( 0, 10 ) === value
	);
}

function DateField( props ) {
	const id = props.field.id;
	const options = props.field.options || {};
	const stored = ( props.data || {} )[ id ];
	// A day stored in another form is shown in ours and stays as it is until a new pick.
	const value = applyFilters(
		'easyFields.storedValue',
		stored,
		'date_picker'
	);
	const valid = real( value );
	const clearable = 'string' === typeof stored && '' !== stored;
	const settings = getSettings() || {};
	const shown = valid
		? dateI18n(
				( settings.formats || {} ).date || 'F j, Y',
				value + 'T00:00:00Z',
				'UTC'
			)
		: '';
	const startOfWeek =
		'number' === typeof options.first_day
			? options.first_day
			: ( settings.l10n || {} ).startOfWeek || 0;

	function set( next ) {
		const change = {};
		change[ id ] = next;
		props.onChange( change );
	}

	return (
		<Flex justify="flex-start" gap={ 2 } wrap={ true }>
			<Dropdown
				popoverProps={ {
					placement: props.popoverPlacement || 'left-start',
				} }
				renderToggle={ ( toggle ) => {
					return (
						<Button
							variant="secondary"
							disabled={ !! props.disabled }
							aria-expanded={ toggle.isOpen }
							// The name holds the visible text, so a voice user can say what they see (WCAG 2.5.3).
							aria-label={
								props.field.label +
								': ' +
								( shown ||
									__( 'Choose a date', 'easy-fields' ) )
							}
							onClick={ toggle.onToggle }
							__next40pxDefaultSize={ true }
						>
							{ shown || __( 'Choose a date', 'easy-fields' ) }
						</Button>
					);
				} }
				renderContent={ () => {
					return (
						<DatePicker
							currentDate={ valid ? value + 'T00:00:00' : null }
							startOfWeek={ startOfWeek }
							onChange={ ( next ) => {
								const day = String( next || '' ).slice( 0, 10 );
								set( real( day ) ? day : '' );
							} }
						/>
					);
				} }
			/>
			{ clearable && ! props.disabled ? (
				<ClearButton label={ props.field.label } set={ set } />
			) : null }
		</Flex>
	);
}

if ( fields ) {
	fields.register( 'date_picker', DateField );
}
