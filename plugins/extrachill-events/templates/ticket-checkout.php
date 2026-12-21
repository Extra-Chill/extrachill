<?php
/**
 * Paid ticket form.
 *
 * @package ExtraChillEvents
 *
 * @var int   $post_id Event post ID.
 * @var array $offer   Public ticket offer.
 * @var int   $maximum Largest quantity a buyer may pick.
 * @var int|null $available Remaining inventory less advisory checkout holds.
 * @var array $prices Shop price breakdowns for available selections.
 * @var array[] $ticket_types Buyer-visible ticket types, remaining less holds.
 * @var string  $entered_code Code from the page URL ('' for none).
 * @var string  $purchase_class Button variant chosen by the checkout renderer.
 */
defined( 'ABSPATH' ) || exit;
$format_price = static fn( int $minor ): string => \ExtraChillEvents\Abilities\TicketTypes::format_price( $minor, $offer['currency'] );
$code         = is_array( $offer['code'] ?? null ) ? $offer['code'] : null;
$first_open   = null;
$by_type      = array();
foreach ( $ticket_types as $ticket_type ) {
	$by_type[ $ticket_type['id'] ] = $ticket_type;
	if ( null === $first_open && ( null === $ticket_type['remaining'] || $ticket_type['remaining'] > 0 ) ) {
		$first_open = $ticket_type['id'];
	}
}
$breakdowns = array();
foreach ( $prices as $price ) {
	$priced_type = $by_type[ $price['ticket_type'] ] ?? null;
	$qty         = $price['quantity'];
	if ( ! $priced_type || $qty > min( $maximum, $priced_type['remaining'] ?? $maximum ) || $priced_type['unit_price_minor'] * $qty !== $price['subtotal_minor'] ) {
		continue;
	}
	$breakdowns[ $price['ticket_type'] ][ $qty ] = array(
		'subtotal' => $format_price( $price['subtotal_minor'] ),
		'fee'      => $format_price( $price['service_fee_minor'] ),
		'total'    => $format_price( $price['total_minor'] ),
		'key'      => $price['price_key'],
	);
}
// A code may only price certain types. Start with a type the buyer can buy.
foreach ( $ticket_types as $ticket_type ) {
	if ( isset( $breakdowns[ $ticket_type['id'] ][1] ) ) {
		$first_open = $ticket_type['id'];
		break;
	}
}
$initial = $breakdowns[ $first_open ][1] ?? null;
?>
<details id="buy-tickets"<?php echo '' !== $entered_code ? ' open' : ''; ?>>
	<summary class="button-secondary"><?php esc_html_e( 'Buy tickets', 'extrachill-events' ); ?></summary>
	<?php if ( 1 === count( $ticket_types ) ) : ?>
		<p><?php echo esc_html( $format_price( (int) $ticket_types[0]['unit_price_minor'] ) ); ?>
		<?php if ( $ticket_types[0]['unit_price_minor'] < $ticket_types[0]['price_minor'] ) : ?>
			<?php /* translators: %s: price before the code. */ echo esc_html( sprintf( __( '(was %s)', 'extrachill-events' ), $format_price( (int) $ticket_types[0]['price_minor'] ) ) ); ?>
		<?php endif; ?>
		<?php if ( null !== $ticket_types[0]['remaining'] ) : ?>
			— <?php /* translators: %s: number of tickets left. */ echo esc_html( sprintf( __( '%s remaining', 'extrachill-events' ), number_format_i18n( $ticket_types[0]['remaining'] ) ) ); ?>
		<?php endif; ?>
		</p>
	<?php endif; ?>
	<?php if ( $code ) : ?>
		<p class="notice notice-success" role="status"><?php /* translators: %s: code. */ echo esc_html( sprintf( __( 'Code %s applied.', 'extrachill-events' ), $code['code'] ) ); ?></p>
	<?php elseif ( ! empty( $offer['code_invalid'] ) ) : ?>
		<p class="notice notice-error" role="alert"><?php esc_html_e( 'That code does not work for this show.', 'extrachill-events' ); ?></p>
	<?php endif; ?>
	<form method="get" action="<?php echo esc_url( (string) get_permalink( $post_id ) ); ?>">
		<p><label><?php esc_html_e( 'Have a code?', 'extrachill-events' ); ?> <input name="ticket_code" type="text" maxlength="32" autocomplete="off" value="<?php echo esc_attr( $entered_code ); ?>"></label>
		<button class="button-tertiary button-small" type="submit"><?php esc_html_e( 'Apply', 'extrachill-events' ); ?></button></p>
	</form>
	<form data-ticket-checkout data-event="<?php echo esc_attr( (string) $post_id ); ?>" data-prices="<?php echo esc_attr( (string) wp_json_encode( $breakdowns ) ); ?>">
		<?php if ( $code ) : ?>
			<input type="hidden" name="code" value="<?php echo esc_attr( $code['code'] ); ?>">
		<?php endif; ?>
		<?php if ( 1 === count( $ticket_types ) ) : ?>
			<input type="hidden" name="ticket_type" value="<?php echo esc_attr( $ticket_types[0]['id'] ); ?>">
		<?php else : ?>
			<fieldset>
				<legend><?php esc_html_e( 'Ticket type', 'extrachill-events' ); ?></legend>
				<?php foreach ( $ticket_types as $ticket_type ) : ?>
					<?php $sold_out = null !== $ticket_type['remaining'] && $ticket_type['remaining'] < 1; ?>
					<label class="ec-checkbox-row">
						<input name="ticket_type" type="radio" value="<?php echo esc_attr( $ticket_type['id'] ); ?>" required <?php checked( $first_open, $ticket_type['id'] ); ?> <?php disabled( $sold_out ); ?>>
						<span>
							<?php echo esc_html( $ticket_type['name'] . ' · ' . $format_price( (int) $ticket_type['unit_price_minor'] ) ); ?>
							<?php if ( $ticket_type['unit_price_minor'] < $ticket_type['price_minor'] ) : ?>
								<?php /* translators: %s: price before the code. */ echo esc_html( sprintf( __( '(was %s)', 'extrachill-events' ), $format_price( (int) $ticket_type['price_minor'] ) ) ); ?>
							<?php endif; ?>
							<?php if ( $sold_out ) : ?>
								— <?php esc_html_e( 'Sold out', 'extrachill-events' ); ?>
							<?php elseif ( null !== $ticket_type['remaining'] ) : ?>
								— <?php /* translators: %s: number of tickets left. */ echo esc_html( sprintf( __( '%s remaining', 'extrachill-events' ), number_format_i18n( $ticket_type['remaining'] ) ) ); ?>
							<?php endif; ?>
						</span>
					</label>
				<?php endforeach; ?>
			</fieldset>
		<?php endif; ?>
		<p><label><?php esc_html_e( 'Quantity', 'extrachill-events' ); ?> <input name="quantity" type="number" min="1" max="<?php echo esc_attr( (string) $maximum ); ?>" value="1" required></label></p>
		<div role="status">
			<div data-ticket-prices <?php echo $initial ? '' : 'hidden'; ?>>
				<p><?php esc_html_e( 'Ticket subtotal:', 'extrachill-events' ); ?> <span data-ticket-subtotal><?php echo esc_html( $initial['subtotal'] ?? '' ); ?></span></p>
				<p><?php esc_html_e( 'Service fee:', 'extrachill-events' ); ?> <span data-ticket-fee><?php echo esc_html( $initial['fee'] ?? '' ); ?></span></p>
				<p><strong><?php esc_html_e( 'Total:', 'extrachill-events' ); ?> <span data-ticket-total><?php echo esc_html( $initial['total'] ?? '' ); ?></span></strong></p>
			</div>
			<p class="notice notice-info" data-ticket-no-price <?php echo $initial ? 'hidden' : ''; ?>><?php esc_html_e( 'No price is available for this selection. Try another ticket type or quantity, or refresh the page.', 'extrachill-events' ); ?></p>
		</div>
		<p><label><?php esc_html_e( 'Name', 'extrachill-events' ); ?> <input name="name" type="text" autocomplete="name" maxlength="100" required></label></p>
		<p><label><?php esc_html_e( 'Email', 'extrachill-events' ); ?> <input name="email" type="email" autocomplete="email" required></label></p>
		<?php $venue = 'venue' === ( $offer['seller']['type'] ?? '' ) ? get_term( (int) $offer['seller']['id'], 'venue' ) : null; ?>
		<?php if ( $venue instanceof WP_Term ) : ?>
			<label class="ec-checkbox-row"><input name="venue_show_updates" type="checkbox" value="1"><span><?php /* translators: %s: venue name. */ echo esc_html( sprintf( __( 'Get %s show updates', 'extrachill-events' ), $venue->name ) ); ?></span></label>
		<?php endif; ?>
		<label class="ec-checkbox-row">
			<input name="terms_accepted" type="checkbox" value="1" required>
			<span>
			<?php
			echo wp_kses(
				sprintf(
					/* translators: %s: Terms of Service URL. */
					__( 'I agree to the <a href="%s" target="_blank" rel="noopener noreferrer">Terms of Service</a>.', 'extrachill-events' ),
					esc_url( extrachill_events_ticket_terms_url() )
				),
				array(
					'a' => array(
						'href'   => array(),
						'target' => array(),
						'rel'    => array(),
					),
				)
			);
			?>
			</span>
		</label>
		<?php
		if ( function_exists( 'ec_render_turnstile_widget' ) ) {
			echo wp_kses_post( ec_render_turnstile_widget( array( 'data-appearance' => 'interaction-only' ) ) );
		}
		?>
		<p><?php esc_html_e( 'You’ll pay on Stripe.', 'extrachill-events' ); ?></p>
		<button class="<?php echo esc_attr( $purchase_class ); ?>" type="submit" disabled><?php esc_html_e( 'Buy tickets', 'extrachill-events' ); ?></button>
		<p class="notice notice-error" role="alert" data-ticket-error hidden></p>
		<noscript><?php esc_html_e( 'Please enable JavaScript to buy tickets.', 'extrachill-events' ); ?></noscript>
	</form>
</details>
