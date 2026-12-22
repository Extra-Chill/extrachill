<?php
/**
 * The artist homepage hero links the artist tour for visitors who have no artist yet.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';

final class HomeHeroTourLinkTest extends EC_Artist_Platform_TestCase {
	private function render_hero( bool $is_logged_in, bool $can_create_artists, array $artist_ids = array() ): string {
		$user = $is_logged_in ? self::factory()->user->create_and_get() : new WP_User( 0 );
		ob_start();
		ec_render_artist_home_hero( $user, $is_logged_in, $can_create_artists, $artist_ids );
		return (string) ob_get_clean();
	}

	private function assert_tour_button( string $html ): void {
		$pattern = '#<a href="' . preg_quote( esc_url( ec_get_site_url( 'artist' ) . '/tour' ), '#' ) . '" class="button-tertiary button-medium">\s*See What You Get\s*</a>#';
		$this->assertSame( 1, preg_match_all( $pattern, $html ) );
		$this->assertStringNotContainsString( 'Learn More', $html );
	}

	public function test_logged_out_hero_links_the_tour(): void {
		$html = $this->render_hero( false, false );

		$this->assertStringContainsString( 'Sign Up', $html );
		$this->assert_tour_button( $html );
	}

	public function test_hero_for_user_who_can_create_their_first_artist_links_the_tour(): void {
		$html = $this->render_hero( true, true );

		$this->assertStringContainsString( 'Create Artist Profile', $html );
		$this->assert_tour_button( $html );
	}

	public function test_other_hero_states_are_unchanged(): void {
		$request_access = $this->render_hero( true, false );
		$this->assertStringContainsString( 'Request Artist Access', $request_access );
		$this->assertStringContainsString( 'Learn More', $request_access );
		$this->assertStringNotContainsString( 'See What You Get', $request_access );

		$this->assertStringNotContainsString( 'See What You Get', $this->render_hero( true, true, array( 1 ) ) );
	}
}
