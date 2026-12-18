<?php
/**
 * extrachill#2672: profile managers edit the artist; money needs finance access.
 */

require_once __DIR__ . '/support/base-test-case.php';

final class ArtistFinanceAccessTest extends EC_Artist_Platform_TestCase {
	/** @var int[] Artist profiles whose fixtures the team store's own transaction committed. */
	private $committed_artists = array();

	/**
	 * Finance changes run in the team store's own transaction, which also
	 * commits the WP test transaction. Remove those fixtures afterwards.
	 */
	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->committed_artists as $artist ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE team_type = %s AND team_id = %d', \ExtraChill\Users\Teams\TeamMembershipRepository::table(), 'artist', $artist ) );
			switch_to_blog( $this->artist_blog_id() );
			wp_delete_post( $artist, true );
			restore_current_blog();
		}
		$this->committed_artists = array();
		parent::tearDown();
	}

	/**
	 * An artist with an owner and a bandmate who joined without finance access.
	 *
	 * @return array{artist:int,owner:int,bandmate:int}
	 */
	private function band(): array {
		$artist                    = $this->create_artist_profile( 'Finance Band' );
		$this->committed_artists[] = $artist;
		$owner                     = (int) self::factory()->user->create();
		$bandmate                  = (int) self::factory()->user->create();
		$members                   = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		$this->assertSame( 1, $members->insert( 'artist', $members->new_row( 'artist', $artist, $owner, true, $owner ) ) );
		// An accepted Profile Managers invitation: active, not an owner.
		$this->assertSame( 1, $members->insert( 'artist', $members->new_row( 'artist', $artist, $bandmate, false, $owner ) ) );
		return compact( 'artist', 'owner', 'bandmate' );
	}

	public function test_bandmate_manages_the_profile_but_not_the_money(): void {
		$band = $this->band();

		$this->assertTrue( ec_can_manage_artist( $band['bandmate'], $band['artist'] ), 'The bandmate still edits the profile and shows.' );
		$this->assertFalse( ec_can_manage_artist_finances( $band['bandmate'], $band['artist'] ) );
		$this->assertSame( array(), ec_get_artist_finance_ids_for_user( $band['bandmate'] ) );
		$this->assertSame( array(), ec_get_manageable_shop_artist_sellers( $band['bandmate'] ), 'The artist is not the bandmate\'s Shop seller.' );

		$this->assertTrue( ec_can_manage_artist_finances( $band['owner'], $band['artist'] ) );
		$this->assertSame( array( $band['artist'] ), ec_get_artist_finance_ids_for_user( $band['owner'] ) );
		$this->assertSame( array( $band['artist'] ), array_column( ec_get_manageable_shop_artist_sellers( $band['owner'] ), 'id' ) );

		$admin = $this->create_admin_user( 'admin' );
		$this->assertTrue( ec_can_manage_artist_finances( $admin, $band['artist'] ), 'Network administrators always may.' );

		$outsider = (int) self::factory()->user->create();
		$this->assertFalse( ec_can_manage_artist_finances( $outsider, $band['artist'] ) );
	}

	public function test_roster_reports_finance_access_for_each_member_and_the_viewer(): void {
		$band    = $this->band();
		$ability = wp_get_ability( 'extrachill/artist-get-roster' );

		// The roster runs on the Artist site, where the profile lives.
		switch_to_blog( $this->artist_blog_id() );
		try {
			wp_set_current_user( $band['bandmate'] );
			$roster = $ability->execute( array( 'id' => $band['artist'] ) );
			wp_set_current_user( $band['owner'] );
			$owner_roster = $ability->execute( array( 'id' => $band['artist'] ) );
		} finally {
			restore_current_blog();
		}

		$this->assertIsArray( $roster, is_wp_error( $roster ) ? $roster->get_error_code() : '' );
		$this->assertFalse( $roster['can_manage_finances'] );
		$access = array_column( $roster['members'], 'finance_access', 'id' );
		$this->assertTrue( $access[ $band['owner'] ] );
		$this->assertFalse( $access[ $band['bandmate'] ] );

		$this->assertIsArray( $owner_roster, is_wp_error( $owner_roster ) ? $owner_roster->get_error_code() : '' );
		$this->assertTrue( $owner_roster['can_manage_finances'] );
	}

	public function test_only_finance_capable_members_can_give_finance_access(): void {
		$band    = $this->band();
		$ability = wp_get_ability( 'extrachill/artist-set-member-finance-access' );
		$give    = array(
			'id'             => $band['artist'],
			'user_id'        => $band['bandmate'],
			'finance_access' => true,
		);

		// The bandmate cannot give themselves finance access.
		wp_set_current_user( $band['bandmate'] );
		$this->assertFalse( $ability->check_permissions( $give ) );
		$this->assertSame( 'ability_invalid_permissions', $ability->execute( $give )->get_error_code() );
		$this->assertSame( 'artist_access_denied', extrachill_artist_platform_ability_artist_set_member_finance_access( $give )->get_error_code() );
		$this->assertFalse( ec_can_manage_artist_finances( $band['bandmate'], $band['artist'] ) );

		// The owner gives it; the bandmate now manages the money.
		wp_set_current_user( $band['owner'] );
		$this->assertTrue( $ability->check_permissions( $give ) );
		$this->assertSame( $give, $ability->execute( $give ) );
		$this->assertTrue( ec_can_manage_artist_finances( $band['bandmate'], $band['artist'] ) );

		// And can take it away again.
		$take = array_merge( $give, array( 'finance_access' => false ) );
		$this->assertSame( $take, $ability->execute( $take ) );
		$this->assertFalse( ec_can_manage_artist_finances( $band['bandmate'], $band['artist'] ) );
		$this->assertTrue( ec_can_manage_artist( $band['bandmate'], $band['artist'] ), 'Removing finance access keeps them a profile manager.' );
	}

	public function test_the_last_member_with_finance_access_keeps_it(): void {
		$band = $this->band();
		wp_set_current_user( $band['owner'] );
		$result = wp_get_ability( 'extrachill/artist-set-member-finance-access' )->execute(
			array(
				'id'             => $band['artist'],
				'user_id'        => $band['owner'],
				'finance_access' => false,
			)
		);
		$this->assertSame( 'artist_last_finance_member', $result->get_error_code() );
		$this->assertTrue( ec_can_manage_artist_finances( $band['owner'], $band['artist'] ) );
	}
}
