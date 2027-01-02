<?php
/**
 * Page-cache invalidation for event edits that bypass the post save.
 *
 * @package ExtraChillEvents\Tests
 */

use DataMachineEvents\Abilities\EventUpdateAbilities;
use DataMachineEvents\Core\EventPerformers;

final class EventPageCacheTest extends WP_UnitTestCase {
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	private int $event;
	private array $purges = array();
	private array $saves  = array();

	public function set_up(): void {
		parent::set_up();
		extrachill_events_register_taxonomies();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->event = self::factory()->post->create(
			array(
				'post_type'    => 'data_machine_events',
				'post_status'  => 'draft', // Keep the booking publication guard out of these edits.
				'post_author'  => get_current_user_id(),
				'post_content' => '<!-- wp:data-machine-events/event-details /-->',
			)
		);
		add_action( 'extrachill_cache_purge_post', array( $this, 'record_purge' ), 10, 2 );
		add_action( 'save_post_data_machine_events', array( $this, 'record_save' ) );
	}

	public function record_purge( int $post_id, bool $permalink_only = false ): void {
		$this->purges[] = array( $post_id, $permalink_only );
	}

	public function record_save( int $post_id ): void {
		$this->saves[] = $post_id;
	}

	public function test_room_only_ability_edit_purges_once(): void {
		add_post_meta( $this->event, '_event_room', 'Main Room' );
		$this->assertSame( array( array( $this->event, true ) ), $this->purges );
		$this->assert_edit_purges_once( 'room', 'Pool House' );

		$this->purges = array();
		delete_post_meta( $this->event, '_event_room' );
		$this->assertSame( array( array( $this->event, true ) ), $this->purges );
	}

	public function test_room_meta_on_a_non_event_does_not_purge(): void {
		$post_id = self::factory()->post->create();
		add_post_meta( $post_id, '_event_room', 'Main Room' );
		update_post_meta( $post_id, '_event_room', 'Pool House' );
		delete_post_meta( $post_id, '_event_room' );
		$this->assertSame( array(), $this->purges );
	}

	public function test_artists_only_ability_edit_purges_once(): void {
		// Install the Events site's performer policy when plugin load order skipped it.
		add_filter( 'data_machine_events_performer_taxonomy', 'extrachill_events_performer_taxonomy' );
		if ( ! taxonomy_exists( 'artist' ) ) {
			register_taxonomy( 'artist', 'data_machine_events' );
		}
		$this->assert_edit_purges_once( 'artists', array( $this->term( EventPerformers::taxonomy() ) ) );
	}

	public function test_promoters_only_ability_edit_purges_once(): void {
		$this->assert_edit_purges_once( 'promoters', array( $this->term( 'promoter' ) ) );
	}

	public function test_venue_only_ability_edit_purges_once(): void {
		$this->assert_edit_purges_once( 'venue', $this->term( 'venue' ) );
	}

	public function test_featured_image_only_ability_edit_purges_once(): void {
		$upload = wp_upload_bits( 'event-cover.png', null, base64_decode( self::PNG ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- One-pixel image fixture.
		$this->assertFalse( $upload['error'] );
		$image = self::factory()->attachment->create_object( $upload['file'], 0, array( 'post_mime_type' => 'image/png' ) );
		$this->assertNotWPError( $image );
		$this->assert_edit_purges_once( 'featuredImage', $image );
	}

	private function term( string $taxonomy ): int {
		$term = self::factory()->term->create( array( 'taxonomy' => $taxonomy ) );
		$this->assertNotWPError( $term );
		return $term;
	}

	private function assert_edit_purges_once( string $field, $value ): void {
		$this->purges = array();
		$result       = ( new EventUpdateAbilities() )->executeUpdateEvent( array( 'event' => $this->event, $field => $value ) );
		$this->assertNotWPError( $result );
		$this->assertSame( 'updated', $result['results'][0]['status'], wp_json_encode( $result ) );
		$this->assertSame( array( $field ), $result['results'][0]['updated_fields'] );
		$this->assertSame( array(), $this->saves );
		$this->assertSame( array( array( $this->event, true ) ), $this->purges );
	}
}
