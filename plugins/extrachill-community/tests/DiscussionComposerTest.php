<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** The published composer contract, entity continuation and topic term correction. */
class DiscussionComposerTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	private const QUERY = array(
		'compose'         => 'discussion',
		'entity_taxonomy' => 'artist',
		'entity_slug'     => 'phish',
	);

	public function test_contract_is_published_once_and_upgraded(): void {
		$publish  = 'extrachill_community_publish_discussion_composer_contract';
		$option   = extrachill_community_discussion_composer_contract_option();
		$contract = extrachill_community_discussion_composer_contract();
		$this->assertSame( 20, has_action( 'init', $publish ) );
		$this->assertFalse( has_action( 'plugins_loaded', $publish ), 'Translations are not safe before init.' );
		$this->assertSame( array_column( extrachill_community_term_picker_taxonomies(), 'taxonomy' ), $contract['supported_taxonomies'] );

		delete_option( $option );
		$this->assertTrue( $publish() );
		$this->assertSame( $contract, get_option( $option ) );
		$this->assertFalse( $publish(), 'A current contract is not written again.' );
		update_option( $option, array( 'schema_version' => 0 ) );
		$this->assertTrue( $publish() );
		$this->assertSame( $contract, get_option( $option ) );
		$this->assertFalse( $publish() );
		$this->assertSame( $contract, get_blog_option( ec_get_blog_id( 'community' ), $option ) );
	}

	public function test_contract_query_resolves_every_published_taxonomy(): void {
		$contract = extrachill_community_discussion_composer_contract();
		$keys     = $contract['query_parameters'];
		$query    = array(
			$keys['action'] => $contract['action'],
			$keys['slug']   => 'phish',
		);
		foreach ( array_merge( $contract['supported_taxonomies'], array( 'post_tag' ) ) as $taxonomy ) {
			$term  = wp_insert_term( 'Phish', $taxonomy );
			$state = extrachill_community_get_discussion_composer_state( $query + array( $keys['taxonomy'] => $taxonomy ) );
			if ( 'post_tag' === $taxonomy ) {
				$this->assertNull( $state );
				continue;
			}
			$this->assertSame( $taxonomy, $state['taxonomy'] ?? null );
			$this->assertSame( $term['term_id'], $state['term']->term_id );
		}
	}

	public function test_continuation_urls_carry_only_validated_state(): void {
		wp_insert_term( 'Phish', 'artist' );
		$url = 'https://community.extrachill.com/?compose=discussion&entity_taxonomy=artist&entity_slug=phish';
		$this->assertSame( $url, extrachill_community_get_discussion_composer_url( 'artist', 'phish' ) );

		$login = extrachill_community_get_discussion_composer_login_url( 'artist', 'phish' );
		wp_parse_str( (string) wp_parse_url( $login, PHP_URL_QUERY ), $login_query );
		$this->assertSame( 'https://community.extrachill.com/login', strtok( $login, '?' ) );
		$this->assertSame( array( 'redirect_to' => $url ), $login_query );
	}

	/** @dataProvider invalid_continuations */
	public function test_invalid_continuation_is_rejected( array $changes ): void {
		wp_insert_term( 'Phish', 'artist' );
		$this->assertNotNull( extrachill_community_get_discussion_composer_state( self::QUERY ) );
		$this->assertNull( extrachill_community_get_discussion_composer_state( array_filter( $changes + self::QUERY ) ) );
	}

	public static function invalid_continuations(): array {
		return array(
			'unsupported taxonomy'   => array( array( 'entity_taxonomy' => 'post_tag' ) ),
			'missing term'           => array( array( 'entity_slug' => 'missing' ) ),
			'missing action'         => array( array( 'compose' => null ) ),
			'array taxonomy'         => array( array( 'entity_taxonomy' => array( 'artist' ) ) ),
			'array slug'             => array( array( 'entity_slug' => array( 'phish' ) ) ),
			'non-canonical taxonomy' => array( array( 'entity_taxonomy' => 'Artist!' ) ),
			'non-canonical slug'     => array( array( 'entity_slug' => '../phish' ) ),
		);
	}

	public function test_create_flow_has_no_correction_controls(): void {
		wp_insert_term( 'Phish', 'artist' );
		foreach ( array( 'bbp_participant', 'bbp_spectator' ) as $role ) {
			wp_set_current_user( $this->create_member( $role ) );
			$this->go_to( add_query_arg( self::QUERY, home_url( '/' ) ) );
			$config = extrachill_community_term_picker_config();
			$this->assertSame( array(), $config['taxonomies'] );
			$this->assertSame( 0, $config['topicId'] );
			$this->assertSame( '', self::render( static fn() => do_action( 'bbp_theme_before_topic_form_location' ) ) );
		}
	}

	public function test_edit_flow_offers_collapsed_corrections_with_local_ids(): void {
		wp_set_current_user( $this->create_member( 'bbp_keymaster' ) );
		$topic = $this->create_topic( $this->create_forum() );
		$term  = self::factory()->term->create( array( 'taxonomy' => 'artist', 'name' => 'Kid Lake' ) );
		wp_set_object_terms( $topic, $term, 'artist' );
		bbp_close_topic( $topic );
		$this->go_to( bbp_get_topic_edit_url( $topic ) );

		$config = extrachill_community_term_picker_config( $topic );
		$artist = array_column( $config['taxonomies'], null, 'taxonomy' )['artist'];
		$this->assertSame( $topic, $config['topicId'] );
		$this->assertSame( array( array( 'id' => $term, 'name' => 'Kid Lake', 'slug' => 'kid-lake' ) ), $artist['selected'] );
		$this->assertArrayNotHasKey( 'restBase', $artist );

		$html = self::render( static fn() => do_action( 'bbp_theme_before_topic_form_location' ) );
		$this->assertStringContainsString( '<details class="ec-topic-term-corrections">', $html );
		$this->assertStringContainsString( 'Correct classifications (optional)', $html );
		$this->assertSame( 3, substr_count( $html, 'ec-term-picker-mount' ) );
		$this->assertSame( 20, has_action( 'wp_enqueue_scripts', 'extrachill_community_enqueue_term_picker' ) );
	}

	public function test_corrections_save_on_topic_edit_but_not_creation(): void {
		$topic = $this->create_topic( $this->create_forum() );
		foreach ( array( 'artist', 'festival', 'location' ) as $taxonomy ) {
			$term  = self::factory()->term->create( array( 'taxonomy' => $taxonomy ) );
			$_POST = array(
				"bbp_topic_{$taxonomy}_submitted" => '1',
				"bbp_topic_{$taxonomy}"           => array( (string) $term ),
			);
			do_action( 'bbp_new_topic', $topic, bbp_get_topic_forum_id( $topic ), array(), 0 );
			$this->assertSame( array(), wp_get_object_terms( $topic, $taxonomy, array( 'fields' => 'ids' ) ), $taxonomy );
			do_action( 'bbp_edit_topic', $topic, bbp_get_topic_forum_id( $topic ), array(), 0, true );
			$this->assertSame( array( $term ), wp_get_object_terms( $topic, $taxonomy, array( 'fields' => 'ids' ) ), $taxonomy );
		}
	}

	public function test_correction_client_searches_the_network_only(): void {
		$client = (string) file_get_contents( EXTRACHILL_COMMUNITY_PLUGIN_DIR . 'src/term-picker/TermPicker.tsx' );
		$this->assertNotSame( '', $client );
		$this->assertStringNotContainsString( '/wp/v2/', $client );
		$this->assertStringNotContainsString( 'No matching terms', $client );
		$picker = (string) file_get_contents( EXTRACHILL_COMMUNITY_PLUGIN_DIR . 'inc/content/editor/composer-term-picker.php' );
		$this->assertStringNotContainsString( 'classify-post-terms', $picker, 'Community does not schedule classification itself.' );
	}
}
