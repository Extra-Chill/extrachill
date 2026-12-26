<?php
/**
 * An artist's Link Page from creation to deletion on the real Link Pages
 * runtime: seeding, reading, public rendering and forced replacement.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';
require_once __DIR__ . '/support/ArtistLinkPageLifecycle.php';

use ExtraChillArtistPlatform\Artist_Link_Pages;

final class ArtistLinkPageLifecycleTest extends EC_Artist_Platform_TestCase {
	use ArtistLinkPageLifecycle;

	/** @var bool The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	/** @var array The request globals a public request replaces. */
	private array $request = array();

	protected function setUp(): void {
		parent::setUp();
		$this->request = array( $_SERVER, $GLOBALS['wp_query'] ?? null, $GLOBALS['post'] ?? null );
		$this->create_artist_with_link_page();
	}

	protected function tearDown(): void {
		Artist_Link_Pages::flush_refreshes();
		list( $_SERVER, $GLOBALS['wp_query'], $GLOBALS['post'] ) = $this->request;
		parent::tearDown();
	}

	/** Render the public page as the storage site serves it, as [status, HTML]. */
	private function render_public_page(): array {
		return $this->on_storage(
			function () {
				$status = 200;
				$this->ec_inject_filter(
					'status_header',
					static function ( $header, $code ) use ( &$status ) {
						$status = (int) $code;
						return $header;
					}
				);
				$query                 = new WP_Query();
				$query->queried_object = get_post( $this->page_id );
				$GLOBALS['wp_query']   = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored in tearDown().
				ob_start();
				require EXTRACHILL_LINK_PAGES_PLUGIN_DIR . 'templates/single-link-page.php';
				return array( $status, (string) ob_get_clean() );
			}
		);
	}

	public function test_creation_seeds_the_page_and_every_site_resolves_it(): void {
		$this->assertSame( $this->creation_hooks, array_values( array_intersect( array_column( $this->actions, 0 ), $this->creation_hooks ) ) );
		$this->assertSame( $this->page_id, ec_create_link_page( $this->artist_id ), 'Creating again returns the same page.' );

		$other      = $this->create_artist_profile( 'Existing Artist' );
		$other_page = $this->create_stored_link_page( $other, 'existing-artist' );
		foreach ( array( $this->artist_blog_id(), $this->main_blog_id(), $this->storage_blog_id ) as $caller ) {
			ec_with_blog(
				$caller,
				function () use ( $caller, $other, $other_page ) {
					$this->assertSame( $this->page_id, (int) ec_get_link_page_id_for_owner( $this->reference() ) );
					$this->assertSame( $other_page, (int) ec_get_link_page_id_for_owner( Artist_Link_Pages::owner_reference( $other ) ) );
					$stored = ec_read_link_page_persistence( $this->page_id );
					$this->assertSame( $this->page_id, $stored['link_page_id'] );
					$this->assertSame( 'Combined Artist', $stored['display_title'] );
					$this->assertSame( 'Combined artist excerpt.', $stored['bio'] );
					$urls = ec_link_page_public_urls( $this->page_id );
					$this->assertCount( 1, $urls );
					$this->assertStringEndsWith( '/combined-artist/', $urls[0] );
					$this->assertSame( $caller, get_current_blog_id() );
				}
			);
		}
		$read = ec_read_link_page( $this->reference() );
		$this->assertSame( $this->artist_id, (int) $read['artist_id'] );
		$this->assertIsArray( $read['settings'] );
		$this->assertIsArray( $read['links'] );
	}

	public function test_creation_copies_the_artist_title_bio_and_image(): void {
		$content = "First paragraph.\n\nSecond paragraph.";
		$excerpt = "Short bio.\nSecond line.";
		$source  = $this->create_image( $this->artist_blog_id() );
		$cases   = array(
			'Excerpt Artist' => array( $excerpt, $excerpt ),
			'Content Artist' => array( '', $content ),
		);
		foreach ( $cases as $title => list( $stored_excerpt, $bio ) ) {
			$artist = $this->create_artist_profile(
				$title,
				array(
					'post_content' => $content,
					'post_excerpt' => $stored_excerpt,
				)
			);
			set_post_thumbnail( $artist, $source );
			$page = ec_create_link_page( $artist );
			$this->assertNotWPError( $page, $title );

			$stored = ec_read_link_page_persistence( $page );
			$this->assertSame( $title, $stored['display_title'] );
			$this->assertSame( $bio, $stored['bio'], $title );
			$this->on_storage(
				function () use ( $page, $title, $stored, $source ) {
					$this->assertSame( $title, get_post_meta( $page, '_link_page_display_title', true ) );
					$this->assertTrue( wp_attachment_is_image( $stored['profile_image_id'] ), $title );
					$this->assertSame( $this->artist_blog_id() . ':' . $source, get_post_meta( $stored['profile_image_id'], '_ec_source_attachment', true ) );
				}
			);
		}
	}

	public function test_page_without_a_stored_title_shows_its_post_title(): void {
		$this->on_storage(
			function () {
				delete_post_meta( $this->page_id, '_link_page_display_title' );
				wp_update_post(
					array(
						'ID'          => $this->page_id,
						'post_title'  => 'Untouched draft',
						'post_status' => 'draft',
					)
				);
			}
		);
		$this->assertSame( '', $this->stored( '_link_page_display_title' ) );
		$this->assertSame( 'Untouched draft', ec_read_link_page_persistence( $this->page_id )['display_title'] );
	}

	public function test_public_page_renders_the_artist_from_the_stored_snapshot(): void {
		$this->assertNotWPError(
			ec_save_link_page(
				$this->reference(),
				array(
					'links'                  => $this->links( 'Song' ),
					'subscribe_display_mode' => 'inline_form',
				)
			)
		);
		Artist_Link_Pages::flush_refreshes();

		$projection = ec_get_link_page_public_projection( $this->page_id );
		$this->assertNotWPError( $projection );
		$this->assertCount( 2, $projection['seo']['schema'] );
		$this->assertSame( ec_link_page_public_urls( $this->page_id )[0], $projection['seo']['canonical'] );

		$head = array();
		$this->ec_inject_filter(
			'extrachill_artist_link_page_minimal_head',
			static function ( ...$arguments ) use ( &$head ) {
				$head[] = $arguments;
			}
		);
		list( $status, $html ) = $this->render_public_page();
		$this->assertSame( 200, $status );
		$this->assertSame( array( array( $this->page_id, $this->artist_id ) ), $head );
		$this->assertStringContainsString( 'data-extrch-artist-id="' . $this->artist_id . '"', $html );
		$this->assertMatchesRegularExpression( '#extrch-link-page-title[^>]*>\s*Combined Artist\s*</h1>#', $html );
		$this->assertMatchesRegularExpression( '#extrch-link-page-link-text[^>]*>\s*Song\s*</span>#', $html );
		$this->assertStringContainsString( 'extrch-link-page-subscribe-inline-form', $html );
		$this->assertStringContainsString( '<div class="extrch-link-page-bio">Combined artist excerpt.</div>', $html );

		$this->assertNotWPError( ec_save_link_page( $this->reference(), array( 'bio' => 'Tom & <b>Jerry</b>' ) ) );
		$this->assertStringContainsString( '<div class="extrch-link-page-bio">Tom &amp; Jerry</div>', $this->render_public_page()[1] );
		$this->assertNotWPError( ec_save_link_page( $this->reference(), array( 'bio' => '' ) ) );
		$this->assertStringNotContainsString( 'class="extrch-link-page-bio"', $this->render_public_page()[1] );
	}

	public function test_unpublished_and_deleted_owners_render_404(): void {
		global $wpdb;
		$this->assertSame( 200, $this->render_public_page()[0] );

		wp_update_post(
			array(
				'ID'          => $this->artist_id,
				'post_status' => 'draft',
			)
		);
		$projection = ec_get_link_page_public_projection( $this->page_id );
		$this->assertWPError( $projection );
		$this->assertSame( 'link_page_public_owner_unavailable', $projection->get_error_code() );
		$this->assertSame( 404, $this->render_public_page()[0] );

		// A row removed without WordPress hooks still fails closed.
		$wpdb->delete( $wpdb->posts, array( 'ID' => $this->artist_id ) );
		clean_post_cache( $this->artist_id );
		$projection = ec_get_link_page_public_projection( $this->page_id );
		$this->assertWPError( $projection );
		$this->assertSame( 'invalid_link_page_owner_object', $projection->get_error_code() );
		$this->assertSame( 404, $this->render_public_page()[0] );
	}

	public function test_join_redirects_to_the_artist_login(): void {
		$sent = array();
		$this->ec_inject_filter( 'ec_link_page_public_host', static fn() => 'extrachill.link' );
		$this->ec_inject_filter(
			'wp_redirect',
			static function ( $location, $status ) use ( &$sent ) {
				$sent = array( $location, $status );
				throw new RuntimeException( 'redirect' );
			}
		);
		$_SERVER['HTTP_HOST']   = 'extrachill.link';
		$_SERVER['REQUEST_URI'] = '/join/';
		$GLOBALS['wp_query']    = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored in tearDown().
		try {
			$this->on_storage( static fn() => ec_resolve_link_page_public_query() );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'redirect', $exception->getMessage() );
		}
		$this->assertSame( array( ec_get_site_url( 'artist' ) . '/login?from_join=true', 301 ), $sent );
	}

	public function test_forced_creation_replaces_the_page_and_deletion_purges_it(): void {
		$forced = null;
		$hooks  = $this->hooks_fired_by(
			function () use ( &$forced ) {
				$forced = ec_create_link_page( $this->artist_id, true );
			},
			$this->creation_hooks
		);
		$this->assertNotWPError( $forced );
		$this->assertSame( $this->creation_hooks, $hooks );
		$this->assertNotSame( $this->page_id, $forced );
		$this->assertSame( $forced, (int) ec_get_link_page_id_for_owner( $this->reference() ) );
		$this->assertSame( '', $this->stored( EC_LINK_PAGE_OWNER_META_KEY ) );

		$purges = $this->purges_by( fn() => $this->on_storage( static fn() => wp_delete_post( $forced, true ) ) );
		$this->assertSame( array( array( $this->storage_blog_id, $forced ) ), $purges );
		$this->assertSame( 0, (int) ec_get_link_page_id_for_owner( $this->reference() ) );
	}

	public function test_forced_creation_restores_the_page_when_it_cannot_be_detached(): void {
		$this->fail_meta_deletes( 'post', 1, EC_LINK_PAGE_OWNER_META_KEY );
		$forced = null;
		$hooks  = $this->hooks_fired_by(
			function () use ( &$forced ) {
				$forced = ec_create_link_page( $this->artist_id, true );
			},
			array_merge( $this->creation_hooks, $this->save_hooks )
		);
		$this->assertWPError( $forced );
		$this->assertSame( 'link_page_previous_owner_detach_failed', $forced->get_error_code() );
		$this->assertSame( array(), $hooks );
		$this->assertSame( $this->page_id, (int) ec_get_link_page_id_for_owner( $this->reference() ) );
		$pages = $this->on_storage(
			static fn() => get_posts(
				array(
					'post_type'   => ec_link_page_post_type(),
					'post_status' => 'any',
					'numberposts' => -1,
				)
			)
		);
		$this->assertSame( array( 'combined-artist' ), array_column( $pages, 'post_name' ) );
	}
}
