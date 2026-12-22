<?php
/**
 * Events boots its own features when Data Machine Events, Action Scheduler and
 * Extra Chill Users are absent.
 *
 * Managed WordPress always loads those plugins, so this needs its own process.
 *
 * @package ExtraChillEvents\Tests
 */

ob_start();
require __DIR__ . '/fixtures/bootstrap-matrix.php';
$ec_boot = json_decode( (string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR );

$ec_expected = array(
	'optional_dependency_seen' => false,
	'optional_scheduler_seen'  => false,
	'optional_users_seen'      => false,
	'optional_loader_present'  => true,
	'event_source_registered'  => true,
	'booking_registered'       => false,
	'public_registered'        => true,
	'ingestion_hooked'         => true,
	'provider_failures'        => array(),
);
foreach ( $ec_expected as $ec_key => $ec_value ) {
	if ( $ec_value !== $ec_boot[ $ec_key ] ) {
		throw new RuntimeException( "Boot without optional plugins: unexpected {$ec_key}." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI smoke.
	}
}

echo "PASS: Events boots without its optional plugins.\n";
