<?php
/**
 * `wp extrachill content photo-contest` over real contest entries and votes (extrachill-cli#164).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Content\PhotoContestCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChill\CLI\Tests\Support\TestAbilities;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/TestAbilities.php';

final class PhotoContestCommandTest extends CommandTestCase {
	use TestAbilities;

	private const CONTEST = 'contest-1729';
	private const TOP     = 'extrachill/photo-contest-top';
	private const HIDE    = 'extrachill/photo-contest-hide';
	private const LISTING = 'extrachill/photo-contest-list';

	/** Contest post ID. */
	private int $post_id;

	/** Entry with two votes and an Instagram handle. */
	private int $winner;

	/** Hidden entry with one vote and no Instagram handle. */
	private int $hidden;

	protected static function network_site_keys(): array {
		return array();
	}

	/** A contest whose first entry has one vote and is hidden, and whose second has two. */
	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->post_id = $this->create_contest( self::CONTEST );
		$this->hidden  = $this->create_entry( 'Hidden Fan', '', 1 );
		$this->winner  = $this->create_entry( 'Chubes', 'extrachill', 2 );
		update_post_meta( $this->hidden, EXTRACHILL_PHOTO_CONTEST_META_HIDDEN, '1' );
	}

	private function create_contest( string $contest_id ): int {
		return self::factory()->post->create( array( 'post_content' => '<!-- wp:extrachill/photo-contest {"contestId":"' . $contest_id . '"} /-->' ) );
	}

	private function create_entry( string $name, string $instagram, int $votes ): int {
		$entry_id = self::factory()->attachment->create_object( "entry-{$votes}.jpg", $this->post_id, array( 'post_mime_type' => 'image/jpeg' ) );
		update_post_meta( $entry_id, EXTRACHILL_PHOTO_CONTEST_META_CONTEST, self::CONTEST );
		update_post_meta( $entry_id, EXTRACHILL_PHOTO_CONTEST_META_NAME, $name );
		if ( '' !== $instagram ) {
			update_post_meta( $entry_id, EXTRACHILL_PHOTO_CONTEST_META_INSTAGRAM, $instagram );
		}
		for ( $vote = 0; $vote < $votes; $vote++ ) {
			$comment_id = self::factory()->comment->create(
				array(
					'comment_post_ID' => $this->post_id,
					'comment_type'    => EXTRACHILL_IMAGE_VOTE_COMMENT_TYPE,
				)
			);
			add_comment_meta( $comment_id, 'instance_id', extrachill_content_blocks_photo_contest_entry_instance_id( self::CONTEST, $entry_id ) );
		}
		return $entry_id;
	}

	/** Run a listing subcommand on the contest. */
	private function contest_command( string $subcommand, array $flags = array() ): callable {
		$flags += array(
			'post'    => (string) $this->post_id,
			'contest' => self::CONTEST,
		);
		return static fn() => ( new PhotoContestCommand() )->$subcommand( array(), $flags );
	}

	private function hide( array $args, array $flags = array() ): callable {
		return static fn() => ( new PhotoContestCommand() )->hide( $args, $flags );
	}

	private function share_url( int $entry_id ): string {
		return add_query_arg( 'entry', $entry_id, get_permalink( $this->post_id ) );
	}

	/** The contest reference every listing input carries. */
	private function contest_input( array $more = array() ): array {
		return array(
			'post_id'    => $this->post_id,
			'contest_id' => self::CONTEST,
		) + $more;
	}

	/** Assert the only input an ability ran with, types included, in any key order. */
	private function assert_input( string $ability, array $expected ): void {
		$inputs = $this->ability_inputs( $ability );
		$this->assertCount( 1, $inputs );
		ksort( $expected );
		ksort( $inputs[0] );
		$this->assertSame( $expected, $inputs[0] );
	}

	public function test_top_ranks_entries_by_votes(): void {
		$this->run_cli(
			$this->contest_command(
				'top',
				array(
					'limit'          => '5',
					'include-hidden' => true,
				)
			)
		);

		$this->assert_input(
			self::TOP,
			$this->contest_input(
				array(
					'count'          => 5,
					'include_hidden' => true,
				)
			)
		);
		$this->assertSame(
			array(
				array(
					'rank'      => '1',
					'entry_id'  => (string) $this->winner,
					'votes'     => '2',
					'name'      => 'Chubes',
					'instagram' => '@extrachill',
					'hidden'    => '',
					'share_url' => $this->share_url( $this->winner ),
				),
				array(
					'rank'      => '2',
					'entry_id'  => (string) $this->hidden,
					'votes'     => '1',
					'name'      => 'Hidden Fan',
					'instagram' => '',
					'hidden'    => 'yes',
					'share_url' => $this->share_url( $this->hidden ),
				),
			),
			$this->cli->tables()[0]
		);
	}

	public function test_top_defaults_to_ten_visible_entries_and_prints_json(): void {
		$this->run_cli( $this->contest_command( 'top', array( 'format' => 'json' ) ) );

		$input = $this->ability_inputs( self::TOP )[0];
		$this->assertSame( 10, $input['count'] );
		$this->assertEmpty( $input['include_hidden'] ?? false );
		$this->assertSame( array( $this->winner ), array_column( $this->cli->json(), 'entry_id' ) );
		$this->assertSame( array( 'rank', 'entry_id', 'votes', 'name', 'instagram', 'hidden', 'share_url' ), array_keys( $this->cli->json()[0] ) );
	}

	public function test_top_prints_csv(): void {
		$this->run_cli( $this->contest_command( 'top', array( 'format' => 'csv' ) ) );

		$this->assertSame( array( (string) $this->winner ), array_column( $this->cli->csv(), 'entry_id' ) );
	}

	public function test_top_warns_about_an_empty_ranking(): void {
		$this->run_cli( $this->contest_command( 'top', array( 'contest' => 'nobody-entered' ) ) );

		$this->assertSame( array( 'Warning: No entries found.' ), $this->cli->output );
	}

	public function test_top_shows_the_ability_error(): void {
		$error = $this->command_error( $this->contest_command( 'top', array( 'contest' => '' ) ) );

		$this->assertSame( 'A contest ID is required.', $error );
	}

	public function test_missing_ability_names_itself_and_its_owner(): void {
		$this->remove_ability( self::TOP );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$error = $this->command_error( $this->contest_command( 'top' ) );

		$this->assertStringContainsString( self::TOP, $error );
		$this->assertStringContainsString( 'extrachill-content-blocks', $error );
	}

	public function test_hide_hides_an_entry(): void {
		$this->run_cli( $this->hide( array( (string) $this->winner ) ) );

		$this->assert_input(
			self::HIDE,
			array(
				'entry_id' => $this->winner,
				'hidden'   => true,
			)
		);
		$this->assertSame( array( 'Success: Entry hidden.' ), $this->cli->output );
		$this->assertSame( '1', get_post_meta( $this->winner, EXTRACHILL_PHOTO_CONTEST_META_HIDDEN, true ) );
	}

	public function test_unhide_restores_an_entry(): void {
		$this->run_cli( $this->hide( array( (string) $this->hidden ), array( 'unhide' => true ) ) );

		$this->assert_input(
			self::HIDE,
			array(
				'entry_id' => $this->hidden,
				'hidden'   => false,
			)
		);
		$this->assertSame( array( 'Success: Entry restored.' ), $this->cli->output );
		$this->assertSame( '', get_post_meta( $this->hidden, EXTRACHILL_PHOTO_CONTEST_META_HIDDEN, true ) );
	}

	public function test_hide_needs_an_entry_id(): void {
		$this->assertSame( 'A valid entry ID is required.', $this->command_error( $this->hide( array() ) ) );
		$this->assertSame( array(), $this->ability_inputs( self::HIDE ) );
	}

	public function test_hide_shows_the_ability_error(): void {
		$this->assertSame( 'Entry not found.', $this->command_error( $this->hide( array( (string) $this->post_id ) ) ) );
	}

	public function test_list_prints_visible_entries_without_a_rank(): void {
		$this->run_cli( $this->contest_command( 'list' ) );

		$input = $this->ability_inputs( self::LISTING )[0];
		$this->assertSame( array( $this->post_id, self::CONTEST ), array( $input['post_id'], $input['contest_id'] ) );
		$this->assertEmpty( $input['include_hidden'] ?? false );
		$this->assertArrayNotHasKey( 'hidden', $this->ability_results( self::LISTING )[0]['entries'][0], 'The public list says nothing about hiding.' );
		$this->assertSame(
			array(
				array(
					'entry_id'  => (string) $this->winner,
					'votes'     => '2',
					'name'      => 'Chubes',
					'instagram' => '@extrachill',
					'hidden'    => '',
					'share_url' => $this->share_url( $this->winner ),
				),
			),
			$this->cli->tables()[0]
		);
	}

	public function test_list_includes_hidden_entries_and_prints_json(): void {
		$this->run_cli(
			$this->contest_command(
				'list',
				array(
					'include-hidden' => true,
					'format'         => 'json',
				)
			)
		);

		$this->assert_input( self::LISTING, $this->contest_input( array( 'include_hidden' => true ) ) );
		$this->assertSame( array( $this->hidden, $this->winner ), array_column( $this->cli->json(), 'entry_id' ) );
	}

	public function test_list_shows_the_ability_error(): void {
		$this->assertSame( 'Contest not found.', $this->command_error( $this->contest_command( 'list', array( 'contest' => 'nope' ) ) ) );
	}

	public function test_list_warns_about_an_empty_contest(): void {
		$this->run_cli(
			$this->contest_command(
				'list',
				array(
					'post'    => (string) $this->create_contest( 'empty' ),
					'contest' => 'empty',
				)
			)
		);

		$this->assertSame( array( 'Warning: No entries found.' ), $this->cli->output );
	}
}
