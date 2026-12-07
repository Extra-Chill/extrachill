import React from 'react';
import fs from 'fs';
import path from 'path';
import { renderToStaticMarkup } from 'react-dom/server.node';
import WhereToPlayTab, {
	WhereToPlayResults,
} from '../../src/blocks/artist-manager/components/WhereToPlayTab';

jest.mock( '../../src/blocks/shared/api/client', () => ( {
	getWhereToPlay: jest.fn(),
} ) );

const RESULT = {
	reference: { name: 'The Band' },
	city: { name: 'Charleston' },
	venues: [
		{
			name: 'Small Room',
			url: 'https://events.example/venue/small-room/',
			tier: 'bar_gig',
			comparable_bills: 3,
			recent_bills: [
				{
					url: 'https://events.example/e/1/',
					artists: [ 'A', 'B' ],
					date: '2026-01-02',
				},
			],
			promoters: [ 'Promo Co' ],
			action: {
				type: 'inquiry',
				url: 'https://events.example/inquire/',
				label: 'Ask about a date',
				claim_url: '',
			},
		},
		{
			name: 'Big Hall',
			url: 'https://events.example/venue/big-hall/',
			tier: 'concert_hall',
			comparable_bills: 1,
			recent_bills: [],
			promoters: [],
			action: {
				type: 'tell',
				url: 'https://events.example/tell/',
				label: 'Tell this venue',
				claim_url: 'https://events.example/claim/',
			},
		},
	],
	acts: [
		{ name: 'Local Act', url: 'https://events.example/artist/la/', local_support: true },
		{ name: 'No Link Act', url: '', local_support: false },
	],
};

const mount = ( html ) => {
	const container = document.createElement( 'div' );
	container.innerHTML = html;
	return container;
};

test( 'prefills the artist slug and city and keeps both editable', () => {
	const container = mount(
		renderToStaticMarkup(
			<WhereToPlayTab
				prefill={ { artist: 'the-band', city: 'Charleston, SC' } }
				initialResult={ null }
			/>
		)
	);
	const artist = container.querySelector( '#ec-am-wtp-artist' );
	const city = container.querySelector( '#ec-am-wtp-city' );
	expect( artist.value ).toBe( 'the-band' );
	expect( city.value ).toBe( 'Charleston, SC' );
	expect( artist.hasAttribute( 'readonly' ) ).toBe( false );
	expect( city.hasAttribute( 'disabled' ) ).toBe( false );
} );

test( 'renders rooms in the ranker order, then acts to share a bill with', () => {
	const container = mount(
		renderToStaticMarkup( <WhereToPlayResults result={ RESULT } /> )
	);
	const rooms = Array.from( container.querySelectorAll( 'h4 a' ) ).map(
		( a ) => a.textContent
	);
	expect( rooms ).toEqual( [ 'Small Room', 'Big Hall' ] );
	expect( container.textContent ).toContain(
		'Rooms in Charleston that book acts like The Band'
	);
	expect( container.textContent ).toContain( 'Local acts to share a bill with' );
	expect( container.textContent ).toContain( 'Open to local support slots' );
	expect( container.textContent ).toContain( 'Often booked by Promo Co' );
	expect( container.textContent ).not.toMatch( /follower|popular|rank #|top \d/i );
} );

test( 'shows the empty-city notice when no rooms match', () => {
	const container = mount(
		renderToStaticMarkup(
			<WhereToPlayResults
				result={ { ...RESULT, venues: [], acts: [] } }
			/>
		)
	);
	expect( container.querySelector( '.notice.notice-info' ) ).not.toBeNull();
} );

test( 'uses only theme design-system classes', () => {
	const allowed = [
		'button-1',
		'button-2',
		'button-3',
		'button-small',
		'button-medium',
		'button-large',
		'notice',
		'notice-info',
		'notice-success',
		'notice-error',
	];
	const html =
		renderToStaticMarkup( <WhereToPlayResults result={ RESULT } /> ) +
		renderToStaticMarkup(
			<WhereToPlayResults result={ { ...RESULT, venues: [] } } />
		);
	const source = fs.readFileSync(
		path.join(
			__dirname,
			'../../src/blocks/artist-manager/components/WhereToPlayTab.js'
		),
		'utf8'
	);
	const classes = new Set();
	[ ...html.matchAll( /class="([^"]*)"/g ), ...source.matchAll( /className="([^"]*)"/g ) ].forEach(
		( match ) => match[ 1 ].split( /\s+/ ).filter( Boolean ).forEach( ( c ) => classes.add( c ) )
	);
	expect( classes.size ).toBeGreaterThan( 0 );
	expect( [ ...classes ].filter( ( c ) => ! allowed.includes( c ) ) ).toEqual( [] );

	const themeCss = path.join( __dirname, '../../../../themes/extrachill/style.css' );
	if ( fs.existsSync( themeCss ) ) {
		const css = fs.readFileSync( themeCss, 'utf8' );
		classes.forEach( ( c ) => {
			expect( css ).toMatch( new RegExp( `\\.${ c }(?![\\w-])` ) );
		} );
	}
} );

test( 'the manager exposes the tab and honours a tab deep link', () => {
	const view = fs.readFileSync(
		path.join( __dirname, '../../src/blocks/artist-manager/view.js' ),
		'utf8'
	);
	expect( view ).toContain( "{ id: 'where-to-play', label: 'Where to play' }" );
	expect( view ).toContain( 'config.initialTab' );
	expect( view ).toContain( 'selected?.whereToPlay' );
} );
