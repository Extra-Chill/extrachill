<?php
/**
 * The events-site 404 page leads with calendar destinations.
 *
 * @package ExtraChillEvents\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/' );
}
require_once __DIR__ . '/Stubs/wp-stubs.php';

require_once dirname( __DIR__, 3 ) . '/inc/core/not-found-links.php';

final class NotFoundLinksTest extends TestCase {
	private const ROOT = __DIR__ . '/../../../';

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
		$this->assertSame( home_url( '/near-me/' ), $links[1]['url'] );
		$this->assertSame( home_url( '/submit/' ), $links[2]['url'] );
	}

	public function test_hooks_the_network_404_links_filter(): void {
		$source = (string) file_get_contents( self::ROOT . 'inc/core/not-found-links.php' );
		$this->assertStringContainsString( "add_filter( 'extrachill_404_links', 'extrachill_events_404_links' )", $source );
	}

	public function test_loaded_with_public_experience(): void {
		$source = (string) file_get_contents( self::ROOT . 'inc/Providers/PublicExperienceProvider.php' );
		$this->assertStringContainsString( "inc/core/not-found-links.php'", $source );
	}
}
