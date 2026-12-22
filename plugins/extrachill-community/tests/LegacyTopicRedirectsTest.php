<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/Support/CommunitySiteFixtures.php';

/** Retired mirror topics and sync-era shortlinks redirect to the main-site article. */
class LegacyTopicRedirectsTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	/** Create a main-site post. */
	private function main_post( array $args ): int {
		return ec_with_blog( (int) ec_get_blog_id( 'main' ), static fn(): int => self::factory()->post->create( $args ) );
	}

	/** Load a Community URL and return the redirect targets for it. */
	private function targets( string $path, string $method = 'GET' ): array {
		$this->go_to( 'https://community.extrachill.com' . $path );
		$_SERVER['REQUEST_METHOD'] = $method;
		$targets                   = array( extrachill_community_get_legacy_topic_redirect_url(), extrachill_community_get_legacy_shortlink_redirect_url() );
		$this->assertSame( ec_get_blog_id( 'community' ), get_current_blog_id(), 'The main-site lookup restores Community.' );
		return $targets;
	}

	public function test_redirects_run_before_canonical_and_allow_only_the_main_host(): void {
		$this->assertSame( 9, has_action( 'template_redirect', 'extrachill_community_maybe_redirect_legacy_topic' ) );
		$this->assertSame( 'https://extrachill.com/a/', wp_validate_redirect( 'https://extrachill.com/a/' ) );
		$this->assertSame( '', wp_validate_redirect( 'https://example.com/a/' ) );
	}

	public function test_retired_topic_redirects_to_the_published_article(): void {
		$this->main_post( array( 'post_name' => '40-songs-about-cats' ) );
		$url = 'https://extrachill.com/40-songs-about-cats/';
		$this->assertSame( array( $url, '' ), $this->targets( '/t/40-songs-about-cats/?utm_source=google' ) );
		$this->assertSame( array( $url, 301 ), self::capture_redirect( 'extrachill_community_maybe_redirect_legacy_topic' ) );

		$this->assertSame( array( '', '' ), $this->targets( '/not-a-topic/40-songs-about-cats/' ), 'An unrelated 404 stays a 404.' );
		$this->assertSame( array( '', '' ), $this->targets( '/t/40-songs-about-cats/', 'POST' ) );

		$this->create_topic( $this->create_forum(), array( 'post_title' => '40 Songs About Cats' ) );
		$this->assertSame( array( '', '' ), $this->targets( '/t/40-songs-about-cats/' ), 'A live topic is never redirected.' );
	}

	public function test_main_site_requests_are_never_redirected(): void {
		$this->main_post( array( 'post_name' => 'example-post' ) );
		$this->assertNotSame( '', $this->targets( '/t/example-post/' )[0] );
		switch_to_blog( ec_get_blog_id( 'main' ) );
		$this->assertSame( '', extrachill_community_get_legacy_topic_redirect_url() );
	}

	public function test_draft_is_hidden_and_old_slug_resolves(): void {
		$this->main_post( array( 'post_name' => 'example-post', 'post_status' => 'draft' ) );
		$this->assertSame( array( '', '' ), $this->targets( '/t/example-post/' ) );

		$renamed = $this->main_post( array( 'post_name' => 'old-article-slug' ) );
		ec_with_blog(
			(int) ec_get_blog_id( 'main' ),
			static fn() => wp_update_post( array( 'ID' => $renamed, 'post_name' => 'current-article-slug' ) )
		);
		$this->assertSame( 'https://extrachill.com/current-article-slug/', $this->targets( '/t/old-article-slug/' )[0] );
	}

	public function test_shortlink_resolves_an_article_or_its_attachment(): void {
		$article = $this->main_post( array( 'import_id' => 8445, 'post_name' => 'frederick-the-younger' ) );
		$this->assertSame( 8445, $article );
		$url = 'https://extrachill.com/frederick-the-younger/';
		$this->assertSame( array( '', $url ), $this->targets( '/?p=8445' ) );
		$this->assertSame( array( $url, 301 ), self::capture_redirect( 'extrachill_community_maybe_redirect_legacy_topic' ) );

		set_query_var( 'p', 'not-a-number' );
		$this->assertSame( '', extrachill_community_get_legacy_shortlink_redirect_url() );
		$this->assertSame( '', $this->targets( '/?p=8445', 'POST' )[1] );
		$this->assertSame( '', $this->targets( '/foo/?p=8445' )[1] );

		$this->main_post( array( 'import_id' => 8454, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 8445 ) );
		$this->assertSame( $url, $this->targets( '/?p=8454' )[1] );

		$draft = $this->main_post( array( 'import_id' => 7800, 'post_status' => 'draft' ) );
		$this->main_post( array( 'import_id' => 8455, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => $draft ) );
		$this->assertSame( '', $this->targets( '/?p=8455' )[1], 'An attachment of an unpublished post stays hidden.' );
	}

	public function test_unmatched_and_local_shortlinks_fall_through(): void {
		$this->assertSame( array( '', '' ), $this->targets( '/?p=999999' ) );
		$this->assertTrue( is_404() );
		$this->assertNull( self::capture_redirect( 'extrachill_community_maybe_redirect_legacy_topic' ) );

		foreach ( array( 'publish', 'draft' ) as $offset => $status ) {
			$id = 555 + $offset;
			$this->main_post( array( 'import_id' => $id ) );
			self::factory()->post->create( array( 'import_id' => $id, 'post_status' => $status ) );
			$this->assertSame( '', $this->targets( '/?p=' . $id )[1], "A $status Community post keeps its own ID." );
			$this->assertSame( 'draft' === $status, is_404() );
		}
	}
}
