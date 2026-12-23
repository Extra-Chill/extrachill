<?php
/**
 * An Events artist's stored Instagram profile, readable through the contract.
 *
 * Loaded lazily by contract.php and run on the Events blog. The handle is the
 * `instagram` term meta owned by data-machine-events (InstagramHandle), which
 * is not loaded on other blogs, so the same username rules are applied here.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/ArtistUrlSubmissionsTable.php';

/**
 * The username in an Instagram handle or profile URL.
 *
 * @param string $value Handle, @handle or profile URL.
 * @return string Lowercase username, or '' when the value is not one.
 */
function extrachill_events_instagram_username( string $value ): string {
	$value = (string) preg_replace( '~^(?:https?://)?(?:www\.)?instagram\.com/~', '', strtolower( trim( $value ) ) );
	$value = (string) preg_replace( '~[/?#].*$~s', '', $value );
	$value = ltrim( $value, '@' );
	return preg_match( '/^[a-z0-9._]{1,30}$/D', $value ) ? $value : '';
}

/**
 * The stored profile URL, unless it came from the excluded user.
 *
 * @param int $term_id         Artist term ID on the current site.
 * @param int $exclude_user_id User whose own submissions do not count, or 0.
 */
function extrachill_events_read_artist_instagram_url( int $term_id, int $exclude_user_id ): string {
	$handle = extrachill_events_instagram_username( (string) get_term_meta( $term_id, 'instagram', true ) );
	if ( '' === $handle ) {
		return '';
	}
	if ( $exclude_user_id > 0 ) {
		$urls = \ExtraChillEvents\Core\ArtistUrlSubmissionsTable::approved_urls_by_user( $exclude_user_id );
		// The source cannot be ruled out when the submissions cannot be read.
		if ( null === $urls || in_array( $handle, array_map( 'extrachill_events_instagram_username', $urls ), true ) ) {
			return '';
		}
	}
	return 'https://www.instagram.com/' . rawurlencode( $handle ) . '/';
}
