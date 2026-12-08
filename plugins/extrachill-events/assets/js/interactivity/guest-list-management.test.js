/**
 * `extrachill/events` guest-list-management piece (extrachill#2030): copy a
 * share link, confirm before a removal submits, open a host screen section
 * from the action row (extrachill#2185), find a name on the door list, and
 * add an owner-approved walk-up from the no-match state (extrachill#2392).
 */
/* global beforeEach, describe, expect, it, jest */

jest.mock(
	'@wordpress/interactivity',
	() => ( {
		store: ( namespace, definition ) => definition,
		getContext: () => global.__ecContext,
		getElement: () => ( { ref: global.__ecElement } ),
	} ),
	{ virtual: true }
);

/**
 * Internal dependencies
 */
const {
	closeDoorNames,
	editDistance,
	foldName,
	matchingDoorGroups,
	walkUpName,
	countWalkUpIn,
	nameKey,
	state,
	actions,
} = require( './guest-list-management' );

describe( 'copy share link', () => {
	let input;

	beforeEach( () => {
		document.body.innerHTML = `
			<div data-guest-list-share>
				<input type="url" readonly value="https://events.extrachill.com/show/guest-list/">
				<button type="button" data-copy-guest-list>Copy</button>
				<p data-copy-status role="status"></p>
			</div>`;
		input = document.querySelector( 'input' );
		global.__ecElement = document.querySelector( 'button' );
		state.guestListManagement = {
			copied: 'Share link copied.',
			copyHint: 'Select and copy the link above.',
		};
	} );

	it( 'copies the link and confirms it', async () => {
		const writeText = jest.fn( () => Promise.resolve() );
		Object.defineProperty( window.navigator, 'clipboard', {
			value: { writeText },
			configurable: true,
		} );
		const context = { copyStatus: '' };
		global.__ecContext = context;

		await actions.copyShareLink();

		expect( writeText ).toHaveBeenCalledWith(
			'https://events.extrachill.com/show/guest-list/'
		);
		expect( context.copyStatus ).toBe( 'Share link copied.' );
	} );

	it( 'selects the link with a hint when the clipboard is unavailable', async () => {
		Object.defineProperty( window.navigator, 'clipboard', {
			value: {
				writeText: () => Promise.reject( new Error( 'denied' ) ),
			},
			configurable: true,
		} );
		const select = jest.spyOn( input, 'select' );
		const context = { copyStatus: '' };
		global.__ecContext = context;

		await actions.copyShareLink();

		expect( document.activeElement ).toBe( input );
		expect( select ).toHaveBeenCalled();
		expect( context.copyStatus ).toBe( 'Select and copy the link above.' );
	} );
} );

describe( 'confirm before submit', () => {
	beforeEach( () => {
		document.body.innerHTML =
			'<form data-confirm="Take Sam off the guest list?"></form>';
		global.__ecElement = document.querySelector( 'form' );
	} );

	it( 'submits when the host confirms', () => {
		window.confirm = jest.fn( () => true );
		const event = { preventDefault: jest.fn() };

		actions.confirmSubmit( event );

		expect( window.confirm ).toHaveBeenCalledWith(
			'Take Sam off the guest list?'
		);
		expect( event.preventDefault ).not.toHaveBeenCalled();
	} );

	it( 'stops the submit when the host cancels', () => {
		window.confirm = jest.fn( () => false );
		const event = { preventDefault: jest.fn() };

		actions.confirmSubmit( event );

		expect( event.preventDefault ).toHaveBeenCalled();
	} );
} );

describe( 'open a host screen section', () => {
	beforeEach( () => {
		document.body.innerHTML =
			'<a href="#ec-import-list">Import list</a>' +
			'<details id="ec-import-list"><summary>Import list</summary></details>' +
			'<a href="#ec-guest-list-parties">Bands</a>' +
			'<details id="ec-manage-staffing"><summary>Manage staffing</summary><div id="ec-guest-list-parties"></div></details>' +
			'<a href="https://example.com/">Elsewhere</a>';
	} );

	it( 'opens the section around a link target inside it', () => {
		global.__ecElement = document.querySelector(
			'a[href="#ec-guest-list-parties"]'
		);

		actions.openHostSection();

		expect( document.getElementById( 'ec-manage-staffing' ).open ).toBe(
			true
		);
	} );

	it( 'opens the collapsible the action row link points at', () => {
		global.__ecElement = document.querySelector(
			'a[href="#ec-import-list"]'
		);

		actions.openHostSection();

		expect( document.getElementById( 'ec-import-list' ).open ).toBe( true );
	} );

	it( 'ignores links that are not in-page', () => {
		global.__ecElement = document.querySelector(
			'a[href="https://example.com/"]'
		);

		actions.openHostSection();

		expect( document.getElementById( 'ec-import-list' ).open ).toBe(
			false
		);
	} );
} );

describe( 'find a name', () => {
	let input;

	function filter( value, context ) {
		input.value = value;
		global.__ecContext = context;
		actions.filterDoorList( { target: input } );
	}

	function rowDisplay( context, group ) {
		global.__ecContext = { ...context, doorGroup: group };
		return state.doorRowDisplay;
	}

	beforeEach( () => {
		document.body.innerHTML = `
			<input type="search" data-door-list-filter data-no-match="Not on the list" aria-controls="rows">
			<ul id="rows">
				<li class="ec-door-list__row" data-door-group="party-1"><span class="ec-door-list__name">José Ramírez</span></li>
				<li class="ec-door-list__row" data-door-group="party-1"><span class="ec-door-list__name">José Ramírez +1</span></li>
				<li class="ec-door-list__row" data-door-group="ec-door-row-2"><span class="ec-door-list__name"><span aria-hidden="true"><svg aria-hidden="true"><path d="M4 12.5l5 5L20 6.5"></path></svg></span> Pat   Smith</span></li>
			</ul>`;
		input = document.querySelector( 'input' );
	} );

	it( 'folds accents, case and spacing', () => {
		expect( foldName( '  JOSÉ   Ramírez ' ) ).toBe( 'jose ramirez' );
		expect(
			matchingDoorGroups(
				[
					{ group: 'a', name: 'Sam' },
					{ group: 'b', name: 'Pat' },
				],
				''
			)
		).toEqual( [ 'a', 'b' ] );
	} );

	it( 'keeps a whole party visible when any of its names match', () => {
		const context = {
			doorQuery: '',
			doorVisible: [],
			doorFilterStatus: '',
		};

		filter( 'jose', context );

		expect( context.doorQuery ).toBe( 'jose' );
		expect( context.doorVisible ).toEqual( [ 'party-1' ] );
		expect( context.doorFilterStatus ).toBe( '' );
		expect( rowDisplay( context, 'party-1' ) ).toBeNull();
		expect( rowDisplay( context, 'ec-door-row-2' ) ).toBe( 'none' );
	} );

	it( 'matches across collapsed spaces and ignores the check mark', () => {
		const context = { doorQuery: '', doorVisible: [] };

		filter( 'PAT SMITH', context );

		expect( context.doorVisible ).toEqual( [ 'ec-door-row-2' ] );
	} );

	it( 'announces when nothing matches', () => {
		const context = { doorQuery: '', doorVisible: [] };

		filter( 'zzz', context );

		expect( context.doorVisible ).toEqual( [] );
		expect( context.doorFilterStatus ).toBe( 'Not on the list' );
		expect( rowDisplay( context, 'party-1' ) ).toBe( 'none' );
	} );

	it( 'says Not on the list without a no-match message on the input (extrachill#2387)', () => {
		input.removeAttribute( 'data-no-match' );
		const context = { doorQuery: '', doorVisible: [] };

		filter( 'nobody', context );

		expect( context.doorFilterStatus ).toBe( 'Not on the list' );
	} );

	it( 'matches the name only, never the ALREADY IN line (extrachill#2387)', () => {
		document
			.querySelector( '[data-door-group="ec-door-row-2"]' )
			.insertAdjacentHTML(
				'beforeend',
				'<p class="notice notice-success" data-door-already-in><strong>ALREADY IN</strong> <span>Checked in 10:42 pm · Wholly Ticket</span></p>'
			);
		const context = { doorQuery: '', doorVisible: [] };

		filter( 'wholly', context );
		expect( context.doorVisible ).toEqual( [] );
		expect( context.doorFilterStatus ).toBe( 'Not on the list' );

		filter( 'pat', context );
		expect( context.doorVisible ).toEqual( [ 'ec-door-row-2' ] );
		expect( context.doorFilterStatus ).toBe( '' );
	} );

	it( 'shows every row again once the query is cleared', () => {
		const context = { doorQuery: '', doorVisible: [] };
		filter( 'zzz', context );

		filter( '   ', context );

		expect( context.doorQuery ).toBe( '' );
		expect( context.doorFilterStatus ).toBe( '' );
		expect( rowDisplay( context, 'party-1' ) ).toBeNull();
		expect( rowDisplay( context, 'ec-door-row-2' ) ).toBeNull();
	} );

	it( 'does nothing when the controlled list is missing', () => {
		input.setAttribute( 'aria-controls', 'missing' );
		const context = { doorQuery: 'keep', doorVisible: [ 'x' ] };

		filter( 'pat', context );

		expect( context ).toEqual( {
			doorQuery: 'keep',
			doorVisible: [ 'x' ],
		} );
	} );
} );

describe( 'find a name: punctuation and close names (extrachill#2388)', () => {
	let input;

	function filter( value ) {
		input.value = value;
		global.__ecContext = { doorQuery: '', doorVisible: [] };
		actions.filterDoorList( { target: input } );
		return global.__ecContext;
	}

	beforeEach( () => {
		document.body.innerHTML = `
			<input type="search" data-door-list-filter data-no-match="No names match." data-close-name="Not on the list. Close name: %s (different spelling)" aria-controls="rows">
			<ul id="rows">
				<li class="ec-door-list__row" data-door-group="g-obrien"><span class="ec-door-list__name">Pat O'Brien</span></li>
				<li class="ec-door-list__row" data-door-group="g-sam"><span class="ec-door-list__name">Sam Rivera</span></li>
				<li class="ec-door-list__row" data-door-group="g-sam"><span class="ec-door-list__name">Sam Rivera +1</span></li>
				<li class="ec-door-list__row" data-door-group="g-mj"><span class="ec-door-list__name">Mary-Jane Watts</span></li>
			</ul>`;
		input = document.querySelector( 'input' );
	} );

	it( 'treats curly, straight and backtick apostrophes and hyphens the same', () => {
		expect( foldName( 'O’Brien' ) ).toBe( 'obrien' );
		expect( foldName( 'O‘Brien' ) ).toBe( 'obrien' );
		expect( foldName( "O'Brien" ) ).toBe( 'obrien' );
		expect( foldName( 'O`Brien' ) ).toBe( 'obrien' );
		expect( foldName( 'Mary-Jane' ) ).toBe( foldName( 'Mary–Jane' ) );
		expect( nameKey( 'Mary-Jane  Watts.' ) ).toBe( 'maryjanewatts' );
	} );

	it.each( [ 'o’brien', "o'brien", 'obrien', 'O‘BRIEN', 'pat obrien' ] )(
		'finds O\'Brien from "%s"',
		( query ) => {
			const context = filter( query );
			expect( context.doorVisible ).toEqual( [ 'g-obrien' ] );
			expect( context.doorFilterStatus ).toBe( '' );
		}
	);

	it( 'ignores hyphens and spaces in hyphenated names', () => {
		expect( filter( 'mary jane' ).doorVisible ).toEqual( [ 'g-mj' ] );
		expect( filter( 'maryjane' ).doorVisible ).toEqual( [ 'g-mj' ] );
	} );

	it( 'names a close spelling as a different name, never a match', () => {
		const context = filter( 'Sam Rivra' );

		expect( context.doorVisible ).toEqual( [] );
		expect( context.doorFilterStatus ).toBe(
			'Not on the list. Close name: Sam Rivera (different spelling)'
		);
		global.__ecContext = { ...context, doorGroup: 'g-sam' };
		expect( state.doorRowDisplay ).toBe( 'none' );
	} );

	it( 'finds a close surname on its own', () => {
		expect( filter( 'rivere' ).doorFilterStatus ).toBe(
			'Not on the list. Close name: Sam Rivera (different spelling)'
		);
	} );

	it( 'says no names match when nothing is close', () => {
		expect( filter( 'zzzzzz' ).doorFilterStatus ).toBe( 'No names match.' );
		// Short queries are too loose to suggest a name.
		expect( filter( 'sax' ).doorFilterStatus ).toBe( 'No names match.' );
	} );

	it( 'falls back to no match without a close-name message', () => {
		input.removeAttribute( 'data-close-name' );
		expect( filter( 'Sam Rivra' ).doorFilterStatus ).toBe(
			'No names match.'
		);
	} );

	it( 'measures edit distance and limits close names by query length', () => {
		expect( editDistance( 'samrivra', 'samrivera', 2 ) ).toBe( 1 );
		expect( editDistance( 'kitten', 'sitting', 2 ) ).toBe( 3 );
		const rows = [
			{ group: 'a', name: 'Sam Rivera' },
			{ group: 'b', name: 'Sam Rivera +1' },
			{ group: 'c', name: 'Sam Riviera' },
			{ group: 'd', name: 'Pam Rivers' },
		];
		expect( closeDoorNames( rows, 'sam rivra' ) ).toEqual( [
			'Sam Rivera',
			'Sam Riviera',
		] );
		expect( closeDoorNames( rows, 'sam' ) ).toEqual( [] );
	} );
} );

describe( 'find a name across list sections', () => {
	let input;
	let guests;
	let wholy;

	function filter( value ) {
		input.value = value;
		global.__ecContext = { doorQuery: '', doorVisible: [] };
		actions.filterDoorList( { target: input } );
	}

	beforeEach( () => {
		document.body.innerHTML = `
			<input type="search" data-door-list-filter data-no-match="Not on the list" aria-controls="rows">
			<div id="rows">
				<details open data-door-section="s0">
					<summary>Guest list (1)</summary>
					<ul><li class="ec-door-list__row" data-door-group="s0-0"><span class="ec-door-list__name">Amy</span></li></ul>
				</details>
				<details data-door-section="s1">
					<summary>WholyTickets (1)</summary>
					<ul><li class="ec-door-list__row" data-door-group="s1-0"><span class="ec-door-list__name">Zed</span></li></ul>
				</details>
			</div>`;
		input = document.querySelector( 'input' );
		[ guests, wholy ] = document.querySelectorAll( 'details' );
	} );

	it( 'searches every list, opening matches and hiding the rest', () => {
		filter( 'zed' );

		expect( global.__ecContext.doorVisible ).toEqual( [ 's1-0' ] );
		expect( wholy.open ).toBe( true );
		expect( wholy.hidden ).toBe( false );
		expect( guests.hidden ).toBe( true );
	} );

	it( 'shows every section again once the query is cleared', () => {
		filter( 'zed' );
		filter( '' );

		expect( guests.hidden ).toBe( false );
		expect( wholy.hidden ).toBe( false );
	} );
} );

describe( 'door walk-up', () => {
	let input;
	let button;
	let context;

	function filter( value ) {
		input.value = value;
		global.__ecContext = context;
		actions.filterDoorList( { target: input } );
	}

	function respond( ok, body ) {
		window.fetch = jest.fn( () =>
			Promise.resolve( {
				ok,
				json: () => Promise.resolve( body ),
			} )
		);
	}

	beforeEach( () => {
		document.body.innerHTML = `
			<div id="ec-guest-list-door" data-event-id="77">
				<header>
					<strong data-door-count="all" data-in="1" data-total="3">1 of 3 in</strong>
					<input type="search" data-door-list-filter data-no-match="No names match." aria-controls="rows">
					<button type="button" hidden data-door-walk-up data-walk-up-label="Add &quot;%s&quot; and check in"></button>
				</header>
				<div id="rows">
					<details open data-door-section="s0">
						<summary>Guest list</summary>
						<ul><li class="ec-door-list__row" data-door-group="s0-0"><span class="ec-door-list__name">Amy</span></li></ul>
					</details>
				</div>
			</div>`;
		input = document.querySelector( 'input' );
		button = document.querySelector( '[data-door-walk-up]' );
		global.__ecElement = button;
		context = {
			eventId: 77,
			doorQuery: '',
			doorVisible: [],
			doorFilterStatus: '',
			canWalkUp: true,
			doorWalkUpName: '',
			doorWalkUpLabel: '',
			doorWalkUpBusy: false,
			doorWalkUpDone: false,
			doorWalkUpError: false,
			doorWalkUpMessage: '',
		};
		state.rsvpPass = {
			restRoot: 'https://events.example/wp-json/',
			nonce: 'n0nce',
			text: { groupCount: '%1$d of %2$d in' },
		};
		state.guestListManagement = {
			walkUpDone: 'Checked in: %s (walk-up)',
			walkUpRetry: 'Could not add that name. Try again.',
		};
	} );

	it( 'offers the typed name only when nothing matches', () => {
		expect( walkUpName( '  Walk   Up Wendy ', 0 ) ).toBe( 'Walk Up Wendy' );
		expect( walkUpName( 'Amy', 1 ) ).toBe( '' );
		expect( walkUpName( '   ', 0 ) ).toBe( '' );

		filter( 'am' );
		expect( context.doorWalkUpName ).toBe( '' );
		expect( context.doorWalkUpLabel ).toBe( '' );

		filter( 'Walk Up Wendy' );
		expect( context.doorFilterStatus ).toBe( 'No names match.' );
		expect( context.doorWalkUpName ).toBe( 'Walk Up Wendy' );
		expect( context.doorWalkUpLabel ).toBe(
			'Add "Walk Up Wendy" and check in'
		);

		filter( '' );
		expect( context.doorWalkUpName ).toBe( '' );
	} );

	it( 'never offers a walk-up to door staff: only Not on the list (extrachill#2408)', async () => {
		context.canWalkUp = false;
		respond( true, {} );

		filter( 'Walk Up Wendy' );
		expect( context.doorFilterStatus ).toBe( 'No names match.' );
		expect( context.doorWalkUpName ).toBe( '' );
		expect( context.doorWalkUpLabel ).toBe( '' );

		// Even with a name forced into context, the tap posts nothing.
		context.doorWalkUpName = 'Walk Up Wendy';
		global.__ecContext = context;
		await actions.addDoorWalkUp();
		expect( window.fetch ).not.toHaveBeenCalled();
	} );

	it( 'adds and checks in the walk-up in one tap, then clears for the next person', async () => {
		respond( true, {
			code: 'WALK1',
			name: 'Walk Up Wendy',
			walk_up: true,
			checked_in: true,
		} );
		filter( 'Walk Up Wendy' );
		global.__ecContext = context;

		await actions.addDoorWalkUp();

		expect( window.fetch ).toHaveBeenCalledTimes( 1 );
		const [ url, options ] = window.fetch.mock.calls[ 0 ];
		expect( url ).toBe(
			'https://events.example/wp-json/wp-abilities/v1/abilities/extrachill/add-guest-list-name/run'
		);
		expect( options.method ).toBe( 'POST' );
		expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'n0nce' );
		expect( JSON.parse( options.body ) ).toEqual( {
			input: { event_id: 77, name: 'Walk Up Wendy', walk_up: true },
		} );

		expect( context.doorWalkUpDone ).toBe( true );
		expect( context.doorWalkUpError ).toBe( false );
		expect( context.doorWalkUpMessage ).toBe(
			'Checked in: Walk Up Wendy (walk-up)'
		);
		expect( context.doorWalkUpBusy ).toBe( false );
		expect( context.doorWalkUpName ).toBe( '' );
		expect( context.doorQuery ).toBe( '' );
		expect( context.doorFilterStatus ).toBe( '' );
		expect( input.value ).toBe( '' );
		expect( document.querySelector( '[data-door-section]' ).hidden ).toBe(
			false
		);

		const count = document.querySelector( '[data-door-count="all"]' );
		expect( count.textContent ).toBe( '2 of 4 in' );
		expect( count.getAttribute( 'data-in' ) ).toBe( '2' );
		expect( count.getAttribute( 'data-total' ) ).toBe( '4' );
	} );

	it( 'shows the error and keeps the name for another tap when the add fails', async () => {
		respond( false, {
			code: 'event_door_list_forbidden',
			message: "You are not authorized to manage this event's door list.",
		} );
		filter( 'Walk Up Wendy' );
		global.__ecContext = context;

		await actions.addDoorWalkUp();

		expect( context.doorWalkUpError ).toBe( true );
		expect( context.doorWalkUpDone ).toBe( false );
		expect( context.doorWalkUpMessage ).toBe(
			"You are not authorized to manage this event's door list."
		);
		expect( context.doorWalkUpName ).toBe( 'Walk Up Wendy' );
		expect( context.doorWalkUpBusy ).toBe( false );
		expect( input.value ).toBe( 'Walk Up Wendy' );
	} );

	it( 'ignores a second tap while the first is still sending', async () => {
		respond( true, { name: 'Walk Up Wendy' } );
		filter( 'Walk Up Wendy' );
		context.doorWalkUpBusy = true;
		global.__ecContext = context;

		await actions.addDoorWalkUp();

		expect( window.fetch ).not.toHaveBeenCalled();
	} );

	it( 'counts the walk-up in on the sticky header', () => {
		countWalkUpIn(
			document.getElementById( 'ec-guest-list-door' ),
			'%1$d of %2$d in'
		);
		expect(
			document.querySelector( '[data-door-count="all"]' ).textContent
		).toBe( '2 of 4 in' );
		expect( () => countWalkUpIn( null, '' ) ).not.toThrow();
	} );
} );

describe( "find a name: I'm with the band (extrachill#2389)", () => {
	let input;

	function filter( value ) {
		input.value = value;
		global.__ecContext = { doorQuery: '', doorVisible: [] };
		actions.filterDoorList( { target: input } );
	}

	beforeEach( () => {
		document.body.innerHTML = `
			<input type="search" data-door-list-filter data-no-match="No names match." aria-controls="rows">
			<ul id="rows">
				<li class="ec-door-list__row" data-door-group="g-0" data-door-band="door test band"><span class="ec-door-list__name">Skippy Roadie Ray</span><span class="ec-door-list__status">Door Test Band · <span data-door-count="band" data-door-band="door test band" data-in="0" data-total="8">0 of 8 in</span></span></li>
				<li class="ec-door-list__row" data-door-group="g-1" data-door-band="door test band" data-door-in><span class="ec-door-list__name">Amy Drums</span></li>
				<li class="ec-door-list__row" data-door-group="g-2"><span class="ec-door-list__name">Bandit Lee</span><span class="ec-door-list__status">Added by Door Test Band</span></li>
				<li class="ec-door-list__row" data-door-group="g-3"><span class="ec-door-list__name">Pat Smith</span></li>
			</ul>`;
		input = document.querySelector( 'input' );
	} );

	it( 'reads each row band from data-door-band', () => {
		const { readDoorRows } = require( './guest-list-management' );
		expect(
			readDoorRows( document.getElementById( 'rows' ) ).map(
				( row ) => row.band
			)
		).toEqual( [ 'door test band', 'door test band', '', '' ] );
	} );

	it( "finds every one of the band's guests, checked in or not", () => {
		filter( 'Door Test Band' );

		expect( global.__ecContext.doorVisible ).toEqual( [ 'g-0', 'g-1' ] );
		expect( global.__ecContext.doorFilterStatus ).toBe( '' );
	} );

	it( 'matches part of the band name, case and accent blind', () => {
		filter( 'TEST BÁND' );
		expect( global.__ecContext.doorVisible ).toEqual( [ 'g-0', 'g-1' ] );
	} );

	it( 'still finds names, and does not match other source lines', () => {
		filter( 'band' );
		expect( global.__ecContext.doorVisible ).toEqual( [
			'g-0',
			'g-1',
			'g-2',
		] );

		filter( 'pat' );
		expect( global.__ecContext.doorVisible ).toEqual( [ 'g-3' ] );
	} );

	it( 'matchingDoorGroups ignores a missing band', () => {
		expect(
			matchingDoorGroups(
				[
					{ group: 'a', name: 'Sam', band: 'slim soul' },
					{ group: 'b', name: 'Pat' },
				],
				'soul'
			)
		).toEqual( [ 'a' ] );
	} );
} );
