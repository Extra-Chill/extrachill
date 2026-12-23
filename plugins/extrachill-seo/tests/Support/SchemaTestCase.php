<?php
/**
 * Shared base for the event schema WordPress tests.
 *
 * @package ExtraChill\SEO\Tests
 */

namespace ExtraChill\SEO\Tests\Support;

use WP_Post;

use function ExtraChill\SEO\Schema\ec_seo_build_event_schema;
use function ExtraChill\SEO\Schema\ec_seo_extract_event_details_block;

require_once __DIR__ . '/SeoTestCase.php';

/**
 * Builds schema on the events site from saved events, venues and terms.
 */
abstract class SchemaTestCase extends SeoTestCase {

	public function set_up(): void {
		parent::set_up();
		// Imported events are stored unfiltered, entities included.
		$user_id = self::factory()->user->create();
		grant_super_admin( $user_id );
		wp_set_current_user( $user_id );
		$this->use_site( 'events' );
		register_taxonomy_for_object_type( 'artist', 'data_machine_events' );
		register_taxonomy_for_object_type( 'location', 'data_machine_events' );
	}

	/** Save an event authored with these block attributes. */
	protected function event( array $attrs = array( 'startDate' => '2026-04-20' ), array $post = array() ): WP_Post {
		return get_post( $this->create_event( null, null, $post, $attrs ) );
	}

	/** Build the Event entity from a saved event's own block. */
	protected function build( WP_Post $post ): ?array {
		return ec_seo_build_event_schema( $post, ec_seo_extract_event_details_block( $post->post_content ) );
	}

	/** Schema of a new event authored with these block attributes. */
	protected function schema( array $attrs, array $post = array() ): ?array {
		return $this->build( $this->event( $attrs, $post ) );
	}

	/**
	 * Assign terms to an event, replacing any it has.
	 *
	 * @param WP_Post             $post     Event.
	 * @param string              $taxonomy Taxonomy.
	 * @param array<string,array> $terms    Term meta by term name.
	 * @return int[] Term IDs.
	 */
	protected function assign( WP_Post $post, string $taxonomy, array $terms ): array {
		$ids = array();
		foreach ( $terms as $name => $meta ) {
			$existing = get_term_by( 'name', $name, $taxonomy );
			$term_id  = $existing ? $existing->term_id : self::factory()->term->create(
				array(
					'taxonomy' => $taxonomy,
					'name'     => $name,
				)
			);
			foreach ( $meta as $key => $value ) {
				update_term_meta( $term_id, $key, $value );
			}
			$ids[] = $term_id;
		}
		wp_set_object_terms( $post->ID, $ids, $taxonomy );
		return $ids;
	}

	/** Store an image attachment and return its ID. */
	protected function image(): int {
		return self::factory()->attachment->create_object( 'featured.jpg', 0, array( 'post_mime_type' => 'image/jpeg' ) );
	}
}
