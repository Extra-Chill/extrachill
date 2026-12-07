<?php
/**
 * Contract for the bounded events-graph reads used by the
 * "Where should my band play?" lookup.
 *
 * WhereToPlayGraph is the production implementation; tests supply
 * in-memory implementations.
 *
 * @package ExtraChillEvents\Core\WhereToPlay
 */

namespace ExtraChillEvents\Core\WhereToPlay;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Reads the artist, venue, location, genre and promoter graph. */
interface WhereToPlayGraphInterface {

	/**
	 * Resolve an Events-site artist term by slug.
	 *
	 * @param string $slug Artist slug.
	 * @return array|null { term_id, name, slug }
	 */
	public function resolve_artist( string $slug ): ?array;

	/**
	 * Resolve a city and its descendant location terms.
	 *
	 * Accepts a location slug (`charleston`), a bare name, `City, ST` or
	 * `City, State`; the state disambiguates same-name cities.
	 *
	 * @param string $input Location slug or city label.
	 * @return array|null { term_id, name, slug, term_ids }
	 */
	public function resolve_city( string $input ): ?array;

	/**
	 * The reference artist's events in a date window, newest first.
	 *
	 * @param int    $artist_id Artist term ID.
	 * @param string $since     Window start (Y-m-d H:i:s).
	 * @param string $until     Window end (Y-m-d H:i:s).
	 * @param int    $limit     Row cap.
	 * @return int[] Event post IDs.
	 */
	public function reference_events( int $artist_id, string $since, string $until, int $limit ): array;

	/**
	 * Terms of one taxonomy attached to a capped list of events.
	 *
	 * @param int[]  $event_ids Event post IDs (already capped by the caller).
	 * @param string $taxonomy  Taxonomy slug.
	 * @return array<int,array<int,array>> event_id => term_id => { term_id, name, slug }
	 */
	public function event_terms( array $event_ids, string $taxonomy ): array;

	/**
	 * Other artists who played the given venues in a window.
	 *
	 * @param int[]  $venue_ids Venue term IDs.
	 * @param string $since     Window start.
	 * @param string $until     Window end.
	 * @param int[]  $exclude   Artist term IDs to skip.
	 * @param int    $limit     Row cap.
	 * @return int[] Artist term IDs, most shared rooms first.
	 */
	public function shared_venue_artists( array $venue_ids, string $since, string $until, array $exclude, int $limit ): array;

	/**
	 * City events featuring similar artists or genres in a window.
	 *
	 * @param int[]  $location_ids City location term IDs.
	 * @param string $since        Window start.
	 * @param string $until        Window end.
	 * @param int[]  $artist_ids   Similar artist term IDs.
	 * @param int[]  $genre_ids    Reference genre term IDs.
	 * @param int    $limit        Row cap.
	 * @return array<int,array> event_id => { event_id, title, start, url }
	 */
	public function city_events( array $location_ids, string $since, string $until, array $artist_ids, array $genre_ids, int $limit ): array;

	/**
	 * Show counts per venue in a window.
	 *
	 * @param int[]  $venue_ids Venue term IDs (capped by the caller).
	 * @param string $since     Window start.
	 * @param string $until     Window end.
	 * @return array<int,int> venue_id => shows.
	 */
	public function venue_show_counts( array $venue_ids, string $since, string $until ): array;

	/**
	 * Venue display details.
	 *
	 * @param int[] $venue_ids Venue term IDs.
	 * @return array<int,array> venue_id => { name, slug, url, tier }
	 */
	public function venue_details( array $venue_ids ): array;

	/**
	 * Public artist URLs.
	 *
	 * @param int[] $artist_ids Artist term IDs.
	 * @return array<int,string> artist_id => URL.
	 */
	public function artist_urls( array $artist_ids ): array;
}
