<?php
/**
 * `wp extrachill events where-to-play` over real artists, rooms and shows (extrachill#2251).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Events\WhereToPlayCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Core\WhereToPlay\VenueContactDiscovery;
use ExtraChillEvents\Core\WhereToPlay\WhereToPlayService;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class WhereToPlayCommandTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const INQUIRY_URL = 'https://events.extrachill.com/venue/small-room/?ec_from=where-to-play#booking-inquiry';

	/** Band shared a bill with Neighbor out of town, and Neighbor plays Austin's Small Room. */
	public function set_up(): void {
		$this->enter_events_site();
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$band     = $this->create_term( 'artist', 'Band' );
		$neighbor = $this->create_term( 'artist', 'Neighbor' );
		$austin   = $this->create_city( 'Austin', 'Texas' );
		$venues   = array();
		foreach ( array(
			'Far Room'   => 'club',
			'Small Room' => 'bar_gig',
		) as $name => $tier ) {
			$venues[ $name ] = $this->create_term( 'venue', $name );
			update_term_meta( $venues[ $name ], '_venue_tier', $tier );
			update_term_meta( $venues[ $name ], VenueContactDiscovery::META_CHECKED_AT, time() );
		}
		$this->create_event(
			array(),
			'-60 days',
			array(
				'venue'  => $venues['Far Room'],
				'artist' => array( $band, $neighbor ),
			)
		);
		$this->create_event(
			array(),
			'-10 days',
			array(
				'venue'    => $venues['Small Room'],
				'artist'   => $neighbor,
				'location' => $austin,
			)
		);
		// The way extrachill-booking lets a venue take inquiries.
		add_filter(
			WhereToPlayService::VENUE_ACTION_FILTER,
			static fn( $action, $venue_id ) => $venues['Small Room'] === $venue_id ? array(
				'type'  => 'inquiry',
				'label' => 'Send booking inquiry',
				'url'   => self::INQUIRY_URL,
			) : $action,
			10,
			2
		);
		$this->replace_ability( 'extrachill/track-analytics-event', '__return_true' );
		$this->replace_ability(
			'extrachill/artist-query-local-support-candidates',
			static fn() => array(
				'candidates' => array(
					array(
						'slug' => 'neighbor',
						'name' => 'Neighbor',
					),
				),
			)
		);
		// Production counts lookups in the persistent object cache.
		add_filter( 'extrachill_rate_limit_store', static fn() => static fn(): int => 1 );
	}

	private function command( array $args, array $assoc_args = array() ): callable {
		return static fn() => ( new WhereToPlayCommand() )( $args, $assoc_args );
	}

	public function test_command_is_registered(): void {
		$this->assertSame( WhereToPlayCommand::class, CommandRegistry::map()['extrachill events where-to-play'] ?? null );
	}

	public function test_prints_ranked_rooms_and_acts(): void {
		$this->run_cli( $this->command( array( 'band', 'austin' ) ) );

		$this->assertSame(
			array(
				array(
					'artist'      => 'band',
					'city'        => 'austin',
					'venue_limit' => 8,
					'act_limit'   => 8,
				),
			),
			$this->ability_inputs( WhereToPlayCommand::ABILITY )
		);
		$this->assertSame( 'Rooms in Austin that book acts like Band:', $this->cli->output[0] );
		$this->assertSame(
			array(
				array(
					array(
						'rank'             => '1',
						'venue'            => 'Small Room',
						'tier'             => 'bar_gig',
						'comparable_bills' => '1',
						'action'           => 'inquiry',
						'url'              => self::INQUIRY_URL,
					),
				),
				array(
					array(
						'act'           => 'Neighbor',
						'shared_bills'  => '1',
						'shared_rooms'  => '1',
						'local_support' => 'yes',
					),
				),
			),
			$this->cli->tables()
		);
	}

	public function test_counts_are_kept_within_the_server_limits(): void {
		$this->run_cli(
			$this->command(
				array( 'band', 'austin' ),
				array(
					'venues' => '500',
					'acts'   => '0',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'artist'      => 'band',
					'city'        => 'austin',
					'venue_limit' => 10,
					'act_limit'   => 1,
				),
			),
			$this->ability_inputs( WhereToPlayCommand::ABILITY )
		);
	}

	public function test_errors_stop_the_command(): void {
		$this->assertSame( 'We could not find that city on the calendar.', $this->command_error( $this->command( array( 'band', 'nowhere' ) ) ) );
		$this->assertStringStartsWith( 'Artist and city are required.', $this->command_error( $this->command( array( 'band' ) ) ) );
	}

	public function test_requires_the_events_site(): void {
		$this->assert_requires_site( 'events', $this->command( array( 'band', 'austin' ) ) );
	}
}
