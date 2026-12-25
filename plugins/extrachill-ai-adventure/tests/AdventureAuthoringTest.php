<?php
/**
 * Runtime coverage for the AI Adventure authoring abilities.
 *
 * Uses examples/adventure.json as the authored fixture.
 *
 * @package ExtraChillAIAdventure
 */

class AdventureAuthoringTest extends WP_UnitTestCase {

	/**
	 * Decoded examples/adventure.json.
	 *
	 * @var array
	 */
	private array $adventure;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->adventure = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/examples/adventure.json' ), true );
	}

	/**
	 * Return the codes of every validation error for an adventure.
	 *
	 * @param array $adventure Structured adventure.
	 * @return string[]
	 */
	private function error_codes( array $adventure ): array {
		return array_column( extrachill_ai_adventure_validate_ability_execute( $adventure )['errors'], 'code' );
	}

	public function test_example_fixture_is_valid(): void {
		$result = extrachill_ai_adventure_validate_ability_execute( $this->adventure );

		$this->assertTrue( $result['valid'], wp_json_encode( $result['errors'] ) );
		$this->assertSame( 2, $result['path_count'] );
		$this->assertSame( 4, $result['step_count'] );
	}

	public function test_create_produces_a_playable_resolvable_published_adventure(): void {
		$result = extrachill_ai_adventure_create_ability_execute( array_merge( $this->adventure, array( 'post_status' => 'publish' ) ) );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['created'] );
		$this->assertSame( 4, $result['step_count'] );
		$this->assertSame( 0, $result['block_index'] );

		$post   = get_post( $result['post_id'] );
		$blocks = parse_blocks( $post->post_content );
		$this->assertSame( 'extrachill/ai-adventure', $blocks[0]['blockName'] );
		$this->assertCount( 2, $blocks[0]['innerBlocks'] );
		$this->assertSame( 'extrachill/ai-adventure-step', $blocks[0]['innerBlocks'][0]['innerBlocks'][0]['blockName'] );
		$this->assertSame( 'bar-arrival', $blocks[0]['innerBlocks'][0]['innerBlocks'][0]['attrs']['stepId'] );

		$config = extrachill_ai_adventure_normalize_config( $blocks[0]['attrs'] );
		$this->assertIsArray( $config );
		$this->assertSame( 'bar-arrival', $config['first_step'] );
		$this->assertCount( 4, $config['steps'] );
		$this->assertSame( 'end_game', $config['steps']['yard-van']['triggers'][0]['destination'] );

		$resolved = extrachill_ai_adventure_resolve_reference(
			array(
				'blog' => get_current_blog_id(),
				'post' => $result['post_id'],
				'fp'   => extrachill_ai_adventure_fingerprint( $blocks[0]['attrs'] ),
			)
		);
		$this->assertIsArray( $resolved );
		$this->assertSame( $config, $resolved );
	}

	public function test_inner_markup_matches_block_save_output(): void {
		// On multisite only super admins save unfiltered HTML; KSES reorders attributes for everyone else.
		$super_admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_site_option( 'site_admins', array() ); // The sandbox install stores a bare string here.
		grant_super_admin( $super_admin );
		wp_set_current_user( $super_admin );

		$result  = extrachill_ai_adventure_create_ability_execute( $this->adventure );
		$content = get_post( $result['post_id'] )->post_content;

		$this->assertStringContainsString( '<div class="wp-block-extrachill-ai-adventure-path"><h3>The Bar</h3><p class="ai-adventure-path-prompt">A dim dive bar where everyone knows the tow-yard owner &amp; owes him a favor.</p><!-- wp:extrachill/ai-adventure-step', $content );
		$this->assertStringContainsString( '<div data-step-id="yard-gate" data-triggers="[{&quot;triggerPhrase&quot;:&quot;Player befriends the dog&quot;,&quot;destinationStep&quot;:&quot;yard-van&quot;}]" class="wp-block-extrachill-ai-adventure-step"><h4>The Gate</h4><p class="ai-adventure-step-prompt">', $content );

		$blocks = parse_blocks( $content );
		$inner  = json_decode( $blocks[0]['attrs']['innerBlocksJSON'], true );
		$this->assertSame( array( 'name', 'attributes', 'innerBlocks' ), array_keys( $inner[0] ) );
		$this->assertSame( array( 'label', 'pathPrompt' ), array_keys( $inner[0]['attributes'] ) );
		$this->assertSame( array( 'label', 'stepPrompt', 'stepId', 'triggers' ), array_keys( $inner[0]['innerBlocks'][0]['attributes'] ) );
		$this->assertSame( serialize_blocks( $blocks ), $content );
	}

	public function test_get_round_trips_create_input(): void {
		$result = extrachill_ai_adventure_create_ability_execute( $this->adventure );
		$got    = extrachill_ai_adventure_get_ability_execute( array( 'post_id' => $result['post_id'] ) );

		$this->assertSame( 1, $got['adventure_count'] );
		$this->assertSame( $this->adventure, $got['adventure'] );
	}

	public function test_create_appends_and_update_replaces_by_index(): void {
		$post_id = self::factory()->post->create( array( 'post_content' => "<!-- wp:paragraph -->\n<p>Intro</p>\n<!-- /wp:paragraph -->" ) );

		$first = extrachill_ai_adventure_create_ability_execute( array_merge( $this->adventure, array( 'post_id' => $post_id ) ) );
		$this->assertFalse( $first['created'] );
		$this->assertSame( 0, $first['block_index'] );

		$second_shape          = $this->adventure;
		$second_shape['title'] = 'Second Set';
		$second                = extrachill_ai_adventure_create_ability_execute( array_merge( $second_shape, array( 'post_id' => $post_id ) ) );
		$this->assertSame( 1, $second['block_index'] );

		$updated                                   = $this->adventure;
		$updated['title']                          = 'Encore';
		$updated['paths'][1]['steps'][1]['prompt'] = 'The sun is up. Drive.';
		$result                                    = extrachill_ai_adventure_update_ability_execute( array_merge( $updated, array( 'post_id' => $post_id, 'index' => 1 ) ) );
		$this->assertIsArray( $result );

		$this->assertSame( $this->adventure, extrachill_ai_adventure_get_ability_execute( array( 'post_id' => $post_id ) )['adventure'] );
		$this->assertSame( $updated, extrachill_ai_adventure_get_ability_execute( array( 'post_id' => $post_id, 'index' => 1 ) )['adventure'] );
		$this->assertStringStartsWith( "<!-- wp:paragraph -->\n<p>Intro</p>", get_post( $post_id )->post_content );
	}

	public function test_validate_rejects_unknown_destinations(): void {
		$adventure = $this->adventure;
		$adventure['paths'][0]['steps'][0]['triggers'][0]['destination'] = 'nowhere';

		$this->assertSame( array( 'unknown_destination' ), $this->error_codes( $adventure ) );
	}

	public function test_validate_rejects_duplicate_step_ids(): void {
		$adventure = $this->adventure;
		$adventure['paths'][1]['steps'][1]['id'] = 'bar-arrival';
		$adventure['paths'][1]['steps'][0]['triggers'][0]['destination'] = 'bar-arrival';

		$this->assertSame( array( 'duplicate_step_id' ), $this->error_codes( $adventure ) );
	}

	public function test_validate_rejects_oversize_fields(): void {
		$adventure = $this->adventure;
		$adventure['title'] = str_repeat( 'x', 201 );
		$adventure['paths'][0]['steps'][0]['prompt'] = str_repeat( 'y', 3001 );
		$adventure['paths'][0]['steps'][0]['triggers'][0]['action'] = str_repeat( 'z', 301 );

		$this->assertSame( array( 'oversize_field', 'oversize_field', 'oversize_field' ), $this->error_codes( $adventure ) );
	}

	public function test_create_and_update_refuse_invalid_trees(): void {
		$adventure = $this->adventure;
		$adventure['paths'][0]['steps'][0]['triggers'][0]['destination'] = 'nowhere';
		$before = wp_count_posts()->draft ?? 0;

		$created = extrachill_ai_adventure_create_ability_execute( $adventure );
		$this->assertWPError( $created );
		$this->assertSame( 'invalid_adventure', $created->get_error_code() );
		$this->assertSame( $before, wp_count_posts()->draft ?? 0 );

		$valid   = extrachill_ai_adventure_create_ability_execute( $this->adventure );
		$content = get_post( $valid['post_id'] )->post_content;
		$this->assertWPError( extrachill_ai_adventure_update_ability_execute( array_merge( $adventure, array( 'post_id' => $valid['post_id'] ) ) ) );
		$this->assertSame( $content, get_post( $valid['post_id'] )->post_content );
	}

	public function test_abilities_are_registered_with_edit_permissions(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API is not available.' );
		}

		foreach ( array( 'create', 'get', 'update', 'validate' ) as $verb ) {
			$this->assertNotNull( wp_get_ability( 'extrachill/ai-adventure-' . $verb ), $verb );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertWPError( extrachill_ai_adventure_authoring_write_permission( array() ) );
		$this->assertWPError( extrachill_ai_adventure_authoring_post_permission( array( 'post_id' => self::factory()->post->create() ) ) );
	}
}
