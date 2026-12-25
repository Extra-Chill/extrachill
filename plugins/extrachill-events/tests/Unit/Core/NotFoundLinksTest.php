<?php
/**
 * The events-site 404 page leads with calendar destinations.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Reads the links through the network filter the 404 page applies. */
final class NotFoundLinksTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	public function test_replaces_network_defaults_with_events_links(): void {
		$defaults = array(
			array(
				'label' => 'Contact Us',
				'url'   => 'https://extrachill.example/contact/',
			),
		);

		$links = extrachill_events_404_links( $defaults );

		$this->assertSame( array( 'Events Calendar', 'Shows Near Me', 'Submit an Event' ), array_column( $links, 'label' ) );
		$this->assertSame( home_url( '/' ), $links[0]['url'] );
		$this->assertSame( home_url( '/near-me' ), $links[1]['url'] );
		$this->assertSame( home_url( '/submit/' ), $links[2]['url'] );
	}

	public function test_hooks_the_network_404_links_filter(): void {
		$this->assertSame( 10, has_filter( 'extrachill_404_links', 'extrachill_events_404_links' ) );
		$this->assertSame(
			extrachill_events_404_links( array() ),
			apply_filters( 'extrachill_404_links', array( array( 'label' => 'Contact Us', 'url' => 'https://extrachill.example/contact/' ) ) )
		);
	}

	/** The running plugin loaded the file; this test never requires it. */
	public function test_loaded_with_public_experience(): void {
		$this->assertTrue( class_exists( \ExtraChillEvents\Providers\PublicExperienceProvider::class, false ) );
		$this->assertContains( realpath( EXTRACHILL_EVENTS_PLUGIN_DIR . 'inc/core/not-found-links.php' ), array_map( 'realpath', get_included_files() ) );
	}
}
