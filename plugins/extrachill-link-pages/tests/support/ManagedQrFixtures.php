<?php
/**
 * Team-owned Short Links on real storage, team membership and analytics.
 *
 * @package ExtraChillLinkPages
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

/**
 * Signed-in work runs from the main site, as the dashboard does; visits are
 * requests to the Link Pages site.
 */
trait ManagedQrFixtures {

	/** Install the network team and click tables before the per-test transactions. */
	public static function wpSetUpBeforeClass(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- core test library hook.
		extrachill_users_install_teams_table();
		extrachill_analytics_link_page_create_table();
	}

	/** Leave the Link Pages site: every call must reach storage by itself. */
	public function set_up(): void {
		parent::set_up();
		$this->route_to( $this->main_site() );
	}

	/** Every call must hand back the site it was made from. */
	protected function assert_post_conditions(): void {
		$this->assertSame( $this->main_site(), get_current_blog_id() );
		$this->assertSame( array(), $GLOBALS['_wp_switched_stack'] );
		parent::assert_post_conditions();
	}

	private function main_site(): int {
		return (int) ec_get_blog_id( 'main' );
	}

	private function link_site(): int {
		return (int) ec_get_blog_id( 'link_pages' );
	}

	/** Create a user with an active membership on a team. */
	private function create_member( string $type, int $team_id ): int {
		$user_id = (int) self::factory()->user->create();
		$this->join_team( $user_id, $type, $team_id );
		return $user_id;
	}

	/** Give a user an active membership on a team. */
	private function join_team( int $user_id, string $type, int $team_id ): void {
		$teams = new TeamMembershipRepository();
		$this->assertSame( 1, $teams->insert( $type, $teams->new_row( $type, $team_id, $user_id, true, $user_id ) ) );
	}

	/** Revoke a membership. */
	private function revoke_member( string $type, int $team_id, int $user_id ): void {
		$this->assertSame( 1, ( new TeamMembershipRepository() )->mutate( $type, $team_id, $user_id, 1, null, true, $user_id ) );
	}

	/** Make a user an Extra Chill supporter, or stop being one. */
	private function set_supporter( int $user_id, bool $supporter ): void {
		if ( $supporter ) {
			update_user_meta( $user_id, 'extrachill_lifetime_membership', '1' );
		} else {
			delete_user_meta( $user_id, 'extrachill_lifetime_membership' );
		}
	}

	/** Run an operation that must succeed. */
	private function run_operation( string $operation, array $input = array() ): array {
		$result = ec_managed_qr_execute( $operation, $input );
		$this->assertNotWPError( $result, $operation );
		return $result;
	}

	/** Run an operation that must fail, and check its error code. */
	private function assert_refused( string $code, string $operation, array $input, string $message = '' ): WP_Error {
		$result = ec_managed_qr_execute( $operation, $input );
		$this->assertWPError( $result, $message );
		$this->assertSame( $code, $result->get_error_code(), $message );
		return $result;
	}

	/** Open extrachill.link/q/<code> and return the redirect sent, as [url, status]. */
	private function visit( string $code, $src = null ): array {
		$query = null === $src ? array() : array( 'src' => $src );
		$_GET  = $query;
		$this->route_to( $this->link_site() );
		ec_register_managed_qr_codes();
		$this->request( add_query_arg( $query, '/q/' . $code ) );
		ec_resolve_link_page_public_query();
		$this->route_to( $this->main_site() );
		$_GET = array();
		$this->assertNotNull( $this->redirect, 'The visit redirects.' );
		return array_slice( $this->redirect, 0, 2 );
	}

	/** Stored daily hits, as "post ID|URL|label" => count. */
	private function hits(): array {
		global $wpdb;
		$hits = array();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY click_id', extrachill_analytics_link_page_storage_clicks_table() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the stored rows are the subject.
		foreach ( $rows as $row ) {
			$hits[ $row['link_page_id'] . '|' . $row['link_url'] . '|' . $row['link_text'] ] = (int) $row['click_count'];
		}
		return $hits;
	}

	/** Every post stored on a site. */
	private function posts_on( int $blog_id ): array {
		return ec_with_blog( $blog_id, fn() => $this->stored_posts() );
	}

	/** Store the live printed code (post 13763), created before source attribution. */
	private function create_legacy_code( string $destination ): int {
		return ec_with_blog(
			$this->link_site(),
			function () use ( $destination ) {
				ec_register_managed_qr_codes();
				return $this->create_post(
					13763,
					'ec_qr_code',
					array(
						'post_name'  => '78fb35cdefdd',
						'post_title' => 'Live',
						'meta_input' => array(
							'team_type'   => 'artist',
							'team_id'     => 12186,
							'destination' => $destination,
							'logo'        => '',
						),
					)
				);
			}
		);
	}
}
