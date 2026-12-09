<?php
/**
 * One venue's action row on /where-to-play/.
 *
 * Expects $ec_wtp_venue (a lookup venue row with `action`). Precedence is
 * resolved by WhereToPlayService: inquiry > contact > claim. Uses only theme
 * classes (pinned by WhereToPlayDesignSystemTest).
 *
 * Contact clicks are cta_click rows: cta `where_to_play_contact_clicked`
 * with the label "venue:<id> type:<email|url>" so no address is recorded.
 *
 * @package ExtraChillEvents
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$ec_wtp_action = (array) ( $ec_wtp_venue['action'] ?? array() );
$ec_wtp_type   = (string) ( $ec_wtp_action['type'] ?? 'claim' );
$ec_wtp_claim  = (string) ( $ec_wtp_action['claim_url'] ?? '' );
?>
<div class="ec-button-row">
	<?php if ( 'inquiry' === $ec_wtp_type ) : ?>
		<a class="button-primary button-small" href="<?php echo esc_url( $ec_wtp_action['url'] ); ?>" data-ec-track="booking_intel_inquiry_start"><?php echo esc_html( $ec_wtp_action['label'] ); ?></a>
	<?php elseif ( 'contact' === $ec_wtp_type ) : ?>
		<?php $ec_wtp_contact_type = 'email' === ( $ec_wtp_action['contact_type'] ?? '' ) ? 'email' : 'url'; ?>
		<a class="button-primary button-small" href="<?php echo esc_url( $ec_wtp_action['url'] ); ?>" data-ec-track="where_to_play_contact_clicked" data-ec-track-label="<?php echo esc_attr( 'venue:' . (int) ( $ec_wtp_venue['venue_id'] ?? 0 ) . ' type:' . $ec_wtp_contact_type ); ?>"<?php echo 'url' === $ec_wtp_contact_type ? ' target="_blank" rel="noopener nofollow"' : ''; ?>><?php echo esc_html( $ec_wtp_action['label'] ); ?></a>
		<?php if ( '' !== $ec_wtp_claim ) : ?>
			<a href="<?php echo esc_url( $ec_wtp_claim ); ?>" data-ec-track="booking_intel_claim_venue"><?php esc_html_e( 'Run this room? Claim it', 'extrachill-events' ); ?></a>
		<?php endif; ?>
	<?php else : ?>
		<a class="button-secondary button-small" href="<?php echo esc_url( $ec_wtp_action['url'] ); ?>" data-ec-track="booking_intel_tell_venue"><?php echo esc_html( $ec_wtp_action['label'] ); ?></a>
		<?php if ( '' !== $ec_wtp_claim ) : ?>
			<a href="<?php echo esc_url( $ec_wtp_claim ); ?>" data-ec-track="booking_intel_claim_venue"><?php esc_html_e( 'Run this room? Claim it', 'extrachill-events' ); ?></a>
		<?php endif; ?>
	<?php endif; ?>
</div>
