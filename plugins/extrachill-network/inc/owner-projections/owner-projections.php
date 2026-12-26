<?php
/**
 * Owner-published activity projections.
 *
 * Page renders never make cross-site HTTP requests for activity panels. The
 * site that owns the data builds the projection in its own runtime, with its
 * own plugins loaded, and stores it in its own blog's transients. Any other
 * site reads it in-process with switch_to_blog() + get_transient(), the same
 * way the badge counts work (see inc/cache/badge-count-warmer.php and
 * extrachill_get_events_count_from_bulk_cache()).
 *
 * Projections registered here:
 * - `events-artist-activity` (owner: events). The
 *   `data-machine-events/events-by-term` result for one artist
 *   (`taxonomy=artist`, `scope=all`, `limit=4`). Its upcoming and past rows
 *   become the envelope's `items`.
 * - `community-recent-activity` (owner: community). The
 *   `extrachill/community-recent-public-activity` result, artist-scoped
 *   (`artist_slug`, `limit=4`) or the unscoped feed (`limit=5`, `limit=3`, or
 *   any `activity_types` variant).
 * - `wire-recent-activity` (owner: wire). The
 *   `extrachill-news-wire/get-recent-activity` result (`limit=4` on the blog
 *   homepage).
 *
 * Every stored value is the envelope consumers already validate:
 * `array( 'schema_version' => '1', 'items' => array( ... ) )`.
 *
 * Lifecycle:
 * - Consumers call ec_get_owner_projection(). A hit returns the envelope. A
 *   cold miss returns null, so the panel renders its empty state, and adds
 *   the key to one bounded pending set in the owner blog's transients. It
 *   never blocks on HTTP and never writes a cron entry per key.
 * - One argument-less drain event per owner blog builds pending keys in
 *   batches through the owner's ability, writes them, records their inputs in
 *   the owner's registry of active keys, and reschedules itself while keys
 *   remain.
 * - Owner change hooks (inc/owner-projections/change-hooks.php) add keys to
 *   the same pending set.
 * - An hourly backstop on each owner blog rebuilds every registered key.
 *
 * @package ExtraChillNetwork
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Envelope schema version consumers accept. */
const EC_OWNER_PROJECTION_SCHEMA_VERSION = '1';

/** Seconds a built projection stays stored. Longer than the hourly backstop. */
const EC_OWNER_PROJECTION_TTL = 10800;

/** Seconds a failed build is stored as an empty projection. */
const EC_OWNER_PROJECTION_FAILURE_TTL = 600;

/** Argument-less single-event hook that drains an owner blog's pending set. */
const EC_OWNER_PROJECTION_DRAIN_HOOK = 'ec_drain_owner_projections';

/** Owner-blog transient holding the keys waiting for a build. */
const EC_OWNER_PROJECTION_PENDING_TRANSIENT = 'ec_owner_projection_pending';

/** Maximum keys held in one owner blog's pending set. */
const EC_OWNER_PROJECTION_PENDING_MAX = 200;

/** Maximum pending keys one drain run builds. */
const EC_OWNER_PROJECTION_DRAIN_BATCH = 50;

/** Seconds the pending set stays stored. */
const EC_OWNER_PROJECTION_PENDING_TTL = 86400;

/** Single-event hook that rebuilds every registered key of one projection. */
const EC_OWNER_PROJECTION_REBUILD_HOOK = 'ec_rebuild_owner_projection';

/** Recurring backstop hook on owner blogs. */
const EC_OWNER_PROJECTION_BACKSTOP_HOOK = 'ec_owner_projection_backstop';

/** Owner-blog option listing the active keys the backstop rebuilds. */
const EC_OWNER_PROJECTION_REGISTRY_OPTION = 'ec_owner_projection_registry';

/** Maximum active keys kept per owner blog. */
const EC_OWNER_PROJECTION_REGISTRY_MAX = 500;

/**
 * Projection definitions.
 *
 * Each definition names its owner site, the owner ability that builds it, a
 * normalizer that turns consumer input into the canonical ability input (or
 * null when the input is not acceptable), and an envelope builder.
 *
 * @return array<string,array{site_key:string,ability:string,normalize:callable,envelope:callable,seeds:array}>
 */
function ec_owner_projection_definitions() {
	$definitions = array(
		'events-artist-activity'    => array(
			'site_key'  => 'events',
			'ability'   => 'data-machine-events/events-by-term',
			'normalize' => 'ec_owner_projection_normalize_events_artist_input',
			'envelope'  => 'ec_owner_projection_events_envelope',
			'seeds'     => array(),
		),
		'community-recent-activity' => array(
			'site_key'  => 'community',
			'ability'   => 'extrachill/community-recent-public-activity',
			'normalize' => 'ec_owner_projection_normalize_community_input',
			'envelope'  => 'ec_owner_projection_own_envelope',
			'seeds'     => array(
				array( 'limit' => 5 ),
				array( 'limit' => 3 ),
			),
		),
		'wire-recent-activity'      => array(
			'site_key'  => 'wire',
			'ability'   => 'extrachill-news-wire/get-recent-activity',
			'normalize' => 'ec_owner_projection_normalize_wire_input',
			'envelope'  => 'ec_owner_projection_own_envelope',
			'seeds'     => array(
				array( 'limit' => 4 ),
			),
		),
	);

	return function_exists( 'apply_filters' ) ? (array) apply_filters( 'ec_owner_projection_definitions', $definitions ) : $definitions;
}

/**
 * Return one projection definition.
 *
 * @param string $name Projection name.
 * @return array|null Definition, or null when unknown.
 */
function ec_owner_projection_definition( $name ) {
	$definitions = ec_owner_projection_definitions();
	return $definitions[ $name ] ?? null;
}

/**
 * Normalize an artist events request.
 *
 * @param array $input Consumer input; `term_slug` is required.
 * @return array|null Canonical ability input.
 */
function ec_owner_projection_normalize_events_artist_input( array $input ) {
	$slug = isset( $input['term_slug'] ) ? strtolower( (string) $input['term_slug'] ) : '';
	if ( '' === $slug || 200 < strlen( $slug ) || ! preg_match( '/^[a-z0-9%_-]+$/', $slug ) ) {
		return null;
	}

	return array(
		'taxonomy'  => 'artist',
		'term_slug' => $slug,
		'scope'     => 'all',
		'limit'     => max( 1, min( 20, (int) ( $input['limit'] ?? 4 ) ) ),
	);
}

/**
 * Normalize a community activity request.
 *
 * Mirrors the owner ability's input schema so a stored key is always one the
 * owner accepts.
 *
 * @param array $input Consumer input.
 * @return array|null Canonical ability input.
 */
function ec_owner_projection_normalize_community_input( array $input ) {
	$normalized = array( 'limit' => max( 1, min( 20, (int) ( $input['limit'] ?? 5 ) ) ) );

	if ( isset( $input['artist_slug'] ) ) {
		$slug = (string) $input['artist_slug'];
		if ( 200 < strlen( $slug ) || ! preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug ) ) {
			return null;
		}
		$normalized['artist_slug'] = $slug;
	}

	if ( isset( $input['activity_types'] ) ) {
		$types = array_values( array_unique( array_map( 'strval', (array) $input['activity_types'] ) ) );
		if ( array() !== array_diff( $types, array( 'discussion', 'reply', 'comment' ) ) ) {
			return null;
		}
		$normalized['activity_types'] = $types;
	}

	return $normalized;
}

/**
 * Normalize a News Wire activity request.
 *
 * @param array $input Consumer input.
 * @return array Canonical ability input.
 */
function ec_owner_projection_normalize_wire_input( array $input ) {
	return array( 'limit' => max( 1, min( 20, (int) ( $input['limit'] ?? 4 ) ) ) );
}

/**
 * Wrap an events-by-term result in the versioned envelope.
 *
 * @param mixed $result Ability result.
 * @return array|null Envelope.
 */
function ec_owner_projection_events_envelope( $result ) {
	if ( ! is_array( $result ) ) {
		return null;
	}

	$rows  = array_merge(
		isset( $result['upcoming'] ) && is_array( $result['upcoming'] ) ? $result['upcoming'] : array(),
		isset( $result['past'] ) && is_array( $result['past'] ) ? $result['past'] : array()
	);
	$items = array_values(
		array_filter(
			$rows,
			static function ( $row ) {
				return is_array( $row );
			}
		)
	);

	return array(
		'schema_version' => EC_OWNER_PROJECTION_SCHEMA_VERSION,
		'items'          => $items,
	);
}

/**
 * Keep the envelope of an ability that already returns one.
 *
 * @param mixed $result Ability result.
 * @return array|null Envelope.
 */
function ec_owner_projection_own_envelope( $result ) {
	return ec_is_owner_projection( $result ) ? $result : null;
}

/**
 * Whether a value is a version-one projection envelope.
 *
 * @param mixed $value Stored value.
 * @return bool
 */
function ec_is_owner_projection( $value ) {
	return is_array( $value )
		&& array( 'schema_version', 'items' ) === array_keys( $value )
		&& EC_OWNER_PROJECTION_SCHEMA_VERSION === $value['schema_version']
		&& is_array( $value['items'] );
}

/**
 * Transient key for one projection input.
 *
 * Artist-scoped inputs get one key per artist slug.
 *
 * @param string $name  Projection name.
 * @param array  $input Canonical ability input.
 * @return string Transient key.
 */
function ec_owner_projection_key( $name, array $input ) {
	return 'ec_owner_proj_' . md5( (string) $name . '|' . (string) wp_json_encode( $input ) );
}

/**
 * Read a projection stored by its owner, in-process.
 *
 * @param string $site_key Owner site key.
 * @param string $key      Transient key.
 * @return array|null Envelope, or null on a miss or an invalid value.
 */
function ec_read_owner_projection( string $site_key, string $key ) {
	$value = ec_owner_projection_on_blog( $site_key, static fn() => get_transient( $key ), null );

	return ec_is_owner_projection( $value ) ? $value : null;
}

/**
 * Read a projection for a consumer.
 *
 * A cold miss queues an owner-side refresh, keeps the current page out of the
 * page cache, and returns null. Nothing here makes an HTTP request.
 *
 * @param string $name  Projection name.
 * @param array  $input Consumer input.
 * @return array|null Envelope, or null on a miss.
 */
function ec_get_owner_projection( $name, array $input ) {
	$definition = ec_owner_projection_definition( $name );
	if ( null === $definition ) {
		return null;
	}

	$normalized = call_user_func( $definition['normalize'], $input );
	if ( ! is_array( $normalized ) ) {
		return null;
	}

	$projection = ec_read_owner_projection( $definition['site_key'], ec_owner_projection_key( $name, $normalized ) );
	if ( null === $projection ) {
		ec_schedule_owner_projection_refresh( $name, $normalized );

		// The page renders an empty panel now; storing it would keep it empty long after the build.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared page-cache convention.
		}
	}

	return $projection;
}

/**
 * Schedule a single event in an owner blog's cron.
 *
 * @param string $site_key Owner site key.
 * @param string $hook     Event hook.
 * @param array  $args     Event arguments.
 * @param int    $delay    Seconds before the event runs. A delay coalesces bursts.
 * @return bool True when the event is pending.
 */
function ec_schedule_owner_projection_event( $site_key, $hook, array $args, $delay = 0 ) {
	return ec_owner_projection_on_blog(
		$site_key,
		static function () use ( $hook, $args, $delay ) {
			if ( false !== wp_next_scheduled( $hook, array_values( $args ) ) ) {
				return true;
			}
			return true === wp_schedule_single_event( time() + max( 0, (int) $delay ), $hook, array_values( $args ) );
		}
	);
}

/**
 * Run a callback on a site's blog, restoring the blog context afterwards.
 *
 * @param string   $site_key Site key.
 * @param callable $callback Callback.
 * @param mixed    $fallback Value returned when the site is unknown.
 * @return mixed Callback result.
 */
function ec_owner_projection_on_blog( $site_key, callable $callback, $fallback = false ) {
	$blog_id = (int) ec_get_blog_id( $site_key );
	if ( 0 >= $blog_id ) {
		return $fallback;
	}

	$switched = false;
	if ( (int) get_current_blog_id() !== $blog_id ) {
		switch_to_blog( $blog_id );
		$switched = true;
	}

	try {
		return $callback();
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/**
 * The current blog's pending set.
 *
 * @phpstan-impure
 * @return array<string,array{name:string,input:array}> Pending entries keyed by projection key.
 */
function ec_owner_projection_pending() {
	$pending = get_transient( EC_OWNER_PROJECTION_PENDING_TRANSIENT );
	return is_array( $pending ) ? $pending : array();
}

/**
 * Queue the current blog's drain event unless one is already queued.
 *
 * The drain takes no arguments, so the cron array holds at most one drain
 * entry per owner blog however many keys are pending.
 *
 * @return bool True when a drain is queued.
 */
function ec_owner_projection_ensure_drain() {
	if ( false !== wp_next_scheduled( EC_OWNER_PROJECTION_DRAIN_HOOK ) ) {
		return true;
	}

	return true === wp_schedule_single_event( time(), EC_OWNER_PROJECTION_DRAIN_HOOK );
}

/**
 * Queue an owner-side rebuild of one projection key.
 *
 * Adds `[name, normalized input]` to the owner blog's pending set, keyed by
 * the projection key, and makes sure the owner's single drain event is
 * queued. A key already pending, or a full set (EC_OWNER_PROJECTION_PENDING_MAX),
 * writes nothing.
 *
 * @param string $name  Projection name.
 * @param array  $input Consumer input.
 * @return bool True when the key is pending.
 */
function ec_schedule_owner_projection_refresh( $name, array $input ) {
	$definition = ec_owner_projection_definition( $name );
	$normalized = null === $definition ? null : call_user_func( $definition['normalize'], $input );
	if ( ! is_array( $normalized ) ) {
		return false;
	}

	$name = (string) $name;
	$key  = ec_owner_projection_key( $name, $normalized );

	return ec_owner_projection_on_blog(
		$definition['site_key'],
		static function () use ( $name, $normalized, $key ) {
			$pending = ec_owner_projection_pending();
			if ( isset( $pending[ $key ] ) ) {
				ec_owner_projection_ensure_drain();
				return true;
			}

			if ( EC_OWNER_PROJECTION_PENDING_MAX <= count( $pending ) ) {
				ec_owner_projection_ensure_drain();
				return false;
			}

			$pending[ $key ] = array(
				'name'  => $name,
				'input' => $normalized,
			);
			set_transient( EC_OWNER_PROJECTION_PENDING_TRANSIENT, $pending, EC_OWNER_PROJECTION_PENDING_TTL );
			ec_owner_projection_ensure_drain();

			return true;
		}
	);
}

/**
 * Drain the current blog's pending set.
 *
 * Builds up to EC_OWNER_PROJECTION_DRAIN_BATCH pending keys, writes the rest
 * back, and queues another drain while keys remain.
 *
 * @return int Keys built.
 */
function ec_drain_owner_projections() {
	$pending = ec_owner_projection_pending();
	if ( array() === $pending ) {
		return 0;
	}

	$batch     = array_slice( $pending, 0, EC_OWNER_PROJECTION_DRAIN_BATCH, true );
	$remainder = array_slice( $pending, EC_OWNER_PROJECTION_DRAIN_BATCH, null, true );
	if ( array() === $remainder ) {
		delete_transient( EC_OWNER_PROJECTION_PENDING_TRANSIENT );
	} else {
		set_transient( EC_OWNER_PROJECTION_PENDING_TRANSIENT, $remainder, EC_OWNER_PROJECTION_PENDING_TTL );
	}

	$built = 0;
	foreach ( $batch as $entry ) {
		if ( null !== ec_build_owner_projection( $entry['name'], $entry['input'] ) ) {
			++$built;
		}
	}

	// Keys queued while this batch built are drained too.
	if ( array() !== ec_owner_projection_pending() ) {
		ec_owner_projection_ensure_drain();
	}

	return $built;
}

/**
 * Schedule an owner-side rebuild of every registered key of a projection.
 *
 * @param string $name Projection name.
 * @return bool True when a rebuild is pending.
 */
function ec_schedule_owner_projection_rebuild( $name ) {
	$definition = ec_owner_projection_definition( $name );
	if ( null === $definition ) {
		return false;
	}

	return ec_schedule_owner_projection_event( $definition['site_key'], EC_OWNER_PROJECTION_REBUILD_HOOK, array( (string) $name ), 60 );
}

/**
 * Whether the current blog owns a projection.
 *
 * @param array $definition Projection definition.
 * @return bool
 */
function ec_owner_projection_is_owner_blog( array $definition ) {
	$blog_id = (int) ec_get_blog_id( $definition['site_key'] );
	return 0 < $blog_id && (int) get_current_blog_id() === $blog_id;
}

/**
 * Build and store one projection in its owner's runtime.
 *
 * Runs only on the owner blog, where the owner plugin and its ability are
 * loaded. A failed build stores an empty projection briefly so consumers do
 * not requeue on every render.
 *
 * @param string $name  Projection name.
 * @param array  $input Consumer input.
 * @return array|null Stored envelope, or null when this blog cannot build it.
 */
function ec_build_owner_projection( $name, $input ) {
	$definition = ec_owner_projection_definition( (string) $name );
	if ( null === $definition || ! ec_owner_projection_is_owner_blog( $definition ) ) {
		return null;
	}

	$normalized = call_user_func( $definition['normalize'], $input );
	if ( ! is_array( $normalized ) || ! function_exists( 'wp_get_ability' ) ) {
		return null;
	}

	$ability = wp_get_ability( $definition['ability'] );
	if ( ! $ability ) {
		return null;
	}

	$result   = $ability->execute( $normalized );
	$envelope = is_wp_error( $result ) ? null : call_user_func( $definition['envelope'], $result );
	$ttl      = EC_OWNER_PROJECTION_TTL;
	if ( ! ec_is_owner_projection( $envelope ) ) {
		$envelope = array(
			'schema_version' => EC_OWNER_PROJECTION_SCHEMA_VERSION,
			'items'          => array(),
		);
		$ttl      = EC_OWNER_PROJECTION_FAILURE_TTL;
	}

	set_transient( ec_owner_projection_key( (string) $name, $normalized ), $envelope, $ttl );
	ec_owner_projection_register( (string) $name, $normalized );

	return $envelope;
}

/**
 * Record a key in the owner blog's registry of active keys.
 *
 * The registry keeps the most recently requested keys, up to
 * EC_OWNER_PROJECTION_REGISTRY_MAX.
 *
 * @param string $name  Projection name.
 * @param array  $input Canonical ability input.
 * @return void
 */
function ec_owner_projection_register( $name, array $input ) {
	$registry = get_option( EC_OWNER_PROJECTION_REGISTRY_OPTION, array() );
	$registry = is_array( $registry ) ? $registry : array();
	$key      = ec_owner_projection_key( $name, $input );

	unset( $registry[ $key ] );
	$registry[ $key ] = array(
		'name'  => $name,
		'input' => $input,
	);

	if ( EC_OWNER_PROJECTION_REGISTRY_MAX < count( $registry ) ) {
		$registry = array_slice( $registry, -EC_OWNER_PROJECTION_REGISTRY_MAX, null, true );
	}

	update_option( EC_OWNER_PROJECTION_REGISTRY_OPTION, $registry, false );
}

/**
 * Registered inputs of a projection, seeds first.
 *
 * @param string $name Projection name.
 * @return array[] Canonical ability inputs.
 */
function ec_owner_projection_registered_inputs( $name ) {
	$definition = ec_owner_projection_definition( $name );
	if ( null === $definition ) {
		return array();
	}

	$inputs = array();
	foreach ( (array) $definition['seeds'] as $seed ) {
		$normalized = is_array( $seed ) ? call_user_func( $definition['normalize'], $seed ) : null;
		if ( is_array( $normalized ) ) {
			$inputs[ ec_owner_projection_key( $name, $normalized ) ] = $normalized;
		}
	}

	$registry = get_option( EC_OWNER_PROJECTION_REGISTRY_OPTION, array() );
	foreach ( is_array( $registry ) ? $registry : array() as $entry ) {
		if ( is_array( $entry ) && ( $entry['name'] ?? '' ) === $name && isset( $entry['input'] ) && is_array( $entry['input'] ) ) {
			$normalized = call_user_func( $definition['normalize'], $entry['input'] );
			if ( is_array( $normalized ) ) {
				$inputs[ ec_owner_projection_key( $name, $normalized ) ] = $normalized;
			}
		}
	}

	return array_values( $inputs );
}

/**
 * Rebuild every registered key of one projection on its owner blog.
 *
 * @param string $name Projection name.
 * @return int Keys rebuilt.
 */
function ec_rebuild_owner_projection( $name ) {
	$definition = ec_owner_projection_definition( (string) $name );
	if ( null === $definition || ! ec_owner_projection_is_owner_blog( $definition ) ) {
		return 0;
	}

	$built = 0;
	foreach ( ec_owner_projection_registered_inputs( (string) $name ) as $input ) {
		if ( null !== ec_build_owner_projection( (string) $name, $input ) ) {
			++$built;
		}
	}

	return $built;
}

/**
 * Hourly backstop: rebuild every projection this blog owns.
 *
 * @return int Keys rebuilt.
 */
function ec_owner_projection_backstop() {
	$built = 0;
	foreach ( ec_owner_projection_definitions() as $name => $definition ) {
		if ( ec_owner_projection_is_owner_blog( $definition ) ) {
			$built += ec_rebuild_owner_projection( (string) $name );
		}
	}

	return $built;
}

/**
 * Schedule the hourly backstop on blogs that own a projection.
 *
 * @return void
 */
function ec_owner_projection_register_backstop() {
	foreach ( ec_owner_projection_definitions() as $definition ) {
		if ( ec_owner_projection_is_owner_blog( $definition ) ) {
			if ( ! wp_next_scheduled( EC_OWNER_PROJECTION_BACKSTOP_HOOK ) ) {
				wp_schedule_event( time(), 'hourly', EC_OWNER_PROJECTION_BACKSTOP_HOOK );
			}
			return;
		}
	}
}

add_action( EC_OWNER_PROJECTION_DRAIN_HOOK, 'ec_drain_owner_projections', 10, 0 );
add_action( EC_OWNER_PROJECTION_REBUILD_HOOK, 'ec_rebuild_owner_projection', 10, 1 );
add_action( EC_OWNER_PROJECTION_BACKSTOP_HOOK, 'ec_owner_projection_backstop', 10, 0 );
add_action( 'init', 'ec_owner_projection_register_backstop' );
