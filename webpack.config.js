// One build: the library (vendored elsewhere, so it carries its own build/), the plugin, and each other folder with sources.
// One entry per script handle; core packages stay externals, listed in each *.asset.php.
const fs = require( 'fs' );
const path = require( 'path' );
const [ scriptConfig, moduleConfig ] = require( '@wordpress/scripts/config/webpack.config' );

const entries = ( dir, names ) =>
	Object.fromEntries( names.map( ( name ) => [ name, path.resolve( __dirname, dir, 'src', name + '.jsx' ) ] ) );

// Each build owns its folder; npm run build empties them first, so no config cleans another's output.
const script = ( dir, names ) => ( {
	...scriptConfig,
	entry: entries( dir, names ),
	output: { ...scriptConfig.output, path: path.resolve( __dirname, dir, 'build' ), clean: false },
	plugins: scriptConfig.plugins.filter( ( plugin ) => 'CopyPlugin' !== plugin.constructor.name ),
} );

module.exports = [
	script( 'library', [ 'fields', 'ui', 'options' ] ),
	{
		...moduleConfig,
		entry: entries( 'library', [ 'entity' ] ),
		output: { ...moduleConfig.output, path: path.resolve( __dirname, 'library', 'build' ), clean: false },
	},
	script( '.', [ 'choice', 'color', 'contact', 'date', 'link', 'media', 'oembed', 'screen', 'screen-number', 'textarea', 'time', 'wysiwyg' ] ),
	// Any other folder with a src/ of its own builds into its build/, one entry per .jsx file.
	...fs
		.readdirSync( __dirname, { withFileTypes: true } )
		.filter( ( dir ) => dir.isDirectory() && ! [ 'library', 'node_modules' ].includes( dir.name ) && fs.existsSync( path.resolve( __dirname, dir.name, 'src' ) ) )
		.map( ( dir ) => script( dir.name, fs.readdirSync( path.resolve( __dirname, dir.name, 'src' ) ).filter( ( file ) => file.endsWith( '.jsx' ) ).map( ( file ) => file.slice( 0, -4 ) ) ) ),
];
