<?php
/**
 * `wp extrachill events artist-links` over real artist terms and Data Machine Events' link storage.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Events\ArtistLinksCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class ArtistLinksCommandTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const ABILITY = 'data-machine-events/set-term-links';

	private int $artist_id;

	/** The Band has an Instagram handle and a Bandcamp link. */
	public function set_up(): void {
		$this->enter_events_site();
		$user_id = $this->create_user();
		get_userdata( $user_id )->add_cap( TeamAuthorization::ACCESS_CAPABILITY );
		wp_set_current_user( $user_id );
		$this->artist_id = $this->create_term( 'artist', 'The Band' );
		$this->set(
			array(
				'instagram' => 'the.band',
				'bandcamp'  => 'https://example.bandcamp.com',
			)
		);
	}

	/** Run `set` on The Band. */
	private function set( array $assoc_args ): void {
		$this->run_cli( fn() => ( new ArtistLinksCommand() )->set( array( (string) $this->artist_id ), $assoc_args ) );
	}

	private function set_error( array $assoc_args ): string {
		return $this->command_error( static fn() => ( new ArtistLinksCommand() )->set( array( 'the-band' ), $assoc_args ) );
	}

	private function get( string $artist, array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new ArtistLinksCommand() )->get( array( $artist ), $assoc_args ) );
	}

	public function test_command_is_registered(): void {
		$this->assertSame( ArtistLinksCommand::class, CommandRegistry::map()['extrachill events artist-links'] ?? null );
	}

	public function test_get_resolves_a_slug_and_prints_json(): void {
		$this->get( 'the-band', array( 'format' => 'json' ) );

		$this->assertSame(
			array(
				'term_id'   => $this->artist_id,
				'taxonomy'  => 'artist',
				'instagram' => 'the.band',
				'links'     => array( 'bandcamp' => 'https://example.bandcamp.com' ),
			),
			$this->cli->json()
		);
	}

	public function test_get_resolves_an_id_and_prints_a_table(): void {
		$this->get( (string) $this->artist_id );

		$this->assertSame(
			array(
				array(
					array(
						'platform' => 'instagram',
						'value'    => 'the.band',
					),
					array(
						'platform' => 'bandcamp',
						'value'    => 'https://example.bandcamp.com',
					),
				),
			),
			$this->cli->tables()
		);
	}

	public function test_set_merges_flags_over_json_and_keeps_other_links(): void {
		$this->set( array( 'links' => '{"spotify":"https://open.spotify.com/artist/old","x":"https://x.com/theband"}' ) );
		$this->set(
			array(
				'links'       => '{"spotify":"https://open.spotify.com/artist/new","x":""}',
				'spotify'     => '',
				'apple_music' => 'https://music.apple.com/artist/example',
				'instagram'   => '',
				'format'      => 'json',
			)
		);

		$inputs = $this->ability_inputs( self::ABILITY );
		$input  = end( $inputs );
		$this->assertSame( 'artist', $input['taxonomy'] );
		$this->assertSame( $this->artist_id, $input['term_id'] );
		$this->assertSame(
			array(
				'spotify'     => '',
				'x'           => '',
				'apple_music' => 'https://music.apple.com/artist/example',
				'instagram'   => '',
			),
			(array) $input['links'],
			'Flags override JSON, and omitted platforms are not sent.'
		);

		$printed = $this->cli->json();
		$this->assertSame( '', $printed['instagram'] );
		$this->assertEqualsCanonicalizing(
			array( 'https://example.bandcamp.com', 'https://music.apple.com/artist/example' ),
			$printed['links'],
			'Empty values clear a link, and omitted links stay.'
		);
		$this->get( 'the-band', array( 'format' => 'json' ) );
		$this->assertSame( $printed, $this->cli->json(), 'Set prints what is now stored.' );
	}

	public function test_invalid_requests_never_reach_the_ability(): void {
		$ran = $this->ability_inputs( self::ABILITY );

		$this->assertSame( '--links must be a JSON object.', $this->set_error( array( 'links' => '[]' ) ) );
		$this->assertSame( 'Provide --links or at least one platform flag.', $this->set_error( array() ) );
		$this->assertSame(
			'Artist term "999999" not found on Events.',
			$this->command_error( static fn() => ( new ArtistLinksCommand() )->get( array( '999999' ), array() ) )
		);
		$this->assertSame( $ran, $this->ability_inputs( self::ABILITY ) );
	}

	public function test_ability_errors_stop_the_command(): void {
		wp_set_current_user( $this->create_user() );
		$this->assertStringContainsString( 'permission', $this->set_error( array( 'instagram' => '' ) ) );

		$this->remove_ability( self::ABILITY );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		$this->assertStringContainsString( self::ABILITY . ' ability not available', $this->set_error( array( 'spotify' => '' ) ) );
	}

	public function test_requires_the_events_site(): void {
		$this->assert_requires_site( 'events', static fn() => ( new ArtistLinksCommand() )->get( array( 'the-band' ), array() ) );
		$this->assert_requires_site( 'events', static fn() => ( new ArtistLinksCommand() )->set( array( 'the-band' ), array( 'instagram' => '' ) ) );
	}
}
