<?php
/**
 * A managed artist with a Link Page created through the real runtime, and a
 * record of the hooks its lifecycle fires.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/LinkPageStorageFixtures.php';

use ExtraChillArtistPlatform\Artist_Link_Pages;

/**
 * Shared by the artist Link Page save and lifecycle tests.
 */
trait ArtistLinkPageLifecycle {
	use LinkPageStorageFixtures;

	/**
	 * Hooks fired once a page exists.
	 *
	 * @var string[]
	 */
	private array $creation_hooks = array( 'ec_link_page_created', 'ec_owned_link_page_created' );

	/**
	 * Hooks fired by a completed composed save.
	 *
	 * @var string[]
	 */
	private array $save_hooks = array( 'ec_link_page_save', 'ec_link_page_persistence_saved' );

	/**
	 * Stored social links.
	 *
	 * @var string
	 */
	private string $socials_key = '_link_page_social_links';

	/**
	 * The artist who owns the page.
	 *
	 * @var int
	 */
	private int $artist_id;

	/**
	 * The artist's Link Page.
	 *
	 * @var int
	 */
	private int $page_id;

	/**
	 * Watched actions in order, as [hook, blog ID, post ID].
	 *
	 * @var array[]
	 */
	private array $actions = array();

	/** Create the artist and page, watching the hooks from the start. */
	private function create_artist_with_link_page(): void {
		$this->use_separate_link_page_storage();
		$this->artist_id = $this->create_managed_artist( 'Combined Artist' );
		wp_update_post(
			array(
				'ID'           => $this->artist_id,
				'post_excerpt' => 'Combined artist excerpt.',
			)
		);
		foreach ( array_merge( $this->creation_hooks, $this->save_hooks, array( 'extrachill_cache_purge_post' ) ) as $hook ) {
			$this->ec_inject_filter(
				$hook,
				function ( $page_id ) use ( $hook ) {
					$this->actions[] = array( $hook, get_current_blog_id(), (int) $page_id );
				},
				PHP_INT_MIN
			);
		}
		$page_id = ec_create_link_page( $this->artist_id );
		$this->assertNotWPError( $page_id );
		$this->page_id = (int) $page_id;
	}

	/**
	 * Watched hooks fired by a callback, limited to some hooks.
	 *
	 * @param callable $callback Callback.
	 * @param string[] $hooks    Hooks to keep.
	 */
	private function hooks_fired_by( callable $callback, array $hooks ): array {
		$offset = count( $this->actions );
		$callback();
		return array_values( array_intersect( array_column( array_slice( $this->actions, $offset ), 0 ), $hooks ) );
	}

	/**
	 * Distinct cache purges fired by a callback, as [blog ID, post ID].
	 *
	 * @param callable $callback Callback.
	 */
	private function purges_by( callable $callback ): array {
		$offset = count( $this->actions );
		$callback();
		$purges = array();
		foreach ( array_slice( $this->actions, $offset ) as $action ) {
			if ( 'extrachill_cache_purge_post' === $action[0] ) {
				$purges[] = array( $action[1], $action[2] );
			}
		}
		return array_values( array_unique( $purges, SORT_REGULAR ) );
	}

	/** The artist's owner reference. */
	private function reference(): string {
		return (string) Artist_Link_Pages::owner_reference( $this->artist_id );
	}

	/** The only page and site a save may lock or purge. */
	private function stored_page(): array {
		return array( array( $this->storage_blog_id, $this->page_id ) );
	}

	/**
	 * Read the page's stored meta.
	 *
	 * @param string $meta_key Meta key.
	 * @return mixed
	 */
	private function stored( string $meta_key ) {
		return $this->on_storage( fn() => get_post_meta( $this->page_id, $meta_key, true ) );
	}

	/**
	 * One Instagram link.
	 *
	 * @param string $url URL.
	 */
	private function social( string $url ): array {
		return array(
			array(
				'type' => 'instagram',
				'url'  => $url,
			),
		);
	}

	/**
	 * One section with one link.
	 *
	 * @param string $text Link text.
	 */
	private function links( string $text ): array {
		return array(
			array(
				'section_title' => 'Listen',
				'links'         => array(
					array(
						'link_text' => $text,
						'link_url'  => 'https://example.com/song',
					),
				),
			),
		);
	}

	/**
	 * Save the artist's social links through the ability.
	 *
	 * @param string $url URL.
	 * @return array|WP_Error
	 */
	private function save_socials( string $url ) {
		return extrachill_artist_platform_ability_save_social_links(
			array(
				'artist_id'    => $this->artist_id,
				'social_links' => $this->social( $url ),
			)
		);
	}

	/**
	 * Rename the artist through the ability.
	 *
	 * @param string $name  Name.
	 * @param array  $input More ability input.
	 * @return array|WP_Error
	 */
	private function rename_artist( string $name, array $input = array() ) {
		return extrachill_artist_platform_ability_update_artist(
			array(
				'artist_id' => $this->artist_id,
				'name'      => $name,
			) + $input
		);
	}

	/**
	 * Create a real image file and attachment on one site.
	 *
	 * @param int $blog_id Site ID.
	 */
	private function create_image( int $blog_id ): int {
		return ec_with_blog(
			$blog_id,
			function () {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- 1x1 PNG.
				$upload = wp_upload_bits( 'portrait.png', null, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=' ) );
				$this->assertFalse( $upload['error'] );
				return (int) self::factory()->attachment->create_object( $upload['file'], 0, array( 'post_mime_type' => 'image/png' ) );
			}
		);
	}

	/**
	 * Record the page lock held at each write of a post meta key, as distinct
	 * [blog ID, page ID] pairs.
	 *
	 * @param string $meta_key Meta key.
	 */
	private function watch_lock_at_write( string $meta_key ): stdClass {
		$seen        = new stdClass();
		$seen->locks = array();
		$this->ec_inject_filter(
			'update_post_metadata',
			static function ( $check, $object_id, $key ) use ( $meta_key, $seen ) {
				$scope = $GLOBALS['ec_link_page_lock_scope'] ?? array();
				$lock  = array( $scope['blog_id'] ?? 0, $scope['link_page_id'] ?? 0 );
				if ( $key === $meta_key && ! in_array( $lock, $seen->locks, true ) ) {
					$seen->locks[] = $lock;
				}
				return $check;
			},
			1
		);
		return $seen;
	}
}
