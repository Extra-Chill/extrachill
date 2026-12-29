<?php
/**
 * The News Wire post type, its taxonomies, its story fields and the credit line.
 *
 * @package ExtraChillNewsWire
 */

class NewsWireModelTest extends WP_UnitTestCase {

	/** Blog ID before the test. */
	private $blog_id;

	public function set_up() {
		parent::set_up();
		$this->blog_id = $GLOBALS['blog_id'];
	}

	public function tear_down() {
		$GLOBALS['blog_id'] = $this->blog_id;
		parent::tear_down();
	}

	private function create_story( array $meta = array() ): int {
		return self::factory()->post->create(
			array(
				'post_type'  => 'news_wire',
				'meta_input' => $meta,
			)
		);
	}

	public function test_post_type_is_public_and_owns_the_news_archive(): void {
		$type = get_post_type_object( 'news_wire' );

		$this->assertTrue( $type->public );
		$this->assertTrue( $type->show_in_rest );
		$this->assertSame( 'news', $type->rewrite['slug'] );
		$this->assertTrue( $type->has_archive );
		$this->assertFalse( post_type_exists( 'festival_wire' ), 'The old post type is gone.' );
	}

	public function test_helpers_recognize_only_the_wire_post_type(): void {
		$this->assertSame( array( 'news_wire' ), ec_news_wire_post_types() );
		$this->assertTrue( ec_news_wire_is_wire_post_type( 'news_wire' ) );
		$this->assertFalse( ec_news_wire_is_wire_post_type( 'post' ) );
		$this->assertFalse( ec_news_wire_is_wire_post_type( null ) );
	}

	public function test_article_contract_tracks_the_owner_registry(): void {
		ec_news_wire_publish_article_contract();
		$contract = get_option( 'extrachill_news_wire_article_contract' );
		$this->assertSame( 1, $contract['version'] );
		$this->assertSame( ec_news_wire_post_types(), array_keys( $contract['post_types'] ) );
		$this->assertSame( 'news', $contract['post_types'][ EC_NEWS_WIRE_POST_TYPE ] );
	}

	public function test_topics_and_festivals_attach_to_stories(): void {
		$this->assertSame( array( 'news_wire' ), get_taxonomy( 'wire_topic' )->object_type );
		$this->assertContains( 'post', get_taxonomy( 'festival' )->object_type );
		$this->assertContains( 'news_wire', get_taxonomy( 'festival' )->object_type );
	}

	public function test_the_finished_migration_is_not_registered(): void {
		$migrations = wp_json_encode( apply_filters( 'datamachine_migrations', array() ) );

		$this->assertStringNotContainsString( 'news_wire', $migrations );
		$this->assertStringNotContainsString( 'news-wire', $migrations );
	}

	public function test_festival_page_shows_its_dates_and_the_location_of_its_stories(): void {
		$festival = self::factory()->term->create( array( 'taxonomy' => 'festival' ) );
		update_term_meta( $festival, '_ec_festival_start_date', '2026-07-31' );
		$story = $this->create_story();
		wp_set_object_terms( $story, array( $festival ), 'festival' );
		wp_set_object_terms( $story, 'Ohio', 'location' );
		// Looks up the other network sites, which do not exist here.
		remove_action( 'extrachill_archive_below_description', 'extrachill_render_cross_site_taxonomy_links' );

		$this->go_to( get_term_link( $festival, 'festival' ) );
		$this->assertTrue( is_tax( 'festival' ) );
		$GLOBALS['blog_id'] = EC_BLOG_ID_WIRE; // The header only shows on the wire site.
		$header              = get_echo( 'do_action', array( 'extrachill_archive_below_description' ) );

		$this->assertStringContainsString( '<strong>Dates:</strong> 2026-07-31<', $header );
		$this->assertMatchesRegularExpression( '#<strong>Location:</strong> <a href="[^"]+">Ohio</a>#', $header );
	}

	public function test_story_fields_are_registered_and_in_rest(): void {
		$fields = array( 'ec_wire_release_title', 'ec_wire_release_type', 'ec_wire_release_date', 'ec_wire_label', 'ec_wire_credit_name', 'ec_wire_credit_org', 'ec_wire_event_ids' );
		$this->assertSame( $fields, array_keys( ec_news_wire_meta_definitions() ) );

		// The test case clears registered meta after every test, so repeat what init did.
		$this->assertSame( 5, has_action( 'init', 'ec_news_wire_register_post_meta' ) );
		ec_news_wire_register_post_meta();
		$registered = get_registered_meta_keys( 'post', 'news_wire' );
		foreach ( $fields as $key ) {
			$this->assertTrue( $registered[ $key ]['single'], $key );
			$this->assertNotEmpty( $registered[ $key ]['show_in_rest'], $key );
		}
		$this->assertSame( 'array', $registered['ec_wire_event_ids']['type'] );
		$this->assertSame( 'integer', $registered['ec_wire_event_ids']['show_in_rest']['schema']['items']['type'] );

		$story = $this->create_story( array( 'ec_wire_event_ids' => array( 12, 7 ) ) );
		$meta  = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/news_wire/' . $story ) )->get_data()['meta'];
		$this->assertSame( array(), array_diff( $fields, array_keys( $meta ) ) );
		$this->assertSame( array( 12, 7 ), $meta['ec_wire_event_ids'] );
	}

	public function test_saved_story_fields_are_cleaned(): void {
		$story = $this->create_story();
		$saved = static function ( string $key, $value ) use ( $story ) {
			update_post_meta( $story, $key, $value );
			return get_post_meta( $story, $key, true );
		};

		$this->assertSame( 'album', $saved( 'ec_wire_release_type', ' Album ' ) );
		$this->assertSame( '', $saved( 'ec_wire_release_type', 'mixtape' ) );
		$this->assertSame( array( 12, 7 ), $saved( 'ec_wire_event_ids', array( '12', 0, -3, 'x', 7, 12 ) ) );
		$this->assertSame( array( 4, 5 ), $saved( 'ec_wire_event_ids', '4,5' ) );
	}

	public function test_credit_line_uses_the_name_and_organization_that_are_set(): void {
		$none = $this->create_story();
		$org  = $this->create_story( array( 'ec_wire_credit_org' => 'Pitchfork' ) );
		$both = $this->create_story(
			array(
				'ec_wire_credit_name' => 'Jane Doe',
				'ec_wire_credit_org'  => 'Pitchfork',
			)
		);

		$this->assertSame( '', ec_news_wire_get_credit_line( $none ) );
		$this->assertSame( '', get_echo( 'ec_news_wire_render_credit', array( $none ) ) );
		$this->assertSame( 'Via Pitchfork', ec_news_wire_get_credit_line( $org ) );
		$this->assertSame( 'Via Jane Doe, Pitchfork', ec_news_wire_get_credit_line( $both ) );
		$html = get_echo( 'ec_news_wire_render_credit', array( $both ) );
		$this->assertStringContainsString( 'class="below-entry-meta ec-edge-gutter"', $html );
		$this->assertStringContainsString( '>Via Jane Doe, Pitchfork</p>', $html );
	}
}
