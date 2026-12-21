/**
 * WordPress dependencies
 */
import { createRoot, useEffect, useRef, useState } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';

/**
 * External dependencies
 */
import {
	BlockShell,
	BlockShellInner,
	InlineStatus,
	Panel,
	ResponsiveTabs,
} from '@extrachill/components';

/**
 * Internal dependencies
 */
import { errorDetails, runAbility, uploadVenueLogo } from './api';
import { ArtistTicketSales } from './artist-ticket-sales';
import { ClaimPanel, ClaimsTab } from './claims-tab';
import {
	ManagedIdentitySelector,
	PromoterWorkspacePanel,
	SharedLinkPageEditor,
} from './managed-workspace';
import { CalendarFeedTab } from './calendar-feed-tab';
import { DoorTab } from './door-tab';
import { GraphicsTab } from './graphics-tab';
import { ProfileTab } from './profile-tab';
import { LoadingPanel, Status } from './status';
import { TeamTab } from './team-tab';
import { TicketsTab } from './tickets-tab';
import { defaultVenueTabs } from './tabs';
import { VenueWorkspaceHeader } from './venue-workspace-header';
import { hasProfileChanges, profileChanges } from './state';

// Extensions wrap the shell with feature-owned state. Tabs consume that state
// through their extension id, without the shell importing feature modules.
function ExtensionProviders( {
	extensions,
	index = 0,
	values = {},
	children,
	...props
} ) {
	const extension = extensions[ index ];
	if ( ! extension ) {
		return children( values );
	}
	const Component = extension.component;
	return (
		<Component { ...props }>
			{ ( value ) => (
				<ExtensionProviders
					{ ...props }
					extensions={ extensions }
					index={ index + 1 }
					values={ { ...values, [ extension.id ]: value } }
				>
					{ children }
				</ExtensionProviders>
			) }
		</Component>
	);
}

export function VenueSettingsApp( { context } ) {
	const [ extensions ] = useState( () =>
		applyFilters( 'extrachill.venueSettings.extensions', [], context )
	);
	const selected = context.selected_venue;
	const workspace = context.workspace || {
		identities: [],
		selection: { reference: '', state: 'empty' },
	};
	const promoterMode = workspace.selection?.type === 'promoter';
	const [ activeTab, setActiveTab ] = useState(
		context.booking_id > 0 ? 'calendar' : 'door'
	);
	const [ loadErrors, setLoadErrors ] = useState( {} );
	const [ profiles, setProfiles ] = useState( {} );
	const [ profileBaselines, setProfileBaselines ] = useState( {} );
	const [ members, setMembers ] = useState( {} );
	const [ invitations, setInvitations ] = useState( {} );
	const [ claims, setClaims ] = useState( [] );
	const [ profileStatuses, setProfileStatuses ] = useState( {} );
	const [ savingProfiles, setSavingProfiles ] = useState( {} );
	const [ extensionDirty, setExtensionDirty ] = useState( {} );
	const [ linkPageDirtyByIdentity, setLinkPageDirtyByIdentity ] = useState(
		{}
	);
	const profileRequestIds = useRef( {} );
	const teamRequestIds = useRef( {} );
	let scopedVenues = selected ? [ selected ] : context.venues;
	if ( promoterMode ) {
		scopedVenues = [];
	}
	const canAccess = ( venue ) =>
		typeof venue.can_access === 'boolean'
			? venue.can_access
			: selected?.id === venue.id && Boolean( context.can_access );
	const canManage = ( venue ) =>
		typeof venue.can_manage === 'boolean'
			? venue.can_manage
			: selected?.id === venue.id && Boolean( context.can_manage );
	const canWorkDoor = ( venue ) =>
		canAccess( venue ) || Boolean( venue.can_work_door );
	const accessibleVenues = scopedVenues.filter( canAccess );
	const manageableVenues = scopedVenues.filter( canManage );
	const doorVenues = scopedVenues.filter( canWorkDoor );
	const setVenueState = ( setter, venueId, value ) =>
		setter( ( current ) => ( { ...current, [ venueId ]: value } ) );
	const setVenueError = ( venueId, key, value ) =>
		setLoadErrors( ( current ) => ( {
			...current,
			[ venueId ]: { ...current[ venueId ], [ key ]: value },
		} ) );
	const venueDirty = scopedVenues.some( ( venue ) => {
		const profile = profiles[ venue.id ];
		const profileBaseline = profileBaselines[ venue.id ];
		return (
			Boolean( savingProfiles[ venue.id ] ) ||
			hasProfileChanges( profile, profileBaseline )
		);
	} );
	const linkPageDirty = Object.values( linkPageDirtyByIdentity ).some(
		Boolean
	);
	const dirty =
		linkPageDirty ||
		venueDirty ||
		Object.values( extensionDirty ).some( Boolean );
	const setLinkPageDirty = ( reference, value ) =>
		setLinkPageDirtyByIdentity( ( current ) => ( {
			...current,
			[ reference ]: value,
		} ) );

	const loadTeam = async ( venue ) => {
		if ( ! canManage( venue ) ) {
			return;
		}
		const currentRequest = ( teamRequestIds.current[ venue.id ] || 0 ) + 1;
		teamRequestIds.current[ venue.id ] = currentRequest;
		const [ memberResult, invitationResult ] = await Promise.allSettled( [
			runAbility( 'extrachill/list-venue-memberships', {
				venue_term_id: venue.id,
			} ),
			runAbility( 'extrachill/list-venue-invitations', {
				venue_term_id: venue.id,
			} ),
		] );
		if ( currentRequest !== teamRequestIds.current[ venue.id ] ) {
			return;
		}
		if ( memberResult.status === 'fulfilled' ) {
			setVenueState( setMembers, venue.id, memberResult.value );
		}
		if ( invitationResult.status === 'fulfilled' ) {
			setVenueState( setInvitations, venue.id, invitationResult.value );
		}
		setVenueError(
			venue.id,
			'team',
			memberResult.status === 'rejected' ||
				invitationResult.status === 'rejected'
				? 'Some team records could not be loaded.'
				: null
		);
	};
	const loadClaims = async () => {
		if ( promoterMode || ! context.user.can_review_claims ) {
			return;
		}
		try {
			setClaims(
				await runAbility( 'extrachill/list-venue-claims', {
					status: 'pending',
				} )
			);
			setLoadErrors( ( current ) => ( { ...current, claims: null } ) );
		} catch ( error ) {
			setLoadErrors( ( current ) => ( {
				...current,
				claims: errorDetails( error ).message,
			} ) );
		}
	};
	const loadProfile = async ( venue ) => {
		const currentRequest =
			( profileRequestIds.current[ venue.id ] || 0 ) + 1;
		profileRequestIds.current[ venue.id ] = currentRequest;
		setVenueError( venue.id, 'profile', null );
		try {
			const result = await runAbility( 'extrachill/get-venue-profile', {
				venue_term_id: venue.id,
			} );
			if ( currentRequest !== profileRequestIds.current[ venue.id ] ) {
				return;
			}
			setVenueState( setProfiles, venue.id, result );
			setVenueState( setProfileBaselines, venue.id, result );
		} catch ( error ) {
			if ( currentRequest !== profileRequestIds.current[ venue.id ] ) {
				return;
			}
			setVenueError( venue.id, 'profile', errorDetails( error ).message );
		}
	};
	const loadVenue = async ( venue ) => {
		if ( canAccess( venue ) ) {
			await loadProfile( venue );
		}
		await loadTeam( venue );
	};

	useEffect( () => {
		Promise.all( scopedVenues.map( loadVenue ) );
		loadClaims();
		// The scope is immutable for this mount; switching performs a full route navigation.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
	useEffect( () => {
		const warn = ( event ) => {
			if ( ! dirty ) {
				return;
			}
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	const switchVenue = ( venueId ) => {
		if (
			dirty &&
			// eslint-disable-next-line no-alert -- Native navigation guard is keyboard and screen-reader accessible.
			! window.confirm( 'Discard unsaved changes and switch venues?' )
		) {
			return;
		}
		const url = new URL( context.route_url );
		if ( venueId ) {
			url.searchParams.set( 'venue_id', venueId );
			url.searchParams.set( 'identity', `venue:${ venueId }` );
		}
		window.location.assign( url.toString() );
	};
	const switchIdentity = ( reference ) => {
		if (
			dirty &&
			// eslint-disable-next-line no-alert -- Native navigation guard is keyboard and screen-reader accessible.
			! window.confirm( 'Discard unsaved changes and switch identities?' )
		) {
			return;
		}
		const url = new URL( context.route_url );
		if ( reference ) {
			url.searchParams.set( 'identity', reference );
			if ( reference.startsWith( 'venue:' ) ) {
				url.searchParams.set( 'venue_id', reference.slice( 6 ) );
			}
		}
		window.location.assign( url.toString() );
	};
	// A File replaces the logo, null clears it, and undefined saves text edits.
	const saveProfile = async ( venue, logoFile ) => {
		const baseline = profileBaselines[ venue.id ];
		const draft = profileChanges( profiles[ venue.id ], baseline );
		const isLogoChange = logoFile !== undefined;
		setVenueState( setSavingProfiles, venue.id, true );
		const setStatus = ( status ) =>
			setVenueState(
				setProfileStatuses,
				venue.id,
				status && { ...status, forLogo: isLogoChange }
			);
		setStatus(
			logoFile ? { tone: 'info', message: 'Uploading logo...' } : null
		);
		try {
			let changes = draft;
			if ( isLogoChange ) {
				const attachmentId = logoFile
					? await uploadVenueLogo( venue.id, logoFile )
					: 0;
				changes = { logo_attachment_id: attachmentId };
				setStatus( {
					tone: 'info',
					message: 'Saving logo...',
				} );
			}
			const result = await runAbility(
				'extrachill/update-venue-profile',
				{
					venue_term_id: venue.id,
					expected_revision: baseline.revision,
					profile: changes,
				}
			);
			// Logo actions save immediately without committing unrelated text edits.
			setVenueState(
				setProfiles,
				venue.id,
				isLogoChange ? { ...result.profile, ...draft } : result.profile
			);
			setVenueState( setProfileBaselines, venue.id, result.profile );
			setStatus( {
				tone: 'success',
				message: isLogoChange
					? 'Venue logo updated.'
					: 'Venue profile saved.',
			} );
		} catch ( error ) {
			const details = errorDetails( error );
			setStatus( {
				tone: details.status === 409 ? 'warning' : 'error',
				message:
					details.status === 409
						? `${ details.message } Reload before saving again.`
						: details.message,
			} );
		} finally {
			setVenueState( setSavingProfiles, venue.id, false );
		}
	};

	const tabContext = { context, accessibleVenues, manageableVenues };
	const tabs = applyFilters(
		'extrachill.venueSettings.tabs',
		defaultVenueTabs(
			accessibleVenues.length > 0,
			manageableVenues.length > 0,
			doorVenues.length > 0
		),
		tabContext
	).filter( ( tab ) => ! tab.isVisible || tab.isVisible( tabContext ) );
	const resolvedActiveTab = tabs.some( ( tab ) => tab.id === activeTab )
		? activeTab
		: tabs[ 0 ]?.id;
	const renderVenuePanel = ( venue, tab, values ) => {
		const errors = loadErrors[ venue.id ] || {};
		const idPrefix = selected ? '' : `venue-${ venue.id }-`;
		const definition = tabs.find( ( item ) => item.id === tab );
		if ( definition?.component ) {
			const Component = definition.component;
			return (
				<Component
					venue={ venue }
					tab={ tab }
					idPrefix={ idPrefix }
					context={ context }
					extension={ values[ definition.extension ] }
				/>
			);
		}
		if ( tab === 'link-page' ) {
			return (
				<SharedLinkPageEditor
					identityType="venue"
					identityId={ venue.id }
					identityName={ venue.name }
					initialStatus={ venue.link_page?.status || 'unavailable' }
					onDirtyChange={ ( value ) =>
						setLinkPageDirty( `venue:${ venue.id }`, value )
					}
				/>
			);
		}
		if ( tab === 'door' ) {
			return (
				<DoorTab
					venue={ venue }
					docsUrl={ context.docs_urls?.working_the_door }
				/>
			);
		}
		if ( tab === 'calendar-feed' ) {
			return <CalendarFeedTab venue={ venue } />;
		}
		if ( tab === 'graphics' ) {
			return <GraphicsTab venue={ venue } />;
		}
		if ( tab === 'tickets' ) {
			return (
				<TicketsTab
					seller={ { type: 'venue', id: venue.id } }
					docsUrls={ context.docs_urls }
				/>
			);
		}
		if ( tab === 'venue' ) {
			if ( errors.profile ) {
				return (
					<Panel>
						<InlineStatus tone="error">
							{ errors.profile }
						</InlineStatus>
						<button
							type="button"
							className="button-secondary"
							onClick={ () => loadProfile( venue ) }
						>
							Retry profile
						</button>
					</Panel>
				);
			}
			return profiles[ venue.id ] ? (
				<ProfileTab
					docsUrl={ context.docs_urls?.managing_a_venue }
					profile={ profiles[ venue.id ] }
					baseline={ profileBaselines[ venue.id ] }
					setProfile={ ( value ) =>
						setVenueState( setProfiles, venue.id, value )
					}
					onSave={ () => saveProfile( venue ) }
					onLogoChange={ ( file ) => saveProfile( venue, file ) }
					saving={ Boolean( savingProfiles[ venue.id ] ) }
					status={ profileStatuses[ venue.id ] }
					idPrefix={ idPrefix }
				/>
			) : (
				<LoadingPanel label="Loading profile..." />
			);
		}
		if ( tab === 'team' ) {
			return (
				<>
					<Status
						state={
							errors.team
								? { tone: 'warning', message: errors.team }
								: null
						}
						onRetry={ () => loadTeam( venue ) }
					/>
					<TeamTab
						venueId={ venue.id }
						members={ members[ venue.id ] || [] }
						invitations={ invitations[ venue.id ] || [] }
						onRefresh={ () => loadTeam( venue ) }
						idPrefix={ idPrefix }
						currentUserId={ context.user?.id || 0 }
					/>
				</>
			);
		}
		return null;
	};
	const renderPanel = ( tab, values ) => {
		const definition = tabs.find( ( item ) => item.id === tab );
		if ( definition?.scope === 'workspace' && definition.component ) {
			const Component = definition.component;
			return (
				<Component
					context={ context }
					venues={ accessibleVenues }
					extension={ values[ definition.extension ] }
				/>
			);
		}
		const venuesByTab = { team: manageableVenues, door: doorVenues };
		const venues = venuesByTab[ tab ] || accessibleVenues;
		return venues.map( ( venue ) => (
			<section
				className="ec-venue-settings__venue-scope"
				key={ venue.id }
				aria-labelledby={
					selected ? undefined : `venue-scope-${ tab }-${ venue.id }`
				}
			>
				{ ! selected && (
					<h2 id={ `venue-scope-${ tab }-${ venue.id }` }>
						{ venue.name }
					</h2>
				) }
				{ renderVenuePanel( venue, tab, values ) }
			</section>
		) );
	};
	const claimsQueue = context.user.is_admin ? (
		<>
			<Status
				state={
					loadErrors.claims
						? { tone: 'error', message: loadErrors.claims }
						: null
				}
				onRetry={ loadClaims }
			/>
			{ claims.length > 0 && (
				<ClaimsTab
					claims={ claims }
					venues={ context.claim_venues }
					onRefresh={ loadClaims }
				/>
			) }
		</>
	) : null;
	const renderWorkspace = ( values ) => {
		if ( promoterMode ) {
			return (
				<PromoterWorkspacePanel
					workspace={ workspace }
					shopManagerUrl={ context.shop_manager_url || '' }
					onLinkPageDirtyChange={ ( value ) =>
						setLinkPageDirty(
							`promoter:${ workspace.promoter?.id || 0 }`,
							value
						)
					}
				/>
			);
		}
		if (
			selected &&
			! canWorkDoor( selected ) &&
			! canManage( selected )
		) {
			if ( context.user.is_admin ) {
				return claimsQueue;
			}
			return (
				<ClaimPanel
					venues={ context.claim_venues }
					membership={ selected }
					initialVenueId={ context.requested_venue_id }
					missingVenueUrl={ context.missing_venue_url }
				/>
			);
		}
		if ( tabs.length === 0 ) {
			return context.user.is_admin ? (
				claimsQueue
			) : (
				<ClaimPanel
					venues={ context.claim_venues }
					membership={ selected }
					initialVenueId={ context.requested_venue_id }
					missingVenueUrl={ context.missing_venue_url }
				/>
			);
		}

		return (
			<>
				{ claimsQueue }
				<ResponsiveTabs
					tabs={ tabs }
					active={ resolvedActiveTab }
					onChange={ setActiveTab }
					renderPanel={ ( tab ) => renderPanel( tab, values ) }
					mobileBreakpoint={ 720 }
					syncWithHash
					contextSurface="venue-settings"
				/>
			</>
		);
	};

	return (
		<BlockShell className="ec-venue-settings__shell">
			<BlockShellInner>
				<ManagedIdentitySelector
					identities={ workspace.identities || [] }
					selectedReference={ workspace.selection?.reference || '' }
					onChange={ switchIdentity }
				/>
				{ ! promoterMode && (
					<VenueWorkspaceHeader
						venues={ context.venues }
						selected={ selected }
						onSwitchVenue={ switchVenue }
						shopManagerUrl={ context.shop_manager_url || '' }
					/>
				) }
				<ExtensionProviders
					extensions={ extensions }
					context={ context }
					venues={ accessibleVenues }
					profiles={ profiles }
					onDirtyChange={ ( id, value ) =>
						setVenueState( setExtensionDirty, id, value )
					}
				>
					{ renderWorkspace }
				</ExtensionProviders>
			</BlockShellInner>
		</BlockShell>
	);
}

document
	.querySelectorAll( '.ec-venue-settings__root' )
	.forEach( ( element ) => {
		const contextElement = document.getElementById(
			element.dataset.contextId
		);
		if ( ! contextElement ) {
			return;
		}
		try {
			const context = JSON.parse( contextElement.textContent );
			createRoot( element ).render(
				context.artist_sales ? (
					<ArtistTicketSales context={ context } />
				) : (
					<VenueSettingsApp context={ context } />
				)
			);
		} catch {
			element.innerHTML =
				'<div class="ec-inline-status ec-inline-status--error" role="alert">Venue settings could not start. Refresh the page to try again.</div>';
		}
	} );
