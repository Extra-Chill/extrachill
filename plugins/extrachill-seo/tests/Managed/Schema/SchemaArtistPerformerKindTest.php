<?php
/**
 * Artist profile schema follows the performer kind.
 *
 * @package ExtraChill\SEO\Tests
 */

declare( strict_types=1 );

namespace ExtraChill\SEO\Tests\Managed\Schema;

use ExtraChill\SEO\Tests\Support\SeoTestCase;

use function ExtraChill\SEO\Schema\ec_seo_artist_schema_type;
use function ExtraChill\SEO\Schema\ec_seo_emit_artist_schema;

require_once dirname( __DIR__, 2 ) . '/Support/SeoTestCase.php';

final class SchemaArtistPerformerKindTest extends SeoTestCase {

	private int $artist_id;

	public function set_up(): void {
		parent::set_up();
		$this->use_site( 'artist' );
		$this->artist_id = self::factory()->post->create(
			array(
				'post_type'    => 'artist_profile',
				'post_title'   => 'Bobby Baker',
				'post_content' => 'Charleston comic.',
			)
		);
		$genre = get_term_by( 'slug', 'rock', 'genre' );
		wp_set_object_terms(
			$this->artist_id,
			$genre ? $genre->term_id : self::factory()->term->create(
				array(
					'taxonomy' => 'genre',
					'name'     => 'Rock',
					'slug'     => 'rock',
				)
			),
			'genre'
		);
		$this->go_to( get_permalink( $this->artist_id ) );
	}

	public function test_music_artist_emits_music_group_with_genre(): void {
		ec_artist_set_performer_kind( $this->artist_id, 'music' );
		$entity = $this->emit();

		$this->assertSame( 'MusicGroup', $entity['@type'] );
		$this->assertSame( get_permalink( $this->artist_id ) . '#musicgroup', $entity['@id'] );
		$this->assertSame( array( 'Rock' ), $entity['genre'] );
	}

	public function test_comedy_artist_emits_performing_group_without_genre(): void {
		ec_artist_set_performer_kind( $this->artist_id, 'comedy' );
		$entity = $this->emit();

		$this->assertSame( 'PerformingGroup', $entity['@type'] );
		$this->assertSame( get_permalink( $this->artist_id ) . '#musicgroup', $entity['@id'], 'The @id fragment must stay stable across kinds.' );
		$this->assertSame( 'Bobby Baker', $entity['name'] );
		$this->assertArrayNotHasKey( 'genre', $entity );
	}

	public function test_data_without_performer_kind_keeps_music_group(): void {
		$this->assertFalse( metadata_exists( 'post', $this->artist_id, '_artist_performer_kind' ) );
		$entity = $this->emit();

		$this->assertSame( 'MusicGroup', $entity['@type'] );
		$this->assertSame( array( 'Rock' ), $entity['genre'] );
	}

	public function test_schema_type_resolution_allows_only_performer_types(): void {
		$this->assertSame( 'MusicGroup', ec_seo_artist_schema_type( array() ) );
		$this->assertSame( 'PerformingGroup', ec_seo_artist_schema_type( array( 'schema_type' => 'PerformingGroup' ) ) );
		$this->assertSame( 'MusicGroup', ec_seo_artist_schema_type( array( 'schema_type' => 'Organization' ) ) );
	}

	/** The entity emitted for the visited profile. */
	private function emit(): array {
		$graph = ec_seo_emit_artist_schema( array() );
		$this->assertCount( 1, $graph );
		return $graph[0];
	}
}
