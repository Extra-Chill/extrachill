<?php
/**
 * Tests for artist URL import submitter notification receipts.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\ArtistUrlImportAbilities;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Verify the feature's receipt and replay contracts against the real notification table. */
final class ArtistUrlImportNotificationTest extends WP_UnitTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	/** Moderator who acts on the submission. */
	private int $moderator;

	/** Member who submitted the source. */
	private int $submitter;

	/** @var array<int,array> Arguments of each datamachine_log warning about submitter notifications. */
	private array $warnings = array();

	/** Install the notification table outside the per-test transaction. */
	public static function wpSetUpBeforeClass(): void {
		extrachill_users_install_notifications_table();
	}

	public function set_up(): void {
		$this->enter_events_site();
		$this->moderator = $this->create_user( 'administrator' );
		$this->submitter = $this->create_user();
		wp_set_current_user( $this->moderator );
		$this->warnings = array();
		add_action(
			'datamachine_log',
			function ( ...$log ): void {
				if ( str_starts_with( (string) ( $log[1] ?? '' ), 'ArtistUrlImportAbilities:' ) ) {
					$this->warnings[] = $log;
				}
			},
			10,
			3
		);
	}

	/**
	 * Invoke the private delivery helper through reflection.
	 *
	 * @param array  $submission Submission fixture.
	 * @param string $type       Notification type.
	 * @param int    $item_id    Related object ID.
	 */
	private function notify_submitter( array $submission, string $type, int $item_id ): void {
		$reflection = new ReflectionClass( ArtistUrlImportAbilities::class );
		$instance   = $reflection->newInstanceWithoutConstructor();
		$reflection->getMethod( 'notifySubmitter' )->invoke( $instance, $submission, $type, 'Moderation result', 'https://events.example/artist/', $item_id );
	}

	/** Every notification the feature stored, for any recipient. */
	private function notifications(): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE producer = %s ORDER BY id', extrachill_users_notifications_table_name(), 'extrachill-events-artist-url-import' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads back stored state.
	}

	/** Existing receipts succeed and use the immutable submission row identity. */
	public function test_existing_receipt_uses_submission_id_and_type_as_replay_key(): void {
		$submission = array(
			'id'             => 456,
			'user_id'        => $this->submitter,
			'artist_term_id' => 999,
		);
		$this->notify_submitter( $submission, 'artist_import_approved', 999 );
		$first = $this->notifications();

		$this->assertCount( 1, $first );
		$this->assertSame( $this->submitter, (int) $first[0]['user_id'] );
		$this->assertSame( $this->moderator, (int) $first[0]['actor_id'] );
		$this->assertSame( 'artist_import_approved', $first[0]['type'] );
		$this->assertSame( 'extrachill-events-artist-url-import', $first[0]['producer'] );
		$this->assertSame( 'submission:456:artist_import_approved', $first[0]['idempotency_key'] );
		$this->assertSame( 999, (int) $first[0]['item_id'] );

		$this->notify_submitter( $submission, 'artist_import_approved', 999 );
		$this->assertSame( $first, $this->notifications(), 'A replay finds the existing notification.' );
		$this->assertSame( array(), $this->warnings );
	}

	/** Failed receipt status preserves warning logging. */
	public function test_failed_receipt_is_logged(): void {
		$this->fail_query( '/^\s*INSERT IGNORE INTO \S*' . preg_quote( extrachill_users_notifications_table_name(), '/' ) . '/' );
		$this->notify_submitter(
			array(
				'id'      => 457,
				'user_id' => $this->submitter,
			),
			'artist_import_rejected',
			457
		);

		$this->assertSame( array(), $this->notifications() );
		$this->assertCount( 1, $this->warnings );
		$log = $this->warnings[0];
		$this->assertSame( 'warning', $log[0] );
		$this->assertSame( 'ArtistUrlImportAbilities: submitter notification failed', $log[1] );
		$this->assertSame( 1, $log[2]['receipt']['failed'] );
		$this->assertSame( 'insert_failed', $log[2]['receipt']['recipients'][ $this->submitter ]['error'] );
	}
}
