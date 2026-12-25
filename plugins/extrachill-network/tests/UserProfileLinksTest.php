<?php
/**
 * Links to a member's Community profile and its bbPress editor from any network site.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class UserProfileLinksTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
	}

	private const PROFILE_URL = 'https://community.extrachill.com/u/chris-huber';
	private const EDIT_URL    = 'https://community.extrachill.com/u/chris-huber/edit/';
	private const MISSING_ID  = 999999;

	private int $user_id;

	/**
	 * Site and user of each URL bbPress built.
	 *
	 * @var array[]
	 */
	private array $bbpress_calls = array();

	protected static function network_site_keys(): array {
		return array( 'community', 'events' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->assertTrue( function_exists( 'bbp_get_user_profile_edit_url' ), 'The suite runs real bbPress.' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->on_site(
			'community',
			static function (): void {
				update_option( 'permalink_structure', '/%postname%/' );
				update_option( '_bbp_include_root', 0 );
				update_option( '_bbp_user_slug', 'u' );
			}
		);
		$this->user_id       = self::factory()->user->create(
			array(
				'user_email'    => 'chris@example.com',
				'user_nicename' => 'chris-huber',
				'display_name'  => 'Chris Huber',
			)
		);
		$this->bbpress_calls = array();
		add_filter(
			'bbp_get_user_edit_profile_url',
			function ( $url, $user_id ) {
				$this->bbpress_calls[] = array( get_current_blog_id(), $user_id );
				return $url;
			},
			10,
			2
		);
	}

	public function test_public_profile_reads_global_users_without_switching(): void {
		$switches = $this->count_blog_switches(
			function (): void {
				$this->assertSame( self::PROFILE_URL, extrachill_get_user_community_profile_url( $this->user_id ) );
				$this->assertSame( '', extrachill_get_user_community_profile_url( self::MISSING_ID ), 'An unknown user has no public profile URL.' );
			}
		);

		$this->assertSame( 0, $switches );
	}

	public function test_editor_url_is_built_by_bbpress_on_community(): void {
		$switches = $this->count_blog_switches(
			fn () => $this->assertSame( self::EDIT_URL, extrachill_get_user_community_profile_edit_url( $this->user_id ) )
		);

		$this->assertSame( trailingslashit( extrachill_get_user_community_profile_url( $this->user_id ) ) . 'edit/', self::EDIT_URL, 'The editor extends the public profile URL.' );
		$this->assertSame( array( array( EC_BLOG_ID_COMMUNITY, $this->user_id ) ), $this->bbpress_calls );
		$this->assertSame( 1, $switches, 'Only the bbPress URL call switches.' );
		$this->assert_blog_context( 1, 0, 'The caller blog is restored.' );
	}

	public function test_editor_url_on_community_does_not_switch(): void {
		$this->on_site(
			'community',
			function (): void {
				$switches = $this->count_blog_switches(
					fn () => $this->assertSame( self::EDIT_URL, extrachill_get_user_community_profile_edit_url( $this->user_id ) )
				);
				$this->assertSame( 0, $switches );
			}
		);

		$this->assertSame( array( array( EC_BLOG_ID_COMMUNITY, $this->user_id ) ), $this->bbpress_calls );
	}

	public function test_unknown_user_never_reaches_bbpress(): void {
		$this->assertSame( '', extrachill_get_user_community_profile_edit_url( self::MISSING_ID ) );
		$this->assertSame( array(), $this->bbpress_calls );
	}

	public function test_email_resolves_the_user_and_restores_a_switched_caller(): void {
		switch_to_blog( EC_BLOG_ID_EVENTS );

		$this->assertSame( self::EDIT_URL, extrachill_get_user_community_profile_edit_url( self::MISSING_ID, 'chris@example.com' ) );
		$this->assert_blog_context( EC_BLOG_ID_EVENTS, 1 );
		$this->assertSame( array( array( EC_BLOG_ID_COMMUNITY, $this->user_id ) ), $this->bbpress_calls, 'bbPress receives the resolved user.' );
	}

	public function test_fallback_keeps_the_bbpress_route_shape(): void {
		add_filter( 'bbp_get_user_edit_profile_url', '__return_false', 20 );

		$this->assertSame( self::EDIT_URL, extrachill_get_user_community_profile_edit_url( $this->user_id ) );
		$this->assertCount( 1, $this->bbpress_calls, 'bbPress was asked first.' );
	}

	public function test_comment_form_links_the_escaped_editor_url(): void {
		wp_set_current_user( $this->user_id );
		$escaped = array();
		add_filter(
			'clean_url',
			static function ( $url, $original ) use ( &$escaped ) {
				$escaped[] = $original;
				return $url;
			},
			10,
			2
		);

		$defaults = apply_filters( 'comment_form_defaults', array() );

		$this->assertStringContainsString( 'Logged in as Chris Huber.', $defaults['logged_in_as'] );
		$this->assertStringContainsString( 'href="' . self::EDIT_URL . '"', $defaults['logged_in_as'] );
		$this->assertContains( self::EDIT_URL, $escaped, 'The editor URL is escaped at output.' );
	}

	/** @dataProvider comment_authors */
	public function test_comment_author_links_only_to_a_verified_account( string $author, string $email, string $date, bool $links ): void {
		$user_ids = array(
			'member'  => $this->user_id,
			'guest'   => 0,
			'deleted' => self::MISSING_ID,
		);
		$comment  = self::factory()->comment->create_and_get(
			array(
				'comment_post_ID'      => self::factory()->post->create(),
				'user_id'              => $user_ids[ $author ],
				'comment_author'       => 'Chris Huber',
				'comment_author_email' => $email,
				'comment_author_url'   => '',
				'comment_date'         => '2021-06-01 12:00:00',
			)
		);
		// The database cannot hold an unparseable date, so set it on the loaded comment.
		$comment->comment_date = $date;

		$this->assertSame( $email, $comment->comment_author_email );
		$this->assertSame( $links, extrachill_should_use_multisite_comment_links( $comment ) );
		$this->assertSame(
			$links ? '<a href="' . self::PROFILE_URL . '">Chris Huber</a>' : 'Chris Huber',
			extrachill_get_comment_author_link_multisite( $comment )
		);
	}

	public static function comment_authors(): array {
		$after  = '2025-03-01 12:00:00';
		$before = '2021-06-01 12:00:00';

		return array(
			'post-cutoff registered author links'       => array( 'member', 'chris@example.com', $after, true ),
			'post-cutoff author with a different email links' => array( 'member', 'old@staging.example', $after, true ),
			'pre-cutoff author with matching email links' => array( 'member', 'chris@example.com', $before, true ),
			'pre-cutoff email match is case-insensitive' => array( 'member', ' Chris@Example.COM ', $before, true ),
			'pre-cutoff author with mismatched email is plain' => array( 'member', 'someone-else@example.com', $before, false ),
			'pre-cutoff author with empty email is plain' => array( 'member', '', $before, false ),
			'comment exactly at the cutoff needs an email match' => array( 'member', 'someone-else@example.com', '2024-02-09 00:00:00', false ),
			'unparseable date needs an email match'     => array( 'member', 'someone-else@example.com', 'not-a-date', false ),
			'guest author is plain'                     => array( 'guest', 'chris@example.com', $after, false ),
			'post-cutoff comment from a deleted user is plain' => array( 'deleted', 'chris@example.com', $after, false ),
			'pre-cutoff comment from a deleted user is plain' => array( 'deleted', 'chris@example.com', $before, false ),
		);
	}
}
