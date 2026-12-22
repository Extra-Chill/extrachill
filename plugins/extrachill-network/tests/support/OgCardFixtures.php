<?php
/**
 * Real share card posts for the OG card tests.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

namespace ExtraChillNetwork\Tests\Support;

use ExtraChillNetwork\OgCards\OgCardGenerationTask;

/**
 * Maps test post types to the real event card template and tracks renders.
 */
trait OgCardFixtures {

	/**
	 * Renders of the event card template so far.
	 *
	 * @var int
	 */
	private int $renders = 0;

	/**
	 * Map two post types to the event template, with the post title as card data.
	 */
	public function set_up() {
		parent::set_up();
		$this->empty_bucket();
		foreach ( array( 'og_card_test', 'og_card_bulk' ) as $post_type ) {
			register_post_type( $post_type, array( 'public' => true ) );
			add_filter(
				"extrachill_og_card_data_{$post_type}",
				static fn( array $data, \WP_Post $post ): array => array(
					'event_name' => $post->post_title,
					'date_label' => 'Jan 2, 2030',
				) + $data,
				10,
				2
			);
		}
		add_filter(
			'extrachill_og_card_template_map',
			static fn( array $map ): array => $map + array(
				'og_card_test' => 'event_og_card',
				'og_card_bulk' => 'event_og_card',
			)
		);
		add_filter(
			'datamachine/image_template/brand_tokens', // phpcs:ignore WordPress.NamingConventions.ValidHookName -- Data Machine's hook.
			function ( $tokens, $template_id ) {
				$this->renders += 'event_og_card' === $template_id ? 1 : 0;
				return $tokens;
			},
			10,
			2
		);
	}

	/**
	 * Remove the rendered files and test post types.
	 */
	public function tear_down() {
		$this->empty_bucket();
		unregister_post_type( 'og_card_test' );
		unregister_post_type( 'og_card_bulk' );
		parent::tear_down();
	}

	/**
	 * Absolute path of the card directory.
	 */
	private function bucket(): string {
		return trailingslashit( wp_upload_dir()['basedir'] ) . OgCardGenerationTask::CACHE_BUCKET;
	}

	/**
	 * Delete every card file.
	 */
	private function empty_bucket(): void {
		array_map( 'wp_delete_file', $this->card_files() );
	}

	/**
	 * Card files on disk.
	 *
	 * @param string $pattern Glob pattern in the card directory.
	 * @return string[]
	 */
	private function card_files( string $pattern = '*.png' ): array {
		$files = glob( $this->bucket() . '/' . $pattern );
		return $files ? $files : array();
	}

	/**
	 * Write a file into the card directory.
	 *
	 * @param string $name  File name.
	 * @param string $bytes Contents.
	 * @param int    $age   Age in seconds.
	 * @return string Absolute path.
	 */
	private function put_card_file( string $name, string $bytes, int $age = 0 ): string {
		wp_mkdir_p( $this->bucket() );
		$path = $this->bucket() . '/' . $name;
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->age_file( $path, $age );
		return $path;
	}

	/**
	 * Backdate a file.
	 *
	 * @param string $path Absolute path.
	 * @param int    $age  Age in seconds.
	 */
	private function age_file( string $path, int $age ): void {
		touch( $path, time() - $age ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Test fixture.
		clearstatcache();
	}

	/**
	 * Create a post of a carded type.
	 *
	 * @param string $title     Title, which is the card data.
	 * @param string $post_type Post type.
	 * @param string $status    Post status.
	 */
	private function card_post( string $title, string $post_type = 'og_card_test', string $status = 'publish' ): \WP_Post {
		return self::factory()->post->create_and_get(
			array(
				'post_title'  => $title,
				'post_type'   => $post_type,
				'post_status' => $status,
			)
		);
	}

	/**
	 * Change a post's title and return the fresh post.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string   $title New title.
	 */
	private function retitle( \WP_Post $post, string $title ): \WP_Post {
		wp_update_post(
			array(
				'ID'         => $post->ID,
				'post_title' => $title,
			)
		);
		return get_post( $post->ID );
	}
}
