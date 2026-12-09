<?php
/**
 * "Where should my band play?" lookup service.
 *
 * Given a reference artist and a city, returns:
 * 1. rooms in that city that book acts like the reference, ranked by fit;
 * 2. acts that played those rooms and share bills or genre with the
 *    reference, preferring artists who opted in to Local Support;
 * 3. one action per room, in precedence order: a booking inquiry when the
 *    venue has booking enabled (resolved by extrachill-booking through the
 *    `extrachill_events_where_to_play_venue_action` filter), then "Contact
 *    for booking" from the venue's own public booking email or page
 *    (VenueContactDiscovery, extrachill#2420), otherwise a
 *    "tell this venue" / claim path.
 *
 * Guardrails (Extra-Chill/extrachill#2251):
 * - Bounded output: the server caps venue and act counts regardless of input.
 * - Rate limited: anonymous lookups per client IP, signed-in lookups per user.
 * - Cached: graph results are cached per resolved (artist term, city term,
 *   caps) tuple, so `charleston` and `Charleston, SC` share one entry; venue
 *   actions are resolved after the cache so a venue turning booking on or
 *   off takes effect immediately.
 * - No popularity numbers: output carries bill counts and reasons, never
 *   follower counts or fame signals.
 *
 * Collaborators are injectable so ranking, caps, rate limiting, caching and
 * the inquiry handoff are unit tested without WordPress.
 *
 * @package ExtraChillEvents\Core\WhereToPlay
 */

namespace ExtraChillEvents\Core\WhereToPlay;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/VenueContactDiscovery.php';

/** Orchestrates bounded reads, ranking, caching, limits and actions. */
class WhereToPlayService {

	public const DEFAULT_VENUES = 8;
	public const MAX_VENUES     = 10;
	public const DEFAULT_ACTS   = 8;
	public const MAX_ACTS       = 10;

	/** Anonymous lookups per client IP per hour. */
	public const ANON_LIMIT = 20;

	/** Signed-in lookups per user per hour. */
	public const USER_LIMIT = 120;

	public const RATE_WINDOW = 3600;
	public const CACHE_TTL   = 43200;

	/** Bump to invalidate every cached result after a ranking change. */
	public const CACHE_VERSION = 2;

	/** Query bounds. */
	public const REFERENCE_EVENT_CAP = 200;
	public const COBILL_ARTIST_CAP   = 60;
	public const SHARED_VENUE_CAP    = 40;
	public const SHARED_ARTIST_CAP   = 60;
	public const GENRE_CAP           = 5;
	public const CITY_EVENT_CAP      = 1500;
	public const VENUE_POOL_CAP      = 40;
	public const BILLS_PER_VENUE     = 3;
	public const ARTISTS_PER_BILL    = 4;
	public const PROMOTERS_PER_VENUE = 3;

	/** Local Support producer key authorized for this lookup. */
	public const LOCAL_SUPPORT_PRODUCER = 'booking_intel';

	/** Filter that lets extrachill-booking supply the inquiry action. */
	public const VENUE_ACTION_FILTER = 'extrachill_events_where_to_play_venue_action';

	/** Action types the UI understands. */
	public const ACTION_TYPES = array( 'inquiry', 'contact', 'claim' );

	/**
	 * Graph reader (see WhereToPlayGraph).
	 *
	 * @var WhereToPlayGraphInterface
	 */
	private $graph;

	/**
	 * Cache reader.
	 *
	 * @var callable(string):mixed
	 */
	private $cache_get;

	/**
	 * Cache writer.
	 *
	 * @var callable(string,array,int):void
	 */
	private $cache_set;

	/**
	 * Rate limiter: true, retry seconds, or WP_Error.
	 *
	 * @var callable(string,int,int):mixed
	 */
	private $limiter;

	/**
	 * Lookup analytics sink.
	 *
	 * @var callable(array):void
	 */
	private $tracker;

	/**
	 * Local Support candidate reader.
	 *
	 * @var callable(string,array):array
	 */
	private $local_support;

	/**
	 * Venue action resolver; filter output is untrusted.
	 *
	 * @var callable(int,array):mixed
	 */
	private $venue_action;

	/**
	 * Discovered booking contact reader.
	 *
	 * @var callable(int):mixed
	 */
	private $venue_contact;

	/**
	 * Lazy discovery scheduler for venues due a (re)check.
	 *
	 * @var callable(int[]):void
	 */
	private $schedule_contacts;

	/**
	 * Clock.
	 *
	 * @var callable():int
	 */
	private $now;

	/**
	 * Build the service.
	 *
	 * @param array $deps Optional collaborators: graph, cache_get, cache_set,
	 *                    limiter, tracker, local_support, venue_action,
	 *                    venue_contact, schedule_contacts, now.
	 */
	public function __construct( array $deps = array() ) {
		$this->graph             = $deps['graph'] ?? new WhereToPlayGraph();
		$this->cache_get         = $deps['cache_get'] ?? static fn( string $key ) => get_transient( $key );
		$this->cache_set         = $deps['cache_set'] ?? static function ( string $key, array $value, int $ttl ): void {
			set_transient( $key, $value, $ttl );
		};
		$this->limiter           = $deps['limiter'] ?? array( self::class, 'default_limiter' );
		$this->tracker           = $deps['tracker'] ?? array( self::class, 'default_tracker' );
		$this->local_support     = $deps['local_support'] ?? array( self::class, 'default_local_support' );
		$this->venue_action      = $deps['venue_action'] ?? array( self::class, 'default_venue_action' );
		$this->venue_contact     = $deps['venue_contact'] ?? array( self::class, 'default_venue_contact' );
		$this->schedule_contacts = $deps['schedule_contacts'] ?? array( self::class, 'default_schedule_contacts' );
		$this->now               = $deps['now'] ?? static fn(): int => time();
	}

	/**
	 * Clamp a requested count to the server cap.
	 *
	 * @param mixed $requested Requested count.
	 * @param int   $fallback  Default when missing.
	 * @param int   $max       Server cap.
	 * @return int
	 */
	public static function clamp( $requested, int $fallback, int $max ): int {
		$value = is_numeric( $requested ) ? (int) $requested : $fallback;
		return max( 1, min( $max, $value ) );
	}

	/**
	 * Run one lookup.
	 *
	 * @param array $input   artist (slug), city (slug or label such as
	 *                       "Charleston, SC"), venue_limit, act_limit.
	 * @param array $context user_id (int), client (IP string), trusted (bool, CLI),
	 *                       surface (string).
	 * @return array|\WP_Error
	 */
	public function query( array $input, array $context = array() ) {
		$artist = sanitize_title( (string) ( $input['artist'] ?? '' ) );
		$city   = trim( sanitize_text_field( (string) ( $input['city'] ?? '' ) ) );
		if ( '' === $artist || '' === $city ) {
			return new \WP_Error( 'where_to_play_missing_input', __( 'Pick an artist and a city.', 'extrachill-events' ), array( 'status' => 400 ) );
		}

		$venue_limit = self::clamp( $input['venue_limit'] ?? null, self::DEFAULT_VENUES, self::MAX_VENUES );
		$act_limit   = self::clamp( $input['act_limit'] ?? null, self::DEFAULT_ACTS, self::MAX_ACTS );

		$admitted = $this->admit( $context );
		if ( true !== $admitted ) {
			return $admitted;
		}

		$resolved = $this->resolve( $artist, $city );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		list( $artist_term, $city_term ) = $resolved;

		$key    = self::cache_key( (int) $artist_term['term_id'], (int) $city_term['term_id'], $venue_limit, $act_limit );
		$cached = ( $this->cache_get )( $key );
		$hit    = is_array( $cached ) && isset( $cached['venues'], $cached['acts'] );
		if ( $hit ) {
			$result = $cached;
		} else {
			$result = $this->compute_resolved( $artist_term, $city_term, $venue_limit, $act_limit );
			( $this->cache_set )( $key, $result, self::CACHE_TTL );
		}

		// Defensive re-cap: cached rows from an older cap never leak more.
		$result['venues'] = array_slice( $result['venues'], 0, $venue_limit );
		$result['acts']   = array_slice( $result['acts'], 0, $act_limit );

		$contacts = array();
		foreach ( $result['venues'] as $index => $venue ) {
			$contact                              = $this->contact_for( (int) $venue['venue_id'] );
			$result['venues'][ $index ]['action'] = $this->resolve_action( $venue, $contact );
			if ( 'inquiry' !== $result['venues'][ $index ]['action']['type'] ) {
				$contacts[ (int) $venue['venue_id'] ] = $contact;
			}
		}
		$result['cached'] = $hit;

		$due = VenueContactDiscovery::due( $contacts, ( $this->now )() );
		if ( ! empty( $due ) ) {
			( $this->schedule_contacts )( $due );
		}

		( $this->tracker )(
			array(
				'reference_type' => 'artist',
				'artist_term_id' => (int) ( $result['reference']['term_id'] ?? 0 ),
				'city_term_id'   => (int) ( $result['city']['term_id'] ?? 0 ),
				'venue_count'    => count( $result['venues'] ),
				'act_count'      => count( $result['acts'] ),
				'inquiry_ready'  => count( array_filter( $result['venues'], static fn( $v ) => 'inquiry' === ( $v['action']['type'] ?? '' ) ) ),
				'contact_ready'  => count( array_filter( $result['venues'], static fn( $v ) => 'contact' === ( $v['action']['type'] ?? '' ) ) ),
				'cached'         => $hit,
				'surface'        => sanitize_key( (string) ( $context['surface'] ?? 'ability' ) ),
			)
		);

		return $result;
	}

	/**
	 * Cache key for one resolved (reference, city, caps) tuple.
	 *
	 * Keyed on term IDs, not raw input, so every spelling of a city
	 * (`charleston`, `Charleston`, `Charleston, SC`) shares one entry.
	 *
	 * @param int $artist_id   Artist term ID.
	 * @param int $city_id     City location term ID.
	 * @param int $venue_limit Venue cap.
	 * @param int $act_limit   Act cap.
	 * @return string
	 */
	public static function cache_key( int $artist_id, int $city_id, int $venue_limit, int $act_limit ): string {
		return 'ec_wtp_' . md5( implode( '|', array( self::CACHE_VERSION, 'artist', $artist_id, $city_id, $venue_limit, $act_limit ) ) );
	}

	/**
	 * Resolve the reference artist and the city terms.
	 *
	 * @param string $artist_slug Artist slug.
	 * @param string $city        City slug or label.
	 * @return array|\WP_Error array{0:array,1:array} artist and city rows.
	 */
	public function resolve( string $artist_slug, string $city ) {
		$artist = $this->graph->resolve_artist( $artist_slug );
		if ( null === $artist ) {
			return new \WP_Error( 'where_to_play_unknown_artist', __( 'We could not find that artist on the calendar.', 'extrachill-events' ), array( 'status' => 404 ) );
		}
		$city_term = $this->graph->resolve_city( $city );
		if ( null === $city_term ) {
			return new \WP_Error( 'where_to_play_unknown_city', __( 'We could not find that city on the calendar.', 'extrachill-events' ), array( 'status' => 404 ) );
		}
		return array( $artist, $city_term );
	}

	/**
	 * Rate-limit the caller. Trusted callers (WP-CLI) skip the limiter.
	 * The limiter fails closed when its store is unavailable.
	 *
	 * @param array $context Request context.
	 * @return true|\WP_Error
	 */
	public function admit( array $context ) {
		if ( ! empty( $context['trusted'] ) ) {
			return true;
		}

		$user_id = (int) ( $context['user_id'] ?? 0 );
		$client  = (string) ( $context['client'] ?? '' );
		$key     = $user_id > 0 ? 'ec_wtp_user:' . $user_id : 'ec_wtp_ip:' . md5( '' === $client ? 'unknown' : $client );
		$limit   = $user_id > 0 ? self::USER_LIMIT : self::ANON_LIMIT;

		$admitted = ( $this->limiter )( $key, $limit, self::RATE_WINDOW );
		if ( true === $admitted ) {
			return true;
		}
		if ( is_wp_error( $admitted ) ) {
			return new \WP_Error( 'where_to_play_unavailable', __( 'This lookup is unavailable right now. Try again in a few minutes.', 'extrachill-events' ), array( 'status' => 503 ) );
		}

		return new \WP_Error(
			'where_to_play_rate_limited',
			__( 'You have run a lot of lookups. Try again in a little while.', 'extrachill-events' ),
			array(
				'status'      => 429,
				'retry_after' => max( 1, (int) $admitted ),
			)
		);
	}

	/**
	 * Compute the uncached result from bounded graph reads.
	 *
	 * @param string $artist_slug Artist slug.
	 * @param string $city        City slug or label.
	 * @param int    $venue_limit Venue cap.
	 * @param int    $act_limit   Act cap.
	 * @return array|\WP_Error
	 */
	public function compute( string $artist_slug, string $city, int $venue_limit, int $act_limit ) {
		$resolved = $this->resolve( $artist_slug, $city );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		return $this->compute_resolved( $resolved[0], $resolved[1], $venue_limit, $act_limit );
	}

	/**
	 * Compute the uncached result for already-resolved terms.
	 *
	 * @param array $artist      Artist row { term_id, name, slug }.
	 * @param array $city        City row { term_id, name, slug, term_ids }.
	 * @param int   $venue_limit Venue cap.
	 * @param int   $act_limit   Act cap.
	 * @return array
	 */
	private function compute_resolved( array $artist, array $city, int $venue_limit, int $act_limit ): array {
		$now        = ( $this->now )();
		$ref_since  = gmdate( 'Y-m-d H:i:s', $now - 730 * 86400 );
		$ref_until  = gmdate( 'Y-m-d H:i:s', $now + 180 * 86400 );
		$city_since = gmdate( 'Y-m-d H:i:s', $now - 365 * 86400 );
		$city_until = gmdate( 'Y-m-d H:i:s', $now + 90 * 86400 );
		$artist_id  = (int) $artist['term_id'];

		$result = array(
			'reference'     => array(
				'type'    => 'artist',
				'term_id' => $artist_id,
				'name'    => $artist['name'],
				'slug'    => $artist['slug'],
			),
			'city'          => array(
				'term_id' => (int) $city['term_id'],
				'name'    => $city['name'],
				'slug'    => $city['slug'],
			),
			'window_months' => 12,
			'venues'        => array(),
			'acts'          => array(),
		);

		// 1. Similarity: co-bills first, then shared venues, then genre.
		$ref_events  = $this->graph->reference_events( $artist_id, $ref_since, $ref_until, self::REFERENCE_EVENT_CAP );
		$ref_artists = $this->graph->event_terms( $ref_events, 'artist' );
		$cobills     = array();
		foreach ( $ref_artists as $artists ) {
			foreach ( array_keys( $artists ) as $id ) {
				if ( (int) $id !== $artist_id ) {
					$cobills[ (int) $id ] = ( $cobills[ (int) $id ] ?? 0 ) + 1;
				}
			}
		}
		arsort( $cobills );
		$cobills = array_slice( $cobills, 0, self::COBILL_ARTIST_CAP, true );

		$ref_venue_ids = array();
		foreach ( $this->graph->event_terms( $ref_events, 'venue' ) as $venues ) {
			foreach ( array_keys( $venues ) as $id ) {
				$ref_venue_ids[ (int) $id ] = true;
			}
		}
		$ref_venue_ids = array_slice( array_keys( $ref_venue_ids ), 0, self::SHARED_VENUE_CAP );

		$genre_counts = array();
		$genre_slugs  = array();
		foreach ( $this->graph->event_terms( $ref_events, 'genre' ) as $genres ) {
			foreach ( $genres as $id => $genre ) {
				$genre_counts[ (int) $id ] = ( $genre_counts[ (int) $id ] ?? 0 ) + 1;
				$genre_slugs[ (int) $id ]  = $genre['slug'];
			}
		}
		arsort( $genre_counts );
		$genre_ids   = array_slice( array_keys( $genre_counts ), 0, self::GENRE_CAP );
		$genre_slugs = array_values( array_intersect_key( $genre_slugs, array_flip( $genre_ids ) ) );

		$shared = $this->graph->shared_venue_artists(
			$ref_venue_ids,
			$city_since,
			gmdate( 'Y-m-d H:i:s', $now ),
			array_merge( array( $artist_id ), array_keys( $cobills ) ),
			self::SHARED_ARTIST_CAP
		);
		$shared = array_fill_keys( array_map( 'intval', $shared ), true );

		// 2. Matched bills in the city window.
		$events = $this->graph->city_events(
			$city['term_ids'],
			$city_since,
			$city_until,
			array_merge( array( $artist_id ), array_keys( $cobills ), array_keys( $shared ) ),
			$genre_ids,
			self::CITY_EVENT_CAP
		);
		if ( empty( $events ) ) {
			$result['acts'] = $this->rank_acts( array(), array(), $city['slug'], $genre_slugs, $artist['slug'], $act_limit );
			return $result;
		}

		$event_ids     = array_keys( $events );
		$event_artists = $this->graph->event_terms( $event_ids, 'artist' );
		$event_genres  = $this->graph->event_terms( $event_ids, 'genre' );
		$event_venues  = $this->graph->event_terms( $event_ids, 'venue' );
		$genre_lookup  = array_fill_keys( $genre_ids, true );

		$venues = array();
		$flags  = array();
		foreach ( $events as $event_id => $event ) {
			$artists            = $event_artists[ $event_id ] ?? array();
			$flags[ $event_id ] = array(
				'reference'    => isset( $artists[ $artist_id ] ),
				'cobill'       => (bool) array_intersect_key( $artists, $cobills ),
				'shared_venue' => (bool) array_intersect_key( $artists, $shared ),
				'genre'        => (bool) array_intersect_key( $event_genres[ $event_id ] ?? array(), $genre_lookup ),
			);
			$weight             = WhereToPlayRanker::bill_weight( $flags[ $event_id ] );
			if ( $weight <= 0 ) {
				continue;
			}
			foreach ( array_keys( $event_venues[ $event_id ] ?? array() ) as $venue_id ) {
				$venue_id                            = (int) $venue_id;
				$venues[ $venue_id ]               ??= array(
					'bill_points'   => 0.0,
					'matched_shows' => 0,
					'events'        => array(),
				);
				$venues[ $venue_id ]['bill_points'] += $weight;
				++$venues[ $venue_id ]['matched_shows'];
				$venues[ $venue_id ]['events'][] = (int) $event_id;
			}
		}

		uasort( $venues, static fn( $a, $b ) => $b['bill_points'] <=> $a['bill_points'] );
		$venues  = array_slice( $venues, 0, self::VENUE_POOL_CAP, true );
		$pool    = array_keys( $venues );
		$counts  = $this->graph->venue_show_counts( $pool, $city_since, $city_until );
		$details = $this->graph->venue_details( $pool );
		foreach ( $venues as $venue_id => $venue ) {
			$venues[ $venue_id ]['total_shows'] = (int) ( $counts[ $venue_id ] ?? $venue['matched_shows'] );
			$venues[ $venue_id ]['tier']        = (string) ( $details[ $venue_id ]['tier'] ?? '' );
		}

		$ranked = WhereToPlayRanker::rank_venues( $venues, $venue_limit );

		// 3. Promoters and comparable bills, from matched events only.
		$ranked_events = array();
		foreach ( $ranked as $venue ) {
			$ranked_events = array_merge( $ranked_events, $venue['events'] );
		}
		$promoters = $this->graph->event_terms( $ranked_events, 'promoter' );

		$similar = $cobills + $shared + array( $artist_id => true );
		foreach ( $ranked as $venue ) {
			$venue_id = (int) $venue['venue_id'];
			$detail   = $details[ $venue_id ] ?? array();

			$bills = array();
			foreach ( array_slice( $venue['events'], 0, self::BILLS_PER_VENUE ) as $event_id ) {
				$artists = $event_artists[ $event_id ] ?? array();
				uksort( $artists, static fn( $a, $b ) => (int) isset( $similar[ $b ] ) <=> (int) isset( $similar[ $a ] ) );
				$bills[] = array(
					'title'   => $events[ $event_id ]['title'],
					'date'    => substr( $events[ $event_id ]['start'], 0, 10 ),
					'url'     => $events[ $event_id ]['url'],
					'artists' => array_values( array_map( static fn( $a ) => $a['name'], array_slice( $artists, 0, self::ARTISTS_PER_BILL, true ) ) ),
				);
			}

			$promoter_counts = array();
			foreach ( $venue['events'] as $event_id ) {
				foreach ( $promoters[ $event_id ] ?? array() as $promoter ) {
					$promoter_counts[ $promoter['name'] ] = ( $promoter_counts[ $promoter['name'] ] ?? 0 ) + 1;
				}
			}
			arsort( $promoter_counts );

			$result['venues'][] = array(
				'venue_id'         => $venue_id,
				'name'             => (string) ( $detail['name'] ?? '' ),
				'slug'             => (string) ( $detail['slug'] ?? '' ),
				'url'              => (string) ( $detail['url'] ?? '' ),
				'tier'             => (string) $venue['tier'],
				'comparable_bills' => (int) $venue['matched_shows'],
				'shows_in_window'  => (int) $venue['total_shows'],
				'recent_bills'     => $bills,
				'promoters'        => array_slice( array_keys( $promoter_counts ), 0, self::PROMOTERS_PER_VENUE ),
			);
		}

		// 4. Acts who played those rooms.
		$acts = array();
		foreach ( $ranked as $venue ) {
			foreach ( $venue['events'] as $event_id ) {
				foreach ( $event_artists[ $event_id ] ?? array() as $id => $act ) {
					if ( (int) $id === $artist_id ) {
						continue;
					}
					$slug            = $act['slug'];
					$acts[ $slug ] ??= array(
						'artist_id'   => (int) $id,
						'name'        => $act['name'],
						'cobills'     => (int) ( $cobills[ (int) $id ] ?? 0 ),
						'rooms'       => array(),
						'genre_bills' => 0,
					);
					$acts[ $slug ]['rooms'][ (int) $venue['venue_id'] ] = true;
					if ( ! empty( $flags[ $event_id ]['genre'] ) ) {
						++$acts[ $slug ]['genre_bills'];
					}
				}
			}
		}
		foreach ( $acts as $slug => $act ) {
			$acts[ $slug ]['rooms'] = count( $act['rooms'] );
		}

		$urls           = $this->graph->artist_urls( array_column( $acts, 'artist_id' ) );
		$result['acts'] = $this->rank_acts( $acts, $urls, $city['slug'], $genre_slugs, $artist['slug'], $act_limit );

		return $result;
	}

	/**
	 * Merge Local Support candidates into graph acts and rank them.
	 *
	 * @param array  $acts        Graph acts keyed by slug.
	 * @param array  $urls        artist_id => archive URL.
	 * @param string $city_slug   City slug.
	 * @param array  $genre_slugs Reference genre slugs.
	 * @param string $exclude     Reference artist slug.
	 * @param int    $limit       Act cap.
	 * @return array
	 */
	private function rank_acts( array $acts, array $urls, string $city_slug, array $genre_slugs, string $exclude, int $limit ): array {
		foreach ( $acts as $slug => $act ) {
			$acts[ $slug ]['url'] = (string) ( $urls[ $act['artist_id'] ] ?? '' );
		}

		foreach ( ( $this->local_support )( $city_slug, $genre_slugs ) as $candidate ) {
			$slug = sanitize_title( (string) ( $candidate['slug'] ?? '' ) );
			if ( '' === $slug ) {
				continue;
			}
			$acts[ $slug ]                ??= array(
				'name'        => (string) ( $candidate['name'] ?? '' ),
				'cobills'     => 0,
				'rooms'       => 0,
				'genre_bills' => 0,
				'url'         => '',
			);
			$acts[ $slug ]['local_support'] = true;
			if ( ! empty( $candidate['permalink'] ) ) {
				$acts[ $slug ]['url'] = (string) $candidate['permalink'];
			}
		}

		$out = array();
		foreach ( WhereToPlayRanker::rank_acts( $acts, $limit, $exclude ) as $act ) {
			$out[] = array(
				'name'          => (string) $act['name'],
				'slug'          => (string) $act['key'],
				'url'           => (string) ( $act['url'] ?? '' ),
				'shared_bills'  => (int) $act['cobills'],
				'shared_rooms'  => (int) $act['rooms'],
				'local_support' => ! empty( $act['local_support'] ),
			);
		}
		return $out;
	}

	/**
	 * Stored booking contact for one venue, normalized.
	 *
	 * @param int $venue_id Venue term ID.
	 * @return array{email:string,url:string,checked_at:int}
	 */
	private function contact_for( int $venue_id ): array {
		$contact = ( $this->venue_contact )( $venue_id );
		$contact = is_array( $contact ) ? $contact : array();
		return array(
			'email'      => (string) ( $contact['email'] ?? '' ),
			'url'        => (string) ( $contact['url'] ?? '' ),
			'checked_at' => (int) ( $contact['checked_at'] ?? 0 ),
		);
	}

	/**
	 * Resolve and normalize the action for one venue.
	 *
	 * Precedence: inquiry (extrachill-booking) > contact (the venue's own
	 * public booking email or page) > claim/fallback.
	 *
	 * @param array      $venue   Venue row.
	 * @param array|null $contact Stored booking contact; read when null.
	 * @return array { type, label, url, claim_url, contact_type (contact only) }
	 */
	public function resolve_action( array $venue, ?array $contact = null ): array {
		$fallback = self::fallback_action( $venue );
		$action   = ( $this->venue_action )( (int) $venue['venue_id'], $fallback );
		$valid    = is_array( $action ) && in_array( $action['type'] ?? '', self::ACTION_TYPES, true ) && '' !== (string) ( $action['url'] ?? '' );

		if ( $valid && 'claim' !== $action['type'] ) {
			$normalized = array(
				'type'      => (string) $action['type'],
				'label'     => (string) ( $action['label'] ?? $fallback['label'] ),
				'url'       => (string) $action['url'],
				'claim_url' => (string) ( $action['claim_url'] ?? '' ),
			);
			if ( 'contact' === $action['type'] ) {
				$normalized['contact_type'] = str_starts_with( $normalized['url'], 'mailto:' ) ? 'email' : 'url';
			}
			return $normalized;
		}

		$contact_action = self::contact_action( $contact ?? $this->contact_for( (int) $venue['venue_id'] ), $fallback );
		if ( null !== $contact_action ) {
			return $contact_action;
		}

		if ( ! $valid ) {
			return $fallback;
		}
		return array(
			'type'      => 'claim',
			'label'     => (string) ( $action['label'] ?? $fallback['label'] ),
			'url'       => (string) $action['url'],
			'claim_url' => (string) ( $action['claim_url'] ?? '' ),
		);
	}

	/**
	 * "Contact for booking" from a discovered public contact, or null.
	 *
	 * Prefers the email (mailto:) over the booking page URL. The claim link
	 * stays as the secondary action.
	 *
	 * @param array $contact  { email, url }.
	 * @param array $fallback Fallback action (for claim_url).
	 * @return array|null
	 */
	public static function contact_action( array $contact, array $fallback ): ?array {
		$email = strtolower( trim( (string) ( $contact['email'] ?? '' ) ) );
		$url   = trim( (string) ( $contact['url'] ?? '' ) );
		$base  = array(
			'type'      => 'contact',
			'label'     => __( 'Contact for booking', 'extrachill-events' ),
			'claim_url' => (string) ( $fallback['claim_url'] ?? '' ),
		);

		if ( '' !== $email && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return $base + array(
				'url'          => 'mailto:' . $email,
				'contact_type' => 'email',
			);
		}
		if ( '' !== $url && preg_match( '#^https?://[^/\s]+#i', $url ) ) {
			return $base + array(
				'url'          => $url,
				'contact_type' => 'url',
			);
		}
		return null;
	}

	/**
	 * Path for venues without booking: tell the venue, or claim it.
	 *
	 * @param array $venue Venue row.
	 * @return array
	 */
	public static function fallback_action( array $venue ): array {
		return array(
			'type'      => 'claim',
			'label'     => __( 'Tell this venue about Extra Chill', 'extrachill-events' ),
			'url'       => (string) ( $venue['url'] ?? '' ),
			'claim_url' => function_exists( 'extrachill_events_docs_url' ) ? extrachill_events_docs_url( 'managing-a-venue' ) : '',
		);
	}

	/**
	 * Default contact reader: venue term meta written by discovery.
	 *
	 * @param int $venue_id Venue term ID.
	 * @return array{email:string,url:string,checked_at:int}
	 */
	public static function default_venue_contact( int $venue_id ): array {
		if ( ! function_exists( 'get_term_meta' ) ) {
			return array(
				'email'      => '',
				'url'        => '',
				'checked_at' => 0,
			);
		}
		return ( new VenueContactDiscovery() )->contact( $venue_id );
	}

	/**
	 * Default scheduler: queue discovery through Action Scheduler.
	 *
	 * @param int[] $venue_ids Venue term IDs due a check.
	 */
	public static function default_schedule_contacts( array $venue_ids ): void {
		VenueContactDiscovery::schedule( $venue_ids );
	}

	/**
	 * Default venue action: let extrachill-booking replace the fallback.
	 *
	 * @param int   $venue_id Venue term ID.
	 * @param array $fallback Fallback action.
	 * @return mixed
	 */
	public static function default_venue_action( int $venue_id, array $fallback ) {
		return apply_filters( self::VENUE_ACTION_FILTER, $fallback, $venue_id );
	}

	/**
	 * Default limiter: the network rate-limit primitive, failing closed.
	 *
	 * @param string $key    Limiter key.
	 * @param int    $limit  Requests per window.
	 * @param int    $window Window seconds.
	 * @return true|int|\WP_Error
	 */
	public static function default_limiter( string $key, int $limit, int $window ) {
		if ( ! function_exists( 'extrachill_rate_limit_admit' ) ) {
			return new \WP_Error( 'rate_limit_unavailable', 'Rate limiter unavailable.' );
		}
		return extrachill_rate_limit_admit( $key, $limit, $window );
	}

	/**
	 * Default tracker: record the lookup through extrachill-analytics.
	 *
	 * The analytics writer stamps the shared is_bot verdict, so readers can
	 * use extrachill_analytics_human_events_sql().
	 *
	 * @param array $event_data Bounded, privacy-safe payload.
	 */
	public static function default_tracker( array $event_data ): void {
		if ( ! defined( 'EC_ANALYTICS_EVENT_BOOKING_INTEL_LOOKUP' ) || ! function_exists( 'wp_get_ability' ) ) {
			return;
		}
		$ability = wp_get_ability( 'extrachill/track-analytics-event' );
		if ( ! $ability ) {
			return;
		}
		$ability->execute(
			array(
				'event_type' => constant( 'EC_ANALYTICS_EVENT_BOOKING_INTEL_LOOKUP' ),
				'event_data' => $event_data,
			)
		);
	}

	/**
	 * Default Local Support source: the privacy-safe candidates ability.
	 *
	 * Only name, slug and permalink are kept; manager IDs and images never
	 * leave this method.
	 *
	 * @param string $city_slug   Canonical location slug.
	 * @param array  $genre_slugs Genre filter.
	 * @return array<int,array{slug:string,name:string,permalink:string}>
	 */
	public static function default_local_support( string $city_slug, array $genre_slugs ): array {
		if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( 'extrachill/artist-query-local-support-candidates' ) ) {
			return array();
		}
		$ability = wp_get_ability( 'extrachill/artist-query-local-support-candidates' );
		$input   = array(
			'producer'   => self::LOCAL_SUPPORT_PRODUCER,
			'scene_slug' => $city_slug,
		);
		if ( ! empty( $genre_slugs ) ) {
			$input['genres'] = array_values( $genre_slugs );
		}
		$result = $ability ? $ability->execute( $input ) : null;
		if ( ! is_array( $result ) || ! is_array( $result['candidates'] ?? null ) ) {
			return array();
		}

		$out = array();
		foreach ( array_slice( $result['candidates'], 0, self::MAX_ACTS ) as $candidate ) {
			$out[] = array(
				'slug'      => (string) ( $candidate['slug'] ?? '' ),
				'name'      => (string) ( $candidate['name'] ?? '' ),
				'permalink' => (string) ( $candidate['permalink'] ?? '' ),
			);
		}
		return $out;
	}
}
