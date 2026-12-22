<?php
/**
 * Network taxonomies as WordPress registers them, and the term policy over them.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class NetworkTaxonomyRegistrationTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		tear_down as private restore_network_state;
	}

	private const TAXONOMIES = array( 'location', 'festival', 'artist', 'venue', 'genre' );

	protected static function network_site_keys(): array {
		return array( 'community', 'events', 'wire', 'studio' );
	}

	public function tear_down() {
		$this->restore_network_state();
		$this->register_afresh();
	}

	/** Drop the network taxonomies and register them in the current blog context. */
	private function register_afresh(): void {
		foreach ( self::TAXONOMIES as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				unregister_taxonomy( $taxonomy );
			}
		}
		extrachill_network_register_taxonomies();
	}

	public function test_hooks_run_in_order(): void {
		$this->assertSame( 0, has_action( 'init', 'extrachill_network_register_taxonomies' ) );
		$this->assertSame( 20, has_action( 'init', 'extrachill_network_attach_studio_wiki_taxonomies' ), 'Runs after default-priority wiki registration' );
		$this->assertNotFalse( has_filter( 'register_taxonomy_args', 'extrachill_network_studio_taxonomy_args' ) );
	}

	/** @dataProvider provide_taxonomies */
	public function test_taxonomy_is_registered( string $taxonomy, string $plural, string $singular, array $extra_labels, array $properties, array $rewrite ): void {
		$this->register_afresh();
		$object = get_taxonomy( $taxonomy );
		$this->assertInstanceOf( WP_Taxonomy::class, $object );
		$this->assertSame( array( 'post' ), array_values( $object->object_type ) );

		$labels = array_merge(
			array(
				'name'          => $plural,
				'singular_name' => $singular,
				'search_items'  => "Search {$plural}",
				'all_items'     => "All {$plural}",
				'edit_item'     => "Edit {$singular}",
				'update_item'   => "Update {$singular}",
				'add_new_item'  => "Add New {$singular}",
				'new_item_name' => "New {$singular} Name",
				'menu_name'     => $plural,
			),
			$extra_labels
		);
		foreach ( $labels as $label => $text ) {
			$this->assertSame( $text, $object->labels->$label, "{$taxonomy} {$label}" );
		}

		$properties = array_merge(
			array(
				'hierarchical'       => false,
				'public'             => true,
				'publicly_queryable' => true,
				'show_ui'            => true,
				'show_admin_column'  => true,
				'show_in_quick_edit' => true,
				'show_in_rest'       => true,
				'query_var'          => $taxonomy,
				'sort'               => null,
			),
			$properties
		);
		foreach ( $properties as $property => $value ) {
			$this->assertSame( $value, $object->$property, "{$taxonomy} {$property}" );
		}
		foreach ( $rewrite as $key => $value ) {
			$this->assertSame( $value, $object->rewrite[ $key ], "{$taxonomy} rewrite {$key}" );
		}
	}

	public static function provide_taxonomies(): array {
		return array(
			'location' => array(
				'location',
				'Locations',
				'Location',
				array(
					'parent_item'       => 'Parent Location',
					'parent_item_colon' => 'Parent Location:',
					'menu_name'         => 'Location',
				),
				array( 'hierarchical' => true ),
				array(
					'slug'         => 'location',
					'with_front'   => false,
					'hierarchical' => true,
				),
			),
			'festival' => array( 'festival', 'Festivals', 'Festival', array(), array(), array( 'slug' => 'festival' ) ),
			'artist'   => array( 'artist', 'Artists', 'Artist', array(), array( 'sort' => true ), array( 'slug' => 'artist' ) ),
			'venue'    => array( 'venue', 'Venues', 'Venue', array(), array(), array( 'slug' => 'venue' ) ),
			'genre'    => array( 'genre', 'Genres', 'Genre', array(), array(), array( 'slug' => 'genre' ) ),
		);
	}

	public function test_registration_declares_all_five_and_never_replaces_an_existing_taxonomy(): void {
		$registered = array();
		add_action(
			'registered_taxonomy',
			static function ( $taxonomy ) use ( &$registered ) {
				$registered[] = $taxonomy;
			}
		);
		$this->register_afresh();
		$this->assertSame( self::TAXONOMIES, $registered );

		$registered = array();
		extrachill_network_register_taxonomies();
		$this->assertSame( array(), $registered );
	}

	public function test_wiki_attachment_needs_both_studio_and_the_wiki_post_type(): void {
		foreach ( array( false, true ) as $wiki_exists ) {
			if ( $wiki_exists ) {
				$this->register_owner_post_type( 'wiki' );
			}
			foreach ( array( 'main', 'community', 'events', 'wire', 'studio' ) as $site ) {
				$this->on_site( $site, 'extrachill_network_attach_studio_wiki_taxonomies' );
				$expected = $wiki_exists && 'studio' === $site ? array( 'artist', 'location', 'venue' ) : array();
				$actual   = array_values( array_intersect( self::TAXONOMIES, get_object_taxonomies( 'wiki' ) ) );
				sort( $actual );
				$this->assertSame( $expected, $actual, $site );
			}
		}
	}

	public function test_studio_taxonomies_are_editable_but_private(): void {
		$this->on_site( 'studio', fn() => $this->register_afresh() );
		foreach ( array( 'venue', 'artist', 'location' ) as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			foreach ( array( 'public', 'publicly_queryable', 'query_var', 'rewrite' ) as $flag ) {
				$this->assertFalse( $object->$flag, "Studio {$taxonomy} disables {$flag}" );
			}
			$this->assertTrue( $object->show_ui );
			$this->assertTrue( $object->show_in_rest );
		}
		$this->assertTrue( get_taxonomy( 'festival' )->public, 'Other taxonomies keep their archives' );
	}

	public function test_term_policy(): void {
		$policy = extrachill_network_get_term_policy();
		$this->assertSame( array( 'wiki' => array( 'venue', 'artist', 'location' ) ), $policy['targets']['studio'] );
		$this->assertSame( array( 'artist', 'festival', 'genre', 'location', 'venue' ), $policy['targets']['main']['post'] );
		$this->assertSame( array( 'events' ), $policy['sources']['venue'] );
		$this->assertNotContains( 'venue', $policy['targets']['community']['topic'] );
		$this->assertSame( array( 'main' ), $policy['sources']['genre'] );
		$this->assertContains( 'genre', $policy['targets']['community']['topic'] );
		$this->assertSame( array( 'genre' ), $policy['targets']['events']['data_machine_events'] );
		$this->assertSame( array( 'genre' ), $policy['targets']['artist']['artist_profile'] );
	}
}
