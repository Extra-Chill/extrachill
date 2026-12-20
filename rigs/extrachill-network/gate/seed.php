<?php
/**
 * Deploy-gate fixture seed (extrachill#2715).
 *
 * The pre-deploy network rig gate used to probe only each site's homepage, so
 * a fatal on a template that a homepage never renders (single event pages,
 * 2026-12-19, #2713) shipped. This seed creates one minimal, deterministic
 * fixture per key surface so the gate's deep probes (declared per site in
 * network-topology.json `probes`) have a real page to render:
 *
 * - extrachill.com: one published blog post.
 * - community.extrachill.com: one forum and one topic (bbPress posts).
 * - events.extrachill.com: one upcoming event with a venue, a city location
 *   term (usa > south-carolina > charleston) and an artist term.
 * - artist.extrachill.com: one published artist profile.
 * - extrachill.link: that artist's link page.
 * - every other site: one published page.
 *
 * The event, venue, artist profile and link-page steps follow the journey
 * seeds that already exercise them (journeys/ticket-web/seed.php and
 * journeys/fan-buys-tickets/seed.php); the bbPress settings follow
 * journeys/community-member-blocks/seed.php. Every slug here must match a
 * probe path in network-topology.json; tests/gate-probes.test.mjs enforces it.
 *
 * Every surface is seeded independently and every failure is collected, then
 * reported together: a fixture that cannot be created is itself a gate
 * failure (the release mix broke an API the network depends on), never a
 * silently skipped probe.
 *
 * @package ExtraChillNetwork
 */

const EC_GATE_PERMALINK_STRUCTURE = '/%postname%/';

/**
 * Throw on WP_Error or an empty result.
 *
 * @param mixed  $value Value to check.
 * @param string $what  Description for the error.
 * @return mixed
 */
function ec_gate_must( $value, string $what ) {
	if ( is_wp_error( $value ) ) {
		throw new RuntimeException( $what . ': ' . $value->get_error_message() );
	}
	if ( ! $value ) {
		throw new RuntimeException( $what . ': empty result' );
	}
	return $value;
}

/**
 * Resolve a rig site by domain, never by blog ID.
 *
 * @param string $domain Topology domain.
 * @return int
 */
function ec_gate_site_id( string $domain ): int {
	$sites = get_sites(
		array(
			'domain' => $domain,
			'number' => 1,
			'fields' => 'ids',
		)
	);
	if ( empty( $sites ) ) {
		throw new RuntimeException( 'no site for domain ' . $domain );
	}
	return (int) $sites[0];
}

/**
 * Pin pretty permalinks and drop cached rules on the current blog.
 *
 * Rules generated inside this switched CLI request would carry the primary
 * site's registrations, so the first real request on each site regenerates
 * them with its own plugins loaded.
 */
function ec_gate_reset_routes(): void {
	update_option( 'permalink_structure', EC_GATE_PERMALINK_STRUCTURE );
	delete_option( 'rewrite_rules' );
}

/**
 * Publish a post of a type at a slug on the current blog unless it exists.
 *
 * @param string $post_type Post type.
 * @param string $slug      Slug.
 * @param array  $postarr   Extra wp_insert_post() fields.
 * @return int
 */
function ec_gate_ensure_post( string $post_type, string $slug, array $postarr ): int {
	$existing = get_page_by_path( $slug, OBJECT, $post_type );
	if ( $existing instanceof WP_Post ) {
		return (int) $existing->ID;
	}
	return (int) ec_gate_must(
		wp_insert_post(
			array_merge(
				array(
					'post_type'   => $post_type,
					'post_status' => 'publish',
					'post_author' => 1,
					'post_name'   => $slug,
				),
				$postarr
			),
			true
		),
		"insert {$post_type} {$slug}"
	);
}

/**
 * Create (or reuse) a term by slug.
 *
 * @param string $name     Term name.
 * @param string $slug     Term slug.
 * @param string $taxonomy Taxonomy.
 * @param int    $parent   Parent term ID.
 * @return int
 */
function ec_gate_ensure_term( string $name, string $slug, string $taxonomy, int $parent = 0 ): int {
	$existing = get_term_by( 'slug', $slug, $taxonomy );
	if ( $existing ) {
		return (int) $existing->term_id;
	}
	$created = ec_gate_must(
		wp_insert_term(
			$name,
			$taxonomy,
			array(
				'slug'   => $slug,
				'parent' => $parent,
			)
		),
		"insert {$taxonomy} term {$slug}"
	);
	return (int) $created['term_id'];
}

/**
 * Run one surface's seed on a site, collecting any failure.
 *
 * @param string   $surface Surface name (evidence key).
 * @param string   $domain  Topology domain.
 * @param callable $seed    Seed callback; receives the blog ID.
 * @param array    $fixture Collected fixture evidence.
 * @param array    $errors  Collected failures.
 */
function ec_gate_seed_surface( string $surface, string $domain, callable $seed, array &$fixture, array &$errors ): void {
	$switched = false;
	try {
		$blog_id = ec_gate_site_id( $domain );
		switch_to_blog( $blog_id );
		$switched = true;
		ec_gate_reset_routes();
		$fixture[ $surface ] = $seed( $blog_id );
	} catch ( Throwable $error ) {
		$errors[ $surface ] = $domain . ': ' . get_class( $error ) . ': ' . $error->getMessage();
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

wp_set_current_user( 1 );

$ec_gate_fixture = array();
$ec_gate_errors  = array();

// A single blog post on the primary site.
ec_gate_seed_surface(
	'post',
	'extrachill.com',
	static function () {
		return ec_gate_ensure_post(
			'post',
			'gate-probe-post',
			array(
				'post_title'   => 'Gate Probe Post',
				'post_content' => "<!-- wp:paragraph -->\n<p>Deploy gate fixture post.</p>\n<!-- /wp:paragraph -->",
			)
		);
	},
	$ec_gate_fixture,
	$ec_gate_errors
);

// One plain page on every site without a richer key template.
foreach ( array( 'shop.extrachill.com', 'newsletter.extrachill.com', 'docs.extrachill.com', 'wire.extrachill.com', 'studio.extrachill.com', 'auth.extrachill.com' ) as $ec_gate_domain ) {
	ec_gate_seed_surface(
		'page@' . $ec_gate_domain,
		$ec_gate_domain,
		static function () {
			return ec_gate_ensure_post(
				'page',
				'gate-probe',
				array(
					'post_title'   => 'Gate Probe',
					'post_content' => "<!-- wp:paragraph -->\n<p>Deploy gate fixture page.</p>\n<!-- /wp:paragraph -->",
				)
			);
		},
		$ec_gate_fixture,
		$ec_gate_errors
	);
}

// A community forum topic at production's /t/<slug>/ shape. bbPress is not
// loaded in this primary-site request, so write its posts and counters
// directly; the topic template reads them on the community site's request.
ec_gate_seed_surface(
	'community-topic',
	'community.extrachill.com',
	static function () {
		update_option( '_bbp_root_slug', 'forums' );
		update_option( '_bbp_include_root', 0 );
		update_option( '_bbp_forum_slug', 'r' );
		update_option( '_bbp_topic_slug', 't' );
		// The probe blocks third-party hosts; avatar <img>s hit secure.gravatar.com and
		// Chrome logs the blocked load as a console error (Automattic/wp-codebox#2698).
		update_option( 'show_avatars', 0 );
		$now   = current_time( 'mysql' );
		$forum = ec_gate_ensure_post(
			'forum',
			'gate-probe-forum',
			array(
				'post_title'   => 'Gate Probe Forum',
				'post_content' => 'Deploy gate fixture forum.',
			)
		);
		$topic = ec_gate_ensure_post(
			'topic',
			'gate-probe-topic',
			array(
				'post_title'   => 'Gate Probe Topic',
				'post_content' => 'Deploy gate fixture topic.',
				'post_parent'  => $forum,
			)
		);
		foreach (
			array(
				'_bbp_forum_id'          => $forum,
				'_bbp_topic_id'          => $topic,
				'_bbp_last_active_id'    => $topic,
				'_bbp_last_active_time'  => $now,
				'_bbp_reply_count'       => 0,
				'_bbp_voice_count'       => 1,
				'_bbp_author_ip'         => '127.0.0.1',
			) as $key => $value
		) {
			update_post_meta( $topic, $key, $value );
		}
		foreach (
			array(
				'_bbp_forum_type'        => 'forum',
				'_bbp_status'            => 'open',
				'_bbp_topic_count'       => 1,
				'_bbp_total_topic_count' => 1,
				'_bbp_last_topic_id'     => $topic,
				'_bbp_last_active_id'    => $topic,
				'_bbp_last_active_time'  => $now,
			) as $key => $value
		) {
			update_post_meta( $forum, $key, $value );
		}
		return array(
			'forum' => $forum,
			'topic' => $topic,
		);
	},
	$ec_gate_fixture,
	$ec_gate_errors
);

// One upcoming event with a venue, a city and an artist, plus the terms'
// own archives. Mirrors journeys/ticket-web/seed.php and fan-buys-tickets.
ec_gate_seed_surface(
	'events',
	'events.extrachill.com',
	static function () {
		require_once WP_PLUGIN_DIR . '/data-machine-events/data-machine-events.php';
		require_once WP_PLUGIN_DIR . '/extrachill-events/extrachill-events.php';
		if ( ! post_type_exists( 'data_machine_events' ) ) {
			\DataMachineEvents\Core\Event_Post_Type::register();
		}
		if ( ! taxonomy_exists( 'venue' ) ) {
			\DataMachineEvents\Core\Venue_Taxonomy::register();
		}
		extrachill_events_register_taxonomies();
		foreach ( array( 'venue', 'location', 'artist' ) as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				throw new RuntimeException( "taxonomy {$taxonomy} is not registered on the events site" );
			}
		}

		$venue = ec_gate_ensure_term( 'Gate Probe Room', 'gate-probe-room', 'venue' );
		foreach ( array( 'city' => 'Charleston', 'state' => 'SC', 'country' => 'US', 'timezone' => 'America/New_York', 'address' => '1 Gate Probe Way' ) as $key => $value ) {
			update_term_meta( $venue, '_venue_' . $key, $value );
		}
		$location = 0;
		foreach ( array( array( 'United States', 'usa' ), array( 'South Carolina', 'south-carolina' ), array( 'Charleston', 'charleston' ) ) as $place ) {
			$location = ec_gate_ensure_term( $place[0], $place[1], 'location', $location );
		}
		$artist = ec_gate_ensure_term( 'Gate Probe Band', 'gate-probe-band', 'artist' );

		$date  = wp_date( 'Y-m-d', time() + 2 * DAY_IN_SECONDS );
		$attrs = wp_json_encode(
			array(
				'startDate' => $date,
				'endDate'   => $date,
				'startTime' => '20:00',
				'endTime'   => '23:00',
				'venue'     => 'Gate Probe Room',
				'performer' => 'Gate Probe Band',
			)
		);
		$event = ec_gate_ensure_post(
			'data_machine_events',
			'gate-probe-show',
			array(
				'post_title'   => 'Gate Probe Band at Gate Probe Room',
				'post_content' => "<!-- wp:data-machine-events/event-details {$attrs} -->\n<div class=\"wp-block-data-machine-events-event-details\"><p>Deploy gate fixture show.</p></div>\n<!-- /wp:data-machine-events/event-details -->",
			)
		);
		if ( function_exists( 'DataMachineEvents\\Core\\data_machine_events_sync_datetime_meta' ) ) {
			\DataMachineEvents\Core\data_machine_events_sync_datetime_meta( $event, get_post( $event ), false );
		} elseif ( function_exists( 'data_machine_events_sync_datetime_meta' ) ) {
			data_machine_events_sync_datetime_meta( $event, get_post( $event ), false );
		}
		foreach ( array( 'venue' => $venue, 'location' => $location, 'artist' => $artist ) as $taxonomy => $term ) {
			ec_gate_must( wp_set_object_terms( $event, array( $term ), $taxonomy ), "assign {$taxonomy} to event" );
		}
		return array(
			'event'    => $event,
			'venue'    => $venue,
			'location' => $location,
			'artist'   => $artist,
		);
	},
	$ec_gate_fixture,
	$ec_gate_errors
);

// One artist profile and its link page. Mirrors journeys/ticket-web/seed.php:
// the link page slug is the artist profile slug, served on extrachill.link.
ec_gate_seed_surface(
	'artist',
	'artist.extrachill.com',
	static function () {
		require_once WP_PLUGIN_DIR . '/extrachill-artist-platform/extrachill-artist-platform.php';
		extrachill_register_artist_profile_cpt();
		ec_gate_must( extrachill_artist_platform_boot_link_pages_runtime(), 'boot the link pages runtime' );
		require_once WP_PLUGIN_DIR . '/extrachill-artist-platform/inc/core/filters/create.php';
		require_once WP_PLUGIN_DIR . '/extrachill-artist-platform/inc/core/filters/social-icons.php';
		$profile   = ec_gate_ensure_post(
			'artist_profile',
			'gate-probe-band',
			array(
				'post_title'   => 'Gate Probe Band',
				'post_content' => 'Deploy gate fixture artist.',
			)
		);
		$link_page = (int) ec_gate_must( ec_create_link_page( $profile ), 'create the artist link page' );
		$link_url  = (string) ec_gate_must( ec_get_link_page_public_url( $link_page ), 'resolve the link page URL' );
		$link_path = (string) wp_parse_url( $link_url, PHP_URL_PATH );
		if ( '/gate-probe-band/' !== $link_path ) {
			throw new RuntimeException( 'link page resolved to ' . $link_url . ', not the declared /gate-probe-band/ probe path' );
		}
		return array(
			'profile'   => $profile,
			'link_page' => $link_page,
			'link_url'  => $link_url,
		);
	},
	$ec_gate_fixture,
	$ec_gate_errors
);

// The link page is stored and served from extrachill.link; its routes must
// regenerate there as well.
ec_gate_seed_surface(
	'link-routes',
	'extrachill.link',
	static function ( $blog_id ) {
		return $blog_id;
	},
	$ec_gate_fixture,
	$ec_gate_errors
);

update_site_option( 'ec_rig_gate_fixture', $ec_gate_fixture );

if ( ! empty( $ec_gate_errors ) ) {
	$ec_gate_lines = array();
	foreach ( $ec_gate_errors as $ec_gate_surface => $ec_gate_message ) {
		$ec_gate_lines[] = $ec_gate_surface . ' (' . $ec_gate_message . ')';
	}
	throw new RuntimeException( 'extrachill-network: gate fixture seed failed for ' . implode( '; ', $ec_gate_lines ) );
}

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Machine-readable fixture evidence.
printf( "EXTRACHILL_GATE_FIXTURE:%s\n", base64_encode( (string) wp_json_encode( $ec_gate_fixture ) ) );
