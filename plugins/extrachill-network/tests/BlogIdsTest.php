<?php
/**
 * Canonical site IDs, ec_with_blog() and the core readers that use it.
 *
 * @package ExtraChillNetwork
 */

require_once __DIR__ . '/support/NetworkSiteFixtures.php';

final class BlogIdsTest extends WP_UnitTestCase {
	use NetworkSiteFixtures {
		set_up as private set_up_network_sites;
	}

	/** An ID that exists only on the Events site. */
	private const REMOTE_ID = 90019;

	protected static function network_site_keys(): array {
		return array( 'events' );
	}

	public function set_up() {
		$this->set_up_network_sites();
		$this->set_permalink_structure( '/%postname%/' );
		$this->on_site(
			'events',
			static function (): void {
				update_option( 'permalink_structure', '/%postname%/' );
				delete_option( 'rewrite_rules' ); // Rebuilt for the new structure on first use.
			}
		);
	}

	/** Create a post on the Events site under an ID the main site does not have. */
	private function create_remote_post( array $args = array() ): void {
		$created = $this->on_site(
			'events',
			static fn (): int => self::factory()->post->create(
				array_merge(
					array(
						'import_id'  => self::REMOTE_ID,
						'post_title' => 'Remote article',
					),
					$args
				)
			)
		);
		$this->assertSame( self::REMOTE_ID, $created );
	}

	public function test_link_pages_resolve_to_their_dedicated_site(): void {
		$this->assertSame( 13, ec_get_blog_id( 'link_pages' ) );
		$this->assertSame( 13, ec_get_domain_map()['extrachill.link'] );
		$this->assertSame( 'https://extrachill.link', ec_get_site_url( 'link_pages' ), 'The canonical URL uses the apex domain.' );
		$this->assertSame( 13, apply_filters( 'ec_link_page_storage_blog_id', 0 ) );
	}

	public function test_callback_runs_on_the_target_blog(): void {
		$switches = $this->count_blog_switches(
			fn () => $this->assertSame( EC_BLOG_ID_EVENTS, ec_with_blog( EC_BLOG_ID_EVENTS, 'get_current_blog_id' ) )
		);

		$this->assertSame( 1, $switches );
		$this->assert_blog_context( 1, 0 );
	}

	public function test_no_switch_on_the_target_blog_or_for_a_non_positive_id(): void {
		$switches = $this->count_blog_switches(
			function (): void {
				$this->assertSame( 'same', ec_with_blog( 1, static fn () => 'same' ) );
				$this->assertSame( 'none', ec_with_blog( 0, static fn () => 'none' ) );
			}
		);

		$this->assertSame( 0, $switches );
	}

	public function test_blog_is_restored_when_the_callback_throws(): void {
		$caught = null;
		try {
			ec_with_blog(
				EC_BLOG_ID_EVENTS,
				static function (): void {
					throw new RuntimeException( 'boom' );
				}
			);
		} catch ( RuntimeException $e ) {
			$caught = $e->getMessage();
		}

		$this->assertSame( 'boom', $caught );
		$this->assert_blog_context( 1, 0 );
	}

	public function test_urls_resolve_on_the_target_site_only(): void {
		$this->create_remote_post();
		$url = 'https://events.extrachill.com/remote-article/';

		$this->assertSame( self::REMOTE_ID, ec_network_url_to_post_id( EC_BLOG_ID_EVENTS, $url ) );
		$this->assertSame( 0, ec_network_url_to_post_id( 1, $url ) );
		$this->assert_blog_context( 1, 0 );
	}

	public function test_post_summary_has_plain_values_and_the_target_permalink(): void {
		$author = self::factory()->user->create();
		$this->create_remote_post( array( 'post_author' => $author ) );

		$this->assertSame(
			array(
				'post_type'   => 'post',
				'post_status' => 'publish',
				'post_author' => $author,
				'post_title'  => 'Remote article',
				'post_name'   => 'remote-article',
				'url'         => 'https://events.extrachill.com/remote-article/',
			),
			ec_network_post_summary( EC_BLOG_ID_EVENTS, self::REMOTE_ID, true )
		);
		$this->assertNull( ec_network_post_summary( 1, self::REMOTE_ID ), 'The post does not exist on main.' );
		$this->assert_blog_context( 1, 0 );
	}

	public function test_category_names_come_from_the_target_site(): void {
		$this->create_remote_post();
		$category = $this->on_site(
			'events',
			static function (): int {
				$term_id = self::factory()->category->create( array( 'name' => 'Local category' ) );
				wp_set_post_categories( self::REMOTE_ID, array( $term_id ) );
				return $term_id;
			}
		);

		$this->assertSame( array( $category => 'Local category' ), ec_network_post_category_names( EC_BLOG_ID_EVENTS, self::REMOTE_ID ) );
		$this->assertSame( array(), ec_network_post_category_names( 1, self::REMOTE_ID ) );
		$this->assert_blog_context( 1, 0 );
	}

	public function test_image_size_resolves_on_the_attachment_site(): void {
		$expected = $this->on_site(
			'events',
			static function (): string {
				self::factory()->attachment->create(
					array(
						'import_id'      => self::REMOTE_ID,
						'file'           => 'photo.jpg',
						'post_mime_type' => 'image/jpeg',
					)
				);
				wp_update_attachment_metadata(
					self::REMOTE_ID,
					array(
						'width'  => 2000,
						'height' => 1000,
						'file'   => 'photo.jpg',
						'sizes'  => array(
							'large' => array(
								'file'      => 'photo-1024x512.jpg',
								'width'     => 1024,
								'height'    => 512,
								'mime-type' => 'image/jpeg',
							),
						),
					)
				);
				return wp_get_upload_dir()['baseurl'] . '/photo-1024x512.jpg';
			}
		);

		$this->assertStringStartsWith( 'https://events.extrachill.com/', $expected );
		$this->assertSame( $expected, ec_network_attachment_image_url( EC_BLOG_ID_EVENTS, self::REMOTE_ID, 'large' ) );
		$this->assertSame( '', ec_network_attachment_image_url( 1, self::REMOTE_ID, 'large' ) );
		$this->assert_blog_context( 1, 0 );
	}

	public function test_sitemap_target_uses_each_sites_settings(): void {
		update_option( 'blogname', 'Main site' );
		update_option( 'blog_public', '0' );
		$this->on_site(
			'events',
			static function (): void {
				update_option( 'blogname', 'Events site' );
				update_option( 'blog_public', '1' );
			}
		);

		$this->assertSame(
			array(
				'label'     => 'Events site',
				'index_url' => 'https://events.extrachill.com/wp-sitemap.xml',
			),
			ec_network_sitemap_target( EC_BLOG_ID_EVENTS )
		);
		$this->assertSame(
			array(
				'label'     => 'Main site',
				'index_url' => '',
			),
			ec_network_sitemap_target( 1 ),
			'A private site has no sitemap target.'
		);
		$this->assert_blog_context( 1, 0 );
	}
}
