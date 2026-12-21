/**
 * External dependencies
 */
import {
	Badge,
	DataTable,
	InlineStatus,
	Panel,
	PanelHeader,
} from '@extrachill/components';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { errorDetails, runAbility } from './api';
import { getSellerPayoutStatus } from './payouts';
import { getSellerSalesTotals } from './sales-totals';
import { LoadingPanel, Status } from './status';

const STATUS = {
	paid: { label: 'Paid', tone: 'info' },
	checked_in: { label: 'Checked in', tone: 'success' },
	refunded: { label: 'Refunded', tone: 'muted' },
};

/**
 * Format minor currency units, e.g. 1500 USD → "$15.00", 2000 JPY → "¥2,000".
 *
 * @param {number} minor    Amount in minor units.
 * @param {string} currency ISO currency code.
 * @param {number} exponent Decimal places in the minor unit, from the server.
 * @return {string} Formatted amount.
 */
export const formatMoney = ( minor, currency = 'usd', exponent = 2 ) =>
	new Intl.NumberFormat( 'en-US', {
		style: 'currency',
		currency: currency.toUpperCase(),
		minimumFractionDigits: exponent,
		maximumFractionDigits: exponent,
	} ).format( minor / 10 ** exponent );

/**
 * Format a site-local `Y-m-d H:i:s` datetime for display.
 *
 * @param {string} value Datetime string.
 * @return {string} Readable date, or '' when absent.
 */
export const formatDate = ( value ) => {
	if ( ! value ) {
		return '';
	}
	const date = new Date( value.replace( ' ', 'T' ) );
	if ( Number.isNaN( date.getTime() ) ) {
		return value;
	}
	return date.toLocaleString( 'en-US', {
		weekday: 'short',
		month: 'short',
		day: 'numeric',
		hour: 'numeric',
		minute: '2-digit',
	} );
};

/**
 * One-line sales summary for a show.
 *
 * @param {Object} event Show summary from list-seller-ticket-sales.
 * @return {string} Summary line.
 */
export const salesSummary = ( event ) =>
	[
		event.quantity > 0
			? `${ event.sold } of ${ event.quantity } sold`
			: `${ event.sold } sold`,
		`${ event.checked_in } checked in`,
		event.refunded > 0 ? `${ event.refunded } refunded` : '',
		`${ formatMoney(
			event.price_minor,
			event.currency,
			event.currency_exponent
		) } each`,
	]
		.filter( Boolean )
		.join( ' · ' );

/**
 * Plain money line for a show's totals in one currency, from Shop's orders.
 *
 * @param {Object} totals Totals from get-seller-ticket-sales-totals.
 * @return {string} e.g. "Buyers paid: $47.20 · Extra Chill fees: $4.00 · You keep: $43.20".
 */
export const totalsSummary = ( totals ) => {
	const money = ( minor ) =>
		formatMoney( minor, totals.currency, totals.currency_exponent );
	return [
		`Buyers paid: ${ money( totals.gross_minor ) }`,
		`Extra Chill fees: ${ money( totals.fees_minor ) }`,
		totals.refunds_minor > 0
			? `Refunded: ${ money( totals.refunds_minor ) }`
			: '',
		`You keep: ${ money( totals.net_minor ) }${
			totals.card_fees_paid_by_seller
				? ' before Stripe’s card processing fees'
				: ''
		}`,
	]
		.filter( Boolean )
		.join( ' · ' );
};

function SalesTotals( { totals, hasOrders } ) {
	if ( totals === undefined ) {
		return hasOrders ? (
			<p data-sales-totals="loading" aria-busy="true">
				Adding up sales…
			</p>
		) : null;
	}
	if ( totals === null ) {
		return hasOrders ? (
			<p data-sales-totals="unavailable">
				Couldn’t load sales totals. Reload the page to try again.
			</p>
		) : null;
	}
	return totals.map( ( entry ) => (
		<p key={ entry.currency } data-sales-totals="loaded">
			{ totalsSummary( entry ) }
		</p>
	) );
}

const refundMessage = ( error ) => {
	if ( error?.code === 'ticket_already_redeemed' ) {
		return 'Someone on this order has checked in, so it can no longer be refunded.';
	}
	if ( error?.code === 'ticket_disputed' ) {
		return 'The buyer disputed this payment with their bank. Respond to the dispute in your Stripe dashboard.';
	}
	return errorDetails( error ).message;
};

const plural = ( count, one, many ) =>
	`${ count } ${ count === 1 ? one : many }`;

/**
 * Plain result of cancelling a show's ticket sales.
 *
 * @param {Object} result `{ refunded, checked_in, failed }` counts.
 * @return {Object} Status for the Status component.
 */
const refundSummary = ( result ) => {
	if ( result.refunded > 0 ) {
		return `Refunded ${ plural( result.refunded, 'order', 'orders' ) }.`;
	}
	return result.failed > 0 || result.checked_in > 0
		? 'No orders were refunded.'
		: 'Nothing left to refund.';
};

const cancelLabel = ( event, cancelling ) => {
	if ( cancelling === event.event_id ) {
		return 'Refunding…';
	}
	return event.refunds_incomplete && ! event.tickets_enabled
		? 'Retry remaining refunds'
		: 'Show cancelled? Refund everyone';
};

export const cancelMessage = ( result ) => {
	const parts = [ 'Ticket sales are off.', refundSummary( result ) ];
	if ( result.checked_in > 0 ) {
		parts.push(
			`${ plural(
				result.checked_in,
				'order was',
				'orders were'
			) } not refunded because someone checked in.`
		);
	}
	if ( result.failed > 0 ) {
		parts.push(
			`${ plural(
				result.failed,
				'refund',
				'refunds'
			) } didn't go through. Use Retry remaining refunds to try again.`
		);
	}
	return {
		tone: result.failed > 0 ? 'error' : 'success',
		message: parts.join( ' ' ),
	};
};

function ShowSales( {
	event,
	totals,
	onRefund,
	refunding,
	onCancel,
	cancelling,
} ) {
	const hasRefundable = event.orders.some( ( order ) => order.refundable );
	const columns = [
		{ key: 'name', label: 'Buyer' },
		{ key: 'quantity', label: 'Tickets', width: '5rem' },
		{
			key: 'bought_at',
			label: 'Bought',
			render: ( value ) => formatDate( value ),
		},
		{
			key: 'status',
			label: 'Status',
			render: ( value ) => (
				<Badge tone={ STATUS[ value ]?.tone || 'default' }>
					{ STATUS[ value ]?.label || value }
				</Badge>
			),
		},
		{
			key: 'refundable',
			label: '',
			width: '7rem',
			render: ( value, order ) =>
				value ? (
					<button
						type="button"
						className="button-danger button-small"
						disabled={ refunding === order.order_reference }
						onClick={ () => onRefund( order ) }
					>
						{ refunding === order.order_reference
							? 'Refunding…'
							: 'Refund' }
					</button>
				) : null,
		},
	];

	return (
		<Panel compact depth={ 2 }>
			<h3>
				{ event.url ? (
					<a href={ event.url }>{ event.title }</a>
				) : (
					event.title
				) }
			</h3>
			<p>
				{ formatDate( event.start ) }
				{ ! event.tickets_enabled && (
					<>
						{ ' ' }
						<Badge tone="muted">Sales off</Badge>
					</>
				) }
			</p>
			{ event.refunds_incomplete && (
				<p>Some refunds may still be outstanding for this show.</p>
			) }
			<p>{ salesSummary( event ) }</p>
			<SalesTotals
				totals={ totals }
				hasOrders={ event.orders.length > 0 }
			/>
			<DataTable
				columns={ columns }
				data={ event.orders }
				rowKey="order_reference"
				emptyMessage="No tickets sold yet."
			/>
			<p>
				{ event.door_url && (
					<a
						className="button-2 button-small"
						href={ event.door_url }
					>
						Door list
					</a>
				) }{ ' ' }
				{ event.manage_url && (
					<a
						className="button-tertiary button-small"
						href={ event.manage_url }
					>
						Ticket settings
					</a>
				) }{ ' ' }
				{ ( event.tickets_enabled ||
					hasRefundable ||
					event.refunds_incomplete ) && (
					<button
						type="button"
						className="button-danger button-small"
						disabled={ cancelling === event.event_id }
						onClick={ () => onCancel( event ) }
					>
						{ cancelLabel( event, cancelling ) }
					</button>
				) }
			</p>
		</Panel>
	);
}

/**
 * Ticket sales for a venue, promoter or artist seller, with refunds until
 * check-in.
 *
 * @param {Object} props          Component props.
 * @param {Object} props.seller   `{ type, id }` seller.
 * @param {Object} props.docsUrls Ticket sales and payout guide URLs.
 */
export function TicketsTab( { seller, docsUrls } ) {
	const [ events, setEvents ] = useState( null );
	const [ payouts, setPayouts ] = useState( null );
	// undefined while loading, null when Shop could not answer.
	const [ salesTotals, setSalesTotals ] = useState( undefined );
	const totalsRequest = useRef( 0 );
	const [ status, setStatus ] = useState( null );
	const [ refunding, setRefunding ] = useState( '' );
	const [ cancelling, setCancelling ] = useState( 0 );

	// Shop owns Stripe status; ask it separately so a slow or failed check
	// never holds up the sales list.
	const loadPayouts = useCallback(
		async ( managerUrl ) => {
			const payoutState = await getSellerPayoutStatus( seller );
			setPayouts( { status: payoutState, managerUrl } );
		},
		// eslint-disable-next-line react-hooks/exhaustive-deps -- Keyed by the seller's identity.
		[ seller.type, seller.id ]
	);

	// Shop owns the order amounts; like payouts, they load after the list.
	const loadTotals = useCallback(
		async () => {
			const request = ++totalsRequest.current;
			setSalesTotals( undefined );
			const byEvent = await getSellerSalesTotals( seller );
			if ( request === totalsRequest.current ) {
				setSalesTotals( byEvent );
			}
		},
		// eslint-disable-next-line react-hooks/exhaustive-deps -- Keyed by the seller's identity.
		[ seller.type, seller.id ]
	);

	const load = useCallback(
		async ( { preserveOnError = false } = {} ) => {
			try {
				const result = await runAbility(
					'extrachill/list-seller-ticket-sales',
					{
						type: seller.type,
						id: seller.id,
					}
				);
				setEvents( result?.events || [] );
				loadPayouts( result?.shop_manager_url || '' );
				loadTotals();
			} catch ( error ) {
				if ( preserveOnError ) {
					return;
				}
				setEvents( [] );
				setPayouts( null );
				setStatus( {
					tone: 'error',
					message: errorDetails( error ).message,
				} );
			}
		},
		[ seller.type, seller.id, loadPayouts, loadTotals ]
	);

	useEffect( () => {
		setEvents( null );
		setStatus( null );
		load();
	}, [ load ] );

	const refund = async ( order ) => {
		const tickets =
			order.quantity === 1 ? 'ticket' : `${ order.quantity } tickets`;
		// eslint-disable-next-line no-alert -- A refund moves money; confirm it.
		const confirmed = window.confirm(
			`Refund ${ order.name || 'this buyer' }'s ${ tickets }? Their passes stop working and the money goes back to their card.`
		);
		if ( ! confirmed ) {
			return;
		}
		setRefunding( order.order_reference );
		try {
			await apiFetch( {
				path: `/extrachill/v1/events/tickets/orders/${ encodeURIComponent(
					order.order_reference
				) }/refund`,
				method: 'POST',
			} );
			setStatus( {
				tone: 'success',
				message: `Refunded ${ order.name || 'the order' }.`,
			} );
			await load();
		} catch ( error ) {
			setStatus( { tone: 'error', message: refundMessage( error ) } );
		} finally {
			setRefunding( '' );
		}
	};

	const markCancelled = ( eventId, refundsIncomplete ) =>
		setEvents( ( current ) =>
			current?.map( ( show ) =>
				show.event_id === eventId
					? {
							...show,
							tickets_enabled: false,
							refunds_incomplete: refundsIncomplete,
						}
					: show
			)
		);

	const cancelShow = async ( event ) => {
		// eslint-disable-next-line no-alert -- This refunds every buyer; confirm it.
		const confirmed = window.confirm(
			`Stop selling tickets for ${ event.title } and refund everyone who hasn't checked in? Their passes stop working and the money goes back to their cards. This can't be undone.`
		);
		if ( ! confirmed ) {
			return;
		}
		setCancelling( event.event_id );
		try {
			const result = await runAbility(
				'extrachill/cancel-show-ticket-sales',
				{
					event_id: event.event_id,
				}
			);
			// Keep the retry control even if the reload below fails.
			markCancelled( event.event_id, result.failed > 0 );
			await load( { preserveOnError: true } );
			setStatus( cancelMessage( result ) );
		} catch ( error ) {
			if ( error?.code === 'ticket_refunds_unconfirmed' ) {
				markCancelled( event.event_id, true );
			}
			await load( { preserveOnError: true } );
			setStatus( { tone: 'error', message: refundMessage( error ) } );
		} finally {
			setCancelling( 0 );
		}
	};

	if ( events === null ) {
		return <LoadingPanel label="Loading ticket sales..." />;
	}

	const payoutStatus = payouts?.status;
	const payoutMessage = {
		ready: 'Payouts are ready. Ticket sales go to your Stripe account.',
		not_ready: 'Payouts aren’t set up yet.',
		unknown: 'Could not confirm payout status. Try again shortly.',
	};
	let paymentsUrl;
	if ( payoutStatus === 'not_ready' && payouts.managerUrl ) {
		paymentsUrl = new URL( payouts.managerUrl );
		const returnTo = new URL( window.location.href );
		if ( seller.type === 'venue' ) {
			returnTo.hash = 'tab-tickets';
		}
		paymentsUrl.searchParams.set( 'tab', 'payments' );
		paymentsUrl.searchParams.set( 'return_to', returnTo.href );
	}

	return (
		<Panel>
			<PanelHeader
				title="Ticket sales"
				description="Tickets sold on your Extra Chill shows. You can refund an order until someone on it checks in. If a show is cancelled, refund everyone at once."
			/>
			{ docsUrls?.selling_tickets && (
				<p>
					<a
						href={ docsUrls.selling_tickets }
						data-ec-track="docs-help-selling-event-tickets"
					>
						How does this work?
					</a>
				</p>
			) }
			{ docsUrls?.fees_and_payouts && (
				<p>
					Sales totals break out Extra Chill fees from what buyers
					paid.{ ' ' }
					<a
						href={ docsUrls.fees_and_payouts }
						data-ec-track="docs-help-fees-payouts-and-taxes"
					>
						Learn about fees, payouts, and taxes
					</a>
				</p>
			) }
			{ payouts && (
				<InlineStatus
					tone={ payoutStatus === 'ready' ? 'success' : 'info' }
				>
					{ payoutMessage[ payoutStatus ] || payoutMessage.unknown }
				</InlineStatus>
			) }
			{ paymentsUrl && (
				<p>
					<a className="button-1" href={ paymentsUrl.href }>
						Set up payouts
					</a>
				</p>
			) }
			<Status state={ status } />
			{ events.length === 0 && ! status && (
				<InlineStatus tone="info">
					{ seller.type === 'artist'
						? 'No ticketed shows yet. Open your show on Extra Chill Events and choose Set up tickets.'
						: 'No ticketed shows yet. Turn on tickets in a show’s guest list panel.' }
				</InlineStatus>
			) }
			{ events.map( ( event ) => (
				<ShowSales
					key={ event.event_id }
					event={ event }
					totals={
						salesTotals
							? salesTotals[ event.event_id ] || []
							: salesTotals
					}
					onRefund={ refund }
					refunding={ refunding }
					onCancel={ cancelShow }
					cancelling={ cancelling }
				/>
			) ) }
		</Panel>
	);
}
