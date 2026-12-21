/**
 * WordPress dependencies
 */
import { useRef } from '@wordpress/element';

/**
 * External dependencies
 */
import {
	ActionRow,
	FieldGroup,
	Panel,
	PanelHeader,
} from '@extrachill/components';

/**
 * Internal dependencies
 */
import { Status } from './status';
import { hasProfileChanges } from './state';

const PROFILE_FIELDS = [
	[ 'name', 'Venue name', true ],
	[ 'description', 'Description' ],
	[ 'address', 'Street address' ],
	[ 'city', 'City' ],
	[ 'state', 'State / region' ],
	[ 'zip', 'Postal code' ],
	[ 'country', 'Country' ],
	[ 'phone', 'Phone' ],
	[ 'website', 'Website' ],
	[ 'instagram', 'Instagram' ],
	[ 'capacity', 'Capacity' ],
];

// Optional fields render only when the canonical profile document carries
// them, so edits are never offered for a field the owner does not expose.
const OPTIONAL_PROFILE_FIELDS = [ 'instagram' ];

export const visibleProfileFields = ( profile ) =>
	PROFILE_FIELDS.filter(
		( [ key ] ) =>
			! OPTIONAL_PROFILE_FIELDS.includes( key ) ||
			Object.prototype.hasOwnProperty.call( profile || {}, key )
	);

const profileInputType = ( key ) => {
	if ( key === 'website' ) {
		return 'url';
	}
	if ( key === 'phone' ) {
		return 'tel';
	}
	return 'text';
};

export function ProfileTab( {
	profile,
	baseline,
	setProfile,
	onSave,
	onLogoChange,
	saving,
	status,
	idPrefix = '',
	docsUrl,
} ) {
	const logoInput = useRef( null );
	const dirty = hasProfileChanges( profile, baseline );
	const hasLogo = profile.logo_attachment_id > 0;
	return (
		<Panel>
			<PanelHeader
				title="Public venue profile"
				description="These fields update the canonical Events venue profile."
			/>
			{ docsUrl && (
				<p>
					<a
						href={ docsUrl }
						data-ec-track="docs-help-managing-a-venue"
					>
						How does this work?
					</a>
				</p>
			) }
			<h3>Venue logo</h3>
			<div className="ec-venue-settings__logo">
				{ profile.logo?.url ? (
					<img
						className="ec-venue-settings__logo-preview"
						src={ profile.logo.url }
						alt={ profile.logo.alt || 'Current venue logo' }
					/>
				) : (
					<span>
						{ hasLogo
							? 'Logo preview unavailable.'
							: 'No logo set.' }
					</span>
				) }
				<div className="ec-venue-settings__logo-actions">
					<input
						ref={ logoInput }
						type="file"
						accept="image/jpeg,image/png,image/gif,image/webp"
						aria-label="Venue logo file"
						hidden
						disabled={ saving }
						onChange={ ( event ) => {
							const file = event.target.files[ 0 ];
							event.target.value = '';
							if ( file ) {
								onLogoChange( file );
							}
						} }
					/>
					<button
						type="button"
						className="button-2 button-small"
						disabled={ saving }
						onClick={ () => logoInput.current.click() }
					>
						{ hasLogo ? 'Replace logo' : 'Upload logo' }
					</button>
					{ hasLogo && (
						<button
							type="button"
							className="button-danger button-small"
							disabled={ saving }
							onClick={ () => onLogoChange( null ) }
						>
							Remove logo
						</button>
					) }
				</div>
			</div>
			{ status?.forLogo && <Status state={ status } /> }
			{ visibleProfileFields( profile ).map(
				( [ key, label, required ] ) => (
					<FieldGroup
						key={ key }
						label={ label }
						htmlFor={ `${ idPrefix }venue-profile-${ key }` }
						required={ required }
					>
						{ key === 'description' ? (
							<textarea
								id={ `${ idPrefix }venue-profile-${ key }` }
								rows="5"
								disabled={ saving }
								value={ profile[ key ] }
								onChange={ ( event ) =>
									setProfile( {
										...profile,
										[ key ]: event.target.value,
									} )
								}
							/>
						) : (
							<input
								id={ `${ idPrefix }venue-profile-${ key }` }
								type={ profileInputType( key ) }
								disabled={ saving }
								value={ profile[ key ] }
								required={ required }
								onChange={ ( event ) =>
									setProfile( {
										...profile,
										[ key ]: event.target.value,
									} )
								}
							/>
						) }
					</FieldGroup>
				)
			) }
			{ ! status?.forLogo && <Status state={ status } /> }
			<ActionRow>
				<button
					type="button"
					className="button-primary"
					disabled={ ! dirty || saving || ! profile.name.trim() }
					onClick={ onSave }
				>
					{ saving ? 'Saving...' : 'Save profile' }
				</button>
				{ dirty && (
					<span className="ec-venue-settings__dirty">
						Unsaved profile changes
					</span>
				) }
			</ActionRow>
		</Panel>
	);
}
