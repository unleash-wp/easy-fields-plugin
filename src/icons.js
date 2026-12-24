/**
 * Icons as Gutenberg draws them, from WordPress/gutenberg packages/icons (GPL-2.0-or-later). That package has no script
 * to depend on.
 */

import { Path, SVG } from '@wordpress/primitives';

export const draw = ( ...paths ) => (
	<SVG
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		// Inline, as core's own icons: its CSS fills every svg in a button or a menu item.
		style={ { fill: 'none' } }
		stroke="currentColor"
		strokeWidth="1.5"
	>
		{ paths }
	</SVG>
);

const DOTS = [
	'M9.25 5.75H8.75V6.25H9.25V5.75Z',
	'M9.25 11.75H8.75V12.25H9.25V11.75Z',
	'M9.25 17.75H8.75V18.25H9.25V17.75Z',
	'M15.25 5.75H14.75V6.25H15.25V5.75Z',
	'M15.25 11.75H14.75V12.25H15.25V11.75Z',
	'M15.25 17.75H14.75V18.25H15.25V17.75Z',
];

export const dragHandle = draw(
	...DOTS.map( ( d ) => (
		<Path key={ 'f' + d } d={ d } fill="currentColor" stroke="none" />
	) ),
	...DOTS.map( ( d ) => <Path key={ d } d={ d } /> )
);

export const moreVertical = draw(
	<Path
		key="a"
		d="M11.75 18.25L12.25 18.25L12.25 17.75L11.75 17.75L11.75 18.25Z"
	/>,
	<Path
		key="b"
		d="M11.75 12.25L12.25 12.25L12.25 11.75L11.75 11.75L11.75 12.25Z"
	/>,
	<Path
		key="c"
		d="M11.75 6.25L12.25 6.25L12.25 5.75L11.75 5.75L11.75 6.25Z"
	/>
);

export const chevronDown = draw( <Path key="a" d="M7 11L12 15L17 11" /> );

export const plus = draw(
	<Path key="a" d="M12 18V6M18 12H6" strokeLinecap="square" />
);

export const error = draw(
	<Path
		key="a"
		d="M12 9L12 14M12 15.5V17M11.1284 5.04947L3.83827 18.0097C3.46331 18.6763 3.94502 19.5 4.70985 19.5H19.2902C20.055 19.5 20.5367 18.6763 20.1617 18.0097L12.8716 5.04947C12.4893 4.36982 11.5107 4.36982 11.1284 5.04947Z"
	/>
);

export const chevronUp = draw( <Path key="a" d="M7 13L12 9L17 13" /> );

export const copy = draw(
	<Path
		key="a"
		d="M7.75 19.25H18C18.6904 19.25 19.25 18.6904 19.25 18V7.75"
	/>,
	<Path
		key="b"
		d="M6 16.25H15C15.6904 16.25 16.25 15.6904 16.25 15V6C16.25 5.30964 15.6904 4.75 15 4.75L6 4.75C5.30964 4.75 4.75 5.30964 4.75 6L4.75 15C4.75 15.6904 5.30964 16.25 6 16.25Z"
	/>
);

export const trash = draw(
	<Path
		key="a"
		d="M5 7.5H7M19 7.5H17M17 7.5L16.1588 17.1733C16.069 18.2068 15.2038 19 14.1664 19H9.83363C8.79622 19 7.93102 18.2068 7.84115 17.1733L7 7.5M17 7.5H14.9897M7 7.5H9.01027M14.9897 7.5C14.8627 5.96012 13.5727 4.75 12 4.75C10.4273 4.75 9.13731 5.96012 9.01027 7.5M14.9897 7.5H9.01027"
	/>
);

export const rowBefore = draw(
	<Path
		key="a"
		d="M4.75 14.25L4.75 18C4.75 18.6904 5.30964 19.25 6 19.25L9.5 19.25M4.75 14.25L4.75 6C4.75 5.30964 5.30964 4.75 6 4.75L18 4.75C18.6904 4.75 19.25 5.30964 19.25 6L19.25 14.25M4.75 14.25L9.5 14.25M19.25 14.25L19.25 18C19.25 18.6904 18.6904 19.25 18 19.25L14.5 19.25M19.25 14.25L14.5 14.25M14.5 14.25L14.5 19.25M14.5 14.25L9.5 14.25M14.5 19.25L9.5 19.25M9.5 14.25L9.5 19.25"
	/>,
	<Path
		key="b"
		d="M12 6.5L12 9.5M12 12.5L12 9.5M12 9.5L9 9.5M12 9.5L15 9.5"
	/>
);

export const rowAfter = draw(
	<Path
		key="a"
		d="M19.25 9.75L19.25 6C19.25 5.30964 18.6904 4.75 18 4.75L14.5 4.75M19.25 9.75L19.25 18C19.25 18.6904 18.6904 19.25 18 19.25L6 19.25C5.30964 19.25 4.75 18.6904 4.75 18L4.75 9.75M19.25 9.75L14.5 9.75M4.75 9.75L4.75 6C4.75 5.30964 5.30964 4.75 6 4.75L9.5 4.75M4.75 9.75L9.5 9.75M9.5 9.75L9.5 4.75M9.5 9.75L14.5 9.75M9.5 4.75L14.5 4.75M14.5 9.75L14.5 4.75"
	/>,
	<Path
		key="b"
		d="M12 17.5L12 14.5M12 11.5L12 14.5M12 14.5L15 14.5M12 14.5L9 14.5"
	/>
);

export const check = draw( <Path key="a" d="M6 12.5L10 16.5L18 7.5" /> );

const EYE =
	'M3.75 12C5.5 8.5 8.5 6.75 12 6.75C15.5 6.75 18.5 8.5 20.25 12C18.5 15.5 15.5 17.25 12 17.25C8.5 17.25 5.5 15.5 3.75 12ZM12 14.25C13.2426 14.25 14.25 13.2426 14.25 12C14.25 10.7574 13.2426 9.75 12 9.75C10.7574 9.75 9.75 10.7574 9.75 12C9.75 13.2426 10.7574 14.25 12 14.25Z';

export const seen = draw( <Path key="a" d={ EYE } /> );

export const unseen = draw(
	<Path key="a" d={ EYE } />,
	<Path key="b" d="M5 19L19 5" />
);

export const chevronLeft = draw( <Path key="a" d="M14 6L8.5 12L14 18" /> );

export const pencil = draw(
	<Path key="a" d="M5 19.25H12" />,
	<Path
		key="b"
		d="M10 15L7.5 15.5L8 13L16 5L18 7L10 15Z"
		fill="currentColor"
	/>
);
