<?php
/**
 * Fit ranking for the "Where should my band play?" lookup.
 *
 * Pure scoring with no WordPress or database access, so the ranking rules
 * are tested directly. The graph reader collects bounded signals; this class
 * turns them into an ordered, capped list.
 *
 * Rules (Extra-Chill/extrachill#2251):
 * - Rank by fit, never by fame. A venue's score comes from how many of its
 *   recent bills look like the reference artist, weighted by signal
 *   strength: co-bill artists first, then shared-venue artists, then genre.
 * - Concentration matters more than volume. A room where most bills fit
 *   beats a huge room where a few happen to fit, so the match share scales
 *   the score. Total show counts never add points on their own.
 * - Small rooms first. `_venue_tier` bar_gig, listening_room and club are
 *   weighted up; concert_hall and amphitheater are weighted down and capped
 *   so big rooms cannot dominate the list.
 * - No follower counts and no popularity numbers enter the score.
 *
 * @package ExtraChillEvents\Core\WhereToPlay
 */

namespace ExtraChillEvents\Core\WhereToPlay;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Orders venues and local acts by fit with the reference artist. */
final class WhereToPlayRanker {

	/** Points for a matched bill, by strongest signal on the bill. */
	public const SIGNAL_WEIGHTS = array(
		'cobill'       => 3.0,
		'reference'    => 2.0,
		'shared_venue' => 1.5,
		'genre'        => 0.5,
	);

	/** Multipliers by `_venue_tier`. Unknown tiers sit just under neutral. */
	public const TIER_WEIGHTS = array(
		'listening_room' => 1.3,
		'bar_gig'        => 1.25,
		'club'           => 1.2,
		'restaurant'     => 1.0,
		''               => 0.9,
		'concert_hall'   => 0.5,
		'amphitheater'   => 0.3,
	);

	/** Tiers treated as big rooms. */
	public const BIG_ROOM_TIERS = array( 'concert_hall', 'amphitheater' );

	/** Most big rooms allowed in one result list. */
	public const MAX_BIG_ROOMS = 2;

	/** Act score multiplier for artists who opted in to local support. */
	public const LOCAL_SUPPORT_BOOST = 1.5;

	/**
	 * Score for one bill from its strongest signal.
	 *
	 * @param array $flags Booleans keyed by SIGNAL_WEIGHTS keys.
	 * @return float
	 */
	public static function bill_weight( array $flags ): float {
		$weight = 0.0;
		foreach ( self::SIGNAL_WEIGHTS as $signal => $points ) {
			if ( ! empty( $flags[ $signal ] ) ) {
				$weight = max( $weight, $points );
			}
		}
		return $weight;
	}

	/**
	 * Tier multiplier for a venue tier slug.
	 *
	 * @param string $tier `_venue_tier` value.
	 * @return float
	 */
	public static function tier_weight( string $tier ): float {
		return self::TIER_WEIGHTS[ $tier ] ?? self::TIER_WEIGHTS[''];
	}

	/**
	 * Fit score for one venue.
	 *
	 * @param array $venue Signals: bill_points (float), matched_shows (int),
	 *                     total_shows (int), tier (string).
	 * @return float
	 */
	public static function venue_score( array $venue ): float {
		$points  = (float) ( $venue['bill_points'] ?? 0 );
		$matched = max( 0, (int) ( $venue['matched_shows'] ?? 0 ) );
		$total   = max( $matched, (int) ( $venue['total_shows'] ?? 0 ) );
		if ( $points <= 0 || $matched < 1 ) {
			return 0.0;
		}

		$share = $total > 0 ? $matched / $total : 1.0;

		return $points * self::tier_weight( (string) ( $venue['tier'] ?? '' ) ) * ( 0.5 + 0.5 * $share );
	}

	/**
	 * Rank venues by fit and apply the big-room cap and the result cap.
	 *
	 * Ties go to the room with fewer shows (small rooms first), then to the
	 * lower venue ID for stable output.
	 *
	 * @param array<int,array> $venues Venue signals keyed by venue term ID.
	 * @param int              $limit  Already-capped result size.
	 * @return array<int,array> Ranked venues with `venue_id` and `score`.
	 */
	public static function rank_venues( array $venues, int $limit ): array {
		$ranked = array();
		foreach ( $venues as $venue_id => $venue ) {
			$score = self::venue_score( $venue );
			if ( $score <= 0 ) {
				continue;
			}
			$ranked[] = array_merge(
				$venue,
				array(
					'venue_id' => (int) $venue_id,
					'score'    => $score,
				)
			);
		}

		usort(
			$ranked,
			static function ( array $a, array $b ): int {
				return array( $b['score'], (int) ( $a['total_shows'] ?? 0 ), $a['venue_id'] )
					<=> array( $a['score'], (int) ( $b['total_shows'] ?? 0 ), $b['venue_id'] );
			}
		);

		$out       = array();
		$big_rooms = 0;
		foreach ( $ranked as $venue ) {
			if ( count( $out ) >= $limit ) {
				break;
			}
			if ( in_array( (string) ( $venue['tier'] ?? '' ), self::BIG_ROOM_TIERS, true ) ) {
				if ( $big_rooms >= self::MAX_BIG_ROOMS ) {
					continue;
				}
				++$big_rooms;
			}
			$out[] = $venue;
		}

		return $out;
	}

	/**
	 * Rank local acts by shared bills, shared rooms and genre.
	 *
	 * Acts are keyed by artist slug so graph artists and Local Support
	 * candidates (which live on the artist site) share one key space.
	 *
	 * @param array<string,array> $acts    Signals keyed by artist slug:
	 *                                     cobills (int), rooms (int), genre_bills (int),
	 *                                     local_support (bool).
	 * @param int                 $limit   Already-capped result size.
	 * @param string              $exclude Reference artist slug.
	 * @return array<int,array> Ranked acts with `key` and `score`.
	 */
	public static function rank_acts( array $acts, int $limit, string $exclude = '' ): array {
		$ranked = array();
		foreach ( $acts as $key => $act ) {
			$key = (string) $key;
			if ( '' === $key || $key === $exclude ) {
				continue;
			}
			$score = 3.0 * (int) ( $act['cobills'] ?? 0 )
				+ 1.0 * (int) ( $act['rooms'] ?? 0 )
				+ 0.5 * (int) ( $act['genre_bills'] ?? 0 );
			if ( ! empty( $act['local_support'] ) ) {
				$score = max( $score, 0.5 ) * self::LOCAL_SUPPORT_BOOST;
			}
			if ( $score <= 0 ) {
				continue;
			}
			$ranked[] = array_merge(
				$act,
				array(
					'key'   => $key,
					'score' => $score,
				)
			);
		}

		usort(
			$ranked,
			static fn( array $a, array $b ): int => array( $b['score'], $a['key'] ) <=> array( $a['score'], $b['key'] )
		);

		return array_slice( $ranked, 0, $limit );
	}
}
