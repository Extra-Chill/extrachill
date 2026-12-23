<?php
/**
 * `wp extrachill events add-city`, `venues expand`, `venues expand-report` and
 * `events submissions report` over real pipelines, jobs and analytics.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\Database\Pipelines\Pipelines;
use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Events\AddCityCommand;
use ExtraChill\CLI\Commands\Events\SubmissionReviewReportCommand;
use ExtraChill\CLI\Commands\Events\VenueExpandCommand;
use ExtraChill\CLI\Commands\Events\VenueExpansionReportCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Abilities\EventSubmissionReviewTelemetry;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class EventsCityExpansionCommandTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const PLAN_WARNING = 'Warning: Plan only. Pass --apply to schedule this bounded batch.';

	/** Run as an administrator, with the geocoder knowing every city but Nowhere. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->bind_workflow_abilities();
		wp_set_current_user( $this->create_user( 'administrator' ) );
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) {
				if ( 'nominatim.openstreetmap.org' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
					return new \WP_Error( 'http_blocked', 'Unexpected request: ' . $url );
				}
				$place = array(
					'lat'          => '36.16',
					'lon'          => '-86.78',
					'display_name' => 'Nashville, Tennessee, United States',
					'address'      => array(
						'state'   => 'Tennessee',
						'country' => 'United States',
					),
				);
				return array(
					'headers'  => array(),
					'body'     => (string) wp_json_encode( str_contains( $url, 'Nowhere' ) ? array() : array( $place ) ),
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	private function add_city_error( string $city ): string {
		return $this->command_error( static fn() => ( new AddCityCommand() )( array( $city ), array() ) );
	}

	/** Run `venues expand` and return the input its ability received. */
	private function expand( array $assoc_args ): array {
		$this->run_cli( static fn() => ( new VenueExpandCommand() )( array(), $assoc_args ) );
		$inputs = $this->ability_inputs( 'extrachill/expand-venues' );
		return end( $inputs );
	}

	private function expand_error( array $assoc_args ): string {
		return $this->command_error( static fn() => ( new VenueExpandCommand() )( array(), $assoc_args ) );
	}

	/** Store a queued expansion job. */
	private function create_job( array $engine_data, int $parent_job_id = 0 ): int {
		$job_id = ( new Jobs() )->create_job(
			array(
				'pipeline_id'   => 'direct',
				'flow_id'       => 'direct',
				'parent_job_id' => $parent_job_id,
				'engine_data'   => $engine_data,
			)
		);
		$this->assertIsInt( $job_id );
		return $job_id;
	}

	public function test_commands_are_registered_under_the_extrachill_root(): void {
		$map = CommandRegistry::map();

		$this->assertSame( AddCityCommand::class, $map['extrachill events add-city'] ?? null );
		$this->assertSame( VenueExpandCommand::class, $map['extrachill venues expand'] ?? null );
		$this->assertSame( VenueExpansionReportCommand::class, $map['extrachill venues expand-report'] ?? null );
		$this->assertSame( SubmissionReviewReportCommand::class, $map['extrachill events submissions report'] ?? null );
		foreach ( array_keys( $map ) as $command ) {
			$this->assertStringStartsWith( 'extrachill ', $command );
		}
	}

	public function test_add_city_creates_the_pipeline_with_default_options(): void {
		$this->run_cli( static fn() => ( new AddCityCommand() )( array( 'Nashville, TN' ), array( 'skip-dice' => true ) ) );

		$this->assertSame(
			array(
				array(
					'city'      => 'Nashville, TN',
					'radius'    => '50',
					'interval'  => 'daily',
					'skip_dice' => true,
					'force'     => false,
					'dry_run'   => false,
				),
			),
			$this->ability_inputs( 'extrachill/add-city' )
		);
		$printed = implode( "\n", $this->cli->output );
		$this->assertStringStartsWith( 'Success: ', $printed );
		$this->assertStringContainsString( 'Coordinates: 36.16,-86.78', $printed );
		$this->assertSame( 1, preg_match( '/Pipeline ID: (\d+)/', $printed, $match ), $printed );
		$this->assertSame( 'Nashville Events', ( new Pipelines() )->get_pipeline( (int) $match[1] )['pipeline_name'] );
		$this->assertSame( 1, substr_count( $printed, '✓' ), 'Only the Ticketmaster flow is created.' );
	}

	public function test_add_city_reports_failures(): void {
		$this->assertStringContainsString( 'City name is required.', $this->add_city_error( '' ) );
		$this->assertSame( array(), $this->ability_inputs( 'extrachill/add-city' ) );
		$this->assertSame( 'No geocoding results for: Nowhere', $this->add_city_error( 'Nowhere' ) );

		$this->replace_ability( 'extrachill/add-city', static fn() => array( 'error' => 'Could not geocode.' ) );
		$this->assertSame( 'Could not geocode.', $this->add_city_error( 'Nashville, TN' ), 'An error in the result also stops the command.' );
	}

	public function test_commands_require_the_events_site(): void {
		$this->assert_requires_site( 'events', static fn() => ( new AddCityCommand() )( array( 'Austin, TX' ), array() ) );
		$this->assert_requires_site( 'events', static fn() => ( new VenueExpandCommand() )( array(), array( 'city' => 'Austin, TX' ) ) );
		$this->assert_requires_site( 'events', static fn() => ( new VenueExpansionReportCommand() )( array(), array() ) );
		$this->assert_requires_site( 'events', static fn() => ( new SubmissionReviewReportCommand() )( array(), array() ) );
	}

	public function test_expand_needs_exactly_one_city_source(): void {
		$message = 'Provide exactly one of --city or --cities-file.';

		$this->assertSame( $message, $this->expand_error( array() ) );
		$this->assertSame(
			$message,
			$this->expand_error(
				array(
					'city'        => 'A',
					'cities-file' => 'b',
				)
			)
		);
		$this->assertSame( 'No cities were found.', $this->expand_error( array( 'cities-file' => get_temp_dir() . 'missing-cities.txt' ) ) );
	}

	public function test_expand_plans_a_cities_file_without_scheduling(): void {
		$file = wp_tempnam( 'cities' );
		file_put_contents( $file, "# rollout\n\n Charleston, SC \nAustin, TX\nCharleston, SC\n  # later\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Operator input file.
		$input = $this->expand(
			array(
				'cities-file'         => $file,
				'max-venues-per-city' => '5',
			)
		);
		wp_delete_file( $file );

		$this->assertSame( array( 'Charleston, SC', 'Austin, TX' ), $input['cities'], 'Comments, blanks and duplicates are skipped.' );
		$this->assertSame( 2, $input['discovery_budget'] );
		$this->assertSame( 10, $input['qualification_budget'] );
		$this->assertTrue( $input['skip_existing'] );
		$this->assertFalse( $input['apply'] );
		$this->assertArrayNotHasKey( 'agent_slug', $input, 'A plan resolves no agent.' );
		$this->assertArrayNotHasKey( 'query', $input );
		$this->assertArrayNotHasKey( 'preset', $input );

		$this->assertSame( self::PLAN_WARNING, array_pop( $this->cli->output ) );
		$plan = $this->cli->json();
		$this->assertSame( 'plan', $plan['mode'] );
		$this->assertSame( array( 'Charleston, SC', 'Austin, TX' ), array_column( $plan['plan']['cities'], 'city' ) );
	}

	public function test_expand_forwards_discovery_options(): void {
		$input = $this->expand(
			array(
				'city'          => 'Austin, TX',
				'query'         => ' jazz clubs ',
				'preset'        => 'small-room',
				'skip-existing' => false,
			)
		);
		$this->assertSame( 'jazz clubs', $input['query'] );
		$this->assertSame( 'small-room', $input['preset'] );
		$this->assertSame( 1, $input['discovery_budget'], 'A preset keeps one discovery operation per city.' );
		$this->assertFalse( $input['skip_existing'] );

		$input = $this->expand(
			array(
				'city'   => 'Florence, SC',
				'preset' => 'small-town',
			)
		);
		$this->assertSame( 'small-town', $input['preset'] );
	}

	public function test_expand_apply_schedules_jobs_for_the_agent(): void {
		$agent_id = ( new Agents() )->create_if_missing( 'scout', 'Scout', get_current_user_id() );
		$input    = $this->expand(
			array(
				'city'  => 'Austin, TX',
				'apply' => true,
				'agent' => 'scout',
			)
		);

		$this->assertTrue( $input['apply'] );
		$this->assertSame( 'scout', $input['agent_slug'] );
		$this->assertNotContains( self::PLAN_WARNING, $this->cli->output );
		$result = $this->cli->json();
		$this->assertSame( 'apply', $result['mode'] );
		$this->assertCount( 1, $result['batch']['job_ids'] );
		$job = ( new Jobs() )->get_job( $result['batch']['job_ids'][0] );
		$this->assertSame( $agent_id, (int) $job['agent_id'] );
		$this->assertSame( 'Austin, TX', $job['engine_data']['task_params']['city'] );
	}

	public function test_expand_report_reads_the_selected_jobs(): void {
		$batch_id = $this->create_job(
			array(
				'batch'       => true,
				'batch_total' => 1,
			)
		);
		$this->create_job( array( 'task_params' => array( 'city' => 'Austin, TX' ) ), $batch_id );
		$job_ids = array(
			$this->create_job( array( 'task_params' => array( 'city' => 'Macon, GA' ) ) ),
			$this->create_job( array( 'task_params' => array( 'city' => 'Boone, NC' ) ) ),
		);
		$report  = function ( array $assoc_args ): array {
			$this->run_cli( static fn() => ( new VenueExpansionReportCommand() )( array(), $assoc_args ) );
			return array_column( $this->cli->json()['cities'], 'city' );
		};

		$this->assertSame( array( 'Macon, GA', 'Boone, NC' ), $report( array( 'job-ids' => implode( ',', $job_ids ) ) ) );
		$this->assertSame(
			array( 'Austin, TX' ),
			$report(
				array(
					'batch-job-id' => (string) $batch_id,
					'job-ids'      => implode( ',', $job_ids ),
				)
			)
		);
		$this->assertSame(
			array(
				array( 'job_ids' => $job_ids ),
				array(
					'batch_job_id' => $batch_id,
					'job_ids'      => $job_ids,
				),
			),
			$this->ability_inputs( 'extrachill/venue-expansion-report' )
		);
	}

	public function test_submissions_report_counts_recorded_verdicts(): void {
		$verdict = array(
			'decision' => 'approve',
			'agent'    => 'events-bot',
		);
		EventSubmissionReviewTelemetry::verdict( $this->create_event(), $verdict, '', 0 );
		EventSubmissionReviewTelemetry::verdict( $this->create_event(), $verdict, '', 0 );

		$this->run_cli(
			static fn() => ( new SubmissionReviewReportCommand() )(
				array(),
				array(
					'days'   => '7',
					'format' => 'json',
				)
			)
		);
		$report = $this->cli->json();
		$this->assertSame( 7, $report['days'] );
		$this->assertSame( 2, $report['bot_decisions']['approve'] );
		$this->assertNull( $report['human_agreement_rate'], 'JSON keeps an unknown rate as null.' );

		$this->run_cli( static fn() => ( new SubmissionReviewReportCommand() )( array(), array() ) );
		$this->assertContains(
			array(
				'metric' => 'bot_decisions',
				'label'  => 'approve',
				'value'  => '2',
			),
			$this->cli->tables()[0]
		);
		$this->assertSame( array( array( 'days' => 7 ), array( 'days' => 30 ) ), $this->ability_inputs( 'extrachill/event-submission-review-report' ) );
	}
}
