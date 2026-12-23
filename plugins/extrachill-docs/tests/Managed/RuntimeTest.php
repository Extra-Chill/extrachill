<?php
/**
 * The loaded plugin: team access to private docs, article links, platform map entries
 * and declared dependencies.
 *
 * @package ExtraChillDocs
 */

require_once dirname( __DIR__ ) . '/support/DocsSiteTestCase.php';

final class RuntimeTest extends DocsSiteTestCase {

	public static function readers(): array {
		return array(
			'active team member'  => array( 'extra_chill_team', true, true ),
			'pending team member' => array( 'extra_chill_pending', true, false ),
			'ordinary reader'     => array( 'subscriber', false, false ),
		);
	}

	/**
	 * @dataProvider readers
	 */
	public function test_only_active_team_members_read_private_docs( string $role, bool $studio, bool $allowed ): void {
		ec_users_register_team_role();
		$page_id = $this->create_page( 'team-guide', 0, array( 'post_status' => 'private' ) );
		$user    = $this->sign_in( $role );

		$this->assertSame( $studio, $user->has_cap( 'access_studio' ) );
		$this->assertSame( $allowed, current_user_can( 'read_private_pages' ) );
		$this->assertSame( $allowed, current_user_can( 'read_post', $page_id ) );
	}

	public function test_only_relative_article_links_are_rewritten(): void {
		$this->assertSame(
			'[Privacy](' . home_url( '/events-calendar/privacy/' ) . '#sharing) [External](https://example.com/file.md) ![Image](diagram.md)',
			extrachill_docs_resolve_internal_markdown_links(
				'[Privacy](../privacy.md#sharing) [External](https://example.com/file.md) ![Image](diagram.md)',
				'events-calendar'
			)
		);
	}

	public function test_platform_map_entries(): void {
		$map = array_column( extrachill_docs_load_platform_map(), null, 'repo' );

		$this->assertSame( 'publish', $map['plugins/extrachill-studio']['post_status'] );
		$this->assertSame( 'mcp', $map['plugins/extrachill-docs']['parent_slug'] );
		$this->assertSame( 'docs/user', $map['plugins/extrachill-docs']['docs_subpath'] );
	}

	public function test_the_plugin_loads_its_parts_and_not_the_removed_sync(): void {
		$this->assertSame( 10, has_filter( 'user_has_cap', 'extrachill_docs_grant_team_private_page_access' ) );
		$this->assertSame( 10, has_action( 'init', 'extrachill_docs_maybe_run_sync_cleanup' ) );
		$this->assertFileDoesNotExist( EXTRACHILL_DOCS_PLUGIN_DIR . 'inc/sync/sync-orchestrator.php' );
		$this->assertFileDoesNotExist( EXTRACHILL_DOCS_PLUGIN_DIR . 'inc/sync/synced-page-guard.php' );
	}

	public function test_data_machine_is_the_only_required_plugin(): void {
		$file = EXTRACHILL_DOCS_PLUGIN_DIR . 'extrachill-docs.php';

		$this->assertSame( 'data-machine', get_plugin_data( $file, false, false )['RequiresPlugins'] );
		$this->assertStringNotContainsString( 'data-machine-code', (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local plugin file.
	}
}
