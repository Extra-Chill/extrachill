<?php
/**
 * My Shows quick-add search analytics (search demand gaps).
 *
 * @package ExtraChill\Users
 */

use DataMachineEvents\Core\EventDatesTable;

require_once dirname( __DIR__ ) . '/support/fixtures.php';

// Canonical name lives in extrachill-analytics; mirror it for older checkouts.
if ( ! defined( 'EC_ANALYTICS_EVENT_MY_SHOWS_SEARCH' ) ) {
	define( 'EC_ANALYTICS_EVENT_MY_SHOWS_SEARCH', 'my_shows_search' );
}

/**
 * The search-events-for-marking ability logs non-empty queries with term, result_count and period.
 */
class Test_My_Shows_Search_Analytics extends WP_UnitTestCase {

	private int $events_blog_id;

	private int $user_id;

	/**
	 * Owner analytics registration moved aside for the fixture.
	 *
	 * @var WP_Ability|null
	 */
	private ?WP_Ability $displaced_analytics = null;

	protected function setUp(): void {
		parent::setUp();
		$this->events_blog_id = self::factory()->blog->create();
		$this->user_id        = self::factory()->user->create();

		add_filter( 'extrachill_users_events_blog_id', array( $this, 'filter_events_blog_id' ) );
		if ( ! post_type_exists( 'data_machine_events' ) ) {
			register_post_type( 'data_machine_events', array( 'public' => true ) );
		}

		switch_to_blog( $this->events_blog_id );
		try {
			EventDatesTable::create_table();
		} finally {
			restore_current_blog();
		}

		wp_set_current_user( $this->user_id );

		$GLOBALS['ec_my_shows_search_events'] = array();
		$this->displaced_analytics            = ec_users_tests_swap_ability(
			'extrachill/track-analytics-event',
			array(
				'label'               => 'Test analytics',
				'description'         => 'Captures My Shows search events.',
				'category'            => 'extrachill-users',
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => array( 'type' => 'integer' ),
				'permission_callback' => '__return_true',
				'execute_callback'    => static function ( $input ) {
					$GLOBALS['ec_my_shows_search_events'][] = $input;
					return count( $GLOBALS['ec_my_shows_search_events'] );
				},
			)
		);
	}

	protected function tearDown(): void {
		remove_filter( 'extrachill_users_events_blog_id', array( $this, 'filter_events_blog_id' ) );
		ec_users_tests_restore_ability( 'extrachill/track-analytics-event', $this->displaced_analytics );
		unset( $GLOBALS['ec_my_shows_search_events'] );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function filter_events_blog_id(): int {
		return $this->events_blog_id;
	}

	/**
	 * Run the quick-add search ability.
	 *
	 * @param array $input Ability input.
	 * @return array Result.
	 */
	private function search( array $input ): array {
		$result = wp_get_ability( 'extrachill/search-events-for-marking' )->execute( $input );
		$this->assertIsArray( $result );
		return $result;
	}

	public function test_logs_term_result_count_and_period(): void {
		$found = $this->search(
			array(
				'query'  => '  Quokka  Summer ',
				'period' => 'upcoming',
			)
		);
		$this->search(
			array(
				'query'  => 'las cruces',
				'period' => 'past',
			)
		);

		$events = $GLOBALS['ec_my_shows_search_events'];
		$this->assertCount( 2, $events );
		$this->assertSame( EC_ANALYTICS_EVENT_MY_SHOWS_SEARCH, $events[0]['event_type'] );
		$this->assertSame(
			array(
				'search_term'  => 'Quokka Summer',
				'result_count' => $found['total'],
				'period'       => 'upcoming',
			),
			$events[0]['event_data']
		);
		$this->assertSame(
			array(
				'search_term'  => 'las cruces',
				'result_count' => 0,
				'period'       => 'past',
			),
			$events[1]['event_data']
		);
	}

	public function test_helper_records_non_zero_result_count_and_caps_term(): void {
		$this->assertSame( 1, ec_users_record_marking_search( str_repeat( 'a', 150 ), 4, 'all' ) );

		$data = $GLOBALS['ec_my_shows_search_events'][0]['event_data'];
		$this->assertSame( 4, $data['result_count'] );
		$this->assertSame( 'all', $data['period'] );
		$this->assertSame( 100, strlen( $data['search_term'] ) );
	}

	public function test_empty_queries_and_later_pages_are_not_logged(): void {
		$this->search( array( 'query' => '' ) );
		$this->search( array( 'query' => '   ' ) );
		$this->search(
			array(
				'query'  => 'quokka',
				'period' => 'all',
				'page'   => 2,
			)
		);

		$this->assertSame( array(), $GLOBALS['ec_my_shows_search_events'] );
	}
}
