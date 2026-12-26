<?php
/**
 * Recent newsletters snapshot shown in sidebars across the network.
 *
 * @package ExtraChillNewsletter\Tests\Integration
 */

require_once dirname( __DIR__ ) . '/support/NewsletterSiteFixtures.php';

final class RecentNewslettersSnapshotTest extends WP_UnitTestCase {
	use NewsletterSiteFixtures;

	private const OPTION = 'extrachill_newsletter_recent_snapshot';

	/** @var array<string,int> Newsletter IDs by slug. */
	private array $issues = array();

	/** Blog switches made by the last render. */
	private int $switches = 0;

	/** Newsletter queries made by the last render. */
	private int $queries = 0;

	private function publish( string $slug, string $title, string $date ): void {
		$this->issues[ $slug ] = $this->create_newsletter(
			array(
				'post_title' => $title,
				'post_name'  => $slug,
				'post_date'  => $date,
			)
		);
	}

	/** Publish three issues on the newsletter site and stay there. */
	private function publish_issues(): void {
		$this->sign_in_admin();
		$this->enter_newsletter_site();
		$this->publish( 'issue-1', 'Issue One', '2026-03-01 09:00:00' );
		$this->publish( 'issue-2', 'Issue "Two"', '2026-04-02 09:00:00' );
		$this->publish( 'issue-3', 'Issue <3> & More', '2026-05-03 09:00:00' );
	}

	/** Return to the main site, which does not register the post type. */
	private function leave_newsletter_site(): void {
		restore_current_blog();
		unregister_post_type( 'newsletter' );
	}

	/** Titles in the stored snapshot. */
	private function stored_titles(): array {
		return array_map(
			static fn ( array $item ): string => html_entity_decode( $item['title'], ENT_QUOTES ),
			get_site_option( self::OPTION )
		);
	}

	/** Render the sidebar, counting its cross-site work. */
	private function render(): string {
		$this->switches = 0;
		$this->queries  = 0;
		$count_switch   = function ( $new_blog_id, $old_blog_id, $context ): void {
			unset( $new_blog_id, $old_blog_id );
			$this->switches += 'switch' === $context ? 1 : 0;
		};
		$count_query    = function ( WP_Query $query ): void {
			$this->queries += 'newsletter' === $query->get( 'post_type' ) ? 1 : 0;
		};
		add_action( 'switch_blog', $count_switch, 10, 3 );
		add_action( 'pre_get_posts', $count_query );
		ob_start();
		include EXTRACHILL_NEWSLETTER_PLUGIN_DIR . 'inc/core/templates/recent-newsletters.php';
		$html = (string) ob_get_clean();
		remove_action( 'switch_blog', $count_switch );
		remove_action( 'pre_get_posts', $count_query );
		return $html;
	}

	public function test_missing_snapshot_is_built_once_from_the_newsletter_site(): void {
		$this->publish_issues();
		$this->leave_newsletter_site();
		// A same-type post on the rendering site must never be shown.
		$this->create_newsletter( array( 'post_title' => 'Wrong site' ) );
		delete_site_option( self::OPTION );
		// Register assets as a frontend request does, then clear the queue so only the widget can enqueue them.
		newsletter_enqueue_frontend_assets();
		wp_dequeue_script( 'extrachill-newsletter' );
		wp_dequeue_style( 'extrachill-newsletter-sidebar' );
		$blog_id = get_current_blog_id();

		$cold = $this->render();

		$this->assertSame( array( 1, 1 ), array( $this->switches, $this->queries ) );
		$this->assertSame( $blog_id, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
		$this->assertCount( 3, get_site_option( self::OPTION ) );
		$this->assertTrue( wp_script_is( 'extrachill-newsletter', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'extrachill-newsletter-sidebar', 'enqueued' ) );

		$this->assertSame( $cold, $this->render() );
		$this->assertSame( array( 0, 0 ), array( $this->switches, $this->queries ) );
	}

	public function test_sidebar_markup_is_escaped_and_newest_first(): void {
		$this->publish_issues();
		$this->leave_newsletter_site();

		$xpath = new DOMXPath( $this->document( $this->render() ) );
		$items = array();
		foreach ( $xpath->query( '//div[contains(@class,"recent-newsletters-widget")]/ul/li/a' ) as $link ) {
			$items[] = array(
				$xpath->evaluate( 'string(strong)', $link ),
				$xpath->evaluate( 'string(span[@class="newsletter-date"])', $link ),
			);
			$this->assertStringStartsWith( ec_get_site_url( 'newsletter' ) . '/', $link->getAttribute( 'href' ) );
		}
		$this->assertSame(
			array(
				array( 'Issue <3> & More', 'May 3, 2026' ),
				array( 'Issue “Two”', 'April 2, 2026' ),
				array( 'Issue One', 'March 1, 2026' ),
			),
			$items
		);
		$this->assertSame( ec_get_site_url( 'newsletter' ), $xpath->evaluate( 'string(//a[@class="view-all-link"]/@href)' ) );
	}

	private function document( string $html ): DOMDocument {
		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html );
		return $document;
	}

	public function test_publishing_refreshes_the_snapshot(): void {
		$this->publish_issues();
		$this->publish( 'issue-4', 'Issue Four', '2026-06-04 09:00:00' );
		$this->leave_newsletter_site();

		$this->assertCount( 3, $this->stored_titles() );
		$html = $this->render();
		$this->assertSame( 0, $this->switches );
		$this->assertStringContainsString( '<strong>Issue Four</strong>', $html );
		$this->assertStringNotContainsString( 'Issue One', $html );
	}

	public function test_unrelated_transitions_do_not_rebuild(): void {
		$this->publish_issues();
		$untouched = array(
			array(
				'title'     => 'Untouched',
				'permalink' => 'https://newsletter.extrachill.com/untouched/',
				'date'      => 'May 1, 2026',
			),
		);
		update_site_option( self::OPTION, $untouched );

		self::factory()->post->create();
		$this->create_newsletter( array( 'post_status' => 'pending' ) );
		restore_current_blog();
		$this->create_newsletter();

		$this->assertSame( $untouched, get_site_option( self::OPTION ) );
	}

	public function test_unpublishing_and_deleting_refresh_the_snapshot(): void {
		$this->publish_issues();

		wp_trash_post( $this->issues['issue-3'] );
		$this->assertSame( array( 'Issue “Two”', 'Issue One' ), $this->stored_titles() );
		wp_delete_post( $this->issues['issue-2'], true );
		$this->assertSame( array( 'Issue One' ), $this->stored_titles() );
	}

	public function test_empty_snapshot_renders_nothing_without_rebuilding(): void {
		$this->publish_issues();
		$this->leave_newsletter_site();
		update_site_option( self::OPTION, array() );

		$this->assertSame( '', trim( $this->render() ) );
		$this->assertSame( array( 0, 0 ), array( $this->switches, $this->queries ) );
	}
}
