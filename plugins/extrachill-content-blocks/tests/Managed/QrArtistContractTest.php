<?php
/**
 * QR generator artist labels use the Artist Platform contract.
 *
 * @package ExtraChillContentBlocks
 */

use ExtraChill\Users\Teams\TeamMembershipRepository;

require_once dirname( __DIR__ ) . '/support/NetworkSites.php';

final class QrArtistContractTest extends WP_UnitTestCase {
	use NetworkSites;

	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::create_network_site( 'community' );
		self::create_network_site( 'artist' );
	}

	public static function tear_down_after_class() {
		self::remove_network_sites();
		parent::tear_down_after_class();
	}

	public function tear_down() {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		parent::tear_down();
	}

	public function test_artist_team_label_comes_from_contract_identity(): void {
		switch_to_blog( (int) ec_get_blog_id( 'artist' ) );
		register_post_type( 'artist_profile', array( 'public' => true ) );
		$artist_id = self::factory()->post->create(
			array(
				'import_id'  => 4242,
				'post_type'  => 'artist_profile',
				'post_title' => 'The Band',
			)
		);
		restore_current_blog();
		// The same ID on this site must not supply the label.
		self::factory()->post->create(
			array(
				'import_id'  => $artist_id,
				'post_title' => 'Wrong Site',
			)
		);

		$user_id    = self::factory()->user->create();
		$repository = new TeamMembershipRepository();
		$this->assertSame( 1, $repository->insert( 'artist', $repository->new_row( 'artist', $artist_id, $user_id, true, 0 ) ) );

		$page_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<!-- wp:extrachill/qr-code-generator /-->',
			)
		);
		$this->go_to( get_permalink( $page_id ) );
		wp_set_current_user( $user_id );
		$blog_id = get_current_blog_id();

		$markup = new WP_HTML_Tag_Processor( do_blocks( get_post( $page_id )->post_content ) );
		$this->assertTrue( $markup->next_tag( array( 'tag_name' => 'div' ) ) && $markup->next_tag( array( 'tag_name' => 'div' ) ) );
		$config = json_decode( (string) $markup->get_attribute( 'data-config' ), true );

		$this->assertTrue( $config['loggedIn'] );
		$this->assertSame(
			array(
				array(
					'type' => 'artist',
					'id'   => $artist_id,
					'name' => 'The Band',
				),
			),
			$config['teams']
		);
		$this->assertSame( $blog_id, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
	}
}
