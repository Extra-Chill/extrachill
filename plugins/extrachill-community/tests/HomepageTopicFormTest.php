<?php
/** @package ExtraChillCommunity */

require_once __DIR__ . '/Support/CommunitySiteFixtures.php';

/** Who gets the topic form in the homepage modal, and how the modal opens. */
class HomepageTopicFormTest extends WP_UnitTestCase {
	use CommunitySiteFixtures;

	private const ACCESS = 'bbp_current_user_can_access_create_topic_form';

	/** Render the homepage modal for a user with optional query parameters. */
	private function modal( int $user_id, array $query = array() ): string {
		self::load_theme_file( 'components/ui.php' );
		wp_set_current_user( $user_id );
		$this->go_to( add_query_arg( $query, home_url( '/' ) ) );
		$this->assertTrue( is_front_page() );
		return self::render(
			static function (): void {
				include EXTRACHILL_COMMUNITY_PLUGIN_DIR . 'inc/home/new-topic-modal.php';
			}
		);
	}

	/** The settings the theme's modal script reads. */
	private static function modal_context( string $html ): array {
		$tags = new WP_HTML_Tag_Processor( $html );
		self::assertTrue( $tags->next_tag( 'div' ) );
		self::assertSame( 'new-topic-modal', $tags->get_attribute( 'id' ) );
		return json_decode( (string) $tags->get_attribute( 'data-wp-context' ), true );
	}

	public function test_active_participant_gets_the_form_only_while_it_renders(): void {
		$html = $this->modal( $this->create_member() );
		$this->assertStringContainsString( '<form id="new-post"', $html );
		$this->assertStringContainsString( '<h2 id="new-topic-modal-title">New Community Post</h2>', $html );
		$this->assertStringContainsString( 'aria-describedby="new-topic-modal-description"', $html );
		$this->assertStringContainsString( '<p id="new-topic-modal-description">', $html );
		$this->assertSame( 1, substr_count( $html, 'class="ec-modal"' ), 'The theme owns the only modal shell.' );
		$this->assertStringNotContainsString( 'data-auto-open', $html );
		$this->assertFalse( has_filter( self::ACCESS ) );
		$this->assertFalse( bbp_current_user_can_access_create_topic_form() );

		$button = self::render( static fn() => do_action( 'extrachill_community_home_header' ) );
		$this->assertStringContainsString( '>New Community Post</a>', $button );
	}

	public function test_access_is_restored_when_the_form_throws(): void {
		add_action(
			'bbp_theme_before_topic_form',
			static function (): void {
				throw new RuntimeException( 'Template rendering failed.' );
			}
		);
		$message = '';
		try {
			$this->modal( $this->create_member() );
		} catch ( RuntimeException $exception ) {
			$message = $exception->getMessage();
		}
		$this->assertSame( 'Template rendering failed.', $message );
		$this->assertFalse( has_filter( self::ACCESS ) );
		$this->assertFalse( bbp_current_user_can_access_create_topic_form() );
	}

	public function test_others_do_not_get_the_form(): void {
		$spammer = $this->create_member();
		wp_update_user( array( 'ID' => $spammer, 'spam' => '1' ) );
		foreach ( array( $this->create_member( 'bbp_spectator' ), $spammer ) as $user_id ) {
			$html = $this->modal( $user_id );
			$this->assertStringContainsString( 'You cannot create new topics.', $html );
			$this->assertStringNotContainsString( '<form id="new-post"', $html );
		}

		$html = $this->modal( 0 );
		$this->assertStringContainsString( 'You must be logged in to create new topics.', $html );
		$this->assertStringNotContainsString( '<form id="new-post"', $html );
		$this->assertFalse( has_filter( self::ACCESS ) );
	}

	public function test_modal_opens_for_a_valid_authorized_continuation(): void {
		wp_insert_term( 'Phish', 'artist' );
		$query   = array(
			'compose'         => 'discussion',
			'entity_taxonomy' => 'artist',
			'entity_slug'     => 'phish',
		);
		$member  = $this->create_member();
		$context = self::modal_context( $this->modal( $member, $query ) );
		$this->assertTrue( $context['autoOpen'] );
		$this->assertSame( 'input[type="text"]:not(:disabled), textarea:not(:disabled)', $context['focusSelector'] );
		$this->assertSame( '.blocks-everywhere-editor-is-fullscreen', $context['escapeUnless'] );

		$malformed = array( 'entity_slug' => '../phish' ) + $query;
		$this->assertArrayNotHasKey( 'autoOpen', self::modal_context( $this->modal( $member, $malformed ) ) );
		$this->assertArrayNotHasKey( 'autoOpen', self::modal_context( $this->modal( $this->create_member( 'bbp_spectator' ), $query ) ) );
	}
}
