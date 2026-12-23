<?php
/**
 * `wp extrachill analytics outbound` over real recorded clicks (extrachill#2961).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Analytics\OutboundCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

final class OutboundCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const ABILITY = 'extrachill/get-outbound-clicks';

	public function set_up(): void {
		parent::set_up();
		$this->become_administrator();
	}

	/** Ticket clicks on the Events site. */
	private function record_ticket_clicks( int $times ): void {
		$this->record_event(
			'outbound_click',
			array(
				'dest_host' => 'ticketmaster.com',
				'category'  => 'ticketing',
			),
			'https://events.extrachill.com/events/show/',
			array( 'blog_id' => (int) ec_get_blog_id( 'events' ) ),
			$times
		);
	}

	private function record_spotify_click(): void {
		$this->record_event(
			'outbound_click',
			array(
				'dest_host' => 'open.spotify.com',
				'category'  => 'spotify',
			),
			'https://extrachill.com/story/'
		);
	}

	private function run_command( array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new OutboundCommand() )( array(), $assoc_args ) );
	}

	public function test_help_documents_the_include_bots_flag_as_a_no_op(): void {
		$help = ( new \ReflectionMethod( OutboundCommand::class, '__invoke' ) )->getDocComment();

		$this->assertStringContainsString( '[--include-bots]', $help );
		$this->assertStringContainsString( 'Deprecated compatibility flag; ignored.', $help );
		$this->assertStringContainsString( 'always includes all', $help );
		$this->assertStringContainsString( 'not a trustworthy human/bot filter', $help );
	}

	public function test_options_map_onto_the_ability_input_and_json_keeps_display_formatting(): void {
		$this->record_ticket_clicks( 1234 );
		$this->record_spotify_click();

		$this->run_command(
			array(
				'days'         => '7',
				'blog-id'      => (string) ec_get_blog_id( 'events' ),
				'category'     => 'ticketing',
				'limit'        => '10',
				'by'           => 'category',
				'format'       => 'json',
				'include-bots' => true,
			)
		);

		$this->assertSame(
			array(
				array(
					'days'     => 7,
					'blog_id'  => (int) ec_get_blog_id( 'events' ),
					'category' => 'ticketing',
					'limit'    => 10,
				),
			),
			$this->ability_inputs( self::ABILITY ),
			'The deprecated flag must not reach the ability.'
		);
		$this->assertSame(
			array(
				array(
					'category' => 'ticketing',
					'clicks'   => '1,234',
					'share'    => '100.0%',
				),
			),
			$this->cli->json()
		);
	}

	public function test_defaults_print_the_category_table_with_the_total_and_coverage_note(): void {
		$this->record_ticket_clicks( 1233 );
		$this->record_spotify_click();

		$this->run_command();

		$this->assertSame(
			array(
				array(
					'days'     => 28,
					'blog_id'  => 0,
					'category' => '',
					'limit'    => 25,
				),
			),
			$this->ability_inputs( self::ABILITY )
		);
		$this->assertSame(
			array(
				array(
					array(
						'category' => 'ticketing',
						'clicks'   => '1,233',
						'share'    => '99.9%',
					),
					array(
						'category' => 'spotify',
						'clicks'   => '1',
						'share'    => '0.1%',
					),
				),
			),
			$this->cli->tables()
		);
		$this->assertContains( 'Total outbound clicks: 1,234', $this->cli->output );
		$this->assertStringContainsString( 'Outbound clicks are limited to events classified as human', end( $this->cli->output ) );
	}
}
