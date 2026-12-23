<?php
/**
 * Block-markup noise words are dropped from FULLTEXT queries, and short words use a scoped REGEXP.
 *
 * @package ExtraChill\Search
 */

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	return;
}

require_once __DIR__ . '/support/SearchNetworkTestCase.php';

class MarkupNoiseWordsTest extends SearchNetworkTestCase {

	/** Matches "ai" and "a.i." as whole words, escaped for a SQL literal. */
	private const AI_PATTERN_SQL = '(?i)\\\\b(ai|a[.]i)\\\\b';

	/** Fill the events site with event posts that all share the event-details block. */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		parent::wpSetUpBeforeClass( $factory );

		switch_to_blog( self::$events );
		for ( $i = 0; $i < 50; $i++ ) {
			$factory->post->create(
				array(
					'post_type'    => 'data_machine_events',
					'post_content' => '<!-- wp:data-machine-events/event-details {"startDate":"2026-11-' . ( 10 + $i % 20 ) . '","venue":"Venue ' . $i . '","performerType":"PerformingGroup"} -->'
						. '<p>Band number ' . $i . ' plays Rage Against the Machine covers.</p>'
						. '<!-- /wp:data-machine-events/event-details -->',
				)
			);
		}
		restore_current_blog();
	}

	public function test_tokenizer_follows_innodb() {
		$this->assertSame( array( 'tang' ), extrachill_fulltext_tokenize( 'Wu-Tang' ), 'Hyphens split; tokens under three letters are dropped.' );
		$this->assertSame( array( 'data_machine_events' ), extrachill_fulltext_tokenize( 'data_machine_events' ), 'Underscores join.' );
	}

	public function test_too_few_samples_yield_no_noise_words() {
		$this->assertSame( array(), extrachill_compute_markup_noise_words( array( '<!-- wp:paragraph -->' ) ) );
	}

	public function test_noise_words_come_from_block_markup_in_one_bounded_cached_query() {
		switch_to_blog( self::$events );

		$noise = extrachill_get_markup_noise_words();

		foreach ( array( 'data', 'machine', 'events', 'event', 'details', 'startdate', 'venue', 'performertype', 'performinggroup' ) as $word ) {
			$this->assertContains( $word, $noise, 'Markup word.' );
		}
		foreach ( array( 'rage', 'against', 'band', 'covers', 'plays' ) as $word ) {
			$this->assertNotContains( $word, $noise, 'Body text.' );
		}

		$samples = preg_grep( "/LIKE '<!-- wp:/", $this->queries );
		$this->assertCount( 1, $samples );
		$this->assertStringContainsString( 'LIMIT 50', reset( $samples ) );

		$this->queries = array();
		$this->assertSame( $noise, extrachill_get_markup_noise_words() );
		$this->assertSame( array(), $this->queries, 'Noise words are cached.' );
	}

	public function test_noise_words_are_stripped_from_search_words() {
		switch_to_blog( self::$events );
		$noise = extrachill_get_markup_noise_words();

		$this->assertSame( array( 'Wu-Tang', 'Rage', 'Against', 'the' ), extrachill_strip_search_noise_words( array( 'Wu-Tang', 'Rage', 'Against', 'the', 'Machine' ), $noise ) );
		$this->assertSame( array( 'Head' ), extrachill_strip_search_noise_words( array( 'Machine', 'Head' ), $noise ) );
		$this->assertSame( array(), extrachill_strip_search_noise_words( array( 'Data', 'Machine' ), $noise ) );
		$this->assertSame( array( 'x', 'y' ), extrachill_strip_search_noise_words( array( 'x', 'y' ), array() ) );
	}

	public function test_boolean_clause_omits_noise_words() {
		switch_to_blog( self::$events );

		$clause = extrachill_build_fulltext_clause( 'Rage Against the Machine' );
		$this->assertStringContainsString( "AGAINST('+rage +against +the' IN BOOLEAN MODE)", $clause );
		$this->assertStringNotContainsString( 'REGEXP', $clause, 'Indexed words never scan.' );
		$this->assertSame( '1=0', extrachill_build_fulltext_clause( 'Data Machine' ), 'An all-noise query matches nothing instead of the whole table.' );
		$this->assertFalse( extrachill_build_fulltext_clause( '   ' ) );
	}

	/** Short tokens are required, not indexed (extrachill#1874). */
	public function test_short_tokens_are_normalized_and_split_from_indexed_tokens() {
		$this->assertSame( 'ai', extrachill_normalize_search_term( 'A.I.' ) );
		$this->assertSame( 'dj', extrachill_normalize_search_term( 'D.J.' ) );
		$this->assertSame( array( 'indexed' => array( 'music' ), 'short' => array( 'ai' ) ), extrachill_split_search_tokens( 'ai music' ) );
		$this->assertSame( array( 'indexed' => array(), 'short' => array( 'dj' ) ), extrachill_split_search_tokens( 'DJ' ) );
		$this->assertSame( array( 'indexed' => array(), 'short' => array() ), extrachill_split_search_tokens( 'x' ), 'One character is not searchable.' );
	}

	public function test_short_words_never_scan_the_events_site() {
		switch_to_blog( self::$events );

		$this->assertSame( '1=0', extrachill_build_fulltext_clause( 'ai music' ) );
		$this->assertSame( '1=0', extrachill_build_fulltext_clause( 'EP' ) );
	}

	public function test_community_short_words_scan_only_topics_and_replies() {
		switch_to_blog( self::$community );
		$table = self::posts_table( self::$community );

		$clause = extrachill_build_fulltext_clause( 'A.I.' );

		$this->assertStringContainsString( "post_type IN ('topic', 'reply')", $clause );
		$this->assertStringNotContainsString( 'MATCH(', $clause, 'Short-only queries need no index.' );
		$this->assertStringContainsString( "post_title REGEXP '" . self::AI_PATTERN_SQL . "' OR {$table}.post_content REGEXP '" . self::AI_PATTERN_SQL . "'", $clause );
	}

	public function test_main_site_mixed_query_requires_indexed_and_short_words() {
		$this->assertTrue( is_main_site() );
		$table = self::posts_table( get_main_site_id() );

		$clause = extrachill_build_fulltext_clause( 'ai music' );

		$this->assertStringContainsString( "AGAINST('+music' IN BOOLEAN MODE) AND {$table}.post_type IN ('post') AND (", $clause );
		$this->assertStringContainsString( self::AI_PATTERN_SQL, $clause );
		$this->assertSame( '1=0', extrachill_build_fulltext_clause( 'x' ), 'One character cannot fall back to a scan.' );
	}

	public function test_whole_word_title_hits_outrank_content_hits() {
		$title_hit = array(
			'post_title'   => 'A.I. in Music',
			'post_content' => '',
			'post_date'    => '2020-01-01',
		);
		$body_hit  = array(
			'post_title'   => 'Said it before',
			'post_content' => 'AI AI AI AI',
			'post_date'    => gmdate( 'Y-m-d' ),
		);
		$no_title  = array_merge( $body_hit, array( 'post_title' => 'No title hit' ) );

		$this->assertGreaterThan( extrachill_calculate_search_score( $body_hit, 'ai' ), extrachill_calculate_search_score( $title_hit, 'ai' ) );
		// Recency decays by the second, so allow for the clock moving between the calls.
		$this->assertEqualsWithDelta( extrachill_calculate_search_score( $no_title, 'ai' ), extrachill_calculate_search_score( $body_hit, 'ai' ), 0.01, 'A substring is not a title hit.' );
	}
}
