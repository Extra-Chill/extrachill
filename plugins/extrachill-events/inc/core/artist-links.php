<?php
/**
 * Public streaming and social links on artist archives.
 *
 * @package ExtraChillEvents
 */

use DataMachineEvents\Core\InstagramHandle;
use DataMachineEvents\Core\TermLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the archive's outbound links without using visitor state.
 *
 * @param WP_Term $term Artist archive term.
 */
function extrachill_events_render_artist_links( WP_Term $term ): void {
	$links  = class_exists( TermLinks::class ) ? TermLinks::readForTerm( (int) $term->term_id, 'artist' ) : array();
	$handle = class_exists( InstagramHandle::class ) ? InstagramHandle::read( (int) $term->term_id, 'artist' ) : '';
	if ( '' !== $handle ) {
		$links['instagram'] = 'https://www.instagram.com/' . rawurlencode( $handle ) . '/';
	}

	if ( ! $links ) {
		return;
	}

	// Ordered label and symbol pairs from the Extra Chill theme sprite.
	$platforms = array(
		'spotify'     => array( 'Spotify', 'spotify' ),
		'apple_music' => array( 'Apple Music', '' ),
		'bandcamp'    => array( 'Bandcamp', 'bandcamp' ),
		'soundcloud'  => array( 'SoundCloud', 'soundcloud' ),
		'youtube'     => array( 'YouTube', 'youtube' ),
		'tiktok'      => array( 'TikTok', 'tiktok' ),
		'facebook'    => array( 'Facebook', 'facebook' ),
		'x'           => array( 'X', 'x-twitter' ),
		'website'     => array( 'Website', 'globe' ),
		'instagram'   => array( 'Instagram', 'instagram' ),
	);

	$items = array_intersect_key( $platforms, $links );
	if ( ! $items ) {
		return;
	}
	?>
	<div class="social-links">
		<ul>
			<?php foreach ( $items as $platform => list( $label, $icon ) ) : ?>
				<li>
					<a href="<?php echo esc_url( $links[ $platform ] ); ?>" target="_blank" rel="noopener" aria-label="<?php echo esc_attr( $label ); ?>">
						<?php if ( $icon && function_exists( 'ec_icon' ) ) : ?>
							<?php echo ec_icon( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted SVG markup from the theme helper. ?>
						<?php else : ?>
							<?php echo esc_html( $label ); ?>
						<?php endif; ?>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
	</div>
	<?php
}
add_action( 'extrachill_events_artist_archive_actions', 'extrachill_events_render_artist_links', 30 );
