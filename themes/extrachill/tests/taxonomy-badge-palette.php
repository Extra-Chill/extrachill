<?php
/**
 * Check stable taxonomy badge palette slots.
 *
 * @package ExtraChill
 */

require_once dirname( __DIR__ ) . '/inc/core/templates/taxonomy-badges.php';

$cases = array(
	array( 'location', 'london', 'badge-palette-5' ),
	array( 'venue', 'london', 'badge-palette-13' ),
	array( 'location', 's%c3%a3o-paulo', 'badge-palette-1' ),
	array( 'location', 'oklahoma-city', 'badge-palette-9' ),
	array( 'festival', 'bonnaroo', 'badge-palette-12' ),
	array( 'artist', 'steel-petals', 'badge-palette-8' ),
	array( 'venue', '', '' ),
);

foreach ( $cases as list( $case_taxonomy, $case_slug, $case_expected ) ) {
	$actual = extrachill_taxonomy_badge_palette_class( $case_taxonomy, $case_slug );
	if ( $actual !== $case_expected ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI test failure message, not HTML output.
		throw new RuntimeException( "Unexpected palette class for {$case_taxonomy}:{$case_slug}" );
	}
}

echo "ok - stable taxonomy badge palette slots\n";
