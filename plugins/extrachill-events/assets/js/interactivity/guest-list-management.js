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
 * Fold a name for matching: no accents, lower case, single spaces.
 *
 * @param {string} value Text.
 * @return {string} Folded text.
 */
export function foldName( value ) {
	return String( value || '' )
		.normalize( 'NFD' )
		.replace( /[\u0300-\u036f]/g, '' )
		.toLowerCase()
		.replace( /\s+/g, ' ' )
		.trim();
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
	const groups = new Set();
	rows.forEach( ( row ) => {
		if (
			'' === query ||
			foldName( row.name ).includes( query ) ||
			( row.band && foldName( row.band ).includes( query ) )
		) {
			groups.add( row.group );
		}
	} );
	return [ ...groups ];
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
			context.doorFilterStatus = shown
				? ''
				: input.getAttribute( 'data-no-match' ) || '';
		},
	},
} );
