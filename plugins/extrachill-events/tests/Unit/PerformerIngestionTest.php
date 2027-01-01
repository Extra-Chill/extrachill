<?php
/**
 * Regression coverage for music billing and performer terms.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachine\Core\WordPress\TaxonomyHandler;
use DataMachine\Core\WordPress\TermAliases;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;
use ExtraChillEvents\Providers\EventSourceIntakeProvider;

/** Exercise real artist terms and published event relationships on the current site. */
final class PerformerIngestionTest extends WP_UnitTestCase {
	private bool $registered_artist;
	private bool $attached_artist;
	private static bool $created_dates_table;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		self::$created_dates_table = ! EventDatesTable::table_exists();
		if ( self::$created_dates_table ) {
			EventDatesTable::create_table();
		}
	}

	public static function tear_down_after_class(): void {
		global $wpdb;
		if ( self::$created_dates_table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', EventDatesTable::table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable test schema.
		}
		parent::tear_down_after_class();
	}

	public function set_up(): void {
		parent::set_up();
		$this->registered_artist = ! taxonomy_exists( 'artist' );
		$this->attached_artist   = ! is_object_in_taxonomy( 'data_machine_events', 'artist' );
		if ( $this->registered_artist ) {
			register_taxonomy( 'artist', 'data_machine_events' );
		} elseif ( $this->attached_artist ) {
			register_taxonomy_for_object_type( 'artist', 'data_machine_events' );
		}
		extrachill_events_init_music_ingestion();
	}

	public function tear_down(): void {
		if ( $this->registered_artist ) {
			unregister_taxonomy( 'artist' );
		} elseif ( $this->attached_artist ) {
			unregister_taxonomy_for_object_type( 'artist', 'data_machine_events' );
		}
		parent::tear_down();
	}

	/** Seed an artist's event history. */
	private function artist_with_shows( string $name, int $count, string $status = 'publish', string $type = 'data_machine_events' ): int {
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'artist', 'name' => $name ) );
		for ( $i = 0; $i < $count; ++$i ) {
			$event_id = self::factory()->post->create( array( 'post_type' => $type, 'post_status' => $status ) );
			$this->assertNotWPError( wp_set_object_terms( $event_id, $term_id, 'artist' ) );
		}
		return $term_id;
	}

	/** @dataProvider established_names */
	public function test_established_names( string $artist, string $billing, array $expected ): void {
		$this->artist_with_shows( $artist, 2 );
		$this->assertSame( $expected, extrachill_events_split_performers( array(), $billing ) );
	}

	public static function established_names(): array {
		return array(
			'comma'           => array( 'Earth, Wind &amp; Fire', 'Earth, Wind & Fire', array( 'Earth, Wind & Fire' ) ),
			'plus'            => array( 'Dan + Shay', 'Dan + Shay', array( 'Dan + Shay' ) ),
			'creator'         => array( 'Tyler, The Creator', 'Tyler, The Creator', array( 'Tyler, The Creator' ) ),
			'feet'            => array( '10 Ft. Ganja Plant', '10 Ft. Ganja Plant', array( '10 Ft. Ganja Plant' ) ),
			'slash'           => array( 'A / B', 'A / B', array( 'A / B' ) ),
			'feat'            => array( 'A feat. B', 'A feat. B', array( 'A feat. B' ) ),
			'featuring'       => array( 'A featuring B', 'A featuring B', array( 'A featuring B' ) ),
			'not across with' => array( 'Citizen w/ Hotline TNT', 'Citizen w/ Hotline TNT', array( 'Citizen', 'Hotline TNT' ) ),
			'not across semi' => array( 'WOLF; Sunny Side Down', 'WOLF; Sunny Side Down', array( 'WOLF', 'Sunny Side Down' ) ),
			'all caps'        => array( 'Earth, Wind & Fire', 'EARTH, WIND & FIRE', array( 'EARTH, WIND & FIRE' ) ),
			'and for &'       => array( 'Earth, Wind &amp; Fire', 'Earth, Wind and Fire', array( 'Earth, Wind and Fire' ) ),
			'extra space'     => array( 'Dan + Shay', 'Dan  + Shay', array( 'Dan  + Shay' ) ),
			'accent differs'  => array( 'Cafe, Noir', 'Café, Noir', array( 'Café', 'Noir' ) ),
			'leading and'     => array( 'and I, You', 'and I, You', array( 'and I, You' ) ),
			'restored later'  => array( 'and I, You', 'Opener; and I, You', array( 'Opener', 'and I, You' ) ),
			'exact only'      => array( 'A + B', 'A / B', array( 'A', 'B' ) ),
		);
	}

	public function test_longest_match_anywhere_in_bill(): void {
		$this->artist_with_shows( 'Earth, Wind & Fire', 2 );
		$this->assertSame( array( 'Chicago', 'Earth, Wind & Fire', 'Closer' ), extrachill_events_split_performers( array(), 'Chicago, Earth, Wind & Fire, Closer' ) );

		$this->artist_with_shows( 'Chicago, Crosby', 2 );
		$this->artist_with_shows( 'Crosby, Stills', 2 );
		$this->artist_with_shows( 'Crosby, Stills, Nash & Young', 2 );
		$this->assertSame( array( 'Chicago', 'Crosby, Stills, Nash & Young', 'Closer' ), extrachill_events_split_performers( array(), 'Chicago, Crosby, Stills, Nash & Young, Closer' ) );
	}

	public function test_parts_must_all_have_strictly_more_shows(): void {
		$joined = 'Dan + Shay';
		$this->artist_with_shows( $joined, 2 );
		$this->artist_with_shows( 'Dan', 3 );
		$shay = $this->artist_with_shows( 'Shay', 2 );
		$this->assertSame( array( $joined ), extrachill_events_split_performers( array(), $joined ) );
		$this->assertNotWPError( wp_set_object_terms( self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) ), $shay, 'artist' ) );
		$this->assertSame( array( 'Dan', 'Shay' ), extrachill_events_split_performers( array(), $joined ) );
	}

	public function test_only_published_events_count(): void {
		$term  = $this->artist_with_shows( 'A + B', 1 );
		$draft = self::factory()->post->create( array( 'post_type' => 'data_machine_events', 'post_status' => 'draft' ) );
		$this->assertNotWPError( wp_set_object_terms( $draft, $term, 'artist' ) );
		$this->assertNotWPError( wp_set_object_terms( self::factory()->post->create(), $term, 'artist' ) );
		$this->assertSame( array( 'A', 'B' ), extrachill_events_split_performers( array(), 'A + B' ) );
	}

	public function test_large_bill_still_splits(): void {
		$this->artist_with_shows( 'A + B', 2 );
		$names = array_merge( array( 'A', 'B' ), array_map( static fn( $n ) => 'Act ' . $n, range( 1, 31 ) ) );
		$this->assertSame( $names, extrachill_events_split_performers( array(), 'A + ' . implode( '; ', array_slice( $names, 1 ) ) ) );
	}

	/** @dataProvider punctuation_cases */
	public function test_punctuation_without_artist_history( string $billing, array $expected ): void {
		$this->assertSame( $expected, extrachill_events_split_performers( array(), $billing ) );
	}

	public static function punctuation_cases(): array {
		$cases = array(
			'no established term' => array( 'Crosby, Stills & Nash', array( 'Crosby', 'Stills & Nash' ) ),
			'number comma'        => array( '10,000 Maniacs, Closer', array( '10,000 Maniacs', 'Closer' ) ),
			'encoded semicolon'   => array( 'WOLF &amp; Friends; Sunny Side Down', array( 'WOLF & Friends', 'Sunny Side Down' ) ),
			'annotation'          => array( 'A (guitar; vocals); B', array( 'A (guitar; vocals)', 'B' ) ),
			'featured credit'     => array( 'A (feat. B; C); D', array( 'A', 'B; C', 'D' ) ),
			'oxford comma'        => array( 'A, B, and C', array( 'A', 'B', 'C' ) ),
			'later acts only'     => array( 'and A, &amp; B, and C, And D', array( 'and A', 'B', 'C', 'And D' ) ),
			'empty leading part'  => array( ', and A', array( 'and A' ) ),
			'single act'          => array( 'and A', array( 'and A' ) ),
		);
		foreach ( array( 'Jr.', 'Sr.', 'II', 'III', 'IV', 'PhD', 'MD' ) as $suffix ) {
			$name             = 'Guitar Slim, ' . $suffix;
			$cases[ $suffix ] = array( 'Opener, ' . $name . ', Closer', array( 'Opener', $name, 'Closer' ) );
		}
		return $cases;
	}

	public function test_exact_placeholder_names_only(): void {
		$placeholders = array(
			'TBD', 'TBA', 'TBC', 'Lineup TBA', 'Unknown Artist', 'Various', 'Various Artists', 'Various DJs',
			'Various Performers', 'Various Comedians', 'Special Guest', 'Special Guests', 'Special Guest DJ',
			'Special Guest DJs', 'Guest DJ', 'Guest DJs', 'Local DJs', 'Local Bands', 'Local Musicians', 'Open Mic',
			'Open Mic Night', 'Open Mic Performers', 'Open Mic Participants', 'Support', 'More', 'additional performers TBA', 'additional act TBA',
			'Other Performers', 'Additional Artists', 'Additional Performers', 'Lineup Subject to Change', 'Friends',
		);
		foreach ( $placeholders as $name ) {
			$this->assertSame( '', extrachill_events_normalize_performer_name( strtoupper( $name ), 'artist' ), $name );
		}
		foreach ( array( 'Local H', 'Local Natives', 'Unknown Mortal Orchestra', 'The Open Mics', 'More Than Music', 'Various Artists Orchestra', 'Friends of the Band' ) as $name ) {
			$this->assertSame( $name, extrachill_events_normalize_performer_name( $name, 'artist' ), $name );
		}
		$this->assertSame( 'TBA', extrachill_events_normalize_performer_name( 'TBA', 'performer' ) );
	}

	public function test_filler_names_with_optional_billing_prefixes(): void {
		$placeholders = array(
			'MORE!', 'More!!', 'Guests', 'Guest Comedians', 'more artists', 'Other Bands', 'More Acts', 'Other DJs',
			'Additional DJ to be announced', 'and more', 'and Special Guests', 'and special guest', 'and guests',
			'and additional artists', 'with special guests', 'with guest comedians', 'and other performers',
			'and additional DJ to be announced', 'and three additional DJs', 'and three additional acts',
			'WITH 12 Additional Bands', 'Twenty-one Additional Performers', '& Friends', '&amp; Guests',
		);
		foreach ( $placeholders as $name ) {
			$this->assertSame( '', extrachill_events_normalize_performer_name( $name, 'artist' ), $name );
		}
		$this->assertSame( 'with special guests', extrachill_events_normalize_performer_name( 'with special guests', 'performer' ) );
	}

	public function test_real_names_are_not_rewritten_by_placeholder_check(): void {
		$names = array(
			'&friends', 'With Us', 'With Teeth', 'With Wolves', 'Plus One', 'The Guests', 'More Than Music',
			'The Other Band', 'and Delicate Steve', 'with Special Guests Orchestra', 'More! The Band', 'Extra Additional Acts',
		);
		foreach ( $names as $name ) {
			$this->assertSame( $name, extrachill_events_normalize_performer_name( $name, 'artist' ), $name );
		}
	}

	public function test_maintenance_overrides_leave_leak_cleanup_at_upstream_defaults(): void {
		$overrides = extrachill_events_performer_maintenance_overrides();

		$this->assertSame(
			array(
				'changed'   => 'apply',
				'archive'   => 'apply',
				'merge'     => 'apply',
				'unused'    => 'apply',
				'fragments' => 'apply',
			),
			$overrides['modes']
		);
		$this->assertSame(
			array(
				'archive_limit'  => 500,
				'merge_limit'    => 50,
				'unused_limit'   => 1000,
				'scan_limit'     => 50000,
				'fragment_limit' => 25000,
			),
			$overrides['limits']
		);
	}

	public function test_maintenance_filters_leave_the_main_site_unchanged(): void {
		$this->assertNotSame( ec_get_blog_id( 'events' ), get_current_blog_id() );
		$modes  = array_fill_keys( array( 'changed', 'archive', 'merge', 'unused', 'fragments', 'leaks' ), 'off' );
		$limits = array(
			'archive_limit'  => 5,
			'merge_limit'    => 5,
			'unused_limit'   => 5,
			'scan_limit'     => 5000,
			'fragment_limit' => 100,
			'leak_limit'     => 25,
		);
		$this->assertSame( 10, has_filter( 'datamachine_events_performer_maintenance_modes', 'extrachill_events_performer_maintenance_modes' ) );
		$this->assertSame( 10, has_filter( 'datamachine_events_performer_maintenance_limits', 'extrachill_events_performer_maintenance_limits' ) );
		$this->assertSame( $modes, apply_filters( 'datamachine_events_performer_maintenance_modes', $modes ) );
		$this->assertSame( $limits, apply_filters( 'datamachine_events_performer_maintenance_limits', $limits ) );
	}

	public function test_coverage_lookup_requires_a_published_post_with_the_same_artist_slug(): void {
		$artist = $this->artist_with_shows( 'Covered Artist', 1, 'draft', 'post' );
		$this->assertNotWPError( wp_set_object_terms( self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) ), $artist, 'artist' ) );
		$this->assertSame( array(), ec_network_artist_coverage_cards( 'covered-artist', 1, get_current_blog_id() ) );
		$this->assertNotWPError( wp_set_object_terms( self::factory()->post->create(), $artist, 'artist' ) );
		$this->assertCount( 1, ec_network_artist_coverage_cards( 'covered-artist', 1, get_current_blog_id() ) );
		$this->assertSame( array(), ec_network_artist_coverage_cards( 'different-slug', 1, get_current_blog_id() ) );

		$term = get_term( $artist, 'artist' );
		$this->assertInstanceOf( WP_Term::class, $term );
		$this->assertSame( 10, has_filter( 'datamachine_term_merge_blockers', array( EventSourceIntakeProvider::class, 'artist_unused_deletion_blockers' ) ) );
		$this->assertNotContains( 'artist_main_site_coverage', array_column( apply_filters( 'datamachine_term_merge_blockers', array(), $term, $term ), 'code' ) );
	}

	public function test_recorded_alias_wins_over_placeholder(): void {
		$artist   = $this->artist_with_shows( 'The Billed Act', 0 );
		$assigner = new EventTaxonomyAssigner();
		foreach ( array( 'TBA', 'with Special Guests' ) as $alias ) {
			$this->assertNotWPError( TermAliases::add( 'artist', $artist, $alias ) );
			$this->assertSame( array( $artist ), $assigner->mergeLineup( $alias, array() ) );
			$this->assertSame( array( $artist ), $assigner->mergeLineup( array( $alias ), array() ) );
		}
	}

	public function test_empty_normalized_names_do_not_reach_create_or_terms_only_update(): void {
		$assigner = new EventTaxonomyAssigner();
		$event    = self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) );
		$billing  = 'Headliner, and more; Various DJs; with special guests';
		$lineup   = $assigner->mergeLineup( $billing, array( 'Open Mic Night', 'MORE!' ) );
		$this->assertSame( array( 'Headliner' ), $lineup );

		// Create and regular update use assignPerformers; matched-event updates resolve and append terms.
		$handler = new TaxonomyHandler();
		$result  = $assigner->assignPerformers( $event, $lineup, 'skip', $handler );
		$this->assertTrue( $result['success'] );
		$this->assertNull( $assigner->assignPerformers( $event, $assigner->mergeLineup( 'TBD', array() ), 'skip', $handler ) );
		$terms = $assigner->resolvePerformerTerms( $assigner->mergeLineup( 'Another Act; TBC', array() ) );
		$this->assertNotWPError( $terms );
		$this->assertNotWPError( wp_set_object_terms( $event, $terms, 'artist', true ) );
		$this->assertSame( array( 'Another Act', 'Headliner' ), wp_get_object_terms( $event, 'artist', array( 'fields' => 'names' ) ) );
		foreach ( array( 'More', 'And More', 'Various DJs', 'with special guests', 'Open Mic Night', 'MORE!', 'TBD', 'TBC' ) as $name ) {
			$this->assertNull( term_exists( $name, 'artist' ) );
		}
	}
}
