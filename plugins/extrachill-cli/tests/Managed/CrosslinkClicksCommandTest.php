<?php
/**
 * `wp extrachill analytics crosslink-clicks` over real posts, pageviews and clicks (extrachill#2961).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Analytics\CrosslinkClicksCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

final class CrosslinkClicksCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const ABILITY = 'extrachill/get-crosslink-clicks';

	private int $post_id;

	/** One story read 591 times, with two clicks on an inserted link and one on a manual link. */
	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->become_administrator();
		$this->post_id = self::factory()->post->create( array( 'post_title' => 'Grateful Dead story' ) );
		update_post_meta(
			$this->post_id,
			'_datamachine_internal_links',
			array( 'links' => array( array( 'url' => 'https://artist.extrachill.com/artists/grateful-dead/' ) ) )
		);
		$story = get_permalink( $this->post_id );
		$this->record_event( 'pageview', array( 'post_id' => $this->post_id ), $story, array(), 591 );
		$first_reader  = array( 'visitor_id' => wp_generate_uuid4() );
		$second_reader = array( 'visitor_id' => wp_generate_uuid4() );
		$this->record_event( 'content_link_click', $this->click( 'artist.extrachill.com', '/artists/grateful-dead/', 'network' ), $story, $first_reader );
		$this->record_event( 'content_link_click', $this->click( 'artist.extrachill.com', '/artists/grateful-dead/', 'network' ), $story, $second_reader );
		$this->record_event( 'content_link_click', $this->click( 'extrachill.com', '/other-story/', 'same_site' ), $story, $second_reader );
	}

	private function click( string $dest_host, string $dest_path, string $link_kind ): array {
		return array(
			'post_id'   => $this->post_id,
			'dest_host' => $dest_host,
			'dest_path' => $dest_path,
			'link_kind' => $link_kind,
		);
	}

	private function run_command( array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new CrosslinkClicksCommand() )( array(), $assoc_args ) );
	}

	public function test_defaults_cover_every_post_on_the_current_site(): void {
		$this->run_command();

		$this->assertSame(
			array(
				array(
					'days'    => 28,
					'blog_id' => 0,
					'post_id' => 0,
					'limit'   => 25,
				),
			),
			$this->ability_inputs( self::ABILITY )
		);
	}

	public function test_table_shows_totals_and_rates_without_destinations(): void {
		$this->run_command();

		$this->assertContains( '1 posts · 3 clicks / 591 human pageviews (0.51%) · inserted 2 · manual 1', $this->cli->output );
		$this->assertSame(
			array(
				array(
					array(
						'post_id'         => (string) $this->post_id,
						'title'           => 'Grateful Dead story',
						'pageviews'       => '591',
						'clicks'          => '3',
						'click_visitors'  => '2',
						'click_rate'      => '0.51%',
						'inserted_links'  => '1',
						'inserted_clicks' => '2',
						'manual_clicks'   => '1',
					),
				),
			),
			$this->cli->tables(),
			'Destinations only print for a single post.'
		);
	}

	public function test_options_map_onto_the_ability_input_and_one_post_lists_destinations(): void {
		$this->run_command(
			array(
				'post-id' => (string) $this->post_id,
				'days'    => '7',
				'blog-id' => '1',
				'limit'   => '5',
			)
		);

		$this->assertSame(
			array(
				array(
					'days'    => 7,
					'blog_id' => 1,
					'post_id' => $this->post_id,
					'limit'   => 5,
				),
			),
			$this->ability_inputs( self::ABILITY )
		);
		$tables = $this->cli->tables();
		$this->assertCount( 2, $tables );
		$this->assertSame(
			array(
				array(
					'destination' => 'artist.extrachill.com/artists/grateful-dead/',
					'clicks'      => '2',
					'link_kind'   => 'network',
					'origin'      => 'inserted',
				),
				array(
					'destination' => 'extrachill.com/other-story/',
					'clicks'      => '1',
					'link_kind'   => 'same_site',
					'origin'      => 'manual',
				),
			),
			$tables[1]
		);
	}

	public function test_json_passes_the_full_report_through(): void {
		$this->run_command( array( 'format' => 'json' ) );

		$report = $this->cli->json();
		$this->assertSame( array( 'blog_id', 'period', 'totals', 'posts', 'note' ), array_keys( $report ) );
		$this->assertSame( $this->post_id, $report['posts'][0]['post_id'] );
		$this->assertCount( 2, $report['posts'][0]['destinations'] );
	}
}
