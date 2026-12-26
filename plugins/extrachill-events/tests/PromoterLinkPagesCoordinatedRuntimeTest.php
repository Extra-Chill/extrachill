<?php
/**
 * Promoter Link Pages on the real Link Pages plugin.
 *
 * @package ExtraChillEvents\Tests
 */

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use ExtraChillEvents\Core\PromoterAuthorityRepository;
use ExtraChillEvents\Core\PromoterLinkPages;
use ExtraChillEvents\Providers\LinkPagesProvider;
use ExtraChillEvents\Tests\Support\TeamLinkPageFixtures;

require_once __DIR__ . '/Support/EventsSiteFixtures.php';
require_once __DIR__ . '/Support/GuestListFixtures.php';
require_once __DIR__ . '/Support/TeamLinkPageFixtures.php';

/** Covers promoter ownership, authority changes, failures, discovery and public output. */
final class PromoterLinkPagesCoordinatedRuntimeTest extends WP_UnitTestCase {
	use TeamLinkPageFixtures {
		set_up as set_up_link_pages;
	}

	private const DENIED = 'promoter_authority_forbidden';

	/** @var int Verified promoter term ID. */
	private int $promoter;

	/** @var int Second verified promoter term ID. */
	private int $other_promoter;

	/** @var int Owner of the first promoter. */
	private int $owner;

	/** @var int Owner of the second promoter only. */
	private int $other_owner;

	/** @var int Site administrator on no team. */
	private int $admin;

	/** Verify two promoters with one owner each, and act as the first. */
	public function set_up(): void {
		$this->set_up_link_pages();
		$this->admin          = $this->create_user( 'administrator' );
		$this->owner          = $this->create_staff_user();
		$this->other_owner    = $this->create_staff_user();
		$this->promoter       = $this->create_term( 'promoter', 'Extra Chill' );
		$this->other_promoter = $this->create_term( 'promoter', 'Other Promoter' );
		wp_update_term( $this->promoter, 'promoter', array( 'description' => 'Independent music promoter.' ) );
		update_term_meta( $this->promoter, '_promoter_url', 'https://promoter.example' );
		foreach ( array(
			$this->promoter       => $this->owner,
			$this->other_promoter => $this->other_owner,
		) as $promoter => $owner ) {
			$this->assertNotWPError( $this->authority()->verify( $promoter, $owner, $this->admin ) );
		}
		wp_set_current_user( $this->owner );
	}

	/** Promoter authority storage. */
	private function authority(): PromoterAuthorityRepository {
		return new PromoterAuthorityRepository();
	}

	/** Owner reference of the first promoter. */
	private function reference(): string {
		return PromoterLinkPages::owner_reference( $this->promoter );
	}

	/** Provision the first promoter's page and return its ID. */
	private function provision(): int {
		$created = $this->run_link_page_ability( 'provision-promoter-link-page', array( 'promoter_term_id' => $this->promoter ) );
		$this->assertNotWPError( $created );
		$this->assertTrue( $created['created'] );
		return $created['link_page']['link_page_id'];
	}

	/** Read the first promoter's page as the current user. */
	private function read() {
		return ec_read_link_page( $this->reference() );
	}

	/** Save the first promoter's page through the generic Link Pages operation. */
	private function save( array $data ) {
		return ec_save_link_page( $this->reference(), $data );
	}

	/** Stored bio of a page. */
	private function bio( int $page_id ): string {
		return $this->page_meta( $page_id, '_link_page_bio_text' );
	}

	/** Source version of the stored snapshot. */
	private function snapshot_version( int $page_id ): string {
		return $this->page_meta( $page_id, PromoterLinkPages::SNAPSHOT_META_KEY )['source']['version'];
	}

	/** A duplicate promoter provider is detected before any registry changes. */
	public function test_provider_registration_preflight_prevents_partial_state(): void {
		$this->assert_registration_preflight( 'events-promoters' );
	}

	/** Every ability has a closed schema, is visible in REST, and enforces its limits. */
	public function test_ability_contracts_are_closed_and_bounded(): void {
		$this->assert_ability_contracts( 'promoter', array( 'list-approved-promoters' ) );
	}

	/** Creating the page announces its starting tabs, then the finished page once; provisioning again reuses it. */
	public function test_member_provisions_and_reads_one_page(): void {
		$page_id = 0;
		$created = $this->success_hooks(
			function () use ( &$page_id ): void {
				$page_id = $this->provision();
			}
		);
		$again   = null;
		$reused  = $this->success_hooks(
			function () use ( &$again ): void {
				$again = PromoterLinkPages::provision( $this->promoter );
			}
		);
		$this->assertSame( array( 1, 2, 1 ), $created );
		$this->assertSame( array( 1, 0, 0 ), $reused );
		$this->assertFalse( $again['created'] );
		$this->assertSame( $page_id, $again['link_page']['link_page_id'] );

		$events = (int) ec_get_blog_id( 'events' );
		$this->assertSame( "term:$events:promoter:$this->promoter", $this->reference() );
		$this->assertSame( array( $this->reference() ), $this->on_storage( static fn() => ec_get_stored_link_page_owner_references( $page_id ) ) );
		$this->assertSame( $this->promoter, $this->read()['promoter']['term_id'] );

		$url = wp_parse_url( PromoterLinkPages::management_url( $this->promoter ) );
		wp_parse_str( $url['query'], $query );
		$this->assertStringEndsWith( '/venue-settings', $url['path'] );
		$this->assertSame( 'promoter:' . $this->promoter, $query['identity'] );
		$this->assertSame( 'promoter-link-page', $url['fragment'] );
	}

	/** Only active members of the exact verified promoter have access. */
	public function test_everyone_else_is_denied(): void {
		$page_id = $this->provision();
		$venue   = $this->create_term( 'venue', 'The Royal American' );
		$venue_owner = $this->create_staff_user();
		$this->add_team_member( 'venue', $venue, $venue_owner, true );
		foreach ( array(
			'administrator'  => $this->admin,
			'venue owner'    => $venue_owner,
			'invited'        => $this->create_promoter_member( $this->promoter, false, 'invited' ),
			'revoked'        => $this->create_promoter_member( $this->promoter, false, 'revoked' ),
			'other promoter' => $this->other_owner,
			'signed out'     => 0,
		) as $label => $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertNotTrue( wp_get_ability( 'extrachill/get-promoter-link-page' )->check_permissions( array( 'promoter_term_id' => $this->promoter ) ), $label );
			$this->assert_error( self::DENIED, $this->read(), $label );
			$this->assert_error( self::DENIED, $this->save( array( 'bio' => 'Outsider' ) ), $label );
		}
		$this->assertSame( 'Independent music promoter.', $this->bio( $page_id ) );

		wp_set_current_user( $this->owner );
		$unverified = $this->create_term( 'promoter', 'Imported Scraper' );
		$this->add_team_member( 'promoter', $unverified, $this->owner, true );
		$this->assert_error( self::DENIED, PromoterLinkPages::provision( $unverified ) );
	}

	/** An agent has the access of the user it acts for, not of the signed-in user. */
	public function test_agents_use_the_represented_user(): void {
		$this->provision();
		wp_set_current_user( $this->other_owner );
		$this->as_principal( $this->owner );
		$this->assertSame( $this->promoter, $this->read()['promoter']['term_id'] );

		wp_set_current_user( $this->owner );
		$this->as_principal( $this->other_owner );
		$this->assert_error( self::DENIED, $this->read() );

		$this->as_web_request();
		$nobody = new WP_Agent_Execution_Principal( 0, 'test-agent', WP_Agent_Execution_Principal::AUTH_SOURCE_SYSTEM, WP_Agent_Execution_Principal::REQUEST_CONTEXT_CLI );
		add_filter( 'agents_api_execution_principal', static fn() => $nobody, 99 );
		$this->assert_error( self::DENIED, $this->read() );

		$this->as_web_request();
		$this->assertSame( $this->promoter, $this->read()['promoter']['term_id'] );
	}

	/** One patch saves every field with one set of success hooks, and an old revision changes nothing. */
	public function test_patch_saves_once_and_refuses_stale_revisions(): void {
		$page_id = $this->provision();
		$first   = $this->read()['link_page']['revision'];
		$this->assertSame( 'Promoter managed bio.', $this->save( array( 'bio' => 'Promoter managed bio.' ) )['link_page']['bio'] );
		$this->add_tabs( $page_id );
		$before  = $this->read()['link_page']['revision'];
		$patched = null;
		$hooks   = $this->success_hooks(
			function () use ( &$patched, $before, $first ): void {
				$patched = $this->run_link_page_ability(
					'patch-promoter-link-page',
					array(
						'promoter_term_id'  => $this->promoter,
						'expected_revision' => $before,
						'default_tab_id'    => 'events',
						'links'             => array( $this->link_section( 'Promoter Atomic', 'Atomic Link', 'https://promoter.example/atomic' ) ),
						'css_vars'          => array( '--link-page-background-color' => '#111111' ),
					)
				);
				$this->assert_error(
					'promoter_link_page_revision_conflict',
					$this->save(
						array(
							'expected_revision' => $first,
							'bio'               => 'Stale promoter overwrite.',
						)
					)
				);
			}
		);
		$this->assertNotWPError( $patched );
		$this->assertSame( array( 1, 1, 0 ), $hooks );
		$this->assertSame( 'Promoter Atomic', $patched['link_page']['links'][0]['section_title'] );
		$this->assertSame( 'events', $patched['link_page']['default_tab_id'] );
		$this->assertSame( '#111111', $patched['link_page']['css_vars']['--link-page-background-color'] );
		$this->assertNotSame( $before, $patched['link_page']['revision'] );
		$this->assertSame( 'Promoter managed bio.', $this->bio( $page_id ) );
	}

	/** Links saved without sections still satisfy the ability's output schema. */
	public function test_flat_links_satisfy_the_output_schema(): void {
		$this->provision();
		$link = array(
			'link_text' => 'Extra Chill',
			'link_url'  => 'https://extrachill.com',
		);
		$this->assertNotWPError( $this->save( array( 'links' => array( $link ) ) ) );
		$read = $this->run_link_page_ability( 'get-promoter-link-page', array( 'promoter_term_id' => $this->promoter ) );
		$this->assertNotWPError( $read );
		$this->assertStringContainsString( 'Extra Chill', wp_json_encode( $read['link_page']['links'] ) );
	}

	/** Analytics are answered on the Link Pages site and the caller stays on Events. */
	public function test_analytics_run_on_the_storage_site(): void {
		$this->provision();
		$sites = $this->answer_analytics( 9 );
		$this->assertSame( 9, PromoterLinkPages::analytics( $this->promoter )['summary']['total_views'] );
		$this->assertSame( array( ec_get_link_page_storage_blog_id() ), $sites->getArrayCopy() );
		$this->assertSame( (int) ec_get_blog_id( 'events' ), get_current_blog_id() );
	}

	/** Anyone can list verified promoters, without follower data; read failures are reported. */
	public function test_discovery_lists_only_verified_promoters(): void {
		$page_id = $this->provision();
		$this->create_term( 'promoter', 'Imported Scraper' );
		wp_set_current_user( 0 );
		$found = $this->run_link_page_ability( 'list-approved-promoters', array() );
		$this->assertNotWPError( $found );
		$this->assertSame( 2, $found['count'] );
		$this->assertSame( array( $this->promoter, $this->other_promoter ), array_column( $found['promoters'], 'promoter_term_id' ) );
		$this->assertSame( array( ec_get_link_page_public_url( $page_id ), '' ), array_column( $found['promoters'], 'link_page_url' ) );
		$this->assertArrayNotHasKey( 'followers', $found['promoters'][0] );

		$this->fail_query( '/^SELECT DISTINCT term_id/' );
		$this->assert_error( 'approved_promoter_list_failed', PromoterLinkPages::approved_promoters() );
	}

	/** Access lost while waiting for the authority or page lock stops the write. */
	public function test_access_is_rechecked_under_both_locks(): void {
		$page_id = $this->provision();
		$version = $this->snapshot_version( $page_id );
		$this->before_page_lock( fn() => $this->set_team_member( 'promoter', $this->promoter, $this->owner, array( 'status' => 'revoked' ) ) );
		$this->assert_error( self::DENIED, PromoterLinkPages::refresh_snapshot( $this->promoter ) );
		$this->assertSame( $version, $this->snapshot_version( $page_id ) );
		$this->assertNotWPError( $this->read(), 'The test change was rolled back.' );

		$this->before_query( '/FOR UPDATE/', fn() => update_term_meta( $this->promoter, '_ec_promoter_status', PromoterAuthorityRepository::STATUS_REVOKED ) );
		$this->assert_error( self::DENIED, $this->save( array( 'bio' => 'Must not write after revocation.' ) ) );
		$this->assertSame( 'Independent music promoter.', $this->bio( $page_id ) );
	}

	/** A failed snapshot write or final hook restores the page and announces nothing. */
	public function test_failed_saves_are_rolled_back(): void {
		$page_id = $this->provision();
		update_term_meta( $this->promoter, '_promoter_url', 'https://changed.example' );
		$allow = $this->refuse_meta_writes( array( PromoterLinkPages::SNAPSHOT_META_KEY => array( 1 ) ) );
		$hooks = $this->success_hooks( fn() => $this->assert_error( 'promoter_link_page_snapshot_save_failed', $this->save( array( 'bio' => 'Must roll back.' ) ) ) );
		$allow();
		$this->assertSame( array( 0, 0, 0 ), $hooks );
		$this->assertSame( 'Independent music promoter.', $this->bio( $page_id ) );

		$mend = $this->break_final_hook();
		$this->assert_error( 'promoter_link_page_final_hook_failed', $this->save( array( 'bio' => 'Must compensate final hook.' ) ) );
		$mend();
		$this->assertSame( 'Independent music promoter.', $this->bio( $page_id ) );
	}

	/**
	 * A page whose starting tabs or first owner save cannot be stored is removed again, and never announced as created.
	 *
	 * @dataProvider failed_creation_cases
	 */
	public function test_failed_creation_leaves_no_page( string $meta_key, int $tab_saves ): void {
		$allow = $this->refuse_meta_writes( array( $meta_key => array( 1 ) ) );
		$hooks = $this->success_hooks( fn() => $this->assert_error( 'link_page_save_failed', PromoterLinkPages::provision( $this->promoter ) ) );
		$allow();
		$this->assertSame( array( 0, $tab_saves, 0 ), $hooks );
		$this->assertSame( 0, (int) ec_get_link_page_id_for_owner( $this->reference() ) );
		$this->provision();
	}

	/** Meta key refused during creation, and how many tab saves landed before it. */
	public static function failed_creation_cases(): array {
		return array(
			'starting tabs' => array( '_link_page_tabs', 0 ),
			'owner save'    => array( '_link_page_bio_text', 1 ),
		);
	}

	/** A failure that cannot be undone is reported as such. */
	public function test_failed_compensation_is_reported(): void {
		$this->provision();
		foreach ( array(
			'refresh'   => array( PromoterLinkPages::class, 'refresh_snapshot' ),
			'provision' => array( PromoterLinkPages::class, 'provision' ),
		) as $operation => $run ) {
			update_term_meta( $this->promoter, '_promoter_url', "https://$operation.example" );
			$allow = $this->refuse_meta_writes(
				array(
					PromoterLinkPages::SNAPSHOT_META_KEY  => array( 2 ),
					EC_LINK_PAGE_PUBLIC_SNAPSHOT_META_KEY => array( 1 ),
				)
			);
			$this->assert_error( "promoter_link_page_{$operation}_compensation_failed", $run( $this->promoter ) );
			$allow();
		}
	}

	/** Promoter edits refresh the snapshot without a signed-in member, only from the Events site. */
	public function test_only_events_site_edits_refresh_the_snapshot(): void {
		$page_id = $this->provision();
		$website = fn() => $this->page_meta( $page_id, PromoterLinkPages::SNAPSHOT_META_KEY )['website'];
		wp_set_current_user( 0 );
		update_term_meta( $this->promoter, '_promoter_url', 'https://changed.example' );
		ec_with_blog( (int) ec_get_blog_id( 'main' ), fn() => PromoterLinkPages::refresh_after_profile_update( $this->promoter ) );
		$this->assertSame( 'https://promoter.example', $website() );

		wp_update_term( $this->promoter, 'promoter', array( 'description' => 'Changed.' ) );
		$this->assertSame( 'https://changed.example', $website() );
		$organization = $this->authority()->get_organization( $this->promoter );
		$this->assertSame( $organization['version'] . ':' . $organization['updated_at'], $this->snapshot_version( $page_id ) );
	}

	/** Without the Events providers, the page keeps its content and the promoter keeps its identity. */
	public function test_stored_projection_describes_the_promoter(): void {
		$page_id = $this->provision();
		$this->assertNotWPError( $this->save( array( 'bio' => 'Promoter managed bio.' ) ) );
		wp_set_current_user( 0 );
		$this->clear_link_page_providers();
		$projection = ec_get_link_page_public_projection( $page_id );
		$this->assertNotWPError( $projection );
		$this->assertSame( 'promoter', $projection['body_attributes']['data-extrch-owner-type'] );
		$this->assertArrayNotHasKey( 'data-extrch-artist-id', $projection['body_attributes'] );
		$this->assertArrayNotHasKey( 'data-extrch-venue-id', $projection['body_attributes'] );
		$this->assertSame( 'Promoter managed bio.', $projection['bio'] );
		$this->assertSame( 'Promoter managed bio.', $projection['seo']['description'] );
		$this->assertSame( array( 'Organization', 'ProfilePage' ), array_column( $projection['seo']['schema'], '@type' ) );
		$this->assertSame( 'Independent music promoter.', $projection['seo']['schema'][0]['description'] );
	}

	/** Revoking the organization withdraws its page for good; revoking one member does not. */
	public function test_organization_revocation_withdraws_the_page(): void {
		$page_id = $this->provision();
		$member  = $this->create_promoter_member( $this->promoter );
		$this->assertNotWPError( $this->authority()->revoke_membership( $this->promoter, $member, 1, $this->admin ) );
		$this->assertSame( 'publish', $this->page_status( $page_id ) );

		$purges = $this->page_purges( $page_id, fn() => $this->assertNotWPError( $this->authority()->revoke_organization( $this->promoter, 1, $this->admin ) ) );
		$this->assertGreaterThanOrEqual( 1, $purges );
		$this->assertSame( 'draft', $this->page_status( $page_id ) );
		$this->assertSame( 'draft_on_organization_revoked', $this->page_meta( $page_id, PromoterLinkPages::ORPHAN_META_KEY )['policy'] );

		// A revoked organization cannot be verified again, and a verification signal does not republish its page.
		$this->assert_error( 'promoter_organization_exists', $this->authority()->verify( $this->promoter, null, $this->admin ) );
		update_term_meta( $this->promoter, '_ec_promoter_status', PromoterAuthorityRepository::STATUS_ACTIVE );
		do_action( 'extrachill_events_promoter_authority_changed', $this->promoter, 'organization_verified' );
		$this->assertSame( 'draft', $this->page_status( $page_id ) );
	}

	/** Revocation fails when the page cannot be drafted, and restores or reports the audit record. */
	public function test_failed_withdrawal_stops_the_revocation(): void {
		$page_id = $this->provision();
		$before  = array( 'state' => 'before' );
		$this->on_storage( static fn() => update_post_meta( $page_id, PromoterLinkPages::ORPHAN_META_KEY, $before ) );
		add_filter( 'wp_insert_post_empty_content', '__return_true' );

		$this->assert_error( 'promoter_link_page_revocation_draft_failed', LinkPagesProvider::promoter_authority_precommit( true, $this->promoter, 'organization_revoked' ) );
		$this->assertSame( $before, $this->page_meta( $page_id, PromoterLinkPages::ORPHAN_META_KEY ) );

		$this->assert_error( 'promoter_link_page_revocation_draft_failed', $this->authority()->revoke_organization( $this->promoter, 1, $this->admin ) );
		$this->assertSame( PromoterAuthorityRepository::STATUS_ACTIVE, $this->authority()->get_organization( $this->promoter )['status'] );
		$this->assertSame( 'publish', $this->page_status( $page_id ) );

		$allow  = $this->refuse_meta_writes( array( PromoterLinkPages::ORPHAN_META_KEY => array( 2 ) ) );
		$result = LinkPagesProvider::promoter_authority_precommit( true, $this->promoter, 'organization_revoked' );
		$allow();
		$this->assert_error( 'promoter_link_page_revocation_compensation_failed', $result );
		$this->assertSame( 'promoter_link_page_revocation_draft_failed', $result->get_error_data()['cause'] );
	}

	/** Authority stays while the Link Pages site is unavailable, because its page cannot be withdrawn. */
	public function test_unavailable_storage_stops_the_revocation(): void {
		$page_id = $this->provision();
		$storage = ec_get_link_page_storage_blog_id();
		update_blog_status( $storage, 'archived', 1 );
		$this->assertSame( 0, ec_get_link_page_storage_blog_id() );

		$precommit  = LinkPagesProvider::promoter_authority_precommit( true, $this->promoter, 'organization_revoked' );
		$revocation = $this->authority()->revoke_organization( $this->promoter, 1, $this->admin );

		update_blog_status( $storage, 'archived', 0 );
		$this->assert_error( 'link_page_storage_unavailable', $precommit );
		$this->assert_error( 'link_page_storage_unavailable', $revocation );
		$this->assertSame( PromoterAuthorityRepository::STATUS_ACTIVE, $this->authority()->get_organization( $this->promoter )['status'] );
		$this->assertSame( 'publish', $this->page_status( $page_id ) );
	}

	/** Deleting the promoter drafts its page; the same term ID on another site does not. */
	public function test_only_events_site_deletion_withdraws_the_page(): void {
		$page_id   = $this->provision();
		$reference = $this->reference();
		$term      = get_term( $this->promoter, 'promoter' );
		ec_with_blog(
			(int) ec_get_blog_id( 'main' ),
			function () use ( $term ): void {
				PromoterLinkPages::capture_before_term_deletion( $this->promoter, 'promoter' );
				PromoterLinkPages::orphan_after_term_deletion( $this->promoter, $term->term_taxonomy_id, 'promoter', $term );
			}
		);
		$this->assertSame( 'publish', $this->page_status( $page_id ) );
		$this->assertSame( '', $this->page_meta( $page_id, PromoterLinkPages::ORPHAN_META_KEY ) );

		$this->assertTrue( wp_delete_term( $this->promoter, 'promoter' ) );
		$this->assertSame( 'draft', $this->page_status( $page_id ) );
		$audit = $this->page_meta( $page_id, PromoterLinkPages::ORPHAN_META_KEY );
		$this->assertSame( array( $reference, 'draft_on_term_deleted' ), array( $audit['owner_reference'], $audit['policy'] ) );
	}
}
