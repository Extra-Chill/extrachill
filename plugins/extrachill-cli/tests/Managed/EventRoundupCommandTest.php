<?php
/**
 * `wp extrachill events roundup` selecting real events for its slides (#1426).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Events\LocationCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChillEvents\Templates\EventRoundupTemplate;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class EventRoundupCommandTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	private const ABILITY = 'extrachill/event-roundup-build';

	/** A Charleston concert and DJ set tomorrow at a venue on Instagram, and a comedy show. */
	public function set_up(): void {
		$this->enter_events_site();
		wp_set_current_user( $this->create_user( 'administrator' ) );
		$charleston = $this->create_city( 'Charleston' );
		$venue_id   = $this->create_term( 'venue', 'The Room' );
		update_term_meta( $venue_id, '_venue_instagram', 'theroom' );
		foreach ( array( 'Concert', 'DJ Set', 'Comedy' ) as $type ) {
			$this->create_event(
				array( 'post_title' => $type . ' Night' ),
				'+1 day',
				array(
					'venue'      => $venue_id,
					'location'   => $charleston,
					'event_type' => $this->create_term( 'event_type', $type ),
				)
			);
		}
	}

	public function tear_down(): void {
		EventRoundupTemplate::$last_slides = array();
		$this->leave_events_site();
	}

	/** Answer for Data Machine's slide renderer: the sandbox's GD cannot draw text. */
	private function answer_renderer( array $slides ): void {
		$this->replace_ability(
			'datamachine/render-image-template',
			static function ( $input ) use ( $slides ): array {
				foreach ( $input['data']['day_groups'] as $day ) {
					$slides[0]['titles'] = wp_list_pluck( array_column( $day['events'], 'post' ), 'post_title' );
				}
				EventRoundupTemplate::$last_slides = $slides;
				return array( 'file_paths' => array( '/tmp/slide-1.png' ) );
			}
		);
	}

	/** Run the command and return its JSON. */
	private function roundup( array $assoc_args ): array {
		$this->run_cli( static fn() => ( new LocationCommand() )->roundup( array(), $assoc_args + array( 'format' => 'json' ) ) );
		$this->assertSame( 'Building event roundup...', array_shift( $this->cli->output ) );
		$result = $this->cli->json();
		$this->assertIsArray( $result, implode( "\n", $this->cli->output ) );
		return $result;
	}

	public function test_filters_and_photo_options_reach_the_slides(): void {
		$slides = array(
			array(
				'index'     => 0,
				'user_tags' => array( array( 'username' => 'theroom' ) ),
			),
		);
		$this->answer_renderer( $slides );
		$date   = substr( $this->event_start( '+1 day' ), 0, 10 );
		$result = $this->roundup(
			array(
				'date-start' => $date,
				'date-end'   => $date,
				'location'   => 'charleston',
				'event-type' => 'concert,dj-set',
				'background' => 'auto',
				'cover'      => true,
			)
		);

		$this->assertSame(
			array(
				array(
					'date_start'  => $date,
					'date_end'    => $date,
					'location'    => 'charleston',
					'background'  => 'auto',
					'cover'       => true,
					'tax_filters' => array( 'event_type' => array( 'concert', 'dj-set' ) ),
				),
			),
			$this->ability_inputs( self::ABILITY )
		);
		$this->assertTrue( $result['success'] );
		$this->assertSame( 2, $result['total_events'], 'The comedy show is filtered out.' );
		$this->assertSame( 'Charleston', $result['location'] );
		$this->assertSame( array( '/tmp/slide-1.png' ), $result['image_paths'] );
		$this->assertSame( 1, $result['slide_count'] );
		$this->assertSame( $slides[0]['user_tags'], $result['slides'][0]['user_tags'], 'JSON keeps the accounts to tag on each slide.' );
		$this->assertEqualsCanonicalizing( array( 'Concert Night', 'DJ Set Night' ), $result['slides'][0]['titles'] );
	}

	public function test_photo_background_is_sent_only_when_asked_for(): void {
		$result = $this->roundup( array() );

		$this->assertSame( array( array() ), $this->ability_inputs( self::ABILITY ) );
		$this->assertFalse( $result['success'], 'Nothing is on today.' );
		$this->assertSame( array(), $result['slides'] );
	}
}
