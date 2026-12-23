<?php
/**
 * Artist coverage ability input.
 *
 * @package ExtraChillEvents\Tests
 */

declare( strict_types=1 );

final class ArtistCoverageAbilitiesTest extends WP_UnitTestCase {

	public function test_get_coverage_accepts_no_input_and_unknown_fields(): void {
		$ability = wp_get_ability( 'extrachill/get-artist-coverage' );
		$this->assertInstanceOf( WP_Ability::class, $ability );
		$this->assertSame( array(), $ability->normalize_input( null ) );
		$this->assertTrue( $ability->validate_input( array() ) );
		$this->assertTrue( $ability->validate_input( array( 'unexpected' => 1 ) ) );
	}
}
