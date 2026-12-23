<?php
/**
 * Regression coverage for optional object input defaults (issue #79).
 *
 * @package ExtraChill\SEO\Tests
 */

namespace ExtraChill\SEO\Tests\Managed\Abilities;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class OptionalInputSchemaTest extends SeoTestCase {

	public function test_every_optional_object_input_has_an_empty_array_default(): void {
		$abilities = array_filter( wp_get_abilities(), static fn( $ability ) => 'extrachill-seo' === $ability->get_category() );
		$this->assertNotEmpty( $abilities );

		$optional = array();
		foreach ( $abilities as $ability ) {
			$name   = $ability->get_name();
			$schema = $ability->get_input_schema();
			if ( 'object' !== ( $schema['type'] ?? null ) || ! empty( $schema['required'] ) ) {
				continue;
			}

			$optional[] = $name;
			// Core normalizes omitted/null input only when the schema has a default.
			$this->assertArrayHasKey( 'default', $schema, $name );
			$this->assertSame( array(), $schema['default'], $name );
			$this->assertSame( array(), $ability->normalize_input( null ), $name );
		}

		$this->assertCount( 9, $optional );
		$this->assertSame( array( 'url' ), wp_get_ability( 'extrachill/analyze-url' )->get_input_schema()['required'] );
		$this->assertSame( array( 'from_url', 'to_url' ), wp_get_ability( 'extrachill-seo/add-redirect' )->get_input_schema()['required'] );
		$this->assertSame( array( 'id' ), wp_get_ability( 'extrachill-seo/delete-redirect' )->get_input_schema()['required'] );
	}
}
