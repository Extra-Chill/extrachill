/**
 * WordPress dependencies
 */
import { useEffect, useRef, useState } from '@wordpress/element';

/**
 * External dependencies
 */
import {
	Badge,
	InlineStatus,
	Panel,
	PanelHeader,
} from '@extrachill/components';

/**
 * Internal dependencies
 */
import { createTeamLinkPageAdapter } from './team-link-page-adapter';
import { TicketsTab } from './tickets-tab';

const noop = () => {};

export function SharedLinkPageEditor( {
	identityType,
	identityId,
	identityName,
	initialStatus,
	onDirtyChange,
} ) {
	const dirtyChangeRef = useRef( onDirtyChange || noop );
	dirtyChangeRef.current = onDirtyChange || noop;
	const [ runtimeReady, setRuntimeReady ] = useState(
		Boolean(
			window.ExtraChillLinkPageEditor?.mount &&
			window.ExtraChillLinkPageEditor?.registerAdapter
		)
	);
	const [ runtimeExpired, setRuntimeExpired ] = useState( false );
	const mountId = `ec-events-link-page-${ identityType }-${ identityId }`;
	useEffect( () => {
		const target = document.getElementById( mountId );
		if ( ! target ) {
			return undefined;
		}
		const adapterKey = `extrachill-events-link-pages-${ identityType }-${ identityId }`;
		const adapter = createTeamLinkPageAdapter(
			identityType,
			identityId,
			( value ) => dirtyChangeRef.current( value )
		);
		const editorConfiguration = {
			adapter: adapterKey,
			identities: [ { id: identityId, label: identityName } ],
			initialIdentity: identityId,
			status: initialStatus,
			limits: {
				sections: 10,
				linksPerSection: 25,
				sectionTitleLength: 200,
				linkTextLength: 200,
				urlLength: 2048,
				bioLength: 5000,
				displayNameLength: 200,
			},
			capabilities: {
				identity: false,
				bio: false,
				socials: false,
				backgroundMedia: false,
				subscriptions: false,
			},
		};
		let unmount;
		let expiry = 0;
		const registerAndMount = () => {
			const runtime = window.ExtraChillLinkPageEditor;
			if ( ! runtime?.mount || ! runtime?.registerAdapter ) {
				return false;
			}
			runtime.registerAdapter( adapterKey, adapter );
			unmount = runtime.mount( target, editorConfiguration );
			setRuntimeReady( true );
			window.clearTimeout( expiry );
			return true;
		};
		let interval = 0;
		if ( ! registerAndMount() ) {
			window.ecLinkPageEditorPendingAdapters =
				window.ecLinkPageEditorPendingAdapters || [];
			window.ecLinkPageEditorPendingAdapters.push( [
				adapterKey,
				adapter,
			] );
			interval = window.setInterval( () => {
				if ( registerAndMount() ) {
					window.clearInterval( interval );
				}
			}, 50 );
			expiry = window.setTimeout( () => {
				window.clearInterval( interval );
				setRuntimeExpired( true );
			}, 3000 );
		}
		return () => {
			window.clearInterval( interval );
			window.clearTimeout( expiry );
			unmount?.();
			window.ecLinkPageEditorPendingAdapters = (
				window.ecLinkPageEditorPendingAdapters || []
			).filter( ( [ name ] ) => name !== adapterKey );
			if ( window.ecLinkPageEditorAdapters ) {
				delete window.ecLinkPageEditorAdapters[ adapterKey ];
			}
		};
	}, [ identityId, identityName, identityType, initialStatus, mountId ] );
	return (
		<div className="ec-events-link-page-editor-status">
			{ ! runtimeReady && (
				<InlineStatus tone={ runtimeExpired ? 'warning' : 'info' }>
					{ runtimeExpired
						? 'Link Page management is unavailable.'
						: 'Loading Link Page editor...' }
				</InlineStatus>
			) }
			<div id={ mountId } className="ec-events-link-page-editor" />
		</div>
	);
}

export function ManagedIdentitySelector( {
	identities,
	selectedReference,
	onChange,
} ) {
	const venueIdentities = identities.filter(
		( item ) => item.type === 'venue'
	);
	const promoterIdentities = identities.filter(
		( item ) => item.type === 'promoter'
	);
	const selectedIsCurrent = identities.some(
		( identity ) => identity.reference === selectedReference
	);
	return (
		<section
			className="ec-managed-identity"
			aria-labelledby="ec-managed-identity-heading"
		>
			<div>
				<h2 id="ec-managed-identity-heading">Active identity</h2>
				<p>
					Choose who you are managing. This selection changes
					workspace context, not account permissions.
				</p>
			</div>
			<label htmlFor="ec-managed-identity-select">
				<span className="screen-reader-text">
					Active managed identity
				</span>
				<select
					id="ec-managed-identity-select"
					value={ selectedReference }
					onChange={ ( event ) => onChange( event.target.value ) }
				>
					<option value="">All managed venues</option>
					{ selectedReference && ! selectedIsCurrent && (
						<option value={ selectedReference } disabled>
							Unavailable selected identity
						</option>
					) }
					{ venueIdentities.length > 0 && (
						<optgroup label="Venue identities">
							{ venueIdentities.map( ( identity ) => (
								<option
									key={ identity.reference }
									value={ identity.reference }
								>
									{ identity.name }
								</option>
							) ) }
						</optgroup>
					) }
					{ promoterIdentities.length > 0 && (
						<optgroup label="Promoter organizations">
							{ promoterIdentities.map( ( identity ) => (
								<option
									key={ identity.reference }
									value={ identity.reference }
								>
									{ identity.name }
								</option>
							) ) }
						</optgroup>
					) }
				</select>
			</label>
			{ promoterIdentities.length === 0 && (
				<p className="ec-managed-identity__empty">
					No active promoter identities are available for this
					account.
				</p>
			) }
		</section>
	);
}

export function PromoterWorkspacePanel( {
	workspace,
	onLinkPageDirtyChange,
	shopManagerUrl = '',
} ) {
	const { selection, promoter } = workspace;
	if ( selection.state === 'stale' ) {
		return (
			<InlineStatus tone="warning" role="status">
				This managed identity is no longer active. Choose another
				identity.
			</InlineStatus>
		);
	}
	if ( selection.state === 'denied' ) {
		return (
			<InlineStatus tone="error" role="alert">
				You do not have access to the selected managed identity.
			</InlineStatus>
		);
	}
	if ( selection.state !== 'active' || ! promoter ) {
		return (
			<InlineStatus tone="info" role="status">
				Choose a promoter identity to open its workspace.
			</InlineStatus>
		);
	}
	return (
		<div
			className="ec-promoter-workspace"
			aria-labelledby="promoter-workspace-heading"
		>
			<Panel depth={ 2 }>
				<PanelHeader
					title={ promoter.name }
					description="Active verified promoter organization"
				/>
				<h1
					id="promoter-workspace-heading"
					className="screen-reader-text"
				>
					{ promoter.name } promoter workspace
				</h1>
				<p>
					<Badge tone="success" variant="solid">
						Active member
					</Badge>{ ' ' }
					{ promoter.is_owner && (
						<Badge tone="info" variant="solid">
							Organization owner
						</Badge>
					) }
				</p>
				{ shopManagerUrl && (
					<p>
						<a className="button-secondary" href={ shopManagerUrl }>
							Manage shop
						</a>
					</p>
				) }
			</Panel>

			{ promoter.is_owner && (
				<TicketsTab seller={ { type: 'promoter', id: promoter.id } } />
			) }

			{ /* PromoterLinkPages::management_url() links to #promoter-link-page,
			     so this anchor is part of that URL contract, not decoration. */ }
			<div id="promoter-link-page">
				<SharedLinkPageEditor
					identityType="promoter"
					identityId={ promoter.id }
					identityName={ promoter.name }
					initialStatus={ promoter.link_page.status }
					onDirtyChange={ onLinkPageDirtyChange }
				/>
			</div>
		</div>
	);
}
