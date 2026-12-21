<?php
/**
 * Main-site article storage contract for cross-site editorial consumers.
 *
 * Article attributes are projected to plain values. Studio provenance,
 * dispatch markers and transcription job data are storage-only metadata:
 * their writes do not require the Blog, SEO or co-author runtime hooks.
 *
 * @package ExtraChillBlog
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'EXTRACHILL_BLOG_CONTRACT_FILE' ) ) {
	define( 'EXTRACHILL_BLOG_CONTRACT_FILE', __FILE__ );

	/**
	 * Read the stored status of a main-site article.
	 *
	 * @param int $post_id Article ID.
	 * @return string Stored status or an empty string.
	 */
	function ec_blog_article_status( int $post_id ): string {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main <= 0 || $post_id <= 0 ) {
			return '';
		}
		return ec_with_blog(
			$main,
			static function () use ( $post_id ): string {
				$post = get_post( $post_id );
				return $post instanceof WP_Post && 'post' === $post->post_type ? $post->post_status : '';
			}
		);
	}

	/**
	 * Resolve a published main-site article's canonical permalink.
	 *
	 * @param int $post_id Article ID.
	 * @return string Permalink or an empty string.
	 */
	function ec_blog_published_article_url( int $post_id ): string {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main <= 0 || $post_id <= 0 ) {
			return '';
		}
		return ec_with_blog(
			$main,
			static function () use ( $post_id ): string {
				$post = get_post( $post_id );
				return $post instanceof WP_Post && 'post' === $post->post_type && 'publish' === $post->post_status
				? (string) get_permalink( $post ) : '';
			}
		);
	}

	/**
	 * Resolve a legacy URL in the main media library.
	 *
	 * @param string $url Attachment URL.
	 * @return int Attachment ID or zero.
	 */
	function ec_blog_attachment_id_for_url( string $url ): int {
		$main = (int) ec_get_blog_id( 'main' );
		return $main > 0 && '' !== $url
			? ec_with_blog( $main, static fn (): int => attachment_url_to_postid( $url ) ) : 0;
	}

	/**
	 * Record provenance while retaining the original submission timestamp.
	 *
	 * @param int $post_id       Article ID.
	 * @param int $user_id       Submitting user.
	 * @param int $origin_blog   Originating site.
	 */
	function ec_blog_stamp_studio_submission( int $post_id, int $user_id, int $origin_blog ): void {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main <= 0 || $post_id <= 0 || $user_id <= 0 || $origin_blog <= 0 ) {
			return;
		}
		ec_with_blog(
			$main,
			static function () use ( $post_id, $user_id, $origin_blog ): void {
				if ( 'post' !== get_post_type( $post_id ) ) {
					return;
				}
				$existing = get_post_meta( $post_id, '_ec_studio_submission', true );
				update_post_meta(
					$post_id,
					'_ec_studio_submission',
					array(
						'user_id'      => $user_id,
						'submitted_at' => is_array( $existing ) && ! empty( $existing['submitted_at'] ) ? (string) $existing['submitted_at'] : gmdate( 'c' ),
						'source'       => 'studio-compose',
					)
				);
				update_post_meta( $post_id, '_ec_studio_origin_blog', $origin_blog );
			}
		);
	}

	/**
	 * Queue a dispatch marker unless the same pending submission already has one.
	 *
	 * @param int    $post_id      Article ID.
	 * @param string $token        Submission token.
	 * @param string $prior_status Article status before submission.
	 * @return string queued|duplicate|failed.
	 */
	function ec_blog_queue_studio_review( int $post_id, string $token, string $prior_status ): string {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main <= 0 || $post_id <= 0 || '' === $token ) {
			return 'failed';
		}
		return ec_with_blog(
			$main,
			static function () use ( $post_id, $token, $prior_status ): string {
				if ( 'post' !== get_post_type( $post_id ) ) {
					return 'failed';
				}
				$marker = get_post_meta( $post_id, '_ec_studio_review_dispatch', true );
				if ( is_array( $marker ) && ! empty( $marker ) && 'pending' === $prior_status ) {
					return 'duplicate';
				}
				return update_post_meta(
					$post_id,
					'_ec_studio_review_dispatch',
					array(
						'state'     => 'queued',
						'token'     => $token,
						'queued_at' => gmdate( 'c' ),
					)
				) ? 'queued' : 'failed';
			}
		);
	}

	/**
	 * Finish or clear the review marker if it still belongs to this submission.
	 *
	 * @param int    $post_id Article ID.
	 * @param string $token   Submission token.
	 * @param string $via     Empty to clear; otherwise dispatch or notify.
	 */
	function ec_blog_finish_studio_review( int $post_id, string $token, string $via = '' ): void {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main <= 0 || $post_id <= 0 || '' === $token || ! in_array( $via, array( '', 'dispatch', 'notify' ), true ) ) {
			return;
		}
		ec_with_blog(
			$main,
			static function () use ( $post_id, $token, $via ): void {
				$marker = get_post_meta( $post_id, '_ec_studio_review_dispatch', true );
				if ( ! is_array( $marker ) || ( $marker['token'] ?? '' ) !== $token ) {
					return;
				}
				if ( '' === $via ) {
					delete_post_meta( $post_id, '_ec_studio_review_dispatch' );
					return;
				}
				update_post_meta(
					$post_id,
					'_ec_studio_review_dispatch',
					array(
						'state'         => 'dispatched',
						'token'         => $token,
						'queued_at'     => (string) ( $marker['queued_at'] ?? '' ),
						'dispatched_at' => gmdate( 'c' ),
						'via'           => $via,
					)
				);
			}
		);
	}

	/**
	 * Collect the facts for an outstanding review job.
	 *
	 * @param int    $post_id Article ID.
	 * @param string $token   Submission token.
	 * @return array{queued:bool,context:?array<string,mixed>}
	 */
	function ec_blog_studio_review_job( int $post_id, string $token ): array {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main <= 0 || $post_id <= 0 || '' === $token ) {
			return array(
				'queued'  => false,
				'context' => null,
			);
		}
		return ec_with_blog(
			$main,
			static function () use ( $post_id, $token, $main ): array {
				$marker = get_post_meta( $post_id, '_ec_studio_review_dispatch', true );
				if ( ! is_array( $marker ) || ( $marker['token'] ?? '' ) !== $token || 'queued' !== ( $marker['state'] ?? '' ) ) {
					return array(
						'queued'  => false,
						'context' => null,
					);
				}
				$post = get_post( $post_id );
				if ( ! $post instanceof WP_Post || 'pending' !== $post->post_status || 'post' !== $post->post_type ) {
					return array(
						'queued'  => true,
						'context' => null,
					);
				}
				$submission = get_post_meta( $post_id, '_ec_studio_submission', true );
				$author_id  = (int) $post->post_author;
				$author     = $author_id > 0 ? get_userdata( $author_id ) : false;
				return array(
					'queued'  => true,
					'context' => array(
						'post_id'      => $post_id,
						'title'        => '' !== $post->post_title ? $post->post_title : '(untitled)',
						'edit_url'     => get_admin_url( $main, 'post.php?post=' . $post_id . '&action=edit' ),
						'author_name'  => $author ? (string) $author->display_name : '(unknown)',
						'author_id'    => $author_id,
						'submitted_at' => is_array( $submission ) && ! empty( $submission['submitted_at'] ) ? (string) $submission['submitted_at'] : '',
					),
				);
			}
		);
	}

	/**
	 * Pending articles by team members and administrators, regardless of provenance.
	 *
	 * @return array<int,array<string,mixed>> Queue rows.
	 */
	function ec_blog_pending_team_articles(): array {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main <= 0 ) {
			return array();
		}
		return ec_with_blog(
			$main,
			static function (): array {
				$rows            = array();
				$team_author_ids = get_users(
					array(
						'role__in' => ec_blog_review_author_roles(),
						'fields'   => 'ID',
					)
				);
				$team_author_ids = array_map( 'intval', $team_author_ids );
				if ( empty( $team_author_ids ) ) {
					return array();
				}

				$query = new \WP_Query(
					array(
						'post_type'      => 'post',
						'post_status'    => 'pending',
						'author__in'     => $team_author_ids,
						'orderby'        => 'modified',
						'order'          => 'DESC',
						'posts_per_page' => -1,
						'no_found_rows'  => true,
					)
				);

				foreach ( $query->posts as $post ) {
					if ( ! $post instanceof \WP_Post ) {
						$post = get_post( $post );
					}
					if ( ! $post instanceof \WP_Post ) {
						continue;
					}

					$submission = get_post_meta( $post->ID, '_ec_studio_submission', true );

					$submitted_at = is_array( $submission ) && ! empty( $submission['submitted_at'] )
					? (string) $submission['submitted_at']
					: '';

					$author_id   = (int) $post->post_author;
					$author_name = $author_id > 0 ? (string) get_the_author_meta( 'display_name', $author_id ) : '';

					$title = (string) get_the_title( $post );

					$rows[] = array(
						'id'           => (int) $post->ID,
						'author_id'    => $author_id,
						'title'        => '' !== $title ? $title : __( '(no title)', 'extrachill-blog' ),
						'author'       => '' !== $author_name ? $author_name : __( 'Unknown', 'extrachill-blog' ),
						'submitted_at' => $submitted_at,
						'modified_gmt' => (string) $post->post_modified_gmt,
						'edit_url'     => (string) get_edit_post_link( $post->ID, 'raw' ),
						'preview_url'  => (string) get_preview_post_link( $post ),
					);
				}
				return $rows;
			}
		);
	}

	/**
	 * Find an already stamped transcription article for callback recovery.
	 *
	 * @param int    $user_id Author ID.
	 * @param string $job_id  Provider job ID.
	 * @return int Article ID or zero.
	 */
	function ec_blog_find_transcription_article( int $user_id, string $job_id ): int {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main <= 0 || $user_id <= 0 || '' === $job_id ) {
			return 0;
		}
		return ec_with_blog(
			$main,
			static function () use ( $user_id, $job_id ): int {
				$ids = get_posts(
					array(
						'post_type'      => 'post',
						'author'         => $user_id,
						'fields'         => 'ids',
						'meta_key'       => '_studio_transcription_job_id',
						'meta_value'     => $job_id,
						'order'          => 'ASC',
						'orderby'        => 'ID',
						'post_status'    => 'any',
						'posts_per_page' => 1,
					)
				);
				return isset( $ids[0] ) ? (int) $ids[0] : 0;
			}
		);
	}

	/**
	 * Store private transcription metadata on the newly created article.
	 *
	 * @param int    $post_id  Article ID.
	 * @param string $filename Recording filename.
	 * @param string $job_id   Provider job ID.
	 * @param array  $stats    Provider statistics.
	 */
	function ec_blog_stamp_transcription_article( int $post_id, string $filename, string $job_id, array $stats ): void {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main <= 0 || $post_id <= 0 || '' === $job_id ) {
			return;
		}
		ec_with_blog(
			$main,
			static function () use ( $post_id, $filename, $job_id, $stats ): void {
				if ( 'post' !== get_post_type( $post_id ) ) {
					return;
				}
				update_post_meta( $post_id, '_studio_source_filename', $filename );
				update_post_meta( $post_id, '_studio_transcription_job_id', $job_id );
				update_post_meta( $post_id, '_studio_transcription_segments', isset( $stats['segments'] ) ? (int) $stats['segments'] : 0 );
				update_post_meta( $post_id, '_studio_transcription_duration_sec', isset( $stats['duration'] ) ? (float) $stats['duration'] : 0 );
				update_post_meta( $post_id, '_studio_transcription_has_speakers', ! empty( $stats['speakers'] ) ? '1' : '0' );
			}
		);
	}

	/** Return the roles whose pending articles enter the editorial queue. */
	function ec_blog_review_author_roles(): array {
		return array( 'extra_chill_team', 'extra_chill_pending', 'administrator' );
	}
}

if ( ! function_exists( 'ec_blog_roundup_photo' ) ) {
	/**
	 * Select a main-site recap photo and record its selection history.
	 *
	 * @param mixed  $ref      Attachment ID or 'auto'.
	 * @param string $location Location term ID or slug.
	 * @param int[]  $used     Attachments already selected for this roundup.
	 * @return array
	 */
	function ec_blog_roundup_photo( $ref, string $location, array $used ): array {
		$main = (int) ec_get_blog_id( 'main' );
		if ( $main < 1 || ( 'auto' !== $ref && ( ! is_numeric( $ref ) || (int) $ref < 1 ) ) ) {
			return array();
		}
		require_once __DIR__ . '/inc/core/contract-roundup-photos.php';
		return ec_with_blog( $main, static fn() => ec_blog_select_local_roundup_photo( $ref, $location, $used ) );
	}
}

if ( ! function_exists( 'ec_blog_roundup_photo_credit_for_content' ) ) {
	/**
	 * Extract a photo credit from an editorial recap or attachment metadata.
	 *
	 * @param string $content Recap HTML.
	 * @param array  $meta    Attachment image metadata.
	 * @param string $author  Fallback credit.
	 * @return array{photographer_name:string,photographer_instagram:string}
	 */
	function ec_blog_roundup_photo_credit_for_content( string $content, array $meta, string $author ): array {
		require_once __DIR__ . '/inc/core/contract-roundup-photos.php';
		$credit = ec_blog_roundup_photo_credit( $content, $meta, $author );
		return array(
			'photographer_name'      => (string) ( $credit['photographer_name'] ?? '' ),
			'photographer_instagram' => (string) ( $credit['photographer_instagram'] ?? '' ),
		);
	}
}
