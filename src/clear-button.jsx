/**
 * The button that empties a date or time field and moves the focus to the button that opens the picker beside it.
 */

import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

export default function ClearButton( { label, set } ) {
	return (
		<Button
			variant="secondary"
			isDestructive={ true }
			__next40pxDefaultSize={ true }
			/* translators: %s: the field's label. */ aria-label={ sprintf(
				__( 'Clear %s', 'easy-fields' ),
				label
			) }
			onClick={ ( event ) => {
				// '' and not undefined: a dropped key would bring back the attribute's default.
				set( '' );
				const column =
					event &&
					event.currentTarget &&
					event.currentTarget.parentElement;
				const toggle = column && column.querySelector( 'button' );
				if ( toggle ) {
					toggle.focus();
				}
			} }
		>
			{ __( 'Clear', 'easy-fields' ) }
		</Button>
	);
}
