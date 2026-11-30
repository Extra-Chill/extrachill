/**
 * Build-time module resolution helpers for webpack.config.js.
 *
 * Kept separate so tests can exercise the resolution without loading
 * `@wordpress/scripts`.
 */

/**
 * External dependencies
 */
const fs = require( 'fs' );
const path = require( 'path' );

/**
 * Candidate locations of the `@extrachill/components` TypeScript entry point,
 * in priority order.
 *
 * @param {string} componentRoot Absolute path of this plugin.
 * @return {string[]} Absolute candidate paths.
 */
function componentsSourceCandidates( componentRoot ) {
	const candidates = [];

	try {
		const manifest = require.resolve(
			'@extrachill/components/package.json',
			{
				paths: [ componentRoot ],
			}
		);
		candidates.push(
			path.join( path.dirname( manifest ), 'src/index.tsx' )
		);
	} catch {
		// Not installed; fall through to the monorepo checkout.
	}

	candidates.push(
		path.resolve( componentRoot, '../../packages/components/src/index.tsx' )
	);

	return candidates;
}

/**
 * Webpack alias entries for compiling `@extrachill/components` from source.
 *
 * Returns an empty object when no source entry exists, so webpack resolves
 * the installed package (its built dist) instead of failing on a path that
 * only exists inside the monorepo checkout. Homeboy builds release and
 * deploy packages from an isolated copy of the component, where
 * ../../packages does not exist; aliasing to it unconditionally failed the
 * build and shipped a release zip without build/ (#2038).
 *
 * @param {string}                    componentRoot Absolute path of this plugin.
 * @param {(file: string) => boolean} exists        File existence check.
 * @return {Object<string, string>} Alias map.
 */
function componentsSourceAlias( componentRoot, exists = fs.existsSync ) {
	const source = componentsSourceCandidates( componentRoot ).find( ( file ) =>
		exists( file )
	);

	return source ? { '@extrachill/components$': source } : {};
}

module.exports = { componentsSourceAlias, componentsSourceCandidates };
