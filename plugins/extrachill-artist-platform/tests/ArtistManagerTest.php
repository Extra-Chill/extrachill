<?php
/**
 * Artist manager as the home for artist tools (extrachill#2336).
 *
 * Covers the "Where to play" tab state for profile managers, denial for
 * non-managers and logged-out callers, prefill resolution (Events artist
 * slug and city) from a profile, manager deep links (`artist_id`, `tab`),
 * and the "Your artists" links into the manager tab.
 */

require_once __DIR__ . '/support/base-test-case.php';

final class ArtistManagerTest extends EC_Artist_Platform_TestCase {

	/** @var int[] Artist profiles whose fixtures the team store committed. */
	private $profiles = array();

	/** @var int[] Events term IDs created by a test. */
	private $events_terms = array();

	/** @var int[] Main-site artist term IDs created by a test. */
	private $main_terms = array();

	protected function setUp(): void {
		parent::setUp();
		$this->ec_inject_filter(
			'ec_site_url_override',
			static function ( $url, $key = '' ) {
				if ( 'artist' === $key ) {
					return 'https://artist.example.test';
				}
				return 'events' === $key ? 'https://events.example.test' : $url;
			}
		);
	}

	/**
	 * The team store commits its own transactions, which also commits the WP
	 * test transaction, so remove what it persisted.
	 */
	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->profiles as $profile ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE team_type = %s AND team_id = %d', \ExtraChill\Users\Teams\TeamMembershipRepository::table(), 'artist', $profile ) );
			switch_to_blog( $this->artist_blog_id() );
			wp_delete_post( $profile, true );
			restore_current_blog();
		}
		switch_to_blog( $this->main_blog_id() );
		foreach ( $this->main_terms as $term ) {
			wp_delete_term( $term, 'artist' );
		}
		restore_current_blog();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		foreach ( $this->events_terms as $term ) {
			wp_delete_term( $term, 'artist' );
		}
		restore_current_blog();
		$this->profiles     = array();
		$this->main_terms   = array();
		$this->events_terms = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/** A published profile, bound to a main term mapped to an Events term, managed by $owner. */
	private function managed_profile( string $title, int $owner ): array {
		$bound            = $this->create_bound_artist( $title );
		$this->profiles[]   = $bound['profile_id'];
		$this->main_terms[] = $bound['term_id'];
		$this->create_artist_membership( $owner, $bound['profile_id'] );

		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		try {
			$created = wp_insert_term( $title . ' Events', 'artist' );
			$this->assertIsArray( $created );
			$slug = (string) get_term( (int) $created['term_id'], 'artist' )->slug;
		} finally {
			restore_current_blog();
		}
		$this->events_terms[] = (int) $created['term_id'];

		switch_to_blog( $this->main_blog_id() );
		update_term_meta( $bound['term_id'], EC_ARTIST_CLAIM_EVENTS_MAPPING_META, (int) $created['term_id'] );
		restore_current_blog();

		switch_to_blog( $this->artist_blog_id() );
		delete_post_meta( $bound['profile_id'], EXTRACHILL_ARTIST_LOCAL_SCENE_META );
		update_post_meta( $bound['profile_id'], '_local_city', 'Charleston, SC' );
		restore_current_blog();

		return array(
			'profile' => $bound['profile_id'],
			'slug'    => $slug,
		);
	}

	private function on_artist_blog( callable $callback ) {
		switch_to_blog( $this->artist_blog_id() );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	public function test_prefill_resolves_events_artist_slug_and_city_from_a_profile(): void {
		$owner   = (int) self::factory()->user->create();
		$managed = $this->managed_profile( 'Mgr Prefill Band', $owner );

		$expected = array(
			'artist' => $managed['slug'],
			'city'   => 'Charleston, SC',
		);
		$this->assertSame( 'mgr-prefill-band-events', $managed['slug'] );
		$this->assertSame( $expected, extrachill_artist_platform_where_to_play_prefill( $managed['profile'] ) );
		$this->assertSame( $expected, $this->on_artist_blog( static fn() => extrachill_artist_platform_where_to_play_prefill( $managed['profile'] ) ) );
		$this->assertSame( $expected, extrachill_artist_platform_manager_where_to_play_prefill( $managed['profile'], $owner ) );
	}

	public function test_where_to_play_tab_is_available_for_a_profile_manager(): void {
		$owner   = (int) self::factory()->user->create();
		$managed = $this->managed_profile( 'Mgr Tab Band', $owner );
		$other   = $this->managed_profile( 'Mgr Tab Other', $owner );

		$state = $this->on_artist_blog(
			static fn() => extrachill_artist_platform_manager_state(
				$owner,
				array(
					'artist_id' => (string) $managed['profile'],
					'tab'       => 'where-to-play',
				)
			)
		);

		$this->assertSame( $managed['profile'], $state['selectedId'], 'The deep-linked profile is selected.' );
		$this->assertSame( 'where-to-play', $state['initialTab'] );
		$this->assertContains( 'where-to-play', EXTRACHILL_ARTIST_MANAGER_TABS );

		$by_id = array_column( $state['userArtists'], null, 'id' );
		$this->assertArrayHasKey( $managed['profile'], $by_id );
		$this->assertArrayHasKey( $other['profile'], $by_id );
		$this->assertSame(
			array(
				'artist' => $managed['slug'],
				'city'   => 'Charleston, SC',
			),
			$by_id[ $managed['profile'] ]['whereToPlay']
		);
	}

	public function test_ticket_sales_link_is_only_for_members_with_finance_access(): void {
		$owner    = (int) self::factory()->user->create();
		$bandmate = (int) self::factory()->user->create();
		$managed  = $this->managed_profile( 'Mgr Sales Band', $owner );
		$members  = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		$members->insert( 'artist', $members->new_row( 'artist', $managed['profile'], $bandmate, false, $owner ) );

		$owner_state = $this->on_artist_blog( static fn() => extrachill_artist_platform_manager_state( $owner, array() ) );
		$by_id       = array_column( $owner_state['userArtists'], null, 'id' );
		$this->assertSame(
			'https://events.example.test/ticket-sales/?artist=' . $managed['profile'],
			$by_id[ $managed['profile'] ]['ticketSalesUrl'] ?? null
		);

		$bandmate_state = $this->on_artist_blog( static fn() => extrachill_artist_platform_manager_state( $bandmate, array() ) );
		$by_id          = array_column( $bandmate_state['userArtists'], null, 'id' );
		$this->assertArrayHasKey( $managed['profile'], $by_id, 'The bandmate still manages the profile.' );
		$this->assertArrayNotHasKey( 'ticketSalesUrl', $by_id[ $managed['profile'] ], 'No sales link without finance access.' );
		$this->assertSame( '', extrachill_artist_platform_ticket_sales_url( $managed['profile'], (int) self::factory()->user->create() ) );
	}

	public function test_where_to_play_tab_and_prefill_are_denied_for_non_managers(): void {
		$owner    = (int) self::factory()->user->create();
		$stranger = (int) self::factory()->user->create();
		$managed  = $this->managed_profile( 'Mgr Denied Band', $owner );
		$own      = $this->managed_profile( 'Mgr Stranger Band', $stranger );

		$denied = extrachill_artist_platform_manager_where_to_play_prefill( $managed['profile'], $stranger );
		$this->assertWPError( $denied );
		$this->assertSame( 'artist_action_forbidden', $denied->get_error_code() );
		$this->assertSame( 403, $denied->get_error_data()['status'] );

		// ec_can_manage_artist() falls back to the current user for user 0; the gate must not.
		wp_set_current_user( $owner );
		$logged_out = extrachill_artist_platform_manager_where_to_play_prefill( $managed['profile'], 0 );
		$this->assertWPError( $logged_out );
		$this->assertSame( 401, $logged_out->get_error_data()['status'] );
		wp_set_current_user( 0 );

		$state = $this->on_artist_blog(
			static fn() => extrachill_artist_platform_manager_state(
				$stranger,
				array(
					'artist_id' => (string) $managed['profile'],
					'tab'       => 'where-to-play',
				)
			)
		);
		$this->assertNotSame( $managed['profile'], $state['selectedId'], 'A deep link to someone else\'s profile is ignored.' );
		$this->assertSame( array( $own['profile'] ), array_column( $state['userArtists'], 'id' ) );
		$this->assertStringNotContainsString( $managed['slug'], (string) wp_json_encode( $state ) );

		$this->assertSame(
			array(
				'userArtists' => array(),
				'selectedId'  => 0,
				'initialTab'  => '',
			),
			extrachill_artist_platform_manager_state( 0, array( 'artist_id' => (string) $managed['profile'] ) )
		);
	}

	public function test_deep_link_args_are_validated(): void {
		$owner   = (int) self::factory()->user->create();
		$managed = $this->managed_profile( 'Mgr Args Band', $owner );

		$this->assertSame(
			array(
				'artist_id' => $managed['profile'],
				'tab'       => '',
			),
			extrachill_artist_platform_manager_request(
				array(
					'artist_id' => (string) $managed['profile'],
					'tab'       => 'nope',
				),
				$owner
			)
		);
		$this->assertSame(
			array(
				'artist_id' => 0,
				'tab'       => 'shows',
			),
			extrachill_artist_platform_manager_request(
				array(
					'artist_id' => array( 1 ),
					'tab'       => 'shows',
				),
				$owner
			)
		);

		$this->assertSame( 'https://artist.example.test/manage-artist/', extrachill_artist_platform_manager_url() );
		$this->assertSame( 'https://artist.example.test/manage-artist/?artist_id=12&tab=where-to-play', extrachill_artist_platform_manager_url( 12, 'where-to-play' ) );
		$this->assertSame( 'https://artist.example.test/manage-artist/?artist_id=12', extrachill_artist_platform_manager_url( 12, 'unknown' ) );
	}

	public function test_your_artists_links_open_the_manager_where_to_play_tab(): void {
		$owner   = (int) self::factory()->user->create();
		$managed = $this->managed_profile( 'Mgr Dashboard Band', $owner );
		$tab_url = 'https://artist.example.test/manage-artist/?artist_id=' . $managed['profile'] . '&tab=where-to-play';

		$link = $this->on_artist_blog( static fn() => extrachill_artist_platform_where_to_play_link( $managed['profile'] ) );
		$this->assertStringContainsString( 'href="' . esc_url( $tab_url ) . '"', $link );
		$this->assertStringNotContainsString( '/where-to-play/?', $link, 'Not the external lookup page.' );

		$html = $this->on_artist_blog(
			static function () use ( $managed ) {
				$user_artist_ids = array( $managed['profile'] );
				ob_start();
				include dirname( __DIR__ ) . '/inc/home/templates/your-artists.php';
				return (string) ob_get_clean();
			}
		);
		$this->assertStringContainsString( 'href="' . esc_url( $tab_url ) . '"', $html );
		$this->assertStringContainsString( 'href="' . esc_url( 'https://artist.example.test/manage-artist/?artist_id=' . $managed['profile'] ) . '"', $html, 'Manage Artist selects the profile.' );
	}

	public function test_render_reads_manager_state_and_passes_the_initial_tab(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/src/blocks/artist-manager/render.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local block source.
		$this->assertStringContainsString( 'extrachill_artist_platform_manager_state( $current_user_id, $_GET )', $source );
		$this->assertStringContainsString( "'initialTab'      => \$manager_state['initialTab']", $source );
		$this->assertStringContainsString( "'userArtists'     => \$manager_state['userArtists']", $source );
	}
}
