<?php
/**
 * Optional object inputs need a schema-level default, so Core can turn an
 * omitted input into a valid one before validating it (#360).
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

/**
 * @group abilities
 */
final class OptionalAbilityInputTest extends WP_UnitTestCase {

	public function test_abilities_without_required_input_accept_no_input(): void {
		$checked = array();
		foreach ( wp_get_abilities() as $name => $ability ) {
			$schema = $ability->get_input_schema();
			if ( ! str_starts_with( $name, 'extrachill/' ) || 'object' !== ( $schema['type'] ?? null ) || ! empty( $schema['required'] ) ) {
				continue;
			}

			$this->assertArrayHasKey( 'default', $schema, $name );
			$this->assertSame( array(), $schema['default'], $name );
			$input = $ability->normalize_input( null );
			$this->assertSame( array(), $input, $name );
			$this->assertTrue( $ability->validate_input( $input ), $name );
			$checked[] = $name;
		}

		// The abilities #360 affected must stay covered.
		foreach ( array( 'get-ad-policy', 'get-network-stats', 'mail-site-id', 'network-media-list', 'regenerate-og-card' ) as $slug ) {
			$this->assertContains( 'extrachill/' . $slug, $checked );
		}
	}

	/** Core indexes `properties` as an array, so an object there is a fatal error once a caller sends a field. */
	public function test_mail_site_id_accepts_an_unknown_field(): void {
		$ability = wp_get_ability( 'extrachill/mail-site-id' );
		$this->assertIsArray( $ability->get_input_schema()['properties'] );
		$this->assertTrue( $ability->validate_input( array( 'unexpected' => 1 ) ) );
	}
}
