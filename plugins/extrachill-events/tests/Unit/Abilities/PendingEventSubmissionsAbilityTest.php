<?php
/**
 * Tests for the pending event submissions queue and reviewer digest.
 *
 * @package ExtraChillEvents\Tests\Unit\Abilities
 */

use ExtraChillEvents\Abilities\PendingEventSubmissionsAbility;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** @covers \ExtraChillEvents\Abilities\PendingEventSubmissionsAbility */
final class PendingEventSubmissionsAbilityTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** Create a pending public submission. */
	private function submit( string $title, string $submitted, string $start = '', string $submitter = 'Fan' ): int {
		$event_id = $this->create_event(
			array(
				'post_title'  => $title,
				'post_status' => 'pending',
				'post_date'   => current_datetime()->modify( $submitted )->format( 'Y-m-d' ) . ' 00:00:00',
			),
			$start
		);
		if ( '' !== $submitter ) {
			update_post_meta( $event_id, '_datamachine_submitter_name', $submitter );
			update_post_meta( $event_id, '_datamachine_submitter_email', strtolower( $submitter ) . '@example.test' );
		}
		return $event_id;
	}

	/** Send the digest and return the emails WordPress was asked to deliver. */
	private function send_digest(): array {
		$emails  = array();
		$capture = static function ( $sent, array $atts ) use ( &$emails ) {
			$emails[] = $atts;
			return true;
		};
		add_filter( 'pre_wp_mail', $capture, 10, 2 );
		( new PendingEventSubmissionsAbility() )->sendDigest();
		remove_filter( 'pre_wp_mail', $capture, 10 );
		return $emails;
	}

	public function test_queue_selection_date_math_sort_and_flags(): void {
		$this->submit( 'Later', '-3 days', '+10 days', 'One' );
		$this->submit( 'Past', '-183 days', '-1 day', 'Two' );
		$this->submit( 'Soon', '-3 days', '+2 days', 'Three' );
		$this->submit( 'No submitter', 'today', '+1 day', '' );
		$published = $this->submit( 'Already published', '-3 days', '+1 day', 'Four' );
		wp_publish_post( $published );

		$rows = ( new PendingEventSubmissionsAbility() )->getPendingSubmissions();

		$this->assertSame( array( 'Past', 'Soon', 'Later' ), array_column( $rows, 'title' ) );
		$this->assertSame( array( 183, 3, 3 ), array_column( $rows, 'days_waiting' ) );
		$this->assertSame( array( -1, 2, 10 ), array_column( $rows, 'days_until_event' ) );
		$this->assertSame( array( true, true, false ), array_column( $rows, 'flagged' ) );
		$this->assertSame( 'two@example.test', $rows[0]['submitter_email'] );
	}

	public function test_empty_queue_does_not_send(): void {
		$this->assertSame( array(), $this->send_digest() );
	}

	public function test_digest_emails_the_reviewer_once(): void {
		update_option( 'admin_email', 'reviewer@example.test' );
		$event_id = $this->submit( 'Soon', '-3 days', '+2 days', 'Three' );

		$emails = $this->send_digest();

		$this->assertCount( 1, $emails );
		$this->assertSame( array( 'reviewer@example.test' ), (array) $emails[0]['to'] );
		$this->assertStringContainsString( '[URGENT] Soon — Three; waiting 3 days; event 2 days', $emails[0]['message'] );
		$this->assertStringContainsString( esc_url( admin_url( 'post.php?post=' . $event_id . '&action=edit' ) ), $emails[0]['message'], 'The digest runs without a user and must still link to the editor.' );
	}

	public function test_ability_requires_reviewer_capability(): void {
		$ability = wp_get_ability( 'extrachill/pending-event-submissions' );

		wp_set_current_user( $this->create_user( 'contributor' ) );
		$this->assertFalse( $ability->check_permissions() );

		wp_set_current_user( $this->create_user( 'editor' ) );
		$this->assertTrue( $ability->check_permissions() );
	}
}
