<?php
/**
 * The profile Shows section: who sees it, and who is asked to add a show.
 *
 * Shows come from the projection the Events site publishes. Rendering makes no HTTP request.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';

final class ArtistShowsSectionTest extends EC_Artist_Platform_TestCase {
	/** Artist terms with published shows. Results are memoized per ID for the whole process. */
	private const NO_SHOWS = 9290010;
	private const PAST     = 9290011;
	private const UPCOMING = 9290012;

	/** The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	private function render( int $artist_id, int $term_id ): string {
		ob_start();
		ec_render_artist_profile_shows_section( $artist_id, $term_id );
		return (string) ob_get_clean();
	}

	private function publish_shows(): void {
		$show = static fn( string $title ) => array(
			array(
				'title'     => $title,
				'permalink' => 'https://events.example.test/show',
			),
		);
		$this->publish_artist_shows( self::NO_SHOWS );
		$this->publish_artist_shows( self::PAST, array( 'past' => $show( 'Old show' ) ) );
		$this->publish_artist_shows( self::UPCOMING, array( 'upcoming' => $show( 'Next show' ) ) );
	}

	public function test_submit_url_is_the_events_form_without_guessed_context(): void {
		$events = ec_with_blog( (int) ec_get_blog_id( 'events' ), static fn() => home_url( '/submit' ) );
		$this->assertSame( $events, ec_artist_shows_submit_url() );
		$this->assertStringNotContainsString( '?', ec_artist_shows_submit_url() );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
	}

	public function test_only_managers_see_an_empty_section_and_the_add_a_show_link(): void {
		$this->publish_shows();
		$this->forbid_http_requests();
		$artist_id  = $this->create_artist_profile( 'Shows Band' );
		$other_id   = $this->create_artist_profile( 'Another Band' );
		$manager_id = (int) self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$fan_id     = (int) self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->create_artist_membership( $manager_id, $artist_id );
		$submit_link = 'href="' . esc_url( ec_artist_shows_submit_url() ) . '"';

		foreach ( array(
			'visitor' => 0,
			'manager' => $manager_id,
			'fan'     => $fan_id,
		) as $viewer => $user_id ) {
			wp_set_current_user( $user_id );
			$manages = 'manager' === $viewer;
			foreach ( array( 0, self::NO_SHOWS, self::PAST, self::UPCOMING ) as $term_id ) {
				$message   = "{$viewer}, term {$term_id}";
				$has_shows = in_array( $term_id, array( self::PAST, self::UPCOMING ), true );
				$html      = $this->render( $artist_id, $term_id );
				$asks      = $manages && self::UPCOMING !== $term_id;

				$this->assertSame( $manages || $has_shows, ec_artist_profile_has_shows( $artist_id, $term_id ), $message );
				$this->assertSame( $manages || $has_shows, '' !== $html, $message );
				$this->assertSame( $asks, str_contains( $html, 'Add a show' ), $message );
				$this->assertSame( $asks, str_contains( $html, $submit_link ), $message );
				$this->assertSame( self::PAST === $term_id, str_contains( $html, 'Old show' ), $message );
				$this->assertSame( self::UPCOMING === $term_id, str_contains( $html, 'Next show' ), $message );
			}
			$this->assertFalse( ec_artist_profile_has_shows( $other_id, 0 ), 'Managing another artist grants nothing.' );
		}
	}
}
