<?php
/**
 * `wp extrachill newsletter send-campaign` over the real newsletter owner, with Sendy answered at the HTTP edge.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Newsletter\NewsletterCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-newsletter/tests/support/NewsletterSiteFixtures.php';

final class NewsletterSendCampaignCommandTest extends CommandTestCase {
	use \NewsletterSiteFixtures {
		set_up as private set_up_newsletter_sites;
	}

	private const ABILITY   = 'extrachill/send-campaign';
	private const SEND_PATH = '/api/campaigns/create.php';

	/** Sendy's lists: name and active subscribers by encrypted ID. */
	private const LISTS = array(
		'MainHash' => array( 'Main', 3000 ),
		'BoogieA'  => array( 'Boogieman A', 336 ),
		'BoogieB'  => array( 'Boogieman B', 312 ),
	);

	private int $newsletter;

	/** The newsletter fixtures create the sites. */
	protected static function network_site_keys(): array {
		return array();
	}

	public function set_up() {
		$this->set_up_newsletter_sites();
		$catalog = array();
		foreach ( self::LISTS as $id => $list ) {
			$catalog[] = array(
				'id'   => $id,
				'name' => $list[0],
			);
		}
		$this->sendy_responses = array(
			'/api/brands/get-brands.php' => '[{"id":"1","name":"Extra Chill"}]',
			'/api/lists/get-lists.php'   => (string) wp_json_encode( $catalog ),
			'/api/subscribers/active-subscriber-count.php' => static fn( array $body ): string => (string) self::LISTS[ $body['list_id'] ][1],
			self::SEND_PATH              => 'Campaign created and now sending',
		);
		$this->sign_in_admin();
		$this->enter_newsletter_site();
		$this->newsletter = $this->create_newsletter(
			array(
				'post_title'   => 'Under the Hood',
				'post_content' => '<p>Hello scene</p>',
			)
		);
	}

	private function send( array $flags ): callable {
		return fn() => ( new NewsletterCommand() )->send_campaign( array( (string) $this->newsletter ), $flags );
	}

	/** Campaigns Sendy was asked to send. */
	private function sends(): array {
		return $this->sendy_bodies( self::SEND_PATH );
	}

	/** Send the newsletter to every list. */
	private function send_to_all_lists(): void {
		$this->run_cli(
			$this->send(
				array(
					'all-lists' => true,
					'yes'       => true,
				)
			)
		);
	}

	public function test_a_post_and_exactly_one_target_are_required(): void {
		$this->assertStringContainsString( '--lists or --all-lists', $this->command_error( $this->send( array() ) ) );
		$both = array(
			'lists'     => 'a',
			'all-lists' => true,
		);
		$this->assertStringContainsString( '--lists or --all-lists', $this->command_error( $this->send( $both ) ) );
		$no_post = static fn() => ( new NewsletterCommand() )->send_campaign( array(), array( 'all-lists' => true ) );
		$this->assertStringContainsString( 'Post ID', $this->command_error( $no_post ) );
		$this->assertSame( array(), $this->ability_inputs( self::ABILITY ) );
	}

	public function test_the_default_is_a_preview(): void {
		$this->run_cli(
			$this->send(
				array(
					'all-lists' => true,
					'exclude'   => 'BoogieA, BoogieB,BoogieA',
				)
			)
		);

		$inputs = $this->ability_inputs( self::ABILITY );
		$this->assertCount( 1, $inputs );
		$this->assertTrue( $inputs[0]['dry_run'] );
		$this->assertTrue( $inputs[0]['all_lists'] );
		$this->assertArrayNotHasKey( 'list_ids', $inputs[0] );
		$this->assertSame( array( 'BoogieA', 'BoogieB' ), $inputs[0]['exclude_list_ids'] );
		$this->assertContains( 'Subject:  Under the Hood', $this->cli->output );
		$this->assertSame( array( 'MainHash' ), array_column( $this->cli->tables()[0], 'ID' ) );
		$this->assertContains( 'Excluded: Boogieman A (336)', $this->cli->output );
		$this->assertContains( 'Preview only. Nothing was sent. Re-run with --yes to send.', $this->cli->output );
		$this->assertSame( array(), $this->sends() );
	}

	public function test_yes_previews_then_sends(): void {
		$this->run_cli(
			$this->send(
				array(
					'lists' => 'MainHash',
					'yes'   => true,
				)
			)
		);

		$inputs = $this->ability_inputs( self::ABILITY );
		$this->assertSame( array( true, false ), array_column( $inputs, 'dry_run' ) );
		$this->assertSame( array( 'MainHash' ), $inputs[1]['list_ids'] );
		$this->assertEmpty( $inputs[1]['all_lists'] ?? false );
		$this->assertEmpty( $inputs[1]['force'] ?? false );
		$this->assertCount( 1, $this->sends() );
		$this->assertSame( 'MainHash', $this->sends()[0]['list_ids'] );
		$this->assertSame( 'Success: Campaign created and now sending', end( $this->cli->output ) );
	}

	public function test_schedule_and_timezone_reach_sendy(): void {
		$when = ( (int) gmdate( 'Y' ) + 1 ) . '-10-19 09:00';

		$this->sendy_responses[ self::SEND_PATH ] = 'Campaign scheduled';
		$this->run_cli(
			$this->send(
				array(
					'lists'    => 'MainHash',
					'schedule' => $when,
					'timezone' => 'America/Chicago',
					'yes'      => true,
				)
			)
		);

		$input = $this->ability_inputs( self::ABILITY )[1];
		$this->assertSame( array( $when, 'America/Chicago' ), array( $input['schedule_date_time'], $input['schedule_timezone'] ) );
		$this->assertSame( array( $when, 'America/Chicago' ), array( $this->sends()[0]['schedule_date_time'], $this->sends()[0]['schedule_timezone'] ) );
		$this->assertSame( 'Success: Campaign scheduled', end( $this->cli->output ) );
	}

	public function test_preview_warns_about_a_previous_send(): void {
		$this->send_to_all_lists();

		$this->run_cli( $this->send( array( 'all-lists' => true ) ) );

		$sent_at = get_post_meta( $this->newsletter, '_sendy_sent_at', true );
		$this->assertNotSame( '', $sent_at );
		$this->assertContains( "Warning: Already sent at {$sent_at}. A real send needs --force.", $this->cli->output );
	}

	public function test_a_second_send_needs_force(): void {
		$this->send_to_all_lists();
		$again = array(
			'all-lists' => true,
			'yes'       => true,
		);

		$this->assertStringContainsString( 'already sent', $this->command_error( $this->send( $again ) ) );
		$this->assertCount( 1, $this->sends() );

		$this->run_cli( $this->send( $again + array( 'force' => true ) ) );
		$inputs = $this->ability_inputs( self::ABILITY );
		$this->assertTrue( end( $inputs )['force'] );
		$this->assertCount( 2, $this->sends() );
	}

	public function test_json_is_one_document(): void {
		$this->run_cli(
			$this->send(
				array(
					'all-lists' => true,
					'format'    => 'json',
				)
			)
		);

		$this->assertCount( 1, $this->cli->output );
		$this->assertTrue( $this->cli->json()['dry_run'] );
		$this->assertSame( 3648, $this->cli->json()['total_active'] );
	}
}
