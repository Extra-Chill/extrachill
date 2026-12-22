<?php
/**
 * Event perk settings: saving, guest list mode, pass artwork and its fallbacks.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Tests\Support\GuestListFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/GuestListFixtures.php';

final class EventPerkTest extends WP_UnitTestCase {
	use GuestListFixtures {
		set_up as set_up_events_site;
	}

	private int $event;
	private int $image;
	private int $poster;
	private int $document;

	public function set_up(): void {
		$this->set_up_events_site();
		$this->event    = $this->create_event( array( 'post_title' => 'Extra Chill Meetup' ) );
		$this->image    = $this->create_image( 'pass.png' );
		$this->poster   = $this->create_image( 'poster.png' );
		$this->document = $this->create_image( 'rider.pdf' );
		wp_set_current_user( $this->create_user( 'editor' ) );
	}

	private function post_save_request( array $fields ): array {
		return array_merge(
			array(
				'extrachill_event_perk_nonce_field' => wp_create_nonce( 'extrachill_event_perk_nonce' ),
			),
			$fields
		);
	}

	public function test_perk_disabled_by_default(): void {
		$this->assertFalse( extrachill_events_perk_enabled( $this->event ) );
		$this->assertSame( '', extrachill_events_get_perk_text( $this->event ) );
	}

	public function test_save_enables_perk_and_stores_text(): void {
		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_enabled' => '1',
				'extrachill_event_perk_text'    => 'First beer on Extra Chill',
			)
		);

		extrachill_events_save_event_perk( $this->event );

		$this->assertTrue( extrachill_events_perk_enabled( $this->event ) );
		$this->assertSame( 'First beer on Extra Chill', extrachill_events_get_perk_text( $this->event ) );
	}

	public function test_save_disables_perk_and_clears_text(): void {
		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_enabled' => '1',
				'extrachill_event_perk_text'    => 'First beer on Extra Chill',
			)
		);
		extrachill_events_save_event_perk( $this->event );

		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_text' => '',
			)
		);
		extrachill_events_save_event_perk( $this->event );

		$this->assertFalse( extrachill_events_perk_enabled( $this->event ) );
		$this->assertSame( '', extrachill_events_get_perk_text( $this->event ) );
	}

	public function test_save_stores_the_guest_list_mode(): void {
		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_enabled' => '1',
				'extrachill_event_perk_mode'    => 'host_list',
			)
		);
		extrachill_events_save_event_perk( $this->event );

		$this->assertSame( 'host_list', extrachill_events_get_perk_mode( $this->event ) );
	}

	public function test_save_password_mode_without_a_password_keeps_the_current_mode(): void {
		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_enabled' => '1',
				'extrachill_event_perk_mode'    => 'password',
			)
		);
		extrachill_events_save_event_perk( $this->event );

		$this->assertSame( 'going', extrachill_events_get_perk_mode( $this->event ) );
		$this->assertTrue( extrachill_events_perk_enabled( $this->event ), 'The rest of the save still applies.' );
	}

	public function test_save_password_mode_with_a_password(): void {
		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_enabled'  => '1',
				'extrachill_event_perk_mode'     => 'password',
				'extrachill_event_perk_password' => 'spooky',
			)
		);
		extrachill_events_save_event_perk( $this->event );

		$this->assertSame( 'password', extrachill_events_get_perk_mode( $this->event ) );
		$this->assertTrue( extrachill_events_perk_password_required( $this->event ) );
	}

	public function test_save_is_rejected_without_a_valid_nonce(): void {
		$_POST = array(
			'extrachill_event_perk_nonce_field' => 'not-the-right-nonce',
			'extrachill_event_perk_enabled'     => '1',
		);

		extrachill_events_save_event_perk( $this->event );

		$this->assertFalse( extrachill_events_perk_enabled( $this->event ) );
	}

	public function test_save_is_rejected_without_edit_capability(): void {
		wp_set_current_user( $this->create_user() );
		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_enabled' => '1',
			)
		);

		extrachill_events_save_event_perk( $this->event );

		$this->assertFalse( extrachill_events_perk_enabled( $this->event ) );
	}

	public function test_perk_text_is_truncated_to_the_maximum_length(): void {
		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_enabled' => '1',
				'extrachill_event_perk_text'    => str_repeat( 'x', EXTRACHILL_EVENTS_PERK_TEXT_MAXLEN + 50 ),
			)
		);

		extrachill_events_save_event_perk( $this->event );

		$this->assertSame(
			EXTRACHILL_EVENTS_PERK_TEXT_MAXLEN,
			strlen( extrachill_events_get_perk_text( $this->event ) )
		);
	}

	public function test_perk_meta_changes_purge_the_event_page(): void {
		$other     = $this->create_event();
		$unrelated = $this->create_event();
		$this->record_purges();

		update_post_meta( $this->event, EXTRACHILL_EVENTS_PERK_ENABLED_META, '1' );
		update_post_meta( $other, EXTRACHILL_EVENTS_PERK_TEXT_META, 'First beer' );
		delete_post_meta( $other, EXTRACHILL_EVENTS_PERK_TEXT_META );
		update_post_meta( $unrelated, '_some_other_meta', '1' );

		$this->assertSame( array( $this->event, $other, $other ), $this->purged );
	}

	public function test_pass_artwork_is_unset_by_default(): void {
		$this->assertSame( 0, extrachill_events_get_perk_image_id( $this->event ) );
		$this->assertSame( '', extrachill_events_get_perk_image_url( $this->event ) );
	}

	public function test_pass_artwork_stores_an_image_attachment(): void {
		$this->assertTrue( extrachill_events_set_perk_image_id( $this->event, $this->image ) );

		$this->assertSame( $this->image, extrachill_events_get_perk_image_id( $this->event ) );
		$this->assertSame( wp_get_attachment_url( $this->image ), extrachill_events_get_perk_image_url( $this->event ) );
	}

	public function test_pass_artwork_rejects_a_non_image_attachment(): void {
		$this->assertFalse( extrachill_events_set_perk_image_id( $this->event, $this->document ) );

		$this->assertSame( 0, extrachill_events_get_perk_image_id( $this->event ) );
		$this->assertFalse( metadata_exists( 'post', $this->event, EXTRACHILL_EVENTS_PERK_IMAGE_META ) );
	}

	public function test_pass_artwork_zero_clears_it(): void {
		extrachill_events_set_perk_image_id( $this->event, $this->image );
		$this->assertTrue( extrachill_events_set_perk_image_id( $this->event, 0 ) );

		$this->assertSame( 0, extrachill_events_get_perk_image_id( $this->event ) );
		$this->assertSame( '', extrachill_events_get_perk_image_url( $this->event ) );
	}

	public function test_pass_artwork_is_ignored_once_the_attachment_is_no_longer_an_image(): void {
		extrachill_events_set_perk_image_id( $this->event, $this->image );
		wp_delete_attachment( $this->image, true );

		$this->assertSame( 0, extrachill_events_get_perk_image_id( $this->event ) );
		$this->assertSame( '', extrachill_events_get_perk_image_url( $this->event ) );
	}

	public function test_save_stores_and_clears_pass_artwork(): void {
		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_enabled'  => '1',
				'extrachill_event_perk_image_id' => (string) $this->image,
			)
		);
		extrachill_events_save_event_perk( $this->event );
		$this->assertSame( $this->image, extrachill_events_get_perk_image_id( $this->event ) );

		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_enabled'  => '1',
				'extrachill_event_perk_image_id' => '0',
			)
		);
		extrachill_events_save_event_perk( $this->event );
		$this->assertSame( 0, extrachill_events_get_perk_image_id( $this->event ) );
	}

	public function test_save_without_the_artwork_field_keeps_the_current_image(): void {
		extrachill_events_set_perk_image_id( $this->event, $this->image );

		$_POST = $this->post_save_request(
			array(
				'extrachill_event_perk_enabled' => '1',
			)
		);
		extrachill_events_save_event_perk( $this->event );

		$this->assertSame( $this->image, extrachill_events_get_perk_image_id( $this->event ) );
	}

	public function test_pass_artwork_changes_purge_the_event_page(): void {
		$this->record_purges();

		extrachill_events_set_perk_image_id( $this->event, $this->image );

		$this->assertSame( array( $this->event ), $this->purged );
	}

	public function test_pass_image_defaults_to_the_event_poster(): void {
		set_post_thumbnail( $this->event, $this->poster );

		$this->assertSame( 'poster', extrachill_events_get_pass_image_source( $this->event ) );
		$this->assertSame( $this->poster, extrachill_events_get_pass_image_id( $this->event ) );
		$this->assertSame( wp_get_attachment_url( $this->poster ), extrachill_events_get_pass_image_url( $this->event ) );
		$this->assertSame( 'Extra Chill Meetup poster', extrachill_events_get_pass_image_alt( $this->event ) );
		// The explicit custom setting stays empty: the poster is a fallback, not a stored value.
		$this->assertSame( 0, extrachill_events_get_perk_image_id( $this->event ) );
	}

	public function test_custom_pass_image_overrides_the_poster(): void {
		set_post_thumbnail( $this->event, $this->poster );
		extrachill_events_set_perk_image_id( $this->event, $this->image );

		$this->assertSame( 'custom', extrachill_events_get_pass_image_source( $this->event ) );
		$this->assertSame( $this->image, extrachill_events_get_pass_image_id( $this->event ) );
		$this->assertSame( wp_get_attachment_url( $this->image ), extrachill_events_get_pass_image_url( $this->event ) );
	}

	public function test_pass_falls_back_to_the_event_card_without_custom_art_or_poster(): void {
		$this->assertSame( 'card', extrachill_events_get_pass_image_source( $this->event ) );
		$this->assertSame( 0, extrachill_events_get_pass_image_id( $this->event ) );
		$this->assertSame( '', extrachill_events_get_pass_image_url( $this->event ) );
	}

	public function test_a_non_image_poster_is_not_used_on_the_pass(): void {
		update_post_meta( $this->event, '_thumbnail_id', $this->document );

		$this->assertSame( 'card', extrachill_events_get_pass_image_source( $this->event ) );
		$this->assertSame( '', extrachill_events_get_pass_image_url( $this->event ) );
	}

	public function test_clearing_custom_art_falls_back_to_the_poster(): void {
		set_post_thumbnail( $this->event, $this->poster );
		extrachill_events_set_perk_image_id( $this->event, $this->image );
		extrachill_events_set_perk_image_id( $this->event, 0 );

		$this->assertSame( 'poster', extrachill_events_get_pass_image_source( $this->event ) );
		$this->assertSame( $this->poster, extrachill_events_get_pass_image_id( $this->event ) );
	}
}
