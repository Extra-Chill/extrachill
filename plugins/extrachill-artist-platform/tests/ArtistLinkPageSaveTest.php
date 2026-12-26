<?php
/**
 * Saving an artist's Link Page on the real Link Pages runtime: composed saves,
 * abilities, rollback, locks, caller sites and identity pushes.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';
require_once __DIR__ . '/support/ArtistLinkPageLifecycle.php';

use ExtraChillArtistPlatform\Artist_Link_Pages;

final class ArtistLinkPageSaveTest extends EC_Artist_Platform_TestCase {
	use ArtistLinkPageLifecycle;

	/** @var bool The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	protected function setUp(): void {
		parent::setUp();
		$this->create_artist_with_link_page();
	}

	protected function tearDown(): void {
		Artist_Link_Pages::flush_refreshes();
		$this->assertArrayNotHasKey( 'ec_link_page_lock_scope', $GLOBALS );
		parent::tearDown();
	}

	public function test_composed_save_writes_artist_fields_under_the_page_lock(): void {
		$image_id = $this->create_image( $this->storage_blog_id );
		$lock     = $this->watch_lock_at_write( $this->socials_key );
		$saved    = null;
		$hooks    = $this->hooks_fired_by(
			function () use ( $image_id, &$saved ) {
				$saved = ec_save_link_page(
					$this->reference(),
					array(
						'bio'                    => 'Updated bio',
						'links'                  => $this->links( 'Song' ),
						'css_vars'               => array( '--link-page-text-color' => '#abcdef' ),
						'subscribe_display_mode' => 'inline_form',
						'social_icons'           => $this->social( 'https://instagram.com/example' ),
						'profile_image_id'       => $image_id,
					)
				);
			},
			$this->save_hooks
		);

		$this->assertNotWPError( $saved );
		$this->assertSame( $this->save_hooks, array_slice( $hooks, -2 ), 'The save completes after its owner fields; the nested social write announces itself first.' );
		$this->assertSame( 'Updated bio', $saved['bio'] );
		$this->assertSame( 'Updated bio', $this->stored( '_link_page_bio_text' ) );
		$this->assertSame( 'inline_form', $this->stored( '_link_page_subscribe_display_mode' ) );
		$this->assertSame( 'https://instagram.com/example', $this->stored( $this->socials_key )[0]['url'] );
		$this->assertSame( $image_id, ec_read_link_page_persistence( $this->page_id )['profile_image_id'] );
		$this->assertSame( $this->stored_page(), $lock->locks );
		$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
	}

	public function test_each_ability_saves_its_part_and_purges_the_stored_page(): void {
		$artist = array( 'artist_id' => $this->artist_id );
		$saves  = array(
			'links'    => fn() => extrachill_artist_platform_ability_save_link_page_links( $artist + array( 'links' => $this->links( 'Song updated' ) ) ),
			'styles'   => fn() => extrachill_artist_platform_ability_save_link_page_styles( $artist + array( 'css_vars' => array( '--link-page-text-color' => '#fedcba' ) ) ),
			'settings' => fn() => extrachill_artist_platform_ability_save_link_page_settings( $artist + array( 'bio' => 'Ability bio' ) ),
			'socials'  => fn() => $this->save_socials( 'https://instagram.com/example' ),
		);
		foreach ( $saves as $part => $save ) {
			$result = null;
			$purges = $this->purges_by(
				static function () use ( $save, &$result ) {
					$result = $save();
				}
			);
			$this->assertNotWPError( $result, $part );
			$this->assertSame( $this->stored_page(), $purges, $part );
		}
		$stored = ec_read_link_page_persistence( $this->page_id );
		$this->assertSame( 'Song updated', $stored['links'][0]['links'][0]['link_text'] );
		$this->assertSame( '#fedcba', $stored['css_vars']['--link-page-text-color'] );
		$this->assertSame( 'Ability bio', $stored['bio'] );
		$this->assertCount( 1, $this->stored( $this->socials_key ) );
	}

	/** Guards extrachill-artist-platform#224 and #225. */
	public function test_only_a_strict_allow_empty_clears_the_links(): void {
		$save = fn( array $input ) => extrachill_artist_platform_ability_save_link_page_links( array( 'artist_id' => $this->artist_id ) + $input );
		$this->assertNotWPError( $save( array( 'links' => $this->links( 'Song' ) ) ) );
		$before = $this->stored( '_link_page_links' );
		$this->assertSame( 1, ec_link_page_links_count( $before ) );

		foreach ( array( array(), array( 'allow_empty' => 1 ) ) as $input ) {
			$refused = $save( array( 'links' => array() ) + $input );
			$this->assertWPError( $refused );
			$this->assertSame( 'link_page_refuses_silent_empty', $refused->get_error_code() );
			$this->assertSame( $before, $this->stored( '_link_page_links' ) );
		}
		$cleared = $save(
			array(
				'links'       => array(),
				'allow_empty' => true,
			)
		);
		$this->assertNotWPError( $cleared );
		$this->assertSame( array(), $cleared['links'] );
		$this->assertSame( 0, ec_link_page_links_count( $this->stored( '_link_page_links' ) ) );
	}

	public function test_failed_owner_write_rolls_back_before_the_next_save_wins(): void {
		$lock = $this->watch_lock_at_write( $this->socials_key );
		$this->fail_meta_updates( 'post', 1, $this->socials_key );
		$offset = count( $this->actions );
		$failed = ec_save_link_page(
			$this->reference(),
			array(
				'bio'                    => 'Updated bio',
				'subscribe_display_mode' => 'inline_form',
				'social_icons'           => $this->social( 'https://instagram.com/failed' ),
			)
		);
		$this->assertWPError( $failed );
		$this->assertSame( $this->stored_page(), $lock->locks, 'The failing write holds the page lock.' );
		$this->assertNotContains( 'ec_link_page_save', array_column( array_slice( $this->actions, $offset ), 0 ), 'A failed save never completes.' );
		$this->assertSame( 'Combined artist excerpt.', $this->stored( '_link_page_bio_text' ) );
		$this->assertSame( '', $this->stored( '_link_page_subscribe_display_mode' ) );
		$this->assertEmpty( $this->stored( $this->socials_key ) );

		$this->assertNotWPError( $this->save_socials( 'https://instagram.com/authoritative' ) );
		$this->assertSame( 'https://instagram.com/authoritative', $this->stored( $this->socials_key )[0]['url'] );
	}

	public function test_a_save_refuses_a_held_page_lock_and_succeeds_after_release(): void {
		$this->assertNotWPError( ec_save_link_page( $this->reference(), array( 'bio' => 'First save' ) ) );

		// Another request holds the lock.
		$held = true;
		$this->ec_inject_filter(
			'query',
			static function ( $query ) use ( &$held ) {
				return $held && preg_match( '/^\s*SELECT GET_LOCK\(/', $query ) ? 'SELECT 0' : $query;
			},
			1
		);
		$this->assertWPError( ec_save_link_page( $this->reference(), array( 'bio' => 'Blocked save' ) ) );
		$this->assertWPError( $this->save_socials( 'https://instagram.com/blocked' ) );
		$this->assertSame( 'First save', $this->stored( '_link_page_bio_text' ) );
		$this->assertEmpty( $this->stored( $this->socials_key ) );

		$held = false;
		$this->assertNotWPError( ec_save_link_page( $this->reference(), array( 'bio' => 'Second save' ) ) );
		$this->assertSame( 'Second save', $this->stored( '_link_page_bio_text' ) );
	}

	public function test_artist_mutations_and_page_saves_refuse_to_interleave(): void {
		$refused   = $this->on_storage(
			fn() => ec_with_link_page_lock_scope(
				$this->page_id,
				fn() => array( $this->save_socials( 'https://instagram.com/blocked' ), $this->rename_artist( 'Blocked rename' ) ),
				'combined'
			)
		);
		$refused[] = Artist_Link_Pages::with_link_page_lock(
			$this->artist_id,
			fn() => ec_save_link_page( $this->reference(), array( 'bio' => 'Blocked save' ) )
		);
		foreach ( $refused as $error ) {
			$this->assertWPError( $error );
			$this->assertSame( 'link_page_lock_scope_conflict', $error->get_error_code() );
		}
		$this->assertSame( 'Combined Artist', get_post_field( 'post_title', $this->artist_id ) );
		$this->assertEmpty( $this->stored( $this->socials_key ) );
		$this->assertSame( 'Combined artist excerpt.', $this->stored( '_link_page_bio_text' ) );

		$this->assertNotWPError( $this->save_socials( 'https://instagram.com/after' ) );
		$this->assertNotWPError( $this->rename_artist( 'Renamed after release' ) );
		$this->assertNotWPError( ec_save_link_page( $this->reference(), array( 'bio' => 'Saved after release' ) ) );
		$this->assertSame( 'https://instagram.com/after', $this->stored( $this->socials_key )[0]['url'] );
		$this->assertSame( 'Renamed after release', get_post_field( 'post_title', $this->artist_id ) );
		$this->assertSame( 'Saved after release', $this->stored( '_link_page_bio_text' ) );
	}

	/**
	 * @dataProvider caller_sites
	 *
	 * @param string $caller Site key the save starts on.
	 */
	public function test_mutations_lock_and_purge_on_storage_from_any_site( string $caller ): void {
		$caller_id = (int) ec_get_blog_id( $caller );
		$lock      = $this->watch_lock_at_write( $this->socials_key );
		switch_to_blog( $caller_id );
		try {
			$stack  = $GLOBALS['_wp_switched_stack'];
			$result = null;
			$social = function ( string $url ) use ( &$result ) {
				return $this->purges_by(
					function () use ( $url, &$result ) {
						$result = $this->save_socials( $url );
					}
				);
			};
			$this->assertSame( $this->stored_page(), $social( 'https://instagram.com/cross' ) );
			$this->assertNotWPError( $result );
			$this->assertSame( $this->stored_page(), $lock->locks );

			$this->fail_meta_updates( 'post', 1, $this->socials_key );
			$this->assertSame( array(), $social( 'https://instagram.com/failed' ) );
			$this->assertWPError( $result );

			$this->assertNotWPError( $this->rename_artist( 'Cross-site rename' ) );
			$this->assertSame( $caller_id, get_current_blog_id() );
			$this->assertSame( $stack, $GLOBALS['_wp_switched_stack'] );
		} finally {
			restore_current_blog();
		}
		$this->assertSame( 'https://instagram.com/cross', $this->stored( $this->socials_key )[0]['url'] );
		$this->assertSame( 'Cross-site rename', get_post_field( 'post_title', $this->artist_id ) );
	}

	/** Sites a save may start on: neither artist nor storage, and each of those. */
	public static function caller_sites(): array {
		return array(
			'main site'    => array( 'main' ),
			'artist site'  => array( 'artist' ),
			'storage site' => array( 'events' ),
		);
	}

	/** Settings and styles responses must equal the next read (stale aliases in old metadata). */
	public function test_save_responses_match_a_fresh_read_from_every_site(): void {
		$image_id = $this->create_image( $this->storage_blog_id );
		$artist   = array( 'artist_id' => $this->artist_id );
		$this->on_storage(
			fn() => update_post_meta(
				$this->page_id,
				'_link_page_custom_css_vars',
				array(
					'_link_page_profile_img_shape'     => 'circle',
					'--link-page-profile-img-shape'    => 'rectangle',
					'--link-page-background-image-url' => '',
					'--link-page-text-color'           => '#123456',
				)
			)
		);
		$settings = extrachill_artist_platform_ability_save_link_page_settings(
			$artist + array(
				'settings'            => array( 'profile_image_shape' => 'square' ),
				'background_image_id' => $image_id,
			)
		);
		$this->assertNotWPError( $settings );
		$this->assertEquals( ec_read_link_page( $this->reference() ), $settings );

		foreach ( array( $this->artist_blog_id(), $this->main_blog_id(), $this->storage_blog_id ) as $caller ) {
			ec_with_blog(
				$caller,
				function () use ( $artist, $caller ) {
					$styles = extrachill_artist_platform_ability_save_link_page_styles( $artist + array( 'css_vars' => array( '--link-page-button-radius' => '12px' ) ) );
					$this->assertNotWPError( $styles );
					$this->assertEquals( ec_read_link_page( $this->reference() ), $styles );
					// The response expands stored font names to font stacks.
					$fonts = array_flip( array( '--link-page-title-font-family', '--link-page-body-font-family' ) );
					$this->assertSame(
						array_diff_key( ec_read_link_page_persistence( $this->page_id )['css_vars'], $fonts ),
						array_diff_key( $styles['css_vars'], $fonts )
					);
					$this->assertNotSame( '', $styles['background_image_url'] );
					$this->assertSame( $styles['background_image_url'], $styles['css_vars']['--link-page-background-image-url'] );
					$this->assertSame( 'square', $styles['profile_img_shape'] );
					$this->assertSame( 'square', $styles['css_vars']['_link_page_profile_img_shape'] );
					$this->assertSame( 'square', $styles['css_vars']['--link-page-profile-img-shape'] );
					$this->assertSame( '#123456', $styles['css_vars']['--link-page-text-color'] );
					$this->assertSame( '12px', $styles['css_vars']['--link-page-button-radius'] );
					$this->assertSame( $caller, get_current_blog_id() );
				}
			);
		}

		$removed = extrachill_artist_platform_ability_save_link_page_settings(
			$artist + array(
				'background_image_id' => 0,
				'settings'            => array( 'profile_image_shape' => 'rectangle' ),
			)
		);
		$this->assertNotWPError( $removed );
		$this->assertEquals( ec_read_link_page( $this->reference() ), $removed );
		$this->assertSame( '', $removed['background_image_url'] );
		$this->assertSame( '', $removed['css_vars']['--link-page-background-image-url'] );
		$this->assertSame( 'rectangle', $removed['profile_img_shape'] );
		$this->assertSame( 'rectangle', $removed['css_vars']['_link_page_profile_img_shape'] );
	}

	/** Every save path pushes the schema identity once and leaves page content alone. */
	public function test_each_artist_save_pushes_identity_once_and_keeps_page_content(): void {
		$image_id = $this->create_image( $this->storage_blog_id );
		$own      = array(
			'display_title'    => 'Page title',
			'bio'              => "Page bio.\n\nSecond paragraph.",
			'profile_image_id' => $image_id,
		);
		$this->assertNotWPError( ec_artist_save_link_page_fields( $this->page_id, $own ) );
		set_post_thumbnail( $this->artist_id, $this->create_image( $this->artist_blog_id() ) );

		$failures = array();
		$pushes   = 0;
		$this->ec_inject_filter(
			'ec_artist_link_page_identity_push_failed',
			static function ( $artist_id, $error, $context ) use ( &$failures ) {
				$failures[] = $context . ': ' . $error->get_error_code();
			}
		);
		// The push reads the artist's profile URL while it holds the page lock.
		$this->ec_inject_filter(
			'post_type_link',
			static function ( $link ) use ( &$pushes ) {
				$pushes += empty( $GLOBALS['ec_link_page_lock_scope'] ) ? 0 : 1;
				return $link;
			}
		);
		$rename = fn( string $name ) => wp_update_post(
			array(
				'ID'           => $this->artist_id,
				'post_title'   => $name,
				'post_excerpt' => 'New artist excerpt.',
				'post_content' => 'New artist content.',
			),
			true
		);
		$saves  = array(
			'ability'        => fn() => $this->rename_artist( 'Ability rename', array( 'profile_image_id' => 0 ) ),
			'profile editor' => fn() => ec_handle_artist_profile_save( $this->artist_id, array( 'post_title' => 'Profile editor rename' ) ),
			'classic editor' => static fn() => $rename( 'Classic editor rename' ),
			'Link Page save' => fn() => ec_save_link_page( $this->reference(), array( 'bio' => 'Updated page bio' ) ),
		);
		foreach ( $saves as $path => $save ) {
			$pushes = 0;
			$result = $save();
			Artist_Link_Pages::flush_refreshes();
			$this->assertNotWPError( $result, $path );
			$this->assertNotFalse( $result, $path );
			$this->assertSame( array(), $failures, $path );
			$this->assertSame( 1, $pushes, $path );
			$page = ec_read_link_page_persistence( $this->page_id );
			if ( 'Link Page save' === $path ) {
				$own['bio'] = 'Updated page bio';
			}
			foreach ( $own as $field => $value ) {
				$this->assertSame( $value, $page[ $field ], "$path: $field" );
			}
		}
		$this->assertSame( 'Classic editor rename', get_post_field( 'post_title', $this->artist_id ) );
	}
}
