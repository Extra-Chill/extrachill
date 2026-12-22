<?php
/**
 * Genre vocabulary, alias resolution, seeding and enforcement.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class GenreVocabularyTest extends WP_UnitTestCase {
	use NetworkSiteFixtures;

	private const VOCABULARY = array(
		'rock'              => 'Rock',
		'alternative'       => 'Alternative',
		'indie'             => 'Indie',
		'punk'              => 'Punk',
		'metal'             => 'Metal',
		'hip-hop'           => 'Hip-Hop',
		'rnb'               => 'R&B',
		'soul-funk'         => 'Soul/Funk',
		'electronic'        => 'Electronic',
		'jam'               => 'Jam',
		'jazz'              => 'Jazz',
		'blues'             => 'Blues',
		'folk-americana'    => 'Folk/Americana',
		'country'           => 'Country',
		'bluegrass'         => 'Bluegrass',
		'pop'               => 'Pop',
		'reggae'            => 'Reggae',
		'latin'             => 'Latin',
		'world'             => 'World',
		'classical'         => 'Classical',
		'singer-songwriter' => 'Singer-Songwriter',
	);

	protected static function network_site_keys(): array {
		return array( 'events' );
	}

	private function genre_slugs(): array {
		return get_terms(
			array(
				'taxonomy'   => 'genre',
				'hide_empty' => false,
				'fields'     => 'slugs',
				'orderby'    => 'term_id',
			)
		);
	}

	/** Start from a site that was never seeded. */
	private function clear_genres(): void {
		foreach ( get_terms( array( 'taxonomy' => 'genre', 'hide_empty' => false, 'fields' => 'ids' ) ) as $term_id ) {
			wp_delete_term( $term_id, 'genre' );
		}
		delete_option( EXTRACHILL_NETWORK_GENRE_SEED_OPTION );
	}

	/** Use a vocabulary this process has not seeded yet: the seeder remembers hashes per request. */
	private function use_vocabulary( array $vocabulary ): string {
		remove_all_filters( 'extrachill_network_genre_vocabulary' );
		add_filter( 'extrachill_network_genre_vocabulary', static fn() => $vocabulary );
		return md5( (string) wp_json_encode( $vocabulary ) );
	}

	public function test_hooks_are_registered(): void {
		$this->assertSame( 10, has_action( 'init', 'extrachill_network_maybe_seed_genre_vocabulary' ) );
		$this->assertSame( 10, has_filter( 'datamachine_taxonomy_tool_parameter', 'extrachill_network_filter_genre_tool_parameter' ) );
		$this->assertSame( 10, has_filter( 'datamachine_taxonomy_assign_value', 'extrachill_network_filter_genre_assign_value' ) );
	}

	public function test_default_vocabulary_is_canonical_and_ordered(): void {
		$this->assertSame( self::VOCABULARY, extrachill_network_get_genre_vocabulary() );
		$this->assertSame( self::VOCABULARY, extrachill_network_default_genre_vocabulary() );
	}

	/** @dataProvider provide_single_values */
	public function test_resolves_one_value( $value, string $expected ): void {
		$this->assertSame( $expected, extrachill_network_resolve_genre( $value ) );
	}

	public static function provide_single_values(): array {
		return array(
			'name'              => array( 'Rock', 'rock' ),
			'slug'              => array( 'hip-hop', 'hip-hop' ),
			'spaced slug'       => array( 'Hip Hop', 'hip-hop' ),
			'R&B'               => array( 'R&B', 'rnb' ),
			'singer songwriter' => array( 'Singer Songwriter', 'singer-songwriter' ),
			'EDM alias'         => array( 'EDM', 'electronic' ),
			'unknown'           => array( 'idk', '' ),
			'empty'             => array( '', '' ),
			'non-scalar'        => array( array( 'rock' ), '' ),
		);
	}

	/** @dataProvider provide_multiple_values */
	public function test_resolves_many_values( string $value, array $expected, int $cap = 3 ): void {
		$this->assertSame( $expected, extrachill_network_resolve_genres( $value, $cap ) );
	}

	public static function provide_multiple_values(): array {
		return array(
			'slash deduped'        => array( 'Rap/Hip-Hop', array( 'hip-hop' ) ),
			'comma in order'       => array( 'Hip Hop, RNB', array( 'hip-hop', 'rnb' ) ),
			'aliases'              => array( 'Alternative, progrock, emo', array( 'alternative', 'rock', 'punk' ) ),
			'unknown'              => array( 'idk', array() ),
			'same target'          => array( 'Electronic/Downtempo', array( 'electronic' ) ),
			'default cap'          => array( 'rock, punk, jazz, blues, pop', array( 'rock', 'punk', 'jazz' ) ),
			'explicit cap'         => array( 'rock, punk, jazz, blues, pop', array( 'rock', 'punk', 'jazz', 'blues' ), 4 ),
			'compound ampersand'   => array( 'R&B', array( 'rnb' ) ),
			'delimiting ampersand' => array( 'Hip-Hop & R&B', array( 'hip-hop', 'rnb' ) ),
			'and'                  => array( 'rock and jazz', array( 'rock', 'jazz' ) ),
		);
	}

	public function test_cap_defaults_to_three(): void {
		$this->assertSame( array( 'rock', 'punk', 'jazz' ), extrachill_network_resolve_genres( 'rock, punk, jazz, blues, pop' ) );
	}

	public function test_unknown_values_are_reported_once_as_typed(): void {
		$this->assertSame( array( 'Shoegaze', 'idk' ), extrachill_network_unrecognized_genres( 'Rock, Shoegaze/Jazz, idk, idk, R&B, ' ) );
		$this->assertSame( array(), extrachill_network_unrecognized_genres( '' ) );
	}

	public function test_vocabulary_filter_replaces_the_list(): void {
		$this->use_vocabulary( array( 'weird' => 'Weird' ) );
		$this->assertSame( array( 'weird' => 'Weird' ), extrachill_network_get_genre_vocabulary() );
		$this->assertSame( 'weird', extrachill_network_resolve_genre( 'Weird' ) );
		$this->assertSame( '', extrachill_network_resolve_genre( 'rock' ) );
	}

	public function test_aliases_outside_the_vocabulary_are_dropped(): void {
		add_filter(
			'extrachill_network_genre_aliases',
			static fn( $aliases ) => $aliases + array(
				'zzz'  => 'jazz',
				'zzz2' => 'not-a-genre',
			)
		);
		$this->assertSame( 'jazz', extrachill_network_resolve_genre( 'zzz' ) );
		$this->assertSame( '', extrachill_network_resolve_genre( 'zzz2' ) );
	}

	public function test_tool_parameter_is_narrowed_to_the_vocabulary(): void {
		$genre = get_taxonomy( 'genre' );
		$param = apply_filters(
			'datamachine_taxonomy_tool_parameter',
			array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => 'Assign genre for this post.',
			),
			$genre,
			array(),
			'post'
		);
		$this->assertSame( 'array', $param['type'] );
		$this->assertSame(
			array(
				'type' => 'string',
				'enum' => array_values( self::VOCABULARY ),
			),
			$param['items']
		);
		$this->assertSame( 3, $param['maxItems'] );
		$this->assertStringContainsString( 'closed vocabulary', $param['description'] );
		$this->assertIsArray( extrachill_network_filter_genre_tool_parameter( 'junk', $genre, array(), 'post' ) );

		$untouched = array( 'type' => 'array' );
		$this->assertSame( $untouched, extrachill_network_filter_genre_tool_parameter( $untouched, get_taxonomy( 'festival' ), array(), 'post' ) );
	}

	public function test_assigned_values_resolve_to_existing_terms(): void {
		$this->clear_genres();
		$ids = array();
		foreach ( array( 'rock', 'hip-hop', 'rnb', 'punk', 'jazz', 'blues' ) as $slug ) {
			$ids[ $slug ] = (string) wp_insert_term( self::VOCABULARY[ $slug ], 'genre', array( 'slug' => $slug ) )['term_id'];
		}
		$this->register_owner_post_type( 'data_machine_events' );
		$event  = self::factory()->post->create( array( 'post_type' => 'data_machine_events' ) );
		$post   = self::factory()->post->create();
		$assign = static fn( $value, string $taxonomy, int $post_id ) => apply_filters( 'datamachine_taxonomy_assign_value', $value, $taxonomy, $post_id );

		$this->assertSame( '', $assign( array( 'Rock', 'rap' ), 'genre', $event ), 'Events never receive a genre' );
		$this->assertSame( array( $ids['hip-hop'], $ids['rnb'] ), $assign( array( 'rap', 'RNB' ), 'genre', $post ) );
		$this->assertSame( array( $ids['rock'] ), $assign( array( 'idk', 'Rock' ), 'genre', $post ) );
		$this->assertSame( '', $assign( array( 'idk' ), 'genre', $post ) );
		$this->assertSame( array( $ids['rock'], $ids['punk'], $ids['jazz'] ), $assign( array( 'Rock', 'Punk', 'Jazz', 'Blues' ), 'genre', $post ) );
		$this->assertSame( 'Jazz Fest', $assign( 'Jazz Fest', 'festival', $post ) );
	}

	public function test_seeding_creates_missing_terms_once_and_never_deletes(): void {
		$this->clear_genres();
		$vocabulary = array_reverse( self::VOCABULARY );
		$hash       = $this->use_vocabulary( $vocabulary );
		extrachill_network_maybe_seed_genre_vocabulary();
		$this->assertSame( array_keys( $vocabulary ), $this->genre_slugs() );
		$this->assertCount( 21, $this->genre_slugs() );
		$this->assertSame( $hash, get_option( EXTRACHILL_NETWORK_GENRE_SEED_OPTION ) );

		$created = did_action( 'created_genre' );
		extrachill_network_maybe_seed_genre_vocabulary();
		$this->assertSame( $created, did_action( 'created_genre' ), 'Unchanged vocabulary is not seeded again' );

		$this->use_vocabulary( array( 'world-fusion' => 'World Fusion' ) + $vocabulary );
		extrachill_network_maybe_seed_genre_vocabulary();
		$this->assertSame( $created + 1, did_action( 'created_genre' ) );
		$this->assertSame( array_merge( array_keys( $vocabulary ), array( 'world-fusion' ) ), $this->genre_slugs() );

		$this->use_vocabulary( array( 'only-one' => 'Only One' ) );
		extrachill_network_maybe_seed_genre_vocabulary();
		$this->assertCount( 23, $this->genre_slugs(), 'Terms that left the vocabulary are kept' );
	}

	public function test_seeding_skips_other_sites_and_a_missing_taxonomy(): void {
		$this->clear_genres();
		$this->use_vocabulary( array( 'skipped-genre' => 'Skipped Genre' ) );
		$this->on_site(
			'events',
			function () {
				extrachill_network_maybe_seed_genre_vocabulary();
				$this->assertSame( array(), $this->genre_slugs() );
				$this->assertFalse( get_option( EXTRACHILL_NETWORK_GENRE_SEED_OPTION ) );
			}
		);

		unregister_taxonomy( 'genre' );
		try {
			extrachill_network_maybe_seed_genre_vocabulary();
		} finally {
			extrachill_network_register_taxonomies();
		}
		$this->assertSame( array(), $this->genre_slugs() );
		$this->assertFalse( get_option( EXTRACHILL_NETWORK_GENRE_SEED_OPTION ) );
	}
}
