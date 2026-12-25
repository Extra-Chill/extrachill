<?php
/**
 * Team-owned Short Links: storage, permissions, redirects, quota and abilities.
 *
 * @package ExtraChillLinkPages
 */

require_once __DIR__ . '/support/LinkPagesTestCase.php';
require_once __DIR__ . '/support/ManagedQrFixtures.php';

/** Short Links as team members, visitors and other teams use them. */
final class ManagedQrCodesTest extends LinkPagesTestCase {
	use ManagedQrFixtures {
		set_up as private set_up_storage;
	}

	private const INPUT = array(
		'team_type'   => 'artist',
		'team_id'     => 7,
		'label'       => 'Merch table',
		'destination' => 'https://band.example/tickets',
	);

	private int $member;

	public function set_up(): void {
		$this->set_up_storage();
		$this->member = $this->create_member( 'artist', 7 );
		wp_set_current_user( $this->member );
	}

	public function test_codes_are_private_posts_on_the_link_pages_site_only(): void {
		if ( post_type_exists( 'ec_qr_code' ) ) {
			unregister_post_type( 'ec_qr_code' ); // Core keeps post types between plugin tests.
		}
		ec_register_managed_qr_codes();
		$this->assertFalse( post_type_exists( 'ec_qr_code' ), 'Another site never registers the storage.' );

		$main    = $this->posts_on( $this->main_site() );
		$created = $this->run_operation( 'create', self::INPUT );
		$this->assertSame( $this->main_site(), get_current_blog_id() );
		$this->assertFalse( get_post_type_object( 'ec_qr_code' )->public );
		$this->assertSame( $main, $this->posts_on( $this->main_site() ) );
		$stored = get_blog_post( $this->link_site(), $created['id'] );
		$this->assertSame( array( 'ec_qr_code', 'publish', $created['code'] ), array( $stored->post_type, $stored->post_status, $stored->post_name ) );
	}

	public function test_a_visit_redirects_and_records_one_hit(): void {
		$created = $this->run_operation( 'create', self::INPUT );
		$this->assertSame( array( self::INPUT['destination'], 302 ), $this->visit( $created['code'] ) );
		$this->assertSame( array( $created['id'] . '|' . $created['short_url'] . '|Link click' => 1 ), $this->hits() );
	}

	/** Core's nocache_headers() does nothing once PHPUnit has printed, so check that the route asks for it first. */
	public function test_redirects_are_never_cached(): void {
		$route = new ReflectionFunction( 'ec_managed_qr_public_route' );
		$lines = array_slice( file( $route->getFileName() ), $route->getStartLine() - 1, $route->getEndLine() - $route->getStartLine() + 1 );
		$this->assertMatchesRegularExpression( '/^\tnocache_headers\(\);\n(?s:.*)ec_with_link_page_storage_blog\(/m', implode( '', $lines ) );
	}

	public function test_any_active_team_member_edits_and_the_code_never_changes(): void {
		$created = $this->run_operation( 'create', self::INPUT );
		wp_set_current_user( $this->create_member( 'artist', 7 ) );
		$updated = $this->run_operation(
			'update',
			array(
				'id'          => $created['id'],
				'destination' => 'https://band.example/presave',
				'label'       => 'Stage screen',
			)
		);
		$this->assertSame( $created['code'], $updated['code'] );
		$this->assertSame( 'Stage screen', $updated['label'] );
		$this->assertSame( 'https://band.example/presave', $this->visit( $created['code'] )[0] );
		$this->assertSame( array( $created['id'] ), array_column( $this->run_operation( 'list' )['items'], 'id' ) );
	}

	public function test_logo_is_validated_stored_and_forwarded_to_the_generator(): void {
		$created = $this->run_operation( 'create', self::INPUT );
		$url     = array( 'url' => $created['short_url'] . '?src=qr' );
		$save    = fn( $logo ) => $this->run_operation(
			'update',
			array(
				'id'   => $created['id'],
				'logo' => $logo,
			)
		);
		$this->assertNull( $created['logo'] );
		$this->assertSame( $url, $created['qr_input'], 'Without a logo this is the plain generator input.' );

		$partner = 'https://extrachill.com/wp-content/uploads/partner.png';
		$this->assertSame( $url + array( 'logo' => $partner ), $save( $partner )['qr_input'] );
		$this->assertSame( 55, $save( 55 )['logo'] );
		$this->assertSame( 'default', $save( true )['logo'] );
		$this->assert_refused(
			'qr_invalid_logo',
			'update',
			array(
				'id'   => $created['id'],
				'logo' => 'javascript:alert(1)',
			)
		);
		$this->assertNull( $save( '' )['logo'] );
		$this->assertSame( 'default', $this->run_operation( 'create', array( 'logo' => 'default' ) + self::INPUT )['qr_input']['logo'] );
	}

	public function test_art_photo_is_validated_stored_and_replaces_the_logo_in_the_generator_input(): void {
		$created = $this->run_operation( 'create', self::INPUT );
		$url     = array( 'url' => $created['short_url'] . '?src=qr' );
		$id      = array( 'id' => $created['id'] );
		$this->assertNull( $this->run_operation( 'update', $id )['art'] );

		$photo = 'https://extrachill.com/wp-content/uploads/photo.jpg';
		$art   = $this->run_operation( 'update', $id + array( 'art_image' => $photo ) );
		$this->assertSame(
			$url + array(
				'style' => 'art',
				'image' => $photo,
			),
			$art['qr_input']
		);

		$tuned  = $this->run_operation(
			'update',
			$id + array(
				'art_image'    => 77,
				'art_dot'      => 0.4,
				'art_strength' => '0.35',
				'logo'         => 'default',
			)
		);
		$stored = array(
			'image'    => 77,
			'dot'      => 0.4,
			'strength' => 0.35,
		);
		$this->assertSame( $url + array( 'style' => 'art' ) + $stored, $tuned['qr_input'] );
		$this->assertSame( 'default', $tuned['logo'] );
		$this->assertSame( $stored, $tuned['art'] );

		$this->assert_refused( 'qr_invalid_art', 'update', $id + array( 'art_image' => 'default' ), 'The brand mark is not a photo.' );
		$this->assert_refused( 'qr_invalid_art', 'update', $id + array( 'art_dot' => 'big' ) );

		$cleared = $this->run_operation(
			'update',
			$id + array(
				'art_image'    => '',
				'art_dot'      => null,
				'art_strength' => '',
			)
		);
		$this->assertNull( $cleared['art'] );
		$this->assertSame( $url + array( 'logo' => 'default' ), $cleared['qr_input'] );

		$with_art = $this->run_operation( 'create', array( 'art_image' => 12 ) + self::INPUT )['qr_input'];
		$this->assertSame( array( 'art', 12 ), array( $with_art['style'], $with_art['image'] ) );
	}

	public function test_other_teams_revoked_members_and_visitors_are_denied(): void {
		$id      = $this->run_operation( 'create', self::INPUT )['id'];
		$revoked = $this->create_member( 'artist', 7 );
		$this->revoke_member( 'artist', 7, $revoked );
		$stored = $this->posts_on( $this->link_site() );
		$input  = array(
			'id'          => $id,
			'destination' => 'https://evil.example',
		);

		$users = array(
			'other team' => $this->create_member( 'venue', 8 ),
			'revoked'    => $revoked,
			'signed out' => 0,
		);
		foreach ( $users as $who => $user_id ) {
			wp_set_current_user( $user_id );
			foreach ( array( 'update', 'delete', 'get-stats' ) as $operation ) {
				$this->assert_refused( 'qr_forbidden', $operation, $input, "$who $operation" );
				$this->assertSame( $this->main_site(), get_current_blog_id(), "$who $operation" );
			}
			if ( $user_id ) {
				$this->assertSame( array(), $this->run_operation( 'list' )['items'], $who );
			}
		}
		$this->assertSame( $stored, $this->posts_on( $this->link_site() ) );
		$this->assertSame( self::INPUT['destination'], ec_with_blog( $this->link_site(), static fn() => get_post_meta( $id, 'destination', true ) ) );
	}

	public function test_only_complete_http_urls_are_accepted(): void {
		$id = $this->run_operation( 'create', self::INPUT )['id'];
		foreach ( array( 'javascript:alert(1)', '//example.com', 'ftp://example.com', 'not a url', 'https://' ) as $url ) {
			$this->assert_refused( 'qr_invalid_url', 'create', array( 'destination' => $url ) + self::INPUT, $url );
			$this->assert_refused(
				'qr_invalid_url',
				'update',
				array(
					'id'          => $id,
					'destination' => $url,
				),
				$url
			);
		}
		$this->assertTrue( ec_managed_qr_valid_url( 'http://example.com' ) );
	}

	public function test_free_teams_are_capped_and_an_active_supporter_lifts_the_cap(): void {
		$revoked = $this->create_member( 'artist', 7 );
		$this->revoke_member( 'artist', 7, $revoked );
		$first = $this->run_operation( 'create', self::INPUT );
		for ( $i = 1; $i < 10; ++$i ) {
			$this->run_operation( 'create', self::INPUT );
		}

		$capped = $this->assert_refused( 'qr_quota', 'create', self::INPUT );
		$this->assertSame( 10, $capped->get_error_data()['quota'] );
		$this->assertSame( 10, $capped->get_error_data()['used'] );
		$this->assertStringContainsString( 'Supporters get unlimited', $capped->get_error_message() );
		$this->assertSame(
			array(
				array(
					'team_type'    => 'artist',
					'team_id'      => 7,
					'quota'        => 10,
					'used'         => 10,
					'unlimited'    => false,
					'custom_slugs' => false,
				),
			),
			$this->run_operation( 'list' )['teams']
		);

		$this->set_supporter( $revoked, true );
		$this->assert_refused( 'qr_quota', 'create', self::INPUT, 'A revoked supporter does not lift the cap.' );
		$this->set_supporter( $this->member, true );
		$this->run_operation( 'create', self::INPUT );
		$this->assertTrue( $this->run_operation( 'list' )['teams'][0]['unlimited'] );
		$this->set_supporter( $this->member, false );
		$this->assert_refused( 'qr_quota', 'create', self::INPUT, 'Losing supporter status restores the cap.' );
		$edited = $this->run_operation(
			'update',
			array(
				'id'          => $first['id'],
				'destination' => 'https://band.example/new',
			)
		);
		$this->assertSame( 'https://band.example/new', $edited['destination'], 'Codes over the cap stay editable.' );

		wp_set_current_user( $this->create_member( 'venue', 8 ) );
		$venue = array(
			'team_type' => 'venue',
			'team_id'   => 8,
		);
		$this->assertSame( 8, $this->run_operation( 'create', $venue + self::INPUT )['team_id'], 'Each team has its own quota.' );
	}

	public function test_trashed_and_unknown_codes_fall_back_home_without_a_hit(): void {
		$created = $this->run_operation( 'create', self::INPUT );
		$this->visit( $created['code'] );
		$hits = $this->hits();
		$this->assertCount( 1, $hits );
		$this->assertTrue( $this->run_operation( 'delete', array( 'id' => $created['id'] ) )['deleted'] );
		$this->assertSame( 'trash', get_blog_post( $this->link_site(), $created['id'] )->post_status );
		foreach ( array( $created['code'], 'unknown' ) as $missing ) {
			$this->assertSame( array( ec_get_site_url( 'link_pages' ), 302 ), $this->visit( $missing ) );
		}
		$this->assertSame( $hits, $this->hits() );
	}

	public function test_other_routes_are_left_alone(): void {
		$this->assertNull( ec_managed_qr_public_route( null, 'some-profile' ) );
	}

	public function test_five_abilities_are_exposed_to_signed_in_users(): void {
		$abilities = array_filter( wp_get_abilities(), static fn( $ability ) => str_ends_with( $ability->get_name(), '-managed-qr-code' ) );
		$this->assertCount( 5, $abilities );
		foreach ( $abilities as $ability ) {
			$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ), $ability->get_name() );
			wp_set_current_user( $this->member );
			$this->assertTrue( $ability->check_permissions( array() ), $ability->get_name() );
			wp_set_current_user( 0 );
			$this->assertFalse( $ability->check_permissions( array() ), $ability->get_name() );
		}
	}
}
