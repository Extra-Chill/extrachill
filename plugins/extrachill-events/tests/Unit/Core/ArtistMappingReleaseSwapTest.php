<?php
/**
 * Artist mapping across two extrachill-events releases in one request (extrachill#2908).
 *
 * @package ExtraChillEvents\Tests
 */

use PHPUnit\Framework\TestCase;

/** Each case runs in its own PHP process: the regression is an uncatchable redeclare fatal. */
final class ArtistMappingReleaseSwapTest extends TestCase {
	/**
	 * Temporary plugin directory holding the second release.
	 *
	 * @var string
	 */
	private $plugin_dir;

	/** Copy the contract and its artist files to a second release directory. */
	protected function setUp(): void {
		$this->plugin_dir = sys_get_temp_dir() . '/ec-release-swap-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->plugin_dir . '/release-two/inc/core', 0700, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Host-process fixture.
		foreach ( self::release_files() as $file ) {
			copy( dirname( __DIR__, 3 ) . '/' . $file, $this->plugin_dir . '/release-two/' . $file );
		}
	}

	/** Remove the second release. */
	protected function tearDown(): void {
		$link = $this->plugin_dir . '/extrachill-events';
		if ( is_link( $link ) ) {
			unlink( $link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Host-process fixture.
		}
		foreach ( self::release_files() as $file ) {
			unlink( $this->plugin_dir . '/release-two/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Host-process fixture.
		}
		foreach ( array( '/release-two/inc/core', '/release-two/inc', '/release-two', '' ) as $directory ) {
			rmdir( $this->plugin_dir . $directory ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Host-process fixture.
		}
	}

	/**
	 * Files the artist mapping flow loads from an Events release.
	 *
	 * @return string[]
	 */
	private static function release_files(): array {
		return array( 'contract.php', 'inc/core/contract-artist-terms.php', 'inc/core/ArtistMappingLock.php' );
	}

	/**
	 * Run the flow in a fresh PHP process.
	 *
	 * @param string $mode Fixture mode.
	 * @return array<string,mixed>
	 */
	private function run_request( string $mode ): array {
		$command = escapeshellarg( PHP_BINARY ) . ' '
			. escapeshellarg( dirname( __DIR__, 2 ) . '/fixtures/artist-mapping-release-swap.php' ) . ' '
			. escapeshellarg( $mode ) . ' ' . escapeshellarg( $this->plugin_dir ) . ' 2>&1';
		exec( $command, $output, $status ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Isolated PHP request fixture.
		$output = implode( "\n", $output );
		$this->assertSame( 0, $status, $output );
		$result = json_decode( $output, true );
		$this->assertIsArray( $result, $output );
		return $result;
	}

	/**
	 * Release layouts one request can see during a deploy.
	 *
	 * @return array<string,string[]>
	 */
	public static function release_layouts(): array {
		return array(
			'plugin path moves after the contract loads' => array( 'swap', 'one' ),
			'contract is from another release than the plugin body' => array( 'mixed', 'two' ),
		);
	}

	/**
	 * A request spanning two releases maps the artist normally.
	 *
	 * @dataProvider release_layouts
	 * @param string $mode     Fixture mode.
	 * @param string $contract Release that supplied the contract.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'release_layouts' )]
	public function test_mapping_completes_across_two_releases( string $mode, string $contract ): void {
		$result = $this->run_request( $mode );

		$this->assertSame( $contract, $result['contract'] );
		$this->assertSame(
			array(
				'term_id'   => 70,
				'term_slug' => 'swap-band',
			),
			$result['mapped']
		);
		$this->assertSame( 70, $result['mapping'] );
		$this->assertSame(
			array( array( 'get', 'ec_events_artist_mapping_70' ), array( 'release', 'ec_events_artist_mapping_70' ) ),
			$result['locks']
		);
		// Canonical reads and claims stay on main (1); local reads stay on Events (7).
		$this->assertSame(
			array( 'term:1', 'slug:1', 'slug:7', 'slug:1', 'slug:7', 'claims:1', 'claims:1', 'term:7' ),
			$result['reads']
		);
		$this->assertSame(
			array(
				array(
					'term_id' => 10,
					'slug'    => 'swap-band',
				),
			),
			$result['matches']
		);
		$this->assertSame( array( 'slug:1' ), $result['match_reads'] );
		$this->assertSame( 4, $result['caller_blog'] );
	}

	/** An Events contract without the helpers fails closed before any read or lock. */
	public function test_older_events_contract_reports_unavailable(): void {
		$result      = $this->run_request( 'older-contract' );
		$unavailable = array(
			'error' => 'artist_events_contract_unavailable',
			'data'  => array( 'status' => 503 ),
		);

		$this->assertSame( $unavailable, $result['mapped'] );
		$this->assertSame( $unavailable, $result['matches'] );
		$this->assertSame( array(), $result['reads'] );
		$this->assertSame( array(), $result['locks'] );
		$this->assertNull( $result['mapping'] );
		$this->assertSame( 4, $result['caller_blog'] );
	}
}
