<?php
/**
 * Commands that call services of network-active sibling plugins, over the real services.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Analytics\CalendarQueriesCommand;
use ExtraChill\CLI\Commands\Cache\WarmCommand;
use ExtraChill\CLI\Commands\Network\MigratePostCommand;
use ExtraChill\CLI\Commands\Newsletter\NewsletterCommand;
use ExtraChill\CLI\Commands\SEO\RedirectsCommand;
use ExtraChill\CLI\Commands\Users\TeamCommand;
use ExtraChill\CLI\Commands\Users\WpAdminCommand;
use ExtraChill\CLI\Tests\Support\AnalyticsEvents;
use ExtraChill\CLI\Tests\Support\CommandTestCase;

use function ExtraChill\SEO\Core\extrachill_seo_get_redirect_by_url;
use function ExtraChill\SEO\Core\extrachill_seo_redirects_create_table;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/AnalyticsEvents.php';
require_once WP_PLUGIN_DIR . '/extrachill-seo-redirects/redirects-db.php';

final class SiblingServiceCommandsTest extends CommandTestCase {
	use AnalyticsEvents;

	/** Install the tables outside the per-test transaction. */
	public static function wpSetUpBeforeClass(): void {
		extrachill_seo_redirects_create_table();
		extrachill_analytics_install_network_schema();
	}

	private function redirects( string $subcommand, array $args = array(), array $flags = array() ): callable {
		return static fn() => ( new RedirectsCommand() )->$subcommand( $args, $flags );
	}

	public function test_wp_admin_access_is_granted_listed_and_revoked(): void {
		$user = self::factory()->user->create_and_get();
		$run  = fn( string $action ) => $this->run_cli( static fn() => ( new WpAdminCommand() )( array( $action, (string) $user->ID ) ) );

		$run( 'grant' );
		$this->assertTrue( ec_user_has_wp_admin_grant( $user->ID ) );

		$run( 'list' );
		$this->assertSame( $user->user_login, $this->cli->tables()[0][0]['user_login'] );

		$run( 'revoke' );
		$this->assertFalse( ec_user_has_wp_admin_grant( $user->ID ) );
	}

	public function test_the_team_sweep_removes_a_stale_pending_member_only_outside_a_dry_run(): void {
		ec_users_register_team_role();
		$user_id = self::factory()->user->create( array( 'user_registered' => '2020-01-01 00:00:00' ) );
		ec_users_set_team_tier( $user_id, 'pending' );
		update_user_meta( $user_id, 'extrachill_team_pending_since', time() - 91 * DAY_IN_SECONDS );
		$change = array(
			'user_id' => (string) $user_id,
			'from'    => 'pending',
			'to'      => 'none',
		);

		$this->run_cli( static fn() => ( new TeamCommand() )->sweep( array(), array( 'dry-run' => true ) ) );
		$this->assertSame( array( $change ), $this->cli->tables()[0] );
		$this->assertSame( 'pending', ec_users_get_team_tier( $user_id ) );

		$this->run_cli( static fn() => ( new TeamCommand() )->sweep( array(), array() ) );
		$this->assertSame( array( $change ), $this->cli->tables()[0] );
		$this->assertSame( 'none', ec_users_get_team_tier( $user_id ) );
	}

	public function test_calendar_queries_reports_tracked_queries(): void {
		$this->record_event(
			EC_ANALYTICS_EVENT_CALENDAR_QUERY,
			array(
				'trigger'      => 'search',
				'search_term'  => 'jazz',
				'result_count' => 0,
			)
		);
		$flags = array(
			'days'   => '30',
			'limit'  => '15',
			'format' => 'json',
		);

		$this->run_cli( static fn() => ( new CalendarQueriesCommand() )( array(), $flags ) );

		$report = $this->cli->json();
		$this->assertSame( 1, $report['zero_results'] );
		$this->assertSame( 'jazz', $report['search_terms'][0]['value'] );
	}

	public function test_a_post_is_migrated_by_site_key(): void {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Stranded draft' ) );
		$flags   = array(
			'from'      => 'main',
			'to'        => 'events',
			'status'    => 'pending',
			'porcelain' => true,
		);

		$this->run_cli( static fn() => ( new MigratePostCommand() )->migrate_post( array( (string) $post_id ), $flags ) );

		$migrated = get_blog_post( (int) ec_get_blog_id( 'events' ), (int) $this->cli->output[0] );
		$this->assertSame( array( 'Stranded draft', 'pending' ), array( $migrated->post_title, $migrated->post_status ) );
	}

	public function test_a_migration_error_is_shown(): void {
		$flags = array(
			'from' => 'main',
			'to'   => 'main',
		);

		$this->assertStringContainsString( 'identical', $this->command_error( static fn() => ( new MigratePostCommand() )->migrate_post( array( '1' ), $flags ) ) );
	}

	public function test_subscribers_prints_the_newsletter_total(): void {
		set_transient(
			EXTRACHILL_NEWSLETTER_STATS_CACHE_KEY,
			array(
				'total_active' => 3648,
				'list_count'   => 0,
				'lists'        => array(),
				'source'       => 'db',
			)
		);

		$this->run_cli( static fn() => ( new NewsletterCommand() )->subscribers( array(), array( 'format' => 'count' ) ) );

		$this->assertSame( array( '3648' ), $this->cli->output );
	}

	public function test_a_site_without_badge_counts_has_nothing_to_warm(): void {
		switch_to_blog( self::factory()->blog->create() );

		$this->run_cli( static fn() => ( new WarmCommand() )->warm( array(), array() ) );

		$this->assertSame( 'No badge counts to warm on this site.', end( $this->cli->output ) );
	}

	public function test_redirect_rules_are_added_listed_matched_and_removed(): void {
		$this->run_cli( $this->redirects( 'add', array( '/old-page', '/new-page/' ) ) );
		$rule = extrachill_seo_get_redirect_by_url( '/old-page' );
		$this->assertSame( array( '/new-page/', 'cli' ), array( $rule->to_url, $rule->created_by ) );
		$this->assertStringContainsString( 'may already exist', $this->command_error( $this->redirects( 'add', array( '/old-page', '/elsewhere/' ) ) ) );

		$this->run_cli( $this->redirects( 'list_rules' ) );
		$this->assertSame( '/old-page', $this->cli->tables()[0][0]['from'] );
		$this->assertSame( 'Showing 1 of 1 total rules', end( $this->cli->output ) );

		$this->run_cli( $this->redirects( 'test', array( '/old-page' ) ) );
		$this->assertStringContainsString( '/new-page/', implode( "\n", $this->cli->output ) );

		$this->run_cli( $this->redirects( 'remove', array( $rule->id ) ) );
		$this->assertNull( extrachill_seo_get_redirect_by_url( '/old-page' ) );
	}

	public function test_redirect_import_reads_the_404_log(): void {
		$this->run_cli( $this->redirects( 'import', array(), array( 'dry-run' => true ) ) );

		$this->assertSame( array( 'No 404 URLs with enough hits to import.' ), $this->cli->output );
	}
}
