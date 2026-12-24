/**
 * The date and time fields: core's DateTimePicker and TimePicker in a Dropdown.
 * Values are on the site's clock and shown in UTC, so no zone moves them.
 */

import {
	TimePicker,
	DropdownContentWrapper,
	__experimentalDropdownContentWrapper,
	Flex,
	Dropdown,
	Button,
	DateTimePicker,
} from '@wordpress/components';
import { getSettings, dateI18n } from '@wordpress/date';
import { __ } from '@wordpress/i18n';
import ClearButton from './clear-button';

const fields = window.unleashwp && window.unleashwp.fields;

function real( value, moment ) {
	const shape = moment
		? /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/
		: /^\d{2}:\d{2}:\d{2}$/;
	if ( 'string' !== typeof value || ! shape.test( value ) ) {
		return false;
	}
	const iso =
		( moment ? value.replace( ' ', 'T' ) : '1970-01-01T' + value ) + 'Z';
	const at = new Date( iso );
	return (
		! isNaN( at.getTime() ) && at.toISOString().slice( 0, 19 ) + 'Z' === iso
	);
}

function picker( props, moment ) {
	const id = props.field.id;
	const options = props.field.options || {};
	const value = ( props.data || {} )[ id ];
	const valid = real( value, moment );
	const stored = 'string' === typeof value && '' !== value;
	const settings = getSettings() || {};
	const formats = settings.formats || {};
	let iso = null;
	if ( valid ) {
		iso = moment ? value.replace( ' ', 'T' ) : '1970-01-01T' + value;
	}
	const format = moment
		? formats.datetime || 'F j, Y g:i a'
		: formats.time || 'g:i a';
	const shown = valid ? dateI18n( format, iso + 'Z', 'UTC' ) : '';
	const ask = moment
		? __( 'Choose a date and time', 'easy-fields' )
		: __( 'Choose a time', 'easy-fields' );
	// An unescaped a or A in the format means 12 hours.
	const is12Hour = /(^|[^\\])[aA]/.test( format );

	function set( next ) {
		const change = {};
		change[ id ] = next;
		props.onChange( change );
	}

	function pick( next ) {
		const text = String( next || '' );
		const picked = moment
			? text.slice( 0, 19 ).replace( 'T', ' ' )
			: text.slice( 11, 19 );
		set( real( picked, moment ) ? picked : '' );
	}

	function time() {
		const TimeInput = TimePicker && TimePicker.TimeInput;
		if ( ! TimeInput ) {
			return (
				<TimePicker
					currentTime={ iso }
					is12Hour={ is12Hour }
					onChange={ pick }
				/>
			);
		}
		const Wrapper =
			DropdownContentWrapper ||
			__experimentalDropdownContentWrapper ||
			'div';
		return (
			<Wrapper paddingSize="medium">
				<TimeInput
					label={ props.field.label }
					is12Hour={ is12Hour }
					value={
						valid
							? {
									hours: Number( value.slice( 0, 2 ) ),
									minutes: Number( value.slice( 3, 5 ) ),
								}
							: undefined
					}
					onChange={ ( next ) => {
						const two = ( n ) => {
							return ( n < 10 ? '0' : '' ) + n;
						};
						const picked =
							two( next.hours ) +
							':' +
							two( next.minutes ) +
							':' +
							( valid ? value.slice( 6 ) : '00' );
						set( real( picked, false ) ? picked : '' );
					} }
				/>
			</Wrapper>
		);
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
							aria-label={
								props.field.label + ': ' + ( shown || ask )
							}
							onClick={ toggle.onToggle }
							__next40pxDefaultSize={ true }
						>
							{ shown || ask }
						</Button>
					);
				} }
				renderContent={ () => {
					return moment ? (
						<DateTimePicker
							currentDate={ iso }
							startOfWeek={
								'number' === typeof options.first_day
									? options.first_day
									: ( settings.l10n || {} ).startOfWeek || 0
							}
							is12Hour={ is12Hour }
							onChange={ pick }
						/>
					) : (
						time()
					);
				} }
			/>
			{ stored && ! props.disabled ? (
				<ClearButton label={ props.field.label } set={ set } />
			) : null }
		</Flex>
	);
}

if ( fields ) {
	fields.register( 'date_time_picker', ( props ) => {
		return picker( props, true );
	} );
	fields.register( 'time_picker', ( props ) => {
		return picker( props, false );
	} );
}
