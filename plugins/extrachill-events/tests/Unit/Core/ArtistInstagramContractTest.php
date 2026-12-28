<?php
/**
 * The Events contract's Instagram reader on real WordPress.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Core\ArtistUrlSubmissionsTable;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Reads the stored profile and leaves out an account the given user submitted. */
final class ArtistInstagramContractTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const URL = 'https://www.instagram.com/the.band/';

	/** @var int Artist term ID. */
	private int $artist = 0;

	public function set_up(): void {
		$this->enter_events_site();
		$this->artist = self::factory()->term->create( array( 'taxonomy' => 'artist' ) );
		// The first contract call loads the submissions table class.
		$this->assertSame( '', extrachill_events_artist_instagram_url( $this->artist ) );
		ArtistUrlSubmissionsTable::create_table();
	}

	/** @return array<string,array{string,string}> */
	public static function stored_values(): array {
		return array(
			'handle'       => array( 'the.band', self::URL ),
			'at handle'    => array( '@The.Band', self::URL ),
			'profile URL'  => array( 'https://www.instagram.com/The.Band/?igsh=1', self::URL ),
			'bare URL'     => array( 'instagram.com/the.band#x', self::URL ),
			'not a handle' => array( 'the band', '' ),
			'another site' => array( 'https://example.com/the.band', '' ),
		);
	}

	/** @dataProvider stored_values */
	public function test_stored_value_gives_one_profile_url( string $stored, string $expected ): void {
		update_term_meta( $this->artist, 'instagram', $stored );
		$this->assertSame( $expected, extrachill_events_artist_instagram_url( $this->artist ) );
	}

	public function test_only_the_submitters_own_approved_account_is_left_out(): void {
		update_term_meta( $this->artist, 'instagram', 'the.band' );
		$submitter = self::factory()->user->create();
		$other     = self::factory()->user->create();
		$this->submit( $submitter, 'https://instagram.com/The.Band?igsh=1' );
		$this->submit( $other, 'https://www.instagram.com/another.band/' );

		$this->assertSame( '', extrachill_events_artist_instagram_url( $this->artist, $submitter ) );
		$this->assertSame( self::URL, extrachill_events_artist_instagram_url( $this->artist, $other ) );
		$this->assertSame( self::URL, extrachill_events_artist_instagram_url( $this->artist, self::factory()->user->create() ) );
	}

	public function test_no_link_when_the_submissions_cannot_be_read(): void {
		update_term_meta( $this->artist, 'instagram', 'the.band' );
		$user  = self::factory()->user->create();
		$table = ArtistUrlSubmissionsTable::table_name();
		$break = static fn( $query ) => str_contains( $query, $table ) ? str_replace( $table, $table . '_missing', $query ) : $query;
		add_filter( 'query', $break );
		$url = extrachill_events_artist_instagram_url( $this->artist, $user );
		remove_filter( 'query', $break );
		$this->assertSame( '', $url );
	}

	public function test_only_pending_source_artist_references_block_merges(): void {
		$source = get_term( $this->artist, 'artist' );
		$target = self::factory()->term->create_and_get( array( 'taxonomy' => 'artist' ) );
		$this->assertSame( array(), apply_filters( 'datamachine_term_merge_blockers', array(), $source, $target ) );
		foreach ( array( 'artist_term_id', 'suggested_artist_term_id', 'entity_term_id' ) as $field ) {
			$url = 'https://example.com/' . $field;
			$row = ArtistUrlSubmissionsTable::insert(
				array(
					'user_id'         => self::factory()->user->create(),
					'url'             => $url,
					'url_hash'        => hash( 'sha256', $url ),
					'entity_taxonomy' => 'artist',
					$field            => $source->term_id,
				)
			);
			$this->assertIsInt( $row );
			$this->assertContains( 'artist_url_submission', array_column( apply_filters( 'datamachine_term_merge_blockers', array(), $source, $target ), 'code' ) );
			$this->assertSame( array(), apply_filters( 'datamachine_term_merge_blockers', array(), $target, $source ) );
			ArtistUrlSubmissionsTable::update( $row, array( 'status' => ArtistUrlSubmissionsTable::STATUS_APPROVED ) );
			$this->assertSame( array(), apply_filters( 'datamachine_term_merge_blockers', array(), $source, $target ) );
		}
	}

	/** Store an approved event source submission. */
	private function submit( int $user_id, string $url ): void {
		$row = ArtistUrlSubmissionsTable::insert(
			array(
				'user_id'  => $user_id,
				'url'      => $url,
				'url_hash' => hash( 'sha256', $url ),
			)
		);
		$this->assertIsInt( $row );
		ArtistUrlSubmissionsTable::update( $row, array( 'status' => ArtistUrlSubmissionsTable::STATUS_APPROVED ) );
	}
}
