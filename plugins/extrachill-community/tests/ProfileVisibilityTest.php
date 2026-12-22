<?php
/**
 * Search visibility and suppression of member profiles.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Opens real bbPress profiles as visitors, moderators and owners. */
class ProfileVisibilityTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
		tear_down as tear_down_community_site;
	}
	use MemberFixtures;

	/** @var int[] Status codes sent. */
	private array $statuses = array();

	/** Rank points in the profile header read the Events, Artist and Wire sites. */
	protected static function fixture_site_keys(): array {
		return array( 'main', 'community', 'events', 'artist', 'wire' );
	}

	/** Record status headers. */
	public function set_up(): void {
		$this->set_up_community_site();
		add_filter(
			'status_header',
			function ( $header, $code ) {
				$this->statuses[] = $code;
				return $header;
			},
			10,
			2
		);
	}

	/** Forget the displayed member. */
	public function tear_down(): void {
		$this->leave_profile();
		$this->tear_down_community_site();
	}

	/**
	 * Create a member with a moderation record.
	 *
	 * @param string $name  Display name.
	 * @param string $state Moderation state.
	 * @return int User ID.
	 */
	private function moderated_member( string $name, string $state = 'banned' ): int {
		$user_id = $this->member( $name );
		update_user_meta(
			$user_id,
			extrachill_users_moderation_meta_key(),
			array(
				'state'      => $state,
				'reason_key' => 'spam',
			)
		);
		return $user_id;
	}

	/** Open a profile and run the suppression step of the request. */
	private function open_profile( int $user_id ): void {
		$this->visit_profile( $user_id );
		$this->assertTrue( bbp_is_single_user() );
		$this->statuses = array();
		extrachill_community_block_banned_profiles();
	}

	/** Suppression runs before templates are routed. */
	public function test_suppression_is_hooked(): void {
		$this->assertSame( 5, has_action( 'template_redirect', 'extrachill_community_block_banned_profiles' ) );
		$this->assertNotFalse( has_filter( 'wp_robots', 'extrachill_community_blocked_profile_robots' ) );
		$this->assertNotFalse( has_filter( 'wp_robots', 'extrachill_community_profile_robots' ) );
		$this->assertNotFalse( has_filter( 'wp_sitemaps_users_query_args', 'extrachill_community_exclude_blocked_users_from_sitemap' ) );
	}

	/** Visitors get a 404 and bbPress no longer routes the profile template. */
	public function test_blocked_profile_is_not_found_for_visitors(): void {
		$this->open_profile( $this->moderated_member( 'Spammer' ) );
		$this->assertTrue( is_404() );
		$this->assertFalse( bbp_is_single_user() );
		$this->assertFalse( $GLOBALS['wp_query']->bbp_is_single_user_profile );
		$this->assertSame( array( 404 ), $this->statuses );
		// Core skips cache headers once the suite has printed, so the call itself is checked.
		$this->assertStringContainsString( 'nocache_headers();', (string) file_get_contents( EXTRACHILL_COMMUNITY_PLUGIN_DIR . 'inc/user-profiles/blocked-profile.php' ) );
	}

	/** Members in good standing and other pages are untouched. */
	public function test_active_profiles_and_other_pages_are_untouched(): void {
		$this->open_profile( $this->member( 'Regular' ) );
		$this->assertFalse( is_404() );
		$this->assertSame( array(), $this->statuses );
		$this->assertSame( array(), extrachill_community_blocked_profile_robots( array() ) );

		$this->go_to( home_url( '/' ) );
		$this->statuses = array();
		extrachill_community_block_banned_profiles();
		$this->assertFalse( is_404() );
		$this->assertSame( array(), $this->statuses );
	}

	/** Moderators can review a blocked profile, which stays out of search. */
	public function test_moderators_can_review_a_blocked_profile(): void {
		$blocked = $this->moderated_member( 'Spammer' );
		wp_set_current_user( $this->moderator( 'Moderator' ) );
		$this->open_profile( $blocked );
		$this->assertFalse( is_404() );

		$robots = apply_filters( 'wp_robots', array( 'max-image-preview' => 'large' ) );
		$this->assertTrue( $robots['noindex'] );
		$this->assertTrue( $robots['nofollow'] );
		$this->assertSame( 'large', $robots['max-image-preview'] );
	}

	/** Blocked members leave the sitemap; reinstated ones and existing exclusions stay. */
	public function test_sitemap_excludes_blocked_members(): void {
		$banned     = $this->moderated_member( 'Banned' );
		$legacy     = $this->member( 'Legacy' );
		$reinstated = $this->moderated_member( 'Reinstated', 'active' );
		update_user_meta( $legacy, extrachill_users_legacy_ban_meta_key(), array( 'banned' => true ) );

		$args = apply_filters( 'wp_sitemaps_users_query_args', array( 'exclude' => array( 7 ) ) );
		$this->assertEqualsCanonicalizing( array( 7, $banned, $legacy ), $args['exclude'] );
		$this->assertNotContains( $reinstated, $args['exclude'] );

		$queries = get_num_queries();
		$this->assertEqualsCanonicalizing( array( $banned, $legacy ), extrachill_community_get_blocked_user_ids() );
		$this->assertSame( $queries, get_num_queries(), 'The blocked list is read once per request.' );
	}

	/** An invalid user ID is never blocked and never a participant. */
	public function test_missing_user_id(): void {
		$this->assertFalse( extrachill_community_user_is_blocked( 0 ) );
		$this->assertFalse( extrachill_community_user_has_participation( 0 ) );
	}

	/** Profiles without topics or replies are noindex, and only that. */
	public function test_empty_profile_is_noindexed(): void {
		$member = $this->member( 'Lurker' );
		$this->visit_profile( $member );
		$this->assertFalse( extrachill_community_user_has_participation( $member ) );
		$this->assertSame(
			array(
				'max-image-preview' => 'large',
				'noindex'           => true,
			),
			extrachill_community_profile_robots( array( 'max-image-preview' => 'large' ) )
		);
	}

	/** One topic or one reply makes a profile indexable. */
	public function test_participation_makes_a_profile_indexable(): void {
		$starter = $this->member( 'Starter' );
		$replier = $this->member( 'Replier' );
		$topic   = $this->create_topic( $this->create_forum(), array( 'post_author' => $starter ) );
		$this->create_reply( $topic, array( 'post_author' => $replier ) );
		bbp_update_user_topic_count( $starter );
		bbp_update_user_reply_count( $replier );

		foreach ( array( $starter, $replier ) as $member ) {
			$this->visit_profile( $member );
			$this->assertTrue( extrachill_community_user_has_participation( $member ) );
			$this->assertSame( array( 'max-image-preview' => 'large' ), extrachill_community_profile_robots( array( 'max-image-preview' => 'large' ) ) );
		}
	}

	/** Pages without a displayed member keep their directives. */
	public function test_other_pages_keep_their_robots(): void {
		$this->go_to( home_url( '/' ) );
		$this->assertSame( array(), extrachill_community_profile_robots( array() ) );

		$this->leave_profile();
		$GLOBALS['wp_query']->bbp_is_single_user = true;
		$this->assertTrue( bbp_is_single_user() );
		$this->assertSame( array(), extrachill_community_profile_robots( array() ) );
	}

	/** Member links pass no equity, and Edit Profile is the only primary action. */
	public function test_profile_header_markup(): void {
		$owner = $this->member( 'Owner' );
		update_user_meta(
			$owner,
			'_user_profile_dynamic_links',
			array(
				array(
					'type_key' => 'website',
					'url'      => 'https://example.com/band',
				),
			)
		);
		wp_set_current_user( $owner );
		$this->visit_profile( $owner );
		self::load_theme_file( 'core/icons.php' );
		$html = self::render( static fn() => bbp_get_template_part( 'user', 'details' ) );

		$this->assertSame( 1, preg_match( '#<a href="https://example.com/band"[^>]*\srel="([^"]*)"#s', $html, $link ) );
		$this->assertEqualsCanonicalizing( array( 'nofollow', 'ugc', 'noopener' ), explode( ' ', $link[1] ) );
		$this->assertSame( 1, substr_count( $html, 'button-primary' ) );
		$this->assertMatchesRegularExpression( '/class="button-primary button-small">\s*Edit Profile/', $html );
	}
}
