/**
 * "Where to play" tab (extrachill#2336).
 *
 * Runs the booking-intel lookup from inside the artist manager. The artist
 * (the profile's Events artist slug) and city are prefilled server-side for
 * profile managers only, and both stay editable. Results come from the
 * public `/extrachill/v1/where-to-play` route and are shown in the ranker's
 * order: rooms first, then acts to share a bill with. No follower counts or
 * popularity framing.
 *
 * Only theme design-system classes are used (see
 * tests/js/artist-where-to-play-tab.test.js).
 */

/**
 * External dependencies
 */
import React, { useEffect, useRef, useState } from 'react';

/**
 * Internal dependencies
 */
import { getWhereToPlay } from '../../shared/api/client';

const TIERS = {
	bar_gig: 'Bar gig',
	listening_room: 'Listening room',
	club: 'Club',
	restaurant: 'Restaurant',
	concert_hall: 'Concert hall',
	amphitheater: 'Amphitheater',
};

const billsLabel = ( count ) =>
	`${ count } comparable ${
		1 === count ? 'bill' : 'bills'
	} in the last 12 months`;

const ClaimLink = ( { url } ) =>
	url ? (
		<>
			{ ' ' }
			<a href={ url } data-ec-track="booking_intel_claim_venue">
				Run this room? Claim it
			</a>
		</>
	) : null;

/**
 * One venue's action. Precedence comes from the server: inquiry > contact
 * (the venue's own public booking email or page, extrachill#2420) > claim.
 *
 * Contact clicks are cta_click rows with cta `where_to_play_contact_clicked`
 * and the label "venue:<id> type:<email|url>"; the address is never sent.
 *
 * @param {Object} props
 * @param {Object} props.action  Venue action from the lookup.
 * @param {number} props.venueId Venue term ID.
 */
export const VenueAction = ( { action, venueId } ) => {
	if ( ! action || ! action.url ) {
		return null;
	}
	if ( 'inquiry' === action.type ) {
		return (
			<a
				className="button-1 button-small"
				href={ action.url }
				data-ec-track="booking_intel_inquiry_start"
			>
				{ action.label }
			</a>
		);
	}
	if ( 'contact' === action.type ) {
		const contactType = 'email' === action.contact_type ? 'email' : 'url';
		const external =
			'url' === contactType
				? { target: '_blank', rel: 'noopener nofollow' }
				: {};
		return (
			<>
				<a
					className="button-1 button-small"
					href={ action.url }
					data-ec-track="where_to_play_contact_clicked"
					data-ec-track-label={ `venue:${
						Number( venueId ) || 0
					} type:${ contactType }` }
					{ ...external }
				>
					{ action.label || 'Contact for booking' }
				</a>
				<ClaimLink url={ action.claim_url } />
			</>
		);
	}
	return (
		<>
			<a
				className="button-2 button-small"
				href={ action.url }
				data-ec-track="booking_intel_tell_venue"
			>
				{ action.label }
			</a>
			<ClaimLink url={ action.claim_url } />
		</>
	);
};

/**
 * Lookup results, in the order the ranker returned them.
 *
 * @param {Object} props
 * @param {Object} props.result Response from /extrachill/v1/where-to-play.
 */
export const WhereToPlayResults = ( { result } ) => {
	if ( ! result ) {
		return null;
	}
	const venues = Array.isArray( result.venues ) ? result.venues : [];
	const acts = Array.isArray( result.acts ) ? result.acts : [];
	const artistName = result.reference?.name || '';
	const cityName = result.city?.name || '';

	return (
		<div data-ec-track-placement="artist_platform_manage">
			<h3>
				Rooms in { cityName } that book acts like { artistName }
			</h3>
			{ venues.length === 0 && (
				<div className="notice notice-info">
					<p>
						No comparable bills in this city in the last 12 months
						yet. Try a nearby city or another band you sound like.
					</p>
				</div>
			) }
			{ venues.length > 0 && (
				<ul>
					{ venues.map( ( venue ) => (
						<li key={ venue.url || venue.name }>
							<h4>
								<a
									href={ venue.url }
									data-ec-track="booking_intel_venue_view"
								>
									{ venue.name }
								</a>
							</h4>
							<p>
								{ TIERS[ venue.tier ]
									? `${ TIERS[ venue.tier ] } · `
									: '' }
								{ billsLabel(
									Number( venue.comparable_bills ) || 0
								) }
							</p>
							{ Array.isArray( venue.recent_bills ) &&
								venue.recent_bills.length > 0 && (
									<ul>
										{ venue.recent_bills.map( ( bill ) => (
											<li key={ bill.url }>
												<a href={ bill.url }>
													{ (
														bill.artists || []
													).join( ', ' ) }
												</a>{ ' ' }
												{ bill.date }
											</li>
										) ) }
									</ul>
								) }
							{ Array.isArray( venue.promoters ) &&
								venue.promoters.length > 0 && (
									<p>
										Often booked by{ ' ' }
										{ venue.promoters.join( ', ' ) }
									</p>
								) }
							<p>
								<VenueAction
									action={ venue.action }
									venueId={ venue.venue_id }
								/>
							</p>
						</li>
					) ) }
				</ul>
			) }
			{ acts.length > 0 && (
				<>
					<h3>Local acts to share a bill with</h3>
					<ul>
						{ acts.map( ( act ) => (
							<li key={ act.url || act.name }>
								{ act.url ? (
									<a href={ act.url }>{ act.name }</a>
								) : (
									act.name
								) }
								{ act.local_support
									? ' · Open to local support slots'
									: '' }
							</li>
						) ) }
					</ul>
				</>
			) }
		</div>
	);
};

/**
 * The tab: editable artist + city, lookup on submit (and on arrival when
 * both are prefilled).
 *
 * @param {Object}   props
 * @param {Object}   props.prefill       { artist, city } from the manager config.
 * @param {Function} props.fetchResults  Lookup (defaults to the REST helper).
 * @param {Object}   props.initialResult Optional preloaded result.
 */
export default function WhereToPlayTab( {
	prefill = {},
	fetchResults = getWhereToPlay,
	initialResult = null,
} ) {
	const [ artist, setArtist ] = useState( prefill.artist || '' );
	const [ city, setCity ] = useState( prefill.city || '' );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ result, setResult ] = useState( initialResult );
	const autoRan = useRef( false );

	const run = async ( nextArtist, nextCity ) => {
		const a = String( nextArtist || '' ).trim();
		const c = String( nextCity || '' ).trim();
		if ( ! a || ! c ) {
			setError( 'Enter a band like yours and a city.' );
			return;
		}
		setLoading( true );
		setError( '' );
		try {
			setResult( await fetchResults( a, c ) );
		} catch ( err ) {
			setResult( null );
			setError( err?.message || 'The lookup failed. Please try again.' );
		} finally {
			setLoading( false );
		}
	};

	useEffect( () => {
		if ( autoRan.current || initialResult ) {
			return;
		}
		autoRan.current = true;
		if ( prefill.artist && prefill.city ) {
			run( prefill.artist, prefill.city );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	return (
		<div>
			<h2>Where should you play next?</h2>
			<p>
				Name a band you sound like and a city. We look at who played
				with them, where those acts played, and which rooms book that
				kind of show. Rooms are ranked by fit, not fame.
			</p>
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();
					run( artist, city );
				} }
			>
				<p>
					<label htmlFor="ec-am-wtp-artist">A band like yours</label>
					<input
						id="ec-am-wtp-artist"
						type="text"
						required
						maxLength={ 200 }
						value={ artist }
						onChange={ ( e ) => setArtist( e.target.value ) }
					/>
				</p>
				<p>
					<label htmlFor="ec-am-wtp-city">City</label>
					<input
						id="ec-am-wtp-city"
						type="text"
						required
						maxLength={ 200 }
						placeholder="Charleston, SC"
						value={ city }
						onChange={ ( e ) => setCity( e.target.value ) }
					/>
				</p>
				<button
					type="submit"
					className="button-1 button-medium"
					disabled={ loading }
				>
					{ loading ? 'Finding rooms…' : 'Find rooms' }
				</button>
			</form>
			{ error && (
				<div className="notice notice-error">
					<p>{ error }</p>
				</div>
			) }
			{ ! error && <WhereToPlayResults result={ result } /> }
		</div>
	);
}
