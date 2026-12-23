<?php
/**
 * Venue and promoter Link Page fixtures for managed WordPress tests.
 *
 * @package ExtraChillEvents\Tests\Support
 */

namespace ExtraChillEvents\Tests\Support;

use ExtraChillEvents\Abilities\TeamTermLinkPageAbilities;
use ExtraChillEvents\Providers\LinkPagesProvider;

/** Runs venue and promoter Link Pages through the real Link Pages plugin, stored on another site. */
trait TeamLinkPageFixtures {

	use GuestListFixtures {
		set_up as private set_up_guest_list;
		tear_down as private tear_down_guest_list;
	}

	/** @var array<int,array> Provider registries as the plugins filled them, as [registry, property, value]. */
	private array $link_page_registries = array();

	/** Turn Link Page tabs on and allow no HTTP. */
	public function set_up(): void {
		$this->set_up_guest_list();
		add_filter( 'ec_feature_ceilings', static fn( $ceilings ) => array( 'link_page_tabs' => 'public' ) + $ceilings, 20 );
		update_site_option( 'ec_feature_tier_link_page_tabs', 'public' );
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				unset( $response, $args );
				$this->fail( 'Link Pages must not send HTTP requests: ' . $url );
			},
			10,
			3
		);
	}

	/** Put the provider registries back. */
	public function tear_down(): void {
		foreach ( $this->link_page_registries as list( $registry, $property, $providers ) ) {
			$property->setValue( $registry, $providers );
		}
		$this->link_page_registries = array();
		unset( $GLOBALS['extrachill_events_venue_link_pages_error'] );
		$this->tear_down_guest_list();
	}

	/** Empty the owner, operation and projection registries until teardown, as before any plugin registered. */
	private function clear_link_page_providers(): void {
		foreach ( array( ec_link_page_owner_compatibility_registry(), ec_link_page_operation_provider_registry(), ec_link_page_public_projection_registry() ) as $registry ) {
			$property                     = ( new \ReflectionObject( $registry ) )->getProperty( 'providers' );
			$this->link_page_registries[] = array( $registry, $property, $property->getValue( $registry ) );
			$property->setValue( $registry, array() );
		}
	}

	/** Names in the owner, operation and projection registries. */
	private function link_page_provider_names(): array {
		return array_map(
			static fn( $registry ) => array_column( $registry->snapshot(), 'name' ),
			array( ec_link_page_owner_compatibility_registry(), ec_link_page_operation_provider_registry(), ec_link_page_public_projection_registry() )
		);
	}

	/** Assert that a name taken in the operation registry stops both owner kinds from registering anywhere. */
	private function assert_registration_preflight( string $taken ): void {
		$this->clear_link_page_providers();
		$this->assertTrue( ec_register_link_page_operation_provider( $taken, '__return_null' ) );
		$this->assert_error( 'duplicate_link_page_operation_provider', LinkPagesProvider::initialize() );
		$this->assertSame( array( array(), array( $taken ), array() ), $this->link_page_provider_names() );
	}

	/** Run code on the Link Pages site. */
	private function on_storage( callable $callback ) {
		return ec_with_link_page_storage_blog( $callback );
	}

	/** Read one stored meta value of a Link Page. */
	private function page_meta( int $page_id, string $key ) {
		return $this->on_storage( static fn() => get_post_meta( $page_id, $key, true ) );
	}

	/** Read the stored status of a Link Page. */
	private function page_status( int $page_id ): string {
		return $this->on_storage( static fn() => get_post_status( $page_id ) );
	}

	/** Run one venue or promoter Link Page ability as the current user, with core's schema checks. */
	private function run_link_page_ability( string $name, array $input ) {
		$result = wp_get_ability( 'extrachill/' . $name )->execute( $input );
		$this->assertSame( (int) ec_get_blog_id( 'events' ), get_current_blog_id(), 'The caller stays on the Events site.' );
		return $result;
	}

	/** Give a page two tabs, Links and Events. */
	private function add_tabs( int $page_id ): void {
		$tabs = array_map(
			static fn( $label ) => array(
				'id'          => sanitize_title( $label ),
				'label'       => $label,
				'slug'        => sanitize_title( $label ),
				'section_ids' => array(),
			),
			array( 'Links', 'Events' )
		);
		$this->assertNotWPError( ec_save_link_page_persistence( $page_id, array( 'tabs' => $tabs ) ) );
	}

	/** One link section as an editor submits it. */
	private function link_section( string $title, string $text, string $url, string $id = 'new' ): array {
		return array(
			'id'            => $id,
			'section_title' => $title,
			'links'         => array(
				array(
					'id'        => 'new',
					'link_text' => $text,
					'link_url'  => $url,
				),
			),
		);
	}

	/** Run code just before the page lock is taken, as another request that finishes first. */
	private function before_page_lock( callable $callback ): void {
		$this->before_query( '/^SELECT GET_LOCK\(.*ec_link_page_ids/', $callback );
	}

	/**
	 * Refuse chosen writes of post meta keys from now on.
	 *
	 * @param array<string,int[]> $failing Writes to refuse by meta key, counted from 1.
	 * @return callable Stops refusing.
	 */
	private function refuse_meta_writes( array $failing ): callable {
		$writes = array();
		$refuse = static function ( $check, $post_id, $key ) use ( &$writes, $failing ) {
			$writes[ $key ] = ( $writes[ $key ] ?? 0 ) + 1;
			return in_array( $writes[ $key ], $failing[ $key ] ?? array(), true ) ? false : $check;
		};
		foreach ( array( 'add', 'update', 'delete' ) as $operation ) {
			add_filter( $operation . '_post_metadata', $refuse, 10, 3 );
		}
		return static function () use ( $refuse ): void {
			foreach ( array( 'add', 'update', 'delete' ) as $operation ) {
				remove_filter( $operation . '_post_metadata', $refuse, 10 );
			}
		};
	}

	/** Make the last hook of every save throw until the returned callback runs. */
	private function break_final_hook(): callable {
		$throw = static function (): void {
			throw new \RuntimeException( 'Final hook failed.' );
		};
		add_action( 'ec_link_page_save', $throw, 99 );
		return static fn() => remove_action( 'ec_link_page_save', $throw, 99 );
	}

	/** Count the success hooks a callback fires: owner save, generic save, creation. */
	private function success_hooks( callable $callback ): array {
		$hooks  = array( 'ec_link_page_save', 'ec_link_page_persistence_saved', 'ec_owned_link_page_created' );
		$before = array_map( 'did_action', $hooks );
		$callback();
		return array_map( static fn( $hook, $count ) => did_action( $hook ) - $count, $hooks, $before );
	}

	/** Count how often a callback asks for one page's cache to be purged. */
	private function page_purges( int $page_id, callable $callback ): int {
		$purges = 0;
		$count  = static function ( $post_id ) use ( &$purges, $page_id ): void {
			$purges += (int) ( (int) $post_id === $page_id );
		};
		add_action( 'extrachill_cache_purge_post', $count );
		$callback();
		remove_action( 'extrachill_cache_purge_post', $count );
		return $purges;
	}

	/** Answer Link Page analytics, recording the site they were asked on. */
	private function answer_analytics( int $views ): \ArrayObject {
		$sites = new \ArrayObject();
		add_filter(
			'extrachill_get_link_page_analytics',
			static function () use ( $views, $sites ) {
				$sites->append( get_current_blog_id() );
				return array( 'summary' => array( 'total_views' => $views ) );
			},
			20
		);
		return $sites;
	}

	/** Assert that every object in a schema refuses unknown properties. */
	private function assert_closed_schema( $schema, string $path ): void {
		if ( ! is_array( $schema ) ) {
			return;
		}
		if ( 'object' === ( $schema['type'] ?? null ) ) {
			$this->assertFalse( $schema['additionalProperties'] ?? null, $path );
		}
		foreach ( array( 'properties', 'items', 'oneOf' ) as $key ) {
			foreach ( is_array( $schema[ $key ] ?? null ) ? $schema[ $key ] : array() as $name => $child ) {
				$this->assert_closed_schema( $child, "$path/$key/$name" );
			}
		}
	}

	/** Assert the closed, REST-visible contracts and link limits of one owner kind. */
	private function assert_ability_contracts( string $kind, array $extra = array() ): void {
		$names    = array( "provision-$kind-link-page", "get-$kind-link-page", "save-$kind-link-page-links", "save-$kind-link-page-styles", "save-$kind-link-page-settings", "patch-$kind-link-page", "refresh-$kind-link-page-snapshot", "get-$kind-link-page-analytics" );
		$pattern  = "/^extrachill\/[a-z-]*-$kind-link-page(-|$)/";
		$existing = array_values( preg_grep( $pattern, array_keys( wp_get_abilities() ) ) );
		$this->assertEqualsCanonicalizing( array_map( static fn( $name ) => 'extrachill/' . $name, $names ), $existing );
		foreach ( array_merge( $names, $extra ) as $name ) {
			$ability = wp_get_ability( 'extrachill/' . $name );
			$this->assert_closed_schema( $ability->get_input_schema(), "$name input" );
			$this->assert_closed_schema( $ability->get_output_schema(), "$name output" );
			$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ), $name );
		}

		$save    = wp_get_ability( "extrachill/save-$kind-link-page-links" );
		$links   = $save->get_input_schema()['properties']['links'];
		$section = $links['items']['properties'];
		$link    = $section['links']['items']['properties'];
		$page    = $save->get_output_schema()['properties']['link_page']['properties'];
		$this->assertSame(
			array( 10, 25, 100, 200, 200, 2048, 64, 250, 10 ),
			array( $links['maxItems'], $section['links']['maxItems'], $section['id']['maxLength'], $section['section_title']['maxLength'], $link['link_text']['maxLength'], $link['link_url']['maxLength'], $link['expires_at']['maxLength'], $page['links']['maxItems'], $page['link_sections']['maxItems'] )
		);
		$image = wp_get_ability( "extrachill/patch-$kind-link-page" )->get_input_schema()['properties']['profile_image_id'];
		$this->assertSame( array( 'integer', 0 ), array( $image['type'], $image['minimum'] ) );

		// The limits also hold when the callback runs without core's input validation.
		foreach ( array(
			array_fill( 0, 11, array( 'links' => array() ) ),
			array( $this->link_section( '', str_repeat( 'x', 201 ), 'https://example.com' ) ),
		) as $over_limit ) {
			$result = ( new TeamTermLinkPageAbilities( $kind ) )->save_links(
				array(
					$kind . '_term_id' => 1,
					'links'            => $over_limit,
				)
			);
			$this->assert_error( "invalid_{$kind}_link_page_links", $result );
		}
	}

	/** Assert a stable error code. */
	private function assert_error( string $code, $result, string $message = '' ): void {
		$this->assertWPError( $result, $message );
		$this->assertSame( $code, $result->get_error_code(), $message );
	}
}
