<?php
/**
 * Contributor submissions are marked for the shared publish notification.
 *
 * @package ExtraChillBlog
 */

require_once __DIR__ . '/support/BlogSiteFixtures.php';

final class SubmissionNotifyTest extends WP_UnitTestCase {

	use BlogSiteFixtures {
		set_up as private set_up_network_sites;
	}

	private const MARKER = '_ec_blog_submission';

	private int $contributor_id;

	protected static function network_site_keys(): array {
		return array( 'events' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->contributor_id = self::factory()->user->create( array( 'role' => 'contributor' ) );
	}

	/** Create a post by the contributor, a draft unless told otherwise. */
	private function create_post( array $args = array() ): int {
		return self::factory()->post->create(
			$args + array(
				'post_author' => $this->contributor_id,
				'post_status' => 'draft',
			)
		);
	}

	private function move_to( int $post_id, string $status, array $args = array() ): void {
		wp_update_post(
			$args + array(
				'ID'          => $post_id,
				'post_status' => $status,
			)
		);
		$this->assertSame( $status, get_post_status( $post_id ) );
	}

	private function assert_unmarked( int $post_id, string $message = '' ): void {
		$this->assertFalse( metadata_exists( 'post', $post_id, self::MARKER ), $message );
	}

	public function test_the_source_registers_with_users_on_init(): void {
		$this->assertSame( 20, has_action( 'init', 'extrachill_blog_register_submission_notification' ) );
		delete_site_option( EC_USERS_PUBLISH_NOTIFY_SOURCES_OPTION );

		extrachill_blog_register_submission_notification();

		$this->assertSame(
			array(
				'blog_submission' => array(
					'meta_key'       => self::MARKER, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Descriptor field, not a query.
					'user_id_field'  => 'user_id',
					'type'           => 'blog_submission_published',
					'title_template' => 'Your post "%s" is live on Extra Chill',
				),
			),
			ec_users_get_publish_notify_sources()
		);
	}

	public function test_a_submission_records_its_author_and_utc_time_once(): void {
		$post_id = $this->create_post();
		$this->assert_unmarked( $post_id );

		$before = time();
		$this->move_to( $post_id, 'pending' );
		$marker = get_post_meta( $post_id, self::MARKER, true );
		$this->assertSame( array( 'user_id', 'submitted_at' ), array_keys( $marker ) );
		$this->assertSame( $this->contributor_id, $marker['user_id'] );
		$submitted = strtotime( $marker['submitted_at'] );
		$this->assertGreaterThanOrEqual( $before, $submitted );
		$this->assertLessThanOrEqual( time(), $submitted );
		$this->assertSame( gmdate( 'c', $submitted ), $marker['submitted_at'] );

		// An older time shows whether the second submission rewrites it.
		$marker['submitted_at'] = '2025-01-01T00:00:00+00:00';
		update_post_meta( $post_id, self::MARKER, $marker );
		$this->move_to( $post_id, 'draft' );
		$this->move_to( $post_id, 'pending', array( 'post_author' => self::factory()->user->create( array( 'role' => 'contributor' ) ) ) );
		$this->assertSame( array( $marker ), get_post_meta( $post_id, self::MARKER ), 'Re-entering pending keeps the original.' );
	}

	public function test_the_authors_capability_decides_not_the_current_users(): void {
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );

		wp_set_current_user( $author_id );
		$post_id = $this->create_post();
		$this->move_to( $post_id, 'pending' );
		$this->assertTrue( metadata_exists( 'post', $post_id, self::MARKER ) );

		wp_set_current_user( $this->contributor_id );
		$post_id = $this->create_post( array( 'post_author' => $author_id ) );
		$this->move_to( $post_id, 'pending' );
		$this->assert_unmarked( $post_id, 'Authors can publish their own posts.' );
	}

	public function test_another_registered_source_keeps_its_submission(): void {
		$registered = ec_users_register_publish_notify_source(
			'future_source',
			array(
				'meta_key'       => '_future_submission', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Descriptor field, not a query.
				'type'           => 'future_published',
				'title_template' => '%s is live',
			)
		);
		$this->assertTrue( $registered );

		foreach ( array( array( 'user_id' => $this->contributor_id ), '' ) as $marker ) {
			$post_id = $this->create_post();
			add_post_meta( $post_id, '_future_submission', $marker );
			$this->move_to( $post_id, 'pending' );
			$this->assert_unmarked( $post_id, 'Even an empty marker is owned.' );
		}
	}

	public function test_only_main_site_posts_are_marked(): void {
		$page_id = $this->create_post( array( 'post_type' => 'page' ) );
		$this->move_to( $page_id, 'pending' );
		$this->assert_unmarked( $page_id, 'Pages.' );

		$this->on_site(
			'events',
			function (): void {
				$post_id = $this->create_post();
				$this->move_to( $post_id, 'pending' );
				$this->assert_unmarked( $post_id, 'Another site.' );
			}
		);
	}

	public function test_only_entering_pending_marks_a_post(): void {
		$post_id = $this->create_post( array( 'post_status' => 'auto-draft' ) );
		$this->move_to( $post_id, 'draft' );
		$this->assert_unmarked( $post_id, 'Draft.' );

		$post_id = $this->create_post( array( 'post_status' => 'private' ) );
		$this->move_to( $post_id, 'pending' );
		$this->assertSame( $this->contributor_id, get_post_meta( $post_id, self::MARKER, true )['user_id'], 'From another status.' );

		delete_post_meta( $post_id, self::MARKER );
		$this->move_to( $post_id, 'pending' );
		$this->assert_unmarked( $post_id, 'Saving a pending post.' );
	}

	public function test_an_existing_empty_marker_is_kept(): void {
		$post_id = $this->create_post();
		add_post_meta( $post_id, self::MARKER, '' );
		$this->move_to( $post_id, 'pending' );
		$this->assertSame( array( '' ), get_post_meta( $post_id, self::MARKER ) );
	}
}
