<?php
/**
 * "Where should my band play?" page (/where-to-play/).
 *
 * Free, no account needed. Thin view over `extrachill/booking-intel-query`
 * through WhereToPlayAbilities::run(), so the page shares the ability's
 * caps, cache and per-IP rate limit. Uses only theme classes from
 * themes/extrachill/style.css (pinned by WhereToPlayDesignSystemTest).
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\ExtraChillEvents\Abilities\WhereToPlayAbilities', false ) ) {
	require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/Abilities/WhereToPlayAbilities.php';
}

if ( ! function_exists( 'extrachill_events_where_to_play_params' ) ) {
	require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-where-to-play-link.php';
}

// Both params run the lookup (artist links pass a term slug); one only prefills.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only lookup form.
$ec_wtp_params = extrachill_events_where_to_play_params( $_GET );
$ec_wtp_artist = $ec_wtp_params['artist'];
$ec_wtp_city   = $ec_wtp_params['city'];

$ec_wtp_result = null;
if ( $ec_wtp_params['run'] ) {
	$ec_wtp_result = \ExtraChillEvents\Abilities\WhereToPlayAbilities::run(
		array(
			'artist' => sanitize_title( $ec_wtp_artist ),
			'city'   => $ec_wtp_city,
		),
		'page'
	);
	if ( is_wp_error( $ec_wtp_result ) ) {
		nocache_headers();
	}
	// Show the reference's display name rather than a raw slug.
	$ec_wtp_artist = extrachill_events_where_to_play_artist_field( $ec_wtp_artist, $ec_wtp_result );
}

$ec_wtp_tiers = array(
	'bar_gig'        => __( 'Bar gig', 'extrachill-events' ),
	'listening_room' => __( 'Listening room', 'extrachill-events' ),
	'club'           => __( 'Club', 'extrachill-events' ),
	'restaurant'     => __( 'Restaurant', 'extrachill-events' ),
	'concert_hall'   => __( 'Concert hall', 'extrachill-events' ),
	'amphitheater'   => __( 'Amphitheater', 'extrachill-events' ),
);

get_header();
if ( function_exists( 'extrachill_breadcrumbs' ) ) {
	extrachill_breadcrumbs();
}
?>
<div class="ec-narrow-column">
	<h1><?php esc_html_e( 'Where should my band play?', 'extrachill-events' ); ?></h1>
	<p><?php esc_html_e( 'Name a band you sound like and a city. We look at who played with them, where those acts played, and which rooms book that kind of show. Rooms are ranked by fit, not fame.', 'extrachill-events' ); ?></p>

	<form class="ec-form-stack ec-surface-card ec-card-padding" method="get" action="<?php echo esc_url( home_url( '/where-to-play/' ) ); ?>">
		<label for="ec-wtp-artist"><?php esc_html_e( 'A band like yours', 'extrachill-events' ); ?></label>
		<input id="ec-wtp-artist" name="artist" type="text" required maxlength="200" value="<?php echo esc_attr( $ec_wtp_artist ); ?>" />
		<label for="ec-wtp-city"><?php esc_html_e( 'City', 'extrachill-events' ); ?></label>
		<input id="ec-wtp-city" name="city" type="text" required maxlength="200" value="<?php echo esc_attr( $ec_wtp_city ); ?>" />
		<button type="submit" class="button-primary button-medium"><?php esc_html_e( 'Find rooms', 'extrachill-events' ); ?></button>
	</form>

	<?php if ( is_wp_error( $ec_wtp_result ) ) : ?>
		<div class="notice notice-error"><p><?php echo esc_html( $ec_wtp_result->get_error_message() ); ?></p></div>
	<?php elseif ( is_array( $ec_wtp_result ) ) : ?>
		<h2>
			<?php
			/* translators: 1: artist name, 2: city name. */
			echo esc_html( sprintf( __( 'Rooms in %2$s that book acts like %1$s', 'extrachill-events' ), $ec_wtp_result['reference']['name'], $ec_wtp_result['city']['name'] ) );
			?>
		</h2>

		<?php if ( empty( $ec_wtp_result['venues'] ) ) : ?>
			<div class="notice notice-info"><p><?php esc_html_e( 'No comparable bills in this city in the last 12 months yet. Try a nearby city or another band you sound like.', 'extrachill-events' ); ?></p></div>
		<?php endif; ?>

		<?php foreach ( $ec_wtp_result['venues'] as $ec_wtp_venue ) : ?>
			<section class="ec-surface-card ec-card-padding" data-ec-track-placement="where_to_play">
				<h3><a href="<?php echo esc_url( $ec_wtp_venue['url'] ); ?>" data-ec-track="booking_intel_venue_view"><?php echo esc_html( $ec_wtp_venue['name'] ); ?></a></h3>
				<p>
					<?php
					$ec_wtp_tier = $ec_wtp_tiers[ $ec_wtp_venue['tier'] ] ?? '';
					if ( '' !== $ec_wtp_tier ) {
						echo esc_html( $ec_wtp_tier ) . ' &middot; ';
					}
					/* translators: %d: number of comparable bills. */
					echo esc_html( sprintf( _n( '%d comparable bill in the last 12 months', '%d comparable bills in the last 12 months', (int) $ec_wtp_venue['comparable_bills'], 'extrachill-events' ), (int) $ec_wtp_venue['comparable_bills'] ) );
					?>
				</p>
				<?php if ( ! empty( $ec_wtp_venue['recent_bills'] ) ) : ?>
					<ul>
						<?php foreach ( $ec_wtp_venue['recent_bills'] as $ec_wtp_bill ) : ?>
							<li><a href="<?php echo esc_url( $ec_wtp_bill['url'] ); ?>"><?php echo esc_html( implode( ', ', $ec_wtp_bill['artists'] ) ); ?></a> <?php echo esc_html( $ec_wtp_bill['date'] ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( ! empty( $ec_wtp_venue['promoters'] ) ) : ?>
					<p>
						<?php
						/* translators: %s: comma-separated promoter names. */
						echo esc_html( sprintf( __( 'Often booked by %s', 'extrachill-events' ), implode( ', ', $ec_wtp_venue['promoters'] ) ) );
						?>
					</p>
				<?php endif; ?>
				<div class="ec-button-row">
					<?php if ( 'inquiry' === $ec_wtp_venue['action']['type'] ) : ?>
						<a class="button-primary button-small" href="<?php echo esc_url( $ec_wtp_venue['action']['url'] ); ?>" data-ec-track="booking_intel_inquiry_start"><?php echo esc_html( $ec_wtp_venue['action']['label'] ); ?></a>
					<?php else : ?>
						<a class="button-secondary button-small" href="<?php echo esc_url( $ec_wtp_venue['action']['url'] ); ?>" data-ec-track="booking_intel_tell_venue"><?php echo esc_html( $ec_wtp_venue['action']['label'] ); ?></a>
						<?php if ( '' !== $ec_wtp_venue['action']['claim_url'] ) : ?>
							<a href="<?php echo esc_url( $ec_wtp_venue['action']['claim_url'] ); ?>" data-ec-track="booking_intel_claim_venue"><?php esc_html_e( 'Run this room? Claim it', 'extrachill-events' ); ?></a>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</section>
		<?php endforeach; ?>

		<?php if ( ! empty( $ec_wtp_result['acts'] ) ) : ?>
			<h2><?php esc_html_e( 'Local acts to share a bill with', 'extrachill-events' ); ?></h2>
			<ul class="ec-surface-card ec-card-padding">
				<?php foreach ( $ec_wtp_result['acts'] as $ec_wtp_act ) : ?>
					<li>
						<?php if ( '' !== $ec_wtp_act['url'] ) : ?>
							<a href="<?php echo esc_url( $ec_wtp_act['url'] ); ?>"><?php echo esc_html( $ec_wtp_act['name'] ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $ec_wtp_act['name'] ); ?>
						<?php endif; ?>
						<?php if ( $ec_wtp_act['local_support'] ) : ?>
							&middot; <?php esc_html_e( 'Open to local support slots', 'extrachill-events' ); ?>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	<?php endif; ?>
</div>
<?php
get_footer();
