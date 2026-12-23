<?php
/**
 * Homepage Action Hooks
 *
 * Centralized hook registrations for artist platform homepage functionality.
 *
 * @package ExtraChillArtistPlatform
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve the public homepage example from an artist profile ID.
 *
 * @return array|null Public example data, or null when unavailable.
 */
function ec_artist_home_example() {
	$example = apply_filters( 'extrachill_artist_home_example', array( 'artist_id' => 13731 ) );
	// get_post( 0 ) would return the current post.
	$artist_id = absint( $example['artist_id'] ?? 0 );
	$artist    = $artist_id ? get_post( $artist_id ) : null;
	if ( ! $artist || 'publish' !== $artist->post_status ) {
		return null;
	}

	$link_page_id = apply_filters( 'ec_get_link_page_id', $artist->ID );
	$link_url     = $link_page_id && function_exists( 'ec_get_link_page_public_url' ) ? ec_get_link_page_public_url( $link_page_id ) : '';
	$profile_url  = get_permalink( $artist->ID );
	if ( ! $profile_url || ! $link_url ) {
		return null;
	}

	return array(
		'name'        => get_the_title( $artist->ID ),
		'profile_url' => $profile_url,
		'link_url'    => $link_url,
	);
}

/**
 * Render homepage content for artist.extrachill.com
 *
 * Hooked via extrachill_homepage_content action.
 */
function ec_artist_platform_render_homepage() {
	include EXTRACHILL_ARTIST_PLATFORM_PLUGIN_DIR . 'inc/home/templates/homepage.php';
}
add_action( 'extrachill_homepage_content', 'ec_artist_platform_render_homepage' );

/**
 * Render the homepage hero section
 *
 * Includes the hero template with welcome messages based on user state.
 *
 * @param WP_User $current_user     Current user object
 * @param bool    $is_logged_in     Whether user is logged in
 * @param bool    $can_create_artists Whether user can create artist profiles
 * @param array   $user_artist_ids  Array of artist profile IDs for current user
 */
// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- homepage action hook signature; hero template reads these values from its own scope fallbacks.
function ec_render_artist_home_hero( $current_user, $is_logged_in, $can_create_artists, $user_artist_ids ) {
	include EXTRACHILL_ARTIST_PLATFORM_PLUGIN_DIR . 'inc/home/templates/hero.php';
}
add_action( 'extrachill_artist_home_hero', 'ec_render_artist_home_hero', 10, 4 );

/**
 * Render support buttons section
 *
 * Displays centered "Support Forum" and "Contact" buttons above the artist grid.
 */
function ec_render_support_buttons() {
	?>
	<?php $main_site_url = ec_get_site_url( 'main' ); ?>
	<div class="welcome-actions">
		<a href="<?php echo esc_url( ec_get_site_url( 'community' ) . '/r/tech-support' ); ?>" class="button-primary button-large"><?php esc_html_e( 'Support Forum', 'extrachill-artist-platform' ); ?></a>
		<a href="<?php echo esc_url( $main_site_url ); ?>/contact-us" class="button-secondary button-large"><?php esc_html_e( 'Contact', 'extrachill-artist-platform' ); ?></a>
	</div>
	<?php
}
add_action( 'extrachill_above_artist_grid', 'ec_render_support_buttons', 15 );

/**
 * Render the your artists section
 *
 * Displays the user's artist profiles in a grid.
 *
 * @param array $user_artist_ids Array of artist profile IDs for current user
 */
// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- consumed by the included template through function scope; signature is the hook contract.
function ec_render_your_artists( $user_artist_ids ) {
	include EXTRACHILL_ARTIST_PLATFORM_PLUGIN_DIR . 'inc/home/templates/your-artists.php';
}
add_action( 'extrachill_above_artist_grid', 'ec_render_your_artists', 10, 1 );
