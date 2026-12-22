<?php
/**
 * Shared topic and reply upvote control.
 *
 * @package ExtraChillCommunity\Tests
 */

require_once __DIR__ . '/support/CommunitySiteFixtures.php';
require_once __DIR__ . '/support/MemberFixtures.php';

/** Renders the control for guests and members on real bbPress content. */
class UpvoteControlTest extends WP_UnitTestCase {
	use CommunitySiteFixtures {
		set_up as set_up_community_site;
	}
	use MemberFixtures;

	/** @var array<string,int> Post IDs keyed by type. */
	private array $posts;

	/** Create a topic and a reply with three upvotes each. */
	public function set_up(): void {
		$this->set_up_community_site();
		self::load_theme_file( 'core/icons.php' );
		$author      = $this->member( 'Author' );
		$topic       = $this->create_topic( $this->create_forum(), array( 'post_author' => $author ) );
		$this->posts = array(
			'topic' => $topic,
			'reply' => $this->create_reply( $topic, array( 'post_author' => $author ) ),
		);
		foreach ( $this->posts as $post_id ) {
			update_post_meta( $post_id, 'upvote_count', 3 );
		}
	}

	/**
	 * Render the control.
	 *
	 * @param string $type Topic or reply.
	 * @return string
	 */
	private function control( string $type ): string {
		return self::render( fn() => extrachill_community_render_upvote( $this->posts[ $type ], $type ) );
	}

	/** Guests get a labelled login link that returns to the same page. */
	public function test_guests_get_a_login_link(): void {
		$this->go_to( home_url( '/recent/?page=2&filter=topics' ) );
		foreach ( array( 'topic', 'reply' ) as $type ) {
			$html = $this->control( $type );
			$this->assertSame( 1, preg_match( '/<a class="upvote-icon button-tertiary button-small" href="([^"]+)" aria-label="Log in to upvote">/', $html, $link ), $type );
			$url = wp_parse_url( html_entity_decode( $link[1], ENT_QUOTES ) );
			wp_parse_str( $url['query'] ?? '', $args );
			$this->assertStringStartsWith( strtok( wp_login_url(), '?' ), html_entity_decode( $link[1], ENT_QUOTES ), $type );
			$this->assertSame( home_url( '/recent/?page=2&filter=topics' ), $args['redirect_to'] ?? '', $type );
			$this->assertStringNotContainsString( 'data-post-id', $html, $type );
			$this->assertStringContainsString( 'href="#circle-up-outline"', $html, $type );
			$this->assertStringContainsString( '<span class="upvote-count">4</span>', $html, $type );
		}
	}

	/** Members get the voting control in the state of their own vote. */
	public function test_members_get_their_vote_state(): void {
		$member = $this->member( 'Voter' );
		update_user_meta( $member, 'upvoted_posts', array( $this->posts['topic'] ) );
		wp_set_current_user( $member );

		foreach ( array(
			'topic' => array( 'true', 'circle-up' ),
			'reply' => array( 'false', 'circle-up-outline' ),
		) as $type => list( $state, $icon ) ) {
			$html = $this->control( $type );
			$this->assertStringContainsString( sprintf( '<span class="upvote-icon" data-post-id="%d" data-type="%s" data-upvoted="%s">', $this->posts[ $type ], $type, $state ), $html );
			$this->assertStringContainsString( 'href="#' . $icon . '"', $html );
			$this->assertStringContainsString( '<span class="upvote-count">4</span>', $html );
		}
	}
}
