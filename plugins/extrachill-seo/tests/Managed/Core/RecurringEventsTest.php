<?php
/**
 * Rolling indexable window for recurring artist/venue events.
 *
 * UpcomingSitemapTest covers the ranking query over stored events.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use ExtraChill\SEO\Tests\Support\SeoTestCase;
use WP_Query;

use function ExtraChill\SEO\Core\ec_seo_recurring_event_noindex;
use function ExtraChill\SEO\Core\ec_seo_recurring_event_rank;
use function ExtraChill\SEO\Core\ec_seo_recurring_event_sitemap_args;
use function ExtraChill\SEO\Core\ec_seo_recurring_event_sitemap_where;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class RecurringEventsTest extends SeoTestCase {

	/** @return array<int,array{post_id:int,start_datetime:string,end_datetime:null}> */
	private function rows( int $count ): array {
		$rows = array();
		for ( $i = $count; $i >= 1; --$i ) {
			$rows[] = array(
				'post_id'        => $i,
				'start_datetime' => sprintf( '2026-01-%02d 20:00:00', $i ),
				'end_datetime'   => null,
			);
		}
		return $rows;
	}

	private function noindex( array $rows, int $post_id, string $now = '2026-01-01 00:00:00' ): bool {
		return ec_seo_recurring_event_noindex( ec_seo_recurring_event_rank( $rows, $post_id, $now ) );
	}

	public function test_group_of_one_is_indexable(): void {
		$this->assertSame(
			array(
				'rank'  => 1,
				'total' => 1,
			),
			ec_seo_recurring_event_rank( $this->rows( 1 ), 1, '2026-01-01 00:00:00' )
		);
		$this->assertFalse( $this->noindex( $this->rows( 1 ), 1 ) );
	}

	public function test_group_of_k_is_indexable(): void {
		foreach ( range( 1, 4 ) as $post_id ) {
			$this->assertFalse( $this->noindex( $this->rows( 4 ), $post_id ) );
		}
	}

	public function test_group_over_k_noindexes_next_occurrence(): void {
		$this->assertFalse( $this->noindex( $this->rows( 6 ), 4 ) );
		$this->assertTrue( $this->noindex( $this->rows( 6 ), 5 ) );
		$this->assertSame( 6, ec_seo_recurring_event_rank( $this->rows( 6 ), 5, '2026-01-01 00:00:00' )['total'] );
	}

	public function test_window_rolls_forward_after_date_passes(): void {
		$this->assertTrue( $this->noindex( $this->rows( 6 ), 5 ) );
		$this->assertFalse( $this->noindex( $this->rows( 6 ), 5, '2026-01-01 21:00:00' ) );
		$this->assertNull( ec_seo_recurring_event_rank( $this->rows( 6 ), 1, '2026-01-01 21:00:00' ) );
	}

	public function test_sitemap_clause_excludes_the_cached_set(): void {
		global $wpdb;
		$this->use_site( 'events' );
		$kept     = $this->create_event( self::relative( '+1 day' ) );
		$excluded = array( $this->create_event( self::relative( '+2 days' ) ), $this->create_event( self::relative( '+3 days' ) ) );

		$args = ec_seo_recurring_event_sitemap_args( array(), 'data_machine_events' );
		$this->assertTrue( $args['ec_seo_recurring_window'] );
		$this->assertSame( array( 'x' => 1 ), ec_seo_recurring_event_sitemap_args( array( 'x' => 1 ), 'post' ) );

		$args += array(
			'post_type' => 'data_machine_events',
			'fields'    => 'ids',
			'orderby'   => 'ID',
			'order'     => 'ASC',
		);
		set_transient( 'ec_seo_recurring_event_excluded_ids', $excluded );
		$query = new WP_Query( $args );
		$this->assertSame( array( $kept ), $query->posts );
		$this->assertSame(
			' AND 1=1 AND ' . $wpdb->posts . '.ID NOT IN (' . implode( ',', $excluded ) . ')',
			ec_seo_recurring_event_sitemap_where( ' AND 1=1', $query )
		);

		set_transient( 'ec_seo_recurring_event_excluded_ids', array() );
		$query = new WP_Query( $args );
		$this->assertSame( array( $kept, ...$excluded ), $query->posts );
		$this->assertSame( ' AND 1=1', ec_seo_recurring_event_sitemap_where( ' AND 1=1', $query ) );
	}
}
