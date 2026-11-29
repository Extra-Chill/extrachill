<?php
/**
 * Artist Platform Homepage Hero Section
 *
 * Displays welcome/hero message based on user authentication state:
 * - Not logged in: Welcome message with login/signup buttons
 * - Logged in, no artists: Personalized welcome
 * - Logged in with artists: Dashboard welcome
 *
 * @package ExtraChillArtistPlatform
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Extract parameters from action hook
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- template-local fallback; deliberately reuses the WP $current_user name inside isolated template scope.
$current_user       = isset( $current_user ) ? $current_user : wp_get_current_user();
$is_logged_in       = isset( $is_logged_in ) ? $is_logged_in : is_user_logged_in();
$can_create_artists = isset( $can_create_artists ) ? $can_create_artists : false;
$user_artist_ids    = isset( $user_artist_ids ) ? $user_artist_ids : array();
?>

<?php if ( ! $is_logged_in ) : ?>
	<!-- Not Logged In - Hero -->
	<div class="artist-home-hero">
		<h2><?php esc_html_e( 'Your whole presence as a performer, in one place. Free.', 'extrachill-artist-platform' ); ?></h2>
		<p><?php esc_html_e( 'For bands, solo artists, DJs and comedians: share your work, connect with fans, sell merch and find your local scene on Extra Chill.', 'extrachill-artist-platform' ); ?></p>

		<div class="welcome-actions">
			<a href="<?php echo esc_url( home_url( '/login?from_join=true#tab-register' ) ); ?>" class="button-primary button-medium">
				<?php esc_html_e( 'Sign Up', 'extrachill-artist-platform' ); ?>
			</a>
			<a href="<?php echo esc_url( home_url( '/login' ) ); ?>" class="button-secondary button-medium">
				<?php esc_html_e( 'Log In', 'extrachill-artist-platform' ); ?>
			</a>
			<a href="<?php echo esc_url( ec_get_site_url( 'docs' ) . '/artist-platform' ); ?>" class="button-tertiary button-medium">
				<?php esc_html_e( 'Learn More', 'extrachill-artist-platform' ); ?>
			</a>
		</div>
	</div>

<?php elseif ( empty( $user_artist_ids ) && $can_create_artists ) : ?>
	<!-- Logged In, No Artists, CAN Create -->
	<div class="artist-home-hero">
		<?php /* translators: %s: user display name. */ ?>
		<h2><?php printf( esc_html__( 'Welcome, %s!', 'extrachill-artist-platform' ), esc_html( $current_user->display_name ) ); ?></h2>
		<p><?php esc_html_e( 'Create your artist profile to get a custom link page at extrachill.link, analytics dashboard, and subscriber tools.', 'extrachill-artist-platform' ); ?></p>
		<div class="welcome-actions">
			<a href="<?php echo esc_url( home_url( '/create-artist' ) ); ?>" class="button-primary button-medium">
				<?php esc_html_e( 'Create Artist Profile', 'extrachill-artist-platform' ); ?>
			</a>
			<a href="<?php echo esc_url( ec_get_site_url( 'docs' ) . '/artist-platform' ); ?>" class="button-tertiary button-medium">
				<?php esc_html_e( 'Learn More', 'extrachill-artist-platform' ); ?>
			</a>
		</div>
	</div>

<?php elseif ( empty( $user_artist_ids ) ) : ?>
	<!-- Logged In, No Artists, CANNOT Create -->
	<div class="artist-home-hero">
		<?php /* translators: %s: user display name. */ ?>
		<h2><?php printf( esc_html__( 'Welcome, %s!', 'extrachill-artist-platform' ), esc_html( $current_user->display_name ) ); ?></h2>
		<p><?php esc_html_e( 'Request artist access to create profiles and custom link pages on extrachill.link.', 'extrachill-artist-platform' ); ?></p>
		<div class="welcome-actions">
			<a href="<?php echo esc_url( ec_get_site_url( 'community' ) . '/settings#tab-artist-platform' ); ?>" class="button-primary button-medium">
				<?php esc_html_e( 'Request Artist Access', 'extrachill-artist-platform' ); ?>
			</a>
			<a href="<?php echo esc_url( ec_get_site_url( 'docs' ) . '/artist-platform' ); ?>" class="button-tertiary button-medium">
				<?php esc_html_e( 'Learn More', 'extrachill-artist-platform' ); ?>
			</a>
		</div>
	</div>

<?php else : ?>
	<!-- Logged In, Has Artists - Dashboard Welcome -->
	<div class="artist-home-hero">
		<?php /* translators: %s: user display name. */ ?>
		<h2><?php printf( esc_html__( 'Welcome back, %s!', 'extrachill-artist-platform' ), esc_html( $current_user->display_name ) ); ?></h2>
		<?php /* translators: %d: number of artist profiles. */ ?>
		<p><?php printf( esc_html( _n( 'Manage your artist profile and platform features below.', 'Manage your %d artist profiles and platform features below.', count( $user_artist_ids ), 'extrachill-artist-platform' ) ), count( $user_artist_ids ) ); // phpcs:ignore WordPress.WP.I18n.MissingSingularPlaceholder -- singular string intentionally has no %d placeholder; behaviour-preserving. ?></p>
	</div>

<?php endif; ?>
