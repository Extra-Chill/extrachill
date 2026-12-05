<?php
/**
 * Sales report on the host screen on /guest-list (extrachill#1746, #2185).
 *
 * Rendered by extrachill_events_render_guest_list_door() for people who
 * manage the event, as a collapsible section that starts closed. Plain
 * words at a glance: Sold, Checked in, Money. Numbers come from the
 * extrachill/get-show-ticket-report ability; money and codes only when
 * Shop shares them (seller authority). The door list downloads sit here
 * too: a printable door list that opens offline, and a spreadsheet. Hosts
 * never see the word "CSV".
 *
 * Ships no CSS of its own: theme classes, allow-listed in
 * RsvpPassDesignSystemTest.php.
 *
 * @package ExtraChillEvents
 *
 * @var int        $event_id            Event post ID.
 * @var array|null $ticket_report       extrachill/get-show-ticket-report result, or null for a show with no tickets.
 * @var string     $door_list_csv_url   Nonced spreadsheet download link.
 * @var string     $door_list_print_url Nonced printable door list download link, or ''.
 * @var string     $open_section        Section a redirect reopened, or ''.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$report_currency = strtoupper( (string) ( $ticket_report['currency'] ?? 'usd' ) );
$report_money    = static function ( int $minor ) use ( $report_currency ): string {
	return $report_currency . ' ' . number_format_i18n( $minor / 100, 2 );
};
$report_open     = 'show-ticket-report' === $open_section;
?>
<details id="ec-show-ticket-report" class="ec-surface-card ec-card-padding" <?php echo $report_open ? 'open' : ''; ?>>
	<summary><?php esc_html_e( 'Sales report and door list download', 'extrachill-events' ); ?></summary>
	<?php if ( $ticket_report ) : ?>
		<h3><?php esc_html_e( 'Sold', 'extrachill-events' ); ?></h3>
		<p>
		<?php
		printf(
			/* translators: %d: tickets sold. */
			esc_html( _n( '%d ticket sold.', '%d tickets sold.', (int) $ticket_report['sold'], 'extrachill-events' ) ),
			(int) $ticket_report['sold']
		);
		if ( (int) $ticket_report['refunded'] > 0 ) {
			echo ' ';
			printf(
				/* translators: %d: tickets refunded. */
				esc_html( _n( '%d ticket was refunded.', '%d tickets were refunded.', (int) $ticket_report['refunded'], 'extrachill-events' ) ),
				(int) $ticket_report['refunded']
			);
		}
		?>
		</p>
		<h3><?php esc_html_e( 'Checked in', 'extrachill-events' ); ?></h3>
		<p>
		<?php
		printf(
			/* translators: 1: ticket holders checked in, 2: tickets sold, 3: check-in percent. */
			esc_html__( '%1$d of %2$d ticket holders are in (%3$d%%).', 'extrachill-events' ),
			(int) $ticket_report['checked_in'],
			(int) $ticket_report['sold'],
			(int) $ticket_report['check_in_rate']
		);
		?>
		</p>
		<h3><?php esc_html_e( 'Money', 'extrachill-events' ); ?></h3>
		<?php if ( $ticket_report['money_available'] ) : ?>
			<p>
			<?php
			printf(
				/* translators: 1: what buyers paid, 2: refunds, 3: Extra Chill fees, 4: what the seller keeps. */
				esc_html__( 'Buyers paid %1$s. Refunds: %2$s. Extra Chill fees: %3$s. You keep %4$s.', 'extrachill-events' ),
				esc_html( $report_money( (int) $ticket_report['gross_minor'] ) ),
				esc_html( $report_money( (int) $ticket_report['refunds_minor'] ) ),
				esc_html( $report_money( (int) $ticket_report['fees_minor'] ) ),
				esc_html( $report_money( (int) $ticket_report['net_minor'] ) )
			);
			?>
			</p>
		<?php else : ?>
			<p class="notice notice-info"><?php esc_html_e( 'Money and code totals show to people who manage the seller\'s payouts.', 'extrachill-events' ); ?></p>
		<?php endif; ?>
		<?php if ( $ticket_report['ticket_types'] ) : ?>
			<h4><?php esc_html_e( 'By ticket type', 'extrachill-events' ); ?></h4>
			<table>
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Type', 'extrachill-events' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Sold', 'extrachill-events' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Limit', 'extrachill-events' ); ?></th>
						<?php if ( $ticket_report['money_available'] ) : ?>
							<th scope="col"><?php esc_html_e( 'Money in', 'extrachill-events' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $ticket_report['ticket_types'] as $report_type ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $report_type['name'] ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (int) $report_type['sold'] ) ); ?></td>
							<td><?php echo esc_html( $report_type['quantity'] > 0 ? number_format_i18n( (int) $report_type['quantity'] ) : __( 'None', 'extrachill-events' ) ); ?></td>
							<?php if ( $ticket_report['money_available'] ) : ?>
								<td><?php echo esc_html( $report_money( (int) $report_type['revenue_minor'] ) ); ?></td>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php if ( $ticket_report['money_available'] && $ticket_report['codes'] ) : ?>
			<h4><?php esc_html_e( 'By code', 'extrachill-events' ); ?></h4>
			<table>
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Code', 'extrachill-events' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Tickets', 'extrachill-events' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Limit', 'extrachill-events' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Discount given', 'extrachill-events' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $ticket_report['codes'] as $report_code ) : ?>
						<tr>
							<td><?php echo esc_html( (string) $report_code['code'] ); ?></td>
							<td><?php echo esc_html( number_format_i18n( (int) $report_code['uses'] ) ); ?></td>
							<td><?php echo esc_html( $report_code['max_uses'] > 0 ? number_format_i18n( (int) $report_code['max_uses'] ) : __( 'None', 'extrachill-events' ) ); ?></td>
							<td><?php echo esc_html( $report_money( (int) $report_code['discount_minor'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	<?php else : ?>
		<p><?php esc_html_e( 'This show has no ticket sales yet.', 'extrachill-events' ); ?></p>
	<?php endif; ?>
	<h3><?php esc_html_e( 'Door list download', 'extrachill-events' ); ?></h3>
	<p><?php esc_html_e( 'Save the door list before doors in case the signal drops. The printable list opens on your phone with no signal, or prints on paper.', 'extrachill-events' ); ?></p>
	<p class="ec-button-row">
		<?php if ( '' !== $door_list_print_url ) : ?>
			<a class="button-primary button-small" href="<?php echo esc_url( $door_list_print_url ); ?>"><?php esc_html_e( 'Download printable door list', 'extrachill-events' ); ?></a>
		<?php endif; ?>
		<a class="button-secondary button-small" href="<?php echo esc_url( $door_list_csv_url ); ?>"><?php esc_html_e( 'Download spreadsheet', 'extrachill-events' ); ?></a>
	</p>
</details>
