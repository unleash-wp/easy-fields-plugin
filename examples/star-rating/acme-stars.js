( function ( wp ) {
	const el = wp.element.createElement;
	const { __, sprintf } = wp.i18n;

	function Stars( { data, field, onChange } ) {
		const value = data[ field.id ] || 0;
		const stars = [];
		for ( let n = 1; n <= ( field.options.max || 5 ); n++ ) {
			stars.push(
				el( wp.components.Button, {
					key: n,
					icon: n <= value ? 'star-filled' : 'star-empty',
					/* translators: %d: number of stars */
					label: sprintf( __( '%d stars', 'acme-stars' ), n ),
					isPressed: n === value,
					// A second click on the chosen star clears the rating.
					onClick: () => onChange( { [ field.id ]: n === value ? 0 : n } ),
				} )
			);
		}
		return el( 'div', { className: 'acme-stars' }, stars );
	}
	window.unleashwp.fields.register( 'acme/stars', Stars );
} )( window.wp );
