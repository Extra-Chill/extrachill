<?php
/**
 * An empty search links to useful next steps and drops the footer's online stats.
 *
 * Runs with the real Search, Users and Network plugins.
 *
 * @package ExtraChill
 */

final class EmptySearchTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// The online stats card is only live for administrators by default.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_action(
			'extrachill_before_footer',
			static function () {
				echo 'Other footer content';
			}
		);
	}

	private function footer(): string {
		ob_start();
		do_action( 'extrachill_before_footer' );
		return (string) ob_get_clean();
	}

	public function test_other_pages_keep_the_online_stats(): void {
		$this->go_to( home_url( '/' ) );

		$this->assertStringContainsString( 'online-stats-card', $this->footer() );
	}

	/** @dataProvider scopes */
	public function test_empty_search( string $scope, string $other_scope, string $label ): void {
		$this->go_to( home_url( '/?s=AI+%26+music&search_scope=' . $scope ) );
		$this->assertTrue( is_search() );
		$this->assertFalse( have_posts() );

		ob_start();
		extrachill_no_results();
		$html = ob_get_clean() . $this->footer();

		$community = ec_get_site_url( 'community' );
		foreach ( array( $community . '/recent"', $community . '/forums"', 's=AI%20%26%20music&#038;search_scope=' . $other_scope . '">' . $label, 'class="search-form searchform"', 'Other footer content' ) as $expected ) {
			$this->assertStringContainsString( $expected, $html );
		}
		$this->assertStringNotContainsString( 'online-stats-card', $html );
		$this->assertStringNotContainsString( 'Check spelling', $html );
	}

	public static function scopes(): array {
		return array(
			'this site'      => array( 'site', 'network', 'Search the whole network' ),
			'entire network' => array( 'network', 'site', 'Search only this site' ),
		);
	}
}
