/**
 * The color field: core's colour and gradient control with the theme's palettes.
 * A palette pick is stored as var:preset|color|slug or var:preset|gradient|slug.
 */

import {
	__experimentalColorGradientControl as ColorGradientControl,
	__experimentalUseMultipleOriginColorsAndGradients as useMultipleOriginColorsAndGradients,
} from '@wordpress/block-editor';
import {
	__experimentalItemGroup,
	Dropdown,
	Button,
	__experimentalHStack,
	ColorIndicator,
	FlexItem,
	__experimentalDropdownContentWrapper,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

const fields = window.unleashwp && window.unleashwp.fields;

const PRESET =
	/^var:preset\|(color|gradient)\|([A-Za-z0-9_-]*[A-Za-z0-9][A-Za-z0-9_-]*)$/;

function flat( groups, key ) {
	const out = [];
	( groups || [] ).forEach( ( group ) => {
		( group[ key ] || [] ).forEach( ( item ) => {
			out.push( item );
		} );
	} );
	return out;
}

function shown( value, kind, list ) {
	const match = 'string' === typeof value ? value.match( PRESET ) : null;
	if ( ! match ) {
		return 'string' === typeof value &&
			value &&
			( 'gradient' === kind ) === /gradient\(/.test( value )
			? value
			: undefined;
	}
	if ( match[ 1 ] !== kind ) {
		return undefined;
	}
	const item = list.filter( ( entry ) => {
		return entry.slug === match[ 2 ];
	} )[ 0 ];
	return item ? item[ kind ] : undefined;
}

function same( a, b ) {
	return (
		'string' === typeof a &&
		'string' === typeof b &&
		a.replace( /\s+/g, '' ).toLowerCase() ===
			b.replace( /\s+/g, '' ).toLowerCase()
	);
}

function stored( picked, kind, list, custom ) {
	if ( ! picked ) {
		return undefined;
	}
	const item = list.filter( ( entry ) => {
		return same( entry[ kind ], picked );
	} )[ 0 ];
	const token =
		item && 'string' === typeof item.slug
			? 'var:preset|' + kind + '|' + item.slug
			: '';
	if ( PRESET.test( token ) ) {
		return token;
	}
	return custom ? picked : undefined;
}

function named( value, colorList, gradientList ) {
	const match = 'string' === typeof value ? value.match( PRESET ) : null;
	if ( ! match ) {
		return 'string' === typeof value ? value : '';
	}
	const item = (
		'gradient' === match[ 1 ] ? gradientList : colorList
	).filter( ( entry ) => {
		return entry.slug === match[ 2 ];
	} )[ 0 ];
	return item && item.name ? item.name : match[ 2 ];
}

function ColorField( props ) {
	const id = props.field.id;
	const options = props.field.options || {};
	const gradients = true === options.gradients;
	const value = ( props.data || {} )[ id ];
	const origins = useMultipleOriginColorsAndGradients();
	// theme.json wins, so the option may only narrow what color.custom allows.
	const customColor =
		true === options.custom && true !== origins.disableCustomColors;
	const customGradient =
		true === options.custom && true !== origins.disableCustomGradients;
	const colorList = flat( origins.colors, 'colors' );
	const gradientList = flat( origins.gradients, 'gradients' );
	const colorValue = shown( value, 'color', colorList );
	const gradientValue = gradients
		? shown( value, 'gradient', gradientList )
		: undefined;
	const name = named( value, colorList, gradientList );
	const empty = __( 'No color selected', 'easy-fields' );
	const offers =
		colorList.length > 0 ||
		customColor ||
		( gradients && ( gradientList.length > 0 || customGradient ) );
	// Core's own Clear is off for a value it cannot show.
	const strays = !! name && ! ( offers && ( colorValue || gradientValue ) );

	function set( next ) {
		const change = {};
		change[ id ] = next;
		props.onChange( change );
	}

	// Core clears the other kind right after a pick, and colour and gradient share one attribute here, so that clear must not undo the pick.
	const picked = { kind: null };
	function pick( kind, list, custom ) {
		return ( next ) => {
			if ( undefined === next && picked.kind && picked.kind !== kind ) {
				picked.kind = null;
				return;
			}
			picked.kind = undefined === next ? null : kind;
			set( stored( next, kind, list, custom ) );
		};
	}

	const control = {
		colors: origins.colors,
		disableCustomColors: ! customColor,
		colorValue,
		onColorChange: pick( 'color', colorList, customColor ),
		enableAlpha: true,
		__experimentalIsRenderedInSidebar: true,
		showTitle: false,
	};
	if ( gradients ) {
		control.gradients = origins.gradients;
		control.disableCustomGradients = ! customGradient;
		control.gradientValue = gradientValue;
		control.onGradientChange = pick(
			'gradient',
			gradientList,
			customGradient
		);
	}

	const Group = __experimentalItemGroup || 'div';
	const HStack = __experimentalHStack || 'div';
	const Item = FlexItem || 'span';
	const ContentWrapper = __experimentalDropdownContentWrapper || 'div';
	return (
		<Group
			// Core's default is a list, and this one holds no list items.
			role="presentation"
			isBordered={ true }
			isSeparated={ true }
			className="block-editor-tools-panel-color-gradient-settings__item"
		>
			<Dropdown
				className="block-editor-tools-panel-color-gradient-settings__dropdown"
				popoverProps={
					props.popoverPlacement
						? { placement: props.popoverPlacement, shift: true }
						: { placement: 'left-start', offset: 36, shift: true }
				}
				renderToggle={ ( toggle ) => {
					return (
						<Button
							onClick={ toggle.onToggle }
							aria-expanded={ toggle.isOpen }
							aria-label={
								props.field.label + ': ' + ( name || empty )
							}
							className={
								'block-editor-panel-color-gradient-settings__dropdown' +
								( toggle.isOpen ? ' is-open' : '' )
							}
							__next40pxDefaultSize={ true }
						>
							<HStack justify="flex-start">
								<ColorIndicator
									className="block-editor-panel-color-gradient-settings__color-indicator"
									colorValue={ gradientValue || colorValue }
								/>
								<Item
									className="block-editor-panel-color-gradient-settings__color-name"
									title={ name || undefined }
								>
									{ name || empty }
								</Item>
							</HStack>
						</Button>
					);
				} }
				renderContent={ ( { onClose } ) => {
					return (
						<ContentWrapper paddingSize="none">
							<div className="block-editor-panel-color-gradient-settings__dropdown-content">
								{ offers ? (
									<ColorGradientControl
										{ ...control }
										clearable={ ! strays }
									/>
								) : null }
								{ offers && ! strays ? null : (
									<div className="block-editor-color-gradient-control__panel">
										{ offers ? null : (
											<p>
												{ __(
													'Your theme offers no colors.',
													'easy-fields'
												) }
											</p>
										) }
										{ strays ? (
											<Button
												variant="link"
												isDestructive={ true }
												/* translators: %s: the field's label. */ aria-label={ sprintf(
													__(
														'Clear %s',
														'easy-fields'
													),
													props.field.label
												) }
												onClick={ () => {
													set( undefined );
													onClose();
												} }
											>
												{ __( 'Clear', 'easy-fields' ) }
											</Button>
										) : null }
									</div>
								) }
							</div>
						</ContentWrapper>
					);
				} }
			/>
		</Group>
	);
}

if ( fields && ColorGradientControl && useMultipleOriginColorsAndGradients ) {
	fields.register( 'color', ColorField );
	fields.colorTokens = { shown, stored };
}
