// wp-scripts' own rules, with the core packages resolved by WordPress at run time (externals), not from node_modules.
const config = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	...config,
	{
		settings: { jsdoc: { tagNamePreference: { jsx: 'jsx', jsxRuntime: 'jsxRuntime' } } },
		rules: {
			'import/no-unresolved': [ 'error', { ignore: [ '^@wordpress/' ] } ],
			'import/no-extraneous-dependencies': 'off',
			// Experimental components are taken on purpose, each with a stable name first.
			'@wordpress/no-unsafe-wp-apis': 'off',
		},
	},
];
