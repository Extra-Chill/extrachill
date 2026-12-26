<?php
/** @package ExtraChillCommunity */

use AgentsAPI\AI\WP_Agent_Execution_Principal;

require_once __DIR__ . '/support/CommunitySiteFixtures.php';

/** Members publish as artists and venues they manage and stay accountable for it. */
class PublicVoicesTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
		tear_down as tear_down_community_site;
	}

	private const ARTIST     = 'artist:4101';
	private const READ_ERROR = 'venue_membership_user_limit_exceeded';

	private int $member = 0;
	private int $forum  = 0;
	private int $topic  = 0;
	private int $reply  = 0;
	private string $venue = '';

	/** URLs requested over HTTP. */
	private array $requests = array();

	protected static function fixture_site_keys(): array {
		return array( 'main', 'community', 'artist', 'events' );
	}

	public static function wpSetUpBeforeClass(): void {
		extrachill_users_install_teams_table();
	}

	/** Give one member an artist and a venue to manage, plus a topic and reply. */
	public function set_up(): void {
		$this->set_up_community_site();
		register_taxonomy( 'venue', array() );
		$this->member = $this->create_member( 'bbp_moderator', array( 'display_name' => 'Chris' ) );
		$this->forum  = $this->create_forum();
		$this->topic  = $this->create_topic( $this->forum, array( 'post_author' => $this->member ) );
		$this->reply  = $this->create_reply( $this->topic, array( 'post_author' => $this->member ) );
		wp_set_current_user( $this->member );
		bbpress()->errors = new WP_Error();

		ec_with_blog(
			(int) ec_get_blog_id( 'artist' ),
			static function (): void {
				update_option( 'permalink_structure', '/%postname%/' );
				$artist = self::factory()->post->create( array( 'import_id' => 4101, 'post_type' => 'artist_profile', 'post_title' => 'Human Resources' ) );
				set_post_thumbnail( $artist, self::factory()->attachment->create( array( 'file' => 'human-resources.jpg', 'post_mime_type' => 'image/jpeg' ) ) );
			}
		);
		$teams = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		$teams->insert( 'artist', $teams->new_row( 'artist', 4101, $this->member, true, $this->member ) );

		$venue       = ec_with_blog(
			(int) ec_get_blog_id( 'events' ),
			static function (): int {
				update_option( 'permalink_structure', '/%postname%/' );
				return self::factory()->term->create( array( 'taxonomy' => 'venue', 'name' => 'The Royal American' ) );
			}
		);
		$this->venue = 'venue:' . $venue;
		$teams->insert( 'venue', $teams->new_row( 'venue', $venue, $this->member, true, $this->member ) );
		add_filter(
			'pre_http_request',
			function ( $response, array $args, string $url ) {
				$this->requests[] = $url;
				return new WP_Error( 'http_forbidden', 'Voices are read in-process.' );
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		unset( $GLOBALS['extrachill_community_pending_public_voice'], $GLOBALS['extrachill_community_public_voice_render_depth'] );
		unregister_taxonomy( 'venue' );
		$this->tear_down_community_site();
	}

	/**
	 * Make Events unable to list the member's venues.
	 *
	 * Events refuses more than 500. A refused list keeps the test's transaction,
	 * which SQLite abandons after a query error.
	 */
	private function fail_venue_reads(): void {
		$teams = new \ExtraChill\Users\Teams\TeamMembershipRepository();
		for ( $id = 900001; $id <= 900501; $id++ ) {
			$teams->insert( 'venue', $teams->new_row( 'venue', $id, $this->member, false, $this->member ) );
		}
		$this->assertSame( self::READ_ERROR, extrachill_community_get_managed_venue_voices( $this->member )->get_error_code() );
	}

	/** End every venue relationship the member has. */
	private function revoke_venues(): void {
		global $wpdb;
		$wpdb->update( \ExtraChill\Users\Teams\TeamMembershipRepository::table(), array( 'status' => 'revoked' ), array( 'team_type' => 'venue', 'user_id' => $this->member ) );
	}

	private function set_voice( int $post_id, string $reference ): void {
		update_post_meta( $post_id, EXTRACHILL_COMMUNITY_PUBLIC_VOICE_META, $reference );
	}

	private function voice( int $post_id ): string {
		return (string) get_post_meta( $post_id, EXTRACHILL_COMMUNITY_PUBLIC_VOICE_META, true );
	}

	/** Act as an agent with a user's authority. */
	private function run_as_agent( int $user_id, string $agent ): void {
		add_filter( 'agents_api_execution_principal', static fn() => WP_Agent_Execution_Principal::user_session( $user_id, $agent ) );
	}

	/** Run a write ability through its REST route. */
	private function post( string $name, array $input ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/extrachill/community-' . $name . '/run' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'input' => $input ) ) );
		return rest_do_request( $request );
	}

	/** IDs of every topic and reply. */
	private static function content(): array {
		return get_posts( array( 'post_type' => array( 'topic', 'reply' ), 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1 ) );
	}

	/** Render the voice selector on the member's topic edit form. */
	private function edit_form(): string {
		$this->go_to( bbp_get_topic_edit_url( $this->topic ) );
		return self::render( static fn() => do_action( 'bbp_theme_after_topic_form_content' ) );
	}

	/** Save the native topic edit form through bbPress's hooks. */
	private function save_edit( array $post ): void {
		$_POST = $post;
		do_action( 'bbp_edit_topic_pre_extras', $this->topic );
		do_action( 'bbp_edit_topic', $this->topic, $this->forum, array(), $this->member, true );
	}

	public function test_managed_artists_and_public_venues_resolve_from_their_own_sites(): void {
		$artists = extrachill_community_get_managed_artist_voices( $this->member );
		$this->assertSame( array( self::ARTIST ), array_keys( $artists ) );
		$this->assertSame( 'Human Resources', $artists[ self::ARTIST ]['name'] );
		$this->assertSame(
			array(
				'reference'  => $this->venue,
				'type'       => 'venue',
				'id'         => (int) substr( $this->venue, 6 ),
				'name'       => 'The Royal American',
				'url'        => 'https://events.extrachill.com/venue/the-royal-american/',
				'avatar_url' => '',
			),
			extrachill_community_resolve_public_voice( $this->venue )
		);
		$this->assertNull( extrachill_community_resolve_public_voice( 'venue:999999' ) );
		$this->assertSame( array(), $this->requests, 'Rendering a venue makes no request.' );
		$this->assertSame( ec_get_blog_id( 'community' ), get_current_blog_id() );
	}

	public function test_managed_venues_come_from_the_events_contract_without_http(): void {
		$venues = extrachill_community_get_managed_venue_voices( $this->member );
		$this->assertSame( array( $this->venue ), array_keys( $venues ) );
		$this->assertSame( 'The Royal American', $venues[ $this->venue ]['name'] );
		$this->assertSame( array(), extrachill_community_get_managed_venue_voices( $this->create_member() ), 'Another member has no venues.' );

		$this->revoke_venues();
		$this->assertSame( array(), extrachill_community_get_managed_venue_voices( $this->member ) );
		$this->assertSame( array(), $this->requests );
		$this->assertSame( ec_get_blog_id( 'community' ), get_current_blog_id() );
	}

	public function test_authorization_fails_closed(): void {
		$code = fn( string $reference ): string => (string) extrachill_community_authorize_public_voice( $reference, $this->member )->get_error_code();
		$this->assertSame( 'invalid_public_voice', $code( $this->venue . '<script>' ) );
		$this->fail_venue_reads();
		$this->assertSame( self::READ_ERROR, $code( $this->venue ) );
		$this->revoke_venues();
		$this->assertSame( 'public_voice_not_managed', $code( $this->venue ) );
	}

	public function test_a_failed_database_read_is_an_error_not_a_revoked_venue(): void {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', static fn( $query ) => str_contains( $query, 'tt.description' ) ? 'SELECT unavailable FROM ' . $wpdb->users : $query );
		$result = extrachill_community_authorize_public_voice( $this->venue, $this->member );
		$wpdb->suppress_errors( $suppressed );
		$this->assertSame( 'events_team_terms_read_failed', $result->get_error_code() );
	}

	public function test_create_abilities_store_the_voice_and_keep_the_human_author(): void {
		$topic = extrachill_community_ability_create_topic( array( 'forum_id' => $this->forum, 'title' => 'Artist news', 'content' => 'News', 'public_voice' => self::ARTIST ) );
		$this->assertSame( $this->member, $topic['author_id'] );
		$this->assertSame( $this->member, (int) get_post( $topic['topic_id'] )->post_author );
		$this->assertSame( self::ARTIST, $this->voice( $topic['topic_id'] ) );
		$this->assertSame( $this->member, $topic['public_voice']['accountable_user_id'] );
		$this->assertStringNotContainsString( '_bbp_anonymous_', implode( ' ', array_keys( get_post_meta( $topic['topic_id'] ) ) ) );

		$input = array( 'topic_id' => $this->topic, 'content' => 'Venue update', 'public_voice' => $this->venue );
		$reply = extrachill_community_ability_create_reply( $input );
		$this->assertSame( $this->member, $reply['author_id'] );
		$this->assertSame( $this->venue, $this->voice( $reply['reply_id'] ) );

		$before = self::content();
		$this->fail_venue_reads();
		$this->assertSame( self::READ_ERROR, extrachill_community_ability_create_reply( $input )->get_error_code() );
		$this->assertSame( $before, self::content(), 'Nothing is written without authority.' );
	}

	public function test_edits_clear_a_voice_only_when_it_is_revoked(): void {
		$this->set_voice( $this->topic, $this->venue );
		$edit = array( 'topic_id' => $this->topic, 'content' => 'Edited' );
		$this->fail_venue_reads();
		$this->assertNotWPError( extrachill_community_ability_update_topic( $edit ) );
		$this->assertSame( $this->venue, $this->voice( $this->topic ) );
		$this->revoke_venues();
		$this->assertNotWPError( extrachill_community_ability_update_topic( $edit ) );
		$this->assertSame( '', $this->voice( $this->topic ) );
	}

	public function test_moderation_preserves_the_voice_and_reassignment_clears_it(): void {
		$moderator = $this->create_member( 'bbp_moderator' );
		$this->set_voice( $this->reply, self::ARTIST );
		wp_set_current_user( $moderator );
		$edit = array( 'reply_id' => $this->reply, 'content' => 'Moderated' );
		$this->assertNotWPError( extrachill_community_ability_update_reply( $edit ) );
		$this->assertSame( self::ARTIST, $this->voice( $this->reply ) );
		$this->assertSame( 'public_voice_author_mismatch', extrachill_community_ability_update_reply( $edit + array( 'public_voice' => $this->venue ) )->get_error_code() );

		wp_set_current_user( $this->member );
		$this->set_voice( $this->topic, self::ARTIST );
		extrachill_community_ability_update_topic( array( 'topic_id' => $this->topic, 'content' => 'Reassigned', 'user_id' => $moderator ) );
		$this->assertSame( $moderator, (int) get_post( $this->topic )->post_author );
		$this->assertSame( '', $this->voice( $this->topic ) );
	}

	public function test_agent_posts_disclose_the_voice_the_human_and_the_automation(): void {
		$this->run_as_agent( $this->member, 'extra-chill-bot' );
		$result = extrachill_community_ability_create_topic( array( 'forum_id' => $this->forum, 'title' => 'Automated', 'content' => 'Agent-assisted', 'public_voice' => self::ARTIST ) );
		$topic  = $result['topic_id'];
		$this->assertSame( $this->member, $result['author_id'] );
		$this->assertSame( 'extra-chill-bot', get_post_meta( $topic, EXTRACHILL_COMMUNITY_AUTOMATED_META, true ) );
		$this->assertTrue( $result['public_voice']['automated'] );

		$html = self::render( static fn() => extrachill_community_render_post_public_voice( $topic ) );
		foreach ( array( 'Human Resources', 'Posted by', 'Chris', 'Automated contribution' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
	}

	public function test_public_templates_name_the_voice_and_everything_else_the_human(): void {
		$this->set_voice( $this->topic, self::ARTIST );
		$this->set_voice( $this->reply, self::ARTIST );
		$names = fn(): array => array( bbp_get_topic_author_display_name( $this->topic ), bbp_get_reply_author_display_name( $this->reply ) );
		$links = fn(): string => bbp_get_topic_author_link( array( 'post_id' => $this->topic ) ) . bbp_get_reply_author_link( array( 'post_id' => $this->reply ) );
		$this->assertSame( array( 'Chris', 'Chris' ), $names() );
		$this->assertStringNotContainsString( 'Human Resources', $links() );

		do_action( 'bbp_theme_before_topic_author' );
		$this->assertSame( array( 'Human Resources', 'Human Resources' ), $names() );
		$this->assertSame( 2, substr_count( $links(), 'Posted by Chris' ) );
		do_action( 'bbp_theme_after_topic_author' );
		$this->assertSame( array( 'Chris', 'Chris' ), $names(), 'The substitution ends with the template.' );
	}

	public function test_activity_card_shows_the_voice_and_the_human_once(): void {
		$this->set_voice( $this->topic, self::ARTIST );
		$html = self::render(
			function (): void {
				extrachill_community_render_reply_card_author(
					extrachill_community_get_reply_card_author( $this->topic, $this->member, 'Prefetched Chris', '<img src="https://community.extrachill.com/chris.jpg" alt="Prefetched Chris">', 'https://community.extrachill.com/u/chris/' )
				);
				extrachill_community_render_public_voice_disclosure( $this->topic );
			}
		);
		$this->assertStringContainsString( '>Human Resources</a>', $html );
		$this->assertStringContainsString( 'human-resources.jpg', $html );
		$this->assertStringContainsString( 'https://artist.extrachill.com/artists/human-resources/', $html );
		$this->assertStringNotContainsString( 'Prefetched Chris', $html );
		$this->assertSame( 1, substr_count( $html, 'Posted by' ) );
		$this->assertSame( 1, substr_count( $html, 'Chris</a>' ) );
	}

	public function test_edit_form_preserves_a_voice_it_cannot_verify(): void {
		$this->set_voice( $this->topic, $this->venue );
		$this->fail_venue_reads();
		$form = $this->edit_form();
		$this->assertStringContainsString( 'bbp_public_voice_preserve', $form );
		$this->assertMatchesRegularExpression( "/<select[^>]*disabled='disabled'/", $form );
		$this->assertStringContainsString( 'will be preserved', $form );
		$this->assertStringNotContainsString( 'will be cleared', $form );

		$this->save_edit( array( 'bbp_public_voice' => $this->venue, 'bbp_public_voice_preserve' => '1' ) );
		$this->assertFalse( bbp_has_errors() );
		$this->assertSame( $this->venue, $this->voice( $this->topic ) );

		$this->set_voice( $this->topic, 'venue:999999' );
		$form = $this->edit_form();
		$this->assertStringContainsString( 'venue:999999', $form );
		$this->assertStringContainsString( 'bbp_public_voice_preserve', $form );
		$this->assertStringNotContainsString( '<option value="" selected', $form );
	}

	public function test_edit_form_clears_a_revoked_voice(): void {
		$this->set_voice( $this->topic, $this->venue );
		$this->revoke_venues();
		$form = $this->edit_form();
		$this->assertStringContainsString( 'No managed venue voices are available.', $form );
		$this->assertStringContainsString( 'will be cleared', $form );
		$this->assertStringNotContainsString( 'bbp_public_voice_preserve', $form );
		$this->save_edit( array( 'bbp_public_voice' => '' ) );
		$this->assertSame( '', $this->voice( $this->topic ) );
	}

	public function test_new_topic_form_rejects_an_unmanaged_voice(): void {
		$_POST = array( 'bbp_public_voice' => 'venue:999999' );
		do_action( 'bbp_new_topic_pre_extras', $this->forum );
		$this->assertContains( 'bbp_public_voice_not_managed', bbpress()->errors->get_error_codes() );
	}

	public function test_write_abilities_declare_the_voice_and_only_creates_are_rest_routes(): void {
		foreach ( array( 'create-topic', 'create-reply', 'update-topic', 'update-reply' ) as $name ) {
			$ability = wp_get_ability( 'extrachill/community-' . $name );
			$update  = str_starts_with( $name, 'update' );
			$this->assertSame( ! $update, $ability->get_meta_item( 'show_in_rest' ), $name );
			$this->assertSame( extrachill_community_public_voice_input_schema( $update ), $ability->get_input_schema()['properties']['public_voice'], $name );
			$this->assertSame( extrachill_community_public_voice_output_schema(), $ability->get_output_schema()['properties']['public_voice'], $name );
		}
		$response = $this->post( 'update-topic', array( 'topic_id' => $this->topic, 'content' => 'Hidden update' ) );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'rest_ability_not_found', $response->get_data()['code'] );
	}

	public function test_create_routes_write_as_the_authenticated_human_or_agent_user(): void {
		$topic    = array( 'forum_id' => $this->forum, 'title' => 'Human topic', 'content' => 'Body' );
		$response = $this->post( 'create-topic', $topic );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $this->member, $response->get_data()['author_id'] );

		$response = $this->post( 'create-topic', $topic + array( 'public_voice' => self::ARTIST ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::ARTIST, $this->voice( $response->get_data()['topic_id'] ) );

		wp_set_current_user( 0 );
		$this->run_as_agent( $this->member, 'roadie' );
		$response = $this->post( 'create-reply', array( 'topic_id' => $this->topic, 'content' => 'Agent reply' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $this->member, $response->get_data()['author_id'] );
	}

	public function test_create_routes_refuse_spoofed_anonymous_and_unmanaged_writes(): void {
		$before   = self::content();
		$topic    = array( 'forum_id' => $this->forum, 'title' => 'Spoof', 'content' => 'Body' );
		$response = $this->post( 'create-topic', $topic + array( 'user_id' => $this->create_member() ) );
		$this->assertContains( $response->get_status(), array( 401, 403 ) );
		$this->assertSame( 'rest_ability_cannot_execute', $response->get_data()['code'] );
		$this->assertSame( 'public_voice_not_managed', $this->post( 'create-topic', $topic + array( 'public_voice' => 'artist:999999' ) )->get_data()['code'] );

		wp_set_current_user( 0 );
		$response = $this->post( 'create-reply', array( 'topic_id' => $this->topic, 'content' => 'Anonymous' ) );
		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_ability_cannot_execute', $response->get_data()['code'] );
		$this->assertSame( $before, self::content() );
	}
}
