<?php
/**
 * Tests for trusted public event submitters.
 *
 * @package ExtraChillEvents\Tests
 */

use ExtraChillEvents\Abilities\SubmissionTrustPolicy;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/EventsSiteFixtures.php';

/** Decides trust from real users, roles and published events. */
final class SubmissionTrustPolicyTest extends WP_UnitTestCase {
	use EventsSiteFixtures;

	/** Record one event credited to the user. */
	private function submit_event( int $user_id, string $status = 'publish' ): void {
		$this->create_event(
			array(
				'post_status' => $status,
				'meta_input'  => array( '_datamachine_submitted_by' => $user_id ),
			)
		);
	}

	public function test_prior_published_claimed_submitter_is_trusted(): void {
		$user_id = $this->create_user();
		$this->submit_event( $user_id );
		$this->assertTrue( SubmissionTrustPolicy::trusts( $user_id, true ) );
	}

	public function test_events_staff_capability_is_trusted(): void {
		$user_id = $this->create_user();
		get_userdata( $user_id )->add_cap( 'access_events_admin' );
		$this->assertTrue( SubmissionTrustPolicy::trusts( $user_id, true ) );
		$this->assertTrue( SubmissionTrustPolicy::isStaff( $user_id ) );
	}

	public function test_administrator_capability_is_staff(): void {
		$user_id = $this->create_user( 'administrator' );
		$this->assertTrue( SubmissionTrustPolicy::isStaff( $user_id ) );
		$this->assertTrue( SubmissionTrustPolicy::trusts( $user_id, true ) );
	}

	/** A team role stripped of its events capability must not count as staff. */
	public function test_role_name_alone_grants_nothing(): void {
		$user_id = $this->create_user( 'extra_chill_team' );
		$this->assertContains( 'extra_chill_team', get_userdata( $user_id )->roles );
		add_filter(
			'user_has_cap',
			static function ( array $caps ): array {
				unset( $caps['access_events_admin'] );
				return $caps;
			},
			PHP_INT_MAX
		);
		$this->assertFalse( SubmissionTrustPolicy::isStaff( $user_id ) );
		$this->assertFalse( SubmissionTrustPolicy::trusts( $user_id, true ) );
	}

	public function test_prior_publication_does_not_make_staff(): void {
		$user_id = $this->create_user();
		$this->submit_event( $user_id );
		$this->assertFalse( SubmissionTrustPolicy::isStaff( $user_id ) );
	}

	/** Neither someone else's published event nor the user's own pending one earns trust. */
	public function test_unknown_submitter_is_not_trusted(): void {
		$user_id = $this->create_user();
		$this->submit_event( $this->create_user() );
		$this->submit_event( $user_id, 'pending' );
		$this->assertFalse( SubmissionTrustPolicy::trusts( $user_id, true ) );
	}

	public function test_anonymous_email_match_does_not_supply_account_trust(): void {
		$user_id = $this->create_user();
		$this->submit_event( $user_id );
		$this->assertFalse( SubmissionTrustPolicy::trusts( $user_id, false ) );
	}

	public function test_unclaimed_account_is_not_trusted_even_with_prior_publication(): void {
		$user_id = $this->create_user();
		update_user_meta( $user_id, 'ec_unclaimed', '1' );
		$this->submit_event( $user_id );
		$this->assertFalse( SubmissionTrustPolicy::trusts( $user_id, true ) );
	}
}
