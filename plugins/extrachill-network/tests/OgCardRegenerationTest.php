<?php
/**
 * The regenerate-og-card ability writing real card files (#250).
 *
 * OgCardRegenerationAbilityContractTest covers the output schema, logged-out
 * callers and a missing target.
 *
 * @package ExtraChillNetwork
 */

declare( strict_types=1 );

use ExtraChillNetwork\OgCards\OgCardGenerationTask;
use ExtraChillNetwork\Tests\Support\OgCardFixtures;

require_once __DIR__ . '/support/OgCardFixtures.php';

/**
 * @group og-cards
 * @group abilities
 */
class OgCardRegenerationTest extends WP_UnitTestCase {

	use OgCardFixtures;

	/**
	 * Run the registered ability.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error
	 */
	private function run_ability( array $input ) {
		return wp_get_ability( 'extrachill/regenerate-og-card' )->execute( $input );
	}

	/**
	 * Log in as a new user.
	 *
	 * @param string $role Role on the current site.
	 */
	private function log_in( string $role ): int {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	/**
	 * Regeneration is a write: only site and network administrators may run it.
	 */
	public function test_only_administrators_may_regenerate(): void {
		$ability = wp_get_ability( 'extrachill/regenerate-og-card' );
		$this->assertTrue( $ability->get_meta()['annotations']['destructive'] );

		$post  = $this->card_post( 'Permissions' );
		$input = array(
			'post_id' => $post->ID,
			'dry_run' => true,
		);
		foreach ( array( 0, $this->log_in( 'subscriber' ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			$result = $this->run_ability( $input );
			$this->assertWPError( $result );
			$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
		}

		$this->log_in( 'administrator' );
		$this->assertFalse( current_user_can( 'manage_network' ) );
		$this->assertIsArray( $this->run_ability( $input ) );

		// The sandbox network has no site_admins list for grant_super_admin() to extend.
		$GLOBALS['super_admins'] = array( get_userdata( $this->log_in( 'subscriber' ) )->user_login );
		try {
			$this->assertTrue( current_user_can( 'manage_network' ) );
			$this->assertIsArray( $this->run_ability( $input ) );
		} finally {
			unset( $GLOBALS['super_admins'] );
		}
	}

	/**
	 * Dry runs write nothing, unforced runs reuse, and force always rewrites.
	 */
	public function test_single_post_dry_run_reuse_and_force(): void {
		$this->log_in( 'administrator' );
		$post = $this->card_post( 'Original Title' );

		$first = $this->run_ability( array( 'post_id' => $post->ID ) );
		$this->assertIsArray( $first );
		$this->assertSame( 1, $first['regenerated'] );
		$this->assertCount( 1, $first['cards'] );
		$this->assertSame( '', $first['cards'][0]['old_url'] );
		$url = $first['cards'][0]['new_url'];
		$this->assertNotSame( '', $url );
		$this->assertSame( 1, $this->renders );

		// Old, marked contents make any rewrite visible.
		$path = OgCardGenerationTask::inspect_for_post( $post )['cached_path'];
		$this->put_card_file( basename( $path ), 'rendered before the fix', 100 );
		$mtime = filemtime( $path );

		$dry = $this->run_ability(
			array(
				'post_id' => $post->ID,
				'dry_run' => true,
			)
		);
		$this->assertTrue( $dry['cards'][0]['reused'] );
		$this->assertSame( $url, $dry['cards'][0]['new_url'] );

		$dry_forced = $this->run_ability(
			array(
				'post_id' => $post->ID,
				'dry_run' => true,
				'force'   => true,
			)
		);
		$this->assertTrue( $dry_forced['cards'][0]['regenerated'] );

		$reuse = $this->run_ability( array( 'post_id' => $post->ID ) );
		$this->assertSame( 1, $reuse['reused'] );
		$this->assertSame( 0, $reuse['regenerated'] );
		$this->assertSame( $url, $reuse['cards'][0]['new_url'] );

		clearstatcache();
		$this->assertSame( 1, $this->renders, 'Dry and unforced runs never render.' );
		$this->assertSame( $mtime, filemtime( $path ) );
		$this->assertStringEqualsFile( $path, 'rendered before the fix' );

		$forced = $this->run_ability(
			array(
				'post_id' => $post->ID,
				'force'   => true,
			)
		);
		$this->assertSame( 2, $this->renders );
		$this->assertSame( 1, $forced['regenerated'] );
		$this->assertSame( $url, $forced['cards'][0]['old_url'] );
		$this->assertSame( $dry_forced['cards'][0]['new_url'], $forced['cards'][0]['new_url'], 'The dry run predicted the URL.' );
		$this->assertSame( $url, $forced['cards'][0]['new_url'], 'Unchanged data keeps its URL.' );
		$this->assertFileExists( $path );
		$this->assertIsArray( getimagesize( $path ), 'The file is rewritten in place.' );
	}

	/**
	 * Post types without a template are skipped, not errors.
	 */
	public function test_ineligible_post_type_is_skipped(): void {
		$this->log_in( 'administrator' );
		$post = $this->card_post( 'No card', 'post' );
		update_post_meta( $post->ID, OgCardGenerationTask::META_URL, 'https://example.test/wp-content/uploads/og-cards/stale.png' );

		$result = $this->run_ability( array( 'post_id' => $post->ID ) );
		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['skipped_ineligible'] );
		$this->assertTrue( $result['cards'][0]['skipped'] );
		$this->assertSame( 'ineligible_post_type', $result['cards'][0]['reason'] );
		$this->assertSame( array(), $result['errors'] );
	}

	/**
	 * A bulk run pages through the existing cards of one post type.
	 */
	public function test_bulk_run_pages_through_existing_cards(): void {
		$this->log_in( 'administrator' );
		$stale = 'https://example.test/wp-content/uploads/og-cards/stale-';
		for ( $i = 0; $i < 5; ++$i ) {
			$post = $this->card_post( "Bulk Post $i", 'og_card_bulk' );
			update_post_meta( $post->ID, OgCardGenerationTask::META_URL, $stale . $post->ID . '.png' );
			update_post_meta( $post->ID, OgCardGenerationTask::META_SIGNATURE, 'stale-signature' );
		}
		$this->card_post( 'Never carded', 'og_card_bulk' );
		$input = array(
			'post_type' => 'og_card_bulk',
			'force'     => true,
			'limit'     => 3,
		);

		$page = $this->run_ability( $input );
		$this->assertIsArray( $page );
		$this->assertSame( 3, $page['requested'] );
		$this->assertSame( 3, $page['regenerated'] );
		$this->assertTrue( $page['has_more'] );
		$this->assertSame( 3, $page['next_offset'] );
		foreach ( $page['cards'] as $card ) {
			$this->assertSame( $stale . $card['post_id'] . '.png', $card['old_url'] );
			$this->assertStringStartsNotWith( $stale, $card['new_url'] );
		}

		$last = $this->run_ability( array( 'offset' => $page['next_offset'] ) + $input );
		$this->assertSame( 2, $last['requested'] );
		$this->assertFalse( $last['has_more'] );
		$this->assertSame( 0, $last['next_offset'] );

		$reuse = $this->run_ability(
			array(
				'post_type' => 'og_card_bulk',
				'limit'     => 10,
			)
		);
		$this->assertSame( 5, $reuse['reused'] );
		$this->assertSame( 0, $reuse['regenerated'] );
	}
}
