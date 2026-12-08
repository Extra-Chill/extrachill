/**
 * `extrachill/events` piece: host guest-list tools.
 *
 * Replaces the classic guest list management script (extrachill#2030):
 *
 * - Copy a share / pass / invite link. Each `[data-guest-list-share]`
 *   container is its own root with `{ copyStatus }` context; the copy
 *   messages live in `state.guestListManagement` ({ copied, copyHint }).
 *   When clipboard access fails the link is focused and selected instead.
 * - Confirm before a destructive host form submits (`data-confirm`).
 * - Door list type-to-filter (extrachill#1142): the door list root carries
 *   `{ doorQuery, doorVisible, doorFilterStatus }`, each row
 *   `{ doorGroup }`. A party (a primary and its "+N" rows share a group)
 *   stays visible together when any of its names match. The rows sit in
 *   one collapsible section per list (extrachill#1143); while a query is
 *   typed, a section with a match opens and a section without one hides.
 *   Matching ignores punctuation, so an iPhone's curly apostrophe
 *   (`o’brien`) and `obrien` both find O'Brien. With no match, a name one
 *   or two letters off is named in the status, marked as a different
 *   spelling and never shown as a match (extrachill#2388).
 *   A band guest's row also matches its band's name (`data-door-band`,
 *   extrachill#2389), so "Door Test Band" finds all of the band's guests.
 * - Door walk-up (extrachill#2392): when Find a name matches nobody, the
 *   root context gets `doorWalkUpName` (the name as typed) and
 *   `doorWalkUpLabel` (Add "Name" and check in). One tap
 *   (`actions.addDoorWalkUp`) posts it to extrachill/add-guest-list-name
 *   with `walk_up: true`, which adds the name as a "Walk-up" pass
 *   with the adder's name and checks them in. The door then says
 *   "Checked in: Name (walk-up)", counts one more person in, and clears
 *   the search for the next person in line. No dialog. Only owners and
 *   managers get it (extrachill#2408): with `canWalkUp` false the root
 *   context never offers a name and the server refuses with a 403.
 *   No match sets `doorFilterStatus` to "Not on the list", which the door
 *   shows as a large theme notice (extrachill#2387). Only the name counts
 *   as a match, never a row's ALREADY IN line.
 *
 * Server half: inc/core/interactivity-rsvp-pass.php
 * (extrachill_events_guest_list_management_interactivity()).
 */
/**
 * WordPress dependencies
 */

import { store, getContext, getElement } from '@wordpress/interactivity';

/**
 * Fold a name for matching: no accents, lower case, single spaces, and no
 * apostrophes or hyphens. Straight, curly (iPhone Smart Punctuation) and
 * backtick apostrophes and every hyphen or dash are treated the same, so
 * `O’Brien`, `O'Brien` and `obrien` fold alike.
 *
 * @param {string} value Text.
 * @return {string} Folded text.
 */
export function foldName( value ) {
	return String( value || '' )
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase()
		.replace( /['`\u00b4\u02bb\u02bc\u2018\u2019\u201b\u2032]/g, '' )
		.replace( /[-\u2010-\u2015\u2212]/g, '' )
		.replace( /\s+/g, ' ' )
		.trim();
}

/**
 * Match key: the folded name with only letters and digits, so punctuation
 * and spacing never decide a match.
 *
 * @param {string} value Text.
 * @return {string} Letters and digits only.
 */
export function nameKey( value ) {
	return foldName( value ).replace( /[^\p{L}\p{N}]/gu, '' );
}

/**
 * Groups with at least one name, or the band that added it
 * (extrachill#2389), matching the query. An empty query matches everything.
 *
 * @param {Array<{group: string, name: string, band?: string}>} rows  Door rows.
 * @param {string}                                              query Folded query.
 * @return {string[]} Matching group keys.
 */
export function matchingDoorGroups( rows, query ) {
	const key = nameKey( query );
	const groups = new Set();
	rows.forEach( ( row ) => {
		if (
			'' === key ||
			nameKey( row.name ).includes( key ) ||
			( row.band && nameKey( row.band ).includes( key ) )
		) {
			groups.add( row.group );
		}
	} );
	return [ ...groups ];
}

/**
 * Levenshtein edit distance, giving up once it passes `max`.
 *
 * @param {string} a   First key.
 * @param {string} b   Second key.
 * @param {number} max Largest distance worth knowing.
 * @return {number} Distance, or max + 1 when further.
 */
export function editDistance( a, b, max ) {
	if ( Math.abs( a.length - b.length ) > max ) {
		return max + 1;
	}
	let prev = Array.from( { length: b.length + 1 }, ( _, j ) => j );
	for ( let i = 1; i <= a.length; i++ ) {
		const cur = [ i ];
		let rowMin = i;
		for ( let j = 1; j <= b.length; j++ ) {
			const cost = a[ i - 1 ] === b[ j - 1 ] ? 0 : 1;
			cur[ j ] = Math.min(
				prev[ j ] + 1,
				cur[ j - 1 ] + 1,
				prev[ j - 1 ] + cost
			);
			rowMin = Math.min( rowMin, cur[ j ] );
		}
		if ( rowMin > max ) {
			return max + 1;
		}
		prev = cur;
	}
	return prev[ b.length ];
}

/**
 * Names close to a query that matched nothing: one letter off for a query of
 * four or more letters, two off for eight or more. A query is compared with
 * the whole name and with each word of it. The "+N" of a party row is not
 * part of the name. Closest first, at most three.
 *
 * @param {Array<{group: string, name: string}>} rows  Door rows.
 * @param {string}                               query Folded query.
 * @return {string[]} Close names, as written on the list.
 */
export function closeDoorNames( rows, query ) {
	const key = nameKey( query );
	let max = 0;
	if ( key.length >= 8 ) {
		max = 2;
	} else if ( key.length >= 4 ) {
		max = 1;
	}
	if ( ! max ) {
		return [];
	}
	const found = new Map();
	rows.forEach( ( row ) => {
		const name = String( row.name || '' )
			.replace( /\s*\+\d+\s*$/, '' )
			.replace( /\s+/g, ' ' )
			.trim();
		if ( '' === name ) {
			return;
		}
		const candidates = [ name, ...foldName( name ).split( ' ' ) ];
		const distance = Math.min(
			...candidates.map( ( candidate ) =>
				editDistance( key, nameKey( candidate ), max )
			)
		);
		if ( distance <= max ) {
			const lower = name.toLowerCase();
			if (
				! found.has( lower ) ||
				found.get( lower ).distance > distance
			) {
				found.set( lower, { name, distance } );
			}
		}
	} );
	return [ ...found.values() ]
		.sort( ( a, b ) => a.distance - b.distance )
		.slice( 0, 3 )
		.map( ( entry ) => entry.name );
}

/**
 * Read the door rows (group key, visible name, band) from a list element.
 *
 * @param {Element} list Rows container.
 * @return {Array<{group: string, name: string, band: string}>} Rows.
 */
export function readDoorRows( list ) {
	return Array.from( list.querySelectorAll( '.ec-door-list__row' ) ).map(
		( row, index ) => {
			const nameEl = row.querySelector( '.ec-door-list__name' );
			return {
				group: row.dataset.doorGroup || 'ec-door-row-' + index,
				// The check mark is a text-free SVG, so textContent is the name.
				name: nameEl ? nameEl.textContent : '',
				band: row.dataset.doorBand || '',
			};
		}
	);
}

/**
 * Show only the list sections with a match while a query is typed, opening
 * each one that has a match. An empty query shows every section and leaves
 * open/closed as the host set it.
 *
 * @param {Element}  list    Rows container.
 * @param {string}   query   Folded query.
 * @param {string[]} visible Matching group keys.
 */
export function syncDoorSections( list, query, visible ) {
	list.querySelectorAll( '[data-door-section]' ).forEach( ( section ) => {
		const rows = Array.from(
			section.querySelectorAll( '.ec-door-list__row' )
		);
		const hasMatch = rows.some( ( row ) =>
			visible.includes( row.dataset.doorGroup )
		);
		section.hidden = '' !== query && ! hasMatch;
		if ( '' !== query && hasMatch ) {
			section.open = true;
		}
	} );
}

/**
 * The name to offer as a walk-up: the search as typed, single-spaced, or ''
 * while something matches or nothing is typed.
 *
 * @param {string} value Find a name input value.
 * @param {number} shown Rows the query matched.
 * @return {string} Walk-up name.
 */
export function walkUpName( value, shown ) {
	const name = String( value || '' )
		.replace( /\s+/g, ' ' )
		.trim();
	return shown || '' === name ? '' : name;
}

/**
 * Count one walk-up in on the sticky header: "N of M in" gains one person
 * on both sides.
 *
 * @param {Element|null} root  Door root (`#ec-guest-list-door`).
 * @param {string}       label `%1$d of %2$d in` copy.
 */
export function countWalkUpIn( root, label ) {
	if ( ! root ) {
		return;
	}
	root.querySelectorAll( '[data-door-count="all"]' ).forEach( ( counter ) => {
		const checked =
			( parseInt( counter.getAttribute( 'data-in' ), 10 ) || 0 ) + 1;
		const total =
			( parseInt( counter.getAttribute( 'data-total' ), 10 ) || 0 ) + 1;
		counter.setAttribute( 'data-in', String( checked ) );
		counter.setAttribute( 'data-total', String( total ) );
		counter.textContent = label
			.replace( '%1$d', String( checked ) )
			.replace( '%2$d', String( total ) );
	} );
}

/**
 * POST an ability run with the door's REST root and `wp_rest` nonce
 * (`state.rsvpPass`, printed for the door view).
 *
 * @param {string} ability Ability name under `extrachill/`.
 * @param {Object} input   Ability input.
 * @return {Promise<Object>} Parsed response; rejects with the route's message.
 */
async function runAbility( ability, input ) {
	const config = ( state && state.rsvpPass ) || {};
	const url = new URL(
		( config.restRoot || '/wp-json/' ) +
			'wp-abilities/v1/abilities/extrachill/' +
			ability +
			'/run',
		window.location.href
	);
	const response = await window.fetch( url.toString(), {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			'X-WP-Nonce': config.nonce || '',
			'Content-Type': 'application/json',
		},
		body: JSON.stringify( { input } ),
	} );
	let body = null;
	try {
		body = await response.json();
	} catch {
		body = null;
	}
	if ( ! response.ok ) {
		throw new Error( ( body && body.message ) || '' );
	}
	return body;
}

export const { state, actions } = store( 'extrachill/events', {
	state: {
		/**
		 * Row display: hidden while a query is typed and its group has no
		 * match.
		 *
		 * @return {string|null} `none` or null.
		 */
		get doorRowDisplay() {
			const context = getContext();
			if ( ! context.doorQuery ) {
				return null;
			}
			return ( context.doorVisible || [] ).includes( context.doorGroup )
				? null
				: 'none';
		},
	},
	actions: {
		/**
		 * Copy the container's link; leave it selected when the clipboard
		 * is unavailable.
		 *
		 * @return {Promise<void>} Settles once the status is set.
		 */
		async copyShareLink() {
			const context = getContext();
			const { ref } = getElement();
			const messages = state.guestListManagement || {};
			const container = ref && ref.closest( '[data-guest-list-share]' );
			const input = container ? container.querySelector( 'input' ) : null;
			try {
				await window.navigator.clipboard.writeText( input.value );
				context.copyStatus = messages.copied || '';
			} catch {
				if ( input ) {
					input.focus();
					input.select();
				}
				context.copyStatus = messages.copyHint || '';
			}
		},

		/**
		 * Ask before a host takes someone off the list. A native confirm is
		 * the right guard against a mis-tap at the door.
		 *
		 * @param {SubmitEvent} event Submit event.
		 */
		confirmSubmit( event ) {
			const { ref } = getElement();
			const message = ref ? ref.getAttribute( 'data-confirm' ) : '';
			// eslint-disable-next-line no-alert -- Native confirm, as before.
			if ( ! window.confirm( message ) ) {
				event.preventDefault();
			}
		},

		/**
		 * Section link (e.g. Setup: Ticket setup): open the
		 * collapsible it points at, then let the jump happen. Without
		 * JavaScript the link still jumps to the closed section.
		 */
		openHostSection() {
			const { ref } = getElement();
			const href = ref ? ref.getAttribute( 'href' ) || '' : '';
			if ( ! href.startsWith( '#' ) ) {
				return;
			}
			const target = document.getElementById( href.slice( 1 ) );
			// A link may point inside a section (the Bands line jumps to the
			// band invites in Bands): open the section around it.
			const section =
				target && 'DETAILS' !== target.tagName
					? target.closest( 'details' )
					: target;
			if ( section ) {
				section.open = true;
			}
		},

		/**
		 * Find a name: filter the rows the input controls.
		 *
		 * @param {InputEvent} event Input event.
		 */
		filterDoorList( event ) {
			const input = event.target;
			const list = document.getElementById(
				input.getAttribute( 'aria-controls' )
			);
			if ( ! list ) {
				return;
			}
			const context = getContext();

			const rows = readDoorRows( list );
			const query = foldName( input.value );
			const visible = matchingDoorGroups( rows, query );
			const shown = rows.filter( ( row ) =>
				visible.includes( row.group )
			).length;

			syncDoorSections( list, query, visible );

			context.doorQuery = query;
			context.doorVisible = visible;
			let status = '';
			if ( ! shown ) {
				// A close name is never a match: its row stays hidden and the
				// status says it is a different spelling.
				const close = closeDoorNames( rows, query );
				const template = input.getAttribute( 'data-close-name' ) || '';
				status =
					close.length && template.includes( '%s' )
						? template.replace( '%s', close.join( ', ' ) )
						: input.getAttribute( 'data-no-match' ) || 'Not on the list';
			}
			context.doorFilterStatus = status;

			// No match: offer the typed name as a walk-up (extrachill#2392),
			// only to owners and managers (`canWalkUp`, extrachill#2408).
			const name =
				false === context.canWalkUp
					? ''
					: walkUpName( input.value, shown );
			const root = input.closest
				? input.closest( '[data-event-id]' )
				: null;
			const button = root
				? root.querySelector( '[data-door-walk-up]' )
				: null;
			const label =
				( button && button.getAttribute( 'data-walk-up-label' ) ) ||
				'Add "%s" and check in';
			context.doorWalkUpName = name;
			context.doorWalkUpLabel = name ? label.replace( '%s', name ) : '';
			if ( query ) {
				// Typing the next name clears the last walk-up result.
				context.doorWalkUpDone = false;
				context.doorWalkUpError = false;
				context.doorWalkUpMessage = '';
			}
		},

		/**
		 * Door walk-up (extrachill#2392): add the name Find a name matched
		 * nobody for and check them in, in one tap. Clears the search for
		 * the next person and counts them in on the sticky header.
		 *
		 * @return {Promise<void>} Settles when the request finishes.
		 */
		addDoorWalkUp() {
			const context = getContext();
			const name = context.doorWalkUpName || '';
			const eventId = parseInt( context.eventId, 10 );
			if (
				! name ||
				! eventId ||
				context.doorWalkUpBusy ||
				false === context.canWalkUp
			) {
				return Promise.resolve();
			}
			const { ref } = getElement();
			const messages = state.guestListManagement || {};
			const copy = ( state.rsvpPass && state.rsvpPass.text ) || {};
			const root =
				ref && ref.closest
					? ref.closest( '#ec-guest-list-door' )
					: null;

			context.doorWalkUpBusy = true;
			context.doorWalkUpDone = false;
			context.doorWalkUpError = false;
			context.doorWalkUpMessage = '';
			return runAbility( 'add-guest-list-name', {
				event_id: eventId,
				name,
				walk_up: true,
			} )
				.then( ( response ) => {
					const added = ( response && response.name ) || name;
					context.doorWalkUpDone = true;
					context.doorWalkUpMessage = (
						messages.walkUpDone || 'Checked in: %s (walk-up)'
					).replace( '%s', added );
					countWalkUpIn( root, copy.groupCount || '%1$d of %2$d in' );

					// Ready for the next person in line.
					const input = root
						? root.querySelector( '[data-door-list-filter]' )
						: null;
					if ( input ) {
						input.value = '';
					}
					const list = input
						? document.getElementById(
								input.getAttribute( 'aria-controls' )
							)
						: null;
					if ( list ) {
						syncDoorSections( list, '', [] );
					}
					context.doorQuery = '';
					context.doorVisible = [];
					context.doorFilterStatus = '';
					context.doorWalkUpName = '';
					context.doorWalkUpLabel = '';
				} )
				.catch( ( error ) => {
					context.doorWalkUpError = true;
					context.doorWalkUpMessage =
						( error && error.message ) ||
						messages.walkUpRetry ||
						'Could not add that name. Try again.';
				} )
				.then( () => {
					context.doorWalkUpBusy = false;
				} );
		},
	},
} );
