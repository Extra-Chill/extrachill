<?php
/**
 * Every `wp extrachill shop` command maps to a class that loads.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Shop\BoostCommand;
use ExtraChill\CLI\Commands\Shop\FeesCommand;
use ExtraChill\CLI\Commands\Shop\OrderCommand;
use ExtraChill\CLI\Commands\Shop\OrdersCommand;
use ExtraChill\CLI\Commands\Shop\SellerCommand;
use ExtraChill\CLI\Commands\Shop\SellersCommand;
use ExtraChill\CLI\Commands\Shop\WebhookCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';

/** Checks the shop part of the command registry against the real plugin. */
final class ShopCommandRegistryTest extends CommandTestCase {

	protected static function network_site_keys(): array {
		return array();
	}

	public function test_shop_commands_are_registered_to_loadable_command_classes(): void {
		$map      = CommandRegistry::map();
		$expected = array(
			'extrachill shop sellers' => SellersCommand::class,
			'extrachill shop seller'  => SellerCommand::class,
			'extrachill shop orders'  => OrdersCommand::class,
			'extrachill shop order'   => OrderCommand::class,
			'extrachill shop webhook' => WebhookCommand::class,
			'extrachill shop boost'   => BoostCommand::class,
			'extrachill shop fees'    => FeesCommand::class,
		);
		foreach ( $expected as $command => $class ) {
			$this->assertSame( $class, $map[ $command ] ?? null, $command );
			$this->assertTrue( class_exists( $class ), $class );
		}
	}
}
