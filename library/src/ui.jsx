/**
 * Reusable pieces for field components: the library window of the Icon block (LibraryModal) and an ItemGrid.
 * Exposed as window.unleashwp.ui; the look lives in ui.css. Built into build/ui.js.
 */

import {
	Composite,
	Modal,
	Flex,
	SearchControl,
	Button,
	Spinner,
} from '@wordpress/components';
import { useViewportMatch } from '@wordpress/compose';
import { useState, useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const root = ( window.unleashwp = window.unleashwp || {} );

function said( key, fallback ) {
	const texts = root.texts || {};
	return 'string' === typeof texts[ key ] ? texts[ key ] : fallback;
}

const B = 'unleashwp-library';
const K = 'wp-block-icon__inserter';

function Chevron() {
	return (
		<svg
			className={ B + '__tab-chevron' }
			xmlns="http://www.w3.org/2000/svg"
			viewBox="0 0 24 24"
			aria-hidden="true"
			focusable="false"
		>
			<path d="M10.6 6L9.4 7l4.6 5-4.6 5 1.2 1 5.4-6z" />
		</svg>
	);
}

// With many tabs the chosen one can sit outside the scrolled list.
const intoView = ( tab ) => tab?.scrollIntoView( { block: 'nearest' } );

/**
 * @param {Object}   props
 * @param {string}   props.title       Modal title.
 * @param {Function} props.onClose
 * @param {string}   props.search      Search text; omit onSearch for no search field.
 * @param {Function} props.onSearch
 * @param {string}   props.searchLabel
 * @param {Array}    props.tabs        [ { name, title } ]; none for no tab list.
 * @param {string}   props.selected    Name of the open tab, or '' while a search shows its own list.
 * @param {Function} props.onSelect    Called with a tab's name.
 * @param {string}   props.tabsLabel   Accessible name of the tab list.
 * @param {*}        props.children    The panel.
 */
function LibraryModal( props ) {
	const tabs = props.tabs || [];
	// Core puts the tabs above the items below this width.
	const stacked = useViewportMatch( 'medium', '<' );
	const list = tabs.length ? (
		<Composite
			orientation="vertical"
			role="tablist"
			aria-orientation="vertical"
			aria-label={ props.tabsLabel || props.title }
			className={ B + '__tabs' + ( stacked ? ' is-stacked' : '' ) }
		>
			{ tabs.map( ( tab ) => {
				const selected = tab.name === props.selected;
				return (
					<Composite.Item
						key={ tab.name }
						render={
							<button
								ref={ selected ? intoView : undefined }
								type="button"
								role="tab"
								className={ B + '__tab' }
								aria-selected={ selected ? 'true' : 'false' }
								onClick={ () => {
									props.onSelect( tab.name );
								} }
							>
								<span className={ B + '__tab-label' }>
									{ tab.title }
								</span>
								<Chevron />
							</button>
						}
					/>
				);
			} ) }
		</Composite>
	) : null;

	return (
		<Modal
			className={ B + ' ' + K + '-modal' }
			title={ props.title }
			isFullScreen={ true }
			onRequestClose={ props.onClose }
		>
			{ /* Expanded, a column takes the window's whole height: on small screens the panel then starts below the edge. */ }
			<Flex
				direction="column"
				expanded={ false }
				gap={ 4 }
				justify="flex-start"
				className={ B + '__sidebar ' + K + '-sidebar' }
			>
				{ props.onSearch ? (
					<SearchControl
						value={ props.search || '' }
						onChange={ props.onSearch }
						label={
							props.searchLabel ||
							said( 'search', __( 'Search', 'easy-fields' ) )
						}
						__nextHasNoMarginBottom={ true }
					/>
				) : null }
				{ list }
			</Flex>
			<div
				className={ B + '__panel ' + K + '-panel' }
				role={ tabs.length ? 'tabpanel' : undefined }
			>
				{ props.children }
			</div>
		</Modal>
	);
}

/**
 * @param {Object}   props
 * @param {Array}    props.items     [ { key, label, media } ]: media is an element (an svg, an img).
 * @param {string}   props.value     Key of the chosen item, marked as pressed.
 * @param {Function} props.onPick    Called with an item's key.
 * @param {number}   props.pageSize  Items drawn before "Load more"; 200 by default.
 * @param {string}   props.label     Accessible name of the grid.
 * @param {string}   props.moreLabel Text of the "Load more" button; the plugin's text when left out.
 */
function ItemGrid( props ) {
	const size = props.pageSize || 200;
	const limit = useState( size );
	const items = props.items;
	// Compared by content, since a caller may build the same list anew on every render.
	const signature =
		items.length +
		':' +
		( items.length
			? items[ 0 ].key + ':' + items[ items.length - 1 ].key
			: '' );
	useEffect( () => {
		limit[ 1 ]( size );
	}, [ signature, size ] );
	const shown = props.items.slice( 0, limit[ 0 ] );
	return (
		<div>
			<Composite
				orientation="both"
				className={ B + '__grid ' + K + '-grid-icons-list' }
				aria-label={ props.label }
			>
				{ shown.map( ( item ) => {
					const chosen = item.key === props.value;
					return (
						<Composite.Item
							key={ item.key }
							render={
								<Button
									className={
										B +
										'__item ' +
										K +
										'-grid-icons-list-item'
									}
									variant={ chosen ? 'primary' : undefined }
									aria-pressed={ chosen }
									__next40pxDefaultSize={ true }
									onClick={ () => {
										props.onPick( item.key );
									} }
								>
									<span
										className={
											B +
											'__item-media ' +
											K +
											'-grid-icons-list-item-icon'
										}
									>
										{ item.media }
									</span>
									<span
										className={
											B +
											'__item-title ' +
											K +
											'-grid-icons-list-item-title'
										}
									>
										{ item.label }
									</span>
								</Button>
							}
						/>
					);
				} ) }
			</Composite>
			{ props.items.length > shown.length ? (
				<div className={ B + '__loading ' + K + '-loading' }>
					<Button
						variant="secondary"
						__next40pxDefaultSize={ true }
						onClick={ () => {
							limit[ 1 ]( limit[ 0 ] + size );
						} }
					>
						{ props.moreLabel ||
							said(
								'loadMore',
								__( 'Load more', 'easy-fields' )
							) }
					</Button>
				</div>
			) : null }
		</div>
	);
}

function Loading( props ) {
	return (
		<div
			className={ B + '__loading ' + K + '-loading' }
			role="status"
			aria-label={
				props.label ||
				said( 'loading', __( 'Loading…', 'easy-fields' ) )
			}
		>
			<Spinner />
		</div>
	);
}

function Empty( props ) {
	return (
		<div className={ B + '__empty ' + K + '-grid-no-results' }>
			<p>{ props.children }</p>
		</div>
	);
}

// A second copy on the page keeps the first one's building blocks.
if ( ! root.ui ) {
	root.ui = {
		LibraryModal,
		ItemGrid,
		Loading,
		Empty,
	};
}
