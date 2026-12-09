<?php
/**
 * Editorial review agent dispatch for Studio submissions.
 *
 * When a contributor submits a post for review through Studio Compose (the
 * main-site post goes to `pending`), schedule an async job that dispatches an
 * agent session through the canonical `agents/dispatch-message` ability. The
 * agent preps the post against the editorial checklist and reports back in a
 * team chat; the team decides whether to publish.
 *
 * Mirrors extrachill-analytics `inc/core/php-fatal-alarm.php`:
 *   - Delivers only via `agents/dispatch-message`.
 *   - Channels, recipient, and mention are config (main-site option -> filter
 *     -> ''), never transport names or chat ids in code. Unconfigured = no-op.
 *   - A scoped `agents_dispatch_message_permission` grant authorizes only this
 *     module's own marked dispatch, and only while it is delivering.
 *   - Optional notify-only fallback channel.
 *
 * Dedupe: a marker is stored in main-site post meta. A re-submission while the
 * post is still pending never spawns a second session; a submission from
 * draft (the editor sent it back) may.
 *
 * Note: Studio's PHP does not load in main-site requests, so this module can't
 * observe main-site status transitions. Dedupe is decided at submit time from
 * the post's status before the write.
 *
 * @package ExtraChillStudio
 * @since 0.33.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Metadata source marker stamped on this module's dispatch. The permission
 * grant below only authorizes dispatches carrying it.
 */
const EC_STUDIO_REVIEW_DISPATCH_SOURCE = 'extrachill-studio-review-dispatch';

/**
 * Main-site post meta key holding the dispatch marker (dedupe state).
 */
const EC_STUDIO_REVIEW_DISPATCH_META = '_ec_studio_review_dispatch';

/**
 * Single-event hook that performs the async dispatch.
 */
const EC_STUDIO_REVIEW_DISPATCH_HOOK = 'ec_studio_review_dispatch';

/**
 * Whether this module is currently delivering a dispatch.
 *
 * @param bool|null $set Pass a bool to set the state.
 * @return bool Current state.
 */
function ec_studio_review_dispatch_delivering( $set = null ) {
	static $delivering = false;
	if ( null !== $set ) {
		$delivering = (bool) $set;
	}
	return $delivering;
}

/**
 * Grant agents/dispatch-message permission for this module's dispatch only.
 *
 * The async job runs without a logged-in user, so the ability's default gate
 * would deny it. Authorize only inputs carrying our source marker, and only
 * while this module is delivering (or under cron/CLI). Never a blanket grant.
 *
 * @param bool  $allowed Current decision from the ability's default gate.
 * @param array $input   Canonical dispatch-message input.
 * @return bool Whether to allow the dispatch.
 */
function ec_studio_review_dispatch_grant_permission( $allowed, $input ) {
	if ( $allowed ) {
		return true;
	}

	$source = '';
	if ( isset( $input['metadata']['source'] ) && is_scalar( $input['metadata']['source'] ) ) {
		$source = (string) $input['metadata']['source'];
	}

	if ( EC_STUDIO_REVIEW_DISPATCH_SOURCE !== $source ) {
		return (bool) $allowed;
	}

	return ec_studio_review_dispatch_delivering() ? true : (bool) $allowed;
}
add_filter( 'agents_dispatch_message_permission', 'ec_studio_review_dispatch_grant_permission', 10, 2 );

/**
 * Read a review-dispatch option from the main site.
 *
 * @param string $name Option name.
 * @return string Option value or ''.
 */
function ec_studio_review_dispatch_main_option( string $name ): string {
	$main_blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'main' ) : 0;
	$value        = $main_blog_id > 0 ? get_blog_option( $main_blog_id, $name, '' ) : get_option( $name, '' );
	return is_scalar( $value ) ? trim( (string) $value ) : '';
}

/**
 * Agent dispatch channel (an `agents/dispatch-message` channel name).
 *
 * @return string Channel, or '' to disable agent dispatch.
 */
function ec_studio_review_dispatch_channel(): string {
	/**
	 * Filter the agents/dispatch-message channel review sessions spawn on.
	 *
	 * @param string $channel Dispatch channel, or '' to disable.
	 */
	return (string) apply_filters( 'extrachill_studio_review_dispatch_channel', ec_studio_review_dispatch_main_option( 'extrachill_studio_review_dispatch_channel' ) );
}

/**
 * Notify-only fallback channel (posts the message, no agent session).
 *
 * @return string Channel, or '' for no fallback.
 */
function ec_studio_review_notify_channel(): string {
	/**
	 * Filter the notify-only agents/dispatch-message channel for review dispatch.
	 *
	 * @param string $channel Notify-only channel, or ''.
	 */
	return (string) apply_filters( 'extrachill_studio_review_notify_channel', ec_studio_review_dispatch_main_option( 'extrachill_studio_review_notify_channel' ) );
}

/**
 * Recipient handed to the dispatch channel (opaque to this plugin).
 *
 * @return string Recipient, or '' when unconfigured.
 */
function ec_studio_review_recipient(): string {
	/**
	 * Filter the recipient the review dispatch is delivered to.
	 *
	 * @param string $recipient Recipient identifier, or ''.
	 */
	return (string) apply_filters( 'extrachill_studio_review_recipient', ec_studio_review_dispatch_main_option( 'extrachill_studio_review_recipient' ) );
}

/**
 * Reviewer mention (e.g. a chat user id) prefixed to the message.
 *
 * @return string Mention, or '' for none.
 */
function ec_studio_review_mention(): string {
	/**
	 * Filter the reviewer mention for review dispatch.
	 *
	 * @param string $mention Mention identifier, or ''.
	 */
	return (string) apply_filters( 'extrachill_studio_review_mention', ec_studio_review_dispatch_main_option( 'extrachill_studio_review_mention' ) );
}

/**
 * Whether review dispatch has a recipient and at least one channel.
 *
 * @return bool
 */
function ec_studio_review_dispatch_configured(): bool {
	return '' !== ec_studio_review_recipient()
		&& ( '' !== ec_studio_review_dispatch_channel() || '' !== ec_studio_review_notify_channel() );
}

/**
 * Read a main-site post's current status.
 *
 * @param int $post_id Main-site post id.
 * @return string Status, or '' when missing/unresolvable.
 */
function ec_studio_review_dispatch_post_status( int $post_id ): string {
	$main_blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'main' ) : 0;
	if ( $post_id <= 0 || $main_blog_id <= 0 ) {
		return '';
	}

	$status = false;
	switch_to_blog( $main_blog_id );
	try {
		$status = get_post_status( $post_id );
	} finally {
		restore_current_blog();
	}

	return is_string( $status ) ? $status : '';
}

/**
 * Schedule a review dispatch after a successful compose write.
 *
 * @param array|string|\WP_Error $response     Cross-site write result.
 * @param string                 $status       Status that was written.
 * @param string                 $prior_status Main-site status before the write ('' on create).
 * @return string Outcome: scheduled|not_pending|unconfigured|duplicate|failed.
 */
function ec_studio_review_dispatch_maybe_schedule( $response, string $status, string $prior_status ): string {
	if ( 'pending' !== $status || ! is_array( $response ) ) {
		return 'not_pending';
	}

	$post_id      = isset( $response['id'] ) ? (int) $response['id'] : 0;
	$main_blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'main' ) : 0;
	if ( $post_id <= 0 || $main_blog_id <= 0 ) {
		return 'failed';
	}

	if ( ! ec_studio_review_dispatch_configured() ) {
		return 'unconfigured';
	}

	switch_to_blog( $main_blog_id );
	try {
		$marker = get_post_meta( $post_id, EC_STUDIO_REVIEW_DISPATCH_META, true );

		// Re-submitted while still pending: the existing session covers it.
		if ( is_array( $marker ) && ! empty( $marker ) && 'pending' === $prior_status ) {
			return 'duplicate';
		}

		$token = wp_generate_uuid4();
		update_post_meta(
			$post_id,
			EC_STUDIO_REVIEW_DISPATCH_META,
			array(
				'state'     => 'queued',
				'token'     => $token,
				'queued_at' => gmdate( 'c' ),
			)
		);
	} finally {
		restore_current_blog();
	}

	// The token makes each submission's event unique and lets the job ignore
	// events superseded by a later submission.
	$scheduled = wp_schedule_single_event( time(), EC_STUDIO_REVIEW_DISPATCH_HOOK, array( $post_id, $token ) );
	if ( true !== $scheduled ) {
		ec_studio_review_dispatch_clear_marker( $post_id, $token );
		return 'failed';
	}

	return 'scheduled';
}

/**
 * Delete the marker if it still carries the given token.
 *
 * @param int    $post_id Main-site post id.
 * @param string $token   Submission token.
 * @return void
 */
function ec_studio_review_dispatch_clear_marker( int $post_id, string $token ): void {
	$main_blog_id = (int) ec_get_blog_id( 'main' );
	if ( $main_blog_id <= 0 ) {
		return;
	}

	switch_to_blog( $main_blog_id );
	try {
		$marker = get_post_meta( $post_id, EC_STUDIO_REVIEW_DISPATCH_META, true );
		if ( is_array( $marker ) && ( $marker['token'] ?? '' ) === $token ) {
			delete_post_meta( $post_id, EC_STUDIO_REVIEW_DISPATCH_META );
		}
	} finally {
		restore_current_blog();
	}
}

/**
 * Async job: deliver the review dispatch for one submission.
 *
 * @param int         $post_id    Main-site post id.
 * @param string      $token      Submission token from the marker.
 * @param object|null $dispatcher Object with `execute( array $input )`
 *                                compatible with `agents/dispatch-message`.
 *                                Defaults to the registered ability.
 * @return array{outcome:string, dispatch:bool, notify:bool}
 */
function ec_studio_review_dispatch_run( $post_id, $token = '', $dispatcher = null ): array {
	$post_id = (int) $post_id;
	$token   = (string) $token;
	$result  = array(
		'outcome'  => 'skipped',
		'dispatch' => false,
		'notify'   => false,
	);

	$main_blog_id = function_exists( 'ec_get_blog_id' ) ? (int) ec_get_blog_id( 'main' ) : 0;
	if ( $post_id <= 0 || $main_blog_id <= 0 ) {
		return $result;
	}

	if ( ! ec_studio_review_dispatch_configured() ) {
		$result['outcome'] = 'unconfigured';
		ec_studio_review_dispatch_clear_marker( $post_id, $token );
		return $result;
	}

	$marker  = null;
	$context = null;
	switch_to_blog( $main_blog_id );
	try {
		$marker = get_post_meta( $post_id, EC_STUDIO_REVIEW_DISPATCH_META, true );
		$post   = get_post( $post_id );
		if ( $post instanceof \WP_Post && 'pending' === $post->post_status ) {
			$context = ec_studio_review_dispatch_context( $post, $main_blog_id );
		}
	} finally {
		restore_current_blog();
	}

	// Superseded, already dispatched, or no longer pending.
	if ( ! is_array( $marker ) || ( $marker['token'] ?? '' ) !== $token || 'queued' !== ( $marker['state'] ?? '' ) ) {
		return $result;
	}
	if ( null === $context ) {
		ec_studio_review_dispatch_clear_marker( $post_id, $token );
		$result['outcome'] = 'not_pending';
		return $result;
	}

	if ( null === $dispatcher && function_exists( 'wp_get_ability' ) ) {
		$dispatcher = wp_get_ability( 'agents/dispatch-message' );
	}
	if ( ! is_object( $dispatcher ) || ! method_exists( $dispatcher, 'execute' ) ) {
		ec_studio_review_dispatch_clear_marker( $post_id, $token );
		$result['outcome'] = 'dispatcher_unavailable';
		return $result;
	}

	$recipient = ec_studio_review_recipient();
	$metadata  = array(
		'source'  => EC_STUDIO_REVIEW_DISPATCH_SOURCE,
		'post_id' => $post_id,
	);

	ec_studio_review_dispatch_delivering( true );
	try {
		$result['dispatch'] = ec_studio_review_dispatch_send( $dispatcher, ec_studio_review_dispatch_channel(), $recipient, ec_studio_review_dispatch_prompt( $context ), $metadata );
		if ( ! $result['dispatch'] ) {
			$result['notify'] = ec_studio_review_dispatch_send( $dispatcher, ec_studio_review_notify_channel(), $recipient, ec_studio_review_dispatch_notice( $context ), $metadata );
		}
	} finally {
		ec_studio_review_dispatch_delivering( false );
	}

	if ( ! $result['dispatch'] && ! $result['notify'] ) {
		// Let a later submission retry.
		ec_studio_review_dispatch_clear_marker( $post_id, $token );
		$result['outcome'] = 'delivery_failed';
		return $result;
	}

	switch_to_blog( $main_blog_id );
	try {
		update_post_meta(
			$post_id,
			EC_STUDIO_REVIEW_DISPATCH_META,
			array(
				'state'         => 'dispatched',
				'token'         => $token,
				'queued_at'     => (string) ( $marker['queued_at'] ?? '' ),
				'dispatched_at' => gmdate( 'c' ),
				'via'           => $result['dispatch'] ? 'dispatch' : 'notify',
			)
		);
	} finally {
		restore_current_blog();
	}

	$result['outcome'] = 'delivered';
	return $result;
}
add_action( EC_STUDIO_REVIEW_DISPATCH_HOOK, 'ec_studio_review_dispatch_run', 10, 2 );

/**
 * Send one message through an `agents/dispatch-message` channel.
 *
 * @param object $dispatcher Dispatch-message compatible object.
 * @param string $channel    Channel ('' = skip).
 * @param string $recipient  Recipient.
 * @param string $message    Message body.
 * @param array  $metadata   Dispatch metadata (carries the source marker).
 * @return bool Whether the channel reported the message as sent.
 */
function ec_studio_review_dispatch_send( $dispatcher, string $channel, string $recipient, string $message, array $metadata ): bool {
	if ( '' === $channel || '' === $recipient ) {
		return false;
	}

	$response = $dispatcher->execute(
		array(
			'channel'   => $channel,
			'recipient' => $recipient,
			'message'   => $message,
			'metadata'  => $metadata,
		)
	);

	return is_array( $response ) && ! empty( $response['sent'] );
}

/**
 * Collect the submission facts for the prompt. Call while on the main site.
 *
 * @param \WP_Post $post         Main-site post.
 * @param int      $main_blog_id Main blog id.
 * @return array<string, mixed>
 */
function ec_studio_review_dispatch_context( \WP_Post $post, int $main_blog_id ): array {
	$submission   = get_post_meta( $post->ID, EC_STUDIO_SUBMISSION_META, true );
	$author_id    = (int) $post->post_author;
	$author       = $author_id > 0 ? get_userdata( $author_id ) : false;
	$submitted_at = is_array( $submission ) && ! empty( $submission['submitted_at'] ) ? (string) $submission['submitted_at'] : '';

	return array(
		'post_id'      => (int) $post->ID,
		'title'        => '' !== $post->post_title ? $post->post_title : '(untitled)',
		'edit_url'     => get_admin_url( $main_blog_id, 'post.php?post=' . (int) $post->ID . '&action=edit' ),
		'author_name'  => $author ? (string) $author->display_name : '(unknown)',
		'author_id'    => $author_id,
		'submitted_at' => $submitted_at,
	);
}

/**
 * Mention prefix for the configured reviewer, or ''.
 *
 * @return string
 */
function ec_studio_review_dispatch_mention_prefix(): string {
	$mention = ec_studio_review_mention();
	if ( '' === $mention ) {
		return '';
	}
	return ctype_digit( $mention ) ? '<@' . $mention . '> ' : $mention . ' ';
}

/**
 * Submission facts block shared by the prompt and the notice.
 *
 * @param array $context Submission context.
 * @return string[]
 */
function ec_studio_review_dispatch_fact_lines( array $context ): array {
	return array(
		'- Post ID: ' . (int) $context['post_id'],
		'- Title: ' . $context['title'],
		'- Edit URL: ' . $context['edit_url'],
		'- Author: ' . $context['author_name'] . ' (user id ' . (int) $context['author_id'] . ')',
		'- Submitted at: ' . ( '' !== $context['submitted_at'] ? $context['submitted_at'] : 'unknown' ),
	);
}

/**
 * Self-contained agent prompt for the editorial review session.
 *
 * @param array $context Submission context.
 * @return string
 */
function ec_studio_review_dispatch_prompt( array $context ): string {
	$lines = array_merge(
		array(
			ec_studio_review_dispatch_mention_prefix() . '📝 **Studio submission ready for editorial review.**',
			'',
			'A contributor submitted a post for review in Studio. It is pending on extrachill.com.',
			'',
			'**Submission:**',
		),
		ec_studio_review_dispatch_fact_lines( $context ),
		array(
			'',
			'**Editorial checklist.** Prep the post and report back for team approval. Do NOT publish unless a team member tells you to.',
			'1. Read the post and the contributor guidelines (https://docs.extrachill.com/studio/contributor-guidelines/), and confirm it meets the one-paragraph floor.',
			'2. Verify the show date/venue against the events calendar (events.extrachill.com); change relative dates ("last Wednesday") to absolute ones.',
			'3. Fix typos and punctuation, put song titles in quotes, and make the title clear. Never invent facts or experiences in the contributor\'s writing.',
			'4. Set the category (Concert Reviews for recaps); artist, venue, location, festival, and genre terms; and the excerpt.',
			'5. Featured image: pick the strongest photo, set it, and remove its duplicate from the body. Multiple photos go in a Gallery block.',
			'6. Confirm all images are main-site attachments (not Studio blog 12 uploads).',
			'7. Add internal links (artist/venue/related posts) and an external link (band/venue site).',
			'8. Post a summary (what changed, anything needing a judgment call) and wait for a team member to approve publishing.',
		)
	);

	return implode( "\n", $lines );
}

/**
 * Plain notice for the notify-only fallback channel.
 *
 * @param array $context Submission context.
 * @return string
 */
function ec_studio_review_dispatch_notice( array $context ): string {
	return implode(
		"\n",
		array_merge(
			array( ec_studio_review_dispatch_mention_prefix() . '📝 **Studio submission pending review.**', '' ),
			ec_studio_review_dispatch_fact_lines( $context )
		)
	);
}
