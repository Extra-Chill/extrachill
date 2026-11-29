<?php
/**
 * Subscribe Modal for Artist Link Page
 * Legacy template for the artist template filter.
 *
 * Assumes $artist_id is set by the including template.
 *
 * @package ExtraChillArtistPlatform
 */

defined( 'ABSPATH' ) || exit;

$current_artist_id = apply_filters( 'ec_get_artist_id', isset( $artist_id ) ? compact( 'artist_id' ) : array() );

if ( empty( $current_artist_id ) ) {
	return;
}

$artist_name = $artist_name ?? ( $data['display_title'] ?? '' );
$heading     = '' === $artist_name ? __( 'Subscribe', 'extrachill-artist-platform' ) : sprintf(
	/* translators: %s: artist name. */
	__( 'Subscribe to %s', 'extrachill-artist-platform' ),
	$artist_name
);
$description = $data['_link_page_subscribe_description'] ?? '';
if ( '' === $description ) {
	$description = sprintf(
		/* translators: %s: artist name. */
		__( 'Enter your email address to receive occasional news and updates from %s.', 'extrachill-artist-platform' ),
		$artist_name
	);
}
?>
<div id="extrch-subscribe-modal" class="ec-modal" role="dialog" aria-modal="true" aria-labelledby="extrch-subscribe-modal-title" hidden>
	<div class="ec-modal__backdrop" aria-hidden="true"></div>
	<div class="ec-modal__content">
		<div class="ec-modal__header">
			<h2 id="extrch-subscribe-modal-title"><?php echo esc_html( $heading ); ?></h2>
			<button type="button" data-modal-close aria-label="<?php esc_attr_e( 'Close subscribe dialog', 'extrachill-artist-platform' ); ?>">&times;</button>
		</div>
		<div class="ec-modal__body">
			<p id="extrch-subscribe-modal-description"><?php echo esc_html( $description ); ?></p>
			<form id="extrch-subscribe-form-modal" data-subscribe-form aria-describedby="extrch-subscribe-modal-description">
				<div class="ec-field-group">
					<div class="ec-field-group__control">
						<input type="email" name="subscriber_email" id="subscriber_email_modal" placeholder="<?php esc_attr_e( 'Your email address', 'extrachill-artist-platform' ); ?>" required aria-label="<?php esc_attr_e( 'Email Address', 'extrachill-artist-platform' ); ?>" autocomplete="email">
					</div>
				</div>
				<button type="submit" class="ec-tabs__tab"><?php esc_html_e( 'Subscribe', 'extrachill-artist-platform' ); ?></button>
				<div class="ec-inline-status" data-subscribe-message role="status"></div>
			</form>
		</div>
	</div>
</div>
