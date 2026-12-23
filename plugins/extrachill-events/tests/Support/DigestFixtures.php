<?php
/**
 * Weekly digest fixtures for managed WordPress tests.
 *
 * @package ExtraChillEvents\Tests\Support
 */

namespace ExtraChillEvents\Tests\Support;

use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\PluginSettings;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DateTimeInterface;

/** Adds real subscriptions, receipts, shows and mail that runs through Data Machine's queue worker. */
trait DigestFixtures {

	use EventsSiteFixtures {
		set_up as private enter_events_site;
		tear_down as private leave_events_site;
	}

	/** @var array<int,array> Messages that reached wp_mail(). */
	private array $sent_mail = array();

	/** Install the subscription, notification and attendance tables outside the per-test transaction. */
	public static function wpSetUpBeforeClass(): void {
		extrachill_users_install_entity_subscriptions_table();
		extrachill_users_install_notifications_table();
		extrachill_users_install_concert_tracking_table();
	}

	/** Analytics events recorded for the plugin this sandbox does not run. */
	private \ArrayObject $analytics;

	/** Enter the Events site with a real bot account and mail captured at the delivery edge. */
	public function set_up(): void {
		$this->enter_events_site();
		$this->analytics = $this->record_ability( 'extrachill/track-analytics-event' );
		$bot_id          = self::factory()->user->create();
		add_filter( 'extrachill_network_bot_user_id', static fn(): int => $bot_id );
		add_filter(
			'pre_wp_mail',
			function ( $sent, array $atts ): bool {
				unset( $sent );
				$this->sent_mail[] = $atts;
				return true;
			},
			10,
			2
		);
	}

	/** Leave the Events site without this test's Data Machine settings. */
	public function tear_down(): void {
		wp_unregister_ability( 'extrachill/track-analytics-event' );
		$this->leave_events_site();
		PluginSettings::clearCache();
	}

	/** Pending email actions, oldest first. */
	private function queued_mail_ids(): array {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => 'datamachine_send_email_worker',
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		);
		$ids = array_map( 'intval', $ids );
		sort( $ids );
		return $ids;
	}

	/** Run every queued email through Data Machine's worker and return what reached wp_mail(). */
	private function deliver_queued_mail(): array {
		$ids = $this->queued_mail_ids();
		// Production runs these actions inside Action Scheduler's queue, which Data Machine trusts.
		add_filter( 'datamachine_trusted_runtime_context', '__return_true' );
		foreach ( $ids as $id ) {
			\ActionScheduler::runner()->process_action( $id );
		}
		remove_filter( 'datamachine_trusted_runtime_context', '__return_true' );
		return $this->sent_mail;
	}

	/** Make the mail queue answer with a fixed result, running an optional side effect first. */
	private function answer_mail_queue( $result, ?callable $before = null ): void {
		add_filter(
			'wp_pre_execute_ability',
			static function ( $pre, $name ) use ( $result, $before ) {
				if ( 'datamachine/send-email-queued' !== $name ) {
					return $pre;
				}
				if ( $before ) {
					$before();
				}
				return $result;
			},
			20,
			2
		);
	}

	/** Let the mail queue run for real again. */
	private function restore_mail_queue(): void {
		remove_all_filters( 'wp_pre_execute_ability', 20 );
	}

	/** Create a venue with its canonical timezone. */
	private function create_venue( string $name, string $timezone = 'America/Chicago' ): int {
		$venue_id = $this->create_term( 'venue', $name );
		update_term_meta( $venue_id, '_venue_timezone', $timezone );
		return $venue_id;
	}

	/**
	 * Publish a show whose Event Details block carries its schedule, the way authors save one.
	 *
	 * @param string            $title Event title.
	 * @param array             $terms Term IDs keyed by taxonomy.
	 * @param DateTimeInterface $start Venue-local start.
	 * @param array             $attrs Event Details attributes that override the schedule.
	 */
	private function create_show( string $title, array $terms, DateTimeInterface $start, array $attrs = array() ): int {
		$attrs = array_filter(
			array_merge(
				array(
					'startDate' => $start->format( 'Y-m-d' ),
					'startTime' => $start->format( 'H:i:s' ),
				),
				$attrs
			),
			static fn( $value ): bool => null !== $value
		);
		return $this->create_event(
			array(
				'post_title'   => $title,
				'post_content' => serialize_block(
					array(
						'blockName'    => 'data-machine-events/event-details',
						'attrs'        => $attrs,
						'innerBlocks'  => array(),
						'innerHTML'    => '',
						'innerContent' => array(),
					)
				),
			),
			'',
			$terms
		);
	}

	/** Subscribe a user to one city's or venue's digest. */
	private function subscribe( int $user_id, string $slug, string $scope = 'location' ): void {
		$definition = extrachill_events_digest_scope( $scope );
		$this->assertNotWPError( extrachill_users_subscribe_to_entity( $user_id, $definition['entity'], $definition['taxonomy'], $slug ) );
	}

	/** Whether a user still consents to one city's or venue's digest. */
	private function is_subscribed( int $user_id, string $slug, string $scope = 'location' ): bool {
		$definition = extrachill_events_digest_scope( $scope );
		return extrachill_users_entity_subscription_status( $user_id, $definition['entity'], $definition['taxonomy'], $slug )['subscribed'];
	}

	/** Run a system task against a stored job and return the job as Data Machine left it. */
	private function run_task( SystemTask $task, array $params ): array {
		$jobs   = new Jobs();
		$job_id = $jobs->create_job( array( 'source' => 'system' ) );
		$this->assertIsInt( $job_id );
		$task->executeTask( $job_id, $params );
		return $jobs->get_job( $job_id );
	}

	/** Turn a Data Machine feature setting on or off. */
	private function set_feature( string $key, bool $enabled ): void {
		update_option( 'datamachine_settings', array( $key => $enabled ) );
		PluginSettings::clearCache();
	}
}
