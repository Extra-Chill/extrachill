<?php
/**
 * Stories contract parity, recent activity, and public-only News Wire reads.
 *
 * @package ExtraChillNewsWire
 */

class StoriesAbilitiesTest extends WP_UnitTestCase {

	/** Run an ability, which also validates its output against its schema. */
	private function run_ability( string $name, $input = null ) {
		return wp_get_ability( $name )->execute( $input );
	}

	private function create_post( string $post_type, array $args = array() ): int {
		return self::factory()->post->create( array( 'post_type' => $post_type ) + $args );
	}

	/** Unpublished and protected Wire posts, by reason. */
	private function create_hidden_posts(): array {
		$hidden = array( 'protected' => $this->create_post( 'news_wire', array( 'post_password' => 'secret' ) ) );
		foreach ( array( 'draft', 'pending', 'private', 'future', 'trash', 'auto-draft' ) as $status ) {
			$date              = 'future' === $status ? array( 'post_date' => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ) ) : array();
			$hidden[ $status ] = $this->create_post( 'news_wire', array( 'post_status' => $status ) + $date );
			$this->assertSame( $status, get_post_status( $hidden[ $status ] ) );
		}
		return $hidden;
	}

	private function assert_not_found( $result, string $message ): void {
		$this->assertWPError( $result, $message );
		$this->assertSame( array( 'status' => 404 ), $result->get_error_data(), $message );
	}

	public function test_wire_registers_the_shared_contract_as_public_reads(): void {
		$list = wp_get_ability( 'extrachill/list-stories' );
		$get  = wp_get_ability( 'extrachill/get-story' );
		// Blog registers the same network-owned schemas.
		$this->assertSame( extrachill_story_item_schema(), $list->get_output_schema()['properties']['items']['items'] );
		$this->assertSame( extrachill_story_detail_schema(), $get->get_output_schema() );
		foreach ( array( $list, $get ) as $ability ) {
			$this->assertSame( 'extrachill-news-wire', $ability->get_category() );
			$this->assertTrue( $ability->get_meta()['show_in_rest'] );
			$this->assertTrue( $ability->check_permissions( array( 'id' => 1 ) ) );
		}
	}

	public function test_list_returns_only_public_wire_posts(): void {
		$festival = $this->create_post( 'news_wire' );
		$news     = $this->create_post( 'news_wire' );
		$this->create_post( 'post' );
		$this->create_hidden_posts();

		$list = $this->run_ability( 'extrachill/list-stories' );
		$this->assertEqualSets( array( $festival, $news ), array_column( $list['items'], 'id' ) );
		$this->assertSame( 2, $list['total'] );

		// Another plugin widening the query must not leak anything.
		add_action(
			'pre_get_posts',
			static function ( WP_Query $query ): void {
				$query->set( 'post_type', array( 'post', 'news_wire' ) );
				$query->set( 'post_status', array( 'publish', 'draft', 'pending', 'private', 'future', 'trash', 'auto-draft' ) );
				$query->set( 'has_password', null );
			}
		);
		$list = $this->run_ability( 'extrachill/list-stories' );
		$this->assertSame( 10, $list['total'], 'The widened query found every post.' );
		$this->assertEqualSets( array( $festival, $news ), array_column( $list['items'], 'id' ) );
	}

	public function test_get_serves_wire_stories(): void {
		$festival = $this->create_post(
			'news_wire',
			array(
				'post_title'   => 'Festival lineup &amp; more',
				'post_content' => 'Wire body',
			)
		);
		wp_set_object_terms( $festival, 'Bonnaroo', 'festival' );
		$story = $this->run_ability( 'extrachill/get-story', array( 'id' => $festival ) );
		$this->assertSame( 'Festival lineup & more', $story['title'] );
		$this->assertStringContainsString( 'Wire body', $story['content_html'] );
		$this->assertSame( array( 'bonnaroo' ), array_column( $story['terms']['festival'], 'slug' ), 'Terms come from the Wire post type taxonomies.' );

		$news  = $this->create_post( 'news_wire', array( 'post_title' => 'Album announced' ) );
		$story = $this->run_ability( 'extrachill/get-story', array( 'id' => $news ) );
		$this->assertSame( 'Album announced', $story['title'] );
	}

	public function test_get_refuses_hidden_other_and_missing_posts(): void {
		$missing = $this->create_hidden_posts() + array(
			'blog post' => $this->create_post( 'post' ),
			'unknown'   => PHP_INT_MAX,
		);
		foreach ( $missing as $reason => $id ) {
			$this->assert_not_found( $this->run_ability( 'extrachill/get-story', array( 'id' => $id ) ), $reason );
		}
		$this->assert_not_found( extrachill_get_story( array( 'id' => 0 ), ec_news_wire_post_types() ), 'zero' );
	}

	public function test_recent_activity_is_a_public_bounded_read(): void {
		$ability = wp_get_ability( 'extrachill-news-wire/get-recent-activity' );
		$this->assertTrue( $ability->check_permissions( array() ), 'Visitors can read it.' );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );

		foreach ( array( array( 'limit' => 21 ), array( 'unknown' => 1 ) ) as $input ) {
			$refused = $ability->execute( $input );
			$this->assertWPError( $refused );
			$this->assertSame( 'ability_invalid_input', $refused->get_error_code() );
		}

		$envelope = $ability->get_output_schema();
		$items    = $envelope['properties']['items'];
		$fields   = array( 'canonical_url', 'title', 'timestamp', 'image', 'summary', 'source', 'type' );
		$this->assertSame( array( 'schema_version', 'items' ), $envelope['required'] );
		$this->assertFalse( $envelope['additionalProperties'] );
		$this->assertSame( 20, $items['maxItems'] );
		$this->assertSame( $fields, $items['items']['required'] );
		$this->assertSame( $fields, array_keys( $items['items']['properties'] ) );
		$this->assertFalse( $items['items']['additionalProperties'] );
	}

	public function test_recent_activity_lists_only_public_stories(): void {
		$empty = array(
			'schema_version' => '1',
			'items'          => array(),
		);
		$this->assertSame( $empty, $this->run_ability( 'extrachill-news-wire/get-recent-activity' ) );

		$this->create_post( 'post' );
		$this->create_hidden_posts();
		$this->assertSame( $empty, $this->run_ability( 'extrachill-news-wire/get-recent-activity', array( 'limit' => 5 ) ) );

		$full  = $this->create_post(
			'news_wire',
			array(
				'post_title'   => 'Lineup announced',
				'post_excerpt' => 'Projected <em>summary</em>.',
				'post_date'    => '2026-01-02 12:00:00',
			)
		);
		$photo = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg' ), '2026/01/main-stage.jpg', $full );
		set_post_thumbnail( $full, $photo );
		$bare = $this->create_post(
			'news_wire',
			array(
				'post_title'   => 'Headline only',
				'post_excerpt' => '',
				'post_content' => '',
				'post_date'    => '2026-01-01 12:00:00',
			)
		);

		$same = array(
			'source' => 'extra-chill-news-wire',
			'type'   => 'festival-wire',
		);
		$this->assertSame(
			array(
				array(
					'canonical_url' => get_permalink( $full ),
					'title'         => 'Lineup announced',
					'timestamp'     => '2026-01-02T12:00:00+00:00',
					'image'         => wp_get_attachment_url( $photo ),
					'summary'       => 'Projected summary.',
				) + $same,
				array(
					'canonical_url' => get_permalink( $bare ),
					'title'         => 'Headline only',
					'timestamp'     => '2026-01-01T12:00:00+00:00',
					'image'         => null,
					'summary'       => null,
				) + $same,
			),
			$this->run_ability( 'extrachill-news-wire/get-recent-activity', array( 'limit' => 5 ) )['items']
		);
	}

	public function test_recent_activity_never_returns_more_than_twenty_stories(): void {
		self::factory()->post->create_many( 21, array( 'post_type' => 'news_wire' ) );

		$this->assertCount( 10, $this->run_ability( 'extrachill-news-wire/get-recent-activity' )['items'] );
		$this->assertCount( 20, $this->run_ability( 'extrachill-news-wire/get-recent-activity', array( 'limit' => 20 ) )['items'] );
		$this->assertCount( 20, ec_news_wire_get_recent_activity( array( 'limit' => 100 ) )['items'], 'Direct calls skip the input schema.' );
	}
}
