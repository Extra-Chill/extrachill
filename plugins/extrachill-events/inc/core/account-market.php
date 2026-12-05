<?php
/**
 * Account-backed event market integration.
 *
 * Extra Chill Users owns the private preference. This integration consumes its
 * resolved coordinates and feeds them into Data Machine Events' existing geo
 * inputs without teaching the generic event layer about accounts.
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/interactivity-subscription-toggle.php';

/**
 * Get the current user's resolved Local Scene.
 *
 * When the Users Ability is unavailable or returns an invalid/empty
 * preference, this fails open.
 *
 * @return array{lat: float|null, lon: float|null, slug: string, term_id: int, name: string, label: string, url: string}|null
 */
function extrachill_events_get_account_market(): ?array {
	static $markets = array();
	$user_id        = get_current_user_id();

	if ( array_key_exists( $user_id, $markets ) ) {
		return $markets[ $user_id ];
	}
	$markets[ $user_id ] = null;

	if ( ! is_user_logged_in() || ! function_exists( 'wp_get_ability' ) ) {
		return null;
	}

	$ability = wp_get_ability( 'extrachill/get-user-settings' );
	if ( ! $ability ) {
		return null;
	}

	$result = $ability->execute( array() );
	if ( is_wp_error( $result ) || ! is_array( $result ) || ! is_array( $result['local_scene'] ?? null ) ) {
		return null;
	}

	$location    = $result['local_scene'];
	$coordinates = is_array( $location['coordinates'] ?? null ) ? $location['coordinates'] : array();
	$lat         = filter_var( $coordinates['lat'] ?? null, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE );
	$lon         = filter_var( $coordinates['lon'] ?? null, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE );
	$term_id     = absint( $location['term_id'] ?? 0 );
	$slug        = sanitize_title( $location['slug'] ?? '' );
	$name        = sanitize_text_field( $location['name'] ?? '' );
	$hierarchy   = is_array( $location['hierarchy'] ?? null ) ? $location['hierarchy'] : array();
	$label       = sanitize_text_field( $hierarchy['label'] ?? $location['name'] ?? '' );
	$url         = esc_url_raw( $location['url'] ?? '' );

	if ( $term_id < 1 || '' === $slug ) {
		return null;
	}
	if ( null !== $lat && ( $lat < -90 || $lat > 90 ) ) {
		$lat = null;
	}
	if ( null !== $lon && ( $lon < -180 || $lon > 180 ) ) {
		$lon = null;
	}

	$markets[ $user_id ] = array(
		'lat'     => null !== $lat ? (float) $lat : null,
		'lon'     => null !== $lon ? (float) $lon : null,
		'slug'    => $slug,
		'term_id' => $term_id,
		'name'    => $name,
		'label'   => $label,
		'url'     => $url,
	);

	return $markets[ $user_id ];
}

/**
 * Whether this request explicitly opts out of account market fallback.
 */
function extrachill_events_is_exploring_all_markets(): bool {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only discovery preference.
	$value = isset( $_GET['explore_all'] ) && is_scalar( $_GET['explore_all'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['explore_all'] ) ) : '';

	return '1' === $value;
}

/**
 * Whether the request already carries an explicit location selection.
 */
function extrachill_events_has_explicit_market(): bool {
	if ( extrachill_events_is_exploring_all_markets() ) {
		return true;
	}

	if ( is_tax() ) {
		return true;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only calendar filters.
	if ( ! empty( $_GET['tax_filter'] ) ) {
		return true;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only geo parameters.
	$lat = isset( $_GET['lat'] ) ? sanitize_text_field( wp_unslash( $_GET['lat'] ) ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only geo parameters.
	$lng = isset( $_GET['lng'] ) ? sanitize_text_field( wp_unslash( $_GET['lng'] ) ) : '';
	return '' !== $lat && '' !== $lng;
}

/**
 * Whether this page owns the unscoped public calendar/map experience.
 *
 * Embedded calendars such as My Shows and related events have their own query
 * contracts and must not inherit a market fallback.
 */
function extrachill_events_supports_account_market(): bool {
	if ( function_exists( 'ec_is_events_site' ) && ! ec_is_events_site() ) {
		return false;
	}

	return is_front_page()
		|| ( function_exists( 'extrachill_events_is_all_events_page' ) && extrachill_events_is_all_events_page() )
		|| ( function_exists( 'extrachill_events_is_near_me_page' ) && extrachill_events_is_near_me_page() );
}

/**
 * Add account market defaults before the calendar request is parsed.
 *
 * Explicit request/archive state wins. Near Me receives geo defaults so browser
 * geolocation can replace them; other public calendar surfaces receive the
 * canonical taxonomy term. CalendarRequest sanitizes every injected value.
 *
 * @param array $query_args Assembled calendar request arguments.
 * @param array $context    Calendar render context.
 * @return array
 */
function extrachill_events_calendar_account_market_defaults( array $query_args, array $context ): array {
	if ( ! extrachill_events_supports_account_market() || extrachill_events_is_exploring_all_markets() || ! empty( $context['archive_term'] ) || ! empty( $query_args['tax_filter'] ) ) {
		return $query_args;
	}

	if ( ! empty( $query_args['lat'] ) || ! empty( $query_args['lng'] ) ) {
		return $query_args;
	}

	$market = extrachill_events_get_account_market();
	if ( null === $market ) {
		return $query_args;
	}

	if ( function_exists( 'extrachill_events_is_near_me_page' ) && extrachill_events_is_near_me_page() ) {
		if ( null !== $market['lat'] && null !== $market['lon'] ) {
			$query_args += array(
				'lat' => $market['lat'],
				'lng' => $market['lon'],
			);
		}
	} else {
		$query_args += array(
			'tax_filter' => array(
				'location' => array( $market['term_id'] ),
			),
		);
	}

	return $query_args;
}
add_filter( 'data_machine_events_calendar_request_args', 'extrachill_events_calendar_account_market_defaults', 10, 2 );

/**
 * Use the account market as a map center only when no stronger context exists.
 *
 * @param mixed $center  Existing map center.
 * @param array $context Map render context.
 * @return mixed
 */
function extrachill_events_account_market_map_center( $center, array $context ) {
	if ( null !== $center || ! extrachill_events_supports_account_market() || ! empty( $context['is_taxonomy'] ) || extrachill_events_has_explicit_market() ) {
		return $center;
	}

	$market = extrachill_events_get_account_market();
	if ( null === $market || null === $market['lat'] || null === $market['lon'] ) {
		return $center;
	}

	return array(
		'lat' => $market['lat'],
		'lon' => $market['lon'],
	);
}
add_filter( 'data_machine_events_map_center', 'extrachill_events_account_market_map_center', 5, 2 );

/**
 * Render account market context on primary Events discovery surfaces.
 */
function extrachill_events_render_account_market_context(): void {
	if ( is_front_page() || ! extrachill_events_supports_account_market() || is_tax() || ( extrachill_events_has_explicit_market() && ! extrachill_events_is_exploring_all_markets() ) ) {
		return;
	}

	$community_url = ec_get_site_url( 'community' );
	$settings_url  = untrailingslashit( $community_url ) . '/settings#tab-account-details';
	$current_url   = remove_query_arg( 'explore_all' );
	$explore_url   = add_query_arg( 'explore_all', '1', $current_url );
	$market        = extrachill_events_get_account_market();
	$is_logged_in  = is_user_logged_in();
	$is_exploring  = extrachill_events_is_exploring_all_markets();
	?>
	<aside class="events-market-context<?php echo $is_logged_in ? '' : ' events-market-context--quiet'; ?>" aria-label="<?php esc_attr_e( 'Event location preference', 'extrachill-events' ); ?>" role="status">
		<div class="events-market-context__copy">
			<?php if ( $market && $is_exploring ) : ?>
				<strong><?php esc_html_e( 'Exploring all locations', 'extrachill-events' ); ?></strong>
				<span><?php esc_html_e( 'Your Local Scene is still available whenever you want to focus the calendar again.', 'extrachill-events' ); ?></span>
			<?php elseif ( $market ) : ?>
				<strong>
					<?php
					printf(
						/* translators: %s: Market hierarchy label. */
						esc_html__( 'Showing events for %s', 'extrachill-events' ),
						esc_html( '' !== $market['label'] ? $market['label'] : $market['slug'] )
					);
					?>
				</strong>
			<?php elseif ( $is_logged_in ) : ?>
				<strong><?php esc_html_e( 'Focus Events around your city', 'extrachill-events' ); ?></strong>
				<span><?php esc_html_e( 'Set your Local Scene once and use it across devices.', 'extrachill-events' ); ?></span>
			<?php else : ?>
				<span><?php esc_html_e( 'Sign in to save your Local Scene across devices.', 'extrachill-events' ); ?></span>
			<?php endif; ?>
		</div>
		<div class="events-market-context__actions">
			<?php if ( $market && $is_exploring ) : ?>
				<a href="<?php echo esc_url( $current_url ); ?>"><?php esc_html_e( 'Use my Local Scene', 'extrachill-events' ); ?></a>
				<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Change Local Scene', 'extrachill-events' ); ?></a>
			<?php elseif ( $market ) : ?>
				<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Change Local Scene', 'extrachill-events' ); ?></a>
				<a href="<?php echo esc_url( $explore_url ); ?>"><?php esc_html_e( 'Explore all locations', 'extrachill-events' ); ?></a>
			<?php elseif ( $is_logged_in ) : ?>
				<a class="button-primary button-small" href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Set Local Scene', 'extrachill-events' ); ?></a>
			<?php else : ?>
				<a href="<?php echo esc_url( wp_login_url( $current_url ) ); ?>"><?php esc_html_e( 'Sign in', 'extrachill-events' ); ?></a>
			<?php endif; ?>
		</div>
	</aside>
	<?php
}

/**
 * Render the progressive homepage market router.
 *
 * @param array $locations Canonical active city rows ordered by upcoming count.
 */
function extrachill_events_render_home_market_router( array $locations ): void {
	if ( ! is_front_page() || ! extrachill_events_supports_account_market() ) {
		return;
	}

	$community_url = ec_get_site_url( 'community' );
	$settings_url  = untrailingslashit( $community_url ) . '/settings#tab-account-details';
	$market        = extrachill_events_get_account_market();
	$is_logged_in  = is_user_logged_in();
	$market_count  = 0;
	$market_name   = $market ? $market['name'] : '';
	foreach ( $locations as $location ) {
		if ( $market && (int) $location['term_id'] === (int) $market['term_id'] ) {
			$market_count = (int) $location['count'];
			$market_name  = (string) $location['name'];
			break;
		}
	}
	$sample_min_events = (int) apply_filters( 'extrachill_events_badge_min_count', 20 );
	$sample            = array_values(
		array_filter(
			$locations,
			static function ( array $location ) use ( $market, $sample_min_events ): bool {
				$is_other_market = ! $market || (int) $location['term_id'] !== (int) $market['term_id'];
				return $is_other_market && (int) $location['count'] >= $sample_min_events;
			}
		)
	);
	$sample            = array_slice( $sample, 0, 8 );
	?>
	<section class="events-home-router ec-edge-gutter" aria-labelledby="events-market-heading">
		<div class="events-home-router__heading">
		<?php if ( $market ) : ?>
			<h2 id="events-market-heading"><?php esc_html_e( 'Your Local Scene', 'extrachill-events' ); ?></h2>
		<?php elseif ( $is_logged_in ) : ?>
			<h2 id="events-market-heading"><?php esc_html_e( 'Choose your Local Scene', 'extrachill-events' ); ?></h2>
			<p><?php esc_html_e( 'Find a city now, or set your Local Scene to put it first on every visit.', 'extrachill-events' ); ?> <a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Set Local Scene', 'extrachill-events' ); ?></a></p>
		<?php else : ?>
			<h2 id="events-market-heading"><?php esc_html_e( 'Find shows', 'extrachill-events' ); ?></h2>
			<p><?php esc_html_e( 'Search without an account.', 'extrachill-events' ); ?> <a href="<?php echo esc_url( wp_login_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Sign in to save your Local Scene', 'extrachill-events' ); ?></a></p>
		<?php endif; ?>
		</div>

		<form class="events-location-search" role="search" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>">
			<label for="events-location-search"><?php esc_html_e( 'Search shows', 'extrachill-events' ); ?></label>
			<div class="events-location-search__controls">
				<input id="events-location-search" name="<?php echo esc_attr( EXTRACHILL_EVENTS_HOME_SEARCH_PARAM ); ?>" type="search" autocomplete="off" required placeholder="<?php esc_attr_e( 'City, venue, artist, or show', 'extrachill-events' ); ?>">
				<button class="button-primary button-small" type="submit"><?php esc_html_e( 'Search', 'extrachill-events' ); ?></button>
			</div>
		</form>
		<?php if ( function_exists( 'extrachill_events_docs_url' ) ) : ?>
			<p><a href="<?php echo esc_url( extrachill_events_docs_url( 'finding-live-music' ) ); ?>"><?php esc_html_e( 'Search tips', 'extrachill-events' ); ?></a></p>
		<?php endif; ?>

		<?php if ( $market ) : ?>
			<article class="events-primary-market">
				<div>
					<span class="events-primary-market__eyebrow"><?php esc_html_e( 'Your Local Scene', 'extrachill-events' ); ?></span>
					<?php $palette_class = function_exists( 'extrachill_taxonomy_badge_palette_class' ) ? ' ' . extrachill_taxonomy_badge_palette_class( 'location', $market['slug'] ) : ''; ?>
					<?php if ( '' !== $market['url'] ) : ?>
						<a href="<?php echo esc_url( $market['url'] ); ?>" class="taxonomy-badge badge-large location-badge location-<?php echo esc_attr( $market['slug'] . $palette_class ); ?>"><?php echo esc_html( '' !== $market_name ? $market_name : $market['slug'] ); ?></a>
					<?php else : ?>
						<span class="taxonomy-badge badge-large location-badge location-<?php echo esc_attr( $market['slug'] . $palette_class ); ?>"><?php echo esc_html( '' !== $market_name ? $market_name : $market['slug'] ); ?></span>
					<?php endif; ?>
					<?php if ( $market_count > 0 ) : ?>
						<p><?php echo esc_html( sprintf( /* translators: %s: Number of upcoming events. */ _n( '%s upcoming event', '%s upcoming events', $market_count, 'extrachill-events' ), number_format_i18n( $market_count ) ) ); ?></p>
					<?php endif; ?>
				</div>
				<nav class="events-primary-market__links" aria-label="<?php esc_attr_e( 'Local Scene event views', 'extrachill-events' ); ?>">
					<a href="<?php echo esc_url( trailingslashit( $market['url'] ) . 'tonight' ); ?>"><?php esc_html_e( 'Tonight', 'extrachill-events' ); ?></a>
					<a href="<?php echo esc_url( trailingslashit( $market['url'] ) . 'this-weekend' ); ?>"><?php esc_html_e( 'This Weekend', 'extrachill-events' ); ?></a>
					<a href="<?php echo esc_url( $market['url'] ); ?>"><?php esc_html_e( 'City calendar', 'extrachill-events' ); ?></a>
					<a href="<?php echo esc_url( $settings_url ); ?>"><?php esc_html_e( 'Change Local Scene', 'extrachill-events' ); ?></a>
				</nav>
			</article>
		<?php endif; ?>

		<?php if ( $sample ) : ?>
			<div class="events-market-sample">
				<h3><?php echo esc_html( $market ? __( 'Explore other active scenes', 'extrachill-events' ) : __( 'Active scenes', 'extrachill-events' ) ); ?></h3>
				<div class="taxonomy-badges">
					<?php foreach ( $sample as $location ) : ?>
						<?php $palette_class = function_exists( 'extrachill_taxonomy_badge_palette_class' ) ? ' ' . extrachill_taxonomy_badge_palette_class( 'location', $location['slug'] ) : ''; ?>
						<a href="<?php echo esc_url( $location['url'] ); ?>" class="taxonomy-badge location-badge location-<?php echo esc_attr( $location['slug'] . $palette_class ); ?>"><?php echo esc_html( $location['name'] ); ?> (<?php echo esc_html( number_format_i18n( $location['count'] ) ); ?>)</a>
					<?php endforeach; ?>
				</div>
			</div>
		<?php endif; ?>

		<div class="events-home-router__paths">
			<a href="<?php echo esc_url( home_url( '/near-me' ) ); ?>"><?php esc_html_e( 'Shows near me', 'extrachill-events' ); ?> &rarr;</a>
			<a href="<?php echo esc_url( home_url( '/location' ) ); ?>"><?php esc_html_e( 'Browse all locations', 'extrachill-events' ); ?> &rarr;</a>
			<a href="<?php echo esc_url( home_url( '/all' ) ); ?>"><?php esc_html_e( 'See every event', 'extrachill-events' ); ?> &rarr;</a>
		</div>
	</section>
	<?php
}

/**
 * Get a selectable city from the current location archive.
 */
function extrachill_events_get_archive_scene_term(): ?WP_Term {
	if ( ! is_tax( 'location' ) ) {
		return null;
	}

	$term = get_queried_object();
	if ( ! $term instanceof WP_Term || count( get_ancestors( $term->term_id, 'location', 'taxonomy' ) ) < 2 ) {
		return null;
	}

	return $term;
}

/**
 * Save an explicitly selected archive city through the Users settings Ability.
 *
 * @param WP_Term $term  Selected city term.
 * @param string  $nonce Submitted nonce.
 * @return bool Whether the preference was saved.
 */
function extrachill_events_update_archive_scene( WP_Term $term, string $nonce ): bool {
	if ( ! is_user_logged_in() || ! wp_verify_nonce( $nonce, 'extrachill_events_save_scene_' . $term->term_id ) || ! function_exists( 'wp_get_ability' ) ) {
		return false;
	}

	$ability = wp_get_ability( 'extrachill/update-user-settings' );
	if ( ! $ability ) {
		return false;
	}

	return ! is_wp_error( $ability->execute( array( 'local_scene' => $term->slug ) ) );
}

/**
 * Build the signed continuation URL for an explicit archive intent.
 *
 * The signed envelope is carried by the existing auth continuation rather than
 * stored by Events. It is deliberately short-lived and scoped to one term and
 * one action. It is minted server-side only, when a visitor follows the stable
 * intent link (extrachill_events_archive_intent_request_url()); rendered pages
 * never carry it, so crawlers cannot multiply unique login URLs.
 *
 * The same envelope also serves single event pages (extrachill-events#962):
 * pass the event permalink as `$return_url` and the continuation lands back
 * on that event instead of the city archive. The signature binds term, intent
 * and expiry only, so verification is identical on either surface.
 *
 * @param WP_Term $term       Location term.
 * @param string  $intent     Either save_scene or subscribe_digest.
 * @param string  $return_url Optional same-site page to return to. Defaults to the term archive.
 * @return string|null Signed continuation URL, or null for an invalid intent or term link.
 */
function extrachill_events_archive_intent_continuation_url( WP_Term $term, string $intent, string $return_url = '' ): ?string {
	$archive_url = '' !== $return_url ? $return_url : get_term_link( $term );
	if ( is_wp_error( $archive_url ) || ! in_array( $intent, array( 'save_scene', 'subscribe_digest' ), true ) ) {
		return null;
	}

	$token = extrachill_sign(
		'events.archive_intent',
		array(
			'intent' => $intent,
			'term'   => $term->slug,
		),
		15 * 60
	);

	return add_query_arg(
		array(
			'ec_events_intent' => $token,
		),
		$archive_url
	);
}

/**
 * Build the login URL that carries a freshly signed archive intent.
 *
 * @param WP_Term $term       Location term.
 * @param string  $intent     Either save_scene or subscribe_digest.
 * @param string  $return_url Optional same-site page to return to. Defaults to the term archive.
 * @return string Login URL.
 */
function extrachill_events_archive_intent_login_url( WP_Term $term, string $intent, string $return_url = '' ): string {
	$continuation = extrachill_events_archive_intent_continuation_url( $term, $intent, $return_url );

	return wp_login_url( null === $continuation ? home_url( '/' ) : $continuation );
}

/**
 * Build the stable, crawl-safe link for an archive intent.
 *
 * Rendered pages never carry a signed token: every render of the same page
 * yields the same href, one per (term, intent, return page), so crawlers can
 * deduplicate it. The short-lived signed envelope is minted only when the
 * link is followed (see extrachill_events_resolve_archive_intent_request()).
 *
 * @param WP_Term $term       Location term.
 * @param string  $intent     Either save_scene or subscribe_digest.
 * @param string  $return_url Optional same-site page to return to. Defaults to the term archive.
 * @return string Stable intent request URL.
 */
function extrachill_events_archive_intent_request_url( WP_Term $term, string $intent, string $return_url = '' ): string {
	$page_url = '' !== $return_url ? $return_url : get_term_link( $term );
	if ( is_wp_error( $page_url ) || ! in_array( $intent, array( 'save_scene', 'subscribe_digest' ), true ) ) {
		return wp_login_url( home_url( '/' ) );
	}

	return add_query_arg( 'ec_events_intent_request', $intent, $page_url );
}

/**
 * Resolve a followed stable intent link into its signed continuation.
 *
 * Logged-out visitors are sent to login carrying a freshly signed intent.
 * Logged-in visitors skip login and land straight on the signed continuation,
 * which renders the same explicit confirmation as after login.
 *
 * Applies on selectable city archives and on single event pages whose
 * location is a city.
 *
 * @return string|null Redirect target, or null when the request is not an intent request.
 */
function extrachill_events_resolve_archive_intent_request(): ?string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request; it only mints a signed continuation, never mutates state.
	$intent = isset( $_GET['ec_events_intent_request'] ) && is_scalar( $_GET['ec_events_intent_request'] ) ? sanitize_key( (string) wp_unslash( $_GET['ec_events_intent_request'] ) ) : '';
	if ( '' === $intent ) {
		return null;
	}

	$term       = extrachill_events_get_archive_scene_term();
	$return_url = '';
	if ( null === $term && is_singular( 'data_machine_events' ) && function_exists( 'extrachill_events_get_event_scene_term' ) ) {
		$post_id    = (int) get_queried_object_id();
		$term       = extrachill_events_get_event_scene_term( $post_id );
		$return_url = (string) get_permalink( $post_id );
	}
	if ( null === $term ) {
		return null;
	}

	$page_url = '' !== $return_url ? $return_url : get_term_link( $term );
	if ( is_wp_error( $page_url ) ) {
		return null;
	}

	$continuation = extrachill_events_archive_intent_continuation_url( $term, $intent, $page_url );
	if ( null === $continuation ) {
		// Unknown intent: drop the parameter and land on the plain page.
		return $page_url;
	}

	return is_user_logged_in() ? $continuation : wp_login_url( $continuation );
}

/**
 * Redirect a followed stable intent link to its signed continuation.
 *
 * @hook template_redirect
 */
function extrachill_events_handle_archive_intent_request(): void {
	$target = extrachill_events_resolve_archive_intent_request();
	if ( null === $target ) {
		return;
	}

	nocache_headers();
	wp_safe_redirect( $target );
	exit;
}
add_action( 'template_redirect', 'extrachill_events_handle_archive_intent_request', 4 );

/**
 * Read and validate the current archive auth intent.
 *
 * @param WP_Term $term Location term.
 * @return string|null Valid intent, or null when absent or invalid.
 */
function extrachill_events_get_archive_auth_intent( WP_Term $term ): ?string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The signed token is verified below; this is a read-only continuation.
	$token  = isset( $_GET['ec_events_intent'] ) && is_string( $_GET['ec_events_intent'] ) ? wp_unslash( $_GET['ec_events_intent'] ) : '';
	$claims = extrachill_verify( 'events.archive_intent', $token );
	if ( null === $claims || ( $claims['term'] ?? null ) !== $term->slug || ! in_array( $claims['intent'] ?? null, array( 'save_scene', 'subscribe_digest' ), true ) ) {
		return null;
	}

	return $claims['intent'];
}

/**
 * Return the archive URL without continuation parameters.
 *
 * @param WP_Term $term Location term.
 * @param string  $url  Optional page URL to clean instead of the term archive.
 * @return string Clean archive URL.
 */
function extrachill_events_archive_intent_clean_url( WP_Term $term, string $url = '' ): string {
	$url = '' !== $url ? $url : get_term_link( $term );
	return is_wp_error( $url ) ? home_url( '/' ) : remove_query_arg( array( 'ec_events_intent', 'ec_events_intent_expires', 'ec_events_intent_signature', 'ec_events_intent_request' ), $url );
}

/**
 * Handle the archive Local Scene form submission.
 */
function extrachill_events_handle_archive_scene_update(): void {
	$term           = extrachill_events_get_archive_scene_term();
	$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
	if ( null === $term || 'POST' !== $request_method || ! isset( $_POST['extrachill_events_scene_action'] ) || ! isset( $_POST['extrachill_events_scene_nonce'] ) ) {
		return;
	}

	$nonce       = is_scalar( $_POST['extrachill_events_scene_nonce'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['extrachill_events_scene_nonce'] ) ) : '';
	$archive_url = get_term_link( $term );
	if ( is_wp_error( $archive_url ) ) {
		return;
	}
	$scene_action = is_scalar( $_POST['extrachill_events_scene_action'] ) ? sanitize_key( (string) wp_unslash( $_POST['extrachill_events_scene_action'] ) ) : '';
	$nonce_action = 'subscribe_digest' === $scene_action ? 'extrachill_events_subscribe_scene_' . $term->term_id : 'extrachill_events_save_scene_' . $term->term_id;
	if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
		wp_safe_redirect( add_query_arg( 'scene_status', 'failed', $archive_url ) );
		exit;
	}

	if ( function_exists( 'extrachill_events_digest_subscription_context' ) ) {
		extrachill_events_digest_subscription_context( array( 'surface' => 'location_archive' ) );
	}

	$scene_nonce          = 'subscribe_digest' === $scene_action ? wp_create_nonce( 'extrachill_events_save_scene_' . $term->term_id ) : $nonce;
	$saved                = 'save' === $scene_action || 'subscribe_digest' === $scene_action ? extrachill_events_update_archive_scene( $term, $scene_nonce ) : false;
	$subscription_ability = 'subscribe_digest' === $scene_action && $saved && function_exists( 'wp_get_ability' ) ? wp_get_ability( 'extrachill/entity-subscribe' ) : null;
	$subscription_result  = $subscription_ability ? $subscription_ability->execute(
		array(
			'entity_type' => 'local_scene_digest',
			'taxonomy'    => 'location',
			'slug'        => sanitize_title( $term->slug ),
		)
	) : null;
	$subscribed           = 'subscribe_digest' === $scene_action && ! is_wp_error( $subscription_result ) && is_array( $subscription_result ) && ! empty( $subscription_result['subscribed'] );
	$status               = 'subscribe_digest' === $scene_action ? ( $subscribed ? 'subscribed' : ( $saved ? 'scene_saved' : 'failed' ) ) : ( $saved ? 'saved' : 'failed' );
	wp_safe_redirect( add_query_arg( 'scene_status', $status, $archive_url ) );
	exit;
}
add_action( 'template_redirect', 'extrachill_events_handle_archive_scene_update', 5 );

/**
 * Render the single merged scene prompt on selectable city archives.
 *
 * Merges the two prompts that previously stacked above the calendar (#847) —
 * the "save this scene" CTA and the Local Scene digest opt-in — into ONE
 * compact panel rendered BELOW the event listings, so a first-time visitor is
 * never asked to sign in before seeing a single show. Both underlying
 * capabilities are preserved: saving the city to the account AND subscribing
 * to its weekly digest email + in-app updates.
 *
 * Copy is plain-language on purpose: "Local Scene" is unexplained product
 * jargon at this point in the journey, so the panel says "city" and leads
 * with the concrete value ("Get {city} shows in your inbox").
 *
 * State machine (first match wins):
 *   - signed save/subscribe continuation → explicit confirm (autofocus).
 *   - failed update flash                → error + retry affordance.
 *   - subscribed / scene_saved / saved   → outcome + live digest toggle.
 *   - current scene                      → live digest toggle.
 *   - otherwise (logged in)              → save form.
 *   - logged out                         → one panel, two stable intent links:
 *                                          subscribe (primary) / save (secondary).
 *
 * The live digest toggle is the `extrachill/events` subscription-toggle
 * piece (assets/js/interactivity/subscription-toggle.js): this aside is the
 * interactive root carrying the toggle context, the status span binds
 * `context.status`, and extrachill_events_render_local_scene_digest_control()
 * prints the button. The aside runs through the directive processor so the
 * first paint matches the hydrated state.
 *
 * @hook extrachill_archive_below_calendar
 */
function extrachill_events_render_archive_scene_cta(): void {
	$term = extrachill_events_get_archive_scene_term();
	if ( null === $term ) {
		return;
	}

	$archive_url = get_term_link( $term );
	if ( is_wp_error( $archive_url ) ) {
		return;
	}
	$is_logged_in = is_user_logged_in();
	$intent       = ! $is_logged_in ? null : extrachill_events_get_archive_auth_intent( $term );
	$current      = extrachill_events_get_account_market();
	$is_current   = $current && (int) $current['term_id'] === (int) $term->term_id;
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flash status set by this handler's nonce-protected redirect.
	$status = isset( $_GET['scene_status'] ) && is_scalar( $_GET['scene_status'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['scene_status'] ) ) : '';

	if ( $is_logged_in ) {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
	}

	$has_digest_control = $is_logged_in && null === $intent && $is_current;
	$digest_control     = $has_digest_control ? ' data-local-scene-digest-control' . extrachill_events_subscription_toggle_attributes(
		array(
			'slug'   => (string) $term->slug,
			'status' => __( 'Checking your subscription…', 'extrachill-events' ),
		)
	) : '';
	ob_start();
	?>
	<aside class="events-market-context<?php echo $is_logged_in ? '' : ' events-market-context--quiet'; ?>"<?php echo $digest_control; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attributes escaped by the toggle helper. ?> role="status" aria-live="polite" aria-label="<?php esc_attr_e( 'City preference and weekly email', 'extrachill-events' ); ?>">
		<div class="events-market-context__copy">
			<?php if ( ! $is_logged_in ) : ?>
				<strong><?php echo esc_html( sprintf( /* translators: %s: City name. */ __( 'Get %s shows in your inbox', 'extrachill-events' ), $term->name ) ); ?></strong>
				<span><?php echo esc_html( sprintf( /* translators: %s: City name. */ __( 'One email a week with upcoming shows in %s. Just your email, unsubscribe any time.', 'extrachill-events' ), $term->name ) ); ?></span>
			<?php elseif ( 'subscribe_digest' === $intent ) : ?>
				<strong><?php echo esc_html( sprintf( /* translators: %s: City name. */ __( 'Turn on the weekly email for %s?', 'extrachill-events' ), $term->name ) ); ?></strong>
				<span><?php echo esc_html( sprintf( /* translators: %s: City name. */ __( 'This saves %s to your account and subscribes you to its weekly email and in-app updates. Nothing changes until you confirm.', 'extrachill-events' ), $term->name ) ); ?></span>
			<?php elseif ( 'save_scene' === $intent ) : ?>
				<strong><?php echo esc_html( sprintf( /* translators: %s: City name. */ __( 'Save %s to your account?', 'extrachill-events' ), $term->name ) ); ?></strong>
				<span><?php esc_html_e( 'You asked to save this city before signing in.', 'extrachill-events' ); ?></span>
			<?php elseif ( 'subscribed' === $status ) : ?>
				<strong><?php echo esc_html( sprintf( /* translators: %s: City name. */ __( 'Weekly email + updates for %s', 'extrachill-events' ), $term->name ) ); ?></strong>
				<span><?php esc_html_e( 'Weekly email and in-app updates are on for this city.', 'extrachill-events' ); ?></span>
			<?php elseif ( 'scene_saved' === $status ) : ?>
				<strong><?php echo esc_html( sprintf( /* translators: %s: City name. */ __( '%s is saved to your account', 'extrachill-events' ), $term->name ) ); ?></strong>
				<span><?php esc_html_e( 'The weekly email could not be turned on. Please try subscribing again.', 'extrachill-events' ); ?></span>
			<?php elseif ( $is_current ) : ?>
				<strong><?php echo esc_html( sprintf( /* translators: %s: City name. */ __( 'Weekly email + updates for %s', 'extrachill-events' ), $term->name ) ); ?></strong>
				<?php if ( 'failed' === $status ) : ?>
					<span><?php esc_html_e( 'We could not complete that update. Nothing was changed. Please try again.', 'extrachill-events' ); ?></span>
				<?php else : ?>
					<span><?php esc_html_e( 'This city is saved to your account.', 'extrachill-events' ); ?></span>
				<?php endif; ?>
			<?php else : ?>
				<strong><?php echo esc_html( sprintf( /* translators: %s: City name. */ __( 'Save %s to your account?', 'extrachill-events' ), $term->name ) ); ?></strong>
				<?php if ( 'failed' === $status ) : ?>
					<span><?php esc_html_e( 'We could not complete that update. Nothing was changed. Please try again.', 'extrachill-events' ); ?></span>
				<?php else : ?>
					<span><?php echo esc_html( sprintf( /* translators: %s: City name. */ __( 'Saving %s focuses the calendar on it and unlocks a weekly email of new shows.', 'extrachill-events' ), $term->name ) ); ?></span>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( $has_digest_control ) : ?>
				<span<?php echo extrachill_events_subscription_toggle_status_attribute(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static attribute markup. ?>><?php esc_html_e( 'Checking your subscription…', 'extrachill-events' ); ?></span>
			<?php endif; ?>
		</div>
		<div class="events-market-context__actions">
			<?php if ( ! $is_logged_in ) : ?>
				<?php do_action( 'extrachill_events_render_guest_digest_form', $term, 'archive_scene' ); ?>
				<a rel="nofollow" href="<?php echo esc_url( extrachill_events_archive_intent_request_url( $term, 'subscribe_digest' ) ); ?>"><?php esc_html_e( 'Sign in for the weekly email', 'extrachill-events' ); ?></a>
				<a rel="nofollow" href="<?php echo esc_url( extrachill_events_archive_intent_request_url( $term, 'save_scene' ) ); ?>"><?php esc_html_e( 'Save this city', 'extrachill-events' ); ?></a>
			<?php elseif ( 'subscribe_digest' === $intent ) : ?>
				<form method="post" action="<?php echo esc_url( extrachill_events_archive_intent_clean_url( $term ) ); ?>">
					<input type="hidden" name="extrachill_events_scene_action" value="subscribe_digest">
					<input type="hidden" name="extrachill_events_scene_nonce" value="<?php echo esc_attr( wp_create_nonce( 'extrachill_events_subscribe_scene_' . $term->term_id ) ); ?>">
					<button class="button-primary button-small" type="submit" autofocus><?php esc_html_e( 'Confirm: save and subscribe', 'extrachill-events' ); ?></button>
				</form>
			<?php elseif ( 'save_scene' === $intent ) : ?>
				<form method="post" action="<?php echo esc_url( extrachill_events_archive_intent_clean_url( $term ) ); ?>">
					<?php wp_nonce_field( 'extrachill_events_save_scene_' . $term->term_id, 'extrachill_events_scene_nonce' ); ?>
					<input type="hidden" name="extrachill_events_scene_action" value="save">
					<button class="button-primary button-small" type="submit" autofocus><?php esc_html_e( 'Confirm: save this city', 'extrachill-events' ); ?></button>
				</form>
			<?php elseif ( $has_digest_control ) : ?>
				<?php extrachill_events_render_local_scene_digest_control(); ?>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( $archive_url ); ?>">
					<?php wp_nonce_field( 'extrachill_events_save_scene_' . $term->term_id, 'extrachill_events_scene_nonce' ); ?>
					<input type="hidden" name="extrachill_events_scene_action" value="save">
					<button class="button-primary button-small" type="submit"><?php esc_html_e( 'Make this my city', 'extrachill-events' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
	</aside>
	<?php
	$html = (string) ob_get_clean();
	echo $has_digest_control ? extrachill_events_interactivity_render( $html ) : $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup escaped while buffering.
}
add_action( 'extrachill_archive_below_calendar', 'extrachill_events_render_archive_scene_cta', 10 );
