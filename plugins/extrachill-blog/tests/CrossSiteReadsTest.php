<?php
/**
 * The homepage Wire card, read from the projection the Wire site stores.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class CrossSiteReadsTest extends WP_UnitTestCase {

	use BlogSiteFixtures {
		set_up as private set_up_network_sites;
	}

	protected static function network_site_keys(): array {
		return array( 'wire' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->load_homepage_queries();
	}

	/** No read uses HTTP, and every read restores the main blog. */
	protected function assert_post_conditions() {
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 1, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
		parent::assert_post_conditions();
	}

	/** Store a value where the Wire site stores its projection. */
	private function store_projection( int $limit, array $value ): void {
		$key = ec_owner_projection_key( 'wire-recent-activity', array( 'limit' => $limit ) );
		$this->on_site( 'wire', static fn () => set_transient( $key, $value, HOUR_IN_SECONDS ) );
	}

	private function envelope( array $items ): array {
		return array(
			'schema_version' => '1',
			'items'          => $items,
		);
	}

	private function story( string $title ): array {
		return array(
			'canonical_url' => 'https://wire.extrachill.com/festival-wire/test/',
			'title'         => $title,
			'timestamp'     => gmdate( 'c', time() - 3 * HOUR_IN_SECONDS - 60 ),
			'image'         => null,
			'summary'       => null,
			'source'        => 'extra-chill-news-wire',
			'type'          => 'festival-wire',
		);
	}

	/** Limits waiting for a build on the Wire site. */
	private function pending_limits(): array {
		$pending = $this->on_site( 'wire', 'ec_owner_projection_pending' );
		$this->assertSame( array( 'wire-recent-activity' ), array_values( array_unique( array_column( $pending, 'name' ) ) ) );
		return array_column( array_column( $pending, 'input' ), 'limit' );
	}

	/** Number of drains queued on the Wire site. */
	private function queued_drains(): int {
		return $this->on_site(
			'wire',
			static function (): int {
				$queued = 0;
				foreach ( (array) _get_cron_array() as $hooks ) {
					$queued += count( $hooks[ EC_OWNER_PROJECTION_DRAIN_HOOK ] ?? array() );
				}
				return $queued;
			}
		);
	}

	public function test_wire_card_maps_the_stored_projection(): void {
		$this->store_projection( 4, $this->envelope( array( $this->story( 'Test dispatch' ), array( 'title' => 'Incomplete' ) ) ) );

		$this->assertSame(
			array(
				array(
					'title'     => 'Test dispatch',
					'url'       => 'https://wire.extrachill.com/festival-wire/test/',
					'time_diff' => '3 hours',
				),
			),
			extrachill_blog_get_wire_latest( 4 ),
			'An invalid item is dropped on its own.'
		);
		$this->assertSame( 0, $this->queued_drains(), 'A warm read queues nothing.' );
	}

	public function test_each_limit_reads_its_own_projection(): void {
		foreach ( array( 1, 4, 20 ) as $limit ) {
			$this->store_projection( $limit, $this->envelope( array( $this->story( 'Limit ' . $limit ) ) ) );
		}
		foreach ( array( 0 => 1, 1 => 1, 4 => 4, 20 => 20, 50 => 20 ) as $requested => $limit ) {
			$this->assertSame( array( 'Limit ' . $limit ), array_column( extrachill_blog_get_wire_latest( $requested ), 'title' ), "Requested $requested." );
		}
	}

	public function test_a_cold_projection_renders_empty_and_queues_one_build(): void {
		$this->assertSame( array(), extrachill_blog_get_wire_latest( 4 ) );
		$this->assertSame( array(), extrachill_blog_get_wire_latest( 4 ), 'Repeated.' );

		$this->assertSame( array( 4 ), $this->pending_limits() );
		$this->assertSame( 1, $this->queued_drains() );
	}

	public function test_wire_card_fails_closed(): void {
		$values = array(
			'empty, as a failed build is stored' => $this->envelope( array() ),
			'unsupported'                        => array( 'schema_version' => '2' ) + $this->envelope( array( $this->story( 'Future' ) ) ),
			'malformed'                          => $this->envelope( array( array( 'title' => 'Incomplete' ) ) ),
		);
		foreach ( $values as $label => $value ) {
			$this->store_projection( 4, $value );
			$this->assertSame( array(), extrachill_blog_get_wire_latest( 4 ), $label );
		}
	}
}
