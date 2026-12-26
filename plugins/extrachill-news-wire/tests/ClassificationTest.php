<?php
/**
 * Festival and location values are checked before they become terms on Wire stories.
 *
 * @package ExtraChillNewsWire
 */

class ClassificationTest extends WP_UnitTestCase {

	/** Create a term attached to this many new stories, so its count is real. */
	private function create_term( string $taxonomy, string $name, int $stories = 0 ): int {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'name'     => $name,
			)
		);
		for ( $i = 0; $i < $stories; $i++ ) {
			$this->create_story( $term_id, $taxonomy );
		}
		$this->assertSame( $stories, get_term( $term_id, $taxonomy )->count );
		return $term_id;
	}

	private function create_story( int $term_id = 0, string $taxonomy = '' ): int {
		$story = self::factory()->post->create( array( 'post_type' => 'news_wire' ) );
		if ( $term_id ) {
			$this->assertNotWPError( wp_set_object_terms( $story, array( $term_id ), $taxonomy ) );
		}
		return $story;
	}

	/** The value Data Machine would assign, through the filter it runs. */
	private function assigned_value( string $value, string $taxonomy, int $post_id ) {
		return apply_filters( 'datamachine_taxonomy_assign_value', $value, $taxonomy, $post_id );
	}

	private function term_ids( int $post_id, string $taxonomy ): array {
		return wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
	}

	/** Audit findings by term ID. */
	private function audit( bool $apply ): array {
		return array_column( ec_news_wire_audit_classifications( $apply ), null, 'term_id' );
	}

	public function test_placeholders_and_taxonomy_labels_are_rejected(): void {
		$story = $this->create_story();
		$this->create_term( 'festival', 'ai_decides' );
		$this->create_term( 'location', 'location:' );

		$this->assertSame( '', $this->assigned_value( 'ai_decides', 'festival', $story ) );
		$this->assertSame( '', $this->assigned_value( 'location:', 'location', $story ) );
	}

	public function test_known_names_resolve_to_the_existing_term(): void {
		$story    = $this->create_story();
		$bonnaroo = $this->create_term( 'festival', 'Bonnaroo', 1 );
		$this->create_term( 'festival', 'Primavera Sound Barcelona' );

		$this->assertSame( (string) $bonnaroo, $this->assigned_value( 'Bonnaroo', 'festival', $story ) );
	}

	public function test_missing_space_duplicates_resolve_to_the_stronger_term(): void {
		$story = $this->create_story();
		// The weak duplicate is older, so only the story counts can pick the other one.
		$this->create_term( 'location', 'primaverasound', 1 );
		$strong = $this->create_term( 'location', 'Primavera Sound', 2 );

		$this->assertSame( (string) $strong, $this->assigned_value( 'primaverasound', 'location', $story ) );
	}

	public function test_city_and_state_names_are_held_for_review(): void {
		$story = $this->create_story();
		$this->create_term( 'location', 'Austin', 1 );

		$this->assertSame( '', $this->assigned_value( 'Austin, Texas', 'location', $story ) );
	}

	public function test_other_post_types_are_left_alone(): void {
		$this->assertSame( 'ai_decides', $this->assigned_value( 'ai_decides', 'festival', self::factory()->post->create() ) );
	}

	public function test_dry_run_reports_problems_without_changing_anything(): void {
		$placeholder = $this->create_term( 'festival', 'ai_decides', 1 );
		$label       = $this->create_term( 'location', 'location:', 1 );
		$austin      = $this->create_term( 'location', 'Austin', 1 );
		$ambiguous   = $this->create_term( 'location', 'Austin, Texas' );
		$strong      = $this->create_term( 'location', 'Primavera Sound', 2 );
		$weak        = $this->create_term( 'location', 'primaverasound', 1 );
		$blog_post   = self::factory()->post->create();
		wp_set_object_terms( $blog_post, array( $ambiguous ), 'location' );

		$changes = array();
		foreach ( array( 'added_term_relationship', 'deleted_term_relationships', 'delete_term' ) as $hook ) {
			add_action(
				$hook,
				static function () use ( $hook, &$changes ): void {
					$changes[] = $hook;
				}
			);
		}
		$findings = $this->audit( false );

		$this->assertSame( array(), $changes );
		$this->assertEqualSets( array( $placeholder, $label, $ambiguous, $weak ), array_keys( $findings ) );
		$this->assertSame( 'detach', $findings[ $placeholder ]['action'] );
		$this->assertSame( 'detach', $findings[ $label ]['action'] );
		$this->assertSame( array( 'merge', $strong, 1 ), array( $findings[ $weak ]['action'], $findings[ $weak ]['target'], $findings[ $weak ]['posts'] ) );
		$this->assertSame( array( 'review', $austin, 0 ), array( $findings[ $ambiguous ]['action'], $findings[ $ambiguous ]['target'], $findings[ $ambiguous ]['posts'] ) );
	}

	public function test_apply_repairs_stories_and_skips_reviews(): void {
		$placeholder = $this->create_term( 'festival', 'ai_decides' );
		$strong      = $this->create_term( 'location', 'Primavera Sound', 2 );
		$weak        = $this->create_term( 'location', 'primaverasound' );
		$ambiguous   = $this->create_term( 'location', 'Austin, Texas' );
		$this->create_term( 'location', 'Austin', 1 );
		$detached = $this->create_story( $placeholder, 'festival' );
		$merged   = $this->create_story( $weak, 'location' );
		$held     = $this->create_story( $ambiguous, 'location' );

		$findings = $this->audit( true );

		$this->assertSame( 'repaired', $findings[ $placeholder ]['result'] );
		$this->assertSame( array(), $this->term_ids( $detached, 'festival' ) );
		$this->assertNull( get_term( $placeholder, 'festival' ) );
		$this->assertSame( 'repaired', $findings[ $weak ]['result'] );
		$this->assertSame( array( $strong ), $this->term_ids( $merged, 'location' ) );
		$this->assertNull( get_term( $weak, 'location' ) );
		$this->assertSame( 'review required', $findings[ $ambiguous ]['result'] );
		$this->assertSame( array( $ambiguous ), $this->term_ids( $held, 'location' ) );
	}

	public function test_a_failed_merge_keeps_the_original_term(): void {
		$strong = $this->create_term( 'location', 'Primavera Sound', 2 );
		$weak   = $this->create_term( 'location', 'primaverasound' );
		$story  = $this->create_story( $weak, 'location' );

		// Someone deletes the better term just before the story is moved to it.
		$delete = static function ( $args, $term ) use ( $strong, &$delete ) {
			if ( $strong === $term ) {
				remove_filter( 'term_exists_default_query_args', $delete );
				wp_delete_term( $strong, 'location' );
			}
			return $args;
		};
		add_filter( 'term_exists_default_query_args', $delete, 10, 2 );
		$findings = $this->audit( true );

		$this->assertNull( get_term( $strong, 'location' ) );
		$this->assertSame( 'partial (1 error(s))', $findings[ $weak ]['result'] );
		$this->assertSame( array( $weak ), $this->term_ids( $story, 'location' ) );
	}
}
