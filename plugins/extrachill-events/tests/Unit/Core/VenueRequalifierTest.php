<?php
/**
 * Tests for the venue re-qualification service.
 *
 * @package ExtraChillEvents\Tests\Unit\Core
 */

namespace ExtraChillEvents\Tests\Unit\Core;

use ExtraChillEvents\Core\VenueRequalifier;
use ExtraChillEvents\Core\QualifyVerdict;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/core/FlowHelpers.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/VenueRequalifier.php';
if ( ! class_exists( \ExtraChillEvents\Core\QualifyVerdictsTable::class ) ) {
	require_once dirname( __DIR__, 3 ) . '/inc/core/QualifyVerdictsTable.php';
}

class VenueRequalifierTest extends TestCase {

	public function test_auto_pause_passes_flow_source_url_for_recheck_scheduling(): void {
		$flow = array(
			'flow_id'    => 42,
			'source_url' => 'https://venue.example/events',
		);

		$command = new class() extends VenueRequalifier {
			public array $paused = array();

			public function pause_from_requalification( array $flow, string $verdict ): bool {
				return $this->pause_requalified_flow( $flow, $verdict );
			}

			protected function pause_flow_by_verdict( int $flow_id, string $verdict, string $source_url = '' ): bool {
				$this->paused = compact( 'flow_id', 'verdict', 'source_url' );
				return true;
			}
		};
		$command->pause_from_requalification( $flow, QualifyVerdict::UNSUPPORTED_SOURCE );

		$this->assertSame(
			array(
				'flow_id'    => 42,
				'verdict'    => QualifyVerdict::UNSUPPORTED_SOURCE,
				'source_url' => 'https://venue.example/events',
			),
			$command->paused
		);
	}

	public function test_apply_repair_requires_explicit_confirmation(): void {
		$this->assertTrue( VenueRequalifier::validate_audit_options( false, false, false ) );
		$this->assertTrue( VenueRequalifier::validate_audit_options( true, false, true ) );

		$unconfirmed = VenueRequalifier::validate_audit_options( true, false, false );
		$this->assertInstanceOf( \WP_Error::class, $unconfirmed );
		$this->assertStringContainsString( '--apply-repair requires --yes', $unconfirmed->get_error_message() );
		$this->assertInstanceOf( \WP_Error::class, VenueRequalifier::validate_audit_options( true, true, true ) );
	}

	public function test_requalify_flows_dry_run_reports_without_qualifying(): void {
		$requalifier = new class() extends VenueRequalifier {
			protected function qualify_ability() {
				return null;
			}
		};
		$flow        = array(
			'flow_id'    => 7,
			'flow_name'  => 'Venue',
			'source_url' => 'https://venue.example/events',
		);

		$rows = $requalifier->requalify_flows( array( $flow ), true, true );
		$this->assertSame( 'would_requalify', $rows[0]['action'] );
		$this->assertSame( 'https://venue.example/events', $rows[0]['source_url'] );

		$error = $requalifier->requalify_flows( array( $flow ), false, true );
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'extrachill/qualify-venue ability not available.', $error->get_error_message() );
	}

	/**
	 * @dataProvider pendingPlatformProvider
	 */
	public function test_pending_candidates_filters_on_platform( string $platform, array $expected_urls ): void {
		global $wpdb;
		$previous = $wpdb ?? null;
		$wpdb     = new class() { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double, restored below.
			public string $prefix = 'wp_';

			public function prepare( string $query, ...$args ): string {
				unset( $args );
				return $query;
			}

			public function get_results( string $query, $output = null ): array {
				unset( $query, $output );
				return array(
					array(
						'url'          => 'https://www.moesalley.com/',
						'verdict'      => QualifyVerdict::UNSUPPORTED_SOURCE,
						'fingerprint'  => '{"platforms_detected":["ticketweb_plugin","wordpress_generic"]}',
						'qualified_at' => '2025-01-02 00:00:00',
					),
					array(
						'url'          => 'https://dice-widget.example/',
						'verdict'      => QualifyVerdict::UNSUPPORTED_SOURCE,
						'fingerprint'  => '{"platforms_detected":["dice_fm","dice_widget"]}',
						'qualified_at' => '2025-01-01 12:00:00',
					),
					array(
						'url'          => 'https://dice-links.example/',
						'verdict'      => QualifyVerdict::UNSUPPORTED_SOURCE,
						'fingerprint'  => '{"platforms_detected":["dice_fm"]}',
						'qualified_at' => '2025-01-01 06:00:00',
					),
					array(
						'url'          => 'https://plain-wp.example/',
						'verdict'      => QualifyVerdict::UNSUPPORTED_SOURCE,
						'fingerprint'  => '{"platforms_detected":["wordpress_generic"]}',
						'qualified_at' => '2025-01-01 00:00:00',
					),
				);
			}
		};

		try {
			$rows = ( new VenueRequalifier() )->pending_candidates( QualifyVerdict::UNSUPPORTED_SOURCE, $platform, 10 );
		} finally {
			$wpdb = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the real global.
		}

		$this->assertSame( $expected_urls, array_column( $rows, 'url' ) );
	}

	public function pendingPlatformProvider(): array {
		return array(
			'ticketweb plugin' => array( 'ticketweb_plugin', array( 'https://www.moesalley.com/' ) ),
			'dice widget'      => array( 'dice_widget', array( 'https://dice-widget.example/' ) ),
			'any dice'         => array( 'dice_fm', array( 'https://dice-widget.example/', 'https://dice-links.example/' ) ),
		);
	}
}
