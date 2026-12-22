<?php
/**
 * Cross-site links to canonical artist profiles.
 *
 * @package ExtraChillNetwork
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class NetworkEntityLinksTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
	}

	private int $user_id;

	protected static function network_site_keys(): array {
		return array( 'community', 'artist' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->set_permalink_structure( '/%postname%/' );
		$this->user_id = self::factory()->user->create();
	}

	/** Create the profiles that artist links resolve; the post type exists while they are saved. */
	private function create_artists(): array {
		$this->register_owner_post_type( 'artist_profile', array(), array( 'rewrite' => array( 'slug' => 'artists' ) ) );
		$this->on_site( 'artist', static fn () => update_option( 'permalink_structure', '/%postname%/' ) );
		$published = $this->create_artist_profile(
			array(
				'post_title' => 'Kid Lake',
				'post_name'  => 'kid-lake',
			)
		);
		$this->on_site( 'artist', static fn () => update_post_meta( $published, '_thumbnail_id', self::factory()->attachment->create() ) );
		$this->create_artist_profile( array( 'post_name' => 'no-image' ) );

		return array(
			'published' => $published,
			'draft'     => $this->create_artist_profile(
				array(
					'post_status' => 'draft',
					'post_name'   => 'draft-band',
				)
			),
		);
	}

	public function test_artist_slug_links_use_the_canonical_profile(): void {
		$artists = $this->create_artists();
		// Artist Platform registers the post type on its own site only.
		unregister_post_type( 'artist_profile' );
		$this->registered_post_types = array();
		$permalink                   = 'https://artist.extrachill.com/artists/kid-lake/';

		$this->assertSame(
			array(
				'id'        => $artists['published'],
				'permalink' => $permalink,
			),
			extrachill_get_artist_profile_by_slug( 'Kid Lake' )
		);
		$this->assertFalse( extrachill_get_artist_profile_by_slug( 'draft-band' ), 'Unpublished.' );
		$this->assertFalse( extrachill_get_artist_profile_by_slug( '' ), 'Empty.' );
		$this->assert_blog_context( 1, 0, 'Slug lookups restore the caller blog.' );

		$this->assertTrue( extrachill_artist_profile_has_image( 'kid-lake' ) );
		$this->assertFalse( extrachill_artist_profile_has_image( 'no-image' ) );
		$this->assertFalse( extrachill_artist_profile_has_image( 'missing' ) );
		$this->assertSame( $permalink, extrachill_resolve_artist_canonical( 'kid-lake' ) );
		$this->assertNull( extrachill_resolve_artist_canonical( 'no-image' ), 'An artist without an image has no canonical.' );

		$switches = $this->count_blog_switches(
			static function (): void {
				extrachill_get_artist_profile_by_slug( 'kid-lake' );
				extrachill_artist_profile_has_image( 'kid-lake' );
			}
		);
		$this->assertSame( 0, $switches, 'Repeat lookups are served from the identity cache.' );
	}

	public function test_user_links_list_only_published_artist_profiles(): void {
		require_once WP_PLUGIN_DIR . '/extrachill-users/inc/teams/db.php';
		require_once WP_PLUGIN_DIR . '/extrachill-users/inc/teams/TeamMembershipRepository.php';
		extrachill_users_install_teams_table();
		$artists = $this->create_artists();
		$teams   = new TeamMembershipRepository();
		foreach ( array( $artists['published'], $artists['draft'], 999999 ) as $artist_id ) {
			$teams->insert( 'artist', $teams->new_row( 'artist', $artist_id, $this->user_id, true, $this->user_id ) );
		}
		$artist_links = fn (): array => array_values(
			array_filter(
				extrachill_get_cross_site_user_links( $this->user_id ),
				static fn ( array $link ): bool => 'artist_profile' === $link['type']
			)
		);

		$first = $this->count_blog_switches(
			fn () => $this->assertSame(
				array(
					array(
						'type'  => 'artist_profile',
						'url'   => 'https://artist.extrachill.com/artists/kid-lake/',
						'label' => 'Kid Lake',
					),
				),
				$artist_links()
			)
		);
		$this->assert_blog_context( 1, 0, 'User links restore the caller blog.' );
		// The membership read visits the artist site every time; the identity read only once.
		$this->assertSame( $first - 1, $this->count_blog_switches( $artist_links ) );
	}
}
