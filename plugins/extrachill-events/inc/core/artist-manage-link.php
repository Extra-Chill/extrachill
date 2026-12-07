<?php
/**
 * "Manage your profile" link for an artist's managers on the Events artist
 * archive (extrachill#2336).
 *
 * Artist pages are page-cached for logged-out visitors, and nothing here
 * reads the visitor on the server. The decision is made client-side:
 *
 * 1. For an artist term bound to a profile, the server renders the same
 *    hidden link for every visitor, pointing at the artist manager with that
 *    profile selected. It depends only on the term, so cached pages are
 *    correct for everyone.
 * 2. assets/js/artist-manage-link.js runs only for logged-in browsers
 *    (`body.logged-in`). It fetches a REST nonce at runtime, asks
 *    /extrachill/v1/artists/{id}/permissions (the existing
 *    `extrachill/artist-get-permissions` ability, artist-site affinity)
 *    whether the viewer manages the profile, and if so reveals the link and
 *    hides the public "Where should you play next?" link. Everyone else
 *    keeps the public link.
 *
 * No nonce or visitor data is ever in the cached markup. Only extrachill
 * theme design-system classes are used. See ArtistWhereToPlayLinkTest and
 * ArtistManageLinkCrossSiteTest.
 *
 * extrachill-artist-platform is active only on the artist site, so nothing
 * here calls it directly: the bound profile is read across sites through
 * extrachill_events_artist_claim_term_state() and the manager URL is built
 * by extrachill_events_artist_manager_url() (artist-manager-url.php).
 *
 * The permissions URL stays on the Events REST base on purpose: the browser
 * calls it same-origin with the Events cookie and a nonce minted on Events.
 * extrachill-api registers the route network-wide and its route-affinity
 * middleware maps `/extrachill/v1/artists/` to the artist site, so the
 * request is forwarded there with the current user ID (signed loopback).
 * An artist-site REST URL would be cross-origin and reject the Events nonce.
 *
 * @package ExtraChillEvents
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/artist-manager-url.php';

/**
 * The artist profile bound to an Events artist term, or 0.
 *
 * @param WP_Term $term Events artist term.
 */
function extrachill_events_artist_bound_profile_id( WP_Term $term ): int {
	if ( 'artist' !== $term->taxonomy ) {
		return 0;
	}
	return extrachill_events_artist_bound_profile_id_for_term( (int) $term->term_id );
}

/**
 * The hidden owner link. Identical for every visitor.
 *
 * @param WP_Term $term Events artist term.
 * @return string '' when the term is not bound to a profile.
 */
function extrachill_events_artist_manage_link_markup( WP_Term $term ): string {
	$profile_id = extrachill_events_artist_bound_profile_id( $term );
	if ( $profile_id < 1 ) {
		return '';
	}
	$url = extrachill_events_artist_manager_url( $profile_id );
	if ( '' === $url ) {
		return '';
	}
	return '<p hidden data-artist-manage'
		. ' data-permissions-url="' . esc_url( rest_url( 'extrachill/v1/artists/' . $profile_id . '/permissions' ) ) . '"'
		. ' data-nonce-url="' . esc_url( admin_url( 'admin-ajax.php?action=rest-nonce' ) ) . '">'
		. '<a class="button-2 button-small" href="' . esc_url( $url ) . '">'
		. esc_html__( 'Manage your profile', 'extrachill-events' )
		. '</a></p>';
}

/** Enqueue the owner-link script (identical for every visitor). */
function extrachill_events_enqueue_artist_manage_link_script(): void {
	$asset = 'assets/js/artist-manage-link.js';
	if ( ! defined( 'EXTRACHILL_EVENTS_PLUGIN_URL' ) || ! file_exists( EXTRACHILL_EVENTS_PLUGIN_DIR . $asset ) ) {
		return;
	}
	wp_enqueue_script( 'extrachill-events-artist-manage-link', EXTRACHILL_EVENTS_PLUGIN_URL . $asset, array(), (string) filemtime( EXTRACHILL_EVENTS_PLUGIN_DIR . $asset ), true );
}

/**
 * Render the hidden owner link in the artist archive header, before the
 * public where-to-play link.
 *
 * @hook extrachill_events_artist_archive_actions
 * @param mixed $term Events artist term.
 */
function extrachill_events_render_artist_manage_link( $term ): void {
	if ( ! $term instanceof WP_Term ) {
		return;
	}
	$markup = extrachill_events_artist_manage_link_markup( $term );
	if ( '' === $markup ) {
		return;
	}
	extrachill_events_enqueue_artist_manage_link_script();
	echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped while built.
}
add_action( 'extrachill_events_artist_archive_actions', 'extrachill_events_render_artist_manage_link', 15 );
