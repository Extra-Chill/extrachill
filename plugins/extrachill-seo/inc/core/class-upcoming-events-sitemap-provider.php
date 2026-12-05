<?php
/**
 * Sitemap provider for the upcoming events discovery lane.
 *
 * @package ExtraChill\SEO
 */

namespace ExtraChill\SEO\Core;

use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Blocks\Calendar\Query\UpcomingFilter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reuse core's query defaults and all event sitemap exclusions.
 */
class EC_Sitemaps_Upcoming_Provider extends \WP_Sitemaps_Posts {
	/**
	 * Provider name and object type. Letters only: core's rewrite
	 * (^wp-sitemap-([a-z]+?)-...) captures the provider as [a-z]+, so a
	 * hyphenated name would be split and every child sitemap would 404.
	 */
	const PROVIDER_NAME = 'upcoming';
	/** Transient holding the index snapshot (page count + per-page lastmod). */
	const SNAPSHOT_KEY = 'ec_seo_upcoming_sitemap_index';
	/** Cron hook that recomputes the snapshot. */
	const REFRESH_HOOK = 'ec_seo_refresh_upcoming_sitemap_index';
	/** Args distinguishing a queued (debounced) refresh from the hourly one. */
	const REFRESH_SOON_ARGS = array( 'soon' );
	/** Seconds a snapshot is fresh; the hourly refresh keeps it current. */
	const FRESH_FOR = 3600;
	/** Safety expiry so a dead cron cannot pin an old count forever. */
	const SNAPSHOT_TTL = 86400;
	/** Debounce window for event-change refreshes. */
	const REFRESH_DELAY = 60;

	/** Constructor. */
	public function __construct() {
		$this->name        = self::PROVIDER_NAME;
		$this->object_type = self::PROVIDER_NAME;
	}

	/** @return bool Whether the owning event date API is available. */
	public function is_available() {
		return class_exists( EventDatesTable::class ) && class_exists( UpcomingFilter::class );
	}

	/** @return array Query arguments, also shared with the index aggregate. */
	public function event_query_args( $page, $upcoming = true ) {
		$args          = parent::get_posts_query_args( 'data_machine_events' );
		$args['paged'] = max( 1, (int) $page );
		if ( $upcoming ) {
			$args['ec_seo_upcoming_sitemap'] = true;
			$args['suppress_filters']        = false;
			$args['orderby']                 = array(
				'modified' => 'DESC',
				'ID'       => 'DESC',
			);
		}
		return $args;
	}

	/** @return array[] URLs in newest-modified-first order, with a stable ID tie-break. */
	public function get_url_list( $page_num, $object_subtype = '' ) {
		if ( ! $this->is_available() ) {
			return array();
		}
		$query = new \WP_Query( $this->event_query_args( $page_num ) );
		$urls  = array();
		foreach ( $query->posts as $post ) {
			// Default fields return WP_Post objects; skip anything else.
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$urls[] = array(
				'loc'     => get_permalink( $post ),
				'lastmod' => ec_seo_sitemap_gmt_lastmod( $post->post_modified_gmt ),
			);
		}
		return $urls;
	}

	/**
	 * Page count for the index, served from a cached snapshot.
	 *
	 * The exact count needs the recurring-window ROW_NUMBER() over every upcoming
	 * date (tens of seconds at production volume), so the index never runs it
	 * while a snapshot exists. Stale snapshots are still served and refreshed by
	 * cron; only a missing snapshot (first hit / cache flush) computes inline.
	 *
	 * @return int Page count using exactly the URL query's membership.
	 */
	public function get_max_num_pages( $object_subtype = '' ) {
		if ( ! $this->is_available() ) {
			return 0;
		}
		$snapshot = self::get_snapshot();
		if ( null === $snapshot ) {
			return (int) $this->refresh_snapshot()['pages'];
		}
		if ( (int) $snapshot['fresh_until'] < time() ) {
			self::schedule_refresh();
		}
		return (int) $snapshot['pages'];
	}

	/** @return int Exact page count; runs the full-membership found-rows query. */
	public function count_max_num_pages() {
		$args                  = $this->event_query_args( 1 );
		$args['fields']        = 'ids';
		$args['no_found_rows'] = false;
		$query                 = new \WP_Query( $args );
		return (int) $query->max_num_pages;
	}

	/**
	 * Recompute and store the page count and each page's index lastmod.
	 *
	 * @return array{pages:int,lastmods:array<int,string|null>,fresh_until:int}
	 */
	public function refresh_snapshot() {
		$pages    = $this->count_max_num_pages();
		$lastmods = array();
		for ( $page = 1; $page <= $pages; $page++ ) {
			$lastmods[ $page ] = ec_seo_event_sitemap_page_lastmod( $page, true );
		}
		$snapshot = array(
			'pages'       => $pages,
			'lastmods'    => $lastmods,
			'fresh_until' => time() + self::FRESH_FOR,
		);
		set_transient( self::SNAPSHOT_KEY, $snapshot, self::SNAPSHOT_TTL );
		return $snapshot;
	}

	/** @return array|null Cached snapshot, or null when none is stored. */
	public static function get_snapshot() {
		$snapshot = get_transient( self::SNAPSHOT_KEY );
		return is_array( $snapshot ) && isset( $snapshot['pages'], $snapshot['fresh_until'] ) ? $snapshot : null;
	}

	/** Mark the snapshot stale (still served) and queue an async refresh. */
	public static function invalidate() {
		$snapshot = self::get_snapshot();
		if ( null !== $snapshot ) {
			$snapshot['fresh_until'] = 0;
			set_transient( self::SNAPSHOT_KEY, $snapshot, self::SNAPSHOT_TTL );
		}
		self::schedule_refresh();
	}

	/** Queue one debounced refresh; bursts of event saves share it. */
	public static function schedule_refresh() {
		if ( ! wp_next_scheduled( self::REFRESH_HOOK, self::REFRESH_SOON_ARGS ) ) {
			wp_schedule_single_event( time() + self::REFRESH_DELAY, self::REFRESH_HOOK, self::REFRESH_SOON_ARGS );
		}
	}

	/** @return array No subtypes: this provider contains only upcoming events. */
	public function get_object_subtypes() {
		return array();
	}
}
