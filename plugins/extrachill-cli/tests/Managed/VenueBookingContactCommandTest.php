<?php
/**
 * `wp extrachill venues booking-contact` over real venues, with venue websites answered at the HTTP edge (extrachill#2420).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Events\VenueBookingContactCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Core\WhereToPlay\VenueContactDiscovery;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class VenueBookingContactCommandTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** @var array<string,string> Page HTML by URL; other URLs answer 503. */
	private array $pages = array();

	public function set_up(): void {
		$this->enter_events_site();
		wp_set_current_user( $this->create_user( 'administrator' ) );
		add_filter(
			'pre_http_request',
			fn( $response, array $args, string $url ): array => array(
				'headers'  => array(),
				'body'     => $this->pages[ $url ] ?? '',
				'response' => array(
					'code'    => isset( $this->pages[ $url ] ) ? 200 : 503,
					'message' => '',
				),
				'cookies'  => array(),
				'filename' => null,
			),
			10,
			3
		);
	}

	private function create_venue( string $name, string $website = '', string $html = '' ): int {
		$venue_id = $this->create_term( 'venue', $name );
		if ( '' !== $website ) {
			update_term_meta( $venue_id, VenueContactDiscovery::META_WEBSITE, $website );
		}
		if ( '' !== $html ) {
			$this->pages[ $website ] = $html;
		}
		return $venue_id;
	}

	private function command( array $args, array $assoc_args = array() ): callable {
		return static fn() => ( new VenueBookingContactCommand() )( $args, $assoc_args );
	}

	private function stored_email( int $venue_id ): string {
		return (string) get_term_meta( $venue_id, VenueContactDiscovery::META_EMAIL, true );
	}

	public function test_command_is_registered(): void {
		$this->assertSame( VenueBookingContactCommand::class, CommandRegistry::map()['extrachill venues booking-contact'] ?? null );
	}

	public function test_named_venue_is_always_rechecked_and_its_contact_stored(): void {
		$venue_id = $this->create_venue( 'The Room', 'https://theroom.com', '<a href="mailto:booking@theroom.com">booking@theroom.com</a>' );
		update_term_meta( $venue_id, VenueContactDiscovery::META_CHECKED_AT, time() );

		$this->run_cli( $this->command( array( 'the-room' ) ) );

		$this->assertSame(
			array(
				array(
					'venue'   => 'the-room',
					'force'   => true,
					'dry_run' => false,
				),
			),
			$this->ability_inputs( VenueBookingContactCommand::DISCOVER_ABILITY )
		);
		$this->assertSame(
			array(
				array(
					array(
						'venue_id' => (string) $venue_id,
						'venue'    => 'The Room',
						'status'   => 'found_email',
						'email'    => 'booking@theroom.com',
						'url'      => '',
						'requests' => '1',
						'message'  => '',
					),
				),
			),
			$this->cli->tables()
		);
		$this->assertSame( 'Success: 1 checked: 1 found email, 0 found url, 0 none, 0 error.', end( $this->cli->output ) );
		$this->assertSame( 'booking@theroom.com', $this->stored_email( $venue_id ) );
	}

	public function test_dry_run_reports_a_named_venue_without_storing_it(): void {
		$venue_id = $this->create_venue( 'The Room', 'https://theroom.com', '<a href="mailto:booking@theroom.com">booking@theroom.com</a>' );

		$this->run_cli( $this->command( array( (string) $venue_id ), array( 'dry-run' => true ) ) );

		$this->assertTrue( $this->ability_inputs( VenueBookingContactCommand::DISCOVER_ABILITY )[0]['dry_run'] );
		$this->assertSame( 'Success: 1 checked: 1 found email, 0 found url, 0 none, 0 error (dry run, nothing stored).', end( $this->cli->output ) );
		$this->assertSame( '', $this->stored_email( $venue_id ) );
	}

	public function test_venue_without_a_website_counts_as_none(): void {
		$this->create_venue( 'The Room' );

		$this->run_cli( $this->command( array( 'the-room' ) ) );

		$this->assertSame( 'no_website', $this->cli->tables()[0][0]['status'] );
		$this->assertSame( 'Success: 1 checked: 0 found email, 0 found url, 1 none, 0 error.', end( $this->cli->output ) );
	}

	public function test_backfill_checks_one_city_and_prints_a_row_per_venue(): void {
		$charleston = $this->create_city( 'Charleston' );
		$austin     = $this->create_city( 'Austin', 'Texas' );
		$venues     = array(
			$this->create_venue( 'A', 'https://a-room.com', '<a href="/booking">Booking</a>' ),
			$this->create_venue( 'B', 'https://b-room.com', '<p>Welcome</p>' ),
			$this->create_venue( 'C', 'https://c-room.com' ),
			$this->create_venue( 'D', 'https://d-room.com', '<p>Welcome</p>' ),
		);

		$this->pages['https://a-room.com/booking'] = '<p>Use the form below.</p>';
		foreach ( $venues as $venue_id ) {
			$this->create_event(
				array(),
				'+1 day',
				array(
					'venue'    => $venue_id,
					'location' => $venues[3] === $venue_id ? $austin : $charleston,
				)
			);
		}

		$this->run_cli(
			$this->command(
				array(),
				array(
					'backfill' => true,
					'limit'    => '3',
					'city'     => 'charleston',
					'dry-run'  => true,
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'limit'   => 3,
					'force'   => false,
					'dry_run' => true,
					'city'    => 'charleston',
				),
			),
			$this->ability_inputs( VenueBookingContactCommand::BACKFILL_ABILITY )
		);
		$rows = $this->cli->tables()[0];
		$this->assertSame(
			array(
				'A' => 'found_url',
				'B' => 'none',
				'C' => 'error',
			),
			array_column( $rows, 'status', 'venue' )
		);
		$this->assertSame( 'https://a-room.com/booking', $rows[0]['url'] );
		$this->assertStringContainsString( '503', $rows[2]['message'] );
		$this->assertSame( 'Success: 3 checked: 0 found email, 1 found url, 1 none, 1 error (dry run, nothing stored).', end( $this->cli->output ) );
	}

	public function test_backfill_defaults_and_limit_cap(): void {
		$this->create_city( 'Philadelphia', 'Pennsylvania' );

		$this->run_cli( $this->command( array(), array( 'backfill' => true ) ) );
		$this->assertSame( array( 'No venues due a check.', 'Success: 0 checked: 0 found email, 0 found url, 0 none, 0 error.' ), $this->cli->output );
		$this->run_cli(
			$this->command(
				array(),
				array(
					'backfill' => true,
					'limit'    => '9999',
					'force'    => true,
					'city'     => 'philadelphia',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'limit'   => 25,
					'force'   => false,
					'dry_run' => false,
				),
				array(
					'limit'   => 500,
					'force'   => true,
					'dry_run' => false,
					'city'    => 'philadelphia',
				),
			),
			$this->ability_inputs( VenueBookingContactCommand::BACKFILL_ABILITY )
		);
	}

	public function test_requires_either_a_venue_or_backfill(): void {
		$this->assertStringStartsWith( 'Pass a venue (ID or slug) or --backfill.', $this->command_error( $this->command( array() ) ) );
		$this->assertSame( 'Pass either a venue or --backfill, not both.', $this->command_error( $this->command( array( 'x' ), array( 'backfill' => true ) ) ) );
	}

	public function test_ability_errors_stop_the_command(): void {
		$this->assertSame( 'Venue not found.', $this->command_error( $this->command( array( 'nope' ) ) ) );
	}

	public function test_requires_the_events_site(): void {
		$this->assert_requires_site( 'events', $this->command( array(), array( 'backfill' => true ) ) );
	}
}
