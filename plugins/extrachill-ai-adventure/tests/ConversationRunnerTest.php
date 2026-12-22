<?php
/**
 * Game Master conversation runner: SOUL loading and narrative mapping.
 *
 * @package ExtraChillAIAdventure
 */

declare(strict_types=1);

/** Covers the gameplay regressions from Extra-Chill/extrachill#2234. */
final class ConversationRunnerTest extends WP_UnitTestCase {
	/** SOUL.md loads on requests where the WP_Filesystem global was never initialized. */
	public function test_soul_loads_without_wp_filesystem(): void {
		$previous = $GLOBALS['wp_filesystem'] ?? null;
		unset( $GLOBALS['wp_filesystem'] );

		try {
			$soul = extrachill_ai_adventure_get_soul();
		} finally {
			if ( null !== $previous ) {
				$GLOBALS['wp_filesystem'] = $previous;
			}
		}

		$this->assertStringContainsString( '# Game Master', $soul );
		$this->assertStringStartsWith( $soul, extrachill_ai_adventure_build_system_prompt( array() ) );
	}

	/** The SOUL reader never touches WP_Filesystem. */
	public function test_soul_reader_does_not_use_wp_filesystem(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/agent/register-agent.php' );
		$this->assertStringNotContainsString( '$wp_filesystem', $source );
	}

	/** A progression transcript (tool call, tool result, assistant text) yields narrative and next step. */
	public function test_narrative_extracted_after_tool_call(): void {
		$result = array(
			'messages'               => array(
				array(
					'type'    => 'text',
					'role'    => 'user',
					'content' => 'I walk in.',
				),
				array(
					'type'    => 'tool_call',
					'role'    => 'assistant',
					'content' => '',
					'payload' => array(
						'tool_name'  => 'progress_story',
						'parameters' => array( 'trigger_id' => 'inside' ),
					),
				),
				array(
					'type'    => 'tool_result',
					'role'    => 'tool',
					'content' => 'Story progressed.',
				),
				array(
					'type'    => 'text',
					'role'    => 'assistant',
					'content' => 'The door creaks open and warm light spills out.',
				),
			),
			'tool_execution_results' => array(
				array(
					'tool_name' => 'progress_story',
					'result'    => array(
						'success' => true,
						'result'  => array(
							'progressed'   => true,
							'next_step_id' => 'inside',
						),
					),
				),
			),
		);

		$this->assertSame( 'The door creaks open and warm light spills out.', extrachill_ai_adventure_extract_narrative( $result ) );

		$mapped = extrachill_ai_adventure_map_conversation_result( $result, 'session-1' );
		$this->assertIsArray( $mapped );
		$this->assertSame( 'The door creaks open and warm light spills out.', $mapped['narrative'] );
		$this->assertSame( 'inside', $mapped['next_step_id'] );
		$this->assertSame( 'session-1', $mapped['session_id'] );
	}

	/** A tool-call-only transcript never maps to an empty 200 narrative. */
	public function test_empty_narrative_returns_error(): void {
		$result = array(
			'messages'               => array(
				array(
					'type'    => 'text',
					'role'    => 'user',
					'content' => 'I walk in.',
				),
				array(
					'type'    => 'tool_call',
					'role'    => 'assistant',
					'content' => '',
				),
				array(
					'type'    => 'text',
					'role'    => 'assistant',
					'content' => "  \n ",
				),
			),
			'tool_execution_results' => array(),
		);

		$this->assertSame( '', extrachill_ai_adventure_extract_narrative( $result ) );

		$mapped = extrachill_ai_adventure_map_conversation_result( $result, 'session-1' );
		$this->assertWPError( $mapped );
		$this->assertSame( 'empty_narrative', $mapped->get_error_code() );
		$this->assertSame( 502, $mapped->get_error_data()['status'] );
	}

	/** The runner lets the loop continue after progress_story so narrative follows the tool result. */
	public function test_runner_allows_follow_up_turn_after_tool_call(): void {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/runtime/conversation-runner.php' );
		$this->assertStringContainsString( "'max_turns'     => 2", $source );
	}
}
