<?php
/**
 * Booking mail through the real Data Machine queue and Action Scheduler.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Fixtures write and inspect disposable rows directly.

use DataMachine\Abilities\Publish\SendEmailQueuedAbility;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingCommunicationService;
use ExtraChillEvents\Core\BookingCorrespondenceAutomationService;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueMembershipRepository;

/** Records what is handed to Data Machine, delivers it on demand, and fails the queue. */
trait BookingCorrespondenceFixtures {
	/** @var array[] Every input handed to Data Machine's queued-email ability. */
	private array $queued = array();
	/** @var array[] Every message that reached wp_mail(). */
	private array $sent_mail = array();
	/** Decides per message whether Action Scheduler refuses it. */
	private ?Closure $refuse = null;
	/** Whether the mail server accepts messages. */
	private bool $mail_accepted = true;

	/** Name the venue, give it an owner beside the operator, and watch the mail path. */
	private function set_up_correspondence( string $venue_name ): void {
		global $wpdb;
		$this->assertTrue( function_exists( 'as_schedule_single_action' ), 'Data Machine loads Action Scheduler.' );
		foreach ( array( BookingCommunicationService::REMINDER_HOOK, BookingCommunicationService::SUPPRESSION_HOOK, BookingCorrespondenceAutomationService::RECONCILE_HOOK, SendEmailQueuedAbility::WORKER_HOOK ) as $hook ) {
			$wpdb->delete( $wpdb->prefix . 'actionscheduler_actions', array( 'hook' => $hook ) );
		}
		// Data Machine Events refuses venue updates inside WordPress's per-test transaction.
		$wpdb->update( $wpdb->terms, array( 'name' => $venue_name ), array( 'term_id' => $this->venue_id ) );
		clean_term_cache( $this->venue_id, 'venue' );
		$this->set_email( $this->actor_id, 'operator@example.com' );
		add_action(
			'wp_before_execute_ability',
			function ( string $name, $input ): void {
				if ( 'datamachine/send-email-queued' === $name ) {
					$this->queued[] = $input;
				}
			},
			10,
			2
		);
		add_filter(
			'pre_as_enqueue_async_action',
			fn( $pre, string $hook ) => SendEmailQueuedAbility::WORKER_HOOK === $hook && $this->refuse && ( $this->refuse )( end( $this->queued ) ) ? 0 : $pre,
			10,
			2
		);
		add_filter(
			'pre_wp_mail',
			function ( $pre, array $mail ): bool {
				$this->sent_mail[] = $mail;
				return $this->mail_accepted;
			},
			10,
			2
		);
	}

	/** Add a user to a venue; an address may repeat one that WordPress would call taken. */
	private function member( string $email, string $status = TeamAuthorization::STATUS_ACTIVE, ?int $venue_id = null, bool $is_owner = false ): int {
		$user_id = $this->team_user( $email );
		$this->assertNotWPError(
			( new VenueMembershipRepository() )->create(
				array(
					'venue_term_id'      => $venue_id ?? $this->venue_id,
					'user_id'            => $user_id,
					'is_owner'           => $is_owner,
					'status'             => $status,
					'created_by_user_id' => $this->actor_id,
				)
			)
		);
		return $user_id;
	}

	/** A platform team user who belongs to no venue. */
	private function team_user( string $email ): int {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $user_id )->add_cap( TeamAuthorization::ACCESS_CAPABILITY );
		$this->set_email( $user_id, $email );
		return $user_id;
	}

	/** Store an address directly, since committed users from earlier tests may still hold it. */
	private function set_email( int $user_id, string $email ): void {
		global $wpdb;
		$wpdb->update( $wpdb->users, array( 'user_email' => $email ), array( 'ID' => $user_id ) );
		clean_user_cache( $user_id );
	}

	/** Have Action Scheduler refuse the queued messages the test picks. */
	private function refuse_queue( ?callable $which = null ): void {
		$this->refuse = Closure::fromCallable( $which ?? '__return_true' );
	}

	/** Let Action Scheduler accept every message again. */
	private function accept_queue(): void {
		$this->refuse = null;
	}

	/** Lose the outcome right after Data Machine accepted the message. */
	private function crash_after_queueing(): void {
		add_action( 'wp_after_execute_ability', array( $this, 'throw_after_queueing' ) );
	}

	/** Stop losing outcomes. */
	private function stop_crashing(): void {
		remove_action( 'wp_after_execute_ability', array( $this, 'throw_after_queueing' ) );
	}

	/** The crash itself. */
	public function throw_after_queueing( string $name ): void {
		if ( 'datamachine/send-email-queued' === $name ) {
			throw new RuntimeException( 'Crash after an unknowable queue boundary.' );
		}
	}

	/** Run one queued email the way Action Scheduler's queue runner does. */
	private function deliver( int $action_id ): array {
		$before = count( $this->sent_mail );
		remove_all_actions( 'action_scheduler_run_queue' );
		add_action( 'action_scheduler_run_queue', static fn() => ActionScheduler::runner()->process_action( $action_id ) );
		do_action( 'action_scheduler_run_queue' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's own hook.
		$this->assertCount( $before + 1, $this->sent_mail );
		return end( $this->sent_mail );
	}

	/** Every scheduled action for one hook as rows of [ id, args, status ], oldest first. */
	private function scheduled_actions( string $hook ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT action_id, args, status, scheduled_date_gmt FROM %i WHERE hook = %s ORDER BY action_id', $wpdb->prefix . 'actionscheduler_actions', $hook ), ARRAY_A );
		return array_map(
			static fn( array $row ): array => array(
				'id'     => (int) $row['action_id'],
				'args'   => json_decode( $row['args'], true ),
				'status' => $row['status'],
				'time'   => strtotime( $row['scheduled_date_gmt'] . ' UTC' ),
			),
			$rows
		);
	}

	/** Stored activity rows, optionally of one kind, oldest first. */
	private function activity_rows( ?string $kind = null ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', BookingSchema::activity_table() ), ARRAY_A );
		return array_values( array_filter( $rows, static fn( array $row ): bool => null === $kind || $kind === $row['kind'] ) );
	}

	/** The stored delivery state of one message. */
	private function communication_row( int $intent_id ): array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE intent_id = %d', BookingSchema::communication_state_table(), $intent_id ), ARRAY_A );
	}

	/** Make MySQL reject storing one kind of activity. */
	private function fail_activity( string $kind ): void {
		$this->fail_query( '/^INSERT INTO `' . BookingSchema::activity_table() . "` .*'" . $kind . "'/s" );
	}

	/** The stored request behind one operator message key. */
	private function intent( int $booking_id, string $key = 'message-1' ): array {
		return ( new BookingActivityRepository() )->find_by_idempotency( $booking_id, 'booking-message-request:' . $key );
	}
}
