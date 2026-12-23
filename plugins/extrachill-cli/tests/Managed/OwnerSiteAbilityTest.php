<?php
/**
 * Commands resolve abilities from the site whose plugins own them.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\OwnerSiteAbility;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';

final class OwnerSiteAbilityTest extends CommandTestCase {

	private const MARKET_REPORT = 'extrachill/market-report';
	private const RECONCILE     = 'extrachill/reconcile-event-locations';

	protected static function network_site_keys(): array {
		return array( 'events', 'artist' );
	}

	/** Resolve an ability the way a command does. */
	private function resolve( string $site_key, string $label, string $name ): ?\WP_Ability {
		$ability = null;
		$this->run_cli(
			static function () use ( $site_key, $label, $name, &$ability ): void {
				$ability = OwnerSiteAbility::get( $site_key, $label, $name );
			}
		);
		return $ability;
	}

	public function test_owner_site_lookups_return_registered_abilities_without_registering_again(): void {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$report        = $this->resolve( 'events', 'Events', self::MARKET_REPORT );
		$registrations = did_action( 'wp_abilities_api_init' );
		$abilities     = wp_get_abilities();

		$this->assertSame( self::MARKET_REPORT, $report->get_name() );
		$this->assertSame( self::RECONCILE, $this->resolve( 'events', 'Events', self::RECONCILE )->get_name() );
		$this->assertSame( $report, $this->resolve( 'events', 'Events', self::MARKET_REPORT ) );
		$this->assertSame( $registrations, did_action( 'wp_abilities_api_init' ), 'A lookup never registers abilities again.' );
		$this->assertSame( $abilities, wp_get_abilities() );
	}

	public function test_wrong_site_names_the_owner_url(): void {
		$this->assert_requires_site( 'events', static fn() => OwnerSiteAbility::get( 'events', 'Events', self::MARKET_REPORT ) );
	}

	/** WordPress reports every lookup of an unknown ability, so a lookup here would fail the test. */
	public function test_wrong_site_does_not_read_the_registry(): void {
		$this->assert_requires_site( 'events', static fn() => OwnerSiteAbility::get( 'events', 'Events', 'extrachill/missing-owner-ability' ) );
	}

	public function test_missing_ability_on_the_owner_site_explains_how_to_restore_it(): void {
		switch_to_blog( (int) ec_get_blog_id( 'artist' ) );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$message = $this->command_error( static fn() => OwnerSiteAbility::get( 'artist', 'Artist Platform', 'extrachill/missing-owner-ability' ) );

		$this->assertStringContainsString( 'Ensure its owner plugin is active', $message );
		$this->assertStringContainsString( ec_get_site_url( 'artist' ), $message );
	}

	/** Commands leave loading, registration and site context to the owner site. */
	public function test_commands_do_not_reach_into_sibling_plugins(): void {
		foreach ( array( 'Events/LocationCommand', 'Artists/ArtistCommand', 'Events/ArtistCoverageCommand' ) as $command ) {
			$source = (string) file_get_contents( EXTRACHILL_CLI_PATH . "inc/Commands/{$command}.php" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local source file.
			$this->assertNotSame( '', $source );
			foreach ( array( 'WP_PLUGIN_DIR', 'require_once', 'ExtraChillEvents\\Abilities', 'extrachill_artist_platform_register_abilities', 'switch_to_blog' ) as $shortcut ) {
				$this->assertStringNotContainsString( $shortcut, $source, $command );
			}
		}
	}
}
