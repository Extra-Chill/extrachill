<?php
/**
 * Compose's main-site storage and REST boundaries.
 *
 * @package ExtraChillStudio
 */

/** Exercise Studio's production adapters with real multisite storage. */
class Test_Compose_Main_Boundary extends WP_UnitTestCase {
	// phpcs:disable Squiz.Commenting.FunctionComment.Missing

	public function test_status_provenance_and_legacy_media_resolve_on_main(): void {
		$main = (int) ec_get_blog_id( 'main' );
		$this->assertSame( $main, get_current_blog_id() );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$post   = self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_status' => 'draft',
			)
		);
		$media  = self::factory()->attachment->create();
		update_attached_file( $media, '2026/12/example.jpg' );
		$url    = wp_get_attachment_url( $media );
		$studio = self::factory()->blog->create();

		ec_with_blog(
			$studio,
			function () use ( $main, $studio, $post, $author, $media, $url ) {
				$this->assertTrue( ec_studio_compose_guard_reviewable_post( $post ) );
				$this->assertSame( $main . ':' . $media, ExtraChillStudio\resolve_legacy_social_asset( $url ) );
				ec_studio_compose_stamp_origin_meta( array( 'id' => $post ), $author );
				$this->assertSame( $studio, get_current_blog_id() );
			}
		);

		$this->assertSame( (string) $studio, get_post_meta( $post, '_ec_studio_origin_blog', true ) );
		$marker = get_post_meta( $post, '_ec_studio_submission', true );
		$this->assertSame( $author, $marker['user_id'] );
		$marker['submitted_at'] = '2026-12-20T00:00:00Z';
		update_post_meta( $post, '_ec_studio_submission', $marker );
		ec_blog_stamp_studio_submission( $post, $author, $studio );
		$this->assertSame( $marker, get_post_meta( $post, '_ec_studio_submission', true ) );

		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'publish',
			)
		);
		$error = ec_studio_compose_guard_reviewable_post( $post );
		$this->assertWPError( $error );
		$this->assertSame(
			array(
				'status'         => 409,
				'current_status' => 'publish',
			),
			$error->get_error_data()
		);
	}

	public function test_compose_reads_keep_main_query_and_pagination(): void {
		$main    = (int) ec_get_blog_id( 'main' );
		$studio  = self::factory()->blog->create();
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$calls     = array();
		$transport = static function ( $preempt, $args, $url ) use ( &$calls ) {
			$calls[] = array( $args, $url );
			return array(
				'response' => array( 'code' => 200 ),
				'headers'  => array(
					'x-wp-total'      => '12',
					'x-wp-totalpages' => '3',
				),
				'body'     => '[{"id":5}]',
			);
		};
		add_filter( 'pre_http_request', $transport, 10, 3 );
		try {
			ec_with_blog(
				$studio,
				function () {
					$request = new WP_REST_Request( 'GET' );
					$request->set_query_params( array(
						'search' => 'Cover',
						'page'   => 2,
					) );
					$media = ec_studio_compose_list_media( $request );
					$this->assertSame( array( array( 'id' => 5 ) ), $media->get_data() );
					$this->assertSame( '12', $media->get_headers()['X-WP-Total'] );
					$this->assertSame( '3', $media->get_headers()['X-WP-TotalPages'] );

					$request->set_url_params( array( 'id' => 5 ) );
					$request->set_query_params( array(
						'context'       => 'edit',
						'not_forwarded' => 'ignored',
					) );
					$post = ec_studio_compose_get_post( $request );
					$this->assertSame( 200, $post->get_status() );
				}
			);
		} finally {
			remove_filter( 'pre_http_request', $transport, 10 );
			wp_set_current_user( 0 );
		}
		$this->assertCount( 2, $calls );
		$this->assertSame( $main, get_current_blog_id() );
		$this->assertSame( (string) $user_id, $calls[0][0]['headers']['X-EC-Internal-User'] );
		$this->assertStringEndsWith( '/wp-json/wp/v2/media?search=Cover&page=2', $calls[0][1] );
		$this->assertStringEndsWith( '/wp-json/wp/v2/posts/5?context=edit', $calls[1][1] );
	}

	public function test_image_relay_preserves_bytes_metadata_and_created_status(): void {
		$bytes  = "\x89PNG\r\n\x1a\n";
		$studio = self::factory()->blog->create();
		$expect = function ( $preempt, $args, $url ) use ( $bytes ) {
			$this->assertSame( 'POST', $args['method'] );
			$this->assertSame( $bytes, $args['body'] );
			$this->assertSame( 'image/png', $args['headers']['Content-Type'] );
			$this->assertSame( 'attachment; filename="cover-shot.png"', $args['headers']['Content-Disposition'] );
			$this->assertStringEndsWith( '/wp-json/wp/v2/media?alt_text=Cover+shot', $url );
			return array(
				'response' => array( 'code' => 201 ),
				'body'     => '{"id":42,"alt_text":"Cover shot"}',
			);
		};
		add_filter( 'pre_http_request', $expect, 10, 3 );
		try {
			$result = ec_with_blog( $studio, static fn () => ec_studio_compose_relay_image( $bytes, 'cover shot.png', 'image/png', array( 'alt_text' => 'Cover shot' ) ) );
			$this->assertSame( 201, $result->get_status() );
			$this->assertSame( array(
				'id'       => 42,
				'alt_text' => 'Cover shot',
			), $result->get_data() );
		} finally {
			remove_filter( 'pre_http_request', $expect, 10 );
		}
	}

	public function test_main_receipt_keeps_the_first_claim_and_rejects_stale_cas(): void {
		$main   = (int) ec_get_blog_id( 'main' );
		$studio = self::factory()->blog->create();
		$key    = '_ec_studio_test_receipt';
		$first  = array( 'owner' => 'first' );
		$second = array( 'owner' => 'second' );
		ec_with_blog(
			$studio,
			function () use ( $main, $studio, $key, $first, $second ) {
				$this->assertSame( array(
					'added' => true,
					'value' => $first,
				), ec_site_option_add_or_read( $main, $key, $first ) );
				$this->assertSame( array(
					'added' => false,
					'value' => $first,
				), ec_site_option_add_or_read( $main, $key, $second ) );
				$this->assertTrue( ec_site_option_compare_and_swap( $main, $key, $first, $second ) );
				$this->assertFalse( ec_site_option_compare_and_swap( $main, $key, $first, $second ) );
				$this->assertSame( $second, get_blog_option( $main, $key ) );
				$this->assertFalse( get_option( $key ) );
				$this->assertSame( $studio, get_current_blog_id() );
			}
		);
	}

	public function test_compose_size_limit_uses_the_main_blog(): void {
		$main = (int) ec_get_blog_id( 'main' );
		$size = static fn ( $limit ) => get_current_blog_id() === $main ? 100 : $limit;
		add_filter( 'upload_size_limit', $size, 100 );
		try {
			ec_with_blog(
				self::factory()->blog->create(),
				function () use ( $main ) {
					$this->assertSame( 100, ExtraChillStudio\extrachill_studio_compose_main_max_upload_size() );
					$this->assertTrue( ec_studio_compose_check_upload_size( array( 'size' => 100 ), $main ) );
					$this->assertWPError( ec_studio_compose_check_upload_size( array( 'size' => 101 ), $main ) );
				}
			);
		} finally {
			remove_filter( 'upload_size_limit', $size, 100 );
		}
	}
}
