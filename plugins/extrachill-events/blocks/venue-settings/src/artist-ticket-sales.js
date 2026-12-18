/**
 * External dependencies
 */
import { BlockShell, BlockShellInner } from '@extrachill/components';

/**
 * Internal dependencies
 */
import { TicketsTab } from './tickets-tab';

/**
 * An artist's ticket sales (extrachill#2671): the same Tickets list venues
 * and promoters get, for the shows the artist sells themselves.
 *
 * @param {Object} props         Component props.
 * @param {Object} props.context Server context; `artist_sales` is
 *                               `{ id, name, manage_url, others }`.
 */
export function ArtistTicketSales( { context } ) {
	const artist = context.artist_sales;
	const others = artist.others || [];

	return (
		<BlockShell className="ec-venue-settings__shell">
			<BlockShellInner>
				<h1>
					{ artist.name
						? `Ticket sales for ${ artist.name }`
						: 'Ticket sales' }
				</h1>
				<p>
					Who bought tickets to the shows you sell, what they paid,
					and refunds. Open a show’s door list to check people in.
				</p>
				<p>
					{ artist.manage_url && (
						<a
							className="button-3 button-small"
							href={ artist.manage_url }
						>
							Manage Artist
						</a>
					) }{ ' ' }
					{ context.shop_manager_url && (
						<a
							className="button-3 button-small"
							href={ context.shop_manager_url }
						>
							Payouts and Shop
						</a>
					) }
				</p>
				{ others.length > 0 && (
					<p>
						Also selling as:{ ' ' }
						{ others.map( ( other, index ) => (
							<span key={ other.url }>
								{ index > 0 && ', ' }
								<a href={ other.url }>{ other.name }</a>
							</span>
						) ) }
					</p>
				) }
				<TicketsTab seller={ { type: 'artist', id: artist.id } } />
			</BlockShellInner>
		</BlockShell>
	);
}
