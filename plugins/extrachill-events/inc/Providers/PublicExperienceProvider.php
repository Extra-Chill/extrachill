<?php
/**
 * Public event and calendar experience registration.
 *
 * @package ExtraChillEvents\Providers
 */

namespace ExtraChillEvents\Providers;

defined( 'ABSPATH' ) || exit;

/** Loads the established public Events feature modules once. */
final class PublicExperienceProvider {

	/**
	 * Whether public modules have loaded.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/** Register public UI, routing, discovery, and concert tracking features. */
	public static function register(): void {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;

		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/events-by-term-taxonomy-context.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/cache-groups.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/page-cache.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/nav.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/submit-ctas.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/seller-shop-link.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-claim-cta.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-where-to-play-link.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-manage-link.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-links.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/submit-landing.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/priority-venue-ordering.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/priority-event-ordering.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/location-meta.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/archive-map.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/location-map.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/venue-map.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-map.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/location-seo.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-seo.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/venue-seo.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/account-market.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/local-scene-digest.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/artist-show-signal.php';
		extrachill_events_init_local_scene_digest();
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/near-me-city-grid.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/near-me.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/discovery-pages.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/router-pages.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/where-to-play-crawl-guard.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/search-suggestions.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/home-search.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/docs-links.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/not-found-links.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/location-normalizer.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/calendar-stats.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/admin/priority-venues.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/admin/priority-events.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/admin/priority-promoters.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/admin/event-perks.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/single-event/breadcrumbs.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/single-event/related-events.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/single-event/network-bridge.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/single-event/recurring-hub-link.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/single-event/share-button.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/single-event/artist-claim.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/single-event/scene-digest-offer.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/single-event/comments.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/local-scene-digest-guest.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/class-extrachill-events-held-flyer.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/event-submission-email.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/venue-show-updates.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/calendar-empty-fallback.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/home/actions.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/concert-tracking-integration.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/event-management-authority.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/rsvp-pass-service.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/rsvp-guest-service.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-sort.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-bulk-add.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-door.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-parties.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/eventbrite-attendee-import.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-requests.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/owner-guest-list.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/rsvp-pass-qr.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-management.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/door-list-export.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/owner-guest-list-management.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/rsvp-verify-page.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-page.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/guest-list-invite-page.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/ad-free-pages.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/rsvp-pass-integration.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/ticket-checkout.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/calendar-ticket-offers.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/my-shows.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/my-shows-scope-token.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/my-shows-calendar-filter.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/my-shows-map-filter.php';
		require_once EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/bootstrap.php';
	}
}
