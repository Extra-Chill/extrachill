<?php
/**
 * `wp extrachill tools qr generate` writing the network's real QR codes (extrachill#1109).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Tools\QRCodeCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChill\CLI\Tests\Support\TestAbilities;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/TestAbilities.php';

final class QRCodeCommandTest extends CommandTestCase {
	use TestAbilities;

	private const ABILITY = 'extrachill/generate-qr-code';
	private const URL     = 'https://example.com/path';

	private string $output;

	/** @var mixed Filesystem the suite runs with. */
	private $filesystem;

	protected static function network_site_keys(): array {
		return array();
	}

	public function set_up(): void {
		parent::set_up();
		$this->output     = get_temp_dir() . wp_unique_id( 'extrachill-qr-' ) . '.png';
		$this->filesystem = $GLOBALS['wp_filesystem'] ?? null;
	}

	public function tear_down(): void {
		$GLOBALS['wp_filesystem'] = $this->filesystem; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the global.
		if ( file_exists( $this->output ) ) {
			wp_delete_file( $this->output );
		}
		parent::tear_down();
	}

	private function generate( string $url ): void {
		( new QRCodeCommand() )->generate( array( $url ), array( 'output' => $this->output ) );
	}

	/** Assert that the file holds exactly the PNG the ability returned, and return its size. */
	private function assert_code_written(): int {
		$results = $this->ability_results( self::ABILITY );
		$this->assertCount( 1, $results );
		$this->assertFileExists( $this->output );
		$written = file_get_contents( $this->output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$this->assertSame( $results[0]['image'], base64_encode( $written ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The ability's image format.
		$this->assertSame( 'image/png', getimagesizefromstring( $written )['mime'] );
		return strlen( $written );
	}

	public function test_generate_writes_the_png_and_reports_its_size(): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		$this->assertInstanceOf( \WP_Filesystem_Base::class, $GLOBALS['wp_filesystem'] );

		$this->run_cli( fn() => $this->generate( self::URL ) );

		$this->assertSame( array( array( 'url' => self::URL ) ), $this->ability_inputs( self::ABILITY ) );
		$bytes = $this->assert_code_written();
		$this->assertSame(
			array(
				"Success: QR code generated: {$this->output} ({$bytes} bytes)",
				'URL: ' . self::URL,
			),
			$this->cli->output
		);
	}

	public function test_generate_starts_the_filesystem_when_wordpress_has_not(): void {
		$GLOBALS['wp_filesystem'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- How WP-CLI starts.

		$this->run_cli( fn() => $this->generate( self::URL ) );

		$this->assertInstanceOf( \WP_Filesystem_Base::class, $GLOBALS['wp_filesystem'] );
		$this->assert_code_written();
	}

	public function test_a_missing_ability_names_its_owner_and_writes_nothing(): void {
		$this->remove_ability( self::ABILITY );

		$this->assertSame(
			'QR code ability is unavailable. Ensure Extra Chill Network is active and abilities are registered.',
			$this->command_error( fn() => $this->generate( 'https://example.com' ) )
		);
		$this->assertSame( array(), $this->ability_inputs( self::ABILITY ) );
		$this->assertFileDoesNotExist( $this->output );
	}
}
