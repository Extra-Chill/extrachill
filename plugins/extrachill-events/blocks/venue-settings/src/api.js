/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

const abilityMethodsByContext = new WeakMap();

function getAbilityMethods() {
	// Booking bundles this helper separately. Read the shared server-rendered
	// context rather than relying on module state initialized by Events' view.
	const root = document.querySelector(
		'.ec-venue-settings__root[data-context-id]'
	);
	const context = root && document.getElementById( root.dataset.contextId );
	if ( ! context ) {
		return {};
	}
	if ( ! abilityMethodsByContext.has( context ) ) {
		try {
			const { abilityMethods } = JSON.parse( context.textContent );
			abilityMethodsByContext.set( context, abilityMethods || {} );
		} catch {
			abilityMethodsByContext.set( context, {} );
		}
	}
	return abilityMethodsByContext.get( context );
}

export const runAbility = ( name, input = {} ) => {
	const method = getAbilityMethods()[ name ] || 'POST';
	const path = `/wp-abilities/v1/abilities/${ name }/run`;

	if ( method !== 'POST' ) {
		return apiFetch( {
			path: addQueryArgs( path, { input } ),
			method,
		} );
	}

	return apiFetch( {
		path,
		method,
		data: { input },
	} );
};

export const uploadVenueLogo = async ( venueId, file ) => {
	const body = new FormData();
	body.append( 'context', 'venue_logo' );
	body.append( 'target_id', venueId );
	body.append( 'file', file );
	const result = await apiFetch( {
		path: '/extrachill/v1/media',
		method: 'POST',
		body,
	} );
	if (
		! Number.isInteger( result?.attachment_id ) ||
		result.attachment_id <= 0
	) {
		throw new Error( 'The upload did not return a valid logo attachment.' );
	}
	return result.attachment_id;
};

export const errorDetails = ( error ) => ( {
	code: error?.code || 'venue_settings_request_failed',
	message: error?.message || 'The request could not be completed.',
	status: error?.data?.status || 0,
	conflict: error?.data?.conflict || null,
} );
