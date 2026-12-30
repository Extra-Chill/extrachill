<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** The invitation uses the actual topic author and current artist relationships. */
class ArtistCornerPromptTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	protected static function fixture_site_keys(): array {
		return array( 'main', 'community', 'events', 'artist' );
	}

	public static function wpSetUpBeforeClass(): void {
		extrachill_users_install_teams_table();
	}

	public function test_only_a_new_artist_corner_topic_prompts_its_author(): void {
		$author = $this->create_member();
		wp_set_current_user( $author );
		$corner = $this->create_forum( 'Artist Corner', array( 'post_name' => 'artist-corner' ) );
		$other     = $this->create_forum();
		$topic     = $this->create_topic( $corner, array( 'post_author' => $author ) );
		$elsewhere = $this->create_topic( $other, array( 'post_author' => $author ) );

		$this->assertFalse( extrachill_community_artist_corner_prompt_eligible( $topic ) );
		extrachill_community_mark_artist_corner_topic( $elsewhere, $other );
		$this->assertFalse( extrachill_community_artist_corner_prompt_eligible( $elsewhere ) );
		extrachill_community_mark_artist_corner_topic( $topic, $corner );
		$this->assertTrue( extrachill_community_artist_corner_prompt_eligible( $topic ) );

		wp_set_current_user( $this->create_member() );
		$this->assertFalse( extrachill_community_artist_corner_prompt_eligible( $topic ) );
		wp_set_current_user( 0 );
		$this->assertFalse( extrachill_community_artist_corner_prompt_eligible( $topic ) );
		wp_set_current_user( $author );

		update_post_meta( $topic, '_ec_artist_corner_dismissed', true );
		$this->assertFalse( extrachill_community_artist_corner_prompt_eligible( $topic ) );
		delete_post_meta( $topic, '_ec_artist_corner_dismissed' );
		update_post_meta( $topic, '_ec_artist_corner_posted', time() - DAY_IN_SECONDS );
		$this->assertFalse( extrachill_community_artist_corner_prompt_eligible( $topic ) );
		$this->assertInstanceOf( WP_Post::class, extrachill_community_artist_corner_source( $topic, $author ), 'Approval can outlast the prompt.' );
	}

	public function test_existing_onboarding_or_an_unpublished_profile_hides_the_prompt_on_rerender(): void {
		$author = $this->create_member();
		wp_set_current_user( $author );
		$corner = $this->create_forum( 'Artist Corner', array( 'post_name' => 'artist-corner' ) );
		$topic  = $this->create_topic( $corner, array( 'post_author' => $author ) );
		extrachill_community_mark_artist_corner_topic( $topic, $corner );
		$this->assertTrue( extrachill_community_artist_corner_prompt_eligible( $topic ) );

		update_user_meta( $author, 'artist_access_request', array( 'type' => 'professional' ) );
		$this->assertFalse( extrachill_community_artist_corner_prompt_eligible( $topic ) );
		delete_user_meta( $author, 'artist_access_request' );

		global $wpdb;
		$claims = \ExtraChill\Users\Teams\TeamMembershipRepository::claims_table();
		$this->assertSame( 1, $wpdb->insert( $claims, array(
			'public_id'        => wp_generate_uuid4(),
			'team_type'        => EC_ARTIST_CLAIM_TEAM_TYPE,
			'team_id'          => 123,
			'claimant_user_id' => $author,
			'status'           => 'pending',
			'created_at'       => current_time( 'mysql', true ),
			'updated_at'       => current_time( 'mysql', true ),
		) ) );
		$this->assertFalse( extrachill_community_artist_corner_prompt_eligible( $topic ) );
		$wpdb->update( $claims, array( 'status' => 'cancelled' ), array( 'claimant_user_id' => $author ) );
		$this->assertTrue( extrachill_community_artist_corner_prompt_eligible( $topic ) );

		$artist = ec_with_blog(
			(int) ec_get_blog_id( 'artist' ),
			static fn() => self::factory()->post->create(
				array( 'post_type' => 'artist_profile', 'post_status' => 'draft', 'post_author' => $author )
			)
		);
		$this->assertGreaterThan( 0, $artist );
		$this->assertFalse( extrachill_community_artist_corner_prompt_eligible( $topic ) );

		$manager = $this->create_member();
		wp_set_current_user( $manager );
		$manager_topic = $this->create_topic( $corner, array( 'post_author' => $manager ) );
		extrachill_community_mark_artist_corner_topic( $manager_topic, $corner );
		$this->assertTrue( extrachill_community_artist_corner_prompt_eligible( $manager_topic ) );
		$teams = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		$teams->insert( 'artist', $teams->new_row( 'artist', $artist, $manager, false, $author ) );
		$this->assertFalse( extrachill_community_artist_corner_prompt_eligible( $manager_topic ) );
	}

	public function test_prefill_copies_prose_and_web_links_only_for_the_author(): void {
		require_once WP_PLUGIN_DIR . '/extrachill-artist-platform/inc/join/artist-corner.php';

		$author = $this->create_member();
		wp_set_current_user( $author );
		$corner = $this->create_forum( 'Artist Corner', array( 'post_name' => 'artist-corner' ) );
		$topic  = $this->create_topic( $corner, array(
			'post_author'  => $author,
			'post_title'   => 'Porch Lights - New Single',
			'post_content' => '<p>We play folk.</p><p><a href="https://example.com/music">Listen here</a> https://example.org</p><img src="https://example.net/avatar.png">',
		) );
		extrachill_community_mark_artist_corner_topic( $topic, $corner );

		$draft = ec_with_blog( (int) ec_get_blog_id( 'artist' ), static fn() => ec_artist_corner_prefill( $topic ) );
		$this->assertArrayNotHasKey( 'artist_name', $draft, 'A topic title is usually a song or release.' );
		$this->assertSame( "We play folk.\nListen here", $draft['bio'] );
		$this->assertSame( "https://example.org\nhttps://example.com/music", $draft['links'] );

		wp_set_current_user( $this->create_member() );
		$this->assertSame( array(), ec_artist_corner_prefill( $topic ) );
	}
}
