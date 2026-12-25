<?php
/**
 * The network bridge offers Community's composer when Community has the entity but no discussion.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class NetworkBridgeComposerFallbackTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
		tear_down as private tear_down_network_sites;
	}

	private const COMPOSER_URL = 'https://community.extrachill.com/?compose=discussion&entity_taxonomy=artist&entity_slug=phish';

	/** The main site's artist term. */
	private WP_Term $artist;

	/** Community's term for the same artist. */
	private int $community_term;

	protected static function network_site_keys(): array {
		return array( 'community', 'shop', 'artist', 'events' );
	}

	/** Publish Community's real composer contract next to a term no topic uses yet. */
	public function set_up() {
		$this->set_up_network_sites();
		$this->set_permalink_structure( '/%postname%/' );
		$this->register_owner_post_type( 'topic', array( 'artist' ) );
		// Community loads this only on its own site. Its hooks are dropped after the test.
		require_once WP_PLUGIN_DIR . '/extrachill-community/inc/content/editor/composer-term-picker.php';
		$this->on_site(
			'community',
			function (): void {
				$this->create_artist_term( 'padding-act', 'Padding Act' ); // Offsets Community's term IDs from main's.
				$this->community_term = $this->create_artist_term( 'phish', 'Phish' );
				extrachill_community_publish_discussion_composer_contract();
			}
		);
		$this->artist = get_term( $this->create_artist_term( 'phish', 'Phish & Friends' ), 'artist' );
		// A warm, empty count list keeps the engine from requesting it from Events.
		extrachill_events_cache_upcoming_term_counts( 'artist', array(), EC_BLOG_ID_EVENTS );
	}

	public function tear_down() {
		$this->tear_down_network_sites();
		// One test removes the Community site; forget that it was missing.
		clean_blog_cache( EC_BLOG_ID_COMMUNITY );
	}

	private function build_cards( ?array $terms = null, array $site_keys = array( 'community' ) ): array {
		return extrachill_network_bridge_build_cards( $terms ?? array( 'artist' => array( $this->artist ) ), $site_keys, $site_keys, 'blog' );
	}

	public function test_real_discussions_take_priority(): void {
		$this->on_site(
			'community',
			function (): void {
				foreach ( self::factory()->post->create_many( 3, array( 'post_type' => 'topic' ) ) as $topic_id ) {
					wp_set_object_terms( $topic_id, array( $this->community_term ), 'artist' );
				}
			}
		);

		$cards = $this->build_cards();

		$this->assertCount( 1, $cards );
		$this->assertSame( 'Forum Discussions', $cards[0]['label'] );
		$this->assertSame( 3, $cards[0]['count'] );
		$this->assertStringStartsWith( 'https://community.extrachill.com/artist/phish', $cards[0]['url'] );
		$this->assertStringNotContainsString( 'compose=discussion', $cards[0]['url'] );
	}

	public function test_empty_slot_gets_one_tagged_composer_card(): void {
		$cards = $this->build_cards();

		$this->assertCount( 1, $cards );
		$this->assertSame( 'Start a discussion about ' . $this->artist->name, $cards[0]['label'] );
		$this->assertSame( self::COMPOSER_URL . '&utm_source=blog&utm_medium=network_bridge&utm_campaign=community', $cards[0]['url'] );
		$this->assert_blog_context( 1, 0, 'Destination checks restore the source blog.' );
	}

	public function test_renderer_escapes_the_label_and_url(): void {
		$card = $this->build_cards()[0];
		$html = $this->render_button( $card );
		$this->assertStringContainsString( '>Start a discussion about Phish &amp; Friends<', $html );
		$this->assertStringContainsString( '&#038;utm_medium=', $html );
		$this->assertStringNotContainsString( '&utm_medium=', $html );

		// WordPress stores term names with entities, so also render a raw name.
		$card['label'] = 'Start a discussion about <b>Phish</b> & Friends';
		$this->assertStringContainsString( '&lt;b&gt;Phish&lt;/b&gt; &amp; Friends', $this->render_button( $card ) );
	}

	private function render_button( array $card ): string {
		ob_start();
		extrachill_cross_site_link_button( $card, 'network-bridge-link' );
		return (string) ob_get_clean();
	}

	public function test_unsupported_taxonomy_gets_no_card(): void {
		$tag = array(
			'taxonomy' => 'post_tag',
			'slug'     => 'phish',
		);
		$this->on_site( 'community', static fn () => self::factory()->term->create( $tag ) );

		$this->assertSame( array(), $this->build_cards( array( 'post_tag' => array( self::factory()->term->create_and_get( $tag ) ) ) ) );
	}

	public function test_term_missing_on_community_gets_no_card(): void {
		$missing = get_term( $this->create_artist_term( 'missing', 'Missing Artist' ), 'artist' );

		$this->assertSame( array(), $this->build_cards( array( 'artist' => array( $missing ) ) ) );
	}

	/** @dataProvider unusable_contracts */
	public function test_unusable_contract_gets_no_card( ?array $changes ): void {
		$option = extrachill_community_discussion_composer_contract_option();
		$this->assertCount( 1, $this->build_cards(), 'The published contract works.' );
		if ( null === $changes ) {
			delete_blog_option( EC_BLOG_ID_COMMUNITY, $option );
		} else {
			update_blog_option( EC_BLOG_ID_COMMUNITY, $option, array_merge( extrachill_community_discussion_composer_contract(), $changes ) );
		}

		$this->assertSame( array(), $this->build_cards() );
	}

	public static function unusable_contracts(): array {
		return array(
			'absent'                      => array( null ),
			'unsupported schema'          => array( array( 'schema_version' => 2 ) ),
			'malformed query keys'        => array(
				array(
					'query_parameters' => array(
						'action'   => 'compose',
						'taxonomy' => 'entity',
					),
				),
			),
			'entity taxonomy unsupported' => array( array( 'supported_taxonomies' => array( 'festival', 'location' ) ) ),
		);
	}

	public function test_missing_community_site_gets_no_card(): void {
		$this->assertCount( 1, $this->build_cards(), 'The site exists.' );
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->blogs, array( 'blog_id' => EC_BLOG_ID_COMMUNITY ) );
		clean_blog_cache( EC_BLOG_ID_COMMUNITY );

		$this->assertNull( get_site( EC_BLOG_ID_COMMUNITY ) );
		$this->assertSame( array(), $this->build_cards() );
	}

	public function test_fallback_respects_the_permitted_destinations(): void {
		$this->assertSame( array(), $this->build_cards( null, array( 'events' ) ) );
	}

	public function test_composer_url_survives_the_logged_out_continuation(): void {
		$url = extrachill_network_bridge_get_community_composer_url( 'artist', 'phish' );
		// Exact, so it is neither a search nor an archive URL.
		$this->assertSame( self::COMPOSER_URL, $url );

		$login = $this->on_site(
			'community',
			function () use ( $url ): string {
				wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$this->assertSame( $this->community_term, extrachill_community_get_discussion_composer_state( $query )['term']->term_id, 'Community accepts the URL.' );
				return extrachill_community_get_discussion_composer_login_url( 'artist', 'phish' );
			}
		);
		wp_parse_str( (string) wp_parse_url( $login, PHP_URL_QUERY ), $login_query );
		$this->assertSame( array( 'redirect_to' => $url ), $login_query, 'Composer state stays nested inside redirect_to.' );
		$this->assert_blog_context( 1, 0 );
	}
}
