/**
 * Door tab (extrachill#2174): one tap from Venue Settings to a show's
 * check-in list. Mobile first: stacked rows, one large button each.
 */

/**
 * External dependencies
 */
import { Badge, Panel, PanelHeader } from '@extrachill/components';

/**
 * WordPress dependencies
 */
import { useCallback, useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { errorDetails, runAbility } from './api';
import { LoadingPanel, Status } from './status';

export const DOOR_TAB = { id: 'door', label: 'Door' };

/**
 * Format an `HH:MM` wall-clock time, e.g. "20:00" -> "8:00 PM".
 *
 * @param {string} value 24-hour time.
 * @return {string} 12-hour time, or '' when absent.
 */
export const formatTime = ( value ) => {
	const match = /^(\d{1,2}):(\d{2})/.exec( value || '' );
	if ( ! match ) {
		return '';
	}
	const hours = Number( match[ 1 ] );
	const suffix = hours >= 12 ? 'PM' : 'AM';
	return `${ hours % 12 || 12 }:${ match[ 2 ] } ${ suffix }`;
};

/**
 * Format a `Y-m-d` date, e.g. "2027-01-14" -> "Thu, Jan 14".
 *
 * @param {string} value Date string.
 * @return {string} Readable date.
 */
export const formatDay = ( value ) => {
	const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec( value || '' );
	if ( ! match ) {
		return value || '';
	}
	const date = new Date(
		Number( match[ 1 ] ),
		Number( match[ 2 ] ) - 1,
		Number( match[ 3 ] )
	);
	return date.toLocaleDateString( 'en-US', {
		weekday: 'short',
		month: 'short',
		day: 'numeric',
	} );
};

/**
 * Date and time line for a show: "Thu, Jan 14 · 8:00 PM · Doors 7:00 PM".
 *
 * @param {Object} show Show from extrachill/list-venue-door-shows.
 * @return {string} Date line.
 */
export const showWhen = ( show ) =>
	[
		formatDay( show.start_date ),
		formatTime( show.start_time ),
		show.door_time ? `Doors ${ formatTime( show.door_time ) }` : '',
	]
		.filter( Boolean )
		.join( ' · ' );

/**
 * Check-in count line: "3 of 40 checked in".
 *
 * @param {Object} show Show summary.
 * @return {string} Count line.
 */
export const checkInSummary = ( show ) =>
	`${ show.checked_in || 0 } of ${ show.on_list || 0 } checked in`;

/**
 * Tonight first, then soonest first.
 *
 * @param {Object[]} shows Shows.
 * @return {Object[]} Ordered copy.
 */
export const orderShows = ( shows ) =>
	[ ...shows ].sort( ( a, b ) => {
		if ( Boolean( a.is_today ) !== Boolean( b.is_today ) ) {
			return a.is_today ? -1 : 1;
		}
		return String( a.start || '' ).localeCompare( String( b.start || '' ) );
	} );

function DoorShow( { show } ) {
	return (
		<Panel compact depth={ 2 }>
			<div data-door-show={ show.event_id }>
				{ show.is_today && <Badge tone="success">Tonight</Badge> }
				<h3>{ show.title }</h3>
				<p>{ showWhen( show ) }</p>
				<p>
					{ checkInSummary( show ) }
					{ ! show.guest_list_enabled && (
						<>
							{ ' ' }
							<Badge tone="muted">Guest list off</Badge>
						</>
					) }
				</p>
				<a
					className={ `${
						show.is_today ? 'button-success' : 'button-primary'
					} button-large button-block` }
					href={ show.door_url }
				>
					Check in
				</a>
			</div>
		</Panel>
	);
}

/**
 * The venue's shows today through the next two weeks, each a one-tap link
 * to its /guest-list host screen.
 *
 * @param {Object} props         Component props.
 * @param {Object} props.venue   Venue `{ id, name }`.
 * @param {string} props.docsUrl Door staff guide URL.
 */
export function DoorTab( { venue, docsUrl } ) {
	const [ shows, setShows ] = useState( null );
	const [ status, setStatus ] = useState( null );

	const load = useCallback( async () => {
		setStatus( null );
		try {
			const result = await runAbility(
				'extrachill/list-venue-door-shows',
				{
					venue_id: venue.id,
				}
			);
			setShows( orderShows( result?.shows || [] ) );
		} catch ( error ) {
			setShows( [] );
			setStatus( {
				tone: 'error',
				message: errorDetails( error ).message,
			} );
		}
	}, [ venue.id ] );

	useEffect( () => {
		setShows( null );
		load();
	}, [ load ] );

	if ( shows === null ) {
		return <LoadingPanel label="Loading shows..." />;
	}

	return (
		<Panel>
			<PanelHeader
				title="Door"
				description="Tap Check in to open a show's check-in list. Bookmark this page to get here in one tap."
			/>
			{ docsUrl && (
				<p>
					<a
						href={ docsUrl }
						data-ec-track="docs-help-working-the-door-venue"
					>
						How does this work?
					</a>
				</p>
			) }
			<Status state={ status } onRetry={ status ? load : undefined } />
			{ shows.length === 0 && ! status && (
				<p className="notice notice-info">
					No shows at this venue in the next two weeks. Published
					shows tagged with this venue appear here.
				</p>
			) }
			{ shows.map( ( show ) => (
				<DoorShow key={ show.event_id } show={ show } />
			) ) }
		</Panel>
	);
}
