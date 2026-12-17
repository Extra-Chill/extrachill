/**
 * Booking imports shared venue-settings modules from extrachill-events' source
 * tree. Resolve their bare imports from booking's own node_modules so the build
 * never depends on events having installed its packages first.
 */
/**
 * External dependencies
 */
const { existsSync } = require( 'fs' );
const path = require( 'path' );

/**
 * WordPress dependencies
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

const componentsSource = path.resolve(
	__dirname,
	'../../packages/components/src/index.tsx'
);

module.exports = {
	...defaultConfig,
	module: {
		...defaultConfig.module,
		strictExportPresence: true,
	},
	resolve: {
		...defaultConfig.resolve,
		alias: {
			...defaultConfig.resolve.alias,
			// In the monorepo, npm ci links the package without building dist.
			...( existsSync( componentsSource ) && {
				'@extrachill/components$': componentsSource,
			} ),
		},
		modules: [ path.resolve( __dirname, 'node_modules' ), 'node_modules' ],
	},
};
