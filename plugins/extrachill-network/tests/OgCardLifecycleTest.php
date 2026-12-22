<?php
/**
 * Background generation, backfill and retention of OG cards (#1795).
 *
 * Uses Data Machine's real jobs and Data Machine Events' real date table.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

use DataMachineEvents\Core\EventDatesTable;
use ExtraChillNetwork\OgCards\OgCardGenerationTask;
use ExtraChillNetwork\OgCards\OgCardRetentionTask;
use ExtraChillNetwork\Tests\Support\OgCardFixtures;

use function ExtraChillNetwork\OgCards\backfill_cards;
use function ExtraChillNetwork\OgCards\event_in_card_window;

use const ExtraChillNetwork\OgCards\EVENT_POST_TYPE;

require_once __DIR__ . '/support/OgCardFixtures.php';

/**
 * @group og-cards
 */
class OgCardLifecycleTest extends WP_UnitTestCase {

	use OgCardFixtures {
		set_up as private set_up_cards;
	}

	private const QUEUE_HOOK = 'extrachill_generate_og_card';

	/**
	 * Reference time for event dates.
	 *
	 * @var int
	 */
	private int $now;

	/**
	 * Load the page cache store and make sure the event date table exists.
	 */
	public static function wpSetUpBeforeClass(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- WP_UnitTestCase hook name.
		// Mounted next to this plugin by homeboy.json.
		require_once WP_PLUGIN_DIR . '/extrachill-cache/inc/cache-store.php';
		if ( ! EventDatesTable::table_exists() ) {
			EventDatesTable::create_table();
		}
	}

	/**
	 * Use a site timezone that differs from UTC.
	 */
	public function set_up() {
		$this->set_up_cards();
		update_option( 'timezone_string', 'America/New_York' );
		wp_set_current_user( 0 );
		$this->now = time();
	}

	/**
	 * Site-local datetime some days from now.
	 *
	 * @param int $days Day offset.
	 */
	private function datetime( int $days ): string {
		return wp_date( 'Y-m-d H:i:s', $this->now + $days * DAY_IN_SECONDS );
	}

	/**
	 * Create an event with dates.
	 *
	 * @param int      $start Start, in days from now.
	 * @param int|null $end   End, in days from now.
	 */
	private function event( int $start, ?int $end = null ): WP_Post {
		$event = $this->card_post( "Event $start", EVENT_POST_TYPE );
		$this->set_dates( $event, $start, $end );
		return $event;
	}

	/**
	 * Store an event's dates.
	 *
	 * @param WP_Post  $event Event.
	 * @param int      $start Start, in days from now.
	 * @param int|null $end   End, in days from now.
	 */
	private function set_dates( WP_Post $event, int $start, ?int $end = null ): void {
		$this->assertTrue( EventDatesTable::upsert( $event->ID, $this->datetime( $start ), null === $end ? null : $this->datetime( $end ) ) );
	}

	/**
	 * Post IDs waiting for generation, one per cron event.
	 *
	 * @return int[]
	 */
	private function queued(): array {
		$queued = array();
		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks[ self::QUEUE_HOOK ] ?? array() as $event ) {
				$queued[] = $event['args'][0];
			}
		}
		return $queued;
	}

	/**
	 * Card URL offered to the SEO plugin.
	 *
	 * @param WP_Post $post     Post.
	 * @param string  $existing URL from an earlier filter.
	 */
	private function seo_url( WP_Post $post, string $existing = '' ): string {
		return apply_filters( 'extrachill_seo_singular_og_image_url', $existing, $post );
	}

	/**
	 * Parameters of the generation jobs Data Machine holds for a post.
	 *
	 * @param WP_Post $post Post.
	 * @return array<int, array<string, mixed>>
	 */
	private function jobs( WP_Post $post ): array {
		global $wpdb;
		$rows = $wpdb->get_col( "SELECT engine_data FROM {$wpdb->prefix}datamachine_jobs WHERE task_type = 'og_card_generation'" ); // phpcs:ignore WordPress.DB -- Fixed test query.
		$jobs = array_map( static fn( $row ) => json_decode( $row, true )['task_params'] ?? array(), $rows );
		return array_values( array_filter( $jobs, static fn( $params ) => ( $params['post_id'] ?? 0 ) === $post->ID ) );
	}

	/**
	 * Saving only queues; the background callback hands over to Data Machine.
	 */
	public function test_saving_queues_and_reading_never_renders(): void {
		$post = $this->card_post( 'Draft', 'og_card_test', 'draft' );
		$this->assertSame( array(), $this->queued(), 'Drafts do not queue.' );

		wp_publish_post( $post->ID );
		update_post_meta( $post->ID, 'event_date', '2030-01-02' );
		update_post_meta( $post->ID, 'event_date', '2030-01-03' );
		$post = get_post( $post->ID );
		$this->assertSame( array( $post->ID ), $this->queued(), 'Publish and meta updates coalesce.' );
		$this->assertSame( '', $this->seo_url( $post ) );
		$this->assertSame( 0, $this->renders, 'Neither saving nor a cache miss renders.' );

		do_action( self::QUEUE_HOOK, $post->ID );
		$this->assertSame( array( array( 'post_id' => $post->ID ) ), $this->jobs( $post ) );

		$card = OgCardGenerationTask::render_for_post( $post );
		$this->assertSame( 1, $this->renders );
		$this->assertSame( $card['cached_url'], $this->seo_url( $post ), 'Anonymous visitors get the cached card.' );
		$this->assertSame( 'earlier', $this->seo_url( $post, 'earlier' ), 'Earlier filters win.' );
		do_action( self::QUEUE_HOOK, $post->ID );
		$this->assertCount( 1, $this->jobs( $post ), 'Current cards do not schedule another job.' );

		$post = $this->retitle( $post, 'Changed after publish' );
		$this->assertSame( '', $this->seo_url( $post ), 'Stale cards are not served.' );
		$this->assertSame( 1, $this->renders );
	}

	/**
	 * Both tasks are registered with Data Machine and retention runs daily.
	 */
	public function test_tasks_are_registered(): void {
		$this->assertSame( 'daily', apply_filters( 'datamachine_recurring_schedules', array() )[ OgCardRetentionTask::TYPE ]['interval'] );
		$this->assertFalse( ( new OgCardGenerationTask() )->requiresAgentContext() );
	}

	/**
	 * Events keep their card until seven days after they end.
	 */
	public function test_events_have_a_seven_day_grace_window(): void {
		$this->assertTrue( event_in_card_window( $this->event( 2 )->ID, $this->now ) );
		$this->assertTrue( event_in_card_window( $this->event( -10, -6 )->ID, $this->now ), 'The end date wins over the start date.' );
		$this->assertTrue( event_in_card_window( $this->event( -7 )->ID, $this->now ), 'Exactly seven days old is eligible.' );
		$this->assertFalse( event_in_card_window( $this->event( -8 )->ID, $this->now ), 'Without an end date the start date counts.' );

		$event = $this->event( -1 );
		$card  = OgCardGenerationTask::render_for_post( $event );
		$this->assertSame( $card['cached_url'], $this->seo_url( $event ), 'Recent cards still serve.' );

		$this->set_dates( $event, -8 );
		wp_unschedule_hook( self::QUEUE_HOOK );
		$this->assertSame( '', $this->seo_url( $event ), 'Expired cards are not served, even before cleanup.' );
		$this->assertArrayHasKey( 'error', OgCardGenerationTask::render_for_post( $event, true ), 'Force cannot render expired events.' );
		do_action( 'save_post', $event->ID, $event, true );
		$this->assertSame( array(), $this->queued() );
	}

	/**
	 * Backfill resumes by post ID and queues only events in the window.
	 */
	public function test_backfill_queues_eligible_events(): void {
		$ids = array( $this->event( 2 )->ID, $this->event( -10, -6 )->ID );
		$this->event( -8 );
		$last  = $this->event( 3 )->ID;
		$after = $ids[0] - 1;
		wp_unschedule_hook( self::QUEUE_HOOK );

		$expected = array(
			'inspected'  => 3,
			'candidates' => 2,
			'after'      => $last - 1,
		);
		$this->assertSame( $expected, backfill_cards( $after, 3, true ) );
		$this->assertSame( array(), $this->queued(), 'A dry run queues nothing.' );
		$this->assertSame( $expected, backfill_cards( $after, 3, false ) );
		$this->assertEqualSets( $ids, $this->queued() );

		$this->assertSame(
			array(
				'inspected'  => 1,
				'candidates' => 1,
				'after'      => $last,
			),
			backfill_cards( $last - 1, 3, true )
		);
	}

	/**
	 * A new card purges the cached page that still shows the fallback image.
	 */
	public function test_new_card_purges_the_cached_page(): void {
		$event = $this->event( 2 );
		$page  = extrachill_cache_file_path( extrachill_cache_key( extrachill_cache_normalize_url_identity( get_permalink( $event ) ) ), get_current_blog_id() );
		wp_mkdir_p( dirname( $page ) );
		file_put_contents( $page, 'page with the fallback image' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.

		OgCardGenerationTask::render_for_post( $event );
		$this->assertFileDoesNotExist( $page );
	}

	/**
	 * Trashing or deleting an event removes its card.
	 */
	public function test_removed_events_lose_their_card(): void {
		$removals = array(
			'wp_trash_post'  => static fn( int $id ) => wp_trash_post( $id ),
			'wp_delete_post' => static fn( int $id ) => wp_delete_post( $id, true ),
		);
		foreach ( $removals as $name => $remove ) {
			$event = $this->event( 1 );
			$card  = OgCardGenerationTask::render_for_post( $event );
			$this->assertFileExists( $card['cached_path'], $name );
			$remove( $event->ID );
			$this->assertFileDoesNotExist( $card['cached_path'], $name );
			$this->assertSame( '', get_post_meta( $event->ID, OgCardGenerationTask::META_URL, true ), $name );
			$this->assertSame( '', get_post_meta( $event->ID, OgCardGenerationTask::META_SIGNATURE, true ), $name );
		}
	}

	/**
	 * The daily sweep drops expired cards and orphans, in bounded batches.
	 */
	public function test_sweep_removes_expired_cards_and_orphans(): void {
		$expired      = $this->event( -1 );
		$expired_card = OgCardGenerationTask::render_for_post( $expired );
		$this->set_dates( $expired, -8 );

		$current = OgCardGenerationTask::render_for_post( $this->event( 2 ) );
		$this->age_file( $current['cached_path'], 2 * HOUR_IN_SECONDS );
		$grace  = OgCardGenerationTask::render_for_post( $this->event( -10, -6 ) );
		$legacy = $this->put_card_file( 'custom-legacy.png', 'legacy', 2 * HOUR_IN_SECONDS );
		update_post_meta( $this->event( 1 )->ID, OgCardGenerationTask::META_URL, 'https://old.example.test/uploads/og-cards/custom-legacy.png?ver=2' );
		$in_flight = $this->put_card_file( 'recent.png', 'render in progress' );
		$prefix    = 'b' . get_current_blog_id() . '-' . EVENT_POST_TYPE . '-';
		for ( $i = 0; $i < 251; ++$i ) {
			$this->put_card_file( $prefix . ( 900000 + $i ) . '-abcdef12.png', 'orphan', 2 * HOUR_IN_SECONDS );
		}

		$batches = array();
		add_filter(
			'query',
			static function ( $query ) use ( &$batches ) {
				if ( preg_match( '/SELECT m\.meta_value .* m\.post_id IN \(([^)]*)\)/s', $query, $matches ) ) {
					$batches[] = count( explode( ',', $matches[1] ) );
				}
				return $query;
			}
		);
		$status = OgCardRetentionTask::sweep();

		$this->assertSame( 1, $status['expired'] );
		$this->assertSame( 251, $status['orphans'] );
		$this->assertGreaterThan( 1, count( $batches ) );
		$this->assertLessThanOrEqual( 250, max( $batches ) );
		$this->assertFileDoesNotExist( $expired_card['cached_path'] );
		$this->assertSame( '', get_post_meta( $expired->ID, OgCardGenerationTask::META_URL, true ) );
		$this->assertSame( '', get_post_meta( $expired->ID, OgCardGenerationTask::META_SIGNATURE, true ) );
		$kept = array( $current['cached_path'], $grace['cached_path'], $legacy, $in_flight );
		$this->assertEqualSets( $kept, $this->card_files() );

		$this->assertSame(
			array(
				'card_count' => 4,
				'bytes'      => array_sum( array_map( 'filesize', $kept ) ),
			),
			OgCardRetentionTask::status()
		);
	}
}
