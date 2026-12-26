<?php
/**
 * `wp extrachill venues qualify` and `source-aliases` over real venues, with venue websites answered at the HTTP edge (extrachill#3190).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use DataMachineEvents\Core\VenueSourceAliases;
use ExtraChill\CLI\Commands\Events\VenueDiscoveryCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Core\VenueExpansionRunner;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class VenueDiscoveryCommandTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const QUALIFY = 'extrachill/qualify-venue';
	private const GET     = 'data-machine-events/get-venue';
	private const UPDATE  = 'data-machine-events/update-venue-source-aliases';
	private const WEBSITE = 'https://first-avenue.com';

	/** Run as a network administrator, who may edit venues and qualify websites, while every venue website is down. */
	public function set_up(): void {
		$this->enter_events_site();
		$user_id = $this->create_user( 'administrator' );
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );
		add_filter(
			'pre_http_request',
			static fn(): array => array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 503,
					'message' => 'Service Unavailable',
				),
				'cookies'  => array(),
				'filename' => null,
			)
		);
	}

	private function qualify( array $assoc_args = array() ): callable {
		return static fn() => ( new VenueDiscoveryCommand() )->qualify( array( self::WEBSITE ), $assoc_args );
	}

	private function source_aliases( string $venue, array $assoc_args = array() ): callable {
		return static fn() => ( new VenueDiscoveryCommand() )->source_aliases( array( $venue ), $assoc_args );
	}

	/** Qualify the website and return the only input the ability ran with. Its schema turns the timeout into a float. */
	private function qualify_input( array $assoc_args = array() ): array {
		$this->run_cli( $this->qualify( $assoc_args ) );
		$inputs = $this->ability_inputs( self::QUALIFY );
		$this->assertCount( 1, $inputs );
		return $inputs[0];
	}

	public function test_qualify_defaults_to_the_expansion_timeout(): void {
		$input = $this->qualify_input();

		$this->assertSame( 60.0, $input['timeout_seconds'] );
		$this->assertSame( (float) VenueExpansionRunner::DEFAULT_PER_VENUE_TIMEOUT_SECONDS, $input['timeout_seconds'] );
		$this->assertSame( self::WEBSITE, $input['url'] );
	}

	public function test_qualify_passes_the_timeout_override(): void {
		$this->assertSame( 15.0, $this->qualify_input( array( 'timeout' => '15' ) )['timeout_seconds'] );
	}

	public function test_qualify_timeout_zero_is_uncapped(): void {
		$this->assertArrayNotHasKey( 'timeout_seconds', $this->qualify_input( array( 'timeout' => '0' ) ) );
	}

	public function test_qualify_rejects_a_non_numeric_timeout_before_running(): void {
		$this->assertSame( '--timeout must be a number of seconds (0 = uncapped).', $this->command_error( $this->qualify( array( 'timeout' => 'soon' ) ) ) );
		$this->assertSame( array(), $this->ability_inputs( self::QUALIFY ) );
	}

	public function test_qualify_help_documents_the_timeout(): void {
		$this->assertStringContainsString( '[--timeout=<seconds>]', (string) ( new \ReflectionMethod( VenueDiscoveryCommand::class, 'qualify' ) )->getDocComment() );
	}

	public function test_adding_aliases_keeps_commas_inside_a_fingerprint(): void {
		$venue_id = $this->create_term( 'venue', 'Round Rock Amp' );

		$this->run_cli( $this->source_aliases( (string) $venue_id, array( 'add' => 'ticketmaster:Z7r9jZa7-j, fingerprint:Round Rock Amphitheater|301 W Bagdad Ave, Round Rock' ) ) );

		$this->assertSame(
			array(
				array(
					'venue' => (string) $venue_id,
					'add'   => array( 'ticketmaster:Z7r9jZa7-j', 'fingerprint:Round Rock Amphitheater|301 W Bagdad Ave, Round Rock' ),
				),
			),
			$this->ability_inputs( self::UPDATE ),
			'Aliases split only before a prefix, and an empty remove is left out.'
		);
		$stored = VenueSourceAliases::get( $venue_id );
		$this->assertCount( 2, $stored );
		$this->assertSame( 'ticketmaster:Z7r9jZa7-j', $stored[0] );
		$this->assertStringStartsWith( 'fingerprint:', $stored[1] );
	}

	public function test_listing_resolves_a_slug_and_prints_the_aliases_as_json(): void {
		$venue_id = $this->create_term( 'venue', 'Round Rock Amp' );
		$this->assertSame( 'ticketmaster:Z7r9jZa7-j', VenueSourceAliases::add( $venue_id, 'ticketmaster:Z7r9jZa7-j' ) );

		$this->run_cli( $this->source_aliases( 'round-rock-amp', array( 'format' => 'json' ) ) );

		$this->assertSame( array( array( 'id' => $venue_id ) ), $this->ability_inputs( self::GET ) );
		$this->assertSame( array( '{"term_id":' . $venue_id . ',"name":"Round Rock Amp","source_aliases":["ticketmaster:Z7r9jZa7-j"]}' ), $this->cli->output );
	}

	public function test_alias_of_another_venue_stops_the_command(): void {
		$venue_id = $this->create_term( 'venue', 'Round Rock Amp' );
		$owner_id = $this->create_term( 'venue', 'Other' );
		VenueSourceAliases::add( $owner_id, 'ticketmaster:X' );

		$this->assertSame(
			"Alias \"ticketmaster:X\" already belongs to venue {$owner_id} (Other).",
			$this->command_error( $this->source_aliases( (string) $venue_id, array( 'add' => 'ticketmaster:X' ) ) )
		);
		$this->assertSame( array(), VenueSourceAliases::get( $venue_id ) );
	}

	public function test_missing_ability_points_at_the_events_site(): void {
		$venue_id = $this->create_term( 'venue', 'Round Rock Amp' );
		$this->remove_ability( self::GET );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$this->assertStringContainsString( '--url=events.extrachill.com', $this->command_error( $this->source_aliases( (string) $venue_id ) ) );
	}
}
