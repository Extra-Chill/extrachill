<?php
/**
 * Zero-result query correction (extrachill#2300).
 *
 * Retrieval and suggestions are injected, so these cover the correction
 * rules without a multisite network: corrected payload fields, no
 * correction when the query as typed finds results, "Search instead for",
 * and the analytics event data.
 *
 * @package ExtraChill\Search
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

class SearchCorrectionTest extends WP_UnitTestCase {

	/**
	 * Terms searched, in order.
	 *
	 * @var string[]
	 */
	private $searched = array();

	/**
	 * Fake retrieval: results only for the given terms.
	 *
	 * @param array<string, int> $totals Results per term.
	 * @return callable
	 */
	private function search( array $totals ) {
		$this->searched = array();

		return function ( $term ) use ( $totals ) {
			$this->searched[] = $term;
			$total            = $totals[ $term ] ?? 0;

			return array(
				'results' => $total > 0 ? array_fill( 0, $total, array( 'post_title' => $term ) ) : array(),
				'total'   => $total,
			);
		};
	}

	/**
	 * Fake suggestions: the matcher's ranking over production-shaped rows.
	 *
	 * @return callable
	 */
	private function suggest() {
		$rows = require __DIR__ . '/fixtures/term-suggestion-rows.php';

		return static fn( $term ) => \ExtraChill\Search\TermMatcher::score( $term, $rows, 6 );
	}

	public function test_hedhi_zero_results_corrects_to_hed_hi_studio() {
		$payload = extrachill_search_with_correction( 'hedhi', $this->search( array( 'Hed Hi Studio' => 17 ) ), $this->suggest() );

		$this->assertSame( 'hedhi', $payload['corrected_from'] );
		$this->assertSame( 'Hed Hi Studio', $payload['corrected_to'] );
		$this->assertSame( 17, $payload['total'] );
		$this->assertSame( 0, $payload['original_total'] );
		$this->assertCount( 17, $payload['results'] );
		$this->assertSame( 1495, $payload['fallback']['term_id'] );
		$this->assertSame( array( 'hedhi', 'Hed Hi Studio' ), $this->searched );
	}

	public function test_headhi_zero_results_corrects_to_hed_hi_studio() {
		$payload = extrachill_search_with_correction( 'headhi', $this->search( array( 'Hed Hi Studio' => 17 ) ), $this->suggest() );

		$this->assertSame( 'Hed Hi Studio', $payload['corrected_to'] );
		$this->assertContains( 'HEADHIGH', wp_list_pluck( $payload['did_you_mean'], 'name' ) );
	}

	public function test_no_correction_when_exact_results_exist() {
		$payload = extrachill_search_with_correction( 'hedhi', $this->search( array( 'hedhi' => 2, 'Hed Hi Studio' => 17 ) ), $this->suggest() );

		$this->assertNull( $payload['corrected_from'] );
		$this->assertNull( $payload['corrected_to'] );
		$this->assertNull( $payload['fallback'] );
		$this->assertSame( 2, $payload['total'] );
		$this->assertSame( array( 'Hed Hi Studio' ), wp_list_pluck( $payload['did_you_mean'], 'name' ) );
		$this->assertSame( array( 'hedhi' ), $this->searched );
	}

	public function test_exact_search_request_skips_correction() {
		$payload = extrachill_search_with_correction( 'hedhi', $this->search( array( 'Hed Hi Studio' => 17 ) ), $this->suggest(), false );

		$this->assertNull( $payload['corrected_to'] );
		$this->assertSame( 0, $payload['total'] );
		$this->assertSame( 'Hed Hi Studio', $payload['did_you_mean'][0]['name'], 'The correction is still offered by name.' );
		$this->assertSame( array( 'hedhi' ), $this->searched );
	}

	public function test_correction_without_results_is_offered_as_suggestion() {
		$payload = extrachill_search_with_correction( 'hedhi', $this->search( array() ), $this->suggest() );

		$this->assertNull( $payload['corrected_to'] );
		$this->assertNull( $payload['fallback'] );
		$this->assertSame( 'Hed Hi Studio', $payload['did_you_mean'][0]['name'] );
	}

	public function test_normalized_name_corrects_zero_results() {
		$payload = extrachill_search_with_correction( 'head high', $this->search( array( 'HEADHIGH' => 1 ) ), $this->suggest() );

		$this->assertSame( 'HEADHIGH', $payload['corrected_to'] );
	}

	public function test_exact_entity_never_corrects() {
		$payload = extrachill_search_with_correction( 'Lotus', $this->search( array( 'The Lotus' => 3 ) ), $this->suggest() );

		$this->assertNull( $payload['corrected_to'] );
		$this->assertSame( 'Lotus', $payload['entity']['name'] );
	}

	public function test_ability_output_carries_correction_fields() {
		$output = extrachill_multisite_search_ability_output(
			array(
				'results'        => array( array( 'ID' => 1 ) ),
				'total'          => 1,
				'corrected_from' => 'hedhi',
				'corrected_to'   => 'Hed Hi Studio',
				'entity'         => null,
			)
		);

		$this->assertSame( array( 'results', 'total', 'corrected_from', 'corrected_to' ), array_keys( $output ) );
		$this->assertSame( 'hedhi', $output['corrected_from'] );
		$this->assertSame( 'Hed Hi Studio', $output['corrected_to'] );
	}

	public function test_analytics_event_keeps_original_term_and_flags_correction() {
		$data = extrachill_search_analytics_event_data(
			'hedhi',
			0,
			array(
				'corrected'    => true,
				'corrected_to' => 'Hed Hi Studio',
				'total'        => 17,
			)
		);

		$this->assertSame( 'hedhi', $data['search_term'] );
		$this->assertSame( 0, $data['result_count'] );
		$this->assertTrue( $data['corrected'] );
		$this->assertSame( 'Hed Hi Studio', $data['corrected_to'] );
		$this->assertSame( 17, $data['corrected_result_count'] );

		$plain = extrachill_search_analytics_event_data( 'phish', 12, array( 'corrected' => false ) );
		$this->assertSame(
			array(
				'search_term'  => 'phish',
				'result_count' => 12,
			),
			$plain
		);
	}
}
