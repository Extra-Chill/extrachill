<?php
/**
 * `wp extrachill analytics conversion` over real recorded journeys (extrachill#2961).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Analytics\ConversionCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';

final class ConversionCommandTest extends CommandTestCase {
	use AnalyticsEvents;

	private const ABILITY = 'extrachill/get-conversion-map';
	private const TITLE   = 'Mama Say Mama Sa Mama Coosa: The Story Behind an Iconic Michael Jackson Lyric';

	private int $article_id;

	private string $article_url;

	/** When every reader opened the article: old enough for a 14-day observation. */
	private int $entered_at;

	public function set_up(): void {
		parent::set_up();
		$this->become_administrator();
		$this->set_permalink_structure( '/%postname%/' );
		$this->article_id  = self::factory()->post->create( array( 'post_title' => self::TITLE ) );
		$this->article_url = get_permalink( $this->article_id );
		$this->entered_at  = time() - 20 * DAY_IN_SECONDS;
	}

	private function run_command( array $assoc_args ): void {
		$this->run_cli( static fn() => ( new ConversionCommand() )( array(), $assoc_args ) );
	}

	/** Stored columns of an event some seconds after the readers entered. */
	private function on_day( int $seconds, array $row = array() ): array {
		return $row + array( 'created_at' => gmdate( 'Y-m-d H:i:s', $this->entered_at + $seconds ) );
	}

	/**
	 * Start sessions on the article, one per reader.
	 *
	 * @param int $count          Readers.
	 * @param int $events_after   Seconds until they open the Events site; 0 for never.
	 * @return string[] Visitor IDs.
	 */
	private function record_readers( int $count, int $events_after = 0 ): array {
		$visitors = array();
		for ( $reader = 0; $reader < $count; $reader++ ) {
			$visitor    = wp_generate_uuid4();
			$visitors[] = $visitor;
			$this->record_event( 'pageview', array( 'post_id' => $this->article_id ), $this->article_url, $this->on_day( 0, array( 'visitor_id' => $visitor ) ) );
			if ( $events_after ) {
				$this->record_event(
					'pageview',
					array(),
					'',
					$this->on_day(
						$events_after,
						array(
							'visitor_id' => $visitor,
							'blog_id'    => (int) ec_get_blog_id( 'events' ),
						)
					)
				);
			}
		}
		return $visitors;
	}

	/** Twenty newsletter signups and five registrations, with every kind of coverage gap. */
	private function record_outcomes(): void {
		$readers = $this->record_readers( 9 );
		foreach ( $readers as $index => $visitor ) {
			// Three sign up while reading, four on a later day, one signed up the day before; the last registers.
			if ( $index < 8 ) {
				$after = $index < 3 ? 120 : ( $index < 7 ? 3 * DAY_IN_SECONDS : -DAY_IN_SECONDS );
				$this->record_event( 'newsletter_signup', array( 'context' => 'footer' ), $this->article_url, $this->on_day( $after, array( 'visitor_id' => $visitor ) ) );
			}
		}
		for ( $stranger = 0; $stranger < 3; $stranger++ ) {
			$this->record_event( 'newsletter_signup', array( 'context' => 'footer' ), home_url( '/not-an-article/' ), $this->on_day( 0, array( 'visitor_id' => wp_generate_uuid4() ) ) );
		}
		$users = self::factory()->user->create_many( 10 );
		foreach ( array_slice( $users, 0, 5 ) as $user_id ) {
			$this->record_event( 'newsletter_signup', array( 'context' => 'footer' ), $this->article_url, $this->on_day( 0, array( 'user_id' => $user_id ) ) );
		}
		$this->record_event( 'newsletter_signup', array( 'context' => 'footer' ), $this->article_url, $this->on_day( 60, array( 'user_id' => $users[0] ) ) );
		$this->record_event( 'newsletter_signup', array( 'context' => 'footer' ), '', $this->on_day( 0 ) );
		$this->record_event( 'newsletter_signup', array( 'is_bot' => true ), '', $this->on_day( 0 ) );
		$this->record_event( 'newsletter_signup', array( 'context' => 'registration' ), '', $this->on_day( 0, array( 'user_id' => $users[5] ) ) );

		foreach ( array_slice( $users, 5 ) as $index => $user_id ) {
			$visitor = 0 === $index ? array( 'visitor_id' => $readers[8] ) : array();
			$this->record_event( 'user_registration', array( 'user_id' => $user_id ), '', $this->on_day( 120, $visitor + array( 'user_id' => $user_id ) ) );
		}
	}

	public function test_json_maps_the_options_and_preserves_the_complete_typed_result(): void {
		$this->record_outcomes();
		$future = array(
			'count' => 7,
			'rate'  => 0.5,
		);
		$this->extend_ability_result( self::ABILITY, array( 'future_metric' => $future ) );

		$this->run_command(
			array(
				'by'                      => 'article',
				'format'                  => 'json',
				'return-observation-days' => '14',
			)
		);

		$this->assertSame(
			array(
				array(
					'days'                    => 28,
					'session_gap_mins'        => 30,
					'top_articles'            => 25,
					'min_entry_sessions'      => 1,
					'return_observation_days' => 14,
				),
			),
			$this->ability_inputs( self::ABILITY )
		);
		$printed = $this->printed_result( self::ABILITY );
		$this->assertSame( 13, $printed['outcomes']['overall']['newsletter_signup']['direct_source']['count'] );
		$this->assertSame( 20, $printed['outcomes']['coverage']['newsletter_signup']['stored_events'] );
		$this->assertSame( $future, $printed['future_metric'] );
	}

	public function test_csv_preserves_every_field_of_the_result(): void {
		$this->record_outcomes();
		$future = array(
			'count' => 7,
			'rate'  => 0.5,
		);
		$this->extend_ability_result( self::ABILITY, array( 'future_metric' => $future ) );

		$this->run_command(
			array(
				'by'     => 'article',
				'format' => 'csv',
			)
		);

		$row = $this->printed_csv_row( self::ABILITY );
		$this->assertSame( gmdate( 'Y-m-d', time() - 28 * DAY_IN_SECONDS ) . ' to ' . gmdate( 'Y-m-d' ), $row['period'] );
		$this->assertSame( 13, json_decode( $row['outcomes'], true )['overall']['newsletter_signup']['direct_source']['count'] );
		$this->assertSame( $future, json_decode( $row['future_metric'], true ) );
		$this->assertSame( 7, $this->ability_inputs( self::ABILITY )[0]['return_observation_days'] );
	}

	public function test_table_shows_trust_coverage_and_both_attribution_lenses(): void {
		$this->record_outcomes();

		$this->run_command( array( 'by' => 'article' ) );

		list( $trust, $direct, $journey ) = $this->cli->tables();
		$this->assertSame(
			array(
				'outcome'        => 'newsletter signup',
				'stored'         => '20',
				'bot_excluded'   => '1',
				'auto_excluded'  => '1',
				'trusted'        => '16',
				'authenticated'  => '5',
				'visitor'        => '11',
				'unclassified'   => '1',
				'trust_coverage' => 'partial',
				'deduplicated'   => '17',
				'duplicates'     => '1',
			),
			$trust[0]
		);
		$this->assertSame(
			array(
				'outcome'           => 'newsletter signup',
				'count'             => '13',
				'coverage'          => 'partial',
				'with_source'       => '16',
				'attributed'        => '13',
				'missing_source'    => '1',
				'unresolved_source' => '3',
			),
			$direct[0]
		);
		$this->assertSame( 'user registration', $direct[1]['outcome'] );
		$this->assertSame( 'n/a', $direct[1]['count'], 'A count nobody instrumented is not zero.' );
		$this->assertSame(
			array(
				'outcome'          => 'newsletter signup',
				'same_session'     => '3',
				'later_session'    => '4',
				'coverage'         => 'partial',
				'with_identity'    => '11',
				'attributed'       => '7',
				'missing_identity' => '6',
				'no_entry_journey' => '3',
				'before_entry'     => '1',
			),
			$journey[0]
		);

		$output = implode( "\n", $this->cli->output );
		$this->assertStringContainsString( 'Direct-source lens', $output );
		$this->assertStringContainsString( 'Visitor-journey lens', $output );
		$this->assertStringContainsString( 'do not add them as unique people', $output );
	}

	public function test_table_ranks_articles_with_human_formatting_and_states_the_observation_period(): void {
		$this->record_readers( 740 );
		$this->record_readers( 170, 60 );
		$this->record_readers( 90, 2 * DAY_IN_SECONDS );

		$this->run_command(
			array(
				'by'                      => 'article',
				'return-observation-days' => '14',
			)
		);

		$tables = $this->cli->tables();
		$this->assertSame(
			array(
				array(
					'title'          => 'Mama Say Mama Sa Mama Coosa: The Story Behind an Iconic…',
					'entry_sessions' => '1,000',
					'same_any'       => '17.0%',
					'return_any'     => '9.0%',
					'returned'       => '9.0%',
					'reached_any'    => '26.0%',
				),
			),
			end( $tables )
		);
		$this->assertStringContainsString( 'Return observation: 14 completed days.', implode( "\n", $this->cli->output ) );
	}
}
