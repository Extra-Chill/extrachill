/**
 * External dependencies
 */
import {
	ActionRow,
	Badge,
	BlockShellHeader,
	Panel,
} from '@extrachill/components';

/**
 * Internal dependencies
 */
import { taxonomyBadgeClasses } from '../../taxonomy-badge-classes';

const STATUS_TONES = {
	administrator: 'info',
	active: 'success',
};

function VenueIdentityCard( { venue, onOpen } ) {
	const statusTone = STATUS_TONES[ venue.status ] || 'warning';
	const statusLabel = venue.status
		? venue.status.charAt( 0 ).toUpperCase() + venue.status.slice( 1 )
		: '';

	return (
		<Panel compact depth={ 2 }>
			<ActionRow align="between">
				<a
					href={ venue.archive_url }
					className={ taxonomyBadgeClasses( 'venue', venue.slug ) }
				>
					{ venue.name }
				</a>
				<span>
					<Badge tone={ statusTone } variant="solid">
						{ statusLabel }
					</Badge>{ ' ' }
					{ venue.is_owner && (
						<Badge tone="success" variant="solid">
							Owner
						</Badge>
					) }{ ' ' }
					{ onOpen && (
						<button
							type="button"
							className="button-secondary"
							onClick={ onOpen }
						>
							Open { venue.name }
						</button>
					) }
				</span>
			</ActionRow>
		</Panel>
	);
}

export function VenueWorkspaceHeader( {
	venues,
	selected,
	onSwitchVenue,
	shopManagerUrl = '',
} ) {
	const visibleVenues = selected ? [ selected ] : venues;

	return (
		<>
			<BlockShellHeader
				title={ selected ? selected.name : 'Manage venues' }
				description={
					selected
						? 'Manage bookings, public details, settings, and team access for this venue.'
						: 'Manage every venue together or open one venue.'
				}
				actions={
					selected ? (
						<ActionRow>
							{ shopManagerUrl && (
								<a className="button-secondary" href={ shopManagerUrl }>
									Manage shop
								</a>
							) }
							<button
								type="button"
								className="button-secondary"
								onClick={ () => onSwitchVenue( 0 ) }
							>
								Back to My Venues
							</button>
						</ActionRow>
					) : null
				}
			/>
			{ visibleVenues.map( ( venue ) => (
				<VenueIdentityCard
					key={ venue.id }
					venue={ venue }
					onOpen={ selected ? null : () => onSwitchVenue( venue.id ) }
				/>
			) ) }
		</>
	);
}
