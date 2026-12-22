<?php
/**
 * Content report ability: permissions, validation, dedupe, rate limit, notification, moderation queue.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Files real reports against real bbPress content. */
class ContentReportsTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
	}
	use MemberFixtures;

	private const ABILITY = 'extrachill/community-report-content';

	/** @var int Reporting member. */
	private int $reporter;

	/** @var int Author of the reported content. */
	private int $author;

	/** @var int bbPress moderator. */
	private int $moderator;

	/** @var int Public forum. */
	private int $forum;

	/** @var int Reported topic. */
	private int $topic;

	/** @var int Reported reply. */
	private int $reply;

	/** Create the members and the discussion under review. */
	public function set_up(): void {
		$this->set_up_community_site();
		$this->reporter  = $this->member( 'Reporter' );
		$this->author    = $this->member( 'Author' );
		$this->moderator = $this->moderator( 'Moderator' );
		$this->forum     = $this->create_forum();
		$this->topic     = $this->create_topic( $this->forum, array( 'post_author' => $this->author, 'post_title' => 'Best venues' ) );
		$this->reply     = $this->create_reply( $this->topic, array( 'post_author' => $this->author ) );
		update_option( 'admin_email', 'admin@example.com' );
		$this->use_rate_limit_store();
		$this->capture_mail();
		wp_set_current_user( $this->reporter );
	}

	/** The input contract is exact and REST exposed. */
	public function test_ability_contract(): void {
		$ability = wp_get_ability( self::ABILITY );
		$schema  = $ability->get_input_schema();
		$this->assertTrue( $ability->get_meta()['show_in_rest'] );
		$this->assertSame( array( 'spam', 'harassment', 'hate', 'sexual', 'other' ), $schema['properties']['reason']['enum'] );
		$this->assertSame( 1000, $schema['properties']['note']['maxLength'] );
		$this->assertFalse( $schema['additionalProperties'] );
	}

	/** Anonymous visitors cannot report. */
	public function test_anonymous_visitors_cannot_report(): void {
		wp_set_current_user( 0 );
		$this->assertErrorCode( 'ability_invalid_permissions', $this->report( array( 'post_id' => $this->topic ) ) );
	}

	/** Invalid targets, reasons and notes are refused without notifying anyone. */
	public function test_invalid_reports_are_refused(): void {
		// Members may read private forums, and authors their own, so a moderator owns this hidden one.
		$hidden  = $this->create_forum(
			'Staff Forum',
			array(
				'post_author' => $this->moderator,
				'post_status' => bbp_get_hidden_status_id(),
			)
		);
		$secret  = $this->create_topic( $hidden, array( 'post_author' => $this->author ) );
		$draft   = $this->create_topic( $this->forum, array( 'post_author' => $this->author, 'post_status' => 'draft' ) );
		$own     = $this->create_topic( $this->forum, array( 'post_author' => $this->reporter ) );
		$replied = $this->create_reply( $this->topic, array( 'post_author' => $this->reporter ) );

		$this->assertErrorCode( 'invalid_report_target', $this->report( array() ) );
		$this->assertErrorCode(
			'invalid_report_target',
			$this->report(
				array(
					'post_id' => $this->topic,
					'user_id' => $this->author,
				)
			)
		);
		$this->assertErrorCode( 'content_not_found', $this->report( array( 'post_id' => $this->forum ) ), 'Forums are not reportable.' );
		$this->assertErrorCode( 'content_not_found', $this->report( array( 'post_id' => $secret ) ), 'Unreadable forums do not leak their topics.' );
		$this->assertErrorCode( 'content_not_found', $this->report( array( 'post_id' => $draft ) ), 'Unpublished content is not reportable.' );
		$this->assertErrorCode( 'user_not_found', $this->report( array( 'user_id' => 999999 ) ) );
		$this->assertErrorCode( 'cannot_report_self', $this->report( array( 'user_id' => $this->reporter ) ) );
		$this->assertErrorCode( 'cannot_report_self', $this->report( array( 'post_id' => $own ) ) );
		$this->assertErrorCode( 'cannot_report_self', $this->report( array( 'post_id' => $replied ) ) );

		// The schema stops these at the ability; the callback also refuses them for direct callers.
		$bad_reason = array(
			'post_id' => $this->topic,
			'reason'  => 'meh',
		);
		$long_note  = array(
			'post_id' => $this->topic,
			'reason'  => 'other',
			'note'    => str_repeat( 'x', 1001 ),
		);
		$this->assertErrorCode( 'ability_invalid_input', $this->report( $bad_reason ) );
		$this->assertErrorCode( 'ability_invalid_input', $this->report( $long_note ) );
		$this->assertErrorCode( 'invalid_reason', extrachill_community_ability_report_content( $bad_reason ) );
		$this->assertErrorCode( 'note_too_long', extrachill_community_ability_report_content( $long_note ) );

		$this->assertSame( array(), $this->mail );
		$this->assertSame( array(), $this->notifications( 'content_report' ) );
	}

	/** A valid report is stored, announced once and deduplicated while open. */
	public function test_report_is_stored_announced_and_deduplicated(): void {
		$report = $this->report(
			array(
				'post_id' => $this->reply,
				'reason'  => 'harassment',
				'note'    => '<b>rude</b>',
			)
		);
		$this->assertIsArray( $report );
		$this->assertFalse( $report['deduplicated'] );
		$this->assertSame( 'open', $report['status'] );

		$id     = $report['report_id'];
		$stored = get_post( $id );
		$this->assertSame( EXTRACHILL_COMMUNITY_REPORT_POST_TYPE, $stored->post_type );
		$this->assertSame( EXTRACHILL_COMMUNITY_REPORT_OPEN, $stored->post_status );
		$this->assertSame( $this->reporter, (int) $stored->post_author );
		$this->assertSame( 'rude', $stored->post_content );
		$this->assertSame( 'reply', get_post_meta( $id, '_ec_report_target_type', true ) );
		$this->assertSame( $this->reply, (int) get_post_meta( $id, '_ec_report_target_id', true ) );
		$this->assertSame( $this->author, (int) get_post_meta( $id, '_ec_report_target_author', true ) );

		$rows = $this->notifications( 'content_report' );
		$this->assertContains( $this->moderator, $this->notified( 'content_report' ) );
		$this->assertNotContains( $this->reporter, $this->notified( 'content_report' ) );
		foreach ( $rows as $row ) {
			$this->assertSame( 'report:' . $id, $row['idempotency_key'] );
			$this->assertSame( $this->reporter, (int) $row['actor_id'] );
		}
		$this->assertCount( 1, $this->mail );
		$this->assertSame( array( 'admin@example.com' ), $this->mail[0]['to'] );
		$this->assertStringContainsString( 'Best venues', $this->mail[0]['message'] );

		$again = $this->report( array( 'post_id' => $this->reply ) );
		$this->assertSame( $id, $again['report_id'] );
		$this->assertTrue( $again['deduplicated'] );
		$this->assertCount( 1, $this->mail );
		$this->assertCount( count( $rows ), $this->notifications( 'content_report' ) );
		$this->assertSame( 1, extrachill_rate_limit_count( 'community_report:' . $this->reporter, HOUR_IN_SECONDS ) );

		$profile = $this->report( array( 'user_id' => $this->author ) );
		$this->assertFalse( $profile['deduplicated'] );
		$this->assertSame( 'user', get_post_meta( $profile['report_id'], '_ec_report_target_type', true ) );
	}

	/** A moderator who files a report is not notified about it. */
	public function test_reporting_moderator_is_not_notified(): void {
		$second = $this->moderator( 'Second Moderator' );
		wp_set_current_user( $this->moderator );
		$this->assertIsArray( $this->report( array( 'post_id' => $this->topic ) ) );
		$this->assertContains( $second, $this->notified( 'content_report' ) );
		$this->assertNotContains( $this->moderator, $this->notified( 'content_report' ) );
	}

	/** Moderators work the queue, and closing a report allows a new one. */
	public function test_moderation_queue(): void {
		$id = $this->report( array( 'post_id' => $this->reply ) )['report_id'];

		set_current_screen( 'edit-' . EXTRACHILL_COMMUNITY_REPORT_POST_TYPE );
		extrachill_community_init(); // Loads the queue, which the plugin adds only to wp-admin requests.

		$this->assertSame( array(), extrachill_community_report_row_actions( array( 'edit' => 'x' ), get_post( $id ) ) );
		wp_set_current_user( $this->moderator );
		$this->assertSame( array( 'ec_resolve', 'ec_dismiss' ), array_keys( extrachill_community_report_row_actions( array( 'edit' => 'x' ), get_post( $id ) ) ) );
		$this->assertSame( 'ec_target', extrachill_community_report_admin_primary_column( 'title', 'edit-ec_report' ) );
		$this->assertSame( array( 'cb', 'ec_target', 'ec_reason', 'ec_rep', 'ec_status', 'date' ), array_keys( extrachill_community_report_admin_columns() ) );

		$this->assertFalse( extrachill_community_set_report_status( $id, 'publish', $this->moderator ) );
		$this->assertTrue( extrachill_community_set_report_status( $id, EXTRACHILL_COMMUNITY_REPORT_RESOLVED, $this->moderator ) );
		$this->assertSame( EXTRACHILL_COMMUNITY_REPORT_RESOLVED, get_post_status( $id ) );
		$this->assertSame( $this->moderator, (int) get_post_meta( $id, '_ec_report_resolved_by', true ) );
		$this->assertSame( array( 'ec_reopen' ), array_keys( extrachill_community_report_row_actions( array(), get_post( $id ) ) ) );

		wp_set_current_user( $this->reporter );
		$next = $this->report( array( 'post_id' => $this->reply ) );
		$this->assertFalse( $next['deduplicated'] );
		$this->assertNotSame( $id, $next['report_id'] );
	}

	/** Ten reports an hour are admitted; the store failing closes admission. */
	public function test_hourly_rate_limit(): void {
		$first = 0;
		for ( $i = 0; $i < 10; $i++ ) {
			$topic  = $this->create_topic( $this->forum, array( 'post_author' => $this->author ) );
			$first  = $first ? $first : $topic;
			$result = $this->report( array( 'post_id' => $topic ) );
			$this->assertIsArray( $result );
			$this->assertFalse( $result['deduplicated'] );
		}

		$limited = $this->report( array( 'post_id' => $this->topic ) );
		$this->assertErrorCode( 'rate_limited', $limited );
		$this->assertSame( 429, $limited->get_error_data()['status'] );
		$this->assertTrue( $this->report( array( 'post_id' => $first ) )['deduplicated'], 'Dedupe still answers while limited.' );

		extrachill_rate_limit_reset( 'community_report:' . $this->reporter, HOUR_IN_SECONDS );
		$this->rate_store_down = true;
		$before                = (int) wp_count_posts( EXTRACHILL_COMMUNITY_REPORT_POST_TYPE )->{EXTRACHILL_COMMUNITY_REPORT_OPEN};
		$down                  = $this->report( array( 'post_id' => $this->topic ) );
		$this->assertErrorCode( 'rate_limiter_unavailable', $down );
		$this->assertSame( 503, $down->get_error_data()['status'] );
		$this->assertSame( $before, (int) wp_count_posts( EXTRACHILL_COMMUNITY_REPORT_POST_TYPE )->{EXTRACHILL_COMMUNITY_REPORT_OPEN} );

		$this->rate_store_down = false;
		$this->assertIsArray( $this->report( array( 'post_id' => $this->topic ) ) );
	}

	/**
	 * File a report through the ability as the current user.
	 *
	 * @param array $input Ability input; the reason defaults to spam.
	 * @return mixed
	 */
	private function report( array $input ) {
		return wp_get_ability( self::ABILITY )->execute( $input + array( 'reason' => 'spam' ) );
	}

	/**
	 * Assert a WP_Error code.
	 *
	 * @param string $code    Expected code.
	 * @param mixed  $result  Result.
	 * @param string $message Failure message.
	 */
	private function assertErrorCode( string $code, $result, string $message = '' ): void {
		$this->assertWPError( $result, $message );
		$this->assertSame( $code, $result->get_error_code(), $message );
	}
}
