<?php
/**
 * QR page ad opt-in tests, through the filter the ads code applies.
 *
 * @package ExtraChillContentBlocks
 */

final class QrCodeAdsTest extends WP_UnitTestCase {

	private int $qr_page;
	private int $other_page;

	public function set_up() {
		parent::set_up();
		$this->qr_page    = $this->create_page( '<!-- wp:extrachill/qr-code-generator /-->' );
		$this->other_page = $this->create_page( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' );
	}

	private function create_page( string $content ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => $content,
			)
		);
	}

	private function allows_ads( bool $allowed, int $post_id ): bool {
		return apply_filters( 'extrachill_page_allows_ads', $allowed, $post_id );
	}

	public function test_qr_page_allows_ads_for_logged_out_visitors(): void {
		$this->assertTrue( $this->allows_ads( false, $this->qr_page ) );
	}

	public function test_other_pages_stay_ad_free(): void {
		$this->assertFalse( $this->allows_ads( false, $this->other_page ) );
	}

	public function test_missing_post_stays_ad_free(): void {
		$this->assertFalse( $this->allows_ads( false, 999999 ) );
	}

	public function test_qr_page_is_ad_free_for_logged_in_visitors(): void {
		wp_set_current_user( self::factory()->user->create() );
		$this->assertFalse( $this->allows_ads( false, $this->qr_page ) );
	}

	public function test_existing_opt_ins_are_preserved(): void {
		wp_set_current_user( self::factory()->user->create() );
		$this->assertTrue( $this->allows_ads( true, $this->other_page ) );
	}
}
