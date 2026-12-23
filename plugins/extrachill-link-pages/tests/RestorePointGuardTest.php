<?php

require_once __DIR__ . '/support/LinkPagesTestCase.php';

final class RestorePointGuardTest extends LinkPagesTestCase {
	public function set_up(): void {
		parent::set_up();
		$this->create_link_page( 40, array( 'post_title' => 'Guarded Page', 'post_name' => 'guarded-page' ) );
	}


	private function populated(): array {
		return array(
			array(
				'id'            => '40-section-1',
				'section_title' => 'Listen',
				'links'         => array(
					array( 'id' => '40-link-1', 'link_text' => 'Song', 'link_url' => 'https://example.com/song' ),
					array( 'id' => '40-link-2', 'link_text' => 'Show', 'link_url' => 'https://example.com/show' ),
				),
			),
		);
	}

	public function test_populated_to_empty_is_refused_and_storage_untouched(): void {
		update_post_meta( 40, '_link_page_links', $this->populated() );
		$before = $this->stored_meta();
		$saved  = $this->spy_action( 'ec_link_page_persistence_saved' );
		$this->assertSame( 'link_page_refuses_silent_empty', $this->error_code( ec_save_link_page_persistence( 40, array( 'links' => array() ) ) ) );
		$this->assertSame( $before, $this->stored_meta() );
		$this->assertCount( 0, $saved );
	}

	public function test_sectioned_payload_without_links_is_refused_before_id_assignment(): void {
		update_post_meta( 40, '_link_page_links', $this->populated() );
		$before = $this->stored_meta();
		$this->assertSame( 'link_page_refuses_silent_empty', $this->error_code( ec_save_link_page_persistence( 40, array( 'links' => array( array( 'id' => 'new-9', 'section_title' => 'Gigs', 'links' => array() ) ) ) ) ) );
		$this->assertSame( $before, $this->stored_meta() );
	}

	public function test_populated_to_empty_with_explicit_intent_succeeds_and_stashes(): void {
		update_post_meta( 40, '_link_page_links', $this->populated() );
		$this->assertSame( 'link_page_refuses_silent_empty', $this->error_code( ec_save_link_page_persistence( 40, array( 'links' => array(), 'allow_empty' => 1 ) ) ) );
		$result = ec_save_link_page_persistence( 40, array( 'links' => array(), 'allow_empty' => true ) );
		$this->assertIsArray( $result );
		$this->assertSame( array(), $result['links'] );
		$this->assertSame( array(), get_post_meta( 40, '_link_page_links', true ) );
		$this->assertSame( $this->populated(), get_post_meta( 40, '_link_page_links_previous', true ) );
		$this->assertEqualsWithDelta( time(), strtotime( get_post_meta( 40, '_link_page_links_previous_stored_at', true ) . ' UTC' ), 60 );
	}

	public function test_empty_to_populated_is_unaffected_and_writes_no_restore_point(): void {
		$this->assertNull( ec_read_link_page_persistence( 40 )['previous_links'] );
		$this->assertIsArray( ec_save_link_page_persistence( 40, array( 'links' => $this->populated() ) ) );
		$this->assertSame( $this->populated(), get_post_meta( 40, '_link_page_links', true ) );
		$this->assertFalse( metadata_exists( 'post', 40, '_link_page_links_previous' ) );
		$this->assertFalse( metadata_exists( 'post', 40, '_link_page_links_previous_stored_at' ) );
	}

	public function test_populated_to_different_stashes_prior_value_and_identical_resave_preserves_it(): void {
		update_post_meta( 40, '_link_page_links', $this->populated() );
		$updated = array(
			array(
				'id'            => '40-section-1',
				'section_title' => 'Listen',
				'links'         => array( array( 'id' => '40-link-1', 'link_text' => 'New', 'link_url' => 'https://example.com/new' ) ),
			),
		);
		$this->assertIsArray( ec_save_link_page_persistence( 40, array( 'links' => $updated ) ) );
		$this->assertSame( $updated, get_post_meta( 40, '_link_page_links', true ) );
		$this->assertSame( $this->populated(), get_post_meta( 40, '_link_page_links_previous', true ) );
		$this->assertIsArray( ec_save_link_page_persistence( 40, array( 'links' => $updated ) ) );
		$this->assertSame( $this->populated(), get_post_meta( 40, '_link_page_links_previous', true ) );
	}

	public function test_previous_links_are_retrievable_through_the_read_surface(): void {
		update_post_meta( 40, '_link_page_links', $this->populated() );
		ec_save_link_page_persistence( 40, array( 'links' => array(), 'allow_empty' => true ) );
		$previous = ec_get_link_page_previous_links( 40 );
		$this->assertSame( $this->populated(), $previous['links'] );
		$this->assertSame( get_post_meta( 40, '_link_page_links_previous_stored_at', true ), $previous['stored_at'] );
		$this->assertSame( $previous, ec_read_link_page_persistence( 40 )['previous_links'] );
		$this->create_link_page( 41 );
		$this->assertNull( ec_get_link_page_previous_links( 41 ) );
		$this->assertSame( 'invalid_link_page', $this->error_code( ec_get_link_page_previous_links( 99 ) ) );
	}

	public function test_legacy_flat_storage_is_counted_and_stashed_verbatim(): void {
		$legacy = array( array( 'id' => '', 'link_text' => 'Old', 'link_url' => 'https://example.com/old' ) );
		update_post_meta( 40, '_link_page_links', $legacy );
		$this->assertSame( 'link_page_refuses_silent_empty', $this->error_code( ec_save_link_page_persistence( 40, array( 'links' => array() ) ) ) );
		$this->assertSame( $legacy, get_post_meta( 40, '_link_page_links', true ) );
		$this->assertIsArray( ec_save_link_page_persistence( 40, array( 'links' => array(), 'allow_empty' => true ) ) );
		$this->assertSame( $legacy, get_post_meta( 40, '_link_page_links_previous', true ) );
	}

	public function test_operation_save_refuses_silent_empty_and_intent_flows_through(): void {
		$this->create_profile();
		$this->assertTrue( ec_assign_link_page_owner( 40, 'post:4:profile:20' ) );
		update_post_meta( 40, '_link_page_links', $this->populated() );
		ec_register_link_page_operation_provider( 'passthrough', static function () {
			return array(
				'authorize' => '__return_true',
				'read'      => static function ( $target ) { return $target; },
				'save'      => static function ( $target, $data ) { return ec_save_link_page_persistence( $target['link_page_id'], $data ); },
			);
		} );
		$this->assertSame( 'link_page_refuses_silent_empty', $this->error_code( ec_save_link_page( 40, array( 'links' => array() ) ) ) );
		$this->assertSame( $this->populated(), get_post_meta( 40, '_link_page_links', true ) );
		$this->assertIsArray( ec_save_link_page( 40, array( 'links' => array(), 'allow_empty' => true ) ) );
		$this->assertSame( array(), get_post_meta( 40, '_link_page_links', true ) );
		$this->assertSame( $this->populated(), get_post_meta( 40, '_link_page_links_previous', true ) );
	}

	public function test_expiration_cleanup_may_empty_a_page_and_stashes_the_prior_value(): void {
		update_post_meta( 40, '_link_page_links', $this->populated() );
		update_post_meta( 40, '_link_page_links_previous', $this->populated() );
		update_post_meta( 40, '_link_expiration_enabled', '1' );
		$expired = array(
			array(
				'id'            => '40-section-1',
				'section_title' => 'Listen',
				'links'         => array(
					array( 'id' => '40-link-1', 'link_text' => 'Song', 'link_url' => 'https://example.com/song', 'expires_at' => '2020-01-01' ),
					array( 'id' => '40-link-2', 'link_text' => 'Show', 'link_url' => 'https://example.com/show', 'expires_at' => '2020-01-01' ),
				),
			),
		);
		update_post_meta( 40, '_link_page_links', $expired );
		$this->assertTrue( ec_cleanup_expired_link_page_links() );
		$this->assertSame( array(), get_post_meta( 40, '_link_page_links', true ) );
		$this->assertSame( $expired, get_post_meta( 40, '_link_page_links_previous', true ) );
	}

	public function test_restore_point_write_failure_refuses_the_overwrite(): void {
		$stored = $this->populated();
		update_post_meta( 40, '_link_page_links', $stored );
		$updated = array(
			array(
				'id'            => '40-section-1',
				'section_title' => 'Listen',
				'links'         => array( array( 'id' => '40-link-1', 'link_text' => 'New', 'link_url' => 'https://example.com/new' ) ),
			),
		);
		add_filter( 'update_post_metadata', static fn( $check, $id, $key ) => '_link_page_links_previous' === $key ? false : $check, 10, 3 );
		$this->assertSame( 'link_page_restore_point_failed', $this->error_code( ec_save_link_page_persistence( 40, array( 'bio' => 'Changed', 'links' => $updated ) ) ) );
		$this->assertSame( $stored, get_post_meta( 40, '_link_page_links', true ) );
		$this->assertSame( '', get_post_meta( 40, '_link_page_bio_text', true ) );
	}
}
