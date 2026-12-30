/**
 * External dependencies
 */
import {
	ActionRow,
	FieldGroup,
	ImagePreview,
	InlineStatus,
	MediaField,
	Panel,
	PanelHeader,
} from '@extrachill/components';
/**
 * WordPress dependencies
 */
import { render, useMemo, useState } from '@wordpress/element';
/**
 * Internal dependencies
 */
import { createArtist, uploadMedia } from '../shared/api/client';
import { introductionBio } from './introduction-bio';

const useConfig = () => {
	return useMemo( () => {
		const config = window.ecArtistCreatorConfig || {};
		return {
			restUrl: config.restUrl,
			nonce: config.nonce,
			prefill: config.prefill || {},
			performerKinds: config.performerKinds,
			defaultPerformerKind: config.defaultPerformerKind,
			manageArtistUrl: config.manageArtistUrl || '/manage-artist',
			createLinkPageUrl: config.createLinkPageUrl || '/manage-link-page',
			createShopUrl: config.createShopUrl || '',
		};
	}, [] );
};

const App = () => {
	const config = useConfig();
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ createdArtist, setCreatedArtist ] = useState( null );
	const [ formState, setFormState ] = useState( {
		name: config.prefill?.artist_name || '',
		bio: config.prefill?.bio || '',
		links: config.prefill?.links || '',
		performerKind: config.defaultPerformerKind,
		profileImage: config.prefill?.avatar_thumb || '',
		profileImageId: config.prefill?.avatar_id || null,
		profileImageFile: null,
	} );

	const handleFileSelect = ( file ) => {
		if ( ! file ) {
			return;
		}

		setFormState( ( prev ) => ( {
			...prev,
			profileImage: URL.createObjectURL( file ),
			profileImageId: null,
			profileImageFile: file,
		} ) );
	};

	const handleRemoveImage = () => {
		setFormState( ( prev ) => ( {
			...prev,
			profileImage: '',
			profileImageId: null,
			profileImageFile: null,
		} ) );
	};

	const handleSubmit = async ( e ) => {
		e.preventDefault();

		if ( ! formState.name.trim() ) {
			setError( 'Artist name is required.' );
			return;
		}

		setSaving( true );
		setError( '' );

		try {
			const bio = introductionBio( formState.bio, formState.links );
			const created = await createArtist( {
				name: formState.name,
				performer_kind: formState.performerKind,
				...( bio ? { bio } : {} ),
			} );

			if ( created?.id && formState.profileImageFile ) {
				try {
					const uploadResponse = await uploadMedia(
						'artist_profile',
						created.id,
						formState.profileImageFile
					);

					setFormState( ( prev ) => ( {
						...prev,
						profileImage: uploadResponse?.url || prev.profileImage,
						profileImageId: uploadResponse?.attachment_id || null,
						profileImageFile: null,
					} ) );
				} catch {
					setError( 'Artist created, but image upload failed.' );
				}
			}

			if ( created?.id ) {
				// Route to an unambiguous landing instead of leaving the user
				// on the SPA with a re-submittable blank form (#82). The PHP
				// hard stop in render.php already prevents the blank form from
				// re-mounting on reload; this redirect closes the in-session
				// gap where a successful create left the user staring at the
				// SPA with no clear "it worked" signal. We redirect to a
				// known-good URL from the localized config (manage-link-page is
				// the natural next onboarding step) rather than guessing fields
				// on the API response. The success panel below renders as the
				// brief confirmation before navigation completes.
				setCreatedArtist( created );

				const landingUrl =
					config.createLinkPageUrl || config.manageArtistUrl;

				if ( landingUrl ) {
					window.location.assign( landingUrl );
				}
			}
		} catch ( err ) {
			setError( err?.message || 'Failed to create artist profile.' );
		} finally {
			setSaving( false );
		}
	};

	if ( createdArtist ) {
		return (
			<Panel>
				<PanelHeader
					title={ `Your artist profile "${ createdArtist.name }" has been created!` }
					description="What would you like to do next?"
				/>
				<ActionRow className="ec-artist-creator__actions">
					<a
						href={ config.manageArtistUrl }
						className="button-secondary button-small"
					>
						Manage Artist Profile
					</a>
					<a
						href={ config.createLinkPageUrl }
						className="button-primary button-small"
					>
						Create Link Page
					</a>
					{ config.createShopUrl && (
						<a
							href={ config.createShopUrl }
							className="button-secondary button-small"
						>
							Create Shop
						</a>
					) }
				</ActionRow>

				{ error && (
					<InlineStatus tone="error">Error: { error }</InlineStatus>
				) }
			</Panel>
		);
	}

	return (
		<Panel className="ec-artist-creator-form">
			<PanelHeader
				title="Create Artist Profile"
				description="Set up your artist profile to start building your presence on Extra Chill."
			/>

			<form onSubmit={ handleSubmit }>
				<FieldGroup
					label="Artist Name"
					htmlFor="ec-artist-name"
					required
				>
					<input
						type="text"
						id="ec-artist-name"
						value={ formState.name }
						onChange={ ( e ) =>
							setFormState( ( prev ) => ( {
								...prev,
								name: e.target.value,
							} ) )
						}
						placeholder="Enter your artist or band name"
						required
					/>
				</FieldGroup>

				{ typeof config.prefill.bio === 'string' && (
					<>
						<FieldGroup label="Artist Bio" htmlFor="ec-artist-bio">
							<textarea
								id="ec-artist-bio"
								rows={ 6 }
								value={ formState.bio }
								onChange={ ( e ) =>
									setFormState( ( prev ) => ( {
										...prev,
										bio: e.target.value,
									} ) )
								}
							/>
						</FieldGroup>
						<FieldGroup
							label="Links"
							htmlFor="ec-artist-links"
							help="Enter one full web address per line. These links will appear in your artist bio."
						>
							<textarea
								id="ec-artist-links"
								rows={ 3 }
								value={ formState.links }
								onChange={ ( e ) =>
									setFormState( ( prev ) => ( {
										...prev,
										links: e.target.value,
									} ) )
								}
							/>
						</FieldGroup>
					</>
				) }

				<FieldGroup
					label="Performer Type"
					htmlFor="ec-artist-performer-kind"
					help="Comedy acts are published as performers rather than bands. Genre only applies to music."
				>
					<select
						id="ec-artist-performer-kind"
						value={ formState.performerKind }
						onChange={ ( e ) =>
							setFormState( ( prev ) => ( {
								...prev,
								performerKind: e.target.value,
							} ) )
						}
					>
						{ Object.entries( config.performerKinds ).map(
							( [ kind, label ] ) => (
								<option key={ kind } value={ kind }>
									{ label }
								</option>
							)
						) }
					</select>
				</FieldGroup>

				<MediaField
					label="Profile Picture"
					htmlFor="ec-artist-profile-image"
					preview={
						formState.profileImage ? (
							<ImagePreview
								src={ formState.profileImage }
								alt="Profile preview"
								className="ec-artist-creator-image-preview"
							/>
						) : null
					}
					empty="No profile image selected yet."
					actions={
						<>
							<input
								id="ec-artist-profile-image"
								type="file"
								accept="image/*"
								onChange={ ( e ) =>
									handleFileSelect( e.target.files?.[ 0 ] )
								}
							/>
							{ formState.profileImage ? (
								<button
									type="button"
									className="button-danger button-small"
									onClick={ handleRemoveImage }
								>
									Remove
								</button>
							) : null }
						</>
					}
				/>

				{ error && <InlineStatus tone="error">{ error }</InlineStatus> }

				<ActionRow className="ec-artist-creator-actions">
					<button
						type="submit"
						className="button-primary button-medium"
						disabled={ saving }
					>
						{ saving ? 'Creating...' : 'Create Artist Profile' }
					</button>
				</ActionRow>
			</form>
		</Panel>
	);
};

const rootEl = document.getElementById( 'ec-artist-creator-root' );

if ( rootEl ) {
	render( <App />, rootEl );
}
