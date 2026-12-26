<?php
/**
 * Venue and promoter sellers are read in-process from the Events contract (extrachill#3218).
 *
 * @package ExtraChill\Users
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

require_once dirname( __DIR__ ) . '/support/fixtures.php';

/** Lists real venue and promoter sellers from a site other than Events. */
final class ShopEventSellersTest extends WP_UnitTestCase {

	/** URLs requested over HTTP. */
	private array $requests = array();

	/** Give the network its Events site and the teams table. */
	public static function wpSetUpBeforeClass(): void {
		ec_users_tests_ensure_site( (int) ec_get_blog_id( 'events' ) );
		extrachill_users_install_teams_table();
	}

	/** Refuse and record every HTTP request. */
	public function set_up(): void {
		parent::set_up();
		if ( ! taxonomy_exists( 'venue' ) ) {
			register_taxonomy( 'venue', 'data_machine_events' );
		}
		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) {
				$this->requests[] = $url;
				return new WP_Error( 'unexpected_http', 'No HTTP.' );
			},
			10,
			3
		);
	}

	/** Create a venue or promoter on Events; promoter organizations are active. */
	private function seller( string $type, string $name ): int {
		return ec_with_blog(
			(int) ec_get_blog_id( 'events' ),
			static function () use ( $type, $name ): int {
				// Only Events registers promoters, so the reader must not need the taxonomy.
				$temporary = ! taxonomy_exists( $type );
				if ( $temporary ) {
					register_taxonomy( $type, 'data_machine_events' );
				}
				$id = self::factory()->term->create(
					array(
						'taxonomy' => $type,
						'name'     => $name,
					)
				);
				if ( 'promoter' === $type ) {
					update_term_meta( $id, '_ec_promoter_status', 'active' );
				}
				if ( $temporary ) {
					unregister_taxonomy( $type );
				}
				return $id;
			}
		);
	}

	/** Store one team membership. */
	private function member( string $type, int $id, int $user_id, bool $is_owner, string $status = 'active' ): void {
		$teams = new TeamMembershipRepository();
		$this->assertSame( 1, $teams->insert( $type, $teams->new_row( $type, $id, $user_id, $is_owner, $user_id, $status ) ) );
	}

	/** Each user sees only the sellers whose money they manage. */
	public function test_each_user_sees_only_their_own_sellers(): void {
		$venue    = $this->seller( 'venue', 'Lo-Fi Brewing' );
		$promoter = $this->seller( 'promoter', 'Alpha Promotions' );
		$owner    = self::factory()->user->create();
		$staff    = self::factory()->user->create();
		$former   = self::factory()->user->create();
		$this->member( 'venue', $venue, $owner, true );
		$this->member( 'promoter', $promoter, $owner, true );
		$this->member( 'venue', $venue, $staff, false );
		$this->member( 'venue', $venue, $former, true, 'revoked' );
		$this->member( 'promoter', $promoter, $former, true, 'revoked' );
		$blog_id  = get_current_blog_id();
		$settings = get_home_url( (int) ec_get_blog_id( 'events' ), '/venue-settings' );

		$this->assertSame(
			array(
				array(
					'type'       => 'promoter',
					'id'         => $promoter,
					'name'       => 'Alpha Promotions',
					'manage_url' => $settings . '?identity=promoter:' . $promoter,
				),
				array(
					'type'       => 'venue',
					'id'         => $venue,
					'name'       => 'Lo-Fi Brewing',
					'manage_url' => $settings . '?venue_id=' . $venue,
				),
			),
			ec_get_manageable_shop_event_sellers( $owner )
		);
		$this->assertTrue( ec_user_has_shop_event_sellers( $owner ) );
		foreach ( array( $staff, $former, self::factory()->user->create(), 0 ) as $user_id ) {
			$this->assertSame( array(), ec_get_manageable_shop_event_sellers( $user_id ) );
		}
		$this->assertSame( array(), $this->requests );
		$this->assertSame( $blog_id, get_current_blog_id() );
	}

	/** A failed Events read lists nobody. */
	public function test_a_failed_read_lists_no_sellers(): void {
		global $wpdb;
		$owner = self::factory()->user->create();
		$this->member( 'venue', $this->seller( 'venue', 'Lo-Fi Brewing' ), $owner, true );
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', static fn( $query ) => str_contains( $query, "team_type = 'venue'" ) ? 'SELECT unavailable FROM ' . $wpdb->users : $query );
		$this->assertWPError( extrachill_events_managed_sellers( $owner ) );
		$this->assertSame( array(), ec_get_manageable_shop_event_sellers( $owner ) );
		$wpdb->suppress_errors( $suppressed );
	}
}
