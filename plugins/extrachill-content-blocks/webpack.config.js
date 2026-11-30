/**
 * Custom webpack extends @wordpress/scripts defaults
 * CopyWebpackPlugin: Block index.php files + trivia assets/ directory
 */
/**
 * WordPress dependencies
 */
const defaultConfig = require('@wordpress/scripts/config/webpack.config');

/**
 * External dependencies
 */
const CopyWebpackPlugin = require('copy-webpack-plugin');
const path = require('path');

/**
 * Internal dependencies
 */
const { componentsSourceAlias } = require( './webpack.resolve' );

module.exports = {
	...defaultConfig,
	resolve: {
		...defaultConfig.resolve,
		alias: {
			...( defaultConfig.resolve?.alias || {} ),
			// Compile the shared design-system components from source when it is
			// available (monorepo checkout). Isolated release/deploy builds install
			// @extrachill/components from a packed tarball without src/, so they
			// resolve the package's built dist instead (Extra-Chill/extrachill#2038).
			...componentsSourceAlias( __dirname ),
		},
	},
	plugins: [
		...defaultConfig.plugins,
		new CopyWebpackPlugin({
			patterns: [
				{
					from: 'src/**/index.php',
					to({context, absoluteFilename}) {
						const relativePath = path.relative(path.join(context, 'src'), absoluteFilename);
						return relativePath;
					},
					noErrorOnMissing: true
				},
				{
					from: 'src/trivia/assets',
					to: 'trivia/assets',
					noErrorOnMissing: true
				}
			]
		})
	]
};
