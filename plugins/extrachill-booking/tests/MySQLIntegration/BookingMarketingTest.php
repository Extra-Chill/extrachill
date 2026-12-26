<?php
/**
 * Booking marketing through the real approval store, Data Machine jobs, Socials and Newsletter.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Tests damage and inspect disposable rows directly.

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingEventFixtures.php';

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Default_Pending_Action_Resolver;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\Approvals\WP_Agent_Table_Pending_Action_Store;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\AuthAbilities;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\PluginSettings;
use DataMachineSocials\Operations\DelegatedCrossPostAction;
use DataMachineSocials\Tracking\SocialShareTracker;
use ExtraChillEvents\Core\BookingActivityRepository;
use ExtraChillEvents\Core\BookingMarketingService;
use ExtraChillEvents\Core\BookingRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\VenueBookingConfig;
use ExtraChillEvents\Core\VenueMembershipRepository;

/**
 * Real bookings, events, attachments, approvals and delegated jobs; only outgoing HTTP is answered here.
 *
 * @group host-sibling-plugins-gap
 */
final class BookingMarketingTest extends BookingStateTestCase {
	use BookingEventFixtures;

	private const KIND            = 'extrachill_run_booking_marketing';
	private const CAPTION         = 'Approved event caption';
	private const BOOKING_READ    = '/^SELECT \* FROM \S*bookings WHERE id = /';

	private int $image;
	/** @var array[] Data Machine log entries. */
	private array $logged = array();
	/** @var array[] Outgoing requests. */
	private array $requests = array();
	/** @var array Answers by URL fragment. */
	private array $answers = array();
	/** @var string[] */
	private array $files = array();

	/** Agents API creates its table on the first write, which fails once a test turns new tables into temporary ones. */
	public static function wpSetUpBeforeClass(): void {
		if ( class_exists( WP_Agent_Table_Pending_Action_Store::class ) ) {
			( new WP_Agent_Table_Pending_Action_Store() )->maybe_install_schema();
		}
	}

	public function set_up(): void {
		parent::set_up();
		$this->set_up_events();
		BookingMarketingService::register();
		add_filter( 'wp_agent_pending_action_store', static fn() => new WP_Agent_Table_Pending_Action_Store() );
		add_filter( 'extrachill_newsletter_delegated_campaign_owner_user_id', static fn(): int => 1 );
		$agents = new Agents();
		$this->assertGreaterThan( 0, $agents->create_if_missing( 'newsletter-campaign-owner', 'Newsletter Campaign Owner', 1 ) );
		$this->assertGreaterThan( 0, $agents->create_if_missing( 'booking-marketing-socials', 'Socials Owner', 1 ) );
		PluginSettings::update( array( 'system_agent_slug' => 'booking-marketing-socials' ) );
		add_action(
			'datamachine_log',
			function ( ...$entry ): void {
				$this->logged[] = $entry;
			},
			10,
			3
		);
		add_filter(
			'pre_http_request',
			function ( $response, array $request, string $url ) {
				unset( $response );
				$this->requests[] = array( $url, $request );
				foreach ( $this->answers as $fragment => $body ) {
					if ( str_contains( $url, $fragment ) ) {
						return array(
							'headers'  => array(),
							'body'     => (string) wp_json_encode( $body ),
							'response' => array(
								'code'    => 200,
								'message' => 'OK',
							),
							'cookies'  => array(),
							'filename' => null,
						);
					}
				}
				return new WP_Error( 'http_request_failed', 'No answer.' );
			},
			10,
			3
		);
		$this->image = $this->asset( 'show.jpg', 'image/jpeg' );
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		delete_option( 'datamachine_settings' );
		PluginSettings::clearCache();
		$this->restore_abilities();
		parent::tear_down();
	}

	private function asset( string $name, string $mime ): int {
		$upload = wp_upload_bits( wp_generate_uuid4() . '-' . $name, null, 'approved-asset-' . $name );
		$this->assertFalse( $upload['error'] );
		$this->files[] = $upload['file'];
		return self::factory()->attachment->create_object(
			$upload['file'],
			0,
			array(
				'post_mime_type' => $mime,
				'guid'           => $upload['url'],
			)
		);
	}

	private function social( string $key = 'social', string $approval = 'direct', array $changes = array(), int $delay = 0 ): array {
		return array(
			'key'           => $key,
			'action'        => BookingMarketingService::SOCIAL_ACTION,
			'approval'      => $approval,
			'delay_seconds' => $delay,
			'social'        => array_merge(
				array(
					'channels'   => array( 'instagram', 'twitter' ),
					'caption'    => self::CAPTION,
					'media_kind' => 'image',
					'asset_refs' => array( $this->image ),
				),
				$changes
			),
		);
	}

	private function newsletter( string $approval = 'required' ): array {
		return array(
			'key'           => 'newsletter',
			'action'        => BookingMarketingService::NEWSLETTER_ACTION,
			'approval'      => $approval,
			'delay_seconds' => 0,
			'newsletter'    => array( 'policy' => 'canonical-post-draft' ),
		);
	}

	/** A complete config document with marketing changes. */
	private function document( array $triggers, array $enabled = array( 'social' ) ): array {
		return array_merge(
			( new VenueBookingConfig() )->get( $this->venue_id ),
			array(
				'marketing_channels' => $enabled,
				'marketing_triggers' => array_map(
					static fn( string $key, array $channels ): array => array(
						'key'      => $key,
						'event'    => 'event_converted',
						'channels' => $channels,
					),
					array_keys( $triggers ),
					$triggers
				),
			)
		);
	}

	private function use_channels( array ...$channels ): void {
		$document = ( new VenueBookingConfig() )->normalize( $this->document( array( 'announcement' => $channels ), array_column( $channels, 'key' ) ) );
		$this->assertIsArray( $document, is_wp_error( $document ) ? $document->get_error_code() : '' );
		update_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, $document );
	}

	/** Convert a booking, then configure its marketing, so conversion itself starts none. */
	private function marketed( array ...$channels ): array {
		$booking = $this->converted_booking();
		$this->use_channels( ...$channels );
		return $booking;
	}

	private function service(): BookingMarketingService {
		return new BookingMarketingService();
	}

	private function trigger( array $booking, string $key, ?int $actor_id = null ) {
		$actor_id = $actor_id ?? $this->actor_id;
		wp_set_current_user( $actor_id );
		$result = $this->service()->trigger( $booking['id'], $actor_id );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		return $result['channels'][ $key ];
	}

	private function submitted( array $booking, string $key ): array {
		$result = $this->trigger( $booking, $key );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() . ' ' . wp_json_encode( $this->logged ) : '' );
		$this->assertSame( 'submitted', $result['status'] );
		return $result;
	}

	private function manage( string $verb, array $booking, string $operation_ref ) {
		wp_set_current_user( $this->actor_id );
		return $this->service()->manage( $verb, $booking['id'], $operation_ref, $this->actor_id );
	}

	private function store(): WP_Agent_Table_Pending_Action_Store {
		return new WP_Agent_Table_Pending_Action_Store();
	}

	private function approval( array $pending ): WP_Agent_Pending_Action {
		$approval = $this->store()->get( $pending['approval_id'], true );
		$this->assertInstanceOf( WP_Agent_Pending_Action::class, $approval );
		return $approval;
	}

	private function decide( array $pending, string $decision = 'accepted' ) {
		return ( new WP_Agent_Default_Pending_Action_Resolver( $this->store() ) )->resolve_pending_action(
			$pending['approval_id'],
			WP_Agent_Approval_Decision::from_string( $decision ),
			WP_Agent_Resolution_Actor::from_principal( WP_Agent_Execution_Principal::user_session( $this->actor_id, WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID ) )
		);
	}

	/** Every booking's delegated jobs. */
	private function jobs( array $booking ): array {
		global $wpdb;
		$jobs = array();
		foreach ( $this->booking_activity( $booking['id'], 'marketing_operation_frozen' ) as $frozen ) {
			$data = $frozen['payload']['data'];
			$job  = ( new Jobs() )->get_job_by_idempotency_key( 'delegated:' . hash( 'sha256', "delegated-idempotency\0{$data['action']}\0{$data['operation_id']}" ) );
			if ( is_array( $job ) ) {
				$jobs[] = $job;
			}
		}
		$this->assertSame( '', $wpdb->last_error );
		return $jobs;
	}

	private function job( string $operation_ref ): array {
		$job = ( new Jobs() )->get_job_by_operation_ref_hash( hash( 'sha256', $operation_ref ) );
		$this->assertIsArray( $job );
		return $job;
	}

	private function operation( array $job ): array {
		return $job['operation_envelope']['delegated_operation'];
	}

	/** Let Action Scheduler run the queued job, and the steps it queues, with nobody logged in. */
	private function run_worker( string $operation_ref ): void {
		$token = $this->job( $operation_ref )['operation_claim_token'];
		remove_all_actions( 'action_scheduler_run_queue' );
		add_action(
			'action_scheduler_run_queue',
			static function () use ( $token ): void {
				$query = array(
					'hook'   => 'datamachine_execute_step',
					'search' => $token,
					'status' => ActionScheduler_Store::STATUS_PENDING,
				);
				for ( $step = 0; $step < 5; $step++ ) {
					foreach ( as_get_scheduled_actions( $query, 'ids' ) as $action_id ) {
						ActionScheduler::runner()->process_action( $action_id, 'Tests' );
					}
				}
			}
		);
		wp_set_current_user( 0 );
		do_action( 'action_scheduler_run_queue' );
		$this->assertSame( 0, get_current_user_id() );
		wp_set_current_user( $this->actor_id );
	}

	/** End a social job with the result references Socials records for each platform. */
	private function finish_social( array $booking, string $operation_ref, array $shares, array $errors ): void {
		$refs = array();
		foreach ( $shares as $platform => $share ) {
			$this->assertTrue( SocialShareTracker::record( $booking['event_id'], $platform, $share[0], $share[1], array( 'operation_ref' => $operation_ref ) ) );
			$refs[] = array( 'social_share_ref', $platform, $share[0] );
		}
		foreach ( $errors as $platform => $code ) {
			$refs[] = array( 'social_share_error', $platform, $code );
		}
		$jobs   = new Jobs();
		$job_id = (int) $this->job( $operation_ref )['job_id'];
		$this->assertTrue( $jobs->complete_job( $job_id, 'failed - delegated_cross_post_partial' ) );
		$envelope                              = $jobs->get_job( $job_id )['operation_envelope'];
		$envelope['run_result']['packet_refs'] = array_map(
			static fn( array $ref ): array => array(
				'type'           => $ref[0],
				'source_type'    => 'datamachine_socials_cross_post',
				'source_id'      => $ref[1],
				'source_item_id' => $ref[2],
			),
			$refs
		);
		$this->assertTrue( $jobs->store_operation_envelope( $job_id, $envelope ) );
	}

	/** The context an owner sends when it re-checks an operation. */
	private function owner_context( string $operation_ref, string $phase, array $changes = array() ): array {
		$operation = $this->operation( $this->job( $operation_ref ) );
		return array_merge(
			array(
				'phase'         => $phase,
				'action'        => $operation['action'],
				'operation_ref' => $operation_ref,
				'actor'         => array( 'user_id' => $this->actor_id ),
				'input'         => $operation['input'],
			),
			$changes
		);
	}

	private function authorize_social( array $context ) {
		return BookingMarketingService::authorize_social_operation( false, $context );
	}

	private function change_event( array $booking, array $columns ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, $columns, array( 'ID' => $booking['event_id'] ) );
		clean_post_cache( $booking['event_id'] );
	}

	/** Refuse to queue Data Machine work. */
	private function refuse_queue(): Closure {
		$refuse = static fn(): int => 0;
		add_filter( 'pre_as_schedule_single_action', $refuse );
		return $refuse;
	}

	private function second_member(): int {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		get_user_by( 'id', $user_id )->add_cap( TeamAuthorization::ACCESS_CAPABILITY );
		$this->assertIsArray(
			( new VenueMembershipRepository() )->create(
				array(
					'venue_term_id'      => $this->venue_id,
					'user_id'            => $user_id,
					'is_owner'           => false,
					'status'             => TeamAuthorization::STATUS_ACTIVE,
					'created_by_user_id' => $this->actor_id,
				)
			)
		);
		return $user_id;
	}

	private function log_text( array $booking ): string {
		return (string) wp_json_encode( ( new BookingActivityRepository() )->list_for_booking( $booking['id'] ) );
	}

	public function test_submit_uses_exact_public_ability_and_owner_input_with_delay(): void {
		$this->around_ability( 'datamachine/submit-delegated-operation' );
		$booking = $this->marketed( $this->social( 'social', 'direct', array(), 3600 ) );
		$result  = $this->submitted( $booking, 'social' );

		$calls = $this->ability_calls['datamachine/submit-delegated-operation'];
		$this->assertCount( 1, $calls );
		$this->assertSame( array( 'action', 'operation_id', 'input', 'timestamp' ), array_keys( $calls[0] ) );
		$this->assertSame( BookingMarketingService::SOCIAL_ACTION, $calls[0]['action'] );
		$this->assertSame( $booking['event_id'], $calls[0]['input']['post_id'] );
		$this->assertSame( get_permalink( $booking['event_id'] ), $calls[0]['input']['source_url'] );
		$this->assertSame( hash( 'sha256', self::CAPTION ), $calls[0]['input']['content_hash'] );
		$this->assertSame(
			array(
				array(
					'attachment_id' => $this->image,
					'role'          => 'image',
				),
			),
			$calls[0]['input']['asset_refs']
		);
		$converted = strtotime( $this->booking_activity( $booking['id'], 'event_converted' )[0]['occurred_at'] . ' UTC' );
		$this->assertSame( $converted + 3600, $calls[0]['timestamp'] );
		$job     = $this->job( $result['operation_ref'] );
		$actions = as_get_scheduled_actions(
			array(
				'hook'   => 'datamachine_execute_step',
				'search' => $job['operation_claim_token'],
			)
		);
		$this->assertCount( 1, $actions );
		$this->assertSame( $converted + 3600, reset( $actions )->get_schedule()->get_date()->getTimestamp() );
	}

	public function test_effect_authorization_uses_frozen_binding_before_submit_receipt_lands(): void {
		$booking = $this->marketed( $this->social() );
		$this->reject_activity( 'marketing_operation_submitted' );
		$this->assertErrorCode( 'booking_marketing_receipt_persist_failed', $this->trigger( $booking, 'social' ) );
		$this->clear_interceptors();

		$ref = $this->operation( $this->jobs( $booking )[0] )['operation_ref'];
		$this->assertNull( ( new BookingActivityRepository() )->find_by_external_id( $booking['id'], 'marketing_operation_submitted', $ref ) );
		wp_set_current_user( 0 );
		$this->assertTrue( $this->authorize_social( $this->owner_context( $ref, 'effect' ) ) );
	}

	public function test_newsletter_execute_authorization_uses_frozen_binding_before_submit_receipt_lands(): void {
		$booking = $this->marketed( $this->newsletter( 'direct' ) );
		$this->reject_activity( 'marketing_operation_submitted' );
		$this->assertErrorCode( 'booking_marketing_receipt_persist_failed', $this->trigger( $booking, 'newsletter' ) );
		$this->clear_interceptors();

		$operation = $this->operation( $this->jobs( $booking )[0] );
		$this->assertNull( ( new BookingActivityRepository() )->find_by_external_id( $booking['id'], 'marketing_operation_submitted', $operation['operation_ref'] ) );
		wp_set_current_user( 0 );
		$this->assertTrue( extrachill_newsletter_authorize_delegated_campaign_effect( $operation['operation_ref'], $operation['input'] ) );
	}

	public function test_identical_pre_receipt_channels_bind_distinct_trusted_operation_refs(): void {
		$booking = $this->marketed( $this->social( 'first' ), $this->social( 'second' ) );
		$this->reject_activity( 'marketing_operation_submitted' );
		$this->trigger( $booking, 'first' );
		$this->clear_interceptors();

		$operations = array_map( array( $this, 'operation' ), $this->jobs( $booking ) );
		$this->assertCount( 2, $operations );
		$this->assertSame( $operations[0]['input'], $operations[1]['input'] );
		$this->assertNotSame( $operations[0]['operation_id'], $operations[1]['operation_id'] );
		$this->assertNotSame( $operations[0]['operation_ref'], $operations[1]['operation_ref'] );
		foreach ( $operations as $operation ) {
			$this->assertNull( ( new BookingActivityRepository() )->find_by_external_id( $booking['id'], 'marketing_operation_submitted', $operation['operation_ref'] ) );
			$this->assertTrue( $this->authorize_social( $this->owner_context( $operation['operation_ref'], 'submit', array( 'operation_id' => $operation['operation_id'] ) ) ) );
			$this->assertTrue( $this->authorize_social( $this->owner_context( $operation['operation_ref'], 'effect' ) ) );
		}

		$substituted = $this->owner_context( $operations[0]['operation_ref'], 'submit', array( 'operation_id' => $operations[1]['operation_id'] ) );
		$this->assertErrorCode( 'booking_marketing_owner_forbidden', $this->authorize_social( $substituted ) );
		$unknown = $this->owner_context( $operations[0]['operation_ref'], 'effect', array( 'operation_ref' => 'dop_' . hash( 'sha256', 'unknown-operation' ) ) );
		$this->assertErrorCode( 'booking_marketing_binding_missing', $this->authorize_social( $unknown ) );
	}

	public function test_generated_inputs_compose_with_concrete_owner_normalizers(): void {
		$this->around_ability( 'datamachine/submit-delegated-operation' );
		$booking = $this->marketed( $this->social() );
		$this->submitted( $booking, 'social' );
		$social = $this->ability_calls['datamachine/submit-delegated-operation'][0]['input'];
		$first  = DelegatedCrossPostAction::normalize_input( $social, array( 'actor' => array( 'user_id' => $this->actor_id ) ) );
		$second = DelegatedCrossPostAction::normalize_input( $social, array( 'actor' => array( 'user_id' => $this->actor_id + 1 ) ) );
		$this->assertIsArray( $first );
		$this->assertSame( $first, $second );
		$this->assertSame(
			array(
				array(
					'source_id' => get_current_blog_id() . ':' . $this->image,
					'role'      => 'image',
				),
			),
			$first['asset_refs']
		);
		$prepared = array();
		foreach ( array( $this->actor_id, $this->actor_id + 1 ) as $user_id ) {
			$prepared[] = DelegatedCrossPostAction::prepare(
				$first,
				array(
					'operation_ref' => 'dop_' . str_repeat( 'a', 64 ),
					'actor'         => array( 'user_id' => $user_id ),
				)
			);
		}
		$this->assertSame( $prepared[0], $prepared[1] );
		$this->assertSame( (int) ( new Agents() )->get_by_slug( 'booking-marketing-socials' )['agent_id'], $prepared[0]['agent_id'] );
		$this->assertStringNotContainsString( 'delegated_actor', wp_json_encode( $prepared[0] ) );

		$this->use_channels( $this->newsletter( 'direct' ) );
		$this->submitted( $booking, 'newsletter' );
		$newsletter = $this->ability_calls['datamachine/submit-delegated-operation'][1]['input'];
		$this->assertSame( $newsletter, extrachill_newsletter_normalize_delegated_campaign_input( $newsletter ) );
	}

	/** @dataProvider media_kinds */
	public function test_social_asset_roles_match_concrete_media_contract( string $media_kind, array $assets, array $channels ): void {
		$ids      = array();
		$expected = array();
		foreach ( $assets as $asset ) {
			$id         = $this->asset( $asset[0], $asset[1] );
			$ids[]      = $id;
			$expected[] = array(
				'source_id' => get_current_blog_id() . ':' . $id,
				'role'      => $asset[2],
			);
		}
		$booking = $this->marketed(
			$this->social(
				$media_kind,
				'direct',
				array(
					'media_kind' => $media_kind,
					'asset_refs' => $ids,
					'channels'   => $channels,
				)
			)
		);
		$result = $this->submitted( $booking, $media_kind );
		$this->assertSame( $expected, $this->operation( $this->job( $result['operation_ref'] ) )['input']['asset_refs'] );
	}

	public static function media_kinds(): array {
		$both = array( 'instagram', 'twitter' );
		return array(
			'image'    => array( 'image', array( array( 'one.jpg', 'image/jpeg', 'image' ) ), $both ),
			'carousel' => array( 'carousel', array( array( 'one.jpg', 'image/jpeg', 'image' ), array( 'two.png', 'image/png', 'image' ) ), $both ),
			'reel'     => array( 'reel', array( array( 'reel.mp4', 'video/mp4', 'video' ), array( 'cover.jpg', 'image/jpeg', 'cover' ) ), array( 'instagram' ) ),
			'story'    => array( 'story', array( array( 'story.mp4', 'video/mp4', 'video' ) ), array( 'instagram' ) ),
		);
	}

	public function test_required_approval_binds_hashes_and_rejects_stale_policy_content_event_and_booking(): void {
		$booking = $this->marketed( $this->newsletter() );
		$pending = $this->trigger( $booking, 'newsletter' );
		$this->assertSame( 'pending', $pending['status'] );
		$this->assertSame( array(), $this->jobs( $booking ) );
		$approval = $this->approval( $pending );
		$input    = $approval->get_apply_input();
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $input['binding_hash'] );
		foreach ( array( 'policy_hash', 'content_hash', 'assets_hash' ) as $hash ) {
			$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $approval->get_preview()[ $hash ] );
		}

		$event = get_post( $booking['event_id'], ARRAY_A );
		foreach ( array( 'post_modified_gmt' => '2030-01-02 00:00:00', 'post_content' => 'Changed after approval.' ) as $column => $value ) {
			$this->change_event( $booking, array( $column => $value ) );
			$this->assertErrorCode( 'booking_marketing_binding_stale', $this->service()->apply( $input, $this->actor_id ), $column );
			$this->change_event( $booking, array( $column => $event[ $column ] ) );
		}
		$revision = get_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, true )['revision'];
		$this->configure( array( 'revision' => $revision + 1 ) );
		$this->assertErrorCode( 'booking_marketing_binding_stale', $this->service()->apply( $input, $this->actor_id ) );
		$this->configure( array( 'revision' => $revision ) );
		$this->set_booking( $booking['id'], array( 'version' => $booking['version'] + 1 ) );
		$this->assertErrorCode( 'booking_marketing_binding_stale', $this->service()->apply( $input, $this->actor_id ) );
		$this->assertSame( array(), $this->jobs( $booking ) );
	}

	public function test_approved_newsletter_submission_contains_only_owner_contract_fields(): void {
		$booking = $this->marketed( $this->newsletter() );
		$pending = $this->trigger( $booking, 'newsletter' );
		$result  = $this->decide( $pending );

		$this->assertNotWPError( $result );
		$this->assertSame( 'accepted', $this->approval( $pending )->get_status() );
		$jobs = $this->jobs( $booking );
		$this->assertCount( 1, $jobs );
		$this->assertSame( BookingMarketingService::NEWSLETTER_ACTION, $this->operation( $jobs[0] )['action'] );
		$this->assertSame(
			array(
				'source' => array(
					'site_id' => get_current_blog_id(),
					'post_id' => $booking['event_id'],
				),
				'policy' => 'canonical-post-draft',
			),
			$this->operation( $jobs[0] )['input']
		);
	}

	/** Approve while something is broken, then recover the same operation without a second approval. */
	private function assert_approval_recovers( array $channel, callable $break, callable $repair, int $jobs_before_recovery ): void {
		$booking = $this->marketed( $channel );
		$pending = $this->trigger( $booking, $channel['key'] );
		$input   = $this->approval( $pending )->get_apply_input();
		$break();
		$first = $this->service()->apply( $input, $this->actor_id );
		$repair();
		$this->assertIsArray( $first, is_wp_error( $first ) ? $first->get_error_code() : '' );
		$this->assertSame( 'recovery-pending', $first['status'] );
		$this->assertTrue( $first['retryable'] );
		$this->assertArrayNotHasKey( 'operation_ref', $first );
		$this->assertCount( $jobs_before_recovery, $this->jobs( $booking ) );
		$this->assertSame( array(), $this->booking_activity( $booking['id'], 'marketing_operation_submitted' ) );
		$this->assertSame( array(), $this->booking_activity( $booking['id'], 'marketing_operation_approval_failed' ) );

		$this->assertNotWPError( $this->decide( $pending ) );
		$recovered = $this->submitted( $booking, $channel['key'] );
		$replayed  = $this->submitted( $booking, $channel['key'] );
		$this->assertSame( $recovered['operation_ref'], $replayed['operation_ref'] );
		$this->assertCount( 1, $this->jobs( $booking ) );
		$this->assertCount( 1, $this->booking_activity( $booking['id'], 'marketing_operation_approval_pending' ) );
		$this->assertIsArray( ( new BookingActivityRepository() )->find_by_external_id( $booking['id'], 'marketing_operation_submitted', $recovered['operation_ref'] ) );
	}

	public function test_retryable_approved_apply_recovers_one_created_operation_without_a_duplicate_approval(): void {
		$refuse = null;
		$this->assert_approval_recovers(
			$this->newsletter(),
			function () use ( &$refuse ): void {
				$refuse = $this->refuse_queue();
			},
			function () use ( &$refuse ): void {
				remove_filter( 'pre_as_schedule_single_action', $refuse );
			},
			1
		);
	}

	public function test_approved_apply_recovers_after_context_lookup_failure(): void {
		$this->assert_approval_recovers( $this->newsletter(), fn() => $this->fail_query( self::BOOKING_READ, 1 ), fn() => $this->clear_interceptors(), 0 );
	}

	public function test_approved_apply_recovers_after_operation_lookup_failure(): void {
		$this->assert_approval_recovers( $this->newsletter(), fn() => $this->fail_query( "/^SELECT .*event-conversion:/s", 1 ), fn() => $this->clear_interceptors(), 0 );
	}

	public function test_approved_apply_recovers_after_frozen_binding_write_failure(): void {
		$this->assert_approval_recovers( $this->social( 'social', 'required' ), fn() => $this->reject_activity( 'marketing_operation_frozen' ), fn() => $this->clear_interceptors(), 0 );
	}

	/** @dataProvider owner_channels */
	public function test_approved_apply_recovers_after_authorization_mapping_write_failure( string $owner ): void {
		$channel = 'social' === $owner ? $this->social( 'social', 'required' ) : $this->newsletter();
		$this->assert_approval_recovers( $channel, fn() => $this->reject_activity( 'marketing_operation_authorized' ), fn() => $this->clear_interceptors(), 0 );
	}

	public static function owner_channels(): array {
		return array(
			'Socials'    => array( 'social' ),
			'Newsletter' => array( 'newsletter' ),
		);
	}

	public function test_approved_apply_recovers_after_created_operation_receipt_persistence_failure(): void {
		$this->assert_approval_recovers( $this->social( 'social', 'required' ), fn() => $this->reject_activity( 'marketing_operation_submitted' ), fn() => $this->clear_interceptors(), 1 );
	}

	public function test_permanent_approved_apply_failure_blocks_restaging_and_resubmission(): void {
		$this->around_ability( 'datamachine/submit-delegated-operation' );
		$booking = $this->marketed( $this->newsletter() );
		$pending = $this->trigger( $booking, 'newsletter' );
		// The same operation already exists with another request.
		$operation_id = $this->approval( $pending )->get_preview()['operation_id'];
		$existing     = ( new Jobs() )->create_or_get_job(
			array(
				'pipeline_id'         => 'direct',
				'flow_id'             => 'direct',
				'source'              => 'delegated',
				'label'               => 'Existing operation',
				'user_id'             => 1,
				'idempotency_key'     => 'delegated:' . hash( 'sha256', "delegated-idempotency\0" . BookingMarketingService::NEWSLETTER_ACTION . "\0{$operation_id}" ),
				'request_fingerprint' => str_repeat( '0', 64 ),
			)
		);
		$this->assertNotEmpty( $existing['job_id'] );

		$failed = $this->service()->apply( $this->approval( $pending )->get_apply_input(), $this->actor_id );
		$this->assertErrorCode( 'delegated_operation_conflict', $failed );
		$this->assertFalse( $failed->get_error_data()['retryable'] );
		$again = $this->trigger( $booking, 'newsletter' );
		$this->assertErrorCode( 'delegated_operation_conflict', $again );
		$this->assertFalse( $again->get_error_data()['retryable'] );
		$this->assertCount( 1, $this->ability_calls['datamachine/submit-delegated-operation'] );
		$this->assertCount( 1, $this->jobs( $booking ) );
	}

	public function test_permanent_pre_effect_failures_remain_terminal(): void {
		global $wpdb;
		$booking = $this->marketed( $this->newsletter() );
		$input   = $this->approval( $this->trigger( $booking, 'newsletter' ) )->get_apply_input();

		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$denied = $this->service()->apply( $input, $this->actor_id );
		$this->assertErrorCode( 'venue_action_forbidden', $denied );
		$this->assertFalse( (bool) ( $denied->get_error_data()['retryable'] ?? false ) );
		$this->set_membership( TeamAuthorization::STATUS_ACTIVE );

		$marker = $this->booking_activity( $booking['id'], 'event_converted' )[0];
		$wpdb->update( BookingSchema::activity_table(), array( 'external_id' => '999999' ), array( 'id' => $marker['id'] ) );
		$invalid = $this->service()->apply( $input, $this->actor_id );
		$this->assertErrorCode( 'booking_event_conversion_state_invalid', $invalid );
		$this->assertFalse( (bool) ( $invalid->get_error_data()['retryable'] ?? false ) );
		$this->assertSame( array(), $this->jobs( $booking ) );
	}

	public function test_duplicate_submission_is_cross_user_stable_and_changed_request_conflicts(): void {
		$booking = $this->marketed( $this->social() );
		$first   = $this->submitted( $booking, 'social' );
		$second  = $this->trigger( $booking, 'social', $this->second_member() );
		$this->assertIsArray( $second );
		$this->assertSame( $first['operation_ref'], $second['operation_ref'] );
		$this->assertCount( 1, $this->jobs( $booking ) );

		$this->use_channels( $this->social( 'social', 'direct', array( 'caption' => 'Changed after first submission' ) ) );
		$this->assertErrorCode( 'booking_marketing_operation_conflict', $this->trigger( $booking, 'social' ) );
		$this->assertSame( self::CAPTION, $this->operation( $this->job( $first['operation_ref'] ) )['input']['caption'] );
	}

	public function test_partial_social_failure_and_owner_refs_are_preserved_without_diagnostics(): void {
		$booking = $this->marketed( $this->social() );
		$ref     = $this->submitted( $booking, 'social' )['operation_ref'];
		$this->finish_social( $booking, $ref, array( 'instagram' => array( 'ig-123', 'https://www.instagram.com/p/private-url/' ) ), array( 'twitter' => 'undelivered' ) );
		add_filter(
			'datamachine_delegated_operation_actions',
			static function ( array $actions ): array {
				$project = $actions[ BookingMarketingService::SOCIAL_ACTION ]['project'];

				$actions[ BookingMarketingService::SOCIAL_ACTION ]['project'] = static function ( ...$arguments ) use ( $project ): array {
					$projection                                 = $project( ...$arguments );
					$projection['credentials']                  = 'token=secret';
					$projection['share_refs'][0]['url']         = 'https://www.instagram.com/p/private-url/';
					$projection['error_codes'][0]['diagnostic'] = 'token=secret';
					return $projection;
				};
				return $actions;
			},
			PHP_INT_MAX
		);

		$result = $this->trigger( $booking, 'social' );
		$this->assertSame( 'failed', $result['status'] );
		$this->assertFalse( $result['retryable'] );
		$this->assertSame(
			array(
				'classification' => 'partial',
				'effect_count'   => 1,
				'share_refs'     => array(
					array(
						'channel'          => 'instagram',
						'platform_post_id' => 'ig-123',
					),
				),
				'error_codes'    => array(
					array(
						'channel' => 'twitter',
						'code'    => 'undelivered',
					),
				),
			),
			$result['projection']
		);
		$this->assertStringNotContainsString( 'secret', $this->log_text( $booking ) );
		$this->assertStringNotContainsString( 'private-url', $this->log_text( $booking ) );
	}

	public function test_explicit_data_machine_failure_is_the_only_retryable_evidence(): void {
		$booking = $this->marketed( $this->social() );
		add_filter(
			'pre_as_schedule_single_action',
			static function (): int {
				throw new RuntimeException( 'private scheduler state' );
			}
		);
		$result = $this->trigger( $booking, 'social' );
		$this->assertErrorCode( 'action_schedule_exception', $result );
		$this->assertTrue( $result->get_error_data()['retryable'] );
		$failure = $this->booking_activity( $booking['id'], 'marketing_operation_failed' )[0]['payload']['data'];
		$this->assertSame( 'action_schedule_exception', $failure['error_code'] );
		$this->assertTrue( $failure['retryable'] );
		$this->assertStringNotContainsString( 'private scheduler state', $this->log_text( $booking ) );
	}

	public function test_indeterminate_and_unsupported_failures_do_not_guess_retry_availability(): void {
		$booking = $this->marketed( $this->newsletter( 'direct' ) );
		$ref     = $this->submitted( $booking, 'newsletter' )['operation_ref'];
		// Newsletter never answers, so nobody knows whether the campaign exists.
		$this->run_worker( $ref );
		$this->assertSame( 'newsletter_campaign_reconciliation_required', extrachill_newsletter_get_delegated_campaign_outcome( $ref )['error_code'] );
		$result = $this->trigger( $booking, 'newsletter' );
		$this->assertSame( 'failed', $result['status'] );
		$this->assertFalse( $result['retryable'] );
		$this->assertSame( 'failed', $result['projection']['classification'] );
		$this->assertSame( 'newsletter_campaign_failed', $result['projection']['error_code'] );

		$unsafe = $this->manage( 'retry', $booking, $ref );
		$this->assertErrorCode( 'newsletter_campaign_retry_unsafe', $unsafe );
		$this->assertFalse( $unsafe->get_error_data()['retryable'] );

		add_filter(
			'datamachine_delegated_operation_actions',
			static function ( array $actions ): array {
				unset( $actions[ BookingMarketingService::NEWSLETTER_ACTION ]['retry'] );
				return $actions;
			},
			PHP_INT_MAX
		);
		$unsupported = $this->manage( 'retry', $booking, $ref );
		$this->assertErrorCode( 'delegated_operation_retry_unsupported', $unsupported );
		$this->assertFalse( $unsupported->get_error_data()['retryable'] );
	}

	public function test_no_op_and_zero_result_remain_truthful(): void {
		$booking = $this->marketed( $this->newsletter( 'direct' ) );
		$ref     = $this->submitted( $booking, 'newsletter' )['operation_ref'];
		$this->answers['newsletter/internal/delegated-campaign'] = extrachill_newsletter_delegated_campaign_result( 'no-op', null, null, 'newsletter_campaign_empty_source' );
		$this->run_worker( $ref );

		$result = $this->trigger( $booking, 'newsletter' );
		$this->assertSame( 'no-op', $result['status'] );
		$this->assertSame( 0, $result['projection']['effect_count'] );
		$this->assertSame( 'no-op', $result['projection']['classification'] );
	}

	public function test_failed_operation_is_exposed_and_owner_approved_retry_reuses_reference(): void {
		$booking = $this->marketed( $this->social() );
		$ref     = $this->submitted( $booking, 'social' )['operation_ref'];
		$this->finish_social( $booking, $ref, array(), array( 'instagram' => 'undelivered', 'twitter' => 'undelivered' ) );
		$failed = $this->trigger( $booking, 'social' );
		$this->assertSame( 'failed', $failed['status'] );
		$this->assertSame( 'failure', $failed['projection']['classification'] );

		$retry = $this->manage( 'retry', $booking, $ref );
		$this->assertIsArray( $retry, is_wp_error( $retry ) ? $retry->get_error_code() : '' );
		$this->assertSame( 'submitted', $retry['status'] );
		$this->assertSame( $ref, $retry['operation_ref'] );
		$this->assertCount( 1, $this->jobs( $booking ) );
		$this->assertSame( 'pending', $this->job( $ref )['status'] );
	}

	public function test_retry_rejection_preserves_failed_operation_truth(): void {
		$booking = $this->marketed( $this->social() );
		$ref     = $this->submitted( $booking, 'social' )['operation_ref'];
		$this->finish_social( $booking, $ref, array(), array( 'instagram' => 'undelivered', 'twitter' => 'delivery_unknown' ) );

		$rejected = $this->manage( 'retry', $booking, $ref );
		$current  = $this->manage( 'get', $booking, $ref );
		$this->assertErrorCode( 'social_cross_post_retry_unsafe', $rejected );
		$this->assertFalse( $rejected->get_error_data()['retryable'] );
		$this->assertSame( 'failed', $current['status'] );
		$this->assertFalse( $current['retryable'] );
		$this->assertContains( 'delivery_unknown', array_column( $current['projection']['error_codes'], 'code' ) );
		$this->assertContains( 'marketing_operation_retry_rejected', $this->activity_kinds( $booking['id'] ) );
		$this->assertNotContains( 'marketing_operation_failed', $this->activity_kinds( $booking['id'] ) );
	}

	public function test_cancellation_succeeds_only_before_execution(): void {
		$booking = $this->marketed( $this->social() );
		$ref     = $this->submitted( $booking, 'social' )['operation_ref'];
		$this->assertSame( 'cancelled', $this->manage( 'cancel', $booking, $ref )['status'] );
		$this->assertStringStartsWith( 'cancelled', $this->job( $ref )['status'] );

		$this->use_channels( $this->social( 'started' ) );
		$started = $this->submitted( $booking, 'started' )['operation_ref'];
		$this->assertTrue( ( new Jobs() )->start_job( (int) $this->job( $started )['job_id'] ) );
		$denied = $this->manage( 'cancel', $booking, $started );
		$this->assertErrorCode( 'delegated_operation_not_cancellable', $denied );
		$this->assertSame( 'executing', $this->manage( 'get', $booking, $started )['status'] );
	}

	public function test_delayed_operation_can_be_cancelled_after_booking_and_event_become_stale(): void {
		$booking   = $this->marketed( $this->social( 'social', 'direct', array(), 3600 ) );
		$ref       = $this->submitted( $booking, 'social' )['operation_ref'];
		$operation = $this->operation( $this->job( $ref ) );
		$this->set_booking( $booking['id'], array( 'status' => 'cancelled' ) );
		$this->change_event( $booking, array( 'post_status' => 'draft' ) );

		$this->assertTrue( $this->authorize_social( $this->owner_context( $ref, 'cancel', array( 'operation_id' => $operation['operation_id'] ) ) ) );
		$mismatched = $this->owner_context( $ref, 'cancel', array( 'operation_id' => 'booking-marketing:' . str_repeat( '0', 64 ) ) );
		$this->assertErrorCode( 'booking_marketing_owner_forbidden', $this->authorize_social( $mismatched ) );
		$this->assertSame( 'cancelled', $this->manage( 'cancel', $booking, $ref )['status'] );
	}

	public function test_owner_action_rechecks_exact_actor_resource_and_frozen_binding(): void {
		$booking = $this->marketed( $this->social() );
		$ref     = $this->submitted( $booking, 'social' )['operation_ref'];
		$input   = $this->operation( $this->job( $ref ) )['input'];
		$this->assertSame( $booking['id'], ( new BookingRepository() )->get_by_event( $booking['event_id'] )['id'] );
		$actor = array( 'user_id' => $this->actor_id );
		$live  = DelegatedCrossPostAction::validate_effect( $input, $actor, $ref );
		$this->assertIsArray( $live );
		$this->assertArrayHasKey( 'images', $live );

		$context = $this->owner_context( $ref, 'effect', array( 'input' => $live ) );
		$this->assertTrue( $this->authorize_social( $context ) );
		$stranger = array( 'user_id' => self::factory()->user->create() );
		$this->assertErrorCode( 'booking_marketing_owner_forbidden', $this->authorize_social( array_merge( $context, array( 'actor' => $stranger ) ) ) );
		$this->assertErrorCode( 'effect_authorization_failed', DelegatedCrossPostAction::validate_effect( $input, $stranger, $ref ) );

		foreach ( array( '999999:' . $this->image, get_current_blog_id() . ':' . ( $this->image + 1 ) ) as $source_id ) {
			$other                               = $context;
			$other['input']['asset_refs'][0]['source_id'] = $source_id;
			$this->assertErrorCode( 'booking_marketing_binding_stale', $this->authorize_social( $other ), $source_id );
		}
		$this->change_event( $booking, array( 'post_title' => 'Changed event' ) );
		$this->assertErrorCode( 'booking_marketing_binding_stale', $this->authorize_social( $context ) );
	}

	public function test_owner_action_rejects_same_attachment_id_after_asset_replacement(): void {
		$booking = $this->marketed( $this->social() );
		$ref     = $this->submitted( $booking, 'social' )['operation_ref'];
		$context = $this->owner_context( $ref, 'effect' );
		$upload  = wp_upload_bits( wp_generate_uuid4() . '-replaced.jpg', null, 'approved-asset-show.jpg' );
		$this->files[] = $upload['file'];
		update_attached_file( $this->image, $upload['file'] );
		$this->assertErrorCode( 'booking_marketing_binding_stale', $this->authorize_social( $context ) );
	}

	public function test_owner_action_rejects_same_attachment_url_after_file_bytes_change(): void {
		$booking = $this->marketed( $this->social() );
		$ref     = $this->submitted( $booking, 'social' )['operation_ref'];
		$context = $this->owner_context( $ref, 'effect' );
		file_put_contents( get_attached_file( $this->image ), 'replacement-bytes' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable upload.
		$this->assertErrorCode( 'booking_marketing_binding_stale', $this->authorize_social( $context ) );
	}

	/** The queued newsletter job runs with nobody logged in and keeps only the record IDs. */
	public function test_owner_newsletter_record_is_bounded_and_preserved(): void {
		$booking = $this->marketed( $this->newsletter( 'direct' ) );
		$ref     = $this->submitted( $booking, 'newsletter' )['operation_ref'];
		$this->answers['newsletter/internal/delegated-campaign'] = extrachill_newsletter_delegated_campaign_result( 'executed', 77, 'campaign-42' );
		$this->run_worker( $ref );
		$this->assertCount( 1, $this->requests );
		add_filter(
			'datamachine_delegated_operation_actions',
			static function ( array $actions ): array {
				$project = $actions[ BookingMarketingService::NEWSLETTER_ACTION ]['project'];

				$actions[ BookingMarketingService::NEWSLETTER_ACTION ]['project'] = static function ( ...$arguments ) use ( $project ): array {
					$projection                    = $project( ...$arguments );
					$projection['record']['state'] = 'provider-private';
					return $projection;
				};
				return $actions;
			},
			PHP_INT_MAX
		);

		$result = $this->trigger( $booking, 'newsletter' );
		$this->assertSame( 'executed', $result['status'] );
		$this->assertSame( 1, $result['projection']['effect_count'] );
		$this->assertSame(
			array(
				'newsletter_post_id' => 77,
				'campaign_id'        => 'campaign-42',
			),
			$result['projection']['record']
		);
		$this->assertStringNotContainsString( 'provider-private', $this->log_text( $booking ) );
	}

	/** The queued social job runs with nobody logged in and publishes the approved caption once. */
	public function test_queued_social_job_publishes_without_a_logged_in_user(): void {
		$booking = $this->marketed( $this->social( 'social', 'direct', array( 'channels' => array( 'facebook' ) ) ) );
		( new AuthAbilities() )->getProvider( 'facebook' )->save_account(
			array(
				'user_access_token' => 'user-token',
				'page_access_token' => 'page-token',
				'page_id'           => '12345',
			)
		);
		$this->answers['/12345/photos'] = array( 'id' => 'photo-1' );
		$this->answers['/12345/feed']   = array( 'id' => '12345_678' );
		$ref                            = $this->submitted( $booking, 'social' )['operation_ref'];
		$this->run_worker( $ref );

		$result = $this->manage( 'get', $booking, $ref );
		$this->assertSame( 'executed', $result['status'], wp_json_encode( array( $result, $this->logged ) ) );
		$this->assertSame( 'success', $result['projection']['classification'] );
		$this->assertSame( '12345_678', $result['projection']['share_refs'][0]['platform_post_id'] );
		$feed = array_values( array_filter( $this->requests, static fn( array $request ): bool => str_contains( $request[0], '/feed' ) ) );
		$this->assertCount( 1, $feed );
		$this->assertStringStartsWith( self::CAPTION, $feed[0][1]['body']['message'] );
		$this->assertCount( 1, SocialShareTracker::get_shares( $booking['event_id'], 'facebook' ) );
	}

	public function test_queued_social_job_publishes_nothing_after_the_actor_loses_the_venue(): void {
		$booking = $this->marketed( $this->social() );
		$ref     = $this->submitted( $booking, 'social' )['operation_ref'];
		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$this->run_worker( $ref );
		$this->set_membership( TeamAuthorization::STATUS_ACTIVE );

		$result = $this->manage( 'get', $booking, $ref );
		$this->assertSame( 'failed', $result['status'] );
		$this->assertContains( 'effect_authorization_failed', array_column( $result['projection']['error_codes'], 'code' ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), SocialShareTracker::get_shares( $booking['event_id'] ) );
	}

	public function test_ability_registration_exposes_recovery_lifecycle_without_generic_names(): void {
		$booking = $this->marketed( $this->social() );
		$trigger = wp_get_ability( 'extrachill/trigger-booking-marketing' );
		$this->assertSame( array( 'booking_id' ), array_keys( $trigger->get_input_schema()['properties'] ) );
		$result = $trigger->execute( array( 'booking_id' => $booking['id'] ) );
		$this->assertNotWPError( $result );
		$input = array(
			'booking_id'    => $booking['id'],
			'operation_ref' => $result['channels']['social']['operation_ref'],
		);
		foreach ( array( 'get' => 'submitted', 'cancel' => 'cancelled' ) as $verb => $status ) {
			$this->assertSame( $status, wp_get_ability( "extrachill/{$verb}-booking-marketing-operation" )->execute( $input )['status'] );
		}
		$this->assertErrorCode( 'delegated_operation_not_retryable', wp_get_ability( 'extrachill/retry-booking-marketing-operation' )->execute( $input ) );

		$this->assertTrue( $trigger->check_permissions( array( 'booking_id' => $booking['id'] ) ) );
		wp_set_current_user( self::factory()->user->create() );
		foreach ( array( 'trigger-booking-marketing', 'get-booking-marketing-operation', 'retry-booking-marketing-operation', 'cancel-booking-marketing-operation' ) as $name ) {
			$allowed = wp_get_ability( "extrachill/{$name}" )->check_permissions( 'trigger-booking-marketing' === $name ? array( 'booking_id' => $booking['id'] ) : $input );
			$this->assertNotTrue( $allowed, $name );
		}
	}

	public function test_denial_records_only_bounded_approval_reference(): void {
		$booking = $this->marketed( $this->newsletter() );
		$pending = $this->trigger( $booking, 'newsletter' );
		$stored  = $this->approval( $pending )->to_array();
		foreach ( array( 'accepted', 'failed' ) as $status ) {
			do_action( 'wp_agent_pending_action_resolved', WP_Agent_Pending_Action::from_array( array_merge( $stored, $this->resolution( $status ) ) ), WP_Agent_Approval_Decision::from_string( 'accepted' ), 'user:' . $this->actor_id );
		}
		$this->assertSame( array(), $this->booking_activity( $booking['id'], 'marketing_operation_denied' ) );

		$this->assertNotWPError( $this->decide( $pending, 'rejected' ) );
		$denied = $this->booking_activity( $booking['id'], 'marketing_operation_denied' );
		$this->assertCount( 1, $denied );
		$this->assertSame( array( 'approval_id' => $pending['approval_id'] ), $denied[0]['payload']['data'] );
		$this->assertSame( array(), $this->jobs( $booking ) );
	}

	/** Fields a resolved approval must carry. */
	private function resolution( string $status ): array {
		return array(
			'status'      => $status,
			'resolved_at' => gmdate( 'c' ),
			'resolver'    => 'user:' . $this->actor_id,
		);
	}

	public function test_config_rejects_arbitrary_actions_handlers_and_mixed_owner_policy(): void {
		$cases = array(
			array( array( 'task_type' => 'arbitrary_handler' ), 'invalid_booking_marketing_trigger_channel' ),
			array( array( 'action' => 'attacker/arbitrary-action' ), 'invalid_booking_marketing_trigger_channel' ),
			array( array( 'newsletter' => array( 'policy' => 'canonical-post-draft' ) ), 'invalid_booking_marketing_social' ),
		);
		foreach ( $cases as $case ) {
			$document = $this->document( array( 'announcement' => array( array_merge( $this->social(), $case[0] ) ) ) );
			$this->assertErrorCode( $case[1], ( new VenueBookingConfig() )->normalize( $document ), (string) wp_json_encode( $case[0] ) );
		}
	}

	public function test_existing_accepted_approval_must_match_current_frozen_binding(): void {
		$booking = $this->marketed( $this->newsletter() );
		$this->reject_activity( 'marketing_operation_approval_pending' );
		$this->assertInstanceOf( WP_Error::class, $this->trigger( $booking, 'newsletter' ) );
		$this->clear_interceptors();
		$approvals = $this->store()->list( array( 'kind' => self::KIND ) );
		$this->assertCount( 1, $approvals );
		$pending = array( 'approval_id' => $approvals[0]->get_action_id() );
		// The approval is accepted, but its submission cannot be recorded yet.
		$this->reject_activity( 'marketing_operation_frozen' );
		$this->assertNotWPError( $this->decide( $pending ) );
		$this->clear_interceptors();
		$this->assertSame( 'accepted', $this->approval( $pending )->get_status() );

		$this->change_event( $booking, array( 'post_content' => 'Changed after approval.' ) );
		$this->assertErrorCode( 'booking_marketing_approval_conflict', $this->trigger( $booking, 'newsletter' ) );
		$this->assertSame( array(), $this->jobs( $booking ) );
	}

	public function test_automatic_trigger_records_and_logs_each_channel_failure(): void {
		$this->use_channels( $this->social( 'first' ), $this->social( 'second' ) );
		wp_delete_file( get_attached_file( $this->image ) );
		$booking = $this->converted_booking();

		$failures = $this->booking_activity( $booking['id'], 'marketing_operation_trigger_failed' );
		$this->assertCount( 2, $failures );
		$this->assertSame( 'booking_marketing_asset_invalid', $failures[0]['payload']['data']['error_code'] );
		$logged = array_values( array_filter( $this->logged, static fn( array $entry ): bool => 'Booking marketing channel trigger failed' === $entry[1] ) );
		$this->assertCount( 2, $logged );
		$this->assertSame( $booking['id'], $logged[0][2]['booking_id'] );
	}

	/** Conversion itself starts configured marketing. */
	public function test_event_conversion_stages_configured_marketing(): void {
		$this->use_channels( $this->social(), $this->newsletter() );
		$booking = $this->converted_booking();
		$this->assertCount( 1, $this->booking_activity( $booking['id'], 'marketing_operation_submitted' ) );
		$this->assertCount( 1, $this->booking_activity( $booking['id'], 'marketing_operation_approval_pending' ) );
		$this->assertCount( 1, $this->jobs( $booking ) );
	}

	public function test_config_rejects_duplicate_channel_keys_across_triggers(): void {
		$document = $this->document(
			array(
				'first'  => array( $this->social() ),
				'second' => array( $this->social() ),
			)
		);
		$this->assertErrorCode( 'invalid_booking_marketing_trigger_channel', ( new VenueBookingConfig() )->normalize( $document ) );
	}

	public function test_version_two_configs_migrate_without_implicit_marketing_triggers(): void {
		$config = new VenueBookingConfig();
		$old    = $config->defaults();
		$old['version'] = VenueBookingConfig::PREVIOUS_VERSION;
		unset( $old['consent'], $old['marketing_triggers'], $old['embed'], $old['attachment_policy'] );
		$normalized = $config->normalize( $old );
		$this->assertSame( VenueBookingConfig::VERSION, $normalized['version'] );
		$this->assertSame( array(), $normalized['marketing_triggers'] );
		update_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, $old );
		$config->get( $this->venue_id );
		$persisted = get_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, true );
		$this->assertSame( VenueBookingConfig::VERSION, $persisted['version'] );
		$this->assertSame( array(), $persisted['marketing_triggers'] );

		$old['marketing_triggers'] = array();
		$this->assertErrorCode( 'booking_config_version_field_invalid', $config->normalize( $old ) );
		$missing = $config->defaults();
		unset( $missing['marketing_triggers'] );
		$this->assertErrorCode( 'booking_config_version_field_invalid', $config->normalize( $missing ) );
		update_term_meta( $this->venue_id, VenueBookingConfig::META_KEY, $missing );
		$this->assertErrorCode( 'booking_config_version_field_invalid', $config->get( $this->venue_id ) );
	}

	/** Data Machine's registered schemas accept exactly what booking marketing sends. */
	public function test_events_requests_match_concrete_data_machine_ability_schemas(): void {
		$submit = wp_get_ability( 'datamachine/submit-delegated-operation' )->get_input_schema();
		$this->assertSame( array( 'action', 'operation_id', 'input' ), $submit['required'] );
		$this->assertSame( array( 'action', 'operation_id', 'input', 'timestamp' ), array_keys( $submit['properties'] ) );
		$this->assertFalse( $submit['additionalProperties'] );
		foreach ( array( 'get', 'retry', 'cancel' ) as $verb ) {
			$schema = wp_get_ability( "datamachine/{$verb}-delegated-operation" )->get_input_schema();
			$this->assertSame( array( 'action', 'operation_ref' ), $schema['required'] );
			$this->assertSame( '^dop_[a-f0-9]{64}$', $schema['properties']['operation_ref']['pattern'] );
			$this->assertFalse( $schema['additionalProperties'] );
		}
	}
}
