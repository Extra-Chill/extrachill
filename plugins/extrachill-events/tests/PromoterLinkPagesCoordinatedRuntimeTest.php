<?php

use PHPUnit\Framework\TestCase;

final class PromoterLinkPagesCoordinatedRuntimeTest extends TestCase {
	private function fixture( string $name ): array {
		$dependency = getenv( 'LINK_PAGES_WORKTREE' );
		if ( ! $dependency || ! is_file( $dependency . '/tests/bootstrap.php' ) ) {
			$this->markTestSkipped( 'Set LINK_PAGES_WORKTREE to the standalone API-v3 checkout.' );
		}
		$output  = array();
		$status  = 0;
		$command = 'LINK_PAGES_WORKTREE=' . escapeshellarg( $dependency ) . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/fixtures/' . $name );
		exec( $command, $output, $status );
		$this->assertSame( 0, $status, implode( "\n", $output ) );
		$result = json_decode( implode( "\n", $output ), true );
		$this->assertIsArray( $result );
		return $result;
	}

	/** A duplicate promoter provider is rejected before any registry mutates. */
	public function test_provider_registration_preflight_prevents_partial_state(): void {
		$result = $this->fixture( 'promoter-link-pages-registration-preflight.php' );
		$this->assertSame( 'duplicate_link_page_operation_provider', $result['error'] );
		$this->assertSame( array(), $result['owners'] );
		$this->assertSame( array( 'events-promoters' ), $result['operations'] );
		$this->assertSame( array(), $result['projections'] );
	}

	public function test_abilities_are_closed_and_deliberately_rest_visible(): void {
		$result = $this->fixture( 'promoter-link-pages-abilities.php' );
		$this->assertCount( 9, $result );
		foreach ( $result as $contract ) {
			$this->assertTrue( $contract['input_closed'] );
			$this->assertTrue( $contract['output_closed'] );
			$this->assertTrue( $contract['show_in_rest'] );
		}
		$links = $result['extrachill/save-promoter-link-page-links'];
		$this->assertSame(
			array(
				'sections'          => 10,
				'links_per_section' => 25,
				'id'                => 100,
				'section_title'     => 200,
				'link_text'         => 200,
				'link_url'          => 2048,
				'expires_at'        => 64,
				'output_links'      => 250,
				'output_sections'   => 10,
			),
			$links['limits']
		);
		$this->assertSame( 'invalid_promoter_link_page_links', $links['direct_error'] );
		$this->assertSame( 'invalid_promoter_link_page_links', $links['direct_length_error'] );
	}

	/** Failed drafting restores owner audit metadata or reports failed compensation. */
	public function test_revocation_draft_failure_compensates_owner_audit_metadata(): void {
		$result = $this->fixture( 'promoter-link-pages-revocation-compensation.php' );
		$this->assertSame( 'promoter_link_page_revocation_draft_failed', $result['restored']['error'] );
		$this->assertSame( array( 'state' => 'before' ), $result['restored']['audit'] );
		$this->assertSame( 'promoter_link_page_revocation_compensation_failed', $result['restore_failed']['error'] );
		$this->assertSame( 'promoter_link_page_revocation_draft_failed', $result['restore_failed']['cause'] );
	}

	public function test_promoter_and_venue_adapters_coordinate_with_stored_public_runtime(): void {
		$result = $this->fixture( 'promoter-link-pages-coordinated-runtime.php' );
		$this->assertTrue( $result['created'] );
		$this->assertSame( array( 'legacy_save' => 1, 'generic_save' => 1, 'generic_create' => 1 ), $result['created_hooks'] );
		$this->assertFalse( $result['winner_created'] );
		$this->assertSame( array( 'legacy_save' => 1, 'generic_save' => 0, 'generic_create' => 0 ), $result['winner_hooks'] );
		$this->assertSame( array( 'term:7:promoter:30' ), $result['owner'] );
		$this->assertTrue( $result['read'] );
		$this->assertTrue( $result['saved'] );
		$this->assertSame( '', $result['atomic_patch']['error'] );
		$this->assertSame( 'Promoter Atomic', $result['atomic_patch']['section_title'] );
		$this->assertSame( 'events', $result['atomic_patch']['default_tab_id'] );
		$this->assertSame( '#111111', $result['atomic_patch']['background_color'] );
		$this->assertTrue( $result['atomic_patch']['revision_changed'] );
		$this->assertSame( 'promoter_link_page_revision_conflict', $result['stale_save']['error'] );
		$this->assertSame( 'Promoter managed bio.', $result['stale_save']['bio'] );
		$this->assertSame( array( 'legacy_save' => 1, 'generic_save' => 1, 'generic_create' => 0 ), $result['saved_hooks'] );
		$this->assertTrue( $result['flat_output_valid'] );
		$this->assertTrue( $result['analytics'] );
		$this->assertSame( 4, $result['analytics_blog'] );
		$this->assertSame( 7, $result['caller_after'] );
		$this->assertSame( array_fill_keys( array( 1, 20, 21, 22, 12 ), 'promoter_authority_forbidden' ), $result['denials'] );
		$this->assertTrue( $result['principals']['allowed'] );
		$this->assertSame( 'promoter_authority_forbidden', $result['principals']['denied'] );
		$this->assertSame( 'promoter_authority_forbidden', $result['principals']['anonymous'] );
		$this->assertTrue( $result['principals']['fallback'] );
		$this->assertSame( 'promoter_link_page_final_hook_failed', $result['final_hook']['error'] );
		$this->assertSame( 'Promoter managed bio.', $result['final_hook']['bio'] );
		$this->assertSame( 'promoter_authority_forbidden', $result['unverified'] );
		$this->assertSame( 2, $result['discovery']['count'] );
		$this->assertSame( array( 30, 31 ), array_column( $result['discovery']['promoters'], 'promoter_term_id' ) );
		$this->assertArrayNotHasKey( 'followers', $result['discovery']['promoters'][0] );
		$this->assertSame( 'promoter_authority_forbidden', $result['revoked_during_lock'] );
		$this->assertSame( 'promoter_authority_forbidden', $result['revoked_before_lock'] );
		$this->assertTrue( $result['revocation_withdrawal'] );
		$this->assertSame( 'promoter_link_page_snapshot_save_failed', $result['rollback']['error'] );
		$this->assertSame( 'Promoter managed bio.', $result['rollback']['bio'] );
		$this->assertSame( array( 'legacy_save' => 0, 'generic_save' => 0, 'generic_create' => 0 ), $result['rollback']['hooks'] );
		$this->assertSame( 'link_page_save_failed', $result['failed_creation']['error'] );
		$this->assertSame( 0, $result['failed_creation']['page_id'] );
		$this->assertSame( array( 'legacy_save' => 0, 'generic_save' => 0, 'generic_create' => 0 ), $result['failed_creation']['hooks'] );
		$this->assertSame( '3:2026-08-24 13:00:00', $result['trusted_version'] );
		$this->assertSame( 'promoter_link_page_refresh_compensation_failed', $result['refresh_compensation'] );
		$this->assertSame( 'promoter_link_page_provision_compensation_failed', $result['provision_compensation'] );
		$this->assertSame( '1:2026-08-24 12:00:00', $result['cross_blog_refresh_version'] );
		$this->assertSame( array(), $result['principal_context'] );
		$this->assertSame( 'publish', $result['membership_status'] );
		$this->assertSame( 'promoter', $result['stored_projection']['body_attributes']['data-extrch-owner-type'] );
		$this->assertSame( 'Organization', $result['stored_projection']['seo']['schema'][0]['@type'] );
		$this->assertSame( 'ProfilePage', $result['stored_projection']['seo']['schema'][1]['@type'] );
		// The page owns content; the owner keeps the schema identity.
		$this->assertSame( 'Promoter managed bio.', $result['stored_projection']['bio'] );
		$this->assertSame( 'Promoter managed bio.', $result['stored_projection']['seo']['description'] );
		$this->assertSame( 'Independent music promoter.', $result['stored_projection']['seo']['schema'][0]['description'] );
		$this->assertArrayNotHasKey( 'data-extrch-artist-id', $result['stored_projection']['body_attributes'] );
		$this->assertArrayNotHasKey( 'data-extrch-venue-id', $result['stored_projection']['body_attributes'] );
		$this->assertSame( 'draft', $result['revoked_status'] );
		$this->assertSame( 'draft', $result['reverified_status'] );
		$this->assertSame( 'draft', $result['deleted_status'] );
		$this->assertSame( 'publish', $result['cross_blog_deleted_status'] );
		$this->assertSame( '', $result['cross_blog_deleted_audit'] );
		$this->assertSame( 'term:7:promoter:31', $result['deleted_audit']['owner_reference'] );
		$this->assertSame( 'draft_on_term_deleted', $result['deleted_audit']['policy'] );
		$this->assertSame( array( 'events-venues', 'events-promoters' ), $result['registries'][0] );
		$this->assertSame( array( 'events-venues', 'events-promoters' ), $result['registries'][1] );
		$this->assertSame( '/venue-settings', $result['management_route']['path'] );
		$this->assertSame( 'promoter:30', $result['management_route']['identity'] );
		$this->assertSame( 'promoter-link-page', $result['management_route']['fragment'] );
		$this->assertSame( array( false, false ), $result['http_functions'] );
	}

	public function test_layering_contract_has_no_generic_runtime_or_artist_venue_conflation(): void {
		$root  = dirname( __DIR__ );
		$runtime_provider = file_get_contents( $root . '/inc/Providers/LinkPagesProvider.php' );
		$engine           = file_get_contents( dirname( $root ) . '/extrachill-link-pages/inc/class-owned-link-pages.php' );
		$files            = file_get_contents( $root . '/inc/core/PromoterLinkPages.php' ) . file_get_contents( $root . '/inc/core/TeamTermLinkPages.php' ) . $engine . file_get_contents( $root . '/inc/Abilities/TeamTermLinkPageAbilities.php' ) . $runtime_provider;
		$this->assertStringNotContainsString( 'register_rest_route', $files );
		$this->assertStringNotContainsString( 'wp_remote_', $files );
		$this->assertStringNotContainsString( 'MusicGroup', $files );
		$this->assertStringNotContainsString( 'MusicVenue', $files );
		$this->assertStringNotContainsString( 'PostalAddress', $files );
		$this->assertStringNotContainsString( 'subscribe', strtolower( file_get_contents( $root . '/inc/core/PromoterLinkPages.php' ) . file_get_contents( $root . '/inc/core/TeamTermLinkPages.php' ) . $engine ) );
		$this->assertFileDoesNotExist( $root . '/inc/Abilities/PromoterLinkPageAbilities.php' );
		$this->assertFileDoesNotExist( $root . '/inc/Providers/PromoterLinkPagesProvider.php' );
		$this->assertStringContainsString( "'events-promoters' => array( '\\\\ExtraChillEvents\\\\Core\\\\PromoterLinkPages', 'promoter' )", $runtime_provider );
		$this->assertStringContainsString( "add_action( 'plugins_loaded', array( self::class, 'initialize' ), 30 )", $files );
		$this->assertStringContainsString( 'ec_save_link_page_persistence_composed_locked(', $files );
		$this->assertStringContainsString( 'ec_provision_owned_link_page_composed(', $files );
		$this->assertStringNotContainsString( 'ec_save_link_page_persistence_locked(', $files );
		$this->assertStringNotContainsString( 'ec_provision_owned_link_page(', $files );
		$this->assertStringContainsString( 'ec_validate_link_pages_runtime()', $runtime_provider );
		$this->assertStringNotContainsString( 'ReflectionFunction', $runtime_provider );
	}
}
