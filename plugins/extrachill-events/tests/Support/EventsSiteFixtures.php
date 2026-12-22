<?php
/**
 * Events-site fixtures for managed WordPress tests.
 *
 * @package ExtraChillEvents\Tests\Support
 */

namespace ExtraChillEvents\Tests\Support;

use DataMachineEvents\Core\EventDatesTable;
use ExtraChill\Users\Teams\TeamMembershipRepository;

/** Runs a WP_UnitTestCase on the Events site with real events, terms and team rows. */
trait EventsSiteFixtures {

	/** @var string[] Taxonomies this test attached to events. */
	private array $attached_taxonomies = array();

	/** Create the event dates table outside the per-test transaction. */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		EventDatesTable::create_table();
		restore_current_blog();
	}

	/** Drop the event dates table so other tests keep the default schema. */
	public static function tear_down_after_class(): void {
		global $wpdb;
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', EventDatesTable::table_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Disposable integration schema.
		restore_current_blog();
		parent::tear_down_after_class();
	}

	/**
	 * Enter the Events site with the Extra Chill taxonomies attached to events.
	 *
	 * The plugin attaches them only when Data Machine Events loads first, which the sandbox does not guarantee.
	 */
	public function set_up(): void {
		parent::set_up();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$before = get_object_taxonomies( 'data_machine_events' );
		extrachill_events_register_taxonomies();
		$this->attached_taxonomies = array_diff( get_object_taxonomies( 'data_machine_events' ), $before );
	}

	/** Leave the Events site and undo the taxonomy attachments. */
	public function tear_down(): void {
		foreach ( $this->attached_taxonomies as $taxonomy ) {
			unregister_taxonomy_for_object_type( $taxonomy, 'data_machine_events' );
		}
		$this->attached_taxonomies = array();
		wp_set_current_user( 0 );
		restore_current_blog();
		parent::tear_down();
	}

	/**
	 * Create an event, optionally dated relative to now.
	 *
	 * @param array  $args  Post fields.
	 * @param string $start Relative start such as `+3 days`; empty leaves it undated.
	 * @param array  $terms Term IDs keyed by taxonomy.
	 */
	private function create_event( array $args = array(), string $start = '', array $terms = array() ): int {
		$event_id = self::factory()->post->create( array_merge( array( 'post_type' => 'data_machine_events' ), $args ) );
		foreach ( $terms as $taxonomy => $term_ids ) {
			wp_set_object_terms( $event_id, (array) $term_ids, $taxonomy );
		}
		if ( '' !== $start ) {
			$this->assertTrue( EventDatesTable::upsert( $event_id, $this->event_start( $start ) ) );
		}
		return $event_id;
	}

	/** Resolve a relative start to the datetime stored for the event. */
	private function event_start( string $start ): string {
		return current_datetime()->modify( $start )->format( 'Y-m-d' ) . ' 18:00:00';
	}

	/** Create a term on the Events site. */
	private function create_term( string $taxonomy, string $name, int $parent_id = 0 ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
				'parent'   => $parent_id,
			)
		);
	}

	/** Create a user with a role on the Events site. */
	private function create_user( string $role = 'subscriber', string $email = '' ): int {
		$args = array( 'role' => $role );
		if ( '' !== $email ) {
			$args['user_email'] = $email;
		}
		return self::factory()->user->create( $args );
	}

	/** Add one venue or promoter team relationship. */
	private function add_team_member( string $team, int $term_id, int $user_id, bool $is_owner, string $status = 'active' ): void {
		$repository = new TeamMembershipRepository();
		$this->assertSame( 1, $repository->insert( $team, $repository->new_row( $team, $term_id, $user_id, $is_owner, $user_id, $status ) ) );
	}

	/** Render a template file. */
	private function render_template( string $file ): string {
		ob_start();
		include EXTRACHILL_EVENTS_PLUGIN_DIR . $file;
		return (string) ob_get_clean();
	}

	/** Query a term archive through the main query. */
	private function visit_term( string $taxonomy, int $term_id ): void {
		$this->go_to( add_query_arg( $taxonomy, get_term( $term_id, $taxonomy )->slug, home_url( '/' ) ) );
	}
}
