<?php
/**
 * The artist homepage pitch, its live example and its support actions.
 *
 * @package ExtraChillArtistPlatform
 */

require_once __DIR__ . '/support/base-test-case.php';
require_once __DIR__ . '/support/LinkPageStorageFixtures.php';

final class ArtistHomepageTest extends EC_Artist_Platform_TestCase {
	use LinkPageStorageFixtures;

	/** The plugin runs on the artist blog; exercise it there. */
	protected $ec_run_on_artist_blog = true;

	private function render( string $hook, ...$args ): string {
		ob_start();
		do_action( $hook, ...$args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Production hooks named by each test.
		return (string) ob_get_clean();
	}

	/** Offer one artist as the homepage example. */
	private function use_example( int $artist_id ): void {
		$this->ec_inject_filter( 'extrachill_artist_home_example', static fn() => array( 'artist_id' => $artist_id ) );
	}

	public function test_visitors_see_nine_live_features(): void {
		$html = $this->render( 'extrachill_homepage_content' );

		$this->assertStringNotContainsString( 'Coming Soon', $html );
		$this->assertSame( 9, substr_count( $html, 'class="onboarding-card"' ) );
		foreach ( array( 'Link Page', 'Artist Profile', 'Shows', 'Fan Subscribers', 'Artist Shop', 'Team Access', 'Local Scene', 'Extra Chill Coverage', 'Analytics' ) as $title ) {
			$this->assertStringContainsString( "<h4>{$title}</h4>", $html );
		}
	}

	public function test_support_forum_is_the_only_primary_support_action(): void {
		$html = $this->render( 'extrachill_above_artist_grid', array() );

		$this->assertSame( 1, substr_count( $html, 'class="button-primary button-large"' ) );
		$this->assertStringContainsString( 'class="button-primary button-large">Support Forum</a>', $html );
		$this->assertStringContainsString( 'class="button-secondary button-large">Contact</a>', $html );
	}

	/**
	 * Every class the homepage and hero print is a theme utility or is defined in
	 * the plugin's homepage stylesheet. The artist grid and the sections hooked
	 * above it have their own styles.
	 */
	public function test_homepage_classes_are_styled_in_every_state(): void {
		$this->use_separate_link_page_storage();
		$example_id = $this->create_managed_artist( 'Styled Band' );
		$member_id  = get_current_user_id();
		$this->create_stored_link_page( $example_id, 'styled-band' );
		$this->use_example( $example_id );
		remove_all_actions( 'extrachill_above_artist_grid' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local stylesheet.
		preg_match_all( '/\.([a-zA-Z_][a-zA-Z0-9_-]*)/', file_get_contents( dirname( __DIR__ ) . '/assets/css/artist-platform-home.css' ), $css );
		$styled = array_merge(
			array( 'ec-edge-gutter', 'entry-content', 'card', 'button-primary', 'button-secondary', 'button-tertiary', 'button-small', 'button-medium', 'button-large', 'notice', 'notice-success', 'notice-error', 'notice-warning', 'notice-info' ),
			$css[1]
		);

		$hero = $this->render( 'extrachill_artist_home_hero', wp_get_current_user(), true, true, array() );
		$this->assertStringContainsString( 'Create Artist Profile', $hero );
		$pages = array( 'hero for a first artist' => $hero );
		foreach ( array(
			'visitor'   => array( 0, 'artist-home-example' ),
			'no artist' => array( (int) self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'artist-platform-getting-started' ),
			'member'    => array( $member_id, 'artist-platform-dashboard' ),
		) as $state => list( $user_id, $marker ) ) {
			wp_set_current_user( $user_id );
			ob_start();
			ec_display_artist_cards_grid( 12, 'member' === $state, false );
			$grid = (string) ob_get_clean();
			$html = $this->render( 'extrachill_homepage_content' );
			$this->assertStringContainsString( $marker, $html, $state );
			$this->assertStringContainsString( $grid, $html, $state );
			$pages[ $state ] = strstr( str_replace( $grid, '', $html ), '<article' );
		}

		foreach ( $pages as $state => $html ) {
			preg_match_all( '/\bclass="([^"]*)"/', $html, $matches );
			$classes = preg_split( '/\s+/', implode( ' ', $matches[1] ), -1, PREG_SPLIT_NO_EMPTY );
			$this->assertNotEmpty( $classes, $state );
			$this->assertSame( array(), array_values( array_diff( array_unique( $classes ), $styled ) ), $state );
		}
	}

	public function test_example_comes_from_the_filtered_artist(): void {
		$this->use_separate_link_page_storage();
		$artist_id = $this->create_artist_profile( 'Example Band' );
		$page_id   = $this->create_stored_link_page( $artist_id, 'example-band' );

		$defaults = array();
		$this->ec_inject_filter(
			'extrachill_artist_home_example',
			static function ( $example ) use ( &$defaults, $artist_id ) {
				$defaults[] = $example;
				return array( 'artist_id' => $artist_id );
			}
		);

		$example = ec_artist_home_example();
		$this->assertSame( array( array( 'artist_id' => 13731 ) ), $defaults );
		$this->assertSame(
			array(
				'name'        => 'Example Band',
				'profile_url' => get_permalink( $artist_id ),
				'link_url'    => ec_get_link_page_public_url( $page_id ),
			),
			$example
		);
		$this->assertStringEndsWith( '/example-band/', $example['link_url'] );

		$html = $this->render( 'extrachill_homepage_content' );
		$this->assertStringContainsString( '<h4>Example Band</h4>', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $example['profile_url'] ) . '">View Profile</a>', $html );
		$this->assertStringContainsString( 'href="' . esc_url( $example['link_url'] ) . '">View Link Page</a>', $html );
	}

	public function test_unavailable_examples_are_hidden(): void {
		$this->use_separate_link_page_storage();
		$published = $this->create_artist_profile( 'Current Band' );
		$page_id   = $this->create_stored_link_page( $published, 'current-band' );
		$draft     = $this->create_artist_profile( 'Draft Band', array( 'post_status' => 'draft' ) );
		$this->create_stored_link_page( $draft, 'draft-band' );
		$pageless = $this->create_artist_profile( 'Pageless Band' );

		// On a real request get_post( 0 ) returns the current post, which must not become the example.
		$this->go_to( get_permalink( $published ) );
		$GLOBALS['post'] = get_post( $published ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The current post of the request.
		foreach ( array(
			'no artist'    => 0,
			'draft'        => $draft,
			'no link page' => $pageless,
		) as $reason => $artist_id ) {
			$this->use_example( $artist_id );
			$this->assertNull( ec_artist_home_example(), $reason );
		}
		$this->assertStringNotContainsString( 'artist-home-example', $this->render( 'extrachill_homepage_content' ) );

		$this->use_example( $published );
		$this->assertNotNull( ec_artist_home_example() );
		$this->on_storage(
			static function () use ( $page_id ) {
				global $wpdb;
				$wpdb->update( $wpdb->posts, array( 'post_name' => '' ), array( 'ID' => $page_id ) );
				clean_post_cache( $page_id );
			}
		);
		$this->assertNull( ec_artist_home_example(), 'A page without a public URL would render a broken button.' );
	}
}
