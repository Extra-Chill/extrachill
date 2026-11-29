<?php
/**
 * Integration tests for conversion acquisition.
 *
 * @package ExtraChill\Analytics
 */

require_once __DIR__ . '/class-extrachill-analytics-test-case.php';

/** Exercise the report against stored analytics rows. */
final class ConversionSourcesTest extends Extrachill_Analytics_TestCase {
	/**
	 * Insert at a fixed UTC instant, independently of the live tracking request.
	 *
	 * @param string $type Event type.
	 * @param string|null $visitor Visitor ID, or null for anonymous attempts.
	 * @param string $created UTC timestamp.
	 * @param array $data Event payload.
	 * @param string $url Stored source URL.
	 * @param int $blog_id Event site.
	 */
	private function record( $type, $visitor, $created, array $data, $url = '', $blog_id = 7 ): void {
		global $wpdb;
		$this->assertSame(
			1,
			$wpdb->insert(
				extrachill_analytics_events_table(),
				array(
					'event_type' => $type,
					'visitor_id' => $visitor,
					'created_at' => $created,
					'event_data' => wp_json_encode( $data ),
					'source_url' => $url,
					'blog_id'    => $blog_id,
				)
			),
			$wpdb->last_error
		);
	}

	/** Source precedence, stable first touch, form, bot, window and site filtering. */
	public function test_ranks_first_touches_for_distinct_form_submitters(): void {
		$campaign = wp_generate_uuid4();
		$referral = wp_generate_uuid4();
		$direct   = wp_generate_uuid4();
		$no_touch = wp_generate_uuid4();
		$bot      = wp_generate_uuid4();
		$other    = wp_generate_uuid4();
		$pageview = EC_ANALYTICS_EVENT_PAGEVIEW;
		$submit   = EC_ANALYTICS_EVENT_FORM_SUBMIT;
		$form     = array(
			'form'   => 'events_submission_form',
			'is_bot' => false,
		);
		$early    = '2025-02-01 11:00:00';
		$convert  = '2025-02-03 12:00:00';

		// Cross-site and pre-window. The earlier bot and same-second later ID must not win.
		$this->record( $pageview, $campaign, '2025-01-30 12:00:00', array(
			'is_bot'     => true,
			'utm_source' => 'bot',
		), '/bot/' );
		$this->record( $pageview, $campaign, $early, array(
			'utm_source'    => 'campaign',
			'referrer_host' => 'google.com',
		), 'https://extrachill.com/submit/?tracking=example', 1 );
		$this->record( $pageview, $campaign, $early, array( 'utm_source' => 'later' ), '/later/' );
		$this->record( $pageview, $referral, $early, array(
			'utm_source'    => '',
			'referrer_host' => 'WWW.ChatGPT.COM',
			'is_bot'        => false,
		), '/submit/' );
		$this->record( $pageview, $direct, $convert, array( 'is_bot' => false ), '/direct/' );
		$this->record( $pageview, $no_touch, '2025-02-03 12:01:00', array( 'utm_source' => 'after' ), '/after/' );
		$this->record( $pageview, $bot, $early, array( 'utm_source' => 'human_touch' ), '/submit/' );

		for ( $attempt = 0; $attempt < 7; ++$attempt ) {
			$this->record( $submit, $campaign, $convert, $form );
		}
		$this->record( $submit, $referral, $convert, array( 'form' => 'events_submission_form' ) );
		$this->record( $submit, $direct, $convert, $form );
		$this->record( $submit, $no_touch, $convert, $form );
		$this->record( $submit, null, $convert, $form );
		$this->record( $submit, $bot, $convert, array(
			'form'   => 'events_submission_form',
			'is_bot' => true,
		) );
		$this->record( $submit, $other, $convert, array( 'form' => 'newsletter_signup' ) );
		$this->record( $submit, $other, $convert, $form, '', 1 );
		$this->record( $submit, $other, '2025-02-04 00:00:00', $form );

		$report = extrachill_analytics_ability_get_conversion_sources(
			array(
				'conversion' => $submit,
				'form'       => 'events_submission_form',
				'start_date' => '2025-02-03',
				'end_date'   => '2025-02-03',
				'blog_id'    => 7,
			)
		);

		$this->assertNotWPError( $report );
		$this->assertSame(
			array(
				'attempts'                     => 11,
				'attempts_without_identity'    => 1,
				'distinct_visitors'            => 4,
				'visitors_without_first_touch' => 1,
			),
			$report['totals']
		);
		$this->assertSame(
			array(
				array(
					'source'            => 'direct',
					'distinct_visitors' => 2,
					'landing_paths'     => array(
						array(
							'path'              => '/direct/',
							'distinct_visitors' => 1,
						),
					),
				),
				array(
					'source'            => 'campaign',
					'distinct_visitors' => 1,
					'landing_paths'     => array(
						array(
							'path'              => '/submit/',
							'distinct_visitors' => 1,
						),
					),
				),
				array(
					'source'            => 'chatgpt.com',
					'distinct_visitors' => 1,
					'landing_paths'     => array(
						array(
							'path'              => '/submit/',
							'distinct_visitors' => 1,
						),
					),
				),
			),
			$report['sources']
		);
	}

	/** A non-form conversion uses the same attribution and landing path limit. */
	public function test_reports_registration_and_limits_paths_per_source(): void {
		foreach ( array( '/a/', '/b/', '/b/' ) as $path ) {
			$visitor = wp_generate_uuid4();
			$this->record( EC_ANALYTICS_EVENT_PAGEVIEW, $visitor, '2025-02-01 11:00:00', array( 'referrer_host' => 'google.com' ), $path );
			$this->record( EC_ANALYTICS_EVENT_USER_REGISTRATION, $visitor, '2025-02-03 12:00:00', array() );
		}

		$report = extrachill_analytics_ability_get_conversion_sources(
			array(
				'conversion' => EC_ANALYTICS_EVENT_USER_REGISTRATION,
				'start_date' => '2025-02-03',
				'end_date'   => '2025-02-03',
				'top_paths'  => 1,
			)
		);
		$this->assertNotWPError( $report );
		$this->assertSame( 3, $report['totals']['distinct_visitors'] );
		$this->assertSame( 'google.com', $report['sources'][0]['source'] );
		$this->assertSame( array(
			array(
				'path'              => '/b/',
				'distinct_visitors' => 2,
			),
		), $report['sources'][0]['landing_paths'] );
	}
}
