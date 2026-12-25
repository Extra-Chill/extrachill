<?php
/**
 * Custom Short Link slugs: validation, supporter gate, uniqueness (trash
 * included), immutability and compatibility with the live printed code.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';
require_once __DIR__ . '/support/ManagedQrFixtures.php';

/** Slugs supporter teams pick for their Short Links. */
final class ManagedQrCustomSlugsTest extends LinkPagesTestCase {
	use ManagedQrFixtures {
		set_up as private set_up_storage;
	}

	/** A team without supporters. */
	private const FREE = array(
		'team_type'   => 'artist',
		'team_id'     => 7,
		'destination' => 'https://band.example/',
	);

	/** A team with a supporter. */
	private const PAID = array(
		'team_type'   => 'venue',
		'team_id'     => 8,
		'destination' => 'https://venue.example/',
	);

	/** A team without supporters that the filter may grant custom slugs. */
	private const PROMOTER = array(
		'team_type'   => 'promoter',
		'team_id'     => 9,
		'destination' => 'https://promo.example/',
	);

	private int $free_member;
	private int $supporter;

	public function set_up(): void {
		$this->set_up_storage();
		$this->free_member = $this->create_member( 'artist', 7 );
		$this->join_team( $this->free_member, 'promoter', 9 );
		$this->join_team( $this->free_member, 'artist', 12186 );
		$this->supporter = $this->create_member( 'venue', 8 );
		$this->set_supporter( $this->supporter, true );
	}

	/** Allow the promoter team custom slugs, and no other. */
	private function grant_promoter_slugs(): void {
		add_filter( 'ec_managed_qr_team_custom_slugs', static fn( $allowed, $type, $team ) => $allowed || ( 'promoter' === $type && 9 === $team ), 10, 3 );
	}

	/** Create the supporter team's gardner2027 link. */
	private function create_gardner(): array {
		wp_set_current_user( $this->supporter );
		return $this->run_operation( 'create', array( 'slug' => ' Gardner2027 ' ) + self::PAID );
	}

	private function assert_invalid_slug( $slug ): void {
		$result = ec_managed_qr_normalize_slug( $slug );
		$name   = (string) wp_json_encode( $slug );
		$this->assertSame( 'qr_invalid_slug', $this->error_code( $result ), $name );
		$this->assertSame( 400, $result->get_error_data()['status'], $name );
		$this->assertNotSame( '', $result->get_error_message(), $name );
	}

	public function test_slugs_are_trimmed_lowercased_and_validated(): void {
		foreach ( array( 'abc', 'gardner2027', 'a-b', 'abc-123-xyz', str_repeat( 'a', 40 ) ) as $valid ) {
			$this->assertSame( $valid, ec_managed_qr_normalize_slug( $valid ) );
		}
		$this->assertSame( 'gardner2027', ec_managed_qr_normalize_slug( '  Gardner2027  ' ) );
		foreach ( array( 'ab', str_repeat( 'a', 41 ), '-abc', 'abc-', 'a--b', 'ab_c', 'ab c', 'café', 'ab/c', 'ab.c', '', 123, null, array( 'abc' ) ) as $invalid ) {
			$this->assert_invalid_slug( $invalid );
		}
	}

	public function test_reserved_words_are_refused_and_filterable(): void {
		$expected = array( 'q', 'admin', 'api', 'login', 'logout', 'join', 'edit', 'new', 'wp', 'wp-admin', 'wp-json', 'extrachill', 'extra-chill', 'support', 'help', 'settings', 'dashboard', 'qr', 'link', 'links' );
		$this->assertSame( array(), array_diff( $expected, ec_managed_qr_reserved_slugs() ) );
		foreach ( array( 'admin', 'WP-Admin', ' Dashboard ', 'links' ) as $reserved ) {
			$this->assert_invalid_slug( $reserved );
		}
		$this->assertSame( 'tickets', ec_managed_qr_normalize_slug( 'tickets' ) );
		add_filter( 'ec_managed_qr_reserved_slugs', static fn( $words ) => array_merge( $words, array( 'Tickets' ) ) );
		$this->assert_invalid_slug( 'tickets' );
	}

	public function test_code_defaults_to_twelve_hex_characters(): void {
		$inputs = array(
			array( $this->free_member, self::FREE ),
			array( $this->free_member, array( 'slug' => '' ) + self::FREE ),
			array( $this->supporter, self::PAID ),
		);
		foreach ( $inputs as list( $user_id, $input ) ) {
			wp_set_current_user( $user_id );
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{12}$/', $this->run_operation( 'create', $input )['code'] );
		}
	}

	public function test_free_teams_cannot_pick_a_slug(): void {
		wp_set_current_user( $this->free_member );
		$this->assertSame( array( false, false, false ), array_column( $this->run_operation( 'list' )['teams'], 'custom_slugs' ) );
		$denied = $this->assert_refused( 'qr_custom_slug_supporters', 'create', array( 'slug' => 'freeband' ) + self::FREE );
		$this->assertSame( 403, $denied->get_error_data()['status'] );
		$this->assertStringContainsString( 'supporter', $denied->get_error_message() );
		$this->assert_refused( 'qr_invalid_slug', 'create', array( 'slug' => 'a--b' ) + self::FREE, 'An invalid slug is reported before the gate.' );
	}

	public function test_supporter_teams_pick_a_normalized_slug(): void {
		$custom = $this->create_gardner();
		$short  = ec_get_site_url( 'link_pages' ) . '/q/gardner2027';
		$this->assertSame( 'gardner2027', $custom['code'] );
		$this->assertSame( $short, $custom['short_url'] );
		$this->assertSame( array( 'url' => $short . '?src=qr' ), $custom['qr_input'] );
		$this->assertTrue( $this->run_operation( 'list' )['teams'][0]['custom_slugs'] );
		$this->assert_refused( 'qr_invalid_slug', 'create', array( 'slug' => 'admin' ) + self::PAID, 'Supporters are bound by reserved words too.' );
	}

	public function test_filter_grants_custom_slugs_to_one_team(): void {
		$this->grant_promoter_slugs();
		wp_set_current_user( $this->free_member );
		$this->assertSame( 'promo-night', $this->run_operation( 'create', array( 'slug' => 'promo-night' ) + self::PROMOTER )['code'] );
		$this->assert_refused( 'qr_custom_slug_supporters', 'create', array( 'slug' => 'still-free' ) + self::FREE );
	}

	public function test_published_trashed_and_draft_codes_keep_their_slug_from_every_team(): void {
		$this->grant_promoter_slugs();
		$this->create_gardner();
		wp_set_current_user( $this->free_member );
		$taken = $this->assert_refused( 'qr_slug_taken', 'create', array( 'slug' => 'GARDNER2027' ) + self::PROMOTER );
		$this->assertSame( 409, $taken->get_error_data()['status'] );

		$id = $this->run_operation( 'create', array( 'slug' => 'promo-night' ) + self::PROMOTER )['id'];
		$this->run_operation( 'delete', array( 'id' => $id ) );
		$this->assertSame( 'promo-night__trashed', get_blog_post( $this->link_site(), $id )->post_name );
		wp_set_current_user( $this->supporter );
		$claim = array( 'slug' => 'promo-night' ) + self::PAID;
		$this->assert_refused( 'qr_slug_taken', 'create', $claim, 'A trashed code keeps its slug.' );

		ec_with_blog(
			$this->link_site(),
			function () use ( $id ) {
				wp_update_post(
					array(
						'ID'          => $id,
						'post_status' => 'draft',
						'post_name'   => 'promo-night',
					)
				);
				delete_post_meta( $id, '_wp_desired_post_slug' );
				$this->assertSame( array( 'draft', 'promo-night' ), array( get_post( $id )->post_status, get_post( $id )->post_name ) );
			}
		);
		$this->assert_refused( 'qr_slug_taken', 'create', $claim, 'A draft keeps its slug.' );
	}

	public function test_a_slug_core_changes_while_saving_is_rolled_back(): void {
		wp_set_current_user( $this->supporter );
		$stored = $this->posts_on( $this->link_site() );
		add_filter( 'wp_unique_post_slug', static fn( $slug ) => $slug . '-2' );
		$this->assert_refused( 'qr_slug_taken', 'create', array( 'slug' => 'fresh-slug' ) + self::PAID );
		$this->assertSame( $stored, $this->posts_on( $this->link_site() ) );
		$this->assert_refused( 'qr_create_failed', 'create', self::PAID );
		$this->assertSame( $stored, $this->posts_on( $this->link_site() ) );
	}

	public function test_a_slug_never_changes_after_creation(): void {
		$id        = array( 'id' => $this->create_gardner()['id'] );
		$immutable = $this->assert_refused( 'qr_slug_immutable', 'update', $id + array( 'slug' => 'other-slug' ) );
		$this->assertSame( 400, $immutable->get_error_data()['status'] );
		$this->assert_refused( 'qr_slug_immutable', 'update', $id + array( 'slug' => null ) );
		$this->assertSame( 'gardner2027', get_blog_post( $this->link_site(), $id['id'] )->post_name );

		$same = $this->run_operation(
			'update',
			$id + array(
				'slug'  => 'gardner2027',
				'label' => 'Poster',
			)
		);
		$this->assertSame( array( 'gardner2027', 'Poster' ), array( $same['code'], $same['label'] ), 'Sending the current slug back is fine.' );
	}

	public function test_a_hand_typed_mixed_case_slug_resolves(): void {
		$custom = $this->create_gardner();
		$this->assertSame( array( 'https://venue.example/', 302 ), $this->visit( 'Gardner2027' ) );
		$this->assertSame( array( $custom['id'] . '|' . $custom['short_url'] . '|Link click' => 1 ), $this->hits() );
	}

	public function test_the_live_printed_code_keeps_working_and_cannot_be_claimed(): void {
		$this->create_legacy_code( 'https://artist.example/live' );
		$short = ec_get_site_url( 'link_pages' ) . '/q/78fb35cdefdd';
		$this->assertSame( array( 'https://artist.example/live', 302 ), $this->visit( '78fb35cdefdd' ) );
		$this->assertSame( array( "13763|$short|QR scan" => 1 ), $this->hits() );

		wp_set_current_user( $this->free_member );
		$record = $this->run_operation( 'get-stats', array( 'id' => 13763 ) );
		$this->assertSame( array( 'url' => $short ), $record['qr_input'] );
		$this->assertSame( '78fb35cdefdd', $record['code'] );
		$this->grant_promoter_slugs();
		$this->assert_refused( 'qr_slug_taken', 'create', array( 'slug' => '78fb35cdefdd' ) + self::PROMOTER );
	}

	public function test_create_ability_documents_the_slug(): void {
		$slug = wp_get_ability( 'extrachill/create-managed-qr-code' )->get_input_schema()['properties']['slug'];
		$this->assertSame( 40, $slug['maxLength'] );
		$this->assertStringContainsString( 'Immutable', $slug['description'] );
	}
}
