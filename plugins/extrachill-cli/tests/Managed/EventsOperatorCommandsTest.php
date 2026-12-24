<?php
/**
 * Events operator commands moved from extrachill-events (#1426), over its real services.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Artists\ClassifyGenreCommand;
use ExtraChill\CLI\Commands\Events\AuditLocationIntegrityCommand;
use ExtraChill\CLI\Commands\Events\ClassifyVenueTierCommand;
use ExtraChill\CLI\Commands\Events\EventSourceRampCommand;
use ExtraChill\CLI\Commands\Events\QualifyStatsCommand;
use ExtraChill\CLI\Commands\Events\ReconcileRootLocationsCommand;
use ExtraChill\CLI\Commands\Events\RepairFestivalTermsCommand;
use ExtraChill\CLI\Commands\Events\RepairFlowLocationsCommand;
use ExtraChill\CLI\Commands\Events\RequalifyFlowCommand;
use ExtraChill\CLI\Commands\Events\RequalifyPendingCommand;
use ExtraChill\CLI\Commands\Events\SyncGenresCommand;
use ExtraChill\CLI\Commands\Events\UnqualifiableFlowsCommand;
use ExtraChill\CLI\OwnerSiteAbility;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class EventsOperatorCommandsTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const COMMANDS = array(
		'extrachill events ramp'                      => EventSourceRampCommand::class,
		'extrachill venues qualify-stats'             => QualifyStatsCommand::class,
		'extrachill venues requalify-pending'         => RequalifyPendingCommand::class,
		'extrachill venues requalify-flow'            => RequalifyFlowCommand::class,
		'extrachill venues unqualifiable-flows'       => UnqualifiableFlowsCommand::class,
		'extrachill events flows repair-locations'    => RepairFlowLocationsCommand::class,
		'extrachill events locations audit-integrity' => AuditLocationIntegrityCommand::class,
		'extrachill events locations reconcile-roots' => ReconcileRootLocationsCommand::class,
		'extrachill events repair-festival-terms'     => RepairFestivalTermsCommand::class,
		'extrachill events sync-genres'               => SyncGenresCommand::class,
		'extrachill venues classify-tier'             => ClassifyVenueTierCommand::class,
		'extrachill artists classify-genre'           => ClassifyGenreCommand::class,
	);

	/** @var string[] URLs requested from venue websites. */
	private array $requested = array();

	/** Run as an administrator while every venue website is down. */
	public function set_up(): void {
		$this->enter_events_site();
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$this->requested = array();
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ): array {
				$this->requested[] = $url;
				return array(
					'headers'  => array(),
					'body'     => '',
					'response' => array(
						'code'    => 503,
						'message' => 'Service Unavailable',
					),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);
	}

	/** Store an active flow that scrapes one venue's calendar. */
	private function create_scraper_flow(): int {
		return $this->create_flow(
			$this->create_pipeline( 'Venue' ),
			array(
				'import' => array(
					'step_type'       => 'event_import',
					'handler_slugs'   => array( 'universal_web_scraper' ),
					'handler_configs' => array( 'universal_web_scraper' => array( 'source_url' => 'https://venue.example/events' ) ),
				),
			)
		);
	}

	private function invoke( string $command, array $args = array(), array $assoc_args = array() ): void {
		$this->run_cli( static fn() => ( new $command() )( $args, $assoc_args ) );
	}

	private function invoke_error( string $command, array $args = array(), array $assoc_args = array() ): string {
		return $this->command_error( static fn() => ( new $command() )( $args, $assoc_args ) );
	}

	public function test_commands_are_registered_with_their_help(): void {
		$map = CommandRegistry::map();
		foreach ( self::COMMANDS as $name => $class ) {
			$this->assertSame( $class, $map[ $name ] ?? null, $name );
			$help = (string) ( new \ReflectionMethod( $class, '__invoke' ) )->getDocComment();
			$this->assertStringContainsString( '@when after_wp_load', $help, $name );
			$this->assertStringContainsString( '## EXAMPLES', $help, $name );
		}
	}

	public function test_commands_require_the_events_site(): void {
		// Arguments these commands check before the site.
		$args       = array( RequalifyFlowCommand::class => array( '42' ) );
		$assoc_args = array(
			EventSourceRampCommand::class => array(
				'source-class'      => 'dice',
				'current-max-items' => '1',
				'phase'             => 'preflight',
				'evidence'          => '-',
				'scope'             => 'flow',
				'scope-id'          => '42',
			),
		);
		$this->assertSame( '--source-class is required.', $this->invoke_error( EventSourceRampCommand::class ) );
		foreach ( self::COMMANDS as $class ) {
			$this->assert_requires_site( 'events', static fn() => ( new $class() )( $args[ $class ] ?? array(), $assoc_args[ $class ] ?? array() ) );
		}
	}

	public function test_a_missing_service_names_the_inactive_owner_plugin(): void {
		$this->assertSame(
			'ExtraChillEvents\Core\MissingService is not available on Events. Ensure its owner plugin is active for ' . ec_get_site_url( 'events' ) . '.',
			$this->command_error( static fn() => OwnerSiteAbility::require_service( 'events', 'Events', 'ExtraChillEvents\Core\MissingService' ) )
		);
	}

	public function test_classify_genre_no_ai_skips_the_ai_pass(): void {
		$help = (string) ( new \ReflectionMethod( ClassifyGenreCommand::class, '__invoke' ) )->getDocComment();
		$this->assertStringContainsString( '[--ai]', $help, 'WP-CLI accepts --no-ai only when --ai is declared.' );
		$this->assertMatchesRegularExpression( '/\[--no-ai\].*?zero AI\s+\*?\s*cost/s', $help );

		$artist_id = $this->create_term( 'artist', 'The Band' );
		$this->invoke(
			ClassifyGenreCommand::class,
			array(),
			array(
				'artist' => (string) $artist_id,
				'ai'     => false, // How WP-CLI passes --no-ai.
			)
		);

		$printed = implode( "\n", $this->cli->output );
		$this->assertStringContainsString( 'artists=1 min-confidence=0.70 min-events=5 batch-size=20 ai=off', $printed );
		$this->assertStringContainsString( 'AI requests: 0', $printed );
	}

	public function test_unqualifiable_flows_needs_confirmation_to_repair(): void {
		$this->assertSame(
			'--apply-repair requires --yes and cannot be combined with --dry-run.',
			$this->invoke_error( UnqualifiableFlowsCommand::class, array(), array( 'apply-repair' => true ) )
		);
		$this->assertSame( array(), $this->cli->output, 'Options are checked before any flow is read.' );
	}

	public function test_unqualifiable_flows_audits_after_fourteen_empty_runs(): void {
		global $wpdb;
		$this->invoke( UnqualifiableFlowsCommand::class );
		$this->assertSame( array( 'No universal_web_scraper flows found.' ), $this->cli->output );

		$flow_id = $this->create_scraper_flow();
		$add_run = fn() => $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A past run.
			$wpdb->prefix . 'datamachine_jobs',
			array(
				'flow_id' => (string) $flow_id,
				'status'  => 'completed_no_items',
			)
		);
		for ( $run = 1; $run <= 13; $run++ ) {
			$this->assertSame( 1, $add_run() );
		}
		$this->invoke( UnqualifiableFlowsCommand::class );
		$this->assertSame( array( 'No zero-yield flows meet the audit criteria.' ), $this->cli->output );

		$this->assertSame( 1, $add_run() );
		$this->invoke( UnqualifiableFlowsCommand::class, array(), array( 'dry-run' => true ) );
		$this->assertSame( 'Auditing 1 zero-yield flow(s) (dry run).', $this->cli->output[0] );
	}

	public function test_requalify_flow_needs_an_existing_flow(): void {
		$this->assertSame( 'Provide a flow id or "all". Example: wp extrachill venues requalify-flow 42', $this->invoke_error( RequalifyFlowCommand::class ) );
		$this->assertSame( 'Flow 42 not found or has no universal_web_scraper step.', $this->invoke_error( RequalifyFlowCommand::class, array( '42' ) ) );
	}

	public function test_requalify_flow_dry_run_contacts_no_venue(): void {
		$flow_id = $this->create_scraper_flow();
		$this->invoke( RequalifyFlowCommand::class, array( 'all' ), array( 'dry-run' => true ) );

		$this->assertSame( 'Re-qualifying 1 flow(s) (dry run).', $this->cli->output[0] );
		$this->assertSame(
			array(
				array(
					array(
						'flow_id'     => (string) $flow_id,
						'flow_name'   => 'Flow',
						'new_verdict' => '',
						'event_count' => '0',
						'action'      => 'would_requalify',
					),
				),
			),
			$this->cli->tables()
		);
		$this->assertSame( array(), $this->requested );
	}

	public function test_requalify_flow_recommends_pausing_a_dead_source(): void {
		$flow_id = $this->create_scraper_flow();
		$this->invoke( RequalifyFlowCommand::class, array( 'all' ) );

		$this->assertNotEmpty( $this->requested );
		$this->assertSame( 'Re-qualifying 1 flow(s).', $this->cli->output[0] );
		$row = $this->cli->tables()[0][0];
		$this->assertSame( array( 'flow_id', 'flow_name', 'new_verdict', 'event_count', 'action' ), array_keys( $row ) );
		$this->assertSame( 'recommend_pause', $row['action'] );
		$this->assertSame( 'Warning: 1 flow(s) recommend pausing. Re-run with --auto-pause to apply.', end( $this->cli->output ) );
		$this->assertSame( 'daily', ( new \DataMachine\Core\Database\Flows\Flows() )->get_flow( $flow_id )['scheduling_config']['interval'], 'Without --auto-pause the flow stays active.' );
	}

	public function test_reconcile_roots_reports_duplicates_without_changing_them(): void {
		$this->create_city( 'Charleston' );
		$duplicate_id = $this->create_term( 'location', 'Charleston, South Carolina' );
		$this->invoke( ReconcileRootLocationsCommand::class );

		$rows = $this->cli->tables()[0];
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $duplicate_id, $rows[0]['candidate_id'] );
		$this->assertSame( 'would_reconcile', $rows[0]['status'] );
		$this->assertStringStartsWith( 'Dry run:', end( $this->cli->output ) );
		$this->assertInstanceOf( \WP_Term::class, get_term( $duplicate_id, 'location' ) );
	}

	public function test_reconcile_roots_apply_needs_an_administrator(): void {
		$this->create_city( 'Charleston' );
		$duplicate_id = $this->create_term( 'location', 'Charleston, South Carolina' );
		// Owned by extrachill-seo, which this sandbox does not run.
		foreach ( array( 'list-redirects', 'add-redirect', 'delete-redirect' ) as $name ) {
			$this->replace_ability(
				'extrachill-seo/' . $name,
				static fn() => array(),
				array( 'permission_callback' => static fn() => current_user_can( 'manage_options' ) )
			);
		}
		wp_set_current_user( $this->create_user( 'editor' ) );

		$this->assertStringStartsWith(
			'Apply requires an authorized WordPress administrator context',
			$this->invoke_error( ReconcileRootLocationsCommand::class, array(), array( 'apply' => true ) )
		);
		$this->assertSame( array(), $this->cli->output, 'No candidate is reported.' );
		$this->assertInstanceOf( \WP_Term::class, get_term( $duplicate_id, 'location' ) );
	}

	/** Create an undated or dated event tagged "Jazz" at a venue. */
	private function create_jazz_event( string $title, string $venue, string $start = '' ): int {
		$terms = array();
		foreach ( array(
			'venue'    => $venue,
			'festival' => 'Jazz',
		) as $taxonomy => $name ) {
			$existing           = get_term_by( 'name', $name, $taxonomy );
			$terms[ $taxonomy ] = $existing ? $existing->term_id : $this->create_term( $taxonomy, $name );
		}
		return $this->create_event(
			array(
				'post_title'  => $title,
				'post_status' => 'draft', // Publishing at a venue needs the booking tables.
			),
			$start,
			$terms
		);
	}

	public function test_repair_festival_terms_lists_then_removes_then_restores(): void {
		$derived  = $this->create_jazz_event( 'Cedar Foxes', 'Jazz at Cedar Hall', '+3 days' );
		$unclear  = $this->create_jazz_event( 'Late Jazz Jam', 'The Royal American' );
		$festival = (string) get_term_by( 'name', 'Jazz', 'festival' )->term_id;
		wp_set_object_terms( $derived, 'Cedar Foxes', 'artist' );

		$this->invoke( RepairFestivalTermsCommand::class );
		$rows = array_column( $this->cli->tables()[0], null, 'event_id' );
		$this->assertSame(
			array(
				'event_id'    => (string) $derived,
				'date'        => substr( $this->event_start( '+3 days' ), 0, 10 ),
				'title'       => 'Cedar Foxes',
				'festival_id' => $festival,
				'festival'    => 'Jazz',
				'venue'       => 'Jazz at Cedar Hall',
				'reason'      => 'venue_prefix',
				'action'      => 'remove',
				'artists'     => 'Cedar Foxes',
			),
			$rows[ $derived ]
		);
		$this->assertSame( array( 'title_word', 'review' ), array( $rows[ $unclear ]['reason'], $rows[ $unclear ]['action'] ) );
		$this->assertSame( 'Success: Dry run: 1 removable, 1 for review. Pass --apply to remove.', end( $this->cli->output ) );
		$this->assertTrue( has_term( 'Jazz', 'festival', $derived ) );

		$this->invoke( RepairFestivalTermsCommand::class, array(), array( 'apply' => true ) );
		$this->assertSame( 'Success: Removed 1 festival term(s); 1 event(s) left for review.', end( $this->cli->output ) );
		$this->assertFalse( has_term( 'Jazz', 'festival', $derived ) );
		$this->assertTrue( has_term( 'Jazz', 'festival', $unclear ) );

		$this->invoke(
			RepairFestivalTermsCommand::class,
			array(),
			array(
				'events'  => "$derived,$unclear",
				'restore' => true,
			)
		);
		$this->assertSame(
			array(
				array(
					array(
						'event_id' => (string) $derived,
						'result'   => 'restored',
					),
					array(
						'event_id' => (string) $unclear,
						'result'   => 'no_record',
					),
				),
			),
			$this->cli->tables()
		);
		$this->assertCount( 1, $this->cli->output, 'A restore prints no summary.' );
		$this->assertTrue( has_term( 'Jazz', 'festival', $derived ) );
	}

	public function test_repair_festival_terms_json_holds_only_the_filtered_rows(): void {
		$first = $this->create_jazz_event( 'Cedar Foxes', 'Jazz at Cedar Hall' );
		$this->create_jazz_event( 'Maple Foxes', 'Jazz at Cedar Hall' );
		$festival = get_term_by( 'name', 'Jazz', 'festival' )->term_id;

		$this->invoke(
			RepairFestivalTermsCommand::class,
			array(),
			array(
				'festival' => (string) $festival,
				'events'   => (string) $first,
				'format'   => 'json',
			)
		);
		$this->assertSame(
			array(
				array(
					'event_id'    => $first,
					'date'        => '',
					'title'       => 'Cedar Foxes',
					'festival_id' => $festival,
					'festival'    => 'Jazz',
					'venue'       => 'Jazz at Cedar Hall',
					'reason'      => 'venue_prefix',
					'action'      => 'remove',
					'artists'     => '',
				),
			),
			$this->cli->json()
		);
	}

	public function test_repair_festival_terms_refuses_mistyped_filters_and_other_users(): void {
		$event_id = $this->create_jazz_event( 'Cedar Foxes', 'Jazz at Cedar Hall' );
		$apply    = array( 'apply' => true );
		foreach ( array( array( 'festival' => 'jazz' ), array( 'festival' => '' ), array( 'events' => 'cedar,foxes' ), array( 'events' => '' ) ) as $filter ) {
			$this->assertSame( '--festival needs a term ID and --events needs event IDs.', $this->invoke_error( RepairFestivalTermsCommand::class, array(), $filter + $apply ) );
		}
		$restore = array( 'restore' => true );
		foreach ( array( $restore, $restore + $apply + array( 'events' => (string) $event_id ) ) as $options ) {
			$this->assertSame( '--restore needs --events and cannot be used with --apply.', $this->invoke_error( RepairFestivalTermsCommand::class, array(), $options ) );
		}

		wp_set_current_user( $this->create_user( 'editor' ) );
		$this->assertStringContainsString( 'permission', $this->invoke_error( RepairFestivalTermsCommand::class, array(), $apply ) );
		$this->assertSame( array(), $this->cli->output );
		$this->assertTrue( has_term( 'Jazz', 'festival', $event_id ) );
	}

	public function test_repair_festival_terms_names_the_events_that_failed(): void {
		$event_id = $this->create_jazz_event( 'Cedar Foxes', 'Jazz at Cedar Hall' );
		add_filter( 'update_post_metadata', static fn( $check, $id, $key ) => '_datamachine_event_festival_repair' === $key ? false : $check, 10, 3 );
		$this->assertSame(
			"Removed 0 festival term(s); failed for event(s): $event_id",
			$this->invoke_error( RepairFestivalTermsCommand::class, array(), array( 'apply' => true ) )
		);
		$this->assertCount( 1, $this->cli->tables(), 'The rows are still listed.' );
		$this->assertTrue( has_term( 'Jazz', 'festival', $event_id ) );

		$this->replace_ability(
			RepairFestivalTermsCommand::ABILITY,
			static fn( $input ) => array(
				'restored' => array(
					array(
						'event_id' => $input['event_ids'][0],
						'result'   => 'failed',
					),
				),
			)
		);
		$this->assertSame(
			"Restore failed for event(s): $event_id",
			$this->invoke_error(
				RepairFestivalTermsCommand::class,
				array(),
				array(
					'restore' => true,
					'events'  => (string) $event_id,
				)
			)
		);
	}
}
