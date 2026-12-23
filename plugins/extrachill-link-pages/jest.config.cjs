// Expiration tests need a zone with an offset and daylight saving time; CI runs in UTC.
process.env.TZ = 'America/New_York';

module.exports = {
	preset: '@wordpress/jest-preset-default',
	transform: {
		'\\.[jt]sx?$': [
			'babel-jest',
			{ presets: [ '@wordpress/babel-preset-default' ] },
		],
	},
};
