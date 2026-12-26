<?php
/**
 * Concert tracking abilities.
 *
 * Registers abilities for marking events and querying concert history/stats.
 * Business logic lives in inc/concert-tracking/service.php.
 *
 * @package ExtraChill\Users
 * @since 0.8.0
 */

defined( 'ABSPATH' ) || exit;

add_action( 'wp_abilities_api_init', 'extrachill_users_register_concert_tracking_abilities' );

/**
 * Check whether the current user may set attendance for the requested user.
 *
 * @param array $input Validated ability input.
 * @return bool
 */
function extrachill_users_can_set_event_mark( array $input ): bool {
	$current_user_id = get_current_user_id();
	if ( ! $current_user_id ) {
		return false;
	}

	$target_user_id = ! empty( $input['user_id'] ) ? (int) $input['user_id'] : $current_user_id;

	return $target_user_id === $current_user_id || current_user_can( 'manage_network_options' );
}

/**
 * Keep untargeted event attendance public while authorizing targeted reads.
 *
 * @param array $input Validated ability input.
 * @return bool
 */
function extrachill_users_can_get_event_attendance( array $input ): bool {
	if ( empty( $input['user_id'] ) ) {
		return true;
	}

	return extrachill_users_can_set_event_mark( $input );
}

/**
 * Check whether the current reader has full owner/admin concert history access.
 *
 * @param int $user_id History owner ID.
 * @return bool
 */
function extrachill_users_can_view_full_concert_history( int $user_id ): bool {
	return get_current_user_id() === $user_id
		|| current_user_can( 'manage_network_options' );
}

/**
 * Check whether the current reader may read a user's concert history.
 *
 * @param int $user_id History owner ID.
 * @return bool
 */
function extrachill_users_can_view_concert_history( int $user_id ): bool {
	return extrachill_users_can_view_full_concert_history( $user_id )
		|| 'public' === extrachill_users_get_concert_history_visibility( $user_id );
}

/**
 * Build the canonical private-history response.
 *
 * @return WP_Error
 */
function extrachill_users_concert_history_private_error(): WP_Error {
	return new WP_Error( 'concert_history_private', __( 'This concert history is private.', 'extrachill-users' ), array( 'status' => 403 ) );
}

/**
 * Authorize reading an event's FULL attendee list (private attendees
 * included) — the extrachill-events#877 RSVP-perk door list primitive.
 *
 * Denies by default. extrachill-users owns attendance privacy and does not
 * itself know what "host of this event" means (promoter/venue authority is
 * an Events-domain concept it must not reference — layer purity). Instead
 * it exposes this generic, event-scoped extension point; extrachill-events
 * answers it via the extrachill_users_can_manage_event_attendance filter
 * (see inc/core/rsvp-door-list-authority.php there), reusing the SAME
 * decision function that authorizes its own door-list ability, so both
 * boundaries agree on what "host" means without duplicating the logic.
 *
 * @param array $input Ability input.
 * @return bool
 */
function extrachill_users_can_manage_event_attendance_full( array $input ): bool {
	if ( current_user_can( 'manage_network_options' ) ) {
		return true;
	}

	$user_id = get_current_user_id();
	if ( ! $user_id ) {
		return false;
	}

	$event_id = (int) ( $input['event_id'] ?? 0 );
	if ( $event_id < 1 ) {
		return false;
	}

	$blog_id = ! empty( $input['blog_id'] )
		? (int) $input['blog_id']
		: ec_get_blog_id( 'events' );

	/**
	 * Filters whether a user may read/manage an event's full (including
	 * private) attendance list. Default false.
	 *
	 * @param bool $allowed  Whether access is granted. Default false.
	 * @param int  $user_id  Candidate user ID.
	 * @param int  $event_id Event post ID.
	 * @param int  $blog_id  Blog ID the event lives on.
	 */
	return (bool) apply_filters( 'extrachill_users_can_manage_event_attendance', false, $user_id, $event_id, $blog_id );
}

/**
 * Register concert tracking abilities.
 */
function extrachill_users_register_concert_tracking_abilities() {

	// ─── Set Event Mark ────────────────────────────────────────────────────────

	wp_register_ability(
		'extrachill/set-event-mark',
		array(
			'label'               => __( 'Set Event Mark', 'extrachill-users' ),
			'description'         => __( 'Idempotently mark or unmark an event for the current user, or for another user when authorized.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'user_id'           => array(
						'type'        => 'integer',
						'description' => 'User ID. Defaults to current user. Targeting another user requires network administration permission.',
						'default'     => 0,
					),
					'event_id'          => array(
						'type'        => 'integer',
						'description' => 'Event post ID.',
					),
					'blog_id'           => array(
						'type'        => 'integer',
						'description' => 'Blog ID. Defaults to events blog.',
						'default'     => 0,
					),
					'marked'            => array(
						'type'        => 'boolean',
						'description' => 'Desired attendance state.',
					),
					'source'            => array(
						'type'        => 'string',
						'enum'        => array( 'button', 'intent' ),
						'description' => 'Interaction that produced the write: a direct button press, or a signed pre-login continuation resuming after authentication. Analytics only.',
						'default'     => 'button',
					),
					'analytics_context' => array(
						'type'        => 'string',
						'enum'        => EC_USERS_ATTENDANCE_ANALYTICS_CONTEXTS,
						'description' => 'Optional path attribution. Analytics only.',
					),
				),
				'required'   => array( 'event_id', 'marked' ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'user_id'     => array( 'type' => 'integer' ),
					'marked'      => array( 'type' => 'boolean' ),
					'changed'     => array( 'type' => 'boolean' ),
					'count'       => array( 'type' => 'integer' ),
					'count_label' => array( 'type' => 'string' ),
					'timing'      => array( 'type' => 'string' ),
					'first_mark'  => array( 'type' => 'boolean' ),
				),
				'required'   => array( 'user_id', 'marked', 'changed', 'count', 'count_label', 'timing', 'first_mark' ),
			),
			'execute_callback'    => 'extrachill_users_ability_set_event_mark',
			'permission_callback' => 'extrachill_users_can_set_event_mark',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	// ─── Mark / Unmark Event ─────────────────────────────────────────────────

	wp_register_ability(
		'extrachill/toggle-event-mark',
		array(
			'label'               => __( 'Toggle Event Mark', 'extrachill-users' ),
			'description'         => __( 'Mark or unmark an event for the current user. Returns new state and attendee count.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'event_id' => array(
						'type'        => 'integer',
						'description' => 'Event post ID.',
					),
					'blog_id'  => array(
						'type'        => 'integer',
						'description' => 'Blog ID. Defaults to events blog.',
						'default'     => 0,
					),
				),
				'required'   => array( 'event_id' ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'marked'      => array( 'type' => 'boolean' ),
					'count'       => array( 'type' => 'integer' ),
					'count_label' => array( 'type' => 'string' ),
					'timing'      => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => 'extrachill_users_ability_toggle_event_mark',
			'permission_callback' => 'is_user_logged_in',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => false,
				),
			),
		)
	);

	// ─── Get User Shows ──────────────────────────────────────────────────────

	wp_register_ability(
		'extrachill/get-user-shows',
		array(
			'label'               => __( 'Get User Shows', 'extrachill-users' ),
			'description'         => __( 'Get paginated concert history for a user with enriched event details. Public non-owner reads expose past shows only.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array(
					'user_id'   => array(
						'type'        => 'integer',
						'description' => 'User ID. Defaults to current user.',
						'default'     => 0,
					),
					'period'    => array(
						'type'        => 'string',
						'description' => 'Filter: upcoming, past, or all.',
						'default'     => 'all',
						'enum'        => array( 'upcoming', 'past', 'all' ),
					),
					'year'      => array(
						'type'        => 'integer',
						'description' => 'Filter by year.',
						'default'     => 0,
					),
					'date_from' => array(
						'type'        => 'string',
						'description' => 'Start date (Y-m-d).',
						'default'     => '',
					),
					'date_to'   => array(
						'type'        => 'string',
						'description' => 'End date (Y-m-d).',
						'default'     => '',
					),
					'page'      => array(
						'type'        => 'integer',
						'description' => 'Page number.',
						'default'     => 1,
					),
					'per_page'  => array(
						'type'        => 'integer',
						'description' => 'Results per page (1-100).',
						'default'     => EC_USERS_CONCERT_HISTORY_PER_PAGE_DEFAULT,
						'minimum'     => EC_USERS_CONCERT_HISTORY_PER_PAGE_MIN,
						'maximum'     => EC_USERS_CONCERT_HISTORY_PER_PAGE_MAX,
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'shows' => array( 'type' => 'array' ),
					'total' => array( 'type' => 'integer' ),
					'pages' => array( 'type' => 'integer' ),
					'page'  => array( 'type' => 'integer' ),
				),
			),
			'execute_callback'    => 'extrachill_users_ability_get_user_shows',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	// ─── Get User Stats ──────────────────────────────────────────────────────

	wp_register_ability(
		'extrachill/get-user-concert-stats',
		array(
			'label'               => __( 'Get User Concert Stats', 'extrachill-users' ),
			'description'         => __( 'Get aggregate concert stats: total shows, unique venues/artists/cities, top lists, shows by year.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array(
					'user_id'   => array(
						'type'        => 'integer',
						'description' => 'User ID. Defaults to current user.',
						'default'     => 0,
					),
					'year'      => array(
						'type'        => 'integer',
						'description' => 'Filter by year.',
						'default'     => 0,
					),
					'date_from' => array(
						'type'        => 'string',
						'description' => 'Start date (Y-m-d).',
						'default'     => '',
					),
					'date_to'   => array(
						'type'        => 'string',
						'description' => 'End date (Y-m-d).',
						'default'     => '',
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'total_shows'    => array( 'type' => 'integer' ),
					'unique_venues'  => array( 'type' => 'integer' ),
					'unique_artists' => array( 'type' => 'integer' ),
					'unique_cities'  => array( 'type' => 'integer' ),
					'top_artists'    => array( 'type' => 'array' ),
					'top_venues'     => array( 'type' => 'array' ),
					'top_cities'     => array( 'type' => 'array' ),
					'shows_by_year'  => array( 'type' => 'object' ),
				),
			),
			'execute_callback'    => 'extrachill_users_ability_get_user_concert_stats',
			'permission_callback' => '__return_true',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	// ─── Search Events for Marking ───────────────────────────────────────────

	wp_register_ability(
		'extrachill/search-events-for-marking',
		array(
			'label'               => __( 'Search Events for Marking', 'extrachill-users' ),
			'description'         => __( 'Search events by title, artist, or venue, scoped to a period: past (default), upcoming (not yet ended), or all. Returns is_marked per event for the current user. Powers the My Shows quick-add search on both the Upcoming and Past tabs.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'default'    => array(),
				'properties' => array(
					'query'    => array(
						'type'        => 'string',
						'description' => 'Search query. Empty returns no results; the frontend renders a prompt instead.',
						'default'     => '',
					),
					'period'   => array(
						'type'        => 'string',
						'enum'        => array( 'past', 'upcoming', 'all' ),
						'description' => 'Event period to search. upcoming includes ongoing events (anything not yet ended).',
						'default'     => 'past',
					),
					'page'     => array(
						'type'        => 'integer',
						'description' => '1-indexed page number.',
						'default'     => 1,
					),
					'per_page' => array(
						'type'        => 'integer',
						'description' => 'Results per page.',
						'default'     => 20,
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'events' => array( 'type' => 'array' ),
					'total'  => array( 'type' => 'integer' ),
					'pages'  => array( 'type' => 'integer' ),
					'page'   => array( 'type' => 'integer' ),
				),
			),
			'execute_callback'    => 'extrachill_users_ability_search_events_for_marking',
			'permission_callback' => 'is_user_logged_in',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	// ─── Get Event Attendance ────────────────────────────────────────────────

	wp_register_ability(
		'extrachill/get-event-attendance',
		array(
			'label'               => __( 'Get Event Attendance', 'extrachill-users' ),
			'description'         => __( 'Get attendance count and attendee list for an event.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'user_id'           => array(
						'type'        => 'integer',
						'description' => 'User ID whose mark state to return. Defaults to current user. Targeting another user requires network administration permission.',
						'default'     => 0,
					),
					'event_id'          => array(
						'type'        => 'integer',
						'description' => 'Event post ID.',
					),
					'blog_id'           => array(
						'type'        => 'integer',
						'description' => 'Blog ID. Defaults to current blog.',
						'default'     => 0,
					),
					'include_attendees' => array(
						'type'        => 'boolean',
						'description' => 'Include attendee list.',
						'default'     => false,
					),
					'limit'             => array(
						'type'        => 'integer',
						'description' => 'Max attendees to return (1-100).',
						'default'     => EC_USERS_EVENT_ATTENDEE_LIMIT_DEFAULT,
						'minimum'     => EC_USERS_EVENT_ATTENDEE_LIMIT_MIN,
						'maximum'     => EC_USERS_EVENT_ATTENDEE_LIMIT_MAX,
					),
				),
				'required'   => array( 'event_id' ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'count'       => array( 'type' => 'integer' ),
					'count_label' => array( 'type' => 'string' ),
					'timing'      => array( 'type' => 'string' ),
					'user_marked' => array( 'type' => 'boolean' ),
					'attendees'   => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'user_id'      => array( 'type' => 'integer' ),
								'display_name' => array( 'type' => 'string' ),
								'avatar_url'   => array( 'type' => 'string' ),
								'profile_url'  => array( 'type' => 'string' ),
							),
							'required'   => array( 'user_id', 'display_name', 'avatar_url', 'profile_url' ),
						),
					),
				),
				'required'   => array( 'count', 'count_label', 'timing', 'user_marked', 'attendees' ),
			),
			'execute_callback'    => 'extrachill_users_ability_get_event_attendance',
			'permission_callback' => 'extrachill_users_can_get_event_attendance',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	// ─── Get Event Attendees (Full) ──────────────────────────────────────────

	wp_register_ability(
		'extrachill/get-event-attendees-full',
		array(
			'label'               => __( 'Get Event Attendees (Full)', 'extrachill-users' ),
			'description'         => __( 'Get EVERY attendee of an event, including private ones, for an authorized host. Denies by default — see extrachill_users_can_manage_event_attendance_full().', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'event_id' => array(
						'type'        => 'integer',
						'description' => 'Event post ID.',
					),
					'blog_id'  => array(
						'type'        => 'integer',
						'description' => 'Blog ID. Defaults to the canonical Events site.',
						'default'     => 0,
					),
					'limit'    => array(
						'type'        => 'integer',
						'description' => 'Max attendees to return (1-1000).',
						'default'     => EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_DEFAULT,
						'minimum'     => EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_MIN,
						'maximum'     => EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_MAX,
					),
				),
				'required'   => array( 'event_id' ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'attendees' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'user_id'      => array( 'type' => 'integer' ),
								'display_name' => array( 'type' => 'string' ),
								'avatar_url'   => array( 'type' => 'string' ),
								'profile_url'  => array( 'type' => 'string' ),
								'marked_at'    => array( 'type' => 'string' ),
							),
							'required'   => array( 'user_id', 'display_name', 'avatar_url', 'profile_url', 'marked_at' ),
						),
					),
				),
				'required'   => array( 'attendees' ),
			),
			'execute_callback'    => 'extrachill_users_ability_get_event_attendees_full',
			'permission_callback' => 'extrachill_users_can_manage_event_attendance_full',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'     => true,
					'idempotent'   => true,
					'destructive'  => false,
					'instructions' => __( 'Host/organizer only. Not the public attendee strip — see extrachill-users#414/#415 and extrachill-events#877.', 'extrachill-users' ),
				),
			),
		)
	);

	// ─── Private Show Ratings ────────────────────────────────────────────────

	wp_register_ability(
		'extrachill/rate-show',
		array(
			'label'               => __( 'Rate Show', 'extrachill-users' ),
			'description'         => __( 'Set or clear the current user\'s private 1–5 rating of a past show they attended. Ratings are personal and never shown publicly.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'event_id' => array(
						'type'        => 'integer',
						'description' => 'Event post ID.',
						'minimum'     => 1,
					),
					'rating'   => array(
						'type'        => 'integer',
						'description' => 'Rating from 1 to 5 stars; 0 clears it.',
						'minimum'     => 0,
						'maximum'     => 5,
					),
					'blog_id'  => array(
						'type'        => 'integer',
						'description' => 'Blog ID. Defaults to events blog.',
						'default'     => 0,
					),
				),
				'required'   => array( 'event_id', 'rating' ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'event_id' => array( 'type' => 'integer' ),
					'rating'   => array( 'type' => 'integer' ),
				),
				'required'   => array( 'event_id', 'rating' ),
			),
			'execute_callback'    => 'extrachill_users_ability_rate_show',
			'permission_callback' => 'is_user_logged_in',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);

	wp_register_ability(
		'extrachill/get-my-show-ratings',
		array(
			'label'               => __( 'Get My Show Ratings', 'extrachill-users' ),
			'description'         => __( 'The current user\'s own private show ratings for a set of events. Only rated shows are returned.', 'extrachill-users' ),
			'category'            => 'extrachill-users',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'event_ids' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'maxItems'    => 100,
						'description' => 'Event post IDs (max 100).',
					),
					'blog_id'   => array(
						'type'        => 'integer',
						'description' => 'Blog ID. Defaults to events blog.',
						'default'     => 0,
					),
				),
				'required'   => array( 'event_ids' ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'ratings' => array(
						'type'                 => 'object',
						'description'          => 'Event ID => rating (1–5).',
						'additionalProperties' => array( 'type' => 'integer' ),
					),
				),
				'required'   => array( 'ratings' ),
			),
			'execute_callback'    => 'extrachill_users_ability_get_my_show_ratings',
			'permission_callback' => 'is_user_logged_in',
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'    => true,
					'idempotent'  => true,
					'destructive' => false,
				),
			),
		)
	);
}

// ─── Execute Callbacks ───────────────────────────────────────────────────────

/**
 * Resolve and authorize the user targeted by a concert tracking ability.
 *
 * @param array $input Ability input.
 * @return int|WP_Error
 */
function extrachill_users_resolve_concert_tracking_user( array $input ) {
	$current_user_id = get_current_user_id();
	$user_id         = ! empty( $input['user_id'] ) ? (int) $input['user_id'] : $current_user_id;

	if ( ! $user_id || ! get_userdata( $user_id ) ) {
		return new WP_Error( 'no_user', 'A valid user ID is required.', array( 'status' => 400 ) );
	}

	if ( $user_id !== $current_user_id && ! current_user_can( 'manage_network_options' ) ) {
		return new WP_Error( 'forbidden_user_target', 'You are not authorized to manage concert attendance for this user.', array( 'status' => 403 ) );
	}

	return $user_id;
}

/**
 * Set event mark ability callback.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_users_ability_set_event_mark( array $input ) {
	$user_id = extrachill_users_resolve_concert_tracking_user( $input );
	if ( is_wp_error( $user_id ) ) {
		return $user_id;
	}

	$event_id     = (int) $input['event_id'];
	$blog_id      = ! empty( $input['blog_id'] ) ? (int) $input['blog_id'] : ec_get_blog_id( 'events' );
	$marked       = (bool) $input['marked'];
	$write_result = $marked
		? ec_users_mark_event( $user_id, $event_id, $blog_id )
		: ec_users_unmark_event( $user_id, $event_id, $blog_id );
	if ( is_wp_error( $write_result ) ) {
		return $write_result;
	}

	$count      = ec_users_get_event_mark_count( $event_id, $blog_id );
	$timing     = extrachill_events_get_event_timing( $event_id, ec_users_get_events_blog_id() );
	$changed    = (bool) $write_result;
	$first_mark = $marked && $changed && 1 === ec_users_get_user_event_count( $user_id );
	$source     = 'intent' === ( $input['source'] ?? 'button' ) ? 'intent' : 'button';
	$context    = (string) ( $input['analytics_context'] ?? '' );

	ec_users_record_attendance_transition( $user_id, $event_id, $blog_id, $marked, $changed, $first_mark, $timing, $source, $context );

	return array(
		'user_id'     => $user_id,
		'marked'      => $marked,
		'changed'     => $changed,
		'count'       => $count,
		'count_label' => ec_users_format_count_label( $count, $timing ),
		'timing'      => $timing,
		'first_mark'  => $first_mark,
	);
}

/**
 * Toggle event mark ability callback.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_users_ability_toggle_event_mark( array $input ) {
	$user_id  = get_current_user_id();
	$event_id = (int) $input['event_id'];
	$blog_id  = ! empty( $input['blog_id'] ) ? (int) $input['blog_id'] : 0;

	if ( ! $user_id ) {
		return new WP_Error( 'not_logged_in', 'You must be logged in to mark events.', array( 'status' => 401 ) );
	}

	$blog_id = ec_users_validate_event_target( $event_id, $blog_id );
	if ( is_wp_error( $blog_id ) ) {
		return $blog_id;
	}

	$result = ec_users_toggle_event( $user_id, $event_id, $blog_id );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$count  = ec_users_get_event_mark_count( $event_id, $blog_id );
	$timing = extrachill_events_get_event_timing( $event_id, ec_users_get_events_blog_id() );

	return array(
		'marked'      => $result['marked'],
		'count'       => $count,
		'count_label' => ec_users_format_count_label( $count, $timing ),
		'timing'      => $timing,
	);
}

/**
 * Get user shows ability callback.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_users_ability_get_user_shows( array $input ) {
	$user_id = ! empty( $input['user_id'] ) ? (int) $input['user_id'] : get_current_user_id();

	if ( ! $user_id ) {
		return new WP_Error( 'no_user', 'User ID required.', array( 'status' => 400 ) );
	}

	$is_owner = extrachill_users_can_view_full_concert_history( $user_id );
	if ( ! $is_owner ) {
		if ( ! extrachill_users_can_view_concert_history( $user_id ) ) {
			return extrachill_users_concert_history_private_error();
		}

		if ( 'upcoming' === ( $input['period'] ?? 'all' ) ) {
			return array(
				'shows' => array(),
				'total' => 0,
				'pages' => 0,
				'page'  => 1,
			);
		}

		$input['period'] = 'past';
	}

	return ec_users_get_user_events( $user_id, $input );
}

/**
 * Get user concert stats ability callback.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_users_ability_get_user_concert_stats( array $input ) {
	$user_id = ! empty( $input['user_id'] ) ? (int) $input['user_id'] : get_current_user_id();

	if ( ! $user_id ) {
		return new WP_Error( 'no_user', 'User ID required.', array( 'status' => 400 ) );
	}

	$is_owner = extrachill_users_can_view_full_concert_history( $user_id );
	if ( ! $is_owner ) {
		if ( ! extrachill_users_can_view_concert_history( $user_id ) ) {
			return extrachill_users_concert_history_private_error();
		}

		$input['past_only'] = true;
	}

	return ec_users_get_user_concert_stats( $user_id, $input );
}

/**
 * Search events for marking ability callback.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_users_ability_search_events_for_marking( array $input ) {
	$user_id = get_current_user_id();

	if ( ! $user_id ) {
		return new WP_Error( 'not_logged_in', 'You must be logged in to search events.', array( 'status' => 401 ) );
	}

	$period = isset( $input['period'] ) ? sanitize_key( (string) $input['period'] ) : 'past';
	if ( ! in_array( $period, array( 'past', 'upcoming', 'all' ), true ) ) {
		$period = 'past';
	}

	$query  = isset( $input['query'] ) ? (string) $input['query'] : '';
	$page   = isset( $input['page'] ) ? (int) $input['page'] : 1;
	$result = ec_users_search_events_for_marking(
		$user_id,
		array(
			'query'    => $query,
			'period'   => $period,
			'page'     => $page,
			'per_page' => isset( $input['per_page'] ) ? (int) $input['per_page'] : 20,
		)
	);

	ec_users_record_marking_search( $query, (int) ( $result['total'] ?? 0 ), $period, $page );

	return $result;
}

/**
 * Get event attendance ability callback.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_users_ability_get_event_attendance( array $input ) {
	$user_id = 0;
	if ( ! empty( $input['user_id'] ) ) {
		$user_id = extrachill_users_resolve_concert_tracking_user( $input );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
	} elseif ( is_user_logged_in() ) {
		$user_id = get_current_user_id();
	}

	$event_id = (int) $input['event_id'];
	$blog_id  = ! empty( $input['blog_id'] ) ? (int) $input['blog_id'] : ec_get_blog_id( 'events' );

	$count  = ec_users_get_event_mark_count( $event_id, $blog_id );
	$timing = extrachill_events_get_event_timing( $event_id, ec_users_get_events_blog_id() );

	$result = array(
		'count'       => $count,
		'count_label' => ec_users_format_count_label( $count, $timing ),
		'timing'      => $timing,
		'user_marked' => false,
		'attendees'   => array(),
	);

	if ( $user_id ) {
		$result['user_marked'] = ec_users_is_event_marked( $user_id, $event_id, $blog_id );
	}

	if ( ! empty( $input['include_attendees'] ) ) {
		$limit               = $input['limit'] ?? EC_USERS_EVENT_ATTENDEE_LIMIT_DEFAULT;
		$result['attendees'] = ec_users_get_event_attendees( $event_id, $blog_id, $limit );
	}

	return $result;
}

/**
 * Get event attendees (full, including private) ability callback.
 *
 * @param array $input Ability input.
 * @return array
 */
function extrachill_users_ability_get_event_attendees_full( array $input ): array {
	$event_id = (int) $input['event_id'];
	$blog_id  = ! empty( $input['blog_id'] ) ? (int) $input['blog_id'] : ec_get_blog_id( 'events' );
	$limit    = $input['limit'] ?? EC_USERS_EVENT_ATTENDEE_FULL_LIMIT_DEFAULT;

	return array(
		'attendees' => ec_users_get_event_attendees_full( $event_id, $blog_id, (int) $limit ),
	);
}

/**
 * Rate show ability callback. Always acts on the current user.
 *
 * @param array $input Ability input.
 * @return array|WP_Error
 */
function extrachill_users_ability_rate_show( array $input ) {
	$user_id  = get_current_user_id();
	$event_id = (int) $input['event_id'];
	$blog_id  = ! empty( $input['blog_id'] ) ? (int) $input['blog_id'] : 0;

	$rating = ec_users_set_show_rating( $user_id, $event_id, $blog_id, (int) $input['rating'] );
	if ( is_wp_error( $rating ) ) {
		return $rating;
	}

	return array(
		'event_id' => $event_id,
		'rating'   => $rating,
	);
}

/**
 * Get my show ratings ability callback. Always reads the current user's own.
 *
 * @param array $input Ability input.
 * @return array
 */
function extrachill_users_ability_get_my_show_ratings( array $input ): array {
	$ratings = ec_users_get_show_ratings(
		get_current_user_id(),
		array_slice( (array) ( $input['event_ids'] ?? array() ), 0, 100 ),
		! empty( $input['blog_id'] ) ? (int) $input['blog_id'] : 0
	);

	// Object keyed by event ID, even when empty.
	return array( 'ratings' => (object) $ratings );
}
