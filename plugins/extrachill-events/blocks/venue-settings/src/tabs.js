/**
 * Internal dependencies
 */
import { DOOR_TAB } from './door-tab';

/**
 * Core Venue Settings tabs before the extrachill.venueSettings.tabs filter.
 * Door leads for venue team members (extrachill#2174), so
 * /venue-settings?venue_id=<id> opens on tonight's shows and #tab-door
 * deep-links there. Door staff who can only work the door get the Door tab
 * alone (extrachill#2398).
 *
 * @param {boolean} hasAccessible Whether the user can access a venue in scope.
 * @param {boolean} hasManageable Whether the user can manage a venue team in scope.
 * @param {boolean} hasDoor       Whether the user can work a venue door in scope.
 * @return {Object[]} Tab definitions.
 */
export const defaultVenueTabs = ( hasAccessible, hasManageable, hasDoor ) => [
	...( hasAccessible || hasDoor ? [ DOOR_TAB ] : [] ),
	...( hasAccessible
		? [
				{ id: 'venue', label: 'Venue' },
				{ id: 'calendar-feed', label: 'Calendar Feed' },
				{ id: 'graphics', label: 'Graphics' },
				{ id: 'link-page', label: 'Link Page' },
				{ id: 'tickets', label: 'Tickets' },
			]
		: [] ),
	...( hasManageable ? [ { id: 'team', label: 'Team' } ] : [] ),
];
