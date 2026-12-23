<?php

require_once __DIR__ . '/support/base-test-case.php';

final class ArtistStorageContractsTest extends EC_Artist_Platform_TestCase {
	public function test_binding_contracts_only_mutate_their_own_sides(): void {
		$profile = $this->create_artist_profile( 'Storage Contract Artist' );
		$term    = $this->create_artist_term( 'storage-contract-artist' );
		$main    = $this->main_blog_id();
		$artist  = $this->artist_blog_id();
		$caller  = get_current_blog_id();

		ec_artist_contract_set_term_binding( $profile, $term, $artist );
		ec_network_artist_set_profile_binding( $term, $profile, $main );
		$this->assertSame( $term, ec_artist_binding_read_profile( $profile, $artist )['term_id'] );
		$this->assertSame( $profile, ec_artist_binding_read_term( $term, $main )['profile_id'] );

		ec_artist_contract_delete_term_binding( $profile, $term + 1, $artist );
		ec_network_artist_delete_profile_binding( $term, $profile + 1, $main );
		$this->assertSame( $term, ec_artist_binding_read_profile( $profile, $artist )['term_id'] );
		$this->assertSame( $profile, ec_artist_binding_read_term( $term, $main )['profile_id'] );

		ec_artist_contract_delete_term_binding( $profile, $term, $artist );
		ec_network_artist_delete_profile_binding( $term, $profile, $main );
		$this->assertSame( 0, ec_artist_binding_read_profile( $profile, $artist )['term_id'] );
		$this->assertSame( 0, ec_artist_binding_read_term( $term, $main )['profile_id'] );
		$this->assertSame( $caller, get_current_blog_id() );
	}

	public function test_coverage_projection_returns_main_site_cards(): void {
		$main = $this->main_blog_id();
		$term = $this->create_artist_term( 'contract-coverage' );
		switch_to_blog( $main );
		try {
			$id = self::factory()->post->create( array( 'post_title' => 'Canonical Coverage', 'post_status' => 'publish' ) );
			wp_set_object_terms( $id, array( $term ), 'artist' );
			$url = get_permalink( $id );
		} finally {
			restore_current_blog();
		}

		switch_to_blog( $this->artist_blog_id() );
		try {
			$cards = ec_artist_coverage_gather_cards( 'contract-coverage', 1 );
			$this->assertCount( 1, $cards );
			$this->assertSame( 'Canonical Coverage', $cards[0]['title'] );
			$this->assertSame( $url, $cards[0]['permalink'] );
			$this->assertSame( $this->artist_blog_id(), get_current_blog_id() );
		} finally {
			restore_current_blog();
		}
	}

	public function test_events_mapping_is_idempotent_and_rejects_replacement(): void {
		$main = $this->main_blog_id();
		$term = $this->create_artist_term( 'contract-events-mapping' );
		$this->assertSame( 'saved', ec_network_artist_set_events_mapping( $term, 119, $main ) );
		$this->assertSame( 'saved', ec_network_artist_set_events_mapping( $term, 119, $main ) );
		$this->assertSame( 'conflict', ec_network_artist_set_events_mapping( $term, 120, $main ) );
		$this->assertSame( 119, ec_network_artist_events_mapping( $term, $main ) );
	}

	public function test_cron_cleanup_only_clears_the_target_sites_hook(): void {
		$artist = $this->artist_blog_id();
		$hook   = 'ec_test_artist_storage_contract';
		$time   = time() + HOUR_IN_SECONDS;
		wp_schedule_single_event( $time, $hook );
		switch_to_blog( $artist );
		try {
			wp_schedule_single_event( $time, $hook );
		} finally {
			restore_current_blog();
		}

		ec_network_clear_site_cron_hook( $hook, $artist );
		$this->assertSame( $time, wp_next_scheduled( $hook ) );
		switch_to_blog( $artist );
		try {
			$this->assertFalse( wp_next_scheduled( $hook ) );
		} finally {
			restore_current_blog();
			wp_clear_scheduled_hook( $hook );
		}
	}

	public function test_legacy_socials_round_trip_from_off_site(): void {
		$profile = $this->create_artist_profile( 'Storage Contract Socials' );
		$links   = array( array( 'type' => 'website', 'url' => 'https://example.com/' ) );
		$caller  = get_current_blog_id();
		$this->assertTrue( ec_artist_contract_save_legacy_socials( $profile, $links ) );
		$this->assertTrue( ec_artist_contract_save_legacy_socials( $profile, $links ) );
		$this->assertSame( $links, ec_artist_contract_legacy_socials( $profile ) );
		ec_artist_contract_delete_legacy_socials( $profile );
		$this->assertSame( array(), ec_artist_contract_legacy_socials( $profile ) );
		$this->assertSame( $caller, get_current_blog_id() );
	}
}
