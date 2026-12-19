/**
 * PaymentsTab - payout account setup and the current Extra Chill fees.
 */

/**
 * External dependencies
 */
import { ActionRow, InlineStatus, Panel } from '@extrachill/components';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

const PaymentsTab = ( {
	seller,
	status,
	fees,
	loading,
	error,
	sellerAgreementUrl,
	payoutSetupDocsUrl,
	feesDocsUrl,
	sellerAgreementAccepted,
	onSellerAgreementChange,
	onConnect,
	onOpenDashboard,
	onRefresh,
	stripeRefresh,
} ) => {
	const connected = !! status?.connected;
	const canReceivePayments = !! status?.can_receive_payments;
	const needsOnboarding = status && ( ! canReceivePayments || stripeRefresh );

	const showPaymentsNote = seller && connected && ! canReceivePayments;
	// Artists sell their own shows too (extrachill#2654, #2671).
	const sellsTickets =
		seller &&
		( 'venue' === seller.type ||
			'promoter' === seller.type ||
			'artist' === seller.type );

	return (
		<Panel className="ec-asm__payments">
			{ showPaymentsNote && (
				<InlineStatus tone="warning">
					<strong>Note:</strong> Products stay as drafts until your
					payout account can receive payments.
				</InlineStatus>
			) }

			{ sellsTickets && (
				<InlineStatus tone="info">
					This payout account also receives your ticket sales. Ticket
					prices are set on each event; ticket payouts and refunds
					show in your payout dashboard.
					{ seller.ticket_sales_url && (
						<>
							{ ' ' }
							See buyers and totals for each show on{ ' ' }
							<a href={ seller.ticket_sales_url }>Ticket sales</a>.
						</>
					) }
				</InlineStatus>
			) }

			{ fees && (
				<div>
					<h4>Fees</h4>
					<ul>
						<li>{ fees.merch_summary }</li>
						{ sellsTickets && <li>{ fees.ticket_summary }</li> }
					</ul>
					<p className="ec-asm__muted">
						The fee is taken automatically when the buyer pays. On
						merch, you also pay card processing on the whole order
						(item price plus shipping); it is taken at the same
						time.
						{ sellsTickets &&
							' On tickets, the buyer’s service fee covers card processing.' }
					</p>
				</div>
			) }

			{ loading && (
				<InlineStatus tone="info">Loading payments…</InlineStatus>
			) }
			{ error && <InlineStatus tone="error">{ error }</InlineStatus> }

			{ seller ? (
				<div className="ec-asm__stripe">
					<div className="ec-asm__stripe-status">
						<div>
							<strong>Status:</strong>{ ' ' }
							{ connected
								? status?.status || 'connected'
								: 'not connected' }
						</div>
						{ connected ? (
							<ul>
								<li>
									Charges enabled:{ ' ' }
									{ status?.charges_enabled ? 'yes' : 'no' }
								</li>
								<li>
									Payouts enabled:{ ' ' }
									{ status?.payouts_enabled ? 'yes' : 'no' }
								</li>
								<li>
									Details submitted:{ ' ' }
									{ status?.details_submitted ? 'yes' : 'no' }
								</li>
								<li>
									Can receive payments:{ ' ' }
									{ canReceivePayments ? 'yes' : 'no' }
								</li>
							</ul>
						) : null }
					</div>

					{ needsOnboarding && (
						<label
							className="ec-checkbox-row"
							htmlFor="ec-asm-seller-agreement"
						>
							<input
								id="ec-asm-seller-agreement"
								type="checkbox"
								checked={ !! sellerAgreementAccepted }
								onChange={ ( event ) =>
									onSellerAgreementChange(
										event.target.checked
									)
								}
								disabled={ loading }
							/>
							<span>
								I agree to the{ ' ' }
								<a
									href={ sellerAgreementUrl }
									target="_blank"
									rel="noopener noreferrer"
								>
									Seller Agreement
								</a>
								.
							</span>
						</label>
					) }

					<ActionRow className="ec-asm__actions">
						{ needsOnboarding && (
							<button
								type="button"
								className="button-primary button-small"
								onClick={ onConnect }
								disabled={
									loading || ! sellerAgreementAccepted
								}
							>
								{ connected
									? 'Continue payout setup'
									: 'Connect payouts' }
							</button>
						) }
						{ needsOnboarding && payoutSetupDocsUrl && (
							<a
								href={ payoutSetupDocsUrl }
								data-ec-track="docs-help-connecting-your-payout-account"
							>
								{ __( 'How does this work?', 'extrachill-shop' ) }
							</a>
						) }
						{ connected && (
							<button
								type="button"
								className="button-secondary button-small"
								onClick={ onOpenDashboard }
								disabled={ loading }
							>
								Open payout dashboard
							</button>
						) }
						<button
							type="button"
							className="button-secondary button-small"
							onClick={ onRefresh }
							disabled={ loading }
						>
							Refresh Status
						</button>
					</ActionRow>
					{ feesDocsUrl && (
						<a
							href={ feesDocsUrl }
							data-ec-track="docs-help-fees-payouts-and-taxes"
						>
							{ __( 'Fees, payouts and taxes', 'extrachill-shop' ) }
						</a>
					) }
				</div>
			) : (
				<p>Select a shop to manage payments.</p>
			) }
		</Panel>
	);
};

export default PaymentsTab;
