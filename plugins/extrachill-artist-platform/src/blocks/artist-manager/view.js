/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
/**
 * External dependencies
 */
import React, { useEffect, useMemo, useState, useRef } from 'react';
import { render } from '@wordpress/element';
import {
	ActionRow,
	Badge,
	BlockShell,
	BlockShellInner,
	BlockShellHeader,
	FieldGroup,
	ImagePreview,
	InlineStatus,
	MediaField,
	Panel,
	PanelHeader,
	ResponsiveTabs,
} from '@extrachill/components';
/**
 * Internal dependencies
 */
import {
	getArtist,
	updateArtist,
	getRoster,
	inviteRosterMember,
	removeRosterMember,
	cancelRosterInvite,
	setRosterFinanceAccess,
	searchArtistCapableUsers,
	getSubscribers,
	exportSubscribers,
	uploadMedia,
	deleteMedia,
} from '../shared/api/client';
import ArtistSwitcher from '../shared/components/ArtistSwitcher';
import LocalSupportTab from './components/LocalSupportTab';
import ShowsTab from './components/ShowsTab';
import WhereToPlayTab from './components/WhereToPlayTab';
import ScenePicker from './components/ScenePicker';
import { downloadSubscribersCsv } from './subscribers-csv';
import { buildArtistPayload, genreLimitError, unrecognizedGenresMessage } from './artist-payload';

const isValidEmail = (email) => {
	return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
};

const useDebounce = (value, delay) => {
	const [debouncedValue, setDebouncedValue] = useState(value);

	useEffect(() => {
		const handler = setTimeout(() => {
			setDebouncedValue(value);
		}, delay);

		return () => {
			clearTimeout(handler);
		};
	}, [value, delay]);

	return debouncedValue;
};

const useConfig = () => {
	return useMemo(
		() => {
			const config = window.ecArtistManagerConfig || {};
			return {
				restUrl: config.restUrl,
				nonce: config.nonce,
				genreOptions: Array.isArray(config.genreOptions) ? config.genreOptions : [],
				userArtists: Array.isArray(config.userArtists) ? config.userArtists : [],
				selectedId: config.selectedId || 0,
				initialTab: config.initialTab || '',
				artistSiteUrl: config.artistSiteUrl || '',
				eventsSubmitUrl: config.eventsSubmitUrl || '',
				qrCodesUrl: config.qrCodesUrl || '',
				assets: config.assets || {},
			};
		},
		[]
	);
};





const InfoTab = ({ formState, setFormState, selectedId }) => {
	const handleFileUpload = async (file, contextKey) => {
		const context = contextKey === 'header' ? 'artist_header' : 'artist_profile';
		const response = await uploadMedia(context, selectedId || 0, file);
		const attachmentId = response?.attachment_id || null;

		if (contextKey === 'profile') {
			setFormState((prev) => ({
				...prev,
				profileImage: response?.url || '',
				profileImageId: attachmentId,
			}));
		}
		if (contextKey === 'header') {
			setFormState((prev) => ({
				...prev,
				headerImage: response?.url || '',
				headerImageId: attachmentId,
			}));
		}
	};

	const handleRemoveImage = async (contextKey) => {
		if (!selectedId) {
			return;
		}

		if (contextKey === 'profile' && formState.profileImageId) {
			await deleteMedia('artist_profile', selectedId);
			setFormState((prev) => ({
				...prev,
				profileImage: '',
				profileImageId: null,
			}));
		}
		if (contextKey === 'header' && formState.headerImageId) {
			await deleteMedia('artist_header', selectedId);
			setFormState((prev) => ({
				...prev,
				headerImage: '',
				headerImageId: null,
			}));
		}
	};

	return (
		<Panel>
			<MediaField
				label="Profile Picture"
				preview={formState.profileImage ? <ImagePreview src={formState.profileImage} alt="Profile" className="ec-am__image-preview" /> : null}
				empty="No profile image selected yet."
				actions={
					<>
						<input
							type="file"
							accept="image/*"
							onChange={(e) => {
								const file = e.target.files?.[0];
								if (file) {handleFileUpload(file, 'profile');}
							}}
						/>
						{formState.profileImage && (
							<button type="button" className="button-danger button-small" onClick={() => handleRemoveImage('profile')}>
								Remove
							</button>
						)}
					</>
				}
			/>

			<MediaField
				label="Header Image"
				preview={formState.headerImage ? <ImagePreview src={formState.headerImage} alt="Header" className="ec-am__image-preview ec-am__image-preview--header" /> : null}
				empty="No header image selected yet."
				actions={
					<>
						<input
							type="file"
							accept="image/*"
							onChange={(e) => {
								const file = e.target.files?.[0];
								if (file) {handleFileUpload(file, 'header');}
							}}
						/>
						{formState.headerImage && (
							<button type="button" className="button-danger button-small" onClick={() => handleRemoveImage('header')}>
								Remove
							</button>
						)}
					</>
				}
			/>

			<FieldGroup label="Artist Name" required>
				<input
					type="text"
					value={formState.name}
					onChange={(e) => setFormState((prev) => ({ ...prev, name: e.target.value }))}
					required
				/>
			</FieldGroup>

			<ScenePicker
				key={ selectedId }
				slug={ formState.localScene }
				label={ formState.localSceneLabel }
				onChange={ ( slug, label, pending ) => setFormState( ( prev ) => ( {
					...prev,
					...( pending ? {} : { localScene: slug, localSceneLabel: label } ),
					scenePending: pending,
				} ) ) }
			/>

			<FieldGroup label="Performer Type" help="Comedy acts are published as performers rather than bands. Genre only applies to music.">
				<select
					value={formState.performerKind}
					onChange={(e) => setFormState((prev) => ({ ...prev, performerKind: e.target.value }))}
				>
					<option value="music">Music</option>
					<option value="comedy">Comedy</option>
				</select>
			</FieldGroup>

			<FieldGroup label="Genre" help="Up to three genres, separated by commas.">
				<input
					type="text"
					value={formState.genres}
					onChange={(e) => setFormState((prev) => ({ ...prev, genres: e.target.value }))}
				/>
			</FieldGroup>

			<FieldGroup label="Artist Bio">
				<textarea
					value={formState.bio}
					onChange={(e) => setFormState((prev) => ({ ...prev, bio: e.target.value }))}
					rows={6}
				/>
			</FieldGroup>
		</Panel>
	);
};

const ManagersTab = ({ artistId }) => {
	const [loading, setLoading] = useState(false);
	const [roster, setRoster] = useState([]);
	const [invites, setInvites] = useState([]);
	const [canManageFinances, setCanManageFinances] = useState(false);
	const [inputValue, setInputValue] = useState('');
	// Member picked from search. Invited by user ID so the email address is
	// resolved server-side and never handled by the browser.
	const [selectedUser, setSelectedUser] = useState(null);
	const [error, setError] = useState('');
	const [searchResults, setSearchResults] = useState([]);
	const [showDropdown, setShowDropdown] = useState(false);
	const [searching, setSearching] = useState(false);
	const containerRef = useRef(null);

	const debouncedSearch = useDebounce(inputValue, 300);

	const load = async () => {
		setLoading(true);
		try {
			const data = await getRoster(artistId);
			setRoster(Array.isArray(data.members) ? data.members : []);
			setInvites(Array.isArray(data.invites) ? data.invites : []);
			setCanManageFinances(Boolean(data.can_manage_finances));
			setError('');
		} catch {
			setError('Could not load managers.');
		} finally {
			setLoading(false);
		}
	};

	useEffect(() => {
		if (artistId) {
			load();
		}
	// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [artistId]);

	// Search for artist-capable users when input changes
	useEffect(() => {
		const search = async () => {
			if (debouncedSearch.length < 2) {
				setSearchResults([]);
				setShowDropdown(false);
				return;
			}

			setSearching(true);
			try {
				const results = await searchArtistCapableUsers(debouncedSearch, artistId);
				setSearchResults(Array.isArray(results) ? results : []);
				setShowDropdown(true);
			} catch {
				setSearchResults([]);
			} finally {
				setSearching(false);
			}
		};

		// Only search if we haven't selected a user (inputValue differs from the picked label)
		if (!selectedUser || inputValue !== selectedUser.label) {
			search();
		}
	}, [debouncedSearch, artistId, inputValue, selectedUser]);

	// Close dropdown when clicking outside
	useEffect(() => {
		const handleClickOutside = (event) => {
			if (containerRef.current && !containerRef.current.contains(event.target)) {
				setShowDropdown(false);
			}
		};

		document.addEventListener('mousedown', handleClickOutside);
		return () => document.removeEventListener('mousedown', handleClickOutside);
	}, []);

	const handleInputChange = (e) => {
		const value = e.target.value;
		setInputValue(value);
		setSelectedUser(null);
		setError('');
	};

	const handleSelectUser = (user) => {
		const label = user.display_name || user.username || '';
		setInputValue(label);
		setSelectedUser({ id: user.id, label });
		setShowDropdown(false);
		setSearchResults([]);
	};

	const invite = async () => {
		const picked = selectedUser && inputValue === selectedUser.label ? selectedUser : null;
		const emailToInvite = picked ? '' : inputValue.trim();

		if (!picked && !emailToInvite) {
			return;
		}

		if (!picked && !isValidEmail(emailToInvite)) {
			setError('Please pick a user or enter a valid email address.');
			return;
		}

		setLoading(true);
		setError('');
		try {
			await inviteRosterMember(artistId, picked ? { user_id: picked.id } : emailToInvite);
			setInputValue('');
			setSelectedUser(null);
			await load();
		} catch (err) {
			setError(err?.message || 'Error sending invite.');
		} finally {
			setLoading(false);
		}
	};

	const remove = async (userId) => {
		setLoading(true);
		try {
			await removeRosterMember(artistId, userId);
			await load();
		} catch (err) {
			setError(err?.message || 'Error removing member.');
		} finally {
			setLoading(false);
		}
	};

	const setFinanceAccess = async (userId, financeAccess) => {
		setLoading(true);
		try {
			await setRosterFinanceAccess(artistId, userId, financeAccess);
			await load();
		} catch (err) {
			setError(err?.message || 'Could not change finance access.');
		} finally {
			setLoading(false);
		}
	};

	const handleCancelInvite = async (inviteId) => {
		setLoading(true);
		try {
			await cancelRosterInvite(artistId, inviteId);
			await load();
		} catch (err) {
			setError(err?.message || 'Error cancelling invite.');
		} finally {
			setLoading(false);
		}
	};

	return (
		<Panel>
			{loading && <InlineStatus tone="info">Loading managers…</InlineStatus>}
			{error && <InlineStatus tone="error">{error}</InlineStatus>}
			<ActionRow className="ec-am__inline">
				<div className="ec-am__search-container" ref={containerRef}>
					<input
						type="text"
						value={inputValue}
						onChange={handleInputChange}
						onFocus={() => searchResults.length > 0 && setShowDropdown(true)}
						placeholder="Search users or enter email"
						autoComplete="off"
					/>
					{showDropdown && searchResults.length > 0 && (
						<div className="ec-am__search-dropdown">
							{searchResults.map((user) => (
								<button
									key={user.id}
									type="button"
									className="ec-am__search-result"
									onClick={() => handleSelectUser(user)}
								>
									{user.avatar_url && (
										<img src={user.avatar_url} alt="" className="ec-am__search-avatar" />
									)}
									<div className="ec-am__search-info">
										<span className="ec-am__search-name">{user.display_name}</span>
										{user.username && (
											<span className="ec-am__search-email">@{user.username}</span>
										)}
									</div>
								</button>
							))}
						</div>
					)}
					{searching && <span className="ec-am__search-loading">Searching…</span>}
				</div>
				<button
					type="button"
					className="button-primary button-medium"
					onClick={invite}
					disabled={loading || !inputValue.trim()}
				>
					Send Invite
				</button>
			</ActionRow>
			<p className="ec-am__help">
				Managers can edit this profile and its shows. Managers with finance access can also see payouts and sales, use the Shop, and sell tickets as this artist.
				{!canManageFinances && ' Only a manager with finance access can change who has it.'}
			</p>
			<div className="ec-am__list">
				{roster.map((member) => (
					<div key={member.id} className="ec-am__list-item">
						<div>
							{member.profile_url ? (
								<a href={member.profile_url} target="_blank" rel="noopener noreferrer">
									<strong>{member.display_name}</strong>
								</a>
							) : (
								<strong>{member.display_name}</strong>
							)}
							{member.status && <Badge tone="muted">{member.status}</Badge>}
							{member.finance_access && <Badge tone="success">Finance access</Badge>}
						</div>
						<ActionRow>
							{canManageFinances && (
								<button
									type="button"
									className="button-2 button-small"
									disabled={loading}
									onClick={() => setFinanceAccess(member.id, !member.finance_access)}
								>
									{member.finance_access ? 'Remove finance access' : 'Give finance access'}
								</button>
							)}
							{(canManageFinances || !member.finance_access) && (
								<button type="button" className="button-danger button-small" onClick={() => remove(member.id)}>
									Remove
								</button>
							)}
						</ActionRow>
					</div>
				))}
				{invites.map((inv) => (
					<div key={inv.id} className="ec-am__list-item">
						<div>
							<strong>{inv.email || inv.display_name}</strong>
							<Badge tone="warning">Pending</Badge>
						</div>
						<button type="button" className="button-danger button-small" onClick={() => handleCancelInvite(inv.id)}>
							Cancel
						</button>
					</div>
				))}
				{!loading && roster.length === 0 && invites.length === 0 && <p>No managers yet.</p>}
			</div>
		</Panel>
	);
};

const SubscribersTab = ({ artistId }) => {
	const [loading, setLoading] = useState(false);
	const [subs, setSubs] = useState([]);
	const [page, setPage] = useState(1);
	const [total, setTotal] = useState(0);
	const [error, setError] = useState('');

	const load = async (nextPage = 1) => {
		setLoading(true);
		try {
			const data = await getSubscribers(artistId, nextPage, 20);
			setSubs(Array.isArray(data.subscribers) ? data.subscribers : []);
			setTotal(data.total || 0);
			setPage(nextPage);
			setError('');
		} catch {
			setError('Could not load subscribers.');
		} finally {
			setLoading(false);
		}
	};

	useEffect(() => {
		if (artistId) {
			load(1);
		}
	// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ artistId ]);

	const [notice, setNotice] = useState('');

	const exportCsv = async () => {
		setNotice('');
		try {
			const data = await exportSubscribers(artistId, false);
			if (!Array.isArray(data?.subscribers) || data.subscribers.length === 0) {
				setNotice('No new subscribers to export since your last download.');
				return;
			}
			downloadSubscribersCsv(data);
			setError('');
		} catch {
			setError('Export failed.');
		}
	};

	const totalPages = Math.max(1, Math.ceil(total / 20));

	return (
		<Panel>
			<PanelHeader
				description="Export CSV downloads new subscribers, each with a personal unsubscribe link. Include that link in every email you send so fans can leave your list in one click."
				actions={
					<button type="button" className="button-secondary button-medium" onClick={exportCsv} disabled={!subs.length}>
						Export CSV
					</button>
				}
			/>
			{loading && <InlineStatus tone="info">Loading subscribers…</InlineStatus>}
			{error && <InlineStatus tone="error">{error}</InlineStatus>}
			{notice && <InlineStatus tone="info">{notice}</InlineStatus>}
			<div className="ec-am__list">
				{subs.map((sub) => (
					<div key={sub.subscriber_id} className="ec-am__list-item">
						<div>
							<strong>{sub.subscriber_email}</strong>
							{sub.username && <Badge tone="muted">{sub.username}</Badge>}
						</div>
						<Badge tone="default">{sub.subscribed_at}</Badge>
					</div>
				))}
				{!loading && subs.length === 0 && <p>No subscribers yet.</p>}
			</div>
			<ActionRow align="between" className="ec-am__footer">
				<div />
				<div className="ec-am__pagination">
					<button type="button" className="button-tertiary button-small" onClick={() => load(Math.max(1, page - 1))} disabled={page <= 1}>
						Prev
					</button>
					<span>
						Page {page} of {totalPages}
					</span>
					<button type="button" className="button-tertiary button-small" onClick={() => load(Math.min(totalPages, page + 1))} disabled={page >= totalPages}>
						Next
					</button>
				</div>
			</ActionRow>
		</Panel>
	);
};

const getInitialFormState = (artist) => ({
	name: artist?.name || '',
	bio: artist?.bio || '',
	localScene: artist?.local_scene || '',
	localSceneLabel: artist?.local_scene_label || artist?.local_scene || '',
	scenePending: false,
	genres: Array.isArray(artist?.genre_labels) ? artist.genre_labels.join(', ') : '',
	performerKind: artist?.performer_kind === 'comedy' ? 'comedy' : 'music',
	profileImage: artist?.profile_image_url || '',
	headerImage: artist?.header_image_url || '',
	profileImageId: artist?.profile_image_id || null,
	headerImageId: artist?.header_image_id || null,
});

const App = () => {
	const config = useConfig();
	const initialSelectedId = config.userArtists.some(
		( artist ) => Number( artist.id ) === Number( config.selectedId )
	)
		? Number( config.selectedId )
		: 0;
	const tabs = [
		{ id: 'info', label: 'Info' },
		{ id: 'shows', label: 'Shows' },
		{ id: 'where-to-play', label: 'Where to play' },
		{ id: 'managers', label: 'Profile Managers' },
		{ id: 'subscribers', label: 'Subscribers' },
		{ id: 'local-support', label: 'Local Support' },
	];
	// Deep link: ?tab=<id> (validated server-side against the same list).
	const [activeTab, setActiveTab] = useState(
		tabs.some( ( tab ) => tab.id === config.initialTab ) ? config.initialTab : 'info'
	);
	const [selectedId, setSelectedId] = useState(initialSelectedId);
	const [artist, setArtist] = useState(null);
	const [loading, setLoading] = useState(false);
	const [saving, setSaving] = useState(false);
	const [saveSuccess, setSaveSuccess] = useState(false);
	const [error, setError] = useState('');
	const [genreNotice, setGenreNotice] = useState('');
	const [formState, setFormState] = useState(() => getInitialFormState(null));

	const loadArtist = async (id) => {
		setGenreNotice('');
		if (!id || id <= 0) {
			setArtist(null);
			setFormState(getInitialFormState(null));
			return;
		}
		setLoading(true);
		try {
			const data = await getArtist(id);
			setArtist(data);
			setFormState(getInitialFormState(data));
			setError('');
		} catch (err) {
			setError(err?.message || 'Could not load artist.');
		} finally {
			setLoading(false);
		}
	};

	useEffect(() => {
		if (initialSelectedId) {
			loadArtist(initialSelectedId);
		}
	}, [ initialSelectedId ]);

	const handleSave = async () => {
		setSaveSuccess(false);
		setGenreNotice('');

		if (!selectedId) {
			setError('No artist selected.');
			return;
		}

		if (!formState.name.trim()) {
			setError('Artist name is required.');
			return;
		}

		if ( formState.scenePending ) {
			setError( 'Select a Local Scene from the search results before saving.' );
			return;
		}

		const genreError = genreLimitError(formState.genres);
		if (genreError) {
			setError(genreError);
			return;
		}

		setSaving(true);
		setError('');

		try {
			const updated = await updateArtist(selectedId, buildArtistPayload(formState));
			setArtist(updated);
			setFormState(getInitialFormState(updated));
			setGenreNotice(unrecognizedGenresMessage(updated?.unrecognized_genres, config.genreOptions));
			setSaveSuccess(true);
			setTimeout(() => setSaveSuccess(false), 3000);
		} catch (err) {
			setError(err?.message || 'Save failed.');
		} finally {
			setSaving(false);
		}
	};

	const handleSelect = (id) => {
		const numId = Number(id) || 0;
		setSelectedId(numId);
		if (numId > 0) {
			loadArtist(numId);
		} else {
			setArtist(null);
			setFormState(getInitialFormState(null));
		}
	};

	const artistName = formState.name || '';
	const saveButtonLabel = saving ? 'Saving…' : 'Save';
	const renderPanel = ( id ) => {
		switch ( id ) {
			case 'info':
				return (
					<InfoTab
						formState={ formState }
						setFormState={ setFormState }
						selectedId={ selectedId }
					/>
				);
			case 'shows':
				return selectedId ? (
					<ShowsTab
						artistName={ config.userArtists.find( ( item ) => Number( item.id ) === selectedId )?.name || '' }
						submitUrl={ config.eventsSubmitUrl }
						ticketSalesUrl={ config.userArtists.find( ( item ) => Number( item.id ) === selectedId )?.ticketSalesUrl || '' }
					/>
				) : null;
			case 'where-to-play': {
				const selected = config.userArtists.find( ( item ) => Number( item.id ) === selectedId );
				// Prefill is only present for profiles the user manages.
				return selected?.whereToPlay ? (
					<WhereToPlayTab key={ selectedId } prefill={ selected.whereToPlay } />
				) : null;
			}
			case 'managers':
				return selectedId ? <ManagersTab artistId={ selectedId } /> : null;
			case 'subscribers':
				return selectedId ? <SubscribersTab artistId={ selectedId } /> : null;
			case 'local-support':
				return selectedId ? (
					<LocalSupportTab artistId={ selectedId } onSaved={ () => loadArtist( selectedId ) } />
				) : null;
			default:
				return null;
		}
	};

	return (
		<BlockShell className="ec-am">
			<BlockShellInner maxWidth="wide">
				<p><a
					href={ activeTab === 'managers' ? window.ecArtistManagerConfig.docsRosterHelpUrl : window.ecArtistManagerConfig.docsProfileHelpUrl }
					data-ec-track={ activeTab === 'managers' ? 'docs-help-managing-roster' : 'docs-help-managing-your-artist-profile' }
				>{ __( 'How does this work?', 'extrachill-artist-platform' ) }</a></p>
				<BlockShellHeader
					title={artistName || 'Manage Artist'}
					actions={
						<ActionRow align="end" className="ec-am__toolbar">
							<ArtistSwitcher
								artists={config.userArtists}
								selectedId={selectedId}
								onChange={handleSelect}
							/>
							{artist?.slug && config.artistSiteUrl && (
								<a
									href={`${config.artistSiteUrl}/${artist.slug}`}
									className="button-tertiary button-small"
								>
									View Profile
								</a>
							)}
							{config.qrCodesUrl && (
								<a
									href={config.qrCodesUrl}
									className="button-tertiary button-small"
								>
									{ __( 'Short Links', 'extrachill-artist-platform' ) }
								</a>
							)}
							<div className="ec-am__save-status" role="status">
								{error && <InlineStatus tone="error">{error}</InlineStatus>}
								{saveSuccess && <InlineStatus tone="success">Saved!</InlineStatus>}
								{genreNotice && <InlineStatus tone="warning">{genreNotice}</InlineStatus>}
							</div>
							<button
								type="button"
								className="button-primary button-small"
								onClick={handleSave}
								disabled={saving || !selectedId}
							>
								{saveButtonLabel}
							</button>
						</ActionRow>
					}
				/>

				{loading && <InlineStatus tone="info">Loading artist…</InlineStatus>}

				<ResponsiveTabs
					tabs={tabs}
					active={activeTab}
					onChange={setActiveTab}
					renderPanel={renderPanel}
					showDesktopTabs={true}
				/>
			</BlockShellInner>
		</BlockShell>
	);
};

const rootEl = document.getElementById('ec-artist-manager-root');

if (rootEl) {
	render(<App />, rootEl);
}
