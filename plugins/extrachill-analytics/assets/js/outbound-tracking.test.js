/* global afterEach, beforeEach, describe, expect, it, jest, MouseEvent, HTMLFormElement */

const CTA_ENDPOINT =
	'/wp-json/wp-abilities/v1/abilities/extrachill/track-cta-click/run';
const NETWORK_ENDPOINT =
	'/wp-json/wp-abilities/v1/abilities/extrachill/track-network-click/run';
const FORM_ENDPOINT =
	'/wp-json/wp-abilities/v1/abilities/extrachill/track-form-submit/run';
const OUTBOUND_ENDPOINT = '/wp-json/extrachill/v1/analytics/click';

const baseConfig = {
	endpoint: OUTBOUND_ENDPOINT,
	// Includes the jsdom test origin itself, exactly like production always
	// appends home_url()'s own host (see extrachill_analytics_enqueue_outbound_tracking()) —
	// otherwise a same-page anchor click would spuriously also read as an
	// outbound exit in these tests.
	networkHosts: [ 'extrachill.com', 'localhost' ],
	ctaEndpoint: CTA_ENDPOINT,
	networkEndpoint: NETWORK_ENDPOINT,
	formEndpoint: FORM_ENDPOINT,
	route: 'singular',
};

// outbound-tracking.js attaches its click/submit listeners directly to the
// shared jsdom `document`, which persists across tests in this file.
// `jest.isolateModules()` only resets the MODULE cache, not those already-
// attached DOM listeners, so without explicit cleanup every subsequent test
// would re-trigger every prior test's listeners on top of its own. Track and
// remove them after every test instead.
let attachedListeners = [];

function loadTracker( config ) {
	const calls = [];
	global.ecOutboundTracking = config;
	global.Blob = class Blob {
		constructor( parts ) {
			this.body = parts.join( '' );
		}
	};
	Object.defineProperty( global.navigator, 'sendBeacon', {
		configurable: true,
		value: jest.fn( ( endpoint, blob ) => {
			calls.push( { endpoint, input: JSON.parse( blob.body ) } );
			return true;
		} ),
	} );

	const originalAddEventListener = document.addEventListener.bind( document );
	const addSpy = jest
		.spyOn( document, 'addEventListener' )
		.mockImplementation( ( type, handler, options ) => {
			attachedListeners.push( [ type, handler, options ] );
			originalAddEventListener( type, handler, options );
		} );

	jest.isolateModules( () => require( './outbound-tracking' ) );

	addSpy.mockRestore();

	return calls;
}

afterEach( () => {
	attachedListeners.forEach( ( [ type, handler, options ] ) => {
		document.removeEventListener( type, handler, options );
	} );
	attachedListeners = [];
} );

it( 'tracks the manual submit CTA and explicit client steps, not clicks inside the form', () => {
	const submissionStepEndpoint =
		'/wp-json/wp-abilities/v1/abilities/extrachill/track-event-submission-step/run';
	window.history.pushState( {}, '', '/submit/?private=1' );
	document.body.innerHTML = `<form id="manual" data-ec-track="off">
		<input name="contact_email" value="private@example.test">
		<button type="submit" data-ec-track="events_submission_form">Send Submission</button>
	</form>`;
	const calls = loadTracker( { ...baseConfig, submissionStepEndpoint } );
	const form = document.querySelector( 'form' );
	form.addEventListener( 'submit', ( event ) => event.preventDefault() );
	form.querySelector( 'input' ).click();
	form.querySelector( 'button' ).click();
	for ( const detail of [ {}, { reason: 'turnstile_missing' } ] ) {
		document.dispatchEvent(
			new CustomEvent( 'extrachill:event-submission-step', { detail } )
		);
	}

	expect( calls.map( ( call ) => call.endpoint ) ).toEqual( [
		CTA_ENDPOINT,
		submissionStepEndpoint,
		submissionStepEndpoint,
	] );
	expect( calls[ 0 ].input.input.cta_override ).toBe(
		'events_submission_form'
	);
	expect( calls[ 1 ].input.input ).toEqual( {
		source_url: 'http://localhost/submit/',
	} );
	expect( calls[ 2 ].input.input ).toEqual( {
		source_url: 'http://localhost/submit/',
		reason: 'turnstile_missing',
	} );
} );

it( 'forwards only the closed attendance login prompt fields to its ability', () => {
	const attendancePromptEndpoint = '/wp-json/wp-abilities/v1/abilities/extrachill/track-attendance-login-prompted/run';
	window.history.pushState( {}, '', '/events/show/?ec_rsvp=1' );
	const calls = loadTracker( { ...baseConfig, attendancePromptEndpoint } );
	document.dispatchEvent(
		new CustomEvent( 'extrachill:attendance-login-prompted', {
			detail: { event_id: 12, blog_id: 7, timing: 'upcoming', action: 'going', context: 'partner_rsvp', user_id: 9 },
		} )
	);
	document.dispatchEvent(
		new CustomEvent( 'extrachill:attendance-login-prompted', {
			detail: { event_id: 13, blog_id: 7, timing: 'past', action: 'i_was_there' },
		} )
	);

	expect( calls.map( ( call ) => call.endpoint ) ).toEqual( [ attendancePromptEndpoint, attendancePromptEndpoint ] );
	expect( calls[ 0 ].input.input ).toEqual( {
		event_id: 12,
		blog_id: 7,
		timing: 'upcoming',
		action: 'going',
		context: 'partner_rsvp',
		source_url: 'http://localhost/events/show/',
	} );
	expect( calls[ 1 ].input.input ).toEqual( {
		event_id: 13,
		blog_id: 7,
		timing: 'past',
		action: 'i_was_there',
		source_url: 'http://localhost/events/show/',
	} );
} );

describe( 'cta_click', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		window.history.pushState( {}, '', '/power/' );
	} );

	afterEach( () => {
		delete global.ecOutboundTracking;
		jest.restoreAllMocks();
	} );

	it.each( [
		'button-primary',
		'button-secondary',
		'button-tertiary',
		'button-danger',
	] )( 'tracks %s as a CTA with an automatic id', ( variant ) => {
		document.body.innerHTML = `<main><a class="${ variant }" href="/power/join/">Join the Scene</a></main>`;
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		const ctaCalls = calls.filter( ( c ) => c.endpoint === CTA_ENDPOINT );
		expect( ctaCalls ).toHaveLength( 1 );
		expect( ctaCalls[ 0 ].input.input ).toEqual( {
			label: 'Join the Scene',
			dest: 'localhost/power/join/',
			placement: 'main',
			route: 'singular',
			source_url: 'http://localhost/power/',
		} );
	} );

	it( 'fires for an explicitly-tracked element with no design-system class', () => {
		document.body.innerHTML =
			'<button data-ec-track="power-join">Sign Up</button>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'button' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		const ctaCalls = calls.filter( ( c ) => c.endpoint === CTA_ENDPOINT );
		expect( ctaCalls ).toHaveLength( 1 );
		expect( ctaCalls[ 0 ].input.input.cta_override ).toBe( 'power-join' );
	} );

	it( 'suppresses tracking when data-ec-track is "off"', () => {
		document.body.innerHTML =
			'<a class="button-primary" data-ec-track="off" href="/power/join/">Join</a>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		expect( calls ).toHaveLength( 0 );
	} );

	it( 'does not fire inside wp-admin', () => {
		window.history.pushState( {}, '', '/wp-admin/post.php' );
		document.body.innerHTML =
			'<a class="button-primary" href="/x/">Save</a>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		expect( calls ).toHaveLength( 0 );
	} );

	it( 'does not fire inside a contenteditable region', () => {
		document.body.innerHTML =
			'<div contenteditable="true"><a class="button-primary" href="/x/">Save</a></div>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		expect( calls ).toHaveLength( 0 );
	} );

	it( 'resolves placement from the nearest data-ec-track-placement override', () => {
		document.body.innerHTML =
			'<main><div data-ec-track-placement="hero"><a class="button-primary" href="/x/">Go</a></div></main>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		expect( calls[ 0 ].input.input.placement ).toBe( 'hero' );
	} );

	it( 'strips query string and fragment from dest', () => {
		document.body.innerHTML =
			'<a class="button-primary" href="https://open.spotify.com/artist/123?utm_source=x#top">Listen</a>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		const ctaCall = calls.find( ( c ) => c.endpoint === CTA_ENDPOINT );
		expect( ctaCall.input.input.dest ).toBe(
			'open.spotify.com/artist/123'
		);
	} );

	function clickCta( selector ) {
		document
			.querySelector( selector )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
	}

	function ctaInputs( calls ) {
		return calls
			.filter( ( c ) => c.endpoint === CTA_ENDPOINT )
			.map( ( c ) => c.input.input );
	}

	it( 'labels a tracked form from its submit button, never the form text', () => {
		document.body.innerHTML = `<main><form data-ec-track="events_submission_form">
			<label>Your Name * <input name="name" value="Jane"></label>
			<p>Submitting as authenticsoundmanagement Have a flyer?</p>
			<button type="submit"><span>Send Submission</span></button>
		</form></main>`;
		const calls = loadTracker( baseConfig );
		document
			.querySelector( 'form' )
			.addEventListener( 'submit', ( e ) => e.preventDefault() );

		clickCta( 'button span' );
		clickCta( 'p' );
		clickCta( 'input' );

		const inputs = ctaInputs( calls );
		// Only the button click is attributable; text/field clicks inside an
		// unnamed container are skipped instead of leaking its text.
		expect( inputs ).toHaveLength( 1 );
		expect( inputs[ 0 ].label ).toBe( 'Send Submission' );
		expect( inputs[ 0 ].cta_override ).toBe( 'events_submission_form' );
	} );

	it( 'resolves a plain inner control inside a tracked container', () => {
		document.body.innerHTML = `<main><div data-ec-track="promo-box">
			<p>Long promo copy that must never be a label.</p>
			<a href="/join/">Join now</a>
		</div></main>`;
		const calls = loadTracker( baseConfig );

		clickCta( 'a' );

		const inputs = ctaInputs( calls );
		expect( inputs ).toHaveLength( 1 );
		expect( inputs[ 0 ].label ).toBe( 'Join now' );
		expect( inputs[ 0 ].dest ).toBe( 'localhost/join/' );
		expect( inputs[ 0 ].cta_override ).toBe( 'promo-box' );
	} );

	it( 'falls back to a container heading or explicit label, not its text', () => {
		document.body.innerHTML = `<main>
			<section data-ec-track="with-heading"><h2>Get updates</h2><p id="a">Body copy here.</p></section>
			<section data-ec-track="with-label" data-ec-track-label="Promo"><h2>Ignored</h2><p id="b">Body.</p></section>
		</main>`;
		const calls = loadTracker( baseConfig );

		clickCta( '#a' );
		clickCta( '#b' );

		expect( ctaInputs( calls ).map( ( i ) => i.label ) ).toEqual( [
			'Get updates',
			'Promo',
		] );
	} );

	it( 'labels a card link from its heading, not the whole card', () => {
		document.body.innerHTML = `<main><a class="power-network-card" href="/artists/" data-ec-track="power-artist">
			<h3>Artist Platform</h3>
			<p>115 artist profiles</p>
			<p>A free link page and profile for every artist.</p>
			<span>Explore</span>
		</a></main>`;
		const calls = loadTracker( baseConfig );

		clickCta( 'a p' );

		const inputs = ctaInputs( calls );
		expect( inputs ).toHaveLength( 1 );
		expect( inputs[ 0 ].label ).toBe( 'Artist Platform' );
		expect( inputs[ 0 ].cta_override ).toBe( 'power-artist' );
	} );

	it( 'prefers data-ec-track-label, then aria-label, on a control', () => {
		document.body.innerHTML = `
			<button id="x" data-ec-track="a" data-ec-track-label="Explicit" aria-label="Aria">Text</button>
			<button id="y" data-ec-track="b" aria-label="Close dialog">×</button>`;
		const calls = loadTracker( baseConfig );

		clickCta( '#x' );
		clickCta( '#y' );

		expect( ctaInputs( calls ).map( ( i ) => i.label ) ).toEqual( [
			'Explicit',
			'Close dialog',
		] );
	} );

	it( 'never leaks newsletter aria-live status copy into the label', () => {
		document.body.innerHTML = `<main><form data-newsletter-form data-ec-track="newsletter-navigation">
			<input type="email" name="email" value="reader@example.test" aria-label="Email address">
			<button type="submit" class="button-secondary">Subscribe<span aria-live="polite">Subscribing...</span></button>
			<p data-newsletter-feedback class="notice" aria-live="polite">Processed 1 emails: 1 subscribed, 0 failed</p>
		</form></main>`;
		const calls = loadTracker( baseConfig );
		document
			.querySelector( 'form' )
			.addEventListener( 'submit', ( e ) => e.preventDefault() );

		clickCta( 'button' );
		clickCta( '[data-newsletter-feedback]' );
		clickCta( 'input' );

		const inputs = ctaInputs( calls );
		expect( inputs ).toHaveLength( 1 );
		expect( inputs[ 0 ].label ).toBe( 'Subscribe' );
		expect( inputs[ 0 ].cta_override ).toBe( 'newsletter-navigation' );
		expect( JSON.stringify( calls ) ).not.toContain( 'reader@example' );
		expect( JSON.stringify( calls ) ).not.toContain( 'Subscribing' );
	} );

	it( 'does not inherit an "off" container id onto a control', () => {
		document.body.innerHTML =
			'<div data-ec-track="off"><a class="button-primary" href="/x/">Go</a></div>';
		const calls = loadTracker( baseConfig );

		clickCta( 'a' );

		const inputs = ctaInputs( calls );
		expect( inputs ).toHaveLength( 1 );
		expect( inputs[ 0 ].label ).toBe( 'Go' );
		expect( inputs[ 0 ].cta_override ).toBeUndefined();
	} );

	it( 'caps labels at 80 characters', () => {
		document.body.innerHTML = `<button data-ec-track="long">${ 'x'.repeat(
			200
		) }</button>`;
		const calls = loadTracker( baseConfig );

		clickCta( 'button' );

		expect( ctaInputs( calls )[ 0 ].label ).toHaveLength( 80 );
	} );

	it( 'can fire both outbound_click and cta_click for one off-network button click', () => {
		document.body.innerHTML =
			'<a class="button-primary" href="https://open.spotify.com/artist/123">Listen</a>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		expect( calls.some( ( c ) => c.endpoint === OUTBOUND_ENDPOINT ) ).toBe(
			true
		);
		expect( calls.some( ( c ) => c.endpoint === CTA_ENDPOINT ) ).toBe(
			true
		);
	} );
} );

describe( 'form_submit', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		window.history.pushState( {}, '', '/' );
		HTMLFormElement.prototype.submit = jest.fn();
	} );

	afterEach( () => {
		delete global.ecOutboundTracking;
		jest.restoreAllMocks();
	} );

	it( 'names the form from data-ec-track, then id, then name', () => {
		document.body.innerHTML =
			'<footer><form id="fallback-id" data-ec-track="newsletter-signup"></form></footer>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'form' )
			.dispatchEvent( new Event( 'submit', { bubbles: true } ) );

		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ].endpoint ).toBe( FORM_ENDPOINT );
		expect( calls[ 0 ].input.input ).toEqual( {
			form: 'newsletter-signup',
			placement: 'footer',
			route: 'singular',
			source_url: 'http://localhost/',
		} );
	} );

	it( 'falls back to id when data-ec-track is absent', () => {
		document.body.innerHTML = '<form id="newsletter-form"></form>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'form' )
			.dispatchEvent( new Event( 'submit', { bubbles: true } ) );

		expect( calls[ 0 ].input.input.form ).toBe( 'newsletter-form' );
	} );

	it( 'falls back to name when id and data-ec-track are absent', () => {
		document.body.innerHTML = '<form name="newsletter-name"></form>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'form' )
			.dispatchEvent( new Event( 'submit', { bubbles: true } ) );

		expect( calls[ 0 ].input.input.form ).toBe( 'newsletter-name' );
	} );

	it( 'never emits when the form has no identifiable name', () => {
		document.body.innerHTML = '<form></form>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'form' )
			.dispatchEvent( new Event( 'submit', { bubbles: true } ) );

		expect( calls ).toHaveLength( 0 );
	} );

	it( 'suppresses tracking when data-ec-track is "off"', () => {
		document.body.innerHTML = '<form id="x" data-ec-track="off"></form>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'form' )
			.dispatchEvent( new Event( 'submit', { bubbles: true } ) );

		expect( calls ).toHaveLength( 0 );
	} );

	it( 'never includes any field value in the payload', () => {
		document.body.innerHTML =
			'<form id="newsletter"><input name="email" value="reader@example.test" /></form>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'form' )
			.dispatchEvent( new Event( 'submit', { bubbles: true } ) );

		const serialized = JSON.stringify( calls[ 0 ].input );
		expect( serialized ).not.toContain( 'reader@example.test' );
		expect( serialized ).not.toContain( 'email' );
	} );
} );

describe( 'network_click', () => {
	beforeEach( () => {
		window.history.pushState( {}, '', '/story/?private=yes#top' );
	} );

	afterEach( () => {
		delete global.ecOutboundTracking;
		jest.restoreAllMocks();
	} );

	it( 'records exactly one cross-network click with path-only attribution', () => {
		document.body.innerHTML =
			'<header data-ec-track-placement="site-menu"><a href="https://community.extrachill.com/recent/?secret=x#top"><span> Recent   activity </span></a></header>';
		const calls = loadTracker( baseConfig );
		document
			.querySelector( 'span' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		expect( calls ).toEqual( [
			{
				endpoint: NETWORK_ENDPOINT,
				input: {
					input: {
						dest_host: 'community.extrachill.com',
						dest_path: '/recent/',
						label: 'Recent activity',
						placement: 'site-menu',
						route: 'singular',
						source_url: 'http://localhost/story/',
					},
				},
			},
		] );
	} );

	it.each( [
		'<a href="/same/">Same site</a>',
		'<a href="https://tickets.example/show/">Off network</a>',
		'<a data-ec-track="menu" href="https://community.extrachill.com/">Tracked</a>',
		'<a data-ec-track="off" href="https://community.extrachill.com/">Opt out</a>',
		'<a class="button-secondary" href="https://community.extrachill.com/">CTA</a>',
		'<a class="ec-cross-site-link" href="https://community.extrachill.com/">Bridge</a>',
	] )( 'does not attribute excluded link %s', ( markup ) => {
		document.body.innerHTML = markup;
		const calls = loadTracker( baseConfig );
		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		expect(
			calls.filter( ( c ) => c.endpoint === NETWORK_ENDPOINT )
		).toHaveLength( 0 );
	} );

	it( 'uses the nearest landmark and works without the outbound endpoint', () => {
		document.body.innerHTML =
			'<footer><nav><a href="https://extrachill.com/">Home</a></nav></footer>';
		const calls = loadTracker( { ...baseConfig, endpoint: undefined } );
		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		expect( calls ).toHaveLength( 1 );
		expect( calls[ 0 ].input.input.placement ).toBe( 'nav' );
	} );
} );

describe( 'content_link_click', () => {
	const CONTENT_ENDPOINT =
		'/wp-json/wp-abilities/v1/abilities/extrachill/track-content-link-click/run';
	const contentConfig = {
		...baseConfig,
		contentEndpoint: CONTENT_ENDPOINT,
		postId: 42,
		proof: 'abc123',
	};

	beforeEach( () => {
		window.history.pushState( {}, '', '/story/?private=yes#top' );
	} );

	afterEach( () => {
		delete global.ecOutboundTracking;
		jest.restoreAllMocks();
	} );

	function contentCalls( calls ) {
		return calls.filter( ( c ) => c.endpoint === CONTENT_ENDPOINT );
	}

	it( 'records a same-site crosslink in the post body with the proven post', () => {
		document.body.innerHTML =
			'<div class="entry-content"><p><a href="/other-story/?utm=x#h"><em> Other   story </em></a></p></div>';
		const calls = loadTracker( contentConfig );
		document
			.querySelector( 'em' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		expect( calls ).toEqual( [
			{
				endpoint: CONTENT_ENDPOINT,
				input: {
					input: {
						post_id: 42,
						proof: 'abc123',
						dest_host: 'localhost',
						dest_path: '/other-story/',
						label: 'Other story',
						source_url: 'http://localhost/story/',
					},
				},
			},
		] );
	} );

	it( 'fires alongside network_click for a cross-site link in the body', () => {
		document.body.innerHTML =
			'<div class="entry-content"><a href="https://artist.extrachill.com/artists/grateful-dead">Grateful Dead</a></div>';
		const calls = loadTracker( contentConfig );
		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		expect( calls.map( ( c ) => c.endpoint ).sort() ).toEqual(
			[ CONTENT_ENDPOINT, NETWORK_ENDPOINT ].sort()
		);
		expect( contentCalls( calls )[ 0 ].input.input.dest_host ).toBe(
			'artist.extrachill.com'
		);
	} );

	it.each( [
		[
			'outside the post body',
			'<nav><a href="/other-story/">Nav</a></nav>',
		],
		[
			'off network',
			'<div class="entry-content"><a href="https://tickets.example/show/">Tickets</a></div>',
		],
		[
			'a same-host REST redirect (ticket button)',
			'<div class="entry-content"><a class="button-primary" href="/wp-json/extrachill/v1/events/tickets/5/go">Get Tickets</a></div>',
		],
		[
			'a rest_route query destination',
			'<div class="entry-content"><a href="/?rest_route=/extrachill/v1/events/tickets/5/go">Get Tickets</a></div>',
		],
		[
			'same-page fragment',
			'<div class="entry-content"><a href="#section-2">Jump</a></div>',
		],
		[
			'opted out',
			'<div class="entry-content"><a data-ec-track="off" href="/other-story/">Off</a></div>',
		],
		[
			'editable',
			'<div class="entry-content" contenteditable="true"><a href="/other-story/">Edit</a></div>',
		],
	] )( 'does not record a link %s', ( _label, markup ) => {
		document.body.innerHTML = markup;
		const calls = loadTracker( contentConfig );
		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		expect( contentCalls( calls ) ).toHaveLength( 0 );
	} );

	it( 'stays silent off singular pages, where no proof is rendered', () => {
		document.body.innerHTML =
			'<div class="entry-content"><a href="/other-story/">Other</a></div>';
		const calls = loadTracker( { ...baseConfig, route: 'archive' } );
		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );
		expect( calls ).toHaveLength( 0 );
	} );
} );

describe( 'outbound_click regression', () => {
	beforeEach( () => {
		document.body.innerHTML = '';
		window.history.pushState( {}, '', '/story/' );
	} );

	afterEach( () => {
		delete global.ecOutboundTracking;
		jest.restoreAllMocks();
	} );

	it( 'still ignores network-host anchors', () => {
		document.body.innerHTML =
			'<a href="https://extrachill.com/other-post/">Related</a>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		expect( calls.some( ( c ) => c.endpoint === OUTBOUND_ENDPOINT ) ).toBe(
			false
		);
	} );

	it( 'still records an off-network anchor click unchanged', () => {
		document.body.innerHTML =
			'<a href="https://tickets.example/show/?ref=x#top">Tickets</a>';
		const calls = loadTracker( baseConfig );

		document
			.querySelector( 'a' )
			.dispatchEvent( new MouseEvent( 'click', { bubbles: true } ) );

		const outboundCalls = calls.filter(
			( c ) => c.endpoint === OUTBOUND_ENDPOINT
		);
		expect( outboundCalls ).toHaveLength( 1 );
		expect( outboundCalls[ 0 ].input ).toEqual( {
			click_type: 'outbound',
			source_url: 'http://localhost/story/',
			destination_url: 'https://tickets.example/show/',
			dest_host: 'tickets.example',
		} );
	} );
} );
