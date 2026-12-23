<?php
/**
 * IndexNow policy stays here; submission and settings belong to Data Machine.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Core;

use DataMachine\Core\PluginSettings;
use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Core\ec_seo_indexnow_is_meaningful_update;
use function ExtraChill\SEO\Core\ec_seo_indexnow_is_supported_post;
use function ExtraChill\SEO\Core\ec_seo_indexnow_submit_urls;
use function ExtraChill\SEO\Core\ec_seo_migrate_indexnow_key;
use function ExtraChill\SEO\Core\ec_seo_set_indexnow_key;

use const ExtraChill\SEO\Core\EC_SEO_OPTION_INDEXNOW_KEY;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class IndexNowDelegationTest extends SeoTestCase {

	private const ENDPOINT = 'https://api.indexnow.org/indexnow';

	/** Sites whose Data Machine settings were written through the options API. */
	private array $settings_writes = array();

	public function set_up(): void {
		parent::set_up();
		foreach ( array( 'add_option_datamachine_settings', 'update_option_datamachine_settings' ) as $hook ) {
			add_action(
				$hook,
				function (): void {
					$this->settings_writes[] = get_current_blog_id();
				}
			);
		}
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin );
		wp_set_current_user( $admin );
	}

	/** Configure IndexNow and accept submissions to the real endpoint. */
	private function enable_indexnow(): void {
		ec_seo_set_indexnow_key( 'test-key' );
		$this->http_responses[ self::ENDPOINT ] = self::http_response( 202 );
	}

	/** URL lists sent to IndexNow so far, clearing the record. */
	private function submissions(): array {
		$lists = array();
		foreach ( $this->http_requests as list( $url, $args ) ) {
			$this->assertSame( self::ENDPOINT, $url );
			$lists[] = json_decode( $args['body'], true )['urlList'];
		}
		$this->http_requests = array();
		return $lists;
	}

	public function test_submission_goes_only_through_the_data_machine_ability(): void {
		$this->enable_indexnow();
		$inputs = array();
		add_action(
			'wp_before_execute_ability',
			static function ( $name, $input ) use ( &$inputs ): void {
				$inputs[] = array( $name, $input );
			},
			10,
			2
		);

		$result = ec_seo_indexnow_submit_urls( array( 'https://extrachill.com/post/', '', 'https://extrachill.com/post/' ) );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 202, $result['status_code'] );
		$this->assertSame( array( array( 'datamachine/indexnow-submit', array( 'urls' => array( 'https://extrachill.com/post/' ) ) ) ), $inputs );
		$this->assertSame( array( array( 'https://extrachill.com/post/' ) ), $this->submissions() );
	}

	/** @expectedIncorrectUsage WP_Abilities_Registry::get_registered */
	public function test_no_direct_request_is_sent_when_the_ability_is_missing(): void {
		$this->enable_indexnow();
		$registry = \WP_Abilities_Registry::get_instance();
		$ability  = $registry->unregister( 'datamachine/indexnow-submit' );
		try {
			$result = ec_seo_indexnow_submit_urls( array( 'https://extrachill.com/post/' ) );
			$pinged = \ExtraChill\SEO\Abilities\extrachill_seo_ability_ping_indexnow( array( 'urls' => array( 'https://extrachill.com/post/' ) ) );
		} finally {
			$abilities = new \ReflectionProperty( $registry, 'registered_abilities' );
			$abilities->setValue( $registry, $abilities->getValue( $registry ) + array( 'datamachine/indexnow-submit' => $ability ) );
		}
		$this->assertSame( 'indexnow_unavailable', $result->get_error_code() );
		$this->assertTrue( is_wp_error( $pinged ) || empty( $pinged['success'] ) );
		$this->assertSame( array(), $this->submissions() );
	}

	/** Data Machine's own on-save submission is suppressed, so each change is sent once. */
	public function test_publish_update_and_delete_each_submit_once(): void {
		$this->enable_indexnow();
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$this->assertSame( array(), $this->submissions(), 'Drafts are not submitted.' );

		wp_update_post( array( 'ID' => $draft, 'post_status' => 'publish' ) );
		$url = get_permalink( $draft );
		$this->assertSame( array( array( $url ) ), $this->submissions() );

		wp_update_post( array( 'ID' => $draft ) );
		$this->assertSame( array(), $this->submissions(), 'Unchanged saves are ignored.' );

		wp_update_post( array( 'ID' => $draft, 'post_title' => 'A different title' ) );
		$this->assertSame( array( array( $url ) ), $this->submissions() );

		wp_delete_post( $draft, true );
		$this->assertSame( array( array( $url ) ), $this->submissions() );
	}

	public function test_generic_auto_submit_is_suppressed_at_the_owner_filter(): void {
		$callback = 'ExtraChill\\SEO\\Core\\ec_seo_indexnow_skip_generic_auto_submit';
		$this->assertSame( 10, has_filter( 'datamachine_indexnow_skip_auto_submit', $callback ) );
		$this->assertSame( 3, $GLOBALS['wp_filter']['datamachine_indexnow_skip_auto_submit']->callbacks[10][ $callback ]['accepted_args'] );
		$post = self::factory()->post->create_and_get();
		$this->assertTrue( apply_filters( 'datamachine_indexnow_skip_auto_submit', false, $post->ID, $post ) );
	}

	public function test_legacy_network_key_migrates_to_sites_without_a_canonical_key(): void {
		$main   = (int) ec_get_blog_id( 'main' );
		$artist = (int) ec_get_blog_id( 'artist' );
		$events = (int) ec_get_blog_id( 'events' );
		update_blog_option( $main, 'datamachine_settings', array() );
		update_blog_option( $artist, 'datamachine_settings', array( 'indexnow_api_key' => 'canonical-key' ) );
		update_blog_option( $events, 'datamachine_settings', array( 'indexnow_enabled' => true ) );
		update_blog_option( (int) ec_get_blog_id( 'link_pages' ), 'datamachine_settings', array( 'indexnow_api_key' => 'other-key' ) );
		update_site_option( EC_SEO_OPTION_INDEXNOW_KEY, 'legacy-key' );
		$this->assertSame( '', PluginSettings::get( 'indexnow_api_key', '' ) );
		$this->settings_writes = array();

		ec_seo_migrate_indexnow_key();

		$this->assertSame( 'legacy-key', get_blog_option( $main, 'datamachine_settings' )['indexnow_api_key'] );
		$this->assertSame( 'canonical-key', get_blog_option( $artist, 'datamachine_settings' )['indexnow_api_key'] );
		$this->assertFalse( get_site_option( EC_SEO_OPTION_INDEXNOW_KEY ) );
		$this->assertSame( array( 'indexnow_enabled' => true, 'indexnow_api_key' => 'legacy-key' ), get_blog_option( $events, 'datamachine_settings' ) );
		$this->assertSame( array( $main, $events ), $this->settings_writes, 'Each write runs in the site it migrates.' );
		$this->assertSame( $main, get_current_blog_id() );
		// Data Machine drops its cached settings from the option's update hook.
		$this->assertSame( 'legacy-key', PluginSettings::get( 'indexnow_api_key' ) );
	}

	public function test_config_writes_the_canonical_key_and_enabled_state(): void {
		update_option( 'datamachine_settings', array( 'indexnow_api_key' => 'old-key' ) );
		$this->assertSame( 'old-key', PluginSettings::get( 'indexnow_api_key' ) );
		$this->settings_writes = array();

		ec_seo_set_indexnow_key( 'replacement-key' );

		$this->assertSame(
			array( 'indexnow_api_key' => 'replacement-key', 'indexnow_enabled' => true ),
			get_option( 'datamachine_settings' )
		);
		$this->assertSame( array( get_current_blog_id() ), $this->settings_writes );
		$this->assertSame( 'replacement-key', PluginSettings::get( 'indexnow_api_key' ) );
		$this->assertTrue( PluginSettings::get( 'indexnow_enabled' ) );
	}

	public function test_only_publicly_queryable_posts_and_content_changes_qualify(): void {
		$published = self::factory()->post->create_and_get( array( 'post_title' => 'New title' ) );
		$before    = clone $published;
		$this->assertTrue( ec_seo_indexnow_is_supported_post( $published ) );
		$revision = get_post( wp_save_post_revision( $published->ID ) ?? _wp_put_post_revision( $published ) );
		$this->assertSame( 'revision', $revision->post_type );
		$this->assertFalse( ec_seo_indexnow_is_supported_post( $revision ) );
		$this->assertFalse( ec_seo_indexnow_is_meaningful_update( $published, $before ) );
		$before->post_title = 'Old title';
		$this->assertTrue( ec_seo_indexnow_is_meaningful_update( $published, $before ) );
	}
}
