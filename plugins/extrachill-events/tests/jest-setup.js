const { TextEncoder } = require( 'node:util' );

// jsdom does not expose the browser's TextEncoder API.
global.TextEncoder = TextEncoder;
