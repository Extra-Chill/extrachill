<?php
/**
 * Canonical artist identity adapter tests.
 *
 * @package ExtraChillEvents\Tests
 */

// phpcs:disable -- Isolated WordPress test doubles.

use PHPUnit\Framework\TestCase;

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private array $data;
		public function __construct( string $code, string $message = '', array $data = array() ) {
			unset( $message );
			$this->code = $code;
			$this->data = $data;
		}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_data(): array {
			return $this->data;
		}
	}
}
if ( ! class_exists( 'WP_Term' ) ) {
	/** Term double: production slug reads keep only real WP_Term results. */
	final class WP_Term {
		public $term_id;
		public $slug;
		public $taxonomy;
		public function __construct( $term ) {
			foreach ( get_object_vars( $term ) as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action() {}
}
if ( ! function_exists( '__' ) ) {
	function __( $text ) {
		return $text;
	}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $value ) {
		return strtolower( trim( (string) $value ) );
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $value ) {
		return strtolower( trim( (string) $value ) );
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
}
if ( ! function_exists( 'ec_get_blog_id' ) ) {
	function ec_get_blog_id( $site ) {
		return array( 'main' => 1, 'artist' => 4, 'events' => 7 )[ $site ] ?? 0;
	}
}
if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return $GLOBALS['ec_artist_test']['blog_id'];
	}
}
if ( ! function_exists( 'switch_to_blog' ) ) {
	function switch_to_blog( $blog_id ) {
		$GLOBALS['ec_artist_test']['stack'][] = $GLOBALS['ec_artist_test']['blog_id'];
		$GLOBALS['ec_artist_test']['blog_id'] = (int) $blog_id;
	}
}
if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog() {
		$GLOBALS['ec_artist_test']['blog_id'] = array_pop( $GLOBALS['ec_artist_test']['stack'] );
	}
}
if ( ! function_exists( 'get_term' ) ) {
	function get_term( $term_id, $taxonomy = '' ) {
		$term = $GLOBALS['ec_artist_test']['terms'][ get_current_blog_id() ][ $term_id ] ?? null;
		return $term && ( '' === $taxonomy || $taxonomy === $term->taxonomy ) ? $term : null;
	}
}
if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy ) {
		foreach ( $GLOBALS['ec_artist_test']['terms'][ get_current_blog_id() ] ?? array() as $term ) {
			if ( $taxonomy === $term->taxonomy && $value === $term->{$field} ) {
				return $term;
			}
		}
		return false;
	}
}
if ( ! function_exists( 'get_term_meta' ) ) {
	function get_term_meta( $term_id, $key ) {
		return $GLOBALS['ec_artist_test']['meta'][ get_current_blog_id() ][ $term_id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'update_term_meta' ) ) {
	function update_term_meta( $term_id, $key, $value ) {
		if ( ! empty( $GLOBALS['ec_artist_test']['fail_updates'][ $term_id ] ) ) {
			return false;
		}
		$GLOBALS['ec_artist_test']['meta'][ get_current_blog_id() ][ $term_id ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( $name, $args ) {
		$GLOBALS['ec_artist_test']['registered'][ $name ] = $args;
	}
}
if ( ! function_exists( 'get_terms' ) ) {
	function get_terms( $args ) {
		if ( ! empty( $GLOBALS['ec_artist_test']['term_query_db_error'] ) || ! empty( $GLOBALS['ec_artist_test']['term_query_db_error_blogs'][ get_current_blog_id() ] ) ) {
			$GLOBALS['wpdb']->last_error = 'simulated empty term query database failure';
			return array();
		}
		if ( isset( $args['meta_key'] ) && ! empty( $GLOBALS['ec_artist_test']['mapping_claims_db_error'] ) ) {
			$GLOBALS['wpdb']->last_error = 'simulated empty mapping claims database failure';
			return array();
		}
		$terms = array_values( $GLOBALS['ec_artist_test']['terms'][ get_current_blog_id() ] ?? array() );
		$terms = array_values( array_filter( $terms, static fn( $term ) => $term->taxonomy === $args['taxonomy'] ) );
		if ( ! empty( $args['include'] ) ) {
			$include = array_map( 'intval', (array) $args['include'] );
			$terms   = array_values( array_filter( $terms, static fn( $term ) => in_array( (int) $term->term_id, $include, true ) ) );
		}
		if ( isset( $args['slug'] ) ) {
			$terms = array_values( array_filter( $terms, static fn( $term ) => $term->slug === $args['slug'] ) );
		}
		if ( isset( $args['meta_key'] ) ) {
			$terms = array_values(
				array_filter(
					$terms,
					static fn( $term ) => (int) get_term_meta( $term->term_id, $args['meta_key'], true ) === (int) $args['meta_value']
				)
			);
		}
		return 'ids' === ( $args['fields'] ?? '' ) ? array_map( static fn( $term ) => $term->term_id, $terms ) : $terms;
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, $default = false ) {
		return $GLOBALS['ec_artist_test']['options'][ get_current_blog_id() ][ $key ] ?? $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $key, $value ) {
		$GLOBALS['ec_artist_test']['options'][ get_current_blog_id() ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( $name = '' ) {
		return 'extrachill/get-calendar-ticket-offers' === $name ? ( $GLOBALS['ec_artist_test']['offers_ability'] ?? null ) : $GLOBALS['ec_artist_test']['ability'];
	}
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $value ) {
		return rtrim( (string) $value, '/\\' );
	}
}

/** Minimal advisory-lock database double for plain identity tests. */
final class EventsByArtistWpdb {
	public $last_error = '';
	public $release_result = 1;
	public $after_mapping_lock;
	public $locks = array();

	public function flush(): void {
		$this->last_error = '';
	}

	public function prepare( $query, ...$args ) {
		$i = 0;
		return preg_replace_callback(
			'/%[ds]/',
			static function ( $match ) use ( &$args, &$i ) {
				$value = $args[ $i++ ];
				return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
			},
			$query
		);
	}

	public function get_var( $query ) {
		$this->last_error = '';
		if ( false !== strpos( $query, 'GET_LOCK' ) ) {
			$this->locks[] = 'acquire';
			if ( is_callable( $this->after_mapping_lock ) ) {
				$callback = $this->after_mapping_lock;
				$this->after_mapping_lock = null;
				$callback();
			}
			return 1;
		}
		$this->locks[] = 'release';
		return $this->release_result;
	}
}

if ( ! function_exists( 'ec_get_artist_identity' ) ) {
	function ec_get_artist_identity( array $by ) {
		return $GLOBALS['ec_artist_test']['identities'][ $by['profile_id'] ] ?? null;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key, $single ) {
		return $GLOBALS['ec_artist_test']['post_meta'][ get_current_blog_id() ][ $post_id ][ $key ] ?? '';
	}
}

if ( ! function_exists( 'wp_get_object_terms' ) ) {
	function wp_get_object_terms( $object_id, $taxonomy, $args = array() ) {
		$GLOBALS['ec_artist_test']['object_terms_reads'][] = array( get_current_blog_id(), $object_id, $taxonomy, $args );
		return $GLOBALS['ec_artist_test']['object_terms'][ get_current_blog_id() ][ $object_id ][ $taxonomy ] ?? array();
	}
}

if ( ! function_exists( 'ec_with_blog' ) ) {
	function ec_with_blog( int $blog_id, callable $callback ) {
		if ( get_current_blog_id() === $blog_id ) {
			return $callback();
		}
		switch_to_blog( $blog_id );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}
}
require_once dirname( __DIR__, 4 ) . '/extrachill-artist-platform/contract.php';
require_once dirname( __DIR__, 3 ) . '/contract.php';
require_once dirname( __DIR__, 4 ) . '/extrachill-link-pages/inc/owner-reference.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/events-by-artist.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/upcoming-shows-for-owner.php';

final class EventsByArtistAbilityTest extends TestCase {
	private int $starting_blog_id = 7;
	private bool $switched_to_events_blog = false;
	private $original_ability_resolver;
	private bool $registered_test_category = false;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wpdb'] = new EventsByArtistWpdb();
		$this->original_ability_resolver     = $GLOBALS['ec_test_ability_resolver'] ?? null;
		// The calendar ticket offers ability is absent unless a test supplies one.
		$GLOBALS['ec_test_ability_resolver'] = static fn( $name = '' ) => 'extrachill/get-calendar-ticket-offers' === $name ? ( $GLOBALS['ec_artist_test']['offers_ability'] ?? null ) : ( $GLOBALS['ec_artist_test']['ability'] ?? null );
		$GLOBALS['ec_artist_test']           = array(
			'blog_id' => 7,
			'stack'   => array(),
			'terms'   => array( 1 => array(), 7 => array() ),
			'meta'    => array( 1 => array(), 7 => array() ),
			'options' => array( 1 => array(), 7 => array() ),
			'events'  => array( 44 => array( 'artists' => array() ) ),
			'fail_updates' => array(),
			'registered'   => array(),
		);
		if ( ! class_exists( 'WP_UnitTestCase' ) ) {
			$GLOBALS['wpdb'] = new EventsByArtistWpdb();
		}
		$events_blog_id = (int) ec_get_blog_id( 'events' );
		if ( get_current_blog_id() !== $events_blog_id ) {
			switch_to_blog( $events_blog_id );
			$this->switched_to_events_blog = true;
		}
		$this->starting_blog_id = get_current_blog_id();
		$GLOBALS['ec_artist_test']['ability'] = new class() {
			public function execute( array $input ): array {
				$GLOBALS['ec_artist_test']['delegated'] = $input;
				$term = get_term( $input['term_id'], 'artist' );
				return array(
					'taxonomy'  => 'artist',
					'term_id'   => $input['term_id'],
					'term_slug' => $term ? $term->slug : '',
					'found'     => true,
					'upcoming'  => array(),
					'past'      => array(),
				);
			}
		};
		if ( class_exists( 'WP_UnitTestCase' ) ) {
			$this->resetManagedFixture();
			if ( ! wp_has_ability_category( 'extrachill-events' ) ) {
				WP_Ability_Categories_Registry::get_instance()->register(
					'extrachill-events',
					array(
						'label'       => 'Extra Chill Events',
						'description' => 'Extra Chill Events abilities.',
					)
				);
			}
			if ( wp_has_ability( 'data-machine-events/events-by-term' ) ) {
				wp_unregister_ability( 'data-machine-events/events-by-term' );
			}
			if ( ! wp_has_ability_category( 'extrachill-events-tests' ) ) {
				$this->registered_test_category = true;
				WP_Ability_Categories_Registry::get_instance()->register(
					'extrachill-events-tests',
					array(
						'label'       => 'Extra Chill Events tests',
						'description' => 'Managed test abilities.',
					)
				);
			}
			WP_Abilities_Registry::get_instance()->register(
				'data-machine-events/events-by-term',
				array(
					'label'               => 'Events by term test',
					'description'         => 'Captures delegated artist input.',
					'category'            => 'extrachill-events-tests',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'taxonomy' => array( 'type' => 'string' ),
							'term_id'  => array( 'type' => 'integer' ),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'taxonomy'  => array( 'type' => 'string' ),
							'term_id'   => array( 'type' => 'integer' ),
							'term_slug' => array( 'type' => 'string' ),
							'found'     => array( 'type' => 'boolean' ),
							'upcoming'  => array( 'type' => 'array' ),
							'past'      => array( 'type' => 'array' ),
						),
					),
					'execute_callback'    => static function ( array $input ): array {
						$GLOBALS['ec_artist_test']['delegated'] = $input;
						$term = get_term( $input['term_id'], 'artist' );
						return array(
							'taxonomy'  => 'artist',
							'term_id'   => $input['term_id'],
							'term_slug' => $term ? $term->slug : '',
							'found'     => true,
							'upcoming'  => array(),
							'past'      => array(),
						);
					},
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	protected function tearDown(): void {
		if ( function_exists( 'wp_unregister_ability' ) && wp_has_ability( 'data-machine-events/events-by-term' ) ) {
			wp_unregister_ability( 'data-machine-events/events-by-term' );
		}
		if ( $this->registered_test_category && wp_has_ability_category( 'extrachill-events-tests' ) ) {
			wp_unregister_ability_category( 'extrachill-events-tests' );
		}
		if ( null === $this->original_ability_resolver ) {
			unset( $GLOBALS['ec_test_ability_resolver'] );
		} else {
			$GLOBALS['ec_test_ability_resolver'] = $this->original_ability_resolver;
		}
		if ( $this->switched_to_events_blog ) {
			restore_current_blog();
		}
		unset( $GLOBALS['ec_artist_test'] );
		parent::tearDown();
	}

	public function test_owner_ability_uses_the_existing_upcoming_query_for_all_owner_types(): void {
		$this->addTerm( 1, 101, 'band' );
		$this->addTerm( 7, 501, 'band' );
		$this->addTerm( 7, 502, 'lo-fi', 'venue' );
		$this->addTerm( 7, 503, 'local-shows', 'promoter' );
		$this->setMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );
		$GLOBALS['ec_artist_test']['identities'][10] = array( 'binding_valid' => true, 'status' => 'publish', 'term_id' => 101 );

		$show = array(
			'event_id'   => 44,
			'title'      => 'Local Show',
			'permalink'  => 'https://events.test/local-show/',
			'date_iso'   => '2030-06-14T20:00:00+00:00',
			'venue_name' => 'Lo-Fi',
		);
		// Lineups are read in Events-site context and decoded for plain-text rendering.
		$GLOBALS['ec_artist_test']['object_terms'][7][44]['artist'] = array( 'The Drin', 'Steadman&#039;s Quest', '' );
		$GLOBALS['ec_artist_test']['ability'] = new class( $show ) {
			private array $show;

			public function __construct( array $show ) {
				$this->show = $show;
			}

			public function execute( array $input ): array|WP_Error {
				$GLOBALS['ec_artist_test']['delegated'] = $input;
				if ( ! get_term( $input['term_id'], $input['taxonomy'] ) ) {
					return new WP_Error( 'invalid_term_id' );
				}
				return array(
					'upcoming' => array_slice( array( $this->show, array( 'title' => 'Later Show' ) ), 0, $input['limit'] ),
					'past'     => array( array( 'title' => 'Past Show' ) ),
				);
			}
		};

		$legacy = extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101, 'scope' => 'upcoming', 'limit' => 1, 'allow_mapping' => false ) );
		$this->assertSame( array( $show ), $legacy['upcoming'], 'Events By Artist output is unchanged.' );
		foreach ( array( 'post:4:artist_profile:10' => array( 'artist', 501 ), 'term:7:venue:502' => array( 'venue', 502 ), 'term:7:promoter:503' => array( 'promoter', 503 ) ) as $reference => list( $taxonomy, $term_id ) ) {
			$GLOBALS['ec_artist_test']['object_terms_reads'] = array();
			$result = extrachill_events_ability_upcoming_shows_for_owner( array( 'owner_reference' => $reference, 'limit' => 1 ) );
			$this->assertSame(
				array(
					'owner_type' => $taxonomy,
					'upcoming'   => array( $legacy['upcoming'][0] + array( 'artist_names' => array( 'The Drin', "Steadman's Quest" ) ) ),
				),
				$result,
				$reference
			);
			$this->assertArrayNotHasKey( 'ticket_offer', $result['upcoming'][0], 'Shows without a native offer are unchanged.' );
			$this->assertSame( array( 'taxonomy' => $taxonomy, 'term_id' => $term_id, 'scope' => 'upcoming', 'limit' => 1 ), $GLOBALS['ec_artist_test']['delegated'] );
			$this->assertSame( array( array( 7, 44, 'artist', array( 'fields' => 'names', 'orderby' => 'term_order' ) ) ), $GLOBALS['ec_artist_test']['object_terms_reads'] );
			$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
		}

		unset( $GLOBALS['ec_artist_test']['object_terms'][7][44] );
		$result = extrachill_events_ability_upcoming_shows_for_owner( array( 'owner_reference' => 'term:7:venue:502', 'limit' => 1 ) );
		$this->assertSame( array(), $result['upcoming'][0]['artist_names'], 'Shows without tagged artists have an empty lineup.' );

		$result = extrachill_events_ability_upcoming_shows_for_owner( array( 'owner_reference' => 'term:7:venue:999', 'limit' => 1 ) );
		$this->assertSame( array( 'owner_type' => '', 'upcoming' => array() ), $result );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_upcoming_shows_carry_the_calendar_ticket_offer(): void {
		$this->addTerm( 1, 101, 'band' );
		$this->addTerm( 7, 501, 'band' );
		$this->addTerm( 7, 502, 'lo-fi', 'venue' );
		$this->setMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );
		$upcoming = array(
			array( 'event_id' => 44, 'title' => 'Open Show', 'permalink' => 'https://events.test/open-show/' ),
			array( 'event_id' => 45, 'title' => 'Sold Out Show', 'permalink' => 'https://events.test/sold-out-show/' ),
			array( 'event_id' => 46, 'title' => 'Cancelled Show', 'permalink' => 'https://events.test/cancelled-show/' ),
			array( 'event_id' => 47, 'title' => 'Free Show', 'permalink' => 'https://events.test/free-show/' ),
		);
		$GLOBALS['ec_artist_test']['ability'] = new class( $upcoming ) {
			private array $upcoming;

			public function __construct( array $upcoming ) {
				$this->upcoming = $upcoming;
			}

			public function execute( array $input ): array {
				unset( $input );
				return array(
					'taxonomy'  => 'artist',
					'term_id'   => 501,
					'term_slug' => 'band',
					'found'     => true,
					'upcoming'  => $this->upcoming,
					'past'      => array( array( 'event_id' => 40, 'title' => 'Past Show', 'permalink' => 'https://events.test/past-show/' ) ),
				);
			}
		};
		$GLOBALS['ec_artist_test']['offers_ability'] = new class() {
			public function execute( array $input ): array {
				$GLOBALS['ec_artist_test']['offer_requests'][] = array( get_current_blog_id(), $input );
				// The calendar summary keys offers by event URL, with or without a trailing slash.
				return array(
					'offers' => array(
						array( 'url' => 'https://events.test/open-show', 'state' => 'open', 'label' => 'Buy tickets — USD 30.00' ),
						array( 'url' => 'https://events.test/sold-out-show/', 'state' => 'sold_out', 'label' => 'Sold out' ),
						array( 'url' => 'https://events.test/cancelled-show/', 'state' => 'cancelled', 'label' => 'Cancelled' ),
					),
				);
			}
		};

		$result = extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101, 'scope' => 'all', 'limit' => 12 ) );
		$this->assertSame( array( array( 7, array( 'events' => array( 44, 45, 46, 47 ) ) ) ), $GLOBALS['ec_artist_test']['offer_requests'], 'One batched read in Events context.' );
		$this->assertSame(
			array( 'state' => 'open', 'label' => 'Buy tickets — USD 30.00', 'url' => 'https://events.test/open-show/#buy-tickets' ),
			$result['upcoming'][0]['ticket_offer'],
			'An open sale links to the checkout.'
		);
		$this->assertSame( array( 'state' => 'sold_out', 'label' => 'Sold out', 'url' => 'https://events.test/sold-out-show/' ), $result['upcoming'][1]['ticket_offer'] );
		$this->assertSame( array( 'state' => 'cancelled', 'label' => 'Cancelled', 'url' => 'https://events.test/cancelled-show/' ), $result['upcoming'][2]['ticket_offer'] );
		$this->assertArrayNotHasKey( 'ticket_offer', $result['upcoming'][3], 'Shows without native tickets get no offer.' );
		$this->assertArrayNotHasKey( 'ticket_offer', $result['past'][0], 'Past shows get no offer.' );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );

		$GLOBALS['ec_artist_test']['offer_requests'] = array();
		$owner = extrachill_events_ability_upcoming_shows_for_owner( array( 'owner_reference' => 'term:7:venue:502', 'limit' => 4 ) );
		$this->assertSame( 'Buy tickets — USD 30.00', $owner['upcoming'][0]['ticket_offer']['label'], 'Link Page shows carry the same offer.' );
		$this->assertCount( 1, $GLOBALS['ec_artist_test']['offer_requests'] );
	}

	public function test_owner_ability_rejects_invalid_references_without_querying(): void {
		$this->addTerm( 1, 101, 'band' );
		$this->addTerm( 7, 501, 'band' );
		$this->addTerm( 7, 502, 'lo-fi', 'venue' );
		$this->addTerm( 7, 503, 'charleston', 'location' );
		$this->setMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );
		$GLOBALS['ec_artist_test']['identities'][10] = array( 'binding_valid' => false, 'status' => 'publish', 'term_id' => 101 );
		$GLOBALS['ec_artist_test']['identities'][11] = array( 'binding_valid' => true, 'status' => 'draft', 'term_id' => 101 );

		$GLOBALS['ec_artist_test']['identities'][12] = array( 'binding_valid' => true, 'status' => 'publish', 'term_id' => 101 );
		foreach ( array( 'term:7:location:503', 'term:4:venue:502', 'post:7:artist_profile:12', 'post:4:artist_profile:10', 'post:4:artist_profile:11', 'malformed' ) as $reference ) {
			$this->assertSame( array( 'owner_type' => '', 'upcoming' => array() ), extrachill_events_ability_upcoming_shows_for_owner( array( 'owner_reference' => $reference ) ), $reference );
		}
		$this->assertArrayNotHasKey( 'delegated', $GLOBALS['ec_artist_test'] );
	}

	public function test_owner_ability_is_rest_visible_and_read_only(): void {
		extrachill_events_register_upcoming_shows_for_owner_ability();
		$spec = $GLOBALS['ec_artist_test']['registered']['extrachill-events/upcoming-shows-for-owner'];
		$this->assertTrue( $spec['meta']['show_in_rest'] );
		$this->assertTrue( $spec['meta']['annotations']['readonly'] );
		$this->assertSame( 'extrachill_events_ability_upcoming_shows_for_owner', $spec['execute_callback'] );
	}

	private function resetManagedFixture(): void {
		global $wpdb;
		foreach ( array( 1, 7 ) as $blog_id ) {
			switch_to_blog( $blog_id );
			register_taxonomy( 'artist', 'post' );
			$wpdb->query( "DELETE FROM {$wpdb->termmeta} WHERE term_id BETWEEN 101 AND 599" );
			$wpdb->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_id BETWEEN 101 AND 599" );
			$wpdb->query( "DELETE FROM {$wpdb->terms} WHERE term_id BETWEEN 101 AND 599" );
			foreach ( array_merge( range( 101, 105 ), range( 501, 599 ) ) as $term_id ) {
				wp_cache_delete( $term_id, 'term_meta' );
				clean_term_cache( $term_id, 'artist' );
			}
			restore_current_blog();
		}
	}

	private function addTerm( int $blog_id, int $term_id, string $slug, string $taxonomy = 'artist' ): void {
		$GLOBALS['ec_artist_test']['terms'][ $blog_id ][ $term_id ] = new WP_Term(
			(object) array(
				'term_id'  => $term_id,
				'slug'     => $slug,
				'taxonomy' => $taxonomy,
			)
		);
		if ( class_exists( 'WP_UnitTestCase' ) ) {
			global $wpdb;
			switch_to_blog( $blog_id );
			register_taxonomy( $taxonomy, 'post' );
			$wpdb->replace(
				$wpdb->terms,
				array(
					'term_id'    => $term_id,
					'name'       => $slug,
					'slug'       => $slug,
					'term_group' => 0,
				)
			);
			$wpdb->replace(
				$wpdb->term_taxonomy,
				array(
					'term_taxonomy_id' => $term_id,
					'term_id'          => $term_id,
					'taxonomy'         => $taxonomy,
					'description'      => '',
					'parent'           => 0,
					'count'            => 0,
				)
			);
			clean_term_cache( $term_id, $taxonomy );
			restore_current_blog();
		}
	}

	private function bindProfile( int $canonical_id, int $profile_id = 10 ): void {
		$GLOBALS['ec_artist_test']['meta'][1][ $canonical_id ]['_artist_profile_id'] = $profile_id;
		$this->setMeta( $canonical_id, '_artist_profile_id', $profile_id );
	}

	private function setMeta( int $canonical_id, string $key, int $value ): void {
		$GLOBALS['ec_artist_test']['meta'][1][ $canonical_id ][ $key ] = $value;
		if ( class_exists( 'WP_UnitTestCase' ) ) {
			global $wpdb;
			switch_to_blog( 1 );
			$wpdb->delete(
				$wpdb->termmeta,
				array(
					'term_id'  => $canonical_id,
					'meta_key' => $key,
				)
			);
			$wpdb->insert(
				$wpdb->termmeta,
				array(
					'term_id'    => $canonical_id,
					'meta_key'   => $key,
					'meta_value' => $value,
				)
			);
			wp_cache_delete( $canonical_id, 'term_meta' );
			restore_current_blog();
		}
	}

	private function getMeta( int $canonical_id, string $key ) {
		if ( class_exists( 'WP_UnitTestCase' ) ) {
			switch_to_blog( 1 );
			$value = get_term_meta( $canonical_id, $key, true );
			restore_current_blog();
			return $value;
		}
		return $GLOBALS['ec_artist_test']['meta'][1][ $canonical_id ][ $key ] ?? null;
	}

	public function test_canonical_mapping_survives_renamed_slugs(): void {
		$this->addTerm( 1, 101, 'renamed-main' );
		$this->addTerm( 7, 501, 'renamed-events' );
		$this->setMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );

		$result = extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101 ) );

		$this->assertSame( 501, $result['term_id'] );
		$this->assertArrayNotHasKey( 'term_slug', $GLOBALS['ec_artist_test']['delegated'] );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_missing_mapping_fails_closed_when_no_slug_matches(): void {
		$this->addTerm( 1, 101, 'main-only' );

		$result = extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101 ) );

		$this->assertSame( 'artist_mapping_missing', $result->get_error_code() );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_canonical_identity_cannot_be_overridden_by_legacy_slug(): void {
		$this->addTerm( 1, 101, 'canonical-band' );
		$this->addTerm( 7, 501, 'other-band' );

		$result = extrachill_events_ability_events_by_artist(
			array(
				'artist_term_id' => 101,
				'term_slug'      => 'other-band',
			)
		);

		$this->assertSame( 'artist_mapping_missing', $result->get_error_code() );
	}

	public function test_missing_mapping_does_not_fall_back_to_a_matching_slug(): void {
		$this->addTerm( 1, 101, 'shared-band' );
		$this->addTerm( 1, 102, 'other-name' );
		$this->addTerm( 7, 501, 'shared-band' );
		$this->setMeta( 102, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );
		$this->bindProfile( 101 );

		$result = extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101 ) );

		$this->assertSame( 'artist_mapping_missing', $result->get_error_code() );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_newly_bound_artist_maps_lazily(): void {
		$this->addTerm( 1, 101, 'new-band' );
		$this->addTerm( 7, 501, 'new-band' );
		$this->bindProfile( 101 );

		$result = extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101 ) );

		$this->assertSame( 501, $result['term_id'] );
		$this->assertSame( 501, (int) $this->getMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META ) );
		$this->assertSame( array( 'acquire', 'release' ), $GLOBALS['wpdb']->locks );
		$this->assertSame( 501, extrachill_events_resolve_artist_term( 101 )['term_id'] );
		$this->assertSame( array( 'acquire', 'release' ), $GLOBALS['wpdb']->locks );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_lazy_mapping_requires_a_bound_artist_and_unambiguous_slug(): void {
		$this->addTerm( 1, 101, 'band' );
		$this->addTerm( 7, 501, 'band' );
		$this->assertSame( 'artist_mapping_missing', extrachill_events_resolve_artist_term( 101 )->get_error_code() );
		$this->bindProfile( 101 );
		$this->addTerm( 7, 502, 'band' );
		$this->assertSame( 'artist_mapping_missing', extrachill_events_resolve_artist_term( 101 )->get_error_code() );
		$this->assertNull( $this->getMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META ) );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_lazy_mapping_rejects_ambiguous_canonical_slug(): void {
		$this->addTerm( 1, 101, 'band' );
		$this->addTerm( 1, 102, 'band' );
		$this->addTerm( 7, 501, 'band' );
		$this->bindProfile( 101 );

		$this->assertSame( 'artist_mapping_missing', extrachill_events_resolve_artist_term( 101 )->get_error_code() );
		$this->assertNull( $this->getMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META ) );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_lazy_mapping_preserves_read_errors_without_writing(): void {
		$this->addTerm( 1, 101, 'band' );
		$this->addTerm( 7, 501, 'band' );
		$this->bindProfile( 101 );
		$GLOBALS['ec_artist_test']['term_query_db_error_blogs'][7] = true;
		$this->assertSame( 'artist_term_query_failed', extrachill_events_resolve_artist_term( 101 )->get_error_code() );
		unset( $GLOBALS['ec_artist_test']['term_query_db_error_blogs'][7] );
		$GLOBALS['ec_artist_test']['mapping_claims_db_error'] = true;
		$this->assertSame( 'artist_mapping_claims_query_failed', extrachill_events_resolve_artist_term( 101 )->get_error_code() );
		$this->assertNull( $this->getMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META ) );
		$this->assertSame( array( 'acquire', 'release' ), $GLOBALS['wpdb']->locks );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_lazy_mapping_does_not_overwrite_a_concurrent_mapping(): void {
		$this->addTerm( 1, 101, 'band' );
		$this->addTerm( 7, 501, 'band' );
		$this->addTerm( 7, 502, 'explicit-mapping' );
		$this->bindProfile( 101 );
		$GLOBALS['wpdb']->after_mapping_lock = function (): void {
			$this->setMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META, 502 );
		};

		$this->assertSame( 502, extrachill_events_resolve_artist_term( 101 )['term_id'] );
		$this->assertSame( 502, (int) $this->getMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META ) );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_lazy_mapping_rechecks_claims_under_lock(): void {
		$this->addTerm( 1, 101, 'band' );
		$this->addTerm( 1, 102, 'racer' );
		$this->addTerm( 7, 501, 'band' );
		$this->bindProfile( 101 );
		$GLOBALS['wpdb']->after_mapping_lock = function (): void {
			$this->setMeta( 102, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );
		};

		$this->assertSame( 'artist_mapping_missing', extrachill_events_resolve_artist_term( 101 )->get_error_code() );
		$this->assertNull( $this->getMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META ) );
		$this->assertSame( array( 'acquire', 'release' ), $GLOBALS['wpdb']->locks );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_lazy_mapping_write_failure_is_retryable(): void {
		$this->addTerm( 1, 101, 'band' );
		$this->addTerm( 7, 501, 'band' );
		$this->bindProfile( 101 );
		$GLOBALS['ec_artist_test']['fail_updates'][101] = true;

		$this->assertSame( 'artist_mapping_write_failed', extrachill_events_resolve_artist_term( 101 )->get_error_code() );
		unset( $GLOBALS['ec_artist_test']['fail_updates'][101] );
		$this->assertSame( 501, extrachill_events_resolve_artist_term( 101 )['term_id'] );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_deleted_or_wrong_taxonomy_local_terms_are_stale(): void {
		$this->addTerm( 1, 101, 'band' );
		$this->setMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );
		$this->assertSame( 'stale_artist_mapping', extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101 ) )->get_error_code() );

		$this->addTerm( 7, 501, 'band', 'festival' );
		$this->assertSame( 'stale_artist_mapping', extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101 ) )->get_error_code() );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_deleted_or_wrong_taxonomy_canonical_terms_are_rejected(): void {
		$result = extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101 ) );
		$this->assertSame( 'invalid_canonical_artist', $result->get_error_code() );

		$this->addTerm( 1, 101, 'band', 'festival' );
		$result = extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101 ) );
		$this->assertSame( 'invalid_canonical_artist', $result->get_error_code() );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_duplicate_local_claims_are_rejected(): void {
		$this->addTerm( 1, 101, 'one' );
		$this->addTerm( 1, 102, 'two' );
		$this->addTerm( 7, 501, 'local' );
		$this->setMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );
		$this->setMeta( 102, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );

		$result = extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101 ) );

		$this->assertSame( 'duplicate_artist_mapping', $result->get_error_code() );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_empty_reverse_claim_result_with_database_error_fails_closed(): void {
		$this->addTerm( 1, 101, 'one' );
		$this->addTerm( 7, 501, 'local' );
		$this->setMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );
		$GLOBALS['ec_artist_test']['mapping_claims_db_error'] = true;

		$result = extrachill_events_ability_events_by_artist( array( 'artist_term_id' => 101 ) );

		$this->assertSame( 'artist_mapping_claims_query_failed', $result->get_error_code() );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_canonical_term_database_error_is_propagated(): void {
		$this->addTerm( 1, 101, 'one' );
		$this->addTerm( 7, 501, 'local' );
		$this->setMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );
		$GLOBALS['ec_artist_test']['term_query_db_error_blogs'][1] = true;

		$result = extrachill_events_resolve_artist_term( 101 );

		$this->assertSame( 'artist_term_query_failed', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_local_term_database_error_is_propagated(): void {
		$this->addTerm( 1, 101, 'one' );
		$this->addTerm( 7, 501, 'local' );
		$this->setMeta( 101, EXTRACHILL_EVENTS_ARTIST_TERM_META, 501 );
		$GLOBALS['ec_artist_test']['term_query_db_error_blogs'][7] = true;

		$result = extrachill_events_resolve_artist_term( 101 );

		$this->assertSame( 'artist_term_query_failed', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertSame( $this->starting_blog_id, get_current_blog_id() );
	}

	public function test_slug_only_lookup_is_rejected(): void {
		$this->addTerm( 7, 501, 'legacy-band' );

		$result = extrachill_events_ability_events_by_artist( array( 'term_slug' => 'legacy-band' ) );

		$this->assertSame( 'missing_artist_identity', $result->get_error_code() );
		$this->assertArrayNotHasKey( 'delegated', $GLOBALS['ec_artist_test'] );
	}

	public function test_input_schema_requires_only_a_canonical_id(): void {
		if ( function_exists( 'wp_unregister_ability' ) && wp_has_ability( 'extrachill-events/events-by-artist' ) ) {
			wp_unregister_ability( 'extrachill-events/events-by-artist' );
		}
		if ( class_exists( 'WP_UnitTestCase' ) ) {
			WP_Abilities_Registry::get_instance()->register(
				'extrachill-events/events-by-artist',
				array(
					'label'               => 'Events By Canonical Artist',
					'description'         => 'Managed schema fixture.',
					'category'            => 'extrachill-events',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'artist_term_id' ),
						'properties' => array( 'artist_term_id' => array( 'type' => 'integer' ) ),
					),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => 'extrachill_events_ability_events_by_artist',
					'permission_callback' => '__return_true',
				)
			);
		} else {
			extrachill_events_register_events_by_artist_ability();
		}

		$schema = class_exists( 'WP_UnitTestCase' )
			? wp_get_ability( 'extrachill-events/events-by-artist' )->get_input_schema()
			: $GLOBALS['ec_artist_test']['registered']['extrachill-events/events-by-artist']['input_schema'];
		$this->assertSame( array( 'artist_term_id' ), $schema['required'] );
		$this->assertArrayNotHasKey( 'term_slug', $schema['properties'] );
	}
}
