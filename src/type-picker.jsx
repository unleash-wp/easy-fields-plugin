/**
 * The choice of a field type, as core's block inserter: a few in a dropdown with a search, all of them in a window.
 */

import { speak } from '@wordpress/a11y';
import {
	BaseControl,
	Button,
	Composite,
	Dropdown,
	Icon,
	Modal,
	SearchControl,
} from '@wordpress/components';
import { useViewportMatch } from '@wordpress/compose';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { chevronDown } from './icons';
import { TYPE_ICONS } from './type-icons';

const COMMON = [
	'string',
	'textarea',
	'number',
	'select',
	'true_false',
	'image',
];

// A type of the theme or a plugin brings a Dashicon.
export function TypeIcon( { type } ) {
	return (
		<Icon
			icon={
				TYPE_ICONS[ type ] ||
				window.easyFieldsScreen.icons[ type ] ||
				'admin-generic'
			}
		/>
	);
}

// In rows, as in core's inserter, so the arrow keys go up and down too.
function Grid( { types, value, choose, columns } ) {
	const rows = [];
	for ( let at = 0; at < types.length; at += columns ) {
		rows.push( types.slice( at, at + columns ) );
	}
	return rows.map( ( row ) => (
		<Composite.Row
			key={ row[ 0 ].value }
			role="presentation"
			className="easy-fields-picker__row"
			style={ {
				gridTemplateColumns: `repeat(${ columns }, minmax(0, 1fr))`,
			} }
		>
			{ row.map( ( type ) => (
				<Composite.Item
					key={ type.value }
					role="option"
					aria-selected={ value === type.value }
					render={
						<Button
							className="easy-fields-picker__type"
							onClick={ () => choose( type.value ) }
						/>
					}
				>
					<TypeIcon type={ type.value } />
					{ type.label }
				</Composite.Item>
			) ) }
		</Composite.Row>
	) );
}

// The search looks through every type; without one, `children` says what is offered. `filters` stands below the search.
function Types( { types, value, choose, category, filters, children } ) {
	const [ search, setSearch ] = useState( '' );
	const list = useRef();
	const columns = useViewportMatch( 'medium' ) && filters ? 5 : 3;
	const find = ( words ) =>
		types.filter( ( type ) =>
			type.label
				.toLocaleLowerCase()
				.includes( words.trim().toLocaleLowerCase() )
		);
	const none = __( 'No field types found.', 'easy-fields' );
	const searching = '' !== search.trim();
	const found = find( search );
	const grid = ( some ) => (
		<Grid
			types={ some }
			value={ value }
			choose={ choose }
			columns={ columns }
		/>
	);
	const field = (
		<SearchControl
			label={ __( 'Search field types', 'easy-fields' ) }
			placeholder={ __( 'Search', 'easy-fields' ) }
			value={ search }
			onChange={ ( words ) => {
				setSearch( words );
				if ( ! find( words ).length ) {
					speak( none );
				}
			} }
			onKeyDown={ ( event ) => {
				if ( 'ArrowDown' === event.key ) {
					event.preventDefault();
					list.current.querySelector( '[role="option"]' )?.focus();
				}
				if ( 'Enter' === event.key ) {
					event.preventDefault();
					if ( searching && found.length ) {
						choose( found[ 0 ].value );
					}
				}
			} }
			__nextHasNoMarginBottom={ true }
		/>
	);
	const results = (
		<>
			<Composite
				// A new list per search and category, so Tab never aims at an option that is gone.
				key={ search + '|' + category }
				ref={ list }
				role="listbox"
				aria-label={ __( 'Field types', 'easy-fields' ) }
				className="easy-fields-picker__list"
			>
				{ searching ? grid( found ) : children( grid ) }
			</Composite>
			{ ! found.length && (
				<p className="easy-fields-picker__none">{ none }</p>
			) }
		</>
	);
	return filters ? (
		<div className="easy-fields-picker__all-types">
			<div className="easy-fields-picker__side">
				{ field }
				{ filters( searching, () => setSearch( '' ) ) }
			</div>
			<div className="easy-fields-picker__results">{ results }</div>
		</div>
	) : (
		<>
			{ field }
			{ results }
		</>
	);
}

// Core's pattern explorer has the same column: the search, and below it the categories.
function Categories( { categories, active, choose } ) {
	return (
		<div
			role="group"
			aria-label={ __( 'Categories', 'easy-fields' ) }
			className="easy-fields-picker__categories"
		>
			{ [ { label: __( 'All', 'easy-fields' ) }, ...categories ].map(
				( category, at ) => (
					<Button
						key={ category.label }
						isPressed={ active === at }
						onClick={ () => choose( at ) }
						__next40pxDefaultSize={ true }
					>
						{ category.label }
					</Button>
				)
			) }
		</div>
	);
}

export function TypePicker( { spec, id, value, locked, onChange, fresh } ) {
	const [ all, setAll ] = useState( false );
	// 0 for all, else the category's place in the list.
	const [ category, setCategory ] = useState( 0 );
	const button = useRef();
	const types = spec.options.choices;
	const help = locked || spec.help;
	const among = ( names ) =>
		types.filter( ( type ) => names.includes( type.value ) );
	const common = among( COMMON );
	const categories = window.easyFieldsScreen.categories.filter(
		( one ) => among( one.types ).length
	);
	// A field just added opens with the search, and goes on to its label.
	const onward = useRef( false );
	useEffect( () => {
		if ( fresh.current ) {
			fresh.current = false;
			button.current.click();
			onward.current = true;
		}
	}, [ fresh ] );
	const pick = ( type ) => {
		onChange( type );
		if ( onward.current ) {
			onward.current = false;
			button.current
				.closest( '.easy-fields-form' )
				.querySelector( '.is-label input' )
				.focus();
		} else {
			button.current.focus();
		}
	};
	const close = () => {
		setAll( false );
		setCategory( 0 );
	};
	return (
		<BaseControl id={ id } help={ help } __nextHasNoMarginBottom={ true }>
			<BaseControl.VisualLabel
				as="label"
				id={ id + '-label' }
				htmlFor={ id }
			>
				{ spec.label }
			</BaseControl.VisualLabel>
			<Dropdown
				className="easy-fields-type"
				popoverProps={ { placement: 'bottom-start' } }
				renderToggle={ ( { isOpen, onToggle } ) => (
					<Button
						ref={ button }
						id={ id }
						className="easy-fields-type__toggle"
						aria-haspopup="dialog"
						aria-expanded={ isOpen }
						aria-labelledby={ id + '-label ' + id + '-value' }
						aria-describedby={ help ? id + '__help' : undefined }
						disabled={ !! locked }
						accessibleWhenDisabled={ true }
						onClick={ () => {
							onward.current = false;
							onToggle();
						} }
						__next40pxDefaultSize={ true }
					>
						<TypeIcon type={ value } />
						<span id={ id + '-value' }>
							{ among( [ value ] )[ 0 ]?.label }
						</span>
						<Icon icon={ chevronDown } />
					</Button>
				) }
				renderContent={ ( { onClose } ) => (
					<div className="easy-fields-picker">
						<Types
							types={ types }
							value={ value }
							choose={ ( type ) => {
								pick( type );
								onClose();
							} }
						>
							{ ( grid ) =>
								// A field with content has only a few left.
								grid(
									types.length > COMMON.length &&
										common.length
										? common
										: types.slice( 0, COMMON.length )
								)
							}
						</Types>
						{ types.length > COMMON.length && (
							<Button
								className="easy-fields-picker__all"
								variant="secondary"
								onClick={ () => {
									onClose();
									setAll( true );
								} }
								__next40pxDefaultSize={ true }
							>
								{ __( 'Browse all', 'easy-fields' ) }
							</Button>
						) }
					</div>
				) }
			/>
			{ all && (
				<Modal
					title={ __( 'Field types', 'easy-fields' ) }
					size="large"
					focusOnMount="firstInputElement"
					onRequestClose={ () => {
						close();
						button.current.focus();
					} }
				>
					<Types
						types={ types }
						value={ value }
						choose={ ( type ) => {
							pick( type );
							close();
						} }
						category={ category }
						filters={ ( searching, clear ) => (
							<Categories
								categories={ categories }
								active={ searching ? 0 : category }
								choose={ ( at ) => {
									clear();
									setCategory( at );
								} }
							/>
						) }
					>
						{ ( grid ) =>
							categories
								.filter(
									( one, at ) =>
										! category || category === at + 1
								)
								.map( ( one ) => (
									<Composite.Group key={ one.label }>
										<Composite.GroupLabel className="easy-fields-picker__title">
											{ one.label }
										</Composite.GroupLabel>
										{ grid( among( one.types ) ) }
									</Composite.Group>
								) )
						}
					</Types>
				</Modal>
			) }
		</BaseControl>
	);
}
