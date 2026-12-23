<?php
/**
 * Event @type comes from the event_type term's schema type, never the block.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SchemaTestCase;

use function ExtraChill\SEO\Schema\ec_seo_resolve_event_schema_type;

require_once dirname( __DIR__, 2 ) . '/Support/SchemaTestCase.php';

final class SchemaEventTypeTest extends SchemaTestCase {

	public function test_music_event_from_concert_term_meta(): void {
		$post = $this->event();
		$this->assign( $post, 'event_type', array( 'Concert' => array( '_schema_type' => 'MusicEvent' ) ) );

		$this->assertSame( 'MusicEvent', $this->build( $post )['@type'] );
		$this->assertSame( 'MusicEvent', ec_seo_resolve_event_schema_type( $post->ID ) );
	}

	public function test_event_from_other_term_meta(): void {
		$post = $this->event();
		$this->assign( $post, 'event_type', array( 'Other' => array( '_schema_type' => 'Event' ) ) );

		$this->assertSame( 'Event', $this->build( $post )['@type'] );
	}

	public function test_comedy_event_from_comedy_term_meta(): void {
		$post = $this->event();
		$this->assign( $post, 'event_type', array( 'Comedy' => array( '_schema_type' => 'ComedyEvent' ) ) );

		$this->assertSame( 'ComedyEvent', $this->build( $post )['@type'] );
	}

	public function test_falls_back_to_event_when_no_event_type_term(): void {
		$post = $this->event();
		$this->assign( $post, 'event_type', array() );

		$this->assertSame( 'Event', ec_seo_resolve_event_schema_type( $post->ID ) );
		$this->assertSame( 'Event', $this->build( $post )['@type'] );
	}

	public function test_falls_back_to_event_when_schema_type_meta_missing(): void {
		$post       = $this->event();
		list( $id ) = $this->assign( $post, 'event_type', array( 'Unmapped' => array() ) );
		$this->assertFalse( metadata_exists( 'term', $id, '_schema_type' ) );

		$this->assertSame( 'Event', ec_seo_resolve_event_schema_type( $post->ID ) );
	}

	public function test_falls_back_to_event_when_schema_type_meta_empty(): void {
		$post = $this->event();
		$this->assign( $post, 'event_type', array( 'Concert' => array( '_schema_type' => '   ' ) ) );

		$this->assertSame( 'Event', ec_seo_resolve_event_schema_type( $post->ID ) );
	}

	public function test_falls_back_to_event_when_schema_type_unrecognised(): void {
		$post = $this->event();
		$this->assign( $post, 'event_type', array( 'Hackathon' => array( '_schema_type' => 'HackathonEvent' ) ) );

		$this->assertSame( 'Event', ec_seo_resolve_event_schema_type( $post->ID ) );
		$this->assertSame( 'Event', $this->build( $post )['@type'] );
	}

	/** WordPress returns an event's terms by name, so "first" is alphabetical. */
	public function test_multi_term_uses_first_recognised_schema_type(): void {
		$post = $this->event();
		$this->assign(
			$post,
			'event_type',
			array(
				'All Kinds' => array( '_schema_type' => 'Event' ),
				'Comedy'    => array( '_schema_type' => 'ComedyEvent' ),
			)
		);

		$this->assertSame( 'Event', ec_seo_resolve_event_schema_type( $post->ID ) );
	}

	public function test_multi_term_skips_unrecognised_then_uses_next_recognised(): void {
		$post = $this->event();
		$this->assign(
			$post,
			'event_type',
			array(
				'Business Hackathon' => array( '_schema_type' => 'HackathonEvent' ),
				'Comedy'             => array( '_schema_type' => 'ComedyEvent' ),
			)
		);

		$this->assertSame( 'ComedyEvent', ec_seo_resolve_event_schema_type( $post->ID ) );
	}

	public function test_does_not_derive_type_from_block_event_type_attribute(): void {
		$post = $this->event(
			array(
				'startDate' => '2026-04-20',
				'eventType' => 'MusicEvent',
			)
		);
		$this->assign( $post, 'event_type', array( 'Other' => array( '_schema_type' => 'Event' ) ) );

		$this->assertSame( 'Event', $this->build( $post )['@type'] );
	}

	public function test_music_event_entity_shape_is_unchanged_aside_from_resolved_type(): void {
		$post = $this->event( array( 'startDate' => '2026-04-20' ), array( 'post_title' => '2nd Annual 420 Festival' ) );
		$this->assign( $post, 'event_type', array( 'Concert' => array( '_schema_type' => 'MusicEvent' ) ) );

		$schema = $this->build( $post );

		$this->assertSame( 'MusicEvent', $schema['@type'] );
		$this->assertSame( get_permalink( $post ) . '#event', $schema['@id'] );
		$this->assertSame( '2nd Annual 420 Festival', $schema['name'] );
		$this->assertSame( '2026-04-20', $schema['startDate'] );
		$this->assertSame( 'https://schema.org/EventScheduled', $schema['eventStatus'] );
		$this->assertSame( 'https://schema.org/OfflineEventAttendanceMode', $schema['eventAttendanceMode'] );
	}
}
