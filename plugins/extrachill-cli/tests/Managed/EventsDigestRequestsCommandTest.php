<?php
/**
 * `wp extrachill events digest-requests` over real accounts and stored requests (extrachill#2268).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Events\DigestRequestsCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class EventsDigestRequestsCommandTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const ABILITY = 'extrachill/list-guest-digest-requests';

	private int $guest_id;

	/** One guest with a queued, unconfirmed request, and one who confirmed earlier. */
	public function set_up(): void {
		$this->enter_events_site();
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$this->guest_id = $this->create_user( 'subscriber', 'jo@yahoo.con' );
		update_user_meta(
			$this->guest_id,
			EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META,
			array(
				'fort-lauderdale' => array(
					'requested_at'    => 1764892800,
					'email_status'    => 'queued',
					'email_queued_at' => 1764892839,
					'email_action_id' => 86618159,
					'sends'           => 1,
				),
			)
		);
		update_user_meta(
			$this->create_user( 'subscriber', 'pat@example.com' ),
			EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META,
			array(
				'austin' => array(
					'requested_at' => 1764800000,
					'confirmed_at' => 1764800100,
				),
			)
		);
	}

	private function command( array $assoc_args = array() ): callable {
		return static fn() => ( new DigestRequestsCommand() )( array(), $assoc_args );
	}

	public function test_command_is_registered_with_its_options(): void {
		$this->assertSame( DigestRequestsCommand::class, CommandRegistry::map()['extrachill events digest-requests'] ?? null );

		// WP-CLI reads both the load stage and the accepted options from the comment.
		$doc = (string) ( new \ReflectionMethod( DigestRequestsCommand::class, '__invoke' ) )->getDocComment();
		$this->assertStringContainsString( '@when after_wp_load', $doc );
		$this->assertStringContainsString( '[--status=<status>]', $doc );
		$this->assertStringContainsString( '[--format=<format>]', $doc );
	}

	public function test_table_lists_every_request_newest_first(): void {
		$this->run_cli( $this->command() );

		$this->assertSame( array( array( 'status' => 'all' ) ), $this->ability_inputs( self::ABILITY ) );
		$rows = $this->cli->tables()[0];
		$this->assertSame(
			array(
				'user_id'          => (string) $this->guest_id,
				'email'            => 'j***@yahoo.con',
				'slug'             => 'fort-lauderdale',
				'status'           => 'pending',
				'requested_at'     => '2025-12-05 00:00',
				'confirmed_at'     => '',
				'email_status'     => 'queued',
				'sends'            => '1',
				'email_queued_at'  => '2025-12-05 00:00',
				'email_sent_at'    => '',
				'email_outcome'    => '',
				'email_outcome_at' => '',
				'reminded_at'      => '',
				'email_error'      => '',
			),
			$rows[0]
		);
		$this->assertSame( array( 'fort-lauderdale', 'austin' ), array_column( $rows, 'slug' ) );
		$this->assertSame( '2 request(s).', end( $this->cli->output ) );
	}

	public function test_provider_summary_uses_stored_outcomes_and_confirmation(): void {
		update_user_meta(
			$this->create_user( 'subscriber', 'guest@gmail.com' ),
			EXTRACHILL_EVENTS_GUEST_DIGEST_REQUESTS_META,
			array( 'austin' => array( 'email_outcome' => 'delivered' ) )
		);
		$this->run_cli( $this->command( array( 'by-provider' => true ) ) );
		$rows = array_column( $this->cli->tables()[0], null, 'provider' );
		$this->assertSame( '1', $rows['Gmail']['delivered'] );
		$this->assertSame( '2', $rows['Other']['requested'] );
		$this->assertSame( '1', $rows['Other']['confirmed'] );
		$this->assertContains( 'Delivered means accepted by the receiving server, not inbox placement.', $this->cli->output );
	}

	public function test_json_prints_the_stored_rows_with_one_status(): void {
		$this->run_cli(
			$this->command(
				array(
					'status' => 'pending',
					'format' => 'json',
				)
			)
		);

		$this->assertSame( array( array( 'status' => 'pending' ) ), $this->ability_inputs( self::ABILITY ) );
		$rows = $this->cli->json();
		$this->assertCount( 1, $rows );
		$this->assertSame( 86618159, $rows[0]['email_action_id'] );
		$this->assertSame( 1764892800, $rows[0]['requested_at'] );
		$this->assertNull( $rows[0]['confirmed_at'] );
	}

	public function test_unknown_options_are_rejected(): void {
		$this->assertSame( '--status must be pending, confirmed or all.', $this->command_error( $this->command( array( 'status' => 'sent' ) ) ) );
		$this->assertSame( '--format must be table or json.', $this->command_error( $this->command( array( 'format' => 'csv' ) ) ) );
	}

	public function test_ability_errors_stop_the_command(): void {
		wp_set_current_user( $this->guest_id );

		$this->assertStringContainsString( 'permission', $this->command_error( $this->command() ) );
		$this->assertSame( array(), $this->cli->output );
	}

	public function test_requires_the_events_site(): void {
		$this->assert_requires_site( 'events', $this->command() );
	}
}
