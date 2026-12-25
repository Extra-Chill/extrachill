<?php
/**
 * `wp extrachill users claims` over real venue claims and the network's real cross-site dispatch (extrachill#2291).
 *
 * The artist platform runs only on the artist site and is not loaded here, so its claim abilities
 * are registered with its own input schemas and REST methods, and answer from this test's records.
 *
 * @package ExtraChill\CLI
 */

namespace ExtraChill\CLI\Tests\Managed;

use ExtraChill\CLI\CommandRegistry;
use ExtraChill\CLI\Commands\Users\TeamClaimsCommand;
use ExtraChill\CLI\Tests\Support\CommandTestCase;
use ExtraChill\Users\Teams\TeamOnboardingRepository;
use ExtraChillEvents\Core\VenueOnboardingAdapter;
use ExtraChillEvents\Tests\Support\EventsSiteFixtures;

require_once dirname( __DIR__ ) . '/support/CommandTestCase.php';
require_once WP_PLUGIN_DIR . '/extrachill-events/tests/Support/EventsSiteFixtures.php';

final class TeamClaimsCommandTest extends CommandTestCase {
	use EventsSiteFixtures {
		set_up as private enter_events_site;
	}

	private const UNVERIFIED   = "Not verified by link. Check for an Instagram DM from the band's real account, or confirm with someone who knows them.";
	private const ARTIST_CLAIM = 900007;
	private const NO_CLAIM     = 900404;

	/** The artist site's pending claim. */
	private array $artist_claim;

	/** What the artist site answers a review or recheck with. */
	private $artist_answer;

	/** @var array[] Claim abilities that ran: site, name and input. */
	private array $calls = array();

	private TeamOnboardingRepository $venue_claims;

	/** Pending venue claim. */
	private array $pending;

	/** Rejected venue claim. */
	private array $rejected;

	protected static function network_site_keys(): array {
		return array( 'events', 'artist' );
	}

	/** Install the claims table outside the per-test transaction. */
	public static function wpSetUpBeforeClass(): void {
		extrachill_users_install_teams_table();
	}

	/** A reviewer on the main site, with one pending claim per type and one rejected venue claim. */
	public function set_up(): void {
		$this->enter_events_site();
		add_filter( 'pre_wp_mail', '__return_true' );
		ec_users_register_team_role(); // The Users plugin adds the role on a site's first request.
		$reviewer = $this->create_staff_user();
		$claimant = $this->create_user( 'subscriber', 'riley@example.org' );

		$this->venue_claims = new TeamOnboardingRepository( new VenueOnboardingAdapter() );
		$this->pending      = $this->venue_claims->submit_claim( $claimant, $this->create_term( 'venue', 'The Room' ) );
		$old                = $this->venue_claims->submit_claim( $claimant, $this->create_term( 'venue', 'Old Room' ) );
		$this->rejected     = $this->venue_claims->review_claim( $reviewer, $old['id'], 'rejected', $old['version'] );
		$this->register_artist_claims();

		switch_to_blog( (int) ec_get_blog_id( 'main' ) );
		wp_set_current_user( $reviewer );
		$this->calls = array();
		add_action(
			'wp_before_execute_ability',
			function ( $name, $input ): void {
				if ( preg_match( '#^extrachill/(list|review|recheck)-(artist|venue)-claim#', $name ) ) {
					$this->calls[] = array( get_current_blog_id(), $name, $input );
				}
			},
			10,
			2
		);
	}

	private function register_artist_claims(): void {
		$id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		$this->artist_claim  = array(
			'id'             => self::ARTIST_CLAIM,
			'claim_type'     => 'artist',
			'team_name'      => 'The Fakes',
			'claimant_name'  => 'Casey',
			'claimant_email' => 'casey@example.org',
			'evidence_url'   => 'https://thefakes.example',
			'status'         => 'pending',
			'version'        => 3,
			'created_at'     => '2026-11-15 12:00:00',
		);
		$this->artist_answer = array( 'status' => 'approved' );

		$status   = array(
			'type' => 'string',
			'enum' => TeamOnboardingRepository::claim_statuses(),
		);
		$review   = array(
			'claim_id'         => $id,
			'decision'         => array(
				'type' => 'string',
				'enum' => array( 'approved', 'rejected' ),
			),
			'expected_version' => $id,
			'artist_id'        => $id,
			'reason'           => array(
				'type'      => 'string',
				'maxLength' => 1000,
			),
		);
		$answer   = fn() => $this->artist_answer;
		$filtered = fn( $input ) => $this->artist_claim['status'] === ( $input['status'] ?? $this->artist_claim['status'] ) ? array( $this->artist_claim ) : array();
		$this->register_artist_ability( 'list-artist-claims', array( 'status' => $status ), array(), $filtered, array( false, true ) );
		$this->register_artist_ability( 'review-artist-claim', $review, array( 'claim_id', 'decision', 'expected_version' ), $answer, array( true, false ) );
		$this->register_artist_ability( 'recheck-artist-claim-evidence', array( 'claim_id' => $id ), array( 'claim_id' ), $answer, array( false, false ) );
	}

	/** Register an artist site ability. Its hints are destructive and readonly, which decide its REST method. */
	private function register_artist_ability( string $name, array $properties, array $required, callable $callback, array $hints ): void {
		$this->replace_ability(
			"extrachill/{$name}",
			$callback,
			array(
				'input_schema' => array(
					'type'                 => 'object',
					'properties'           => $properties,
					'required'             => $required,
					'additionalProperties' => false,
				),
				'meta'         => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'destructive' => $hints[0],
						'idempotent'  => true,
						'readonly'    => $hints[1],
					),
				),
			)
		);
	}

	private function claims( string $subcommand, array $args = array(), array $flags = array() ): callable {
		return static fn() => ( new TeamClaimsCommand() )->$subcommand( array_map( 'strval', $args ), $flags );
	}

	/** The listed artist claim. */
	private function listed_artist(): array {
		$this->run_cli( $this->claims( 'list_', array(), array( 'type' => 'artist' ) ) );
		return $this->cli->tables()[0][0];
	}

	private function venue_status( int $claim_id ): string {
		return (string) $this->venue_claim( $claim_id )['status'];
	}

	private function venue_claim( int $claim_id ): array {
		return ec_with_blog( (int) ec_get_blog_id( 'events' ), fn() => $this->venue_claims->get_claim( get_current_user_id(), $claim_id ) );
	}

	public function test_command_is_registered(): void {
		$this->assertSame( TeamClaimsCommand::class, CommandRegistry::map()['extrachill users claims'] );
	}

	public function test_list_reads_pending_claims_of_both_types_on_their_owner_sites(): void {
		$this->run_cli( $this->claims( 'list_' ) );

		$this->assertSame(
			array(
				array( (int) ec_get_blog_id( 'artist' ), 'extrachill/list-artist-claims', array( 'status' => 'pending' ) ),
				array( (int) ec_get_blog_id( 'events' ), 'extrachill/list-venue-claims', array( 'status' => 'pending' ) ),
			),
			$this->calls
		);
		list( $artist, $venue ) = $this->cli->tables()[0];
		$this->assertSame( array( (string) self::ARTIST_CLAIM, 'artist', 'casey@example.org', 'https://thefakes.example' ), array( $artist['id'], $artist['type'], $artist['claimant_email'], $artist['evidence_url'] ) );
		$this->assertSame( array( (string) $this->pending['id'], 'venue', 'The Room', 'riley@example.org' ), array( $venue['id'], $venue['type'], $venue['name'], $venue['claimant_email'] ) );
		$this->assertCount( 2, $this->cli->tables()[0] );
	}

	public function test_list_says_how_to_verify_artists_without_signals_only(): void {
		$this->run_cli( $this->claims( 'list_' ) );

		list( $artist, $venue ) = $this->cli->tables()[0];
		$this->assertSame( array( self::UNVERIFIED, '' ), array( $artist['signals'], $artist['known_instagram'] ) );
		$this->assertSame( array( '', '' ), array( $venue['signals'], $venue['known_instagram'] ) );
	}

	public function test_list_prints_matched_signals_and_the_known_instagram(): void {
		$this->artist_claim['evidence_signals']    = array(
			'email_domain_matches_url' => true,
			'slug_in_url'              => false,
			'email_on_evidence_page'   => true,
		);
		$this->artist_claim['known_instagram_url'] = 'https://www.instagram.com/thefakes/';

		$listed = $this->listed_artist();

		$this->assertSame( 'Email domain matches URL · Claimant email appears on evidence page', $listed['signals'] );
		$this->assertSame( 'https://www.instagram.com/thefakes/', $listed['known_instagram'] );
	}

	public function test_list_says_how_to_verify_when_no_signal_matched(): void {
		$this->artist_claim['evidence_signals'] = array(
			'email_domain_matches_url' => false,
			'slug_in_url'              => false,
		);

		$this->assertSame( self::UNVERIFIED, $this->listed_artist()['signals'] );
	}

	public function test_list_filters_by_type_and_status(): void {
		$flags = array(
			'type'   => 'venue',
			'status' => 'rejected',
			'format' => 'json',
		);

		$this->run_cli( $this->claims( 'list_', array(), $flags ) );

		$this->assertSame( array( array( (int) ec_get_blog_id( 'events' ), 'extrachill/list-venue-claims', array( 'status' => 'rejected' ) ) ), $this->calls );
		$this->assertSame( array( $this->rejected['id'] ), array_column( $this->cli->json(), 'id' ) );
	}

	public function test_list_rejects_unknown_types(): void {
		$this->assertStringContainsString( 'Unknown --type', $this->command_error( $this->claims( 'list_', array(), array( 'type' => 'shop' ) ) ) );
	}

	public function test_approve_reviews_an_artist_claim_at_its_current_version(): void {
		$this->run_cli( $this->claims( 'approve', array( self::ARTIST_CLAIM ) ) );

		$input = array(
			'claim_id'         => self::ARTIST_CLAIM,
			'decision'         => 'approved',
			'expected_version' => 3,
		);
		$this->assertSame( array( (int) ec_get_blog_id( 'artist' ), 'extrachill/review-artist-claim', $input ), end( $this->calls ) );
		$this->assertSame( array( 'Success: Claim ' . self::ARTIST_CLAIM . ' approved (artist: The Fakes).' ), $this->cli->output );
	}

	public function test_reject_stores_the_trimmed_reason_on_a_venue_claim(): void {
		$claim_id = (int) $this->pending['id'];

		$this->run_cli( $this->claims( 'reject', array( $claim_id ), array( 'reason' => '  No proof of ownership. ' ) ) );

		$input = array(
			'claim_id'         => $claim_id,
			'decision'         => 'rejected',
			'expected_version' => (int) $this->pending['version'],
			'reason'           => 'No proof of ownership.',
		);
		$this->assertSame( array( (int) ec_get_blog_id( 'events' ), 'extrachill/review-venue-claim', $input ), end( $this->calls ) );
		$this->assertSame( 'rejected', $this->venue_status( $claim_id ) );
		$this->assertSame( 'No proof of ownership.', $this->venue_claim( $claim_id )['review_reason'] );
	}

	public function test_recheck_reports_whether_the_email_is_on_the_page(): void {
		$this->artist_answer = array(
			'evidence_url'         => 'https://thefakes.example',
			'evidence_signals'     => array( 'email_on_evidence_page' => true ),
			'evidence_check_error' => '',
		);

		$this->run_cli( $this->claims( 'recheck', array( self::ARTIST_CLAIM ) ) );

		$this->assertSame( array( array( (int) ec_get_blog_id( 'artist' ), 'extrachill/recheck-artist-claim-evidence', array( 'claim_id' => self::ARTIST_CLAIM ) ) ), $this->calls );
		$this->assertSame( array( 'Success: Claim ' . self::ARTIST_CLAIM . ': claimant email on https://thefakes.example: yes.' ), $this->cli->output );
	}

	public function test_recheck_shows_a_failed_fetch(): void {
		$this->artist_answer = array(
			'evidence_url'         => 'https://thefakes.example',
			'evidence_check_error' => 'http_status_404',
		);

		$this->assertStringContainsString( 'http_status_404', $this->command_error( $this->claims( 'recheck', array( self::ARTIST_CLAIM ) ) ) );
	}

	public function test_a_positive_claim_id_is_required(): void {
		$this->assertStringContainsString( 'positive claim ID', $this->command_error( $this->claims( 'recheck', array( 0 ) ) ) );
		$this->assertStringContainsString( 'positive claim ID', $this->command_error( $this->claims( 'reject', array( 0 ) ) ) );
		$this->assertSame( array(), $this->calls );
	}

	public function test_only_pending_claims_are_reviewed(): void {
		$this->assertStringContainsString( 'not pending', $this->command_error( $this->claims( 'approve', array( $this->rejected['id'] ) ) ) );
		$this->assertStringContainsString( 'not pending', $this->command_error( $this->claims( 'approve', array( self::NO_CLAIM ) ) ) );
		$this->assertSame( array( 'extrachill/list-artist-claims', 'extrachill/list-venue-claims' ), array_values( array_unique( array_column( $this->calls, 1 ) ) ) );
	}

	public function test_owner_errors_are_shown(): void {
		$this->artist_answer = new \WP_Error( 'conflict', 'The claim changed.', array( 'status' => 409 ) );
		$this->assertSame( 'The claim changed.', $this->command_error( $this->claims( 'approve', array( self::ARTIST_CLAIM ) ) ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertStringStartsWith( 'venue claims: ', $this->command_error( $this->claims( 'list_', array(), array( 'type' => 'venue' ) ) ) );
	}

	public function test_a_reviewer_must_be_signed_in(): void {
		wp_set_current_user( 0 );

		$this->assertStringContainsString( '--user=', $this->command_error( $this->claims( 'list_' ) ) );
	}
}
