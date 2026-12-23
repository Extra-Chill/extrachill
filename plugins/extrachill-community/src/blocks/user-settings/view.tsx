/**
 * WordPress dependencies
 */
import {
	useState,
	useEffect,
	useCallback,
	useRef,
	createRoot,
} from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { ComboboxControl } from '@wordpress/components';

/**
 * External dependencies
 */
import {
	BlockShell,
	BlockShellInner,
	ResponsiveTabs,
	Panel,
	PanelHeader,
	ActionRow,
	FieldGroup,
	BlockShellHeader,
} from '@extrachill/components';
import { cssVar, spacing, colors } from '@extrachill/tokens';

/**
 * Internal dependencies
 */
import { executeAbility } from '../../abilities';
import { TwoStepSignInSection } from './two-step-sign-in';
import type {
	UserSettings,
	UserProfile,
	ChangeEmailResponse,
	ChangePasswordResponse,
	RequestArtistAccessResponse,
	NotificationPreferences,
	EntitySubscriptionStatus,
	EntitySubscriptionIdentity,
	EntitySubscriptionList,
	ResolvedSubscriptionEntity,
} from '../../types/users';

const client = { execute: executeAbility };
const LOCATION_SEARCH_DEBOUNCE_MS = 250;
const RETIRED_EMAIL_SHARING_TYPES = new Set( [
	'artist-email-sharing',
	'venue-email-sharing',
] );

interface LocalScene {
	term_id: number;
	name: string;
	slug: string;
	url: string;
	coordinates: { lat: number; lon: number } | null;
	hierarchy: {
		region: string;
		state: string;
		label: string;
	};
}

interface EventLocationsResponse {
	locations: LocalScene[];
	location: LocalScene | null;
}

const styles = {
	button: {
		opacity: 0.7,
	},
	checkboxList: { listStyle: 'none', padding: 0, margin: 0 },
	checkboxItem: {
		padding: `${ cssVar( spacing.spacingSm ) } 0`,
		borderBottom: `1px solid ${ cssVar( colors.borderColor ) }`,
		display: 'flex',
		alignItems: 'center',
		gap: cssVar( spacing.spacingSm ),
	},
	mutedText: { color: cssVar( colors.mutedText ) },
} as const;

function Notice( {
	type,
	message,
}: {
	type: 'success' | 'error';
	message: string;
} ) {
	return (
		<div
			className={ `notice notice-${ type }` }
			role={ type === 'error' ? 'alert' : 'status' }
			aria-live={ type === 'error' ? 'assertive' : 'polite' }
			aria-atomic="true"
		>
			<p>{ message }</p>
		</div>
	);
}

export function AccountTab( {
	settings,
	onUpdate,
}: {
	settings: UserSettings;
	onUpdate: ( updated: UserSettings ) => void;
} ) {
	const [ firstName, setFirstName ] = useState( settings.first_name );
	const [ lastName, setLastName ] = useState( settings.last_name );
	const [ displayName, setDisplayName ] = useState( settings.display_name );
	const [ localSceneSlug, setLocalSceneSlug ] = useState< string | null >(
		settings.local_scene?.slug ?? null
	);
	const [ localSceneVisibility, setLocalSceneVisibility ] = useState(
		settings.local_scene_visibility
	);
	const [ concertHistoryVisibility, setConcertHistoryVisibility ] = useState(
		settings.concert_history_visibility
	);
	const [ eventAttendanceVisibility, setEventAttendanceVisibility ] =
		useState( settings.event_attendance_visibility );
	const [ localSceneChanged, setLocalSceneChanged ] = useState( false );
	const [ locationOptions, setLocationOptions ] = useState<
		Array< { label: string; value: string } >
	>(
		settings.local_scene
			? [
					{
						label:
							settings.local_scene.hierarchy?.label ??
							settings.local_scene.name,
						value: settings.local_scene.slug,
					},
			  ]
			: []
	);
	const [ locationSearchError, setLocationSearchError ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ notice, setNotice ] = useState< {
		type: 'success' | 'error';
		message: string;
	} | null >( null );
	const locationSearchTimeout = useRef< number | null >( null );
	const locationSearchRequest = useRef( 0 );

	const searchLocations = useCallback(
		( search: string ) => {
			const request = ++locationSearchRequest.current;
			if ( locationSearchTimeout.current !== null ) {
				window.clearTimeout( locationSearchTimeout.current );
			}
			const trimmed = search.trim();
			if ( ! trimmed ) {
				setLocationSearchError( false );
				setLocationOptions(
					settings.local_scene
						? [
								{
									label:
										settings.local_scene.hierarchy?.label ??
										settings.local_scene.name,
									value: settings.local_scene.slug,
								},
						  ]
						: []
				);
				return;
			}

			locationSearchTimeout.current = window.setTimeout( () => {
				client
					.execute< EventLocationsResponse >(
						'extrachill/user-event-locations',
						{ mode: 'search', search: trimmed, limit: 10 }
					)
					.then( ( result ) => {
						if ( request === locationSearchRequest.current ) {
							setLocationSearchError( false );
							setLocationOptions(
								result.locations.map( ( location ) => ( {
									label: location.hierarchy.label,
									value: location.slug,
								} ) )
							);
						}
					} )
					.catch( () => {
						if ( request === locationSearchRequest.current ) {
							setLocationSearchError( true );
							setLocationOptions( [] );
						}
					} );
			}, LOCATION_SEARCH_DEBOUNCE_MS );
		},
		[ settings.local_scene ]
	);

	useEffect(
		() => () => {
			if ( locationSearchTimeout.current !== null ) {
				window.clearTimeout( locationSearchTimeout.current );
			}
		},
		[]
	);

	const handleSave = useCallback( async () => {
		setSaving( true );
		setNotice( null );
		try {
			const input: Record< string, string > = {
				first_name: firstName,
				last_name: lastName,
				display_name: displayName,
				local_scene_visibility: localSceneVisibility,
				concert_history_visibility: concertHistoryVisibility,
				event_attendance_visibility: eventAttendanceVisibility,
			};
			if ( localSceneChanged ) {
				input.local_scene = localSceneSlug ?? '';
			}
			const result = await client.execute<
				UserSettings & { message?: string }
			>( 'extrachill/update-user-settings', input );
			onUpdate( result );
			setLocalSceneSlug( result.local_scene?.slug ?? null );
			setLocalSceneVisibility( result.local_scene_visibility );
			setConcertHistoryVisibility( result.concert_history_visibility );
			setEventAttendanceVisibility( result.event_attendance_visibility );
			setLocalSceneChanged( false );
			setNotice( {
				type: 'success',
				message: result.message || 'Account details updated.',
			} );
		} catch ( err ) {
			setNotice( {
				type: 'error',
				message: err instanceof Error ? err.message : 'Update failed.',
			} );
		}
		setSaving( false );
	}, [
		firstName,
		lastName,
		displayName,
		localSceneSlug,
		localSceneVisibility,
		concertHistoryVisibility,
		eventAttendanceVisibility,
		localSceneChanged,
		onUpdate,
	] );

	return (
		<Panel>
			{ notice && (
				<Notice type={ notice.type } message={ notice.message } />
			) }
			<FieldGroup label="First Name" htmlFor="ec-first-name">
				<input
					id="ec-first-name"
					type="text"
					value={ firstName }
					onChange={ ( e ) => setFirstName( e.target.value ) }
				/>
			</FieldGroup>
			<FieldGroup label="Last Name" htmlFor="ec-last-name">
				<input
					id="ec-last-name"
					type="text"
					value={ lastName }
					onChange={ ( e ) => setLastName( e.target.value ) }
				/>
			</FieldGroup>
			<FieldGroup label="Display Name" htmlFor="ec-display-name">
				<select
					id="ec-display-name"
					value={ displayName }
					onChange={ ( e ) => setDisplayName( e.target.value ) }
				>
					{ settings.display_name_options.map( ( option ) => (
						<option key={ option } value={ option }>
							{ option }
						</option>
					) ) }
				</select>
			</FieldGroup>
			<FieldGroup help="Choose the city or region that anchors your local music scene.">
				{ locationSearchError && (
					<Notice
						type="error"
						message="Local Scene search is temporarily unavailable."
					/>
				) }
				<ComboboxControl
					label="Local Scene"
					value={ localSceneSlug }
					options={ locationOptions }
					onFilterValueChange={ searchLocations }
					onChange={ ( slug ) => {
						setLocalSceneSlug( slug ?? null );
						setLocalSceneChanged( true );
					} }
					allowReset={ true }
					placeholder="Search cities and regions"
				/>
			</FieldGroup>
			<FieldGroup help="Private scenes still personalize your event experience but do not appear on your public profile or forum posts.">
				<label htmlFor="ec-local-scene-visibility">
					<input
						id="ec-local-scene-visibility"
						type="checkbox"
						checked={ localSceneVisibility === 'public' }
						onChange={ ( event ) =>
							setLocalSceneVisibility(
								event.target.checked ? 'public' : 'private'
							)
						}
					/>
					Show my Local Scene publicly
				</label>
			</FieldGroup>
			<FieldGroup>
				<label htmlFor="ec-concert-history-visibility">
					<input
						id="ec-concert-history-visibility"
						type="checkbox"
						aria-describedby="ec-concert-history-visibility-help"
						checked={ concertHistoryVisibility === 'public' }
						onChange={ ( event ) =>
							setConcertHistoryVisibility(
								event.target.checked ? 'public' : 'private'
							)
						}
					/>
					Show my concert history publicly
				</label>
				<p
					id="ec-concert-history-visibility-help"
					style={ styles.mutedText }
				>
					When private, only you and network administrators can view
					your tracked shows and concert stats.
				</p>
			</FieldGroup>
			<FieldGroup>
				<label htmlFor="ec-event-attendance-visibility">
					<input
						id="ec-event-attendance-visibility"
						type="checkbox"
						aria-describedby="ec-event-attendance-visibility-help"
						checked={ eventAttendanceVisibility === 'public' }
						onChange={ ( event ) =>
							setEventAttendanceVisibility(
								event.target.checked ? 'public' : 'private'
							)
						}
					/>
					Show me in event attendee lists
				</label>
				<p
					id="ec-event-attendance-visibility-help"
					style={ styles.mutedText }
				>
					Your attendance still counts toward event totals when this
					is private, but your name and avatar stay hidden from
					attendee lists.
				</p>
			</FieldGroup>
			<ActionRow>
				<button
					className="button-primary button-small"
					style={ saving ? styles.button : undefined }
					onClick={ handleSave }
					disabled={ saving }
				>
					{ saving ? 'Saving...' : 'Save Account Details' }
				</button>
			</ActionRow>
		</Panel>
	);
}

interface AuthSession {
	device_id: string;
	device_name: string | null;
	created_at: string;
	last_used_at: string | null;
	expires_at: string;
	current: boolean;
	oauth_client_id: string | null;
	oauth_client_name: string | null;
}

interface AuthSessionsResponse {
	sessions: AuthSession[];
}

interface RevokeSessionResponse {
	revoked: boolean;
}

function formatSessionTimestamp( iso: string | null ): string {
	if ( ! iso ) {
		return 'Never';
	}
	const date = new Date( iso );
	if ( Number.isNaN( date.getTime() ) ) {
		return iso;
	}
	return date.toLocaleString( undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} );
}

function sessionLabel( session: AuthSession ): string {
	if ( session.oauth_client_id ) {
		return session.oauth_client_name || session.oauth_client_id;
	}
	return session.device_name || 'Unnamed device';
}

function revokeButtonLabel(
	session: AuthSession,
	revokingId: string | null
): string {
	if ( revokingId === session.device_id ) {
		return 'Revoking...';
	}
	if ( session.current ) {
		return 'Current session';
	}
	return 'Revoke';
}

function ConnectedAppsSection() {
	const [ sessions, setSessions ] = useState< AuthSession[] >( [] );
	const [ loading, setLoading ] = useState( true );
	const [ revoking, setRevoking ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< {
		type: 'success' | 'error';
		message: string;
	} | null >( null );

	useEffect( () => {
		apiFetch< AuthSessionsResponse >( {
			path: 'extrachill/v1/auth/sessions',
			method: 'GET',
		} )
			.then( ( result ) => {
				setSessions( result.sessions );
			} )
			.catch( ( err ) => {
				setNotice( {
					type: 'error',
					message:
						err instanceof Error
							? err.message
							: 'Connected apps could not be loaded.',
				} );
			} )
			.finally( () => setLoading( false ) );
	}, [] );

	const revokeSession = useCallback( async ( session: AuthSession ) => {
		const label = sessionLabel( session );
		// eslint-disable-next-line no-alert
		const confirmed = window.confirm(
			`Revoke access for ${ label }? This cannot be undone.`
		);
		if ( ! confirmed ) {
			return;
		}
		setRevoking( session.device_id );
		setNotice( null );
		try {
			const result = await apiFetch< RevokeSessionResponse >( {
				path: `extrachill/v1/auth/sessions/${ session.device_id }`,
				method: 'DELETE',
			} );
			setSessions( ( current ) =>
				current.filter(
					( candidate ) => candidate.device_id !== session.device_id
				)
			);
			setNotice( {
				type: 'success',
				message: result.revoked
					? `${ label } can no longer renew its access. Any session already in progress ends within 15 minutes.`
					: `${ label } was already revoked.`,
			} );
		} catch ( err ) {
			setNotice( {
				type: 'error',
				message: err instanceof Error ? err.message : 'Revoke failed.',
			} );
		}
		setRevoking( null );
	}, [] );

	if ( loading ) {
		return (
			<div className="notice notice-info">
				<p>Loading connected apps...</p>
			</div>
		);
	}

	return (
		<>
			<h3>Connected Apps</h3>
			<p style={ styles.mutedText }>
				Third-party apps and devices with access to your account.
				Revoking access is immediate for new activity, but a session
				already in progress can continue for up to 15 minutes.
			</p>
			{ notice && (
				<Notice type={ notice.type } message={ notice.message } />
			) }
			{ sessions.length === 0 ? (
				<p style={ styles.mutedText }>
					No apps or devices are currently connected.
				</p>
			) : (
				<ul style={ styles.checkboxList }>
					{ sessions.map( ( session ) => (
						<li
							key={ session.device_id }
							style={ styles.checkboxItem }
						>
							<div style={ { flex: 1 } }>
								<strong>
									{ sessionLabel( session ) }
									{ session.current && ' (this device)' }
								</strong>
								<div style={ styles.mutedText }>
									{ session.oauth_client_id
										? 'Connected app'
										: 'Device session' }
									{ ' — created ' }
									{ formatSessionTimestamp(
										session.created_at
									) }
									{ ', last used ' }
									{ formatSessionTimestamp(
										session.last_used_at
									) }
								</div>
							</div>
							<button
								className="button-danger button-small"
								disabled={
									session.current ||
									revoking === session.device_id
								}
								title={
									session.current
										? 'Sign out of this device to revoke your current session.'
										: undefined
								}
								onClick={ () => revokeSession( session ) }
							>
								{ revokeButtonLabel( session, revoking ) }
							</button>
						</li>
					) ) }
				</ul>
			) }
		</>
	);
}

export function SecurityTab( {
	settings,
	onSettingsChange,
	userId = 0,
	twoFactor = false,
}: {
	settings: UserSettings;
	onSettingsChange: ( updated: UserSettings ) => void;
	userId?: number;
	twoFactor?: boolean;
} ) {
	const [ newEmail, setNewEmail ] = useState( '' );
	const [ currentPassword, setCurrentPassword ] = useState( '' );
	const [ newPassword, setNewPassword ] = useState( '' );
	const [ confirmPassword, setConfirmPassword ] = useState( '' );
	const [ emailSaving, setEmailSaving ] = useState( false );
	const [ passwordSaving, setPasswordSaving ] = useState( false );
	const [ notice, setNotice ] = useState< {
		type: 'success' | 'error';
		message: string;
	} | null >( null );

	const handleEmailChange = useCallback( async () => {
		setEmailSaving( true );
		setNotice( null );
		try {
			const result = await client.execute< ChangeEmailResponse >(
				'extrachill/change-user-email',
				{ new_email: newEmail }
			);
			setNotice( { type: 'success', message: result.message } );
			setNewEmail( '' );
			onSettingsChange( {
				...settings,
				pending_email: result.pending_email,
			} );
		} catch ( err ) {
			setNotice( {
				type: 'error',
				message:
					err instanceof Error ? err.message : 'Email change failed.',
			} );
		}
		setEmailSaving( false );
	}, [ newEmail, settings, onSettingsChange ] );

	const handlePasswordChange = useCallback( async () => {
		setPasswordSaving( true );
		setNotice( null );
		try {
			const result = await client.execute< ChangePasswordResponse >(
				'extrachill/change-user-password',
				{
					current_password: currentPassword,
					new_password: newPassword,
					confirm_password: confirmPassword,
				}
			);
			setNotice( { type: 'success', message: result.message } );
			setCurrentPassword( '' );
			setNewPassword( '' );
			setConfirmPassword( '' );
		} catch ( err ) {
			setNotice( {
				type: 'error',
				message:
					err instanceof Error
						? err.message
						: 'Password change failed.',
			} );
		}
		setPasswordSaving( false );
	}, [ currentPassword, newPassword, confirmPassword ] );

	return (
		<Panel>
			{ notice && (
				<Notice type={ notice.type } message={ notice.message } />
			) }
			<FieldGroup label="Current Email Address">
				<input type="email" value={ settings.email } disabled />
				{ settings.pending_email && (
					<div className="notice notice-info">
						<p>
							Email change pending - verification sent to{ ' ' }
							<strong>{ settings.pending_email }</strong>
						</p>
						<p>
							<small>
								Check your inbox and click the verification
								link.
							</small>
						</p>
					</div>
				) }
			</FieldGroup>
			<FieldGroup
				label="New Email Address"
				htmlFor="ec-new-email"
				help="A verification email will be sent to your new address. Your current email will remain active until verification is complete."
			>
				<input
					id="ec-new-email"
					type="email"
					value={ newEmail }
					onChange={ ( e ) => setNewEmail( e.target.value ) }
					placeholder="Enter new email address"
				/>
			</FieldGroup>
			<ActionRow>
				<button
					className="button-secondary button-small"
					style={
						emailSaving || ! newEmail ? styles.button : undefined
					}
					onClick={ handleEmailChange }
					disabled={ emailSaving || ! newEmail }
				>
					{ emailSaving ? 'Sending...' : 'Change Email' }
				</button>
			</ActionRow>
			<hr
				style={ {
					border: 'none',
					borderTop: `1px solid ${ cssVar( colors.borderColor ) }`,
					margin: `${ cssVar( spacing.spacingLg ) } 0`,
				} }
			/>
			<FieldGroup
				label="Current Password"
				htmlFor="ec-current-pass"
				required
			>
				<input
					id="ec-current-pass"
					type="password"
					value={ currentPassword }
					onChange={ ( e ) => setCurrentPassword( e.target.value ) }
					autoComplete="current-password"
				/>
			</FieldGroup>
			<FieldGroup label="New Password" htmlFor="ec-new-pass">
				<input
					id="ec-new-pass"
					type="password"
					value={ newPassword }
					onChange={ ( e ) => setNewPassword( e.target.value ) }
					autoComplete="new-password"
				/>
			</FieldGroup>
			<FieldGroup label="Confirm New Password" htmlFor="ec-confirm-pass">
				<input
					id="ec-confirm-pass"
					type="password"
					value={ confirmPassword }
					onChange={ ( e ) => setConfirmPassword( e.target.value ) }
					autoComplete="new-password"
				/>
			</FieldGroup>
			<ActionRow>
				<button
					className="button-primary button-small"
					style={
						passwordSaving || ! currentPassword || ! newPassword
							? styles.button
							: undefined
					}
					onClick={ handlePasswordChange }
					disabled={
						passwordSaving || ! currentPassword || ! newPassword
					}
				>
					{ passwordSaving ? 'Changing...' : 'Change Password' }
				</button>
			</ActionRow>
			<hr
				style={ {
					border: 'none',
					borderTop: `1px solid ${ cssVar( colors.borderColor ) }`,
					margin: `${ cssVar( spacing.spacingLg ) } 0`,
				} }
			/>
			{ twoFactor && userId > 0 && (
				<>
					<TwoStepSignInSection userId={ userId } />
					<hr
						style={ {
							border: 'none',
							borderTop: `1px solid ${ cssVar(
								colors.borderColor
							) }`,
							margin: `${ cssVar( spacing.spacingLg ) } 0`,
						} }
					/>
				</>
			) }
			<ConnectedAppsSection />
		</Panel>
	);
}

/** One artist mailing list the member is on (extrachill-artist-platform). */
interface ArtistMailingSubscription {
	subscriber_id: number;
	artist_id: number;
	artist_name: string;
	artist_url: string;
	subscribed_at: string;
}

const ARTIST_SUBSCRIPTIONS_PATH = 'extrachill/v1/artists/me/subscriptions';

function SubscriptionsTab() {
	const [ subscriptions, setSubscriptions ] = useState<
		ResolvedSubscriptionEntity[]
	>( [] );
	const [ artistLists, setArtistLists ] = useState<
		ArtistMailingSubscription[]
	>( [] );
	const [ artistListsError, setArtistListsError ] = useState( '' );
	const [ loading, setLoading ] = useState( true );
	const [ removing, setRemoving ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< {
		type: 'success' | 'error';
		message: string;
	} | null >( null );
	useEffect( () => {
		apiFetch< { subscriptions: ArtistMailingSubscription[] } >( {
			path: ARTIST_SUBSCRIPTIONS_PATH,
			method: 'GET',
		} )
			.then( ( result ) =>
				setArtistLists(
					Array.isArray( result?.subscriptions )
						? result.subscriptions
						: []
				)
			)
			.catch( () =>
				setArtistListsError(
					'Artist mailing lists could not be loaded.'
				)
			);
	}, [] );
	useEffect( () => {
		const load = async () => {
			try {
				const identities: EntitySubscriptionIdentity[] = [];
				const unresolved: ResolvedSubscriptionEntity[] = [];
				let page = 1;
				let totalPages = 1;
				do {
					const result =
						await client.execute< EntitySubscriptionList >(
							'extrachill/list-entity-subscriptions',
							{ page, per_page: 100 }
						);
					result.subscriptions
						.filter(
							( item ) =>
								! RETIRED_EMAIL_SHARING_TYPES.has(
									item.entity_type
								)
						)
						.forEach( ( item ) => {
							const supported =
								( item.entity_type === 'artist' &&
									item.taxonomy === 'artist' ) ||
								( item.entity_type === 'festival' &&
									item.taxonomy === 'festival' ) ||
								( item.entity_type === 'venue' &&
									item.taxonomy === 'venue' ) ||
								( item.entity_type === 'location' &&
									item.taxonomy === 'location' ) ||
								( item.entity_type === 'local_scene_digest' &&
									item.taxonomy === 'location' );
							if ( supported ) {
								identities.push( item );
							} else {
								unresolved.push( {
									...item,
									status: 'not_found',
									name: '',
									url: '',
									resolved: false,
								} );
							}
						} );
					totalPages = Math.max( 1, result.total_pages );
					page += 1;
				} while ( page <= totalPages );

				const chunks: EntitySubscriptionIdentity[][] = [];
				for (
					let offset = 0;
					offset < identities.length;
					offset += 100
				) {
					chunks.push( identities.slice( offset, offset + 100 ) );
				}
				const enriched = await Promise.all(
					chunks.map( ( chunk ) =>
						client
							.execute< {
								schema_version: '1';
								entities: ResolvedSubscriptionEntity[];
							} >(
								'extrachill/community-resolve-subscription-entities',
								{ schema_version: '1', identities: chunk }
							)
							.catch( () => ( {
								schema_version: '1' as const,
								entities: chunk.map( ( identity ) => ( {
									...identity,
									status: 'provider_error' as const,
									name: '',
									url: '',
									resolved: false,
								} ) ),
							} ) )
					)
				);
					setSubscriptions( [
						...enriched.flatMap( ( result ) => result.entities ),
						...unresolved,
					] );
			} catch ( err ) {
				setNotice( {
					type: 'error',
					message:
						err instanceof Error
							? err.message
							: 'Subscriptions could not be loaded.',
				} );
			} finally {
				setLoading( false );
			}
		};
		load();
	}, [] );

	const identityKey = ( item: EntitySubscriptionIdentity ) =>
		`${ item.entity_type }/${ item.taxonomy }/${ item.slug }`;

	const unsubscribe = useCallback(
		async ( item: ResolvedSubscriptionEntity ) => {
			const key = identityKey( item );
			setRemoving( key );
			setNotice( null );
			try {
				await client.execute( 'extrachill/entity-unsubscribe', {
					entity_type: item.entity_type,
					taxonomy: item.taxonomy,
					slug: item.slug,
				} );
				setSubscriptions( ( current ) =>
					current.filter(
						( candidate ) => identityKey( candidate ) !== key
					)
				);
				setNotice( {
					type: 'success',
					message: 'Subscription removed.',
				} );
			} catch ( err ) {
				setNotice( {
					type: 'error',
					message:
						err instanceof Error ? err.message : 'Update failed.',
				} );
			}
			setRemoving( null );
		},
		[]
	);

	const removeArtistList = useCallback(
		async ( item: ArtistMailingSubscription ) => {
			const key = `artist-list/${ item.subscriber_id }`;
			setRemoving( key );
			setNotice( null );
			try {
				await apiFetch( {
					path: `${ ARTIST_SUBSCRIPTIONS_PATH }/${ item.subscriber_id }`,
					method: 'DELETE',
				} );
				setArtistLists( ( current ) =>
					current.filter(
						( candidate ) =>
							candidate.subscriber_id !== item.subscriber_id
					)
				);
				setNotice( {
					type: 'success',
					message: `You left ${ item.artist_name }'s mailing list.`,
				} );
			} catch ( err ) {
				setNotice( {
					type: 'error',
					message:
						err instanceof Error ? err.message : 'Update failed.',
				} );
			}
			setRemoving( null );
		},
		[]
	);

	if ( loading ) {
		return (
			<div className="notice notice-info">
				<p>Loading subscriptions...</p>
			</div>
		);
	}
	const renderEntity = ( item: ResolvedSubscriptionEntity ) => {
		const key = identityKey( item );
		const label = item.name || item.slug || 'Unknown subscription';
		const isDigest = item.entity_type === 'local_scene_digest';
		let description = item.entity_type.replaceAll( '-', ' ' );
		if ( ! item.resolved ) {
			description = `Unavailable identity: ${ key }`;
		}
		if ( isDigest ) {
			description =
				'Weekly Local Scene digest. Manage delivery in Notifications.';
		}
		return (
			<li key={ key } style={ styles.checkboxItem }>
				<div style={ { flex: 1 } }>
					<strong>
						{ item.url ? (
							<a href={ item.url }>{ label }</a>
						) : (
							label
						) }
					</strong>
					<div style={ styles.mutedText }>{ description }</div>
					{ isDigest && (
						<a href="#tab-notifications">Notification settings</a>
					) }
				</div>
				<button
					className="button button-small"
					disabled={ removing === key }
					onClick={ () => unsubscribe( item ) }
				>
					{ removing === key ? 'Removing...' : 'Unsubscribe' }
				</button>
			</li>
		);
	};

	const renderArtistList = ( item: ArtistMailingSubscription ) => {
		const key = `artist-list/${ item.subscriber_id }`;
		return (
			<li key={ key } style={ styles.checkboxItem }>
				<div style={ { flex: 1 } }>
					<strong>
						{ item.artist_url ? (
							<a href={ item.artist_url }>{ item.artist_name }</a>
						) : (
							item.artist_name
						) }
					</strong>
					<div style={ styles.mutedText }>
						Artist mailing list. Emails come from the artist.
					</div>
				</div>
				<button
					className="button-tertiary button-small"
					disabled={ removing === key }
					onClick={ () => removeArtistList( item ) }
				>
					{ removing === key ? 'Removing...' : 'Unsubscribe' }
				</button>
			</li>
		);
	};

	return (
		<Panel>
			<PanelHeader description="Review your private Extra Chill notification subscriptions." />
			{ notice && (
				<Notice type={ notice.type } message={ notice.message } />
			) }
			<h3>Extra Chill update subscriptions</h3>
			<p style={ styles.mutedText }>
				Private subscriptions used by Extra Chill to send updates you
				explicitly requested, plus artist mailing lists you joined with
				your account email.
			</p>
			{ subscriptions.length === 0 && artistLists.length === 0 ? (
				<p style={ styles.mutedText }>
					You are not subscribed to any entity updates.
				</p>
			) : (
				<ul style={ styles.checkboxList }>
					{ subscriptions.map( renderEntity ) }
					{ artistLists.map( renderArtistList ) }
				</ul>
			) }
			{ artistListsError && (
				<p style={ styles.mutedText }>{ artistListsError }</p>
			) }
		</Panel>
	);
}

function NotificationsTab( {
	localScene,
}: {
	localScene: UserSettings[ 'local_scene' ];
} ) {
	const [ loading, setLoading ] = useState( true );
	const [ saving, setSaving ] = useState( false );
	const [ emailsEnabled, setEmailsEnabled ] = useState( true );
	const [ autoSubscribe, setAutoSubscribe ] = useState( true );
	const [ pushEnabled, setPushEnabled ] = useState( true );
	const [ sceneDigestEnabled, setSceneDigestEnabled ] = useState( false );
	const [ savedSceneDigestEnabled, setSavedSceneDigestEnabled ] =
		useState( false );
	const [ notice, setNotice ] = useState< {
		type: 'success' | 'error';
		message: string;
	} | null >( null );

	useEffect( () => {
		setLoading( true );
		const digestStatus = localScene
			? client.execute< EntitySubscriptionStatus >(
					'extrachill/entity-subscription-status',
					{
						entity_type: 'local_scene_digest',
						taxonomy: 'location',
						slug: localScene.slug,
					}
			  )
			: Promise.resolve( null );

		Promise.all( [
			client.execute< NotificationPreferences >(
				'extrachill/get-notification-preferences'
			),
			digestStatus,
		] )
			.then( ( [ preferences, status ] ) => {
				setEmailsEnabled( preferences.emails_enabled );
				setAutoSubscribe( preferences.auto_subscribe_replies );
				setPushEnabled( preferences.push_enabled ?? true );
				setSceneDigestEnabled( status?.subscribed ?? false );
				setSavedSceneDigestEnabled( status?.subscribed ?? false );
				setLoading( false );
			} )
			.catch( ( err ) => {
				setNotice( {
					type: 'error',
					message:
						err instanceof Error
							? err.message
							: 'Notification preferences could not be loaded.',
				} );
				setLoading( false );
			} );
	}, [ localScene ] );

	const handleSave = useCallback( async () => {
		setSaving( true );
		setNotice( null );
		try {
			const updates = [
				client.execute( 'extrachill/update-notification-preferences', {
					emails_enabled: emailsEnabled,
					auto_subscribe_replies: autoSubscribe,
					push_enabled: pushEnabled,
				} ),
			];
			if (
				localScene &&
				sceneDigestEnabled !== savedSceneDigestEnabled
			) {
				updates.push(
					client.execute(
						sceneDigestEnabled
							? 'extrachill/entity-subscribe'
							: 'extrachill/entity-unsubscribe',
						{
							entity_type: 'local_scene_digest',
							taxonomy: 'location',
							slug: localScene.slug,
						}
					)
				);
			}
			await Promise.all( updates );
			setSavedSceneDigestEnabled( sceneDigestEnabled );
			setNotice( {
				type: 'success',
				message: 'Notification preferences updated.',
			} );
		} catch ( err ) {
			setNotice( {
				type: 'error',
				message: err instanceof Error ? err.message : 'Update failed.',
			} );
		}
		setSaving( false );
	}, [
		emailsEnabled,
		autoSubscribe,
		pushEnabled,
		localScene,
		sceneDigestEnabled,
		savedSceneDigestEnabled,
	] );

	if ( loading ) {
		return (
			<div className="notice notice-info">
				<p>Loading notification preferences...</p>
			</div>
		);
	}

	return (
		<Panel>
			<PanelHeader description="Control how Extra Chill keeps you in the loop." />
			{ notice && (
				<Notice type={ notice.type } message={ notice.message } />
			) }
			<ul style={ styles.checkboxList }>
				<li style={ styles.checkboxItem }>
					<input
						type="checkbox"
						id="ec-notif-emails"
						checked={ emailsEnabled }
						onChange={ ( e ) =>
							setEmailsEnabled( e.target.checked )
						}
					/>
					<label
						htmlFor="ec-notif-emails"
						style={ { fontWeight: 'normal', cursor: 'pointer' } }
					>
						<strong>Email notifications</strong>
						<div style={ styles.mutedText }>
							Receive email digests for your notifications.
						</div>
					</label>
				</li>
				<li style={ styles.checkboxItem }>
					<input
						type="checkbox"
						id="ec-notif-push"
						checked={ pushEnabled }
						onChange={ ( e ) => setPushEnabled( e.target.checked ) }
					/>
					<label
						htmlFor="ec-notif-push"
						style={ { fontWeight: 'normal', cursor: 'pointer' } }
					>
						<strong>Push notifications</strong>
						<div style={ styles.mutedText }>
							Get replies, mentions and requests on your phone
							through the Extra Chill app.
						</div>
					</label>
				</li>
				<li style={ styles.checkboxItem }>
					<input
						type="checkbox"
						id="ec-notif-auto-subscribe"
						checked={ autoSubscribe }
						onChange={ ( e ) =>
							setAutoSubscribe( e.target.checked )
						}
					/>
					<label
						htmlFor="ec-notif-auto-subscribe"
						style={ { fontWeight: 'normal', cursor: 'pointer' } }
					>
						<strong>Auto-subscribe to replies</strong>
						<div style={ styles.mutedText }>
							Automatically subscribe to reply notifications.
						</div>
					</label>
				</li>
				<li style={ styles.checkboxItem }>
					{ localScene ? (
						<>
							<input
								type="checkbox"
								id="ec-local-scene-digest"
								checked={ sceneDigestEnabled }
								onChange={ ( e ) =>
									setSceneDigestEnabled( e.target.checked )
								}
							/>
							<label
								htmlFor="ec-local-scene-digest"
								style={ {
									fontWeight: 'normal',
									cursor: 'pointer',
								} }
							>
								<strong>
									Weekly { localScene.name } Local Scene
									digest
								</strong>
								<div style={ styles.mutedText }>
									Receive weekly email and in-app event picks.
									Email delivery also requires Email
									notifications above.
								</div>
							</label>
						</>
					) : (
						<div>
							<strong>Weekly Local Scene digest</strong>
							<div style={ styles.mutedText }>
								Choose a Local Scene in{ ' ' }
								<a href="#tab-account-details">
									Account Details
								</a>{ ' ' }
								before subscribing.
							</div>
						</div>
					) }
				</li>
			</ul>
			<ActionRow>
				<button
					className="button-primary button-small"
					style={ saving ? styles.button : undefined }
					onClick={ handleSave }
					disabled={ saving }
				>
					{ saving ? 'Saving...' : 'Save Preferences' }
				</button>
			</ActionRow>
		</Panel>
	);
}

function ArtistPlatformTab( {
	artistAccess,
	artistSiteUrl,
	hasArtists,
	canCreateArtists,
}: {
	artistAccess: {
		status: string;
		type: string;
		request_type?: string;
		requested_at?: number;
	};
	artistSiteUrl: string;
	hasArtists: boolean;
	canCreateArtists: boolean;
} ) {
	const [ accessType, setAccessType ] = useState< 'artist' | 'professional' >(
		'artist'
	);
	const [ submitting, setSubmitting ] = useState( false );
	const [ notice, setNotice ] = useState< {
		type: 'success' | 'error';
		message: string;
	} | null >( null );
	const [ currentStatus, setCurrentStatus ] = useState( artistAccess.status );

	const handleRequest = useCallback( async () => {
		setSubmitting( true );
		setNotice( null );
		try {
			const result = await client.execute< RequestArtistAccessResponse >(
				'extrachill/request-artist-access',
				{ type: accessType }
			);
			setNotice( { type: 'success', message: result.message } );
			setCurrentStatus( 'pending' );
		} catch ( err ) {
			setNotice( {
				type: 'error',
				message: err instanceof Error ? err.message : 'Request failed.',
			} );
		}
		setSubmitting( false );
	}, [ accessType ] );

	return (
		<Panel>
			{ notice && (
				<Notice type={ notice.type } message={ notice.message } />
			) }
			{ currentStatus === 'approved' && (
				<div className="notice notice-success">
					<p>
						<strong>You have artist platform access!</strong>
					</p>
					<p>
						You can create artist profiles and link pages on
						extrachill.link.
					</p>
					{ hasArtists && (
						<ActionRow>
							<a
								href={ `${ artistSiteUrl }/manage-artist` }
								className="button-primary button-small"
							>
								Manage Artist
							</a>
						</ActionRow>
					) }
					{ ! hasArtists && canCreateArtists && (
						<ActionRow>
							<a
								href={ `${ artistSiteUrl }/create-artist` }
								className="button-primary button-small"
							>
								Create Artist Profile
							</a>
						</ActionRow>
					) }
				</div>
			) }
			{ currentStatus === 'pending' && (
				<div className="notice notice-info">
					<p>
						<strong>Your request is pending admin review.</strong>
					</p>
					{ artistAccess.request_type && (
						<p>
							You requested access as &quot;
							{ artistAccess.request_type === 'artist'
								? 'I am a musician'
								: 'I work in the music industry' }
							&quot;
							{ artistAccess.requested_at
								? ` on ${ new Date(
										artistAccess.requested_at * 1000
								  ).toLocaleDateString() }`
								: '' }
							.
						</p>
					) }
					<p>An administrator will review your request shortly.</p>
				</div>
			) }
			{ currentStatus === 'none' && (
				<>
					<p
						style={ {
							...styles.mutedText,
							marginBottom: cssVar( spacing.spacingMd ),
						} }
					>
						Get access to create artist profiles and link pages on
						extrachill.link.
					</p>
					<fieldset>
						<legend>Select which best describes you:</legend>
						<p>
							<label htmlFor="ec-artist-access-type-artist">
								<input
									id="ec-artist-access-type-artist"
									type="radio"
									name="ec-artist-access-type"
									value="artist"
									checked={ accessType === 'artist' }
									onChange={ () => setAccessType( 'artist' ) }
								/>
								I am a musician
							</label>
						</p>
						<p>
							<label htmlFor="ec-artist-access-type-professional">
								<input
									id="ec-artist-access-type-professional"
									type="radio"
									name="ec-artist-access-type"
									value="professional"
									checked={ accessType === 'professional' }
									onChange={ () =>
										setAccessType( 'professional' )
									}
								/>
								I work in the music industry
							</label>
						</p>
					</fieldset>
					<ActionRow>
						<button
							className="button-primary button-small"
							style={ submitting ? styles.button : undefined }
							onClick={ handleRequest }
							disabled={ submitting }
						>
							{ submitting ? 'Submitting...' : 'Request Access' }
						</button>
					</ActionRow>
				</>
			) }
		</Panel>
	);
}

export type AccountDeletionStatus = 'allowed' | 'staff' | 'unavailable';

const ACCOUNT_DELETION_CONFIRMATION = 'DELETE';

/**
 * Human-readable message from a failed ability call. Core's REST transport
 * rejects with a plain `{ code, message }` object rather than an Error.
 *
 * @param err      Rejection value.
 * @param fallback Message used when the rejection carries none.
 * @return Message to show the member.
 */
function failureMessage( err: unknown, fallback: string ): string {
	if ( err instanceof Error && err.message ) {
		return err.message;
	}
	if (
		err &&
		typeof err === 'object' &&
		'message' in err &&
		typeof ( err as { message: unknown } ).message === 'string' &&
		( err as { message: string } ).message
	) {
		return ( err as { message: string } ).message;
	}
	return fallback;
}

export function DeleteAccountSection( {
	status,
	homeUrl,
	redirect = ( url: string ) => window.location.assign( url ),
	redirectDelayMs = 2000,
}: {
	status: AccountDeletionStatus;
	homeUrl: string;
	redirect?: ( url: string ) => void;
	redirectDelayMs?: number;
} ) {
	const [ confirmation, setConfirmation ] = useState( '' );
	const [ deleting, setDeleting ] = useState( false );
	const [ deleted, setDeleted ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const confirmed = confirmation === ACCOUNT_DELETION_CONFIRMATION;

	const handleDelete = useCallback( async () => {
		if ( ! confirmed ) {
			return;
		}
		setDeleting( true );
		setError( null );
		try {
			await client.execute< { deleted: boolean } >(
				'extrachill/delete-my-account',
				{ confirm: ACCOUNT_DELETION_CONFIRMATION }
			);
			// The server already signed this browser out.
			setDeleted( true );
			window.setTimeout( () => redirect( homeUrl ), redirectDelayMs );
		} catch ( err ) {
			setError(
				failureMessage(
					err,
					'Your account could not be deleted. Please try again or contact the Extra Chill team.'
				)
			);
			setDeleting( false );
		}
	}, [ confirmed, homeUrl, redirect, redirectDelayMs ] );

	if ( status === 'unavailable' ) {
		return null;
	}

	return (
		<Panel>
			<section aria-labelledby="ec-delete-account-title">
				<h3 id="ec-delete-account-title">Delete account</h3>
				{ status === 'staff' ? (
					<p style={ styles.mutedText }>
						Staff accounts can&apos;t be deleted here. Please
						contact the Extra Chill team.
					</p>
				) : (
					<>
						<p>
							Deleting your account is permanent and can&apos;t be
							undone. It removes your account from every Extra
							Chill site, not just this one.
						</p>
						<p>This deletes:</p>
						<ul>
							<li>Your profile</li>
							<li>Your sign-in on every Extra Chill site</li>
							<li>
								Your forum topics and replies. Topics you
								started go along with everyone&apos;s replies in
								them.
							</li>
							<li>Any articles you wrote</li>
							<li>Your concert history and ratings</li>
						</ul>
						<p style={ styles.mutedText }>
							You&apos;ll also stop getting the Extra Chill
							newsletter.
						</p>
						<p>These can stay public:</p>
						<ul>
							<li>Your comments on articles and events</li>
							<li>
								Some artist profiles or events you added. Others
								are deleted with your account.
							</li>
						</ul>
						<p>
							Want those removed, or need to hand over an artist
							profile, venue or shop?{ ' ' }
							<a href="https://extrachill.com/contact-us/">
								Contact the Extra Chill team
							</a>{ ' ' }
							before you delete your account.
						</p>
						{ error && <Notice type="error" message={ error } /> }
						{ deleted ? (
							<Notice
								type="success"
								message="Your account has been deleted. Taking you to the home page..."
							/>
						) : (
							<>
								<FieldGroup
									label="Type DELETE to confirm"
									htmlFor="ec-delete-account-confirm"
								>
									<input
										id="ec-delete-account-confirm"
										type="text"
										value={ confirmation }
										autoComplete="off"
										spellCheck={ false }
										onChange={ ( e ) =>
											setConfirmation( e.target.value )
										}
										disabled={ deleting }
									/>
								</FieldGroup>
								<ActionRow>
									<button
										type="button"
										className="button-danger button-medium"
										style={
											! confirmed || deleting
												? styles.button
												: undefined
										}
										onClick={ handleDelete }
										disabled={ ! confirmed || deleting }
									>
										{ deleting
											? 'Deleting...'
											: 'Delete my account' }
									</button>
								</ActionRow>
							</>
						) }
					</>
				) }
			</section>
		</Panel>
	);
}

type TabId =
	| 'account-details'
	| 'security'
	| 'subscriptions'
	| 'notifications'
	| 'artist-platform';

export function UserSettingsApp( {
	artistSiteUrl,
	hasArtists,
	canCreateArtists,
	userId,
	accountDeletion = 'unavailable',
	homeUrl = '/',
	twoFactor = false,
}: {
	artistSiteUrl: string;
	hasArtists: boolean;
	canCreateArtists: boolean;
	userId: number;
	accountDeletion?: AccountDeletionStatus;
	homeUrl?: string;
	twoFactor?: boolean;
} ) {
	const [ activeTab, setActiveTab ] = useState< TabId >( 'account-details' );
	const [ settings, setSettings ] = useState< UserSettings | null >( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState< string | null >( null );
	const [ artistAccess, setArtistAccess ] = useState< {
		status: string;
		type: string;
		request_type?: string;
		requested_at?: number;
	} >( { status: 'none', type: '' } );

	useEffect( () => {
		client
			.execute< UserProfile >( 'extrachill/get-user-profile', {
				user_id: userId,
			} )
			.then( ( profileData ) => {
				setArtistAccess( profileData.artist_access );
			} )
			.catch( () => undefined );

		client
			.execute< UserSettings >( 'extrachill/get-user-settings' )
			.then( ( settingsData ) => {
				setSettings( settingsData );
				setLoading( false );
			} )
			.catch( ( err ) => {
				setError(
					err instanceof Error
						? err.message
						: 'Failed to load settings.'
				);
				setLoading( false );
			} );
	}, [ userId ] );

	const switchTab = useCallback( ( tab: TabId ) => {
		setActiveTab( tab );
	}, [] );
	if ( loading ) {
		return (
			<div className="notice notice-info">
				<p>Loading settings...</p>
			</div>
		);
	}
	if ( error || ! settings ) {
		return (
			<Notice
				type="error"
				message={ error || 'Failed to load settings.' }
			/>
		);
	}

	const tabs: Array< { id: TabId; label: string } > = [
		{ id: 'account-details', label: 'Account Details' },
		{ id: 'security', label: 'Security' },
		{ id: 'subscriptions', label: 'Subscriptions' },
		{ id: 'notifications', label: 'Notifications' },
		{ id: 'artist-platform', label: 'Artist Platform' },
	];

	const renderTabPanel = ( id: string ) => {
		switch ( id as TabId ) {
			case 'account-details':
				return (
					<>
						<AccountTab
							settings={ settings }
							onUpdate={ setSettings }
						/>
						<DeleteAccountSection
							status={ accountDeletion }
							homeUrl={ homeUrl }
						/>
					</>
				);
			case 'security':
				return (
					<SecurityTab
						settings={ settings }
						onSettingsChange={ setSettings }
						userId={ userId }
						twoFactor={ twoFactor }
					/>
				);
			case 'subscriptions':
				return <SubscriptionsTab />;
			case 'notifications':
				return <NotificationsTab localScene={ settings.local_scene } />;
			case 'artist-platform':
				return (
					<ArtistPlatformTab
						artistAccess={ artistAccess }
						artistSiteUrl={ artistSiteUrl }
						hasArtists={ hasArtists }
						canCreateArtists={ canCreateArtists }
					/>
				);
			default:
				return null;
		}
	};

	return (
		<BlockShell>
			<BlockShellInner maxWidth="narrow">
				<BlockShellHeader
					title="Settings"
					description="Manage your account, security, subscriptions, notifications, and artist platform access."
				/>
				<ResponsiveTabs
					tabs={ tabs }
					active={ activeTab }
					onChange={ ( id ) => switchTab( id as TabId ) }
					renderPanel={ renderTabPanel }
					syncWithHash={ true }
					showDesktopTabs={ true }
				/>
			</BlockShellInner>
		</BlockShell>
	);
}

function init(): void {
	document
		.querySelectorAll< HTMLElement >( '.wp-block-extrachill-user-settings' )
		.forEach( ( container ) => {
			if ( container.dataset.initialized === '1' ) {
				return;
			}
			container.dataset.initialized = '1';
			const artistSiteUrl =
				container.dataset.artistSiteUrl ||
				'https://artist.extrachill.com';
			const hasArtists = container.dataset.hasArtists === '1';
			const canCreateArtists = container.dataset.canCreateArtists === '1';
			const userId = Number( container.dataset.userId || '0' );
			const deletionData = container.dataset.accountDeletion;
			const accountDeletion: AccountDeletionStatus =
				deletionData === 'allowed' || deletionData === 'staff'
					? deletionData
					: 'unavailable';
			const homeUrl = container.dataset.homeUrl || '/';
			const twoFactor = container.dataset.twoFactor === '1';
			const root = createRoot( container );
			root.render(
				<UserSettingsApp
					artistSiteUrl={ artistSiteUrl }
					hasArtists={ hasArtists }
					canCreateArtists={ canCreateArtists }
					userId={ userId }
					accountDeletion={ accountDeletion }
					homeUrl={ homeUrl }
					twoFactor={ twoFactor }
				/>
			);
		} );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
