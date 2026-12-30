<?php
/**
 * Artist profile onboarding after posting a topic in Artist Corner.
 *
 * @package ExtraChillCommunity
 */

defined( 'ABSPATH' ) || exit;

/**
 * Mark new introductions, not edits, moves, or historical topics.
 *
 * @param int $topic_id New topic ID.
 * @param int $forum_id Destination forum ID.
 */
function extrachill_community_mark_artist_corner_topic( int $topic_id, int $forum_id ): void {
	if ( extrachill_community_is_community_site() && extrachill_community_is_artist_corner( $forum_id ) && ! get_post_meta( $topic_id, EXTRACHILL_COMMUNITY_AUTOMATED_META, true ) ) {
		add_post_meta( $topic_id, '_ec_artist_corner_posted', time(), true );
	}
}
add_action( 'bbp_new_topic', 'extrachill_community_mark_artist_corner_topic', 20, 2 );

/**
 * Check the author and freshness before doing cross-site eligibility reads.
 *
 * @param int $topic_id Topic ID.
 * @return bool
 */
function extrachill_community_artist_corner_prompt_eligible( int $topic_id ): bool {
	$user_id = get_current_user_id();
	if ( ! $user_id || ! extrachill_community_is_community_site() || ! extrachill_community_artist_corner_source( $topic_id, $user_id ) ) {
		return false;
	}

	return (int) get_post_meta( $topic_id, '_ec_artist_corner_posted', true ) > time() - DAY_IN_SECONDS
		&& ! get_post_meta( $topic_id, '_ec_artist_corner_dismissed', true )
		&& function_exists( 'ec_artist_has_profile_or_pending_onboarding' )
		&& ! ec_artist_has_profile_or_pending_onboarding( $user_id );
}

/**
 * Record a prompt event using the shared Analytics ability.
 *
 * @param string $event_type Analytics event identifier.
 * @param int    $topic_id   Source topic ID.
 */
function extrachill_community_track_artist_corner_prompt( string $event_type, int $topic_id ): void {
	if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( 'extrachill/track-analytics-event' ) ) {
		return;
	}

	$ability = wp_get_ability( 'extrachill/track-analytics-event' );
	if ( ! $ability ) {
		return;
	}

	$ability->execute(
		array(
			'event_type' => $event_type,
			'event_data' => array(
				'user_id'  => get_current_user_id(),
				'topic_id' => $topic_id,
			),
		)
	);
}

/** Render the prompt only on the topic itself. */
function extrachill_community_render_artist_corner_prompt(): void {
	$topic_id   = (int) bbp_get_topic_id();
	$artist_url = ec_get_site_url( 'artist' );
	if ( ! $artist_url || ! extrachill_community_artist_corner_prompt_eligible( $topic_id ) ) {
		return;
	}

	if ( defined( 'EC_ANALYTICS_EVENT_ARTIST_CORNER_PROMPT_VIEWED' ) ) {
		extrachill_community_track_artist_corner_prompt( EC_ANALYTICS_EVENT_ARTIST_CORNER_PROMPT_VIEWED, $topic_id );
	}
	?>
	<section class="notice notice-info" aria-label="<?php esc_attr_e( 'Artist profile invitation', 'extra-chill-community' ); ?>">
		<p><?php esc_html_e( 'Turn your introduction into an artist profile for yourself or the artist you represent. You can review and edit the details before creating it.', 'extra-chill-community' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="ec_artist_corner_prompt">
			<input type="hidden" name="topic_id" value="<?php echo esc_attr( (string) $topic_id ); ?>">
			<?php wp_nonce_field( 'ec_artist_corner_prompt_' . $topic_id ); ?>
			<button type="submit" name="choice" value="create" class="button-primary button-small" data-ec-track="artist-corner-create-profile" data-ec-track-placement="artist-corner-prompt"><?php esc_html_e( 'Create your artist profile', 'extra-chill-community' ); ?></button>
			<button type="submit" name="choice" value="dismiss" class="button-tertiary button-small"><?php esc_html_e( 'Dismiss', 'extra-chill-community' ); ?></button>
		</form>
	</section>
	<?php
}

/** Dismiss this prompt or remember the selected topic across access approval. */
function extrachill_community_handle_artist_corner_prompt(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The topic ID scopes the nonce checked immediately below.
	$topic_id = isset( $_POST['topic_id'] ) && is_string( $_POST['topic_id'] ) ? absint( $_POST['topic_id'] ) : 0;
	check_admin_referer( 'ec_artist_corner_prompt_' . $topic_id );
	if ( ! extrachill_community_is_community_site() || ! extrachill_community_artist_corner_source( $topic_id, get_current_user_id() ) ) {
		wp_die( esc_html__( 'This prompt is not available.', 'extra-chill-community' ), '', array( 'response' => 403 ) );
	}

	$choice = isset( $_POST['choice'] ) && is_string( $_POST['choice'] ) ? sanitize_key( wp_unslash( $_POST['choice'] ) ) : '';
	if ( 'dismiss' === $choice ) {
		update_post_meta( $topic_id, '_ec_artist_corner_dismissed', true );
	} elseif ( 'create' === $choice && extrachill_community_artist_corner_prompt_eligible( $topic_id ) ) {
		$artist_url = ec_get_site_url( 'artist' );
		if ( $artist_url ) {
			update_user_meta( get_current_user_id(), '_ec_artist_corner_profile_source', $topic_id );
			// The click is the member asking for artist access; the owner decides how it is granted.
			$access = ec_can_create_artist_profiles( get_current_user_id() ) ? null : wp_get_ability( 'extrachill/request-artist-access' );
			if ( $access ) {
				$access->execute( array( 'type' => 'artist' ) );
			}
			if ( defined( 'EC_ANALYTICS_EVENT_ARTIST_CORNER_PROMPT_CLICKED' ) ) {
				extrachill_community_track_artist_corner_prompt( EC_ANALYTICS_EVENT_ARTIST_CORNER_PROMPT_CLICKED, $topic_id );
			}
			wp_safe_redirect( untrailingslashit( $artist_url ) . '/create-artist/', 303 );
			exit;
		}
	}

	wp_safe_redirect( bbp_get_topic_permalink( $topic_id ), 303 );
	exit;
}
add_action( 'admin_post_ec_artist_corner_prompt', 'extrachill_community_handle_artist_corner_prompt' );
