<?php
/**
 * Plugin Name: Extra Chill Analytics
 * Description: Network-wide analytics tracking and reporting for the Extra Chill Platform.
 * Version: 0.70.8
 * Requires PHP: 8.4
 * Author: Chris Huber
 * Network: true
 * Text Domain: extrachill-analytics
 *
 * @package ExtraChill\Analytics
 * @since 0.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EXTRACHILL_ANALYTICS_VERSION', '0.70.8' );
define( 'EXTRACHILL_ANALYTICS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'EXTRACHILL_ANALYTICS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Database table management.
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/database/events-db.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/database/php-error-log-db.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/database/mediavine-revenue-db.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/database/revenue-ledger.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/database/class-extrachill-analytics-revenue-store.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/database/link-page-schema.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/database/link-page-analytics-db.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/database/network-schema.php';

register_activation_hook( __FILE__, 'extrachill_analytics_activate' );

// Core functionality (network-wide).
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/event-types.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/events.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/event-retention.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/report-result-cache.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/network-density.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/date-range.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/security-classifier.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/datacenter-ranges.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/visitor-classifier.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/search-source-classifier.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/referrer-host-classifier.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/campaign-attribution.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/route-classifier.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/content-format-classifier.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/outbound-classifier.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/mediavine-csv-import.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/revenue-content-attribution.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/isbot-backfill.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/turnstile-rejection.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/source-url-backfill.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/view-counts.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/link-page-analytics.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/link-page-analytics-mount.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/assets.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/experiment-integration.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/experiment-reporting.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/write-integrity.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/outcome-trust.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/deleted-account-outcomes.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/gtm.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/reports-permission.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-analytics-summary.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-analytics-meta.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-404-summary.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-404-top-urls.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-404-patterns.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/drill-404-category.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/list-404-events.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/purge-404-events.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/cleanup-link-page-tables.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-404-top-ips.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-attack-summary.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-search-gaps.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/track-page-view.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/track-cta-click.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/track-calendar-query.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/calendar-query-report.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-search-demand-gaps.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/track-network-click.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/track-content-link-click.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/track-form-submit.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/track-event-submission-step.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/track-attendance-login-prompted.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-cta-funnel.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-link-page-analytics.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-event-stats.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/event-stats.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-bridge-ctr.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-outbound-clicks.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/human-events-sql.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/retention-cohorts.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/signup-suspect.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/signup-cohort-data.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/signup-cohort-milestones.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/signup-next-steps.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/signup-cohorts.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-signup-cohorts.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-retention-stats.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-signup-attribution.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-display-preferences.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-surface-growth.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-demand-drill.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-conversion-map.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-conversion-sources.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-route-transitions.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-geo-bridge-experiment.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-experiment-summary.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-crosslink-targets.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-crosslink-clicks.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/revenue-ad-policy.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-surface-stickiness.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-activation-funnel.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/account-event-scope.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/account-journey.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-account-journey.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/account-event-privacy.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/community-activity.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-content-revenue.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-content-revenue-pages.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-content-revenue-diagnostics.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/ingest-revenue.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/migrate-revenue-ledger.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-bot-filter-impact.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-delivery-coverage.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/email-delivery.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-php-error-summary.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/rest-5xx-counter.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-rest-5xx-summary.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/http-5xx-counter.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/get-http-5xx-summary.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/abilities/check-fatal-alarm.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/404-categorizer.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/404-tracking.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/email-tracking.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/php-error-log.php';
require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/core/php-fatal-alarm.php';

// Admin functionality.
if ( is_admin() ) {
	require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/admin/network-menu.php';
	require_once EXTRACHILL_ANALYTICS_PLUGIN_DIR . 'inc/admin/network-tracking-settings.php';
}
// CI probe.
