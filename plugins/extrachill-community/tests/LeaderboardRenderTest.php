<?php
/**
 * Server-rendered leaderboard payload.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Renders the block for a visitor with real ranked members. */
class LeaderboardRenderTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;
	use MemberFixtures;

	/** Visitors get the first page inline, escaped for the attribute. */
	public function test_anonymous_render_embeds_the_first_page_safely(): void {
		global $wpdb;
		$name = '</script><visitor>';
		$top  = $this->member( 'Top Member' );
		// Written directly: core strips markup from display names on save.
		$wpdb->update( $wpdb->users, array( 'display_name' => $name ), array( 'ID' => $top ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Rolled back with the test.
		clean_user_cache( $top );
		update_user_meta( $top, 'extrachill_total_points', 1000000 );
		foreach ( self::factory()->user->create_many( 25 ) as $user_id ) {
			update_user_meta( $user_id, 'extrachill_total_points', 5 );
		}
		wp_set_current_user( 0 );

		$html = $this->render_block_template( 'leaderboard' );

		$this->assertSame( 1, preg_match( '/data-initial="([^"]+)"/', $html, $matches ) );
		$data = json_decode( html_entity_decode( $matches[1], ENT_QUOTES ), true );
		$this->assertSame( $name, $data['items'][0]['display_name'] );
		$this->assertCount( 25, $data['items'] );
		$this->assertSame( 1, $data['pagination']['page'] );
		$this->assertSame( 25, $data['pagination']['per_page'] );
		$this->assertSame( 2, $data['pagination']['total_pages'] );
		$this->assertStringNotContainsString( '<visitor>', $html );
	}
}
