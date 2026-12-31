<?php
/** Flyer-only venues connect to Instagram during venue expansion. */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Abilities\VenueExpansionAbilities;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Core\VenueExpansionRunner;
use ExtraChillEvents\Core\VenueInstagramConnector;
use ExtraChillEvents\Core\VenueNameIdentity;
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

	private string $term_name = 'SeaWorld Orlando';

	private array $enrichment_calls = array();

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

	private float $preflight_seconds = 0.0;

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
		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( array(), $report['instagram_waiting'] );
		$this->assertArrayNotHasKey( 'resume', $report );
	}

	public function test_rate_limited_venue_connects_after_cooldown_without_requalification(): void {
		$this->readable = new \WP_Error( 'instagram_rate_limit', 'Retry later.' );
		$partial        = $this->expand( array(), array( 'qualification_budget' => 1 ) );

		$this->assertSame( 'partial', $partial['status'] );
		$this->assertSame( 1, $partial['remaining_venues'] );
		$this->assertSame( 0, $partial['counts']['rejected'] );
		$this->assertSame( 3701, $partial['continuation_scheduled_at'] );
		$this->assertSame(
			array(
				'name'               => 'SeaWorld Orlando',
				'url'                => 'https://seaworld.test',
				'instagram'          => 'seaworldorlando',
				'reason'             => 'instagram_rate_limited',
				'instagram_detail'   => 'instagram_rate_limit',
				'instagram_attempts' => 1,
				'retry_at'           => 3701,
			),
			$partial['instagram_waiting'][0]
		);
		$this->assertSame( array( 'fetch', 'preflight' ), array_column( $this->calls, 0 ) );

		$this->calls    = array();
		$this->readable = array( 'success' => true );
		$this->now      = 3700.0;
		$params         = array( 'resume' => $partial['resume'], 'qualification_budget' => 1 );
		$early          = $this->expand( array(), $params );
		$this->assertSame( $partial['instagram_waiting'], $early['instagram_waiting'] );
		$this->assertSame( array(), $this->calls );

		$this->now = 3701.0;
		$report    = $this->expand( array(), $params );
		$this->assertSame( array( 'preflight', 'term', 'update', 'submit' ), array_column( $this->calls, 0 ) );
		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( array(), $report['instagram_waiting'] );
		$this->assertSame( 1, $report['rate']['qualification_used'] );
		$this->assertSame( 1, $report['counts']['added_instagram'] );
		$this->assertCount( 1, $report['venues'] );
		$this->assertSame( 2, $report['venues'][0]['instagram_attempts'] );
	}

	public function test_deferred_venue_survives_an_immediate_time_budget_continuation(): void {
		$this->readable          = new \WP_Error( 'instagram_rate_limit', 'Retry later.' );
		$this->preflight_seconds = 20.0;
		$params                  = array( 'time_budget_seconds' => 20, 'qualification_budget' => 2 );
		$other_venues            = array( array( 'name' => 'SeaWorld Annex', 'website' => 'https://second.test' ) );
		$first = $this->expand( array(), $params, $other_venues );
		$this->assertTrue( $first['time_budget']['exhausted'] );
		$this->assertArrayNotHasKey( 'continuation_scheduled_at', $first );
		$this->assertSame( 2, $first['remaining_venues'] );
		$this->assertCount( 1, $first['instagram_waiting'] );

		$this->readable          = array( 'success' => true );
		$this->preflight_seconds = 0.0;
		$next                    = $this->expand( array(), $params + array( 'resume' => $first['resume'] ) );
		$this->assertSame( $first['instagram_waiting'], $next['instagram_waiting'] );
		$this->assertFalse( $next['time_budget']['exhausted'] );
		$this->assertSame( 1, $next['counts']['added_instagram'] );
		$this->assertSame( 'SeaWorld Annex', $next['venues'][0]['name'] );
		$this->assertSame( 1, $next['remaining_venues'] );
	}

	public function test_persistent_rate_limit_stops_after_three_attempts(): void {
		$this->readable = new \WP_Error( 'instagram_rate_limit', 'Retry later.' );
		$report         = $this->expand();
		$this->now      = (float) $report['continuation_scheduled_at'];
		$report         = $this->expand( array(), array( 'resume' => $report['resume'] ) );
		$this->assertSame( 2, $report['instagram_waiting'][0]['instagram_attempts'] );
		$this->assertSame( 9101, $report['continuation_scheduled_at'] );

		$this->now = (float) $report['continuation_scheduled_at'];
		$report    = $this->expand( array(), array( 'resume' => $report['resume'] ) );
		$this->assertSame( array( 'fetch', 'preflight', 'preflight', 'preflight' ), array_column( $this->calls, 0 ) );
		$this->assertSame( 'completed', $report['status'] );
		$this->assertSame( array(), $report['instagram_waiting'] );
		$this->assertArrayNotHasKey( 'resume', $report );
		$this->assertSame( 3, $report['venues'][0]['instagram_attempts'] );
		$this->assertRejected( $report, 'instagram_rate_limited' );
	}

	public function test_rate_limit_during_submission_is_also_retried(): void {
		$success          = $this->submission;
		$this->submission = new \WP_Error( 'instagram_rate_limit', 'Retry later.' );
		$partial          = $this->expand();
		$this->assertSame( 'instagram_rate_limited', $partial['instagram_waiting'][0]['reason'] );

		$this->calls      = array();
		$this->stored[88] = 'seaworldorlando';
		$this->submission = $success;
		$this->now        = (float) $partial['continuation_scheduled_at'];
		$report           = $this->expand( array(), array( 'resume' => $partial['resume'] ) );
		$this->assertSame( array( 'preflight', 'submit' ), array_column( $this->calls, 0 ) );
		$this->assertSame( 1, $report['counts']['added_instagram'] );
	}

	public function test_handle_saved_by_a_curator_during_the_cooldown_wins(): void {
		$success          = $this->submission;
		$this->submission = new \WP_Error( 'instagram_rate_limit', 'Retry later.' );
		$partial          = $this->expand();

		$this->calls      = array();
		$this->stored[88] = 'curatorpick';
		$this->submission = $success;
		$this->now        = (float) $partial['continuation_scheduled_at'];
		$report           = $this->expand( array(), array( 'resume' => $partial['resume'] ) );
		$this->assertSame( array( 'preflight', 'submit' ), array_column( $this->calls, 0 ) );
		$this->assertSame( 'curatorpick', $report['venues'][0]['instagram'] );
	}

	public function test_waiting_venue_survives_a_time_stop_after_qualification(): void {
		$this->readable        = new \WP_Error( 'instagram_rate_limit', 'Retry later.' );
		$this->qualify_seconds = 12.0;
		$report                = $this->expand(
			array(),
			array( 'time_budget_seconds' => 20, 'qualification_budget' => 2 ),
			array( array( 'name' => 'Second Room', 'website' => 'https://second.test' ) )
		);
		$this->assertSame( 'partial', $report['status'] );
		$this->assertTrue( $report['time_budget']['exhausted'] );
		$this->assertSame( 2, $report['remaining_venues'] );
		$this->assertCount( 1, $report['resume']['instagram_pending'] );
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

	/** @dataProvider parentAccounts */
	public function test_parent_account_is_reported_without_writes( string $name, string $handle, string $city, string $state, int $term_id = 0, string $term_name = '' ): void {
		$this->html      = '<footer><a href="https://instagram.com/' . $handle . '/">Instagram</a></footer>';
		$this->term_name = $term_name;
		$report          = $this->expand(
			array(
				'name'          => $name,
				'website'       => 'https://' . $handle . '.test/venue',
				'city'          => $city,
				'state'         => $state,
				'is_known'      => $term_id > 0,
				'known_term_id' => $term_id,
			)
		);

		$this->assertRejected( $report, 'instagram_parent_account' );
		$this->assertSame( $handle, $report['venues'][0]['instagram'] );
		$this->assertSame( array( 'fetch' ), array_column( $this->calls, 0 ) );
		$this->assertSame( array(), $this->enrichment_calls );
	}

	public function parentAccounts(): array {
		return array(
			'Cargo uses the term name, not the Places name' => array( 'Cargo : Whitney Peak Hotel', 'whitneypeakhotel', 'Reno', 'NV', 29304, 'Cargo Concert Hall' ),
			'Nightingale'                                   => array( 'Nightingale Concert Hall', 'nevadaschoolofmusic', 'Reno', 'NV' ),
			'Willow Island'                                 => array( 'Willow Island', 'alliantenergycenter', 'Madison', 'WI' ),
			'Convention Hall'                               => array( 'Asbury Park Convention Hall', 'theasburyparkboardwalk', 'Asbury Park', 'NJ' ),
			'short substring'                               => array( 'The Vic', 'victoriaevents', 'Chicago', 'IL' ),
			'generic prefix with unrelated suffix'          => array( 'The Vic', 'thevicgroup', 'Chicago', 'IL' ),
			'location alone'                                => array( 'The Tulsa Theater', 'tulsaok', 'Tulsa', 'OK' ),
		);
	}

	/** @dataProvider knownVenueNames */
	public function test_known_venue_name_agreement( string $candidate, string $term, string $city, string $state, bool $agrees ): void {
		$location = array( 'city' => $city, 'state' => $state );
		$this->assertSame( $agrees, VenueNameIdentity::namesAgree( $candidate, $term, $location ) );
	}

	public function knownVenueNames(): array {
		return array(
			'generic words with city suffix' => array( 'CLUB SPACE', 'Club Space Miami', 'Miami', 'FL', true ),
			'short word with city suffix'    => array( 'Fox Theater', 'Fox Theater - Oakland', 'Oakland', 'CA', true ),
			'article and city in name'       => array( 'The Tulsa Theater', 'Tulsa Theater', 'Tulsa', 'OK', true ),
			'DC9'                            => array( 'DC9 Nightclub', 'DC9', 'Washington', 'DC', true ),
			'Vic'                            => array( 'Vic Theatre', 'The Vic', 'Chicago', 'IL', true ),
			'number with colon'              => array( '9:30 Club', '930 Club', 'Washington', 'DC', true ),
			'Asbury Park'                    => array( 'Asbury Park Convention Hall', 'North Beach of Asbury Park - Bradley Park', 'Asbury Park', 'NJ', false ),
			'Judson'                         => array( "Judson's Live", 'Dr Phillips Center for the Performing Arts', 'Orlando', 'FL', false ),
			'Underground'                    => array( 'The Underground', 'The Fillmore Charlotte', 'Charlotte', 'NC', false ),
			'Insideout'                      => array( 'Insideout', 'El Rey - NM', 'Albuquerque', 'NM', false ),
			'Oasis'                          => array( 'Oasis Wynwood', 'Bronco', 'Miami', 'FL', false ),
			'Cowboy Up'                      => array( 'Cowboy Up', 'The Foundry at Judson Mill', 'Greenville', 'SC', false ),
			'no name left'                   => array( 'The Tulsa', 'Tulsa', 'Tulsa', 'OK', false ),
			'not a whole word'               => array( 'The Vic', 'Victoria Theatre', 'Chicago', 'IL', false ),
		);
	}

	public function test_shared_address_does_not_authorize_enrichment_or_connection(): void {
		$this->term_name     = 'North Beach of Asbury Park - Bradley Park';
		$this->stored[81229] = 'theasburyparkboardwalk';
		$report              = $this->expand(
			array(
				'name'          => 'Asbury Park Convention Hall',
				'website'       => 'https://theasburyparkboardwalk.test/convention-hall',
				'address'       => '1300 Ocean Ave',
				'city'          => 'Asbury Park',
				'state'         => 'NJ',
				'is_known'      => true,
				'known_term_id' => 81229,
			)
		);

		$this->assertSame( 'known_venue_name_conflict', $report['venues'][0]['rejection_reason'] );
		$this->assertSame( array( 'known_venue_name_conflict' => 1 ), $report['rejection_reasons'] );
		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), $this->enrichment_calls );
	}

	/** @dataProvider venueAccounts */
	public function test_distinctive_name_handle_connects( string $name, string $handle, string $city = '', string $state = '' ): void {
		$this->html = '<header><a href="https://instagram.com/' . $handle . '/">Instagram</a></header>';
		$report     = $this->expand(
			array(
				'name'  => $name,
				'city'  => $city,
				'state' => $state,
			)
		);

		$this->assertSame( 'added_instagram', $report['venues'][0]['status'] );
		$this->assertSame( $handle, $report['venues'][0]['instagram'] );
	}

	public function venueAccounts(): array {
		return array(
			array( 'The Historic El Rey Theater', 'elreyabq', 'Albuquerque', 'NM' ),
			array( 'El Rey - NM', 'elreyabq', 'Albuquerque', 'NM' ),
			array( 'Outpost Performance Space', 'outpost_performance_space' ),
			array( 'The Colony', 'the_colony_tulsa', 'Tulsa' ),
			array( 'Jewell on Capitol', 'jewellomaha', 'Omaha' ),
			array( 'The Garden Room', 'gardenroom.omaha', 'Omaha' ),
			array( 'Preservation Pub', 'preservation_pub' ),
			array( 'Boyd’s Jig and Reel', 'jigandreel' ),
			array( 'Laurel Theater', 'laurel_theater' ),
			array( 'Jackson Terminal', 'jacksonterminalevents' ),
			array( 'Pet Shop', 'petshopjc', 'Jersey City' ),
			array( 'NOMA Square', 'nomasquare' ),
			array( 'Wonder Bar', 'thewonderbarofficial' ),
			array( "Tim McLoone's Supper Club", 'timmcloonessupperclub' ),
			array( 'The Warehouse Theatre', 'warehousegvl', 'Greenville' ),
			array( "Jack n' Diane's Dueling Pianos", 'jackndianes' ),
			array( 'Crystal Ballroom Rock Hill', 'crystalballroomrockhill', 'Rock Hill' ),
			array( 'Stars and Strikes Rock Hill', 'starsandstrikes', 'Rock Hill' ),
			array( 'DC9', 'dc9club', 'Washington', 'DC' ),
			array( '9:30 Club', '930club', 'Washington', 'DC' ),
			array( 'The Vic', 'victheatre', 'Chicago', 'IL' ),
			array( 'The Vic', 'thevicchicagotheatreil', 'Chicago', 'IL' ),
			array( 'Club Space', 'clubspacemiami', 'Miami', 'FL' ),
			array( 'Club Space Miami', 'club.miami.space', 'Miami', 'FL' ),
		);
	}

	public function test_domain_only_body_link_is_reported_even_if_places_provides_it(): void {
		$this->html = '<main><a href="https://instagram.com/whitneypeakhotel/">Instagram</a></main>';
		$report     = $this->expand(
			array(
				'name'      => 'Cargo Concert Hall',
				'website'   => 'https://www.whitney-peak-hotel.test/cargo',
				'instagram' => 'whitneypeakhotel',
			)
		);

		$this->assertRejected( $report, 'instagram_parent_account' );
		$this->assertSame( 'whitneypeakhotel', $report['venues'][0]['instagram'] );
		$this->assertSame( array( 'fetch' ), array_column( $this->calls, 0 ) );
	}

	/** @dataProvider websites */
	public function test_website_handle_selection( string $html, string $expected, string $review = '' ): void {
		$this->assertSame(
			array(
				'handle' => $expected,
				'review' => $review,
			),
			VenueInstagramConnector::handleFromHtml( $html, 'The Blue Room' )
		);
	}

	public function websites(): array {
		$link = static fn( string $path ): string => '<a href="https://instagram.com/' . $path . '">x</a>';
		return array(
			'social block'                        => array( '<div class="social-links">' . $link( 'blueroomatx' ) . '</div>', 'blueroomatx' ),
			'unmatched social block'              => array( '<div class="social-links">' . $link( 'tbr_austin' ) . '</div>', '', 'tbr_austin' ),
			'performer links ignored'             => array( '<main>' . $link( 'someband' ) . '</main><footer>' . $link( 'blueroomatx' ) . '</footer>', 'blueroomatx' ),
			'venue body link beats parent footer' => array( '<main>' . $link( 'blueroomatx' ) . '</main><footer>' . $link( 'parent' ) . '</footer>', 'blueroomatx' ),
			'lone performer in body'              => array( '<main>' . $link( 'someband' ) . '</main>', '' ),
			'body link resembling venue'          => array( '<main>' . $link( 'someband' ) . $link( 'theblueroom.atx' ) . '</main>', 'theblueroom.atx' ),
			'venue group footer'                  => array( '<footer>' . $link( 'redroom' ) . $link( 'theblueroom' ) . '</footer>', 'theblueroom' ),
			'ambiguous footer'                    => array( '<footer>' . $link( 'one' ) . $link( 'two' ) . '</footer>', '' ),
			'posts and reels'                     => array( '<footer>' . $link( 'p/ABC123/' ) . $link( 'reel/XYZ' ) . $link( 'explore' ) . '</footer>', '' ),
			'empty page'                          => array( '', '' ),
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

	/** Expand a city whose venue websites qualify for flyers only. */
	private function expand( array $venue = array(), array $params = array(), array $other_venues = array() ): array {
		$log       = function ( string $name, $input, $result ) {
			$this->calls[] = array( $name, $input );
			return $result;
		};
		$venue    += array( 'name' => 'SeaWorld Orlando', 'website' => 'https://seaworld.test', 'city' => 'Orlando', 'state' => 'FL' );
		$callbacks = array(
			'extrachill/add-city'                   => static fn() => array( 'pipeline_id' => 9 ),
			'extrachill/discover-venues'            => static fn() => array( 'venues' => array_merge( array( $venue ), $other_venues ) ),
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
			function ( string $handle ) use ( $log ) {
				$this->now += $this->preflight_seconds;
				return $log( 'preflight', $handle, $this->readable );
			},
			fn( string $name ): int => $log( 'term', $name, 88 )
		);

		return ( new VenueExpansionRunner(
			$resolver,
			fn() => $this->latest_verdict,
			fn( string $url ) => $this->flows[ $url ] ?? null,
			function ( int $term_id, array $metadata ): array {
				$this->enrichment_calls[] = array( $term_id, $metadata );
				return array( 'updated_fields' => array() );
			},
			fn(): float => $this->now,
			$connector,
			fn(): string => $this->term_name
		) )->runCity( array( 'city' => 'Orlando, FL' ) + $params );
	}
}
