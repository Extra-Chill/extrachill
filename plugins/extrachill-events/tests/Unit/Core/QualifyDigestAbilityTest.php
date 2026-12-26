<?php
/**
 * The weekly qualification digest, built by the registered ability from stored verdicts and flows.
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Abilities\QualifyDigestAbilities;
use ExtraChillEvents\Core\QualifyVerdict;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;
use ExtraChillEvents\Tests\Support\QualifyFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/QualifyFixtures.php';

class QualifyDigestAbilityTest extends \WP_UnitTestCase {

	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}
	use QualifyFixtures;

	public function set_up(): void {
		$this->enter_events_site();
		update_option( 'timezone_string', 'America/New_York' );
	}

	/** Store a week of activity: 4 pauses, 12 resumes, 18 qualified venues, 9 unsupported sources and 1 stale flow. */
	private function seed_week(): void {
		$recent = current_datetime()->modify( '-2 days' )->format( 'Y-m-d H:i:s' );
		$old    = current_datetime()->modify( '-30 days' )->format( 'Y-m-d H:i:s' );
		$url    = 'https://flow.example/events';
		$paused = static fn( string $reason, string $at ): array => array(
			'interval'      => 'manual',
			'paused_reason' => $reason,
			'paused_at'     => $at,
		);

		foreach ( range( 1, 3 ) as $number ) {
			$this->add_flow( "Gap $number", $paused( QualifyVerdict::EXTRACTION_GAP, $recent ), $url );
		}
		foreach ( range( 4, 7 ) as $number ) {
			$this->add_flow( "Gap $number", $paused( QualifyVerdict::EXTRACTION_GAP, $old ), $url );
		}
		foreach ( range( 1, 2 ) as $number ) {
			$this->add_flow( "Covered $number", $paused( QualifyVerdict::COVERED_ELSEWHERE, $old ), $url );
		}
		$stale = array(
			'stale_flag' => array( 'consecutive_failures' => 6 ),
		);
		$this->add_flow( 'Broken Venue', $paused( QualifyVerdict::BOT_BLOCKED, $recent ) + $stale, $url );
		$resumed = array(
			'interval'           => 'daily',
			'resumed_at'         => $recent,
			'resumed_by_qualify' => true,
		);
		foreach ( range( 1, 12 ) as $number ) {
			$this->add_flow( "Resumed $number", $resumed, $url );
		}
		$this->add_flow( 'Always on', array( 'interval' => 'daily' ), $url );

		foreach ( range( 1, 18 ) as $number ) {
			$this->add_verdict( "https://qualified-$number.example/events", QualifyVerdict::QUALIFIED_STRUCTURED, $recent );
		}
		$failed = static fn( string $platform, string $extractor, int $jsonld_events ): array => array(
			'http_status'        => 200,
			'platforms_detected' => array( $platform ),
			'structured_data'    => array(
				'jsonld_events'    => $jsonld_events,
				'event_page_shape' => QualifyVerdict::EVENT_PAGE_SHAPE_LISTING,
			),
			'extractor_attempts' => array(
				array(
					'name'   => $extractor,
					'exists' => true,
					'ran'    => true,
					'events' => 0,
				),
			),
		);
		foreach ( array( 'one', 'three' ) as $venue ) {
			$this->add_verdict( "https://venue-$venue.example/events", QualifyVerdict::EXTRACTION_GAP, $recent, $failed( 'squarespace', 'SquarespaceExtractor', 0 ) );
		}
		$this->add_verdict( 'https://venue-two.example/calendar', QualifyVerdict::EXTRACTION_GAP, $recent, $failed( 'wordpress_generic', 'JsonLdExtractor', 4 ) );
		foreach ( range( 1, 9 ) as $number ) {
			$login = array(
				'http_status' => 200,
				'final_url'   => 'https://facebook.com/login/?next=venue',
			);
			$this->add_verdict( "https://social-$number.example/", QualifyVerdict::UNSUPPORTED_SOURCE, $recent, $login );
		}
	}

	/** Preview this week's digest through the registered ability. */
	private function digest( string $format ): string {
		$result = wp_get_ability( 'extrachill/qualify-digest' )->execute(
			array(
				'format'  => $format,
				'dry_run' => true,
			)
		);
		$this->assertIsArray( $result );
		$this->assertFalse( $result['sent'] );
		return $result['body'];
	}

	public function test_text_renderer_contains_summary_counts(): void {
		$this->seed_week();
		$body = $this->digest( 'text' );

		$this->assertStringContainsString( 'EVENT CALENDAR QUALIFY DIGEST', $body );
		$this->assertStringContainsString( "Paused this week:        4 flows\n", $body );
		$this->assertStringContainsString( "Auto-resumed this week:  12 flows\n", $body );
		$this->assertStringContainsString( "New venues qualified:    18\n", $body );
		$this->assertStringContainsString( "Unsupported sources:     9\n", $body );
		$this->assertStringContainsString( "Stale paused flows:      1\n", $body );
	}

	public function test_text_renderer_contains_ranked_cohorts_and_urls(): void {
		$this->seed_week();
		$body = $this->digest( 'text' );

		$this->assertStringContainsString( '1. non_actionable: platform=facebook.com, signal=none, shape=unknown, extractor=none, reason=login_wall — 9', $body );
		$this->assertStringContainsString( '2. extractor: platform=squarespace, signal=none, shape=listing, extractor=SquarespaceExtractor, reason=attempt_failed — 2', $body );
		$this->assertStringContainsString( '3. extractor: platform=wordpress_generic, signal=jsonld, shape=listing, extractor=JsonLdExtractor, reason=attempt_failed — 1', $body );
		$this->assertStringContainsString( 'https://venue-one.example/events', $body );
	}

	public function test_text_renderer_surfaces_stale_flows(): void {
		$this->seed_week();
		$body = $this->digest( 'text' );

		$this->assertStringContainsString( 'Stale paused flows — manual review recommended', $body );
		$this->assertStringContainsString( 'Broken Venue', $body );
		$this->assertStringContainsString( '6 failures', $body );
	}

	public function test_html_renderer_contains_all_sections(): void {
		$this->seed_week();
		$body = $this->digest( 'html' );

		$this->assertStringContainsString( '<!DOCTYPE html>', $body );
		$this->assertStringContainsString( 'Event Calendar Qualify Digest', $body );
		$this->assertStringContainsString( '<h2>Summary</h2>', $body );
		$this->assertStringContainsString( '<h2>Paused this week — by verdict</h2>', $body );
		$this->assertStringContainsString( '<h2>Standing inventory</h2>', $body );
		$this->assertStringContainsString( '<h2>Top qualification remediation cohorts</h2>', $body );
		$this->assertStringContainsString( '<h2>Stale paused flows — manual review recommended</h2>', $body );
	}

	public function test_html_renderer_renders_zero_state_when_nothing_changed(): void {
		$body = $this->digest( 'html' );

		$this->assertStringContainsString( 'Nothing paused this week.', $body );
		$this->assertStringContainsString( 'No universal_web_scraper flows registered.', $body );
		$this->assertStringContainsString( 'No remediation verdicts this week.', $body );
		// Stale section must be absent when there are no stale flows.
		$this->assertStringNotContainsString( '<h2>Stale paused flows', $body );
	}

	public function test_html_renderer_renders_counts(): void {
		$this->seed_week();
		$body = $this->digest( 'html' );

		$rows = array(
			'active:daily' => 13,
			'paused:' . QualifyVerdict::EXTRACTION_GAP => 7,
			'paused:' . QualifyVerdict::BOT_BLOCKED => 1,
			'paused:' . QualifyVerdict::COVERED_ELSEWHERE => 2,
			QualifyVerdict::EXTRACTION_GAP => 3,
			QualifyVerdict::BOT_BLOCKED    => 1,
			'New venues qualified'         => 18,
			'Unsupported sources identified' => 9,
		);
		foreach ( $rows as $label => $count ) {
			$this->assertStringContainsString( '<tr><td>' . $label . '</td><td class="count">' . $count . '</td></tr>', $body );
		}
	}

	/** Gather the digest for the week that starts and ends at midnight in New York. */
	private function gather_july_week(): array {
		return ( new QualifyDigestAbilities() )->gather_data(
			strtotime( '2026-07-01 04:00:00 UTC' ),
			strtotime( '2026-07-08 04:00:00 UTC' )
		);
	}

	/** Store verdicts in order, so IDs ascend, as url label, verdict and site-local date. */
	private function add_history( array $rows ): void {
		foreach ( $rows as list( $label, $verdict, $qualified_at ) ) {
			$this->add_verdict( "https://$label.example/events", $verdict, $qualified_at );
		}
	}

	/** Digest boundaries use site-local time and canonical latest-row ordering. */
	public function test_digest_uses_canonical_latest_unsupported_rows_in_local_half_open_window(): void {
		$this->add_history(
			array(
				array( 'repeat', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-02 00:00:00' ),
				array( 'repeat', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-03 00:00:00' ),
				array( 'recovered', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-04 00:00:00' ),
				array( 'recovered', QualifyVerdict::QUALIFIED_STRUCTURED, '2026-07-05 00:00:00' ),
				array( 'backfill', QualifyVerdict::QUALIFIED_STRUCTURED, '2026-07-06 00:00:00' ),
				array( 'backfill', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-02 00:00:00' ),
				array( 'timestamp-tie', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-06 12:00:00' ),
				array( 'timestamp-tie', QualifyVerdict::QUALIFIED_STRUCTURED, '2026-07-06 12:00:00' ),
				array( 'end-boundary', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-08 00:00:00' ),
				array( 'before-start', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-06-30 23:59:59' ),
				array( 'current', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-07 00:00:00' ),
			)
		);
		// Verdicts stored after the digest took its snapshot neither count nor supersede older ones.
		$this->before_query(
			'/COUNT\(DISTINCT/',
			fn() => $this->add_history(
				array(
					array( 'late', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-07 00:00:00' ),
					array( 'current', QualifyVerdict::QUALIFIED_STRUCTURED, '2026-07-07 12:00:00' ),
				)
			)
		);

		$this->assertSame( 2, $this->gather_july_week()['counts']['unsupported_total'], 'Only the repeated and current URLs count.' );
		$this->assertSame( 2, $this->gather_july_week()['counts']['unsupported_total'], 'The next digest counts the late URL and drops the recovered one.' );
		$this->add_history( array( array( 'late', QualifyVerdict::QUALIFIED_STRUCTURED, '2026-07-07 12:00:00' ) ) );
		$this->assertSame( 1, $this->gather_july_week()['counts']['unsupported_total'] );
	}

	/** Every digest event section uses the same site-local half-open window. */
	public function test_all_digest_sections_exclude_exact_end_boundary_in_site_timezone(): void {
		$start = '2026-07-01 00:00:00';
		$end   = '2026-07-08 00:00:00';
		$this->add_history(
			array(
				array( 'qualified-start', QualifyVerdict::QUALIFIED_STRUCTURED, $start ),
				array( 'qualified-end', QualifyVerdict::QUALIFIED_STRUCTURED, $end ),
				array( 'gap-start', QualifyVerdict::EXTRACTION_GAP, $start ),
				array( 'gap-end', QualifyVerdict::EXTRACTION_GAP, $end ),
				array( 'unsupported-start', QualifyVerdict::UNSUPPORTED_SOURCE, $start ),
				array( 'unsupported-end', QualifyVerdict::UNSUPPORTED_SOURCE, $end ),
			)
		);
		foreach ( array( QualifyVerdict::EXTRACTION_GAP => $start, QualifyVerdict::UNSUPPORTED_SOURCE => $end ) as $reason => $at ) {
			$this->add_flow(
				"Paused $at",
				array(
					'paused_at'     => $at,
					'paused_reason' => $reason,
				)
			);
			$this->add_flow(
				"Resumed $at",
				array(
					'resumed_at'         => $at,
					'resumed_by_qualify' => true,
				)
			);
		}

		$data = $this->gather_july_week();

		$this->assertSame( array( QualifyVerdict::EXTRACTION_GAP => 1 ), $data['paused_by_verdict'] );
		$this->assertSame( 1, $data['counts']['resumed_total'] );
		$this->assertSame( 1, $data['counts']['new_qualified_total'] );
		$this->assertSame( 1, $data['counts']['unsupported_total'] );
		$representative_urls = array_merge( ...array_column( $data['top_extraction_gap'], 'representative_urls' ) );
		$this->assertCount( 2, $data['top_extraction_gap'] );
		$this->assertContains( 'https://gap-start.example/events', $representative_urls );
		$this->assertContains( 'https://unsupported-start.example/events', $representative_urls );
		$this->assertNotContains( 'https://gap-end.example/events', $representative_urls );
		$this->assertNotContains( 'https://unsupported-end.example/events', $representative_urls );
	}

	/**
	 * Verify each edge case in the canonical latest unsupported contract.
	 *
	 * @param array<int,array<int,string>> $rows     Verdict history, in ID order.
	 * @param int                          $expected Expected URL count.
	 *
	 * @dataProvider latestUnsupportedContractProvider
	 */
	public function test_latest_unsupported_count_contract( array $rows, int $expected ): void {
		$this->add_history( $rows );

		$this->assertSame( $expected, $this->gather_july_week()['counts']['unsupported_total'] );
	}

	/** Edge cases required by the latest unsupported contract. */
	public static function latestUnsupportedContractProvider(): array {
		return array(
			'backfilled higher id does not override newer timestamp' => array(
				array(
					array( 'backfill', QualifyVerdict::QUALIFIED_STRUCTURED, '2026-07-03 00:00:00' ),
					array( 'backfill', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-02 00:00:00' ),
				),
				0,
			),
			'timestamp tie uses higher id'    => array(
				array(
					array( 'tie', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-03 00:00:00' ),
					array( 'tie', QualifyVerdict::QUALIFIED_STRUCTURED, '2026-07-03 00:00:00' ),
				),
				0,
			),
			'end boundary is excluded'        => array(
				array(
					array( 'boundary', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-08 00:00:00' ),
				),
				0,
			),
			'recovered URL is excluded'       => array(
				array(
					array( 'recovered', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-02 00:00:00' ),
					array( 'recovered', QualifyVerdict::QUALIFIED_STRUCTURED, '2026-07-04 00:00:00' ),
				),
				0,
			),
			'repeated rechecks count one URL' => array(
				array(
					array( 'repeat', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-02 00:00:00' ),
					array( 'repeat', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-03 00:00:00' ),
					array( 'repeat', QualifyVerdict::UNSUPPORTED_SOURCE, '2026-07-04 00:00:00' ),
				),
				1,
			),
		);
	}

	/** Cohorts are read in pages of 250 from one snapshot, inside site-local half-open bounds. */
	public function test_gather_data_pages_latest_rows_with_local_half_open_bounds(): void {
		$reached = array( 'http_status' => 200 );
		// The window is 2025-01-01 07:00 to 2025-01-08 07:00 in New York, 12:00 to 12:00 in UTC.
		foreach ( range( 1, 250 ) as $number ) {
			$this->add_verdict( "https://venue-$number.example/events", QualifyVerdict::EXTRACTION_GAP, '2025-01-02 00:00:00', $reached );
		}
		$this->add_verdict( 'https://venue-251.example/events', QualifyVerdict::EXTRACTION_GAP, '2025-01-01 07:00:00', $reached );
		foreach ( array( '2025-01-01 06:59:59', '2025-01-08 07:00:00', '2025-01-08 11:00:00' ) as $index => $outside ) {
			$this->add_verdict( "https://outside-$index.example/events", QualifyVerdict::EXTRACTION_GAP, $outside, $reached );
		}
		foreach ( array( '2025-01-08 06:59:59', '2025-01-08 07:00:00' ) as $paused_at ) {
			$this->add_flow(
				"Paused $paused_at",
				array(
					'paused_at'     => $paused_at,
					'paused_reason' => QualifyVerdict::EXTRACTION_GAP,
				)
			);
		}
		$appended = 0;
		$this->before_query(
			'/SELECT v\.id, v\.url.* v\.id > [1-9]/s',
			function () use ( &$appended, $reached ): void {
				// Another request qualifies a new venue and an already counted one between two pages.
				$appended = $this->add_verdict( 'https://appended.example/events', QualifyVerdict::EXTRACTION_GAP, '2025-01-03 00:00:00', $reached );
				$this->add_verdict( 'https://venue-251.example/events', QualifyVerdict::QUALIFIED_STRUCTURED, '2025-01-03 00:00:00' );
			}
		);
		$pages     = $this->record_queries( 'SELECT v.id, v.url' );
		$snapshots = $this->record_queries( 'COALESCE(MAX(id), 0)' );

		$data = ( new QualifyDigestAbilities() )->gather_data( strtotime( '2025-01-01 12:00:00 UTC' ), strtotime( '2025-01-08 12:00:00 UTC' ) );

		$this->assertCount( 2, $pages );
		$this->assertCount( 1, $snapshots );
		$this->assertGreaterThan( 0, $appended, 'Rows must be appended after the snapshot.' );
		$this->assertCount( 1, $data['top_extraction_gap'] );
		$this->assertSame( 251, $data['top_extraction_gap'][0]['count'] );
		$this->assertCount( 3, $data['top_extraction_gap'][0]['representative_urls'] );
		$this->assertSame( 1, $data['counts']['paused_total'], 'Exact end boundary must be excluded.' );
	}
}
