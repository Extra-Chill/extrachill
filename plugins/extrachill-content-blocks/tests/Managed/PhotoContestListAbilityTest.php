<?php
/**
 * Photo Contest list ability tests.
 *
 * Exercises extrachill/photo-contest-list through the Abilities API surface
 * (wp_get_ability()->execute()). The ability stays public (anonymous contest
 * pages list entries through it), but the optional include_hidden input is
 * honoured only for callers who pass the moderation permission check —
 * everyone else silently gets the public list with the hidden flag stripped.
 *
 * @package ExtraChillContentBlocks
 */

require_once dirname( __DIR__ ) . '/support/PhotoContestTestCase.php';

/**
 * List ability: include_hidden moderator gating.
 */
class PhotoContestListAbilityTest extends PhotoContestTestCase {

	/**
	 * Execute the list ability through the Abilities API.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error Execution result.
	 */
	private function executeList( array $input ) {
		return wp_get_ability( 'extrachill/photo-contest-list' )->execute(
			array_merge(
				array(
					'post_id'    => 0,
					'contest_id' => self::CONTEST_ID,
				),
				$input
			)
		);
	}

	public function test_include_hidden_is_honoured_for_moderators() {
		$post_id = $this->createContestPost();
		$visible = $this->createEntry( $post_id, 'a@example.com' );
		$hidden  = $this->createEntry( $post_id, 'b@example.com' );
		extrachill_content_blocks_photo_contest_set_entry_hidden( $hidden, true );

		$this->signIn( 'editor' );

		$result = $this->executeList(
			array(
				'post_id'        => $post_id,
				'include_hidden' => true,
			)
		);

		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( array( $visible, $hidden ), array_column( $result['entries'], 'id' ) );

		// Moderators get the hidden flag so the UI can dim/label hidden cards.
		$by_id = array_column( $result['entries'], null, 'id' );
		$this->assertFalse( $by_id[ $visible ]['hidden'] );
		$this->assertTrue( $by_id[ $hidden ]['hidden'] );
	}

	public function test_include_hidden_is_ignored_for_anonymous_callers() {
		$post_id = $this->createContestPost();
		$visible = $this->createEntry( $post_id, 'a@example.com' );
		$hidden  = $this->createEntry( $post_id, 'b@example.com' );
		extrachill_content_blocks_photo_contest_set_entry_hidden( $hidden, true );

		// Nobody is signed in.
		$result = $this->executeList(
			array(
				'post_id'        => $post_id,
				'include_hidden' => true,
			)
		);

		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( array( $visible ), array_column( $result['entries'], 'id' ) );
		$this->assertArrayNotHasKey( 'hidden', $result['entries'][0], 'Public payload keeps the hidden flag internal.' );
	}

	public function test_include_hidden_is_ignored_for_logged_in_non_moderators() {
		$post_id = $this->createContestPost();
		$visible = $this->createEntry( $post_id, 'a@example.com' );
		$hidden  = $this->createEntry( $post_id, 'b@example.com' );
		extrachill_content_blocks_photo_contest_set_entry_hidden( $hidden, true );

		$this->signIn( 'contributor' );

		$result = $this->executeList(
			array(
				'post_id'        => $post_id,
				'include_hidden' => true,
			)
		);

		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( array( $visible ), array_column( $result['entries'], 'id' ) );
	}

	public function test_moderators_without_include_hidden_get_the_public_list() {
		$post_id = $this->createContestPost();
		$visible = $this->createEntry( $post_id, 'a@example.com' );
		$hidden  = $this->createEntry( $post_id, 'b@example.com' );
		extrachill_content_blocks_photo_contest_set_entry_hidden( $hidden, true );

		$this->signIn( 'editor' );

		$result = $this->executeList( array( 'post_id' => $post_id ) );

		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( array( $visible ), array_column( $result['entries'], 'id' ) );
		$this->assertArrayNotHasKey( 'hidden', $result['entries'][0] );
	}
}
