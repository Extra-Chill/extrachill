<?php
/**
 * Canonical artist identity adapter tests.
 *
 * Canonical artists are main-site terms, profiles are artist-site posts and
 * shows are Events-site posts, read through Data Machine Events.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

final class EventsByArtistAbilityTest extends WP_UnitTestCase {

	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** @var array<int,array> Inputs the installed events-by-term ability ran with. */
	private array $delegated = array();

	/** @var string[] Mapping lock statements, in order. */
	private array $locks = array();

	/** @var callable|null Runs once, just before the mapping lock is taken. */
	private $before_lock = null;

	/** @var callable|null Whether a query should fail. */
	private $query_fails = null;

	public function set_up(): void {
		$this->enter_events_site();
		add_filter(
			'data_machine_events_events_by_term_result',
			function ( $result, $input ) {
				$this->delegated[] = $input;
				return $result;
			},
			10,
			2
		);
		add_filter( 'query', array( $this, 'watch_query' ) );
	}

	/** Every read must leave the request on the Events site. */
	protected function assert_post_conditions(): void {
		$this->assertSame( (int) ec_get_blog_id( 'events' ), get_current_blog_id() );
	}

	/** Record mapping locks, race the lock, and break chosen queries. */
	public function watch_query( $query ) {
		if ( str_contains( $query, 'ec_events_artist_mapping_' ) ) {
			$this->locks[] = str_contains( $query, 'GET_LOCK' ) ? 'acquire' : 'release';
			if ( $this->before_lock ) {
				$race              = $this->before_lock;
				$this->before_lock = null;
				$race();
			}
		}
		return $this->query_fails && ( $this->query_fails )( $query ) ? 'SELECT broken FROM ec_missing_table' : $query;
	}

	/** Run a callback while matching queries fail. */
	private function with_failing_query( callable $matches, callable $callback ) {
		global $wpdb;
		$this->query_fails = $matches;
		$suppressed        = $wpdb->suppress_errors( true );
		$result            = $callback();
		$wpdb->suppress_errors( $suppressed );
		$this->query_fails = null;
		return $result;
	}

	/** Match artist term reads on one site. */
	private function term_reads( string $site ): callable {
		$blog_id = (int) ec_get_blog_id( $site );
		return static fn( string $query ): bool => get_current_blog_id() === $blog_id && str_contains( $query, 'term_taxonomy' );
	}

	/** Match the reverse-mapping read. */
	private function claim_reads(): callable {
		return static fn( string $query ): bool => str_contains( $query, 'term_taxonomy' ) && str_contains( $query, EXTRACHILL_EVENTS_ARTIST_TERM_META );
	}

	private function on_main( callable $callback ) {
		return ec_with_blog( (int) ec_get_blog_id( 'main' ), $callback );
	}

	/** Create a main-site term, optionally mapped to an Events term. */
	private function canonical( string $name, int $events_term_id = 0, string $taxonomy = 'artist' ): int {
		$term_id = $this->on_main( fn(): int => $this->create_term( $taxonomy, $name ) );
		if ( $events_term_id ) {
			$this->map( $term_id, $events_term_id );
		}
		return $term_id;
	}

	private function map( int $canonical_id, int $events_term_id ): void {
		$this->on_main( static fn() => update_term_meta( $canonical_id, EXTRACHILL_EVENTS_ARTIST_TERM_META, $events_term_id ) );
	}

	/** Write a mapping the way another request would, past this request's cache. */
	private function map_elsewhere( int $canonical_id, int $events_term_id ): void {
		global $wpdb;
		$this->on_main(
			static fn() => $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A concurrent request's write.
				$wpdb->termmeta,
				array(
					'term_id'    => $canonical_id,
					'meta_key'   => EXTRACHILL_EVENTS_ARTIST_TERM_META, // phpcs:ignore WordPress.DB.SlowDBQuery -- Insert.
					'meta_value' => $events_term_id, // phpcs:ignore WordPress.DB.SlowDBQuery -- Insert.
				)
			)
		);
	}

	private function mapping( int $canonical_id ): int {
		return (int) $this->on_main( static fn() => get_term_meta( $canonical_id, EXTRACHILL_EVENTS_ARTIST_TERM_META, true ) );
	}

	/** Give a term a slug WordPress would have made unique. */
	private function force_slug( int $term_id, string $slug ): void {
		global $wpdb;
		$wpdb->update( $wpdb->terms, array( 'slug' => $slug ), array( 'term_id' => $term_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Legacy duplicate slug.
		clean_term_cache( $term_id, 'artist' );
	}

	private function lookup( int $canonical_id, array $input = array() ) {
		return extrachill_events_ability_events_by_artist( array( 'artist_term_id' => $canonical_id ) + $input );
	}

	private function assert_error( string $code, $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	private function owner_reference( string $kind, string $site, string $type, int $id ): string {
		return $kind . ':' . ec_get_blog_id( $site ) . ':' . $type . ':' . $id;
	}

	private function owner_shows( string $reference, int $limit = 10 ): array {
		return extrachill_events_ability_upcoming_shows_for_owner(
			array(
				'owner_reference' => $reference,
				'limit'           => $limit,
			)
		);
	}

	public function test_owner_ability_uses_the_existing_upcoming_query_for_all_owner_types(): void {
		$first     = $this->create_term( 'artist', 'The Drin' );
		$second    = $this->create_term( 'artist', "Steadman's Quest & Friends" );
		$venue     = $this->create_term( 'venue', 'Lo-Fi' );
		$promoter  = $this->create_term( 'promoter', 'Local Shows' );
		$owners    = array(
			'venue'    => $venue,
			'promoter' => $promoter,
		);
		$canonical = $this->canonical( 'The Drin', $first );
		$profile   = $this->create_artist_profile( $canonical );
		$event     = $this->create_event( array( 'post_title' => 'Local Show' ), '+3 days', $owners + array( 'artist' => array( $first, $second ) ) );
		$this->create_event( array( 'post_title' => 'Later Show' ), '+9 days', $owners + array( 'artist' => $first ) );
		$this->create_event( array( 'post_title' => 'Past Show' ), '-3 days', $owners + array( 'artist' => $first ) );

		$legacy = $this->lookup(
			$canonical,
			array(
				'scope'         => 'upcoming',
				'limit'         => 1,
				'allow_mapping' => false,
			)
		);
		$this->assertSame( array( $event ), array_column( $legacy['upcoming'], 'event_id' ) );
		$this->assertSame( 'Lo-Fi', $legacy['upcoming'][0]['venue_name'] );
		$this->assertArrayNotHasKey( 'artist_names', $legacy['upcoming'][0], 'Events By Artist output is unchanged.' );
		$this->assertSame( array(), $legacy['past'] );

		foreach (
			array(
				$this->owner_reference( 'post', 'artist', 'artist_profile', $profile ) => array( 'artist', $first ),
				$this->owner_reference( 'term', 'events', 'venue', $venue )            => array( 'venue', $venue ),
				$this->owner_reference( 'term', 'events', 'promoter', $promoter )      => array( 'promoter', $promoter ),
			) as $reference => list( $taxonomy, $term_id )
		) {
			$this->delegated = array();
			$result          = $this->owner_shows( $reference, 1 );
			// Lineups are decoded for plain-text rendering.
			$this->assertSame(
				array(
					'owner_type' => $taxonomy,
					'upcoming'   => array( $legacy['upcoming'][0] + array( 'artist_names' => array( 'The Drin', "Steadman's Quest & Friends" ) ) ),
				),
				$result,
				$reference
			);
			$this->assertArrayNotHasKey( 'ticket_offer', $result['upcoming'][0], 'Shows without a native offer are unchanged.' );
			$this->assertSame(
				array(
					array(
						'taxonomy' => $taxonomy,
						'term_id'  => $term_id,
						'scope'    => 'upcoming',
						'limit'    => 1,
					),
				),
				$this->delegated
			);
		}

		wp_set_object_terms( $event, array(), 'artist' );
		$result = $this->owner_shows( $this->owner_reference( 'term', 'events', 'venue', $venue ), 1 );
		$this->assertSame( array(), $result['upcoming'][0]['artist_names'], 'Shows without tagged artists have an empty lineup.' );

		$this->assertSame(
			array(
				'owner_type' => '',
				'upcoming'   => array(),
			),
			$this->owner_shows( $this->owner_reference( 'term', 'events', 'venue', 999999 ) )
		);
	}

	public function test_upcoming_shows_carry_the_calendar_ticket_offer(): void {
		$artist    = $this->create_term( 'artist', 'Band' );
		$venue     = $this->create_term( 'venue', 'Lo-Fi' );
		$canonical = $this->canonical( 'Band', $artist );
		$terms     = array(
			'artist' => $artist,
			'venue'  => $venue,
		);
		$open      = $this->create_event( array(), '+1 day', $terms );
		$sold_out  = $this->create_event( array(), '+2 days', $terms );
		$cancelled = $this->create_event( array(), '+3 days', $terms );
		$free      = $this->create_event( array(), '+4 days', $terms );
		$this->create_event( array(), '-4 days', $terms );
		$requests = array();
		$this->replace_ability(
			'extrachill/get-calendar-ticket-offers',
			static function ( $input ) use ( &$requests, $open, $sold_out, $cancelled ): array {
				$requests[] = array( get_current_blog_id(), $input );
				// The calendar summary keys offers by event URL, with or without a trailing slash.
				return array(
					'offers' => array(
						array(
							'url'   => untrailingslashit( get_permalink( $open ) ),
							'state' => 'open',
							'label' => 'Buy tickets — USD 30.00',
						),
						array(
							'url'   => trailingslashit( get_permalink( $sold_out ) ),
							'state' => 'sold_out',
							'label' => 'Sold out',
						),
						array(
							'url'   => get_permalink( $cancelled ),
							'state' => 'cancelled',
							'label' => 'Cancelled',
						),
					),
				);
			}
		);

		$result = $this->lookup(
			$canonical,
			array(
				'scope' => 'all',
				'limit' => 12,
			)
		);

		$this->assertSame(
			array( array( (int) ec_get_blog_id( 'events' ), array( 'events' => array( $open, $sold_out, $cancelled, $free ) ) ) ),
			$requests,
			'One batched read in Events context.'
		);
		$this->assertSame(
			array(
				'state' => 'open',
				'label' => 'Buy tickets — USD 30.00',
				'url'   => get_permalink( $open ) . '#buy-tickets',
			),
			$result['upcoming'][0]['ticket_offer'],
			'An open sale links to the checkout.'
		);
		$this->assertSame(
			array(
				'state' => 'sold_out',
				'label' => 'Sold out',
				'url'   => get_permalink( $sold_out ),
			),
			$result['upcoming'][1]['ticket_offer']
		);
		$this->assertSame(
			array(
				'state' => 'cancelled',
				'label' => 'Cancelled',
				'url'   => get_permalink( $cancelled ),
			),
			$result['upcoming'][2]['ticket_offer']
		);
		$this->assertArrayNotHasKey( 'ticket_offer', $result['upcoming'][3], 'Shows without native tickets get no offer.' );
		$this->assertCount( 1, $result['past'] );
		$this->assertArrayNotHasKey( 'ticket_offer', $result['past'][0], 'Past shows get no offer.' );

		$requests = array();
		$owner    = $this->owner_shows( $this->owner_reference( 'term', 'events', 'venue', $venue ), 4 );
		$this->assertSame( 'Buy tickets — USD 30.00', $owner['upcoming'][0]['ticket_offer']['label'], 'Link Page shows carry the same offer.' );
		$this->assertCount( 1, $requests );
	}

	public function test_owner_ability_rejects_invalid_references_without_querying(): void {
		$venue    = $this->create_term( 'venue', 'Lo-Fi' );
		$location = $this->create_term( 'location', 'Charleston' );
		$profiles = array();
		foreach ( array(
			'unbound'   => 'publish',
			'draft'     => 'draft',
			'published' => 'publish',
		) as $name => $status ) {
			$canonical         = $this->canonical( $name, $this->create_term( 'artist', $name ) );
			$profiles[ $name ] = $this->create_artist_profile( $canonical, $status );
			if ( 'unbound' === $name ) {
				$this->on_main( static fn() => delete_term_meta( $canonical, '_artist_profile_id' ) );
			}
		}

		foreach (
			array(
				$this->owner_reference( 'term', 'events', 'location', $location ),
				$this->owner_reference( 'term', 'artist', 'venue', $venue ),
				$this->owner_reference( 'post', 'events', 'artist_profile', $profiles['published'] ),
				$this->owner_reference( 'post', 'artist', 'artist_profile', $profiles['unbound'] ),
				$this->owner_reference( 'post', 'artist', 'artist_profile', $profiles['draft'] ),
				'malformed',
			) as $reference
		) {
			$this->assertSame(
				array(
					'owner_type' => '',
					'upcoming'   => array(),
				),
				$this->owner_shows( $reference ),
				$reference
			);
		}
		$this->assertSame( array(), $this->delegated );
		$this->assertSame( 'artist', $this->owner_shows( $this->owner_reference( 'post', 'artist', 'artist_profile', $profiles['published'] ) )['owner_type'] );
	}

	public function test_owner_ability_is_rest_visible_and_read_only(): void {
		$ability = wp_get_ability( 'extrachill-events/upcoming-shows-for-owner' );
		$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
		$this->assertTrue( $ability->get_meta_item( 'annotations' )['readonly'] );
		$this->assertSame(
			array(
				'owner_type' => '',
				'upcoming'   => array(),
			),
			$ability->execute( array( 'owner_reference' => 'malformed' ) )
		);
	}

	public function test_canonical_mapping_survives_renamed_slugs(): void {
		$local     = $this->create_term( 'artist', 'Renamed Events' );
		$canonical = $this->canonical( 'Renamed Main', $local );

		$this->assertSame( $local, $this->lookup( $canonical )['term_id'] );
		$this->assertCount( 1, $this->delegated );
		$this->assertArrayNotHasKey( 'term_slug', $this->delegated[0] );
	}

	public function test_missing_mapping_fails_closed_when_no_slug_matches(): void {
		$this->assert_error( 'artist_mapping_missing', $this->lookup( $this->canonical( 'Main Only' ) ) );
	}

	public function test_canonical_identity_cannot_be_overridden_by_legacy_slug(): void {
		$this->create_term( 'artist', 'Other Band' );

		$this->assert_error( 'artist_mapping_missing', $this->lookup( $this->canonical( 'Canonical Band' ), array( 'term_slug' => 'other-band' ) ) );
	}

	public function test_missing_mapping_does_not_fall_back_to_a_matching_slug(): void {
		$canonical = $this->canonical( 'Shared Band' );
		$this->create_artist_profile( $canonical );
		$this->canonical( 'Other Name', $this->create_term( 'artist', 'Shared Band' ) );

		$this->assert_error( 'artist_mapping_missing', $this->lookup( $canonical ) );
	}

	public function test_newly_bound_artist_maps_lazily(): void {
		$local     = $this->create_term( 'artist', 'New Band' );
		$canonical = $this->canonical( 'New Band' );
		$this->create_artist_profile( $canonical );

		$this->assertSame( $local, $this->lookup( $canonical )['term_id'] );
		$this->assertSame( $local, $this->mapping( $canonical ) );
		$this->assertSame( array( 'acquire', 'release' ), $this->locks );

		$this->assertSame( $local, extrachill_events_resolve_artist_term( $canonical )['term_id'] );
		$this->assertSame( array( 'acquire', 'release' ), $this->locks, 'A stored mapping needs no lock.' );
	}

	public function test_lazy_mapping_requires_a_bound_artist_and_unambiguous_slug(): void {
		$canonical = $this->canonical( 'Band' );
		$this->create_term( 'artist', 'Band' );
		$this->assert_error( 'artist_mapping_missing', extrachill_events_resolve_artist_term( $canonical ) );

		$this->create_artist_profile( $canonical );
		$this->force_slug( $this->create_term( 'artist', 'Second Band' ), 'band' );
		$this->assert_error( 'artist_mapping_missing', extrachill_events_resolve_artist_term( $canonical ) );
		$this->assertSame( 0, $this->mapping( $canonical ) );
	}

	public function test_lazy_mapping_rejects_ambiguous_canonical_slug(): void {
		$canonical = $this->canonical( 'Band' );
		$duplicate = $this->canonical( 'Second Band' );
		$this->on_main( fn() => $this->force_slug( $duplicate, 'band' ) );
		$this->create_term( 'artist', 'Band' );
		$this->create_artist_profile( $canonical );

		$this->assert_error( 'artist_mapping_missing', extrachill_events_resolve_artist_term( $canonical ) );
		$this->assertSame( 0, $this->mapping( $canonical ) );
	}

	public function test_lazy_mapping_preserves_read_errors_without_writing(): void {
		$canonical = $this->canonical( 'Band' );
		$this->create_term( 'artist', 'Band' );
		$this->create_artist_profile( $canonical );
		$resolve = static fn() => extrachill_events_resolve_artist_term( $canonical );

		$this->assert_error( 'artist_term_query_failed', $this->with_failing_query( $this->term_reads( 'events' ), $resolve ) );
		$this->assertSame( array(), $this->locks );
		$this->assert_error( 'artist_mapping_claims_query_failed', $this->with_failing_query( $this->claim_reads(), $resolve ) );
		$this->assertSame( 0, $this->mapping( $canonical ) );
		$this->assertSame( array( 'acquire', 'release' ), $this->locks );
	}

	public function test_lazy_mapping_does_not_overwrite_a_concurrent_mapping(): void {
		$canonical = $this->canonical( 'Band' );
		$this->create_term( 'artist', 'Band' );
		$explicit = $this->create_term( 'artist', 'Explicit Mapping' );
		$this->create_artist_profile( $canonical );
		$this->before_lock = fn() => $this->map_elsewhere( $canonical, $explicit );

		$this->assertSame( $explicit, extrachill_events_resolve_artist_term( $canonical )['term_id'] );
		$this->assertSame( $explicit, $this->mapping( $canonical ) );
	}

	public function test_lazy_mapping_rechecks_claims_under_lock(): void {
		$canonical = $this->canonical( 'Band' );
		$racer     = $this->canonical( 'Racer' );
		$local     = $this->create_term( 'artist', 'Band' );
		$this->create_artist_profile( $canonical );
		$this->before_lock = fn() => $this->map_elsewhere( $racer, $local );

		$this->assert_error( 'artist_mapping_missing', extrachill_events_resolve_artist_term( $canonical ) );
		$this->assertSame( 0, $this->mapping( $canonical ) );
		$this->assertSame( array( 'acquire', 'release' ), $this->locks );
	}

	public function test_lazy_mapping_write_failure_is_retryable(): void {
		$canonical = $this->canonical( 'Band' );
		$local     = $this->create_term( 'artist', 'Band' );
		$this->create_artist_profile( $canonical );
		add_filter( 'update_term_metadata', '__return_false' );

		$this->assert_error( 'artist_mapping_write_failed', extrachill_events_resolve_artist_term( $canonical ) );
		remove_filter( 'update_term_metadata', '__return_false' );
		$this->assertSame( $local, extrachill_events_resolve_artist_term( $canonical )['term_id'] );
	}

	public function test_deleted_or_wrong_taxonomy_local_terms_are_stale(): void {
		$deleted   = $this->create_term( 'artist', 'Band' );
		$canonical = $this->canonical( 'Band', $deleted );
		wp_delete_term( $deleted, 'artist' );
		$this->map( $canonical, $deleted );
		$this->assert_error( 'stale_artist_mapping', $this->lookup( $canonical ) );

		$this->map( $canonical, $this->create_term( 'festival', 'Band' ) );
		$this->assert_error( 'stale_artist_mapping', $this->lookup( $canonical ) );
	}

	public function test_deleted_or_wrong_taxonomy_canonical_terms_are_rejected(): void {
		$canonical = $this->canonical( 'Band' );
		$this->on_main( static fn() => wp_delete_term( $canonical, 'artist' ) );
		$this->assert_error( 'invalid_canonical_artist', $this->lookup( $canonical ) );

		$this->assert_error( 'invalid_canonical_artist', $this->lookup( $this->canonical( 'Band', 0, 'festival' ) ) );
	}

	public function test_duplicate_local_claims_are_rejected(): void {
		$local     = $this->create_term( 'artist', 'Local' );
		$canonical = $this->canonical( 'One', $local );
		$this->canonical( 'Two', $local );

		$this->assert_error( 'duplicate_artist_mapping', $this->lookup( $canonical ) );
	}

	public function test_empty_reverse_claim_result_with_database_error_fails_closed(): void {
		$canonical = $this->canonical( 'One', $this->create_term( 'artist', 'Local' ) );

		$this->assert_error( 'artist_mapping_claims_query_failed', $this->with_failing_query( $this->claim_reads(), fn() => $this->lookup( $canonical ) ) );
	}

	/** @dataProvider term_sites */
	public function test_term_database_error_is_propagated( string $site ): void {
		$canonical = $this->canonical( 'One', $this->create_term( 'artist', 'Local' ) );

		$result = $this->with_failing_query( $this->term_reads( $site ), static fn() => extrachill_events_resolve_artist_term( $canonical ) );

		$this->assert_error( 'artist_term_query_failed', $result );
		$this->assertSame( 503, $result->get_error_data()['status'] );
	}

	public static function term_sites(): array {
		return array(
			'canonical term' => array( 'main' ),
			'local term'     => array( 'events' ),
		);
	}

	public function test_slug_only_lookup_is_rejected(): void {
		$this->create_term( 'artist', 'Legacy Band' );

		$this->assert_error( 'missing_artist_identity', extrachill_events_ability_events_by_artist( array( 'term_slug' => 'legacy-band' ) ) );
		$this->assertSame( array(), $this->delegated );
	}

	public function test_input_schema_requires_only_a_canonical_id(): void {
		$schema = wp_get_ability( 'extrachill-events/events-by-artist' )->get_input_schema();
		$this->assertSame( array( 'artist_term_id' ), $schema['required'] );
		$this->assertArrayNotHasKey( 'term_slug', $schema['properties'] );
	}
}
