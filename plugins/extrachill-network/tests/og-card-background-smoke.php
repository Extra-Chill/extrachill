<?php
/** Standalone lifecycle regression tests for #1795. */
namespace DataMachine\Core {
	class PluginSettings {
		public static function get( $key, $default ) { return $GLOBALS['background_enabled'] ?? $default; }
	}
}
namespace DataMachine\Engine\Tasks {
	class TaskScheduler {
		public static function schedule( $type, $params ) {
			$GLOBALS['background_jobs'][] = array( $type, $params );
			return count( $GLOBALS['background_jobs'] );
		}
	}
}
namespace {
	// Reuse the cache unit fixture, including an ability that rejects callers.
	require __DIR__ . '/og-card-content-addressed-cache-smoke.php';
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { add_filter( $hook, $callback, $priority, $accepted_args ); }
	function do_action( $hook, ...$args ) {
		foreach ( $GLOBALS['og_smoke_filters'][ $hook ] ?? array() as list( $callback, $accepted_args ) ) {
			$callback( ...array_slice( $args, 0, $accepted_args ) );
		}
	}
	function get_post( $id ) { return $GLOBALS['background_posts'][ $id ] ?? null; }
	function wp_timezone() { return new DateTimeZone( 'America/New_York' ); }
	function wp_cache_supports( $feature ) { return 'flush_runtime' === $feature; }
	function wp_cache_flush_runtime() {}
	function datamachine_get_event_dates( $id ) { return $GLOBALS['background_dates'][ $id ] ?? null; }
	function get_permalink( $id ) { return 'https://example.test/event/' . $id; }
	function extrachill_cache_delete_url( $url, $blog_id = 0 ) { $GLOBALS['background_purged'][] = $url; }
	class WP_CLI {
		public static $commands = array();
		public static $output;
		public static function add_command( $name, $callback ) { self::$commands[ $name ] = $callback; }
		public static function success( $message ) { self::$output = $message; }
		public static function line( $message ) { self::$output = $message; }
	}

	class OgCardSmokeDatabase {
		public $posts = 'wp_posts';
		public $postmeta = 'wp_postmeta';
		public $last_error = '';
		public $owner_batches = array();
		public function prepare( $sql, ...$args ) { return array( $sql, is_array( $args[0] ) ? $args[0] : $args ); }
		public function esc_like( $value ) { return $value; }
		public function get_col( $query ) {
			list( $sql, $args ) = $query;
			$posts = $GLOBALS['background_posts'];
			$meta  = $GLOBALS['og_smoke_post_meta'];
			if ( str_contains( $sql, 'SELECT m.meta_value' ) ) {
				$key = array_shift( $args );
				$this->owner_batches[] = count( $args );
				$urls = array();
				foreach ( $posts as $id => $post ) {
					$url = $meta[ $id ][ $key ] ?? '';
					foreach ( $args as $arg ) {
						if ( $id === $arg || ( is_string( $arg ) && str_ends_with( $url, substr( $arg, 1 ) ) ) ) {
							$urls[] = $url;
							break;
						}
					}
				}
				return $urls;
			}
			$limit = array_pop( $args );
			$after = array_pop( $args );
			$type  = array_shift( $args );
			$ids   = array();
			foreach ( $posts as $id => $post ) {
				if ( $id > $after && $type === $post->post_type && ( str_contains( $sql, 'DISTINCT' ) ? array_intersect_key( $meta[ $id ] ?? array(), array_flip( $args ) ) : 'publish' === $post->post_status ) ) {
					$ids[] = $id;
				}
			}
			sort( $ids );
			return array_slice( $ids, 0, $limit );
		}
	}
	function wp_is_post_autosave( $id ) { return false; }
	function wp_is_post_revision( $id ) { return false; }
	function has_post_thumbnail( $id ) { return false; }
	function wp_next_scheduled( $hook, $args ) { return $GLOBALS['background_events'][ $args[0] ] ?? false; }
	function wp_schedule_single_event( $time, $hook, $args ) { $GLOBALS['background_events'][ $args[0] ] = $time; }

	require dirname( __DIR__ ) . '/inc/og-cards/og-cards.php';
	$post = new WP_Post( 888001, 'og_smoke_test' );
	$GLOBALS['background_events'] = array();
	$GLOBALS['background_jobs'] = array();
	$post->post_status = 'draft';
	$GLOBALS['background_posts'] = array( $post->ID => $post );
	do_action( 'save_post', $post->ID );
	og_smoke_assert_same( false, wp_next_scheduled( '', array( $post->ID ) ), 'Drafts do not queue.' );
	$post->post_status = 'publish';
	$calls = $GLOBALS['og_smoke_render_calls'];
	do_action( 'save_post', $post->ID );
	do_action( 'updated_post_meta', 1, $post->ID, 'event_date' );
	og_smoke_assert_same( 1, count( $GLOBALS['background_events'] ), 'Publish and metadata updates coalesce.' );
	og_smoke_assert_same( $calls, $GLOBALS['og_smoke_render_calls'], 'Saving never renders.' );
	og_smoke_assert_same( '', apply_filters( 'extrachill_seo_singular_og_image_url', '', $post ), 'Cache miss does not render.' );
	do_action( 'extrachill_generate_og_card', $post->ID );
	og_smoke_assert_same( array( 'og_card_generation', array( 'post_id' => $post->ID ) ), $GLOBALS['background_jobs'][0], 'Background callback schedules the SystemTask.' );
	$result = \ExtraChillNetwork\OgCards\OgCardGenerationTask::render_for_post( $post );
	$calls = $GLOBALS['og_smoke_render_calls'];
	og_smoke_assert_same( $result['cached_url'], apply_filters( 'extrachill_seo_singular_og_image_url', '', $post ), 'Anonymous SEO filter serves cached URL.' );
	og_smoke_assert_same( 'earlier', apply_filters( 'extrachill_seo_singular_og_image_url', 'earlier', $post ), 'Earlier filters retain precedence.' );
	do_action( 'extrachill_generate_og_card', $post->ID );
	og_smoke_assert_same( 1, count( $GLOBALS['background_jobs'] ), 'Current cards do not schedule another job.' );
	$GLOBALS['og_smoke_event_name'] = 'Changed after publish';
	og_smoke_assert_same( '', apply_filters( 'extrachill_seo_singular_og_image_url', '', $post ), 'Stale cards are not served.' );
	og_smoke_assert_same( $calls, $GLOBALS['og_smoke_render_calls'], 'Neither cache hits nor stale reads render.' );
	$wp_post_type = \ExtraChillNetwork\OgCards\EVENT_POST_TYPE;
	$generation   = \ExtraChillNetwork\OgCards\OgCardGenerationTask::class;
	$retention    = \ExtraChillNetwork\OgCards\OgCardRetentionTask::class;
	$wpdb         = new OgCardSmokeDatabase();
	$now          = time();
	$datetime     = static fn ( $days ) => wp_date_for_og_test( $now + $days * 86400 );
	function wp_date_for_og_test( $timestamp ) {
		return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
	}
	$add_event = static function ( $id, $start, $end ) use ( $wp_post_type ) {
		$event = new WP_Post( $id, $wp_post_type );
		$event->post_title = 'Event ' . $id;
		$GLOBALS['background_posts'][ $id ] = $event;
		$GLOBALS['background_dates'][ $id ] = (object) array( 'start_datetime' => $start, 'end_datetime' => $end );
		return $event;
	};
	$upcoming = $add_event( 901, $datetime( 2 ), null );
	$grace    = $add_event( 902, $datetime( -10 ), $datetime( -6 ) );
	$expired  = $add_event( 903, $datetime( -1 ), '' );
	$schedule = apply_filters( 'datamachine_recurring_schedules', array() );
	og_smoke_assert_same( 'daily', $schedule[ $retention::TYPE ]['interval'], 'Retention is scheduled daily.' );
	og_smoke_assert_same( false, ( new $generation() )->requiresAgentContext(), 'Generation does not need an agent identity.' );
	og_smoke_assert_same( true, \ExtraChillNetwork\OgCards\event_in_card_window( 901, $now ), 'Upcoming event is eligible.' );
	og_smoke_assert_same( true, \ExtraChillNetwork\OgCards\event_in_card_window( 902, $now ), 'End date takes precedence over start date.' );
	$GLOBALS['background_dates'][903]->start_datetime = $datetime( -7 );
	og_smoke_assert_same( true, \ExtraChillNetwork\OgCards\event_in_card_window( 903, $now ), 'Exactly seven days old is still eligible.' );
	$GLOBALS['background_dates'][903]->start_datetime = $datetime( -1 );

	$expired_card = $generation::render_for_post( $expired );
	$GLOBALS['background_dates'][903]->start_datetime = $datetime( -8 );
	og_smoke_assert_same( false, \ExtraChillNetwork\OgCards\event_in_card_window( 903, $now ), 'Outside grace window is ineligible, using start when end is empty.' );
	og_smoke_assert_same( '', apply_filters( 'extrachill_seo_singular_og_image_url', '', $expired ), 'Expired card is not served even before cleanup.' );
	og_smoke_assert_true( isset( $generation::render_for_post( $expired, true )['error'] ), 'Force cannot render expired events.' );
	$GLOBALS['background_events'] = array();
	do_action( 'save_post', 903 );
	og_smoke_assert_same( array(), $GLOBALS['background_events'], 'Expired dates do not queue new work.' );

	require dirname( __DIR__ ) . '/inc/og-cards/backfill-command.php';
	WP_CLI::$commands['extrachill og-cards backfill']( array(), array( 'dry-run' => true ) );
	og_smoke_assert_true( str_contains( WP_CLI::$output, 'Inspected 3; candidates 2' ), 'Backfill includes upcoming and grace events only.' );
	og_smoke_assert_same( array(), $GLOBALS['background_events'], 'Dry run does not queue work.' );
	$current_card = $generation::render_for_post( $upcoming );
	$grace_card   = $generation::render_for_post( $grace );
	og_smoke_assert_true( in_array( get_permalink( 901 ), $GLOBALS['background_purged'], true ), 'A new card purges page HTML containing the fallback.' );
	og_smoke_assert_same( $grace_card['cached_url'], apply_filters( 'extrachill_seo_singular_og_image_url', '', $grace ), 'Recent cards still serve.' );

	foreach ( array( 'before_delete_post', 'trashed_post' ) as $hook ) {
		$event = $add_event( 904, $datetime( 1 ), null );
		$file  = $generation::render_for_post( $event );
		do_action( $hook, 904 );
		og_smoke_assert_same( false, file_exists( $file['cached_path'] ), "$hook removes the file." );
		og_smoke_assert_same( array(), $GLOBALS['og_smoke_post_meta'][904], "$hook removes both meta keys." );
	}

	$bucket = dirname( $current_card['cached_path'] );
	$legacy = $bucket . '/custom-legacy.png';
	file_put_contents( $legacy, 'legacy' );
	update_post_meta( 904, $generation::META_URL, 'https://old.example.test/uploads/og-cards/' . basename( $legacy ) );
	touch( $legacy, $now - 7200 );
	touch( $current_card['cached_path'], $now - 7200 );
	$recent_orphan = $bucket . '/recent.png';
	file_put_contents( $recent_orphan, 'render in progress' );
	for ( $i = 1000; $i <= 1250; ++$i ) {
		$orphan = $bucket . "/b7-data_machine_events-{$i}-abcdef12.png";
		file_put_contents( $orphan, 'orphan' );
		touch( $orphan, $now - 7200 );
	}
	$status = $retention::sweep();
	og_smoke_assert_same( 1, $status['expired'], 'Sweep clears expired metadata.' );
	og_smoke_assert_same( 251, $status['orphans'], 'Sweep removes unreferenced cards across multiple batches.' );
	og_smoke_assert_true( max( $wpdb->owner_batches ) <= 250 && count( $wpdb->owner_batches ) > 1, 'Orphan lookups have a bounded batch size.' );
	og_smoke_assert_same( false, file_exists( $expired_card['cached_path'] ), 'Sweep deletes expired card file.' );
	og_smoke_assert_same( array(), $GLOBALS['og_smoke_post_meta'][903], 'Sweep deletes both expired meta keys.' );
	foreach ( array( $current_card['cached_path'], $grace_card['cached_path'], $legacy, $recent_orphan ) as $kept ) {
		og_smoke_assert_true( file_exists( $kept ), 'Referenced or in-flight asset survives cleanup: ' . basename( $kept ) );
	}
	WP_CLI::$commands['extrachill og-cards status']();
	$files = glob( $bucket . '/*.png' );
	og_smoke_assert_same( array( 'card_count' => count( $files ), 'bytes' => array_sum( array_map( 'filesize', $files ) ) ), json_decode( WP_CLI::$output, true ), 'CLI reports actual count and bytes.' );
	echo "OG card background and retention tests passed.\n";
}
