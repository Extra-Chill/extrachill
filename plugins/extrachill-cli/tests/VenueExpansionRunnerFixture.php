<?php
/**
 * Stand-in for ExtraChillEvents' VenueExpansionRunner, loaded mid-test by
 * VenueQualifyTimeoutCommandTest to prove the qualify default follows the
 * runner constant when extrachill-events is active.
 */

namespace ExtraChillEvents\Core;

class VenueExpansionRunner {
	public const DEFAULT_PER_VENUE_TIMEOUT_SECONDS = 45;
}
