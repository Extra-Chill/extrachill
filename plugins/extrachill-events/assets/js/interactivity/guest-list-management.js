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
						: input.getAttribute( 'data-no-match' ) || '';
			}
			context.doorFilterStatus = status;
		},
	},
} );
