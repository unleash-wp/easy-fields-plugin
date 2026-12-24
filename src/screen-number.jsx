/**
 * The number fields of the screen in core's menu for connecting a block. Values stay read-only in the block.
 */

import { registerBlockBindingsSource } from '@wordpress/blocks';
import { store as coreStore } from '@wordpress/core-data';

const NUMBERS = window.easyFieldsNumbers || {};

registerBlockBindingsSource( {
	name: 'easy-fields/number',
	usesContext: [ 'postId', 'postType' ],
	getValues( { select, context, bindings } ) {
		const { postType, postId } = context;
		const post = postId
			? select( coreStore ).getEditedEntityRecord(
					'postType',
					postType,
					postId
				)
			: null;
		const fields = NUMBERS[ postType ] || {};
		return Object.fromEntries(
			Object.entries( bindings ).map( ( [ attribute, { args } ] ) => {
				const value = post?.meta?.[ args.key ];
				return [
					attribute,
					// Core gives a number field without a value as null, undefined or ''.
					String( value ?? '' ) || fields[ args.key ] || args.key,
				];
			} )
		);
	},
	getFieldsList( { context } ) {
		return Object.entries( NUMBERS[ context?.postType ] || {} ).map(
			( [ key, label ] ) => ( { label, type: 'string', args: { key } } )
		);
	},
} );
