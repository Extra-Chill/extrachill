/**
 * Release packaging contract (Extra-Chill/extrachill#2038).
 *
 * The WordPress Homeboy build treats a failed frontend build as a warning and
 * still zips the source tree. homeboy.json declares the compiled block assets
 * as package_artifacts, and the packager fails when a declared pattern
 * matches no file, so a release or deploy without build/ fails closed.
 */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const test = require( 'node:test' );
const {
	componentsSourceAlias,
	componentsSourceCandidates,
} = require( '../webpack.resolve' );

const root = path.resolve( __dirname, '..' );
const manifest = JSON.parse(
	fs.readFileSync( path.join( root, 'homeboy.json' ), 'utf8' )
);
const artifacts =
	manifest.extensions.wordpress.settings.package_artifacts || [];
const blocksDirectory = path.join( root, 'src/blocks' );
const blocks = fs
	.readdirSync( blocksDirectory )
	.filter( ( name ) =>
		fs.existsSync( path.join( blocksDirectory, name, 'block.json' ) )
	);

// Frontend-critical asset fields; a missing file here means the block ships
// without its view script, styles or server render.
const REQUIRED_FIELDS = [
	'editorScript',
	'viewScript',
	'editorStyle',
	'style',
	'viewStyle',
	'render',
];

function fileReferences( metadata ) {
	return REQUIRED_FIELDS.flatMap( ( field ) =>
		[].concat( metadata[ field ] || [] )
	)
		.filter(
			( value ) =>
				typeof value === 'string' && value.startsWith( 'file:' )
		)
		.map( ( value ) => path.posix.normalize( value.slice( 5 ) ) );
}

test( 'package artifacts are component-relative literal paths', () => {
	assert.ok( artifacts.length > 0, 'package_artifacts must be declared' );
	for ( const pattern of artifacts ) {
		assert.ok( ! pattern.startsWith( '/' ), pattern );
		assert.ok( ! pattern.split( '/' ).includes( '..' ), pattern );
		assert.ok( pattern.startsWith( 'build/' ), pattern );
	}
} );

test( 'every block declares its compiled metadata and frontend assets', () => {
	assert.ok( blocks.length > 0 );
	for ( const block of blocks ) {
		const metadata = JSON.parse(
			fs.readFileSync(
				path.join( blocksDirectory, block, 'block.json' ),
				'utf8'
			)
		);
		const expected = [ 'block.json', ...fileReferences( metadata ) ].map(
			( file ) => `build/blocks/${ block }/${ file }`
		);

		for ( const file of expected ) {
			assert.ok(
				artifacts.includes( file ),
				`${ file } must be declared in homeboy.json package_artifacts`
			);
		}
	}
} );

test( 'every block business-logic file is declared', () => {
	for ( const block of blocks ) {
		if (
			! fs.existsSync( path.join( blocksDirectory, block, 'index.php' ) )
		) {
			continue;
		}
		const file = `build/blocks/${ block }/index.php`;
		assert.ok(
			artifacts.includes( file ),
			`${ file } must be declared in homeboy.json package_artifacts`
		);
	}
} );

test(
	'the build produces every declared package artifact',
	{
		skip:
			! fs.existsSync( path.join( root, 'build/blocks' ) ) &&
			'run npm run build first',
	},
	() => {
		const missing = artifacts.filter(
			( file ) => ! fs.existsSync( path.join( root, file ) )
		);
		assert.deepEqual( missing, [] );
	}
);

test( 'components source alias is used only when the source exists', () => {
	const candidates = componentsSourceCandidates( root );
	assert.ok(
		candidates.includes(
			path.resolve( root, '../../packages/components/src/index.tsx' )
		)
	);

	const present = candidates[ candidates.length - 1 ];
	assert.deepEqual(
		componentsSourceAlias( root, ( file ) => file === present ),
		{ '@extrachill/components$': present }
	);
} );

test( 'isolated builds without monorepo sources resolve the installed package', () => {
	// Release and deploy builds run from an isolated copy of the component
	// where ../../packages does not exist. Aliasing to that path failed the
	// webpack build and shipped a zip without build/.
	assert.deepEqual(
		componentsSourceAlias( root, () => false ),
		{}
	);

	const isolated = fs.mkdtempSync(
		path.join( require( 'node:os' ).tmpdir(), 'ec-content-blocks-' )
	);
	try {
		assert.deepEqual( componentsSourceAlias( isolated ), {} );
	} finally {
		fs.rmSync( isolated, { recursive: true, force: true } );
	}
} );
