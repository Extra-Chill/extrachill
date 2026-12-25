<?php
/**
 * Complete show settlements in real revision, action and evidence storage.
 *
 * @package ExtraChillEvents\Tests\MySQLIntegration
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL -- Tests inspect and tamper with disposable settlement rows directly.

use ExtraChill\Users\Teams\TeamMembershipRepository;
use ExtraChillEvents\Core\BookingSchema;
use ExtraChillEvents\Core\ShowSettlementService;
use ExtraChillEvents\Core\TeamAuthorization;
use ExtraChillEvents\Core\TicketSettlementService;

require_once __DIR__ . '/BookingStateTestCase.php';
require_once __DIR__ . '/BookingSettlementFixtures.php';
require_once __DIR__ . '/BookingEvidenceFixtures.php';

/** Covers payout math, immutable revisions, lifecycle conflicts and counterparty authority. */
final class ShowSettlementTest extends BookingStateTestCase {
	use BookingSettlementFixtures;
	use BookingEvidenceFixtures;

	private ShowSettlementService $service;

	public function set_up(): void {
		parent::set_up();
		$this->service = new ShowSettlementService( null, null, null, null, null, $this->files() );
	}

	public function tear_down(): void {
		$this->destroy_evidence();
		parent::tear_down();
	}

	public function test_formula_separates_artist_payout_and_extra_chill_share(): void {
		$result = ShowSettlementService::calculate_amounts(
			array(
				'ticket_gross_minor'        => 100000,
				'door_gross_minor'          => 20000,
				'fees_minor'                => 5000,
				'taxes_minor'               => 3000,
				'refunds_minor'             => 2000,
				'venue_expenses_minor'      => 10000,
				'production_expenses_minor' => 5000,
				'artist_guarantee_minor'    => 30000,
				'artist_split_basis_points' => 7000,
				'adjustments'               => array( array( 'amount_minor' => -1000 ) ),
			),
			20000
		);
		$this->assertSame( 120000, $result['total_gross_minor'] );
		$this->assertSame( 25000, $result['total_deductions_minor'] );
		$this->assertSame( 51800, $result['artist_split_amount_minor'] );
		$this->assertSame( 51800, $result['artist_payout_minor'] );
		$this->assertSame( 20000, $result['extra_chill_share_minor'] );
		$this->assertSame( 22200, $result['venue_net_after_payout_minor'] );
		$this->assertErrorCode(
			'show_settlement_amount_out_of_range',
			ShowSettlementService::calculate_amounts(
				array(
					'ticket_gross_minor'        => PHP_INT_MAX,
					'door_gross_minor'          => 1,
					'fees_minor'                => 0,
					'taxes_minor'               => 0,
					'refunds_minor'             => 0,
					'venue_expenses_minor'      => 0,
					'production_expenses_minor' => 0,
					'artist_guarantee_minor'    => 0,
					'artist_split_basis_points' => 0,
					'adjustments'               => array(),
				),
				0
			)
		);
	}

	public function test_schema_adds_revision_and_action_tables_without_changing_commission_contract(): void {
		$this->assertTrue( BookingSchema::install() );
		$this->assertTrue( BookingSchema::health() );
		$this->assertTrue( $this->is_unique( BookingSchema::show_settlements_table(), 'booking_revision' ) );
		$this->assertTrue( $this->is_unique( BookingSchema::show_settlements_table(), 'booking_idempotency' ) );
		$this->assertContains( 'commission_integrity_hash', $GLOBALS['wpdb']->get_col( 'SHOW COLUMNS FROM ' . BookingSchema::show_settlements_table() ) );
		$this->assertTrue( $this->is_unique( BookingSchema::show_settlement_actions_table(), 'revision_version' ) );
		$this->assertTrue( $this->is_unique( BookingSchema::settlements_table(), 'booking_id' ) );
	}

	/**
	 * The whole lifecycle for a booking bound to a canonical artist.
	 *
	 * @group host-sibling-plugins-gap
	 */
	public function test_complete_lifecycle_is_immutable_idempotent_and_audited(): void {
		$artist        = $this->artist();
		list( $booking, $commission ) = $this->booking_with_commission( $artist['identity'] );
		$input         = $this->draft_input( $booking['id'], $commission['id'], 'draft-one' );
		$draft         = $this->draft( $input );
		$this->assertSame( 'draft', $draft['status'] );
		$this->assertSame( $draft['id'], $this->draft( $input )['id'] );
		$this->assertErrorCode( 'show_settlement_idempotency_conflict', $this->service->draft( array_merge( $input, array( 'venue_expenses_minor' => 99999 ) ), $this->actor_id ) );
		$mismatched = array_merge(
			$input,
			array(
				'idempotency_key'      => 'mismatched-ticket-gross',
				'ticket_gross_minor'   => 99999,
				'expected_revision_id' => $draft['id'],
			)
		);
		$this->assertErrorCode( 'show_settlement_ticket_gross_conflict', $this->service->revise( $mismatched, $this->actor_id ) );
		$stored_draft = $this->revisions( $booking['id'] );
		$this->assertCount( 1, $stored_draft );
		$this->assertSame( 100000, json_decode( $stored_draft[0]['terms_payload'], true )['data']['ticket_gross_minor'] );
		$this->assertSame( 37800, json_decode( $stored_draft[0]['calculation_payload'], true )['data']['artist_payout_minor'] );

		$finalized = $this->finalize( $booking['id'], $draft, 'finalize-one' );
		$this->assertSame( 'finalized', $finalized['status'] );
		$this->assertSame( $finalized['id'], $this->service->get_for_reporting( $booking['id'], $this->actor_id, 200 )['id'] );
		$this->assertSame( 2, $finalized['version'] );
		$acknowledged = $this->service->acknowledge(
			array_merge(
				$this->transition( $booking['id'], $finalized, 'ack-one' ),
				array(
					'note'                 => 'Artist representative approved the statement.',
					'acknowledgement_type' => 'venue_recorded',
					'acknowledgement_evidence_attachment_ids' => array( $this->receipt( $booking['id'], 'signed acknowledgement' ) ),
				)
			),
			$this->actor_id
		);
		$this->assertNotWPError( $acknowledged );
		$this->assertSame( 'acknowledged', $acknowledged['status'] );
		$acknowledgement = $acknowledged['actions'][1]['payload'];
		$this->assertSame( 'venue_recorded', $acknowledgement['acknowledgement_type'] );
		$this->assertNull( $acknowledgement['attested_by_user_id'] );
		$this->assertSame( $artist['identity']['artist_term_id'], $acknowledgement['counterparty']['artist_term_id'] );
		$this->assertArrayNotHasKey( 'content_hash', $acknowledgement['evidence'][0] );
		$disputed = $this->service->dispute( array_merge( $this->transition( $booking['id'], $acknowledged, 'dispute-one' ), array( 'reason' => 'Door count requires correction.' ) ), $this->actor_id );
		$this->assertNotWPError( $disputed );
		$this->assertSame( 'disputed', $disputed['status'] );

		$corrected = $this->service->correct(
			array_merge(
				$this->draft_input( $booking['id'], $commission['id'], 'correction-one' ),
				array(
					'expected_revision_id'       => $draft['id'],
					'expected_version'           => $disputed['version'],
					'reason'                     => 'Corrected signed door count.',
					'door_gross_minor'           => 1000,
					'door_report_attachment_ids' => array( $this->receipt( $booking['id'], 'door evidence' ) ),
				)
			),
			$this->actor_id
		);
		$this->assertNotWPError( $corrected );
		$this->assertSame( 2, $corrected['revision'] );
		$this->assertSame( $draft['id'], $corrected['corrects_revision_id'] );
		$prior = $this->service->get( $booking['id'], $this->actor_id, 1 );
		$this->assertNotWPError( $prior );
		$this->assertSame( 'corrected', $prior['status'] );
		$this->assertSame( 'venue_recorded', $prior['actions'][1]['payload']['acknowledgement_type'], 'Dispute and correction preserve acknowledgement attribution.' );
		$this->assertSame( $artist['identity']['artist_term_id'], $prior['actions'][1]['payload']['counterparty']['artist_term_id'] );
		$this->assertSame( 'draft', $corrected['status'] );
		$this->assertSame( $draft['calculation']['extra_chill_share_minor'], $corrected['calculation']['extra_chill_share_minor'] );
		$this->assertSame( $stored_draft[0], $this->revisions( $booking['id'] )[0], 'A correction must not rewrite the revision it replaces.' );

		$finalized_two = $this->finalize( $booking['id'], $corrected, 'finalize-two' );
		$this->complete( $booking['id'] );
		$payment = $this->payment( $booking['id'], $finalized_two, 'payment-one', 'payout receipt', 'payout-2026-001' );
		$paid    = $this->service->mark_paid( $payment, $this->actor_id );
		$this->assertNotWPError( $paid );
		$this->assertSame( 'paid', $paid['status'] );
		$this->assertArrayNotHasKey( 'content_hash', $paid['evidence'][0] );
		$this->assertArrayNotHasKey( 'request_hash', $paid['actions'][1]['payload']['payout_evidence'][0] );
		$this->assertArrayNotHasKey( 'payment_reference', $paid['actions'][1]['payload'] );
		$this->assertTrue( $paid['actions'][1]['payload']['payment_reference_recorded'] );
		$retry = $this->service->mark_paid( $payment, $this->actor_id );
		$this->assertNotWPError( $retry );
		$this->assertSame( $paid['id'], $retry['id'] );
		$this->assertErrorCode( 'show_settlement_version_conflict', $this->service->void( array_merge( $this->transition( $booking['id'], $paid, 'void-paid' ), array( 'reason' => 'Not allowed.' ) ), $this->actor_id ) );

		$actions = $this->actions( $booking['id'] );
		$this->assertSame( array( 'finalized', 'acknowledged', 'disputed', 'corrected', 'finalized', 'paid' ), array_column( $actions, 'action' ) );
		$this->assertSame( array( '1', '2', '3', '4', '1', '2' ), array_column( $actions, 'expected_version' ) );
		$this->assertSame( 'payout-2026-001', json_decode( $actions[5]['payload'], true )['data']['payment_reference'] );
		$this->change( BookingSchema::show_settlement_actions_table(), (int) $actions[5]['id'], array( 'actor_user_id' => $this->actor_id + 1 ) );
		$this->assertErrorCode( 'show_settlement_action_integrity_failed', $this->service->get( $booking['id'], $this->actor_id ) );
		$this->change( BookingSchema::show_settlement_actions_table(), (int) $actions[5]['id'], array( 'actor_user_id' => $this->actor_id ) );
		$this->assertNotWPError( $this->service->get( $booking['id'], $this->actor_id ) );

		$kinds = $this->activity_kinds( $booking['id'] );
		foreach ( array( 'drafted', 'finalized', 'acknowledged', 'disputed', 'corrected', 'paid' ) as $kind ) {
			$this->assertContains( 'show_settlement_' . $kind, $kinds );
		}
	}

	public function test_tampered_or_cross_venue_finance_data_fails_closed(): void {
		list( $booking, $commission ) = $this->booking_with_commission();
		$draft = $this->draft( $this->draft_input( $booking['id'], $commission['id'], 'tamper' ) );
		$this->change( BookingSchema::show_settlements_table(), $draft['id'], array( 'calculation_payload' => '{"version":1,"data":{"artist_payout_minor":1}}' ) );
		$this->assertErrorCode( 'show_settlement_integrity_failed', $this->service->get( $booking['id'], $this->actor_id ) );
		$this->set_membership( TeamAuthorization::STATUS_REVOKED );
		$this->assertErrorCode( 'venue_action_forbidden', $this->service->get( $booking['id'], $this->actor_id ) );
	}

	public function test_void_commission_blocks_revision_creation_finalization_and_payment(): void {
		list( $create, $commission ) = $this->booking_with_commission();
		$this->void_commission( $create['id'], $commission );
		$this->assertErrorCode( 'show_settlement_commission_invalid', $this->service->draft( $this->draft_input( $create['id'], $commission['id'], 'void-create-blocked' ), $this->actor_id ) );
		$this->assertSame( array(), $this->revisions( $create['id'] ) );

		list( $finalize, $commission ) = $this->booking_with_commission();
		$draft = $this->draft( $this->draft_input( $finalize['id'], $commission['id'], 'void-finalize-draft' ) );
		$this->void_commission( $finalize['id'], $commission );
		$this->assertErrorCode( 'show_settlement_commission_invalid', $this->service->finalize( $this->transition( $finalize['id'], $draft, 'void-finalize-blocked' ), $this->actor_id ) );
		$this->assertSame( array(), $this->actions( $finalize['id'] ) );

		list( $payment, $commission ) = $this->booking_with_commission();
		$draft     = $this->draft( $this->draft_input( $payment['id'], $commission['id'], 'void-payment-draft' ) );
		$finalized = $this->finalize( $payment['id'], $draft, 'void-payment-finalize' );
		$this->complete( $payment['id'] );
		$this->void_commission( $payment['id'], $commission );
		$this->assertErrorCode( 'show_settlement_commission_invalid', $this->service->mark_paid( $this->payment( $payment['id'], $finalized, 'void-payment-blocked', 'blocked payout', 'blocked' ), $this->actor_id ) );
		$this->assertSame( array( 'finalized' ), array_column( $this->actions( $payment['id'] ), 'action' ) );
	}

	/**
	 * Direct attestation belongs to the artist's own active members.
	 *
	 * @group host-sibling-plugins-gap
	 */
	public function test_acknowledgement_attribution_rejects_spoofing_and_revoked_authority(): void {
		$artist = $this->artist();
		list( $booking, $commission ) = $this->booking_with_commission( $artist['identity'] );
		$draft     = $this->draft( $this->draft_input( $booking['id'], $commission['id'], 'attestation-draft' ) );
		$finalized = $this->finalize( $booking['id'], $draft, 'attestation-finalize' );
		$verified  = array_merge(
			$this->transition( $booking['id'], $finalized, 'attestation-verified' ),
			array(
				'acknowledgement_type'                    => 'counterparty_verified',
				'acknowledgement_evidence_attachment_ids' => array(),
				'note'                                    => 'Artist manager accepts the statement.',
			)
		);
		$this->assertErrorCode( 'artist_authority_forbidden', $this->service->acknowledge( $verified, $this->actor_id ), 'A venue operator cannot spoof direct counterparty attestation.' );
		$this->assertCount( 1, $this->actions( $booking['id'] ) );
		$acknowledged = $this->service->acknowledge( $verified, $artist['member_id'] );
		$this->assertNotWPError( $acknowledged );
		$this->assertSame( 'acknowledged', $acknowledged['status'] );
		$this->assertSame( $artist['member_id'], $acknowledged['actions'][1]['payload']['attested_by_user_id'] );
		$this->assertSame( $artist['identity']['artist_profile_id'], $acknowledged['actions'][1]['payload']['counterparty']['artist_profile_id'] );
		$this->assertSame( (string) $artist['member_id'], $this->actions( $booking['id'] )[1]['actor_user_id'] );

		list( $second, $commission ) = $this->booking_with_commission( $artist['identity'] );
		$draft     = $this->draft( $this->draft_input( $second['id'], $commission['id'], 'revoked-draft' ) );
		$finalized = $this->finalize( $second['id'], $draft, 'revoked-finalize' );
		global $wpdb;
		$this->assertSame(
			1,
			$wpdb->update(
				TeamMembershipRepository::table(),
				array( 'status' => TeamAuthorization::STATUS_REVOKED ),
				array(
					'team_type' => 'artist',
					'team_id'   => $artist['identity']['artist_profile_id'],
					'user_id'   => $artist['member_id'],
				)
			)
		);
		$revoked = array_merge(
			$this->transition( $second['id'], $finalized, 'revoked-attestation' ),
			array(
				'acknowledgement_type'                    => 'counterparty_verified',
				'acknowledgement_evidence_attachment_ids' => array(),
			)
		);
		$this->assertErrorCode( 'artist_authority_forbidden', $this->service->acknowledge( $revoked, $artist['member_id'] ) );
		$this->assertSame( array( 'finalized' ), array_column( $this->actions( $second['id'] ), 'action' ) );
	}

	public function test_payment_denial_does_not_consume_private_evidence(): void {
		list( $booking, $commission ) = $this->booking_with_commission();
		$draft     = $this->draft( $this->draft_input( $booking['id'], $commission['id'], 'denied-payment-draft' ) );
		$finalized = $this->finalize( $booking['id'], $draft, 'denied-payment-finalize' );
		$payment   = $this->payment( $booking['id'], $finalized, 'denied-payment', 'private payout', 'private' );
		$stranger  = self::factory()->user->create();
		$audited   = $this->activity_kinds( $booking['id'] );

		$this->assertErrorCode( 'venue_action_forbidden', $this->service->mark_paid( $payment, $stranger ) );
		$this->assertSame( array(), $this->rows( BookingSchema::attachment_deliveries_table(), $booking['id'] ), 'A denied payment must not open its evidence.' );
		$this->assertSame( $audited, $this->activity_kinds( $booking['id'] ) );
		$this->assertCount( 1, $this->actions( $booking['id'] ) );

		$this->complete( $booking['id'] );
		$this->assertNotWPError( $this->service->mark_paid( $payment, $this->actor_id ) );
		$this->assertCount( 1, $this->rows( BookingSchema::attachment_deliveries_table(), $booking['id'] ), 'An authorized payment reads the evidence once.' );
	}

	public function test_action_booking_lock_failures_rollback_without_indexing_invalid_results(): void {
		list( $booking, $commission ) = $this->booking_with_commission();
		$draft = $this->draft( $this->draft_input( $booking['id'], $commission['id'], 'lock-failure-draft' ) );

		$this->fail_query( '/^SELECT \* FROM \w+ec_bookings WHERE id = \d+ .*FOR UPDATE$/' );
		$this->queries = array();
		$error         = $this->service->finalize( $this->transition( $booking['id'], $draft, 'lock-error' ), $this->actor_id );
		$this->clear_interceptors();
		$this->assertErrorCode( 'show_settlement_booking_lock_failed', $error );
		$this->assertSame( array( 'status' => 503 ), $error->get_error_data() );
		$this->assertSame( array( 1, 0 ), array( $this->sent( '/^ROLLBACK$/' ), $this->sent( '/^COMMIT$/' ) ) );

		$this->queries = array();
		$this->before_query(
			'/^START TRANSACTION$/',
			static function () use ( $booking ): void {
				global $wpdb;
				$wpdb->delete( BookingSchema::bookings_table(), array( 'id' => $booking['id'] ) );
			}
		);
		$this->assertErrorCode( 'booking_not_found', $this->service->finalize( $this->transition( $booking['id'], $draft, 'lock-missing' ), $this->actor_id ) );
		$this->assertSame( array( 1, 0 ), array( $this->sent( '/^ROLLBACK$/' ), $this->sent( '/^COMMIT$/' ) ) );
		$this->assertSame( array(), $this->actions( $booking['id'] ) );
	}

	public function test_abilities_are_private_bounded_and_do_not_accept_account_identity(): void {
		$registered = array_filter( wp_get_abilities(), static fn( WP_Ability $ability ): bool => 1 === preg_match( '/show-settlement|artist-payout/', $ability->get_name() ) );
		$this->assertCount( 9, $registered );
		foreach ( $registered as $ability ) {
			$schema = $ability->get_input_schema();
			$this->assertFalse( $schema['additionalProperties'], $ability->get_name() );
			$this->assertArrayNotHasKey( 'bank_account', $schema['properties'] );
			$this->assertArrayNotHasKey( 'tax_identity', $schema['properties'] );
		}

		list( $booking ) = $this->booking_with_commission();
		$read            = wp_get_ability( 'extrachill/read-booking-show-settlement' );
		$this->assertTrue( $read->check_permissions( array( 'booking_id' => $booking['id'] ) ) );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertNotTrue( $read->check_permissions( array( 'booking_id' => $booking['id'] ) ) );
	}

	/** A canonical artist bound both ways to a published profile with one active member. */
	private function artist(): array {
		if ( ! taxonomy_exists( 'artist' ) ) {
			register_taxonomy( 'artist', 'post' );
		}
		$name    = 'Settlement Artist ' . wp_generate_uuid4();
		$term_id = ec_with_blog(
			(int) ec_get_blog_id( 'main' ),
			static fn(): int => self::factory()->term->create(
				array(
					'taxonomy' => 'artist',
					'name'     => $name,
				)
			)
		);
		$profile = ec_with_blog(
			(int) ec_get_blog_id( 'artist' ),
			static fn(): int => self::factory()->post->create(
				array(
					'post_type'  => 'artist_profile',
					'post_title' => $name,
				)
			)
		);
		ec_with_blog( (int) ec_get_blog_id( 'artist' ), static fn() => update_post_meta( $profile, '_artist_term_id', $term_id ) );
		ec_with_blog( (int) ec_get_blog_id( 'main' ), static fn() => update_term_meta( $term_id, '_artist_profile_id', $profile ) );
		$member_id = self::factory()->user->create();
		$members   = new TeamMembershipRepository();
		$this->assertSame( 1, $members->insert( 'artist', $members->new_row( 'artist', $profile, $member_id, true, $member_id ) ) );
		return array(
			'identity'  => array(
				'artist_term_id'    => $term_id,
				'artist_profile_id' => $profile,
			),
			'member_id' => $member_id,
		);
	}

	/** One booking and Extra Chill's frozen 20000 share of its 100000 ticket gross. */
	private function booking_with_commission( array $identity = array() ): array {
		$booking = $this->linked_booking( $identity );
		$this->sales(
			$booking['id'],
			'show-report',
			'2026-07-01 00:00:00',
			array(
				'tickets_sold'     => 100,
				'tickets_refunded' => 2,
				'gross_minor'      => 100000,
				'fees_minor'       => 5000,
				'tax_minor'        => 3000,
				'refunds_minor'    => 2000,
				'net_minor'        => 90000,
			)
		);
		$commission = $this->finalize_commission( $booking['id'] );
		$this->assertSame( 20000, $commission['amount_due_minor'] );
		return array( $booking, $commission );
	}

	private function void_commission( int $booking_id, array $commission ): void {
		$result = ( new TicketSettlementService() )->void(
			array(
				'booking_id'               => $booking_id,
				'expected_booking_version' => $this->stored_booking( $booking_id )['version'],
				'expected_version'         => $commission['version'],
				'reason'                   => 'Commission voided for test.',
			),
			$this->actor_id
		);
		$this->assertNotWPError( $result );
		$this->assertSame( 'void', $result['status'] );
	}

	private function draft( array $input ): array {
		$draft = $this->service->draft( $input, $this->actor_id );
		$this->assertNotWPError( $draft );
		return $draft;
	}

	private function finalize( int $booking_id, array $draft, string $key ): array {
		$finalized = $this->service->finalize( $this->transition( $booking_id, $draft, $key ), $this->actor_id );
		$this->assertNotWPError( $finalized );
		return $finalized;
	}

	private function draft_input( int $booking_id, int $commission_id, string $key ): array {
		return array(
			'booking_id'                 => $booking_id,
			'commission_settlement_id'   => $commission_id,
			'currency'                   => 'USD',
			'ticket_gross_minor'         => 100000,
			'door_gross_minor'           => 0,
			'fees_minor'                 => 5000,
			'taxes_minor'                => 3000,
			'refunds_minor'              => 2000,
			'venue_expenses_minor'       => 10000,
			'production_expenses_minor'  => 5000,
			'artist_guarantee_minor'     => 30000,
			'artist_split_basis_points'  => 7000,
			'adjustments'                => array(
				array(
					'amount_minor' => -1000,
					'reason'       => 'Signed hospitality adjustment',
				),
			),
			'door_report_attachment_ids' => array(),
			'idempotency_key'            => $key,
		);
	}

	private function transition( int $booking_id, array $revision, string $key ): array {
		return array(
			'booking_id'       => $booking_id,
			'revision_id'      => $revision['id'],
			'expected_version' => $revision['version'],
			'idempotency_key'  => $key,
		);
	}

	private function payment( int $booking_id, array $revision, string $key, string $receipt, string $reference ): array {
		return array_merge(
			$this->transition( $booking_id, $revision, $key ),
			array(
				'payment_reference'              => $reference,
				'payment_date'                   => '2026-07-28',
				'payout_evidence_attachment_ids' => array( $this->receipt( $booking_id, $receipt ) ),
			)
		);
	}

	private function receipt( int $booking_id, string $bytes ): int {
		return $this->evidence( $booking_id, $bytes, 'evidence.txt' )['id'];
	}

	private function revisions( int $booking_id ): array {
		return $this->rows( BookingSchema::show_settlements_table(), $booking_id );
	}

	private function actions( int $booking_id ): array {
		return $this->rows( BookingSchema::show_settlement_actions_table(), $booking_id );
	}

	private function is_unique( string $table, string $index ): bool {
		global $wpdb;
		return array( '0' ) === array_unique( $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $index ), 1 ) );
	}
}
