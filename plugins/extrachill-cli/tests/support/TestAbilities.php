<?php
/**
 * Abilities a test registers, replaces or takes away, put back when it ends.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Support;

/** Stands in for abilities whose owner plugin the sandbox does not run. */
trait TestAbilities {

	/** @var array<string,\WP_Ability|null> Abilities changed by this test, or null when there was none. */
	private array $changed_abilities = array();

	/**
	 * Register an ability, in place of an installed one, until the test ends.
	 *
	 * @param string   $name     Ability name.
	 * @param array    $schema   Input schema the owner registers.
	 * @param callable $callback Runs with the validated input.
	 */
	private function register_ability( string $name, array $schema, callable $callback ): void {
		global $wp_current_filter;
		$this->remove_ability( $name );
		$categories          = wp_get_ability_categories();
		$wp_current_filter[] = 'wp_abilities_api_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Registration is only allowed during this action.
		$ability             = wp_register_ability(
			$name,
			array(
				'label'               => $name,
				'description'         => 'Answers for its owner plugin in a test.',
				'category'            => (string) array_key_first( $categories ),
				'input_schema'        => $schema,
				'execute_callback'    => $callback,
				'permission_callback' => '__return_true',
			)
		);
		array_pop( $wp_current_filter );
		$this->assertInstanceOf( \WP_Ability::class, $ability );
	}

	/** Take an ability away until the test ends, as if its plugin were absent. */
	private function remove_ability( string $name ): void {
		$original = wp_has_ability( $name ) ? wp_unregister_ability( $name ) : null;
		if ( ! array_key_exists( $name, $this->changed_abilities ) ) {
			$this->changed_abilities[ $name ] = $original;
		}
	}

	/** @after */
	public function restore_changed_abilities(): void {
		$registry  = \WP_Abilities_Registry::get_instance();
		$property  = new \ReflectionProperty( \WP_Abilities_Registry::class, 'registered_abilities' );
		$abilities = $property->getValue( $registry );
		foreach ( $this->changed_abilities as $name => $original ) {
			unset( $abilities[ $name ] );
			if ( $original ) {
				$abilities[ $name ] = $original;
			}
		}
		$property->setValue( $registry, $abilities );
		$this->changed_abilities = array();
	}
}
