<?php
/**
 * Link Pages and Users behavior the network adapter relies on.
 *
 * @package ExtraChillNetwork
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class LinkPageOwnerIntegrationTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private int $user_id;

	protected static function network_site_keys(): array {
		return array( 'artist', 'link_pages' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->register_owner_post_type( 'artist_profile' );
		$this->register_owner_post_type( ec_link_page_post_type() );
		$this->user_id = self::factory()->user->create();
	}

	public function tear_down() {
		unset( $GLOBALS['ec_link_page_tool_route'], $GLOBALS['ec_link_page_edit_request'] );
		$this->tear_down_network_sites();
	}

	/** Create an artist the user belongs to. */
	private function create_member_artist(): int {
		extrachill_users_install_teams_table();
		$artist_id = $this->create_artist_profile( array( 'post_name' => 'kid-lake' ) );
		$teams     = new TeamMembershipRepository();
		$teams->insert( 'artist', $teams->new_row( 'artist', $artist_id, $this->user_id, true, $this->user_id ) );
		return $artist_id;
	}

	private function create_link_page( int $artist_id ): int {
		return $this->on_site(
			'link_pages',
			static function () use ( $artist_id ): int {
				$page_id = self::factory()->post->create(
					array(
						'post_type' => ec_link_page_post_type(),
						'post_name' => 'kid-lake',
					)
				);
				update_post_meta( $page_id, EC_LINK_PAGE_OWNER_META_KEY, self::owner( $artist_id ) );
				return $page_id;
			}
		);
	}

	private static function owner( int $artist_id ): string {
		return 'post:' . ec_get_blog_id( 'artist' ) . ':artist_profile:' . $artist_id;
	}

	private function destination( array $roles, string $intent ): string {
		return ec_network_onboarding_join_destination( 'https://extrachill.com/default', $this->user_id, $roles, $intent );
	}

	public function test_artist_onboarding_opens_the_members_existing_link_page(): void {
		$create = ec_get_site_url( 'artist' ) . '/create-artist';
		$this->assertSame( 'https://extrachill.com/default', $this->destination( array( 'fan' ), '' ) );

		$artist_id = $this->create_member_artist();
		$this->assertSame( $create, $this->destination( array( 'artist' ), 'artist' ), 'An artist without a Link Page creates one.' );

		$this->create_link_page( $artist_id );
		$this->assertSame( 'https://extrachill.link/kid-lake/edit', $this->destination( array( 'artist' ), 'artist' ) );
		$this->assert_blog_context( 1, 0 );
	}

	public function test_venue_onboarding_follows_the_booking_rollout(): void {
		$contact = ec_get_site_url( 'main' ) . '/contact-us/?subject=';
		add_filter( 'ec_feature_ceilings', static fn ( $ceilings ) => array( 'venue_booking' => 'public' ) + $ceilings );

		update_site_option( 'ec_feature_tier_venue_booking', 'admin' );
		$this->assertSame( $contact . 'venue-link-page', $this->destination( array( 'professional' ), 'venue' ) );

		update_site_option( 'ec_feature_tier_venue_booking', 'public' );
		$this->assertSame( ec_get_site_url( 'events' ) . '/venue-settings#tab-link-page', $this->destination( array( 'professional' ), 'venue' ) );
		$this->assertSame( $contact . 'promoter-link-page', $this->destination( array( 'professional' ), 'promoter' ) );
	}

	public function test_only_artist_owners_resolve_to_an_artist(): void {
		$this->assertSame( 42, ec_network_link_page_artist_owner_id( self::owner( 42 ) ) );
		$this->assertSame( 0, ec_network_link_page_artist_owner_id( 'post:1:artist_profile:42' ), 'Another site.' );
		$this->assertSame( 0, ec_network_link_page_artist_owner_id( 'not-an-owner' ) );
	}

	public function test_owner_requests_run_on_the_owners_site(): void {
		$page_id = $this->create_link_page( $this->create_member_artist() );
		$config  = array( 'nonce' => 'local' );

		$remote = ec_network_link_page_analytics_config( $config, $page_id );
		$this->assertStringStartsWith( ec_get_site_url( 'artist' ), $remote['endpoint'] );
		$this->assertArrayNotHasKey( 'nonce', $remote );
		$this->assertSame( $config, ec_network_link_page_analytics_config( $config, 999999 ), 'An unknown page keeps its configuration.' );

		$endpoints = ec_network_link_page_edit_endpoints( array(), $page_id );
		$this->assertStringStartsWith( ec_get_site_url( 'artist' ), $endpoints['configuration_url'] );
		$this->assertSame( array(), ec_network_link_page_edit_endpoints( array(), 999999 ) );
	}

	public function test_signed_out_tool_visit_returns_to_the_requested_tool(): void {
		$page_id = $this->create_link_page( $this->create_member_artist() );
		$server  = $_SERVER;
		wp_set_current_user( 0 );
		add_filter(
			'wp_redirect',
			static function ( $location ) {
				throw new RuntimeException( $location );
			}
		);
		$visit = static function (): string {
			try {
				ec_network_link_page_require_edit_session();
			} catch ( RuntimeException $redirect ) {
				return $redirect->getMessage();
			}
			return '';
		};
		try {
			$_SERVER['HTTP_HOST'] = 'extrachill.link';
			$this->assertSame( '', $visit(), 'Public pages do not ask for a session.' );

			$GLOBALS['ec_link_page_tool_route'] = array(
				'link_page_id' => $page_id,
				'tool'         => 'analytics',
			);
			parse_str( (string) wp_parse_url( $visit(), PHP_URL_QUERY ), $query );
			$this->assertSame( '1', $query['auto'] );
			$this->assertSame( 'https://extrachill.link/kid-lake/analytics?ec_link_sso=1', $query['return'] );
		} finally {
			$_SERVER = $server;
		}
	}
}
