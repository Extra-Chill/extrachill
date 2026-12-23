/**
 * Link expiration values.
 *
 * `expires_at` is stored as an instant. The date-and-time field works in the
 * browser's own time zone, so values are converted on the way in and out.
 */

const pad = ( value, length = 2 ) => String( value ).padStart( length, '0' );

/**
 * Convert a stored instant to a `datetime-local` value in the browser's zone.
 *
 * @param {string} value Stored `expires_at`.
 * @return {string} Local date and time to the minute, or empty when unusable.
 */
export const expirationToInput = ( value ) => {
	const date = new Date( value || '' );
	if ( Number.isNaN( date.getTime() ) ) {
		return '';
	}
	const day = [
		pad( date.getFullYear(), 4 ),
		pad( date.getMonth() + 1 ),
		pad( date.getDate() ),
	].join( '-' );
	return `${ day }T${ pad( date.getHours() ) }:${ pad( date.getMinutes() ) }`;
};

/**
 * Convert a `datetime-local` value in the browser's zone to a UTC instant.
 *
 * @param {string} value Field value, such as `2026-12-24T20:00`.
 * @return {string} ISO 8601 instant, or empty when the field is empty.
 */
export const expirationFromInput = ( value ) => {
	const date = new Date( value || '' );
	return Number.isNaN( date.getTime() ) ? '' : date.toISOString();
};

/**
 * Name the browser's time zone for display.
 *
 * @return {string} Zone name, such as `America/New York`.
 */
export const browserTimeZone = () =>
	(
		new Intl.DateTimeFormat().resolvedOptions().timeZone || 'local time'
	).replaceAll( '_', ' ' );
