<?php
/**
 * Your Artist Profiles Section
 *
 * Displays the user's artist profiles as minimal cards with action buttons.
 * Shows artist name and management options in a compact row layout.
 *
 * @package ExtraChillArtistPlatform
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Get user artist IDs from parameters
$user_artist_ids = isset( $user_artist_ids ) ? $user_artist_ids : array();

if ( empty( $user_artist_ids ) ) {
	return;
}
?>

<!-- Artist Profiles -->
<div class="artist-profiles-section">
	<h3><?php esc_html_e( 'Your Artist Profiles', 'extrachill-artist-platform' ); ?></h3>
	<div class="artist-cards-minimal">
		<?php
		foreach ( $user_artist_ids as $artist_id ) :
			$artist_post = get_post( $artist_id );
			if ( ! $artist_post ) {
				continue;
			}

			$artist_url        = (string) get_permalink( $artist_id );
			$profile_image_id  = get_post_thumbnail_id( $artist_id );
			$profile_image_url = $profile_image_id ? wp_get_attachment_image_url( $profile_image_id, 'thumbnail' ) : '';
			$manage_artist_url = function_exists( 'extrachill_artist_platform_manager_url' ) ? extrachill_artist_platform_manager_url( (int) $artist_id ) : '';
			$manage_link_url   = ec_get_artist_link_page_edit_url( $artist_id );
			?>
			<div class="artist-card-minimal">
				<div class="artist-card-minimal-info">
					<?php if ( $profile_image_url ) : ?>
						<img src="<?php echo esc_url( $profile_image_url ); ?>" 
							alt="<?php echo esc_attr( $artist_post->post_title ); ?>" 
							class="artist-card-minimal-avatar">
					<?php endif; ?>
					<a href="<?php echo esc_url( $artist_url ); ?>" class="artist-card-minimal-name">
						<?php echo esc_html( $artist_post->post_title ); ?>
					</a>
				</div>
				<div class="artist-card-minimal-actions">
					<a href="<?php echo esc_url( $artist_url ); ?>" class="button-primary button-small">
						<?php esc_html_e( 'View Profile', 'extrachill-artist-platform' ); ?>
					</a>
					<?php if ( $manage_artist_url ) : ?>
						<a href="<?php echo esc_url( $manage_artist_url ); ?>" class="button-secondary button-small">
							<?php esc_html_e( 'Manage Artist', 'extrachill-artist-platform' ); ?>
						</a>
					<?php endif; ?>
					<?php if ( $manage_link_url ) : ?>
						<a href="<?php echo esc_url( $manage_link_url ); ?>" class="button-tertiary button-small">
							<?php esc_html_e( 'Manage Link Page', 'extrachill-artist-platform' ); ?>
						</a>
					<?php endif; ?>
					<?php
					// Opens the manager's "Where to play" tab for this profile (extrachill#2336).
					if ( function_exists( 'extrachill_artist_platform_where_to_play_link' ) ) {
						echo extrachill_artist_platform_where_to_play_link( (int) $artist_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
					}
					?>
				</div>
			</div>
			<?php
		endforeach;
		?>
	</div>
</div>
