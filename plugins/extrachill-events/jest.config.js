module.exports = {
	preset: '@wordpress/jest-preset-default',
	setupFiles: [ '<rootDir>/tests/jest-setup.js' ],
	transform: {
		'\\.[jt]sx?$': [
			'babel-jest',
			{ presets: [ '@wordpress/babel-preset-default' ] },
		],
	},
};
