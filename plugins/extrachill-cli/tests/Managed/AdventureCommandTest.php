<?php
/**
 * `wp extrachill content adventure` over real adventure blocks (extrachill#2235).
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\Commands\Content\AdventureCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChill\CLI\Tests\Support\TestAbilities;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once dirname( __DIR__ ) . '/support/TestAbilities.php';

final class AdventureCommandTest extends CommandTestCase {
	use TestAbilities;

	/** An adventure with every key the owner stores, in the owner's order. */
	private const ADVENTURE = array(
		'title'            => 'Last Call',
		'adventure_prompt' => 'Get the van back.',
		'persona'          => 'A laconic narrator.',
		'paths'            => array(
			array(
				'label'  => 'Bar',
				'prompt' => 'A dim bar.',
				'steps'  => array(
					array(
						'id'       => 'start',
						'label'    => 'Walk in',
						'prompt'   => 'The door creaks.',
						'triggers' => array(
							array(
								'action'      => 'Leave',
								'destination' => 'end_game',
							),
						),
					),
				),
			),
		),
	);

	/** @var string[] Adventure files written by the test. */
	private array $files = array();

	protected static function network_site_keys(): array {
		return array();
	}

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		array_map( 'unlink', $this->files );
		$this->files = array();
		parent::tear_down();
	}

	/** Write an adventure file. Its post_status key is not part of an adventure. */
	private function adventure_file( array $changes = array() ): string {
		$file = (string) tempnam( sys_get_temp_dir(), 'adv' );
		file_put_contents( $file, wp_json_encode( array_merge( self::ADVENTURE, array( 'post_status' => 'publish' ), $changes ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture file.
		$this->files[] = $file;
		return $file;
	}

	/** An adventure whose only trigger leads to a step that does not exist. */
	private function broken_adventure_file(): string {
		$paths = self::ADVENTURE['paths'];

		$paths[0]['steps'][0]['triggers'][0]['destination'] = 'nowhere';
		return $this->adventure_file( array( 'paths' => $paths ) );
	}

	private function create( array $flags ): callable {
		return static fn() => ( new AdventureCommand() )->create( array(), $flags );
	}

	/** Create a post holding two adventures and return its ID. */
	private function post_with_two_adventures(): int {
		$this->run_cli( $this->create( array( 'file' => $this->adventure_file() ) ) );
		$post_id = $this->ability_results( 'extrachill/ai-adventure-create' )[0]['post_id'];
		$this->run_cli(
			$this->create(
				array(
					'file'    => $this->adventure_file( array( 'title' => 'Second Set' ) ),
					'post_id' => (string) $post_id,
				)
			)
		);
		return $post_id;
	}

	private function stored_title( int $post_id, int $index ): string {
		return wp_get_ability( 'extrachill/ai-adventure-get' )->execute(
			array(
				'post_id' => $post_id,
				'index'   => $index,
			)
		)['adventure']['title'];
	}

	public function test_create_forwards_the_adventure_and_post_flags_only(): void {
		$this->run_cli(
			$this->create(
				array(
					'file'      => $this->adventure_file(),
					'title'     => 'Post',
					'status'    => 'draft',
					'post_type' => 'page',
				)
			)
		);

		$this->assertSame(
			array(
				array_merge(
					self::ADVENTURE,
					array(
						'post_title'  => 'Post',
						'post_status' => 'draft',
						'post_type'   => 'page',
					)
				),
			),
			$this->ability_inputs( 'extrachill/ai-adventure-create' )
		);
		$post = get_post( $this->ability_results( 'extrachill/ai-adventure-create' )[0]['post_id'] );
		$this->assertSame( array( 'Post', 'draft', 'page' ), array( $post->post_title, $post->post_status, $post->post_type ) );
		$this->assertStringStartsWith( "Success: Adventure created: post {$post->ID} (1 paths, 1 steps).", $this->cli->output[0] );
	}

	/** The file's own post_status must not publish the post. */
	public function test_unknown_file_keys_are_not_forwarded(): void {
		$this->run_cli( $this->create( array( 'file' => $this->adventure_file() ) ) );

		$this->assertSame( array( self::ADVENTURE ), $this->ability_inputs( 'extrachill/ai-adventure-create' ) );
		$this->assertSame( 'draft', get_post_status( $this->ability_results( 'extrachill/ai-adventure-create' )[0]['post_id'] ) );
	}

	public function test_update_replaces_the_adventure_at_the_index(): void {
		$post_id = $this->post_with_two_adventures();
		$file    = $this->adventure_file( array( 'title' => 'Encore' ) );
		$flags   = array(
			'file'  => $file,
			'index' => '1',
		);

		$this->run_cli( static fn() => ( new AdventureCommand() )->update( array( (string) $post_id ), $flags ) );

		$this->assertSame(
			array(
				array_merge(
					self::ADVENTURE,
					array(
						'title'   => 'Encore',
						'post_id' => $post_id,
						'index'   => 1,
					)
				),
			),
			$this->ability_inputs( 'extrachill/ai-adventure-update' )
		);
		$this->assertSame( 'Last Call', $this->stored_title( $post_id, 0 ) );
		$this->assertSame( 'Encore', $this->stored_title( $post_id, 1 ) );
	}

	public function test_get_json_prints_the_adventure_that_was_stored(): void {
		$this->run_cli( $this->create( array( 'file' => $this->adventure_file() ) ) );
		$post_id = $this->ability_results( 'extrachill/ai-adventure-create' )[0]['post_id'];

		$this->run_cli( static fn() => ( new AdventureCommand() )->get( array( (string) $post_id ), array( 'format' => 'json' ) ) );

		$this->assertSame( self::ADVENTURE, $this->cli->json() );
	}

	public function test_validate_lists_the_errors_and_stops(): void {
		$file = $this->broken_adventure_file();

		$error = $this->command_error( static fn() => ( new AdventureCommand() )->validate( array(), array( 'file' => $file ) ) );

		$this->assertSame( 'Adventure is invalid (1 errors).', $error );
		$this->assertSame( array( 'unknown_destination' ), array_column( $this->cli->tables()[0], 'code' ) );
	}

	public function test_ability_errors_are_shown_as_they_are(): void {
		$error = $this->command_error( $this->create( array( 'file' => $this->broken_adventure_file() ) ) );

		$this->assertStringStartsWith( 'The adventure is invalid: ', $error );
		$this->assertStringContainsString( 'nowhere', $error );
	}

	public function test_missing_ability_names_the_owner_plugin(): void {
		$file = $this->adventure_file();
		$this->remove_ability( 'extrachill/ai-adventure-validate' );
		$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );

		$error = $this->command_error( static fn() => ( new AdventureCommand() )->validate( array(), array( 'file' => $file ) ) );

		$this->assertStringContainsString( 'extrachill-ai-adventure', $error );
	}
}
