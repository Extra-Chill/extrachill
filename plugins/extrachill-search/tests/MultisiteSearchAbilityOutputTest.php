<?php
/**
 * Output schema and content opt-in for the multisite-search ability.
 *
 * @package ExtraChill\Search
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

class MultisiteSearchAbilityOutputTest extends WP_UnitTestCase {

	public function test_registered_schema_accepts_both_output_shapes_and_defaults_to_no_content() {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API unavailable in this environment.' );
		}

		$ability = wp_get_ability( 'extrachill/multisite-search' );
		$this->assertInstanceOf( WP_Ability::class, $ability );

		$content_option = $ability->get_input_schema()['properties']['include_content'];
		$this->assertSame( 'boolean', $content_option['type'] );
		$this->assertFalse( $content_option['default'] );

		$schema = $ability->get_output_schema();
		$result = array(
			'ID'            => 1,
			'post_title'    => 'Grateful Dead',
			'post_excerpt'  => 'A short excerpt.',
			'_search_score' => 123.5,
			'thumbnail'     => array(
				'thumbnail_id'     => 2,
				'thumbnail_url'    => 'https://example.org/image.jpg',
				'thumbnail_srcset' => false,
				'thumbnail_sizes'  => false,
			),
		);
		$page   = array(
			'results'        => array( $result ),
			'total'          => 1,
			'corrected_from' => null,
			'corrected_to'   => null,
		);

		$this->assertTrue( rest_validate_value_from_schema( array(), $schema, 'output' ) );
		$this->assertTrue( rest_validate_value_from_schema( array( $result ), $schema, 'output' ) );
		$this->assertTrue( rest_validate_value_from_schema( $page, $schema, 'output' ) );

		$missing_total = $page;
		unset( $missing_total['total'] );
		$this->assertWPError( rest_validate_value_from_schema( $missing_total, $schema, 'output' ) );

		$page['results'][0]['ID'] = 'not a post ID';
		$this->assertWPError( rest_validate_value_from_schema( $page, $schema, 'output' ) );
	}

	public function test_list_output_omits_content_unless_requested() {
		$result  = array(
			'post_title'   => 'Grateful Dead',
			'post_content' => 'Full post content.',
			'post_excerpt' => 'A short excerpt.',
		);
		$results = array( $result );
		unset( $result['post_content'] );

		$this->assertSame( array( $result ), extrachill_multisite_search_ability_results( $results ) );
		$this->assertSame( $results, extrachill_multisite_search_ability_results( $results, true ) );
	}

	public function test_paginated_output_omits_content_unless_requested() {
		$payload = array(
			'results'        => array(
				array(
					'post_title'   => 'Grateful Dead',
					'post_content' => 'Full post content.',
					'post_excerpt' => 'A short excerpt.',
				),
			),
			'total'          => 1,
			'corrected_from' => 'gratefull dead',
			'corrected_to'   => 'grateful dead',
		);
		$expected = $payload;
		unset( $expected['results'][0]['post_content'] );

		$this->assertSame( $expected, extrachill_multisite_search_ability_output( $payload ) );
		$this->assertSame( $payload, extrachill_multisite_search_ability_output( $payload, true ) );
	}
}
