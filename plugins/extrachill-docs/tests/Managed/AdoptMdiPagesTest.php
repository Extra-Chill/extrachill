<?php
/**
 * Adopting existing docs pages into the Markdown importer's source keys.
 *
 * @package ExtraChillDocs
 */

require_once dirname( __DIR__ ) . '/support/DocsSiteTestCase.php';

final class AdoptMdiPagesTest extends DocsSiteTestCase {

	private const SOURCE_PATH = 'plugins/extrachill-docs/docs/user/connect.md';

	/** A page published from the real connect.md before the importer existed. */
	private int $page_id = 0;

	public function set_up() {
		parent::set_up();
		$this->page_id = $this->create_page( 'connect', $this->create_page( 'mcp' ), array( 'meta_input' => array( '_source_path' => self::SOURCE_PATH ) ) );
	}

	private function adopt( array $input = array( 'apply' => true ) ): array {
		return extrachill_docs_execute_adopt_mdi_pages( $input );
	}

	public function test_the_default_is_a_dry_run(): void {
		$before = get_post_meta( $this->page_id );

		$result = $this->adopt( array() );

		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['dry_run'] );
		$this->assertSame( array( 'adopt' ), array_column( $result['rows'], 'action' ) );
		$this->assertSame( $before, get_post_meta( $this->page_id ) );
	}

	public function test_an_adopted_page_is_updated_in_place_by_the_importer(): void {
		$this->assertTrue( $this->adopt()['success'] );
		foreach ( array( '_markdown_source_path', '_markdown_source_identity' ) as $key ) {
			$this->assertSame( self::SOURCE_PATH, get_post_meta( $this->page_id, $key, true ), $key );
		}

		$after = get_post_meta( $this->page_id );
		$this->assertSame( array( 'unchanged' ), array_column( $this->adopt()['rows'], 'action' ), 'A second run changes nothing.' );
		$this->assertSame( $after, get_post_meta( $this->page_id ) );

		$published = extrachill_docs_execute_publish_plugin_docs( array( 'repo' => 'plugins/extrachill-docs' ) );
		$this->assertSame( array( $this->page_id ), array_column( $published['rows'][0]['updated'], 'id' ) );
		$this->assertSame( array(), $published['rows'][0]['created'] );
	}

	public function test_a_conflicting_owner_is_never_overwritten(): void {
		$this->adopt();
		update_post_meta( $this->page_id, '_markdown_source_identity', 'other-owner' );
		$before = get_post_meta( $this->page_id );

		$result = $this->adopt();

		$this->assertFalse( $result['success'] );
		$this->assertSame( array( 'conflict' ), array_column( $result['rows'], 'action' ) );
		$this->assertSame( $before, get_post_meta( $this->page_id ) );
	}
}
