const fs = require( 'node:fs' );
const assert = require( 'node:assert/strict' );

const tracking = fs.readFileSync(
	'assets/js/link-page-public-tracking.js',
	'utf8'
);
const sharing = fs.readFileSync( 'assets/js/extrch-share-modal.js', 'utf8' );
const youtube = fs.readFileSync(
	'assets/js/link-page-youtube-embed.js',
	'utf8'
);
const linksCss = fs.readFileSync( 'assets/css/extrch-links.css', 'utf8' );

assert.match( tracking, /dataset\.extrchTrackingClickUrl/ );
assert.match( tracking, /link_page_id: linkPageId/ );
assert.doesNotMatch( tracking, /\/wp-json\// );
assert.match( sharing, /extrchTrackingClickUrl: endpoint/ );
assert.match( sharing, /link_page_id: extrchLinkPageId/ );
assert.doesNotMatch( sharing, /const endpoint = ['"]\/wp-json/ );
assert.match( sharing, /extrch-bell-page-trigger/ );
assert.match( sharing, /navigator\.share/ );
assert.match( sharing, /extrch-link-page-profile-img img/ );
assert.match( youtube, /ExtrchLinkPageYoutubeEmbeds/ );
assert.match( youtube, /extrch-youtube-video-placeholder/ );
assert.match( linksCss, /\.extrch-link-page-profile-img/ );
assert.deepEqual(
	Array.from( linksCss.matchAll( /@media\s+([^{}]+)\{/g ), ( [ , query ] ) => query.trim() ),
	[ '(max-width: 767px)', '(max-width: 480px)', '(max-width: 480px)' ]
);
assert.match( linksCss, /\.extrch-share-page-trigger/ );
assert.match( linksCss, /\.extrch-bell-page-trigger/ );
assert.doesNotMatch( linksCss, /\.extrch-(?:share-|subscribe-)?modal/ );
assert.equal( fs.existsSync( 'assets/css/extrch-share-modal.css' ), false );

// eslint-disable-next-line no-console
console.log( 'Standalone public asset contracts pass.' );
