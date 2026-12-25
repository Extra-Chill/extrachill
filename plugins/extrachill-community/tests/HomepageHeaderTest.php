<?php
/**
 * What the Community homepage header offers visitors and members.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** Fires the real homepage header hook on the Community front page. */
class HomepageHeaderTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	/**
	 * Render the homepage header.
	 *
	 * @param int $user_id Viewer, or 0 for a visitor.
	 * @return string
	 */
	private function header( int $user_id ): string {
		self::load_theme_file( 'components/ui.php' );
		wp_set_current_user( $user_id );
		$this->go_to( home_url( '/' ) );
		$this->assertTrue( is_front_page() );
		return self::render( static fn() => do_action( 'extrachill_community_home_header' ) );
	}

	/** The welcome leads with the community promise. */
	public function test_visitors_see_the_community_promise(): void {
		$this->assertStringContainsString( '>Music is better when it starts a conversation.</h1>', $this->header( 0 ) );
	}

	/** The join button opens the registration tab of the Community login page. */
	public function test_visitors_get_the_registration_link(): void {
		$this->assertStringContainsString( 'href="https://community.extrachill.com/login#tab-register"', $this->header( 0 ) );
	}

	/** The second button leads into live conversations. */
	public function test_visitors_get_the_recent_conversations_link(): void {
		$this->assertStringContainsString( 'href="https://community.extrachill.com/recent"', $this->header( 0 ) );
	}

	/** Composer actions are for members only. */
	public function test_visitors_do_not_get_composer_actions(): void {
		$visitor = $this->header( 0 );
		$this->assertStringNotContainsString( 'Create Discussion', $visitor );
		$this->assertStringNotContainsString( 'New Community Post', $visitor );
		$this->assertStringNotContainsString( 'new-topic-modal-trigger', $visitor );

		$member = $this->header( $this->create_member() );
		$this->assertStringContainsString( 'id="new-topic-modal-trigger"', $member );
		$this->assertStringContainsString( '>New Community Post</a>', $member );
		$this->assertStringNotContainsString( 'community-newcomer-welcome', $member );
	}
}
