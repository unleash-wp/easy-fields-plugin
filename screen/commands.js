// The field groups in core's command palette. Plain, as it needs no build.
( ( { data, element, primitives } ) => {
	const icon = element.createElement(
		primitives.SVG,
		{
			viewBox: '0 0 24 24',
			style: { fill: 'none' },
			stroke: 'currentColor',
			strokeWidth: 1.5,
		},
		element.createElement( primitives.Path, {
			d: 'M5 4.75h14v5H5zM5 14.25h14v5H5zM8 7.25h3M8 16.75h3',
		} )
	);
	const { registerCommand } = data.dispatch( 'core/commands' );
	window.easyFieldsCommands.forEach( ( { url, ...command } ) =>
		registerCommand( {
			...command,
			icon,
			category: 'edit',
			callback: ( { close } ) => {
				close();
				document.location = url;
			},
		} )
	);
} )( window.wp );
