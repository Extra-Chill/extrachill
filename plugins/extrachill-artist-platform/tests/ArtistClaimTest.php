<?php
/**
 * Claim-this-artist: adapter authorization, review, binding and funnel events.
 */

require_once __DIR__ . '/support/base-test-case.php';

final class ArtistClaimTest extends EC_Artist_Platform_TestCase {
	private const UNVERIFIED = "Not verified by link. Check for an Instagram DM from the band's real account, or confirm with someone who knows them.";

	/** @var int[] Events term IDs created by a test. */
	private $events_terms = array();

	/** @var int[] Main-site artist term IDs created by a test. */
	private $main_terms = array();

	/** @var int[] Artist profiles created by a test. */
	private $profiles = array();

	/** @var array[] Funnel events captured by the analytics test double. */
	private $events = array();

	/** @var string[] Evidence page URLs requested. */
	private $fetched = array();

	/** @var array|WP_Error Response to every evidence page request. */
	private $page;

	/** @var array[] Queued claim emails. */
	private $mail = array();

	/** Answer every outbound request with the test's evidence page. */
	public function serve_evidence_page( $preempt, $args, $url ) {
		$this->fetched[] = $url;
		return $this->page;
	}

	/** An HTTP response in the WordPress shape. */
	private function page( string $body, int $status = 200 ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	protected function setUp(): void {
		parent::setUp();
		$this->fetched = array();
		$this->mail    = array();
		$this->page    = $this->page( '<p>Nothing here.</p>' );
		add_filter( 'pre_http_request', array( $this, 'serve_evidence_page' ), 10, 3 );
		$mail = &$this->mail;
		if ( function_exists( 'extrachill_users_install_teams_table' ) ) {
			extrachill_users_install_teams_table();
		}
		$this->events = array();
		$events       = &$this->events;
		$this->ec_register_test_ability(
			'extrachill/track-analytics-event',
			array(
				'label'               => 'Test analytics event sink',
				'description'         => 'Test double registered in the real abilities registry.',
				'category'            => 'extrachill-artist-platform',
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => array( 'type' => 'integer' ),
				'execute_callback'    => static function ( $input ) use ( &$events ) {
					$events[] = $input;
					return 1;
				},
				'permission_callback' => '__return_true',
			)
		);
		// Claim submit and review queue notifications through the network mailer.
		$this->ec_register_test_ability(
			'datamachine/send-email-queued',
			array(
				'label'               => 'Test queued email',
				'description'         => 'Accepts claim notifications without sending mail.',
				'category'            => 'extrachill-artist-platform',
				'input_schema'        => array( 'type' => 'object' ),
				'execute_callback'    => static function ( $input ) use ( &$mail ) {
					$mail[] = $input;
					return array( 'success' => true );
				},
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * The claim lifecycle commits its own transactions, which also commits the
	 * WP test transaction, so remove every fixture it may have persisted.
	 */
	protected function tearDown(): void {
		global $wpdb;
		remove_filter( 'pre_http_request', array( $this, 'serve_evidence_page' ), 10 );
		$repository = '\ExtraChill\Users\Teams\TeamMembershipRepository';
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE team_type = %s', $repository::claims_table(), EC_ARTIST_CLAIM_TEAM_TYPE ) );
		foreach ( $this->profiles as $profile ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE team_type = %s AND team_id = %d', $repository::table(), 'artist', $profile ) );
			switch_to_blog( $this->artist_blog_id() );
			wp_delete_post( $profile, true );
			restore_current_blog();
		}
		switch_to_blog( $this->main_blog_id() );
		foreach ( $this->main_terms as $term ) {
			wp_delete_term( $term, 'artist' );
		}
		restore_current_blog();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		foreach ( $this->events_terms as $term ) {
			wp_delete_term( $term, 'artist' );
		}
		restore_current_blog();
		$this->events_terms = array();
		$this->main_terms   = array();
		$this->profiles     = array();
		$registry           = WP_Abilities_Registry::get_instance();
		if ( $registry->is_registered( 'extrachill/track-analytics-event' ) ) {
			$registry->unregister( 'extrachill/track-analytics-event' );
		}
		$registry = WP_Abilities_Registry::get_instance();
		if ( $registry->is_registered( 'datamachine/send-email-queued' ) ) {
			$registry->unregister( 'datamachine/send-email-queued' );
		}
		parent::tearDown();

		// A review commits the notice its claim queued, so remove it after the rollback and commit that.
		wp_cache_flush();
		switch_to_blog( $this->main_blog_id() );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( EC_USERS_TEAM_DISPATCH_JOB_PREFIX ) . '%' ) );
		wp_unschedule_hook( EC_USERS_TEAM_DISPATCH_HOOK );
		restore_current_blog();
		self::commit_transaction();
	}

	/** Claim notices queued for the team, oldest first. */
	private function claim_notices(): array {
		global $wpdb;
		$options = $wpdb->get_blog_prefix( $this->main_blog_id() ) . 'options';
		$jobs    = $wpdb->get_col( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id', $options, $wpdb->esc_like( EC_USERS_TEAM_DISPATCH_JOB_PREFIX ) . '%' ) );
		return array_map( static fn( string $job ): array => json_decode( $job, true ), $jobs );
	}

	private function events_term( string $name ): int {
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		try {
			$created = wp_insert_term( $name, 'artist' );
		} finally {
			restore_current_blog();
		}
		$this->assertIsArray( $created );
		$this->events_terms[] = (int) $created['term_id'];
		return (int) $created['term_id'];
	}

	/** A published profile reciprocally bound to a main term, managed by $owner. */
	private function bound_profile( string $slug, int $owner ): array {
		$profile = $this->create_artist_profile( ucwords( str_replace( '-', ' ', $slug ) ), array( 'post_name' => $slug ) );
		$term    = $this->create_artist_term( $slug, $profile );
		switch_to_blog( $this->artist_blog_id() );
		update_post_meta( $profile, '_artist_term_id', $term );
		restore_current_blog();
		$this->create_artist_membership( $owner, $profile );
		$this->profiles[]   = $profile;
		$this->main_terms[] = $term;
		return array(
			'profile' => $profile,
			'term'    => $term,
		);
	}

	private function event_types(): array {
		return array_map(
			static function ( $event ) {
				return $event['event_type'];
			},
			$this->events
		);
	}

	public function test_adapter_is_claims_only_and_never_grants_management(): void {
		$adapter = new \ExtraChillArtistPlatform\ArtistClaimAdapter();
		$admin   = $this->create_admin_user();
		$term    = $this->events_term( 'Adapter Artist' );

		$this->assertSame( 'events_artist', $adapter->team_type() );
		$this->assertSame( array( 'claims' ), $adapter->operations() );
		$this->assertInstanceOf( \ExtraChill\Users\Teams\TeamClaimResolver::class, $adapter );
		$this->assertTrue( $adapter->check_team( $term, false ) );
		$this->assertSame( 'invalid_artist_claim_term', $adapter->check_team( 987654321, false )->get_error_code() );
		$this->assertSame( 'artist_action_forbidden', $adapter->authorize( $admin, $term )->get_error_code() );
		$this->assertSame( 'artist_action_forbidden', $adapter->authorize_locked( $admin, $term, array() )->get_error_code() );
		$this->assertSame( array(), $adapter->claim_members( $term ) );
		$this->assertNull( \ExtraChill\Users\Teams\TeamOnboardingAdapters::get( 'events_artist' ), 'The claim anchor is not a membership team type.' );
	}

	public function test_submit_creates_pending_claim_that_grants_nothing(): void {
		$claimant = (int) self::factory()->user->create();
		$term     = $this->events_term( 'Pending Artist' );

		$this->assertSame( 'artist_claim_login_required', ec_artist_claim_submit( 0, $term )->get_error_code() );

		$claim = ec_artist_claim_submit( $claimant, $term, 'https://pendingartist.example/' );
		$this->assertIsArray( $claim );
		$this->assertSame( 'pending', $claim['status'] );
		$this->assertSame( $term, $claim['artist_term_id'] );
		$this->assertSame( $claimant, $claim['claimant_user_id'] );
		$this->assertSame( array(), ec_get_artists_for_user( $claimant ) );
		$this->assertSame( 0, ec_artist_claim_term_state( $term )['artist_id'] );

		$again = ec_artist_claim_submit( $claimant, $term );
		$this->assertSame( $claim['id'], $again['id'], 'A repeat submission returns the pending claim.' );
		$this->assertSame( array( 'artist_claim_submitted' ), $this->event_types(), 'A repeat submission is not a new funnel step.' );
		$this->assertSame(
			array(
				'user_id'        => $claimant,
				'artist_term_id' => $term,
				'claim_id'       => $claim['id'],
			),
			$this->events[0]['event_data']
		);

		$this->assertSame( 'invalid_artist_claim_evidence', ec_artist_claim_submit( $claimant, $term, 'not a url' )->get_error_code() );
	}

	public function test_claim_on_artist_bound_to_another_profile_is_rejected(): void {
		$owner    = (int) self::factory()->user->create();
		$claimant = (int) self::factory()->user->create();
		$bound    = $this->bound_profile( 'taken-artist', $owner );
		$term     = $this->events_term( 'Taken Artist' );

		$this->assertSame( $bound['term'], ec_artist_claim_term_state( $term )['canonical_term_id'] );
		$this->assertSame( $bound['profile'], ec_artist_claim_term_state( $term )['artist_id'] );

		$submitted = ec_artist_claim_submit( $claimant, $term );
		$this->assertInstanceOf( WP_Error::class, $submitted );
		$this->assertSame( 'artist_claim_already_bound', $submitted->get_error_code() );
		$this->assertSame( 409, $submitted->get_error_data()['status'] );

		$bind = ec_artist_claim_bind(
			array(
				'team_id'          => $term,
				'claimant_user_id' => $claimant,
			)
		);
		$this->assertSame( 'artist_claim_already_bound', $bind->get_error_code() );
		$this->assertFalse( ec_can_manage_artist( $claimant, $bound['profile'] ) );

		$member = ec_artist_claim_submit( $owner, $term );
		$this->assertSame( 'artist_claim_membership_exists', $member->get_error_code(), 'Existing members are told so instead of filing a claim.' );
		$this->assertSame( array(), $this->event_types() );
	}

	/** The Events site reads claim state through this public readonly ability (extrachill#2334). */
	public function test_term_state_ability_is_public_readonly_and_reports_binding(): void {
		$ability = wp_get_ability( 'extrachill/get-artist-claim-term-state' );
		$this->assertInstanceOf( WP_Ability::class, $ability );
		$meta = $ability->get_meta();
		$this->assertTrue( $meta['show_in_rest'] );
		$this->assertTrue( $meta['annotations']['readonly'], 'Readonly abilities run over GET across sites.' );
		$this->assertFalse( $meta['annotations']['destructive'] );
		$this->assertSame( array( 'artist_term_id' ), $ability->get_input_schema()['required'] );
		$this->assertSame( array( 'canonical_term_id', 'artist_id' ), array_keys( $ability->get_output_schema()['properties'] ) );

		$unclaimed = $this->events_term( 'Open Artist' );
		wp_set_current_user( 0 );
		$this->assertTrue( $ability->check_permissions( array( 'artist_term_id' => $unclaimed ) ), 'Anonymous page renders read the state.' );
		$this->assertSame(
			array(
				'canonical_term_id' => 0,
				'artist_id'         => 0,
			),
			$ability->execute( array( 'artist_term_id' => $unclaimed ) )
		);

		$bound = $this->bound_profile( 'state-artist', (int) self::factory()->user->create() );
		$term  = $this->events_term( 'State Artist' );
		$this->assertSame(
			array(
				'canonical_term_id' => $bound['term'],
				'artist_id'         => $bound['profile'],
			),
			$ability->execute( array( 'artist_term_id' => $term ) )
		);
	}

	/** A user holding only the team claim review capability. */
	private function create_claim_reviewer(): int {
		$user_id = (int) self::factory()->user->create();
		get_userdata( $user_id )->add_cap( 'review_team_claims' );
		return $user_id;
	}

	public function test_review_and_list_key_on_the_team_claims_capability(): void {
		$admin    = $this->create_admin_user();
		$reviewer = $this->create_claim_reviewer();
		$claimant = (int) self::factory()->user->create();
		$term     = $this->events_term( 'Capability Artist' );
		$claim    = ec_artist_claim_submit( $claimant, $term );

		$this->assertSame( 'artist_action_forbidden', ec_artist_claim_review( $admin, $claim['id'], 'rejected', $claim['version'] )->get_error_code(), 'manage_options alone no longer reviews claims.' );
		wp_set_current_user( $admin );
		$this->assertNotTrue( wp_get_ability( 'extrachill/list-artist-claims' )->check_permissions( array() ) );
		wp_set_current_user( $reviewer );
		$this->assertTrue( wp_get_ability( 'extrachill/list-artist-claims' )->check_permissions( array() ) );
		$this->assertTrue(
			wp_get_ability( 'extrachill/review-artist-claim' )->check_permissions(
				array(
					'claim_id'         => $claim['id'],
					'decision'         => 'rejected',
					'expected_version' => $claim['version'],
					'reason'           => 'Not enough evidence.',
				)
			)
		);
		wp_set_current_user( 0 );

		$rows = ec_artist_claim_list( $reviewer, 'pending' );
		$row  = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $claim ) {
					return $row['id'] === $claim['id'];
				}
			)
		)[0];
		$this->assertSame( 'Capability Artist', $row['team_name'] );
		$this->assertSame( get_userdata( $claimant )->user_email, $row['claimant_email'] );
		$this->assertStringContainsString( 'claim=' . $claim['id'], $row['review_url'] );

		$rejected = ec_artist_claim_review( $reviewer, $claim['id'], 'rejected', $claim['version'], 0, 'Not enough evidence.' );
		$this->assertSame( 'rejected', $rejected['status'] );
		$this->assertSame( 'Not enough evidence.', $rejected['review_reason'] );
	}

	public function test_adapter_supplies_artist_claim_copy(): void {
		$adapter  = new \ExtraChillArtistPlatform\ArtistClaimAdapter();
		$term     = $this->events_term( 'Copy Artist' );
		$claim    = array(
			'id'               => 1,
			'team_id'          => $term,
			'claimant_user_id' => 1,
			'status'           => 'rejected',
		);
		$subject  = $adapter->claim_subject( $claim );
		$rejected = $adapter->claim_decision_email( $claim, 'Reason.' );
		$approved = $adapter->claim_decision_email( array_merge( $claim, array( 'status' => 'approved' ) ), '' );

		$this->assertInstanceOf( \ExtraChill\Users\Teams\TeamClaimMessages::class, $adapter );
		$this->assertSame( 'Copy Artist', $subject['name'] );
		$this->assertSame( ec_artist_claim_term_url( $term ), $subject['url'] );
		$this->assertStringContainsString( 'not approved', $rejected['subject'] );
		$this->assertSame( '', $rejected['cta_url'] );
		$this->assertStringContainsString( 'Copy Artist', $approved['subject'] );
		$this->assertStringContainsString( 'manage-artist', $approved['cta_url'] );
		$this->assertStringEndsWith( 'manage-artist/', $approved['cta_url'], 'No profile is bound yet: the bare manager.' );
		$this->assertSame( 'Extra Chill Community', $approved['from_name'] );
	}

	public function test_approval_email_deep_links_the_manager_for_the_claimed_profile(): void {
		$owner = (int) self::factory()->user->create();
		$bound = $this->bound_profile( 'deep-link-artist', $owner );
		$term  = $this->events_term( 'Deep Link Artist' );
		$this->assertSame( $bound['profile'], ec_artist_claim_term_state( $term )['artist_id'] );

		$email = ( new \ExtraChillArtistPlatform\ArtistClaimAdapter() )->claim_decision_email(
			array(
				'id'               => 1,
				'team_id'          => $term,
				'claimant_user_id' => $owner,
				'status'           => 'approved',
			),
			''
		);

		$this->assertSame( extrachill_artist_platform_manager_url( $bound['profile'] ), $email['cta_url'] );
		$this->assertStringContainsString( 'manage-artist/?artist_id=' . $bound['profile'], $email['cta_url'] );
		$this->assertSame( $email['cta_url'], extrachill_artist_platform_manager_url_for_events_term( $term ) );
	}

	private function decision_email( int $term, string $status ): array {
		return ( new \ExtraChillArtistPlatform\ArtistClaimAdapter() )->claim_decision_email(
			array(
				'id'               => 1,
				'team_id'          => $term,
				'claimant_user_id' => 1,
				'status'           => $status,
			),
			''
		);
	}

	public function test_approval_email_lists_the_tools_and_omits_an_unknown_city(): void {
		$term  = $this->events_term( 'Playbill Artist' );
		$email = $this->decision_email( $term, 'approved' );

		$this->assertSame(
			array( 'List your shows on Extra Chill', 'Link page with fan email signups', 'Merch shop', 'Artist profile' ),
			array_column( $email['sections'], 'heading' )
		);
		$this->assertSame( 'You now manage Playbill Artist on Extra Chill. Here is what you can do:', $email['intro'] );
		$this->assertSame( ec_artist_claim_term_url( $term ), $email['sections'][0]['link_url'] );
		$this->assertSame( 'https://extrachill.link/gavin-hamilton', $email['sections'][1]['link_url'] );
		$this->assertSame( untrailingslashit( ec_get_site_url( 'artist' ) ) . '/tour', $email['secondary_url'] );
		$this->assertSame( 'See how it all works', $email['secondary_label'] );
	}

	public function test_approval_email_names_the_most_frequent_show_city(): void {
		$term = $this->events_term( 'City Artist' );
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		try {
			$country = wp_insert_term( 'Playbill United States', 'location' );
			$state   = wp_insert_term( 'South Carolina', 'location', array( 'parent' => (int) $country['term_id'] ) );
			$cities  = array();
			foreach ( array( 'Playbill Columbia', 'Playbill Charleston' ) as $name ) {
				$city     = wp_insert_term( $name, 'location', array( 'parent' => (int) $state['term_id'] ) );
				$cities[] = (int) $city['term_id'];
			}
			foreach ( array( $cities[0], $cities[1], $cities[1] ) as $city ) {
				$event = self::factory()->post->create(
					array(
						'post_type'   => 'data_machine_events',
						'post_status' => 'publish',
					)
				);
				wp_set_object_terms( $event, array( $term ), 'artist' );
				wp_set_object_terms( $event, array( (int) $state['term_id'], $city ), 'location' );
			}
		} finally {
			restore_current_blog();
		}

		$headings = array_column( $this->decision_email( $term, 'approved' )['sections'], 'heading' );
		$this->assertSame( 'Your shows on the Playbill Charleston, SC calendar', $headings[1] );
		$this->assertCount( 5, $headings );
	}

	public function test_rejection_email_copy_is_unchanged(): void {
		$this->assertSame(
			array(
				'subject'   => 'Your claim on Declined Artist was not approved',
				'intro'     => 'We reviewed your claim on Declined Artist and could not approve it.',
				'cta_url'   => '',
				'cta_label' => '',
				'from_name' => 'Extra Chill Community',
			),
			$this->decision_email( $this->events_term( 'Declined Artist' ), 'rejected' )
		);
	}

	public function test_review_and_list_refuse_claimants(): void {
		$claimant = (int) self::factory()->user->create();
		$other    = (int) self::factory()->user->create();
		$term     = $this->events_term( 'Review Artist' );
		$claim    = ec_artist_claim_submit( $claimant, $term );

		$this->assertSame( 'artist_action_forbidden', ec_artist_claim_review( $claimant, $claim['id'], 'approved', $claim['version'] )->get_error_code() );
		$this->assertSame( 'artist_action_forbidden', ec_artist_claim_list( $claimant )->get_error_code() );
		$this->assertSame( 'artist_action_forbidden', ec_artist_claim_cancel( $other, $claim['id'], $claim['version'] )->get_error_code() );

		wp_set_current_user( $claimant );
		$this->assertNotTrue( wp_get_ability( 'extrachill/review-artist-claim' )->check_permissions( array(
			'claim_id'         => $claim['id'],
			'decision'         => 'approved',
			'expected_version' => 1,
		) ) );
		$this->assertNotTrue( wp_get_ability( 'extrachill/list-artist-claims' )->check_permissions( array() ) );
		$this->assertTrue( wp_get_ability( 'extrachill/submit-artist-claim' )->check_permissions( array( 'artist_term_id' => $term ) ) );
		wp_set_current_user( 0 );
		$this->assertNotTrue( wp_get_ability( 'extrachill/submit-artist-claim' )->check_permissions( array( 'artist_term_id' => $term ) ) );

		foreach ( array( 'submit', 'review', 'cancel' ) as $verb ) {
			$this->assertTrue( wp_get_ability( 'extrachill/' . $verb . '-artist-claim' )->get_meta()['show_in_rest'] );
		}

		$cancelled = ec_artist_claim_cancel( $claimant, $claim['id'], $claim['version'] );
		$this->assertSame( 'cancelled', $cancelled['status'] );
	}

	public function test_rejection_binds_nothing(): void {
		$admin    = $this->create_claim_reviewer();
		$claimant = (int) self::factory()->user->create();
		$term     = $this->events_term( 'Rejected Artist' );
		$claim    = ec_artist_claim_submit( $claimant, $term );

		$result = ec_artist_claim_review( $admin, $claim['id'], 'rejected', $claim['version'] );
		$this->assertSame( 'rejected', $result['status'] );
		$this->assertArrayNotHasKey( 'binding', $result );
		$this->assertSame( array(
			'canonical_term_id' => 0,
			'artist_id'         => 0,
		), ec_artist_claim_term_state( $term ) );
		$this->assertSame( array(), ec_get_artists_for_user( $claimant ) );
		$this->assertSame( array( 'artist_claim_submitted' ), $this->event_types() );
	}

	public function test_approval_binds_claimant_profile_and_is_idempotent(): void {
		$admin            = $this->create_claim_reviewer();
		$claimant         = (int) self::factory()->user->create();
		$profile          = $this->create_artist_profile( 'Approved Artist Project', array( 'post_name' => 'approved-artist-project' ) );
		$this->profiles[] = $profile;
		$this->create_artist_membership( $claimant, $profile );
		$term  = $this->events_term( 'Approved Artist' );
		$claim = ec_artist_claim_submit( $claimant, $term );
		$this->assertSame( 'pending', $claim['status'] );

		// The Events site cached the term as unclaimed; approval must drop that.
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		set_transient(
			EC_ARTIST_CLAIM_EVENTS_STATE_CACHE_PREFIX . $term,
			array(
				'canonical_term_id' => 0,
				'artist_id'         => 0,
			),
			HOUR_IN_SECONDS
		);
		restore_current_blog();

		wp_set_current_user( $admin );
		$result = ec_artist_claim_review( $admin, $claim['id'], 'approved', $claim['version'], $profile );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertSame( 'approved', $result['status'] );
		$this->assertSame( $profile, $result['binding']['artist_id'] );
		$this->assertFalse( $result['binding']['created'] );
		$this->main_terms[] = $result['binding']['artist_term_id'];

		$state = ec_artist_claim_term_state( $term );
		$this->assertSame( $profile, $state['artist_id'] );
		$this->assertSame( $result['binding']['artist_term_id'], $state['canonical_term_id'] );
		$this->assertTrue( ec_can_manage_artist( $claimant, $profile ) );
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		$cached = get_transient( EC_ARTIST_CLAIM_EVENTS_STATE_CACHE_PREFIX . $term );
		restore_current_blog();
		$this->assertFalse( $cached, 'Approval drops the Events site cached claim state.' );

		$again = ec_artist_claim_review( $admin, $claim['id'], 'approved', $claim['version'], $profile );
		$this->assertSame( 'approved', $again['status'] );
		$this->assertSame( $result['binding']['artist_term_id'], $again['binding']['artist_term_id'], 'Re-approving is a no-op.' );

		$this->assertSame( array( 'artist_claim_submitted', 'artist_claim_approved' ), $this->event_types() );
		$approved = $this->events[1];
		$this->assertSame( '', $approved['visitor_id'], 'The operator approval is never stitched to a visitor.' );
		$this->assertSame( $profile, $approved['event_data']['artist_id'] );
		$this->assertSame( $claimant, $approved['event_data']['user_id'] );

		$other = (int) self::factory()->user->create();
		$late  = ec_artist_claim_submit( $other, $term );
		$this->assertSame( 'artist_claim_already_bound', $late->get_error_code(), 'An approved artist cannot be claimed by someone else.' );
	}

	public function test_approval_rejects_profile_the_claimant_does_not_manage(): void {
		$admin            = $this->create_claim_reviewer();
		$claimant         = (int) self::factory()->user->create();
		$profile          = $this->create_artist_profile( 'Someone Elses Project' );
		$this->profiles[] = $profile;
		$term             = $this->events_term( 'Unmanaged Artist' );
		$claim            = ec_artist_claim_submit( $claimant, $term );

		$result = ec_artist_claim_review( $admin, $claim['id'], 'approved', $claim['version'], $profile );
		$this->assertSame( 'artist_claim_profile_not_managed', $result->get_error_code() );
		$this->assertSame( 'pending', ec_artist_claim_service()->get_claim( $admin, $claim['id'] )['status'], 'A failed binding leaves the claim pending.' );
	}

	public function test_resolver_refuses_approval_without_binding(): void {
		$admin    = $this->create_claim_reviewer();
		$claimant = (int) self::factory()->user->create();
		$term     = $this->events_term( 'Unbound Artist' );
		$claim    = ec_artist_claim_submit( $claimant, $term );

		// Reviewing through the generic lifecycle directly cannot skip the binding.
		$result = ec_artist_claim_service()->review_claim( $admin, $claim['id'], 'approved', $claim['version'] );
		$this->assertSame( 'artist_claim_binding_missing', $result->get_error_code() );
		$this->assertSame( 'pending', ec_artist_claim_service()->get_claim( $admin, $claim['id'] )['status'] );
	}

	public function test_evidence_signals_are_advisory(): void {
		$admin    = $this->create_claim_reviewer();
		$claimant = (int) self::factory()->user->create( array( 'user_email' => 'manager@signalartist.example' ) );
		$term     = $this->events_term( 'Signal Artist' );
		$claim    = ec_artist_claim_submit( $claimant, $term, 'https://www.signalartist.example/press' );

		$known = static function () {
			return array( 'https://signalartist.example/press/' );
		};
		add_filter( 'extrachill_artist_claim_known_urls', $known );
		try {
			$rows = ec_artist_claim_list( $admin, 'pending' );
		} finally {
			remove_filter( 'extrachill_artist_claim_known_urls', $known );
		}
		$row = array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $claim ) {
					return $row['id'] === $claim['id'];
				}
			)
		)[0];

		$this->assertSame( 'Signal Artist', $row['artist_name'] );
		$this->assertSame( 'https://www.signalartist.example/press', $row['evidence_url'] );
		$this->assertSame(
			array(
				'email_domain_matches_url' => true,
				'url_matches_known_link'   => true,
				'slug_in_url'              => true,
				'email_on_evidence_page'   => false,
			),
			$row['evidence_signals']
		);
		$this->assertSame( 'pending', $row['status'], 'Strong signals never approve a claim.' );

		$free = (int) self::factory()->user->create( array( 'user_email' => 'someone@gmail.com' ) );
		update_user_meta( $free, EC_ARTIST_CLAIM_EVIDENCE_META, array(
			1 => array(
				'url'     => 'https://gmail.com/signal-artist',
				'version' => 1,
			),
		) );
		$this->assertFalse( ec_artist_claim_evidence( array(
			'id'               => 1,
			'team_id'          => $term,
			'claimant_user_id' => $free,
		) )['signals']['email_domain_matches_url'] );
	}

	private function evidence_record( int $claimant, int $claim_id ): array {
		return get_user_meta( $claimant, EC_ARTIST_CLAIM_EVIDENCE_META, true )[ $claim_id ];
	}

	public function test_email_matcher_accepts_the_full_address_and_simple_obfuscation(): void {
		$email = 'Little.Band@gmail.com';
		foreach ( array(
			'<p>email at little.band@GMAIL.com</p>',
			'<a href="mailto:little.band@gmail.com?subject=Hi">Write</a>',
			'<a href="mailto:little.band%40gmail.com">Write</a>',
			'<p>little.band&#64;gmail&#46;com.</p>',
			'<p>little.band [at] gmail.com</p>',
			'<p>little.band(at)gmail(dot)com</p>',
			'<p>little.band&nbsp;at gmail dot com</p>',
		) as $html ) {
			$this->assertTrue( ec_artist_claim_html_has_email( $html, $email ), $html );
		}
		foreach ( array(
			'',
			'<p>other@gmail.com</p>',
			'<p>my-little.band@gmail.com</p>',
			'<p>little.band@gmail.com.example</p>',
			'<p>little.band@gmail.community</p>',
			'<p>littlexband@gmail.com</p>',
			'<p>little.band looks at gmail.com</p>',
		) as $html ) {
			$this->assertFalse( ec_artist_claim_html_has_email( $html, $email ), $html );
		}
		$this->assertFalse( ec_artist_claim_html_has_email( '<p>@gmail.com</p>', '' ) );
	}

	public function test_free_mail_claimant_on_evidence_page_is_checked_once_at_submission(): void {
		$reviewer = $this->create_claim_reviewer();
		$claimant = (int) self::factory()->user->create( array( 'user_email' => 'pageartist@gmail.com' ) );
		$term     = $this->events_term( 'Page Artist' );
		$url      = 'https://pageartist.example/';

		$this->page = $this->page( '<footer>PageArtist@gmail.com</footer>' );
		$claim      = ec_artist_claim_submit( $claimant, $term, $url );
		$this->assertSame( 'pending', $claim['status'], 'The signal never approves a claim.' );
		$this->assertSame( array( $url ), $this->fetched );
		$this->assertSame( array( 'artist_claim_submitted' ), $this->event_types() );

		$record = $this->evidence_record( $claimant, $claim['id'] );
		$this->assertTrue( $record['email_on_page'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $record['checked_at'] );
		$this->assertArrayNotHasKey( 'check_error', $record );

		$notices = $this->claim_notices();
		$this->assertCount( 1, $notices );
		foreach ( array( $notices[0]['agent_message'], $notices[0]['notice_message'] ) as $message ) {
			$this->assertStringContainsString( 'artist claim #' . $claim['id'], $message );
			$this->assertStringContainsString( 'Evidence: ' . $url, $message );
			$this->assertStringContainsString( 'Claimant email appears on evidence page', $message );
			$this->assertStringNotContainsStringIgnoringCase( 'pageartist@gmail.com', $message );
		}
		$this->assertStringContainsString( ec_artist_claim_verification_text(), $notices[0]['agent_message'] );
		$body = $this->claim_notices()[0]['email']['message'];
		$this->assertStringContainsString( 'Claimant email appears on evidence page', $body );
		$this->assertStringContainsString( 'Claim #' . $claim['id'], $body );
		$this->assertStringNotContainsString( 'Email domain matches URL', $body, 'Signals that did not match are not listed.' );
		$this->assertStringNotContainsString( 'Not verified by link.', $body );

		$this->page = new WP_Error( 'http_request_failed', 'Must not be fetched again.' );
		ec_artist_claim_submit( $claimant, $term, $url );
		ec_artist_claim_submit( $claimant, $term );
		$signals = ec_artist_claim_evidence(
			array(
				'id'               => $claim['id'],
				'team_id'          => $term,
				'claimant_user_id' => $claimant,
			)
		)['signals'];
		$this->assertTrue( $signals['email_on_evidence_page'] );
		$this->assertFalse( $signals['email_domain_matches_url'], 'Free mail still never counts as a domain match.' );
		$this->assertIsArray( ec_artist_claim_list( $reviewer, 'pending' ) );
		$this->assertCount( 1, $this->fetched, 'Repeat submissions and reads make no network call.' );

		$this->page = $this->page( '<p>No contact.</p>' );
		ec_artist_claim_submit( $claimant, $term, 'https://pageartist.example/other' );
		$this->assertCount( 2, $this->fetched, 'New evidence is checked.' );
		$this->assertFalse( $this->evidence_record( $claimant, $claim['id'] )['email_on_page'] );
	}

	public function test_claim_without_evidence_or_without_a_match_has_no_signal(): void {
		$claimant = (int) self::factory()->user->create( array( 'user_email' => 'absent@gmail.com' ) );
		$bare     = ec_artist_claim_submit( $claimant, $this->events_term( 'Bare Artist' ) );
		$this->assertSame( array(), $this->fetched );
		$this->assertArrayNotHasKey( 'checked_at', $this->evidence_record( $claimant, $bare['id'] ) );
		$this->assertStringContainsString( esc_html( self::UNVERIFIED ), $this->claim_notices()[0]['email']['message'] );
		$this->assertStringNotContainsString( 'Instagram we have on file', $this->claim_notices()[0]['email']['message'] );

		$claim = ec_artist_claim_submit( $claimant, $this->events_term( 'Absent Artist' ), 'https://elsewhere.example/' );
		$this->assertStringContainsString( esc_html( self::UNVERIFIED ), $this->claim_notices()[1]['email']['message'] );
		$this->assertStringNotContainsString( 'Signals', $this->claim_notices()[1]['email']['message'] );
		$record = $this->evidence_record( $claimant, $claim['id'] );
		$this->assertFalse( $record['email_on_page'] );
		$this->assertArrayNotHasKey( 'check_error', $record );
	}

	public function test_known_instagram_is_shown_only_when_the_claimant_did_not_supply_it(): void {
		$reviewer = $this->create_claim_reviewer();
		$claimant = (int) self::factory()->user->create();
		$other    = (int) self::factory()->user->create();
		$term     = $this->events_term( 'Handle Artist' );
		$url      = 'https://www.instagram.com/handle.artist/';
		$this->assertSame( '', ec_artist_claim_known_instagram_url( $term, $claimant ) );

		// The contract call above loaded the submissions table class.
		$table = '\ExtraChillEvents\Core\ArtistUrlSubmissionsTable';
		$table::create_table();
		switch_to_blog( (int) ec_get_blog_id( 'events' ) );
		update_term_meta( $term, 'instagram', '@Handle.Artist' );
		restore_current_blog();
		$source = array(
			'user_id'  => $claimant,
			'url'      => 'https://instagram.com/Handle.Artist?igsh=1',
			'url_hash' => hash( 'sha256', 'handle-artist' ),
		);
		$row    = $table::insert( $source );
		$this->assertIsInt( $row );

		$claim = ec_artist_claim_submit( $claimant, $term, $url );
		$this->assertStringContainsString( 'Instagram we have on file: <a href="' . $url . '">', $this->claim_notices()[0]['email']['message'] );
		$listed = array_column( ec_artist_claim_list( $reviewer, 'pending' ), null, 'id' )[ $claim['id'] ];
		$this->assertSame( $url, $listed['known_instagram_url'] );
		foreach ( $listed['evidence_signals'] as $signal ) {
			$this->assertIsBool( $signal );
		}

		$table::update( $row, array( 'status' => 'approved' ) );
		$this->assertSame( '', ec_artist_claim_known_instagram_url( $term, $claimant ), 'An account the claimant submitted is not another source.' );
		$this->assertSame( $url, ec_artist_claim_known_instagram_url( $term, $other ) );
	}

	public function test_failed_evidence_fetch_fails_closed_and_can_be_rechecked(): void {
		$reviewer = $this->create_claim_reviewer();
		$claimant = (int) self::factory()->user->create( array( 'user_email' => 'recheck@gmail.com' ) );
		$term     = $this->events_term( 'Recheck Artist' );

		$this->page = new WP_Error( 'http_request_failed', 'Timed out.' );
		$claim      = ec_artist_claim_submit( $claimant, $term, 'https://recheck.example/' );
		$this->assertSame( 'pending', $claim['status'], 'A failed fetch never blocks the claim.' );
		$record = $this->evidence_record( $claimant, $claim['id'] );
		$this->assertFalse( $record['email_on_page'] );
		$this->assertSame( 'http_request_failed', $record['check_error'] );

		$this->assertSame( 'artist_action_forbidden', ec_artist_claim_recheck_evidence( $claimant, $claim['id'] )->get_error_code() );
		$this->assertCount( 1, $this->fetched );

		$this->page = $this->page( 'recheck@gmail.com', 404 );
		$failed     = ec_artist_claim_recheck_evidence( $reviewer, $claim['id'] );
		$this->assertSame( 'http_status_404', $failed['evidence_check_error'] );
		$this->assertFalse( $failed['evidence_signals']['email_on_evidence_page'] );

		$this->page = $this->page( str_repeat( 'x', EC_ARTIST_CLAIM_EVIDENCE_MAX_BYTES ) );
		$this->assertSame( 'page_too_large', ec_artist_claim_recheck_evidence( $reviewer, $claim['id'] )['evidence_check_error'] );

		$this->page = $this->page( 'recheck [at] gmail.com' );
		wp_set_current_user( $reviewer );
		$checked = wp_get_ability( 'extrachill/recheck-artist-claim-evidence' )->execute( array( 'claim_id' => $claim['id'] ) );
		wp_set_current_user( 0 );
		$this->assertTrue( $checked['evidence_signals']['email_on_evidence_page'] );
		$this->assertSame( '', $checked['evidence_check_error'] );
		$this->assertSame( 'pending', $checked['status'] );
		$this->assertSame( array( 'artist_claim_submitted' ), $this->event_types(), 'A recheck is not a funnel step.' );

		ec_artist_claim_cancel( $claimant, $claim['id'], $claim['version'] );
		$this->assertSame( 'artist_claim_not_pending', ec_artist_claim_recheck_evidence( $reviewer, $claim['id'] )->get_error_code() );
	}

	public function test_recheck_requires_an_evidence_url(): void {
		$reviewer = $this->create_claim_reviewer();
		$claim    = ec_artist_claim_submit( (int) self::factory()->user->create(), $this->events_term( 'Linkless Artist' ) );
		$this->assertSame( 'artist_claim_no_evidence', ec_artist_claim_recheck_evidence( $reviewer, $claim['id'] )->get_error_code() );
		$this->assertSame( array(), $this->fetched );
	}
}
