<?php
/** Flyer-only venues connect to Instagram during venue expansion. */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Abilities\VenueExpansionAbilities;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Core\VenueExpansionRunner;
use ExtraChillEvents\Core\VenueInstagramConnector;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/fixtures/instagram-handle.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/VenueExpansionRunner.php';
require_once dirname( __DIR__, 3 ) . '/inc/Abilities/VenueExpansionAbilities.php';

class VenueExpansionInstagramTest extends TestCase {
	private const FOOTER = '<html><body><footer><a href="https://www.instagram.com/SeaWorldOrlando/?hl=en">IG</a></footer></body></html>';

	/** @var array<int, array{0:string, 1:mixed}> Ordered external calls. */
	private array $calls = array();

	/** @var array<int, string> Handles saved on venue terms. */
	private array $stored = array();

	private string $html = self::FOOTER;

	/** @var mixed */
	private $readable = array( 'success' => true );

	/** @var mixed */
	private $submission = array(
		'success'       => true,
		'auto_approved' => true,
		'flow_id'       => 1339,
		'venue_term_id' => 88,
	);

	/** @var array<string, array> */
	private array $flows = array();

	private float $now = 1000.0;

	private float $qualify_seconds = 1.0;

	private ?array $latest_verdict = null;

	public function test_website_handle_is_saved_submitted_and_reported(): void {
		$report = $this->expand();

		$this->assertSame(
			array(
				array( 'fetch', 'https://seaworld.test' ),
				array( 'preflight', 'seaworldorlando' ),
				array( 'term', 'SeaWorld Orlando' ),
				array( 'update', array( 'venue' => '88', 'instagram' => 'seaworldorlando' ) ),
				array( 'submit', array( 'url' => 'https://www.instagram.com/seaworldorlando/', 'pipeline_id' => 9 ) ),
			),
			$this->calls
		);
		$row = $report['venues'][0];
		$this->assertSame( 'added_instagram', $row['status'] );
		$this->assertSame( QualifyVerdict::QUALIFIED_FOR_FLYER, $row['verdict'] );
		$this->assertSame( 'seaworldorlando', $row['instagram'] );
		$this->assertSame( 1339, $row['flow_id'] );
		$this->assertSame( 88, $row['venue_term_id'] );
		$this->assertSame( 1, $report['counts']['added_instagram'] );
		$this->assertSame( 0, $report['counts']['added'] );
		$this->assertSame( 0, $report['counts']['rejected'] );

		$city = VenueExpansionAbilities::aggregateReports( array( $report ), 1 );
		$this->assertSame( 1, $city['counts']['added_instagram'] );
		$this->assertSame(
			array( array( 'name' => 'SeaWorld Orlando', 'instagram' => 'seaworldorlando', 'flow_id' => 1339 ) ),
			$city['cities'][0]['instagram_venues']
		);
	}

	public function test_stored_handle_wins_without_fetching_or_rewriting(): void {
		$this->stored[55] = 'stored.handle';
		$report           = $this->expand( array( 'is_known' => true, 'known_term_id' => 55 ) );

		$this->assertSame(
			array(
				array( 'preflight', 'stored.handle' ),
				array( 'submit', array( 'url' => 'https://www.instagram.com/stored.handle/', 'pipeline_id' => 9 ) ),
			),
			$this->calls
		);
		$this->assertSame( 'added_instagram', $report['venues'][0]['status'] );
	}

	public function test_matched_term_keeps_its_own_handle(): void {
		$this->stored[88] = 'curated';
		$this->expand();

		$this->assertNotContains( 'update', array_column( $this->calls, 0 ) );
		$this->assertSame( array( 'submit', array( 'url' => 'https://www.instagram.com/curated/', 'pipeline_id' => 9 ) ), end( $this->calls ) );
	}

	public function test_places_handle_is_the_last_resort(): void {
		$this->html = '<p>No links</p>';
		$report     = $this->expand( array( 'instagram' => '@PlacesHandle' ) );

		$this->assertSame( 'placeshandle', $report['venues'][0]['instagram'] );
		$this->assertSame( 'added_instagram', $report['venues'][0]['status'] );
	}

	public function test_no_handle_keeps_the_rejection_with_its_reason(): void {
		$this->html = '<p>No links</p>';
		$report     = $this->expand();

		$this->assertSame( array( 'fetch' ), array_column( $this->calls, 0 ) );
		$this->assertRejected( $report, 'flyer_no_instagram' );
	}

	public function test_unreadable_account_writes_nothing(): void {
		$this->readable = new \WP_Error( 'instagram_account_unavailable', 'Private.' );
		$report         = $this->expand();

		$this->assertSame( array( 'fetch', 'preflight' ), array_column( $this->calls, 0 ) );
		$this->assertRejected( $report, 'instagram_unreadable' );
		$this->assertSame( 'instagram_account_unavailable', $report['venues'][0]['instagram_detail'] );
	}

	public function test_submission_waiting_for_review_is_rejected_with_its_reason(): void {
		$this->submission = array( 'success' => true, 'status' => 'pending_review', 'auto_approve_error' => 'venue_city_unknown' );
		$report           = $this->expand();

		$this->assertRejected( $report, 'instagram_pending_review' );
		$this->assertSame( 'venue_city_unknown', $report['venues'][0]['instagram_detail'] );
	}

	public function test_failed_submission_does_not_fail_the_city(): void {
		$this->submission = new \WP_Error( 'login_required', 'Log in.' );
		$report           = $this->expand();

		$this->assertSame( 'completed', $report['status'] );
		$this->assertRejected( $report, 'instagram_submission_failed' );
	}

	public function test_already_tracked_account_counts_as_covered(): void {
		$this->submission = new \WP_Error( 'url_already_tracked', 'Tracked.', array( 'existing_status' => 'approved' ) );
		$report           = $this->expand();

		$this->assertSame( 'skipped_existing_flow', $report['venues'][0]['status'] );
		$this->assertSame( 'url_already_tracked', $report['venues'][0]['current_reason'] );
		$this->assertSame( 1, $report['counts']['skipped'] );
		$this->assertSame( 0, $report['counts']['rejected'] );
		$this->assertSame( 0, $report['counts']['added_instagram'] );
		$this->assertSame( array(), $report['rejection_reasons'] );
	}

	public function test_tracked_account_waiting_for_review_is_reported_as_pending(): void {
		$this->submission = new \WP_Error( 'url_already_tracked', 'Tracked.', array( 'existing_status' => 'pending_review' ) );
		$report           = $this->expand();

		$this->assertRejected( $report, 'instagram_pending_review' );
		$this->assertSame( 'url_already_tracked', $report['venues'][0]['instagram_detail'] );
		$this->assertSame( 0, $report['counts']['skipped'] );
	}

	public function test_existing_instagram_flow_is_covered_before_any_api_call(): void {
		$this->flows['https://www.instagram.com/seaworldorlando/'] = array( 'flow_id' => 1339 );
		$report = $this->expand();

		$this->assertSame( array( 'fetch' ), array_column( $this->calls, 0 ) );
		$this->assertSame( 1339, $report['venues'][0]['flow_id'] );
		$this->assertSame( 1, $report['counts']['skipped'] );
	}

	public function test_spent_run_budget_defers_the_connection_to_a_continuation(): void {
		$this->qualify_seconds = 30.0;
		$partial               = $this->expand( array(), array( 'time_budget_seconds' => 20 ) );

		$this->assertSame( 'partial', $partial['status'] );
		$this->assertSame( 0, $partial['resume']['next_index'] );
		$this->assertSame( array(), $this->calls );

		$this->latest_verdict = array(
			'verdict'           => QualifyVerdict::QUALIFIED_FOR_FLYER,
			'qualified_at'      => gmdate( 'Y-m-d H:i:s' ),
			'qualifier_version' => defined( 'EXTRACHILL_EVENTS_VERSION' ) ? (string) EXTRACHILL_EVENTS_VERSION : '',
		);
		$report               = $this->expand( array(), array( 'time_budget_seconds' => 20, 'resume' => $partial['resume'] ) );

		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( 'added_instagram', $report['venues'][0]['status'] );
		$this->assertSame( 1, $report['rate']['qualification_used'] );
	}

	/** @dataProvider websites */
	public function test_website_handle_selection( string $html, string $expected ): void {
		$this->assertSame( $expected, VenueInstagramConnector::handleFromHtml( $html, 'The Blue Room', 'https://www.blueroomatx.com/' ) );
	}

	public function websites(): array {
		$link = static fn( string $path ): string => '<a href="https://instagram.com/' . $path . '">x</a>';
		return array(
			'social block'               => array( '<div class="social-links">' . $link( 'tbr_austin' ) . '</div>', 'tbr_austin' ),
			'performer links ignored'    => array( '<main>' . $link( 'someband' ) . '</main><footer>' . $link( 'tbr_austin' ) . '</footer>', 'tbr_austin' ),
			'lone performer in body'     => array( '<main>' . $link( 'someband' ) . '</main>', '' ),
			'body link resembling venue' => array( '<main>' . $link( 'someband' ) . $link( 'theblueroom.atx' ) . '</main>', 'theblueroom.atx' ),
			'venue group footer'         => array( '<footer>' . $link( 'redroom' ) . $link( 'theblueroom' ) . '</footer>', 'theblueroom' ),
			'ambiguous footer'           => array( '<footer>' . $link( 'one' ) . $link( 'two' ) . '</footer>', '' ),
			'posts and reels'            => array( '<footer>' . $link( 'p/ABC123/' ) . $link( 'reel/XYZ' ) . $link( 'explore' ) . '</footer>', '' ),
			'empty page'                 => array( '', '' ),
		);
	}

	private function assertRejected( array $report, string $reason ): void {
		$this->assertSame( 'rejected', $report['venues'][0]['status'] );
		$this->assertSame( $reason, $report['venues'][0]['rejection_reason'] );
		$this->assertSame( QualifyVerdict::QUALIFIED_FOR_FLYER, $report['venues'][0]['verdict'] );
		$this->assertSame( 0, $report['venues'][0]['flow_id'] );
		$this->assertSame( array( $reason => 1 ), $report['rejection_reasons'] );
		$this->assertSame( 1, $report['counts']['rejected'] );
		$this->assertSame( 0, $report['counts']['added_instagram'] );
	}

	/** Expand a one-venue city whose website qualifies for flyers only. */
	private function expand( array $venue = array(), array $params = array() ): array {
		$log       = function ( string $name, $input, $result ) {
			$this->calls[] = array( $name, $input );
			return $result;
		};
		$venue    += array( 'name' => 'SeaWorld Orlando', 'website' => 'https://seaworld.test', 'city' => 'Orlando', 'state' => 'FL' );
		$callbacks = array(
			'extrachill/add-city'                   => static fn() => array( 'pipeline_id' => 9 ),
			'extrachill/discover-venues'            => static fn() => array( 'venues' => array( $venue ) ),
			'extrachill/qualify-venue'              => function () {
				$this->now += $this->qualify_seconds;
				return array( 'verdict' => QualifyVerdict::QUALIFIED_FOR_FLYER );
			},
			'extrachill/add-venue'                  => fn( array $input ) => $log( 'add', $input, array( 'flow_id' => 1 ) ),
			'data-machine-events/update-venue'      => fn( array $input ) => $log( 'update', $input, array( 'term_id' => 88 ) ),
			'extrachill-events/submit-event-source' => fn( array $input ) => $log( 'submit', $input, $this->submission ),
		);
		$resolver  = static function ( string $name ) use ( $callbacks ) {
			return new class( $callbacks[ $name ] ) {
				/** @var callable */
				private $callback;

				public function __construct( callable $callback ) {
					$this->callback = $callback;
				}

				public function execute( array $input ) {
					return ( $this->callback )( $input );
				}
			};
		};
		$connector = new VenueInstagramConnector(
			$resolver,
			fn( int $term_id ): string => $this->stored[ $term_id ] ?? '',
			fn( string $url ): string => $log( 'fetch', $url, $this->html ),
			fn( string $handle ) => $log( 'preflight', $handle, $this->readable ),
			fn( string $name ): int => $log( 'term', $name, 88 )
		);

		return ( new VenueExpansionRunner(
			$resolver,
			fn() => $this->latest_verdict,
			fn( string $url ) => $this->flows[ $url ] ?? null,
			static fn() => array( 'updated_fields' => array() ),
			fn(): float => $this->now,
			$connector
		) )->runCity( array( 'city' => 'Orlando, FL' ) + $params );
	}
}
