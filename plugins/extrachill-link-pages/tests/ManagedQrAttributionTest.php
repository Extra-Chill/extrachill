<?php
/**
 * Short Links source attribution: ?src=qr, the QR scan / link click split and
 * codes printed before attribution existed.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';
require_once __DIR__ . '/support/ManagedQrFixtures.php';

/** Source attribution of Short Link hits. */
final class ManagedQrAttributionTest extends LinkPagesTestCase {
	use ManagedQrFixtures;

	private const DESTINATION = 'https://band.example/tickets';

	/** Create a code as a member of its team. */
	private function create_code(): array {
		wp_set_current_user( $this->create_member( 'artist', 7 ) );
		return $this->run_operation(
			'create',
			array(
				'team_type'   => 'artist',
				'team_id'     => 7,
				'label'       => 'Poster',
				'destination' => self::DESTINATION,
			)
		);
	}

	public function test_new_codes_put_the_source_in_the_printed_url_only(): void {
		$created = $this->create_code();
		$short   = 'https://extrachill.link/q/' . $created['code'];
		$this->assertSame( '1', ec_with_blog( $this->link_site(), static fn() => get_post_meta( $created['id'], 'src_attribution', true ) ) );
		$this->assertSame( $short, $created['short_url'] );
		$this->assertSame( $short . '?src=qr', $created['qr_input']['url'] );
	}

	public function test_only_src_qr_counts_as_a_scan_and_is_never_forwarded(): void {
		$created = $this->create_code();
		$scan    = $created['id'] . '|' . $created['short_url'] . '|QR scan';
		$click   = $created['id'] . '|' . $created['short_url'] . '|Link click';
		$visits  = array(
			'src=qr'        => array( 'qr', array( $scan => 1 ) ),
			'no src'        => array(
				null,
				array(
					$scan  => 1,
					$click => 1,
				),
			),
			'src=other'     => array(
				'other',
				array(
					$scan  => 1,
					$click => 2,
				),
			),
			'src=QR'        => array(
				'QR',
				array(
					$scan  => 2,
					$click => 2,
				),
			),
			'src is a list' => array(
				array( 'qr' ),
				array(
					$scan  => 2,
					$click => 3,
				),
			),
		);
		foreach ( $visits as $name => list( $src, $hits ) ) {
			$this->assertSame( array( self::DESTINATION, 302 ), $this->visit( $created['code'], $src ), $name );
			$this->assertSame( $hits, $this->hits(), $name );
		}

		$stats = $this->run_operation( 'get-stats', array( 'id' => $created['id'] ) );
		$this->assertSame( array( 2, 3, 5 ), array( $stats['qr_scans'], $stats['link_clicks'], $stats['scans'] ) );
		$this->assertSame( $created['short_url'], $stats['short_url'] );
		$this->assertSame( $created['short_url'] . '?src=qr', $stats['qr_input']['url'] );
	}

	public function test_codes_printed_before_attribution_count_every_hit_as_a_scan(): void {
		$this->create_legacy_code( 'https://artist.example/' );
		$short = 'https://extrachill.link/q/78fb35cdefdd';
		$this->assertSame( array( 'https://artist.example/', 302 ), $this->visit( '78fb35cdefdd' ) );
		$this->assertSame( array( "13763|$short|QR scan" => 1 ), $this->hits() );
		$this->visit( '78fb35cdefdd', 'other' );
		$this->assertSame( array( "13763|$short|QR scan" => 2 ), $this->hits() );

		wp_set_current_user( $this->create_member( 'artist', 12186 ) );
		$record = $this->run_operation( 'get-stats', array( 'id' => 13763 ) );
		$this->assertSame( array( 'url' => $short ), $record['qr_input'] );
		$this->assertSame( $short, $record['short_url'] );
		$this->assertSame( array( 2, 2, 0 ), array( $record['scans'], $record['qr_scans'], $record['link_clicks'] ) );
	}
}
