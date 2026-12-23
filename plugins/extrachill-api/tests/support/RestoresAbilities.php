<?php
/**
 * Puts the abilities registry back after each test.
 *
 * WordPress restores hooks and the database between tests, but not this registry. The suite runs the
 * real sibling plugins, so a test that swaps one of their abilities must not leave it missing.
 *
 * @package ExtraChill\API\Tests
 */

/** Using the trait is enough: PHPUnit runs both hooks around set_up() and tear_down(). */
trait ExtraChill_API_Restores_Abilities {

	/** @var array<string, WP_Ability> Registered abilities before the test. */
	private $original_abilities = array();

	/** @before */
	public function remember_abilities(): void {
		$this->original_abilities = wp_get_abilities();
	}

	/** @after */
	public function restore_abilities(): void {
		$property = new ReflectionProperty( WP_Abilities_Registry::class, 'registered_abilities' );
		$property->setValue( WP_Abilities_Registry::get_instance(), $this->original_abilities );
	}

	/** Take a sibling's ability away until the test ends, as on a site that does not run its owner. */
	private function remove_ability( string $name ): void {
		if ( wp_has_ability( $name ) ) {
			wp_unregister_ability( $name );
		}
	}
}
