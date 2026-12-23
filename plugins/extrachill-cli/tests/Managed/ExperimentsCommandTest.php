<?php
/**
 * `wp extrachill experiments` over Network's real lifecycle and Analytics' real reports (extrachill#2961).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Experiments\ExperimentsCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

final class ExperimentsCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const LIST_ABILITY       = 'extrachill/list-experiments';
	private const TRANSITION_ABILITY = 'extrachill/transition-experiment-state';
	private const REPORT_ABILITY     = 'extrachill/get-experiment-summary';
	private const ORPHAN_REFUSAL     = 'orphaned lifecycle record without a registered code definition';
	private const FUTURE_DEFINITION  = array(
		'typed'     => true,
		'threshold' => 0.75,
	);
	private const FUTURE_REPORT      = array(
		'sample_size' => 14,
		'ratio'       => 0.625,
		'available'   => false,
	);

	/** What Network lists for the copy-test definition. */
	private const COPY_TEST = array(
		'key'                => 'copy-test',
		'registered'         => true,
		'orphaned'           => false,
		'definition_version' => 3,
		'assignment_policy'  => 'weighted_random',
		'default_state'      => 'inactive',
		'state'              => 'inactive',
		'default_variant'    => 'control',
		'control_variant'    => 'control',
		'variants'           => array(
			'control'      => 40,
			'challenger-a' => 35,
			'challenger-b' => 25,
		),
		'surfaces'           => array( 'hero', 'footer' ),
	);

	protected static function network_site_keys(): array {
		return array();
	}

	public function set_up(): void {
		parent::set_up();
		$this->become_administrator();
		$definitions = array(
			'copy-test'    => array_diff_key( self::COPY_TEST, array_flip( array( 'registered', 'orphaned', 'state' ) ) ),
			'version-test' => array(
				'key'                => 'version-test',
				'definition_version' => 2,
				'assignment_policy'  => 'weighted_random',
				'default_state'      => 'active',
				'default_variant'    => 'control',
				'control_variant'    => 'control',
				'variants'           => array(
					'control'   => 50,
					'treatment' => 50,
				),
				'surfaces'           => array( 'link-page' ),
			),
		);
		add_filter(
			'extrachill_experiment_definitions',
			static fn() => array_map( static fn( $definition ) => $definition + array( 'eligibility_callback' => '__return_true' ), $definitions ),
			PHP_INT_MAX
		);
		// Code for removed-test is gone, but its lifecycle record stays.
		$this->store_states( array( 'removed-test' => array( 1, 'active' ) ) );
	}

	/** Store lifecycle records, each a definition version and a state. */
	private function store_states( array $records ): void {
		update_site_option(
			EXTRACHILL_EXPERIMENT_LIFECYCLE_OPTION,
			array_map( static fn( $record ) => array_combine( array( 'definition_version', 'state' ), $record ), $records )
		);
	}

	private function run_command( string $method, array $args = array(), array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new ExperimentsCommand() )->$method( $args, $assoc_args ) );
	}

	private function refusal( string $method, array $args = array(), array $assoc_args = array() ): string {
		return $this->command_error( static fn() => ( new ExperimentsCommand() )->$method( $args, $assoc_args ) );
	}

	/** Two people see control and one of them signs up; one gets challenger-b from an older version; nobody gets challenger-a. */
	private function record_experiment(): void {
		$control = wp_generate_uuid4();
		$this->record_experiment_event( 'experiment_assignment', 3, 'control', 'hero', $control, 300 );
		$this->record_experiment_event( 'experiment_exposure', 3, 'control', 'hero', $control, 290 );
		$this->record_event( 'newsletter_signup', array( 'context' => 'footer' ), home_url( '/' ), $this->seconds_ago( 280, $control ) );
		$this->record_experiment_event( 'experiment_assignment', 3, 'control', 'footer', wp_generate_uuid4(), 270 );
		$this->record_experiment_event( 'experiment_assignment', 1, 'challenger-b', 'footer', wp_generate_uuid4(), 260 );
	}

	private function record_experiment_event( string $type, int $version, string $variant, string $surface, string $visitor_id, int $seconds ): void {
		$this->record_event(
			$type,
			array(
				'experiment_key'     => 'copy-test',
				'definition_version' => $version,
				'assignment_policy'  => 'weighted_random',
				'variant'            => $variant,
				'surface'            => $surface,
			),
			'',
			$this->seconds_ago( $seconds, $visitor_id )
		);
	}

	private function seconds_ago( int $seconds, string $visitor_id ): array {
		return array(
			'visitor_id' => $visitor_id,
			'created_at' => gmdate( 'Y-m-d H:i:s', time() - $seconds ),
		);
	}

	/** Tables of the last run, each as values keyed by metric. */
	private function metric_tables(): array {
		return array_map( static fn( $table ) => array_column( $table, 'value', 'metric' ), $this->cli->tables() );
	}

	/** The first printed table that has a metric. */
	private function table_with( string $metric ): array {
		foreach ( $this->metric_tables() as $table ) {
			if ( isset( $table[ $metric ] ) ) {
				return $table;
			}
		}
		$this->fail( "No table has the metric {$metric}." );
	}

	public function test_list_json_preserves_every_definition_and_the_owner_diagnostics(): void {
		$this->extend_ability_result( self::LIST_ABILITY, array( 'items' => array( array( 'future_definition' => self::FUTURE_DEFINITION ) ) ) );

		$this->run_command( 'list_', array(), array( 'format' => 'json' ) );

		$printed = $this->printed_result( self::LIST_ABILITY );
		$this->assertSame( array( null ), $this->ability_inputs( self::LIST_ABILITY ), 'The ability takes no input.' );
		$this->assertSame( self::COPY_TEST + array( 'future_definition' => self::FUTURE_DEFINITION ), $printed['items'][0] );
		$this->assertSame( array( 'copy-test', 'version-test', 'removed-test' ), array_column( $printed['items'], 'key' ) );
		$this->assertSame( 2, $printed['registered_count'] );
		$this->assertSame( 1, $printed['orphan_count'] );
	}

	public function test_list_csv_has_every_field_of_any_definition_and_encodes_nested_values(): void {
		$this->extend_ability_result( self::LIST_ABILITY, array( 'items' => array( 1 => array( 'future_definition' => self::FUTURE_DEFINITION ) ) ) );

		$this->run_command( 'list_', array(), array( 'format' => 'csv' ) );

		$rows = $this->cli->csv();
		$this->assertCount( 3, $rows );
		$this->assertSame( array_merge( array_keys( self::COPY_TEST ), array( 'future_definition' ) ), array_keys( $rows[0] ) );
		$this->assertSame( self::COPY_TEST['variants'], json_decode( $rows[0]['variants'], true ) );
		$this->assertSame( '', $rows[0]['future_definition'] );
		$this->assertSame( self::FUTURE_DEFINITION, json_decode( $rows[1]['future_definition'], true ) );
	}

	public function test_get_json_prints_one_complete_definition_registered_or_orphaned(): void {
		$this->run_command( 'get', array( 'copy-test' ), array( 'format' => 'json' ) );
		$this->assertSame( self::COPY_TEST, $this->cli->json() );

		$this->run_command( 'get', array( 'removed-test' ), array( 'format' => 'json' ) );
		$this->assertSame(
			array(
				'key'                => 'removed-test',
				'registered'         => false,
				'orphaned'           => true,
				'definition_version' => 1,
				'assignment_policy'  => '',
				'default_state'      => 'inactive',
				'state'              => 'active',
				'default_variant'    => '',
				'control_variant'    => '',
				'variants'           => array(),
				'surfaces'           => array(),
			),
			$this->cli->json()
		);
	}

	public function test_get_describes_an_inactive_definition_as_having_no_effect(): void {
		$this->run_command( 'get', array( 'copy-test' ) );

		$this->assertContains( 'Code default state: inactive', $this->cli->output );
		$this->assertContains( 'Effective/live state: inactive', $this->cli->output );
		$this->assertContains( 'Runtime status: no-op; normal consumer behavior remains unchanged', $this->cli->output );
		$this->assertContains( 'Variant weights: control=40, challenger-a=35, challenger-b=25', $this->cli->output );
		$this->assertContains( 'Surfaces: hero, footer', $this->cli->output );
	}

	public function test_get_labels_an_orphan_and_its_active_state_as_having_no_effect(): void {
		$this->run_command( 'get', array( 'removed-test' ) );

		$this->assertContains( 'Registry status: orphaned lifecycle record (not registered; inspection only)', $this->cli->output );
		$this->assertContains( 'Effective/live state: active', $this->cli->output );
		$this->assertContains( 'Runtime status: no-op; normal consumer behavior remains unchanged', $this->cli->output );
	}

	public function test_an_orphan_cannot_change_state_or_be_reported(): void {
		$this->assertStringContainsString( self::ORPHAN_REFUSAL, $this->refusal( 'state', array( 'removed-test', 'active' ) ) );
		$this->assertSame( array(), $this->cli->questions, 'Refused before asking.' );
		$this->assertStringContainsString( self::ORPHAN_REFUSAL, $this->refusal( 'report', array( 'removed-test' ) ) );

		$this->assertSame( array(), $this->ability_inputs( self::TRANSITION_ABILITY ) );
		$this->assertSame( array(), $this->ability_inputs( self::REPORT_ABILITY ) );
	}

	public function test_activation_asks_first_and_prints_the_definition_before_and_after(): void {
		$this->extend_ability_result( self::LIST_ABILITY, array( 'items' => array( array( 'future_definition' => self::FUTURE_DEFINITION ) ) ) );
		$before = self::COPY_TEST + array( 'future_definition' => self::FUTURE_DEFINITION );

		$this->run_command( 'state', array( 'copy-test', 'active' ), array( 'format' => 'json' ) );

		$this->assertSame( array( 'Transition experiment copy-test to active?' ), $this->cli->questions );
		$this->assertSame(
			array(
				array(
					'experiment_key'     => 'copy-test',
					'definition_version' => 3,
					'state'              => 'active',
				),
			),
			$this->ability_inputs( self::TRANSITION_ABILITY )
		);
		$this->assertSame(
			array(
				'before'     => $before,
				'transition' => $this->ability_results( self::TRANSITION_ABILITY )[0],
				'after'      => array_replace( $before, array( 'state' => 'active' ) ),
			),
			$this->cli->json()
		);
		$this->assertTrue( extrachill_experiment_is_active( 'copy-test' ) );
	}

	public function test_yes_skips_the_question(): void {
		$this->run_command( 'state', array( 'copy-test', 'active' ), array( 'yes' => true ) );

		$this->assertSame( array(), $this->cli->questions );
		$this->assertTrue( extrachill_experiment_is_active( 'copy-test' ) );
	}

	public function test_completion_asks_first_and_csv_keeps_the_nested_definitions(): void {
		$this->store_states( array( 'copy-test' => array( 3, 'paused' ) ) );

		$this->run_command( 'state', array( 'copy-test', 'completed' ), array( 'format' => 'csv' ) );

		$this->assertSame( array( 'Transition experiment copy-test to completed?' ), $this->cli->questions );
		$rows = $this->cli->csv();
		$this->assertCount( 1, $rows );
		$this->assertSame( array_replace( self::COPY_TEST, array( 'state' => 'paused' ) ), json_decode( $rows[0]['before'], true ) );
		$this->assertSame( array_replace( self::COPY_TEST, array( 'state' => 'completed' ) ), json_decode( $rows[0]['after'], true ) );
	}

	public function test_report_maps_every_option_and_json_preserves_the_complete_report(): void {
		$this->record_experiment();
		$this->extend_ability_result( self::REPORT_ABILITY, array( 'future_report' => self::FUTURE_REPORT ) );

		$this->run_command(
			'report',
			array( 'copy-test' ),
			array(
				'definition-version'      => '2',
				'control-variant'         => 'control',
				'variants'                => 'control,challenger-a,challenger-b',
				'outcome-event-types'     => 'newsletter_signup,bridge_click',
				'days'                    => '90',
				'attribution-window-days' => '45',
				'session-gap-mins'        => '120',
				'max-events'              => '100000',
				'format'                  => 'json',
			)
		);

		$this->assertSame(
			array(
				array(
					'experiment_key'          => 'copy-test',
					'control_variant'         => 'control',
					'variants'                => array( 'control', 'challenger-a', 'challenger-b' ),
					'definition_version'      => 2,
					'outcome_event_types'     => array( 'newsletter_signup', 'bridge_click' ),
					'days'                    => 90,
					'attribution_window_days' => 45,
					'session_gap_mins'        => 120,
					'max_events'              => 100000,
				),
			),
			$this->ability_inputs( self::REPORT_ABILITY )
		);
		$printed = $this->printed_result( self::REPORT_ABILITY );
		$this->assertNull( $printed['variants'][1]['exposure']['rate'], 'A rate over nobody is not zero.' );
		$this->assertSame( self::FUTURE_REPORT, $printed['future_report'] );
	}

	public function test_report_leaves_defaults_to_analytics_and_csv_preserves_every_field(): void {
		$this->record_experiment();
		$this->extend_ability_result( self::REPORT_ABILITY, array( 'future_report' => self::FUTURE_REPORT ) );

		$this->run_command( 'report', array( 'copy-test' ), array( 'format' => 'csv' ) );

		$this->assertSame(
			array(
				array(
					'experiment_key'  => 'copy-test',
					'control_variant' => 'control',
					'variants'        => array( 'control', 'challenger-a', 'challenger-b' ),
				),
			),
			$this->ability_inputs( self::REPORT_ABILITY )
		);
		$row      = $this->printed_csv_row( self::REPORT_ABILITY );
		$variants = json_decode( $row['variants'], true );
		$this->assertSame( array( 2, 0, 1 ), array_column( array_column( $variants, 'assignment' ), 'people' ) );
		$this->assertNull( $variants[1]['exposure']['rate'] );
		$this->assertSame( self::FUTURE_REPORT, json_decode( $row['future_report'], true ) );
	}

	public function test_report_separates_the_lenses_and_diagnostics_and_declares_no_winner(): void {
		$this->record_experiment();

		$this->run_command( 'report', array( 'copy-test' ), array( 'outcome-event-types' => 'newsletter_signup' ) );

		$output = implode( "\n", $this->cli->output );
		foreach (
			array(
				'Assignment (intent-to-treat):',
				'Exposure (descriptive, exposure-conditioned):',
				'After assignment (intent-to-treat; lift/confidence vs control):',
				'Version/surface/policy diagnostics:',
				'Coverage and insufficient-data diagnostics:',
				'Analytics owner contract and interpretation:',
				'Analytics owner window:',
				'Analytics owner query and bounds:',
				'No winner is declared',
			) as $label
		) {
			$this->assertStringContainsString( $label, $output );
		}
		$this->assertSame( 'unavailable', $this->metric_tables()[5]['rate'] ?? null, 'Nobody was assigned challenger-a, so its exposure rate is unavailable.' );
		$this->assertSame( 'true', $this->table_with( 'mixed_versions_observed' )['mixed_versions_observed'] );
		$this->assertStringContainsString( 'selection-biased', $this->table_with( 'statistics' )['exposure'] );
		$this->assertArrayHasKey( 'attribution_window_days', $this->table_with( 'since' ) );
		$this->assertArrayHasKey( 'max_events', $this->table_with( 'bounded_state' ) );
	}

	public function test_a_report_section_without_data_is_labeled_unavailable(): void {
		$this->record_experiment();
		$this->extend_ability_result( self::REPORT_ABILITY, array( 'window' => null ) );

		$this->run_command( 'report', array( 'copy-test' ) );

		$window = array_search( 'Analytics owner window:', $this->cli->output, true );
		$this->assertSame( '  unavailable / insufficient data', $this->cli->output[ $window + 1 ] );
	}

	public function test_owner_errors_pass_through_unchanged(): void {
		$this->store_states( array( 'copy-test' => array( 3, 'completed' ) ) );
		$this->assertSame( 'Experiment lifecycle transition is invalid.', $this->refusal( 'state', array( 'copy-test', 'active' ), array( 'yes' => true ) ) );

		wp_set_current_user( self::factory()->user->create() );
		$denied = wp_get_ability( self::LIST_ABILITY )->execute();
		$this->assertWPError( $denied );
		$this->assertSame( $denied->get_error_message(), $this->refusal( 'list_' ) );
	}

	public function test_the_command_group_is_registered(): void {
		$this->assertSame( ExperimentsCommand::class, CommandRegistry::map()['extrachill experiments'] ?? null );
	}
}
