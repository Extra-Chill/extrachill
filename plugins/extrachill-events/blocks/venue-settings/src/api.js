/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

const METHODS = {
	'extrachill/get-venue-profile': 'GET',
	'extrachill/get-venue-booking-config': 'GET',
	'extrachill/list-venue-memberships': 'GET',
	'extrachill/list-venue-invitations': 'GET',
	'extrachill/list-venue-claims': 'GET',
	'extrachill/get-venue-booking-activity': 'GET',
	'extrachill/list-booking-holds': 'GET',
	'extrachill/list-booking-communications': 'GET',
	'extrachill/events-calendar': 'GET',
	'extrachill/get-promoter-link-page': 'GET',
	'extrachill/get-venue-link-page': 'GET',
	'extrachill/list-seller-ticket-sales': 'GET',
	'extrachill/list-venue-door-shows': 'GET',
	'extrachill/review-venue-claim': 'DELETE',
	'extrachill/cancel-venue-invitation': 'DELETE',
	'extrachill/cancel-venue-claim': 'DELETE',
};

export const runAbility = ( name, input = {} ) => {
	const method = METHODS[ name ] || 'POST';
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
