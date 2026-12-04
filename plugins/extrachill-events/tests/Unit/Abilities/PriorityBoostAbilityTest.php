<?php
/**
 * Priority boost operation tests.
 *
 * @package ExtraChillEvents\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/inc/Abilities/PriorityEventAbilities.php';
require_once dirname( __DIR__, 3 ) . '/inc/core/priority-boost-service-authority.php';
require_once dirname( __DIR__, 2 ) . '/Support/PriorityBoostAbilityDouble.php';

if ( ! function_exists( 'ec_cross_site_request_has_service_grant' ) ) {
	/**
	 * Network contract double: grants only the service/scope pair the test binds.
	 *
	 * @param string $service_id Expected service ID.
	 * @param string $scope      Expected scope.
	 */
	function ec_cross_site_request_has_service_grant( string $service_id, string $scope ): bool {
		$GLOBALS['priority_boost_grant_checks'][] = array( $service_id, $scope );

		return array( $service_id, $scope ) === ( $GLOBALS['priority_boost_bound_grant'] ?? null );
	}
}

/** Covers the paid event priority operation contract. */
final class PriorityBoostAbilityTest extends TestCase {

	/**
	 * Ability test double.
	 *
	 * @var PriorityBoostAbilityDouble
	 */
	private $ability;

	/** Prepare one canonical event. */
	protected function setUp(): void {
		$this->ability                  = new PriorityBoostAbilityDouble();
		$this->ability->events['42']    = (object) array(
			'ID'          => 42,
			'post_type'   => 'data_machine_events',
			'post_status' => 'publish',
			'post_title'  => 'Test Event',
			'post_name'   => 'test-event',
		);
		$this->ability->event_dates[42] = '2026-08-07';
	}

	/** A valid request grants priority and returns an opaque receipt. */
	public function test_grants_priority_and_returns_receipt(): void {
		$result = $this->ability->grant_priority_boost( $this->input() );

		$this->assertTrue( $result['success'] );
		$this->assertFalse( $result['replayed'] );
		$this->assertFalse( $result['existing_priority_preserved'] );
		$this->assertTrue( $this->ability->priority[42] );
		$this->assertSame( 42, $result['event']['post_id'] );
		$this->assertSame( 7, $result['receipt']['actor_id'] );
		$this->assertArrayNotHasKey( 'external_reference', $result );
		$this->assertArrayNotHasKey( 'idempotency_key', $result );
		$this->assertArrayNotHasKey( 'external_reference', $result['receipt'] );
	}

	/** Exact retries return the original projection without another write. */
	public function test_exact_duplicate_replays_without_another_write(): void {
		$first  = $this->ability->grant_priority_boost( $this->input() );
		$second = $this->ability->grant_priority_boost( $this->input() );

		$this->assertFalse( $first['replayed'] );
		$this->assertTrue( $second['replayed'] );
		$this->assertSame( $first['receipt'], $second['receipt'] );
		$this->assertSame( 1, $this->ability->priority_writes );
	}

	/** Reusing a key for another external reference fails explicitly. */
	public function test_conflicting_duplicate_returns_explicit_error(): void {
		$this->ability->grant_priority_boost( $this->input() );
		$conflict                       = $this->input();
		$conflict['external_reference'] = 'order:other';

		$result = $this->ability->grant_priority_boost( $conflict );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'priority_boost_idempotency_conflict', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
	}

	/** An integer event ID grants the same boost as its string form (extrachill#2187). */
	public function test_integer_event_id_grants_priority(): void {
		$input          = $this->input();
		$input['event'] = 42;

		$result = $this->ability->grant_priority_boost( $input );

		$this->assertTrue( $result['success'] );
		$this->assertSame( 42, $result['event']['post_id'] );
		$this->assertTrue( $this->ability->priority[42] );
	}

	/** set-priority-event accepts an integer or string ID and can clear priority (extrachill#2187). */
	public function test_set_priority_event_accepts_integer_and_string_ids(): void {
		$set = $this->ability->setPriorityEvent( array( 'event' => 42 ) );

		$this->assertTrue( $set['success'] );
		$this->assertSame( 42, $set['event']['post_id'] );
		$this->assertTrue( $set['event']['priority'] );
		$this->assertTrue( $this->ability->priority[42] );

		$cleared = $this->ability->setPriorityEvent(
			array(
				'event'    => ' 42 ',
				'priority' => false,
			)
		);

		$this->assertFalse( $cleared['event']['priority'] );
		$this->assertArrayNotHasKey( 42, $this->ability->priority );
		$this->assertCount( 2, $this->ability->cache_deletes );
	}

	/** Unusable references fail as missing instead of resolving the global post. */
	public function test_set_priority_event_rejects_unusable_references(): void {
		foreach ( array( 0, '0', -3, '', '  ', null, 4.2, array( 42 ) ) as $event ) {
			$result = $this->ability->setPriorityEvent( array( 'event' => $event ) );

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'missing_event', $result->get_error_code() );
		}
		$this->assertSame( array(), $this->ability->priority );
	}

	/** Event references normalize to the string the resolver expects. */
	public function test_normalize_event_reference(): void {
		$this->assertSame( '42', PriorityBoostAbilityDouble::normalize_event_reference( 42 ) );
		$this->assertSame( '42', PriorityBoostAbilityDouble::normalize_event_reference( ' 42 ' ) );
		$this->assertSame( 'test-event', PriorityBoostAbilityDouble::normalize_event_reference( 'test-event' ) );
		$this->assertSame( '', PriorityBoostAbilityDouble::normalize_event_reference( 0 ) );
		$this->assertSame( '', PriorityBoostAbilityDouble::normalize_event_reference( true ) );
	}

	/** Missing canonical events return a stable not-found error. */
	public function test_missing_event_returns_stable_error(): void {
		$input          = $this->input();
		$input['event'] = 'missing';

		$result = $this->ability->grant_priority_boost( $input );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'priority_boost_event_not_found', $result->get_error_code() );
	}

	/** Exact target-runtime service authority can execute as user zero. */
	public function test_verified_target_service_allows_user_zero(): void {
		$this->ability->actor_id                   = 0;
		$this->ability->can_manage                 = false;
		$this->ability->verified_service_authority = true;

		$this->assertTrue( $this->ability->can_grant_priority_boost( $this->input() ) );
		$result = $this->ability->grant_priority_boost( $this->input() );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 0, $result['receipt']['actor_id'] );
	}

	/** Untrusted user zero remains unauthenticated. */
	public function test_untrusted_user_zero_requires_authentication(): void {
		$this->ability->actor_id   = 0;
		$this->ability->can_manage = false;

		$result = $this->ability->can_grant_priority_boost( $this->input() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'priority_boost_authentication_required', $result->get_error_code() );
		$this->assertSame( 401, $result->get_error_data()['status'] );
	}

	/** Authenticated customers remain forbidden without trusted fulfillment. */
	public function test_customer_returns_explicit_capability_error(): void {
		$this->ability->can_manage = false;

		$result = $this->ability->can_grant_priority_boost( $this->input() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'priority_boost_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	/** Administrators retain direct execution authority. */
	public function test_administrator_remains_authorized(): void {
		$this->assertTrue( $this->ability->can_grant_priority_boost( $this->input() ) );
		$result = $this->ability->grant_priority_boost( $this->input() );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 7, $result['receipt']['actor_id'] );
	}

	/** Fresh transport assertions retain business duplicate semantics. */
	public function test_fresh_assertions_replay_duplicate_business_callback(): void {
		$this->ability->actor_id                   = 0;
		$this->ability->can_manage                 = false;
		$this->ability->verified_service_authority = true;

		$this->assertTrue( $this->ability->can_grant_priority_boost( $this->input() ) );
		$first = $this->ability->grant_priority_boost( $this->input() );

		// A retry arrives with separately verified transport claims.
		$this->ability->verified_service_authority = true;
		$this->assertTrue( $this->ability->can_grant_priority_boost( $this->input() ) );
		$second = $this->ability->grant_priority_boost( $this->input() );

		$this->assertFalse( $first['replayed'] );
		$this->assertTrue( $second['replayed'] );
		$this->assertSame( $first['receipt'], $second['receipt'] );
		$this->assertSame( 1, $this->ability->priority_writes );
	}

	/** Events registers one exact target operation with no embedded secret. */
	public function test_builds_exact_target_grant_from_product_configuration(): void {
		$grant = extrachill_events_priority_boost_build_target_grant(
			array(
				'source_site_id' => 3,
				'target_site_id' => 7,
				'target_host'    => 'EVENTS.EXTRACHILL.COM',
				'keys'           => array( 'current' => str_repeat( 's', 32 ) ),
			)
		);

		$this->assertSame( EXTRACHILL_EVENTS_PRIORITY_BOOST_SERVICE_ID, $grant['service_id'] );
		$this->assertSame( EXTRACHILL_EVENTS_PRIORITY_BOOST_SERVICE_SCOPE, $grant['scope'] );
		$this->assertSame( 'POST', $grant['method'] );
		$this->assertSame( EXTRACHILL_EVENTS_PRIORITY_BOOST_SERVICE_ROUTE, $grant['route'] );
		$this->assertSame( 'events.extrachill.com', $grant['target_host'] );
		$this->assertArrayNotHasKey( 'active_key_id', $grant );
	}

	/** Missing key configuration keeps target service authority disabled. */
	public function test_incomplete_target_grant_fails_closed(): void {
		$this->assertNull(
			extrachill_events_priority_boost_build_target_grant(
				array(
					'source_site_id' => 3,
					'target_site_id' => 7,
					'target_host'    => 'events.extrachill.com',
					'keys'           => array(),
				)
			)
		);
	}

	/** Events asks Network for exactly its own service and scope. */
	public function test_service_authority_delegates_exact_grant_to_network(): void {
		if ( function_exists( 'ec_cross_site_set_verified_service_context' ) ) {
			$this->assert_network_service_authority();
			return;
		}

		$GLOBALS['priority_boost_grant_checks'] = array();
		$GLOBALS['priority_boost_bound_grant']  = null;
		$this->assertFalse( extrachill_events_priority_boost_has_verified_service_authority() );

		$GLOBALS['priority_boost_bound_grant'] = array( 'extrachill.events.tickets', 'extrachill/events:tickets' );
		$this->assertFalse( extrachill_events_priority_boost_has_verified_service_authority() );

		$GLOBALS['priority_boost_bound_grant'] = array( EXTRACHILL_EVENTS_PRIORITY_BOOST_SERVICE_ID, EXTRACHILL_EVENTS_PRIORITY_BOOST_SERVICE_SCOPE );
		$this->assertTrue( extrachill_events_priority_boost_has_verified_service_authority() );

		$expected = array( EXTRACHILL_EVENTS_PRIORITY_BOOST_SERVICE_ID, EXTRACHILL_EVENTS_PRIORITY_BOOST_SERVICE_SCOPE );
		$this->assertSame( array( $expected, $expected, $expected ), $GLOBALS['priority_boost_grant_checks'] );
		$GLOBALS['priority_boost_bound_grant'] = null;
	}

	/** Exercise the loaded Network contract rather than the standalone shim. */
	private function assert_network_service_authority(): void {
		$grant = extrachill_events_priority_boost_build_target_grant(
			array(
				'source_site_id' => 3,
				'target_site_id' => 7,
				'target_host'    => 'events.extrachill.com',
				'keys'           => array( 'current' => str_repeat( 's', 32 ) ),
			)
		);
		$request = new WP_REST_Request( $grant['method'], $grant['route'] );
		$original_stack = $GLOBALS['ec_cross_site_active_rest_requests'] ?? array();
		$register = static function ( array $grants ) use ( $grant ): array {
			$grants[] = $grant;
			return $grants;
		};
		add_filter( 'ec_cross_site_service_assertion_target_grants', $register );
		$GLOBALS['ec_cross_site_active_rest_requests'] = array( $request );
		try {
			$this->assertFalse( extrachill_events_priority_boost_has_verified_service_authority() );

			$claims = $grant;
			$claims['service_id'] = 'extrachill.events.tickets';
			$claims['scope'] = 'extrachill/events:tickets';
			ec_cross_site_set_verified_service_context( $request, $claims );
			$this->assertFalse( extrachill_events_priority_boost_has_verified_service_authority() );

			ec_cross_site_set_verified_service_context( $request, $grant );
			$this->assertTrue( extrachill_events_priority_boost_has_verified_service_authority() );

			$request->set_route( '/wrong-route' );
			$this->assertFalse( extrachill_events_priority_boost_has_verified_service_authority() );
		} finally {
			remove_filter( 'ec_cross_site_service_assertion_target_grants', $register );
			unset( $GLOBALS['ec_cross_site_verified_service_contexts'][ $request ] );
			$GLOBALS['ec_cross_site_active_rest_requests'] = $original_stack;
		}
	}

	/** Invalid transport assertions never become Events service authority. */
	public function test_transport_rejections_remain_untrusted_at_integration_boundary(): void {
		$this->ability->actor_id   = 0;
		$this->ability->can_manage = false;

		foreach ( array( 'forged', 'expired', 'replayed', 'wrong-route', 'wrong-method', 'wrong-body' ) as $transport_failure ) {
			$this->ability->verified_service_authority = false;
			$result                                    = $this->ability->can_grant_priority_boost( $this->input() );
			$this->assertInstanceOf( WP_Error::class, $result, $transport_failure );
			$this->assertSame( 'priority_boost_authentication_required', $result->get_error_code(), $transport_failure );
		}
	}

	/** New grants reject past events before writing state. */
	public function test_past_event_is_ineligible(): void {
		$this->ability->event_dates[42] = '2026-08-05';

		$result = $this->ability->grant_priority_boost( $this->input() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'priority_boost_event_ineligible', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 0, $this->ability->priority_writes );
	}

	/** Exact retries retain their receipt after the event date passes. */
	public function test_completed_grant_replays_after_event_passes(): void {
		$first                          = $this->ability->grant_priority_boost( $this->input() );
		$this->ability->event_dates[42] = '2026-08-05';

		$replay = $this->ability->grant_priority_boost( $this->input() );

		$this->assertTrue( $replay['replayed'] );
		$this->assertSame( $first['receipt'], $replay['receipt'] );
		$this->assertSame( 1, $this->ability->priority_writes );
	}

	/** Successful grants invalidate the established Events cache only. */
	public function test_success_invalidates_only_the_priority_cache(): void {
		$this->ability->grant_priority_boost( $this->input() );

		$this->assertSame( array( array( 'extrachill_priority_event_ids', 'extrachill-events' ) ), $this->ability->cache_deletes );
	}

	/** Legacy priority state remains active while receiving a new receipt. */
	public function test_existing_priority_state_is_preserved_for_migration(): void {
		$this->ability->priority[42] = true;

		$result = $this->ability->grant_priority_boost( $this->input() );

		$this->assertTrue( $result['existing_priority_preserved'] );
		$this->assertTrue( $result['event']['priority'] );
		$this->assertTrue( $this->ability->priority[42] );
	}

	/** Return canonical operation input. */
	private function input(): array {
		return array(
			'event'              => '42',
			'external_reference' => 'order:100:item:5',
			'idempotency_key'    => 'priority-boost:100:5',
		);
	}
}
