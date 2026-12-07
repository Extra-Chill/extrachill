<?php
/**
 * Fit ranking rules for the "Where should my band play?" lookup (#2251).
 *
 * @package ExtraChillEvents\Tests
 */

namespace ExtraChillEvents\Core\WhereToPlay;

require_once dirname( __DIR__, 3 ) . '/inc/core/WhereToPlay/WhereToPlayRanker.php';

/** Ranking order, small-room weighting, big-room cap and act order. */
final class WhereToPlayRankerTest extends \BookingTestCase {

	public function test_signal_order_is_cobill_then_shared_venue_then_genre(): void {
		$cobill = WhereToPlayRanker::bill_weight( array( 'cobill' => true ) );
		$shared = WhereToPlayRanker::bill_weight( array( 'shared_venue' => true ) );
		$genre  = WhereToPlayRanker::bill_weight( array( 'genre' => true ) );

		$this->assertGreaterThan( $shared, $cobill );
		$this->assertGreaterThan( $genre, $shared );
		$this->assertSame( 0.0, WhereToPlayRanker::bill_weight( array() ) );
		$this->assertSame( $cobill, WhereToPlayRanker::bill_weight( array( 'cobill' => true, 'genre' => true ) ), 'A bill counts once at its strongest signal.' );
	}

	public function test_small_tiers_weigh_more_than_big_rooms(): void {
		foreach ( array( 'bar_gig', 'listening_room', 'club' ) as $small ) {
			$this->assertGreaterThan( 1.0, WhereToPlayRanker::tier_weight( $small ) );
			$this->assertGreaterThan( WhereToPlayRanker::tier_weight( 'concert_hall' ), WhereToPlayRanker::tier_weight( $small ) );
		}
		$this->assertGreaterThan( WhereToPlayRanker::tier_weight( 'amphitheater' ), WhereToPlayRanker::tier_weight( 'concert_hall' ) );
		$this->assertSame( WhereToPlayRanker::tier_weight( '' ), WhereToPlayRanker::tier_weight( 'unknown_tier' ) );
	}

	public function test_cobill_room_outranks_shared_venue_and_genre_rooms(): void {
		$ranked = WhereToPlayRanker::rank_venues(
			array(
				30 => $this->venue( 1.5 * 2, 2, 10, 'club' ),
				10 => $this->venue( 0.5 * 4, 4, 10, 'club' ),
				20 => $this->venue( 3.0 * 2, 2, 10, 'club' ),
			),
			10
		);

		$this->assertSame( array( 20, 30, 10 ), array_column( $ranked, 'venue_id' ) );
	}

	public function test_fit_beats_fame_for_aggregator_big_rooms(): void {
		// A huge amphitheater with more raw matches but a tiny share of fitting
		// bills must not outrank a small room where most bills fit.
		$ranked = WhereToPlayRanker::rank_venues(
			array(
				1 => $this->venue( 3.0 * 4, 4, 400, 'amphitheater' ),
				2 => $this->venue( 3.0 * 3, 3, 4, 'bar_gig' ),
			),
			10
		);

		$this->assertSame( array( 2, 1 ), array_column( $ranked, 'venue_id' ) );
	}

	public function test_big_rooms_are_capped(): void {
		$venues = array();
		for ( $id = 1; $id <= 5; $id++ ) {
			$venues[ $id ] = $this->venue( 30.0, 10, 10, 'concert_hall' );
		}
		$venues[9] = $this->venue( 0.5, 1, 1, 'bar_gig' );

		$ranked = WhereToPlayRanker::rank_venues( $venues, 10 );
		$tiers  = array_count_values( array_column( $ranked, 'tier' ) );

		$this->assertSame( WhereToPlayRanker::MAX_BIG_ROOMS, $tiers['concert_hall'] );
		$this->assertContains( 9, array_column( $ranked, 'venue_id' ) );
	}

	public function test_rank_venues_respects_the_limit_and_drops_non_matches(): void {
		$venues = array( 99 => $this->venue( 0.0, 0, 5, 'club' ) );
		for ( $id = 1; $id <= 15; $id++ ) {
			$venues[ $id ] = $this->venue( (float) $id, 1, 5, 'club' );
		}

		$ranked = WhereToPlayRanker::rank_venues( $venues, 4 );

		$this->assertCount( 4, $ranked );
		$this->assertSame( array( 15, 14, 13, 12 ), array_column( $ranked, 'venue_id' ) );
		$this->assertNotContains( 99, array_column( $ranked, 'venue_id' ) );
	}

	public function test_ties_go_to_the_smaller_room(): void {
		$ranked = WhereToPlayRanker::rank_venues(
			array(
				1 => $this->venue( 3.0, 1, 1, 'club' ),
				2 => $this->venue( 3.0, 1, 1, 'club' ),
			),
			10
		);
		$this->assertSame( array( 1, 2 ), array_column( $ranked, 'venue_id' ), 'Equal score and size falls back to stable ID order.' );
	}

	public function test_venue_scores_never_read_popularity_fields(): void {
		$base   = $this->venue( 3.0, 1, 2, 'club' );
		$famous = $base + array(
			'followers'  => 1000000,
			'popularity' => 100,
		);
		$this->assertSame( WhereToPlayRanker::venue_score( $base ), WhereToPlayRanker::venue_score( $famous ) );
	}

	public function test_acts_rank_by_cobills_then_rooms_and_boost_local_support(): void {
		$ranked = WhereToPlayRanker::rank_acts(
			array(
				'rooms-only'    => array( 'rooms' => 2 ),
				'cobill'        => array( 'cobills' => 1 ),
				'local-support' => array(
					'rooms'         => 2,
					'local_support' => true,
				),
				'genre-only'    => array( 'genre_bills' => 1 ),
				'reference'     => array( 'cobills' => 9 ),
				'nothing'       => array(),
			),
			10,
			'reference'
		);

		$this->assertSame( array( 'cobill', 'local-support', 'rooms-only', 'genre-only' ), array_column( $ranked, 'key' ) );
		$this->assertCount( 2, WhereToPlayRanker::rank_acts( array( 'a' => array( 'rooms' => 1 ), 'b' => array( 'rooms' => 2 ), 'c' => array( 'rooms' => 3 ) ), 2 ) );
	}

	/** Venue signal fixture. */
	private function venue( float $points, int $matched, int $total, string $tier ): array {
		return array(
			'bill_points'   => $points,
			'matched_shows' => $matched,
			'total_shows'   => $total,
			'tier'          => $tier,
		);
	}
}
