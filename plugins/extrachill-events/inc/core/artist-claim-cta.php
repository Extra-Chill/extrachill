<?php
/**
 * "Claim this artist" CTA on Events artist pages (extrachill#2232).
 *
 * Artist pages are page-cached for logged-out visitors, so the markup is the
 * same for every visitor. Auth is decided on click, on the server:
 *
 * 1. The CTA is a POST form to admin-post.php. Crawlers do not submit forms,
 *    so the 123k artist pages do not turn into CTA-click noise.
 * 2. The handler records `artist_claim_cta_clicked`, then sends a logged-out
 *    visitor to login/register with a return to the artist page, and a
 *    logged-in visitor straight back to it, both with `?artist_claim=1`.
 * 3. On that return (never page-cached: logged in, query string) the claim
 *    script reveals the claim form and submits it to
 *    `POST /extrachill/v1/artist-claims` (extrachill-api), which forwards it
 *    to the artist site's `extrachill/submit-artist-claim` ability. A REST
 *    nonce is fetched at submit time, so no nonce is ever in cached markup.
 *
 * Claiming grants nothing until an operator approves. Claim operations,
 * binding and verification signals live in extrachill-artist-platform
 * (inc/artist-claims/), active only on the artist site; the claim state is
 * resolved in-process through the shared extrachill-network resolver
 * (artist-claim-term-state.php, extrachill#2346). This file only renders
 * the entry point.
 *
 * Only extrachill theme design-system classes are used; layout comes from
 * the theme's global form styles. See ArtistClaimCtaTest.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/artist-claim-term-state.php';
require_once __DIR__ . '/artist-manager-url.php';

/** The admin-post action that receives a CTA click. */
const EXTRACHILL_EVENTS_ARTIST_CLAIM_ACTION = 'extrachill_artist_claim';

/** Query flag that opens the claim form on return. */
const EXTRACHILL_EVENTS_ARTIST_CLAIM_FLAG = 'artist_claim';

/** Surfaces the CTA renders on, recorded with the click (extrachill#2497). */
const EXTRACHILL_EVENTS_ARTIST_CLAIM_SOURCES = array( 'artist', 'event' );

/** How an artist without a website verifies: shown with the claim form and again after submitting. */
function extrachill_events_artist_claim_instagram_text(): string {
	return __( "No website? Send @extrachill a DM on Instagram from your band's account and mention your claim.", 'extrachill-events' );
}

/**
 * Normalize a CTA source to a known surface, defaulting to the artist page.
 *
 * @param mixed $source Raw source.
 */
function extrachill_events_artist_claim_source( $source ): string {
	$source = is_string( $source ) ? strtolower( trim( $source ) ) : '';
	return in_array( $source, EXTRACHILL_EVENTS_ARTIST_CLAIM_SOURCES, true ) ? $source : 'artist';
}

/**
 * The CTA root id for a surface.
 *
 * The artist page keeps `artist-claim`, the return anchor of a click. The
 * event page can list several artists, so each root gets a per-term id.
 *
 * @param WP_Term $term   Events artist term.
 * @param string  $source CTA surface.
 */
function extrachill_events_artist_claim_root_id( WP_Term $term, string $source = 'artist' ): string {
	return 'event' === extrachill_events_artist_claim_source( $source )
		? 'artist-claim-' . (int) $term->term_id
		: 'artist-claim';
}

/**
 * Whether an Events artist term can be offered for claiming.
 *
 * Depends only on the artist, never on the visitor, so cached pages stay
 * correct for everyone. A term already bound to an artist profile is
 * claimed, and is not offered again. When the state cannot be read (no
 * cross-site transport, artist site down) no CTA is shown.
 *
 * @param WP_Term $term Events artist term.
 */
function extrachill_events_artist_claim_available( WP_Term $term ): bool {
	if ( 'artist' !== $term->taxonomy ) {
		return false;
	}
	$state = extrachill_events_artist_claim_term_state( (int) $term->term_id );
	return ! is_wp_error( $state ) && 0 === (int) $state['artist_id'];
}

/**
 * The CTA markup. Identical for logged-in and logged-out visitors.
 *
 * @param WP_Term $term   Events artist term.
 * @param string  $source CTA surface: 'artist' (artist page) or 'event' (single event page).
 * @return string
 */
function extrachill_events_artist_claim_cta_markup( WP_Term $term, string $source = 'artist' ): string {
	$source  = extrachill_events_artist_claim_source( $source );
	$term_id = (int) $term->term_id;
	$name    = html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' );
	$field   = 'artist-claim-evidence-' . $term_id;

	ob_start();
	?>
	<div id="<?php echo esc_attr( extrachill_events_artist_claim_root_id( $term, $source ) ); ?>" data-artist-claim data-artist-term-id="<?php echo esc_attr( (string) $term_id ); ?>" data-submit-url="<?php echo esc_url( rest_url( 'extrachill/v1/artist-claims' ) ); ?>" data-nonce-url="<?php echo esc_url( admin_url( 'admin-ajax.php?action=rest-nonce' ) ); ?>">
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-artist-claim-start>
			<input type="hidden" name="action" value="<?php echo esc_attr( EXTRACHILL_EVENTS_ARTIST_CLAIM_ACTION ); ?>">
			<input type="hidden" name="artist_term_id" value="<?php echo esc_attr( (string) $term_id ); ?>">
			<input type="hidden" name="source" value="<?php echo esc_attr( $source ); ?>">
			<button type="submit" class="button-secondary button-small">
				<?php
				/* translators: %s: artist name. */
				echo esc_html( sprintf( __( 'Are you %s? Claim this artist', 'extrachill-events' ), $name ) );
				?>
			</button>
		</form>
		<form hidden data-artist-claim-form>
			<p>
				<label for="<?php echo esc_attr( $field ); ?>"><?php esc_html_e( 'Link to an official site or social profile (optional, helps us verify you)', 'extrachill-events' ); ?></label>
				<input type="url" id="<?php echo esc_attr( $field ); ?>" name="evidence_url" maxlength="500" placeholder="https://" aria-describedby="<?php echo esc_attr( $field . '-instagram' ); ?>">
			</p>
			<p id="<?php echo esc_attr( $field . '-instagram' ); ?>"><?php echo esc_html( extrachill_events_artist_claim_instagram_text() ); ?></p>
			<button type="submit" class="button-primary button-small"><?php esc_html_e( 'Submit claim for review', 'extrachill-events' ); ?></button>
		</form>
		<p class="notice notice-info" role="status" hidden data-artist-claim-status></p>
		<?php
		echo extrachill_events_artist_claim_manage_step_markup( $term ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
		if ( function_exists( 'extrachill_events_artist_claim_next_step_markup' ) ) {
			echo extrachill_events_artist_claim_next_step_markup( $term ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
		}
		?>
	</div>
	<?php
	return (string) ob_get_clean();
}

/**
 * The claim-confirmation manager step, hidden until the claim script reports
 * an approved claim (extrachill#2336).
 *
 * Points at the artist manager with the bound profile selected, else the
 * manager itself (the term is not bound yet when the CTA renders).
 * The binding is read across sites and the URL is built on Events, so this
 * works without extrachill-artist-platform loaded. Identical for every
 * visitor.
 *
 * @param WP_Term $term Events artist term.
 * @return string '' when the artist site URL cannot be resolved.
 */
function extrachill_events_artist_claim_manage_step_markup( WP_Term $term ): string {
	$url = extrachill_events_artist_manager_url( extrachill_events_artist_bound_profile_id_for_term( (int) $term->term_id ) );
	if ( '' === $url ) {
		return '';
	}
	return '<p hidden data-artist-claim-manage><a class="button-2 button-small" href="' . esc_url( $url ) . '">' . esc_html__( 'Manage your profile', 'extrachill-events' ) . '</a></p>';
}

/**
 * Render the CTA in the artist archive header.
 *
 * @hook extrachill_events_artist_archive_actions
 * @param mixed $term Events artist term.
 */
function extrachill_events_render_artist_claim_cta( $term ): void {
	if ( ! $term instanceof WP_Term || ! extrachill_events_artist_claim_available( $term ) ) {
		return;
	}
	extrachill_events_enqueue_artist_claim_script();
	echo extrachill_events_artist_claim_cta_markup( $term ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
}
add_action( 'extrachill_events_artist_archive_actions', 'extrachill_events_render_artist_claim_cta' );

/** Enqueue the claim script and its messages (identical for every visitor). */
function extrachill_events_enqueue_artist_claim_script(): void {
	$asset = 'assets/js/artist-claim.js';
	if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_URL' ) || ! file_exists( EXTRACHILL_EVENTS_PLUGIN_DIR . $asset ) ) {
		return;
	}
	wp_enqueue_script( 'extrachill-events-artist-claim', EXTRACHILL_EVENTS_PLUGIN_URL . $asset, array(), (string) filemtime( EXTRACHILL_EVENTS_PLUGIN_DIR . $asset ), true );
	wp_localize_script(
		'extrachill-events-artist-claim',
		'ecArtistClaim',
		array(
			'flag'     => EXTRACHILL_EVENTS_ARTIST_CLAIM_FLAG,
			'messages' => array(
				'sending'   => __( 'Sending your claim…', 'extrachill-events' ),
				/* translators: %d: claim number, filled in by the claim script. */
				'submitted' => __( 'Claim #%d is pending review by the Extra Chill team.', 'extrachill-events' ) . ' ' . extrachill_events_artist_claim_instagram_text(),
				'approved'  => __( 'You manage this artist. Head to your artist manager for your tools.', 'extrachill-events' ),
				'login'     => __( 'Your session expired. Log in again to claim this artist.', 'extrachill-events' ),
				'failed'    => __( 'Your claim could not be sent. Please try again.', 'extrachill-events' ),
			),
		)
	);
}

/**
 * Where a CTA click goes: login (with a return) when logged out, else the claim form.
 *
 * @param WP_Term $term    Events artist term.
 * @param int     $user_id Current user ID.
 * @return string
 */
function extrachill_events_artist_claim_destination( WP_Term $term, int $user_id ): string {
	$link   = get_term_link( $term );
	$link   = is_wp_error( $link ) ? home_url( '/' ) : (string) $link;
	$return = add_query_arg( EXTRACHILL_EVENTS_ARTIST_CLAIM_FLAG, '1', $link ) . '#artist-claim';
	if ( $user_id > 0 ) {
		return $return;
	}
	$login = home_url( user_trailingslashit( '/login' ) );
	return function_exists( 'ec_users_login_url_with_redirect' )
		? ec_users_login_url_with_redirect( $login, $return )
		: wp_login_url( $return );
}

/**
 * Handle a CTA click: count it, then route by auth state.
 *
 * Only a redirect and an analytics row follow, so no nonce is needed: the
 * claim itself is a separate authenticated, nonce-checked ability call.
 */
function extrachill_events_handle_artist_claim_click(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Click-through redirect; the claim is a separate nonce-checked call.
	$term_id = isset( $_POST['artist_term_id'] ) ? absint( wp_unslash( $_POST['artist_term_id'] ) ) : 0;
	$term    = $term_id > 0 ? get_term( $term_id, 'artist' ) : null;
	if ( ! $term instanceof WP_Term ) {
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Analytics label only, normalized to a fixed list.
	$source = isset( $_POST['source'] ) ? extrachill_events_artist_claim_source( sanitize_key( wp_unslash( $_POST['source'] ) ) ) : 'artist';
	extrachill_events_track_artist_claim_click( $term, get_current_user_id(), $source );
	wp_safe_redirect( extrachill_events_artist_claim_destination( $term, get_current_user_id() ) );
	exit;
}
add_action( 'admin_post_' . EXTRACHILL_EVENTS_ARTIST_CLAIM_ACTION, 'extrachill_events_handle_artist_claim_click' );
add_action( 'admin_post_nopriv_' . EXTRACHILL_EVENTS_ARTIST_CLAIM_ACTION, 'extrachill_events_handle_artist_claim_click' );

/**
 * Record `artist_claim_cta_clicked` with the anonymous visitor ID, so the
 * click before login stitches to the claim after it.
 *
 * @param WP_Term $term    Events artist term.
 * @param int     $user_id Current user ID (0 when logged out).
 * @param string  $source  CTA surface the click came from ('artist' or 'event').
 */
function extrachill_events_track_artist_claim_click( WP_Term $term, int $user_id, string $source = 'artist' ): void {
	if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( 'extrachill/track-analytics-event' ) ) {
		return;
	}
	$visitor_id = function_exists( 'extrachill_analytics_get_or_mint_visitor_id' ) ? (string) extrachill_analytics_get_or_mint_visitor_id() : '';
	wp_get_ability( 'extrachill/track-analytics-event' )->execute(
		array(
			'event_type' => defined( 'EC_ANALYTICS_EVENT_ARTIST_CLAIM_CTA_CLICKED' ) ? EC_ANALYTICS_EVENT_ARTIST_CLAIM_CTA_CLICKED : 'artist_claim_cta_clicked',
			'event_data' => array(
				'user_id'        => $user_id,
				'artist_term_id' => (int) $term->term_id,
				'source'         => extrachill_events_artist_claim_source( $source ),
			),
			'visitor_id' => $visitor_id,
		)
	);
}
